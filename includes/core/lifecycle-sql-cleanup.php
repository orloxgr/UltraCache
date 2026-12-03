<?php
/** Actual lifecycle SQL outcomes, shared by loaded cleanup and standalone uninstall. */
if (!defined('ABSPATH')) { exit; }

/** One connection-owned boundary for initialization, configuration and removal. */
function ultracache_lifecycle_storage_lock_name()
{
    global $wpdb;
    return substr('ultracache-storage-' . hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 64);
}

function ultracache_lifecycle_acquire_storage_lock()
{
    global $wpdb;
    $lock=ultracache_lifecycle_storage_lock_name();
    do {
        $result=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,1)',$lock));
        if (null===$result || !in_array((string)$result,array('0','1'),true)) {
            return new WP_Error('ultracache_storage_owner_failed','Storage ownership could not be acquired. '.(string)$wpdb->last_error);
        }
        // Same blocking semantics as the provider writer: this is a native wait
        // interval, with no deadline/lease/attempt cap for the actual owner.
    } while ('0'===(string)$result);
    return $lock;
}

/** Delete through WordPress hooks, verify real storage, and leave retries a truthful cache. */
function ultracache_delete_option_verified($key, &$failure = null, $network = false)
{
    global $wpdb;
    $failure = '';
    if (!($wpdb instanceof wpdb)) { $failure = 'The WordPress database is unavailable.'; return false; }
    $network = $network && is_multisite();
    $network_id = $network ? get_current_network_id() : 0;
    $read_row = static function () use ($wpdb, $key, $network, $network_id) {
        return $network
            ? $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE meta_key=%s AND site_id=%d LIMIT 1', $wpdb->sitemeta, $key, $network_id))
            : $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE option_name=%s LIMIT 1', $wpdb->options, $key));
    };
    $evict = static function () use ($key, $network, $network_id) {
        if ($network) {
            wp_cache_delete($network_id . ':' . $key, 'site-options'); wp_cache_delete($network_id . ':notoptions', 'site-options');
        } else {
            foreach (array($key, 'alloptions', 'notoptions') as $cache_key) { wp_cache_delete($cache_key, 'options'); }
        }
    };
    $success = false;
    $delete_error = '';
    $table = $network ? $wpdb->sitemeta : $wpdb->options;
    $quoted_key = $wpdb->prepare('%s', $key);
    $delete_pattern = '/^\s*DELETE\s+FROM\s+`?' . preg_quote($table, '/') . '`?\s+WHERE\b/i';
    // Core may read alloptions after a failed autoloaded-option DELETE,
    // replacing last_error before delete_option() returns. Observe the real
    // target's error at the next query; never change the query or its result.
    $observe = static function ($query) use ($wpdb, $quoted_key, $delete_pattern, &$delete_error) {
        if ('' !== (string) $wpdb->last_error && preg_match($delete_pattern, (string) $wpdb->last_query)
            && false !== strpos((string) $wpdb->last_query, $quoted_key)) {
            $delete_error = (string) $wpdb->last_error;
        }
        return $query;
    };
    add_filter('query', $observe, PHP_INT_MAX);
    if (class_exists('Ultra_Cache_WordPress_Comment_Mutations', false)) { Ultra_Cache_WordPress_Comment_Mutations::register(); }
    try {
        // A previous failed DELETE may already have populated notoptions.
        // Evict before the requested attempt so it can actually reach SQL.
        $evict();
        $wpdb->last_error = '';
        if ($network) { delete_site_option($key); } else { delete_option($key); }
        // The verification SELECT resets last_error; preserve the DELETE cause.
        $observe('');
        $delete_error = $delete_error ?: (string) $wpdb->last_error;
        $remaining = $read_row();
        $success = '' === (string) $wpdb->last_error && null === $remaining;
        if (!$success) {
            $failure = implode('; ', array_filter(array($delete_error, (string) $wpdb->last_error)))
                ?: 'The option remains after the requested deletion.';
        }
        return $success;
    } finally {
        remove_filter('query', $observe, PHP_INT_MAX);
        if (!$success) {
            $evict();
        }
    }
}


