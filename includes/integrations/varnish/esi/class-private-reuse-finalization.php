<?php
/** Metadata completion for the existing native delivery owner; never renders or issues cookies. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Varnish_Private_Reuse_Finalization
{
    /** Called only after the early entry verified the actual compact native proof. */
    public static function complete(array $verified, $original_uri)
    {
        try {
            $connection = Ultra_Cache_WP::get_varnish_cli_settings();
            if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? null)
                || $verified['context']['reusePolicy'] !== ultracache_varnish_private_reuse_policy()
                || $verified['context']['wordpressPolicy'] !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']) {
                throw new RuntimeException('finalization-configuration-changed');
            }
            $owner = Ultra_Cache_Varnish_Private_Mutations::connect($connection, $verified['context']['scope'], $verified['context']['reusePolicy']);
            if (is_wp_error($owner)) { return $owner; }
            while (true) {
                if (connection_aborted()) { return self::error('original-execution-observation-cancelled'); }
                $result = self::complete_attempt($owner, $verified, $original_uri);
                $pending = is_array($result) && !empty($result['known']) && 'pending' === ($result['state'] ?? null);
                $advanced = Ultra_Cache_Varnish_Private_Intent_Revision_Advanced::matches($result)
                    || Ultra_Cache_Varnish_Private_Authority_Revision_Advanced::matches($result);
                // A real MISS can overlap the preceding action's independent
                // close. Wait only for observed liveness, never rebase authority
                // or reinterpret an unavailable/unknown result as completion.
                // A typed revision change only restarts this authenticated
                // original's complete observation. It does not replay its old
                // write, replace a captured SQL cohort or qualify any metadata.
                // Continue until completion, actual failure or a disconnect
                // reported by the SAPI. PHP/server runtime limits remain in
                // force; elapsed time and retry counts are not failure evidence.
                if (!$pending && !$advanced) { break; }
                Ultra_Cache_Varnish_Reuse_Finalization_Bootstrap::pause_observation();
            }
            return is_array($result) && isset($result['reuse']) ? $result : self::settlement_result($result);
        } catch (Throwable $error) { return self::error($error->getMessage()); }
    }

    private static function complete_attempt($owner, array $verified, $original_uri)
    {
        $source = $owner->reconcile_candidate($verified);
        if (is_wp_error($source) || 'dependencies-published' !== ($source['state'] ?? null)) { return $source; }
        $source['authorityNamespaces'] = array();
        foreach ($source['candidate']['fragments'] as $fragment) {
            $namespace = $owner->cache_namespace($fragment['identity']['tags'], $allowed, $observation);
            if (is_wp_error($namespace)) { return $namespace; }
            if (ultracache_debug_enabled() && is_array($fragment['debugAuthority'] ?? null)
                && (!$allowed || $fragment['authorityNamespace'] !== $namespace)) {
                try { Ultra_Cache_WP::record_cache_purge_error('varnish', 'private_reuse_namespace_changed',
                    'A fragment dependency namespace changed between rendering and finalization.',
                    array('action' => 'private_fragment_reuse', 'stage' => 'finalization-namespace',
                        'url' => strtok($original_uri, '?'), 'source_identity' => $verified['requestId'],
                        'detail' => wp_json_encode(array('descriptor' => $fragment['descriptor'], 'readAllowed' => $allowed,
                            'render' => $fragment['debugAuthority'], 'finalize' => $observation)))); }
                catch (Throwable $ignored) {}
            }
            if (!$allowed) { return self::error('fragment-dependency-invalidated'); }
            $source['authorityNamespaces'][$fragment['descriptor']] = $namespace;
        }
        $reuse = self::metadata($verified, $source);
        if (is_wp_error($reuse)) {
            $reason = $reuse->get_error_data()['reason'] ?? 'finalization-metadata-unqualified';
            $declined = $owner->decline_finalization($source['handle'], $reason);
            return is_wp_error($declined) ? $declined : $reuse;
        }
        $retained = $owner->retain_finalization($source['handle'], $reuse['admission']['validUntil']);
        if (is_wp_error($retained)) { return $retained; }
        return array('schemaVersion' => 1, 'requestId' => $verified['deliveryRequestId'], 'originalUrl' => $original_uri,
            'reuse' => $reuse);
    }

    /** Assemble only already qualified facts. This does not install native cache objects. */
    public static function metadata(array $verified, array $source)
    {
        try {
            $candidate = $source['candidate'] ?? null; $now = time();
            if (!is_array($candidate) || 'dependencies-published' !== ($source['state'] ?? null)
                || !is_array($source['authorityNamespaces'] ?? null)
                || !self::hex($verified['binding'] ?? null) || !self::hex($verified['inputEvidence'] ?? null)
                || !is_array($verified['context'] ?? null) || count($verified['context']) !== 12
                || ($candidate['inputEvidence'] ?? null) !== ($verified['inputEvidence'] ?? null)
                || !is_array($candidate['recipe'] ?? null)) { throw new RuntimeException('finalization-source-unqualified'); }
            foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $field) {
                if (($candidate['context'][$field] ?? null) !== ($verified['context'][$field] ?? null)) {
                    throw new RuntimeException('finalization-source-context-changed');
                }
            }
            if (($candidate['originalIncarnation'] ?? null) !== ($verified['context']['incarnation'] ?? null)) {
                throw new RuntimeException('finalization-source-incarnation-changed');
            }
            $recipe = $candidate['recipe']; $rows = array();
            foreach ($recipe['fragments'] ?? array() as $fragment) {
                $rows[] = array_intersect_key($fragment, array_flip(array('url', 'provider', 'occurrences')));
            }
            $canonical = Ultra_Cache_Varnish_Private_Reuse_Recipe::canonical($recipe['inputs'] ?? array(), $rows);
            if (is_wp_error($canonical) || !self::same($canonical['recipe'], $recipe) || !$recipe['fragments']
                || $recipe['digest'] !== ($verified['context']['recipeDigest'] ?? null)) {
                throw new RuntimeException('finalization-recipe-changed');
            }
            $cookie_work = $candidate['cookieWork'] ?? null;
            // This fact must originate in complete real provider/issuer closure.
            // Missing headers, a Shared policy or a valid body alone cannot supply it.
            if (!is_array($cookie_work) || count($cookie_work) !== 2 || 'none' !== ($cookie_work['state'] ?? null)
                || !is_int($cookie_work['validUntil'] ?? null) || $cookie_work['validUntil'] <= $now) {
                throw new RuntimeException('finalization-cookie-work-unqualified');
            }
            $context = $verified['context'];
            if (isset($candidate['pageBinding']) && $candidate['pageBinding'] !== ($verified['binding'] ?? null)) {
                throw new RuntimeException('finalization-parent-binding-changed');
            }
            $authorities = array();
            foreach ($source['authority'] ?? array() as $endpoint => $tags) {
                if (!is_array($tags) || !$tags) { continue; }
                $matching = true;
                foreach ($tags as $tag => $fact) {
                    foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'incarnation', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $field) {
                        if (($fact[$field] ?? null) !== ($context[$field] ?? null)) { $matching = false; break 2; }
                    }
                    if ('ready' !== ($fact['scopeState'] ?? null) || 'clean' !== ($fact['state'] ?? null)
                        || 0 !== ($fact['remainingMutations'] ?? null) || ($fact['tag'] ?? null) !== $tag
                        || !self::hex($fact['revision'] ?? null) || !self::hex($fact['generation'] ?? null)
                        || !self::hex($fact['scopeRevision'] ?? null)) { $matching = false; break; }
                }
                if ($matching) { $authorities[] = $tags; }
            }
            $revision = null;
            if (!$authorities && 1 === count($source['scopeAuthority'] ?? array())) {
                // A fully stateless recipe has no personal provider generation.
                // Its namespace still comes from the current registered native
                // scope, never from the candidate's old revision.
                $fact = reset($source['scopeAuthority']);
                foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'incarnation', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $field) {
                    if (($fact[$field] ?? null) !== ($context[$field] ?? null)) { throw new RuntimeException('finalization-native-owner-unqualified'); }
                }
                if ('ready' !== ($fact['scopeState'] ?? null)
                    || !self::hex($fact['scopeRevision'] ?? null)) { throw new RuntimeException('finalization-native-owner-unqualified'); }
                $revision = $fact['scopeRevision']; $authority = array();
            } else {
                if (1 !== count($authorities)) { throw new RuntimeException('finalization-native-owner-unqualified'); }
                $authority = $authorities[0];
            }
            $by_descriptor = array(); $required_tags = array();
            foreach ($candidate['fragments'] ?? array() as $fragment) {
                if (!is_array($fragment) || !self::hex($fragment['descriptor'] ?? null)
                    || isset($by_descriptor[$fragment['descriptor']])) { throw new RuntimeException('finalization-fragment-coverage'); }
                $by_descriptor[$fragment['descriptor']] = $fragment;
            }
            if (count($by_descriptor) !== count($recipe['fragments'])) { throw new RuntimeException('finalization-fragment-coverage'); }
            $deadline = $cookie_work['validUntil']; $fragments = array();
            foreach ($recipe['fragments'] as $declaration) {
                $fragment = $by_descriptor[$declaration['descriptor']] ?? null;
                if (!is_array($fragment) || ($fragment['url'] ?? null) !== $declaration['url']
                    || !self::hex($fragment['authorityNamespace'] ?? null)
                    || $fragment['authorityNamespace'] !== ($source['authorityNamespaces'][$declaration['descriptor']] ?? null)
                    || !is_int($fragment['bodyValidUntil'] ?? null) || $fragment['bodyValidUntil'] <= $now) {
                    throw new RuntimeException('finalization-fragment-expired-or-changed');
                }
                $cache = $fragment['cache'] ?? null; $identity = $fragment['identity'] ?? null;
                if (!is_array($cache) || count($cache) !== 3 || !self::hex($cache['key'] ?? null)
                    || !is_int($cache['ttl'] ?? null) || $cache['ttl'] <= 0 || !is_string($cache['tags'] ?? null)
                    || '' === $cache['tags'] || preg_match('/[\x00-\x20\x7f]/', str_replace(' ', '', $cache['tags']))
                    || !is_array($identity) || count($identity) !== 6
                    || !in_array($identity['identityState'] ?? null, array('personal', 'anonymous'), true)
                    || !array_key_exists('owner', $identity) || !self::hex($identity['identityBinding'] ?? null)
                    || !is_int($identity['validUntil'] ?? null) || $identity['validUntil'] <= $now
                    || !is_array($identity['identityInputs'] ?? null) || !is_array($identity['tags'] ?? null)
                    || !array_is_list($identity['tags'])) { throw new RuntimeException('finalization-private-claim-unqualified'); }
                if ('personal' === $identity['identityState']
                    ? (!self::hex($identity['owner']) || !$identity['tags'] || !in_array($identity['owner'], $identity['tags'], true))
                    : null !== $identity['owner']) {
                    throw new RuntimeException('finalization-identity-owner-unqualified');
                }
                $projection = ultracache_esi_cookie_input_projection($identity['identityInputs'], '');
                if (is_wp_error($projection) || !self::same($projection['inputs'], $identity['identityInputs'])) {
                    throw new RuntimeException('finalization-identity-inputs-changed');
                }
                $facts = array(); $seen = array();
                foreach ($identity['tags'] as $tag) {
                    if (!self::hex($tag) || isset($seen[$tag]) || !isset($authority[$tag])) {
                        throw new RuntimeException('finalization-identity-authority-incomplete');
                    }
                    $seen[$tag] = true; $required_tags[$tag] = true; $fact = $authority[$tag];
                    if (null !== $revision && $revision !== $fact['scopeRevision']) { throw new RuntimeException('finalization-scope-changed'); }
                    $revision = $fact['scopeRevision'];
                    $facts[] = array('tag' => $tag, 'revision' => $fact['contentRevision'] ?? $fact['revision'],
                        'generation' => $fact['generation']);
                }
                $deadline = min($deadline, $fragment['bodyValidUntil'], $identity['validUntil']);
                $cache['ttl'] = min($cache['ttl'], $fragment['bodyValidUntil'] - $now, $identity['validUntil'] - $now);
                $fragments[] = array('descriptor' => $declaration['descriptor'], 'url' => $declaration['url'], 'cache' => $cache,
                    'bodyValidUntil' => $fragment['bodyValidUntil'], 'identity' => $identity, 'authority' => $facts);
            }
            if (array_diff(array_keys($authority), array_keys($required_tags))) { throw new RuntimeException('finalization-extra-authority'); }
            if (null === $revision) { throw new RuntimeException('finalization-personal-authority-missing'); }
            $context['scopeRevision'] = $revision;
            return array('version' => 1, 'context' => $context, 'recipe' => $recipe,
                'admission' => array('binding' => $verified['binding'], 'validUntil' => $deadline,
                    'cookieWork' => $cookie_work, 'fragments' => $fragments));
        } catch (Throwable $error) { return self::error($error->getMessage()); }
    }

    private static function hex($value) { return is_string($value) && 1 === preg_match('/\A[a-f0-9]{64}\z/D', $value); }
    /** JSON object order is immaterial; scalar types and array positions are exact. */
    private static function same($left, $right)
    {
        if (!is_array($left) || !is_array($right)) { return $left === $right; }
        if (count($left) !== count($right) || array_is_list($left) !== array_is_list($right)) { return false; }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !self::same($value, $right[$key])) { return false; }
        }
        return true;
    }
    private static function error($reason)
    {
        return new WP_Error('ultracache_private_finalization', 'Private reuse finalization remains unavailable.', array('reason' => $reason));
    }

    /** Preserve real pending ownership without classifying an unknown/error by its text. */
    private static function settlement_result($source)
    {
        if (is_wp_error($source)) { return $source; }
        $reason = is_array($source) && is_string($source['reason'] ?? null)
            && preg_match('/\A[a-z][a-z0-9-]{0,95}\z/D', $source['reason']) ? $source['reason'] : 'observation-not-reported';
        if (is_array($source) && true === ($source['known'] ?? null) && 'pending' === ($source['state'] ?? null)) {
            return new WP_Error('ultracache_private_finalization_pending', 'Original execution settlement is still pending.',
                array('reason' => 'original-execution-settlement-pending:' . $reason));
        }
        return self::error('original-execution-settlement-unavailable:' . $reason);
    }
}
