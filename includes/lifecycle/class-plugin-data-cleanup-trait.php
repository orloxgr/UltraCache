<?php
/**
 * Plugin deactivation and owned-data cleanup lifecycle handling.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Plugin_Data_Cleanup_Trait
{
    /** First SQL revision covers every pre-revision build, including dev.1295. */
    public static function ensure_sql_storage_revision()
    {
        return Ultra_Cache_Storage_Lifecycle::initialize(
            static fn($incarnation) => self::reset_pre_sql_storage($incarnation),
            static fn($incarnation,$keep_tables) => self::reset_pre_sql_storage($incarnation,true,$keep_tables));
    }

    private static function reset_pre_sql_storage($incarnation, $keep_settings = false, $keep_tables = false)
    {
        $owned = Ultra_Cache_Storage_Lifecycle::assert_owner();
        if (is_wp_error($owned)) { return $owned; }
        // Use the installed old settings only to retire their actual runtimes.
        // They are not imported into the new revision.
        $runtime = self::cleanup_managed_runtime_for_deactivation('sql-storage-reset');
        if (is_wp_error($runtime)) { return $runtime; }
        if (!empty($runtime['failedTargets'])) {
            return new WP_Error('ultracache_storage_runtime_cleanup', implode('; ', array_column($runtime['failedTargets'], 'message')));
        }
        $failures = array(); $events = array(); $media_failures = array();
        $media_tables = ultracache_lifecycle_media_restore_tables($media_failures);
        // Retire settings before constructing a frontend engine in this request.
        // Missing switches are OFF until the user explicitly runs the new Wizard.
        $owned = Ultra_Cache_Storage_Lifecycle::assert_owner();
        if (is_wp_error($owned)) { return $owned; }
        if (!$keep_settings) { ultracache_lifecycle_delete_option(ULTRACACHE_SETTINGS_KEY, false, $failures); }
        self::reset_settings_cache(false);
        if ($failures) { return new WP_Error('ultracache_storage_preservation', implode('; ', array_column($failures, 'message'))); }
        $engine = self::get_engine_instance();
        // Preserve the rotated publication inode. Removing/recreating the whole
        // cache root would make an old absent-source observation valid again.
        if (!$engine || !$engine->purge_html_cache_for_delivery_change()) {
            return new WP_Error('ultracache_storage_html_reset', 'The previous rendered HTML could not be invalidated.');
        }
        $owned = Ultra_Cache_Storage_Lifecycle::assert_owner();
        if (is_wp_error($owned)) { return $owned; }
        foreach (array('google-fonts', 'css-bundles', 'tmp', '.collector') as $bucket) {
            ultracache_lifecycle_cleanup_filesystem(static fn() => ultracache_safe_rmdir(trailingslashit(ULTRACACHE_CACHE_DIR) . $bucket, 'SQL storage reset'),
                'cache/' . $bucket, 'storage-files-delete', $failures, $events);
        }
        ultracache_lifecycle_cleanup_filesystem(static function () {
            if (!ultracache_safe_rmdir(ULTRACACHE_OBJECT_CACHE_DIR, 'SQL storage reset object cache')) { return false; }
            if (!Ultra_Cache_Object_Cache_Manager::is_dropin_active()) { return true; }
            // The removed drop-in is still loaded for this request. Keep only
            // fresh native scaffolding usable by its remaining Core cache calls.
            Ultra_Cache_Object_Cache_Manager::ensure_cache_directory();
            $locks = rtrim(ULTRACACHE_OBJECT_CACHE_DIR, '/\\') . '/.locks';
            return is_dir($locks) || ultracache_object_cache_safe_mkdir($locks, 0700, true);
        },
            ULTRACACHE_OBJECT_CACHE_DIR, 'storage-files-delete', $failures, $events);
        self::delete_generated_runtime_asset_directories($failures, $events);
        $tables = array_diff(ultracache_owned_custom_table_basenames(), $media_tables, array('ultracache_storage_lifecycle'));
        $owned = Ultra_Cache_Storage_Lifecycle::assert_owner();
        if (is_wp_error($owned)) { return $owned; }
        if (!$keep_tables) { ultracache_lifecycle_drop_tables($tables, $failures); }
        foreach (ultracache_owned_cleanup_option_names($keep_settings, $keep_tables, !empty($media_tables)) as $option) {
            if (Ultra_Cache_Storage_Lifecycle::OPTION === $option) { continue; }
            ultracache_lifecycle_delete_option($option, false, $failures);
            ultracache_lifecycle_delete_option($option, true, $failures);
        }
        ultracache_lifecycle_delete_option_patterns(ultracache_owned_cleanup_option_patterns($keep_tables), $failures);
        if (!$keep_settings) { ultracache_lifecycle_delete_user_metadata('ultracache_admin_theme', $failures); }
        if (!$failures) { self::delete_generated_runtime_asset_directories($failures, $events, ultracache_owned_state_buckets()); }
        ultracache_lifecycle_report_filesystem_events($events, false, 'storage_reset');
        if ($failures) {
            ultracache_lifecycle_report_sql_failures($failures, false, 'storage_reset');
            return new WP_Error('ultracache_storage_cleanup_incomplete', implode('; ', array_map(static fn($failure) => $failure['target'] . ': ' . $failure['message'], $failures)));
        }
        self::reset_settings_cache(false);
        $owned = Ultra_Cache_Storage_Lifecycle::assert_owner();
        if (is_wp_error($owned)) { return $owned; }
        $schema = self::run_schema_lifecycle_upgrade('sql-storage-initialize', true);
        if (empty($schema['success'])) { return new WP_Error('ultracache_storage_initialize_failed', 'The new SQL schemas could not be initialized.'); }
        // An unreadable retained journal is not part of the disposable stores.
        // Keep its data and report the actual cause without blocking independent
        // page/CSS/JS storage initialization.
        ultracache_lifecycle_report_sql_failures($media_failures, true, 'storage_reset');
        return true;
    }

    public static function deactivate()
    {
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return;
        }

        $result = self::cleanup_managed_runtime_for_deactivation('deactivate');
        if (doing_action('deactivate_' . ULTRACACHE_BASENAME)) {
            // Cleanup failure does not cancel the requested core deactivation.
            // Keep the actual incomplete result visible after core updates state.
            $messages = is_wp_error($result)
                ? array_merge($result->get_error_messages(), $result->get_error_data()['warnings'] ?? array())
                : ($result['warnings'] ?? array());
            foreach ($messages as $message) {
                self::report_deactivation_issue_after_core($message);
            }
        }
        return $result;
    }

    /** Report all request-local failures together after core has attempted deactivation. */
    private static function report_deactivation_issue_after_core($message)
    {
        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            \WP_CLI::warning($message);
            return;
        }
        static $messages = array();
        static $registered = false;
        $messages[] = (string) $message;
        if ($registered) { return; }
        $registered = true;
        // An inactive plugin cannot render a notice on the next admin request.
        // Report at core's redirect, after its actual active_plugins update.
        add_filter('wp_redirect', static function ($location) use (&$messages) {
            $outcome = is_plugin_active(ULTRACACHE_BASENAME)
                ? __('UltraCache remains active.', 'ultracache')
                : __('UltraCache was deactivated.', 'ultracache');
            wp_die(esc_html($outcome . ' ' . implode(' ', array_unique($messages))),
                esc_html__('UltraCache deactivation needs attention', 'ultracache'),
                array('response' => 500, 'link_url' => self_admin_url('plugins.php'), 'link_text' => __('Return to Plugins', 'ultracache')));
            return $location;
        }, PHP_INT_MAX);
    }

    private static function stop_owned_background_work($reason)
    {
        // The late topology observer must not rebuild state after cleanup.
        remove_action('shutdown', array(__CLASS__, 'maybe_reconcile_multilingual_topology_on_shutdown'), PHP_INT_MAX - 100);
        $operations = array(
            'Elementor invalidation callbacks' => static fn() => self::stop_elementor_cache_invalidation_callbacks(),
            'ultracache_elementor_purge_pending' => static function () {
                $failure = '';
                return ultracache_delete_option_verified('ultracache_elementor_purge_pending', $failure)
                    ? true : new WP_Error('ultracache_elementor_pending_cleanup_failed', $failure);
            },
            'warm execution' => static function () use ($reason) {
                $failures = array(); $removed_urls = array();
                ultracache_lifecycle_stop_warm_work($reason, $failures, $removed_urls);
                ultracache_lifecycle_cleanup_attempt(static function () use ($removed_urls) { self::synchronize_cron_warm_queue_url_hints($removed_urls); return true; }, 'warm URL hints', 'background-hint-reconcile', $failures);
                // Preserve original causes even if a later selected DROP removes History.
                ultracache_lifecycle_report_cleanup_failures($failures, false, 'deactivation', 'background_cleanup_failed', 'background cleanup incomplete');
                return empty($failures) ? true : new WP_Error('ultracache_background_stop_failed', implode('; ', array_map(static fn($failure) => $failure['target'] . ': ' . $failure['message'], $failures)));
            },
            'scheduled events' => static function () {
                $failures = array();
                $failed = ultracache_unschedule_owned_events($failures);
                return empty($failed) ? true : new WP_Error('ultracache_unschedule_failed',
                    implode('; ', array_map(static fn($failure) => $failure['target'] . ': ' . $failure['message'], $failures)));
            },
            'affected URL batch' => static function () {
                return ultracache_delete_state_record('ultracache_state:affected_url_batch')
                    ? true : new WP_Error('ultracache_affected_queue_cleanup_failed', 'Affected-page work could not be removed.');
            },
        );
        $failed = array();
        foreach ($operations as $target => $operation) {
            $result = self::attempt_deactivation_cleanup($operation);
            if (is_wp_error($result)) { $failed[] = $target . ': ' . implode('; ', $result->get_error_messages()); }
        }
        return $failed;
    }

    /** A failed independent cleanup must not prevent the remaining shutdown work. */
    private static function attempt_deactivation_cleanup(callable $operation)
    {
        try {
            $result = $operation();
            if (is_wp_error($result)) { return $result; }
            if (false === $result || (is_array($result) && isset($result['success']) && !$result['success'])) {
                return new WP_Error('ultracache_cleanup_step_failed',
                    is_array($result) && !empty($result['message']) ? (string) $result['message'] : self::maybe_translate('The cleanup operation failed.'));
            }
            return $result;
        } catch (\Throwable $error) {
            return new WP_Error('ultracache_cleanup_step_exception', $error->getMessage());
        }
    }

    private static function cleanup_managed_runtime_for_deactivation($reason, $flush_object_cache = true)
    {
        $failed = array();
        $warnings = array();
        $pending = array();
        // Remove early cache runtimes independently of auxiliary cleanup.
        // Queue records, cached data, configuration residue and asset headers
        // are reported separately; their cleanup is not approval to stop.
        $operations = array(
            'background work' => array(static function () use ($reason) {
                $pending = self::stop_owned_background_work($reason);
                return empty($pending) ? true : new WP_Error('ultracache_background_cleanup_failed', implode('; ', $pending));
            }, false, 'background-work'),
            'advanced-cache.php' => array(static function () {
                $warnings = array();
                $result = self::sync_page_cache_bootstrap(false, true, $warnings);
                return is_wp_error($result) ? $result : array('success' => true, 'warnings' => $warnings);
            }, true, 'page-cache-runtime'),
            'Apache static HTML rules' => array(static function () { return self::sync_apache_static_html_delivery_rules(false); }, true, 'apache-static-rules'),
            'LiteSpeed rules' => array(static function () { return self::sync_litespeed_cache_rules(false); }, true, 'litespeed-rules'),
        );
        if (class_exists('Ultra_Cache_Object_Cache_Manager')) {
            // The explicit keep-files policy retains the inactive namespace.
            // Activation flushes it before the persistent runtime is reused.
            if ($flush_object_cache && method_exists('Ultra_Cache_Object_Cache_Manager', 'flush_cache_with_report')) {
                $operations['object-cache flush'] = array(static function () {
                    if (!ultracache_is_owned_dropin_contents('object-cache.php', ultracache_read_dropin('object-cache.php'))) { return true; }
                    return Ultra_Cache_Object_Cache_Manager::flush_cache_with_report(true, true);
                }, false, 'object-cache-flush');
            }
            if (method_exists('Ultra_Cache_Object_Cache_Manager', 'maybe_remove_dropin')) {
                $operations['object-cache.php'] = array(static function () { return Ultra_Cache_Object_Cache_Manager::maybe_remove_dropin(); }, true, 'object-cache-runtime');
            }
        }
        $operations['browser-cache rules'] = array(static function () { return self::sync_browser_cache_rules(false); }, false, 'browser-cache-rules');
        foreach ($operations as $target => $operation) {
            $result = self::attempt_deactivation_cleanup($operation[0]);
            if (!is_wp_error($result)) {
                if (is_array($result) && !empty($result['warnings'])) { $warnings = array_merge($warnings, $result['warnings']); }
                continue;
            }
            $message = $target . ': ' . implode('; ', $result->get_error_messages());
            if ($operation[1]) { $failed[] = $message; } else { $warnings[] = $message; }
            ultracache_lifecycle_cleanup_attempt(static fn() => $result, $target, $operation[2], $pending);
            if (class_exists('Ultra_Cache_Error_History')) {
                $file = '';
                if ('wp-config.php' === $target) {
                    try { $file = (string) self::get_wp_config_path(); } catch (\Throwable $error) { /* Diagnostic path lookup cannot stop shutdown. */ }
                }
                $recorded = Ultra_Cache_Error_History::record('deactivation', 'wp-config.php' === $target ? 'config_cleanup_incomplete' : ($operation[1] ? 'runtime_cleanup_failed' : 'cleanup_incomplete'),
                    $message, array('action' => (string) $reason, 'file' => $file, 'stage' => $operation[2], 'detail' => implode(', ', $result->get_error_codes())));
                if (!$recorded) {
                    $delivery_error = Ultra_Cache_Error_History::get_record_error();
                    if ('' === $delivery_error && isset($GLOBALS['wpdb']->last_error)) { $delivery_error = (string) $GLOBALS['wpdb']->last_error; }
                    try { error_log('UltraCache deactivation cleanup incomplete: ' . $message . ' History delivery failed. ' . $delivery_error); }
                    catch (\Throwable $error) { /* Diagnostic delivery cannot cancel independent shutdown work. */ }
                }
            }
        }
        if ($failed) {
            return new WP_Error('ultracache_deactivation_cleanup_failed',
                self::maybe_translate('UltraCache cleanup did not finish. Check filesystem/database permissions. Pending targets: ')
                . implode(', ', $failed), array('failed' => $failed, 'warnings' => $warnings, 'failedTargets' => array_values($pending)));
        }
        return array('success' => true, 'warnings' => $warnings, 'failedTargets' => array_values($pending));
    }

    // Settings methods live in includes/settings/class-settings-trait.php.


