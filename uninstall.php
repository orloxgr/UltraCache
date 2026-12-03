<?php
/**
 * UltraCache uninstall cleanup.
 *
 * Remove the UltraCache-managed wp-config.php secrets and flags, plugin settings,
 * runtime/cache files, generated cache files, scheduled events, UltraCache-managed
 * drop-ins, and UltraCache queue tables.
 * Keep native WP_CACHE=false only while an owned drop-in could not be removed.
 * Do not delete public optimized image derivatives from uploads automatically.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!defined('ULTRACACHE_UNINSTALL_IN_PROGRESS')) {
    define('ULTRACACHE_UNINSTALL_IN_PROGRESS', true);
}
require_once __DIR__ . '/includes/core/lifecycle-contract.php';

function ultracache_uninstall_normalize_path($path)
{
    $path = str_replace('\\', '/', (string) $path);
    $real = realpath($path);
    return false !== $real ? str_replace('\\', '/', $real) : $path;
}

function ultracache_uninstall_path_is_under($path, $root)
{
    $path = rtrim(ultracache_uninstall_normalize_path($path), '/');
    $root = rtrim(ultracache_uninstall_normalize_path($root), '/');
    return '' !== $path && '' !== $root && ($path === $root || 0 === strpos($path . '/', $root . '/'));
}




/**
 * Return an UltraCache directory under the WordPress uploads root during uninstall.
 *
 * @param string $relative Relative path below uploads.
 * @return string
 */
function ultracache_uninstall_uploads_storage_dir($relative)
{
    $uploads = wp_get_upload_dir();
    if (!is_array($uploads) || empty($uploads['basedir'])) {
        return '';
    }

    $relative = trim(str_replace('\\', '/', (string) $relative), '/');
    return trailingslashit(wp_normalize_path((string) $uploads['basedir'])) . $relative . '/';
}

/**
 * Return the WordPress core root for uninstall-only core include resolution.
 * WordPress exposes no public function for this root, so ABSPATH is isolated
 * in this one uninstall resolver.
 *
 * @return string
 */
function ultracache_uninstall_wordpress_core_root_dir()
{
    return defined('ABSPATH')
        ? trailingslashit(wp_normalize_path((string) ABSPATH))
        : '';
}

/**
 * Return an approved WordPress admin include path during uninstall.
 *
 * @param string $filename WordPress admin include filename.
 * @return string
 */
function ultracache_uninstall_wordpress_admin_include_path($filename)
{
    $filename = wp_basename((string) $filename);
    if ('file.php' !== $filename) {
        return '';
    }

    $core_root = ultracache_uninstall_wordpress_core_root_dir();

    return '' !== $core_root
        ? $core_root . 'wp-admin/includes/' . $filename
        : '';
}

/**
 * Keep the native identity of the content directory WordPress actually loads.
 *
 * @return string Normalized, trailing-slashed path or an empty string.
 */
function ultracache_uninstall_wordpress_content_dir()
{
    $content_dir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : '';
    if (!is_string($content_dir) || '' === trim($content_dir)) {
        return '';
    }

    return trailingslashit(wp_normalize_path($content_dir));
}


/**
 * Return the WordPress-required drop-in path during uninstall cleanup.
 *
 * advanced-cache.php and object-cache.php are intentionally located directly
 * under the active WordPress content directory because WordPress only loads
 * drop-ins from that required location. Uninstall cannot rely on the normal
 * plugin bootstrap helpers, so it keeps a small local equivalent.
 *
 * @param string $basename Drop-in basename.
 * @return string
 */
function ultracache_uninstall_dropin_path($basename)
{
    $basename = basename((string) $basename);
    if (!in_array($basename, array('advanced-cache.php', 'object-cache.php'), true)) {
        return '';
    }

    $content_dir = ultracache_uninstall_wordpress_content_dir();
    return '' !== $content_dir ? $content_dir . $basename : '';
}

function ultracache_uninstall_get_wp_filesystem()
{
    static $initializing = false;
    global $wp_filesystem;
    if ($initializing) { return false; }
    if (is_object($wp_filesystem)) { return $wp_filesystem; }
    $initializing = true;
    try {
        if (!function_exists('WP_Filesystem')) {
            $file_api = ultracache_uninstall_wordpress_admin_include_path('file.php');
            if ('' === $file_api) {
                return false;
            }
            require_once $file_api;
        }

        if (!function_exists('WP_Filesystem') || !WP_Filesystem(ultracache_configured_filesystem_credentials()) || !is_object($wp_filesystem)) {
            $wp_filesystem = null;
            return false;
        }
        return $wp_filesystem;
    } finally { $initializing = false; }
}

function ultracache_uninstall_get_contents($path)
{
    $path = (string) $path;
    $filesystem = ultracache_uninstall_get_wp_filesystem();
    if ('' === $path || !$filesystem) {
        return false;
    }

    return $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $path));
}

