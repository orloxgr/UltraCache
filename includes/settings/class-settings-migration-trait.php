<?php
/**
 * Legacy cache-conflict detection and cleanup.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Settings_Migration_Trait
{
    /**
     * Delete one specifically named legacy UltraCache transient from both
     * single-site and network transient stores. This helper is the only
     * production allowlist for direct transient deletion after 2.59.12.36.
     *
     * @param string $transient_name Legacy transient name.
     * @return void
     */
    private static function delete_legacy_transient($transient_name)
    {
        $transient_name = sanitize_key((string) $transient_name);
        if ('' === $transient_name || 0 !== strpos($transient_name, 'ultracache_')) {
            return;
        }

        delete_transient($transient_name);
        delete_site_transient($transient_name);
    }

    /**
     * Return every fixed legacy UltraCache transient name. Dynamic rows are
     * removed separately through the explicit option-pattern cleanup.
     *
     * @return array<int,string>
     */
    private static function get_legacy_transient_names()
    {
        $legacy_transients = array(
            'ultracache_admin_notice',
            ULTRACACHE_CRON_WARM_LOCK_KEY,
            'ultracache_cron_warm_recovery_checked',
            'ultracache_loopback_ssl_status_v1',
            'ultracache_frontend_compression_probe_v1',
            'ultracache_object_cache_support_status_v1',
            'ultracache_media_conversion_queue_lock',
            'ultracache_media_queue_process_lock_v1',
            'ultracache_runtime_font_css_url_map_v3',
            'ultracache_media_library_conversion_test_v1',
            'ultracache_lcp_observation_map_v1',
            'ultracache_lcp_observations_cleanup_v2',
            'ultracache_media_work_summary_v1',
            'ultracache_media_storage_stats_v1',
            'ultracache_media_page_refs_cleanup_lock',
            'ultracache_media_queue_init_maintenance_v1',
            'ultracache_dashboard_cache_activity_v1',
            'ultracache_cache_storage_diagnostics_v2',
            'ultracache_dashboard_stats_snapshot_v2',
            'ultracache_last_cache_event',
            'ultracache_reverse_proxy_status_v2',
            'ultracache_varnish_last_result',
            'ultracache_varnish_html_flush_capability_v1',
            'ultracache_varnish_two_stage_refill_v1',
            'ultracache_varnish_soft_purge_capability_v1',
            'ultracache_varnish_refresh_ahead_capability_v1',
            'ultracache_varnish_performance_snapshot_v1',
            'ultracache_media_support_status_v4',
            'ultracache_media_support_status_v5',
            'ultracache_media_support_status_v6',
            'ultracache_imagick_avif_alpha_probe_v1',
            'ultracache_gd_avif_alpha_probe_v3',
            'ultracache_gd_webp_encode_probe_v2',
        );
        if (defined('ULTRACACHE_SETTINGS_KEY')) {
            $legacy_transients[] = ULTRACACHE_SETTINGS_KEY . '_dashboard_stats_snapshot_v2';
        }

        return array_values(array_unique($legacy_transients));
    }

    private static function get_cache_plugin_registry()
    {
        return array(
            'w3-total-cache' => array('label' => self::maybe_translate('W3 Total Cache'), 'aliases' => array('w3-total-cache'), 'pageCache' => true, 'objectCache' => true, 'markers' => array('W3 Total Cache', 'W3TC', 'w3-total-cache', 'w3tc_')),
            'wp-rocket' => array('label' => self::maybe_translate('WP Rocket'), 'aliases' => array('wp-rocket'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('WP Rocket', 'WP_ROCKET', 'rocket_clean_domain', 'wp-rocket')),
            'wp-super-cache' => array('label' => self::maybe_translate('WP Super Cache'), 'aliases' => array('wp-super-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('WP Super Cache', 'WPCACHEHOME', 'wp-cache-phase1', 'wp-super-cache')),
            'litespeed-cache' => array('label' => self::maybe_translate('LiteSpeed Cache'), 'aliases' => array('litespeed-cache'), 'pageCache' => true, 'objectCache' => true, 'markers' => array('LiteSpeed Cache', 'LSCWP', 'litespeed-cache', 'LiteSpeed_Cache')),
            'sg-cachepress' => array('label' => self::maybe_translate('SiteGround Speed Optimizer'), 'aliases' => array('sg-cachepress'), 'pageCache' => true, 'objectCache' => true, 'markers' => array('SiteGround Optimizer', 'Speed Optimizer', 'SG Optimizer', 'sg-cachepress', 'SiteGround_Optimizer')),
            'wp-fastest-cache' => array('label' => self::maybe_translate('WP Fastest Cache'), 'aliases' => array('wp-fastest-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('WP Fastest Cache', 'WpFastestCache', 'wp-fastest-cache')),
            'breeze' => array('label' => self::maybe_translate('Breeze'), 'aliases' => array('breeze'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Breeze', 'BREEZE', 'breeze-cache')),
            'cache-enabler' => array('label' => self::maybe_translate('Cache Enabler'), 'aliases' => array('cache-enabler'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Cache Enabler', 'cache-enabler')),
            'wp-optimize' => array('label' => self::maybe_translate('WP-Optimize'), 'aliases' => array('wp-optimize'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('WP-Optimize', 'WP_Optimize', 'wp-optimize')),
            'hummingbird-performance' => array('label' => self::maybe_translate('Hummingbird'), 'aliases' => array('hummingbird-performance'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Hummingbird', 'wphb', 'hummingbird-performance')),
            'comet-cache' => array('label' => self::maybe_translate('Comet Cache'), 'aliases' => array('comet-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Comet Cache', 'COMET_CACHE', 'comet-cache')),
            'powered-cache' => array('label' => self::maybe_translate('Powered Cache'), 'aliases' => array('powered-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Powered Cache', 'powered-cache')),
            'nitropack' => array('label' => self::maybe_translate('NitroPack'), 'aliases' => array('nitropack', 'nitropackio'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('NitroPack', 'nitropack')),
            'flying-press' => array('label' => self::maybe_translate('FlyingPress'), 'aliases' => array('flying-press', 'flyingpress'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('FlyingPress', 'flying-press', 'flyingpress')),
            'swift-performance-lite' => array('label' => self::maybe_translate('Swift Performance Lite'), 'aliases' => array('swift-performance-lite'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Swift Performance', 'swift-performance-lite')),
            'swift-performance' => array('label' => self::maybe_translate('Swift Performance'), 'aliases' => array('swift-performance'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Swift Performance', 'SWIFT_PERFORMANCE', 'swift-performance')),
            'speedycache' => array('label' => self::maybe_translate('SpeedyCache'), 'aliases' => array('speedycache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('SpeedyCache', 'speedycache')),
            'seraphinite-accelerator' => array('label' => self::maybe_translate('Seraphinite Accelerator'), 'aliases' => array('seraphinite-accelerator'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Seraphinite Accelerator', 'seraphinite-accelerator')),
            'tenweb-speed-optimizer' => array('label' => self::maybe_translate('10Web Booster'), 'aliases' => array('tenweb-speed-optimizer', '10web-booster'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('10Web Booster', 'TENWEB', 'tenweb-speed-optimizer')),
            'wp-cloudflare-page-cache' => array('label' => self::maybe_translate('Super Page Cache for Cloudflare'), 'aliases' => array('wp-cloudflare-page-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Super Page Cache', 'WP Cloudflare Super Page Cache', 'wp-cloudflare-page-cache')),
            'cachify' => array('label' => self::maybe_translate('Cachify'), 'aliases' => array('cachify'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Cachify', 'cachify')),
            'hyper-cache' => array('label' => self::maybe_translate('Hyper Cache'), 'aliases' => array('hyper-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Hyper Cache', 'hyper-cache')),
            'simple-cache' => array('label' => self::maybe_translate('Simple Cache'), 'aliases' => array('simple-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Simple Cache', 'simple-cache')),
            'atec-cache-apcu' => array('label' => self::maybe_translate('atec Cache APCu'), 'aliases' => array('atec-cache-apcu'), 'pageCache' => true, 'objectCache' => true, 'markers' => array('atec Cache APCu', 'atec-cache-apcu')),
            'ezcache' => array('label' => self::maybe_translate('ezCache'), 'aliases' => array('ezcache'), 'pageCache' => true, 'objectCache' => true, 'markers' => array('ezCache', 'ezcache')),
            'batcache' => array('label' => self::maybe_translate('Batcache'), 'aliases' => array('batcache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Batcache', 'batcache')),
            'vendi-cache' => array('label' => self::maybe_translate('Vendi Cache'), 'aliases' => array('vendi-cache'), 'pageCache' => true, 'objectCache' => false, 'markers' => array('Vendi Cache', 'vendi-cache')),

            'redis-cache' => array('label' => self::maybe_translate('Redis Object Cache'), 'aliases' => array('redis-cache'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('Redis Object Cache', 'Redis_Object_Cache', 'redis-cache', 'Rhubarb\\RedisCache')),
            'object-cache-pro' => array('label' => self::maybe_translate('Object Cache Pro'), 'aliases' => array('object-cache-pro'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('Object Cache Pro', 'objectcache.pro', 'ObjectCachePro')),
            'docket-cache' => array('label' => self::maybe_translate('Docket Cache'), 'aliases' => array('docket-cache'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('Docket Cache', 'DocketCache', 'docket-cache')),
            'sqlite-object-cache' => array('label' => self::maybe_translate('SQLite Object Cache'), 'aliases' => array('sqlite-object-cache'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('SQLite Object Cache', 'sqlite-object-cache')),
            'wp-redis' => array('label' => self::maybe_translate('WP Redis'), 'aliases' => array('wp-redis'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('WP Redis', 'wp-redis')),
            'object-cache-4-everyone' => array('label' => self::maybe_translate('Object Cache 4 everyone'), 'aliases' => array('object-cache-4-everyone'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('Object Cache 4 everyone', 'object-cache-4-everyone')),
            'memcached-redux' => array('label' => self::maybe_translate('Memcached Redux'), 'aliases' => array('memcached-redux'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('Memcached Redux', 'memcached-redux')),
            'memcached' => array('label' => self::maybe_translate('Memcached Object Cache'), 'aliases' => array('memcached'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('Memcached Object Cache', 'Memcached', 'Memcache', 'memcached', 'memcache')),
            'memcached-is-your-friend' => array('label' => self::maybe_translate('MemcacheD Is Your Friend'), 'aliases' => array('memcached-is-your-friend'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('MemcacheD Is Your Friend', 'memcached-is-your-friend')),
            'apcu-object-cache' => array('label' => self::maybe_translate('APCu Object Cache'), 'aliases' => array('apcu-object-cache', 'zapcu'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('APCu Object Cache', 'ZapCu', 'apcu-object-cache')),
            'eacobjectcache' => array('label' => self::maybe_translate('{eac}ObjectCache'), 'aliases' => array('eacobjectcache'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('{eac}ObjectCache', 'eacObjectCache', 'eacobjectcache')),
            'snapcache' => array('label' => self::maybe_translate('SnapCache'), 'aliases' => array('snapcache'), 'pageCache' => false, 'objectCache' => true, 'markers' => array('SnapCache', 'snapcache')),

            // Optimization-only plugins are intentionally omitted from Page/Object hard conflicts.
            // Hosting integrations are recognized for diagnostics/fingerprints but are not treated
            // as user-deactivatable hard conflicts by this registry.
            'kinsta-mu-plugins' => array('label' => self::maybe_translate('Kinsta MU Plugin'), 'aliases' => array('kinsta-mu-plugins', 'kinsta-mu-plugin'), 'pageCache' => false, 'objectCache' => false, 'infrastructureCache' => true, 'markers' => array('Kinsta MU Plugin', 'kinsta-mu-plugins')),
            'wpengine-common' => array('label' => self::maybe_translate('WP Engine MU Plugin'), 'aliases' => array('wpengine-common', 'wpengine'), 'pageCache' => false, 'objectCache' => false, 'infrastructureCache' => true, 'markers' => array('WP Engine', 'wpengine-common')),
            'pressable' => array('label' => self::maybe_translate('Pressable Cache Integration'), 'aliases' => array('pressable', 'pressable-mu-plugin'), 'pageCache' => false, 'objectCache' => false, 'infrastructureCache' => true, 'markers' => array('Pressable', 'Batcache')),
            'flywp' => array('label' => self::maybe_translate('FlyWP Helper'), 'aliases' => array('flywp'), 'pageCache' => false, 'objectCache' => false, 'infrastructureCache' => true, 'markers' => array('FlyWP', 'flywp')),
        );
    }


    private static function get_known_cache_plugin_signatures()
    {
        return self::get_cache_plugin_registry();
    }


    private static function is_ultracache_managed_cache_dropin($basename, $contents)
    {
        $basename = basename((string) $basename);
        $contents = (string) $contents;
        if ('' === $basename || '' === $contents) {
            return false;
        }

        return ultracache_is_owned_dropin_contents($basename, $contents);
    }


    private static function detect_cache_dropin_owner($contents, $basename = '')
    {
        $contents = (string) $contents;
        if ('' === $contents) {
            return 'Unknown';
        }

        if (self::is_ultracache_managed_cache_dropin($basename, $contents)) {
            return 'UltraCache';
        }

        foreach (self::get_cache_plugin_registry() as $signature) {
            $label = (string) ($signature['label'] ?? 'Unknown');
            $markers = isset($signature['markers']) && is_array($signature['markers']) ? $signature['markers'] : array();
            foreach ($markers as $marker) {
                if ('' !== (string) $marker && false !== stripos($contents, (string) $marker)) {
                    return $label;
                }
            }
        }

        return 'Unknown';
    }


    private static function get_cache_dropin_conflict_status()
    {
        $dropins = array();
        $detected = false;
        $targets = array(
            'advanced-cache.php' => self::maybe_translate('Page cache drop-in'),
            'object-cache.php' => self::maybe_translate('Object cache drop-in'),
        );

        foreach ($targets as $basename => $label) {
            $path = ultracache_dropin_path($basename);
            $exists = ultracache_dropin_exists($basename);
            $read = $exists ? ultracache_read_dropin($basename) : false;
            $contents = is_string($read) ? $read : '';
            $managed = $exists && self::is_ultracache_managed_cache_dropin($basename, $contents);
            $owner = $exists ? self::detect_cache_dropin_owner($contents, $basename) : '';
            $is_conflict = $exists && !$managed;

            if ($is_conflict) {
                $detected = true;
            }

            $dropins[] = array(
                'file' => $basename,
                'label' => (string) $label,
                'path' => $path,
                'exists' => (bool) $exists,
                'managed' => (bool) $managed,
                'owner' => $exists ? $owner : '',
                'removable' => (bool) $is_conflict,
                'size' => $exists ? ultracache_dropin_filesize($basename) : 0,
                'modified' => $exists ? ultracache_dropin_filemtime($basename) : 0,
            );
        }

        return array(
            'detected' => (bool) $detected,
            'dropins' => $dropins,
            'message' => $detected ? self::maybe_translate('Conflicting WordPress cache drop-ins detected.') : '',
        );
    }


    private static function match_cache_plugin_registry_entry($plugin_file)
    {
        $plugin_file = wp_normalize_path((string) $plugin_file);
        if ('' === $plugin_file) {
            return array();
        }

        $trimmed = trim($plugin_file, '/');
        $parts = array_values(array_filter(explode('/', $trimmed), 'strlen'));
        $basename = strtolower((string) pathinfo(basename($trimmed), PATHINFO_FILENAME));
        $parent = count($parts) > 1 ? strtolower((string) $parts[count($parts) - 2]) : '';
        $first = !empty($parts) ? strtolower((string) $parts[0]) : '';
        $identities = array_values(array_unique(array_filter(array($first, $parent, $basename))));

        foreach (self::get_cache_plugin_registry() as $slug => $entry) {
            $aliases = isset($entry['aliases']) && is_array($entry['aliases']) ? $entry['aliases'] : array();
            $aliases[] = $slug;
            $aliases = array_values(array_unique(array_filter(array_map(static function ($value) {
                return strtolower(trim((string) $value));
            }, $aliases))));

            if (array_intersect($identities, $aliases)) {
                $entry['slug'] = (string) $slug;
                return $entry;
            }
        }

        return array();
    }


    private static function get_active_cache_implementations()
    {
        $active = array();
        $site_plugins = get_option('active_plugins', array());
        if (is_array($site_plugins)) {
            foreach ($site_plugins as $plugin_file) {
                $active[] = array('file' => (string) $plugin_file, 'source' => 'site');
            }
        }

        if (is_multisite()) {
            $network_plugins = get_site_option('active_sitewide_plugins', array());
            if (is_array($network_plugins)) {
                foreach (array_keys($network_plugins) as $plugin_file) {
                    $active[] = array('file' => (string) $plugin_file, 'source' => 'network');
                }
            }
        }

        if (!function_exists('get_mu_plugins')) {
            $plugin_api = defined('ABSPATH') ? ABSPATH . 'wp-admin/includes/plugin.php' : '';
            if ('' !== $plugin_api && file_exists($plugin_api)) {
                require_once $plugin_api;
            }
        }
        if (function_exists('get_mu_plugins')) {
            $mu_plugins = get_mu_plugins();
            if (is_array($mu_plugins)) {
                foreach (array_keys($mu_plugins) as $plugin_file) {
                    $active[] = array('file' => (string) $plugin_file, 'source' => 'mu');
                }
            }
        }

        $items = array();
        foreach ($active as $active_plugin) {
            $plugin_file = (string) ($active_plugin['file'] ?? '');
            $entry = self::match_cache_plugin_registry_entry($plugin_file);
            if (empty($entry['slug']) || 'ultracache' === $entry['slug']) {
                continue;
            }

            $slug = (string) $entry['slug'];
            if (isset($items[$slug])) {
                $sources = isset($items[$slug]['sources']) && is_array($items[$slug]['sources']) ? $items[$slug]['sources'] : array();
                $source = (string) ($active_plugin['source'] ?? 'site');
                if ('' !== $source && !in_array($source, $sources, true)) {
                    $sources[] = $source;
                }
                $items[$slug]['sources'] = $sources;
                continue;
            }

            $items[$slug] = array(
                'slug' => $slug,
                'name' => (string) ($entry['label'] ?? $slug),
                'pluginFile' => $plugin_file,
                'sources' => array((string) ($active_plugin['source'] ?? 'site')),
                'pageCache' => !empty($entry['pageCache']),
                'objectCache' => !empty($entry['objectCache']),
                'infrastructureCache' => !empty($entry['infrastructureCache']),
            );
        }

        return array_values($items);
    }


    private static function get_active_cache_plugin_conflict_status()
    {
        $items = array_values(array_filter(self::get_active_cache_implementations(), static function ($item) {
            return !empty($item['pageCache']) || !empty($item['objectCache']);
        }));

        return array(
            'detected' => !empty($items),
            'items' => $items,
            'message' => !empty($items) ? self::maybe_translate('Another active Page Cache or Object Cache implementation was detected.') : '',
        );
    }


    public static function get_cache_conflict_preflight_status($page_cache_requested = true, $object_cache_requested = false)
    {
        $page_cache_requested = (bool) $page_cache_requested;
        $object_cache_requested = (bool) $object_cache_requested;
        $conflicts = array();

        // Supported features alone do not establish a collision with a
        // WordPress drop-in. Keep actual foreign files protected while allowing
        // independent caches beside plugins that do not occupy that resource.
        $foreign_page_dropin = false;
        $object_owner = '';
        if ($page_cache_requested || $object_cache_requested) {
            foreach (self::get_cache_dropin_conflict_status()['dropins'] as $dropin) {
                if (empty($dropin['exists']) || !empty($dropin['managed'])) { continue; }
                if ('advanced-cache.php' === $dropin['file']) { $foreign_page_dropin = true; }
                if ('object-cache.php' === $dropin['file']) { $object_owner = (string) $dropin['owner']; }
            }
        }
        foreach (self::get_active_cache_implementations() as $item) {
            $page_conflict = $page_cache_requested && $foreign_page_dropin && !empty($item['pageCache']);
            $object_conflict = $object_cache_requested && !empty($item['objectCache'])
                && '' !== $object_owner && $object_owner === (string) ($item['name'] ?? '');
            if (!$page_conflict && !$object_conflict) {
                continue;
            }

            $item['pageConflict'] = $page_conflict;
            $item['objectConflict'] = $object_conflict;
            $conflicts[] = $item;
        }

        $parts = array();
        foreach ($conflicts as $item) {
            $capabilities = array();
            if (!empty($item['pageConflict'])) {
                $capabilities[] = self::maybe_translate('Page Cache');
            }
            if (!empty($item['objectConflict'])) {
                $capabilities[] = self::maybe_translate('Object Cache');
            }
            $parts[] = (string) ($item['name'] ?? $item['slug'] ?? 'Unknown') . ' (' . implode(' + ', $capabilities) . ')';
        }

        $message = '';
        if (!empty($parts)) {
            $message = self::maybe_translate('Another active cache implementation conflicts with the requested UltraCache cache layer: ')
                . implode(', ', $parts)
                . '. '
                . self::maybe_translate('Turn off the affected cache layer in that plugin before enabling UltraCache for the same layer.');
            if ($object_cache_requested) {
                $message .= ' ' . self::maybe_translate('If you want to keep an existing Object Cache plugin, choose “Do not manage Object Cache with UltraCache”.');
            }
        }

        return array(
            'success' => true,
            'blocked' => !empty($conflicts),
            'diagnostics' => array('legacyCacheConflicts' => self::get_legacy_cache_conflict_status()),
            'pageCacheRequested' => $page_cache_requested,
            'objectCacheRequested' => $object_cache_requested,
            'conflicts' => $conflicts,
            'message' => $message,
        );
    }


    private static function remove_foreign_cache_dropin_for_takeover($basename)
    {
        $basename = basename((string) $basename);
        if (!in_array($basename, array('advanced-cache.php', 'object-cache.php'), true)) {
            return new WP_Error('ultracache_cache_dropin_invalid', self::maybe_translate('UltraCache received an invalid cache drop-in takeover target.'));
        }
        if (!ultracache_dropin_exists($basename)) {
            return true;
        }

        $read = ultracache_read_dropin($basename);
        $contents = is_string($read) ? $read : '';
        if (self::is_ultracache_managed_cache_dropin($basename, $contents)) {
            return true;
        }

        if (!ultracache_delete_dropin($basename)) {
            return new WP_Error(
                'ultracache_cache_dropin_remove_failed',
                sprintf(
                    /* translators: %s: WordPress cache drop-in file name. */
                    self::maybe_translate('UltraCache could not remove the inactive cache helper %s. Check wp-content permissions and retry.'),
                    $basename
                )
            );
        }

        if (ultracache_dropin_exists($basename)) {
            return new WP_Error(
                'ultracache_cache_dropin_remove_verification_failed',
                sprintf(
                    /* translators: %s: WordPress cache drop-in file name. */
                    self::maybe_translate('UltraCache removed %s but could not verify that the file is gone. Check wp-content permissions and retry.'),
                    $basename
                )
            );
        }

        return true;
    }


    private static function preflight_cache_takeover($page_cache_requested, $object_cache_requested)
    {
        $status = self::get_cache_conflict_preflight_status($page_cache_requested, $object_cache_requested);
        if (!empty($status['blocked'])) {
            return new WP_Error(
                'ultracache_active_cache_plugin_conflict',
                (string) ($status['message'] ?? self::maybe_translate('Another active cache plugin must be deactivated before UltraCache can take over the selected cache layer.')),
                array('conflicts' => $status['conflicts'] ?? array())
            );
        }

        if ($page_cache_requested && method_exists(static::class, 'validate_wp_cache_takeover_preflight')) {
            $wp_cache_preflight = self::validate_wp_cache_takeover_preflight();
            if (is_wp_error($wp_cache_preflight)) {
                return $wp_cache_preflight;
            }
        }

        if ($page_cache_requested) {
            $cleanup = self::remove_foreign_cache_dropin_for_takeover('advanced-cache.php');
            if (is_wp_error($cleanup)) {
                return $cleanup;
            }
        }

        // Object cache takeover is deferred to its verified atomic publisher.
        // Preflight must not remove the previous file before a replacement exists.

        return true;
    }


    private static function get_legacy_cache_conflict_status()
    {
        $option_names = array(
            'purge_varnish_action',
            'purge_varnish_expire',
            'varnish_bantype',
            'varnish_control_key',
            'varnish_control_terminal',
            'varnish_socket_timeout',
            'varnish_version',
            'vhp_varnish_debug',
            'w3x_varnish_cli_secret',
            'w3x_varnish_cli_timeout_ms',
            'w3x_varnish_http_servers',
            'w3tc_state',
        );

        $found_options = array();
        foreach ($option_names as $option_name) {
            if (false !== get_option($option_name, false)) {
                $found_options[] = $option_name;
            }
        }

        $found_plugins = array();
        foreach (array('w3-total-cache', 'w3tc-varnish-cli-helper') as $plugin_dir) {
            if (function_exists('ultracache_plugin_main_file') && '' !== ultracache_plugin_main_file($plugin_dir)) {
                $found_plugins[] = $plugin_dir;
            }
        }

        $dropin_conflicts = self::get_cache_dropin_conflict_status();
        $active_cache_plugins = self::get_active_cache_plugin_conflict_status();

        // Plugin inventory describes available integrations, not proof of a
        // collision. Actual foreign drop-ins remain visible at their file boundary.
        $detected = !empty($dropin_conflicts['detected']);

        return array(
            'detected' => (bool) $detected,
            'options'  => $found_options,
            'plugins'  => $found_plugins,
            'dropins'  => isset($dropin_conflicts['dropins']) && is_array($dropin_conflicts['dropins']) ? $dropin_conflicts['dropins'] : array(),
            'dropinConflictsDetected' => !empty($dropin_conflicts['detected']),
            'activeCachePlugins' => isset($active_cache_plugins['items']) && is_array($active_cache_plugins['items']) ? $active_cache_plugins['items'] : array(),
            'activeCachePluginsDetected' => !empty($active_cache_plugins['detected']),
            'message'  => $detected ? self::maybe_translate('WordPress cache drop-ins from another implementation are present. Review their owners before replacing the affected cache layer.') : '',
        );
    }



    public static function cleanup_legacy_dropin_backup_directory()
    {
        if (!current_user_can('manage_options') || !defined('ULTRACACHE_CACHE_DIR') || !function_exists('ultracache_safe_rmdir')) {
            return false;
        }

        $backup_root = trailingslashit(ULTRACACHE_CACHE_DIR) . 'backups/';
        $backup_dir = trailingslashit($backup_root) . 'dropins/';
        if (!is_dir($backup_dir)) {
            return true;
        }

        $removed = ultracache_safe_rmdir($backup_dir, 'cleanup legacy drop-in backups');

        if ($removed && function_exists('ultracache_safe_rmdir_empty')) {
            ultracache_safe_rmdir_empty($backup_root, 'cleanup empty legacy drop-in backup root');
        }

        return (bool) $removed;
    }



    public static function remove_conflicting_cache_dropins()
    {
        if (!current_user_can('manage_options') || !current_user_can('activate_plugins')) {
            return array(
                'success' => false,
                'message' => self::maybe_translate('Removing conflicting cache drop-ins requires manage_options and activate_plugins permissions.'),
                'removed' => array(),
                'failed' => array(),
            );
        }

        if (!ultracache_get_wp_filesystem() || '' === ultracache_wordpress_content_dir()) {
            return array(
                'success' => false,
                'message' => self::maybe_translate('The WordPress filesystem is unavailable for cache drop-in management.'),
                'removed' => array(),
                'failed' => array(),
            );
        }

        self::cleanup_legacy_dropin_backup_directory();

        $status = self::get_cache_dropin_conflict_status();
        $dropins = isset($status['dropins']) && is_array($status['dropins']) ? $status['dropins'] : array();
        $removed = array();
        $failed = array();

        foreach ($dropins as $dropin) {
            if (empty($dropin['removable']) || empty($dropin['file'])) {
                continue;
            }

            $basename = basename((string) $dropin['file']);
            if (!in_array($basename, array('advanced-cache.php', 'object-cache.php'), true)) {
                continue;
            }

            if (!ultracache_dropin_exists($basename)) {
                continue;
            }

            $read = ultracache_read_dropin($basename);
            $contents = is_string($read) ? $read : '';
            if (self::is_ultracache_managed_cache_dropin($basename, $contents)) {
                $failed[] = array(
                    'file' => $basename,
                    'owner' => 'UltraCache',
                    'message' => self::maybe_translate('Skipped UltraCache-managed drop-in.'),
                );
                continue;
            }

            $owner = self::detect_cache_dropin_owner($contents, $basename);
            if (!ultracache_delete_dropin($basename)) {
                $failed[] = array(
                    'file' => $basename,
                    'owner' => $owner,
                    'message' => self::maybe_translate('Could not remove drop-in.'),
                );
                continue;
            }

            $removed[] = array(
                'file' => $basename,
                'owner' => $owner,
            );
        }

        $success = empty($failed);
        if (empty($removed) && empty($failed)) {
            $message = self::maybe_translate('No conflicting cache helpers were found.');
        } elseif ($success) {
            $message = self::maybe_translate_sprintf('Removed %d conflicting cache helper(s).', count($removed));
        } else {
            $message = self::maybe_translate_sprintf('Removed %d cache helper(s); %d failed.', count($removed), count($failed));
        }

        return array(
            'success' => (bool) $success,
            'message' => $message,
            'removed' => $removed,
            'failed' => $failed,
            'diagnostics' => self::get_dashboard_diagnostics(),
        );
    }


}