private static function get_uninstall_cleanup_policy($policy = null)
{
if (null !== $policy && '' !== trim((string) $policy)) {
    return self::sanitize_uninstall_cleanup_policy($policy);
}

$settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
if (is_array($settings) && isset($settings['uninstallCleanupPolicy'])) {
    return self::sanitize_uninstall_cleanup_policy($settings['uninstallCleanupPolicy']);
}

return 'delete_everything';
}

private static function drop_plugin_custom_tables(array &$failures = array(), array $preserved_media_tables = array(), $keep_settings = false)
{
    $preserved = $keep_settings ? array_merge($preserved_media_tables, array('ultracache_storage_lifecycle')) : $preserved_media_tables;
    return ultracache_lifecycle_drop_tables(array_diff(ultracache_owned_custom_table_basenames(), $preserved), $failures);
}

private static function delete_option_rows_by_like_patterns(array $patterns, array &$failures = array())
{
    return ultracache_lifecycle_delete_option_patterns($patterns, $failures);
}

private static function delete_generated_runtime_asset_directories(array &$failures, array &$events, ?array $buckets = null)
{
    // Each selected bucket is an independent removal. Missing optional inventory
    // or an earlier directory failure is not permission to skip the next one.
    foreach ($buckets ?? ultracache_disposable_generated_buckets() as $bucket) {
        $relative = 'ultracache/' . $bucket;
        ultracache_lifecycle_cleanup_filesystem(static function () use ($relative) {
            $dir = ultracache_uploads_storage_dir($relative);
            if (!is_string($dir) || '' === $dir) { return new WP_Error('ultracache_cleanup_path_unavailable', 'The uploads path could not be resolved for ' . $relative . '.'); }
            $owner='ultracache/analytics-source'===$relative?ultracache_lifecycle_hold_publication($dir,'owner'):null;
            if (is_wp_error($owner)) { return $owner; }
            try { return ultracache_safe_rmdir($dir, 'delete_all_plugin_data generated runtime asset dir'); }
            finally { ultracache_lifecycle_release_publication($owner); }
        }, 'uploads/' . $relative, 'generated-files-delete', $failures, $events);
    }
}

