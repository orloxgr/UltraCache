<?php
/** Operation-local public contexts over the existing publication/collector owners. */
if (!defined('ABSPATH')) { exit; }

/** Unwind native publication/queue owners at a completed HTTP work boundary. */
class Ultra_Cache_Warm_Step_Complete extends RuntimeException {}

trait Ultra_Cache_Engine_Warm_Public_Contexts_Trait
{
    /** Private cursor belongs to the existing dashboard SQL action, not a new queue. */
    public function warm_page_pipeline_step($url, array $args, array $state = array())
    {
        $identity_args = $args;
        unset($identity_args['_queue_lease_heartbeat']);
        $identity = hash('sha256', wp_json_encode(array($url, $identity_args, $this->get_settings())));
        if (!$state) {
            $contexts = $this->select_warm_public_contexts($url, $args);
            if (is_wp_error($contexts)) { throw new RuntimeException($contexts->get_error_message()); }
            return array('done' => false, 'state' => array('identity' => $identity,
                'generation' => Ultra_Cache_WP::get_warmup_generation(), 'cutoff' => microtime(true),
                'contexts' => $contexts, 'html' => array(), 'varnish' => array()), 'phase' => 'html');
        }
        if (($state['identity'] ?? '') !== $identity
            || ($state['generation'] ?? null) !== Ultra_Cache_WP::get_warmup_generation()) {
            throw new RuntimeException('Warm continuation was retired by a cache purge or changed settings. Start a new Warm.');
        }
        $previous_heartbeat = $args['_queue_lease_heartbeat'] ?? null;
        $generation = $state['generation'];
        // Flush All can retire a unit while its source HTTP request is active,
        // not only between POSTs. Reuse the existing stage/publication heartbeat
        // so the old cursor cannot republish after that boundary.
        $args['_queue_lease_heartbeat'] = static function ($stage) use ($previous_heartbeat, $generation) {
            return $generation === Ultra_Cache_WP::get_warmup_generation()
                && (!is_callable($previous_heartbeat) || false !== $previous_heartbeat($stage))
                && $generation === Ultra_Cache_WP::get_warmup_generation();
        };
        $args['_warm_step_state'] = $state;
        $args['_warm_step_checkpoint'] = static function ($phase, $key, array $value, $yield = true) use (&$state) {
            $state[$phase][$key] = $value;
            if ($yield) { throw new Ultra_Cache_Warm_Step_Complete($phase); }
        };
        try {
            $result = $this->warm_page_pipeline($url, $args);
            return array('done' => true, 'state' => $state, 'result' => $result, 'phase' => 'complete');
        } catch (Ultra_Cache_Warm_Step_Complete $yield) {
            return array('done' => false, 'state' => $state, 'phase' => $yield->getMessage());
        }
    }

    private function normalize_warm_public_cookies(array $values)
    {
        return ultracache_page_cache_reproject_public_cookies($values,
            (array) ($this->get_settings()['cookie_policy_rules'] ?? array()));
    }

    /** Select before purge. Retain values only; a new render must obtain new source proof. */
    private function select_warm_public_contexts($url, array $args)
    {
        if (array_key_exists('public_cookies', $args)) {
            $values = is_array($args['public_cookies']) ? $this->normalize_warm_public_cookies($args['public_cookies']) : false;
            return false === $values ? new WP_Error('warm_public_context_invalid', 'The requested public cookie context is invalid.') : array($values);
        }
        // The ordinary no-cookie request still lets a real issuer resolve its default.
        $contexts = array('default' => null);
        if (!ultracache_page_cache_has_cookie_variants((array) ($this->get_settings()['cookie_policy_rules'] ?? array()))) {
            return array_values($contexts);
        }
        $url = $this->normalize_url($url);
        // Cache deletion removes HTML and native aliases, but observed public
        // choices remain in their existing SQL owner. Reproject every tuple
        // under the active policy and obtain entirely new publication proof.
        $family = $this->public_cookie_family_path($this->get_cache_path($url, array()));
        try { $observed = null === $family ? array() : Ultra_Cache_HTML_Route_Store::entries($family, false); }
        catch (Throwable $error) {
            return new WP_Error('warm_public_context_read_failed', 'Known public cookie contexts could not be read. ' . $error->getMessage());
        }
        foreach ($observed as $values) {
            $values = $this->normalize_warm_public_cookies($values);
            if (false === $values) { return new WP_Error('warm_public_context_invalid', 'An observed public cookie context is invalid.'); }
            if ($values) { $contexts[ultracache_page_cache_cookie_variant_key($values)] = $values; }
        }
        foreach ($this->get_cache_paths_for_url($url) as $file) {
            if (!is_file($file)) { continue; }
            $metadata = ultracache_page_cache_read_metadata($file);
            if (!is_array($metadata) || !array_key_exists('public_cookies', $metadata)) { continue; }
            if (!is_array($metadata['public_cookies'])) {
                return new WP_Error('warm_public_context_invalid', 'The published public cookie context is invalid.');
            }
            $values = $metadata['public_cookies'];
            // Publication inputs must describe this exact physical family.
            // They request a new render, never reuse of old source proof.
            $bucket = $this->infer_html_representation_from_cache_path($file);
            if (wp_normalize_path($this->get_cache_path($url, $values)) !== wp_normalize_path($file)) { continue; }
            $values = $this->normalize_warm_public_cookies($values);
            if (false === $values) { return new WP_Error('warm_public_context_invalid', 'An observed public cookie context is invalid.'); }
            if ($values) { $contexts[ultracache_page_cache_cookie_variant_key($values)] = $values; }
        }
        return array_values($contexts);
    }

