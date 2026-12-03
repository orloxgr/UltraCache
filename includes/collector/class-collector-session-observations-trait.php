<?php
/** Private source observations, never public-object approvals. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Collector_Session_Observations_Trait
{
    public static function create_session_observation(string $url, string $settings_identity, string $source_kind = 'observed')
    {
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $settings_identity)) {
            return self::failure('session_settings', 'The session source settings identity is invalid.');
        }
        if (!in_array($source_kind, array('native', 'observed'), true)) {
            return self::failure('session_kind', 'The session source kind is invalid.');
        }
        $row = array('observation_key' => bin2hex(random_bytes(32)), 'owner_key' => bin2hex(random_bytes(32)),
            'url_hash' => hash('sha256', $url), 'page_url' => $url, 'settings_identity' => $settings_identity,
            'source_kind' => $source_kind, 'source_state' => 'pending', 'body_facts' => '', 'session_facts' => '', 'created_at' => time());
        $saved = self::insert_rows('session_observations', array($row), 'observation_key');
        return is_wp_error($saved) ? $saved : $row;
    }

    public static function read_session_observation(string $key)
    {
        global $wpdb;
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $key)) { return self::failure('session_key', 'Invalid session source key.'); }
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        $table = self::tables()['session_observations'];
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE observation_key=%s', $table, $key), ARRAY_A);
        if ('' !== (string) $wpdb->last_error) { return self::failure('session_read'); }
        return $row ?: self::failure('session_missing', 'The private session source owner no longer exists.');
    }

    /** Atomically consume one signed source attempt; replay cannot replace its evidence. */
    public static function claim_session_observation(array $row)
    {
        $table = self::tables()['session_observations'];
        $changed = Ultra_Cache_Storage_Lifecycle::update_current_row($table, array('source_state' => 'observing'),
            array('observation_key' => $row['observation_key'], 'owner_key' => $row['owner_key'],
                'settings_identity' => $row['settings_identity'], 'source_state' => 'pending'), 'session_source_claim');
        return is_wp_error($changed) ? $changed : ($changed === 1 ? true : self::failure('session_claim', 'The session source attempt was already consumed.'));
    }

    /** Native close runs after WP shutdown: prepare now on the existing WP connection. */
    public static function prepare_session_observation_sink(array $row): Closure
    {
        global $wpdb;
        $connection = $wpdb->dbh;
        if (!$connection instanceof mysqli) { throw new RuntimeException('The session source requires the existing native WordPress SQL connection.'); }
        $table = self::tables()['session_observations'];
        $fence = Ultra_Cache_Storage_Lifecycle::request_write_clause();
        $statements = array(); $payloads = array('body_facts' => '', 'session_facts' => '');
        foreach (array_keys($payloads) as $column) {
            $statement = $connection->prepare("UPDATE `{$table}` SET {$column}=? WHERE observation_key=? AND owner_key=? AND settings_identity=? AND source_state='observing' AND {$fence}");
            if (!$statement || !$statement->bind_param('ssss', $payloads[$column], $row['observation_key'], $row['owner_key'], $row['settings_identity'])) {
                throw new RuntimeException('The session source SQL sink could not be prepared.');
            }
            $statements[$column] = $statement;
        }
        return static function (string $column, array $facts) use ($statements, &$payloads): void {
            if (!isset($statements[$column])) { throw new RuntimeException('Unknown session source evidence kind.'); }
            $payloads[$column] = json_encode($facts, JSON_THROW_ON_ERROR);
            // UPDATE only: purge/reset cannot resurrect a deleted observation.
            // Every close appends an event; final body evidence is written once.
            // Zero changed rows means the claimed owner/fence no longer matches.
            if (!$statements[$column]->execute() || $statements[$column]->affected_rows !== 1) {
                throw new RuntimeException('The session source SQL sink or its current owner is unavailable.');
            }
        };
    }
}
