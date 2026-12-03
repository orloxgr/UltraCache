<?php
/** Signed native backend request owner; ordinary application responses stay native. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Varnish_Backend_Mutations
{
    private static $active;
    private $context;
    private $secret;
    private $connection;
    private $observer;
    private $execution_owner;
    private $cookie_header;
    private $reuse_candidate;
    private $wire_candidate_attached = false;
    private $streaming = false;
    private $receipt_sent = false;

    public static function is_active() { return null !== self::$active; }

    /** The real signed action runs once; its uncached response renders natively. */
    public static function is_native_action_response()
    {
        return null !== self::$active && 'POST' === (self::$active->context['method'] ?? null);
    }

    /** A real late factory choice cannot retain an earlier qualified receipt. */
    public static function decline_coverage()
    {
        $owner = self::$active;
        if (!$owner || !$owner->execution_owner) { return; }
        try { $owner->execution_owner->decline_body_reuse('provider-factory-changed'); }
        catch (Throwable $error) { $owner->observer = null; }
    }

    private function __construct(array $context, $secret, $observer, array $connection)
    {
        $this->context = $context;
        $this->secret = $secret;
        $this->connection = $connection;
        $this->observer = $observer;
        $this->cookie_header = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
    }

    /** Raw method/URI are captured before WordPress adds request slashes. */
    public static function begin($header, $method, $uri, ?array $connection = null, $scope = null)
    {
        if (self::$active) { return self::$active; }
        $explicit = null !== $connection;
        $connection = $connection ?? Ultra_Cache_WP::get_varnish_cli_settings();
        if ((!$explicit && empty($connection['enabled'])) || 'http' !== ($connection['mode'] ?? '')
            || empty($connection['key']) || empty($connection['servers'])) { return null; }
        $context = Ultra_Cache_Varnish_Mutation_Wire::authenticate($header, $method, $uri, $connection['key']);
        if (is_wp_error($context)) { return $context; } // No RPC for a browser-supplied forgery.
        $scope = $scope ?? Ultra_Cache_Public_Selection_Registration::scope();
        $execution_owner = '1' === ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_REUSE_CANDIDATE_VERSION')
            ? Ultra_Cache_Varnish_Private_Mutations::execution_owner($connection, $scope, $context) : null;
        $observer = null;
        try { foreach (is_wp_error($execution_owner) ? array() : $connection['servers'] as $endpoint) {
            $result = Ultra_Cache_WP::varnish_private_authority($endpoint, 'private-authority-context', array('scope' => $scope, 'observation' => 'identity'), $connection);
            $accepted = is_array($result) ? ($result['privateAuthority'] ?? null) : null;
            if (!is_array($accepted) || empty($result['ok'])
                || $accepted['wordpressPolicy'] !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']
                || (!$explicit && $accepted['reusePolicy'] !== ultracache_varnish_private_reuse_policy())) { continue; }
            $verified = Ultra_Cache_Varnish_Mutation_Wire::verify($header, $accepted, $method, $uri, $connection['key']);
            if (is_wp_error($verified)) { continue; }
            $candidate = Ultra_Cache_Varnish_Private_Mutations::connect($connection, $scope, $accepted['reusePolicy'], $execution_owner);
            if (!is_wp_error($candidate)) {
                $observer = $candidate;
                Ultra_Cache_WordPress_Session_Mutations::register();
                if (function_exists('YITH_WCWL_Session')) { Ultra_Cache_YITH_Wishlist_Mutations::register(); }
            }
            break;
        } } catch (Throwable $error) {
            // Cache coordination must not cancel the application's real action.
            // The durable execution stays pending and its receipt revokes scope.
            $observer = null;
        }
        $context['scope'] = $scope;
        $owner = new self($context, $connection['key'], $observer, $connection);
        $owner->execution_owner = is_wp_error($execution_owner) ? null : $execution_owner;
        self::$active = $owner;
        if (self::is_native_action_response()) {
            add_filter('ultracache_esi_enabled', array('Ultra_Cache_Varnish_Delivery', 'native_template_esi_enabled'), PHP_INT_MAX);
            add_filter('ultracache_esi_private_enabled', array('Ultra_Cache_Varnish_Delivery', 'native_template_esi_enabled'), PHP_INT_MAX);
        }
        // An unaccepted but authentically signed execution returns only SCOPE;
        // it cannot activate a provider or manufacture a no-mutation grant.
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        ob_start(array($owner, 'output'));
        return $owner;
    }

    /** Existing checked provider facts for native fragment-only admission, never browser JSON. */
    public static function fragment_reuse_admission(array $claims, array $authority)
    {
        $owner = self::$active;
        if (!$owner || !$owner->observer || !$owner->observer->private_body_cache_allowed()
            || !Ultra_Cache_Varnish_Delivery::fragment_uses_native()) { return null; }
        $context = array_intersect_key($owner->context, array_flip(array('siteId', 'canonicalHost', 'scope', 'epoch',
            'nativePolicy', 'wordpressPolicy', 'reusePolicy')));
        if (count($context) !== 7) { return null; }
        foreach (array('scope', 'epoch', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $field) {
            if (($authority[$field] ?? null) !== ($context[$field] ?? null)) { return null; }
        }
        $facts = array_column($authority['fragments'] ?? array(), 'authority', 'url');
        $rows = array(); $cookie_until = null; $now = time();
        foreach ($claims as $url => $claim) {
            $work = $claim['cookieWork'] ?? null; $identity = $claim['identity'] ?? null;
            if (!isset($facts[$url]) || !is_array($identity) || !is_array($claim['inputs'] ?? null)
                || !is_array($identity['identityInputs'] ?? null) || !is_array($claim['cache'] ?? null)
                || !is_array($work) || count($work) !== 2 || ($work['state'] ?? null) !== 'none'
                || !is_int($work['validUntil'] ?? null) || $work['validUntil'] <= $now
                || !is_int($claim['bodyValidUntil'] ?? null) || $claim['bodyValidUntil'] <= $now
                || !is_int($identity['validUntil'] ?? null) || $identity['validUntil'] <= $now) { continue; }
            $recipe = Ultra_Cache_Varnish_Private_Reuse_Recipe::canonical($claim['inputs'],
                array(array('url' => $url, 'provider' => $claim['provider'], 'occurrences' => 1)));
            $input = ultracache_esi_cookie_input_projection($claim['inputs'], $owner->cookie_header);
            $personal = ultracache_esi_cookie_input_projection($identity['identityInputs'], $owner->cookie_header);
            if (is_wp_error($recipe) || is_wp_error($input) || is_wp_error($personal)) { continue; }
            // A real cookie side effect cannot bind the old request as the
            // next visitor input. A subsequent clean request may qualify it.
            $headers = Ultra_Cache_Varnish_Delivery::cookie_headers();
            if (array() !== Ultra_Cache_Varnish_Delivery::cookie_headers_for_inputs($headers, $claim['inputs'])
                || array() !== Ultra_Cache_Varnish_Delivery::cookie_headers_for_inputs($headers, $identity['identityInputs'])) { continue; }
            $input_binding = ultracache_esi_cookie_identity_binding($context, $input, $owner->secret);
            $identity_binding = ultracache_esi_cookie_identity_binding($context, $personal, $owner->secret);
            if (is_wp_error($input_binding) || is_wp_error($identity_binding)) { continue; }
            $identity['identityBinding'] = $identity_binding;
            $cache = array_intersect_key($claim['cache'], array_flip(array('key', 'ttl', 'tags')));
            $cache['ttl'] = min((int) ($cache['ttl'] ?? 0), $claim['bodyValidUntil'] - $now,
                $identity['validUntil'] - $now, $work['validUntil'] - $now);
            if ($cache['ttl'] <= 0) { continue; }
            $rows[] = array('descriptor' => $recipe['recipe']['fragments'][0]['descriptor'], 'url' => $url,
                'cache' => $cache, 'bodyValidUntil' => $claim['bodyValidUntil'], 'identity' => $identity,
                'inputs' => $input['inputs'], 'inputBinding' => $input_binding, 'authority' => $facts[$url]);
            $cookie_until = null === $cookie_until ? $work['validUntil'] : min($cookie_until, $work['validUntil']);
        }
        return $rows ? array('version' => 1, 'cookieValidUntil' => $cookie_until, 'fragments' => $rows) : null;
    }

    /** Retain final renderer facts while Cookie bytes are still request-local. No admission grant. */
    public static function capture_reuse_candidate(array $manifest, array $claims, array $refusals = array())
    {
        $owner = self::$active;
        if (!$owner || !$owner->observer || !$owner->execution_owner) {
            self::candidate_diagnostic('producer-owner', 'producer-owner-unavailable', array('active' => (bool) $owner,
                'observer' => $owner && (bool) $owner->observer, 'execution' => $owner && (bool) $owner->execution_owner));
            return null;
        }
        $owner->reuse_candidate = null;
        if (!$owner->observer->private_body_cache_allowed()) {
            self::candidate_diagnostic('provider-claim', 'provider-fill-declined'); return null;
        }
        try {
            $recipe = Ultra_Cache_Varnish_Private_Reuse_Recipe::build($manifest, $claims);
            if (is_wp_error($recipe)) {
                self::candidate_diagnostic('recipe', $recipe, array('requiredFragments' => count($manifest['fragments'] ?? array()),
                    'claimedFragments' => count($claims), 'missingProviders' => self::missing_providers($manifest, $claims), 'fragmentStages' => $refusals, 'captureArguments' => func_num_args())); return $recipe;
            }
            $context = array_intersect_key($owner->context, array_flip(array('siteId', 'canonicalHost', 'scope', 'epoch',
                'nativePolicy', 'wordpressPolicy', 'reusePolicy')));
            $projection = ultracache_esi_cookie_input_projection($recipe['inputs'], $owner->cookie_header);
            if (is_wp_error($projection)) { return $projection; }
            $evidence = ultracache_esi_cookie_identity_binding($context, $projection, $owner->secret);
            if (is_wp_error($evidence)) { return $evidence; }
            $delivery = $GLOBALS['ultracache_varnish_delivery_entry'] ?? array();
            $native_context = $owner->execution_owner->reuse_context($owner->context, $recipe['digest'], is_array($delivery) ? $delivery : array());
            $native_evidence = array();
            if (is_array($native_context)) {
                $native_evidence['nativeContext'] = $native_context;
                if ('parent-bound' === $native_context['contextState']) {
                    $page_binding = ultracache_esi_cookie_input_binding($native_context, $projection, $owner->secret);
                    if (is_wp_error($page_binding)) { return $page_binding; }
                    $native_evidence['pageBinding'] = $page_binding;
                }
            }
            $fragments = array(); $cookie_work_until = null; $cookie_work_complete = true;
            foreach ($recipe['fragments'] as $fragment) {
                $claim = $claims[$fragment['url']];
                $work = $claim['cookieWork'] ?? null;
                if (!is_array($work) || count($work) !== 2 || 'none' !== ($work['state'] ?? null)
                    || !is_int($work['validUntil'] ?? null) || $work['validUntil'] <= time()) { $cookie_work_complete = false; }
                else { $cookie_work_until = null === $cookie_work_until ? $work['validUntil'] : min($cookie_work_until, $work['validUntil']); }
                $identity = $claim['identity'] ?? null;
                if (!is_array($identity) || !is_array($identity['identityInputs'] ?? null)
                    || !is_string($claim['authorityNamespace'] ?? null)
                    || !preg_match('/\A[a-f0-9]{64}\z/D', $claim['authorityNamespace'])) {
                    throw new RuntimeException('candidate-provider-identity-unavailable');
                }
                $identity_projection = ultracache_esi_cookie_input_projection($identity['identityInputs'], $owner->cookie_header);
                if (is_wp_error($identity_projection)) { return $identity_projection; }
                $binding = ultracache_esi_cookie_identity_binding($context, $identity_projection, $owner->secret);
                if (is_wp_error($binding)) { return $binding; }
                if (!is_int($claim['bodyValidUntil'] ?? null) || $claim['bodyValidUntil'] <= time()) {
                    throw new RuntimeException('candidate-provider-deadline-unavailable');
                }
                $identity['identityBinding'] = $binding;
                $fragments[] = array('descriptor' => $fragment['descriptor'], 'url' => $fragment['url'],
                    'cache' => $claim['cache'], 'identity' => $identity,
                    'authorityNamespace' => $claim['authorityNamespace'],
                    // Preserve the original renderer budget. Finalization cannot
                    // restart ttl merely by replaying this candidate later.
                    'bodyValidUntil' => $claim['bodyValidUntil']);
                if (is_array($claim['debugAuthority'] ?? null)) {
                    $fragments[array_key_last($fragments)]['debugAuthority'] = $claim['debugAuthority'];
                }
            }
            $provider_evidence = self::capture_fragment_dependencies($manifest);
            $candidate = $native_evidence + array('version' => 1, 'context' => $context,
                'recipe' => $recipe, 'inputEvidence' => $evidence, 'fragments' => $fragments,
                'providerEvidence' => $provider_evidence, 'validationState' => 'pending',
                'manifestGeneration' => $manifest['generation']);
            $required_headers = Ultra_Cache_Varnish_Delivery::cookie_headers_for_inputs(
                Ultra_Cache_Varnish_Delivery::cookie_headers(), $recipe['inputs']);
            if ($cookie_work_complete && null !== $cookie_work_until && array() === $required_headers) {
                $candidate['cookieWork'] = array('state' => 'none', 'validUntil' => $cookie_work_until);
            }
            $retained = $owner->execution_owner->retain_reuse_candidate($candidate);
            if (!is_wp_error($retained)) { $owner->reuse_candidate = $candidate; }
            else { self::candidate_diagnostic('retention', $retained); }
            return $retained;
        } catch (Throwable $error) {
            $result = new WP_Error('ultracache_private_reuse_candidate', 'Original execution reuse evidence could not be retained.',
                array('reason' => $error->getMessage()));
            self::candidate_diagnostic('capture', $result); return $result;
        }
    }

    /** Optional own-code diagnostics; never a new cache admission decision. */
    private static function candidate_diagnostic($stage, $failure, array $facts = array())
    {
        if (!ultracache_debug_enabled()) { return; }
        $data = is_wp_error($failure) ? $failure->get_error_data() : array();
        $reason = is_wp_error($failure) ? ($data['reason'] ?? $failure->get_error_code()) : $failure;
        if (!is_string($reason) || !preg_match('/\A[a-z][a-z0-9_-]*\z/D', $reason)) { $reason = 'unavailable'; }
        try { Ultra_Cache_WP::record_cache_purge_error('varnish', 'private_reuse_candidate_unavailable',
            'Private fragment production did not produce a reusable cache entry: ' . $reason . '.',
            array('action' => 'private_fragment_reuse', 'stage' => $stage,
                'url' => strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'),
                'source_identity' => self::$active->context['requestId'] ?? '',
                'detail' => wp_json_encode(array('reason' => $reason) + $facts)));  }
        catch (Throwable $ignored) {}
    }

    private static function missing_providers(array $manifest, array $claims)
    {
        if (!ultracache_debug_enabled()) { return array(); }
        $providers = array();
        foreach (array_diff(array_keys($manifest['fragments'] ?? array()), array_keys($claims)) as $url) {
            $fragment = Ultra_Cache_Varnish_Delivery::fragment($url);
            $id = is_wp_error($fragment) ? 'unavailable' : ($fragment['definition']['id'] ?? 'unavailable');
            $providers[$id] = ($providers[$id] ?? 0) + 1;
        }
        return $providers;
    }

    /** Negotiated request-local provenance only. Never a reusable admission or body. */
    public static function candidate_for_delivery(array $manifest)
    {
        $owner = self::$active;
        if (!$owner || !$owner->observer || !$owner->execution_owner
            || '1' !== ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_REUSE_CANDIDATE_VERSION')
            || !is_array($owner->reuse_candidate)) { return null; }
        $entry = $GLOBALS['ultracache_varnish_delivery_entry'] ?? null;
        $selection = class_exists('Ultra_Cache_Varnish_Public_Selection', false)
            && Ultra_Cache_Varnish_Public_Selection::is_request();
        if (!$selection && (!is_array($entry) || 'prepare' !== ($entry['phase'] ?? null))) { return null; }
        $candidate = $owner->reuse_candidate;
        if (($manifest['generation'] ?? null) !== $candidate['manifestGeneration']) { return null; }
        $required = $manifest['fragments'] ?? null;
        if (!is_array($required) || count($required) !== count($candidate['recipe']['fragments'])) { return null; }
        foreach ($candidate['recipe']['fragments'] as $fragment) {
            if (($required[$fragment['url']] ?? null) !== $fragment['occurrences']) { return null; }
        }
        $owner->wire_candidate_attached = true;
        return array('version' => 1, 'requestId' => $owner->context['requestId'], 'challenge' => $owner->context['challenge'],
            'recipe' => $candidate['recipe'], 'inputEvidence' => $candidate['inputEvidence']);
    }

    /** Only the already authenticated native execution supplies this namespace binding. */
    public static function fragment_authority_context()
    {
        $owner = self::$active;
        if (!Ultra_Cache_Varnish_Delivery::fragment_uses_native() || !$owner || !$owner->observer) { return null; }
        return array_intersect_key($owner->context, array_flip(array('scope', 'epoch', 'incarnation',
            'nativePolicy', 'wordpressPolicy', 'reusePolicy')));
    }

    /** Existing provider snapshots shared by parent composition and standalone fragment operations. */
    public static function capture_fragment_dependencies(array $manifest)
    {
        $provider_evidence = array('products' => Ultra_Cache_WooCommerce_Product_Mutations::capture_evidence());
        if (function_exists('WC') && WC() && WC()->session instanceof WC_Session_Handler) {
            $woo = Ultra_Cache_WooCommerce_Application_State::persistence_evidence();
            $provider_evidence['woocommerce'] = is_wp_error($woo) ? array('known' => false) : $woo;
            $native = Ultra_Cache_Varnish_Delivery::woocommerce_cache_claim('evidence-only');
            if (is_array($woo) && is_array($woo['reference'] ?? null) && is_array($native)
                && in_array('uc-owner-' . $woo['reference']['owner'], $native['tags'], true)) {
                $provider_evidence['woocommerce']['primaryTag'] = substr(Ultra_Cache_Varnish_Delivery::private_owner_tag($native['identity']), strlen('uc-owner-'));
            }
        }
        if (is_user_logged_in()) { $provider_evidence['wordpress'] = Ultra_Cache_WordPress_Session_Mutations::capture_evidence(); }
        $comment_posts = array(); $policy_parts = array();
        foreach ($manifest['fragments'] as $url => $occurrences) {
            $decoded = Ultra_Cache_Varnish_Delivery::fragment($url);
            if (!is_wp_error($decoded) && !empty($decoded['definition']['delivery_selectable'])) { $policy_parts[] = $decoded['definition']['id']; }
            if (!is_wp_error($decoded) && Ultra_Cache_ESI_Comments::FRAGMENT_ID === $decoded['definition']['id']) {
                $comment_posts[] = (int) ($decoded['context']['post'] ?? 0);
            }
        }
        if ($comment_posts) { $provider_evidence['comments'] = Ultra_Cache_WordPress_Comment_State::capture_set($comment_posts); }
        if ($policy_parts) {
            $expected = Ultra_Cache_WP::read_fragment_policy_evidence($policy_parts, false);
            $committed = Ultra_Cache_WP::read_fragment_policy_evidence($policy_parts);
            // An old in-flight renderer must not publish its old policy body
            // under a newly committed operator generation.
            $provider_evidence['fragmentPolicies'] = !empty($expected['known']) && !empty($committed['known'])
                && $expected['reference'] === $committed['reference'] ? $expected : array('known' => false);
        }
        foreach ($manifest['fragments'] as $url => $occurrences) {
            $decoded = Ultra_Cache_Varnish_Delivery::fragment($url);
            if (!is_wp_error($decoded) && in_array($decoded['definition']['id'], array(Ultra_Cache_ESI_YITH_Wishlist::FRAGMENT_ID, Ultra_Cache_ESI_YITH_Wishlist::TABLE_FRAGMENT_ID), true)) {
                $provider_evidence['yith'] = Ultra_Cache_YITH_Wishlist_Mutations::capture_evidence(); break;
            }
        }
        return $provider_evidence;
    }

    /** Actual post-execution SQL reads; never rerun an issuer, renderer or original cookie. */
    public static function read_candidate_dependencies(array $candidate)
    {
        return self::read_fragment_dependencies($candidate['fragments'] ?? array(), $candidate['providerEvidence'] ?? array());
    }

    /** Re-read the same committed provider rows; this does not render or create cookies. */
    public static function read_fragment_dependencies(array $fragments, array $provider_evidence)
    {
        $required = array(); $generations = array();
        foreach ($fragments as $fragment) {
            foreach ($fragment['identity']['tags'] ?? array() as $tag) { $required[$tag] = true; }
        }
        foreach ($provider_evidence as $provider => $original) {
            if (!is_array($original) || empty($original['known']) || !is_array($original['reference'] ?? null)) { continue; }
            if ('woocommerce' === $provider) {
                $fresh = Ultra_Cache_WooCommerce_Application_State::read_evidence($original['reference']);
                if (!is_array($fresh) || empty($fresh['known']) || empty($fresh['ownerMatches'])
                    || !is_string($original['primaryTag'] ?? null)
                    || $fresh['fingerprint']['dataDigest'] !== ($original['currentDigest'] ?? null)
                    || $fresh['fingerprint']['expires'] < ($original['currentExpires'] ?? PHP_INT_MAX)) { continue; }
                $dependencies = array($original['reference']['owner'] => $fresh['fingerprint']['generation'],
                    $original['primaryTag'] => $fresh['fingerprint']['generation']);
            } elseif ('wordpress' === $provider || 'yith' === $provider) {
                $fresh = 'wordpress' === $provider ? Ultra_Cache_WordPress_Session_Mutations::read_evidence($original['reference'])
                    : Ultra_Cache_YITH_Wishlist_Mutations::read_evidence($original['reference']);
                if (empty($fresh['known']) || empty($fresh['matches'])) { continue; }
                $dependencies = $fresh['dependencies'];
            } elseif ('fragmentPolicies' === $provider) {
                $fresh = Ultra_Cache_WP::read_fragment_policy_evidence(array_keys($original['reference']));
                if (empty($fresh['known']) || $fresh['reference'] !== $original['reference']) { continue; }
                $dependencies = $fresh['dependencies'];
            } elseif ('products' === $provider) {
                $fresh = Ultra_Cache_WooCommerce_Product_Mutations::read_evidence($original['reference']);
                if (empty($fresh['known']) || empty($fresh['matches'])) { continue; }
                $dependencies = $fresh['dependencies'];
            } elseif ('comments' === $provider) {
                $fresh = Ultra_Cache_WordPress_Comment_State::read_set($original['reference']);
                if (empty($fresh['known']) || empty($fresh['matches'])) { continue; }
                $dependencies = $fresh['dependencies'];
            } else { continue; }
            foreach ($dependencies as $tag => $generation) {
                if (!isset($required[$tag])) { continue; }
                if (isset($generations[$tag]) && $generations[$tag] !== $generation) {
                    return array('known' => false, 'reason' => 'provider-dependency-generation-conflict');
                }
                $generations[$tag] = $generation;
            }
        }
        if (!$required) {
            // No provider dependency exists only when EVERY actual fragment is
            // a trusted stateless claim. An empty/malformed recipe or missing
            // personal owner is not evidence for anonymous reuse.
            if (empty($fragments)) { return array('known' => false, 'reason' => 'provider-dependency-evidence-unavailable'); }
            foreach ($fragments as $fragment) {
                $identity = $fragment['identity'] ?? array();
                if ('anonymous' !== ($identity['identityState'] ?? null) || null !== ($identity['owner'] ?? null)
                    || array() !== ($identity['tags'] ?? null)) {
                    return array('known' => false, 'reason' => 'provider-dependency-evidence-unavailable');
                }
            }
        } elseif (array_diff(array_keys($required), array_keys($generations))) {
            return array('known' => false, 'reason' => 'provider-dependency-evidence-unavailable');
        }
        return array('known' => true, 'generations' => $generations);
    }

    /** Preserve streaming, cleanup and explicit early flushes, with revoke-only scope. */
    public function output($bytes, $phase)
    {
        $early = 0 === ($phase & PHP_OUTPUT_HANDLER_FINAL) || 0 !== ($phase & PHP_OUTPUT_HANDLER_CLEAN)
            || !did_action('shutdown') || doing_action('shutdown');
        if (!$early) {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
                if (in_array($frame['function'] ?? '', array('ob_end_flush', 'ob_flush', 'ob_end_clean', 'ob_get_clean', 'fastcgi_finish_request'), true)) {
                    $early = true; break;
                }
            }
        }
        if ($early) { $this->streaming = true; $this->send('scope', array()); return $bytes; }
        if ($this->streaming) { return $bytes; }
        $bytes = $this->finish_cookie_work($bytes);
        $facts = $this->observer ? $this->observer->receipt_facts() : null;
        $state = !is_array($facts) || $facts['uncertain'] ? 'scope' : ($facts['transactions'] ? 'dirty' : 'none');
        $this->send($state, 'dirty' === $state ? $facts['transactions'] : array());
        return $bytes;
    }

    /** All ordinary shutdown issuers have run; never publish a stale no-work closure. */
    private function finish_cookie_work($bytes)
    {
        if (!$this->wire_candidate_attached || !is_array($this->reuse_candidate)
            || !isset($this->reuse_candidate['cookieWork'])) { return $bytes; }
        $required = Ultra_Cache_Varnish_Delivery::cookie_headers_for_inputs(
            Ultra_Cache_Varnish_Delivery::cookie_headers(), $this->reuse_candidate['recipe']['inputs']);
        if (array() === $required && $this->observer && $this->observer->private_body_cache_allowed()) { return $bytes; }
        $declined = $this->execution_owner->decline_live_candidate(array() === $required ? 'fragment-fill-declined' : 'required-cookie-work-after-render');
        if (is_wp_error($declined)) { $this->observer = null; } // Revoke-only receipt on a failed journal write.
        $this->reuse_candidate = null;
        $envelope = json_decode($bytes, true);
        if (!is_array($envelope) || !isset($envelope['reuseCandidate'])) { return $bytes; }
        unset($envelope['reuseCandidate']);
        $encoded = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($encoded) ? $encoded : $bytes;
    }

    private function send($state, array $pairs)
    {
        if ($this->receipt_sent || headers_sent()) { return; }
        $encoded = Ultra_Cache_Varnish_Mutation_Wire::receipt($this->context, $state, $pairs, $this->secret);
        if (!is_string($encoded)) { return; }
        header('X-UltraCache-Mutation-Receipt: ' . $encoded, true);
        $this->receipt_sent = true;
    }

}
