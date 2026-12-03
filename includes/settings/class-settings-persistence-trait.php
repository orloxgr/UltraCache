<?php
/**
 * Dashboard settings persistence and transaction methods.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Settings_Persistence_Trait
{
    private static $settings_transaction_committed_value = null;
    private static $settings_write_error = '';

    /** Image output choices participate in the existing fragment dependency. */
    public static function get_fragment_media_policy_identity(array $settings)
    {
        $defaults = self::get_dashboard_defaults();
        if (empty($settings['mediaOptimizationEnabled'] ?? $defaults['mediaOptimizationEnabled'])) { return 'off'; }
        $main = self::sanitize_media_output_mode($settings['mediaOutputMode'] ?? $defaults['mediaOutputMode']);
        return hash('sha256', serialize(array('fragment-media-v2', $main, !empty($settings['mediaResponsiveImagesEnabled']),
            self::sanitize_media_fallback_format($settings['mediaFallbackFormat'] ?? $defaults['mediaFallbackFormat'], $main),
            self::sanitize_media_quality($settings['mediaQuality'] ?? $defaults['mediaQuality']),
            !empty($settings['mediaIgnoreColorProfilePreservation'] ?? $defaults['mediaIgnoreColorProfilePreservation']))));
    }

    private static function read_stored_settings_value()
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, ULTRACACHE_SETTINGS_KEY));
    }

    /** Committed operator policy, re-read by the existing native dependency publication owner. */
    public static function read_fragment_policy_evidence(array $ids, $committed = true)
    {
        $raw = $committed ? self::read_stored_settings_value() : null;
        if ($committed && !is_string($raw)) { return array('known' => false); }
        $settings = $committed ? maybe_unserialize($raw) : self::get_dashboard_settings();
        if (!is_array($settings)) { return array('known' => false); }
        $settings['fragmentScopes'] = self::sanitize_fragment_policy_map($settings['fragmentScopes'] ?? array(), 'scope');
        $settings['fragmentLifetimes'] = self::sanitize_fragment_policy_map($settings['fragmentLifetimes'] ?? array(), 'lifetime');
        $settings['fragmentLifetime'] = self::sanitize_fragment_lifetime($settings['fragmentLifetime'] ?? 'html');
        $dependencies = array(); $reference = array();
        foreach (array_unique($ids) as $id) {
            if (!is_string($id) || '' === $id || sanitize_key($id) !== $id) { return array('known' => false); }
            $tag = substr(Ultra_Cache_Fragment_Cache::component_tag($id), strlen('uc-owner-'));
            $generation = hash('sha256', serialize(array($settings['fragmentScopes'][$id] ?? null,
                $settings['fragmentLifetimes'][$id] ?? null, $settings['fragmentLifetime'],
                'html' === $settings['fragmentLifetime'] && !array_key_exists($id, $settings['fragmentLifetimes'])
                    ? self::get_fragment_default_lifetime($settings) : null,
                self::get_fragment_media_policy_identity($settings))));
            $reference[$id] = $generation; $dependencies[$tag] = $generation;
        }
        return array('known' => true, 'reference' => $reference, 'dependencies' => $dependencies);
    }

    /** Retire component dependencies touched by explicit output policy mutations. */
    private static function retire_changed_fragment_policies(array $previous, array $current)
    {
        $media_changed = self::get_fragment_media_policy_identity($previous) !== self::get_fragment_media_policy_identity($current);
        $lifetime_changed = $previous['fragmentLifetime'] !== $current['fragmentLifetime']
            || self::get_fragment_default_lifetime($previous) !== self::get_fragment_default_lifetime($current);
        if (!$media_changed && $previous['fragmentScopes'] === $current['fragmentScopes'] && $previous['fragmentLifetimes'] === $current['fragmentLifetimes']
            && !$lifetime_changed) { return; }
        $parts = array_column(Ultra_Cache_Varnish_ESI_Registry::instance()->get_component_summaries(), null, 'id');
        $ids = array_unique(array_merge(array_keys($previous['fragmentScopes']), array_keys($current['fragmentScopes']),
            array_keys($previous['fragmentLifetimes']), array_keys($current['fragmentLifetimes'])));
        if ($media_changed || $lifetime_changed) { $ids = array_unique(array_merge($ids, array_keys($parts))); }
        $changed = array();
        foreach ($ids as $id) {
            $part = $parts[$id] ?? null;
            $before = array($previous['fragmentScopes'][$id] ?? ($part['declaredScope'] ?? null),
                $previous['fragmentLifetimes'][$id] ?? self::get_fragment_default_lifetime($previous));
            $after = array($current['fragmentScopes'][$id] ?? ($part['declaredScope'] ?? null),
                $current['fragmentLifetimes'][$id] ?? self::get_fragment_default_lifetime($current));
            // Raw migration provenance also participates in the committed
            // generation. Retire it once, even when effective output is equal.
            $entry_changed = ($previous['fragmentScopes'][$id] ?? null) !== ($current['fragmentScopes'][$id] ?? null)
                || ($previous['fragmentLifetimes'][$id] ?? null) !== ($current['fragmentLifetimes'][$id] ?? null);
            $raw_changed = $entry_changed || $media_changed || $previous['fragmentLifetime'] !== $current['fragmentLifetime']
                || ($lifetime_changed && !array_key_exists($id, $previous['fragmentLifetimes']) && !array_key_exists($id, $current['fragmentLifetimes']));
            if (!$raw_changed) { continue; }
            $native = in_array('private', array($before[0], $after[0]), true)
                && ($part['declaredScope'] ?? '') === 'private' && !empty($part['providerCacheClaim']);
            // A global lifetime change already retires public URLs/HTML through
            // the existing owner. Avoid making a journal row for every unused
            // public registration; only native private dependencies need events.
            if (!$entry_changed && !$native) { continue; }
            $changed[$id] = array('native' => $native);
        }
        if (!$changed) { return; }
        $connection = self::get_varnish_cli_settings(); $owner = null;
        if (!empty($connection['enabled'])) {
            Ultra_Cache_Public_Selection_Registration::schedule(); Ultra_Cache_Public_Selection_Registration::synchronize();
            if (Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection)) {
                $owner = Ultra_Cache_Varnish_Private_Mutations::for_native_write($connection,
                    Ultra_Cache_Public_Selection_Registration::scope(), ultracache_varnish_private_reuse_policy());
            }
        }
        foreach ($changed as $id => $policy) {
            $sql = Ultra_Cache_Fragment_Cache::invalidate_tag(Ultra_Cache_Fragment_Cache::component_tag($id));
            $native = !$policy['native'] || !$owner ? true : (is_wp_error($owner) ? $owner : $owner->invalidate_event('fragment-policy|' . $id, PHP_INT_MAX));
            if (!$sql || is_wp_error($native) || (is_array($native) && ($native['state'] ?? '') !== 'acknowledged')) {
                self::record_cache_purge_error('settings_save', 'fragment_policy_invalidation_failed',
                    'The changed fragment policy could not retire all previous cached output.', array('fragment' => $id));
            }
        }
    }

    private static function clear_stored_settings_cache()
    {
        wp_cache_delete(ULTRACACHE_SETTINGS_KEY, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        self::reset_settings_cache();
    }

    /** Native option hooks with a conditional mutation of this exact option value. */
    private static function write_settings_if_unchanged(array $settings, $expected)
    {
        global $wpdb;
        self::$settings_write_error = '';
        if (self::read_stored_settings_value() !== $expected) {
            return false;
        }
        self::clear_stored_settings_cache();
        $value = maybe_serialize($settings);
        $update_pattern = '/^UPDATE\\s+`?' . preg_quote($wpdb->options, '/') . '`?\\s+SET\\b/i';
        // WordPress removes prepare() placeholder escapes at query priority0.
        // This late callback must compare and append final SQL bytes too.
        $option_clause = $wpdb->remove_placeholder_escape($wpdb->prepare('`option_name` = %s', ULTRACACHE_SETTINGS_KEY));
        $value_clause = $wpdb->remove_placeholder_escape($wpdb->prepare('`option_value` = %s', $value));
        $condition = $wpdb->remove_placeholder_escape($wpdb->prepare(' AND BINARY option_value = BINARY %s', (string) $expected));
        $fence = static function ($sql) use ($update_pattern, $option_clause, $value_clause, $condition) {
            if (preg_match($update_pattern, $sql)
                && false !== strpos($sql, $option_clause)
                && false !== strpos($sql, $value_clause)) {
                // A nested option callback may save another patch. Do not add
                // this operation's condition to that different UPDATE.
                $sql .= $condition;
            }
            return $sql;
        };
        add_filter('query', $fence, PHP_INT_MAX);
        if (class_exists('Ultra_Cache_WordPress_Comment_Mutations', false)) { Ultra_Cache_WordPress_Comment_Mutations::register(); }
        try {
            $updated = update_option(ULTRACACHE_SETTINGS_KEY, $settings, false);
            $write_error = $updated ? '' : (string) $wpdb->last_error;
        } finally {
            remove_filter('query', $fence, PHP_INT_MAX);
            self::clear_stored_settings_cache();
        }
        if (!$updated && '' === $write_error && $value === $expected) {
            // WordPress can skip an unchanged update before touching SQL. An
            // earlier UPDATE may still hold this actual option row, so a plain
            // snapshot read cannot establish the newer patch's final value.
            // Coordinate at that same row; a changed value then takes the
            // existing conflict/rebase path rather than losing this patch.
            $coordinated = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
                $wpdb->options, $value, ULTRACACHE_SETTINGS_KEY, (string) $expected
            ));
            if (false === $coordinated) {
                self::$settings_write_error = (string) $wpdb->last_error ?: 'The settings option row could not be updated.';
                return false;
            }
            self::clear_stored_settings_cache();
        }
        self::$settings_write_error = $write_error;
        return self::read_stored_settings_value() === $value;
    }

    private static function apply_lcp_frontend_discovery_timer_state(array $current_settings, array $previous_settings)
    {
        $discovery_enabled_now = !empty($current_settings['lcpFrontendDiscoveryEnabled']);
        $discovery_was_enabled = !empty($previous_settings['lcpFrontendDiscoveryEnabled']);
        $discovery_duration = self::sanitize_lcp_frontend_discovery_duration($current_settings['lcpFrontendDiscoveryDuration'] ?? 'indefinitely');
        $previous_discovery_duration = self::sanitize_lcp_frontend_discovery_duration($previous_settings['lcpFrontendDiscoveryDuration'] ?? 'indefinitely');

        if (!$discovery_enabled_now) {
            $current_settings['lcpFrontendDiscoveryStartedAt'] = 0;
            $current_settings['lcpFrontendDiscoveryExpiresAt'] = 0;
            return $current_settings;
        }

        if (!$discovery_was_enabled || $discovery_duration !== $previous_discovery_duration) {
            $started_at = time();
            $duration_seconds = array(
                '1_hour' => HOUR_IN_SECONDS,
                '4_hours' => 4 * HOUR_IN_SECONDS,
                '8_hours' => 8 * HOUR_IN_SECONDS,
                '1_day' => DAY_IN_SECONDS,
                '3_days' => 3 * DAY_IN_SECONDS,
                '1_week' => WEEK_IN_SECONDS,
            );
            $current_settings['lcpFrontendDiscoveryStartedAt'] = $started_at;
            $current_settings['lcpFrontendDiscoveryExpiresAt'] = isset($duration_seconds[$discovery_duration])
                ? $started_at + $duration_seconds[$discovery_duration]
                : 0;
            return $current_settings;
        }

        $current_settings['lcpFrontendDiscoveryStartedAt'] = absint($previous_settings['lcpFrontendDiscoveryStartedAt'] ?? 0);
        $current_settings['lcpFrontendDiscoveryExpiresAt'] = absint($previous_settings['lcpFrontendDiscoveryExpiresAt'] ?? 0);
        return $current_settings;
    }

    private static function rollback_dashboard_settings_after_failed_critical_save(array $previous_settings, $sync_wp_config = true, $preserve_configured_infrastructure = false)
    {
        $changed_settings = self::get_dashboard_settings();
        $changed_server_rules = self::get_selected_server_rule_blocks();
        $changed_page_cache_runtime = !empty($changed_settings['pageCacheEnabled']) ? self::get_embedded_runtime_config() : null;
        $restore = self::sanitize_dashboard_settings($previous_settings, false);
        $restore['redisPassword'] = '';
        $restore['varnishCliKey'] = '';
        if (!self::write_settings_if_unchanged($restore, self::$settings_transaction_committed_value)) {
            return array('settings' => false, 'files' => false);
        }
        // Restore only policies this save changed; independent file repair is
        // not part of rolling back the failed mutation.
        $page_cache_policy_changed = !empty($changed_settings['pageCacheEnabled']) !== !empty($restore['pageCacheEnabled'])
            || (!empty($restore['pageCacheEnabled']) && $changed_page_cache_runtime !== self::get_embedded_runtime_config());
        $bootstrap = $sync_wp_config || $page_cache_policy_changed
            ? self::sync_page_cache_bootstrap(!empty($restore['pageCacheEnabled']), (bool) $sync_wp_config) : true;
        $restored = !is_wp_error($bootstrap);
        $restored_server_rules = self::get_selected_server_rule_blocks();
        if ($changed_server_rules['browser'] !== $restored_server_rules['browser']) { $restored = false !== self::sync_browser_cache_rules() && $restored; }
        if ($changed_server_rules['apache'] !== $restored_server_rules['apache']) { $restored = false !== self::sync_apache_static_html_delivery_rules() && $restored; }
        if ($changed_server_rules['litespeed'] !== $restored_server_rules['litespeed']) { $restored = false !== self::sync_litespeed_cache_rules() && $restored; }

        if (!$preserve_configured_infrastructure && class_exists('Ultra_Cache_Object_Cache_Manager')
            && Ultra_Cache_Object_Cache_Manager::dropin_configuration_changed($changed_settings, $restore)) {
            if (class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'reset_plugin_settings_cache')) {
                Ultra_Cache_Object_Cache_Manager::reset_plugin_settings_cache();
            }
            if (class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'sync_dropin')) {
                $dropin = Ultra_Cache_Object_Cache_Manager::sync_dropin();
                if (!empty($restore['objectCacheEnabled'])) {
                    $restored = true === $dropin && $restored;
                } else {
                    $restored = true === Ultra_Cache_Object_Cache_Manager::maybe_remove_dropin() && $restored;
                }
            }
            if (class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'reset_plugin_settings_cache')) {
                Ultra_Cache_Object_Cache_Manager::reset_plugin_settings_cache();
            }
        }
        return array('settings' => true, 'files' => $restored);
    }

    private static function rollback_failed_settings_transaction(array $previous_settings, array $wp_config_transaction, $preserve_configured_infrastructure = false)
    {
        $settings_restored = self::rollback_dashboard_settings_after_failed_critical_save($previous_settings, false, $preserve_configured_infrastructure);
        // A failed/conflicting option rollback must not install old config against newer settings.
        $wp_config_restored = !empty($settings_restored['settings']) && self::rollback_wp_config_transaction($wp_config_transaction);

        if (empty($settings_restored['settings']) || empty($settings_restored['files']) || !$wp_config_restored) {
            return new WP_Error(
                'ultracache_settings_transaction_rollback_failed',
                self::maybe_translate('The settings save failed, and restoration of the previous settings, cache rules or wp-config.php could not be verified. Inspect the saved settings and managed files before retrying.')
            );
        }

        return true;
    }

    private static function current_user_can_manage_infrastructure()
    {
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }

        return current_user_can('manage_options')
            && (current_user_can('activate_plugins') || current_user_can('manage_network_plugins'));
    }

    private static function infrastructure_settings_change_requested(array $current_settings, array $previous_settings, $force_redis_validation, $secret_change_requested)
    {
        if ($force_redis_validation || $secret_change_requested) {
            return true;
        }

        $infrastructure_keys = array(
            'redisHost',
            'redisPort',
            'redisUsername',
            'redisDatabase',
            'redisPrefix',
            'redisUseTls',
            'redisPersistent',
            'redisConnectTimeoutMs',
            'liteSpeedCacheEnabled',
            'flushAllIncludeLiteSpeed',
            'varnishCliEnabled',
            'varnishConnectionConfigured',
            'varnishCliMode',
            'varnishCliServers',
            'varnishCliTimeoutSeconds',
            'varnishCliMethod',
            'varnishInvalidationStrategy',
            'varnishFlushScope',
            'flushAllIncludeVarnish',
        );
        foreach ($infrastructure_keys as $key) {
            if (($current_settings[$key] ?? null) !== ($previous_settings[$key] ?? null)) {
                return true;
            }
        }

        $current_backend = strtolower((string) ($current_settings['objectCacheBackend'] ?? 'redis'));
        $previous_backend = strtolower((string) ($previous_settings['objectCacheBackend'] ?? 'redis'));
        $object_cache_changed =
            !empty($current_settings['objectCacheEnabled']) !== !empty($previous_settings['objectCacheEnabled'])
            || $current_backend !== $previous_backend
            || (string) ($current_settings['objectCacheFallbackBackend'] ?? 'apcu') !== (string) ($previous_settings['objectCacheFallbackBackend'] ?? 'apcu');

        return $object_cache_changed && ('redis' === $current_backend || 'redis' === $previous_backend);
    }

    private static function get_media_replacement_format_save_lock()
    {
        return ultracache_media_replacement_format_lock_state(ultracache_get_media_replacement_workflow_state());
    }

    private static function frontend_settings_changed(array $current, array $previous)
    {
        return !hash_equals(self::get_frontend_settings_identity($current), self::get_frontend_settings_identity($previous));
    }

    /** One delivery policy for cache invalidation and queued page processing. */
    public static function get_frontend_settings_identity(array $settings)
    {
        // These affect HTML rendering, admission or delivery. Operator/rate/cleanup
        // settings deliberately do not invalidate a site's cached pages.
        $keys = array(
            'gzipEnabled', 'brotliEnabled', 'apacheStaticHtmlDeliveryEnabled', 'liteSpeedCacheEnabled',
            'debugHeadersEnabled',
            'independentCookieDeliveryEnabled',
            'fragmentCacheEnabled', 'fragmentDeliveryModes', 'fragmentAjaxTiming',
            'fragmentDeliveryDefault', 'fragmentLifetime', 'fragmentLifetimes', 'fragmentScopes',
            'javascriptStrategy', 'deferJsEnabled', 'delayAllJsEnabled', 'firstPartyJsParallelExecutionEnabled',
            'thirdPartyJsParallelExecutionEnabled', 'delayedLocalJsAutoStart', 'delayedLocalJsAutoStartSeconds',
            'delayedJsMinimumReleaseSeconds', 'delayedJsAutostartAfterLoadEnabled', 'delayedJsAutostartMousemoveEnabled',
            'delayedJsAutostartClickEnabled', 'delayedJsAutostartTouchPointerEnabled',
            'delayedJsAutostartKeyboardEnabled', 'delayAllThirdPartyJsEnabled', 'deferJsForceList', 'deferJsExcludeList',
            'delaySafeThirdPartyJsEnabled', 'lazyMailerliteNonceEnabled', 'delaySafeThirdPartyJsPatterns',
            'delayFunctionalThirdPartyJsEnabled', 'delayFunctionalThirdPartyJsPatterns', 'asyncExternalScriptsEnabled',
            'homepageCssBundleEnabled', 'homepageCssBundleInlineEnabled', 'leftoverCssBundleEnabled',
            'fontMixCssBundleEnabled', 'fontMixCssBundleAsyncEnabled', 'homepageCssBundleExcludeList', 'homepageCssBundleMode',
            'delayIconFontsEnabled', 'delayIconFontsList', 'delayIconFontsExcludeList', 'cssBundleScope',
            'pageCssBundleOnEntryEnabled', 'pageAsyncBundleOnEntryEnabled', 'sliderSafeModeEnabled', 'clsDimensionsEnabled',
            'asyncCssEnabled', 'asyncExternalCssEnabled', 'asyncConsentCssAutoEnabled',
            'cssMinificationEnabled', 'cssMinificationExcludeList',
            'removeUnusedStaticCssEnabled', 'removeUnusedStaticCssExcludeList',
            'criticalCssEnabled', 'criticalCssAsyncEnabled', 'criticalCssViewportWidth', 'criticalCssViewportHeight',
            'criticalCssIncludeSelectors', 'criticalCssKeepBlockingList', 'criticalCssExcludedUrls',
            'asyncCssExcludeList', 'asyncExternalCssExcludeList', 'aggressiveAsyncCssEnabled', 'delayNonCriticalJsEnabled',
            'protectWpBakeryAnimationsEnabled', 'protectElementorCompatibilityEnabled', 'realCookieBannerCompatibilityEnabled',
            'complianzCompatibilityEnabled', 'woocommerceVariableProductCompatibilityEnabled', 'delayNonCriticalJsExcludeList',
            'lcpImagePriorityEnabled', 'lcpFrontendDiscoveryEnabled', 'lcpFrontendDiscoveryAdminsOnly',
            'lcpFrontendDiscoveryDuration', 'lazyLoadImagesEnabled', 'lazyLoadThirdPartyIframesEnabled', 'lcpBoundaryDeferEnabled',
            'lazyLoadThirdPartyIframeExcludeList', 'lazyLoadThirdPartyIframePageExcludeList',
            'manualLcpHeroSelector', 'mainThreadReliefEnabled', 'criticalRequestChainReliefEnabled', 'criticalResourcePreloadList',
            'delayJsIncludeList', 'asyncCssIncludeList', 'assetCleanupWooProductAssetsEnabled',
            'assetCleanupProductFilterAssetsEnabled', 'assetCleanupWooBlocksCssEnabled', 'woocommerceCartFragmentsSuppressEmptyEnabled',
            'woocommerceCartFragmentsDelayEnabled', 'woocommerceCartFragmentsDelayTiming', 'assetCleanupExcludeList',
            'googleFontsSwapEnabled', 'googleFontsLocalOptimizationEnabled', 'googleFontsAdditionalScanUrls',
            'selfHostedFontCssOptimizationEnabled', 'selfHostedFontRuntimeRewriteEnabled', 'speculationRulesEnabled',
            'mediaOptimizationEnabled', 'mediaResponsiveImagesEnabled', 'mediaGenerateOnDemandEnabled', 'mediaOutputMode', 'mediaFallbackFormat', 'mediaQuality', 'mediaIgnoreColorProfilePreservation',
            'woocommerceSafeModeEnabled', 'staleWhileRevalidateEnabled', 'unusedPhpSessionCacheEnabled', 'unusedPhpSessionPolicyGeneration', 'cacheFreshTtlMinutes', 'cacheMaxStaleMinutes',
            'cacheExceptionPaths', 'cacheExceptionQueryArgs', 'cacheQueryStringsEnabled', 'cacheQueryStringAllowlist',
            'cacheQueryCombinationLevel',
        );
        $values = array();
        foreach ($keys as $key) { $values[$key] = $settings[$key] ?? null; }
        // Reviewing unchanged choices does not retire otherwise valid HTML.
        $values['cookieDeliveryDecisions'] = array_map(static fn($row) => $row['delivery'],
            self::sanitize_cookie_delivery_decisions($settings['cookieDeliveryDecisions'] ?? array()));
        // ESI publications require the selected proxy delivery. Retiring that
        // connection changes the HTML just as enabling native LiteSpeed does.
        $values['varnishRuntimeEnabled'] = self::is_varnish_runtime_enabled($settings);
        $values['cookiePolicyRules'] = ultracache_cookie_policy_runtime_rules(
            $settings['cookiePolicyPanelState'] ?? ultracache_cookie_policy_empty_panel_state(),
            !self::is_native_litespeed_html_cache_effective($settings));
        return hash('sha256', serialize($values));
    }

    public static function persist_dashboard_settings(array $settings, array $context = array())
    {
        return Ultra_Cache_Storage_Lifecycle::with_current_configuration(
            static fn()=>self::persist_dashboard_settings_owned($settings,$context));
    }

    private static function persist_dashboard_settings_owned(array $settings, array $context)
    {
        $previous_commit = self::$settings_transaction_committed_value;
        try {
            do {
                self::$settings_transaction_committed_value = null;
                self::clear_stored_settings_cache();
                $result = self::persist_dashboard_settings_attempt($settings, $context);
                // Only an actual competing option mutation needs a rebase. A
                // database/file failure is reported, never retried as success.
                $rebase = is_wp_error($result) && 'ultracache_settings_write_conflict' === $result->get_error_code()
                    && isset($context['patch']) && is_array($context['patch']);
            } while ($rebase);
            if (is_wp_error($result)) {
                try {
                    if (class_exists('Ultra_Cache_Error_History')) {
                        Ultra_Cache_Error_History::record('settings', $result->get_error_code(), $result->get_error_message(), array('stage' => 'save'));
                    }
                } catch (Throwable $error) { unset($error); }
            }
            return $result;
        } finally {
            self::$settings_transaction_committed_value = $previous_commit;
            self::clear_stored_settings_cache();
        }
    }

    private static function persist_dashboard_settings_attempt(array $settings, array $context)
    {
        $requested = isset($context['patch']) && is_array($context['patch']) ? $context['patch'] : $settings;
        // Generic dashboard/import saves do not own the panel's scoped snapshot.
        if (empty($context['cookiePolicyControl'])) {
            unset($requested['cookiePolicyPanelState'], $settings['cookiePolicyPanelState']);
            if (isset($context['patch'])) { unset($context['patch']['cookiePolicyPanelState']); }
        }
        $cleanup_policy_only = isset($context['patch']) && is_array($context['patch'])
            && count($requested) === 1 && array_key_exists('uninstallCleanupPolicy', $requested);
        if (array_key_exists('redisDatabase', $requested) && (int) $requested['redisDatabase'] < 0) {
            return new WP_Error('ultracache_invalid_redis_database', self::maybe_translate('Redis database must be a non-negative integer. The previous settings were preserved.'));
        }
        $previous_stored_value = self::read_stored_settings_value();
        $previous_value = is_string($previous_stored_value) ? maybe_unserialize($previous_stored_value) : array();
        $previous_settings = self::sanitize_dashboard_settings(is_array($previous_value) ? $previous_value : array());
        $normalized = self::normalize_css_bundle_cleanup_patch($requested, $previous_settings);
        if (is_wp_error($normalized)) {
            return $normalized;
        }
        $normalized = self::normalize_varnish_invalidation_rate_patch($normalized, $previous_settings);
        if (is_wp_error($normalized)) {
            return $normalized;
        }
        if (isset($context['patch']) && is_array($context['patch'])) {
            $context['patch'] = $normalized;
        } else {
            $settings = $normalized;
        }
        $previous_settings['redisPassword'] = '';
        $previous_settings['varnishCliKey'] = '';
        self::$dashboard_settings_cache = $previous_settings;
        if (isset($context['patch']) && is_array($context['patch'])) {
            $patch = self::normalize_javascript_strategy_patch($context['patch'], $previous_settings);
            $patch = self::normalize_page_delivery_mode_patch($patch);
            if (isset($context['authorizePatch']) && is_callable($context['authorizePatch'])) {
                $authorized = call_user_func($context['authorizePatch'], $previous_settings, $patch);
                if (is_wp_error($authorized)) {
                    return $authorized;
                }
            }
            $fragment_controls = array('fragmentCacheEnabled', 'fragmentDeliveryDefault', 'fragmentDeliveryModes', 'fragmentScopes', 'fragmentLifetime', 'fragmentLifetimes', 'fragmentAjaxTiming');
            $base_settings = array_intersect(array_keys($patch), $fragment_controls)
                ? self::materialize_fragment_controls($previous_settings) : $previous_settings;
            $settings = array_merge($base_settings, $patch);
        }
        if (empty($context['cookiePolicyControl'])) { $settings['cookiePolicyPanelState'] = $previous_settings['cookiePolicyPanelState']; }
        $preserve_configured_infrastructure = !empty($context['preserveConfiguredInfrastructure']);
        $settings = self::normalize_page_delivery_mode_patch($settings);
        $force_redis_validation = !empty($settings['validateRedisSettings']);
        $configure_varnish_connection = !empty($settings['configureVarnishConnection']);
        unset($settings['validateRedisSettings'], $settings['configureVarnishConnection']);

        if ($configure_varnish_connection) {
            $settings['varnishConnectionConfigured'] = true;
        }
        $secret_patch = self::normalize_secret_constant_patch($settings);
        // Preserve the existing secret-patch rejection before deciding whether
        // this save owns a wp-config.php mutation.
        foreach ($secret_patch as $secret_change) {
            if (isset($secret_change['error']) && is_wp_error($secret_change['error'])) { return $secret_change['error']; }
        }
        $secret_change_requested = self::secret_constant_patch_has_changes($secret_patch);

        $current_settings = self::sanitize_dashboard_settings(self::merge_protected_dashboard_settings($settings, $previous_settings));
        // A new explicit enable is a new policy generation. Restoring the same
        // visible values after OFF must not revive an old public approval, even
        // if a previous cache-file removal failed. This is transaction metadata,
        // never an imported/client-selected epoch or a dashboard backfill.
        $current_settings['unusedPhpSessionPolicyGeneration'] = '';
        if (!empty($current_settings['unusedPhpSessionCacheEnabled'])) {
            $current_settings['unusedPhpSessionPolicyGeneration'] = !empty($previous_settings['unusedPhpSessionCacheEnabled'])
                && $previous_settings['unusedPhpSessionPolicyGeneration'] !== ''
                ? $previous_settings['unusedPhpSessionPolicyGeneration'] : bin2hex(random_bytes(32));
        }
        if ($preserve_configured_infrastructure) {
            $infrastructure_keys = array(
                'objectCacheEnabled',
                'objectCacheBackend',
                'objectCacheFallbackBackend',
                'sqliteDatabaseSizeMb',
                'redisHost',
                'redisPort',
                'redisUsername',
                'redisDatabase',
                'redisPrefix',
                'redisUseTls',
                'redisPersistent',
                'redisConnectTimeoutMs',
                'varnishCliEnabled',
                'varnishConnectionConfigured',
                'varnishCliMode',
                'varnishCliServers',
                'varnishCliTimeoutSeconds',
                'varnishInvalidationsPerMinute',
                'varnishCliMethod',
                'varnishInvalidationStrategy',
                'varnishFlushScope',
                'flushAllIncludeVarnish',
            );
            foreach ($infrastructure_keys as $key) {
                if (($current_settings[$key] ?? null) !== ($previous_settings[$key] ?? null)) {
                    $preserve_configured_infrastructure = false;
                    break;
                }
            }
            if ($force_redis_validation || $secret_change_requested || $configure_varnish_connection) {
                $preserve_configured_infrastructure = false;
            }
        }
        if (($current_settings['mediaReplacementFormat'] ?? 'webp') !== ($previous_settings['mediaReplacementFormat'] ?? 'webp')) {
            try { $replacement_format_lock = self::get_media_replacement_format_save_lock(); }
            catch (Throwable $error) {
                return new WP_Error('ultracache_media_replacement_state_unavailable',
                    self::maybe_translate('Replacement progress could not be read. The replacement format was not changed; other settings can still be saved.'));
            }
            if (!empty($replacement_format_lock['locked'])
                && (string) ($current_settings['mediaReplacementFormat'] ?? 'webp') !== (string) ($replacement_format_lock['targetFormat'] ?? 'webp')) {
                return new WP_Error(
                    'ultracache_media_replacement_format_locked',
                    self::maybe_translate('Image replacement format cannot change after the destructive Do stage has started. Complete the current workflow or use the existing recovery path first.')
                );
            }
        }
        $current_settings = self::apply_lcp_frontend_discovery_timer_state($current_settings, $previous_settings);
        if (self::infrastructure_settings_change_requested($current_settings, $previous_settings, $force_redis_validation, $secret_change_requested)
            && !self::current_user_can_manage_infrastructure()) {
            return new WP_Error(
                'ultracache_infrastructure_permission_denied',
                self::maybe_translate('Configuring or validating Redis, LiteSpeed, or Varnish requires manage_options plus plugin activation or network plugin management permission.')
            );
        }
        $lcp_discovery_enabled_now = !empty($current_settings['lcpFrontendDiscoveryEnabled']);
        $lcp_discovery_was_enabled = !empty($previous_settings['lcpFrontendDiscoveryEnabled']);
        $lcp_discovery_enabled_changed = $lcp_discovery_enabled_now !== $lcp_discovery_was_enabled;
        $lcp_discovery_delivery_changed = $lcp_discovery_enabled_changed || (
            ($lcp_discovery_enabled_now || $lcp_discovery_was_enabled)
            && (
                !empty($current_settings['lcpFrontendDiscoveryAdminsOnly']) !== !empty($previous_settings['lcpFrontendDiscoveryAdminsOnly'])
                || (string) ($current_settings['lcpFrontendDiscoveryDuration'] ?? 'indefinitely') !== (string) ($previous_settings['lcpFrontendDiscoveryDuration'] ?? 'indefinitely')
            )
        );
        $critical_validation = self::validate_critical_settings_support_before_persist($current_settings, $previous_settings);
        if (is_wp_error($critical_validation)) {
            return $critical_validation;
        }
        if (!$cleanup_policy_only && !$preserve_configured_infrastructure) {
            $varnish_validation = self::validate_varnish_settings($current_settings);
            if (is_wp_error($varnish_validation)) {
                return $varnish_validation;
            }
        }

        $redis_validation = null;

        $html_delivery_changed = self::frontend_settings_changed($current_settings, $previous_settings);

        $page_cache_takeover_requested = !empty($current_settings['pageCacheEnabled'])
            && empty($previous_settings['pageCacheEnabled']);
        $object_cache_takeover_requested = !empty($current_settings['objectCacheEnabled'])
            && (
                empty($previous_settings['objectCacheEnabled'])
                || (string) ($current_settings['objectCacheBackend'] ?? '') !== (string) ($previous_settings['objectCacheBackend'] ?? '')
            );
        if ($page_cache_takeover_requested || $object_cache_takeover_requested) {
            $cache_takeover_preflight = self::preflight_cache_takeover($page_cache_takeover_requested, $object_cache_takeover_requested);
            if (is_wp_error($cache_takeover_preflight)) {
                return $cache_takeover_preflight;
            }
        }

        $current_settings['redisPassword'] = '';
        $current_settings['varnishCliKey'] = '';
        $previous_server_rules = $cleanup_policy_only ? array() : self::get_selected_server_rule_blocks();
        $previous_page_cache_runtime = !$cleanup_policy_only && !empty($previous_settings['pageCacheEnabled'])
            ? self::get_embedded_runtime_config() : null;
        $retiring_varnish = !$cleanup_policy_only
            && self::is_varnish_runtime_enabled($previous_settings)
            && !self::is_varnish_runtime_enabled($current_settings)
            ? self::get_varnish_cli_settings() : array();
        if (!self::write_settings_if_unchanged($current_settings, $previous_stored_value)) {
            $conflict = '' === self::$settings_write_error && self::read_stored_settings_value() !== $previous_stored_value;
            return new WP_Error(
                $conflict ? 'ultracache_settings_write_conflict' : 'ultracache_settings_write_failed',
                $conflict ? self::maybe_translate('Another writer changed these settings before the option update completed.')
                    : self::maybe_translate('WordPress could not write the requested settings.') . ('' !== self::$settings_write_error ? ' ' . self::$settings_write_error : '')
            );
        }
        self::$settings_transaction_committed_value = maybe_serialize($current_settings);

        // The uninstall choice changes only its option. It neither repairs nor
        // republishes wp-config, cache runtimes, server rules or background work.
        if ($cleanup_policy_only) {
            return array('success' => true, 'settingsSaved' => true,
                'settings' => self::get_dashboard_settings_for_client());
        }

        // Do not change shared files before the actual option commit. A patch
        // rebase therefore has no configuration-file transaction to undo.
        $wp_config_transaction = array('changed' => false);
        if (!empty($current_settings['pageCacheEnabled']) !== !empty($previous_settings['pageCacheEnabled']) || $secret_change_requested) {
            $wp_config_transaction = self::update_wp_config_managed_constants(!empty($current_settings['pageCacheEnabled']), $secret_patch);
        }
        if (is_wp_error($wp_config_transaction)) {
            if (!self::write_settings_if_unchanged($previous_settings, self::$settings_transaction_committed_value)) {
                return new WP_Error('ultracache_settings_transaction_rollback_failed', self::maybe_translate('The configuration update failed and the previous settings could not be restored.') . ' ' . $wp_config_transaction->get_error_message());
            }
            return $wp_config_transaction;
        }
        self::ensure_directories();
        if (class_exists('Ultra_Cache_Engine') && method_exists('Ultra_Cache_Engine', 'ensure_cache_directories')) {
            Ultra_Cache_Engine::ensure_cache_directories();
        }

        $page_cache_policy_changed = !empty($current_settings['pageCacheEnabled']) !== !empty($previous_settings['pageCacheEnabled'])
            || (!empty($current_settings['pageCacheEnabled']) && $previous_page_cache_runtime !== self::get_embedded_runtime_config());
        $page_cache_sync = $page_cache_policy_changed
            ? self::sync_page_cache_bootstrap(!empty($current_settings['pageCacheEnabled']), false) : true;
        if (is_wp_error($page_cache_sync)) {
            $rollback = self::rollback_failed_settings_transaction($previous_settings, $wp_config_transaction, $preserve_configured_infrastructure);
            return is_wp_error($rollback) ? $rollback : $page_cache_sync;
        }

        // A save owns only server policies it actually changes. Compare the
        // generators' real output so new policy inputs cannot escape this scope.
        $current_server_rules = self::get_selected_server_rule_blocks();
        $browser_cache_sync = $previous_server_rules['browser'] === $current_server_rules['browser']
            ? true : self::sync_browser_cache_rules();
        if (false === $browser_cache_sync) {
            $rollback = self::rollback_failed_settings_transaction($previous_settings, $wp_config_transaction, $preserve_configured_infrastructure);
            if (is_wp_error($rollback)) {
                return $rollback;
            }
            return new WP_Error('ultracache_browser_cache_rules_not_writable', self::maybe_translate('Browser Cache Headers could not be written to .htaccess. Check file permissions or disable Browser Cache Headers.'));
        }
        $apache_static_sync = $previous_server_rules['apache'] === $current_server_rules['apache']
            ? true : self::sync_apache_static_html_delivery_rules();
        if (false === $apache_static_sync) {
            $rollback = self::rollback_failed_settings_transaction($previous_settings, $wp_config_transaction, $preserve_configured_infrastructure);
            if (is_wp_error($rollback)) {
                return $rollback;
            }
            return new WP_Error('ultracache_apache_static_html_rules_not_writable', self::maybe_translate('Apache Static HTML Delivery rules could not be written to .htaccess. Check file permissions or disable Apache Static HTML Delivery.'));
        }
        $litespeed_sync = $previous_server_rules['litespeed'] === $current_server_rules['litespeed']
            ? true : self::sync_litespeed_cache_rules();
        if (false === $litespeed_sync) {
            $rollback = self::rollback_failed_settings_transaction($previous_settings, $wp_config_transaction, $preserve_configured_infrastructure);
            if (is_wp_error($rollback)) {
                return $rollback;
            }
            return new WP_Error('ultracache_litespeed_cache_rules_not_writable', self::maybe_translate('LiteSpeed HTML Cache rules could not be written to .htaccess. Check file permissions or disable LiteSpeed HTML Cache.'));
        }

        $object_cache_sync = null;
        if (!$preserve_configured_infrastructure && class_exists('Ultra_Cache_Object_Cache_Manager')) {
            if (method_exists('Ultra_Cache_Object_Cache_Manager', 'reset_plugin_settings_cache')) {
                Ultra_Cache_Object_Cache_Manager::reset_plugin_settings_cache();
            }
            Ultra_Cache_Object_Cache_Manager::invalidate_changed_backend_destination($previous_settings, $current_settings, $secret_patch);
            $object_cache_sync = true;
            if (Ultra_Cache_Object_Cache_Manager::dropin_configuration_changed($previous_settings, $current_settings)
                && method_exists('Ultra_Cache_Object_Cache_Manager', 'sync_dropin')) {
                $object_cache_sync = Ultra_Cache_Object_Cache_Manager::sync_dropin();
            }
            if (method_exists('Ultra_Cache_Object_Cache_Manager', 'reset_plugin_settings_cache')) {
                Ultra_Cache_Object_Cache_Manager::reset_plugin_settings_cache();
            }
        }

        if (!$preserve_configured_infrastructure && true !== $object_cache_sync) {
            $rollback = self::rollback_failed_settings_transaction($previous_settings, $wp_config_transaction, $preserve_configured_infrastructure);
            if (is_wp_error($rollback)) {
                return $rollback;
            }
            return new WP_Error('ultracache_object_cache_dropin_sync_failed', self::maybe_translate('The Object Cache change could not be completed because its drop-in could not be installed, removed or verified. Check the WordPress content-directory object-cache.php permissions and conflicting object-cache drop-ins.'));
        }

        // All configuration rollback points have passed. Subsequent work must
        // use the credential just committed, including an explicit removal.
        if (!empty($secret_patch['varnish']['clear'])) {
            $GLOBALS['ultracache_committed_varnish_password'] = '';
        } elseif (!empty($secret_patch['varnish']['provided'])) {
            $GLOBALS['ultracache_committed_varnish_password'] = (string) $secret_patch['varnish']['value'];
        }

        $html_cache_invalidation = null;
        self::retire_changed_fragment_policies($previous_settings, $current_settings);
        $invalidate_prepared_html = $html_delivery_changed || $lcp_discovery_delivery_changed || !empty($context['forceHtmlDeliveryInvalidation']);
        if ($invalidate_prepared_html) {
            $engine = self::get_engine_instance();
            try {
                $cleared = $engine && method_exists($engine, 'purge_html_cache_for_delivery_change')
                    && $engine->purge_html_cache_for_delivery_change();
                $html_cache_invalidation = array('success' => (bool) $cleared);
                if (!$engine || !method_exists($engine, 'purge_html_cache_for_delivery_change')) {
                    self::record_cache_purge_error('settings_save', 'html_cache_engine_unavailable', 'The HTML cache engine is unavailable.', array('action' => 'settings_save'));
                }
            } catch (Throwable $error) {
                $html_cache_invalidation = array('success' => false, 'detail' => $error->getMessage());
                self::record_cache_purge_error('settings_save', 'html_cache_invalidation_failed', $error->getMessage(), array('action' => 'settings_save'));
            }
        }
        if ($invalidate_prepared_html || !empty($current_settings['pageCacheEnabled']) !== !empty($previous_settings['pageCacheEnabled'])) {
            // A delivery switch retires proxy objects without discarding the
            // local prepared HTML that Build or manual Warm created.
            $html_cache_invalidation = $html_cache_invalidation ?? array('success' => true, 'preparedHtmlPreserved' => true);
            // Existing proxy HTML carries the previous delivery settings too.
            // This belongs to the settings mutation, independently of the
            // administrator's separate Flush All Include Varnish preference.
            // The signed panel transaction owns its final proxy invalidation
            // after activation. WordPress still retires its own HTML here.
            if (empty($context['panelOwnsVarnishInvalidation'])
                && (self::is_varnish_runtime_enabled($current_settings) || $retiring_varnish)) {
                $previous_override = self::$varnish_cli_settings_diagnostic_override;
                try {
                    // One final invalidation belongs to the connection being
                    // disabled. Reuse its captured transport, without turning
                    // the saved integration back on or starting a warm.
                    if ($retiring_varnish) { self::set_varnish_cli_settings_diagnostic_override($retiring_varnish); }
                    $parent_gate_only = !$invalidate_prepared_html && !$retiring_varnish
                        && class_exists('Ultra_Cache_Public_Selection_Registration');
                    if ($parent_gate_only) {
                        Ultra_Cache_Public_Selection_Registration::schedule();
                        Ultra_Cache_Public_Selection_Registration::synchronize();
                        $parent_gate_only = Ultra_Cache_Public_Selection_Registration::parent_delivery_is_registered();
                    }
                    // The accepted gate controls retained parents directly.
                    // A host HTML BAN also matches text/html fragments and
                    // must not retire them for a parent-only switch change.
                    $varnish_invalidation = $parent_gate_only
                        ? array('success' => true, 'parentDeliverySynchronized' => true, 'fragmentObjectsPreserved' => true)
                        : self::varnish_flush_all_current_host();
                } catch (Throwable $error) {
                    $varnish_invalidation = array('success' => false, 'message' => $error->getMessage());
                } finally {
                    self::$varnish_cli_settings_diagnostic_override = $previous_override;
                }
                $html_cache_invalidation['varnish'] = $varnish_invalidation;
                if (empty($varnish_invalidation['success'])) {
                    $html_cache_invalidation['success'] = false;
                    self::record_cache_purge_error('settings_save', 'varnish_invalidation_failed',
                        (string) ($varnish_invalidation['message'] ?? 'Varnish HTML invalidation failed.'),
                        array('action' => 'settings_save', 'stage' => 'varnish'));
                }
            }
            // Existing native HTML must retire when its rendering/admission
            // policy changes, including when native delivery is being disabled.
            // Flush All inclusion is an independent manual-action preference.
            if (self::is_native_litespeed_html_cache_effective($previous_settings)
                || self::is_native_litespeed_html_cache_effective($current_settings)) {
                try {
                    $server = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '';
                    $status = self::get_litespeed_transport_status($server, self::get_reverse_proxy_status());
                    $litespeed_invalidation = self::dispatch_litespeed_site_purge($status);
                } catch (Throwable $error) {
                    $litespeed_invalidation = array('success' => false, 'message' => $error->getMessage());
                }
                $html_cache_invalidation['litespeed'] = $litespeed_invalidation;
                if (empty($litespeed_invalidation['success'])) {
                    $html_cache_invalidation['success'] = false;
                    self::record_cache_purge_error('settings_save', 'litespeed_invalidation_failed',
                        (string) ($litespeed_invalidation['message'] ?? 'LiteSpeed HTML invalidation failed.'),
                        array('action' => 'settings_save', 'stage' => 'litespeed'));
                }
                try {
                    self::record_litespeed_purge_result('site', $litespeed_invalidation,
                        max(1, (int) ($litespeed_invalidation['controlScopeCount'] ?? 1)), 'settings-save');
                } catch (Throwable $error) {
                    self::record_cache_purge_error('settings_save', 'litespeed_diagnostic_failed', $error->getMessage(), array('stage' => 'result_projection'));
                }
            }
        }

        $background_rate = max(0, (int) $current_settings['cronWarmPagesPerMinute']);
        $background_rate_changed = $background_rate !== max(0, (int) $previous_settings['cronWarmPagesPerMinute']);
        // Only a rate edit changes the running worker. Unrelated settings
        // must not project queue progress or rewrite its lifecycle message.
        if ($background_rate_changed) {
            $state = self::get_cron_warm_state();
            if (!empty($state['active'])) {
                $state['pagesPerMinute'] = $background_rate;
                $state['updatedAt'] = time();
                $state['lastMessage'] = $state['pagesPerMinute'] > 0 ? 'Background warm settings updated.' : 'Background warm processing paused because pages per minute is 0.';
                self::save_cron_warm_state($state);
                if ($state['pagesPerMinute'] > 0) {
                    self::ensure_cron_warm_events_scheduled();
                } else {
                    self::unschedule_cron_warm_events();
                }
            } elseif (
                $background_rate > 0
                && method_exists(static::class, 'get_warm_plan_state')
                && method_exists(static::class, 'is_warm_plan_active')
                && self::is_warm_plan_active(self::get_warm_plan_state())
                && method_exists(static::class, 'resume_active_full_site_warm_plan')
            ) {
                self::resume_active_full_site_warm_plan(
                    self::maybe_translate('Full-site background warm-up resumed after its rate setting was enabled.')
                );
            }

            if (method_exists(static::class, 'sync_warm_rate_limit')) {
                self::sync_warm_rate_limit($background_rate, time());
            }
        }

        $schedule_changed = $background_rate_changed;
        foreach (array(
            'cache_cleanup_enabled', 'cache_cleanup_interval_hours',
            'varnishCliEnabled', 'varnishConnectionConfigured',
            'staleWhileRevalidateEnabled', 'cacheFreshTtlMinutes', 'cacheMaxStaleMinutes',
        ) as $schedule_setting) {
            if (($current_settings[$schedule_setting] ?? null) !== ($previous_settings[$schedule_setting] ?? null)) {
                $schedule_changed = true;
                break;
            }
        }
        // Queue producers and lifecycle recovery maintain their own events.
        // Save only reconciles cron when its scheduling policy changed.
        if ($schedule_changed) {
            self::sync_scheduled_events();
        }

        $google_fonts_job = null;
        $google_fonts_enabled_now = !empty($current_settings['googleFontsLocalOptimizationEnabled']);
        $google_fonts_was_enabled = !empty($previous_settings['googleFontsLocalOptimizationEnabled']);
        $google_fonts_urls_changed = (string) ($current_settings['googleFontsAdditionalScanUrls'] ?? '') !== (string) ($previous_settings['googleFontsAdditionalScanUrls'] ?? '');
        if ($google_fonts_enabled_now && (!$google_fonts_was_enabled || $google_fonts_urls_changed)) {
            $google_fonts_job = array(
                'success' => true,
                'queued'  => false,
                'message' => sprintf(
                    /* translators: %s: WP-CLI command used to rebuild the local Google Fonts cache. */
                    __('Google Fonts settings saved. Use the Rebuild Google Fonts Cache button or %s to rebuild the local font cache.', 'ultracache'),
                    'wp ultracache google_fonts_rebuild --clear'
                ),
            );
        }

        $manual_lcp_selector_split = self::split_manual_lcp_selector_setting($current_settings['manualLcpHeroSelector'] ?? '');
        $previous_manual_lcp_selector_split = self::split_manual_lcp_selector_setting($previous_settings['manualLcpHeroSelector'] ?? '');
        $manual_lcp_selectors = $manual_lcp_selector_split['selectors'];
        $previous_manual_lcp_selectors = $previous_manual_lcp_selector_split['selectors'];
        sort($manual_lcp_selectors, SORT_STRING);
        sort($previous_manual_lcp_selectors, SORT_STRING);
        // An explicit selector Save can reapply mappings after a failed sync
        // even when its settings value was already committed.
        $lcp_mapping_scope_changed = $lcp_discovery_enabled_changed
            || $manual_lcp_selectors !== $previous_manual_lcp_selectors
            || array_key_exists('manualLcpHeroSelector', $requested);
        $lcp_mapping_sync = null;
        $engine = self::get_engine_instance();
        if (
            empty($current_settings['lcpFrontendDiscoveryEnabled'])
            && $lcp_mapping_scope_changed
            && $engine
            && method_exists($engine, 'sync_lcp_observation_selectors')
        ) {
            global $wpdb;
            try {
                $updated_mappings = $engine->sync_lcp_observation_selectors((array) ($manual_lcp_selector_split['selectors'] ?? array()));
                // Capture the mutation's database cause before later reads
                // replace wpdb's last_error.
                $mapping_error = false === $updated_mappings ? trim((string) ($wpdb->last_error ?? '')) : '';
            } catch (Throwable $error) {
                $updated_mappings = false;
                $mapping_error = $error->getMessage();
            }
            $lcp_mapping_sync = array('success' => false !== $updated_mappings);
            if (false === $updated_mappings) {
                $lcp_mapping_sync['message'] = trim(self::maybe_translate('Settings were saved, but LCP selector mappings could not be updated.') . ' ' . $mapping_error);
                self::record_cache_purge_error('settings_save', 'lcp_mapping_sync_failed', $lcp_mapping_sync['message'], array('action' => 'settings_save', 'stage' => 'lcp_mapping_sync'));
            } else {
                $lcp_mapping_sync['updatedMappings'] = (int) $updated_mappings;
            }
        }

        $payload = array(
            'success'     => true,
            'settingsSaved' => true,
            'settings'    => self::get_dashboard_settings_for_client(),
        );
        // Statistics and diagnostics have their own read endpoints. Computing
        // them here can wait on unrelated storage after the settings commit and
        // withhold the actual Save result. Return only this mutation's outcomes.
        if (is_array($google_fonts_job)) {
            $payload['googleFonts'] = $google_fonts_job;
        }
        // Save/configuration mutations have completed. An explicitly requested
        // provider diagnostic cannot undo them or grant permission to save.
        if ($force_redis_validation) {
            try {
                $redis_credentials = function_exists('ultracache_get_redis_credentials')
                    ? ultracache_get_redis_credentials()
                    : array('username' => '', 'password' => '');
                $redis_password = isset($redis_credentials['password']) ? (string) $redis_credentials['password'] : '';
                $redis_username = (string) ($current_settings['redisUsername'] ?? '');

                if (!empty($secret_patch['redis']['clear'])) {
                    $redis_password = '';
                } elseif (!empty($secret_patch['redis']['provided'])) {
                    $redis_password = (string) $secret_patch['redis']['value'];
                }

                $redis_validation = self::test_redis_read_write(array(
                    'redisHost'             => (string) ($current_settings['redisHost'] ?? '127.0.0.1'),
                    'redisPort'             => (int) ($current_settings['redisPort'] ?? 6379),
                    'redisUsername'         => $redis_username,
                    'redisPassword'         => $redis_password,
                    'redisDatabase'         => (int) ($current_settings['redisDatabase'] ?? 0),
                    'redisPrefix'           => (string) ($current_settings['redisPrefix'] ?? ''),
                    'redisUseTls'           => !empty($current_settings['redisUseTls']),
                    'redisPersistent'       => !empty($current_settings['redisPersistent']),
                    'redisConnectTimeoutMs' => (int) ($current_settings['redisConnectTimeoutMs'] ?? 200),
                ));
            } catch (\Throwable $error) {
                $redis_validation = array('success' => false, 'connected' => false, 'readWrite' => false, 'message' => $error->getMessage());
            }
            if (empty($redis_validation['success']) || empty($redis_validation['readWrite'])) {
                $redis_validation['success'] = false;
                $payload['success'] = false;
                $payload['code'] = 'ultracache_redis_settings_validation_failed';
                self::report_object_cache_diagnostic_failure($redis_validation, 'redis-settings-validation');
            }
        }

        if (is_array($redis_validation)) {
            unset($redis_validation['probeKey']);
            $payload['redisValidation'] = $redis_validation;
            $payload['message'] = !empty($redis_validation['success'])
                ? self::maybe_translate('Redis settings were saved and the connection/read-write test passed.')
                : self::maybe_translate('Redis settings were saved. The connection/read-write test failed:') . ' ' . (string) ($redis_validation['message'] ?? 'Redis validation failed.');
        }

        if (is_array($html_cache_invalidation)) {
            $payload['htmlCacheInvalidation'] = $html_cache_invalidation;
            if (empty($html_cache_invalidation['success'])) {
                // The settings/configuration write completed. Cache clearing is
                // a separate real failure, not permission to undo that write.
                $payload['success'] = false;
                $payload['code'] = $payload['code'] ?? 'ultracache_html_delivery_cache_purge_failed';
                $payload['message'] = trim((string) ($payload['message'] ?? '') . ' ' . self::maybe_translate('Settings were saved, but cached HTML could not be cleared in every affected layer. See Error History for the exact failure.'));
            }
        }
        if (is_array($lcp_mapping_sync)) {
            $payload['lcpMappingSync'] = $lcp_mapping_sync;
            if (empty($lcp_mapping_sync['success'])) {
                $payload['success'] = false;
                $payload['code'] = $payload['code'] ?? 'ultracache_lcp_mapping_sync_failed';
                $payload['message'] = trim((string) ($payload['message'] ?? '') . ' ' . $lcp_mapping_sync['message']);
            }
        }
        return $payload;
    }

}
