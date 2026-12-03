<?php
/**
 * Persistent revisioned coordination-state helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Bootstrap schema work precedes the request contract; normal writers bind it. */
function ultracache_state_storage_clause()
{
    return defined('ULTRACACHE_STORAGE_INCARNATION') ? Ultra_Cache_Storage_Lifecycle::request_write_clause() : '1';
}

function ultracache_state_mutation_retired($changed)
{
    return 1!==(int)$changed && defined('ULTRACACHE_STORAGE_INCARNATION')
        && false===Ultra_Cache_Storage_Lifecycle::request_write_is_current();
}

/**
 * Normalize a persistent UltraCache state-record name.
 *
 * @param string $state_name State name.
 * @return string
 */
function ultracache_normalize_state_name($state_name)
{
    $state_name = trim((string) $state_name);
    if (
        '' === $state_name
        || strlen($state_name) > 191
        || 1 !== preg_match('/^ultracache_state:[A-Za-z0-9_.:-]+$/', $state_name)
    ) {
        return '';
    }

    return $state_name;
}

/**
 * Decode a stored coordination payload.
 *
 * @param string $payload Encoded payload.
 * @return array
 */
function ultracache_decode_state_payload($payload)
{
    $decoded = json_decode((string) $payload, true);
    return is_array($decoded) ? $decoded : array();
}

/**
 * Read a state row with an explicit absence/error outcome.
 *
 * Internal mutation callers must not treat a failed read as an absent row.
 * The read-only mode never creates or upgrades the coordination table.
 *
 * @param string $state_name State name.
 * @param bool   $allow_setup Whether storage setup is permitted.
 * @return array
 */
function ultracache_get_state_record_checked($state_name, $allow_setup = true)
{
    global $wpdb;

    $state_name = ultracache_normalize_state_name($state_name);
    if ('' === $state_name) {
        return array('success' => false, 'found' => false, 'reason' => 'invalid_name', 'error' => '', 'state' => array());
    }
    if (!($wpdb instanceof wpdb)) {
        return array('success' => false, 'found' => false, 'reason' => 'storage_unavailable', 'error' => '', 'state' => array());
    }
    $ready = $allow_setup
        ? ultracache_ensure_locks_table()
        : (function_exists('ultracache_locks_table_read_ready') && ultracache_locks_table_read_ready());
    if (!$ready) {
        return array('success' => false, 'found' => false, 'reason' => 'storage_unavailable', 'error' => (string) $wpdb->last_error, 'state' => array());
    }

    $table = ultracache_get_locks_table_name();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the exact authoritative row, including a conflicting record type.
    $suppressed=$wpdb->suppress_errors(true);
    try { $row = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT record_kind, payload, revision, updated_at, token FROM %i WHERE lock_name = %s LIMIT 1",
            $table,
            $state_name
        ),
        ARRAY_A
    ); } finally { $wpdb->suppress_errors($suppressed); }
    // Preserve the SELECT cause before any further database operation.
    $read_error = (string) $wpdb->last_error;
    if ('' !== $read_error) {
        if (ultracache_state_mutation_retired(false)) {
            return array('success'=>false,'found'=>false,'reason'=>'storage_retired','error'=>'','state'=>array());
        }
        return array('success' => false, 'found' => false, 'reason' => 'read_failed', 'error' => $read_error, 'state' => array());
    }
    if (null === $row) {
        return array('success' => true, 'found' => false, 'reason' => 'missing', 'error' => '', 'state' => array());
    }
    if (!is_array($row)) {
        return array('success' => false, 'found' => false, 'reason' => 'read_failed', 'error' => 'Unexpected state-row read result.', 'state' => array());
    }
    if ('state' !== ($row['record_kind'] ?? '')) {
        return array('success' => false, 'found' => false, 'reason' => 'record_type_mismatch', 'error' => 'The named coordination row is not a state record.', 'state' => array());
    }

    $payload = json_decode((string) ($row['payload'] ?? ''), true);
    if (JSON_ERROR_NONE !== json_last_error()) {
        return array('success' => false, 'found' => false, 'reason' => 'payload_decode_failed', 'error' => json_last_error_msg(), 'state' => array());
    }
    if (!is_array($payload)) {
        return array('success' => false, 'found' => false, 'reason' => 'payload_not_array', 'error' => 'The state payload does not decode to an array.', 'state' => array());
    }

    return array(
        'success' => true,
        'found' => true,
        'reason' => 'found',
        'error' => '',
        'state' => array(
            'name' => $state_name,
            'payload' => $payload,
            'revision' => max(0, (int) ($row['revision'] ?? 0)),
            'incarnation' => (string) ($row['token'] ?? ''),
            'updatedAt' => max(0, (int) ($row['updated_at'] ?? 0)),
        ),
    );
}