private static function delete_plugin_options_and_transients($keep_settings = false, $keep_tables = false, array &$failures = array(), array $preserved_media_tables = array())
{
global $wpdb;

$keep_settings = (bool) $keep_settings;
$keep_tables = (bool) $keep_tables;

$option_names = ultracache_owned_cleanup_option_names($keep_settings, $keep_tables, !empty($preserved_media_tables));

if (!$keep_settings) {
    ultracache_lifecycle_delete_user_metadata('ultracache_admin_theme', $failures);
}

foreach ($option_names as $option_name) {
    ultracache_lifecycle_delete_option($option_name, false, $failures);
    ultracache_lifecycle_delete_option($option_name, true, $failures);
}

foreach (self::get_legacy_transient_names() as $legacy_transient) {
    ultracache_lifecycle_cleanup_attempt(static function () use ($legacy_transient) { self::delete_legacy_transient($legacy_transient); return true; }, $legacy_transient, 'legacy-transient-delete', $failures);
}

foreach (array('ultracache_state:admin.notice.', ultracache_private_store_profile_state_prefix()) as $prefix) {
    ultracache_lifecycle_delete_state_prefix($prefix, $failures);
}

self::delete_option_rows_by_like_patterns(ultracache_owned_cleanup_option_patterns($keep_tables), $failures);
ultracache_lifecycle_delete_shared_apcu_epochs($failures);

if (!$keep_tables) {
    return self::drop_plugin_custom_tables($failures, $preserved_media_tables, $keep_settings);
}
return false;
}