function ultracache_lifecycle_cleanup_attempt(callable $operation, $target, $stage, array &$failures)
{
    try {
        $result = $operation();
        if (false === $result) { $result = new WP_Error('ultracache_cleanup_failed', 'The requested cleanup operation failed.'); }
    } catch (\Throwable $error) {
        $result = new WP_Error('ultracache_cleanup_exception', $error->getMessage());
    }
    if (is_wp_error($result)) {
        $message = implode('; ', $result->get_error_messages());
        $key = $stage . '|' . $target . '|' . $message;
        if (!isset($failures[$key])) {
            $failures[$key] = array('target' => (string) $target, 'stage' => (string) $stage,
                'message' => $message, 'codes' => implode(', ', $result->get_error_codes()), 'occurrences' => 0);
        }
        $failures[$key]['occurrences']++;
    }
    return $result;
}

function ultracache_lifecycle_cleanup_query($sql, $target, $stage, array &$failures)
{
    return ultracache_lifecycle_cleanup_attempt(static function () use ($sql) {
        global $wpdb;
        $result = $wpdb->query($sql);
        return false === $result ? new WP_Error('ultracache_cleanup_sql_failed',
            'Database cleanup failed. ' . (string) $wpdb->last_error) : $result;
    }, $target, $stage, $failures);
}

/** Revoke old requests before either complete or retained-settings cleanup. */
function ultracache_lifecycle_begin_storage_cleanup($keep_tables, array &$failures, $keep_settings = true)
{
    global $wpdb;
    $table=$wpdb->prefix.'ultracache_storage_lifecycle';
    $found=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)));
    if (''!==(string)$wpdb->last_error) {
        ultracache_lifecycle_cleanup_attempt(static fn()=>new WP_Error('ultracache_storage_retire_read',$wpdb->last_error),$table,'storage-retire',$failures);
        return null;
    }
    // A pre-SQL installation has no new-generation writers to revoke.
    if (null===$found) { return null; }
    $lock=ultracache_lifecycle_acquire_storage_lock();
    if (is_wp_error($lock)) {
        ultracache_lifecycle_cleanup_attempt(static fn()=>$lock,$table,'storage-retire',$failures);
        return null;
    }
    $owner=null;
    try {
        $row=$wpdb->get_row($wpdb->prepare('SELECT storage_revision,incarnation,status FROM %i WHERE singleton=1',$table),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { throw new RuntimeException($wpdb->last_error); }
        if (!$row) { return null; }
        if (ULTRACACHE_SQL_STORAGE_REVISION!==(int)$row['storage_revision']) { throw new RuntimeException('The stored SQL revision is not supported by this cleanup.'); }
        // An unfinished first cutover still owns a clean reset, not retained
        // current settings. Never turn its old input into a settings import.
        if (!in_array($row['status'],array('ready','keep_cfg','keep_tables'),true)) { return null; }
        $status=$keep_settings?($keep_tables?'keep_tables':'keep_cfg'):'resetting';
        $id=in_array($row['status'],array('keep_cfg','keep_tables'),true)?$row['incarnation']:bin2hex(random_bytes(16));
        // Revoke SQL authority and invalidate the old boot hint in one statement.
        // Even a subsequent verified DELETE failure cannot leave a valid old hint.
        $changed=$wpdb->query($wpdb->prepare('UPDATE %i lifecycle LEFT JOIN %i hint ON hint.option_name=%s SET lifecycle.incarnation=%s,lifecycle.status=%s,lifecycle.started_at=%d,lifecycle.completed_at=0,lifecycle.last_error=%s,hint.option_value=%s WHERE lifecycle.singleton=1 AND IS_USED_LOCK(%s)=CONNECTION_ID()',
            $table,$wpdb->options,'ultracache_storage_revision',$id,$status,time(),'','',$lock));
        $cause=(string)$wpdb->last_error;
        foreach (array('ultracache_storage_revision','alloptions','notoptions') as $key) { wp_cache_delete($key,'options'); }
        if (false===$changed) { throw new RuntimeException($cause); }
        if (0===$changed && '1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)=CONNECTION_ID()',$lock))) {
            throw new RuntimeException('Retained storage cleanup lost SQL ownership. '.$wpdb->last_error);
        }
        $owner=array('table'=>$table,'lock'=>$lock,'incarnation'=>$id,'status'=>$status,'keep_settings'=>$keep_settings);
        $cause='';
        if (!ultracache_delete_option_verified('ultracache_storage_revision',$cause)) { throw new RuntimeException($cause); }
        return $owner;
    } catch (Throwable $error) {
        ultracache_lifecycle_cleanup_attempt(static fn()=>new WP_Error('ultracache_storage_retire_failed',$error->getMessage()),$table,'storage-retire',$failures);
        return $owner;
    } finally {
        if (!$owner) { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    }
}

