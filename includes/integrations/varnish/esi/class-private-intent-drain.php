<?php
/** Execution-drain observations for the existing private-mutation journal. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-private-intents.php';

final class Ultra_Cache_Varnish_Private_Intent_Drain
{
    private const OWNER = 'private-intent-drain';

    /**
     * Observe the recorded producer only. Unrelated application/SQL executions
     * cannot hold a fragment fill. Actual writes invalidate their own tags.
     */
    public static function observe(array $handle)
    {
        try {
            $row = self::current($handle);
            $runtime = ultracache_native_worker_runtime_active($row['payload']['runtime']);
            if (true === $runtime) { return self::result('pending', 'php-active', $row); }
            if (false !== $runtime) { return self::result('unknown', 'php-owner-unknown', $row); }

            return Ultra_Cache_SQL_Coordination_Connection::with_connection(self::OWNER, static function () use ($row) {
                global $wpdb;
                $provider = $row['payload']['provider'];
                // This marker was acquired on the producer's actual connection
                // and verified when its journal entry was created. A process-list
                // census cannot establish ownership of any other SQL session.
                $db = Ultra_Cache_SQL_Coordination_Connection::database(self::OWNER);
                $query = $wpdb->remove_placeholder_escape($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $provider['marker']));
                $result = $db->query($query);
                if (false === $result) { throw new RuntimeException('producer-sql-marker-unavailable'); }
                try { $owner = $result->fetch_row(); } finally { $result->free(); }
                if (!is_array($owner) || count($owner) !== 1) { throw new RuntimeException('producer-sql-marker-unproven'); }
                if (null !== $owner[0]) {
                    if ((int) $owner[0] !== $provider['connectionId']) { throw new RuntimeException('producer-sql-marker-owner-changed'); }
                    return self::result('pending', 'producer-database-session-active', $row);
                }
                $current = self::current($row['handle']);
                $runtime = ultracache_native_worker_runtime_active($current['payload']['runtime']);
                if (true === $runtime) { return self::result('pending', 'php-active', $current); }
                if (false !== $runtime) { return self::result('unknown', 'php-owner-unknown', $current); }
                return self::result('drained', 'producer-execution-ended', $current,
                    array('phpEnded' => true, 'connectionId' => $provider['connectionId'], 'producerSqlEnded' => true));
            });
        } catch (Ultra_Cache_Varnish_Private_Intent_Revision_Advanced $error) {
            return $error->result();
        } catch (Throwable $error) {
            return array('known' => false, 'state' => 'unknown', 'reason' => $error->getMessage());
        }
    }

    private static function current(array $handle)
    {
        $row = Ultra_Cache_Varnish_Private_Intents::read($handle['tag'] ?? '', $handle['transaction'] ?? '');
        if (is_wp_error($row) || empty($row['found'])) { throw new RuntimeException('intent-unavailable'); }
        Ultra_Cache_Varnish_Private_Intents::check_advanced_revision($handle, $row);
        if (!is_string($handle['incarnation'] ?? null) || !is_int($handle['revision'] ?? null)
            || !hash_equals($row['handle']['incarnation'], $handle['incarnation'])
            || $row['handle']['revision'] !== $handle['revision']) { throw new RuntimeException('intent-handle-stale'); }
        if ('acknowledged' === $row['payload']['phase']) { throw new RuntimeException('intent-already-acknowledged'); }
        return $row;
    }

    private static function result($state, $reason, array $row, array $facts = array())
    {
        return array('known' => 'unknown' !== $state, 'state' => $state, 'reason' => $reason,
            'handle' => $row['handle'], 'facts' => $facts);
    }
}
