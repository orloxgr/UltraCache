<?php
/**
 * UltraCache Media Library replacement blocker discovery and decisions.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Blockers_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache owns and validates its replacement registry table.

    /** Check the actual query before any following query can erase its cause. */
    private function check_media_replacement_blocker_query($stage)
    {
        global $wpdb;
        if ('' !== (string) $wpdb->last_error) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(
                'Media replacement blocker storage (' . $stage . '): ' . $wpdb->last_error
            );
        }
    }

    /** History delivery is independent of the operation's original failure. */
    private function media_replacement_blocker_storage_failure($action, $detail)
    {
        $message = __('Media replacement blocker storage failed.', 'ultracache') . ' ' . $detail;
        try {
            Ultra_Cache_Error_History::record('media_replacement', 'blocker_storage_failed', $message,
                array('action' => $action, 'stage' => 'blocker-decisions', 'detail' => $detail));
        } catch (Throwable $ignored) {
            // Retain the actual operation result even when diagnostics are unavailable.
        }
        return array('success' => false, 'storageError' => true, 'message' => $message);
    }

    private function get_media_replacement_scan_queue_blocker($attachment_id, $relative_path, $target_format, $default_code, $default_detail)
    {
        $diagnostics = $this->get_media_replacement_readiness_queue_status_map(array(absint($attachment_id)), $target_format);
        $context = isset($diagnostics[$attachment_id]) && is_array($diagnostics[$attachment_id]) ? $diagnostics[$attachment_id] : array();
        $unit = $this->get_media_replacement_readiness_unit_diagnostic($context, $relative_path);
        $unit_status = sanitize_key((string) ($unit['status'] ?? ''));
        $code = sanitize_key((string) ($unit['skippedReason'] ?? ''));
        $detail = sanitize_text_field((string) ($unit['skipDetail'] ?? ''));
        if ('' === $code) {
            $code = sanitize_key((string) ($unit['failureCode'] ?? ''));
            $detail = sanitize_text_field((string) ($unit['failureDetail'] ?? $detail));
        }
        if ('' === $code && in_array($unit_status, array('pending', 'processing'), true)) {
            $code = 'conversion_pending';
            $detail = __('The target replacement is still pending in the media conversion queue.', 'ultracache');
        }
        if ('' === $code) {
            $code = sanitize_key((string) $default_code);
        }
        if ('' === $detail) {
            $detail = sanitize_text_field((string) $default_detail);
        }
        return array('code' => $code, 'detail' => $detail, 'unitStatus' => $unit_status);
    }

    private function get_media_replacement_scan_destination_plan($old_relative, $target_format, $generated_file)
    {
        $old_relative = ltrim(str_replace('\\', '/', (string) $old_relative), '/');
        $target_format = sanitize_key((string) $target_format);
        $generated_file = wp_normalize_path((string) $generated_file);
        $destination = $this->build_media_replacement_planned_destination($old_relative, $target_format);
        $relative = ltrim(str_replace('\\', '/', (string) ($destination['relativePath'] ?? '')), '/');
        $target_file = $this->build_media_replacement_destination_file_path($relative);
        $url = esc_url_raw((string) ($destination['url'] ?? ''));
        $result = array(
            'new_relative_path' => $relative,
            'new_url' => $url,
            'new_file_path' => $target_file,
            'destination_existed' => 0,
            'destination_previous_size' => 0,
            'destination_previous_hash' => '',
            'blocker_code' => '',
            'blocker_detail' => '',
        );
        if ('' === $relative || '' === $target_file || '' === $url || '' === $generated_file) {
            return $result;
        }
        $filesystem = $this->optimized_storage_filesystem();
        if (!$filesystem || !method_exists($filesystem, 'exists') || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $target_file))) {
            return $result;
        }
        $result['destination_existed'] = 1;
        if ($this->optimized_storage_path_exists($target_file, true)
            && $this->is_valid_generated_media_file($target_file, $target_format, 'media_replacement_prepare_existing_destination_validate')
            && $this->media_replacement_files_are_identical($generated_file, $target_file)
        ) {
            return $result;
        }
        $fingerprint = $this->get_media_replacement_file_fingerprint($target_file);
        $result['destination_previous_size'] = max(0, (int) ($fingerprint['size'] ?? 0));
        $result['destination_previous_hash'] = strtolower((string) ($fingerprint['hash'] ?? ''));
        $result['blocker_code'] = 'existing_destination_collision';
        $result['blocker_detail'] = __('A different AVIF/WebP file already exists at the planned Media Library destination.', 'ultracache');
        return $result;
    }

    private function get_media_replacement_blocker_actions($blocker_code)
    {
        $blocker_code = sanitize_key((string) $blocker_code);
        if ('existing_destination_collision' === $blocker_code) {
            return array('overwrite_with_backup', 'exclude_attachment');
        }

        return array('exclude_attachment');
    }

    /** An actual newly observed destination conflict is an ordinary file choice. */
    private function record_media_replacement_publication_blocker(array $row, array $fingerprint, $detail)
    {
        global $wpdb;
        $written = $wpdb->update($this->get_media_replacement_items_table_name(), array(
            'status' => 'blocked', 'blocker_code' => 'existing_destination_collision',
            'blocker_detail' => (string) $detail, 'error_message' => null,
            'decision' => '', 'decision_generation' => '', 'decided_by' => 0, 'decided_at' => null,
            'destination_existed' => 1,
            'destination_previous_size' => (int) ($fingerprint['size'] ?? 0),
            'destination_previous_hash' => (string) ($fingerprint['hash'] ?? ''),
            'updated_at' => current_time('mysql', true),
        ), array('id' => absint($row['id'])));
        if (false === $written) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(__('The new destination choice could not be saved.', 'ultracache') . ' ' . (string) $wpdb->last_error);
        }
    }

    private function get_media_replacement_blocker_title($blocker_code)
    {
        $titles = array(
            'existing_destination_collision' => __('Existing destination files', 'ultracache'),
            'color_profile_unreadable'        => __('Unreadable embedded color profiles', 'ultracache'),
            'source_missing'                  => __('Missing or unreadable source files', 'ultracache'),
            'source_outside_uploads'          => __('Sources outside the uploads directory', 'ultracache'),
            'original_fingerprint_unavailable'=> __('Original file fingerprints unavailable', 'ultracache'),
            'generated_target_missing'        => __('Missing generated replacement files', 'ultracache'),
            'conversion_pending'              => __('Replacement conversion still pending', 'ultracache'),
            'target_invalid'                  => __('Invalid generated replacement files', 'ultracache'),
        );
        $blocker_code = sanitize_key((string) $blocker_code);
        return isset($titles[$blocker_code]) ? $titles[$blocker_code] : ucwords(str_replace('_', ' ', $blocker_code));
    }

    /** Actual choices and unresolved membership, independent of display counts. */
    private function get_media_replacement_blocker_groups()
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT blocker_code,
                MIN(NULLIF(decision, '')) AS first_decision, MAX(NULLIF(decision, '')) AS last_decision,
                MIN(CASE WHEN LEFT(decision_generation, 2) IN ('g:', 'i:', 'l:') THEN SUBSTRING(decision_generation, 3) END) AS first_group_decision,
                MAX(CASE WHEN LEFT(decision_generation, 2) IN ('g:', 'i:', 'l:') THEN SUBSTRING(decision_generation, 3) END) AS last_group_decision,
                MAX(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) AS unresolved,
                MAX(CASE WHEN decision <> '' AND LEFT(decision_generation, 2) NOT IN ('g:', 'i:') THEN 1 ELSE 0 END) AS has_legacy_choices,
                MAX(blocker_detail) AS blocker_detail
             FROM %i WHERE blocker_code <> '' GROUP BY blocker_code ORDER BY blocker_code ASC",
            $this->get_media_replacement_items_table_name()), ARRAY_A);
        $this->check_media_replacement_blocker_query('group-choices');
        $workflow = $this->get_media_replacement_workflow_state();
        $defaults = (array) ($workflow['blocker_group_decisions'] ?? array());
        $groups = array();
        foreach ((array) $rows as $row) {
            $code = sanitize_key((string) $row['blocker_code']);
            $group_choice = $row['first_group_decision'];
            $choice = null !== $group_choice && $group_choice === $row['last_group_decision']
                ? $group_choice : ($defaults[$code] ?? ($row['first_decision'] === $row['last_decision'] ? $row['first_decision'] : ''));
            $groups[] = array('code' => $code, 'title' => $this->get_media_replacement_blocker_title($code),
                'detail' => sanitize_text_field((string) $row['blocker_detail']),
                'attachmentCount' => null, 'variantCount' => null, 'unresolvedVariants' => null,
                'resolved' => empty($row['unresolved']), 'decision' => sanitize_key((string) $choice),
                'legacyChoices' => null, 'hasLegacyChoices' => !empty($row['has_legacy_choices']),
                'actions' => $this->get_media_replacement_blocker_actions($code));
        }
        return $groups;
    }

    private function get_media_replacement_blocker_summary($groups = null)
    {
        global $wpdb;
        $groups = is_array($groups) ? $groups : $this->get_media_replacement_blocker_groups();
        $table = $this->get_media_replacement_items_table_name();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT blocker_code, COUNT(*) AS variant_count, COUNT(DISTINCT attachment_id) AS attachment_count,
                SUM(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) AS unresolved_count,
                SUM(CASE WHEN LEFT(decision_generation, 2) = 'i:' THEN 1 ELSE 0 END) AS individual_overrides,
                SUM(CASE WHEN decision <> '' AND LEFT(decision_generation, 2) NOT IN ('g:', 'i:') THEN 1 ELSE 0 END) AS legacy_choices
             FROM %i WHERE blocker_code <> '' GROUP BY blocker_code ORDER BY blocker_code ASC", $table), ARRAY_A);
        $this->check_media_replacement_blocker_query('group-summary');
        $counts = array();
        foreach ((array) $rows as $row) { $counts[(string) $row['blocker_code']] = $row; }
        $variants = 0; $overrides = 0; $unresolved = 0;
        foreach ($groups as &$group) {
            $row = $counts[$group['code']] ?? array();
            $group['attachmentCount'] = (int) ($row['attachment_count'] ?? 0);
            $group['variantCount'] = (int) ($row['variant_count'] ?? 0);
            $group['unresolvedVariants'] = (int) ($row['unresolved_count'] ?? 0);
            $group['legacyChoices'] = (int) ($row['legacy_choices'] ?? 0);
            $variants += $group['variantCount']; $overrides += (int) ($row['individual_overrides'] ?? 0);
            if (!$group['resolved']) { $unresolved++; }
        }
        unset($group);
        $attachments = $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE blocker_code <> ''", $table));
        $this->check_media_replacement_blocker_query('affected-attachments');
        return array('groups' => $groups, 'groupCount' => count($groups), 'unresolvedGroups' => $unresolved,
            'affectedAttachments' => (int) $attachments, 'affectedVariants' => $variants, 'individualOverrides' => $overrides);
    }

    /** Actual group identities are needed to apply choices, not their display counts. */
    private function get_media_replacement_blocker_codes($unresolved_only = false)
    {
        global $wpdb;
        $codes = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT blocker_code FROM %i WHERE blocker_code <> ''" . ($unresolved_only ? " AND status = 'blocked'" : '') . " ORDER BY blocker_code ASC",
            $this->get_media_replacement_items_table_name()
        ));
        $this->check_media_replacement_blocker_query('group-identities');
        return array_values(array_filter(array_map('sanitize_key', (array) $codes)));
    }

    /** Statistics describe committed work; they never approve it. */
    private function get_media_replacement_optional_blocker_statistics($groups = null)
    {
        global $wpdb;
        try {
            $summary = $this->get_media_replacement_blocker_summary($groups);
            $excluded = $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE status = %s',
                $this->get_media_replacement_items_table_name(), 'excluded'
            ));
            $this->check_media_replacement_blocker_query('excluded-count');
            return array_merge($summary, array('statisticsAvailable' => true, 'statisticsError' => '', 'excludedAttachments' => (int) $excluded));
        } catch (Throwable $error) {
            $detail = $error->getMessage();
            $this->record_media_replacement_resource_failure('blocker-statistics', 'blocker_statistics_read_failed', array(),
                array('code' => 'blocker_statistics_read_failed', 'message' => $detail));
            return array('statisticsAvailable' => false, 'statisticsError' => $detail,
                'groupCount' => null, 'unresolvedGroups' => null, 'affectedAttachments' => null,
                'affectedVariants' => null, 'individualOverrides' => null, 'excludedAttachments' => null);
        }
    }

    public function get_media_library_replacement_blockers($args = array())
    {
        try {
            return $this->load_media_library_replacement_blockers($args);
        } catch (Throwable $error) {
            return $this->media_replacement_blocker_storage_failure('load-blockers', $error->getMessage());
        }
    }

    private function load_media_library_replacement_blockers($args)
    {
        global $wpdb;

        $args = is_array($args) ? $args : array();
        $table = $this->get_media_replacement_items_table_name();
        if ('' === $table || !($wpdb instanceof wpdb) || !$this->media_replacement_items_table_exists()) {
            return array('success' => false, 'message' => __('Run Prepare Replacement before reviewing blockers.', 'ultracache'));
        }

        $groups = $this->get_media_replacement_blocker_groups();
        $requested_code = sanitize_key((string) ($args['blocker_code'] ?? $args['blockerCode'] ?? ''));
        if ('' === $requested_code && !empty($groups[0]['code'])) {
            $requested_code = (string) $groups[0]['code'];
        }
        $limit = max(1, min(200, absint($args['limit'] ?? 100)));
        $offset = max(0, absint($args['offset'] ?? 0));
        $items = array();
        $total = null; $has_more = false; $page_error = '';

        if ('' !== $requested_code) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, attachment_id, item_scope, size_name, target_format, old_relative_path, generated_file_path, new_relative_path, new_file_path, status, blocker_code, blocker_detail, decision, decision_generation, error_message FROM %i WHERE blocker_code = %s ORDER BY attachment_id ASC, id ASC LIMIT %d OFFSET %d',
                    $table,
                    $requested_code,
                    $limit + 1,
                    $offset
                ),
                ARRAY_A
            );
            $this->check_media_replacement_blocker_query('page-items');
            $has_more = count((array) $rows) > $limit;
            $rows = array_slice((array) $rows, 0, $limit);
            foreach ((array) $rows as $row) {
                $effective_decision = sanitize_key((string) ($row['decision'] ?? ''));
                $origin = substr((string) ($row['decision_generation'] ?? ''), 0, 2);
                $decision_origin = '' === $effective_decision ? 'unresolved'
                    : ('g:' === $origin ? 'group' : ('i:' === $origin ? 'item' : 'legacy'));
                $items[] = array(
                    'id'              => absint($row['id'] ?? 0),
                    'attachmentId'    => absint($row['attachment_id'] ?? 0),
                    'scope'           => 'intermediate' === (string) ($row['item_scope'] ?? '') ? 'intermediate' : 'main',
                    'sizeName'        => sanitize_key((string) ($row['size_name'] ?? '')),
                    'targetFormat'    => sanitize_key((string) ($row['target_format'] ?? '')),
                    'source'          => sanitize_text_field((string) ($row['old_relative_path'] ?? '')),
                    'generatedFile'   => wp_normalize_path((string) ($row['generated_file_path'] ?? '')),
                    'destination'     => sanitize_text_field((string) ($row['new_relative_path'] ?? '')),
                    'destinationFile' => wp_normalize_path((string) ($row['new_file_path'] ?? '')),
                    'status'          => sanitize_key((string) ($row['status'] ?? '')),
                    'blockerCode'     => sanitize_key((string) ($row['blocker_code'] ?? '')),
                    'detail'          => sanitize_text_field((string) ($row['blocker_detail'] ?: $row['error_message'] ?? '')),
                    'decision'        => in_array($decision_origin, array('item', 'legacy'), true) ? $effective_decision : '',
                    'effectiveDecision' => $effective_decision,
                    'decisionOrigin'  => $decision_origin,
                    'actions'         => $this->get_media_replacement_blocker_actions((string) ($row['blocker_code'] ?? '')),
                );
            }
        }

        $summary = $this->get_media_replacement_optional_blocker_statistics($groups);
        if (!empty($summary['statisticsAvailable'])) { $groups = $summary['groups']; }
        if ('' !== $requested_code) {
            try {
                $total = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE blocker_code = %s', $table, $requested_code));
                $this->check_media_replacement_blocker_query('page-count');
                $total = (int) $total;
            } catch (Throwable $error) {
                $total = null; $page_error = $error->getMessage();
                $this->record_media_replacement_resource_failure('blocker-page-statistics', 'blocker_statistics_read_failed', array(),
                    array('code' => 'blocker_statistics_read_failed', 'message' => $page_error));
            }
        }
        $unresolved = count(array_filter($groups, static function ($group) { return !$group['resolved']; }));
        return array(
            'success'              => true,
            'message'             => empty($groups) ? __('Prepare found no blocker decisions.', 'ultracache') : __('Prepare blocker decisions loaded.', 'ultracache'),
            'groups'              => $groups,
            'groupCount'          => count($groups),
            'unresolvedGroups'    => $unresolved,
            'affectedAttachments' => $summary['affectedAttachments'],
            'affectedVariants'    => $summary['affectedVariants'],
            'decisionsComplete'   => 0 === $unresolved,
            'statisticsAvailable' => !empty($summary['statisticsAvailable']) && '' === $page_error,
            'statisticsError' => implode(' | ', array_filter(array($summary['statisticsError'], $page_error))),
            'activeBlockerCode'   => $requested_code,
            'items'               => $items,
            'returned'            => count($items),
            'total'               => $total,
            'limit'               => $limit,
            'offset'              => $offset,
            'hasMore'             => $has_more,
            'previousOffset'      => max(0, $offset - $limit),
            'nextOffset'          => $offset + count($items),
        );
    }

    private function persist_media_replacement_blocker_group_decision($blocker_code, $decision, $user_id, $decided_at)
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        $blocker_code = sanitize_key((string) $blocker_code);
        $decision = sanitize_key((string) $decision);
        if ('' === $table || '' === $blocker_code || '' === $decision || !($wpdb instanceof wpdb)) {
            return false;
        }
        // Reuse the dormant legacy column for choice origin and the actual group
        // default. This is data, never a generation/approval prerequisite.
        // Older rows lost their origin: keep their final choice until explicitly
        // changed instead of guessing which files should inherit.
        if (false === $wpdb->query($wpdb->prepare(
            "UPDATE %i SET decision_generation = CASE
                WHEN LEFT(decision_generation, 2) = 'i:' THEN %s
                WHEN decision <> '' AND LEFT(decision_generation, 2) <> 'g:' THEN %s
                ELSE %s END WHERE blocker_code = %s",
            $table, 'i:' . $decision, 'l:' . $decision, 'g:' . $decision, $blocker_code
        ))) {
            return false;
        }
        return false !== $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET decision = %s, decided_by = %d, decided_at = %s, updated_at = %s WHERE blocker_code = %s AND LEFT(decision_generation, 2) = 'g:'",
                $table,
                $decision,
                $user_id,
                $decided_at,
                $decided_at,
                $blocker_code
            )
        );
    }

    /** Resolve only unknown old choices, by an explicit optional group action. */
    private function persist_media_replacement_legacy_choices($code, $resolution, $group_decision, $user_id, $decided_at)
    {
        global $wpdb;
        return false !== $wpdb->query($wpdb->prepare(
            "UPDATE %i SET decision = CASE WHEN %s = 'use_group' THEN %s ELSE decision END,
                decision_generation = %s, decided_by = %d, decided_at = %s, updated_at = %s
                WHERE blocker_code = %s AND LEFT(decision_generation, 2) = 'l:'",
            $this->get_media_replacement_items_table_name(), $resolution, $group_decision,
            ('use_group' === $resolution ? 'g:' : 'i:') . $group_decision,
            $user_id, $decided_at, $decided_at, $code
        ));
    }

    private function persist_media_replacement_blocker_item_decision($item_id, $decision, $group_decision, $user_id, $decided_at)
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        $item_id = absint($item_id);
        $decision = sanitize_key((string) $decision);
        $group_decision = sanitize_key((string) $group_decision);
        if ('' === $table || $item_id <= 0 || '' === $group_decision || !($wpdb instanceof wpdb)) {
            return false;
        }
        return false !== $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET decision = %s, decision_generation = %s, decided_by = %d, decided_at = %s, updated_at = %s WHERE id = %d',
                $table,
                '' === $decision ? $group_decision : $decision,
                ('' === $decision ? 'g:' : 'i:') . $group_decision,
                $user_id,
                $decided_at,
                $decided_at,
                $item_id
            )
        );
    }

    /** Apply the final decision to its row, never to its attachment siblings. */
    private function apply_media_replacement_file_decisions($updated_at)
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        // Keep the legacy action key so saved plans and older admin tabs remain readable.
        if (false === $wpdb->query($wpdb->prepare(
            'UPDATE %i SET status = %s, updated_at = %s WHERE blocker_code <> %s AND decision = %s',
            $table, 'excluded', $updated_at, '', 'exclude_attachment'
        ))) {
            $this->check_media_replacement_blocker_query('file-exclusion');
            throw new Ultra_Cache_Media_Replacement_Storage_Exception('File exclusion write was not acknowledged.');
        }
        // Keep cancels the selected file's unapplied reference changes too.
        // Do not discard already applied records needed by explicit Rollback.
        foreach (array($this->get_media_replacement_refs_table_name(), $this->get_media_replacement_file_refs_table_name()) as $refs_table) {
            if (false === $wpdb->query($wpdb->prepare(
                'DELETE r FROM %i r INNER JOIN %i i ON i.id = r.item_id WHERE i.status = %s AND r.status = %s',
                $refs_table, $table, 'excluded', 'pending'
            ))) {
                $this->check_media_replacement_blocker_query('kept-file-planned-references');
                throw new Ultra_Cache_Media_Replacement_Storage_Exception('Kept file reference cancellation was not acknowledged.');
            }
        }
        // Also release siblings deferred/excluded by older attachment-wide decisions.
        $activated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET status = %s, updated_at = %s WHERE status IN (%s, %s, %s) AND (decision = %s OR blocker_code = %s)',
            $table, 'matched', $updated_at, 'blocked', 'blocked_dependency', 'excluded', 'overwrite_with_backup', ''
        ));
        if (false === $activated) {
            $this->check_media_replacement_blocker_query('file-activation');
            throw new Ultra_Cache_Media_Replacement_Storage_Exception('File activation write was not acknowledged.');
        }
        return (int) $activated;
    }

    private function get_media_replacement_pending_attachment_ids()
    {
        global $wpdb;
        $rows = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT attachment_id FROM %i WHERE status = %s',
            $this->get_media_replacement_items_table_name(), 'matched'
        ));
        $this->check_media_replacement_blocker_query('pending-attachments');
        return is_array($rows) ? array_values(array_filter(array_unique(array_map('absint', $rows)))) : array();
    }

    private function reset_media_replacement_reference_matches_for_attachments(array $attachment_ids)
    {
        global $wpdb;
        $items_table = $this->get_media_replacement_items_table_name();
        $refs_table = $this->get_media_replacement_refs_table_name();
        $index_table = $this->get_media_replacement_ref_index_table_name();
        $attachment_ids = array_values(array_filter(array_unique(array_map('absint', $attachment_ids))));
        if ('' === $items_table || '' === $refs_table || '' === $index_table || empty($attachment_ids) || !($wpdb instanceof wpdb)) {
            return true;
        }

        $item_ids = array();
        $path_hashes = array();
        foreach (array_chunk($attachment_ids, 20) as $chunk) {
            $chunk = array_pad($chunk, 20, 0);
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, old_path_hash FROM %i WHERE attachment_id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)',
                    $items_table,
                    $chunk[0],
                    $chunk[1],
                    $chunk[2],
                    $chunk[3],
                    $chunk[4],
                    $chunk[5],
                    $chunk[6],
                    $chunk[7],
                    $chunk[8],
                    $chunk[9],
                    $chunk[10],
                    $chunk[11],
                    $chunk[12],
                    $chunk[13],
                    $chunk[14],
                    $chunk[15],
                    $chunk[16],
                    $chunk[17],
                    $chunk[18],
                    $chunk[19]
                ),
                ARRAY_A
            );
            $this->check_media_replacement_blocker_query('reference-reset-items');
            if (!is_array($rows)) {
                return false;
            }
            foreach ($rows as $row) {
                $item_id = absint($row['id'] ?? 0);
                $hash = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($row['old_path_hash'] ?? '')));
                if ($item_id > 0) {
                    $item_ids[$item_id] = $item_id;
                }
                if (32 === strlen($hash)) {
                    $path_hashes[$hash] = $hash;
                }
            }
        }

        foreach (array_chunk(array_values($item_ids), 20) as $chunk) {
            if (empty($chunk)) {
                continue;
            }
            $chunk = array_pad($chunk, 20, 0);
            if (false === $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE item_id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)',
                    $refs_table,
                    $chunk[0],
                    $chunk[1],
                    $chunk[2],
                    $chunk[3],
                    $chunk[4],
                    $chunk[5],
                    $chunk[6],
                    $chunk[7],
                    $chunk[8],
                    $chunk[9],
                    $chunk[10],
                    $chunk[11],
                    $chunk[12],
                    $chunk[13],
                    $chunk[14],
                    $chunk[15],
                    $chunk[16],
                    $chunk[17],
                    $chunk[18],
                    $chunk[19]
                )
            )) {
                return false;
            }
        }

        foreach (array_chunk(array_values($path_hashes), 20) as $chunk) {
            if (empty($chunk)) {
                continue;
            }
            $chunk = array_pad($chunk, 20, '!');
            if (false === $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET matched_item_id = 0, status = %s, error_message = NULL, updated_at = %s WHERE status IN (%s, %s) AND url_path_hash IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
                    $index_table,
                    'indexed',
                    current_time('mysql', true),
                    'unmatched',
                    'matched',
                    $chunk[0],
                    $chunk[1],
                    $chunk[2],
                    $chunk[3],
                    $chunk[4],
                    $chunk[5],
                    $chunk[6],
                    $chunk[7],
                    $chunk[8],
                    $chunk[9],
                    $chunk[10],
                    $chunk[11],
                    $chunk[12],
                    $chunk[13],
                    $chunk[14],
                    $chunk[15],
                    $chunk[16],
                    $chunk[17],
                    $chunk[18],
                    $chunk[19]
                )
            )) {
                return false;
            }
        }
        return true;
    }

    public function save_media_library_replacement_blocker_decisions($args = array())
    {
        try {
            return $this->persist_media_library_replacement_blocker_decisions($args);
        } catch (Throwable $error) {
            return $this->media_replacement_blocker_storage_failure('save-decisions', $error->getMessage());
        }
    }

    private function persist_media_library_replacement_blocker_decisions($args)
    {
        global $wpdb;

        $args = is_array($args) ? $args : array();
        $decisions = isset($args['decisions']) && is_array($args['decisions']) ? $args['decisions'] : array();
        $item_decisions = isset($args['item_decisions']) && is_array($args['item_decisions']) ? $args['item_decisions'] : (isset($args['itemDecisions']) && is_array($args['itemDecisions']) ? $args['itemDecisions'] : array());
        $state = $this->get_media_replacement_workflow_state();
        $table = $this->get_media_replacement_items_table_name();
        if ('' === $table || !($wpdb instanceof wpdb)) {
            return array('success' => false, 'blocked' => true, 'message' => __('Run Prepare Replacement before saving blocker decisions.', 'ultracache'));
        }
        if (!in_array((string) $state['active_step'], array('decisions_required', 'prepare_blocked'), true) && (int) $state['unresolved_blocker_groups'] <= 0) {
            return array('success' => false, 'blocked' => true, 'message' => __('The singleton replacement workflow is not awaiting blocker decisions.', 'ultracache'));
        }

        $current_groups = array_fill_keys($this->get_media_replacement_blocker_codes(), true);
        if (empty($current_groups)) {
            return array('success' => false, 'blocked' => true, 'message' => __('The prepared replacement plan no longer contains blocker groups.', 'ultracache'));
        }

        $decision_map = array();
        foreach ($decisions as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $code = sanitize_key((string) ($entry['blockerCode'] ?? $entry['code'] ?? ''));
            $decision = sanitize_key((string) ($entry['decision'] ?? ''));
            if ('' === $code || !isset($current_groups[$code]) || !in_array($decision, $this->get_media_replacement_blocker_actions($code), true)) {
                return array('success' => false, 'blocked' => true, 'message' => __('One or more group decisions are invalid or no longer current.', 'ultracache'));
            }
            $decision_map[$code] = $decision;
        }
        foreach ($current_groups as $code => $group) {
            if (!isset($decision_map[$code])) {
                return array('success' => false, 'blocked' => true, 'message' => __('Choose a group decision for every blocker group before saving.', 'ultracache'));
            }
        }

        $legacy_resolutions = $args['legacy_resolutions'] ?? $args['legacyResolutions'] ?? array();
        $legacy_resolution_map = array();
        foreach ((array) $legacy_resolutions as $entry) {
            $code = is_array($entry) ? sanitize_key((string) ($entry['blockerCode'] ?? '')) : '';
            $resolution = is_array($entry) ? sanitize_key((string) ($entry['resolution'] ?? '')) : '';
            if (!isset($current_groups[$code]) || !in_array($resolution, array('keep_file_choices', 'use_group'), true)) {
                return array('success' => false, 'blocked' => true, 'message' => __('One or more older file-choice actions are invalid.', 'ultracache'));
            }
            $legacy_resolution_map[$code] = $resolution;
        }

        $item_decision_map = array();
        foreach ($item_decisions as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $item_id = absint($entry['itemId'] ?? $entry['id'] ?? 0);
            $decision = sanitize_key((string) ($entry['decision'] ?? ''));
            // An explicit empty choice means Use group decision. Omission means
            // leave that file's existing override alone (including other pages).
            if ($item_id <= 0 || !array_key_exists('decision', $entry)) {
                return array('success' => false, 'blocked' => true, 'message' => __('One or more individual file decisions are invalid.', 'ultracache'));
            }
            if (isset($item_decision_map[$item_id]) && $item_decision_map[$item_id] !== $decision) {
                return array('success' => false, 'blocked' => true, 'message' => __('The same blocker item was submitted with conflicting decisions.', 'ultracache'));
            }
            $item_decision_map[$item_id] = $decision;
        }

        if (!empty($item_decision_map)) {
            $item_rows = array();
            foreach (array_chunk(array_keys($item_decision_map), 20) as $chunk) {
                $chunk = array_pad($chunk, 20, 0);
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        'SELECT id, blocker_code FROM %i WHERE id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)',
                        $table,
                        $chunk[0],
                        $chunk[1],
                        $chunk[2],
                        $chunk[3],
                        $chunk[4],
                        $chunk[5],
                        $chunk[6],
                        $chunk[7],
                        $chunk[8],
                        $chunk[9],
                        $chunk[10],
                        $chunk[11],
                        $chunk[12],
                        $chunk[13],
                        $chunk[14],
                        $chunk[15],
                        $chunk[16],
                        $chunk[17],
                        $chunk[18],
                        $chunk[19]
                    ),
                    ARRAY_A
                );
                $this->check_media_replacement_blocker_query('individual-items');
                foreach ((array) $rows as $row) {
                    $item_rows[absint($row['id'] ?? 0)] = sanitize_key((string) ($row['blocker_code'] ?? ''));
                }
            }
            if (count($item_rows) !== count($item_decision_map)) {
                return array('success' => false, 'blocked' => true, 'message' => __('One or more individual blocker items are no longer part of the current prepared plan.', 'ultracache'));
            }
            foreach ($item_decision_map as $item_id => $decision) {
                $code = (string) ($item_rows[$item_id] ?? '');
                if ('' === $code || !isset($current_groups[$code]) || ('' !== $decision && !in_array($decision, $this->get_media_replacement_blocker_actions($code), true))) {
                    return array('success' => false, 'blocked' => true, 'message' => __('One or more individual file decisions are not valid for their blocker group.', 'ultracache'));
                }
            }
        }

        $user_id = get_current_user_id();
        $now = current_time('mysql', true);
        $overwrite_attachment_ids = array();
        $activated_rows = 0;
        // Choices, their actual reference-plan changes and the resume point
        // belong to one commit. No optional statistics participate in it.
        $tables = array($table, $this->get_media_replacement_refs_table_name(),
            $this->get_media_replacement_ref_index_table_name(), $this->get_media_replacement_file_refs_table_name(),
            $this->get_media_replacement_theme_css_files_table_name(), $this->get_media_replacement_workflow_table_name());
        if (!$this->begin_media_replacement_transaction($tables)) {
            return $this->media_replacement_blocker_storage_failure('save-decisions',
                'transaction-start: ' . ($wpdb->last_error ?: __('The blocker decision transaction could not start.', 'ultracache')));
        }
        try {
            foreach ($decision_map as $code => $decision) {
                if (!$this->persist_media_replacement_blocker_group_decision($code, $decision, $user_id, $now)) {
                    throw new RuntimeException('decision_persist_failed');
                }
            }
            foreach ($legacy_resolution_map as $code => $resolution) {
                if (!$this->persist_media_replacement_legacy_choices($code, $resolution, $decision_map[$code], $user_id, $now)) {
                    throw new RuntimeException('legacy_decision_persist_failed');
                }
            }
            foreach ($item_decision_map as $item_id => $decision) {
                if (!$this->persist_media_replacement_blocker_item_decision($item_id, $decision, $decision_map[$item_rows[$item_id]], $user_id, $now)) {
                    throw new RuntimeException('item_decision_persist_failed');
                }
            }
            $activated_rows = $this->apply_media_replacement_file_decisions($now);
            $overwrite_attachment_ids = $this->get_media_replacement_pending_attachment_ids();
            if ($overwrite_attachment_ids) {
                if (!$this->reset_media_replacement_reference_matches_for_attachments($overwrite_attachment_ids)
                    || !$this->reset_media_replacement_theme_css_refs()) {
                    throw new RuntimeException('decided_reference_plans_reset_failed');
                }
                $state['theme_css_scan'] = array();
                $state['theme_css_manifest'] = array();
                $state['theme_css_stream'] = array();
            }
            // This is the next real work item, not an aggregate approval count.
            $active_item = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE status <> %s LIMIT 1', $table, 'excluded'));
            $this->check_media_replacement_blocker_query('next-selected-item');
            $has_work = null !== $active_item;
            $state['blocker_groups'] = count($current_groups);
            $state['unresolved_blocker_groups'] = 0;
            $state['blocker_group_decisions'] = $decision_map;
            $state['decisions_completed_at'] = $now;
            $state['workflow_updated_at'] = $now;
            $state['updated_at'] = $now;
            $state['heartbeat_at'] = $now;
            $state['last_error'] = '';
            $state['pre_do_validation_cursor_item_id'] = 0;
            $state['pre_do_validated_items'] = 0;
            $state['pre_do_validation_failed'] = 0;
            $state['pre_do_guard_completed_at'] = '';
            $state['pre_do_plan_fingerprint'] = '';
            $state['prepare_completed_at'] = '';
            $state['completed_at'] = '';
            if (!$has_work) {
                $resume_step = '';
                $state['status'] = 'completed';
                $state['run_status'] = 'completed';
                $state['active_step'] = 'kept_originals';
                $state['workflow_stage'] = 'complete';
                $state['workflow_message'] = __('All prepared blocker groups were resolved by keeping their affected files as originals. No replacement work remains.', 'ultracache');
                $state['prepare_completed_at'] = $now;
                $state['confirmation_tokens'] = array();
                $state['completed_at'] = $now;
            } else {
                $resume_step = $overwrite_attachment_ids ? 'copy' : 'prepare_complete';
                $state['status'] = $overwrite_attachment_ids ? 'copying' : 'completed';
                $state['run_status'] = 'paused';
                $state['active_step'] = $resume_step;
                $state['workflow_stage'] = 'prepare';
                if ($overwrite_attachment_ids) { $state['confirmation_tokens'] = array(); }
                $state['workflow_message'] = $overwrite_attachment_ids
                    ? __('Blocker decisions are saved. Prepare is finalizing the affected file, database, and Theme CSS plans; Apply remains a separate user action.', 'ultracache')
                    : __('Blocker decisions are saved. Prepare is complete; Apply remains a separate user action.', 'ultracache');
                if (!$overwrite_attachment_ids) { $state = $this->complete_media_replacement_prepare($state); }
            }
            $state = $this->update_media_replacement_workflow_state($state);
            if (false === $wpdb->query('COMMIT')) { throw new RuntimeException('decision_commit_failed'); }
        } catch (Throwable $exception) {
            $detail = $exception instanceof Ultra_Cache_Media_Replacement_Storage_Exception
                ? $exception->getMessage()
                : $exception->getMessage() . ('' !== (string) $wpdb->last_error ? ': ' . $wpdb->last_error : '');
            $wpdb->query('ROLLBACK');
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($detail, 0, $exception);
        } finally { $this->media_replacement_transaction_active = false; }

        $statistics = $this->get_media_replacement_optional_blocker_statistics();
        return array_merge($statistics, array(
            'success' => true,
            'message' => $has_work
                ? __('All blocker decisions were saved. Prepare will finish, but Apply will not start automatically.', 'ultracache')
                : __('All affected files will remain original. No replacement work remains for this prepared plan.', 'ultracache'),
            'resumePrepare' => $has_work,
            'resumeStep' => $resume_step,
            'activatedAttachments' => count($overwrite_attachment_ids),
            'activatedRows' => max(0, (int) $activated_rows),
            'applyStarted' => false,
            'noReplacementWork' => !$has_work,
            'prepare' => $this->get_media_replacement_prepare_phase_status($state),
        ));
    }

}
