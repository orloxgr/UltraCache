<?php
if (!defined('ABSPATH')) {
    exit;
}

class Ultra_Cache_Action_Queue_Storage_Exception extends RuntimeException
{
}

trait Ultra_Cache_Rest_Action_Queue_Trait
{
    private $action_jobs_rows_snapshot = array();

    /** Request-local progress sink for an explicitly requested Warm response. */
    private $warm_action_response_progress = null;

    private function is_resumable_warm_action(array $job)
    {
        return in_array($job['action'] ?? '', array('warm_frontpage_html', 'warm_frontpage_html_css'), true)
            && isset($job['warmState']) && is_array($job['warmState']);
    }

    private function report_warm_action_response_progress($stage)
    {
        if ($this->warm_action_response_progress instanceof Closure) {
            ($this->warm_action_response_progress)((string) $stage);
        }
    }

    private function is_pending_opcache_action(array $job)
    {
        return 'running' === ($job['status'] ?? '')
            && in_array($job['action'] ?? '', array('purge_all', 'opcache_flush'), true)
            && !empty($job['result']['pending']) && !empty($job['result']['opcacheCompletion']);
    }

    /** Advance only the native restart observation, never the cache mutation. */
    private function observe_opcache_action_job(array $job)
    {
        $observed = Ultra_Cache_WP::observe_opcache_reset($job['result']['opcacheCompletion']);
        $result = $job['result'];
        if ('purge_all' === $job['action']) {
            $result['externalFlush']['results']['opcache'] = array_replace($result['externalFlush']['results']['opcache'], $observed);
            $result = $this->summarize_purge_all_response($result);
        } else {
            $result = array_replace($result, $observed);
        }
        $result['opcache'] = $observed['opcache'];
        if (isset($result['stats'])) { $result['stats']['opcache'] = $observed['opcache']; }
        if (!empty($observed['pending'])) {
            if (!empty($observed['observationError'])) {
                Ultra_Cache_Error_History::record('opcache', 'reset_observation_failed', $observed['observationError'],
                    array('job_id' => $job['id'], 'stage' => 'restart_observation'));
            }
            $job['result'] = $result;
            $job['message'] = $result['message'];
            return $job;
        }
        // Replace the relevant old observation, without running discovery or
        // requiring unrelated diagnostics to approve the completed restart.
        $refresh_layer = static function (array &$snapshot) use ($observed) {
            if (isset($snapshot['layers']['opcache'])) {
                $snapshot['layers']['opcache']['enabled'] = !empty($observed['opcache']['enabled']);
                $snapshot['layers']['opcache']['flushable'] = function_exists('opcache_reset') && !empty($observed['opcache']['enabled']);
                $snapshot['layers']['opcache']['message'] = (string) ($observed['opcache']['message'] ?? '');
            }
        };
        if (isset($result['externalCaches'])) { $refresh_layer($result['externalCaches']); }
        if (isset($result['stats']['externalCaches'])) { $refresh_layer($result['stats']['externalCaches']); }
        if (isset($result['externalFlush']['externalCaches'])) { $refresh_layer($result['externalFlush']['externalCaches']); }
        $job['result'] = $result;
        $job['status'] = !empty($result['success']) ? 'done' : 'failed';
        $job['message'] = $result['message'];
        $job['updatedAt'] = time();
        $job['finishedAt'] = time();
        return $job;
    }
    private function get_allowed_action_queue_actions()
    {
        return array(
            'purge_all',
            'object_cache_flush',
            'object_cache_full_count',
            'media_file_count',
            'warm_frontpage_html',
            'warm_frontpage_html_css',
            'varnish_test',
            'varnish_flush_all',
            'opcache_flush',
            'apcu_flush',
            'litespeed_flush',
            'external_caches_redetect',
            'google_fonts_rebuild_cache',
            'performance_profile',
            'js_dependency_scan',
        );
    }

    private function get_heavy_action_queue_actions()
    {
        return array(
            'purge_all',
            'object_cache_flush',
            'warm_frontpage_html',
            'warm_frontpage_html_css',
            'varnish_flush_all',
            'google_fonts_rebuild_cache',
            'performance_profile',
        );
    }

    private function is_heavy_action_queue_action($action)
    {
        return in_array((string) $action, $this->get_heavy_action_queue_actions(), true);
    }

    private function get_action_jobs_db_version()
    {
        return '1';
    }

    private function get_action_jobs_db_version_option_key()
    {
        return 'ultracache_action_jobs_db_version';
    }

    private function get_action_jobs_table_name()
    {
        global $wpdb;
        return $wpdb->prefix . 'ultracache_action_jobs';
    }

    private function action_jobs_table_exists()
    {
        global $wpdb;
        if (!($wpdb instanceof wpdb)) {
            return false;
        }

        $table = $this->get_action_jobs_table_name();
        $cache_key = 'ultracache_action_jobs_table_exists_' . md5((string) $table);
        $cache_found = false;
        $cached = wp_cache_get($cache_key, 'ultracache', false, $cache_found);
        if ($cache_found && is_bool($cached)) {
            return $cached;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema existence check for an UltraCache-owned custom table; result is cached below.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        $exists = ((string) $found === (string) $table);
        wp_cache_set($cache_key, $exists, 'ultracache', HOUR_IN_SECONDS);
        return $exists;
    }

    public function ensure_action_jobs_table($force_schema_verify = false)
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return false;
        }

