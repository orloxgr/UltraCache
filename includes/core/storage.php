<?php
/**
 * Core storage-location and drop-in filesystem helpers for UltraCache.
 *
 * Moved from functions.php without changing existing function names or behavior.
 */

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/filesystem-provider.php';

require_once __DIR__ . '/lifecycle-sql-cleanup.php';

/** Read replacement state without instantiating the converter or creating tables. */
function ultracache_get_media_replacement_workflow_state()
{
    global $wpdb;
    // Before the durable schema switch the legacy option remains authoritative.
    $version = (string) get_option('ultracache_media_replacement_db_version', '');
    if ((int) $version < 16) {
        $state = get_option('ultracache_media_replacement_workflow_state_v1', null);
        if (null !== $state || '' !== $version) { return is_array($state) ? $state : array(); }
        // Losing the version option after migration must not erase the current plan.
        $existing = ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_media_replacement_workflow_state', 'media_replacement_workflow_read');
        if ('' === $existing || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($existing))) !== $existing) { return array(); }
    }
    $table = ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_media_replacement_workflow_state', 'media_replacement_workflow_read');
    if ('' === $table) { throw new RuntimeException('Replacement workflow state table is unavailable.'); }
    $raw = $wpdb->get_var($wpdb->prepare('SELECT state_value FROM %i WHERE state_id = 1', $table));
    if (null === $raw || '' !== (string) $wpdb->last_error) {
        throw new RuntimeException('Replacement workflow state could not be read. Existing registry data was preserved. ' . ('' !== (string) $wpdb->last_error ? (string) $wpdb->last_error : 'The stored workflow record is missing.'));
    }
    $state = maybe_unserialize($raw);
    if (!is_array($state)) { throw new RuntimeException('Replacement workflow state could not be decoded.'); }
    return $state;
}

/** Actual progress shared by format saving, workflow display and recovery. */
function ultracache_media_replacement_has_destructive_progress(array $state)
{
    $step = sanitize_key((string) ($state['active_step'] ?? ''));
    if ('rollback_complete' === $step) { return false; }
    foreach (array('do_started_at', 'do_completed_at', 'verify_started_at', 'delete_started_at') as $key) {
        if ('' !== (string) ($state[$key] ?? '')) { return true; }
    }
    // Older all-original plans also used delete_complete. Actual Delete records
    // its start before unlinking; a terminal label alone is not that event.
    return in_array($step, array(
        'metadata_apply', 'database_recovery_scan', 'database_recovery_match', 'database_recovery_preview',
        'database_apply', 'theme_css_apply', 'do_complete', 'do_failed', 'destination_verify', 'metadata_verify',
        'database_verify', 'theme_css_verify', 'cleanup_preview', 'verify_complete', 'verify_failed',
        'delete_originals', 'delete_failed', 'rollback_database', 'rollback_theme_css', 'rollback_metadata',
        'rollback_files', 'rollback_flush', 'rollback_failed',
    ), true);
}

/** One format belongs to the actual unfinished replacement operation. */
function ultracache_media_replacement_format_lock_state(array $state)
{
    $completed = 'complete' === sanitize_key((string) ($state['workflow_stage'] ?? ''))
        || 'delete_complete' === sanitize_key((string) ($state['active_step'] ?? ''));
    $locked = !$completed && ultracache_media_replacement_has_destructive_progress($state);
    return array('locked' => $locked,
        'targetFormat' => $locked ? ('avif' === strtolower((string) ($state['target_format'] ?? 'webp')) ? 'avif' : 'webp') : '',
        'message' => $locked
            ? __('Image replacement format is locked because the destructive Do stage has started. Complete the current workflow or use the existing recovery path before changing it.', 'ultracache')
            : '',
    );
}

