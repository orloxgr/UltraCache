<?php
/**
 * End-to-end Media Library Replacement rollback orchestration.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Rollback_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Private replacement registry tables use validated identifiers.

    /** Capture the actual operation cause; reporting never authorizes its work. */
    private function media_replacement_rollback_io($path, callable $operation)
    {
        $cause = '';
        set_error_handler(static function ($severity, $message) use (&$cause) {
            if (in_array($severity, array(E_WARNING, E_USER_WARNING), true)) { $cause = (string) $message; return true; }
            return false;
        });
        try { $value = $operation(); }
        catch (Throwable $error) { $value = false; $cause = trim($cause . ' ' . $error->getMessage()); }
        finally { restore_error_handler(); }
        if (is_wp_error($value)) { $cause = $value->get_error_message(); $value = false; }
        return array('value' => $value, 'cause' => $cause, 'path' => (string) $path);
    }

    /** Current source data, not a recorded hash or an approved-item list. */
    private function get_media_replacement_rollback_original_resource(array $row)
    {
        global $wpdb;
        if (!array_key_exists('old_file_path', $row)) {
            $item_id = absint($row['item_id'] ?? 0);
            $item = $wpdb->get_row($wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, old_file_path, old_relative_path, old_mime, new_file_path, new_relative_path, new_mime FROM %i WHERE id = %d',
                $this->get_media_replacement_items_table_name(), $item_id
            ), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) {
                return array('available' => false, 'code' => 'rollback_original_read_failed', 'message' => __('Original resource data could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error);
            }
            if (!is_array($item)) {
                return array('available' => false, 'code' => 'rollback_original_unavailable', 'message' => sprintf(__('Original resource data is unavailable for item %d.', 'ultracache'), $item_id));
            }
            $row = $item;
        }
        $path = wp_normalize_path((string) ($row['old_file_path'] ?? ''));
        if ('' === $path || !$this->optimized_storage_path_exists($path, true)) {
            return array('available' => false, 'row' => $row, 'code' => 'rollback_original_unavailable', 'message' => __('Original file is unavailable; its replacement remains in use:', 'ultracache') . ' ' . $path);
        }
        $filesystem = $this->optimized_storage_filesystem();
        $read = $this->media_replacement_rollback_io($path, static function () use ($filesystem, $path) {
            if (!$filesystem) { throw new RuntimeException('The selected filesystem is unavailable.'); }
            if (get_class($filesystem) === 'WP_Filesystem_Direct') {
                return function_exists('wp_getimagesize') ? wp_getimagesize($path) : getimagesize($path);
            }
            $bytes = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $path));
            return is_string($bytes) && $bytes !== '' ? getimagesizefromstring($bytes) : false;
        });
        $image = $read['value'];
        $warnings = array();
        if (!is_array($image) || empty($image[0]) || empty($image[1])) {
            // Geometry is metadata, not another permission to restore a chosen
            // existing file. Keep the actual read failure separately visible.
            $warnings[] = array('code' => 'rollback_original_geometry_read_failed', 'message' => __('Original image geometry could not be read:', 'ultracache') . ' ' . $path . ' ' . $read['cause']);
        }
        $filesystem = $this->optimized_storage_filesystem();
        $size = false;
        if ($filesystem && method_exists($filesystem, 'size')) {
            $size_read = $this->media_replacement_rollback_io($path, static fn() => $filesystem->size(ultracache_filesystem_provider_path($filesystem, $path)));
            $size = $size_read['value'];
            if (false === $size) { $warnings[] = array('code' => 'rollback_original_size_read_failed', 'message' => __('Original file size could not be read:', 'ultracache') . ' ' . $path . ' ' . $size_read['cause']); }
        }
        return array('available' => true, 'row' => $row, 'path' => $path, 'width' => is_array($image) ? (int) $image[0] : null, 'height' => is_array($image) ? (int) $image[1] : null,
            'mime' => (string) ($image['mime'] ?? $row['old_mime'] ?? ''), 'size' => is_numeric($size) ? max(0, (int) $size) : null, 'warnings' => $warnings);
    }

    private function get_media_replacement_theme_css_rollback_summary()
    {
        global $wpdb;

        $table = $this->get_media_replacement_file_refs_table_name();
        if ('' === $table || !($wpdb instanceof wpdb)) {
            return array(
                'pendingFiles' => 0,
                'restoredFiles' => 0,
                'failedFiles' => 0,
            );
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT
                    COUNT(DISTINCT CASE WHEN status IN (%s, %s, %s) THEN file_path END) AS pending_files,
                    COUNT(DISTINCT CASE WHEN status = %s THEN file_path END) AS restored_files,
                    COUNT(DISTINCT CASE WHEN status = %s THEN file_path END) AS failed_files
                 FROM %i',
                'applied',
                'verified',
                'verify_failed',
                'restored',
                'rollback_failed',
                $table
            ),
            ARRAY_A
        );
        if (!is_array($row) || '' !== (string) $wpdb->last_error) {
            $message = __('Theme CSS rollback statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('rollback-theme-css', 'rollback_theme_css_statistics_read_failed', array(), array('code' => 'rollback_theme_css_statistics_read_failed', 'message' => $message));
            return array('pendingFiles' => null, 'restoredFiles' => null, 'failedFiles' => null, 'readError' => $message);
        }
        $row = is_array($row) ? $row : array();

        return array(
            'pendingFiles'  => max(0, (int) ($row['pending_files'] ?? 0)),
            'restoredFiles' => max(0, (int) ($row['restored_files'] ?? 0)),
            'failedFiles'   => max(0, (int) ($row['failed_files'] ?? 0)),
        );
    }

    private function get_media_replacement_theme_css_rollback_files($limit, $after_id = 0)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT file_path, MIN(id) AS first_id FROM %i WHERE status <> %s
             GROUP BY file_path HAVING MIN(id) > %d ORDER BY first_id ASC LIMIT %d',
            $this->get_media_replacement_file_refs_table_name(), 'excluded', max(0, (int) $after_id), max(1, min(101, (int) $limit))
        ), ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Theme CSS rollback work could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error); }
        return $rows;
    }

    private function get_media_replacement_theme_css_rows_for_rollback($path)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id,item_id,file_path,old_fragment,new_fragment,backup_file_path,status FROM %i WHERE file_path=%s AND status<>%s ORDER BY id ASC',
            $this->get_media_replacement_file_refs_table_name(), $path, 'excluded'
        ), ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Theme CSS rollback references could not be read:', 'ultracache') . ' ' . $path . ' ' . (string) $wpdb->last_error); }
        return $rows;
    }

    /** Visit real CSS image units without persisting a separate approval state. */
    private function visit_media_replacement_rollback_css($path, callable $visitor)
    {
        $state = array('mode' => 'rollback', 'file_path' => $path, 'source_offset' => 0, 'source_emit_offset' => 0,
            'carry_b64' => '', 'lexer' => $this->normalize_media_replacement_theme_css_lexer(array()));
        do {
            $read = $this->media_replacement_rollback_io($path, fn() => $this->read_media_replacement_theme_css_stream_chunk(
                $path, $state['source_offset'], $this->get_media_replacement_theme_css_stream_chunk_size(), 'media_library_replacement_theme_css_rollback_read'));
            if (!is_array($read['value'])) { throw new RuntimeException(__('Theme CSS could not be read:', 'ultracache') . ' ' . $path . ' ' . $read['cause']); }
            $part = $read['value']; $state['source_offset'] += strlen($part['data']);
            $processed = $this->media_replacement_rollback_io($path, function () use (&$state, $part, $visitor) { return $this->process_media_replacement_theme_css_lexical_chunk($state, $part['data'], $part['eof'], $visitor); });
            // The lexical state is advanced by reference inside this callback.
            if (!is_array($processed['value']) || empty($processed['value']['success'])) {
                throw new RuntimeException(__('Theme CSS processing failed:', 'ultracache') . ' ' . $path . ' ' . $processed['cause'] . ' ' . (string) ($processed['value']['message'] ?? ''));
            }
        } while (empty($part['eof']));
        return $state['source_offset'];
    }

    private function media_replacement_rollback_css_url_identity($path, $raw)
    {
        return preg_replace('/[?#].*$/', '', $this->resolve_media_replacement_theme_css_url($path, $raw));
    }

    /** Change only this resource's current URL and type, retaining authored CSS. */
    private function transform_media_replacement_rollback_css_segment($path, $segment, array &$references)
    {
        foreach (array_reverse($this->get_media_replacement_theme_css_units($segment)) as $unit) {
            $identity = $this->media_replacement_rollback_css_url_identity($path, $unit['url']);
            $matched = null;
            foreach ($references as &$ref) {
                if ($identity === $ref['old_identity']) { $ref['found_original'] = true; continue; }
                if ($identity !== $ref['new_identity']) { continue; }
                $ref['found_replacement'] = true;
                if (!empty($ref['available']) && null === $matched) { $matched = $ref; }
            }
            unset($ref);
            if (null !== $matched) {
                $raw = substr($segment, $unit['start'], $unit['length']);
                $old_url = preg_replace('/[?#].*$/', '', $matched['old_url']);
                $current_path = preg_replace('/[?#].*$/', '', $unit['url']);
                $new_url = $old_url . substr($unit['url'], strlen($current_path));
                $output = substr_replace($raw, $new_url, $unit['valueStart'], $unit['valueLength']);
                if (!empty($unit['typed'])) {
                    $mime = $matched['mime'];
                    $output = $this->replace_media_replacement_theme_css_image_type($output, $mime);
                }
                $segment = substr_replace($segment, $output, $unit['start'], $unit['length']);
            }
        }
        return $segment;
    }

    private function copy_media_replacement_rollback_css_range($source, $temp, $start, $end, &$output_offset)
    {
        while ($start < $end) {
            $length = min($end - $start, $this->get_media_replacement_theme_css_stream_chunk_size());
            $read = $this->media_replacement_rollback_io($source, fn() => $this->read_media_replacement_theme_css_stream_chunk($source, $start, $length, 'media_library_replacement_theme_css_rollback_copy'));
            if (!is_array($read['value']) || strlen($read['value']['data']) !== $length) { throw new RuntimeException(__('Theme CSS could not be copied:', 'ultracache') . ' ' . $source . ' ' . $read['cause']); }
            $this->write_media_replacement_rollback_css_output($temp, $output_offset, $read['value']['data']);
            $start += $length;
        }
    }

    private function write_media_replacement_rollback_css_output($temp, &$offset, $data)
    {
        $write = $this->media_replacement_rollback_io($temp, fn() => $this->write_media_replacement_theme_css_stream_chunk($temp, $offset, $data, 'media_library_replacement_theme_css_rollback_write'));
        if (false === $write['value']) { throw new RuntimeException(__('Theme CSS could not be written:', 'ultracache') . ' ' . $temp . ' ' . $write['cause']); }
        $offset += strlen($data);
    }

    private function rollback_media_replacement_theme_css_file($path)
    {
        global $wpdb;
        $rows = $this->get_media_replacement_theme_css_rows_for_rollback($path);
        $references = array(); $warnings = array(); $errors = array(); $changed = false;
        foreach ($rows as $row) {
            $old_units = $this->get_media_replacement_theme_css_units('image-set(' . $row['old_fragment'] . ')');
            $new_units = $this->get_media_replacement_theme_css_units('image-set(' . $row['new_fragment'] . ')');
            if (!$old_units || !$new_units) {
                $references[] = $row + array('available' => false, 'message' => __('This CSS image reference could not be interpreted.', 'ultracache'), 'old_identity' => '', 'new_identity' => '', 'found_original' => false, 'found_replacement' => false); continue;
            }
            $source = $this->get_media_replacement_rollback_original_resource($row);
            $references[] = $row + array('available' => !empty($source['available']), 'message' => (string) ($source['message'] ?? ''),
                'old_url' => $old_units[0]['url'], 'old_identity' => $this->media_replacement_rollback_css_url_identity($path, $old_units[0]['url']),
                'new_identity' => $this->media_replacement_rollback_css_url_identity($path, $new_units[0]['url']), 'mime' => (string) ($source['mime'] ?? ''),
                'found_original' => false, 'found_replacement' => false);
            foreach ((array) ($source['warnings'] ?? array()) as $warning) { $warnings[] = $this->record_media_replacement_resource_failure('rollback-theme-css', $warning['code'], $source['row'], $warning); }
        }
        $temp = ''; $source_cursor = 0; $output_offset = 0; $io_error = '';
        try {
            $size = $this->visit_media_replacement_rollback_css($path, function ($segment, $start, $end) use ($path, &$references, &$temp, &$source_cursor, &$output_offset, &$changed) {
                $output = $this->transform_media_replacement_rollback_css_segment($path, $segment, $references);
                if ($output === $segment) { return array('success' => true); }
                if ('' === $temp) {
                    $temp = $this->build_media_replacement_theme_css_temp_path($path, 'rollback');
                    $init = $this->media_replacement_rollback_io($temp, fn() => $this->initialize_media_replacement_theme_css_stream_file($temp, 'media_library_replacement_theme_css_rollback_temp'));
                    if (!$init['value']) { throw new RuntimeException(__('Theme CSS temporary file could not be initialized:', 'ultracache') . ' ' . $temp . ' ' . $init['cause']); }
                }
                $this->copy_media_replacement_rollback_css_range($path, $temp, $source_cursor, $start, $output_offset);
                $this->write_media_replacement_rollback_css_output($temp, $output_offset, $output);
                $source_cursor = $end; $changed = true;
                return array('success' => true);
            });
            if ('' !== $temp) {
                $this->copy_media_replacement_rollback_css_range($path, $temp, $source_cursor, $size, $output_offset);
                $commit = $this->media_replacement_rollback_io($path, static fn() => ultracache_safe_rename($temp, $path, 'media_library_replacement_theme_css_rollback_commit'));
                if (!$commit['value']) { throw new RuntimeException(__('Theme CSS could not be committed:', 'ultracache') . ' ' . $path . ' ' . $commit['cause']); }
                $temp = '';
            }
        } catch (Throwable $error) { $io_error = $error->getMessage(); }
        finally {
            if ('' !== $temp && $this->optimized_storage_path_exists($temp, true)) {
                $cleanup = $this->media_replacement_rollback_io($temp, static fn() => ultracache_safe_unlink($temp, 'media_library_replacement_theme_css_rollback_temp_cleanup'));
                if (!$cleanup['value']) { $warnings[] = $this->record_media_replacement_resource_failure('rollback-theme-css', 'rollback_theme_css_temp_cleanup_failed', array(), array('code' => 'rollback_theme_css_temp_cleanup_failed', 'message' => $temp . ' ' . $cleanup['cause'])); }
            }
        }
        foreach ($references as $ref) {
            // A full current-file read may show an authored rule was removed.
            // There is then no URL to restore and no original-resource dependency.
            $cause = $io_error;
            if ('' === $cause && (!empty($ref['found_original']) || !empty($ref['found_replacement'])) && empty($ref['available'])) {
                $cause = $ref['message'];
            }
            if ('' !== $cause) {
                $cause = $path . ' ' . $cause;
                $errors[] = $this->record_media_replacement_resource_failure('rollback-theme-css', 'rollback_theme_css_reference_failed', array('id' => $ref['item_id']), array('code' => 'rollback_theme_css_reference_failed', 'message' => $cause));
            }
            $saved = $wpdb->update($this->get_media_replacement_file_refs_table_name(), array('status' => '' === $cause ? 'restored' : 'rollback_failed', 'error_message' => '' === $cause ? null : $cause, 'updated_at' => current_time('mysql', true)), array('id' => (int) $ref['id']));
            if (false === $saved) { $errors[] = $this->record_media_replacement_resource_failure('rollback-theme-css', 'rollback_theme_css_progress_write_failed', array('id' => $ref['item_id']), array('code' => 'rollback_theme_css_progress_write_failed', 'message' => $path . ' ' . (string) $wpdb->last_error)); }
        }
        // The historical whole-file backup is not permission to restore a URL.
        // Retain it while any reference needs repair; clean it after actual success.
        if (!$errors) {
            foreach (array_unique(array_column($rows, 'backup_file_path')) as $backup) {
                if ('' === $backup || !$this->optimized_storage_path_exists($backup, true)) { continue; }
                $cleanup = $this->media_replacement_rollback_io($backup, static fn() => ultracache_safe_unlink($backup, 'media_library_replacement_theme_css_rollback_backup_cleanup'));
                if (!$cleanup['value']) { $warnings[] = $this->record_media_replacement_resource_failure('rollback-theme-css', 'rollback_theme_css_backup_cleanup_failed', array(), array('code' => 'rollback_theme_css_backup_cleanup_failed', 'message' => $backup . ' ' . $cleanup['cause'])); }
            }
        }
        return array('restored' => !$errors, 'message' => $errors ? $errors[0]['message'] : '', 'errors' => $errors, 'warnings' => $warnings, 'changed' => $changed && '' === $io_error);
    }

    private function rollback_media_library_replacement_theme_css($limit, $after_id = 0, $prior_error = '')
    {
        $limit = max(1, min(100, (int) $limit));
        $files = $this->get_media_replacement_theme_css_rollback_files($limit + 1, $after_id);
        $more = count($files) > $limit; $files = array_slice($files, 0, $limit);
        $restored = 0; $failed = 0; $errors = array(); $warnings = array();
        foreach ($files as $file) {
            $after_id = (int) $file['first_id'];
            try { $result = $this->rollback_media_replacement_theme_css_file($file['file_path']); }
            catch (Throwable $error) {
                $message = $file['file_path'] . ' ' . $error->getMessage();
                $result = array('restored' => false, 'message' => $message, 'errors' => array($this->record_media_replacement_resource_failure('rollback-theme-css', 'rollback_theme_css_failed', array(), array('code' => 'rollback_theme_css_failed', 'message' => $message))));
            }
            if (!empty($result['restored'])) { $restored++; } else { $failed++; }
            $errors = array_merge($errors, (array) ($result['errors'] ?? array()));
            $warnings = array_merge($warnings, (array) ($result['warnings'] ?? array()));
        }
        $cause = $errors ? $errors[0]['message'] : (string) $prior_error;
        $summary = $this->get_media_replacement_theme_css_rollback_summary();
        return array('success' => '' === $cause, 'hasMore' => $more, 'cursorFileId' => $after_id,
            'batchProcessed' => count($files), 'batchRestored' => $restored, 'batchFailed' => $failed,
            'pendingFiles' => $summary['pendingFiles'], 'restoredFiles' => $summary['restoredFiles'], 'failedFiles' => $summary['failedFiles'],
            'message' => ('' !== $cause ? $cause . ' ' : '') . sprintf(__('Processed %d Theme CSS files in this chunk.', 'ultracache'), count($files)),
            'summaryReadError' => (string) ($summary['readError'] ?? ''), 'errors' => $errors, 'warnings' => $warnings);
    }

    /** Inspect actual users of bytes about to be overwritten by an older backup. */
    private function get_media_replacement_rollback_publication_use(array $row)
    {
        global $wpdb;
        $target = (string) $row['new_file_path'];
        $items = $wpdb->get_results($wpdb->prepare('SELECT id,attachment_id,item_scope,size_name,new_relative_path FROM %i WHERE new_file_path=%s', $this->get_media_replacement_items_table_name(), $target), ARRAY_A);
        if (!is_array($items) || '' !== (string) $wpdb->last_error) { return __('Current publication users could not be read:', 'ultracache') . ' ' . $target . ' ' . (string) $wpdb->last_error; }
        foreach ($items as $item) {
            $attachment = (int) $item['attachment_id'];
            $wpdb->last_error = '';
            $meta = wp_get_attachment_metadata($attachment);
            if ('' !== (string) $wpdb->last_error) { return __('Current attachment data could not be read before restoring its previous destination:', 'ultracache') . ' ' . $target . ' ' . (string) $wpdb->last_error; }
            if ($this->is_media_replacement_intermediate_item_row($item)) {
                $entry = is_array($meta) ? ($meta['sizes'][$item['size_name']] ?? array()) : array();
                $uses = (string) ($entry['file'] ?? '') === wp_basename($target);
            } else {
                $wpdb->last_error = '';
                $current = get_attached_file($attachment, true);
                if ('' !== (string) $wpdb->last_error) { return __('The current attached file could not be read:', 'ultracache') . ' ' . $target . ' ' . (string) $wpdb->last_error; }
                $uses = wp_normalize_path((string) $current) === wp_normalize_path($target)
                    || (is_array($meta) && (string) ($meta['file'] ?? '') === (string) $item['new_relative_path']);
            }
            if ($uses) { return sprintf(__('The current publication is still used by attachment %d; its working bytes and previous-destination backup were retained:', 'ultracache'), $attachment) . ' ' . $target; }
        }
        $refs = $wpdb->get_results($wpdb->prepare('SELECT r.* FROM %i r INNER JOIN %i i ON i.id=r.item_id WHERE i.new_file_path=%s AND r.status<>%s', $this->get_media_replacement_refs_table_name(), $this->get_media_replacement_items_table_name(), $target, 'excluded'), ARRAY_A);
        if (!is_array($refs) || '' !== (string) $wpdb->last_error) { return __('Current database publication references could not be read:', 'ultracache') . ' ' . $target . ' ' . (string) $wpdb->last_error; }
        $sources = array();
        foreach ($refs as $ref) {
            $key = $this->get_media_replacement_database_physical_row_key($ref);
            if (!array_key_exists($key, $sources)) {
                $sources[$key] = $this->get_media_replacement_database_source($ref);
            }
            $source = $sources[$key];
            if (empty($source['success'])) { return __('A current database publication value could not be read:', 'ultracache') . ' ' . $target . ' ' . $source['message']; }
            if (empty($source['exists'])) { continue; }
            if ($this->media_replacement_database_value_uses_image((string) $source['value'], (string) $ref['new_fragment'])) {
                return __('The current publication is still used by a database reference; its working bytes and previous-destination backup were retained:', 'ultracache') . ' ' . $target . ' ' . $ref['table_name'] . '.' . $ref['column_name'] . ' #' . $ref['primary_key_value'];
            }
        }
        $refs = $wpdb->get_results($wpdb->prepare('SELECT r.file_path,r.new_fragment FROM %i r INNER JOIN %i i ON i.id=r.item_id WHERE i.new_file_path=%s AND r.status<>%s', $this->get_media_replacement_file_refs_table_name(), $this->get_media_replacement_items_table_name(), $target, 'excluded'), ARRAY_A);
        if (!is_array($refs) || '' !== (string) $wpdb->last_error) { return __('Current CSS publication references could not be read:', 'ultracache') . ' ' . $target . ' ' . (string) $wpdb->last_error; }
        $files = array();
        foreach ($refs as $ref) {
            $units = $this->get_media_replacement_theme_css_units('image-set(' . $ref['new_fragment'] . ')');
            if ($units) { $files[$ref['file_path']][] = $this->media_replacement_rollback_css_url_identity($ref['file_path'], $units[0]['url']); }
        }
        foreach ($files as $path => $identities) {
            $uses = false;
            try {
                $this->visit_media_replacement_rollback_css($path, function ($segment) use ($path, $identities, &$uses) {
                    foreach ($this->get_media_replacement_theme_css_units($segment) as $unit) {
                        if (in_array($this->media_replacement_rollback_css_url_identity($path, $unit['url']), $identities, true)) { $uses = true; }
                    }
                    return array('success' => true);
                });
            } catch (Throwable $error) { return $error->getMessage(); }
            if ($uses) { return __('The current publication is still used by Theme CSS; its working bytes and previous-destination backup were retained:', 'ultracache') . ' ' . $target . ' ' . $path; }
        }
        return '';
    }

    private function get_media_replacement_destination_rollback_summary()
    {
        global $wpdb;

        $table = $this->get_media_replacement_items_table_name();
        if ('' === $table || !($wpdb instanceof wpdb)) {
            return array('pending' => 0);
        }

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT SUM(CASE WHEN status <> %s THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS failed FROM %i WHERE destination_overwritten = 1 OR destination_backup_path <> '' OR status = %s",
            'backup_restore_failed', 'backup_restore_failed', $table, 'backup_restore_failed'
        ), ARRAY_A);
        $error = '';
        if (!is_array($row) || '' !== (string) $wpdb->last_error) {
            $error = __('Destination rollback statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('rollback-destinations', 'rollback_destination_statistics_read_failed', array(), array('code' => 'rollback_destination_statistics_read_failed', 'message' => $error));
        }
        return array('pending' => '' === $error ? max(0, (int) ($row['pending'] ?? 0)) : null,
            'failed' => '' === $error ? max(0, (int) ($row['failed'] ?? 0)) : null, 'readError' => $error);
    }

    private function get_media_replacement_destination_rollback_rows($limit, $after_id = 0)
    {
        global $wpdb;

        $table = $this->get_media_replacement_items_table_name();
        $limit = max(1, min(251, absint($limit)));
        if ('' === $table || !($wpdb instanceof wpdb)) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Destination rollback resources are unavailable.', 'ultracache'));
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, attachment_id, old_file_path, target_format, generated_file_path, new_file_path, destination_existed, destination_overwritten, destination_previous_size, destination_previous_hash, destination_backup_path, destination_backup_size, destination_backup_hash, destination_published_size, destination_published_hash, status, error_message
                 FROM %i
                 WHERE (destination_overwritten = 1 OR destination_backup_path <> '' OR status = %s) AND id > %d
                 ORDER BY id ASC
                 LIMIT %d",
                $table,
                'backup_restore_failed',
                max(0, (int) $after_id),
                $limit
            ),
            ARRAY_A
        );

        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $message = __('Destination rollback resources could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('rollback-destinations', 'rollback_destination_items_read_failed', array(), array('code' => 'rollback_destination_items_read_failed', 'message' => $message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        return $rows;
    }

    private function rollback_media_library_replacement_destination_backups($limit, $after_id = 0, $prior_error = '')
    {
        $rows = $this->get_media_replacement_destination_rollback_rows($limit + 1, $after_id);
        $has_more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $restored = 0;
        $failed = 0;
        $errors = array();
        $failure_state_error = '';
        $cursor = max(0, (int) $after_id);

        foreach ($rows as $row) {
            $cursor = (int) $row['id'];
            try { $result = $this->restore_media_replacement_destination_backup($row, false); }
            catch (Throwable $error) { $result = array('restored' => false, 'message' => $error->getMessage()); }
            if (!empty($result['restored'])) {
                $restored++;
                continue;
            }
            $failed++;
            $detail = (string) ($result['message'] ?? __('An overwritten replacement destination backup could not be restored.', 'ultracache'));
            if ('' !== (string) $row['destination_backup_path'] && !str_contains($detail, (string) $row['destination_backup_path'])) { $detail .= ' ' . (string) $row['destination_backup_path']; }
            $failure = $this->record_media_replacement_resource_failure('rollback-destinations', 'rollback_destination_failed', $row,
                array('code' => 'rollback_destination_failed', 'message' => $detail));
            $errors[] = $failure;
            if (!$this->update_media_replacement_item_copy_result((int) $row['id'], array('status' => 'backup_restore_failed', 'error_message' => $failure['message']))) {
                global $wpdb;
                $failure_state_error = __('Destination rollback failure could not be stored.', 'ultracache') . ' ' . (string) $wpdb->last_error;
                $errors[] = $this->record_media_replacement_resource_failure('rollback-destinations', 'rollback_destination_failure_write_failed', $row,
                    array('code' => 'rollback_destination_failure_write_failed', 'message' => $failure_state_error));
            }
        }

        $cause = !empty($errors) ? $errors[0]['message'] : (string) $prior_error;
        return array(
            'success'       => '' === $cause,
            'blocked'       => '' !== $cause,
            'hasMore'       => $has_more,
            'cursorItemId'  => $cursor,
            'failureStateWriteError' => $failure_state_error,
            'batchProcessed'=> count($rows),
            'batchRestored' => $restored,
            'batchFailed'   => $failed,
            'errors'        => $errors,
            'message'       => '' !== $cause ? $cause : sprintf(__('Restored %d previous destinations in this chunk.', 'ultracache'), $restored),
        );
    }

    private function get_media_replacement_deleted_original_count()
    {
        global $wpdb;

        $deleted = 0;
        // The original's actual absence is authoritative even when a request
        // stopped before its final status write. No prior intent record is needed.
        $cursor = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, old_file_path FROM %i WHERE status <> %s AND id > %d ORDER BY id ASC LIMIT 250',
                $this->get_media_replacement_items_table_name(), 'excluded', $cursor
            ), ARRAY_A);
            if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
                throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Original-file availability statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error);
            }
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                if (!$this->optimized_storage_path_exists((string) $row['old_file_path'], true)) {
                    ++$deleted;
                }
            }
        } while (count($rows) === 250);

        return $deleted;
    }

    public function get_media_library_replacement_rollback_status()
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $database = $this->get_media_replacement_database_rollback_summary();
        $theme = $this->get_media_replacement_theme_css_rollback_summary();
        $metadata = $this->get_media_replacement_metadata_rollback_summary();
        $destinations = $this->get_media_replacement_destination_rollback_summary();
        $originals_read_error = '';
        try {
            $deleted_originals = $this->get_media_replacement_deleted_original_count();
        } catch (Throwable $error) {
            // This is an independent status read. Explicit Rollback obtains its
            // resource data again at the operation; other actions do not need it.
            $deleted_originals = null;
            $originals_read_error = $error->getMessage();
            try {
                Ultra_Cache_Error_History::record('media_replacement', 'rollback_status_read_failed', $originals_read_error,
                    array('action' => 'rollback-status', 'detail' => $originals_read_error));
            } catch (Throwable $ignored) {
                // Diagnostic delivery cannot veto unrelated replacement work.
            }
        }

        $database_pending = empty($database['readError']) ? max(0, (int) ($database['pendingRollback'] ?? 0)) : null;
        $database_failed = empty($database['readError']) ? max(0, (int) ($database['rollbackFailedRefs'] ?? 0)) : null;
        $theme_pending = empty($theme['readError']) ? max(0, (int) ($theme['pendingFiles'] ?? 0)) : null;
        $theme_failed = empty($theme['readError']) ? max(0, (int) ($theme['failedFiles'] ?? 0)) : null;
        $metadata_pending = empty($metadata['readError']) ? max(0, (int) ($metadata['pendingMetadataRollback'] ?? 0)) : null;
        $metadata_failed = empty($metadata['readError']) ? max(0, (int) ($metadata['metadataRollbackFailed'] ?? 0)) : null;
        $destination_read_error = (string) ($destinations['readError'] ?? '');
        $destination_pending = '' === $destination_read_error ? max(0, (int) ($destinations['pending'] ?? 0)) : null;
        $destination_failed = '' === $destination_read_error ? max(0, (int) ($destinations['failed'] ?? 0)) : null;
        $failure_state_error = (string) $state['rollback_destination_failure_state_error'];
        if ('' !== $failure_state_error) { $destination_pending = null; $destination_failed = null; }
        if ('' !== $state['rollback_progress_write_error']) { $database_pending = null; $database_failed = null; $theme_pending = null; $theme_failed = null; $metadata_pending = null; $metadata_failed = null; }
        $has_work = $database_pending > 0 || $theme_pending > 0 || $metadata_pending > 0 || $destination_pending > 0 || $database_failed > 0 || $theme_failed > 0 || $metadata_failed > 0 || $destination_failed > 0 || '' !== $destination_read_error || 'rollback_flush' === (string) $state['active_step'];
        $failed = (int) $database_failed + (int) $theme_failed + (int) $metadata_failed + (int) $destination_failed;
        $active_step = sanitize_key((string) ($state['active_step'] ?? ''));
        $rollback_complete = 'rollback_complete' === $active_step;
        $rollback_running = in_array($active_step, array('rollback_database', 'rollback_theme_css', 'rollback_metadata', 'rollback_files', 'rollback_flush', 'rollback_failed'), true);
        $rollback_active = in_array($active_step, array('rollback_database', 'rollback_theme_css', 'rollback_metadata', 'rollback_files', 'rollback_flush'), true)
            && in_array($state['run_status'], array('running', 'paused'), true);
        $rollback_failed = 'rollback_failed' === $active_step || $failed > 0 || ($rollback_active && '' !== $state['last_error']);
        $available = $has_work || $rollback_running || $rollback_complete || '' !== (string) $state['prepare_started_at'];

        $message = '';
        if ($rollback_complete) {
            $message = __('Original references and metadata were restored and caches cleared. Copied optimized files are retained. Restart Replacement Plan to build a new plan.', 'ultracache');
        } elseif ($rollback_failed) {
            $message = $state['last_error'] ?: __('Rollback Replacement stopped on a conflict or failed restore. The newer independent content was preserved.', 'ultracache');
        } elseif ($deleted_originals > 0) {
            $message = __('Rollback can restore available original files. References to unavailable originals will keep their current replacements and report the affected resources.', 'ultracache');
        } elseif ('' !== $originals_read_error) {
            $message = $originals_read_error;
        } elseif ($has_work) {
            $message = __('Rollback Replacement can restore the changes made by the current replacement workflow.', 'ultracache');
        } else {
            $message = __('There are no applied replacement changes to roll back.', 'ultracache');
        }

        return array(
            'rollbackAvailable' => $available,
            'rollbackComplete'  => $rollback_complete,
            'rollbackFailed'    => $rollback_failed,
            'rollbackActive'    => $rollback_active,
            'hasMore'           => !$rollback_complete && ($rollback_active || $has_work),
            'runStatus'         => (string) ($state['run_status'] ?? 'idle'),
            'activeStep'        => $active_step,
            'deletedOriginals'  => $deleted_originals,
            'originalsReadError'=> $originals_read_error,
            'pendingDatabaseRefs' => $database_pending,
            'failedDatabaseRefs'  => $database_failed,
            'restoredDatabaseRefs'=> empty($database['readError']) ? max(0, (int) ($database['restoredRefs'] ?? 0)) : null,
            'notNeededDatabaseRefs'=> empty($database['readError']) ? max(0, (int) ($database['notNeededRefs'] ?? 0)) : null,
            'databaseStatisticsReadError' => (string) ($database['readError'] ?? ''),
            'pendingThemeCssFiles'=> $theme_pending,
            'failedThemeCssFiles' => $theme_failed,
            'restoredThemeCssFiles'=> empty($theme['readError']) ? max(0, (int) ($theme['restoredFiles'] ?? 0)) : null,
            'themeStatisticsReadError' => (string) ($theme['readError'] ?? ''),
            'pendingMetadata'      => $metadata_pending,
            'failedMetadata'       => $metadata_failed,
            'restoredMetadata'     => empty($metadata['readError']) ? max(0, (int) ($metadata['metadataRestored'] ?? 0)) : null,
            'metadataStatisticsReadError' => (string) ($metadata['readError'] ?? ''),
            'progressStateWriteError' => (string) $state['rollback_progress_write_error'],
            'pendingDestinationBackups' => $destination_pending,
            'failedDestinationBackups' => $destination_failed,
            'destinationStatisticsReadError' => $destination_read_error,
            'destinationFailureStateWriteError' => $failure_state_error,
            'message'              => $message,
        );
    }

    private function invalidate_media_replacement_post_rollback_state(array $state)
    {
        $state = $this->normalize_media_replacement_workflow_state($state);

        foreach (array(
            'workflow_verified_at',
            'verify_started_at',
            'verify_completed_at',
            'verified_plan_fingerprint',
            'delete_started_at',
            'delete_completed_at',
            'delete_authorized_at',
            'delete_authorized_fingerprint',
        ) as $key) {
            $state[$key] = '';
        }

        foreach (array(
            'verify_destination_cursor_item_id',
            'verify_destination_checked',
            'verify_destination_failed',
            'verify_metadata_cursor_item_id',
            'verify_metadata_checked',
            'verify_metadata_failed',
            'verify_cleanup_candidates',
            'verify_cleanup_blocked_items',
            'verify_cleanup_potential_free_bytes',
        ) as $key) {
            $state[$key] = 0;
        }

        $state['verify_cleanup_ready'] = false;
        $state['verify_cleanup_blockers'] = array();
        $state['confirmation_tokens'] = array();
        $state['destructive_authorizations'] = array();

        return $state;
    }

    public function run_media_library_replacement_rollback_chunk($args = array())
    {
        $args = is_array($args) ? $args : array();
        $session = $this->validate_media_replacement_session_token((string) ($args['session_token'] ?? ''), 'rollback');
        if (empty($session['success'])) {
            return $session;
        }
        // Serialize against an in-flight unlink while inspecting/restoring files.
        $delete_lock = $this->acquire_media_replacement_delete_chunk_lock();
        if ('' === $delete_lock) {
            return array('success' => false, 'busy' => true, 'hasMore' => true, 'message' => __('An original-file deletion chunk is running. Retry rollback after it finishes.', 'ultracache'));
        }
        $lock = $this->acquire_media_replacement_rollback_chunk_lock();
        if ('' === $lock) {
            $this->release_media_replacement_delete_chunk_lock($delete_lock);
            return array('success' => false, 'busy' => true, 'hasMore' => true, 'message' => __('Another rollback chunk is running. Retry after it finishes or its lock expires.', 'ultracache'));
        }
        try {
            return $this->perform_media_library_replacement_rollback_chunk($args);
        } finally {
            $this->release_media_replacement_rollback_chunk_lock($lock);
            $this->release_media_replacement_delete_chunk_lock($delete_lock);
        }
    }

    private function flush_all_after_media_library_replacement_rollback()
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if (!empty($state['rollback_flush_all_completed_at'])) {
            return array('success' => true, 'hasMore' => false);
        }
        if (!class_exists('Ultra_Cache_Engine') || !Ultra_Cache_Engine::get_instance()->purge_all(array(
            'reason' => 'media_library_replacement_rollback',
            'source' => 'media_library_replacement_rollback',
        ))) {
            return array('success' => false, 'message' => __('Cache clearing after rollback failed. Resume Rollback Replacement to retry.', 'ultracache'));
        }
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $state['rollback_flush_all_completed_at'] = current_time('mysql', true);
        $this->update_media_replacement_workflow_state($state);
        return array('success' => true, 'hasMore' => false);
    }

    private function perform_media_library_replacement_rollback_chunk($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) { return array('success' => false, 'message' => __('Media replacement storage is unavailable.', 'ultracache')); }
        $args = is_array($args) ? $args : array();
        $session = $this->validate_media_replacement_session_token((string) ($args['session_token'] ?? ''), 'rollback');
        if (empty($session['success'])) { return $session; }
        $limit = max(1, min(250, (int) ($args['limit'] ?? 50)));
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $steps = array('rollback_database', 'rollback_theme_css', 'rollback_metadata', 'rollback_files', 'rollback_flush');
        $now = current_time('mysql', true);
        if ('rollback_complete' === $state['active_step']) { return array_merge($this->get_media_library_replacement_rollback_status(), array('success' => true, 'hasMore' => false)); }
        if (!in_array($state['active_step'], $steps, true)) {
            // These are work positions for this attempt, never restore approvals.
            foreach (array('rollback_database_cursor_group_id', 'rollback_theme_cursor_file_id', 'rollback_metadata_cursor_item_id', 'rollback_destination_cursor_item_id') as $key) { $state[$key] = 0; }
            $state['rollback_destination_failure_state_error'] = '';
            $state['rollback_progress_write_error'] = '';
            $state['rollback_flush_all_completed_at'] = '';
            $state['rollback_completed_at'] = '';
            $state['rollback_started_at'] = $state['rollback_started_at'] ?: $now;
            $state['last_error'] = '';
            $state['active_step'] = 'rollback_database';
        }
        $active_step = $state['active_step'];
        $state['status'] = 'rolling_back'; $state['run_status'] = 'running'; $state['workflow_stage'] = 'rollback';
        $state['paused_at'] = '';
        $result = array('success' => true, 'hasMore' => false, 'batchProcessed' => 0, 'errors' => array(), 'warnings' => array());
        try {
            if ('rollback_database' === $active_step) {
                $result = $this->rollback_media_library_replacement_database_replacements(array('limit' => $limit, 'before_group_id' => $state['rollback_database_cursor_group_id']));
                $state['rollback_database_cursor_group_id'] = (int) ($result['cursorGroupId'] ?? $state['rollback_database_cursor_group_id']);
            } elseif ('rollback_theme_css' === $active_step) {
                $result = $this->rollback_media_library_replacement_theme_css(min(25, $limit), $state['rollback_theme_cursor_file_id']);
                $state['rollback_theme_cursor_file_id'] = (int) ($result['cursorFileId'] ?? $state['rollback_theme_cursor_file_id']);
            } elseif ('rollback_metadata' === $active_step) {
                $result = $this->rollback_media_library_replacement_metadata_updates(array('limit' => $limit, 'after_id' => $state['rollback_metadata_cursor_item_id'], 'restore_destination_backups' => false));
                $state['rollback_metadata_cursor_item_id'] = (int) ($result['cursorItemId'] ?? $state['rollback_metadata_cursor_item_id']);
            } elseif ('rollback_files' === $active_step) {
                $result = $this->rollback_media_library_replacement_destination_backups($limit, $state['rollback_destination_cursor_item_id']);
                $state['rollback_destination_cursor_item_id'] = (int) ($result['cursorItemId'] ?? $state['rollback_destination_cursor_item_id']);
                if (!empty($result['failureStateWriteError'])) { $state['rollback_destination_failure_state_error'] = $result['failureStateWriteError']; }
            }
        } catch (Throwable $error) {
            // An unreadable work source is a real failure of that phase. Other
            // independent sources still run; this attempt cannot claim success.
            $failure = $this->record_media_replacement_resource_failure($active_step, 'rollback_phase_failed', array(), array('code' => 'rollback_phase_failed', 'message' => $error->getMessage()));
            $result = array('success' => false, 'hasMore' => false, 'batchProcessed' => 0, 'message' => $failure['message'], 'errors' => array($failure));
        }
        if (empty($result['success']) && '' === $state['last_error']) { $state['last_error'] = (string) $result['message']; }
        if (!empty($result['failureStateWriteError'])) { $state['rollback_progress_write_error'] = (string) $result['failureStateWriteError']; }
        $state['workflow_message'] = (string) ($result['message'] ?? __('Rollback Replacement is in progress.', 'ultracache'));
        if (empty($result['hasMore'])) {
            $position = array_search($active_step, $steps, true);
            $state['active_step'] = $steps[$position + 1] ?? 'rollback_flush';
        }
        // Cache clearing publishes both a complete and a partial restoration.
        // Save the actual work positions first because purge uses the same state.
        $state['heartbeat_at'] = $now; $state['workflow_updated_at'] = $now; $state['updated_at'] = $now;
        $this->update_media_replacement_workflow_state($state);
        if ('rollback_flush' === $state['active_step']) {
            try { $flush = $this->flush_all_after_media_library_replacement_rollback(); }
            catch (Throwable $error) { $flush = array('success' => false, 'message' => $error->getMessage()); }
            if (empty($flush['success'])) {
                $failure = $this->record_media_replacement_resource_failure('rollback-cache-clear', 'rollback_cache_clear_failed', array(), array('code' => 'rollback_cache_clear_failed', 'message' => (string) $flush['message']));
                $result['errors'][] = $failure;
                if ('' === $state['last_error']) { $state['last_error'] = $failure['message']; }
            }
            $state = array_merge($this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state()), $state);
            if (!empty($flush['success'])) { $state['rollback_flush_all_completed_at'] = $now; }
            if ('' !== $state['last_error']) {
                $state['status'] = 'rollback_failed'; $state['run_status'] = 'failed'; $state['active_step'] = 'rollback_failed';
                $state['workflow_message'] = $state['last_error'];
            } else {
                $state = $this->invalidate_media_replacement_post_rollback_state($state);
                $state['status'] = 'rollback_complete'; $state['run_status'] = 'completed'; $state['active_step'] = 'rollback_complete'; $state['rollback_completed_at'] = $now;
                $state['workflow_message'] = __('Original references and metadata were restored and caches cleared. Copied optimized files are retained.', 'ultracache');
            }
            $this->update_media_replacement_workflow_state($state);
        }
        $status = $this->get_media_library_replacement_rollback_status();
        $failed = '' !== $state['last_error'];
        return array_merge($status, array('success' => !$failed, 'blocked' => $failed,
            'hasMore' => in_array($state['active_step'], $steps, true),
            'batchProcessed' => (int) ($result['batchProcessed'] ?? $result['batchProcessedRefs'] ?? 0),
            'batchRestored' => (int) ($result['batchRestored'] ?? $result['batchRestoredRefs'] ?? 0),
            'batchFailed' => (int) ($result['batchFailed'] ?? $result['batchRollbackFailedRefs'] ?? 0),
            'errors' => (array) ($result['errors'] ?? array()), 'warnings' => (array) ($result['warnings'] ?? array()),
            'message' => $state['workflow_message']));
    }

}
