<?php
/**
 * Custom-table validation and database-backed lock helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/sql-schema.php';

/** Address the existing ephemeral worker descriptor without storing a result. */
function ultracache_identified_worker_runtime_path($id)
{
    global $wpdb;
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ultracache-worker-'
        . hash('sha256', DB_NAME . '|' . $wpdb->prefix . '|' . (string) $id);
}

/** A visible held descriptor proves activity; an unavailable path proves neither outcome. */
function ultracache_observe_identified_worker_runtime($id)
{
    $file = ultracache_identified_worker_runtime_path($id);
    $native_error = '';
    set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = $message; return true; });
    try {
        clearstatcache(true, $file);
        if (!file_exists($file)) { return null; }
        $identity = lstat($file);
        if (!is_array($identity) || (0100000 !== ($identity['mode'] & 0170000))) {
            throw new RuntimeException('Identified PHP worker ownership is not an observable regular file. ' . $native_error);
        }
        return ultracache_native_worker_runtime_active(array('file' => $file, 'node' => php_uname('n'),
            'device' => (string) $identity['dev'], 'inode' => (string) $identity['ino']));
    } finally { restore_error_handler(); }
}

/** Actual PHP-request ownership, independent of a database connection's idle timeout. */
function ultracache_create_native_worker_runtime($id = '')
{
    $stream = false; $native_error = '';
    set_error_handler(static function ($severity, $message) use (&$native_error) { $native_error = $message; return true; });
    try {
        $file = '' !== (string) $id ? ultracache_identified_worker_runtime_path($id) : '';
        $stream = '' !== $file ? fopen($file, 'x+b') : tmpfile();
        if ('' !== $file && is_resource($stream)) {
            $created = fstat($stream);
            if (!is_array($created)) { throw new RuntimeException('Could not identify the created PHP worker descriptor.'); }
            // The same empty ownership resource is ephemeral, as tmpfile was.
            // Never delete a path replaced with another inode by another owner.
            register_shutdown_function(static function () use ($file, $created) {
                set_error_handler(static function () { return true; });
                try {
                    clearstatcache(true, $file);
                    $current = lstat($file);
                    if (is_array($current) && (string) $current['dev'] === (string) $created['dev']
                        && (string) $current['ino'] === (string) $created['ino']
                        && 0100000 === ($current['mode'] & 0170000)) { unlink($file); }
                } finally { restore_error_handler(); }
            });
            if (!chmod($file, 0600)) { throw new RuntimeException('Could not protect PHP worker ownership: ' . $native_error); }
        }
        if (!is_resource($stream) || !flock($stream, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Could not create PHP worker ownership: ' . ($native_error ?: 'Native temporary file/lock creation failed.'));
        }
        $metadata = stream_get_meta_data($stream);
        try { $identity = fstat($stream); }
        catch (Throwable $ignored) { $identity = false; }
        $owner = array('file' => $metadata['uri'], 'node' => php_uname('n'));
        if (is_array($identity)) {
            $owner['device'] = (string) $identity['dev'];
            $owner['inode'] = (string) $identity['ino'];
        }
        $kernel = ultracache_native_worker_linux_context();
        if ($kernel) { $owner['kernel'] = $kernel; $owner['pid'] = getmypid(); }
        return array('stream' => $stream, 'metadata' => $owner);
    } catch (Throwable $error) {
        if (is_resource($stream)) { fclose($stream); }
        throw $error;
    } finally { restore_error_handler(); }
}

/** Optional kernel identity; ordinary visible-file ownership needs no proc access. */
function ultracache_native_worker_linux_context()
{
    if ('Linux' !== PHP_OS_FAMILY) { return array(); }
    set_error_handler(static function () { return true; });
    try {
        $boot = file_get_contents('/proc/sys/kernel/random/boot_id');
        $namespace = stat('/proc/self/ns/pid');
        $proc = stat('/proc/locks');
        if (!is_string($boot) || '' === trim($boot) || !is_array($namespace) || !is_array($proc)) { return array(); }
        return array('boot' => trim($boot), 'pidNamespace' => 'pid:[' . $namespace['ino'] . ']', 'procDevice' => (string) $proc['dev']);
    } catch (Throwable $ignored) {
        // Missing optional host APIs must not cancel the actual owned flock.
        return array();
    } finally { restore_error_handler(); }
}

/** Observe the actual held inode even when PrivateTmp hides its pathname. */
function ultracache_native_worker_kernel_lock_active(array $runtime)
{
    $kernel = ultracache_native_worker_linux_context();
    $stored = isset($runtime['kernel']) && is_array($runtime['kernel']) ? $runtime['kernel'] : array();
    if (!$kernel || $kernel['boot'] !== ($stored['boot'] ?? '')
        || $kernel['pidNamespace'] !== ($stored['pidNamespace'] ?? '')
        || $kernel['procDevice'] !== ($stored['procDevice'] ?? '') || empty($runtime['pid'])
        || !isset($runtime['device'], $runtime['inode'])) { return null; }
    $stream = ultracache_filesystem_open_stream('/proc/locks', 'rb', $native_error);
    if (!is_resource($stream)) { throw new RuntimeException('Could not inspect PHP worker kernel lock: ' . $native_error); }
    $read_error = '';
    set_error_handler(static function ($severity, $message) use (&$read_error) { $read_error = $message; return true; });
    try {
        while (false !== ($line = fgets($stream))) {
            // Linux proc_locks(5): skip waiters; match held whole-file locks by
            // actual owner, device and inode, not a path in this mount namespace.
            if (!preg_match('/^\d+:\s+(?:FLOCK|POSIX)\s+ADVISORY\s+WRITE\s+(\d+)\s+([0-9a-f]+):([0-9a-f]+):(\d+)\s+0\s+EOF\s*$/i', $line, $match)
                || (int) $match[1] !== (int) $runtime['pid'] || $match[4] !== (string) $runtime['inode']) { continue; }
            $major = (int) hexdec($match[2]); $minor = (int) hexdec($match[3]);
            $device = (($major & 0xfff) << 8) | ($minor & 0xff) | (($minor & ~0xff) << 12) | (($major & ~0xfff) << 32);
            if ((string) $device === (string) $runtime['device']) { return true; }
        }
        if ('' !== $read_error || !feof($stream)) { throw new RuntimeException('Could not read PHP worker kernel locks: ' . $read_error); }
        return false;
    } finally { restore_error_handler(); fclose($stream); }
}

/** Probe an internally generated PHP worker descriptor; never a user-supplied path. */
function ultracache_native_worker_runtime_active(array $runtime)
{
    if (($runtime['node'] ?? '') !== php_uname('n')) { return null; }
    $file = (string) ($runtime['file'] ?? '');
    if ('' === $file) { return null; }
    clearstatcache(true, $file);
    if (!file_exists($file)) {
        $active = ultracache_native_worker_kernel_lock_active($runtime);
        if (null !== $active) { return $active; }
        // A missing path in another mount context does not prove termination.
        // Old payloads retain their existing same-node behavior until replaced.
        return 'Linux' === PHP_OS_FAMILY && isset($runtime['device']) ? null : false;
    }
    $stream = ultracache_filesystem_open_stream($file, 'r+b', $native_error);
    // Observation never writes. Retain write-capable flock semantics where
    // available, but allow an existing readable descriptor to be inspected.
    if (!is_resource($stream)) { $stream = ultracache_filesystem_open_stream($file, 'rb', $native_error); }
    if (!is_resource($stream)) { throw new RuntimeException('Could not read PHP worker ownership: ' . $file . ' ' . $native_error); }
    try {
        try { $identity = fstat($stream); }
        catch (Throwable $ignored) { $identity = false; }
        if (is_array($identity) && isset($runtime['device'], $runtime['inode'])
            && ((string) $identity['dev'] !== (string) $runtime['device'] || (string) $identity['ino'] !== (string) $runtime['inode'])) {
            return ultracache_native_worker_kernel_lock_active($runtime);
        }
        $blocked = 0;
        if (flock($stream, LOCK_EX | LOCK_NB, $blocked)) { flock($stream, LOCK_UN); return false; }
        if ($blocked) { return true; }
        throw new RuntimeException('Could not inspect PHP worker ownership: ' . $file);
    } finally { fclose($stream); }
}

function ultracache_get_allowed_custom_table_basenames()
{
    return array(
        'ultracache_media_queue',
        'ultracache_media_queue_units',
        'ultracache_media_page_refs',
        'ultracache_media_replacement_items',
        'ultracache_media_replacement_attachment_plans',
        'ultracache_media_replacement_refs',
        'ultracache_media_replacement_ref_index',
        'ultracache_media_replacement_file_refs',
        'ultracache_media_replacement_theme_css_files',
        'ultracache_media_replacement_workflow_state',
        'ultracache_action_jobs',
        'ultracache_js_diagnostic_jobs',
        'ultracache_cron_warm_queue',
        'ultracache_analytics',
        'ultracache_object_recovery',
        'ultracache_errors',
        'ultracache_cache_asset_refs',
        'ultracache_processing_results',
        'ultracache_css_rewrite_map',
        'ultracache_css_builds',
        'ultracache_css_nodes',
        'ultracache_css_parts',
        'ultracache_css_sources',
        'ultracache_css_observations',
        'ultracache_collector_contexts',
        'ultracache_collector_registries',
        'ultracache_collector_assets',
        'ultracache_collector_members',
        'ultracache_collector_captures',
        'ultracache_collector_plans',
        'ultracache_collector_jobs',
        'ultracache_collector_session_observations',
        // Session-only retention sets; CREATE/DROP TEMPORARY TABLE exclusively.
        'ultracache_collector_reachable',
        'ultracache_collector_frontier',
        'ultracache_processing_dependencies',
        'ultracache_processing_assets',
        'ultracache_css_assets',
        'ultracache_lcp_observations',
        'ultracache_html_routes',
        'ultracache_locks',
        'ultracache_storage_lifecycle',
    );
}

function ultracache_is_allowed_custom_table_name($table)
{
    global $wpdb;

    $table = (string) $table;
    if ('' === $table || !($wpdb instanceof wpdb)) {
        return false;
    }

    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }

    $allowed = array();
    foreach (ultracache_get_allowed_custom_table_basenames() as $basename) {
        $allowed[(string) $wpdb->prefix . $basename] = true;
    }

    return isset($allowed[$table]);
}

