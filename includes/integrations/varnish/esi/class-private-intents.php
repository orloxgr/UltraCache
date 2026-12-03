<?php
/** Durable private-mutation journal in the existing UltraCache coordination table. */
defined('ABSPATH') || exit;
require_once dirname(__DIR__, 3) . '/storage/class-sql-coordination-connection.php';

/** A newer revision was actually read, not permission to replay the old write. */
final class Ultra_Cache_Varnish_Private_Intent_Revision_Advanced extends RuntimeException
{
    public function __construct() { parent::__construct('intent-revision-advanced'); }

    public function result()
    {
        return new WP_Error('ultracache_private_intent_revision_advanced',
            'Private journal observation changed; fresh observation is required.', array('reason' => $this->getMessage()));
    }

    public static function matches($result)
    {
        return is_wp_error($result) && 'ultracache_private_intent_revision_advanced' === $result->get_error_code();
    }
}

final class Ultra_Cache_Varnish_Private_Intents
{
    private const KIND = 'private_intent';
    private const EXECUTION = 'private_exec';
    private const HISTORY = 'private_history';
    private const OWNER = 'varnish-private-intents';
    private static $walk_depth = 0;

    /** Missing is unknown, never a clean native generation or permission to reuse. */
    public static function read($tag, $transaction)
    {
        return self::run(static function ($db) use ($tag, $transaction) {
            return self::read_row($db, self::name($tag, $transaction));
        });
    }

    /** Only a complete read of this exact incarnation can request fresh observation. */
    public static function check_advanced_revision(array $handle, $row)
    {
        if (is_array($row) && !empty($row['found']) && is_array($row['handle'] ?? null)
            && count($handle) === 4 && array_keys($handle) === array_keys($row['handle'])
            && ($handle['tag'] ?? null) === $row['handle']['tag']
            && ($handle['transaction'] ?? null) === $row['handle']['transaction']
            && is_string($handle['incarnation'] ?? null)
            && hash_equals($row['handle']['incarnation'], $handle['incarnation'])
            && is_int($handle['revision'] ?? null) && $handle['revision'] > 0
            && $row['handle']['revision'] > $handle['revision']) {
            throw new Ultra_Cache_Varnish_Private_Intent_Revision_Advanced();
        }
    }