/** HTML lifetime used when retiring a generated CSS bundle, in seconds. */
function ultracache_css_bundle_retention_seconds(array $settings)
{
    $fresh = max(1, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440)) * MINUTE_IN_SECONDS;
    // Max Stale is a total age, not an additional interval after Fresh TTL.
    $seconds = !empty($settings['stale_while_revalidate_enabled'])
        ? max($fresh, (int) ($settings['cache_max_stale_minutes'] ?? 2880) * MINUTE_IN_SECONDS)
        : $fresh;
    if (array_key_exists('enabled', $settings) && empty($settings['enabled'])) {
        $seconds = 0;
    }
    if (!empty($settings['shared_cache_delivery_enabled'])) {
        $minutes = (int) ($settings['cache_fresh_ttl_minutes'] ?? $settings['shared_cache_managed_ttl_minutes'] ?? ($fresh / MINUTE_IN_SECONDS));
        $stale = max(0, (int) ($settings['varnish_stale_while_revalidate_seconds'] ?? 0));
        $seconds = max($seconds, max(1, $minutes) * MINUTE_IN_SECONDS + $stale);
    }
    if ('custom' === ($settings['css_bundle_cleanup_retention_mode'] ?? 'automatic')) {
        $seconds = $settings['css_bundle_cleanup_custom_grace_seconds'] ?? 48 * HOUR_IN_SECONDS;
    }
    // Existing server-side override can supply a longer external CDN/browser lifetime.
    $seconds = apply_filters('ultracache_css_bundle_cleanup_grace_seconds', $seconds, $settings);
    // Positive overflow cannot become zero and expire a retained CSS file.
    return is_numeric($seconds) && $seconds >= -1.0 * PHP_INT_MIN
        ? PHP_INT_MAX : max(0, (int) $seconds);
}

/** Read the retirement clock without changing the CSS file's modification time. */
function ultracache_css_bundle_retirement($file)
{
    require_once dirname(__DIR__) . '/storage/class-css-build-store.php';
    return Ultra_Cache_CSS_Build_Store::retirement((string) $file);
}

/**
 * Return an installation-stable, non-filesystem identity for Redis, APCu,
 * and analytics namespaces. The same inputs are available to WordPress
 * drop-ins before the full plugin runtime loads.
 *
 * @return string
 */
function ultracache_site_namespace_seed()
{
    global $table_prefix;

    $parts = array(
        defined('DB_NAME') ? (string) DB_NAME : '',
        defined('DB_USER') ? (string) DB_USER : '',
        is_scalar($table_prefix) ? (string) $table_prefix : '',
        defined('DOMAIN_CURRENT_SITE') ? (string) DOMAIN_CURRENT_SITE : '',
        defined('PATH_CURRENT_SITE') ? (string) PATH_CURRENT_SITE : '',
    );

    return implode('|', $parts);
}

/**
 * Return the internal UltraCache page-cache operational root under uploads.
 *
 * @param string $relative Optional relative path under the cache root.
 * @return string
 */
function ultracache_content_cache_storage_dir($relative = '')
{
    $base = ultracache_uploads_storage_dir('ultracache/cache');
    return '' === $base ? '' : trailingslashit(ultracache_storage_join_path($base, $relative));
}

/**
 * Return the public URL for the internal UltraCache cache root under uploads.
 *
 * @param string $relative Optional relative path under the cache root.
 * @return string
 */
function ultracache_content_cache_storage_url($relative = '')
{
    return ultracache_uploads_storage_url('ultracache/cache/' . ultracache_storage_clean_relative_path($relative));
}

/**
 * Return the internal UltraCache disk-object-cache root under uploads.
 *
 * @param string $relative Optional relative path under the object cache root.
 * @return string
 */
function ultracache_object_cache_storage_dir($relative = '')
{
    $base = ultracache_uploads_storage_dir('ultracache/object-cache');
    return '' === $base ? '' : trailingslashit(ultracache_storage_join_path($base, $relative));
}

/**
 * Return the public URL for the UltraCache object-cache storage root.
 *
 * This is used only for the SQLite exposure self-test.
 *
 * @param string $relative Optional relative path under the object-cache root.
 * @return string
 */
function ultracache_object_cache_storage_url($relative = '')
{
    return ultracache_uploads_storage_url('ultracache/object-cache/' . ultracache_storage_clean_relative_path($relative));
}

/**
 * Map public generated asset buckets to their current storage directories.
 *
 * @param string $bucket Storage bucket.
 * @return string
 */
function ultracache_generated_asset_bucket_slug($bucket)
{
    $bucket = strtolower(trim((string) $bucket));
    $map = array(
        'css-bundles'        => 'css-bundles',
        'font-css'           => 'font-css',
        'optimized-css'      => 'optimized-css',
        'google-fonts'       => 'google-fonts',
        'deferred-inline-js' => 'deferred-inline-js',
        'js-source-facts'    => 'js-source-facts',
    );

    return isset($map[$bucket]) ? $map[$bucket] : '';
}

