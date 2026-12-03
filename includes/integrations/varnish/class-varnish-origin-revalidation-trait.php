<?php
/**
 * Authenticated Varnish-to-WordPress origin revalidation contract.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Origin_Revalidation_Trait
{
    /**
     * Return the origin-revalidation contract and latest result.
     *
     * @return array
     */
    public static function get_varnish_origin_revalidation_status()
    {
        $two_stage = self::get_varnish_two_stage_refill_status();
        $applicable = !empty($two_stage['applicable']);
        $available = !empty($two_stage['available']);
        $status = sanitize_key((string) ($two_stage['status'] ?? 'untested'));
        if ($available) {
            $status = 'verified';
        }

        return array(
            'applicable' => $applicable,
            'requiredForSoftPurge' => true,
            'verified' => $available,
            'status' => $status,
            'testedAt' => absint($two_stage['testedAt'] ?? 0),
            'reachedBucketCount' => absint($two_stage['reachedBucketCount'] ?? 0),
            'expectedBucketCount' => absint($two_stage['expectedBucketCount'] ?? 0),
            'message' => self::sanitize_varnish_string((string) ($two_stage['message'] ?? '')),
        );
    }

    /**
     * Run an authenticated force-refresh and prove that every active HTML
     * bucket reached the WordPress engine rather than being served by Varnish.
     *
     * @param string $url                    Local public URL.
     * @param bool   $capability_probe_only Whether an explicit capability probe may run independently of the active runtime strategy.
     * @return array
     */
    protected static function run_varnish_origin_revalidation_contract_test($url, $capability_probe_only = false)
    {
        if (!$capability_probe_only && !self::is_varnish_origin_revalidation_applicable()) {
            return self::get_varnish_origin_revalidation_status();
        }

        $origin_result = $capability_probe_only
            ? self::probe_varnish_origin_revalidation_canary()
            : self::perform_varnish_origin_refresh($url);
        $status = self::assess_varnish_origin_refresh_result(is_array($origin_result) ? $origin_result : array());
        if ($capability_probe_only) { $status['message'] = $origin_result['message']; }
        self::set_varnish_two_stage_refill_status($status);

        $contract = self::get_varnish_origin_revalidation_status();
        if ($capability_probe_only) {
            $contract['applicable'] = true;
            $contract['originProbe'] = $origin_result['originProbe'];
        }
        $contract['verified'] = !empty($status['available']);
        $contract['status'] = !empty($status['available']) ? 'verified' : sanitize_key((string) ($status['status'] ?? 'inconclusive'));
        $contract['testedAt'] = absint($status['testedAt'] ?? time());
        $contract['reachedBucketCount'] = absint($status['reachedBucketCount'] ?? 0);
        $contract['expectedBucketCount'] = absint($status['expectedBucketCount'] ?? 0);
        $contract['message'] = self::sanitize_varnish_string((string) ($status['message'] ?? ''));

        return $contract;
    }

    /** Prove authenticated origin reachability without rendering a normal page. */
    private static function probe_varnish_origin_revalidation_canary()
    {
        $policy = ultracache_get_html_cache_policy();
        $buckets = $policy['buckets'];
        $token = ultracache_create_runtime_control_token();
        if ('' === $token) { throw new RuntimeException('The origin probe could not authenticate its internal request.'); }
        $identifier = self::generate_varnish_canary_identifier();
        $result = array('success' => false, 'forceRefreshRequested' => true,
            'forceRefreshReachedBucketCount' => 0, 'forceRefreshExpectedBucketCount' => count($buckets),
            'forceRefreshDetails' => array(), 'originProbe' => array('scope' => 'controlled-wordpress-canary', 'attempts' => array()));
        try {
            $canary = self::write_varnish_canary_generation($identifier, 1);
            if (is_wp_error($canary)) { throw new RuntimeException($canary->get_error_message()); }
            foreach ($buckets as $bucket) {
                $expected_hash = hash('sha256', $canary['body']);
                $verified = false;
                foreach (array('application-path' => $canary['applicationUrl'], 'application-query' => $canary['queryUrl']) as $route => $url) {
                    $request_url = add_query_arg(array('ultracache_revalidate' => '1', 'ultracache_rt' => $token,
                        'ultracache_rv' => str_replace('-', '', wp_generate_uuid4())), $url);
                    $started = microtime(true);
                    $response = ultracache_safe_loopback_remote_request($request_url, array(
                        'method' => 'GET', 'timeout' => ultracache_get_php_max_execution_time_seconds(),
                        'redirection' => 0, 'cookies' => array(),
                        'user-agent' => 'Mozilla/5.0 (compatible; UltraCache-Warm/' . ULTRACACHE_VERSION . '; +https://wordpress.org)',
                        'headers' => array('Accept' => ultracache_get_html_request_accept(), 'Accept-Encoding' => 'identity',
                            'PageSpeed' => 'off', 'ModPagespeed' => 'off',
                            'X-UltraCache-Warm' => '1', 'X-UltraCache-Internal-Request' => '1',
                            'X-UltraCache-Warm-Source' => 'raw-v1', 'X-UltraCache-Force-Refresh' => '1',
                            'X-UltraCache-Revalidate' => '1', 'X-UltraCache-Runtime-Token' => $token,
                            'X-UltraCache-VCL-Signature' => ultracache_get_varnish_revalidation_vcl_signature(),
                            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0', 'Pragma' => 'no-cache')),
                        'varnish_origin_revalidation_probe');
                    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
                    $marker = is_wp_error($response) ? '' : strtolower(trim((string) wp_remote_retrieve_header($response, 'x-ultra-cache-force-refresh')));
                    $body_hash = is_wp_error($response) ? '' : hash('sha256', wp_remote_retrieve_body($response));
                    $verified = 200 === $code && 'wp-engine' === $marker && $expected_hash === $body_hash;
                    $error = is_wp_error($response)
                        ? str_replace(array($token, rawurlencode($token)), '[redacted]', $response->get_error_message()) : '';
                    $result['originProbe']['attempts'][] = array('bucket' => $bucket, 'route' => $route,
                        'httpCode' => $code, 'marker' => sanitize_text_field($marker),
                        'expectedBodySha256' => $expected_hash, 'bodySha256' => $body_hash, 'verified' => $verified,
                        'durationMs' => (int) round((microtime(true) - $started) * 1000), 'error' => $error);
                    if ($verified) { ++$result['forceRefreshReachedBucketCount']; break; }
                }
                $result['forceRefreshDetails'][] = array('bucket' => $bucket, 'reachedOrigin' => $verified);
            }
        } finally {
            $result['originProbe']['cleanupSuccess'] = self::delete_varnish_canary($identifier);
        }
        $result['success'] = $result['forceRefreshReachedBucketCount'] === count($buckets);
        $result['message'] = $result['success']
            ? self::maybe_translate_sprintf('Authenticated canary requests reached the WordPress engine for %d active HTML variant(s).', count($buckets))
            : self::maybe_translate_sprintf('Authenticated origin canary verification reached %d of %d active HTML variants. See the actual request results.', $result['forceRefreshReachedBucketCount'], count($buckets));
        if (!$result['success']) {
            Ultra_Cache_Error_History::record('varnish', 'origin_revalidation_probe_failed', $result['message'],
                array('stage' => 'origin-revalidation', 'observations' => $result['originProbe']['attempts']));
        }
        return $result;
    }
}