/**
 * Return the exact wp-config.php loaded by the current WordPress execution.
 *
 * Normal requests expose the configuration through PHP's included-files
 * list. WP-CLI evaluates wp-config.php, so CLI uninstall uses WP-CLI's own
 * authoritative locator. No WordPress-root or parent-directory guessing is
 * performed.
 *
 * @return string Normalized absolute path, or an empty string.
 */
function ultracache_uninstall_loaded_wp_config_path()
{
    foreach (get_included_files() as $included_file) {
        $included_file = is_string($included_file) ? wp_normalize_path($included_file) : '';
        if ('' !== $included_file && 'wp-config.php' === wp_basename($included_file)) {
            return $included_file;
        }
    }

    if (
        defined('WP_CLI')
        && WP_CLI
        && function_exists('WP_CLI\\Utils\\locate_wp_config')
    ) {
        $cli_config = \WP_CLI\Utils\locate_wp_config();
        $cli_config = is_string($cli_config) ? wp_normalize_path($cli_config) : '';
        if ('' !== $cli_config && 'wp-config.php' === wp_basename($cli_config)) {
            return $cli_config;
        }
    }

    return '';
}

/**
 * Remove only the uniquely delimited UltraCache constants block.
 *
 * Constants declared outside this block are intentionally untouched.
 *
 * @param string $contents Existing wp-config.php contents.
 * @return string|false Updated contents, or false for malformed markers.
 */
function ultracache_uninstall_strip_managed_constants_block($contents, $retain_disabled_cache_flag = false)
{
    $contents = (string) $contents;
    $start = '/* UltraCache managed constants start */';
    $end = '/* UltraCache managed constants end */';
    $start_count = substr_count($contents, $start);
    $end_count = substr_count($contents, $end);

    if (0 === $start_count && 0 === $end_count) {
        return $contents;
    }

    if (1 !== $start_count || 1 !== $end_count) {
        return false;
    }

    // Remove the managed block and adjacent blank lines. Keep a single newline
    // so surrounding PHP statements cannot be joined after uninstall cleanup.
    $pattern = '#(?:[ \t]*\R)*/\* UltraCache managed constants start \*/\R.*?/\* UltraCache managed constants end \*/(?:[ \t]*\R)*#s';
    $replacement = $retain_disabled_cache_flag
        ? "\n/* UltraCache managed constants start */\nif ( ! defined( 'WP_CACHE' ) ) {\n\tdefine( 'WP_CACHE', false );\n}\n/* UltraCache managed constants end */\n"
        : "\n";
    $updated = preg_replace($pattern, $replacement, $contents, 1, $replacements);

    return is_string($updated) && 1 === $replacements ? $updated : false;
}

/**
 * Validate complete PHP file contents before writing wp-config.php.
 *
 * @param string $contents Candidate PHP contents.
 * @return bool
 */
function ultracache_uninstall_validate_php_contents($contents)
{
    try {
        $tokens = token_get_all((string) $contents, TOKEN_PARSE);
    } catch (ParseError $error) {
        return false;
    }

    foreach ($tokens as $token) {
        if (!is_array($token) || T_OPEN_TAG !== $token[0]) {
            continue;
        }

        return 1 === preg_match('/^<\?php(?:\s|$)/i', (string) $token[1]);
    }

    return false;
}

/**
 * Write wp-config.php through WP_Filesystem with read-back verification.
 *
 * The original contents are retained only in memory and are restored if
 * the updated file cannot be verified.
 *
 * @param string $config_path      Exact loaded wp-config.php path.
 * @param string $updated_contents Updated contents.
 * @param string $original_contents Original contents.
 * @param WP_Error|null $failure Receives the actual write/rollback failure.
 * @return bool
 */
function ultracache_uninstall_write_wp_config($config_path, $updated_contents, $original_contents, &$failure = null)
{
    $failure = null;
    if ('' === (string) $config_path) {
        $failure = new WP_Error('ultracache_wp_config_not_found', __('wp-config.php could not be located.', 'ultracache'));
        return false;
    }
    $result = ultracache_write_wp_config_with_verification(ultracache_uninstall_get_wp_filesystem(),
        $config_path, $updated_contents, $original_contents);
    if (is_wp_error($result)) { $failure = $result; return false; }
    return true;
}

/**
 * Remove managed secrets/flags after drop-in cleanup. A retained owned file
 * must stay disabled through WordPress's native flag, including when an
 * application-config include would otherwise define WP_CACHE=true again.
 *
 * @return bool True when managed cleanup is verified; false on failure.
 */
