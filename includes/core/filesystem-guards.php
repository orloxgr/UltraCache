<?php
/**
 * Guarded filesystem read, write, path, and generated-asset helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/filesystem-provider.php';

/** Report a real failed operation without turning diagnostics into an I/O prerequisite. */
function ultracache_filesystem_failure($message, array $context = array())
{
    static $debug_in_progress = false;
    static $history_in_progress = false;
    // A diagnostic consumer may itself perform IO. Skip only the notification
    // already on this stack; the nested operation and its History still run.
    if (!$debug_in_progress && !$history_in_progress) {
        $debug_in_progress = true;
        try { ultracache_debug_log($message, $context); } catch (\Throwable $error) { $context['debug_error'] = $error->getMessage(); }
        finally { $debug_in_progress = false; }
    }
    $can_record = !$history_in_progress;
    if ($can_record) { $history_in_progress = true; }
    try {
        if ($can_record && class_exists('Ultra_Cache_Error_History')) {
            if (Ultra_Cache_Error_History::record('filesystem', sanitize_key(str_replace(' ', '_', $message)), $message,
                array('action' => (string) ($context['context'] ?? ''),
                    'file' => (string) ($context['path'] ?? $context['to'] ?? $context['dir'] ?? ''),
                    'stage' => (string) ($context['stage'] ?? ''),
                    'detail' => wp_json_encode($context)))) { return false; }
            $writer_error = Ultra_Cache_Error_History::get_record_error();
            if ('' !== $writer_error) { $context['history_error'] = $writer_error; }
            elseif (isset($GLOBALS['wpdb']->last_error) && '' !== (string) $GLOBALS['wpdb']->last_error) { $context['history_error'] = (string) $GLOBALS['wpdb']->last_error; }
        }
    } catch (\Throwable $error) { $context['history_error'] = $error->getMessage(); }
    finally { if ($can_record) { $history_in_progress = false; } }
    try {
        error_log('UltraCache filesystem failure: ' . $message . ' ' . json_encode($context, JSON_UNESCAPED_SLASHES));
    } catch (\Throwable $error) { /* Diagnostics cannot turn failed IO into a thrown primary operation. */ }
    return false;
}

/** Read an internal, fixed bundled resource from the executing plugin installation.
 * Callers supply code-owned relative names, never user/configurable paths.
 */
function ultracache_read_installed_plugin_file($relative, $context = '')
{
    $path = ultracache_plugin_dir($relative);
    $cause = '';
    set_error_handler(static function ($severity, $message) use (&$cause) { $cause = (string) $message; return true; });
    try { $bytes = file_get_contents($path); }
    catch (\Throwable $error) { $bytes = false; $cause = $error->getMessage(); }
    finally { restore_error_handler(); }
    if (!is_string($bytes)) {
        return ultracache_filesystem_failure('installed plugin resource read failed', array('path' => $path,
            'context' => (string) $context, 'native_error' => $cause));
    }
    return $bytes;
}

function ultracache_php_string_literal($value)
{
    return "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), (string) $value) . "'";
}

function ultracache_php_float_literal($value)
{
    return rtrim(rtrim(sprintf('%.6F', (float) $value), '0'), '.');
}


/**
 * Internal file read primitive. Do not call this with user/configurable paths.
 * Use ultracache_guarded_file_get_contents() or ultracache_safe_file_get_contents() instead.
 */
