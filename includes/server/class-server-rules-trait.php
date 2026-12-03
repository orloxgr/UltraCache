<?php
/**
 * UltraCache server-rule and page-cache bootstrap methods.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Server_Rules_Trait
{
    private static function get_browser_cache_htaccess_path()
    {
        return trailingslashit(ultracache_get_wordpress_home_path()) . '.htaccess';
    }

    private static function get_browser_cache_htaccess_block()
    {
        return implode("\n", array(
            '<IfModule mod_mime.c>',
            'AddType application/manifest+json .webmanifest',
            'AddType application/wasm .wasm',
            'AddType image/avif .avif',
            'AddType image/avif-sequence .avifs',
            '</IfModule>',
            '<IfModule mod_expires.c>',
            'ExpiresActive On',
            'ExpiresByType text/html "access plus 0 seconds"',
            'ExpiresByType text/xml "access plus 0 seconds"',
            'ExpiresByType application/xml "access plus 0 seconds"',
            'ExpiresByType application/json "access plus 0 seconds"',
            'ExpiresByType application/manifest+json "access plus 1 year"',
            'ExpiresByType text/css "access plus 1 year"',
            'ExpiresByType text/javascript "access plus 1 year"',
            'ExpiresByType application/javascript "access plus 1 year"',
            'ExpiresByType application/x-javascript "access plus 1 year"',
            'ExpiresByType image/jpeg "access plus 1 year"',
            'ExpiresByType image/png "access plus 1 year"',
            'ExpiresByType image/gif "access plus 1 year"',
            'ExpiresByType image/webp "access plus 1 year"',
            'ExpiresByType image/avif "access plus 1 year"',
            'ExpiresByType image/avif-sequence "access plus 1 year"',
            'ExpiresByType image/svg+xml "access plus 1 year"',
            'ExpiresByType image/x-icon "access plus 1 year"',
            'ExpiresByType font/ttf "access plus 1 year"',
            'ExpiresByType font/otf "access plus 1 year"',
            'ExpiresByType font/woff "access plus 1 year"',
            'ExpiresByType font/woff2 "access plus 1 year"',
            'ExpiresByType application/font-woff "access plus 1 year"',
            'ExpiresByType application/font-woff2 "access plus 1 year"',
            'ExpiresByType application/vnd.ms-fontobject "access plus 1 year"',
            'ExpiresByType application/wasm "access plus 1 year"',
            'ExpiresByType video/mp4 "access plus 1 year"',
            'ExpiresByType video/webm "access plus 1 year"',
            'ExpiresByType video/ogg "access plus 1 year"',
            'ExpiresByType audio/mpeg "access plus 1 year"',
            'ExpiresByType audio/mp4 "access plus 1 year"',
            'ExpiresByType audio/ogg "access plus 1 year"',
            'ExpiresByType audio/wav "access plus 1 year"',
            '</IfModule>',
            '<IfModule mod_headers.c>',
            '<FilesMatch "\\.(css|js|mjs|gif|png|jpe?g|webp|avif|avifs|svg|ico|woff2?|ttf|otf|eot|webmanifest|wasm|mp4|m4v|webm|ogv|ogg|mp3|m4a|wav)$">',
            'Header set Cache-Control "public, max-age=31536000, immutable"',
            '</FilesMatch>',
            '<FilesMatch "\\.(html?|json|xml)$">',
            // Browser revalidation is a default, not an override of the HTML
            // delivery's shared-cache TTL or an application's existing policy.
            'Header setifempty Cache-Control "public, max-age=0, must-revalidate"',
            '</FilesMatch>',
            '</IfModule>',
        ));
    }

    private static function write_htaccess_rules_with_verification($path, $contents, $original_contents, $original_exists, $context)
    {
        $context = (string) $context;
        if (!ultracache_is_allowed_writable_path($path, $context)) {
            return false;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (
            !$filesystem
            || !method_exists($filesystem, 'put_contents')
            || !method_exists($filesystem, 'get_contents')
            || !method_exists($filesystem, 'exists')
            || !method_exists($filesystem, 'delete')
        ) {
            return false;
        }

        $mode = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
        $filesystem->put_contents($path, (string) $contents, $mode);
        $read_back = $filesystem->get_contents($path);
        $verified = is_string($read_back)
            && hash_equals(hash('sha256', (string) $contents), hash('sha256', $read_back));

        if ($verified) {
            return true;
        }

        if ($original_exists) {
            // A rejected write may already have left the exact original intact.
            $rollback_verified = is_string($read_back)
                && hash_equals(hash('sha256', (string) $original_contents), hash('sha256', $read_back));
            if (!$rollback_verified) {
                $filesystem->put_contents($path, (string) $original_contents, $mode);
            }
            $restored_contents = $filesystem->get_contents($path);
            $rollback_verified = is_string($restored_contents)
                && hash_equals(hash('sha256', (string) $original_contents), hash('sha256', $restored_contents));

            if (!$rollback_verified) {
                ultracache_filesystem_failure('htaccess rules write and rollback failed', array('path' => $path, 'context' => $context, 'stage' => 'rollback'));
            } else {
                ultracache_filesystem_failure('htaccess rules write failed; original contents preserved', array('path' => $path, 'context' => $context, 'stage' => 'write'));
            }

            return false;
        }

        if ($filesystem->exists($path)) {
            $filesystem->delete($path, false, 'f');
        }

        if ($filesystem->exists($path)) {
            ultracache_filesystem_failure('htaccess rules write cleanup failed', array('path' => $path, 'context' => $context, 'stage' => 'cleanup'));
        } else {
            ultracache_filesystem_failure('htaccess rules write failed; incomplete new file removed', array('path' => $path, 'context' => $context, 'stage' => 'write'));
        }

        return false;
    }

    private static function write_browser_cache_rules_with_verification($path, $contents, $original_contents, $original_exists)
    {
        return self::write_htaccess_rules_with_verification($path, $contents, $original_contents, $original_exists, 'sync_browser_cache_rules');
    }

    /** Current selected policy, without reading or repairing its destination file. */
    private static function get_selected_server_rule_blocks()
    {
        $settings = self::get_settings();
        $browser = !empty($settings['browser_cache_rules']);
        $apache = !empty($settings['apache_static_html_delivery']) && !empty($settings['enabled']);
        if (Ultra_Cache_Public_Variants::requires_resolution((array) ($settings['cookie_policy_rules'] ?? array()))) { $apache = false; }
        $litespeed = (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled']))
            && (!empty($settings['enabled']) || !empty($settings['pageCacheEnabled']));
        if ($litespeed) { $apache = false; }
        return array(
            'browser' => array($browser, $browser ? self::get_browser_cache_htaccess_block() : ''),
            'apache' => array($apache, $apache ? self::get_apache_static_html_delivery_htaccess_block() : ''),
            'litespeed' => array($litespeed, $litespeed ? self::get_litespeed_cache_htaccess_block($settings) : ''),
        );
    }

    public static function sync_browser_cache_rules($enabled = null)
    {
        $result=Ultra_Cache_Storage_Lifecycle::with_current_configuration(
            static fn()=>self::sync_browser_cache_rules_owned($enabled),false===$enabled);
        return !is_wp_error($result) && $result;
    }

    private static function sync_browser_cache_rules_owned($enabled)
    {
        $begin = '# BEGIN UltraCache Browser Cache';
        $end   = '# END UltraCache Browser Cache';

        if (null === $enabled) {
            $settings = self::get_settings();
            $enabled = !empty($settings['browser_cache_rules']);
        }

        $path = self::get_browser_cache_htaccess_path();
        $original_exists = file_exists($path);
        $contents = $original_exists ? ultracache_safe_file_get_contents($path, 'sync_browser_cache_rules') : '';
        if (false === $contents) {
            return false;
        }
        $pattern  = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '\R*/s';
        $updated  = (string) preg_replace($pattern, '', $contents);
        $updated  = rtrim($updated);

        if ($enabled) {
            $block = $begin . "\n" . self::get_browser_cache_htaccess_block() . "\n" . $end;
            $updated = '' === $updated ? $block : ($updated . "\n\n" . $block);
        }

        $updated = '' === trim($updated) ? '' : (rtrim($updated) . "\n");

        if ($updated === $contents) {
            return true;
        }

        $dir = dirname($path);
        if (!file_exists($dir) && !ultracache_safe_mkdir($dir, 0755, true, 'sync_browser_cache_rules') && !file_exists($dir)) {
            return false;
        }

        return self::write_browser_cache_rules_with_verification($path, $updated, $contents, $original_exists);
    }

    /** File publication and public HTTP delivery are separate observations. */
    public static function get_browser_cache_rules_diagnostics($enabled, $check_http = false)
    {
        $path = self::get_browser_cache_htaccess_path();
        $contents = is_file($path) ? ultracache_safe_file_get_contents($path, 'dashboard diagnostics') : '';
        $written = false === $contents ? null : false !== strpos($contents, '# BEGIN UltraCache Browser Cache');
        $result = array(
            'enabled' => (bool) $enabled,
            'path' => $path,
            'rulesWritten' => $written,
            'active' => null,
            'http' => array(
                'status' => 'not_checked',
                'message' => __('Public response headers have not been checked. Refresh storage and browser-header diagnostics to check the delivered headers.', 'ultracache'),
            ),
        );
        if (!$check_http) {
            return $result;
        }

        // Use a real public static asset, without admin cookies. This check is
        // explicit diagnostics only; saving or applying rules never waits on it.
        $url = plugins_url('assets/js/lcp-observer.js', ULTRACACHE_FILE);
        $response = ultracache_safe_remote_request($url, array('method' => 'HEAD'), 'browser_cache_headers_probe');
        $http = array('checkedAt' => time(), 'url' => $url);
        $code = '';
        if (is_wp_error($response)) {
            $http['status'] = 'request_failed';
            $http['message'] = sprintf(__('Public browser-cache header check failed: %s', 'ultracache'), $response->get_error_message());
            $http['errorCode'] = $response->get_error_code();
            $code = 'browser_cache_probe_failed';
        } else {
            $http['responseCode'] = wp_remote_retrieve_response_code($response);
            $cache_control = wp_remote_retrieve_header($response, 'cache-control');
            $expires = wp_remote_retrieve_header($response, 'expires');
            $http['cacheControl'] = is_array($cache_control) ? implode(', ', $cache_control) : (string) $cache_control;
            $http['expires'] = is_array($expires) ? implode(', ', $expires) : (string) $expires;
            $date = wp_remote_retrieve_header($response, 'date');
            $http['date'] = is_array($date) ? implode(', ', $date) : (string) $date;
            if (200 !== $http['responseCode']) {
                $http['status'] = 'request_failed';
                $http['message'] = sprintf(__('Public browser-cache header check returned HTTP %d; header application could not be verified.', 'ultracache'), $http['responseCode']);
                $code = 'browser_cache_probe_failed';
            } else {
                $directives = array_map('trim', explode(',', strtolower($http['cacheControl'])));
                $names = array_map(static function ($directive) { return trim(explode('=', $directive, 2)[0]); }, $directives);
                $max_ages = array();
                foreach ($directives as $directive) {
                    if (preg_match('/^max-age\s*=\s*"?(\d+)"?$/i', $directive, $match)) { $max_ages[] = (int) $match[1]; }
                }
                $matching = array(31536000) === array_values(array_unique($max_ages)) && in_array('public', $directives, true)
                    && in_array('immutable', $directives, true)
                    && !array_intersect(array('no-store', 'no-cache', 'private'), $names);
                $unique_ages = array_values(array_unique($max_ages));
                $fresh = 1 === count($unique_ages) && $unique_ages[0] > 0;
                if (!in_array('max-age', $names, true)) {
                    $expires_at = strtotime($http['expires']);
                    $response_at = strtotime($http['date']);
                    $fresh = false !== $expires_at && $expires_at > (false !== $response_at ? $response_at : time());
                }
                // Browser caching does not require public/immutable. Private
                // responses and Expires-only servers may still cache locally.
                $applied = $fresh && !array_intersect(array('no-store', 'no-cache'), $names);
                $http['matchesManagedPolicy'] = (bool) $matching;
                // A server/CDN may already provide the desired policy. Do not
                // overrule an observed response with local file metadata.
                $result['active'] = (bool) $applied;
                if (!$enabled) {
                    $http['status'] = 'observed';
                    $http['message'] = sprintf(__('Browser Cache Headers is off. The public asset currently returns Cache-Control: %s', 'ultracache'), '' !== $http['cacheControl'] ? $http['cacheControl'] : __('absent', 'ultracache'));
                } elseif ($applied) {
                    $http['status'] = 'applied';
                    $http['message'] = $matching
                        ? __('The public static asset returns the configured one-year public, immutable Cache-Control policy.', 'ultracache')
                        : sprintf(__('Browser caching is available for the public asset. Observed Cache-Control: %s; Expires: %s. The server/CDN policy differs from the generated one-year public, immutable rules.', 'ultracache'), '' !== $http['cacheControl'] ? $http['cacheControl'] : __('absent', 'ultracache'), '' !== $http['expires'] ? $http['expires'] : __('absent', 'ultracache'));
                } else {
                    $http['status'] = 'not_applied';
                    $http['message'] = sprintf(__('The public asset does not provide a positive browser-cache freshness lifetime. Observed Cache-Control: %s; Expires: %s. Check .htaccess processing, mod_headers/mod_expires and server/CDN overrides. Rules and settings were not changed by this check.', 'ultracache'), '' !== $http['cacheControl'] ? $http['cacheControl'] : __('absent', 'ultracache'), '' !== $http['expires'] ? $http['expires'] : __('absent', 'ultracache'));
                    $code = 'browser_cache_headers_not_applied';
                }
            }
        }
        $result['http'] = $http;
        if ('' !== $code && class_exists('Ultra_Cache_Error_History')) {
            $key = $code . '|' . $url . '|' . ($http['responseCode'] ?? '') . '|' . ($http['cacheControl'] ?? '') . '|' . ($http['errorCode'] ?? '');
            Ultra_Cache_Error_History::record('server_rules', $code, $http['message'], array(
                'url' => $url, 'stage' => 'public-header-check',
                'detail' => wp_json_encode($http + array('rulesWritten' => $written)),
            ), array(), $key);
        }
        return $result;
    }

    /** Return the current UltraCache-managed LiteSpeed rules schema version. */
    private static function get_litespeed_cache_rules_schema_version()
    {
        return 4;
    }

    /** Return the persistent managed LiteSpeed rules state option name. */
    private static function get_litespeed_rules_state_option_name()
    {
        return 'ultracache_litespeed_rules_state_v1';
    }

    /** Return the current persisted managed LiteSpeed rules state. */
    public static function get_litespeed_rules_state_read_only()
    {
        $default = array(
            'schemaVersion' => 1,
            'rulesSchema' => 0,
            'status' => 'unknown',
            'contextHash' => '',
            'desiredRulesHash' => '',
            'appliedRulesHash' => '',
            'reason' => '',
            'updatedAt' => 0,
            'updatedAtHuman' => '',
        );
        $stored = get_option(self::get_litespeed_rules_state_option_name(), array());
        if (!is_array($stored) || empty($stored)) {
            return $default;
        }

        $stored = array_merge($default, $stored);
        $stored['schemaVersion'] = 1;
        $stored['rulesSchema'] = max(0, (int) ($stored['rulesSchema'] ?? 0));
        $stored['status'] = sanitize_key((string) ($stored['status'] ?? 'unknown'));
        $stored['contextHash'] = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($stored['contextHash'] ?? '')));
        $stored['desiredRulesHash'] = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($stored['desiredRulesHash'] ?? '')));
        $stored['appliedRulesHash'] = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($stored['appliedRulesHash'] ?? '')));
        $stored['reason'] = sanitize_key((string) ($stored['reason'] ?? ''));
        $stored['updatedAt'] = max(0, (int) ($stored['updatedAt'] ?? 0));
        $stored['updatedAtHuman'] = $stored['updatedAt'] > 0
            ? gmdate('Y-m-d H:i:s', $stored['updatedAt']) . ' UTC'
            : '';
        return $stored;
    }

    /** Read-only runtime parity gate; never writes rules or probes the origin. */
    public static function litespeed_cache_rules_match_current_settings(array $settings)
    {
        $state = self::get_litespeed_rules_state_read_only();
        $context = self::get_litespeed_rules_context($settings);
        if ('applied' === $state['status'] && self::get_litespeed_cache_rules_schema_version() === $state['rulesSchema']
            && '' !== $state['desiredRulesHash'] && hash_equals($state['desiredRulesHash'], $state['appliedRulesHash'])
            && hash_equals((string) $context['hash'], $state['contextHash'])) {
            return true;
        }

        // Lost diagnostic bookkeeping does not revoke physically current rules.
        // This recovery check is read-only; the admin sync repairs the state.
        $path = self::get_browser_cache_htaccess_path();
        $contents = file_exists($path) ? ultracache_safe_file_get_contents($path, 'litespeed_cache_runtime_recovery') : false;
        $body = self::get_litespeed_cache_htaccess_block($settings);
        if (!is_string($contents) || '' === $body || self::get_litespeed_cache_rules_schema_from_contents($contents) !== self::get_litespeed_cache_rules_schema_version()) {
            return false;
        }
        $desired = "# BEGIN UltraCache LiteSpeed Cache\n" . $body . '# END UltraCache LiteSpeed Cache';
        return hash_equals(self::get_litespeed_rules_hash($desired), self::get_litespeed_rules_hash(self::get_litespeed_managed_block_from_contents($contents)));
    }

    /** Persist the managed LiteSpeed rules state. */
    private static function persist_litespeed_rules_state($status, $context_hash, $desired_rules_hash, $applied_rules_hash, $reason)
    {
        $core = array(
            'schemaVersion' => 1,
            'rulesSchema' => self::get_litespeed_cache_rules_schema_version(),
            'status' => sanitize_key((string) $status),
            'contextHash' => strtolower((string) $context_hash),
            'desiredRulesHash' => strtolower((string) $desired_rules_hash),
            'appliedRulesHash' => strtolower((string) $applied_rules_hash),
            'reason' => sanitize_key((string) $reason),
        );
        $current = self::get_litespeed_rules_state_read_only();
        $current_core = array_intersect_key($current, $core);
        if ($current_core === $core) {
            return $current;
        }

        $next = $core;
        $next['updatedAt'] = time();
        $next['updatedAtHuman'] = gmdate('Y-m-d H:i:s') . ' UTC';
        $saved = update_option(self::get_litespeed_rules_state_option_name(), $next, false);
        if (!$saved) {
            $actual = self::get_litespeed_rules_state_read_only();
            if (array_intersect_key($actual, $core) !== $core) {
                if (class_exists('Ultra_Cache_Error_History')) {
                    Ultra_Cache_Error_History::record('server_rules', 'litespeed_state_write_failed', __('LiteSpeed rules bookkeeping could not be saved. Actual rules remain independently verifiable.', 'ultracache'), array('stage' => 'litespeed-rules', 'detail' => $core['reason']));
                }
                return $actual;
            }
        }
        return $next;
    }

    /** Whether the official WooCommerce plugin is currently active for this site/network. */
    private static function is_woocommerce_active_for_litespeed_rules_context()
    {
        if (!function_exists('is_plugin_active') || (is_multisite() && !function_exists('is_plugin_active_for_network'))) {
            ultracache_require_wordpress_admin_include('plugin.php', 'is_plugin_active');
        }

        $plugin = 'woocommerce/woocommerce.php';
        $site_active = function_exists('is_plugin_active') && is_plugin_active($plugin);
        $network_active = is_multisite()
            && function_exists('is_plugin_active_for_network')
            && is_plugin_active_for_network($plugin);

        return $site_active || $network_active;
    }

    /** Build the persistent/lifecycle-only context used to generate LiteSpeed server rules. */
    private static function get_litespeed_rules_context(array $settings)
    {
        $native_enabled = (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled']))
            && (!empty($settings['enabled']) || !empty($settings['pageCacheEnabled']));
        $varnish_enabled = method_exists(__CLASS__, 'is_varnish_runtime_enabled')
            ? self::is_varnish_runtime_enabled($settings)
            : false;
        $capability = method_exists(__CLASS__, 'get_litespeed_esi_capability_read_only')
            ? self::get_litespeed_esi_capability_read_only()
            : array('status' => 'not_tested', 'serverType' => 'unknown');
        $woocommerce_active = self::is_woocommerce_active_for_litespeed_rules_context();
        $query_policy = method_exists(static::class, 'get_litespeed_query_cache_policy')
            ? self::get_litespeed_query_cache_policy()
            : array();

        $woo_esi_shared_vary = $native_enabled
            && !$varnish_enabled
            && 'supported' === (string) ($capability['status'] ?? 'not_tested')
            && 'enterprise' === (string) ($capability['serverType'] ?? 'unknown')
            && $woocommerce_active;

        $context = array(
            'rulesSchema' => self::get_litespeed_cache_rules_schema_version(),
            'nativeEnabled' => $native_enabled,
            'varnishEnabled' => $varnish_enabled,
            'esiCapabilityStatus' => (string) ($capability['status'] ?? 'not_tested'),
            'esiServerType' => (string) ($capability['serverType'] ?? 'unknown'),
            'woocommerceActive' => $woocommerce_active,
            'woocommerceEsiSharedVary' => $woo_esi_shared_vary,
            'queryPolicyFingerprint' => (string) ($query_policy['fingerprint'] ?? ''),
            'cookiePolicyRules' => (array) ($settings['cookie_policy_rules'] ?? array()),
            'excludedPaths' => array_values((array) ($settings['excluded_paths'] ?? array())),
        );
        $context['hash'] = hash('sha256', (string) wp_json_encode($context));
        return $context;
    }

    /**
     * Read the schema version from an existing managed LiteSpeed block.
     *
     * Blocks written before schema comments existed are schema 1. A missing
     * block is schema 0.
     *
     * @param string $contents Root .htaccess contents.
     * @return int
     */
    private static function get_litespeed_cache_rules_schema_from_contents($contents)
    {
        $contents = (string) $contents;
        $begin = '# BEGIN UltraCache LiteSpeed Cache';
        $end = '# END UltraCache LiteSpeed Cache';
        $begin_pos = strpos($contents, $begin);
        $end_pos = false !== $begin_pos ? strpos($contents, $end, $begin_pos + strlen($begin)) : false;

        if (false === $begin_pos || false === $end_pos) {
            return 0;
        }

        $block = substr($contents, $begin_pos, ($end_pos + strlen($end)) - $begin_pos);
        if (1 === preg_match('/^[ \t]*# UltraCache LiteSpeed Rules Schema:[ \t]*(\d+)[ \t]*$/mi', (string) $block, $matches)) {
            return max(1, (int) $matches[1]);
        }

        return 1;
    }

    /** Return the exact Apache-compatible WooCommerce session cookie matcher used by the ESI vary contract. */
    private static function get_litespeed_woocommerce_esi_cookie_rewrite_pattern()
    {
        return '(?:^|;[[:space:]]*)(?:woocommerce_items_in_cart|woocommerce_cart_hash|wp_woocommerce_session_[^;=]*)=';
    }

    /** Whether native LiteSpeed WooCommerce ESI shared-parent vary rules may be emitted. */
    private static function is_litespeed_woocommerce_esi_shared_vary_enabled(array $settings)
    {
        $context = self::get_litespeed_rules_context($settings);
        return !empty($context['woocommerceEsiSharedVary']);
    }

    /**
     * Build an Apache-compatible dynamic-path bypass pattern.
     *
     * @param array $settings Normalized runtime settings.
     * @return string
     */
    private static function get_litespeed_cache_path_bypass_pattern(array $settings)
    {
        $paths = !empty($settings['excluded_paths']) && is_array($settings['excluded_paths'])
            ? $settings['excluded_paths']
            : array();
        $paths = array_values(array_unique(array_filter(array_map('strval', $paths))));
        $paths = array_merge($paths, array(
            function_exists('ultracache_wordpress_admin_public_path') ? ultracache_wordpress_admin_public_path() : '/wp-admin/',
            '/wp-login.php',
            '/wp-json/',
            '/xmlrpc.php',
            '/wp-cron.php',
            '/wp-comments-post.php',
            '/admin-ajax.php',
            '/wc-api/',
        ));
        if (!empty($settings['woo_safe_mode']) && function_exists('ultracache_get_woocommerce_dynamic_paths')) {
            $paths = array_merge($paths, ultracache_get_woocommerce_dynamic_paths());
        }

        $parts = array();
        foreach (array_values(array_unique(array_filter(array_map('strval', $paths)))) as $path) {
            $path = (string) wp_parse_url(trim((string) $path), PHP_URL_PATH);
            $wildcard = '*' === substr($path, -1);
            if ($wildcard) {
                $path = substr($path, 0, -1);
            }
            $path = '/' . ltrim(str_replace('\\', '/', $path), '/');
            if ('' === $path) {
                continue;
            }
            if ('/' === $path) {
                if ($wildcard) {
                    return '^/';
                }
                $parts['root'] = '/$';
                continue;
            }
            $path = rtrim($path, '/');
            $quoted = preg_quote($path, '#');
            $parts[$quoted] = $quoted . '(?:/|$)';
        }

        if (empty($parts)) {
            return '';
        }

        return '^(?:' . implode('|', array_values($parts)) . ')';
    }

    /**
     * Build the managed native LiteSpeed lookup, bypass, and vary block.
     *
     * @return string
     */
    private static function get_litespeed_cache_htaccess_block(array $settings = array())
    {
        if (empty($settings)) {
            $settings = self::get_settings();
        }
        $woocommerce_esi_shared_vary = self::is_litespeed_woocommerce_esi_shared_vary_enabled($settings);
        $cookie_patterns = array_merge(
            ultracache_cookie_policy_action_patterns((array) ($settings['cookie_policy_rules'] ?? array()), 'private'),
            ultracache_cookie_policy_action_patterns((array) ($settings['cookie_policy_rules'] ?? array()), 'variant'));
        // Native lookup cannot key arbitrary literal public variants. Those
        // requests use UltraCache's existing per-cookie PHP cache instead.
        $woocommerce_esi_cookie_pattern = $woocommerce_esi_shared_vary
            ? self::get_litespeed_woocommerce_esi_cookie_rewrite_pattern()
            : '';
        $path_pattern = self::get_litespeed_cache_path_bypass_pattern($settings);
        $query_policy = method_exists(static::class, 'get_litespeed_query_cache_policy')
            ? self::get_litespeed_query_cache_policy()
            : array();
        $query_policy_fingerprint = (string) ($query_policy['fingerprint'] ?? '');
        $query_key_proof = function_exists('ultracache_build_litespeed_query_cache_key_proof')
            ? ultracache_build_litespeed_query_cache_key_proof($query_policy)
            : array();
        $query_key_proof_fingerprint = (string) ($query_key_proof['fingerprint'] ?? '');
        $query_key_proof_status = sanitize_key((string) ($query_key_proof['status'] ?? 'blocked'));

        $lines = array(
            '# UltraCache LiteSpeed Rules Schema: ' . (string) self::get_litespeed_cache_rules_schema_version(),
            '# Generated by UltraCache',
            '<IfModule LiteSpeed>',
            'CacheLookup public on',
            'RewriteEngine On',
            '# UltraCache native LSCache retrieval contract. Response headers decide storage and TTL.',
            '# UltraCache query policy fingerprint: ' . ('' !== $query_policy_fingerprint ? $query_policy_fingerprint : 'unavailable'),
            '# UltraCache query key proof fingerprint: ' . ('' !== $query_key_proof_fingerprint ? $query_key_proof_fingerprint : 'unavailable'),
            '# UltraCache query key proof status: ' . ('' !== $query_key_proof_status ? $query_key_proof_status : 'blocked'),
            '# Native LSCache query-key modifiers cannot represent UltraCache canonical key/value ordering.',
            '# Safe-query LSCache retrieval remains disabled.',
            '# Query URLs are bypassed and are never mapped to the base URL for native purge or refill.',
            'RewriteCond %{REQUEST_METHOD} !^(?:GET|HEAD)$ [NC]',
            'RewriteRule .* - [E=Cache-Control:no-cache,E=ULTRACACHE_LSCACHE_BYPASS:1]',
            'RewriteCond %{QUERY_STRING} !^$',
            'RewriteRule .* - [E=Cache-Control:no-cache,E=ULTRACACHE_LSCACHE_BYPASS:1]',
            'RewriteCond %{HTTP:Authorization} !^$',
            'RewriteRule .* - [E=Cache-Control:no-cache,E=ULTRACACHE_LSCACHE_BYPASS:1]',
        );

        if ($woocommerce_esi_shared_vary && '' !== $woocommerce_esi_cookie_pattern) {
            $lines[] = '# WooCommerce cart/session cookies use a shared LiteSpeed ESI vary bucket instead of blanket no-cache.';
            $lines[] = '# Other unsafe cookies and all dynamic WooCommerce URLs remain hard bypasses.';
            $lines[] = 'RewriteCond %{HTTP:Cookie} "' . $woocommerce_esi_cookie_pattern . '" [NC]';
            $lines[] = 'RewriteRule .* - [E=ULTRACACHE_LSCACHE_WOO_ESI:1]';
        }

        foreach ($cookie_patterns as $cookie_pattern) {
            $lines[] = 'RewriteCond %{HTTP:Cookie} "' . $cookie_pattern . '"';
            $lines[] = 'RewriteRule .* - [E=Cache-Control:no-cache,E=ULTRACACHE_LSCACHE_BYPASS:1]';
        }
        if ('' !== $path_pattern) {
            $lines[] = 'RewriteCond %{REQUEST_URI} "' . $path_pattern . '" [NC]';
            $lines[] = 'RewriteRule .* - [E=Cache-Control:no-cache,E=ULTRACACHE_LSCACHE_BYPASS:1]';
        }

        $lines = array_merge($lines, array(
            'RewriteCond %{REQUEST_URI} \.[A-Za-z0-9]{2,8}$ [NC]',
            'RewriteRule .* - [E=Cache-Control:no-cache,E=ULTRACACHE_LSCACHE_BYPASS:1]',
        ));

        if ($woocommerce_esi_shared_vary) {
            $lines[] = 'RewriteCond %{ENV:ULTRACACHE_LSCACHE_BYPASS} !^1$';
            $lines[] = 'RewriteCond %{ENV:ULTRACACHE_LSCACHE_WOO_ESI} ^1$';
            $lines[] = 'RewriteRule .* - [E=Cache-Control:vary=uc_woo_esi]';
        }

        $lines[] = '</IfModule>';

        return implode("\n", $lines) . "\n";
    }


    /** Return the exact managed LiteSpeed block, including BEGIN/END markers. */
    private static function get_litespeed_managed_block_from_contents($contents)
    {
        $contents = (string) $contents;
        $begin = '# BEGIN UltraCache LiteSpeed Cache';
        $end = '# END UltraCache LiteSpeed Cache';
        $begin_pos = strpos($contents, $begin);
        $end_pos = false !== $begin_pos ? strpos($contents, $end, $begin_pos + strlen($begin)) : false;
        if (false === $begin_pos || false === $end_pos) {
            return '';
        }
        return substr($contents, $begin_pos, ($end_pos + strlen($end)) - $begin_pos);
    }

    /** Return a stable hash for a managed LiteSpeed block. */
    private static function get_litespeed_rules_hash($block)
    {
        $block = trim((string) $block);
        return '' === $block ? '' : hash('sha256', $block);
    }

    /**
     * Upgrade an existing managed LiteSpeed rules block to the current schema.
     *
     * Legacy blocks without a schema comment are treated as schema 1. Newer
     * schemas are left untouched so a rolled-back plugin cannot overwrite rules
     * written by a later UltraCache release.
     *
     * @return array<string,mixed>
     */
    public static function maybe_sync_litespeed_cache_rules_schema()
    {
        $settings = self::get_settings();
        $enabled = (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled']))
            && (!empty($settings['enabled']) || !empty($settings['pageCacheEnabled']));
        if (!$enabled) {
            return array('success' => true, 'skipped' => true, 'reason' => 'litespeed_disabled');
        }

        $path = self::get_browser_cache_htaccess_path();
        $contents = file_exists($path)
            ? (string) ultracache_safe_file_get_contents($path, 'sync_litespeed_cache_rules')
            : '';
        $current_schema = self::get_litespeed_cache_rules_schema_version();
        $existing_schema = self::get_litespeed_cache_rules_schema_from_contents($contents);

        // A schema marker describes old output, not permission to ignore the
        // current settings. Reconcile owned rules from any recorded version.
        if ($existing_schema >= $current_schema) {
            $synced = self::sync_litespeed_cache_rules(true);
            return array(
                'success' => (bool) $synced,
                'skipped' => false,
                'reason' => $synced ? 'current_rules_reconciled' : 'server_rules_sync_failed',
                'existingSchema' => $existing_schema,
                'currentSchema' => $current_schema,
            );
        }

        if (method_exists(__CLASS__, 'refresh_litespeed_esi_capability_from_persisted_detection')) {
            self::refresh_litespeed_esi_capability_from_persisted_detection('rules-schema-upgrade');
        }
        $synced = self::sync_litespeed_cache_rules(true);
        return array(
            'success' => (bool) $synced,
            'skipped' => false,
            'reason' => $synced ? 'schema_upgraded' : 'server_rules_sync_failed',
            'existingSchema' => $existing_schema,
            'currentSchema' => $current_schema,
        );
    }

    /**
     * Synchronize the managed LiteSpeed cache block in the root .htaccess.
     *
     * This method is invoked only by lifecycle/admin events. Frontend visitors
     * never trigger LiteSpeed capability detection or .htaccess regeneration.
     *
     * @param bool|null $enabled Optional explicit desired state.
     * @return bool
     */
    public static function sync_litespeed_cache_rules($enabled = null)
    {
        $result=Ultra_Cache_Storage_Lifecycle::with_current_configuration(
            static fn()=>self::sync_litespeed_cache_rules_owned($enabled),false===$enabled);
        return !is_wp_error($result) && $result;
    }

    private static function sync_litespeed_cache_rules_owned($enabled)
    {
        $begin = '# BEGIN UltraCache LiteSpeed Cache';
        $end = '# END UltraCache LiteSpeed Cache';
        $settings = self::get_settings();

        if (null === $enabled) {
            $enabled = (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled']))
                && (!empty($settings['enabled']) || !empty($settings['pageCacheEnabled']));
        }
        $enabled = (bool) $enabled;

        $context = self::get_litespeed_rules_context($settings);
        $context_hash = (string) ($context['hash'] ?? '');
        $block_body = $enabled ? self::get_litespeed_cache_htaccess_block() : '';
        if ($enabled && '' === $block_body) {
            self::persist_litespeed_rules_state('pending', $context_hash, '', '', 'empty_rules_block');
            return false;
        }
        $desired_block = $enabled ? ($begin . "\n" . $block_body . $end) : '';
        $desired_rules_hash = self::get_litespeed_rules_hash($desired_block);

        $path = self::get_browser_cache_htaccess_path();
        $original_exists = file_exists($path);
        $contents = $original_exists ? ultracache_safe_file_get_contents($path, 'sync_litespeed_cache_rules') : '';
        if (false === $contents) {
            return false;
        }
        $existing_block = self::get_litespeed_managed_block_from_contents($contents);
        $has_block = '' !== $existing_block;
        $existing_rules_hash = self::get_litespeed_rules_hash($existing_block);
        $existing_schema = self::get_litespeed_cache_rules_schema_from_contents($contents);
        $current_schema = self::get_litespeed_cache_rules_schema_version();

        if (($enabled && $has_block && $existing_schema === $current_schema && hash_equals($desired_rules_hash, $existing_rules_hash))
            || (!$enabled && !$has_block)
        ) {
            self::persist_litespeed_rules_state(
                $enabled ? 'applied' : 'disabled',
                $context_hash,
                $desired_rules_hash,
                $existing_rules_hash,
                $enabled ? 'already_applied' : 'already_disabled'
            );
            return true;
        }

        $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '\\R*/s';
        $updated = (string) preg_replace($pattern, '', $contents);
        $updated = ltrim($updated);

        if ($enabled) {
            $updated = '' === trim($updated) ? $desired_block : ($desired_block . "\n\n" . rtrim($updated));
        }

        $updated = '' === trim($updated) ? '' : (rtrim($updated) . "\n");
        if ($updated === $contents) {
            self::persist_litespeed_rules_state(
                $enabled ? 'applied' : 'disabled',
                $context_hash,
                $desired_rules_hash,
                $enabled ? $desired_rules_hash : '',
                'contents_unchanged'
            );
            return true;
        }

        $dir = dirname($path);
        if (!file_exists($dir) && !ultracache_safe_mkdir($dir, 0755, true, 'sync_litespeed_cache_rules') && !file_exists($dir)) {
            self::persist_litespeed_rules_state('pending', $context_hash, $desired_rules_hash, $existing_rules_hash, 'rules_directory_unavailable');
            return false;
        }

        $written = self::write_htaccess_rules_with_verification($path, $updated, $contents, $original_exists, 'sync_litespeed_cache_rules');
        if (!$written) {
            self::persist_litespeed_rules_state('pending', $context_hash, $desired_rules_hash, $existing_rules_hash, 'write_verification_failed');
            return false;
        }

        self::persist_litespeed_rules_state(
            $enabled ? 'applied' : 'disabled',
            $context_hash,
            $desired_rules_hash,
            $enabled ? $desired_rules_hash : '',
            $enabled ? 'rules_written' : 'rules_removed'
        );
        return true;
    }

    /** Reconcile every early-serving layer after WooCommerce plugin-state changes. */
    public static function maybe_sync_litespeed_rules_for_plugin_state_change($plugin, $network_wide = false)
    {
        $plugin = plugin_basename((string) $plugin);
        if ('woocommerce/woocommerce.php' !== $plugin) {
            return;
        }

        $site_active = in_array($plugin, (array) get_option('active_plugins', array()), true);
        $network_plugins = is_multisite() ? (array) get_site_option('active_sitewide_plugins', array()) : array();
        $network_active = isset($network_plugins[$plugin]);
        // Core dispatches deactivated_plugin before committing active_plugins.
        // Do not infer activation from classes that remain loaded in this writer.
        if (doing_action('deactivated_plugin')) {
            if ($network_wide) { $network_active = false; }
            else { $site_active = false; }
        }
        $GLOBALS['ultracache_woocommerce_runtime_active_override'] = $site_active || $network_active;
        self::schedule_woocommerce_endpoint_contract_sync();
    }

    private static function get_apache_static_html_delivery_cache_public_path()
    {
        $url = function_exists('ultracache_content_cache_storage_url') ? ultracache_content_cache_storage_url('') : '';
        $path = is_string($url) ? (string) wp_parse_url($url, PHP_URL_PATH) : '';
        if ('' === $path) {
            return '';
        }

        return trailingslashit('/' . ltrim(str_replace('\\', '/', rawurldecode($path)), '/'));
    }

    /** Normalize accepted encoding qualities for native string comparison. */
    public static function get_apache_static_encoding_quality_rules(array $encodings)
    {
        $lines = array('RewriteRule ^ - [E=UC_STATIC_Q_STAR:0]');
        $valid_quality = '(?:0(?:\.[0-9]+)?|1(?:\.0+)?)';
        // Keep the first valid q parameter, matching the PHP cache parser.
        $quality_parameter = '^[^;]*+(?:;[[:space:]]*+(?!q[[:space:]]*=[[:space:]]*' . $valid_quality . '[[:space:]]*(?:;|$))[^;]*+)*+;[[:space:]]*q[[:space:]]*=[[:space:]]*';
        foreach (array_merge(array('*'), $encodings) as $encoding) {
            $name = '*' === $encoding ? 'STAR' : strtoupper($encoding);
            $token = preg_quote($encoding, '#');
            if ('*' !== $encoding) {
                $lines[] = 'RewriteRule ^ - [E=UC_STATIC_Q_' . $name . ':%{ENV:UC_STATIC_Q_STAR}]';
            }
            // Exact encodings use their first list item; PHP's wildcard default
            // uses the last wildcard. A missing exact token inherits wildcard.
            $prefix = '*' === $encoding ? '^(?:[^,]*,)*'
                : '^(?:[[:space:]]*+(?!' . $token . '[[:space:]]*(?:;|,|$))[^,]*+,)*';
            $lines[] = 'RewriteCond %{HTTP:Accept-Encoding} "' . $prefix . '[[:space:]]*(' . $token . '[[:space:]]*(?:;[^,]*)?)(?:,|$)" [NC]';
            $lines[] = 'RewriteRule ^ - [E=UC_STATIC_RAW_' . $name . ':%1,E=UC_STATIC_Q_' . $name . ':1]';
            $lines[] = 'RewriteCond %{ENV:UC_STATIC_RAW_' . $name . '} "' . $quality_parameter . '0(?:\.0+)?[[:space:]]*(?:;|$)" [NC]';
            $lines[] = 'RewriteRule ^ - [E=UC_STATIC_Q_' . $name . ':0]';
            // Strip trailing zeroes, not precision: normalized 0.x strings sort
            // numerically and equal values (0.5 / 0.500) compare equally.
            $lines[] = 'RewriteCond %{ENV:UC_STATIC_RAW_' . $name . '} "' . $quality_parameter . '(0\.[0-9]*[1-9])0*[[:space:]]*(?:;|$)" [NC]';
            $lines[] = 'RewriteRule ^ - [E=UC_STATIC_Q_' . $name . ':%1]';
        }
        return $lines;
    }

    private static function get_apache_static_html_delivery_htaccess_block()
    {
        $cache_path = self::get_apache_static_html_delivery_cache_public_path();
        if ('' === $cache_path) {
            return '';
        }
        // Use the configured front controller, not a request-language home_url.
        $front_controller = trailingslashit((string) wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_PATH)) . 'index.php';

        $settings = self::get_settings();
        if (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled'])) {
            // LiteSpeed semantic tags are per cached URL and are emitted by the
            // advanced-cache drop-in from the page's semantic sidecar. A direct
            // static alias cannot read that WordPress metadata, so LSCache MISS
            // requests intentionally use the early PHP cache hit path instead.
            return '';
        }

        $trusted_hosts = array_values(array_unique(array_filter(array_map('ultracache_normalize_host', ultracache_get_trusted_hosts()))));
        $host_targets = array();
        foreach ($trusted_hosts as $trusted_host) {
            $host_folder = preg_replace('#[^a-z0-9._-]#', '-', strtolower((string) $trusted_host));
            if ('' === $trusted_host || '' === $host_folder) {
                continue;
            }
            $host_targets[] = array(
                'condition' => 'RewriteCond %{HTTP_HOST} ^' . preg_quote($trusted_host, '#') . '(?::[0-9]+)?$ [NC]',
                'folder'    => $host_folder,
            );
        }
        if (empty($host_targets)) {
            return '';
        }

        $gzip_enabled = !empty($settings['gzip_enabled']);
        $brotli_enabled = !empty($settings['brotli_enabled']);
        $litespeed_cache_enabled = !empty($settings['litespeed_cache_enabled']) && !empty($settings['enabled']);
        $litespeed_html_ttl_seconds = $litespeed_cache_enabled
            ? max(1, min(525600, absint($settings['cache_fresh_ttl_minutes'] ?? 1440))) * MINUTE_IN_SECONDS
            : 0;
        $litespeed_site_tag = $litespeed_cache_enabled && function_exists('ultracache_get_litespeed_site_tag')
            ? ultracache_get_litespeed_site_tag()
            : '';
        $shared_delivery_enabled = !empty($settings['shared_cache_delivery_enabled']);
        $shared_html_ttl_minutes = $shared_delivery_enabled
            ? max(1, min(525600, absint($settings['cache_fresh_ttl_minutes'] ?? $settings['shared_cache_managed_ttl_minutes'] ?? 1440)))
            : 0;
        $shared_html_ttl_seconds = $shared_html_ttl_minutes * MINUTE_IN_SECONDS;
        $cookie_variant_headers = array();
        if (ultracache_page_cache_requires_cookie_vary((array) ($settings['cookie_policy_rules'] ?? array()))) {
            $cookie_variant_headers[] = 'Header merge Vary Cookie';
            if (preg_match('/\A[0-9a-f]{64}\z/', (string) ($settings['cookie_policy_digest'] ?? ''))) {
                $cookie_variant_headers[] = 'Header set X-UltraCache-Cookie-Settings "' . $settings['cookie_policy_digest'] . '"';
            }
        }
        $cookie_variants = ultracache_page_cache_has_cookie_variants((array) ($settings['cookie_policy_rules'] ?? array()));
        $varnish_stale_while_revalidate_seconds = $shared_delivery_enabled
            ? max(0, absint($settings['varnish_stale_while_revalidate_seconds'] ?? 0)) : 0;
        $static_path_bypass_pattern = self::get_litespeed_cache_path_bypass_pattern($settings);
        $html_cache_control = $shared_html_ttl_seconds > 0
            ? 'public, max-age=0, s-maxage=' . (string) $shared_html_ttl_seconds
                . ', stale-while-revalidate=' . (string) $varnish_stale_while_revalidate_seconds
            : 'public, max-age=0, must-revalidate';

        $common_conditions = array(
            'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$ [NC]',
            'RewriteCond %{HTTP:X-UltraCache-Force-Refresh} !^(?:1|true)$ [NC]',
            // Internal application/snapshot fetches must reach their PHP owner;
            // a public static alias cannot authenticate or complete that wire.
            'RewriteCond %{HTTP:X-UltraCache-Mutation-Context} ^$',
            'RewriteCond %{HTTP:X-UltraCache-Delivery-Version} ^$',
            'RewriteCond %{QUERY_STRING} ^$',
            // Saved cookie choices are case-sensitive and retain resolved scope/order.
            // NV keeps a private guard from adding Vary: Cookie to public HTML.
            ...array_map(static fn($pattern) => 'RewriteCond %{HTTP:Cookie} "!' . $pattern . '" [NV]',
                ultracache_cookie_policy_action_patterns((array) ($settings['cookie_policy_rules'] ?? array()), 'private')),
            '' !== $static_path_bypass_pattern ? 'RewriteCond %{REQUEST_URI} !' . $static_path_bypass_pattern . ' [NC]' : '',
            'RewriteCond %{REQUEST_URI} !\.[A-Za-z0-9]{2,8}$ [NC]',
            // Admission alone does not create a codec-dependent representation.
            'RewriteCond %{HTTP:Accept} (text/html|\*/\*) [NC,NV]',
        );

        $lines = array(
            '<FilesMatch "^index\.html(?:\.(?:gz|br))?$">',
            'FileETag MTime Size',
            '</FilesMatch>',
            '<IfModule mod_headers.c>',
            '<FilesMatch "^index\.html$">',
            'Header set Cache-Control "' . $html_cache_control . '"',
            'Header set X-Ultra-Cache-Source "apache-static"',
            'Header set X-UltraCache-Encoding "identity"',
            $litespeed_html_ttl_seconds > 0 ? 'Header set X-LiteSpeed-Cache-Control "public,max-age=' . (string) $litespeed_html_ttl_seconds . '"' : '',
            '' !== $litespeed_site_tag ? 'Header set X-LiteSpeed-Tag "' . $litespeed_site_tag . '"' : '',
            $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Cacheable "1"' : '',
            $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Surrogate-TTL "' . (string) $shared_html_ttl_seconds . '"' : '',
            $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Stale-While-Revalidate "' . (string) $varnish_stale_while_revalidate_seconds . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Shared-Cache-Mode "managed"' : '',
            ...$cookie_variant_headers,
        );
        $lines[] = 'Header merge Vary Accept-Encoding';
        $lines[] = '</FilesMatch>';

        if ($gzip_enabled) {
            $gzip_lines = array(
                '<FilesMatch "^index\.html\.gz$">',
                'Header set Content-Type "text/html; charset=UTF-8"',
                'Header set Content-Encoding "gzip"',
                'Header set Cache-Control "' . $html_cache_control . '"',
                'Header set X-Ultra-Cache-Source "apache-static"',
                'Header set X-UltraCache-Encoding "gzip"',
                $litespeed_html_ttl_seconds > 0 ? 'Header set X-LiteSpeed-Cache-Control "public,max-age=' . (string) $litespeed_html_ttl_seconds . '"' : '',
                '' !== $litespeed_site_tag ? 'Header set X-LiteSpeed-Tag "' . $litespeed_site_tag . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Cacheable "1"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Surrogate-TTL "' . (string) $shared_html_ttl_seconds . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Stale-While-Revalidate "' . (string) $varnish_stale_while_revalidate_seconds . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Shared-Cache-Mode "managed"' : '',
                ...$cookie_variant_headers,
            );
            $gzip_lines[] = 'Header merge Vary Accept-Encoding';
            $gzip_lines[] = '</FilesMatch>';
            $lines = array_merge($lines, $gzip_lines);
        }

        if ($brotli_enabled) {
            $brotli_lines = array(
                '<FilesMatch "^index\.html\.br$">',
                'Header set Content-Type "text/html; charset=UTF-8"',
                'Header set Content-Encoding "br"',
                'Header set Cache-Control "' . $html_cache_control . '"',
                'Header set X-Ultra-Cache-Source "apache-static"',
                'Header set X-UltraCache-Encoding "brotli"',
                $litespeed_html_ttl_seconds > 0 ? 'Header set X-LiteSpeed-Cache-Control "public,max-age=' . (string) $litespeed_html_ttl_seconds . '"' : '',
                '' !== $litespeed_site_tag ? 'Header set X-LiteSpeed-Tag "' . $litespeed_site_tag . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Cacheable "1"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Surrogate-TTL "' . (string) $shared_html_ttl_seconds . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Stale-While-Revalidate "' . (string) $varnish_stale_while_revalidate_seconds . '"' : '',
                $shared_html_ttl_seconds > 0 ? 'Header set X-UltraCache-Shared-Cache-Mode "managed"' : '',
                ...$cookie_variant_headers,
            );
            $brotli_lines[] = 'Header merge Vary Accept-Encoding';
            $brotli_lines[] = '</FilesMatch>';
            $lines = array_merge($lines, $brotli_lines);
        }

        $lines = array_merge($lines, array(
            '<FilesMatch "^index\.html(?:\.(?:gz|br))?$">',
            'Header always unset Content-Type "expr=%{REQUEST_STATUS} == 304"',
            'Header always unset Content-Encoding "expr=%{REQUEST_STATUS} == 304"',
            'Header always unset Content-Length "expr=%{REQUEST_STATUS} == 304"',
            '</FilesMatch>',
        ));

        $lines = array_values(array_filter($lines, static function ($line) {
            return '' !== (string) $line;
        }));

        $lines = array_merge($lines, array(
            '</IfModule>',
            '<IfModule mod_headers.c>',
            '# Native UTC request time survives the public URL -> alias internal redirect.',
            'RequestHeader set X-UltraCache-Static-Epoch "%t"',
            '</IfModule>',
            '<IfModule mod_rewrite.c>',
            'RewriteEngine On',
            'RewriteRule ^ - [E=UC_STATIC_REQUEST:1]',
            '# Static aliases expire at the canonical HTML generation time plus Fresh TTL.',
            'RewriteCond %{REQUEST_URI} ^' . preg_quote($cache_path, '#') . ' [NC]',
            'RewriteCond %{REQUEST_FILENAME} ^(.+/)index[.]html(?:[.](?:gz|br))?$',
            'RewriteRule ^ - [E=UC_STATIC_EXPIRY_RULES:%1.htaccess]',
            'RewriteCond %{ENV:UC_STATIC_EXPIRY_RULES} !^$',
            'RewriteCond %{ENV:UC_STATIC_EXPIRY_RULES} !-f',
            'RewriteRule ^ - [E=UC_STATIC_REBUILD:1]',
            'RewriteCond %{ENV:UC_STATIC_REBUILD} ^1$',
            'RewriteRule ^ ' . $front_controller . ' [L]',
            '# UltraCache direct static HTML delivery: conservative queryless anonymous page-cache aliases.',
        ));

        $append_rule = static function (array $host_target, array $extra_conditions, $file, $rule_pattern, $repair_missing_encoding = false) use (&$lines, $common_conditions, $cache_path, $front_controller, $cookie_variants) {
            $target = $cache_path . $host_target['folder'] . '/' . $file;
            if ($repair_missing_encoding) {
                // A lost encoded alias must return to the existing cache reader
                // once, which republishes it from the same cached generation.
                // Serving the identity alias here would strand compression until
                // the next HTML rebuild because WordPress never sees the miss.
                foreach (array_merge($common_conditions, array($host_target['condition']), $extra_conditions) as $condition) {
                    $lines[] = $condition;
                }
                $lines[] = 'RewriteCond %{DOCUMENT_ROOT}' . preg_replace('/[.](?:gz|br)$/', '', $target) . ' -f';
                $lines[] = 'RewriteCond %{DOCUMENT_ROOT}' . $target . ' !-f';
                $lines[] = 'RewriteRule ' . $rule_pattern . ' - [E=UC_STATIC_REBUILD:1]';
                $lines[] = 'RewriteCond %{ENV:UC_STATIC_REBUILD} ^1$';
                $lines[] = 'RewriteRule ^ ' . $front_controller . ' [L]';
            }
            foreach (array_merge($common_conditions, array($host_target['condition']), $extra_conditions) as $condition) {
                $lines[] = $condition;
            }
            $lines[] = 'RewriteCond %{DOCUMENT_ROOT}' . ($cookie_variants ? dirname($target) . '/.htaccess' : $target) . ' -f';
            $lines[] = 'RewriteRule ' . $rule_pattern . ' ' . $target . ' [L]';
        };

        $html_rules = array(
            array(array(), 'index/index.html', '^$'),
            array(array(), '$1/index.html', '^(.+?)/?$'),
        );

        if (!$cookie_variants && ($brotli_enabled || $gzip_enabled)) {
            $lines[] = '<IfModule mod_headers.c>';
            $encodings = array();
            if ($brotli_enabled) { $encodings[] = 'br'; }
            if ($gzip_enabled) { $encodings[] = 'gzip'; }
            $lines = array_merge($lines, self::get_apache_static_encoding_quality_rules($encodings));
            foreach ($host_targets as $host_target) {
                foreach ($html_rules as $html_rule) {
                    list($html_conditions, $file, $rule_pattern) = $html_rule;

                    if ($brotli_enabled) {
                        $brotli_conditions = array('RewriteCond expr "env(\'UC_STATIC_Q_BR\') > \'0\'"');
                        if ($gzip_enabled) {
                            $brotli_conditions[] = 'RewriteCond expr "env(\'UC_STATIC_Q_BR\') >= env(\'UC_STATIC_Q_GZIP\')" [OR]';
                            $brotli_conditions[] = 'RewriteCond %{DOCUMENT_ROOT}' . $cache_path . $host_target['folder'] . '/' . $file . '.gz !-f';
                        }
                        $append_rule(
                            $host_target,
                            array_merge($html_conditions, $brotli_conditions),
                            $file . '.br',
                            $rule_pattern,
                            true
                        );
                    }

                    if ($gzip_enabled) {
                        $append_rule(
                            $host_target,
                            array_merge(
                                $html_conditions,
                                array('RewriteCond expr "env(\'UC_STATIC_Q_GZIP\') > \'0\'"')
                            ),
                            $file . '.gz',
                            $rule_pattern,
                            true
                        );
                    }
                }
            }
            $lines[] = '</IfModule>';
        }

        foreach ($host_targets as $host_target) {
            foreach ($html_rules as $html_rule) {
                list($html_conditions, $file, $rule_pattern) = $html_rule;
                $append_rule($host_target, $html_conditions, $file, $rule_pattern);
            }
        }

        $lines[] = '</IfModule>';

        return implode("\n", $lines) . "\n";
    }

    public static function sync_apache_static_html_delivery_rules($enabled = null)
    {
        $result=Ultra_Cache_Storage_Lifecycle::with_current_configuration(
            static fn()=>self::sync_apache_static_html_delivery_rules_owned($enabled),false===$enabled);
        return !is_wp_error($result) && $result;
    }

    private static function sync_apache_static_html_delivery_rules_owned($enabled)
    {
        $begin = '# BEGIN UltraCache Apache Static HTML';
        $end   = '# END UltraCache Apache Static HTML';

        $settings = self::get_settings();
        if (null === $enabled) {
            $enabled = !empty($settings['apache_static_html_delivery']) && !empty($settings['enabled']);
        }
        if (Ultra_Cache_Public_Variants::requires_resolution((array) ($settings['cookie_policy_rules'] ?? array()))) { $enabled = false; }

        // Native LiteSpeed HTML Cache must own the outer static response path
        // while semantic tags are active. The advanced-cache drop-in needs to
        // read tags from the atomic HTML publication on an LSCache MISS, so an existing
        // Apache Static HTML block is intentionally removed rather than treated
        // as a rule-generation failure.
        if (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled'])) {
            $enabled = false;
        }

        $path = self::get_browser_cache_htaccess_path();
        $original_exists = file_exists($path);
        $contents = $original_exists ? ultracache_safe_file_get_contents($path, 'sync_apache_static_html_delivery_rules') : '';
        if (false === $contents) {
            return false;
        }
        $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '\R*/s';
        $updated = (string) preg_replace($pattern, '', $contents);
        $updated = rtrim($updated);

        if ($enabled) {
            $block_body = self::get_apache_static_html_delivery_htaccess_block();
            if ('' === $block_body) {
                return false;
            }
            $block = $begin . "\n" . $block_body . "\n" . $end;
            // WordPress's front-controller rewrite ends the current pass at
            // index.php. Static delivery must run before that managed block;
            // leave earlier user rules and every other directive in place.
            if (preg_match('/^\h*# BEGIN WordPress\h*\r?$/m', $updated, $wordpress, PREG_OFFSET_CAPTURE)) {
                $position = $wordpress[0][1];
                $updated = substr($updated, 0, $position) . $block . "\n\n" . substr($updated, $position);
            } else {
                $updated = '' === $updated ? $block : ($updated . "\n\n" . $block);
            }
        }

        $updated = '' === trim($updated) ? '' : (rtrim($updated) . "\n");

        if ($updated === $contents) {
            return true;
        }

        $dir = dirname($path);
        if (!file_exists($dir) && !ultracache_safe_mkdir($dir, 0755, true, 'sync_apache_static_html_delivery_rules') && !file_exists($dir)) {
            return false;
        }

        return self::write_htaccess_rules_with_verification($path, $updated, $contents, $original_exists, 'sync_apache_static_html_delivery_rules');
    }

    private static function get_engine_class()
    {
        $candidates = array('Ultra_Cache_Engine');
        foreach ($candidates as $class) {
            if (class_exists($class)) {
                return $class;
            }
        }

        return null;
    }

    public static function sync_page_cache_bootstrap($enabled = null, $update_wp_config = true, &$warnings = null)
    {
        return Ultra_Cache_Storage_Lifecycle::with_current_configuration(
            static function () use ($enabled,$update_wp_config,&$warnings) {
                return self::sync_page_cache_bootstrap_owned($enabled,$update_wp_config,$warnings);
            },false===$enabled);
    }

    private static function sync_page_cache_bootstrap_owned($enabled, $update_wp_config, &$warnings)
    {
        $warnings = array();
        if (null === $enabled) {
            $settings = self::get_dashboard_settings();
            $enabled = !empty($settings['pageCacheEnabled']);
        }

        $enabled = (bool) $enabled;

        if ($enabled && $update_wp_config) {
            $result = self::set_wp_cache_flag($enabled);
            if (is_wp_error($result)) {
                return $result;
            }
        }

        $engine_class = self::get_engine_class();
        if (!$engine_class) {
            if (!$enabled && $update_wp_config) { return self::set_wp_cache_flag(false); }
            return true;
        }

        if ($enabled) {
            if (method_exists($engine_class, 'setup_advanced_cache')) {
                $setup_result = $engine_class::setup_advanced_cache();
                if (is_wp_error($setup_result)) {
                    return $setup_result;
                }
            }
            if (method_exists($engine_class, 'get_advanced_cache_dropin_status')) {
                $dropin_status = $engine_class::get_advanced_cache_dropin_status();
                if (empty($dropin_status['healthy'])) {
                    $reason = isset($dropin_status['reason']) ? sanitize_key((string) $dropin_status['reason']) : 'verification_failed';
                    return new WP_Error(
                        'ultracache_advanced_cache_dropin_sync_failed',
                        sprintf(
                            /* translators: %s: advanced-cache.php verification reason. */
                            self::maybe_translate('Page Cache could not be enabled because UltraCache could not install and verify wp-content/advanced-cache.php (%s). Check wp-content permissions and retry.'),
                            $reason
                        )
                    );
                }
            }
        } else {
            try {
                $removed = method_exists($engine_class, 'maybe_remove_advanced_cache')
                    ? $engine_class::maybe_remove_advanced_cache() : false;
            } catch (\Throwable $error) {
                $removed = new WP_Error('ultracache_advanced_cache_remove_failed', $error->getMessage());
            }
            $removal_failed = false === $removed || is_wp_error($removed);
            // Physical cleanup and stopping WordPress from loading our runtime
            // are different outcomes. A writable native flag can stop an owned
            // drop-in even when its directory refuses deletion.
            $owned_retained = $removal_failed && ultracache_is_owned_dropin_contents('advanced-cache.php', ultracache_read_dropin('advanced-cache.php'));
            $config_error = null;
            if ($update_wp_config) {
                try {
                    $result = self::set_wp_cache_flag(false, $owned_retained);
                } catch (\Throwable $error) {
                    $result = new WP_Error('ultracache_wp_config_write_failed', $error->getMessage());
                }
                if (is_wp_error($result)) { $config_error = $result; }
            }
            if ($removal_failed) {
                if (!$owned_retained || !$update_wp_config || $config_error) {
                    $error = $config_error ?: new WP_Error();
                    $error->add('ultracache_advanced_cache_remove_failed', self::maybe_translate('UltraCache could not remove or disable its advanced-cache.php drop-in. Check wp-content and wp-config.php permissions and retry.'));
                    return $error;
                }
                self::record_page_cache_cleanup_warning('inactive_dropin_cleanup_incomplete',
                    self::maybe_translate('Page cache stopped through WP_CACHE=false. UltraCache could not delete the inactive advanced-cache.php file; remove it when wp-content permissions allow.'),
                    ultracache_dropin_path('advanced-cache.php'), 'inactive-dropin-cleanup', $warnings);
            } elseif ($config_error) {
                self::record_page_cache_cleanup_warning('config_cleanup_incomplete',
                    self::maybe_translate('Page cache runtime removed. wp-config.php cleanup remains incomplete: ') . implode('; ', $config_error->get_error_messages()),
                    ultracache_loaded_wp_config_path(), 'wp-config-cleanup', $warnings);
            }
        }

        return true;
    }

    private static function record_page_cache_cleanup_warning($code, $message, $file, $stage, array &$warnings)
    {
        $warnings[] = $message;
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('page_cache', $code, $message,
                array('action' => 'disable', 'file' => (string) $file, 'stage' => $stage));
        }
    }
}