/**
 * Read one persistent state record, retaining the legacy array result.
 *
 * @param string $state_name State name.
 * @return array
 */
function ultracache_get_state_record($state_name)
{
    $read = ultracache_get_state_record_checked($state_name);
    return !empty($read['success']) && !empty($read['found']) ? $read['state'] : array();
}

/**
 * Read one persistent state record without creating or upgrading storage.
 *
 * @param string $state_name State name.
 * @return array
 */
function ultracache_get_state_record_read_only($state_name)
{
    $read = ultracache_get_state_record_checked($state_name, false);
    return !empty($read['success']) && !empty($read['found']) ? $read['state'] : array();
}

/**
 * Create one persistent state record when it does not already exist.
 *
 * @param string $state_name State name.
 * @param array  $payload    Initial state payload.
 * @param int    $expires_at Optional absolute retention deadline; zero retains existing coordination semantics.
 * @return array
 */
function ultracache_create_state_record($state_name, array $payload, $expires_at = 0)
{
    global $wpdb;

    $state_name = ultracache_normalize_state_name($state_name);
    if ('' === $state_name || !($wpdb instanceof wpdb) || !ultracache_ensure_locks_table()) {
        return array(
            'success'  => false,
            'created'  => false,
            'conflict' => false,
            'reason'   => 'storage_unavailable',
            'state'    => array(),
        );
    }

    $table = ultracache_get_locks_table_name();
    $now = time();
    $encoded_payload = wp_json_encode($payload);
    if (!is_string($encoded_payload)) {
        return array('success' => false, 'created' => false, 'conflict' => false,
            'reason' => 'encoding_failed', 'error' => json_last_error_msg(), 'state' => array());
    }
    $incarnation = wp_generate_uuid4();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE atomically creates a single named UltraCache state row.
    $suppressed=$wpdb->suppress_errors(true);
    try { $inserted = $wpdb->query(
        $wpdb->prepare(
            "INSERT IGNORE INTO %i (lock_name, record_kind, token, payload, revision, acquired_at, updated_at, expires_at) SELECT %s, 'state', %s, %s, 1, %d, %d, %d WHERE ".ultracache_state_storage_clause(),
            $table,
            $state_name,
            $incarnation,
            $encoded_payload,
            $now,
            $now,
            max(0, (int) $expires_at)
        )
    ); } finally { $wpdb->suppress_errors($suppressed); }
    $write_error=false===$inserted?(string)$wpdb->last_error:'';
    if (ultracache_state_mutation_retired($inserted)) {
        return array('success'=>false,'created'=>false,'conflict'=>false,'reason'=>'storage_retired','error'=>'','state'=>array());
    }

    if (1 === (int) $inserted) {
        return array(
            'success'  => true,
            'created'  => true,
            'conflict' => false,
            'reason'   => 'created',
            'state'    => array(
                'name'      => $state_name,
                'payload'   => $payload,
                'revision'  => 1,
                'incarnation' => $incarnation,
                'updatedAt' => $now,
            ),
        );
    }

    // Preserve the failing statement's actual cause before the status read
    // changes wpdb::last_error. A database error is not a CAS conflict.
    $read = ultracache_get_state_record_checked($state_name);
    $current = !empty($read['success']) && !empty($read['found']) ? $read['state'] : array();
    if (false === $inserted) {
        return array('success' => false, 'created' => false, 'conflict' => false,
            'reason' => 'write_failed', 'error' => $write_error, 'state' => $current,
            'statusReadReason' => $read['reason'], 'statusReadError' => $read['error']);
    }
    if (empty($read['success'])) {
        return array('success' => false, 'created' => false, 'conflict' => false,
            'reason' => $read['reason'], 'error' => $read['error'], 'state' => array());
    }
    if (!empty($read['found'])) {
        return array(
            'success' => false,
            'created' => false,
            'conflict' => true,
            'reason' => 'already_exists',
            'state' => $current,
        );
    }

    return array('success' => false, 'created' => false, 'conflict' => false,
        'reason' => 'write_not_applied', 'state' => array());
}