/**
 * Return the filesystem path for a public generated asset bucket under uploads/ultracache.
 *
 * @param string $bucket   Storage bucket.
 * @param string $relative Optional relative filename/path inside the bucket.
 * @return string
 */
function ultracache_generated_asset_dir($bucket, $relative = '')
{
    $slug = ultracache_generated_asset_bucket_slug($bucket);
    if ('' === $slug) {
        return '';
    }

    $base = ultracache_uploads_storage_dir('ultracache/' . $slug);
    if ('' === $base) {
        return '';
    }

    $relative = ultracache_storage_clean_relative_path($relative);
    if ('' === $relative) {
        return trailingslashit($base);
    }

    return ultracache_storage_join_path($base, $relative);
}

/**
 * Return the URL for a public generated asset bucket under uploads/ultracache.
 *
 * @param string $bucket   Storage bucket.
 * @param string $relative Optional relative filename/path inside the bucket.
 * @return string
 */
function ultracache_generated_asset_url($bucket, $relative = '')
{
    $slug = ultracache_generated_asset_bucket_slug($bucket);
    if ('' === $slug) {
        return '';
    }

    return ultracache_uploads_storage_url('ultracache/' . $slug . '/' . ultracache_storage_clean_relative_path($relative));
}

/**
 * Return a root-relative public URL path for a generated asset bucket.
 *
 * @param string $bucket Storage bucket.
 * @return string
 */
function ultracache_generated_asset_public_path($bucket = '')
{
    $relative = '' !== (string) $bucket ? ultracache_generated_asset_bucket_slug($bucket) . '/' : '';
    $path = (string) wp_parse_url(ultracache_generated_asset_url($bucket, ''), PHP_URL_PATH);
    if ('' === (string) $bucket) {
        $uploads = ultracache_uploads_base_info();
        $path = (string) wp_parse_url(ultracache_storage_join_url($uploads['baseurl'], 'ultracache/'), PHP_URL_PATH);
    }
    if ('' === $path) {
        return '';
    }

    return trailingslashit('/' . ltrim(str_replace('\\', '/', $path), '/'));
}

/**
 * Return dynamic public URL path markers for UltraCache uploads assets.
 *
 * These markers are derived from wp_get_upload_dir()/wp_upload_dir() via
 * ultracache_generated_asset_public_path(). They intentionally replace brittle
 * hardcoded generated-uploads checks for customized upload paths.
 *
 * @param string[] $buckets Optional generated asset buckets.
 * @return string[]
 */
function ultracache_generated_asset_public_path_markers(array $buckets = array())
{
    $markers = array();
    if (empty($buckets)) {
        $markers[] = ultracache_generated_asset_public_path();
    } else {
        foreach ($buckets as $bucket) {
            $marker = ultracache_generated_asset_public_path((string) $bucket);
            if ('' !== $marker) {
                $markers[] = $marker;
            }
        }
    }

    return array_values(array_unique(array_filter($markers, static function ($marker) {
        return '' !== (string) $marker;
    })));
}

/**
 * Check whether a URL/path/HTML fragment references generated uploads assets.
 *
 * @param string   $source  URL, path, or HTML fragment.
 * @param string[] $buckets Optional generated asset buckets.
 * @return bool
 */
function ultracache_generated_asset_reference_matches($source, array $buckets = array())
{
    $markers = ultracache_generated_asset_public_path_markers($buckets);
    return !empty($markers) && function_exists('ultracache_public_path_contains_any') && ultracache_public_path_contains_any((string) $source, $markers);
}

/**
 * Check whether a filesystem path is inside generated uploads asset storage.
 *
 * @param string   $path    Filesystem path.
 * @param string[] $buckets Optional generated asset buckets.
 * @return bool
 */
function ultracache_generated_asset_local_path_matches($path, array $buckets = array())
{
    $roots = array();
    if (empty($buckets)) {
        $uploads = ultracache_uploads_base_info();
        if (!empty($uploads['basedir'])) {
            $roots[] = ultracache_storage_join_path($uploads['basedir'], 'ultracache/');
        }
    } else {
        foreach ($buckets as $bucket) {
            $root = ultracache_generated_asset_dir((string) $bucket);
            if ('' !== $root) {
                $roots[] = $root;
            }
        }
    }

    foreach ($roots as $root) {
        if ('' !== (string) $root && function_exists('ultracache_path_is_within_root') && ultracache_path_is_within_root((string) $path, (string) $root)) {
            return true;
        }
    }

    return false;
}