function ultracache_uninstall_remove_managed_constants_block(&$failure = null)
{
    $failure = null;
    $config_path = ultracache_uninstall_loaded_wp_config_path();
    if ('' === $config_path) {
        $failure = new WP_Error('ultracache_wp_config_not_found', __('wp-config.php could not be located.', 'ultracache'));
        return false;
    }

    $filesystem = ultracache_uninstall_get_wp_filesystem();
    if (
        !$filesystem
        || !method_exists($filesystem, 'get_contents')
    ) {
        $failure = new WP_Error('ultracache_wp_filesystem_unavailable', __('The WordPress Filesystem API is unavailable for reading wp-config.php.', 'ultracache'));
        return false;
    }

    $original_contents = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $config_path));
    if (!is_string($original_contents)) {
        $failure = new WP_Error('ultracache_wp_config_read_failed', __('Failed to read wp-config.php through the WordPress Filesystem API.', 'ultracache'));
        return false;
    }

    $dropin = ultracache_uninstall_dropin_path('advanced-cache.php');
    $retain_disabled = '' !== $dropin
        && ultracache_is_owned_dropin_contents('advanced-cache.php', ultracache_uninstall_get_contents($dropin));
    $updated_contents = ultracache_uninstall_strip_managed_constants_block($original_contents, $retain_disabled);
    if (false === $updated_contents) {
        $failure = new WP_Error('ultracache_wp_config_managed_block_invalid', __('The UltraCache managed constants block in wp-config.php has malformed markers.', 'ultracache'));
        return false;
    }

    if ($updated_contents === $original_contents) {
        return true;
    }

    if (!ultracache_uninstall_validate_php_contents($updated_contents)) {
        $failure = new WP_Error('ultracache_wp_config_invalid_php', __('The generated wp-config.php content is not valid PHP.', 'ultracache'));
        return false;
    }

    return ultracache_uninstall_write_wp_config(
        $config_path,
        $updated_contents,
        $original_contents,
        $failure
    );
}

/** Report actual incomplete cleanup without turning diagnostics into permission. */
function ultracache_uninstall_report_cleanup_failure(WP_Error $failure, $keep_history, $code, $file, $stage)
{
    $message = implode('; ', $failure->get_error_messages());
    if ($keep_history) {
        try {
            // Standalone uninstall does not load the main plugin/bootstrap.
            // Load only the diagnostic writer and its core-path resolver on error.
            if (!function_exists('ultracache_require_wordpress_admin_include')) { require_once __DIR__ . '/includes/core/paths.php'; }
            if (!class_exists('Ultra_Cache_Error_History', false)) { require_once __DIR__ . '/includes/class-error-history.php'; }
            if (Ultra_Cache_Error_History::record('uninstall', $code, $message,
                array('action' => 'uninstall', 'file' => $file, 'stage' => $stage, 'detail' => implode(', ', $failure->get_error_codes())))) { return true; }
        } catch (\Throwable $error) { /* Independent cleanup already ran; native diagnostics remain available. */ }
    }
    // Do not recreate tables the selected cleanup policy just deleted.
    try {
        return error_log('UltraCache uninstall cleanup incomplete: ' . $file . ': '
            . implode(', ', $failure->get_error_codes()) . ': ' . $message);
    } catch (\Throwable $error) { return false; }
}

function ultracache_uninstall_wordpress_home_path()
{
    if (!function_exists('get_home_path')) {
        $file_api = ultracache_uninstall_wordpress_admin_include_path('file.php');
        if ('' !== $file_api) {
            require_once $file_api;
        }
    }

    if (function_exists('get_home_path')) {
        $home_path = get_home_path();
        if (is_string($home_path) && '' !== trim($home_path)) {
            return trailingslashit(wp_normalize_path($home_path));
        }
    }

    return defined('ABSPATH') ? trailingslashit(wp_normalize_path((string) ABSPATH)) : '';
}

function ultracache_uninstall_strip_htaccess_managed_blocks($contents)
{
    $contents = (string) $contents;
    foreach (array(
        array('# BEGIN UltraCache Browser Cache', '# END UltraCache Browser Cache'),
        array('# BEGIN UltraCache Apache Static HTML', '# END UltraCache Apache Static HTML'),
    ) as $markers) {
        $begin = $markers[0];
        $end = $markers[1];
        $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '\R*/s';
        $contents = (string) preg_replace($pattern, '', $contents);
    }

    return '' === trim($contents) ? '' : (rtrim($contents) . "\n");
}

function ultracache_uninstall_write_text_file($path, $updated_contents, $original_contents, &$failure = null)
{
    $failure = null;
    if ('' === (string) $path) {
        $failure = new WP_Error('ultracache_uninstall_rules_path_missing', __('The managed rules file could not be located.', 'ultracache'));
        return false;
    }
    $result = ultracache_write_file_with_verification(ultracache_uninstall_get_wp_filesystem(),
        $path, $updated_contents, $original_contents, '.htaccess', 'ultracache_uninstall_rules');
    if (is_wp_error($result)) { $failure = $result; return false; }
    return true;
}

