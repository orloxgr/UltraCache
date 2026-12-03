<?php
/**
 * Cache invalidation after successful WordPress core, plugin, and theme updates.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Update_Cache_Invalidation_Trait
{
    /** @var array<string,array<string,bool>> Successful plugin/theme installs in the current request. */
    private static $successful_upgrader_items = array(
        'plugin' => array(),
        'theme'  => array(),
    );

    /**
     * Track successful package installs so bulk updates can be evaluated item by item.
     *
     * @param array|WP_Error $result     Package installation result.
     * @param array          $hook_extra Upgrader context.
     * @return array|WP_Error
     */
    public function track_upgrader_install_package_result($result, $hook_extra)
    {
        if (false === $result || is_wp_error($result) || !is_array($hook_extra)) {
            return $result;
        }

        if (!empty($hook_extra['plugin']) && is_scalar($hook_extra['plugin'])) {
            $plugin = self::normalize_updated_plugin_basename($hook_extra['plugin']);
            if ('' !== $plugin) {
                self::$successful_upgrader_items['plugin'][$plugin] = true;
            }
        }

        if (!empty($hook_extra['theme']) && is_scalar($hook_extra['theme'])) {
            $theme = self::normalize_updated_theme_slug($hook_extra['theme']);
            if ('' !== $theme) {
                self::$successful_upgrader_items['theme'][$theme] = true;
            }
        }

        return $result;
    }

    /**
     * Purge frontend cache after an enabled, successful plugin or theme update.
     *
     * @param WP_Upgrader $upgrader   Upgrader instance.
     * @param array       $hook_extra Upgrader context.
     * @return void
     */
    public function handle_upgrader_process_complete($upgrader, $hook_extra)
    {
        if (!is_array($hook_extra) || 'update' !== ($hook_extra['action'] ?? '')
            || !in_array($hook_extra['type'] ?? '', array('plugin', 'theme'), true)) {
            return;
        }

        $this->dispatch_successful_update_cache_invalidation($hook_extra);
    }

    /** Core reports success directly; no second version comparison grants permission. */
    public function handle_core_updated_successfully()
    {
        $this->dispatch_successful_update_cache_invalidation(array('action' => 'update', 'type' => 'core'));
    }

    /** Apply each selected site's update work through the same independent pipeline. */
    private function dispatch_successful_update_cache_invalidation(array $hook_extra)
    {
        if (is_multisite()) {
            $this->handle_multisite_update_cache_invalidation($hook_extra);
            return;
        }
        $context = self::get_current_site_update_context($hook_extra);
        if (!$context) {
            self::clear_tracked_upgrader_items((string) $hook_extra['type'], $hook_extra);
            return;
        }
        $failure = null;
        $recorded = self::queue_update_cache_invalidation($context, $failure);
        self::clear_tracked_upgrader_items($context['update_type'], $hook_extra);
        if ($recorded) { $this->retry_update_cache_invalidation($context); }
        else { $this->run_unrecorded_update_cache_invalidation($context); }
        if ($failure) { self::record_update_site_dispatch_failure(array_merge($failure,
            array('stage' => 'queue', 'blog_id' => get_current_blog_id(), 'durable' => $recorded))); }
    }

    /** Evaluate the update against this site's actual settings and active items. */
    private static function get_current_site_update_context(array $hook_extra)
    {
        $settings = self::get_dashboard_settings();
        $type = sanitize_key((string) $hook_extra['type']);
        $updated_items = array();

        if ('core' === $type && !empty($settings['purgeAfterCoreUpdatesEnabled'])) {
            $updated_items[] = 'wordpress-core';
        } elseif ('plugin' === $type && !empty($settings['purgeAfterPluginUpdatesEnabled'])) {
            $updated_items = self::get_successfully_updated_active_plugins($hook_extra);
        } elseif ('theme' === $type && !empty($settings['purgeAfterThemeUpdatesEnabled'])) {
            $updated_items = self::get_successfully_updated_active_themes($hook_extra);
        }

        return $updated_items ? array(
            'update_type' => $type, 'bulk' => !empty($hook_extra['bulk']),
            'items' => array_values($updated_items),
        ) : array();
    }

    /** Clear only context-sensitive settings values, without resetting any work. */
    private static function clear_update_site_settings_cache()
    {
        self::$dashboard_settings_cache = null;
        self::$settings_cache = null;
        if (class_exists('Ultra_Cache_Object_Cache_Manager')) {
            Ultra_Cache_Object_Cache_Manager::reset_settings_cache();
        }
    }

    /**
     * Queue each affected site's own work before starting independent workers.
     * A fresh target-site WordPress request owns its real storage/engine; merely
     * switching blogs cannot change constants from the originating bootstrap.
     */
    private function handle_multisite_update_cache_invalidation(array $hook_extra)
    {
        $origin = get_current_blog_id();
        $queued = array();
        $failures = array();
        $queue_site = static function ($site_id) use ($origin, $hook_extra, &$queued, &$failures) {
            $switched = (int) $site_id !== (int) $origin;
            if ($switched) { switch_to_blog($site_id); }
            try {
                self::clear_update_site_settings_cache();
                $context = self::get_current_site_update_context($hook_extra);
                if (!$context) { return; }
                $queued[(int) $site_id] = array('context' => $context, 'recorded' => false);
                $queue_failure = array();
                $recorded = self::queue_update_cache_invalidation($context, $queue_failure);
                $queued[(int) $site_id]['recorded'] = $recorded;
                if ($queue_failure) {
                    global $wpdb;
                    $failures[] = array('stage' => 'queue', 'blog_id' => (int) $site_id, 'durable' => $recorded,
                        'message' => (string) ($queue_failure['message'] ?? 'Could not persist the update work or its scheduling hint.'),
                        'reason' => (string) ($queue_failure['reason'] ?? 'queue_failed'));
                }
            } catch (Throwable $error) {
                $failures[] = array('stage' => 'queue', 'blog_id' => (int) $site_id, 'message' => $error->getMessage());
            } finally {
                if ($switched) { restore_current_blog(); }
                self::clear_update_site_settings_cache();
            }
        };
        // Origin work does not depend on discovering or queuing other sites.
        $queue_site($origin);
        try {
            $offset = 0;
            do {
                global $wpdb;
                $wpdb->last_error = '';
                $sites = get_sites(array('fields' => 'ids', 'number' => 100, 'offset' => $offset,
                    'orderby' => 'id', 'order' => 'ASC'));
                if (!is_array($sites) || (!$sites && $wpdb->last_error)) {
                    throw new RuntimeException((string) ($wpdb->last_error ?: 'Could not discover network sites.'));
                }
                foreach ($sites as $site_id) {
                    if ((int) $site_id !== (int) $origin) { $queue_site($site_id); }
                }
                $offset += count($sites);
            } while (count($sites) === 100);
        } catch (Throwable $error) {
            $failures[] = array('stage' => 'discovery', 'blog_id' => $origin, 'message' => $error->getMessage());
        }
        if (!$failures) { self::clear_tracked_upgrader_items((string) $hook_extra['type'], $hook_extra); }

        foreach ($queued as $site_id => $selection) {
            if ((int) $site_id === (int) $origin) { continue; }
            switch_to_blog($site_id);
            try {
                self::clear_update_site_settings_cache();
                $payload = wp_json_encode($selection);
                $response = wp_remote_post(home_url('/'), array(
                    'blocking' => true,
                    'headers' => array('Cache-Control' => 'no-cache', 'X-UltraCache-Update-Worker' => '1'),
                    'body' => array('ultracache_update_worker' => ultracache_internal_sign('update-purge', $payload),
                        'ultracache_update_context' => $payload),
                ));
                if (is_wp_error($response)) {
                    $failures[] = array('stage' => 'dispatch', 'blog_id' => (int) $site_id, 'durable' => !empty($selection['recorded']), 'message' => $response->get_error_message());
                } else {
                    $status = (int) wp_remote_retrieve_response_code($response);
                    $body = json_decode(wp_remote_retrieve_body($response), true);
                    if (200 !== $status || !is_array($body) || 'ultracache-update-cache' !== ($body['worker'] ?? '')) {
                        $failures[] = array('stage' => 'dispatch', 'blog_id' => (int) $site_id, 'durable' => !empty($selection['recorded']),
                            'message' => 'The target did not return an update-worker response (HTTP ' . $status . ').');
                    }
                }
            } catch (Throwable $error) {
                $failures[] = array('stage' => 'dispatch', 'blog_id' => (int) $site_id, 'durable' => !empty($selection['recorded']), 'message' => $error->getMessage());
            } finally {
                restore_current_blog();
                self::clear_update_site_settings_cache();
            }
        }
        if (isset($queued[$origin])) {
            if ($queued[$origin]['recorded']) { $this->retry_update_cache_invalidation($queued[$origin]['context']); }
            else { $this->run_unrecorded_update_cache_invalidation($queued[$origin]['context']); }
        }
        foreach ($failures as $failure) { self::record_update_site_dispatch_failure($failure); }
    }

    /** The worker executes existing durable work in its freshly booted site. */
    public function handle_internal_update_cache_worker()
    {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '') || !isset($_POST['ultracache_update_worker'])) { return; }
        $signature = is_string($_POST['ultracache_update_worker']) ? wp_unslash($_POST['ultracache_update_worker']) : '';
        $payload = isset($_POST['ultracache_update_context']) && is_string($_POST['ultracache_update_context'])
            ? wp_unslash($_POST['ultracache_update_context']) : 'run-pending';
        if (!ultracache_internal_verify('update-purge', $payload, $signature)) {
            wp_send_json(array('success' => false, 'reason' => 'invalid-update-worker-signature'), 403);
        }
        if ('run-pending' === $payload) { $result = $this->retry_update_cache_invalidation(); }
        else {
            $selection = json_decode($payload, true);
            if (!is_array($selection) || !isset($selection['context']) || !is_array($selection['context'])) {
                wp_send_json(array('success' => false, 'reason' => 'invalid-update-worker-context'), 400);
            }
            $failure = null;
            $recorded = !empty($selection['recorded']) || self::queue_update_cache_invalidation($selection['context'], $failure);
            $result = $recorded ? $this->retry_update_cache_invalidation($selection['context'])
                : $this->run_unrecorded_update_cache_invalidation($selection['context']);
            if ($failure) { self::record_update_site_dispatch_failure(array_merge($failure,
                array('stage' => 'queue', 'blog_id' => get_current_blog_id(), 'durable' => $recorded))); }
        }
        wp_send_json(array('worker' => 'ultracache-update-cache', 'success' => !empty($result['success']), 'pending' => $result['pending'] ?? null,
            'cacheCleared' => !empty($result['cacheCleared']), 'workSuccess' => $result['workSuccess'] ?? ($result['success'] ?? false),
            'durable' => $result['durable'] ?? null, 'progressSaved' => $result['progressSaved'] ?? null,
            'reason' => (string) ($result['reason'] ?? '')));
    }

    /** Diagnostics must not cancel work already queued for independent sites. */
    private static function record_update_site_dispatch_failure(array $failure)
    {
        if (!class_exists('Ultra_Cache_Error_History')) { return; }
        try {
            $stage = (string) $failure['stage'];
            $durable = !empty($failure['durable']);
            $message = 'queue' === $stage
                ? ($durable ? 'Post-update work was saved, but its retry setup needs attention.' : 'Post-update work was attempted; its automatic-retry record could not be confirmed.')
                : ('dispatch' === $stage ? ($durable ? 'Post-update worker dispatch failed; its saved work remains available for retry.' : 'Post-update worker dispatch failed and its work could not be saved for automatic retry.')
                    : 'Post-update site discovery failed; already queued sites continue independently.');
            Ultra_Cache_Error_History::record('update_cache', 'site_update_' . $stage . '_failed', $message,
                array('stage' => $stage, 'detail' => wp_json_encode($failure)));
        } catch (Throwable $ignored) {
            // The original failure is independent of delivery to Error History.
        }
    }

    /** Persist work before consuming the successful-upgrade evidence. */
    private static function queue_update_cache_invalidation(array $context, &$failure = null)
    {
        $failure = null;
        $recorded = false;
        try {
            $id = wp_generate_uuid4();
            $result = ultracache_mutate_state_record('ultracache_state:update_cache_invalidation', static function ($current) use ($id, $context) {
                return array('pending' => true, 'id' => $id, 'context' => $context,
                    'generation' => 1 + (int) ($current['generation'] ?? 0), 'localDone' => false, 'warmDone' => false,
                    'external' => array(), 'attempts' => 0, 'nextAt' => time(), 'queuedAt' => time());
            }, 5, array());
            global $wpdb;
            if (empty($result['success'])) {
                $failure = array('reason' => (string) ($result['reason'] ?? 'state_write_failed'),
                    'message' => (string) ($result['error'] ?? '') ?: (string) ($wpdb->last_error ?: 'Could not persist update work.'));
                return false;
            }
            $recorded = true;
            update_option('ultracache_update_purge_pending', $id, true);
            $hint_error = (string) $wpdb->last_error;
            $scheduled = self::schedule_update_cache_invalidation_retry(time() + 60);
            if (get_option('ultracache_update_purge_pending') !== $id) {
                $failure = array('reason' => 'hint_write_failed', 'message' => $hint_error ?: 'Could not persist the update scheduling hint.');
            }
            if (is_wp_error($scheduled) || false === $scheduled) {
                $message = is_wp_error($scheduled) ? $scheduled->get_error_message() : 'Could not schedule automatic update retry.';
                $failure = array('reason' => 'retry_schedule_failed',
                    'message' => ($failure ? $failure['message'] . ' ' : '') . $message);
            }
            return true;
        } catch (Throwable $error) {
            $failure = array('reason' => $recorded ? 'retry_setup_exception' : 'state_write_exception', 'message' => $error->getMessage());
            return $recorded;
        }
    }

    private static function schedule_update_cache_invalidation_retry($when)
    {
        if (!wp_next_scheduled('ultracache_retry_update_purge')) {
            return wp_schedule_single_event(max(time() + 1, (int) $when), 'ultracache_retry_update_purge', array(), true);
        }
        return true;
    }

    /** Recover a missing cron event without scanning the work table on every request. */
    public function maybe_schedule_update_cache_invalidation_retry()
    {
        if (get_option('ultracache_update_purge_pending', false)) {
            self::schedule_update_cache_invalidation_retry(time() + 60);
        }
    }

    private function get_update_cache_invalidation_engine()
    {
        return class_exists('Ultra_Cache_Engine') ? Ultra_Cache_Engine::get_instance() : null;
    }

    /** Conditional hint deletion cannot erase a newer update's wakeup hint. */
    private static function clear_update_cache_invalidation_hint($value)
    {
        global $wpdb;
        if (false === $value) { return; }
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s',
            $wpdb->options, 'ultracache_update_purge_pending', maybe_serialize($value)));
        foreach (array('ultracache_update_purge_pending', 'alloptions', 'notoptions') as $key) { wp_cache_delete($key, 'options'); }
    }

    /** Keep absence distinct from a failed observation of required pending work. */
    private static function read_update_cache_invalidation_record_checked()
    {
        try {
            return ultracache_get_state_record_checked('ultracache_state:update_cache_invalidation');
        } catch (Throwable $error) {
            return array('success' => false, 'found' => false, 'state' => array(),
                'reason' => 'state_read_exception', 'error' => $error->getMessage());
        }
    }

    /** Report unread pending work without acknowledging it or deleting its hint. */
    private static function pending_update_cache_read_failure(array $read)
    {
        // Preserve the original cause before retry scheduling or History runs SQL.
        $result = array('success' => false, 'pending' => null, 'durable' => null,
            'cacheCleared' => false, 'workSuccess' => false, 'reason' => 'state-read-failed',
            'stateReadReason' => (string) ($read['reason'] ?? 'read_failed'),
            'error' => (string) ($read['error'] ?? ''));
        try {
            $scheduled = self::schedule_update_cache_invalidation_retry(time() + 60);
            $result['retryScheduled'] = true === $scheduled;
            if (is_wp_error($scheduled)) {
                $result['retryScheduleError'] = $scheduled->get_error_message();
            } elseif (false === $scheduled) {
                $result['retryScheduleError'] = 'Automatic post-update retry could not be scheduled.';
            }
        } catch (Throwable $retry_error) {
            $result['retryScheduled'] = false;
            $result['retryScheduleError'] = $retry_error->getMessage();
        }
        try {
            $details = array('state' => 'ultracache_state:update_cache_invalidation',
                'reason' => $result['stateReadReason'], 'error' => $result['error'],
                'retryScheduled' => $result['retryScheduled']);
            if (isset($result['retryScheduleError'])) { $details['retryScheduleError'] = $result['retryScheduleError']; }
            $detail = wp_json_encode($details);
            if (!is_string($detail)) {
                $result['historyDetailEncodingError'] = json_last_error_msg();
                $detail = 'JSON detail encoding failed: ' . $result['historyDetailEncodingError']
                    . "\n" . var_export($details, true);
            }
            if (!class_exists('Ultra_Cache_Error_History')) {
                $result['historyError'] = 'Error History is unavailable.';
            } elseif (!Ultra_Cache_Error_History::record('update_cache', 'pending_state_read_failed',
                __('Could not read pending post-update work.', 'ultracache') . ' '
                    . ('' !== $result['error'] ? $result['error'] : $result['stateReadReason']),
                array('stage' => 'state-read', 'detail' => $detail))) {
                $result['historyError'] = (string) Ultra_Cache_Error_History::get_record_error();
            }
        } catch (Throwable $history_error) {
            // A diagnostic failure cannot change the unread job's actual cause.
            $result['historyError'] = $history_error->getMessage();
        }
        return $result;
    }

    /** Recorded progress supports retries; it does not authorize selected effects. */
    public function retry_update_cache_invalidation($context = null)
    {
        $context = is_array($context) ? $context : null;
        $owner = wp_generate_uuid4();
        $locked = false;
        $result = null;
        $job = array();
        $failures = array();
        try {
            try {
                $locked = ultracache_acquire_lock('ultracache_update_purge_worker', $owner, 300);
            } catch (Throwable $error) {
                if (null === $context) { throw $error; }
                // This event already supplies the selected work. A failed retry
                // lease does not remove its real record or prevent its effects.
                $failures[] = array('stage' => 'worker-acquire', 'message' => $error->getMessage());
            }
            if (!$locked && null === $context) {
                return array('success' => false, 'pending' => true, 'reason' => 'worker-busy');
            }
            $hint = get_option('ultracache_update_purge_pending', false);
            $read = self::read_update_cache_invalidation_record_checked();
            $state = !empty($read['success']) && !empty($read['found']) ? $read['state'] : array();
            if (empty($read['success'])) {
                if (null === $context) { return self::pending_update_cache_read_failure($read); }
                // The trusted event still supplies independent selected effects.
                $result = $this->run_unrecorded_update_cache_invalidation($context);
                $result['pending'] = null;
                $result['durable'] = null;
                $result['stateReadReason'] = (string) ($read['reason'] ?? 'read_failed');
                $result['stateReadError'] = (string) ($read['error'] ?? '');
                $failures[] = array('stage' => 'state-read', 'reason' => $result['stateReadReason'],
                    'message' => $result['stateReadError']);
                self::record_update_progress_failures($failures, $result, 'unrecorded');
                return $result;
            }
            global $wpdb;
            if (empty($state) && null !== $context) {
                $cause = (string) ($wpdb->last_error ?: 'The recorded update state is unavailable.');
                $result = $this->run_unrecorded_update_cache_invalidation($context);
                $failures[] = array('stage' => 'state-read', 'message' => $cause);
                self::record_update_progress_failures($failures, $result, 'unrecorded');
                return $result;
            }
            $job = (array) ($state['payload'] ?? array());
            if (empty($job['pending'])) {
                self::clear_update_cache_invalidation_hint($hint);
                return array('success' => true, 'pending' => false, 'skipped' => true);
            }
            $checkpoint = static function (array $current_job, $stage) use (&$state, &$failures) {
                try {
                    $saved = ultracache_compare_and_swap_state_record('ultracache_state:update_cache_invalidation', $state['revision'], $current_job, $state['incarnation']);
                    if (!empty($saved['success'])) { $state = $saved['state']; }
                    else { $failures[] = array('stage' => $stage, 'reason' => (string) ($saved['reason'] ?? 'progress-write-failed'),
                        'message' => (string) ($saved['error'] ?? '')); }
                } catch (Throwable $error) {
                    $failures[] = array('stage' => $stage, 'reason' => 'progress_exception', 'message' => $error->getMessage());
                }
            };
            $result = $this->perform_update_cache_invalidation($job, $checkpoint, true);
            $job['attempts'] = min(1000000, 1 + (int) ($job['attempts'] ?? 0));
            $job['pending'] = empty($result['success']);
            $result['pending'] = $job['pending'];
            $result['durable'] = true;
            $job['lastResult'] = $result;
            $job['updatedAt'] = time();
            $job['nextAt'] = $job['pending'] ? time() + min(3600, 30 * (2 ** min(7, $job['attempts']))) : 0;
            $saved = ultracache_compare_and_swap_state_record('ultracache_state:update_cache_invalidation', $state['revision'], $job, $state['incarnation']);
            if (empty($saved['success'])) {
                $failures[] = array('stage' => 'completion', 'reason' => (string) ($saved['reason'] ?? 'progress-write-failed'),
                    'message' => (string) ($saved['error'] ?? ''));
                $result['success'] = false;
                $result['pending'] = isset($saved['state']['payload']['pending']) ? (bool) $saved['state']['payload']['pending']
                    : ('missing' === ($saved['reason'] ?? '') ? false : null);
                $result['reason'] = 'write_failed' === ($saved['reason'] ?? '') ? 'progress-save-failed' : 'job-changed';
                $result['progressSaved'] = false;
                self::record_update_progress_failures($failures, $result, (string) $job['id']);
                return $result;
            }
            $result['progressSaved'] = true;
            if ($job['pending']) { self::schedule_update_cache_invalidation_retry($job['nextAt']); }
            else { self::clear_update_cache_invalidation_hint((string) $job['id']); }
            self::record_update_progress_failures($failures, $result, (string) $job['id']);
            return $result;
        } catch (Throwable $error) {
            if (!is_array($result) && null !== $context) {
                $result = $this->run_unrecorded_update_cache_invalidation($context);
            } elseif (!is_array($result)) {
                $result = array('success' => false, 'pending' => null, 'cacheCleared' => false, 'workSuccess' => false);
            } else {
                $result['success'] = false;
                $result['pending'] = null;
                $result['durable'] = null;
                $current_read = self::read_update_cache_invalidation_record_checked();
                if (!empty($current_read['success'])) {
                    $current = !empty($current_read['found']) ? $current_read['state'] : array();
                    $result['pending'] = !empty($current['payload']['pending']);
                    $result['durable'] = !empty($current);
                } else {
                    $result['stateReadReason'] = (string) ($current_read['reason'] ?? 'read_failed');
                    $result['stateReadError'] = (string) ($current_read['error'] ?? '');
                    $failures[] = array('stage' => 'state-read-recovery', 'reason' => $result['stateReadReason'],
                        'message' => $result['stateReadError']);
                }
            }
            $result['reason'] = 'progress-exception';
            $result['progressSaved'] = false;
            $failures[] = array('stage' => 'progress', 'message' => $error->getMessage());
            self::record_update_progress_failures($failures, $result, (string) ($job['id'] ?? 'unrecorded'));
            return $result;
        } finally {
            try { ultracache_release_lock('ultracache_update_purge_worker', $owner); }
            catch (Throwable $error) {
                self::record_update_progress_failures(array(array('stage' => 'worker-release', 'message' => $error->getMessage())),
                    is_array($result) ? $result : array(), (string) ($job['id'] ?? 'unrecorded'));
            }
        }
    }

    /** Execute selected effects; optional progress callbacks never grant permission. */
    private function perform_update_cache_invalidation(array &$job, $checkpoint = null, $durable = true)
    {
        $result = array('success' => false, 'pending' => true);
        $local_already_done = !empty($job['localDone']);
        try {
            if (empty($job['localDone'])) {
                // A real local retry resets the warm queue and removes HTML
                // again. Restart its selected warm plan after this attempt.
                $job['warmDone'] = false;
                try {
                    $engine = $this->get_update_cache_invalidation_engine();
                    $job['localDone'] = $engine && (bool) $engine->purge_frontend_cache_after_update((array) ($job['context'] ?? array()));
                    if ($engine && method_exists($engine, 'get_last_update_purge_result')) {
                        $result['local'] = $engine->get_last_update_purge_result();
                    }
                } catch (Throwable $error) {
                    $job['localDone'] = false;
                    $result['message'] = $error->getMessage();
                }
                if ($job['localDone']) {
                    if ($checkpoint) { $checkpoint($job, 'local'); }
                } else {
                    $result['reason'] = 'local-purge-failed';
                    self::record_update_cache_invalidation_failure('local-purge', $result, (string) $job['id'], $durable);
                }
            }
            // Healthy pages can warm even if another HTML file or CSS manifest
            // could not be cleared. Keep the real local failure pending.
            if (empty($job['warmDone'])) {
                try {
                    $warm = self::maybe_start_cron_warmup_after_purge('manual_purge', false);
                    $warm = is_array($warm) ? $warm : array('success' => true === $warm);
                } catch (Throwable $error) {
                    $warm = array('success' => false, 'reason' => 'warm-start-exception', 'message' => $error->getMessage());
                }
                $job['warm'] = array_intersect_key($warm, array_flip(array('success', 'skipped', 'deferred', 'reason', 'message')));
                $job['warmDone'] = !empty($warm['success']) || !empty($warm['skipped']);
                if ($checkpoint) { $checkpoint($job, 'warm'); }
                if (!$job['warmDone'] && empty($warm['deferred'])) {
                    self::record_update_cache_invalidation_failure('warm-start', $job['warm'], (string) $job['id'], $durable);
                }
            }
            // Attempt selected external layers even when a local file could not
            // be removed. A new local purge attempt needs fresh external requests:
            // an earlier acknowledgement may precede the actual origin clearing.
            $job['external'] = $this->flush_external_page_caches_after_update($local_already_done ? (array) ($job['external'] ?? array()) : array());
            $result['success'] = !empty($job['localDone']) && !empty($job['warmDone']);
            foreach ($job['external'] as $name => $outcome) {
                if (empty($outcome['success'])) {
                    $result['success'] = false;
                    self::record_update_cache_invalidation_failure('external-' . $name, $outcome, (string) $job['id'], $durable);
                }
            }
        } catch (Throwable $error) {
            $result['reason'] = 'invalidation-exception';
            $result['message'] = $error->getMessage();
            self::record_update_cache_invalidation_failure('invalidation', $result, (string) ($job['id'] ?? ''), $durable);
        }
        $result['cacheCleared'] = !empty($job['localDone']);
        $result['workSuccess'] = !empty($result['success']);
        $result['warm'] = (array) ($job['warm'] ?? array());
        $result['external'] = (array) ($job['external'] ?? array());
        return $result;
    }

    /** Attempt the trusted update directly when its queue cannot be written. */
    private function run_unrecorded_update_cache_invalidation(array $context)
    {
        $job = array('id' => 'unrecorded-' . wp_generate_uuid4(), 'context' => $context,
            'localDone' => false, 'warmDone' => false, 'external' => array());
        $result = $this->perform_update_cache_invalidation($job, null, false);
        $result['pending'] = false;
        $result['durable'] = false;
        $result['progressSaved'] = false;
        return $result;
    }

    private static function record_update_progress_failures(array $failures, array $result, $job_id)
    {
        if (!$failures || !class_exists('Ultra_Cache_Error_History')) { return; }
        try {
            Ultra_Cache_Error_History::record('update_cache', 'update_progress_failed',
                'Post-update cache work was attempted, but some progress could not be saved.',
                array('job_id' => (string) $job_id, 'stage' => 'progress',
                    'detail' => wp_json_encode(array('failures' => $failures, 'cacheCleared' => !empty($result['cacheCleared']),
                        'workSuccess' => !empty($result['workSuccess'])))), array(), 'update-progress:' . $job_id);
        } catch (Throwable $ignored) { /* Actual effects do not depend on diagnostics. */ }
    }

    /**
     * Return active plugins that completed successfully in this update operation.
     *
     * @param array $hook_extra Upgrader context.
     * @return string[]
     */
    private static function get_successfully_updated_active_plugins(array $hook_extra)
    {
        if (!function_exists('is_plugin_active')) {
            $plugin_api = ultracache_wordpress_admin_include_path('plugin.php');
            if ('' !== $plugin_api) {
                require_once $plugin_api;
            }
        }

        $candidates = self::get_upgrader_item_list($hook_extra, 'plugin', 'plugins');
        $active = array();

        foreach ($candidates as $candidate) {
            $plugin = self::normalize_updated_plugin_basename($candidate);
            if ('' === $plugin || empty(self::$successful_upgrader_items['plugin'][$plugin])) {
                continue;
            }

            if (function_exists('is_plugin_active') && is_plugin_active($plugin)) {
                $active[$plugin] = $plugin;
            }
        }

        return array_values($active);
    }

    /**
     * Return active parent/child themes that completed successfully.
     *
     * @param array $hook_extra Upgrader context.
     * @return string[]
     */
    private static function get_successfully_updated_active_themes(array $hook_extra)
    {
        $stylesheet = self::normalize_updated_theme_slug(get_stylesheet());
        $template = self::normalize_updated_theme_slug(get_template());
        $active_slugs = array_filter(array($stylesheet, $template));
        $candidates = self::get_upgrader_item_list($hook_extra, 'theme', 'themes');
        $active = array();

        foreach ($candidates as $candidate) {
            $theme = self::normalize_updated_theme_slug($candidate);
            if ('' === $theme || empty(self::$successful_upgrader_items['theme'][$theme])) {
                continue;
            }

            if (in_array($theme, $active_slugs, true)) {
                $active[$theme] = $theme;
            }
        }

        return array_values($active);
    }

    /**
     * Read singular and bulk updater item fields through one normalized list.
     *
     * @param array  $hook_extra Upgrader context.
     * @param string $single_key Singular field.
     * @param string $bulk_key   Bulk field.
     * @return array
     */
    private static function get_upgrader_item_list(array $hook_extra, $single_key, $bulk_key)
    {
        $items = array();

        if (!empty($hook_extra[$bulk_key]) && is_array($hook_extra[$bulk_key])) {
            $items = $hook_extra[$bulk_key];
        } elseif (!empty($hook_extra[$single_key]) && is_scalar($hook_extra[$single_key])) {
            $items = array($hook_extra[$single_key]);
        }

        return array_values(array_filter($items, 'is_scalar'));
    }

    /**
     * Normalize a plugin basename supplied by WordPress core.
     *
     * @param mixed $plugin Plugin basename.
     * @return string
     */
    private static function normalize_updated_plugin_basename($plugin)
    {
        if (!is_scalar($plugin)) {
            return '';
        }

        $plugin = ltrim(wp_normalize_path((string) $plugin), '/');
        if ('' === $plugin || false !== strpos($plugin, '../') || !preg_match('/\.php$/i', $plugin)) {
            return '';
        }

        return plugin_basename($plugin);
    }

    /**
     * Normalize a theme directory slug supplied by WordPress core.
     *
     * @param mixed $theme Theme slug.
     * @return string
     */
    private static function normalize_updated_theme_slug($theme)
    {
        if (!is_scalar($theme)) {
            return '';
        }

        $theme = trim(wp_normalize_path((string) $theme), '/');
        if ('' === $theme || false !== strpos($theme, '../')) {
            return '';
        }

        return strtolower(basename($theme));
    }

    /**
     * Remove request-local success records after the corresponding completion hook.
     *
     * @param string $type       Update type.
     * @param array  $hook_extra Upgrader context.
     * @return void
     */
    private static function clear_tracked_upgrader_items($type, array $hook_extra)
    {
        if (!in_array($type, array('plugin', 'theme'), true)) {
            return;
        }

        $single_key = $type;
        $bulk_key = $type . 's';
        foreach (self::get_upgrader_item_list($hook_extra, $single_key, $bulk_key) as $item) {
            $normalized = 'plugin' === $type
                ? self::normalize_updated_plugin_basename($item)
                : self::normalize_updated_theme_slug($item);
            if ('' !== $normalized) {
                unset(self::$successful_upgrader_items[$type][$normalized]);
            }
        }
    }

    /**
     * Flush only configured external full-page caches after an update purge.
     * Object cache, APCu, and OPcache are intentionally excluded.
     *
     * @return array<string,array<string,mixed>> Declared integration acknowledgments.
     */
    private function flush_external_page_caches_after_update(array $completed = array())
    {
        $settings = self::get_dashboard_settings();

        $native_litespeed_enabled = method_exists(__CLASS__, 'is_native_litespeed_html_cache_enabled')
            && self::is_native_litespeed_html_cache_enabled();
        $requests = array();
        if ($native_litespeed_enabled || !empty($settings['flushAllIncludeLiteSpeed'])) {
            $requests['litespeed'] = function () use ($native_litespeed_enabled) {
                return $native_litespeed_enabled
                    ? $this->handle_litespeed_after_purge_all(array('scope' => 'update'))
                    : self::flush_litespeed_cache();
            };
        }
        if (!empty($settings['flushAllIncludeVarnish'])) {
            $requests['varnish'] = function () { return $this->handle_varnish_after_purge_all(array('scope' => 'update')); };
        }
        $results = array();
        foreach ($requests as $name => $request) {
            if (!empty($completed[$name]['success'])) {
                $results[$name] = $completed[$name];
                continue;
            }
            try {
                $outcome = $request();
                $results[$name] = is_array($outcome) ? $outcome : array('success' => true === $outcome);
            } catch (Throwable $error) {
                // One failed transport must not suppress the other selected layers.
                $results[$name] = array('success' => false, 'reason' => 'transport-exception', 'message' => $error->getMessage());
            }
        }
        return $results;
    }

    private static function record_update_cache_invalidation_failure($stage, array $outcome, $job_id, $durable = true)
    {
        if (!class_exists('Ultra_Cache_Error_History')) { return; }
        try {
            Ultra_Cache_Error_History::record('update_cache', 'update_phase_failed',
                $durable ? 'A post-update cache operation failed; its recorded work is available for retry.'
                    : 'A post-update cache operation failed and could not be saved for automatic retry.',
                array('stage' => (string) $stage, 'job_id' => (string) $job_id, 'detail' => wp_json_encode($outcome)));
        } catch (Throwable $ignored) {
            // A diagnostic failure cannot cancel independent invalidation or warming.
        }
    }

}