/**
 * Check whether a filesystem path is inside UltraCache internal uploads cache storage.
 *
 * @param string $path Filesystem path.
 * @return bool
 */
function ultracache_internal_cache_local_path_matches($path)
{
    $root = ultracache_content_cache_storage_dir();
    return '' !== $root && function_exists('ultracache_path_is_within_root') && ultracache_path_is_within_root((string) $path, $root);
}

/**
 * Return WordPress uploads base directory and URL using WordPress APIs.
 *
 * @return array{basedir:string,baseurl:string}
 */
function ultracache_uploads_base_info()
{
    $uploads = function_exists('wp_get_upload_dir') ? wp_get_upload_dir() : (function_exists('wp_upload_dir') ? wp_upload_dir(null, false) : array());
    $basedir = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
    $baseurl = isset($uploads['baseurl']) ? (string) $uploads['baseurl'] : '';

    return array(
        'basedir' => untrailingslashit($basedir),
        'baseurl' => untrailingslashit($baseurl),
    );
}

/**
 * Return a filesystem path inside the WordPress uploads directory.
 *
 * @param string $relative Optional relative path inside uploads.
 * @return string
 */
function ultracache_uploads_storage_dir($relative = '')
{
    $uploads = ultracache_uploads_base_info();
    if ('' === $uploads['basedir']) {
        return '';
    }

    $relative = ultracache_storage_clean_relative_path($relative);
    return '' === $relative
        ? trailingslashit(wp_normalize_path($uploads['basedir']))
        : ultracache_storage_join_path($uploads['basedir'], $relative);
}

/**
 * Return a public URL inside the WordPress uploads directory.
 *
 * @param string $relative Optional relative path inside uploads.
 * @return string
 */
function ultracache_uploads_storage_url($relative = '')
{
    $uploads = ultracache_uploads_base_info();
    if ('' === $uploads['baseurl']) {
        return '';
    }

    return ultracache_storage_join_url($uploads['baseurl'], $relative);
}

/**
 * Return the current root-relative public uploads path using WordPress upload APIs.
 *
 * @param string $relative Optional relative path under uploads.
 * @return string
 */
function ultracache_uploads_public_path($relative = '')
{
    $url = ultracache_uploads_storage_url($relative);
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    if ('' === $path) {
        return '';
    }

    return trailingslashit('/' . ltrim(str_replace('\\', '/', $path), '/'));
}

/**
 * Return the current optimized media derivative directory.
 *
 * Optimized image derivatives are public generated media assets under uploads/ultracache/images.
 *
 * @param string $format Optional image format such as avif or webp.
 * @return string
 */
function ultracache_optimized_images_storage_dir($format = '')
{
    $relative = 'ultracache/images';
    $format = strtolower(trim((string) $format));
    if (in_array($format, array('avif', 'webp'), true)) {
        $relative .= '/' . $format;
    }

    $dir = ultracache_uploads_storage_dir($relative);
    return '' === $dir ? '' : trailingslashit($dir);
}

/**
 * Return the current full URL for optimized media derivatives.
 *
 * @param string $format Optional image format such as avif or webp.
 * @return string
 */
function ultracache_optimized_images_storage_url($format = '')
{
    $relative = 'ultracache/images';
    $format = strtolower(trim((string) $format));
    if (in_array($format, array('avif', 'webp'), true)) {
        $relative .= '/' . $format;
    }

    $url = ultracache_uploads_storage_url($relative);
    return '' === $url ? '' : trailingslashit($url);
}

/**
 * Return the current root-relative public path for optimized media derivatives.
 *
 * @param string $format Optional image format such as avif or webp.
 * @return string
 */
function ultracache_optimized_images_storage_url_path($format = '')
{
    $path = (string) wp_parse_url(ultracache_optimized_images_storage_url($format), PHP_URL_PATH);
    if ('' === $path) {
        $path = ultracache_uploads_public_path('ultracache/images');
        $format = strtolower(trim((string) $format));
        if (in_array($format, array('avif', 'webp'), true)) {
            $path = ultracache_uploads_public_path('ultracache/images/' . $format);
        }
    }

    return trailingslashit('/' . ltrim(str_replace('\\', '/', $path), '/'));
}

