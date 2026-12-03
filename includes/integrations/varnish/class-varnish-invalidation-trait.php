<?php
/**
 * Varnish invalidation orchestration for UltraCache.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Invalidation_Trait
{
        private static $varnish_after_purge_all_result = null;

        public static function get_varnish_after_purge_all_result()
        {
            return self::$varnish_after_purge_all_result;
        }

        public static function reset_varnish_after_purge_all_result()
        {
            self::$varnish_after_purge_all_result = null;
        }

        public function handle_varnish_after_purge_all($payload = array())
        {
            return self::run_varnish_after_purge_all($payload);
        }

        public static function run_varnish_after_purge_all($payload = array())
        {
            try {
                $result = self::perform_varnish_after_purge_all($payload);
            } catch (Throwable $error) {
                $result = array('success' => false, 'message' => self::sanitize_varnish_string($error->getMessage()), 'scope' => 'all');
            }
            $settings = self::get_dashboard_settings();
            $result['requested'] = !empty($settings['flushAllIncludeVarnish']) && self::is_varnish_runtime_enabled($settings);
            // This is the operation's response, not a receipt authorizing work.
            // Publish it before optional diagnostics so callers never read an
            // older operation or replace a real failure with "handled".
            self::$varnish_after_purge_all_result = self::sanitize_varnish_result($result);
            if (!empty($result['requested']) && empty($result['success'])) {
                self::record_cache_purge_error('varnish', 'flush_all_failed', (string) ($result['message'] ?? 'Varnish cache was not cleared.'), array('stage' => 'varnish'));
            }
            try {
                if (method_exists(static::class, 'record_multilingual_topology_backend_result')) {
                    self::record_multilingual_topology_backend_result('varnish', $result);
                }
            } catch (Throwable $error) {
                self::record_cache_purge_error('varnish', 'purge_result_diagnostic_failed', $error->getMessage(), array('stage' => 'result_projection'));
            }
            return $result;
        }

        private static function perform_varnish_after_purge_all($payload = array())
        {
            $payload = is_array($payload) ? $payload : array();
            $settings = self::get_dashboard_settings();
            if (!self::is_varnish_runtime_enabled($settings)) {
                return array('success' => false, 'skipped' => true, 'reason' => 'varnish-not-configured');
            }
            if (empty($settings['flushAllIncludeVarnish'])) {
                self::set_varnish_last_result(array(
                    'success' => false,
                    'skipped' => true,
                    'message' => self::maybe_translate('Varnish integration is enabled, but Flush All Include Varnish is OFF. Reverse-proxy cache was not purged.'),
                    'time'    => time(),
                    'scope'   => 'all',
                ));
                return array('success' => false, 'skipped' => true, 'reason' => 'varnish-not-included');
            }
            $result = self::varnish_flush_all_current_host();
            if (empty($result['success'])) {
                return $result;
            }

            $site_warm_requested = method_exists(static::class, 'should_include_varnish_in_site_warmup')
                && self::should_include_varnish_in_site_warmup();
            $warm_after_flush_enabled = !empty($settings['cronWarmStartAfterManualPurge'])
                && absint($settings['cronWarmPagesPerMinute'] ?? 0) > 0;

            $result['operationType'] = 'site-wide-flush';
            $result['refillQueued'] = false;
            $result['refillQueuedUrlCount'] = 0;
            $result['refillMode'] = $site_warm_requested && $warm_after_flush_enabled
                ? 'site-warm-pipeline'
                : 'none';
            // Queue diagnostics belong to the independent dashboard status read.
            if ('site-warm-pipeline' === $result['refillMode']) {
                $result['message'] .= ' ' . self::maybe_translate('Varnish will be warmed per page by the configured warm-after-flush site pipeline.');
            }
            self::set_varnish_last_result($result, false);
            return $result;
        }

        public function handle_varnish_after_purge_urls($urls, $scope = 'batch', $payload = array())
        {
            if (!is_array($urls)) {
                return;
            }

            // Content saves carry their selected warm intent; invalidation still runs when warming is off.
            $refill = !array_key_exists('varnish_refill', (array) $payload) || !empty($payload['varnish_refill']);
            $queue_decision = self::maybe_queue_varnish_invalidation($urls, (string) $scope, $refill);
            $queue_mode = sanitize_key((string) ($queue_decision['mode'] ?? 'failed'));
            if ('queued' === $queue_mode) {
                return;
            }

            $direct_urls = 'direct' === $queue_mode
                ? (array) ($queue_decision['directUrls'] ?? array())
                : (array) ($queue_decision['fallbackDirectUrls'] ?? array());
            if (empty($direct_urls)) {
                $terminal_result = (array) ($queue_decision['result'] ?? array());
                if (!empty($terminal_result)) {
                    self::set_varnish_last_result($terminal_result);
                }
                return;
            }

            $result = self::varnish_flush_url_batch($direct_urls, (string) $scope);
            $direct_invalidation_succeeded = !empty($result['success']);
            $result = self::apply_varnish_queue_decision_to_direct_result($result, $queue_decision);
            if ($direct_invalidation_succeeded) {
                $requires_verified_origin = 'soft' === sanitize_key((string) ($result['invalidationStrategy'] ?? ''));
                $pipeline_queue = $refill && 'lcp-refresh' !== sanitize_key((string) $scope)
                    && self::should_refill_after_targeted_varnish_invalidation()
                    && method_exists(static::class, 'enqueue_targeted_warm_pipeline_urls')
                    ? self::enqueue_targeted_warm_pipeline_urls($direct_urls, $requires_verified_origin, (string) $scope)
                    : array('success' => true, 'queued' => false, 'queuedUrlCount' => 0);
                $result['refillQueued'] = !empty($pipeline_queue['queued']);
                $result['refillQueuedUrlCount'] = max(0, (int) ($pipeline_queue['queuedUrlCount'] ?? 0));
                $result['refillMode'] = !empty($pipeline_queue['queued']) ? 'shared-page-warm-pipeline' : 'none';
                $result['strictOriginRequired'] = $requires_verified_origin;
                $result['queue'] = self::get_varnish_queue_stats();
                if (!empty($pipeline_queue['message'])) {
                    $result['message'] .= ' ' . (string) $pipeline_queue['message'];
                }
            }

            self::set_varnish_last_result($result, false);
        }

        private static function escape_varnish_vcl_string($value)
        {
            $value = (string) $value;
            $value = str_replace(array("\\", '"', "\r", "\n"), array('\\\\', '\"', '', ''), $value);

            return $value;
        }

        private static function build_varnish_ban_expression($host, $path = '', $all = false)
        {
            $host = self::escape_varnish_vcl_string($host);
            if ('' === $host) {
                return '';
            }

            if ($all) {
                return 'req.http.host == "' . $host . '" && req.url ~ ".*"';
            }

            $path = (string) $path;
            if ('' === $path) {
                $path = '/';
            }
            if ('/' !== $path[0]) {
                $path = '/' . $path;
            }

            $quoted = preg_quote($path, '/');
            $quoted = self::escape_varnish_vcl_string($quoted);

            return 'req.http.host == "' . $host . '" && req.url ~ "^' . $quoted . '$"';
        }

        private static function varnish_send_expr_to_all($expr, $label = '', array $endpoint_targets = array(), $diagnostic_probe = false, $method_override = '', $public_host = '', array $endpoint_methods = array())
        {
            $settings = self::get_varnish_cli_settings();
            $support = $settings['support'];

            if (empty($support['available'])) {
                $result = array(
                    'success' => false,
                    'partial' => false,
                    'message' => (string) $support['message'],
                    'time'    => time(),
                    'label'   => $label,
                    'operationType' => 'direct-invalidation',
                    'operationId' => wp_generate_uuid4(),
                    'configuredEndpointCount' => count((array) ($settings['servers'] ?? array())),
                    'endpointCount' => 0,
                    'successfulEndpointRequestCount' => 0,
                    'failedEndpointRequestCount' => 0,
                    'successfulEndpointTargets' => array(),
                    'failedEndpointTargets' => array(),
                    'attemptedEndpointTargets' => array(),
                    'details' => array(),
                );
                self::set_varnish_last_result($result);
                return $result;
            }

            if (empty($settings['enabled'])) {
                $result = array(
                    'success' => false,
                    'partial' => false,
                    'message' => self::maybe_translate('Varnish integration is disabled.'),
                    'time'    => time(),
                    'label'   => $label,
                    'operationType' => 'direct-invalidation',
                    'operationId' => wp_generate_uuid4(),
                    'configuredEndpointCount' => count((array) ($settings['servers'] ?? array())),
                    'endpointCount' => 0,
                    'successfulEndpointRequestCount' => 0,
                    'failedEndpointRequestCount' => 0,
                    'successfulEndpointTargets' => array(),
                    'failedEndpointTargets' => array(),
                    'attemptedEndpointTargets' => array(),
                    'details' => array(),
                );
                self::set_varnish_last_result($result);
                return $result;
            }

            if (empty($settings['servers'])) {
                $result = array(
                    'success' => false,
                    'partial' => false,
                    'message' => self::maybe_translate('No Varnish endpoints are configured.'),
                    'time'    => time(),
                    'label'   => $label,
                    'operationType' => 'direct-invalidation',
                    'operationId' => wp_generate_uuid4(),
                    'configuredEndpointCount' => 0,
                    'endpointCount' => 0,
                    'successfulEndpointRequestCount' => 0,
                    'failedEndpointRequestCount' => 0,
                    'successfulEndpointTargets' => array(),
                    'failedEndpointTargets' => array(),
                    'attemptedEndpointTargets' => array(),
                    'details' => array(),
                );
                self::set_varnish_last_result($result);
                return $result;
            }

            $configured_targets = array_values(array_filter(array_map('strval', (array) $settings['servers'])));
            $targets = empty($endpoint_targets)
                ? $configured_targets
                : self::resolve_varnish_invalidation_targets($configured_targets, $endpoint_targets);
            $requested_targets = array_values(array_unique(array_filter(array_map('strval', $endpoint_targets))));
            $missing_targets = empty($endpoint_targets)
                ? array()
                : array_values(array_diff($requested_targets, $targets));
            if (empty($targets) || !empty($missing_targets)) {
                $result = array(
                    'success' => false,
                    'partial' => false,
                    'skipped' => true,
                    'message' => self::maybe_translate('The requested Varnish endpoint set is not available in the current configuration.'),
                    'time' => time(),
                    'label' => $label,
                    'operationType' => 'direct-invalidation',
                    'operationId' => wp_generate_uuid4(),
                    'configuredEndpointCount' => count($configured_targets),
                    'endpointCount' => 0,
                    'successfulEndpointRequestCount' => 0,
                    'failedEndpointRequestCount' => 0,
                    'successfulEndpointTargets' => array(),
                    'failedEndpointTargets' => !empty($missing_targets) ? $missing_targets : $requested_targets,
                    'attemptedEndpointTargets' => array(),
                    'details' => array(),
                );
                self::set_varnish_last_result($result);
                return $result;
            }

            $mode = self::sanitize_varnish_mode($settings['mode'] ?? 'http');
            $method_override = strtoupper(sanitize_key((string) $method_override));
            $effective_method = 'admin' === $mode
                ? 'BAN'
                : (in_array($method_override, array('PURGE', 'BAN'), true)
                    ? $method_override
                    : (('PURGE' === strtoupper((string) ($settings['method'] ?? 'BAN'))) ? 'PURGE' : 'BAN'));

            $details = array();
            $successful_targets = array();
            $failed_targets = array();
            $used_methods = array();
            $request_count = 0;
            foreach ($targets as $server) {
                $server_method = 'http' === $mode && isset($endpoint_methods[$server])
                    ? $endpoint_methods[$server] : $effective_method;
                $used_methods[$server_method] = true;
                $res = self::varnish_command_for_expr(
                    $server,
                    $settings['key'],
                    $settings['timeout'],
                    $expr,
                    $server_method,
                    (bool) $diagnostic_probe && 'http' === $mode,
                    1,
                    $public_host
                );
                ++$request_count;
                $attempts = array(array('method' => $server_method, 'code' => absint($res['code'] ?? 0),
                    'success' => !empty($res['ok']), 'detail' => (string) ($res['detail'] ?? '')));
                // Negotiate a receiver's HTTP method only after an actual
                // rejection, keeping the same requested host expression.
                // Explicit diagnostic method measurements never take this retry.
                $site_flush = in_array($label, array('html-host', 'entire-host'), true);
                if ('http' === $mode && !$diagnostic_probe && $site_flush && empty($res['ok'])
                    && in_array(absint($res['code'] ?? 0), array(405, 501), true)) {
                    $server_method = 'BAN' === $server_method ? 'PURGE' : 'BAN';
                    $used_methods[$server_method] = true;
                    $res = self::varnish_command_for_expr($server, $settings['key'], $settings['timeout'],
                        $expr, $server_method, false, 1, $public_host);
                    ++$request_count;
                    $attempts[] = array('method' => $server_method, 'code' => absint($res['code'] ?? 0),
                        'success' => !empty($res['ok']), 'detail' => (string) ($res['detail'] ?? ''));
                }
                $success = !empty($res['ok']);
                if ($success && 'http' === $mode && !$diagnostic_probe && $site_flush) {
                    // Remember the accepted wire method, not a scope approval.
                    try {
                        self::update_varnish_endpoint_capability_profile('http', $server,
                            array(('html-host' === $label ? 'htmlFlushMethod' : 'hostFlushMethod') => $server_method), $settings);
                    } catch (Throwable $error) {
                        Ultra_Cache_Error_History::record('varnish', 'method_preference_write_failed',
                            self::sanitize_varnish_string($error->getMessage()), array('stage' => 'site-flush-method', 'detail' => $server));
                    }
                }
                if ($success) {
                    $successful_targets[] = (string) $server;
                } else {
                    $failed_targets[] = (string) $server;
                }
                $details[] = array(
                    'server'  => $server,
                    'method'  => $server_method,
                    'success' => $success,
                    'detail'  => self::sanitize_varnish_string((string) ($res['detail'] ?? '')),
                    'code'    => absint($res['code'] ?? 0),
                    'attempts' => $attempts,
                );
            }

            $endpoint_count = count($details);
            $successful_count = count($successful_targets);
            $failed_count = count($failed_targets);
            $all_ok = $endpoint_count > 0 && 0 === $failed_count;
            $partial = $successful_count > 0 && $failed_count > 0;
            $effective_method = count($used_methods) > 1 ? 'MIXED' : $effective_method;
            $action_label = 'admin' === $mode ? 'admin BAN' : $effective_method;

            if ($all_ok) {
                $message = self::maybe_translate_sprintf('Varnish %1$s succeeded on %2$d endpoint(s).', $action_label, $endpoint_count);
            } elseif ($partial) {
                $message = self::maybe_translate_sprintf(
                    'Varnish %1$s succeeded on %2$d endpoint(s) and failed on %3$d endpoint(s).',
                    $action_label,
                    $successful_count,
                    $failed_count
                );
            } else {
                $message = self::maybe_translate_sprintf('Varnish %s failed on every configured endpoint.', $action_label);
            }

            $result = array(
                'success' => $all_ok,
                'partial' => $partial,
                'message' => $message,
                'time'    => time(),
                'mode'    => (string) ($settings['mode'] ?? 'http'),
                'method'  => $effective_method,
                'effectiveMethod' => $action_label,
                'endpointCount' => $endpoint_count,
                'configuredEndpointCount' => count((array) $settings['servers']),
                'successfulEndpointRequestCount' => $successful_count,
                'failedEndpointRequestCount' => $failed_count,
                'successfulEndpointTargets' => array_values($successful_targets),
                'failedEndpointTargets' => array_values($failed_targets),
                'attemptedEndpointTargets' => array_values($targets),
                'adminModeUsed' => ('admin' === ($settings['mode'] ?? 'http')),
                'httpEndpointModeUsed' => ('http' === ($settings['mode'] ?? 'http')),
                'secretConfigured' => !empty($settings['key']),
                'label'   => $label,
                'operationType' => 'direct-invalidation',
                'operationId' => wp_generate_uuid4(),
                'requestCount' => $request_count,
                'details' => $details,
            );

            self::set_varnish_last_result($result);
            return $result;
        }

        public static function varnish_flush_url($url, $strategy_override = '', $scope = 'url')
        {
            return self::varnish_flush_url_batch(array($url), $scope, $strategy_override);
        }

        protected static function varnish_flush_url_hard($url)
        {
            return self::varnish_flush_url_batch(array($url), 'behavior-hard', 'hard');
        }

        /**
         * Invalidate one canonical page after its disk HTML/CSS warm stages and
         * immediately before Varnish refill. The hard strategy is intentional:
         * a warm must not reuse a still-fresh object that predates the new disk HTML.
         *
         * @param string $url     Canonical local page URL.
         * @param string $context Warm source label.
         * @return array
         */
        protected static function varnish_invalidate_url_before_warm_refill($url, $context = 'site-warm')
        {
            $context = sanitize_key((string) $context);
            if ('' === $context) {
                $context = 'site-warm';
            }

            return self::varnish_flush_url_batch(
                array($url),
                substr($context . '-warm-refill', 0, 64),
                'hard'
            );
        }
}