function ultracache_validate_custom_table_name($table, $context = '')
{
    $table = (string) $table;
    if (ultracache_is_allowed_custom_table_name($table)) {
        return $table;
    }

    ultracache_debug_log('blocked invalid UltraCache custom table identifier', array('table' => $table, 'context' => (string) $context));
    return '';
}

/**
 * Return the validated UltraCache lock table name.
 *
 * @return string
 */
function ultracache_get_locks_table_name()
{
    global $wpdb;

    if (!($wpdb instanceof wpdb)) {
        return '';
    }

    return ultracache_validate_custom_table_name(
        (string) $wpdb->prefix . 'ultracache_locks',
        'locks'
    );
}

/**
 * Return the schema version used by the UltraCache lock table.
 *
 * @return string
 */
function ultracache_get_locks_db_version()
{
    return '4';
}

/**
 * Return the option key storing the UltraCache lock-table schema version.
 *
 * @return string
 */
function ultracache_get_locks_db_version_option_key()
{
    return 'ultracache_locks_db_version';
}

/**
 * Return the bootstrap option used to serialize lock-table schema changes.
 *
 * The lock table cannot coordinate its own upgrade until the current schema is
 * ready, so this one narrow option lock protects dbDelta across concurrent
 * activation/frontend requests.
 *
 * @return string
 */
