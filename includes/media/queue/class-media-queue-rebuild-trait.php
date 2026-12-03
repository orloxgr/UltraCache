<?php
/**
 * UltraCache resumable media queue rebuild helpers.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Queue_Rebuild_Trait
{
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom media conversion queue tables with validated table identifiers.


		/**
		 * Normalize a media queue rebuild generation token.
		 *
		 * @param mixed $generation Generation token.
		 * @return string
		 */
		private function normalize_media_queue_rebuild_generation($generation) {
			$generation = sanitize_text_field((string) $generation);
			return substr($generation, 0, 64);
		}


		/** Exact current-request preparation error; never an approval or persisted gate. */
		private $media_queue_rebuild_error = '';

		private function store_media_queue_rebuild_option($key, $value) {
			if (update_option($key, $value, false)) { return true; }
			global $wpdb;
			$error = (string) $wpdb->last_error;
			ultracache_invalidate_coordination_option_cache($key);
			if (get_option($key, null) === $value) { return true; }
			$this->media_queue_rebuild_error = $error ?: ($wpdb->last_error ?: __('Media queue progress could not be saved.', 'ultracache'));
			return false;
		}

		private function media_queue_rebuild_failure($code, $message = '', array $details = array()) {
			global $wpdb;
			$message = $message ?: ($this->media_queue_rebuild_error ?: ($wpdb->last_error ?: __('Media queue preparation failed.', 'ultracache')));
			Ultra_Cache_Error_History::record('media_queue', $code, $message, $details);
			return array_merge($details, array('success' => false, 'complete' => false, 'code' => $code, 'message' => $message));
		}

		/**
		 * Acquire the dedicated media queue rebuild lock.
		 *
		 * @param string $generation Rebuild generation token.
		 * @param string $context    Lock context.
		 * @return string Owner token, or an empty string when unavailable.
		 */
		private function acquire_media_queue_rebuild_lock($generation = '', $context = 'rebuild') {
			if (!function_exists('ultracache_acquire_lock')) {
				return '';
			}

			$token = wp_generate_uuid4();
			$ttl = (int) apply_filters('ultracache_media_queue_rebuild_lock_ttl', 150, $context);
			$ttl = max(60, min(300, $ttl));
			$payload = array(
				'context' => sanitize_key((string) $context),
				'generation' => $this->normalize_media_queue_rebuild_generation($generation),
				'acquired_at' => time(),
				'request_uri' => isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '',
			);

			return ultracache_acquire_lock(self::MEDIA_QUEUE_REBUILD_LOCK, $token, $ttl, $payload) ? $token : '';
		}


		/**
		 * Release the media queue rebuild lock only for its owner.
		 *
		 * @param string $token Owner token.
		 * @return void
		 */
		private function release_media_queue_rebuild_lock($token) {
			if ('' !== (string) $token && function_exists('ultracache_release_lock')) {
				ultracache_release_lock(self::MEDIA_QUEUE_REBUILD_LOCK, $token);
			}
		}


		/**
		 * Return a standardized rebuild lock response.
		 *
		 * @return array<string,mixed>
		 */
		private function get_media_queue_rebuild_locked_result() {
			return array(
				'success' => false,
				'locked' => true,
				'code' => 'media_queue_rebuild_locked',
				'message' => __('Another media conversion or queue rebuild is still running. UltraCache will retry after it finishes.', 'ultracache'),
			);
		}


		/** Restart discovery progress in place; current output and failure history remain. */
		private function start_media_queue_rebuild($format = 'best', $generation = '', $only_missing = true) {
			if (!$this->ensure_media_queue_table()) { return ''; }
			$format = $this->normalize_media_queue_format($format);
			$generation = $this->normalize_media_queue_rebuild_generation($generation) ?: wp_generate_uuid4();
			if (!$this->store_media_queue_rebuild_option(self::MEDIA_QUEUE_BUILD_STATE_OPTION, array(
				'onlyMissing' => (bool) $only_missing, 'format' => $format, 'offset' => 0, 'total' => 0,
				'complete' => false, 'mode' => 'chunked', 'generation' => $generation, 'updatedAt' => time(),
			))) { return ''; }
			return $generation;
		}


		private function get_media_queue_build_state($format = 'best') {
			$format = $this->normalize_media_queue_format($format);
			$state = get_option(self::MEDIA_QUEUE_BUILD_STATE_OPTION, array());
			if (!is_array($state) || (string) ($state['format'] ?? '') !== $format) {
				return array('format' => $format, 'offset' => 0, 'total' => 0, 'complete' => false, 'mode' => 'none', 'generation' => '', 'updatedAt' => 0);
			}
			return array(
				'onlyMissing' => !array_key_exists('onlyMissing', $state) || !empty($state['onlyMissing']),
				'format' => $format,
				'offset' => max(0, (int) ($state['offset'] ?? 0)),
				'total' => max(0, (int) ($state['total'] ?? 0)),
				'complete' => !empty($state['complete']),
				'mode' => isset($state['mode']) ? (string) $state['mode'] : 'legacy',
				'generation' => $this->normalize_media_queue_rebuild_generation($state['generation'] ?? ''),
				'updatedAt' => (int) ($state['updatedAt'] ?? 0),
			);
		}


		/**
		 * Determine the authoritative queue state for one attachment during repair.
		 *
		 * @param int    $attachment_id Attachment ID.
		 * @param string $format        Requested output policy.
		 * @return array{status:string,message:string}
		 */
		private function get_media_queue_rebuild_item_state($attachment_id, $format) {
			$units = $this->get_attachment_conversion_units($attachment_id, $format);
			if (empty($units)) {
				return array(
					'status'  => 'skipped',
					'message' => 'No supported physical image files were found.',
				);
			}

			$progress = $this->get_attachment_conversion_unit_progress($units);
			if (0 === (int) ($progress['remainingUnits'] ?? 0)) {
				return array(
					'status'  => 'skipped',
					'message' => 'Required optimized files already exist and are current.',
				);
			}

			return array(
				'status'  => 'pending',
				'message' => 'Missing or stale optimized files queued for generation.',
			);
		}


		private function queue_media_rebuild_attachment($attachment_id, $format, $only_missing) {
			global $wpdb;
			$parent = $this->get_media_queue_unit_parent_row_for_attachment($attachment_id, $format);
			if (is_wp_error($parent)) { $this->media_queue_rebuild_error = $parent->get_error_message(); return false; }
			if (empty($parent)) {
				$item_state = $this->get_media_queue_rebuild_item_state($attachment_id, $format);
				if (!$this->upsert_media_queue_item($attachment_id, $format, $item_state['status'], $item_state['message'], 0)) {
					$this->media_queue_rebuild_error = $wpdb->last_error ?: __('The media queue item could not be saved.', 'ultracache'); return false;
				}
			}
			$inventory = $this->reconcile_media_queue_units_for_attachment($attachment_id, $format, false);
			if (empty($inventory['success'])) { $this->media_queue_rebuild_error = $wpdb->last_error ?: ($inventory['error'] ?? 'Physical media inventory could not be prepared.'); return false; }
			if (!$only_missing && (int) ($inventory['unitTotal'] ?? 0) > 0) {
				$parent = $this->get_media_queue_unit_parent_row_for_attachment($attachment_id, $format);
				if (is_wp_error($parent)) { $this->media_queue_rebuild_error = $parent->get_error_message(); return false; }
				if (empty($parent['id']) || !$this->begin_media_queue_unit_regeneration((int) $parent['id'])) { $this->media_queue_rebuild_error = $wpdb->last_error ?: __('Physical media regeneration could not be prepared.', 'ultracache'); return false; }
			}
			return true;
		}

		private function append_media_queue_build_batch($format = 'best', $limit = 500, array $budget = array()) {
			$format = $this->normalize_media_queue_format($format);
			$limit = max(25, min(500, (int) $limit));
			$state = $this->get_media_queue_build_state($format);
			$generation = $this->normalize_media_queue_rebuild_generation($state['generation'] ?? '');
			if (!empty($state['complete'])) {
				return array('success' => true, 'scanned' => 0, 'queued' => 0, 'complete' => true, 'offset' => (int) $state['offset'], 'total' => (int) $state['total'], 'rebuildGeneration' => $generation);
			}
			$batch = $this->get_media_ids_batch((int) $state['offset'], $limit, false);
			if (isset($batch['success']) && !$batch['success']) { return $this->media_queue_rebuild_failure('media_library_read_failed', $batch['message'] ?? ''); }
			$library_total = max(0, (int) ($batch['total'] ?? ($state['total'] ?? 0)));
			$items = array_map('intval', (array) ($batch['items'] ?? array()));
			$processed = 0; $pause_reason = ''; $failed_attachment = 0;
			foreach ($items as $attachment_id) {
				$pause_reason = function_exists('ultracache_operation_pause_reason') ? ultracache_operation_pause_reason($budget) : '';
				if ('' !== $pause_reason) { break; }
				if (!$this->queue_media_rebuild_attachment($attachment_id, $format, !array_key_exists('onlyMissing', $state) || !empty($state['onlyMissing']))) { $failed_attachment = $attachment_id; break; }
				++$processed;
			}
			$next_offset = (int) $state['offset'] + $processed;
			$complete = $failed_attachment <= 0 && '' === $pause_reason && (empty($batch['hasMore']) || empty($items));
			if (!$this->store_media_queue_rebuild_option(self::MEDIA_QUEUE_BUILD_STATE_OPTION, array(
				'onlyMissing' => !array_key_exists('onlyMissing', $state) || !empty($state['onlyMissing']),
				'format' => $format, 'offset' => $next_offset, 'total' => $library_total, 'complete' => $complete,
				'mode' => 'chunked', 'generation' => $generation, 'updatedAt' => time(),
			))) { return $this->media_queue_rebuild_failure('media_queue_rebuild_state_failed', '', array('offset' => (int) $state['offset'], 'scanned' => $processed)); }
			if ($failed_attachment > 0) { return $this->media_queue_rebuild_failure('media_queue_attachment_prepare_failed', '', array('failedAttachmentId' => $failed_attachment, 'offset' => $next_offset, 'scanned' => $processed)); }
			return array('success' => true, 'scanned' => $processed, 'queued' => $processed, 'complete' => $complete, 'offset' => $next_offset, 'total' => $library_total, 'pauseReason' => $pause_reason, 'rebuildGeneration' => $generation);
		}


		public function rebuild_media_conversion_queue($format = 'best', $only_missing = true, $limit = 0, array $args = array()) {
			if (!$this->ensure_media_queue_table()) {
				return array('success' => false, 'message' => __('Media queue table could not be created.', 'ultracache'));
			}

			$format = $this->normalize_media_queue_format($format);
			$limit = max(0, (int) $limit);
			$is_limited_sample = ($limit > 0);
			$reset = array_key_exists('reset', $args) ? (bool) $args['reset'] : !$is_limited_sample;
			$time_budget = isset($args['time_budget']) ? max(0, (int) $args['time_budget']) : null;
			$requested_generation = $this->normalize_media_queue_rebuild_generation($args['generation'] ?? '');
			$this->media_queue_rebuild_error = '';
			if ($reset && '' === $requested_generation) { $requested_generation = wp_generate_uuid4(); }

			$budget = function_exists('ultracache_get_safe_operation_budget') ? ultracache_get_safe_operation_budget('media_rebuild', $time_budget, 45) : array('started_at' => microtime(true), 'seconds' => 20);
			$lock_token = $this->acquire_media_queue_rebuild_lock($requested_generation, $is_limited_sample ? 'limited_sample' : 'rebuild');
			if ('' === $lock_token) {
				return $this->get_media_queue_rebuild_locked_result();
			}

			$process_lock_token = $this->acquire_media_queue_process_lock('rebuild_repair');
			if ('' === $process_lock_token) {
				$this->release_media_queue_rebuild_lock($lock_token);
				return $this->get_media_queue_rebuild_locked_result();
			}

			try {
				$generation = '';
				if (!$is_limited_sample) {
					$state = $this->get_media_queue_build_state($format);
					$current_generation = $this->normalize_media_queue_rebuild_generation($state['generation'] ?? '');
					$generation = $current_generation;
					// The identifier makes a retried Restart idempotent; it never
					// approves or rejects continuation of the current queue.
					if ($reset && ('' === $current_generation || $requested_generation !== $current_generation)) {
						$generation = $this->start_media_queue_rebuild($format, $requested_generation, $only_missing);
						if ('' === $generation) { return $this->media_queue_rebuild_failure('media_queue_rebuild_state_failed'); }
					} elseif ('' === $current_generation) {
						$generation = $requested_generation ?: wp_generate_uuid4();
						if (!$this->store_media_queue_rebuild_option(self::MEDIA_QUEUE_BUILD_STATE_OPTION, array(
							'onlyMissing' => (bool) $only_missing, 'format' => $format, 'offset' => max(0, (int) ($state['offset'] ?? 0)),
							'total' => max(0, (int) ($state['total'] ?? 0)), 'complete' => !empty($state['complete']),
							'mode' => 'chunked', 'generation' => $generation, 'updatedAt' => time(),
						))) { return $this->media_queue_rebuild_failure('media_queue_rebuild_state_failed'); }
					}
				}

				$queued = 0;
				$scanned = 0;
				$pause_reason = '';

				if (!$is_limited_sample) {
					do {
						$chunk = $this->append_media_queue_build_batch($format, 250, $budget);
						if (empty($chunk['success'])) {
							return $chunk;
						}
						$queued += (int) ($chunk['queued'] ?? 0);
						$scanned += (int) ($chunk['scanned'] ?? 0);
						$pause_reason = (string) ($chunk['pauseReason'] ?? '');
						if (!empty($chunk['complete']) || '' !== $pause_reason || (int) ($chunk['scanned'] ?? 0) < 1) {
							break;
						}
					} while (true);
				} else {
					$offset = 0;
					$batch_size = min(250, max(25, $limit));
					$batch = array('hasMore' => false);
					do {
						$pause_reason = function_exists('ultracache_operation_pause_reason') ? ultracache_operation_pause_reason($budget) : '';
						if ('' !== $pause_reason) {
							break;
						}
						$batch = $this->get_media_ids_batch($offset, $batch_size, false);
						if (isset($batch['success']) && !$batch['success']) { return $this->media_queue_rebuild_failure('media_library_read_failed', $batch['message'] ?? ''); }
						$items = array_map('intval', (array) ($batch['items'] ?? array()));
						foreach ($items as $attachment_id) {
							$pause_reason = function_exists('ultracache_operation_pause_reason') ? ultracache_operation_pause_reason($budget) : '';
							if ('' !== $pause_reason || $scanned >= $limit) {
								break 2;
							}
							if (!$this->queue_media_rebuild_attachment($attachment_id, $format, $only_missing)) {
								return $this->media_queue_rebuild_failure('media_queue_attachment_prepare_failed', '', array('failedAttachmentId' => $attachment_id, 'scanned' => $scanned, 'queued' => $queued));
							}
							$scanned++;
								$queued++;
						}
						$offset = (int) ($batch['nextOffset'] ?? ($offset + count($items)));
					} while (!empty($batch['hasMore']) && !empty($items) && $scanned < $limit);
				}

				$this->invalidate_media_work_summary_cache();
				$status = $this->get_media_queue_status($format);
				$complete = !empty($status['buildComplete']);
				$message = $is_limited_sample
					? 'Limited media queue sample scanned and verified.'
					: ($complete ? 'Media conversion queue rebuilt and repaired.' : 'Media queue rebuild/repair chunk complete. Continue to scan the remaining library.');

				return array_merge(
					array(
						'success' => true,
						'message' => $message,
						'buildMode' => $is_limited_sample ? 'limited_sample' : 'chunked',
						'buildLimit' => $limit,
						'queued' => $queued,
						'scanned' => $scanned,
						'onlyMissing' => (bool) $only_missing,
						'hasMore' => !$complete,
						'complete' => $complete,
						'pauseReason' => $pause_reason,
						'timeBudgetReached' => 'time_budget' === $pause_reason,
						'memoryBudgetReached' => 'memory_budget' === $pause_reason,
						'rebuildGeneration' => $generation,
					),
					$status
				);
			} finally {
				$this->release_media_queue_process_lock($process_lock_token);
				$this->release_media_queue_rebuild_lock($lock_token);
			}
		}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
}
