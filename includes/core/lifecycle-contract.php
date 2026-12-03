<?php
/** Shared ownership inventories for loaded lifecycle and standalone uninstall. */
if (!defined('ABSPATH')) { exit; }

// One contract for normal initialization and standalone Core cleanup.
const ULTRACACHE_SQL_STORAGE_REVISION = 2;
require_once __DIR__ . '/filesystem-provider.php';
require_once __DIR__ . '/lifecycle-sql-cleanup.php';
require_once __DIR__ . '/lifecycle-filesystem-cleanup.php';
require_once __DIR__ . '/lifecycle-background-cleanup.php';
require_once __DIR__ . '/lifecycle-media-restore.php';

function ultracache_owned_custom_table_basenames()
{
    return array('ultracache_media_queue', 'ultracache_media_queue_units', 'ultracache_media_page_refs',
        'ultracache_media_replacement_items', 'ultracache_media_replacement_attachment_plans',
        'ultracache_media_replacement_refs', 'ultracache_media_replacement_ref_index',
        'ultracache_media_replacement_file_refs', 'ultracache_media_replacement_theme_css_files',
        'ultracache_media_replacement_workflow_state', 'ultracache_action_jobs', 'ultracache_js_diagnostic_jobs',
        'ultracache_cron_warm_queue', 'ultracache_analytics', 'ultracache_analytics_sources', 'ultracache_object_recovery', 'ultracache_errors',
        'ultracache_profile_refs', 'ultracache_profile_documents', 'ultracache_profile_parts',
        'ultracache_lcp_observations', 'ultracache_html_routes', 'ultracache_cache_asset_refs', 'ultracache_processing_results', 'ultracache_css_rewrite_map',
        'ultracache_css_builds', 'ultracache_css_nodes', 'ultracache_css_parts', 'ultracache_css_sources', 'ultracache_css_observations', 'ultracache_css_assets',
        'ultracache_collector_contexts', 'ultracache_collector_registries', 'ultracache_collector_assets', 'ultracache_collector_members',
        'ultracache_collector_captures', 'ultracache_collector_plans', 'ultracache_collector_jobs', 'ultracache_collector_session_observations',
        'ultracache_processing_dependencies', 'ultracache_processing_assets', 'ultracache_locks', 'ultracache_storage_lifecycle');
}

/** Exact owned option inventory shared by manual cleanup and standalone uninstall.
 * Retained settings/table metadata follow the selected policy; no prefix-wide deletion.
 */