function ultracache_get_locks_schema_install_lock_option_key()
{
    return 'ultracache_locks_schema_install_lock';
}

/**
 * Verify the current lock/state table columns and indexes without mutating it.
 *
 * @param string $table Validated table name.
 * @return bool
 */
function ultracache_locks_table_schema_ready($table, $removed = false)
{
    static $ready_tables = array();

    global $wpdb;

    $table = (string) $table;
    if ($removed) { unset($ready_tables[$table]); return false; }
    if ('' === $table || !($wpdb instanceof wpdb)) {
        return false;
    }

    if (!empty($ready_tables[$table])) {
        return true;
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only verification of one validated UltraCache-owned schema.
    $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table), 0);
    if (!is_array($columns)) {
        return false;
    }

    $required_columns = array(
        'lock_name',
        'record_kind',
        'token',
        'payload',
        'candidate_payload',
        'work_scope',
        'work_runtime',
        'work_execution',
        'revision',
        'acquired_at',
        'updated_at',
        'expires_at',
    );
    if (!empty(array_diff($required_columns, array_map('strval', $columns)))) {
        return false;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify this owned evidence column as part of the existing schema lifecycle.
    $candidate_column = $wpdb->get_row($wpdb->prepare('SHOW FULL COLUMNS FROM %i WHERE Field=%s',
        $table, 'candidate_payload'), ARRAY_A);
    if (!is_array($candidate_column) || 'longtext' !== strtolower((string) ($candidate_column['Type'] ?? ''))
        || 'utf8mb4_unicode_520_ci' !== ($candidate_column['Collation'] ?? null)) {
        return false;
    }
    foreach (array('work_scope', 'work_runtime', 'work_execution') as $field) {
        $column = $wpdb->get_row($wpdb->prepare('SHOW FULL COLUMNS FROM %i WHERE Field=%s', $table, $field), ARRAY_A);
        if (!is_array($column) || 'varchar(64)' !== strtolower((string) ($column['Type'] ?? ''))
            || 'YES' !== ($column['Null'] ?? null) || 'utf8mb4_unicode_520_ci' !== ($column['Collation'] ?? null)) { return false; }
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only verification of required indexes on one validated UltraCache-owned schema.
    $index_rows = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
    if (!is_array($index_rows)) {
        return false;
    }

    $indexes = array();
    foreach ($index_rows as $row) {
        $key_name = (string) ($row['Key_name'] ?? '');
        $column_name = (string) ($row['Column_name'] ?? '');
        $sequence = max(1, (int) ($row['Seq_in_index'] ?? 1));
        if ('' === $key_name || '' === $column_name) {
            continue;
        }
        $indexes[$key_name][$sequence] = $column_name;
    }
    foreach ($indexes as $key_name => $columns_by_sequence) {
        ksort($columns_by_sequence, SORT_NUMERIC);
        $indexes[$key_name] = array_values($columns_by_sequence);
    }

    $ready = isset($indexes['PRIMARY'], $indexes['expires_at'], $indexes['type_expires'],
        $indexes['work_scope'], $indexes['work_runtime'], $indexes['work_execution'])
        && array('lock_name') === $indexes['PRIMARY']
        && array('expires_at') === $indexes['expires_at']
        && array('record_kind', 'expires_at') === $indexes['type_expires']
        && array('record_kind', 'work_scope', 'expires_at') === $indexes['work_scope']
        && array('record_kind', 'work_runtime', 'expires_at') === $indexes['work_runtime']
        && array('record_kind', 'work_execution', 'expires_at') === $indexes['work_execution'];

    if ($ready) {
        $ready_tables[$table] = true;
    }

    return $ready;
}

/** Invalidate WordPress option caches after an authoritative coordination write. */
function ultracache_invalidate_coordination_option_cache($option_key)
{
    foreach (array((string) $option_key, 'alloptions', 'notoptions') as $key) {
        wp_cache_delete($key, 'options');
    }
}

/** Acquire/replace only the exact observed pre-schema lock through atomic SQL. */
function ultracache_acquire_locks_schema_install_lock($token, $ttl = 30, array $native_runtime = array())
{
    global $wpdb;
    $token = sanitize_text_field((string) $token);
    $ttl = max(5, min(120, absint($ttl)));
    if ('' === $token || !($wpdb instanceof wpdb)) { return false; }
    $option_key = ultracache_get_locks_schema_install_lock_option_key();
    $now = time();
    $payload = array('token' => $token, 'expiresAt' => $now + $ttl);
    if ($native_runtime) { $payload['nativeRuntime'] = $native_runtime; }
    $encoded = maybe_serialize($payload);
    // add_option uses an upsert on collision; use a genuinely exclusive insert.
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        $wpdb->options, $option_key, $encoded
    ));
    if (1 === (int) $inserted) {
        ultracache_invalidate_coordination_option_cache($option_key);
        return true;
    }
    if (false === $inserted) { return false; }
    $observed = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $option_key));
    if (!is_string($observed)) { return false; }
    $existing = maybe_unserialize($observed);
    if (is_array($existing) && max(0, (int) ($existing['expiresAt'] ?? 0)) > $now) { return false; }
    // A slow installer is still the owner after its bookkeeping lease expires.
    // Reuse actual request ownership; legacy/other-node leases retain their
    // existing expiry semantics when that activity cannot be established.
    if (is_array($existing) && !empty($existing['nativeRuntime'])
        && true === ultracache_native_worker_runtime_active($existing['nativeRuntime'])) { return false; }
    // Compare the complete observed value at the write boundary. Never delete
    // a row that could have become another installer's lock since the read.
    $updated = $wpdb->query($wpdb->prepare(
        'UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s',
        $wpdb->options, $encoded, $option_key, $observed
    ));
    if (1 === (int) $updated) { ultracache_invalidate_coordination_option_cache($option_key); return true; }
    return false;
}

