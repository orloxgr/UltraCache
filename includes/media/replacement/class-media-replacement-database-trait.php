<?php
/**
 * UltraCache Media Library replacement database reference indexing, matching, apply, verification, rollback, and preview.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Database_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom Media Library replacement registry tables with validated table identifiers.

    private function sanitize_media_replacement_db_identifier($identifier, $max_length = 191)
    {
        $identifier = preg_replace('/[^A-Za-z0-9_]/', '', (string) $identifier);
        $max_length = max(1, absint($max_length));
        return substr($identifier, 0, $max_length);
    }

    private function is_media_replacement_safe_identifier($identifier)
    {
        $identifier = (string) $identifier;
        return '' !== $identifier
            && $identifier === $this->sanitize_media_replacement_db_identifier($identifier, 191);
    }

    private function get_media_replacement_own_table_names()
    {
        return array_filter(array(
            $this->get_media_replacement_items_table_name(),
            $this->get_media_replacement_attachment_plans_table_name(),
            $this->get_media_replacement_refs_table_name(),
            $this->get_media_replacement_ref_index_table_name(),
            $this->get_media_replacement_file_refs_table_name(),
        ));
    }

    private function is_media_replacement_own_table_name($table_name)
    {
        $table_name = (string) $table_name;
        if ('' === $table_name) {
            return false;
        }

        return in_array($table_name, $this->get_media_replacement_own_table_names(), true);
    }

    private function is_media_replacement_ultracache_owned_database_table_name($table_name)
    {
        global $wpdb;

        $table_name = $this->sanitize_media_replacement_db_identifier((string) $table_name, 191);
        if ('' === $table_name || !($wpdb instanceof wpdb)) {
            return false;
        }

        if (function_exists('ultracache_is_allowed_custom_table_name') && ultracache_is_allowed_custom_table_name($table_name)) {
            return true;
        }

        $prefix = (string) $wpdb->prefix . 'ultracache_';
        return '' !== $prefix && 0 === strpos($table_name, $prefix);
    }

    private function is_media_replacement_ultracache_owned_option_name($option_name)
    {
        $option_name = (string) $option_name;
        return '' !== $option_name
            && (
                0 === strpos($option_name, 'ultracache_')
                || 0 === strpos($option_name, '_transient_ultracache_')
                || 0 === strpos($option_name, '_site_transient_ultracache_')
            );
    }

    private function get_media_replacement_database_ref_option_name(array $ref)
    {
        global $wpdb;

        if (!$this->is_media_replacement_options_database_ref($ref)) {
            return '';
        }

        $planned_option_name = substr((string) ($ref['row_identity'] ?? ''), 0, 191);
        if ('' !== $planned_option_name) {
            return $planned_option_name;
        }

        $table_name = isset($ref['table_name']) ? (string) $ref['table_name'] : '';
        $primary_value = isset($ref['primary_key_value']) ? absint($ref['primary_key_value']) : 0;
        if (!($wpdb instanceof wpdb) || (string) $wpdb->options !== $table_name || $primary_value <= 0) {
            return '';
        }

        return (string) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT option_name FROM %i WHERE option_id = %d LIMIT 1',
                $wpdb->options,
                $primary_value
            )
        );
    }

    private function is_media_replacement_options_database_ref(array $ref)
    {
        global $wpdb;

        $table_name = (string) ($ref['table_name'] ?? '');
        $row_identity = substr((string) ($ref['row_identity'] ?? ''), 0, 191);
        $has_option_shape = 'option_id' === (string) ($ref['primary_key_column'] ?? '')
            && 'option_value' === (string) ($ref['column_name'] ?? '')
            && absint($ref['primary_key_value'] ?? 0) > 0;

        if (!$has_option_shape) {
            return false;
        }

        /*
         * Persisted row_identity is written only for WordPress option rows during
         * reference discovery. Keep recognizing that plan even if switch_to_blog()
         * changes $wpdb->options before Apply/Verify/Rollback. Such rows still
         * require WordPress option lifecycle and runtime-cache handling.
         */
        return '' !== $row_identity
            || ($wpdb instanceof wpdb && (string) $wpdb->options === $table_name);
    }

    private function get_media_replacement_option_row_context(array $ref)
    {
        global $wpdb;
        if (!$this->is_media_replacement_options_database_ref($ref) || !($wpdb instanceof wpdb)) {
            return null;
        }
        $table_name = $this->sanitize_media_replacement_db_identifier((string) ($ref['table_name'] ?? ''), 191);
        if ((string) $wpdb->options !== $table_name) {
            return array('valid' => false, 'message' => __('The selected option belongs to a different WordPress blog context.', 'ultracache'));
        }

        // Resolve the actual option by its logical name. Its numeric ID can
        // change during an ordinary WordPress delete_option()/add_option().
        $source = $this->get_media_replacement_database_source($ref);
        if (empty($source['success'])) {
            return array('valid' => false, 'message' => (string) $source['message']);
        }
        if (empty($source['exists'])) {
            return array('valid' => false, 'message' => __('The selected WordPress option does not currently exist.', 'ultracache'));
        }
        return $source['optionContext'];
    }

    private function invalidate_media_replacement_option_runtime_cache($option_name)
    {
        $option_name = (string) $option_name;
        $warnings = array();
        if ('' === $option_name) {
            return $warnings;
        }

        foreach (array($option_name, 'alloptions', 'notoptions') as $key) {
            try { wp_cache_delete($key, 'options'); }
            catch (Throwable $error) {
                $warnings[] = array('code' => 'database_runtime_refresh_failed', 'message' => sprintf(
                    __('WordPress option cache entry %1$s could not be cleared: %2$s', 'ultracache'), $key, $error->getMessage()));
            }
        }
        return $warnings;
    }

    private function filter_media_replacement_option_value($option_name, $old_raw_value, $new_raw_value)
    {
        $option_name = (string) $option_name;
        $old_value = maybe_unserialize((string) $old_raw_value);
        $new_value = maybe_unserialize((string) $new_raw_value);

        if (is_object($old_value)) {
            $old_value = clone $old_value;
        }
        if (is_object($new_value)) {
            $new_value = clone $new_value;
        }

        $new_value = sanitize_option($option_name, $new_value);
        $new_value = apply_filters("pre_update_option_{$option_name}", $new_value, $old_value, $option_name);
        $new_value = apply_filters('pre_update_option', $new_value, $option_name, $old_value);
        $filtered_raw_value = maybe_serialize($new_value);

        return array(
            'old_value' => $old_value,
            'new_value' => $new_value,
            'raw_value' => (string) $filtered_raw_value,
        );
    }

    private function compare_and_swap_media_replacement_option_value(array $ref, $expected_value, $new_value)
    {
        global $wpdb;

        $context = $this->get_media_replacement_option_row_context($ref);
        if (!is_array($context) || empty($context['valid'])) {
            return array(
                'updated'  => false,
                'conflict' => false,
                'error'    => true,
                'message'  => is_array($context) && isset($context['message'])
                    ? (string) $context['message']
                    : __('The WordPress option row could not be resolved.', 'ultracache'),
            );
        }

        if (!hash_equals((string) $expected_value, (string) $context['option_value'])) {
            return array(
                'updated'  => false,
                'conflict' => true,
                'error'    => false,
                'message'  => __('The WordPress option value changed after it was read. The newer value was preserved.', 'ultracache'),
            );
        }

        /*
         * Match the native update_option() lifecycle: the generic pre-update
         * action runs immediately before the database mutation, while the
         * option-specific and generic updated actions are published only after
         * the actual write succeeds and runtime invalidation is attempted.
         */
        try {
            $lifecycle = $this->filter_media_replacement_option_value((string) $context['option_name'], (string) $expected_value, (string) $new_value);
            $new_value = $lifecycle['raw_value'];
            // Native filters can keep the current value. This is a no-op,
            // not a write conflict or permission failure.
            if ((string) $expected_value === $new_value) {
                return array('updated' => false, 'unchanged' => true, 'conflict' => false, 'error' => false,
                    'option_name' => (string) $context['option_name'], 'written_value' => $new_value,
                    'message' => __('WordPress option filters retained the current value; no update was made.', 'ultracache'));
            }
            do_action('update_option', (string) $context['option_name'], $lifecycle['old_value'], $lifecycle['new_value']);
        } catch (Throwable $error) {
            return array('updated' => false, 'conflict' => false, 'error' => true, 'message' => sprintf(
                __('WordPress option update failed for %1$s: %2$s', 'ultracache'), (string) $context['option_name'], $error->getMessage()));
        }

        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET option_value = %s WHERE option_id = %d AND option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
                $wpdb->options,
                (string) $new_value,
                (int) $context['option_id'],
                (string) $context['option_name'],
                (string) $expected_value
            )
        );

        if (false === $updated) {
            return array('updated' => false, 'conflict' => false, 'error' => true, 'message' => __('The WordPress option row could not be updated.', 'ultracache') . ' ' . (string) $wpdb->last_error);
        }
        if (0 === (int) $updated) {
            return array('updated' => false, 'conflict' => true, 'error' => false, 'message' => __('The WordPress option row changed before the atomic update. The newer value was preserved.', 'ultracache'));
        }

        return array(
            'updated'        => true,
            'conflict'       => false,
            'error'          => false,
            'option_write'   => true,
            'option_name'    => (string) $context['option_name'],
            'autoload'       => (string) $context['autoload'],
            'old_value'      => $lifecycle['old_value'],
            'new_value'      => $lifecycle['new_value'],
            'expected_value' => (string) $expected_value,
            'written_value'  => (string) $new_value,
            'message'        => '',
        );
    }

    private function finalize_media_replacement_option_write(array $write_result)
    {
        if (empty($write_result['option_write']) || empty($write_result['option_name'])) {
            return;
        }

        $option_name = (string) $write_result['option_name'];
        $old_value = $write_result['old_value'] ?? null;
        $new_value = $write_result['new_value'] ?? null;

        do_action("update_option_{$option_name}", $old_value, $new_value, $option_name);
        do_action('updated_option', $option_name, $old_value, $new_value);
    }

    private function is_media_replacement_internal_database_ref(array $ref)
    {
        $table_name = isset($ref['table_name']) ? (string) $ref['table_name'] : '';
        if ($this->is_media_replacement_ultracache_owned_database_table_name($table_name)) {
            return true;
        }

        return $this->is_media_replacement_ultracache_owned_option_name(
            $this->get_media_replacement_database_ref_option_name($ref)
        );
    }

    private function is_media_replacement_allowed_database_table_name($table_name)
    {
        global $wpdb;

        $table_name = $this->sanitize_media_replacement_db_identifier((string) $table_name, 191);
        if (
            '' === $table_name
            || !($wpdb instanceof wpdb)
            || $this->is_media_replacement_own_table_name($table_name)
            || $this->is_media_replacement_ultracache_owned_database_table_name($table_name)
        ) {
            return false;
        }

        $prefix = (string) $wpdb->prefix;
        if ('' !== $prefix && 0 === strpos($table_name, $prefix)) {
            return true;
        }

        /**
         * Allows developers to explicitly include additional tables in Media Library replacement DB scanning.
         *
         * The default scope remains the current WordPress install tables only ($wpdb->prefix).
         * Returning true here should be reserved for intentionally owned application tables in the same schema.
         *
         * @param bool   $allowed    Whether this non-prefixed table is allowed.
         * @param string $table_name Sanitized table name.
         * @param string $prefix     Current WordPress table prefix.
         */
        return (bool) apply_filters('ultracache_media_replacement_database_table_allowed', false, $table_name, $prefix);
    }

    private function is_media_replacement_reference_indexable_column_type($column_type)
    {
        $column_type = strtolower((string) $column_type);
        if ('' === $column_type) {
            return false;
        }

        return (bool) preg_match('/\b(char|varchar|text|tinytext|mediumtext|longtext|json)\b/', $column_type);
    }

    private function get_media_replacement_upload_path_fragment($relative_path)
    {
        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        if (empty($uploads['baseurl'])) {
            return '';
        }

        $base_path = wp_parse_url((string) $uploads['baseurl'], PHP_URL_PATH);
        $base_path = is_string($base_path) ? trim(str_replace('\\', '/', $base_path), '/') : '';
        $relative_path = ltrim(str_replace('\\', '/', (string) $relative_path), '/');

        if ('' === $base_path || '' === $relative_path) {
            return '';
        }

        return '/' . trim($base_path . '/' . $relative_path, '/');
    }

    private function get_media_replacement_reference_fragments(array $row)
    {
        $old_url      = isset($row['old_url']) ? esc_url_raw((string) $row['old_url']) : '';
        $new_url      = isset($row['new_url']) ? esc_url_raw((string) $row['new_url']) : '';
        $old_relative = isset($row['old_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['old_relative_path']), '/') : '';
        $new_relative = isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '';

        $fragments = array();
        if ('' !== $old_url && '' !== $new_url) {
            $fragments[] = array('old' => $old_url, 'new' => $new_url);
            $fragments[] = array('old' => str_replace('/', '\\/', $old_url), 'new' => str_replace('/', '\\/', $new_url));
        }

        if ('' !== $old_relative && '' !== $new_relative) {
            $fragments[] = array('old' => $old_relative, 'new' => $new_relative);
            $old_upload_path = $this->get_media_replacement_upload_path_fragment($old_relative);
            $new_upload_path = $this->get_media_replacement_upload_path_fragment($new_relative);
            if ('' !== $old_upload_path && '' !== $new_upload_path) {
                $fragments[] = array('old' => $old_upload_path, 'new' => $new_upload_path);
                $fragments[] = array('old' => str_replace('/', '\\/', $old_upload_path), 'new' => str_replace('/', '\\/', $new_upload_path));
            }
        }

        $unique = array();
        foreach ($fragments as $fragment) {
            $old = isset($fragment['old']) ? (string) $fragment['old'] : '';
            $new = isset($fragment['new']) ? (string) $fragment['new'] : '';
            if ('' === $old || '' === $new || $old === $new) {
                continue;
            }
            $unique[md5($old)] = array('old' => $old, 'new' => $new);
        }

        return array_values($unique);
    }

    private function is_media_replacement_json_like_value($value)
    {
        $value = trim((string) $value);
        if ('' === $value || !in_array(substr($value, 0, 1), array('{', '['), true)) {
            return false;
        }

        json_decode($value, true);
        return JSON_ERROR_NONE === json_last_error();
    }


    private function get_media_replacement_ref_index_default_state()
    {
        return array(
            'status'                => 'idle',
            'cursor_spec_index'     => 0,
            'cursor_offset'         => 0,
            'cursor_primary_value'  => '',
            'specs_hash'            => '',
            'total_specs'           => 0,
            'scanned_columns'       => 0,
            'scanned_rows'          => 0,
            'indexed_refs'          => 0,
            'serialized_refs'       => 0,
            'json_refs'             => 0,
            'current_table'         => '',
            'current_column'        => '',
            'current_pagination'    => '',
            'last_query_ms'         => 0,
            'last_batch_rows'       => 0,
            'last_batch_refs'       => 0,
            'created_at'            => '',
            'updated_at'            => '',
            'completed_at'          => '',
        );
    }

    private function normalize_media_replacement_ref_index_state($state)
    {
        $state = is_array($state) ? $state : array();
        $state = array_merge($this->get_media_replacement_ref_index_default_state(), $state);
        $state['status']               = in_array((string) $state['status'], array('idle', 'indexing', 'completed', 'failed'), true) ? (string) $state['status'] : 'idle';
        $state['cursor_spec_index']    = max(0, absint($state['cursor_spec_index']));
        $state['cursor_offset']        = max(0, absint($state['cursor_offset']));
        $state['cursor_primary_value'] = substr(sanitize_text_field((string) $state['cursor_primary_value']), 0, 191);
        $state['specs_hash']           = preg_match('/^[a-f0-9]{32}$/', (string) $state['specs_hash']) ? (string) $state['specs_hash'] : '';
        $state['total_specs']          = max(0, absint($state['total_specs']));
        $state['scanned_columns']      = max(0, (int) $state['scanned_columns']);
        $state['scanned_rows']         = max(0, (int) $state['scanned_rows']);
        $state['indexed_refs']         = max(0, (int) $state['indexed_refs']);
        $state['serialized_refs']      = max(0, (int) $state['serialized_refs']);
        $state['json_refs']            = max(0, (int) $state['json_refs']);
        $state['current_table']        = $this->sanitize_media_replacement_db_identifier((string) $state['current_table'], 191);
        $state['current_column']       = $this->sanitize_media_replacement_db_identifier((string) $state['current_column'], 64);
        $state['current_pagination']   = in_array((string) $state['current_pagination'], array('keyset', 'offset'), true) ? (string) $state['current_pagination'] : '';
        $state['last_query_ms']        = max(0, (int) $state['last_query_ms']);
        $state['last_batch_rows']      = max(0, (int) $state['last_batch_rows']);
        $state['last_batch_refs']      = max(0, (int) $state['last_batch_refs']);
        return $state;
    }

    private function get_media_replacement_ref_index_state()
    {
        return $this->normalize_media_replacement_ref_index_state($this->get_media_replacement_workflow_section('database_index_scan'));
    }

    private function update_media_replacement_ref_index_state(array $state)
    {
        $state = $this->normalize_media_replacement_ref_index_state($state);
        $this->update_media_replacement_workflow_section('database_index_scan', $state);
        return $state;
    }

    private function reset_media_replacement_ref_index_registry($unused_context = '')
    {
        global $wpdb;
        $refs_table      = $this->get_media_replacement_refs_table_name();
        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        if ('' === $refs_table || '' === $ref_index_table || !($wpdb instanceof wpdb)) {
            return false;
        }
        $refs_deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE status IN (%s, %s, %s)', $refs_table, 'pending', 'failed', 'verify_failed'));
        $index_deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i', $ref_index_table));
        return false !== $refs_deleted && false !== $index_deleted;
    }


    private function get_media_replacement_database_specs_hash(array $specs)
    {
        return md5((string) wp_json_encode(array_values($specs)));
    }

    private function save_media_replacement_database_reference_specs(array $specs)
    {
        $manifest = array(
            'initialized' => true,
            'specs_hash'  => $this->get_media_replacement_database_specs_hash($specs),
            'specs'       => array_values($specs),
            'created_at'  => current_time('mysql', true),
        );
        $this->update_media_replacement_workflow_section('database_reference_specs', $manifest);
        return $manifest;
    }

    private function get_saved_media_replacement_database_reference_specs()
    {
        $saved = $this->get_media_replacement_workflow_section('database_reference_specs');
        if (empty($saved['initialized'])) {
            return array();
        }
        $specs = isset($saved['specs']) && is_array($saved['specs']) ? array_values($saved['specs']) : array();
        $hash = isset($saved['specs_hash']) && preg_match('/^[a-f0-9]{32}$/', (string) $saved['specs_hash']) ? (string) $saved['specs_hash'] : '';
        if ('' === $hash || !hash_equals($hash, $this->get_media_replacement_database_specs_hash($specs))) {
            return array();
        }
        return array(
            'initialized' => true,
            'specs_hash'  => $hash,
            'specs'       => $specs,
        );
    }

    private function get_media_replacement_database_reference_specs()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return array();
        }

        $table_rows = $wpdb->get_results('SHOW FULL TABLES', ARRAY_N);
        if (!is_array($table_rows) || '' !== (string) $wpdb->last_error) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception('Database table discovery failed.');
        }

        $specs = array();
        foreach ($table_rows as $table_row) {
            $table_name = isset($table_row[0]) ? (string) $table_row[0] : '';
            $table_type = isset($table_row[1]) ? strtoupper((string) $table_row[1]) : 'BASE TABLE';
            if ('' === $table_name || 'BASE TABLE' !== $table_type || !$this->is_media_replacement_allowed_database_table_name($table_name)) {
                continue;
            }

            $columns = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table_name), ARRAY_A);
            if (!is_array($columns) || empty($columns) || '' !== (string) $wpdb->last_error) {
                throw new Ultra_Cache_Media_Replacement_Storage_Exception('Database column discovery failed.');
            }

            $primary_columns = array();
            foreach ($columns as $column) {
                if (!empty($column['Key']) && 'PRI' === strtoupper((string) $column['Key'])) {
                    $primary_columns[] = array(
                        'field' => isset($column['Field']) ? (string) $column['Field'] : '',
                        'type'  => isset($column['Type']) ? (string) $column['Type'] : '',
                    );
                }
            }

            $primary_column = '';
            $primary_type = '';
            if (1 === count($primary_columns)) {
                $primary_column = (string) ($primary_columns[0]['field'] ?? '');
                $primary_type = (string) ($primary_columns[0]['type'] ?? '');
            }
            $pagination = '' !== $primary_column && preg_match('/^(?:tinyint|smallint|mediumint|int|bigint)\b/i', $primary_type) ? 'keyset' : 'offset';

            foreach ($columns as $column) {
                $field = isset($column['Field']) ? (string) $column['Field'] : '';
                $type  = isset($column['Type']) ? (string) $column['Type'] : '';
                if ('' === $field || !$this->is_media_replacement_reference_indexable_column_type($type)) {
                    continue;
                }

                $specs[] = array(
                    'table'        => $table_name,
                    'primary'      => $primary_column,
                    'primary_type' => $primary_type,
                    'pagination'   => $pagination,
                    'column'       => $field,
                    'type'         => $type,
                );
            }
        }

        usort($specs, static function ($left, $right) {
            $left_key = (string) ($left['table'] ?? '') . "\0" . (string) ($left['column'] ?? '');
            $right_key = (string) ($right['table'] ?? '') . "\0" . (string) ($right['column'] ?? '');
            return strcmp($left_key, $right_key);
        });

        return $specs;
    }

    private function clean_media_replacement_reference_fragment($fragment)
    {
        $fragment = html_entity_decode((string) $fragment, ENT_QUOTES, get_bloginfo('charset') ? get_bloginfo('charset') : 'UTF-8');
        $fragment = trim($fragment);
        $fragment = preg_replace('/^url\((.*)$/i', '$1', $fragment);
        $fragment = trim((string) $fragment, " \t\n\r\0\x0B\"'()[]{}<>,;");
        $fragment = preg_replace('/[),.;]+$/', '', (string) $fragment);
        return trim((string) $fragment);
    }


    /** Only configured site/language/uploads origins can own replacement references. */
    private function media_replacement_reference_url_is_owned($url)
    {
        $authority = static function ($value) {
            if (0 === strpos((string) $value, '//')) { $value = (string) wp_parse_url(home_url('/'), PHP_URL_SCHEME) . ':' . $value; }
            $parts = wp_parse_url((string) $value);
            if (!is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) { return ''; }
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if (!in_array($scheme, array('http', 'https'), true)) { return ''; }
            $default = 'https' === $scheme ? 443 : 80;
            $port = (int) ($parts['port'] ?? $default);
            return strtolower(rtrim((string) $parts['host'], '.')) . '|' . ($port === $default ? 'default' : $port);
        };
        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        $origins = array(home_url('/'), site_url('/'), (string) ($uploads['baseurl'] ?? ''));
        $topology = function_exists('ultracache_get_public_site_topology') ? ultracache_get_public_site_topology() : array();
        foreach ((array) ($topology['multilingualPublicUrls'] ?? array()) as $key => $entry) {
            if (is_string($key) && preg_match('~^https?://~i', $key)) { $origins[] = $key; }
            $origins[] = is_array($entry) ? (string) ($entry['url'] ?? '') : (string) $entry;
        }
        $origins = (array) apply_filters('ultracache_media_replacement_reference_origins', $origins);
        $candidate = $authority($url);
        return '' !== $candidate && in_array($candidate, array_map($authority, $origins), true);
    }

    private function normalize_media_replacement_reference_fragment_for_index($fragment)
    {
        $raw = $this->clean_media_replacement_reference_fragment($fragment);
        if ('' === $raw) {
            return array('raw' => '', 'normalized' => '', 'match' => '', 'type' => '');
        }

        $normalized = $this->normalize_media_replacement_slash_escapes($raw);
        $normalized = html_entity_decode($normalized, ENT_QUOTES, get_bloginfo('charset') ? get_bloginfo('charset') : 'UTF-8');
        $normalized = trim($normalized);
        $reference_url = '';
        if (preg_match('~(?:https?:)?//[^\s"\'<>]+~i', $normalized, $url_match)) {
            $reference_url = (string) $url_match[0];
            if (!$this->media_replacement_reference_url_is_owned($reference_url)) {
                return array('raw' => '', 'normalized' => '', 'match' => '', 'type' => '');
            }
        }
        $normalized = preg_replace('/[?#].*$/', '', $normalized);
        $normalized = str_replace(chr(92), '/', (string) $normalized);
        $normalized = preg_replace('#(?<!:)//+#', '/', (string) $normalized);

        $type = 'relative_path';
        $path_for_match = $normalized;
        if ('' !== $reference_url) {
            $type = 'url';
            $parsed_path = wp_parse_url($reference_url, PHP_URL_PATH);
            $path_for_match = is_string($parsed_path) ? $parsed_path : $normalized;
        } elseif (0 === strpos($normalized, '/')) {
            $type = 'absolute_path';
            $path_for_match = $normalized;
        }

        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        $upload_base_path = '';
        if (!empty($uploads['baseurl'])) {
            $upload_base_path = wp_parse_url((string) $uploads['baseurl'], PHP_URL_PATH);
            $upload_base_path = is_string($upload_base_path) ? trim(str_replace(chr(92), '/', $upload_base_path), '/') : '';
        }

        $match = ltrim(str_replace(chr(92), '/', (string) $path_for_match), '/');
        if ('' !== $upload_base_path) {
            $needle = trim($upload_base_path, '/') . '/';
            $pos = strpos($match, $needle);
            if (false !== $pos && ('url' !== $type || 0 === $pos)) {
                $match = substr($match, $pos + strlen($needle));
                $type = 'uploads_relative_path';
            }
        }

        if ('' === $match) {
            $match = ltrim(str_replace(chr(92), '/', (string) $normalized), '/');
        }

        return array(
            'raw'        => $raw,
            'normalized' => $normalized,
            'match'      => $match,
            'type'       => $type,
        );
    }


    private function is_media_replacement_reference_token_delimiter($character)
    {
        if ('' === $character) {
            return true;
        }

        $ord = ord($character);
        return $ord <= 32
            || '"' === $character
            || "'" === $character
            || '<' === $character
            || '>' === $character;
    }

    private function extract_media_replacement_image_references_from_value($value)
    {
        $value = (string) $value;
        $value_length = strlen($value);
        if ($value_length < 4) {
            return array();
        }

        $references = array();
        $position = 0;

        while ($position < $value_length) {
            $dot_offset = strpos($value, '.', $position);
            if (false === $dot_offset || $dot_offset + 3 >= $value_length) {
                break;
            }

            $extension_length = 0;
            $extension_four = strtolower(substr($value, $dot_offset, 4));
            if ('.jpg' === $extension_four || '.png' === $extension_four) {
                $extension_length = 4;
            } elseif ($dot_offset + 4 < $value_length && '.jpeg' === strtolower(substr($value, $dot_offset, 5))) {
                $extension_length = 5;
            }

            if (0 === $extension_length) {
                $position = $dot_offset + 1;
                continue;
            }

            $fragment_end = $dot_offset + $extension_length;
            $cursor = $fragment_end;

            if ($cursor < $value_length && '?' === $value[$cursor]) {
                $cursor++;
                while ($cursor < $value_length
                    && '#' !== $value[$cursor]
                    && !$this->is_media_replacement_reference_token_delimiter($value[$cursor])) {
                    $cursor++;
                }
            }

            if ($cursor < $value_length && '#' === $value[$cursor]) {
                $cursor++;
                while ($cursor < $value_length
                    && !$this->is_media_replacement_reference_token_delimiter($value[$cursor])) {
                    $cursor++;
                }
            }

            $fragment_end = $cursor;

            $fragment_start = $dot_offset;
            while ($fragment_start > 0
                && !$this->is_media_replacement_reference_token_delimiter($value[$fragment_start - 1])) {
                $fragment_start--;
            }

            $fragment_length = $fragment_end - $fragment_start;
            if ($fragment_length <= 0) {
                $position = $dot_offset + $extension_length;
                continue;
            }

            $fragment = substr($value, $fragment_start, $fragment_length);
            $normalized = $this->normalize_media_replacement_reference_fragment_for_index($fragment);
            if (empty($normalized['raw']) || empty($normalized['match'])) {
                $position = $dot_offset + $extension_length;
                continue;
            }

            $raw = (string) $normalized['raw'];
            $data_offset = stripos($raw, 'data:');
            if (0 === $data_offset
                || (false !== $data_offset
                    && $data_offset > 0
                    && in_array($raw[$data_offset - 1], array('=', ':', '('), true))) {
                $position = $dot_offset + $extension_length;
                continue;
            }

            $match = (string) $normalized['match'];
            $match_length = strlen($match);
            if ($match_length < 4) {
                $position = $dot_offset + $extension_length;
                continue;
            }

            $match_suffix_four = strtolower(substr($match, -4));
            $match_has_image_extension = '.jpg' === $match_suffix_four || '.png' === $match_suffix_four;
            if (!$match_has_image_extension && $match_length >= 5) {
                $match_has_image_extension = '.jpeg' === strtolower(substr($match, -5));
            }
            if (!$match_has_image_extension) {
                $position = $dot_offset + $extension_length;
                continue;
            }

            $key = md5($match . '|' . $raw);
            $references[$key] = $normalized;
            $position = $dot_offset + $extension_length;
        }

        return array_values($references);
    }

    private function insert_media_replacement_ref_index_row(array $spec, $primary_key_value, array $reference, $stored_value, $row_identity = '')
    {
        global $wpdb;

        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        if ('' === $ref_index_table || !($wpdb instanceof wpdb)) {
            return false;
        }

        $table_name = isset($spec['table']) ? (string) $spec['table'] : '';
        $primary    = isset($spec['primary']) ? (string) $spec['primary'] : '';
        $column     = isset($spec['column']) ? (string) $spec['column'] : '';

        $table_name = $this->sanitize_media_replacement_db_identifier($table_name, 191);
        $primary    = $this->sanitize_media_replacement_db_identifier($primary, 64);
        $column     = $this->sanitize_media_replacement_db_identifier($column, 64);
        $primary_key_value = substr(sanitize_text_field((string) $primary_key_value), 0, 191);
        $row_identity = substr((string) $row_identity, 0, 191);

        $raw        = isset($reference['raw']) ? (string) $reference['raw'] : '';
        $normalized = isset($reference['normalized']) ? (string) $reference['normalized'] : '';
        $match      = isset($reference['match']) ? (string) $reference['match'] : '';
        $type       = isset($reference['type']) ? sanitize_key((string) $reference['type']) : 'relative_path';
        $type       = in_array($type, array('url', 'absolute_path', 'relative_path', 'uploads_relative_path'), true) ? $type : 'relative_path';

        if ('' === $table_name || '' === $column || '' === $raw || '' === $normalized || '' === $match || !$this->is_media_replacement_allowed_database_table_name($table_name)) {
            return false;
        }

        if ('' === $primary_key_value) {
            $primary_key_value = substr(md5((string) $stored_value), 0, 32);
        }

        $now = current_time('mysql', true);
        $url_path_hash = md5($match);
        $ref_hash = md5($table_name . '|' . $primary . '|' . $primary_key_value . '|' . $row_identity . '|' . $column . '|' . $url_path_hash . '|' . md5($raw));
        $serialized = function_exists('is_serialized') && is_serialized((string) $stored_value) ? 1 : 0;
        $json_detected = $this->is_media_replacement_json_like_value($stored_value) ? 1 : 0;

        /*
         * The scan cursor may be replayed after a terminated HTTP request. INSERT IGNORE
         * preserves any already matched row and reports 1 only for a genuinely new index row.
         */
        $inserted = $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (job_id, ref_hash, table_name, primary_key_column, primary_key_value, row_identity, column_name, reference_type, raw_fragment, normalized_fragment, url_path_hash, serialized, json_detected, matched_item_id, status, error_message, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %d, %d, %s, NULL, %s, %s)',
                $ref_index_table,
                '',
                $ref_hash,
                $table_name,
                $primary,
                $primary_key_value,
                $row_identity,
                $column,
                $type,
                $raw,
                $normalized,
                $url_path_hash,
                $serialized,
                $json_detected,
                0,
                'indexed',
                $now,
                $now
            )
        );

        return false === $inserted ? false : (int) $inserted;
    }

    private function get_media_replacement_database_reference_window_limit(array $spec, $remaining)
    {
        $type = strtolower((string) ($spec['type'] ?? ''));
        $remaining = max(1, min(1000, absint($remaining)));

        if (false !== strpos($type, 'longtext')) {
            return min(100, $remaining);
        }
        if (false !== strpos($type, 'mediumtext') || false !== strpos($type, 'json')) {
            return min(200, $remaining);
        }
        if (false !== strpos($type, 'text')) {
            return min(500, $remaining);
        }

        return min(1000, $remaining);
    }


    private function get_media_replacement_database_reference_candidate_rows(array $spec, $limit, $offset, $cursor_primary_value = '')
    {
        global $wpdb;

        $table = isset($spec['table']) ? (string) $spec['table'] : '';
        $column = isset($spec['column']) ? (string) $spec['column'] : '';
        $primary = isset($spec['primary']) ? (string) $spec['primary'] : '';
        $pagination = isset($spec['pagination']) ? sanitize_key((string) $spec['pagination']) : 'offset';
        $limit = max(1, min(1000, absint($limit)));
        $offset = max(0, absint($offset));
        $cursor_primary_value = substr(sanitize_text_field((string) $cursor_primary_value), 0, 191);

        if (
            !($wpdb instanceof wpdb)
            || !$this->is_media_replacement_allowed_database_table_name($table)
            || !$this->is_media_replacement_safe_identifier($column)
            || ('' !== $primary && !$this->is_media_replacement_safe_identifier($primary))
        ) {
            return array(
                'success' => false,
                'rows' => array(),
                'scanPrimaryValues' => array(),
                'scannedRows' => 0,
                'nextPrimary' => $cursor_primary_value,
                'nextOffset' => $offset,
                'exhausted' => true,
                'queryMs' => 0,
                'pagination' => $pagination,
            );
        }

        $is_attachment_meta_value = (string) $wpdb->postmeta === $table && 'meta_value' === $column;
        $is_options_value = (string) $wpdb->options === $table && 'option_value' === $column && 'option_id' === $primary;
        $use_keyset = 'keyset' === $pagination && '' !== $primary;
        $ultracache_option_like = $wpdb->esc_like('ultracache_') . '%';
        $ultracache_transient_like = $wpdb->esc_like('_transient_ultracache_') . '%';
        $ultracache_site_transient_like = $wpdb->esc_like('_site_transient_ultracache_') . '%';
        $jpg_like = '%' . $wpdb->esc_like('.jpg') . '%';
        $jpeg_like = '%' . $wpdb->esc_like('.jpeg') . '%';
        $png_like = '%' . $wpdb->esc_like('.png') . '%';
        $query_started = microtime(true);

        if ($use_keyset) {
            /*
             * Resolve one bounded physical primary-key window first. The image
             * predicate is then evaluated only inside that window, so a sparse
             * column can never make MariaDB scan an unbounded tail of the table.
             */
            if ($is_options_value) {
                if ('' !== $cursor_primary_value) {
                    $primary_rows = $wpdb->get_col(
                        $wpdb->prepare(
                            'SELECT %i FROM %i WHERE %i > %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY %i ASC LIMIT %d',
                            $primary,
                            $table,
                            $primary,
                            $cursor_primary_value,
                            $ultracache_option_like,
                            $ultracache_transient_like,
                            $ultracache_site_transient_like,
                            $primary,
                            $limit
                        )
                    );
                } else {
                    $primary_rows = $wpdb->get_col(
                        $wpdb->prepare(
                            'SELECT %i FROM %i WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY %i ASC LIMIT %d',
                            $primary,
                            $table,
                            $ultracache_option_like,
                            $ultracache_transient_like,
                            $ultracache_site_transient_like,
                            $primary,
                            $limit
                        )
                    );
                }
            } elseif ($is_attachment_meta_value) {
                if ('' !== $cursor_primary_value) {
                    $primary_rows = $wpdb->get_col(
                        $wpdb->prepare(
                            'SELECT %i FROM %i WHERE %i > %s AND meta_key NOT IN (%s, %s, %s) ORDER BY %i ASC LIMIT %d',
                            $primary,
                            $table,
                            $primary,
                            $cursor_primary_value,
                            '_wp_attached_file',
                            '_wp_attachment_metadata',
                            '_wp_attachment_backup_sizes',
                            $primary,
                            $limit
                        )
                    );
                } else {
                    $primary_rows = $wpdb->get_col(
                        $wpdb->prepare(
                            'SELECT %i FROM %i WHERE meta_key NOT IN (%s, %s, %s) ORDER BY %i ASC LIMIT %d',
                            $primary,
                            $table,
                            '_wp_attached_file',
                            '_wp_attachment_metadata',
                            '_wp_attachment_backup_sizes',
                            $primary,
                            $limit
                        )
                    );
                }
            } else {
                if ('' !== $cursor_primary_value) {
                    $primary_rows = $wpdb->get_col(
                        $wpdb->prepare(
                            'SELECT %i FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d',
                            $primary,
                            $table,
                            $primary,
                            $cursor_primary_value,
                            $primary,
                            $limit
                        )
                    );
                } else {
                    $primary_rows = $wpdb->get_col(
                        $wpdb->prepare(
                            'SELECT %i FROM %i ORDER BY %i ASC LIMIT %d',
                            $primary,
                            $table,
                            $primary,
                            $limit
                        )
                    );
                }
            }

            if (!is_array($primary_rows)) {
                return array(
                    'success' => false,
                    'rows' => array(),
                    'scanPrimaryValues' => array(),
                    'scannedRows' => 0,
                    'nextPrimary' => $cursor_primary_value,
                    'nextOffset' => $offset,
                    'exhausted' => false,
                    'queryMs' => max(0, (int) round((microtime(true) - $query_started) * 1000)),
                    'pagination' => 'keyset',
                );
            }

            $primary_rows = array_values(array_map('strval', $primary_rows));
            $scanned_rows = count($primary_rows);
            if (0 === $scanned_rows) {
                return array(
                    'success' => true,
                    'rows' => array(),
                    'scanPrimaryValues' => array(),
                    'scannedRows' => 0,
                    'nextPrimary' => $cursor_primary_value,
                    'nextOffset' => 0,
                    'exhausted' => true,
                    'queryMs' => max(0, (int) round((microtime(true) - $query_started) * 1000)),
                    'pagination' => 'keyset',
                );
            }

            $window_end = (string) end($primary_rows);
            if ($is_options_value) {
                if ('' !== $cursor_primary_value) {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT %i AS primary_value, %i AS scanned_value, option_name AS row_identity FROM %i WHERE %i > %s AND %i <= %s AND (%i LIKE %s OR %i LIKE %s OR %i LIKE %s) AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY %i ASC',
                            $primary,
                            $column,
                            $table,
                            $primary,
                            $cursor_primary_value,
                            $primary,
                            $window_end,
                            $column,
                            $jpg_like,
                            $column,
                            $jpeg_like,
                            $column,
                            $png_like,
                            $ultracache_option_like,
                            $ultracache_transient_like,
                            $ultracache_site_transient_like,
                            $primary
                        ),
                        ARRAY_A
                    );
                } else {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT %i AS primary_value, %i AS scanned_value, option_name AS row_identity FROM %i WHERE %i <= %s AND (%i LIKE %s OR %i LIKE %s OR %i LIKE %s) AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY %i ASC',
                            $primary,
                            $column,
                            $table,
                            $primary,
                            $window_end,
                            $column,
                            $jpg_like,
                            $column,
                            $jpeg_like,
                            $column,
                            $png_like,
                            $ultracache_option_like,
                            $ultracache_transient_like,
                            $ultracache_site_transient_like,
                            $primary
                        ),
                        ARRAY_A
                    );
                }
            } elseif ($is_attachment_meta_value) {
                if ('' !== $cursor_primary_value) {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT %i AS primary_value, %i AS scanned_value FROM %i WHERE %i > %s AND %i <= %s AND (%i LIKE %s OR %i LIKE %s OR %i LIKE %s) AND meta_key NOT IN (%s, %s, %s) ORDER BY %i ASC',
                            $primary,
                            $column,
                            $table,
                            $primary,
                            $cursor_primary_value,
                            $primary,
                            $window_end,
                            $column,
                            $jpg_like,
                            $column,
                            $jpeg_like,
                            $column,
                            $png_like,
                            '_wp_attached_file',
                            '_wp_attachment_metadata',
                            '_wp_attachment_backup_sizes',
                            $primary
                        ),
                        ARRAY_A
                    );
                } else {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT %i AS primary_value, %i AS scanned_value FROM %i WHERE %i <= %s AND (%i LIKE %s OR %i LIKE %s OR %i LIKE %s) AND meta_key NOT IN (%s, %s, %s) ORDER BY %i ASC',
                            $primary,
                            $column,
                            $table,
                            $primary,
                            $window_end,
                            $column,
                            $jpg_like,
                            $column,
                            $jpeg_like,
                            $column,
                            $png_like,
                            '_wp_attached_file',
                            '_wp_attachment_metadata',
                            '_wp_attachment_backup_sizes',
                            $primary
                        ),
                        ARRAY_A
                    );
                }
            } else {
                if ('' !== $cursor_primary_value) {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT %i AS primary_value, %i AS scanned_value FROM %i WHERE %i > %s AND %i <= %s AND (%i LIKE %s OR %i LIKE %s OR %i LIKE %s) ORDER BY %i ASC',
                            $primary,
                            $column,
                            $table,
                            $primary,
                            $cursor_primary_value,
                            $primary,
                            $window_end,
                            $column,
                            $jpg_like,
                            $column,
                            $jpeg_like,
                            $column,
                            $png_like,
                            $primary
                        ),
                        ARRAY_A
                    );
                } else {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT %i AS primary_value, %i AS scanned_value FROM %i WHERE %i <= %s AND (%i LIKE %s OR %i LIKE %s OR %i LIKE %s) ORDER BY %i ASC',
                            $primary,
                            $column,
                            $table,
                            $primary,
                            $window_end,
                            $column,
                            $jpg_like,
                            $column,
                            $jpeg_like,
                            $column,
                            $png_like,
                            $primary
                        ),
                        ARRAY_A
                    );
                }
            }

            return array(
                'success' => is_array($rows),
                'rows' => is_array($rows) ? $rows : array(),
                'scanPrimaryValues' => $primary_rows,
                'scannedRows' => $scanned_rows,
                'nextPrimary' => $window_end,
                'nextOffset' => 0,
                'exhausted' => $scanned_rows < $limit,
                'queryMs' => max(0, (int) round((microtime(true) - $query_started) * 1000)),
                'pagination' => 'keyset',
            );
        }

        /*
         * Unsupported table shapes retain bounded OFFSET traversal. These rows
         * are read directly because there is no stable single integer key from
         * which to construct a bounded range predicate.
         */
        if ('' !== $primary && $is_options_value) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS primary_value, %i AS scanned_value, option_name AS row_identity FROM %i WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY %i ASC LIMIT %d OFFSET %d',
                    $primary,
                    $column,
                    $table,
                    $ultracache_option_like,
                    $ultracache_transient_like,
                    $ultracache_site_transient_like,
                    $primary,
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        } elseif ('' !== $primary && $is_attachment_meta_value) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS primary_value, %i AS scanned_value FROM %i WHERE meta_key NOT IN (%s, %s, %s) ORDER BY %i ASC LIMIT %d OFFSET %d',
                    $primary,
                    $column,
                    $table,
                    '_wp_attached_file',
                    '_wp_attachment_metadata',
                    '_wp_attachment_backup_sizes',
                    $primary,
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        } elseif ('' !== $primary) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS primary_value, %i AS scanned_value FROM %i ORDER BY %i ASC LIMIT %d OFFSET %d',
                    $primary,
                    $column,
                    $table,
                    $primary,
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS scanned_value FROM %i LIMIT %d OFFSET %d',
                    $column,
                    $table,
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        }

        $query_success = is_array($rows);
        $rows = $query_success ? $rows : array();
        return array(
            'success' => $query_success,
            'rows' => $rows,
            'scanPrimaryValues' => array(),
            'scannedRows' => count($rows),
            'nextPrimary' => $cursor_primary_value,
            'nextOffset' => $offset + count($rows),
            'exhausted' => count($rows) < $limit,
            'queryMs' => max(0, (int) round((microtime(true) - $query_started) * 1000)),
            'pagination' => 'offset',
        );
    }


    private function get_media_replacement_ref_index_summary()
    {
        global $wpdb;

        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        if ('' === $ref_index_table || !($wpdb instanceof wpdb)) {
            return array('total' => 0, 'serialized' => 0, 'json' => 0, 'matched' => 0, 'tables' => 0);
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS total_refs, SUM(serialized) AS serialized_refs, SUM(json_detected) AS json_refs, SUM(CASE WHEN matched_item_id > 0 THEN 1 ELSE 0 END) AS matched_refs FROM %i WHERE status <> %s',
                $ref_index_table,
                'excluded'
            ),
            ARRAY_A
        );

        $table_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(DISTINCT table_name) FROM %i WHERE status <> %s',
                $ref_index_table,
                'excluded'
            )
        );

        return array(
            'total'      => is_array($row) && isset($row['total_refs']) ? max(0, (int) $row['total_refs']) : 0,
            'serialized' => is_array($row) && isset($row['serialized_refs']) ? max(0, (int) $row['serialized_refs']) : 0,
            'json'       => is_array($row) && isset($row['json_refs']) ? max(0, (int) $row['json_refs']) : 0,
            'matched'    => is_array($row) && isset($row['matched_refs']) ? max(0, (int) $row['matched_refs']) : 0,
            'tables'     => max(0, $table_count),
        );
    }


    public function scan_media_library_replacement_database_references($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }

        $args = is_array($args) ? $args : array();

        $limit = isset($args['limit']) ? absint($args['limit']) : 250;
        $limit = max(25, min(1000, $limit));

        $state = $this->get_media_replacement_ref_index_state();
        $start_new = 'idle' === $state['status'] || !empty($args['reset']) || !empty($args['start']);
        if ($start_new) {
            $specs = $this->get_media_replacement_database_reference_specs();
            $manifest = $this->save_media_replacement_database_reference_specs($specs);
            $specs_hash = isset($manifest['specs_hash']) ? (string) $manifest['specs_hash'] : '';
            $this->reset_media_replacement_ref_index_registry();
            $state = $this->update_media_replacement_ref_index_state(array(
                'status'               => 'indexing',
                'cursor_spec_index'    => 0,
                'cursor_offset'        => 0,
                'cursor_primary_value' => '',
                'specs_hash'           => $specs_hash,
                'total_specs'          => count($specs),
                'scanned_columns'      => 0,
                'scanned_rows'         => 0,
                'indexed_refs'         => 0,
                'serialized_refs'      => 0,
                'json_refs'            => 0,
                'created_at'           => current_time('mysql', true),
                'updated_at'           => current_time('mysql', true),
                'completed_at'         => '',
            ));
        } else {
            $manifest = $this->get_saved_media_replacement_database_reference_specs();
            if (empty($manifest['initialized'])) {
                return array(
                    'success' => false,
                    'blocked' => true,
                    'status'  => 'database_scan_manifest_missing',
                    'message' => __('The persisted database scan manifest is missing or invalid. Restart Prepare to rebuild it.', 'ultracache'),
                    'hasMore' => false,
                );
            }
            $specs = isset($manifest['specs']) && is_array($manifest['specs']) ? $manifest['specs'] : array();
            $specs_hash = isset($manifest['specs_hash']) ? (string) $manifest['specs_hash'] : '';
        }

        $total_specs = count($specs);
        if ((int) $state['total_specs'] !== $total_specs || '' === $state['specs_hash'] || !hash_equals((string) $state['specs_hash'], (string) $specs_hash)) {
            return array(
                'success' => false,
                'blocked' => true,
                'status'  => 'database_scan_spec_changed',
                'message' => __('The persisted database scan specification changed. Restart Prepare to create a consistent plan.', 'ultracache'),
                'hasMore' => false,
            );
        }
        if ('completed' === $state['status']) {
            $summary = $this->get_media_replacement_ref_index_summary();
            return array(
                'success' => true,
                /* translators: %d: indexed database reference count. */
                'message' => sprintf(__('Database reference index is already complete with %d indexed JPG/PNG references.', 'ultracache'), (int) $summary['total']),
                'status' => 'ref_indexed',
                'hasMore' => false,
                'batchScannedRows' => 0,
                'batchIndexedRefs' => 0,
                'refsScanned' => $total_specs,
                'remainingRefsScan' => 0,
                'totalReferenceColumns' => $total_specs,
                'referencesFound' => (int) $summary['total'],
                'serializedRefs' => (int) $summary['serialized'],
                'jsonRefs' => (int) $summary['json'],
                'databaseReferenceIndexReady' => true,
            );
        }

        if (empty($specs)) {
            $state['status'] = 'completed';
            $state['completed_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_ref_index_state($state);
            return array(
                'success' => true,
                'message' => __('Database reference index found no text-like WordPress table columns to scan.', 'ultracache'),
                'status' => 'ref_indexed',
                'hasMore' => false,
                'referencesFound' => 0,
                'serializedRefs' => 0,
                'jsonRefs' => 0,
                'refsScanned' => 0,
                'remainingRefsScan' => 0,
                'totalReferenceColumns' => 0,
                'databaseReferenceIndexReady' => true,
            );
        }

        $remaining = $limit;
        $batch_rows = 0;
        $batch_refs = 0;
        $batch_serialized = 0;
        $batch_json = 0;
        $batch_columns_completed = 0;
        $batch_query_ms = 0;
        $iterations = 0;
        $last_pagination = 'offset';
        $current_table = '';
        $current_column = '';

        while ($remaining > 0 && $state['cursor_spec_index'] < $total_specs && $iterations < 25) {
            $spec = isset($specs[$state['cursor_spec_index']]) ? $specs[$state['cursor_spec_index']] : null;
            if (!is_array($spec)) {
                $state['cursor_spec_index']++;
                $state['cursor_offset'] = 0;
                $state['cursor_primary_value'] = '';
                $iterations++;
                continue;
            }

            $pagination = isset($spec['pagination']) && 'keyset' === (string) $spec['pagination'] ? 'keyset' : 'offset';
            $last_pagination = $pagination;
            $current_table = $this->sanitize_media_replacement_db_identifier((string) ($spec['table'] ?? ''), 191);
            $current_column = $this->sanitize_media_replacement_db_identifier((string) ($spec['column'] ?? ''), 64);
            $query_limit = $this->get_media_replacement_database_reference_window_limit($spec, $remaining);
            $page = $this->get_media_replacement_database_reference_candidate_rows(
                $spec,
                $query_limit,
                $state['cursor_offset'],
                $state['cursor_primary_value']
            );

            if (empty($page['success'])) {
                return array(
                    'success' => false,
                    'blocked' => true,
                    'status' => 'database_scan_query_failed',
                    'message' => sprintf(
                        /* translators: 1: database table, 2: database column. */
                        __('The bounded database reference query failed for %1$s.%2$s. Restart Prepare after correcting the database error.', 'ultracache'),
                        $current_table,
                        $current_column
                    ),
                        'hasMore' => false,
                );
            }

            $batch_query_ms += max(0, (int) ($page['queryMs'] ?? 0));
            $rows = isset($page['rows']) && is_array($page['rows']) ? $page['rows'] : array();
            $processed_candidates = 0;
            $last_processed_primary = '';

            foreach ($rows as $db_row) {
                $stored_value = isset($db_row['scanned_value']) ? (string) $db_row['scanned_value'] : '';
                $primary_value = isset($db_row['primary_value']) ? (string) $db_row['primary_value'] : '';
                if ('' === $primary_value) {
                    $primary_value = 'offset-' . (string) ($state['cursor_offset'] + $processed_candidates);
                } elseif ('keyset' === $pagination) {
                    $last_processed_primary = $primary_value;
                }

                if ('' !== $stored_value && preg_match('/\.(?:jpe?g|png)/i', $stored_value)) {
                    $references = $this->extract_media_replacement_image_references_from_value($stored_value);
                    $row_serialized = function_exists('is_serialized') && is_serialized($stored_value);
                    $row_json = $this->is_media_replacement_json_like_value($stored_value);
                    foreach ($references as $reference) {
                        $inserted = $this->insert_media_replacement_ref_index_row(
                                        $spec,
                            $primary_value,
                            $reference,
                            $stored_value,
                            isset($db_row['row_identity']) ? (string) $db_row['row_identity'] : ''
                        );
                        if (false === $inserted) {
                            return array(
                                'success' => false,
                                'blocked' => true,
                                'status' => 'database_reference_index_write_failed',
                                'message' => __('A database reference could not be persisted in the replacement index. Restart Prepare after correcting the database error.', 'ultracache'),
                                                'hasMore' => false,
                            );
                        }
                        if ($inserted > 0) {
                            $batch_refs++;
                            if ($row_serialized) {
                                $batch_serialized++;
                            }
                            if ($row_json) {
                                $batch_json++;
                            }
                        }
                    }
                }

                $processed_candidates++;
            }

            $candidate_count = count($rows);
            $all_candidates_processed = $processed_candidates >= $candidate_count;
            $advanced_rows = 0;

            if ('keyset' === $pagination) {
                $scan_primary_values = isset($page['scanPrimaryValues']) && is_array($page['scanPrimaryValues'])
                    ? array_values(array_map('strval', $page['scanPrimaryValues']))
                    : array();

                if ($all_candidates_processed) {
                    $state['cursor_primary_value'] = (string) ($page['nextPrimary'] ?? $state['cursor_primary_value']);
                    $advanced_rows = max(0, (int) ($page['scannedRows'] ?? count($scan_primary_values)));
                } elseif ('' !== $last_processed_primary) {
                    $state['cursor_primary_value'] = $last_processed_primary;
                    $position = array_search($last_processed_primary, $scan_primary_values, true);
                    $advanced_rows = false === $position ? 1 : ((int) $position + 1);
                }
            } else {
                $advanced_rows = $processed_candidates;
                $state['cursor_offset'] += $advanced_rows;
            }

            $advanced_rows = min($remaining, max(0, $advanced_rows));
            $batch_rows += $advanced_rows;
            $state['scanned_rows'] += $advanced_rows;
            $remaining -= $advanced_rows;

            if (!$all_candidates_processed) {
                break;
            }

            if (!empty($page['exhausted'])) {
                $state['cursor_spec_index']++;
                $state['cursor_offset'] = 0;
                $state['cursor_primary_value'] = '';
                $state['scanned_columns']++;
                $batch_columns_completed++;
            } elseif (0 === $advanced_rows) {
                return array(
                    'success' => false,
                    'blocked' => true,
                    'status' => 'database_scan_no_progress',
                    'message' => sprintf(
                        /* translators: 1: database table, 2: database column. */
                        __('The bounded database reference cursor made no progress for %1$s.%2$s. Restart Prepare after checking the table key.', 'ultracache'),
                        $current_table,
                        $current_column
                    ),
                        'hasMore' => false,
                );
            }

            $iterations++;
        }

        $state['indexed_refs'] += $batch_refs;
        $state['serialized_refs'] += $batch_serialized;
        $state['json_refs'] += $batch_json;
        $state['current_table'] = $current_table;
        $state['current_column'] = $current_column;
        $state['current_pagination'] = $last_pagination;
        $state['last_query_ms'] = $batch_query_ms;
        $state['last_batch_rows'] = $batch_rows;
        $state['last_batch_refs'] = $batch_refs;
        $has_more = $state['cursor_spec_index'] < $total_specs;
        if (!$has_more) {
            $live_specs = $this->get_media_replacement_database_reference_specs();
            $live_hash = $this->get_media_replacement_database_specs_hash($live_specs);
            if (!hash_equals((string) $state['specs_hash'], $live_hash)) {
                $state['status'] = 'failed';
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_ref_index_state($state);
                return array(
                    'success' => false,
                    'blocked' => true,
                    'status' => 'database_scan_schema_changed',
                    'message' => __('The database schema changed while the reference index was running. Restart Prepare to rebuild a consistent plan.', 'ultracache'),
                        'hasMore' => false,
                );
            }
            $state['status'] = 'completed';
            $state['completed_at'] = current_time('mysql', true);
            $state['cursor_spec_index'] = $total_specs;
            $state['cursor_offset'] = 0;
            $state['cursor_primary_value'] = '';
            $state['current_table'] = '';
            $state['current_column'] = '';
            $state['current_pagination'] = '';
        } else {
            $state['status'] = 'indexing';
        }
        $state['updated_at'] = current_time('mysql', true);
        $state = $this->update_media_replacement_ref_index_state($state);

        if ($has_more) {
            $completed_tables = array();
            foreach (array_slice($specs, 0, min($state['cursor_spec_index'], $total_specs)) as $completed_spec) {
                if (!empty($completed_spec['table'])) {
                    $completed_tables[(string) $completed_spec['table']] = true;
                }
            }
            $summary = array(
                'total' => (int) $state['indexed_refs'],
                'serialized' => (int) $state['serialized_refs'],
                'json' => (int) $state['json_refs'],
                'matched' => 0,
                'tables' => count($completed_tables),
            );
        } else {
            $summary = $this->get_media_replacement_ref_index_summary();
        }

        $progress = $total_specs > 0 ? min(100, round((min($state['cursor_spec_index'], $total_specs) / $total_specs) * 100, 1)) : 100;
        return array(
            'success'             => true,
            'message'             => $has_more
                /* translators: %1$d: completed column count; %2$d: total column count; %3$d: indexed reference count. */
                ? sprintf(
                    /* translators: 1: completed columns, 2: total columns, 3: rows scanned in this request, 4: total rows scanned, 5: indexed references, 6: current table, 7: current column, 8: current keyset/offset cursor. */
                    __('Database reference index: %1$d of %2$d text-like columns complete; %3$d rows scanned in this request, %4$d total; %5$d references indexed. Current: %6$s.%7$s · cursor %8$s.', 'ultracache'),
                    (int) min($state['cursor_spec_index'], $total_specs),
                    $total_specs,
                    $batch_rows,
                    (int) $state['scanned_rows'],
                    (int) $summary['total'],
                    '' !== $current_table ? $current_table : '—',
                    '' !== $current_column ? $current_column : '—',
                    'keyset' === $last_pagination ? (string) $state['cursor_primary_value'] : (string) $state['cursor_offset']
                )
                /* translators: %d: indexed database reference count. */
                : sprintf(__('Database reference index completed with %d JPG/PNG references.', 'ultracache'), (int) $summary['total']),
            'status'              => $has_more ? 'ref_indexing' : 'ref_indexed',
            'hasMore'             => $has_more,
            'batchSize'           => $limit,
            'batchScannedRows'    => $batch_rows,
            'batchIndexedRefs'    => $batch_refs,
            'batchColumnsDone'    => $batch_columns_completed,
            'refsScanned'         => (int) min($state['cursor_spec_index'], $total_specs),
            'remainingRefsScan'   => max(0, $total_specs - min($state['cursor_spec_index'], $total_specs)),
            'totalReferenceColumns' => $total_specs,
            'scannedRows'         => (int) $state['scanned_rows'],
            'referencesFound'     => (int) $summary['total'],
            'serializedRefs'      => (int) $summary['serialized'],
            'jsonRefs'            => (int) $summary['json'],
            'matchedRefs'         => (int) $summary['matched'],
            'indexedTables'       => (int) $summary['tables'],
            'databaseScanPagination' => $last_pagination,
            'databaseScanTable'  => $current_table,
            'databaseScanColumn' => $current_column,
            'databaseScanCursorPrimary' => (string) $state['cursor_primary_value'],
            'databaseScanCursorOffset' => (int) $state['cursor_offset'],
            'databaseScanQueryMs' => $batch_query_ms,
            'progressPercent'     => $progress,
            'databaseReferenceIndexReady' => !$has_more,
            'databaseReferencesScanned' => !$has_more,
            'databaseReplaced'    => false,
            'nextStep'            => $has_more
                ? __('Continue the resumable database reference index. Site content has not been changed.', 'ultracache')
                : __('Continue Prepare by matching indexed references to replacement registry rows.', 'ultracache'),
        );
    }

    private function get_media_replacement_ref_match_summary()
    {
        global $wpdb;
        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $ref_index_table || '' === $refs_table || !($wpdb instanceof wpdb)) {
            return array('statisticsAvailable' => false, 'indexStatisticsAvailable' => false, 'plannedStatisticsAvailable' => false);
        }
        $queries = array(
            'index' => $wpdb->prepare(
                'SELECT COUNT(*) AS total_indexed, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS indexed_pending, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS matched_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS unmatched_refs, SUM(CASE WHEN status = %s AND matched_item_id = 0 THEN 1 ELSE 0 END) AS unmatched_ignored, SUM(CASE WHEN status = %s AND matched_item_id > 0 THEN 1 ELSE 0 END) AS unmatched_relevant, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS failed_refs, SUM(serialized) AS serialized_refs, SUM(json_detected) AS json_refs FROM %i WHERE status <> %s',
                'indexed',
                'matched',
                'unmatched',
                'unmatched',
                'unmatched',
                'failed',
                $ref_index_table,
                'excluded'
            ),
            'planned' => $wpdb->prepare(
                'SELECT COUNT(*) AS planned_refs, SUM(serialized) AS planned_serialized, SUM(json_detected) AS planned_json FROM %i WHERE status <> %s',
                $refs_table,
                'excluded'
            ),
        );
        $rows = array(); $available = array();
        foreach ($queries as $kind => $query) {
            $row = null; $cause = '';
            try { $row = $wpdb->get_row($query, ARRAY_A); $cause = (string) $wpdb->last_error; }
            catch (Throwable $error) { $cause = $error->getMessage(); }
            $available[$kind] = is_array($row) && '' === $cause;
            $rows[$kind] = $row;
            if (!$available[$kind]) {
                $message = __('Database reference statistics could not be read.', 'ultracache') . ' ' . $kind . ': ' . $cause;
                $this->record_media_replacement_resource_failure('database-match-statistics', 'database_match_statistics_read_failed', array(), array('code' => 'database_match_statistics_read_failed', 'message' => $message));
            }
        }
        $summary = array('statisticsAvailable' => $available['index'] && $available['planned'],
            'indexStatisticsAvailable' => $available['index'], 'plannedStatisticsAvailable' => $available['planned']);
        $summary['indexedTotal'] = $available['index'] ? max(0, (int) ($rows['index']['total_indexed'] ?? 0)) : null;
        $summary['indexedPending'] = $available['index'] ? max(0, (int) ($rows['index']['indexed_pending'] ?? 0)) : null;
        $summary['matchedIndexed'] = $available['index'] ? max(0, (int) ($rows['index']['matched_refs'] ?? 0)) : null;
        $summary['unmatchedIndexed'] = $available['index'] ? max(0, (int) ($rows['index']['unmatched_refs'] ?? 0)) : null;
        $summary['unmatchedIgnored'] = $available['index'] ? max(0, (int) ($rows['index']['unmatched_ignored'] ?? 0)) : null;
        $summary['unmatchedRelevant'] = $available['index'] ? max(0, (int) ($rows['index']['unmatched_relevant'] ?? 0)) : null;
        $summary['failedIndexed'] = $available['index'] ? max(0, (int) ($rows['index']['failed_refs'] ?? 0)) : null;
        $summary['indexedSerialized'] = $available['index'] ? max(0, (int) ($rows['index']['serialized_refs'] ?? 0)) : null;
        $summary['indexedJson'] = $available['index'] ? max(0, (int) ($rows['index']['json_refs'] ?? 0)) : null;
        $summary['plannedRefs'] = $available['planned'] ? max(0, (int) ($rows['planned']['planned_refs'] ?? 0)) : null;
        $summary['plannedSerialized'] = $available['planned'] ? max(0, (int) ($rows['planned']['planned_serialized'] ?? 0)) : null;
        $summary['plannedJson'] = $available['planned'] ? max(0, (int) ($rows['planned']['planned_json'] ?? 0)) : null;
        return $summary;
    }

    private function get_media_replacement_failed_reference_matching_work()
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, error_message FROM %i WHERE status = %s ORDER BY id ASC LIMIT 1', $this->get_media_replacement_ref_index_table_name(), 'failed'), ARRAY_A);
        return $this->require_media_replacement_work_rows($rows, 'database-match-failure');
    }

    private function get_media_replacement_ref_index_match_rows($limit = 250)
    {
        global $wpdb;

        $items_table     = $this->get_media_replacement_items_table_name();
        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        $limit           = max(1, min(1000, absint($limit)));
        if ('' === $items_table || '' === $ref_index_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // Known output addresses do not require copy/metadata status approval.
                // Unresolved blockers without an address remain for the user decision.
                'SELECT x.id AS index_id, x.ref_hash AS index_ref_hash, x.table_name, x.primary_key_column, x.primary_key_value, x.row_identity, x.column_name, x.reference_type, x.raw_fragment, x.normalized_fragment, x.url_path_hash, x.serialized, x.json_detected, i.id AS item_id, i.attachment_id, i.old_relative_path, i.old_url, i.new_relative_path, i.new_url FROM %i x LEFT JOIN %i i ON i.old_path_hash = x.url_path_hash AND i.status <> %s AND (i.decision IS NULL OR i.decision <> %s) AND LENGTH(i.new_relative_path) > 0 AND LENGTH(i.new_url) > 0 WHERE x.status = %s ORDER BY x.id ASC LIMIT %d',
                $ref_index_table,
                $items_table,
                'excluded',
                'exclude_attachment',
                'indexed',
                $limit
            ),
            ARRAY_A
        );

        return $this->require_media_replacement_work_rows($rows, 'database-match');
    }

    private function build_media_replacement_new_fragment_for_index(array $index_row, array $item_row)
    {
        $raw = (string) ($index_row['raw_fragment'] ?? '');
        if ('' === $raw) { return ''; }
        $fragments = $this->get_media_replacement_reference_fragments($item_row);
        $fragments[] = array('old' => (string) ($item_row['old_relative_path'] ?? ''), 'new' => (string) ($item_row['new_relative_path'] ?? ''));
        usort($fragments, static fn($a, $b) => strlen((string) ($b['old'] ?? '')) <=> strlen((string) ($a['old'] ?? '')));
        foreach ($fragments as $fragment) {
            $old = $this->get_media_replacement_logical_image_base((string) ($fragment['old'] ?? ''));
            $new = $this->get_media_replacement_logical_image_base((string) ($fragment['new'] ?? ''));
            if ('' === $old || '' === $new || $old === $new) { continue; }
            $count = 0;
            $value = $this->replace_media_replacement_image_text($raw, $old, $new, $count);
            if ($count) { return $value; }
        }
        return '';
    }

    private function insert_media_replacement_reference_row_from_index(array $row, $new_fragment)
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return false;
        }

        $item_id           = isset($row['item_id']) ? absint($row['item_id']) : 0;
        $table_name        = isset($row['table_name']) ? $this->sanitize_media_replacement_db_identifier((string) $row['table_name'], 191) : '';
        $primary_column    = isset($row['primary_key_column']) ? $this->sanitize_media_replacement_db_identifier((string) $row['primary_key_column'], 64) : '';
        $primary_value     = isset($row['primary_key_value']) ? substr(sanitize_text_field((string) $row['primary_key_value']), 0, 191) : '';
        $row_identity      = isset($row['row_identity']) ? substr((string) $row['row_identity'], 0, 191) : '';
        $column_name       = isset($row['column_name']) ? $this->sanitize_media_replacement_db_identifier((string) $row['column_name'], 64) : '';
        $old_fragment      = isset($row['raw_fragment']) ? (string) $row['raw_fragment'] : '';
        $new_fragment      = (string) $new_fragment;

        if ($item_id <= 0 || '' === $table_name || '' === $primary_column || '' === $primary_value || '' === $column_name || '' === $old_fragment || '' === $new_fragment || $old_fragment === $new_fragment || !$this->is_media_replacement_allowed_database_table_name($table_name)) {
            return false;
        }

        $old_value_hash = md5($old_fragment);
        $new_value_hash = md5($new_fragment);
        $now            = current_time('mysql', true);
        $ref_hash       = md5($table_name . '|' . $primary_column . '|' . $primary_value . '|' . $row_identity . '|' . $column_name . '|' . $old_value_hash . '|' . $new_value_hash);

        $existing_id = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE table_name = %s AND primary_key_column = %s AND primary_key_value = %s AND row_identity = %s AND column_name = %s AND old_value_hash = %s AND new_value_hash = %s LIMIT 1',
                $refs_table,
                $table_name,
                $primary_column,
                $primary_value,
                $row_identity,
                $column_name,
                $old_value_hash,
                $new_value_hash
            )
        );

        if (!empty($existing_id)) {
            return false !== $wpdb->update(
                $refs_table,
                array(
                    'row_identity'  => $row_identity,
                    'serialized'    => !empty($row['serialized']) ? 1 : 0,
                    'json_detected' => !empty($row['json_detected']) ? 1 : 0,
                    'updated_at'    => $now,
                ),
                array('id' => absint($existing_id)),
                array('%s', '%d', '%d', '%s'),
                array('%d')
            );
        }

        $row_data = array(
            'job_id'             => '',
            'item_id'            => $item_id,
            'ref_hash'           => $ref_hash,
            'table_name'         => $table_name,
            'primary_key_column' => $primary_column,
            'primary_key_value'  => $primary_value,
            'row_identity'       => $row_identity,
            'column_name'        => $column_name,
            'old_value_hash'     => $old_value_hash,
            'new_value_hash'     => $new_value_hash,
            'old_fragment'       => $old_fragment,
            'new_fragment'       => $new_fragment,
            'serialized'         => !empty($row['serialized']) ? 1 : 0,
            'json_detected'      => !empty($row['json_detected']) ? 1 : 0,
            'status'             => 'pending',
            'error_message'      => null,
            'created_at'         => $now,
            'updated_at'         => $now,
        );

        return false !== $wpdb->replace(
            $refs_table,
            $row_data,
            array('%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s')
        );
    }

    private function deduplicate_media_replacement_database_reference_rows()
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return 0;
        }

        $groups = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT MIN(id) AS keep_id, COUNT(*) AS duplicate_count, table_name, primary_key_column, primary_key_value, row_identity, column_name, old_value_hash, new_value_hash FROM %i GROUP BY table_name, primary_key_column, primary_key_value, row_identity, column_name, old_value_hash, new_value_hash HAVING COUNT(*) > 1',
                $refs_table
            ),
            ARRAY_A
        );

        $deleted = 0;
        foreach ((array) $groups as $group) {
            $keep_id = isset($group['keep_id']) ? absint($group['keep_id']) : 0;
            if ($keep_id <= 0) {
                continue;
            }

            $table_name     = isset($group['table_name']) ? $this->sanitize_media_replacement_db_identifier((string) $group['table_name'], 191) : '';
            $primary_column = isset($group['primary_key_column']) ? $this->sanitize_media_replacement_db_identifier((string) $group['primary_key_column'], 64) : '';
            $primary_value  = isset($group['primary_key_value']) ? substr(sanitize_text_field((string) $group['primary_key_value']), 0, 191) : '';
            $row_identity   = isset($group['row_identity']) ? substr((string) $group['row_identity'], 0, 191) : '';
            $column_name    = isset($group['column_name']) ? $this->sanitize_media_replacement_db_identifier((string) $group['column_name'], 64) : '';
            $old_hash       = isset($group['old_value_hash']) ? preg_replace('/[^a-f0-9]/', '', strtolower((string) $group['old_value_hash'])) : '';
            $new_hash       = isset($group['new_value_hash']) ? preg_replace('/[^a-f0-9]/', '', strtolower((string) $group['new_value_hash'])) : '';

            if ('' === $table_name || '' === $primary_column || '' === $primary_value || '' === $column_name || 32 !== strlen($old_hash) || 32 !== strlen($new_hash)) {
                continue;
            }

            $result = $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE id <> %d AND table_name = %s AND primary_key_column = %s AND primary_key_value = %s AND row_identity = %s AND column_name = %s AND old_value_hash = %s AND new_value_hash = %s',
                    $refs_table,
                        $keep_id,
                    $table_name,
                    $primary_column,
                    $primary_value,
                    $row_identity,
                    $column_name,
                    $old_hash,
                    $new_hash
                )
            );

            if (false !== $result) {
                $deleted += max(0, (int) $result);
            }
        }

        return $deleted;
    }

    private function update_media_replacement_ref_index_match_result($index_id, $matched_item_id, $status, $message = '')
    {
        global $wpdb;

        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        $index_id        = absint($index_id);
        $matched_item_id = absint($matched_item_id);
        $status          = in_array((string) $status, array('matched', 'unmatched', 'failed'), true) ? (string) $status : 'failed';
        if ('' === $ref_index_table || $index_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }

        $updated = $wpdb->update(
            $ref_index_table,
            array(
                'matched_item_id' => $matched_item_id,
                'status'          => $status,
                'error_message'   => '' !== (string) $message ? wp_strip_all_tags((string) $message) : null,
                'updated_at'      => current_time('mysql', true),
            ),
            array('id' => $index_id),
            array('%d', '%s', '%s', '%s'),
            array('%d')
        );
        if (false === $updated) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Database reference match state could not be saved.', 'ultracache') . ' ' . (string) $wpdb->last_error);
        }
        return true;
    }

    public function match_media_library_replacement_database_references($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }

        $args = is_array($args) ? $args : array();

        $limit = isset($args['limit']) ? absint($args['limit']) : 250;
        $limit = max(25, min(1000, $limit));
        $rows = $this->get_media_replacement_ref_index_match_rows($limit);

        $batch_processed = 0;
        $batch_matched = 0;
        $batch_unmatched = 0;
        $batch_failed = 0; $match_failures = array();
        foreach ($rows as $row) {
            $batch_processed++;
            try {
                $index_id = isset($row['index_id']) ? absint($row['index_id']) : 0;
                $item_id = isset($row['item_id']) ? absint($row['item_id']) : 0;
                $table_name = isset($row['table_name']) ? (string) $row['table_name'] : '';
                $primary_column = isset($row['primary_key_column']) ? (string) $row['primary_key_column'] : '';
                if ('' !== $table_name && !$this->is_media_replacement_allowed_database_table_name($table_name)) {
                    $this->update_media_replacement_ref_index_match_result($index_id, 0, 'failed', __('Indexed reference table is outside the current WordPress table prefix scope.', 'ultracache'));
                    $batch_failed++;
                    continue;
                }
                if ('' === $primary_column) {
                    $this->update_media_replacement_ref_index_match_result($index_id, 0, 'failed', __('Indexed reference belongs to a table without a primary key and cannot be replaced deterministically.', 'ultracache'));
                    $batch_failed++;
                    continue;
                }
                if ($index_id <= 0 || $item_id <= 0) {
                    $this->update_media_replacement_ref_index_match_result($index_id, 0, 'unmatched', __('Indexed reference does not match a prepared Media Library replacement item.', 'ultracache'));
                    $batch_unmatched++;
                    continue;
                }

                $new_fragment = $this->build_media_replacement_new_fragment_for_index($row, $row);
                if ('' === $new_fragment) {
                    $this->update_media_replacement_ref_index_match_result($index_id, $item_id, 'failed', __('Could not build a same-style replacement fragment for the indexed reference.', 'ultracache'));
                    $batch_failed++;
                    continue;
                }

                if ($this->insert_media_replacement_reference_row_from_index($row, $new_fragment)) {
                    $this->update_media_replacement_ref_index_match_result($index_id, $item_id, 'matched', '');
                    $batch_matched++;
                } else {
                    global $wpdb;
                    $message = __('Could not write the planned database replacement reference.', 'ultracache') . ' ' . (string) $wpdb->last_error;
                    $match_failures[] = $this->record_media_replacement_resource_failure('database-match', 'reference_match_write_failed', $row, array('code' => 'reference_match_write_failed', 'message' => $message));
                    $this->update_media_replacement_ref_index_match_result($index_id, $item_id, 'failed', $message);
                    $batch_failed++;
                }
            } catch (Throwable $error) {
                $batch_failed++;
                $match_failures[] = $this->record_media_replacement_resource_failure('database-match', 'reference_match_state_write_failed', $row,
                    array('code' => 'reference_match_state_write_failed', 'message' => $error->getMessage()));
            }
        }

        $duplicates_removed = $this->deduplicate_media_replacement_database_reference_rows();
        $summary = $this->get_media_replacement_ref_match_summary();
        $index_known = !empty($summary['indexStatisticsAvailable']);
        $planned_known = !empty($summary['plannedStatisticsAvailable']);
        $pending = !empty($this->get_media_replacement_ref_index_match_rows(1));
        $failed_work = $this->get_media_replacement_failed_reference_matching_work();
        $actual_failed = $batch_failed > 0 || !empty($failed_work);
        $remaining = $index_known ? max(0, (int) $summary['indexedPending']) : null;
        $total = $index_known ? max(0, (int) $summary['indexedTotal']) : null;
        $failed_total = $index_known ? max($batch_failed, (int) $summary['failedIndexed']) : null;
        $processed = $index_known ? max(0, $total - $remaining) : null;
        $progress = !$index_known ? null : ($total > 0 ? min(100, round(($processed / $total) * 100, 1)) : 100);
        $has_more = $pending && !$actual_failed;

        return array(
            'success'              => !$actual_failed,
            'message'              => $actual_failed
                ? __('Database reference matching could not complete selected work.', 'ultracache') . ' ' . (string) ($match_failures[0]['message'] ?? $failed_work[0]['error_message'] ?? '')
                : ((!$index_known || !$planned_known) ? __('Database references are processed from actual indexed work. Some reference statistics are unavailable; see Error History.', 'ultracache') : ($has_more
                    /* translators: %1$d: planned replacement count; %2$d: indexed reference count. */
                    ? sprintf(__('Database reference matching: %1$d planned replacements from %2$d indexed references.', 'ultracache'), (int) $summary['plannedRefs'], $total)
                    /* translators: %1$d: planned replacement count; %2$d: indexed reference count. */
                    : sprintf(__('Database reference matching completed with %1$d planned replacements from %2$d indexed references.', 'ultracache'), (int) $summary['plannedRefs'], $total))),
            'status'               => $actual_failed ? 'refs_match_failed' : ($has_more ? 'refs_matching' : 'refs_matched'),
            'hasMore'              => $has_more,
            'batchSize'            => $limit,
            'batchProcessedRefs'   => $batch_processed,
            'batchMatchedRefs'     => $batch_matched,
            'batchUnmatchedRefs'   => $batch_unmatched,
            'batchFailedRefs'      => $batch_failed,
            'duplicateRefsSkipped' => (int) $duplicates_removed,
            'referencesFound'      => $total,
            'matchedRefs'          => $planned_known ? (int) $summary['plannedRefs'] : null,
            'unmatchedRefs'        => $index_known ? (int) $summary['unmatchedIndexed'] : null,
            'failedIndexedRefs'    => $failed_total,
            'remainingRefsMatch'   => $remaining,
            'serializedRefs'       => $planned_known ? (int) $summary['plannedSerialized'] : null,
            'jsonRefs'             => $planned_known ? (int) $summary['plannedJson'] : null,
            'refsScanned'          => $processed,
            'remainingRefsScan'    => 0,
            'statisticsAvailable' => $index_known,
            'plannedStatisticsAvailable' => $planned_known,
            'progressPercent'      => $progress,
            'databaseReferencesMatched' => !$has_more && !$actual_failed,
            'databaseReplaced'     => false,
            'nextStep'             => $actual_failed
                ? __('Correct the reported database reference failure before continuing Prepare.', 'ultracache')
                : ($has_more
                ? __('Continue matching indexed references. Site content has not been changed.', 'ultracache')
                : __('Continue Prepare with the database replacement preview. Site content has not been changed.', 'ultracache')),
        );
    }


    private function get_media_replacement_database_apply_summary()
    {
        return $this->get_media_replacement_database_preview_summary();
    }

    private function get_media_replacement_database_physical_row_key(array $ref)
    {
        return md5(
            (string) ($ref['table_name'] ?? '') . "\n"
            . (string) ($ref['primary_key_column'] ?? '') . "\n"
            . (string) ($ref['primary_key_value'] ?? '') . "\n"
            . (string) ($ref['row_identity'] ?? '') . "\n"
            . (string) ($ref['column_name'] ?? '')
        );
    }

    private function get_media_replacement_database_apply_groups($limit = 50, array $deferred_ref_ids = array())
    {
        global $wpdb;
        $refs_table = $this->get_media_replacement_refs_table_name();
        $limit = max(1, min(250, absint($limit)));
        if ('' === $refs_table || !($wpdb instanceof wpdb)) { return array(); }
        $deferred_ref_ids = array_filter(array_map('absint', $deferred_ref_ids));
        $skip = $deferred_ref_ids ? ' AND id NOT IN (' . implode(',', $deferred_ref_ids) . ')' : '';
        $skip_rows = $deferred_ref_ids ? ' AND r.id NOT IN (' . implode(',', $deferred_ref_ids) . ')' : '';

        // Budgets are resumable request quanta. A physical value can span several
        // atomic CAS writes; its unselected references remain pending for next time.
        // Read sizes before bodies and always admit one complete reference, even
        // when that single reference exceeds the byte quantum.
        $max_refs = max(1, min(10000, (int) apply_filters('ultracache_media_replacement_apply_max_references', 1000)));
        $max_bytes = max(65536, min(16 * MB_IN_BYTES, (int) apply_filters('ultracache_media_replacement_apply_max_fragment_bytes', 4 * MB_IN_BYTES)));
        $join = $wpdb->prepare(
            'FROM %i r INNER JOIN (
                SELECT seed.table_name, seed.primary_key_column, seed.primary_key_value, seed.row_identity, seed.column_name, MIN(seed.id) AS first_id
                FROM (SELECT id, table_name, primary_key_column, primary_key_value, row_identity, column_name FROM %i WHERE status = %s' . $skip . ' ORDER BY id ASC LIMIT %d) seed
                GROUP BY seed.table_name, seed.primary_key_column, seed.primary_key_value, seed.row_identity, seed.column_name
             ) grouped ON grouped.table_name = r.table_name AND grouped.primary_key_column = r.primary_key_column AND grouped.primary_key_value = r.primary_key_value AND grouped.row_identity = r.row_identity AND grouped.column_name = r.column_name WHERE r.status = %s' . $skip_rows,
            $refs_table, $refs_table, 'pending', $limit, 'pending'
        );
        $sizes = $wpdb->get_results('SELECT r.id, OCTET_LENGTH(r.old_fragment) + OCTET_LENGTH(r.new_fragment) AS fragment_bytes ' . $join . ' ORDER BY grouped.first_id ASC, r.id ASC LIMIT ' . $max_refs, ARRAY_A);
        if (!is_array($sizes) || '' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception('Prepared row budgets could not be read.'); }
        $selected = array(); $bytes = 0;
        foreach ($sizes as $row) {
            $next_bytes = max(0, (int) $row['fragment_bytes']);
            if (!empty($selected) && $bytes + $next_bytes > $max_bytes) { break; }
            $selected[] = absint($row['id']);
            $bytes += $next_bytes;
        }
        if (empty($selected)) { return array(); }
        $selected_ids = implode(',', $selected);
        $rows = $wpdb->get_results('SELECT r.id, r.item_id, r.table_name, r.primary_key_column, r.primary_key_value, r.row_identity, r.column_name, r.old_fragment, r.new_fragment, r.serialized, r.json_detected, r.status ' . $join . " AND r.id IN ($selected_ids) ORDER BY grouped.first_id ASC, r.id ASC", ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception('Prepared row groups could not be read.'); }
        $groups = array();
        foreach ($rows as $row) {
            $key = $this->get_media_replacement_database_physical_row_key($row);
            $groups[$key][] = $row;
        }
        return array_values($groups);
    }

    private function update_media_replacement_database_apply_ref_result($ref_id, $status, $message = '')
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        $ref_id     = absint($ref_id);
        $status     = in_array((string) $status, array('replaced', 'failed', 'excluded', 'not_needed'), true) ? (string) $status : 'failed';

        if ('' === $refs_table || $ref_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }

        return false !== $wpdb->update(
            $refs_table,
            array(
                'status'        => $status,
                'error_message' => '' !== (string) $message ? wp_strip_all_tags((string) $message) : null,
                'updated_at'    => current_time('mysql', true),
            ),
            array('id' => $ref_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }


    private function exclude_media_replacement_internal_database_references()
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        $ref_index_table = $this->get_media_replacement_ref_index_table_name();
        if ('' === $refs_table || '' === $ref_index_table || !($wpdb instanceof wpdb)) {
            return 0;
        }

        $excluded = 0;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, table_name, primary_key_column, primary_key_value, row_identity FROM %i WHERE status <> %s',
                $refs_table,
                'excluded'
            ),
            ARRAY_A
        );
        foreach ((array) $rows as $row) {
            if (!$this->is_media_replacement_internal_database_ref((array) $row)) {
                continue;
            }
            if (false !== $wpdb->update(
                $refs_table,
                array(
                    'status'        => 'excluded',
                    'error_message' => __('UltraCache operational state was excluded from the Media Library replacement content plan.', 'ultracache'),
                    'updated_at'    => current_time('mysql', true),
                ),
                array('id' => absint($row['id'] ?? 0)),
                array('%s', '%s', '%s'),
                array('%d')
            )) {
                $excluded++;
            }
        }

        $index_rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, table_name, primary_key_column, primary_key_value, row_identity FROM %i WHERE status <> %s',
                $ref_index_table,
                'excluded'
            ),
            ARRAY_A
        );
        foreach ((array) $index_rows as $row) {
            if (!$this->is_media_replacement_internal_database_ref((array) $row)) {
                continue;
            }
            $wpdb->update(
                $ref_index_table,
                array(
                    'status'          => 'excluded',
                    'matched_item_id' => 0,
                    'error_message'   => __('UltraCache operational state was excluded from the Media Library replacement content index.', 'ultracache'),
                    'updated_at'      => current_time('mysql', true),
                ),
                array('id' => absint($row['id'] ?? 0)),
                array('%s', '%d', '%s', '%s'),
                array('%d')
            );
        }

        return $excluded;
    }

    private function retry_media_replacement_failed_database_references(array &$errors = array())
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return 0;
        }

        $retried = 0;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, table_name, primary_key_column, primary_key_value, row_identity FROM %i WHERE status IN (%s, %s)',
                $refs_table,
                'failed',
                'verify_failed'
            ),
            ARRAY_A
        );
        if (!is_array($rows) || '' !== $wpdb->last_error) {
            $message = __('Failed database replacement work could not be read.', 'ultracache') . ' ' . $wpdb->last_error;
            $errors[] = $message;
            $this->record_media_replacement_resource_failure('database-retry', 'database_retry_read_failed', array('table_name' => $refs_table), array('code' => 'database_retry_read_failed', 'message' => $message));
            return 0;
        }
        foreach ((array) $rows as $row) {
            if ($this->is_media_replacement_internal_database_ref((array) $row)) {
                continue;
            }
            if (false !== $wpdb->update(
                $refs_table,
                array(
                    'status'        => 'pending',
                    'error_message' => null,
                    'updated_at'    => current_time('mysql', true),
                ),
                array('id' => absint($row['id'] ?? 0)),
                array('%s', '%s', '%s'),
                array('%d')
            )) {
                $retried++;
            } else {
                $message = __('Failed database replacement work could not be queued.', 'ultracache') . ' ' . $wpdb->last_error;
                $errors[] = $message;
                $this->record_media_replacement_resource_failure('database-retry', 'database_retry_write_failed', $row, array('code' => 'database_retry_write_failed', 'message' => $message));
            }
        }

        return $retried;
    }

    private function validate_media_replacement_database_built_value($value, $old_fragment, $new_fragment)
    {
        if ($this->media_replacement_database_value_uses_image($value, $old_fragment)) {
            return array('valid' => false, 'message' => __('The old image reference is still present in the built database replacement value.', 'ultracache'));
        }
        if (!$this->media_replacement_database_value_uses_image($value, $new_fragment)) {
            return array('valid' => false, 'message' => __('The new image reference is missing from the built database replacement value.', 'ultracache'));
        }
        return array('valid' => true, 'message' => '');
    }

    private function is_media_replacement_image_reference_end($text, $end)
    {
        return $end === strlen($text) || ord($text[$end]) <= 32
            || false !== strpos("?#\"'`<>[](){};," . chr(92), $text[$end]);
    }

    /** Resolve the actual URL surrounding a selected uploads path, without changing its spelling. */
    private function media_replacement_image_path_context_is_owned($text, $start, $relative_prefix)
    {
        $offset = $start;
        while ($offset > 0) {
            $character = $text[$offset - 1];
            if (ord($character) <= 32 || false !== strpos("\"'`<>(){};,", $character)) { break; }
            $offset--;
        }
        $prefix = $this->normalize_media_replacement_slash_escapes(substr($text, $offset, $start - $offset));
        // An unquoted attribute/assignment can introduce the URL. An equals
        // sign within an existing URL query does not start a new local path.
        $prefix = (string) preg_replace('/^[a-zA-Z_$][a-zA-Z0-9_$:.-]*=/', '', $prefix);
        if ('' === $prefix || $prefix === $relative_prefix) { return true; }
        if (!preg_match('~^(?:https?:)?//~i', $prefix)) { return false; }
        $parts = wp_parse_url($prefix);
        return is_array($parts) && (string) ($parts['path'] ?? '') === $relative_prefix
            && empty($parts['query']) && empty($parts['fragment'])
            && $this->media_replacement_reference_url_is_owned($prefix);
    }

    /** Replace the selected image path while retaining the current query/fragment. */
    private function replace_media_replacement_image_text($text, $old, $new, &$count)
    {
        $old_url = wp_parse_url($old); $new_url = wp_parse_url($new);
        $path_identity = is_array($old_url) && !empty($old_url['host']) && !empty($old_url['path'])
            && is_array($new_url) && !empty($new_url['host']) && !empty($new_url['path']);
        if ($path_identity) { $old = $old_url['path']; $new = $new_url['path']; }
        $relative_prefix = '';
        if ('/' !== $old[0]) {
            $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
            $relative_prefix = rtrim((string) wp_parse_url((string) ($uploads['baseurl'] ?? ''), PHP_URL_PATH), '/') . '/';
        }
        $old_length = strlen($old); $new_length = strlen($new);
        $prefix = 0; $suffix = 0;
        while ($prefix < min($old_length, $new_length) && $old[$prefix] === $new[$prefix]) { $prefix++; }
        while ($suffix < min($old_length, $new_length) - $prefix
            && $old[$old_length - $suffix - 1] === $new[$new_length - $suffix - 1]) { $suffix++; }
        $parts = explode('/', $old);
        $anchor = '' !== $parts[0] ? $parts[0] : '/';
        $text_length = strlen($text); $search = 0; $copied = 0; $result = '';
        while (false !== ($found = strpos($text, $anchor, $search))) {
            $start = $found;
            if ('/' === $old[0]) {
                while ($start > $copied && chr(92) === $text[$start - 1]) { $start--; }
            }
            $cursor = $start; $logical = 0; $matched = true;
            $change_start = null; $change_end = null; $slash_style = null;
            foreach ($parts as $part_index => $part) {
                $bytes = strlen($part);
                if ($cursor + $bytes > $text_length || ($bytes && 0 !== substr_compare($text, $part, $cursor, $bytes))) {
                    $matched = false; break;
                }
                if ($prefix >= $logical && $prefix <= $logical + $bytes) { $change_start = $cursor + $prefix - $logical; }
                $end_boundary = $old_length - $suffix;
                if ($end_boundary >= $logical && $end_boundary <= $logical + $bytes) { $change_end = $cursor + $end_boundary - $logical; }
                $cursor += $bytes; $logical += $bytes;
                if ($part_index === count($parts) - 1) { continue; }
                $slash_start = $cursor;
                while ($cursor < $text_length && chr(92) === $text[$cursor]) { $cursor++; }
                if ($cursor >= $text_length || '/' !== $text[$cursor]) { $matched = false; break; }
                if (null === $slash_style) { $slash_style = substr($text, $slash_start, $cursor - $slash_start); }
                $cursor++; $logical++;
            }
            if ($matched && $this->is_media_replacement_image_reference_end($text, $cursor)
                && $this->media_replacement_image_path_context_is_owned($text, $start, $relative_prefix)) {
                if ($old === $new) { $count++; return $text; }
                $middle = substr($new, $prefix, $new_length - $prefix - $suffix);
                if (null !== $slash_style) { $middle = str_replace('/', $slash_style . '/', $middle); }
                $result .= substr($text, $copied, $change_start - $copied) . $middle;
                $copied = $change_end; $count++; $search = $cursor;
            } else {
                $search = $found + strlen($anchor);
            }
        }
        return $result . substr($text, $copied);
    }

    /** Edit actual string leaves; keep JSON containers and PHP object/reference graphs as bytes. */
    private function replace_media_replacement_current_text($text, $old, $new, &$count)
    {
        if (!$this->media_replacement_database_value_uses_image($text, $old)) {
            return $text;
        }
        $length = strlen($text); $result = ''; $offset = 0;
        for ($i = 0; $i < $length; $i++) {
            // Recognize complete local PHP tokens. A textual prefix does not
            // declare the representation of the entire database value.
            if ('s' === $text[$i] && preg_match('/\Gs:([0-9]+):"/', $text, $match, 0, $i)) {
                $start = $i + strlen($match[0]); $bytes = (int) $match[1];
                if ($bytes <= $length - $start - 2 && '";' === substr($text, $start + $bytes, 2)) {
                    $end = $start + $bytes + 2; $local = 0;
                    $leaf = $this->replace_media_replacement_current_text(substr($text, $start, $bytes), $old, $new, $local);
                    $result .= $this->replace_media_replacement_image_text(substr($text, $offset, $i - $offset), $old, $new, $count)
                        . ($local ? 's:' . strlen($leaf) . ':"' . $leaf . '";' : substr($text, $i, $end - $i));
                    $count += $local; $offset = $end; $i = $end - 1;
                    continue;
                }
            }
            if ('C' === $text[$i] && preg_match('/\GC:([0-9]+):"/', $text, $match, 0, $i)) {
                $class_start = $i + strlen($match[0]); $class_bytes = (int) $match[1];
                $class_end = $class_start + $class_bytes;
                if ($class_bytes <= $length - $class_start && preg_match('/\G":([0-9]+):\{/', $text, $payload, 0, $class_end)) {
                    $start = $class_end + strlen($payload[0]); $bytes = (int) $payload[1];
                    if ($bytes <= $length - $start - 1 && '}' === $text[$start + $bytes]) {
                        $end = $start + $bytes + 1; $local = 0;
                        $leaf = $this->replace_media_replacement_current_text(substr($text, $start, $bytes), $old, $new, $local);
                        $result .= $this->replace_media_replacement_image_text(substr($text, $offset, $i - $offset), $old, $new, $count)
                            . ($local ? substr($text, $i, $class_end - $i) . '":' . strlen($leaf) . ':{' . $leaf . '}' : substr($text, $i, $end - $i));
                        $count += $local; $offset = $end; $i = $end - 1;
                        continue;
                    }
                }
            }

            if ('"' !== $text[$i]) { continue; }
            $start = $i++;
            while ($i < $length) {
                if (chr(92) === $text[$i]) { $i += 2; continue; }
                if ('"' === $text[$i]) { break; }
                $i++;
            }
            if ($i >= $length) { break; }
            $token = substr($text, $start, $i - $start + 1);
            $decoded = json_decode($token, true); $local = 0;
            if (JSON_ERROR_NONE === json_last_error() && is_string($decoded)) {
                $leaf = $this->replace_media_replacement_current_text($decoded, $old, $new, $local);
                if ($local) {
                    $token = json_encode($leaf, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if (false === $token) { throw new RuntimeException(json_last_error_msg()); }
                    $count += $local;
                }
            } else {
                $token = $this->replace_media_replacement_image_text($token, $old, $new, $count);
            }
            $result .= $this->replace_media_replacement_image_text(substr($text, $offset, $start - $offset), $old, $new, $count) . $token;
            $offset = $i + 1;
        }
        return $result . $this->replace_media_replacement_image_text(substr($text, $offset), $old, $new, $count);
    }

    private function build_media_replacement_database_value($stored_value, $old_fragment, $new_fragment)
    {
        $stored_value = (string) $stored_value;
        $old = $this->get_media_replacement_logical_image_base($old_fragment);
        $new = $this->get_media_replacement_logical_image_base($new_fragment);
        if ('' === $old || '' === $new || $old === $new) {
            return array('changed' => false, 'value' => $stored_value, 'count' => 0, 'message' => __('Invalid database replacement fragment.', 'ultracache'));
        }
        $count = 0;
        try { $value = $this->replace_media_replacement_current_text($stored_value, $old, $new, $count); }
        catch (Throwable $error) { return array('changed' => false, 'value' => $stored_value, 'count' => 0, 'message' => $error->getMessage()); }
        return array('changed' => $count > 0, 'value' => $value, 'count' => $count,
            'message' => $count ? '' : __('The selected image was not found in the current database value.', 'ultracache'));
    }

    private function compare_and_swap_media_replacement_database_row_value(array $ref, $expected_value, $new_value)
    {
        global $wpdb;

        $table_name     = isset($ref['table_name']) ? $this->sanitize_media_replacement_db_identifier((string) $ref['table_name'], 191) : '';
        $primary_column = isset($ref['primary_key_column']) ? $this->sanitize_media_replacement_db_identifier((string) $ref['primary_key_column'], 64) : '';
        $primary_value  = isset($ref['primary_key_value']) ? (string) $ref['primary_key_value'] : '';
        $column_name    = isset($ref['column_name']) ? $this->sanitize_media_replacement_db_identifier((string) $ref['column_name'], 64) : '';

        if ('' === $table_name || '' === $primary_column || '' === $primary_value || '' === $column_name || !($wpdb instanceof wpdb)) {
            return array('updated' => false, 'conflict' => false, 'error' => true);
        }

        if (!$this->is_media_replacement_allowed_database_table_name($table_name)) {
            return array('updated' => false, 'conflict' => false, 'error' => true);
        }

        if ($this->is_media_replacement_options_database_ref($ref)) {
            return $this->compare_and_swap_media_replacement_option_value($ref, $expected_value, $new_value);
        }

        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET %i = %s WHERE %i = %s AND CAST(%i AS BINARY) = CAST(%s AS BINARY)',
                $table_name,
                $column_name,
                (string) $new_value,
                $primary_column,
                $primary_value,
                $column_name,
                (string) $expected_value
            )
        );

        if (false === $updated) {
            return array('updated' => false, 'conflict' => false, 'error' => true, 'message' => __('The database row could not be updated.', 'ultracache') . ' ' . (string) $wpdb->last_error);
        }

        if (0 === (int) $updated) {
            return array('updated' => false, 'conflict' => true, 'error' => false);
        }

        return array('updated' => true, 'conflict' => false, 'error' => false);
    }

    private function apply_media_replacement_database_row_group(array $refs)
    {
        $refs = array_values(array_filter($refs, 'is_array'));
        if (empty($refs)) {
            return array('results' => array());
        }

        $first_ref = $refs[0];
        $group_key = $this->get_media_replacement_database_physical_row_key($first_ref);
        $results   = array();
        $work_refs = array();

        foreach ($refs as $ref) {
            $ref_id       = isset($ref['id']) ? absint($ref['id']) : 0;
            $old_fragment = isset($ref['old_fragment']) ? (string) $ref['old_fragment'] : '';
            $new_fragment = isset($ref['new_fragment']) ? (string) $ref['new_fragment'] : '';

            if ($ref_id <= 0 || '' === $old_fragment || '' === $new_fragment || $old_fragment === $new_fragment) {
                if ($ref_id > 0) {
                    $results[$ref_id] = array('status' => 'failed', 'message' => __('Invalid planned database replacement row.', 'ultracache'));
                }
                continue;
            }

            if (!hash_equals($group_key, $this->get_media_replacement_database_physical_row_key($ref))) {
                $results[$ref_id] = array('status' => 'failed', 'message' => __('The prepared database replacement batch mixed different physical rows.', 'ultracache'));
                continue;
            }

            if ($this->is_media_replacement_internal_database_ref($ref)) {
                $results[$ref_id] = array(
                    'status'  => 'excluded',
                    'message' => __('UltraCache operational state is outside the Media Library replacement content scope.', 'ultracache'),
                );
                continue;
            }

            $work_refs[] = $ref;
        }

        if (empty($work_refs)) {
            return array('results' => $results);
        }

        $base_ref     = $work_refs[0];
        $source = $this->get_media_replacement_database_source($base_ref);
        if (empty($source['success'])) {
            $message = !empty($source['message']) ? (string) $source['message'] : __('The selected database source does not currently exist.', 'ultracache');
            foreach ($work_refs as $ref) {
                $results[absint($ref['id'])] = array('status' => 'failed', 'message' => $message);
            }
            return array('results' => $results);
        }

        if (empty($source['exists'])) {
            foreach ($work_refs as $ref) $results[(int) $ref['id']] = array('status' => 'not_needed', 'message' => __('The source no longer exists; no replacement is needed.', 'ultracache'));
            return array('results' => $results);
        }

        $stored_value       = (string) $source['value'];

        $working_value   = $stored_value;
        $changed_ref_ids = array();
        $already_ref_ids = array();

        foreach ($work_refs as $ref) {
            $ref_id       = absint($ref['id']);
            $old_fragment = (string) $ref['old_fragment'];
            $new_fragment = (string) $ref['new_fragment'];

            $uses_old = $this->media_replacement_database_value_uses_image($working_value, $old_fragment);
            $uses_new = !$uses_old && $this->media_replacement_database_value_uses_image($working_value, $new_fragment);
            if (!$uses_old && !$uses_new) {
                $results[$ref_id] = array('status' => 'not_needed', 'message' => __('The selected image reference is no longer present; the current value was retained.', 'ultracache'));
                continue;
            }
            try { $resource = $this->get_media_replacement_reference_resource($ref); }
            catch (Throwable $error) { $resource = array('available' => false, 'message' => $error->getMessage()); }
            if (empty($resource['available'])) {
                $failure = $this->record_media_replacement_resource_failure('database-apply', 'replacement_unavailable_for_reference', $resource['row'] ?? $ref, $resource);
                $results[$ref_id] = array('status' => 'failed', 'message' => $failure['message']);
                continue;
            }
            if (!$uses_old) {
                if ($this->media_replacement_database_value_uses_image($working_value, $new_fragment)) {
                    $already_validation = $this->validate_media_replacement_database_built_value(
                        $working_value,
                        $old_fragment,
                        $new_fragment
                    );
                    if (!empty($already_validation['valid'])) {
                        $already_ref_ids[$ref_id] = true;
                    } else {
                        $results[$ref_id] = array(
                            'status'  => 'failed',
                            'message' => isset($already_validation['message']) ? (string) $already_validation['message'] : __('The already-replaced database value failed validation.', 'ultracache'),
                        );
                    }
                } else {
                    $results[$ref_id] = array('status' => 'failed', 'message' => __('Neither the old nor the new image reference is present in the current database value.', 'ultracache'));
                }
                continue;
            }

            $replacement = $this->build_media_replacement_database_value(
                $working_value,
                $old_fragment,
                $new_fragment
            );

            if (empty($replacement['changed'])) {
                $results[$ref_id] = array(
                    'status'  => 'failed',
                    'message' => isset($replacement['message']) ? (string) $replacement['message'] : __('No database value change was produced.', 'ultracache'),
                );
                continue;
            }

            $candidate = isset($replacement['value']) ? (string) $replacement['value'] : '';
            $prewrite_validation = $this->validate_media_replacement_database_built_value(
                $candidate,
                $old_fragment,
                $new_fragment
            );
            if (empty($prewrite_validation['valid'])) {
                $results[$ref_id] = array(
                    'status'  => 'failed',
                    'message' => isset($prewrite_validation['message']) ? (string) $prewrite_validation['message'] : __('The built database replacement value failed pre-write validation.', 'ultracache'),
                );
                continue;
            }

            $working_value = $candidate;
            $changed_ref_ids[$ref_id] = true;
        }

        if ($working_value === $stored_value) {
            if ($already_ref_ids) {
                foreach ($this->refresh_media_replacement_row_runtime($base_ref, array()) as $warning) {
                    $this->record_media_replacement_resource_failure('database-apply', (string) $warning['code'], $base_ref, $warning);
                }
                foreach (array_keys($already_ref_ids) as $ref_id) {
                    $results[$ref_id] = array('status' => 'replaced', 'message' => '', 'already_applied' => true);
                }
            }
            return array('results' => $results);
        }

        $write_result = $this->compare_and_swap_media_replacement_database_row_value($base_ref, $stored_value, $working_value);
        if (empty($write_result['updated']) && empty($write_result['unchanged'])) {
            $message = !empty($write_result['conflict'])
                ? __('The database row changed after it was read. No grouped replacement was written; run the database replacement step again with a fresh plan.', 'ultracache')
                : (!empty($write_result['message']) ? (string) $write_result['message'] : __('The database row could not be updated.', 'ultracache'));
            foreach (array_unique(array_merge(array_keys($changed_ref_ids), array_keys($already_ref_ids))) as $ref_id) {
                $results[$ref_id] = array('status' => 'failed', 'message' => $message);
            }
            return array('results' => $results);
        }

        foreach ($this->refresh_media_replacement_row_runtime($base_ref, $write_result) as $warning) {
            $this->record_media_replacement_resource_failure('database-apply', (string) $warning['code'], $base_ref, $warning);
        }

        $written_value = (string) ($write_result['written_value'] ?? $working_value);
        foreach ($work_refs as $ref) {
            $ref_id = (int) $ref['id'];
            if (!isset($changed_ref_ids[$ref_id]) && !isset($already_ref_ids[$ref_id])) { continue; }
            if ($written_value !== $working_value && ($this->media_replacement_database_value_uses_image($written_value, $ref['old_fragment'])
                || !$this->media_replacement_database_value_uses_image($written_value, $ref['new_fragment']))) {
                $message = !empty($write_result['unchanged']) ? (string) $write_result['message']
                    : __('WordPress option filters did not apply this selected image replacement to the saved value:', 'ultracache') . ' ' . $this->get_media_replacement_logical_image_base($ref['old_fragment']);
                $results[$ref_id] = array('status' => 'failed', 'message' => $message);
                continue;
            }
            $results[$ref_id] = array('status' => 'replaced', 'message' => '', 'already_applied' => isset($already_ref_ids[$ref_id]));
        }

        return array('results' => $results);
    }

    public function apply_media_library_replacement_database_replacements($args = array())
    {
        global $wpdb;
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }

        $args = is_array($args) ? $args : array();

        $authorization = $this->authorize_media_replacement_destructive_action('database_apply', $args);
        if (empty($authorization['success'])) {
            return $authorization;
        }

        $limit = isset($args['limit']) ? absint($args['limit']) : 50;
        $limit = max(10, min(250, $limit));
        $duplicates_removed = $this->deduplicate_media_replacement_database_reference_rows();
        // Only failed progress writes are deferred within this attempt. Their
        // actual source writes stand; later resources must not queue behind
        // these still-pending registry rows forever. Explicit Retry starts fresh.
        $deferred = array_values(array_unique(array_filter(array_map('absint', (array) ($args['deferred_ref_ids'] ?? array())))));
        $groups = $this->get_media_replacement_database_apply_groups($limit, $deferred);

        $batch_processed = 0;
        $batch_replaced  = 0;
        $batch_failed    = 0;
        $batch_excluded  = 0;
        $batch_not_needed = 0;
        $registry_sync_failed = 0;
        $failures = array();

        foreach ($groups as $group) {
            $reported_failures = array();
            $group_result = $this->apply_media_replacement_database_row_group((array) $group);
            $ref_results  = isset($group_result['results']) && is_array($group_result['results']) ? $group_result['results'] : array();

            foreach ((array) $group as $row) {
                $ref_id = isset($row['id']) ? absint($row['id']) : 0;
                if ($ref_id <= 0) {
                    continue;
                }

                $batch_processed++;
                $result = isset($ref_results[$ref_id]) && is_array($ref_results[$ref_id])
                    ? $ref_results[$ref_id]
                    : array('status' => 'failed', 'message' => __('Database replacement did not return a result for this prepared reference.', 'ultracache'));
                $status  = isset($result['status']) ? (string) $result['status'] : 'failed';
                $message = isset($result['message']) ? (string) $result['message'] : '';

                if ('replaced' === $status) { $batch_replaced++; }
                elseif ('not_needed' === $status) { $batch_not_needed++; }
                elseif ('excluded' === $status) { $batch_excluded++; }
                else {
                    $status = 'failed'; $batch_failed++;
                    $message = '' !== $message ? $message : __('Database replacement failed.', 'ultracache');
                    if (!isset($reported_failures[$message])) {
                        $this->record_media_replacement_resource_failure('database-apply', 'database_reference_apply_failed', $row, array('code' => 'database_reference_apply_failed', 'message' => $message));
                        $reported_failures[$message] = true;
                    }
                }
                if (!$this->update_media_replacement_database_apply_ref_result($ref_id, $status, $message)) {
                    $registry_sync_failed++; $deferred[] = $ref_id;
                    $detail = __('The database value was processed, but its replacement progress could not be saved.', 'ultracache') . ' ' . (string) $wpdb->last_error;
                    $failures[] = $this->record_media_replacement_resource_failure('database-apply', 'database_apply_result_write_failed', $row,
                        array('code' => 'database_apply_result_write_failed', 'message' => $detail));
                }
            }
        }

        $summary = $this->get_media_replacement_database_apply_summary();
        $known = !isset($summary['statisticsAvailable']) || $summary['statisticsAvailable'];
        $summary['duplicateRefsSkipped'] = (int) $duplicates_removed;
        $total = isset($summary['totalRefs']) ? max(0, (int) $summary['totalRefs']) : 0;
        $pending = isset($summary['pendingRefs']) ? max(0, (int) $summary['pendingRefs']) : 0;
        $replaced = isset($summary['replacedRefs']) ? max(0, (int) $summary['replacedRefs']) : 0;
        $failed = isset($summary['failedRefs']) ? max(0, (int) $summary['failedRefs']) : 0;
        $processed = max(0, $total - $pending);
        $skip = $deferred ? ' AND id NOT IN (' . implode(',', $deferred) . ')' : '';
        $next = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE status = %s' . $skip . ' ORDER BY id ASC LIMIT 1', $this->get_media_replacement_refs_table_name(), 'pending'));
        if ('' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('Pending database replacements could not be read.', 'ultracache') . ' ' . $wpdb->last_error); }
        $has_more = null !== $next;
        $progress = $total > 0 ? min(100, round(($processed / $total) * 100, 1)) : 100;

        if ($registry_sync_failed > 0 || $deferred) {
            return array(
                'success'            => false,
                'statisticsAvailable'=> false,
                'partial'            => true,
                'message'            => $failures[0]['message'] ?? __('Replacement progress from this attempt still needs reconciliation. Other selected resources were processed; retry the failed database phase after restoring registry storage.', 'ultracache'),
                'status'             => 'database_reconcile_required',
                'hasMore'            => $has_more,
                'batchProcessedRefs' => $batch_processed,
                'batchReplacedRefs'  => $batch_replaced,
                'batchNotNeededRefs' => $batch_not_needed,
                'batchFailedRefs'    => $batch_failed,
                'batchExcludedRefs'  => $batch_excluded,
                'registrySyncFailed' => $registry_sync_failed,
                'deferredRefIds'     => $deferred,
                'failures'           => $failures,
            );
        }

        if (!$has_more && 0 === $failed) {
            $this->clear_media_replacement_destructive_authorization('database_apply');
        }

        return array(
            'success'              => 0 === $batch_failed && (!$known || 0 === $failed),
            'statisticsAvailable'  => $known,
            'message'              => !$known ? __('Database replacement work was processed; its statistics are unavailable. See Error History.', 'ultracache') : ((0 === $failed && $has_more)
                ? sprintf(
                    /* translators: 1: replaced references, 2: total planned references. */
                    __('Media Library replacement database replacement is in progress: %1$d of %2$d planned changes applied.', 'ultracache'),
                    (int) $replaced,
                    (int) $total
                )
                : sprintf(
                    /* translators: 1: replaced references, 2: failed references. */
                    __('Media Library replacement applied %1$d database replacements. Failed: %2$d.', 'ultracache'),
                    (int) $replaced,
                    (int) $failed
                )) . ($known && !empty($summary['notNeededRefs']) ? ' ' . sprintf(__('No longer needed: %d.', 'ultracache'), (int) $summary['notNeededRefs']) : ''),
            'status'               => $failed > 0 ? 'db_replace_failed' : ($has_more ? 'db_replacing' : 'db_replaced'),
            'hasMore'              => $has_more,
            'batchSize'            => $limit,
            'batchProcessedRefs'   => $batch_processed,
            'batchReplacedRefs'    => $batch_replaced,
            'batchNotNeededRefs'   => $batch_not_needed,
            'batchFailedRefs'      => $batch_failed,
            'duplicateRefsSkipped' => (int) $duplicates_removed,
            'referencesFound'      => $known ? ($total) : null,
            'matchedRefs'          => $known ? ($total) : null,
            'pendingRefs'          => $known ? ($pending) : null,
            'replacedRefs'         => $known ? ($replaced) : null,
            'notNeededRefs'        => $known ? (int) ($summary['notNeededRefs'] ?? 0) : null,
            'failedRefs'           => $known ? ($failed) : null,
            'excludedRefs'         => $known ? (isset($summary['excludedRefs']) ? (int) $summary['excludedRefs'] : 0) : null,
            'serializedRefs'       => $known ? (isset($summary['serializedRefs']) ? (int) $summary['serializedRefs'] : 0) : null,
            'jsonRefs'             => $known ? (isset($summary['jsonRefs']) ? (int) $summary['jsonRefs'] : 0) : null,
            'refsScanned'          => $known ? ($processed) : null,
            'remainingRefsScan'    => 0,
            'progressPercent'      => $known ? ($progress) : null,
            'databaseReferencesMatched' => true,
            'databaseReplaced'     => $known ? (!$has_more && 0 === $failed) : null,
            'nextStep'             => $has_more
                ? __('Continue applying database replacements in chunks. Do not interrupt this step on large sites.', 'ultracache')
                : __('Next step: verify replaced database references before cleanup preview.', 'ultracache'),
        );
    }


    private function get_media_replacement_database_verify_rows($limit = 50, $after_ref_id = 0)
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        $limit      = max(1, min(250, absint($limit)));

        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, item_id, table_name, primary_key_column, primary_key_value, row_identity, column_name, old_fragment, new_fragment, serialized, json_detected, status FROM %i WHERE status <> %s AND id > %d ORDER BY id ASC LIMIT %d',
                $refs_table,
                'excluded',
                max(0, absint($after_ref_id)),
                $limit
            ),
            ARRAY_A
        );

        return $this->require_media_replacement_work_rows($rows, 'database-verify');
    }

    private function update_media_replacement_database_verify_ref_result($ref_id, $status, $message = '')
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        $ref_id     = absint($ref_id);
        $status     = in_array((string) $status, array('verified', 'verify_failed', 'not_needed'), true) ? (string) $status : 'verify_failed';

        if ('' === $refs_table || $ref_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }

        return false !== $wpdb->update(
            $refs_table,
            array(
                'status'        => $status,
                'error_message' => '' !== (string) $message ? wp_strip_all_tags((string) $message) : null,
                'updated_at'    => current_time('mysql', true),
            ),
            array('id' => $ref_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }

    private function get_media_replacement_database_verify_summary()
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return array_fill_keys(array('totalRefs', 'pendingVerify', 'verifiedRefs', 'verifyFailedRefs', 'pendingRefs', 'failedRefs', 'serializedRefs', 'jsonRefs', 'notNeededRefs'), null) + array('statisticsAvailable' => false);
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS total_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS pending_verify, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS verified_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS verify_failed_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS pending_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS failed_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS not_needed_refs, SUM(serialized) AS serialized_refs, SUM(json_detected) AS json_refs FROM %i WHERE status <> %s',
                'replaced',
                'verified',
                'verify_failed',
                'pending',
                'failed',
                'not_needed',
                $refs_table,
                'excluded'
            ),
            ARRAY_A
        );

        if (!is_array($row) || '' !== (string) $wpdb->last_error) {
            $message = __('Database verification statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('database-verify-statistics', 'database_verify_statistics_read_failed', array(), array('code' => 'database_verify_statistics_read_failed', 'message' => $message));
            return array_fill_keys(array('totalRefs', 'pendingVerify', 'verifiedRefs', 'verifyFailedRefs', 'pendingRefs', 'failedRefs', 'serializedRefs', 'jsonRefs', 'notNeededRefs'), null) + array('statisticsAvailable' => false);
        }

        return array(
            'statisticsAvailable' => true,
            'totalRefs'        => is_array($row) && isset($row['total_refs']) ? max(0, (int) $row['total_refs']) : 0,
            'pendingVerify'    => is_array($row) && isset($row['pending_verify']) ? max(0, (int) $row['pending_verify']) : 0,
            'notNeededRefs'    => (int) ($row['not_needed_refs'] ?? 0),
            'verifiedRefs'     => is_array($row) && isset($row['verified_refs']) ? max(0, (int) $row['verified_refs']) : 0,
            'verifyFailedRefs' => is_array($row) && isset($row['verify_failed_refs']) ? max(0, (int) $row['verify_failed_refs']) : 0,
            'pendingRefs'      => is_array($row) && isset($row['pending_refs']) ? max(0, (int) $row['pending_refs']) : 0,
            'failedRefs'       => is_array($row) && isset($row['failed_refs']) ? max(0, (int) $row['failed_refs']) : 0,
            'serializedRefs'   => is_array($row) && isset($row['serialized_refs']) ? max(0, (int) $row['serialized_refs']) : 0,
            'jsonRefs'         => is_array($row) && isset($row['json_refs']) ? max(0, (int) $row['json_refs']) : 0,
        );
    }

    /** Read the current source once; an absent row/value is not a failed SQL read. */
    private function get_media_replacement_database_source(array $ref)
    {
        global $wpdb;
        $table = $this->sanitize_media_replacement_db_identifier((string) ($ref['table_name'] ?? ''), 191);
        $key = $this->sanitize_media_replacement_db_identifier((string) ($ref['primary_key_column'] ?? ''), 64);
        $column = $this->sanitize_media_replacement_db_identifier((string) ($ref['column_name'] ?? ''), 64);
        $value = (string) ($ref['primary_key_value'] ?? '');
        if (!($wpdb instanceof wpdb) || '' === $table || '' === $key || '' === $column || '' === $value) {
            return array('success' => false, 'message' => __('The database reference source is missing its connection, table, key, or column.', 'ultracache'));
        }

        $option = $this->is_media_replacement_options_database_ref($ref);
        if ($option) {
            // WordPress options are identified by their name. An ordinary
            // delete/add can change the physical ID without changing the source.
            $name = (string) ($ref['row_identity'] ?? '');
            if ('' !== $name) { $key = 'option_name'; $value = $name; }
            $sql = $wpdb->prepare('SELECT option_id, option_name, option_value AS replacement_value, autoload FROM %i WHERE %i = %s LIMIT 1', $table, $key, $value);
        } else {
            $sql = $wpdb->prepare('SELECT %i AS replacement_value FROM %i WHERE %i = %s LIMIT 1', $column, $table, $key, $value);
        }
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            return array('success' => false, 'message' => __('The database reference source could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error);
        }
        if (empty($rows)) { return array('success' => true, 'exists' => false, 'value' => '', 'optionContext' => null); }
        $row = $rows[0];
        if (!array_key_exists('replacement_value', $row)) {
            return array('success' => false, 'message' => __('The database reference read did not return its value column.', 'ultracache'));
        }
        $current_value = null === $row['replacement_value'] ? '' : (string) $row['replacement_value'];
        $context = $option ? array('valid' => true, 'option_id' => (int) $row['option_id'], 'option_name' => (string) $row['option_name'],
            'option_value' => $current_value, 'autoload' => (string) $row['autoload']) : null;
        return array('success' => true, 'exists' => true, 'value' => $current_value, 'optionContext' => $context);
    }

    private function normalize_media_replacement_slash_escapes($text)
    {
        return (string) preg_replace('~' . preg_quote(chr(92), '~') . '+/~', '/', (string) $text);
    }

    /** A selected image keeps its identity when its query string or text encoding changes. */
    private function get_media_replacement_logical_image_base($fragment)
    {
        $fragment = html_entity_decode((string) $fragment, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = json_decode('"' . $fragment . '"', true);
        if (JSON_ERROR_NONE === json_last_error() && is_string($decoded)) {
            $fragment = $decoded;
        }
        $fragment = $this->normalize_media_replacement_slash_escapes($fragment);
        return (string) preg_replace('/[?#].*$/s', '', $fragment);
    }

    /** Inspect text leaves, including JSON/PHP string encodings, without executing objects or imposing a depth cap. */
    private function media_replacement_database_value_uses_image($value, $fragment)
    {
        $needle = $this->get_media_replacement_logical_image_base($fragment);
        if ('' === $needle) {
            return false;
        }
        $pending = array((string) $value);
        while ($pending) {
            $text = array_pop($pending);
            $normalized = html_entity_decode($this->normalize_media_replacement_slash_escapes($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $matches = 0;
            $this->replace_media_replacement_image_text($normalized, $needle, $needle, $matches);
            if ($matches) { return true; }

            // Decode individual JSON string tokens, so deeply nested data does
            // not depend on a whole-document JSON nesting allowance.
            $length = strlen($text);
            for ($i = 0; $i < $length; $i++) {
                if ('"' !== $text[$i]) {
                    continue;
                }
                $start = $i++;
                while ($i < $length) {
                    if (chr(92) === $text[$i]) {
                        $i += 2;
                        continue;
                    }
                    if ('"' === $text[$i]) {
                        $decoded = json_decode(substr($text, $start, $i - $start + 1), true);
                        if (JSON_ERROR_NONE === json_last_error() && is_string($decoded)) {
                            $pending[] = $decoded;
                        }
                        break;
                    }
                    $i++;
                }
            }
            // PHP serialization describes string lengths explicitly. Reading
            // those leaves also handles reference cycles without unserializing.
            $offset = 0;
            while (preg_match('/s:([0-9]+):"/', $text, $match, PREG_OFFSET_CAPTURE, $offset)) {
                $start = $match[0][1] + strlen($match[0][0]);
                $bytes = (int) $match[1][0];
                if ($bytes < 0 || $bytes > $length - $start - 2) {
                    break;
                }
                $end = $start + $bytes;
                if ('";' !== substr($text, $end, 2)) {
                    $offset = $start;
                    continue;
                }
                $pending[] = substr($text, $start, $bytes);
                $offset = $end + 2;
            }
        }
        return false;
    }

    private function verify_media_replacement_database_ref(array $ref)
    {
        $ref_id       = isset($ref['id']) ? absint($ref['id']) : 0;
        $old_fragment = isset($ref['old_fragment']) ? (string) $ref['old_fragment'] : '';
        $new_fragment = isset($ref['new_fragment']) ? (string) $ref['new_fragment'] : '';

        if ($ref_id <= 0 || '' === $old_fragment) {
            return array('verified' => false, 'message' => __('Invalid planned database replacement row.', 'ultracache'));
        }

        // Verification observes the selected current source; write-time row
        // identity and table admission are not another permission to read it.
        $source = $this->get_media_replacement_database_source($ref);
        if (empty($source['success'])) {
            return array('verified' => false, 'message' => (string) $source['message']);
        }
        $stored_value = (string) $source['value'];
        if ($this->media_replacement_database_value_uses_image($stored_value, $old_fragment)) {
            return array('verified' => false, 'message' => __('The old image reference is still present in the current database value:', 'ultracache') . ' ' . $this->get_media_replacement_logical_image_base($old_fragment));
        }

        if (empty($source['exists']) || '' === $new_fragment || !$this->media_replacement_database_value_uses_image($stored_value, $new_fragment)) {
            return array('verified' => false, 'not_needed' => true, 'message' => __('The selected image reference is no longer present; no verification of a replacement is needed.', 'ultracache'));
        }
        return array('verified' => true, 'message' => '');
    }

    public function verify_media_library_replacement_database_replacements($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }

        $args = is_array($args) ? $args : array();

        $limit = isset($args['limit']) ? absint($args['limit']) : 50;
        $limit = max(10, min(250, $limit));
        $cursor = max(0, absint($args['after_ref_id'] ?? 0));
        $rows  = $this->get_media_replacement_database_verify_rows($limit, $cursor);

        $batch_processed = 0;
        $batch_verified  = 0;
        $batch_not_needed = 0;
        $batch_failed    = 0;

        $errors = array();
        foreach ($rows as $row) {
            $batch_processed++;
            $ref_id = isset($row['id']) ? absint($row['id']) : 0;
            $cursor = max($cursor, $ref_id);
            try { $result = $this->verify_media_replacement_database_ref($row); }
            catch (Throwable $error) { $result = array('verified' => false, 'message' => $error->getMessage()); }
            $verified = !empty($result['verified']);
            $not_needed = !empty($result['not_needed']);
            $message = $verified ? '' : (string) ($result['message'] ?? __('Database replacement verification failed.', 'ultracache'));
            global $wpdb;
            $write_cause = '';
            try { $saved = $this->update_media_replacement_database_verify_ref_result($ref_id, $not_needed ? 'not_needed' : ($verified ? 'verified' : 'verify_failed'), $not_needed ? (string) $result['message'] : $message); }
            catch (Throwable $error) { $saved = false; $write_cause = $error->getMessage(); }
            if (!$saved) {
                $message = __('Database verification result could not be saved.', 'ultracache') . ' ' . ($write_cause ?: (string) $wpdb->last_error);
                $errors[] = $this->record_media_replacement_resource_failure('database-verify', 'database_verify_result_write_failed', $row, array('code' => 'database_verify_result_write_failed', 'message' => $message));
                $batch_failed++;
            } elseif ($not_needed) {
                $batch_not_needed++;
            } elseif ($verified) {
                $batch_verified++;
            } else {
                $errors[] = $this->record_media_replacement_resource_failure('database-verify', 'database_reference_verify_failed', $row, array('code' => 'database_reference_verify_failed', 'message' => $message));
                $batch_failed++;
            }
        }

        // Read actual remaining work, independently of the optional count query.
        $has_more = !empty($this->get_media_replacement_database_verify_rows(1, $cursor));

        $summary = $this->get_media_replacement_database_verify_summary();
        $known = !isset($summary['statisticsAvailable']) || $summary['statisticsAvailable'];
        $total = isset($summary['totalRefs']) ? max(0, (int) $summary['totalRefs']) : 0;
        $pending_verify = isset($summary['pendingVerify']) ? max(0, (int) $summary['pendingVerify']) : 0;
        $verified = isset($summary['verifiedRefs']) ? max(0, (int) $summary['verifiedRefs']) : 0;
        $verify_failed = isset($summary['verifyFailedRefs']) ? max(0, (int) $summary['verifyFailedRefs']) : 0;
        $not_needed = max(0, (int) ($summary['notNeededRefs'] ?? 0));
        $processed = max(0, $total - $pending_verify);
        if (array_key_exists('checked_refs', $args)) {
            $processed = max(0, (int) $args['checked_refs']) + $batch_processed;
            $verify_failed = max(0, (int) ($args['failed_refs'] ?? 0)) + $batch_failed;
            $not_needed = max(0, (int) ($args['not_needed_refs'] ?? 0)) + $batch_not_needed;
            $verified = max(0, $processed - $verify_failed - $not_needed);
            $pending_verify = max(0, $total - $processed);
        }
        $progress = $total > 0 ? min(100, round(($processed / $total) * 100, 1)) : 100;

        if (!empty($errors)) {
            $message = (string) ($errors[0]['message'] ?? __('Database verification failed.', 'ultracache'));
        } elseif (!$known) {
            $message = $has_more ? __('Database verification is continuing through the remaining references; totals are unavailable.', 'ultracache') : __('Database reference checks are complete; totals are unavailable.', 'ultracache');
        } elseif ($has_more) {
            /* translators: 1: verified references, 2: total references. */
            $message = sprintf(__('Media Library replacement database verification is in progress: %1$d of %2$d replacements verified.', 'ultracache'), $verified, $total);
        } else {
            /* translators: 1: verified references, 2: failed references. */
            $message = sprintf(__('Media Library replacement verified %1$d database replacements. Failed: %2$d.', 'ultracache'), $verified, $verify_failed);
        }

        if ($known && $not_needed > 0) $message .= ' ' . sprintf(__('No longer needed: %d.', 'ultracache'), $not_needed);

        return array(
            'success'              => empty($errors),
            'statisticsAvailable'  => $known,
            'errors'               => $errors,
            'message'              => $message,
            'status'               => !empty($errors) ? 'db_verify_failed' : ($has_more ? 'db_verifying' : 'db_verified'),
            'hasMore'              => $has_more,
            'nextCursor'           => $cursor,
            'batchSize'            => $limit,
            'batchProcessedRefs'   => $batch_processed,
            'batchVerifiedRefs'    => $batch_verified,
            'batchNotNeededRefs'   => $batch_not_needed,
            'batchVerifyFailedRefs'=> $batch_failed,
            'referencesFound'      => $known ? $total : null,
            'matchedRefs'          => $known ? $total : null,
            'pendingRefs'          => $known ? (int) ($summary['pendingRefs'] ?? 0) : null,
            'replacedRefs'         => $known ? $verified + (int) ($summary['pendingVerify'] ?? 0) : null,
            'notNeededRefs'        => $known ? $not_needed : null,
            'failedRefs'           => $known ? (int) ($summary['failedRefs'] ?? 0) : null,
            'verifiedRefs'         => $known ? $verified : null,
            'pendingVerifyRefs'    => $known ? $pending_verify : null,
            'verifyFailedRefs'     => $known ? $verify_failed : null,
            'serializedRefs'       => $known ? (int) ($summary['serializedRefs'] ?? 0) : null,
            'jsonRefs'             => $known ? (int) ($summary['jsonRefs'] ?? 0) : null,
            'refsScanned'          => $known ? $processed : null,
            'remainingRefsScan'    => 0,
            'progressPercent'      => $known ? $progress : null,
            'databaseReferencesMatched' => true,
            'databaseReplaced'     => true,
            'databaseVerified'     => !$has_more && empty($errors),
            'nextStep'             => $has_more
                ? __('Continue verifying database replacements in chunks. Do not interrupt this step on large sites.', 'ultracache')
                : __('Next step: run Cleanup Preview, then use Delete Originals only after reviewing the candidates.', 'ultracache'),
        );
    }


    private function update_media_replacement_database_rollback_ref_result($ref_id, $status, $message = '')
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        $ref_id     = absint($ref_id);
        $status     = in_array((string) $status, array('restored', 'rollback_failed', 'not_needed'), true) ? (string) $status : 'rollback_failed';

        if ('' === $refs_table || $ref_id <= 0 || !($wpdb instanceof wpdb)) {
            return false;
        }

        return false !== $wpdb->update(
            $refs_table,
            array(
                'status'        => $status,
                'error_message' => '' !== (string) $message ? wp_strip_all_tags((string) $message) : null,
                'updated_at'    => current_time('mysql', true),
            ),
            array('id' => $ref_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }

    private function get_media_replacement_database_rollback_summary()
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS total_refs, SUM(CASE WHEN status IN (%s, %s, %s) THEN 1 ELSE 0 END) AS pending_rollback, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS restored_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS rollback_failed_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS pending_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS failed_refs, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS not_needed_refs, SUM(serialized) AS serialized_refs, SUM(json_detected) AS json_refs FROM %i WHERE status <> %s',
                'verified',
                'replaced',
                'verify_failed',
                'restored',
                'rollback_failed',
                'pending',
                'failed',
                'not_needed',
                $refs_table,
                'excluded'
            ),
            ARRAY_A
        );

        if (!is_array($row) || '' !== (string) $wpdb->last_error) {
            $message = __('Database rollback statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('rollback-database', 'rollback_database_statistics_read_failed', array(), array('code' => 'rollback_database_statistics_read_failed', 'message' => $message));
            return array_fill_keys(array('totalRefs', 'pendingRollback', 'restoredRefs', 'rollbackFailedRefs', 'pendingRefs', 'failedRefs', 'serializedRefs', 'jsonRefs', 'notNeededRefs'), null) + array('readError' => $message);
        }

        return array(
            'totalRefs'          => is_array($row) && isset($row['total_refs']) ? max(0, (int) $row['total_refs']) : 0,
            'pendingRollback'    => is_array($row) && isset($row['pending_rollback']) ? max(0, (int) $row['pending_rollback']) : 0,
            'notNeededRefs'      => (int) ($row['not_needed_refs'] ?? 0),
            'restoredRefs'       => is_array($row) && isset($row['restored_refs']) ? max(0, (int) $row['restored_refs']) : 0,
            'rollbackFailedRefs' => is_array($row) && isset($row['rollback_failed_refs']) ? max(0, (int) $row['rollback_failed_refs']) : 0,
            'pendingRefs'        => is_array($row) && isset($row['pending_refs']) ? max(0, (int) $row['pending_refs']) : 0,
            'failedRefs'         => is_array($row) && isset($row['failed_refs']) ? max(0, (int) $row['failed_refs']) : 0,
            'serializedRefs'     => is_array($row) && isset($row['serialized_refs']) ? max(0, (int) $row['serialized_refs']) : 0,
            'jsonRefs'           => is_array($row) && isset($row['json_refs']) ? max(0, (int) $row['json_refs']) : 0,
        );
    }

    private function get_media_replacement_database_rollback_groups($limit = 50, $before_group_id = 0)
    {
        global $wpdb;
        $table = $this->get_media_replacement_refs_table_name();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT r.id, r.item_id, r.table_name, r.primary_key_column, r.primary_key_value, r.row_identity, r.column_name, r.old_fragment, r.new_fragment, r.serialized, r.json_detected, r.status, grouped.first_id AS rollback_group_id
             FROM %i r INNER JOIN (
                SELECT table_name, primary_key_column, primary_key_value, row_identity, column_name, MIN(id) AS first_id
                FROM %i WHERE status <> %s
                GROUP BY table_name,primary_key_column,primary_key_value,row_identity,column_name
                HAVING (%d = 0 OR MIN(id) < %d) ORDER BY first_id DESC LIMIT %d
             ) grouped ON grouped.table_name=r.table_name AND grouped.primary_key_column=r.primary_key_column
                AND grouped.primary_key_value=r.primary_key_value AND grouped.row_identity=r.row_identity AND grouped.column_name=r.column_name
             WHERE r.status <> %s ORDER BY grouped.first_id DESC,r.id DESC',
            $table, $table, 'excluded', max(0,(int)$before_group_id),max(0,(int)$before_group_id),max(1,min(251,(int)$limit)), 'excluded'
        ), ARRAY_A);
        if (!is_array($rows) || '' !== (string)$wpdb->last_error) {
            $message = __('Database rollback work could not be read.', 'ultracache') . ' ' . (string)$wpdb->last_error;
            $this->record_media_replacement_resource_failure('rollback-database','rollback_database_items_read_failed',array(),array('code'=>'rollback_database_items_read_failed','message'=>$message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        $groups = array();
        foreach ($rows as $row) { $key = $this->get_media_replacement_database_physical_row_key($row); $groups[$key][] = $row; }
        return array_values($groups);
    }

    /** Update WordPress runtime data after the actual SQL write, without cache-copy approval. */
    private function refresh_media_replacement_row_runtime(array $ref, array $write_result)
    {
        global $wpdb;
        $warnings = array();
        try {
            if ($this->is_media_replacement_options_database_ref($ref)) {
                $option_name = (string) ($write_result['option_name'] ?? $this->get_media_replacement_database_ref_option_name($ref));
                $warnings = array_merge($warnings, $this->invalidate_media_replacement_option_runtime_cache($option_name));
                $this->finalize_media_replacement_option_write($write_result);
            } elseif ((string) $ref['table_name'] === $wpdb->posts && 'ID' === (string) $ref['primary_key_column']) {
                clean_post_cache((int) $ref['primary_key_value']);
            } elseif ((string) $ref['table_name'] === $wpdb->postmeta && 'meta_id' === (string) $ref['primary_key_column']) {
                $post_id = $wpdb->get_var($wpdb->prepare('SELECT post_id FROM %i WHERE meta_id = %d', $wpdb->postmeta, (int) $ref['primary_key_value']));
                if ('' !== (string) $wpdb->last_error) { $warnings[] = array('code' => 'database_runtime_refresh_failed', 'message' => __('Post metadata cache identity could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error); }
                elseif ($post_id) { clean_post_cache((int) $post_id); }
            }
        } catch (Throwable $error) {
            $warnings[] = array('code' => 'database_runtime_refresh_failed', 'message' => $error->getMessage());
        }
        return $warnings;
    }

    private function rollback_media_replacement_database_row_group(array $refs)
    {
        global $wpdb;
        $refs = array_values(array_filter($refs, 'is_array'));
        if (empty($refs)) { return array('results' => array()); }
        $group_key = $this->get_media_replacement_database_physical_row_key($refs[0]);
        $results = array(); $work_refs = array(); $source_warnings = array();
        foreach ($refs as $ref) {
            $id = absint($ref['id'] ?? 0);
            if ($id <= 0 || '' === (string) $ref['old_fragment'] || '' === (string) $ref['new_fragment'] || $ref['old_fragment'] === $ref['new_fragment']) {
                $results[$id] = array('status' => 'rollback_failed', 'message' => __('Invalid planned database rollback reference.', 'ultracache')); continue;
            }
            if (!hash_equals($group_key, $this->get_media_replacement_database_physical_row_key($ref))) {
                $results[$id] = array('status' => 'rollback_failed', 'message' => __('The reference belongs to a different physical database row.', 'ultracache')); continue;
            }
            $work_refs[] = $ref;
        }
        if (!$work_refs) { return array('results' => $results); }
        $base_ref = $work_refs[0];
        $source = $this->get_media_replacement_database_source($base_ref);
        if (empty($source['success'])) {
            $cause = !empty($source['message']) ? (string) $source['message'] : __('The selected database source does not currently exist.', 'ultracache');
            foreach ($work_refs as $ref) { $results[(int) $ref['id']] = array('status' => 'rollback_failed', 'message' => $cause); }
            return array('results' => $results);
        }
        if (empty($source['exists'])) {
            foreach ($work_refs as $ref) $results[(int) $ref['id']] = array('status' => 'not_needed', 'message' => __('The source no longer exists; no reference needs restoring.', 'ultracache'));
            return array('results' => $results);
        }
        $stored = (string) $source['value'];
        // The current physical value supplies its representation. Prepared copies
        // need not agree, and no unrelated reference grants permission to this one.
        $working = $stored; $successful = array(); $already = array();
        foreach ($work_refs as $ref) {
            $id = (int) $ref['id']; $old = (string) $ref['old_fragment']; $new = (string) $ref['new_fragment'];
            if (!$this->media_replacement_database_value_uses_image($working, $new) && !$this->media_replacement_database_value_uses_image($working, $old)) {
                $results[$id] = array('status' => 'not_needed', 'message' => __('The selected image reference is no longer present; the current value was retained.', 'ultracache')); continue;
            }
            $original = $this->get_media_replacement_rollback_original_resource($ref);
            if (empty($original['available'])) {
                $results[$id] = array('status' => 'rollback_failed', 'message' => $original['message'], 'code' => $original['code'], 'resource' => $original['row'] ?? array('id' => $ref['item_id'])); continue;
            }
            $source_warnings[$id] = $original['warnings'];
            if (!$this->media_replacement_database_value_uses_image($working, $new) && $this->media_replacement_database_value_uses_image($working, $old)) {
                $already[$id] = true; $successful[$id] = $ref; continue;
            }
            if (!$this->media_replacement_database_value_uses_image($working, $new)) {
                $results[$id] = array('status' => 'rollback_failed', 'message' => __('This replacement reference is no longer present; other references and the current unrelated value were preserved.', 'ultracache')); continue;
            }
            $built = $this->build_media_replacement_database_value($working, $new, $old);
            if (empty($built['changed'])) { $results[$id] = array('status' => 'rollback_failed', 'message' => (string) $built['message']); continue; }
            $candidate = (string) $built['value'];
            $valid = $this->validate_media_replacement_database_built_value($candidate, $new, $old);
            if (empty($valid['valid'])) { $results[$id] = array('status' => 'rollback_failed', 'message' => (string) $valid['message']); continue; }
            $working = $candidate; $successful[$id] = $ref;
        }
        $warnings = array();
        if ($working !== $stored) {
            $written = $this->compare_and_swap_media_replacement_database_row_value($base_ref, $stored, $working);
            if (empty($written['updated']) && empty($written['unchanged'])) {
                $cause = !empty($written['conflict'])
                    ? __('This database row changed during its write; the current value was retained.', 'ultracache')
                    : ((string) ($written['message'] ?? __('The database row could not be restored.', 'ultracache')) . ' ' . (string) $wpdb->last_error);
                foreach ($successful as $id => $ref) {
                    if (!isset($already[$id])) { $results[$id] = array('status' => 'rollback_failed', 'message' => $cause); unset($successful[$id]); }
                }
            } else {
                // Actual successful SQL is not undone by a diagnostic readback or
                // a missing cache entry. Refresh the WordPress runtime separately.
                $warnings = $this->refresh_media_replacement_row_runtime($base_ref, $written);
            }
        } else { $warnings = $this->refresh_media_replacement_row_runtime($base_ref, array()); }
        foreach ($successful as $id => $ref) {
            if (isset($written['written_value']) && $written['written_value'] !== $working
                && ($this->media_replacement_database_value_uses_image($written['written_value'], $ref['new_fragment'])
                    || !$this->media_replacement_database_value_uses_image($written['written_value'], $ref['old_fragment']))) {
                $message = !empty($written['unchanged']) ? (string) $written['message']
                    : __('WordPress option filters did not restore this selected image reference in the saved value:', 'ultracache') . ' ' . $this->get_media_replacement_logical_image_base($ref['old_fragment']);
                $results[$id] = array('status' => 'rollback_failed', 'message' => $message);
                continue;
            }
            $results[$id] = array('status' => 'restored', 'message' => '', 'already_restored' => isset($already[$id]), 'warnings' => array_merge($source_warnings[$id] ?? array(), $warnings));
        }
        return array('results' => $results);
    }

    public function rollback_media_library_replacement_database_replacements($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) { return array('success'=>false,'message'=>__('Media replacement storage is unavailable.', 'ultracache')); }
        global $wpdb;
        $args = is_array($args) ? $args : array(); $limit = max(1,min(250,(int)($args['limit']??50)));
        $cursor = max(0,(int)($args['before_group_id']??0));
        $groups = $this->get_media_replacement_database_rollback_groups($limit+1,$cursor);
        $more = count($groups)>$limit; $groups = array_slice($groups,0,$limit);
        $processed=0; $restored=0; $not_needed=0; $failed=0; $sync_failed=0; $errors=array(); $warnings=array(); $state_error='';
        foreach ($groups as $group) {
            $cursor = (int)$group[0]['rollback_group_id'];
            $outcome = $this->rollback_media_replacement_database_row_group($group);
            foreach ($group as $ref) {
                $processed++; $id=(int)$ref['id'];
                $result = $outcome['results'][$id] ?? array('status'=>'rollback_failed','message'=>__('No result was returned for the database reference.', 'ultracache'));
                $resource = $result['resource'] ?? array('id'=>$ref['item_id']);
                foreach ((array)($result['warnings']??array()) as $warning) {
                    $warnings[]=$this->record_media_replacement_resource_failure('rollback-database',(string)$warning['code'],$resource,$warning);
                }
                if ('not_needed' === $result['status']) {
                    $ok=$this->update_media_replacement_database_rollback_ref_result($id,'not_needed',(string)$result['message']);
                    $not_needed++;
                } elseif ('restored' === $result['status']) {
                    $ok=$this->update_media_replacement_database_rollback_ref_result($id,'restored','');
                    $restored++;
                } else {
                    $failed++;
                    $detail = sprintf(__('Database reference %1$d in %2$s.%3$s:', 'ultracache'),$id,(string)$ref['table_name'],(string)$ref['column_name']) . ' ' . (string)$result['message'];
                    $error=$this->record_media_replacement_resource_failure('rollback-database','rollback_database_reference_failed',$resource,array('code'=>$result['code']??'rollback_database_reference_failed','message'=>$detail));
                    $errors[]=$error;
                    $ok=$this->update_media_replacement_database_rollback_ref_result($id,'rollback_failed',$error['message']);
                }
                if (!$ok) {
                    $sync_failed++; $state_error=__('Database rollback progress could not be stored.', 'ultracache') . ' ' . (string)$wpdb->last_error;
                    $errors[]=$this->record_media_replacement_resource_failure('rollback-database','rollback_database_progress_write_failed',$resource,array('code'=>'rollback_database_progress_write_failed','message'=>$state_error));
                }
            }
        }
        $summary=$this->get_media_replacement_database_rollback_summary(); $known=empty($summary['readError']);
        $cause=$errors ? $errors[0]['message'] : (string)($args['prior_error']??'');
        $phase_failed=''!==$cause || ($known && !empty($summary['rollbackFailedRefs']));
        return array('success'=>''===$cause,'blocked'=>''!==$cause,'hasMore'=>$more,'cursorGroupId'=>$cursor,
            'message'=>(''!==$cause?$cause.' ':'').sprintf(__('Processed %d database references in this chunk.', 'ultracache'),$processed),
            'status'=>$more?'db_rollback_running':($phase_failed?'db_rollback_failed':'db_rollback_complete'),
            'errors'=>$errors,'warnings'=>$warnings,'batchProcessedRefs'=>$processed,'batchRestoredRefs'=>$restored,'batchNotNeededRefs'=>$not_needed,'batchRollbackFailedRefs'=>$failed,
            'registrySyncFailed'=>$sync_failed,'failureStateWriteError'=>$state_error,'referencesFound'=>$summary['totalRefs']??null,
            'restoredRefs'=>$summary['restoredRefs']??null,'notNeededRefs'=>$summary['notNeededRefs']??null,'pendingRollbackRefs'=>$summary['pendingRollback']??null,'rollbackFailedRefs'=>$summary['rollbackFailedRefs']??null,
            'summaryReadError'=>(string)($summary['readError']??''),'databaseRolledBack'=>$known?!$more&&!$phase_failed:null,
            'progressPercent'=>!$known?null:((int)$summary['totalRefs']>0?round(100*((int)$summary['restoredRefs']+(int)$summary['rollbackFailedRefs']+(int)$summary['notNeededRefs'])/(int)$summary['totalRefs'],1):100));
    }

    private function get_media_replacement_database_preview_summary()
    {
        global $wpdb;

        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' === $refs_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $summary = array(
            'totalRefs'        => 0,
            'pendingRefs'      => 0,
            'replacedRefs'     => 0,
            'verifiedRefs'     => 0,
            'notNeededRefs'    => 0,
            'failedRefs'       => 0,
            'verifyFailedRefs' => 0,
            'restoredRefs'     => 0,
            'rollbackFailedRefs' => 0,
            'excludedRefs'     => 0,
            'serializedRefs'   => 0,
            'jsonRefs'         => 0,
            'plainRefs'        => 0,
            'tables'           => array(),
        );

        $read_error = ''; $rows = null;
        try {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT status, COUNT(*) AS ref_count, SUM(serialized) AS serialized_refs, SUM(json_detected) AS json_refs FROM %i GROUP BY status',
                    $refs_table
                ),
                ARRAY_A
            );

            $read_error = (string) $wpdb->last_error;
        } catch (Throwable $error) { $read_error = $error->getMessage(); }
        if (!is_array($rows) || '' !== $read_error) {
            $message = __('Database replacement statistics are unavailable.', 'ultracache') . ' ' . $read_error;
            $this->record_media_replacement_resource_failure('database-statistics', 'database_statistics_read_failed', array(), array('code' => 'database_statistics_read_failed', 'message' => $message));
            return array_fill_keys(array_keys($summary), null) + array('statisticsAvailable' => false, 'tableStatisticsAvailable' => false);
        }
        $summary['statisticsAvailable'] = true;
        foreach ((array) $rows as $row) {
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count  = isset($row['ref_count']) ? max(0, (int) $row['ref_count']) : 0;
            if ('excluded' === $status) {
                $summary['excludedRefs'] += $count;
                continue;
            }

            $summary['totalRefs'] += $count;
            if ('pending' === $status) {
                $summary['pendingRefs'] += $count;
            } elseif (in_array($status, array('replaced', 'applied', 'verified'), true)) {
                $summary['replacedRefs'] += $count;
                if ('verified' === $status) {
                    $summary['verifiedRefs'] += $count;
                }
            } elseif ('not_needed' === $status) {
                $summary['notNeededRefs'] += $count;
            } elseif ('restored' === $status) {
                $summary['restoredRefs'] += $count;
            } elseif (in_array($status, array('failed', 'verify_failed', 'rollback_failed'), true)) {
                $summary['failedRefs'] += $count;
                if ('verify_failed' === $status) {
                    $summary['verifyFailedRefs'] += $count;
                }
                if ('rollback_failed' === $status) {
                    $summary['rollbackFailedRefs'] += $count;
                }
            }
            $summary['serializedRefs'] += isset($row['serialized_refs']) ? max(0, (int) $row['serialized_refs']) : 0;
            $summary['jsonRefs']       += isset($row['json_refs']) ? max(0, (int) $row['json_refs']) : 0;
        }

        $summary['plainRefs'] = max(0, (int) $summary['totalRefs'] - (int) $summary['serializedRefs'] - (int) $summary['jsonRefs']);

        $read_error = ''; $table_rows = null;
        try {
            $table_rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT table_name, COUNT(*) AS ref_count FROM %i WHERE status <> %s GROUP BY table_name ORDER BY ref_count DESC, table_name ASC',
                    $refs_table,
                    'excluded'
                ),
                ARRAY_A
            );

            $read_error = (string) $wpdb->last_error;
        } catch (Throwable $error) { $read_error = $error->getMessage(); }
        $summary['tableStatisticsAvailable'] = is_array($table_rows) && '' === $read_error;
        if (!$summary['tableStatisticsAvailable']) {
            $summary['tables'] = null;
            $message = __('Database replacement table statistics are unavailable.', 'ultracache') . ' ' . $read_error;
            $this->record_media_replacement_resource_failure('database-table-statistics', 'database_table_statistics_read_failed', array(), array('code' => 'database_table_statistics_read_failed', 'message' => $message));
            return $summary;
        }
        foreach ($table_rows as $row) {
            $table_name = isset($row['table_name']) ? $this->sanitize_media_replacement_db_identifier((string) $row['table_name'], 191) : '';
            $count      = isset($row['ref_count']) ? max(0, (int) $row['ref_count']) : 0;
            if ('' === $table_name || $count <= 0) {
                continue;
            }
            $summary['tables'][] = array(
                'table' => $table_name,
                'count' => $count,
            );
        }

        return $summary;
    }

    private function get_media_replacement_database_preview_rows($limit = 200, $offset = 0)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $refs_table  = $this->get_media_replacement_refs_table_name();
        $limit       = max(1, min(500, absint($limit)));
        $offset      = max(0, absint($offset));

        if ('' === $items_table || '' === $refs_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT r.id, r.item_id, r.table_name, r.primary_key_column, r.primary_key_value, r.column_name, r.old_fragment, r.new_fragment, r.serialized, r.json_detected, r.status, r.error_message, i.attachment_id, i.old_relative_path, i.new_relative_path FROM %i r LEFT JOIN %i i ON r.item_id = i.id WHERE r.status <> %s ORDER BY r.id ASC LIMIT %d OFFSET %d',
                $refs_table,
                $items_table,
                'excluded',
                $limit,
                $offset
            ),
            ARRAY_A
        );

        $items = array();
        foreach ((array) $rows as $row) {
            $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
            $title = $attachment_id > 0 ? get_the_title($attachment_id) : '';
            $title = is_string($title) && '' !== $title ? $title : sprintf(
                /* translators: %d: attachment ID. */
                __('Attachment #%d', 'ultracache'),
                $attachment_id
            );

            $items[] = array(
                'id'               => isset($row['id']) ? absint($row['id']) : 0,
                'itemId'           => isset($row['item_id']) ? absint($row['item_id']) : 0,
                'attachmentId'     => $attachment_id,
                'title'            => $title,
                'oldRelativePath'  => isset($row['old_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['old_relative_path']), '/') : '',
                'newRelativePath'  => isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '',
                'tableName'        => isset($row['table_name']) ? $this->sanitize_media_replacement_db_identifier((string) $row['table_name'], 191) : '',
                'primaryKeyColumn' => isset($row['primary_key_column']) ? $this->sanitize_media_replacement_db_identifier((string) $row['primary_key_column'], 64) : '',
                'primaryKeyValue'  => isset($row['primary_key_value']) ? substr(sanitize_text_field((string) $row['primary_key_value']), 0, 191) : '',
                'rowIdentity'      => isset($row['row_identity']) ? substr((string) $row['row_identity'], 0, 191) : '',
                'columnName'       => isset($row['column_name']) ? $this->sanitize_media_replacement_db_identifier((string) $row['column_name'], 64) : '',
                'oldFragment'      => isset($row['old_fragment']) ? wp_strip_all_tags((string) $row['old_fragment']) : '',
                'newFragment'      => isset($row['new_fragment']) ? wp_strip_all_tags((string) $row['new_fragment']) : '',
                'serialized'       => !empty($row['serialized']),
                'jsonDetected'     => !empty($row['json_detected']),
                'status'           => isset($row['status']) ? sanitize_key((string) $row['status']) : 'pending',
                'errorMessage'     => isset($row['error_message']) ? wp_strip_all_tags((string) $row['error_message']) : '',
            );
        }

        return $items;
    }

    public function get_media_library_replacement_database_replacement_preview($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables are not available.', 'ultracache'),
            );
        }

        $args = is_array($args) ? $args : array();
        $issue_confirmation_token = !array_key_exists('issue_confirmation_token', $args) || !empty($args['issue_confirmation_token']);

        $limit  = isset($args['limit']) ? absint($args['limit']) : 200;
        $offset = isset($args['offset']) ? absint($args['offset']) : 0;
        $limit  = max(1, min(500, $limit));
        $offset = max(0, $offset);

        $duplicates_removed = $this->deduplicate_media_replacement_database_reference_rows();
        $summary = $this->get_media_replacement_database_preview_summary();
        if (empty($summary)) {
            return array(
                'success' => false,
                'message' => __('Database replacement preview is not available for the current Media Library replacement workflow.', 'ultracache'),
                'hasReplacementPreview' => false,
            );
        }

        $known = !isset($summary['statisticsAvailable']) || $summary['statisticsAvailable'];
        $summary['duplicateRefsSkipped'] = (int) $duplicates_removed;
        $total = isset($summary['totalRefs']) ? max(0, (int) $summary['totalRefs']) : 0;
        $pending_refs = isset($summary['pendingRefs']) ? max(0, (int) $summary['pendingRefs']) : 0;
        $verified_refs = isset($summary['verifiedRefs']) ? max(0, (int) $summary['verifiedRefs']) : 0;
        $not_needed_refs = max(0, (int) ($summary['notNeededRefs'] ?? 0));
        $verify_failed_refs = isset($summary['verifyFailedRefs']) ? max(0, (int) $summary['verifyFailedRefs']) : 0;
        $restored_refs = isset($summary['restoredRefs']) ? max(0, (int) $summary['restoredRefs']) : 0;
        $rollback_failed_refs = isset($summary['rollbackFailedRefs']) ? max(0, (int) $summary['rollbackFailedRefs']) : 0;
        $replaced_refs = isset($summary['replacedRefs']) ? max(0, (int) $summary['replacedRefs']) : 0;
        $pending_verify_refs = max(0, $replaced_refs - $verified_refs);
        $items = $this->get_media_replacement_database_preview_rows($limit, $offset);
        $has_more = $known ? ($offset + count($items)) < $total : !empty($this->get_media_replacement_database_preview_rows(1, $offset + count($items)));
        $database_replaced = $total > 0 && 0 === $pending_refs;

        if ($pending_refs > 0) {
            $next_step = __('Next step: apply database replacements in chunks with serialized-aware handling. Site content has not been changed yet.', 'ultracache');
            $message = sprintf(
                /* translators: %d: database reference count. */
                __('Media Library replacement database replacement preview is ready with %d planned changes. No database content was changed.', 'ultracache'),
                $total
            );
        } elseif ($pending_verify_refs > 0) {
            $next_step = __('Next step: verify replaced database references before rollback/cleanup planning.', 'ultracache');
            $message = sprintf(
                /* translators: %d: database reference count. */
                __('Media Library replacement has applied %d database replacements. Verification is still pending for some rows.', 'ultracache'),
                $replaced_refs
            );
        } elseif ($verify_failed_refs > 0) {
            $next_step = __('Review failed database verification rows before cleanup. Verify does not repair or modify site content.', 'ultracache');
            $message = sprintf(
                /* translators: %d: failed verification count. */
                __('Media Library replacement verification found %d database row that still needs attention.', 'ultracache'),
                $verify_failed_refs
            );
        } elseif ($rollback_failed_refs > 0) {
            $next_step = __('Review rollback failures before cleanup. Original files should remain in place.', 'ultracache');
            $message = sprintf(
                /* translators: %d: failed rollback count. */
                __('Media Library replacement database rollback found %d row that still needs attention.', 'ultracache'),
                $rollback_failed_refs
            );
        } elseif ($total > 0 && $restored_refs + $not_needed_refs === $total) {
            $next_step = __('Database reference rollback is complete. Original files and attachment metadata still remain; cleanup should not run yet.', 'ultracache');
            $message = sprintf(
                /* translators: %d: restored database reference count. */
                __('Media Library replacement has restored %d database references.', 'ultracache'),
                $restored_refs
            );
        } elseif ($total > 0) {
            $next_step = __('Next step: run Cleanup Preview, then use Delete Originals only after reviewing the candidates.', 'ultracache');
            $message = sprintf(
                /* translators: %d: verified database reference count. */
                __('Media Library replacement has verified %d database replacements.', 'ultracache'),
                $verified_refs
            );
        } else {
            $next_step = __('No database replacements are pending for this workflow. The next step is verification/cleanup planning, not DB replacement.', 'ultracache');
            $message = __('Media Library replacement database replacement preview found no old image references to apply. No database content changes are needed for this workflow.', 'ultracache');
        }

        if ($known && $not_needed_refs > 0) $message .= ' ' . sprintf(__('No longer needed: %d.', 'ultracache'), $not_needed_refs);

        if (!$known) {
            $message = __('Database replacement rows are available; their statistics could not be read. See Error History.', 'ultracache');
            $next_step = __('The selected database replacement action remains available.', 'ultracache');
        }

        $response = array(
            'success'               => true,
            'message'               => $message,
            'hasReplacementPreview' => true,
            'statisticsAvailable'   => $known,
            'summary'               => $summary,
            'items'                 => $items,
            'limit'                 => $limit,
            'offset'                => $offset,
            'returned'              => count($items),
            'hasMore'               => $has_more,
            'nextOffset'            => $has_more ? $offset + count($items) : $offset,
            'previousOffset'        => max(0, $offset - $limit),
            'databasePreviewOnly'   => !$database_replaced,
            'databaseReplaced'      => $known ? ($database_replaced) : null,
            'databaseVerified'      => $known ? ($total > 0 && $verified_refs + $not_needed_refs === $total) : null,
            'databaseRolledBack'    => $known ? ($total > 0 && $restored_refs + $not_needed_refs === $total) : null,
            'nextStep'              => $next_step,
        );

        return $this->add_media_replacement_confirmation_token_to_response($response, 'database_apply', $issue_confirmation_token);
    }

}
