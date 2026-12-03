<?php
/** Durable fallback invalidation intent, independent of caller transactions. */
defined('ABSPATH') || exit;
if (!class_exists('Ultra_Cache_SQL_Coordination_Connection', false)) {
    require_once dirname(__DIR__) . '/storage/class-sql-coordination-connection.php';
}
if (!class_exists('Ultra_Cache_Object_Cache_Recovery_Store', false)) {
    final class Ultra_Cache_Object_Cache_Recovery_Store {
        private static $error = '';
        private static $revision = 0;
        private static $incarnation = '';
        private static $retired = false;
        private static $errno = 0;
        const SCHEMA_OPTION = 'ultracache_object_recovery_schema';
        public static function error() { return self::$error; }
        public static function revision() { return self::$revision; }
        public static function incarnation() { return self::$incarnation; }
        public static function retired() { return self::$retired; }
        public static function table($owner = '') {
            global $wpdb;
            self::$error = ''; self::$retired = false;
            if ((defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) || !($wpdb instanceof wpdb)) {
                self::$error = 'The WordPress database is unavailable for object-cache recovery.'; return '';
            }
            $table = '' === $owner ? $wpdb->prefix . 'ultracache_object_recovery' : (string) $owner;
            $base = (string) ($wpdb->base_prefix ?? $wpdb->prefix);
            if (!preg_match('/\A[A-Za-z0-9_]+\z/D', $table)
                || !preg_match('/\A' . preg_quote($base, '/') . '(?:[1-9][0-9]*_)?ultracache_object_recovery\z/D', $table)) {
                self::$error = 'Object-cache recovery table is outside the configured WordPress owner.'; return '';
            }
            return $table;
        }
        /** Setup only; early cache operations never create tables or read options. */
        public static function ensure_schema($initialize = false) {
            global $wpdb;
            $table = self::table(); if ('' === $table) { return false; }
            if (!$initialize) {
                if ('2' === (string) get_option(self::SCHEMA_OPTION, '')) { return true; }
                self::$error = 'Object-cache recovery storage has not been initialized.'; return false;
            }
            $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
                recovery_identity char(64) NOT NULL,
                primary_backend varchar(8) NOT NULL,
                fallback_backend varchar(8) NOT NULL,
                recovery_state varchar(5) NOT NULL,
                recovery_interval char(40) NOT NULL DEFAULT '',
                recovery_revision bigint unsigned NOT NULL DEFAULT 0,
                recovery_incarnation char(32) NOT NULL,
                updated_at bigint unsigned NOT NULL,
                PRIMARY KEY (recovery_identity)
            ) ENGINE=InnoDB " . ultracache_sql_charset_collate();
            $suppressed = $wpdb->suppress_errors(true);
            try {
                if (false === $wpdb->query($sql)) { self::$error = (string) $wpdb->last_error; return false; }
                // The common clean revision creates this table; old payloads are
                // not imported. Verify the actual required field before readiness.
                if (false === $wpdb->query("SELECT recovery_incarnation FROM `{$table}` LIMIT 0")) { self::$error = (string) $wpdb->last_error; return false; }
                update_option(self::SCHEMA_OPTION, '2', false);
                if ('2' !== (string) get_option(self::SCHEMA_OPTION, '')) {
                    self::$error = 'Recovery schema exists but its revision could not be saved.'; return false;
                }
                return true;
            } finally { $wpdb->suppress_errors($suppressed); }
        }
        /** No cache calls, application transactions, wpdb filters or fatal DB bail. */
        private static function database() {
            return Ultra_Cache_SQL_Coordination_Connection::database('object-cache-recovery');
        }
        /** Keep independence from application transactions without an idle second session. */
        private static function with_connection(callable $operation) {
            return Ultra_Cache_SQL_Coordination_Connection::with_connection('object-cache-recovery', $operation);
        }
        private static function query($sql) {
            self::$errno = 0;
            try {
                $database = self::database(); $result = @$database->query($sql);
                if (false === $result) { throw new RuntimeException($database->error ?: 'Object-cache recovery SQL failed.'); }
                return $result;
            } catch (Throwable $error) {
                self::$error = $error->getMessage();
                try { self::$errno = isset($database) ? $database->errno : 0; } catch (Throwable $ignored) {}
                return false;
            }
        }

        /** The generated early runtime carries this same SQL-owned contract. */
        private static function storage_context($table, $storage) {
            if (null === $storage && defined('ULTRACACHE_STORAGE_INCARNATION') && class_exists('Ultra_Cache_Storage_Lifecycle', false)) {
                $storage = array('revision' => Ultra_Cache_Storage_Lifecycle::REVISION, 'incarnation' => ULTRACACHE_STORAGE_INCARNATION);
            }
            if (!is_array($storage) || !is_int($storage['revision'] ?? null) || $storage['revision'] < 1
                || !preg_match('/\A[a-f0-9]{32}\z/D', (string) ($storage['incarnation'] ?? ''))) {
                self::retire(); return false;
            }
            $authority = substr($table, 0, -strlen('object_recovery')) . 'storage_lifecycle';
            $match = "singleton=1 AND storage_revision={$storage['revision']} AND incarnation='{$storage['incarnation']}' AND status='ready'";
            return array('table' => $authority, 'match' => $match, 'clause' => "EXISTS (SELECT 1 FROM `{$authority}` WHERE {$match})");
        }

        private static function retire() {
            self::$retired = true;
            self::$error = 'This object-cache request belongs to storage that has been reset or removed.';
        }

        /** False means observed retirement; null preserves real native failures. */
        private static function storage_current(array $context) {
            $result = self::query('SELECT ' . $context['clause']);
            if (false !== $result) {
                try { $row = $result->fetch_row(); return '1' === (string) ($row[0] ?? ''); }
                finally { $result->free(); }
            }
            if (1146 !== self::$errno) { return null; }
            // Only a native missing-table error plus a successful metadata
            // observation establishes absence; permission/connection loss do not.
            $result = self::query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='{$context['table']}'");
            if (false === $result) { return null; }
            try { $row = $result->fetch_row(); return '0' === (string) ($row[0] ?? '') ? false : null; }
            finally { $result->free(); }
        }

        private static function transition_failure(array $context) {
            $cause = self::$error;
            if (false === self::storage_current($context)) { self::retire(); }
            elseif ('' !== $cause) { self::$error = $cause; }
            return false;
        }

        public static function read($identity, $owner = '', $storage = null) {
            return self::with_connection(static fn() => self::read_owned_operation($identity, $owner, $storage));
        }

        private static function read_owned_operation($identity, $owner, $storage) {
            $table = self::table($owner); if ('' === $table) { return false; }
            if (!preg_match('/\A[a-f0-9]{64}\z/D', (string) $identity)) { self::$error = 'Invalid recovery identity.'; return false; }
            $context = self::storage_context($table, $storage); if (false === $context) { return false; }
            $result = self::query("SELECT r.recovery_identity,r.recovery_state,r.recovery_interval,r.recovery_revision,r.recovery_incarnation FROM `{$context['table']}` storage
                LEFT JOIN `{$table}` r ON r.recovery_identity='{$identity}' WHERE storage.{$context['match']}");
            if (false === $result) { return self::transition_failure($context); }
            try {
                $row = $result->fetch_assoc();
                if (null === $row) { self::retire(); return false; }
                if (null === $row['recovery_identity']) { return array('state' => 'clean', 'interval' => '', 'revision' => 0, 'incarnation' => '', 'found' => false); }
                if (!preg_match('/\A[a-f0-9]{32}\z/D', (string) $row['recovery_incarnation'])
                    || !in_array($row['recovery_state'], array('clean', 'dirty'), true)
                    || ('' !== $row['recovery_interval'] && !preg_match('/\A[a-f0-9]{40}\z/D', $row['recovery_interval']))) {
                    self::$error = 'Object-cache recovery record is incomplete.'; return false;
                }
                return array('state' => $row['recovery_state'], 'interval' => $row['recovery_interval'],
                    'revision' => (int) $row['recovery_revision'], 'incarnation' => $row['recovery_incarnation'], 'found' => true);
            } finally { $result->free(); }
        }
        /** The native backend mutation/recovery lock owns the transition. */
        public static function write($identity, $primary, $fallback, $state, $interval, $owner = '', $advance = false, $storage = null) {
            return self::with_connection(static fn() => self::write_owned_operation(
                $identity, $primary, $fallback, $state, $interval, $owner, $advance, $storage));
        }

        private static function write_owned_operation($identity, $primary, $fallback, $state, $interval, $owner, $advance, $storage) {
            $table = self::table($owner); if ('' === $table) { return false; }
            $backends = array('redis', 'apcu', 'sqlite', 'disk', 'none');
            if (!preg_match('/\A[a-f0-9]{64}\z/D', (string) $identity)
                || !in_array($primary, $backends, true) || !in_array($fallback, $backends, true)
                || !in_array($state, array('clean', 'dirty'), true)
                || ('' !== $interval && !preg_match('/\A[a-f0-9]{40}\z/D', (string) $interval))) {
                self::$error = 'Invalid recovery transition.'; return false;
            }
            $context = self::storage_context($table, $storage); if (false === $context) { return false; }
            $advance = $advance ? 1 : 0;
            $initial = ('dirty' === $state ? 1 : 0) + $advance;
            // This private connection is independent of application transactions.
            // Hold the row until its exact incarnation/revision are captured;
            // concurrent DROP/reset must not turn a later SELECT into an ack for
            // a different row. No transaction is added to individual cache gets.
            $begun = false;
            try {
                $incarnation = bin2hex(random_bytes(16));
                if (false === self::query('START TRANSACTION')) { return false; }
                $begun = true;
                $written = self::query("INSERT INTO `{$table}` (recovery_identity,primary_backend,fallback_backend,recovery_state,recovery_interval,recovery_revision,recovery_incarnation,updated_at)
                    SELECT '{$identity}','{$primary}','{$fallback}','{$state}','{$interval}',{$initial},'{$incarnation}'," . time() . " WHERE {$context['clause']}
                    ON DUPLICATE KEY UPDATE recovery_revision=recovery_revision+IF(recovery_state='clean' AND VALUES(recovery_state)='dirty',1,0)+{$advance},
                    primary_backend=VALUES(primary_backend),fallback_backend=VALUES(fallback_backend),
                    recovery_state=VALUES(recovery_state),recovery_interval=VALUES(recovery_interval),updated_at=VALUES(updated_at)");
                if (false === $written) { return self::transition_failure($context); }
                if (0 === self::database()->affected_rows) {
                    $current = self::storage_current($context);
                    if (false === $current) { self::retire(); return false; }
                    if (null === $current) { return false; }
                }
                $result = self::query("SELECT recovery_incarnation,recovery_revision FROM `{$table}` WHERE recovery_identity='{$identity}'");
                if (false === $result) { return false; }
                try { $row = $result->fetch_assoc(); } finally { $result->free(); }
                if (!$row || !preg_match('/\A[a-f0-9]{32}\z/D', (string) $row['recovery_incarnation'])) {
                    self::$error = 'The exact recovery transition could not be acknowledged.'; return false;
                }
                if (false === self::query('COMMIT')) { return false; }
                $begun = false;
                self::$incarnation = $row['recovery_incarnation'];
                self::$revision = (int) $row['recovery_revision'];
                return true;
            } catch (Throwable $error) { self::$error = $error->getMessage(); return false; }
            finally {
                if ($begun) {
                    $cause = self::$error;
                    self::query('ROLLBACK');
                    self::$error = $cause;
                }
            }
        }
    }
}
