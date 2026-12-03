<?php
/**
 * UltraCache Media Library replacement attachment and generated-size registry.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Registry_Trait
{
    private $media_replacement_transaction_active = false;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom Media Library replacement registry tables with validated table identifiers.

    private function get_media_replacement_generated_path_for_source($source_file, $target_format)
    {
        $target_format = strtolower((string) $target_format);
        if ('avif' === $target_format && method_exists($this, 'get_avif_path_from_source')) {
            return $this->get_avif_path_from_source($source_file);
        }

        if ('webp' === $target_format && method_exists($this, 'get_webp_path_from_source')) {
            return $this->get_webp_path_from_source($source_file);
        }

        return false;
    }

    private function get_media_replacement_mime_for_format($format)
    {
        $format = strtolower((string) $format);
        if ('avif' === $format) {
            return 'image/avif';
        }

        if ('webp' === $format) {
            return 'image/webp';
        }

        return '';
    }

    private function build_media_replacement_public_url($relative_path)
    {
        $uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
        if (empty($uploads['baseurl'])) {
            return '';
        }

        $relative_path = ltrim(str_replace('\\', '/', (string) $relative_path), '/');
        return trailingslashit((string) $uploads['baseurl']) . $relative_path;
    }

    /** Existing replacement storage is transactional; never pretend otherwise. */
    private function begin_media_replacement_transaction(array $tables)
    {
        global $wpdb;
        $tables = array_values(array_unique(array_filter($tables)));
        if (empty($tables)) { return false; }
        $placeholders = implode(',', array_fill(0, count($tables), '%s'));
        $supported = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES t INNER JOIN information_schema.ENGINES e ON e.ENGINE=t.ENGINE WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME IN ($placeholders) AND e.TRANSACTIONS='YES'", $tables
        ));
        $started = (int) $supported === count($tables) && false !== $wpdb->query('START TRANSACTION');
        $this->media_replacement_transaction_active = $started;
        return $started;
    }

    private function reset_media_replacement_registry()
    {
        global $wpdb;

        $tables = array(
            $this->get_media_replacement_file_refs_table_name(),
            $this->get_media_replacement_theme_css_files_table_name(),
            $this->get_media_replacement_refs_table_name(),
            $this->get_media_replacement_ref_index_table_name(),
            $this->get_media_replacement_items_table_name(),
        );

        if (!($wpdb instanceof wpdb) || in_array('', $tables, true)) {
            return false;
        }

        if (!$this->ensure_media_replacement_tables()) { return false; }
        if (!$this->begin_media_replacement_transaction(array_merge($tables, array($this->get_media_replacement_workflow_table_name())))) {
            $this->record_media_replacement_registry_reset_failure('transaction_start_failed');
            return false;
        }
        $stream_state = array();
        $committed = false; $failure = '';
        try {
            $stream_state = $this->get_media_replacement_theme_css_stream_state();
            foreach ($tables as $table) {
                if (false === $wpdb->query($wpdb->prepare('DELETE FROM %i', $table))) {
                    throw new RuntimeException('registry_reset_failed');
                }
            }

            foreach (array(
                'intermediate_expand',
                'database_index_scan',
                'database_reference_specs',
                'theme_css_scan',
                'theme_css_manifest',
            ) as $section) {
                $this->clear_media_replacement_workflow_section($section);
            }

            if (method_exists($this, 'clear_media_replacement_theme_css_stream_state')) {
                $this->clear_media_replacement_theme_css_stream_state(false);
            }

            if (false === $wpdb->query('COMMIT')) { throw new RuntimeException('registry_commit_failed'); }
            $committed = true;
        } catch (Throwable $error) {
            $failure = $error->getMessage();
        } finally {
            if (!$committed) { $wpdb->query('ROLLBACK'); }
            $this->media_replacement_transaction_active = false;
        }
        if (!$committed) { $this->record_media_replacement_registry_reset_failure($failure); return false; }

        // Nontransactional legacy cleanup cannot retract committed registry/state progress.
        foreach (array('temp_path', 'backup_temp_path') as $field) {
            if (!empty($stream_state[$field])) {
                try {
                    if (!ultracache_safe_unlink($stream_state[$field], 'media_replacement_retired_stream')) {
                        $this->record_media_replacement_state_cleanup_failure($stream_state[$field], 'file');
                    }
                } catch (Throwable $error) { $this->record_media_replacement_state_cleanup_failure($stream_state[$field], 'file'); }
            }
        }
        foreach (array(
                'ultracache_media_replacement_active_job_v1',
                'ultracache_media_replacement_active_job_v2',
                'ultracache_media_replacement_readiness_v1',
                'ultracache_media_replacement_ref_index_scan_v1',
                'ultracache_media_replacement_ref_index_specs_v1',
                'ultracache_media_replacement_reference_specs_v1',
                'ultracache_media_replacement_intermediate_expand_v1',
                'ultracache_media_replacement_theme_css_scan_state',
                'ultracache_media_replacement_theme_css_scan_v1',
                'ultracache_media_replacement_theme_css_scan_manifest_v1',
                'ultracache_media_replacement_theme_css_manifest_v1',
                'ultracache_media_replacement_theme_css_stream_state_v1',
                'ultracache_media_replacement_theme_css_stream_v1',
                'ultracache_media_replacement_cli_pause_request_v1',
            ) as $legacy_option) {
                $this->retire_media_replacement_legacy_option($legacy_option);
            }

        return true;
    }

    private function reset_media_replacement_workflow_for_restart(array $saved_state)
    {
        $saved_state = $this->normalize_media_replacement_workflow_state($saved_state);

        $rollback_complete = 'rollback_complete' === (string) ($saved_state['active_step'] ?? '');
        if (!$rollback_complete && $this->media_replacement_has_destructive_progress($saved_state)) {
            return array(
                'success' => false,
                'message' => __('Restart is unavailable after the destructive replacement stage has started.', 'ultracache'),
            );
        }

        if ($this->media_replacement_has_registry_rows()) {
            // Publication cleanup changes files before the SQL registry reset. Revoke
            // the prepared approval first so a failed restart cannot still enter Do.
            $saved_state['status'] = 'failed';
            $saved_state['run_status'] = 'failed';
            $saved_state['active_step'] = $rollback_complete ? 'rollback_complete' : 'prepare_failed';
            $saved_state['prepare_completed_at'] = '';
            $saved_state['pre_do_guard_completed_at'] = '';
            $saved_state['pre_do_plan_fingerprint'] = '';
            $saved_state['confirmation_tokens'] = array();
            $saved_state['last_error'] = __('Replacement restart has not completed. Run Restart Replacement Plan again before continuing.', 'ultracache');
            $this->update_media_replacement_workflow_state($saved_state);
            $publication_cleanup = $this->reset_media_replacement_prepare_publications_for_restart();
            if (empty($publication_cleanup['success'])) {
                return $publication_cleanup;
            }
        }

        if (!$this->reset_media_replacement_registry()) {
            return array(
                'success' => false,
                'message' => __('The Media Library replacement workflow could not be restarted.', 'ultracache'),
            );
        }

        $this->update_media_replacement_workflow_state(array());

        return array('success' => true, 'message' => '');
    }

    /** Fingerprint candidate identities and source/size metadata, with bounded DB reads. */
    private function get_media_replacement_candidate_snapshot()
    {
        global $wpdb;
        $hash = hash_init('sha256');
        $cursor = 0;
        do {
            $ids = $this->get_media_replacement_candidate_attachment_ids_batch($cursor, 200);
            if ('' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception('Candidate inventory could not be read.'); }
            if (empty($ids)) { break; }
            $id_list = implode(',', array_map('absint', $ids));
            // The IN list contains only database-read positive integer attachment IDs.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_mime_type, pm.meta_key, pm.meta_value FROM %i p LEFT JOIN %i pm ON pm.post_id=p.ID AND pm.meta_key IN ('_wp_attached_file','_wp_attachment_metadata') WHERE p.ID IN ($id_list) ORDER BY p.ID ASC, pm.meta_key ASC, pm.meta_id ASC",
                $wpdb->posts, $wpdb->postmeta
            ), ARRAY_A);
            if (!is_array($rows) || '' !== (string) $wpdb->last_error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception('Candidate metadata could not be read.'); }
            foreach ($rows as $row) { hash_update($hash, wp_json_encode($row) . "\n"); }
            $cursor = max($ids);
        } while (count($ids) === 200);
        return hash_final($hash);
    }

    private function get_media_replacement_candidate_attachment_count()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return 0;
        }

        return max(0, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID)
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.post_type = %s
               AND p.post_mime_type IN ('image/jpeg', 'image/png')
               AND pm.meta_key = %s",
            'attachment',
            '_wp_attached_file'
        )));
    }

    private function get_media_replacement_converted_attachment_count()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return 0;
        }

        return max(0, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID)
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.post_type = %s
               AND p.post_mime_type IN ('image/avif', 'image/webp')
               AND pm.meta_key = %s",
            'attachment',
            '_wp_attached_file'
        )));
    }

    private function build_media_replacement_no_candidate_response(array $state, $reset_requested = false)
    {
        $state = $this->normalize_media_replacement_workflow_state($state);
        $has_existing_plan = '' !== (string) ($state['created_at'] ?? '') || $this->media_replacement_has_registry_rows();
        $converted_count = $this->get_media_replacement_converted_attachment_count();
        $message = $converted_count > 0
            ? __('No JPG/PNG attachment candidates were found. The Media Library appears to already contain AVIF/WebP attachment metadata, so restore the database backup or run attachment metadata rollback before restarting the replacement plan.', 'ultracache')
            : __('No JPG/PNG attachment candidates were found for Media Library replacement.', 'ultracache');

        if ($reset_requested && $has_existing_plan) {
            $message = $converted_count > 0
                ? __('Restart Replacement Plan was blocked because no JPG/PNG attachment candidates were found. The existing registry was left untouched. Restore the database backup or roll back attachment metadata before restarting.', 'ultracache')
                : __('Restart Replacement Plan was blocked because no JPG/PNG attachment candidates were found. The existing registry was left untouched.', 'ultracache');
        }

        return array(
            'success'             => true,
            'message'             => $message,
            'version'             => self::MEDIA_REPLACEMENT_DB_VERSION,
            'status'              => 'blocked_no_candidates',
            'blocked'             => true,
            'restartBlocked'      => (bool) ($reset_requested && $has_existing_plan),
            'hasMore'             => false,
            'batchSize'           => 0,
            'batchScanned'        => 0,
            'nextCursor'          => 0,
            'totalCandidates'     => 0,
            'convertedCandidates' => $converted_count,
            'progressPercent'     => 100,
            'scanned'             => 0,
            'matched'             => 0,
            'missingGenerated'    => 0,
            'skipped'             => 0,
            'failed'              => 0,
            'oldTotalSize'        => 0,
            'targetTotalSize'     => 0,
            'registryOnly'        => true,
            'chunked'             => true,
            'nextStep'            => __('Restore the database backup or roll back attachment metadata, then run Restart Replacement Plan again.', 'ultracache'),
        );
    }

    private function get_media_replacement_candidate_attachment_ids_batch($after_id = 0, $limit = 250)
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return array();
        }

        $after_id = max(0, absint($after_id));
        $limit    = max(1, min(1000, absint($limit)));

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.post_type = %s
               AND p.post_mime_type IN ('image/jpeg', 'image/png')
               AND pm.meta_key = %s
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            'attachment',
            '_wp_attached_file',
            $after_id,
            $limit
        ));

        return array_values(array_unique(array_map('absint', (array) $ids)));
    }

    private function get_media_replacement_default_scan_stats()
    {
        return array(
            'scanned'          => 0,
            'matched'          => 0,
            'missingGenerated' => 0,
            'skipped'          => 0,
            'failed'           => 0,
            'oldTotalSize'     => 0,
            'targetTotalSize'  => 0,
        );
    }

    private function normalize_media_replacement_workflow_state(array $state)
    {
        $defaults = array_merge(array(
            'orchestration_version' => self::MEDIA_REPLACEMENT_ORCHESTRATION_VERSION,
            'target_format'        => 'webp',
            'fallback_format'      => 'original',
            'collision_policy'     => 'block',
            'status'               => 'idle',
            'run_status'           => 'idle',
            'active_step'          => '',
            'cursor_attachment_id' => 0,
            'total_candidates'     => 0,
            'created_at'           => '',
            'started_at'           => '',
            'updated_at'           => '',
            'heartbeat_at'         => '',
            'paused_at'            => '',
            'completed_at'         => '',
            'last_error'           => '',
            'workflow_stage'       => 'prepare',
            'workflow_message'     => '',
            'workflow_updated_at'  => '',
            'workflow_verified_at' => '',
            'confirmation_tokens'  => array(),
            'destructive_authorizations' => array(),
            'readiness_completed_at' => '',
            'registry_completed_at'  => '',
            'prepare_started_at'     => '',
            'prepare_completed_at'   => '',
            'prepare_failed_steps'   => array(),
            'prepare_copy_write_failures' => array(),
            'do_started_at'          => '',
            'do_completed_at'        => '',
            'do_failed_step'         => '',
            'do_database_deferred_ref_ids' => array(),
            'do_metadata_deferred_attachment_ids' => array(),
            'do_theme_css_deferred_paths' => array(),
            'do_theme_css_pending_commits' => array(),
            'do_flush_all_completed_at' => '',
            'do_flush_all_message'      => '',
            'verify_started_at'      => '',
            'verify_completed_at'    => '',
            'delete_started_at'      => '',
            'delete_completed_at'    => '',
            'delete_cursor_path' => '',
            'delete_cursor_item_id' => 0,
            'delete_unstored_failure_count' => 0,
            'delete_unstored_failure_message' => '',
            'delete_authorized_at'   => '',
            'delete_authorized_fingerprint' => '',
            'rollback_started_at'    => '',
            'rollback_completed_at'  => '',
            'rollback_flush_all_completed_at' => '',
            'rollback_destination_cursor_item_id' => 0,
            'rollback_destination_failure_state_error' => '',
            'rollback_database_cursor_group_id' => 0,
            'rollback_theme_cursor_file_id' => 0,
            'rollback_metadata_cursor_item_id' => 0,
            'rollback_progress_write_error' => '',
            'verify_destination_cursor_item_id' => 0,
            'verify_destination_checked'        => 0,
            'verify_destination_failed'         => 0,
            'verify_database_cursor_ref_id' => 0,
            'verify_database_checked' => 0,
            'verify_database_failed' => 0,
            'verify_database_not_needed' => 0,
            'verify_metadata_cursor_item_id'    => 0,
            'verify_metadata_checked'           => 0,
            'verify_metadata_failed'            => 0,
            'verify_cleanup_ready'              => false,
            'verify_cleanup_candidates'         => 0,
            'verify_cleanup_blocked_items'       => 0,
            'verify_cleanup_potential_free_bytes'=> 0,
            'verify_cleanup_blockers'            => array(),
            'pre_do_validation_cursor_item_id' => 0,
            'pre_do_validated_items'        => 0,
            'pre_do_validation_failed'      => 0,
            'pre_do_guard_completed_at'     => '',
            'pre_do_plan_fingerprint'       => '',
            'verified_plan_fingerprint'     => '',
            'blocker_groups'                 => 0,
            'blocker_items'                  => 0,
            'unresolved_blocker_groups'      => 0,
            'excluded_attachments'           => 0,
            'blocker_group_decisions'        => array(),
            'blocker_item_overrides'         => 0,
            'decisions_completed_at'         => '',
            'readiness'                       => array(),
            'database_index_scan'             => array(),
            'database_reference_specs'        => array(),
            'intermediate_expand'             => array(),
            'theme_css_scan'                  => array(),
            'theme_css_manifest'              => array(),
            'theme_css_stream'                => array(),
        ), $this->get_media_replacement_default_scan_stats());

        $state = array_merge($defaults, array_intersect_key($state, $defaults));

        $state['orchestration_version'] = self::MEDIA_REPLACEMENT_ORCHESTRATION_VERSION;
        $state['target_format']        = in_array((string) $state['target_format'], array('avif', 'webp'), true) ? (string) $state['target_format'] : 'webp';
        $state['fallback_format']      = ('avif' === $state['target_format'] && 'webp' === (string) $state['fallback_format']) ? 'webp' : 'original';
        $state['collision_policy']     = in_array((string) $state['collision_policy'], array('block', 'overwrite'), true) ? (string) $state['collision_policy'] : 'block';
        $state['status']               = in_array((string) $state['status'], array('idle', 'scanning', 'decisions_required', 'copying', 'validating', 'planning_metadata', 'scanning_database', 'matching_database', 'planning_database', 'scanning_theme', 'planning_theme', 'validating_pre_do', 'applying_metadata', 'applying_database', 'applying_theme', 'verifying_files', 'verifying_metadata', 'verifying_database', 'verifying_theme', 'planning_cleanup', 'deleting_originals', 'rolling_back', 'rollback_complete', 'rollback_failed', 'completed', 'failed'), true) ? (string) $state['status'] : 'idle';
        $state['run_status']           = in_array((string) $state['run_status'], array('idle', 'running', 'paused', 'failed', 'completed'), true) ? (string) $state['run_status'] : 'idle';
        $state['active_step']          = sanitize_key((string) $state['active_step']);
        $state['last_error']           = sanitize_text_field((string) $state['last_error']);
        $prepare_failures = array();
        foreach ((array) $state['prepare_failed_steps'] as $step => $message) {
            $prepare_failures[sanitize_key((string) $step)] = sanitize_text_field((string) $message);
        }
        $state['prepare_failed_steps'] = $prepare_failures;
        $copy_write_failures = array();
        foreach ((array) $state['prepare_copy_write_failures'] as $id => $message) {
            $copy_write_failures[absint($id)] = sanitize_text_field((string) $message);
        }
        $state['prepare_copy_write_failures'] = $copy_write_failures;
        $state['workflow_stage']       = in_array((string) $state['workflow_stage'], array('prepare', 'do', 'verify', 'delete', 'rollback', 'complete'), true) ? (string) $state['workflow_stage'] : 'prepare';
        $state['workflow_message']     = sanitize_text_field((string) $state['workflow_message']);
        $state['workflow_updated_at']  = sanitize_text_field((string) $state['workflow_updated_at']);
        $state['workflow_verified_at'] = sanitize_text_field((string) $state['workflow_verified_at']);

        foreach (array(
            'readiness_completed_at', 'registry_completed_at', 'prepare_started_at', 'prepare_completed_at',
            'do_started_at', 'do_completed_at', 'do_flush_all_completed_at',
            'verify_started_at', 'verify_completed_at', 'delete_started_at',
            'delete_completed_at', 'delete_authorized_at', 'rollback_started_at', 'rollback_completed_at', 'rollback_flush_all_completed_at', 'pre_do_guard_completed_at',
            'decisions_completed_at'
        ) as $timestamp_key) {
            $state[$timestamp_key] = sanitize_text_field((string) $state[$timestamp_key]);
        }
        $state['do_failed_step'] = sanitize_key((string) $state['do_failed_step']);
        $state['do_database_deferred_ref_ids'] = array_values(array_unique(array_filter(array_map('absint', (array) $state['do_database_deferred_ref_ids']))));
        $state['do_metadata_deferred_attachment_ids'] = array_values(array_unique(array_filter(array_map('absint', (array) $state['do_metadata_deferred_attachment_ids']))));
        $state['do_theme_css_deferred_paths'] = array_values(array_unique(array_filter(array_map('wp_normalize_path', (array) $state['do_theme_css_deferred_paths']))));
        $state['do_theme_css_pending_commits'] = array_filter((array) $state['do_theme_css_pending_commits'], 'is_array');
        $state['do_flush_all_message'] = sanitize_text_field((string) $state['do_flush_all_message']);
        $state['pre_do_plan_fingerprint'] = sanitize_text_field((string) $state['pre_do_plan_fingerprint']);
        $state['verified_plan_fingerprint'] = sanitize_text_field((string) $state['verified_plan_fingerprint']);
        $state['delete_authorized_fingerprint'] = sanitize_text_field((string) $state['delete_authorized_fingerprint']);
        $state['delete_cursor_path'] = wp_normalize_path((string) $state['delete_cursor_path']);
        $state['delete_cursor_item_id'] = max(0, (int) $state['delete_cursor_item_id']);
        $state['delete_unstored_failure_count'] = max(0, (int) $state['delete_unstored_failure_count']);
        $state['delete_unstored_failure_message'] = sanitize_text_field((string) $state['delete_unstored_failure_message']);

        $state['verify_destination_cursor_item_id'] = max(0, absint($state['verify_destination_cursor_item_id']));
        $state['rollback_destination_cursor_item_id'] = max(0, (int) $state['rollback_destination_cursor_item_id']);
        $state['rollback_destination_failure_state_error'] = sanitize_text_field((string) $state['rollback_destination_failure_state_error']);
        foreach (array('rollback_database_cursor_group_id', 'rollback_theme_cursor_file_id', 'rollback_metadata_cursor_item_id') as $key) { $state[$key] = max(0, (int) $state[$key]); }
        $state['rollback_progress_write_error'] = sanitize_text_field((string) $state['rollback_progress_write_error']);
        $state['verify_destination_checked']        = max(0, (int) $state['verify_destination_checked']);
        $state['verify_destination_failed']         = max(0, (int) $state['verify_destination_failed']);
        $state['verify_database_cursor_ref_id'] = max(0, absint($state['verify_database_cursor_ref_id']));
        $state['verify_database_checked'] = max(0, (int) $state['verify_database_checked']);
        $state['verify_database_failed'] = max(0, (int) $state['verify_database_failed']);
        $state['verify_database_not_needed'] = max(0, (int) $state['verify_database_not_needed']);
        $state['verify_metadata_cursor_item_id']    = max(0, absint($state['verify_metadata_cursor_item_id']));
        $state['verify_metadata_checked']           = max(0, (int) $state['verify_metadata_checked']);
        $state['verify_metadata_failed']            = max(0, (int) $state['verify_metadata_failed']);
        $state['verify_cleanup_ready']              = !empty($state['verify_cleanup_ready']);
        $state['verify_cleanup_candidates']         = max(0, (int) $state['verify_cleanup_candidates']);
        $state['verify_cleanup_blocked_items']       = max(0, (int) $state['verify_cleanup_blocked_items']);
        $state['verify_cleanup_potential_free_bytes']= max(0, (int) $state['verify_cleanup_potential_free_bytes']);

        $cleanup_blockers = array();
        foreach ((array) $state['verify_cleanup_blockers'] as $blocker) {
            if (!is_array($blocker)) {
                continue;
            }
            $cleanup_blockers[] = array(
                'code'    => sanitize_key((string) ($blocker['code'] ?? '')),
                'message' => sanitize_text_field((string) ($blocker['message'] ?? '')),
                'count'   => max(0, (int) ($blocker['count'] ?? 0)),
            );
        }
        $state['verify_cleanup_blockers'] = $cleanup_blockers;
        $state['pre_do_validation_cursor_item_id'] = max(0, absint($state['pre_do_validation_cursor_item_id']));
        $state['pre_do_validated_items']        = max(0, (int) $state['pre_do_validated_items']);
        $state['pre_do_validation_failed']      = max(0, (int) $state['pre_do_validation_failed']);
        $state['blocker_groups']                 = max(0, (int) $state['blocker_groups']);
        $state['blocker_items']                  = max(0, (int) $state['blocker_items']);
        $state['unresolved_blocker_groups']      = max(0, (int) $state['unresolved_blocker_groups']);
        $state['excluded_attachments']           = max(0, (int) $state['excluded_attachments']);

        $group_decisions = array();
        foreach ((array) $state['blocker_group_decisions'] as $code => $decision) {
            $code = sanitize_key((string) $code);
            $decision = sanitize_key((string) $decision);
            if ('' !== $code && '' !== $decision) {
                $group_decisions[$code] = $decision;
            }
        }
        $state['blocker_group_decisions'] = $group_decisions;
        $state['blocker_item_overrides'] = max(0, (int) $state['blocker_item_overrides']);

        foreach (array('created_at', 'started_at', 'updated_at', 'heartbeat_at', 'paused_at', 'completed_at') as $timestamp_key) {
            $state[$timestamp_key] = sanitize_text_field((string) $state[$timestamp_key]);
        }
        $state['confirmation_tokens'] = $this->normalize_media_replacement_confirmation_tokens($state['confirmation_tokens']);
        $state['destructive_authorizations'] = $this->normalize_media_replacement_destructive_authorizations($state['destructive_authorizations']);
        $state['cursor_attachment_id'] = max(0, absint($state['cursor_attachment_id']));
        $state['total_candidates']     = max(0, (int) $state['total_candidates']);

        foreach (array_keys($this->get_media_replacement_default_scan_stats()) as $key) {
            $state[$key] = max(0, (int) $state[$key]);
        }
        foreach (array('readiness', 'database_index_scan', 'database_reference_specs', 'intermediate_expand', 'theme_css_scan', 'theme_css_manifest', 'theme_css_stream') as $section) {
            $state[$section] = is_array($state[$section]) ? $state[$section] : array();
        }

        return $state;
    }

    private function update_media_replacement_workflow_state(array $state)
    {
        $state = $this->normalize_media_replacement_workflow_state($state);
        return $this->store_media_replacement_workflow_state($state);
    }

    private function insert_media_replacement_scan_item($attachment_id, array $data)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return false;
        }

        $now = current_time('mysql', true);
        $row = array_merge(array(
            'job_id'             => '',
            'attachment_id'      => absint($attachment_id),
            'item_scope'         => 'main',
            'size_name'          => '',
            'old_path_hash'      => '',
            'source_format'      => '',
            'target_format'      => '',
            'fallback_format'    => '',
            'old_relative_path'  => '',
            'old_url'            => '',
            'old_file_path'      => '',
            'generated_file_path'=> '',
            'new_relative_path'  => '',
            'new_url'            => '',
            'new_file_path'      => '',
            'old_mime'           => '',
            'new_mime'           => '',
            'old_size'           => 0,
            'old_file_hash'      => '',
            'new_size'           => 0,
            'destination_existed'       => 0,
            'destination_overwritten'   => 0,
            'destination_previous_size' => 0,
            'destination_previous_hash' => '',
            'destination_backup_path'   => '',
            'destination_backup_size'   => 0,
            'destination_backup_hash'   => '',
            'destination_published_size'=> 0,
            'destination_published_hash'=> '',
            'old_metadata_json'  => '',
            'new_metadata_json'  => '',
            'blocker_code'       => '',
            'blocker_detail'     => null,
            'decision'           => '',
            'decision_generation'=> '',
            'decided_by'         => 0,
            'decided_at'         => null,
            'status'             => 'pending',
            'error_message'      => null,
            'created_at'         => $now,
            'updated_at'         => $now,
        ), $data);

        $row['job_id']        = ''; // Legacy schema column; the singleton workflow never selects by it.
        $row['attachment_id'] = absint($row['attachment_id']);
        $row['item_scope']    = in_array((string) $row['item_scope'], array('main', 'intermediate'), true) ? (string) $row['item_scope'] : 'main';
        $row['size_name']     = substr(sanitize_key((string) $row['size_name']), 0, 64);
        if ('main' === $row['item_scope']) {
            $row['size_name'] = '';
        }
        $row['old_path_hash'] = '' !== (string) $row['old_path_hash'] ? substr(sanitize_text_field((string) $row['old_path_hash']), 0, 32) : md5((string) $row['old_relative_path']);
        $row['old_size']      = max(0, (int) $row['old_size']);
        $row['old_file_hash'] = preg_match('/^[a-f0-9]{64}$/', strtolower((string) $row['old_file_hash'])) ? strtolower((string) $row['old_file_hash']) : '';
        $row['new_size']      = max(0, (int) $row['new_size']);
        $row['destination_existed']       = !empty($row['destination_existed']) ? 1 : 0;
        $row['destination_overwritten']   = !empty($row['destination_overwritten']) ? 1 : 0;
        $row['destination_previous_size'] = max(0, (int) $row['destination_previous_size']);
        $row['destination_previous_hash'] = preg_match('/^[a-f0-9]{64}$/', strtolower((string) $row['destination_previous_hash'])) ? strtolower((string) $row['destination_previous_hash']) : '';
        $row['destination_backup_path']   = wp_normalize_path((string) $row['destination_backup_path']);
        $row['destination_backup_size']   = max(0, (int) $row['destination_backup_size']);
        $row['destination_backup_hash']   = preg_match('/^[a-f0-9]{64}$/', strtolower((string) $row['destination_backup_hash'])) ? strtolower((string) $row['destination_backup_hash']) : '';
        $row['destination_published_size']= max(0, (int) $row['destination_published_size']);
        $row['destination_published_hash']= preg_match('/^[a-f0-9]{64}$/', strtolower((string) $row['destination_published_hash'])) ? strtolower((string) $row['destination_published_hash']) : '';
        $row['blocker_code'] = sanitize_key((string) $row['blocker_code']);
        $row['blocker_detail'] = null === $row['blocker_detail'] ? null : sanitize_text_field((string) $row['blocker_detail']);
        $row['decision'] = sanitize_key((string) $row['decision']);
        $row['decision_generation'] = ''; // Save records choice origin/default here; never an approval or freshness gate.
        $row['decided_by'] = max(0, absint($row['decided_by']));
        $row['decided_at'] = null === $row['decided_at'] ? null : sanitize_text_field((string) $row['decided_at']);
        $row['status']        = in_array($row['status'], array('pending', 'blocked', 'blocked_dependency', 'excluded', 'matched', 'copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'cleanup_deleting', 'cleanup_deleted', 'cleanup_failed', 'metadata_restored', 'metadata_failed', 'metadata_rollback_failed', 'backup_restore_failed', 'skipped', 'failed'), true) ? $row['status'] : 'pending';

        $format = array(
            '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d',
            '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s',
            '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s'
        );

        return false !== $wpdb->replace($items_table, $row, $format);
    }

    private function get_media_replacement_registry_status_counts()
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $counts = array(
            'matched' => 0,
            'blocked' => 0,
            'excluded'=> 0,
            'skipped' => 0,
            'failed'  => 0,
        );

        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return $counts;
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT status, COUNT(*) AS rows_count FROM %i GROUP BY status',
                $items_table
            ),
            ARRAY_A
        );

        foreach ((array) $rows as $row) {
            $status = sanitize_key((string) ($row['status'] ?? ''));
            if (array_key_exists($status, $counts)) {
                $counts[$status] = max(0, (int) ($row['rows_count'] ?? 0));
            }
        }

        return $counts;
    }

    private function get_media_replacement_original_file_hash($path)
    {
        return (string) $this->get_media_replacement_file_fingerprint($path)['hash'];
    }


    private function scan_media_replacement_attachment_item($attachment_id, $target_format, $fallback_format)
    {
        $stats = $this->get_media_replacement_default_scan_stats();
        $stats['scanned'] = 1;

        $attachment_id = absint($attachment_id);
        if ($attachment_id <= 0) {
            $stats['failed'] = 1;
            return $stats;
        }

        $source_file = get_attached_file($attachment_id);
        $old_mime    = (string) get_post_mime_type($attachment_id);
        $source_file = is_string($source_file) ? wp_normalize_path($source_file) : '';
        $source_format = preg_match('/\.png$/i', $source_file) ? 'png' : 'jpeg';

        $metadata       = wp_get_attachment_metadata($attachment_id);
        $metadata       = is_array($metadata) ? $metadata : array();
        $metadata_json  = wp_json_encode($metadata);
        $relative_path  = $this->get_media_replacement_readiness_source_relative_path($source_file);
        $source_eligible = '' !== $relative_path && preg_match('/\.(?:jpe?g|png)$/i', $source_file)
            && $this->optimized_storage_readable_source_exists($source_file);
        $generated_path = $source_eligible ? $this->get_media_replacement_generated_path_for_source($source_file, $target_format) : '';
        $old_size       = $source_eligible && function_exists('ultracache_safe_filesize') ? (int) ultracache_safe_filesize($source_file, 'media_replacement_scan_source_size') : 0;
        $old_file_hash  = $source_eligible ? $this->get_media_replacement_original_file_hash($source_file) : '';
        $target_size    = 0;
        $status         = 'matched';
        $error_message  = null;
        $blocker_code   = '';
        $blocker_detail = '';
        $destination_plan = array();

        if (!$source_eligible) {
            $status = 'blocked';
            if ('' === $source_file) {
                $blocker_code = 'source_path_unavailable';
                $blocker_detail = __('Attachment metadata does not provide the main source path.', 'ultracache');
            } elseif ('' === $relative_path) {
                $blocker_code = 'source_outside_uploads';
                $blocker_detail = __('The main source is outside the WordPress uploads directory.', 'ultracache');
            } elseif (!preg_match('/\.(?:jpe?g|png)$/i', $source_file)) {
                $blocker_code = 'unsupported_source';
                $blocker_detail = __('The main source is not a JPG/PNG image.', 'ultracache');
            } else {
                $blocker_code = 'source_missing';
                $blocker_detail = __('The main source file is missing or unreadable.', 'ultracache');
            }
            $error_message = $blocker_detail;
        } elseif ('' === $old_file_hash) {
            $status = 'blocked';
            $blocker_code = 'original_fingerprint_unavailable';
            $blocker_detail = __('The original image fingerprint could not be recorded safely.', 'ultracache');
            $error_message = $blocker_detail;
        } elseif (!$generated_path || !$this->optimized_storage_path_exists($generated_path, true) || !$this->is_valid_generated_media_file($generated_path, $target_format, 'media_replacement_scan_generated_validate')) {
            $status = 'blocked';
            $default_detail = sprintf(
                /* translators: %s: target image format. */
                __('No valid UltraCache generated %s file was found for this attachment.', 'ultracache'),
                strtoupper($target_format)
            );
            $queue_blocker = $this->get_media_replacement_scan_queue_blocker($attachment_id, $relative_path, $target_format, 'generated_target_missing', $default_detail);
            $blocker_code = (string) $queue_blocker['code'];
            $blocker_detail = (string) $queue_blocker['detail'];
            $error_message = $blocker_detail;
        } else {
            $target_size = function_exists('ultracache_safe_filesize') ? (int) ultracache_safe_filesize($generated_path, 'media_replacement_scan_generated_size') : 0;
            $destination_plan = $this->get_media_replacement_scan_destination_plan($relative_path, $target_format, $generated_path);
            if (!empty($destination_plan['blocker_code'])) {
                $status = 'blocked';
                $blocker_code = (string) $destination_plan['blocker_code'];
                $blocker_detail = (string) $destination_plan['blocker_detail'];
                $error_message = $blocker_detail;
            }
        }

        $inserted = $this->insert_media_replacement_scan_item($attachment_id, array(
            'source_format'       => $source_format,
            'target_format'       => $target_format,
            'fallback_format'     => $fallback_format,
            'item_scope'          => 'main',
            'size_name'           => '',
            'old_path_hash'       => '' !== (string) $relative_path ? md5($relative_path) : '',
            'old_relative_path'   => $relative_path,
            'old_url'             => $this->build_media_replacement_public_url($relative_path),
            'old_file_path'       => $source_file,
            'generated_file_path' => $generated_path ? wp_normalize_path((string) $generated_path) : '',
            'new_relative_path'  => (string) ($destination_plan['new_relative_path'] ?? ''),
            'new_url'            => (string) ($destination_plan['new_url'] ?? ''),
            'new_file_path'      => (string) ($destination_plan['new_file_path'] ?? ''),
            'destination_existed' => max(0, (int) ($destination_plan['destination_existed'] ?? 0)),
            'destination_previous_size' => max(0, (int) ($destination_plan['destination_previous_size'] ?? 0)),
            'destination_previous_hash' => (string) ($destination_plan['destination_previous_hash'] ?? ''),
            'old_mime'            => $old_mime,
            'new_mime'            => $this->get_media_replacement_mime_for_format($target_format),
            'old_size'            => $old_size,
            'old_file_hash'       => $old_file_hash,
            'new_size'            => $target_size,
            'old_metadata_json'   => is_string($metadata_json) ? $metadata_json : '{}',
            'status'              => $status,
            'blocker_code'        => $blocker_code,
            'blocker_detail'      => $blocker_detail,
            'error_message'       => $error_message,
        ));

        if (!$inserted) {
            $stats['failed'] = 1;
            return $stats;
        }

        if ('matched' === $status) {
            $stats['matched'] = 1;
            $stats['oldTotalSize'] = max(0, $old_size);
            $stats['targetTotalSize'] = max(0, $target_size);
        } else {
            $stats['missingGenerated'] = in_array($blocker_code, array('generated_target_missing', 'conversion_pending', 'color_profile_unreadable', 'target_invalid'), true) ? 1 : 0;
            $stats['skipped'] = 1;
        }

        $intermediate_stats = $this->expand_media_replacement_item_intermediate_sizes(array(
            'attachment_id'      => $attachment_id,
            'item_scope'         => 'main',
            'size_name'          => '',
            'source_format'      => $source_format,
            'target_format'      => $target_format,
            'fallback_format'    => $fallback_format,
            'old_relative_path'  => $relative_path,
            'old_url'            => $this->build_media_replacement_public_url($relative_path),
            'old_file_path'      => $this->get_media_replacement_size_base_file($source_file, $metadata),
            'old_mime'           => $old_mime,
            'old_metadata_json'  => is_string($metadata_json) ? $metadata_json : '{}',
            'status'             => $status,
        ));

        $stats['matched']          += isset($intermediate_stats['matched_sizes']) ? max(0, (int) $intermediate_stats['matched_sizes']) : 0;
        $stats['missingGenerated'] += isset($intermediate_stats['missing_generated']) ? max(0, (int) $intermediate_stats['missing_generated']) : 0;
        $stats['skipped']          += isset($intermediate_stats['skipped_sizes']) ? max(0, (int) $intermediate_stats['skipped_sizes']) : 0;
        $stats['failed']           += isset($intermediate_stats['failed_sizes']) ? max(0, (int) $intermediate_stats['failed_sizes']) : 0;
        $stats['oldTotalSize']     += isset($intermediate_stats['old_total_size']) ? max(0, (int) $intermediate_stats['old_total_size']) : 0;
        $stats['targetTotalSize']  += isset($intermediate_stats['target_total_size']) ? max(0, (int) $intermediate_stats['target_total_size']) : 0;

        return $stats;
    }

    public function scan_media_library_replacement_eligible_items($args = array())
    {
        if (!$this->ensure_media_replacement_tables()) {
            return array(
                'success' => false,
                'message' => __('Media Library replacement registry tables could not be created.', 'ultracache'),
            );
        }

        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'reset_settings_cache')) {
            Ultra_Cache_WP::reset_settings_cache();
        }

        $args = is_array($args) ? $args : array();
        list($target_format, $fallback_format) = $this->get_media_replacement_current_output_policy();

        $requested_collision_policy = isset($args['collision_policy']) ? sanitize_key((string) $args['collision_policy']) : (isset($args['collisionPolicy']) ? sanitize_key((string) $args['collisionPolicy']) : 'block');
        $requested_collision_policy = in_array($requested_collision_policy, array('block', 'overwrite'), true) ? $requested_collision_policy : 'block';
        $reset       = !empty($args['reset']) || !empty($args['start']);
        $batch_size  = isset($args['limit']) ? absint($args['limit']) : 100;
        $batch_size  = max(1, min(250, $batch_size));
        $saved       = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $has_plan    = '' !== (string) $saved['created_at'] || $this->media_replacement_has_registry_rows();
        $start_new   = $reset
            || !$has_plan
            || $target_format !== (string) $saved['target_format']
            || $fallback_format !== (string) $saved['fallback_format'];

        if ($start_new) {
            $candidate_count = $this->get_media_replacement_candidate_attachment_count();
            if ($candidate_count <= 0) {
                return $this->build_media_replacement_no_candidate_response($saved, $reset);
            }

            if ($has_plan) {
                $restart_cleanup = $this->reset_media_replacement_workflow_for_restart($saved);
                if (empty($restart_cleanup['success'])) {
                    return array(
                        'success' => false,
                        'blocked' => true,
                        'status'  => 'replacement_restart_cleanup_blocked',
                        'message' => (string) ($restart_cleanup['message'] ?? __('The Media Library replacement workflow could not be restarted.', 'ultracache')),
                        'hasMore' => false,
                    );
                }
            } elseif (!$this->reset_media_replacement_registry()) {
                return array(
                    'success' => false,
                    'message' => __('The replacement registry could not be initialized.', 'ultracache'),
                );
            }

            $now = current_time('mysql', true);
            $readiness_state = $this->normalize_media_replacement_readiness_state((array) ($saved['readiness'] ?? array()));
            $state = $this->update_media_replacement_workflow_state(array(
                'target_format'        => $target_format,
                'fallback_format'      => $fallback_format,
                'collision_policy'     => $requested_collision_policy,
                'status'               => 'scanning',
                'run_status'           => 'running',
                'active_step'          => 'registry_scan',
                'cursor_attachment_id' => 0,
                'total_candidates'     => $candidate_count,
                'created_at'           => $now,
                'started_at'           => $now,
                'prepare_started_at'   => $now,
                'updated_at'           => $now,
                'heartbeat_at'         => $now,
                'completed_at'         => '',
                'prepare_completed_at' => '',
                'pre_do_validation_cursor_item_id' => 0,
                'pre_do_validated_items'      => 0,
                'pre_do_validation_failed'    => 0,
                'pre_do_guard_completed_at'   => '',
                'pre_do_plan_fingerprint'     => '',
                'verified_plan_fingerprint'   => '',
                'readiness_completed_at' => sanitize_text_field((string) ($readiness_state['completed_at'] ?? '')),
                'registry_completed_at'  => '',
                'readiness'             => $readiness_state,
                'workflow_stage'       => 'prepare',
                'workflow_message'     => __('Prepare is building the replacement registry.', 'ultracache'),
                'workflow_updated_at'  => $now,
            ));
        } else {
            $state = $saved;
            if ('failed' === $state['run_status'] || 'failed' === $state['status']) {
                return array(
                    'success' => false,
                    'blocked' => true,
                    'status'  => 'prepare_failed',
                    'message' => $state['last_error'] ?: __('Prepare failed. Restart Prepare to build a clean replacement plan.', 'ultracache'),
                    'hasMore' => false,
                );
            }

            // Registry completion is a durable phase milestone; Resume continues
            // with the file work already discovered and saved.
            if ('' !== (string) $state['registry_completed_at']) {
                if ('registry_scan' === (string) $state['active_step']) {
                    $state['status'] = 'copying';
                    $state['run_status'] = 'running';
                    $state['active_step'] = 'copy';
                    $state['workflow_message'] = __('Replacement registry is complete. Prepare is copying and validating destination files.', 'ultracache');
                    $state['workflow_updated_at'] = current_time('mysql', true);
                    $state['heartbeat_at'] = current_time('mysql', true);
                    $state['updated_at'] = current_time('mysql', true);
                    $state = $this->update_media_replacement_workflow_state($state);
                }

                return array(
                    'success'        => true,
                    'status'         => $state['status'],
                    'runStatus'      => $state['run_status'],
                    'activeStep'     => $state['active_step'],
                    'message'        => $state['workflow_message'],
                    'hasMore'        => false,
                    'batchProcessed' => 0,
                    'processed'      => (int) $state['scanned'],
                    'total'          => (int) $state['total_candidates'],
                );
            }

            $state['status'] = 'scanning';
            $state['run_status'] = 'running';
            $state['active_step'] = 'registry_scan';
            $state['heartbeat_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $state = $this->update_media_replacement_workflow_state($state);
        }

        $ids = $this->get_media_replacement_candidate_attachment_ids_batch($state['cursor_attachment_id'], $batch_size);
        $batch_stats = $this->get_media_replacement_default_scan_stats();
        $last_id = $state['cursor_attachment_id'];
        $processed_ids = 0;

        foreach ($ids as $attachment_id) {
            $attachment_id = absint($attachment_id);
            if ($attachment_id <= 0) {
                continue;
            }

            $item_stats = $this->scan_media_replacement_attachment_item($attachment_id, $target_format, $fallback_format);
            foreach (array_keys($batch_stats) as $key) {
                $batch_stats[$key] += isset($item_stats[$key]) ? max(0, (int) $item_stats[$key]) : 0;
            }
            $last_id = max($last_id, $attachment_id);
            $processed_ids++;
        }

        foreach (array_keys($this->get_media_replacement_default_scan_stats()) as $key) {
            $state[$key] += $batch_stats[$key];
        }
        $state['cursor_attachment_id'] = $last_id;

        $has_more = !empty($this->get_media_replacement_candidate_attachment_ids_batch($last_id, 1));
        $state['heartbeat_at'] = current_time('mysql', true);
        $state['updated_at'] = current_time('mysql', true);
        $registry_blocked = 0;

        if (!$has_more) {
            $registry_status_counts = $this->get_media_replacement_registry_status_counts();
            $registry_blocked = max(0, (int) ($registry_status_counts['blocked'] ?? 0));
            $registry_skipped = max(0, (int) ($registry_status_counts['skipped'] ?? 0));
            $registry_failed = max(0, (int) ($registry_status_counts['failed'] ?? 0));
            $scan_failed = max(0, (int) $state['failed']);
            $state['skipped'] = $registry_skipped;
            $state['failed'] = max($scan_failed, $registry_failed);
            if ($registry_skipped > 0 || $state['failed'] > 0) {
                $state['status'] = 'failed';
                $state['run_status'] = 'failed';
                $state['active_step'] = 'prepare_failed';
                $state['last_error'] = __('One or more file registry records could not be saved during Prepare.', 'ultracache');
            } else {
                $state['registry_completed_at'] = current_time('mysql', true);
            }

            if ('failed' !== $state['run_status'] && $registry_blocked > 0) {
                $blocker_summary = $this->get_media_replacement_blocker_summary();
                $state['status'] = 'copying';
                $state['run_status'] = 'running';
                $state['active_step'] = 'copy';
                $state['blocker_groups'] = max(0, (int) ($blocker_summary['groupCount'] ?? 0));
                $state['blocker_items'] = max(0, (int) ($blocker_summary['affectedVariants'] ?? $registry_blocked));
                $state['unresolved_blocker_groups'] = max(0, (int) ($blocker_summary['unresolvedGroups'] ?? 0));
                $state['workflow_message'] = sprintf(
                    /* translators: 1: blocker groups, 2: affected attachments. */
                    __('Prepare recorded %1$d blocker group(s) affecting %2$d attachment(s) and is continuing the remaining discovery and planning work.', 'ultracache'),
                    (int) $state['blocker_groups'],
                    max(0, (int) ($blocker_summary['affectedAttachments'] ?? 0))
                );
                $state['workflow_updated_at'] = current_time('mysql', true);
                $state['last_error'] = '';
            } elseif ('failed' !== $state['run_status']) {
                $state['status'] = 'copying';
                $state['run_status'] = 'running';
                $state['active_step'] = 'copy';
                $state['workflow_message'] = __('Replacement registry is complete. Prepare is copying and validating destination files.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
            }
        }
        $state = $this->update_media_replacement_workflow_state($state);

        $progress = $state['total_candidates'] > 0 ? min(100, round(($state['scanned'] / $state['total_candidates']) * 100, 1)) : 100;
        $success = 'failed' !== $state['run_status'];
        $message = !$success
            ? $state['last_error']
            : (!$has_more && $registry_blocked > 0
                ? $state['workflow_message']
                : ($has_more
                    ? sprintf(
                        /* translators: %1$d: scanned attachment count; %2$d: total candidate attachment count. */
                        __('Replacement registry scan: %1$d of %2$d JPG/PNG attachments scanned.', 'ultracache'),
                        (int) $state['scanned'],
                        (int) $state['total_candidates']
                    )
                    : sprintf(
                        /* translators: %1$d: registry mapping count; %2$d: scanned attachment count. */
                        __('Replacement registry contains %1$d main/intermediate file mappings from %2$d attachments.', 'ultracache'),
                        (int) $state['matched'],
                        (int) $state['scanned']
                    )));

        return array(
            'success'          => $success,
            'message'          => $message,
            'version'          => self::MEDIA_REPLACEMENT_DB_VERSION,
            'targetFormat'     => $target_format,
            'fallbackFormat'   => $fallback_format,
            'status'           => $state['status'],
            'activeStep'       => $state['active_step'],
            'hasMore'          => $has_more,
            'batchSize'        => $batch_size,
            'batchScanned'     => (int) $batch_stats['scanned'],
            'nextCursor'       => (int) $state['cursor_attachment_id'],
            'totalCandidates'  => (int) $state['total_candidates'],
            'progressPercent'  => $progress,
            'scanned'          => (int) $state['scanned'],
            'matched'          => (int) $state['matched'],
            'missingGenerated' => (int) $state['missingGenerated'],
            'skipped'          => (int) $state['skipped'],
            'failed'           => (int) $state['failed'],
            'oldTotalSize'     => (int) $state['oldTotalSize'],
            'targetTotalSize'  => (int) $state['targetTotalSize'],
            'registryOnly'     => true,
            'chunked'          => true,
            'nextStep'         => $has_more
                ? __('Continue the server-backed registry scan.', 'ultracache')
                : ($success ? __('The next Prepare chunk copies replacement files into their final WordPress uploads locations.', 'ultracache') : __('Restart Prepare after resolving the registry mismatch.', 'ultracache')),
        );
    }


    private function get_media_replacement_intermediate_expand_state()
    {
        return $this->get_media_replacement_workflow_section('intermediate_expand');
    }

    private function update_media_replacement_intermediate_expand_state(array $state)
    {
        $defaults = array(
            'status'             => 'idle',
            'cursor_item_id'     => 0,
            'processed_items'    => 0,
            'scanned_sizes'      => 0,
            'matched_sizes'      => 0,
            'existing_sizes'     => 0,
            'missing_generated'  => 0,
            'skipped_sizes'      => 0,
            'failed_sizes'       => 0,
            'old_total_size'     => 0,
            'target_total_size'  => 0,
            'created_at'         => '',
            'updated_at'         => '',
            'completed_at'       => '',
        );
        $state = array_merge($defaults, array_intersect_key($state, $defaults));
        $state['status'] = in_array((string) $state['status'], array('idle', 'expanding', 'completed', 'failed'), true) ? (string) $state['status'] : 'idle';
        $state['cursor_item_id'] = max(0, absint($state['cursor_item_id']));
        foreach (array('processed_items', 'scanned_sizes', 'matched_sizes', 'existing_sizes', 'missing_generated', 'skipped_sizes', 'failed_sizes', 'old_total_size', 'target_total_size') as $key) {
            $state[$key] = max(0, (int) $state[$key]);
        }
        $this->update_media_replacement_workflow_section('intermediate_expand', $state);
        return $state;
    }

    private function get_media_replacement_main_items_for_intermediate_expand($after_item_id = 0, $limit = 50)
    {
        global $wpdb;

        $items_table   = $this->get_media_replacement_items_table_name();
        $after_item_id = max(0, absint($after_item_id));
        $limit         = max(1, min(250, absint($limit)));

        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, source_format, target_format, fallback_format, old_relative_path, old_url, old_file_path, old_mime, old_metadata_json, status FROM %i WHERE item_scope = %s AND id > %d AND status IN (%s, %s, %s, %s, %s) ORDER BY id ASC LIMIT %d',
                $items_table,
                'main',
                $after_item_id,
                'matched',
                'copied',
                'metadata_ready',
                'metadata_updated',
                'refs_scanned',
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : array();
    }

    private function get_media_replacement_variant_item_status($attachment_id, $item_scope, $size_name)
    {
        global $wpdb;

        $items_table   = $this->get_media_replacement_items_table_name();
        $attachment_id = absint($attachment_id);
        $item_scope    = in_array((string) $item_scope, array('main', 'intermediate'), true) ? (string) $item_scope : 'main';
        $size_name     = 'intermediate' === $item_scope ? substr(sanitize_key((string) $size_name), 0, 64) : '';

        if ('' === $items_table || $attachment_id <= 0 || !($wpdb instanceof wpdb)) {
            return '';
        }

        $status = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT status FROM %i WHERE attachment_id = %d AND item_scope = %s AND size_name = %s LIMIT 1',
                $items_table,
                $attachment_id,
                $item_scope,
                $size_name
            )
        );

        return is_string($status) ? sanitize_key($status) : '';
    }

    private function get_media_replacement_intermediate_size_stats_defaults()
    {
        return array(
            'processed_items'   => 0,
            'scanned_sizes'     => 0,
            'matched_sizes'     => 0,
            'existing_sizes'    => 0,
            'missing_generated' => 0,
            'skipped_sizes'     => 0,
            'failed_sizes'      => 0,
            'old_total_size'    => 0,
            'target_total_size' => 0,
        );
    }

    private function get_media_replacement_relative_size_path($main_relative_path, $size_file)
    {
        $main_relative_path = ltrim(str_replace('\\', '/', (string) $main_relative_path), '/');
        $size_file          = ltrim(str_replace('\\', '/', (string) $size_file), '/');

        if ('' === $main_relative_path || '' === $size_file || false !== strpos($size_file, "\0") || false !== strpos($size_file, '..')) {
            return '';
        }

        foreach (explode('/', $size_file) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                return '';
            }
        }

        $directory = wp_normalize_path(dirname($main_relative_path));
        $directory = ('.' === $directory || '/' === $directory) ? '' : trim($directory, '/');

        return ('' !== $directory ? trailingslashit($directory) : '') . $size_file;
    }

    private function expand_media_replacement_item_intermediate_sizes(array $row)
    {
        $stats = $this->get_media_replacement_intermediate_size_stats_defaults();
        $stats['processed_items'] = 1;

        $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
        $target_format = isset($row['target_format']) ? sanitize_key((string) $row['target_format']) : '';
        $fallback      = isset($row['fallback_format']) ? sanitize_key((string) $row['fallback_format']) : '';
        $main_file     = isset($row['old_file_path']) ? wp_normalize_path((string) $row['old_file_path']) : '';
        $main_relative = isset($row['old_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['old_relative_path']), '/') : '';
        $metadata      = $this->decode_media_replacement_json_array(isset($row['old_metadata_json']) ? (string) $row['old_metadata_json'] : '');

        if ($attachment_id <= 0 || !in_array($target_format, array('avif', 'webp'), true)) {
            $stats['failed_sizes'] = 1;
            return $stats;
        }

        if (empty($metadata['sizes']) || !is_array($metadata['sizes'])) {
            return $stats;
        }

        $base_dir = '' !== $main_file ? wp_normalize_path(dirname($main_file)) : '';
        foreach ($metadata['sizes'] as $raw_size_name => $size_data) {
            if (!is_array($size_data) || empty($size_data['file'])) {
                continue;
            }

            $size_name = substr(sanitize_key((string) $raw_size_name), 0, 64);
            if ('' === $size_name) {
                continue;
            }

            $existing_status = $this->get_media_replacement_variant_item_status( $attachment_id, 'intermediate', $size_name);
            if ('' !== $existing_status) {
                $stats['existing_sizes']++;
                continue;
            }

            $size_file = ltrim(str_replace('\\', '/', (string) $size_data['file']), '/');
            if ('' === $size_file || false !== strpos($size_file, "\0") || false !== strpos($size_file, '..') || !preg_match('/\.(?:jpe?g|png)$/i', $size_file)) {
                continue;
            }

            $source_file = '' !== $base_dir ? trailingslashit($base_dir) . $size_file : '';
            $source_file = wp_normalize_path($source_file);
            $relative_path = $this->get_uploads_relative_path_from_source($source_file);
            if (!$relative_path && '' !== $base_dir) {
                $relative_path = $this->get_media_replacement_relative_size_path($main_relative, $size_file);
            }

            $stats['scanned_sizes']++;
            $source_format = preg_match('/\.png$/i', $source_file) ? 'png' : 'jpeg';
            $old_mime = !empty($size_data['mime-type']) ? sanitize_mime_type((string) $size_data['mime-type']) : ('png' === $source_format ? 'image/png' : 'image/jpeg');
            $old_size = function_exists('ultracache_safe_filesize') ? (int) ultracache_safe_filesize($source_file, 'media_replacement_intermediate_source_size') : 0;
            $old_file_hash = $this->get_media_replacement_original_file_hash($source_file);
            $generated_path = $relative_path && $this->optimized_storage_readable_source_exists($source_file) ? $this->get_media_replacement_generated_path_for_source($source_file, $target_format) : '';
            $target_size = 0;
            $status = 'matched';
            $error = null;
            $blocker_code = '';
            $blocker_detail = '';
            $destination_plan = array();

            if ('' === $source_file) {
                $status = 'blocked';
                $blocker_code = 'source_path_unavailable';
                $blocker_detail = __('Attachment metadata does not provide this size source path.', 'ultracache');
                $error = $blocker_detail;
            } elseif ('' === (string) $relative_path) {
                $status = 'blocked';
                $blocker_code = 'source_outside_uploads';
                $blocker_detail = __('The intermediate source is outside the WordPress uploads directory.', 'ultracache');
                $error = $blocker_detail;
            } elseif (!$this->optimized_storage_readable_source_exists($source_file)) {
                $status = 'blocked';
                $blocker_code = 'source_missing';
                $blocker_detail = __('Intermediate source file is missing or unreadable.', 'ultracache');
                $error = $blocker_detail;
            } elseif ('' === $old_file_hash) {
                $status = 'blocked';
                $blocker_code = 'original_fingerprint_unavailable';
                $blocker_detail = __('The intermediate original image fingerprint could not be recorded safely.', 'ultracache');
                $error = $blocker_detail;
            } elseif (!$generated_path || !$this->optimized_storage_path_exists($generated_path, true) || !$this->is_valid_generated_media_file($generated_path, $target_format, 'media_replacement_intermediate_generated_validate')) {
                $status = 'blocked';
                $default_detail = sprintf(
                    /* translators: %s: target image format. */
                    __('No valid UltraCache generated %s file was found for this intermediate size.', 'ultracache'),
                    strtoupper($target_format)
                );
                $queue_blocker = $this->get_media_replacement_scan_queue_blocker($attachment_id, $relative_path, $target_format, 'generated_target_missing', $default_detail);
                $blocker_code = (string) $queue_blocker['code'];
                $blocker_detail = (string) $queue_blocker['detail'];
                $error = $blocker_detail;
                $stats['missing_generated']++;
            } else {
                $target_size = function_exists('ultracache_safe_filesize') ? (int) ultracache_safe_filesize($generated_path, 'media_replacement_intermediate_generated_size') : 0;
                $destination_plan = $this->get_media_replacement_scan_destination_plan($relative_path, $target_format, $generated_path);
                if (!empty($destination_plan['blocker_code'])) {
                    $status = 'blocked';
                    $blocker_code = (string) $destination_plan['blocker_code'];
                    $blocker_detail = (string) $destination_plan['blocker_detail'];
                    $error = $blocker_detail;
                }
            }

            $inserted = $this->insert_media_replacement_scan_item($attachment_id, array(
                'item_scope'          => 'intermediate',
                'size_name'           => $size_name,
                'old_path_hash'       => '' !== (string) $relative_path ? md5((string) $relative_path) : '',
                'source_format'       => $source_format,
                'target_format'       => $target_format,
                'fallback_format'     => $fallback,
                'old_relative_path'   => (string) $relative_path,
                'old_url'             => $this->build_media_replacement_public_url($relative_path),
                'old_file_path'       => $source_file,
                'generated_file_path' => $generated_path ? wp_normalize_path((string) $generated_path) : '',
                'new_relative_path'  => (string) ($destination_plan['new_relative_path'] ?? ''),
                'new_url'            => (string) ($destination_plan['new_url'] ?? ''),
                'new_file_path'      => (string) ($destination_plan['new_file_path'] ?? ''),
                'destination_existed' => max(0, (int) ($destination_plan['destination_existed'] ?? 0)),
                'destination_previous_size' => max(0, (int) ($destination_plan['destination_previous_size'] ?? 0)),
                'destination_previous_hash' => (string) ($destination_plan['destination_previous_hash'] ?? ''),
                'old_mime'            => $old_mime,
                'new_mime'            => $this->get_media_replacement_mime_for_format($target_format),
                'old_size'            => max(0, $old_size),
                'old_file_hash'       => $old_file_hash,
                'new_size'            => max(0, $target_size),
                'old_metadata_json'   => isset($row['old_metadata_json']) ? (string) $row['old_metadata_json'] : '{}',
                'status'              => $status,
                'blocker_code'        => $blocker_code,
                'blocker_detail'      => $blocker_detail,
                'error_message'       => $error,
            ));

            if (!$inserted) {
                $stats['failed_sizes']++;
                continue;
            }

            if ('matched' === $status) {
                $stats['matched_sizes']++;
                $stats['old_total_size'] += max(0, $old_size);
                $stats['target_total_size'] += max(0, $target_size);
            } else {
                $stats['skipped_sizes']++;
            }
        }

        return $stats;
    }

    public function expand_media_library_replacement_intermediate_sizes($args = array())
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
        $saved = $this->get_media_replacement_intermediate_expand_state();
        $start_new = !empty($args['reset']) || !empty($args['start']) || empty($saved['created_at']);

        if ($start_new) {
            $state = $this->update_media_replacement_intermediate_expand_state(array(
                'status'             => 'expanding',
                'cursor_item_id'     => 0,
                'processed_items'    => 0,
                'scanned_sizes'      => 0,
                'matched_sizes'      => 0,
                'existing_sizes'     => 0,
                'missing_generated'  => 0,
                'skipped_sizes'      => 0,
                'failed_sizes'       => 0,
                'old_total_size'     => 0,
                'target_total_size'  => 0,
                'created_at'         => current_time('mysql', true),
                'updated_at'         => current_time('mysql', true),
                'completed_at'       => '',
            ));
        } else {
            $state = $this->update_media_replacement_intermediate_expand_state(array_merge($saved, array('status' => 'expanding', 'updated_at' => current_time('mysql', true))));
        }

        $rows = $this->get_media_replacement_main_items_for_intermediate_expand($state['cursor_item_id'], $limit);
        $batch = $this->get_media_replacement_intermediate_size_stats_defaults();
        $last_id = $state['cursor_item_id'];

        foreach ($rows as $row) {
            $item_id = isset($row['id']) ? absint($row['id']) : 0;
            $result = $this->expand_media_replacement_item_intermediate_sizes($row);
            foreach (array_keys($batch) as $key) {
                $batch[$key] += isset($result[$key]) ? max(0, (int) $result[$key]) : 0;
            }
            $last_id = max($last_id, $item_id);
        }

        foreach (array('processed_items', 'scanned_sizes', 'matched_sizes', 'existing_sizes', 'missing_generated', 'skipped_sizes', 'failed_sizes', 'old_total_size', 'target_total_size') as $key) {
            $state[$key] += isset($batch[$key]) ? max(0, (int) $batch[$key]) : 0;
        }
        $state['cursor_item_id'] = $last_id;

        $has_more = !empty($this->get_media_replacement_main_items_for_intermediate_expand($last_id, 1));
        $state['status'] = $has_more ? 'expanding' : 'completed';
        $state['updated_at'] = current_time('mysql', true);
        if (!$has_more) {
            $state['completed_at'] = current_time('mysql', true);
        }
        $state = $this->update_media_replacement_intermediate_expand_state($state);

        return array(
            'success'                  => true,
            'message'                  => $has_more
                ? sprintf(
                    /* translators: 1: registered intermediate replacements, 2: scanned intermediate sizes. */
                    __('Media Library replacement intermediate-size expansion is in progress: %1$d registered from %2$d scanned sizes.', 'ultracache'),
                    (int) $state['matched_sizes'],
                    (int) $state['scanned_sizes']
                )
                : sprintf(
                    /* translators: 1: registered intermediate replacements, 2: scanned intermediate sizes. */
                    __('Media Library replacement registered %1$d intermediate-size replacements from %2$d scanned sizes.', 'ultracache'),
                    (int) $state['matched_sizes'],
                    (int) $state['scanned_sizes']
                ),
            'status'                   => $has_more ? 'intermediate_expanding' : 'intermediate_expanded',
            'hasMore'                  => $has_more,
            'batchSize'                => $limit,
            'batchIntermediateScanned' => (int) $batch['scanned_sizes'],
            'batchIntermediateMatched' => (int) $batch['matched_sizes'],
            'batchIntermediateExisting'=> (int) $batch['existing_sizes'],
            'intermediateScanned'      => (int) $state['scanned_sizes'],
            'intermediateMatched'      => (int) $state['matched_sizes'],
            'intermediateExisting'     => (int) $state['existing_sizes'],
            'intermediateMissing'      => (int) $state['missing_generated'],
            'intermediateSkipped'      => (int) $state['skipped_sizes'],
            'intermediateFailed'       => (int) $state['failed_sizes'],
            'oldTotalSize'             => (int) $state['old_total_size'],
            'targetTotalSize'          => (int) $state['target_total_size'],
            'progressPercent'          => $has_more ? 50 : 100,
            'nextStep'                 => $has_more
                ? __('Continue expanding intermediate-size mappings in chunks. No files, metadata, or database content are changed.', 'ultracache')
                : __('Next step: copy the newly registered intermediate replacement files into the normal WordPress uploads folders.', 'ultracache'),
        );
    }



}
