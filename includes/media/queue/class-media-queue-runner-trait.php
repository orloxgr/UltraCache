<?php
/**
 * UltraCache media queue processing and administrator action helpers.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Queue_Runner_Trait
{
		/** Exact queue claim recovered if the current PHP worker exits before persistence. */
		private $media_queue_shutdown_claim = array();

		/** Whether the per-request queue-claim shutdown recovery callback is registered. */
		private $media_queue_shutdown_claim_registered = false;

		/** Actual processor token held by this converter request. */
		private $media_queue_owned_process_token = '';

		/** Native request ownership shared by every media conversion entry point. */
		private $media_queue_native_runtime = null;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom media conversion queue tables with validated table identifiers.


		private function media_queue_batch_failure($stage, $message, $code = 'media_queue_batch_read_failed') {
			$message = (string) $message;
			if (class_exists('Ultra_Cache_Error_History')) { Ultra_Cache_Error_History::record('media_queue', 'prepare' === $stage ? 'batch_prepare_failed' : 'batch_read_failed', $message, array('stage' => $stage)); }
			return array('success' => false, 'code' => $code, 'message' => $message,
				'items' => array(), 'total' => 0, 'nextCursor' => '', 'hasMore' => false);
		}

		/** Discover real image work in place for explicit Start/Resume, without rebuilding away history. */
		public function discover_manual_media_outputs($after = 0, $limit = 100, array $state = array()) {
			global $wpdb;
			$limit = max(1, min(500, (int) $limit));
			$state = array('attachmentCursor' => max(0, (int) ($state['attachmentCursor'] ?? $after)),
				'attachmentsDone' => !empty($state['attachmentsDone']), 'localCursor' => max(0, (int) ($state['localCursor'] ?? 0)), 'localsDone' => !empty($state['localsDone']));
			$result = array('outputRequeued' => 0, 'outputDiscoveryFailures' => array());
			$finish = static function () use (&$result, &$state) {
				$result['outputDiscoveryCursor'] = $state['attachmentCursor'];
				$result['outputDiscoveryState'] = $state;
				$result['outputDiscoveryComplete'] = $state['attachmentsDone'] && $state['localsDone'];
				return $result;
			};
			$fail = static function ($message, array $context) use (&$result) {
				Ultra_Cache_Error_History::record('media_queue', 'output_discovery_failed', $message, $context);
				$result['outputDiscoveryFailures'][] = $message;
			};
			if (!$state['attachmentsDone']) {
				$ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type LIKE 'image/%%' AND ID > %d ORDER BY ID ASC LIMIT %d", $wpdb->posts, $state['attachmentCursor'], $limit));
				if ('' !== $wpdb->last_error) {
					$fail($wpdb->last_error, array('stage' => 'select_attachments'));
					$state['attachmentsDone'] = true; // This failed attempt is reported; independent inventory can continue.
				} else {
					$budget = ultracache_get_safe_operation_budget('media_discovery', 2, 2);
					foreach ((array) $ids as $id) {
						if ('' !== ultracache_operation_pause_reason($budget)) { return $finish(); }
						$reconciled = $this->reconcile_media_queue_units_for_attachment((int) $id, 'best', true);
						$state['attachmentCursor'] = (int) $id;
						if (empty($reconciled['success'])) { $fail((string) ($wpdb->last_error ?: ($reconciled['error'] ?? 'Physical media output discovery failed.')), array('attachment_id' => (int) $id)); continue; }
						if (!empty($reconciled['parentChanged']) && 'pending' === ($reconciled['parentStatus'] ?? '')) { ++$result['outputRequeued']; }
					}
					$state['attachmentsDone'] = count((array) $ids) < $limit;
				}
			}
			if (!$state['localsDone']) {
				if (!$this->ensure_media_queue_table()) { $fail((string) ($wpdb->last_error ?: __('Media queue storage is unavailable.', 'ultracache')), array('stage' => 'local_output_table')); $state['localsDone'] = true; return $finish(); }
				$table = $this->get_media_queue_table_name();
				$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE source_kind='local_asset' AND format='best' AND status IN ('done','skipped') AND id>%d ORDER BY id ASC LIMIT %d", $table, $state['localCursor'], $limit), ARRAY_A);
				if ('' !== $wpdb->last_error || !is_array($rows)) { $fail((string) ($wpdb->last_error ?: 'Local media output inventory could not be read.'), array('stage' => 'select_local_outputs')); $state['localsDone'] = true; return $finish(); }
				$budget = ultracache_get_safe_operation_budget('media_discovery', 2, 2);
				foreach ($rows as $row) {
					if ('' !== ultracache_operation_pause_reason($budget)) { return $finish(); }
					$source = $this->resolve_local_asset_queue_source($row);
					$lookup = !empty($source['local_path']) ? $this->get_existing_collected_image_url_from_public_url($row['source_url'], $row['requested_format']) : false;
					$state['localCursor'] = (int) $row['id'];
					if ($lookup) { continue; }
					$updated = $wpdb->query($wpdb->prepare("UPDATE %i SET status='pending', last_error='', updated_at=%s, started_at=NULL, completed_at=NULL WHERE id=%d AND status IN ('done','skipped')", $table, current_time('mysql'), $row['id']));
					if (false === $updated) { $fail($wpdb->last_error, array('stage' => 'local_output_requeue', 'source_kind' => 'local_asset', 'source_identity' => $row['source_identity'])); continue; }
					$result['outputRequeued'] += (int) $updated;
				}
				$state['localsDone'] = count($rows) < $limit;
			}
			return $finish();
		}

		public function get_media_queue_batch($cursor = 0, $limit = 100, $format = 'best', $auto_rebuild = true, $migrate_units = true) {
			$cursor = max(0, (int) $cursor);
			$limit = max(1, min(500, (int) $limit));
			$format = $this->normalize_media_queue_format($format);
			if (!$this->ensure_media_queue_table()) {
				return $this->media_queue_batch_failure('table', __('Media queue table unavailable.', 'ultracache'));
			}
			$pending_children_recovery = $this->resume_failed_media_queue_parents_with_pending_units($format);

			$status = $this->get_media_queue_status($format);
			$unit_migration = array();
			$migration_state = get_option(self::MEDIA_QUEUE_UNITS_MIGRATION_STATE_OPTION, array());
			$needs_migration = !is_array($migration_state) || 2 !== (int) ($migration_state['inventoryVersion'] ?? 0) || empty($migration_state['complete']);
			if ($auto_rebuild && $migrate_units && !empty($status['buildComplete']) && $needs_migration) {
				$unit_migration = $this->run_media_queue_units_migration_maintenance(max(25, min(100, $limit)), 1.0);
				$status = $this->get_media_queue_status($format);
			}
			// Completed media repair is explicit-only. A normal queue fetch/worker must
			// never resurrect DONE/SKIPPED rows because storage health changed.
			$repair = array(
				'repaired' => false,
				'requeued' => 0,
				'reason' => !empty($status['needsRepair']) ? 'explicit_repair_required' : 'not_needed',
			);
			$build_chunk = array('scanned' => 0, 'queued' => 0, 'complete' => !empty($status['buildComplete']));
			$queue_wait_reason = '';
			$needs_auto_build = $auto_rebuild && empty($status['buildComplete']);
			if ($needs_auto_build) {
				$state = $this->get_media_queue_build_state($format);
				$generation = $this->normalize_media_queue_rebuild_generation($state['generation'] ?? '');
				$rebuild_lock = $this->acquire_media_queue_rebuild_lock($generation, 'auto_rebuild');
				if ('' !== $rebuild_lock) {
					try {
						$this->media_queue_rebuild_error = '';
						$state = $this->get_media_queue_build_state($format);
						$generation = $this->normalize_media_queue_rebuild_generation($state['generation'] ?? '') ?: wp_generate_uuid4();
						if (empty($state['generation']) && !$this->store_media_queue_rebuild_option(self::MEDIA_QUEUE_BUILD_STATE_OPTION, array(
							'onlyMissing' => !array_key_exists('onlyMissing', $state) || !empty($state['onlyMissing']),
							'format' => $format, 'offset' => max(0, (int) ($state['offset'] ?? 0)), 'total' => max(0, (int) ($state['total'] ?? 0)),
							'complete' => !empty($state['complete']), 'mode' => 'chunked', 'generation' => $generation, 'updatedAt' => time(),
						))) {
							$build_chunk = $this->media_queue_rebuild_failure('media_queue_rebuild_state_failed');
						} else {
							$build_chunk = $this->append_media_queue_build_batch($format, max(100, min(500, $limit * 5)), array());
						}
						if (!empty($build_chunk['pauseReason'])) { $queue_wait_reason = 'budget_pause'; }

					} finally {
						$this->release_media_queue_rebuild_lock($rebuild_lock);
					}
					$status = $this->get_media_queue_status($format);
				} else {
					$queue_wait_reason = 'lock_busy';
				}
			}


			global $wpdb;
			$table = $this->get_media_queue_table_name();
			// Read one extra actual item for continuation. Separate COUNT/EXISTS
			// probes must not veto a batch whose pending rows are readable.
			$rows = $wpdb->get_results($wpdb->prepare("SELECT id, attachment_id, source_kind FROM %i WHERE format = %s AND status = 'pending' AND id > %d ORDER BY id ASC LIMIT %d", $table, $format, $cursor, $limit + 1), ARRAY_A);
			if ($wpdb->last_error !== '') { return $this->media_queue_batch_failure('select_items', $wpdb->last_error); }
			if (empty($rows) && $cursor > 0) {
				$rows = $wpdb->get_results($wpdb->prepare("SELECT id, attachment_id, source_kind FROM %i WHERE format = %s AND status = 'pending' ORDER BY id ASC LIMIT %d", $table, $format, $limit + 1), ARRAY_A);
				if ($wpdb->last_error !== '') { return $this->media_queue_batch_failure('select_items', $wpdb->last_error); }
			}
			$has_more = count((array) $rows) > $limit;
			$rows = array_slice((array) $rows, 0, $limit);

			$items = array();
			$next_cursor = '';
			foreach ((array) $rows as $row) {
				// Local images own queue IDs; attachment IDs remain numeric.
				$items[] = 'local_asset' === $row['source_kind'] ? 'local_asset:' . (int) $row['id'] : (int) $row['attachment_id'];
				$next_cursor = (string) (int) $row['id'];
			}

			$migration_error = (string) (($unit_migration['lastError'] ?? '') ?: ($unit_migration['error'] ?? ''));
			$prepare_error = is_wp_error($pending_children_recovery) ? $pending_children_recovery->get_error_message() : '';
			if ($migration_error !== '') {
				if ((int) ($status['unitUnmaterializedParents'] ?? 0) > 0) { $prepare_error = $migration_error; }
				else { Ultra_Cache_Error_History::record('media_queue', 'unit_maintenance_failed', $migration_error, array('stage' => 'unit_maintenance')); }
			}
			if (isset($build_chunk['success']) && !$build_chunk['success']) {
				$prepare_error = (string) (($build_chunk['message'] ?? '') ?: ($build_chunk['code'] ?? '') ?: ($build_chunk['error'] ?? '') ?: __('Media queue preparation failed.', 'ultracache'));
			}
			if ($prepare_error !== '') {
				if (!$items) { return $this->media_queue_batch_failure('prepare', $prepare_error, 'media_queue_batch_prepare_failed'); }
				// A failed preparation step must not discard independent queued items.
				if (class_exists('Ultra_Cache_Error_History')) { Ultra_Cache_Error_History::record('media_queue', 'batch_prepare_failed', $prepare_error, array('stage' => 'prepare')); }
			}

			// A failed diagnostic count does not mean inventory work is running.
			$unit_inventory_pending = !empty($status['unitStatusAvailable']) && empty($status['unitInventoryComplete']);
			if ($auto_rebuild && !$has_more && (empty($status['buildComplete']) || $unit_inventory_pending)) {
				$has_more = true;
			}

			$attachment_total = max(
				(int) ($status['libraryTotal'] ?? 0),
				(int) ($status['attachmentQueueTotal'] ?? 0),
				(int) ($status['attachmentPending'] ?? 0)
			);
			$waiting_for_queue_build = empty($items)
				&& $has_more
				&& (empty($status['buildComplete']) || $unit_inventory_pending);
			if ($waiting_for_queue_build && '' === $queue_wait_reason) {
				$queue_wait_reason = empty($status['buildComplete'])
					? 'building'
					: 'unit_inventory_materializing';
			}
			$retry_after_ms = 0;
			if ($waiting_for_queue_build) {
				$retry_after_ms = (int) apply_filters('ultracache_media_queue_build_retry_after_ms', 500, $queue_wait_reason, $status);
				$retry_after_ms = max(250, min(5000, $retry_after_ms));
			}
			$queue_progress_token = hash(
				'sha256',
				wp_json_encode(
					array(
						$this->normalize_media_queue_rebuild_generation($status['rebuildGeneration'] ?? ''),
						(int) ($status['pending'] ?? 0), (int) ($status['processing'] ?? 0), (int) ($status['done'] ?? 0), (int) ($status['failed'] ?? 0), (int) ($status['skipped'] ?? 0),
						max(0, (int) ($status['buildOffset'] ?? 0)),
						max(0, (int) ($status['attachmentPending'] ?? 0)),
						max(0, (int) ($status['attachmentProcessing'] ?? 0)),
						max(0, (int) ($status['attachmentDone'] ?? 0)),
						max(0, (int) ($status['attachmentFailed'] ?? 0)),
						max(0, (int) ($status['attachmentSkipped'] ?? 0)),
						max(0, (int) ($status['unitPending'] ?? 0)),
						max(0, (int) ($status['unitProcessing'] ?? 0)),
						max(0, (int) ($status['unitDone'] ?? 0)),
						max(0, (int) ($status['unitFailed'] ?? 0)),
						max(0, (int) ($status['unitSkipped'] ?? 0)),
						max(0, (int) ($status['unitUnmaterializedParents'] ?? 0)),
						empty($status['unitInventoryComplete']) ? 0 : 1,
					)
				)
			);

			$work_total = max($attachment_total, (int) ($status['total'] ?? 0), count($items));

			return array(
				'items' => $items,
				'total' => $work_total,
				'attachmentTotal' => $attachment_total,
				'workTotal' => $work_total,
				'cursor' => (string) $cursor,
				'nextCursor' => $next_cursor,
				'nextOffset' => (int) $next_cursor,
				'limit' => $limit,
				'hasMore' => $has_more,
				'waitingForQueueBuild' => $waiting_for_queue_build,
				'retryAfterMs' => $retry_after_ms,
				'queueWaitReason' => $queue_wait_reason,
				'queueProgressToken' => $queue_progress_token,
				'physicalUnitMigration' => $unit_migration,
				'statusErrors' => (array) ($status['statusErrors'] ?? array()),
				'buildGeneration' => $this->normalize_media_queue_rebuild_generation($status['rebuildGeneration'] ?? ''),
				'buildOffset' => max(0, (int) ($status['buildOffset'] ?? 0)),
				'complete' => empty($items) && !$has_more && !empty($status['isComplete']),
				'message' => (empty($items) && !$has_more && !empty($status['isComplete'])) ? 'Media conversion complete. All queued media items are already optimized or processed.' : '',
				'queue' => $status,
				'repair' => $repair,
				'buildChunk' => $build_chunk,
			);
		}


		/**
		 * Acquire the shared media processor lock.
		 *
		 * @param string $context Lock context for diagnostics.
		 * @return string Owner token, or an empty string when unavailable.
		 */
		private function acquire_media_queue_process_lock($context = 'media', array $identity = array()) {
			if (!function_exists('ultracache_acquire_lock')) {
				return '';
			}

			$token = wp_generate_uuid4();
			$ttl   = $this->get_media_queue_process_lock_ttl($context);
			$payload = array(
				'context'      => sanitize_key((string) $context),
				'acquired_at'  => time(),
				'heartbeat_at' => time(),
				'request_uri'  => isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '',
			);

			if (isset($identity['homepageWorkId'])) { $payload['homepageWorkId'] = (string) $identity['homepageWorkId']; }
			$runtime = ultracache_create_native_worker_runtime();
			$payload['nativeRuntime'] = $runtime['metadata'];
			$acquired = false;
			try {
				if (!ultracache_acquire_lock(self::MEDIA_QUEUE_PROCESS_LOCK, $token, $ttl, $payload)) { return ''; }
				$acquired = true;
				$this->media_queue_native_runtime = $runtime;
				$this->media_queue_owned_process_token = $token;
				return $token;
			} finally {
				if (!$acquired) { fclose($runtime['stream']); }
			}
		}


		/**
		 * Return the renewable media processor lease lifetime.
		 *
		 * Native ownership observes the real PHP request. This renewable timestamp
		 * retains the existing lease contract where node-local ownership cannot be
		 * observed; it does not end a known running conversion.
		 *
		 * @param string $context Lock context for diagnostics.
		 * @return int
		 */
		private function get_media_queue_process_lock_ttl($context = 'media') {
			$ttl = (int) apply_filters('ultracache_media_queue_process_lock_ttl', self::MEDIA_QUEUE_PROCESSING_TTL, $context);
			return max(30, min(300, $ttl));
		}


		/**
		 * Renew the shared media processor lease for its current owner.
		 *
		 * @param string $token   Owner token.
		 * @param string $context Lock context for diagnostics.
		 * @return bool
		 */
		private function renew_media_queue_process_lock($token, $context = 'media') {
			if ('' === (string) $token || !function_exists('ultracache_get_lock') || !function_exists('ultracache_renew_lock')) {
				return false;
			}

			$lock = ultracache_get_lock(self::MEDIA_QUEUE_PROCESS_LOCK, true);
			if (empty($lock['token']) || !hash_equals((string) $lock['token'], (string) $token)) {
				return false;
			}

			$payload = is_array($lock['payload'] ?? null) ? $lock['payload'] : array();
			$payload['context'] = sanitize_key((string) $context);
			$payload['acquired_at'] = max(0, (int) ($payload['acquired_at'] ?? $lock['acquiredAt'] ?? time()));
			$payload['heartbeat_at'] = time();
			$payload['request_uri'] = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';

			return ultracache_renew_lock(
				self::MEDIA_QUEUE_PROCESS_LOCK,
				$token,
				$this->get_media_queue_process_lock_ttl($context),
				$payload
			);
		}


		/** Observe actual request ownership before consulting the existing lease. */
		private function media_queue_process_lock_active(array $lock) {
			if (empty($lock['token'])) { return false; }
			if (!empty($lock['payload']['nativeRuntime'])) {
				$active = ultracache_native_worker_runtime_active($lock['payload']['nativeRuntime']);
				if (null !== $active) { return $active; }
			}
			return empty($lock['expired']);
		}

		/**
		 * Confirm that the supplied token still owns the media processor lock.
		 *
		 * @param string $token Owner token.
		 * @return bool
		 */
		private function owns_media_queue_process_lock($token) {
			if ('' === (string) $token || !function_exists('ultracache_get_lock')) {
				return false;
			}

			$lock = ultracache_get_lock(self::MEDIA_QUEUE_PROCESS_LOCK, true);
			return !empty($lock['token'])
				&& $this->media_queue_process_lock_active($lock)
				&& hash_equals((string) $lock['token'], (string) $token);
		}


		/**
		 * Release the shared media processor lock only for its owner.
		 *
		 * @param string $token Owner token.
		 * @return void
		 */
		private function release_media_queue_process_lock($token) {
			$owned = '' !== (string) $token && hash_equals($this->media_queue_owned_process_token, (string) $token);
			try {
				if ('' !== (string) $token && function_exists('ultracache_release_lock')) {
					ultracache_release_lock(self::MEDIA_QUEUE_PROCESS_LOCK, $token);
				}
			} finally {
				if ($owned) {
					$this->media_queue_owned_process_token = '';
					$runtime = $this->media_queue_native_runtime;
					$this->media_queue_native_runtime = null;
					if (is_array($runtime) && is_resource($runtime['stream'])) { fclose($runtime['stream']); }
				}
			}
		}


		/**
		 * Arm exact recovery for one claimed queue row.
		 *
		 * @param int    $row_id        Queue row ID.
		 * @param int    $claim_attempt  Claimed attempts generation.
		 * @param string $claim_started Exact started_at value.
		 * @return void
		 */
		private function arm_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started, $unit_id = 0, $unit_attempt = 0, $unit_started = '') {
			$this->media_queue_shutdown_claim = array(
				'id'            => max(0, (int) $row_id),
				'attempts'      => max(0, (int) $claim_attempt),
				'startedAt'     => (string) $claim_started,
				'unitId'        => max(0, (int) $unit_id),
				'unitAttempts'  => max(0, (int) $unit_attempt),
				'unitStartedAt' => (string) $unit_started,
			);

			if (!$this->media_queue_shutdown_claim_registered) {
				$this->media_queue_shutdown_claim_registered = true;
				register_shutdown_function(array($this, 'recover_interrupted_media_queue_claim_on_shutdown'));
				// Core's earlier fatal handler can call wp_die and end shutdown
				// before later PHP callbacks run. Recover at its actual error hook.
				add_filter('wp_php_error_message', array($this, 'recover_media_queue_before_fatal_message'), 10, 2);
			}
		}


		/**
		 * Disarm exact recovery after the queue row reaches a persisted state.
		 *
		 * @param int    $row_id        Queue row ID.
		 * @param int    $claim_attempt  Claimed attempts generation.
		 * @param string $claim_started Exact started_at value.
		 * @return void
		 */
		private function clear_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started) {
			$claim = $this->media_queue_shutdown_claim;
			if (
				!empty($claim)
				&& (int) ($claim['id'] ?? 0) === (int) $row_id
				&& (int) ($claim['attempts'] ?? 0) === (int) $claim_attempt
				&& hash_equals((string) ($claim['startedAt'] ?? ''), (string) $claim_started)
			) {
				$this->media_queue_shutdown_claim = array();
			}
		}


		/**
		 * Release a cooperative early-return claim without consuming the stale-worker
		 * recovery budget. A fatal/terminated request leaves the claim armed for the
		 * registered shutdown callback instead.
		 *
		 * @param string $reason Persisted retry reason.
		 * @return int Number of rows released.
		 */
		private function release_interrupted_media_queue_claim_to_pending($reason = 'media_worker_interrupted') {
			$claim = $this->media_queue_shutdown_claim;
			if (empty($claim) || !$this->media_queue_table_exists()) {
				return 0;
			}

			$row_id = max(0, (int) ($claim['id'] ?? 0));
			$claim_attempt = max(0, (int) ($claim['attempts'] ?? 0));
			$claim_started = (string) ($claim['startedAt'] ?? '');
			if ($row_id <= 0 || $claim_attempt <= 0 || '' === $claim_started) {
				return 0;
			}

			global $wpdb;
			$unit_id = max(0, (int) ($claim['unitId'] ?? 0));
			$unit_attempt = max(0, (int) ($claim['unitAttempts'] ?? 0));
			$unit_started = (string) ($claim['unitStartedAt'] ?? '');
			if ($unit_id > 0 && $unit_attempt > 0 && '' !== $unit_started && $this->media_queue_units_table_exists()) {
				$units_table = $this->get_media_queue_units_table_name();
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET status = 'pending', failure_code = %s, failure_stage = 'worker', failure_detail = %s, resolution_code = '', resolution_detail = '', resolution_context = '', encoder_attempts = '', updated_at = %s, started_at = NULL, completed_at = NULL WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
						$units_table,
						sanitize_key((string) $reason),
						'Physical media unit processing was interrupted before persistence.',
						current_time('mysql'),
						$unit_id,
						$unit_attempt,
						$unit_started
					)
				);
			}
			$table = $this->get_media_queue_table_name();
			$force_marker_like = $wpdb->esc_like('__ultracache_force_regenerate__:') . '%';
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'pending', last_error = CASE WHEN last_error LIKE %s THEN last_error ELSE %s END, updated_at = %s, started_at = NULL, completed_at = NULL WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
					$table,
					$force_marker_like,
					sanitize_key((string) $reason),
					current_time('mysql'),
					$row_id,
					$claim_attempt,
					$claim_started
				)
			);
			if (1 !== (int) $result) {
				return 0;
			}

			if ($unit_id > 0 && method_exists($this, 'reconcile_media_queue_parent_ids_after_unit_recovery')) {
				$this->reconcile_media_queue_parent_ids_after_unit_recovery(array($row_id));
			}
			$this->clear_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started);
			$this->invalidate_media_work_summary_cache();
			if (method_exists($this, 'schedule_background_generation_queue')) {
				$this->schedule_background_generation_queue(15);
			}
			return 1;
		}


		/** Recover the actual owned claim before Core terminates its fatal handler. */
		public function recover_media_queue_before_fatal_message($message, $error) {
			if (!is_array($error) || !in_array((int) ($error['type'] ?? 0), array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) { return $message; }
			try {
				$this->recover_interrupted_media_queue_claim_on_shutdown($error);
			} catch (Throwable $recovery_error) {
				try { error_log('UltraCache media worker fatal recovery: ' . $recovery_error->getMessage()); }
				catch (Throwable $ignored) { /* Preserve the original native fatal display. */ }
			} finally {
				$this->release_media_queue_process_lock($this->media_queue_owned_process_token);
			}
			return $message;
		}

		/**
		 * Recover an interrupted exact claim. Actual fatal failures consume the
		 * ordinary per-resource failure count; other terminations retain recovery
		 * accounting. A late callback cannot change a newer or completed claim.
		 *
		 * @param array|null $fatal_error Native error supplied by Core, when present.
		 * @return int Number of parent rows recovered.
		 */
		public function recover_interrupted_media_queue_claim_on_shutdown($fatal_error = null) {
			$claim = $this->media_queue_shutdown_claim;
			$this->media_queue_shutdown_claim = array();
			if (empty($claim) || !$this->media_queue_table_exists()) {
				return 0;
			}

			$row_id = max(0, (int) ($claim['id'] ?? 0));
			$claim_attempt = max(0, (int) ($claim['attempts'] ?? 0));
			$claim_started = (string) ($claim['startedAt'] ?? '');
			if ($row_id <= 0 || $claim_attempt <= 0 || '' === $claim_started) {
				return 0;
			}
			$fatal_error = is_array($fatal_error) ? $fatal_error : (function_exists('error_get_last') ? error_get_last() : null);
			$fatal = is_array($fatal_error) && in_array((int) ($fatal_error['type'] ?? 0), array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true);
			$fatal_detail = $fatal ? (string) ($fatal_error['message'] ?? '') . ' (' . (string) ($fatal_error['file'] ?? '') . ':' . (int) ($fatal_error['line'] ?? 0) . ')' : '';

			global $wpdb;
			$unit_id = max(0, (int) ($claim['unitId'] ?? 0));
			$unit_attempt = max(0, (int) ($claim['unitAttempts'] ?? 0));
			$unit_started = (string) ($claim['unitStartedAt'] ?? '');
			$unit_recovered = false;
			$unit_recovery_status = '';
			$unit_recovery_count = 0;
			$unit_recovery_failures = 0;
			$unit_recovery_error = '';
			if ($unit_id > 0 && $unit_attempt > 0 && '' !== $unit_started && $this->media_queue_units_table_exists()) {
				$units_table = $this->get_media_queue_units_table_name();
				$unit_row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, attachment_id, output_format, consecutive_failures, stale_recoveries FROM %i WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s LIMIT 1",
						$units_table,
						$unit_id,
						$unit_attempt,
						$unit_started
					),
					ARRAY_A
				);
				if (is_array($unit_row) && !empty($unit_row['id'])) {
					$unit_next_recovery = min(65535, max(0, (int) ($unit_row['stale_recoveries'] ?? 0)) + 1);
					$unit_next_failures = max(0, (int) ($unit_row['consecutive_failures'] ?? 0)) + ($fatal ? 1 : 0);
					$unit_terminal = $fatal
						? $unit_next_failures >= max(1, (int) apply_filters('ultracache_media_queue_max_consecutive_failures', 3, (int) $unit_row['attachment_id'], (string) $unit_row['output_format']))
						: $unit_next_recovery >= $this->get_media_queue_max_stale_recoveries();
					$unit_now = current_time('mysql');
					$unit_updated = $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i SET status = %s, stale_recoveries = %d, consecutive_failures = %d, failure_code = %s, failure_stage = 'worker', failure_detail = %s, resolution_code = '', resolution_detail = '', resolution_context = '', encoder_attempts = '', updated_at = %s, started_at = NULL, completed_at = NULLIF(%s, '') WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
							$units_table,
							$unit_terminal ? 'failed' : 'pending',
							$unit_next_recovery,
							$unit_next_failures,
							$fatal ? 'media_worker_fatal_error' : ($unit_terminal ? 'media_worker_stale_recovery_limit' : 'media_worker_terminated'),
							$fatal ? $fatal_detail : ($unit_terminal ? 'The physical media unit reached the stale-worker recovery limit.' : 'The physical media unit worker terminated before persistence.'),
							$unit_now,
							$unit_terminal ? $unit_now : '',
							$unit_id,
							$unit_attempt,
							$unit_started
						)
					);
					if (1 === (int) $unit_updated) {
						$unit_recovered = true;
						$unit_recovery_status = $unit_terminal ? 'failed' : 'pending';
						$unit_recovery_count = $unit_next_recovery;
						$unit_recovery_failures = $unit_next_failures;
						$unit_recovery_error = $fatal ? 'media_worker_fatal_error' : ($unit_terminal ? 'media_worker_stale_recovery_limit' : 'media_worker_terminated');
					}
				}
			}
			$table = $this->get_media_queue_table_name();
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, attachment_id, format, requested_format, consecutive_failures, stale_recoveries, last_error FROM %i WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s LIMIT 1",
					$table,
					$row_id,
					$claim_attempt,
					$claim_started
				),
				ARRAY_A
			);
			if (!is_array($row) || empty($row['id'])) {
				return 0;
			}

			$next_recovery = $unit_recovered
				? $unit_recovery_count
				: min(65535, max(0, (int) ($row['stale_recoveries'] ?? 0)) + 1);
			$next_failures = $unit_recovered ? $unit_recovery_failures : max(0, (int) ($row['consecutive_failures'] ?? 0)) + ($fatal ? 1 : 0);
			$failure_limit = max(1, (int) apply_filters('ultracache_media_queue_max_consecutive_failures', 3, (int) $row['attachment_id'], (string) ($row['requested_format'] ?: $row['format'])));
			$status = $unit_recovered ? $unit_recovery_status : (($fatal ? $next_failures >= $failure_limit : $next_recovery >= $this->get_media_queue_max_stale_recoveries()) ? 'failed' : 'pending');
			$terminal = 'failed' === $status;
			$error = $unit_recovered ? $unit_recovery_error : ($terminal ? 'media_worker_stale_recovery_limit' : 'media_worker_terminated');
			$now = current_time('mysql');
			$completed_at = $terminal ? $now : '';
			$persisted_parent_error = 0 === strpos((string) ($row['last_error'] ?? ''), '__ultracache_force_regenerate__:')
				? (string) $row['last_error']
				: ($fatal ? $fatal_detail : $error);
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = %s, stale_recoveries = %d, consecutive_failures = %d, last_error = %s, updated_at = %s, started_at = NULL, completed_at = NULLIF(%s, '') WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
					$table,
					$status,
					$next_recovery,
					$next_failures,
					$persisted_parent_error,
					$now,
					$completed_at,
					$row_id,
					$claim_attempt,
					$claim_started
				)
			);
			if (1 !== (int) $result) {
				return 0;
			}

			if ($unit_id > 0 && method_exists($this, 'reconcile_media_queue_parent_ids_after_unit_recovery')) {
				$this->reconcile_media_queue_parent_ids_after_unit_recovery(array($row_id));
			}
			$this->release_media_queue_process_lock($this->media_queue_owned_process_token);
			try {
				Ultra_Cache_Error_History::record('media_worker', $fatal ? 'media_worker_fatal_error' : $error,
					$fatal ? $fatal_detail : 'Media worker ended before recording its result; its interrupted claim was recovered.', array(
						'stage' => 'claim_recovery', 'detail' => wp_json_encode(array('queueId' => $row_id, 'unitId' => $unit_id, 'attempt' => $claim_attempt, 'staleRecoveries' => $next_recovery)),
					));
			} catch (Throwable $history_error) {
				try { error_log('UltraCache media worker recovery diagnostics: ' . $history_error->getMessage()); }
				catch (Throwable $ignored) { /* Recovery and independent work remain effective. */ }
			}
			$this->invalidate_media_work_summary_cache();
			// A terminal unit must not cancel dispatch for independent queued work.
			if (method_exists($this, 'schedule_background_generation_queue')) {
				$this->schedule_background_generation_queue(15);
			}
			return 1;
		}


		/**
		 * Return processing rows that can be recovered manually because no live
		 * media processor lease currently owns them.
		 *
		 * @param string $format Queue format.
		 * @return int
		 */
		private function get_media_queue_recoverable_interrupted_count($format = 'best') {
			if (!$this->media_queue_table_exists()) {
				return 0;
			}
			if (function_exists('ultracache_get_lock')) {
				$lock = ultracache_get_lock(self::MEDIA_QUEUE_PROCESS_LOCK, true);
				if ($this->media_queue_process_lock_active($lock)) {
					return 0;
				}
			}
			global $wpdb;
			$table = $this->get_media_queue_table_name();
			$format = $this->normalize_media_queue_format($format);
			return max(0, (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE format = %s AND status = 'processing'",
					$table,
					$format
				)
			));
		}


		/**
		 * Recover abandoned processing rows after the previous worker lease expired.
		 *
		 * A temporary recovery owner is required so status reads and concurrent
		 * dashboard requests can never recycle claims that still belong to a live
		 * worker. The actual reset remains timestamp- and acquisition-guarded.
		 *
		 * @return int Number of recovered rows.
		 */
		private function recover_abandoned_media_queue_claims() {
			if (!$this->ensure_media_queue_table()) {
				return 0;
			}

			$token = $this->acquire_media_queue_process_lock('recovery');
			if ('' === $token) {
				return 0;
			}

			try {
				return $this->reset_stale_media_queue_items($token);
			} finally {
				$this->release_media_queue_process_lock($token);
			}
		}



		/**
		 * Process at most one physical media conversion unit.
		 *
		 * @param int    $attachment_id Attachment ID.
		 * @param string $format        Requested output policy.
		 * @param bool   $only_missing  Whether existing outputs should be skipped.
		 * @param string $lock_token           Optional caller-owned shared lock token.
		 * @param string $manual_session_token Optional dashboard manual-session owner token.
		 * @param bool   $force_regenerate_existing Whether existing optimized outputs should be overwritten.
		 * @param bool   $publish_pages Publish immediately; batch callers own their final publication phase.
		 * @return array<string,mixed>
		 */
		public function process_queued_attachment($attachment_id, $format = 'best', $only_missing = true, $lock_token = '', $manual_session_token = '', $force_regenerate_existing = false, $publish_pages = true) {
			$result = $this->process_queued_attachment_unit_worker(
				$attachment_id,
				$format,
				$only_missing,
				$lock_token,
				$manual_session_token,
				$force_regenerate_existing
			);
			if (!empty($result['unitResultPersisted']) && $this->media_result_has_available_output($result)
				&& !empty($result['sourcePath'])) {
				// Collector relationships identify a physical image, independently
				// of whether its encoder was run by an attachment or local-asset job.
				$source = $this->get_local_image_source_descriptor_from_public_url(ultracache_public_url_from_local_path($result['sourcePath']));
				if ($source) {
					$physical_format = (string) $result['requestedFormat'];
					$result['onDemandAffectedPagePurgeReadyUrls'] = array_values(array_unique(array_merge(
						(array) ($result['onDemandAffectedPagePurgeReadyUrls'] ?? array()),
						$this->mark_on_demand_affected_source_processed('local_asset', $source['source_identity'], 'best', $result, $physical_format))));
					$result = $this->publish_on_demand_media_result($result, 'local_asset', $source['source_identity'], 'best', $physical_format, false);
				}
			}
			return $this->publish_on_demand_media_result($result, 'attachment', hash('sha256', 'attachment:' . absint($attachment_id)), $format, '', $publish_pages);
		}


		private function get_media_queue_work_batch($limit, $format = 'best', $auto_rebuild = true, $migrate_units = true) {
			$limit = max(1, (int) $limit);
			$format = $this->normalize_media_queue_format($format);
			$prepared = $this->get_media_queue_batch(0, max(1, $limit), $format, $auto_rebuild, $migrate_units);
			if (isset($prepared['success']) && !$prepared['success']) { throw new RuntimeException((string) ($prepared['message'] ?? 'The media work batch could not be read.')); }
			if (!$this->ensure_media_queue_table()) { throw new RuntimeException('The media queue storage is unavailable.'); }
			global $wpdb;
			$table = $this->get_media_queue_table_name();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, attachment_id, source_kind, source_identity, source_scope, source_owner, source_relative_path, source_url, format, requested_format, source_mtime, source_size, status, attempts, consecutive_failures, stale_recoveries, last_error FROM %i WHERE format = %s AND status = 'pending' ORDER BY attempts ASC, id ASC LIMIT %d",
					$table,
					$format,
					$limit
				),
				ARRAY_A
			);
			if ('' !== $wpdb->last_error || !is_array($rows)) {
				$error = $this->record_media_queue_storage_failure('select_work', array('format' => $format));
				throw new RuntimeException($error->get_error_message());
			}
			return $rows;
		}


		/** Process one canonical local queue item through the original encoder/claim path. */
		public function process_queued_local_asset_by_id($queue_id, $manual_session_token = '', $force_regenerate_existing = false) {
			if ($this->is_media_background_work_paused()) { return array('success' => false, 'reason' => 'background_paused', 'message' => __('Media generation is paused by an administrator.', 'ultracache')); }
			if ($this->is_manual_media_conversion_active()) {
				if (!$this->owns_manual_media_conversion_session($manual_session_token)) { return array('success' => false, 'reason' => 'manual_session_active', 'message' => __('Dashboard media conversion currently has exclusive queue ownership.', 'ultracache')); }
				if (empty($this->renew_manual_media_conversion_session($manual_session_token)['success'])) { return array('success' => false, 'reason' => 'manual_session_lost', 'message' => __('The dashboard media-conversion session expired or changed owner.', 'ultracache')); }
			}
			$lock_token = $this->acquire_media_queue_process_lock('manual_local_asset');
			if ('' === $lock_token) { return array('success' => false, 'reason' => 'locked', 'message' => __('Another media conversion is already running.', 'ultracache')); }
			try {
				if (!$this->ensure_media_queue_table()) { return $this->media_queue_batch_failure('local_table', __('Media queue storage is unavailable.', 'ultracache')); }
				$this->reset_stale_media_queue_items($lock_token);
				global $wpdb; $table = $this->get_media_queue_table_name();
				$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND source_kind='local_asset'", $table, absint($queue_id)), ARRAY_A);
				if ('' !== $wpdb->last_error) { return $this->media_queue_batch_failure('local_item_read', $wpdb->last_error); }
				if (!$row) { return array('success' => false, 'message' => __('The local image queue item was not found.', 'ultracache')); }
				if ('failed' === $row['status']) { return array('success' => false, 'reason' => 'retry_limit', 'queueStatus' => 'failed', 'failureScope' => 'item', 'failureAttempt' => (int) $row['consecutive_failures'], 'failureDetail' => $row['last_error'], 'sourceFile' => wp_basename($row['source_relative_path'])); }
				if (in_array($row['status'], array('done', 'skipped'), true)) {
					$source = $this->resolve_local_asset_queue_source($row);
					$lookup = $source ? $this->get_existing_collected_image_url_from_public_url($row['source_url'], $row['requested_format']) : false;
					if (!$force_regenerate_existing && $lookup) { return array('success' => true, 'complete' => true, 'alreadyOptimized' => true, 'queueStatus' => $row['status']); }
					$updated = $wpdb->update($table, array('status' => 'pending', 'last_error' => $force_regenerate_existing ? $this->get_media_queue_force_regenerate_marker(0) : ''), array('id' => $row['id']));
					if (false === $updated) { return $this->media_queue_batch_failure('local_item_prepare', $wpdb->last_error); }
					$row['status'] = 'pending';
				}
				$result = $this->process_queued_local_asset($row, $lock_token, true, (bool) $force_regenerate_existing);
				if (empty($result['success']) && 'item' === ($result['failureScope'] ?? '')) { $result['reason'] = 'conversion_failed'; }
				return $result;
			} finally { $this->release_media_queue_process_lock($lock_token); }
		}

		private function resolve_local_asset_queue_source(array $row) {
			$url = esc_url_raw((string) ($row['source_url'] ?? ''));
			$descriptor = function_exists('ultracache_local_public_source_descriptor')
				? ultracache_local_public_source_descriptor($url, array('jpg','jpeg','png','webp','avif'))
				: array();
			if (empty($descriptor)) {
				return array();
			}
			$expected_identity = strtolower((string) ($row['source_identity'] ?? ''));
			if (!hash_equals($expected_identity, strtolower((string) ($descriptor['source_identity'] ?? '')))) {
				return array('identityMismatch' => true);
			}
			return $descriptor;
		}


		private function process_queued_local_asset(array $row, $lock_token, $publish_pages = true, $force_regenerate_existing = false) {
			$force_regenerate_existing = $force_regenerate_existing || null !== $this->parse_media_queue_force_regenerate_marker($row['last_error'] ?? '');
			global $wpdb;
			$table = $this->get_media_queue_table_name();
			$row_id = max(0, (int) ($row['id'] ?? 0));
			$requested_format = strtolower((string) ($row['requested_format'] ?? ''));
			$source_identity = strtolower((string) ($row['source_identity'] ?? ''));
			if ($row_id <= 0 || !in_array($requested_format, array('avif','webp'), true) || !preg_match('/^[a-f0-9]{64}$/', $source_identity)) {
				return array('success' => false, 'queueStatus' => 'failed', 'reason' => 'invalid_local_asset_row', 'message' => __('The local asset queue row is invalid.', 'ultracache'));
			}
			$claim_started = current_time('mysql');
			$claimed = $wpdb->query($wpdb->prepare(
				"UPDATE %i SET status = 'processing', attempts = attempts + 1, started_at = %s, updated_at = %s, completed_at = NULL WHERE id = %d AND status = 'pending'",
				$table,
				$claim_started,
				$claim_started,
				$row_id
			));
			if (1 !== (int) $claimed) {
				return array('success' => false, 'paused' => true, 'reason' => 'already_claimed', 'queueStatus' => 'processing', 'sourceIdentity' => $source_identity);
			}
			$claim_attempt = (int) ($row['attempts'] ?? 0) + 1;
			$this->arm_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started);
			$failure_count = (int) ($row['consecutive_failures'] ?? 0) + 1;
			$max_failures = max(1, (int) apply_filters('ultracache_media_queue_max_consecutive_failures', 3, 0, $requested_format));
			try {
				if (!$this->renew_media_queue_process_lock($lock_token, 'local_asset')) {
					return array('success' => false, 'paused' => true, 'reason' => 'lease_lost', 'queueStatus' => 'processing', 'sourceIdentity' => $source_identity);
				}
				$source = $this->resolve_local_asset_queue_source($row);
				if (!empty($source['identityMismatch'])) {
					$result = array('success' => false, 'failureCode' => 'source_identity_changed', 'failureDetail' => 'The canonical local asset identity changed before conversion.', 'converted' => false, 'complete' => false);
				} elseif (empty($source)) {
					$result = array('success' => true, 'converted' => false, 'complete' => true, 'skippedReason' => 'source_missing', 'sourceMissing' => true);
				} else {
					$fingerprint = $this->get_optimized_source_fingerprint((string) $source['local_path'], true);
					$fingerprint_updated_at = current_time('mysql');
					$fingerprint_persisted = $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i SET source_mtime = %d, source_size = %d, updated_at = %s WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
							$table,
							(int) ($fingerprint['mtime'] ?? 0),
							(int) ($fingerprint['size'] ?? 0),
							$fingerprint_updated_at,
							$row_id,
							$claim_attempt,
							$claim_started
						)
					);
					if (false === $fingerprint_persisted) {
						return array('success' => false, 'paused' => true, 'reason' => 'fingerprint_persist_failed', 'queueStatus' => 'processing', 'sourceIdentity' => $source_identity);
					}

					// MySQL/MariaDB report changed rows, not matched rows. A freshly queued local
					// asset already carries the same source mtime/size, and the claim plus this
					// fingerprint write may occur in the same one-second timestamp precision.
					// In that valid no-op case the UPDATE returns 0, so confirm the guarded
					// claim still exists instead of misclassifying it as a stale worker.
					if (0 === (int) $fingerprint_persisted) {
						$claim_still_current = (bool) $wpdb->get_var(
							$wpdb->prepare(
								"SELECT 1 FROM %i WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s LIMIT 1",
								$table,
								$row_id,
								$claim_attempt,
								$claim_started
							)
						);
						if (!$claim_still_current) {
							return array('success' => false, 'paused' => true, 'reason' => 'stale_claim', 'queueStatus' => 'failed', 'sourceIdentity' => $source_identity);
						}
					}
					$plan = $this->describe_collected_image((string) $row['source_url'], $requested_format);
					if (!$plan) { throw new RuntimeException('The queued image source could not be identified.'); }
					if (isset($plan['original_url']) || (!$force_regenerate_existing && $this->collected_image_is_ready($plan))) {
						$result = array('success' => true, 'converted' => false, 'complete' => true, 'alreadyOptimized' => true, 'skippedReason' => 'already_optimized');
					} else {
						$generated = $this->generate_collected_image($plan);
						if (!is_wp_error($generated) && $generated) {
							$result = array('success' => true, 'converted' => true, 'complete' => true, $requested_format => 1, 'workCompletedThisRun' => 1, 'generatedPath' => $generated);
						} else {
							$failure = $this->get_last_media_conversion_failure();
							if (is_wp_error($generated) && empty($failure['skippedReason'])) {
								$failure['failureCode'] = $generated->get_error_code();
								$failure['failureDetail'] = $generated->get_error_message();
							}
							$skip = (string) ($failure['skippedReason'] ?? '');
							$result = '' !== $skip
								? array('success' => true, 'converted' => false, 'complete' => true, 'skippedReason' => $skip, 'skipDetail' => (string) ($failure['skipDetail'] ?? ''))
								: array('success' => false, 'converted' => false, 'complete' => false, 'failureCode' => (string) ($failure['failureCode'] ?? 'conversion_failed'), 'failureDetail' => (string) ($failure['failureDetail'] ?? __('Local asset conversion failed.', 'ultracache')), 'failureStage' => (string) ($failure['failureStage'] ?? 'encode'), 'encoderAttempts' => (array) ($failure['encoderAttempts'] ?? array()));
						}
					}
				}
				$process_lease_owned = $this->renew_media_queue_process_lock($lock_token, 'local_asset');
				if ($this->is_media_background_work_paused() || !$process_lease_owned) {
					return array_merge(
						$result,
						array(
							'success' => false,
							'paused' => true,
							'reason' => $process_lease_owned ? 'background_paused' : 'lease_lost',
							'queueStatus' => 'processing',
							'sourceIdentity' => $source_identity,
						)
					);
				}
				if (empty($result['success'])) {
					$status = $failure_count >= $max_failures ? 'failed' : 'pending';
					$error = (string) ($result['failureDetail'] ?? __('Local asset conversion failed.', 'ultracache'));
				} else {
					$status = !empty($result['converted']) ? 'done' : 'skipped';
					$error = '';
				}
				if ($force_regenerate_existing && empty($result['success'])) { $error = $this->get_media_queue_force_regenerate_marker(0) . "\n" . $error; }
				$updated = current_time('mysql');
				$completed = in_array($status, array('done','skipped','failed'), true) ? $updated : '';
				$persisted = $wpdb->query($wpdb->prepare(
					"UPDATE %i SET status = %s, consecutive_failures = %d, last_error = %s, updated_at = %s, started_at = NULL, completed_at = NULLIF(%s, '') WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
					$table,
					$status,
					empty($result['success']) ? $failure_count : 0,
					$error,
					$updated,
					$completed,
					$row_id,
					$claim_attempt,
					$claim_started
				));
				if (1 !== (int) $persisted) {
					$error = false === $persisted ? $this->record_media_queue_storage_failure('local_asset_result', array('source_identity' => $source_identity)) : null;
					$this->clear_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started);
					return array_merge($result, array('success' => false, 'paused' => true, 'reason' => 'stale_claim', 'queueStatus' => 'failed', 'sourceIdentity' => $source_identity,
						'failureScope' => 'queue', 'unitResultPersisted' => false, 'parentResultPersisted' => false, 'failureStage' => 'queue_result',
						'failureCode' => is_wp_error($error) ? $error->get_error_code() : 'media_queue_local_asset_stale_claim',
						'failureDetail' => is_wp_error($error) ? $error->get_error_message() : 'The local asset queue claim changed before its result could be saved.'));
				}
				$this->clear_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started);
				$result['queueStatus'] = $status;
				$result['unitResultPersisted'] = true;
				$result['parentResultPersisted'] = true;
				$result['failureScope'] = empty($result['success']) ? 'item' : '';
				$result['failureAttempt'] = empty($result['success']) ? $failure_count : 0;
				$result['failureLimit'] = $max_failures;
				$result['sourceFile'] = wp_basename((string) ($source['local_path'] ?? $row['source_relative_path'] ?? ''));
				$result['queueId'] = $row_id;
				$result['workCompletedThisRun'] = 1;
				$result['sourceIdentity'] = $source_identity;
				$result['requestedFormat'] = $requested_format;
				if (empty($result['success'])) {
					Ultra_Cache_Error_History::record('media_conversion', $result['failureCode'] ?? 'local_asset_conversion_failed', $error ?: __('Local image conversion failed.', 'ultracache'), array('source_kind' => 'local_asset', 'source_identity' => $source_identity, 'requested_format' => $requested_format));
				}
				$result['onDemandAffectedPagePurgeReadyUrls'] = in_array($status, array('done','skipped'), true)
					? $this->mark_on_demand_affected_source_processed('local_asset', $source_identity, 'best', $result, $requested_format)
					: array();
				return $this->publish_on_demand_media_result($result, 'local_asset', $source_identity, 'best', $requested_format, $publish_pages);
			} catch (Throwable $e) {
				$error_detail = $force_regenerate_existing ? $this->get_media_queue_force_regenerate_marker(0) . "\n" . $e->getMessage() : $e->getMessage();
				$status = $failure_count >= $max_failures ? 'failed' : 'pending';
				$updated = current_time('mysql');
				$completed = 'failed' === $status ? $updated : '';
				$persisted = $wpdb->query($wpdb->prepare(
					"UPDATE %i SET status = %s, consecutive_failures = %d, last_error = %s, updated_at = %s, started_at = NULL, completed_at = NULLIF(%s, '') WHERE id = %d AND status = 'processing' AND attempts = %d AND started_at = %s",
					$table, $status, $failure_count, $error_detail, $updated, $completed, $row_id, $claim_attempt, $claim_started
				));
				$this->clear_media_queue_shutdown_claim($row_id, $claim_attempt, $claim_started);
				if (1 !== (int) $persisted) {
					$error = false === $persisted ? $this->record_media_queue_storage_failure('local_asset_exception_result', array('source_identity' => $source_identity)) : null;
					return array('success' => false, 'queueStatus' => 'failed', 'reason' => 'stale_claim', 'failureScope' => 'queue', 'unitResultPersisted' => false, 'parentResultPersisted' => false,
						'failureCode' => is_wp_error($error) ? $error->get_error_code() : 'media_queue_local_asset_stale_claim', 'failureStage' => 'queue_result',
						'failureDetail' => is_wp_error($error) ? $error->get_error_message() : __('The media worker lost its queue claim before the exception could be saved.', 'ultracache'),
						'message' => __('The media worker lost its queue claim before the exception could be saved.', 'ultracache'), 'sourceIdentity' => $source_identity, 'onDemandAffectedPagePurgeReadyUrls' => array());
				}
				Ultra_Cache_Error_History::record('media_conversion', 'local_asset_exception', $e->getMessage(), array('source_kind' => 'local_asset', 'source_identity' => $source_identity, 'requested_format' => $requested_format));
				return array('success' => false, 'queueStatus' => $status, 'reason' => 'conversion_failed', 'message' => $e->getMessage(), 'failureDetail' => $e->getMessage(), 'failureCode' => 'local_asset_exception', 'failureStage' => 'exception',
					'failureScope' => 'item', 'unitResultPersisted' => true, 'parentResultPersisted' => true, 'queueId' => $row_id, 'failureAttempt' => $failure_count, 'failureLimit' => $max_failures,
					'sourceIdentity' => $source_identity, 'workCompletedThisRun' => 1, 'onDemandAffectedPagePurgeReadyUrls' => array());
			} finally {
				// Cooperative early returns release the exact claim without consuming a
				// stale-worker recovery. A fatal/terminated request skips this path and
				// is recovered by the registered shutdown callback.
				$this->release_interrupted_media_queue_claim_to_pending();
			}
		}


		/** Keep the actual item/encoder/queue cause separate from batch execution. */
		private function media_queue_result_failure_details(array $result, array $queue_item = array()) {
			return array(
				'attachmentId' => absint($result['attachment_id'] ?? $queue_item['attachment_id'] ?? 0),
				'unitId' => absint($result['unitId'] ?? 0),
				'queueId' => absint($result['queueId'] ?? $queue_item['id'] ?? 0),
				'sourceFile' => wp_basename((string) ($result['sourceFile'] ?? $result['sourcePath'] ?? $queue_item['source_relative_path'] ?? '')),
				'sourceIdentity' => (string) ($result['sourceIdentity'] ?? ''),
				'format' => (string) ($result['attemptedFormat'] ?? $result['requestedFormat'] ?? ''),
				'code' => (string) ($result['failureCode'] ?? $result['reason'] ?? 'media_queue_operation_failed'),
				'stage' => (string) ($result['failureStage'] ?? 'queue'),
				'message' => (string) ($result['failureDetail'] ?? $result['message'] ?? $result['reason'] ?? 'The media queue operation failed.'),
				'attempt' => (int) ($result['failureAttempt'] ?? 0),
				'retryLimit' => (int) ($result['failureLimit'] ?? 0),
				'status' => 'queue' === ($result['failureScope'] ?? '') && empty($result['unitResultPersisted'])
					? 'uncommitted' : (string) ($result['unitStatus'] ?? $result['queueStatus'] ?? ''),
				'unitResultPersisted' => !empty($result['unitResultPersisted']),
				'parentResultPersisted' => !empty($result['parentResultPersisted']),
				'encoderAttempts' => (array) ($result['encoderAttempts'] ?? array()),
			);
		}

		/**
		 * Process physical media work, optionally in a caller-selected batch.
		 *
		 * @param array<string,mixed> $args Batch arguments. Optional attachment_ids scope exact queue work without rebuilding the global queue.
		 * @return array<string,mixed>
		 */
		public function process_media_queue_batch(array $args = array()) {
			if ($this->is_media_background_work_paused()) {
				$status = $this->get_media_queue_status($args['format'] ?? 'best');
				return array_merge(
					array(
						'success'     => false,
						'paused'      => true,
						'reason'      => 'background_paused',
						'pauseReason' => 'background_paused',
						'message'     => __('Media generation is paused by an administrator.', 'ultracache'),
					),
					$status
				);
			}

			if ($this->is_manual_media_conversion_active()) {
				$status = $this->get_media_queue_status($args['format'] ?? 'best');
				return array_merge(
					array(
						'success'     => false,
						'paused'      => true,
						'reason'      => 'manual_session_active',
						'pauseReason' => 'manual_session_active',
						'message'     => __('Dashboard media conversion currently has exclusive queue ownership.', 'ultracache'),
					),
					$status
				);
			}

			if (Ultra_Cache_WP::is_manual_warmup_blocking_cron(false)) {
				return array_merge($this->get_media_queue_status($args['format'] ?? 'best'), array(
					'success' => false, 'paused' => true, 'reason' => 'foreground_warm_active',
					'pauseReason' => 'foreground_warm_active',
					'message' => __('Background image optimization is yielding to the requested Warm.', 'ultracache'),
				));
			}

			// A positive caller-selected batch size remains a batch size. The
			// background owner uses zero to continue until actual work is exhausted.
			$limit        = isset($args['limit']) ? (0 === (int) $args['limit'] ? 0 : max(1, (int) $args['limit'])) : 1;
			$format       = $this->normalize_media_queue_format($args['format'] ?? 'best');
			$only_missing = array_key_exists('only_missing', $args) ? (bool) $args['only_missing'] : true;
			$auto_rebuild = array_key_exists('auto_rebuild', $args) ? (bool) $args['auto_rebuild'] : true;
			$scoped_attachment_ids = array_values(array_filter(array_unique(array_map(
				'absint',
				is_array($args['attachment_ids'] ?? null) ? $args['attachment_ids'] : array()
			))));
			$should_cancel = isset($args['should_cancel']) && is_callable($args['should_cancel']) ? $args['should_cancel'] : null;
			$request_settings = 0 === $limit ? maybe_serialize(get_option(ULTRACACHE_SETTINGS_KEY, array())) : null;
			$lock_token = $this->acquire_media_queue_process_lock('batch');

			if ('' === $lock_token) {
				$status = $this->get_media_queue_status($format);
				return array_merge(array('success' => false, 'paused' => true, 'reason' => 'locked', 'pauseReason' => 'locked'), $status);
			}

			$dispatch_token = (string) ($args['background_dispatch_token'] ?? '');
			if ('' !== $dispatch_token) {
				// Only the actual processor owner may release its dispatch on exit.
				// Recover the interrupted claim before admitting another worker.
				$finish_worker = function ($fatal_error = null) use ($lock_token, $dispatch_token) {
					try {
						if (hash_equals($lock_token, $this->media_queue_owned_process_token)) {
							$this->recover_interrupted_media_queue_claim_on_shutdown($fatal_error);
						}
					} catch (Throwable $recovery_error) {
						error_log('UltraCache background media recovery: ' . $recovery_error->getMessage());
					} finally {
						try { $this->release_media_queue_process_lock($lock_token); }
						finally { $this->release_background_generation_dispatch_lock($dispatch_token); }
					}
				};
				register_shutdown_function($finish_worker);
				// Core can terminate shutdown after rendering its fatal message.
				add_filter('wp_php_error_message', static function ($message, $error) use ($finish_worker) {
					$finish_worker($error);
					return $message;
				}, 9, 2);
			}

			$processed           = 0; // Legacy alias: parent queue rows touched in this batch.
			$units_processed     = 0; // Legacy alias: physical unit attempts in this batch.
			$attachment_touches  = 0;
			$local_asset_touches = 0;
			$attachments_completed = 0;
			$attachments_failed_terminal = 0;
			$local_assets_completed = 0;
			$local_assets_failed_terminal = 0;
			$units_resolved      = 0;
			$units_skipped       = 0;
			$units_already_optimized = 0;
			$unit_failure_attempts = 0;
			$terminal_unit_failures = 0;
			$generated_avif      = 0;
			$generated_webp      = 0;
			$failed              = 0;
			$item_failures = array();
			$batch_error = array();
			$persisted_results = 0;
			$skipped             = 0;
			$already_optimized   = 0;
			$affected_page_purge_ready_urls = array();
			$affected_page_purged = 0;
			$cancelled = false;
			$background_paused = false;
			$manual_session_active = false;
			$foreground_warm_active = false;
			$lease_lost = false;
			$configuration_changed = false;
			$native_time_limit_reached = false;
			$native_seconds = 0 === $limit ? max(0, (int) ini_get('max_execution_time')) : 0;
			$native_deadline = $native_seconds > 0 ? (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + $native_seconds : 0;
			$previous_item_seconds = 0;
			$recovered_stale_claims = 0;
			$unit_migration = array(
				'success'        => true,
				'processed'      => 0,
				'failed'         => 0,
				'changedParents' => 0,
				'changedUnits'   => 0,
				'complete'       => !empty($scoped_attachment_ids),
			);

			try {
				if (empty($scoped_attachment_ids)) {
					$unit_migration = $this->run_media_queue_units_migration_maintenance(max(25, $limit), 2.0);
				}
				$recovered_stale_claims = $this->reset_stale_media_queue_items($lock_token);
				if (!$this->renew_media_queue_process_lock($lock_token, 'batch')) {
					$lease_lost = true;
				}
				if (!empty($scoped_attachment_ids)) {
					$batch_items = array_map(static function ($attachment_id) { return array('source_kind' => 'attachment', 'attachment_id' => (int) $attachment_id); },
						$limit > 0 ? array_slice($scoped_attachment_ids, 0, $limit) : $scoped_attachment_ids);
				} elseif (0 === $limit) {
					// Claim the next physical file after the preceding result was saved.
					// Do not preload a library or restart WordPress between those files.
					$batch_items = (function () use ($format, $auto_rebuild) {
						while ($items = $this->get_media_queue_work_batch(1, $format, $auto_rebuild, false)) {
							yield reset($items);
						}
					})();
				} else {
					$batch_items = $this->get_media_queue_work_batch($limit, $format, $auto_rebuild, false);
				}
				foreach ($batch_items as $queue_item) {
					if ($this->is_media_background_work_paused()) {
						$background_paused = true;
						break;
					}
					if ($this->is_manual_media_conversion_active()) {
						$manual_session_active = true;
						break;
					}
					if (Ultra_Cache_WP::is_manual_warmup_blocking_cron(false)) {
						$foreground_warm_active = true;
						break;
					}
					$attachment_id = is_array($queue_item) ? (int) ($queue_item['attachment_id'] ?? 0) : (int) $queue_item;
					if ($lease_lost) {
						break;
					}
					if (is_callable($should_cancel) && call_user_func($should_cancel)) {
						$cancelled = true;
						break;
					}
					if (0 === $limit && $processed > 0) {
						global $wpdb;
						$stored_settings = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, ULTRACACHE_SETTINGS_KEY));
						if ('' !== (string) $wpdb->last_error) {
							throw new RuntimeException('Media settings could not be read between files: ' . $wpdb->last_error);
						}
						if ($stored_settings !== $request_settings) {
							$configuration_changed = true;
							break;
						}
					}
					// An unbounded drain still belongs to a PHP request with its native
					// execution limit. Hand off before claiming another file when the
					// remaining request time cannot accommodate the preceding step.
					// Unlimited PHP retains the single-worker drain; no per-file quota
					// or independent UltraCache execution deadline is introduced.
					if ($native_deadline > 0 && $processed > 0 && microtime(true) + $previous_item_seconds >= $native_deadline) {
						$native_time_limit_reached = true;
						break;
					}
					$item_started_at = microtime(true);
					if (!$this->renew_media_queue_process_lock($lock_token, 'batch')) {
						$lease_lost = true;
						break;
					}

					$is_local_asset = is_array($queue_item) && 'local_asset' === (string) ($queue_item['source_kind'] ?? '');
					$result = $is_local_asset
						? $this->process_queued_local_asset($queue_item, $lock_token, 0 === $limit)
						: $this->process_queued_attachment((int) $attachment_id, $format, $only_missing, $lock_token, '', false, 0 === $limit);
					$processed++;
					if ($is_local_asset) {
						$local_asset_touches++;
					} else {
						$attachment_touches++;
					}
					$unit_attempts = max(0, (int) ($result['workCompletedThisRun'] ?? 0));
					$units_processed += $unit_attempts;
					$generated_avif  += (int) ($result['avif'] ?? 0);
					$generated_webp  += (int) ($result['webp'] ?? 0);
					$queue_status = (string) ($result['queueStatus'] ?? '');
					$unit_status = (string) ($result['unitStatus'] ?? '');
					if (!empty($result['unitResultPersisted']) || !empty($result['parentResultPersisted'])) { $persisted_results++; }
					if (empty($result['success']) && 'lease_lost' !== (string) ($result['reason'] ?? '')) {
						$detail = $this->media_queue_result_failure_details($result, (array) $queue_item);
						if ('item' === ($result['failureScope'] ?? '') && (!empty($result['unitResultPersisted']) || !empty($result['parentResultPersisted']))) {
							$item_failures[] = $detail;
						} elseif (empty($batch_error)) {
							$batch_error = $detail;
						}
					}
					$physical_status = $is_local_asset ? $queue_status : $unit_status;
					if ($unit_attempts > 0 && !empty($result['unitResultPersisted']) && in_array($physical_status, array('done', 'skipped', 'failed'), true)) {
						$units_resolved += $unit_attempts;
					}
					$unit_already_optimized = $unit_attempts > 0 && (
						!empty($result['alreadyOptimized'])
						|| 'already_optimized' === (string) ($result['skippedReason'] ?? '')
					);
					if ($unit_already_optimized) {
						$units_already_optimized += $unit_attempts;
					} elseif ($unit_attempts > 0 && 'skipped' === $physical_status) {
						$units_skipped += $unit_attempts;
					}
					$conversion_failure = $unit_attempts > 0
						&& empty($result['success'])
						&& in_array($physical_status, array('pending', 'failed'), true);
					if ($conversion_failure) {
						$unit_failure_attempts += $unit_attempts;
					}
					if ($unit_attempts > 0 && 'failed' === $physical_status) {
						$terminal_unit_failures += $unit_attempts;
					}
					if (!$is_local_asset && in_array($queue_status, array('done', 'skipped'), true)) {
						$attachments_completed++;
					} elseif (!$is_local_asset && 'failed' === $queue_status) {
						$attachments_failed_terminal++;
					} elseif ($is_local_asset && in_array($queue_status, array('done', 'skipped'), true)) {
						$local_assets_completed++;
					} elseif ($is_local_asset && 'failed' === $queue_status) {
						$local_assets_failed_terminal++;
					}
					if ('lease_lost' === (string) ($result['reason'] ?? '')) {
						$lease_lost = true;
					} elseif (empty($result['success']) || 'failed' === $queue_status) {
						$failed++;
					} elseif ('skipped' === $queue_status) {
						if (!empty($result['alreadyOptimized']) || 'already_optimized' === (string) ($result['skippedReason'] ?? '')) {
							$already_optimized++;
						} else {
							$skipped++;
						}
					}
					$affected_page_purged += (int) ($result['onDemandAffectedPagesPurged'] ?? 0);
					foreach ((array) ($result['onDemandAffectedPagePurgeReadyUrls'] ?? array()) as $ready_url) {
						$affected_page_purge_ready_urls[(string) $ready_url] = (string) $ready_url;
					}
					if ($lease_lost) {
						break;
					}
					if ('queue' === ($result['failureScope'] ?? '')) { break; }
					if (is_callable($should_cancel) && call_user_func($should_cancel)) {
						$cancelled = true;
						break;
					}
					if (!$this->renew_media_queue_process_lock($lock_token, 'batch')) {
						$lease_lost = true;
						break;
					}
					$previous_item_seconds = microtime(true) - $item_started_at;
				}
			} catch (Throwable $error) {
				if (empty($batch_error)) { $batch_error = array('code' => 'media_queue_batch_exception', 'stage' => 'batch', 'message' => $error->getMessage()); }
				try { Ultra_Cache_Error_History::record('media_queue', 'batch_execution_failed', $error->getMessage(), array('stage' => 'batch')); }
				catch (Throwable $ignored) { /* The original queue failure remains the operation result. */ }
			} finally {
				// Publish remaining page-only recovery and retry any publication
				// that failed independently of an already saved conversion result.
				try {
					$affected_page_purged += $this->purge_ready_on_demand_affected_pages($affected_page_purge_ready_urls);
				} catch (Throwable $publication_error) {
					$this->record_media_page_publication_failure('batch_publication', $publication_error->getMessage());
				} finally {
					$this->release_media_queue_process_lock($lock_token);
				}
			}

			$status                = $this->get_media_queue_status($format);
			$batch_limit_reached   = $limit > 0 && !empty($status['pending']) && $processed >= $limit;
			$pause_reason          = '';
			if (empty($batch_error) && (int) ($unit_migration['failed'] ?? 0) > 0) {
				$batch_error = array('code' => 'unit_inventory_failed', 'stage' => 'inventory', 'message' => (string) (($unit_migration['lastError'] ?? '') ?: ($unit_migration['error'] ?? '') ?: 'Physical media inventory could not be prepared.'));
			}
			if ($background_paused) {
				$pause_reason = 'background_paused';
			} elseif ($manual_session_active) {
				$pause_reason = 'manual_session_active';
			} elseif ($foreground_warm_active) {
				$pause_reason = 'foreground_warm_active';
			} elseif ($cancelled) {
				$pause_reason = 'cancelled';
			} elseif ($lease_lost) {
				$pause_reason = 'lease_lost';
			} elseif ($configuration_changed) {
				$pause_reason = 'configuration_changed';
			} elseif ($native_time_limit_reached) {
				$pause_reason = 'native_execution_limit';
			} elseif ($batch_limit_reached) {
				$pause_reason = 'batch_limit';
			} elseif ($processed <= 0 && (int) ($unit_migration['failed'] ?? 0) > 0) {
				$pause_reason = 'unit_inventory_failed';
			}

			return array_merge(
				array(
					'success'                      => 0 === $failed && empty($batch_error) && 0 === max(0, (int) ($unit_migration['failed'] ?? 0)) && !$lease_lost && !$background_paused && !$manual_session_active && !$foreground_warm_active && !$cancelled,
					'batchCompleted'               => empty($batch_error) && !$lease_lost && !$background_paused && !$manual_session_active && !$foreground_warm_active && !$cancelled,
					'batchError'                   => $batch_error,
					'itemFailures'                 => $item_failures,
					'persistedResultsThisRun'       => $persisted_results,
					'hasPersistedProgress'          => $persisted_results > 0 || (int) ($unit_migration['processed'] ?? 0) > 0,
					'paused'                       => $background_paused || $manual_session_active || $foreground_warm_active || $cancelled || $lease_lost,
					'processed'                    => $processed,
					'parentsTouchedThisRun'        => $processed,
					'attachmentsTouchedThisRun'    => $attachment_touches,
					'localAssetsTouchedThisRun'     => $local_asset_touches,
					'attachmentsCompletedThisRun'  => $attachments_completed,
					'attachmentsFailedThisRun'     => $attachments_failed_terminal,
					'attachmentsProcessedThisRun'  => $attachments_completed + $attachments_failed_terminal,
					'localAssetsCompletedThisRun'   => $local_assets_completed,
					'localAssetsFailedThisRun'      => $local_assets_failed_terminal,
					'localAssetsProcessedThisRun'   => $local_assets_completed + $local_assets_failed_terminal,
					'unitsProcessed'               => $units_processed,
					'unitAttemptsThisRun'          => $units_processed,
					'unitsResolvedThisRun'         => $units_resolved,
					'unitsSkippedThisRun'          => $units_skipped,
					'unitsAlreadyOptimizedThisRun' => $units_already_optimized,
					'unitsGeneratedThisRun'        => $generated_avif + $generated_webp,
					'unitFailuresThisRun'          => $unit_failure_attempts,
					'terminalUnitFailuresThisRun'  => $terminal_unit_failures,
					'avif'                         => $generated_avif,
					'webp'                         => $generated_webp,
					'failedThisRun'                => $failed,
					'skippedThisRun'               => $skipped,
					'alreadyOptimizedThisRun'      => $already_optimized,
					'batchLimitReached'            => $batch_limit_reached,
					'timeBudgetReached'            => $native_time_limit_reached,
					'memoryBudgetReached'          => false,
					'configurationChanged'         => $configuration_changed,
					'cancelled'                    => $cancelled,
					'leaseLost'                    => $lease_lost,
					'recoveredStaleClaims'         => $recovered_stale_claims,
					'physicalUnitMigration'         => $unit_migration,
					'unitMigrationParentsThisRun'  => max(0, (int) ($unit_migration['processed'] ?? 0)),
					'unitMigrationFailuresThisRun' => max(0, (int) ($unit_migration['failed'] ?? 0)),
					'unitMigrationChangedParentsThisRun' => max(0, (int) ($unit_migration['changedParents'] ?? 0)),
					'unitMigrationChangedUnitsThisRun' => max(0, (int) ($unit_migration['changedUnits'] ?? 0)),
					'unitMigrationComplete'        => !empty($unit_migration['complete']),
					'onDemandAffectedPagesReady'   => count($affected_page_purge_ready_urls),
					'onDemandAffectedPagesPurged'  => $affected_page_purged,
					'complete'                     => !empty($status['isComplete']) && !empty($status['unitIsComplete']),
					'pauseReason'                  => $pause_reason,
				),
				$status
			);
		}


		public function retry_failed_media_queue_items($format = 'best') {
			if (!$this->ensure_media_queue_table()) {
				return array('success' => false, 'message' => __('Media queue table unavailable.', 'ultracache'));
			}

			$format = $this->normalize_media_queue_format($format);
			$lock_token = $this->acquire_media_queue_process_lock('retry_failed');
			if ('' === $lock_token) {
				return array_merge(
					array(
						'success' => false,
						'busy' => true,
						'message' => __('A media worker is active. Retry Failed can run after the current image finishes.', 'ultracache'),
					),
					$this->get_media_queue_status($format)
				);
			}

			global $wpdb;
			$table = $this->get_media_queue_table_name();
			$now = current_time('mysql');
			$retried_failed = false;
			$retried_units = 0;
			$retry_errors = array();
			try {
				// Retry Failed is intentionally strict: only terminal failed rows are
				// reset here. Interrupted/stale processing claims belong exclusively
				// to the normal worker-recovery path and must never be stolen by this
				// explicit failed-media action.
				$retried_failed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET status = 'pending', consecutive_failures = 0, stale_recoveries = 0, last_error = CASE WHEN last_error LIKE %s THEN last_error ELSE '' END, updated_at = %s, started_at = NULL, completed_at = NULL WHERE format = %s AND status = 'failed'",
						$table,
						$wpdb->esc_like('__ultracache_force_regenerate__:') . '%',
						$now,
						$format
					)
				);
				if (false === $retried_failed) {
					$cause = (string) ($wpdb->last_error ?: __('Failed media parent rows could not be retried.', 'ultracache'));
					$retry_errors[] = $cause;
					Ultra_Cache_Error_History::record('media_queue', 'retry_failed_parents_update_failed', $cause, array('stage' => 'retry_failed_parents', 'format' => $format));
				}
				$retried_units = $this->retry_media_queue_units_for_parent_format($format);
				if (is_wp_error($retried_units)) { $retry_errors[] = $retried_units->get_error_message(); }
			} finally {
				$this->release_media_queue_process_lock($lock_token);
			}

			$query_failed = false === $retried_failed || false === $retried_units || is_wp_error($retried_units);
			$retried_units = is_numeric($retried_units) ? max(0, (int) $retried_units) : 0;
			$retried_failed = is_numeric($retried_failed) ? max(0, (int) $retried_failed) : 0;
			$retried = $retried_failed;
			if (($retried + $retried_units) > 0) {
				$this->clear_media_stale_worker_state();
				$this->invalidate_media_work_summary_cache();
				if ($this->is_background_media_queue_enabled()) {
					$this->queue_background_generation_dispatch('retry_failed');
					$this->schedule_background_generation_queue(15);
				}
			}

			$status = $this->get_media_queue_status($format);
			return array_merge(
				$status,
				array(
					'success' => !$query_failed,
					'message' => $query_failed ? implode(' | ', array_unique($retry_errors)) : '',
					'partial' => $query_failed && ($retried_failed + $retried_units) > 0,
					'retried' => $retried,
					'retriedUnits' => $retried_units,
					'retriedFailed' => $retried_failed,
					// Compatibility field: Retry Failed no longer recovers processing rows.
					'recoveredInterrupted' => 0,
					'hasMore' => !empty($status['failed']) || !empty($status['unitFailed']),
				)
			);
		}


		public function requeue_completed_media_queue_items_for_regeneration($format = 'best') {
			if (!$this->ensure_media_queue_table() || !$this->ensure_media_queue_units_table()) {
				return array('success' => false, 'message' => __('Media queue storage unavailable.', 'ultracache'));
			}
			global $wpdb;
			$parent_table = $this->get_media_queue_table_name();
			$units_table = $this->get_media_queue_units_table_name();
			$format = $this->normalize_media_queue_format($format);
			$limit = 1000;
			// A homepage local-asset row and an attachment unit can share one
			// uploads output. Leave the alias complete when the selected attachment
			// unit already owns regeneration of that exact source generation.
			$not_covered_by_attachment = $wpdb->prepare(
				"NOT (candidate.source_kind = 'local_asset' AND candidate.source_scope = 'uploads' AND EXISTS (
					SELECT 1 FROM %i units INNER JOIN %i canonical_parent ON canonical_parent.id = units.parent_queue_id
					WHERE canonical_parent.source_kind = 'attachment' AND canonical_parent.format = candidate.format
					AND units.source_relative_path = candidate.source_relative_path AND units.output_format = candidate.requested_format
					AND units.source_mtime = candidate.source_mtime AND units.source_size = candidate.source_size
					AND ((canonical_parent.status IN ('done','skipped') AND units.status = 'done')
						OR (canonical_parent.status = 'pending' AND canonical_parent.last_error = %s AND units.status IN ('pending','processing','done')))
				))",
				$units_table,
				$parent_table,
				$this->get_media_queue_force_regenerate_marker(0)
			);
			$parent_ids = array_map(
				'absint',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT candidate.id FROM %i candidate WHERE candidate.format = %s AND candidate.status IN ('done','skipped') AND " . $not_covered_by_attachment . ' ORDER BY candidate.id ASC LIMIT %d',
						$parent_table,
						$format,
						$limit + 1
					)
				)
			);
			if ('' !== (string) $wpdb->last_error) {
				$cause = (string) $wpdb->last_error;
				Ultra_Cache_Error_History::record('media_queue', 'regeneration_selection_failed', $cause, array('stage' => 'regeneration_select', 'format' => $format));
				return array('success' => false, 'message' => $cause, 'requeued' => 0, 'requeuedUnits' => 0, 'partial' => false, 'hasMore' => true);
			}
			$has_more = count($parent_ids) > $limit;
			$parent_ids = array_slice($parent_ids, 0, $limit);
			$count = 0;
			$unit_count = 0;
			if (!empty($parent_ids)) {
				$now = current_time('mysql');
				foreach (array_chunk($parent_ids, 20) as $chunk) {
					$chunk = array_pad($chunk, 20, 0);
					$updated_units = $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i SET status = 'pending', consecutive_failures = 0, stale_recoveries = 0, failure_code = '', failure_stage = '', failure_detail = '', resolution_code = '', resolution_detail = '', resolution_context = '', encoder_attempts = '', updated_at = %s, started_at = NULL, completed_at = NULL WHERE parent_queue_id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d) AND status <> 'superseded'",
							$units_table,
							$now,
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
					);
					if (false === $updated_units) {
						$unit_count = false;
						break;
					}
					$unit_count += (int) $updated_units;

					$updated_parents = $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i SET status = 'pending', attempts = 0, consecutive_failures = 0, stale_recoveries = 0, last_error = %s, updated_at = %s, started_at = NULL, completed_at = NULL WHERE id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)",
							$parent_table,
							$this->get_media_queue_force_regenerate_marker(0),
							$now,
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
					);
					if (false === $updated_parents) {
						$count = false;
						break;
					}
					$count += (int) $updated_parents;
				}
			}
			$this->invalidate_media_work_summary_cache();
			$status = $this->get_media_queue_status($format);
			return array_merge(
				array(
					'success' => false !== $count && false !== $unit_count,
					'requeued' => is_numeric($count) ? (int) $count : 0,
					'requeuedUnits' => is_numeric($unit_count) ? (int) $unit_count : 0,
					'hasMore' => $has_more,
				),
				$status
			);
		}


		public function clear_completed_media_queue_items($format = 'best') {
			$token = $this->acquire_media_queue_process_lock('clear_completed');
			if ('' === $token) { return array('success' => false, 'busy' => true, 'cleared' => 0); }
			try { return $this->perform_clear_completed_media_queue_items($format); }
			finally { $this->release_media_queue_process_lock($token); }
		}

		private function perform_clear_completed_media_queue_items($format) {
			if (!$this->ensure_media_queue_table()) {
				return array('success' => false, 'message' => __('Media queue table unavailable.', 'ultracache'));
			}
			global $wpdb;
			$table = $this->get_media_queue_table_name();
			$format = $this->normalize_media_queue_format($format);
			$stage = 'resource_tables'; $transaction = false; $delete_attempted = false; $rollback_error = '';
			try {
				// Observe existing optional resources before BEGIN; never run schema DDL inside retirement.
				$refs = $this->get_media_page_refs_table_name();
				$units = $this->get_media_queue_units_table_name();
				$present = array();
				foreach (array('refs' => $refs, 'units' => $units) as $kind => $name) {
					$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
					if ('' !== (string) $wpdb->last_error) { throw new RuntimeException((string) $wpdb->last_error); }
					$present[$kind] = (string) $found === (string) $name;
				}
				$pending_join = ''; $no_pending = '1=1';
				if ($present['refs']) {
					// Reuse actual publication truth, including late converted=0 and typed successful-purge ACKs.
					// A completed no-output association is not outstanding publication merely because it has no ACK.
					$unpublished = str_replace('r.', 'pending.', $this->homepage_media_unpublished_sql());
					$pending_join = $wpdb->prepare(' LEFT JOIN %i pending ON pending.source_kind=q.source_kind AND pending.source_identity=q.source_identity AND pending.format=q.format AND pending.requested_format=q.requested_format AND ', $refs) . $unpublished;
					$no_pending = 'pending.id IS NULL';
				}
				$from = $wpdb->prepare(' FROM %i q', $table) . $pending_join;
				$terminal = $wpdb->prepare("q.format=%s AND q.status IN ('done','skipped')", $format);
				$eligible = $terminal . ' AND ' . $no_pending;
				$stage = 'begin';
				if (false === $wpdb->query('START TRANSACTION')) { throw new RuntimeException((string) $wpdb->last_error); }
				$transaction = true;
				$stage = 'select_history';
				$ids = $wpdb->get_col('SELECT q.id' . $from . ' WHERE ' . $eligible . ' ORDER BY q.id ASC LIMIT 1000 FOR UPDATE');
				if ('' !== (string) $wpdb->last_error || !is_array($ids)) { throw new RuntimeException((string) $wpdb->last_error ?: 'Completed history IDs could not be read.'); }
				$ids = array_map('absint', $ids); $cleared = 0;
				if ($ids) {
					$targets = 'q'; $delete_from = $from;
					if ($present['units']) { $targets .= ', retired_units'; $delete_from .= $wpdb->prepare(' LEFT JOIN %i retired_units ON retired_units.parent_queue_id=q.id', $units); }
					if ($present['refs']) { $targets .= ', retired_refs'; $delete_from .= $wpdb->prepare(' LEFT JOIN %i retired_refs ON retired_refs.source_kind=q.source_kind AND retired_refs.source_identity=q.source_identity AND retired_refs.format=q.format AND retired_refs.requested_format=q.requested_format', $refs); }
					$id_sql = 'q.id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
					$stage = 'retire_history'; $delete_attempted = true;
					// One resource retirement statement rechecks publication at deletion, not only the earlier ID list.
					$deleted = $wpdb->query($wpdb->prepare('DELETE ' . $targets . $delete_from . ' WHERE ' . $eligible . ' AND ' . $id_sql, $ids));
					if (false === $deleted) { throw new RuntimeException((string) $wpdb->last_error); }
					$stage = 'count_retired';
					$remaining = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge(array($table), $ids)));
					if ('' !== (string) $wpdb->last_error || !is_numeric($remaining)) { throw new RuntimeException((string) $wpdb->last_error ?: 'Retired history count could not be read.'); }
					$cleared = count($ids) - (int) $remaining;
				}
				$stage = 'remaining_history';
				$counts = $wpdb->get_row('SELECT COUNT(DISTINCT q.id) AS terminal, COUNT(DISTINCT CASE WHEN ' . $no_pending . ' THEN q.id END) AS eligible' . $from . ' WHERE ' . $terminal, ARRAY_A);
				if ('' !== (string) $wpdb->last_error || !is_array($counts)) { throw new RuntimeException((string) $wpdb->last_error ?: 'Remaining history could not be read.'); }
				$stage = 'commit';
				if (false === $wpdb->query('COMMIT')) { throw new RuntimeException((string) $wpdb->last_error); }
				$transaction = false;
			} catch (Throwable $error) {
				$cause = $error->getMessage();
				if ('' === $cause) { $cause = sprintf(__('Media queue history retirement failed at %s.', 'ultracache'), $stage); }
				if ($transaction && false === $wpdb->query('ROLLBACK')) { $rollback_error = (string) $wpdb->last_error; }
				$this->invalidate_media_work_summary_cache();
				$detail = array('stage' => $stage, 'format' => $format, 'deleteAttempted' => $delete_attempted, 'rollbackError' => $rollback_error);
				$history_error = $this->record_homepage_media_error('queue_history_retirement_failed', $cause, $detail);
				return array('success' => false, 'reason' => 'media_queue_history_clear_failed', 'stage' => $stage, 'message' => $cause, 'cleared' => $delete_attempted ? null : 0, 'hasMore' => false, 'rollbackError' => $rollback_error, 'historyError' => $history_error);
			}
			$this->invalidate_media_work_summary_cache();
			$retained = max(0, (int) $counts['terminal'] - (int) $counts['eligible']);
			$result = array('success' => true, 'reason' => $retained > 0 ? 'completed_history_retained_for_publication' : 'completed_history_cleared', 'cleared' => $cleared, 'retainedForPublication' => $retained, 'eligibleRemaining' => (int) $counts['eligible'], 'hasMore' => (int) $counts['eligible'] > 0,
				'message' => sprintf(__('Cleared %1$d completed media queue history row(s); retained %2$d source row(s) for unfinished page publication.', 'ultracache'), $cleared, $retained));
			// Measurements are independent of the committed retirement. Their failure cannot undo its result.
			try { return array_merge($this->get_media_queue_status($format), $result); }
			catch (Throwable $error) { $result['statusError'] = $error->getMessage(); $result['historyError'] = $this->record_homepage_media_error('queue_history_status_failed', $error->getMessage(), array('stage' => 'status_after_retirement')); return $result; }
		}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
}