    /** Commit intent before the provider's write, independently of its transaction. */
    public static function begin($tag, $transaction, $operation, array $runtime, array $provider, array $details = array())
    {
        self::compact_receipt_maps($details);
        return self::run(static function ($db) use ($tag, $transaction, $operation, $runtime, $provider, $details) {
            global $wpdb;
            $name = self::name($tag, $transaction);
            if (!is_string($operation) || !preg_match('/\A[a-z][a-z0-9_-]*\z/D', $operation)
                || !is_int($provider['connectionId'] ?? null) || $provider['connectionId'] < 1
                || !is_string($provider['marker'] ?? null) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $provider['marker'])
                || !is_int($provider['expires'] ?? null) || $provider['expires'] < 1) {
                throw new RuntimeException('invalid-provider-intent');
            }
            if (true !== ultracache_native_worker_runtime_active($runtime)) { throw new RuntimeException('request-owner-not-proven'); }
            $marker = self::query($db, $wpdb->prepare('SELECT IS_USED_LOCK(%s)', $provider['marker']))->fetch_row();
            if ((int) ($marker[0] ?? 0) !== $provider['connectionId']) { throw new RuntimeException('provider-execution-marker-not-held'); }
            $row = self::read_row($db, $name);
            if (!empty($row['found'])) { return self::same_owner($row, $operation, $runtime, $provider, $details); }
            // After the natural identity deadline an old live caller cannot
            // recreate a transaction whose acknowledged tombstone was pruned.
            // Existing pending records above remain intact and retryable.
            if ($provider['expires'] <= time()) { throw new RuntimeException('provider-identity-expired'); }
            $payload = array('version' => 1, 'tag' => $tag, 'transaction' => $transaction,
                'operation' => $operation, 'phase' => 'pending', 'runtime' => $runtime, 'provider' => $provider, 'details' => $details);
            $token = bin2hex(random_bytes(16));
            $work = self::work_keys($payload);
            self::query($db, $wpdb->prepare("INSERT IGNORE INTO %i
                (lock_name,record_kind,token,payload,candidate_payload,work_scope,work_runtime,work_execution,revision,acquired_at,updated_at,expires_at)
                SELECT %s,%s,%s,%s,NULLIF(%s,''),%s,%s,%s,1,%d,%d,0 WHERE " . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
                ultracache_get_locks_table_name(), $name, self::kind($payload), $token, self::encode($payload), self::encode_candidate($payload),
                $work['work_scope'], $work['work_runtime'], $work['work_execution'], time(), time()));
            $row = self::read_row($db, $name);
            if (empty($row['found'])) { throw new RuntimeException('intent-not-committed'); }
            return self::same_owner($row, $operation, $runtime, $provider, $details);
        });
    }

    /**
     * Record the provider/control owner's verified result with incarnation CAS.
     * This journal does not manufacture persistence, native ACK or recovery proof.
     */
    public static function record(array $handle, $phase, array $details = array())
    {
        self::compact_receipt_maps($details);
        return self::run(static function ($db) use ($handle, $phase, $details) {
            global $wpdb;
            $name = self::name($handle['tag'] ?? '', $handle['transaction'] ?? '');
            $allowed = array('pending' => array('begun', 'uncertain'), 'begun' => array('persisted', 'rolled-back', 'uncertain'),
                'uncertain' => array('reconciled'), 'persisted' => array('acknowledged'),
                'rolled-back' => array('acknowledged'), 'reconciled' => array('acknowledged'), 'acknowledged' => array());
            $row = self::read_row($db, $name);
            if (empty($row['found']) || !is_string($handle['incarnation'] ?? null)
                || !hash_equals($row['handle']['incarnation'], $handle['incarnation'])) {
                throw new RuntimeException('intent-incarnation-not-current');
            }
            $payload = $row['payload'];
            $old = $payload['phase'];
            if ($phase === $old && array_replace($payload['details'], $details) === $payload['details']
                && empty($row['receiptCompactionNeeded'])) { return $row; }
            self::check_advanced_revision($handle, $row);
            if (!isset($allowed[$old]) || !is_string($phase)
                || ($phase !== $old && !in_array($phase, $allowed[$old], true))) { throw new RuntimeException('invalid-intent-transition'); }
            $payload['phase'] = $phase;
            $payload['details'] = array_replace($payload['details'], $details);
            if ($payload === $row['payload'] && empty($row['receiptCompactionNeeded'])) { return $row; }
            // Do not rebase an old controller's proof onto a newer lease
            // or persistence result. Only an exact no-write replay may
            // ignore revision; every change uses the observed handle.
            if (!is_int($handle['revision'] ?? null) || $handle['revision'] !== $row['handle']['revision']) {
                throw new RuntimeException('intent-revision-not-current');
            }
            $expires = self::expiry($payload);
            $work = self::work_keys($payload);
            self::query($db, $wpdb->prepare("UPDATE %i SET payload=%s,candidate_payload=NULLIF(%s,''),record_kind=%s,work_scope=%s,work_runtime=%s,work_execution=%s,revision=revision+1,updated_at=%d,expires_at=%d
                WHERE lock_name=%s AND record_kind IN (%s,%s,%s) AND BINARY token=BINARY %s AND revision=%d AND " . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
                ultracache_get_locks_table_name(), self::encode($payload), self::encode_candidate($payload),
                self::kind($payload), $work['work_scope'], $work['work_runtime'], $work['work_execution'], time(), $expires, $name, self::KIND, self::EXECUTION, self::HISTORY,
                $handle['incarnation'], $row['handle']['revision']));
            if (1 === $db->affected_rows) {
                $row['payload'] = $payload; $row['handle']['revision']++;
                unset($row['receiptCompactionNeeded']);
                return $row;
            }
            self::check_advanced_revision($handle, self::read_row($db, $name));
            throw new RuntimeException('intent-cas-conflict');
        });
    }

    /** Extend a still-live provider's actual deadline without changing transaction identity. */
    public static function extend_deadline(array $handle, $expires)
    {
        return self::run(static function ($db) use ($handle, $expires) {
            global $wpdb;
            $row = self::read_row($db, self::name($handle['tag'] ?? '', $handle['transaction'] ?? ''));
            if (empty($row['found']) || $row['handle'] !== $handle || !is_int($expires) || $expires <= time()
                || !in_array($row['payload']['phase'], array('pending', 'begun', 'uncertain'), true)) {
                throw new RuntimeException('provider-deadline-context-not-current');
            }
            if ($expires <= $row['payload']['provider']['expires']) { return $row; }
            $provider = $row['payload']['provider'];
            $marker = self::query($db, $wpdb->prepare('SELECT IS_USED_LOCK(%s)', $provider['marker']))->fetch_row();
            if (true !== ultracache_native_worker_runtime_active($row['payload']['runtime'])
                || !($wpdb->dbh instanceof mysqli) || $wpdb->dbh->thread_id !== $provider['connectionId']
                || (int) ($marker[0] ?? 0) !== $provider['connectionId']) {
                throw new RuntimeException('provider-deadline-owner-not-live');
            }
            $payload = $row['payload']; $payload['provider']['expires'] = $expires;
            self::query($db, $wpdb->prepare('UPDATE %i SET payload=%s,candidate_payload=NULLIF(%s,\'\'),revision=revision+1,updated_at=%d
                WHERE lock_name=%s AND record_kind=%s AND BINARY token=BINARY %s AND revision=%d AND '
                . Ultra_Cache_Storage_Lifecycle::request_write_clause(), ultracache_get_locks_table_name(),
                self::encode($payload), self::encode_candidate($payload), time(), self::name($handle['tag'], $handle['transaction']), self::KIND,
                $handle['incarnation'], $handle['revision']));
            if (1 !== $db->affected_rows) { throw new RuntimeException('provider-deadline-cas-conflict'); }
            $row['payload'] = $payload; $row['handle']['revision']++;
            return $row;
        });
    }

    /**
     * Read retained coordination records, including acknowledged candidate sources.
     * Metadata scans validate every complete row but do not retain renderer evidence.
     * Read the exact handle again before consuming or changing its candidate.
     * A successful empty set still is not native authority.
     */
    public static function pending($tag = '', $metadata_only = false)
    {
        return self::scan($tag, $metadata_only, false);
    }

    /** Read outstanding work without decoding already retired candidate history. */
    public static function pending_work($tag = '', ?callable $accept = null)
    {
        return self::scan($tag, true, true, $accept);
    }

    /** The type index excludes classified backend readers, never unknown writers. */
    public static function pending_writers(callable $accept)
    {
        return self::scan('', true, true, $accept, null, self::OWNER, true);
    }

    /** Indexed candidate selection; the original exact runtime/challenge predicate still decides. */
    public static function execution_writers(array $original, $connection, callable $accept)
    {
        self::opaque($connection);
        $payload = $original['payload'];
        $runtime = hash('sha256', serialize(array($connection, $payload['runtime'])));
        $request = $payload['details']['nativeExecution']['requestId'] ?? '';
        $execution = is_string($request) && preg_match('/\A[a-f0-9]{64}\z/D', $request)
            ? hash('sha256', $connection . '|' . $request) : '';
        $selectors = array(array('work_runtime' => $runtime), array('work_scope' => null));
        if ('' !== $execution) { $selectors[] = array('work_execution' => $execution); }
        $rows = array();
        foreach ($selectors as $selector) {
            $found = self::scan('', true, true, $accept, null, self::OWNER, true, $selector);
            if (is_wp_error($found) || empty($found['known'])) { return $found; }
            foreach ($found['intents'] as $row) {
                $key = $row['handle']['tag'] . ':' . $row['handle']['transaction'];
                if (isset($rows[$key]) && $rows[$key]['handle'] !== $row['handle']) {
                    return new WP_Error('ultracache_private_intent_revision_advanced', 'Writer selection changed; fresh observation is required.');
                }
                $rows[$key] = $row;
            }
        }
        return array('known' => true, 'intents' => array_values($rows));
    }

    /** Rebuild only the work index, with validated rows and exact handle CAS. */
    public static function prepare_work_index()
    {
        $batch = array(); $indexed = 0; $compacted = 0;
        $flush = static function () use (&$batch, &$indexed) {
            if (!$batch) { return; }
            $result = self::run(static function ($db) use ($batch) {
                global $wpdb;
                $where = array(); $cases = array('record_kind' => array(), 'work_scope' => array(), 'work_runtime' => array(), 'work_execution' => array());
                foreach ($batch as $entry) {
                    $handle = $entry['handle'];
                    $name = self::name($handle['tag'], $handle['transaction']);
                    $where[] = $wpdb->prepare('(lock_name=%s AND BINARY token=BINARY %s AND revision=%d)',
                        $name, $handle['incarnation'], $handle['revision']);
                    foreach ($cases as $field => $_) { $cases[$field][] = $wpdb->prepare('WHEN %s THEN %s', $name, $entry['keys'][$field]); }
                }
                $set = array();
                foreach ($cases as $field => $clauses) { $set[] = $field . ' = CASE lock_name ' . implode(' ', $clauses) . ' ELSE ' . $field . ' END'; }
                self::query($db, $wpdb->prepare('UPDATE %i SET ', ultracache_get_locks_table_name())
                    . implode(',', $set) . ' WHERE work_scope IS NULL AND (' . implode(' OR ', $where) . ') AND '
                    . Ultra_Cache_Storage_Lifecycle::request_write_clause());
                return $db->affected_rows;
            });
            if (is_wp_error($result)) { throw new RuntimeException('execution-index-write-failed'); }
            $indexed += $result; $batch = array();
        };
        $result = self::scan('', true, true, null, static function (array $row) use (&$batch, &$indexed, &$compacted, $flush) {
            if (!empty($row['receiptCompactionNeeded'])) {
                $updated = self::record($row['handle'], $row['payload']['phase']);
                if (is_wp_error($updated)) { return $updated; }
                ++$compacted;
                ++$indexed;
                return null;
            }
            $batch[] = array('handle' => $row['handle'], 'keys' => array('record_kind' => self::kind($row['payload'])) + self::work_keys($row['payload']));
            if (count($batch) >= 100) { $flush(); }
            return null;
        }, 'varnish-private-index-scan', false, array('work_scope' => null));
        if (is_wp_error($result) || empty($result['known'])) { return $result; }
        if (null !== $result['result']) { return $result['result']; }
        try { $flush(); }
        catch (Throwable $error) { return new WP_Error('ultracache_private_execution_index', 'Private execution indexing failed.', array('reason' => $error->getMessage())); }
        return array('known' => true, 'indexed' => $indexed, 'compacted' => $compacted);
    }

    /** Stream complete validated work; nested authoritative reads use their own SQL owner. */
    public static function visit_work(callable $visit, $tag = '', $writers_only = false, $connection = null)
    {
        $owner = 'varnish-private-walk-' . ++self::$walk_depth;
        try {
            if (null !== $connection) { self::opaque($connection); }
            return self::scan($tag, true, true, null, $visit, $owner, $writers_only,
                null === $connection ? array() : array('connection' => $connection));
        }
        finally { --self::$walk_depth; }
    }

    private static function scan($tag, $metadata_only, $work_only, ?callable $accept = null, ?callable $visit = null, $owner = self::OWNER, $writers_only = false, array $selector = array())
    {
        return self::run(static function ($db) use ($tag, $metadata_only, $work_only, $accept, $visit, $writers_only, $selector) {
            global $wpdb;
            $evidence = $metadata_only ? '' : ',candidate_payload';
            // The existing type/expiry index separates work from retained
            // evidence. Do not parse all historical payloads inside SQL either.
            $kinds = $writers_only ? $wpdb->prepare('record_kind=%s', self::KIND)
                : ($work_only ? $wpdb->prepare('record_kind IN (%s,%s)', self::KIND, self::EXECUTION)
                    : $wpdb->prepare('record_kind IN (%s,%s,%s)', self::KIND, self::EXECUTION, self::HISTORY));
            $sql = $wpdb->prepare('SELECT lock_name,record_kind,token,payload,work_scope,work_runtime,work_execution,revision,expires_at,candidate_payload IS NOT NULL AS has_candidate'
                . $evidence . ' FROM %i WHERE ' . $kinds . ' AND expires_at=0', ultracache_get_locks_table_name());
            foreach ($selector as $field => $value) {
                if ('connection' === $field) { self::opaque($value); $sql .= $wpdb->prepare(' AND (work_scope=%s OR work_scope IS NULL)', $value); }
                elseif (in_array($field, array('work_scope', 'work_runtime', 'work_execution'), true)) {
                    if (null === $value) { $sql .= ' AND ' . $field . ' IS NULL'; }
                    else { self::opaque($value); $sql .= $wpdb->prepare(' AND ' . $field . '=%s', $value); }
                } else { throw new RuntimeException('invalid-work-selector'); }
            }
            if ('' !== $tag) {
                self::opaque($tag);
                $sql .= $wpdb->prepare(' AND lock_name LIKE %s', $wpdb->esc_like('ultracache_state:private_intent:' . $tag . ':') . '%');
            }
            // A buffered result plus decoded candidates can exhaust the minimal
            // metadata runtime before it closes even one real native execution.
            // Stream the same complete set; never cap it or infer drain from age.
            $result = self::query($db, $sql, $metadata_only ? MYSQLI_USE_RESULT : MYSQLI_STORE_RESULT);
            $rows = array(); $history = array(); $visited = 0; $stopped = null;
            try {
                while ($raw = $result->fetch_assoc()) {
                    $row = self::decode($raw, $metadata_only);
                    if ($work_only && self::terminal($row['payload'])) {
                        // An already retired source may still be retained for
                        // exact finalization. Archive its index classification,
                        // never its evidence, only after validating the row.
                        if (null !== $visit) {
                            $archived = self::run(static function ($archive_db) use ($row) { self::archive($archive_db, $row); });
                            if (is_wp_error($archived)) { $stopped = $archived; break; }
                        } else { $history[] = array('handle' => $row['handle']); }
                        continue;
                    }
                    if ($metadata_only) {
                        unset($row['payload']['details']['reuseCandidate']);
                        $row['metadataOnly'] = true;
                    }
                    if (null !== $accept && !$accept($row)) { continue; }
                    if (null !== $visit) {
                        ++$visited; $stopped = $visit($row);
                        if (null !== $stopped) { break; }
                    } else { $rows[] = $row; }
                }
            }
            finally { $result->free(); }
            foreach ($history as $row) { self::archive($db, $row); }
            return null === $visit ? array('known' => true, 'intents' => $rows)
                : array('known' => true, 'visited' => $visited, 'result' => $stopped);
        }, $owner);
    }

    /** Only acknowledged tombstones expire; an old pending writer never times out. */
    public static function prune($limit = 100)
    {
        return self::run(static function ($db) use ($limit) {
            global $wpdb;
            $now = time();
            $result = self::query($db, $wpdb->prepare('SELECT lock_name,record_kind,token,payload,work_scope,work_runtime,work_execution,revision,expires_at,candidate_payload IS NOT NULL AS has_candidate
                FROM %i WHERE record_kind IN (%s,%s,%s) AND expires_at>0 AND expires_at<=%d ORDER BY expires_at LIMIT %d',
                ultracache_get_locks_table_name(), self::KIND, self::EXECUTION, self::HISTORY, $now, max(1, min(500, (int) $limit))), MYSQLI_USE_RESULT);
            $rows = array();
            try {
                while ($raw = $result->fetch_assoc()) {
                    self::decode($raw, true);
                    unset($raw['payload']); // Deletion uses the exact handle/expiry CAS, never renderer bytes.
                    $rows[] = $raw;
                }
            }
            finally { $result->free(); }
            $removed = 0;
            foreach ($rows as $row) {
                self::query($db, $wpdb->prepare('DELETE FROM %i WHERE lock_name=%s AND record_kind IN (%s,%s,%s)
                    AND BINARY token=BINARY %s AND revision=%d AND expires_at=%d AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
                    ultracache_get_locks_table_name(), $row['lock_name'], self::KIND, self::EXECUTION, self::HISTORY, $row['token'], $row['revision'], $row['expires_at']));
                $removed += $db->affected_rows;
            }
            return $removed;
        });
    }

    private static function run(callable $operation, $owner = self::OWNER)
    {
        try {
            return Ultra_Cache_SQL_Coordination_Connection::with_connection($owner, static function () use ($operation, $owner) {
                $db = Ultra_Cache_SQL_Coordination_Connection::database($owner);
                $ready = self::query($db, 'SELECT ' . Ultra_Cache_Storage_Lifecycle::request_write_clause())->fetch_row();
                if ('1' !== (string) ($ready[0] ?? '')) { throw new RuntimeException('storage-retired'); }
                $result = $operation($db);
                $ready = self::query($db, 'SELECT ' . Ultra_Cache_Storage_Lifecycle::request_write_clause())->fetch_row();
                if ('1' !== (string) ($ready[0] ?? '')) { throw new RuntimeException('storage-retired'); }
                return $result;
            });
        } catch (Ultra_Cache_Varnish_Private_Intent_Revision_Advanced $error) {
            return $error->result();
        } catch (Throwable $error) {
            return new WP_Error('ultracache_private_intent_storage', 'Private cache mutation coordination is unavailable.',
                array('reason' => $error->getMessage()));
        }
    }

    private static function query($db, $sql, $result_mode = MYSQLI_STORE_RESULT)
    {
        global $wpdb;
        // wpdb::prepare protects literal percent signs until wpdb::query's
        // final filter. Our independent connection must perform that same
        // last step, otherwise indexed LIKE owner lookups silently miss.
        $result = @$db->query($wpdb->remove_placeholder_escape($sql), $result_mode);
        if (false === $result) { throw new RuntimeException('sql-failed-' . $db->errno); }
        return $result;
    }

    private static function read_row($db, $name)
    {
        global $wpdb;
        $result = self::query($db, $wpdb->prepare('SELECT lock_name,record_kind,token,payload,candidate_payload,work_scope,work_runtime,work_execution,revision,expires_at,candidate_payload IS NOT NULL AS has_candidate FROM %i WHERE lock_name=%s',
            ultracache_get_locks_table_name(), $name));
        try { $row = $result->fetch_assoc(); } finally { $result->free(); }
        return $row ? self::decode($row) : array('found' => false, 'state' => 'unknown');
    }

    private static function decode(array $row, $metadata_only = false)
    {
        $payload = json_decode($row['payload'], true);
        if (!in_array($row['record_kind'], array(self::KIND, self::EXECUTION, self::HISTORY), true) || !is_array($payload) || 1 !== ($payload['version'] ?? null)
            || self::name($payload['tag'] ?? '', $payload['transaction'] ?? '') !== $row['lock_name']
            || !is_string($row['token']) || !preg_match('/\A[a-f0-9]{32}\z/D', $row['token'])
            || !is_array($payload['runtime'] ?? null) || !is_array($payload['provider'] ?? null)
            || !is_array($payload['details'] ?? null)
            || (self::HISTORY === $row['record_kind'] && !self::terminal($payload))
            || (self::EXECUTION === $row['record_kind'] && 'backend-execution' !== ($payload['operation'] ?? null))
            || !in_array($payload['phase'] ?? null, array('pending', 'begun', 'uncertain', 'persisted', 'rolled-back', 'reconciled', 'acknowledged'), true)
            || !is_int($payload['provider']['expires'] ?? null) || $payload['provider']['expires'] < 1
            || (int) $row['revision'] < 1
            || (int) $row['expires_at'] !== self::expiry($payload)) {
            throw new RuntimeException('intent-record-invalid');
        }
        if (array_key_exists('candidateStorage', $payload)) {
            if (1 !== $payload['candidateStorage'] || array() !== ($payload['details']['reuseCandidate'] ?? null)
                || empty($row['has_candidate'])) { throw new RuntimeException('intent-candidate-storage-invalid'); }
            unset($payload['candidateStorage']);
            if (!$metadata_only) {
                $candidate = json_decode((string) ($row['candidate_payload'] ?? ''), true);
                if (JSON_ERROR_NONE !== json_last_error() || null === $candidate) {
                    throw new RuntimeException('intent-candidate-evidence-invalid');
                }
                $payload['details']['reuseCandidate'] = $candidate;
            }
        } elseif (!empty($row['has_candidate'])) { throw new RuntimeException('intent-candidate-storage-invalid'); }
        if (null !== ($row['work_scope'] ?? null)) {
            foreach (self::work_keys($payload) as $field => $value) {
                if (($row[$field] ?? null) !== $value) { throw new RuntimeException('intent-work-index-invalid'); }
            }
        }
        $compaction_needed = self::compact_receipt_maps($payload['details']);
        return array('found' => true, 'handle' => array('tag' => $payload['tag'], 'transaction' => $payload['transaction'],
            'incarnation' => $row['token'], 'revision' => (int) $row['revision']), 'payload' => $payload,
            'receiptCompactionNeeded' => $compaction_needed);
    }

    private static function terminal(array $payload)
    {
        return 'acknowledged' === $payload['phase']
            && (('provider-mutation' === $payload['operation'] && true === ($payload['details']['nativeGcComplete'] ?? null))
                || ('backend-execution' === $payload['operation'] && true === ($payload['details']['producerExecutionEnded'] ?? null)));
    }

    private static function kind(array $payload)
    {
        return self::terminal($payload) ? self::HISTORY
            : ('backend-execution' === $payload['operation'] ? self::EXECUTION : self::KIND);
    }

    /** Opaque lookup keys, stored atomically with the row; never lifecycle or native proof. */
    private static function work_keys(array $payload)
    {
        $connection = $payload['details']['connectionIdentity'] ?? '';
        if (!is_string($connection) || !preg_match('/\A[a-f0-9]{64}\z/D', $connection)) { $connection = ''; }
        $request = $payload['details']['backendRequestId'] ?? ($payload['details']['nativeExecution']['requestId'] ?? '');
        return array('work_scope' => $connection,
            'work_runtime' => hash('sha256', serialize(array($connection, $payload['runtime']))),
            'work_execution' => '' !== $connection && is_string($request) && preg_match('/\A[a-f0-9]{64}\z/D', $request)
                ? hash('sha256', $connection . '|' . $request) : '');
    }

    /** Change only the work index after real terminal proof; exact source/CAS stays intact. */
    private static function archive($db, array $row)
    {
        global $wpdb;
        $handle = $row['handle'];
        self::query($db, $wpdb->prepare('UPDATE %i SET record_kind=%s WHERE lock_name=%s AND record_kind IN (%s,%s)
            AND BINARY token=BINARY %s AND revision=%d AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            ultracache_get_locks_table_name(), self::HISTORY, self::name($handle['tag'], $handle['transaction']),
            self::KIND, self::EXECUTION, $handle['incarnation'], $handle['revision']));
        if (1 !== $db->affected_rows) {
            $current = self::read_row($db, self::name($handle['tag'], $handle['transaction']));
            if (empty($current['found']) || $current['handle'] !== $handle || !self::terminal($current['payload'])) {
                throw new RuntimeException('intent-archive-cas-conflict');
            }
        }
    }

    private static function encode(array $payload)
    {
        self::compact_receipt_maps($payload['details']);
        // The same atomic row/CAS owns metadata and evidence. A metadata scan
        // does not fetch, parse or copy renderer data just to inspect liveness.
        if (isset($payload['details']['reuseCandidate'])) {
            $payload['details']['reuseCandidate'] = array();
            $payload['candidateStorage'] = 1;
        }
        $encoded = wp_json_encode($payload);
        if (!is_string($encoded)) { throw new RuntimeException('intent-encoding-failed'); }
        return $encoded;
    }

    /** A stored transaction receipt is not a snapshot of every other native owner. */
    private static function compact_receipt_maps(array &$details)
    {
        $changed = false;
        foreach (array('native', 'nativeCompletions', 'scopeCompletions') as $field) {
            if (!isset($details[$field]) || !is_array($details[$field])) { continue; }
            foreach ($details[$field] as $endpoint => $context) {
                if (!is_array($context)) { continue; }
                foreach (array('unsettledExecutions', 'scopeMutations') as $census) {
                    if (array_key_exists($census, $context)) {
                        unset($details[$field][$endpoint][$census]); $changed = true;
                    }
                }
            }
        }
        return $changed;
    }

    private static function encode_candidate(array $payload)
    {
        if (!isset($payload['details']['reuseCandidate'])) { return ''; }
        $encoded = wp_json_encode($payload['details']['reuseCandidate']);
        if (!is_string($encoded)) { throw new RuntimeException('intent-candidate-encoding-failed'); }
        return $encoded;
    }

    private static function expiry(array $payload)
    {
        if ('acknowledged' !== $payload['phase'] || false === ($payload['details']['nativeGcComplete'] ?? true)) { return 0; }
        if ('backend-execution' === $payload['operation']) {
            $ended = $payload['details']['backendExecutionRetiredAt'] ?? null;
            if (isset($payload['details']['reuseCandidate']) && true !== ($payload['details']['reuseCandidateSettled'] ?? null)) {
                $until = $payload['details']['reuseFinalizationDeadline'] ?? null;
                return true === ($payload['details']['producerExecutionEnded'] ?? null)
                    && true === ($payload['details']['executionDrained']['phpEnded'] ?? null)
                    && is_int($ended) && $ended > 0 && is_int($until) && $until > 0 ? $until : 0;
            }
            return true === ($payload['details']['producerExecutionEnded'] ?? null)
                && true === ($payload['details']['executionDrained']['phpEnded'] ?? null) && is_int($ended) && $ended > 0 ? $ended : 0;
        }
        $ended = $payload['details']['eventInvalidatedAt'] ?? null;
        return is_int($ended) && $ended > 0 ? $ended : 0;
    }

    private static function same_owner(array $row, $operation, array $runtime, array $provider, array $details = array())
    {
        $existing = $row['payload'];
        if ($existing['operation'] !== $operation || $existing['runtime'] !== $runtime || $existing['provider'] !== $provider) {
            throw new RuntimeException('intent-owner-conflict');
        }
        foreach ($details as $field => $value) {
            if (!array_key_exists($field, $existing['details']) || $existing['details'][$field] !== $value) {
                throw new RuntimeException('intent-owner-context-conflict');
            }
        }
        return $row;
    }

    private static function opaque($value)
    {
        if (!is_string($value) || !preg_match('/\A[a-f0-9]{64}\z/D', $value)) { throw new RuntimeException('invalid-intent-identity'); }
    }

    private static function name($tag, $transaction)
    {
        self::opaque($tag); self::opaque($transaction);
        return 'ultracache_state:private_intent:' . $tag . ':' . $transaction;
    }
}