function ultracache_owned_cleanup_option_names($keep_settings = false, $keep_tables = false, $keep_media_restore = false)
{
    $options = array(
        'ultracache_action_queue_heavy_lock_v1',
        'ultracache_affected_url_batch_v1',
        'ultracache_apache_static_capability_v1',
        'ultracache_avif_encoder_self_test_v1',
        'ultracache_crawl_scope_summary',
        'ultracache_critical_css_candidate_v1',
        'ultracache_critical_css_epoch_v1',
        'ultracache_cron_warm_lock_atomic',
        'ultracache_cron_warm_state',
        'ultracache_elementor_js_compatibility_knowledge',
        'ultracache_elementor_purge_pending',
        'ultracache_external_cache_detection',
        'ultracache_last_css_bundle_summary',
        'ultracache_lcp_last_refresh',
        'ultracache_litespeed_automation_contract',
        'ultracache_litespeed_detection_v1',
        'ultracache_litespeed_diagnostic_behavior_v1',
        'ultracache_litespeed_esi_capability_v1',
        'ultracache_litespeed_metrics_v1',
        'ultracache_litespeed_refresh_ahead_state_v1',
        'ultracache_litespeed_refresh_candidates_v1',
        'ultracache_litespeed_rules_state_v1',
        'ultracache_litespeed_semantic_rules_contract',
        'ultracache_locks_schema_install_lock',
        'ultracache_manual_warm_state',
        'ultracache_media_background_paused_v1',
        'ultracache_media_background_paused_v2',
        'ultracache_media_diagnostics_v1',
        'ultracache_media_file_counts',
        'ultracache_media_library_conversion_test_sample_v1',
        'ultracache_media_library_conversion_test_v1',
        'ultracache_media_queue_build_state_v1',
        'ultracache_media_queue_rebuild_generation_v1',
        'ultracache_media_replacement_active_job_v1',
        'ultracache_media_replacement_active_job_v2',
        'ultracache_media_replacement_cli_pause_request_v1',
        'ultracache_media_replacement_intermediate_expand_v1',
        'ultracache_media_replacement_readiness_v1',
        'ultracache_media_replacement_ref_index_scan_v1',
        'ultracache_media_replacement_ref_index_specs_v1',
        'ultracache_media_replacement_theme_css_scan_manifest_v1',
        'ultracache_media_replacement_theme_css_scan_state',
        'ultracache_media_replacement_theme_css_stream_state_v1',
        'ultracache_media_replacement_workflow_state_v1',
        'ultracache_media_stale_worker_state_v1',
        'ultracache_media_storage_stats_v2',
        'ultracache_multilingual_topology_v1',
        'ultracache_object_cache_last_flush_report',
        'ultracache_opcache_last_flush_at',
        'ultracache_runtime_js_scan_javascript_strategy_dirty',
        'ultracache_runtime_js_scan_last_javascript_strategy',
        'ultracache_runtime_js_scan_owned_safeguards_v1',
        'ultracache_settings_google_fonts_last_scan',
        'ultracache_setup_wizard_state_v1',
        'ultracache_varnish_diagnostic_accept_vcl_v1',
        'ultracache_varnish_diagnostic_basic_v1',
        'ultracache_varnish_diagnostic_flush_scope_v1',
        'ultracache_varnish_diagnostic_multi_endpoint_v1',
        'ultracache_varnish_diagnostic_soft_purge_v1',
        'ultracache_varnish_diagnostic_validators_v1',
        'ultracache_varnish_endpoint_capabilities_v1',
        'ultracache_varnish_esi_capability_v1',
        'ultracache_varnish_html_ttl_default_migration_v1',
        'ultracache_varnish_html_variant_capability_v1',
        'ultracache_varnish_metrics_v1',
        'ultracache_varnish_refresh_ahead_state_v1',
        'ultracache_varnish_refresh_candidates_v1',
        'ultracache_warm_runtime_reset_state',
        'ultracache_warm_runtime_reset_version',
        'ultracache_warmup_generation',
        'ultracache_woocommerce_endpoint_contract_v1',
        'ultracache_wp_cache_managed',
        'ultracache_wpml_topology_v1',
    );
    // Preserve configured runtime key names supported by the loaded plugin.
    foreach (array('ULTRACACHE_CRON_WARM_STATE_KEY', 'ULTRACACHE_CRAWL_SCOPE_SUMMARY_KEY',
        'ULTRACACHE_WP_CACHE_MANAGED_KEY', 'ULTRACACHE_MANUAL_WARM_STATE_KEY') as $constant) {
        if (defined($constant)) { $options[] = constant($constant); }
    }
    if (defined('ULTRACACHE_CRON_WARM_LOCK_KEY')) { $options[] = ULTRACACHE_CRON_WARM_LOCK_KEY . '_atomic'; }
    if (!$keep_settings) {
        $options[] = 'ultracache_storage_revision';
        $options[] = 'ultracache_settings';
        $options[] = 'ultracache_cookie_recognition';
        if (defined('ULTRACACHE_SETTINGS_KEY')) { $options[] = ULTRACACHE_SETTINGS_KEY; }
    }
    if (!$keep_tables) {
        $options = array_merge($options, array(
            'ultracache_action_jobs_db_version',
            'ultracache_analytics_db_version',
            'ultracache_object_recovery_schema',
            'ultracache_profile_schema',
            'ultracache_cache_asset_ref_legacy_v2',
            'ultracache_cache_asset_refs_db_version',
            'ultracache_processing_results_db_version',
            'ultracache_css_store_schema',
            'ultracache_collector_store_schema',
            'ultracache_cron_warm_queue_db_version',
            'ultracache_css_rewrite_map_db_version',
            'ultracache_errors_db_version',
            'ultracache_js_diagnostic_queue_db_version',
            'ultracache_lcp_observations_db_version',
            'ultracache_locks_db_version',
            'ultracache_media_page_refs_db_version',
            'ultracache_media_queue_db_version',
            'ultracache_media_queue_units_db_version',
            'ultracache_media_queue_units_migration_state_v1',
            'ultracache_media_replacement_db_version',
            'ultracache_media_replacement_schema_lock_v1',
            'ultracache_schema_lifecycle_contract_version',
            // This wake-up hint belongs to the retained update journal in SQL.
            'ultracache_update_purge_pending',
        ));
    }
    if ($keep_media_restore) { $options = array_diff($options, ultracache_media_restore_option_names()); }
    return array_values(array_unique($options));
}