/** Release only the exact schema-lock incarnation observed for this owner. */
function ultracache_release_locks_schema_install_lock($token)
{
    global $wpdb;
    $token = sanitize_text_field((string) $token);
    if ('' === $token || !($wpdb instanceof wpdb)) { return false; }
    $option_key = ultracache_get_locks_schema_install_lock_option_key();
    $observed = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $option_key));
    if (!is_string($observed)) { return false; }
    $existing = maybe_unserialize($observed);
    if (!is_array($existing) || !hash_equals((string) ($existing['token'] ?? ''), $token)) { return false; }
    $deleted = $wpdb->query($wpdb->prepare(
        'DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s',
        $wpdb->options, $option_key, $observed
    ));
    if (1 === (int) $deleted) { ultracache_invalidate_coordination_option_cache($option_key); return true; }
    return false;
}

/**
 * Check whether the shared lock/state table is readable without creating or
 * upgrading schema. Status surfaces use this path so reads cannot invoke
 * dbDelta or update the stored schema version.
 *
 * @return bool
 */
function ultracache_locks_table_read_ready($removed = false)
{
    static $ready = null;
    if ($removed) { $ready = false; return false; }

    if (true === $ready) {
        return true;
    }

    global $wpdb;

    if (!($wpdb instanceof wpdb)) {
        $ready = false;
        return false;
    }

    // Runtime reads trust UltraCache's stored schema version. Structural
    // verification belongs to activation/version-mismatch repair, not lock reads.
    $ready = ultracache_get_locks_db_version() === (string) get_option(ultracache_get_locks_db_version_option_key(), '');
    return $ready;
}

/**
 * Ensure the shared UltraCache lock table exists.
 *
 * Schema installation is serialized before dbDelta because this table is the
 * prerequisite for all later UltraCache coordination locks. Concurrent plugin
 * activation/frontend requests must never race separate ALTER statements.
 *
 * @return bool
 */
