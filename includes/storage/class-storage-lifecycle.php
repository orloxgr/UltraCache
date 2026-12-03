<?php
/** One SQL storage incarnation and its resumable clean initialization. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-storage-write-authority.php';
require_once dirname(__DIR__) . '/core/lifecycle-contract.php';

final class Ultra_Cache_Storage_Lifecycle
{
    const REVISION = ULTRACACHE_SQL_STORAGE_REVISION;
    const OPTION = 'ultracache_storage_revision';
    private static $owner = '';

    public static function table()
    {
        global $wpdb;
        return ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_storage_lifecycle', 'storage_lifecycle');
    }

    /** Tiny autoloaded boot configuration, published only after SQL completion. */
    public static function current_hint()
    {
        $hint = (string) get_option(self::OPTION, '');
        return preg_match('/\A' . self::REVISION . ':([a-f0-9]{32})\z/D', $hint, $match) ? $match[1] : '';
    }

    /** Atomic SQL mutation predicate, bound to this request's completed storage. */
    public static function request_write_clause()
    {
        $incarnation = defined('ULTRACACHE_STORAGE_INCARNATION') ? (string) ULTRACACHE_STORAGE_INCARNATION : '';
        return Ultra_Cache_Storage_Write_Authority::clause(self::table(), self::REVISION, $incarnation);
    }

    /** Classify a zero-row mutation; ordinary successful writes need no extra read. */
    public static function request_write_is_current()
    {
        $incarnation = defined('ULTRACACHE_STORAGE_INCARNATION') ? (string) ULTRACACHE_STORAGE_INCARNATION : '';
        return Ultra_Cache_Storage_Write_Authority::is_current(self::table(), self::REVISION, $incarnation);
    }

    /**
     * Empty reproducible cache entities, not configuration or lifecycle records.
     * Caller owns configuration, then exclusive native cache publication.
     */
    public static function clear_cache_tables(array $tables)
    {
        global $wpdb;
        if (true !== self::request_write_is_current()) {
            return new WP_Error('ultracache_cache_purge_retired', 'Cache storage authority is unavailable or retired.');
        }
        $allowed = array('css_builds','css_nodes','css_parts','css_sources','css_observations','css_assets',
            'collector_contexts','collector_registries','collector_assets','collector_members','collector_captures',
            'collector_plans','collector_jobs','collector_session_observations',
            'processing_results','processing_dependencies','processing_assets','cache_asset_refs','css_rewrite_map');
        foreach ($tables as $table) {
            if (!in_array($table, array_map(static fn($kind) => $wpdb->prefix . 'ultracache_' . $kind, $allowed), true)) {
                return new WP_Error('ultracache_cache_purge_table', 'Invalid cache entity.');
            }
        }
        $failures = array();
        foreach ($tables as $table) {
            // Fast table clearing avoids per-row deletion of large result graphs.
            // Restricted database accounts can still use their ordinary DELETE grant.
            $suppressed = $wpdb->suppress_errors(true);
            try { $changed = $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $table)); }
            finally { $wpdb->suppress_errors($suppressed); }
            if (false === $changed) {
                $changed = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE ' . self::request_write_clause(), $table));
            }
            $error = self::mutation_failure($changed, 'ultracache_cache_purge_sql');
            if (is_wp_error($error)) { $failures[] = $error->get_error_message(); }
        }
        return $failures ? new WP_Error('ultracache_cache_purge_sql', implode('; ', $failures)) : true;
    }

    /** Keep native configuration and its SQL settings in the same reset boundary. */
    public static function with_current_configuration(callable $operation, $cleanup = false)
    {
        global $wpdb;
        // Explicit retirement already owns the outer lifecycle boundary. An
        // earlier SQL failure must still allow its independent native removals.
        if ($cleanup && (''!==self::$owner
            || (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS))) {
            return $operation();
        }
        $lock=ultracache_lifecycle_acquire_storage_lock();
        if (is_wp_error($lock)) { return $lock; }
        try {
            $current=self::request_write_is_current();
            if (true!==$current) {
                return new WP_Error(false===$current?'ultracache_storage_retired':'ultracache_storage_authority_failed',
                    false===$current?'This configuration request belongs to storage that has been reset or removed.'
                        :'Storage authority could not be read. '.(string)$wpdb->last_error);
            }
            return $operation();
        } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    }

    /** A revoked request cancels normally; real SQL failures keep their native cause. */
    public static function mutation_failure($changed, $code)
    {
        global $wpdb;
        $cause=(string)$wpdb->last_error;
        if ((false===$changed || 0===$changed) && false===self::request_write_is_current()) {
            return new WP_Error('ultracache_storage_retired','This request belongs to storage that has been reset or removed.');
        }
        if (false===$changed) { $wpdb->last_error=$cause;return new WP_Error($code,$cause); }
        return null;
    }

    /** Insert one existing batch with its generation predicate inside the statement. */
    public static function insert_current_rows($table, array $rows, $duplicate, $code)
    {
        global $wpdb;
        if (!$rows) { return 0; }
        $columns=array_keys($rows[0]);$values=array($table);$selects=array();
        foreach ($rows as $position=>$row) {
            $fields=array();
            foreach ($columns as $column_position=>$column) {
                $fields[]='%s'.(0===$position?' AS uc_value_'.$column_position:'');$values[]=$row[$column];
            }
            $selects[]='SELECT '.implode(',',$fields);
        }
        $sql='INSERT INTO %i (`'.implode('`,`',$columns).'`) SELECT staged.* FROM ('
            .implode(' UNION ALL ',$selects).') staged WHERE '.self::request_write_clause()
            .' ON DUPLICATE KEY UPDATE '.$duplicate;
        $suppressed=$wpdb->suppress_errors(true);
        try { $changed=$wpdb->query($wpdb->prepare($sql,$values)); }
        finally { $wpdb->suppress_errors($suppressed); }
        return self::mutation_failure($changed,$code) ?? $changed;
    }

    /** Owned column updates preserve wpdb NULL handling and add no successful-write read. */
    public static function update_current_row($table, array $data, array $where, $code)
    {
        global $wpdb;
        $values=array($table);$sets=$conditions=array();
        foreach (array('set'=>$data,'where'=>$where) as $kind=>$fields) {
            foreach ($fields as $column=>$value) {
                $clause='%i'.(null===$value?('set'===$kind?'=NULL':' IS NULL'):'=%s');$values[]=$column;
                if (null!==$value) { $values[]=$value; }
                if ('set'===$kind) { $sets[]=$clause; } else { $conditions[]=$clause; }
            }
        }
        $sql='UPDATE %i SET '.implode(',',$sets).' WHERE '.implode(' AND ',$conditions).' AND '.self::request_write_clause();
        $suppressed=$wpdb->suppress_errors(true);
        try { $changed=$wpdb->query($wpdb->prepare($sql,$values)); }
        finally { $wpdb->suppress_errors($suppressed); }
        return self::mutation_failure($changed,$code) ?? $changed;
    }

    public static function assert_owner()
    {
        global $wpdb;
        if ('' !== self::$owner && '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', self::$owner))) { return true; }
        return new WP_Error('ultracache_storage_owner_lost', 'The SQL storage initializer no longer owns the update. ' . (string) $wpdb->last_error);
    }

    private static function publish_hint($incarnation, $clear_failure = false)
    {
        global $wpdb;
        $hint = self::REVISION . ':' . $incarnation;
        // A waiting request may have cached the hint's absence before the
        // initializer published it. Re-read WordPress configuration under our
        // acquired boundary instead of verifying that stale negative cache.
        foreach (array(self::OPTION, 'alloptions', 'notoptions') as $key) {
            wp_cache_delete($key, 'options');
        }
        update_option(self::OPTION, $hint, true);
        $cause = (string) $wpdb->last_error;
        $saved = $hint === (string) get_option(self::OPTION, '');
        if (!$saved || $clear_failure) {
            $wpdb->query($wpdb->prepare('UPDATE %i SET last_error=%s WHERE singleton=1 AND incarnation=%s AND status=%s AND IS_USED_LOCK(%s)=CONNECTION_ID()',
                self::table(), $saved ? '' : ('The boot configuration could not be saved. ' . $cause), $incarnation, 'ready', self::$owner));
        }
        return $saved ? $incarnation : new WP_Error('ultracache_storage_hint_failed', 'SQL storage is initialized, but its boot configuration could not be saved. ' . $cause);
    }

    /** No lease expiry, source scans or old payload imports. */
    public static function initialize(callable $reset, ?callable $resume_retained = null)
    {
        global $wpdb;
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return new WP_Error('ultracache_storage_uninstall', 'Storage initialization cannot run during uninstall.');
        }
        $hint = self::current_hint();
        if ('' !== $hint) { return $hint; }
        $table = self::table();
        if ('' === $table) { return new WP_Error('ultracache_storage_table', 'The SQL storage owner could not be resolved.'); }
        // Concurrent first requests share the same connection-owned boundary as
        // configuration and removal. After the owner completes, read its ready
        // row below instead of treating ordinary contention as a SQL failure.
        $lock = ultracache_lifecycle_acquire_storage_lock();
        if (is_wp_error($lock)) { return $lock; }
        self::$owner = $lock;
        try {
            $created = $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
                singleton tinyint unsigned NOT NULL,
                storage_revision int unsigned NOT NULL,
                incarnation char(32) NOT NULL,
                status varchar(12) NOT NULL,
                started_at bigint unsigned NOT NULL,
                completed_at bigint unsigned NOT NULL DEFAULT 0,
                last_error longtext NOT NULL,
                PRIMARY KEY (singleton)
            ) ENGINE=InnoDB ', $table) . ultracache_sql_charset_collate());
            if (false === $created) { return new WP_Error('ultracache_storage_schema', (string) $wpdb->last_error); }
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE singleton=1', $table), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_storage_read', (string) $wpdb->last_error); }
            if ($row && (int) $row['storage_revision'] !== self::REVISION) {
                return new WP_Error('ultracache_storage_revision_unknown', 'This UltraCache build cannot initialize the existing SQL storage revision.');
            }
            if ($row && 'ready' === $row['status']) { return self::publish_hint($row['incarnation'], '' !== $row['last_error']); }
            if (!$row) {
                $id = bin2hex(random_bytes(16));
                if (false === $wpdb->query($wpdb->prepare('INSERT INTO %i (singleton,storage_revision,incarnation,status,started_at,last_error) VALUES (1,%d,%s,%s,%d,%s)',
                    $table, self::REVISION, $id, 'resetting', time(), ''))) { return new WP_Error('ultracache_storage_begin', (string) $wpdb->last_error); }
            } else { $id = $row['incarnation']; }
            $owned = self::assert_owner();
            if (is_wp_error($owned)) { return $owned; }
            $phase = $row ? $row['status'] : 'resetting';
            try {
                $retained = in_array($phase,array('keep_cfg','keep_tables'),true);
                $result = $retained
                    ? ($resume_retained ? $resume_retained($id,'keep_tables'===$phase) : new WP_Error('ultracache_storage_retained_retry','Retained-settings cleanup requires its initialization callback.'))
                    : $reset($id);
            }
            catch (Throwable $error) { $result = new WP_Error('ultracache_storage_reset_exception', $error->getMessage()); }
            if (true !== $result) {
                if (!is_wp_error($result)) { $result = new WP_Error('ultracache_storage_reset_incomplete', 'The clean SQL storage initialization did not complete.'); }
                $wpdb->query($wpdb->prepare('UPDATE %i SET last_error=%s WHERE singleton=1 AND incarnation=%s AND status=%s AND IS_USED_LOCK(%s)=CONNECTION_ID()',
                    $table, implode('; ', $result->get_error_messages()), $id, $phase, $lock));
                return $result;
            }
            $completed = $wpdb->query($wpdb->prepare('UPDATE %i SET status=%s,completed_at=%d,last_error=%s WHERE singleton=1 AND incarnation=%s AND status=%s AND IS_USED_LOCK(%s)=CONNECTION_ID()',
                $table, 'ready', time(), '', $id, $phase, $lock));
            if (1 !== $completed) { return new WP_Error('ultracache_storage_complete', 'SQL storage completion could not be acknowledged. ' . (string) $wpdb->last_error); }
            return self::publish_hint($id);
        } finally {
            self::$owner = '';
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
