<?php
/**
 * Minimal Varnish test action for UltraCache.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Test_Action_Trait
{
    /**
     * Return the non-autoload option used by the latest basic Varnish test.
     *
     * @return string
     */
    private static function get_varnish_basic_test_option_name()
    {
        return 'ultracache_varnish_diagnostic_basic_v1';
    }



    /**
     * Return the UltraCache-owned state record used by the latest basic test.
     *
     * @return string
     */
    private static function get_varnish_basic_test_state_name()
    {
        return 'ultracache_state:varnish.basic_test';
    }



    /**
     * Read one Varnish diagnostic state and migrate a legacy option once.
     *
     * @param string $state_name  State record name.
     * @param string $option_name Legacy option name.
     * @param string $payload_key Payload key.
     * @return array<string,mixed>
     */
    private static function read_varnish_diagnostic_state($state_name, $option_name, $payload_key)
    {
        if (function_exists('ultracache_get_state_record_read_only')) {
            $record = ultracache_get_state_record_read_only($state_name);
            $payload = is_array($record['payload'] ?? null) ? $record['payload'] : array();
            $value = is_array($payload[$payload_key] ?? null) ? $payload[$payload_key] : array();
            if (!empty($value)) {
                return self::sanitize_varnish_result($value);
            }
        }

        $legacy = get_option($option_name, array());
        if (!is_array($legacy) || empty($legacy)) {
            return array();
        }
        $legacy = self::sanitize_varnish_result($legacy);
        if (self::persist_varnish_diagnostic_state($state_name, $payload_key, $legacy)) {
            delete_option($option_name);
        }

        return $legacy;
    }

    /**
     * Persist one Varnish diagnostic in the existing UltraCache state table.
     *
     * @param string $state_name  State record name.
     * @param string $payload_key Payload key.
     * @param array  $value       Sanitized value.
     * @return bool
     */
    private static function persist_varnish_diagnostic_state($state_name, $payload_key, array $value)
    {
        if (!function_exists('ultracache_mutate_state_record')) {
            return false;
        }
        $payload = array(
            'schemaVersion' => 1,
            'updatedAt' => time(),
            $payload_key => $value,
        );
        $mutation = ultracache_mutate_state_record(
            $state_name,
            static function () use ($payload) {
                return $payload;
            },
            5,
            array()
        );

        return !empty($mutation['success']);
    }





    /**
     * Refresh generated delivery artifacts after a Varnish capability changes.
     *
     * @return array
     */
    private static function sync_shared_cache_runtime_after_varnish_capability_change()
    {
        if (method_exists(static::class, 'is_varnish_test_run_active') && self::is_varnish_test_run_active()) {
            return array(
                'pageCacheRuntimeSynced' => false,
                'apacheStaticRulesSynced' => false,
                'deferredUntilTestCompletes' => true,
            );
        }

        self::reset_settings_cache();
        $settings = self::get_dashboard_settings();
        $page_cache_sync = self::sync_page_cache_bootstrap(!empty($settings['pageCacheEnabled']), false);
        $apache_static_sync = self::sync_apache_static_html_delivery_rules();

        return array(
            'pageCacheRuntimeSynced' => true === $page_cache_sync,
            'apacheStaticRulesSynced' => true === $apache_static_sync,
        );
    }


    /**
     * Persist the complete latest basic Varnish test result.
     *
     * @param array $result          Basic test result.
     * @param array $tested_settings Exact normalized settings used by the test.
     * @return array
     */
    private static function store_varnish_basic_test_result(array $result, array $tested_settings)
    {
        $result['time'] = absint($result['time'] ?? time());
        $registry = array();
        if (empty($result['probeException']) && method_exists(static::class, 'sync_varnish_basic_test_result_to_endpoint_registry')) {
            // Synchronize from the complete result before it is persisted.
            $registry = self::sync_varnish_basic_test_result_to_endpoint_registry($result, $tested_settings);
        }
        $registry_write_failed = !empty($registry['persistenceFailed']);
        if (!empty($result['batchBanCapability'])
            && empty($result['batchBanCapability']['probeException'])
            && is_array($result['batchBanCapability'])
            && method_exists(static::class, 'set_varnish_batch_ban_capability')) {
            self::set_varnish_batch_ban_capability($result['batchBanCapability']);
        }
        if (!empty($result['flushTopologyCapability'])
            && empty($result['flushTopologyCapability']['probeException'])
            && is_array($result['flushTopologyCapability'])
            && method_exists(static::class, 'set_varnish_html_flush_capability')) {
            self::set_varnish_html_flush_capability($result['flushTopologyCapability']);
        }
        if (!empty($result['softPurgeCapability'])
            && empty($result['softPurgeCapability']['probeException'])
            && is_array($result['softPurgeCapability'])
            && method_exists(static::class, 'set_varnish_soft_purge_capability')) {
            self::set_varnish_soft_purge_capability($result['softPurgeCapability']);
        }
        if (method_exists(static::class, 'get_varnish_endpoint_capability_registry_status')) {
            $registry = self::get_varnish_endpoint_capability_registry_status($tested_settings, $result);
        }

        if ($registry_write_failed || !empty($registry['persistenceFailed'])) {
            $result['registryPersistenceFailed'] = true;
            $result['registryPersistenceMessage'] = __('The Varnish capability registry could not be updated. The observed test result is unchanged.', 'ultracache');
            $result['message'] = trim((string) ($result['message'] ?? '') . ' ' . $result['registryPersistenceMessage']);
        }

        $stored_result = self::sanitize_varnish_result($result);
        if (!is_array($stored_result)) {
            $stored_result = array();
        }
        if (method_exists(static::class, 'bind_varnish_capability_contracts')) {
            $stored_result = self::bind_varnish_capability_contracts(
                $stored_result,
                array('transport')
            );
        }

        if (!empty($registry)) {
            $stored_result['endpointCapabilityRegistry'] = $registry;
        }
        $persisted = $stored_result;
        unset($persisted['endpointCapabilityRegistry']);
        $diagnostic_saved = self::persist_varnish_diagnostic_state(
            self::get_varnish_basic_test_state_name(),
            'result',
            $persisted
        );
        if ($diagnostic_saved) {
            delete_option(self::get_varnish_basic_test_option_name());
        } else {
            $stored_result['diagnosticPersistenceFailed'] = true;
            $warning = __('The Varnish diagnostic report could not be stored. Committed capability proof is unchanged.', 'ultracache');
            $stored_result['diagnosticPersistenceMessage'] = $warning;
            $stored_result['message'] = trim((string) ($stored_result['message'] ?? '') . ' ' . $warning);
            Ultra_Cache_Error_History::record('varnish', 'basic_diagnostic_write_failed', $warning,
                array('stage' => 'basic_test_history'), array(), 'varnish-basic-diagnostic-history');
        }
        $stored_result['sharedCacheRuntimeSync'] = self::sync_shared_cache_runtime_after_varnish_capability_change();
        return $stored_result;
    }

    /**
     * Read the latest basic Varnish test result.
     *
     * @return array
     */
    public static function get_varnish_basic_test_result()
    {
        $value = self::read_varnish_diagnostic_state(
            self::get_varnish_basic_test_state_name(),
            self::get_varnish_basic_test_option_name(),
            'result'
        );
        if (!is_array($value)) {
            return array();
        }

        if (!empty($value)
            && method_exists(static::class, 'varnish_capability_contracts_match')
            && !self::varnish_capability_contracts_match(
                $value,
                array('transport')
            )) {
            $value['success'] = false;
            $value['verified'] = false;
            $value['exactInvalidationVerified'] = false;
            $value['configurationChanged'] = true;
            $value['status'] = 'configuration-changed';
            $value['message'] = __('The Varnish configuration changed. Run Redetect Varnish Capabilities again.', 'ultracache');
        } elseif (!empty($value['exactInvalidationVerified'])) {
            // A successful behavior proof remains valid until its bound
            // Varnish configuration/capability contract changes.
            $value['proofExpiresAt'] = 0;
            unset($value['proofExpired']);
        }

        if (!empty($value) && method_exists(static::class, 'get_varnish_endpoint_capability_registry_status')) {
            $registry = self::get_varnish_endpoint_capability_registry_status();
            $value['endpointCapabilityRegistry'] = $registry;
            if (absint($registry['configuredEndpointCount'] ?? 0) > 0
                && empty($registry['exactInvalidationVerified'])) {
                $value['success'] = false;
                $value['verified'] = false;
                $value['exactInvalidationVerified'] = false;
                if (absint($registry['verifiedExactEndpointCount'] ?? 0) > 0) {
                    $value['status'] = 'partial-topology';
                    $value['message'] = __('The canary proved exact invalidation for only part of the configured endpoint topology. Runtime invalidation remains disabled until every endpoint is verified.', 'ultracache');
                }
            }
        }

        return $value;
    }

    /**
     * Return whether exact URL invalidation is trusted for runtime use.
     *
     * Every transport, including authenticated admin BAN, requires a current
     * isolated canary proof. Accepting a control command does not prove that the
     * active VCL matched and invalidated the cached WordPress object.
     *
     * @param array $settings Normalized Varnish settings.
     * @return array
     */
    protected static function get_varnish_exact_invalidation_capability(array $settings = array(), array $registry = array(), array $strategy_status = array())
    {
        if (empty($settings)) {
            $settings = self::get_varnish_cli_settings();
        }

        $mode = self::sanitize_varnish_mode($settings['mode'] ?? 'http');
        $support = is_array($settings['support'] ?? null) ? $settings['support'] : array();
        $transport_available = !empty($support['available'])
            && !empty($settings['enabled'])
            && !empty($settings['servers'])
            && ('admin' !== $mode || !empty($settings['secretConfigured']));

        $registry = $registry ?: (method_exists(static::class, 'get_varnish_endpoint_capability_registry_status')
            ? self::get_varnish_endpoint_capability_registry_status($settings)
            : array());
        $strategy_status = $strategy_status ?: (method_exists(static::class, 'get_varnish_invalidation_strategy_status')
            ? self::get_varnish_invalidation_strategy_status($settings, '', $registry)
            : array());
        $effective_strategy = sanitize_key((string) ($strategy_status['effective'] ?? ''));
        if ('admin' === $mode) {
            $required_capability = 'exactBan';
        } elseif ('ban' === $effective_strategy) {
            $required_capability = 'exactBan';
        } elseif ('purge' === $effective_strategy) {
            $required_capability = 'exactPurge';
        } else {
            $required_capability = 'PURGE' === strtoupper((string) ($settings['method'] ?? 'PURGE'))
                ? 'exactPurge'
                : 'exactBan';
        }

        $capability_state = is_array($registry['capabilityStates'][$required_capability] ?? null)
            ? $registry['capabilityStates'][$required_capability]
            : array();
        $verified = $transport_available && !empty($capability_state['behaviorVerifiedAllEndpoints']);
        $verified_endpoint_count = absint($capability_state['behaviorVerifiedEndpointCount'] ?? 0);
        $endpoint_count = absint($registry['configuredEndpointCount'] ?? count((array) ($settings['servers'] ?? array())));
        $proof_expires_at = 0;
        $tested_at = absint($capability_state['testedAt'] ?? 0);
        $status = 'verified';
        if (!$transport_available) {
            $status = 'configuration-incomplete';
        } elseif ($verified) {
            $status = 'verified';
        } elseif ($verified_endpoint_count > 0) {
            $status = 'partial-topology';
        } else {
            $status = sanitize_key((string) ($capability_state['state'] ?? 'not-tested'));
        }

        $method_label = 'exactBan' === $required_capability ? 'BAN' : 'PURGE';
        $message = self::sanitize_varnish_string((string) ($capability_state['message'] ?? ''));
        if (!$transport_available) {
            if (empty($support['available'])) {
                $message = self::sanitize_varnish_string((string) ($support['message'] ?? __('Varnish integration is unavailable.', 'ultracache')));
            } elseif (empty($settings['enabled'])) {
                $message = __('Varnish integration is disabled.', 'ultracache');
            } elseif (empty($settings['servers'])) {
                $message = __('No Varnish endpoints are configured.', 'ultracache');
            } else {
                $message = __('Varnish Admin mode requires the server admin secret. Save it in the Varnish connection settings, then run Redetect Varnish Capabilities. No invalidation request was sent.', 'ultracache');
            }
        } elseif ($verified) {
            $message = self::maybe_translate_sprintf(
                'Every configured Varnish endpoint has current isolated-canary proof for exact %s behavior.',
                $method_label
            );
        } elseif ('partial-topology' === $status) {
            $message = self::maybe_translate_sprintf(
                'Exact %1$s is verified on %2$d of %3$d configured Varnish endpoints. Configured runtime requests remain available; the remaining behavior is unverified.',
                $method_label,
                $verified_endpoint_count,
                $endpoint_count
            );
        } elseif ('' === $message) {
            $message = self::maybe_translate_sprintf(
                'Exact %s behavior has not been verified. Redetect can measure it; configured runtime requests do not require a saved test result.',
                $method_label
            );
        }

        return array(
            'supported' => $verified,
            'verified' => $verified,
            'testBypass' => false,
            'status' => $status,
            'message' => $message,
            'requiredCapability' => $required_capability,
            'requiredMethod' => $method_label,
            'testedAt' => $tested_at,
            'proofExpiresAt' => $proof_expires_at,
            'configuredEndpointCount' => $endpoint_count,
            'verifiedEndpointCount' => $verified_endpoint_count,
            'mixedTopology' => !empty($registry['mixedTopology']),
            'endpointRegistry' => $registry,
        );
    }

    /**
     * Run the isolated exact URL invalidation, public refill, and ESI test.
     *
     * @param bool $diagnostic_enable Allow the isolated test to exercise a configured-but-disabled connection without persisting an enable-state change.
     * @return array
     */
    public static function run_varnish_basic_test($diagnostic_enable = false)
    {
        if (!is_callable(array(static::class, 'varnish_test_behavior'))) {
            return array(
                'success' => false,
                'status' => 'runner-unavailable',
                'message' => __('Varnish test behavior is unavailable.', 'ultracache'),
                'time' => time(),
            );
        }

        self::reset_settings_cache();
        $tested_settings = self::get_varnish_cli_settings();
        $diagnostic_override_active = false;
        if ($diagnostic_enable
            && !empty($tested_settings['connectionConfigured'])
            && !empty($tested_settings['servers'])
        ) {
            $tested_settings['enabled'] = true;
            self::set_varnish_cli_settings_diagnostic_override($tested_settings);
            $diagnostic_override_active = true;
        }

        try {
            $result = self::varnish_test_behavior($tested_settings);
        } finally {
            if ($diagnostic_override_active) {
                self::clear_varnish_cli_settings_diagnostic_override();
            }
        }
        if (!is_array($result)) {
            $result = array(
                'success' => false,
                'status' => 'invalid-result',
                'message' => __('Varnish test returned an invalid result.', 'ultracache'),
                'time' => time(),
            );
        }

        return self::store_varnish_basic_test_result($result, $tested_settings);
    }

}
