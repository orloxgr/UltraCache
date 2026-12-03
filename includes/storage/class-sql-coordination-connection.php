<?php
/** Transaction-independent, operation-owned SQL connections for coordination. */
defined('ABSPATH') || exit;

if (!class_exists('Ultra_Cache_SQL_Coordination_Connection', false)) {
    final class Ultra_Cache_SQL_Coordination_Connection
    {
        private static $connections = array();
        private static $depth = array();

        /** No connection is opened until the operation actually needs SQL. */
        public static function with_connection($owner, callable $operation)
        {
            self::validate_owner($owner);
            self::$depth[$owner] = 1 + (self::$depth[$owner] ?? 0);
            try { return $operation(); }
            finally {
                if (0 === --self::$depth[$owner]) {
                    unset(self::$depth[$owner]);
                    $database = self::$connections[$owner] ?? null;
                    unset(self::$connections[$owner]);
                    if ($database instanceof mysqli) {
                        try { $database->close(); } catch (Throwable $ignored) {}
                    }
                }
            }
        }

        /** Return only a connection owned by an active explicit operation. */
        public static function database($owner)
        {
            global $wpdb;
            self::validate_owner($owner);
            if (empty(self::$depth[$owner])) { throw new RuntimeException('No SQL coordination operation owns this connection.'); }
            if (isset(self::$connections[$owner])) { return self::$connections[$owner]; }
            if (!extension_loaded('mysqli') || !($wpdb instanceof wpdb)
                || !defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASSWORD') || !defined('DB_NAME')) {
                throw new RuntimeException('Native MySQL is unavailable for SQL coordination.');
            }
            $host = $wpdb->parse_db_host(DB_HOST);
            if (false === $host) { throw new RuntimeException('The WordPress database host could not be parsed for SQL coordination.'); }
            [$name, $port, $socket, $ipv6] = $host;
            if ($ipv6 && extension_loaded('mysqlnd')) { $name = '[' . $name . ']'; }
            $database = mysqli_init();
            try {
                if (!@$database->real_connect($name, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket,
                    defined('MYSQL_CLIENT_FLAGS') ? MYSQL_CLIENT_FLAGS : 0)) {
                    throw new RuntimeException($database->connect_error ?: 'SQL coordination database connection failed.');
                }
                if (!$database->set_charset('utf8mb4')) { throw new RuntimeException($database->error); }
                // This is our new private session, never the application's
                // connection. Statement acknowledgements must be committed
                // even when the server's global autocommit default differs.
                if (!$database->autocommit(true)) { throw new RuntimeException($database->error); }
                self::$connections[$owner] = $database;
                return $database;
            } catch (Throwable $error) {
                try { $database->close(); } catch (Throwable $ignored) {}
                throw $error;
            }
        }

        private static function validate_owner($owner)
        {
            if (!is_string($owner) || !preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $owner)) {
                throw new InvalidArgumentException('Invalid SQL coordination connection owner.');
            }
        }
    }
}