        $table = $this->get_action_jobs_table_name();
        $version = (string) get_option($this->get_action_jobs_db_version_option_key(), '');
        if (!$force_schema_verify && $this->get_action_jobs_db_version() === $version) {
            return true;
        }
        if ($this->get_action_jobs_db_version() === $version && $this->action_jobs_table_exists()) {
            return true;
        }

        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
            return false;
        }
        $charset_collate = ultracache_sql_charset_collate();
        $sql = "CREATE TABLE {$table} (
            job_id varchar(64) NOT NULL,
            action varchar(80) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'queued',
            is_heavy tinyint(1) unsigned NOT NULL DEFAULT 0,
            is_direct tinyint(1) unsigned NOT NULL DEFAULT 0,
            message text NULL,
            params longtext NULL,
            result longtext NULL,
            blocked_by varchar(64) NOT NULL DEFAULT '',
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            started_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            finished_at bigint(20) unsigned NOT NULL DEFAULT 0,
            orphaned_runtime tinyint(1) unsigned NOT NULL DEFAULT 0,
            extra_data longtext NULL,
            PRIMARY KEY  (job_id),
            KEY status_updated (status, updated_at),
            KEY action_status (action, status),
            KEY finished_at (finished_at),
            KEY created_at (created_at)
        ) {$charset_collate};";

        dbDelta($sql);
        wp_cache_delete('ultracache_action_jobs_table_exists_' . md5((string) $table), 'ultracache');
        if ($this->action_jobs_table_exists()) {
            update_option($this->get_action_jobs_db_version_option_key(), $this->get_action_jobs_db_version(), false);
            wp_cache_delete('ultracache_action_jobs_table_exists_' . md5((string) $table), 'ultracache');
            return true;
        }

        return false;
    }

    private function action_queue_job_from_row(array $row)
    {
        $job = array(
            'id'        => sanitize_text_field((string) ($row['job_id'] ?? '')),
            'action'    => sanitize_key((string) ($row['action'] ?? '')),
            'status'    => sanitize_key((string) ($row['status'] ?? 'queued')),
            'createdAt' => (int) ($row['created_at'] ?? 0),
            'startedAt' => (int) ($row['started_at'] ?? 0),
            'updatedAt' => (int) ($row['updated_at'] ?? 0),
            'finishedAt'=> (int) ($row['finished_at'] ?? 0),
        );

        $message = isset($row['message']) ? (string) $row['message'] : '';
        if ('' !== $message) {
            $job['message'] = $message;
        }

        if (!empty($row['params'])) {
            $params = maybe_unserialize($row['params']);
            $job['params'] = is_array($params) ? $params : array();
        } else {
            $job['params'] = array();
        }

        if (!empty($row['result'])) {
            $result = maybe_unserialize($row['result']);
            if (is_array($result)) {
                $job['result'] = $result;
            }
        }

        if (!empty($row['blocked_by'])) {
            $job['blockedBy'] = sanitize_text_field((string) $row['blocked_by']);
        }
        if (!empty($row['is_direct'])) {
            $job['direct'] = true;
        }
        if (!empty($row['orphaned_runtime'])) {
            $job['orphanedRuntime'] = true;
        }

        if (!empty($row['extra_data'])) {
            $extra = maybe_unserialize($row['extra_data']);
            if (is_array($extra)) {
                foreach ($extra as $extra_key => $extra_value) {
                    if (!array_key_exists($extra_key, $job)) {
                        $job[$extra_key] = $extra_value;
                    }
                }
            }
        }

        return $job;
    }

    private function action_queue_job_to_row($id, array $job)
    {
        $id = sanitize_text_field((string) $id);
        if ('' === $id) {
            $id = sanitize_text_field((string) ($job['id'] ?? ''));
        }

        $core_keys = array(
            'id' => true,
            'action' => true,
            'status' => true,
            'message' => true,
            'params' => true,
            'result' => true,
            'createdAt' => true,
            'startedAt' => true,
            'updatedAt' => true,
            'finishedAt' => true,
            'blockedBy' => true,
            'direct' => true,
            'orphanedRuntime' => true,
        );
        $extra = array();
        foreach ($job as $key => $value) {
            if (!isset($core_keys[$key])) {
                $extra[$key] = $value;
            }
        }

        $action = sanitize_key((string) ($job['action'] ?? ''));
        $status = sanitize_key((string) ($job['status'] ?? 'queued'));
        if (!in_array($status, array('queued', 'running', 'done', 'failed', 'unconfirmed'), true)) {
            $status = 'queued';
        }

        return array(
            'job_id'           => $id,
            'action'           => $action,
            'status'           => $status,
            'is_heavy'         => $this->is_heavy_action_queue_action($action) ? 1 : 0,
            'is_direct'        => !empty($job['direct']) ? 1 : 0,
            'message'          => isset($job['message']) ? sanitize_textarea_field((string) $job['message']) : '',
            'params'           => maybe_serialize(is_array($job['params'] ?? null) ? $job['params'] : array()),
            'result'           => isset($job['result']) ? maybe_serialize($job['result']) : '',
            'blocked_by'       => sanitize_text_field((string) ($job['blockedBy'] ?? '')),
            'created_at'       => max(0, (int) ($job['createdAt'] ?? time())),
            'started_at'       => max(0, (int) ($job['startedAt'] ?? 0)),
            'updated_at'       => max(0, (int) ($job['updatedAt'] ?? 0)),
            'finished_at'      => max(0, (int) ($job['finishedAt'] ?? 0)),
            'orphaned_runtime' => !empty($job['orphanedRuntime']) ? 1 : 0,
            'extra_data'       => !empty($extra) ? maybe_serialize($extra) : '',
        );
    }

    private function action_job_has_workflow_reference(array $job)
    {
        if ('setup-wizard' !== ($job['workOwner'] ?? '') || empty($job['workId'])) { return false; }
        $state = Ultra_Cache_WP::get_setup_wizard_state();
        return 'in_progress' === ($state['status'] ?? '')
            && (string) $job['workId'] === (string) ($state['preparation_id'] ?? '');
    }

    private function load_action_jobs($id = '', $active_action = '')
    {
        if (!$this->ensure_action_jobs_table()) {
            throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing storage is unavailable.');
        }

        global $wpdb;
        $table = $this->get_action_jobs_table_name();

        /*
         * Action jobs are wp-admin/dashboard state, not a frontend hot path.
         * Always refresh from the UltraCache-owned custom table so queued
         * actions cannot disappear behind a stale persistent object-cache row.
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current UltraCache-owned job rows are required for actual conditional cursor/result updates.
        // A request for one job must not deserialize/rewrite finished reports
        // belonging to unrelated work. Full history readers keep their full scope.
        $sql = 'SELECT * FROM %i'; $args = array($table);
        if ('' !== (string) $id) { $sql .= ' WHERE job_id = %s'; $args[] = (string) $id; }
        elseif ('' !== (string) $active_action) {
            $sql .= " WHERE action = %s AND status IN ('queued','running')";
            $args[] = (string) $active_action;
        }
        $sql .= ' ORDER BY updated_at DESC, created_at DESC';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing state could not be read.');
        }
        $this->action_jobs_rows_snapshot = array();
        foreach ($rows as $row) { $this->action_jobs_rows_snapshot[$row['job_id']] = $row; }

        $jobs = array();
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $job = is_array($row) ? $this->action_queue_job_from_row($row) : array();
                $id = (string) ($job['id'] ?? '');
                if ('' !== $id) {
                    $jobs[$id] = $job;
                }
            }
        }

        return $this->reconcile_action_queue_state($jobs);
    }

    private function save_action_jobs(array $jobs)
    {
        if (!$this->ensure_action_jobs_table()) {
            throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing storage is unavailable.');
        }

        global $wpdb;
        $table = $this->get_action_jobs_table_name();
        $scrubbed = $this->scrub_action_jobs_for_storage($jobs);

        // Only the rows changed by this request belong to this save. Another
        // request may have inserted or advanced an independent job meanwhile.
        foreach ($scrubbed as $id => $job) {
            if (!is_array($job)) {
                continue;
            }
            $row = $this->action_queue_job_to_row($id, $job);
            if ('' === (string) $row['job_id']) {
                continue;
            }
            $before = $this->action_jobs_rows_snapshot[$id] ?? null;
            if (is_array($before) && $this->action_job_rows_equal($before, $row)) { continue; }
            if (is_array($before)) {
                $this->write_action_job_row_if_current($row, $before);
            } elseif (false === $wpdb->insert($table, $row)) {
                throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing state could not be saved.');
            }
            $this->action_jobs_rows_snapshot[$id] = $row;
            if ('failed' === $row['status']) {
                Ultra_Cache_Error_History::record_job(array_merge($job, array('id' => $id)));
            }
        }
        foreach ($this->action_jobs_rows_snapshot as $id => $before) {
            if (!isset($scrubbed[$id])) {
                $this->write_action_job_row_if_current(null, $before);
                unset($this->action_jobs_rows_snapshot[$id]);
            }
        }
    }

    public function clear_action_job_history()
    {
        return $this->with_action_job_storage_errors(function () {
            global $wpdb;
            if (!$this->ensure_action_jobs_table()) {
                throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing storage is unavailable.');
            }
            $table = $this->get_action_jobs_table_name();
            // Clearing history does not reconcile or change unfinished work.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status IN ('done','failed','unconfirmed')", $table), ARRAY_A);
            if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
                throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing history could not be read.');
            }
            $retained = array();
            foreach ($rows as $row) {
                if ($this->action_job_has_workflow_reference($this->action_queue_job_from_row($row))) { $retained[] = $row['job_id']; }
            }
            $sql = "DELETE FROM %i WHERE status IN ('done','failed','unconfirmed')";
            if ($retained) { $sql .= ' AND job_id NOT IN (' . implode(',', array_fill(0, count($retained), '%s')) . ')'; }
            $removed = $wpdb->query($wpdb->prepare($sql, array_merge(array($table), $retained)));
            if (false === $removed) {
                $message = __('Finished dashboard task history could not be cleared. Retry the cleanup; current work remains available.', 'ultracache');
                Ultra_Cache_Error_History::record('dashboard_job', 'job_history_cleanup_failed', $message,
                    array('stage' => 'manual_history_cleanup', 'detail' => (string) $wpdb->last_error), array(), 'action-job-history-cleanup');
                return new WP_REST_Response(array('success' => false, 'message' => $message), 500);
            }
            return new WP_REST_Response(array('success' => true, 'removed' => (int) $removed, 'retainedWizardResults' => count($retained),
                'message' => sprintf(__('Removed %1$d finished dashboard task record(s); kept %2$d result(s) used by the current Setup Wizard.', 'ultracache'), $removed, count($retained))), 200);
        });
    }

    private function action_job_rows_equal(array $left, array $right)
    {
        $left = array_map('strval', $left); $right = array_map('strval', $right);
        ksort($left); ksort($right);
        return $left === $right;
    }

    private function write_action_job_row_if_current($row, array $before)
    {
        global $wpdb;
        $args = array($this->get_action_jobs_table_name()); $set = array(); $where = array();
        if (is_array($row)) {
            foreach ($row as $column => $value) { $set[] = '%i = %s'; $args[] = $column; $args[] = (string) $value; }
        }
        // Compare the complete observed row, including serialized state. A
        // timestamp alone cannot distinguish two writes within one second.
        foreach ($before as $column => $value) {
            $where[] = null === $value ? '%i IS NULL' : 'BINARY %i = BINARY %s';
            $args[] = $column;
            if (null !== $value) { $args[] = (string) $value; }
        }
        $sql = is_array($row) ? 'UPDATE %i SET ' . implode(', ', $set) : 'DELETE FROM %i';
        $sql .= ' WHERE ' . implode(' AND ', $where);
        $changed = $wpdb->query($wpdb->prepare($sql, $args));
        if (false === $changed) { throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing state could not be saved.'); }
        if (1 !== $changed) { throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing state changed in another request. Refresh and retry.', 409); }
    }

    private function with_action_job_storage_errors($callback)
    {
        try { return $callback(); }
        catch (Ultra_Cache_Action_Queue_Storage_Exception $error) {
            Ultra_Cache_Error_History::record('dashboard_job', 'ultracache_action_job_storage_failed', $error->getMessage(), array('stage' => 'storage'));
            return new WP_REST_Response(array('success' => false, 'code' => 'ultracache_action_job_storage_failed', 'message' => $error->getMessage()), 409 === $error->getCode() ? 409 : 500);
        }
    }

    private function reconcile_action_queue_orphaned_running_jobs(array $jobs)
    {
        $now = time();
        foreach ($jobs as $id => $job) {
            if (!is_array($job)) { continue; }
            $status = (string) ($job['status'] ?? '');
            $action = (string) ($job['action'] ?? '');
            if ('running' === $status && $this->is_resumable_warm_action($job)) {
                if (false !== $this->action_job_runtime_lock_held($id, $job)) { continue; }
                // An interrupted unit has no confirmed result. Keep its last
                // committed cursor; only that unit may be repeated, never the
                // earlier confirmed publications. A live owner is never replayed.
                $job['status'] = 'queued';
                $job['unitResultUnconfirmed'] = true;
                $job['message'] = __('The last Warm unit ended without a recorded result. Continuing from the last confirmed checkpoint.', 'ultracache');
                $job['updatedAt'] = $now;
                $jobs[$id] = $job;
                continue;
            }
            // Older observers manufactured a failed status when no final
            // result was present. That is not a returned primary failure.
            $legacy_unconfirmed = 'failed' === $status && !empty($job['orphanedRuntime']) && empty($job['result']);
            if (!$legacy_unconfirmed) {
                if ($this->is_pending_opcache_action($job)) { continue; }
                if ('running' !== $status || in_array($action, array('object_cache_full_count', 'media_file_count', 'js_dependency_scan', 'varnish_test'), true)) { continue; }
                if (false !== $this->action_job_runtime_lock_held($id, $job)) { continue; }
            }
            // The runtime ended. Its primary outcome may have been successful;
            // the missing result only proves that completion is unconfirmed.
            $job['status'] = 'unconfirmed';
            $job['message'] = 'The request ended without a recorded final result. Completion is unconfirmed; this does not establish that the requested action failed.';
            $job['finishedAt'] = $now;
            $job['updatedAt'] = $now;
            $job['orphanedRuntime'] = true;
            $jobs[$id] = $job;
        }
        return $jobs;
    }

    private function reconcile_action_queue_state(array $jobs)
    {
        $before = $jobs;
        foreach ($jobs as $id => $job) {
            if ($this->is_pending_opcache_action($job)) { $jobs[$id] = $this->observe_opcache_action_job($job); }
        }
        $jobs = $this->reconcile_action_queue_orphaned_running_jobs($jobs);

        foreach ($jobs as $id => $job) {
            if ($job === $before[$id]) { continue; }
            $row = $this->action_queue_job_to_row($id, $job);
            try { $this->write_action_job_row_if_current($row, $this->action_jobs_rows_snapshot[$id]); }
            catch (Ultra_Cache_Action_Queue_Storage_Exception $error) {
                if (409 !== $error->getCode()) { throw $error; }
                // The worker can finish between the observation and its update.
                // Its actual saved result wins; status reading is not a failure.
                global $wpdb;
                $current = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE job_id = %s', $this->get_action_jobs_table_name(), $id), ARRAY_A);
                if ('' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing state could not be read.'); }
                if (!$current) { unset($jobs[$id], $this->action_jobs_rows_snapshot[$id]); continue; }
                $jobs[$id] = $this->action_queue_job_from_row($current);
                $this->action_jobs_rows_snapshot[$id] = $current;
                continue;
            }
            $this->action_jobs_rows_snapshot[$id] = $row;
            if ('unconfirmed' === ($job['status'] ?? '')) {
                Ultra_Cache_Error_History::record('dashboard_job', 'action_result_unconfirmed', $job['message'], array('action' => $job['action'], 'job_id' => $id, 'stage' => 'runtime_result_observation'));
            } else { Ultra_Cache_Error_History::record_job($job); }
        }

        return $jobs;
    }

    private function scrub_action_queue_payload($value, $key = '', $depth = 0)
    {
        // Core bootstrap always loads the common redactor. Job results are
        // operational data: preserve their values/structure while redacting
        // credentials, without applying debug-log size or depth budgets.
        $budget = null;
        return ultracache_redact_sensitive_debug_value($key, $value, $depth, $budget, true);
    }

    private function scrub_action_jobs_for_storage(array $jobs)
    {
        $scrubbed = array();
        foreach ($jobs as $id => $job) {
            // Opaque traversal cursors are server-produced operational state,
            // not diagnostic payloads. Redaction/truncation changes their meaning.
            $state_key = $this->is_resumable_warm_action($job) ? 'warmState'
                : ('object_cache_full_count' === ($job['action'] ?? '') ? 'objectCountState'
                : ('media_file_count' === ($job['action'] ?? '') ? 'mediaFileCountState'
                    : ('varnish_test' === ($job['action'] ?? '') ? 'varnishProbeState' : '')));
            $count_state = $state_key ? ($job[$state_key] ?? null) : null;
            if (is_array($count_state)) { unset($job[$state_key]); }
            $scrubbed[$id] = is_array($job) ? $this->scrub_action_queue_payload($job, 'job', 0) : $job;
            if (is_array($count_state)) { $scrubbed[$id][$state_key] = $count_state; }
        }
        return $scrubbed;
    }

    private function action_queue_public_job(array $job)
    {
        // Public progress contains counts, never the server-only cookie tuples,
        // publication paths, issuer mappings or continuation receipts.
        unset($job['warmState']);
        if ('varnish_test' === ($job['action'] ?? '') && isset($job['varnishProbeState'])) {
            $state = $job['varnishProbeState'];
            $cursor = (int) ($state['cursor'] ?? 0);
            $job['progress'] = array('phase' => $state['units'][$cursor]['phase'] ?? 'prepare',
                'completedSteps' => $cursor, 'totalSteps' => count($state['units'] ?? array()));
            if (isset($state['adminPrimaryProbe'])) {
                $probe = $state['adminPrimaryProbe'];
                $job['progress']['probeStep'] = (string) ($probe['phase'] ?? 'prepare')
                    . ('route' === ($probe['phase'] ?? '') && isset($probe['routeState']['phase']) ? '/' . $probe['routeState']['phase'] : '');
            }
            if (isset($state['endpointProbe'])) {
                $job['progress']['probeStep'] = (string) ($state['endpointProbe']['phase'] ?? 'prepare');
                $job['progress']['endpoint'] = (string) ($state['units'][$cursor]['endpoint'] ?? '');
                $job['progress']['method'] = strtoupper((string) ($state['units'][$cursor]['strategy'] ?? ''));
            }
            unset($job['varnishProbeState']);
        }
        if ('object_cache_full_count' === ($job['action'] ?? '') && isset($job['objectCountState'])) {
            $job['progress'] = array('phase' => 'count', 'backend' => (string) ($job['objectCountState']['backend'] ?? ''),
                'measuredEntries' => (int) ($job['objectCountState']['entries'] ?? 0));
            unset($job['objectCountState']);
        }
        if ('media_file_count' === ($job['action'] ?? '') && isset($job['mediaFileCountState'])) {
            $job['progress'] = array('phase' => 'count', 'measuredEntries' => (int) ($job['mediaFileCountState']['scannedFiles'] ?? 0));
            unset($job['mediaFileCountState']);
        }
        if ('js_dependency_scan' === sanitize_key((string) ($job['action'] ?? ''))) {
            $status = sanitize_key((string) ($job['status'] ?? 'queued'));
            if (isset($job['scanState']) && is_array($job['scanState'])) {
                $state = $job['scanState'];
                $phase = sanitize_key((string) ($state['phase'] ?? 'prepare'));
                $total_files = count((array) ($state['analysisIndexes'] ?? array()));
                $cursor = max(0, (int) ($state['cursor'] ?? 0));
                $processed = min($total_files, $cursor);
                $progress_percent = 5;
                if ('analyze' === $phase) {
                    $progress_percent = $total_files > 0
                        ? min(92, 10 + (int) round(80 * ($processed / $total_files)))
                        : 90;
                } elseif ('correlate' === $phase) {
                    $progress_percent = 95;
                }
                $job['progress'] = array(
                    'phase' => $phase,
                    'progressPercent' => max(0, min(99, $progress_percent)),
                    'cursor' => $cursor,
                    'totalScripts' => max(0, (int) ($state['totalScripts'] ?? count((array) ($state['scripts'] ?? array())))),
                    'totalFiles' => $total_files,
                    'processedFiles' => $processed,
                    'analyzedFiles' => max(0, (int) ($state['analyzedFiles'] ?? 0)),
                    'freshlyAnalyzedFiles' => max(0, (int) ($state['contentScanned'] ?? 0)),
                    'cacheHits' => max(0, (int) ($state['cacheHits'] ?? 0)),
                    'cacheMisses' => max(0, (int) ($state['cacheMisses'] ?? 0)),
                    'cacheWrites' => max(0, (int) ($state['cacheWrites'] ?? 0)),
                    'settingsIntegrityTracked' => !empty($state['settingsFingerprint']),
                );
                unset($job['scanState']);
            } elseif ('done' === $status) {
                $job['progress'] = array(
                    'phase' => 'complete',
                    'progressPercent' => 100,
                );
            } elseif ('failed' === $status) {
                $job['progress'] = array(
                    'phase' => 'failed',
                    'progressPercent' => 100,
                );
            }
        }
        return $this->scrub_action_queue_payload($job, 'job', 0);
    }

    private function normalize_action_params($params)
    {
        if (!is_array($params)) {
            return array();
        }

        $normalized = array();
        foreach ($params as $key => $value) {
            // Action parameter names are part of the internal REST contract and may
            // be camelCase (for example manualToken/preserveForegroundWarm).
            // sanitize_key() lowercases identifiers and therefore changes the
            // parameter name before the synchronous action receives it.
            $key = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) $key));
            if ('' === $key) {
                continue;
            }
            if ('googleFontsScanUrls' === $key && is_array($value)) {
                $normalized[$key] = array_values(array_filter(array_map(static function ($url) {
                    return is_string($url) ? esc_url_raw(trim($url)) : '';
                }, $value)));
                continue;
            }
            if (is_scalar($value) || null === $value) {
                $normalized[$key] = is_string($value) ? sanitize_text_field($value) : $value;
            }
        }

        return $normalized;
    }

    /**
     * Persist the completed Varnish dashboard job into the authoritative
     * operation-state record after the durable job row has been saved.
     *
     * @param string $action Action name.
     * @param string $job_id Job identifier.
     * @param array  $job    Completed job.
     * @return void
     */
    private function persist_varnish_action_job_completion($action, $job_id, array $job)
    {
        if ('varnish_flush_all' !== sanitize_key((string) $action)
            || !class_exists('Ultra_Cache_WP')
            || !method_exists('Ultra_Cache_WP', 'persist_varnish_action_job_result')) {
            return;
        }

        $result = is_array($job['result'] ?? null) ? $job['result'] : array(
            'success' => false,
            'runtimeOutcome' => 'failed',
            'operationType' => 'site-flush',
            'message' => sanitize_textarea_field((string) ($job['message'] ?? 'Varnish dashboard action failed.')),
            'time' => max(0, (int) ($job['finishedAt'] ?? time())),
        );
        Ultra_Cache_WP::persist_varnish_action_job_result($result, $job_id, $job);
    }

    public function enqueue_action_job(WP_REST_Request $request)
    {
        return $this->with_action_job_storage_errors(function () use ($request) { return $this->enqueue_action_job_checked($request); });
    }

    private function enqueue_action_job_checked(WP_REST_Request $request)
    {
        $action = sanitize_key((string) $request->get_param('action'));
        if (!in_array($action, $this->get_allowed_action_queue_actions(), true)) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Unsupported dashboard processing action.', 'ultracache')), 400);
        }

        $params = $this->normalize_action_params($request->get_param('params'));
        $stored_params = $this->scrub_action_queue_payload($params, 'params', 0);

        if ('varnish_test' === $action) {
            if (!$this->check_infrastructure_permission()) { return $this->infrastructure_forbidden_response(); }
            $jobs = $this->load_action_jobs('', 'varnish_test');
            foreach ($jobs as $existing) {
                if (($existing['action'] ?? '') === $action && in_array($existing['status'] ?? '', array('queued', 'running'), true)
                    && !empty($existing['params']['diagnosticEnable']) === !empty($params['diagnosticEnable'])) {
                    return new WP_REST_Response(array('success' => true, 'resumed' => true, 'job' => $this->action_queue_public_job($existing)), 202);
                }
            }
            $now = time(); $id = 'ultracache_' . wp_generate_password(18, false, false);
            $job = array('id' => $id, 'action' => $action, 'params' => $stored_params, 'status' => 'queued', 'direct' => false,
                'createdAt' => $now, 'updatedAt' => $now, 'startedAt' => 0,
                'varnishProbeState' => array(), 'message' => __('Ready to test Varnish in resumable steps.', 'ultracache'));
            $jobs[$id] = $job; $this->save_action_jobs($jobs);
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 202);
        }

        if (in_array($action, array('object_cache_full_count', 'media_file_count'), true)) {
            $jobs = $this->load_action_jobs();
            foreach ($jobs as $existing) {
                if (($existing['action'] ?? '') === $action && in_array($existing['status'] ?? '', array('queued', 'running'), true)) {
                    return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($existing)), 202);
                }
            }
            $now = time(); $id = 'ultracache_' . wp_generate_password(18, false, false);
            $job = array('id' => $id, 'action' => $action, 'params' => array(), 'status' => 'queued', 'direct' => false,
                'createdAt' => $now, 'updatedAt' => $now, 'startedAt' => 0, 'message' => 'media_file_count' === $action ? __('Ready to count optimized image files.', 'ultracache') : __('Ready to count the active object-cache backend.', 'ultracache'));
            $jobs[$id] = $job; $this->save_action_jobs($jobs);
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 202);
        }

        if ('js_dependency_scan' === $action) {
            $requested_url = trim((string) ($params['url'] ?? home_url('/')));
            if (method_exists($this, 'normalize_performance_profile_url')) {
                $normalized_url = $this->normalize_performance_profile_url($requested_url);
                if (is_wp_error($normalized_url)) {
                    return new WP_REST_Response(array('success' => false, 'message' => $normalized_url->get_error_message()), 400);
                }
                $requested_url = (string) $normalized_url;
                $params['url'] = $requested_url;
                $stored_params = $this->scrub_action_queue_payload($params, 'params', 0);
            }
            $jobs = $this->load_action_jobs();
            foreach ($jobs as $existing_job) {
                if (!is_array($existing_job)
                    || 'js_dependency_scan' !== sanitize_key((string) ($existing_job['action'] ?? ''))
                    || !in_array((string) ($existing_job['status'] ?? ''), array('queued', 'running'), true)) {
                    continue;
                }
                $existing_params = is_array($existing_job['params'] ?? null) ? $existing_job['params'] : array();
                if (trim((string) ($existing_params['url'] ?? '')) !== $requested_url) {
                    continue;
                }
                return new WP_REST_Response(array('success' => true, 'resumed' => true, 'job' => $this->action_queue_public_job($existing_job)), 200);
            }

            $id = 'ultracache_' . wp_generate_password(18, false, false);
            $now = time();
            $job = array(
                'id'        => $id,
                'action'    => $action,
                'params'    => is_array($stored_params) ? $stored_params : array(),
                'status'    => 'queued',
                'message'   => __('HTML JS dependency analysis prepared for resumable processing.', 'ultracache'),
                'createdAt' => $now,
                'startedAt' => 0,
                'updatedAt' => $now,
                'direct'    => false,
                'scanState' => array('phase' => 'prepare'),
            );
            $jobs[$id] = $job;
            $this->save_action_jobs($jobs);
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 200);
        }

        $work = $request->get_param('work');
        if (in_array($action, array('warm_frontpage_html', 'warm_frontpage_html_css'), true)
            && (!is_array($work) || empty($work['id']) || empty($work['key']))) {
            $work = array('owner' => 'dashboard', 'id' => wp_generate_uuid4(), 'key' => $action);
        }
        if (is_array($work) && !empty($work['id']) && !empty($work['key'])) {
            return $this->run_identified_action_work($action, $params, $stored_params, $work, (bool) $request->get_param('prepareOnly'));
        }
        return $this->run_direct_action_job($action, $params, $stored_params);
    }

    /** Observe an existing direct request without making tracking an admission. */
    private function observe_direct_rest_response($id, $action, $label, callable $operation)
    {
        $report = static function ($code, Throwable $error, $stage) use ($id, $action) {
            try {
                if (Ultra_Cache_Error_History::record('dashboard_job', $code, $error->getMessage(),
                    array('action' => $action, 'job_id' => $id, 'stage' => $stage))) { return; }
            } catch (Throwable $report_error) {
                error_log('UltraCache result observation reporting failed: ' . $report_error->getMessage());
            }
            error_log('UltraCache ' . $action . ' result observation failed: ' . $error->getMessage());
        };
        $runtime = array('stream' => null, 'metadata' => array('file' => '', 'node' => php_uname('n')));
        try { $runtime = ultracache_create_native_worker_runtime($id); }
        catch (Throwable $error) { $report('worker_tracking_failed', $error, 'runtime_start'); }
        $now = time();
        $job = array('id' => $id, 'action' => $action, 'params' => array(), 'status' => 'running',
            'message' => 'settings_save' === $action ? 'Saving settings.' : 'Warming requested page.',
            'createdAt' => $now, 'startedAt' => $now, 'updatedAt' => $now,
            'direct' => true, 'nativeRuntime' => $runtime['metadata']);
        $execution = array('active' => true, 'job' => $job);
        $save_result = function () use (&$execution, $id, $report) {
            try { $this->persist_direct_action_job_result($id, $execution['job']); }
            catch (Throwable $error) { $report('worker_result_write_failed', $error, 'result_write'); }
        };
        register_shutdown_function(function () use (&$execution, $save_result, $label) {
            if (!$execution['active']) { return; }
            // A returned result remains true if later bookkeeping terminates.
            if ('running' === $execution['job']['status']) {
                $error = error_get_last();
                $fatal = is_array($error) && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true);
                $message = $fatal ? sprintf('PHP terminated the %s: %s in %s:%d.', $label, $error['message'], $error['file'], $error['line'])
                    : 'The PHP request terminated before the ' . $label . ' returned.';
                $execution['job']['status'] = 'failed';
                $execution['job']['message'] = $message;
                $execution['job']['result'] = array('success' => false, 'code' => 'worker_request_terminated', 'message' => $message);
            }
            $execution['job']['finishedAt'] = $execution['job']['updatedAt'] = time();
            $save_result();
        });
        $save_result();
        $previous_ignore_abort = ignore_user_abort(true);
        try {
            $response = $operation();
            $result = $response->get_data();
            // No input patch, manual token or request parameters are stored.
            // Settings reads obtain current client-safe settings as before.
            if ('settings_save' === $action) { unset($result['settings']); }
            $execution['job']['result'] = $result;
            $execution['job']['settings_save' === $action ? 'settingsHttpStatus' : 'responseHttpStatus'] = $response->get_status();
            $ok = $response->get_status() < 400 && (!empty($result['success']) || ('settings_save' !== $action && !empty($result['skipped'])));
            $execution['job']['status'] = $ok ? 'done' : 'failed';
            $execution['job']['message'] = (string) ($result['message'] ?? ($ok ? 'Operation completed.' : 'Operation failed.'));
            return $response;
        } catch (Throwable $error) {
            $execution['job']['status'] = 'failed';
            $execution['job']['message'] = $error->getMessage();
            $execution['job']['result'] = array('success' => false, 'message' => $error->getMessage());
            throw $error;
        } finally {
            $execution['job']['finishedAt'] = $execution['job']['updatedAt'] = time();
            $save_result();
            $execution['active'] = false;
            if (is_resource($runtime['stream'])) { fclose($runtime['stream']); }
            ignore_user_abort($previous_ignore_abort);
        }
    }

    private function run_direct_action_job($action, array $params, $stored_params, $existing_job = null)
    {
        $runtime = array('stream' => null, 'metadata' => array('file' => '', 'node' => php_uname('n')));
        try { $runtime = ultracache_create_native_worker_runtime(); }
        catch (Throwable $error) {
            // Observation is not permission to perform the requested action.
            // Report its actual IO failure; do not cancel a purge that can run.
            Ultra_Cache_Error_History::record('dashboard_job', 'worker_tracking_failed', $error->getMessage(), array('action' => $action, 'job_id' => is_array($existing_job) ? $existing_job['id'] : '', 'stage' => 'runtime_start'));
        }
        $execution = array('active' => true, 'job' => null, 'runtime' => $runtime);
        register_shutdown_function(function () use (&$execution) {
            if (!$execution['active'] || !is_array($execution['job'])) { return; }
            $job = $execution['job'];
            if ('running' === ($job['status'] ?? '') && !$this->is_pending_opcache_action($job)) {
                $error = error_get_last();
                $fatal = is_array($error) && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true);
                $hook = current_filter();
                $message = $fatal
                    ? sprintf('PHP terminated the dashboard worker: %s in %s:%d.', $error['message'], $error['file'], $error['line'])
                    : 'The PHP request terminated before the dashboard action returned.';
                if ('' !== $hook) { $message .= ' WordPress hook: ' . $hook . '.'; }
                $job['status'] = 'failed';
                $job['finishedAt'] = time();
                $job['message'] = $message;
                $job['result'] = array('success' => false, 'code' => 'worker_request_terminated', 'message' => $message);
                unset($job['orphanedRuntime']);
            }
            $job['finishedAt'] = 'running' === ($job['status'] ?? '') ? 0 : (!empty($job['finishedAt']) ? $job['finishedAt'] : time());
            $job['updatedAt'] = time();
            try { $this->persist_direct_action_job_result($job['id'], $job); }
            catch (Throwable $error) {
                error_log('UltraCache dashboard worker result could not be saved at request shutdown: ' . $error->getMessage());
                Ultra_Cache_Error_History::record('dashboard_job', 'worker_result_write_failed', $error->getMessage(), array('action' => $job['action'], 'job_id' => $job['id'], 'stage' => 'request_shutdown'));
            }
        });
        try { return $this->execute_direct_action_job($action, $params, $stored_params, $existing_job, $execution); }
        finally {
            $execution['active'] = false; $execution['job'] = null;
            if (is_resource($execution['runtime']['stream'])) { fclose($execution['runtime']['stream']); }
        }
    }

    private function execute_direct_action_job($action, array $params, $stored_params, $existing_job, array &$execution)
    {
        $id = is_array($existing_job) ? (string) $existing_job['id'] : 'ultracache_' . wp_generate_password(18, false, false);
        $now = time();
        $job = is_array($existing_job) ? array_merge($existing_job, array('status' => 'running', 'startedAt' => $now, 'updatedAt' => $now, 'direct' => true)) : array(
            'id'        => $id,
            'action'    => $action,
            'params'    => is_array($stored_params) ? $stored_params : array(),
            'status'    => 'running',
            'message'   => __('Processing dashboard action.', 'ultracache'),
            'createdAt' => $now,
            'startedAt' => $now,
            'updatedAt' => $now,
            'direct'    => true,
        );
        $job['nativeRuntime'] = $execution['runtime']['metadata'];
        $execution['job'] = $job;

        if (is_array($existing_job)) {
            unset($job['result'], $job['finishedAt'], $job['orphanedRuntime'], $job['outputCleared']);
            $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
            try {
                $jobs = $this->load_action_jobs();
                $jobs[$id] = $job;
                $this->save_action_jobs($jobs);
            } catch (Throwable $error) {
                Ultra_Cache_Error_History::record('dashboard_job', 'work_progress_write_failed', $error->getMessage(), array('action' => $action, 'job_id' => $id));
            }
        }

        /*
         * This execution request runs the actual action to its terminal result.
         * The dashboard registers identified work first, then waits for this
         * result through the execution response or an exact status read if that
         * response is lost. Registration never means completed work, and no
         * global heavy lock owns unrelated buttons. The settings FIFO remains
         * separate from the per-job execution owner.
         */
        try {
            $result = $this->run_action_queue_job($action, $params);
            $ok = !empty($result['success'])
                || ('varnish_flush_all' !== $action && !empty($result['skipped']));
            $job['status'] = !empty($result['pending']) && !empty($result['opcacheCompletion']) ? 'running' : ($ok ? 'done' : 'failed');
            $job['message'] = !empty($result['message']) ? (string) $result['message'] : ($ok ? 'Completed.' : 'Failed.');
            $job['result'] = $this->scrub_action_queue_payload($result, 'result', 0);
        } catch (Throwable $error) {
            $job['status'] = 'failed';
            $job['message'] = $error->getMessage();
        } catch (Exception $error) {
            $job['status'] = 'failed';
            $job['message'] = $error->getMessage();
        } finally {
            // Keep an actual returned result even if later response/bookkeeping
            // code terminates the request. An exit/fatal during the action never
            // reaches this point; shutdown records its real termination instead.
            $execution['job'] = $job;
        }

        $job['finishedAt'] = 'running' === $job['status'] ? 0 : time();
        $job['updatedAt'] = time();
        $execution['job'] = $job;

        try { $this->persist_direct_action_job_result($id, $job); }
        catch (Throwable $error) {
            // The action already returned its actual result. Failure to record
            // it must not replace that available HTTP result with a storage
            // exception. Later lost-response observations remain unconfirmed.
            try {
                if (!Ultra_Cache_Error_History::record('dashboard_job', 'worker_result_write_failed', $error->getMessage(),
                    array('action' => $action, 'job_id' => $id, 'stage' => 'actual_result_return'))) {
                    error_log('UltraCache action result could not be recorded: ' . $error->getMessage());
                }
            } catch (Throwable $report_error) {
                try { error_log('UltraCache action result could not be recorded: ' . $error->getMessage() . ' History: ' . $report_error->getMessage()); }
                catch (Throwable $ignored) { /* Reporting cannot cancel the returned result. */ }
            }
        }
        $this->persist_varnish_action_job_completion($action, $id, $job);
        try { $this->restore_equivalent_preparation_outputs($job); }
        catch (Throwable $error) {
            Ultra_Cache_Error_History::record('dashboard_job', 'work_output_tracking_failed', $error->getMessage(), array('action' => $action, 'job_id' => $id));
        }

        $failed = 'failed' === $job['status'];
        $public_job = $this->action_queue_public_job($job);
        return new WP_REST_Response(array('success' => !$failed, 'message' => (string) ($public_job['message'] ?? ''), 'job' => $public_job), $failed ? 500 : ('running' === $job['status'] ? 202 : 200));
    }

    /** Save the action's actual result, without first diagnosing it as an orphan. */
    private function persist_direct_action_job_result($id, array $job)
    {
        global $wpdb;
        if (!$this->ensure_action_jobs_table()) {
            throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing storage is unavailable.');
        }
        $job = $this->scrub_action_jobs_for_storage(array($id => $job))[$id];
        $row = $this->action_queue_job_to_row($id, $job);
        // This execution normally already inserted its running row. Update
        // that actual row directly: an INSERT/UPSERT unnecessarily invokes
        // insert-only constraints again while saving an existing result.
        $set = array(); $args = array($this->get_action_jobs_table_name());
        foreach ($row as $column => $value) { $set[] = '%i = %s'; $args[] = $column; $args[] = $value; }
        $args[] = $id;
        $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET ' . implode(', ', $set) . ' WHERE job_id = %s', $args));
        if (false === $updated) {
            throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing result could not be saved. ' . (string) $wpdb->last_error);
        }
        if (0 === $updated) {
            // Zero also means that the already stored result is identical.
            // A failed initial progress INSERT, however, can leave no row.
            $present = $wpdb->get_var($wpdb->prepare('SELECT job_id FROM %i WHERE job_id = %s', $this->get_action_jobs_table_name(), $id));
            $read_error = (string) $wpdb->last_error;
            if ((string) $present !== (string) $id) {
                $columns = array_keys($row);
                $sql = 'INSERT INTO %i (' . implode(',', array_fill(0, count($columns), '%i')) . ') VALUES ('
                    . implode(',', array_fill(0, count($columns), '%s')) . ') ON DUPLICATE KEY UPDATE '
                    . implode(', ', array_fill(0, count($columns), '%i = %s'));
                $args = array_merge(array($this->get_action_jobs_table_name()), $columns, array_values($row));
                foreach ($row as $column => $value) { $args[] = $column; $args[] = $value; }
                if (false === $wpdb->query($wpdb->prepare($sql, $args))) {
                    throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing result could not be saved. ' . (string) $wpdb->last_error);
                }
            }
            if ('' !== $read_error) {
                // A failed observation did not prevent the actual write attempt.
                try { Ultra_Cache_Error_History::record('dashboard_job', 'worker_result_read_failed', $read_error, array('job_id' => $id, 'stage' => 'result_write_presence')); }
                catch (Throwable $error) { error_log('UltraCache result observation failed: ' . $error->getMessage()); }
            }
        }
        $this->action_jobs_rows_snapshot[$id] = $row;
        if ('failed' === ($job['status'] ?? '')) { Ultra_Cache_Error_History::record_job($job); }
    }

    private function read_identified_action_job($id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE job_id = %s', $this->get_action_jobs_table_name(), $id), ARRAY_A);
        return is_array($row) ? $this->action_queue_job_from_row($row) : array();
    }

    public function mark_preparation_cache_outputs_cleared($work_id)
    {
        $jobs = $this->load_action_jobs();
        $changed = false;
        foreach ($jobs as $id => $job) {
            if ('setup-wizard' !== ($job['workOwner'] ?? '') || (string) $work_id !== (string) ($job['workId'] ?? '')
                || empty($job['cacheOutput']) || 'done' !== ($job['status'] ?? '') || !empty($job['outputCleared'])) { continue; }
            $jobs[$id]['outputCleared'] = true;
            $changed = true;
        }
        if ($changed) { $this->save_action_jobs($jobs); }
    }

    private function action_work_output_identity($action, array $params)
    {
        ksort($params);
        return hash('sha256', wp_json_encode(array($action, $params)));
    }

    private function identified_action_output_present(array $job)
    {
        if (!in_array($job['action'] ?? '', array('warm_frontpage_html', 'warm_frontpage_html_css'), true)
            || !empty($job['result']['skipped']) || empty(Ultra_Cache_WP::get_dashboard_settings()['pageCacheEnabled'])) { return true; }
        try {
            $params = (array) ($job['params'] ?? array());
            $targets = $this->get_dashboard_frontpage_warm_targets((string) ($params['language'] ?? ''), (string) ($params['operation'] ?? 'homepage'));
            if (!$targets) { return false; }
            $engine = $this->get_engine();
            foreach ($targets as $url) {
                $state = $engine->get_warmed_html_state($url);
                if (empty($state['htmlComplete'])) { return false; }
            }
            return true;
        } catch (Throwable $error) {
            Ultra_Cache_Error_History::record('dashboard_job', 'work_output_inspection_failed', $error->getMessage(), array('action' => $job['action'] ?? ''));
            return false;
        }
    }

    private function restore_equivalent_preparation_outputs(array $completed)
    {
        $action = (string) ($completed['action'] ?? '');
        if (!in_array($action, array('warm_frontpage_html', 'warm_frontpage_html_css'), true)
            || 'done' !== ($completed['status'] ?? '') || empty($completed['result']['success']) || !empty($completed['result']['partial'])) { return; }
        $state = Ultra_Cache_WP::get_setup_wizard_state();
        $work_id = 'setup-wizard' === ($completed['workOwner'] ?? '') ? (string) ($completed['workId'] ?? '')
            : ('in_progress' === ($state['status'] ?? '') ? (string) ($state['preparation_id'] ?? '') : '');
        if ('' === $work_id) { return; }
        $output = $this->action_work_output_identity($action, (array) ($completed['params'] ?? array()));
        $jobs = $this->load_action_jobs();
        $changed = false;
        foreach ($jobs as $id => $job) {
            if ('setup-wizard' !== ($job['workOwner'] ?? '') || $work_id !== (string) ($job['workId'] ?? '')
                || 'done' !== ($job['status'] ?? '') || empty($job['outputCleared'])
                || $output !== $this->action_work_output_identity((string) ($job['action'] ?? ''), (array) ($job['params'] ?? array()))) { continue; }
            $jobs[$id]['outputCleared'] = false;
            $jobs[$id]['outputRestoredBy'] = (string) $completed['id'];
            $jobs[$id]['result'] = $completed['result'];
            $jobs[$id]['message'] = $completed['message'];
            $jobs[$id]['updatedAt'] = time();
            $changed = true;
        }
        if ($changed) { $this->save_action_jobs($jobs); }
    }

    private function run_identified_action_work($action, array $params, $stored_params, array $work, $prepare_only = false)
    {
        global $wpdb;
        $owner = sanitize_key((string) ($work['owner'] ?? 'workflow'));
        $work_id = sanitize_text_field((string) $work['id']);
        $key = sanitize_text_field((string) $work['key']);
        $identity_params = $params;
        ksort($identity_params);
        $id = hash('sha256', wp_json_encode(array($owner, $work_id, $key, $action, $identity_params)));
        $now = time();
        $pending = array('id' => $id, 'action' => $action, 'params' => $stored_params, 'status' => 'queued',
            'message' => __('Preparation work is registered and ready.', 'ultracache'), 'createdAt' => $now, 'updatedAt' => $now,
            'startedAt' => 0, 'direct' => true, 'workOwner' => $owner, 'workId' => $work_id, 'workKey' => $key,
            'cacheOutput' => in_array($action, array('warm_frontpage_html', 'warm_frontpage_html_css'), true));
        if ($pending['cacheOutput']) { $pending['warmState'] = array(); }
        try {
            if (!$this->ensure_action_jobs_table()) { throw new Ultra_Cache_Action_Queue_Storage_Exception('Preparation work storage is unavailable.'); }
            $row = $this->action_queue_job_to_row($id, $pending);
            $sql = 'INSERT INTO %i (' . implode(',', array_fill(0, count($row), '%i')) . ') VALUES ('
                . implode(',', array_fill(0, count($row), '%s')) . ') ON DUPLICATE KEY UPDATE job_id = job_id';
            $args = array_merge(array($this->get_action_jobs_table_name()), array_keys($row), array_values($row));
            if (false === $wpdb->query($wpdb->prepare($sql, $args))) {
                throw new Ultra_Cache_Action_Queue_Storage_Exception('Preparation work could not be registered. ' . (string) $wpdb->last_error);
            }
        } catch (Throwable $error) {
            // Tracking failure must not cancel the independently requested work.
            Ultra_Cache_Error_History::record('dashboard_job', 'work_tracking_failed', $error->getMessage(), array('action' => $action));
            return $this->run_direct_action_job($action, $params, $stored_params);
        }
        $job = $this->read_identified_action_job($id);
        // Reusing the same registered work observes its unknown result; a new
        // explicit action has a new work ID and executes independently.
        if ('unconfirmed' === ($job['status'] ?? '')) {
            return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 200);
        }
        if ($this->is_pending_opcache_action($job)) { return $this->current_action_job_progress_response($id); }
        if ('done' === ($job['status'] ?? '') && empty($job['outputCleared']) && $this->identified_action_output_present($job)) {
            return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 200);
        }
        if ('running' === ($job['status'] ?? '') && false !== $this->action_job_runtime_lock_held($id, $job)) {
            return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 202);
        }
        $name = $this->get_action_job_runtime_lock_name($id);
        $acquired = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
        if ('0' === $acquired) {
            $job = $this->read_identified_action_job($id);
            return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 202);
        }
        if ('1' !== $acquired) {
            $job['status'] = 'failed';
            $job['message'] = __('Preparation ownership could not be recorded; the requested action will execute independently.', 'ultracache');
            $job['finishedAt'] = time();
            try { $jobs = $this->load_action_jobs(); $jobs[$id] = $job; $this->save_action_jobs($jobs); }
            catch (Ultra_Cache_Action_Queue_Storage_Exception $error) { Ultra_Cache_Error_History::record('dashboard_job', 'work_tracking_failed', $error->getMessage(), array('action' => $action)); }
            return $this->run_direct_action_job($action, $params, $stored_params);
        }
        try {
            $job = $this->read_identified_action_job($id);
            // Reusing the same registered work observes its unknown result; a new
            // explicit action has a new work ID and executes independently.
            if ('unconfirmed' === ($job['status'] ?? '')) {
                return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 200);
            }
            if ($this->is_pending_opcache_action($job)) { return $this->current_action_job_progress_response($id); }
            if ('running' === ($job['status'] ?? '') && false !== $this->action_job_runtime_lock_held($id, $job)) {
                return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 202);
            }
            if ('done' === ($job['status'] ?? '') && empty($job['outputCleared']) && $this->identified_action_output_present($job)) {
                return new WP_REST_Response(array('success' => true, 'reused' => true, 'job' => $this->action_queue_public_job($job)), 200);
            }
            if ($prepare_only) {
                // Return the durable identity before the execution request. A
                // lost execution response can then inspect this exact job,
                // without replaying the requested cache mutation.
                if ('queued' !== ($job['status'] ?? '')) {
                    $job['status'] = 'queued';
                    $job['startedAt'] = 0;
                    $job['updatedAt'] = time();
                    $job['message'] = __('Dashboard action is registered and ready to run.', 'ultracache');
                    unset($job['result'], $job['finishedAt'], $job['orphanedRuntime']);
                    $jobs = $this->load_action_jobs();
                    $jobs[$id] = $job;
                    $this->save_action_jobs($jobs);
                }
                return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 202);
            }
            if ($this->is_resumable_warm_action($job)) {
                $run = new WP_REST_Request('POST', '/'); $run->set_param('id', $id);
                return $this->run_action_job_request_checked($run);
            }
            return $this->run_direct_action_job($action, $params, $stored_params, $job);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    public function get_action_job(WP_REST_Request $request)
    {
        return $this->with_action_job_storage_errors(function () use ($request) { return $this->get_action_job_checked($request); });
    }

    private function get_action_job_checked(WP_REST_Request $request)
    {
        $id = sanitize_text_field((string) $request->get_param('id'));
        $jobs = $this->load_action_jobs($id);
        if (empty($jobs[$id]) || !is_array($jobs[$id])) {
            if (preg_match('/^ultracache_(settings|warm)_[a-f0-9]{32}$/D', $id, $match)) {
                $active = null;
                try { $active = ultracache_observe_identified_worker_runtime($id); }
                catch (Throwable $error) {
                    Ultra_Cache_Error_History::record('dashboard_job', 'worker_observation_failed', $error->getMessage(),
                        array('job_id' => $id, 'stage' => 'missing_result_runtime_observation'));
                }
                // Missing result data cannot establish success, failure, or
                // that an unseen request ended. Only a positive native owner
                // keeps the existing observer following a still-active source.
                $job = array('id' => $id, 'action' => 'settings' === $match[1] ? 'settings_save' : 'crawl_page',
                    'status' => true === $active ? 'running' : 'unconfirmed', 'direct' => true,
                    'message' => true === $active ? 'The original PHP request is active; its result has not been recorded.'
                        : 'The original operation has no recorded result and its execution cannot currently be observed. Completion is unconfirmed; this does not establish success or failure.');
                return new WP_REST_Response(array('success' => true, 'job' => $job), true === $active ? 202 : 200);
            }
            return new WP_REST_Response(array('success' => false, 'code' => 'ultracache_action_job_not_found', 'message' => __('Dashboard processing action not found.', 'ultracache')), 404);
        }

        $job = $jobs[$id];
        $status = (string) ($job['status'] ?? 'queued');
        $action = (string) ($job['action'] ?? '');

        if ('queued' === $status) {
            $job['message'] = !empty($job['message']) ? (string) $job['message'] : 'Waiting for dashboard runner.';
        }

        $public = $this->action_queue_public_job($job);
        if ('settings_save' === $action && !empty($job['result']['settingsSaved'])) {
            $public['result']['settings'] = Ultra_Cache_WP::get_dashboard_settings_for_client();
        }
        return new WP_REST_Response(array('success' => true, 'job' => $public), 200);
    }

    public function run_action_job_request(WP_REST_Request $request)
    {
        if (defined('REST_REQUEST') && REST_REQUEST && 'cli' !== PHP_SAPI
            && false !== strpos((string) $request->get_header('accept'), 'application/x-ndjson')) {
            return $this->with_action_job_storage_errors(function () use ($request) {
                $id = sanitize_text_field((string) $request->get_param('id'));
                $job = $this->read_identified_action_job($id);
                if (in_array($job['action'] ?? '', array('warm_frontpage_html', 'warm_frontpage_html_css'), true)
                    && 'queued' === ($job['status'] ?? '')) {
                    return $this->prepare_warm_action_response($request, $id);
                }
                return $this->run_action_job_request_inline($request);
            });
        }
        return $this->run_action_job_request_inline($request);
    }

    /** Core sends the private response headers before the same request does work. */
    private function prepare_warm_action_response(WP_REST_Request $request, $id)
    {
        $serve = null;
        $serve = function ($served, $response, $actual_request) use ($request, $id, &$serve) {
            if ($served || $actual_request !== $request || $response->is_error()) { return $served; }
            remove_filter('rest_pre_serve_request', $serve, PHP_INT_MAX);
            $response_buffer_level = ob_get_level();
            $send = static function (array $frame) use ($response_buffer_level) {
                // Source rendering can temporarily capture HTML in a nested
                // buffer. Progress belongs only to this REST response.
                if (ob_get_level() > $response_buffer_level) { return false; }
                $encoded = wp_json_encode($frame);
                if (!is_string($encoded)) { throw new RuntimeException('The Warm response could not be encoded.'); }
                echo $encoded . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authenticated REST JSON.
                if (ob_get_level() > 0) {
                    $status = ob_get_status();
                    if (!empty($status['flags']) && ($status['flags'] & PHP_OUTPUT_HANDLER_FLUSHABLE)) { ob_flush(); }
                }
                flush();
                return true;
            };
            $previous = $this->warm_action_response_progress;
            $this->warm_action_response_progress = function ($stage) use ($send, $id) {
                try {
                    $job = $this->read_identified_action_job($id);
                    $send(array('type' => 'progress', 'stage' => $stage, 'job' => $this->action_queue_public_job($job)));
                } catch (Throwable $error) {
                    // A progress observer cannot cancel the requested Warm.
                    error_log('UltraCache Warm response progress: ' . $error->getMessage());
                }
            };
            $http_progress = function ($value, $context) {
                if ('response' === $context) { $this->report_warm_action_response_progress('http-response'); }
            };
            add_action('http_api_debug', $http_progress, 10, 2);
            try {
                $this->report_warm_action_response_progress('starting');
                // No detached worker or early success: this call must return
                // the original action's actual result before its response ends.
                $result = $this->run_action_job_request_inline($request);
                if (is_wp_error($result)) { $result = rest_convert_error_to_response($result); }
                $send(array('type' => 'response', 'status' => $result->get_status(), 'data' => $result->get_data()));
            } catch (Throwable $error) {
                $send(array('type' => 'response', 'status' => 500, 'data' => array('success' => false, 'message' => $error->getMessage())));
            } finally {
                remove_action('http_api_debug', $http_progress, 10);
                $this->warm_action_response_progress = $previous;
            }
            return true;
        };
        add_filter('rest_pre_serve_request', $serve, PHP_INT_MAX, 3);
        return new WP_REST_Response(null, 200, array('Content-Type' => 'application/x-ndjson; charset=UTF-8',
            'Cache-Control' => 'private, no-store', 'X-Accel-Buffering' => 'no'));
    }

    private function run_action_job_request_inline(WP_REST_Request $request)
    {
        return $this->with_action_job_storage_errors(function () use ($request) {
            global $wpdb;
            $id = sanitize_text_field((string) $request->get_param('id'));
            $jobs = $this->load_action_jobs($id);
            if (empty($jobs[$id])) { return $this->current_action_job_progress_response($id); }
            if ($this->is_pending_opcache_action($jobs[$id])) { return $this->current_action_job_progress_response($id); }
            // Direct request records observe the original POST; they cannot replay
            // or cancel it through the generic action runner.
            if (in_array($jobs[$id]['action'] ?? '', array('settings_save', 'crawl_page'), true)) { return $this->current_action_job_progress_response($id); }
            if (in_array($jobs[$id]['status'] ?? '', array('done', 'failed', 'unconfirmed'), true)) {
                return $this->current_action_job_progress_response($id);
            }
            if (in_array($jobs[$id]['action'] ?? '', array('object_cache_full_count', 'media_file_count', 'js_dependency_scan'), true)) {
                // These resumable computations may repeat after interruption.
                // Only an exact saved-row result commit advances their cursor.
                $fatal_observer = static function ($message, $error) use ($id) {
                    if (is_array($error) && isset($error['message'])) {
                        Ultra_Cache_Error_History::record('dashboard_job', 'worker_request_failed', $error['message'], array('job_id' => $id, 'stage' => 'request_shutdown'));
                    }
                    return $message;
                };
                add_filter('wp_php_error_message', $fatal_observer, 0, 2);
                unset($jobs);
                try { return $this->run_action_job_request_checked($request); }
                catch (Ultra_Cache_Action_Queue_Storage_Exception $error) {
                    if (409 === $error->getCode()) { return $this->current_action_job_progress_response($id); }
                    throw $error;
                } finally { remove_filter('wp_php_error_message', $fatal_observer, 0); }
            }
            // Legacy queued mutating actions retain their execution mutex.
            // Current dashboard mutations execute synchronously on enqueue.
            $name = $this->get_action_job_runtime_lock_name($id);
            $acquired = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
            if ('0' === $acquired) {
                $jobs = $this->load_action_jobs($id);
                return isset($jobs[$id])
                    ? new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($jobs[$id])), 202)
                    : new WP_REST_Response(array('success' => false, 'code' => 'ultracache_action_job_not_found', 'message' => __('Dashboard processing action not found.', 'ultracache')), 404);
            }
            if ('1' !== $acquired) { throw new Ultra_Cache_Action_Queue_Storage_Exception('Dashboard processing ownership could not be acquired.'); }
            unset($jobs);
            try { return $this->run_action_job_request_checked($request); }
            finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); }
        });
    }

    private function get_action_job_runtime_lock_name($id)
    {
        return 'ultracache.action.' . substr(hash('sha256', DB_NAME . '|' . $this->get_action_jobs_table_name() . '|' . $id), 0, 40);
    }

    private function action_job_runtime_lock_held($id, $job = null)
    {
        global $wpdb;
        $job = is_array($job) ? $job : $this->read_identified_action_job($id);
        if (!empty($job['nativeRuntime'])) {
            try { return ultracache_native_worker_runtime_active($job['nativeRuntime']); }
            catch (Throwable $error) {
                Ultra_Cache_Error_History::record('dashboard_job', 'worker_observation_failed', $error->getMessage(), array('job_id' => $id, 'stage' => 'runtime_observation'));
                return null;
            }
        }
        $owner = $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $this->get_action_job_runtime_lock_name($id)));
        if ('' !== (string) $wpdb->last_error) {
            Ultra_Cache_Error_History::record('dashboard_job', 'worker_observation_failed', $wpdb->last_error, array('job_id' => $id, 'stage' => 'runtime_observation'));
            return null;
        }
        return null !== $owner;
    }

    private function current_action_job_progress_response($id)
    {
        $jobs = $this->load_action_jobs($id);
        return isset($jobs[$id])
            ? new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($jobs[$id])), in_array($jobs[$id]['status'] ?? '', array('done', 'failed', 'unconfirmed'), true) ? 200 : 202)
            : new WP_REST_Response(array('success' => false, 'code' => 'ultracache_action_job_not_found', 'message' => __('Dashboard processing action not found.', 'ultracache')), 404);
    }

    private function commit_action_job_result($id, array $job, array $before)
    {
        $job = $this->scrub_action_jobs_for_storage(array($id => $job))[$id];
        $row = $this->action_queue_job_to_row($id, $job);
        // Compare the actual cursor/state that produced this result. Never
        // reload another request's newer row and overwrite its saved progress.
        $this->write_action_job_row_if_current($row, $before);
        $this->action_jobs_rows_snapshot[$id] = $row;
        if ('failed' === ($job['status'] ?? '')) { Ultra_Cache_Error_History::record_job($job); }
        return $job;
    }

    /** One selected publication or proxy operation per ordinary execution POST. */
    private function run_resumable_warm_action(array $job)
    {
        $id = $job['id'];
        $job['status'] = 'running';
        $job['startedAt'] = $job['startedAt'] ?: time();
        $job['updatedAt'] = time();
        unset($job['nativeRuntime']); // This unit uses the existing SQL action mutex.
        $this->save_action_jobs(array($id => $job));
        $before = $this->action_jobs_rows_snapshot[$id];
        $priority = array();
        try {
            $engine = $this->get_engine();
            if (!$engine || !method_exists($engine, 'warm_page_pipeline_step')) {
                throw new RuntimeException('The resumable Warm engine is unavailable.');
            }
            $state = $job['warmState'];
            if (!$state) {
                $params = (array) ($job['params'] ?? array());
                $urls = $this->get_dashboard_frontpage_warm_targets((string) ($params['language'] ?? ''), (string) ($params['operation'] ?? 'homepage'));
                $state = array('urls' => $urls, 'cursor' => 0, 'pages' => array(), 'results' => array());
                foreach ($urls as $url) {
                    $prepared = $engine->warm_page_pipeline_step($url, $this->resumable_warm_page_args($job['action'], $url));
                    $state['pages'][] = $prepared['state'];
                }
                $done = !$urls;
                $result = array('success' => true, 'skipped' => true, 'message' => __('No multilingual language is enabled for Warm Homepage.', 'ultracache'));
                $phase = 'prepared';
            } else {
                $cursor = (int) $state['cursor'];
                $url = $state['urls'][$cursor];
                $priority = $this->begin_dashboard_warm_priority_session('warm', $url, $state['priorityToken'] ?? '');
                $state['priorityToken'] = (string) ($priority['token'] ?? '');
                if (empty($priority['success'])) { $this->record_dashboard_warm_priority_result($priority, 'priority-start', $url); }
                $args = $this->resumable_warm_page_args($job['action'], $url);
                $args['_queue_lease_heartbeat'] = $priority['heartbeat'] ?? null;
                $batch = $engine->warm_page_pipeline_step($url, $args, $state['pages'][$cursor]);
                if (!empty($job['unitResultUnconfirmed'])) {
                    $job['resumedAfterInterruption'] = true;
                    unset($job['unitResultUnconfirmed']);
                }
                $state['pages'][$cursor] = $batch['state'];
                $phase = $batch['phase'];
                $done = false;
                if (!empty($batch['done'])) {
                    $result = $batch['result'];
                    $state['results'][] = $result;
                    $state['cursor']++;
                    $done = empty($result['success']) || $state['cursor'] >= count($state['urls']);
                    if ($done) {
                        $label = 'warm_frontpage_html_css' === $job['action'] ? 'Front page HTML + CSS warm' : 'Front page HTML warm';
                        $result = ultracache_summarize_frontpage_warm_results($state['results'], $label);
                    }
                }
            }
            $job['warmState'] = $state;
            $job['progress'] = array('phase' => $phase, 'completedPages' => $state['cursor'],
                'totalPages' => count($state['urls']), 'completedPublications' => array_sum(array_map(static fn($page) => count($page['html']), $state['pages'])),
                'selectedContexts' => array_sum(array_map(static fn($page) => count($page['contexts']), $state['pages'])));
            if ($done) {
                $job['result'] = $this->scrub_action_queue_payload($result, 'result', 0);
                $job['status'] = !empty($result['success']) ? 'done' : 'failed';
                $job['message'] = (string) ($result['message'] ?? 'Warm completed.');
                $job['progress']['phase'] = $job['status'];
                unset($job['warmState']);
            } else {
                $job['status'] = 'queued';
                $job['message'] = sprintf(__('Warm checkpoint saved: %1$d HTML publications prepared across %2$d selected public cookie contexts. Continuing the selected work.', 'ultracache'),
                    $job['progress']['completedPublications'], $job['progress']['selectedContexts']);
            }
        } catch (Throwable $error) {
            $job['status'] = 'failed';
            $job['message'] = $error->getMessage();
            $job['result'] = array('success' => false, 'message' => $job['message']);
        } finally {
            // The existing foreground lease spans resumable POSTs. Releasing
            // it at every checkpoint would let older automation invalidate
            // publications while this same explicit Warm is still preparing.
            if ('queued' !== $job['status']) { $this->end_dashboard_warm_priority_session($priority['token'] ?? ''); }
        }
        $job['finishedAt'] = 'queued' === $job['status'] ? 0 : time();
        $job['updatedAt'] = time();
        $job = $this->commit_action_job_result($id, $job, $before);
        if ('queued' === $job['status'] && 'prepared' === ($job['progress']['phase'] ?? '')) {
            // Persist the pinned selection before rendering, but do not spend
            // a separate PHP bootstrap/HTTP round trip on planning alone.
            return $this->run_resumable_warm_action($job);
        }
        if ('done' === $job['status']) { $this->restore_equivalent_preparation_outputs($job); }
        return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 'queued' === $job['status'] ? 202 : 200);
    }

    private function resumable_warm_page_args($action, $url)
    {
        $css = 'warm_frontpage_html_css' === $action && $this->multilingual_warm_allows_css_bundle_for_url($url);
        return array('build_css_bundle' => $css, 'skip_css_bundle' => !$css,
            'force_refresh' => true, 'ignore_runtime_bypass' => true,
            'include_varnish' => true, 'include_litespeed' => true, 'warm_context' => 'ui');
    }

    private function run_action_job_request_checked(WP_REST_Request $request)
    {
        $id = sanitize_text_field((string) $request->get_param('id'));
        $jobs = $this->load_action_jobs($id);
        if (empty($jobs[$id]) || !is_array($jobs[$id])) {
            return new WP_REST_Response(array('success' => false, 'code' => 'ultracache_action_job_not_found', 'message' => __('Dashboard processing action not found.', 'ultracache')), 404);
        }

        $job = $jobs[$id];
        $status = (string) ($job['status'] ?? 'queued');
        $action = (string) ($job['action'] ?? '');
        $was_running = 'running' === $status;
        if ('varnish_test' === $action && !$this->check_infrastructure_permission()) { return $this->infrastructure_forbidden_response(); }
        if (!in_array($action, $this->get_allowed_action_queue_actions(), true)) {
            $job['status'] = 'failed';
            $job['message'] = 'Unsupported dashboard processing action.';
            $job['finishedAt'] = time();
            $job['updatedAt'] = time();
            $jobs[$id] = $job;
            $this->save_action_jobs($jobs);
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 200);
        }

        if (in_array($status, array('done', 'failed', 'unconfirmed'), true)) {
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 200);
        }

        if ($this->is_resumable_warm_action($job)) {
            return $this->run_resumable_warm_action($job);
        }

        if (!empty($job['workId']) && !empty($job['direct'])) {
            if ('running' === $status) {
                return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 202);
            }
            return $this->run_direct_action_job($action, is_array($job['params'] ?? null) ? $job['params'] : array(), $job['params'] ?? array(), $job);
        }

        if ('js_dependency_scan' === $action) {
            if (!$was_running) {
                $job['status'] = 'running';
                $job['startedAt'] = time();
                $job['updatedAt'] = time();
                $job['message'] = __('Processing the next HTML JS dependency analysis batch.', 'ultracache');
                $jobs[$id] = $job;
                $this->save_action_jobs($jobs);
            }
            $before = $this->action_jobs_rows_snapshot[$id];

            try {
                $batch = $this->run_resumable_js_dependency_scan_batch($job);
                $job['scanState'] = isset($batch['state']) && is_array($batch['state']) ? $batch['state'] : array();
                $job['message'] = (string) ($batch['message'] ?? __('HTML JS dependency analysis batch completed.', 'ultracache'));
                if (!empty($batch['done'])) {
                    $job['status'] = !empty($batch['success']) ? 'done' : 'failed';
                    $job['result'] = $this->scrub_action_queue_payload(is_array($batch['result'] ?? null) ? $batch['result'] : array(), 'result', 0);
                    $job['finishedAt'] = time();
                    unset($job['scanState']);
                } else {
                    $job['status'] = 'queued';
                }
            } catch (Throwable $error) {
                $job['status'] = 'failed';
                $job['message'] = $error->getMessage();
                $job['finishedAt'] = time();
            } catch (Exception $error) {
                $job['status'] = 'failed';
                $job['message'] = $error->getMessage();
                $job['finishedAt'] = time();
            }

            $job['updatedAt'] = time();
            $job = $this->commit_action_job_result($id, $job, $before);
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 'queued' === $job['status'] ? 202 : 200);
        }

        if ('running' === $status && in_array($action, array('object_cache_full_count', 'media_file_count', 'varnish_test'), true)) {
            // Resume from the same saved cursor; only one result can commit.
            $status = 'queued'; $job['status'] = 'queued';
        }
        if ('running' === $status) {
            return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 202);
        }

        if (!$was_running || !in_array($action, array('object_cache_full_count', 'media_file_count'), true)) {
            $job['status'] = 'running';
            $job['message'] = 'Processing via dashboard runner.';
            $job['startedAt'] = in_array($action, array('object_cache_full_count', 'media_file_count', 'varnish_test'), true) && !empty($job['startedAt']) ? $job['startedAt'] : time();
            $job['updatedAt'] = time();
            $jobs[$id] = $job;
            $this->save_action_jobs($jobs);
        }
        $before = $this->action_jobs_rows_snapshot[$id];

        try {
            if ('varnish_test' === $action) {
                $batch = Ultra_Cache_WP::run_varnish_basic_test_step(
                    is_array($job['varnishProbeState'] ?? null) ? $job['varnishProbeState'] : array(),
                    !empty($job['params']['diagnosticEnable'])
                );
                $job['message'] = $batch['message'] ?? ($batch['result']['message'] ?? __('Varnish test step completed.', 'ultracache'));
                if (empty($batch['done'])) {
                    $job['varnishProbeState'] = $batch['state']; $job['status'] = 'queued';
                } else {
                    $total_steps = count($job['varnishProbeState']['units'] ?? array());
                    if ($total_steps > 0) {
                        // The detector returned its final report after attempting
                        // every unit, including checks that proved unsupported.
                        $job['progress'] = array('phase' => 'complete', 'completedSteps' => $total_steps, 'totalSteps' => $total_steps);
                    }
                    unset($job['varnishProbeState']);
                    $job['status'] = !empty($batch['success']) ? 'done' : 'failed';
                    $job['result'] = $this->scrub_action_queue_payload($batch['result'], 'result', 0);
                }
            } elseif ('media_file_count' === $action) {
                $media = $this->get_media();
                $batch = $media->run_media_file_count_batch(is_array($job['mediaFileCountState'] ?? null) ? $job['mediaFileCountState'] : array());
                $job['message'] = $batch['message'];
                if (empty($batch['done'])) {
                    $job['mediaFileCountState'] = $batch['state']; $job['status'] = 'queued';
                    $job['result'] = array('success' => true, 'complete' => false, 'message' => $batch['message']);
                } else {
                    unset($job['mediaFileCountState']);
                    $job['status'] = !empty($batch['success']) ? 'done' : 'failed';
                    $job['result'] = array('success' => !empty($batch['success']), 'complete' => !empty($batch['success']), 'message' => $batch['message'], 'mediaFileCounts' => $batch['counts']);
                }
            } elseif ('object_cache_full_count' === $action) {
                $batch = Ultra_Cache_Object_Cache_Manager::run_full_count_batch(is_array($job['objectCountState'] ?? null) ? $job['objectCountState'] : array());
                if (is_wp_error($batch)) { throw new RuntimeException($batch->get_error_message()); }
                $job['message'] = $batch['message'];
                if (empty($batch['done'])) {
                    $job['objectCountState'] = $batch['state'];
                    $job['status'] = 'queued';
                    $job['result'] = array('success' => true, 'complete' => false, 'message' => $batch['message']);
                } else {
                    unset($job['objectCountState']);
                    $job['status'] = 'done';
                    $job['result'] = $this->scrub_action_queue_payload($this->unwrap_rest_payload($this->complete_object_cache_full_count($batch['stats'])), 'result', 0);
                    $job['message'] = $job['result']['message'];
                }
            } else {
                $result = $this->run_action_queue_job($action, is_array($job['params'] ?? null) ? $job['params'] : array());
                $ok = !empty($result['success'])
                    || ('varnish_flush_all' !== $action && !empty($result['skipped']));
                $job['status'] = !empty($result['pending']) && !empty($result['opcacheCompletion']) ? 'running' : ($ok ? 'done' : 'failed');
                $job['message'] = !empty($result['message']) ? (string) $result['message'] : ($ok ? 'Completed.' : 'Failed.');
                $job['result'] = $this->scrub_action_queue_payload($result, 'result', 0);
            }
        } catch (Throwable $error) {
            $job['status'] = 'failed';
            $job['message'] = $error->getMessage();
        } catch (Exception $error) {
            $job['status'] = 'failed';
            $job['message'] = $error->getMessage();
        }

        if ('media_file_count' === $action && 'failed' === $job['status']) {
            unset($job['mediaFileCountState']);
            $job['result'] = array_merge($job['result'] ?? array(), array('success' => false, 'complete' => false, 'message' => $job['message']));
        }
        if ('object_cache_full_count' === $action && 'failed' === $job['status']) {
            unset($job['objectCountState']);
            $job['result'] = array('success' => false, 'complete' => false, 'message' => $job['message']);
        }
        $job['finishedAt'] = in_array($job['status'], array('queued', 'running'), true) ? 0 : time();
        $job['updatedAt'] = time();
        $job = $this->commit_action_job_result($id, $job, $before);
        $this->persist_varnish_action_job_completion($action, $id, $job);

        return new WP_REST_Response(array('success' => true, 'job' => $this->action_queue_public_job($job)), 200);
    }

    private function run_action_queue_job($action, array $params)
    {
        try {
            switch ($action) {
                case 'purge_all':
                    $purge_request = new WP_REST_Request('POST', '/');
                    foreach ($params as $key => $value) {
                        $purge_request->set_param($key, $value);
                    }
                    return $this->unwrap_rest_payload($this->purge_all($purge_request));
                case 'object_cache_flush':
                    $flush_request = new WP_REST_Request('POST', '/');
                    foreach ($params as $key => $value) {
                        $flush_request->set_param($key, $value);
                    }
                    return $this->unwrap_rest_payload($this->object_cache_flush($flush_request));
                case 'object_cache_full_count':
                    return $this->unwrap_rest_payload($this->complete_object_cache_full_count(Ultra_Cache_Object_Cache_Manager::get_stats(true)));
                case 'warm_frontpage_html':
                case 'warm_frontpage_html_css':
                    $warm_request = new WP_REST_Request('POST', '/');
                    foreach ($params as $key => $value) {
                        $warm_request->set_param($key, $value);
                    }
                    return 'warm_frontpage_html_css' === $action
                        ? $this->unwrap_rest_payload($this->warm_frontpage_html_css($warm_request))
                        : $this->unwrap_rest_payload($this->warm_frontpage_html($warm_request));
                case 'varnish_test':
                    return $this->unwrap_rest_payload($this->varnish_test());
                case 'varnish_flush_all':
                    $varnish_request = new WP_REST_Request('POST', '/');
                    foreach ($params as $key => $value) {
                        $varnish_request->set_param($key, $value);
                    }
                    return $this->unwrap_rest_payload($this->varnish_flush_all($varnish_request));
                case 'opcache_flush':
                    return $this->unwrap_rest_payload($this->opcache_flush());
                case 'apcu_flush':
                    return $this->unwrap_rest_payload($this->apcu_flush());
                case 'litespeed_flush':
                    return $this->unwrap_rest_payload($this->litespeed_flush());
                case 'external_caches_redetect':
                    return $this->unwrap_rest_payload($this->external_caches_redetect());
                case 'google_fonts_rebuild_cache':
                    $engine = $this->get_engine();
                    if (!$engine || !method_exists($engine, 'rebuild_google_fonts_cache_from_scan_urls')) {
                        return array('success' => false, 'message' => __('Google Fonts rebuild helper is not available.', 'ultracache'));
                    }
                    $draft_urls = array_key_exists('googleFontsScanUrls', $params) && is_array($params['googleFontsScanUrls']) ? $params['googleFontsScanUrls'] : null;
                    $result = $engine->rebuild_google_fonts_cache_from_scan_urls(array(), !empty($params['clear']), 'dashboard', $draft_urls);
                    if (is_array($result) && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_diagnostics')) {
                        $result['diagnostics'] = Ultra_Cache_WP::get_dashboard_diagnostics();
                    }
                    return $result;
                case 'performance_profile':
                    return $this->run_performance_profile_job($params);
            }
        } catch (Throwable $error) {
            return array('success' => false, 'message' => $error->getMessage());
        } catch (Exception $error) {
            return array('success' => false, 'message' => $error->getMessage());
        }

        return array('success' => false, 'message' => __('Unsupported dashboard processing action.', 'ultracache'));
    }

}