public static function delete_all_plugin_data_and_deactivate($cleanup_policy = null)
{
if (!current_user_can('manage_options') || !current_user_can('activate_plugins')) {
    return new WP_Error('ultracache_forbidden', __('Deleting UltraCache data and deactivating the plugin requires manage_options and activate_plugins permissions.', 'ultracache'));
}

if (!defined('ULTRACACHE_UNINSTALL_IN_PROGRESS')) {
    define('ULTRACACHE_UNINSTALL_IN_PROGRESS', true);
}

$cleanup_policy = self::get_uninstall_cleanup_policy($cleanup_policy);
$keep_settings = in_array($cleanup_policy, array('plugin_only', 'keep_settings', 'keep_settings_tables'), true);
$keep_tables = in_array($cleanup_policy, array('plugin_only', 'keep_settings_tables'), true);
$delete_cache_files = ('plugin_only' !== $cleanup_policy);
$delete_options = ('plugin_only' !== $cleanup_policy);

// Publish the requested deactivation before removing migration/schema state.
// Otherwise another bootstrap can see an active plugin with missing version
// markers and reinstall the resources this command is deleting.
if (!function_exists('deactivate_plugins')) {
    ultracache_require_wordpress_admin_include('plugin.php', 'deactivate_plugins');
}
if (function_exists('deactivate_plugins')) {
    // Core's default removes both current-site and network activation entries.
    // A multisite installation does not mean this plugin is network-only.
    deactivate_plugins(ULTRACACHE_BASENAME);
}

$failures = array();
$retained_storage = $delete_cache_files ? ultracache_lifecycle_begin_storage_cleanup($keep_tables,$failures,$keep_settings) : null;
$runtime_cleanup = self::cleanup_managed_runtime_for_deactivation('delete-all-data', $delete_cache_files);
// Keep real runtime failures in the final partial result. They do not veto
// independently requested file/SQL cleanup or core deactivation.
if (is_wp_error($runtime_cleanup)) { $runtime_cleanup = $runtime_cleanup->get_error_data(); }
$filesystem_failures = array(); $filesystem_events = array();
$preserved_media_tables = !$keep_tables ? ultracache_lifecycle_media_restore_tables($failures) : array();
$publication = $delete_cache_files ? ultracache_lifecycle_hold_publication(ULTRACACHE_CACHE_DIR) : null;
if (is_wp_error($publication)) { ultracache_lifecycle_cleanup_attempt(static fn()=>$publication,ULTRACACHE_CACHE_DIR,'publication-owner',$filesystem_failures); }

try {
if ($delete_cache_files && !is_wp_error($publication)) {
    foreach (array('ULTRACACHE_CACHE_DIR', 'ULTRACACHE_OBJECT_CACHE_DIR') as $constant) {
        $target = defined($constant) ? constant($constant) : $constant;
        $context = $constant === 'ULTRACACHE_OBJECT_CACHE_DIR' ? 'delete_all_plugin_data object cache dir' : 'delete_all_plugin_data cache dir';
        ultracache_lifecycle_cleanup_filesystem(static function () use ($constant, $context) {
            if (!defined($constant)) { return new WP_Error('ultracache_cleanup_path_unavailable', 'The cache directory is unavailable: ' . $constant); }
            return ultracache_safe_rmdir(constant($constant), $context);
        }, $target, 'cache-files-delete', $filesystem_failures, $filesystem_events);
    }
    self::delete_generated_runtime_asset_directories($filesystem_failures, $filesystem_events);
}

// Keep converted media files by design. ULTRACACHE_AVIF_DIR and ULTRACACHE_WEBP_DIR
// are intentionally not removed here.
if ($delete_options) {
    $tables_removed = self::delete_plugin_options_and_transients($keep_settings, $keep_tables, $failures, $preserved_media_tables);
    if ($tables_removed) {
        self::delete_generated_runtime_asset_directories($filesystem_failures, $filesystem_events, ultracache_owned_state_buckets());
    }
}
ultracache_lifecycle_finish_storage_cleanup($retained_storage, !$failures && !$filesystem_failures && empty($runtime_cleanup['failedTargets']), $failures);
} finally { ultracache_lifecycle_release_publication($publication); }
self::reset_settings_cache();

$deactivated = function_exists('is_plugin_active') && !is_plugin_active(ULTRACACHE_BASENAME);
if (!$deactivated) {
    ultracache_lifecycle_cleanup_attempt(static fn() => new WP_Error('ultracache_deactivation_incomplete', 'WordPress still lists UltraCache as active.'), ULTRACACHE_BASENAME, 'deactivate', $failures);
}
ultracache_lifecycle_report_sql_failures($failures, $keep_tables, 'deactivation');
ultracache_lifecycle_report_filesystem_events($filesystem_events, $keep_tables, 'deactivation');
if (!$keep_tables) {
    // The selected DROP removed History; retain the original runtime causes
    // through the existing native diagnostic transport without recreating it.
    ultracache_lifecycle_report_cleanup_failures($runtime_cleanup['failedTargets'] ?? array(), false, 'deactivation', 'runtime_cleanup_failed', 'runtime cleanup incomplete');
}
$failures = array_merge($failures, $filesystem_failures, $runtime_cleanup['failedTargets'] ?? array());
$warnings = $runtime_cleanup['warnings'] ?? array();
foreach ($failures as $failure) { $warnings[] = $failure['target'] . ': ' . $failure['message']; }
$warnings = array_values(array_unique($warnings));

$messages = array(
    'plugin_only' => 'UltraCache was deactivated. Settings, custom tables, cache files, and converted media were kept.',
    'keep_settings' => 'UltraCache was deactivated. Settings were kept; runtime/cache files and custom tables were removed. Converted media folders were not deleted.',
    'keep_settings_tables' => 'UltraCache was deactivated. Settings and custom tables were kept; runtime/cache files were removed. Converted media folders were not deleted.',
    'delete_everything' => 'UltraCache data was deleted and the plugin was deactivated. Converted media folders were not deleted.',
);
if ($preserved_media_tables) {
    foreach ($messages as &$message) { $message .= ' Media replacement journals and restore data were preserved.'; }
    unset($message);
}

return array(
    'success' => $deactivated && !$failures,
    'deactivated' => $deactivated,
    'cleanupComplete' => !$failures && !$warnings,
    'failedTargets' => array_values($failures),
    'cleanupPolicy' => $cleanup_policy,
    'message' => $warnings
        ? ($deactivated ? __('UltraCache was deactivated. Cleanup remains incomplete:', 'ultracache') : __('UltraCache cleanup and deactivation remain incomplete:', 'ultracache')) . ' ' . implode('; ', $warnings)
        : (isset($messages[$cleanup_policy]) ? $messages[$cleanup_policy] : $messages['delete_everything']),
    'warnings' => $warnings,
    'settingsKept' => $keep_settings,
    'tablesKept' => $keep_tables,
    'mediaRestoreDataKept' => !empty($preserved_media_tables) || $keep_tables,
    'cacheFilesKept' => !$delete_cache_files,
    'mediaFoldersKept' => array(
        'avif' => defined('ULTRACACHE_AVIF_DIR') ? ULTRACACHE_AVIF_DIR : '',
        'webp' => defined('ULTRACACHE_WEBP_DIR') ? ULTRACACHE_WEBP_DIR : '',
    ),
);
}

    /**
     * Return the schema-lifecycle contract version.
     *
     * Bump this only when UltraCache-owned schema lifecycle expectations change.
     * Normal plugin releases do not need to re-verify every custom table.
     *
     * @return string
     */
    private static function get_schema_lifecycle_contract_version()
    {
        return '13';
    }

    /**
     * Return the option key storing the completed schema-lifecycle contract.
     *
     * @return string
     */
    private static function get_schema_lifecycle_contract_option_key()
    {
        return 'ultracache_schema_lifecycle_contract_version';
    }

    /**
     * Return the shared lock serializing UltraCache schema lifecycle work.
     *
     * @return string
     */
    private static function get_schema_lifecycle_upgrade_lock_name()
    {
        return 'ultracache_schema_upgrade_v1';
    }

    /**
     * Return whether the current schema-lifecycle contract has completed.
     *
     * @return bool
     */
    private static function schema_lifecycle_contract_is_current()
    {
        return self::get_schema_lifecycle_contract_version()
            === (string) get_option(self::get_schema_lifecycle_contract_option_key(), '');
    }

    /**
     * Run the one-time schema lifecycle after a schema-contract upgrade.
     *
     * This hook is intentionally cheap after completion: one option read and
     * return. Heavy SHOW/dbDelta/ALTER work is serialized behind the shared
     * schema-upgrade lock and never runs concurrently across requests.
     *
     * @return array<string,mixed>
     */
    public static function maybe_run_schema_lifecycle_upgrade()
    {
        if (self::schema_lifecycle_contract_is_current()) {
            return array('success' => true, 'skipped' => true, 'reason' => 'schema_contract_current');
        }

        return self::run_schema_lifecycle_upgrade('plugin_upgrade', false);
    }

    /**
     * Explicitly verify/repair the centralized UltraCache schema lifecycle.
     *
     * @param string $context Invocation context.
     * @return array<string,mixed>
     */
    public static function repair_schema_lifecycle($context = 'repair')
    {
        return self::run_schema_lifecycle_upgrade($context, true);
    }

    /**
     * Serialize schema verification/migration for runtime-critical UltraCache
     * tables and the existing activation-owned component schemas.
     *
     * The lock table bootstraps itself through its narrow option lock. Once it
     * is ready, every later custom-table ensure in this lifecycle runs under a
     * single token-owned DB lock. Only the lock owner may execute schema DDL.
     *
     * @param string $context Invocation context.
     * @param bool   $force   Force structural verification even when the
     *                        lifecycle contract is already current.
     * @return array<string,mixed>
     */
    private static function run_schema_lifecycle_upgrade($context, $force = false)
    {
        $context = sanitize_key((string) $context);
        $force = (bool) $force;

        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return array('success' => false, 'reason' => 'uninstall_in_progress');
        }

        if (!$force && self::schema_lifecycle_contract_is_current()) {
            return array('success' => true, 'skipped' => true, 'reason' => 'schema_contract_current');
        }

        if (!function_exists('ultracache_ensure_locks_table') || !ultracache_ensure_locks_table($force)) {
            return array('success' => false, 'reason' => 'schema_lock_storage_unavailable');
        }

        if (!function_exists('ultracache_acquire_lock') || !function_exists('ultracache_release_lock')) {
            return array('success' => false, 'reason' => 'schema_lock_api_unavailable');
        }

        $token = 'schema-upgrade-' . gmdate('YmdHis') . '-' . wp_generate_password(20, false, false);
        $lock_name = self::get_schema_lifecycle_upgrade_lock_name();
        $lock_ttl = max(60, min(600, (int) apply_filters('ultracache_schema_upgrade_lock_ttl', 180)));
        $payload = array(
            'context' => $context,
            'contractVersion' => self::get_schema_lifecycle_contract_version(),
            'pluginVersion' => defined('ULTRACACHE_VERSION') ? (string) ULTRACACHE_VERSION : '',
        );

        if (!ultracache_acquire_lock($lock_name, $token, $lock_ttl, $payload)) {
            // During a one-time plugin/schema upgrade, let the sole owner finish
            // before UltraCache's later bootstrap paths can observe a half-migrated
            // schema. This wait never runs after the contract marker is current.
            if (!$force) {
                $wait_attempts = max(1, min(100, (int) apply_filters('ultracache_schema_upgrade_wait_attempts', 40)));
                $wait_micros = max(10000, min(250000, (int) apply_filters('ultracache_schema_upgrade_wait_micros', 100000)));
                for ($attempt = 0; $attempt < $wait_attempts; $attempt++) {
                    usleep($wait_micros);
                    if (self::schema_lifecycle_contract_is_current()) {
                        return array('success' => true, 'skipped' => true, 'reason' => 'schema_contract_completed_by_peer');
                    }
                }
            }
            return array('success' => false, 'reason' => 'schema_upgrade_locked');
        }

        try {
            // Another request may have completed the lifecycle while this
            // request was acquiring the shared lock.
            if (!$force && self::schema_lifecycle_contract_is_current()) {
                return array('success' => true, 'skipped' => true, 'reason' => 'schema_contract_completed_by_peer');
            }

            $results = array();
            $critical_ready = true;

            $media = self::get_media_instance();
            if ($media && method_exists($media, 'ensure_media_queue_table')) {
                $results['mediaQueue'] = (bool) $media->ensure_media_queue_table(true);
                $critical_ready = $critical_ready && $results['mediaQueue'];
            } else {
                $results['mediaQueue'] = false;
                $critical_ready = false;
            }

            if ($media && method_exists($media, 'ensure_media_page_refs_table')) {
                $results['mediaPageRefs'] = (bool) $media->ensure_media_page_refs_table(true);
                $critical_ready = $critical_ready && $results['mediaPageRefs'];
            } else {
                $results['mediaPageRefs'] = false;
                $critical_ready = false;
            }

            $results['cacheAssetRefs'] = (bool) self::ensure_cache_asset_refs_table(true);
            $critical_ready = $critical_ready && $results['cacheAssetRefs'];

            $results['cssRewriteMap'] = (bool) self::ensure_css_rewrite_map_table(true);
            $critical_ready = $critical_ready && $results['cssRewriteMap'];

            // These component schemas were already activation-owned. Keep them
            // inside the same global lifecycle lock so their dbDelta work cannot
            // overlap the runtime-critical schema upgrades above.
            if (class_exists('Ultra_Cache_Rest_API') && method_exists('Ultra_Cache_Rest_API', 'get_instance')) {
                $rest_api = Ultra_Cache_Rest_API::get_instance();
                if ($rest_api && method_exists($rest_api, 'ensure_action_jobs_table')) {
                    $results['actionJobs'] = (bool) $rest_api->ensure_action_jobs_table(true);
                    $critical_ready = $critical_ready && $results['actionJobs'];
                }
            }

            $results['cronWarmQueue'] = (bool) self::ensure_cron_warm_queue_table(true);
            $critical_ready = $critical_ready && $results['cronWarmQueue'];

            // Retire the removed request-counter stores through the normal
            // schema lifecycle. No data copy, backup table or settings reset.
            $counter_cleanup_failures = array();
            $results['retiredRequestCounters'] = ultracache_lifecycle_drop_tables(
                array('ultracache_analytics', 'ultracache_analytics_sources'), $counter_cleanup_failures);
            $critical_ready = $critical_ready && $results['retiredRequestCounters'];
            ultracache_lifecycle_delete_state_prefix('ultracache_state:dashboard.stats_snapshot', $counter_cleanup_failures);
            ultracache_lifecycle_delete_option('ultracache_analytics_db_version', false, $counter_cleanup_failures);
            $counter_cleanup_events = array();
            self::delete_generated_runtime_asset_directories($counter_cleanup_failures, $counter_cleanup_events, array('analytics-source'));
            $stored_settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
            if (is_array($stored_settings) && array_key_exists('cacheStatsEnabled', $stored_settings)) {
                unset($stored_settings['cacheStatsEnabled']);
                update_option(ULTRACACHE_SETTINGS_KEY, $stored_settings, false);
                self::reset_settings_cache();
            }
            $varnish_operations = get_option('ultracache_varnish_metrics_v1', array());
            if (is_array($varnish_operations) && (isset($varnish_operations['esi']) || isset($varnish_operations['esiHourly']))) {
                unset($varnish_operations['esi'], $varnish_operations['esiHourly']);
                $varnish_operations['version'] = 5;
                update_option('ultracache_varnish_metrics_v1', $varnish_operations, false);
            }
            if ($counter_cleanup_failures) { $critical_ready = false; }
            if (class_exists('Ultra_Cache_Engine') && method_exists('Ultra_Cache_Engine', 'ensure_lcp_observations_table')) {
                $results['lcpObservations'] = (bool) Ultra_Cache_Engine::ensure_lcp_observations_table(true);
                $critical_ready = $critical_ready && $results['lcpObservations'];
            }

            require_once dirname(__DIR__).'/collector/class-collector-store.php';
            require_once dirname(__DIR__).'/collector/class-processing-results.php';
            require_once dirname(__DIR__).'/storage/class-css-build-store.php';
            require_once dirname(__DIR__).'/storage/class-html-route-store.php';
            $schema_errors = array();
            if ($counter_cleanup_failures) { $schema_errors['retiredRequestCounters'] = $counter_cleanup_failures; }
            // Image capabilities no longer select HTML objects or Warm passes.
            // Retire their old records through the existing lifecycle authority.
            $image_negotiation_cleanup_failures = array();
            ultracache_lifecycle_delete_state_prefix('ultracache_state:varnish.html_variants', $image_negotiation_cleanup_failures);
            ultracache_lifecycle_delete_option('ultracache_varnish_html_variant_capability_v1', false, $image_negotiation_cleanup_failures);
            $results['retiredHtmlImageNegotiation'] = empty($image_negotiation_cleanup_failures);
            if ($image_negotiation_cleanup_failures) { $schema_errors['retiredHtmlImageNegotiation'] = $image_negotiation_cleanup_failures; }
            $critical_ready = $critical_ready && $results['retiredHtmlImageNegotiation'];
            require_once dirname(__DIR__).'/object-cache/class-object-cache-recovery-store.php';
            $results['objectRecovery'] = Ultra_Cache_Object_Cache_Recovery_Store::ensure_schema(true);
            if (!$results['objectRecovery']) { $schema_errors['objectRecovery'] = Ultra_Cache_Object_Cache_Recovery_Store::error(); }
            $css_schema = Ultra_Cache_CSS_Build_Store::install(true);
            $results['cssBuilds'] = !is_wp_error($css_schema);
            if (is_wp_error($css_schema)) { $schema_errors['cssBuilds'] = $css_schema->get_error_message(); }
            $collector_schema = Ultra_Cache_Collector_Store::install(true);
            $results['collector'] = !is_wp_error($collector_schema);
            if (is_wp_error($collector_schema)) { $schema_errors['collector'] = $collector_schema->get_error_message(); }
            $results['processingResults'] = Ultra_Cache_Processing_Results::install(true);
            if (!$results['processingResults']) { $schema_errors['processingResults'] = (string) $GLOBALS['wpdb']->last_error; }
            $critical_ready = $critical_ready && $results['objectRecovery'] && $results['cssBuilds'] && $results['collector'] && $results['processingResults'];

            $results['profileDocuments'] = class_exists('Ultra_Cache_Engine') && Ultra_Cache_Engine::ensure_private_profile_schema(true);
            $critical_ready = $critical_ready && $results['profileDocuments'];
            $results['htmlRoutes'] = Ultra_Cache_HTML_Route_Store::install();
            $critical_ready = $critical_ready && $results['htmlRoutes'];

            $collations = ultracache_normalize_owned_sql_collations();
            $results['sqlCollation'] = !is_wp_error($collations);
            if (is_wp_error($collations)) { $schema_errors['sqlCollation'] = $collations->get_error_message(); }
            $critical_ready = $critical_ready && $results['sqlCollation'];

            if ($critical_ready) {
                $affected = self::get_engine_instance()->upgrade_affected_url_batch_storage();
                $results['affectedBatchStorage'] = !is_wp_error($affected);
                if (is_wp_error($affected)) { $schema_errors['affectedBatchStorage'] = $affected->get_error_message(); }
                $critical_ready = $critical_ready && $results['affectedBatchStorage'];
            }

            if (!$critical_ready) {
                return array(
                    'success' => false,
                    'reason' => 'critical_schema_incomplete',
                    'results' => $results,
                    'schemaErrors' => $schema_errors,
                );
            }

            // A storage reset already purged HTML under its initialization owner.
            // A ready-storage schema upgrade retires HTML through the normal
            // publication owner before publishing the new delivery contract.
            if ('sql-storage-initialize' !== $context) {
                $engine = self::get_engine_instance();
                if (!$engine || !$engine->purge_html_cache_for_delivery_change()) {
                    return array('success' => false, 'reason' => 'html_delivery_retirement_failed', 'results' => $results);
                }
                self::sync_page_cache_bootstrap();
                if (false === self::sync_apache_static_html_delivery_rules() || false === self::sync_litespeed_cache_rules()) {
                    return array('success' => false, 'reason' => 'html_delivery_rules_failed', 'results' => $results);
                }

            }

            // Tiny lifecycle marker is autoloaded intentionally: the normal
            // plugins_loaded fast path must not add an individual option query to
            // every frontend request after schema initialization has completed.
            update_option(
                self::get_schema_lifecycle_contract_option_key(),
                self::get_schema_lifecycle_contract_version(),
                true
            );

            return array(
                'success' => true,
                'skipped' => false,
                'results' => $results,
            );
        } finally {
            ultracache_release_lock($lock_name, $token);
        }
    }

    public static function activate()
    {
        // Teardown has retired this request. Core activation in a new request
        // initializes its own storage; this loaded callback must not revive it.
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return;
        }
        self::set_elementor_cache_invalidation_hooks(self::$instance, true);
        self::ensure_directories();
        self::cleanup_legacy_dropin_backup_directory();

        // Do not create a full settings row on first install. Missing boolean
        // switches are treated as off at runtime; non-boolean settings use safe
        // runtime fallbacks until the user explicitly saves settings or applies Optimal Settings.
        self::reset_settings_cache();

        // Retained HTML predates any edits made while this plugin was inactive.
        // Invalidate only rendered HTML before reinstalling its delivery runtime.
        $settings = self::get_dashboard_settings();
        if (!empty($settings['pageCacheEnabled'])) {
            $engine = self::get_engine_instance();
            if (!$engine || !$engine->purge_html_cache_for_delivery_change()) {
                wp_die(esc_html__('UltraCache could not clear retained HTML before enabling Page Cache. Check filesystem permissions and Error History, then retry activation.', 'ultracache'),
                    esc_html__('UltraCache activation failed', 'ultracache'), array('response' => 500, 'back_link' => true));
            }
        }
        self::sync_page_cache_bootstrap();
        self::sync_scheduled_events();
        // Centralized schema lifecycle: the lock table bootstraps first, then
        // all activation-owned custom-table verification runs under one shared
        // schema-upgrade lock.
        self::run_schema_lifecycle_upgrade('activation', true);
        $browser_cache_sync = self::sync_browser_cache_rules();
        if (false === $browser_cache_sync) {
            self::persist_admin_notice('browser_cache_rules_sync_failed', 'warning', 90);
        }
        $apache_static_sync = self::sync_apache_static_html_delivery_rules();
        if (false === $apache_static_sync) {
            self::persist_admin_notice('apache_static_rules_sync_failed', 'warning', 90);
        }
        if (method_exists(__CLASS__, 'refresh_litespeed_esi_capability_from_persisted_detection')) {
            self::refresh_litespeed_esi_capability_from_persisted_detection('ultracache-activation');
        }
        $litespeed_sync = self::sync_litespeed_cache_rules();
        if (false === $litespeed_sync) {
            self::persist_admin_notice('litespeed_cache_rules_sync_failed', 'warning', 90);
        }

        if (class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'sync_dropin')) {
            Ultra_Cache_Object_Cache_Manager::sync_dropin();
            if (method_exists('Ultra_Cache_Object_Cache_Manager', 'flush_cache')) {
                Ultra_Cache_Object_Cache_Manager::flush_cache(true, true);
            }
        }
    }

}