function ultracache_uninstall_remove_htaccess_managed_blocks(&$failure = null, &$path = null)
{
    $failure = null; $path = '';
    $home_path = ultracache_uninstall_wordpress_home_path();
    if ('' === $home_path) {
        $failure = new WP_Error('ultracache_uninstall_rules_path_missing', __('The managed rules file could not be located.', 'ultracache'));
        return false;
    }

    $path = trailingslashit($home_path) . '.htaccess';
    $filesystem = ultracache_uninstall_get_wp_filesystem();
    if (!$filesystem || !method_exists($filesystem, 'get_contents')) {
        $failure = new WP_Error('ultracache_wp_filesystem_unavailable', __('The WordPress Filesystem API is unavailable for reading .htaccess.', 'ultracache'));
        return false;
    }
    $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
    $original_contents = $filesystem->get_contents($provider_path);
    if (!is_string($original_contents)) {
        if (!$filesystem->exists($provider_path)) { return true; }
        $failure = new WP_Error('ultracache_uninstall_rules_read_failed', __('Failed to read .htaccess through the WordPress Filesystem API.', 'ultracache'));
        return false;
    }

    $updated_contents = ultracache_uninstall_strip_htaccess_managed_blocks($original_contents);
    if ($updated_contents === $original_contents) { return true; }
    return ultracache_uninstall_write_text_file($path, $updated_contents, $original_contents, $failure);
}

function ultracache_uninstall_delete_path($path, array $allowed_roots, $provider_link = false)
{
    $requested_path = str_replace('\\', '/', (string) $path);
    $path = rtrim($requested_path, '/');
    if ('' === $path) {
        return '' === $requested_path ? true
            : new WP_Error('ultracache_cleanup_root_invalid', 'A filesystem root is not an owned cache directory.');
    }
    // Trimming a Windows drive root must not turn it into drive-relative IO.
    if ('Windows' === PHP_OS_FAMILY && preg_match('/^[A-Za-z]:$/', $path)) {
        return new WP_Error('ultracache_cleanup_root_invalid', 'A filesystem root is not an owned cache directory.');
    }

    $filesystem = ultracache_uninstall_get_wp_filesystem();
    if (!$filesystem) {
        return false;
    }

    $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
    $link = is_link($path) || $provider_link;
    $allowed = false;
    foreach ($allowed_roots as $root) {
        // A link itself can belong to the cache while its target does not.
        // Validate its parent/name, then unlink it without traversing its data.
        $root_name = rtrim(str_replace('\\', '/', (string) $root), '/');
        if ($link ? ($path === $root_name || ultracache_uninstall_path_is_under(dirname($path), $root))
            : ultracache_uninstall_path_is_under($path, $root)) {
            $allowed = true;
            break;
        }
    }

    if (!$allowed) {
        return false;
    }

    if ($link) {
        // Core's recursive Direct delete follows directory links. The actual
        // leaf operation must be a file unlink, including dangling links.
        return $filesystem->delete($provider_path, false, 'f');
    }
    if (!$filesystem->exists($provider_path)) { return true; }

    $directory = $filesystem->is_dir($provider_path);
    if ($directory) {
        $entries = $filesystem->dirlist($provider_path, true, false);
        if (!is_array($entries)) {
            // Some providers return false for a genuinely empty listing. The
            // non-recursive removal itself can establish emptiness safely;
            // it cannot traverse children or an outside-root link target.
            if ($filesystem->delete($provider_path, false, 'd')) { return true; }
            return !$filesystem->exists($provider_path) ? true
                : new WP_Error('ultracache_cleanup_list_failed', 'The cache directory could not be listed: ' . $path);
        }
        $failures = new WP_Error();
        foreach ($entries as $name => $entry) {
            $name = (string) $name;
            if ('' === $name || '.' === $name || '..' === $name || basename(str_replace('\\', '/', $name)) !== $name) {
                $failures->add('ultracache_cleanup_entry_invalid', 'The filesystem returned a non-child cache entry: ' . $name);
                continue;
            }
            $child = $path . '/' . $name;
            $child_link = in_array($entry['type'] ?? '', array('l', 'link'), true)
                || str_starts_with((string) ($entry['perms'] ?? ''), 'l');
            $result = ultracache_uninstall_delete_path($child, $allowed_roots, $child_link);
            if (is_wp_error($result)) {
                foreach ($result->get_error_messages() as $message) { $failures->add('ultracache_cleanup_child_failed', $message); }
            } elseif (!$result) {
                $failures->add('ultracache_cleanup_child_failed', 'The cache path could not be removed: ' . $child);
            }
        }
        if ($failures->has_errors()) { return $failures; }
    }
    $result = $filesystem->delete($provider_path, false, $directory ? 'd' : 'f');

    return $result || !$filesystem->exists($provider_path);
}

