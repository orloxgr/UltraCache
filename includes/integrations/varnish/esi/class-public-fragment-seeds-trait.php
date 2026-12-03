<?php
/** Public endpoint rendering shared with negotiated, request-owned native seeds. */
defined('ABSPATH') || exit;

trait Ultra_Cache_WP_Public_Fragment_Seeds_Trait
{
    /** Only the authenticated composition owner may export request-owned rows. */
    public function get_public_fragment_seed_row($url, $occurrences, array $rendered)
    {
        if (!Ultra_Cache_Varnish_Delivery::public_seed_is_declared()) {
            return new WP_Error('ultracache_public_seed_context', 'Public seeding was not negotiated.');
        }
        return $this->public_fragment_seed_row($url, $occurrences, $rendered);
    }
    /** Existing public SQL body/claim owner; a hit never receives a new deadline. */
    private function render_varnish_public_fragment(array $definition, array $context)
    {
        $token = Ultra_Cache_Varnish_ESI_Registry::instance()->create_context_token($definition['id'], $context);
        $claim = is_string($token) ? Ultra_Cache_Fragment_Cache::public_claim($token, $definition) : null;
        if (is_wp_error($claim)) {
            do_action('ultracache_esi_endpoint_error', $claim, 'public-cache-claim'); $claim = null;
        }
        $hit = is_array($claim) ? Ultra_Cache_Fragment_Cache::read($token, $claim) : null;
        if (is_wp_error($hit)) {
            do_action('ultracache_esi_endpoint_error', $hit, 'public-cache-read'); $hit = null; $claim = null;
        }
        $rendered = is_array($hit)
            ? array('output' => $hit['html'], 'containedError' => false, 'errorCode' => '', 'durationMs' => 0)
            : $this->render_varnish_esi_registered_fragment($definition, $context);
        $deadline = null; $conflict = false;
        if (is_array($hit)) {
            do_action('ultracache_esi_public_fragment_cache_hit', $definition['id'], $context, $definition);
            $deadline = $hit['deadline'];
            $definition['ttl'] = max(0, (int) floor($deadline - microtime(true)));
        } elseif (is_string($rendered['output'])) {
            do_action('ultracache_after_esi_fragment_render', $definition['id'], $context, $definition, strlen($rendered['output']));
            if (is_array($claim) && !$rendered['containedError']) {
                $after = Ultra_Cache_Fragment_Cache::public_claim($token, $definition);
                if (is_array($after) && hash_equals($claim['key'], $after['key'])) {
                    $written = Ultra_Cache_Fragment_Cache::write($token, $claim, $rendered['output']);
                    if (is_wp_error($written)) { do_action('ultracache_esi_endpoint_error', $written, 'public-cache-write'); }
                    $deadline = true === $written ? $claim['deadline'] : null;
                    $definition['ttl'] = null !== $deadline ? max(0, (int) floor($deadline - microtime(true))) : 0;
                    $conflict = false === $written;
                } else { $definition['ttl'] = 0; $conflict = true; }
            } else {
                // Disabled retention, failed storage, or a contained renderer
                // failure must not acquire lifetime through the native producer.
                $definition['ttl'] = 0;
            }
        }
        return array_merge($rendered, array('definition' => $definition, 'validUntil' => $deadline,
            'stateConflict' => $conflict, 'cacheOutcome' => is_array($hit) ? 'HIT' : (is_array($claim) ? 'MISS' : 'BYPASS')));
    }

    /** Native dispatch receives the ordinary endpoint's exact public header contract. */
    private function public_fragment_seed_row($url, $occurrences, array $rendered)
    {
        if (!empty($rendered['stateConflict'])) { return new WP_Error('state-conflict', 'The public fragment changed during rendering.'); }
        if (!is_string($rendered['output']) || !empty($rendered['containedError'])) {
            return new WP_Error('renderer-failed', 'The public fragment renderer did not complete.');
        }
        $definition = $rendered['definition'];
        $valid_until = null !== $rendered['validUntil'] ? (int) floor($rendered['validUntil']) : 0;
        $remaining = min((int) $definition['ttl'], max(0, $valid_until - time()));
        if (null !== $rendered['validUntil'] && $remaining < 1) {
            return new WP_Error('state-conflict', 'The public fragment expired before publication.');
        }
        $definition['ttl'] = $remaining;
        $hash = Ultra_Cache_Varnish_ESI_Registry::instance()->get_context_hash($definition['id'], $rendered['context']);
        $headers = $this->varnish_esi_fragment_success_headers($definition, 'public', $hash,
            strlen($rendered['output']), $rendered['durationMs'], array(), false, false, '');
        return array('url' => $url, 'occurrences' => $occurrences, 'bodyBase64' => base64_encode($rendered['output']),
            'generation' => hash('sha256', $rendered['output']), 'freshRemaining' => $remaining,
            'validUntil' => $valid_until, 'headers' => $headers);
    }

    /** One authenticated native request renders only its signed PUBLIC subset. */
    public function render_public_fragment_operation_fragments(array $manifest)
    {
        if (!Ultra_Cache_Varnish_Delivery::is_preparing() || !Ultra_Cache_Varnish_Delivery::public_seed_is_declared()) {
            return new WP_Error('ultracache_public_seed_context', 'No authenticated public fragment preparation is active.');
        }
        $rendered = array(); $failed = array();
        foreach ($manifest['fragments'] as $url => $occurrences) {
            $decoded = Ultra_Cache_Varnish_Delivery::public_fragment($url);
            $row = $decoded;
            if (!is_wp_error($decoded)) {
                $state = $this->prepare_varnish_esi_fragment_request_context($decoded['definition'], $decoded['locale'], $decoded['language']);
                $row = $state;
                if (!is_wp_error($state)) {
                    try {
                        $output = $this->render_varnish_public_fragment($decoded['definition'], $decoded['context']);
                        $output['context'] = $decoded['context'];
                        $row = $this->public_fragment_seed_row($url, $occurrences, $output);
                    } catch (Throwable $error) { $row = new WP_Error('renderer-failed', 'The public fragment renderer failed.'); }
                    finally { $this->restore_varnish_esi_fragment_request_context($state); }
                }
            }
            if (is_wp_error($row)) {
                $conflict = 'state-conflict' === $row->get_error_code();
                $failed[] = array('url' => $url, 'occurrences' => $occurrences,
                    'status' => $conflict ? 409 : 503, 'code' => $conflict ? 'state-conflict' : 'renderer-failed');
            } else { $rendered[] = $row; }
        }
        return array('renderedPublicFragments' => $rendered, 'failedPublicFragments' => $failed);
    }
}