function ultracache_internal_file_get_contents($path, $context = '', $suppress_warnings = false)
{
    try {
        $path = (string) $path;
        $context = (string) $context;
        $filesystem = ultracache_get_wp_filesystem();

        if (!$filesystem || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path)) || !$filesystem->is_file(ultracache_filesystem_provider_path($filesystem, $path))) {
            ultracache_debug_log('file_get_contents failed', array('path' => $path, 'context' => $context, 'reason' => 'wp-filesystem-unavailable-or-file-missing'));
            return false;
        }

        $data = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $path));
        if (false === $data) {
            ultracache_filesystem_failure('file_get_contents failed', array('path' => $path, 'context' => $context));
        }

        return $data;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('file_get_contents failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_guarded_file_get_contents($path, $context = '', $suppress_warnings = false, $allowed_roots = array())
{
    $path = (string) $path;
    $context = (string) $context;

    if (!function_exists('ultracache_is_allowed_readable_path') || !ultracache_is_allowed_readable_path($path, $context, is_array($allowed_roots) ? $allowed_roots : array())) {
        ultracache_debug_log('file_get_contents blocked: path outside allowed read roots', array('path' => $path, 'context' => $context));
        return false;
    }

    return ultracache_internal_file_get_contents($path, $context, $suppress_warnings);
}

/**
 * Back-compatible guarded read helper. The name is retained for existing code,
 * but reads now pass through UltraCache's readable-path allowlist.
 */
function ultracache_safe_file_get_contents($path, $context = '', $suppress_warnings = false, $allowed_roots = array())
{
    return ultracache_guarded_file_get_contents($path, $context, $suppress_warnings, $allowed_roots);
}

/**
 * Return narrowly scoped filesystem roots for local CSS/JS/font asset reads.
 * These guards are for optimization reads only; blocked reads must leave the
 * original frontend asset untouched rather than breaking the page.
 */
function ultracache_get_asset_readable_roots($type = '')
{
    $type = strtolower(trim((string) $type));
    $roots = array();

    if ('generated-css' === $type && defined('ULTRACACHE_CACHE_DIR')) {
        $roots = array(ULTRACACHE_CACHE_DIR);
    } elseif ('cached-html' === $type && defined('ULTRACACHE_CACHE_DIR')) {
        $roots = array(ULTRACACHE_CACHE_DIR);
    } else {
        foreach (array('ULTRACACHE_CACHE_DIR', 'ULTRACACHE_OPTIMIZED_IMAGES_DIR', 'ULTRACACHE_AVIF_DIR', 'ULTRACACHE_WEBP_DIR') as $constant) {
            if (defined($constant)) {
                $roots[] = constant($constant);
            }
        }
        $plugins_root = ultracache_plugins_root_dir();
        if ('' !== $plugins_root) {
            $roots[] = $plugins_root;
        }
        $mu_plugins_root = ultracache_mu_plugins_root_dir();
        if ('' !== $mu_plugins_root) {
            $roots[] = $mu_plugins_root;
        }
        if (function_exists('get_theme_root')) {
            $roots[] = get_theme_root();
        }
        $uploads = ultracache_uploads_base_info();
        if (!empty($uploads['basedir'])) {
            $roots[] = $uploads['basedir'];
        }
        $includes_root = ultracache_wordpress_includes_dir();
        if ('' !== $includes_root) {
            $roots[] = $includes_root;
        }
    }

    // Typed public CSS/JS can be served from the content or WordPress root too.
    // Their existing extension check still precedes this read boundary.
    if (in_array($type, array('css', 'font-css', 'js'), true)) {
        $roots[] = ultracache_wordpress_content_dir();
        $roots[] = ultracache_wordpress_core_root_dir();
    }

    $plugin_root = ultracache_plugin_dir();
    if (is_string($plugin_root) && '' !== $plugin_root) {
        $roots[] = $plugin_root;
    }

    $normalized = array();
    foreach ($roots as $root) {
        $root = ultracache_normalize_filesystem_path_for_guard($root);
        if ('' !== $root && !in_array($root, $normalized, true)) {
            $normalized[] = $root;
        }
    }

    return (array) apply_filters('ultracache_asset_readable_roots', $normalized, $type);
}

function ultracache_asset_read_allowed_extensions($type = '')
{
    $type = strtolower(trim((string) $type));
    switch ($type) {
        case 'css':
        case 'font-css':
        case 'generated-css':
            return array('css');
        case 'js':
            return array('js', 'mjs');
        case 'cached-html':
            return array('html', 'htm');
        default:
            return array();
    }
}

/**
 * Guarded local asset read for optimization pipelines.
 * This never controls frontend delivery; if a read is blocked or fails, callers
 * should skip optimization and keep the original asset reference.
 */
function ultracache_guarded_asset_file_get_contents($path, $type = '', $context = '', $suppress_warnings = false)
{
    $path = (string) $path;
    $type = strtolower(trim((string) $type));
    $context = '' !== (string) $context ? (string) $context : ('asset_read_' . $type);

    $allowed_extensions = ultracache_asset_read_allowed_extensions($type);
    if (!empty($allowed_extensions)) {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if ('' === $extension || !in_array($extension, $allowed_extensions, true)) {
            ultracache_debug_log('asset file_get_contents blocked: extension not allowed', array(
                'path' => $path,
                'type' => $type,
                'context' => $context,
                'extension' => $extension,
            ));
            return false;
        }
    }

    return ultracache_guarded_file_get_contents($path, $context, (bool) $suppress_warnings, ultracache_get_asset_readable_roots($type));
}




/**
 * Remove source map reference comments from generated assets.
 *
 * Production-generated UltraCache CSS/JS does not ship matching .map files.
 * Keeping sourceMappingURL comments causes browsers/devtools to request missing
 * .map files and can trigger noisy 404 burst firewall alerts during testing.
 */
function ultracache_strip_source_mapping_url_comments($contents)
{
    $contents = (string) $contents;
    if ('' === $contents || false === stripos($contents, 'sourceMappingURL')) {
        return $contents;
    }

    // CSS-style block source-map comments: /*# sourceMappingURL=file.css.map */
    $contents = (string) preg_replace('/\/\*[#@]\s*sourceMappingURL\s*=\s*[\s\S]*?\*\//i', '', $contents);

    // JS-style line source-map comments: //# sourceMappingURL=file.js.map
    $contents = (string) preg_replace('/^[ \t]*\/\/[#@]\s*sourceMappingURL\s*=.*(?:\r?\n|$)/mi', '', $contents);

    // Also catch inline JS source-map comments after a statement terminator.
    $contents = (string) preg_replace('/([;{}])\s*\/\/[#@]\s*sourceMappingURL\s*=[^\r\n]*/i', '$1', $contents);

    return $contents;
}

/**
 * Return whether a PHP write is the inert directory index used below
 * UltraCache-owned generated-data directories.
 *
 * Generic guarded writes must never create executable runtime PHP. Managed
 * WordPress cache drop-ins use ultracache_write_dropin() instead.
 *
 * @param string $path     Destination path.
 * @param string $contents Proposed file contents.
 * @return bool
 */
function ultracache_is_inert_directory_index_php($path, $contents)
{
    if ('index.php' !== strtolower((string) wp_basename((string) $path))) {
        return false;
    }

    $normalized = str_replace(array("\r\n", "\r"), "\n", trim((string) $contents));
    return "<?php\n// Silence is golden." === $normalized;
}

function ultracache_safe_file_put_contents($path, $contents, $flags = 0, $context = '')
{
    try {
        $path = (string) $path;
        $context = (string) $context;
        if ('' === $path) {
            ultracache_filesystem_failure('file_put_contents failed', array('path' => $path, 'context' => $context, 'reason' => 'empty-path'));
            return false;
        }

        if (!ultracache_is_allowed_writable_path($path, $context)) {
            ultracache_debug_log('file_put_contents blocked: path outside allowed write roots', array('path' => $path, 'context' => $context));
            return false;
        }

        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $php_like_extensions = array('php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'inc');
        if (in_array($extension, $php_like_extensions, true)
            && (FILE_APPEND === ($flags & FILE_APPEND) || !ultracache_is_inert_directory_index_php($path, $contents))) {
            ultracache_debug_log('file_put_contents blocked: executable PHP is not permitted through the generic write helper', array('path' => $path, 'context' => $context));
            return false;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem || !method_exists($filesystem, 'put_contents')) {
            ultracache_filesystem_failure('file_put_contents failed', array('path' => $path, 'context' => $context, 'reason' => 'wp-filesystem-unavailable'));
            return false;
        }

        $dir = dirname($path);
        if ('' !== $dir && '.' !== $dir && !$filesystem->is_dir(ultracache_filesystem_provider_path($filesystem, $dir))) {
            if (!ultracache_safe_mkdir($dir, 0755, true, $context . ' parent mkdir')) {
                return false;
            }
        }

        if (LOCK_EX === ($flags & LOCK_EX)) {
            if (!($filesystem instanceof WP_Filesystem_Direct)) {
                // Remote streams need not implement flock. Coordinate cooperating
                // WordPress writers on their shared database connection instead;
                // the actual read/append/write stays in the selected provider.
                return ultracache_filesystem_exclusive_write($path, $context, static function () use ($filesystem, $path, $contents, $flags, $context) {
                    return ultracache_filesystem_put_contents($filesystem, $path, $contents, $flags, $context);
                });
            }
            // Direct writes retain the native file lock and stream semantics.
            $stream = @fopen($path, 'c+b');
            if (false === $stream) { return ultracache_filesystem_failure('locked write open failed', array('path' => $path, 'context' => $context)); }
            $locked = false;
            $completed = false;
            try {
                $locked = flock($stream, LOCK_EX);
                if (!$locked) { return ultracache_filesystem_failure('locked write lock failed', array('path' => $path, 'context' => $context)); }
                if (FILE_APPEND === ($flags & FILE_APPEND)) {
                    if (0 !== fseek($stream, 0, SEEK_END)) { return ultracache_filesystem_failure('locked write seek failed', array('path' => $path, 'context' => $context)); }
                } elseif (!ftruncate($stream, 0) || !rewind($stream)) {
                    return ultracache_filesystem_failure('locked write truncate failed', array('path' => $path, 'context' => $context));
                }
                $data = (string) $contents;
                $written = 0;
                while ($written < strlen($data)) {
                    $chunk = fwrite($stream, substr($data, $written));
                    if (false === $chunk || 0 === $chunk) { return ultracache_filesystem_failure('locked write failed', array('path' => $path, 'context' => $context, 'written' => $written)); }
                    $written += $chunk;
                }
                if (!fflush($stream)) { return ultracache_filesystem_failure('locked write flush failed', array('path' => $path, 'context' => $context)); }
                $completed = true;
                // Keep the helper's existing append return convention (total size).
                return FILE_APPEND === ($flags & FILE_APPEND) ? ftell($stream) : $written;
            } finally {
                if ($locked) { flock($stream, LOCK_UN); }
                fclose($stream);
                if ($completed) { $filesystem->chmod(ultracache_filesystem_provider_path($filesystem, $path), FS_CHMOD_FILE); }
            }
        }

        return ultracache_filesystem_put_contents($filesystem, $path, $contents, $flags, $context);
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('file_put_contents failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

/** Blocking LOCK_EX coordination for providers without native stream locks. */
function ultracache_filesystem_exclusive_write($path, $context, callable $write)
{
    global $wpdb;
    // Names are server-wide and limited to 64 bytes. Use the guarded logical
    // path and database, not a request-local SFTP resource identifier.
    $name = 'uc.fs.' . substr(hash('sha256', DB_NAME . "\0" . wp_normalize_path($path)), 0, 58);
    $locked = false;
    try {
        do {
            $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 1)', $name));
            if (null === $result || !in_array((string) $result, array('0', '1'), true)) {
                return ultracache_filesystem_failure('locked write lock failed', array('path' => $path, 'context' => $context, 'stage' => 'lock-acquire', 'native_error' => (string) $wpdb->last_error));
            }
            // One second is a wait interval, not a cutoff. Like blocking flock,
            // contention waits for the writer; no attempt cap or stale lease.
        } while ('0' === (string) $result);
        $locked = true;
        return $write();
    } catch (\Throwable $error) {
        return ultracache_filesystem_failure('locked write failed', array('path' => $path, 'context' => $context, 'native_error' => $error->getMessage()));
    } finally {
        if ($locked) {
            try {
                $released = $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
                if ('1' !== (string) $released) {
                    ultracache_filesystem_failure('locked write unlock failed', array('path' => $path, 'context' => $context, 'stage' => 'lock-release', 'native_error' => (string) $wpdb->last_error));
                }
            } catch (\Throwable $error) {
                ultracache_filesystem_failure('locked write unlock failed', array('path' => $path, 'context' => $context, 'stage' => 'lock-release', 'native_error' => $error->getMessage()));
            }
        }
    }
}

/** Provider-owned write; caller has validated the path and acquired LOCK_EX when requested. */
function ultracache_filesystem_put_contents($filesystem, $path, $contents, $flags, $context)
{
    $existing = '';
    if (FILE_APPEND === ($flags & FILE_APPEND)) {
        $read_error = '';
        set_error_handler(static function ($severity, $message) use (&$read_error) { $read_error = (string) $message; return true; });
        try {
            $existing = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $path));
        } catch (\Throwable $error) {
            $existing = false; $read_error = $error->getMessage();
        } finally { restore_error_handler(); }
        // A failed metadata probe cannot authorize replacing existing bytes.
        // Read first; only a successful parent listing can establish absence
        // after an actual read failure, allowing append to create a new file.
        $listing_error = '';
        if (false === $existing) {
            $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
            set_error_handler(static function ($severity, $message) use (&$listing_error) { $listing_error = (string) $message; return true; });
            try {
                $entries = $filesystem->dirlist(dirname($provider_path), true, false);
                // Core FTPext folds a successful empty LIST into false. Keep
                // that distinct from a failed LIST on the selected connection.
                if (false === $entries && ($filesystem->link ?? null) instanceof \FTP\Connection
                    && function_exists('ftp_rawlist') && array() === ftp_rawlist($filesystem->link, dirname($provider_path))) {
                    $entries = array();
                }
            }
            catch (\Throwable $error) { $entries = false; $listing_error = $error->getMessage(); }
            finally { restore_error_handler(); }
            if (is_array($entries) && !array_key_exists(basename($provider_path), $entries)) {
                $existing = '';
            } else {
                return ultracache_filesystem_failure('append read failed', array('path' => $path, 'context' => $context,
                    'stage' => 'existing-read', 'native_error' => $read_error, 'listing_error' => $listing_error));
            }
        }
        $existing = (string) $existing;
    }

    $data = $existing . (string) $contents;
    $write_error = '';
    set_error_handler(static function ($severity, $message) use (&$write_error) { $write_error = (string) $message; return true; });
    try {
        $result = $filesystem->put_contents(ultracache_filesystem_provider_path($filesystem, $path), $data, FS_CHMOD_FILE);
    } catch (\Throwable $error) {
        $result = false; $write_error = $error->getMessage();
    } finally { restore_error_handler(); }
    if (false === $result) {
        ultracache_filesystem_failure('file_put_contents failed', array('path' => $path, 'context' => $context, 'native_error' => $write_error));
        return false;
    }

    return strlen($data);
}

/**
 * Publish an already staged/verified file in its selected filesystem namespace.
 * Callers validate the allowed destination and retain temporary-file cleanup.
 * A null digest retains the generic provider-move contract without requiring
 * the caller to read a whole source merely to authorize moving it.
 */
function ultracache_publish_prepared_file($filesystem, $temporary, $target, $digest, callable $failure)
{
    $native = is_object($filesystem) && get_class($filesystem) === 'WP_Filesystem_Direct';
    $provider_target = ultracache_filesystem_provider_path($filesystem, $target);
    $provider_temporary = ultracache_filesystem_provider_path($filesystem, $temporary);
    $attempt = static function (callable $operation, &$cause) {
        $cause = '';
        set_error_handler(static function ($severity, $message) use (&$cause) { $cause .= ('' === $cause ? '' : ' | ') . (string) $message; return true; });
        try { return $operation(); }
        catch (\Throwable $error) { $cause .= ('' === $cause ? '' : ' | ') . $error->getMessage(); return false; }
        finally { restore_error_handler(); }
    };
    $original = null; $observation_error = '';
    if (!$native) {
        // Core overwrite can delete a destination first. A known directory is
        // not the file this caller is publishing; retain its unrelated data.
        if ($filesystem->is_dir($provider_target)) { return $failure('destination-type', 'destination-is-a-directory'); }
        // Restoration data is opportunistic, never approval to publish.
        $original = $attempt(static fn() => $filesystem->get_contents($provider_target), $observation_error);
    }
    $native_error = '';
    $published = $attempt(static fn() => $native ? rename($temporary, $target)
        : $filesystem->move($provider_temporary, $provider_target, true), $native_error);
    clearstatcache();
    // The caller already verified its staged source. Actual successful move
    // commits it; unrelated metadata/read capability cannot veto that result.
    if ($published) { return true; }
    if (is_string($digest)) {
        $verification_error = '';
        $bytes = $attempt(static fn() => $filesystem->get_contents($provider_target), $verification_error);
        if (is_string($bytes) && hash_equals($digest, hash('sha256', $bytes))) { return true; }
    }
    if (!$native) {
        // Some servers cannot rename over a file. Recover at that actual
        // failure using a complete byte write, then verify its real result.
        $replacement_error = '';
        $replacement = $attempt(static fn() => $filesystem->get_contents($provider_temporary), $replacement_error);
        if (is_string($replacement) && (null === $digest || hash_equals($digest, hash('sha256', $replacement)))) {
            $write_error = ''; $verification_error = '';
            $attempt(static fn() => $filesystem->put_contents($provider_target, $replacement, FS_CHMOD_FILE), $write_error);
            $bytes = $attempt(static fn() => $filesystem->get_contents($provider_target), $verification_error);
            if ($bytes === $replacement) {
                // Digest publication callers own temporary cleanup separately.
                if (is_string($digest)) { return true; }
                // A generic move also promises to consume its source.
                $cleanup_error = '';
                if ($attempt(static fn() => $filesystem->delete($provider_temporary, false, 'f'), $cleanup_error)) { return true; }
                $native_error = '' !== $cleanup_error ? $cleanup_error : 'The published source could not be removed.';
            } else {
                $native_error = $write_error ?: ($verification_error ?: 'Published contents do not match the staged source.');
            }
        } elseif ('' !== $replacement_error) {
            $native_error = $replacement_error;
        }
    }
    if (!$native && is_string($original)) {
        $restoration_error = '';
        $current = $attempt(static fn() => $filesystem->get_contents($provider_target), $restoration_error);
        if ($current !== $original) {
            $attempt(static fn() => $filesystem->put_contents($provider_target, $original, FS_CHMOD_FILE), $restoration_error);
            $current = $attempt(static fn() => $filesystem->get_contents($provider_target), $restoration_error);
            if ($current !== $original) { $failure('original-restoration', $restoration_error ?: 'Original contents could not be restored.'); }
        }
    }
    return $failure('publish', $native_error);
}

/** Publish verified non-executable generated assets through WordPress Filesystem. */
function ultracache_safe_publish_asset($path, $contents, $context = '')
{
    try {
        $path = (string) $path;
        $contents = (string) $contents;
        if ('' === $contents || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), array('js', 'mjs', 'css', 'json', 'woff2', 'woff', 'ttf', 'otf'), true)
            || !ultracache_is_allowed_writable_path($path, $context)) {
            return false;
        }
        $digest = hash('sha256', $contents);
        $matches = static function ($candidate) use ($digest, $context) {
            $bytes = ultracache_guarded_asset_file_get_contents($candidate, '', $context . ' verify', true);
            return is_string($bytes) && hash_equals($digest, hash('sha256', $bytes));
        };
        if ($matches($path)) {
            return true;
        }
        try {
            $temporary = $path . '.tmp-' . bin2hex(random_bytes(12));
        } catch (\Throwable $error) {
            return false;
        }
        if (!ultracache_is_allowed_writable_path($temporary, $context)) {
            return false;
        }
        try {
            // The unique private pathname has no competing writer; LOCK_EX is not
            // an atomic-publication primitive and is unnecessary for this temp file.
            $written = ultracache_safe_file_put_contents($temporary, $contents, 0, $context);
            if (false === $written || (int) $written !== strlen($contents) || !$matches($temporary)) {
                return false;
            }
            $filesystem = ultracache_get_wp_filesystem();
            if (!$filesystem) { return false; }
            $failure = static function ($stage, $reason = '') use ($path, $context) {
                return ultracache_filesystem_failure('asset publication failed', array(
                    'path' => $path, 'context' => $context, 'stage' => $stage, 'reason' => $reason,
                ));
            };
            return ultracache_publish_prepared_file($filesystem, $temporary, $path, $digest, $failure);
        } finally {
            ultracache_safe_unlink($temporary, $context . ' temporary cleanup');
        }
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('asset publication failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_normalize_filesystem_path_for_guard($path)
{
    $path = is_string($path) ? trim($path) : '';
    if ('' === $path) {
        return '';
    }

    $real = realpath($path);
    if (false !== $real) {
        return str_replace('\\', '/', $real);
    }

    $dir = dirname($path);
    $base = basename($path);
    $dir_real = realpath($dir);
    if (false !== $dir_real) {
        return rtrim(str_replace('\\', '/', $dir_real), '/') . '/' . $base;
    }

    return str_replace('\\', '/', $path);
}

function ultracache_path_has_dir_prefix($path, $dir)
{
    $path = ultracache_normalize_filesystem_path_for_guard($path);
    $dir = ultracache_normalize_filesystem_path_for_guard($dir);
    return ultracache_normalized_path_has_dir_prefix($path, $dir);
}

/** Compare paths already resolved by this operation, without resolving them again. */
function ultracache_normalized_path_has_dir_prefix($path, $dir)
{
    if ('' === $path || '' === $dir) {
        return false;
    }

    $dir = rtrim($dir, '/') . '/';
    return 0 === strpos($path, $dir) || rtrim($path, '/') === rtrim($dir, '/');
}


function ultracache_get_default_readable_roots($context = '', $resolve_paths = true)
{
    $roots = array();

    foreach (array('ULTRACACHE_CACHE_DIR', 'ULTRACACHE_OPTIMIZED_IMAGES_DIR', 'ULTRACACHE_AVIF_DIR', 'ULTRACACHE_WEBP_DIR', 'ULTRACACHE_OBJECT_CACHE_DIR') as $constant) {
        if (defined($constant)) {
            $roots[] = constant($constant);
        }
    }
    $plugins_root = ultracache_plugins_root_dir();
    if ('' !== $plugins_root) {
        $roots[] = $plugins_root;
    }
    $mu_plugins_root = ultracache_mu_plugins_root_dir();
    if ('' !== $mu_plugins_root) {
        $roots[] = $mu_plugins_root;
    }
    if (function_exists('get_theme_root')) {
        $roots[] = get_theme_root();
    }
    $uploads = ultracache_uploads_base_info();
    if (!empty($uploads['basedir'])) {
        $roots[] = $uploads['basedir'];
    }
    $includes_root = ultracache_wordpress_includes_dir();
    if ('' !== $includes_root) {
        $roots[] = $includes_root;
    }

    $plugin_root = ultracache_plugin_dir();
    if (is_string($plugin_root) && '' !== $plugin_root) {
        $roots[] = $plugin_root;
    }

    // The guard resolves its actual candidate roots before comparing them.
    // Do not resolve every unrelated default directory for each small read.
    // Existing callers and filters retain their canonical-root contract.
    if (!$resolve_paths && false === has_filter('ultracache_default_readable_roots')) {
        return $roots;
    }

    $normalized = array();
    foreach ($roots as $root) {
        $root = ultracache_normalize_filesystem_path_for_guard($root);
        if ('' !== $root && !in_array($root, $normalized, true)) {
            $normalized[] = $root;
        }
    }

    return (array) apply_filters('ultracache_default_readable_roots', $normalized, (string) $context);
}

function ultracache_read_context_allows_wp_config($context)
{
    $context = strtolower((string) $context);
    foreach (array('wp_config', 'wp-cache', 'set_wp_cache_flag', 'get_wp_cache_define_status') as $token) {
        if (false !== strpos($context, $token)) {
            return true;
        }
    }
    return false;
}

function ultracache_read_context_allows_root_server_config($context)
{
    $context = strtolower((string) $context);
    foreach (array('sync_browser_cache_rules', 'sync_apache_static_html_delivery_rules', 'sync_litespeed_cache_rules', 'browser_cache', 'apache_static_html_delivery', 'litespeed_cache', 'dashboard diagnostics', 'dashboard path diagnostic', 'path_diagnostic') as $token) {
        if (false !== strpos($context, $token)) {
            return true;
        }
    }
    return false;
}

function ultracache_is_allowed_readable_path($path, $context = '', $allowed_roots = array())
{
    $path = is_string($path) ? trim($path) : '';
    $context = (string) $context;
    if ('' === $path) {
        return false;
    }

    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)) {
        return false;
    }

    $normalized = ultracache_normalize_filesystem_path_for_guard($path);
    if ('' === $normalized) {
        return false;
    }

    $roots = is_array($allowed_roots) && !empty($allowed_roots) ? $allowed_roots : ultracache_get_default_readable_roots($context, false);
    // Roots form a union: their order cannot change the allowed result. Try
    // broad roots first rather than repeatedly resolving narrower directories
    // before reaching the same containing WordPress/content root.
    usort($roots, static function ($left, $right) {
        return (is_string($left) ? strlen($left) : PHP_INT_MAX) <=> (is_string($right) ? strlen($right) : PHP_INT_MAX);
    });
    foreach ($roots as $root) {
        $root = ultracache_normalize_filesystem_path_for_guard($root);
        if ('' !== $root && ultracache_normalized_path_has_dir_prefix($normalized, $root)) {
            return true;
        }
    }

    $base = basename($normalized);

    if ('wp-config.php' === $base && ultracache_read_context_allows_wp_config($context)) {
        return ultracache_is_loaded_wp_config_path($normalized);
    }

    if (ultracache_read_context_allows_root_server_config($context) && in_array($base, array('.htaccess', 'web.config'), true)) {
        $root = ultracache_normalize_filesystem_path_for_guard(ultracache_get_wordpress_home_path());
        if ('' !== $root && ultracache_normalized_path_has_dir_prefix($normalized, $root)) {
            return true;
        }
    }

    foreach (array('advanced-cache.php', 'object-cache.php') as $dropin_file) {
        $dropin_path = function_exists('ultracache_dropin_path') ? ultracache_dropin_path($dropin_file) : '';
        if ('' !== $dropin_path && $normalized === ultracache_normalize_filesystem_path_for_guard($dropin_path)) {
            // WordPress requires these two drop-ins directly under its content directory; allow read access only to these exact managed file paths for owner/conflict detection.
            return true;
        }
    }

    return (bool) apply_filters('ultracache_is_allowed_readable_path', false, $normalized, $context, $allowed_roots);
}


/**
 * Return whether a media-converter path is a narrowly managed AVIF/WebP file
 * inside the WordPress uploads tree.
 *
 * Upload conversion commits beside the real Media Library attachment rather
 * than below uploads/ultracache. Only the exact converter storage contexts are
 * admitted here, and temporary cleanup remains restricted to the generated
 * hidden .uc-tmp-* filename contract.
 */
function ultracache_is_media_converter_upload_path($path, $context = '')
{
    $normalized = ultracache_normalize_filesystem_path_for_guard($path);
    $context = (string) $context;
    if ('' === $normalized) {
        return false;
    }

    $allowed_contexts = array(
        'media_converter_atomic_commit',
        'media_converter_atomic_temp_cleanup',
        'media_converter_invalid_atomic_final_cleanup',
        'media_converter_unverifiable_freshness_cleanup',
        'media_converter_unaligned_freshness_cleanup',
        'media_converter_stale_output_cleanup',
        'media_converter_align_output_freshness',
        'media_replacement_atomic_commit',
        'media_replacement_atomic_temp_cleanup',
        'media_replacement_invalid_atomic_final_cleanup',
        'media_replacement_restart_created_final_cleanup',
    );
    if (!in_array($context, $allowed_contexts, true)) {
        return false;
    }

    $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : array();
    $uploads_base = isset($uploads['basedir']) && is_string($uploads['basedir'])
        ? ultracache_normalize_filesystem_path_for_guard($uploads['basedir'])
        : '';
    if ('' === $uploads_base || !ultracache_path_has_dir_prefix($normalized, $uploads_base)) {
        return false;
    }

    $extension = strtolower((string) pathinfo($normalized, PATHINFO_EXTENSION));
    if (!in_array($extension, array('avif', 'webp'), true)) {
        return false;
    }

    $basename = basename($normalized);
    $is_atomic_temp = 1 === preg_match('/^\.[A-Za-z0-9._-]+\.uc-tmp-[A-Za-z0-9_-]+\.(?:avif|webp)$/', $basename);

    if (in_array($context, array('media_converter_atomic_temp_cleanup', 'media_replacement_atomic_temp_cleanup'), true)) {
        return $is_atomic_temp;
    }

    if (in_array($context, array('media_converter_atomic_commit', 'media_replacement_atomic_commit'), true)) {
        return $is_atomic_temp || false === strpos($basename, '.uc-tmp-');
    }

    return !$is_atomic_temp;
}

/**
 * Validate the complete same-directory temporary-to-final media commit pair.
 */
function ultracache_media_converter_atomic_commit_paths_match($from, $to, $context = '')
{
    if (!in_array((string) $context, array('media_converter_atomic_commit', 'media_replacement_atomic_commit'), true)) {
        return true;
    }

    $from = ultracache_normalize_filesystem_path_for_guard($from);
    $to = ultracache_normalize_filesystem_path_for_guard($to);
    if ('' === $from || '' === $to
        || !ultracache_is_media_converter_upload_path($from, $context)
        || !ultracache_is_media_converter_upload_path($to, $context)
        || dirname($from) !== dirname($to)) {
        return false;
    }

    $from_extension = strtolower((string) pathinfo($from, PATHINFO_EXTENSION));
    $to_extension = strtolower((string) pathinfo($to, PATHINFO_EXTENSION));
    if ($from_extension !== $to_extension) {
        return false;
    }

    $from_basename = basename($from);
    $to_basename = basename($to);
    return 1 === preg_match('/^\.[A-Za-z0-9._-]+\.uc-tmp-[A-Za-z0-9_-]+\.(?:avif|webp)$/', $from_basename)
        && false === strpos($to_basename, '.uc-tmp-');
}

function ultracache_is_allowed_destructive_path($path, $context = '')
{
    $normalized = ultracache_normalize_filesystem_path_for_guard($path);
    if ('' === $normalized) {
        return false;
    }

    if (ultracache_is_media_converter_upload_path($normalized, $context)) {
        return true;
    }

    foreach (array('ULTRACACHE_CACHE_DIR', 'ULTRACACHE_AVIF_DIR', 'ULTRACACHE_WEBP_DIR', 'ULTRACACHE_OBJECT_CACHE_DIR') as $constant) {
        if (defined($constant) && ultracache_path_has_dir_prefix($normalized, constant($constant))) {
            return true;
        }
    }

    // A target already inside a declared cache root needs no uploads lookup.
    // Read the current uploads root only when those roots did not match.
    $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : array();
    $uploads_base = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
    if ('' !== $uploads_base && function_exists('ultracache_storage_join_path')
        && ultracache_path_has_dir_prefix($normalized, ultracache_storage_join_path($uploads_base, 'ultracache'))) {
        return true;
    }

    if (false !== strpos((string) $context, 'media_library_replacement_cleanup_original')) {
        $uploads_base = '';
        $uploads      = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : array();
        if (isset($uploads['basedir']) && is_string($uploads['basedir'])) {
            $uploads_base = ultracache_normalize_filesystem_path_for_guard($uploads['basedir']);
        }

        if ('' !== $uploads_base && ultracache_path_has_dir_prefix($normalized, $uploads_base) && preg_match('/\.(?:jpe?g|png)$/i', $normalized)) {
            return true;
        }
    }

    $allowed_files = array_filter(array(
        function_exists('ultracache_dropin_path') ? ultracache_dropin_path('advanced-cache.php') : '',
        function_exists('ultracache_dropin_path') ? ultracache_dropin_path('object-cache.php') : '',
    ));

    foreach ($allowed_files as $file) {
        if ($normalized === ultracache_normalize_filesystem_path_for_guard($file)) {
            return true;
        }
    }


    return false;
}

function ultracache_is_allowed_writable_path($path, $context = '')
{
    // realpath() cannot resolve a dangling link. Never authorize a leaf link
    // by resolving only its allowed parent and appending the basename.
    if (is_string($path) && is_link($path)) {
        return false;
    }

    $normalized = ultracache_normalize_filesystem_path_for_guard($path);
    $context = (string) $context;
    if ('' === $normalized) {
        return false;
    }

    if (ultracache_is_media_converter_upload_path($normalized, $context)) {
        return true;
    }

    $allowed_dirs = array();
    foreach (array('ULTRACACHE_CACHE_DIR', 'ULTRACACHE_OPTIMIZED_IMAGES_DIR', 'ULTRACACHE_AVIF_DIR', 'ULTRACACHE_WEBP_DIR', 'ULTRACACHE_OBJECT_CACHE_DIR') as $constant) {
        if (defined($constant)) {
            $allowed_dirs[] = constant($constant);
        }
    }

    $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : array();
    $uploads_base = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
    if ('' !== $uploads_base && function_exists('ultracache_storage_join_path')) {
        $allowed_dirs[] = ultracache_storage_join_path($uploads_base, 'ultracache');
    }

    foreach ($allowed_dirs as $dir) {
        if (ultracache_path_has_dir_prefix($normalized, $dir)) {
            return true;
        }
    }

    $base = basename($normalized);
    $dir = dirname($normalized);

    foreach (array('advanced-cache.php', 'object-cache.php') as $managed_file) {
        $target = function_exists('ultracache_dropin_path') ? ultracache_dropin_path($managed_file) : '';
        if ('' === $target) {
            continue;
        }
        $dropin_dir = dirname(wp_normalize_path($target));
        if ($normalized === ultracache_normalize_filesystem_path_for_guard($target)) {
            return true;
        }
        if (0 === strpos($base, $managed_file . '.tmp-') && ultracache_path_has_dir_prefix($normalized, $dropin_dir)) {
            return true;
        }
    }


    if (false !== strpos($context, 'sync_browser_cache_rules') || false !== strpos($context, 'sync_apache_static_html_delivery_rules') || false !== strpos($context, 'sync_litespeed_cache_rules')) {
        $root = wp_normalize_path(ultracache_get_wordpress_home_path());
        if (ultracache_path_has_dir_prefix($normalized, $root) && '.htaccess' === $base) {
            return true;
        }
    }

    if (false !== strpos($context, 'media_library_replacement_theme_css')) {
        $theme_roots = array();
        if (function_exists('get_stylesheet_directory')) {
            $theme_roots[] = get_stylesheet_directory();
        }
        if (function_exists('get_template_directory')) {
            $theme_roots[] = get_template_directory();
        }

        foreach (array_filter(array_unique($theme_roots)) as $theme_root) {
            $theme_root = ultracache_normalize_filesystem_path_for_guard($theme_root);
            if ('' !== $theme_root && ultracache_path_has_dir_prefix($normalized, $theme_root) && preg_match('/\.css$/i', $normalized)) {
                return true;
            }
        }
    }

    return (bool) apply_filters('ultracache_is_allowed_writable_path', false, $normalized, $context);
}

function ultracache_safe_unlink($path, $context = '')
{
    try {
        $path = is_string($path) ? $path : '';
        if ('' === $path) {
            return true;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) {
            return false;
        }

        if (!$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path))) {
            return true;
        }

        if (!ultracache_is_allowed_destructive_path($path, $context)) {
            ultracache_debug_log('unlink blocked: path outside allowed roots', array('path' => $path, 'context' => (string) $context));
            return false;
        }

        error_clear_last();
        $result = $filesystem->delete(ultracache_filesystem_provider_path($filesystem, $path), false, 'f');
        $native_error = error_get_last();
        if (!$result && $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path))) {
            ultracache_filesystem_failure('unlink failed', array('path' => $path, 'context' => (string) $context,
                'native_error' => (string) ($native_error['message'] ?? '')));
            return false;
        }

        return true;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('unlink failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_rename($from, $to, $context = '')
{
    try {
        $from = is_string($from) ? $from : '';
        $to = is_string($to) ? $to : '';
        $filesystem = ultracache_get_wp_filesystem();
        if ('' === $from || '' === $to || !$filesystem || !method_exists($filesystem, 'move')) {
            ultracache_filesystem_failure('rename failed', array('from' => $from, 'to' => $to, 'context' => (string) $context, 'reason' => 'invalid-path-or-wp-filesystem-unavailable'));
            return false;
        }

        if ($from === $to) {
            return $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $to));
        }

        $target_extension = strtolower((string) pathinfo($to, PATHINFO_EXTENSION));
        if (in_array($target_extension, array('php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'inc'), true)) {
            ultracache_debug_log('rename blocked: executable PHP targets are not permitted through the generic rename helper', array('from' => $from, 'to' => $to, 'context' => (string) $context));
            return false;
        }

        if (!ultracache_media_converter_atomic_commit_paths_match($from, $to, $context)) {
            ultracache_debug_log('rename blocked: invalid media converter atomic commit pair', array('from' => $from, 'to' => $to, 'context' => (string) $context));
            return false;
        }

        if (!ultracache_is_allowed_writable_path($from, $context) || !ultracache_is_allowed_writable_path($to, $context)) {
            ultracache_debug_log('rename blocked: path outside allowed write roots', array('from' => $from, 'to' => $to, 'context' => (string) $context));
            return false;
        }

        if (!$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $from))) {
            ultracache_filesystem_failure('rename failed: source missing', array('from' => $from, 'to' => $to, 'context' => (string) $context));
            return false;
        }

        if (get_class($filesystem) !== 'WP_Filesystem_Direct') {
            $failure = static function ($stage, $reason = '') use ($from, $to, $context) {
                return ultracache_filesystem_failure('rename failed', array(
                    'from' => $from, 'to' => $to, 'context' => (string) $context, 'stage' => $stage, 'reason' => $reason,
                ));
            };
            return ultracache_publish_prepared_file($filesystem, $from, $to, null, $failure);
        }

        $target_existed = $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $to));
        $native_error = '';
        // A same-filesystem native rename replaces an existing file atomically on supported hosts.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped handler captures rename warnings and is restored immediately.
        set_error_handler(static function($severity, $message) use (&$native_error) {
            unset($severity);
            $native_error = (string) $message;
            return true;
        });
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Native same-filesystem replacement is required for atomic publication.
            $native_result = rename($from, $to);
        } finally {
            restore_error_handler();
        }

        clearstatcache(true, $from);
        clearstatcache(true, $to);
        if ($native_result) {
            return true;
        }

        // WP_Filesystem overwrite may delete the existing target before moving the source.
        // Do not use that fallback when an existing valid target must survive a failed commit.
        if ($target_existed || in_array((string) $context, array('media_converter_atomic_commit', 'media_replacement_atomic_commit'), true)) {
            ultracache_filesystem_failure('rename failed: atomic move required', array('from' => $from, 'to' => $to, 'context' => (string) $context, 'native_error' => $native_error));
            return false;
        }

        $result = $filesystem->move(ultracache_filesystem_provider_path($filesystem, $from), ultracache_filesystem_provider_path($filesystem, $to), false);
        if ($result) {
            return true;
        }

        ultracache_filesystem_failure('rename failed', array('from' => $from, 'to' => $to, 'context' => (string) $context, 'native_error' => $native_error));
        return false;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('rename failed', array('from' => $from, 'to' => $to, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_mkdir($dir, $mode = 0755, $recursive = true, $context = '')
{
    try {
        $dir = is_string($dir) ? $dir : '';
        if ('' === $dir || !ultracache_is_allowed_writable_path($dir, $context)) {
            ultracache_debug_log('mkdir blocked: directory outside allowed write roots', array('dir' => $dir, 'mode' => $mode, 'recursive' => (bool) $recursive, 'context' => (string) $context));
            return false;
        }
        return ultracache_filesystem_mkdir($dir, $mode, $recursive, $context);
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('mkdir failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

/** Create an operation's resolved directory on its actual selected provider. */
function ultracache_filesystem_mkdir($dir, $mode = 0755, $recursive = true, $context = '')
{
    try {
        $dir = is_string($dir) ? $dir : '';
        if ('' === $dir) {
            return ultracache_filesystem_failure('mkdir failed', array('dir' => $dir, 'context' => (string) $context, 'reason' => 'empty-directory'));
        }
        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) {
            return ultracache_filesystem_failure('mkdir failed', array('dir' => $dir, 'context' => (string) $context, 'reason' => 'wp-filesystem-unavailable'));
        }
        $provider_dir = ultracache_filesystem_provider_path($filesystem, $dir);
        if ($filesystem->is_dir($provider_dir)) {
            return true;
        }
        // wp_mkdir_p owns native PHP paths. Remote providers must create their own
        // missing ancestors, regardless of which directories exist on the PHP host.
        if ($filesystem instanceof WP_Filesystem_Direct && $recursive && function_exists('wp_mkdir_p') && wp_mkdir_p($dir)) {
            return true;
        }
        $pending = array($provider_dir);
        $parent = wp_normalize_path(dirname($provider_dir));
        if (!$recursive && !$filesystem->is_dir($parent)) {
            // Some providers always recurse in mkdir(); honor this caller's false.
            return ultracache_filesystem_failure('mkdir failed', array('dir' => $dir, 'context' => (string) $context, 'reason' => 'parent-not-directory', 'recursive' => false));
        }
        if ($recursive) {
            while (!$filesystem->is_dir($parent) && $parent !== end($pending)) {
                $pending[] = $parent;
                $parent = wp_normalize_path(dirname($parent));
            }
        }
        foreach (array_reverse($pending) as $directory) {
            $made = $filesystem->mkdir($directory, $mode);
            clearstatcache(); // Stream-wrapper directory metadata may be cached too.
            if (!$made && !$filesystem->is_dir($directory)) {
                return ultracache_filesystem_failure('mkdir failed', array('dir' => $dir, 'provider_dir' => $directory, 'mode' => $mode, 'recursive' => (bool) $recursive, 'context' => (string) $context));
            }
        }
        return true;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('mkdir failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}



function ultracache_safe_rmdir_empty($dir, $context = '')
{
    try {
        $dir = is_string($dir) ? $dir : '';
        if ('' === $dir) {
            return true;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) {
            return false;
        }

        if (!$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $dir))) {
            return true;
        }

        if (!$filesystem->is_dir(ultracache_filesystem_provider_path($filesystem, $dir))
            || (get_class($filesystem) === 'WP_Filesystem_Direct' && is_link($dir))) {
            ultracache_debug_log('rmdir empty blocked: path is not a real directory', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        if (!ultracache_is_allowed_destructive_path($dir, $context)) {
            ultracache_debug_log('rmdir empty blocked: path outside allowed roots', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        $result = $filesystem->delete(ultracache_filesystem_provider_path($filesystem, $dir), false, 'd');
        return $result || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $dir));
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('rmdir empty failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_rmdir($dir, $context = '')
{
    try {
        $dir = is_string($dir) ? $dir : '';
        if ('' === $dir) {
            return true;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) {
            return false;
        }

        if (!$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $dir))) {
            return true;
        }

        if (!$filesystem->is_dir(ultracache_filesystem_provider_path($filesystem, $dir)) || is_link($dir)) {
            ultracache_debug_log('rmdir blocked: path is not a real directory', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        if (!ultracache_is_allowed_destructive_path($dir, $context)) {
            ultracache_debug_log('rmdir blocked: path outside allowed roots', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        $result = $filesystem->delete(ultracache_filesystem_provider_path($filesystem, $dir), true, 'd');
        if (!$result && $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $dir))) {
            ultracache_filesystem_failure('rmdir failed', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        return true;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('rmdir failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_filemtime($path, $context = '')
{
    try {
        $path = (string) $path;
        $filesystem = ultracache_get_wp_filesystem();
        if ('' === $path || !$filesystem || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path))) {
            return false;
        }

        $result = $filesystem->mtime(ultracache_filesystem_provider_path($filesystem, $path));
        if (false === $result) {
            ultracache_filesystem_failure('filemtime failed', array('path' => $path, 'context' => (string) $context));
        }

        return $result;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('filemtime failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_touch($path, $mtime = 0, $context = '')
{
    try {
        $path = (string) $path;
        $mtime = max(0, (int) $mtime);
        if ('' === $path || !ultracache_is_allowed_writable_path($path, $context)) {
            ultracache_debug_log('touch blocked: path outside allowed writable roots', array('path' => $path, 'context' => (string) $context));
            return false;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path)) || !$filesystem->is_file(ultracache_filesystem_provider_path($filesystem, $path))) {
            return false;
        }

        if ($mtime <= 0) {
            $mtime = time();
        }

        if (method_exists($filesystem, 'touch')) {
            $result = $filesystem->touch(ultracache_filesystem_provider_path($filesystem, $path), $mtime, $mtime);
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Guarded fallback for filesystem transports without touch().
            $result = @touch($path, $mtime, $mtime);
        }

        if (!$result) {
            ultracache_filesystem_failure('touch failed', array('path' => $path, 'mtime' => $mtime, 'context' => (string) $context));
            return false;
        }

        clearstatcache(true, $path);
        return true;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('touch failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_filesize($path, $context = '')
{
    try {
        $path = (string) $path;
        $filesystem = ultracache_get_wp_filesystem();
        if ('' === $path || !$filesystem || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path)) || !$filesystem->is_file(ultracache_filesystem_provider_path($filesystem, $path))) {
            return false;
        }

        $result = $filesystem->size(ultracache_filesystem_provider_path($filesystem, $path));
        if (false === $result) {
            ultracache_filesystem_failure('filesize failed', array('path' => $path, 'context' => (string) $context));
        }

        return $result;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('filesize failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_tempnam($dir, $prefix = 'ultracache', $context = '')
{
    try {
        $dir = (string) $dir;
        $prefix = (string) $prefix;
        if ('' === $dir || !ultracache_is_allowed_writable_path($dir, $context)) {
            ultracache_debug_log('tempnam directory blocked', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        $sanitized_prefix = preg_replace('/[^A-Za-z0-9._-]/', '', $prefix);
        if (!is_string($sanitized_prefix) || '' === $sanitized_prefix) {
            $sanitized_prefix = 'ultracache';
        }

        if (!function_exists('wp_tempnam')) {
            if (!ultracache_require_wordpress_admin_include('file.php', 'wp_tempnam')) {
                return ultracache_filesystem_failure('wp_tempnam unavailable', array('dir' => $dir, 'prefix' => $sanitized_prefix, 'context' => (string) $context));
            }
        }

        // WordPress expects a trailing separator and may return a path even if fopen failed.
        $result = wp_tempnam(substr($sanitized_prefix, 0, 32), trailingslashit($dir));
        if (!is_string($result) || '' === $result || !ultracache_path_has_dir_prefix($result, $dir) || !is_file($result)) {
            ultracache_filesystem_failure('wp_tempnam failed to create a file in the requested directory', array('dir' => $dir, 'prefix' => $sanitized_prefix, 'context' => (string) $context));
            return false;
        }

        return $result;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('temporary file failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_fread($stream, $length, $context = '')
{
    $length = max(0, (int) $length);
    if ($length <= 0) {
        return '';
    }

    if (!is_resource($stream)) {
        ultracache_filesystem_failure('fread failed: invalid stream', array('context' => (string) $context, 'length' => $length));
        return false;
    }

    $result = stream_get_contents($stream, $length);
    if (false === $result) {
        ultracache_filesystem_failure('stream_get_contents failed', array('context' => (string) $context, 'length' => $length));
    }

    return $result;
}

/** Resolve an actual provider stream when available; other providers use their byte API. */
function ultracache_filesystem_stream_path($filesystem, $path)
{
    if ($filesystem instanceof WP_Filesystem_Direct) { return $path; }
    return is_callable(array($filesystem, 'sftp_path'))
        ? $filesystem->sftp_path(ultracache_filesystem_provider_path($filesystem, $path))
        : null;
}

/** Preserve the actual open failure without leaking warnings into HTML or REST responses. */
function ultracache_filesystem_open_stream($stream_path, $mode, &$native_error)
{
    $native_error = '';
    set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = $message; return true; });
    try {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Caller guards the logical path and selects its provider stream.
        return fopen($stream_path, $mode);
    }
    catch (\Throwable $error) { $native_error = $error->getMessage(); return false; }
    finally { restore_error_handler(); }
}

/**
 * Read a requested byte range from the selected filesystem.
 *
 * Native/SSH2 streams preserve offset IO; byte-only providers use their own read API.
 *
 * @return array{data:string,eof:bool}|false
 */
function ultracache_safe_stream_read_chunk($path, $offset, $length, $context = '')
{
    try {
        $path = wp_normalize_path((string) $path);
        $offset = max(0, (int) $offset);
        $length = max(1, (int) $length);
        if ('' === $path || !ultracache_is_allowed_readable_path($path, $context)) {
            ultracache_debug_log('stream read blocked', array('path' => $path, 'offset' => $offset, 'length' => $length, 'context' => (string) $context));
            return false;
        }

        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) { return ultracache_filesystem_failure('stream read failed', array('path' => $path, 'context' => (string) $context, 'reason' => 'wp-filesystem-unavailable')); }
        $stream_path = ultracache_filesystem_stream_path($filesystem, $path);
        if (null === $stream_path) {
            try { $contents = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $path)); }
            catch (\Throwable $error) { return ultracache_filesystem_failure('stream read failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $error->getMessage())); }
            if (!is_string($contents)) { return ultracache_filesystem_failure('stream read failed', array('path' => $path, 'context' => (string) $context)); }
            $data = substr($contents, $offset, $length);
            return array('data' => $data, 'eof' => $offset + strlen($data) >= strlen($contents));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Guarded native or selected-provider stream.
        $handle = ultracache_filesystem_open_stream($stream_path, 'rb', $native_error);
        if (!is_resource($handle)) {
            ultracache_filesystem_failure('stream read open failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $native_error));
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek -- Guarded offset-based reads are unavailable through WP_Filesystem.
        if ($offset > 0 && 0 !== @fseek($handle, $offset)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the guarded native stream opened above.
            fclose($handle);
            ultracache_filesystem_failure('stream read seek failed', array('path' => $path, 'offset' => $offset, 'context' => (string) $context));
            return false;
        }
        $data = ultracache_safe_fread($handle, $length, $context);
        $eof = feof($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the guarded native stream opened above.
        fclose($handle);
        if (false === $data) {
            return false;
        }
        return array('data' => (string) $data, 'eof' => (bool) $eof || strlen((string) $data) < $length);
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('stream read failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

/**
 * Create or truncate a guarded writable stream file.
 *
 * @param string $path    Target path.
 * @param string $context Diagnostic context.
 * @return bool
 */
function ultracache_safe_stream_initialize_file($path, $context = '')
{
    try {
        $path = wp_normalize_path((string) $path);
        if ('' === $path || !ultracache_is_allowed_writable_path($path, $context)) {
            return false;
        }
        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) { return ultracache_filesystem_failure('stream initialize failed', array('path' => $path, 'context' => (string) $context, 'reason' => 'wp-filesystem-unavailable')); }
        $dir = dirname($path);
        if (!$filesystem->is_dir(ultracache_filesystem_provider_path($filesystem, $dir)) && !ultracache_safe_mkdir($dir, 0755, true, $context)) {
            return false;
        }
        $stream_path = ultracache_filesystem_stream_path($filesystem, $path);
        if (null === $stream_path) {
            try { $result = $filesystem->put_contents(ultracache_filesystem_provider_path($filesystem, $path), '', FS_CHMOD_FILE); }
            catch (\Throwable $error) { return ultracache_filesystem_failure('stream initialize failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $error->getMessage())); }
            clearstatcache();
            return $result ? true : ultracache_filesystem_failure('stream initialize failed', array('path' => $path, 'context' => (string) $context));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Guarded native or selected-provider stream.
        $handle = ultracache_filesystem_open_stream($stream_path, 'w+b', $native_error);
        if (!is_resource($handle)) {
            return ultracache_filesystem_failure('stream initialize open failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $native_error));
        }
        // Truncate when opening: SFTP streams support write mode without ftruncate().
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the guarded native stream opened above.
        fclose($handle);
        clearstatcache();
        return true;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('stream initialize failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

/**
 * Write a byte range to a path that passed UltraCache's writable-path guard.
 *
 * @param string $path    Target path.
 * @param int    $offset  Byte offset.
 * @param string $data    Bytes to write.
 * @param string $context Diagnostic context.
 * @return int|false
 */
function ultracache_safe_stream_write_chunk($path, $offset, $data, $context = '')
{
    try {
        $path = wp_normalize_path((string) $path);
        $offset = max(0, (int) $offset);
        $data = (string) $data;
        if ('' === $path || !ultracache_is_allowed_writable_path($path, $context)) {
            return false;
        }
        $filesystem = ultracache_get_wp_filesystem();
        if (!$filesystem) { return ultracache_filesystem_failure('stream write failed', array('path' => $path, 'context' => (string) $context, 'reason' => 'wp-filesystem-unavailable')); }
        $stream_path = ultracache_filesystem_stream_path($filesystem, $path);
        if (null === $stream_path) {
            // A whole-object provider needs read/modify/write for an offset update.
            // Reuse existing shared coordination so disjoint writers keep each other's bytes.
            return ultracache_filesystem_exclusive_write($path, $context, static function () use ($filesystem, $path, $offset, $data, $context) {
                $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
                $contents = $filesystem->exists($provider_path) ? $filesystem->get_contents($provider_path) : '';
                if (!is_string($contents)) { return ultracache_filesystem_failure('stream write source read failed', array('path' => $path, 'offset' => $offset, 'context' => (string) $context)); }
                if ('' !== $data) {
                    $contents = str_pad($contents, max(strlen($contents), $offset), "\0");
                    $contents = substr_replace($contents, $data, $offset, strlen($data));
                }
                $result = $filesystem->put_contents($provider_path, $contents, FS_CHMOD_FILE);
                clearstatcache();
                return $result ? strlen($data) : ultracache_filesystem_failure('stream write failed', array('path' => $path, 'offset' => $offset, 'context' => (string) $context));
            });
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Guarded native or selected-provider stream.
        $handle = ultracache_filesystem_open_stream($stream_path, 'c+b', $native_error);
        if (!is_resource($handle) && !($filesystem instanceof WP_Filesystem_Direct)) {
            // Some SFTP wrappers cannot create with c mode. Exclusive creation
            // preserves another writer's existing file; reopen if creation raced.
            $handle = ultracache_filesystem_open_stream($stream_path, 'x+b', $native_error);
            if (!is_resource($handle)) { $handle = ultracache_filesystem_open_stream($stream_path, 'r+b', $native_error); }
        }
        if (!is_resource($handle)) {
            return ultracache_filesystem_failure('stream write open failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $native_error));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek -- Guarded offset-based writes are unavailable through WP_Filesystem.
        if ($offset > 0 && 0 !== @fseek($handle, $offset)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the guarded native stream opened above.
            fclose($handle);
            ultracache_filesystem_failure('stream write seek failed', array('path' => $path, 'offset' => $offset, 'context' => (string) $context));
            return false;
        }
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes only to the guarded UltraCache temporary path.
            $result = fwrite($handle, substr($data, $written));
            if (false === $result || 0 === $result) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the guarded native stream opened above.
                fclose($handle);
                ultracache_filesystem_failure('stream write failed', array('path' => $path, 'offset' => $offset, 'written' => $written, 'context' => (string) $context));
                return false;
            }
            $written += $result;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush -- Flushes only the guarded UltraCache temporary stream.
        $flushed = fflush($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the guarded native stream opened above.
        fclose($handle);
        clearstatcache();
        if (!$flushed) { return ultracache_filesystem_failure('stream write flush failed', array('path' => $path, 'offset' => $offset, 'context' => (string) $context)); }
        return $written;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('stream write failed', array('path' => $path, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

function ultracache_safe_scandir($dir, $context = '')
{
    try {
        $dir = (string) $dir;
        $filesystem = ultracache_get_wp_filesystem();
        if ('' === $dir || !$filesystem) { return false; }
        $provider_dir = ultracache_filesystem_provider_path($filesystem, $dir);
        if (!$filesystem->exists($provider_dir) || !$filesystem->is_dir($provider_dir)) {
            return false;
        }

        if (get_class($filesystem) === 'WP_Filesystem_Direct') {
            // The stock Direct provider's dirlist stats every entry to build
            // metadata that this names-only API discards. Enumerate names once.
            $native_error = '';
            set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = (string) $message; return true; });
            try { $names = scandir($provider_dir, SCANDIR_SORT_NONE); }
            finally { restore_error_handler(); }
            if (!is_array($names)) {
                return ultracache_filesystem_failure('scandir failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $native_error));
            }
            // Retain the existing array-key representation of numeric names.
            $entries = array_fill_keys(array_diff($names, array('.', '..')), true);
        } else {
            // Custom, FTP and SSH providers keep their own path/IO contract.
            $entries = $filesystem->dirlist($provider_dir, true, false);
            if (!is_array($entries) && get_class($filesystem) === 'WP_Filesystem_FTPext') {
                // Core treats an empty raw LIST as a nonexistent directory,
                // assuming every server emits dot entries. Ask the native API
                // for its real result; false remains a failure, [] means empty.
                $previous = ftp_pwd($filesystem->link);
                if (is_string($previous) && ftp_chdir($filesystem->link, $provider_dir)) {
                    try { $raw = ftp_rawlist($filesystem->link, '-a', false); }
                    finally {
                        if (!ftp_chdir($filesystem->link, $previous)) {
                            ultracache_filesystem_failure('ftp directory restoration failed', array('dir' => $dir, 'context' => (string) $context));
                        }
                    }
                    if (is_array($raw) && $raw === array()) { $entries = array(); }
                }
            }
        }
        if (!is_array($entries)) {
            ultracache_filesystem_failure('scandir failed', array('dir' => $dir, 'context' => (string) $context));
            return false;
        }

        $items = array_keys($entries);
        sort($items, SORT_STRING);
        return $items;
    } catch (\Throwable $provider_error) {
        return ultracache_filesystem_failure('scandir failed', array('dir' => $dir, 'context' => (string) $context, 'native_error' => $provider_error->getMessage()));
    }
}