/**
 * Return the filesystem root for non-upload local image derivatives.
 *
 * The root is derived from the canonical optimized-media storage location and
 * remains separate from the established uploads-relative AVIF/WebP identity.
 *
 * @param string $format Optional image format: avif or webp.
 * @return string
 */
function ultracache_local_asset_optimized_images_storage_dir($format = '')
{
    $format = strtolower(trim((string) $format));
    if ('' !== $format && !in_array($format, array('avif', 'webp'), true)) {
        return '';
    }

    $root = ultracache_optimized_images_storage_dir();
    if ('' === $root) {
        return '';
    }

    $relative = 'local-assets' . ('' !== $format ? '/' . $format : '');
    return trailingslashit(ultracache_storage_join_path($root, $relative));
}

/**
 * Return the public URL root for non-upload local image derivatives.
 *
 * @param string $format Optional image format: avif or webp.
 * @return string
 */
function ultracache_local_asset_optimized_images_storage_url($format = '')
{
    $format = strtolower(trim((string) $format));
    if ('' !== $format && !in_array($format, array('avif', 'webp'), true)) {
        return '';
    }

    $root = ultracache_optimized_images_storage_url();
    if ('' === $root) {
        return '';
    }

    $relative = 'local-assets' . ('' !== $format ? '/' . $format : '');
    return trailingslashit(ultracache_storage_join_url($root, $relative));
}

/**
 * Return the root-relative public URL path for non-upload local derivatives.
 *
 * @param string $format Optional image format: avif or webp.
 * @return string
 */
function ultracache_local_asset_optimized_images_storage_url_path($format = '')
{
    $path = (string) wp_parse_url(ultracache_local_asset_optimized_images_storage_url($format), PHP_URL_PATH);
    if ('' === $path) {
        return '';
    }

    return trailingslashit('/' . ltrim(str_replace('\\', '/', rawurldecode($path)), '/'));
}

function ultracache_dropin_exists($basename)
{
    $filesystem = ultracache_get_wp_filesystem();
    $path = ultracache_dropin_path($basename);
    return (bool) ($filesystem && '' !== $path && $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path)) && $filesystem->is_file(ultracache_filesystem_provider_path($filesystem, $path)));
}

function ultracache_read_dropin($basename)
{
    try {
        $filesystem = ultracache_get_wp_filesystem();
        $path = ultracache_dropin_path($basename);
        if (!$filesystem || '' === $path) { return false; }
        $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
        $native_error = '';
        set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = (string) $message; return true; });
        try { $contents = $filesystem->get_contents($provider_path); }
        catch (\Throwable $error) { $contents = false; $native_error = $error->getMessage(); }
        finally { restore_error_handler(); }
        if (is_string($contents)) { return $contents; }
        $listing_error = '';
        if (ultracache_dropin_provider_confirms_absence($filesystem, $provider_path, $listing_error)) { return false; }
        return ultracache_filesystem_failure('drop-in read failed', array('path' => $path, 'context' => 'read-' . $basename,
            'stage' => 'provider-read', 'native_error' => $native_error, 'listing_error' => $listing_error));
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('drop-in read failed', array('path' => $path ?? $basename,
            'context' => 'read-' . $basename, 'stage' => 'provider-read', 'native_error' => $provider_error->getMessage()));
    }
}

/** Only a successful parent observation can establish optional drop-in absence. */
function ultracache_dropin_provider_confirms_absence($filesystem, $provider_path, &$native_error)
{
    $native_error = '';
    set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = (string) $message; return true; });
    try {
        $entries = $filesystem->dirlist(dirname($provider_path), true, false);
        if (is_array($entries)) { return !array_key_exists(basename($provider_path), $entries); }
        // Core FTPext loses the difference between successful empty LIST and
        // failure. Observe the exact result on the already selected connection.
        return false === $entries && ($filesystem->link ?? null) instanceof \FTP\Connection
            && function_exists('ftp_rawlist') && array() === ftp_rawlist($filesystem->link, dirname($provider_path));
    } catch (\Throwable $error) {
        $native_error = $error->getMessage();
        return false;
    } finally { restore_error_handler(); }
}

/**
 * Stage, verify and replace a managed drop-in through WordPress Filesystem.
 * Direct uses native rename; other providers use their own move semantics.
 *
 * @param string $basename Drop-in basename.
 * @param string $contents Complete PHP drop-in contents.
 * @return bool
 */
