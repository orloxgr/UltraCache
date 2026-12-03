<?php
/** Request-owned producer observations over the existing SQL journal/native authority. */
defined('ABSPATH') || exit;

/** An authenticated native CAS conflict requires fresh observation, never replay. */
final class Ultra_Cache_Varnish_Private_Authority_Revision_Advanced extends RuntimeException
{
    private $operation;
    private $reason;
    public function __construct($operation, $reason)
    {
        parent::__construct('native-authority-revision-advanced'); $this->operation = $operation; $this->reason = $reason;
    }
    public function result()
    {
        return new WP_Error('ultracache_private_authority_revision_advanced',
            'Native authority changed; fresh observation is required.', array('operation' => $this->operation, 'reason' => $this->reason));
    }
    public static function matches($result)
    {
        return is_wp_error($result) && 'ultracache_private_authority_revision_advanced' === $result->get_error_code();
    }
}

final class Ultra_Cache_Varnish_Private_Mutations
{
    private static $current;
    private static $owners = array();
    private $connection;
    private $scope;
    private $runtime;
    private $provider;
    private $entries = array();
    private $execution;
    private $reuse_policy;
    private $uncertain = false;
    private $events_registered = false;

    private function __construct(array $connection, $scope)
    {
        $this->connection = $connection;
        $this->scope = $scope;
    }

    /** Called by an authenticated request owner, never by a public REST/UI route. */
    public static function connect(array $connection, $scope, $reuse_policy, $execution_owner = null)
    {
        self::$current = null;
        if (!ultracache_varnish_public_scope_is_valid($scope) || !is_array($connection['servers'] ?? null) || empty($connection['servers'])
            || !is_string($reuse_policy) || !preg_match('/\A[a-f0-9]{64}\z/D', $reuse_policy)) {
            return new WP_Error('ultracache_private_mutation_context', 'Private mutation context is unavailable.');
        }
        foreach ($connection['servers'] as $endpoint) {
            $result = Ultra_Cache_WP::varnish_private_authority($endpoint, 'private-authority-context', array('scope' => $scope, 'observation' => 'identity'), $connection);
            $context = is_array($result) ? ($result['privateAuthority'] ?? null) : null;
            if (!is_array($result) || empty($result['ok']) || !is_array($context) || $context['reusePolicy'] !== $reuse_policy
                || $context['wordpressPolicy'] !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']) {
                return new WP_Error('ultracache_private_mutation_authority', 'No matching native mutation authority is available.');
            }
        }
        $proposed = new self($connection, $scope); $proposed->reuse_policy = $reuse_policy;
        $owner = $execution_owner instanceof self && $execution_owner->connection_identity() === $proposed->connection_identity()
            ? $execution_owner : $proposed;
        // Retain request liveness even if a provider replaces its session object.
        // Resources close naturally at actual PHP teardown, not at response headers.
        if (!in_array($owner, self::$owners, true)) { self::$owners[] = $owner; }
        $owner->reuse_policy = $reuse_policy;
        self::$current = $owner;
        return $owner;
    }

    /** Actual write hooks can commit intent before ANY native-control I/O. */
    public static function for_native_write(array $connection, $scope, $reuse_policy)
    {
        if (!ultracache_varnish_public_scope_is_valid($scope) || 'http' !== ($connection['mode'] ?? null)
            || empty($connection['key']) || !is_array($connection['servers'] ?? null) || !$connection['servers']
            || !is_string($reuse_policy) || !preg_match('/\A[a-f0-9]{64}\z/D', $reuse_policy)) {
            return new WP_Error('ultracache_private_write_context', 'Native write observation is unavailable.');
        }
        $owner = new self($connection, $scope); $owner->reuse_policy = $reuse_policy;
        self::$owners[] = $owner; self::$current = $owner;
        return $owner;
    }

    public static function current() { return self::$current; }

    /** Unknown writes cannot supply a reusable body from an in-memory provider snapshot. */
    public function private_body_cache_allowed()
    {
        return !$this->uncertain;
    }

    /** Durable liveness for this authenticated backend, including no-write/failure paths. */
    public static function execution_owner(array $connection, $scope, array $context)
    {
        $owner = new self($connection, $scope);
        $owner->reuse_policy = $context['reusePolicy'] ?? null;
        self::$owners[] = $owner;
        try {
            foreach (array('requestId', 'challenge', 'epoch', 'incarnation', 'proof') as $key) {
                if (!is_string($context[$key] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $context[$key])) {
                    throw new RuntimeException('backend-execution-context-invalid');
                }
            }
            $owner->ensure_execution();
            $identity = 'backend-execution|' . $context['requestId'] . '|' . $context['challenge'];
            $tag = substr(Ultra_Cache_Varnish_Delivery::private_owner_tag($identity), strlen('uc-owner-'));
            $transaction = hash('sha256', $context['requestId'] . '|' . $context['challenge']);
            // No raw URI, Cookie or credential is persisted. Request proof is
            // opaque protocol identity, not a publication/recovery grant.
            $metadata = array_intersect_key($context, array_flip(array('siteId', 'canonicalHost', 'scopeDigest', 'epoch', 'incarnation',
                'nativePolicy', 'wordpressPolicy', 'reusePolicy', 'requestId', 'challenge', 'proof',
                'schemaVersion')));
            $row = Ultra_Cache_Varnish_Private_Intents::begin($tag, $transaction, 'backend-execution', $owner->runtime['metadata'],
                $owner->provider + array('expires' => PHP_INT_MAX),
                array('connectionIdentity' => $owner->connection_identity(), 'nativeExecution' => $metadata));
            if (is_wp_error($row)) { throw new RuntimeException('backend-execution-intent-unavailable'); }
            $owner->execution = $row;
            return $owner;
        } catch (Throwable $error) {
            $owner->uncertain = true;
            return new WP_Error('ultracache_backend_execution_intent', 'Backend execution ownership could not be committed.',
                array('reason' => $error->getMessage()));
        }
    }

