<?php
/**
 * Affected-page Varnish refill and manual prewarm helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Refill_Trait
{
    /**
     * Whether successful targeted invalidations should enqueue affected-page refills.
     *
     * @return bool
     */
    private static function should_refill_after_targeted_varnish_invalidation()
    {
        $settings = self::get_dashboard_settings();
        if (empty($settings['pageCacheEnabled']) || !self::is_varnish_runtime_enabled($settings)) {
            return false;
        }

        $varnish_settings = self::get_varnish_cli_settings();
        $strategy = self::get_varnish_invalidation_strategy_status($varnish_settings);
        return !empty($varnish_settings['refillAfterTargetedInvalidation'])
            || 'soft' === (string) ($strategy['effective'] ?? '');
    }

    /**
     * Whether any site warm-up path should populate Varnish for the same page.
     *
     * Dashboard manual jobs, cron jobs, and warm-after-flush jobs share the
     * central Automation & Scheduling pipeline. Varnish joins automatically
     * when its exact runtime path is currently verified.
     *
     * @return bool
     */
    private static function should_warm_varnish_during_site_warmup()
    {
        $settings = self::get_dashboard_settings();
        $varnish_settings = self::get_varnish_cli_settings();
        if (empty($settings['pageCacheEnabled']) || !self::is_varnish_runtime_enabled($settings)
            || empty($varnish_settings['warmWithSiteWarmup'])) {
            return false;
        }

        $runtime_plan = self::plan_varnish_runtime_operation('targeted', array(
            'strategyOverride' => 'hard',
        ));

        return !empty($runtime_plan['canExecute']);
    }

    /**
     * Expose the shared switch decision to the cron/site warm orchestrator.
     *
     * @return bool
     */
    public static function should_include_varnish_in_site_warmup()
    {
        return self::should_warm_varnish_during_site_warmup();
    }

    /**
     * Return the Varnish warm plan shared by every site warm-up path.
     *
     * @return array
     */
    public static function get_site_warm_varnish_plan()
    {
        if (empty(self::get_dashboard_settings()['pageCacheEnabled'])) {
            return array('enabled' => false, 'buckets' => array(),
                'runtimeOutcome' => 'disabled', 'runtimeStrategy' => 'none',
                'message' => self::maybe_translate('Varnish refill is skipped while Serve cached pages is OFF. Explicit Warm can still prepare local HTML.'));
        }
        if (!self::should_warm_varnish_during_site_warmup()) {
            $settings = self::get_dashboard_settings();
            $runtime_plan = self::plan_varnish_runtime_operation('targeted', array(
                'strategyOverride' => 'hard',
            ));
            $varnish_settings = self::get_varnish_cli_settings();
            $message = !self::is_varnish_runtime_enabled($settings) || empty($varnish_settings['warmWithSiteWarmup'])
                ? self::maybe_translate('Varnish warm-up is unavailable because the Varnish connection is not active.')
                : self::maybe_translate('Varnish site warm-up is paused because exact invalidation is not verified for every configured endpoint.');
            if (!empty($runtime_plan['reason'])) {
                $message .= ' ' . (string) $runtime_plan['reason'];
            }

            return array(
                'enabled' => false,
                'buckets' => array(),
                'runtimeOutcome' => sanitize_key((string) ($runtime_plan['plannedOutcome'] ?? 'unsupported')),
                'runtimeStrategy' => sanitize_key((string) ($runtime_plan['selectedStrategy'] ?? 'none')),
                'message' => self::sanitize_varnish_string($message),
            );
        }

        $settings = self::get_varnish_cli_settings();
        if (empty($settings['support']['available']) || empty($settings['servers'])) {
            return array(
                'enabled' => false,
                'buckets' => array(),
                'message' => self::maybe_translate('Varnish is enabled but no usable endpoint is configured.'),
            );
        }

        $dashboard_settings = self::get_dashboard_settings();
        $policy = function_exists('ultracache_get_html_cache_policy')
            ? ultracache_get_html_cache_policy()
            : array('buckets' => array('html'));
        $buckets = array_values(array_intersect(array('html'), (array) ($policy['buckets'] ?? array('html'))));
        if (empty($buckets)) {
            $buckets = array('html');
        }

        return array(
            'enabled' => true,
            'buckets' => $buckets,
            'message' => self::maybe_translate_sprintf('Site warm-up will populate %d Varnish HTML variant(s).', count($buckets)),
        );
    }

    /**
     * Remove the current public object before a site warm refills Varnish.
     *
     * @param string $url     Canonical local page URL.
     * @param string $context Warm source.
     * @return array
     */
    private static function invalidate_varnish_before_warm_refill($url, $context = 'manual')
    {
        $url = esc_url_raw((string) $url);
        $context = sanitize_key((string) $context);
        if ('' === $url || !method_exists(static::class, 'varnish_invalidate_url_before_warm_refill')) {
            return array(
                'success' => false,
                'retryable' => false,
                'terminal' => true,
                'failureClass' => 'varnish-invalidation-unavailable',
                'message' => self::maybe_translate('Exact Varnish invalidation is unavailable before refill.'),
            );
        }

        $claim = self::claim_varnish_invalidation_for_warm($url);
        if (empty($claim['success'])) { return $claim; }
        $claimed_row = (array) ($claim['row'] ?? array());
        $settings = self::get_varnish_cli_settings();
        $diagnostic_refill = 'diagnostic' === $context
            && method_exists(static::class, 'is_varnish_capability_probe_authorized')
            && self::is_varnish_capability_probe_authorized('refill', array(
                'strategy' => 'refill',
                'requestedScope' => 'html-variants',
                'endpoints' => (array) ($settings['servers'] ?? array()),
                'urls' => array($url),
            ));
        $exact_probe_token = '';
        if ($diagnostic_refill) {
            $exact_probe_token = self::begin_varnish_capability_probe(array(
                'operation' => 'targeted',
                'strategy' => ('admin' === self::sanitize_varnish_mode($settings['mode'] ?? 'http')
                    || 'BAN' === strtoupper((string) ($settings['method'] ?? 'BAN')))
                    ? 'exact-ban'
                    : 'exact-purge',
                'requestedScope' => 'exact-url',
                'endpoints' => (array) ($settings['servers'] ?? array()),
                'urls' => array($url),
            ));
        }
        try {
            $result = self::varnish_invalidate_url_before_warm_refill($url, $context);
        } catch (Throwable $error) {
            if ($claimed_row) { self::release_varnish_queue_operation_claim($claimed_row, 'Foreground exact invalidation did not finish.', 0); }
            throw $error;
        } finally {
            if ('' !== $exact_probe_token) {
                self::end_varnish_capability_probe($exact_probe_token);
            }
        }
        $url_results = is_array($result['urlResults'] ?? null) ? $result['urlResults'] : array();
        $first_url_result = !empty($url_results) ? reset($url_results) : array();
        $url_result = isset($url_results[$url]) && is_array($url_results[$url])
            ? $url_results[$url]
            : (is_array($first_url_result) ? $first_url_result : array());
        $success = !empty($result['success']);
        $retryable = !$success && !empty($url_result['retryable']);
        $queue_commit = array();
        if ($claimed_row) {
            if ($success) {
                $queue_commit = self::commit_varnish_queue_operation_outcome($claimed_row, array(
                    'status' => 'done', 'resultLevel' => 'success',
                    'message' => self::maybe_translate('The foreground warm completed this exact invalidation before refilling its public object.'),
                ));
                if (empty($queue_commit['success']) || !empty($queue_commit['requeued'])) {
                    if (empty($queue_commit['success'])) {
                        self::release_varnish_queue_operation_claim($claimed_row, 'The foreground invalidation outcome could not be saved; retry the queued operation.', 0);
                    }
                    return array('success' => false, 'retryable' => true, 'terminal' => false, 'deferred' => true,
                        'nextAttemptAt' => time() + 1,
                        'failureClass' => !empty($queue_commit['requeued']) ? 'varnish-newer-invalidation' : 'varnish-queue-write',
                        'message' => !empty($queue_commit['requeued'])
                            ? self::maybe_translate('A newer change arrived during exact invalidation; its queued invalidation is preserved before refill.')
                            : self::maybe_translate('Exact invalidation completed, but its durable queue outcome could not be confirmed.'),
                        'queueOutcome' => $queue_commit);
                }
            } else { self::release_varnish_queue_operation_claim($claimed_row, 'Foreground exact invalidation failed; the queued operation remains pending.', 0); }
        }

        $summary = $result;
        unset($summary['urlResults'], $summary['rejections']);

        return array(
            'success' => $success,
            'retryable' => $retryable,
            'terminal' => !$success && !$retryable,
            'failureClass' => $success ? '' : 'varnish-invalidation-failed',
            'message' => $success
                ? self::maybe_translate('Exact Varnish URL invalidation completed before refill.')
                : trim(self::maybe_translate('Varnish refill stopped because exact URL invalidation failed.')
                    . ' ' . (string) ($url_result['message'] ?? $result['message'] ?? '')),
            'requestCount' => max(0, (int) ($result['requestCount'] ?? 0)),
            'details' => $summary,
            'queueOutcome' => $queue_commit,
        );
    }

    /**
     * Queue eligible URLs for a persistent UltraCache rebuild and Varnish refill.
     *
     * @param array  $urls                     Candidate local URLs.
     * @param string $reason                   Refill source.
     * @param bool   $requires_verified_origin Whether the strict origin contract is required.
     * @param bool   $force                    Whether this bounded system refill bypasses the targeted-refill toggle.
     * @return array
     */
    private static function queue_varnish_refill_urls(array $urls, $reason = 'targeted-invalidation', $requires_verified_origin = false, $force = false)
    {
        $result = array(
            'success' => false,
            'queued' => false,
            'queuedUrlCount' => 0,
            'reason' => sanitize_key((string) $reason),
            'pipeline' => 'shared-page-warm',
        );
        if (!$force && !self::should_refill_after_targeted_varnish_invalidation()) {
            $result['message'] = self::maybe_translate('Affected-page Varnish refill is unavailable for the current connection or capability state.');
            return $result;
        }
        if (!method_exists(static::class, 'enqueue_targeted_warm_pipeline_urls')) {
            $result['message'] = self::maybe_translate('The shared page warm pipeline is unavailable.');
            return $result;
        }

        $queued = self::enqueue_targeted_warm_pipeline_urls(
            $urls,
            (bool) $requires_verified_origin,
            sanitize_key((string) $reason)
        );
        return array_merge($result, is_array($queued) ? $queued : array());
    }

    /**
     * Return request arguments for one public Varnish refill request.
     *
     * @param string $bucket UltraCache HTML variant bucket.
     * @return array
     */
    private static function get_varnish_refill_request_args( array $public_cookies = array())
    {
        $accept = function_exists('ultracache_get_html_request_accept')
            ? ultracache_get_html_request_accept()
            : 'text/html,application/xhtml+xml';

        // Origin HTML was prepared by the warm pipeline. Populate the public
        // cache as a visitor would; internal warm headers can force proxy PASS.
        $headers = array(
            'Accept' => $accept,
            'PageSpeed' => 'off',
            'ModPagespeed' => 'off',
        );

        if ($public_cookies) {
            $current = ultracache_page_cache_reproject_public_cookies($public_cookies,
                (array) (self::get_settings()['cookie_policy_rules'] ?? array()));
            if (false === $current || $current !== $public_cookies) {
                return new WP_Error('ultracache_refill_public_context', 'The prepared public refill context is invalid or its policy changed.');
            }
            $headers['Cookie'] = ultracache_page_cache_public_cookie_header($current);
        }

        return array(
            'method' => 'GET',
            'timeout' => function_exists('ultracache_get_php_max_execution_time_seconds')
                ? ultracache_get_php_max_execution_time_seconds()
                : max(0, (int) ini_get('max_execution_time')),
            'redirection' => 0,
            'user-agent' => 'Mozilla/5.0 (compatible; UltraCache-Varnish-Refill/' . (defined('ULTRACACHE_VERSION') ? ULTRACACHE_VERSION : 'unknown') . '; +https://wordpress.org)',
            'headers' => array_filter($headers),
        );
    }

    /**
     * Send one bounded public loopback request for a Varnish HTML variant.
     *
     * @param string $url    Public local URL.
     * @param string $bucket UltraCache HTML variant bucket.
     * @param string $projection Optional authenticated parent warm projection.
     * @return array|WP_Error
     */
    private static function send_single_varnish_refill_request($url, $bucket, $projection = '', array $public_cookies = array())
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url
            || !function_exists('ultracache_is_strict_frontend_loopback_url')
            || !ultracache_is_strict_frontend_loopback_url($url)) {
            return new WP_Error(
                'ultracache_invalid_varnish_refill_url',
                self::maybe_translate('The Varnish refill URL is not an exact trusted frontend URL for this site.')
            );
        }

        $args = self::get_varnish_refill_request_args( $public_cookies);
        if (is_wp_error($args)) { return $args; }
        if ('parent-v1' === $projection) {
            $proof = Ultra_Cache_Public_Selection_Registration::warm_parent_headers($url, $args['headers']['Accept']);
            if (false === $proof) {
                return new WP_Error('ultracache_warm_parent_contract', 'The accepted Varnish contract does not support warming both public representations.');
            }
            $args['headers'] = array_merge($args['headers'], $proof);
        }

        $args['sslverify'] = !function_exists('ultracache_is_local_https_url') || !ultracache_is_local_https_url($url);

        return function_exists('ultracache_safe_loopback_remote_request')
            ? ultracache_safe_loopback_remote_request($url, $args, 'varnish_refill')
            : wp_safe_remote_get($url, $args);
    }

    /**
     * Resolve one trusted same-origin canonical redirect for a manual refill.
     *
     * @param string         $request_url Original refill URL.
     * @param array|WP_Error $response    WordPress HTTP API response.
     * @return string
     */
    private static function get_varnish_refill_canonical_redirect_url($request_url, $response)
    {
        if (is_wp_error($response)) {
            return '';
        }

        $response_code = (int) wp_remote_retrieve_response_code($response);
        if (!in_array($response_code, array(301, 302, 303, 307, 308), true)) {
            return '';
        }

        $location = trim((string) wp_remote_retrieve_header($response, 'location'));
        if ('' === $location) {
            return '';
        }
        if (class_exists('WP_Http') && method_exists('WP_Http', 'make_absolute_url')) {
            $location = WP_Http::make_absolute_url($location, (string) $request_url);
        }
        $location = esc_url_raw($location);
        if ('' === $location
            || !function_exists('ultracache_is_strict_frontend_loopback_url')
            || !ultracache_is_strict_frontend_loopback_url($location)) {
            return '';
        }

        return $location;
    }

    /**
     * Convert one public response into a conservative cache-classification summary.
     *
     * @param array|WP_Error $response WordPress HTTP API response.
     * @return array
     */
    private static function summarize_varnish_refill_response($response)
    {
        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'httpCode' => 0,
                'status' => 'ERROR',
                'varnishDetected' => false,
                'confidence' => 'high',
                'evidence' => 'request-error',
                'errorCode' => sanitize_key((string) $response->get_error_code()),
                'detail' => sanitize_text_field($response->get_error_message()),
                'headers' => array(),
            );
        }

        $response_code = (int) wp_remote_retrieve_response_code($response);
        $headers = array(
            'via' => self::get_varnish_response_header($response, 'via'),
            'server' => self::get_varnish_response_header($response, 'server'),
            'xVarnish' => self::get_varnish_response_header($response, 'x-varnish'),
            'xVarnishCache' => self::get_varnish_response_header($response, 'x-varnish-cache'),
            'xCache' => self::get_varnish_response_header($response, 'x-cache'),
            'xCacheStatus' => self::get_varnish_response_header($response, 'x-cache-status'),
            'xProxyCache' => self::get_varnish_response_header($response, 'x-proxy-cache'),
            'age' => self::get_varnish_response_header($response, 'age'),
            'location' => self::get_varnish_response_header($response, 'location'),
            'ultraCache' => self::get_varnish_response_header($response, 'x-ultra-cache'),
            'ultraCacheSource' => self::get_varnish_response_header($response, 'x-ultra-cache-source'),
            'ultraCacheVariant' => self::get_varnish_response_header($response, 'x-ultracache-variant'),
            'ultraCacheCacheable' => self::get_varnish_response_header($response, 'x-ultracache-cacheable'),
            'ultraCachePageCacheable' => self::get_varnish_response_header($response, 'x-ultracache-page-cacheable'),
            'sharedCacheState' => self::get_varnish_response_header($response, 'x-ultracache-shared-cache-state'),
            'sharedCacheReason' => self::get_varnish_response_header($response, 'x-ultracache-shared-cache-reason'),
            'cacheControl' => self::get_varnish_response_header($response, 'cache-control'),
            'ultraCacheEsi' => self::get_varnish_response_header($response, 'x-ultracache-esi'),
            'ultraCacheEsiCount' => self::get_varnish_response_header($response, 'x-ultracache-esi-count'),
            'ultraCacheEsiPrivateCount' => self::get_varnish_response_header($response, 'x-ultracache-esi-private-count'),
            'deliveryOutcome' => self::get_varnish_response_header($response, 'x-ultracache-delivery-outcome'),
            'privateCache' => self::get_varnish_response_header($response, 'x-ultracache-private-cache'),
            'guestPublication' => self::get_varnish_response_header($response, 'x-ultracache-guest-publication'),
            'warmProjection' => self::get_varnish_response_header($response, 'x-ultracache-warm-projection'),
            'warmDelivery' => self::get_varnish_response_header($response, 'x-ultracache-warm-delivery'),
            'warmGuest' => self::get_varnish_response_header($response, 'x-ultracache-warm-guest'),
            'cookieDelivery' => self::get_varnish_response_header($response, 'x-ultracache-cookie-delivery'),
            'ultraCacheEsiUniqueCount' => self::get_varnish_response_header($response, 'x-ultracache-esi-unique-count'),
            'ultraCacheEsiTtlMin' => self::get_varnish_response_header($response, 'x-ultracache-esi-ttl-min'),
            'ultraCacheEsiTtlMax' => self::get_varnish_response_header($response, 'x-ultracache-esi-ttl-max'),
        );
        $classification = self::classify_varnish_response($headers, $response_code);
        $is_redirect = in_array($response_code, array(301, 302, 303, 307, 308), true);
        $fragment_http_failures = array();
        if (200 === $response_code) {
            // Late ESI can fail after a cached parent's headers were sent.
            // Consume the native safe component in the actual received HTML,
            // excluding comments/script text; a shell HIT is not completion.
            $html = new WP_HTML_Tag_Processor(wp_remote_retrieve_body($response));
            while ($html->next_tag(array('tag_name' => 'SPAN'))) {
                $code = $html->get_attribute('data-ultracache-fragment-http-error');
                if (is_string($code) && preg_match('/\A[1-5][0-9]{2}\z/D', $code)) {
                    $fragment_http_failures[(int) $code] = (int) $code;
                }
            }
            sort($fragment_http_failures, SORT_NUMERIC);
        }

        $esi_parent = 200 === $response_code && '1' === trim((string) $headers['ultraCacheEsi']);
        $esi_fragment_count = $esi_parent ? max(0, min(100, (int) $headers['ultraCacheEsiCount'])) : 0;
        $esi_unique_count = $esi_parent ? max(0, min($esi_fragment_count, (int) $headers['ultraCacheEsiUniqueCount'])) : 0;
        $esi_min_ttl = $esi_parent ? max(0, min(WEEK_IN_SECONDS, (int) $headers['ultraCacheEsiTtlMin'])) : 0;
        $esi_max_ttl = $esi_parent ? max($esi_min_ttl, min(WEEK_IN_SECONDS, (int) $headers['ultraCacheEsiTtlMax'])) : 0;
        $private_fragments_required = (int) $headers['ultraCacheEsiPrivateCount'] > 0
            || ($esi_parent && $esi_fragment_count > 0 && '' === $headers['ultraCacheEsiPrivateCount']);
        // A single native request-owned result proves the prepared private
        // render set. Parent HIT, empty body and missing diagnostic errors do
        // not prove fragment success. Ordinary late public ESI is not covered.
        $cookie_delivery_required = '1' === $headers['cookieDelivery'];
        $delivery_outcome = !($private_fragments_required || $cookie_delivery_required) ? 'not_applicable'
            : (in_array($headers['deliveryOutcome'], array('verified', 'degraded'), true)
                ? $headers['deliveryOutcome'] : 'unverified');
        // Correct delivery can still have used PHP. Only the native request's
        // complete cached-plan result proves that Warm prepared private reuse.
        $private_cache_status = !$private_fragments_required ? 'not_applicable'
            : (in_array($headers['privateCache'], array('HIT', 'FILL'), true)
                ? strtolower($headers['privateCache']) : 'unverified');
        $cookie_names = function_exists('ultracache_get_http_response_set_cookie_names')
            ? ultracache_get_http_response_set_cookie_names($response)
            : array();
        $cookie_policy = function_exists('ultracache_response_cookie_cache_policy')
            ? ultracache_response_cookie_cache_policy($cookie_names, self::get_settings())
            : array('decision' => empty($cookie_names) ? 'none' : 'reject', 'reason' => 'response-cookie-policy-unavailable');
        $ultra_status = strtoupper(trim((string) $headers['ultraCache']));
        $cache_control = strtolower((string) $headers['cacheControl']);
        // An assembled ESI document is private to its visitor even when its
        // public parent is cacheable. Use the application's explicit parent
        // decision for the clean refill; never infer it from a cookie name.
        $public_parent = '1' === trim((string) $headers['ultraCachePageCacheable'])
            || '1' === trim((string) $headers['ultraCacheCacheable']);
        $origin_public = !in_array($ultra_status, array('BYPASS', 'SKIP'), true)
            && ($public_parent
                || 1 !== preg_match('/(?:^|[,\s])(private|no-store|no-cache)(?:$|[,=\s])/', $cache_control));
        $cookie_handoff_deferred = 200 === $response_code
            && 'HIT' !== (string) ($classification['status'] ?? '')
            && !empty($cookie_names)
            && 'allow' === (string) ($cookie_policy['decision'] ?? '')
            && $origin_public
            && ('deferred-response-cookie' === sanitize_key((string) $headers['sharedCacheState'])
                || in_array($ultra_status, array('STORE', 'HIT'), true));
        $shared_cache_blocked = 200 === $response_code
            && !empty($cookie_names)
            && 'reject' === (string) ($cookie_policy['decision'] ?? '');

        return array(
            'success' => 200 === $response_code && !$fragment_http_failures,
            'httpResponseComplete' => 200 === $response_code,
            'bodyHash' => hash('sha256', wp_remote_retrieve_body($response)),
            'warning' => $shared_cache_blocked || (bool) $fragment_http_failures,
            'sharedCacheBlocked' => $shared_cache_blocked,
            'httpCode' => $response_code,
            'status' => $is_redirect ? 'REDIRECT' : (string) ($classification['status'] ?? 'INCONCLUSIVE'),
            'varnishDetected' => !empty($classification['varnishDetected']),
            'confidence' => $is_redirect ? 'high' : (string) ($classification['confidence'] ?? 'low'),
            'evidence' => $is_redirect ? 'redirect-refused' : (string) ($classification['evidence'] ?? 'none'),
            'errorCode' => $fragment_http_failures ? 'esi-fragment-http-failure' : '',
            'detail' => $fragment_http_failures
                ? self::maybe_translate_sprintf('Varnish returned cached HTML with failed ESI components (HTTP %s).', implode(', ', $fragment_http_failures))
                : ($is_redirect
                ? ('' !== trim((string) $headers['location'])
                    ? self::maybe_translate_sprintf('HTTP %1$d redirected to %2$s.', $response_code, trim((string) $headers['location']))
                    : self::maybe_translate_sprintf('HTTP %d redirected without a Location header.', $response_code))
                : 'HTTP ' . $response_code),
            'headers' => $headers,
            'esiParent' => $esi_parent,
            'esiFragmentCount' => $esi_fragment_count,
            'esiUniqueFragmentCount' => $esi_unique_count,
            'esiMinTtl' => $esi_min_ttl,
            'esiMaxTtl' => $esi_max_ttl,
            'privateFragmentsRequired' => $private_fragments_required,
            'cookieDeliveryRequired' => $cookie_delivery_required,
            'cookieDeliveryStatus' => $cookie_delivery_required ? $delivery_outcome : 'not_applicable',
            'privateFragmentDeliveryStatus' => $private_fragments_required ? $delivery_outcome : 'not_applicable',
            'privateFragmentCacheStatus' => $private_cache_status,
            'fragmentHttpFailures' => $fragment_http_failures,
            'setCookieNames' => $cookie_names,
            'responseCookiePolicy' => $cookie_policy,
            'cookieHandoffDeferred' => $cookie_handoff_deferred,
            'sharedCacheState' => sanitize_key((string) $headers['sharedCacheState']),
        );
    }

    /**
     * Renew the owning warm pipeline before or after a Varnish request.
     *
     * @param callable|null $heartbeat Internal ownership callback.
     * @param string        $stage     Current request stage.
     * @param string        $bucket    HTML variant bucket.
     * @return bool
     */
    private static function invoke_varnish_refill_heartbeat($heartbeat, $stage, $bucket = '')
    {
        if (!is_callable($heartbeat)) {
            return true;
        }

        $heartbeat_stage = sanitize_key((string) $stage);
        $bucket = sanitize_key((string) $bucket);
        if ('' !== $bucket) {
            $heartbeat_stage .= '-' . $bucket;
        }
        try {
            return false !== call_user_func($heartbeat, $heartbeat_stage);
        } catch (Throwable $error) {
            unset($error);
            return false;
        }
    }

    /**
     * Whether one failed WordPress HTTP response represents a transient condition.
     *
     * @param array $summary Normalized refill response.
     * @return bool
     */
    private static function is_varnish_refill_failure_retryable(array $summary)
    {
        $error_code = sanitize_key((string) ($summary['errorCode'] ?? ''));
        if ('esi-fragment-http-failure' === $error_code && !empty($summary['fragmentHttpFailures'])) {
            foreach ($summary['fragmentHttpFailures'] as $code) {
                if (!in_array($code, array(408, 425, 429), true) && $code < 500) { return false; }
            }
            return true;
        }
        if (in_array($error_code, array('ultracache_invalid_varnish_refill_url', 'ultracache_internal_auth_unavailable', 'ultracache_untrusted_loopback_url'), true)) {
            return false;
        }

        $http_code = (int) ($summary['httpCode'] ?? 0);
        return 0 === $http_code
            || 408 === $http_code
            || 425 === $http_code
            || 429 === $http_code
            || $http_code >= 500;
    }

    /**
     * Send one public refill request and retry only transient transport/server
     * failures. A successful or terminal HTTP response is never repeated.
     *
     * @param string $url                Public local URL.
     * @param string $bucket             HTML variant bucket.
     * @param string $projection        Optional authenticated parent warm projection.
     * @return array
     */
    private static function send_varnish_refill_request_with_transient_retry($url, $bucket, $projection = '', array $public_cookies = array(), array $parent_binding = array())
    {
        $max_attempts = (int) apply_filters('ultracache_varnish_refill_max_attempts', 3, $url, $bucket);
        $max_attempts = max(1, min(4, $max_attempts));
        $attempts = array();
        $summary = array();

        for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
            $summary = self::summarize_varnish_refill_response(self::send_single_varnish_refill_request($url, $bucket, $projection, $public_cookies));
            if ('parent-v1' === $projection && !empty($summary['success'])
                && ('parent-v1' !== ($summary['headers']['warmProjection'] ?? '')
                    || '1' === ($summary['headers']['guestPublication'] ?? ''))) {
                $summary['success'] = false;
                $summary['errorCode'] = 'warm-parent-projection-unverified';
                $summary['detail'] = 'Varnish did not confirm the authenticated parent warm projection.';
            }
            if ('public-parent-only' === ($summary['headers']['warmDelivery'] ?? '')) {
                // Only our authenticated parent request may acknowledge public-only work.
                // Compare against this Warm's exact resolved publication, including its ESI
                // directives. Never infer successful private/cookie execution from this path.
                $bound = 'parent-v1' === $projection && !empty($summary['success'])
                    && 'parent-v1' === ($summary['headers']['warmProjection'] ?? '')
                    && '1' !== ($summary['headers']['guestPublication'] ?? '')
                    && preg_match('/\A[a-f0-9]{64}\z/D', $parent_binding['bodyHash'] ?? '')
                    && hash_equals($parent_binding['bodyHash'], $summary['bodyHash'] ?? '')
                    && (int) ($parent_binding['esiFragmentCount'] ?? -1) === (int) ($summary['headers']['ultraCacheEsiCount'] ?? 0)
                    && (int) ($parent_binding['esiPrivateCount'] ?? -1) === (int) ($summary['headers']['ultraCacheEsiPrivateCount'] ?? 0)
                    && 'not-executed' === ($summary['headers']['deliveryOutcome'] ?? '')
                    && 'NOT-APPLICABLE' === ($summary['headers']['privateCache'] ?? '')
                    && empty($summary['setCookieNames']);
                $summary['publicParentBodyVerified'] = (bool) $bound;
                $summary['privateFragmentDeliveryStatus'] = 'not_executed';
                $summary['privateFragmentCacheStatus'] = 'not_applicable';
                $summary['cookieDeliveryStatus'] = !empty($summary['cookieDeliveryRequired']) ? 'not_executed' : 'not_applicable';
                if (!$bound) {
                    $summary['success'] = false;
                    $summary['errorCode'] = 'warm-public-parent-unverified';
                    $summary['detail'] = 'The public-only Warm response does not match the selected public HTML publication.';
                }
            }
            $summary['attempt'] = $attempt;
            $summary['retryable'] = empty($summary['success']) && self::is_varnish_refill_failure_retryable($summary);
            $attempts[] = $summary;

            if (!empty($summary['success']) || empty($summary['retryable']) || $attempt >= $max_attempts) {
                break;
            }

            usleep(150000 * $attempt);
        }

        return array(
            'summary' => $summary,
            'attempts' => $attempts,
            'attemptCount' => count($attempts),
        );
    }

    /**
     * Return the actual terminal/transient class for one failed refill.
     *
     * @param array $summary Normalized refill response.
     * @return string
     */
    private static function get_varnish_refill_failure_class(array $summary)
    {
        $error_code = sanitize_key((string) ($summary['errorCode'] ?? ''));
        if ('' !== $error_code) {
            return 'varnish-' . $error_code;
        }

        $http_code = max(0, (int) ($summary['httpCode'] ?? 0));
        if (200 === $http_code) {
            if (!empty($summary['sharedCacheBlocked'])) { return 'varnish-response-cookie-private'; }
            $status = strtolower((string) ($summary['status'] ?? 'inconclusive'));
            if ('hit' === $status && !empty($summary['cookieDeliveryRequired'])
                && 'verified' !== ($summary['cookieDeliveryStatus'] ?? 'unverified')) {
                return 'varnish-cookie-delivery-' . ('degraded' === ($summary['cookieDeliveryStatus'] ?? '') ? 'degraded' : 'unverified');
            }
            if ('hit' === $status && !empty($summary['privateFragmentsRequired'])
                && 'verified' !== ($summary['privateFragmentDeliveryStatus'] ?? 'unverified')) {
                return 'varnish-private-fragments-' . ('degraded' === ($summary['privateFragmentDeliveryStatus'] ?? '') ? 'degraded' : 'unverified');
            }
            if ('hit' === $status && !empty($summary['privateFragmentsRequired'])
                && 'hit' !== ($summary['privateFragmentCacheStatus'] ?? 'unverified')) {
                return 'varnish-private-fragment-cache-' . ('fill' === ($summary['privateFragmentCacheStatus'] ?? '') ? 'fill' : 'unverified');
            }
            return 'varnish-cache-' . (in_array($status, array('hit', 'miss', 'stale', 'bypass'), true)
                ? $status : 'unverified');
        }
        if ($http_code > 0) {
            return 'varnish-http-' . $http_code;
        }

        return !empty($summary['retryable']) ? 'varnish-http-transient' : 'varnish-http-terminal';
    }

    /**
     * Add one stable high-level refill result state while preserving the
     * existing boolean fields used by the queue and warm pipeline.
     *
     * @param array $result Refill result.
     * @return array
     */
    private static function normalize_varnish_refill_result_state(array $result)
    {
        if (!empty($result['skipped'])) {
            $result['resultStatus'] = 'not_applicable';
        } elseif (!empty($result['success']) && !empty($result['warning'])) {
            $result['resultStatus'] = 'warning';
        } elseif (!empty($result['success'])) {
            $result['resultStatus'] = 'success';
        } elseif (!empty($result['retryable'])) {
            $result['resultStatus'] = 'retryable_error';
        } else {
            $result['resultStatus'] = 'terminal_error';
        }

        return $result;
    }

    /**
     * Send one public refill request for every active UltraCache HTML variant.
     *
     * @param string        $url       Local public URL.
     * @param callable|null $heartbeat Internal ownership callback.
     * @param string        $projection Optional authenticated parent warm projection.
     * @param bool          $finish_pending_guests Complete pending guest formats once after their parents are verified.
     * @return array
     */
    private static function send_public_varnish_refill_requests($url, $heartbeat = null, $projection = '', ?array $requested_buckets = null, $finish_pending_guests = true, array $public_cookies = array(), array $parent_binding = array())
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url) {
            return self::normalize_varnish_refill_result_state(array(
                'success' => false,
                'retryable' => false,
                'terminal' => true,
                'message' => self::maybe_translate('Invalid Varnish refill URL.'),
                'details' => array(),
            ));
        }

        $settings = self::get_dashboard_settings();
        $policy = function_exists('ultracache_get_html_cache_policy')
            ? ultracache_get_html_cache_policy()
            : array('buckets' => array('html'));
        $buckets = array_values(array_intersect(array('html'), (array) ($policy['buckets'] ?? array('html'))));
        if (empty($buckets)) {
            $buckets = array('html');
        }
        if (null !== $requested_buckets) {
            $buckets = array_values(array_intersect($buckets, $requested_buckets));
            if (!$buckets) {
                return self::normalize_varnish_refill_result_state(array('success' => false, 'retryable' => false,
                    'terminal' => true, 'message' => self::maybe_translate('No prepared HTML variants are available for Varnish refill.'),
                    'details' => array()));
            }
        }

        // A negotiated complete-guest projection is part of this Warm, not
        // satisfied by an ordinary parent HIT that still runs private PHP work.
        $warm_headers = '' === $projection && Ultra_Cache_Guest_Publication::available()
            ? Ultra_Cache_Public_Selection_Registration::warm_parent_headers(
                $url, self::get_varnish_refill_request_args()['headers']['Accept']) : false;
        $guest_required = false !== $warm_headers;
        $parent_first = $guest_required && 'public-parent-only' === ($warm_headers['X-UltraCache-Warm-Delivery'] ?? '');
        $details = array();
        $guest_observed = false;
        $refilled_count = 0;
        $parent = null;
        // Prepare the shared source first. A negotiated native owner may also
        // populate its genuinely compiled guest object from that same source;
        // the ordinary GET below still has to prove actual guest delivery.
        if ($parent_first && $finish_pending_guests) {
            $parent = self::send_public_varnish_refill_requests($url, $heartbeat, 'parent-v1', $buckets, true, $public_cookies, $parent_binding);
            if (!empty($parent['ownershipLost'])) { return $parent; }
        }

        foreach ($buckets as $bucket) {
            if (!self::invoke_varnish_refill_heartbeat($heartbeat, 'varnish-refill-before', $bucket)) {
                return self::normalize_varnish_refill_result_state(array(
                    'success' => false,
                    'retryable' => true,
                    'terminal' => false,
                    'ownershipLost' => true,
                    'failureClass' => 'ownership-lost',
                    'message' => self::maybe_translate('Warm-up ownership expired before the Varnish refill request completed.'),
                    'variantCount' => count($details),
                    'refilledCount' => $refilled_count,
                    'details' => $details,
                ));
            }

            $request_result = self::send_varnish_refill_request_with_transient_retry($url, $bucket, $projection, $public_cookies, $parent_binding);
            $refill = is_array($request_result['summary'] ?? null) ? $request_result['summary'] : array();
            $refill_attempts = is_array($request_result['attempts'] ?? null) ? $request_result['attempts'] : array();
            $request_count = max(1, (int) ($request_result['attemptCount'] ?? count($refill_attempts)));
            $cookie_handoff_required = !empty($refill['cookieHandoffDeferred']);
            $cookie_handoff_cookie_names = array_values((array) ($refill['setCookieNames'] ?? array()));
            $cookie_handoff_policy_reason = sanitize_key((string) (($refill['responseCookiePolicy']['reason'] ?? '')));
            $cookie_handoff_completed = false;
            $cookie_handoff_verified = false;
            $cookie_handoff_verification_status = '';

            if (!empty($refill['success']) && $cookie_handoff_required) {
                if (!self::invoke_varnish_refill_heartbeat($heartbeat, 'varnish-cookie-handoff-before', $bucket)) {
                    return self::normalize_varnish_refill_result_state(array(
                        'success' => false,
                        'retryable' => true,
                        'terminal' => false,
                        'ownershipLost' => true,
                        'failureClass' => 'ownership-lost',
                        'message' => self::maybe_translate('Warm-up ownership expired before the clean Varnish cookie handoff completed.'),
                        'variantCount' => count($details),
                        'refilledCount' => $refilled_count,
                        'details' => $details,
                    ));
                }

                // The first public refill request may legitimately boot WordPress and emit
                // an incidental Set-Cookie while storing the UltraCache object. The clean handoff
                // must be a normal anonymous public request so advanced-cache.php can satisfy it
                // before plugin code runs and Varnish can store the cookie-free representation.
                $clean_result = self::send_varnish_refill_request_with_transient_retry($url, $bucket, $projection, $public_cookies, $parent_binding);
                $clean_summary = is_array($clean_result['summary'] ?? null) ? $clean_result['summary'] : array();
                $request_count += max(1, (int) ($clean_result['attemptCount'] ?? 1));
                $refill_attempts = array_merge($refill_attempts, (array) ($clean_result['attempts'] ?? array()));

                if (!empty($clean_summary['success']) && empty($clean_summary['cookieHandoffDeferred'])) {
                    $refill = $clean_summary;
                    $cookie_handoff_completed = true;
                    $clean_status = strtoupper((string) ($clean_summary['status'] ?? 'INCONCLUSIVE'));
                    if ('HIT' === $clean_status) {
                        $cookie_handoff_verified = true;
                        $cookie_handoff_verification_status = $clean_status;
                    } elseif (!empty($clean_summary['varnishDetected']) && 'MISS' === $clean_status) {
                        $verify_result = self::send_varnish_refill_request_with_transient_retry($url, $bucket, $projection, $public_cookies, $parent_binding);
                        $verify_summary = is_array($verify_result['summary'] ?? null) ? $verify_result['summary'] : array();
                        $request_count += max(1, (int) ($verify_result['attemptCount'] ?? 1));
                        $refill_attempts = array_merge($refill_attempts, (array) ($verify_result['attempts'] ?? array()));
                        $verify_status = strtoupper((string) ($verify_summary['status'] ?? 'INCONCLUSIVE'));
                        $cookie_handoff_verification_status = $verify_status;
                        if (!empty($verify_summary['success']) && 'HIT' === $verify_status) {
                            $refill = $verify_summary;
                            $cookie_handoff_verified = true;
                        } else {
                            $refill = $verify_summary;
                            $refill['warning'] = true;
                            $refill['detail'] = self::maybe_translate('A clean Varnish refill completed after an incidental response cookie, but the optional follow-up request did not verify an outer-cache HIT.');
                        }
                    }
                } else {
                    $refill = $clean_summary;
                    if (!empty($refill['success'])) {
                        $refill['warning'] = true;
                        $refill['detail'] = self::maybe_translate('The public page remained cacheable in UltraCache, but the clean shared-cache handoff still carried a response cookie and could not populate Varnish in this pass.');
                    }
                }
            }

            // Verify both a normal first parent MISS and a private FILL. A
            // parent HIT delivered through PHP is not a completed private Warm.
            // Keep the existing single verification pass and ownership boundary.
            if (!empty($refill['success']) && empty($refill['sharedCacheBlocked'])
                && !empty($refill['varnishDetected'])
                && ((!$cookie_handoff_required && 'MISS' === strtoupper((string) ($refill['status'] ?? '')))
                    || ('HIT' === strtoupper((string) ($refill['status'] ?? ''))
                        && !empty($refill['privateFragmentsRequired'])
                        && ($settings['fragmentCacheEnabled'] ?? true)
                        && empty($refill['publicParentBodyVerified'])
                        && 'hit' !== ($refill['privateFragmentCacheStatus'] ?? 'unverified')))) {
                if (!self::invoke_varnish_refill_heartbeat($heartbeat, 'varnish-refill-verification-before', $bucket)) {
                    return self::normalize_varnish_refill_result_state(array(
                        'success' => false, 'retryable' => true, 'terminal' => false,
                        'ownershipLost' => true, 'failureClass' => 'ownership-lost',
                        'message' => self::maybe_translate('Warm-up ownership expired before Varnish refill verification.'),
                        'variantCount' => count($details), 'refilledCount' => $refilled_count, 'details' => $details,
                    ));
                }
                $verify_result = self::send_varnish_refill_request_with_transient_retry($url, $bucket, $projection, $public_cookies, $parent_binding);
                $verify_summary = is_array($verify_result['summary'] ?? null) ? $verify_result['summary'] : array();
                $request_count += max(1, (int) ($verify_result['attemptCount'] ?? 1));
                $refill_attempts = array_merge($refill_attempts, (array) ($verify_result['attempts'] ?? array()));
                if (!empty($verify_summary['success']) && empty($verify_summary['sharedCacheBlocked'])
                    && !empty($verify_summary['varnishDetected'])
                    && 'HIT' === strtoupper((string) ($verify_summary['status'] ?? ''))) {
                    $refill = $verify_summary;
                } else {
                    $refill = $verify_summary;
                    $refill['warning'] = true;
                    $refill['detail'] = self::maybe_translate('Varnish refill returned MISS; the clean follow-up did not verify a fresh HIT.');
                }
            }

            $request_completed = !empty($refill['httpResponseComplete']) || !empty($refill['success']);
            $shared_cache_blocked = !empty($refill['sharedCacheBlocked']);
            $cache_observed = $request_completed && !$shared_cache_blocked
                && !empty($refill['varnishDetected'])
                && 'HIT' === strtoupper((string) ($refill['status'] ?? ''));
            $private_fragments_required = !empty($refill['privateFragmentsRequired']);
            $private_delivery_status = (string) ($refill['privateFragmentDeliveryStatus'] ?? 'unverified');
            $private_delivery_verified = $request_completed && $private_fragments_required && 'verified' === $private_delivery_status;
            $private_cache_status = (string) ($refill['privateFragmentCacheStatus'] ?? 'unverified');
            $private_cache_applicable = $private_fragments_required && ($settings['fragmentCacheEnabled'] ?? true)
                && 'parent-v1' !== $projection;
            $private_cache_verified = $private_cache_applicable && $private_delivery_verified && 'hit' === $private_cache_status;
            if ($private_fragments_required && !($settings['fragmentCacheEnabled'] ?? true)) { $private_cache_status = 'not_applicable'; }
            $cookie_delivery_required = !empty($refill['cookieDeliveryRequired']);
            $cookie_delivery_status = (string) ($refill['cookieDeliveryStatus'] ?? 'unverified');
            $cookie_delivery_verified = $request_completed && $cookie_delivery_required && 'verified' === $cookie_delivery_status;
            $guest_publication = '1' === ($refill['headers']['guestPublication'] ?? '');
            $guest_observed = $guest_observed || $guest_publication;
            if ($guest_required && !$guest_publication) {
                $refill['errorCode'] = 'guest-publication-unverified';
                $refill['detail'] = self::maybe_translate('Varnish returned the fallback parent instead of the negotiated complete guest document.');
            }
            $public_parent_verified = 'parent-v1' === $projection && !empty($refill['publicParentBodyVerified']);
            $success = !empty($refill['success']) && $cache_observed && empty($refill['fragmentHttpFailures']) && (!$cookie_handoff_required || $cookie_handoff_completed)
                // The explicit parent pass warms the shared ESI source, not a
                // future visitor's private identity. The ordinary pass above
                // still requires the complete guest object without PHP work.
                && ($public_parent_verified || !$private_fragments_required || ($private_cache_applicable ? $private_cache_verified : $private_delivery_verified))
                && ($public_parent_verified || !$cookie_delivery_required || $cookie_delivery_verified)
                && (!$guest_required || $guest_publication);
            if ($success) { ++$refilled_count; }

            $details[] = array(
                'url' => $url,
                'bucket' => $bucket,
                'success' => $success,
                'warning' => !empty($refill['warning']),
                'requestCompleted' => $request_completed,
                'publicPageCacheable' => '1' === ($refill['headers']['ultraCachePageCacheable'] ?? ''),
                'cacheObserved' => $cache_observed,
                'guestPublication' => $guest_publication,
                'publicParentObjectVerified' => $public_parent_verified && $cache_observed,
                'guestPopulation' => count(array_filter($refill_attempts, static fn($attempt) => !empty($attempt['publicParentBodyVerified'])
                    && 'populated' === ($attempt['headers']['warmGuest'] ?? ''))) > 0 ? 'populated' : 'not_observed',
                'privateFragmentsRequired' => $private_fragments_required,
                'privateFragmentDeliveryStatus' => $private_delivery_status,
                'privateFragmentDeliveryVerified' => $private_delivery_verified,
                'privateFragmentCacheStatus' => $private_cache_status,
                'privateFragmentCacheApplicable' => $private_cache_applicable,
                'privateFragmentCacheVerified' => $private_cache_verified,
                'fragmentHttpFailures' => $refill['fragmentHttpFailures'] ?? array(),
                'cookieDeliveryRequired' => $cookie_delivery_required,
                'cookieDeliveryStatus' => $cookie_delivery_status,
                'cookieDeliveryVerified' => $cookie_delivery_verified,
                'staleObserved' => $request_completed && 'STALE' === strtoupper((string) ($refill['status'] ?? '')),
                'retryable' => !$success && self::is_varnish_refill_failure_retryable($refill),
                'failureClass' => $success ? '' : self::get_varnish_refill_failure_class($refill),
                'httpCode' => (int) ($refill['httpCode'] ?? 0),
                'errorCode' => sanitize_key((string) ($refill['errorCode'] ?? '')),
                'refillStatus' => (string) ($refill['status'] ?? 'INCONCLUSIVE'),
                'refillEvidence' => (string) ($refill['evidence'] ?? ''),
                'detail' => (string) ($refill['detail'] ?? ''),
                'attemptCount' => $request_count,
                'cookieHandoffRequired' => $cookie_handoff_required,
                'cookieHandoffCompleted' => $cookie_handoff_completed,
                'cookieHandoffVerified' => $cookie_handoff_verified,
                'cookieHandoffVerificationStatus' => $cookie_handoff_verification_status,
                'setCookieNames' => $cookie_handoff_cookie_names,
                'responseCookiePolicy' => $cookie_handoff_policy_reason,
                'sharedCacheBlocked' => $shared_cache_blocked,
                'attempts' => array_map(
                    static function ($attempt_summary, $attempt_index) {
                        $attempt_summary = is_array($attempt_summary) ? $attempt_summary : array();
                        return array(
                            // Individual retry helpers number their own local histories from 1.
                            // After cookie handoff merges warm, clean, and verification histories,
                            // expose one monotonic sequence for the combined diagnostic timeline.
                            'attempt' => max(1, (int) $attempt_index + 1),
                            'success' => !empty($attempt_summary['success']),
                            'retryable' => !empty($attempt_summary['retryable']),
                            'httpCode' => max(0, (int) ($attempt_summary['httpCode'] ?? 0)),
                            'status' => sanitize_key((string) ($attempt_summary['status'] ?? '')),
                            'evidence' => sanitize_key((string) ($attempt_summary['evidence'] ?? '')),
                            'errorCode' => sanitize_key((string) ($attempt_summary['errorCode'] ?? '')),
                            'detail' => sanitize_text_field((string) ($attempt_summary['detail'] ?? '')),
                        );
                    },
                    array_slice($refill_attempts, 0, 4),
                    array_keys(array_slice($refill_attempts, 0, 4))
                ),
                'esiParent' => !empty($refill['esiParent']),
                'esiFragmentCount' => max(0, (int) ($refill['esiFragmentCount'] ?? 0)),
                'esiUniqueFragmentCount' => max(0, (int) ($refill['esiUniqueFragmentCount'] ?? 0)),
                'esiMinTtl' => max(0, (int) ($refill['esiMinTtl'] ?? 0)),
                'esiMaxTtl' => max(0, (int) ($refill['esiMaxTtl'] ?? 0)),
            );

            if (!self::invoke_varnish_refill_heartbeat($heartbeat, 'varnish-refill-after', $bucket)) {
                return self::normalize_varnish_refill_result_state(array(
                    'success' => false,
                    'retryable' => true,
                    'terminal' => false,
                    'ownershipLost' => true,
                    'failureClass' => 'ownership-lost',
                    'message' => self::maybe_translate('Warm-up ownership expired after the Varnish refill request completed.'),
                    'variantCount' => count($details),
                    'refilledCount' => $refilled_count,
                    'details' => $details,
                ));
            }
        }

        // Guest HTML and the existing private-capable public parent have distinct
        // native keys. Warm both in this owning stage, never on the visitor's HIT.
        if ('' === $projection && ($guest_observed || ($finish_pending_guests && $guest_required))) {
            $parent = $parent ?? self::send_public_varnish_refill_requests($url, $heartbeat, 'parent-v1', $buckets, true, $public_cookies, $parent_binding);
            if (!empty($parent['ownershipLost'])) { return $parent; }
            foreach ($details as &$detail) {
                $parent_detail = array();
                foreach (($parent['details'] ?? array()) as $candidate) {
                    if ($candidate['bucket'] === $detail['bucket']) { $parent_detail = $candidate; break; }
                }
                $detail['parentProjection'] = $parent_detail;
                $detail['attemptCount'] += (int) ($parent_detail['attemptCount'] ?? 0);
                if (empty($parent_detail['success']) && !empty($detail['success'])) {
                    $detail['success'] = false; --$refilled_count;
                    $detail['retryable'] = !empty($parent_detail['retryable']) || !empty($parent['retryable']);
                    $detail['failureClass'] = $parent_detail['failureClass'] ?? ($parent['failureClass'] ?? 'varnish-parent-warm-unverified');
                    $detail['detail'] = 'Guest HTML is warm; the stateful public parent is not verified. '
                        . ($parent_detail['detail'] ?? ($parent['message'] ?? ''));
                }
            }
            unset($detail);
        }

        // A cold first format can select intermediate HTML before the later
        // formats/parent pass finish its actual publication. Revisit only public
        // guest omissions whose matching parent is now a verified fresh HIT.
        // This is one bounded completion pass, not a retry of policy failures.
        if ($finish_pending_guests && $guest_required) {
            $pending = array();
            foreach ($details as $detail) {
                if (empty($detail['success']) && empty($detail['guestPublication'])
                    && !empty($detail['requestCompleted']) && !empty($detail['publicPageCacheable'])
                    && empty($detail['sharedCacheBlocked'])
                    && 'guest-publication-unverified' === $detail['errorCode']
                    && !empty($detail['parentProjection']['success'])) {
                    $pending[] = $detail['bucket'];
                }
            }
            if ($pending) {
                $completion = self::send_public_varnish_refill_requests($url, $heartbeat, '', $pending, false, $public_cookies, $parent_binding);
                if (!empty($completion['ownershipLost'])) { return $completion; }
                foreach ($details as &$detail) {
                    foreach (($completion['details'] ?? array()) as $completed) {
                        if ($completed['bucket'] !== $detail['bucket']) { continue; }
                        $completed['attemptCount'] += $detail['attemptCount'];
                        $completed['attempts'] = array_slice(array_merge(
                            (array) $detail['attempts'], (array) $completed['attempts']), 0, 8);
                        foreach ($completed['attempts'] as $index => &$attempt) { $attempt['attempt'] = $index + 1; }
                        unset($attempt);
                        $detail = $completed;
                        break;
                    }
                }
                unset($detail);
            }
        }

        // Derive final counts after both projections and any completion pass;
        // an earlier missing guest must not survive as a stale failure count.
        $all_ok = !empty($details);
        $refilled_count = $request_completed_count = $cache_observed_count = $private_delivery_verified_count = 0;
        $retryable_failure_count = $terminal_failure_count = $warning_count = 0;
        $esi_parent_variant_count = $esi_fragment_reference_count = $esi_unique_fragment_reference_count = 0;
        $esi_min_ttl = $esi_max_ttl = 0;
        $public_parent_verified_count = $guest_population_count = 0;
        foreach ($details as $detail) {
            $public_parent = $detail['parentProjection'] ?? $detail;
            if (!empty($public_parent['publicParentObjectVerified'])) { ++$public_parent_verified_count; }
            if ('populated' === ($public_parent['guestPopulation'] ?? '')) { ++$guest_population_count; }
            $success = !empty($detail['success']);
            $all_ok = $all_ok && $success;
            if (!empty($detail['requestCompleted'])) { ++$request_completed_count; }
            if (!empty($detail['cacheObserved'])) { ++$cache_observed_count; }
            if (!empty($detail['privateFragmentDeliveryVerified'])) { ++$private_delivery_verified_count; }
            if ($success) {
                ++$refilled_count;
                if (!empty($detail['warning'])) { ++$warning_count; }
                if (!empty($detail['esiParent'])) {
                    ++$esi_parent_variant_count;
                    $esi_fragment_reference_count += (int) $detail['esiFragmentCount'];
                    $esi_unique_fragment_reference_count += (int) $detail['esiUniqueFragmentCount'];
                    $min_ttl = (int) $detail['esiMinTtl'];
                    if ($min_ttl > 0 && (0 === $esi_min_ttl || $min_ttl < $esi_min_ttl)) { $esi_min_ttl = $min_ttl; }
                    $esi_max_ttl = max($esi_max_ttl, (int) $detail['esiMaxTtl']);
                }
            } elseif (!empty($detail['retryable'])) {
                ++$retryable_failure_count;
            } else {
                ++$terminal_failure_count;
            }
        }

        $retryable = !$all_ok && $retryable_failure_count > 0 && 0 === $terminal_failure_count;
        $first_failed_detail = array();
        $unverified_details = array();
        foreach ($details as $detail) {
            if (empty($detail['success']) && empty($first_failed_detail)) {
                $first_failed_detail = $detail;
            }
            if (!empty($detail['requestCompleted']) && empty($detail['success'])) {
                if (isset($detail['parentProjection']) && empty($detail['parentProjection']['success'])) {
                    $reason = $detail['detail'];
                } elseif (!empty($detail['cacheObserved']) && !empty($detail['privateFragmentsRequired'])) {
                    $reason = 'degraded' === $detail['privateFragmentDeliveryStatus']
                        ? self::maybe_translate('public HTML is a fresh HIT; a private fragment used an error fallback')
                        : (!empty($detail['privateFragmentDeliveryVerified'])
                            ? self::maybe_translate('public HTML is a fresh HIT; private fragments were delivered, but cached reuse without PHP was not verified')
                            : self::maybe_translate('public HTML is a fresh HIT; private fragment delivery is unverified'));
                } elseif (!empty($detail['cacheObserved']) && !empty($detail['cookieDeliveryRequired'])) {
                    $reason = self::maybe_translate('public HTML is a fresh HIT; independent cookie delivery is unverified');
                } elseif (!empty($detail['sharedCacheBlocked'])) {
                    $reason = self::maybe_translate('response cookies prevent shared caching');
                } elseif ('no-varnish-headers' === $detail['refillEvidence']) {
                    $reason = self::maybe_translate('HTTP 200; no Varnish identification headers were exposed');
                } elseif ('BYPASS' === $detail['refillStatus']) {
                    $reason = self::maybe_translate('server reported BYPASS; the request was not served from shared cache');
                } elseif ('MISS' === $detail['refillStatus']) {
                    $reason = self::maybe_translate('MISS; the follow-up did not confirm a cached response');
                } elseif ('STALE' === $detail['refillStatus']) {
                    $reason = self::maybe_translate('STALE; an old cached response does not confirm a fresh warm-up');
                } else {
                    $reason = self::maybe_translate_sprintf('cache status inconclusive (%s)', $detail['refillEvidence']);
                }
                $unverified_details[] = strtoupper($detail['bucket']) . ': ' . $reason;
            } elseif (empty($detail['requestCompleted'])) {
                $reason = (int) $detail['httpCode'] > 0 ? 'HTTP ' . (int) $detail['httpCode']
                    : (string) ($detail['detail'] ?: self::maybe_translate('The request did not complete.'));
                $unverified_details[] = strtoupper($detail['bucket']) . ': ' . $reason;
            }
        }
        return self::normalize_varnish_refill_result_state(array(
            'success' => $all_ok,
            'retryable' => $retryable,
            'terminal' => !$all_ok && !$retryable,
            'warning' => $all_ok && $warning_count > 0,
            'failureClass' => $all_ok
                ? ''
                : sanitize_key((string) ($first_failed_detail['failureClass'] ?? ($retryable ? 'varnish-http-transient' : 'varnish-http-terminal'))),
            'message' => $all_ok
                ? self::maybe_translate_sprintf('Varnish public refill confirmed fresh HITs for %1$d HTML variant(s) of %2$s.', count($details), $url)
                : (!empty($unverified_details)
                    ? self::maybe_translate_sprintf('Varnish warm-up completed %1$d of %2$d variants for %3$s; public HTML fresh HITs: %4$d. Incomplete: %5$s.', $refilled_count, count($details), $url, $cache_observed_count, implode(' | ', $unverified_details))
                    : self::maybe_translate('Varnish public refill failed for one or more HTML variants.')),
            'variantCount' => count($details),
            'refilledCount' => $refilled_count,
            'requestCompletedCount' => $request_completed_count,
            'cacheObservedCount' => $cache_observed_count,
            'privateFragmentDeliveryVerifiedVariantCount' => $private_delivery_verified_count,
            'publicParentObjectVerifiedCount' => $public_parent_verified_count,
            'guestPopulationObservedCount' => $guest_population_count,
            'esiParentVariantCount' => $esi_parent_variant_count,
            'esiFragmentReferenceCount' => $esi_fragment_reference_count,
            'esiUniqueFragmentReferenceCount' => $esi_unique_fragment_reference_count,
            'esiMinTtl' => $esi_min_ttl,
            'esiMaxTtl' => $esi_max_ttl,
            'details' => $details,
        ));
    }

    /**
     * Populate Varnish immediately after one successful site warm-up page.
     *
     * @param string $url         Local public URL.
     * @param array  $warm_result Existing page force-refresh result.
     * @param string $context                  Warm-up source used for bounded metrics labels.
     * @param bool          $requires_verified_origin Whether one-stage fallback must be blocked.
     * @param callable|null $heartbeat               Internal ownership callback.
     * @return array
     */
    public static function refill_varnish_after_site_warm($url, array $warm_result = array(), $context = 'manual', $requires_verified_origin = false, $heartbeat = null)
    {
        $context = sanitize_key((string) $context);
        $requires_verified_origin = (bool) $requires_verified_origin;
        if (!in_array($context, array('manual', 'cron', 'warm-after-flush', 'scheduled-cleanup', 'targeted-purge', 'affected-save', 'cli', 'diagnostic'), true)) {
            $context = 'manual';
        }

        $settings = self::get_varnish_cli_settings();
        $diagnostic_probe = 'diagnostic' === $context
            && method_exists(static::class, 'is_varnish_capability_probe_authorized')
            && self::is_varnish_capability_probe_authorized('refill', array(
                'strategy' => 'refill',
                'requestedScope' => 'html-variants',
                'endpoints' => (array) ($settings['servers'] ?? array()),
                'urls' => array($url),
            ));
        $delivery_enabled = !empty(self::get_dashboard_settings()['pageCacheEnabled']);
        if ($diagnostic_probe) {
            $varnish_warm_enabled = true;
        } elseif (!$delivery_enabled) {
            $varnish_warm_enabled = false;
        } elseif ('affected-save' === $context) {
            $dashboard_settings = self::get_dashboard_settings();
            $varnish_warm_enabled = self::is_varnish_runtime_enabled($dashboard_settings);
        } else {
            $varnish_warm_enabled = in_array($context, array('targeted-purge'), true)
                ? self::should_refill_after_targeted_varnish_invalidation()
                : self::should_warm_varnish_during_site_warmup();
        }
        if (!$varnish_warm_enabled) {
            return self::normalize_varnish_refill_result_state(array(
                'success' => true,
                'skipped' => true,
                'message' => !$delivery_enabled
                    ? self::maybe_translate('Varnish refill is skipped while Serve cached pages is OFF. Explicit Warm can still prepare local HTML.')
                    : (in_array($context, array('targeted-purge', 'affected-save'), true)
                    ? self::maybe_translate('Affected-page Varnish refill is unavailable for the current connection or capability state.')
                    : self::maybe_translate('Varnish warm-up is unavailable for the current connection or capability state.')),
            ));
        }

        if (empty($settings['support']['available']) || empty($settings['servers'])) {
            return self::normalize_varnish_refill_result_state(array(
                'success' => false,
                'retryable' => false,
                'terminal' => true,
                'failureClass' => 'varnish-configuration',
                'message' => self::maybe_translate('Varnish is enabled but no usable endpoint is available for site warm-up.'),
            ));
        }

        $two_stage = self::get_varnish_origin_revalidation_not_applicable_status();
        if ($requires_verified_origin) {
            if (!self::is_varnish_origin_revalidation_applicable($settings)) {
                return self::normalize_varnish_refill_result_state(array(
                    'success' => false,
                    'skipped' => false,
                    'retryable' => false,
                    'terminal' => true,
                    'failureClass' => 'origin-revalidation-not-applicable',
                    'message' => self::maybe_translate('Strict origin revalidation is unavailable because the active Varnish mode is not HTTP soft purge.'),
                    'variantCount' => 0,
                    'refilledCount' => 0,
                    'originRevalidationRequired' => true,
                    'fallbackBlocked' => true,
                    'twoStageRefill' => $two_stage,
                ));
            }

            if (!empty($warm_result)) {
                $two_stage = self::record_manual_varnish_origin_refresh_result($warm_result);
            } else {
                $two_stage = self::assess_varnish_origin_refresh_result(self::perform_varnish_origin_refresh($url));
                $two_stage['applicable'] = true;
                self::set_varnish_two_stage_refill_status($two_stage);
            }
        }

        if ($requires_verified_origin && empty($two_stage['available'])) {
            return self::normalize_varnish_refill_result_state(array(
                'success' => false,
                'skipped' => false,
                'retryable' => false,
                'terminal' => true,
                'failureClass' => 'origin-verification-blocked',
                'message' => self::maybe_translate('Strict soft-purge refill stopped because the authenticated origin refresh was not verified.'),
                'variantCount' => 0,
                'refilledCount' => 0,
                'originRevalidationRequired' => true,
                'fallbackBlocked' => true,
                'twoStageRefill' => $two_stage,
            ));
        }

        $invalidation = array(
            'success' => true,
            'skipped' => true,
            'message' => self::maybe_translate('The strict soft-purge origin flow already controls public object refresh.'),
        );
        if (!$requires_verified_origin) {
            if (!self::invoke_varnish_refill_heartbeat($heartbeat, 'varnish-invalidation-before', 'all')) {
                return self::normalize_varnish_refill_result_state(array(
                    'success' => false,
                    'retryable' => true,
                    'terminal' => false,
                    'ownershipLost' => true,
                    'failureClass' => 'ownership-lost',
                    'message' => self::maybe_translate('Warm-up ownership expired before exact Varnish invalidation.'),
                    'variantCount' => 0,
                    'refilledCount' => 0,
                ));
            }

            $invalidation = $warm_result['_warm_step']['state']['invalidation']
                ?? self::invalidate_varnish_before_warm_refill($url, $context);
            if (empty($invalidation['success'])) {
                return self::normalize_varnish_refill_result_state(array(
                    'success' => false,
                    'skipped' => false,
                    'retryable' => !empty($invalidation['retryable']),
                    'terminal' => !empty($invalidation['terminal']),
                    'deferred' => !empty($invalidation['deferred']),
                    'nextAttemptAt' => (int) ($invalidation['nextAttemptAt'] ?? 0),
                    'failureClass' => (string) ($invalidation['failureClass'] ?? 'varnish-invalidation-failed'),
                    'message' => (string) ($invalidation['message'] ?? self::maybe_translate('Exact Varnish invalidation failed before refill.')),
                    'variantCount' => 0,
                    'refilledCount' => 0,
                    'originRevalidationRequired' => false,
                    'fallbackBlocked' => false,
                    'twoStageRefill' => $two_stage,
                    'invalidationCompleted' => false,
                    'invalidation' => $invalidation,
                ));
            }

            if (!isset($warm_result['_warm_step']['state']['invalidation'])
                && is_callable($warm_result['_warm_step']['checkpoint'] ?? null)) {
                // Commit this with the first verified context. If that request
                // is interrupted, no earlier refill has yet been confirmed;
                // repeating this invalidation cannot erase a saved prior HIT.
                ($warm_result['_warm_step']['checkpoint'])('varnish', 'invalidation', $invalidation, false);
            }
            if (!self::invoke_varnish_refill_heartbeat($heartbeat, 'varnish-invalidation-after', 'all')) {
                return self::normalize_varnish_refill_result_state(array(
                    'success' => false,
                    'retryable' => true,
                    'terminal' => false,
                    'ownershipLost' => true,
                    'failureClass' => 'ownership-lost',
                    'message' => self::maybe_translate('Warm-up ownership expired after exact Varnish invalidation.'),
                    'variantCount' => 0,
                    'refilledCount' => 0,
                    'invalidationCompleted' => true,
                    'invalidation' => $invalidation,
                ));
            }
        }

        $contexts = $warm_result['publicCookieRequests'] ?? $warm_result['publicCookieContexts'] ?? array(array('public_cookies' => $warm_result['public_cookies'] ?? array(),
            'buckets' => $warm_result['buckets'] ?? null));
        $public_result = null; $details = array(); $refilled = 0; $variants = 0; $complete = true;
        $counts = array_fill_keys(array('requestCompletedCount', 'cacheObservedCount',
            'privateFragmentDeliveryVerifiedVariantCount', 'publicParentObjectVerifiedCount', 'guestPopulationObservedCount', 'esiParentVariantCount',
            'esiFragmentReferenceCount', 'esiUniqueFragmentReferenceCount'), 0);
        $min_ttl = $max_ttl = 0; $warning = false;
        foreach ($contexts as $position => $prepared) {
            $cookies = (array) ($prepared['public_cookies'] ?? array());
            $digest = ultracache_page_cache_cookie_variant_key($cookies);
            $refill = $warm_result['_warm_step']['state'][$digest] ?? null;
            if (null === $refill) {
                $refill = self::send_public_varnish_refill_requests($url, $heartbeat, '', $prepared['buckets'] ?? null, true, $cookies, (array) ($prepared['publicParentBinding'] ?? array()));
                if (!empty($refill['success']) && is_callable($warm_result['_warm_step']['checkpoint'] ?? null)) {
                    // The last verified context can commit its result and the
                    // terminal pipeline evidence in this same short request.
                    ($warm_result['_warm_step']['checkpoint'])('varnish', $digest, $refill, $position < count($contexts) - 1);
                }
            }
            foreach ((array) ($refill['details'] ?? array()) as $detail) { $detail['publicContext'] = $digest; $details[] = $detail; }
            $refilled += (int) ($refill['refilledCount'] ?? 0); $variants += (int) ($refill['variantCount'] ?? 0);
            foreach ($counts as $name => $count) { $counts[$name] += (int) ($refill[$name] ?? 0); }
            $ttl = (int) ($refill['esiMinTtl'] ?? 0);
            if ($ttl > 0 && (0 === $min_ttl || $ttl < $min_ttl)) { $min_ttl = $ttl; }
            $max_ttl = max($max_ttl, (int) ($refill['esiMaxTtl'] ?? 0));
            $warning = $warning || !empty($refill['warning']);
            if (null === $public_result || (!empty($public_result['success']) && empty($refill['success']))
                || !empty($refill['terminal']) || !empty($refill['ownershipLost'])) { $public_result = $refill; }
            $complete = $complete && !empty($refill['success']);
            if (!empty($refill['ownershipLost'])) { break; }
        }
        $public_result = $public_result ?? array('success' => false, 'message' => 'No public HTML context was prepared.');
        $public_result['success'] = $complete && count($contexts) > 0;
        $public_result['details'] = $details; $public_result['refilledCount'] = $refilled; $public_result['variantCount'] = $variants;
        $public_result['publicContextCount'] = count($contexts);
        $public_result = array_merge($public_result, $counts);
        $public_result['esiMinTtl'] = $min_ttl; $public_result['esiMaxTtl'] = $max_ttl;
        $public_result['warning'] = $public_result['success'] && $warning;
        if ($public_result['success'] && count($contexts) > 1) {
            $public_result['message'] = self::maybe_translate_sprintf(
                'Varnish warm-up verified %d HTML variants across %d public cookie contexts.', $refilled, count($contexts));
        }
        $public_result['originRevalidationRequired'] = $requires_verified_origin;
        $public_result['fallbackBlocked'] = false;
        $public_result['twoStageRefill'] = $two_stage;
        $public_result['invalidationCompleted'] = !$requires_verified_origin && !empty($invalidation['success']);
        $public_result['softPurgeRefreshFlow'] = $requires_verified_origin;
        $public_result['invalidation'] = $invalidation;

        if (empty($public_result['ownershipLost']) && method_exists(static::class, 'record_varnish_operation_result')) {
            self::record_varnish_operation_result(array(
                'success' => !empty($public_result['success']),
                'message' => (string) ($public_result['message'] ?? ''),
                'time' => time(),
                'operationType' => $context . '-refill',
                'operationId' => wp_generate_uuid4(),
                'label' => $context . '-' . substr(sha1(esc_url_raw((string) $url)), 0, 12),
                'requestCount' => max(0, (int) ($public_result['variantCount'] ?? 0)),
                'refillSuccessCount' => max(0, (int) ($public_result['refilledCount'] ?? 0)),
                'esiParentCount' => max(0, (int) ($public_result['esiParentVariantCount'] ?? 0)),
                'esiFragmentReferenceCount' => max(0, (int) ($public_result['esiFragmentReferenceCount'] ?? 0)),
            ));
        }
        return self::normalize_varnish_refill_result_state($public_result);
    }

    /**
     * Backward-compatible dashboard wrapper.
     *
     * @param string $url         Local public URL.
     * @param array  $warm_result Existing dashboard force-refresh result.
     * @return array
     */
    public static function refill_varnish_after_manual_warm($url, array $warm_result = array())
    {
        return self::refill_varnish_after_site_warm($url, $warm_result, 'manual');
    }


}