/** Publish the retained configuration only after successful cleanup; interruptions remain resumable. */
function ultracache_lifecycle_finish_storage_cleanup($owner, $complete, array &$failures)
{
    global $wpdb;
    if (!is_array($owner)) { return; }
    try {
        // Full deletion removes this authority. Never recreate/publish it from
        // the teardown request; a retained partial row resumes the clean reset.
        if (!$owner['keep_settings']) { return; }
        if (!$complete) {
            $cause=$failures ? implode('; ',array_column($failures,'message')) : 'Retained-settings cleanup is incomplete; initialization will retry the owned cleanup.';
            $changed=$wpdb->query($wpdb->prepare('UPDATE %i SET last_error=%s WHERE singleton=1 AND incarnation=%s AND status=%s',
                $owner['table'],$cause,$owner['incarnation'],$owner['status']));
            if (false===$changed) { throw new RuntimeException($wpdb->last_error); }
            return;
        }
        $changed=$wpdb->query($wpdb->prepare('UPDATE %i SET status=%s,completed_at=%d,last_error=%s WHERE singleton=1 AND incarnation=%s AND status=%s AND IS_USED_LOCK(%s)=CONNECTION_ID()',
            $owner['table'],'ready',time(),'',$owner['incarnation'],$owner['status'],$owner['lock']));
        if (1!==$changed) { throw new RuntimeException('Retained storage completion failed. '.$wpdb->last_error); }
        $hint=ULTRACACHE_SQL_STORAGE_REVISION.':'.$owner['incarnation'];update_option('ultracache_storage_revision',$hint,true);
        $cause=(string)$wpdb->last_error;
        if ($hint!==get_option('ultracache_storage_revision',null)) { throw new RuntimeException('Retained storage boot configuration could not be published. '.$cause); }
    } catch (Throwable $error) {
        ultracache_lifecycle_cleanup_attempt(static fn()=>new WP_Error('ultracache_storage_retire_complete',$error->getMessage()),$owner['table'],'storage-retire-complete',$failures);
    } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$owner['lock'])); }
}

/** Keep WordPress metadata hooks/cache invalidation and distinguish absence from failure. */
function ultracache_lifecycle_delete_user_metadata($key, array &$failures)
{
    return ultracache_lifecycle_cleanup_attempt(static function () use ($key) {
        global $wpdb;
        $wpdb->last_error = '';
        if (delete_metadata('user', 0, $key, '', true)) { return true; }
        $cause = (string) $wpdb->last_error;
        // WordPress also returns false when the key is already absent. Only
        // that inconclusive result needs an existence read; success is not gated.
        if ('' === $cause) {
            $remaining = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE meta_key=%s LIMIT 1', $wpdb->usermeta, $key));
            $cause = (string) $wpdb->last_error;
            if (null === $remaining && '' === $cause) { return true; }
        }
        return new WP_Error('ultracache_cleanup_user_meta_failed',
            'The requested user metadata could not be deleted. ' . ($cause ?: 'The metadata remains after the requested deletion.'));
    }, $key, 'user-meta-delete', $failures);
}

