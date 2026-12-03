<?php
/**
 * UltraCache Media Library replacement workflow status, confirmation, preview, Prepare, Do, Verify, and Delete Originals runners.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Replacement_Workflow_Trait
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom Media Library replacement registry tables with validated table identifiers.

    private function get_media_replacement_workflow_state()
    {
        try { $saved = ultracache_get_media_replacement_workflow_state(); }
        catch (RuntimeException $error) { throw new Ultra_Cache_Media_Replacement_Storage_Exception($error->getMessage(), 0, $error); }
        return $this->normalize_media_replacement_workflow_state(is_array($saved) ? $saved : array());
    }

    private function get_media_replacement_workflow_section($section)
    {
        $section = sanitize_key((string) $section);
        $state = $this->get_media_replacement_workflow_state();
        return isset($state[$section]) && is_array($state[$section]) ? $state[$section] : array();
    }

    private function update_media_replacement_workflow_section($section, array $value)
    {
        $section = sanitize_key((string) $section);
        if ('' === $section) {
            return array();
        }
        $state = $this->get_media_replacement_workflow_state();
        $state[$section] = $value;
        $this->update_media_replacement_workflow_state($state);
        return $value;
    }

    private function clear_media_replacement_workflow_section($section)
    {
        return $this->update_media_replacement_workflow_section($section, array());
    }

    private function normalize_media_replacement_confirmation_tokens($tokens)
    {
        $tokens = is_array($tokens) ? $tokens : array();
        $normalized = array();
        foreach ($tokens as $action => $data) {
            $action = sanitize_key((string) $action);
            if (!in_array($action, array('database_apply', 'theme_css_apply', 'cleanup_apply'), true) || !is_array($data)) {
                continue;
            }
            $created_at = sanitize_text_field((string) ($data['created_at'] ?? ''));
            $created_ts = max(0, (int) ($data['created_ts'] ?? 0));
            if ($created_ts <= 0 && '' !== $created_at) {
                $parsed = strtotime($created_at . ' UTC');
                $created_ts = false === $parsed ? 0 : max(0, (int) $parsed);
            }
            $normalized[$action] = array(
                'token'            => sanitize_text_field((string) ($data['token'] ?? '')),
                'plan_fingerprint' => sanitize_text_field((string) ($data['plan_fingerprint'] ?? '')),
                'created_at'       => $created_at,
                'created_ts'       => $created_ts,
            );
        }
        return $normalized;
    }

    private function normalize_media_replacement_destructive_authorizations($authorizations)
    {
        $authorizations = is_array($authorizations) ? $authorizations : array();
        $normalized = array();
        foreach ($authorizations as $action => $data) {
            $action = sanitize_key((string) $action);
            if (!in_array($action, array('database_apply', 'theme_css_apply'), true) || !is_array($data)) {
                continue;
            }
            $normalized[$action] = array(
                'plan_fingerprint' => sanitize_text_field((string) ($data['plan_fingerprint'] ?? '')),
                'authorized_at'    => sanitize_text_field((string) ($data['authorized_at'] ?? '')),
                'authorized_ts'    => max(0, (int) ($data['authorized_ts'] ?? 0)),
            );
        }
        return $normalized;
    }

    private function get_media_replacement_confirmation_token_public_key($action)
    {
        $action = sanitize_key((string) $action);
        $map = array(
            'database_apply'  => 'databaseApply',
            'theme_css_apply' => 'themeCssApply',
            'cleanup_apply'   => 'cleanupApply',
        );
        return isset($map[$action]) ? $map[$action] : '';
    }

    private function get_media_replacement_confirmation_fingerprint($action, array $state)
    {
        $action = sanitize_key((string) $action);
        $state = $this->normalize_media_replacement_workflow_state($state);
        if ('cleanup_apply' === $action) {
            return (string) ($state['verified_plan_fingerprint'] ?: $state['pre_do_plan_fingerprint']);
        }
        return (string) $state['pre_do_plan_fingerprint'];
    }

    private function issue_media_replacement_confirmation_token($action)
    {
        $action = sanitize_key((string) $action);
        $public_key = $this->get_media_replacement_confirmation_token_public_key($action);
        if ('' === $public_key) {
            return array();
        }

        $state = $this->get_media_replacement_workflow_state();
        $fingerprint = $this->get_media_replacement_confirmation_fingerprint($action, $state);
        if ('' === $fingerprint) {
            return array();
        }

        $token = wp_generate_uuid4();
        $state['confirmation_tokens'][$action] = array(
            'token'            => $token,
            'plan_fingerprint' => $fingerprint,
            'created_at'       => current_time('mysql', true),
            'created_ts'       => time(),
        );
        $this->update_media_replacement_workflow_state($state);
        return array($public_key => $token);
    }

    /**
     * Attach a fresh start token only when an orchestrated Do phase has not
     * already established its durable plan authorization.
     *
     * The token is issued and consumed inside the same authenticated Do
     * request. It is never a persisted Prepare invariant. A confirmation belongs
     * to its prepared plan and is consumed when the action starts, not by age.
     */
    private function get_media_replacement_do_destructive_action_args($action, array $args)
    {
        $action = sanitize_key((string) $action);
        $args['confirmationToken'] = $this->get_media_replacement_confirmation_token_from_args($args);
        if ('' === $args['confirmationToken']) {
            $issued = $this->issue_media_replacement_confirmation_token($action);
            $public_key = $this->get_media_replacement_confirmation_token_public_key($action);
            $args['confirmationToken'] = (string) ($issued[$public_key] ?? '');
        }
        return $args;
    }

    private function get_media_replacement_confirmation_token_from_args(array $args)
    {
        foreach (array('confirmation_token', 'confirmationToken', 'token') as $key) {
            if (isset($args[$key]) && '' !== (string) $args[$key]) {
                return sanitize_text_field((string) $args[$key]);
            }
        }
        return '';
    }

    private function get_media_replacement_confirmation_token_error($status = 'confirmation_token_required', $message = '')
    {
        $status = sanitize_key((string) $status);
        $message = '' !== (string) $message ? (string) $message : __('Create a fresh confirmation for this prepared replacement plan and retry.', 'ultracache');
        return array(
            'success'    => false,
            'blocked'    => true,
            'httpStatus' => 409,
            'status'     => $status,
            'message'    => $message,
        );
    }

    private function is_media_replacement_confirmation_retry_status($status)
    {
        $status = sanitize_key((string) $status);
        return 0 === strpos($status, 'confirmation_token_')
            || 'destructive_authorization_user_mismatch' === $status;
    }

    private function validate_media_replacement_confirmation_token($action, array $args)
    {
        $action = sanitize_key((string) $action);
        if (!in_array($action, array('database_apply', 'theme_css_apply', 'cleanup_apply'), true)) {
            return $this->get_media_replacement_confirmation_token_error('confirmation_token_invalid_action', __('The requested destructive Media Library replacement action is invalid.', 'ultracache'));
        }

        $token = $this->get_media_replacement_confirmation_token_from_args($args);
        if ('' === $token) {
            return $this->get_media_replacement_confirmation_token_error();
        }

        $state = $this->get_media_replacement_workflow_state();
        $stored = isset($state['confirmation_tokens'][$action]) && is_array($state['confirmation_tokens'][$action])
            ? $state['confirmation_tokens'][$action]
            : array();
        $stored_token = (string) ($stored['token'] ?? '');
        $expected_fingerprint = $this->get_media_replacement_confirmation_fingerprint($action, $state);
        $stored_fingerprint = (string) ($stored['plan_fingerprint'] ?? '');

        if ('' === $stored_token || !hash_equals($stored_token, $token)) {
            return $this->get_media_replacement_confirmation_token_error('confirmation_token_mismatch', __('The confirmation does not match the current prepared replacement plan. Create a fresh confirmation and retry.', 'ultracache'));
        }
        if ('' === $expected_fingerprint || '' === $stored_fingerprint || !hash_equals($expected_fingerprint, $stored_fingerprint)) {
            return $this->get_media_replacement_confirmation_token_error('confirmation_token_state_changed', __('The prepared replacement plan changed before the destructive action started. Create a fresh confirmation and retry.', 'ultracache'));
        }
        return array(
            'success'          => true,
            'token'            => $token,
            'planFingerprint'  => $expected_fingerprint,
            'state'            => $state,
        );
    }

    private function authorize_media_replacement_destructive_action($action, array $args)
    {
        $action = sanitize_key((string) $action);
        $state = $this->get_media_replacement_workflow_state();
        $fingerprint = $this->get_media_replacement_confirmation_fingerprint($action, $state);
        $existing = isset($state['destructive_authorizations'][$action]) && is_array($state['destructive_authorizations'][$action])
            ? $state['destructive_authorizations'][$action]
            : array();

        if ('' !== $fingerprint && '' !== (string) ($existing['plan_fingerprint'] ?? '')
            && hash_equals($fingerprint, (string) $existing['plan_fingerprint'])) {
            return array(
                'success'       => true,
                'continuation'  => true,
                'authorization' => $existing,
                'state'         => $state,
            );
        }

        $validation = $this->validate_media_replacement_confirmation_token($action, $args);
        if (empty($validation['success'])) {
            return $validation;
        }

        $latest = $this->get_media_replacement_workflow_state();
        $latest_fingerprint = $this->get_media_replacement_confirmation_fingerprint($action, $latest);
        if ('' === $latest_fingerprint || !hash_equals((string) $validation['planFingerprint'], $latest_fingerprint)) {
            return $this->get_media_replacement_confirmation_token_error('confirmation_token_state_changed', __('The replacement plan changed before the destructive action could start. Create a fresh confirmation and retry.', 'ultracache'));
        }

        unset($latest['confirmation_tokens'][$action]);
        $latest['destructive_authorizations'][$action] = array(
            'plan_fingerprint' => $latest_fingerprint,
            'authorized_at'    => current_time('mysql', true),
            'authorized_ts'    => time(),
        );
        $latest = $this->update_media_replacement_workflow_state($latest);

        return array(
            'success'       => true,
            'continuation'  => false,
            'authorization' => $latest['destructive_authorizations'][$action],
            'state'         => $latest,
        );
    }

    private function clear_media_replacement_destructive_authorization($action)
    {
        $action = sanitize_key((string) $action);
        if (!in_array($action, array('database_apply', 'theme_css_apply'), true)) {
            return;
        }
        $saved = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if (!isset($saved['destructive_authorizations'][$action])) {
            return;
        }
        unset($saved['destructive_authorizations'][$action]);
        $this->update_media_replacement_workflow_state($saved);
    }

    private function consume_media_replacement_delete_confirmation(array $state, $confirmation_token)
    {
        $state = $this->normalize_media_replacement_workflow_state($state);
        $validation = $this->validate_media_replacement_confirmation_token('cleanup_apply', array(
            'confirmationToken' => $confirmation_token,
        ));
        if (empty($validation['success'])) {
            return $validation;
        }

        $latest = $this->get_media_replacement_workflow_state();
        if ('verify_complete' !== (string) $latest['active_step']) {
            return $this->get_media_replacement_confirmation_token_error('confirmation_token_state_changed', __('The verified replacement state changed before Delete Originals could start. Reload the workflow and create a fresh confirmation.', 'ultracache'));
        }
        $fingerprint = $this->get_media_replacement_confirmation_fingerprint('cleanup_apply', $latest);
        if ('' === $fingerprint || !hash_equals((string) $validation['planFingerprint'], $fingerprint)) {
            return $this->get_media_replacement_confirmation_token_error('confirmation_token_state_changed', __('The verified replacement plan changed before Delete Originals could start. Create a fresh confirmation and retry.', 'ultracache'));
        }

        unset($latest['confirmation_tokens']['cleanup_apply']);
        $latest['delete_authorized_at'] = current_time('mysql', true);
        $latest['delete_authorized_fingerprint'] = $fingerprint;
        $latest['delete_cursor_path'] = '';
        $latest['delete_cursor_item_id'] = 0;
        $latest['delete_unstored_failure_count'] = 0;
        $latest['delete_unstored_failure_message'] = '';
        $latest = $this->update_media_replacement_workflow_state($latest);
        return array('success' => true, 'state' => $latest);
    }

    private function is_media_replacement_delete_authorized(array $state)
    {
        $state = $this->normalize_media_replacement_workflow_state($state);
        $fingerprint = $this->get_media_replacement_confirmation_fingerprint('cleanup_apply', $state);
        return '' !== (string) $state['delete_authorized_at']
            && '' !== $fingerprint
            && '' !== (string) $state['delete_authorized_fingerprint']
            && hash_equals($fingerprint, (string) $state['delete_authorized_fingerprint']);
    }

    private function get_media_replacement_confirmation_tokens_for_response()
    {
        $saved = $this->get_media_replacement_workflow_state();
        $tokens = array();
        foreach ((array) $saved['confirmation_tokens'] as $action => $data) {
            if (!is_array($data) || '' === (string) ($data['token'] ?? '')) {
                continue;
            }
            $validation = $this->validate_media_replacement_confirmation_token($action, array(
                'confirmationToken' => (string) $data['token'],
            ));
            if (empty($validation['success'])) {
                continue;
            }
            $public_key = $this->get_media_replacement_confirmation_token_public_key($action);
            if ('' !== $public_key) {
                $tokens[$public_key] = sanitize_text_field((string) $data['token']);
            }
        }
        return $tokens;
    }

    private function add_media_replacement_confirmation_token_to_response(array $response, $action, $should_issue = true)
    {
        if (empty($response['success']) || !$should_issue) {
            return $response;
        }
        $token = $this->issue_media_replacement_confirmation_token($action);
        if (!empty($token)) {
            $response['confirmationTokens'] = isset($response['confirmationTokens']) && is_array($response['confirmationTokens'])
                ? array_merge($response['confirmationTokens'], $token)
                : $token;
        }
        return $response;
    }


    private function get_media_replacement_workflow_runner_capabilities()
    {
        return array(
            'orchestrationVersion'=> self::MEDIA_REPLACEMENT_ORCHESTRATION_VERSION,
            'runnerReady'         => true,
            'readinessRunnerReady'=> true,
            'prepareRunnerReady'  => true,
            'doRunnerReady'       => true,
            'verifyRunnerReady'   => true,
            'deleteRunnerReady'   => true,
            'rollbackRunnerReady' => true,
        );
    }

    public function get_media_library_replacement_workflow_status($args = array())
    {
        global $wpdb;

        $args = is_array($args) ? $args : array();
        $tables_ready = $this->ensure_media_replacement_tables();
        $this->reconcile_media_replacement_recovery_state();
        $saved = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $respect_saved_stage = array_key_exists('respect_saved_stage', $args) ? !empty($args['respect_saved_stage']) : true;
        $saved_stage = isset($saved['workflow_stage']) ? (string) $saved['workflow_stage'] : 'prepare';
        list($configured_target_format, $configured_fallback_format) = $this->get_media_replacement_current_output_policy($saved);
        $format_lock = $this->get_media_replacement_format_lock_state($saved);
        $active_target_format = $this->media_replacement_workflow_exists($saved) ? $saved['target_format'] : '';
        $replacement_policy_changed = '' !== $active_target_format
            && ($active_target_format !== $configured_target_format || $saved['fallback_format'] !== $configured_fallback_format);

        $response = array_merge($this->get_media_replacement_workflow_runner_capabilities(), array(
            'success'             => true,
            'status'              => 'workflow_reset',
            'replacementSession'  => $this->get_media_library_replacement_session_status(),
            'runStatus'           => isset($saved['run_status']) ? (string) $saved['run_status'] : 'idle',
            'activeStep'          => isset($saved['active_step']) ? (string) $saved['active_step'] : '',
            'targetFormat'        => $configured_target_format,
            'activeTargetFormat'  => $active_target_format,
            'collisionPolicy'     => isset($saved['collision_policy']) ? (string) $saved['collision_policy'] : 'block',
            'activeCollisionPolicy' => isset($saved['collision_policy']) ? (string) $saved['collision_policy'] : 'block',
            'replacementPolicyChanged' => $replacement_policy_changed,
            'formatLocked'        => !empty($format_lock['locked']),
            'formatLockTarget'    => (string) ($format_lock['targetFormat'] ?? ''),
            'formatLockMessage'   => (string) ($format_lock['message'] ?? ''),
            'workflowStage'       => 'prepare',
            'message'             => __('Replacement readiness, Prepare, Do, Verify, and Delete Originals use the shared resumable dashboard runner.', 'ultracache'),
            'workflowMessage'     => __('Complete readiness and Prepare, run Do, then run Verify before deleting original JPG/PNG files.', 'ultracache'),
            'workflowUpdatedAt'   => isset($saved['workflow_updated_at']) ? (string) $saved['workflow_updated_at'] : '',
            'workflowVerifyCompleted' => !empty($saved['workflow_verified_at']),
            'workflowVerifiedAt'   => isset($saved['workflow_verified_at']) ? (string) $saved['workflow_verified_at'] : '',
            'cleanupReady'        => false,
            'cleanupCandidates'   => 0,
            'cleanupBlockedItems' => 0,
            'summary'             => array(),
            'readiness'           => $this->get_media_library_replacement_readiness_status(),
            'preDoGuard'          => $this->get_media_library_replacement_pre_do_guard(),
            'prepare'             => $this->get_media_library_replacement_prepare_status($saved),
            'do'                  => $this->get_media_library_replacement_do_status($saved),
            'verify'              => $this->get_media_library_replacement_verify_status(),
            'delete'              => $this->get_media_library_replacement_delete_status(),
            'recovery'            => $this->get_media_replacement_recovery_status($saved),
        ));

        if (!$tables_ready || !$this->media_replacement_workflow_exists($saved)) {
            return $response;
        }

        $prepare_status  = $response['prepare'];
        $do_status       = $response['do'];
        $verify_status   = $response['verify'];
        $rollback_status = $this->get_media_library_replacement_rollback_status();
        $mapping_summary = $this->get_media_replacement_preview_summary();
        $db_summary      = $this->get_media_replacement_database_preview_summary();
        $theme_summary   = $this->get_media_replacement_theme_css_summary();

        $total_items      = isset($mapping_summary['total']) ? max(0, (int) $mapping_summary['total']) : 0;
        $matched_items    = isset($mapping_summary['matched']) ? max(0, (int) $mapping_summary['matched']) : 0;
        $copied_items     = isset($mapping_summary['copied']) ? max(0, (int) $mapping_summary['copied']) : 0;
        $metadata_ready   = isset($mapping_summary['metadata_ready']) ? max(0, (int) $mapping_summary['metadata_ready']) : 0;
        $metadata_updated = isset($mapping_summary['metadata_updated']) ? max(0, (int) $mapping_summary['metadata_updated']) : 0;
        $refs_scanned     = isset($mapping_summary['refs_scanned']) ? max(0, (int) $mapping_summary['refs_scanned']) : 0;
        $failed_items     = isset($mapping_summary['failed']) ? max(0, (int) $mapping_summary['failed']) : 0;

        $db_total         = isset($db_summary['totalRefs']) ? max(0, (int) $db_summary['totalRefs']) : 0;
        $db_pending       = isset($db_summary['pendingRefs']) ? max(0, (int) $db_summary['pendingRefs']) : 0;
        $db_replaced      = isset($db_summary['replacedRefs']) ? max(0, (int) $db_summary['replacedRefs']) : 0;
        $db_verified      = isset($db_summary['verifiedRefs']) ? max(0, (int) $db_summary['verifiedRefs']) : 0;
        $db_not_needed    = max(0, (int) ($db_summary['notNeededRefs'] ?? 0));
        $db_failed        = isset($db_summary['failedRefs']) ? max(0, (int) $db_summary['failedRefs']) : 0;
        $db_verify_failed = isset($db_summary['verifyFailedRefs']) ? max(0, (int) $db_summary['verifyFailedRefs']) : 0;

        $theme_total       = isset($theme_summary['total']) ? max(0, (int) $theme_summary['total']) : 0;
        $theme_pending     = isset($theme_summary['pending']) ? max(0, (int) $theme_summary['pending']) : 0;
        $theme_applied     = isset($theme_summary['applied']) ? max(0, (int) $theme_summary['applied']) : 0;
        $theme_verified    = isset($theme_summary['verified']) ? max(0, (int) $theme_summary['verified']) : 0;
        $theme_failed      = isset($theme_summary['failed']) ? max(0, (int) $theme_summary['failed']) : 0;
        $theme_verify_fail = isset($theme_summary['verifyFailed']) ? max(0, (int) $theme_summary['verifyFailed']) : 0;

        $cleanup_deleted = max(0, (int) ($mapping_summary['cleanup_deleted'] ?? 0));
        $cleanup_failed = max(0, (int) ($mapping_summary['cleanup_failed'] ?? 0));
        $cleanup_candidates = max(0, $total_items - $cleanup_deleted - $cleanup_failed);
        $cleanup_blocked = $cleanup_failed;

        $ref_index_state = $this->get_media_replacement_ref_index_state();
        $db_index_completed = isset($ref_index_state['status']) && 'completed' === (string) $ref_index_state['status'];

        $theme_scan_state = $this->get_media_replacement_theme_css_scan_state();
        $theme_scan_completed = isset($theme_scan_state['status']) && 'completed' === (string) $theme_scan_state['status'];

        $do_ready = $total_items > 0
            && 0 === $failed_items
            && 0 === $matched_items
            && 0 === $copied_items
            && 0 === $metadata_ready
            && ($metadata_updated > 0 || $refs_scanned > 0)
            && !empty($db_index_completed)
            && ($db_total >= 0)
            && !($theme_scan_state && empty($theme_scan_completed));

        $db_done = 0 === $db_total || ($db_total > 0 && $db_replaced + $db_not_needed >= $db_total && 0 === $db_pending && 0 === $db_failed);
        $theme_done = 0 === $theme_total || ($theme_applied + $theme_verified >= $theme_total && 0 === $theme_pending && 0 === $theme_failed);
        $verify_ready = ($db_total > 0 && $db_replaced > $db_verified) || $db_verify_failed > 0 || $theme_applied > $theme_verified || $theme_verify_fail > 0;
        $verified_ready = ($db_total <= 0 || ($db_verified + $db_not_needed >= $db_total && 0 === $db_verify_failed && 0 === $db_failed))
            && ($theme_total <= 0 || ($theme_verified >= $theme_total && 0 === $theme_verify_fail && 0 === $theme_failed));
        $cleanup_ready = $total_items > 0 && $verified_ready && 0 === $cleanup_blocked && 0 === $cleanup_failed;
        $cleanup_complete = $cleanup_ready && $cleanup_deleted > 0 && 0 === $cleanup_candidates;

        $prepare_complete = !empty($prepare_status['prepareComplete']);
        $prepare_blocked_by_missing_generated = $total_items > 0
            && !$prepare_complete
            && 'blocker_decisions' !== (string) ($saved['active_step'] ?? '')
            && ((isset($saved['missingGenerated']) && (int) $saved['missingGenerated'] > 0) || (isset($saved['skipped']) && (int) $saved['skipped'] > 0) || (isset($saved['failed']) && (int) $saved['failed'] > 0));
        $do_complete = !empty($do_status['doComplete']);

        $workflow_verify_completed = !empty($saved['workflow_verified_at']);

        if ($prepare_blocked_by_missing_generated) {
            $stage = 'prepare';
            $message = __('Run AVIF / WebP Batch Conversion successfully first. Prepare found missing generated replacement files and cannot continue to Do.', 'ultracache');
        } elseif ($cleanup_complete || ($cleanup_deleted > 0 && 0 === $cleanup_candidates && 0 === $cleanup_failed && $cleanup_ready)) {
            $stage = 'complete';
            $message = __('Media Library replacement is complete.', 'ultracache');
        } elseif ($respect_saved_stage && 'delete' === $saved_stage) {
            if ($workflow_verify_completed && $cleanup_ready && $cleanup_candidates > 0 && 0 === $cleanup_blocked && $verified_ready) {
                $stage = 'delete';
                $message = __('Verification is clean. Delete Originals is ready.', 'ultracache');
            } elseif (!empty($do_complete)) {
                $stage = 'verify';
                $message = __('Run Verify to validate database, theme CSS, metadata, and cleanup readiness.', 'ultracache');
            } elseif (!empty($prepare_complete)) {
                $stage = 'do';
                $message = __('Prepare is complete. Run Do to switch metadata and apply matched replacements.', 'ultracache');
            } else {
                $stage = 'prepare';
                $message = __('Prepare builds the replacement plan and previews all matched references.', 'ultracache');
            }
        } elseif ($respect_saved_stage && 'verify' === $saved_stage) {
            if (!empty($do_complete)) {
                $stage = 'verify';
                $message = __('Run Verify to validate database, theme CSS, metadata, and cleanup readiness.', 'ultracache');
            } elseif (!empty($prepare_complete)) {
                $stage = 'do';
                $message = __('Prepare is complete. Run Do to switch metadata and apply matched replacements.', 'ultracache');
            } else {
                $stage = 'prepare';
                $message = __('Prepare builds the replacement plan and previews all matched references.', 'ultracache');
            }
        } elseif ($respect_saved_stage && 'do' === $saved_stage) {
            if (!empty($do_complete)) {
                $stage = 'verify';
                $message = __('Do is complete. Run Verify before deleting originals.', 'ultracache');
            } elseif (!empty($prepare_complete) || $do_ready || $metadata_ready > 0 || $db_pending > 0 || $theme_pending > 0) {
                $stage = 'do';
                $message = __('Prepare is complete. Run Do to switch metadata and apply matched replacements.', 'ultracache');
            } else {
                $stage = 'prepare';
                $message = __('Prepare builds the replacement plan and previews all matched references.', 'ultracache');
            }
        } elseif ($workflow_verify_completed && $cleanup_ready && $cleanup_candidates > 0 && 0 === $cleanup_blocked && $verified_ready && 'delete' === $saved_stage) {
            $stage = 'delete';
            $message = __('Verification is clean. Delete Originals is ready.', 'ultracache');
        } elseif (!empty($do_complete) || $verify_ready || ($db_done && $theme_done && !$cleanup_ready)) {
            $stage = 'verify';
            $message = __('Run Verify to validate database, theme CSS, metadata, and cleanup readiness.', 'ultracache');
        } elseif (!empty($prepare_complete) || $do_ready || $metadata_ready > 0 || $db_pending > 0 || $theme_pending > 0) {
            $stage = 'do';
            $message = __('Prepare is complete. Run Do to switch metadata and apply matched replacements.', 'ultracache');
        } else {
            $stage = 'prepare';
            $message = __('Prepare builds the replacement plan and previews all matched references.', 'ultracache');
        }

        $active_step = isset($saved['active_step']) ? sanitize_key((string) $saved['active_step']) : '';
        if (in_array($active_step, array('verify_complete', 'delete_originals', 'delete_failed'), true)) {
            $stage = 'delete';
            $message = 'verify_complete' === $active_step
                ? __('Verification is clean. Delete Originals is ready.', 'ultracache')
                : ('delete_failed' === $active_step
                ? __('Delete Originals stopped on failed rows. Retry after reviewing the reported blocker.', 'ultracache')
                : ('paused' === (string) ($saved['run_status'] ?? '')
                    ? __('Delete Originals is paused and can resume from the remaining verified rows.', 'ultracache')
                    : __('Delete Originals is processing the remaining verified rows.', 'ultracache')));
        } elseif ('delete_complete' === $active_step) {
            $stage = 'complete';
            $message = __('Media Library replacement is complete.', 'ultracache');
        } elseif ('kept_originals' === $active_step) {
            $stage = 'complete';
            $message = __('All affected files remain original. No replacement work was applied.', 'ultracache');
        } elseif (in_array($active_step, array('rollback_database', 'rollback_theme_css', 'rollback_metadata', 'rollback_files', 'rollback_flush', 'rollback_failed', 'rollback_complete'), true)) {
            $stage = 'rollback';
            $message = (string) ($rollback_status['message'] ?? __('Rollback Replacement is restoring the current replacement workflow.', 'ultracache'));
        }

        if (empty($prepare_status['prepareComplete']) && !in_array($active_step, array('delete_originals', 'delete_failed', 'delete_complete', 'rollback_database', 'rollback_theme_css', 'rollback_metadata', 'rollback_files', 'rollback_flush', 'rollback_failed', 'rollback_complete'), true)) {
            $stage = 'prepare';
            $message = !empty($prepare_status['prepareFailed'])
                ? ((string) ($prepare_status['message'] ?? __('Prepare failed.', 'ultracache')))
                : ((string) ($prepare_status['message'] ?? __('Prepare is still running.', 'ultracache')));
        } elseif ('prepare' === $stage) {
            $stage = 'do';
            $message = __('Prepare is complete. Run or resume Do.', 'ultracache');
        }

        // Runners persist their real transitions. Deriving a display stage must
        // not rewrite that durable state or require an unrelated write to succeed.
        $response['status']              = 'workflow_reset';
        $response['orchestrationVersion']= self::MEDIA_REPLACEMENT_ORCHESTRATION_VERSION;
        $response['runnerReady']         = true;
        $response['readinessRunnerReady']= true;
        $response['prepareRunnerReady']  = true;
        $response['doRunnerReady']       = true;
        $response['verifyRunnerReady']   = true;
        $response['deleteRunnerReady']   = true;
        $response['replacementSession']  = $this->get_media_library_replacement_session_status();
        $response['readiness']           = $this->get_media_library_replacement_readiness_status();
        $response['preDoGuard']          = isset($do_status['preDoGuard']) && is_array($do_status['preDoGuard']) ? $do_status['preDoGuard'] : array();
        $response['prepare']             = $prepare_status;
        $response['do']                  = $do_status;
        $response['verify']              = $verify_status;
        $response['delete']              = $this->get_media_library_replacement_delete_status();
        $response['rollback']            = $rollback_status;
        $response['recovery']            = $this->get_media_replacement_recovery_status($saved);
        $response['runStatus']           = isset($saved['run_status']) ? (string) $saved['run_status'] : 'idle';
        $response['activeStep']          = isset($saved['active_step']) ? (string) $saved['active_step'] : '';
        $response['workflowStage']       = $stage;
        $response['message']             = __('Replacement readiness, Prepare, Do, Verify, Delete Originals, and Rollback Replacement use the shared resumable dashboard runner.', 'ultracache');
        $response['workflowMessage']     = 'rollback' === $stage
            ? (string) ($rollback_status['message'] ?? __('Rollback Replacement is restoring the current replacement workflow.', 'ultracache'))
            : __('Complete readiness, Prepare, Do, and Verify, then run or resume Delete Originals for the verified JPG/PNG rows.', 'ultracache');
        $response['workflowUpdatedAt']   = $saved['workflow_updated_at'];
        $response['workflowVerifyCompleted'] = !empty($saved['workflow_verified_at']);
        $response['workflowVerifiedAt']   = isset($saved['workflow_verified_at']) ? (string) $saved['workflow_verified_at'] : '';
        $response['cleanupReady']        = $cleanup_ready;
        $response['cleanupCandidates']   = $cleanup_candidates;
        $response['cleanupBlockedItems'] = $cleanup_blocked;
        $response['cleanupDeleted']      = $cleanup_deleted;
        $response['cleanupFailed']       = $cleanup_failed;
        $response['metadataUpdated']     = $metadata_updated;
        $response['refsScanned']         = $refs_scanned;
        $response['missingGenerated']    = isset($saved['missingGenerated']) ? max(0, (int) $saved['missingGenerated']) : 0;
        $response['skipped']             = isset($saved['skipped']) ? max(0, (int) $saved['skipped']) : 0;
        $response['failed']              = isset($saved['failed']) ? max(0, (int) $saved['failed']) : 0;
        $response['referencesFound']     = isset($mapping_summary['refsFound']) ? max(0, (int) $mapping_summary['refsFound']) : 0;
        $response['matchedRefs']         = $db_total;
        $response['replacedRefs']        = $db_replaced;
        $response['verifiedRefs']        = $db_verified;
        $response['notNeededRefs']       = $db_not_needed;
        $response['pendingRefs']         = $db_pending;
        $response['failedRefs']          = $db_failed;
        $response['verifyFailedRefs']    = $db_verify_failed;
        $response['themeCssRefs']        = $theme_total;
        $response['themeCssPendingRefs'] = $theme_pending;
        $response['themeCssAppliedRefs'] = $theme_applied;
        $response['themeCssVerifiedRefs'] = $theme_verified;
        $response['themeCssFailedRefs']  = $theme_failed;
        $response['themeCssVerifyFailedRefs'] = $theme_verify_fail;
        $response['summary']             = array_merge($db_summary, array(
            'registryRows' => $total_items,
            'metadataUpdated' => $metadata_updated,
            'refsScanned' => $refs_scanned,
            'cleanupCandidates' => $cleanup_candidates,
            'cleanupBlockedItems' => $cleanup_blocked,
            'cleanupDeleted' => $cleanup_deleted,
            'cleanupFailed' => $cleanup_failed,
        ));

        $response['summaryReadError'] = (string) ($mapping_summary['readError'] ?? '');
        if ('' !== $response['summaryReadError']) {
            foreach (array('cleanupCandidates', 'cleanupBlockedItems', 'cleanupDeleted', 'cleanupFailed', 'metadataUpdated', 'refsScanned') as $key) {
                $response[$key] = null; $response['summary'][$key] = null;
            }
            $response['summary']['registryRows'] = null;
            $response['summary']['readError'] = $response['summaryReadError'];
            $response['cleanupReady'] = !empty($response['delete']['deleteReady']) || !empty($response['delete']['deleteComplete']);
        }

        $response['databaseStatisticsAvailable'] = !isset($db_summary['statisticsAvailable']) || $db_summary['statisticsAvailable'];
        $response['themeCssStatisticsAvailable'] = !isset($theme_summary['statisticsAvailable']) || $theme_summary['statisticsAvailable'];
        if (!$response['databaseStatisticsAvailable']) {
            foreach (array('matchedRefs', 'replacedRefs', 'verifiedRefs', 'notNeededRefs', 'pendingRefs', 'failedRefs', 'verifyFailedRefs') as $key) { $response[$key] = null; }
        }
        if (!$response['themeCssStatisticsAvailable']) {
            foreach (array('themeCssRefs', 'themeCssPendingRefs', 'themeCssAppliedRefs', 'themeCssVerifiedRefs', 'themeCssFailedRefs', 'themeCssVerifyFailedRefs') as $key) { $response[$key] = null; }
        }
        $response['confirmationTokens'] = $this->get_media_replacement_confirmation_tokens_for_response();
        return $response;
    }

    /** Find legacy registry data for initial discovery or explicit Restart cleanup, never worker admission. */
    private function media_replacement_has_registry_rows()
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        if ('' === $table || !($wpdb instanceof wpdb) || !$this->media_replacement_items_table_exists()) { return false; }
        $row = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i LIMIT 1', $table));
        if ('' !== (string) $wpdb->last_error) {
            $message = __('Existing replacement rows could not be read.', 'ultracache') . ' ' . $wpdb->last_error;
            $this->record_media_replacement_resource_failure('registry-discovery', 'registry_discovery_read_failed', array(), array('code' => 'registry_discovery_read_failed', 'message' => $message));
            throw new Ultra_Cache_Media_Replacement_Storage_Exception($message);
        }
        return null !== $row;
    }

    private function get_empty_media_replacement_planned_destination()
    {
        return array(
            'relativePath'                    => '',
            'intendedPath'                    => '',
            'url'                             => '',
            'filename'                        => '',
            'intendedFilename'                => '',
            'collision'                       => false,
            'existingUploadReplacement'       => false,
            'existingUploadReplacementValid'  => false,
        );
    }

    private function build_media_replacement_planned_destination($old_relative_path, $target_format)
    {
        $target_format = in_array((string) $target_format, array('avif', 'webp'), true) ? (string) $target_format : 'webp';
        $uploads       = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);

        if (empty($uploads['basedir'])) {
            return $this->get_empty_media_replacement_planned_destination();
        }

        $old_relative_path = ltrim(str_replace('\\', '/', (string) $old_relative_path), '/');
        if ('' === $old_relative_path || false !== strpos($old_relative_path, "\0")) {
            return $this->get_empty_media_replacement_planned_destination();
        }

        $directory = wp_normalize_path(dirname($old_relative_path));
        $directory = ('.' === $directory || '/' === $directory) ? '' : trim($directory, '/');
        $basename  = basename($old_relative_path);
        $stem      = (string) pathinfo($basename, PATHINFO_FILENAME);
        $filename  = sanitize_file_name($stem . '.' . $target_format);
        if ('' === $filename || '.' . $target_format === $filename) {
            $filename = sanitize_file_name('ultracache-media-' . md5($old_relative_path) . '.' . $target_format);
        }

        $relative_path = ('' !== $directory ? trailingslashit($directory) : '') . $filename;
        $target_file   = $this->build_media_replacement_destination_file_path($relative_path);
        $exists        = '' !== $target_file && $this->optimized_storage_path_exists($target_file, true);
        $valid         = $exists && $this->is_valid_generated_media_file($target_file, $target_format, 'media_replacement_existing_destination_validate');

        return array(
            'relativePath'                    => $relative_path,
            'intendedPath'                    => $relative_path,
            'url'                             => $this->build_media_replacement_public_url($relative_path),
            'filename'                        => $filename,
            'intendedFilename'                => $filename,
            'collision'                       => false,
            'existingUploadReplacement'       => $exists,
            'existingUploadReplacementValid'  => $valid,
        );
    }

    /** Statistics describe work; their aggregate result never authorizes deletion. */
    private function get_media_replacement_item_statistics()
    {
        global $wpdb;
        $table = $this->get_media_replacement_items_table_name();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT status, COUNT(*) AS item_count, SUM(old_size) AS old_total, SUM(new_size) AS new_total FROM %i GROUP BY status', $table
        ), ARRAY_A);
        $error = '';
        if (!is_array($rows) || '' !== (string) $wpdb->last_error) {
            $error = __('Media item statistics could not be read.', 'ultracache') . ' ' . (string) $wpdb->last_error;
            $this->record_media_replacement_resource_failure('item-statistics', 'item_statistics_read_failed', array(), array('code' => 'item_statistics_read_failed', 'message' => $error));
        }
        return array('rows' => is_array($rows) && '' === $error ? $rows : array(), 'readError' => $error);
    }

    private function get_media_replacement_preview_summary()
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $statistics = $this->get_media_replacement_item_statistics();
        $rows = $statistics['rows'];

        $summary = array(
            'total'           => 0,
            'matched'         => 0,
            'copied'          => 0,
            'metadata_ready'  => 0,
            'metadata_updated'=> 0,
            'refs_scanned'    => 0,
            'metadata_restored' => 0,
            'metadata_rollback_failed' => 0,
            'metadata_failed' => 0,
            'cleanup_deleted' => 0,
            'cleanup_deleting' => 0,
            'cleanup_failed'  => 0,
            'skipped'         => 0,
            'failed'          => 0,
            'pending'         => 0,
            'oldTotalSize'    => 0,
            'targetTotalSize' => 0,
            'refsFound'       => 0,
            'serializedRefs'  => 0,
            'jsonRefs'        => 0,
        );

        foreach ((array) $rows as $row) {
            $status = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count  = isset($row['item_count']) ? (int) $row['item_count'] : 0;
            if ('excluded' !== $status) {
                $summary['total'] += max(0, $count);
            }
            if (array_key_exists($status, $summary)) {
                $summary[$status] += max(0, $count);
            }
            if (in_array($status, array('matched', 'copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored'), true)) {
                $summary['oldTotalSize']    += isset($row['old_total']) ? max(0, (int) $row['old_total']) : 0;
                $summary['targetTotalSize'] += isset($row['new_total']) ? max(0, (int) $row['new_total']) : 0;
            }
        }

        if ('' !== $statistics['readError']) {
            foreach (array_keys($summary) as $key) {
                if (!in_array($key, array('refsFound', 'serializedRefs', 'jsonRefs'), true)) { $summary[$key] = null; }
            }
        }
        $summary['readError'] = $statistics['readError'];
        $refs_table = $this->get_media_replacement_refs_table_name();
        if ('' !== $refs_table && $this->media_replacement_refs_table_exists()) {
            $ref_row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT COUNT(*) AS refs_found, SUM(serialized) AS serialized_refs, SUM(json_detected) AS json_refs FROM %i',
                    $refs_table
                ),
                ARRAY_A
            );
            if (is_array($ref_row)) {
                $summary['refsFound']      = isset($ref_row['refs_found']) ? max(0, (int) $ref_row['refs_found']) : 0;
                $summary['serializedRefs'] = isset($ref_row['serialized_refs']) ? max(0, (int) $ref_row['serialized_refs']) : 0;
                $summary['jsonRefs']       = isset($ref_row['json_refs']) ? max(0, (int) $ref_row['json_refs']) : 0;
            }
        }

        return $summary;
    }

    private function get_media_replacement_preview_rows($limit = 200, $offset = 0)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $limit       = max(1, min(500, absint($limit)));
        $offset      = max(0, absint($offset));

        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, source_format, target_format, fallback_format, old_relative_path, old_url, generated_file_path, new_relative_path, new_url, new_file_path, old_mime, new_mime, old_size, new_size, destination_existed, destination_overwritten, destination_previous_size, destination_previous_hash, destination_backup_path, destination_backup_size, destination_backup_hash, destination_published_size, destination_published_hash, status, error_message FROM %i ORDER BY id ASC LIMIT %d OFFSET %d',
                $items_table,
                $limit,
                $offset
            ),
            ARRAY_A
        );

        $items = array();
        foreach ((array) $rows as $row) {
            $attachment_id = isset($row['attachment_id']) ? absint($row['attachment_id']) : 0;
            $target_format = isset($row['target_format']) ? sanitize_key((string) $row['target_format']) : '';
            $status        = isset($row['status']) ? sanitize_key((string) $row['status']) : '';
            $old_relative  = isset($row['old_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['old_relative_path']), '/') : '';
            $generated     = isset($row['generated_file_path']) ? wp_normalize_path((string) $row['generated_file_path']) : '';
            $generated_rel = '';

            if ('' !== $generated && method_exists($this, 'get_uploads_relative_path_from_source')) {
                $maybe_generated_rel = $this->get_uploads_relative_path_from_source($generated);
                $generated_rel       = is_string($maybe_generated_rel) ? $maybe_generated_rel : '';
            }

            $stored_new_relative = isset($row['new_relative_path']) ? ltrim(str_replace('\\', '/', (string) $row['new_relative_path']), '/') : '';
            $stored_new_url      = isset($row['new_url']) ? esc_url_raw((string) $row['new_url']) : '';
            $destination = $this->get_empty_media_replacement_planned_destination();

            if ('' !== $stored_new_relative) {
                $destination = array(
                    'relativePath'                    => $stored_new_relative,
                    'intendedPath'                    => $stored_new_relative,
                    'url'                             => '' !== $stored_new_url ? $stored_new_url : $this->build_media_replacement_public_url($stored_new_relative),
                    'filename'                        => basename($stored_new_relative),
                    'intendedFilename'                => basename($stored_new_relative),
                    'collision'                       => false,
                    'existingUploadReplacement'       => false,
                    'existingUploadReplacementValid'  => false,
                );
            } elseif (in_array($status, array('matched', 'copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored'), true) && '' !== $old_relative) {
                $destination = $this->build_media_replacement_planned_destination($old_relative, $target_format);
            }

            $planned_file = $this->build_media_replacement_destination_file_path((string) $destination['relativePath']);
            $existing_destination = '' !== $planned_file && $this->optimized_storage_path_exists($planned_file, true);
            $existing_destination_valid = $existing_destination
                && $this->is_valid_generated_media_file($planned_file, $target_format, 'media_replacement_preview_existing_destination_validate');
            $existing_destination_identical = $existing_destination_valid
                && '' !== $generated
                && $this->media_replacement_files_are_identical($generated, $planned_file);
            $destination['collision'] = $existing_destination && !$existing_destination_identical;
            $destination['existingUploadReplacement'] = $existing_destination;
            $destination['existingUploadReplacementValid'] = $existing_destination_identical;

            $title = $attachment_id > 0 ? get_the_title($attachment_id) : '';
            $title = is_string($title) && '' !== $title ? $title : sprintf(
                /* translators: %d: attachment ID. */
                __('Attachment #%d', 'ultracache'),
                $attachment_id
            );

            $old_size    = isset($row['old_size']) ? max(0, (int) $row['old_size']) : 0;
            $target_size = isset($row['new_size']) ? max(0, (int) $row['new_size']) : 0;
            $saving      = in_array($status, array('matched', 'copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored'), true) ? max(0, $old_size - $target_size) : 0;

            $items[] = array(
                'id'                 => isset($row['id']) ? absint($row['id']) : 0,
                'attachmentId'       => $attachment_id,
                'itemScope'          => isset($row['item_scope']) ? sanitize_key((string) $row['item_scope']) : 'main',
                'sizeName'           => isset($row['size_name']) ? sanitize_key((string) $row['size_name']) : '',
                'title'              => $title,
                'sourceFormat'       => isset($row['source_format']) ? sanitize_key((string) $row['source_format']) : '',
                'targetFormat'       => $target_format,
                'fallbackFormat'     => isset($row['fallback_format']) ? sanitize_key((string) $row['fallback_format']) : '',
                'oldRelativePath'    => $old_relative,
                'oldUrl'             => isset($row['old_url']) ? esc_url_raw((string) $row['old_url']) : '',
                'oldMime'            => isset($row['old_mime']) ? sanitize_mime_type((string) $row['old_mime']) : '',
                'targetMime'         => isset($row['new_mime']) ? sanitize_mime_type((string) $row['new_mime']) : '',
                'generatedPath'      => $generated_rel,
                'plannedRelativePath'=> (string) $destination['relativePath'],
                'plannedUrl'         => esc_url_raw((string) $destination['url']),
                'plannedFilename'    => (string) $destination['filename'],
                'newFilePath'        => isset($row['new_file_path']) ? wp_normalize_path((string) $row['new_file_path']) : '',
                'intendedFilename'   => (string) $destination['intendedFilename'],
                'hasCollision'       => !empty($destination['collision']),
                'existingUploadReplacement'      => !empty($destination['existingUploadReplacement']),
                'existingUploadReplacementValid' => !empty($destination['existingUploadReplacementValid']),
                'destinationOverwritten' => !empty($row['destination_overwritten']),
                'destinationBackupPath' => isset($row['destination_backup_path']) ? wp_normalize_path((string) $row['destination_backup_path']) : '',
                'oldSize'            => $old_size,
                'targetSize'         => $target_size,
                'savingBytes'        => $saving,
                'savingPercent'      => ($old_size > 0 && in_array($status, array('matched', 'copied', 'metadata_ready', 'metadata_updated', 'refs_scanned', 'metadata_restored'), true)) ? round(($saving / $old_size) * 100, 1) : 0,
                'status'             => $status,
                'errorMessage'       => isset($row['error_message']) ? wp_strip_all_tags((string) $row['error_message']) : '',
            );
        }

        return $items;
    }

    public function get_media_library_replacement_mapping_preview($args = array())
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

        $summary = $this->get_media_replacement_preview_summary();
        if (empty($summary) || empty($summary['total'])) {
            return array(
                'success' => true,
                'message' => __('No Media Library replacement registry rows were found for the current workflow. Run Prepare / Resume Library Replacement after restoring a JPG/PNG Media Library state, or roll back attachment metadata before rebuilding the plan.', 'ultracache'),
                'hasPreview' => false,
                'summary' => array(),
                'items' => array(),
                'limit' => $limit,
                'offset' => $offset,
                'returned' => 0,
                'hasMore' => false,
                'nextOffset' => $offset,
                'previousOffset' => max(0, $offset - $limit),
                'previewOnly' => true,
                'nextStep' => __('Restore the database backup or roll back attachment metadata, then run Restart Replacement Plan again.', 'ultracache'),
            );
        }

        $items = $this->get_media_replacement_preview_rows($limit, $offset);
        $first_item = !empty($items[0]) && is_array($items[0]) ? $items[0] : array();
        $target_format = !empty($first_item['targetFormat']) ? (string) $first_item['targetFormat'] : '';
        $fallback_format = !empty($first_item['fallbackFormat']) ? (string) $first_item['fallbackFormat'] : '';
        $next_step = __('Next step: copy the matched converted files into the normal WordPress uploads folders.', 'ultracache');
        if (!empty($summary['metadata_restored'])) {
            $next_step = __('Attachment metadata rollback is complete for restored rows. Copied replacement files still remain until cleanup tools are added.', 'ultracache');
        } elseif (!empty($summary['refs_scanned'])) {
            $next_step = __('Next step: preview database replacements before applying serialized-aware changes. Site content has not been replaced yet.', 'ultracache');
        } elseif (!empty($summary['metadata_updated'])) {
            $next_step = __('Next step: scan database references for the old image URLs and paths. Site content references have not been replaced yet.', 'ultracache');
        } elseif (!empty($summary['metadata_ready'])) {
            $next_step = __('Next step: switch attachment metadata to the copied replacement files. Site content references have not been replaced yet.', 'ultracache');
        } elseif (!empty($summary['copied'])) {
            $next_step = __('Next step: prepare attachment metadata updates. Site content references have not been replaced yet.', 'ultracache');
        }

        return array(
            'success'        => true,
            'message'        => __('Media Library replacement mapping preview is ready. Files are copied only after you run the copy step; attachment metadata and database content are not changed here.', 'ultracache'),
            'hasPreview'     => true,
            'targetFormat'   => $target_format,
            'fallbackFormat' => $fallback_format,
            'summary'        => $summary,
            'items'          => $items,
            'limit'          => $limit,
            'offset'         => $offset,
            'returned'       => count($items),
            'hasMore'        => ($offset + count($items)) < (int) $summary['total'],
            'nextOffset'     => ($offset + count($items)) < (int) $summary['total'] ? $offset + count($items) : $offset,
            'previousOffset' => max(0, $offset - $limit),
            'previewOnly'    => true,
            'nextStep'       => $next_step,
        );
    }


    private function get_media_replacement_pre_do_state_blockers(array $state)
    {
        $blockers = array();
        list($target_format, $fallback_format) = $this->get_media_replacement_current_output_policy($state);
        if ($state['target_format'] !== $target_format || $state['fallback_format'] !== $fallback_format) {
            $this->add_media_replacement_start_guard_blocker($blockers, 'output_policy_changed', __('The image replacement policy changed after Prepare. Rebuild Prepare for the selected format.', 'ultracache'));
        }

        $prepare_complete = 'prepare_complete' === $state['active_step']
            && 'completed' === $state['run_status']
            && '' !== $state['prepare_completed_at'];
        if (!$prepare_complete) {
            $this->add_media_replacement_start_guard_blocker($blockers, 'prepare_not_complete', __('Complete Prepare before running Do.', 'ultracache'));
        }
        if ('do' !== $state['workflow_stage']) {
            $this->add_media_replacement_start_guard_blocker($blockers, 'workflow_stage_not_do', __('Prepare has not reached the Do stage.', 'ultracache'));
        }

        return $blockers;
    }

    public function get_media_library_replacement_pre_do_guard($args = array())
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $blockers = array();
        if (!$this->ensure_media_replacement_tables()) {
            $this->add_media_replacement_start_guard_blocker($blockers, 'replacement_tables_unavailable', __('Media Library replacement registry tables are not available.', 'ultracache'));
        }
        $blockers = array_merge($blockers, $this->get_media_replacement_pre_do_state_blockers($state));
        // Work rows and actual resources are consumed at their point of use.
        // Aggregate counters and historical fingerprints do not authorize Do.
        $allowed = empty($blockers);
        return array(
            'success' => true, 'allowed' => $allowed, 'blocked' => !$allowed,
            'status' => $allowed ? 'pre_do_ready' : 'pre_do_blocked',
            'message' => $allowed ? __('The prepared replacement is ready. Do processes each selected resource.', 'ultracache') : implode(' ', array_column($blockers, 'message')),
            'blockers' => $blockers,
        );
    }


    private function complete_media_replacement_prepare(array $state)
    {
        if (!empty($state['prepare_failed_steps'])) {
            return $this->finish_media_replacement_prepare_failures($state);
        }
        $now = current_time('mysql', true);
        // Retain the existing confirmation field as a plan identity, not a
        // checksum/approval of counters or a second destination-file pass.
        if ('' === (string) $state['pre_do_plan_fingerprint']) {
            $state['pre_do_plan_fingerprint'] = wp_generate_uuid4();
        }
        $state['status'] = 'completed';
        $state['run_status'] = 'completed';
        $state['active_step'] = 'prepare_complete';
        $state['prepare_completed_at'] = $now;
        $state['completed_at'] = $now;
        $state['workflow_stage'] = 'do';
        $state['workflow_message'] = __('Prepare is complete. Do processes each selected resource and checks its current destination when needed.', 'ultracache');
        $state['workflow_updated_at'] = $now;
        $state['last_error'] = '';
        return $this->update_media_replacement_workflow_state($state);
    }

    /** Keep actual unfinished work for Retry, after independent planning has run. */
    private function finish_media_replacement_prepare_failures(array $state)
    {
        $state['status'] = 'failed';
        $state['run_status'] = 'failed';
        $state['active_step'] = 'prepare_failed';
        $state['workflow_stage'] = 'prepare';
        $state['prepare_completed_at'] = '';
        $state['last_error'] = implode(' | ', array_values($state['prepare_failed_steps']));
        $state['workflow_message'] = $state['last_error'];
        $state['updated_at'] = current_time('mysql', true);
        return $this->update_media_replacement_workflow_state($state);
    }

    /** A failed phase skips only its dependent preview/match work. */
    private function get_media_replacement_prepare_independent_next($step)
    {
        $next = array(
            'copy' => 'metadata_plan',
            'metadata_plan' => 'database_scan',
            'database_scan' => 'theme_css_scan',
            'database_match' => 'theme_css_scan',
            'database_preview' => 'theme_css_scan',
            'theme_css_scan' => '',
            'theme_css_preview' => '',
        );
        return $next[$step] ?? null;
    }


    private function get_media_replacement_prepare_step_rank($step)
    {
        $steps = array(
            'registry_scan',
            'copy',
            'validate',
            'metadata_plan',
            'database_scan',
            'database_match',
            'database_preview',
            'theme_css_scan',
            'theme_css_preview',
            'blocker_decisions',
            'pre_do_validate',
            'prepare_complete',
        );
        $rank = array_search(sanitize_key((string) $step), $steps, true);
        return false === $rank ? -1 : (int) $rank;
    }

    /** Actual saved phase; returning an action result requires no diagnostic reads. */
    private function get_media_replacement_prepare_phase_status(array $state)
    {
        $complete = 'kept_originals' === $state['active_step'] || '' !== $state['prepare_completed_at'];
        $failed = 'prepare_failed' === $state['active_step']
            || ('failed' === $state['run_status'] && 'prepare' === $state['workflow_stage']);
        $decisions_required = 'blocker_decisions' === $state['active_step'] || 'decisions_required' === $state['status'];
        $response = array('success' => true, 'status' => $state['status'], 'runStatus' => $state['run_status'],
            'activeStep' => $state['active_step'], 'workflowStage' => $state['workflow_stage'],
            'message' => $failed ? $state['last_error'] : $state['workflow_message'],
            'prepareComplete' => $complete, 'prepareFailed' => $failed,
            'canRetryPrepare' => $failed && !empty($state['prepare_failed_steps']),
            'failedSteps' => $state['prepare_failed_steps'], 'decisionsRequired' => $decisions_required,
            'hasMore' => $this->media_replacement_workflow_exists($state) && !$complete && !$failed && !$decisions_required,
            'statisticsAvailable' => false, 'processed' => null, 'total' => null, 'progressPercent' => null);
        if ($complete && !$this->get_media_replacement_pre_do_state_blockers($state)) {
            $response['do'] = array('doReady' => true, 'doComplete' => false, 'doFailed' => false,
                'status' => $state['status'], 'runStatus' => $state['run_status'], 'activeStep' => $state['active_step'],
                'hasMore' => true, 'statisticsAvailable' => false, 'processed' => null, 'total' => null,
                'message' => __('The prepared replacement is ready to start.', 'ultracache'));
        }
        return $response;
    }

    public function get_media_library_replacement_prepare_status($state = null, $blocker_statistics = null)
    {
        $state = $this->normalize_media_replacement_workflow_state(is_array($state) ? $state : $this->get_media_replacement_workflow_state());
        $blocker_statistics = is_array($blocker_statistics) ? $blocker_statistics : $this->get_media_replacement_optional_blocker_statistics();
        $copy_summary = $this->get_media_replacement_copy_summary();
        $metadata_summary = $this->get_media_replacement_metadata_summary();
        $ref_state = $this->get_media_replacement_ref_index_state();
        $match_summary = $this->get_media_replacement_ref_match_summary();
        $theme_state = $this->get_media_replacement_theme_css_scan_state();
        $theme_summary = $this->get_media_replacement_theme_css_summary();
        $theme_stream = $this->get_media_replacement_theme_css_stream_state();

        $copy_statistics_available = !isset($copy_summary['statisticsAvailable']) || $copy_summary['statisticsAvailable'];
        $metadata_statistics_available = !isset($metadata_summary['statisticsAvailable']) || $metadata_summary['statisticsAvailable'];
        $index_statistics_available = !isset($match_summary['indexStatisticsAvailable']) || $match_summary['indexStatisticsAvailable'];
        $planned_statistics_available = !isset($match_summary['plannedStatisticsAvailable']) || $match_summary['plannedStatisticsAvailable'];
        $statistics_available = $copy_statistics_available && $metadata_statistics_available && $index_statistics_available;
        $total_candidates = max(0, (int) $state['total_candidates']);
        $registry_processed = min($total_candidates, max(0, (int) $state['scanned']));
        $readiness = $this->get_media_library_replacement_readiness_status();
        $readiness_variants = max(0, (int) ($readiness['requiredVariants'] ?? 0));
        $decisions_completed = '' !== (string) ($state['decisions_completed_at'] ?? '');
        $variant_total = $decisions_completed
            ? max(0, (int) ($copy_summary['copyProgressTotal'] ?? 0))
            : max($readiness_variants, max(0, (int) ($copy_summary['copyProgressTotal'] ?? 0)));
        $copy_processed = min($variant_total, max(0, (int) ($copy_summary['copyProgressItems'] ?? 0)));
        $metadata_total = max(0, (int) ($metadata_summary['metadataProgressTotal'] ?? 0));
        $metadata_processed = min($metadata_total, max(0, (int) ($metadata_summary['metadataProgressItems'] ?? 0)));
        $db_scan_total = max(0, (int) ($ref_state['total_specs'] ?? 0));
        $db_scan_processed = min($db_scan_total, max(0, (int) ($ref_state['cursor_spec_index'] ?? 0)));
        $db_index_complete_for_progress = isset($ref_state['status']) && 'completed' === (string) $ref_state['status'];
        $db_match_total = $db_index_complete_for_progress ? max(0, (int) ($match_summary['indexedTotal'] ?? 0)) : 0;
        $db_match_processed = min($db_match_total, max(0, $db_match_total - (int) ($match_summary['indexedPending'] ?? 0)));
        $theme_file_total = max(0, (int) ($theme_state['total_files'] ?? 0));
        $theme_total = $theme_file_total;
        $theme_processed = min(
            $theme_total,
            max(0, (int) ($theme_state['scanned_files'] ?? 0))
        );
        $rank = $this->get_media_replacement_prepare_step_rank($state['active_step']);
        $db_preview_processed = $rank > $this->get_media_replacement_prepare_step_rank('database_preview') ? 1 : 0;
        $theme_preview_processed = $rank > $this->get_media_replacement_prepare_step_rank('theme_css_preview') ? 1 : 0;
        $preview_total = $this->media_replacement_workflow_exists($state) ? 2 : 0;

        $total = $total_candidates + $variant_total + $metadata_total + $db_scan_total + $db_match_total + $theme_total + $preview_total;
        $processed = $registry_processed + $copy_processed + $metadata_processed + $db_scan_processed + $db_match_processed + $theme_processed + $db_preview_processed + $theme_preview_processed;
        $phase = $this->get_media_replacement_prepare_phase_status($state);
        $complete = $phase['prepareComplete'];
        $failed = $phase['prepareFailed'];
        $decisions_required = $phase['decisionsRequired'];
        $has_more = $phase['hasMore'];
        if ($complete || $decisions_required) {
            $processed = $total;
        }

        $message = __('Prepare has not started.', 'ultracache');
        if ($failed) {
            $message = $state['last_error'] ?: __('Prepare failed.', 'ultracache');
        } elseif ('paused' === $state['run_status'] && '' !== $state['last_error']) {
            $message = $state['last_error'];
        } elseif ('kept_originals' === $state['active_step']) {
            $message = __('Prepare is complete. All affected files remain original.', 'ultracache');
        } elseif ($complete) {
            $message = __('Prepare is complete. File, metadata, database, and Theme CSS plans are ready.', 'ultracache');
        } elseif ('registry_scan' === $state['active_step']) {
            $message = __('Prepare is building the main and intermediate replacement registry.', 'ultracache');
        } elseif ('blocker_decisions' === $state['active_step']) {
            $message = $state['workflow_message'] ?: __('Prepare completed discovery and planning. Resolve the recorded blocker groups to finalize the plan.', 'ultracache');
        } elseif ('copy' === $state['active_step']) {
            $message = __('Prepare is copying or reusing replacement files in WordPress uploads.', 'ultracache');
        } elseif ('validate' === $state['active_step']) {
            $message = __('Prepare will continue metadata planning from the older saved step.', 'ultracache');
        } elseif ('metadata_plan' === $state['active_step']) {
            $message = __('Prepare is building attachment metadata plans without changing the Media Library.', 'ultracache');
        } elseif ('database_scan' === $state['active_step']) {
            $message = __('Prepare is building the resumable database-wide JPG/PNG reference index.', 'ultracache');
        } elseif ('database_match' === $state['active_step']) {
            $message = __('Prepare is matching indexed database references to replacement registry rows.', 'ultracache');
        } elseif ('database_preview' === $state['active_step']) {
            $message = __('Prepare is finalizing the database replacement preview and confirmation state.', 'ultracache');
        } elseif ('theme_css_scan' === $state['active_step']) {
            $theme_phase = sanitize_key((string) ($theme_state['phase'] ?? ''));
            if ('discover' === $theme_phase) {
                $message = sprintf(
                    /* translators: %d: CSS files discovered so far. */
                    __('Prepare is discovering current and parent theme CSS files from a saved directory cursor. %d CSS files have been found so far.', 'ultracache'),
                    max(0, (int) ($theme_state['discovered_files'] ?? 0))
                );
            } elseif ('validate_file_set' === $theme_phase) {
                $message = __('Prepare is finishing the previously completed Theme CSS content scan.', 'ultracache');
            } else {
                $message = __('Prepare is scanning the persisted Theme CSS inventory for matching references.', 'ultracache');
            }
        } elseif ('theme_css_preview' === $state['active_step']) {
            $message = __('Prepare is finalizing the Theme CSS replacement preview and confirmation state.', 'ultracache');
        } elseif ('pre_do_validate' === $state['active_step'] || ('prepare_complete' === $state['active_step'] && !$complete)) {
            $message = __('Prepare is finishing the prepared file choices and reference plans.', 'ultracache');
        }

        $response = array(
            'success'             => true,
            'status'              => $state['status'],
            'runStatus'           => $state['run_status'],
            'activeStep'          => $state['active_step'],
            'workflowStage'       => $state['workflow_stage'],
            'message'             => $message,
            'hasMore'             => $has_more,
            'prepareComplete'     => $complete,
            'prepareFailed'       => $failed,
            'canRetryPrepare'     => $failed && !empty($state['prepare_failed_steps']),
            'failedSteps'         => $state['prepare_failed_steps'],
            'decisionsRequired'    => $decisions_required,
            'blockerGroups'        => $blocker_statistics['groupCount'],
            'blockerItems'         => $blocker_statistics['affectedVariants'],
            'unresolvedBlockerGroups' => max(0, (int) $state['unresolved_blocker_groups']),
            'excludedAttachments'  => $blocker_statistics['excludedAttachments'],
            'blockerStatisticsAvailable' => $blocker_statistics['statisticsAvailable'],
            'blockerStatisticsError' => $blocker_statistics['statisticsError'],
            'statisticsAvailable' => $statistics_available,
            'processed'           => $statistics_available ? $processed : null,
            'total'               => $statistics_available ? $total : null,
            'progressPercent'     => !$statistics_available ? null : ($total > 0 ? min(100, round(($processed / $total) * 100, 1)) : ($complete ? 100 : 0)),
            'totalCandidates'     => $total_candidates,
            'scannedAttachments'  => (int) $state['scanned'],
            'registryRows'        => $copy_statistics_available ? max(0, (int) ($copy_summary['total'] ?? 0)) : null,
            'remainingToCopy'     => $copy_statistics_available ? max(0, (int) ($copy_summary['remainingToCopy'] ?? 0)) : null,
            'copied'              => $copy_statistics_available ? max(0, (int) ($copy_summary['copied'] ?? 0)) : null,
            'metadataPrepared'    => $metadata_statistics_available ? max(0, (int) ($metadata_summary['metadataReady'] ?? 0)) : null,
            'metadataRemaining'   => $metadata_statistics_available ? max(0, (int) ($metadata_summary['remainingToPrepare'] ?? 0)) : null,
            'databaseColumnsScanned' => $db_scan_processed,
            'databaseColumnsTotal'   => $db_scan_total,
            'databaseRowsScanned'    => max(0, (int) ($ref_state['scanned_rows'] ?? 0)),
            'databaseScanTable'      => sanitize_text_field((string) ($ref_state['current_table'] ?? '')),
            'databaseScanColumn'     => sanitize_text_field((string) ($ref_state['current_column'] ?? '')),
            'databaseScanPagination' => sanitize_key((string) ($ref_state['current_pagination'] ?? '')),
            'databaseScanCursorPrimary' => sanitize_text_field((string) ($ref_state['cursor_primary_value'] ?? '')),
            'databaseScanCursorOffset' => max(0, (int) ($ref_state['cursor_offset'] ?? 0)),
            'databaseScanQueryMs'    => max(0, (int) ($ref_state['last_query_ms'] ?? 0)),
            'databaseScanLastBatchRows' => max(0, (int) ($ref_state['last_batch_rows'] ?? 0)),
            'databaseScanLastBatchRefs' => max(0, (int) ($ref_state['last_batch_refs'] ?? 0)),
            'databaseReferencesIndexed' => $index_statistics_available ? max(0, (int) ($match_summary['indexedTotal'] ?? 0)) : null,
            'databaseReferencesMatched' => $planned_statistics_available ? max(0, (int) ($match_summary['plannedRefs'] ?? 0)) : null,
            'databaseReferencesUnmatched' => $index_statistics_available ? max(0, (int) ($match_summary['unmatchedIndexed'] ?? 0)) : null,
            'databaseReferencesIgnored' => $index_statistics_available ? max(0, (int) ($match_summary['unmatchedIgnored'] ?? 0)) : null,
            'databaseReferencesRelevantUnmatched' => $index_statistics_available ? max(0, (int) ($match_summary['unmatchedRelevant'] ?? 0)) : null,
            'databaseReferenceFailures' => $index_statistics_available ? max(0, (int) ($match_summary['failedIndexed'] ?? 0)) : null,
            'themeCssPhase'        => sanitize_key((string) ($theme_state['phase'] ?? '')),
            'themeCssFilesDiscovered' => max(0, (int) ($theme_state['discovered_files'] ?? 0)),
            'themeCssFilesScanned' => max(0, (int) ($theme_state['scanned_files'] ?? 0)),
            'themeCssFilesValidated' => max(0, (int) ($theme_state['validated_files'] ?? 0)),
            'themeCssFilesTotal'   => $theme_file_total,
            'themeCssFailedFiles'  => count($theme_state['failed_files']),
            'themeCssScanCursor'   => $theme_state['cursor_file_id'],
            'themeCssRetryCursor'  => $theme_state['retry_cursor_file_id'],
            'themeCssSourceOffset' => $theme_stream['source_offset'],
            'themeCssRefs'         => isset($theme_summary['statisticsAvailable']) && !$theme_summary['statisticsAvailable'] ? null : max(0, (int) ($theme_summary['total'] ?? 0)),
            'preDoValidated'       => (int) $state['pre_do_validated_items'],
            'preDoValidationFailed'=> (int) $state['pre_do_validation_failed'],
            'preDoGuardCompletedAt'=> (string) $state['pre_do_guard_completed_at'],
            'failed'               => $statistics_available ? max(
                (int) $state['failed'],
                max(0, (int) ($copy_summary['failed'] ?? 0)),
                max(0, (int) ($metadata_summary['metadataFailed'] ?? 0)),
                max(0, (int) ($match_summary['failedIndexed'] ?? 0)),
                max(0, (int) ($theme_summary['failed'] ?? 0))
            ) : null,
            'prepareStartedAt'     => $state['prepare_started_at'],
            'prepareCompletedAt'   => $state['prepare_completed_at'],
            'confirmationTokens'   => $this->get_media_replacement_confirmation_tokens_for_response(),
        );
        if (isset($phase['do'])) { $response['do'] = $phase['do']; }
        return $response;
    }

    public function run_media_library_replacement_prepare_chunk($args = array())
    {
        $args = is_array($args) ? $args : array();
        $session_check = $this->validate_media_replacement_session_token((string) ($args['session_token'] ?? $args['sessionToken'] ?? ''), 'prepare');
        if (empty($session_check['success'])) {
            return $session_check;
        }

        $chunk_lock = $this->acquire_media_replacement_prepare_chunk_lock();
        if ('' === $chunk_lock) {
            return array(
                'success' => false,
                'blocked' => true,
                'status'  => 'prepare_chunk_locked',
                'message' => __('Another Media Library replacement Prepare chunk is still running.', 'ultracache'),
            );
        }

        try {
            $reset = !empty($args['reset']);
            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            $active_step = $state['active_step'];
            $retry_step = false;
            if (!$reset && 'prepare_failed' === $active_step && !empty($state['prepare_failed_steps'])) {
                $active_step = array_key_first($state['prepare_failed_steps']);
                $retry_step = true;
                $state['active_step'] = $active_step;
                $state['run_status'] = 'running';
                $state['last_error'] = '';
                $this->update_media_replacement_workflow_state($state);
            }
            try {
                if ($reset || empty($active_step)) {
                    $active_step = 'registry_scan';
                    $step_result = $this->scan_media_library_replacement_eligible_items(array(
                        'reset'                => true,
                        'limit'                => absint($args['limit'] ?? 50),
                        'collision_policy'     => sanitize_key((string) ($args['collision_policy'] ?? $args['collisionPolicy'] ?? 'block')),
                    ));
                } elseif ('registry_scan' === $active_step) {
                    $step_result = $this->scan_media_library_replacement_eligible_items(array(
                        'limit'       => absint($args['limit'] ?? 50),
                    ));
                } elseif ('copy' === $active_step) {
                    $step_result = $this->copy_media_library_replacement_files(array(
                        'limit'       => absint($args['limit'] ?? 50),
                        'retry_failed' => $retry_step,
                    ));
                } elseif ('validate' === $active_step) {
                    // Resume the retired second validation pass. Publication and
                    // actual use already check the resource at their own IO.
                    $state['active_step'] = 'metadata_plan';
                    $state['status'] = 'planning_metadata';
                    $state['run_status'] = 'running';
                    $this->update_media_replacement_workflow_state($state);
                    $step_result = array('success' => true, 'hasMore' => true, 'message' => __('Continue metadata planning. Files are checked at publication and use.', 'ultracache'));
                } elseif ('metadata_plan' === $active_step) {
                    $step_result = $this->prepare_media_library_replacement_metadata_updates(array(
                        'limit'       => absint($args['limit'] ?? 50),
                        'retry_failed' => isset($state['prepare_failed_steps']['metadata_plan']),
                    ));
                } elseif ('database_scan' === $active_step) {
                    $step_result = $this->scan_media_library_replacement_database_references(array(
                        'limit'       => max(1000, absint($args['limit'] ?? 1000)),
                    ));
                } elseif ('database_match' === $active_step) {
                    $step_result = $this->match_media_library_replacement_database_references(array(
                        'limit'       => max(50, absint($args['limit'] ?? 250)),
                    ));
                } elseif ('database_preview' === $active_step) {
                    $step_result = $this->get_media_library_replacement_database_replacement_preview(array(
                        'limit'                   => 1,
                        'offset'                  => 0,
                        'issue_confirmation_token' => false,
                    ));
                } elseif ('theme_css_scan' === $active_step) {
                    $step_result = $this->scan_media_library_replacement_theme_css_references(array(
                        'limit'       => min(50, max(1, absint($args['limit'] ?? 20))),
                    ));
                } elseif ('theme_css_preview' === $active_step) {
                    $step_result = $this->get_media_library_replacement_theme_css_replacement_preview(array(
                        'limit'                   => 1,
                        'offset'                  => 0,
                        'issue_confirmation_token' => false,
                    ));
                } elseif ('pre_do_validate' === $active_step) {
                    // Resume older saved workflows without repeating retired approval work.
                    $state = $this->complete_media_replacement_prepare($state);
                    $step_result = array('success' => true, 'message' => $state['workflow_message'], 'hasMore' => false);
                } elseif (in_array($active_step, array('prepare_complete', 'kept_originals'), true)) {
                    $step_result = array('success' => true, 'message' => __('Prepare is already complete.', 'ultracache'), 'batchProcessed' => 0);
                } else {
                    $step_result = array(
                        'success' => false,
                        'blocked' => true,
                        'status'  => 'prepare_failed',
                        'message' => $state['last_error'] ?: __('Prepare is in an unsupported state. Restart Prepare.', 'ultracache'),
                    );
                }
            } catch (Throwable $error) {
                $step_result = array('success' => false, 'hasMore' => false, 'message' => $error->getMessage());
            }

            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            if (!empty($step_result['success']) && empty($step_result['hasMore'])) {
                unset($state['prepare_failed_steps'][$active_step]);
                $this->update_media_replacement_workflow_state($state);
            }
            $continuing_failure = false;
            $css_partial_continues = 'theme_css_scan' === $active_step && !empty($step_result['partial'])
                && !empty($step_result['hasMore']) && empty($step_result['retryRequired']);
            if ('theme_css_scan' === $active_step && (!empty($step_result['success']) || $css_partial_continues)) {
                $state['run_status'] = 'running';
                $state['last_error'] = $css_partial_continues ? (string) $step_result['message'] : '';
                $state['workflow_message'] = (string) $step_result['message'];
                $this->update_media_replacement_workflow_state($state);
            }
            if (empty($step_result['success']) && !$css_partial_continues) {
                $next_independent = $this->get_media_replacement_prepare_independent_next($active_step);
                if ('copy' === $active_step && !empty($step_result['hasMore'])) {
                    $next_independent = 'copy';
                }
                if (null !== $next_independent) {
                    $message = (string) ($step_result['message'] ?? __('Prepare failed.', 'ultracache'));
                    $state['prepare_failed_steps'][$active_step] = $message;
                    try {
                        $this->record_media_replacement_resource_failure('prepare-' . $active_step, 'prepare_phase_failed', array(),
                            array('code' => 'prepare_phase_failed', 'message' => $message));
                    } catch (Throwable $ignored) {
                        try { error_log('UltraCache Prepare ' . $active_step . ': ' . $message); }
                        catch (Throwable $ignored_log) { /* Reporting cannot stop independent work. */ }
                    }
                    if ('' !== $next_independent) {
                        $next_status = array('copy' => 'copying', 'metadata_plan' => 'planning_metadata', 'database_scan' => 'scanning_database', 'theme_css_scan' => 'scanning_theme');
                        $state['status'] = $next_status[$next_independent];
                        $state['run_status'] = 'running';
                        $state['active_step'] = $next_independent;
                        $state['workflow_stage'] = 'prepare';
                        $state['last_error'] = $message;
                        $state['workflow_message'] = $message;
                        $this->update_media_replacement_workflow_state($state);
                        $continuing_failure = true;
                    } else {
                        $this->finish_media_replacement_prepare_failures($state);
                    }
                } elseif ($this->media_replacement_workflow_exists($state)) {
                    $retry_required = !empty($step_result['retryRequired']);
                    $state['run_status'] = $retry_required ? 'paused' : 'failed';
                    if (!$retry_required) {
                        $state['status'] = 'failed';
                        $state['active_step'] = 'prepare_failed';
                    }
                    $state['last_error'] = sanitize_text_field((string) ($step_result['message'] ?? __('Prepare failed.', 'ultracache')));
                    $state['workflow_message'] = $state['last_error'];
                    $state['updated_at'] = current_time('mysql', true);
                    $this->update_media_replacement_workflow_state($state);
                }
            } elseif ('metadata_plan' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'scanning_database';
                $state['run_status'] = 'running';
                $state['active_step'] = 'database_scan';
                $state['workflow_message'] = __('Metadata plans are ready. Prepare is indexing database JPG/PNG references.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('database_scan' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'matching_database';
                $state['run_status'] = 'running';
                $state['active_step'] = 'database_match';
                $state['workflow_message'] = __('Database reference index is complete. Prepare is matching references to registry rows.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('database_match' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'planning_database';
                $state['run_status'] = 'running';
                $state['active_step'] = 'database_preview';
                $state['workflow_message'] = __('Database reference matching is complete. Prepare is finalizing the database preview.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('database_preview' === $active_step) {
                $state['status'] = 'scanning_theme';
                $state['run_status'] = 'running';
                $state['active_step'] = 'theme_css_scan';
                $state['workflow_message'] = __('Database preview is ready. Prepare is scanning theme CSS references.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('theme_css_scan' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'planning_theme';
                $state['run_status'] = 'running';
                $state['active_step'] = 'theme_css_preview';
                $state['workflow_message'] = __('Theme CSS scan is complete. Prepare is finalizing the Theme CSS preview.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('theme_css_preview' === $active_step) {
                if (!empty($state['prepare_failed_steps'])) {
                    $state = $this->finish_media_replacement_prepare_failures($state);
                } else {
                    $unresolved_blocker_groups = count($this->get_media_replacement_blocker_codes(true));
                    $blocker_summary = $this->get_media_replacement_optional_blocker_statistics();
                    if ($blocker_summary['statisticsAvailable']) {
                        $state['blocker_groups'] = $blocker_summary['groupCount'];
                        $state['blocker_items'] = $blocker_summary['affectedVariants'];
                    }
                    $state['unresolved_blocker_groups'] = $unresolved_blocker_groups;
                    $state['completed_at'] = '';
                    $state['prepare_completed_at'] = '';
                    $state['pre_do_validation_cursor_item_id'] = 0;
                    $state['pre_do_validated_items'] = 0;
                    $state['pre_do_validation_failed'] = 0;
                    $state['pre_do_guard_completed_at'] = '';
                    $state['pre_do_plan_fingerprint'] = '';
                    $state['workflow_stage'] = 'prepare';
                    $state['workflow_updated_at'] = current_time('mysql', true);
                    $state['last_error'] = '';

                    if ($unresolved_blocker_groups > 0) {
                        $state['status'] = 'decisions_required';
                        $state['run_status'] = 'paused';
                        $state['active_step'] = 'blocker_decisions';
                        $state['workflow_message'] = !$blocker_summary['statisticsAvailable']
                            ? __('Prepare completed discovery and planning with recorded blocker groups. Open Decide Blockers to finalize the plan.', 'ultracache')
                            : sprintf(
                            /* translators: 1: blocker groups, 2: affected attachments. */
                            __('Prepare completed discovery and planning with %1$d blocker group(s) affecting %2$d attachment(s). Open Decide Blockers to finalize the plan.', 'ultracache'),
                            $unresolved_blocker_groups,
                            max(0, (int) ($blocker_summary['affectedAttachments'] ?? 0))
                        );
                    } else {
                        $state = $this->complete_media_replacement_prepare($state);
                    }
                }
                $this->update_media_replacement_workflow_state($state);
            }

            // Work and its next phase are already saved. Display reads cannot
            // rewrite that completed chunk as failed or demand a new plan.
            try {
                $prepare = $this->get_media_library_replacement_prepare_status($state);
            } catch (Throwable $display_error) {
                $detail = $display_error->getMessage();
                $this->record_media_replacement_resource_failure('prepare-response-statistics', 'prepare_statistics_read_failed', array(),
                    array('code' => 'prepare_statistics_read_failed', 'message' => $detail));
                $prepare = $this->get_media_replacement_prepare_phase_status($state);
                $prepare['statisticsError'] = $detail;
            }
            $batch_processed = max(0, (int) ($step_result['batchScanned'] ?? 0))
                + max(0, (int) ($step_result['batchCopied'] ?? 0))
                + max(0, (int) ($step_result['batchValidated'] ?? 0))
                + max(0, (int) ($step_result['batchPrepared'] ?? 0))
                + max(0, (int) ($step_result['batchScannedRows'] ?? 0))
                + max(0, (int) ($step_result['batchColumnsDone'] ?? 0))
                + max(0, (int) ($step_result['batchProcessedRefs'] ?? 0))
                + max(0, (int) ($step_result['batchScannedFiles'] ?? 0))
                + max(0, (int) ($step_result['batchPreDoValidated'] ?? 0));
            return array_merge($prepare, array(
                'success'        => !empty($step_result['success']) && empty($prepare['prepareFailed']),
                'blocked'        => !empty($step_result['blocked']),
                'retryRequired'  => !$continuing_failure && (!empty($step_result['retryRequired']) || !empty($prepare['canRetryPrepare'])),
                'partial'        => $continuing_failure || !empty($step_result['partial']),
                'hasMore'        => ($continuing_failure || empty($step_result['retryRequired'])) && !empty($prepare['hasMore']),
                'message'        => !empty($prepare['prepareFailed']) ? $prepare['message'] : (string) ($step_result['message'] ?? $prepare['message']),
                'batchProcessed' => $batch_processed,
                'step'           => (array) $step_result,
                'confirmationTokens' => $this->get_media_replacement_confirmation_tokens_for_response(),
            ));
        } catch (Throwable $error) {
            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            if ($this->media_replacement_workflow_exists($state)) {
                $state['status'] = 'failed';
                $state['run_status'] = 'failed';
                $state['active_step'] = 'prepare_failed';
                $state['last_error'] = sanitize_text_field((string) $error->getMessage());
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            }
            return array(
                'success' => false,
                'status'  => 'prepare_failed',
                'message' => sanitize_text_field((string) $error->getMessage()),
                'prepare' => $this->get_media_library_replacement_prepare_status(),
            );
        } finally {
            $this->release_media_replacement_prepare_chunk_lock($chunk_lock);
        }
    }




    private function flush_all_after_media_library_replacement_do()
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ('' !== $state['do_flush_all_completed_at']) {
            return array(
                'success' => true,
                'message' => $state['do_flush_all_message'] ?: __('Flush All completed after Media Library replacement.', 'ultracache'),
            );
        }

        if (!class_exists('Ultra_Cache_Engine') || !method_exists('Ultra_Cache_Engine', 'get_instance')) {
            return array('success' => false, 'message' => __('Flush All could not start because the cache engine is unavailable.', 'ultracache'));
        }

        $engine = Ultra_Cache_Engine::get_instance();
        if (!$engine || !method_exists($engine, 'purge_all')) {
            return array('success' => false, 'message' => __('Flush All could not start because the cache engine is unavailable.', 'ultracache'));
        }

        $success = (bool) $engine->purge_all(array(
            'reason' => 'media_library_replacement',
            'source' => 'media_library_replacement',
        ));
        if (!$success) {
            return array('success' => false, 'message' => __('Flush All did not complete. Continue replacement to retry the clean-slate cache reset.', 'ultracache'));
        }

        $now = current_time('mysql', true);
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $state['do_flush_all_completed_at'] = $now;
        $state['do_flush_all_message'] = __('Flush All completed and cache state was reset from a clean slate.', 'ultracache');
        $state['updated_at'] = $now;
        $this->update_media_replacement_workflow_state($state);

        return array('success' => true, 'message' => $state['do_flush_all_message']);
    }

    public function recover_media_library_replacement_do($mode = 'continue')
    {
        $mode = sanitize_key((string) $mode);
        $mode = in_array($mode, array('continue', 'restart_database'), true) ? $mode : 'continue';

        if (!$this->ensure_media_replacement_tables()) {
            return array('success' => false, 'message' => __('Media Library replacement registry tables are not available.', 'ultracache'));
        }

        $session = $this->get_media_library_replacement_session_status();
        if (!empty($session['active'])) {
            return array_merge($this->get_media_library_replacement_workflow_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => __('Pause the active Media Library replacement dashboard session before recovery.', 'ultracache'),
            ));
        }

        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if (!$this->media_replacement_workflow_exists($state)) {
            return array_merge($this->get_media_library_replacement_workflow_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => __('There is no Media Library replacement workflow to recover.', 'ultracache'),
            ));
        }

        $failed = 'do_failed' === $state['active_step']
            || ('failed' === $state['run_status'] && 'do' === $state['workflow_stage']);
        if (!$failed) {
            return array_merge($this->get_media_library_replacement_workflow_status(), array(
                'success' => true,
                'message' => __('The Media Library replacement workflow is already resumable from its current state.', 'ultracache'),
                'nextStage' => $state['workflow_stage'],
            ));
        }

        $failed_step = sanitize_key((string) ($state['do_failed_step'] ?? ''));
        $database_before = $this->get_media_replacement_database_apply_summary();
        $database_failed_before = max(0, (int) ($database_before['failedRefs'] ?? 0));
        $database_recovery_steps = array('database_recovery_scan', 'database_recovery_match', 'database_recovery_preview');
        $can_restart_database = $database_failed_before > 0
            || 'database_apply' === $failed_step
            || in_array($failed_step, $database_recovery_steps, true);
        $can_continue = '' === $failed_step
            || in_array($failed_step, array('metadata_apply', 'database_apply', 'theme_css_apply'), true)
            || in_array($failed_step, $database_recovery_steps, true);

        if ('continue' === $mode && !$can_continue) {
            return array_merge($this->get_media_library_replacement_workflow_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => __('This failure occurred before a resumable Do phase. Restart the replacement plan to rebuild it.', 'ultracache'),
            ));
        }

        if ('restart_database' === $mode && !$can_restart_database) {
            return array_merge($this->get_media_library_replacement_workflow_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => __('Restart Database Replacement is available only when the database replacement phase stopped.', 'ultracache'),
            ));
        }

        $excluded = $this->exclude_media_replacement_internal_database_references();
        $now = current_time('mysql', true);

        if ('restart_database' === $mode) {
            if (!$this->reset_media_replacement_ref_index_registry()) {
                return array_merge($this->get_media_library_replacement_workflow_status(), array(
                    'success' => false,
                    'message' => __('The database replacement step could not be reset.', 'ultracache'),
                ));
            }

            unset(
                $state['confirmation_tokens']['database_apply'],
                $state['destructive_authorizations']['database_apply'],
                $state['confirmation_tokens']['theme_css_apply'],
                $state['destructive_authorizations']['theme_css_apply']
            );
            // Reset the actual scan cursor in the same saved recovery state.
            // Separate section writes were overwritten by this older local copy.
            $state['database_index_scan'] = array();
            $state['database_reference_specs'] = array();
            $state['status'] = 'scanning_database';
            $state['run_status'] = 'paused';
            $state['active_step'] = 'database_recovery_scan';
            $state['do_failed_step'] = '';
            $state['do_database_deferred_ref_ids'] = array();
            $state['do_metadata_deferred_attachment_ids'] = array();
            $state['do_theme_css_deferred_paths'] = array();
            $state['workflow_stage'] = 'do';
            $state['completed_at'] = '';
            $state['do_completed_at'] = '';
            $state['do_flush_all_completed_at'] = '';
            $state['do_flush_all_message'] = '';
            $state['last_error'] = '';
            $state['paused_at'] = $now;
            $state['workflow_message'] = __('Database replacement restart is ready. Completed metadata and database changes were preserved; Continue rebuilds only the unresolved database plan from the current database state.', 'ultracache');
            $state['workflow_updated_at'] = $now;
            $state['updated_at'] = $now;
            $this->update_media_replacement_workflow_state($state);

            return array_merge(array('do' => $this->get_media_library_replacement_do_status($state)), array(
                'success' => true,
                'recoveryMode' => 'restart_database',
                'nextStage' => 'do',
                'excludedInternalRefs' => $excluded,
                'message' => $state['workflow_message'],
            ));
        }

        $recovery_errors = array();
        $retried_metadata = 0;
        try { $retried_metadata = $this->retry_media_replacement_failed_metadata_updates(); }
        catch (Throwable $error) {
            // The failed metadata rows remain failed. Other selected resources can still retry.
            $recovery_errors[] = $error->getMessage();
        }
        $retried_database = $this->retry_media_replacement_failed_database_references($recovery_errors);
        $retried_theme_css = $this->retry_media_replacement_failed_theme_css_references($recovery_errors);
        $metadata_failed = $retried_metadata;
        $database_failed = $retried_database;
        $theme_failed = $retried_theme_css;

        if ($metadata_failed > 0 || 'metadata_apply' === $failed_step) {
            $next_step = 'metadata_apply';
            $next_status = 'applying_metadata';
            $workflow_message = __('Replacement recovery is ready. Continue retries only unresolved attachment metadata rows and preserves completed changes.', 'ultracache');
        } elseif ($database_failed > 0 || 'database_apply' === $failed_step) {
            $next_step = 'database_apply';
            $next_status = 'applying_database';
            $workflow_message = __('Replacement recovery is ready. Continue retries only unresolved database rows and preserves completed changes.', 'ultracache');
        } elseif (in_array($failed_step, $database_recovery_steps, true)) {
            $next_step = $failed_step;
            $next_status = 'scanning_database';
            $workflow_message = __('Database replacement restart recovery is ready. Continue resumes the saved database rebuild phase.', 'ultracache');
        } else {
            $next_step = 'theme_css_apply';
            $next_status = 'applying_theme';
            $workflow_message = $theme_failed > 0 || 'theme_css_apply' === $failed_step
                ? __('Replacement recovery is ready. Continue retries only unresolved Theme CSS rows and preserves completed changes.', 'ultracache')
                : __('Replacement recovery is ready. Continue resumes completion and retries Flush All when required.', 'ultracache');
        }

        if ($recovery_errors) {
            $workflow_message .= ' ' . implode(' | ', array_unique($recovery_errors));
        }

        unset(
            $state['confirmation_tokens']['database_apply'],
            $state['destructive_authorizations']['database_apply'],
            $state['confirmation_tokens']['theme_css_apply'],
            $state['destructive_authorizations']['theme_css_apply']
        );
        $state['status'] = $next_status;
        $state['run_status'] = 'paused';
        $state['active_step'] = $next_step;
        $state['do_failed_step'] = '';
        $state['do_database_deferred_ref_ids'] = array();
        $state['do_metadata_deferred_attachment_ids'] = array();
        $state['do_theme_css_deferred_paths'] = array();
        $state['workflow_stage'] = 'do';
        $state['completed_at'] = '';
        $state['do_completed_at'] = '';
        $state['do_flush_all_completed_at'] = '';
        $state['do_flush_all_message'] = '';
        $state['last_error'] = '';
        $state['paused_at'] = $now;
        $state['workflow_message'] = $workflow_message;
        $state['workflow_updated_at'] = $now;
        $state['updated_at'] = $now;
        $this->update_media_replacement_workflow_state($state);

        return array_merge(array('do' => $this->get_media_library_replacement_do_status($state)), array(
            'success' => true,
            'recoveryMode' => 'continue',
            'warning' => !empty($recovery_errors),
            'recoveryErrors' => $recovery_errors,
            'nextStage' => 'do',
            'excludedInternalRefs' => $excluded,
            'retriedMetadataRows' => $retried_metadata,
            'retriedDatabaseRefs' => $retried_database,
            'retriedThemeCssRefs' => $retried_theme_css,
            'message' => $state['workflow_message'],
        ));
    }


    private function media_replacement_verify_can_start(array $state)
    {
        return 'do_complete' === $state['active_step']
            && 'completed' === $state['run_status'] && '' !== $state['do_completed_at'];
    }

    public function get_media_library_replacement_do_status($state = null)
    {
        $state = $this->normalize_media_replacement_workflow_state(is_array($state) ? $state : $this->get_media_replacement_workflow_state());
        $metadata = $this->get_media_replacement_metadata_apply_summary();
        $metadata_known = empty($metadata['readError']) && empty($state['do_metadata_deferred_attachment_ids']);
        $database = $this->get_media_replacement_database_apply_summary();
        $theme = $this->get_media_replacement_theme_css_summary();
        $database_known = !isset($database['statisticsAvailable']) || $database['statisticsAvailable'];
        // The stored counters cannot describe successful value writes whose
        // progress rows failed. Keep their actual failure count visible instead
        // of presenting those unrecorded changes as zero work or a percentage.
        $database_known = $database_known && empty($state['do_database_deferred_ref_ids']);
        $theme_known = (!isset($theme['statisticsAvailable']) || $theme['statisticsAvailable'])
            && empty($state['do_theme_css_deferred_paths']) && empty($state['do_theme_css_pending_commits']);
        $statistics_known = $metadata_known && $database_known && $theme_known;

        $metadata_total = max(0, (int) ($metadata['metadataApplyTotal'] ?? 0));
        $metadata_updated = max(0, (int) ($metadata['metadataUpdated'] ?? 0));
        $metadata_failed = max(0, (int) ($metadata['metadataFailed'] ?? 0)) + max(0, (int) ($metadata['failed'] ?? 0));
        $database_total = max(0, (int) ($database['totalRefs'] ?? 0));
        $database_pending = max(0, (int) ($database['pendingRefs'] ?? 0));
        $database_failed = max(0, (int) ($database['failedRefs'] ?? 0));
        $database_excluded = max(0, (int) ($database['excludedRefs'] ?? 0));
        $theme_total = max(0, (int) ($theme['total'] ?? 0));
        $theme_pending = max(0, (int) ($theme['pending'] ?? 0));
        $theme_failed = max(0, (int) ($theme['failed'] ?? 0));

        $total = $metadata_total + $database_total + $theme_total;
        $processed = min($metadata_total, $metadata_updated + $metadata_failed)
            + min($database_total, max(0, $database_total - $database_pending))
            + min($theme_total, max(0, $theme_total - $theme_pending));
        // Do completion is a durable milestone. Verify changes active_step/run_status,
        // but must not make a completed Do workflow appear incomplete again.
        $complete = '' !== $state['do_completed_at'] && 'do_failed' !== $state['active_step'];
        $failed = 'do_failed' === $state['active_step']
            || ('failed' === $state['run_status'] && 'do' === $state['workflow_stage']);
        $failed_step = sanitize_key((string) ($state['do_failed_step'] ?? ''));
        if ($failed && '' === $failed_step) {
            if ($metadata_failed > 0) {
                $failed_step = 'metadata_apply';
            } elseif ($database_failed > 0) {
                $failed_step = 'database_apply';
            } elseif ($theme_failed > 0) {
                $failed_step = 'theme_css_apply';
            }
        }
        $database_failure_steps = array('database_apply', 'database_recovery_scan', 'database_recovery_match', 'database_recovery_preview');
        $can_continue = $failed && ('' === $failed_step || in_array($failed_step, array('metadata_apply', 'theme_css_apply'), true) || in_array($failed_step, $database_failure_steps, true));
        $can_restart_database = $failed && ($database_failed > 0 || in_array($failed_step, $database_failure_steps, true));
        $active_do = in_array($state['active_step'], array('metadata_apply', 'database_recovery_scan', 'database_recovery_match', 'database_recovery_preview', 'database_apply', 'theme_css_apply'), true);
        if ('prepare_complete' === $state['active_step']) {
            // Describe this actual snapshot. The Do runner checks storage when
            // starting work; displaying readiness needs no second state read.
            $blockers = $this->get_media_replacement_pre_do_state_blockers($state);
            $pre_do_guard = array('success' => true, 'allowed' => empty($blockers), 'blocked' => !empty($blockers),
                'status' => empty($blockers) ? 'pre_do_ready' : 'pre_do_blocked',
                'message' => empty($blockers) ? __('The prepared replacement is ready. Do processes each selected resource.', 'ultracache') : implode(' ', array_column($blockers, 'message')),
                'blockers' => $blockers);
        } elseif ($active_do || $complete) {
            $pre_do_guard = array(
                'success'     => true,
                'allowed'     => true,
                'blocked'     => false,
                'status'      => 'prepare_complete',
                'message'     => __('Prepare completed. Do checks each selected resource when it is used.', 'ultracache'),
                'completedAt' => $state['prepare_completed_at'],
                'blockers'    => array(),
            );
        } else {
            $pre_do_guard = array('allowed' => false, 'blocked' => true, 'blockers' => array());
        }
        $can_start = 'prepare_complete' === $state['active_step']
            && 'completed' === $state['run_status']
            && !empty($pre_do_guard['allowed']);
        $has_more = !$complete
            && !$failed
            && ($can_start || $active_do);

        $message = __('Do has not started.', 'ultracache');
        if ($failed) {
            $message = $state['last_error'] ?: __('Do failed.', 'ultracache');
        } elseif ($complete) {
            $message = $state['workflow_message'] ?: __('Media Library replacement and Flush All completed. Run Verify before deleting original JPG/PNG files.', 'ultracache');
        } elseif ('metadata_apply' === $state['active_step']) {
            $message = __('Do is switching attachment metadata in resumable chunks.', 'ultracache');
        } elseif ('database_recovery_scan' === $state['active_step']) {
            $message = __('Database replacement restart is scanning the current database for unresolved JPG/PNG references.', 'ultracache');
        } elseif ('database_recovery_match' === $state['active_step']) {
            $message = __('Database replacement restart is matching the rebuilt reference index to the existing replacement registry.', 'ultracache');
        } elseif ('database_recovery_preview' === $state['active_step']) {
            $message = __('Database replacement restart is finalizing the rebuilt unresolved replacement plan.', 'ultracache');
        } elseif ('database_apply' === $state['active_step']) {
            $message = __('Do is applying matched database replacements in resumable chunks.', 'ultracache');
        } elseif ('theme_css_apply' === $state['active_step']) {
            $message = __('Do is applying matched Theme CSS replacements in resumable chunks.', 'ultracache');
        } elseif ($can_start) {
            $message = __('The prepared replacement is ready to start.', 'ultracache');
        } elseif (empty($pre_do_guard['allowed'])) {
            $message = (string) ($pre_do_guard['message'] ?? __('Complete Prepare before running Do.', 'ultracache'));
        }

        $response = array(
            'success'            => true,
            'status'             => $state['status'],
            'runStatus'          => $state['run_status'],
            'activeStep'         => $state['active_step'],
            'workflowStage'      => $state['workflow_stage'],
            'message'            => $message,
            'hasMore'            => $has_more,
            'doReady'            => $can_start || $active_do,
            'doComplete'         => $complete,
            'doFailed'           => $failed,
            'processed'          => $statistics_known ? $processed : null,
            'total'              => $statistics_known ? $total : null,
            'progressPercent'    => $statistics_known ? ($total > 0 ? min(100, round(($processed / $total) * 100, 1)) : ($complete ? 100 : 0)) : null,
            'statisticsAvailable' => $statistics_known,
            'metadataStatisticsAvailable' => $metadata_known,
            'databaseStatisticsAvailable' => $database_known,
            'themeCssStatisticsAvailable' => $theme_known,
            'metadataTotal'      => $metadata_known ? $metadata_total : null,
            'metadataUpdated'    => $metadata_known ? $metadata_updated : null,
            'metadataFailed'     => $metadata_known ? $metadata_failed : null,
            'metadataPendingReconciliation' => count($state['do_metadata_deferred_attachment_ids']),
            'themeCssPendingReconciliation' => count($state['do_theme_css_pending_commits']),
            'databaseTotal'      => $database_known ? ($database_total) : null,
            'databasePending'    => $database_known ? ($database_pending) : null,
            'databaseReplaced'   => $database_known ? (max(0, (int) ($database['replacedRefs'] ?? 0))) : null,
            'databaseNotNeeded'  => $database_known ? max(0, (int) ($database['notNeededRefs'] ?? 0)) : null,
            'databaseFailed'     => $database_known ? ($database_failed) : null,
            'databaseRegistrySyncFailedRefs' => count($state['do_database_deferred_ref_ids']),
            'databaseExcluded'   => $database_known ? ($database_excluded) : null,
            'failedStep'         => $failed_step,
            'canContinue'        => $can_continue,
            'canRestartDatabase' => $can_restart_database,
            'flushAllCompleted'  => '' !== $state['do_flush_all_completed_at'],
            'flushAllCompletedAt'=> $state['do_flush_all_completed_at'],
            'flushAllMessage'    => $state['do_flush_all_message'],
            'themeCssTotal'      => $theme_known ? ($theme_total) : null,
            'themeCssPending'    => $theme_known ? ($theme_pending) : null,
            'themeCssApplied'    => $theme_known ? (max(0, (int) ($theme['applied'] ?? 0))) : null,
            'themeCssFailed'     => $theme_known ? ($theme_failed) : null,
            'doStartedAt'        => $state['do_started_at'],
            'doCompletedAt'      => $state['do_completed_at'],
            'preDoGuard'         => $pre_do_guard,
        );
        if ($this->media_replacement_verify_can_start($state)) {
            // Report the actual next phase from the same completed action state.
            // Displaying its availability must not require a second status read.
            $response['verify'] = array(
                'verifyReady' => true, 'verifyComplete' => false, 'verifyFailed' => false,
                'status' => $state['status'], 'runStatus' => $state['run_status'],
                'activeStep' => $state['active_step'], 'hasMore' => true,
                'statisticsAvailable' => false, 'processed' => null, 'total' => null,
                'message' => __('Do is complete. Verify is ready to start.', 'ultracache'),
            );
        }
        return $response;
    }

    private function fail_media_library_replacement_do($message)
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($this->media_replacement_workflow_exists($state)) {
            if ('do_failed' !== $state['active_step'] && '' === $state['do_failed_step']) {
                $state['do_failed_step'] = sanitize_key((string) $state['active_step']);
            }
            $state['status'] = 'failed';
            $state['run_status'] = 'failed';
            $state['active_step'] = 'do_failed';
            $state['workflow_stage'] = 'do';
            $state['last_error'] = sanitize_text_field((string) $message);
            $state['workflow_message'] = $state['last_error'];
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_workflow_state($state);
        }
        return array_merge($this->get_media_library_replacement_do_status($state), array(
            'success' => false,
            'blocked' => true,
            'message' => sanitize_text_field((string) $message),
        ));
    }

    private function pause_media_library_replacement_do_for_retry($message)
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($this->media_replacement_workflow_exists($state)) {
            $state['run_status'] = 'paused';
            $state['paused_at'] = current_time('mysql', true);
            $state['last_error'] = sanitize_text_field((string) $message);
            $state['workflow_stage'] = 'do';
            $state['workflow_message'] = $state['last_error'];
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_workflow_state($state);
        }
        return array_merge($this->get_media_library_replacement_do_status($state), array(
            'success'       => false,
            'blocked'       => true,
            'retryRequired' => true,
            'message'       => sanitize_text_field((string) $message),
        ));
    }

    public function run_media_library_replacement_do_chunk($args = array())
    {
        $args = is_array($args) ? $args : array();
        $session_token = $this->normalize_media_replacement_manual_session_token((string) ($args['session_token'] ?? $args['sessionToken'] ?? ''));
        $session = $this->validate_media_replacement_session_token($session_token, 'do');
        if (empty($session['success'])) {
            return $session;
        }

        $chunk_lock = $this->acquire_media_replacement_do_chunk_lock();
        if ('' === $chunk_lock) {
            return array(
                'success' => false,
                'blocked' => true,
                'status'  => 'do_chunk_locked',
                'message' => __('Another Media Library replacement Do chunk is still running. Retry after it finishes.', 'ultracache'),
            );
        }

        try {
            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());

            if ('do_complete' === $state['active_step'] && 'completed' === $state['run_status']) {
                return array_merge($this->get_media_library_replacement_do_status($state), array(
                    'success'        => true,
                    'message'        => __('Do is already complete.', 'ultracache'),
                    'batchProcessed' => 0,
                ));
            }
            if ('do_failed' === $state['active_step']) {
                return $this->fail_media_library_replacement_do($state['last_error'] ?: __('Do failed. Use the recovery controls or restart the replacement plan.', 'ultracache'));
            }

            if ('prepare_complete' === $state['active_step']) {
                $guard = $this->get_media_library_replacement_pre_do_guard();
                if (empty($guard['allowed'])) {
                    return $this->fail_media_library_replacement_do((string) ($guard['message'] ?? __('Complete Prepare before running Do.', 'ultracache')));
                }
                list($target_format, $fallback_format) = $this->get_media_replacement_current_output_policy();
                if ($target_format !== $state['target_format'] || $fallback_format !== $state['fallback_format']) {
                    return $this->fail_media_library_replacement_do(__('The Media Library replacement policy changed after Prepare. Restart Prepare before running Do.', 'ultracache'));
                }

                $now = current_time('mysql', true);
                $state['status'] = 'applying_metadata';
                $state['run_status'] = 'running';
                $state['active_step'] = 'metadata_apply';
                $state['workflow_stage'] = 'do';
                $state['do_started_at'] = $now;
                $state['do_completed_at'] = '';
                $state['do_failed_step'] = '';
                $state['do_database_deferred_ref_ids'] = array();
                $state['do_metadata_deferred_attachment_ids'] = array();
                $state['do_theme_css_deferred_paths'] = array();
                $state['completed_at'] = '';
                $state['heartbeat_at'] = $now;
                $state['paused_at'] = '';
                $state['last_error'] = '';
                $state['workflow_message'] = __('Do started. Attachment metadata is being switched in resumable chunks.', 'ultracache');
                $state['workflow_updated_at'] = $now;
                $state['updated_at'] = $now;
                $state = $this->update_media_replacement_workflow_state($state);
            } elseif (!in_array($state['active_step'], array('metadata_apply', 'database_recovery_scan', 'database_recovery_match', 'database_recovery_preview', 'database_apply', 'theme_css_apply'), true)) {
                return $this->fail_media_library_replacement_do(__('Do is in an unsupported state. Restart Prepare to build a clean replacement plan.', 'ultracache'));
            } else {
                $state['run_status'] = 'running';
                $state['workflow_stage'] = 'do';
                $state['heartbeat_at'] = current_time('mysql', true);
                $state['paused_at'] = '';
                $state['updated_at'] = current_time('mysql', true);
                $state = $this->update_media_replacement_workflow_state($state);
            }

            $active_step = $state['active_step'];
            $limit = max(1, min(250, absint($args['limit'] ?? 50)));
            $step_result = array('success' => true, 'hasMore' => false, 'message' => '');

            if ('metadata_apply' === $active_step) {
                $step_result = $this->apply_media_library_replacement_metadata_updates(array(
                    'limit'       => $limit,
                    'deferred_attachment_ids' => $state['do_metadata_deferred_attachment_ids'],
                ));
                if (isset($step_result['deferredAttachmentIds'])) {
                    $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
                    $state['do_metadata_deferred_attachment_ids'] = $step_result['deferredAttachmentIds'];
                    $this->update_media_replacement_workflow_state($state);
                }
            } elseif ('database_recovery_scan' === $active_step) {
                $step_result = $this->scan_media_library_replacement_database_references(array(
                    'limit'       => max(50, $limit),
                ));
            } elseif ('database_recovery_match' === $active_step) {
                $step_result = $this->match_media_library_replacement_database_references(array(
                    'limit'       => max(50, $limit),
                ));
            } elseif ('database_recovery_preview' === $active_step) {
                $step_result = $this->get_media_library_replacement_database_replacement_preview(array(
                    'limit'                   => 1,
                    'offset'                  => 0,
                    'issue_confirmation_token' => false,
                ));
            } elseif ('database_apply' === $active_step) {
                $database_args = $this->get_media_replacement_do_destructive_action_args('database_apply', array('limit' => $limit, 'deferred_ref_ids' => $state['do_database_deferred_ref_ids']));
                $step_result = $this->apply_media_library_replacement_database_replacements($database_args);
                if (isset($step_result['deferredRefIds'])) {
                    $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
                    $state['do_database_deferred_ref_ids'] = $step_result['deferredRefIds'];
                    $this->update_media_replacement_workflow_state($state);
                }
            } elseif ('theme_css_apply' === $active_step) {
                $theme_css_args = $this->get_media_replacement_do_destructive_action_args('theme_css_apply', array('limit' => min(100, $limit)));
                $step_result = $this->apply_media_library_replacement_theme_css_replacements($theme_css_args);
            }

            if (empty($step_result['success'])) {
                $message = (string) ($step_result['failures'][0]['message'] ?? $step_result['message'] ?? __('Do chunk failed.', 'ultracache'));
                if (!empty($step_result['retryRequired'])
                    || $this->is_media_replacement_confirmation_retry_status((string) ($step_result['status'] ?? ''))) {
                    $paused = $this->pause_media_library_replacement_do_for_retry($message);
                    if (isset($step_result['httpStatus'])) { $paused['httpStatus'] = $step_result['httpStatus']; }
                    if (isset($step_result['failures'])) { $paused['failures'] = $step_result['failures']; }
                    return $paused;
                }
                // The failed row is recorded by its worker. Finish independent
                // pending rows/phases, then report the attempt as incomplete.
                $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
                if ('' === $state['last_error']) {
                    $state['last_error'] = $message;
                    $state['do_failed_step'] = $active_step;
                    $this->update_media_replacement_workflow_state($state);
                }
            }

            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            if ('database_recovery_scan' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'matching_database';
                $state['active_step'] = 'database_recovery_match';
                $state['workflow_message'] = __('The rebuilt database reference index is complete. Recovery is matching unresolved references.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('database_recovery_match' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'planning_database';
                $state['active_step'] = 'database_recovery_preview';
                $state['workflow_message'] = __('Unresolved database reference matching is complete. Recovery is finalizing the replacement plan.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('database_recovery_preview' === $active_step) {
                $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
                $state['status'] = 'applying_database';
                $state['active_step'] = 'database_apply';
                $state['workflow_message'] = __('The unresolved database replacement plan was rebuilt. Do is applying its remaining content references.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('metadata_apply' === $active_step && empty($step_result['hasMore'])) {
                $state['status'] = 'applying_database';
                $state['active_step'] = 'database_apply';
                $state['workflow_message'] = __('Attachment metadata processing finished. Do is applying independent database replacements.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('database_apply' === $active_step && empty($step_result['hasMore'])) {
                $this->clear_media_replacement_destructive_authorization('database_apply');
                $state['status'] = 'applying_theme';
                $state['active_step'] = 'theme_css_apply';
                $state['workflow_message'] = __('Database processing finished. Do is applying independent Theme CSS replacements.', 'ultracache');
                $state['workflow_updated_at'] = current_time('mysql', true);
                $state['updated_at'] = current_time('mysql', true);
                $this->update_media_replacement_workflow_state($state);
            } elseif ('theme_css_apply' === $active_step && empty($step_result['hasMore'])) {
                $this->clear_media_replacement_destructive_authorization('theme_css_apply');
                $flush_all = $this->flush_all_after_media_library_replacement_do();
                if (empty($flush_all['success'])) {
                    return $this->fail_media_library_replacement_do(
                        isset($flush_all['message']) ? (string) $flush_all['message'] : __('Flush All failed after Media Library replacement.', 'ultracache')
                    );
                }

                $now = current_time('mysql', true);
                $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
                if ('' !== $state['last_error']) {
                    return $this->fail_media_library_replacement_do($state['last_error']);
                }
                $database_summary = $this->get_media_replacement_database_apply_summary();
                $state['status'] = 'completed';
                $state['run_status'] = 'completed';
                $state['active_step'] = 'do_complete';
                $state['workflow_stage'] = 'verify';
                $state['do_completed_at'] = $now;
                $state['do_failed_step'] = '';
                $state['completed_at'] = $now;
                $state['heartbeat_at'] = $now;
                $state['last_error'] = '';
                $metadata_summary = $this->get_media_replacement_metadata_apply_summary();
                $state['workflow_message'] = !empty($metadata_summary['readError'])
                    ? __('Media Library replacement work and Flush All completed. Attachment counters are unavailable; see Error History. Run Verify before deleting originals.', 'ultracache')
                    : sprintf(
                    /* translators: 1: attachment metadata rows, 2: site-content database references, 3: excluded internal references. */
                    __('Media Library replacement completed: %1$d attachment metadata records and %2$d site-content references updated; %3$d UltraCache internal references excluded. Flush All completed. Run Verify before deleting original JPG/PNG files.', 'ultracache'),
                    max(0, (int) ($metadata_summary['metadataUpdated'] ?? 0)),
                    max(0, (int) ($database_summary['replacedRefs'] ?? 0)),
                    max(0, (int) ($database_summary['excludedRefs'] ?? 0))
                );
                $state['workflow_updated_at'] = $now;
                $state['updated_at'] = $now;
                $this->update_media_replacement_workflow_state($state);
            }

            $do = $this->get_media_library_replacement_do_status($state);
            $batch_processed = max(0, (int) ($step_result['batchUpdated'] ?? 0))
                + max(0, (int) ($step_result['batchFailed'] ?? 0))
                + max(0, (int) ($step_result['batchScannedRows'] ?? 0))
                + max(0, (int) ($step_result['batchProcessedRefs'] ?? 0))
                + max(0, (int) ($step_result['batchProcessedThemeCssRefs'] ?? 0));
            return array_merge($do, array(
                'success'        => !empty($step_result['success']),
                'partial'        => empty($step_result['success']),
                'failures'       => (array) ($step_result['failures'] ?? array()),
                'message'        => (string) ($step_result['message'] ?? $do['message']),
                'batchProcessed' => $batch_processed,
                'step'           => (array) $step_result,
            ));
        } catch (Throwable $error) {
            return $this->pause_media_library_replacement_do_for_retry(sanitize_text_field((string) $error->getMessage()));
        } finally {
            $this->release_media_replacement_do_chunk_lock($chunk_lock);
        }
    }


    private function get_media_replacement_verify_item_rows($after_item_id = 0, $limit = 50)
    {
        global $wpdb;

        $items_table = $this->get_media_replacement_items_table_name();
        $after_item_id = max(0, absint($after_item_id));
        $limit = max(1, min(250, absint($limit)));
        if ('' === $items_table || !($wpdb instanceof wpdb)) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, attachment_id, item_scope, size_name, target_format, generated_file_path, new_relative_path, new_file_path, new_mime, new_metadata_json, status FROM %i WHERE status IN (%s, %s) AND id > %d ORDER BY id ASC LIMIT %d',
                $items_table,
                'metadata_updated',
                'refs_scanned',
                $after_item_id,
                $limit
            ),
            ARRAY_A
        );

        return $this->require_media_replacement_work_rows($rows, 'verify-items');
    }

    private function verify_media_replacement_metadata_row(array $row)
    {
        $attachment_id = absint($row['attachment_id'] ?? 0);
        $item_scope = sanitize_key((string) ($row['item_scope'] ?? 'main'));
        $size_name = substr(sanitize_key((string) ($row['size_name'] ?? '')), 0, 64);
        $new_relative = ltrim(str_replace('\\', '/', (string) ($row['new_relative_path'] ?? '')), '/');
        $new_mime = sanitize_mime_type((string) ($row['new_mime'] ?? ''));
        if ($attachment_id <= 0 || '' === $new_relative || '' === $new_mime) {
            return array('verified' => false, 'message' => __('The prepared attachment metadata verification plan is incomplete.', 'ultracache'));
        }

        if ('intermediate' === $item_scope) {
            if ('' === $size_name) {
                return array('verified' => false, 'message' => __('The intermediate attachment metadata size name is missing.', 'ultracache'));
            }
            $verified = $this->verify_media_replacement_intermediate_metadata_switch($attachment_id, $size_name, $new_relative, $new_mime);
        } else {
            $verified = $this->verify_media_replacement_attachment_metadata_switch($attachment_id, $new_relative, $new_mime);
        }

        return $verified
            ? array('verified' => true, 'message' => '')
            : array('verified' => false, 'message' => __('Attachment metadata no longer matches the prepared replacement state.', 'ultracache'));
    }

    public function get_media_library_replacement_verify_status()
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $mapping = $this->get_media_replacement_preview_summary();
        $database = $this->get_media_replacement_database_verify_summary();
        $theme = $this->get_media_replacement_theme_css_summary();
        $items_known = empty($mapping['readError']);
        $database_known = !isset($database['statisticsAvailable']) || $database['statisticsAvailable'];
        $theme_known = !isset($theme['statisticsAvailable']) || $theme['statisticsAvailable'];
        $statistics_known = $items_known && $database_known && $theme_known;
        $cleanup = array(
            'cleanupReady'      => !empty($state['verify_cleanup_ready']),
            'candidateItems'    => (int) $state['verify_cleanup_candidates'],
            'blockedItems'      => (int) $state['verify_cleanup_blocked_items'],
            'potentialFreeBytes'=> (int) $state['verify_cleanup_potential_free_bytes'],
        );

        $item_total = max(0, (int) ($mapping['metadata_updated'] ?? 0) + (int) ($mapping['refs_scanned'] ?? 0) + (int) ($mapping['cleanup_deleting'] ?? 0));
        $db_total = max(0, (int) ($database['totalRefs'] ?? 0));
        $db_verified = max(0, (int) $state['verify_database_checked'] - (int) $state['verify_database_failed'] - (int) $state['verify_database_not_needed']);
        $db_failed = (int) $state['verify_database_failed'];
        $theme_total = max(0, (int) ($theme['total'] ?? 0));
        $theme_verified = max(0, (int) ($theme['verified'] ?? 0));
        $theme_failed = max(0, (int) ($theme['verifyFailed'] ?? 0)) + max(0, (int) ($theme['failed'] ?? 0)) + max(0, (int) ($theme['pending'] ?? 0)) + max(0, (int) ($theme['applied'] ?? 0));
        $cleanup_ready = !empty($cleanup['cleanupReady']);
        $cleanup_blockers = (array) $state['verify_cleanup_blockers'];

        $complete = 'verify_complete' === $state['active_step']
            && 'completed' === $state['run_status']
            && '' !== $state['verify_completed_at']
            && '' !== $state['workflow_verified_at'];
        if ($complete && $items_known) {
            $cleanup['candidateItems'] = $item_total;
            $cleanup['blockedItems'] = max(0, (int) ($mapping['total'] ?? 0) - $item_total);
        }
        $failed = 'verify_failed' === $state['active_step']
            || ('failed' === $state['run_status'] && 'verify' === $state['workflow_stage']);
        $active = in_array($state['active_step'], array('destination_verify', 'metadata_verify', 'database_verify', 'theme_css_verify', 'cleanup_preview'), true);
        $can_start = $this->media_replacement_verify_can_start($state);
        $has_more = !$complete && ($can_start || $active || $failed);

        $total = ($item_total * 2) + $db_total + $theme_total + 1;
        $processed = min($item_total, (int) $state['verify_destination_checked'])
            + min($item_total, (int) $state['verify_metadata_checked'])
            + min($db_total, (int) $state['verify_database_checked'])
            + min($theme_total, $theme_verified + max(0, (int) ($theme['verifyFailed'] ?? 0)))
            + ($complete || 'cleanup_preview' === $state['active_step'] ? 1 : 0);

        $message = __('Verify has not started.', 'ultracache');
        if ($failed) {
            $message = $state['last_error'] ?: __('Verify found blockers.', 'ultracache');
        } elseif ($complete) {
            $message = __('Verify is complete. Metadata, destination files, database references, and Theme CSS are consistent.', 'ultracache');
        } elseif ('destination_verify' === $state['active_step']) {
            $message = __('Verify is checking every destination replacement file.', 'ultracache');
        } elseif ('metadata_verify' === $state['active_step']) {
            $message = __('Verify is checking attachment metadata in resumable chunks.', 'ultracache');
        } elseif ('database_verify' === $state['active_step']) {
            $message = __('Verify is checking applied database replacements in resumable chunks.', 'ultracache');
        } elseif ('theme_css_verify' === $state['active_step']) {
            $message = __('Verify is checking applied Theme CSS replacements in resumable chunks.', 'ultracache');
        } elseif ('cleanup_preview' === $state['active_step']) {
            $message = __('Verify is finishing the completed resource checks.', 'ultracache');
        } elseif ($can_start) {
            $message = __('Do is complete. Verify is ready to start.', 'ultracache');
        }

        $response = array(
            'success'                 => true,
            'status'                  => $state['status'],
            'runStatus'               => $state['run_status'],
            'activeStep'              => $state['active_step'],
            'workflowStage'           => $state['workflow_stage'],
            'workflowVerifyCompleted' => '' !== $state['workflow_verified_at'],
            'message'                 => $message,
            'hasMore'                 => $has_more,
            'verifyReady'             => $can_start || $active || $failed,
            'verifyComplete'          => $complete,
            'verifyFailed'            => $failed,
            'statisticsAvailable'     => $statistics_known,
            'processed'               => $statistics_known ? $processed : null,
            'total'                   => $statistics_known ? $total : null,
            'progressPercent'         => $statistics_known ? ($total > 0 ? min(100, round(($processed / $total) * 100, 1)) : ($complete ? 100 : 0)) : null,
            'destinationTotal'        => $items_known ? $item_total : null,
            'destinationChecked'      => (int) $state['verify_destination_checked'],
            'destinationFailed'       => (int) $state['verify_destination_failed'],
            'metadataTotal'           => $items_known ? $item_total : null,
            'metadataChecked'         => (int) $state['verify_metadata_checked'],
            'metadataFailed'          => (int) $state['verify_metadata_failed'],
            'databaseTotal'           => $database_known ? $db_total : null,
            'databaseVerified'        => $database_known ? $db_verified : null,
            'databaseNotNeeded'       => $database_known ? (int) $state['verify_database_not_needed'] : null,
            'databaseFailed'          => $database_known ? $db_failed : null,
            'themeCssTotal'           => $theme_known ? $theme_total : null,
            'themeCssVerified'        => $theme_known ? $theme_verified : null,
            'themeCssFailed'          => $theme_known ? $theme_failed : null,
            'cleanupReady'            => $cleanup_ready,
            'cleanupCandidates'       => $items_known ? max(0, (int) ($cleanup['candidateItems'] ?? 0)) : null,
            'cleanupBlockedItems'     => $items_known ? max(0, (int) ($cleanup['blockedItems'] ?? 0)) : null,
            'cleanupPotentialFreeBytes' => null,
            'cleanupBlockers'         => $cleanup_blockers,
            'verifyStartedAt'         => $state['verify_started_at'],
            'verifyCompletedAt'       => $state['verify_completed_at'],
        );
        if ($complete && !$this->get_media_replacement_delete_state_blockers($state)) {
            $response['delete'] = array(
                'deleteReady' => true, 'deleteComplete' => false, 'deleteFailed' => false,
                'deleteActive' => false, 'status' => $state['status'],
                'runStatus' => $state['run_status'], 'activeStep' => $state['active_step'],
                'hasMore' => true, 'statisticsAvailable' => false,
                'total' => null, 'processed' => null, 'remaining' => null,
                'deleted' => null, 'failed' => null,
                'message' => __('Verify is complete. Delete Originals is ready for the verified cleanup rows.', 'ultracache'),
            );
        }
        return $response;
    }

    private function fail_media_library_replacement_verify($message, array $blockers = array())
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($this->media_replacement_workflow_exists($state)) {
            $state['status'] = 'failed';
            $state['run_status'] = 'failed';
            $state['active_step'] = 'verify_failed';
            $state['workflow_stage'] = 'verify';
            $state['workflow_verified_at'] = '';
            $state['last_error'] = sanitize_text_field((string) $message);
            $state['workflow_message'] = $state['last_error'];
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_workflow_state($state);
        }
        return array_merge($this->get_media_library_replacement_verify_status(), array(
            'success'  => false,
            'blocked'  => true,
            'message'  => sanitize_text_field((string) $message),
            'blockers' => $blockers,
        ));
    }

    private function pause_media_library_replacement_verify_for_retry($message)
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($this->media_replacement_workflow_exists($state)) {
            $state['run_status'] = 'paused';
            $state['paused_at'] = current_time('mysql', true);
            $state['last_error'] = sanitize_text_field((string) $message);
            $state['workflow_stage'] = 'verify';
            $state['workflow_message'] = $state['last_error'];
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_workflow_state($state);
        }
        return array_merge($this->get_media_library_replacement_verify_status(), array(
            'success'       => false,
            'blocked'       => true,
            'retryRequired' => true,
            'message'       => sanitize_text_field((string) $message),
        ));
    }

    public function run_media_library_replacement_verify_chunk($args = array())
    {
        $args = is_array($args) ? $args : array();
        $session_token = $this->normalize_media_replacement_manual_session_token((string) ($args['session_token'] ?? $args['sessionToken'] ?? ''));
        $session = $this->validate_media_replacement_session_token($session_token, 'verify');
        if (empty($session['success'])) {
            return $session;
        }

        $limit = max(1, min(250, absint($args['limit'] ?? 50)));
        $chunk_lock = $this->acquire_media_replacement_verify_chunk_lock();
        if ('' === $chunk_lock) {
            return array(
                'success' => false,
                'blocked' => true,
                'status'  => 'verify_chunk_locked',
                'message' => __('Another Media Library replacement Verify chunk is still running. Retry after it finishes.', 'ultracache'),
            );
        }

        try {
            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());

            if (in_array($state['active_step'], array('do_complete', 'verify_failed', 'verify_complete'), true)) {
                if ('' === $state['do_completed_at']) {
                    return $this->fail_media_library_replacement_verify(__('Do must be complete before Verify can start.', 'ultracache'));
                }
                list($target_format, $fallback_format) = $this->get_media_replacement_current_output_policy();
                if ($target_format !== $state['target_format'] || $fallback_format !== $state['fallback_format']) {
                    return $this->fail_media_library_replacement_verify(__('The Media Library replacement policy changed after Do. Restart the replacement plan.', 'ultracache'));
                }

                $this->restart_media_replacement_theme_css_verification();
                $now = current_time('mysql', true);
                $state['status'] = 'verifying_files';
                $state['run_status'] = 'running';
                $state['active_step'] = 'destination_verify';
                $state['workflow_stage'] = 'verify';
                $state['workflow_verified_at'] = '';
                $state['verify_started_at'] = $now;
                $state['verify_completed_at'] = '';
                $state['verify_destination_cursor_item_id'] = 0;
                $state['verify_destination_checked'] = 0;
                $state['verify_destination_failed'] = 0;
                $state['verify_database_cursor_ref_id'] = 0;
                $state['verify_database_checked'] = 0;
                $state['verify_database_failed'] = 0;
                $state['verify_database_not_needed'] = 0;
                $state['verify_metadata_cursor_item_id'] = 0;
                $state['verify_metadata_checked'] = 0;
                $state['verify_metadata_failed'] = 0;
                $state['verify_cleanup_ready'] = false;
                $state['verify_cleanup_candidates'] = 0;
                $state['verify_cleanup_blocked_items'] = 0;
                $state['verify_cleanup_potential_free_bytes'] = 0;
                $state['verify_cleanup_blockers'] = array();
                $state['heartbeat_at'] = $now;
                $state['paused_at'] = '';
                $state['last_error'] = '';
                $state['workflow_message'] = __('Verify started. Destination replacement files are being checked.', 'ultracache');
                $state['workflow_updated_at'] = $now;
                $state['updated_at'] = $now;
                $state = $this->update_media_replacement_workflow_state($state);
            } elseif (!in_array($state['active_step'], array('destination_verify', 'metadata_verify', 'database_verify', 'theme_css_verify', 'cleanup_preview'), true)) {
                return $this->fail_media_library_replacement_verify(__('Verify is in an unsupported state. Restart the replacement plan.', 'ultracache'));
            } else {
                $state['run_status'] = 'running';
                $state['workflow_stage'] = 'verify';
                $state['heartbeat_at'] = current_time('mysql', true);
                $state['paused_at'] = '';
                $state['updated_at'] = current_time('mysql', true);
                $state = $this->update_media_replacement_workflow_state($state);
            }

            $batch_processed = 0;
            $step_result = array();

            $verifying_step = $state['active_step'];
            try {
                if ('destination_verify' === $state['active_step']) {
                    $rows = $this->get_media_replacement_verify_item_rows($state['verify_destination_cursor_item_id'], $limit);
                    $last_id = $state['verify_destination_cursor_item_id'];
                    $checked = 0;
                    $failed = 0;
                    $errors = array();
                    foreach ($rows as $row) {
                        try { $result = $this->validate_media_replacement_destination_row($row); }
                        catch (Throwable $error) { $result = array('valid' => false, 'code' => 'destination_verification_failed', 'message' => $error->getMessage()); }
                        $checked++;
                        if (empty($result['valid'])) {
                            $failed++;
                            $errors[] = $this->record_media_replacement_resource_failure('verify-destination', 'destination_verification_failed', $row, $result + array('code' => 'destination_verification_failed'));
                        }
                        $last_id = max($last_id, absint($row['id'] ?? 0));
                    }
                    $state['verify_destination_cursor_item_id'] = $last_id;
                    $state['verify_destination_checked'] += $checked;
                    $state['verify_destination_failed'] += $failed;
                    $batch_processed = $checked;
                    $has_more = !empty($this->get_media_replacement_verify_item_rows($last_id, 1));
                    $state['verify_cleanup_blockers'] = array_merge($state['verify_cleanup_blockers'], $errors);
                    if (!$has_more) {
                        $state['status'] = 'verifying_metadata';
                        $state['active_step'] = 'metadata_verify';
                        $state['workflow_message'] = __('Destination file checks finished. Attachment metadata verification is next.', 'ultracache');
                    }
                    $step_result = array('message' => $has_more ? __('Destination replacement file verification is in progress.', 'ultracache') : __('Destination replacement file checks are complete.', 'ultracache'));
                } elseif ('metadata_verify' === $state['active_step']) {
                    $rows = $this->get_media_replacement_verify_item_rows($state['verify_metadata_cursor_item_id'], $limit);
                    $last_id = $state['verify_metadata_cursor_item_id'];
                    $checked = 0;
                    $failed = 0;
                    $errors = array();
                    foreach ($rows as $row) {
                        try { $result = $this->verify_media_replacement_metadata_row($row); }
                        catch (Throwable $error) { $result = array('verified' => false, 'message' => $error->getMessage()); }
                        $checked++;
                        if (empty($result['verified'])) {
                            $failed++;
                            $errors[] = $this->record_media_replacement_resource_failure('verify-metadata', 'metadata_verification_failed', $row, array('code' => 'metadata_verification_failed', 'message' => (string) ($result['message'] ?? __('Attachment metadata verification failed.', 'ultracache'))));
                        }
                        $last_id = max($last_id, absint($row['id'] ?? 0));
                    }
                    $state['verify_metadata_cursor_item_id'] = $last_id;
                    $state['verify_metadata_checked'] += $checked;
                    $state['verify_metadata_failed'] += $failed;
                    $batch_processed = $checked;
                    $has_more = !empty($this->get_media_replacement_verify_item_rows($last_id, 1));
                    $state['verify_cleanup_blockers'] = array_merge($state['verify_cleanup_blockers'], $errors);
                    if (!$has_more) {
                        $state['status'] = 'verifying_database';
                        $state['active_step'] = 'database_verify';
                        $state['workflow_message'] = __('Attachment metadata checks finished. Database replacement verification is next.', 'ultracache');
                    }
                    $step_result = array('message' => $has_more ? __('Attachment metadata verification is in progress.', 'ultracache') : __('Attachment metadata checks are complete.', 'ultracache'));
                } elseif ('database_verify' === $state['active_step']) {
                    $step_result = $this->verify_media_library_replacement_database_replacements(array('limit' => $limit, 'after_ref_id' => $state['verify_database_cursor_ref_id'], 'checked_refs' => $state['verify_database_checked'], 'failed_refs' => $state['verify_database_failed'], 'not_needed_refs' => $state['verify_database_not_needed']));
                    $batch_processed = max(0, (int) ($step_result['batchProcessedRefs'] ?? 0));
                    $state['verify_database_checked'] += $batch_processed;
                    $state['verify_database_failed'] += max(0, (int) ($step_result['batchVerifyFailedRefs'] ?? 0));
                    $state['verify_database_not_needed'] += max(0, (int) ($step_result['batchNotNeededRefs'] ?? 0));
                    $state['verify_database_cursor_ref_id'] = max($state['verify_database_cursor_ref_id'], (int) ($step_result['nextCursor'] ?? 0));
                    if (!empty($step_result['errors'])) {
                        $state['verify_cleanup_blockers'] = array_merge($state['verify_cleanup_blockers'], $step_result['errors']);
                    } elseif (empty($step_result['success'])) {
                        return $this->pause_media_library_replacement_verify_for_retry((string) ($step_result['message'] ?? __('Database verification could not continue.', 'ultracache')));
                    }
                    if (empty($step_result['hasMore'])) {
                        $state['status'] = 'verifying_theme';
                        $state['active_step'] = 'theme_css_verify';
                        $state['workflow_message'] = __('Database reference checks finished. Theme CSS verification is next.', 'ultracache');
                    }
                } elseif ('theme_css_verify' === $state['active_step']) {
                    $step_result = $this->verify_media_library_replacement_theme_css_replacements(array('limit' => $limit));
                    // The delegated reader saved its real stream cursor/lexer.
                    $state = $this->get_media_replacement_workflow_state();
                    $batch_processed = max(0, (int) ($step_result['batchProcessedThemeCssRefs'] ?? 0));
                    if (empty($step_result['success'])) {
                        return $this->pause_media_library_replacement_verify_for_retry((string) ($step_result['message'] ?? __('Theme CSS verification could not continue.', 'ultracache')));
                    }
                    if (empty($step_result['hasMore'])) {
                        $failed_path = $this->get_media_replacement_theme_css_next_file(array('verify_failed', 'failed'));
                        $pending_path = $this->get_media_replacement_theme_css_next_file(array('pending'));
                        if ('' !== $failed_path || '' !== $pending_path) {
                            $path = '' !== $failed_path ? $failed_path : $pending_path;
                            $rows = $this->get_media_replacement_theme_css_file_rows($path, array('verify_failed', 'failed'));
                            $message = (string) ($rows[0]['error_message'] ?? __('Theme CSS has an unresolved image reference.', 'ultracache'));
                            $state['verify_cleanup_blockers'][] = array('code' => 'theme_css_verification_failed', 'message' => $path . ': ' . $message);
                        }
                    }
                    if (empty($step_result['hasMore'])) {
                        $state['status'] = 'planning_cleanup';
                        $state['active_step'] = 'cleanup_preview';
                        $state['workflow_message'] = __('Theme CSS reference checks finished. Verify is finishing.', 'ultracache');
                    }
                } elseif ('cleanup_preview' === $state['active_step']) {
                    if (!empty($state['verify_cleanup_blockers'])) {
                        return $this->fail_media_library_replacement_verify((string) $state['verify_cleanup_blockers'][0]['message'], $state['verify_cleanup_blockers']);
                    }
                    // Every preceding phase exhausted its actual resource work. Optional
                    // totals describe those results; they do not approve them a second time.
                    $mapping = $this->get_media_replacement_preview_summary();
                    $known = empty($mapping['readError']);
                    $candidates = $known ? max(0, (int) ($mapping['metadata_updated'] ?? 0) + (int) ($mapping['refs_scanned'] ?? 0) + (int) ($mapping['cleanup_deleting'] ?? 0)) : null;
                    $summary = array(
                        'totalItems' => $known ? (int) ($mapping['total'] ?? 0) : null,
                        'candidateItems' => $candidates,
                        'blockedItems' => $known ? max(0, (int) ($mapping['total'] ?? 0) - $candidates) : null,
                        'potentialFreeBytes' => null,
                        'cleanupReady' => true,
                    );
                    $batch_processed = 1;
                    $state['verify_cleanup_ready'] = true;
                    $state['verify_cleanup_candidates'] = (int) $candidates;
                    $state['verify_cleanup_blocked_items'] = (int) $summary['blockedItems'];
                    $state['verify_cleanup_potential_free_bytes'] = 0;
                    $state['verify_cleanup_blockers'] = array();

                    $now = current_time('mysql', true);
                    $state['status'] = 'completed';
                    $state['run_status'] = 'completed';
                    $state['active_step'] = 'verify_complete';
                    $state['workflow_stage'] = 'delete';
                    $state['workflow_verified_at'] = $now;
                    $state['verify_completed_at'] = $now;
                    $state['verified_plan_fingerprint'] = (string) $state['pre_do_plan_fingerprint'];
                    $state['delete_started_at'] = '';
                    $state['delete_completed_at'] = '';
                    $state['delete_authorized_at'] = '';
                    $state['delete_authorized_user_id'] = 0;
                    unset($state['confirmation_tokens']['cleanup_apply']);
                    $state['completed_at'] = $now;
                    $state['heartbeat_at'] = $now;
                    $state['paused_at'] = '';
                    $state['last_error'] = '';
                    $state['workflow_message'] = __('Verify is complete. Review Cleanup Preview before deleting originals.', 'ultracache');
                    $state['workflow_updated_at'] = $now;
                    $state['updated_at'] = $now;
                    $state = $this->update_media_replacement_workflow_state($state);
                    $confirmation_tokens = $this->issue_media_replacement_confirmation_token('cleanup_apply');
                    $cleanup_preview = array(
                        'success'             => true,
                        'hasCleanupPreview'   => true,
                        'summary'             => $summary,
                        'items'               => array(),
                        'cleanupReady'        => true,
                        'cleanupCandidates'   => $summary['candidateItems'],
                        'cleanupBlockedItems' => $summary['blockedItems'],
                        'cleanupPotentialFreeBytes' => $summary['potentialFreeBytes'],
                        'status'              => 'cleanup_ready',
                        'message'             => $state['workflow_message'],
                        'confirmationTokens'  => $confirmation_tokens,
                    );
                    return array_merge($this->get_media_library_replacement_verify_status(), array(
                        'success'            => true,
                        'message'            => $state['workflow_message'],
                        'batchProcessed'     => 1,
                        'confirmationTokens' => $this->get_media_replacement_confirmation_tokens_for_response(),
                        'cleanupPreview'     => $cleanup_preview,
                    ));
                }
            } catch (Ultra_Cache_Media_Replacement_Storage_Exception $error) {
                // An unreadable work source leaves this phase unresolved, but it
                // cannot cancel the other independent verification sources.
                $next = array(
                    'destination_verify' => array('metadata_verify', 'verifying_metadata'),
                    'metadata_verify' => array('database_verify', 'verifying_database'),
                    'database_verify' => array('theme_css_verify', 'verifying_theme'),
                    'theme_css_verify' => array('cleanup_preview', 'planning_cleanup'),
                );
                if (!isset($next[$verifying_step])) { throw $error; }
                if ('theme_css_verify' === $verifying_step) { $state = $this->get_media_replacement_workflow_state(); }
                $failure = $this->record_media_replacement_resource_failure($verifying_step, 'verification_phase_failed', array(), array('code' => 'verification_phase_failed', 'message' => $error->getMessage()));
                $state['verify_cleanup_blockers'][] = $failure;
                list($state['active_step'], $state['status']) = $next[$verifying_step];
                $step_result = array('success' => false, 'message' => $error->getMessage(), 'errors' => array($failure));
            }

            $state['heartbeat_at'] = current_time('mysql', true);
            $state['workflow_stage'] = 'verify';
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $state = $this->update_media_replacement_workflow_state($state);
            $verify = $this->get_media_library_replacement_verify_status();
            $partial = !empty($state['verify_cleanup_blockers']);
            $message = (string) ($step_result['message'] ?? $verify['message']);
            if ($partial && false === strpos($message, (string) $state['verify_cleanup_blockers'][0]['message'])) {
                $message = (string) $state['verify_cleanup_blockers'][0]['message'] . ' ' . $message;
            }
            return array_merge($verify, array(
                'success'        => !$partial,
                'partial'        => $partial,
                'failures'       => (array) $state['verify_cleanup_blockers'],
                'message'        => $message,
                'batchProcessed' => $batch_processed,
                'step'           => (array) $step_result,
            ));
        } catch (Throwable $error) {
            return $this->pause_media_library_replacement_verify_for_retry(sanitize_text_field((string) $error->getMessage()));
        } finally {
            $this->release_media_replacement_verify_chunk_lock($chunk_lock);
        }
    }


    private function get_media_replacement_delete_facts()
    {
        // These are optional display statistics, never permission to delete.
        $mapping = $this->get_media_replacement_preview_summary();
        $known = empty($mapping['readError']);
        $total = $known ? max(0, (int) ($mapping['total'] ?? 0)) : null;
        $deleted = $known ? max(0, (int) ($mapping['cleanup_deleted'] ?? 0)) : null;
        $failed = $known ? max(0, (int) ($mapping['cleanup_failed'] ?? 0)) : null;
        return array(
            'totalItems' => $total,
            'remainingItems' => $known ? max(0, $total - $deleted - $failed) : null,
            'deletedItems' => $deleted,
            'failedItems' => $failed,
            'blockedItems' => $failed,
            'summaryReadError' => (string) ($mapping['readError'] ?? ''),
        );
    }

    private function get_media_replacement_delete_state_blockers(array $state)
    {
        $blockers = array();
        $add = static function (&$items, $code, $message, $count = 0) {
            $items[] = array(
                'code'    => sanitize_key((string) $code),
                'message' => sanitize_text_field((string) $message),
                'count'   => max(0, (int) $count),
            );
        };


        if ('rollback_complete' === (string) $state['active_step']) {
            $add($blockers, 'rollback_complete', __('Rollback Replacement is complete. Restart Replacement Plan before deleting original files.', 'ultracache'));
        }

        list($target_format, $fallback_format) = $this->get_media_replacement_current_output_policy();
        if ($state['target_format'] !== $target_format || $state['fallback_format'] !== $fallback_format) {
            $add($blockers, 'policy_changed', __('The Media Library replacement policy changed after Verify.', 'ultracache'));
        }
        if ('' === $state['workflow_verified_at'] || '' === $state['verify_completed_at'] || empty($state['verify_cleanup_ready'])) {
            $add($blockers, 'verify_incomplete', __('Run Verify successfully before deleting original files.', 'ultracache'));
        }
        if ('' === $state['verified_plan_fingerprint']
            || '' === $state['pre_do_plan_fingerprint']
            || !hash_equals((string) $state['pre_do_plan_fingerprint'], (string) $state['verified_plan_fingerprint'])) {
            $add($blockers, 'verified_plan_changed', __('The prepared replacement plan no longer matches the plan verified for cleanup.', 'ultracache'));
        }
        if (!empty($state['verify_cleanup_blockers'])) {
            foreach ((array) $state['verify_cleanup_blockers'] as $blocker) {
                if (is_array($blocker)) {
                    $blockers[] = $blocker;
                }
            }
        }
        if (!in_array($state['active_step'], array('verify_complete', 'delete_originals', 'delete_failed', 'delete_complete'), true)) {
            $add($blockers, 'delete_state_invalid', __('Delete Originals is not available from the current replacement phase.', 'ultracache'));
        }

        return $blockers;
    }

    private function get_media_replacement_delete_guard()
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $blockers = $this->get_media_replacement_delete_state_blockers($state);
        $summary = $this->get_media_replacement_delete_facts();
        return array(
            'allowed'          => empty($blockers),
            'message'          => empty($blockers)
                ? __('Delete Originals guard passed for the verified cleanup plan.', 'ultracache')
                : (string) ($blockers[0]['message'] ?? __('Delete Originals is blocked.', 'ultracache')),
            'blockers'         => $blockers,
            'totalItems'       => $summary['totalItems'],
            'remainingItems'   => $summary['remainingItems'],
            'deletedItems'     => $summary['deletedItems'],
            'failedItems'      => $summary['failedItems'],
            'blockedItems'     => $summary['blockedItems'],
            'cleanupComplete'  => 'delete_complete' === $state['active_step'],
        );
    }

    public function get_media_library_replacement_delete_status()
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        $summary = $this->get_media_replacement_delete_facts();
        $known = '' === $summary['summaryReadError'];
        $remaining = $summary['remainingItems'];
        $deleted = $summary['deletedItems'];
        $failed = $summary['failedItems'];
        $total = $summary['totalItems'];
        $processed = $known ? $deleted + $failed : null;
        $complete = 'delete_complete' === $state['active_step'];
        $delete_failed = 'delete_failed' === $state['active_step'] || ($known && $failed > 0)
            || $state['delete_unstored_failure_count'] > 0
            || (!$known && 'delete_originals' === $state['active_step'] && '' !== $state['last_error']);
        $active = 'delete_originals' === $state['active_step'] && in_array($state['run_status'], array('running', 'paused'), true);
        $guard = $this->get_media_replacement_delete_guard();
        $ready = !$complete && !empty($guard['allowed']);

        if ($complete) {
            $message = __('Delete Originals is complete. Every verified original JPG/PNG row is marked deleted.', 'ultracache');
        } elseif ($delete_failed) {
            $message = $state['last_error'] ?: __('Delete Originals stopped with failed rows. Retry rechecks failed rows before deleting anything else.', 'ultracache');
        } elseif ('paused' === $state['run_status'] && 'delete_originals' === $state['active_step']) {
            $message = __('Delete Originals is paused and can resume from the remaining server rows.', 'ultracache');
        } elseif ($active) {
            $message = __('Delete Originals is processing verified original JPG/PNG rows.', 'ultracache');
        } elseif ($ready) {
            $message = __('Verify is complete. Delete Originals is ready for the verified cleanup rows.', 'ultracache');
        } else {
            $message = (string) ($guard['message'] ?? __('Delete Originals is blocked until Verify completes cleanly.', 'ultracache'));
        }

        return array(
            'success'          => true,
            'status'           => $state['status'],
            'runStatus'        => $state['run_status'],
            'activeStep'       => $state['active_step'],
            'message'          => $message,
            'workflowStage'    => $state['workflow_stage'],
            'deleteReady'      => $ready,
            'deleteActive'     => $active,
            'deleteFailed'     => $delete_failed,
            'unstoredFailureCount' => $state['delete_unstored_failure_count'],
            'deleteComplete'   => $complete,
            'hasMore'          => !$complete && ($known ? $remaining > 0 : 'delete_originals' === $state['active_step']),
            'total'            => $total,
            'processed'        => $processed,
            'remaining'        => $remaining,
            'deleted'          => $deleted,
            'failed'           => $failed,
            'progressPercent'  => !$known ? null : ($total > 0 ? round(($processed / max(1, $total)) * 100, 1) : ($complete ? 100 : 0)),
            'statisticsAvailable' => $known,
            'summaryReadError' => $summary['summaryReadError'],
            'guard'            => $guard,
            'deleteStartedAt'  => $state['delete_started_at'],
            'deleteCompletedAt'=> $state['delete_completed_at'],
            'confirmationTokens' => $this->get_media_replacement_confirmation_tokens_for_response(),
        );
    }

    public function confirm_media_library_replacement_delete($args = array())
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ('verify_complete' !== $state['active_step']) {
            return array_merge($this->get_media_library_replacement_delete_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => __('A fresh Delete Originals confirmation can be issued only before the first destructive chunk. Resume and Retry use the persisted cleanup authorization together with the current replacement lease.', 'ultracache'),
            ));
        }
        $guard = $this->get_media_replacement_delete_guard();
        if (empty($guard['allowed']) || !empty($guard['cleanupComplete'])) {
            return array_merge($this->get_media_library_replacement_delete_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => !empty($guard['cleanupComplete'])
                    ? __('Delete Originals is already complete.', 'ultracache')
                    : (string) ($guard['message'] ?? __('Delete Originals confirmation is blocked.', 'ultracache')),
            ));
        }

        $tokens = $this->issue_media_replacement_confirmation_token('cleanup_apply');
        if (empty($tokens)) {
            return array_merge($this->get_media_library_replacement_delete_status(), array(
                'success' => false,
                'blocked' => true,
                'message' => __('UltraCache could not issue a fresh Delete Originals confirmation token.', 'ultracache'),
            ));
        }

        return array_merge($this->get_media_library_replacement_delete_status(), array(
            'success'            => true,
            'message'            => __('Fresh Delete Originals confirmation is ready for the current verified cleanup plan.', 'ultracache'),
            'confirmationTokens' => $tokens,
        ));
    }

    private function fail_media_library_replacement_delete($message)
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($this->media_replacement_workflow_exists($state)) {
            $state['status'] = 'failed';
            $state['run_status'] = 'failed';
            $state['active_step'] = 'delete_failed';
            $state['workflow_stage'] = 'delete';
            $state['last_error'] = sanitize_text_field((string) $message);
            $state['workflow_message'] = $state['last_error'];
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_workflow_state($state);
        }
        return array_merge($this->get_media_library_replacement_delete_status(), array(
            'success' => false,
            'blocked' => true,
            'message' => sanitize_text_field((string) $message),
        ));
    }

    private function block_media_library_replacement_delete_start($message, $retry_required = false)
    {
        return array_merge($this->get_media_library_replacement_delete_status(), array(
            'success'       => false,
            'blocked'       => true,
            'retryRequired' => !empty($retry_required),
            'message'       => sanitize_text_field((string) $message),
        ));
    }

    private function pause_media_library_replacement_delete_for_retry($message)
    {
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($this->media_replacement_workflow_exists($state)) {
            $state['status'] = 'deleting_originals';
            $state['run_status'] = 'paused';
            $state['active_step'] = 'delete_originals';
            $state['paused_at'] = current_time('mysql', true);
            $state['last_error'] = sanitize_text_field((string) $message);
            $state['workflow_stage'] = 'delete';
            $state['workflow_message'] = $state['last_error'];
            $state['workflow_updated_at'] = current_time('mysql', true);
            $state['updated_at'] = current_time('mysql', true);
            $this->update_media_replacement_workflow_state($state);
        }
        return array_merge($this->get_media_library_replacement_delete_status(), array(
            'success'       => false,
            'blocked'       => true,
            'retryRequired' => true,
            'message'       => sanitize_text_field((string) $message),
        ));
    }

    private function apply_media_library_replacement_delete_rows($limit = 50, $retry_failed = false)
    {
        $limit = max(1, min(100, absint($limit)));
        $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
        if ($retry_failed) {
            $state['delete_cursor_path'] = '';
            $state['delete_cursor_item_id'] = 0;
            $state['delete_unstored_failure_count'] = 0;
            $state['delete_unstored_failure_message'] = '';
        }
        $rows = $this->get_media_replacement_cleanup_candidate_rows($limit + 1, $state['delete_cursor_path'], $state['delete_cursor_item_id']);
        $has_more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $processed = 0; $advanced = 0; $deleted = 0; $already_missing = 0; $failed = 0;
        $deleted_paths = array(); $errors = array();
        foreach ($rows as $row) {
            $item_id = absint($row['id'] ?? 0);
            if ($item_id <= 0) { continue; }
            $processed++;
            $remaining_attempts = 3;
            $state_write = array('written' => false, 'error' => null);
            try {
                $evaluation = $this->evaluate_media_replacement_cleanup_row($row);
                $old_file = (string) $evaluation['oldFile'];
                if (empty($evaluation['processable'])) {
                    $failed++;
                    $error = $this->record_media_replacement_resource_failure('delete-originals', 'cleanup_original_retained', $row, $evaluation);
                    $errors[] = $error;
                    $state_write = $this->try_update_media_replacement_cleanup_status($row, 'cleanup_failed', $error['message'], $remaining_attempts);
                } else {
                    $failure_stage = 'cleanup_original_delete_failed';
                    try {
                        if (!empty($evaluation['alreadyMissing'])) {
                            $already_missing++;
                        } elseif (!isset($deleted_paths[$old_file])) {
                            if (!ultracache_is_allowed_destructive_path($old_file, 'media_library_replacement_cleanup_original')) {
                                throw new RuntimeException(__('Original is outside eligible uploads storage.', 'ultracache') . ' ' . $old_file);
                            }
                            $removed = $this->remove_media_replacement_file($old_file);
                            if (empty($removed['cleaned'])) { throw new RuntimeException((string) $removed['message']); }
                            $deleted_paths[$old_file] = true;
                            $deleted++;
                        }
                        $failure_stage = 'cleanup_backup_cleanup_failed';
                        $backup_cleanup = $this->finalize_media_replacement_destination_backup_cleanup($row);
                        if (empty($backup_cleanup['cleaned'])) {
                            throw new RuntimeException((string) ($backup_cleanup['message'] ?? __('Overwrite backup cleanup failed.', 'ultracache')));
                        }
                        $failure_stage = 'cleanup_completion_write_failed';
                        $state_write = $this->try_update_media_replacement_cleanup_status($row, 'cleanup_deleted',
                            !empty($evaluation['alreadyMissing']) ? __('Original file was already missing; row marked complete.', 'ultracache') : '', $remaining_attempts);
                        if (!$state_write['written']) {
                            throw new RuntimeException((string) ($state_write['error']['message'] ?? __('Cleanup completion could not be stored.', 'ultracache')));
                        }
                    } catch (Throwable $error) {
                        $failed++;
                        $failure = $this->record_media_replacement_resource_failure('delete-originals', 'cleanup_resource_failed', $row,
                            array('code' => $failure_stage, 'message' => $error->getMessage()));
                        $errors[] = $failure;
                        if ($remaining_attempts > 0) {
                            $state_write = $this->try_update_media_replacement_cleanup_status($row, 'cleanup_failed', $failure['message'], $remaining_attempts);
                        }
                    }
                }
                if (!$state_write['written']) {
                    $state['delete_unstored_failure_count']++;
                    $state['delete_unstored_failure_message'] = (string) ($state_write['error']['message'] ?? __('Cleanup state could not be stored.', 'ultracache'));
                    if ($state_write['error']) { $errors[] = $state_write['error']; }
                }
            } finally {
                // This records actual traversal, not a fabricated row update.
                // Failed resources remain failed and explicit Retry revisits them.
                $state['delete_cursor_path'] = (string) ($row['old_file_path'] ?? '');
                $state['delete_cursor_item_id'] = $item_id;
                $advanced++;
            }
        }
        $state = $this->update_media_replacement_workflow_state($state);
        $failed_rows = $this->get_media_replacement_cleanup_failed_rows(1);
        $has_failed = $failed > 0 || !empty($failed_rows) || $state['delete_unstored_failure_count'] > 0;
        $cause = !empty($errors) ? $errors[0]['message'] : (string) ($failed_rows[0]['error_message'] ?? '');
        if ('' !== $state['delete_unstored_failure_message'] && !str_contains($cause, $state['delete_unstored_failure_message'])) {
            $cause = trim($cause . ' ' . $state['delete_unstored_failure_message']);
        }
        $facts = $this->get_media_replacement_delete_facts();
        return array(
            'success' => !$has_failed, 'blocked' => $has_failed,
            'message' => ('' === $cause ? '' : $cause . ' ') . sprintf(
                $has_more ? __('Delete Originals processed %d registry rows. More selected resources remain.', 'ultracache') : __('Delete Originals processed the final %d registry rows.', 'ultracache'), $processed)
                . ($has_failed ? ' ' . __('Failed resources require Retry.', 'ultracache') : ''),
            'errors' => $errors, 'hasMore' => $has_more, 'processed' => $processed, 'advanced' => $advanced,
            'deleted' => $deleted, 'alreadyMissing' => $already_missing, 'failed' => $failed,
            'cleanupDeleted' => $facts['deletedItems'], 'cleanupFailed' => $facts['failedItems'],
            'unstoredFailureCount' => $state['delete_unstored_failure_count'], 'facts' => $facts,
        );
    }

    public function run_media_library_replacement_delete_chunk($args = array())
    {
        $args = is_array($args) ? $args : array();
        $session_token = $this->normalize_media_replacement_manual_session_token((string) ($args['session_token'] ?? $args['sessionToken'] ?? ''));
        $session = $this->validate_media_replacement_session_token($session_token, 'delete');
        if (empty($session['success'])) {
            return $session;
        }

        $limit = max(1, min(100, absint($args['limit'] ?? 50)));
        $confirmation_token = $this->get_media_replacement_confirmation_token_from_args($args);
        $chunk_lock = $this->acquire_media_replacement_delete_chunk_lock();
        if ('' === $chunk_lock) {
            $lock_state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            if ('verify_complete' === $lock_state['active_step']) {
                return $this->block_media_library_replacement_delete_start(__('Another Delete Originals chunk lock is still active. Retry after it expires; no original files were deleted by this request.', 'ultracache'), true);
            }
            return $this->pause_media_library_replacement_delete_for_retry(__('Another Delete Originals chunk is still running. Resume after it finishes or its lock expires.', 'ultracache'));
        }

        try {
            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            if ('delete_complete' === $state['active_step']) {
                return $this->get_media_library_replacement_delete_status();
            }

            $guard = $this->get_media_replacement_delete_guard();
            if (empty($guard['allowed'])) {
                $message = (string) ($guard['message'] ?? __('Delete Originals guard failed.', 'ultracache'));
                return 'verify_complete' === $state['active_step']
                    ? $this->block_media_library_replacement_delete_start($message)
                    : $this->fail_media_library_replacement_delete($message);
            }

            if ('verify_complete' === $state['active_step']) {
                $authorization = $this->consume_media_replacement_delete_confirmation($state, $confirmation_token);
                if (empty($authorization['success'])) {
                    return $this->block_media_library_replacement_delete_start(
                        (string) ($authorization['message'] ?? __('A fresh Delete Originals confirmation token is required.', 'ultracache'))
                    );
                }
                $state = isset($authorization['state']) && is_array($authorization['state'])
                    ? $authorization['state']
                    : $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            } elseif (!$this->is_media_replacement_delete_authorized($state)) {
                return $this->fail_media_library_replacement_delete(
                    __('Delete Originals has no valid start authorization for the current verified cleanup plan. Run Verify again before resuming deletion.', 'ultracache')
                );
            }

            $retry_failed_rows = 'delete_failed' === $state['active_step'];
            if ('verify_complete' === $state['active_step'] || $retry_failed_rows) {
                $now = current_time('mysql', true);
                $state['status'] = 'deleting_originals';
                $state['run_status'] = 'running';
                $state['active_step'] = 'delete_originals';
                $state['workflow_stage'] = 'delete';
                $state['delete_started_at'] = '' !== $state['delete_started_at'] ? $state['delete_started_at'] : $now;
                $state['delete_completed_at'] = '';
                $state['completed_at'] = '';
                $state['heartbeat_at'] = $now;
                $state['paused_at'] = '';
                $state['last_error'] = '';
                $state['workflow_message'] = __('Delete Originals is processing only the verified cleanup rows.', 'ultracache');
                $state['workflow_updated_at'] = $now;
                $state['updated_at'] = $now;
                $state = $this->update_media_replacement_workflow_state($state);
            } elseif ('delete_originals' !== $state['active_step']) {
                return $this->fail_media_library_replacement_delete(__('Delete Originals is in an unsupported state. Run Verify again.', 'ultracache'));
            }

            $result = $this->apply_media_library_replacement_delete_rows(
                $limit,
                $retry_failed_rows
            );
            $has_more = !empty($result['hasMore']);
            // A persisted resource failure is outside the remaining candidate
            // rows. Continue actual progress there without reporting success.
            $independent_progress = $has_more && !empty($result['advanced']);
            $state = $this->normalize_media_replacement_workflow_state($this->get_media_replacement_workflow_state());
            if (empty($result['success'])) {
                if (!empty($result['retryRequired'])) {
                    return $this->pause_media_library_replacement_delete_for_retry((string) ($result['message'] ?? __('Delete Originals could not continue.', 'ultracache')));
                }
                if (!$independent_progress) {
                    return array_merge($this->fail_media_library_replacement_delete((string) ($result['message'] ?? __('Delete Originals failed.', 'ultracache'))),
                        array('errors' => (array) ($result['errors'] ?? array()), 'batchProcessed' => (int) ($result['processed'] ?? 0),
                            'batchDeleted' => (int) ($result['deleted'] ?? 0), 'batchFailed' => (int) ($result['failed'] ?? 0), 'hasMore' => $has_more, 'step' => $result));
                }
                if (!empty($result['errors'])) {
                    $state['last_error'] = sanitize_text_field((string) $result['errors'][0]['message']);
                }
            }

            $now = current_time('mysql', true);
            $state['heartbeat_at'] = $now;
            $state['updated_at'] = $now;
            if ($has_more) {
                $state['status'] = 'deleting_originals';
                $state['run_status'] = 'running';
                $state['active_step'] = 'delete_originals';
                $state['workflow_stage'] = 'delete';
                $state['workflow_message'] = $state['last_error'] ?: __('Delete Originals is continuing from the remaining verified rows.', 'ultracache');
                $state['workflow_updated_at'] = $now;
            } else {
                $state['status'] = 'completed';
                $state['run_status'] = 'completed';
                $state['active_step'] = 'delete_complete';
                $state['workflow_stage'] = 'complete';
                $state['delete_completed_at'] = $now;
                $state['completed_at'] = $now;
                $state['paused_at'] = '';
                $state['last_error'] = '';
                $state['workflow_message'] = __('Media Library replacement is complete. Verified original JPG/PNG files have been deleted.', 'ultracache');
                $state['workflow_updated_at'] = $now;
            }
            $this->update_media_replacement_workflow_state($state);

            return array_merge($this->get_media_library_replacement_delete_status(), array(
                'success'        => !empty($result['success']),
                'blocked'        => empty($result['success']),
                'message'        => (string) ($result['message'] ?? $state['workflow_message']),
                'errors'         => (array) ($result['errors'] ?? array()),
                'batchProcessed' => max(0, (int) ($result['processed'] ?? 0)),
                'batchDeleted'   => max(0, (int) ($result['deleted'] ?? 0)),
                'batchFailed'    => max(0, (int) ($result['failed'] ?? 0)),
                'batchAlreadyMissing' => max(0, (int) ($result['alreadyMissing'] ?? 0)),
                'hasMore'        => $has_more,
                'step'           => $result,
            ));
        } catch (Throwable $error) {
            return $this->pause_media_library_replacement_delete_for_retry(sanitize_text_field((string) $error->getMessage()));
        } finally {
            $this->release_media_replacement_delete_chunk_lock($chunk_lock);
        }
    }

}