function ultracache_write_dropin($basename, $contents)
{
    $result=Ultra_Cache_Storage_Lifecycle::with_current_configuration(
        static fn()=>ultracache_write_dropin_owned($basename,$contents));
    if (!is_wp_error($result)) { return $result; }
    if ('ultracache_storage_retired'!==$result->get_error_code()) {
        ultracache_filesystem_failure('drop-in publication failed',array('context'=>'publish-'.$basename,
            'path'=>ultracache_dropin_path($basename),'stage'=>'storage-owner','reason'=>$result->get_error_message()));
    }
    return false;
}

/** Caller owns the completed storage through the provider's actual publication. */
function ultracache_write_dropin_owned($basename, $contents)
{
    try {
        $filesystem = ultracache_get_wp_filesystem();
        $target = ultracache_dropin_path($basename);
        $failure = static function ($stage, $reason = '', $resource = '') use ($basename, $target) {
            return ultracache_filesystem_failure('drop-in publication failed', array(
                'context' => 'publish-' . $basename, 'path' => '' !== $resource ? $resource : $target,
                'target' => $target, 'stage' => $stage, 'reason' => $reason,
            ));
        };
        if (!$filesystem || '' === $target || !is_string($contents) || '' === $contents || is_link($target)) {
            return $failure('preflight', 'filesystem-path-or-payload-unavailable');
        }
        $attempt = static function (callable $operation, &$cause) {
            $cause = '';
            set_error_handler(static function ($severity, $message) use (&$cause) { $cause .= ('' === $cause ? '' : ' | ') . (string) $message; return true; });
            try { return $operation(); }
            catch (\Throwable $error) { $cause .= ('' === $cause ? '' : ' | ') . $error->getMessage(); return false; }
            finally { restore_error_handler(); }
        };
        $digest = hash('sha256', $contents);
        $read_error = '';
        $matches = static function ($file) use ($filesystem, $digest, $attempt, &$read_error) {
            $bytes = $attempt(static fn() => $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $file)), $read_error);
            if (is_string($bytes) && hash_equals($digest, hash('sha256', $bytes))) { return true; }
            if ('' === $read_error) { $read_error = is_string($bytes) ? 'File contents do not match the requested digest.' : 'The provider did not return file contents.'; }
            return false;
        };
        if ($matches($target)) { return true; }
        // Stage and verify the actual bytes, without a metadata admission.
        $temporary = $target . '.tmp-' . wp_generate_password(24, false, false);
        if (is_link($temporary)) { return $failure('temporary-path', 'temporary-path-is-link', $temporary); }
        try {
            $write_error = '';
            if (!$attempt(static fn() => $filesystem->put_contents(ultracache_filesystem_provider_path($filesystem, $temporary), $contents, FS_CHMOD_FILE), $write_error)) {
                return $failure('temporary-write', $write_error, $temporary);
            }
            if (!$matches($temporary)) { return $failure('temporary-verification', $read_error, $temporary); }
            $published = ultracache_publish_prepared_file($filesystem, $temporary, $target, $digest, $failure);
            if ($published && function_exists('opcache_invalidate')) {
                // Replacing PHP bytes must retire the previously compiled drop-in.
                opcache_invalidate($target, true);
            }
            return $published;
        } finally {
            // This invocation owns this exact temporary leaf. Attempt cleanup;
            // failed metadata is neither permission to skip it nor absence.
            $cleanup_error = ''; $listing_error = '';
            $provider_temporary = ultracache_filesystem_provider_path($filesystem, $temporary);
            if (!$attempt(static fn() => $filesystem->delete($provider_temporary, false, 'f'), $cleanup_error)
                && !ultracache_dropin_provider_confirms_absence($filesystem, $provider_temporary, $listing_error)) {
                $failure('temporary-cleanup', $cleanup_error . ('' !== $listing_error ? ' | ' . $listing_error : ''), $temporary);
            }
        }
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('drop-in write failed', array('path' => $target ?? $basename, 'context' => 'write-' . $basename, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_delete_dropin($basename)
{
    $result=Ultra_Cache_Storage_Lifecycle::with_current_configuration(
        static fn()=>ultracache_delete_dropin_owned($basename),true);
    return !is_wp_error($result) && $result;
}

function ultracache_delete_dropin_owned($basename)
{
    try {
        $filesystem = ultracache_get_wp_filesystem();
        $path = ultracache_dropin_path($basename);
        if (!$filesystem || '' === $path) {
            return false;
        }

        $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
        $native_error = '';
        set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = (string) $message; return true; });
        try { $deleted = $filesystem->delete($provider_path, false, 'f'); }
        catch (\Throwable $error) { $deleted = false; $native_error = $error->getMessage(); }
        finally { restore_error_handler(); }
        if ($deleted) { return true; }
        $listing_error = '';
        if (ultracache_dropin_provider_confirms_absence($filesystem, $provider_path, $listing_error)) { return true; }
        return ultracache_filesystem_failure('drop-in delete failed', array('path' => $path, 'context' => 'delete-' . $basename,
            'stage' => 'provider-delete', 'native_error' => $native_error, 'listing_error' => $listing_error));
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('drop-in delete failed', array('path' => $path ?? $basename,
            'context' => 'delete-' . $basename, 'stage' => 'provider-delete', 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_dropin_filesize($basename)
{
    try {
        $filesystem = ultracache_get_wp_filesystem();
        $path = ultracache_dropin_path($basename);
        return ($filesystem && '' !== $path && $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path))) ? max(0, (int) $filesystem->size(ultracache_filesystem_provider_path($filesystem, $path))) : 0;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('drop-in size failed', array('path' => $path ?? $basename, 'context' => 'size-' . $basename, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_dropin_filemtime($basename)
{
    try {
        $filesystem = ultracache_get_wp_filesystem();
        $path = ultracache_dropin_path($basename);
        return ($filesystem && '' !== $path && $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path))) ? max(0, (int) $filesystem->mtime(ultracache_filesystem_provider_path($filesystem, $path))) : 0;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('drop-in mtime failed', array('path' => $path ?? $basename, 'context' => 'mtime-' . $basename, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_get_wp_filesystem()
{
    static $initializing = false;
    global $wp_filesystem;

    // A diagnostic callback may ask for file storage while initialization is
    // still running. That exact in-flight call cannot start itself recursively;
    // later independent calls remain free to retry after any real failure.
    if ($initializing) { return false; }
    // WordPress or another component can already have connected this object
    // with request-supplied credentials. Do not replace it without those args.
    if (is_object($wp_filesystem)) { return $wp_filesystem; }
    $initializing = true;
    try {
        if (!function_exists('WP_Filesystem')
            && !ultracache_require_wordpress_admin_include('file.php', 'WP_Filesystem')) {
            ultracache_filesystem_failure('filesystem initialization failed', array('context' => 'wp-filesystem-initialize', 'reason' => 'wordpress-filesystem-api-unavailable'));
            return false;
        }

        $credentials = ultracache_configured_filesystem_credentials();
        if (!WP_Filesystem($credentials)) {
            $errors = is_object($wp_filesystem) && is_wp_error($wp_filesystem->errors ?? null) ? $wp_filesystem->errors : null;
            // Our failed factory call must not leave a half-initialized object
            // to be reused as a connection by the next independent operation.
            $wp_filesystem = null;
            ultracache_filesystem_failure('filesystem initialization failed', array(
                'context' => 'wp-filesystem-initialize', 'reason' => 'wordpress-filesystem-initialization-rejected',
                'native_codes' => $errors ? $errors->get_error_codes() : array(),
                'native_error' => $errors ? implode(' | ', $errors->get_error_messages()) : '',
            ));
            return false;
        }

        if (!is_object($wp_filesystem)) {
            ultracache_filesystem_failure('filesystem initialization failed', array('context' => 'wp-filesystem-initialize', 'reason' => 'wordpress-filesystem-object-unavailable'));
            return false;
        }

        return $wp_filesystem;
    } catch (\Throwable $error) {
        $wp_filesystem = null;
        return ultracache_filesystem_failure('filesystem initialization failed', array(
            'context' => 'wp-filesystem-initialize', 'native_error' => $error->getMessage(),
        ));
    } finally { $initializing = false; }
}

function ultracache_path_is_writable($path)
{
    try {
        $filesystem = ultracache_get_wp_filesystem();
        if ($filesystem && method_exists($filesystem, 'is_writable')) {
            return (bool) $filesystem->is_writable(ultracache_filesystem_provider_path($filesystem, $path));
        }

        if (function_exists('wp_is_writable')) {
            return wp_is_writable($path);
        }

        return false;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('writability check failed', array('path' => $path, 'context' => 'path-is-writable', 'native_error' => $provider_error->getMessage()));
    }
}