    public function execution_handle() { return $this->execution['handle'] ?? null; }

    private function execution_binding()
    {
        $execution = $this->execution['payload']['details']['nativeExecution'] ?? null;
        return is_array($execution) ? array('backendRequestId' => $execution['requestId'], 'backendChallenge' => $execution['challenge']) : array();
    }

    /** Ask only the actual still-live native execution for provisional parent identity. */
    public function reuse_context(array $execution, $recipe_digest, array $delivery = array())
    {
        if (!is_array($this->execution) || true !== ultracache_native_worker_runtime_active($this->runtime['metadata'])) {
            return new WP_Error('ultracache_reuse_execution_inactive', 'Original reuse context is unavailable.');
        }
        $request = array_intersect_key($execution, array_flip(array('epoch', 'incarnation', 'requestId', 'challenge')));
        $request += array('scope' => $this->scope, 'recipeDigest' => $recipe_digest);
        if (isset($delivery['requestId'], $delivery['originalUrl'])) {
            $request += array('deliveryRequestId' => $delivery['requestId'], 'originalUrl' => $delivery['originalUrl']);
        }
        foreach ($this->connection['servers'] as $endpoint) {
            $result = Ultra_Cache_WP::varnish_private_authority($endpoint, 'delivery-reuse-context', $request, $this->connection);
            $reply = is_array($result) ? ($result['privateAuthority'] ?? null) : null;
            if (!is_array($reply) || empty($result['ok']) || true !== ($reply['provisional'] ?? null)) { continue; }
            $same = true;
            foreach (array('siteId', 'canonicalHost', 'epoch', 'incarnation', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $key) {
                if (($reply[$key] ?? null) !== ($execution[$key] ?? null)) { $same = false; break; }
            }
            if ($same) { return $reply; }
        }
        return new WP_Error('ultracache_reuse_native_context', 'No matching provisional native delivery context is available.');
    }

    /** Reuse the execution's existing journal row; never persist Cookie bytes or private bodies. */
    public function retain_reuse_candidate(array $candidate)
    {
        try {
            if (!is_array($this->execution) || true !== ultracache_native_worker_runtime_active($this->runtime['metadata'])
                || 'pending' !== $this->execution['payload']['phase']) {
                throw new RuntimeException('reuse-candidate-execution-not-live');
            }
            $this->execution = self::checked_record($this->execution, 'pending', array('reuseCandidate' => $candidate,
                'reuseCandidateSettled' => false));
            return $this->execution['handle'];
        } catch (Throwable $error) {
            return new WP_Error('ultracache_private_reuse_candidate_store', 'Reuse evidence remains unavailable.',
                array('reason' => $error->getMessage()));
        }
    }

    /** A late real issuer may revoke its proposal, but cannot declare this live PHP drained. */
    public function decline_live_candidate($reason)
    {
        try {
            if (!is_array($this->execution) || 'pending' !== $this->execution['payload']['phase']
                || true !== ultracache_native_worker_runtime_active($this->runtime['metadata'])
                || !is_string($reason) || !preg_match('/\A[a-z][a-z0-9-]*\z/D', $reason)) {
                throw new RuntimeException('live-candidate-decline-unqualified');
            }
            return $this->execution = self::checked_record($this->execution, 'pending', array('reuseCandidateSettled' => true,
                'reuseCandidateOutcome' => 'producer-declined', 'reuseCandidateReason' => $reason));
        } catch (Throwable $error) {
            return new WP_Error('ultracache_live_candidate_decline', 'Late issuer evidence could not be committed.',
                array('reason' => $error->getMessage()));
        }
    }

    /** Continue only the exact authenticated original execution, after it has actually ended. */
    public function reconcile_candidate(array $verified)
    {
        try {
            foreach (array('requestId', 'challenge', 'inputEvidence') as $field) {
                if (!is_string($verified[$field] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $verified[$field])) {
                    throw new RuntimeException('candidate-original-owner-invalid');
                }
            }
            $identity = 'backend-execution|' . $verified['requestId'] . '|' . $verified['challenge'];
            $tag = substr(Ultra_Cache_Varnish_Delivery::private_owner_tag($identity), strlen('uc-owner-'));
            $transaction = hash('sha256', $verified['requestId'] . '|' . $verified['challenge']);
            $row = Ultra_Cache_Varnish_Private_Intents::read($tag, $transaction);
            $details = is_array($row) ? ($row['payload']['details'] ?? array()) : array();
            $execution = $details['nativeExecution'] ?? array();
            $candidate = $details['reuseCandidate'] ?? null;
            if (!is_array($row) || empty($row['found']) || 'backend-execution' !== ($row['payload']['operation'] ?? null)
                || ($details['connectionIdentity'] ?? null) !== $this->connection_identity() || !is_array($candidate)
                || true === ($details['reuseCandidateSettled'] ?? null)
                || ($execution['requestId'] ?? null) !== $verified['requestId'] || ($execution['challenge'] ?? null) !== $verified['challenge']
                || ($candidate['inputEvidence'] ?? null) !== $verified['inputEvidence']
                || ($candidate['recipe']['digest'] ?? null) !== ($verified['context']['recipeDigest'] ?? null)) {
                throw new RuntimeException('candidate-original-evidence-unavailable');
            }
            foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $field) {
                if (!is_string($verified['context'][$field] ?? null)
                    || ($candidate['context'][$field] ?? null) !== $verified['context'][$field]) {
                    throw new RuntimeException('candidate-original-context-changed');
                }
            }
            if (($execution['incarnation'] ?? null) !== ($verified['context']['incarnation'] ?? null)
                || $verified['context']['scope'] !== $this->scope
                || $verified['context']['wordpressPolicy'] !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']) {
                throw new RuntimeException('candidate-original-authority-changed');
            }
            // A hot-parent original was already bound to actual native bytes.
            // A cold original has no fabricated parent identity to compare here.
            if ('parent-bound' === ($candidate['nativeContext']['contextState'] ?? null)) {
                foreach (array('publicationDigest', 'representation') as $field) {
                    if (($candidate['nativeContext'][$field] ?? null) !== ($verified['context'][$field] ?? null)) {
                        throw new RuntimeException('candidate-original-parent-changed');
                    }
                }
            }
            if ('acknowledged' === $row['payload']['phase']) {
                // A retry consumes the existing exact drain/retirement proof;
                // the observer deliberately refuses to reopen terminal intents.
                $this->settled_candidate($row['handle']);
            } else {
                $drain = Ultra_Cache_Varnish_Private_Intent_Drain::observe($row['handle']);
                if (is_wp_error($drain) || empty($drain['known']) || 'drained' !== $drain['state']) { return $drain; }
                $row = Ultra_Cache_Varnish_Private_Intents::read($tag, $transaction);
                Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($drain['handle'], $row);
                if (!is_array($row) || ($row['handle'] ?? null) !== ($drain['handle'] ?? null)) {
                    throw new RuntimeException('candidate-original-drain-superseded');
                }
            }
            $settlement = $this->reconcile_execution_writers($row);
            if (is_wp_error($settlement) || 'settled' !== ($settlement['state'] ?? null)) { return $settlement; }
            $row = Ultra_Cache_Varnish_Private_Intents::read($tag, $transaction);
            $result = $this->reconcile_execution($row['handle']);
            if (is_wp_error($result) || 'acknowledged' !== ($result['state'] ?? null)) {
                // Keep the observed pending/unknown state and actual native/SQL
                // failure. A failed retirement is not evidence of live work.
                return $result;
            }
            $row = Ultra_Cache_Varnish_Private_Intents::read($tag, $transaction);
            $current = $this->settled_candidate($row['handle']);
            $published = $this->publish_candidate_generations($row['handle'],
                array('Ultra_Cache_Varnish_Backend_Mutations', 'read_candidate_dependencies'));
            // A dependency writer can still be pending/unknown. Preserve that
            // observation for the existing observation loop instead of reporting
            // publication and reading authority fields that were never returned.
            if (is_wp_error($published) || 'dependencies-published' !== ($published['state'] ?? null)) { return $published; }
            return array('state' => 'dependencies-published', 'handle' => $row['handle'], 'candidate' => $current,
                'authority' => $published['authority'], 'scopeAuthority' => $published['scopeAuthority']);
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_candidate_reconciliation', 'Original candidate settlement remains incomplete.',
                array('reason' => $error->getMessage()));
        }
    }

    /** Close only this execution's writers; this is not whole-scope quiescence. */
    private function reconcile_execution_writers(array $row)
    {
        $execution = $row['payload']['details']['nativeExecution'] ?? array();
        $pending = Ultra_Cache_Varnish_Private_Intents::execution_writers($row, $this->connection_identity(), function (array $intent) use ($row, $execution) {
            $other = $intent['payload']['details'];
            return in_array($intent['payload']['operation'], array('provider-mutation'), true)
                && ($other['connectionIdentity'] ?? null) === $this->connection_identity()
                && ($intent['payload']['runtime'] === $row['payload']['runtime']
                    || (isset($execution['requestId'], $execution['challenge'])
                        && ($other['backendRequestId'] ?? null) === $execution['requestId']
                        && ($other['backendChallenge'] ?? null) === $execution['challenge']));
        });
        if (is_wp_error($pending) || empty($pending['known'])) { throw new RuntimeException('drain-writer-journal-unavailable'); }
        foreach (array('provider-mutation') as $operation) {
            foreach ($pending['intents'] as $intent) {
                $other = $intent['payload']['details'];
                $same_execution = isset($execution['requestId'], $execution['challenge'])
                    && ($other['backendRequestId'] ?? null) === $execution['requestId']
                    && ($other['backendChallenge'] ?? null) === $execution['challenge'];
                if ($operation !== $intent['payload']['operation'] || ($other['connectionIdentity'] ?? null) !== $this->connection_identity()
                    || ($intent['payload']['runtime'] !== $row['payload']['runtime'] && !$same_execution)
                    || ('acknowledged' === $intent['payload']['phase'] && true === ($other['nativeGcComplete'] ?? null))) { continue; }
                $current = Ultra_Cache_Varnish_Private_Intents::read($intent['handle']['tag'], $intent['handle']['transaction']);
                if (!is_array($current) || empty($current['found']) || $current['handle']['incarnation'] !== $intent['handle']['incarnation']) {
                    throw new RuntimeException('drain-writer-incarnation-changed');
                }
                $result = $this->reconcile($current['handle']);
                if (is_wp_error($result) || 'acknowledged' !== ($result['state'] ?? null)) { return $result; }
            }
        }
        return array('known' => true, 'state' => 'settled');
    }

    /** Bound retained source evidence by its original natural lifetime, including response-loss retry. */
    public function retain_finalization(array $handle, $deadline)
    {
        try {
            $candidate = $this->settled_candidate($handle);
            $limit = $candidate['cookieWork']['validUntil'] ?? null;
            if (!is_int($limit) || 'none' !== ($candidate['cookieWork']['state'] ?? null)
                || !is_int($deadline) || $deadline <= time()) { throw new RuntimeException('finalization-retention-unqualified'); }
            foreach ($candidate['fragments'] as $fragment) {
                if (!is_int($fragment['bodyValidUntil'] ?? null) || !is_int($fragment['identity']['validUntil'] ?? null)) {
                    throw new RuntimeException('finalization-retention-deadline-missing');
                }
                $limit = min($limit, $fragment['bodyValidUntil'], $fragment['identity']['validUntil']);
            }
            if ($deadline > $limit) { throw new RuntimeException('finalization-retention-cannot-extend-body'); }
            $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'], $handle['transaction']);
            Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($handle, $row);
            if (!is_array($row) || ($row['handle'] ?? null) !== $handle) { throw new RuntimeException('finalization-retention-source-changed'); }
            $previous = $row['payload']['details']['reuseFinalizationDeadline'] ?? null;
            if (is_int($previous) && $deadline > $previous) { throw new RuntimeException('finalization-retention-cannot-extend-prior'); }
            return self::checked_record($row, 'acknowledged', array('reuseFinalizationDeadline' => $deadline));
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_finalization_retention', 'Finalization source retention could not be committed.',
                array('reason' => $error->getMessage()));
        }
    }

    /** A completed no-admission decision can release only an already drained source. */
    public function decline_finalization(array $handle, $reason)
    {
        try {
            $this->settled_candidate($handle);
            if (!is_string($reason) || !preg_match('/\A[a-z][a-z0-9-]*\z/D', $reason)) {
                throw new RuntimeException('finalization-decline-reason-invalid');
            }
            $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'], $handle['transaction']);
            Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($handle, $row);
            if (!is_array($row) || ($row['handle'] ?? null) !== $handle) { throw new RuntimeException('finalization-decline-source-changed'); }
            return self::checked_record($row, 'acknowledged', array('reuseCandidateSettled' => true,
                'reuseCandidateOutcome' => 'declined', 'reuseCandidateReason' => $reason));
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_finalization_decline', 'Finalization source decline could not be committed.',
                array('reason' => $error->getMessage()));
        }
    }

    /** Observe revisions BEFORE the real authoritative read; publish only those exact CAS frames. */
    public function publish_candidate_generations(array $handle, callable $read)
    {
        try {
            $candidate = $this->settled_candidate($handle); $tags = array();
            foreach ($candidate['fragments'] as $fragment) {
                foreach ($fragment['identity']['tags'] as $tag) {
                    if (!is_string($tag) || !preg_match('/\A[a-f0-9]{64}\z/D', $tag)) { throw new RuntimeException('candidate-tag-invalid'); }
                    $tags[$tag] = $tag;
                }
            }
            foreach ($tags as $tag) {
                $pending = Ultra_Cache_Varnish_Private_Intents::pending_work($tag);
                if (is_wp_error($pending) || empty($pending['known'])) { throw new RuntimeException('candidate-provider-intent-unavailable'); }
                foreach ($pending['intents'] as $intent) {
                    if ('provider-mutation' !== $intent['payload']['operation']
                        || ($intent['payload']['details']['connectionIdentity'] ?? null) !== $this->connection_identity()) { continue; }
                    $settled = $this->reconcile($intent['handle']);
                    if (is_wp_error($settled) || 'acknowledged' !== ($settled['state'] ?? null)) { return $settled; }
                }
            }
            return $this->publish_observed_dependencies($tags, static fn() => $read($candidate),
                static fn($context) => self::candidate_context_matches($candidate, $context),
                fn() => $this->settled_candidate($handle));
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_candidate_publication_pending', 'Fresh candidate dependency publication remains incomplete.', array('reason' => $error->getMessage()));
        }
    }

    /** The same observe/read/CAS owner, without inventing a parent recipe for an actual batch. */
    public function publish_fragment_generations(array $claims, array $provider_evidence)
    {
        try {
            if (!Ultra_Cache_Varnish_Delivery::fragment_uses_native() || self::$current !== $this || !$this->private_body_cache_allowed()) {
                throw new RuntimeException('fragment-owner-unavailable');
            }
            $binding = Ultra_Cache_Varnish_Backend_Mutations::fragment_authority_context();
            if (!is_array($binding)) { throw new RuntimeException('fragment-execution-unavailable'); }
            $tags = array();
            foreach ($claims as $claim) {
                foreach ($claim['identity']['tags'] ?? array() as $tag) {
                    if (!is_string($tag) || !preg_match('/\A[a-f0-9]{64}\z/D', $tag)) { throw new RuntimeException('fragment-tag-invalid'); }
                    $tags[$tag] = $tag;
                }
            }
            return $this->publish_observed_dependencies($tags,
                static fn() => Ultra_Cache_Varnish_Backend_Mutations::read_fragment_dependencies($claims, $provider_evidence),
                static function ($context) use ($binding) {
                    foreach ($binding as $key => $value) {
                        if (($context[$key] ?? null) !== $value) { throw new RuntimeException('fragment-authority-changed'); }
                    }
                }, function () {
                    if (!$this->private_body_cache_allowed()) { throw new RuntimeException('fragment-owner-changed'); }
                });
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_fragment_authority', 'Fragment dependency publication remains unavailable.', array('reason' => $error->getMessage()));
        }
    }

    /** Both authenticated producer modes publish only revisions observed before the durable read. */
    private function publish_observed_dependencies(array $tags, callable $read, callable $validate, callable $before_publish)
    {
        ksort($tags, SORT_STRING); $observed = array(); $scope_authority = array();
        foreach ($this->connection['servers'] as $endpoint) {
            if (!$tags) {
                // A stateless fill has no private provider to invalidate.
                // Verify its registered namespace, not unrelated executions.
                $context = $this->native($endpoint, 'private-authority-context', array('scope' => $this->scope, 'observation' => 'identity'));
                $validate($context);
                if ('ready' !== ($context['scopeState'] ?? null)) { throw new RuntimeException('candidate-namespace-unavailable'); }
                $scope_authority[$endpoint] = $context;
            }
            foreach ($tags as $tag) {
                $context = $this->native($endpoint, 'private-authority-context', array('scope' => $this->scope, 'tag' => $tag));
                $validate($context);
                if ('ready' !== $context['scopeState'] || 0 !== $context['remainingMutations']) { throw new RuntimeException('candidate-native-writer-pending'); }
                $observed[$endpoint][$tag] = $context;
            }
        }
        $state = $read();
        if (!is_array($state) || true !== ($state['known'] ?? null) || !is_array($state['generations'] ?? null)
            || array_diff(array_keys($tags), array_keys($state['generations'])) || array_diff(array_keys($state['generations']), array_keys($tags))) {
            throw new RuntimeException('candidate-authoritative-read-unqualified');
        }
        foreach ($state['generations'] as $generation) {
            if (!is_string($generation) || !preg_match('/\A[a-f0-9]{64}\z/D', $generation)) { throw new RuntimeException('candidate-generation-invalid'); }
        }
        $before_publish();
        $published = array();
        foreach ($observed as $endpoint => $contexts) {
            foreach ($contexts as $tag => $context) {
                $published[$endpoint][$tag] = $this->native($endpoint, 'private-generation-publish',
                    $this->native_context($context, array('generation' => $state['generations'][$tag])));
            }
        }
        return array('state' => 'dependencies-published', 'authority' => $published, 'scopeAuthority' => $scope_authority);
    }

    private function settled_candidate(array $handle)
    {
        $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'] ?? '', $handle['transaction'] ?? '');
        Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($handle, $row);
        $details = is_array($row) ? ($row['payload']['details'] ?? array()) : array();
        if (!is_array($row) || empty($row['found']) || $row['handle'] !== $handle
            || 'backend-execution' !== ($row['payload']['operation'] ?? null) || 'acknowledged' !== $row['payload']['phase']
            || ($details['connectionIdentity'] ?? null) !== $this->connection_identity()
            || true !== ($details['producerExecutionEnded'] ?? null) || true !== ($details['executionDrained']['phpEnded'] ?? null)
            || !is_array($details['reuseCandidate'] ?? null) || true === ($details['reuseCandidateSettled'] ?? null)) {
            throw new RuntimeException('original-candidate-not-current-and-drained');
        }
        $candidate = $details['reuseCandidate'];
        $incarnation = $details['nativeExecution']['incarnation'] ?? null;
        if (!is_string($incarnation) || !preg_match('/\A[a-f0-9]{64}\z/D', $incarnation)
            || ($candidate['context']['wordpressPolicy'] ?? null) !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']) {
            throw new RuntimeException('original-candidate-policy-or-incarnation-unavailable');
        }
        $candidate['originalIncarnation'] = $incarnation;
        return $candidate;
    }

    private static function candidate_context_matches(array $candidate, array $context)
    {
        foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $key) {
            if (($candidate['context'][$key] ?? null) !== ($context[$key] ?? null)) { throw new RuntimeException('candidate-native-context-changed'); }
        }
        if ($candidate['originalIncarnation'] !== $context['incarnation']) {
            throw new RuntimeException('candidate-native-incarnation-changed');
        }
    }

    /** Commit one intent per provider owner before changing any native state. */
    public function before($identity, $expires)
    {
        try {
            if (!is_string($identity) || '' === $identity) { return $this->decline_body_reuse('provider-identity-unavailable'); }
            // Revocation can target a known owner after its session expired or
            // while an expiry read failed. This journal bound never grants a
            // body/session lifetime; actual cache claims keep provider expiry.
            if (!is_int($expires) || $expires <= time()) { $expires = PHP_INT_MAX; }
            if (!$this->events_registered) {
                $this->events_registered = true;
                register_shutdown_function(array($this, 'finish_events'));
            }
            $tag = substr(Ultra_Cache_Varnish_Delivery::private_owner_tag($identity), strlen('uc-owner-'));
            if (isset($this->entries[$tag])) {
                $entry = $this->entries[$tag];
                if ($expires > $entry['payload']['provider']['expires']) {
                    $extended = Ultra_Cache_Varnish_Private_Intents::extend_deadline($entry['handle'], $expires);
                    if (is_wp_error($extended)) { $this->uncertain = true; return $extended; }
                    $this->entries[$tag] = $extended;
                }
                return $this->entries[$tag];
            }
            $this->ensure_execution();
            $transaction = bin2hex(random_bytes(32));
            $provider = $this->provider + array('expires' => $expires);
            $row = Ultra_Cache_Varnish_Private_Intents::begin($tag, $transaction, 'provider-mutation', $this->runtime['metadata'], $provider,
                array('connectionIdentity' => $this->connection_identity()) + $this->execution_binding());
            if (is_wp_error($row)) { $this->uncertain = true; return $row; }
            $native = array(); $confirmed = true;
            foreach ($this->connection['servers'] as $endpoint) {
                try { $context = $this->observe_context($endpoint, $tag); }
                catch (Throwable $error) { $confirmed = false; continue; }
                $request = array_intersect_key($context, array_flip(array('epoch', 'incarnation', 'scopeRevision', 'tag', 'revision')));
                $request += array('scope' => $this->scope, 'transaction' => $transaction);
                // Bind the transaction to the authentic backend that can still
                // return its receipt. CLI/recovery owners have no such binding;
                // they retain the native authority's conservative fallback.
                $binding = $this->execution_binding();
                if ($binding) {
                    $request += array('requestId' => $binding['backendRequestId'], 'challenge' => $binding['backendChallenge']);
                }
                $begun = Ultra_Cache_WP::varnish_private_authority($endpoint, 'private-mutation-begin', $request, $this->connection);
                if (!is_array($begun) || empty($begun['ok']) || !is_array($begun['privateAuthority'] ?? null)) { $confirmed = false; continue; }
                $native[$endpoint] = $begun['privateAuthority'];
            }
            $recorded = Ultra_Cache_Varnish_Private_Intents::record($row['handle'], $confirmed ? 'begun' : 'uncertain',
                array('native' => $native, 'nativeBeginConfirmed' => $confirmed, 'connectionIdentity' => $this->connection_identity()));
            if (is_wp_error($recorded)) { $this->uncertain = true; $this->entries[$tag] = $row; return $recorded; }
            if (!$confirmed) { $this->uncertain = true; }
            return $this->entries[$tag] = $recorded;
        } catch (Throwable $error) {
            $this->uncertain = true;
            return new WP_Error('ultracache_private_mutation_begin', 'Private mutation observation could not be committed.',
                array('reason' => $error->getMessage()));
        }
    }

    /** Invalidate a completed native event now, not at the end of a long importer. */
    public function invalidate_event($identity, $expires)
    {
        $entry = $this->before($identity, $expires);
        if (is_wp_error($entry)) { return $entry; }
        return $this->complete_owned_event($entry);
    }

    /** Close only this owner's completed event; later writes reserve a new event. */
    private function complete_owned_event(array $entry)
    {
        try {
            $tag = $entry['handle']['tag'];
            $row = Ultra_Cache_Varnish_Private_Intents::read($tag, $entry['handle']['transaction']);
            if (!is_array($row) || empty($row['found']) || $row['handle'] !== $entry['handle']) {
                throw new RuntimeException('event-journal-not-current');
            }
            $result = 'acknowledged' === $row['payload']['phase'] ? $this->finish_gc($row) : $this->complete_event($row);
            if (!is_wp_error($result) && 'acknowledged' === ($result['state'] ?? null)) {
                // A later save in this same process needs a NEW invalidation.
                // Keep failed work for the existing shutdown/recovery path.
                unset($this->entries[$tag]);
            } else { $this->uncertain = true; }
            return $result;
        } catch (Throwable $error) {
            $this->uncertain = true;
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_private_event_invalidation', 'Completed event invalidation remains pending.',
                array('reason' => $error->getMessage()));
        }
    }

    /** A failed claim affects this fill only; it never suspends unrelated HITs. */
    public function decline_body_reuse($reason = 'provider-state-unavailable')
    {
        $this->uncertain = true;
        return new WP_Error('ultracache_private_fill_unavailable', 'This private fragment fill cannot be reused.', array('reason' => $reason));
    }

    /** Close an explicitly completed provider operation only after matching actual persistence. */
    public function after($entry, $evidence, $operation, $complete = false)
    {
        if (!is_array($entry) || !is_array($entry['handle'] ?? null)) { $this->uncertain = true; return $entry; }
        $tag = $entry['handle']['tag'];
        $row = $this->entries[$tag] ?? $entry;
        if ($complete && ($row['handle'] ?? null) !== $entry['handle']) {
            // A nested save can finish A and reserve B for the same tag.
            // A's completion must not acknowledge B or replace its evidence.
            $this->uncertain = true;
            return new WP_Error('ultracache_private_event_owner_changed', 'Persistence completion belongs to an earlier event.',
                array('reason' => 'persistence-event-owner-changed'));
        }
        $known = is_array($evidence) && !empty($evidence['known']);
        $matched = $known && !empty($evidence['matches']);
        $facts = array('operation' => (string) $operation, 'known' => $known, 'matches' => $matched);
        if ($known) {
            foreach (array('found', 'persistedDigest', 'currentDigest', 'expires') as $key) {
                if (array_key_exists($key, $evidence)) { $facts[$key] = $evidence[$key]; }
            }
        }
        $phase = $matched || 'uncertain' === $row['payload']['phase'] ? $row['payload']['phase'] : 'uncertain';
        $updated = Ultra_Cache_Varnish_Private_Intents::record($row['handle'], $phase, array('lastPersistence' => $facts));
        if (is_wp_error($updated)) { $this->uncertain = true; return $updated; }
        if (!$matched) { $this->uncertain = true; }
        $this->entries[$tag] = $updated;
        // The tracked provider may close its actual completed persistence
        // operation now. An uncommitted/failed read never closes its intent.
        return $complete && $matched ? $this->complete_owned_event($updated) : $updated;
    }

    /** Request-local facts for the signed receipt owner; not a clean/no-work grant. */
    public function receipt_facts()
    {
        $pairs = array();
        foreach ($this->entries as $entry) {
            $pairs[] = array('tag' => $entry['handle']['tag'], 'transaction' => $entry['handle']['transaction']);
        }
        return array('uncertain' => $this->uncertain, 'transactions' => $pairs);
    }

    /** Complete this fill's actual producer journal, without a global native census. */
    public function reconcile_execution(array $handle)
    {
        try {
            $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'] ?? '', $handle['transaction'] ?? '');
            Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($handle, $row);
            if (!is_array($row) || empty($row['found']) || $row['handle'] !== $handle
                || 'backend-execution' !== ($row['payload']['operation'] ?? null)
                || ($row['payload']['details']['connectionIdentity'] ?? null) !== $this->connection_identity()) {
                throw new RuntimeException('producer-execution-not-current');
            }
            if ('acknowledged' === $row['payload']['phase']) {
                if (true !== ($row['payload']['details']['producerExecutionEnded'] ?? null)) { throw new RuntimeException('producer-completion-unproven'); }
                return array('known' => true, 'state' => 'acknowledged', 'handle' => $row['handle']);
            }
            $drain = Ultra_Cache_Varnish_Private_Intent_Drain::observe($handle);
            if (is_wp_error($drain) || empty($drain['known']) || 'drained' !== $drain['state']) { return $drain; }
            $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'], $handle['transaction']);
            Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($drain['handle'], $row);
            if (!is_array($row) || $row['handle'] !== $drain['handle']) { throw new RuntimeException('producer-completion-superseded'); }
            if ('pending' === $row['payload']['phase']) { $row = self::checked_record($row, 'uncertain', array()); }
            if ('uncertain' === $row['payload']['phase']) { $row = self::checked_record($row, 'reconciled', array('executionDrained' => $drain['facts'])); }
            $row = self::checked_record($row, 'acknowledged', array('producerExecutionEnded' => true, 'backendExecutionRetiredAt' => time()));
            return array('known' => true, 'state' => 'acknowledged', 'handle' => $row['handle']);
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_producer_completion', 'This fragment producer has not completed.', array('reason' => $error->getMessage()));
        }
    }

    /** Settle ended execution only; a separate fresh provider read/publish grants reuse. */
    public function reconcile(array $handle)
    {
        try {
            $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'] ?? '', $handle['transaction'] ?? '');
            Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($handle, $row);
            if (!is_array($row) || empty($row['found']) || $row['handle'] !== $handle
                || ($row['payload']['details']['connectionIdentity'] ?? '') !== $this->connection_identity()
                || 'provider-mutation' !== ($row['payload']['operation'] ?? null)) {
                throw new RuntimeException('mutation-context-not-current');
            }
            if ('acknowledged' === $row['payload']['phase']) { return $this->finish_gc($row); }
            $drain = Ultra_Cache_Varnish_Private_Intent_Drain::observe($handle);
            if (is_wp_error($drain) || empty($drain['known']) || 'drained' !== $drain['state']) { return $drain; }
            $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'], $handle['transaction']);
            Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($drain['handle'], $row);
            if (!is_array($row) || $row['handle'] !== $drain['handle']) { throw new RuntimeException('drained-intent-superseded'); }
            if (in_array($row['payload']['phase'], array('pending', 'begun'), true)) {
                $row = self::checked_record($row, 'uncertain', array('executionDrained' => $drain['facts']));
            }
            if ('uncertain' === $row['payload']['phase']) {
                $row = self::checked_record($row, 'reconciled', array('executionDrained' => $drain['facts'], 'businessWriteOutcome' => 'not-asserted'));
            }
            return $this->complete_event($row);
        } catch (Throwable $error) {
            if ($error instanceof Ultra_Cache_Varnish_Private_Intent_Revision_Advanced
                || $error instanceof Ultra_Cache_Varnish_Private_Authority_Revision_Advanced) { return $error->result(); }
            return new WP_Error('ultracache_private_mutation_reconcile', 'Private mutation execution remains unsettled.',
                array('reason' => $error->getMessage()));
        }
    }

    /** Flush this request's actual invalidation events after normal WordPress shutdown. */
    public function finish_events()
    {
        $this->events_registered = false;
        $entries = $this->entries; $this->entries = array();
        foreach ($entries as $entry) {
            try {
                $row = Ultra_Cache_Varnish_Private_Intents::read($entry['handle']['tag'], $entry['handle']['transaction']);
                if (!is_array($row) || empty($row['found']) || 'provider-mutation' !== $row['payload']['operation']
                    || ($row['payload']['details']['connectionIdentity'] ?? null) !== $this->connection_identity()) {
                    throw new RuntimeException('event-journal-unavailable');
                }
                $result = 'acknowledged' === $row['payload']['phase'] ? $this->finish_gc($row) : $this->complete_event($row);
                if (is_wp_error($result) || 'acknowledged' !== ($result['state'] ?? null)) { throw new RuntimeException('event-invalidation-pending'); }
            } catch (Throwable $error) {
                try { Ultra_Cache_WP::record_cache_purge_error('varnish', 'private_event_invalidation_failed',
                    'Private fragment invalidation remains pending.', array('action' => 'invalidate_private_fragments', 'reason' => $error->getMessage())); }
                catch (Throwable $ignored) {}
            }
        }
    }

    /** One existing event/transport path, shared by normal dispatch and targeted retry. */
    private function complete_event(array $row)
    {
        $handle = $row['handle'];
        if (in_array($row['payload']['phase'], array('pending', 'begun'), true)) {
            $row = self::checked_record($row, 'uncertain', array('eventBoundary' => 'native-write-events-complete'));
        }
        if ('uncertain' === $row['payload']['phase']) {
            $row = self::checked_record($row, 'reconciled', array('businessWriteOutcome' => 'not-asserted'));
        }
        $completed = array();
        foreach ($this->connection['servers'] as $endpoint) {
            $context = $this->native($endpoint, 'private-authority-context', array('scope' => $this->scope, 'tag' => $handle['tag']));
            // A failed notification or native restart can leave the SQL
            // transaction without a stored lease. Idempotent begin recovers
            // that exact ID (or reserves it anew), never the business write.
            $begun = $this->native($endpoint, 'private-mutation-begin', $this->native_context($context,
                array('transaction' => $handle['transaction'])));
            $completed[$endpoint] = $this->native($endpoint, 'private-mutation-commit', $this->native_context($begun,
                array('transaction' => $handle['transaction'], 'lease' => $begun['lease'])));
            $row = self::checked_record($row, $row['payload']['phase'], array('nativeCompletions' => $completed));
        }
        // Persist the native completion ACK BEFORE discarding its receipt
        // metadata. GC failure remains durable pending work, never timeout.
        $row = self::checked_record($row, 'acknowledged', array('nativeGcComplete' => false));
        return $this->finish_gc($row);
    }

    private function finish_gc(array $row)
    {
        $completions = $row['payload']['details']['nativeCompletions'] ?? null;
        if (!is_array($completions) || array_keys($completions) !== $this->connection['servers']) {
            throw new RuntimeException('native-completion-receipts-incomplete');
        }
        $complete = true;
        foreach ($completions as $endpoint => $context) {
            if (!is_array($context) || ($context['scope'] ?? null) !== $this->scope
                || ($context['tag'] ?? null) !== $row['handle']['tag']
                || ($context['transaction'] ?? null) !== $row['handle']['transaction'] || false !== ($context['active'] ?? null)) {
                throw new RuntimeException('native-completion-receipt-invalid');
            }
            if (true === ($row['payload']['details']['nativeGcComplete'] ?? null)) { continue; }
            $result = Ultra_Cache_WP::varnish_private_authority($endpoint, 'private-mutation-ack',
                $this->native_context($context, array('transaction' => $row['handle']['transaction'], 'lease' => $context['lease'])), $this->connection);
            $reply = is_array($result) ? ($result['privateAuthority'] ?? null) : null;
            $gone = is_array($reply) && ($reply['epoch'] !== $context['epoch'] || 'unknown-lease' === $reply['reason']);
            if ((!is_array($result) || empty($result['ok'])) && !$gone) { $complete = false; }
        }
        $row = self::checked_record($row, 'acknowledged', array('nativeGcComplete' => $complete, 'eventInvalidatedAt' => $complete ? time() : 0));
        return array('known' => true, 'state' => $complete ? 'acknowledged' : 'pending',
            'reason' => $complete ? 'execution-settled-not-published' : 'native-receipt-cleanup-pending',
            'handle' => $row['handle'], 'facts' => array('nativeGcComplete' => $complete, 'eventInvalidatedAt' => $complete ? time() : 0));
    }

    private static function checked_record(array $row, $phase, array $details)
    {
        $result = Ultra_Cache_Varnish_Private_Intents::record($row['handle'], $phase, $details);
        if (Ultra_Cache_Varnish_Private_Intent_Revision_Advanced::matches($result)) {
            throw new Ultra_Cache_Varnish_Private_Intent_Revision_Advanced();
        }
        if (is_wp_error($result)) { throw new RuntimeException('mutation-journal-cas-failed'); }
        return $result;
    }

    private function native($endpoint, $operation, array $context)
    {
        if ('private-authority-context' === $operation && !isset($context['observation'])) { $context['observation'] = 'identity'; }
        $result = Ultra_Cache_WP::varnish_private_authority($endpoint, $operation, $context, $this->connection);
        if (!is_array($result) || empty($result['ok']) || !is_array($result['privateAuthority'] ?? null)) {
            self::throw_native_revision_advanced($result, $operation);
            $reason = is_array($result) ? ($result['privateAuthority']['reason'] ?? $result['status'] ?? 'invalid-response')
                : (is_wp_error($result) ? $result->get_error_code() : 'invalid-response');
            if (!is_string($reason) || !preg_match('/\A[a-z][a-z0-9_-]*\z/D', $reason)) { $reason = 'invalid-response'; }
            throw new RuntimeException('native-mutation-control-unconfirmed:' . $operation . ':' . $reason);
        }
        return $result['privateAuthority'];
    }

    /** Shared classification for ordinary and coverage-completion control replies. */
    private static function throw_native_revision_advanced($result, $operation)
    {
        if (is_array($result) && 409 === ($result['code'] ?? null) && true === ($result['authenticated'] ?? null)
            && true === ($result['contractAvailable'] ?? null) && $operation === ($result['operation'] ?? null)
            && false === ($result['privateAuthority']['accepted'] ?? null)
            && in_array($result['privateAuthority']['reason'] ?? null, array('scope-revision-changed', 'revision-changed'), true)) {
            throw new Ultra_Cache_Varnish_Private_Authority_Revision_Advanced($operation, $result['privateAuthority']['reason']);
        }
    }

    private function native_context(array $context, array $extra)
    {
        return array_merge(array_intersect_key($context, array_flip(array('epoch', 'incarnation', 'scopeRevision', 'tag', 'revision'))),
            array('scope' => $this->scope), $extra);
    }

    private function observe_context($endpoint, $tag = null)
    {
        $request = array('scope' => $this->scope);
        if (null !== $tag) { $request['tag'] = $tag; }
        $context = $this->native($endpoint, 'private-authority-context', $request);
        if ($context['reusePolicy'] !== $this->reuse_policy
            || $context['wordpressPolicy'] !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']) {
            throw new RuntimeException('native-mutation-policy-changed');
        }
        return $context;
    }

    /** PHP fills may reuse bodies only in the ACTUAL current native namespace. */
    public function cache_namespace(array $tags = array(), &$cache_read_allowed = null, &$observation = null)
    {
        $cache_read_allowed = true;
        try {
            $tags = array_values(array_unique($tags)); sort($tags, SORT_STRING);
            foreach ($tags as $tag) {
                if (!is_string($tag) || !preg_match('/\A[a-f0-9]{64}\z/D', $tag)) { throw new RuntimeException('dependency-tag-invalid'); }
            }
            $contexts = array();
            foreach ($this->connection['servers'] as $endpoint) {
                $context = $this->observe_context($endpoint);
                $contexts[$endpoint] = array_intersect_key($context, array_flip(array('siteId', 'canonicalHost', 'scope',
                    'epoch', 'incarnation', 'scopeRevision', 'nativePolicy', 'wordpressPolicy', 'reusePolicy')));
                $base = $contexts[$endpoint];
                foreach ($tags as $tag) {
                    $fact = $this->observe_context($endpoint, $tag);
                    foreach ($base as $key => $value) {
                        if (($fact[$key] ?? null) !== $value) { throw new RuntimeException('dependency-namespace-changed'); }
                    }
                    if (($fact['tag'] ?? null) !== $tag || !is_string($fact['revision'] ?? null)
                        || !preg_match('/\A[a-f0-9]{64}\z/D', $fact['revision'])) { throw new RuntimeException('dependency-revision-unavailable'); }
                    $cache_read_allowed = $cache_read_allowed && 'clean' === ($fact['state'] ?? null)
                        && 0 === ($fact['remainingMutations'] ?? null);
                    // ACK fences control retries without changing cached content.
                    // Older peers expose only their existing combined revision.
                    $contexts[$endpoint]['dependencies'][$tag] = $fact['contentRevision'] ?? $fact['revision'];
                }
            }
            ksort($contexts, SORT_STRING);
            $observation = $contexts;
            return hash('sha256', serialize($contexts));
        } catch (Throwable $error) {
            $this->uncertain = true;
            return new WP_Error('ultracache_private_body_namespace', 'The native private body namespace is unavailable.');
        }
    }

    private function connection_identity()
    {
        return hash('sha256', serialize(array($this->scope, $this->connection['mode'] ?? '',
            $this->connection['servers'], $this->connection['siteOrigin'] ?? ultracache_get_configured_site_origin(), $this->reuse_policy)));
    }

    private function ensure_execution()
    {
        if (isset($this->runtime)) { return; }
        global $wpdb;
        $runtime = ultracache_create_native_worker_runtime();
        $marker = 'uc_private_' . bin2hex(random_bytes(24));
        $id = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        if ($id < 1 || '1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $marker))) {
            fclose($runtime['stream']);
            throw new RuntimeException('provider-execution-marker-unavailable');
        }
        $this->runtime = $runtime;
        $this->provider = array('connectionId' => $id, 'marker' => $marker);
    }
}
