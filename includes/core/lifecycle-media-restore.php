<?php
/** Media replacement journals describe user changes, not reconstructible cache. */
if (!defined('ABSPATH')) { exit; }

function ultracache_media_restore_table_basenames()
{
    return array('ultracache_media_replacement_items', 'ultracache_media_replacement_attachment_plans',
        'ultracache_media_replacement_refs', 'ultracache_media_replacement_ref_index',
        'ultracache_media_replacement_file_refs', 'ultracache_media_replacement_theme_css_files',
        'ultracache_media_replacement_workflow_state');
}

function ultracache_media_restore_option_names()
{
    return array('ultracache_media_replacement_db_version', 'ultracache_media_replacement_workflow_state_v1');
}

/**
 * Retain the related journal when any replacement registry contains user work.
 * No schema installation, payload import, full row materialization or status
 * guess: an interrupted change may not yet have its final success status.
 */
function ultracache_lifecycle_media_restore_tables(array &$failures)
{
    global $wpdb;
    $tables = ultracache_media_restore_table_basenames();
    foreach ($tables as $basename) {
        // The workflow store has an empty default record even on a fresh setup.
        if ('ultracache_media_replacement_workflow_state' === $basename) { continue; }
        $table = $wpdb->prefix . $basename;
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        $error = (string) $wpdb->last_error;
        if ('' === $error && $existing === $table) {
            $entry = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table));
            $error = (string) $wpdb->last_error;
            if ('' === $error && null !== $entry) { return $tables; }
        }
        if ('' !== $error) {
            ultracache_lifecycle_cleanup_attempt(static fn() => new WP_Error('ultracache_media_restore_inventory_failed',
                'Media replacement journals were retained because their ownership could not be inspected. ' . $error),
                $table, 'media-restore-inventory', $failures);
            // An actual read failure cannot authorize destruction of the journal.
            // Other independently owned cleanup targets still run.
            return $tables;
        }
    }
    return array();
}
