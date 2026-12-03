<?php
/**
 * Scheduled maintenance, cron event coordination, and bounded cleanup.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Scheduled_Maintenance_Trait
{
    private static function has_pending_cache_invalidations()
    {
        $varnish = method_exists(static::class, 'has_pending_varnish_invalidation_rows')
            ? self::has_pending_varnish_invalidation_rows() : false;
        $litespeed = method_exists(static::class, 'has_pending_litespeed_invalidation_rows')
            ? self::has_pending_litespeed_invalidation_rows() : false;
        if (true === $varnish || true === $litespeed) { return true; }
        return null === $varnish || null === $litespeed ? null : false;
    }

    private static function get_cache_cleanup_schedule_name($hours)
    {
        return 'ultracache_every_' . max(1, absint($hours)) . '_hours';
    }

    public function register_cron_schedules($schedules)
    {
        $settings = self::get_settings();
        $hours    = max(1, absint($settings['cache_cleanup_interval_hours']));
        $key      = self::get_cache_cleanup_schedule_name($hours);

        if (empty($schedules[$key])) {
            $schedules[$key] = array(
                'interval' => $hours * HOUR_IN_SECONDS,
                'display'  => self::maybe_translate_sprintf('Every %d hour(s) for UltraCache', $hours),
            );
        }

        if (empty($schedules['ultracache_every_minute'])) {
            $schedules['ultracache_every_minute'] = array(
                'interval' => MINUTE_IN_SECONDS,
                'display'  => self::maybe_translate('Every minute for UltraCache'),
            );
        }

        return $schedules;
    }

    public static function unschedule_scheduled_events()
    {
        $success = true;
        foreach (array('ultracache_scheduled_cache_cleanup', 'ultracache_cache_asset_refs_gc', 'ultracache_cache_asset_refs_gc_catchup') as $hook) {
            if (!ultracache_unschedule_owned_hook($hook)) { $success = false; }
        }
        return $success;
    }

    /**
     * Backward-compatible cleanup scheduler alias.
     *
     * The destructive cleanup action used this method name, while the
     * actual scheduled cleanup helper is unschedule_scheduled_events().
     * Keep this wrapper so the REST cleanup action cannot fatal.
     */
    public static function unschedule_cache_cleanup()
    {
        return self::unschedule_scheduled_events();
    }

    private static function unschedule_cron_warm_events($force = false)
    {
        $has_pending_varnish = method_exists(static::class, 'has_pending_varnish_queue_rows')
            && !$force ? self::has_pending_varnish_queue_rows() : false;
        $has_pending_invalidations = $force ? false : self::has_pending_cache_invalidations();
        // A failed read is not evidence that the worker can be removed.
        // Explicit forced cleanup does not require a queue inventory.
        if (null === $has_pending_varnish || null === $has_pending_invalidations) { return false; }
        $success = ultracache_unschedule_owned_hook('ultracache_cron_warm_tick');
        if (!ultracache_unschedule_owned_hook('ultracache_cron_warm_tick_kickoff')) { $success = false; }
        $background_rate_enabled = method_exists(static::class, 'get_shared_automation_pages_per_minute')
            && self::get_shared_automation_pages_per_minute(self::get_settings()) > 0;
        $foreground_active = method_exists(static::class, 'is_manual_warmup_blocking_cron')
            && self::is_manual_warmup_blocking_cron();
        $keep_background_worker = $has_pending_invalidations
            || ($background_rate_enabled && $has_pending_varnish);
        if (!$force && !$foreground_active && $keep_background_worker) {
            if (!wp_next_scheduled('ultracache_cron_warm_tick') && !ultracache_schedule_owned_event(time() + MINUTE_IN_SECONDS, 'ultracache_cron_warm_tick', array(), 'ultracache_every_minute')) { $success = false; }
            if ($has_pending_invalidations && !wp_next_scheduled('ultracache_cron_warm_tick_kickoff')) {
                if (!ultracache_schedule_owned_event(time() + 5, 'ultracache_cron_warm_tick_kickoff')) { $success = false; }
            }
        }
        return $success;
    }

    private static function ensure_cache_asset_refs_gc_event_scheduled()
    {
        if (!wp_next_scheduled('ultracache_cache_asset_refs_gc')) {
            return ultracache_schedule_owned_event(time() + MINUTE_IN_SECONDS, 'ultracache_cache_asset_refs_gc', array(), 'hourly');
        }
        return true;
    }

    public static function sync_scheduled_events()
    {
        $success = true;
        $settings = self::get_settings();
        $cleanup = wp_get_scheduled_event('ultracache_scheduled_cache_cleanup');
        if (!empty($settings['cache_cleanup_enabled'])) {
            $hours    = max(1, absint($settings['cache_cleanup_interval_hours']));
            $schedule = self::get_cache_cleanup_schedule_name($hours);
            if (!$cleanup || $cleanup->schedule !== $schedule) {
                if (ultracache_clear_owned_scheduled_hook('ultracache_scheduled_cache_cleanup')) {
                    if (!ultracache_schedule_owned_event(time() + $hours * HOUR_IN_SECONDS, 'ultracache_scheduled_cache_cleanup', array(), $schedule)) { $success = false; }
                } else { $success = false; }
            }
        } elseif ($cleanup) {
            if (!ultracache_clear_owned_scheduled_hook('ultracache_scheduled_cache_cleanup')) { $success = false; }
        }
        if (empty($settings['cache_cleanup_enabled'])) {
            if (!ultracache_clear_owned_scheduled_hook('ultracache_scheduled_cache_cleanup_retry', array(true))) { $success = false; }
        }

        // Cache-asset registry retention is correctness maintenance, not an optional cache-purge policy.
        // Keep it independent from Scheduled Cache Cleanup so expired inactive rows cannot grow without bound.
        if (!self::ensure_cache_asset_refs_gc_event_scheduled()) { $success = false; }

        if (method_exists(static::class, 'ensure_targeted_page_warm_worker_ready')) {
            self::ensure_targeted_page_warm_worker_ready();
        }

        $has_pending_invalidations = self::has_pending_cache_invalidations();
        if (null === $has_pending_invalidations) { $success = false; }
        if ($has_pending_invalidations) {
            if (!self::ensure_cron_warm_events_scheduled($has_pending_invalidations ? 1 : null)) { $success = false; }
        } elseif (false === $has_pending_invalidations) {
            $warm_state = self::get_cron_warm_state();
            $has_queue_work = method_exists(static::class, 'has_pending_varnish_queue_rows')
                ? self::has_pending_varnish_queue_rows() : false;
            if (null === $has_queue_work) { $success = false; }
            if (empty($warm_state['active']) && false === $has_queue_work) {
                if (!self::unschedule_cron_warm_events()) { $success = false; }
            }
        }
        return $success;
    }

    private static function get_cron_warm_scheduler_lock_name()
    {
        return 'ultracache_cron_warm_scheduler';
    }

    private static function acquire_cron_warm_scheduler_lock($token, $ttl = 15)
    {
        return function_exists('ultracache_acquire_lock')
            && ultracache_acquire_lock(
                self::get_cron_warm_scheduler_lock_name(),
                (string) $token,
                max(5, (int) $ttl),
                array('startedAt' => time())
            );
    }

    private static function release_cron_warm_scheduler_lock($token)
    {
        if (function_exists('ultracache_release_lock')) {
            ultracache_release_lock(self::get_cron_warm_scheduler_lock_name(), (string) $token);
        }
    }

    private static function has_cron_warm_recurring_event_scheduled()
    {
        return false !== wp_next_scheduled('ultracache_cron_warm_tick');
    }

    private static function get_next_cron_warm_scheduled_at()
    {
        $times = array();
        $main = wp_next_scheduled('ultracache_cron_warm_tick');
        if ($main) {
            $times[] = (int) $main;
        }

        $kickoff = wp_next_scheduled('ultracache_cron_warm_tick_kickoff');
        if ($kickoff) {
            $times[] = (int) $kickoff;
        }

        return empty($times) ? 0 : min($times);
    }

    private static function ensure_cron_warm_events_scheduled($kickoff_delay = null, $allow_during_manual_warm = false)
    {
        if (!$allow_during_manual_warm && self::is_manual_warmup_blocking_cron()) {
            self::unschedule_cron_warm_events();
            return false;
        }
        $has_pending_invalidations = self::has_pending_cache_invalidations();
        if (
            self::get_shared_automation_pages_per_minute(self::get_settings()) < 1
            && true !== $has_pending_invalidations
        ) {
            if (false === $has_pending_invalidations) { self::unschedule_cron_warm_events(true); }
            return false;
        }

        $schedule_token = 'cron-warm-schedule-' . wp_generate_password(20, false, false);
        if (!self::acquire_cron_warm_scheduler_lock($schedule_token)) {
            return self::get_next_cron_warm_scheduled_at() > 0;
        }

        try {
            $success = true;
            if (!self::has_cron_warm_recurring_event_scheduled()) {
                if (!ultracache_schedule_owned_event(time() + MINUTE_IN_SECONDS, 'ultracache_cron_warm_tick', array(), 'ultracache_every_minute')) { $success = false; }
            }

            if (null !== $kickoff_delay && !wp_next_scheduled('ultracache_cron_warm_tick_kickoff')) {
                $kickoff_delay = max(1, min(300, (int) $kickoff_delay));
                if (!ultracache_schedule_owned_event(time() + $kickoff_delay, 'ultracache_cron_warm_tick_kickoff')) { $success = false; }
            }

            return $success && self::get_next_cron_warm_scheduled_at() > 0;
        } finally {
            self::release_cron_warm_scheduler_lock($schedule_token);
        }
    }

    public function handle_scheduled_cache_cleanup()
    {
        self::run_scheduled_cache_cleanup(true);
    }

    public function handle_cache_asset_refs_gc()
    {
        self::run_cache_asset_refs_gc();
    }

    public function handle_cache_asset_refs_gc_catchup()
    {
        self::run_cache_asset_refs_gc();
    }

    public function handle_cron_warm_tick()
    {
        self::run_cron_warm_tick(array('invokedBy' => 'wp-cron'));
    }

    public function handle_cron_warm_tick_kickoff()
    {
        self::run_cron_warm_tick(array('invokedBy' => 'wp-cron-kickoff'));
    }

    public static function maybe_start_cron_warmup_after_purge($reason = 'manual_purge', $run_immediately = false)
    {
        if (self::is_manual_warmup_blocking_cron()) {
            return array('success' => false, 'deferred' => true, 'reason' => 'foreground-warm-active', 'message' => self::maybe_translate('Background automation is yielding to an active foreground warm-up.'));
        }

        if (!empty(self::$suppress_after_purge_warm)) {
            return array('success' => false, 'deferred' => true, 'reason' => 'warm-start-suppressed', 'message' => self::maybe_translate('Cron warm start suppressed for this purge.'));
        }

        $settings = self::get_settings();

        if (!in_array((string) $reason, array('scheduled_cleanup', 'manual_purge', 'manual', 'cli', 'plugin_update'), true)) {
            $reason = 'manual_purge';
        }

        if ('scheduled_cleanup' === $reason && empty($settings['cron_warm_start_after_cleanup'])) {
            return array('success' => false, 'skipped' => true, 'reason' => 'warm-after-cleanup-disabled', 'message' => self::maybe_translate('Full-site warm-up after scheduled cleanup is disabled.'));
        }

        if (in_array((string) $reason, array('manual_purge', 'manual', 'cli', 'plugin_update'), true) && empty($settings['cron_warm_start_after_manual_purge'])) {
            return array('success' => false, 'skipped' => true, 'reason' => 'warm-after-purge-disabled', 'message' => self::maybe_translate('Full-site warm-up after Flush All Cache is disabled.'));
        }

        $pages_per_minute = max(0, (int) $settings['cron_warm_pages_per_minute']);
        if ($pages_per_minute < 1) {
            return array('success' => false, 'skipped' => true, 'reason' => 'warm-rate-paused', 'message' => self::maybe_translate('Cron warm up is paused because pages per minute is 0.'));
        }

        return self::start_cron_warmup_queue((string) $reason, (bool) $run_immediately);
    }

    private static function get_database_retention_delete_limit($default = 500)
    {
        $limit = (int) apply_filters('ultracache_database_retention_max_deletes_per_run', $default);
        return max(25, min(1000, $limit));
    }

    private static function database_retention_query_result($result, $table, $operation, array &$summary, $already_reported = false)
    {
        global $wpdb;
        $detail = (string) $wpdb->last_error;
        if (false === $result || '' !== $detail) {
            $message = sprintf(__('Database maintenance failed for %1$s (%2$s). Other cleanup steps continue.', 'ultracache'), $table, $operation);
            $error = array('table' => (string) $table, 'stage' => (string) $operation, 'detail' => $detail, 'message' => $message);
            $summary['success'] = false;
            $summary['errors'][] = $error;
            if (!$already_reported) {
                Ultra_Cache_Error_History::record('scheduled_cleanup', 'database_retention_failed', $message, $error,
                    array(), 'database-retention-' . $table . '-' . $operation);
            }
            return 0;
        }
        return max(0, (int) $result);
    }

    /** Known absence skips optional storage; failed discovery cannot veto its cleanup. */
    private static function database_retention_table_available($table, array &$summary)
    {
        $exists = self::plugin_custom_table_exists($table, $detail);
        if ('' === $detail) { return $exists; }

        $message = __('Database maintenance could not check whether its table exists. This diagnostic failure does not block the selected maintenance operation.', 'ultracache');
        $error = array('table' => (string) $table, 'stage' => 'table_inventory',
            'detail' => $detail, 'message' => $message);
        $summary['inventoryErrors'][] = $error;
        Ultra_Cache_Error_History::record('scheduled_cleanup', 'database_inventory_failed', $message,
            array('stage' => 'table_inventory', 'source_identity' => (string) $table, 'detail' => $detail),
            array(), 'database-inventory-' . $table);
        return true;
    }

    private static function cleanup_plugin_database_table_rows($table, $operation, array $args, array &$summary)
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return 0;
        }

        $deleted = 0;
        switch ((string) $operation) {
            case 'cron_processed':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded retention cleanup deletes only processed UltraCache-owned warm queue rows.
                $deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE status IN ('done','skipped','error') AND processed_at > 0 AND processed_at < %d LIMIT %d", $table, (int) ($args[0] ?? 0), (int) ($args[1] ?? 0)));
                break;
            case 'media_refs_purged':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded retention cleanup deletes only already-purged UltraCache-owned media page refs.
                $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE purged_at IS NOT NULL AND purged_at <> %s AND purged_at < %s LIMIT %d', $table, '0000-00-00 00:00:00', (string) ($args[0] ?? ''), (int) ($args[1] ?? 0)));
                break;
            case 'media_refs_complete':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded retention cleanup deletes only completed stale UltraCache-owned media page refs, never pending refs.
                $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE status = %s AND (purged_at IS NULL OR purged_at = %s) AND purge_ready_at IS NOT NULL AND purge_ready_at <> %s AND purge_ready_at < %s LIMIT %d', $table, 'complete', '0000-00-00 00:00:00', '0000-00-00 00:00:00', (string) ($args[0] ?? ''), (int) ($args[1] ?? 0)));
                break;
        }

        return self::database_retention_query_result($deleted, $table, $operation, $summary);
    }

    public static function run_cache_asset_refs_gc()
    {
        $token = 'asset-refs-gc-' . wp_generate_password(24, false, false);
        $lock_name = 'ultracache_cache_asset_refs_gc';
        $locked = function_exists('ultracache_acquire_lock')
            && ultracache_acquire_lock($lock_name, $token, 120, array('startedAt' => time()));

        if (!$locked) {
            return array('success' => false, 'skipped' => true, 'reason' => 'lock_busy', 'deleted' => 0);
        }

        try {
            $result = self::prune_cache_asset_refs_table_batched(25000, 5000, 3.0);
            $deleted = max(0, (int) ($result['deleted'] ?? 0));
            $backlog_likely = !empty($result['backlogLikely']);
            // CSS files share the reference index and its existing worker. A
            // visitor or manual bundle build must not sweep the whole directory.
            $engine = self::get_engine_instance();
            $collector=$engine ? $engine->cleanup_orphan_collector_metadata()
                : array('success'=>false,'retryNeeded'=>true,'deleted'=>array(),'message'=>self::maybe_translate('The cache engine was unavailable during collector metadata cleanup.'));
            $routes = $engine ? $engine->cleanup_orphan_html_routes() : array('success' => false, 'retryNeeded' => true);
            if ($engine) { $css = $engine->cleanup_retired_css_bundles(); }
            else {
                $message = self::maybe_translate('The cache engine was unavailable during CSS bundle cleanup.');
                Ultra_Cache_Error_History::record('css_bundle', 'cleanup_engine_unavailable', $message);
                $css = array('success' => false, 'deleted' => 0, 'retryNeeded' => true, 'message' => $message);
            }
            $backlog_likely = $backlog_likely || !empty($css['backlogLikely']) || !empty($collector['backlogLikely']);
            $retry_needed = !empty($result['retryNeeded']) || !empty($css['retryNeeded']) || !empty($collector['retryNeeded']) || !empty($routes['retryNeeded']);

            if (($backlog_likely || $retry_needed) && !wp_next_scheduled('ultracache_cache_asset_refs_gc_catchup')) {
                ultracache_schedule_owned_event(time() + MINUTE_IN_SECONDS, 'ultracache_cache_asset_refs_gc_catchup');
            }

            return array_merge(array('success' => true, 'skipped' => false), $result, array(
                'deleted' => $deleted,
                'css' => $css,
                'collector' => $collector,
                'htmlRoutes' => $routes,
                'success' => !empty($result['success']) && !empty($css['success']) && !empty($collector['success']) && !empty($routes['success']),
                'retryNeeded' => $retry_needed,
                'backlogLikely' => $backlog_likely,
                'catchupScheduled' => (bool) wp_next_scheduled('ultracache_cache_asset_refs_gc_catchup'),
            ));
        } finally {
            if (function_exists('ultracache_release_lock')) {
                ultracache_release_lock($lock_name, $token);
            }
        }
    }

    public static function cleanup_plugin_database_tables(array $args = array())
    {
        global $wpdb;

        $dry_run = !empty($args['dry_run']);
        $limit = isset($args['limit']) ? (int) $args['limit'] : self::get_database_retention_delete_limit(500);
        $limit = max(25, min(1000, $limit));
        $now = time();
        $summary = array(
            'success' => true,
            'dryRun' => $dry_run,
            'limit' => $limit,
            'deleted' => 0,
            'updated' => 0,
            'tables' => array(),
            'errors' => array(),
            'inventoryErrors' => array(),
            'policy' => array(
                'activeRowsPreserved' => true,
                'actionJobsManagedByQueue' => true,
                'mediaQueueCompletionRowsKept' => true,
                'boundedDeletes' => true,
            ),
        );

        if (!($wpdb instanceof wpdb)) {
            $summary['success'] = false;
            $summary['message'] = 'Database cleanup skipped because wpdb is unavailable.';
            return $summary;
        }

        $tables = array(
            'jsDiagnosticJobs' => $wpdb->prefix . 'ultracache_js_diagnostic_jobs',
            'cronWarmQueue' => $wpdb->prefix . 'ultracache_cron_warm_queue',
            'mediaPageRefs' => $wpdb->prefix . 'ultracache_media_page_refs',
            'mediaQueue' => $wpdb->prefix . 'ultracache_media_queue',
            'cacheAssetRefs' => self::get_cache_asset_refs_table_name(),
            'cssRewriteMap' => self::get_css_rewrite_map_table_name(),
            'locks' => ultracache_get_locks_table_name(),
        );

        // Dashboard work has its own lifecycle and workflow references. Cache
        // retention must not delete resumable work or its retained outcomes.

        if (self::database_retention_table_available($tables['cronWarmQueue'], $summary)) {
            $processed_cutoff = $now - (int) apply_filters('ultracache_cron_warm_queue_processed_retention_seconds', 6 * HOUR_IN_SECONDS);
            $deleted = 0;
            if (!$dry_run) {
                $deleted += self::cleanup_plugin_database_table_rows(
                    $tables['cronWarmQueue'],
                    'cron_processed',
                    array($processed_cutoff, $limit),
                    $summary
                );
            }
            // A paused worker still owns pending work. Only processed rows
            // belong to history cleanup, regardless of the worker's active flag.
            $summary['tables']['cronWarmQueue'] = array('deleted' => $deleted, 'activePreserved' => true, 'pendingPreserved' => true, 'processedOnly' => true);
            $summary['deleted'] += $deleted;
        }

        if (self::database_retention_table_available($tables['mediaPageRefs'], $summary)) {
            $purged_cutoff = get_date_from_gmt(gmdate('Y-m-d H:i:s', $now - (int) apply_filters('ultracache_media_page_refs_purged_retention_seconds', HOUR_IN_SECONDS)));
            $complete_cutoff = get_date_from_gmt(gmdate('Y-m-d H:i:s', $now - (int) apply_filters('ultracache_media_page_refs_complete_retention_seconds', 2 * DAY_IN_SECONDS)));
            $deleted = 0;
            if (!$dry_run) {
                $deleted += self::cleanup_plugin_database_table_rows(
                    $tables['mediaPageRefs'],
                    'media_refs_purged',
                    array($purged_cutoff, $limit),
                    $summary
                );
                $remaining = max(0, $limit - $deleted);
                if ($remaining > 0) {
                    $deleted += self::cleanup_plugin_database_table_rows(
                        $tables['mediaPageRefs'],
                        'media_refs_complete',
                        array($complete_cutoff, $remaining),
                        $summary
                    );
                }
            }
            $summary['tables']['mediaPageRefs'] = array('deleted' => $deleted, 'pendingPreserved' => true);
            $summary['deleted'] += $deleted;
        }

        if (self::database_retention_table_available($tables['mediaQueue'], $summary)) {
            $processing_cutoff = get_date_from_gmt(gmdate('Y-m-d H:i:s', $now - (int) apply_filters('ultracache_media_queue_processing_stale_seconds', HOUR_IN_SECONDS)));
            $updated = 0;
            if (!$dry_run) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded stale processing recovery updates only UltraCache-owned media queue rows and preserves done/skipped completion history for large stores.
                $updated = $wpdb->query(
                    $wpdb->prepare(
                        'UPDATE %i SET status = %s, last_error = %s, updated_at = %s, started_at = NULL WHERE status = %s AND started_at IS NOT NULL AND started_at <> %s AND started_at < %s LIMIT %d',
                        $tables['mediaQueue'],
                        'pending',
                        'Recovered from stale processing state by scheduled UltraCache DB cleanup.',
                        current_time('mysql'),
                        'processing',
                        '0000-00-00 00:00:00',
                        $processing_cutoff,
                        $limit
                    )
                );
                $updated = self::database_retention_query_result($updated, $tables['mediaQueue'], 'media_processing_recovery', $summary);
            }
            $summary['tables']['mediaQueue'] = array('updated' => $updated, 'deleted' => 0, 'completionRowsKept' => true);
            $summary['updated'] += $updated;
        }

        if (self::database_retention_table_available($tables['cacheAssetRefs'], $summary)) {
            $deleted = 0;
            if (!$dry_run) {
                $deleted = self::prune_cache_asset_refs_table($limit);
                $deleted = self::database_retention_query_result($deleted, $tables['cacheAssetRefs'], 'expired_asset_references', $summary, true);
            }
            $summary['tables']['cacheAssetRefs'] = array('deleted' => $deleted, 'expiredInactiveOnly' => true);
            $summary['deleted'] += $deleted;
        }

        if (self::database_retention_table_available($tables['locks'], $summary)) {
            $deleted = 0;
            if (!$dry_run && function_exists('ultracache_prune_expired_locks')) {
                $deleted = ultracache_prune_expired_locks($limit);
                $deleted = self::database_retention_query_result($deleted, $tables['locks'], 'expired_locks', $summary);
                $fragment_deleted = Ultra_Cache_Fragment_Cache::prune($limit);
                $deleted += self::database_retention_query_result(is_wp_error($fragment_deleted) ? false : $fragment_deleted,
                    $tables['locks'], 'expired_fragment_bodies', $summary);
            }
            $summary['tables']['locks'] = array('deleted' => $deleted, 'expiredOnly' => true);
            $summary['deleted'] += $deleted;
        }

        foreach ($summary['tables'] as $name => &$result) {
            $result['errors'] = array_values(array_filter($summary['errors'], static function ($error) use ($tables, $name) {
                return ($error['table'] ?? '') === ($tables[$name] ?? '');
            }));
            $result['inventoryErrors'] = array_values(array_filter($summary['inventoryErrors'], static function ($error) use ($tables, $name) {
                return ($error['table'] ?? '') === ($tables[$name] ?? '');
            }));
            $result['success'] = empty($result['errors']);
        }
        unset($result);
        return $summary;
    }

    /** Store one pending attempt; manual requests survive the automatic switch. */
    private static function defer_scheduled_cache_cleanup($scheduled)
    {
        $hook = 'ultracache_scheduled_cache_cleanup_retry';
        $args = array((bool) $scheduled);
        $next = wp_next_scheduled($hook, $args);
        $result = $next ? true : wp_schedule_single_event(time() + MINUTE_IN_SECONDS, $hook, $args, true);
        $next = wp_next_scheduled($hook, $args);
        if (!$next && class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('scheduled_cleanup', 'retry_schedule_failed', __('Cache cleanup did not run and its retry could not be scheduled.', 'ultracache'), array('stage' => 'cleanup-retry', 'detail' => is_wp_error($result) ? $result->get_error_message() : 'schedule-not-persisted'));
        }
        return $next ? (int) $next : 0;
    }

    public static function run_deferred_scheduled_cache_cleanup($scheduled = true)
    {
        return self::run_scheduled_cache_cleanup((bool) $scheduled);
    }

    public static function run_scheduled_cache_cleanup($scheduled = false)
    {
        $scheduled = (bool) $scheduled;
        $settings = self::get_settings();
        if ($scheduled && empty($settings['cache_cleanup_enabled'])) {
            ultracache_clear_owned_scheduled_hook('ultracache_scheduled_cache_cleanup_retry', array(true));
            return array('success' => false, 'skipped' => true, 'skipReason' => 'disabled', 'message' => self::maybe_translate('Scheduled cache cleanup is disabled.'), 'warmed' => 0, 'queueStarted' => false);
        }
        if (self::is_manual_warmup_blocking_cron()) {
            $next = self::defer_scheduled_cache_cleanup($scheduled);
            return array(
                'success' => false,
                'skipped' => false,
                'deferred' => $next > 0,
                'retryScheduled' => $next > 0,
                'retryAt' => $next,
                'skipReason' => 'manual_warm_wait',
                'message' => $next
                    ? self::maybe_translate('Cache cleanup is waiting for the active manual warm-up. A retry is scheduled.')
                    : self::maybe_translate('Cache cleanup could not run during manual warm-up and its retry could not be scheduled.'),
                'warmed' => 0,
                'queueStarted' => false,
            );
        }
        ultracache_clear_owned_scheduled_hook('ultracache_scheduled_cache_cleanup_retry', array($scheduled));

        $engine = self::get_engine_instance();
        $purged   = false;
        $warmed   = 0;
        $queue_started = false;
        $object_cache_removed = 0;
        $apcu_flushed = false;
        $apcu_flush_message = '';
        $css_storage_before = self::get_cache_storage_diagnostics($settings);

        if ($engine && method_exists($engine, 'purge_all')) {
            self::$suppress_after_purge_warm = true;
            try {
                $purged = (bool) $engine->purge_all(array('reason' => 'scheduled_cleanup', 'source' => 'scheduled-maintenance'));
            } finally {
                self::$suppress_after_purge_warm = false;
            }
        }

        if (class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'cleanup_expired_entries')) {
            $object_cache_removed = (int) Ultra_Cache_Object_Cache_Manager::cleanup_expired_entries();
        }

        if (!empty($settings['apcu_flush_on_scheduled_cleanup'])) {
            $apcu_flush_result = self::clear_apcu_user_cache(false);
            $apcu_flushed = !empty($apcu_flush_result['success']);
            $apcu_flush_message = isset($apcu_flush_result['message']) ? (string) $apcu_flush_result['message'] : '';
        }

        if ($purged) {
            $start_result = self::maybe_start_cron_warmup_after_purge('scheduled_cleanup', false);
            $queue_started = !empty($start_result['success']) && !empty(($start_result['state']['active'] ?? false));
            $warmed = (int) ($start_result['warmedThisRun'] ?? 0);
        }

        $css_storage_after = self::get_cache_storage_diagnostics($settings);
        $css_before = isset($css_storage_before['cssBundles']) && is_array($css_storage_before['cssBundles']) ? $css_storage_before['cssBundles'] : array();
        $css_after = isset($css_storage_after['cssBundles']) && is_array($css_storage_after['cssBundles']) ? $css_storage_after['cssBundles'] : array();
        $css_files_before = max(0, (int) ($css_before['files'] ?? ($css_before['totalFiles'] ?? 0)));
        $css_files_after = max(0, (int) ($css_after['files'] ?? ($css_after['totalFiles'] ?? 0)));

        $runtime_artifacts_cleanup = self::cleanup_runtime_artifacts(array(
            'dry_run' => false,
            'max_age_seconds' => 600,
        ));

        $db_retention_cleanup = self::cleanup_plugin_database_tables(array(
            'dry_run' => false,
            'limit' => self::get_database_retention_delete_limit(500),
        ));

        $lcp_lifecycle_cleanup = array('success' => false);
        if ($engine && method_exists($engine, 'ultracache_run_lcp_observation_lifecycle_cleanup')) {
            $lcp_lifecycle_cleanup = $engine->ultracache_run_lcp_observation_lifecycle_cleanup();
        }

        $database_complete = !empty($db_retention_cleanup['success']);
        $maintenance_changed = ($object_cache_removed > 0 || $apcu_flushed || $css_files_before !== $css_files_after || !empty($runtime_artifacts_cleanup['deleted']) || !empty($db_retention_cleanup['deleted']) || !empty($db_retention_cleanup['updated']) || !empty($lcp_lifecycle_cleanup['deletedRows']) || !empty($lcp_lifecycle_cleanup['staledRows']));
        $retry_at = $purged ? 0 : self::defer_scheduled_cache_cleanup($scheduled);
        if (!$purged && class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('scheduled_cleanup', 'purge_failed', __('Cache cleanup did not complete its full cache purge. Other maintenance progress does not acknowledge that purge.', 'ultracache'), array('stage' => 'cleanup-purge'));
        }

        return array(
            'success' => $purged,
            'purged' => $purged,
            'partial' => (!$purged && $maintenance_changed) || ($purged && !$database_complete),
            'maintenanceChanged' => (bool) $maintenance_changed,
            'deferred' => !$purged && $retry_at > 0,
            'retryScheduled' => $retry_at > 0,
            'retryAt' => $retry_at,
            'message' => $purged ? ($database_complete ? self::maybe_translate('Cache cleanup completed its full cache purge.') : self::maybe_translate('Cache purge completed. Database maintenance had errors; see Dashboard messages and the individual cleanup results.')) : ($retry_at ? self::maybe_translate('Cache purge did not complete. A retry is scheduled; other maintenance results are listed separately.') : self::maybe_translate('Cache purge did not complete and its retry could not be scheduled.')),
            'warmed'  => $warmed,
            'queueStarted' => $queue_started,
            'objectCacheRemoved' => $object_cache_removed,
            'apcuFlushed' => $apcu_flushed,
            'apcuFlushMessage' => $apcu_flush_message,
            'cssBundleFilesBefore' => $css_files_before,
            'cssBundleFilesAfter' => $css_files_after,
            'cssBundleFilesDeleted' => max(0, $css_files_before - $css_files_after),
            'cssBundleOldOrphanLikeBefore' => max(0, (int) ($css_before['oldOrphanLikeFiles'] ?? 0)),
            'cssBundleRecentOrphanLikeBefore' => max(0, (int) ($css_before['recentOrphanLikeFiles'] ?? 0)),
            'cssBundleProtectedByCachedHtmlBefore' => max(0, (int) ($css_before['protectedByCachedHtmlRefs'] ?? 0)),
            'cssBundleCachedHtmlRefsBefore' => max(0, (int) ($css_before['cachedHtmlRefFiles'] ?? 0)),
            'cssBundleCleanupLimit' => max(0, (int) ($css_after['cleanupDeleteLimit'] ?? self::get_storage_cleanup_max_deletes_per_run())),
            'cssBundleGraceSeconds' => max(0, (int) ($css_after['graceSeconds'] ?? self::get_storage_cleanup_grace_seconds())),
            'runtimeArtifactsScanned' => (int) ($runtime_artifacts_cleanup['scanned'] ?? 0),
            'runtimeArtifactsDeleted' => (int) ($runtime_artifacts_cleanup['deleted'] ?? 0),
            'runtimeArtifactsSkippedActive' => (int) ($runtime_artifacts_cleanup['skippedActive'] ?? 0),
            'runtimeArtifactsSkippedYoung' => (int) ($runtime_artifacts_cleanup['skippedYoung'] ?? 0),
            'databaseRetentionSuccess' => $database_complete,
            'databaseRetentionErrors' => $db_retention_cleanup['errors'] ?? array(),
            'databaseRetentionInventoryErrors' => $db_retention_cleanup['inventoryErrors'] ?? array(),
            'databaseRetentionDeleted' => (int) ($db_retention_cleanup['deleted'] ?? 0),
            'databaseRetentionUpdated' => (int) ($db_retention_cleanup['updated'] ?? 0),
            'databaseRetentionTables' => isset($db_retention_cleanup['tables']) && is_array($db_retention_cleanup['tables']) ? $db_retention_cleanup['tables'] : array(),
            'lcpLifecycleCleanup' => is_array($lcp_lifecycle_cleanup) ? $lcp_lifecycle_cleanup : array('success' => false),
            'lcpLifecycleProbed' => (int) ($lcp_lifecycle_cleanup['probed'] ?? 0),
            'lcpLifecycleDeletedPages' => (int) ($lcp_lifecycle_cleanup['deletedPages'] ?? 0),
            'lcpLifecycleDeletedRows' => (int) ($lcp_lifecycle_cleanup['deletedRows'] ?? 0),
            'lcpLifecycleStaledPages' => (int) ($lcp_lifecycle_cleanup['staledPages'] ?? 0),
            'lcpLifecycleStaledRows' => (int) ($lcp_lifecycle_cleanup['staledRows'] ?? 0),
        );
    }

    public static function cleanup_runtime_artifacts(array $args = array())
    {
        $dry_run = !empty($args['dry_run']);
        $max_age_seconds = isset($args['max_age_seconds']) ? max(60, (int) $args['max_age_seconds']) : 600;
        $now = time();
        $locks_dir = trailingslashit(ULTRACACHE_CACHE_DIR) . 'locks/';

        $result = array(
            'success' => true,
            'dryRun' => $dry_run,
            'directory' => $locks_dir,
            'maxAgeSeconds' => $max_age_seconds,
            'scanned' => 0,
            'matched' => 0,
            'deleted' => 0,
            'wouldDelete' => 0,
            'skippedActive' => 0,
            'skippedYoung' => 0,
            'skippedUnknown' => 0,
            'failed' => 0,
            'items' => array(),
            'message' => '',
        );

        if (!is_dir($locks_dir)) {
            $result['message'] = 'Runtime locks directory does not exist.';
            return $result;
        }

        $items = ultracache_safe_scandir($locks_dir, 'runtime_lock_cleanup');
        if (!is_array($items)) {
            $result['success'] = false;
            $result['message'] = 'Unable to read runtime locks directory.';
            return $result;
        }

        $runtime_lock_pattern = '/^(?:purge-all|page-cache-(?:write|build)-[a-f0-9]{32}|css-(?:bundle|entry)-[a-f0-9]{32})\.lock$/i';
        $test_artifact_pattern = '/^(?:baseline-dummy|verify-dummy(?:-[a-z0-9_.-]+)?|ultracache-test-[a-z0-9_.-]+|ultracache-test-[a-z0-9_.-]+)\.lock$/i';

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $name = basename((string) $item);
            if ($name !== (string) $item || '' === $name || false === strpos($name, '.lock')) {
                continue;
            }

            $path = $locks_dir . $name;
            if (!is_file($path) || is_link($path)) {
                continue;
            }

            $result['scanned']++;
            $is_test_artifact = (bool) preg_match($test_artifact_pattern, $name);
            $is_runtime_lock = (bool) preg_match($runtime_lock_pattern, $name);
            if (!$is_test_artifact && !$is_runtime_lock) {
                $result['skippedUnknown']++;
                continue;
            }

            $mtime = ultracache_safe_filemtime($path, 'runtime_artifact_cleanup');
            $age = false === $mtime ? 0 : max(0, $now - (int) $mtime);
            $delete_reason = $is_test_artifact ? 'test-artifact' : 'expired-runtime-lock-marker';

            if (!$is_test_artifact && $age < $max_age_seconds) {
                $result['matched']++;
                $result['skippedYoung']++;
                $result['items'][] = array(
                    'file' => $name,
                    'action' => 'skip-young',
                    'reason' => $delete_reason,
                    'ageSeconds' => $age,
                );
                continue;
            }

            // Never create or write the file. Preserve read/write flock support
            // for filesystems that require it, without making write access a
            // prerequisite where an existing read-only stream supports flock.
            $handle = ultracache_filesystem_open_stream($path, 'r+', $native_error);
            if (!$handle) { $handle = ultracache_filesystem_open_stream($path, 'r', $native_error); }
            $blocked = 0;
            $acquired = false;
            if ($handle) {
                set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = (string) $message; return true; });
                try { $acquired = flock($handle, LOCK_EX | LOCK_NB, $blocked); }
                catch (Throwable $error) { $native_error = $error->getMessage(); }
                finally { restore_error_handler(); }
            }

            $result['matched']++;
            if (!$acquired && !$blocked) {
                $stage = $handle ? 'flock' : 'open';
                if ($handle) { fclose($handle); }
                ultracache_filesystem_failure('runtime lock probe failed', array('path' => $path,
                    'context' => 'runtime_artifact_cleanup', 'stage' => $stage, 'native_error' => $native_error));
                $result['failed']++;
                $result['items'][] = array('file' => $name, 'action' => 'failed-lock-probe',
                    'reason' => $delete_reason, 'stage' => $stage, 'ageSeconds' => $age);
                continue;
            }
            if (!$acquired) {
                if ($handle) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing native flock probe handle.
                    @fclose($handle);
                }
                $result['skippedActive']++;
                $result['items'][] = array(
                    'file' => $name,
                    'action' => 'skip-active',
                    'reason' => $delete_reason,
                    'ageSeconds' => $age,
                );
                continue;
            }

            if ($dry_run) {
                if ($handle) {
                    @flock($handle, LOCK_UN);
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing native flock probe handle.
                    @fclose($handle);
                }
                $result['wouldDelete']++;
                $result['items'][] = array(
                    'file' => $name,
                    'action' => 'would-delete',
                    'reason' => $delete_reason,
                    'ageSeconds' => $age,
                );
                continue;
            }

            if ($handle) {
                @flock($handle, LOCK_UN);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing native flock probe handle before WP-safe deletion.
                @fclose($handle);
            }

            $deleted = ultracache_safe_unlink($path, 'runtime_artifact_cleanup');

            if ($deleted) {
                $result['deleted']++;
                $result['items'][] = array(
                    'file' => $name,
                    'action' => 'deleted',
                    'reason' => $delete_reason,
                    'ageSeconds' => $age,
                );
            } else {
                $result['failed']++;
                $result['items'][] = array(
                    'file' => $name,
                    'action' => 'failed-delete',
                    'reason' => $delete_reason,
                    'ageSeconds' => $age,
                );
            }
        }

        if ($result['failed'] > 0) {
            $result['success'] = false;
        }

        $result['message'] = sprintf(
            'Runtime artifact cleanup scanned %d lock file(s), matched %d, deleted %d, would delete %d, skipped active %d, skipped young %d, failed %d.',
            (int) $result['scanned'],
            (int) $result['matched'],
            (int) $result['deleted'],
            (int) $result['wouldDelete'],
            (int) $result['skippedActive'],
            (int) $result['skippedYoung'],
            (int) $result['failed']
        );

        return $result;
    }
}