function ultracache_lifecycle_delete_option($name, $network, array &$failures)
{
    // On single-site, delete_site_option repeats the same delete_option call.
    if ($network && !is_multisite()) { return true; }
    return ultracache_lifecycle_cleanup_attempt(static function () use ($name, $network) {
        $cause = '';
        return ultracache_delete_option_verified($name, $cause, $network) ? true
            : new WP_Error('ultracache_cleanup_option_failed', 'The requested option could not be deleted. ' . $cause);
    }, $name, $network ? 'network-option-delete' : 'option-delete', $failures);
}

function ultracache_lifecycle_delete_option_patterns(array $patterns, array &$failures)
{
    global $wpdb;
    $success = true;
    foreach (array(false, true) as $network) {
        if ($network && !is_multisite()) { continue; }
        $table = $network ? $wpdb->sitemeta : $wpdb->options;
        $column = $network ? 'meta_key' : 'option_name';
        foreach ($patterns as $pattern) {
            if ('' === (string) $pattern) { continue; }
            $like = $wpdb->esc_like(rtrim((string) $pattern, '%')) . '%';
            $target = $table . ': ' . $pattern;
            $rows = ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $table, $column, $like, $network) {
                $rows = $wpdb->get_results($wpdb->prepare('SELECT ' . ($network ? 'site_id, meta_key' : 'option_name') . ' FROM %i WHERE %i LIKE %s', $table, $column, $like));
                return '' !== (string) $wpdb->last_error ? new WP_Error('ultracache_cleanup_prefix_read_failed',
                    'Could not read the requested option names. ' . $wpdb->last_error) : $rows;
            }, $target, 'option-prefix-read', $failures);
            // The names are for cache eviction. A failed inventory read must
            // not veto the requested SQL deletion of this owned prefix.
            if (is_wp_error($rows)) { $success = false; $rows = array(); }
            $deleted = ultracache_lifecycle_cleanup_query($wpdb->prepare('DELETE FROM %i WHERE %i LIKE %s', $table, $column, $like), $target, 'option-prefix-delete', $failures);
            if (is_wp_error($deleted)) { $success = false; continue; }
            $evicted = ultracache_lifecycle_cleanup_attempt(static function () use ($rows, $network) {
                foreach ($rows as $row) {
                    if ($network) {
                        wp_cache_delete($row->site_id . ':' . $row->meta_key, 'site-options');
                        if (str_starts_with($row->meta_key, '_site_transient_') && !str_starts_with($row->meta_key, '_site_transient_timeout_')) {
                            wp_cache_delete(substr($row->meta_key, strlen('_site_transient_')), 'site-transient');
                        }
                    } else { wp_cache_delete($row->option_name, 'options'); }
                }
                if (!$network) { wp_cache_delete('alloptions', 'options'); wp_cache_delete('notoptions', 'options'); }
                return true;
            }, $target, 'option-cache-invalidation', $failures);
            if (is_wp_error($evicted)) { $success = false; }
        }
    }
    return $success;
}

/** The generated drop-in stores shared APCu epochs in base options, including on secondary sites. */
function ultracache_lifecycle_delete_shared_apcu_epochs(array &$failures)
{
    global $wpdb;
    $table = $wpdb->base_prefix . 'options';
    // The ordinary owned-prefix pass already deletes epochs from current options.
    if ($wpdb->options === $table) { return true; }
    return ultracache_lifecycle_cleanup_query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s',
        $table, $wpdb->esc_like('ultracache_apcu_epoch_') . '%'),
        $table . ': APCu option epochs', 'option-epoch-delete', $failures);
}

