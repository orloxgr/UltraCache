<?php
/**
 * Ultra Cache Media Background Queue Trait for UltraCache media converter.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Background_Queue_Trait
{

		/** Whether the current request registered a post-response media dispatch. */
		private $background_generation_dispatch_registered = false;
		private $background_generation_pending_sources = array();

		/** Context attached to the current request's deferred media dispatch. */
		private $background_generation_dispatch_context = 'queue';

		/** Per-request positive cache for an active dashboard media session. */
		private $manual_media_conversion_active_for_request = null;

		/**
		 * Retire the ambiguous legacy pause record and return the current pause record.
		 *
		 * The v1 option only stored a boolean-like administrator reason. It could not
		 * prove that a current administrator action created the pause, so it is not
		 * authoritative under the v2 contract.
		 *
		 * @return array<string,mixed>
		 */
		private function get_media_background_pause_record() {
			if (false !== get_option(self::MEDIA_BACKGROUND_PAUSED_LEGACY_OPTION, false)) {
				delete_option(self::MEDIA_BACKGROUND_PAUSED_LEGACY_OPTION);
			}

			// Stop must become visible between physical files in an already running
			// worker, including when WordPress cached the previously absent option.
			global $wpdb;
			$stored = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::MEDIA_BACKGROUND_PAUSED_OPTION));
			if ('' !== $wpdb->last_error) {
				Ultra_Cache_Error_History::record('media_queue', 'pause_read_failed', $wpdb->last_error, array('stage' => 'background_control'));
			}
			$state = null === $stored ? array() : maybe_unserialize($stored);
			if (!is_array($state)) {
				delete_option(self::MEDIA_BACKGROUND_PAUSED_OPTION);
				return array();
			}

			if ('repeated_stale_workers' === (string) ($state['reason'] ?? '')) {
				delete_option(self::MEDIA_BACKGROUND_PAUSED_OPTION);
				delete_option(self::MEDIA_STALE_WORKER_STATE_OPTION);
				return array();
			}

			$valid = !empty($state['paused'])
				&& self::MEDIA_BACKGROUND_PAUSE_SCHEMA_VERSION === absint($state['schemaVersion'] ?? 0)
				&& 'administrator_control' === sanitize_key((string) ($state['source'] ?? ''))
				&& '' !== sanitize_text_field((string) ($state['pauseId'] ?? ''))
				&& absint($state['requestedAt'] ?? 0) > 0
				&& absint($state['actorUserId'] ?? 0) > 0;

			if (!$valid) {
				if (!empty($state)) {
					delete_option(self::MEDIA_BACKGROUND_PAUSED_OPTION);
				}
				return array();
			}

			return $state;
		}


		/**
		 * Return whether an administrator has paused all media generation work.
		 *
		 * @return bool
		 */
		public function is_media_background_work_paused() {
			$state = $this->get_media_background_pause_record();
			return !empty($state['paused']);
		}

		/** Retire the obsolete automatic circuit state after explicit Resume/Retry. */
		private function clear_media_stale_worker_state() {
			delete_option(self::MEDIA_STALE_WORKER_STATE_OPTION);
		}

		/** Return the explicit administrator media-generation pause state. */
		public function get_media_background_work_state() {
			$state = $this->get_media_background_pause_record();
			return array(
				'backgroundPaused' => !empty($state['paused']),
				'backgroundPausedAt' => absint($state['requestedAt'] ?? ($state['updatedAt'] ?? 0)),
				'backgroundPauseReason' => sanitize_key((string) ($state['reason'] ?? '')),
				'backgroundPauseMessage' => (string) ($state['message'] ?? ''),
				'backgroundPauseContractVersion' => absint($state['schemaVersion'] ?? 0),
				'backgroundPauseSource' => sanitize_key((string) ($state['source'] ?? '')),
				'backgroundPauseId' => sanitize_text_field((string) ($state['pauseId'] ?? '')),
				'backgroundPauseActorUserId' => absint($state['actorUserId'] ?? 0),
			);
		}

		/**
		 * Return the lifetime of an exclusive dashboard media-conversion session.
		 *
		 * The session is renewed by every dashboard conversion request. Its expiry
		 * prevents an abandoned browser tab from disabling background work forever.
		 *
		 * @return int
		 */
		private function get_manual_media_conversion_session_ttl() {
			$ttl = (int) apply_filters('ultracache_media_manual_conversion_session_ttl', 300);
			return max(120, min(900, $ttl));
		}

		/**
		 * Normalize a dashboard media-session owner token.
		 *
		 * @param string $token Candidate token.
		 * @return string
		 */
		private function normalize_manual_media_conversion_token($token) {
			$token = trim(sanitize_text_field((string) $token));
			if ('' === $token || strlen($token) > 64 || 1 !== preg_match('/^[A-Za-z0-9-]+$/', $token)) {
				return '';
			}
			return $token;
		}

		/**
		 * Read the current exclusive dashboard media-conversion session.
		 *
		 * @return array<string,mixed>
		 */
		public function get_manual_media_conversion_state() {
			$lock = function_exists('ultracache_get_lock')
				? ultracache_get_lock(self::MEDIA_MANUAL_CONVERSION_LOCK)
				: array();
			$active = !empty($lock['token']) && empty($lock['expired']);
			return array(
				'manualSessionActive'    => $active,
				'manualSessionStartedAt' => $active ? max(0, (int) ($lock['acquiredAt'] ?? 0)) : 0,
				'manualSessionExpiresAt' => $active ? max(0, (int) ($lock['expiresAt'] ?? 0)) : 0,
			);
		}

		/**
		 * Return whether an exclusive dashboard media-conversion session is active.
		 *
		 * @return bool
		 */
		public function is_manual_media_conversion_active() {
			if (true === $this->manual_media_conversion_active_for_request) {
				return true;
			}
			$state = $this->get_manual_media_conversion_state();
			$active = !empty($state['manualSessionActive']);
			if ($active) {
				$this->manual_media_conversion_active_for_request = true;
			}
			return $active;
		}

		/**
		 * Confirm dashboard media-session ownership.
		 *
		 * @param string $token Owner token.
		 * @return bool
		 */
		public function owns_manual_media_conversion_session($token) {
			$token = $this->normalize_manual_media_conversion_token($token);
			if ('' === $token || !function_exists('ultracache_get_lock')) {
				return false;
			}
			$lock = ultracache_get_lock(self::MEDIA_MANUAL_CONVERSION_LOCK);
			return !empty($lock['token'])
				&& empty($lock['expired'])
				&& hash_equals((string) $lock['token'], $token);
		}

		/**
		 * Start or resume one exclusive dashboard media-conversion session.
		 *
		 * Existing background workers may finish the physical file already inside an
		 * encoder, but their dispatcher is invalidated and no following unit can start.
		 *
		 * @param string $preferred_token Optional token restored from a saved dashboard job.
		 * @param string $work_id Existing workflow identity, independent of browser storage.
		 * @return array<string,mixed>
		 */
		public function begin_manual_media_conversion_session($preferred_token = '', $work_id = '') {
			if ($this->is_media_background_work_paused()) {
				$background_state = $this->get_media_background_work_state();
				return array_merge(
					array(
						'success' => false,
						'reason'  => 'background_paused',
						'message' => (string) ($background_state['backgroundPauseMessage'] ?? __('Media generation is paused by an administrator.', 'ultracache')),
					),
					$this->get_manual_media_conversion_state(),
					$background_state
				);
			}

			$this->recover_abandoned_media_queue_claims();
			if ($this->is_media_background_work_paused()) {
				$background_state = $this->get_media_background_work_state();
				return array_merge(
					array(
						'success' => false,
						'reason'  => 'background_paused',
						'message' => (string) ($background_state['backgroundPauseMessage'] ?? __('Media generation is paused by an administrator.', 'ultracache')),
					),
					$this->get_manual_media_conversion_state(),
					$background_state
				);
			}

			if (!function_exists('ultracache_acquire_lock') || !function_exists('ultracache_get_lock')) {
				return array(
					'success' => false,
					'reason'  => 'lock_unavailable',
					'message' => __('The dashboard media-conversion lock is unavailable.', 'ultracache'),
				);
			}

			$preferred_token = $this->normalize_manual_media_conversion_token($preferred_token);
			$work_id = sanitize_text_field((string) $work_id);
			$current = ultracache_get_lock(self::MEDIA_MANUAL_CONVERSION_LOCK);
			if (!empty($current['token']) && empty($current['expired'])) {
				$same_work = '' !== $work_id && $work_id === (string) ($current['payload']['work_id'] ?? '');
				if ($same_work || ('' !== $preferred_token && hash_equals((string) $current['token'], $preferred_token))) {
					return $this->renew_manual_media_conversion_session((string) $current['token'], $work_id);
				}
				return array_merge(
					array(
						'success' => false,
						'reason'  => 'manual_session_active',
						'message' => __('Another dashboard media conversion is already running.', 'ultracache'),
					),
					$this->get_manual_media_conversion_state()
				);
			}

			$token = '' !== $preferred_token ? $preferred_token : wp_generate_uuid4();
			$ttl = $this->get_manual_media_conversion_session_ttl();
			$payload = array(
				'context'     => 'dashboard',
				'work_id'     => $work_id,
				'acquired_at' => time(),
				'user_id'     => get_current_user_id(),
				'request_uri' => isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '',
			);
			if (!ultracache_acquire_lock(self::MEDIA_MANUAL_CONVERSION_LOCK, $token, $ttl, $payload)) {
				return array_merge(
					array(
						'success' => false,
						'reason'  => 'manual_session_active',
						'message' => __('Another dashboard media conversion is already running.', 'ultracache'),
					),
					$this->get_manual_media_conversion_state()
				);
			}

			$this->manual_media_conversion_active_for_request = true;
			$this->background_generation_dispatch_registered = false;
			ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
			$dispatcher = ultracache_get_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK);
			if (!empty($dispatcher['token'])) {
				$this->release_background_generation_dispatch_lock((string) $dispatcher['token']);
			}
			// Recovery watchdog for an abandoned browser tab. Normal completion releases
			// the session and starts the background dispatcher immediately.
			ultracache_schedule_owned_event(time() + $ttl + 15, self::BACKGROUND_QUEUE_HOOK);

			return array_merge(
				array(
					'success' => true,
					'token'   => $token,
					'recoveryScheduled' => (bool) wp_next_scheduled(self::BACKGROUND_QUEUE_HOOK),
					'recoveryAt' => (int) wp_next_scheduled(self::BACKGROUND_QUEUE_HOOK),
				),
				$this->get_manual_media_conversion_state(),
				$this->get_manual_media_handoff_state()
			);
		}

		/** A reserved manual session stops new background units while its owner drains. */
		private function get_manual_media_handoff_state() {
			$process = ultracache_get_lock(self::MEDIA_QUEUE_PROCESS_LOCK, true);
			$pending = $this->get_media_queue_processing_count() > 0 || $this->media_queue_process_lock_active($process);
			return array('handoffPending' => $pending, 'reason' => $pending ? 'background_worker_draining' : '',
				'message' => $pending ? __('Waiting for the current image to finish. Manual conversion has priority; no new background item will start.', 'ultracache') : '');
		}

		/**
		 * Renew an owner-held dashboard media-conversion session.
		 *
		 * @param string $token Owner token.
		 * @param string $work_id Optional workflow identity to associate with this owner.
		 * @return array<string,mixed>
		 */
		public function renew_manual_media_conversion_session($token, $work_id = '') {
			$token = $this->normalize_manual_media_conversion_token($token);
			$current = '' !== $token && function_exists('ultracache_get_lock') ? ultracache_get_lock(self::MEDIA_MANUAL_CONVERSION_LOCK) : array();
			if (empty($current['token']) || !empty($current['expired']) || !hash_equals((string) $current['token'], $token) || !function_exists('ultracache_renew_lock')) {
				return array_merge(
					array(
						'success' => false,
						'reason'  => 'manual_session_lost',
						'message' => __('The dashboard media-conversion session expired or changed owner.', 'ultracache'),
					),
					$this->get_manual_media_conversion_state()
				);
			}

			$ttl = $this->get_manual_media_conversion_session_ttl();
			// Polls and renewals must retain the identity acquired for this work.
			// Use the existing lease write; no auxiliary recovery record is required.
			$payload = array_merge((array) ($current['payload'] ?? array()), array(
				'context' => 'dashboard', 'renewed_at' => time(), 'user_id' => get_current_user_id(),
			));
			if ('' !== (string) $work_id) { $payload['work_id'] = sanitize_text_field((string) $work_id); }
			$renewed = ultracache_renew_lock(
				self::MEDIA_MANUAL_CONVERSION_LOCK,
				$token,
				$ttl,
				$payload
			);
			if ($renewed) {
				$this->manual_media_conversion_active_for_request = true;
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				ultracache_schedule_owned_event(time() + $ttl + 15, self::BACKGROUND_QUEUE_HOOK);
			}
			return array_merge(
				array(
					'success' => $renewed,
					'token'   => $renewed ? $token : '',
					'recoveryScheduled' => $renewed && (bool) wp_next_scheduled(self::BACKGROUND_QUEUE_HOOK),
					'recoveryAt' => $renewed ? (int) wp_next_scheduled(self::BACKGROUND_QUEUE_HOOK) : 0,
					'reason'  => $renewed ? '' : 'manual_session_lost',
					'message' => $renewed ? '' : __('The dashboard media-conversion session could not be renewed.', 'ultracache'),
				),
				$this->get_manual_media_conversion_state(),
				$renewed ? $this->get_manual_media_handoff_state() : array()
			);
		}

		/**
		 * End an owner-held dashboard media-conversion session and resume background work.
		 *
		 * @param string $token Owner token.
		 * @return array<string,mixed>
		 */
		public function end_manual_media_conversion_session($token, $resume_background = true) {
			$token = $this->normalize_manual_media_conversion_token($token);
			$state = $this->get_manual_media_conversion_state();
			if (empty($state['manualSessionActive'])) {
				return array_merge(
					array(
						'success'  => true,
						'released' => false,
						'reason'   => '',
					),
					$state
				);
			}

			if ('' === $token || !$this->owns_manual_media_conversion_session($token)) {
				return array_merge(
					array(
						'success'  => false,
						'released' => false,
						'reason'   => 'manual_session_lost',
					),
					$state
				);
			}

			$released = function_exists('ultracache_release_lock')
				&& ultracache_release_lock(self::MEDIA_MANUAL_CONVERSION_LOCK, $token);
			if ($released) {
				$this->manual_media_conversion_active_for_request = null;
				$this->cancel_queued_homepage_media_work($token);
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
			}
			$resumed_background_work = false;
			if ($released && $resume_background && !$this->is_media_background_work_paused()) {
				if (method_exists($this, 'reset_stale_media_queue_items')) {
					$this->recover_abandoned_media_queue_claims();
				}
				$queue_status = $this->get_media_queue_status('best');
				$queue_available = !array_key_exists('enabled', $queue_status) || !empty($queue_status['enabled']);
				$resumable_work = $queue_available && (!empty($queue_status['attachmentPending'])
					|| !empty($queue_status['localAssetPending'])
					|| !empty($queue_status['unitPending'])
					|| !empty($queue_status['unitProcessing'])
					|| !empty($queue_status['unitUnmaterializedParents'])
					|| empty($queue_status['unitCoverageComplete']));
				if ($this->is_background_media_queue_enabled() && $resumable_work) {
					$this->queue_background_generation_dispatch('manual_dashboard_complete');
					$this->schedule_background_generation_queue(15);
					$resumed_background_work = true;
				}
			}

			return array_merge(
				array(
					'success'               => $released,
					'released'              => $released,
					'resumedBackgroundWork' => $resumed_background_work,
					'reason'                => $released ? '' : 'manual_session_lost',
				),
				$this->get_manual_media_conversion_state()
			);
		}

		/**
		 * Pause or resume every UltraCache media generation entry point.
		 *
		 * The physical image currently inside an encoder cannot be interrupted, but
		 * no subsequent unit can start after the pause becomes visible.
		 *
		 * @param bool $paused Requested pause state.
		 * @return array<string,mixed>
		 */
		public function set_media_background_work_paused($paused, $context = array()) {
			$paused = (bool) $paused;
			$context = is_array($context) ? $context : array();
			$reset_processing = 0;
			// Refresh only at the explicit write boundary; another process may have
			// changed the control since this request first read WordPress options.
			ultracache_invalidate_coordination_option_cache(self::MEDIA_BACKGROUND_PAUSED_OPTION);

			if ($paused) {
				$pause_id = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('uc-media-pause-', true);
				$saved = update_option(
					self::MEDIA_BACKGROUND_PAUSED_OPTION,
					array(
						'schemaVersion' => self::MEDIA_BACKGROUND_PAUSE_SCHEMA_VERSION,
						'paused'        => true,
						'pauseId'       => sanitize_text_field((string) $pause_id),
						'requestedAt'   => time(),
						'updatedAt'     => time(),
						'reason'        => 'administrator',
						'source'        => 'administrator_control',
						'actorUserId'   => absint($context['actorUserId'] ?? get_current_user_id()),
						'requestUri'    => sanitize_text_field((string) ($context['requestUri'] ?? '')),
						'message'       => __('Media generation is paused by an administrator.', 'ultracache'),
					),
					false
				);
				if (!$saved) {
					return $this->media_background_control_write_failure('pause');
				}
				delete_option(self::MEDIA_BACKGROUND_PAUSED_LEGACY_OPTION);
				$this->background_generation_dispatch_registered = false;
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);

				if (function_exists('ultracache_get_lock')) {
					$lock = ultracache_get_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK);
					if (!empty($lock['token'])) {
						$this->release_background_generation_dispatch_lock((string) $lock['token']);
					}
				}

				// Keep the live claim: the current physical file finishes and records
				// its result. The pause is checked before another unit can start.
				$this->invalidate_media_work_summary_cache();
			} else {
				$was_paused = $this->is_media_background_work_paused();
				if (!delete_option(self::MEDIA_BACKGROUND_PAUSED_OPTION) && $was_paused) {
					return $this->media_background_control_write_failure('resume');
				}
				delete_option(self::MEDIA_BACKGROUND_PAUSED_LEGACY_OPTION);
				$this->clear_media_stale_worker_state();
				if (method_exists($this, 'reset_stale_media_queue_items')) {
					$this->recover_abandoned_media_queue_claims();
				}
				if ($this->is_background_media_queue_enabled() && $this->get_media_queue_pending_count('best') > 0) {
					$this->queue_background_generation_dispatch('manual_resume');
				}
			}

			return array_merge(
				array(
					'success'         => true,
					'resetProcessing' => $reset_processing,
					'pending'         => $this->get_media_queue_pending_count('best'),
				),
				$this->get_media_background_work_state()
			);
		}

		private function media_background_control_write_failure($action) {
			global $wpdb;
			$message = $wpdb->last_error ?: __('The media background control could not be saved. Retry the action.', 'ultracache');
			Ultra_Cache_Error_History::record('media_queue', 'background_control_write_failed', $message, array('action' => $action));
			return array('success' => false, 'reason' => 'background_control_write_failed', 'message' => $message);
		}

		public function maybe_generate_avif_on_upload($metadata, $attachment_id) {
			// Pause generation, not discovery: uploads during Stop must remain
			// queued so Resume can run them without a separate library repair.
			if (!$this->is_generate_on_upload_enabled()) {
				return $metadata;
			}

			$attachment_id = absint($attachment_id);
			if ($attachment_id <= 0 || !wp_attachment_is_image($attachment_id)) {
				return $metadata;
			}

			$this->enqueue_attachment_for_background_generation($attachment_id, $metadata);

			return $metadata;
		}

		private function enqueue_attachment_for_background_generation($attachment_id, $metadata = null) {
			$attachment_id = absint($attachment_id);
			if ($attachment_id <= 0) {
				return;
			}

			$this->upsert_media_queue_item($attachment_id, 'best', 'pending', '', 0);
			$created_work = $this->last_media_queue_upsert_created_work();
			// The metadata filter may run before WordPress persists the new sizes.
			$inventory = $this->reconcile_media_queue_units_for_attachment($attachment_id, 'best', false, $metadata);
			if (empty($inventory['success']) || (!$created_work && !( !empty($inventory['parentChanged']) && 'pending' === ($inventory['parentStatus'] ?? '')))) {
				return;
			}
			$this->invalidate_media_work_summary_cache();
			$this->queue_background_generation_dispatch('upload');
		}

		private function dequeue_attachment_from_background_generation($attachment_id) {
			$attachment_id = absint($attachment_id);
			if ($attachment_id <= 0) {
				return;
			}

			global $wpdb;
			$table = $this->get_media_queue_table_name();
			if ($this->media_queue_table_exists()) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache removes rows from its own custom media queue table; queue state must be database-truth and not object-cached.
				$wpdb->delete($table, array('attachment_id' => $attachment_id), array('%d'));
			}
		}

		/**
		 * Defer worker dispatch until after WordPress has completed the response and
		 * page-cache store. PHP shutdown functions registered by the plugin run after
		 * WordPress's shutdown action, preventing the worker from purging a page before
		 * the current request finishes writing that page to cache.
		 *
		 * @param string $context Dispatch source.
		 * @return void
		 */
		private function queue_background_generation_dispatch($context = 'queue') {
			if ($this->background_generation_dispatch_registered) {
				return;
			}
			if (empty($this->background_generation_pending_sources) && ($this->is_media_background_work_paused() || $this->is_manual_media_conversion_active())) {
				return;
			}

			$this->background_generation_dispatch_context = sanitize_key((string) $context);

			$this->background_generation_dispatch_registered = true;
			register_shutdown_function(array($this, 'dispatch_queued_background_generation'));
		}

		/**
		 * Launch the single background dispatcher after the current response ends.
		 *
		 * @return void
		 */
		public function dispatch_queued_background_generation() {
            if ($this->background_generation_pending_sources) {
                fastcgi_finish_request();
                $sources = $this->background_generation_pending_sources;
                $this->background_generation_pending_sources = array();
                $previous_page = $this->media_rewrite_page_url_context;
                try {
                    foreach ($sources as $row) {
                        $this->media_rewrite_page_url_context = $row['page'];
                        try { $this->maybe_queue_missing_local_asset_media($row['url'], $row['source'], $row['format'], $row['reason'], $row['fingerprint']); }
                        catch (Throwable $error) {
                            try {
                                if (!Ultra_Cache_Error_History::record('media_queue', 'post_response_source_failed', $error->getMessage(), array('url' => $row['page'], 'source_url' => $row['url'], 'requested_format' => $row['format']))) {
                                    error_log('UltraCache media admission: ' . $error->getMessage() . ' History: ' . Ultra_Cache_Error_History::get_record_error());
                                }
                            } catch (Throwable $history_error) { error_log('UltraCache media admission: ' . $error->getMessage() . ' History: ' . $history_error->getMessage()); }
                        }
                    }
                } finally { $this->media_rewrite_page_url_context = $previous_page; }
            }
			if ($this->is_media_background_work_paused() || $this->is_manual_media_conversion_active()) {
				$this->background_generation_dispatch_registered = false;
				return;
			}

			if (!$this->background_generation_dispatch_registered) {
				return;
			}

			$this->background_generation_dispatch_registered = false;
			$context = '' !== $this->background_generation_dispatch_context
				? $this->background_generation_dispatch_context
				: 'queue';
			$this->dispatch_background_generation_queue($context);
		}

		/**
		 * Return the dispatcher lock lifetime.
		 *
		 * @param string $context Dispatcher context.
		 * @return int
		 */
		private function get_background_generation_dispatch_lock_ttl($context = 'dispatch') {
			$ttl = (int) apply_filters('ultracache_media_background_dispatch_lock_ttl', self::MEDIA_QUEUE_PROCESSING_TTL, sanitize_key((string) $context));
			return max(30, min(300, $ttl));
		}

		/**
		 * Acquire the single dispatcher lock used by immediate and cron workers.
		 *
		 * @param string $context Dispatcher context.
		 * @return string Owner token, or an empty string when another dispatcher owns the lock.
		 */
		private function acquire_background_generation_dispatch_lock($context = 'dispatch') {
			if (!function_exists('ultracache_acquire_lock')) {
				return '';
			}

			$token = wp_generate_uuid4();
			$ttl   = $this->get_background_generation_dispatch_lock_ttl($context);
			$payload = array(
				'context'     => sanitize_key((string) $context),
				'acquired_at' => time(),
				'request_uri' => isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '',
			);

			return ultracache_acquire_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK, $token, $ttl, $payload) ? $token : '';
		}

		/**
		 * Confirm that a token owns the dispatcher lock.
		 *
		 * @param string $token Owner token.
		 * @return bool
		 */
		private function owns_background_generation_dispatch_lock($token) {
			if ('' === (string) $token || !function_exists('ultracache_get_lock')) {
				return false;
			}

			$lock = ultracache_get_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK);
			return !empty($lock['token'])
				&& empty($lock['expired'])
				&& hash_equals((string) $lock['token'], (string) $token);
		}

		/**
		 * Renew the dispatcher lock while a worker chain is active.
		 *
		 * @param string $token   Owner token.
		 * @param int    $ttl     Lock lifetime.
		 * @param string $context Worker context.
		 * @return bool
		 */
		private function renew_background_generation_dispatch_lock($token, $ttl, $context = 'worker') {
			if ('' === (string) $token || !function_exists('ultracache_renew_lock')) {
				return false;
			}

			$ttl = max(30, min(300, (int) $ttl));
			$existing = ultracache_get_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK, true);
			$identity = (array) ($existing['payload'] ?? array());
			$renewal = array('context' => sanitize_key((string) $context), 'renewed_at' => time());
			if (($identity['context'] ?? '') === 'homepage_manual') { $renewal = array_merge($identity, array('renewed_at' => time())); }
			return ultracache_renew_lock(
				self::MEDIA_BACKGROUND_DISPATCH_LOCK,
				$token,
				$ttl,
				$renewal
			);
		}

		/**
		 * Release the dispatcher lock only for its owner.
		 *
		 * @param string $token Owner token.
		 * @return void
		 */
		private function release_background_generation_dispatch_lock($token) {
			if ('' !== (string) $token && function_exists('ultracache_release_lock')) {
				ultracache_release_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK, $token);
			}
		}

		/**
		 * Create the HMAC used by the unauthenticated same-site worker endpoint.
		 *
		 * @param string $token   Dispatcher token.
		 * @param int    $expires Signature expiry timestamp.
		 * @return string
		 */
		private function get_background_generation_worker_signature($token, $expires) {
			$message = (string) $token . '|' . (int) $expires;
			return function_exists('ultracache_internal_sign')
				? ultracache_internal_sign('media-background-worker', $message)
				: hash_hmac('sha256', 'ultracache|media-background-worker|' . $message, wp_salt('auth'));
		}

		/**
		 * Validate a signed background worker request.
		 *
		 * @param string $token     Dispatcher token.
		 * @param int    $expires   Signature expiry timestamp.
		 * @param string $signature HMAC signature.
		 * @return bool
		 */
		public function verify_background_generation_worker_request($token, $expires, $signature) {
			try { return $this->verify_background_generation_worker_request_actual($token, $expires, $signature); }
			catch (Throwable $error) {
				$this->record_homepage_media_error('homepage_dispatch_read_failed', $error->getMessage(), array('stage' => 'worker-permission'));
				return new WP_Error('homepage_dispatch_read_failed', $error->getMessage(), array('status' => 500));
			}
		}

		private function verify_background_generation_worker_request_actual($token, $expires, $signature) {
			if ($this->is_media_background_work_paused() || ($this->is_manual_media_conversion_active() && !$this->is_homepage_media_worker($token))) {
				return false;
			}

			$token     = sanitize_text_field((string) $token);
			$expires   = (int) $expires;
			$signature = strtolower(trim((string) $signature));
			$now       = time();

			if (
				'' === $token
				|| strlen($token) > 64
				|| 1 !== preg_match('/^[A-Za-z0-9-]+$/', $token)
				|| $expires < ($now - 5)
				|| $expires > ($now + 300)
				|| 64 !== strlen($signature)
				|| 1 !== preg_match('/^[a-f0-9]{64}$/', $signature)
			) {
				return false;
			}

			$expected = $this->get_background_generation_worker_signature($token, $expires);
			return hash_equals($expected, $signature) && $this->owns_background_generation_dispatch_lock($token);
		}

		/**
		 * Send one signed, non-blocking loopback request to the media worker.
		 *
		 * @param string $token Dispatcher token.
		 * @return bool
		 */
		private function send_background_generation_worker_request($token) {
			if ($this->is_media_background_work_paused() || ($this->is_manual_media_conversion_active() && !$this->is_homepage_media_worker($token)) || !$this->owns_background_generation_dispatch_lock($token)) {
				return false;
			}

			$expires   = time() + 120;
			$signature = $this->get_background_generation_worker_signature($token, $expires);
			$url       = rest_url('ultracache/v1/media/background-worker');
			$origin    = function_exists('ultracache_get_configured_site_origin') ? (string) ultracache_get_configured_site_origin() : '';
			$scheme    = strtolower((string) wp_parse_url($origin, PHP_URL_SCHEME));
			if (in_array($scheme, array('http', 'https'), true)) {
				$url = set_url_scheme((string) $url, $scheme);
			}
			$args      = array(
				'timeout'             => 0.01,
				'blocking'            => false,
				'redirects'           => 0,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
				'sslverify'           => (bool) apply_filters('https_local_ssl_verify', false, $url),
				'headers'             => array(
					'Cache-Control' => 'no-cache',
				),
				'body'                => array(
					'token'     => $token,
					'expires'   => $expires,
					'signature' => $signature,
				),
			);

			$response = wp_remote_post($url, $args);
			if (is_wp_error($response)) {
				if (class_exists('Ultra_Cache_Error_History')) {
					Ultra_Cache_Error_History::record('media_worker', 'dispatch_failed', $response->get_error_message(), array(
						'action' => 'background-worker',
						'stage'  => 'loopback_dispatch',
						'url'    => $url,
						'detail' => wp_json_encode(array('httpErrorCodes' => $response->get_error_codes())),
					));
				}
				return false;
			}
			return true;
		}

		/**
		 * Schedule a native cron continuation or watchdog at the requested time.
		 *
		 * @param int $delay Delay in seconds.
		 * @return bool Whether the requested watchdog is scheduled.
		 */
		private function schedule_background_generation_queue($delay = 120) {
			if ($this->is_media_background_work_paused()) {
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				return false;
			}
			if ($this->is_manual_media_conversion_active()) {
				return (bool) wp_next_scheduled(self::BACKGROUND_QUEUE_HOOK);
			}

			$delay = max(0, (int) $delay);
			$scheduled_for  = wp_next_scheduled(self::BACKGROUND_QUEUE_HOOK);
			$desired_time   = time() + $delay;

			if (!$scheduled_for) {
				return ultracache_schedule_owned_event($desired_time, self::BACKGROUND_QUEUE_HOOK);
			}

			// Replace a later watchdog when an immediate dispatch failure requires
			// an earlier fallback. The dispatcher lock ensures only one request can
			// perform this reschedule for a worker chain.
			if ((int) $scheduled_for > $desired_time) {
				if (!ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK)) { return false; }
				return ultracache_schedule_owned_event($desired_time, self::BACKGROUND_QUEUE_HOOK);
			}
			return true;
		}

		/**
		 * Acquire the dispatcher lock and launch one immediate worker chain.
		 *
		 * @param string $context Dispatch source.
		 * @return bool True only for the request that acquired and dispatched the worker.
		 */
		private function dispatch_background_generation_queue($context = 'queue') {
			if ($this->is_manual_media_conversion_active() || !$this->is_background_media_queue_enabled()) {
				return false;
			}

			$this->recover_abandoned_media_queue_claims();
			if ($this->is_media_background_work_paused()) {
				return false;
			}
			if (Ultra_Cache_WP::is_manual_warmup_blocking_cron(false)) {
				$this->schedule_background_generation_queue(60);
				return false;
			}
			if ($this->get_media_queue_processing_count() > 0) {
				$this->schedule_background_generation_queue(60);
				return false;
			}

			$token = $this->acquire_background_generation_dispatch_lock($context);
			if ('' === $token) {
				return false;
			}

			$ttl = $this->get_background_generation_dispatch_lock_ttl($context);
			$this->schedule_background_generation_queue($ttl + 30);

			if ($this->send_background_generation_worker_request($token)) {
				return true;
			}

			// Keep a short lock after a loopback failure so a burst of visitors does
			// not create a burst of failing loopback requests. Cron takes over after
			// the shortened lock expires.
			$this->renew_background_generation_dispatch_lock($token, 30, 'dispatch_failed');
			$this->schedule_background_generation_queue(45);
			return false;
		}

		public function maybe_schedule_pending_background_generation() {
			if ($this->is_manual_media_conversion_active() || !$this->is_background_media_queue_enabled()) {
				return;
			}

			// Frontend init must not poll the custom queue table. Upload and on-demand
			// discovery dispatch directly; admin/AJAX/CLI contexts can recover a lost
			// dispatcher. Cron is excluded here because the dedicated cron hook must
			// process one unit directly when loopback dispatch is unavailable.
			$is_maintenance_context = (defined('WP_CLI') && WP_CLI)
				|| (function_exists('wp_doing_ajax') && wp_doing_ajax())
				|| (function_exists('is_admin') && is_admin());

			if (!$is_maintenance_context) {
				return;
			}

			$maintenance_key = 'ultracache_media_queue_init_maintenance_v1';
			$maintenance_token = 'media-queue-maintenance-' . wp_generate_uuid4();
			if (!function_exists('ultracache_acquire_lock') || !ultracache_acquire_lock(
				$maintenance_key,
				$maintenance_token,
				10 * MINUTE_IN_SECONDS,
				array('type' => 'media_queue_init_maintenance', 'startedAt' => time())
			)) {
				return;
			}

			$this->run_media_queue_units_migration_maintenance(25, 2.0);
			$this->recover_abandoned_media_queue_claims();
			if ($this->is_media_background_work_paused()) {
				return;
			}
			if ($this->get_media_queue_processing_count() > 0) {
				$this->schedule_background_generation_queue(60);
				return;
			}
			$queue_status = $this->get_media_queue_status('best');
			if ($this->get_media_queue_pending_count('best') <= 0 && empty($queue_status['unitPending']) && !empty($queue_status['unitCoverageComplete']) && empty($this->get_ready_on_demand_affected_page_urls(1))) {
				return;
			}

			$this->dispatch_background_generation_queue('maintenance');
		}

		/**
		 * Process pending physical work in one worker; PHP owns execution limits.
		 *
		 * @param string $dispatch_token Dispatcher lock owner token.
		 * @param string $context        Worker source.
		 * @return array<string,mixed>
		 */
		private function run_background_generation_worker($dispatch_token, $context = 'worker') {
			if (!$this->owns_background_generation_dispatch_lock($dispatch_token)) {
				return array(
					'success' => false,
					'reason'  => 'stale_dispatch',
				);
			}

			if ($this->is_media_background_work_paused()) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				return array_merge(
					array(
						'success' => false,
						'paused'  => true,
						'reason'  => 'background_paused',
					),
					$this->get_media_background_work_state()
				);
			}
			if ($this->is_manual_media_conversion_active() || !$this->is_background_media_queue_enabled()) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				return array(
					'success' => false,
					'reason'  => 'disabled',
				);
			}
			if (Ultra_Cache_WP::is_manual_warmup_blocking_cron(false)) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				$this->schedule_background_generation_queue(60);
				return array('success' => false, 'paused' => true, 'reason' => 'foreground_warm_active');
			}

			$this->recover_abandoned_media_queue_claims();

			if ($this->get_media_queue_processing_count() > 0) {
				$this->renew_background_generation_dispatch_lock($dispatch_token, 60, 'processing_active');
				$this->schedule_background_generation_queue(75);
				return array(
					'success' => false,
					'paused'  => true,
					'reason'  => 'processing_active',
				);
			}
			$pre_status = $this->get_media_queue_status('best');
			if ($this->get_media_queue_pending_count('best') <= 0 && empty($pre_status['unitPending']) && !empty($pre_status['unitCoverageComplete']) && empty($this->get_ready_on_demand_affected_page_urls(1))) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				$failed = max(0, (int) ($pre_status['failed'] ?? 0));
				$unit_failed = max(0, (int) ($pre_status['unitFailed'] ?? 0));
				$complete = $failed <= 0 && $unit_failed <= 0 && !empty($pre_status['queueStatusAvailable']) && !empty($pre_status['unitStatusAvailable']);
				return array_merge(
					$pre_status,
					array(
						'success'   => $complete,
						'complete'  => $complete,
						'remaining' => 0,
						'reason'    => $complete ? '' : 'failed',
					)
				);
			}

			$this->renew_background_generation_dispatch_lock(
				$dispatch_token,
				$this->get_background_generation_dispatch_lock_ttl($context),
				$context
			);

			// Upload/on-demand discovery already queued the requested work. A
			// background step must not start an unrelated full-library discovery.
			$result = $this->process_media_queue_batch(array(
				'auto_rebuild' => false,
				'limit'        => 0,
				'format'       => 'best',
				'only_missing' => true,
				'background_dispatch_token' => $dispatch_token,
			));
			if ('foreground_warm_active' === ($result['pauseReason'] ?? '')) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				$this->schedule_background_generation_queue(60);
				return $result;
			}

			if ($this->is_media_background_work_paused() || $this->is_manual_media_conversion_active()) {
				$manual_session_active = $this->is_manual_media_conversion_active();
				$this->release_background_generation_dispatch_lock($dispatch_token);
				if (!$manual_session_active) {
					ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				}
				return array_merge(
					$result,
					array(
						'success' => false,
						'paused'  => true,
						'reason'  => $manual_session_active ? 'manual_session_active' : 'background_paused',
					)
				);
			}

			$remaining = max(0, (int) ($result['remaining'] ?? 0));
			if (!empty($this->get_ready_on_demand_affected_page_urls(1))) {
				$result['onDemandAffectedPagesRetryPending'] = true;
				// Page invalidation/acknowledgement is separate from conversion.
				// Keep its real retry work, but continue independent pending files.
				$conversion_pending = $remaining > 0 || !empty($result['unitPending']) || empty($result['unitCoverageComplete']);
				if (!$conversion_pending) {
					$this->release_background_generation_dispatch_lock($dispatch_token);
					$this->schedule_background_generation_queue(60);
					return array_merge($result, array('complete' => false, 'reason' => 'affected_page_purge_pending'));
				}
			}

			if (!empty($result['isComplete']) && !empty($result['unitIsComplete'])) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				return $result;
			}
			if ($remaining <= 0 && !empty($result['unitCoverageComplete'])) {
				$result['complete'] = !empty($result['success']) && empty($result['failed']) && empty($result['unitFailed']);
				$this->release_background_generation_dispatch_lock($dispatch_token);
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				return $result;
			}
			if ($remaining <= 0 && empty($result['unitCoverageComplete'])) {
				$this->release_background_generation_dispatch_lock($dispatch_token);
				$this->schedule_background_generation_queue(0);
				if (!empty($result['batchCompleted'])) {
					$this->queue_background_generation_dispatch('inventory_continuation');
				}
				$result['reason'] = 'unit_inventory_materializing';
				return $result;
			}

			$reason = (string) ($result['reason'] ?? $result['pauseReason'] ?? '');
			if ('locked' === $reason || 'already_claimed' === $reason) {
				$this->renew_background_generation_dispatch_lock($dispatch_token, 60, 'conversion_locked');
				$this->schedule_background_generation_queue(75);
				return $result;
			}

			// A configuration change needs a fresh WordPress context. Persisted
			// individual failures still allow independent files to finish; real
			// storage/ownership failures retain their existing cron recovery.
			$this->release_background_generation_dispatch_lock($dispatch_token);
			$this->schedule_background_generation_queue(0);
			if (!empty($result['batchCompleted'])) {
				$this->queue_background_generation_dispatch('continuation');
			}

			return $result;
		}

		/**
		 * Execute signed background work.
		 *
		 * @param string $dispatch_token Dispatcher owner token.
		 * @return array<string,mixed>
		 */
		public function handle_background_generation_worker($dispatch_token) {
			try { $homepage = $this->is_homepage_media_dispatch($dispatch_token); }
			catch (Throwable $error) { return $this->homepage_media_worker_failure('homepage_dispatch_read_failed', $error->getMessage(), ''); }
			if ($homepage) { return $this->run_homepage_media_worker($dispatch_token); }
			return $this->run_background_generation_worker(sanitize_text_field((string) $dispatch_token), 'http_worker');
		}

		/**
		 * WP-Cron watchdog and fallback worker.
		 *
		 * @return void
		 */
		public function process_background_generation_queue() {
			if ($this->is_manual_media_conversion_active() || !$this->is_background_media_queue_enabled()) {
				return;
			}

			$this->recover_abandoned_media_queue_claims();
			if ($this->is_media_background_work_paused()) {
				ultracache_clear_owned_scheduled_hook(self::BACKGROUND_QUEUE_HOOK);
				return;
			}
			if ($this->get_media_queue_processing_count() > 0) {
				$this->schedule_background_generation_queue(60);
				return;
			}
			$queue_status = $this->get_media_queue_status('best');
			if ($this->get_media_queue_pending_count('best') <= 0 && empty($queue_status['unitPending']) && !empty($queue_status['unitCoverageComplete']) && empty($this->get_ready_on_demand_affected_page_urls(1))) {
				return;
			}

			$token = $this->acquire_background_generation_dispatch_lock('cron_fallback');
			if ('' === $token) {
				// An immediate worker chain still owns the dispatcher. Keep one future
				// watchdog so recovery remains available if that chain later stalls.
				$this->schedule_background_generation_queue(120);
				return;
			}

			$this->run_background_generation_worker($token, 'cron_fallback');
		}
}
