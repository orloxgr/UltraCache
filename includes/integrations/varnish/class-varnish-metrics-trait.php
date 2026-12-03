<?php
/**
 * Bounded production Varnish operation diagnostics for UltraCache.
 *
 * Diagnostic results are stored separately by the diagnostic actions layer.
 * Current queue lifecycle counts come directly from the queue table and are
 * not duplicated in this option.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Metrics_Trait
{
    /** @var array|null */
    private static $varnish_metrics_state_cache = null;

    /** @var bool */
    private static $varnish_metrics_state_dirty = false;

    /** @var bool */
    private static $varnish_metrics_shutdown_registered = false;

    /** @var array<string,bool> */
    private static $varnish_metrics_recorded_operations = array();

    private static function get_varnish_metrics_option_name()
    {
        return 'ultracache_varnish_metrics_v1';
    }

    private static function get_default_varnish_metrics_state()
    {
        return array(
            'version' => 5,
            'updatedAt' => 0,
            'windowStartedAt' => time(),
            'operations' => array(
                'invalidationOperations' => 0,
                'invalidatedUrls' => 0,
                'endpointFailures' => 0,
                'refillAttempts' => 0,
                'refillSuccesses' => 0,
                'refillFailures' => 0,
                'esiFragmentInvalidations' => 0,
                'esiFragmentInvalidationFailures' => 0,
                'esiWarmParentVariants' => 0,
                'esiWarmFragmentReferences' => 0,
            ),
            'runtimeOutcomes' => array(
                'complete' => 0,
                'partial' => 0,
                'degraded' => 0,
                'unsupported' => 0,
                'failed' => 0,
            ),
            'runtimeStrategies' => array(
                'exact-purge' => 0,
                'exact-ban' => 0,
                'admin-ban' => 0,
                'soft-purge' => 0,
                'html-flush' => 0,
                'host-flush' => 0,
                'known-url-exact-purge' => 0,
                'known-url-exact-ban' => 0,
                'known-url-admin-ban' => 0,
                'ttl-expiry' => 0,
                'other' => 0,
            ),
        );
    }


    private static function sanitize_varnish_metrics_state($value)
    {
        $defaults = self::get_default_varnish_metrics_state();
        if (!is_array($value)) {
            return $defaults;
        }

        $state = $defaults;
        $state['updatedAt'] = max(0, (int) ($value['updatedAt'] ?? 0));
        $state['windowStartedAt'] = max(1, (int) ($value['windowStartedAt'] ?? $defaults['windowStartedAt']));

        foreach (array('operations', 'runtimeOutcomes', 'runtimeStrategies') as $section) {
            $stored = is_array($value[$section] ?? null) ? $value[$section] : array();
            foreach ($state[$section] as $key => $default) {
                $state[$section][$key] = max(0, (int) ($stored[$key] ?? $default));
            }
        }

        return $state;
    }

    private static function get_varnish_metrics_state()
    {
        if (is_array(self::$varnish_metrics_state_cache)) {
            return self::$varnish_metrics_state_cache;
        }

        self::$varnish_metrics_state_cache = self::sanitize_varnish_metrics_state(
            get_option(self::get_varnish_metrics_option_name(), array())
        );

        return self::$varnish_metrics_state_cache;
    }

    private static function set_varnish_metrics_state(array $state)
    {
        self::$varnish_metrics_state_cache = self::sanitize_varnish_metrics_state($state);
        self::$varnish_metrics_state_cache['updatedAt'] = time();
        self::$varnish_metrics_state_dirty = true;

        if (!self::$varnish_metrics_shutdown_registered) {
            self::$varnish_metrics_shutdown_registered = true;
            register_shutdown_function(array(__CLASS__, 'flush_varnish_metrics_state'));
        }
    }

    public static function flush_varnish_metrics_state()
    {
        global $wpdb;
        if (!self::$varnish_metrics_state_dirty || !is_array(self::$varnish_metrics_state_cache)) {
            return true;
        }

        $expected = self::sanitize_varnish_metrics_state(self::$varnish_metrics_state_cache);
        $updated = update_option(
            self::get_varnish_metrics_option_name(),
            $expected,
            false
        );
        if (!$updated) {
            // update_option also returns false for an unchanged value; distinguish that from failure.
            $stored = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::get_varnish_metrics_option_name()));
            if ('' !== (string) $wpdb->last_error || $expected !== maybe_unserialize($stored)) { return false; }
        }
        self::$varnish_metrics_state_dirty = false;
        return true;
    }

    /**
     * Normalize an endpoint label used by transport responses.
     *
     * @param mixed $endpoint Endpoint identity.
     * @return string
     */
    private static function normalize_varnish_metrics_endpoint_label($endpoint)
    {
        if (is_array($endpoint)) {
            $scheme = sanitize_key((string) ($endpoint['scheme'] ?? ''));
            $host = sanitize_text_field((string) ($endpoint['host'] ?? ''));
            $port = absint($endpoint['port'] ?? 0);
            if (false !== strpos($host, ':') && '[' !== substr($host, 0, 1)) {
                $host = '[' . $host . ']';
            }
            $endpoint = (in_array($scheme, array('http', 'https'), true) ? $scheme . '://' : '') . $host . ($port > 0 ? ':' . $port : '');
        }

        $endpoint = trim(sanitize_text_field((string) $endpoint));
        return strlen($endpoint) > 190 ? substr($endpoint, 0, 190) : $endpoint;
    }

    /**
     * Record only production endpoint failures.
     *
     * @param mixed  $endpoint    Endpoint identity. Intentionally unused.
     * @param string $mode        Endpoint mode. Intentionally unused.
     * @param bool   $success     Whether the endpoint request succeeded.
     * @param int    $duration_ms Request duration. Intentionally unused.
     * @param string $detail      Request detail. Intentionally unused.
     * @return void
     */
    private static function record_varnish_endpoint_result($endpoint, $mode, $success, $duration_ms, $detail = '')
    {
        if (!ultracache_debug_enabled()) { return; }
        unset($endpoint, $mode, $duration_ms, $detail);
        if ($success || (method_exists(static::class, 'is_varnish_test_run_active') && self::is_varnish_test_run_active())) {
            return;
        }

        $state = self::get_varnish_metrics_state();
        $state['operations']['endpointFailures']++;
        self::set_varnish_metrics_state($state);
    }

    private static function get_varnish_operation_fingerprint(array $result)
    {
        // Only an explicit event identity can establish that two reports are duplicates.
        $identity = (string) ($result['operationId'] ?? '');
        return '' !== $identity ? hash('sha256', $identity) : wp_generate_uuid4();
    }

    /**
     * Record compact production invalidation and refill outcomes.
     *
     * @param array $result Operation result.
     * @return void
     */
    private static function record_varnish_operation_result(array $result)
    {
        if (!ultracache_debug_enabled()) { return; }
        if (empty($result) || !isset($result['time'])) {
            return;
        }
        if (method_exists(static::class, 'is_varnish_test_run_active') && self::is_varnish_test_run_active()) {
            return;
        }

        $operation_type = sanitize_key((string) ($result['operationType'] ?? ''));
        $test_type = sanitize_key((string) ($result['testType'] ?? ''));
        if (0 === strpos($operation_type, 'diagnostic-') || in_array($test_type, array('basic', 'behavior'), true)) {
            return;
        }

        $fingerprint = self::get_varnish_operation_fingerprint($result);
        if (isset(self::$varnish_metrics_recorded_operations[$fingerprint])) {
            return;
        }
        self::$varnish_metrics_recorded_operations[$fingerprint] = true;
        if (count(self::$varnish_metrics_recorded_operations) > 50) {
            self::$varnish_metrics_recorded_operations = array_slice(self::$varnish_metrics_recorded_operations, -50, null, true);
        }

        $state = self::get_varnish_metrics_state();
        $operations = $state['operations'];

        $is_invalidation = false !== strpos($operation_type, 'invalidation')
            || 'site-flush' === $operation_type
            || isset($result['fullyInvalidatedUrlCount']);
        if ($is_invalidation) {
            $operations['invalidationOperations']++;
            $fully_invalidated = max(0, (int) ($result['fullyInvalidatedUrlCount'] ?? 0));
            if ($fully_invalidated < 1 && !empty($result['success'])) {
                $fully_invalidated = max(0, (int) ($result['uniqueUrlCount'] ?? 0));
            }
            $operations['invalidatedUrls'] += $fully_invalidated;
        }

        if (false !== strpos($operation_type, 'refill') && empty($result['skipped'])) {
            $operations['refillAttempts']++;
            if (!empty($result['success'])) {
                $operations['refillSuccesses']++;
            } else {
                $operations['refillFailures']++;
            }
        }

        $operations['esiWarmParentVariants'] += max(0, (int) ($result['esiParentCount'] ?? 0));
        $operations['esiWarmFragmentReferences'] += max(0, (int) ($result['esiFragmentReferenceCount'] ?? 0));
        $state['operations'] = $operations;

        $runtime_outcome = sanitize_key((string) ($result['runtimeOutcome'] ?? ''));
        if (isset($state['runtimeOutcomes'][$runtime_outcome])) {
            $state['runtimeOutcomes'][$runtime_outcome]++;
        }
        $runtime_strategy = sanitize_key((string) ($result['runtimeStrategy'] ?? ''));
        if ('' !== $runtime_strategy) {
            if (!isset($state['runtimeStrategies'][$runtime_strategy])) {
                $runtime_strategy = 'other';
            }
            $state['runtimeStrategies'][$runtime_strategy]++;
        }

        self::set_varnish_metrics_state($state);
    }





    /**
     * Record a sampled ESI fragment render. The default 1:32 sample keeps the
     * diagnostics useful without adding an option write to every fragment.
     *
     * @param string $fragment_id       Fragment identifier.
     * @param string $context_hash      Context hash. Intentionally unused.
     * @param int    $output_bytes      Output bytes.
     * @param int    $render_duration_ms Render duration.
     * @param int    $ttl               Fragment TTL. Intentionally unused.
     * @param string $scope             public or private.
     * @return void
     */

    /**
     * Record contained ESI errors without sampling because correctness failures
     * should not be hidden by the request-rate sampler.
     *
     * @param string $fragment_id Fragment identifier.
     * @param array  $context     Fragment context. Intentionally unused.
     * @param array  $definition  Fragment definition. Intentionally unused.
     * @param string $error_code  Renderer failure code.
     * @return void
     */
    public static function record_varnish_esi_fragment_contained_error($fragment_id, $context, $definition, $error_code = '')
    {
        unset($context, $definition);
        if (method_exists(static::class, 'is_varnish_test_run_active') && self::is_varnish_test_run_active()) {
            return;
        }

        $fragment_id = sanitize_key((string) $fragment_id);
        // Error retention is independent of the optional request counters.
        Ultra_Cache_Error_History::record('varnish_esi', 'fragment_render_failed',
            sprintf(__('ESI fragment %s failed to render; the fallback path was used.', 'ultracache'), $fragment_id),
            array('action' => 'render-fragment', 'stage' => 'fallback', 'source_identity' => $fragment_id, 'detail' => 'error_code=' . sanitize_key((string) $error_code)));

    }

    /**
     * Record one public ESI exact-context invalidation outcome without
     * duplicating the generic Varnish invalidation operation counters.
     *
     * @param bool $success Whether exact invalidation completed.
     * @return void
     */
    private static function record_varnish_esi_fragment_invalidation_result($success)
    {
        if (!ultracache_debug_enabled()) { return; }
        if (method_exists(static::class, 'is_varnish_test_run_active') && self::is_varnish_test_run_active()) {
            return;
        }

        $state = self::get_varnish_metrics_state();
        $state['operations']['esiFragmentInvalidations']++;
        if (!$success) {
            $state['operations']['esiFragmentInvalidationFailures']++;
        }
        self::set_varnish_metrics_state($state);
    }


    private static function get_varnish_metrics_status()
    {
        $state = self::get_varnish_metrics_state();
        return array(
            'version' => 5,
            'updatedAt' => max(0, (int) $state['updatedAt']),
            'windowStartedAt' => max(0, (int) $state['windowStartedAt']),
            'operations' => $state['operations'],
            'runtimeOutcomes' => $state['runtimeOutcomes'],
            'runtimeStrategies' => $state['runtimeStrategies'],
        );
    }
}