    /** Bind proxy verification to the actual selected publication, never a response marker alone. */
    private function warm_public_parent_binding($url, array $cookies)
    {
        $snapshot = ultracache_page_cache_open_snapshot($this->get_cache_path($url, $cookies));
        if (!is_array($snapshot) || !is_string($snapshot['body'] ?? null)) { return array(); }
        $esi = (array) ($snapshot['metadata']['esi'] ?? array());
        $private_count = (int) ($esi['privateCount'] ?? 0);
        $fragments = Ultra_Cache_Varnish_Delivery::publication_private_fragments($snapshot['body'], $private_count);
        if (is_wp_error($fragments)) { return array(); }
        return array('bodyHash' => hash('sha256', $snapshot['body']),
            'esiFragmentCount' => (int) ($esi['fragmentCount'] ?? 0),
            'esiPrivateCount' => $private_count);
    }

    /** One HTML stage, with every selected tuple processed by the normal writer. */
    private function warm_selected_public_contexts($url, array $args)
    {
        $contexts = $args['_warm_public_contexts']; unset($args['_warm_public_contexts']);
        $results = array(); $prepared = array(); $requests = array(); $files = array(); $cached = array(); $failed = null;
        foreach ($contexts as $position => $values) {
            $key = null === $values ? 'default' : ultracache_page_cache_cookie_variant_key($values);
            if (isset($prepared[$key])) {
                $requests[$key] = array('public_cookies' => $values ?? array(), 'buckets' => $prepared[$key]['buckets'],
                    'publicParentBinding' => $prepared[$key]['publicParentBinding']);
                continue;
            }
            $selected = $args;
            if (null !== $values) { $selected['public_cookies'] = $values; }
            $result = $args['_warm_step_state']['html'][$position] ?? null;
            if (null === $result) {
                $result = $this->warm_url($url, $selected);
                if (!empty($result['success']) && is_callable($args['_warm_step_checkpoint'] ?? null)) {
                    $result['_stepParentBinding'] = $this->warm_public_parent_binding($url, (array) ($result['public_cookies'] ?? array()));
                    ($args['_warm_step_checkpoint'])('html', $position, $result);
                }
            } elseif (empty($result['_stepParentBinding']) || $result['_stepParentBinding'] !==
                $this->warm_public_parent_binding($url, (array) ($result['public_cookies'] ?? array()))) {
                return array('success' => false, 'failureClass' => 'warm-publication-changed',
                    'message' => 'A completed HTML publication changed before Warm continuation. Start a new Warm.');
            }
            unset($result['_stepParentBinding']);
            if (empty($result['success']) && is_callable($args['_warm_step_checkpoint'] ?? null)) { return $result; }
            $results[] = $result;
            $files = array_merge($files, (array) ($result['files'] ?? array()));
            $cached = array_merge($cached, (array) ($result['cachedBuckets'] ?? array()));
            if (empty($result['success'])) {
                if (null === $failed || !empty($result['terminal']) || !empty($result['ownershipLost'])) { $failed = $result; }
                if (!empty($result['ownershipLost'])) { break; }
                continue;
            }
            $actual = $result['public_cookies'] ?? array();
            $prepared[ultracache_page_cache_cookie_variant_key($actual)] = array('public_cookies' => $actual,
                'buckets' => (array) ($result['buckets'] ?? array()), 'files' => (array) ($result['files'] ?? array()),
                'publicParentBinding' => $this->warm_public_parent_binding($url, $actual));
            $requests[$key] = array('public_cookies' => $values ?? array(), 'buckets' => (array) ($result['buckets'] ?? array()),
                'publicParentBinding' => $prepared[ultracache_page_cache_cookie_variant_key($actual)]['publicParentBinding']);
        }
        $result = $failed ?? ($results[0] ?? array('success' => false, 'message' => 'No public context was prepared.'));
        $result['success'] = null === $failed && count($results) > 0;
        $result['cached'] = $result['success'];
        $result['files'] = array_values(array_unique($files));
        $result['cachedBuckets'] = array_values(array_unique($cached));
        $result['publicCookieContexts'] = array_values($prepared);
        // Proxy lookup starts from the incoming tuple, which can resolve to a
        // different publication after the application's real cookie issuers run.
        $result['publicCookieRequests'] = array_values($requests);
        $result['publicContextCount'] = count($contexts);
        $result['publicContextsPrepared'] = count($prepared);
        // Preserve evidence from every context. In particular, one successful
        // CSS build or origin refresh cannot cover a different failed family.
        $result['sourceRenderCount'] = 0;
        $result['forceRefreshDetails'] = array();
        $result['forceRefreshReachedBucketCount'] = 0;
        $result['forceRefreshExpectedBucketCount'] = 0;
        $result['publicContextResults'] = array();
        $css = null; $css_rank = -1;
        $result['dependencyWarnings'] = $result['responseCookieNames'] = array();
        foreach ($results as $child) {
            $digest = ultracache_page_cache_cookie_variant_key((array) ($child['public_cookies'] ?? array()));
            $result['sourceRenderCount'] += (int) ($child['sourceRenderCount'] ?? 0);
            $result['dependencyWarnings'] = array_merge($result['dependencyWarnings'], (array) ($child['dependencyWarnings'] ?? array()));
            $result['responseCookieNames'] = array_merge($result['responseCookieNames'], (array) ($child['responseCookieNames'] ?? array()));
            $result['forceRefreshReachedBucketCount'] += (int) ($child['forceRefreshReachedBucketCount'] ?? 0);
            $result['forceRefreshExpectedBucketCount'] += (int) ($child['forceRefreshExpectedBucketCount'] ?? 0);
            foreach ((array) ($child['forceRefreshDetails'] ?? array()) as $detail) {
                $detail['publicContext'] = $digest; $result['forceRefreshDetails'][] = $detail;
            }
            $result['publicContextResults'][] = array('publicContext' => $digest,
                'success' => !empty($child['success']), 'failureClass' => (string) ($child['failureClass'] ?? ''),
                'cachedBuckets' => (array) ($child['cachedBuckets'] ?? array()),
                'failedBuckets' => (array) ($child['failedBuckets'] ?? array()));
            if (isset($child['cssBundle'])) {
                $candidate = $child['cssBundle'];
                $rank = !empty($candidate['success']) ? 1 : (!empty($candidate['skipped']) && empty($candidate['retryable']) ? 0 : 2);
                if ($rank > $css_rank) { $css = $candidate; $css_rank = $rank; }
            }
        }
        $result['dependencyWarnings'] = array_values(array_unique($result['dependencyWarnings']));
        $result['responseCookieNames'] = array_values(array_unique($result['responseCookieNames']));
        if (null !== $css) { $result['cssBundle'] = $css; }
        if (!empty($args['force_refresh'])) {
            $result['forceRefreshRequested'] = true;
            $result['forceRefreshReachedOrigin'] = $result['success'] && $result['forceRefreshExpectedBucketCount'] > 0
                && $result['forceRefreshReachedBucketCount'] === $result['forceRefreshExpectedBucketCount'];
        }
        if ($result['success'] && count($prepared) > 1) {
            $result['message'] = sprintf(__('Cached %d public cookie contexts.', 'ultracache'), count($prepared));
        }
        return $result;
    }
}