/** Legacy per-page choices follow retained diagnostics, unlike disposable notices/locks. */
function ultracache_owned_cleanup_option_patterns($keep_tables = false)
{
    $patterns = array('_transient_ultracache_%', '_transient_timeout_ultracache_%',
        '_site_transient_ultracache_%', '_site_transient_timeout_ultracache_%',
        'ultracache_google_fonts_lock_%', 'ultracache_apcu_epoch_%');
    if (!$keep_tables) { $patterns[] = 'ultracache_lcp_manual_selector_%'; }
    return $patterns;
}

function ultracache_owned_scheduled_hooks()
{
    return array(
        'ultracache_dashboard_messages_cleanup',
        'ultracache_scheduled_cache_cleanup', 'ultracache_scheduled_cache_cleanup_retry', 'ultracache_cache_asset_refs_gc',
        'ultracache_cache_asset_refs_gc_catchup', 'ultracache_cron_warm_tick',
        'ultracache_cron_warm_tick_kickoff', 'ultracache_flush_affected_url_batch',
        'ultracache_process_media_conversion_queue', 'ultracache_retry_update_purge', 'ultracache_retry_elementor_purge',
        'ultracache_cookie_database_update',
    );
}

function ultracache_disposable_generated_buckets()
{
    // Optimized images and theme CSS replacement backups are persistent user
    // media/restore data, deliberately excluded even when the plugin is deleted.
    return array('css-bundles', 'font-css', 'google-fonts', 'optimized-css',
        'deferred-inline-js', 'js-source-facts', 'theme-css-temp', 'js-bundles', 'varnishtest');
}

/** Discard native serving/recovery sources only after their SQL owners are removed. */
function ultracache_owned_state_buckets()
{
    return array('varnish-state', 'analytics-source');
}

function ultracache_private_store_profile_state_prefix()
{
    return 'ultracache_state:diagnostics.store_profile.';
}

function ultracache_is_owned_dropin_contents($basename, $contents)
{
    $markers = array('advanced-cache.php' => 'UltraCache advanced-cache drop-in',
        'object-cache.php' => 'UltraCache generated object-cache drop-in');
    if (!isset($markers[$basename]) || !is_string($contents)) { return false; }
    // The generated file identifies itself in its opening PHP docblock. A
    // product mention (even the full marker later in foreign code) is ambiguous.
    return 1 === preg_match('/\A\s*<\?php\s*\/\*\*?\s*\*?\s*'
        . preg_quote($markers[$basename], '/') . '\.(?:\s|\*)/', $contents);
}

/** Remove all argument sets once; a failed cron write is not progress. */
function ultracache_unschedule_owned_hook($hook, &$failure = null)
{
    global $wpdb;
    $failure = null;
    if (isset($wpdb->last_error)) { $wpdb->last_error = ''; }
    try { $result = wp_unschedule_hook($hook, true); }
    catch (\Throwable $error) { $result = new WP_Error('ultracache_unschedule_exception', $error->getMessage()); }
    $native_error = isset($wpdb->last_error) ? (string) $wpdb->last_error : '';
    if (false === $result || is_wp_error($result)) {
        $failure = is_wp_error($result) ? $result : new WP_Error('ultracache_unschedule_failed', __('WordPress rejected the cron update.', 'ultracache'));
        if ('' !== $native_error && !in_array($native_error, $failure->get_error_messages(), true)) {
            $failure->add('ultracache_cron_storage_failed', $native_error);
        }
        $failures = array();
        ultracache_lifecycle_cleanup_attempt(static fn() => $failure, $hook, 'unschedule', $failures);
        ultracache_lifecycle_report_cleanup_failures($failures, true, 'scheduler', 'unschedule_failed', 'unschedule incomplete');
        return false;
    }
    return true;
}

