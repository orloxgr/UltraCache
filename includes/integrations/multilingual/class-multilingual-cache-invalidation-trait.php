<?php
/** Retire cached HTML when a multilingual configuration actually changes. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_WP_Multilingual_Cache_Invalidation_Trait
{
    private static $multilingual_cache_invalidation_running = false;

    private static function record_multilingual_invalidation_error($code, $message, $source)
    {
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('multilingual', $code, $message, array('stage' => 'cache-invalidation', 'source_identity' => $source));
            }
        } catch (Throwable $error) { unset($error); }
    }

    /** A failed external purge is reported, without canceling independent local caching. */
    public static function record_multilingual_topology_backend_result($provider, array $result)
    {
        if (!self::$multilingual_cache_invalidation_running || !empty($result['success']) || !empty($result['skipped'])) { return; }
        self::record_multilingual_invalidation_error('backend_purge_failed',
            sprintf('Multilingual configuration changed, but %s cache invalidation failed: %s', $provider, $result['message'] ?? $result['reason'] ?? 'No successful purge was reported.'), $provider);
    }

    /** The committed setting change invalidates cache; it creates no publication approval state. */
    public static function invalidate_multilingual_cache($source)
    {
        self::mark_multilingual_topology_reconciliation_pending($source);
        if (self::$multilingual_cache_invalidation_running) { return; }
        self::$multilingual_cache_invalidation_running = true;
        $previous = self::$suppress_after_purge_warm;
        self::$suppress_after_purge_warm = true;
        try {
            $engine = self::get_engine_instance();
            if (!$engine || !$engine->purge_all(array('reason' => 'multilingual_topology_change', 'source' => sanitize_key($source)))) {
                self::record_multilingual_invalidation_error('cache_purge_failed', 'Multilingual configuration changed, but the local cache purge did not complete.', $source);
            }
        } catch (Throwable $error) {
            self::record_multilingual_invalidation_error('cache_purge_failed', $error->getMessage(), $source);
        } finally {
            self::$suppress_after_purge_warm = $previous;
            self::$multilingual_cache_invalidation_running = false;
        }
    }

    public static function invalidate_wpml_settings_cache($old_value, $value)
    {
        $keys = array('default_language', 'language_negotiation_type', 'language_domains', 'urls', 'hidden_languages', 'active_languages');
        $old = array(); $new = array();
        foreach ($keys as $key) { $old[$key] = $old_value[$key] ?? null; $new[$key] = $value[$key] ?? null; }
        if ($old != $new) { self::invalidate_multilingual_cache('wpml-settings'); }
    }

    public static function invalidate_polylang_settings_cache($old_value, $value)
    {
        $keys = array('default_lang', 'force_lang', 'hide_default', 'rewrite', 'redirect_lang', 'browser', 'domains', 'post_types', 'taxonomies');
        $old = array(); $new = array();
        foreach ($keys as $key) { $old[$key] = $old_value[$key] ?? null; $new[$key] = $value[$key] ?? null; }
        if ($old != $new) { self::invalidate_multilingual_cache('polylang-settings'); }
    }

    public static function invalidate_deleted_polylang_language_cache($term_id, $tt_id, $taxonomy)
    {
        if ('language' === $taxonomy && ultracache_polylang_is_active()) { self::invalidate_polylang_languages_cache(); }
    }

    public static function invalidate_polylang_languages_cache()
    {
        self::invalidate_multilingual_cache('polylang-languages');
    }

    public static function invalidate_multilingual_plugins_cache($old_value, $value)
    {
        foreach (array(
            defined('WPML_PLUGIN_BASENAME') ? WPML_PLUGIN_BASENAME : 'sitepress-multilingual-cms/sitepress.php',
            defined('TRP_PLUGIN_BASE') ? TRP_PLUGIN_BASE : 'translatepress-multilingual/index.php',
            'polylang/polylang.php', 'polylang-pro/polylang.php',
        ) as $plugin) {
            if (in_array($plugin, (array) $old_value, true) !== in_array($plugin, (array) $value, true)) {
                self::invalidate_multilingual_cache('multilingual-plugins'); return;
            }
        }
    }

    public static function invalidate_network_multilingual_plugins_cache($option, $value, $old_value)
    {
        unset($option);
        self::invalidate_multilingual_plugins_cache(array_keys((array) $old_value), array_keys((array) $value));
    }

    public static function invalidate_wpml_activation_cache($old_value, $value)
    {
        if ((bool) $old_value !== (bool) $value) { self::invalidate_multilingual_cache('wpml-activation'); }
    }

    public static function invalidate_added_multilingual_option_cache($option, $value)
    {
        if ('icl_sitepress_settings' === $option) { self::invalidate_wpml_settings_cache(array(), $value); }
        elseif ('polylang' === $option) { self::invalidate_polylang_settings_cache(array(), $value); }
        elseif ('active_plugins' === $option) { self::invalidate_multilingual_plugins_cache(array(), $value); }
        elseif ('_wpml_inactive' === $option) { self::invalidate_wpml_activation_cache(false, $value); }
    }

    public static function invalidate_added_network_multilingual_plugins_cache($option, $value)
    {
        self::invalidate_network_multilingual_plugins_cache($option, $value, array());
    }

    public static function invalidate_deleted_multilingual_option_cache($option)
    {
        if (in_array($option, array('icl_sitepress_settings', 'polylang', '_wpml_inactive', 'active_plugins', 'active_sitewide_plugins'), true)) {
            self::invalidate_multilingual_cache('multilingual-option-deleted');
        }
    }
}