/**
 * Delete UltraCache-owned option/transient rows by targeted option_name prefixes.
 *
 * @param array $patterns SQL LIKE patterns such as "_transient_ultracache_%".
 * @return void
 */
function ultracache_uninstall_delete_options_by_like_patterns(array $patterns, array &$failures = array())
{
    return ultracache_lifecycle_delete_option_patterns($patterns, $failures);
}

/**
 * Return public generated runtime asset directories that are safe to remove.
 *
 * Persistent optimized media under uploads/ultracache/images is intentionally excluded.
 *
 * @return array<int, string>
 */
function ultracache_uninstall_generated_runtime_asset_dirs(?array $buckets = null)
{
    $base = ultracache_uninstall_uploads_storage_dir('ultracache');
    if ('' === $base) {
        return array();
    }

    return array_map(static function ($bucket) use ($base) { return $base . $bucket . '/'; }, $buckets ?? ultracache_disposable_generated_buckets());
}

/**
 * Drop UltraCache-owned custom tables and verify the requested tables are gone.
 *
 * @param array $table_basenames Table basenames without the WordPress prefix.
 * @return bool
 */
function ultracache_uninstall_drop_custom_tables(array $table_basenames, array &$failures = array())
{
    return ultracache_lifecycle_drop_tables($table_basenames, $failures);
}

/**
 * Delete UltraCache state rows under one validated state-name prefix.
 *
 * @param string $state_prefix State-name prefix.
 * @return bool
 */
function ultracache_uninstall_delete_state_prefix($state_prefix, array &$failures = array())
{
    return !is_wp_error(ultracache_lifecycle_delete_state_prefix($state_prefix, $failures));
}

function ultracache_uninstall_sanitize_cleanup_policy($policy)
{
    $policy = strtolower(trim((string) $policy));
    $allowed = array('plugin_only', 'keep_settings', 'keep_settings_tables', 'delete_everything');
    return in_array($policy, $allowed, true) ? $policy : 'plugin_only';
}

function ultracache_uninstall_get_cleanup_policy()
{
    $settings = get_option('ultracache_settings', array());
    if (is_array($settings) && isset($settings['uninstallCleanupPolicy'])) {
        return ultracache_uninstall_sanitize_cleanup_policy($settings['uninstallCleanupPolicy']);
    }

    return 'delete_everything';
}

