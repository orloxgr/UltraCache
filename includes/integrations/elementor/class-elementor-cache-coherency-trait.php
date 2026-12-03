<?php
/**
 * Elementor generated-file and element-output cache coherency integration.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Elementor_Cache_Coherency_Trait
{
    /** Register or detach this component's listeners as an actual lifecycle action. */
    private static function set_elementor_cache_invalidation_hooks($instance, $enabled)
    {
        if (!$instance) { return; }
        foreach (array(
            'elementor/core/files/clear_cache' => array('handle_elementor_files_cache_clear', PHP_INT_MAX),
            'ultracache_retry_elementor_purge' => array('retry_elementor_cache_invalidation', 10),
            'wp_loaded' => array('maybe_schedule_elementor_cache_invalidation_retry', 61),
        ) as $hook => $listener) {
            if ($enabled) { add_action($hook, array($instance, $listener[0]), $listener[1]); }
            else { remove_action($hook, array($instance, $listener[0]), $listener[1]); }
        }
    }

    /** @internal Also used by standalone uninstall when the main class is loaded. */
    public static function stop_elementor_cache_invalidation_callbacks()
    {
        self::set_elementor_cache_invalidation_hooks(self::$instance, false);
        if (self::$instance) {
            remove_action('shutdown', array(self::$instance, 'flush_after_elementor_files_cache_clear'), PHP_INT_MAX);
        }
        self::$elementor_files_cache_clear_pending = false;
        self::$elementor_files_cache_clear_persisted = false;
        self::$elementor_files_cache_clear_shutdown_registered = false;
        return true;
    }

    /** @var bool Elementor cleared generated public files during this request. */
    private static $elementor_files_cache_clear_pending = false;

    /** @var bool The latest request-local clear has a durable pending record. */
    private static $elementor_files_cache_clear_persisted = false;

    /** @var bool Shutdown reconciliation callback registered for this request. */
    private static $elementor_files_cache_clear_shutdown_registered = false;

    /** @var bool The current Elementor clear was initiated by UltraCache Flush All. */
    private static $elementor_cache_clear_owned_by_ultracache = false;

    /** @var array<string,mixed>|null Request-local Elementor Flush All result. */
    private static $elementor_flush_all_result = null;

    /**
     * Resolve the active Elementor files manager without changing Elementor state.
     *
     * @return object|null
     */
    private static function get_elementor_files_manager()
    {
        if (!class_exists('Elementor\\Plugin') || !method_exists('Elementor\\Plugin', 'instance')) {
            return null;
        }

        try {
            $plugin = \Elementor\Plugin::instance();
        } catch (Throwable $throwable) {
            return null;
        }

        if (!is_object($plugin) || !isset($plugin->files_manager) || !is_object($plugin->files_manager)) {
            return null;
        }

        return method_exists($plugin->files_manager, 'clear_cache') ? $plugin->files_manager : null;
    }

    /**
     * Report whether the active Elementor installation exposes its native cache
     * clear manager.
     *
     * @return array<string,mixed>
     */
    public static function get_elementor_cache_status()
    {
        $detected = defined('ELEMENTOR_VERSION') || class_exists('Elementor\\Plugin');
        $files_manager = $detected ? self::get_elementor_files_manager() : null;
        $flushable = is_object($files_manager);
        $post_css_class = 'Elementor\\Core\\Files\\CSS\\Post';
        $page_css_warm_supported = $detected
            && class_exists($post_css_class)
            && method_exists($post_css_class, 'create');

        return array(
            'label' => __('Elementor Cache', 'ultracache'),
            'detected' => (bool) $detected,
            'flushable' => (bool) $flushable,
            'enabled' => (bool) $detected,
            'method' => $flushable ? 'Elementor\\Plugin::instance()->files_manager->clear_cache' : 'unavailable',
            'pageCssWarmSupported' => (bool) $page_css_warm_supported,
            'pageCssWarmMethod' => $page_css_warm_supported
                ? 'Elementor\\Core\\Files\\CSS\\Post::create($post_id)->update'
                : 'unavailable',
            'message' => $flushable
                ? ($page_css_warm_supported
                    ? __('Elementor native cache clear and per-page generated CSS warm reconciliation are available.', 'ultracache')
                    : __('Elementor native generated-files and element-output cache clear is available, but per-page generated CSS warm reconciliation is unavailable.', 'ultracache'))
                : ($detected
                    ? __('Elementor is active, but its native cache clear manager is unavailable in this request.', 'ultracache')
                    : __('Elementor was not detected.', 'ultracache')),
        );
    }

    /**
     * Clear Elementor through its native files manager while preventing the
     * resulting Elementor action from scheduling a second UltraCache purge.
     *
     * @return array<string,mixed>
     */
    public static function flush_elementor_cache()
    {
        $files_manager = self::get_elementor_files_manager();
        if (!is_object($files_manager)) {
            return array(
                'success' => false,
                'message' => __('Elementor native cache clear is unavailable.', 'ultracache'),
            );
        }

        self::$elementor_cache_clear_owned_by_ultracache = true;
        try {
            $files_manager->clear_cache();
            return array(
                'success' => true,
                'message' => __('Elementor cache and generated files were cleared successfully.', 'ultracache'),
                'method' => 'Elementor\\Plugin::instance()->files_manager->clear_cache',
            );
        } catch (Throwable $throwable) {
            return array(
                'success' => false,
                'message' => sprintf(
                    /* translators: %s: Elementor cache clear error message. */
                    __('Elementor cache clear failed: %s', 'ultracache'),
                    sanitize_text_field($throwable->getMessage())
                ),
            );
        } finally {
            self::$elementor_cache_clear_owned_by_ultracache = false;
        }
    }

    /**
     * Run the optional Elementor native clear before UltraCache removes its own
     * page cache. This order ensures any configured warm-after-flush work starts
     * only after Elementor has finished deleting its old generated files.
     *
     * Elementor-originated invalidation already follows a native Elementor clear,
     * so it must not clear Elementor a second time.
     *
     * @param array<string,mixed> $context Flush All context.
     * @return array<string,mixed>
     */
    public static function maybe_flush_elementor_cache_before_purge(array $context = array())
    {
        $source = sanitize_key((string) ($context['source'] ?? ''));
        $settings = self::get_dashboard_settings();

        if ('elementor' === $source) {
            self::$elementor_flush_all_result = array(
                'success' => true,
                'handled' => true,
                'message' => __('Handled by the Elementor-originated cache clear that requested this Flush All.', 'ultracache'),
            );
            return self::$elementor_flush_all_result;
        }

        if (empty($settings['flushAllIncludeElementor'])) {
            self::$elementor_flush_all_result = array(
                'success' => true,
                'skipped' => true,
                'message' => __('Skipped by setting.', 'ultracache'),
            );
            return self::$elementor_flush_all_result;
        }

        $status = self::get_elementor_cache_status();
        if (empty($status['flushable'])) {
            self::$elementor_flush_all_result = array(
                'success' => true,
                'skipped' => true,
                'message' => __('Elementor was not detected or its native cache clear is unavailable.', 'ultracache'),
            );
            return self::$elementor_flush_all_result;
        }

        self::$elementor_flush_all_result = self::flush_elementor_cache();
        return self::$elementor_flush_all_result;
    }

    /**
     * Return the Elementor result recorded by the current Flush All request.
     *
     * @return array<string,mixed>|null
     */
    public static function get_elementor_flush_all_result()
    {
        return is_array(self::$elementor_flush_all_result) ? self::$elementor_flush_all_result : null;
    }

    /**
     * Queue one end-of-request UltraCache Flush All after Elementor removes its
     * public generated files.
     *
     * Elementor can clear the same generated-file set more than once during a
     * single request. Flushing immediately on the first callback can therefore
     * publish fresh cached HTML before a later Elementor clear removes the CSS
     * files again. The callback only records the invalidation; one canonical
     * Flush All runs at shutdown after every Elementor clear in that request.
     *
     * @return void
     */
    public function handle_elementor_files_cache_clear()
    {
        if (self::$elementor_cache_clear_owned_by_ultracache) {
            return;
        }

        $settings = self::get_settings();
        if (empty($settings['enabled'])) {
            return;
        }

        self::$elementor_files_cache_clear_pending = true;
        self::$elementor_files_cache_clear_persisted = self::queue_elementor_cache_invalidation();

        if (self::$elementor_files_cache_clear_shutdown_registered) {
            return;
        }

        self::$elementor_files_cache_clear_shutdown_registered = true;
        add_action('shutdown', array($this, 'flush_after_elementor_files_cache_clear'), PHP_INT_MAX);
    }

    /**
     * Reconcile every UltraCache page-cache layer after the final Elementor
     * generated-file clear performed in the current request.
     *
     * @return array<string,mixed>
     */
    public function flush_after_elementor_files_cache_clear()
    {
        if (!self::$elementor_files_cache_clear_pending) {
            return array('success' => true, 'pending' => false, 'skipped' => true);
        }

        if (!self::$elementor_files_cache_clear_persisted) {
            self::$elementor_files_cache_clear_persisted = self::queue_elementor_cache_invalidation();
        }
        if (self::$elementor_files_cache_clear_persisted) {
            $result = $this->retry_elementor_cache_invalidation();
        } else {
            // Storage failure cannot acknowledge durable work. Still attempt
            // the immediate purge; retain request-local evidence if it fails.
            $result = $this->perform_elementor_cache_invalidation();
            $result['durable'] = false;
            if (empty($result['success'])) { ultracache_debug_log('Elementor invalidation persistence and immediate purge both failed.'); }
        }
        if (!empty($result['success']) && empty($result['pending'])) {
            self::$elementor_files_cache_clear_pending = false;
            self::$elementor_files_cache_clear_persisted = false;
        }
        return $result;
    }

    /** A single option is the durable intent; exact-value CAS fences newer clears. */
    private static function new_elementor_purge_pending_record()
    {
        return array('token' => wp_generate_uuid4(), 'queuedAt' => time(), 'attempts' => 0, 'nextAt' => time() + 60);
    }

    private static function clear_elementor_purge_pending_option_cache()
    {
        foreach (array('ultracache_elementor_purge_pending', 'alloptions', 'notoptions') as $key) {
            wp_cache_delete($key, 'options');
        }
    }

    /** Read storage directly: a cache miss or a SQL error is not completion. */
    private static function read_elementor_purge_pending_record()
    {
        global $wpdb;
        // wpdb::get_var() maps an existing empty value to null. Keep that
        // malformed marker distinct from a genuinely absent option.
        $row = $wpdb->get_row($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
            $wpdb->options, 'ultracache_elementor_purge_pending'), ARRAY_A);
        $raw = is_array($row) ? $row['option_value'] : null;
        return array('readable' => empty($wpdb->last_error), 'raw' => $raw,
            'payload' => null === $raw ? null : maybe_unserialize($raw));
    }

    private static function replace_elementor_purge_pending_record($raw, array $payload)
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s',
            $wpdb->options, maybe_serialize($payload), 'ultracache_elementor_purge_pending', $raw));
        self::clear_elementor_purge_pending_option_cache();
        return 1 === $changed;
    }

    private static function schedule_elementor_cache_invalidation_retry($when)
    {
        if (wp_next_scheduled('ultracache_retry_elementor_purge')) { return true; }
        return true === wp_schedule_single_event(max(time() + 1, (int) $when), 'ultracache_retry_elementor_purge', array(), true);
    }

    private static function queue_elementor_cache_invalidation()
    {
        $payload = self::new_elementor_purge_pending_record();
        update_option('ultracache_elementor_purge_pending', $payload, true);
        $stored = self::read_elementor_purge_pending_record();
        $persisted = $stored['readable'] && is_array($stored['payload'])
            && ($stored['payload']['token'] ?? '') === $payload['token'];
        if ($persisted && !self::schedule_elementor_cache_invalidation_retry($payload['nextAt'])) {
            ultracache_debug_log('Elementor invalidation is durable but its retry event could not be scheduled.');
        }
        return $persisted;
    }

    /** Recreate a lost cron event without querying the pending journal on every request. */
    public function maybe_schedule_elementor_cache_invalidation_retry()
    {
        // Our intent is explicitly autoloaded. Reuse WordPress' existing option
        // snapshot instead of issuing a missing-option SQL lookup on every view.
        $options = wp_load_alloptions();
        if (!array_key_exists('ultracache_elementor_purge_pending', $options)) { return; }
        $pending = maybe_unserialize($options['ultracache_elementor_purge_pending']);
        $when = is_array($pending) ? (int) ($pending['nextAt'] ?? time() + 60) : time() + 60;
        self::schedule_elementor_cache_invalidation_retry($when);
    }

    private function get_elementor_cache_invalidation_engine()
    {
        return class_exists('Ultra_Cache_Engine') && method_exists('Ultra_Cache_Engine', 'get_instance')
            ? Ultra_Cache_Engine::get_instance() : null;
    }

    private function perform_elementor_cache_invalidation()
    {
        try {
            $engine = $this->get_elementor_cache_invalidation_engine();
            if (!$engine || !method_exists($engine, 'purge_all')) {
                return array('success' => false, 'pending' => true, 'reason' => 'engine-unavailable');
            }
            $ok = true === $engine->purge_all(array('reason' => 'elementor_files_cache_clear', 'source' => 'elementor'));
            return array('success' => $ok, 'pending' => !$ok, 'reason' => $ok ? 'purged' : 'purge-failed');
        } catch (Throwable $error) {
            return array('success' => false, 'pending' => true, 'reason' => 'purge-exception');
        }
    }

    /** One bounded attempt; failure and a concurrently newer clear remain retryable. */
    public function retry_elementor_cache_invalidation()
    {
        $owner = wp_generate_uuid4();
        if (!ultracache_acquire_lock('ultracache_elementor_purge_worker', $owner, 300)) {
            self::schedule_elementor_cache_invalidation_retry(time() + 60);
            return array('success' => false, 'pending' => true, 'reason' => 'worker-busy');
        }
        try {
            $record = self::read_elementor_purge_pending_record();
            if (!$record['readable']) {
                self::schedule_elementor_cache_invalidation_retry(time() + 60);
                return array('success' => false, 'pending' => true, 'reason' => 'pending-read-failed');
            }
            if (null === $record['raw']) { return array('success' => true, 'pending' => false, 'skipped' => true); }
            $payload = $record['payload'];
            if (!is_array($payload) || empty($payload['token']) || !is_string($payload['token'])) {
                // A malformed durable marker still represents unacknowledged work.
                $payload = self::new_elementor_purge_pending_record();
                if (!self::replace_elementor_purge_pending_record($record['raw'], $payload)) {
                    self::schedule_elementor_cache_invalidation_retry(time() + 60);
                    return array('success' => false, 'pending' => true, 'reason' => 'pending-repair-raced');
                }
                $record['raw'] = maybe_serialize($payload);
            }
            $result = $this->perform_elementor_cache_invalidation();
            if (empty($result['success'])) {
                $payload['attempts'] = min(1000000, 1 + max(0, (int) ($payload['attempts'] ?? 0)));
                $payload['nextAt'] = time() + min(3600, 60 * (2 ** min(6, $payload['attempts'] - 1)));
                $payload['lastFailure'] = $result['reason'];
                self::replace_elementor_purge_pending_record($record['raw'], $payload);
                $result['retryScheduled'] = self::schedule_elementor_cache_invalidation_retry($payload['nextAt']);
                return $result;
            }
            global $wpdb;
            $cleared = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s',
                $wpdb->options, 'ultracache_elementor_purge_pending', $record['raw']));
            self::clear_elementor_purge_pending_option_cache();
            if (1 === $cleared) { return array('success' => true, 'pending' => false); }
            $current = self::read_elementor_purge_pending_record();
            if (false !== $cleared && $current['readable'] && null === $current['raw']) {
                return array('success' => true, 'pending' => false);
            }
            self::schedule_elementor_cache_invalidation_retry(time() + 60);
            return array('success' => false, 'pending' => true,
                'reason' => false === $cleared ? 'pending-acknowledgment-failed' : 'newer-clear-pending');
        } finally {
            ultracache_release_lock('ultracache_elementor_purge_worker', $owner);
        }
    }
}
