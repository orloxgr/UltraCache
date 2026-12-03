<?php
/**
 * Resumable Theme CSS scanning, mutation, and verification.
 *
 * Native PHP streams are used only after UltraCache path guards succeed because
 * WP_Filesystem does not expose offset-based bounded reads or writes.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-media-replacement-theme-css-lexer-trait.php';

trait Ultra_Cache_Media_Replacement_Theme_CSS_Stream_Trait
{
    use Ultra_Cache_Media_Replacement_Theme_CSS_Lexer_Trait;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Private replacement registry tables use validated identifiers.

    private function get_media_replacement_theme_css_stream_chunk_size()
    {
        return 262144;
    }

    private function get_media_replacement_theme_css_stream_overlap_size()
    {
        return 4096;
    }

    private function get_media_replacement_theme_css_checksum_scheme()
    {
        return 'chain_md5_v1';
    }

    private function get_media_replacement_theme_css_checksum_seed()
    {
        return str_repeat('0', 32);
    }

    private function advance_media_replacement_theme_css_checksum($checksum, $chunk)
    {
        $checksum = preg_match('/^[a-f0-9]{32}$/', (string) $checksum) ? (string) $checksum : $this->get_media_replacement_theme_css_checksum_seed();
        return md5($checksum . pack('N', strlen((string) $chunk)) . (string) $chunk);
    }

    private function normalize_media_replacement_theme_css_stream_state($state)
    {
        $state = is_array($state) ? $state : array();
        $mode = sanitize_key((string) ($state['mode'] ?? ''));
        if (!in_array($mode, array('scan', 'validate', 'apply', 'verify'), true)) {
            $mode = '';
        }
        $phase = sanitize_key((string) ($state['phase'] ?? ''));
        if (!in_array($phase, array('read', 'backup_committed', 'temp_verify', 'source_verify', 'target_verify', 'committed', 'complete'), true)) {
            $phase = 'read';
        }

        $state_version = max(0, (int) ($state['state_version'] ?? 0));

        return array(
            'state_version'     => 4,
            'mode'              => $mode,
            'phase'             => $phase,
            'file_id'           => max(0, absint($state['file_id'] ?? 0)),
            'file_path'         => wp_normalize_path((string) ($state['file_path'] ?? '')),
            'relative_path'     => ltrim(str_replace('\\', '/', (string) ($state['relative_path'] ?? '')), '/'),
            'source_size'       => max(0, (int) ($state['source_size'] ?? 0)),
            'source_mtime'      => max(0, (int) ($state['source_mtime'] ?? 0)),
            'source_offset'     => max(0, (int) ($state['source_offset'] ?? 0)),
            'source_stat_available' => array_key_exists('source_stat_available', $state)
                ? (bool) $state['source_stat_available'] : (int) ($state['source_offset'] ?? 0) > 0,
            'output_offset'     => max(0, (int) ($state['output_offset'] ?? 0)),
            'carry_b64'         => (string) ($state['carry_b64'] ?? ''),
            'source_emit_offset' => max(0, (int) ($state['source_emit_offset'] ?? 0)),
            'lexer'             => !empty($state['lexer']) ? $this->normalize_media_replacement_theme_css_lexer($state['lexer']) : array(),
            'checksum_before'   => preg_match('/^[a-f0-9]{32}$/', (string) ($state['checksum_before'] ?? '')) ? (string) $state['checksum_before'] : $this->get_media_replacement_theme_css_checksum_seed(),
            'checksum_after'    => preg_match('/^[a-f0-9]{32}$/', (string) ($state['checksum_after'] ?? '')) ? (string) $state['checksum_after'] : $this->get_media_replacement_theme_css_checksum_seed(),
            'checksum_after_buffer_b64' => (string) ($state['checksum_after_buffer_b64'] ?? ''),
            'temp_path'         => wp_normalize_path((string) ($state['temp_path'] ?? '')),
            'backup_temp_path'  => wp_normalize_path((string) ($state['backup_temp_path'] ?? '')),
            'backup_path'       => wp_normalize_path((string) ($state['backup_path'] ?? '')),
            'commit_verify_path' => wp_normalize_path((string) ($state['commit_verify_path'] ?? '')),
            'commit_verify_offset' => max(0, (int) ($state['commit_verify_offset'] ?? 0)),
            'commit_verify_checksum' => preg_match('/^[a-f0-9]{32}$/', (string) ($state['commit_verify_checksum'] ?? '')) ? (string) $state['commit_verify_checksum'] : $this->get_media_replacement_theme_css_checksum_seed(),
            'commit_verify_size' => max(0, (int) ($state['commit_verify_size'] ?? 0)),
            'commit_verify_mtime' => max(0, (int) ($state['commit_verify_mtime'] ?? 0)),
            'commit_verified'   => $state_version >= 3 && !empty($state['commit_verified']),
            'failed_references' => array_filter((array) ($state['failed_references'] ?? array()), 'is_array'),
            'inserted_refs'     => max(0, (int) ($state['inserted_refs'] ?? 0)),
            'created_at'        => sanitize_text_field((string) ($state['created_at'] ?? '')),
            'updated_at'        => sanitize_text_field((string) ($state['updated_at'] ?? '')),
        );
    }

    private function get_media_replacement_theme_css_stream_state()
    {
        return $this->normalize_media_replacement_theme_css_stream_state($this->get_media_replacement_workflow_section('theme_css_stream'));
    }

    private function update_media_replacement_theme_css_stream_state(array $state)
    {
        $state['state_version'] = 4;
        $state['updated_at'] = current_time('mysql', true);
        $state = $this->normalize_media_replacement_theme_css_stream_state($state);
        $this->update_media_replacement_workflow_section('theme_css_stream', $state);
        return $state;
    }

    private function clear_media_replacement_theme_css_stream_state($delete_temporary_files = true)
    {
        $state = $this->get_media_replacement_theme_css_stream_state();
        if ($delete_temporary_files && function_exists('ultracache_safe_unlink')) {
            foreach (array('temp_path', 'backup_temp_path') as $field) {
                if (!empty($state[$field])) {
                    ultracache_safe_unlink($state[$field], 'media_library_replacement_theme_css_stream_cleanup');
                }
            }
        }
        $this->clear_media_replacement_workflow_section('theme_css_stream');
    }

    private function decode_media_replacement_theme_css_stream_carry(array $state)
    {
        if ('' === (string) ($state['carry_b64'] ?? '')) {
            return '';
        }
        $decoded = base64_decode((string) $state['carry_b64'], true);
        return is_string($decoded) ? $decoded : '';
    }

    private function append_media_replacement_theme_css_output_checksum(array $state, $data, $final = false)
    {
        $buffer = '';
        if ('' !== (string) ($state['checksum_after_buffer_b64'] ?? '')) {
            $decoded = base64_decode((string) $state['checksum_after_buffer_b64'], true);
            $buffer = is_string($decoded) ? $decoded : '';
        }
        $buffer .= (string) $data;
        $chunk_size = $this->get_media_replacement_theme_css_stream_chunk_size();
        while (strlen($buffer) >= $chunk_size) {
            $chunk = substr($buffer, 0, $chunk_size);
            $buffer = (string) substr($buffer, $chunk_size);
            $state['checksum_after'] = $this->advance_media_replacement_theme_css_checksum($state['checksum_after'], $chunk);
        }
        if ($final) {
            $state['checksum_after'] = $this->advance_media_replacement_theme_css_checksum($state['checksum_after'], $buffer);
            $buffer = '';
        }
        $state['checksum_after_buffer_b64'] = '' !== $buffer ? base64_encode($buffer) : '';
        return $state;
    }

    private function read_media_replacement_theme_css_stream_chunk($path, $offset, $length, $context)
    {
        if (!function_exists('ultracache_safe_stream_read_chunk')) {
            return false;
        }
        return ultracache_safe_stream_read_chunk($path, $offset, $length, (string) $context);
    }

    private function initialize_media_replacement_theme_css_stream_file($path, $context)
    {
        return function_exists('ultracache_safe_stream_initialize_file')
            && ultracache_safe_stream_initialize_file($path, (string) $context);
    }

    private function write_media_replacement_theme_css_stream_chunk($path, $offset, $data, $context)
    {
        if (!function_exists('ultracache_safe_stream_write_chunk')) {
            return false;
        }
        return ultracache_safe_stream_write_chunk($path, $offset, $data, (string) $context);
    }

    private function media_replacement_css_token_end($css, $start)
    {
        return ultracache_css_image_token_end($css, $start);
    }

    private function get_media_replacement_theme_css_units($css, $candidates = false)
    {
        return ultracache_css_image_units($css, $candidates);
    }

    private function resolve_media_replacement_theme_css_url($path, $raw)
    {
        $url = preg_replace_callback('/\\\\([a-f0-9]{1,6}[\t\r\n\f ]?|\r\n|[^\r\n\f])/i', static function ($m) {
            $value = trim($m[1]);
            return preg_match('/^[a-f0-9]{1,6}$/i', $value) ? html_entity_decode('&#x' . $value . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8') : $m[1];
        }, (string) $raw);
        foreach (array(array(get_stylesheet_directory(), get_stylesheet_directory_uri()), array(get_template_directory(), get_template_directory_uri())) as $root) {
            $base = trailingslashit(wp_normalize_path($root[0]));
            if (0 !== strpos(wp_normalize_path($path), $base)) { continue; }
            $source = trailingslashit($root[1]) . substr(wp_normalize_path($path), strlen($base));
            return WP_Http::make_absolute_url($url, $source);
        }
        return '';
    }

    private function get_media_replacement_theme_css_inventory_row_by_id($row_id)
    {
        global $wpdb;
        $table = $this->get_media_replacement_theme_css_files_table_name();
        $row_id = absint($row_id);
        if ('' === $table || $row_id <= 0 || !($wpdb instanceof wpdb)) {
            return array();
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d LIMIT 1', $table, $row_id), ARRAY_A);
        return is_array($row) ? $row : array();
    }

    private function get_media_replacement_theme_css_inventory_row_by_path($path)
    {
        global $wpdb;
        $table = $this->get_media_replacement_theme_css_files_table_name();
        $path = wp_normalize_path((string) $path);
        if ('' === $table || '' === $path || !($wpdb instanceof wpdb)) {
            return array();
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE path_hash = %s LIMIT 1', $table, md5($path)), ARRAY_A);
        return is_array($row) ? $row : array();
    }

    private function update_media_replacement_theme_css_inventory_stream_result($row_id, $scan_status, $checksum_before, $checksum_scheme, $validation_status = null, $checksum_after = null, $error_message = '')
    {
        global $wpdb;
        $table = $this->get_media_replacement_theme_css_files_table_name();
        $row_id = absint($row_id);
        if ('' === $table || $row_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }
        $data = array(
            'scan_status'     => sanitize_key((string) $scan_status),
            'checksum_before' => preg_match('/^[a-f0-9]{32}$/', (string) $checksum_before) ? (string) $checksum_before : '',
            'checksum_scheme' => sanitize_key((string) $checksum_scheme),
            'error_message'   => '' !== (string) $error_message ? wp_strip_all_tags((string) $error_message) : null,
            'updated_at'      => current_time('mysql', true),
        );
        $formats = array('%s', '%s', '%s', '%s', '%s');
        if (null !== $validation_status) {
            $data['validation_status'] = sanitize_key((string) $validation_status);
            $formats[] = '%s';
        }
        if (null !== $checksum_after) {
            $data['checksum_after'] = preg_match('/^[a-f0-9]{32}$/', (string) $checksum_after) ? (string) $checksum_after : '';
            $formats[] = '%s';
        }
        return false !== $wpdb->update($table, $data, array('id' => $row_id), $formats, array('%d'));
    }

    private function count_media_replacement_theme_css_file_refs($path)
    {
        global $wpdb;
        $table = $this->get_media_replacement_file_refs_table_name();
        $path = wp_normalize_path((string) $path);
        if ('' === $table || '' === $path || !($wpdb instanceof wpdb)) {
            return 0;
        }
        return max(0, (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE file_path = %s', $table, $path)));
    }

    private function replace_media_replacement_theme_css_image_type($unit, $mime)
    {
        return preg_replace_callback('~/\*.*?\*/(*SKIP)(*F)|"(?:\\\\.|[^"\\\\])*"(*SKIP)(*F)|\'(?:\\\\.|[^\'\\\\])*\'(*SKIP)(*F)|\b(type\(\s*)(["\'])[^"\']*\2(\s*\))~is',
            static fn($match) => $match[1] . $match[2] . $mime . $match[2] . $match[3], $unit);
    }

    /** Rewrite the current semantic image unit, preserving authored syntax/suffixes. */
    private function build_media_replacement_theme_css_image_unit($content, array $unit, array $item, $resolved)
    {
        $old = substr($content, $unit['start'], $unit['length']);
        // Keep authored URL topology and suffixes when the replacement stays in the same directory.
        $decoded = preg_replace('/[?#].*$/', '', $resolved);
        $suffix = substr($resolved, strlen($decoded));
        $new_url = (string) $item['new_url'] . $suffix;
        $raw = $unit['url'];
        if (false === strpos($raw, chr(92)) && dirname($item['old_relative_path']) === dirname($item['new_relative_path'])) {
            $raw_path = preg_replace('/[?#].*$/', '', $raw);
            $new_url = preg_replace('~[^/]+$~', rawurlencode(basename($item['new_relative_path'])), $raw_path) . substr($raw, strlen($raw_path));
        }
        $new_url = str_replace(array(chr(92), '"', "'", "\n", "\r"), array(chr(92) . chr(92), chr(92) . '"', chr(92) . "'", '', ''), $new_url);
        $new = substr_replace($old, $new_url, $unit['valueStart'], $unit['valueLength']);
        if (!empty($unit['typed'])) {
            $mime = 'avif' === strtolower(pathinfo($item['new_relative_path'], PATHINFO_EXTENSION)) ? 'image/avif' : 'image/webp';
            // Skip comments and quoted URL text before updating the actual descriptor.
            $new = $this->replace_media_replacement_theme_css_image_type($new, $mime);
        }
        return $new;
    }

    private function insert_media_replacement_theme_css_stream_references($path, $relative, $content)
    {
        $inserted = 0;
        foreach ($this->get_media_replacement_theme_css_units((string) $content) as $unit) {
            $resolved = $this->resolve_media_replacement_theme_css_url($path, $unit['url']);
            $reference = $this->normalize_media_replacement_reference_fragment_for_index($resolved);
            $item = $this->find_media_replacement_item_for_reference_match((string) ($reference['match'] ?? ''));
            if (empty($item)) { continue; }
            $old = substr($content, $unit['start'], $unit['length']);
            $new = $this->build_media_replacement_theme_css_image_unit($content, $unit, $item, $resolved);
            if ($old === $new) { continue; }
            $result = $this->insert_media_replacement_theme_css_ref_row($item, $path, $relative, $old, $new, str_repeat('0', 32));
            if (false === $result) { return false; }
            if ('inserted' === $result) { $inserted++; }
        }
        return $inserted;
    }

    private function initialize_media_replacement_theme_css_read_state($mode, array $file)
    {
        $now = current_time('mysql', true);
        return $this->update_media_replacement_theme_css_stream_state(array(
            'state_version'    => 3,
            'mode'             => $mode,
            'phase'            => 'read',
            'file_id'          => absint($file['id'] ?? 0),
            'file_path'        => wp_normalize_path((string) ($file['file_path'] ?? $file['path'] ?? '')),
            'relative_path'    => (string) ($file['relative_file_path'] ?? $file['relative'] ?? ''),
            'source_size'      => max(0, (int) ($file['file_size'] ?? $file['size'] ?? 0)),
            'source_mtime'     => max(0, (int) ($file['file_mtime'] ?? $file['mtime'] ?? 0)),
            'source_offset'    => 0,
            'source_stat_available' => false,
            'output_offset'    => 0,
            'carry_b64'        => '',
            'checksum_before'  => $this->get_media_replacement_theme_css_checksum_seed(),
            'checksum_after'   => $this->get_media_replacement_theme_css_checksum_seed(),
            'checksum_after_buffer_b64' => '',
            'inserted_refs'    => 0,
            'created_at'       => $now,
            'updated_at'       => $now,
        ));
    }

    /** Metadata and bytes must describe the same selected filesystem. */
    private function get_media_replacement_theme_css_file_stat($path)
    {
        $filesystem = $this->optimized_storage_filesystem();
        if (!$filesystem) { return false; }
        $provider_path = ultracache_filesystem_provider_path($filesystem, $path);
        clearstatcache(true, $provider_path);
        if (!$filesystem->is_file($provider_path)) { return false; }
        $size = $filesystem->size($provider_path);
        $mtime = $filesystem->mtime($provider_path);
        return false !== $size && false !== $mtime
            ? array('size' => (int) $size, 'mtime' => (int) $mtime) : false;
    }

    private function verify_media_replacement_theme_css_source_stat(array $state)
    {
        $path = (string) $state['file_path'];
        $stat = $this->get_media_replacement_theme_css_file_stat($path);
        $size = is_array($stat) ? $stat['size'] : false;
        $mtime = is_array($stat) ? $stat['mtime'] : false;
        return is_int($size) && is_int($mtime) && (int) $state['source_size'] === $size && (int) $state['source_mtime'] === $mtime;
    }

    private function initialize_media_replacement_theme_css_commit_verification(array $state, $phase, $path)
    {
        $phase = sanitize_key((string) $phase);
        $path = wp_normalize_path((string) $path);
        if (!in_array($phase, array('temp_verify', 'source_verify', 'target_verify'), true) || '' === $path) {
            return array('success' => false, 'message' => __('Theme CSS commit verification could not be initialized.', 'ultracache'));
        }
        $stat = $this->get_media_replacement_theme_css_file_stat($path);
        $size = is_array($stat) ? $stat['size'] : false;
        $mtime = is_array($stat) ? $stat['mtime'] : false;
        if (!is_int($size) || !is_int($mtime) || $size !== (int) ('source_verify' === $phase ? $state['source_size'] : $state['output_offset'])) {
            return array('success' => false, 'message' => __('Theme CSS commit verification found a missing file or unexpected output size. Retry this file.', 'ultracache'));
        }
        $state['phase'] = $phase;
        $state['commit_verify_path'] = $path;
        $state['commit_verify_offset'] = 0;
        $state['commit_verify_checksum'] = $this->get_media_replacement_theme_css_checksum_seed();
        $state['commit_verify_size'] = $size;
        $state['commit_verify_mtime'] = $mtime;
        return array('success' => true, 'state' => $this->update_media_replacement_theme_css_stream_state($state));
    }

    private function verify_media_replacement_theme_css_commit_stat(array $state)
    {
        $path = (string) ($state['commit_verify_path'] ?? '');
        $stat = '' !== $path ? $this->get_media_replacement_theme_css_file_stat($path) : false;
        $size = is_array($stat) ? $stat['size'] : false;
        $mtime = is_array($stat) ? $stat['mtime'] : false;
        return is_int($size)
            && is_int($mtime)
            && (int) ($state['commit_verify_size'] ?? -1) === $size
            && (int) ($state['commit_verify_mtime'] ?? -1) === $mtime;
    }

    /** Read the selected current source; discovery metadata is not permission. */
    private function read_media_replacement_theme_css_scan_chunk($path, $offset, $length)
    {
        return $this->media_replacement_rollback_io($path, function () use ($path, $offset, $length) {
            $read = $this->read_media_replacement_theme_css_stream_chunk($path, $offset, $length, 'media-theme-css-scan');
            if (!is_array($read)) { return false; }
            $read['stat'] = $this->get_media_replacement_theme_css_file_stat($path);
            return $read;
        });
    }

    private function restart_media_replacement_theme_css_scan_file(array $state)
    {
        global $wpdb;
        $cleared = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE file_path = %s AND status = %s',
            $this->get_media_replacement_file_refs_table_name(), $state['file_path'], 'pending'));
        if (false === $cleared) {
            return array('success' => false, 'code' => 'theme_css_scan_reset_failed', 'message' => __('Partial CSS reference work could not be refreshed:', 'ultracache') . ' ' . $state['file_path'] . ' ' . $wpdb->last_error);
        }
        $state = $this->initialize_media_replacement_theme_css_read_state('scan', array('id' => $state['file_id'], 'file_path' => $state['file_path'], 'relative_file_path' => $state['relative_path']));
        return array('success' => true, 'complete' => false, 'restarted' => true, 'state' => $state);
    }

    private function process_media_replacement_theme_css_scan_stream(array $state)
    {
        $path = (string) $state['file_path'];
        $operation = $this->read_media_replacement_theme_css_scan_chunk($path, $state['source_offset'], $this->get_media_replacement_theme_css_stream_chunk_size());
        $read = $operation['value'];
        if (!is_array($read)) {
            return array('success' => false, 'code' => 'theme_css_source_read_failed', 'message' => __('Theme CSS source could not be read:', 'ultracache') . ' ' . $path . ' ' . $operation['cause']);
        }
        $stat = $read['stat'];
        $stat_available = is_array($stat) && isset($stat['size'], $stat['mtime']);
        if ($stat_available && $state['source_offset'] > 0 && !empty($state['source_stat_available'])
            && ((int) $state['source_size'] !== (int) $stat['size'] || (int) $state['source_mtime'] !== (int) $stat['mtime'])) {
            // Bytes already parsed belong to the earlier source. Refresh only
            // this file's partial references and lexer, then consume current CSS.
            return $this->restart_media_replacement_theme_css_scan_file($state);
        }
        $state['source_stat_available'] = $stat_available;
        if ($stat_available) {
            $state['source_size'] = (int) $stat['size'];
            $state['source_mtime'] = (int) $stat['mtime'];
        } elseif ('' !== $operation['cause']) {
            $this->record_media_replacement_resource_failure('theme-css-scan', 'theme_css_source_stat_unavailable', array(), array('message' => $path . ' ' . $operation['cause']));
        }
        $chunk = (string) $read['data'];
        $eof = !empty($read['eof']);
        $state['checksum_before'] = $this->advance_media_replacement_theme_css_checksum($state['checksum_before'], $chunk);
        $state['source_offset'] += strlen($chunk);
        $processed = $this->process_media_replacement_theme_css_lexical_chunk($state, $chunk, $eof);
        if (empty($processed['success'])) { return $processed; }
        $state = $this->update_media_replacement_theme_css_stream_state($state);

        if (!$eof) {
            return array('success' => true, 'complete' => false, 'state' => $state);
        }

        $checksum = (string) $state['checksum_before'];
        // Primary references and the real stream cursor are already saved.
        // Apply stores the actual source/backup checksums when it mutates CSS;
        // a redundant per-reference scan checksum fan-out cannot authorize it.
        $inventory = $this->media_replacement_rollback_io($path, function () use ($state, $checksum) {
            global $wpdb;
            $saved = $this->update_media_replacement_theme_css_inventory_stream_result($state['file_id'], 'scanned', $checksum, $this->get_media_replacement_theme_css_checksum_scheme());
            if (!$saved) {
                throw new RuntimeException(__('Theme CSS scan diagnostics could not be updated.', 'ultracache') . ' ' . (string) $wpdb->last_error);
            }
            return true;
        });
        if (!$inventory['value']) {
            $this->record_media_replacement_resource_failure('theme-css-scan', 'theme_css_scan_diagnostics_failed',
                array('old_file_path' => $path), array('message' => $inventory['cause']));
        }
        return array('success' => true, 'complete' => true, 'state' => $state, 'checksum' => $checksum);
    }

    private function complete_media_replacement_theme_css_scan(array $state, array $batch = array())
    {
        // Actual source traversal and parsing are complete. Apply reads current
        // CSS at use; an extra file-set/checksum approval cannot authorize it.
        $this->clear_media_replacement_theme_css_stream_state(false);
        $state['status'] = 'completed';
        $state['phase'] = 'complete';
        $state['completed_at'] = current_time('mysql', true);
        $state['updated_at'] = $state['completed_at'];
        $state['root_index'] = count($state['roots']);
        $state['traversal_stack'] = array();
        $state = $this->update_media_replacement_theme_css_scan_state($state);
        return $this->build_media_replacement_theme_css_scan_response($state, $this->get_media_replacement_theme_css_summary(), $batch, false,
            __('Theme CSS reference scan is complete. Current CSS is read when replacements are applied.', 'ultracache'),
            __('Continue Prepare with the Theme CSS replacement preview.', 'ultracache'));
    }

    /** Actual failed source work, ordered independently of successful sources. */
    private function get_media_replacement_theme_css_failed_scan_files(array $state)
    {
        foreach ($state['failed_files'] as $file) {
            if ($file['id'] > $state['retry_cursor_file_id']) { return array($file); }
        }
        return array();
    }

    public function scan_media_library_replacement_theme_css_references($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array('success' => false, 'message' => __('Media Library replacement registry tables are not available.', 'ultracache'));
        }
        $args = is_array($args) ? $args : array();

        $limit = max(1, min(100, absint($args['limit'] ?? 20)));
        $entry_limit = max(25, min(2500, $limit * 25));
        $state = $this->get_media_replacement_theme_css_scan_state();
        $start_new = 'idle' === $state['phase'] || !empty($args['reset']) || !empty($args['start']);

        if ($start_new) {
            $this->clear_media_replacement_theme_css_stream_state(true);
            if (!$this->reset_media_replacement_theme_css_refs()) {
                return array('success' => false, 'message' => __('Theme CSS scan storage could not be reset for this workflow.', 'ultracache'));
            }
            $roots = $this->get_media_replacement_theme_css_roots();
            $now = current_time('mysql', true);
            $state = $this->initialize_media_replacement_theme_css_traversal(array(
                'state_version' => 3,
                'status' => 'scanning',
                'phase' => 'discover',
                'cursor_file_id' => 0,
                'total_files' => 0,
                'discovered_files' => 0,
                'scanned_files' => 0,
                'validated_files' => 0,
                'matched_refs' => 0,
                'matched_files' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'completed_at' => '',
            ), $roots);
            $state = $this->update_media_replacement_theme_css_scan_state($state);
        }

        if ('completed' === $state['status'] && 'complete' === $state['phase']) {
            $summary = $this->get_media_replacement_theme_css_summary();
            /* translators: 1: planned Theme CSS replacement count; 2: CSS file count. */
            $message = sprintf(__('Theme CSS reference scan is already complete with %1$d planned replacements across %2$d files.', 'ultracache'), (int) $summary['total'], (int) $summary['files']);
            return $this->build_media_replacement_theme_css_scan_response($state, $summary, array(), false, $message, __('Continue Prepare with the Theme CSS replacement preview.', 'ultracache'));
        }
        if ('failed' === $state['status']) {
            return $this->fail_media_replacement_theme_css_scan($state, 'theme_css_scan_failed', __('The Theme CSS scan is in a failed state. Restart Prepare to rebuild it.', 'ultracache'));
        }

        $batch = array('discovered' => 0, 'scanned' => 0, 'validated' => 0, 'refs' => 0);

        if ('discover' === $state['phase']) {
            $work_units = 0;
            $complete = false;
            while ($work_units < $entry_limit) {
                $error = '';
                $entry = $this->get_next_media_replacement_theme_css_traversal_entry($state, $error);
                if ('' !== $error) {
                    return $this->fail_media_replacement_theme_css_scan($state, 'theme_css_discovery_failed', $error);
                }
                if (!empty($entry['done'])) {
                    $complete = true;
                    break;
                }
                if (!empty($entry['worked'])) {
                    $work_units++;
                }
                if (!empty($entry['file'])) {
                    $result = $this->insert_media_replacement_theme_css_inventory_file($entry['file']);
                    if (false === $result) {
                        return $this->fail_media_replacement_theme_css_scan($state, 'theme_css_inventory_write_failed', __('Theme CSS discovery could not persist its file inventory.', 'ultracache'));
                    }
                    if ('inserted' === $result) {
                        $state['discovered_files']++;
                        $batch['discovered']++;
                    }
                }
            }
            if ($complete) {
                $state['total_files'] = $this->get_media_replacement_theme_css_inventory_count();
                $state['discovered_files'] = $state['total_files'];
                $state['phase'] = 'scan';
                $state['cursor_file_id'] = 0;
                $state['root_index'] = count($state['roots']);
                $state['traversal_stack'] = array();
            }
            $state['status'] = 'scanning';
            $state['updated_at'] = current_time('mysql', true);
            $state = $this->update_media_replacement_theme_css_scan_state($state);
            if ($complete) {
                /* translators: %d: discovered Theme CSS file count. */
                $message = sprintf(__('Theme CSS discovery completed with %d files. The resumable content scan is ready to continue.', 'ultracache'), (int) $state['total_files']);
            } else {
                /* translators: %d: Theme CSS files discovered so far. */
                $message = sprintf(__('Theme CSS discovery is continuing. %d CSS files have been found so far.', 'ultracache'), (int) $state['discovered_files']);
            }
            return $this->build_media_replacement_theme_css_scan_response($state, array(), $batch, true, $message, $complete ? __('Continue with the persisted Theme CSS inventory scan.', 'ultracache') : __('Continue discovering Theme CSS files from the saved directory cursor.', 'ultracache'));
        }

        if (in_array($state['phase'], array('scan', 'retry'), true)) {
            $retrying = 'retry' === $state['phase'];
            $completed_files = 0;
            $stream_steps = 0;
            while ($completed_files < $limit && $stream_steps++ < 4) {
                $stream = $this->get_media_replacement_theme_css_stream_state();
                $result = null;
                if ('scan' !== $stream['mode']) {
                    $rows = $retrying
                        ? $this->get_media_replacement_theme_css_failed_scan_files($state)
                        : $this->get_media_replacement_theme_css_inventory_rows($state['cursor_file_id'], 1);
                    if (empty($rows)) { break; }
                    if ($retrying) {
                        $stream = array('file_id' => $rows[0]['id'], 'file_path' => $rows[0]['file_path'], 'relative_path' => $rows[0]['relative_file_path']);
                        // Retry only this failed source from current bytes, replacing
                        // its incomplete reference work rather than rebuilding Prepare.
                        $reset = $this->restart_media_replacement_theme_css_scan_file($stream);
                        if (empty($reset['success'])) { $result = $reset; }
                        else { $stream = $reset['state']; }
                    } else {
                        $stream = $this->initialize_media_replacement_theme_css_read_state('scan', $rows[0]);
                    }
                }
                $result = $result ?? $this->process_media_replacement_theme_css_scan_stream($stream);
                if (empty($result['success'])) {
                    $message = (string) ($result['message'] ?? __('Theme CSS stream scanning failed.', 'ultracache'));
                    if (false === strpos($message, (string) $stream['file_path'])) { $message .= ' ' . $stream['file_path']; }
                    $code = (string) ($result['code'] ?? 'theme_css_source_scan_failed');
                    $this->record_media_replacement_resource_failure('theme-css-scan', $code, array(), array('message' => $message));
                    $state['failed_files'][$stream['file_id']] = array('id' => $stream['file_id'], 'file_path' => $stream['file_path'],
                        'relative_file_path' => $stream['relative_path'], 'code' => $code, 'message' => $message);
                    $state[$retrying ? 'retry_cursor_file_id' : 'cursor_file_id'] = $stream['file_id'];
                    $batch['failed'] = (int) ($batch['failed'] ?? 0) + 1;
                    $completed_files++;
                    $this->clear_media_replacement_theme_css_stream_state(false);
                    continue;
                }
                if (empty($result['complete'])) { continue; }
                $file_refs = $this->count_media_replacement_theme_css_file_refs($stream['file_path']);
                $state[$retrying ? 'retry_cursor_file_id' : 'cursor_file_id'] = $stream['file_id'];
                unset($state['failed_files'][$stream['file_id']]);
                $state['scanned_files']++;
                $state['matched_refs'] += $file_refs;
                if ($file_refs > 0) { $state['matched_files']++; }
                $batch['scanned']++;
                $batch['refs'] += $file_refs;
                $completed_files++;
                $this->clear_media_replacement_theme_css_stream_state(false);
            }

            $active_stream = $this->get_media_replacement_theme_css_stream_state();
            $has_rows = 'scan' === $active_stream['mode'];
            if (!$has_rows) {
                $has_rows = $retrying ? !empty($this->get_media_replacement_theme_css_failed_scan_files($state))
                    : !empty($this->get_media_replacement_theme_css_inventory_rows($state['cursor_file_id'], 1));
            }
            if (!$has_rows && empty($state['failed_files'])) {
                return $this->complete_media_replacement_theme_css_scan($state, $batch);
            }
            if (!$has_rows) {
                // This pass attempted every independent source. A later explicit
                // Resume retries the actual failed sources, never a whole reset.
                $state['phase'] = 'retry';
                $state['retry_cursor_file_id'] = 0;
            }
            $state['status'] = 'scanning';
            $state['updated_at'] = current_time('mysql', true);
            $state = $this->update_media_replacement_theme_css_scan_state($state);
            $summary = array('total' => (int) $state['matched_refs'], 'pending' => (int) $state['matched_refs'], 'applied' => 0, 'verified' => 0, 'failed' => 0, 'files' => (int) $state['matched_files']);
            /* translators: 1: scanned CSS files; 2: total CSS files; 3: planned replacement count. */
            $message = sprintf(__('Theme CSS scan: %1$d of %2$d files completed, %3$d planned replacements found.', 'ultracache'), (int) $state['scanned_files'], (int) $state['total_files'], (int) $state['matched_refs']);
            return $this->build_media_replacement_theme_css_scan_response($state, $summary, $batch, $has_rows, $message,
                __('Continue the current CSS source scan.', 'ultracache'));
        }

        if ('validate_file_set' === $state['phase']) {
            // Older saved workflows already finished the real content scan.
            return $this->complete_media_replacement_theme_css_scan($state);
        }

        return $this->fail_media_replacement_theme_css_scan($state, 'theme_css_scan_failed', __('The Theme CSS scan reached an unsupported phase. Restart Prepare.', 'ultracache'));
    }

    private function get_media_replacement_theme_css_next_file(array $statuses, array $excluded_paths = array())
    {
        global $wpdb;
        $table = $this->get_media_replacement_file_refs_table_name();
        $statuses = array_values(array_intersect(array_map('sanitize_key', $statuses), array('pending', 'failed', 'applied', 'verify_failed')));
        if ('' === $table || empty($statuses) || !($wpdb instanceof wpdb)) {
            return '';
        }
        $sql = 'SELECT file_path FROM %i WHERE (' . implode(' OR ', array_fill(0, count($statuses), 'status = %s')) . ')';
        $values = array_merge(array($table), $statuses);
        if ($excluded_paths) {
            $sql .= ' AND file_path NOT IN (' . implode(',', array_fill(0, count($excluded_paths), '%s')) . ')';
            $values = array_merge($values, array_values($excluded_paths));
        }
        $path = $wpdb->get_var($wpdb->prepare($sql . ' ORDER BY id ASC LIMIT 1', $values));
        if ('' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Theme CSS work could not be read.', 'ultracache') . ' ' . $wpdb->last_error); }
        return wp_normalize_path((string) $path);
    }

    private function get_media_replacement_theme_css_file_rows($path, array $statuses)
    {
        global $wpdb;
        $table = $this->get_media_replacement_file_refs_table_name();
        $path = wp_normalize_path((string) $path);
        $statuses = array_values(array_intersect(array_map('sanitize_key', $statuses), array('pending', 'failed', 'applied', 'verify_failed')));
        if ('' === $table || '' === $path || empty($statuses) || !($wpdb instanceof wpdb)) {
            return array();
        }
        if (1 === count($statuses)) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE file_path = %s AND status = %s ORDER BY id ASC', $table, $path, $statuses[0]), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE file_path = %s AND (status = %s OR status = %s) ORDER BY id ASC', $table, $path, $statuses[0], $statuses[1]), ARRAY_A);
        }
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Theme CSS references could not be read.', 'ultracache') . ' ' . $wpdb->last_error); }
        return $rows;
    }

    private function reset_media_replacement_theme_css_file_flags($path)
    {
        global $wpdb;
        $table = $this->get_media_replacement_file_refs_table_name();
        $path = wp_normalize_path((string) $path);
        if ('' === $table || '' === $path || !($wpdb instanceof wpdb)) {
            return false;
        }
        $data = array('verify_old_found' => 0, 'verify_new_found' => 0, 'updated_at' => current_time('mysql', true));
        return false !== $wpdb->update($table, $data, array('file_path' => $path), array('%d', '%d', '%s'), array('%s'));
    }

    private function mark_media_replacement_theme_css_ref_flag($row_id, $field)
    {
        global $wpdb;
        $allowed = array('verify_old_found', 'verify_new_found');
        if (!in_array($field, $allowed, true)) {
            return false;
        }
        $table = $this->get_media_replacement_file_refs_table_name();
        $row_id = absint($row_id);
        if ('' === $table || $row_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }
        return false !== $wpdb->update($table, array($field => 1, 'updated_at' => current_time('mysql', true)), array('id' => $row_id), array('%d', '%s'), array('%d'));
    }

    private function build_media_replacement_theme_css_temp_path($path, $suffix)
    {
        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        if (empty($uploads['basedir']) || !function_exists('ultracache_storage_join_path')) {
            return '';
        }
        $name = md5(wp_normalize_path((string) $path)) . '-' . sanitize_file_name(basename((string) $path)) . '.' . sanitize_key((string) $suffix) . '.tmp';
        return ultracache_storage_join_path((string) $uploads['basedir'], 'ultracache/theme-css-temp/current/' . $name);
    }

    private function initialize_media_replacement_theme_css_apply_state($path)
    {
        $read = $this->media_replacement_rollback_io($path, fn() => $this->get_media_replacement_theme_css_file_stat($path));
        if (!is_array($read['value'])) {
            return array('success' => false, 'message' => __('Theme CSS source could not be opened for replacement:', 'ultracache') . ' ' . $path . ' ' . $read['cause']);
        }
        $size = (int) $read['value']['size'];
        $mtime = (int) $read['value']['mtime'];
        $backup = $this->build_media_replacement_theme_css_backup_path($path);
        $temp = $this->build_media_replacement_theme_css_temp_path($path, 'output');
        $backup_temp = $this->build_media_replacement_theme_css_temp_path($path, 'backup');
        $temp_ready = '' !== $temp && $this->initialize_media_replacement_theme_css_stream_file($temp, 'media_library_replacement_theme_css_temp');
        $backup_temp_ready = '' !== $backup_temp && $this->initialize_media_replacement_theme_css_stream_file($backup_temp, 'media_library_replacement_theme_css_backup_temp');
        if ('' === $backup || !$temp_ready || !$backup_temp_ready) {
            if (function_exists('ultracache_safe_unlink')) {
                if ($temp_ready) {
                    ultracache_safe_unlink($temp, 'media_library_replacement_theme_css_temp_init_cleanup');
                }
                if ($backup_temp_ready) {
                    ultracache_safe_unlink($backup_temp, 'media_library_replacement_theme_css_backup_temp_init_cleanup');
                }
            }
            return array('success' => false, 'message' => __('Theme CSS temporary replacement files could not be initialized.', 'ultracache'));
        }
        $state = $this->initialize_media_replacement_theme_css_read_state('apply',
            array('file_path' => $path, 'file_size' => $size, 'file_mtime' => $mtime));
        $state['temp_path'] = $temp;
        $state['backup_temp_path'] = $backup_temp;
        $state['backup_path'] = $backup;
        return array('success' => true, 'state' => $this->update_media_replacement_theme_css_stream_state($state));
    }

    private function transform_media_replacement_theme_css_segment($path, $segment, array &$state = array())
    {
        $by_resource = array('old' => array(), 'new' => array());
        foreach ($this->get_media_replacement_theme_css_file_rows($path, array('pending', 'failed')) as $row) {
            foreach (array('old', 'new') as $kind) {
                foreach ($this->get_media_replacement_theme_css_units((string) $row[$kind . '_fragment'], true) as $expected) {
                    $reference = $this->normalize_media_replacement_reference_fragment_for_index($this->resolve_media_replacement_theme_css_url($path, $expected['url']));
                    if ('' !== ($reference['match'] ?? '')) { $by_resource[$kind][$reference['match']][$row['id']] = $row; }
                }
            }
        }
        foreach (array_reverse($this->get_media_replacement_theme_css_units($segment)) as $unit) {
            $resolved = $this->resolve_media_replacement_theme_css_url($path, $unit['url']);
            $reference = $this->normalize_media_replacement_reference_fragment_for_index($resolved);
            $key = (string) ($reference['match'] ?? '');
            $matches = $by_resource['old'][$key] ?? $by_resource['new'][$key] ?? array();
            if (empty($matches)) { continue; }
            $matched = reset($matches);
            try { $resource = $this->get_media_replacement_reference_resource($matched); }
            catch (Throwable $error) { $resource = array('available' => false, 'message' => $error->getMessage()); }
            if (empty($resource['available'])) {
                $failure = $this->record_media_replacement_resource_failure('theme-css-apply', 'replacement_unavailable_for_reference', $resource['row'] ?? $matched, $resource);
                foreach ($matches as $row) {
                    $state['failed_references'][absint($row['id'])] = $this->fail_media_replacement_theme_css_reference($row, $failure['message']);
                }
                // Keep working original URLs when actual publication failed.
                continue;
            }
            if (isset($by_resource['old'][$key])) {
                $output = $this->build_media_replacement_theme_css_image_unit($segment, $unit, $resource['row'], $resolved);
                $segment = substr_replace($segment, $output, $unit['start'], $unit['length']);
            }
        }
        return $segment;
    }

    private function fail_media_replacement_theme_css_reference(array $row, $message)
    {
        global $wpdb;
        try {
            $saved = $wpdb->update($this->get_media_replacement_file_refs_table_name(),
                array('status' => 'failed', 'error_message' => $message, 'updated_at' => current_time('mysql', true)),
                array('id' => absint($row['id'])), array('%s', '%s', '%s'), array('%d'));
            $cause = false === $saved ? (string) $wpdb->last_error : '';
        } catch (\Throwable $error) {
            $saved = false; $cause = $error->getMessage();
        }
        if (false === $saved) {
            $message .= ' ' . __('Theme CSS reference failure could not be saved:', 'ultracache') . ' ' . $cause;
            $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_reference_failure_write_failed',
                array('id' => absint($row['item_id']), 'old_file_path' => $row['file_path']), array('message' => $message));
        }
        return array('message' => $message, 'progressPending' => false === $saved);
    }

    /** Consume only this failed file; actual current bytes are used on Retry. */
    private function fail_media_replacement_theme_css_apply_file($path, $message)
    {
        global $wpdb;
        $message = $path . ': ' . $message;
        // All pending references share this file failure. Recording it needs
        // the actual path, not a separate read/approval of every reference.
        try {
            $saved = $wpdb->update($this->get_media_replacement_file_refs_table_name(),
                array('status' => 'failed', 'error_message' => $message, 'updated_at' => current_time('mysql', true)),
                array('file_path' => $path, 'status' => 'pending'), array('%s', '%s', '%s'), array('%s', '%s'));
            $cause = false === $saved ? (string) $wpdb->last_error : '';
        } catch (\Throwable $error) {
            $saved = false;
            $cause = $error->getMessage();
        }
        if (false === $saved) {
            $message .= ' ' . $cause;
            $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_failure_write_failed',
                array('old_file_path' => $path), array('message' => $message));
            $this->defer_media_replacement_theme_css_apply_file($path);
        }
        $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_file_apply_failed',
            array('old_file_path' => $path), array('code' => 'theme_css_file_apply_failed', 'message' => $message));
        $cleanup = $this->media_replacement_rollback_io($path, function () { $this->clear_media_replacement_theme_css_stream_state(); return true; });
        if (!$cleanup['value'] || '' !== $cleanup['cause']) {
            $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_stream_cleanup_failed',
                array('old_file_path' => $path), array('message' => $cleanup['cause']));
            // Clearing workflow state is required to select the next file. Do
            // not claim it advanced if that actual store write failed.
            if (!$cleanup['value']) { throw new Ultra_Cache_Media_Replacement_Storage_Exception($cleanup['cause']); }
        }
        return $message;
    }

    /** Keep actual committed work for progress reconciliation, never as approval. */
    private function defer_media_replacement_theme_css_apply_file($path, array $committed = array(), $message = '')
    {
        $workflow = $this->get_media_replacement_workflow_state();
        $workflow['do_theme_css_deferred_paths'][] = $path;
        if ($committed) {
            $workflow['do_theme_css_pending_commits'][$path] = array('state' => $committed, 'message' => $message);
        }
        $this->update_media_replacement_workflow_state($workflow);
    }

    private function persist_media_replacement_theme_css_applied_state(array $state)
    {
        global $wpdb;
        $table = $this->get_media_replacement_file_refs_table_name();
        $failed_ids = array_map('absint', array_keys((array) ($state['failed_references'] ?? array())));
        if ($failed_ids) {
            // A retained original whose resource failed is not an applied row,
            // even when its earlier failure-status write was unavailable.
            $sql = 'UPDATE %i SET status=%s,backup_file_path=%s,checksum_before=%s,checksum_after=%s,error_message=NULL,updated_at=%s WHERE file_path=%s AND status=%s AND id NOT IN ('
                . implode(',', array_fill(0, count($failed_ids), '%d')) . ')';
            $values = array_merge(array($table, 'applied', $state['backup_path'], $state['checksum_before'], $state['checksum_after'], current_time('mysql', true), $state['file_path'], 'pending'), $failed_ids);
            $updated = false !== $wpdb->query($wpdb->prepare($sql, $values));
        } else {
            $updated = $wpdb instanceof wpdb && false !== $wpdb->update(
                $table,
                array(
                    'status' => 'applied',
                    'backup_file_path' => $state['backup_path'],
                    'checksum_before' => $state['checksum_before'],
                    'checksum_after' => $state['checksum_after'],
                    'error_message' => null,
                    'updated_at' => current_time('mysql', true),
                ),
                array('file_path' => $state['file_path'], 'status' => 'pending'),
                array('%s', '%s', '%s', '%s', '%s', '%s'),
                array('%s', '%s')
            );
        }
        if (!$updated) {
            $cause = $wpdb instanceof wpdb ? (string) $wpdb->last_error : __('WordPress database connection is unavailable.', 'ultracache');
            $message = __('Theme CSS was committed, but its progress could not be saved:', 'ultracache') . ' ' . $state['file_path'] . ' ' . $cause;
            $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_apply_result_write_failed',
                array('old_file_path' => $state['file_path']), array('message' => $message));
            return array('success' => false, 'complete' => true, 'progressPending' => true, 'committedState' => $state, 'message' => $message);
        }
        $applied_refs = (int) $wpdb->rows_affected;
        $inventory = $this->media_replacement_rollback_io($state['file_path'], function () use ($state) {
            global $wpdb;
            $row = $this->get_media_replacement_theme_css_inventory_row_by_path($state['file_path']);
            if (empty($row)) { throw new RuntimeException(__('Theme CSS diagnostic inventory is unavailable.', 'ultracache') . ' ' . $wpdb->last_error); }
            return $this->update_media_replacement_theme_css_inventory_stream_result($row['id'], 'scanned', $state['checksum_before'], $this->get_media_replacement_theme_css_checksum_scheme(), 'validated', $state['checksum_after']);
        });
        if (!$inventory['value']) {
            $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_inventory_write_failed',
                array('old_file_path' => $state['file_path']), array('message' => __('Theme CSS was applied, but its diagnostic inventory could not be updated.', 'ultracache') . ' ' . $inventory['cause'] . ' ' . $wpdb->last_error));
        }
        $pending_failures = array_filter((array) ($state['failed_references'] ?? array()), static fn($failure) => !empty($failure['progressPending']));
        return array('success' => true, 'complete' => true, 'appliedRefs' => $applied_refs,
            'referenceProgressPending' => !empty($pending_failures),
            'message' => implode(' ', array_unique(array_column($pending_failures, 'message'))));
    }

    private function publish_media_replacement_theme_css_file($from, $to, $context)
    {
        $cause = '';
        $failure = static function ($stage, $native_error = '') use (&$cause, $from, $to, $context) {
            $cause = $stage . ': ' . $native_error;
            return ultracache_filesystem_failure('Theme CSS publication failed',
                array('from' => $from, 'to' => $to, 'context' => $context, 'stage' => $stage, 'native_error' => $native_error));
        };
        $filesystem = $this->optimized_storage_filesystem();
        $result = $this->media_replacement_rollback_io($to, static fn() => ultracache_publish_prepared_file($filesystem, $from, $to, null, $failure));
        return array('success' => (bool) $result['value'], 'message' => trim($cause . ' ' . $result['cause']));
    }

    private function process_media_replacement_theme_css_commit_verification(array $state)
    {
        $phase = (string) $state['phase'];
        if ('temp_verify' === $phase && !$this->optimized_storage_path_exists((string) $state['temp_path'], true)) {
            $initialized = $this->initialize_media_replacement_theme_css_commit_verification($state, 'target_verify', $state['file_path']);
            if (empty($initialized['success'])) {
                return $initialized;
            }
            return array('success' => true, 'complete' => false, 'state' => $initialized['state']);
        }
        if (!$this->verify_media_replacement_theme_css_commit_stat($state)) {
            return array('success' => false, 'message' => __('Theme CSS changed while its committed bytes were being checked. Retry this file.', 'ultracache'));
        }
        $read = $this->read_media_replacement_theme_css_stream_chunk(
            $state['commit_verify_path'],
            $state['commit_verify_offset'],
            $this->get_media_replacement_theme_css_stream_chunk_size(),
            'media_library_replacement_theme_css_commit_verify'
        );
        if (!is_array($read)) {
            return array('success' => false, 'message' => __('Theme CSS commit verification could not read the file.', 'ultracache'));
        }
        $chunk = (string) $read['data'];
        $eof = !empty($read['eof']);
        $state['commit_verify_checksum'] = $this->advance_media_replacement_theme_css_checksum($state['commit_verify_checksum'], $chunk);
        $state['commit_verify_offset'] += strlen($chunk);
        if ($eof && $state['commit_verify_offset'] > 0 && 0 === $state['commit_verify_offset'] % $this->get_media_replacement_theme_css_stream_chunk_size()) {
            $state['commit_verify_checksum'] = $this->advance_media_replacement_theme_css_checksum($state['commit_verify_checksum'], '');
        }
        $state = $this->update_media_replacement_theme_css_stream_state($state);
        if (!$eof) {
            return array('success' => true, 'complete' => false, 'state' => $state);
        }
        if (!$this->verify_media_replacement_theme_css_commit_stat($state)
            || (int) $state['commit_verify_offset'] !== (int) ('source_verify' === $phase ? $state['source_size'] : $state['output_offset'])
            || !hash_equals((string) ('source_verify' === $phase ? $state['checksum_before'] : $state['checksum_after']), (string) $state['commit_verify_checksum'])) {
            return array('success' => false, 'message' => __('Theme CSS committed bytes do not match the output just written. Retry this file.', 'ultracache'));
        }

        if ('temp_verify' === $phase) {
            $initialized = $this->initialize_media_replacement_theme_css_commit_verification($state, 'source_verify', $state['file_path']);
            return array_merge($initialized, array('complete' => false));
        }
        if ('source_verify' === $phase) {
            if (!$this->verify_media_replacement_theme_css_source_stat($state)) {
                return array('success' => false, 'message' => __('Theme CSS changed before the verified transformed file could be committed and was not overwritten.', 'ultracache'));
            }
            $publication = $this->publish_media_replacement_theme_css_file($state['temp_path'], $state['file_path'], 'media_library_replacement_theme_css_apply_commit');
            if (!$publication['success']) {
                return array('success' => false, 'retry' => true, 'message' => __('Theme CSS transformed output could not be published:', 'ultracache') . ' ' . $state['file_path'] . ' ' . $publication['message']);
            }
            $initialized = $this->initialize_media_replacement_theme_css_commit_verification($state, 'target_verify', $state['file_path']);
            if (empty($initialized['success'])) {
                return array('success' => false, 'retry' => true, 'message' => (string) ($initialized['message'] ?? __('Theme CSS target verification could not start after the file commit. Retry this file.', 'ultracache')));
            }
            return array('success' => true, 'complete' => false, 'state' => $initialized['state']);
        }

        $state['checksum_after'] = (string) $state['commit_verify_checksum'];
        $state['phase'] = 'committed';
        $state['commit_verified'] = true;
        $state['commit_verify_path'] = '';
        $state['commit_verify_offset'] = 0;
        $state['commit_verify_checksum'] = $this->get_media_replacement_theme_css_checksum_seed();
        $state['commit_verify_size'] = 0;
        $state['commit_verify_mtime'] = 0;
        $state = $this->update_media_replacement_theme_css_stream_state($state);
        return $this->persist_media_replacement_theme_css_applied_state($state);
    }

    private function complete_media_replacement_theme_css_apply_file(array $state)
    {
        // Current CSS has been read/transformed. A removed authored rule needs
        // no replacement; observation writes cannot approve the file commit.
        if ('read' === $state['phase']) {
            if (!$this->verify_media_replacement_theme_css_source_stat($state)) {
                return array('success' => false, 'message' => __('Theme CSS source changed during this replacement read. Retry this file.', 'ultracache'));
            }
            $backup_directory = $this->media_replacement_rollback_io($state['backup_path'], fn() => $this->optimized_storage_ensure_directory(dirname($state['backup_path'])));
            if (!$backup_directory['value']) {
                $message = __('Theme CSS backup directory could not be created:', 'ultracache') . ' ' . dirname($state['backup_path']) . ' ' . $backup_directory['cause'];
                $this->record_media_replacement_resource_failure('theme-css-apply', 'theme_css_backup_directory_failed', array(), array('code' => 'theme_css_backup_directory_failed', 'message' => $message));
                return array('success' => false, 'message' => $message);
            }
            if (!$this->optimized_storage_path_exists($state['backup_path'], true)) {
                $publication = $this->publish_media_replacement_theme_css_file($state['backup_temp_path'], $state['backup_path'], 'media_library_replacement_theme_css_backup_commit');
                if (!$publication['success']) {
                    return array('success' => false, 'message' => __('Theme CSS backup could not be published:', 'ultracache') . ' ' . $state['backup_path'] . ' ' . $publication['message']);
                }
            }
            $state['phase'] = 'backup_committed';
            $state = $this->update_media_replacement_theme_css_stream_state($state);
        }
        if ('backup_committed' === $state['phase']) {
            if ($this->optimized_storage_path_exists($state['temp_path'], true)) {
                if (!$this->verify_media_replacement_theme_css_source_stat($state)) {
                    return array('success' => false, 'message' => __('Theme CSS changed before the transformed file could be verified and was not overwritten.', 'ultracache'));
                }
                return $this->initialize_media_replacement_theme_css_commit_verification($state, 'temp_verify', $state['temp_path']);
            }
            return $this->initialize_media_replacement_theme_css_commit_verification($state, 'target_verify', $state['file_path']);
        }
        if (in_array($state['phase'], array('temp_verify', 'source_verify', 'target_verify'), true)) {
            return $this->process_media_replacement_theme_css_commit_verification($state);
        }
        if ('committed' === $state['phase']) {
            if (empty($state['commit_verified'])) {
                return $this->initialize_media_replacement_theme_css_commit_verification($state, 'target_verify', $state['file_path']);
            }
            return $this->persist_media_replacement_theme_css_applied_state($state);
        }
        return array('success' => false, 'message' => __('Theme CSS apply state could not be reconciled.', 'ultracache'));
    }

    private function process_media_replacement_theme_css_apply_stream(array $state)
    {
        if (in_array($state['phase'], array('backup_committed', 'temp_verify', 'source_verify', 'target_verify', 'committed'), true)) {
            return $this->complete_media_replacement_theme_css_apply_file($state);
        }
        if (!$this->verify_media_replacement_theme_css_source_stat($state)) {
            return array('success' => false, 'message' => __('Theme CSS source changed during this replacement read. Retry this file.', 'ultracache'));
        }
        $read = $this->read_media_replacement_theme_css_stream_chunk($state['file_path'], $state['source_offset'], $this->get_media_replacement_theme_css_stream_chunk_size(), 'media_library_replacement_theme_css_apply_stream');
        if (!is_array($read)) {
            return array('success' => false, 'message' => __('Theme CSS file could not be read during replacement.', 'ultracache'));
        }
        $chunk = (string) $read['data'];
        $eof = !empty($read['eof']);
        if (false === $this->write_media_replacement_theme_css_stream_chunk($state['backup_temp_path'], $state['source_offset'], $chunk, 'media_library_replacement_theme_css_backup_stream')) {
            return array('success' => false, 'message' => __('Theme CSS backup could not be written.', 'ultracache'));
        }
        $state['checksum_before'] = $this->advance_media_replacement_theme_css_checksum($state['checksum_before'], $chunk);
        $state['source_offset'] += strlen($chunk);
        $processed = $this->process_media_replacement_theme_css_lexical_chunk($state, $chunk, $eof);
        if (empty($processed['success'])) { return $processed; }
        if ($eof) {
            $state = $this->append_media_replacement_theme_css_output_checksum($state, '', true);
        }
        $state = $this->update_media_replacement_theme_css_stream_state($state);
        if (!$eof) {
            return array('success' => true, 'complete' => false, 'state' => $state);
        }
        return $this->complete_media_replacement_theme_css_apply_file($state);
    }

    public function apply_media_library_replacement_theme_css_replacements($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array('success' => false, 'message' => __('Media Library replacement registry tables are not available.', 'ultracache'));
        }
        $args = is_array($args) ? $args : array();
        $authorization = $this->authorize_media_replacement_destructive_action('theme_css_apply', $args);
        if (empty($authorization['success'])) {
            return $authorization;
        }
        $limit = max(1, min(100, absint($args['limit'] ?? 25)));
        $processed_files = 0;
        $applied_refs = 0;
        $failed_files = 0;
        $progress_failures = 0;
        $failures = array();

        $stream_steps = 0;
        while ($processed_files < $limit && $stream_steps++ < 4) {
            $workflow = $this->get_media_replacement_workflow_state();
            $deferred = $workflow['do_theme_css_deferred_paths'];
            $stream = $this->get_media_replacement_theme_css_stream_state();
            if ('apply' !== $stream['mode']) {
                $path = $this->get_media_replacement_theme_css_next_file(array('pending'), $deferred);
                if ('' === $path) {
                    break;
                }
                $pending = $workflow['do_theme_css_pending_commits'][$path]['state'] ?? array();
                // A fully applied file only needs progress reconciliation. A
                // partial file with failed image units must process its current
                // bytes again after the resource is repaired, preserving backup.
                $operation = $this->media_replacement_rollback_io($path, fn() => $pending && empty($pending['failed_references'])
                    ? array('success' => true, 'state' => $this->update_media_replacement_theme_css_stream_state($pending))
                    : $this->initialize_media_replacement_theme_css_apply_state($path));
                $initialized = is_array($operation['value']) ? $operation['value'] : array();
                if (empty($initialized['success'])) {
                    $message = $this->fail_media_replacement_theme_css_apply_file($path, (string) ($initialized['message'] ?? __('Theme CSS apply could not start.', 'ultracache')) . ' ' . $operation['cause']);
                    $failures[] = array('file' => $path, 'message' => $message);
                    $failed_files++; $processed_files++;
                    continue;
                }
                $stream = $initialized['state'];
            }
            $operation = $this->media_replacement_rollback_io($stream['file_path'], fn() => $this->process_media_replacement_theme_css_apply_stream($stream));
            $result = is_array($operation['value']) ? $operation['value'] : array();
            if (!empty($result['progressPending'])) {
                $this->defer_media_replacement_theme_css_apply_file($stream['file_path'], $result['committedState'], $result['message']);
                $this->clear_media_replacement_theme_css_stream_state();
                $progress_failures++; $processed_files++;
                continue;
            }
            if (empty($result['success'])) {
                $message = $this->fail_media_replacement_theme_css_apply_file($stream['file_path'], (string) ($result['message'] ?? __('Theme CSS apply failed.', 'ultracache')) . ' ' . $operation['cause']);
                $failures[] = array('file' => $stream['file_path'], 'message' => $message);
                $failed_files++; $processed_files++;
                continue;
            }
            if (empty($result['complete'])) {
                continue;
            }
            $applied_refs += (int) ($result['appliedRefs'] ?? 0);
            $processed_files++;
            if (!empty($result['referenceProgressPending'])) {
                $this->defer_media_replacement_theme_css_apply_file($stream['file_path']);
                $progress_failures++;
                $failures[] = array('file' => $stream['file_path'], 'message' => $result['message']);
            }
            $workflow = $this->get_media_replacement_workflow_state();
            if (isset($workflow['do_theme_css_pending_commits'][$stream['file_path']])) {
                unset($workflow['do_theme_css_pending_commits'][$stream['file_path']]);
                $this->update_media_replacement_workflow_state($workflow);
            }
            $this->clear_media_replacement_theme_css_stream_state();
        }

        $summary = $this->get_media_replacement_theme_css_summary();
        $active = $this->get_media_replacement_theme_css_stream_state();
        $workflow = $this->get_media_replacement_workflow_state();
        $deferred = $workflow['do_theme_css_deferred_paths'];
        $pending_commits = $workflow['do_theme_css_pending_commits'];
        $has_more = '' !== $this->get_media_replacement_theme_css_next_file(array('pending'), $deferred) || ('apply' === $active['mode']);
        $known = (!isset($summary['statisticsAvailable']) || $summary['statisticsAvailable']) && !$deferred && !$pending_commits;
        $total = $known ? (int) $summary['total'] : null;
        if (!$known) {
            $message = __('Theme CSS replacement work was processed; its statistics are unavailable. See Error History.', 'ultracache');
        } elseif ($has_more) {
            /* translators: 1: applied Theme CSS replacement count; 2: total replacement count. */
            $message = sprintf(__('Theme CSS replacement apply is in progress: %1$d of %2$d replacements applied.', 'ultracache'), (int) $summary['applied'], $total);
        } else {
            /* translators: 1: total Theme CSS replacement count; 2: failed replacement count. */
            $message = sprintf(__('Theme CSS replacement apply completed for %1$d replacements. Failed: %2$d.', 'ultracache'), $total, (int) $summary['failed']);
        }
        if (!$has_more) {
            $this->clear_media_replacement_destructive_authorization('theme_css_apply');
        }
        $failed_path = $this->get_media_replacement_theme_css_next_file(array('failed'));
        foreach ($pending_commits as $path => $pending_commit) {
            $failures[] = array('file' => $path, 'message' => $pending_commit['message']);
        }
        if ('' !== $failed_path) {
            $failed_rows = $this->get_media_replacement_theme_css_file_rows($failed_path, array('failed'));
            $failures[] = array('message' => (string) ($failed_rows[0]['error_message'] ?? ''), 'file' => $failed_path);
            $message = (string) ($failed_rows[0]['error_message'] ?? '') . ' ' . $message;
        }
        $unfinished = '' !== $failed_path || $deferred || $pending_commits;
        if ('' === $failed_path && $failures) { $message = $failures[0]['message'] . ' ' . $message; }

        return array(
            'success' => !$unfinished,
            'statisticsAvailable' => $known,
            'message' => $message,
            'status' => $has_more ? 'theme_css_applying' : ($unfinished ? 'theme_css_incomplete' : 'theme_css_applied'),
            'hasMore' => $has_more,
            'batchProcessedThemeCssFiles' => $processed_files,
            'batchProcessedThemeCssRefs' => $known ? $applied_refs : null,
            'batchAppliedThemeCssRefs' => $known ? $applied_refs : null,
            'pendingProgressFiles' => count($pending_commits),
            'batchFailed' => $failed_files,
            'batchProgressFailures' => $progress_failures,
            'failures' => $failures,
            'themeCssRefs' => $total,
            'themeCssPendingRefs' => $known ? ((int) $summary['pending']) : null,
            'themeCssAppliedRefs' => $known ? ((int) $summary['applied']) : null,
            'themeCssVerifiedRefs' => $known ? ((int) $summary['verified']) : null,
            'themeCssFailedRefs' => $known ? ((int) $summary['failed']) : null,
            'themeCssFilesWithRefs' => $known ? ((int) $summary['files']) : null,
            'progressPercent' => $known ? ($total > 0 ? min(100, round(((int) $summary['applied'] / $total) * 100, 1)) : 100) : null,
            'nextStep' => $has_more ? __('Continue the current Theme CSS file from its saved byte offset.', 'ultracache')
                : ($unfinished ? __('Use Continue to retry unfinished Theme CSS work and reconcile its saved progress.', 'ultracache')
                    : __('Next step: Verify Theme CSS Replacements before Cleanup Preview.', 'ultracache')),
        );
    }

    private function initialize_media_replacement_theme_css_verify_state($path)
    {
        $read = $this->media_replacement_rollback_io($path, fn() => $this->get_media_replacement_theme_css_file_stat($path));
        if (!is_array($read['value'])) {
            return array('success' => false, 'message' => __('Theme CSS source could not be opened for verification:', 'ultracache') . ' ' . $path . ' ' . $read['cause']);
        }
        if (!$this->reset_media_replacement_theme_css_file_flags($path)) {
            global $wpdb;
            return array('success' => false, 'message' => __('Theme CSS verification progress could not be saved:', 'ultracache') . ' ' . $path . ' ' . $wpdb->last_error);
        }
        return array('success' => true, 'state' => $this->initialize_media_replacement_theme_css_read_state('verify',
            array('file_path' => $path, 'file_size' => $read['value']['size'], 'file_mtime' => $read['value']['mtime'])));
    }

    private function inspect_media_replacement_theme_css_verify_segment($path, $segment)
    {
        $rows = $this->get_media_replacement_theme_css_file_rows($path, array('applied', 'verify_failed'));
        $resources = array();
        foreach ($this->get_media_replacement_theme_css_units($segment) as $unit) {
            $reference = $this->normalize_media_replacement_reference_fragment_for_index($this->resolve_media_replacement_theme_css_url($path, $unit['url']));
            if ('' !== ($reference['match'] ?? '')) { $resources[$reference['match']] = true; }
        }
        foreach ($rows as $row) {
            $row_id = absint($row['id'] ?? 0);
            if ($row_id <= 0) {
                continue;
            }
            foreach (array('old', 'new') as $kind) {
                $flag = 'verify_' . $kind . '_found';
                if (!empty($row[$flag])) { continue; }
                // Quote style, query suffixes and image-set syntax do not
                // change which actual original/replacement resource is used.
                foreach ($this->get_media_replacement_theme_css_units((string) ($row[$kind . '_fragment'] ?? ''), true) as $expected) {
                    $reference = $this->normalize_media_replacement_reference_fragment_for_index($this->resolve_media_replacement_theme_css_url($path, $expected['url']));
                    if (isset($resources[$reference['match'] ?? ''])) {
                        if (!$this->mark_media_replacement_theme_css_ref_flag($row_id, $flag)) {
                            global $wpdb;
                            $message = __('CSS image observation could not be saved:', 'ultracache') . ' ' . $path . ' ' . $flag . ' ' . $wpdb->last_error;
                            $this->record_media_replacement_resource_failure('theme-css-verify', 'theme_css_verify_observation_failed',
                                array('id' => absint($row['item_id']), 'old_file_path' => $path), array('message' => $message));
                            // Keep the actual unresolved reference as a result,
                            // without cancelling independent observations.
                            if ('old' === $kind) {
                                $failure = __('Current CSS still uses a selected original image:', 'ultracache') . ' ' . $row['old_fragment'] . ' ' . $message;
                                if (false === $wpdb->update($this->get_media_replacement_file_refs_table_name(),
                                    array('status' => 'verify_failed', 'error_message' => $failure), array('id' => $row_id), array('%s', '%s'), array('%d'))) {
                                    throw new Ultra_Cache_Media_Replacement_Storage_Exception($failure . ' ' . $wpdb->last_error);
                                }
                            }
                        }
                        break;
                    }
                }
            }
        }
    }

    private function complete_media_replacement_theme_css_verify_file(array $state)
    {
        global $wpdb;
        $rows = $this->get_media_replacement_theme_css_file_rows($state['file_path'], array('applied', 'verify_failed'));
        $table = $this->get_media_replacement_file_refs_table_name();
        $verified = 0; $failed = 0;
        foreach ($rows as $row) {
            // A complete current-file read proves whether an original is still
            // used. An authored rule may legitimately no longer use either URL.
            $valid = empty($row['verify_old_found']) && 'verify_failed' !== $row['status'];
            $message = $valid ? null : ('verify_failed' === $row['status'] ? $row['error_message'] : __('Current CSS still uses a selected original image:', 'ultracache') . ' ' . $row['old_fragment']);
            if (false === $wpdb->update($table,
                array('status' => $valid ? 'verified' : 'verify_failed', 'checksum_after' => $state['checksum_after'], 'error_message' => $message, 'updated_at' => current_time('mysql', true)),
                array('id' => absint($row['id'])), array('%s', '%s', '%s', '%s'), array('%d'))) {
                return array('success' => false, 'message' => __('Theme CSS verification results could not be saved.', 'ultracache') . ' ' . $wpdb->last_error);
            }
            if ($valid) { $verified++; }
            else {
                $failed++;
                $this->record_media_replacement_resource_failure('theme-css-verify', 'theme_css_reference_verify_failed',
                    array('id' => absint($row['item_id']), 'old_file_path' => $state['file_path']), array('message' => $message));
            }
        }
        return array('success' => true, 'complete' => true, 'valid' => 0 === $failed, 'count' => count($rows), 'verifiedCount' => $verified, 'failedCount' => $failed);
    }

    /** A new explicit Verify reads current references, including earlier failures. */
    private function restart_media_replacement_theme_css_verification()
    {
        global $wpdb;
        if (false === $wpdb->query($wpdb->prepare('UPDATE %i SET status=%s WHERE status IN (%s,%s)',
            $this->get_media_replacement_file_refs_table_name(), 'applied', 'verified', 'verify_failed'))) {
            $message = __('Theme CSS verification work could not be queued.', 'ultracache') . ' ' . $wpdb->last_error;
            $this->record_media_replacement_resource_failure('theme-css-verify', 'theme_css_verify_queue_failed', array(), array('message' => $message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        $this->clear_media_replacement_theme_css_stream_state();
    }


    private function process_media_replacement_theme_css_verify_stream(array $state)
    {
        if (!$this->verify_media_replacement_theme_css_source_stat($state)) {
            return array('success' => false, 'message' => __('Theme CSS changed while verification was running.', 'ultracache'));
        }
        $read = $this->read_media_replacement_theme_css_stream_chunk($state['file_path'], $state['source_offset'], $this->get_media_replacement_theme_css_stream_chunk_size(), 'media_library_replacement_theme_css_verify_stream');
        if (!is_array($read)) {
            return array('success' => false, 'message' => __('Theme CSS file could not be read during verification.', 'ultracache'));
        }
        $chunk = (string) $read['data'];
        $eof = !empty($read['eof']);
        $state['checksum_after'] = $this->advance_media_replacement_theme_css_checksum($state['checksum_after'], $chunk);
        $state['source_offset'] += strlen($chunk);
        if ($eof && $state['source_offset'] > 0 && 0 === $state['source_offset'] % $this->get_media_replacement_theme_css_stream_chunk_size()) {
            $state['checksum_after'] = $this->advance_media_replacement_theme_css_checksum($state['checksum_after'], '');
        }
        $processed = $this->process_media_replacement_theme_css_lexical_chunk($state, $chunk, $eof);
        if (empty($processed['success'])) { return $processed; }
        $state = $this->update_media_replacement_theme_css_stream_state($state);
        if (!$eof) {
            return array('success' => true, 'complete' => false);
        }
        return $this->complete_media_replacement_theme_css_verify_file($state);
    }

    private function fail_media_replacement_theme_css_verify_file($path, $message)
    {
        global $wpdb;
        $message = $path . ': ' . $message;
        $count = 0;
        foreach ($this->get_media_replacement_theme_css_file_rows($path, array('applied')) as $row) {
            if (false === $wpdb->update($this->get_media_replacement_file_refs_table_name(),
                array('status' => 'verify_failed', 'error_message' => $message, 'updated_at' => current_time('mysql', true)),
                array('id' => absint($row['id'])), array('%s', '%s', '%s'), array('%d'))) {
                throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Theme CSS read failure could not be saved.', 'ultracache') . ' ' . $wpdb->last_error);
            }
            $count++;
        }
        $this->record_media_replacement_resource_failure('theme-css-verify', 'theme_css_file_verify_failed',
            array('old_file_path' => $path), array('message' => $message));
        $this->clear_media_replacement_theme_css_stream_state();
        return $count;
    }

    public function verify_media_library_replacement_theme_css_replacements($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array('success' => false, 'message' => __('Media Library replacement registry tables are not available.', 'ultracache'));
        }
        $args = is_array($args) ? $args : array();
        $limit = max(1, min(100, absint($args['limit'] ?? 50)));
        $processed_files = 0;
        $verified_refs = 0;
        $failed_refs = 0;

        $stream_steps = 0;
        while ($processed_files < $limit && $stream_steps++ < 4) {
            $stream = $this->get_media_replacement_theme_css_stream_state();
            if ('verify' !== $stream['mode']) {
                $path = $this->get_media_replacement_theme_css_next_file(array('applied'));
                if ('' === $path) {
                    break;
                }
                $operation = $this->media_replacement_rollback_io($path, fn() => $this->initialize_media_replacement_theme_css_verify_state($path));
                $initialized = is_array($operation['value']) ? $operation['value'] : array();
                if (empty($initialized['success'])) {
                    $failed_refs += $this->fail_media_replacement_theme_css_verify_file($path, (string) ($initialized['message'] ?? __('Theme CSS verification could not start.', 'ultracache')) . ' ' . $operation['cause']);
                    $processed_files++;
                    continue;
                }
                $stream = $initialized['state'];
            }
            $operation = $this->media_replacement_rollback_io($stream['file_path'], fn() => $this->process_media_replacement_theme_css_verify_stream($stream));
            $result = is_array($operation['value']) ? $operation['value'] : array();
            if (empty($result['success'])) {
                $failed_refs += $this->fail_media_replacement_theme_css_verify_file($stream['file_path'], (string) ($result['message'] ?? __('Theme CSS verification failed.', 'ultracache')) . ' ' . $operation['cause']);
                $processed_files++;
                continue;
            }
            if (empty($result['complete'])) {
                continue;
            }
            $verified_refs += (int) $result['verifiedCount'];
            $failed_refs += (int) $result['failedCount'];
            $processed_files++;
            $this->clear_media_replacement_theme_css_stream_state(false);
        }

        $summary = $this->get_media_replacement_theme_css_summary();
        $known = !isset($summary['statisticsAvailable']) || $summary['statisticsAvailable'];
        $remaining = (int) $summary['applied'];
        $active = $this->get_media_replacement_theme_css_stream_state();
        $has_more = '' !== $this->get_media_replacement_theme_css_next_file(array('applied')) || ('verify' === $active['mode']);
        $total = (int) $summary['total'];
        if (!$known) {
            $message = $has_more ? __('Theme CSS verification is continuing through the remaining files; totals are unavailable.', 'ultracache') : __('Theme CSS resource checks are complete; totals are unavailable.', 'ultracache');
        } elseif ($has_more) {
            /* translators: 1: verified Theme CSS replacement count; 2: replacement count still pending verification. */
            $message = sprintf(__('Theme CSS replacement verification is in progress: %1$d verified, %2$d still pending.', 'ultracache'), (int) $summary['verified'], $remaining);
        } else {
            /* translators: 1: verified Theme CSS replacement count; 2: failed verification count. */
            $message = sprintf(__('Theme CSS replacement verification complete. Verified: %1$d. Failed: %2$d.', 'ultracache'), (int) $summary['verified'], (int) $summary['verifyFailed']);
        }
        return array(
            'success' => true,
            'statisticsAvailable' => $known,
            'message' => $message,
            'status' => $has_more ? 'theme_css_verifying' : 'theme_css_verified',
            'hasMore' => $has_more,
            'batchProcessedThemeCssFiles' => $processed_files,
            'batchProcessedThemeCssRefs' => $verified_refs + $failed_refs,
            'batchVerifiedThemeCssRefs' => $verified_refs,
            'batchVerifyFailedThemeCssRefs' => $failed_refs,
            'themeCssRefs' => $known ? $total : null,
            'themeCssPendingRefs' => $known ? (int) $summary['pending'] : null,
            'themeCssAppliedRefs' => $known ? (int) $summary['applied'] : null,
            'themeCssVerifiedRefs' => $known ? (int) $summary['verified'] : null,
            'themeCssFailedRefs' => $known ? (int) $summary['failed'] : null,
            'themeCssVerifyFailedRefs' => $known ? (int) $summary['verifyFailed'] : null,
            'themeCssFilesWithRefs' => $known ? (int) $summary['files'] : null,
            'progressPercent' => $known ? ($total > 0 ? min(100, round(((int) $summary['verified'] / $total) * 100, 1)) : 100) : null,
            'nextStep' => $has_more ? __('Continue the current Theme CSS verification file from its saved byte offset.', 'ultracache') : __('Theme CSS replacements are verified. Next step: Cleanup Preview.', 'ultracache'),
        );
    }
}