/**
 * Replace a state payload only when its revision and row incarnation are current.
 *
 * @param string $state_name       State name.
 * @param int    $expected_revision Expected current revision.
 * @param array  $payload          Replacement payload.
 * @param string|null $expected_incarnation Exact token from the read state record; required for a commit.
 * @param int         $expires_at Optional absolute retention deadline; zero keeps ordinary states persistent.
 * @return array
 */
function ultracache_compare_and_swap_state_record($state_name, $expected_revision, array $payload, $expected_incarnation = null, $expires_at = 0)
{
    global $wpdb;

    $state_name = ultracache_normalize_state_name($state_name);
    $expected_revision = max(0, (int) $expected_revision);
    if ('' === $state_name || !($wpdb instanceof wpdb) || !ultracache_ensure_locks_table()) {
        return array(
            'success'  => false,
            'conflict' => false,
            'reason'   => 'storage_unavailable',
            'state'    => array(),
        );
    }

    if (!is_string($expected_incarnation)) {
        return array('success' => false, 'conflict' => false, 'reason' => 'incarnation_required', 'state' => array());
    }
    $table = ultracache_get_locks_table_name();
    $now = time();
    $encoded_payload = wp_json_encode($payload);
    if (!is_string($encoded_payload)) {
        return array('success' => false, 'conflict' => false, 'reason' => 'encoding_failed',
            'error' => json_last_error_msg(), 'state' => array());
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Revision-and-incarnation-guarded UPDATE is the atomic CAS primitive for UltraCache state.
    $suppressed=$wpdb->suppress_errors(true);
    try { $updated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE %i SET payload = %s, revision = revision + 1, updated_at = %d, expires_at = %d WHERE lock_name = %s AND record_kind = 'state' AND revision = %d AND BINARY token=BINARY %s AND ".ultracache_state_storage_clause(),
            $table,
            $encoded_payload,
            $now,
            max(0, (int) $expires_at),
            $state_name,
            $expected_revision,
            $expected_incarnation
        )
    ); } finally { $wpdb->suppress_errors($suppressed); }
    $write_error=false===$updated?(string)$wpdb->last_error:'';
    if (ultracache_state_mutation_retired($updated)) {
        return array('success'=>false,'conflict'=>false,'reason'=>'storage_retired','error'=>'','state'=>array());
    }

    if (1 === (int) $updated) {
        return array(
            'success'  => true,
            'conflict' => false,
            'reason'   => 'committed',
            'state'    => array(
                'name'      => $state_name,
                'payload'   => $payload,
                'revision'  => $expected_revision + 1,
                'incarnation' => $expected_incarnation,
                'updatedAt' => $now,
            ),
        );
    }

    $read = ultracache_get_state_record_checked($state_name);
    $current = !empty($read['success']) && !empty($read['found']) ? $read['state'] : array();
    if (false === $updated) {
        return array('success' => false, 'conflict' => false, 'reason' => 'write_failed',
            'error' => $write_error, 'state' => $current,
            'statusReadReason' => $read['reason'], 'statusReadError' => $read['error']);
    }
    if (empty($read['success'])) {
        return array('success' => false, 'conflict' => false, 'reason' => $read['reason'],
            'error' => $read['error'], 'state' => array());
    }
    if (empty($read['found'])) {
        return array('success' => false, 'conflict' => false, 'reason' => 'missing', 'state' => array());
    }

    $changed_incarnation = (string) $current['incarnation'] !== $expected_incarnation;
    $changed_revision = (int) $current['revision'] !== $expected_revision;
    $conflict = $changed_incarnation || $changed_revision;
    return array(
        'success' => false,
        'conflict' => $conflict,
        'reason' => $changed_incarnation ? 'stale_incarnation' : ($changed_revision ? 'stale_revision' : 'write_not_applied'),
        'error' => '',
        'state' => $current,
    );
}