function ultracache_ensure_locks_table($force_schema_verify = false, $removed = false)
{
    static $ready = array();
    static $schema_verified = array();
    $force_schema_verify = (bool) $force_schema_verify;

    global $wpdb;
    if (!($wpdb instanceof wpdb)) {
        return false;
    }

    $table = ultracache_get_locks_table_name();
    if ('' === $table) {
        return false;
    }

    if ($removed) {
        unset($ready[$table], $schema_verified[$table]);
        ultracache_locks_table_schema_ready($table, true);
        ultracache_locks_table_read_ready(true);
        return false;
    }

    if (!empty($ready[$table]) && (!$force_schema_verify || !empty($schema_verified[$table]))) {
        return true;
    }

    if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
        return false;
    }

    $expected_version = ultracache_get_locks_db_version();
    $stored_version = (string) get_option(ultracache_get_locks_db_version_option_key(), '');

    if (!$force_schema_verify && $expected_version === $stored_version) {
        $ready[$table] = true;
        return true;
    }

    // A retained callback must not reinstall the removed coordination schema.
    // Keep the normal current-version fast path free of another SQL query.
    if (defined('ULTRACACHE_STORAGE_INCARNATION') && false===Ultra_Cache_Storage_Lifecycle::request_write_is_current()) { return false; }
    // Forced lifecycle verification or a schema-version mismatch may introspect.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One schema-existence check for the validated UltraCache-owned lock table.
    $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ((string) $existing === $table && ultracache_locks_table_schema_ready($table)) {
        if ($expected_version !== $stored_version) {
            update_option(ultracache_get_locks_db_version_option_key(), $expected_version, false);
        }
        $ready[$table] = true;
        $schema_verified[$table] = true;
        return true;
    }

    $schema_token = 'locks-schema-' . gmdate('YmdHis') . '-' . wp_generate_password(20, false, false);
    $schema_runtime = ultracache_create_native_worker_runtime();
    if (!ultracache_acquire_locks_schema_install_lock($schema_token, 30, $schema_runtime['metadata'])) {
        fclose($schema_runtime['stream']);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            usleep(100000);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Waits for the single concurrent schema owner and verifies its result without issuing DDL.
            $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ((string) $existing === $table && ultracache_locks_table_schema_ready($table)) {
                update_option(ultracache_get_locks_db_version_option_key(), $expected_version, false);
                $ready[$table] = true;
                $schema_verified[$table] = true;
                return true;
            }
        }
        return false;
    }

    try {
        $stored_version = (string) get_option(ultracache_get_locks_db_version_option_key(), '');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Rechecks schema after acquiring the sole bootstrap installer lock.
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ((string) $existing === $table && ultracache_locks_table_schema_ready($table)) {
            if ($expected_version !== $stored_version) {
                update_option(ultracache_get_locks_db_version_option_key(), $expected_version, false);
            }
            $ready[$table] = true;
            $schema_verified[$table] = true;
            return true;
        }

        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
            return false;
        }

        $charset_collate = ultracache_sql_charset_collate();
        $sql = "CREATE TABLE {$table} (
            lock_name varchar(191) NOT NULL,
            record_kind varchar(16) NOT NULL DEFAULT 'lock',
            token varchar(191) NOT NULL,
            payload longtext NOT NULL,
            candidate_payload longtext NULL,
            work_scope varchar(64) NULL,
            work_runtime varchar(64) NULL,
            work_execution varchar(64) NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 0,
            acquired_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (lock_name),
            KEY expires_at (expires_at),
            KEY type_expires (record_kind, expires_at),
            KEY work_scope (record_kind, work_scope, expires_at),
            KEY work_runtime (record_kind, work_runtime, expires_at),
            KEY work_execution (record_kind, work_execution, expires_at)
        ) {$charset_collate};";

        dbDelta($sql);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Immediate schema verification after the serialized dbDelta operation.
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ((string) $existing !== $table || !ultracache_locks_table_schema_ready($table)) {
            return false;
        }

        update_option(ultracache_get_locks_db_version_option_key(), $expected_version, false);
        $ready[$table] = true;
        $schema_verified[$table] = true;
        return true;
    } finally {
        ultracache_release_locks_schema_install_lock($schema_token);
        fclose($schema_runtime['stream']);
    }
}

/**
 * Delete UltraCache coordination rows by a validated logical prefix.
 *
 * This helper is reserved for explicit lifecycle resets. It never accepts an
 * arbitrary record type and cannot remove records outside the UltraCache name
 * namespace.
 *
 * @param string $record_type Lock or state.
 * @param string $prefix      Valid UltraCache logical-name prefix.
 * @return int|false
 */
function ultracache_delete_coordination_records_by_prefix($record_type, $prefix)
{
    global $wpdb;

    $record_type = sanitize_key((string) $record_type);
    $prefix = trim((string) $prefix);
    if (
        !in_array($record_type, array('lock', 'state'), true)
        || '' === $prefix
        || strlen($prefix) > 191
        || 1 !== preg_match('/^ultracache_[A-Za-z0-9_.:-]+$/', $prefix)
        || !($wpdb instanceof wpdb)
    ) {
        return false;
    }
    // Teardown must use existing storage without creating/upgrading its table.
    $table = ultracache_get_locks_table_name();
    if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
        // A prior selected DROP invalidates request-local schema caches. Inspect
        // the actual resource here; a removed table is an already-empty target.
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ('' !== (string) $wpdb->last_error) { return false; }
        if ($existing !== $table) { return 0; }
    } elseif (!ultracache_ensure_locks_table()) { return false; }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit lifecycle reset deletes only UltraCache-owned coordination rows under one validated prefix.
    $deleted = $wpdb->query(
        $wpdb->prepare(
            'DELETE FROM %i WHERE record_kind = %s AND lock_name LIKE %s',
            $table,
            $record_type,
            $wpdb->esc_like($prefix) . '%'
        )
    );

    return false === $deleted ? false : max(0, (int) $deleted);
}

