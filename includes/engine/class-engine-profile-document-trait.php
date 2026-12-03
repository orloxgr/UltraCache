<?php
if (!defined('ABSPATH')) { exit; }

/** Private report references, immutable documents and packet-sized binary parts. */
trait Ultra_Cache_Engine_Profile_Document_Trait
{
    private $private_profile_storage_retired = false;

    private static function private_profile_table_names()
    {
        global $wpdb;
        return array('heads' => $wpdb->prefix . 'ultracache_profile_refs',
            'documents' => $wpdb->prefix . 'ultracache_profile_documents', 'parts' => $wpdb->prefix . 'ultracache_profile_parts');
    }

    /** Only the common activation/storage lifecycle creates report schemas. */
    public static function ensure_private_profile_schema($force = false)
    {
        global $wpdb;
        if ((defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) || !($wpdb instanceof wpdb)) { return false; }
        if (!$force && '1' === (string) get_option('ultracache_profile_schema', '')) { return true; }
        $tables = self::private_profile_table_names();
        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) { return false; }
        $collation = ultracache_sql_charset_collate();
        dbDelta("CREATE TABLE {$tables['heads']} (
            profile_key varchar(64) NOT NULL DEFAULT '',
            document_id char(32) NOT NULL,
            updated_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (profile_key),
            KEY document_id (document_id),
            KEY updated_at (updated_at)
        ) ENGINE=InnoDB {$collation};");
        dbDelta("CREATE TABLE {$tables['documents']} (
            document_id char(32) NOT NULL,
            part_count bigint(20) unsigned NOT NULL DEFAULT 0,
            byte_count bigint(20) unsigned NOT NULL,
            body_sha256 char(64) NOT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (document_id)
        ) ENGINE=InnoDB {$collation};");
        dbDelta("CREATE TABLE {$tables['parts']} (
            document_id char(32) NOT NULL,
            part_number bigint(20) unsigned NOT NULL,
            body longblob NOT NULL,
            PRIMARY KEY  (document_id,part_number)
        ) ENGINE=InnoDB {$collation};");
        foreach ($tables as $table) {
            if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) { return false; }
        }
        update_option('ultracache_profile_schema', '1', false);
        if ('1' !== (string) get_option('ultracache_profile_schema', '')) { return false; }
        return true;
    }

    private function private_profile_tables()
    {
        global $wpdb;
        if ($this->private_profile_storage_retired || (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) || !($wpdb instanceof wpdb)
            || '1' !== (string) get_option('ultracache_profile_schema', '')) { return array(); }
        return self::private_profile_table_names();
    }

    /** A revoked storage generation is normal cancellation, not a storage fault. */
    private function private_profile_mutation_cancelled($affected)
    {
        global $wpdb;
        $cause = (string) $wpdb->last_error;
        if (0 === $affected && false === Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            $this->private_profile_storage_retired = true;
            return true;
        }
        if ('' !== $cause) { $wpdb->last_error = $cause; }
        return false;
    }

    private function save_private_profile_record(array $profile, $run_id, $context)
    {
        global $wpdb;
        $this->private_profile_storage_retired = false;
        $tables = $this->private_profile_tables();
        if (!$tables) {
            if (!$this->private_profile_mutation_cancelled(0)) { $this->record_store_profile_storage_failure('schema', $context, (string) $wpdb->last_error); }
            return false;
        }
        $json = wp_json_encode($profile);
        if (!is_string($json)) { $this->record_store_profile_storage_failure('encoding', $context); return false; }
        $packet = (int) $wpdb->get_var('SELECT @@max_allowed_packet');
        if ($packet <= 0 || '' !== $wpdb->last_error) { $this->record_store_profile_storage_failure('packet_capacity', $context, (string) $wpdb->last_error); return false; }
        $id = bin2hex(random_bytes(16)); $owner = 'uc-profdoc-' . $id;
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $owner))) {
            $this->record_store_profile_storage_failure('document_owner', $context, (string) $wpdb->last_error); return false;
        }
        $suppressed = $wpdb->suppress_errors(true);
        try {
            $fence = Ultra_Cache_Storage_Lifecycle::request_write_clause();
            $created = $wpdb->query($wpdb->prepare('INSERT INTO %i (document_id,part_count,byte_count,body_sha256,created_at) SELECT %s,0,%d,%s,%d WHERE ' . $fence,
                $tables['documents'], $id, strlen($json), hash('sha256', $json), time()));
            if ($this->private_profile_mutation_cancelled($created)) { return false; }
            if (1 !== $created) { throw new RuntimeException('document_create'); }
            $part = 0; $offset = 0;
            $insert = static fn($body, $number) => $wpdb->prepare(
                'INSERT INTO %i (document_id,part_number,body) SELECT document_id,%d,%s FROM %i WHERE document_id=%s AND IS_USED_LOCK(%s)=CONNECTION_ID() AND ' . $fence,
                $tables['parts'], $number, $body, $tables['documents'], $id, $owner);
            // SQL escaping can double every raw byte. This follows the actual
            // packet boundary, not an application report-size/row-count cap.
            $capacity = intdiv($packet - strlen($insert('', PHP_INT_MAX)) - 1, 2);
            if ($capacity < 1) { throw new RuntimeException('packet_capacity'); }
            while ($offset < strlen($json)) {
                $body = substr($json, $offset, $capacity);
                $written = $wpdb->query($insert($body, $part));
                if ($this->private_profile_mutation_cancelled($written)) { return false; }
                if (1 !== $written) { throw new RuntimeException('document_part_save'); }
                $offset += strlen($body); ++$part;
            }
            $finalized = $wpdb->query($wpdb->prepare('UPDATE %i SET part_count=%d WHERE document_id=%s AND IS_USED_LOCK(%s)=CONNECTION_ID() AND ' . $fence,
                $tables['documents'], $part, $id, $owner));
            if ($this->private_profile_mutation_cancelled($finalized)) { return false; }
            if (1 !== $finalized) { throw new RuntimeException('document_finalize'); }
            $keys = array(''); if ('' !== $run_id) { $keys[] = $run_id; }
            $rows = array(); $now = time();
            foreach ($keys as $key) { $rows[] = $wpdb->prepare('SELECT %s AS profile_key,document_id,%d AS updated_at FROM %i WHERE document_id=%s AND IS_USED_LOCK(%s)=CONNECTION_ID() AND ' . $fence, $key, $now, $tables['documents'], $id, $owner); }
            // Both references publish atomically. A lost/reconnected owner
            // cannot publish parts already reclaimed as an abandoned document.
            $saved = $wpdb->query('INSERT INTO `' . $tables['heads'] . '` (profile_key,document_id,updated_at) '
                . 'SELECT profile_key,document_id,updated_at FROM (' . implode(' UNION ALL ', $rows) . ') AS selected_profiles WHERE 1 ON DUPLICATE KEY UPDATE document_id=VALUES(document_id),updated_at=VALUES(updated_at)');
            if ($this->private_profile_mutation_cancelled($saved)) { return false; }
            if (false === $saved || 0 === $saved) { throw new RuntimeException('profile_publish'); }
            return true;
        } catch (Throwable $error) {
            if ($this->private_profile_mutation_cancelled(0)) { return false; }
            $this->record_store_profile_storage_failure($error->getMessage(), $context, (string) $wpdb->last_error);
            return false;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $owner));
            $wpdb->suppress_errors($suppressed);
        }
    }

    /** One indexed join selects one complete report and its immutable parts. */
    private function read_private_profile_record($key)
    {
        global $wpdb;
        $tables = $this->private_profile_tables(); if (!$tables) { return array(); }
        $suppressed = $wpdb->suppress_errors(true);
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT h.updated_at,d.part_count,d.byte_count,d.body_sha256,p.part_number,p.body FROM %i h JOIN %i d ON d.document_id=h.document_id LEFT JOIN %i p ON p.document_id=d.document_id WHERE h.profile_key=%s AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause() . ' ORDER BY p.part_number',
                $tables['heads'], $tables['documents'], $tables['parts'], $key), ARRAY_A);
        } finally { $wpdb->suppress_errors($suppressed); }
        if ('' !== $wpdb->last_error) {
            if (!$this->private_profile_mutation_cancelled(0)) { $this->record_store_profile_storage_failure('document_read', 'read', (string) $wpdb->last_error); }
            return array();
        }
        if (!$rows) { return array(); }
        $json = '';
        foreach ($rows as $i => $row) {
            if ((int) $row['part_number'] !== $i || !is_string($row['body'])) { $this->record_store_profile_storage_failure('document_incomplete', 'read'); return array(); }
            $json .= $row['body'];
        }
        if (count($rows) !== (int) $rows[0]['part_count'] || strlen($json) !== (int) $rows[0]['byte_count'] || hash('sha256', $json) !== $rows[0]['body_sha256']) {
            $this->record_store_profile_storage_failure('document_incomplete', 'read'); return array();
        }
        $profile = json_decode($json, true);
        if (!is_array($profile)) { $this->record_store_profile_storage_failure('document_encoding', 'read'); return array(); }
        return array('payload' => array('profile' => $profile), 'updatedAt' => (int) $rows[0]['updated_at']);
    }

    private function cleanup_private_profile_documents()
    {
        global $wpdb;
        $tables = $this->private_profile_tables(); if (!$tables) { return false; }
        // Evaluate real connection ownership in the deleting statement. No
        // PHP-sized orphan registry or one query per document is required.
        return false !== $wpdb->query($wpdb->prepare(
            'DELETE d,p FROM %i d LEFT JOIN %i h ON h.document_id=d.document_id LEFT JOIN %i p ON p.document_id=d.document_id WHERE h.profile_key IS NULL AND IS_FREE_LOCK(CONCAT(%s,d.document_id))=1 AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            $tables['documents'], $tables['heads'], $tables['parts'], 'uc-profdoc-'));
    }
}
