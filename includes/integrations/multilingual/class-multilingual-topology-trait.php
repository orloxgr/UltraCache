<?php
/**
 * Provider-neutral multilingual public URL-topology reconciliation.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Multilingual_Topology_Trait
{
    /**
     * Mark one request for a late provider-neutral topology comparison.
     *
     * @param string $source Observation source.
     * @return void
     */
    public static function mark_multilingual_topology_reconciliation_pending($source = 'runtime')
    {
        self::$multilingual_topology_reconciliation_pending = true;
        $source = sanitize_key((string) $source);
        self::$multilingual_topology_reconciliation_source = '' !== $source ? $source : 'runtime';
    }

    /**
     * WPML public action adapter.
     *
     * @param mixed $old_active_languages WPML action payload.
     * @return void
     */
    public static function mark_wpml_topology_reconciliation_pending($old_active_languages = null)
    {
        unset($old_active_languages);
        self::mark_multilingual_topology_reconciliation_pending('wpml-active-languages');
        self::invalidate_multilingual_cache('wpml-active-languages');
    }

    /**
     * TranslatePress trp_settings option-update adapter.
     *
     * The TranslatePress settings component can retain its pre-save in-memory
     * value for the rest of the writer request. We therefore mark the request
     * and compare late, while the next-request wp_loaded observation refreshes
     * URL discovery and invalidates cache if the public topology changed.
     *
     * @param mixed  $old_value Previous option value.
     * @param mixed  $value     New option value.
     * @param string $option    Option name.
     * @return void
     */
    public static function mark_translatepress_topology_reconciliation_pending($old_value = null, $value = null, $option = 'trp_settings')
    {
        unset($old_value, $value, $option);
        self::mark_multilingual_topology_reconciliation_pending('translatepress-settings');
    }

    /**
     * Compare persisted topology once normal WordPress bootstrap is ready.
     *
     * @return void
     */
    public static function maybe_reconcile_multilingual_topology_on_wp_loaded()
    {
        if (
            function_exists('ultracache_multilingual_get_provider')
            && 'wpml' === ultracache_multilingual_get_provider()
            && (!function_exists('did_action') || did_action('wp') < 1)
        ) {
            return;
        }

        if (function_exists('ultracache_multilingual_reconcile_warm_policy_repository')) {
            ultracache_multilingual_reconcile_warm_policy_repository();
        }
        self::maybe_reconcile_multilingual_topology('wp-loaded');
    }

    /**
     * Reconcile WPML only after its documented active-language lifecycle point.
     *
     * @return void
     */
    public static function maybe_reconcile_multilingual_topology_on_wp()
    {
        if (!function_exists('ultracache_multilingual_get_provider') || 'wpml' !== ultracache_multilingual_get_provider()) {
            return;
        }

        if (function_exists('ultracache_multilingual_reconcile_warm_policy_repository')) {
            ultracache_multilingual_reconcile_warm_policy_repository();
        }
        self::maybe_reconcile_multilingual_topology('wp');
    }

    /**
     * Compare again late on requests that can mutate multilingual topology.
     *
     * @return void
     */
    public static function maybe_reconcile_multilingual_topology_on_shutdown()
    {
        // Bootstrap already observes topology; only real mutations need a late comparison.
        if (self::$multilingual_topology_reconciliation_running || !self::$multilingual_topology_reconciliation_pending) {
            return;
        }

        if (
            function_exists('ultracache_multilingual_get_provider')
            && 'wpml' === ultracache_multilingual_get_provider()
            && (!function_exists('did_action') || did_action('wp') < 1)
        ) {
            return;
        }

        if (function_exists('ultracache_multilingual_reconcile_warm_policy_repository')) {
            ultracache_multilingual_reconcile_warm_policy_repository();
        }

        $source = '' !== self::$multilingual_topology_reconciliation_source
            ? self::$multilingual_topology_reconciliation_source
            : 'late-runtime';
        self::reconcile_multilingual_topology_snapshot($source, false);
    }

    /**
     * Observe, stage, invalidate, and apply one provider-qualified topology.
     *
     * First generic observation is always a no-purge baseline. This is the
     * migration boundary from ultracache_wpml_topology_v1 and intentionally does
     * not delete or reinterpret the legacy state. Later real topology changes
     * keep the last applied fingerprint until the canonical cache mutation
     * boundary completes, so interrupted work remains retryable.
     *
     * @param string $source Observation source.
     * @return bool
     */
    public static function maybe_reconcile_multilingual_topology($source = 'runtime')
    {
        return self::reconcile_multilingual_topology_snapshot($source);
    }

    private static function read_multilingual_topology_option($key)
    {
        global $wpdb;
        if (is_object($wpdb) && isset($wpdb->options) && method_exists($wpdb, 'get_var')) {
            $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key));
            if (!empty($wpdb->last_error)) { return false; }
            $value = is_string($raw) ? maybe_unserialize($raw) : array();
            return is_array($value) ? $value : array();
        }
        $value = get_option($key, array());
        return is_array($value) ? $value : array();
    }

    private static function write_multilingual_topology_option_verified($key, array $state)
    {
        update_option($key, $state, false);
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($key, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
        return self::read_multilingual_topology_option($key) === $state;
    }

    private static function reconcile_multilingual_topology_snapshot($source = 'runtime', $initialize_baseline = true)
    {
        if (self::$multilingual_topology_reconciliation_running
            || !function_exists('ultracache_multilingual_get_topology_snapshot')
        ) {
            return false;
        }

        $snapshot = ultracache_multilingual_get_topology_snapshot();
        if (!is_array($snapshot) || empty($snapshot['ready']) || empty($snapshot['fingerprint'])) {
            return false;
        }

        self::$multilingual_topology_reconciliation_running = true;
        try {
            $option_key = function_exists('ultracache_multilingual_topology_option_key')
                ? ultracache_multilingual_topology_option_key()
                : 'ultracache_multilingual_topology_v1';
            $stored = self::read_multilingual_topology_option($option_key);
            if (!is_array($stored)) { return false; }

            $fingerprint = (string) $snapshot['fingerprint'];
            $observed_fingerprint = (string) ($stored['observedFingerprint'] ?? '');
            $applied_fingerprint = (string) ($stored['appliedFingerprint'] ?? '');
            $now = time();
            $source = sanitize_key((string) $source);
            if ('' === $source) {
                $source = 'runtime';
            }

            if ('' === $observed_fingerprint && '' === $applied_fingerprint) {
                // Bootstrap creates the baseline. A late comparison must not
                // reinstall state removed by Delete everything in another request.
                if (!$initialize_baseline) { return false; }
                $legacy_wpml_state = get_option('ultracache_wpml_topology_v1', array());
                $migration_source = is_array($legacy_wpml_state) && !empty($legacy_wpml_state)
                    ? 'wpml-v1-baseline'
                    : 'baseline';

                $baseline = array(
                    'schemaVersion'       => 1,
                    'observedFingerprint' => $fingerprint,
                    'observedSnapshot'    => $snapshot,
                    'appliedFingerprint'  => $fingerprint,
                    'appliedSnapshot'     => $snapshot,
                    'observedAt'          => $now,
                    'appliedAt'           => $now,
                    'lastChangeAt'        => 0,
                    'lastChangeSource'    => $migration_source,
                );
                if (!self::write_multilingual_topology_option_verified($option_key, $baseline)) { return false; }
                self::$multilingual_topology_reconciliation_pending = false;
                self::$multilingual_topology_reconciliation_source = '';
                return true;
            }

            if (
                '' !== $observed_fingerprint
                && hash_equals($observed_fingerprint, $fingerprint)
                && '' !== $applied_fingerprint
                && hash_equals($applied_fingerprint, $fingerprint)
            ) {
                self::$multilingual_topology_reconciliation_pending = false;
                self::$multilingual_topology_reconciliation_source = '';
                return true;
            }

            if ('' !== $applied_fingerprint && hash_equals($applied_fingerprint, $fingerprint)) {
                $stored['schemaVersion'] = 1;
                $stored['observedFingerprint'] = $fingerprint;
                $stored['observedSnapshot'] = $snapshot;
                $stored['observedAt'] = $now;
                if (!self::write_multilingual_topology_option_verified($option_key, $stored)) { return false; }
                self::$multilingual_topology_reconciliation_pending = false;
                self::$multilingual_topology_reconciliation_source = '';
                return true;
            }

            $staged = $stored;
            $staged['schemaVersion'] = 1;
            $staged['observedFingerprint'] = $fingerprint;
            $staged['observedSnapshot'] = $snapshot;
            $staged['observedAt'] = $now;
            $staged['lastChangeAt'] = $now;
            $staged['lastChangeSource'] = $source;
            if (!isset($staged['appliedFingerprint'])) {
                $staged['appliedFingerprint'] = $applied_fingerprint;
            }
            if (!self::write_multilingual_topology_option_verified($option_key, $staged)) { return false; }

            $engine = method_exists(static::class, 'get_engine_instance') ? self::get_engine_instance() : null;
            if (!$engine || !method_exists($engine, 'purge_all')) {
                return false;
            }

            $previous_applied_snapshot = isset($stored['appliedSnapshot']) && is_array($stored['appliedSnapshot'])
                ? $stored['appliedSnapshot']
                : array();
            $needs_page_cache_bootstrap_sync = function_exists('ultracache_multilingual_topology_requires_page_cache_bootstrap_sync')
                ? ultracache_multilingual_topology_requires_page_cache_bootstrap_sync($previous_applied_snapshot, $snapshot)
                : true;

            $previous_suppression = self::$suppress_after_purge_warm;
            self::$suppress_after_purge_warm = true;
            try {
                $purged = $engine->purge_all(array(
                    'reason'   => 'multilingual_topology_change',
                    'source'   => 'multilingual-topology',
                    'provider' => sanitize_key((string) ($snapshot['provider'] ?? 'none')),
                ));
                if (!$purged) {
                    return false;
                }

                if ($needs_page_cache_bootstrap_sync) {
                    $settings = self::get_dashboard_settings();
                    $page_cache_enabled = !empty($settings['pageCacheEnabled']);
                    $page_cache_sync = self::sync_page_cache_bootstrap($page_cache_enabled, false);
                    if (function_exists('is_wp_error') && is_wp_error($page_cache_sync)) {
                        return false;
                    }
                    if (false === $page_cache_sync) {
                        return false;
                    }
                }

                if (defined('ULTRACACHE_CRAWL_SCOPE_SUMMARY_KEY')) {
                    delete_option(ULTRACACHE_CRAWL_SCOPE_SUMMARY_KEY);
                } else {
                    delete_option('ultracache_crawl_scope_summary');
                }
            } finally {
                self::$suppress_after_purge_warm = $previous_suppression;
            }

            $applied = $staged;
            $applied['appliedFingerprint'] = $fingerprint;
            $applied['appliedSnapshot'] = $snapshot;
            $applied['appliedAt'] = time();
            if (!self::write_multilingual_topology_option_verified($option_key, $applied)) { return false; }

            self::$multilingual_topology_reconciliation_pending = false;
            self::$multilingual_topology_reconciliation_source = '';

            if (!$previous_suppression && method_exists(static::class, 'maybe_start_cron_warmup_after_purge')) {
                self::maybe_start_cron_warmup_after_purge('manual_purge', false);
            }

            return true;
        } finally {
            self::$multilingual_topology_reconciliation_running = false;
        }
    }
}