/** Keep scheduling acknowledgment separate from the work/settings that requested it. */
function ultracache_schedule_owned_event($timestamp, $hook, array $args = array(), $recurrence = '')
{
    global $wpdb;
    if (isset($wpdb->last_error)) { $wpdb->last_error = ''; }
    try {
        $result = '' === $recurrence
            ? wp_schedule_single_event($timestamp, $hook, $args, true)
            : wp_schedule_event($timestamp, $recurrence, $hook, $args, true);
    } catch (\Throwable $error) { $result = new WP_Error('ultracache_schedule_exception', $error->getMessage()); }
    $native_error = isset($wpdb->last_error) ? (string) $wpdb->last_error : '';
    if (true === $result) { return true; }
    $messages = is_wp_error($result) ? $result->get_error_messages() : array(__('WordPress rejected the cron update.', 'ultracache'));
    if ('' !== $native_error && !in_array($native_error, $messages, true)) { $messages[] = $native_error; }
    if (class_exists('Ultra_Cache_Error_History')) {
        Ultra_Cache_Error_History::record('scheduler', 'schedule_failed',
            sprintf(__('UltraCache work could not be scheduled: %s. %s', 'ultracache'), $hook,
                implode('; ', $messages)),
            array('action' => $hook, 'stage' => 'schedule', 'detail' => wp_json_encode(array('timestamp' => $timestamp, 'recurrence' => $recurrence))));
    }
    return false;
}

/** Clear only this argument set, including the scheduled/manual cleanup distinction. */
function ultracache_clear_owned_scheduled_hook($hook, array $args = array())
{
    $result = wp_clear_scheduled_hook($hook, $args, true);
    if (false !== $result && !is_wp_error($result)) { return true; }
    if (class_exists('Ultra_Cache_Error_History')) {
        Ultra_Cache_Error_History::record('scheduler', 'clear_failed',
            sprintf(__('Scheduled UltraCache work could not be cleared: %s. %s', 'ultracache'), $hook,
                is_wp_error($result) ? implode('; ', $result->get_error_messages()) : __('WordPress rejected the cron update.', 'ultracache')),
            array('action' => $hook, 'stage' => 'clear', 'detail' => wp_json_encode(array('arguments' => $args))));
    }
    return false;
}

function ultracache_unschedule_owned_events(array &$failures = array())
{
    $failed = array();
    foreach (ultracache_owned_scheduled_hooks() as $hook) {
        // Unschedule every argument set; clear_scheduled_hook() only clears [].
        $result = ultracache_lifecycle_cleanup_attempt(static function () use ($hook) {
            $failure = null;
            return ultracache_unschedule_owned_hook($hook, $failure) ? true : $failure;
        }, $hook, 'unschedule', $failures);
        if (is_wp_error($result)) { $failed[] = $hook; }
    }
    return $failed;
}

/** Write configuration using actual bytes; metadata/acknowledgements are not permission. */
function ultracache_write_wp_config_with_verification($filesystem, $config, $contents, $original_contents)
{
    return ultracache_write_file_with_verification($filesystem, $config, $contents, $original_contents,
        'wp-config.php', 'ultracache_wp_config');
}

/** Shared native file outcome; labels/codes describe the actual caller's resource. */
function ultracache_write_file_with_verification($filesystem, $path, $contents, $original_contents, $label, $error_prefix)
{
    if (!$filesystem || !method_exists($filesystem, 'put_contents') || !method_exists($filesystem, 'get_contents')) {
        return new WP_Error('ultracache_wp_filesystem_unavailable', sprintf(__('The WordPress Filesystem API is unavailable for updating %s.', 'ultracache'), $label));
    }

    $mode = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
    $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
    // Metadata and transport acknowledgements may be incomplete. The
    // requested bytes, rather than that status, establish the outcome.
    $filesystem->put_contents($provider_path, (string) $contents, $mode);
    $read_back = $filesystem->get_contents($provider_path);
    $verified = is_string($read_back)
        && hash_equals(hash('sha256', (string) $contents), hash('sha256', $read_back));

    if ($verified) {
        clearstatcache(true, $path);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
        return true;
    }

    if (is_string($read_back) && hash_equals(hash('sha256', (string) $original_contents), hash('sha256', $read_back))) {
        return new WP_Error($error_prefix . '_write_failed', sprintf(__('The %s update could not be written. The original content is unchanged.', 'ultracache'), $label));
    }
    $filesystem->put_contents($provider_path, (string) $original_contents, $mode);
    $restored_contents = $filesystem->get_contents($provider_path);
    $rollback_verified = is_string($restored_contents)
        && hash_equals(hash('sha256', (string) $original_contents), hash('sha256', $restored_contents));

    if (!$rollback_verified) {
        return new WP_Error($error_prefix . '_write_and_rollback_failed', sprintf(__('The %s update failed and the original content could not be verified after rollback.', 'ultracache'), $label));
    }
    clearstatcache(true, $path);
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
    return new WP_Error($error_prefix . '_write_failed', sprintf(__('The %s update failed verification. The original content was restored.', 'ultracache'), $label));
}