/**
 * Apply a read/mutate/CAS loop, retrying only verified healthy conflicts.
 *
 * The mutator receives the current payload, the complete current record, and
 * the one-based attempt number. It must return the complete replacement
 * payload array. Returning a non-array aborts the mutation explicitly.
 *
 * @param string   $state_name      State name.
 * @param callable $mutator         Payload mutator.
 * @param int      $max_attempts Legacy argument, accepted but unused; healthy conflicts have no attempt cutoff.
 * @param array    $initial_payload Payload used when the row does not exist.
 * @return array
 */
function ultracache_mutate_state_record($state_name, callable $mutator, $max_attempts = 3, array $initial_payload = array())
{
    $state_name = ultracache_normalize_state_name($state_name);
    if ('' === $state_name) {
        return array(
            'success'  => false,
            'conflict' => false,
            'attempts' => 0,
            'reason'   => 'invalid_name',
            'state'    => array(),
        );
    }

    $requires_existing = false;
    for ($attempt = 1; ; $attempt++) {
        $read = ultracache_get_state_record_checked($state_name);
        if (empty($read['success'])) {
            return array('success' => false, 'conflict' => false, 'attempts' => $attempt,
                'reason' => $read['reason'], 'error' => $read['error'], 'state' => array());
        }
        if ($requires_existing && empty($read['found'])) {
            return array('success' => false, 'conflict' => false, 'attempts' => $attempt,
                'reason' => 'missing', 'state' => array());
        }
        $current = !empty($read['found']) ? $read['state'] : array();
        $requires_existing = $requires_existing || !empty($read['found']);
        $payload = !empty($read['found']) ? $current['payload'] : $initial_payload;

        try {
            $replacement = call_user_func($mutator, $payload, $current, $attempt);
        } catch (Throwable $error) {
            ultracache_debug_log(
                'UltraCache state mutator failed',
                array(
                    'state' => $state_name,
                    'error' => $error->getMessage(),
                )
            );
            return array(
                'success'  => false,
                'conflict' => false,
                'attempts' => $attempt,
                'reason'   => 'mutator_exception',
                'error'    => $error->getMessage(),
                'state'    => $current,
            );
        }

        if (!is_array($replacement)) {
            return array(
                'success'  => false,
                'conflict' => false,
                'attempts' => $attempt,
                'reason'   => 'mutator_rejected',
                'state'    => $current,
            );
        }

        $result = empty($current)
            ? ultracache_create_state_record($state_name, $replacement)
            : ultracache_compare_and_swap_state_record(
                $state_name,
                (int) ($current['revision'] ?? 0),
                $replacement,
                (string) ($current['incarnation'] ?? '')
            );

        if (!empty($result['success'])) {
            $result['attempts'] = $attempt;
            return $result;
        }

        if (empty($result['conflict'])) {
            $result['attempts'] = $attempt;
            return $result;
        }

        // Only a verified competing state reaches this retry. Never turn a
        // subsequently deleted row into a new initial state. Yield scheduling
        // time rather than spinning or abandoning healthy finite contention.
        $requires_existing = true;
        usleep(1000);
    }
}