function ultracache_run_uninstall_cleanup()
{
    global $wpdb;
    $ultracache_policy = ultracache_uninstall_get_cleanup_policy();
    $ultracache_keep_settings = in_array($ultracache_policy, array('plugin_only', 'keep_settings', 'keep_settings_tables'), true);
    $ultracache_keep_tables = in_array($ultracache_policy, array('plugin_only', 'keep_settings_tables'), true);
    $ultracache_delete_cache_files = ('plugin_only' !== $ultracache_policy);
    $ultracache_delete_runtime_options = ('plugin_only' !== $ultracache_policy);
    $ultracache_sql_failures = array();
    $ultracache_background_failures = array();
    $ultracache_filesystem_failures = array(); $ultracache_filesystem_events = array();
    $ultracache_media_restore_tables = !$ultracache_keep_tables
        ? ultracache_lifecycle_media_restore_tables($ultracache_sql_failures) : array();

    $ultracache_retained_storage = $ultracache_delete_cache_files
        ? ultracache_lifecycle_begin_storage_cleanup($ultracache_keep_tables, $ultracache_sql_failures, $ultracache_keep_settings) : null;
    $ultracache_publication = $ultracache_delete_cache_files ? ultracache_lifecycle_hold_publication(
        defined('ULTRACACHE_CACHE_DIR')?ULTRACACHE_CACHE_DIR:ultracache_uninstall_uploads_storage_dir('ultracache/cache')) : null;
    if (is_wp_error($ultracache_publication)) {
        ultracache_lifecycle_cleanup_attempt(static fn()=>$ultracache_publication,'cache publication owner','publication-owner',$ultracache_filesystem_failures);
    }
    try {

    $ultracache_rules_failure = null; $ultracache_rules_file = '';
    try {
        ultracache_uninstall_remove_htaccess_managed_blocks($ultracache_rules_failure, $ultracache_rules_file);
    } catch (\Throwable $error) {
        $ultracache_rules_failure = new WP_Error('ultracache_uninstall_rules_exception', $error->getMessage());
    }

    ultracache_lifecycle_cleanup_attempt(static function () {
        if (class_exists('Ultra_Cache_WP', false) && method_exists('Ultra_Cache_WP', 'stop_elementor_cache_invalidation_callbacks')) {
            return Ultra_Cache_WP::stop_elementor_cache_invalidation_callbacks();
        }
        return true;
    }, 'Elementor invalidation callbacks', 'background-callback-stop', $ultracache_background_failures);
    ultracache_unschedule_owned_events($ultracache_background_failures);
    ultracache_lifecycle_delete_option('ultracache_elementor_purge_pending', false, $ultracache_sql_failures);
    ultracache_lifecycle_delete_option('ultracache_affected_url_batch_v1', false, $ultracache_sql_failures);
    ultracache_lifecycle_delete_option('ultracache_affected_url_batch_v1', true, $ultracache_sql_failures);

    ultracache_lifecycle_delete_option('ultracache_manual_warm_state', false, $ultracache_sql_failures);
    ultracache_lifecycle_delete_option('ultracache_manual_warm_state', true, $ultracache_sql_failures);

    if ($ultracache_delete_runtime_options) {
        $ultracache_options = ultracache_owned_cleanup_option_names($ultracache_keep_settings, $ultracache_keep_tables, !empty($ultracache_media_restore_tables));

        foreach ($ultracache_options as $ultracache_option) {
            ultracache_lifecycle_delete_option($ultracache_option, false, $ultracache_sql_failures);
            ultracache_lifecycle_delete_option($ultracache_option, true, $ultracache_sql_failures);
        }

        if (!$ultracache_keep_settings) {
            ultracache_lifecycle_delete_user_metadata('ultracache_admin_theme', $ultracache_sql_failures);
        }

        $ultracache_transients = array(
            'ultracache_admin_notice',
            'ultracache_cron_warm_lock',
            'ultracache_cron_warm_recovery_checked',
            'ultracache_dashboard_cache_activity_v1',
            'ultracache_cache_storage_diagnostics_v2',
            'ultracache_dashboard_stats_snapshot_v2',
            'ultracache_settings_dashboard_stats_snapshot_v2',
            'ultracache_frontend_compression_probe_v1',
            'ultracache_last_cache_event',
            'ultracache_loopback_ssl_status_v1',
            'ultracache_media_conversion_queue_lock',
            'ultracache_media_queue_process_lock_v1',
            'ultracache_media_page_refs_cleanup_lock',
            'ultracache_media_queue_init_maintenance_v1',
            'ultracache_media_library_conversion_test_v1',
            'ultracache_media_work_summary_v1',
            'ultracache_media_storage_stats_v1',
            'ultracache_object_cache_support_status_v1',
            'ultracache_reverse_proxy_status_v2',
            'ultracache_varnish_last_result',
            'ultracache_varnish_html_flush_capability_v1',
            'ultracache_varnish_two_stage_refill_v1',
            'ultracache_varnish_soft_purge_capability_v1',
            'ultracache_varnish_refresh_ahead_capability_v1',
            'ultracache_varnish_performance_snapshot_v1',
            'ultracache_runtime_font_css_url_map_v3',
            'ultracache_media_support_status_v4',
            'ultracache_media_support_status_v5',
            'ultracache_media_support_status_v6',
            'ultracache_imagick_avif_alpha_probe_v1',
            'ultracache_gd_avif_alpha_probe_v3',
            'ultracache_gd_webp_encode_probe_v2',
        );

        foreach ($ultracache_transients as $ultracache_transient) {
            ultracache_lifecycle_cleanup_attempt(static function () use ($ultracache_transient) {
                delete_transient($ultracache_transient); delete_site_transient($ultracache_transient); return true;
            }, $ultracache_transient, 'legacy-transient-delete', $ultracache_sql_failures);
        }

        ultracache_uninstall_delete_options_by_like_patterns(
            ultracache_owned_cleanup_option_patterns($ultracache_keep_tables), $ultracache_sql_failures);
        ultracache_lifecycle_delete_shared_apcu_epochs($ultracache_sql_failures);

        ultracache_uninstall_delete_state_prefix('ultracache_state:admin.notice.', $ultracache_sql_failures);
        ultracache_uninstall_delete_state_prefix(ultracache_private_store_profile_state_prefix(), $ultracache_sql_failures);
    }

    $ultracache_custom_table_basenames = array_diff(ultracache_owned_custom_table_basenames(), $ultracache_media_restore_tables);
    if ($ultracache_keep_settings) { $ultracache_custom_table_basenames = array_diff($ultracache_custom_table_basenames, array('ultracache_storage_lifecycle')); }

    if ($ultracache_delete_cache_files && !is_wp_error($ultracache_publication)) {
        $ultracache_allowed_roots = array();
        // These trusted configuration paths are the resources the running
        // plugin actually used, including private storage outside uploads.
        foreach (array('ULTRACACHE_CACHE_DIR', 'ULTRACACHE_OBJECT_CACHE_DIR') as $ultracache_constant) {
            if (defined($ultracache_constant) && '' !== (string) constant($ultracache_constant)) {
                $ultracache_configured_root = (string) constant($ultracache_constant);
                $ultracache_root_link = rtrim(str_replace('\\', '/', $ultracache_configured_root), '/');
                // The declared root owns its configured storage target. Capture
                // that target before unlinking the root alias; child links are
                // still unlinked as leaves and never grant ownership elsewhere.
                if (is_link($ultracache_root_link)) {
                    $ultracache_root_target = realpath($ultracache_root_link);
                    if (false !== $ultracache_root_target) { $ultracache_allowed_roots[] = $ultracache_root_target; }
                }
                $ultracache_allowed_roots[] = $ultracache_configured_root;
            }
        }
        // Historical default artifacts remain owned cleanup targets. Their
        // discovery failure must not cancel the known configured resources.
        foreach (array('ultracache/cache', 'ultracache/object-cache') as $ultracache_relative) {
            ultracache_lifecycle_cleanup_filesystem(static function () use ($ultracache_relative, &$ultracache_allowed_roots) {
                $path = ultracache_uninstall_uploads_storage_dir($ultracache_relative);
                if ('' === $path) { return new WP_Error('ultracache_cleanup_path_unavailable', 'The default uploads cache path could not be resolved.'); }
                $ultracache_allowed_roots[] = $path;
                return true;
            }, $ultracache_relative, 'cache-path-discovery', $ultracache_filesystem_failures, $ultracache_filesystem_events);
        }
        $ultracache_allowed_roots = array_values(array_unique($ultracache_allowed_roots));
        foreach ($ultracache_allowed_roots as $ultracache_root) {
            ultracache_lifecycle_cleanup_filesystem(static fn() => ultracache_uninstall_delete_path($ultracache_root, $ultracache_allowed_roots),
                $ultracache_root, 'cache-files-delete', $ultracache_filesystem_failures, $ultracache_filesystem_events);
        }

        $ultracache_generated_dirs = array();
        ultracache_lifecycle_cleanup_filesystem(static function () use (&$ultracache_generated_dirs) {
            $ultracache_generated_dirs = ultracache_uninstall_generated_runtime_asset_dirs();
            return $ultracache_generated_dirs ?: new WP_Error('ultracache_cleanup_path_unavailable', 'Generated runtime asset paths could not be resolved.');
        }, 'uploads/ultracache', 'generated-path-discovery', $ultracache_filesystem_failures, $ultracache_filesystem_events);
        $ultracache_generated_roots = array_filter(array_map('dirname', $ultracache_generated_dirs));
        foreach ($ultracache_generated_dirs as $ultracache_generated_dir) {
            ultracache_lifecycle_cleanup_filesystem(static fn() => ultracache_uninstall_delete_path($ultracache_generated_dir, $ultracache_generated_roots),
                $ultracache_generated_dir, 'generated-files-delete', $ultracache_filesystem_failures, $ultracache_filesystem_events);
        }
    }

    foreach (array('advanced-cache.php', 'object-cache.php') as $ultracache_dropin_name) {
        $ultracache_dropin = ultracache_uninstall_dropin_path($ultracache_dropin_name);
        if ('' === $ultracache_dropin) {
            continue;
        }

        ultracache_lifecycle_cleanup_filesystem(static function () use ($ultracache_dropin, $ultracache_dropin_name) {
            $filesystem = ultracache_uninstall_get_wp_filesystem();
            if (!$filesystem) { return new WP_Error('ultracache_dropin_filesystem_unavailable', 'The selected filesystem could not inspect the drop-in: ' . $ultracache_dropin); }
            $provider_path = ultracache_filesystem_provider_path($filesystem, $ultracache_dropin);
            // An optional leaf may already have been removed by deactivation.
            // Keep the real read cause until parent discovery distinguishes
            // confirmed absence from a failed read of an existing resource.
            $read_error = '';
            set_error_handler(static function ($severity, $message) use (&$read_error) { $read_error = (string) $message; return true; });
            try { $contents = $filesystem->get_contents($provider_path); }
            catch (Throwable $error) { $contents = false; $read_error = $error->getMessage(); }
            finally { restore_error_handler(); }
            if (!is_string($contents)) {
                // Only successful parent discovery can establish optional absence;
                // failed exists/NLST must never veto a capable content read.
                $entries = $filesystem->dirlist(dirname($provider_path), true, false);
                if (is_array($entries) && !array_key_exists(basename($provider_path), $entries)) { return true; }
                return new WP_Error('ultracache_dropin_read_failed', 'The drop-in could not be read through the selected filesystem: ' . $ultracache_dropin . ('' !== $read_error ? '. ' . $read_error : ''));
            }
            if (!ultracache_is_owned_dropin_contents($ultracache_dropin_name, $contents)) { return true; }
            // Fixed WordPress filename and proven owned bytes: unlink this leaf
            // directly, without another inventory gate or recursive traversal.
            return $filesystem->delete($provider_path, false, 'f');
        }, $ultracache_dropin, 'dropin-delete', $ultracache_filesystem_failures, $ultracache_filesystem_events);
    }

    // Decide from the actual deletion result. Removing a false flag first can
    // re-enable a drop-in which the filesystem subsequently refuses to delete.
    $ultracache_config_failure = null;
    try {
        ultracache_uninstall_remove_managed_constants_block($ultracache_config_failure);
    } catch (\Throwable $error) {
        $ultracache_config_failure = new WP_Error('ultracache_uninstall_config_exception', $error->getMessage());
    }

    // Run the critical full-cleanup targets last. Loaded shutdown callbacks from the
    // current request must not be able to leave these tables/options behind.
    if ($ultracache_delete_runtime_options && !$ultracache_keep_tables) {
        foreach (array(
            'ultracache_object_cache_last_flush_report',
            'ultracache_crawl_scope_summary',
            'ultracache_wpml_topology_v1',
            'ultracache_cache_asset_refs_db_version',
            'ultracache_css_rewrite_map_db_version',
            'ultracache_locks_db_version',
            'ultracache_media_replacement_db_version',
            'ultracache_media_replacement_schema_lock_v1',
            'ultracache_media_replacement_workflow_state_v1',
        ) as $ultracache_final_option) {
            if ($ultracache_media_restore_tables && in_array($ultracache_final_option, ultracache_media_restore_option_names(), true)) { continue; }
            ultracache_lifecycle_delete_option($ultracache_final_option, false, $ultracache_sql_failures);
            ultracache_lifecycle_delete_option($ultracache_final_option, true, $ultracache_sql_failures);

            $ultracache_missing_option = new stdClass();
            if ($ultracache_missing_option !== get_option($ultracache_final_option, $ultracache_missing_option)) {
                ultracache_lifecycle_delete_option($ultracache_final_option, false, $ultracache_sql_failures);
            }
            if ($ultracache_missing_option !== get_site_option($ultracache_final_option, $ultracache_missing_option)) {
                ultracache_lifecycle_delete_option($ultracache_final_option, true, $ultracache_sql_failures);
            }
        }

        $ultracache_tables_removed = ultracache_uninstall_drop_custom_tables($ultracache_custom_table_basenames, $ultracache_sql_failures);
        if ($ultracache_tables_removed) {
            // A surviving ESI proof still needs its failed-write guard. Remove
            // the guard directory only after its corresponding SQL state is gone.
            ultracache_lifecycle_cleanup_filesystem(static function () {
                $dirs = ultracache_uninstall_generated_runtime_asset_dirs(ultracache_owned_state_buckets());
                if (!$dirs) { return new WP_Error('ultracache_cleanup_path_unavailable', 'The ESI state directory could not be resolved.'); }
                foreach ($dirs as $dir) {
                    $owner='analytics-source'===basename($dir)?ultracache_lifecycle_hold_publication($dir,'owner'):null;
                    if (is_wp_error($owner)) { return $owner; }
                    try { $result = ultracache_uninstall_delete_path($dir, array(dirname($dir))); }
                    finally { ultracache_lifecycle_release_publication($owner); }
                    if (is_wp_error($result) || false === $result) { return $result; }
                }
                return true;
            }, 'uploads/ultracache/varnish-state', 'state-files-delete', $ultracache_filesystem_failures, $ultracache_filesystem_events);
        }
    }

    if (is_wp_error($ultracache_rules_failure)) {
        ultracache_uninstall_report_cleanup_failure($ultracache_rules_failure, $ultracache_keep_tables,
            'rules_cleanup_failed', $ultracache_rules_file, 'managed-rules');
    }
    if (is_wp_error($ultracache_config_failure)) {
        ultracache_uninstall_report_cleanup_failure($ultracache_config_failure, $ultracache_keep_tables,
            'config_cleanup_failed', ultracache_uninstall_loaded_wp_config_path(), 'managed-constants');
    }

    ultracache_lifecycle_finish_storage_cleanup($ultracache_retained_storage,
        !$ultracache_sql_failures && !$ultracache_filesystem_failures && !$ultracache_background_failures
        && !is_wp_error($ultracache_rules_failure) && !is_wp_error($ultracache_config_failure), $ultracache_sql_failures);
    } finally { ultracache_lifecycle_release_publication($ultracache_publication); }

    ultracache_lifecycle_report_cleanup_failures($ultracache_background_failures, $ultracache_keep_tables,
        'uninstall', 'background_cleanup_failed', 'background cleanup incomplete');
    ultracache_lifecycle_report_sql_failures($ultracache_sql_failures, $ultracache_keep_tables, 'uninstall');
    ultracache_lifecycle_report_filesystem_events($ultracache_filesystem_events, $ultracache_keep_tables, 'uninstall');
}

ultracache_run_uninstall_cleanup();