/**
 * Normalize and validate a logical UltraCache lock name.
 *
 * @param string $lock_name Lock name.
 * @return string
 */
function ultracache_normalize_lock_name($lock_name)
{
    $lock_name = trim((string) $lock_name);
    if (
        '' === $lock_name
        || strlen($lock_name) > 191
        || 1 !== preg_match('/^ultracache_[A-Za-z0-9_.:-]+$/', $lock_name)
    ) {
        return '';
    }

    return $lock_name;
}

/**
 * Normalize a lock-owner token for storage.
 *
 * @param string $token Lock token.
 * @return string
 */
function ultracache_normalize_lock_token($token)
{
    $token = trim((string) $token);
    if ('' === $token) {
        return '';
    }

    return strlen($token) > 191 ? hash('sha256', $token) : $token;
}

/**
 * Encode lock metadata without allowing serialization failures to break locking.
 *
 * @param array $payload Lock metadata.
 * @return string
 */
function ultracache_encode_lock_payload(array $payload)
{
    $encoded = wp_json_encode($payload);
    return is_string($encoded) ? $encoded : '{}';
}

/**
 * Acquire a shared database lock or atomically take over an expired lock.
 *
 * @param string $lock_name Lock name.
 * @param string $token     Unique owner token.
 * @param int    $ttl       Lock lifetime in seconds.
 * @param array  $payload   Optional lock metadata.
 * @return bool
 */
function ultracache_acquire_lock($lock_name, $token, $ttl, array $payload = array())
{
    global $wpdb;

    $lock_name = ultracache_normalize_lock_name($lock_name);
    $token = ultracache_normalize_lock_token($token);
    $ttl = max(1, (int) $ttl);
    $native_owner = !empty($payload['nativeRuntime']);

    if ('' === $lock_name || '' === $token || !($wpdb instanceof wpdb)) {
        return false;
    }
    if (!ultracache_ensure_locks_table()) {
        if ($native_owner) { throw new RuntimeException('Could not acquire PHP worker lock storage: ' . $lock_name . '. ' . $wpdb->last_error); }
        return false;
    }

    $table = ultracache_get_locks_table_name();
    $now = time();
    $expires_at = $now + $ttl;
    $encoded_payload = ultracache_encode_lock_payload($payload);

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is the atomic acquisition primitive for the UltraCache-owned lock table.
    $inserted = $wpdb->query(
        $wpdb->prepare(
            "INSERT IGNORE INTO %i (lock_name, record_kind, token, payload, revision, acquired_at, updated_at, expires_at) VALUES (%s, 'lock', %s, %s, 0, %d, %d, %d)",
            $table,
            $lock_name,
            $token,
            $encoded_payload,
            $now,
            $now,
            $expires_at
        )
    );

    if (1 === (int) $inserted) {
        return true;
    }
    if (false === $inserted && $native_owner) {
        throw new RuntimeException('Could not acquire PHP worker lock: ' . $lock_name . '. ' . $wpdb->last_error);
    }

    $current = ultracache_get_lock($lock_name, $native_owner);
    if (!empty($current['payload']['nativeRuntime'])) {
        // A running PHP request does not end when its bookkeeping TTL elapses.
        // Conversely, an ended native owner need not occupy the resource until
        // that timer expires. Claim only the exact descriptor we inspected.
        $active = ultracache_native_worker_runtime_active($current['payload']['nativeRuntime']);
        if (true === $active) { return false; }
        if (false === $active) { $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET token=%s, payload=%s, acquired_at=%d, updated_at=%d, expires_at=%d WHERE lock_name=%s AND record_kind='lock' AND token=%s AND BINARY payload=BINARY %s AND expires_at=%d",
            $table, $token, $encoded_payload, $now, $now, $expires_at, $lock_name,
            $current['token'], ultracache_encode_lock_payload($current['payload']), $current['expiresAt']
        ));
            if (false === $updated && $native_owner) {
                throw new RuntimeException('Could not claim ended PHP worker lock: ' . $lock_name . '. ' . $wpdb->last_error);
            }
            return 1 === (int) $updated;
        }
        // A descriptor on another node does not prove that worker ended.
        // Preserve the existing cross-node lease semantics rather than adding
        // a permanent admission veto. Cross-node native ownership is separate.
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional UPDATE atomically transfers only an expired UltraCache lock.
    $updated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE %i SET token = %s, payload = %s, acquired_at = %d, updated_at = %d, expires_at = %d WHERE lock_name = %s AND record_kind = 'lock' AND expires_at <= %d",
            $table,
            $token,
            $encoded_payload,
            $now,
            $now,
            $expires_at,
            $lock_name,
            $now
        )
    );

    if (false === $updated && $native_owner) {
        throw new RuntimeException('Could not claim PHP worker lock: ' . $lock_name . '. ' . $wpdb->last_error);
    }
    return 1 === (int) $updated;
}

