<?php
/**
 * Capability-driven Varnish runtime planning for UltraCache.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Runtime_Planner_Trait
{
    /**
     * Return the bounded URL limit used by the degraded site-flush fallback.
     *
     * @return int
     */
    private static function get_varnish_known_url_fallback_limit()
    {
        $limit = (int) apply_filters('ultracache_varnish_known_url_fallback_limit', 5000);
        return max(1, min(5000, $limit));
    }


    /**
     * Return whether the runtime can build a bounded list of known local URLs.
     *
     * @return bool
     */
    private static function can_build_varnish_known_url_fallback()
    {
        return class_exists('Ultra_Cache_Engine')
            && method_exists('Ultra_Cache_Engine', 'get_instance');
    }

    /**
     * Build the bounded local URL set used when no verified site-wide scope exists.
     *
     * This is intentionally a degraded fallback. It can invalidate every URL known
     * to the UltraCache crawl planner, but it is not equivalent to an entire-host
     * BAN because unknown, uncrawled, or non-WordPress objects may remain cached.
     *
     * @param int $limit Maximum URL count.
     * @return array<string,mixed>
     */
    private static function get_varnish_known_url_fallback_set($limit = 0)
    {
        $limit = $limit > 0 ? min(self::get_varnish_known_url_fallback_limit(), absint($limit)) : self::get_varnish_known_url_fallback_limit();
        $urls = array();
        $candidates = array();
        $source = 'unavailable';
        $error = '';

        if (self::can_build_varnish_known_url_fallback()) {
            try {
                $engine = Ultra_Cache_Engine::get_instance();
                if ($engine && method_exists($engine, 'get_crawl_urls')) {
                    $source = 'full-crawl-plan';
                    $crawl = $engine->get_crawl_urls('full');
                    $candidates = is_array($crawl) ? $crawl : array();
                }
            } catch (Throwable $error_object) {
                $error = self::sanitize_varnish_string($error_object->getMessage());
            }
        }

        $home = esc_url_raw(home_url('/'));
        if ('' !== $home) {
            array_unshift($candidates, $home);
            if ('unavailable' === $source) {
                $source = 'home-only';
            }
        }

        $received = 0;
        $rejected = 0;
        $scan_limit = max(100, $limit * 4);
        foreach ($candidates as $candidate) {
            if (count($urls) >= $limit || $received >= $scan_limit) { break; }
            $prepared = self::prepare_varnish_invalidation_urls(array($candidate));
            $received++;
            $rejected += absint($prepared['rejectedCount'] ?? 0);
            foreach ((array) ($prepared['urls'] ?? array()) as $item) {
                $url = (string) ($item['url'] ?? '');
                if ('' !== $url) { $urls[$url] = $url; }
            }
        }
        $canonical_urls = array_values($urls);

        return array(
            'urls' => array_slice(array_values(array_unique($canonical_urls)), 0, $limit),
            'count' => min($limit, count($canonical_urls)),
            'limit' => $limit,
            'bounded' => count($canonical_urls) >= $limit,
            'source' => sanitize_key($source),
            'error' => $error,
            'receivedCount' => $received,
            'rejectedCount' => $rejected,
        );
    }

    /**
     * Return the normalized runtime fallback outcome when no immediate operation
     * can be safely executed.
     *
     * @param array $dashboard_settings Dashboard settings.
     * @return array<string,mixed>
     */
    private static function get_varnish_ttl_runtime_fallback(array $dashboard_settings)
    {
        $shared_delivery = self::is_varnish_enabled($dashboard_settings);
        $automation = self::get_varnish_automation_policy($dashboard_settings);
        $ttl_minutes = max(1, absint($automation['freshTtlMinutes'] ?? 1440))
            + (int) ceil(max(0, (int) ($automation['staleWhileRevalidateSeconds'] ?? 0)) / MINUTE_IN_SECONDS);

        return array(
            'available' => $shared_delivery,
            'strategy' => $shared_delivery ? 'ttl-expiry' : 'none',
            'outcome' => $shared_delivery ? 'degraded' : 'unsupported',
            'ttlMinutes' => $shared_delivery ? $ttl_minutes : 0,
        );
    }

    /**
     * Select automatic site scope from the static-object route. Missing scan
     * results select the entire host instead of cancelling the requested flush.
     *
     * @param string $static_route  Observed public static-object route.
     * @return array<string,string>
     */
    private static function get_varnish_auto_site_flush_choice($static_route)
    {
        $html_only = 'varnish-bypass' === sanitize_key((string) $static_route);
        return array(
            'strategy' => $html_only ? 'html-flush' : 'host-flush',
            'scope' => $html_only ? 'html' : 'host',
            'outcome' => 'complete',
            'reason' => $html_only
                ? self::maybe_translate('Automatic site flush selects HTML pages because public static objects bypass Varnish.')
                : self::maybe_translate('Automatic site flush selects the entire site host so Varnish-owned static objects are included.'),
        );
    }

    /**
     * Read the current inputs shared by the displayed runtime plans.
     *
     * @param string $strategy_override Optional requested strategy.
     * @return array<string,mixed>
     */
    private static function get_varnish_runtime_plan_inputs($strategy_override = '')
    {
        $settings = self::get_varnish_cli_settings();
        $dashboard_settings = self::get_dashboard_settings();
        $registry = self::get_varnish_endpoint_capability_registry_status($settings);
        $configured_strategy = self::get_varnish_invalidation_strategy_status($settings, '', $registry);
        return array(
            'settings' => $settings,
            'dashboardSettings' => $dashboard_settings,
            'registry' => $registry,
            'exactCapability' => self::get_varnish_exact_invalidation_capability($settings, $registry, $configured_strategy),
            'strategyStatus' => '' === $strategy_override ? $configured_strategy
                : self::get_varnish_invalidation_strategy_status($settings, $strategy_override, $registry),
            'ttlFallback' => self::get_varnish_ttl_runtime_fallback($dashboard_settings),
        );
    }

    /** Build one plan from fresh inputs, or the same inputs already read for this status. */
    private static function plan_varnish_runtime_operation($operation, array $context = array(), array $inputs = array())
    {
        $operation = sanitize_key((string) $operation);
        if (!$inputs) {
            $inputs = self::get_varnish_runtime_plan_inputs(sanitize_key((string) ($context['strategyOverride'] ?? '')));
        }
        $settings = $inputs['settings'];
        $dashboard_settings = $inputs['dashboardSettings'];
        $registry = $inputs['registry'];
        $effective = is_array($registry['effective'] ?? null) ? $registry['effective'] : array();
        $exact_capability = $inputs['exactCapability'];
        $strategy_status = $inputs['strategyStatus'];
        $ttl_fallback = $inputs['ttlFallback'];
        $transport_available = !empty($settings['support']['available'])
            && !empty($settings['enabled'])
            && !empty($settings['servers'])
            && ('admin' !== (string) ($settings['mode'] ?? 'http') || !empty($settings['secretConfigured']));
        $exact_verified = $transport_available && !empty($exact_capability['verified']);
        $batch_ban_verified = $transport_available && !empty($effective['batchBan']);
        $mode = self::sanitize_varnish_mode($settings['mode'] ?? 'http');
        $method = ('PURGE' === strtoupper((string) ($settings['method'] ?? 'BAN'))) ? 'PURGE' : 'BAN';
        $hard_strategy = 'admin' === $mode ? 'admin-ban' : ('PURGE' === $method ? 'exact-purge' : 'exact-ban');
        $effective_strategy = sanitize_key((string) ($strategy_status['effective'] ?? strtolower($method)));
        $targeted_strategy = 'soft' === $effective_strategy
            ? 'soft-purge'
            : ('admin' === $mode
                ? 'admin-ban'
                : ('ban' === $effective_strategy ? 'exact-ban' : 'exact-purge'));
        $test_probe_active = method_exists(static::class, 'is_varnish_test_run_active')
            && self::is_varnish_test_run_active();
        $probe_strategy = sanitize_key((string) ($context['probeStrategy'] ?? ''));
        $probe_scope = sanitize_key((string) ($context['probeScope'] ?? ''));
        $probe_endpoints = (array) ($context['probeEndpoints'] ?? array());
        $probe_urls = (array) ($context['probeUrls'] ?? array());
        $probe_authorized = '' !== $probe_strategy
            && '' !== $probe_scope
            && method_exists(static::class, 'is_varnish_capability_probe_authorized')
            && self::is_varnish_capability_probe_authorized($operation, array(
                'strategy' => $probe_strategy,
                'requestedScope' => $probe_scope,
                'endpoints' => $probe_endpoints,
                'urls' => $probe_urls,
            ));
        $base = array(
            'plannerVersion' => 1,
            'operation' => $operation,
            'canExecute' => false,
            'selectedStrategy' => 'none',
            'fallbackStrategy' => (string) $ttl_fallback['strategy'],
            'plannedOutcome' => (string) $ttl_fallback['outcome'],
            'usingFallback' => false,
            'reason' => '',
            'mode' => $mode,
            'method' => $method,
            'configuredStrategy' => sanitize_key((string) ($strategy_status['configured'] ?? '')),
            'effectiveTargetedStrategy' => $targeted_strategy,
            'softPurgeVerified' => 'soft-purge' === $targeted_strategy,
            'exactInvalidationVerified' => $exact_verified,
            'batchBanVerified' => $batch_ban_verified,
            'htmlFlushVerified' => !empty($effective['htmlFlush']),
            'hostFlushVerified' => !empty($effective['hostFlush']),
            'configuredEndpointCount' => absint($registry['configuredEndpointCount'] ?? count((array) ($settings['servers'] ?? array()))),
            'verifiedExactEndpointCount' => absint($registry['verifiedExactEndpointCount'] ?? 0),
            'registryStatus' => sanitize_key((string) ($registry['status'] ?? 'unverified')),
            'mixedTopology' => !empty($registry['mixedTopology']),
            'testProbeActive' => $test_probe_active,
            'capabilityProbeAuthorized' => $probe_authorized,
            'ttlFallbackAvailable' => !empty($ttl_fallback['available']),
            'ttlFallbackMinutes' => absint($ttl_fallback['ttlMinutes'] ?? 0),
            'knownUrlFallbackAvailable' => $exact_verified && self::can_build_varnish_known_url_fallback(),
            'knownUrlCount' => 0,
            'knownUrlLimit' => self::get_varnish_known_url_fallback_limit(),
            'knownUrlSource' => '',
            'knownUrlSetBounded' => false,
            'knownUrlDiscoveryError' => '',
            'requestedScope' => '',
            'effectiveScope' => 'unsupported',
            'directScope' => '',
            'staticRoute' => 'unverified',
        );

        if ('targeted' === $operation) {
            if ($probe_authorized && $transport_available) {
                $base['canExecute'] = true;
                $base['selectedStrategy'] = $targeted_strategy;
                $base['fallbackStrategy'] = 'none';
                $base['plannedOutcome'] = 'complete';
                $base['usingFallback'] = false;
                $base['reason'] = self::maybe_translate('The scoped Varnish capability probe may exercise only its authorized production operation before runtime proof is stored.');
                return $base;
            }

            if ($transport_available) {
                $base['canExecute'] = true;
                $base['selectedStrategy'] = $targeted_strategy;
                $base['plannedOutcome'] = !empty($strategy_status['usingFallback']) ? 'degraded' : 'complete';
                $base['usingFallback'] = !empty($strategy_status['usingFallback']);
                $base['fallbackStrategy'] = !empty($strategy_status['usingFallback']) ? $hard_strategy : 'none';
                $base['reason'] = self::sanitize_varnish_string((string) ($strategy_status['message'] ?? ''));
                if (!$exact_verified) {
                    $base['reason'] .= ' ' . self::maybe_translate('Exact scope has not been behavior-verified. The configured invalidation request will still be attempted.');
                }
                return $base;
            }

            $base['usingFallback'] = !empty($ttl_fallback['available']);
            $base['reason'] = self::sanitize_varnish_string(
                (string) ($exact_capability['message'] ?? self::maybe_translate('Exact Varnish invalidation is not verified.'))
            );
            return $base;
        }

        $requested_scope = sanitize_key((string) ($context['requestedScope'] ?? 'configured'));
        $configured_scope = self::sanitize_varnish_flush_scope($settings['flushScope'] ?? 'auto');
        if (in_array($requested_scope, array('', 'configured', 'site'), true)) {
            $requested_scope = $configured_scope;
        } elseif (in_array($requested_scope, array('entire-host', 'all', 'all-host'), true)) {
            $requested_scope = 'host';
        } else {
            $requested_scope = self::sanitize_varnish_flush_scope($requested_scope);
        }
        $base['requestedScope'] = $requested_scope;

        if ('auto' === $requested_scope && method_exists(static::class, 'get_varnish_capability_diagnostic')) {
            $topology_diagnostic = self::get_varnish_capability_diagnostic(
                'topology',
                array('html-invalidation')
            );
            if (empty($topology_diagnostic['configurationChanged'])) {
                $base['staticRoute'] = sanitize_key((string) ($topology_diagnostic['staticRoute'] ?? 'unverified'));
            }
        }

        if ($probe_authorized && $transport_available && in_array($requested_scope, array('html', 'host'), true)) {
            $expected_strategy = 'html' === $requested_scope ? 'html-flush' : 'host-flush';
            if ($probe_strategy === $expected_strategy && $probe_scope === $requested_scope) {
                $base['canExecute'] = true;
                $base['selectedStrategy'] = $expected_strategy;
                $base['fallbackStrategy'] = 'none';
                $base['plannedOutcome'] = 'complete';
                $base['usingFallback'] = false;
                $base['effectiveScope'] = $requested_scope;
                $base['directScope'] = $requested_scope;
                $base['reason'] = self::maybe_translate('The scoped Varnish capability probe may exercise only its authorized production site-flush operation before runtime proof is stored.');
                return $base;
            }
        }

        $scope = self::resolve_varnish_flush_scope($requested_scope);
        $base['requestedScope'] = $scope['requested'];
        if ($transport_available && in_array($scope['effective'], array('html', 'host'), true)) {
            $base['canExecute'] = true;
            $base['selectedStrategy'] = 'html' === $scope['effective'] ? 'html-flush' : 'host-flush';
            $base['fallbackStrategy'] = 'none';
            $base['plannedOutcome'] = 'complete';
            $base['usingFallback'] = false;
            $base['effectiveScope'] = $scope['effective'];
            $base['directScope'] = $scope['effective'];
            $base['reason'] = self::maybe_translate('The configured site-flush request will be attempted. Stored diagnostic proof is not required.');
        } else {
            $base['reason'] = (string) $scope['fallbackReason'];
        }
        return $base;
    }

    /**
     * Strip internal URL payloads before exposing a runtime plan.
     *
     * @param array $plan Runtime plan.
     * @return array<string,mixed>
     */
    private static function sanitize_varnish_runtime_plan(array $plan)
    {
        unset($plan['knownUrls']);
        return self::sanitize_varnish_result($plan);
    }

    /**
     * Attach a normalized runtime outcome to an operation result.
     *
     * @param array $result             Operation result.
     * @param array $plan               Runtime plan.
     * @param bool  $execution_attempted Whether a transport operation was attempted.
     * @return array<string,mixed>
     */
    private static function finalize_varnish_runtime_result(array $result, array $plan, $execution_attempted = true)
    {
        if (empty($result['operationId'])) { $result['operationId'] = wp_generate_uuid4(); }
        if (!empty($result['partial'])) {
            $outcome = 'partial';
        } elseif (!empty($result['success'])) {
            $outcome = 'degraded' === (string) ($plan['plannedOutcome'] ?? '') ? 'degraded' : 'complete';
        } elseif (!$execution_attempted) {
            $outcome = (string) ($plan['plannedOutcome'] ?? 'unsupported');
        } elseif (!empty($result['unsupported'])) {
            $outcome = !empty($plan['ttlFallbackAvailable']) ? 'degraded' : 'unsupported';
        } else {
            $outcome = 'failed';
        }

        if (!in_array($outcome, array('complete', 'partial', 'degraded', 'unsupported', 'failed'), true)) {
            $outcome = 'failed';
        }

        $result['runtimeOutcome'] = $outcome;
        $result['runtimeComplete'] = 'complete' === $outcome;
        $result['runtimePartial'] = 'partial' === $outcome;
        $result['runtimeDegraded'] = 'degraded' === $outcome;
        $result['runtimeUnsupported'] = 'unsupported' === $outcome;
        $result['runtimeFailed'] = 'failed' === $outcome;
        $result['runtimeStrategy'] = sanitize_key((string) ($plan['selectedStrategy'] ?? 'none'));
        $result['runtimeFallbackStrategy'] = sanitize_key((string) ($plan['fallbackStrategy'] ?? 'none'));
        $result['runtimeUsingFallback'] = !empty($plan['usingFallback']);
        $result['runtimeExecutionAttempted'] = (bool) $execution_attempted;
        $result['runtimePlan'] = self::sanitize_varnish_runtime_plan($plan);

        if (
            $execution_attempted
            && in_array($outcome, array('partial', 'failed'), true)
            && empty($result['invalidationSuccess'])
            && method_exists(static::class, 'record_varnish_runtime_failure')
        ) {
            self::record_varnish_runtime_failure($result, $plan);
        }

        return $result;
    }

    /**
     * Build a no-transport result for TTL-expiry or unsupported fallback.
     *
     * @param array  $plan           Runtime plan.
     * @param string $operation_type Result operation type.
     * @param string $scope          Result scope.
     * @param array  $extra          Additional result fields.
     * @return array<string,mixed>
     */
    private static function build_varnish_runtime_fallback_result(array $plan, $operation_type, $scope, array $extra = array())
    {
        $ttl_minutes = absint($plan['ttlFallbackMinutes'] ?? 0);
        $message = self::sanitize_varnish_string((string) ($plan['reason'] ?? ''));
        if ('degraded' === (string) ($plan['plannedOutcome'] ?? '') && $ttl_minutes > 0) {
            $message .= ' ' . self::maybe_translate_sprintf(
                'No immediate Varnish invalidation was attempted. The configured maximum shared-cache lifetime, including stale serving, is %d minutes; this does not confirm that existing objects were invalidated.',
                $ttl_minutes
            );
        }

        $result = array_merge(array(
            'success' => false,
            'partial' => false,
            'skipped' => true,
            'unsupported' => 'unsupported' === (string) ($plan['plannedOutcome'] ?? ''),
            'degraded' => 'degraded' === (string) ($plan['plannedOutcome'] ?? ''),
            'message' => trim($message),
            'time' => time(),
            'operationType' => sanitize_key((string) $operation_type),
            'scope' => sanitize_key((string) $scope),
            'requestCount' => 0,
            'successfulEndpointRequestCount' => 0,
            'failedEndpointRequestCount' => 0,
            'details' => array(),
        ), $extra);

        return self::finalize_varnish_runtime_result($result, $plan, false);
    }

    /**
     * Execute the planned site-level strategy.
     *
     * @param string $requested_scope Requested site scope.
     * @return array<string,mixed>
     */
    private static function execute_varnish_site_runtime_plan($requested_scope = 'configured', array $context = array())
    {
        $planning_context = array_merge($context, array(
            'requestedScope' => $requested_scope,
            'includeKnownUrls' => true,
        ));
        $plan = self::plan_varnish_runtime_operation('site-flush', $planning_context);
        $strategy = sanitize_key((string) ($plan['selectedStrategy'] ?? 'none'));

        if (in_array($strategy, array('html-flush', 'host-flush'), true) && !empty($plan['directScope'])) {
            $result = self::execute_varnish_site_flush((string) $plan['directScope'], $plan, $planning_context);
            $result = self::finalize_varnish_runtime_result($result, $plan, true);
            self::set_varnish_last_result($result, false);
            return $result;
        }

        $result = self::build_varnish_runtime_fallback_result(
            $plan,
            'site-flush',
            'all',
            array(
                'configuredScope' => self::sanitize_varnish_flush_scope(self::get_varnish_cli_settings()['flushScope'] ?? 'auto'),
                'requestedScope' => sanitize_key((string) ($plan['requestedScope'] ?? $requested_scope)),
                'effectiveScope' => 'unsupported',
                'knownUrlFallback' => false,
                'knownUrlCount' => absint($plan['knownUrlCount'] ?? 0),
            )
        );
        self::set_varnish_last_result($result);
        return $result;
    }

    /**
     * Expose current planner decisions without executing a transport action.
     *
     * @return array<string,mixed>
     */
    public static function get_varnish_runtime_planner_status(array $inputs = array())
    {
        // These are three views of the same current inputs, not three reads of
        // the same registry. Standalone operations still collect fresh inputs.
        if (!$inputs) { $inputs = self::get_varnish_runtime_plan_inputs(); }
        return array(
            'plannerVersion' => 1,
            'targeted' => self::sanitize_varnish_runtime_plan(
                self::plan_varnish_runtime_operation('targeted', array(), $inputs)
            ),
            'site' => self::sanitize_varnish_runtime_plan(
                self::plan_varnish_runtime_operation('site-flush', array('requestedScope' => 'configured'), $inputs)
            ),
            'entireHost' => self::sanitize_varnish_runtime_plan(
                self::plan_varnish_runtime_operation('site-flush', array('requestedScope' => 'host'), $inputs)
            ),
        );
    }
}
