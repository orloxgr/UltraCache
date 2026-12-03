<?php
/**
 * WP-CLI command group for UltraCache.
 */

defined('ABSPATH') || exit;

trait ULTRACACHE_CLI_Helpers_Trait
{
    private function get_engine()
    {
        foreach (array('Ultra_Cache_Engine') as $class) {
            if (class_exists($class) && method_exists($class, 'get_instance')) {
                return call_user_func(array($class, 'get_instance'));
            }
        }

        return null;
    }

    private function get_media()
    {
        foreach (array('Ultra_Cache_Media_Converter') as $class) {
            if (class_exists($class) && method_exists($class, 'get_instance')) {
                return $class::get_instance();
            }
        }

        return null;
    }

    private function get_dashboard_settings()
    {
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_settings_for_client')) {
            return Ultra_Cache_WP::get_dashboard_settings_for_client();
        }

        $settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
        return is_array($settings) ? $settings : array();
    }

    private function get_secret_setting_keys()
    {
        return array(
            'redisPassword',
            'varnishCliKey',
        );
    }

    private function get_secret_configuration_flag_map()
    {
        return array(
            'redisPassword' => 'redisPasswordConfigured',
            'varnishCliKey' => 'varnishCliKeyConfigured',
        );
    }

    private function get_deprecated_setting_keys()
    {
        return array(
            'cronWarmEnabled',
            'cronWarmStartAfterFlush',
            'warmAfterScheduledCleanup',
            'avifConversionEnabled',
        );
    }

    private function remove_deprecated_setting_keys(array $settings)
    {
        foreach ($this->get_deprecated_setting_keys() as $key) {
            unset($settings[$key]);
        }

        return $settings;
    }

    private function redact_dashboard_settings_for_output(array $settings)
    {
        $settings = $this->remove_deprecated_setting_keys($settings);

        foreach ($this->get_secret_setting_keys() as $key) {
            unset($settings[$key]);
        }

        return $settings;
    }

    private function redact_single_setting_for_output($key, array $settings)
    {
        $key = (string) $key;
        if (in_array($key, $this->get_deprecated_setting_keys(), true)) {
            return array();
        }

        $value = array_key_exists($key, $settings) ? $settings[$key] : null;

        if (in_array($key, $this->get_secret_setting_keys(), true)) {
            $flag_map = $this->get_secret_configuration_flag_map();
            $flag = isset($flag_map[$key]) ? $flag_map[$key] : '';

            return '' !== $flag
                ? array($flag => !empty($settings[$flag]))
                : array();
        }

        return array($key => $value);
    }

    private function get_dashboard_stats()
    {
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_engine_stats')) {
            $stats = Ultra_Cache_WP::get_engine_stats();
            return is_array($stats) ? $stats : array();
        }

        return array();
    }

    private function get_dashboard_diagnostics()
    {
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_diagnostics')) {
            $diagnostics = Ultra_Cache_WP::get_dashboard_diagnostics();
            return is_array($diagnostics) ? $diagnostics : array();
        }

        return array();
    }

    private function is_local_site_url($url, $engine = null)
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url) {
            return false;
        }

        if ($engine && method_exists($engine, 'is_cacheable_local_url')) {
            return (bool) $engine->is_cacheable_local_url($url);
        }

        if (function_exists('ultracache_is_strict_frontend_loopback_url')) {
            return ultracache_is_strict_frontend_loopback_url($url);
        }

        $parts = wp_parse_url($url);
        $home_parts = wp_parse_url(home_url('/'));
        if (empty($parts['scheme']) || empty($parts['host']) || empty($home_parts['host'])) {
            return false;
        }

        if (!in_array(strtolower((string) $parts['scheme']), array('http', 'https'), true)) {
            return false;
        }

        return strtolower((string) $parts['host']) === strtolower((string) $home_parts['host']);
    }

    private function require_local_site_url($url, $engine = null, $error_message = 'Please provide a valid local site URL.')
    {
        $url = esc_url_raw((string) $url);
        if (!$this->is_local_site_url($url, $engine)) {
            WP_CLI::error($error_message);
        }

        return $url;
    }

    private function is_assoc_array($value)
    {
        if (!is_array($value)) {
            return false;
        }

        return array_keys($value) !== range(0, count($value) - 1);
    }

    private function scalarize_value($value)
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (null === $value) {
            return '';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function flatten_assoc(array $data, $prefix = '')
    {
        $flat = array();

        foreach ($data as $key => $value) {
            $composed = '' !== $prefix ? $prefix . '.' . $key : (string) $key;

            if (is_array($value) && $this->is_assoc_array($value)) {
                $flat = array_merge($flat, $this->flatten_assoc($value, $composed));
                continue;
            }

            if (is_array($value)) {
                $flat[$composed] = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                continue;
            }

            $flat[$composed] = $this->scalarize_value($value);
        }

        return $flat;
    }

    private function output_assoc($payload, $format = 'table')
    {
        $format = strtolower((string) $format);
        if (!in_array($format, array('table', 'json', 'yaml'), true)) {
            WP_CLI::error('Invalid format. Use table, json, or yaml.');
        }

        if ('yaml' === $format) {
            $json = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            if (false === $json) {
                WP_CLI::error('Unable to encode YAML output: ' . json_last_error_msg());
            }
            $value = json_decode($json);
            if (JSON_ERROR_NONE !== json_last_error()) {
                WP_CLI::error('Unable to prepare YAML output: ' . json_last_error_msg());
            }
            WP_CLI::line($this->format_yaml_value($value));
            return;
        }

        if ('json' === $format) {
            WP_CLI::line(wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return;
        }

        $rows = array();
        foreach ($this->flatten_assoc((array) $payload) as $key => $value) {
            $rows[] = array(
                'key'   => (string) $key,
                'value' => (string) $value,
            );
        }

        if (empty($rows)) {
            WP_CLI::warning('No data available.');
            return;
        }

        \WP_CLI\Utils\format_items('table', $rows, array('key', 'value'));
    }

    /** Render the CLI JSON data model as YAML blocks with precise JSON scalars. */
    private function format_yaml_value($value, $indent = 0)
    {
        if (!is_array($value) && !is_object($value)) {
            return wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        $sequence = is_array($value);
        $entries = $sequence ? $value : get_object_vars($value);
        if (empty($entries)) {
            return $sequence ? '[]' : '{}';
        }

        $lines = array();
        foreach ($entries as $key => $child) {
            $label = $sequence ? '-' : wp_json_encode((string) $key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ':';
            $prefix = str_repeat(' ', $indent) . $label;
            if ((is_array($child) || is_object($child)) && !empty((array) $child)) {
                $lines[] = $prefix;
                $lines[] = $this->format_yaml_value($child, $indent + 2);
            } else {
                $lines[] = $prefix . ' ' . $this->format_yaml_value($child);
            }
        }
        return implode("\n", $lines);
    }

    private function parse_bool_cli_value($value)
    {
        $value = strtolower(trim((string) $value));

        if (in_array($value, array('1', 'true', 'yes', 'on', 'enabled'), true)) {
            return true;
        }

        if (in_array($value, array('0', 'false', 'no', 'off', 'disabled'), true)) {
            return false;
        }

        WP_CLI::error('Invalid boolean value. Use 1/0, true/false, yes/no, on/off.');
    }

    private function coerce_setting_value($key, $value)
    {
        if ('warmAfterSave' === $key) {
            if (!in_array($value, array('off', 'saved', 'related'), true)) {
                WP_CLI::error('Warm after content changes must be off, saved or related.');
            }
            return $value;
        }
        if ('sqliteDatabaseSizeMb' === $key) {
            $valid = rest_validate_value_from_schema($value,
                array('type' => 'integer', 'enum' => array(32, 64, 128, 256, 512, 1024, 2048)), $key);
            if (true !== $valid) { WP_CLI::error('Invalid SQLite database size. Use one of the available size choices.'); }
            return (int) $value;
        }
        $boolean_keys = array(
            'pageCacheEnabled',
            'purgeAfterCoreUpdatesEnabled',
            'purgeAfterPluginUpdatesEnabled',
            'purgeAfterThemeUpdatesEnabled',
            'objectCacheEnabled',
            'brotliEnabled',
            'gzipEnabled',
            'mediaOptimizationEnabled',
            'deferJsEnabled',
            'delayAllJsEnabled',
            'delaySafeThirdPartyJsEnabled',
            'delayAllThirdPartyJsEnabled',
            'delayFunctionalThirdPartyJsEnabled',
            'asyncExternalScriptsEnabled',
            'homepageCssBundleEnabled',
            'homepageCssBundleInlineEnabled',
            'leftoverCssBundleEnabled',
            'fontMixCssBundleEnabled',
            'fontMixCssBundleAsyncEnabled',
            'pageCssBundleOnEntryEnabled',
            'pageAsyncBundleOnEntryEnabled',
            'sliderSafeModeEnabled',
            'clsDimensionsEnabled',
            'asyncCssEnabled',
            'aggressiveAsyncCssEnabled',
            'delayNonCriticalJsEnabled',
            'protectWpBakeryAnimationsEnabled',
            'protectElementorCompatibilityEnabled',
            'woocommerceVariableProductCompatibilityEnabled',
            'lcpImagePriorityEnabled',
            'lazyLoadImagesEnabled',
            'lcpBoundaryDeferEnabled',
            'mainThreadReliefEnabled',
            'googleFontsSwapEnabled',
            'googleFontsLocalOptimizationEnabled',
            'selfHostedFontCssOptimizationEnabled',
            'selfHostedFontRuntimeRewriteEnabled',
            'speculationRulesEnabled',
            'browserCacheRulesEnabled',
            'apacheStaticHtmlDeliveryEnabled',
            'varnishCliEnabled',
            'varnishConnectionConfigured',
            'buildCacheOnVisit',
            'purgeAfterSaveEnabled',
            'alsoWarmTranslationPagesEnabled',
            'woocommerceSafeModeEnabled',
            'cacheCleanupEnabled',
            'cronWarmStartAfterCleanup',
            'cronWarmStartAfterManualPurge',
            'warmCssBundlesEnabled',
            'staleWhileRevalidateEnabled',
            'cacheQueryStringsEnabled',
            'redisUseTls',
            'redisPersistent',
        );

        $integer_keys = array(
            'cacheCleanupIntervalHours',
            'redisPort',
            'redisDatabase',
            'redisConnectTimeoutMs',
            'varnishCliTimeoutSeconds',
            'varnishInvalidationsPerMinute',
            'cronWarmPagesPerMinute',
            'scheduledWarmLimit',
            'cacheFreshTtlMinutes',
            'cacheMaxStaleMinutes',
            'delayedLocalJsAutoStartSeconds',
            'delayedJsMinimumReleaseSeconds',
        );

        $textarea_keys = array(
            'cacheExceptionPaths',
            'cacheExceptionQueryArgs',
            'deferJsForceList',
            'deferJsExcludeList',
            'delaySafeThirdPartyJsPatterns',
            'delayFunctionalThirdPartyJsPatterns',
            'homepageCssBundleExcludeList',
            'asyncCssExcludeList',
            'delayNonCriticalJsExcludeList',
            'manualLcpHeroSelector',
            'varnishCliServers',
            'varnishCliMethod',
            'varnishInvalidationStrategy',
            'objectCacheBackend',
            'cssBundleScope',
            'cacheQueryStringAllowlist',
            'cacheQueryCombinationLevel',
            'googleFontsAdditionalScanUrls',
            'redisHost',
            'redisUsername',
            'redisPrefix',
        );

        if (in_array($key, $boolean_keys, true)) {
            return $this->parse_bool_cli_value($value);
        }

        if (in_array($key, $integer_keys, true)) {
            if (in_array($key, array('cronWarmPagesPerMinute', 'scheduledWarmLimit'), true)) {
                $candidate = trim((string) $value);
                $minimum = 'scheduledWarmLimit' === $key ? 1 : 0;
                $integer = (int) $candidate;
                $digits = ltrim($candidate, '0');
                // Compare the actual integer conversion so an overflowing input
                // cannot silently become a different selected limit or rate.
                if (!preg_match('/^\d+$/', $candidate) || $integer < $minimum || (string) $integer !== ('' === $digits ? '0' : $digits)) {
                    WP_CLI::error(sprintf('Invalid %s. Use a whole number of at least %d within this platform\'s integer range.', $key, $minimum));
                }
                return $integer;
            }
            return absint($value);
        }

        if (in_array($key, $textarea_keys, true)) {
            return str_replace(array('\\r\\n', '\\n', '\\r'), array("\n", "\n", "\n"), (string) $value);
        }

        return (string) $value;
    }

    /**
     * Purge the cache.
     *
     * ## OPTIONS
     *
     * [--cache-url=<url>]
     * : Purge a single local URL instead of the entire cache.
     *
     * [--all]
     * : Explicitly purge the entire cache. Equivalent to running `wp ultracache purge`.
     *
     * Note: `--url` is reserved by WP-CLI as a global parameter. Use `--cache-url` here.
     */

}