function ultracache_lifecycle_drop_tables(array $basenames, array &$failures)
{
    global $wpdb;
    $success = true;
    foreach ($basenames as $basename) {
        $table = $wpdb->prefix . $basename;
        // The existing ownership inventory supplies these identifiers, never file input.
        if (!preg_match('/^ultracache_[A-Za-z0-9_]+$/', $basename) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            ultracache_lifecycle_cleanup_attempt(static fn() => new WP_Error('ultracache_cleanup_table_invalid', 'Invalid owned table identifier.'), $table, 'table-drop', $failures);
            $success = false; continue;
        }
        if (is_wp_error(ultracache_lifecycle_cleanup_query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table), $table, 'table-drop', $failures))) { $success = false; continue; }
        // IF EXISTS can return success with a warning for a conflicting view.
        // Verify the destructive operation's outcome, never preflight-gate it.
        $verified = ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $table) {
            $remaining = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ('' !== (string) $wpdb->last_error || null !== $remaining) {
                return new WP_Error('ultracache_cleanup_table_remains', 'The requested owned table removal could not be confirmed. '
                    . ((string) $wpdb->last_error ?: 'A database resource still exists at ' . $table . '.'));
            }
            return true;
        }, $table, 'table-drop-verify', $failures);
        if (is_wp_error($verified)) { $success = false; }
        if ('ultracache_locks' === $basename) {
            if (function_exists('ultracache_ensure_locks_table')) { ultracache_ensure_locks_table(false, true); }
            elseif (function_exists('ultracache_locks_table_read_ready')) { ultracache_locks_table_read_ready(true); }
        }
    }
    return $success;
}

function ultracache_lifecycle_delete_state_prefix($prefix, array &$failures)
{
    global $wpdb;
    $table = $wpdb->prefix . 'ultracache_locks';
    return ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $table, $prefix) {
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_cleanup_state_read_failed', 'Could not inspect state storage. ' . $wpdb->last_error); }
        if ($existing !== $table) { return true; }
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE record_kind='state' AND lock_name LIKE %s", $table, $wpdb->esc_like($prefix) . '%'));
        return false === $deleted ? new WP_Error('ultracache_cleanup_state_failed', 'State cleanup failed. ' . $wpdb->last_error) : true;
    }, $table . ': ' . $prefix, 'state-prefix-delete', $failures);
}

function ultracache_lifecycle_report_sql_failures(array $failures, $keep_history, $source)
{
    ultracache_lifecycle_report_cleanup_failures($failures, $keep_history, $source, 'sql_cleanup_failed', 'SQL cleanup incomplete');
}

function ultracache_lifecycle_report_cleanup_failures(array $failures, $keep_history, $source, $code, $description)
{
    foreach ($failures as $failure) {
        $message = $failure['target'] . ': ' . $failure['message'];
        $delivery_error = '';
        if ($keep_history) {
            try {
                if (!function_exists('ultracache_require_wordpress_admin_include')) { require_once __DIR__ . '/paths.php'; }
                if (!class_exists('Ultra_Cache_Error_History', false)) { require_once dirname(__DIR__) . '/class-error-history.php'; }
                if (Ultra_Cache_Error_History::record($source, $code, $message,
                    array('action' => $source, 'file' => $failure['target'], 'stage' => $failure['stage'], 'detail' => $failure['codes']),
                    array(), '', false, 0, $failure['occurrences'])) { continue; }
                global $wpdb;
                $writer_error = Ultra_Cache_Error_History::get_record_error();
                $delivery_error = ' History delivery failed. ' . ('' !== $writer_error ? $writer_error : (string) $wpdb->last_error);
            } catch (\Throwable $error) { $delivery_error = ' History delivery failed. ' . $error->getMessage(); }
        }
        // A delete-tables policy must not recreate History to record its own errors.
        try { error_log('UltraCache ' . $source . ' ' . $description . ': ' . $failure['stage'] . ': ' . $message . $delivery_error); }
        catch (\Throwable $error) { /* Diagnostic transport cannot cancel another cleanup target. */ }
    }
}
