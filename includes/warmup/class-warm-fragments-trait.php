<?php
/** Warm only the common Ajax representations actually present in this publication. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Engine_Warm_Fragments_Trait
{
    private function warm_page_fragments($url, array $page_result, $heartbeat)
    {
        $started = microtime(true);
        $summary = array('success' => true, 'required' => false, 'selectedCount' => 0, 'warmedCount' => 0,
            'skippedCount' => 0, 'requestCount' => 0, 'durationMs' => 0, 'retryable' => false, 'message' => '');
        if (!ultracache_fragment_caching_enabled() || !ultracache_fragment_ajax_is_selected()) { return $summary; }
        $contexts = $page_result['publicCookieContexts'] ?? array(array('public_cookies' => $page_result['public_cookies'] ?? array()));
        foreach ($contexts as $context) {
            if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'fragments-context-before')) {
                return array_merge($summary, array('success' => false, 'ownershipLost' => true));
            }
            $cookies = (array) ($context['public_cookies'] ?? array());
            $path = $this->get_cache_path($url, $cookies);
            $snapshot = ultracache_page_cache_open_snapshot($path);
            $plan = is_array($snapshot) && is_string($snapshot['body'] ?? null)
                ? $this->plan_warm_fragment_requests($url, $snapshot['body'])
                : new WP_Error('warm_fragment_publication_missing', 'The published HTML is unavailable for fragment preparation.');
            if (is_wp_error($plan)) { return $this->warm_fragment_failure($summary, $plan, $started); }
            $summary['selectedCount'] += $plan['selectedCount'];
            $summary['skippedCount'] += $plan['skippedCount'];
            $summary['required'] = $summary['selectedCount'] > 0;
            foreach ($plan['requests'] as $request) {
                if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'fragments-request-before')) {
                    return array_merge($summary, array('success' => false, 'ownershipLost' => true));
                }
                $response = $this->request_warm_fragment($request, $cookies);
                ++$summary['requestCount'];
                if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'fragments-request-after')) {
                    return array_merge($summary, array('success' => false, 'ownershipLost' => true));
                }
                if (is_wp_error($response)) { return $this->warm_fragment_failure($summary, $response, $started); }
                if ('anonymous' === $request['scope']) {
                    $body = json_decode(wp_remote_retrieve_body($response), true);
                    $expected = array_fill_keys($request['fragments'], false);
                    if (!is_array($body) || 1 !== ($body['schemaVersion'] ?? null) || !is_array($body['results'] ?? null)) {
                        return $this->warm_fragment_failure($summary, new WP_Error('warm_fragment_response_invalid', 'The fragment response is invalid.'), $started);
                    }
                    foreach ($body['results'] as $item) {
                        $fragment = is_array($item) ? ($item['url'] ?? '') : '';
                        if (!is_string($fragment) || !array_key_exists($fragment, $expected) || $expected[$fragment]
                            || 200 !== ($item['status'] ?? null) || !is_string($item['html'] ?? null)
                            || 'anonymous' !== ($item['cacheScope'] ?? null)) {
                            return $this->warm_fragment_failure($summary, new WP_Error('warm_fragment_cache_unconfirmed',
                                'A common fragment was delivered without confirmed anonymous cache retention.'), $started);
                        }
                        $expected[$fragment] = true;
                    }
                    if (in_array(false, $expected, true)) {
                        return $this->warm_fragment_failure($summary, new WP_Error('warm_fragment_response_incomplete', 'A required common fragment was not prepared.'), $started);
                    }
                    $summary['warmedCount'] += count($expected);
                } else {
                    // Verify the normal endpoint's next lookup, not just its first successful render.
                    $verified = $this->request_warm_fragment($request, array());
                    ++$summary['requestCount'];
                    if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'fragments-public-verified')) {
                        return array_merge($summary, array('success' => false, 'ownershipLost' => true));
                    }
                    if (is_wp_error($verified)) { return $this->warm_fragment_failure($summary, $verified, $started); }
                    $connection = Ultra_Cache_WP::get_varnish_cli_settings();
                    $hit = empty($connection['enabled'])
                        ? 'HIT' === wp_remote_retrieve_header($verified, 'x-ultracache-fragment-cache')
                        : '' !== (string) wp_remote_retrieve_header($verified, 'x-varnish')
                            && 'HIT' === wp_remote_retrieve_header($verified, 'x-cache');
                    $remaining = (int) wp_remote_retrieve_header($verified, 'x-ultracache-esi-ttl')
                        - (int) wp_remote_retrieve_header($verified, 'age');
                    if (!$hit || $remaining < 1 || 'public' !== wp_remote_retrieve_header($verified, 'x-ultracache-esi-scope')
                        || $request['component'] !== wp_remote_retrieve_header($verified, 'x-ultracache-esi-fragment')
                        || '' !== (string) wp_remote_retrieve_header($verified, 'x-ultracache-esi-error-contained')
                        || wp_remote_retrieve_body($response) !== wp_remote_retrieve_body($verified)) {
                        return $this->warm_fragment_failure($summary, new WP_Error('warm_fragment_cache_unconfirmed', 'The public fragment did not produce a fresh cache HIT.'), $started);
                    }
                    ++$summary['warmedCount'];
                }
            }
            $current = ultracache_page_cache_open_snapshot($path);
            if (!is_array($current) || !is_string($current['body'] ?? null)
                || !hash_equals(hash('sha256', $snapshot['body']), hash('sha256', $current['body']))) {
                return $this->warm_fragment_failure($summary, new WP_Error('warm_fragment_publication_changed', 'The page publication changed during fragment preparation.'), $started);
            }
        }
        $summary['durationMs'] = (int) round((microtime(true) - $started) * 1000);
        if ($summary['required']) {
            $summary['message'] = sprintf(__('Prepared %d common fragment representations.', 'ultracache'), $summary['warmedCount']);
        }
        if ($summary['skippedCount']) {
            $summary['message'] .= ' ' . sprintf(__('%d dynamic or private-only fragment descriptors remain on demand.', 'ultracache'), $summary['skippedCount']);
        }
        return $summary;
    }

    private function warm_fragment_failure(array $summary, WP_Error $error, $started)
    {
        return array_merge($summary, array('success' => false, 'required' => true, 'retryable' => true,
            'failureClass' => $error->get_error_code(), 'message' => $error->get_error_message(),
            'durationMs' => (int) round((microtime(true) - $started) * 1000)));
    }

    private function request_warm_fragment(array $request, array $cookies)
    {
        $target = ultracache_get_configured_site_origin() . $request['url'];
        $headers = array('Accept' => 'anonymous' === $request['scope'] ? 'application/json' : 'text/html',
            'Cache-Control' => 'no-cache');
        if ('anonymous' === $request['scope'] && $cookies) { $headers['Cookie'] = ultracache_page_cache_public_cookie_header($cookies); }
        $response = ultracache_safe_loopback_remote_request($target, array('method' => 'GET', 'timeout' => 0,
            'redirection' => 0, 'sslverify' => $this->should_verify_loopback_ssl($target), 'headers' => $headers,
            'cookies' => array(), 'user-agent' => 'Mozilla/5.0 (compatible; UltraCache-Warm/' . ULTRACACHE_VERSION
                . '; +https://wordpress.org)'), 'warm_page_fragments');
        if (is_wp_error($response)) { return $response; }
        if (200 !== (int) wp_remote_retrieve_response_code($response)) {
            return new WP_Error('warm_fragment_http_failed', sprintf(__('Fragment preparation returned HTTP %d.', 'ultracache'), wp_remote_retrieve_response_code($response)));
        }
        return $response;
    }

    /** Selection is based on registered contracts, never cookie names or guessed page regions. */
    private function plan_warm_fragment_requests($url, $html)
    {
        $placement = $this->inspect_fragment_placements($url, $html);
        if (is_wp_error($placement)) { return $placement; }
        $plan = array('requests' => array(), 'selectedCount' => 0, 'skippedCount' => 0); $private = array();
        foreach (array('public', 'private') as $scope) {
            foreach ($placement[$scope] as $relative => $component) {
                $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($component);
                if ((int) $definition['ttl'] < 1 || ($scope === 'private' && empty($definition['guest_public']))) { ++$plan['skippedCount']; continue; }
                ++$plan['selectedCount'];
                if ($scope === 'public') { $plan['requests'][] = array('url' => $relative, 'scope' => 'public', 'component' => $component); }
                else { $private[] = $relative; }
            }
        }
        if ($private) {
            $selected = Ultra_Cache_Varnish_Delivery::select_fragment_batch($placement['batchToken'], $private);
            if (is_wp_error($selected)) { return $selected; }
            array_unshift($plan['requests'], array('url' => $selected['url'], 'scope' => 'anonymous', 'fragments' => $private));
        }
        return $plan;
    }
}