/**
 * Delete one specifically named persistent state record.
 *
 * @param string $state_name State name.
 * @return bool
 */
function ultracache_delete_state_record($state_name)
{
    global $wpdb;

    $state_name = ultracache_normalize_state_name($state_name);
    if ('' === $state_name || !($wpdb instanceof wpdb)) {
        return false;
    }

    $table = ultracache_get_locks_table_name();
    if ('' === $table) { return false; }
    // Deleting an absent record does not require installing its storage or
    // authorizing work through a schema-version marker. Inspect the real table;
    // an actual lookup failure must still be returned as a failure.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the actual storage for this requested deletion without installing schema.
    $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ('' !== $wpdb->last_error) { return false; }
    if (null === $existing) { return true; }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named deletion is restricted to one UltraCache state row.
    $deleted = $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM %i WHERE lock_name = %s AND record_kind = 'state' AND ".ultracache_state_storage_clause(),
            $table,
            $state_name
        )
    );

    return false !== $deleted;
}

/**
 * Read only the explicitly requested state records.
 *
 * @param array $state_names State names.
 * @return array
 */
function ultracache_get_state_records(array $state_names)
{
    $records = array();
    $normalized = array();

    foreach (array_slice($state_names, 0, 50) as $state_name) {
        $state_name = ultracache_normalize_state_name($state_name);
        if ('' !== $state_name) {
            $normalized[$state_name] = true;
        }
    }

    foreach (array_keys($normalized) as $state_name) {
        $record = ultracache_get_state_record($state_name);
        if (!empty($record)) {
            $records[$state_name] = $record;
        }
    }

    return $records;
}


/**
 * Clear persisted per-file JavaScript analysis evidence.
 *
 * Clear both the shared listener/emitter metadata and the generated source
 * facts/HTTP source cache. No public stylesheet/script file depends on these
 * analysis inputs remaining available after a flush.
 *
 * @return int|false Number of deleted rows or false when storage is unavailable.
 */
function ultracache_clear_js_analysis_cache()
{
    $rows = function_exists('ultracache_delete_coordination_records_by_prefix')
        ? ultracache_delete_coordination_records_by_prefix('state', 'ultracache_state:js-analysis.') : false;
    $sql_error = (string) ($GLOBALS['wpdb']->last_error ?? '');
    $failures = ultracache_delete_coordination_records_by_prefix('state', 'ultracache_state:js-source-failure.');
    if ($rows !== false && $failures === false) $sql_error = (string) ($GLOBALS['wpdb']->last_error ?? '');
    $directory = ultracache_generated_asset_dir('js-source-facts');
    $cleared = $directory !== '' && ultracache_safe_rmdir($directory, 'js_source_analysis_clear');
    if (($rows === false || $failures === false) && isset($GLOBALS['wpdb'])) $GLOBALS['wpdb']->last_error = $sql_error;
    return $rows !== false && $failures !== false && $cleared ? $rows + $failures : false;
}

/** Atomically increment the legacy warm-generation counter on this DB connection. */
function ultracache_increment_warmup_generation()
{
    global $wpdb;
    if (!($wpdb instanceof wpdb)) { return false; }
    $option_key = 'ultracache_warmup_generation';
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
        $wpdb->options, $option_key
    ));
    if (false === $inserted) { return false; }
    $updated = $wpdb->query($wpdb->prepare(
        'UPDATE %i SET option_value=LAST_INSERT_ID(GREATEST(0, CAST(option_value AS SIGNED))+1) WHERE option_name=%s',
        $wpdb->options, $option_key
    ));
    if (1 !== (int) $updated) { return false; }
    ultracache_invalidate_coordination_option_cache($option_key);
    // LAST_INSERT_ID(expr) is connection-local; another worker cannot replace
    // the exact generation granted by this increment before we read it back.
    $value = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
    return $value > 0 ? $value : false;
}