/**
 * Read the current database lock record.
 *
 * @param string $lock_name      Lock name.
 * @param bool   $throw_on_error Distinguish failed storage reads from an absent owner.
 * @return array
 */
function ultracache_get_lock($lock_name, $throw_on_error = false)
{
    global $wpdb;

    $lock_name = ultracache_normalize_lock_name($lock_name);
    if ('' === $lock_name || !($wpdb instanceof wpdb)) {
        return array();
    }
    if (!ultracache_ensure_locks_table()) {
        if ($throw_on_error) { throw new RuntimeException('Could not read lock storage: ' . $lock_name . '. ' . $wpdb->last_error); }
        return array();
    }

    $table = ultracache_get_locks_table_name();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock ownership must be read directly from the authoritative UltraCache lock table.
    $row = $wpdb->get_row(
        $wpdb->prepare("SELECT token, payload, acquired_at, updated_at, expires_at FROM %i WHERE lock_name = %s AND record_kind = 'lock' LIMIT 1", $table, $lock_name),
        ARRAY_A
    );
    if ($throw_on_error && '' !== $wpdb->last_error) {
        throw new RuntimeException('Could not read lock: ' . $lock_name . '. ' . $wpdb->last_error);
    }

    if (!is_array($row) || empty($row['token'])) {
        return array();
    }

    $payload = json_decode((string) ($row['payload'] ?? ''), true);
    return array(
        'name'       => $lock_name,
        'token'      => (string) $row['token'],
        'payload'    => is_array($payload) ? $payload : array(),
        'acquiredAt' => max(0, (int) ($row['acquired_at'] ?? 0)),
        'updatedAt'  => max(0, (int) ($row['updated_at'] ?? 0)),
        'expiresAt'  => max(0, (int) ($row['expires_at'] ?? 0)),
        'expired'    => (int) ($row['expires_at'] ?? 0) <= time(),
    );
}

/**
 * Read one lock record without creating or upgrading lock storage.
 *
 * @param string $lock_name Lock name.
 * @return array
 */
function ultracache_get_lock_read_only($lock_name)
{
    global $wpdb;

    $lock_name = ultracache_normalize_lock_name($lock_name);
    if ('' === $lock_name || !($wpdb instanceof wpdb) || !ultracache_locks_table_read_ready()) {
        return array();
    }

    $table = ultracache_get_locks_table_name();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only status lookup from the authoritative UltraCache lock table.
    $row = $wpdb->get_row(
        $wpdb->prepare("SELECT token, payload, acquired_at, updated_at, expires_at FROM %i WHERE lock_name = %s AND record_kind = 'lock' LIMIT 1", $table, $lock_name),
        ARRAY_A
    );

    if (!is_array($row) || empty($row['token'])) {
        return array();
    }

    $payload = json_decode((string) ($row['payload'] ?? ''), true);
    return array(
        'name'       => $lock_name,
        'token'      => (string) $row['token'],
        'payload'    => is_array($payload) ? $payload : array(),
        'acquiredAt' => max(0, (int) ($row['acquired_at'] ?? 0)),
        'updatedAt'  => max(0, (int) ($row['updated_at'] ?? 0)),
        'expiresAt'  => max(0, (int) ($row['expires_at'] ?? 0)),
        'expired'    => (int) ($row['expires_at'] ?? 0) <= time(),
    );
}

/**
 * Renew a lock only when the supplied token still owns it.
 *
 * @param string     $lock_name Lock name.
 * @param string     $token     Owner token.
 * @param int        $ttl       New lifetime in seconds.
 * @param array|null $payload   Optional replacement metadata.
 * @return bool
 */
function ultracache_renew_lock($lock_name, $token, $ttl, $payload = null)
{
    global $wpdb;

    $lock_name = ultracache_normalize_lock_name($lock_name);
    $token = ultracache_normalize_lock_token($token);
    $ttl = max(1, (int) $ttl);

    if ('' === $lock_name || '' === $token || !($wpdb instanceof wpdb) || !ultracache_ensure_locks_table()) {
        return false;
    }

    $table = ultracache_get_locks_table_name();
    $expires_at = time() + $ttl;

    if (is_array($payload)) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-guarded renewal updates only the caller-owned UltraCache lock.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET payload = %s, updated_at = %d, expires_at = %d, revision = revision + 1 WHERE lock_name = %s AND record_kind = 'lock' AND token = %s",
                $table,
                ultracache_encode_lock_payload($payload),
                time(),
                $expires_at,
                $lock_name,
                $token
            )
        );
    } else {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-guarded renewal updates only the caller-owned UltraCache lock.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET updated_at = %d, expires_at = %d, revision = revision + 1 WHERE lock_name = %s AND record_kind = 'lock' AND token = %s",
                $table,
                time(),
                $expires_at,
                $lock_name,
                $token
            )
        );
    }

    // Increment the existing revision so an owned same-second renewal has a
    // real receipt even when its timestamps/payload already match. A failed
    // UPDATE is never turned into success by reading an older valid lease.
    return 1 === (int) $updated;
}

