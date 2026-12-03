<?php
/**
 * UltraCache Media Library replacement file copying and destination validation.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Files_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom Media Library replacement registry tables with validated table identifiers.

    private function get_media_replacement_copy_rows($limit = 50, array $write_failures = array())
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $limit       = max(1, min(250, absint($limit)));

        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        // A genuine failed row-status write must not select that same row on
        // every chunk. Retry clears these actual failed attempts for another try.
        $deferred = empty($write_failures) ? '' : ' AND id NOT IN (' . implode(',', array_map('absint', array_keys($write_failures))) . ')';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, source_format, target_format, fallback_format, old_relative_path, generated_file_path, new_relative_path, new_url, new_file_path, old_size, new_size, destination_existed, destination_overwritten, destination_previous_size, destination_previous_hash, destination_backup_path, destination_backup_size, destination_backup_hash, destination_published_size, destination_published_hash, decision, status FROM %i WHERE status = %s' . $deferred . ' ORDER BY id ASC LIMIT %d',
                $items_table,
                'matched',
                $limit
            ),
            ARRAY_A
        );

        return $this->require_media_replacement_work_rows($rows, 'copy');
    }

    private function require_media_replacement_work_rows($rows, $action)
    {
        global $wpdb;
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $message = __('Actual replacement work could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure($action, 'replacement_work_read_failed', array(), array('code' => 'replacement_work_read_failed', 'message' => $message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        return $rows;
    }

    private function get_media_replacement_failed_copy_work()
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, error_message FROM %i WHERE status = %s ORDER BY id ASC LIMIT 1', $this->get_media_replacement_items_table_name(), 'failed'), ARRAY_A);
        return $this->require_media_replacement_work_rows($rows, 'copy-failure');
    }

    private function get_media_replacement_copy_summary()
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
                    'SELECT status, COUNT(*) AS item_count, SUM(new_size) AS new_total, SUM(destination_overwritten) AS overwritten_total FROM %i GROUP BY status',
                    $items_table
                ),
                ARRAY_A
            );
            $read_error = (string) $wpdb->last_error;
        } catch (Throwable $error) { $read_error = $error->getMessage(); }

        $summary = array(
            'total'             => 0,
            'matched'           => 0,
            'copied'            => 0,
            'metadata_ready'    => 0,
            'metadata_updated'  => 0,
            'refs_scanned'      => 0,
            'metadata_restored' => 0,
            'metadata_rollback_failed' => 0,
            'metadata_failed'   => 0,
            'skipped'           => 0,
            'failed'            => 0,
            'pending'           => 0,
            'blocked'           => 0,
            'blocked_dependency'=> 0,
            'excluded'          => 0,
            'copiedBytes'       => 0,
            'overwritten'       => 0,
            'remainingToCopy'   => 0,
            'copyProgressItems' => 0,
            'copyProgressTotal' => 0,
        );

        if (!is_array($rows) || '' !== $read_error) {
            $message = __('Replacement copy statistics could not be read.', 'ultracache') . ' ' . $read_error;
            $this->record_media_replacement_resource_failure('copy-statistics', 'copy_statistics_read_failed', array(), array('code' => 'copy_statistics_read_failed', 'message' => $message));
            return array_merge(array_fill_keys(array_keys($summary), null), array('statisticsAvailable' => false));
        }
        $summary['statisticsAvailable'] = true;

        foreach ((array) $rows as $row) {
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count  = isset($row['item_count']) ? max(0, (int) $row['item_count']) : 0;
            if ('excluded' !== $status) {
                $summary['total'] += $count;
            }
            if (array_key_exists($status, $summary)) {
                $summary[$status] += $count;
            }
            if (in_array($status, array('copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored'), true)) {
                $summary['copiedBytes'] += isset($row['new_total']) ? max(0, (int) $row['new_total']) : 0;
                $summary['overwritten'] += isset($row['overwritten_total']) ? max(0, (int) $row['overwritten_total']) : 0;
            }
        }

        $summary['remainingToCopy']   = max(0, (int) $summary['matched']);
        $summary['copyProgressItems'] = max(0, (int) $summary['copied'] + (int) $summary['metadata_ready'] + (int) $summary['metadata_updated'] + (int) $summary['refs_scanned'] + (int) $summary['metadata_restored']);
        $summary['copyProgressTotal'] = max(0, (int) $summary['copyProgressItems'] + (int) $summary['matched']);

        return $summary;
    }

    private function update_media_replacement_item_copy_result($item_id, array $data)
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
        $string_fields = array(
            'generated_file_path',
            'new_relative_path',
            'new_url',
            'new_file_path',
            'destination_previous_hash',
            'destination_backup_path',
            'destination_backup_hash',
            'destination_published_hash',
            'new_metadata_json',
            'status',
            'error_message',
        );
        $integer_fields = array(
            'new_size',
            'destination_existed',
            'destination_overwritten',
            'destination_previous_size',
            'destination_backup_size',
            'destination_published_size',
        );

        foreach ($string_fields as $key) {
            if (array_key_exists($key, $data)) {
                $row[$key] = $data[$key];
                $formats[] = '%s';
            }
        }
        foreach ($integer_fields as $key) {
            if (array_key_exists($key, $data)) {
                $row[$key] = max(0, (int) $data[$key]);
                $formats[] = '%d';
            }
        }

        if (isset($row['status'])) {
            $row['status'] = in_array((string) $row['status'], array('matched', 'copied', 'metadata_ready', 'metadata_updated', 'metadata_failed', 'metadata_restored', 'backup_restore_failed', 'skipped', 'failed'), true) ? (string) $row['status'] : 'failed';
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

    private function build_media_replacement_destination_file_path($relative_path)
    {
        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        if (empty($uploads['basedir'])) {
            return '';
        }

        $relative_path = ltrim(str_replace('\\', '/', (string) $relative_path), '/');
        if ('' === $relative_path || false !== strpos($relative_path, "\0")) {
            return '';
        }

        foreach (explode('/', $relative_path) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                return '';
            }
        }

        return trailingslashit(wp_normalize_path((string) $uploads['basedir'])) . $relative_path;
    }

    private function get_media_replacement_other_destination_owner($item_id, $relative_path)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $item_id = absint($item_id);
        $relative_path = ltrim(str_replace('\\', '/', (string) $relative_path), '/');
        if ('' === $items_table || $item_id <= 0 || '' === $relative_path || !($wpdb instanceof wpdb)) {
            return array();
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, generated_file_path, status FROM %i WHERE id <> %d AND new_relative_path = %s AND status NOT IN (%s, %s) ORDER BY id ASC LIMIT 1",
                $items_table,
                $item_id,
                $relative_path,
                'skipped',
                'failed'
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : array();
    }

    private function get_media_replacement_file_fingerprint($path)
    {
        $path = wp_normalize_path((string) $path);
        if ('' === $path) {
            return array('size' => 0, 'hash' => '');
        }
        $filesystem = $this->optimized_storage_filesystem();
        $read = $this->media_replacement_rollback_io($path, static function () use ($filesystem, $path) {
            if (!$filesystem) { throw new RuntimeException('The selected filesystem is unavailable.'); }
            if (get_class($filesystem) === 'WP_Filesystem_Direct') {
                $hash = hash_file('sha256', $path);
                $size = filesize($path);
                return is_string($hash) && $size !== false ? array('hash' => $hash, 'size' => $size) : false;
            }
            $bytes = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $path));
            return is_string($bytes) ? array('hash' => hash('sha256', $bytes), 'size' => strlen($bytes)) : false;
        });
        if (!is_array($read['value'])) {
            ultracache_filesystem_failure('media replacement fingerprint read failed', array('path' => $path,
                'context' => 'media_replacement_fingerprint', 'native_error' => $read['cause']));
            return array('size' => 0, 'hash' => '');
        }
        $size = $read['value']['size'];
        $hash = $read['value']['hash'];

        return array(
            'size' => max(0, $size),
            'hash' => is_string($hash) && preg_match('/^[a-f0-9]{64}$/', strtolower($hash)) ? strtolower($hash) : '',
        );
    }

    private function media_replacement_files_are_identical($source_file, $destination_file)
    {
        $source = $this->get_media_replacement_file_fingerprint($source_file);
        $destination = $this->get_media_replacement_file_fingerprint($destination_file);

        return $source['size'] > 0
            && $source['size'] === $destination['size']
            && '' !== $source['hash']
            && '' !== $destination['hash']
            && hash_equals($source['hash'], $destination['hash']);
    }

    private function build_media_replacement_atomic_temp_path($target_file)
    {
        $target_file = wp_normalize_path((string) $target_file);
        $target_format = strtolower((string) pathinfo($target_file, PATHINFO_EXTENSION));
        if ('' === $target_file || !in_array($target_format, array('avif', 'webp'), true)) {
            return '';
        }

        $token = strtolower((string) wp_generate_password(16, false, false));
        $token = preg_replace('/[^a-z0-9_-]/', '', $token);
        if (!is_string($token) || '' === $token) {
            $token = substr(md5(wp_generate_uuid4() . microtime(true)), 0, 16);
        }

        $stem = sanitize_file_name((string) pathinfo(basename($target_file), PATHINFO_FILENAME));
        if ('' === $stem) {
            $stem = 'ultracache-replacement';
        }

        return trailingslashit(dirname($target_file)) . '.' . $stem . '.uc-tmp-' . $token . '.' . $target_format;
    }

    private function get_media_replacement_backup_root()
    {
        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        if (empty($uploads['basedir'])) {
            return '';
        }

        return trailingslashit(wp_normalize_path((string) $uploads['basedir']))
            . 'ultracache/media-replacement-backups/current';
    }

    private function build_media_replacement_backup_path($item_id, $target_file, $previous_hash)
    {
        $root = $this->get_media_replacement_backup_root();
        $item_id = absint($item_id);
        $target_file = wp_normalize_path((string) $target_file);
        $previous_hash = strtolower((string) $previous_hash);
        if ('' === $root || $item_id <= 0 || '' === $target_file || !preg_match('/^[a-f0-9]{64}$/', $previous_hash)) {
            return '';
        }

        $filename = sanitize_file_name($item_id . '-' . substr($previous_hash, 0, 16) . '-' . basename($target_file));
        return '' !== $filename ? trailingslashit($root) . $filename : '';
    }

    private function media_replacement_backup_matches_row(array $row)
    {
        $backup = wp_normalize_path((string) ($row['destination_backup_path'] ?? ''));
        $expected_size = max(0, (int) ($row['destination_backup_size'] ?? 0));
        $expected_hash = strtolower((string) ($row['destination_backup_hash'] ?? ''));
        if ('' === $backup || $expected_size <= 0 || !preg_match('/^[a-f0-9]{64}$/', $expected_hash)) {
            return false;
        }

        $fingerprint = $this->get_media_replacement_file_fingerprint($backup);
        return $fingerprint['size'] === $expected_size
            && '' !== $fingerprint['hash']
            && hash_equals($expected_hash, $fingerprint['hash']);
    }

    private function media_replacement_published_destination_matches_row(array $row, $path = '')
    {
        $path = '' !== (string) $path
            ? wp_normalize_path((string) $path)
            : wp_normalize_path((string) ($row['new_file_path'] ?? ''));
        $expected_size = max(0, (int) ($row['destination_published_size'] ?? 0));
        $expected_hash = strtolower((string) ($row['destination_published_hash'] ?? ''));
        if ('' === $path || $expected_size <= 0 || !preg_match('/^[a-f0-9]{64}$/', $expected_hash)) {
            return false;
        }

        $fingerprint = $this->get_media_replacement_file_fingerprint($path);
        return $fingerprint['size'] === $expected_size
            && '' !== $fingerprint['hash']
            && hash_equals($expected_hash, $fingerprint['hash']);
    }

    private function media_replacement_previous_destination_matches_row(array $row, $path = '')
    {
        $path = '' !== (string) $path
            ? wp_normalize_path((string) $path)
            : wp_normalize_path((string) ($row['new_file_path'] ?? ''));
        $expected_size = max(0, (int) ($row['destination_previous_size'] ?? 0));
        $expected_hash = strtolower((string) ($row['destination_previous_hash'] ?? ''));
        if ('' === $path || $expected_size <= 0 || !preg_match('/^[a-f0-9]{64}$/', $expected_hash)) {
            return false;
        }

        $fingerprint = $this->get_media_replacement_file_fingerprint($path);
        return $fingerprint['size'] === $expected_size
            && '' !== $fingerprint['hash']
            && hash_equals($expected_hash, $fingerprint['hash']);
    }

    private function cleanup_media_replacement_atomic_temp($temp_file)
    {
        $temp_file = wp_normalize_path((string) $temp_file);
        return '' === $temp_file
            || !function_exists('ultracache_safe_unlink')
            || ultracache_safe_unlink($temp_file, 'media_replacement_atomic_temp_cleanup');
    }

    private function restore_media_replacement_destination_backup(array $row, $authoritative = false)
    {
        $authoritative = !empty($authoritative);
        $item_id = absint($row['id'] ?? 0);
        $target_format = sanitize_key((string) ($row['target_format'] ?? ''));
        $target_file = wp_normalize_path((string) ($row['new_file_path'] ?? ''));
        $backup_file = wp_normalize_path((string) ($row['destination_backup_path'] ?? ''));
        $overwritten = !empty($row['destination_overwritten']);
        if (!$overwritten && '' === $backup_file) {
            return array('restored' => true, 'message' => '');
        }
        if ($item_id <= 0 || !in_array($target_format, array('avif', 'webp'), true) || '' === $target_file) {
            return array('restored' => false, 'message' => __('The overwritten destination registry row is invalid.', 'ultracache'));
        }

        $restored_fields = array(
            'destination_overwritten' => 0, 'destination_previous_size' => 0, 'destination_previous_hash' => '',
            'destination_backup_path' => '', 'destination_backup_size' => 0, 'destination_backup_hash' => '',
            'destination_published_size' => 0, 'destination_published_hash' => '',
        );
        if ('backup_restore_failed' === (string) ($row['status'] ?? '')) {
            $restored_fields['status'] = 'metadata_restored';
            $restored_fields['error_message'] = null;
        }

        if ($this->optimized_storage_path_exists($target_file, true)
            && $this->media_replacement_previous_destination_matches_row($row, $target_file)
        ) {
            if ('' !== $backup_file && function_exists('ultracache_safe_unlink')
                && !ultracache_safe_unlink($backup_file, 'media_replacement_backup_cleanup')
            ) {
                return array('restored' => false, 'message' => __('The original destination is already restored, but its UltraCache backup could not be removed.', 'ultracache'));
            }

            if (!$this->update_media_replacement_item_copy_result($item_id, $restored_fields)) {
                global $wpdb;
                return array('restored' => false, 'message' => __('The original destination is restored, but the replacement registry could not be updated.', 'ultracache') . ' ' . $target_file . ' ' . (string) $wpdb->last_error);
            }
            return array('restored' => true, 'message' => '');
        }

        $publication_use = $this->get_media_replacement_rollback_publication_use($row);
        if ('' !== $publication_use) { return array('restored' => false, 'code' => 'rollback_publication_still_used', 'message' => $publication_use); }

        if (!$this->media_replacement_backup_matches_row($row)) {
            return array('restored' => false, 'message' => (!$this->optimized_storage_path_exists($backup_file, true)
                ? __('The overwritten destination backup is missing:', 'ultracache')
                : __('The overwritten destination backup no longer matches its recorded bytes:', 'ultracache')) . ' ' . $backup_file);
        }

        if (!$authoritative && $this->optimized_storage_path_exists($target_file, true)) {
            $published_owned = $this->media_replacement_published_destination_matches_row($row, $target_file);
            if (!$published_owned) {
                $generated = wp_normalize_path((string) ($row['generated_file_path'] ?? ''));
                $published_owned = '' !== $generated && $this->media_replacement_files_are_identical($generated, $target_file);
            }

            if (!$published_owned) {
                return array('restored' => false, 'message' => __('The overwritten destination changed after UltraCache publication, so its backup was not restored over the newer file.', 'ultracache') . ' ' . $target_file);
            }
        }

        $temp_file = $this->build_media_replacement_atomic_temp_path($target_file);
        $filesystem = $this->optimized_storage_filesystem();
        if ('' === $temp_file || !$filesystem || !method_exists($filesystem, 'copy')) {
            return array('restored' => false, 'message' => __('The overwritten destination backup could not be staged for restoration.', 'ultracache'));
        }
        if (!$filesystem->copy(ultracache_filesystem_provider_path($filesystem, $backup_file), ultracache_filesystem_provider_path($filesystem, $temp_file), true, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644)) {
            $this->cleanup_media_replacement_atomic_temp($temp_file);
            return array('restored' => false, 'message' => __('The overwritten destination backup could not be staged for restoration.', 'ultracache'));
        }

        $this->optimized_storage_forget_path($temp_file);
        if (!$this->optimized_storage_path_exists($temp_file, true)
            || !$this->media_replacement_files_are_identical($backup_file, $temp_file)
        ) {
            $this->cleanup_media_replacement_atomic_temp($temp_file);
            return array('restored' => false, 'message' => __('The staged overwritten destination backup failed validation.', 'ultracache'));
        }

        if (!function_exists('ultracache_safe_rename')
            || !ultracache_safe_rename($temp_file, $target_file, 'media_replacement_atomic_commit')
        ) {
            $this->cleanup_media_replacement_atomic_temp($temp_file);
            return array('restored' => false, 'message' => __('The overwritten destination backup could not be atomically restored.', 'ultracache'));
        }

        $this->optimized_storage_forget_path($target_file);
        if (!$this->media_replacement_files_are_identical($backup_file, $target_file)) {
            return array('restored' => false, 'message' => __('The restored destination does not match its persisted backup.', 'ultracache'));
        }

        if (function_exists('ultracache_safe_unlink')
            && !ultracache_safe_unlink($backup_file, 'media_replacement_backup_cleanup')
        ) {
            return array('restored' => false, 'message' => __('The destination was restored, but its UltraCache backup could not be removed.', 'ultracache'));
        }

        if (!$this->update_media_replacement_item_copy_result($item_id, $restored_fields)) {
            global $wpdb;
            return array('restored' => false, 'message' => __('The destination was restored, but the replacement registry could not be updated.', 'ultracache') . ' ' . $target_file . ' ' . (string) $wpdb->last_error);
        }

        return array('restored' => true, 'message' => '');
    }

    private function finalize_media_replacement_destination_backup_cleanup(array $row)
    {
        $backup_file = wp_normalize_path((string) ($row['destination_backup_path'] ?? ''));
        if ('' === $backup_file) {
            return array('cleaned' => true, 'message' => '');
        }

        if ($this->optimized_storage_path_exists($backup_file, true)
            && !ultracache_is_allowed_destructive_path($backup_file, 'media_replacement_backup_cleanup')) {
            return array('cleaned' => false, 'message' => __('Overwrite backup is outside managed storage.', 'ultracache') . ' ' . $backup_file);
        }
        $removed = $this->remove_media_replacement_file($backup_file);
        if (empty($removed['cleaned'])) {
            return $removed;
        }

        // Removal is the actual outcome. Retain its historical location/data so
        // Rollback can name a missing backup and accept a real external repair.
        // Erasing these fields neither deletes bytes nor completes a restore.
        return array('cleaned' => true, 'message' => '');
    }

    private function copy_media_replacement_item_to_library(array $row, $collision_policy = 'block')
    {
        $item_id       = absint($row['id'] ?? 0);
        $target_format = sanitize_key((string) ($row['target_format'] ?? ''));
        $old_relative  = ltrim(str_replace('\\', '/', (string) ($row['old_relative_path'] ?? '')), '/');
        $generated     = wp_normalize_path((string) ($row['generated_file_path'] ?? ''));
        $collision_policy = in_array((string) $collision_policy, array('block', 'overwrite'), true) ? (string) $collision_policy : 'block';
        if ('overwrite_with_backup' === sanitize_key((string) ($row['decision'] ?? ''))) {
            $collision_policy = 'overwrite';
        }

        if ($item_id <= 0 || !in_array($target_format, array('avif', 'webp'), true) || '' === $old_relative || '' === $generated) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('Invalid Media Library replacement registry row.', 'ultracache'));
        }

        if (!$this->optimized_storage_path_exists($generated, true) || !$this->is_valid_generated_media_file($generated, $target_format, 'media_replacement_copy_source_validate')) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('Generated UltraCache source file is missing or invalid.', 'ultracache'));
        }

        $stored_relative = ltrim(str_replace('\\', '/', (string) ($row['new_relative_path'] ?? '')), '/');
        $stored_target = wp_normalize_path((string) ($row['new_file_path'] ?? ''));
        $destination = $this->build_media_replacement_planned_destination($old_relative, $target_format);
        $relative = '' !== $stored_relative ? $stored_relative : ltrim(str_replace('\\', '/', (string) ($destination['relativePath'] ?? '')), '/');
        $url = '' !== (string) ($row['new_url'] ?? '') ? esc_url_raw((string) $row['new_url']) : esc_url_raw((string) ($destination['url'] ?? ''));
        $target_file = '' !== $stored_target ? $stored_target : $this->build_media_replacement_destination_file_path($relative);
        $expected_target = $this->build_media_replacement_destination_file_path($relative);

        if ('' === $relative || '' === $target_file || '' === $expected_target || $target_file !== wp_normalize_path($expected_target) || '' === $url) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('WordPress upload destination could not be resolved consistently.', 'ultracache'));
        }

        if ('' === $stored_relative || '' === $stored_target) {
            if (!$this->update_media_replacement_item_copy_result($item_id, array(
                'new_relative_path' => $relative,
                'new_url'           => $url,
                'new_file_path'     => $target_file,
                'status'            => 'matched',
                'error_message'     => null,
            ))) {
                return array('copied' => false, 'bytes' => 0, 'message' => __('Replacement destination plan could not be persisted.', 'ultracache'));
            }
            $row['new_relative_path'] = $relative;
            $row['new_url'] = $url;
            $row['new_file_path'] = $target_file;
        }

        $other_destination_owner = $this->get_media_replacement_other_destination_owner($item_id, $relative);
        if (!empty($other_destination_owner)) {
            $other_generated = wp_normalize_path((string) ($other_destination_owner['generated_file_path'] ?? ''));
            if ('' === $other_generated || !$this->media_replacement_files_are_identical($generated, $other_generated)) {
                return array(
                    'copied' => false,
                    'blocked' => true,
                    'collision' => true,
                    'bytes' => 0,
                    'message' => __('Two replacement registry rows resolve to the same Media Library destination but require different image bytes. Overwrite cannot resolve an internal replacement-plan collision.', 'ultracache'),
                );
            }
        }

        $target_dir = dirname($target_file);
        if (!$this->optimized_storage_ensure_directory($target_dir)) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('WordPress upload destination directory could not be created.', 'ultracache'));
        }
        $this->optimized_storage_harden_upload_permissions($target_dir, 'directory');

        $filesystem = $this->optimized_storage_filesystem();
        if (!$filesystem || !method_exists($filesystem, 'copy') || !method_exists($filesystem, 'exists')) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('WordPress filesystem is not available for Media Library replacement publication.', 'ultracache'));
        }

        $target_exists = $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $target_file));
        $has_persisted_backup = '' !== wp_normalize_path((string) ($row['destination_backup_path'] ?? ''))
            || !empty($row['destination_overwritten']);
        if ($has_persisted_backup && !$this->media_replacement_backup_matches_row($row)) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('The persisted overwrite backup is missing or invalid. Prepare stopped without changing the destination.', 'ultracache'));
        }

        if ($target_exists) {
            $this->optimized_storage_forget_path($target_file);
            if ($this->optimized_storage_path_exists($target_file, true)
                && $this->is_valid_generated_media_file($target_file, $target_format, 'media_replacement_reuse_existing_destination_validate')
                && $this->media_replacement_files_are_identical($generated, $target_file)
            ) {
                $reused_existing = empty($row['destination_overwritten']);
                return $this->complete_media_replacement_copy_registry(
                    $row,
                    $relative,
                    $url,
                    $target_file,
                    $generated,
                    $reused_existing,
                    !empty($row['destination_overwritten'])
                );
            }

            if ('overwrite' !== $collision_policy) {
                return array(
                    'copied'   => false,
                    'blocked'  => true,
                    'collision'=> true,
                    'requiresDecision' => true,
                    'destinationFingerprint' => $this->get_media_replacement_file_fingerprint($target_file),
                    'bytes'    => 0,
                    'message'  => __('A different AVIF/WebP file exists at this destination. Choose Keep or overwrite with backup in Decide Blockers.', 'ultracache'),
                );
            }
        }

        if ($target_exists && 'overwrite' === $collision_policy) {
            $current = $this->get_media_replacement_file_fingerprint($target_file);
            $previous_hash = strtolower((string) ($row['destination_previous_hash'] ?? ''));
            $previous_size = max(0, (int) ($row['destination_previous_size'] ?? 0));
            if ($has_persisted_backup) {
                if ($current['size'] !== $previous_size || '' === $current['hash'] || !hash_equals($previous_hash, $current['hash'])) {
                    return array('copied' => false, 'blocked' => true, 'collision' => true, 'bytes' => 0, 'message' => __('The existing destination changed after UltraCache created its overwrite backup. Prepare stopped without replacing the newer file.', 'ultracache'));
                }
            } else {
                if ($current['size'] <= 0 || '' === $current['hash']) {
                    return array('copied' => false, 'bytes' => 0, 'message' => __('The existing destination could not be fingerprinted before overwrite.', 'ultracache'));
                }

                $backup_file = $this->build_media_replacement_backup_path($item_id, $target_file, $current['hash']);
                if ('' === $backup_file || !$this->optimized_storage_ensure_directory(dirname($backup_file))) {
                    return array('copied' => false, 'bytes' => 0, 'message' => __('The existing destination could not be backed up before overwrite.', 'ultracache'));
                }
                if (!$filesystem->copy(ultracache_filesystem_provider_path($filesystem, $target_file), ultracache_filesystem_provider_path($filesystem, $backup_file), true, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644)) {
                    if (function_exists('ultracache_safe_unlink')) {
                        ultracache_safe_unlink($backup_file, 'media_replacement_backup_cleanup');
                    }
                    return array('copied' => false, 'bytes' => 0, 'message' => __('The existing destination could not be backed up before overwrite.', 'ultracache'));
                }

                $backup = $this->get_media_replacement_file_fingerprint($backup_file);
                if ($backup['size'] !== $current['size'] || '' === $backup['hash'] || !hash_equals($current['hash'], $backup['hash'])) {
                    if (function_exists('ultracache_safe_unlink')) {
                        ultracache_safe_unlink($backup_file, 'media_replacement_backup_cleanup');
                    }
                    return array('copied' => false, 'bytes' => 0, 'message' => __('The existing destination backup failed verification.', 'ultracache'));
                }

                if (!$this->update_media_replacement_item_copy_result($item_id, array(
                    'destination_existed'       => 1,
                    'destination_overwritten'   => 1,
                    'destination_previous_size' => $current['size'],
                    'destination_previous_hash' => $current['hash'],
                    'destination_backup_path'   => $backup_file,
                    'destination_backup_size'   => $backup['size'],
                    'destination_backup_hash'   => $backup['hash'],
                    'status'                    => 'matched',
                    'error_message'             => null,
                ))) {
                    if (function_exists('ultracache_safe_unlink')) {
                        ultracache_safe_unlink($backup_file, 'media_replacement_backup_cleanup');
                    }
                    return array('copied' => false, 'bytes' => 0, 'message' => __('The overwrite backup was created, but its registry state could not be persisted.', 'ultracache'));
                }

                $row['destination_existed'] = 1;
                $row['destination_overwritten'] = 1;
                $row['destination_previous_size'] = $current['size'];
                $row['destination_previous_hash'] = $current['hash'];
                $row['destination_backup_path'] = $backup_file;
                $row['destination_backup_size'] = $backup['size'];
                $row['destination_backup_hash'] = $backup['hash'];
            }
        } elseif (!$has_persisted_backup) {
            $row['destination_existed'] = 0;
            $row['destination_overwritten'] = 0;
        }

        $temp_file = $this->build_media_replacement_atomic_temp_path($target_file);
        if ('' === $temp_file) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('Generated image could not be staged beside the planned Media Library destination.', 'ultracache'));
        }
        if (!$filesystem->copy(ultracache_filesystem_provider_path($filesystem, $generated), ultracache_filesystem_provider_path($filesystem, $temp_file), true, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644)) {
            $this->cleanup_media_replacement_atomic_temp($temp_file);
            return array('copied' => false, 'bytes' => 0, 'message' => __('Generated image could not be staged beside the planned Media Library destination.', 'ultracache'));
        }

        $this->optimized_storage_forget_path($temp_file);
        if (!$this->optimized_storage_path_exists($temp_file, true)
            || !$this->is_valid_generated_media_file($temp_file, $target_format, 'media_replacement_atomic_temp_validate')
            || !$this->media_replacement_files_are_identical($generated, $temp_file)
        ) {
            $this->cleanup_media_replacement_atomic_temp($temp_file);
            return array('copied' => false, 'bytes' => 0, 'message' => __('The staged replacement file failed validation.', 'ultracache'));
        }

        $target_exists_now = $filesystem->exists(ultracache_filesystem_provider_path($filesystem, $target_file));
        if ($target_exists_now) {
            if ($this->media_replacement_files_are_identical($generated, $target_file)) {
                $this->cleanup_media_replacement_atomic_temp($temp_file);
                return $this->complete_media_replacement_copy_registry($row, $relative, $url, $target_file, $generated, empty($row['destination_overwritten']), !empty($row['destination_overwritten']));
            }

            if ('overwrite' !== $collision_policy) {
                $this->cleanup_media_replacement_atomic_temp($temp_file);
                return array('copied' => false, 'blocked' => true, 'collision' => true, 'bytes' => 0, 'message' => __('A destination collision appeared before atomic publication. No existing file was changed.', 'ultracache'));
            }

            $current = $this->get_media_replacement_file_fingerprint($target_file);
            $expected_size = max(0, (int) ($row['destination_previous_size'] ?? 0));
            $expected_hash = strtolower((string) ($row['destination_previous_hash'] ?? ''));
            if ($current['size'] !== $expected_size || '' === $current['hash'] || !preg_match('/^[a-f0-9]{64}$/', $expected_hash) || !hash_equals($expected_hash, $current['hash'])) {
                $this->cleanup_media_replacement_atomic_temp($temp_file);
                return array('copied' => false, 'blocked' => true, 'collision' => true, 'bytes' => 0, 'message' => __('The destination changed after collision validation. No overwrite was performed.', 'ultracache'));
            }
        }

        if (!function_exists('ultracache_safe_rename')
            || !ultracache_safe_rename($temp_file, $target_file, 'media_replacement_atomic_commit')
        ) {
            $this->cleanup_media_replacement_atomic_temp($temp_file);
            return array('copied' => false, 'bytes' => 0, 'message' => __('The staged replacement file could not be atomically published.', 'ultracache'));
        }

        $this->optimized_storage_harden_upload_permissions($target_file, 'file');
        $this->optimized_storage_forget_path($target_file);
        if (!$this->optimized_storage_path_exists($target_file, true)
            || !$this->is_valid_generated_media_file($target_file, $target_format, 'media_replacement_atomic_destination_validate')
            || !$this->media_replacement_files_are_identical($generated, $target_file)
        ) {
            $rollback = $this->rollback_media_replacement_failed_publication($row, $target_file);
            return array(
                'copied' => false,
                'bytes' => 0,
                'message' => !empty($rollback['rolledBack'])
                    ? __('The atomically published replacement file failed validation and the previous destination state was restored.', 'ultracache')
                    : (string) ($rollback['message'] ?? __('The atomically published replacement file failed validation and could not be rolled back.', 'ultracache')),
            );
        }

        $completed = $this->complete_media_replacement_copy_registry($row, $relative, $url, $target_file, $generated, false, !empty($row['destination_overwritten']));
        if (empty($completed['copied'])) {
            $rollback = $this->rollback_media_replacement_failed_publication($row, $target_file);
            if (empty($rollback['rolledBack'])) {
                $completed['message'] = (string) ($rollback['message'] ?? __('Published file registry update failed and the destination could not be rolled back.', 'ultracache'));
            }
        }

        return $completed;
    }

    private function complete_media_replacement_copy_registry(array $row, $relative, $url, $target_file, $generated, $reused_existing, $overwritten)
    {
        $item_id = absint($row['id'] ?? 0);
        $published = $this->get_media_replacement_file_fingerprint($target_file);
        $bytes = max(0, (int) $published['size']);
        if ($bytes <= 0 || '' === $published['hash']) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('Published file fingerprint could not be persisted.', 'ultracache'));
        }
        $metadata_plan = array(
            'copied_from'       => $generated,
            'copied_to'         => $target_file,
            'new_relative_path' => $relative,
            'new_url'           => $url,
            'target_format'     => sanitize_key((string) ($row['target_format'] ?? '')),
            'copy_skipped'      => (bool) $reused_existing,
            'reused_existing'   => (bool) $reused_existing,
            'overwrote_existing_destination' => (bool) $overwritten,
            'destination_backup_path' => $overwritten ? wp_normalize_path((string) ($row['destination_backup_path'] ?? '')) : '',
            'copied_at'         => current_time('mysql', true),
            'metadata_updated'  => false,
            'db_replaced'       => false,
        );
        $metadata_json = function_exists('wp_json_encode') ? wp_json_encode($metadata_plan) : '{}';

        $updated = $this->update_media_replacement_item_copy_result($item_id, array(
            'new_relative_path' => $relative,
            'new_url'           => $url,
            'new_file_path'     => $target_file,
            'destination_existed' => !empty($row['destination_existed']) || $reused_existing || $overwritten ? 1 : 0,
            'destination_overwritten' => $overwritten ? 1 : 0,
            'destination_published_size' => $published['size'],
            'destination_published_hash' => $published['hash'],
            'new_metadata_json' => is_string($metadata_json) ? $metadata_json : '{}',
            'status'            => 'copied',
            'error_message'     => $reused_existing ? __('Existing WordPress upload replacement file reused; copy skipped.', 'ultracache') : null,
        ));

        if (!$updated) {
            return array('copied' => false, 'bytes' => 0, 'message' => __('Published file registry update failed.', 'ultracache'));
        }

        return array('copied' => true, 'bytes' => $bytes, 'message' => '', 'overwritten' => (bool) $overwritten, 'reused' => (bool) $reused_existing);
    }

    private function rollback_media_replacement_failed_publication(array $row, $target_file)
    {
        $target_file = wp_normalize_path((string) $target_file);
        if (!empty($row['destination_overwritten']) && $this->media_replacement_backup_matches_row($row)) {
            $restored = $this->restore_media_replacement_destination_backup($row);
            return array(
                'rolledBack' => !empty($restored['restored']),
                'message' => (string) ($restored['message'] ?? ''),
            );
        }

        if ('' === $target_file || !$this->optimized_storage_path_exists($target_file, true)) {
            return array('rolledBack' => true, 'message' => '');
        }

        if (!empty($row['destination_existed'])) {
            return array('rolledBack' => false, 'message' => __('A pre-existing replacement destination was preserved after the failed publication.', 'ultracache'));
        }

        $generated = wp_normalize_path((string) ($row['generated_file_path'] ?? ''));
        if ('' === $generated || !$this->media_replacement_files_are_identical($generated, $target_file)) {
            return array('rolledBack' => false, 'message' => __('The replacement destination changed after publication, so the newer file was not removed.', 'ultracache'));
        }

        if (function_exists('ultracache_safe_unlink')
            && ultracache_safe_unlink($target_file, 'media_replacement_invalid_atomic_final_cleanup')
        ) {
            return array('rolledBack' => true, 'message' => '');
        }

        return array('rolledBack' => false, 'message' => __('The replacement destination created by the failed publication could not be removed.', 'ultracache'));
    }

    private function get_media_replacement_restart_publication_rows()
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, attachment_id, target_format, generated_file_path, new_file_path, destination_existed, destination_overwritten, destination_previous_size, destination_previous_hash, destination_backup_path, destination_backup_size, destination_backup_hash, destination_published_size, destination_published_hash, status FROM %i WHERE (new_file_path <> '' OR destination_backup_path <> '') ORDER BY id DESC",
                $items_table
            ),
            ARRAY_A
        );

        if ('' !== (string) $wpdb->last_error) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception('Restart publication inventory read failed. ' . $wpdb->last_error);
        }
        return is_array($rows) ? $rows : array();
    }

    private function media_replacement_restart_cleanup_failure($stage, array $row, $detail)
    {
        $message = __('Media replacement Restart cleanup failed.', 'ultracache') . ' ' . $detail;
        try {
            Ultra_Cache_Error_History::record('media_replacement', 'restart_cleanup_failed', $message, array(
                'stage' => $stage, 'attachment_id' => absint($row['attachment_id'] ?? 0),
                'source_identity' => 'restart/item:' . absint($row['id'] ?? 0),
                'file' => wp_basename((string) ($row['new_file_path'] ?? '')), 'detail' => $detail,
            ));
        } catch (Throwable $ignored) {
            // Diagnostic delivery cannot replace the actual cleanup result.
        }
        return array('stage' => $stage, 'itemId' => absint($row['id'] ?? 0), 'message' => $message);
    }

    /** Remove this selected resource at the actual provider boundary, preserving its cause. */
    private function remove_media_replacement_file($target_file)
    {
        try {
            $filesystem = $this->optimized_storage_filesystem();
            if (!$filesystem) {
                return array('cleaned' => false, 'message' => __('WordPress filesystem is unavailable for media replacement cleanup.', 'ultracache') . ' ' . $target_file);
            }
            $provider_path = ultracache_filesystem_provider_path($filesystem, $target_file);
        } catch (Throwable $error) {
            return array('cleaned' => false, 'message' => $error->getMessage() . ' ' . $target_file);
        }
        $native_error = '';
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture only this actual provider delete's native reason.
        set_error_handler(static function ($severity, $message) use (&$native_error) {
            unset($severity);
            $native_error = (string) $message;
            return true;
        });
        try {
            $filesystem->delete($provider_path, false, 'f');
        } catch (Throwable $error) {
            $native_error = $error->getMessage();
        } finally {
            restore_error_handler();
        }
        clearstatcache(true, $target_file);
        try {
            $remaining = $filesystem->exists($provider_path);
        } catch (Throwable $error) {
            return array('cleaned' => false, 'message' => $error->getMessage() . ' ' . $target_file);
        }
        if ($remaining) {
            return array('cleaned' => false, 'message' => __('Media replacement file could not be removed.', 'ultracache') . ' ' . $target_file
                . ('' !== $native_error ? ' ' . $native_error : ''));
        }
        $this->optimized_storage_forget_path($target_file);
        return array('cleaned' => true, 'message' => '');
    }

    private function reset_media_replacement_prepare_publications_for_restart()
    {
        $failures = array();
        try {
            $rows = $this->get_media_replacement_restart_publication_rows();
        } catch (Throwable $error) {
            $failures[] = $this->media_replacement_restart_cleanup_failure('publication_inventory', array(), $error->getMessage());
            return array('success' => false, 'cleanupFailed' => true, 'message' => $failures[0]['message'], 'failures' => $failures);
        }
        foreach ($rows as $row) {
            $target_file = wp_normalize_path((string) ($row['new_file_path'] ?? ''));
            $has_backup = '' !== wp_normalize_path((string) ($row['destination_backup_path'] ?? '')) || !empty($row['destination_overwritten']);

            if ($has_backup) {
                $restored = $this->restore_media_replacement_destination_backup($row, true);
                if (empty($restored['restored'])) {
                    $failures[] = $this->media_replacement_restart_cleanup_failure('destination_restore', $row,
                        $restored['message'] ?? __('An overwritten destination could not be restored before restarting Prepare.', 'ultracache'));
                }
                continue;
            }

            if ('' === $target_file || !empty($row['destination_existed'])) {
                continue;
            }

            // This registry operation already selects its created publications;
            // a generic cleanup-context approval must not veto the actual delete.
            $removed = $this->remove_media_replacement_file($target_file);
            if (empty($removed['cleaned'])) {
                $failures[] = $this->media_replacement_restart_cleanup_failure('created_destination_delete', $row, $removed['message']);
            }
        }

        if (!empty($failures)) {
            return array('success' => false, 'cleanupFailed' => true, 'message' => $failures[0]['message'], 'failures' => $failures);
        }
        return array('success' => true, 'message' => '');
    }

    public function copy_media_library_replacement_files($args = array())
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
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if (!empty($args['retry_failed'])) {
            global $wpdb;
            $queued = $wpdb->query($wpdb->prepare('UPDATE %i SET status=%s, error_message=NULL WHERE status=%s',
                $this->get_media_replacement_items_table_name(), 'matched', 'failed'));
            if (false === $queued) {
                throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Failed publication work could not be queued for retry.', 'ultracache') . ' ' . (string) $wpdb->last_error);
            }
            $state['prepare_copy_write_failures'] = array();
        }
        $rows = $this->get_media_replacement_copy_rows($limit, $state['prepare_copy_write_failures']);
        $collision_policy = $state['collision_policy'];

        $copied = 0;
        $failed = 0;
        $blocked_collision = false;
        $blocked_message = '';
        $failure_messages = array();
        $bytes = 0;
        foreach ($rows as $row) {
            $item_id = isset($row['id']) ? absint($row['id']) : 0;
            try { $result = $this->copy_media_replacement_item_to_library($row, $collision_policy); }
            catch (Throwable $error) { $result = array('copied' => false, 'message' => $error->getMessage()); }
            if (!empty($result['requiresDecision'])) {
                try {
                    $this->record_media_replacement_publication_blocker($row, (array) $result['destinationFingerprint'], $result['message']);
                    continue;
                } catch (Throwable $error) {
                    $result = array('copied' => false, 'message' => $error->getMessage());
                }
            }
            if (!empty($result['copied'])) {
                $copied++;
                $bytes += isset($result['bytes']) ? max(0, (int) $result['bytes']) : 0;
            } else {
                $failed++;
                $message = wp_strip_all_tags((string) ($result['message'] ?? __('Copy failed.', 'ultracache')));
                global $wpdb;
                try {
                    $written = $this->update_media_replacement_item_copy_result($item_id, array('status' => 'failed', 'error_message' => $message));
                    $write_error = (string) $wpdb->last_error;
                } catch (Throwable $error) { $written = false; $write_error = $error->getMessage(); }
                if (!$written) {
                    $message .= ' ' . __('Publication failure state could not be saved.', 'ultracache') . ' ' . $write_error;
                    $state['prepare_copy_write_failures'][$item_id] = $message;
                }
                $failure_messages[] = $message;
                if (!empty($result['blocked']) && !empty($result['collision'])) {
                    $blocked_collision = true; $blocked_message = $message;
                }
                $this->record_media_replacement_resource_failure('copy', 'publication_copy_failed', $row, array('message' => $message));
            }
        }

        $summary = $this->get_media_replacement_copy_summary();
        $statistics_available = !empty($summary['statisticsAvailable']);
        $has_more = !empty($this->get_media_replacement_copy_rows(1, $state['prepare_copy_write_failures']));
        $failed_work = $this->get_media_replacement_failed_copy_work();
        $state['heartbeat_at'] = current_time('mysql', true);
        $state['updated_at'] = current_time('mysql', true);

        if ($blocked_collision) {
            $state['status'] = 'failed';
            $state['run_status'] = 'failed';
            $state['active_step'] = 'prepare_failed';
            $state['last_error'] = $blocked_message;
        } elseif ($failed > 0 || !empty($failed_work) || !empty($state['prepare_copy_write_failures'])) {
            $state['status'] = 'failed';
            $state['run_status'] = 'failed';
            $state['active_step'] = 'prepare_failed';
            $state['last_error'] = (string) ($failure_messages[0] ?? $failed_work[0]['error_message'] ?? reset($state['prepare_copy_write_failures']));
        } elseif ($has_more) {
            $state['status'] = 'copying';
            $state['run_status'] = 'running';
            $state['active_step'] = 'copy';
        } else {
            $state['status'] = 'planning_metadata';
            $state['run_status'] = 'running';
            $state['active_step'] = 'metadata_plan';
        }
        $state = $this->update_media_replacement_workflow_state($state);

        $total = $statistics_available ? max(0, (int) $summary['copyProgressTotal']) : null;
        $progress = !$statistics_available ? null : ($total > 0 ? min(100, round(((int) $summary['copyProgressItems'] / $total) * 100, 1)) : 100);
        $success = 'failed' !== $state['run_status'];

        return array(
            'success'         => $success,
            'message'         => !$success
                ? $state['last_error']
                : (!$statistics_available ? __('Copy work continues from the actual selected files. Copy statistics are unavailable; see Error History.', 'ultracache') : ($has_more
                    /* translators: %1$d: copied file count; %2$d: total replacement file count. */
                    ? sprintf(__('Prepare copied %1$d of %2$d replacement files.', 'ultracache'), (int) $summary['copied'], $total)
                    /* translators: %1$d: total copied or reused replacement file count. */
                    : sprintf(__('Prepare copied or reused all %1$d replacement files. Metadata planning is next.', 'ultracache'), (int) $summary['copied']))),
            'status'          => $state['status'],
            'activeStep'      => $state['active_step'],
            'hasMore'         => $has_more,
            'batchSize'       => $limit,
            'batchCopied'     => $copied,
            'batchFailed'     => $failed,
            'collisionBlocked'=> $blocked_collision,
            'collisionPolicy' => $collision_policy,
            'overwritten'     => $statistics_available ? (int) $summary['overwritten'] : null,
            'batchBytes'      => $bytes,
            'copied'          => $statistics_available ? (int) $summary['copied'] : null,
            'remainingToCopy' => $statistics_available ? (int) $summary['remainingToCopy'] : null,
            'failed'          => $statistics_available ? (int) $summary['failed'] : null,
            'copiedBytes'     => $statistics_available ? (int) $summary['copiedBytes'] : null,
            'statisticsAvailable' => $statistics_available,
            'progressPercent' => $progress,
            'filesCopiedOnly' => true,
            'metadataUpdated' => false,
            'databaseReplaced'=> false,
            'nextStep'        => $has_more ? __('Continue copying replacement files.', 'ultracache') : __('Continue metadata and reference planning. Published files are checked when copied and when used.', 'ultracache'),
        );
    }

    private function get_media_replacement_reference_resource(array $row)
    {
        global $wpdb;
        if (!array_key_exists('new_file_path', $row) || !array_key_exists('target_format', $row)) {
            $item_id = absint($row['item_id'] ?? $row['id'] ?? 0);
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', $this->get_media_replacement_items_table_name(), $item_id), ARRAY_A);
            if ('' !== (string) $wpdb->last_error || !is_array($row)) {
                return array('available' => false, 'code' => 'replacement_resource_read_failed', 'message' => __('Replacement resource could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error);
            }
        }
        $path = wp_normalize_path((string) ($row['new_file_path'] ?? ''));
        $this->optimized_storage_forget_path($path);
        $validation = $this->validate_media_replacement_destination_row($row);
        if (!empty($validation['valid'])) { return array('available' => true, 'row' => $row, 'path' => $path); }
        if (!in_array($validation['code'] ?? '', array('replacement_missing', 'replacement_invalid'), true)) {
            return array_merge($validation, array('available' => false, 'row' => $row));
        }
        $format = (string) $row['target_format'];
        $generated = wp_normalize_path((string) ($row['generated_file_path'] ?? ''));
        $this->optimized_storage_forget_path($generated);
        if ('' === $generated || !$this->optimized_storage_path_exists($generated, true) || !$this->is_valid_generated_media_file($generated, $format, 'media_replacement_repair_source')) {
            $source = wp_normalize_path((string) ($row['old_file_path'] ?? ''));
            $encoded = $this->media_replacement_rollback_io($source, fn() => ($this->dependencies['generate_replacement_source'])($source, $format));
            if (!is_array($encoded['value']) || empty($encoded['value']['success'])) {
                $cause = trim((string) ($encoded['value']['message'] ?? '') . ' ' . $encoded['cause']);
                return array('available' => false, 'row' => $row, 'code' => 'replacement_republication_failed', 'message' => $validation['message'] . ' ' . __('Replacement could not be regenerated from:', 'ultracache') . ' ' . $source . ' ' . $cause);
            }
            $generated = wp_normalize_path((string) $encoded['value']['path']);
        }
        $filesystem = $this->optimized_storage_filesystem();
        $temp = $this->build_media_replacement_atomic_temp_path($path);
        if (!$filesystem || '' === $temp || !$this->optimized_storage_ensure_directory(dirname($path))) {
            return array('available' => false, 'row' => $row, 'code' => 'replacement_republication_failed', 'message' => __('Replacement staging directory is unavailable:', 'ultracache') . ' ' . dirname($path));
        }
        try {
            $copy = $this->media_replacement_rollback_io($temp, static fn() => $filesystem->copy(ultracache_filesystem_provider_path($filesystem, $generated), ultracache_filesystem_provider_path($filesystem, $temp), true, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644));
            $this->optimized_storage_forget_path($temp);
            if (!$copy['value'] || !$this->is_valid_generated_media_file($temp, $format, 'media_replacement_repair_staged')) {
                return array('available' => false, 'row' => $row, 'code' => 'replacement_republication_failed', 'message' => __('Replacement could not be staged:', 'ultracache') . ' ' . $path . ' ' . $copy['cause']);
            }
            $publish_error = '';
            $publication_failure = static function ($stage, $cause = '') use (&$publish_error, $temp, $path) {
                $publish_error = $stage . ': ' . $cause;
                return ultracache_filesystem_failure('replacement republication failed', array('from' => $temp, 'to' => $path, 'context' => 'media_replacement_atomic_commit', 'stage' => $stage, 'native_error' => $cause));
            };
            $commit = $this->media_replacement_rollback_io($path, static fn() => ultracache_publish_prepared_file($filesystem, $temp, $path, null, $publication_failure));
            $this->optimized_storage_forget_path($path);
            $validation = $this->validate_media_replacement_destination_row($row);
            if (!$commit['value'] || empty($validation['valid'])) {
                return array('available' => false, 'row' => $row, 'code' => 'replacement_republication_failed', 'message' => __('Replacement could not be published:', 'ultracache') . ' ' . $path . ' ' . trim($commit['cause'] . ' ' . $publish_error) . ' ' . (string) ($validation['message'] ?? ''));
            }
            // Describe the bytes just written in the existing registry. This is
            // not an approval receipt and cannot undo successful publication.
            try {
                $published = $this->get_media_replacement_file_fingerprint($path);
                if ($published['size'] <= 0 || '' === $published['hash']) {
                    throw new RuntimeException(__('Republished image size/hash could not be read.', 'ultracache'));
                }
                $publication = array('generated_file_path' => $generated, 'destination_published_size' => $published['size'], 'destination_published_hash' => $published['hash'], 'new_size' => $published['size']);
                $row = array_merge($row, $publication);
                if (!$this->update_media_replacement_item_copy_result(absint($row['id']), $publication)) {
                    throw new RuntimeException(__('Republished image bookkeeping could not be saved.', 'ultracache') . ' ' . (string) $wpdb->last_error);
                }
                $row = $this->refresh_media_replacement_republished_metadata($row, $path, $published['size']);
            } catch (Throwable $error) {
                $this->record_media_replacement_resource_failure('metadata-apply', 'replacement_publication_record_failed', $row, array('message' => $path . ' ' . $error->getMessage()));
            }
            return array('available' => true, 'row' => $row, 'path' => $path, 'republished' => true);
        } finally {
            try { $this->cleanup_media_replacement_atomic_temp($temp); }
            catch (Throwable $error) {
                $this->record_media_replacement_resource_failure('metadata-apply', 'replacement_stage_cleanup_failed', $row, array('message' => __('Replacement staging cleanup failed:', 'ultracache') . ' ' . $temp . ' ' . $error->getMessage()));
            }
        }
    }

    private function validate_media_replacement_destination_row(array $row)
    {
        $target_format = sanitize_key((string) ($row['target_format'] ?? ''));
        $relative_path = ltrim(str_replace('\\', '/', (string) ($row['new_relative_path'] ?? '')), '/');
        $stored_path = wp_normalize_path((string) ($row['new_file_path'] ?? ''));
        $expected_path = wp_normalize_path($this->build_media_replacement_destination_file_path($relative_path));

        if (!in_array($target_format, array('avif', 'webp'), true) || '' === $relative_path || '' === $stored_path || '' === $expected_path || $stored_path !== $expected_path) {
            return array('valid' => false, 'code' => 'replacement_path_inconsistent', 'message' => sprintf(__('Published replacement path is inconsistent: %s.', 'ultracache'), $stored_path));
        }

        // After publication, validate the resource the Media Library uses. A
        // disposable generated-cache file cannot approve or veto it.
        if (!$this->optimized_storage_path_exists($stored_path, true)) {
            return array('valid' => false, 'code' => 'replacement_missing', 'message' => sprintf(__('Published replacement is missing: %s.', 'ultracache'), $stored_path));
        }
        if (!$this->is_valid_generated_media_file($stored_path, $target_format, 'media_replacement_prepare_destination_validate')) {
            return array('valid' => false, 'code' => 'replacement_invalid', 'message' => sprintf(__('Published replacement is invalid or unreadable: %s.', 'ultracache'), $stored_path));
        }

        return array('valid' => true, 'message' => '');
    }

}
