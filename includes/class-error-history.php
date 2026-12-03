<?php
/** Persistent dashboard messages, loaded by reporting paths or the admin REST API. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Error_History
{
    private static $ready = array();
    private static $record_error = '';
    private static $recovery_tables = array();
    private static $legacy_message_capacity = array();

    const CLEANUP_HOOK = 'ultracache_dashboard_messages_cleanup';

    private static function retention_seconds()
    {
        return array('1h' => 3600, '12h' => 43200, '24h' => 86400, '7d' => 604800)[ultracache_dashboard_messages_retention()] ?? 0;
    }

    /** Only the selected history policy schedules work; no cache/job cleanup. */
    public static function reconcile_cleanup()
    {
        $scheduled = wp_next_scheduled(self::CLEANUP_HOOK);
        if (!self::retention_seconds()) {
            if ($scheduled) { ultracache_clear_owned_scheduled_hook(self::CLEANUP_HOOK); }
            return;
        }
        if (!$scheduled) { ultracache_schedule_owned_event(time(), self::CLEANUP_HOOK, array(), 'hourly'); }
    }

    public static function cleanup()
    {
        $seconds = self::retention_seconds();
        if (!$seconds) { return true; }
        if (!self::ensure_table()) { return false; }
        global $wpdb;
        $ok = false !== $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE last_seen <= %d', self::table(), time() - $seconds));
        if (!$ok) { self::$record_error = (string) $wpdb->last_error; }
        return $ok;
    }

    private static function table()
    {
        global $wpdb;
        return $wpdb->prefix . 'ultracache_errors';
    }

    public static function ensure_table()
    {
        if (!ultracache_dashboard_messages_enabled()) { return false; }
        global $wpdb;
        $table = self::table();
        if (isset(self::$ready[$table])) { return true; }
        if ('2' !== (string) get_option('ultracache_errors_db_version', '')) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
            // A usable old table can still accept independent diagnostics when
            // schema maintenance fails. Its version remains pending for retry.
            if ($exists) { self::$ready[$table] = true; }
            $migration_error = '';
            $collate = ultracache_sql_charset_collate();
            try {
                if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
                    throw new RuntimeException('The WordPress database-upgrade helper could not be loaded.');
                }
                dbDelta("CREATE TABLE {$table} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                event_key char(64) NOT NULL,
                source varchar(80) NOT NULL DEFAULT '',
                code varchar(100) NOT NULL DEFAULT '',
                message longtext NOT NULL,
                context longtext NULL,
                retry longtext NULL,
                occurrences bigint(20) unsigned NOT NULL DEFAULT 1,
                first_seen bigint(20) unsigned NOT NULL,
                last_seen bigint(20) unsigned NOT NULL,
                resolved_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY event_key (event_key),
                KEY last_seen (last_seen, id),
                KEY resolved_at (resolved_at)
                ) {$collate};");
                $migration_error = (string) $wpdb->last_error;
            } catch (\Throwable $error) { $migration_error = $error->getMessage(); }
            if (!$exists && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                self::$record_error = $migration_error ?: 'Error History table creation did not complete.';
                return false;
            }
            self::$ready[$table] = true;
            $column = $wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'message'), ARRAY_A);
            if ('longtext' === strtolower((string) ($column['Type'] ?? ''))) {
                unset(self::$legacy_message_capacity[$table]);
                update_option('ultracache_errors_db_version', '2', false);
                self::resolve_key('history-schema-upgrade:' . $table);
            } else {
                $migration_error = $migration_error ?: ((string) $wpdb->last_error ?: 'The complete-message column upgrade did not complete.');
                $capacity = self::message_column_capacity($table);
                // TEXT's actual SQL storage capacity, only after a failed
                // upgrade. Never acknowledge a native truncation as delivery.
                if (null === $capacity && 'text' === strtolower((string) ($column['Type'] ?? ''))) { $capacity = 65535.0; }
                if (null !== $capacity) { self::$legacy_message_capacity[$table] = $capacity; }
                self::record('error_history', 'schema_upgrade_failed', $migration_error,
                    array('stage' => 'schema_upgrade', 'detail' => 'Existing message column: ' . (string) ($column['Type'] ?? 'unavailable')),
                    array(), 'history-schema-upgrade:' . $table);
            }
        }
        self::$ready[$table] = true;
        return true;
    }

    private static function message_column_capacity($table)
    {
        global $wpdb;
        $capacity = $wpdb->get_var($wpdb->prepare(
            'SELECT CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, 'message'
        ));
        return is_numeric($capacity) && (float) $capacity > 0 ? (float) $capacity : null;
    }

    /** Keep diagnostic text, never request bodies, settings or authentication headers. */
    private static function text($value)
    {
        return sanitize_textarea_field(preg_replace('/\b(password|secret|token|nonce|authorization)(\s*[=:]\s*)[^\s&]+/i', '$1$2[redacted]', (string) $value));
    }

    public static function record($source, $code, $message, array $context = array(), array $retry = array(), $key = '', $once = false, $occurred_at = 0, $occurrences = null, $last_occurred_at = 0)
    {
        // Intentional discard is an acknowledged delivery, never a work failure.
        if (!ultracache_dashboard_messages_enabled()) { self::$record_error = ''; return true; }
        $seconds = self::retention_seconds();
        if ($seconds && $occurred_at > 0 && max($occurred_at, $last_occurred_at) <= time() - $seconds) { self::$record_error = ''; return true; }
        global $wpdb;
        // Logging performs its own SQL. Callers must still see the outcome of
        // the operation being reported, including a failed write's last_error.
        $database = is_object($wpdb) ? $wpdb : null;
        $operation = array();
        if ($database) {
            foreach (array('last_error', 'last_query', 'last_result', 'rows_affected', 'insert_id', 'num_rows') as $field) {
                $operation[$field] = $database->$field;
            }
            $database->last_error = '';
        }
        self::$record_error = '';
        try {
            $stored = self::store_record($source, $code, $message, $context, $retry, $key, $once, $occurred_at, $occurrences, $last_occurred_at);
            if (!$stored && '' === self::$record_error) {
                self::$record_error = $database && '' !== $database->last_error ? $database->last_error : 'Error History could not store the diagnostic entry.';
            }
            return $stored;
        } catch (\Throwable $error) {
            // Diagnostics must not interrupt the operation being reported.
            self::$record_error = $error->getMessage();
            return false;
        } finally {
            foreach ($operation as $field => $value) {
                $database->$field = $value;
            }
        }
    }

    public static function get_record_error()
    {
        return self::$record_error;
    }

    private static function store_record($source, $code, $message, array $context, array $retry, $key, $once, $occurred_at, $occurrences, $last_occurred_at)
    {
        $source = sanitize_key($source);
        $code = sanitize_key($code);
        $message = self::text($message);
        if ('' === $message || !self::ensure_table()) { return false; }
        $table = self::table();
        if (isset(self::$legacy_message_capacity[$table]) && strlen($message) > self::$legacy_message_capacity[$table]) {
            // Another request may already have completed the real upgrade.
            $capacity = self::message_column_capacity($table);
            if (null !== $capacity) { self::$legacy_message_capacity[$table] = $capacity; }
            if (strlen($message) > self::$legacy_message_capacity[$table]) {
                self::$record_error = sprintf('Error History schema upgrade is still incomplete: the existing database column cannot store this %d-byte message completely. It was not acknowledged or truncated.', strlen($message));
                return false;
            }
        }
        $clean = array();
        foreach (array('url', 'route', 'action', 'reason', 'source', 'job_id', 'language', 'attachment_id', 'source_kind', 'source_identity', 'format', 'requested_format', 'stage', 'detail', 'file', 'operation', 'elapsedMs', 'connectTimeoutMs', 'readTimeoutMs', 'phpSapi', 'keyCount', 'keyHash', 'groupHash') as $name) {
            if (isset($context[$name]) && is_scalar($context[$name])) { $clean[$name] = self::text($context[$name]); }
        }
        if (isset($context['conflict']) && is_array($context['conflict'])) {
            $conflict = array_filter(array_intersect_key($context['conflict'], array_flip(array(
                'group', 'offset', 'length', 'other_group', 'other_offset', 'other_length'))), 'is_scalar');
            $clean['conflict'] = array_map(static fn($value) => is_int($value) ? $value : self::text($value), $conflict);
        }
        if (isset($context['severity'])) { $clean['severity'] = self::severity($context['severity']); }
        $context_json = wp_json_encode($clean, JSON_UNESCAPED_SLASHES);
        $identity = $clean;
        if ('' === $key && 'filesystem' === $source && isset($clean['detail'])) {
            $detail = json_decode($clean['detail'], true);
            if (is_array($detail) && isset($detail['native_error']) && is_string($detail['native_error'])) {
                // A PHP SFTP handle changes on reconnection, not the file or
                // failure. Normalize only its URI authority in the identity;
                // retain the complete latest native warning in stored Details.
                $normalized = preg_replace('~(ssh2\.sftp://)Resource id #[0-9]+(?=/)~', '${1}[resource]', $detail['native_error'], -1, $handles);
                if ($handles) {
                    $detail['native_error'] = $normalized;
                    $identity['detail'] = wp_json_encode($detail);
                }
            }
        }
        $key = hash('sha256', '' !== $key ? $key : $source . '|' . $code . '|' . $message . '|' . wp_json_encode($identity, JSON_UNESCAPED_SLASHES));
        global $wpdb;
        $now = $occurred_at > 0 ? min(time(), (int) $occurred_at) : time();
        // Legacy deliveries and terminal job notifications remain idempotent.
        $update = $once ? 'event_key = VALUES(event_key)' : 'message = VALUES(message), context = VALUES(context), retry = VALUES(retry), occurrences = occurrences + VALUES(occurrences), first_seen = LEAST(first_seen, VALUES(first_seen)), last_seen = GREATEST(last_seen, VALUES(last_seen)), resolved_at = 0';
        $count = !$once && null !== $occurrences ? max(1, (int) $occurrences) : 1;
        $last = !$once && null !== $occurrences && $last_occurred_at > 0 ? max($now, min(time(), (int) $last_occurred_at)) : $now;
        if ($once && null !== $occurrences) {
            $count = max(1, (int) $occurrences);
            $last = $last_occurred_at > 0 ? max($now, min(time(), (int) $last_occurred_at)) : $now;
            // The producer sends a cumulative count for this event. Retried or
            // older deliveries cannot double-count, roll back, or reopen it.
            $update = 'resolved_at = IF(VALUES(occurrences) > occurrences, 0, resolved_at), first_seen = LEAST(first_seen, VALUES(first_seen)), last_seen = GREATEST(last_seen, VALUES(last_seen)), occurrences = GREATEST(occurrences, VALUES(occurrences))';
        }
        $written = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (event_key, source, code, message, context, retry, occurrences, first_seen, last_seen) VALUES (%s,%s,%s,%s,%s,%s,%d,%d,%d) ON DUPLICATE KEY UPDATE {$update}",
            self::table(), $key, $source, $code, $message, $context_json, wp_json_encode($retry), $count, $now, $last
        ));
        return false !== $written;
    }

    public static function resolve_key($key)
    {
        if (!ultracache_dashboard_messages_enabled()) { return true; }
        try {
            if (!self::ensure_table()) { return false; }
            global $wpdb;
            return false !== $wpdb->update(self::table(), array('resolved_at' => time()), array('event_key' => hash('sha256', $key)));
        } catch (\Throwable $error) { return false; }
    }

    /** Resolve only stored entries for the exact retry resource after real recovery. */
    public static function resolve_retry_resource($source, $code, array $retry)
    {
        if (!ultracache_dashboard_messages_enabled()) { return true; }
        global $wpdb;
        $operation = array();
        foreach (array('last_error', 'last_query', 'last_result', 'rows_affected', 'insert_id', 'num_rows') as $field) {
            $operation[$field] = $wpdb->$field;
        }
        self::$record_error = '';
        try {
            $table = self::table();
            // Inspect actual storage, not a schema-option receipt. Recovery never
            // creates a diagnostic table or makes it a prerequisite for purge.
            if (!isset(self::$ready[$table])) {
                if (!array_key_exists($table, self::$recovery_tables)) {
                    $wpdb->last_error = '';
                    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                    if ('' === $wpdb->last_error) { self::$recovery_tables[$table] = null !== $found; }
                }
                if (array_key_exists($table, self::$recovery_tables) && !self::$recovery_tables[$table]) { return true; }
                // If metadata lookup is unavailable, still try the actual rows.
            }
            $encoded = wp_json_encode($retry);
            if (!is_string($encoded)) { return false; }
            $wpdb->last_error = '';
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, retry FROM %i WHERE source = %s AND code = %s AND resolved_at = 0 AND retry = %s',
                self::table(), sanitize_key($source), sanitize_key($code), $encoded
            ), ARRAY_A);
            if (!is_array($rows) || '' !== $wpdb->last_error) {
                self::$record_error = $wpdb->last_error ?: 'Error History could not read recovery entries.';
                return false;
            }
            $ids = array();
            foreach ($rows as $row) {
                // Database text collations may ignore case; URL paths do not.
                if (json_decode((string) $row['retry'], true) === $retry) { $ids[] = (int) $row['id']; }
            }
            if (empty($ids)) { return true; }
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $written = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET resolved_at = %d WHERE id IN ({$placeholders}) AND resolved_at = 0",
                array_merge(array(self::table(), time()), $ids)
            ));
            if (false === $written) { self::$record_error = $wpdb->last_error ?: 'Error History could not save recovery.'; }
            return false !== $written;
        } catch (\Throwable $error) {
            self::$record_error = $error->getMessage();
            return false;
        } finally {
            foreach ($operation as $field => $value) { $wpdb->$field = $value; }
        }
    }

    public static function capture_rest_response($response, $request)
    {
        if (!ultracache_dashboard_messages_enabled()) { return; }
        $route = $request->get_route();
        if (0 === strpos($route, '/ultracache/v1/errors') || !current_user_can('manage_options') || !($response instanceof WP_HTTP_Response)) { return; }
        $data = $response->get_data();
        if (!is_array($data)) { return; }
        if ('failed' === ($data['job']['status'] ?? '')) {
            self::record_job($data['job']);
        } elseif (202 === $response->get_status() && !empty($data['pending'])) {
            self::record('rest', 'request_pending', $data['message'] ?? __('The requested operation is pending completion.', 'ultracache'), array('route' => $route, 'severity' => 'info'));
        } elseif ($response->get_status() >= 400 || (isset($data['success']) && false === $data['success']
            && !(isset($data['applicable']) && false === $data['applicable'] && !empty($data['skipped'])))) {
            self::record('rest', $data['code'] ?? 'request_failed', $data['message'] ?? __('UltraCache request failed.', 'ultracache'), array('route' => $route));
        }
    }

    public static function record_job(array $job)
    {
        if (!ultracache_dashboard_messages_enabled()) { return; }
        if ('failed' !== ($job['status'] ?? '')) { return; }
        $context = array('action' => $job['action'] ?? '', 'job_id' => $job['id'] ?? '');
        if (!empty($job['params']['language'])) { $context['language'] = (string) $job['params']['language']; }
        self::record('dashboard_job', 'action_job_failed', $job['message'] ?? __('Dashboard task failed.', 'ultracache'), $context, array(), 'job:' . ($job['id'] ?? ''), true,
            max(0, (int) ($job['finishedAt'] ?? $job['updatedAt'] ?? 0)));
    }

    private static function severity($value)
    {
        return in_array($value, array('info', 'success', 'warning', 'error'), true) ? $value : 'error';
    }

    /** Filter canonical scalar context metadata without a new database/schema requirement. */
    private static function severity_where($levels)
    {
        if (null === $levels || 'all' === $levels) { return '1=1'; }
        global $wpdb;
        $selected = explode(',', (string) $levels);
        $warning = $wpdb->prepare('LOCATE(%s, context) > 0', '"severity":"warning"');
        $conditions = array();
        if (in_array('warning', $selected, true)) { $conditions[] = $warning; }
        if (in_array('error', $selected, true)) {
            // Legacy error rows have no severity. JSON strings inside detail
            // escape their quotes and cannot match these scalar key/value bytes.
            $conditions[] = '(context IS NULL OR (NOT (' . $warning . ') AND '
                . $wpdb->prepare('LOCATE(%s, context) = 0 AND LOCATE(%s, context) = 0', '"severity":"info"', '"severity":"success"') . '))';
        }
        return $conditions ? '(' . implode(' OR ', $conditions) . ')' : '0=1';
    }

    public static function request(WP_REST_Request $request)
    {
        if (!ultracache_dashboard_messages_enabled()) {
            return array('success' => true, 'disabled' => true, 'items' => array(), 'page' => 1, 'pages' => 1, 'total' => 0, 'allTotal' => 0, 'open' => 0);
        }
        if (!self::ensure_table()) { return new WP_Error('error_history_unavailable', __('Error history storage is unavailable.', 'ultracache'), array('status' => 500)); }
        global $wpdb;
        $table = self::table();
        if ('GET' === $request->get_method()) {
            if (!self::cleanup()) { return self::storage_error(); }
            $export = rest_sanitize_boolean($request->get_param('export'));
            $where = self::severity_where($export ? 'all' : $request->get_param('levels'));
            $all_total = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
            if (null === $all_total || '' !== (string) $wpdb->last_error) { return self::storage_error(); }
            $total = '1=1' === $where ? $all_total : $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$where}", $table));
            if (null === $total || '' !== (string) $wpdb->last_error) { return self::storage_error(); }
            $total = (int) $total;
            $pages = max(1, (int) ceil($total / 10));
            $page = $export ? 1 : max(1, min($pages, (int) $request->get_param('page')));
            $query = $wpdb->prepare("SELECT * FROM %i WHERE {$where} ORDER BY last_seen DESC, id DESC", $table);
            if (!$export) { $query .= $wpdb->prepare(' LIMIT 10 OFFSET %d', ($page - 1) * 10); }
            $rows = $wpdb->get_results($query, ARRAY_A);
            if (!is_array($rows) || '' !== (string) $wpdb->last_error) { return self::storage_error(); }
            $items = array();
            foreach ($rows as $row) {
                $context = json_decode($row['context'], true) ?: array();
                $items[] = array('id' => (int) $row['id'], 'source' => $row['source'], 'code' => $row['code'], 'message' => $row['message'], 'context' => $context, 'severity' => self::severity($context['severity'] ?? 'error'), 'occurrences' => (int) $row['occurrences'], 'firstSeen' => (int) $row['first_seen'], 'lastSeen' => (int) $row['last_seen'], 'resolvedAt' => (int) $row['resolved_at'], 'retryable' => in_array(json_decode($row['retry'], true)['type'] ?? '', array('media_reference', 'warm_discovery', 'media_queue_source', 'media_page_publication'), true));
            }
            $open = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE resolved_at = 0 AND {$where}", $table));
            if (null === $open || '' !== (string) $wpdb->last_error) { return self::storage_error(); }
            return ultracache_redact_complete_diagnostic_report(array('success' => true, 'items' => $items, 'page' => $page, 'pages' => $pages, 'total' => $total, 'allTotal' => (int) $all_total, 'open' => (int) $open));
        }
        $operation = $request->get_param('operation');
        if ('report' === $operation) {
            $id = sanitize_text_field((string) $request->get_param('eventId'));
            if ('' === $id || '' === trim((string) $request->get_param('message'))) { return new WP_Error('error_report_invalid', __('An error message and event ID are required.', 'ultracache'), array('status' => 400)); }
            $diagnostic = 'diagnostic' === $request->get_param('kind');
            $severity = self::severity($request->get_param('severity'));
            $context = array('severity' => $severity);
            if ($diagnostic) { $context['action'] = (string) $request->get_param('context'); }
            $ok = self::record($diagnostic ? 'admin_diagnostic' : 'admin_toast', $diagnostic ? 'caught_admin_error' : $severity . '_toast', (string) $request->get_param('message'), $context, array(), 'toast:' . $id, true, absint($request->get_param('occurredAt')), $diagnostic ? $request->get_param('occurrences') : null, absint($request->get_param('lastOccurredAt')));
        } elseif ('clear' === $operation) {
            // History only. Never reset settings, media jobs, cache files or dependency records.
            $ok = false !== $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
        } elseif (in_array($operation, array('reset', 'retry'), true)) {
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $table, absint($request->get_param('id'))), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return self::storage_error(); }
            if (!$row) { return new WP_Error('error_not_found', __('Error entry was not found.', 'ultracache'), array('status' => 404)); }
            if ('retry' === $operation) {
                $retry = json_decode($row['retry'], true);
                if ('media_page_publication' === ($retry['type'] ?? '')) {
                    $result = Ultra_Cache_Media_Converter::get_instance()->retry_failed_media_page_publication($retry);
                } elseif ('media_queue_source' === ($retry['type'] ?? '')) {
                    $result = Ultra_Cache_Media_Converter::get_instance()->retry_failed_media_queue_source($retry);
                } elseif ('media_reference' === ($retry['type'] ?? '')) {
                    $result = Ultra_Cache_Media_Converter::get_instance()->retry_failed_media_page_reference($retry);
                } elseif ('warm_discovery' === ($retry['type'] ?? '')) {
                    $result = Ultra_Cache_Engine::get_instance()->retry_warm_discovery_source($retry);
                } else {
                    return new WP_Error('error_retry_unavailable', __('Repeat the original action to retry this error.', 'ultracache'), array('status' => 400));
                }
                if (is_wp_error($result)) {
                    $context = json_decode($row['context'], true) ?: array();
                    $context['detail'] = self::text($result->get_error_message());
                    $wpdb->query($wpdb->prepare('UPDATE %i SET resolved_at = 0, last_seen = %d, occurrences = GREATEST(occurrences, %d), context = %s WHERE id = %d', $table, time(), (int) $row['occurrences'] + 1, wp_json_encode($context), (int) $row['id']));
                    return $result;
                }
            }
            $ok = false !== $wpdb->update($table, array('resolved_at' => time()), array('id' => (int) $row['id']));
        } else {
            return new WP_Error('error_operation_invalid', __('Unknown error history action.', 'ultracache'), array('status' => 400));
        }
        if (!$ok && 'report' === $operation && '' !== self::$record_error) {
            return new WP_Error('error_history_write_failed', self::$record_error, array('status' => 500));
        }
        return $ok ? array_merge(array('success' => true), isset($result) && is_array($result) ? array('result' => $result) : array()) : self::storage_error();
    }

    private static function storage_error()
    {
        return new WP_Error('error_history_write_failed', __('Error history could not be read or saved.', 'ultracache'), array('status' => 500));
    }
}
