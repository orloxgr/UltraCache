<?php
/**
 * UltraCache Media Library replacement cleanup preview, recovery, validation, and apply operations.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Cleanup_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom Media Library replacement registry tables with validated table identifiers.

    private function get_media_replacement_cleanup_completed_statuses()
    {
        return array('cleanup_deleted');
    }

    private function get_media_replacement_cleanup_failed_statuses()
    {
        return array('cleanup_failed');
    }

    private function get_media_replacement_cleanup_preview_summary()
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $summary = array(
            'totalItems'              => 0,
            'keptItems'               => 0,
            'selectedItems'           => 0,
            'candidateItems'          => 0,
            'blockedItems'            => 0,
            'cleanupDeletedItems'     => 0,
            'cleanupFailedItems'      => 0,
            'uniqueOriginalFiles'     => 0,
            'missingOriginalItems'    => 0,
            'missingReplacementItems' => 0,
            'potentialFreeBytes'      => 0,
            'replacementBytes'        => 0,
            'itemsByStatus'           => array(),
            'databaseRefs'            => 0,
            'databaseVerifiedRefs'    => 0,
            'databaseNotNeededRefs'   => 0,
            'databasePendingRefs'     => 0,
            'databaseFailedRefs'      => 0,
            'databaseRestoredRefs'    => 0,
            'databaseRollbackFailedRefs' => 0,
            'themeCssRefs'            => 0,
            'themeCssVerifiedRefs'    => 0,
            'themeCssPendingRefs'     => 0,
            'themeCssFailedRefs'      => 0,
            'cleanupComplete'         => false,
            'originalMainFilesOnly'   => false,
            'includesIntermediateSizes'=> true,
            'orphanDuplicateFiles'    => 0,
            'orphanDuplicateBytes'    => 0,
            'orphanDuplicateSamples'  => array(),
        );

        $statistics = $this->get_media_replacement_item_statistics();
        $rows = $statistics['rows'];

        $completed_statuses = $this->get_media_replacement_cleanup_completed_statuses();
        $failed_statuses    = $this->get_media_replacement_cleanup_failed_statuses();

        foreach ((array) $rows as $row) {
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count  = isset($row['item_count']) ? max(0, (int) $row['item_count']) : 0;
            $new_total = isset($row['new_total']) ? max(0, (int) $row['new_total']) : 0;

            $summary['itemsByStatus'][$status] = $count;
            $summary['totalItems'] += $count;
            if ('excluded' === $status) {
                $summary['keptItems'] += $count;
                continue;
            }
            if (in_array($status, $completed_statuses, true)) {
                $summary['cleanupDeletedItems'] += $count;
            } elseif (in_array($status, $failed_statuses, true)) {
                $summary['cleanupFailedItems'] += $count;
                $summary['blockedItems'] += $count;
            } else {
                $summary['candidateItems'] += $count;
            }

            if (!in_array($status, $failed_statuses, true)) {
                $summary['replacementBytes'] += $new_total;
            }
        }

        $summary['selectedItems'] = $summary['totalItems'] - $summary['keptItems'];

        $candidate_rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT old_file_path, old_size FROM %i WHERE status NOT IN (%s, %s, %s)',
                $items_table,
                'excluded',
                'cleanup_deleted',
                'cleanup_failed'
            ),
            ARRAY_A
        );

        $files_known = is_array($candidate_rows) && '' === (string) $wpdb->last_error;
        if (!$files_known) {
            $message = __('Cleanup file statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('cleanup-statistics', 'cleanup_file_statistics_read_failed', array(), array('code' => 'cleanup_file_statistics_read_failed', 'message' => $message));
        }
        $unique_old_paths = array();
        foreach ((array) $candidate_rows as $candidate_row) {
            $old_file = isset($candidate_row['old_file_path']) ? wp_normalize_path((string) $candidate_row['old_file_path']) : '';
            if ('' === $old_file || isset($unique_old_paths[$old_file])) {
                continue;
            }
            $unique_old_paths[$old_file] = true;
            $summary['uniqueOriginalFiles']++;
            $summary['potentialFreeBytes'] += isset($candidate_row['old_size']) ? max(0, (int) $candidate_row['old_size']) : 0;
        }

        $db_summary = $this->get_media_replacement_database_preview_summary();
        $database_known = !isset($db_summary['statisticsAvailable']) || $db_summary['statisticsAvailable'];
        foreach (array('databaseRefs' => 'totalRefs', 'databaseVerifiedRefs' => 'verifiedRefs', 'databaseNotNeededRefs' => 'notNeededRefs',
            'databasePendingRefs' => 'pendingRefs', 'databaseFailedRefs' => 'failedRefs',
            'databaseRestoredRefs' => 'restoredRefs', 'databaseRollbackFailedRefs' => 'rollbackFailedRefs') as $field => $source) {
            $summary[$field] = $database_known ? max(0, (int) ($db_summary[$source] ?? 0)) : null;
        }
        $theme = $this->get_media_replacement_theme_css_summary();
        $theme_known = !isset($theme['statisticsAvailable']) || $theme['statisticsAvailable'];
        $summary['themeCssRefs'] = $theme_known ? (int) ($theme['total'] ?? 0) : null;
        $summary['themeCssVerifiedRefs'] = $theme_known ? (int) ($theme['verified'] ?? 0) : null;
        $summary['themeCssPendingRefs'] = $theme_known ? (int) ($theme['pending'] ?? 0) + (int) ($theme['applied'] ?? 0) : null;
        $summary['themeCssFailedRefs'] = $theme_known ? (int) ($theme['failed'] ?? 0) + (int) ($theme['verifyFailed'] ?? 0) : null;

        $state = $this->get_media_replacement_workflow_state();
        $summary['cleanupComplete'] = 'delete_complete' === ($state['active_step'] ?? '');

        $orphan_summary = $this->get_media_replacement_orphan_duplicate_upload_preview_summary();
        if (!empty($orphan_summary)) {
            $summary['orphanDuplicateFiles']   = isset($orphan_summary['count']) ? max(0, (int) $orphan_summary['count']) : 0;
            $summary['orphanDuplicateBytes']   = isset($orphan_summary['bytes']) ? max(0, (int) $orphan_summary['bytes']) : 0;
            $summary['orphanDuplicateSamples'] = isset($orphan_summary['samples']) && is_array($orphan_summary['samples']) ? $orphan_summary['samples'] : array();
        }

        if (!$files_known) { $summary['uniqueOriginalFiles'] = null; $summary['potentialFreeBytes'] = null; }
        $summary['metadataStatisticsAvailable'] = '' === $statistics['readError'];
        $summary['databaseStatisticsAvailable'] = $database_known;
        $summary['themeCssStatisticsAvailable'] = $theme_known;
        $summary['fileStatisticsAvailable'] = $files_known;
        $summary['statisticsAvailable'] = $summary['metadataStatisticsAvailable'] && $database_known && $theme_known && $files_known;
        $summary['readError'] = $statistics['readError'];
        if ('' !== $summary['readError']) {
            foreach (array('totalItems', 'keptItems', 'selectedItems', 'candidateItems', 'blockedItems', 'cleanupDeletedItems', 'cleanupFailedItems', 'replacementBytes', 'itemsByStatus') as $key) { $summary[$key] = null; }
        }
        return $summary;
    }

    private function get_media_replacement_cleanup_preview_rows($limit = 200, $offset = 0)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $limit       = max(1, min(501, absint($limit)));
        $offset      = max(0, absint($offset));

        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, source_format, target_format, old_relative_path, old_file_path, generated_file_path, new_relative_path, new_file_path, old_mime, new_mime, old_size, old_file_hash, new_size, status, error_message FROM %i ORDER BY id ASC LIMIT %d OFFSET %d',
                $items_table,
                $limit,
                $offset
            ),
            ARRAY_A
        );

        $rows = $this->require_media_replacement_work_rows($rows, 'cleanup-preview');
        $items = array();
        $completed_statuses = $this->get_media_replacement_cleanup_completed_statuses();
        foreach ((array) $rows as $row) {
            $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $old_relative = isset($row['old_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['old_relative_path']), '/') : '';
            $new_relative = isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '';
            $old_file = isset($row['old_file_path']) ? wp_normalize_path((string) $row['old_file_path']) : '';
            $new_file = isset($row['new_file_path']) ? wp_normalize_path((string) $row['new_file_path']) : '';
            $old_mime = isset($row['old_mime']) ? sanitize_mime_type((string) $row['old_mime']) : '';
            $new_mime = isset($row['new_mime']) ? sanitize_mime_type((string) $row['new_mime']) : '';
            $item_scope = isset($row['item_scope']) ? sanitize_key((string) $row['item_scope']) : 'main';
            $size_name = isset($row['size_name']) ? substr(sanitize_key((string) $row['size_name']), 0, 64) : '';

            $evaluation = $this->evaluate_media_replacement_cleanup_row($row);
            $old_exists = !$evaluation['alreadyMissing'] && '' !== $old_file && $this->optimized_storage_path_exists($old_file, true);
            $new_exists = !empty($evaluation['replacementReady']);
            $metadata_switched = !empty($evaluation['metadataSwitched']);

            $is_completed_status = in_array($status, $completed_statuses, true);
            $is_candidate_status = !in_array($status, array('excluded', 'cleanup_deleted', 'cleanup_failed'), true);
            $cleanup_candidate = $is_candidate_status && !empty($evaluation['processable']);
            $reason = '';
            if ($is_completed_status) {
                $reason = __('Original file cleanup is already complete for this row.', 'ultracache');
            } elseif ('excluded' === $status) {
                $reason = __('Kept by the file decision. This original is outside Delete Originals.', 'ultracache');
            } elseif (!$is_candidate_status) {
                $reason = (string) ($row['error_message'] ?? '') ?: __('Failed resource is rechecked by Retry Original File Deletion.', 'ultracache');
            } elseif (empty($evaluation['processable'])) {
                $reason = (string) $evaluation['message'];
            } elseif (!empty($evaluation['alreadyMissing'])) {
                $reason = __('Original file is already missing; Delete Originals will mark this row complete.', 'ultracache');
            }

            $title = $attachment_id > 0 ? get_the_title($attachment_id) : '';
            $title = is_string($title) && '' !== $title ? $title : sprintf(
                /* translators: %d: attachment ID. */
                __('Attachment #%d', 'ultracache'),
                $attachment_id
            );

            $items[] = array(
                'id'                   => isset($row['id']) ? absint($row['id']) : 0,
                'attachmentId'         => $attachment_id,
                'itemScope'            => $item_scope,
                'sizeName'             => $size_name,
                'title'                => $title,
                'sourceFormat'         => isset($row['source_format']) ? sanitize_key((string) $row['source_format']) : '',
                'targetFormat'         => isset($row['target_format']) ? sanitize_key((string) $row['target_format']) : '',
                'oldRelativePath'      => $old_relative,
                'newRelativePath'      => $new_relative,
                'oldMime'              => $old_mime,
                'newMime'              => $new_mime,
                'oldSize'              => isset($row['old_size']) ? max(0, (int) $row['old_size']) : 0,
                'newSize'              => isset($row['new_size']) ? max(0, (int) $row['new_size']) : 0,
                'status'               => $status,
                'oldFileExists'        => $old_exists,
                'newFileExists'        => $new_exists,
                'metadataSwitched'     => $metadata_switched,
                'replacementValid'      => !empty($evaluation['replacementValid']),
                'originalFingerprintCurrent' => !empty($evaluation['originalFingerprintCurrent']),
                'cleanupCandidate'     => $cleanup_candidate,
                'reason'               => $reason,
                'errorMessage'         => isset($row['error_message']) ? wp_strip_all_tags((string) $row['error_message']) : '',
            );
        }

        return $items;
    }

    private function is_media_replacement_cleanup_row_metadata_switched(array $row)
    {
        $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
        $item_scope    = isset($row['item_scope']) ? sanitize_key((string) $row['item_scope']) : 'main';
        $size_name     = isset($row['size_name']) ? substr(sanitize_key((string) $row['size_name']), 0, 64) : '';
        $new_relative  = isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '';
        $new_mime      = isset($row['new_mime']) ? sanitize_mime_type((string) $row['new_mime']) : '';

        if ($attachment_id <= 0 || '' === $new_relative) {
            return false;
        }

        if ('intermediate' === $item_scope) {
            return '' !== $size_name && $this->verify_media_replacement_intermediate_metadata_switch($attachment_id, $size_name, $new_relative, $new_mime);
        }

        $current_attached = ltrim(str_replace('\\', '/', (string) $this->get_media_replacement_current_attached_file_meta($attachment_id)), '/');
        $current_mime     = sanitize_mime_type((string) get_post_mime_type($attachment_id));
        $metadata         = wp_get_attachment_metadata($attachment_id);
        $metadata_file    = is_array($metadata) && isset($metadata['file']) ? ltrim(str_replace('\\', '/', (string) $metadata['file']), '/') : '';

        return $current_attached === $new_relative && $metadata_file === $new_relative && ('' === $new_mime || $current_mime === $new_mime);
    }

    private function is_media_replacement_cleanup_original_fingerprint_current(array $row)
    {
        $old_file = isset($row['old_file_path']) ? wp_normalize_path((string) $row['old_file_path']) : '';
        $expected_size = isset($row['old_size']) ? max(0, (int) $row['old_size']) : 0;
        $expected_hash = isset($row['old_file_hash']) ? strtolower((string) $row['old_file_hash']) : '';
        if ('' === $old_file || $expected_size <= 0 || !preg_match('/^[a-f0-9]{64}$/', $expected_hash) || !$this->optimized_storage_path_exists($old_file, true)) {
            return false;
        }

        $current_size = function_exists('ultracache_safe_filesize')
            ? (int) ultracache_safe_filesize($old_file, 'media_replacement_cleanup_original_size')
            : (int) filesize($old_file);
        if ($current_size !== $expected_size || !function_exists('hash_file')) {
            return false;
        }

        $current_hash = $this->get_media_replacement_file_fingerprint($old_file)['hash'];
        return is_string($current_hash) && hash_equals($expected_hash, strtolower($current_hash));
    }


    private function evaluate_media_replacement_cleanup_row(array $row)
    {
        $old_file       = isset($row['old_file_path']) ? wp_normalize_path((string) $row['old_file_path']) : '';
        $generated_file = isset($row['generated_file_path']) ? wp_normalize_path((string) $row['generated_file_path']) : '';
        $new_file       = isset($row['new_file_path']) ? wp_normalize_path((string) $row['new_file_path']) : '';
        $result = array(
            'processable'               => false,
            'deletable'                 => false,
            'alreadyMissing'            => false,
            'pathAllowed'               => false,
            'replacementReady'          => false,
            'replacementValid'          => false,
            'metadataSwitched'           => false,
            'originalFingerprintCurrent'=> false,
            'oldFile'                   => $old_file,
            'generatedFile'             => $generated_file,
            'newFile'                   => $new_file,
            'code'                      => 'invalid_original_path',
            'message'                   => __('Original path is not an eligible JPG/PNG uploads file or matches the replacement path.', 'ultracache'),
        );

        if (!$this->is_media_replacement_upload_file_cleanup_allowed($old_file) || '' === $new_file || $old_file === $new_file) {
            return $result;
        }
        $result['pathAllowed'] = true;

        if (!$this->optimized_storage_path_exists($new_file, true)) {
            $result['code'] = 'replacement_missing';
            $result['message'] = sprintf(__('Published replacement is missing: %s. Original was not deleted.', 'ultracache'), $new_file);
            return $result;
        }
        $result['replacementReady'] = true;

        // The published resource is what the Media Library uses. Its disposable
        // generated-cache copy is neither approval nor a deletion prerequisite.
        $format = sanitize_key((string) ($row['target_format'] ?? pathinfo($new_file, PATHINFO_EXTENSION)));
        if ('' === $format) { $format = strtolower(pathinfo($new_file, PATHINFO_EXTENSION)); }
        if (!$this->is_valid_generated_media_file($new_file, $format, 'media_replacement_cleanup_published')) {
            $result['code'] = 'replacement_invalid';
            $result['message'] = sprintf(__('Published replacement is invalid or unreadable: %s. Original was not deleted.', 'ultracache'), $new_file);
            return $result;
        }
        $result['replacementValid'] = true;

        if (!$this->is_media_replacement_cleanup_row_metadata_switched($row)) {
            $result['code'] = 'metadata_not_switched';
            $result['message'] = __('Attachment metadata no longer points to the replacement file; original was not deleted.', 'ultracache');
            return $result;
        }
        $result['metadataSwitched'] = true;

        if (!$this->optimized_storage_path_exists($old_file, true)) {
            $result['processable'] = true;
            $result['alreadyMissing'] = true;
            $result['code'] = 'original_already_missing';
            $result['message'] = __('Original file was already missing; row can be marked complete.', 'ultracache');
            return $result;
        }

        if (!$this->is_media_replacement_cleanup_original_fingerprint_current($row)) {
            $result['code'] = 'original_changed';
            $result['message'] = __('Original file content changed after the replacement plan was prepared; original was not deleted.', 'ultracache');
            return $result;
        }

        $result['processable'] = true;
        $result['deletable'] = true;
        $result['originalFingerprintCurrent'] = true;
        $result['code'] = 'deletable';
        $result['message'] = '';
        return $result;
    }

    /** Record an actual selected-resource failure without making diagnostics a gate. */
    private function record_media_replacement_resource_failure($action, $event_code, array $row, array $evaluation)
    {
        $path = wp_normalize_path((string) ($row['old_file_path'] ?? ''));
        $detail = (string) ($evaluation['message'] ?? __('Original file was not deleted.', 'ultracache'));
        $error = array('itemId' => absint($row['id'] ?? 0), 'attachmentId' => absint($row['attachment_id'] ?? 0),
            'code' => (string) ($evaluation['code'] ?? 'original_not_deleted'), 'original' => $path,
            'replacement' => wp_normalize_path((string) ($row['new_file_path'] ?? '')),
            'message' => ('' !== $path ? $path . ': ' : '') . $detail);
        foreach (array('table_name', 'column_name', 'primary_key_column', 'primary_key_value', 'row_identity', 'item_id') as $field) {
            if (isset($row[$field])) {
                $error[$field] = (string) $row[$field];
            }
        }
        $recorded = false;
        try {
            $recorded = Ultra_Cache_Error_History::record('media_replacement', $event_code, $error['message'],
                array('action' => $action, 'detail' => wp_json_encode($error, JSON_UNESCAPED_SLASHES)));
        } catch (Throwable $ignored) {
            // Retain the file failure and continue other independent selected rows.
        }
        if (!$recorded) {
            try { error_log('UltraCache media replacement ' . $event_code . ': ' . $error['message']); }
            catch (Throwable $ignored) { /* A reporting failure cannot cancel resource work. */ }
        }
        return $error;
    }


    /** Actual failed work records, shared by normal completion and explicit Retry. */
    private function get_media_replacement_cleanup_failed_rows($limit = 200)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Failed cleanup resources are unavailable.', 'ultracache'));
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, attachment_id, item_scope, size_name, target_format, old_relative_path, old_file_path, generated_file_path, new_relative_path, new_file_path, old_mime, new_mime, old_size, old_file_hash, new_size, destination_overwritten, destination_backup_path, destination_backup_size, destination_backup_hash, status, error_message FROM %i WHERE status = %s ORDER BY id ASC LIMIT %d',
            $items_table, 'cleanup_failed', max(1, min(500, absint($limit)))
        ), ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $message = __('Failed original-file resources could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('cleanup-retry', 'cleanup_failed_items_read_failed', array(), array('code' => 'cleanup_failed_items_read_failed', 'message' => $message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        return $rows;
    }

    private function is_media_replacement_upload_file_cleanup_allowed($path)
    {
        $path = wp_normalize_path((string) $path);
        if ('' === $path || !preg_match('/\.(?:jpe?g|png)$/i', $path) || !function_exists('ultracache_path_has_dir_prefix')) {
            return false;
        }

        $uploads = wp_get_upload_dir();
        $basedir = isset($uploads['basedir']) ? wp_normalize_path((string) $uploads['basedir']) : '';
        return '' !== $basedir && ultracache_path_has_dir_prefix($path, $basedir);
    }

    private function update_media_replacement_cleanup_item_status($item_id, $status, $message = '')
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $item_id     = absint($item_id);
        $status      = sanitize_key((string) $status);
        if ('' === $items_table || $item_id <= 0 || !($wpdb instanceof wpdb) || !in_array($status, array('metadata_updated', 'refs_scanned', 'cleanup_deleting', 'cleanup_deleted', 'cleanup_failed'), true)) {
            return false;
        }

        $data = array(
            'status'        => $status,
            'error_message' => '' !== $message ? wp_strip_all_tags((string) $message) : null,
            'updated_at'    => current_time('mysql', true),
        );

        return false !== $wpdb->update(
            $items_table,
            $data,
            array('id' => $item_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }

    /** Retry an actual row write under the selected three-attempt resource policy. */
    private function try_update_media_replacement_cleanup_status(array $row, $status, $message, &$remaining_attempts)
    {
        global $wpdb;
        $last_error = null;
        while ($remaining_attempts > 0) {
            $remaining_attempts--;
            try {
                $written = $this->update_media_replacement_cleanup_item_status((int) $row['id'], $status, $message);
                $cause = (string) $wpdb->last_error;
            } catch (Throwable $error) { $written = false; $cause = $error->getMessage(); }
            if ($written) { return array('written' => true, 'error' => $last_error); }
            $code = 'cleanup_deleted' === $status ? 'cleanup_completion_write_failed' : 'cleanup_failure_state_write_failed';
            $last_error = $this->record_media_replacement_resource_failure('delete-originals', $code, $row,
                array('code' => $code, 'message' => __('Cleanup state could not be stored.', 'ultracache') . ' ' . $cause));
        }
        return array('written' => false, 'error' => $last_error);
    }

    private function get_media_replacement_cleanup_candidate_rows($limit = 50, $after_path = '', $after_id = 0)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $limit       = max(1, min(101, absint($limit))); // One actual lookahead row; processing remains capped at the requested batch size.
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Original-file cleanup resources are unavailable.', 'ultracache'));
        }

        // Cursor order is the same as the resource read. A failed status write
        // cannot leave that resource at the head of every following chunk.
        // Include failed resources directly: one Retry resets this cursor and
        // revisits the entire selection without a separate recovery/requeue pass.
        $after = '';
        if ('' !== $after_path || $after_id > 0) {
            $after = $wpdb->prepare(' AND (old_file_path > %s OR (old_file_path = %s AND id > %d))', $after_path, $after_path, $after_id);
        }
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, target_format, old_relative_path, old_file_path, generated_file_path, new_relative_path, new_file_path, old_mime, new_mime, old_size, old_file_hash, new_size, destination_overwritten, destination_backup_path, destination_backup_size, destination_backup_hash, status FROM %i WHERE status NOT IN (%s, %s)' . $after . ' ORDER BY old_file_path ASC, id ASC LIMIT %d',
                $items_table,
                'excluded',
                'cleanup_deleted',
                $limit
            ),
            ARRAY_A
        );
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $message = __('Original-file cleanup work could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('delete-originals', 'cleanup_items_read_failed', array(), array('code' => 'cleanup_items_read_failed', 'message' => $message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        return $rows;
    }

    private function get_media_replacement_orphan_duplicate_upload_preview_summary($sample_limit = 25)
    {
        global $wpdb;

        $items_table  = $this->get_media_replacement_items_table_name();
        $sample_limit = max(1, min(100, absint($sample_limit)));
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array('count' => 0, 'bytes' => 0, 'samples' => array());
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT old_file_path, new_file_path, generated_file_path FROM %i WHERE new_file_path <> %s',
                $items_table,
                ''
            ),
            ARRAY_A
        );

        $protected    = array();
        $patterns_by_dir = array();

        foreach ((array) $rows as $row) {
            foreach (array('old_file_path', 'new_file_path', 'generated_file_path') as $field) {
                $path = isset($row[$field]) ? wp_normalize_path((string) $row[$field]) : '';
                if ('' !== $path) {
                    $protected[$path] = true;
                }
            }

            $new_file = isset($row['new_file_path']) ? wp_normalize_path((string) $row['new_file_path']) : '';
            if ('' === $new_file || !preg_match('/\.(?:avif|webp)$/i', $new_file)) {
                continue;
            }

            $dir      = wp_normalize_path(dirname($new_file));
            $filename = basename($new_file);
            $dot      = strrpos($filename, '.');
            if (false === $dot || '' === $dir) {
                continue;
            }

            $base = substr($filename, 0, $dot);
            $ext  = strtolower(substr($filename, $dot + 1));
            if ('' === $base || '' === $ext) {
                continue;
            }

            if (!isset($patterns_by_dir[$dir])) {
                $patterns_by_dir[$dir] = array();
            }
            $patterns_by_dir[$dir][$base . '|' . $ext] = true;
        }

        $seen    = array();
        $count   = 0;
        $bytes   = 0;
        $samples = array();

        foreach ($patterns_by_dir as $dir => $patterns) {
            $items = function_exists('ultracache_safe_scandir') ? ultracache_safe_scandir($dir, 'media_replacement_orphan_duplicate_preview') : array();
            foreach ((array) $items as $candidate) {
                if (!is_string($candidate) || !preg_match('/^(.+)-\d+\.(avif|webp)$/i', $candidate, $matches)) {
                    continue;
                }

                $base = isset($matches[1]) ? (string) $matches[1] : '';
                $ext  = isset($matches[2]) ? strtolower((string) $matches[2]) : '';
                if ('' === $base || '' === $ext || !isset($patterns[$base . '|' . $ext])) {
                    continue;
                }

                $candidate_path = wp_normalize_path(trailingslashit($dir) . $candidate);
                if (isset($protected[$candidate_path]) || isset($seen[$candidate_path]) || !$this->optimized_storage_path_exists($candidate_path, true)) {
                    continue;
                }

                $seen[$candidate_path] = true;
                $count++;
                $size = function_exists('ultracache_safe_filesize') ? (int) ultracache_safe_filesize($candidate_path, 'media_replacement_orphan_duplicate_preview') : (int) @filesize($candidate_path);
                $bytes += max(0, $size);
                if (count($samples) < $sample_limit) {
                    $samples[] = array(
                        'path' => $candidate_path,
                        'size' => max(0, $size),
                    );
                }
            }
        }

        return array(
            'count'   => $count,
            'bytes'   => $bytes,
            'samples' => $samples,
        );
    }


    public function get_media_library_replacement_cleanup_preview($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }


        $args = is_array($args) ? $args : array();
        $limit  = isset($args['limit']) ? absint($args['limit']) : 200;
        $offset = isset($args['offset']) ? absint($args['offset']) : 0;
        $limit  = max(1, min(500, $limit));
        $offset = max(0, $offset);

        $summary = $this->get_media_replacement_cleanup_preview_summary();
        if (empty($summary)) {
            return array(
                'success' => false,
                'message' => __('Cleanup preview is not available for the Media Library replacement workflow.', 'ultracache'),
                'hasCleanupPreview' => false,
            );
        }

        $guard = $this->get_media_replacement_delete_guard();
        $cleanup_ready = !empty($guard['allowed']);
        $summary['cleanupReady'] = $cleanup_ready;
        $items = $this->get_media_replacement_cleanup_preview_rows($limit + 1, $offset);
        $has_more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);

        if ('' !== $summary['readError']) {
            $message = $summary['readError'] . ' ' . __('Current file rows remain available. No files were deleted by this preview.', 'ultracache');
            $next_step = __('Review current file decisions and resource checks.', 'ultracache');
        } elseif (!$summary['statisticsAvailable']) {
            $message = __('Some cleanup statistics are unavailable. Current file rows and their checks remain available. No files were deleted by this preview.', 'ultracache');
            $next_step = __('Review current file decisions and resource checks.', 'ultracache');
        } elseif (0 === (int) $summary['selectedItems'] && (int) $summary['keptItems'] > 0) {
            $message = __('All files are kept by their file decisions. No originals are selected for deletion.', 'ultracache');
            $next_step = __('The selected originals remain in the Media Library.', 'ultracache');
        } elseif (!$cleanup_ready) {
            $message = (string) $guard['message'];
            $next_step = __('Resolve database verification or attachment metadata blockers before using Delete Originals.', 'ultracache');
        } elseif (!empty($summary['cleanupComplete'])) {
            $message = __('Media Library replacement cleanup is complete. No original JPG/PNG cleanup candidates remain.', 'ultracache');
            $next_step = __('Cleanup is complete. Review the site and keep backups until you are done testing.', 'ultracache');
        } else {
            $message = sprintf(
                /* translators: 1: row count, 2: unique file count, 3: human-readable bytes. */
                __('Media Library replacement cleanup preview found %1$d main/intermediate original rows across %2$d unique files. Potential free space: %3$s. No files were deleted.', 'ultracache'),
                isset($summary['candidateItems']) ? (int) $summary['candidateItems'] : 0,
                isset($summary['uniqueOriginalFiles']) ? (int) $summary['uniqueOriginalFiles'] : 0,
                size_format($summary['potentialFreeBytes'], 1)
            );
            $next_step = __('Next step: Delete Originals with confirmation removes only verified original JPG/PNG files for this workflow.', 'ultracache');
        }

        $response = array(
            'success'             => true,
            'message'             => $message,
            'hasCleanupPreview'   => true,
            'summary'             => $summary,
            'items'               => $items,
            'limit'               => $limit,
            'offset'              => $offset,
            'returned'            => count($items),
            'hasMore'             => $has_more,
            'nextOffset'          => $has_more ? $offset + count($items) : $offset,
            'previousOffset'      => max(0, $offset - $limit),
            'cleanupPreviewOnly'  => true,
            'cleanupReady'        => $cleanup_ready,
            'cleanupCandidates'   => $summary['candidateItems'],
            'cleanupBlockedItems' => $summary['blockedItems'],
            'cleanupDeleted'      => $summary['cleanupDeletedItems'],
            'cleanupFailed'       => $summary['cleanupFailedItems'],
            'summaryReadError'    => $summary['readError'],
            'themeCssRefs'        => $summary['themeCssRefs'],
            'themeCssVerifiedRefs'=> $summary['themeCssVerifiedRefs'],
            'themeCssPendingRefs' => $summary['themeCssPendingRefs'],
            'themeCssFailedRefs'  => $summary['themeCssFailedRefs'],
            'cleanupPotentialFreeBytes' => $summary['potentialFreeBytes'],
            'statisticsAvailable' => $summary['statisticsAvailable'],
            'progressPercent'     => $summary['statisticsAvailable'] ? 100 : null,
            'status'              => 'cleanup_preview',
            'nextStep'            => $next_step,
        );

        $state = $this->get_media_replacement_workflow_state();
        return $this->add_media_replacement_confirmation_token_to_response($response, 'cleanup_apply', $cleanup_ready && empty($summary['cleanupComplete']) && 'verify_complete' === ($state['active_step'] ?? ''));
    }



}
