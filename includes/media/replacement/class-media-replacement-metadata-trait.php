<?php
/**
 * UltraCache Media Library replacement attachment metadata planning, apply, verification, and rollback.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Metadata_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom Media Library replacement registry tables with validated table identifiers.

    /** Keep the operation's cause before a later query/diagnostic can replace it. */
    private function media_replacement_metadata_failure($stage, array $row, $message, $detail = '', $retry_required = false)
    {
        $message = (string) $message . ('' !== (string) $detail ? ' ' . $detail : '');
        $failure = array('stage' => $stage, 'itemId' => absint($row['id'] ?? 0),
            'attachmentId' => absint($row['attachment_id'] ?? 0), 'message' => $message, 'retryRequired' => $retry_required);
        $recorded = false;
        try {
            $recorded = Ultra_Cache_Error_History::record('media_replacement', 'metadata_' . sanitize_key($stage) . '_failed', $message, array(
                'stage' => $stage, 'attachment_id' => $failure['attachmentId'],
                'source_identity' => 'attachment:' . $failure['attachmentId'] . '/item:' . $failure['itemId'],
                'file' => wp_basename((string) ($row['old_relative_path'] ?? $row['old_attached_file'] ?? '')),
                'detail' => $detail,
            ));
        } catch (Throwable $ignored) {
            // Diagnostics never change the operation or the next independent row.
        }
        if (!$recorded) {
            try { error_log('UltraCache metadata ' . $stage . ' attachment:' . $failure['attachmentId'] . '/item:' . $failure['itemId'] . ': ' . $message); }
            catch (Throwable $ignored) { /* Reporting cannot cancel independent work. */ }
        }
        return $failure;
    }

    private function decode_media_replacement_json_array($json)
    {
        if (!is_string($json) || '' === trim($json)) {
            return array();
        }

        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : array();
    }

    private function get_media_replacement_metadata_rows($limit = 50, $retry_failed = false)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $limit       = max(1, min(250, absint($limit)));

        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, target_format, fallback_format, old_relative_path, old_file_path, new_relative_path, new_url, new_file_path, old_mime, new_mime, old_size, new_size, old_metadata_json, new_metadata_json, status FROM %i WHERE status IN (%s, %s) ORDER BY id ASC LIMIT %d',
                $items_table,
                'copied',
                $retry_failed ? 'metadata_failed' : 'copied',
                $limit
            ),
            ARRAY_A
        );

        return $this->require_media_replacement_work_rows($rows, 'metadata-plan');
    }

    private function get_media_replacement_metadata_summary()
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = null; $read_error = '';
        try {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT status, COUNT(*) AS item_count FROM %i GROUP BY status',
                    $items_table
                ),
                ARRAY_A
            );
            $read_error = (string) $wpdb->last_error;
        } catch (Throwable $error) { $read_error = $error->getMessage(); }

        $summary = array(
            'total'                 => 0,
            'copied'                => 0,
            'metadataReady'         => 0,
            'metadataUpdated'       => 0,
            'metadataFailed'        => 0,
            'failed'                => 0,
            'remainingToPrepare'    => 0,
            'metadataProgressItems' => 0,
            'metadataProgressTotal' => 0,
        );

        if (!is_array($rows) || '' !== $read_error) {
            $this->media_replacement_metadata_failure('statistics-read', array(), __('Replacement metadata statistics could not be read.', 'ultracache'), $read_error);
            return array_merge(array_fill_keys(array_keys($summary), null), array('statisticsAvailable' => false));
        }
        $summary['statisticsAvailable'] = true;

        foreach ((array) $rows as $row) {
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count  = isset($row['item_count']) ? max(0, (int) $row['item_count']) : 0;
            $summary['total'] += $count;

            if ('copied' === $status) {
                $summary['copied'] += $count;
            } elseif ('metadata_ready' === $status) {
                $summary['metadataReady'] += $count;
            } elseif ('metadata_updated' === $status) {
                $summary['metadataUpdated'] += $count;
            } elseif ('metadata_failed' === $status) {
                $summary['metadataFailed'] += $count;
            } elseif ('failed' === $status) {
                $summary['failed'] += $count;
            }
        }

        $summary['remainingToPrepare']    = max(0, (int) $summary['copied']);
        $summary['metadataProgressItems'] = max(0, (int) $summary['metadataReady'] + (int) $summary['metadataUpdated']);
        $summary['metadataProgressTotal'] = max(0, (int) $summary['metadataReady'] + (int) $summary['metadataUpdated'] + (int) $summary['copied']);

        return $summary;
    }

    private function get_media_replacement_image_dimensions($file_path, array $fallback_metadata)
    {
        $width  = isset($fallback_metadata['width']) ? absint($fallback_metadata['width']) : 0;
        $height = isset($fallback_metadata['height']) ? absint($fallback_metadata['height']) : 0;

        if (function_exists('wp_getimagesize')) {
            $dimensions = wp_getimagesize($file_path);
            if (is_array($dimensions)) {
                $maybe_width  = isset($dimensions[0]) ? absint($dimensions[0]) : 0;
                $maybe_height = isset($dimensions[1]) ? absint($dimensions[1]) : 0;
                if ($maybe_width > 0 && $maybe_height > 0) {
                    $width  = $maybe_width;
                    $height = $maybe_height;
                }
            }
        }

        return array($width, $height);
    }


    private function is_media_replacement_intermediate_item_row(array $row)
    {
        return isset($row['item_scope']) && 'intermediate' === sanitize_key((string) $row['item_scope']);
    }

    private function build_media_replacement_intermediate_metadata_plan(array $row)
    {
        $item_id       = isset($row['id']) ? absint($row['id']) : 0;
        $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
        $size_name     = isset($row['size_name']) ? substr(sanitize_key((string) $row['size_name']), 0, 64) : '';
        $target_format = isset($row['target_format']) ? sanitize_key((string) $row['target_format']) : '';
        $new_file      = isset($row['new_file_path']) ? wp_normalize_path((string) $row['new_file_path']) : '';
        $new_relative  = isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '';
        $new_mime      = isset($row['new_mime']) ? sanitize_mime_type((string) $row['new_mime']) : '';

        if ($item_id <= 0 || $attachment_id <= 0 || '' === $size_name || !in_array($target_format, array('avif', 'webp'), true) || '' === $new_file || '' === $new_relative || '' === $new_mime) {
            return array('prepared' => false, 'message' => __('Invalid Media Library replacement intermediate metadata row.', 'ultracache'));
        }

        $current_metadata = wp_get_attachment_metadata($attachment_id);
        $current_metadata = is_array($current_metadata) ? $current_metadata : array();
        if (empty($current_metadata['sizes']) || !is_array($current_metadata['sizes']) || empty($current_metadata['sizes'][$size_name]) || !is_array($current_metadata['sizes'][$size_name])) {
            return array('prepared' => false, 'message' => __('Current attachment metadata does not contain this intermediate size.', 'ultracache'));
        }

        $old_metadata = $this->decode_media_replacement_json_array(isset($row['old_metadata_json']) ? (string) $row['old_metadata_json'] : '');
        $old_size_entry = array();
        if (!empty($old_metadata['sizes']) && is_array($old_metadata['sizes']) && !empty($old_metadata['sizes'][$size_name]) && is_array($old_metadata['sizes'][$size_name])) {
            $old_size_entry = $old_metadata['sizes'][$size_name];
        }
        if (empty($old_size_entry)) {
            $old_size_entry = $current_metadata['sizes'][$size_name];
        }

        $new_size_entry = $current_metadata['sizes'][$size_name];
        $new_size_entry['file'] = basename($new_relative);
        $new_size_entry['mime-type'] = $new_mime;
        $new_size_entry['filesize'] = max(0, (int) $row['new_size']);

        list($width, $height) = $this->get_media_replacement_image_dimensions($new_file, $new_size_entry);
        if ($width > 0) {
            $new_size_entry['width'] = $width;
        }
        if ($height > 0) {
            $new_size_entry['height'] = $height;
        }

        $plan = array(
            'metadata_prepared'       => true,
            'metadata_update_pending' => true,
            'item_scope'              => 'intermediate',
            'attachment_id'           => $attachment_id,
            'size_name'               => $size_name,
            'old_size_file'           => isset($old_size_entry['file']) ? (string) $old_size_entry['file'] : '',
            'new_size_file'           => basename($new_relative),
            'old_post_mime_type'      => isset($row['old_mime']) ? sanitize_mime_type((string) $row['old_mime']) : '',
            'new_post_mime_type'      => $new_mime,
            'old_metadata'            => $old_metadata,
            'previous_size_entry'     => $current_metadata['sizes'][$size_name],
            'old_size_entry'          => $old_size_entry,
            'new_size_entry'          => $new_size_entry,
            'new_relative_path'       => $new_relative,
            'database_replacement_ready' => false,
            'prepared_at'             => current_time('mysql', true),
        );

        return array('prepared' => true, 'plan' => $plan, 'message' => '');
    }


    private function build_media_replacement_metadata_plan(array $row)
    {
        if ($this->is_media_replacement_intermediate_item_row($row)) {
            return $this->build_media_replacement_intermediate_metadata_plan($row);
        }

        $item_id       = isset($row['id']) ? absint($row['id']) : 0;
        $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
        $target_format = isset($row['target_format']) ? sanitize_key((string) $row['target_format']) : '';
        $new_file      = isset($row['new_file_path']) ? wp_normalize_path((string) $row['new_file_path']) : '';
        $new_relative  = isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '';
        $new_mime      = isset($row['new_mime']) ? sanitize_mime_type((string) $row['new_mime']) : '';

        if ($item_id <= 0 || $attachment_id <= 0 || !in_array($target_format, array('avif', 'webp'), true) || '' === $new_file || '' === $new_relative || '' === $new_mime) {
            return array('prepared' => false, 'message' => __('Invalid Media Library replacement metadata row.', 'ultracache'));
        }

        $old_metadata = $this->decode_media_replacement_json_array(isset($row['old_metadata_json']) ? (string) $row['old_metadata_json'] : '');
        if (empty($old_metadata)) {
            $current_metadata = wp_get_attachment_metadata($attachment_id);
            $old_metadata = is_array($current_metadata) ? $current_metadata : array();
        }

        $planned_metadata = $old_metadata;
        if (!is_array($planned_metadata)) {
            $planned_metadata = array();
        }

        list($width, $height) = $this->get_media_replacement_image_dimensions($new_file, $planned_metadata);
        if ($width > 0) {
            $planned_metadata['width'] = $width;
        }
        if ($height > 0) {
            $planned_metadata['height'] = $height;
        }

        $planned_metadata['file']     = $new_relative;
        $planned_metadata['filesize'] = max(0, (int) $row['new_size']);

        $plan = array(
            'metadata_prepared'          => true,
            'metadata_update_pending'    => true,
            'attachment_id'              => $attachment_id,
            'old_attached_file'          => isset($row['old_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['old_relative_path']), '/') : '',
            'new_attached_file'          => $new_relative,
            'old_post_mime_type'         => isset($row['old_mime']) ? sanitize_mime_type((string) $row['old_mime']) : '',
            'new_post_mime_type'         => $new_mime,
            'old_metadata'               => $old_metadata,
            'planned_metadata'           => $planned_metadata,
            'existing_sizes_preserved'   => !empty($planned_metadata['sizes']) && is_array($planned_metadata['sizes']),
            'database_replacement_ready' => false,
            'prepared_at'                => current_time('mysql', true),
        );

        return array('prepared' => true, 'plan' => $plan, 'message' => '');
    }

    private function update_media_replacement_item_metadata_result($item_id, array $data)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $item_id     = absint($item_id);
        if ('' === $items_table || $item_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }

        $row = array(
            'updated_at' => current_time('mysql', true),
        );
        $formats = array('%s');

        foreach (array('new_metadata_json', 'status', 'error_message') as $key) {
            if (array_key_exists($key, $data)) {
                $row[$key] = $data[$key];
                $formats[] = '%s';
            }
        }

        if (isset($row['status'])) {
            $row['status'] = in_array((string) $row['status'], array('copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored', 'metadata_failed', 'metadata_rollback_failed', 'failed'), true) ? (string) $row['status'] : 'metadata_failed';
        }

        if (array_key_exists('error_message', $row) && null === $row['error_message']) {
            $row['error_message'] = null;
        }

        return false !== $wpdb->update(
            $items_table,
            $row,
            array('id' => $item_id),
            $formats,
            array('%d')
        );
    }

    private function prepare_media_replacement_item_metadata(array $row)
    {
        global $wpdb;
        $item_id = isset($row['id']) ? absint($row['id']) : 0;
        if ($item_id <= 0) {
            return array('prepared' => false, 'message' => __('Invalid Media Library replacement item.', 'ultracache'));
        }

        $plan = $this->build_media_replacement_metadata_plan($row);
        if (empty($plan['prepared'])) {
            $failure = $this->media_replacement_metadata_failure('row_plan', $row,
                $plan['message'] ?? __('Metadata plan preparation failed.', 'ultracache'));
            $this->update_media_replacement_item_metadata_result($item_id, array(
                'status'        => 'metadata_failed',
                'error_message' => $failure['message'],
            ));
            return array('prepared' => false, 'failure' => $failure, 'message' => $failure['message']);
        }

        $metadata_json = function_exists('wp_json_encode') ? wp_json_encode($plan['plan']) : '{}';
        $updated = $this->update_media_replacement_item_metadata_result($item_id, array(
            'new_metadata_json' => is_string($metadata_json) ? $metadata_json : '{}',
            'status'            => 'metadata_ready',
            'error_message'     => null,
        ));

        if (!$updated) {
            $failure = $this->media_replacement_metadata_failure('row_plan_write', $row,
                __('Metadata plan registry write failed.', 'ultracache'), (string) $wpdb->last_error, true);
            return array('prepared' => false, 'failure' => $failure, 'message' => $failure['message']);
        }

        return array('prepared' => true, 'message' => '');
    }

    private function get_media_replacement_failed_metadata_preparation_work()
    {
        global $wpdb;
        // Publication failures belong to their copy work, not metadata planning.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, error_message FROM %i WHERE status = %s ORDER BY id ASC LIMIT 1', $this->get_media_replacement_items_table_name(), 'metadata_failed'), ARRAY_A);
        return $this->require_media_replacement_work_rows($rows, 'metadata-plan-failure');
    }

    public function prepare_media_library_replacement_metadata_updates($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }


        $args = is_array($args) ? $args : array();
        $limit = isset($args['limit']) ? absint($args['limit']) : 50;
        $limit = max(1, min(250, $limit));
        $rows = $this->get_media_replacement_metadata_rows($limit, !empty($args['retry_failed']));

        $prepared = 0;
        $failed = 0;
        $failures = array();
        foreach ($rows as $row) {
            $result = $this->prepare_media_replacement_item_metadata($row);
            if (!empty($result['prepared'])) {
                $prepared++;
            } else {
                $failed++;
                if (!empty($result['failure'])) { $failures[] = $result['failure']; }
            }
        }

        $summary = $this->get_media_replacement_metadata_summary();
        $statistics_available = !empty($summary['statisticsAvailable']);
        $failed_work = $this->get_media_replacement_failed_metadata_preparation_work();
        $actual_failed = $failed > 0 || !empty($failed_work);
        if ($statistics_available) { $summary['metadataFailed'] = max((int) $summary['metadataFailed'], $failed); }
        $retry_required = !empty($failures) && count(array_filter($failures, static function ($failure) { return !empty($failure['retryRequired']); })) === count($failures);
        $has_more = !empty($this->get_media_replacement_metadata_rows(1));
        $total = $statistics_available ? max(0, (int) $summary['metadataProgressTotal']) : null;
        $progress = !$statistics_available ? null : ($total > 0 ? min(100, round(((int) $summary['metadataProgressItems'] / $total) * 100, 1)) : 100);

        return array(
            'success'              => !$actual_failed,
            'message'              => $actual_failed
                ? __('Metadata planning could not complete selected file work.', 'ultracache') . ' ' . (string) ($failures[0]['message'] ?? $failed_work[0]['error_message'] ?? '')
                : (!$statistics_available ? __('Metadata plans are processed from actual selected files. Metadata statistics are unavailable; see Error History.', 'ultracache') : ($has_more
                    /* translators: %1$d: prepared replacement row count; %2$d: total replacement row count. */
                    ? sprintf(__('Metadata planning: %1$d of %2$d replacement rows prepared.', 'ultracache'), (int) $summary['metadataReady'], $total)
                    /* translators: %d: prepared replacement row count. */
                    : sprintf(__('Metadata planning completed for %d replacement rows.', 'ultracache'), (int) $summary['metadataReady']))),
            'status'               => $actual_failed ? 'metadata_plan_failed' : ($has_more ? 'metadata_preparing' : 'metadata_ready'),
            'retryRequired'        => $retry_required,
            'failures'             => $failures,
            'hasMore'              => $has_more && !$actual_failed,
            'batchSize'            => $limit,
            'batchPrepared'        => $prepared,
            'batchFailed'          => $failed,
            // Legacy reporting fields: no duplicate attachment plans are materialized.
            'batchAttachmentPlansPrepared' => 0,
            'remainingAttachmentPlans' => 0,
            'metadataPrepared'     => $statistics_available ? (int) $summary['metadataReady'] : null,
            'remainingMetadata'    => $statistics_available ? (int) $summary['remainingToPrepare'] : null,
            'metadataFailed'       => $statistics_available ? (int) $summary['metadataFailed'] : null,
            'statisticsAvailable' => $statistics_available,
            'progressPercent'      => $progress,
            'metadataPlanReady'    => !$has_more && !$actual_failed,
            'metadataUpdated'      => false,
            'databaseReplaced'     => false,
            'nextStep'             => $actual_failed
                ? ($retry_required ? __('Retry metadata planning from the saved phase.', 'ultracache') : __('Correct the reported metadata planning failure before continuing.', 'ultracache'))
                : ($has_more
                ? __('Continue metadata planning. No attachment metadata has been changed.', 'ultracache')
                : __('Continue Prepare with the database-wide reference index. No attachment metadata has been changed.', 'ultracache')),
        );
    }


    private function get_media_replacement_attachment_plan_registry_rows($attachment_id)
    {
        global $wpdb;

        $items_table  = $this->get_media_replacement_items_table_name();
        $attachment_id = absint($attachment_id);
        if ('' === $items_table || $attachment_id <= 0 || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, target_format, old_relative_path, old_file_path, generated_file_path, new_relative_path, new_file_path, old_mime, new_mime, old_metadata_json, new_metadata_json, status FROM %i WHERE attachment_id = %d AND status IN (%s, %s, %s, %s, %s, %s, %s, %s) ORDER BY id ASC',
                $items_table,
                $attachment_id,
                'metadata_ready',
                'metadata_updated',
                'metadata_failed',
                'refs_scanned',
                'cleanup_deleted',
                'cleanup_failed',
                'metadata_restored',
                'metadata_rollback_failed'
            ),
            ARRAY_A
        );

        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $failure = $this->media_replacement_metadata_failure('attachment-source-read', array('attachment_id' => $attachment_id), __('Selected attachment metadata source could not be read.', 'ultracache'), $wpdb->last_error);
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($failure['message']);
        }
        return $rows;
    }

    private function media_replacement_item_status_has_applied_metadata($status)
    {
        return in_array(sanitize_key((string) $status), array('metadata_updated', 'refs_scanned', 'cleanup_deleting', 'cleanup_deleted', 'cleanup_failed'), true);
    }

    private function build_media_replacement_attachment_metadata_plan_from_rows($attachment_id, array $rows)
    {
        $attachment_id = absint($attachment_id);
        $main_row      = array();
        $main_plan     = array();
        $intermediate_plans = array();

        foreach ($rows as $row) {
            $scope = isset($row['item_scope']) ? sanitize_key((string) $row['item_scope']) : 'main';
            $item_plan = $this->decode_media_replacement_json_array(isset($row['new_metadata_json']) ? (string) $row['new_metadata_json'] : '');
            if ('main' === $scope) {
                $main_row  = $row;
                $main_plan = $item_plan;
                continue;
            }
            if ('intermediate' === $scope) {
                $size_name = isset($row['size_name']) ? substr(sanitize_key((string) $row['size_name']), 0, 64) : '';
                if ('' !== $size_name && !empty($item_plan['new_size_entry']) && is_array($item_plan['new_size_entry'])) {
                    $intermediate_plans[$size_name] = $item_plan;
                }
            }
        }

        // Sizes may be selected while the main image stays original. They still
        // share one WordPress metadata record, built from the prepared snapshot.
        if (empty($main_row) && !empty($intermediate_plans)) {
            $size_plan = reset($intermediate_plans);
            $attached_file = $this->get_media_replacement_current_attached_file_meta($attachment_id);
            $mime = sanitize_mime_type((string) get_post_mime_type($attachment_id));
            $main_plan = array(
                'metadata_prepared'   => true,
                'old_attached_file'   => $attached_file,
                'new_attached_file'   => $attached_file,
                'old_post_mime_type'  => $mime,
                'new_post_mime_type'  => $mime,
                'old_metadata'       => $size_plan['old_metadata'] ?? array(),
                'planned_metadata'   => $size_plan['old_metadata'] ?? array(),
            );
        }
        if ($attachment_id <= 0 || empty($main_plan['metadata_prepared']) || empty($main_plan['old_metadata']) || !is_array($main_plan['old_metadata']) || empty($main_plan['planned_metadata']) || !is_array($main_plan['planned_metadata'])) {
            return array('prepared' => false, 'message' => __('The prepared replacement registry does not contain a complete attachment metadata snapshot.', 'ultracache'));
        }

        $old_attached_file = isset($main_plan['old_attached_file']) ? ltrim(str_replace('\\', '/', (string) $main_plan['old_attached_file']), '/') : '';
        $new_attached_file = isset($main_plan['new_attached_file']) ? ltrim(str_replace('\\', '/', (string) $main_plan['new_attached_file']), '/') : '';
        $old_mime          = isset($main_plan['old_post_mime_type']) ? sanitize_mime_type((string) $main_plan['old_post_mime_type']) : '';
        $new_mime          = isset($main_plan['new_post_mime_type']) ? sanitize_mime_type((string) $main_plan['new_post_mime_type']) : '';
        $old_metadata      = $main_plan['old_metadata'];
        $final_metadata    = $main_plan['planned_metadata'];

        if (!empty($main_row) && ('' === $old_attached_file || '' === $new_attached_file || '' === $new_mime)) {
            return array('prepared' => false, 'message' => __('The prepared replacement attachment transition is incomplete.', 'ultracache'));
        }

        if (!isset($final_metadata['sizes']) || !is_array($final_metadata['sizes'])) {
            $final_metadata['sizes'] = array();
        }
        foreach ($intermediate_plans as $size_name => $item_plan) {
            $final_metadata['sizes'][$size_name] = $item_plan['new_size_entry'];
        }

        $plan_payload = array(
            'plan_version'      => 1,
            'attachment_id'     => $attachment_id,
            'main_item_id'      => absint($main_row['id'] ?? 0),
            'old_attached_file' => $old_attached_file,
            'new_attached_file' => $new_attached_file,
            'old_mime'          => $old_mime,
            'new_mime'          => $new_mime,
            'old_metadata'      => $old_metadata,
            'final_metadata'    => $final_metadata,
        );

        return array('prepared' => true, 'plan' => $plan_payload, 'main_row' => $main_row, 'main_plan' => $main_plan, 'message' => '');
    }

    private function get_media_replacement_attachment_metadata_apply_rows($limit = 50, array $deferred_ids = array())
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        $deferred_ids = array_filter(array_map('absint', $deferred_ids));
        $skip = $deferred_ids ? ' AND attachment_id NOT IN (' . implode(',', $deferred_ids) . ')' : '';
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT i.attachment_id, i.id AS main_item_id, i.old_relative_path AS old_attached_file FROM %i i INNER JOIN (SELECT attachment_id, MIN(id) AS item_id FROM %i WHERE status = %s' . $skip . ' GROUP BY attachment_id ORDER BY attachment_id ASC LIMIT %d) work ON work.item_id = i.id ORDER BY i.attachment_id ASC',
            $table, $table, 'metadata_ready', max(1, min(250, absint($limit)))
        ), ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $failure = $this->media_replacement_metadata_failure('apply-work-read', array(), __('Attachment metadata work could not be read.', 'ultracache'), $wpdb->last_error);
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($failure['message']);
        }
        return $rows;
    }

    /** Only fields changed by replacing an image; preserve current plugin data. */
    private function merge_media_replacement_image_fields(array $current, array $replacement, $main = true)
    {
        $fields = $main ? array('file', 'width', 'height', 'filesize') : array('file', 'width', 'height', 'filesize', 'mime-type');
        foreach ($fields as $field) {
            if (array_key_exists($field, $replacement)) { $current[$field] = $replacement[$field]; }
            else { unset($current[$field]); }
        }
        return $current;
    }


    /** Record progress after a real metadata success; return per-item failures. */
    private function persist_media_replacement_attachment_items_applied(array $registry_rows)
    {
        global $wpdb;
        $failures = array();
        foreach ($registry_rows as $row) {
            $item_id = absint($row['id'] ?? 0);
            if ($item_id <= 0) {
                $failures[] = $this->media_replacement_metadata_failure('apply-progress', $row, __('The attachment replacement progress row has no valid item identity.', 'ultracache'));
                continue;
            }
            $item_plan = $this->decode_media_replacement_json_array(isset($row['new_metadata_json']) ? (string) $row['new_metadata_json'] : '');
            if (empty($item_plan)) {
                $failures[] = $this->media_replacement_metadata_failure('apply-progress', $row, __('The attachment replacement progress row has no image plan.', 'ultracache'));
                continue;
            }
            try {
                $persisted = $this->persist_media_replacement_metadata_applied_plan($item_id, $item_plan);
                $detail = $persisted ? '' : (string) $wpdb->last_error;
            } catch (Throwable $error) { $persisted = false; $detail = $error->getMessage(); }
            if (!$persisted) {
                $failures[] = $this->media_replacement_metadata_failure('apply-progress', $row,
                    __('Attachment metadata is switched, but its replacement progress could not be saved.', 'ultracache'), $detail);
            }
        }
        return $failures;
    }

    private function apply_media_replacement_attachment_metadata_plan(array $plan_row)
    {
        $attachment_id = absint($plan_row['attachment_id'] ?? 0);
        if ($attachment_id <= 0) {
            return array('updated' => false, 'message' => __('The selected attachment identity is invalid.', 'ultracache'));
        }

        $registry_rows = $this->get_media_replacement_attachment_plan_registry_rows($attachment_id);
        if (empty($registry_rows)) {
            return array('updated' => false, 'message' => __('Prepared attachment-level metadata plan has no registry items.', 'ultracache'));
        }
        $ready_rows = array(); $resource_failures = array();
        foreach ($registry_rows as $row) {
            try { $resource = $this->get_media_replacement_reference_resource($row); }
            catch (Throwable $error) {
                $resource = array('available' => false, 'row' => $row, 'code' => 'replacement_resource_failed', 'message' => $error->getMessage());
            }
            if (!empty($resource['available'])) {
                $ready_row = $resource['row'];
                if (!empty($resource['republished'])) {
                    $path = $resource['path']; $filesystem = $this->optimized_storage_filesystem();
                    $geometry = $this->media_replacement_rollback_io($path, static fn() => wp_getimagesize($path));
                    $size = $this->media_replacement_rollback_io($path, static fn() => $filesystem->size(ultracache_filesystem_provider_path($filesystem, $path)));
                    $item_plan = $this->decode_media_replacement_json_array((string) $ready_row['new_metadata_json']);
                    $key = 'main' === ($ready_row['item_scope'] ?? 'main') ? 'planned_metadata' : 'new_size_entry';
                    if (is_array($geometry['value'])) {
                        $item_plan[$key]['width'] = (int) $geometry['value'][0]; $item_plan[$key]['height'] = (int) $geometry['value'][1];
                    } else {
                        $this->record_media_replacement_resource_failure('metadata-apply', 'replacement_metadata_geometry_unavailable', $ready_row, array('message' => __('Republished image geometry could not be read:', 'ultracache') . ' ' . $path . ' ' . $geometry['cause']));
                    }
                    if (is_numeric($size['value'])) { $item_plan[$key]['filesize'] = (int) $size['value']; }
                    else { $this->record_media_replacement_resource_failure('metadata-apply', 'replacement_metadata_size_unavailable', $ready_row, array('message' => __('Republished image size could not be read:', 'ultracache') . ' ' . $path . ' ' . $size['cause'])); }
                    $ready_row['new_metadata_json'] = wp_json_encode($item_plan);
                }
                $ready_rows[] = $ready_row;
            } else {
                $failed_row = $resource['row'] ?? $row;
                $resource_failures[] = $this->record_media_replacement_resource_failure('metadata-apply', 'replacement_unavailable_for_reference', $failed_row, $resource);
                $this->update_media_replacement_item_metadata_apply_result(absint($row['id']), array('status' => 'metadata_failed', 'error_message' => (string) $resource['message']));
            }
        }
        if (empty($ready_rows)) { return array('updated' => false, 'failures' => $resource_failures, 'message' => $resource_failures[0]['message']); }
        // Per-file choices remain authoritative on Retry too. The saved
        // attachment projection may describe an earlier partial result.
        $available_plan = $this->build_media_replacement_attachment_metadata_plan_from_rows($attachment_id, $ready_rows);
        if (empty($available_plan['prepared'])) { return array('updated' => false, 'failures' => $resource_failures, 'message' => $available_plan['message']); }
        $plan = $available_plan['plan'];
        $old_file = $plan['old_attached_file']; $new_file = $plan['new_attached_file'];
        $old_mime = $plan['old_mime']; $new_mime = $plan['new_mime'];
        $registry_rows = $ready_rows;
        $main_selected = false;
        foreach ($registry_rows as $row) {
            if ('main' === (string) ($row['item_scope'] ?? 'main')) { $main_selected = true; break; }
        }
        if ($main_selected && ('' === $old_file || '' === $new_file || '' === $new_mime)) {
            return array('updated' => false, 'message' => __('Prepared main attachment transition is incomplete.', 'ultracache'));
        }

        $current_metadata = wp_get_attachment_metadata($attachment_id);
        $current_metadata = is_array($current_metadata) ? $current_metadata : array();
        // Apply the selected resource changes to today's WordPress metadata,
        // rather than overwriting unrelated fields with the Prepare snapshot.
        $final_metadata = $current_metadata;
        foreach ($registry_rows as $row) {
            $item_plan = $this->decode_media_replacement_json_array((string) $row['new_metadata_json']);
            if ('main' === (string) ($row['item_scope'] ?? 'main')) {
                $final_metadata = $this->merge_media_replacement_image_fields($final_metadata, (array) $item_plan['planned_metadata']);
            } else {
                $size_name = (string) $row['size_name'];
                $final_metadata['sizes'][$size_name] = $this->merge_media_replacement_image_fields(
                    (array) ($final_metadata['sizes'][$size_name] ?? array()), (array) $item_plan['new_size_entry'], false
                );
            }
        }

        $final_verified = true;
        foreach ($registry_rows as $row) {
            $final_verified = $this->media_replacement_metadata_target_is_applied($row) && $final_verified;
        }
        if ($final_verified) {
            $progress_failures = $this->persist_media_replacement_attachment_items_applied($registry_rows);
            return array('updated' => true, 'already_updated' => true, 'progressPending' => !empty($progress_failures),
                'progressFailures' => $progress_failures, 'failures' => $resource_failures,
                'message' => $resource_failures[0]['message'] ?? $progress_failures[0]['message'] ?? '');
        }

        global $wpdb;
        $write_errors = array();
        if ($main_selected) {
            try {
                $wpdb->last_error = '';
                $post_update = wp_update_post(array('ID' => $attachment_id, 'post_mime_type' => $new_mime), true);
                if (is_wp_error($post_update) || !$post_update) {
                    $detail = (string) $wpdb->last_error;
                    $message = __('Attachment MIME type could not be updated.', 'ultracache');
                    if (is_wp_error($post_update)) { $message .= ' ' . $post_update->get_error_message(); }
                    $write_errors[] = $message . ('' !== $detail ? ' ' . $detail : '');
                }
            } catch (Throwable $error) {
                // Native hooks can fail after the post write. Assess actual targets below.
                $write_errors[] = 'wp_update_post: ' . $error->getMessage();
            }
            try {
                $wpdb->last_error = '';
                if (false === update_attached_file($attachment_id, $new_file) && '' !== (string) $wpdb->last_error) {
                    $write_errors[] = 'update_attached_file: ' . (string) $wpdb->last_error;
                }
            } catch (Throwable $error) { $write_errors[] = 'update_attached_file: ' . $error->getMessage(); }
        }
        try {
            $wpdb->last_error = '';
            if (false === wp_update_attachment_metadata($attachment_id, $final_metadata) && '' !== (string) $wpdb->last_error) {
                // Preserve the failed write before readback/cache cleanup replaces its SQL cause.
                $write_errors[] = 'wp_update_attachment_metadata: ' . (string) $wpdb->last_error;
            }
        } catch (Throwable $error) { $write_errors[] = 'wp_update_attachment_metadata: ' . $error->getMessage(); }
        try { clean_post_cache($attachment_id); }
        catch (Throwable $error) { $write_errors[] = 'clean_post_cache: ' . $error->getMessage(); }

        $applied_rows = array();
        $progress_failures = array();
        $write_errors_reported = false;
        $actual_metadata = (array) wp_get_attachment_metadata($attachment_id);
        foreach ($registry_rows as $row) {
            if ($this->media_replacement_metadata_target_is_applied($row)) {
                $applied_rows[] = $row;
                continue;
            }
            $main = 'main' === (string) ($row['item_scope'] ?? 'main');
            $actual_file = $main ? ($actual_metadata['file'] ?? '') : ($actual_metadata['sizes'][(string) $row['size_name']]['file'] ?? '');
            $actual_mime = $main ? get_post_mime_type($attachment_id) : ($actual_metadata['sizes'][(string) $row['size_name']]['mime-type'] ?? '');
            $message = sprintf(
                __('Selected image metadata was not applied for attachment %1$d: expected %2$s (%3$s); current file: %4$s (%5$s).', 'ultracache'),
                $attachment_id, (string) $row['new_relative_path'], (string) $row['new_mime'], (string) $actual_file, (string) $actual_mime
            ) . ($main ? ' ' . sprintf(__('Current attached file: %s.', 'ultracache'), $this->get_media_replacement_current_attached_file_meta($attachment_id)) : '')
                . ($write_errors ? ' ' . implode(' | ', array_unique($write_errors)) : '');
            $resource_failures[] = $this->media_replacement_metadata_failure('apply', $row, $message);
            $write_errors_reported = !empty($write_errors);
            if (!$this->update_media_replacement_item_metadata_apply_result(absint($row['id']), array('status' => 'metadata_failed', 'error_message' => $message))) {
                $progress_failures[] = $this->media_replacement_metadata_failure('failure-state-write', $row,
                    __('Attachment failure state could not be saved.', 'ultracache'), $wpdb->last_error, true);
            }
        }

        if ($write_errors && !$write_errors_reported) {
            $this->record_media_replacement_resource_failure('metadata-native-write', 'metadata_native_write_failed', $registry_rows[0],
                array('code' => 'metadata_native_write_failed', 'message' => implode(' | ', array_unique($write_errors))));
        }
        $progress_failures = array_merge($progress_failures, $this->persist_media_replacement_attachment_items_applied($applied_rows));
        return array('updated' => !empty($applied_rows), 'itemsProcessed' => count($registry_rows),
            'progressPending' => !empty($progress_failures), 'progressFailures' => $progress_failures,
            'failures' => $resource_failures, 'message' => $resource_failures[0]['message'] ?? $progress_failures[0]['message'] ?? '');
    }


    private function get_media_replacement_metadata_apply_summary()
    {
        global $wpdb;
        $summary = array('total' => 0, 'metadataReady' => 0, 'metadataUpdated' => 0, 'metadataFailed' => 0,
            'failed' => 0, 'remainingToApply' => 0, 'metadataApplyItems' => 0, 'metadataApplyTotal' => 0, 'readError' => false);
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT attachment_id, SUM(status=%s) AS ready_rows, SUM(status=%s) AS failed_rows, SUM(status IN (%s,%s,%s,%s,%s)) AS applied_rows FROM %i WHERE status IN (%s,%s,%s,%s,%s,%s,%s,%s,%s) GROUP BY attachment_id',
                'metadata_ready', 'metadata_failed', 'metadata_updated', 'refs_scanned', 'cleanup_deleting', 'cleanup_deleted', 'cleanup_failed',
                $this->get_media_replacement_items_table_name(), 'metadata_ready', 'metadata_failed', 'metadata_updated', 'refs_scanned', 'cleanup_deleting', 'cleanup_deleted', 'cleanup_failed', 'metadata_restored', 'metadata_rollback_failed'
            ), ARRAY_A);
            if (!is_array($rows) || '' !== (string) $wpdb->last_error) { throw new RuntimeException((string) $wpdb->last_error); }
            foreach ($rows as $row) {
                $summary['total']++;
                if ((int) $row['ready_rows'] > 0) { $summary['metadataReady']++; }
                elseif ((int) $row['failed_rows'] > 0) { $summary['metadataFailed']++; }
                elseif ((int) $row['applied_rows'] > 0) { $summary['metadataUpdated']++; }
            }
            $summary['remainingToApply'] = $summary['metadataReady'];
            $summary['metadataApplyItems'] = $summary['metadataUpdated'];
            $summary['metadataApplyTotal'] = $summary['metadataReady'] + $summary['metadataUpdated'] + $summary['metadataFailed'];
        } catch (Throwable $error) {
            $this->media_replacement_metadata_failure('apply-summary-read', array(), __('Attachment metadata statistics are unavailable.', 'ultracache'), $error->getMessage());
            foreach ($summary as $key => $value) { $summary[$key] = 'readError' === $key ? true : null; }
        }
        return $summary;
    }

    /** Describe newly encoded bytes, including a repair after metadata_apply. */
    private function refresh_media_replacement_republished_metadata(array $row, $path, $size)
    {
        global $wpdb;
        $read = $this->media_replacement_rollback_io($path, static fn() => wp_getimagesize($path));
        if (!is_array($read['value'])) { throw new RuntimeException(__('Republished image dimensions could not be read:', 'ultracache') . ' ' . $path . ' ' . $read['cause']); }
        $fields = array('width' => (int) $read['value'][0], 'height' => (int) $read['value'][1], 'filesize' => (int) $size);
        $plan = $this->decode_media_replacement_json_array((string) $row['new_metadata_json']);
        $main = 'main' === ($row['item_scope'] ?? 'main');
        $key = $main ? 'planned_metadata' : 'new_size_entry';
        $plan[$key] = array_merge((array) ($plan[$key] ?? array()), $fields);
        $attachment_id = absint($row['attachment_id']);
        $metadata = wp_get_attachment_metadata($attachment_id);
        $size_name = (string) ($row['size_name'] ?? '');
        $current_file = $main ? ($metadata['file'] ?? '') : ($metadata['sizes'][$size_name]['file'] ?? '');
        $expected_file = $main ? $row['new_relative_path'] : basename($row['new_relative_path']);
        if ($this->media_replacement_item_status_has_applied_metadata($row['status'] ?? '') && is_array($metadata) && $current_file === $expected_file) {
            if ($main) { $metadata = array_merge($metadata, $fields); }
            else { $metadata['sizes'][$size_name] = array_merge($metadata['sizes'][$size_name], $fields); }
            $wpdb->last_error = '';
            $written = wp_update_attachment_metadata($attachment_id, $metadata);
            $write_error = (string) $wpdb->last_error;
            if ((false === $written && '' !== $write_error) || !$this->media_replacement_metadata_target_is_applied($row)) {
                throw new RuntimeException(__('Republished image metadata could not be saved:', 'ultracache') . ' ' . $path . ' ' . $write_error);
            }
            $metadata = (array) wp_get_attachment_metadata($attachment_id);
            $plan[$key] = $this->merge_media_replacement_image_fields((array) $plan[$key],
                $main ? $metadata : (array) ($metadata['sizes'][$size_name] ?? array()), $main);
            // Keep the existing per-file and attachment recovery descriptions
            // aligned with the real metadata, without changing original snapshots.
            if ($main) { $plan['planned_metadata'] = $metadata; }
            foreach ($this->get_media_replacement_attachment_plan_registry_rows($attachment_id) as $item) {
                if ('main' !== ($item['item_scope'] ?? '') || absint($item['id']) === absint($row['id'])) { continue; }
                $main_plan = $this->decode_media_replacement_json_array((string) $item['new_metadata_json']);
                $main_plan['planned_metadata'] = $metadata;
                if (!$this->update_media_replacement_item_metadata_apply_result(absint($item['id']), array('new_metadata_json' => wp_json_encode($main_plan)))) {
                    throw new RuntimeException(__('Republished image metadata bookkeeping could not be saved.', 'ultracache') . ' ' . $wpdb->last_error);
                }
            }
        }
        $row['new_metadata_json'] = wp_json_encode($plan);
        if (!$this->update_media_replacement_item_metadata_apply_result(absint($row['id']), array('new_metadata_json' => $row['new_metadata_json']))) {
            throw new RuntimeException(__('Republished file metadata bookkeeping could not be saved.', 'ultracache') . ' ' . $wpdb->last_error);
        }
        return $row;
    }

    private function retry_media_replacement_failed_metadata_updates()
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET status=%s, error_message=NULL, updated_at=%s WHERE status=%s',
            $table, 'metadata_ready', current_time('mysql', true), 'metadata_failed'));
        if (false === $updated) {
            $failure = $this->media_replacement_metadata_failure('retry-write', array(), __('Failed attachment metadata work could not be queued.', 'ultracache'), $wpdb->last_error, true);
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($failure['message']);
        }
        return max(0, (int) $updated);
    }

    private function update_media_replacement_item_metadata_apply_result($item_id, array $data)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $item_id     = absint($item_id);
        if ('' === $items_table || $item_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }

        $row = array(
            'updated_at' => current_time('mysql', true),
        );
        $formats = array('%s');

        foreach (array('new_metadata_json', 'status', 'error_message') as $key) {
            if (array_key_exists($key, $data)) {
                $row[$key] = $data[$key];
                $formats[] = '%s';
            }
        }

        if (isset($row['status'])) {
            $row['status'] = in_array((string) $row['status'], array('backup_restore_failed', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored', 'metadata_failed', 'metadata_rollback_failed', 'failed'), true) ? (string) $row['status'] : 'metadata_failed';
        }

        if (array_key_exists('error_message', $row) && null === $row['error_message']) {
            $row['error_message'] = null;
        }

        return false !== $wpdb->update(
            $items_table,
            $row,
            array('id' => $item_id),
            $formats,
            array('%d')
        );
    }

    private function get_media_replacement_current_attached_file_meta($attachment_id)
    {
        $value = get_post_meta(absint($attachment_id), '_wp_attached_file', true);
        return is_string($value) ? ltrim(str_replace('\\', '/', $value), '/') : '';
    }

    private function verify_media_replacement_attachment_metadata_switch($attachment_id, $new_attached_file, $new_mime)
    {
        $attachment_id     = absint($attachment_id);
        $new_attached_file = ltrim(str_replace('\\', '/', (string) $new_attached_file), '/');
        $new_mime          = sanitize_mime_type((string) $new_mime);

        if ($attachment_id <= 0 || '' === $new_attached_file || '' === $new_mime) {
            return false;
        }

        $stored_file = $this->get_media_replacement_current_attached_file_meta($attachment_id);
        if ($stored_file !== $new_attached_file) {
            return false;
        }

        if ((string) get_post_mime_type($attachment_id) !== $new_mime) {
            return false;
        }

        $stored_metadata = wp_get_attachment_metadata($attachment_id);
        if (!is_array($stored_metadata)) {
            return false;
        }

        $stored_metadata_file = isset($stored_metadata['file']) ? ltrim(str_replace('\\', '/', (string) $stored_metadata['file']), '/') : '';
        return $stored_metadata_file === $new_attached_file;
    }

    /** Check the selected resource, without prescribing unrelated native metadata. */
    private function media_replacement_metadata_target_is_applied(array $row)
    {
        if ('main' === (string) ($row['item_scope'] ?? 'main')) {
            return $this->verify_media_replacement_attachment_metadata_switch(
                $row['attachment_id'], $row['new_relative_path'], $row['new_mime']
            );
        }
        return $this->verify_media_replacement_intermediate_metadata_switch(
            $row['attachment_id'], $row['size_name'], $row['new_relative_path'], $row['new_mime']
        );
    }


    private function verify_media_replacement_intermediate_metadata_switch($attachment_id, $size_name, $new_relative, $new_mime)
    {
        $attachment_id = absint($attachment_id);
        $size_name     = substr(sanitize_key((string) $size_name), 0, 64);
        $new_filename  = basename(ltrim(str_replace('\\', '/', (string) $new_relative), '/'));
        $new_mime      = sanitize_mime_type((string) $new_mime);

        if ($attachment_id <= 0 || '' === $size_name || '' === $new_filename || '' === $new_mime) {
            return false;
        }

        $metadata = wp_get_attachment_metadata($attachment_id);
        if (empty($metadata['sizes']) || !is_array($metadata['sizes']) || empty($metadata['sizes'][$size_name]) || !is_array($metadata['sizes'][$size_name])) {
            return false;
        }

        $entry = $metadata['sizes'][$size_name];
        $file  = isset($entry['file']) ? (string) $entry['file'] : '';
        $mime  = isset($entry['mime-type']) ? sanitize_mime_type((string) $entry['mime-type']) : '';

        return $file === $new_filename && ('' === $mime || $mime === $new_mime);
    }


    private function persist_media_replacement_metadata_applied_plan($item_id, array $plan)
    {
        $item_id = absint($item_id);
        if ($item_id <= 0) {
            return false;
        }

        $plan['metadata_update_pending']    = false;
        $plan['metadata_updated']           = true;
        $plan['database_replacement_ready'] = true;
        $plan['metadata_updated_at']        = current_time('mysql', true);

        $metadata_json = function_exists('wp_json_encode') ? wp_json_encode($plan) : '{}';
        return $this->update_media_replacement_item_metadata_apply_result($item_id, array(
            'new_metadata_json' => is_string($metadata_json) ? $metadata_json : '{}',
            'status'            => 'metadata_updated',
            'error_message'     => null,
        ));
    }


    public function apply_media_library_replacement_metadata_updates($args = array())
    {
        global $wpdb;
        if (!$this->ensure_media_replacement_tables()) {
            return array('success' => false, 'message' => __('Media Library replacement registry tables are not available.', 'ultracache'));
        }


        $args = is_array($args) ? $args : array();
        $limit = isset($args['limit']) ? absint($args['limit']) : 50;
        $limit = max(1, min(250, $limit));

        $deferred = array_values(array_unique(array_filter(array_map('absint', (array) ($args['deferred_attachment_ids'] ?? array())))));
        $rows = $this->get_media_replacement_attachment_metadata_apply_rows($limit, $deferred);
        $updated = 0;
        $failed = 0;
        $recoverable = 0;
        $failures = array();

        foreach ($rows as $row) {
            try { $result = $this->apply_media_replacement_attachment_metadata_plan($row); }
            catch (Throwable $error) { $result = array('updated' => false, 'message' => $error->getMessage()); }
            if (!empty($result['updated']) || !empty($result['itemsProcessed'])) {
                $updated += !empty($result['updated']) ? 1 : 0;
                if (!empty($result['progressPending'])) {
                    $recoverable++; $deferred[] = absint($row['attachment_id']);
                    $failures = array_merge($failures, (array) $result['progressFailures']);
                }
                if (!empty($result['failures'])) {
                    $failed += count($result['failures']);
                    $failures = array_merge($failures, $result['failures']);
                }
            } elseif (!empty($result['recoverable']) || !empty($result['retryRequired'])) {
                $recoverable++; $deferred[] = absint($row['attachment_id']);
                $failures[] = $this->media_replacement_metadata_failure('apply', array(
                    'id' => $row['main_item_id'] ?? 0, 'attachment_id' => $row['attachment_id'], 'old_attached_file' => $row['old_attached_file'],
                ), $result['message'], '', true);
            } else {
                $failed++;
                $message = wp_strip_all_tags((string) ($result['message'] ?? __('Attachment metadata switch failed.', 'ultracache')));
                $failures[] = $this->media_replacement_metadata_failure('apply', array(
                    'id' => $row['main_item_id'] ?? 0, 'attachment_id' => $row['attachment_id'], 'old_attached_file' => $row['old_attached_file'],
                ), $message);
                if (false === $wpdb->update($this->get_media_replacement_items_table_name(),
                    array('status' => 'metadata_failed', 'error_message' => $message, 'updated_at' => current_time('mysql', true)),
                    array('attachment_id' => absint($row['attachment_id']), 'status' => 'metadata_ready'), array('%s', '%s', '%s'), array('%d', '%s'))) {
                    $recoverable++; $deferred[] = absint($row['attachment_id']);
                    $failures[] = $this->media_replacement_metadata_failure('failure-state-write', array('attachment_id' => $row['attachment_id']), __('Attachment failure state could not be saved.', 'ultracache'), $wpdb->last_error, true);
                }
            }
        }

        $summary  = $this->get_media_replacement_metadata_apply_summary();
        $summary_known = empty($summary['readError']);
        $has_more = !empty($this->get_media_replacement_attachment_metadata_apply_rows(1, $deferred));
        $total    = max(0, (int) $summary['metadataApplyTotal']);
        $progress = $total > 0 ? min(100, round(((int) $summary['metadataApplyItems'] / $total) * 100, 1)) : 100;

        if ($recoverable > 0 || $deferred) {
            return array(
                'success'          => false,
                'partial'          => true,
                'metadataStatisticsAvailable' => false,
                'message'          => $failures[0]['message'] ?? __('Attachment progress from this attempt needs reconciliation. Other selected resources continue; retry the metadata phase after restoring storage.', 'ultracache'),
                'failures'         => $failures,
                'httpStatus'       => 500,
                'status'           => 'metadata_reconcile_required',
                'hasMore'          => $has_more,
                'batchUpdated'     => $updated,
                'batchFailed'      => $failed,
                'batchRecoverable' => $recoverable,
                'deferredAttachmentIds' => $deferred,
            );
        }

        return array(
            'success'             => 0 === $failed && (!$summary_known || 0 === (int) $summary['metadataFailed']),
            'message'             => $failed > 0 || ($summary_known && (int) $summary['metadataFailed'] > 0)
                ? __('An attachment metadata switch failed. Independent replacements continue; retry the failed attachments after this attempt.', 'ultracache') . (!empty($failures) ? ' ' . $failures[0]['message'] : '')
                : (!$summary_known ? __('Attachment metadata work was processed; its counters are unavailable. See Error History.', 'ultracache') : ($has_more
                ? sprintf(
                    /* translators: 1: updated attachment count, 2: prepared attachment count. */
                    __('Media Library replacement metadata switch is in progress: %1$d of %2$d attachments updated.', 'ultracache'),
                    (int) $summary['metadataUpdated'],
                    $total
                )
                : sprintf(
                    /* translators: %d: updated attachment count. */
                    __('Media Library replacement switched attachment metadata for %d attachments.', 'ultracache'),
                    (int) $summary['metadataUpdated']
                ))),
            'status'              => (int) $summary['metadataFailed'] > 0 ? 'metadata_apply_failed' : ($has_more ? 'metadata_applying' : 'metadata_updated'),
            'hasMore'             => $has_more,
            'batchSize'           => $limit,
            'batchUpdated'        => $updated,
            'batchFailed'         => $failed,
            'failures'            => $failures,
            'metadataPrepared'    => $summary_known ? (int) $summary['metadataReady'] : null,
            'metadataUpdated'     => $summary_known ? (int) $summary['metadataUpdated'] : null,
            'remainingMetadata'   => $summary_known ? (int) $summary['remainingToApply'] : null,
            'metadataFailed'      => $summary_known ? (int) $summary['metadataFailed'] : null,
            'progressPercent'     => $summary_known ? $progress : null,
            'metadataStatisticsAvailable' => $summary_known,
            'filesCopiedOnly'     => false,
            'metadataPlanReady'   => false,
            'metadataUpdatedDone' => $summary_known ? (!$has_more && 0 === (int) $summary['metadataFailed']) : null,
            'databaseReplaced'    => false,
            'nextStep'            => $has_more
                ? __('Continue switching attachment metadata in chunks. Site content references have not been replaced.', 'ultracache')
                : __('Next step: scan database references for the old image URLs and paths. Site content references have not been replaced yet.', 'ultracache'),
        );
    }


    private function get_media_replacement_metadata_rollback_rows($limit = 50, $after_id = 0)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE status <> %s AND id > %d ORDER BY id ASC LIMIT %d',
            $this->get_media_replacement_items_table_name(), 'excluded', max(0, (int) $after_id), max(1, min(251, (int) $limit))
        ), ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $message = __('Metadata rollback work could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        return $rows;
    }

    private function get_media_replacement_metadata_rollback_summary()
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT status, COUNT(*) AS item_count FROM %i GROUP BY status',
                $items_table
            ),
            ARRAY_A
        );

        $summary = array(
            'total'                   => 0,
            'metadataUpdated'         => 0,
            'refsScanned'             => 0,
            'metadataRestored'        => 0,
            'metadataRollbackFailed'  => 0,
            'metadataFailed'          => 0,
            'pendingMetadataRollback' => 0,
            'metadataRollbackTotal'   => 0,
        );

        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $message = __('Metadata rollback statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('rollback-metadata', 'rollback_metadata_statistics_read_failed', array(), array('code' => 'rollback_metadata_statistics_read_failed', 'message' => $message));
            return array_fill_keys(array_keys($summary), null) + array('readError' => $message);
        }

        foreach ((array) $rows as $row) {
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count  = isset($row['item_count']) ? max(0, (int) $row['item_count']) : 0;
            $summary['total'] += $count;

            if (in_array($status, array('metadata_updated', 'cleanup_deleting', 'cleanup_failed', 'cleanup_deleted'), true)) {
                $summary['metadataUpdated'] += $count;
            } elseif ('refs_scanned' === $status) {
                $summary['refsScanned'] += $count;
            } elseif (in_array($status, array('metadata_restored', 'backup_restore_failed'), true)) {
                $summary['metadataRestored'] += $count;
            } elseif ('metadata_rollback_failed' === $status) {
                $summary['metadataRollbackFailed'] += $count;
            } elseif ('metadata_failed' === $status) {
                $summary['metadataFailed'] += $count;
            }
        }

        $summary['pendingMetadataRollback'] = max(0, (int) $summary['metadataUpdated'] + (int) $summary['refsScanned'] + (int) $summary['metadataRollbackFailed']);
        $summary['metadataRollbackTotal'] = max(0, (int) $summary['pendingMetadataRollback'] + (int) $summary['metadataRestored']);
        return $summary;
    }

    private function verify_media_replacement_attachment_metadata_restore($attachment_id, $old_attached_file, $old_mime, array $old_metadata)
    {
        $attachment_id     = absint($attachment_id);
        $old_attached_file = ltrim(str_replace('\\', '/', (string) $old_attached_file), '/');
        $old_mime          = sanitize_mime_type((string) $old_mime);

        if ($attachment_id <= 0 || '' === $old_attached_file || '' === $old_mime) {
            return false;
        }

        $stored_file = $this->get_media_replacement_current_attached_file_meta($attachment_id);
        if ($stored_file !== $old_attached_file) {
            return false;
        }

        if ((string) get_post_mime_type($attachment_id) !== $old_mime) {
            return false;
        }

        $stored_metadata = wp_get_attachment_metadata($attachment_id);
        if (!is_array($stored_metadata)) {
            return false;
        }

        $stored_metadata_file = isset($stored_metadata['file']) ? ltrim(str_replace('\\', '/', (string) $stored_metadata['file']), '/') : '';
        $old_metadata_file    = isset($old_metadata['file']) ? ltrim(str_replace('\\', '/', (string) $old_metadata['file']), '/') : $old_attached_file;

        return '' !== $stored_metadata_file && $stored_metadata_file === $old_metadata_file && $stored_metadata_file === $old_attached_file;
    }


    private function verify_media_replacement_intermediate_metadata_restore($attachment_id, $size_name, array $old_size_entry)
    {
        $attachment_id = absint($attachment_id);
        $size_name     = substr(sanitize_key((string) $size_name), 0, 64);
        $old_file      = isset($old_size_entry['file']) ? (string) $old_size_entry['file'] : '';
        $old_mime      = isset($old_size_entry['mime-type']) ? sanitize_mime_type((string) $old_size_entry['mime-type']) : '';

        if ($attachment_id <= 0 || '' === $size_name || '' === $old_file) {
            return false;
        }

        $metadata = wp_get_attachment_metadata($attachment_id);
        if (empty($metadata['sizes']) || !is_array($metadata['sizes']) || empty($metadata['sizes'][$size_name]) || !is_array($metadata['sizes'][$size_name])) {
            return false;
        }

        $entry = $metadata['sizes'][$size_name];
        $file = isset($entry['file']) ? (string) $entry['file'] : '';
        $mime = isset($entry['mime-type']) ? sanitize_mime_type((string) $entry['mime-type']) : '';

        return $file === $old_file && ('' === $old_mime || $mime === $old_mime);
    }

    private function rollback_media_replacement_intermediate_metadata(array $row, $restore_destination_backup = true)
    {
        $item_id       = isset($row['id']) ? absint($row['id']) : 0;
        $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
        $size_name     = isset($row['size_name']) ? substr(sanitize_key((string) $row['size_name']), 0, 64) : '';

        if ($item_id <= 0 || $attachment_id <= 0 || '' === $size_name) {
            return array('restored' => false, 'message' => __('Invalid Media Library replacement intermediate metadata rollback row.', 'ultracache'));
        }

        $source = $this->get_media_replacement_rollback_original_resource($row);
        if (empty($source['available'])) { return array('restored' => false, 'code' => $source['code'], 'message' => $source['message']); }

        $plan = $this->decode_media_replacement_json_array(isset($row['new_metadata_json']) ? (string) $row['new_metadata_json'] : '');

        global $wpdb; $wpdb->last_error = '';
        $current_metadata = wp_get_attachment_metadata($attachment_id);
        if ('' !== (string) $wpdb->last_error) { return array('restored' => false, 'code' => 'rollback_metadata_read_failed', 'message' => $source['path'] . ' ' . (string) $wpdb->last_error); }
        $current_metadata = is_array($current_metadata) ? $current_metadata : array();
        $current_entry = isset($current_metadata['sizes'][$size_name]) && is_array($current_metadata['sizes'][$size_name]) ? $current_metadata['sizes'][$size_name] : array();
        $original_name = wp_basename((string) $row['old_file_path']);
        $old_entry = isset($plan['old_size_entry']) && is_array($plan['old_size_entry']) ? $plan['old_size_entry'] : array();
        $restored_entry = $current_entry;
        $restored_entry['file'] = $original_name;
        $restored_entry['mime-type'] = $source['mime'];
        foreach (array('width', 'height') as $field) { if (null !== $source[$field]) { $restored_entry[$field] = $source[$field]; } elseif (isset($old_entry[$field])) { $restored_entry[$field] = $old_entry[$field]; } }
        if (array_key_exists('filesize', $old_entry) && null !== $source['size']) { $restored_entry['filesize'] = $source['size']; }
        else { unset($restored_entry['filesize']); }
        $write_error = '';
        if ($current_entry !== $restored_entry) {
            $current_metadata['sizes'][$size_name] = $restored_entry;
            global $wpdb; $wpdb->last_error = '';
            $write = $this->media_replacement_rollback_io($source['path'], static fn() => wp_update_attachment_metadata($attachment_id, $current_metadata));
            $write_error = trim($write['cause'] . ' ' . (string) $wpdb->last_error);
            $clear = $this->media_replacement_rollback_io($source['path'], static fn() => clean_post_cache($attachment_id));
            if ('' !== $clear['cause']) { $source['warnings'][] = array('code' => 'rollback_runtime_refresh_failed', 'message' => $source['path'] . ' ' . $clear['cause']); }
        }

        if (!$this->verify_media_replacement_intermediate_metadata_restore($attachment_id, $size_name, $restored_entry)) {
            return array('restored' => false, 'code' => 'rollback_metadata_write_failed', 'message' => __('Intermediate metadata could not be restored:', 'ultracache') . ' ' . $source['path'] . ' ' . $write_error);
        }
        if ('' !== $write_error) { $source['warnings'][] = array('code' => 'rollback_metadata_hook_failed', 'message' => $source['path'] . ' ' . $write_error); }

        $plan['metadata_update_pending']    = false;
        $plan['metadata_updated']           = false;
        $plan['metadata_restored']          = true;
        $plan['metadata_restored_at']       = current_time('mysql', true);
        $plan['database_replacement_ready'] = false;
        $plan['restored_size_entry']        = $restored_entry;

        $metadata_json = function_exists('wp_json_encode') ? wp_json_encode($plan) : '{}';
        $updated = $this->update_media_replacement_item_metadata_apply_result($item_id, array(
            'new_metadata_json' => is_string($metadata_json) ? $metadata_json : '{}',
            'status'            => 'backup_restore_failed' === (string) $row['status'] ? 'backup_restore_failed' : 'metadata_restored',
            'error_message'     => null,
        ));

        if (!$updated) {
            global $wpdb;
            return array('restored' => false, 'metadataRestored' => true, 'code' => 'rollback_metadata_completion_write_failed', 'message' => __('Intermediate metadata was restored, but its progress could not be stored:', 'ultracache') . ' ' . $source['path'] . ' ' . (string) $wpdb->last_error);
        }
        if ($restore_destination_backup) {
            $backup_restore = $this->restore_media_replacement_destination_backup($row);
            if (empty($backup_restore['restored'])) { return array_merge($backup_restore, array('metadataRestored' => true, 'backupFailed' => true, 'code' => 'rollback_destination_failed')); }
        }
        return array('restored' => true, 'metadataRestored' => true, 'message' => '', 'warnings' => $source['warnings']);
    }


    private function rollback_media_replacement_item_metadata(array $row, $restore_destination_backup = true)
    {
        if ($this->is_media_replacement_intermediate_item_row($row)) {
            return $this->rollback_media_replacement_intermediate_metadata($row, $restore_destination_backup);
        }

        $item_id       = isset($row['id']) ? absint($row['id']) : 0;
        $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
        if ($item_id <= 0 || $attachment_id <= 0) {
            return array('restored' => false, 'message' => __('Invalid Media Library replacement metadata rollback row.', 'ultracache'));
        }

        $source = $this->get_media_replacement_rollback_original_resource($row);
        if (empty($source['available'])) { return array('restored' => false, 'code' => $source['code'], 'message' => $source['message']); }

        $plan = $this->decode_media_replacement_json_array(isset($row['new_metadata_json']) ? (string) $row['new_metadata_json'] : '');
        $old_attached_file = ltrim(str_replace('\\', '/', (string) ($row['old_relative_path'] ?? '')), '/');
        if ('' === $old_attached_file) { $old_attached_file = (string) $this->get_uploads_relative_path_from_source($source['path']); }
        if ('' === $old_attached_file) { return array('restored' => false, 'code' => 'rollback_original_path_unavailable', 'message' => __('The original attachment path could not be resolved:', 'ultracache') . ' ' . $source['path']); }
        $old_mime = $source['mime'];
        $old_metadata      = isset($plan['old_metadata']) && is_array($plan['old_metadata']) ? $plan['old_metadata'] : array();

        global $wpdb; $wpdb->last_error = '';
        $current_attached_file = $this->get_media_replacement_current_attached_file_meta($attachment_id);
        $current_mime          = sanitize_mime_type((string) get_post_mime_type($attachment_id));
        $current_metadata      = wp_get_attachment_metadata($attachment_id);
        if ('' !== (string) $wpdb->last_error) {
            return array('restored' => false, 'code' => 'rollback_metadata_read_failed', 'message' => __('Current attachment metadata could not be read:', 'ultracache') . ' ' . $source['path'] . ' ' . (string) $wpdb->last_error);
        }

        $current_metadata = is_array($current_metadata) ? $current_metadata : array();
        $restored_metadata = $current_metadata;
        $restored_metadata['file'] = $old_attached_file;
        foreach (array('width', 'height') as $field) { if (null !== $source[$field]) { $restored_metadata[$field] = $source[$field]; } elseif (isset($old_metadata[$field])) { $restored_metadata[$field] = $old_metadata[$field]; } }
        if (array_key_exists('filesize', $old_metadata) && null !== $source['size']) { $restored_metadata['filesize'] = $source['size']; }
        else { unset($restored_metadata['filesize']); }
        global $wpdb; $write_errors = array();
        if ($current_mime !== $old_mime) {
            $wpdb->last_error = '';
            $write = $this->media_replacement_rollback_io($source['path'], static fn() => wp_update_post(array('ID' => $attachment_id, 'post_mime_type' => $old_mime), true));
            if ('' !== $write['cause'] || '' !== (string) $wpdb->last_error) { $write_errors[] = trim($write['cause'] . ' ' . (string) $wpdb->last_error); }
        }
        if ($current_attached_file !== $old_attached_file) {
            $wpdb->last_error = '';
            $write = $this->media_replacement_rollback_io($source['path'], static fn() => update_attached_file($attachment_id, $old_attached_file));
            if ('' !== $write['cause'] || '' !== (string) $wpdb->last_error) { $write_errors[] = trim($write['cause'] . ' ' . (string) $wpdb->last_error); }
        }
        if ($current_metadata !== $restored_metadata) {
            $wpdb->last_error = '';
            $write = $this->media_replacement_rollback_io($source['path'], static fn() => wp_update_attachment_metadata($attachment_id, $restored_metadata));
            if ('' !== $write['cause'] || '' !== (string) $wpdb->last_error) { $write_errors[] = trim($write['cause'] . ' ' . (string) $wpdb->last_error); }
        }
        $clear = $this->media_replacement_rollback_io($source['path'], static fn() => clean_post_cache($attachment_id));
        if ('' !== $clear['cause']) { $source['warnings'][] = array('code' => 'rollback_runtime_refresh_failed', 'message' => $source['path'] . ' ' . $clear['cause']); }
        if (!$this->verify_media_replacement_attachment_metadata_restore($attachment_id, $old_attached_file, $old_mime, $restored_metadata)) {
            return array('restored' => false, 'code' => 'rollback_metadata_write_failed', 'message' => __('Main attachment metadata could not be restored:', 'ultracache') . ' ' . $source['path'] . ' ' . implode(' ', $write_errors));
        }
        foreach ($write_errors as $cause) { $source['warnings'][] = array('code' => 'rollback_metadata_hook_failed', 'message' => $source['path'] . ' ' . $cause); }

        $plan['metadata_update_pending']   = false;
        $plan['metadata_updated']          = false;
        $plan['metadata_restored']         = true;
        $plan['metadata_restored_at']      = current_time('mysql', true);
        $plan['restored_attached_file']    = $old_attached_file;
        $plan['restored_post_mime_type']   = $old_mime;
        $plan['database_replacement_ready']= false;

        $metadata_json = function_exists('wp_json_encode') ? wp_json_encode($plan) : '{}';
        $updated = $this->update_media_replacement_item_metadata_apply_result($item_id, array(
            'new_metadata_json' => is_string($metadata_json) ? $metadata_json : '{}',
            'status'            => 'backup_restore_failed' === (string) $row['status'] ? 'backup_restore_failed' : 'metadata_restored',
            'error_message'     => null,
        ));

        if (!$updated) {
            return array('restored' => false, 'metadataRestored' => true, 'code' => 'rollback_metadata_completion_write_failed', 'message' => __('Main metadata was restored, but its progress could not be stored:', 'ultracache') . ' ' . $source['path'] . ' ' . (string) $wpdb->last_error);
        }
        if ($restore_destination_backup) {
            $backup_restore = $this->restore_media_replacement_destination_backup($row);
            if (empty($backup_restore['restored'])) { return array_merge($backup_restore, array('metadataRestored' => true, 'backupFailed' => true, 'code' => 'rollback_destination_failed')); }
        }
        return array('restored' => true, 'metadataRestored' => true, 'message' => '', 'warnings' => $source['warnings']);
    }

    public function rollback_media_library_replacement_metadata_updates($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) { return array('success' => false, 'message' => __('Media replacement storage is unavailable.', 'ultracache')); }
        global $wpdb;
        $args = is_array($args) ? $args : array();
        $restore_backups = !array_key_exists('restore_destination_backups', $args) || !empty($args['restore_destination_backups']);
        $limit = max(1, min(250, (int) ($args['limit'] ?? 50)));
        $cursor = max(0, (int) ($args['after_id'] ?? 0));
        $rows = $this->get_media_replacement_metadata_rollback_rows($limit + 1, $cursor);
        $more = count($rows) > $limit; $rows = array_slice($rows, 0, $limit);
        $restored = 0; $failed = 0; $errors = array(); $warnings = array(); $state_error = '';
        foreach ($rows as $row) {
            $cursor = (int) $row['id'];
            try { $result = $this->rollback_media_replacement_item_metadata($row, $restore_backups); }
            catch (Throwable $error) { $result = array('restored' => false, 'code' => 'rollback_metadata_failed', 'message' => $error->getMessage()); }
            foreach ((array) ($result['warnings'] ?? array()) as $warning) {
                $warnings[] = $this->record_media_replacement_resource_failure('rollback-metadata', (string) $warning['code'], $row, $warning);
            }
            if (!empty($result['restored'])) { $restored++; continue; }
            $failed++;
            $errors[] = $this->record_media_replacement_resource_failure('rollback-metadata', 'rollback_metadata_failed', $row,
                array('code' => $result['code'] ?? 'rollback_metadata_failed', 'message' => (string) $result['message']));
            if (!$this->update_media_replacement_item_metadata_apply_result($cursor, array(
                'status' => !empty($result['metadataRestored']) ? (isset($result['backupFailed']) ? 'backup_restore_failed' : 'metadata_restored') : 'metadata_rollback_failed',
                'error_message' => (string) $result['message'],
            ))) {
                $state_error = __('Metadata rollback progress could not be stored.', 'ultracache') . ' ' . (string) $wpdb->last_error;
                $errors[] = $this->record_media_replacement_resource_failure('rollback-metadata', 'rollback_metadata_progress_write_failed', $row, array('code' => 'rollback_metadata_progress_write_failed', 'message' => $state_error));
            }
        }
        $summary = $this->get_media_replacement_metadata_rollback_summary();
        $cause = $errors ? $errors[0]['message'] : (string) ($args['prior_error'] ?? '');
        return array('success' => '' === $cause, 'blocked' => '' !== $cause, 'hasMore' => $more, 'cursorItemId' => $cursor,
            'message' => ('' !== $cause ? $cause . ' ' : '') . sprintf(__('Processed %d file metadata records in this chunk.', 'ultracache'), count($rows)),
            'status' => $more ? 'metadata_rollback_running' : ('' === $cause ? 'metadata_rollback_complete' : 'metadata_rollback_failed'),
            'batchProcessed' => count($rows), 'batchRestored' => $restored, 'batchFailed' => $failed, 'errors' => $errors, 'warnings' => $warnings,
            'metadataRestored' => $summary['metadataRestored'], 'pendingMetadataRollback' => $summary['pendingMetadataRollback'],
            'metadataRollbackFailed' => $summary['metadataRollbackFailed'], 'metadataRollbackTotal' => $summary['metadataRollbackTotal'],
            'summaryReadError' => (string) ($summary['readError'] ?? ''), 'failureStateWriteError' => $state_error,
            'metadataRolledBack' => empty($summary['readError']) ? !$more && '' === $cause : null);
    }




}