/** Renew selected payload fields; retain IO errors separately from a changed owner. */
function ultracache_mutate_lock_payload($lock_name, $token, $ttl, callable $mutate)
{
    global $wpdb;
    $lock_name = ultracache_normalize_lock_name($lock_name);
    $token = ultracache_normalize_lock_token($token);
    if ('' === $lock_name || '' === $token || !($wpdb instanceof wpdb)) { return false; }
    if (!ultracache_ensure_locks_table()) {
        throw new RuntimeException('Could not update lock storage: ' . $lock_name . '. ' . $wpdb->last_error);
    }
    while (true) {
        $current = ultracache_get_lock($lock_name, true);
        if (empty($current['token']) || !hash_equals($current['token'], $token)) { return false; }
        $payload = ultracache_encode_lock_payload($mutate($current['payload']));
        $previous = ultracache_encode_lock_payload($current['payload']);
        $now = time(); $expires_at = $now + max(1, (int) $ttl);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET payload=%s, updated_at=%d, expires_at=%d WHERE lock_name=%s AND record_kind='lock' AND token=%s AND BINARY payload=BINARY %s AND updated_at=%d AND expires_at=%d",
            ultracache_get_locks_table_name(), $payload, $now, $expires_at, $lock_name,
            $token, $previous, $current['updatedAt'], $current['expiresAt']
        ));
        if (false === $updated) {
            throw new RuntimeException('Could not update lock: ' . $lock_name . '. ' . $wpdb->last_error);
        }
        if (1 === (int) $updated) { return true; }
        if ($previous === $payload && $current['updatedAt'] === $now && $current['expiresAt'] === $expires_at) { return true; }
        // Only a concurrent payload/lease change retries this atomic update.
        // An IO error or changed owner returns immediately with its real result.
    }
}

/**
 * Delete a bounded number of expired lock rows.
 *
 * @param int $limit Maximum rows to delete.
 * @return int
 */
function ultracache_prune_expired_locks($limit = 500)
{
    global $wpdb;

    $limit = max(1, min(5000, (int) $limit));
    if (!($wpdb instanceof wpdb) || !ultracache_ensure_locks_table()) {
        return 0;
    }

    $table = ultracache_get_locks_table_name();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT lock_name, token, payload, expires_at FROM %i WHERE record_kind='lock' AND expires_at<=%d LIMIT %d",
        $table, time(), $limit
    ), ARRAY_A);
    $deleted = 0;
    foreach (is_array($rows) ? $rows : array() as $row) {
        $payload = json_decode((string) $row['payload'], true);
        if (!empty($payload['nativeRuntime'])) {
            try {
                if (false !== ultracache_native_worker_runtime_active($payload['nativeRuntime'])) { continue; }
            } catch (Throwable $error) {
                if (class_exists('Ultra_Cache_Error_History')) {
                    Ultra_Cache_Error_History::record('locks', 'owner_observation_failed', $error->getMessage(), array('stage' => 'prune'));
                }
                continue;
            }
        }
        // A renewal/replacement since the observation must survive maintenance.
        $result = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE lock_name=%s AND record_kind='lock' AND token=%s AND BINARY payload=BINARY %s AND expires_at=%d AND expires_at<=%d",
            $table, $row['lock_name'], $row['token'], $row['payload'], $row['expires_at'], time()
        ));
        if (1 === (int) $result) { $deleted++; }
    }
    return $deleted;
}

/**
 * Release a lock only when the supplied token still owns it.
 *
 * @param string $lock_name Lock name.
 * @param string $token     Owner token.
 * @return bool
 */
function ultracache_release_lock($lock_name, $token)
{
    global $wpdb;

    $lock_name = ultracache_normalize_lock_name($lock_name);
    $token = ultracache_normalize_lock_token($token);
    if ('' === $lock_name || '' === $token || !($wpdb instanceof wpdb) || !ultracache_ensure_locks_table()) {
        return false;
    }

    $table = ultracache_get_locks_table_name();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-guarded DELETE prevents one worker from releasing another worker's UltraCache lock.
    $deleted = $wpdb->query(
        $wpdb->prepare("DELETE FROM %i WHERE lock_name = %s AND record_kind = 'lock' AND token = %s", $table, $lock_name, $token)
    );

    return 1 === (int) $deleted;
}


/** Release an observed expired lock only if it is still expired at deletion. */
function ultracache_release_expired_lock($lock_name, $token)
{
    global $wpdb;
    $lock_name = ultracache_normalize_lock_name($lock_name);
    $token = ultracache_normalize_lock_token($token);
    if ('' === $lock_name || '' === $token || !($wpdb instanceof wpdb) || !ultracache_ensure_locks_table()) { return false; }
    $deleted = $wpdb->query($wpdb->prepare(
        "DELETE FROM %i WHERE lock_name=%s AND record_kind='lock' AND token=%s AND expires_at <= %d",
        ultracache_get_locks_table_name(), $lock_name, $token, time()
    ));
    return 1 === (int) $deleted;
}
