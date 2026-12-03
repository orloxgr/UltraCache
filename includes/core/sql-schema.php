<?php
/** One MySQL/MariaDB text encoding for every UltraCache-owned SQL schema. */
if (!defined('ABSPATH')) { exit; }

function ultracache_sql_charset_collate()
{
    return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
}

/** Schema lifecycle only: preserve rows/indexes and repair existing column overrides. */
function ultracache_normalize_owned_sql_collations()
{
    global $wpdb;
    $tables = array();
    foreach (ultracache_owned_custom_table_basenames() as $basename) {
        // The lifecycle ownership inventory also covers retained/retired tables;
        // it is broader than the runtime query allowlist. Never use a prefix scan.
        $table = $wpdb->prefix . $basename;
        if (!preg_match('/\A[A-Za-z0-9_]+\z/D', $table)) {
            return new WP_Error('ultracache_schema_collation_table', 'An owned SQL table name could not be validated.');
        }
        $tables[] = $table;
    }
    $holders = implode(',', array_fill(0, count($tables), '%s'));
    $read = static function () use ($wpdb, $tables, $holders) {
        return $wpdb->get_results($wpdb->prepare(
            'SELECT t.TABLE_NAME,t.TABLE_COLLATION,SUM(c.COLLATION_NAME IS NOT NULL AND c.COLLATION_NAME<>%s) AS column_mismatches'
            . ' FROM information_schema.TABLES t JOIN information_schema.COLUMNS c'
            . ' ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME'
            . " WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE' AND t.TABLE_NAME IN ({$holders})"
            . ' GROUP BY t.TABLE_NAME,t.TABLE_COLLATION',
            array_merge(array('utf8mb4_unicode_520_ci'), $tables)), ARRAY_A);
    };
    $rows = $read();
    if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_schema_collation_read', $wpdb->last_error); }
    $converted = array();
    foreach ($rows as $row) {
        if ('utf8mb4_unicode_520_ci' === $row['TABLE_COLLATION'] && 0 === (int) $row['column_mismatches']) { continue; }
        $table = $row['TABLE_NAME'];
        if (false === $wpdb->query($wpdb->prepare('ALTER TABLE %i CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci', $table))) {
            return new WP_Error('ultracache_schema_collation_convert', $table . ': ' . $wpdb->last_error);
        }
        $converted[] = $table;
    }
    // Table defaults alone do not prove that an old ASCII/other override was removed.
    $verified = $read();
    if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_schema_collation_verify', $wpdb->last_error); }
    foreach ($verified as $row) {
        if ('utf8mb4_unicode_520_ci' !== $row['TABLE_COLLATION'] || 0 !== (int) $row['column_mismatches']) {
            return new WP_Error('ultracache_schema_collation_incomplete', $row['TABLE_NAME'] . ': SQL text collation is not uniform.');
        }
    }
    return array('checked' => count($verified), 'converted' => $converted);
}
