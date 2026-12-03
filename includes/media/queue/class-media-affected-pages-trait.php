<?php
/**
 * UltraCache on-demand affected-page tracking and purge helpers.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Affected_Pages_Trait
{
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache uses private custom media conversion queue tables with validated table identifiers.

	/** Per-request memo for affected-page schema verification capabilities. */
	private $media_page_refs_schema_request_memo = array();

	/** Only failed references in this request; never a reason to reject HTML caching. */
	private $failed_media_reference_keys = array();

	private function reset_media_page_refs_schema_request_memo() {
		$this->media_page_refs_schema_request_memo = array();
	}


		/** No implicit discovery quota. A site extension can explicitly select a limit. */
		private function get_on_demand_queue_max_per_request() {
			$default = defined('ULTRACACHE_MEDIA_ON_DEMAND_QUEUE_MAX_PER_REQUEST') ? (int) ULTRACACHE_MEDIA_ON_DEMAND_QUEUE_MAX_PER_REQUEST : null;
			$context = method_exists($this, 'get_media_generation_context') ? $this->get_media_generation_context() : 'frontend';
			$limit = apply_filters('ultracache_media_on_demand_queue_max_per_request', $default, $context);
			return null === $limit ? null : max(0, (int) $limit);
		}


		/**
		 * Whether the selected discovery operation can process another candidate.
		 *
		 * Only an explicit constant/filter can limit attempts. There is no default
		 * quota or upper clamp on that extension's chosen value.
		 */
		private function can_queue_missing_media_from_lookup() {
			// Stop pauses conversion/dispatch, not the enabled document's discovery.
			// Keep pending work so Resume can process images seen while stopped.
			if (!$this->is_media_optimization_enabled() || !$this->is_generate_on_demand_enabled()) {
				return false;
			}


			// Finalizing a public cache document is page generation even when its
			// worker is REST/CLI. Caller/source labels are diagnostics, not permission
			// to discover the images in that document. Ordinary admin lookups remain
			// distinct from actual public frontend requests.
			if (!$this->media_rewrite_cache_storage_context && !$this->is_frontend_on_demand_request()) {
				return false;
			}

			$max = $this->get_on_demand_queue_max_per_request();
			return null === $max || ($max > 0 && $this->on_demand_queue_discovery_count < $max);
		}


		/**
		 * Count a candidate against an explicitly configured discovery limit.
		 *
		 * Without a site-selected limit, all candidates are attempted. An explicit
		 * limit counts attempts, including already known or unsupported candidates.
		 */
		private function consume_on_demand_queue_discovery_attempt() {
			if (!$this->can_queue_missing_media_from_lookup()) {
				return false;
			}

			$this->on_demand_queue_discovery_count++;
			return true;
		}


		private function get_media_page_refs_table_name() {
			global $wpdb;
			$table = $wpdb->prefix . 'ultracache_media_page_refs';
			return function_exists('ultracache_validate_custom_table_name') ? ultracache_validate_custom_table_name($table, 'media_page_refs') : $table;
		}


		private function media_page_refs_table_exists($force_schema_verify = false) {
			global $wpdb;
			if (!$force_schema_verify && self::MEDIA_PAGE_REFS_DB_VERSION === (string) get_option(self::MEDIA_PAGE_REFS_DB_VERSION_OPTION, '')) {
				return true;
			}
			if (array_key_exists('table_exists', $this->media_page_refs_schema_request_memo)) {
				return (bool) $this->media_page_refs_schema_request_memo['table_exists'];
			}
			$table = $this->get_media_page_refs_table_name();
			$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
			$this->media_page_refs_schema_request_memo['table_exists'] = ((string) $found === (string) $table);
			return (bool) $this->media_page_refs_schema_request_memo['table_exists'];
		}


		private function media_page_refs_index_rows($index_name) {
			global $wpdb;
			$table = $this->get_media_page_refs_table_name();
			if (!array_key_exists('index_rows', $this->media_page_refs_schema_request_memo)) {
				$this->media_page_refs_schema_request_memo['index_rows'] = (array) $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
			}
			$rows = (array) $this->media_page_refs_schema_request_memo['index_rows'];
			$index_name = (string) $index_name;
			$matches = array_values(array_filter((array) $rows, static function ($row) use ($index_name) {
				return $index_name === (string) ($row['Key_name'] ?? '');
			}));
			usort($matches, static function ($left, $right) {
				return ((int) ($left['Seq_in_index'] ?? 0)) <=> ((int) ($right['Seq_in_index'] ?? 0));
			});
			return $matches;
		}


		private function media_page_refs_index_matches($index_name, array $columns, $unique) {
			$rows = $this->media_page_refs_index_rows($index_name);
			if (empty($rows)) {
				return false;
			}
			$actual_columns = array_map(static function ($row) {
				return (string) ($row['Column_name'] ?? '');
			}, $rows);
			$actual_unique = '0' === (string) ($rows[0]['Non_unique'] ?? '1');
			return array_values($columns) === $actual_columns && (bool) $unique === $actual_unique;
		}


		private function media_page_refs_source_contract_exists() {
			if (!$this->media_page_refs_table_exists(true)) {
				return false;
			}
			global $wpdb;
			$table = $this->get_media_page_refs_table_name();
			if (!array_key_exists('source_columns', $this->media_page_refs_schema_request_memo)) {
				$columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table));
				$required = array('source_kind', 'source_identity', 'requested_format', 'purge_attempts');
				$this->media_page_refs_schema_request_memo['source_columns'] = empty(array_diff($required, array_map('strval', (array) $columns)));
			}
			if (!$this->media_page_refs_schema_request_memo['source_columns']) {
				return false;
			}
			return $this->media_page_refs_index_matches(
				'page_source_format',
				array('page_url_hash', 'source_kind', 'source_identity', 'format', 'requested_format'),
				true
			) && $this->media_page_refs_index_matches(
				'page_attachment_format',
				array('page_url_hash', 'attachment_id', 'format'),
				false
			);
		}


		private function deduplicate_media_page_source_references() {
			global $wpdb;
			$table = $this->get_media_page_refs_table_name();
			$duplicates = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT page_url_hash, source_kind, source_identity, format, requested_format, COUNT(*) AS duplicate_count FROM %i GROUP BY page_url_hash, source_kind, source_identity, format, requested_format HAVING COUNT(*) > 1',
					$table
				),
				ARRAY_A
			);
			foreach ((array) $duplicates as $duplicate) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, status, converted, discovered_at, updated_at FROM %i WHERE page_url_hash = %s AND source_kind = %s AND source_identity = %s AND format = %s AND requested_format = %s ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'complete' THEN 1 ELSE 2 END ASC, updated_at DESC, id DESC",
						$table,
						(string) ($duplicate['page_url_hash'] ?? ''),
						(string) ($duplicate['source_kind'] ?? ''),
						(string) ($duplicate['source_identity'] ?? ''),
						(string) ($duplicate['format'] ?? ''),
						(string) ($duplicate['requested_format'] ?? '')
					),
					ARRAY_A
				);
				if (count((array) $rows) < 2) {
					continue;
				}
				array_shift($rows);
				foreach ($rows as $row) {
					$wpdb->delete($table, array('id' => (int) ($row['id'] ?? 0)), array('%d'));
				}
			}
			$remaining = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM (SELECT 1 FROM %i GROUP BY page_url_hash, source_kind, source_identity, format, requested_format HAVING COUNT(*) > 1) duplicate_groups',
					$table
				)
			);
			return 0 === $remaining;
		}


		private function ensure_media_page_refs_source_indexes() {
			global $wpdb;
			$table = $this->get_media_page_refs_table_name();

			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET source_kind = 'attachment', source_identity = SHA2(CONCAT('attachment:', attachment_id), 256), requested_format = '' WHERE attachment_id > 0 AND (source_identity = '' OR source_kind = '')",
					$table
				)
			);

			if (!$this->media_page_refs_index_matches('page_attachment_format', array('page_url_hash', 'attachment_id', 'format'), false)) {
				if (!empty($this->media_page_refs_index_rows('page_attachment_format'))) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Versioned repair of an UltraCache-owned custom-table index whose existing definition cannot be corrected reliably by dbDelta().
					$wpdb->query($wpdb->prepare('ALTER TABLE %i DROP INDEX page_attachment_format', $table));
					$this->reset_media_page_refs_schema_request_memo();
				}
				if (empty($this->media_page_refs_index_rows('page_attachment_format'))) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the verified UltraCache-owned index after the versioned legacy-definition repair above.
					$wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY page_attachment_format (page_url_hash, attachment_id, format)', $table));
					$this->reset_media_page_refs_schema_request_memo();
				}
			}

			if (!$this->media_page_refs_index_matches('page_source_format', array('page_url_hash', 'source_kind', 'source_identity', 'format', 'requested_format'), true)) {
				if (!empty($this->media_page_refs_index_rows('page_source_format'))) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Versioned repair of an UltraCache-owned custom-table index whose existing definition cannot be corrected reliably by dbDelta().
					$wpdb->query($wpdb->prepare('ALTER TABLE %i DROP INDEX page_source_format', $table));
					$this->reset_media_page_refs_schema_request_memo();
				}
				if (!$this->deduplicate_media_page_source_references()) {
					return false;
				}
				if (empty($this->media_page_refs_index_rows('page_source_format'))) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the deduplicated UltraCache-owned unique index after the versioned legacy-definition repair above.
					$wpdb->query($wpdb->prepare('ALTER TABLE %i ADD UNIQUE KEY page_source_format (page_url_hash, source_kind, source_identity, format, requested_format)', $table));
					$this->reset_media_page_refs_schema_request_memo();
				}
			}

			return $this->media_page_refs_source_contract_exists();
		}


		public function ensure_media_page_refs_table($force_schema_verify = false) {
			global $wpdb;

			$table = $this->get_media_page_refs_table_name();
			$version = (string) get_option(self::MEDIA_PAGE_REFS_DB_VERSION_OPTION, '');
			$force_schema_verify = (bool) $force_schema_verify;

			// Normal runtime trusts the stored UltraCache schema version and avoids
			// per-reference SHOW TABLES/COLUMNS/INDEX verification.
			if (!$force_schema_verify && self::MEDIA_PAGE_REFS_DB_VERSION === $version) {
				return true;
			}

			if ($force_schema_verify && self::MEDIA_PAGE_REFS_DB_VERSION === $version && $this->media_page_refs_source_contract_exists()) {
				return true;
			}

			if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
				return $this->media_page_refs_source_contract_exists();
			}
			$this->reset_media_page_refs_schema_request_memo();
			$charset_collate = ultracache_sql_charset_collate();
			$sql = "CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				page_url_hash char(32) NOT NULL,
				page_url text NOT NULL,
				attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
				source_kind varchar(20) NOT NULL DEFAULT 'attachment',
				source_identity char(64) NOT NULL DEFAULT '',
				format varchar(12) NOT NULL DEFAULT 'best',
				requested_format varchar(12) NOT NULL DEFAULT '',
				missing_formats varchar(40) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'pending',
				converted tinyint(1) unsigned NOT NULL DEFAULT 0,
				discovered_at datetime NULL DEFAULT NULL,
				updated_at datetime NULL DEFAULT NULL,
				completed_at datetime NULL DEFAULT NULL,
				purge_ready_at datetime NULL DEFAULT NULL,
				purged_at datetime NULL DEFAULT NULL,
				purge_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				purge_error_stage varchar(64) NOT NULL DEFAULT '',
				purge_error text NULL,
				PRIMARY KEY  (id),
				KEY attachment_format_status (attachment_id, format, status),
				KEY source_format_status (source_kind, source_identity, format, requested_format, status),
				KEY page_status (page_url_hash, status),
				KEY purge_ready (purge_ready_at, purged_at),
				KEY purged_at (purged_at),
				KEY updated_at (updated_at)
			) {$charset_collate};";

			dbDelta($sql);
			$schema_error = (string) $wpdb->last_error;
			if ('' !== $schema_error) {
				// Capture the available DDL cause before migration/verification reads.
				$this->record_homepage_media_error('page_publication_tracking_failed', $schema_error, array('stage' => 'schema-upgrade'));
			}
			// Completed pre-v5 publications kept their old per-reference count.
			// They are not failures in the next shared page-publication cycle.
			$completed_counts = $wpdb->query($wpdb->prepare(
				"UPDATE %i SET purge_attempts = 0 WHERE purge_attempts > 0 AND purged_at IS NOT NULL AND purged_at <> '0000-00-00 00:00:00'",
				$table
			));
			if (false === $completed_counts) {
				$this->record_homepage_media_error('publication_counter_upgrade_failed', (string) $wpdb->last_error, array('stage' => 'retry-state-upgrade'));
			}
			$this->reset_media_page_refs_schema_request_memo();
			if ($this->media_page_refs_table_exists(true) && $this->ensure_media_page_refs_source_indexes()) {
				if ($this->media_page_publication_error_columns_available()) {
					update_option(self::MEDIA_PAGE_REFS_DB_VERSION_OPTION, self::MEDIA_PAGE_REFS_DB_VERSION, false);
				}
				// Missing optional error metadata does not disable the existing reference resource.
				return true;
			}

			return false;
		}


		private function maybe_cleanup_on_demand_affected_page_refs() {
			if (!$this->ensure_media_page_refs_table() || !function_exists('ultracache_acquire_lock')) {
				return;
			}

			// This shared maintenance lease already prevents another cleanup. Read
			// its actual owner before issuing duplicate acquisition writes per image.
			try {
				$current_cleanup = ultracache_get_lock('ultracache_media_page_refs_cleanup_lock', true);
			} catch (Throwable $error) {
				try { Ultra_Cache_Error_History::record('media_reference', 'cleanup_lock_read_failed', $error->getMessage(), array('stage' => 'completed_reference_cleanup')); }
				catch (Throwable $history_error) { error_log('UltraCache media reference cleanup: ' . $error->getMessage() . ' History: ' . $history_error->getMessage()); }
				return;
			}
			if (!empty($current_cleanup) && empty($current_cleanup['expired']) && empty($current_cleanup['payload']['nativeRuntime'])) { return; }

			$cleanup_token = 'media-page-refs-cleanup-' . wp_generate_uuid4();
			if (!ultracache_acquire_lock(
				'ultracache_media_page_refs_cleanup_lock',
				$cleanup_token,
				HOUR_IN_SECONDS,
				array('type' => 'media_page_refs_cleanup', 'startedAt' => time())
			)) {
				return;
			}

			global $wpdb;
			$table = $this->get_media_page_refs_table_name();
			$limit = (int) apply_filters('ultracache_media_page_refs_cleanup_max_deletes_per_run', 250);
			$limit = max(25, min(1000, $limit));
			$purged_cutoff = get_date_from_gmt(gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));


			// Delete only rows that already triggered a page purge. Never delete pending refs here:
			// on very large stores the media queue may legitimately take days to drain.
			$wpdb->query($wpdb->prepare(
				"DELETE FROM %i WHERE status = 'complete' AND purged_at IS NOT NULL AND purged_at <> %s AND purged_at < %s LIMIT %d",
				$table,
				'0000-00-00 00:00:00',
				$purged_cutoff,
				$limit
			));

			// Unpurged completed refs are durable retry work and never age out here.

		}



		private function get_on_demand_affected_source_key($source_kind, $source_identity, $format = 'best', $requested_format = '') {
			$requested_format = in_array(strtolower((string) $requested_format), array('avif', 'webp'), true) ? strtolower((string) $requested_format) : '';
			return sanitize_key((string) $source_kind) . '|' . strtolower((string) $source_identity) . '|' . $this->normalize_media_queue_format($format) . '|' . $requested_format;
		}


		private function get_current_on_demand_affected_page_url() {
			$explicit_page_url = isset($this->media_rewrite_page_url_context)
				? esc_url_raw((string) $this->media_rewrite_page_url_context)
				: '';
			if ('' !== $explicit_page_url) {
				return $this->normalize_on_demand_affected_page_url($explicit_page_url);
			}

			if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
				return '';
			}

			$request_uri = ultracache_server_value('REQUEST_URI');
			if ('' === trim((string) $request_uri)) {
				return '';
			}

			$path = wp_unslash((string) $request_uri);
			$parts = wp_parse_url($path);
			if (is_array($parts) && isset($parts['path'])) {
				$path = (string) $parts['path'] . (isset($parts['query']) && '' !== (string) $parts['query'] ? '?' . (string) $parts['query'] : '');
			}

			$url = $this->normalize_on_demand_affected_page_url(home_url($path));
			if ('' === $url) {
				return '';
			}

			return $url;
		}


		/**
		 * Collapse a page URL to the same logical query dimensions UltraCache can
		 * use for public HTML cache identity.
		 *
		 * Arbitrary crawler/facet/tracking parameters must not create a distinct
		 * media_page_refs graph node unless the parameter is explicitly part of
		 * the page-cache query policy. Valid WPML parameter-language variants are
		 * preserved by the shared query-policy helper.
		 *
		 * @param string $url Absolute public page URL.
		 * @return string
		 */
		private function normalize_on_demand_affected_page_url($url) {
			$url = esc_url_raw((string) $url);
			if ('' === $url) {
				return '';
			}

			$settings = array();
			if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
				$settings = Ultra_Cache_WP::get_settings();
			}
			if (!is_array($settings) || empty($settings)) {
				$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
			}
			$settings = is_array($settings) ? $settings : array();

			if (function_exists('ultracache_normalize_cache_significant_page_url')) {
				$url = ultracache_normalize_cache_significant_page_url($url, $settings);
			} else {
				$url = remove_query_arg(array('ultracache_action', '_wpnonce', 'ultracache_odq_test', 'ultracache_cache_bust'), $url);
				$url = esc_url_raw($url);
			}

			if ('' === $url) {
				return '';
			}
			if (function_exists('ultracache_is_strict_frontend_loopback_url') && !ultracache_is_strict_frontend_loopback_url($url)) {
				return '';
			}

			return $url;
		}


		private function normalize_on_demand_missing_formats($formats) {
			$items = array();
			foreach (preg_split('/[,\s]+/', (string) $formats) as $format) {
				$format = strtolower(trim((string) $format));
				if (in_array($format, array('avif', 'webp'), true)) {
					$items[$format] = $format;
				}
			}
			ksort($items);
			return implode(',', array_values($items));
		}


		private function merge_on_demand_missing_format($existing_formats, $missing_format) {
			$items = array();
			foreach (preg_split('/[,\s]+/', (string) $existing_formats) as $format) {
				$format = strtolower(trim((string) $format));
				if (in_array($format, array('avif', 'webp'), true)) {
					$items[$format] = $format;
				}
			}
			$missing_format = strtolower((string) $missing_format);
			if (in_array($missing_format, array('avif', 'webp'), true)) {
				$items[$missing_format] = $missing_format;
			}
			ksort($items);
			return implode(',', array_values($items));
		}


		private function record_on_demand_affected_page($attachment_id, $format = 'best', $missing_format = '') {
			$attachment_id = absint($attachment_id);
			if ($attachment_id <= 0) {
				return false;
			}
			return $this->record_on_demand_affected_source_page(
				'attachment',
				hash('sha256', 'attachment:' . $attachment_id),
				$format,
				$missing_format,
				$attachment_id,
				''
			);
		}


		private function record_on_demand_affected_source_page($source_kind, $source_identity, $format = 'best', $missing_format = '', $attachment_id = 0, $requested_format = '', $resolve_recovered = true, array $source = array(), $queue_missing = true) {
			$source_kind = sanitize_key((string) $source_kind);
			$source_identity = strtolower(trim((string) $source_identity));
			$attachment_id = absint($attachment_id);
			$format = $this->normalize_media_queue_format($format);
			$requested_format = in_array(strtolower((string) $requested_format), array('avif', 'webp'), true) ? strtolower((string) $requested_format) : '';
			if (!in_array($source_kind, array('attachment', 'local_asset'), true) || !preg_match('/^[a-f0-9]{64}$/', $source_identity)) {
				return false;
			}

			$page_url = $this->get_current_on_demand_affected_page_url();
			if ('' === $page_url) {
				return false;
			}
			$page_key = md5($page_url);
			$seen_key = $page_key . '|' . $this->get_on_demand_affected_source_key($source_kind, $source_identity, $format, $requested_format);
			if (isset($this->on_demand_affected_page_seen[$seen_key])) {
				return true;
			}
			if (!$this->ensure_media_page_refs_table()) {
				$this->record_failed_media_page_reference('media_reference_schema', $page_url, $source_kind, $source_identity, $format, $missing_format, $attachment_id, $requested_format, $source);
				return false;
			}
			$this->maybe_cleanup_on_demand_affected_page_refs();

			global $wpdb;
			$table = $this->get_media_page_refs_table_name();
			$now = current_time('mysql');
			$missing_formats = $this->merge_on_demand_missing_format('', $missing_format);
			// A lookup-only association must not complete an already requested job.
			$upserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (page_url_hash, page_url, attachment_id, source_kind, source_identity, format, requested_format, missing_formats, status, converted, discovered_at, updated_at) VALUES (%s, %s, %d, %s, %s, %s, %s, %s, %s, 0, %s, %s) ON DUPLICATE KEY UPDATE page_url = VALUES(page_url), missing_formats = CASE WHEN VALUES(missing_formats) = '' THEN missing_formats WHEN missing_formats = '' THEN VALUES(missing_formats) WHEN FIND_IN_SET(VALUES(missing_formats), missing_formats) > 0 THEN missing_formats ELSE CONCAT(missing_formats, ',', VALUES(missing_formats)) END, status = CASE WHEN VALUES(status) = 'pending' THEN 'pending' ELSE status END, updated_at = VALUES(updated_at), purged_at = NULL, purge_ready_at = NULL",
					$table,
					$page_key,
					$page_url,
					$attachment_id,
					$source_kind,
					$source_identity,
					$format,
					$requested_format,
					$missing_formats,
					$queue_missing ? 'pending' : 'complete',
					$now,
					$now
				)
			);
			if (false === $upserted) {
				$this->record_failed_media_page_reference('media_reference_write', $page_url, $source_kind, $source_identity, $format, $missing_format, $attachment_id, $requested_format, $source);
				return false;
			}
			if (!$queue_missing) {
				// The association is complete; no conversion was requested or
				// reported. converted=0 remains until actual output is published.
				$this->on_demand_affected_page_seen[$seen_key] = true;
				return true;
			}
			// Retain ordinary canonical completion, including unfinished formats.
			// Only a source whose history was retired needs reconstruction here.
			$parent_id = $wpdb->get_var($wpdb->prepare(
				'SELECT id FROM %i WHERE source_kind=%s AND source_identity=%s AND format=%s AND requested_format=%s',
				$this->get_media_queue_table_name(), $source_kind, $source_identity, $format, $requested_format
			));
			if ('' !== (string) $wpdb->last_error) {
				$this->record_failed_media_page_reference('media_reference_source_read', $page_url, $source_kind, $source_identity, $format, $missing_format, $attachment_id, $requested_format, $source);
				return false;
			}
			if (!(int) $parent_id) {
				// A worker can finish and Clear can retire its history before this
				// relation is stored. Actual available output needs page publication,
				// not reconstruction/replay of a completed conversion.
				$source_url = 'attachment' === $source_kind ? wp_get_attachment_url($attachment_id) : ($source['public_url'] ?? ($source['source_url'] ?? ''));
				$descriptor = $this->get_local_image_source_descriptor_from_public_url($source_url);
				clearstatcache();
				$ready_url = 'local_asset' === $source_kind
					? $this->get_existing_collected_image_url_from_public_url($source_url, $missing_format)
					: ($this->get_optimized_media_variant_lookup_from_source_descriptor($descriptor, $missing_format)['url'] ?? false);
				if ($ready_url) {
					$ready_at = current_time('mysql');
					$ready = $wpdb->update($table,
						array('status' => 'complete', 'converted' => 1, 'completed_at' => $ready_at, 'purge_ready_at' => $ready_at, 'updated_at' => $ready_at),
						array('page_url_hash' => $page_key, 'source_kind' => $source_kind, 'source_identity' => $source_identity, 'format' => $format, 'requested_format' => $requested_format)
					);
					if (false === $ready) {
						$this->record_failed_media_page_reference('media_reference_ready', $page_url, $source_kind, $source_identity, $format, $missing_format, $attachment_id, $requested_format, $source);
						return false;
					}
					$this->invalidate_media_work_summary_cache();
					$this->queue_background_generation_dispatch('on_demand_reference_ready');
				} else {
					// Missing physical output still needs its canonical work owner. An
					// existing owner's status/explicit retry policy is preserved by the upsert.
					$stored = 'attachment' === $source_kind
						? $this->upsert_media_queue_item($attachment_id, $format, 'pending', '', 0, false, true)
						: $this->upsert_local_asset_media_queue_item($source, $requested_format, 'pending', '', 0, false, true);
					if (!$stored && 'preserved' !== $this->get_last_media_queue_upsert_effect()) {
						$cause = (string) $wpdb->last_error ?: __('The image source could not be restored after its queue history was cleared.', 'ultracache');
						$this->record_failed_media_page_reference('media_reference_source_restore', $page_url, $source_kind, $source_identity, $format, $missing_format, $attachment_id, $requested_format, $source, $cause);
						return false;
					}
					if ($this->last_media_queue_upsert_created_work()) {
						$this->invalidate_media_work_summary_cache();
						$this->queue_background_generation_dispatch('on_demand_reference_source');
					}
				}
			}
			$error_key = $this->media_reference_error_key($page_url, $source_kind, $source_identity, $format, $requested_format);
			if ($resolve_recovered && isset($this->failed_media_reference_keys[$error_key])) {
				Ultra_Cache_Error_History::resolve_key($error_key);
				unset($this->failed_media_reference_keys[$error_key]);
			}
			$this->on_demand_affected_page_seen[$seen_key] = true;
			return true;
		}


		private function media_reference_error_key($url, $kind, $identity, $format, $requested) {
			return 'media-reference:' . md5($url) . '|' . $this->get_on_demand_affected_source_key($kind, $identity, $format, $requested);
		}

		private function record_failed_media_page_reference($code, $url, $kind, $identity, $format, $missing, $attachment_id, $requested, array $source = array(), $cause = '') {
			global $wpdb;
			$detail = '' !== (string) $cause ? (string) $cause : (string) $wpdb->last_error;
			$key = $this->media_reference_error_key($url, $kind, $identity, $format, $requested);
			$this->failed_media_reference_keys[$key] = true;
			$context = array('url' => $url, 'source_kind' => $kind, 'source_identity' => $identity, 'format' => $format, 'requested_format' => $requested, 'attachment_id' => $attachment_id, 'detail' => $detail);
			if (!empty($source['public_url']) || !empty($source['source_url'])) { $context['source_url'] = esc_url_raw($source['public_url'] ?? $source['source_url']); }
			$retry = array_merge($context, array('type' => 'media_reference', 'missing_format' => $missing));
			Ultra_Cache_Error_History::record('media_reference', $code, __('An image-to-page association could not be saved. HTML caching continues with the available images; automatic refresh after conversion needs a retry.', 'ultracache'), $context, $retry, $key);
		}

		/** Retry the actual recorded queue resource, independently of automatic-generation switches. */
		public function retry_failed_media_queue_source(array $retry) {
			if (!empty($retry['parent_queue_id'])) {
				$parent = $this->get_media_queue_unit_parent_row(absint($retry['parent_queue_id']));
				if (is_wp_error($parent)) { return $parent; }
				if (empty($parent)) { return new WP_Error('media_queue_source_unavailable', __('The recorded media parent no longer exists.', 'ultracache'), array('status' => 404)); }
				$retry = array_merge($retry, array('attachment_id' => $parent['attachment_id'], 'source_kind' => $parent['source_kind'], 'format' => $parent['format']));
				if (in_array($retry['stage'] ?? '', array('physical_next_lookup', 'physical_next_schema'), true)) {
					$next = $this->get_next_pending_media_queue_unit((int) $parent['id']);
					if (is_wp_error($next)) { return $next; }
				}

			}
			$kind = (string) ($retry['source_kind'] ?? '');
			$format = $this->normalize_media_queue_format($retry['format'] ?? 'best');
			$requested = (string) ($retry['requested_format'] ?? '');
			$id = absint($retry['attachment_id'] ?? 0);
			$identity = (string) ($retry['source_identity'] ?? '');
			$context_before = $this->media_rewrite_page_url_context;
			$this->media_rewrite_page_url_context = $this->normalize_on_demand_affected_page_url($retry['url'] ?? '');
			try {
				if ('attachment' === $kind) {
					$saved = $this->upsert_media_queue_item($id, $format, 'pending', '', 0, false, true);
					if (!$saved && $this->last_media_queue_upsert_effect === 'failed') {
						return $this->last_media_queue_storage_error ?: new WP_Error('media_queue_source_unavailable', __('The attachment queue resource could not be saved.', 'ultracache'), array('status' => 500));
					}
					$reconciled = $this->reconcile_media_queue_units_for_attachment($id, $format, true);
					if (empty($reconciled['success'])) { return $this->last_media_queue_storage_error ?: new WP_Error('media_queue_units_unavailable', $reconciled['error'] ?? __('The attachment physical units could not be prepared.', 'ultracache'), array('status' => 500)); }
					$identity = hash('sha256', 'attachment:' . $id);
					$status = (string) $reconciled['parentStatus'];
					$this->remember_on_demand_media_queue_status($kind, '', $format, '', $id, $status);
				} elseif ('local_asset' === $kind) {
					$source = $this->get_local_image_source_descriptor_from_public_url((string) ($retry['source_url'] ?? ''));
					if (empty($source)) { return new WP_Error('media_queue_source_unavailable', __('The recorded local image is missing or unreadable.', 'ultracache'), array('status' => 400)); }
					$identity = $source['source_identity'];
					$status = $this->get_existing_on_demand_media_queue_status($kind, $identity, $format, $requested, 0, $source['public_url']);
					$ready_url = $this->get_existing_collected_image_url_from_public_url($source['public_url'], $requested);
					$requeue_done = 'done' === $status && !$ready_url;
					$saved = $this->upsert_local_asset_media_queue_item($source, $requested, 'pending', '', 0, $requeue_done, !$requeue_done);
					if (!$saved && $this->last_media_queue_upsert_effect === 'failed') {
						return $this->last_media_queue_storage_error ?: new WP_Error('media_queue_source_unavailable', __('The local image queue resource could not be saved.', 'ultracache'), array('status' => 500));
					}
					if ($this->last_media_queue_upsert_created_work()) { $this->remember_on_demand_media_queue_status($kind, $identity, $format, $requested, 0, 'pending'); }
					$status = $this->get_existing_on_demand_media_queue_status($kind, $identity, $format, $requested, 0, $source['public_url']);
				} else { return new WP_Error('media_queue_source_invalid', __('The recorded media queue source type is invalid.', 'ultracache'), array('status' => 400)); }
				if (is_wp_error($status)) { return $status; }
				if ('' === $status) { return $this->last_media_queue_storage_error ?: new WP_Error('media_queue_retry_unconfirmed', __('The media queue resource could not be read after Retry.', 'ultracache'), array('status' => 500)); }
				$reference_warning = '';
				if ('' !== $this->media_rewrite_page_url_context) {
					$reference = array('url' => $this->media_rewrite_page_url_context, 'source_kind' => $kind, 'source_identity' => $identity, 'attachment_id' => $id, 'format' => $format, 'requested_format' => $requested, 'missing_format' => $requested);
					$missing_formats = 'attachment' === $kind ? $this->get_media_queue_unit_output_formats($format) : array($requested);
					foreach ($missing_formats as $missing_format) {
						$reference['missing_format'] = $missing_format;
						$restored = $this->retry_failed_media_page_reference($reference);
						if (is_wp_error($restored)) {
							$reference_warning = $restored->get_error_message();
							Ultra_Cache_Error_History::record('media_reference', $restored->get_error_code(), $reference_warning, $reference, array_merge($reference, array('type' => 'media_reference')));
						}
					}
				}
				$this->invalidate_media_work_summary_cache();
				$this->queue_background_generation_dispatch('queue_storage_retry');
				return array('success' => true, 'queueStatus' => $status, 'queued' => in_array($status, array('pending', 'processing'), true), 'referenceWarning' => $reference_warning);
			} finally { $this->media_rewrite_page_url_context = $context_before; }
		}

		/** Restore one failed relation and invalidate its page, including jobs that finished before Retry. */
		public function retry_failed_media_page_reference(array $retry) {
			$url = $this->normalize_on_demand_affected_page_url($retry['url'] ?? '');
			if ('' === $url) { return new WP_Error('media_reference_url_invalid', __('The recorded page URL is no longer a valid local cache URL.', 'ultracache'), array('status' => 400)); }
			if (!$this->ensure_media_page_refs_table(true)) { return new WP_Error('media_reference_schema_failed', __('Image-to-page storage is still unavailable.', 'ultracache'), array('status' => 500)); }
			$kind = $retry['source_kind'] ?? '';
			$identity = $retry['source_identity'] ?? '';
			$format = $retry['format'] ?? 'best';
			$requested = $retry['requested_format'] ?? '';
			$context_before = $this->media_rewrite_page_url_context;
			$this->media_rewrite_page_url_context = $url;
			$seen_key = md5($url) . '|' . $this->get_on_demand_affected_source_key($kind, $identity, $format, $requested);
			unset($this->on_demand_affected_page_seen[$seen_key]);
			try {
				$stored = $this->record_on_demand_affected_source_page($kind, $identity, $format, $retry['missing_format'] ?? '', (int) ($retry['attachment_id'] ?? 0), $requested, false, array('public_url' => $retry['source_url'] ?? '', 'source_identity' => $identity));
			} finally {
				$this->media_rewrite_page_url_context = $context_before;
			}
			if (!$stored) { return new WP_Error('media_reference_retry_failed', __('The image-to-page association still could not be saved.', 'ultracache'), array('status' => 500)); }
			$purged = Ultra_Cache_Engine::get_instance()->purge_urls(array($url), 'media-reference-retry', array('reason' => 'media-reference-retry', 'count' => 1));
			if (!$purged) { return new WP_Error('media_reference_refresh_failed', __('The association was saved, but its cached page could not be cleared. Retry the page refresh.', 'ultracache'), array('status' => 500)); }
			global $wpdb;
			if (!$this->ensure_media_queue_table()) { return new WP_Error('media_queue_unavailable', __('The association was saved, but conversion status could not be checked. Retry this entry.', 'ultracache'), array('status' => 500)); }
			$status = $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE source_kind = %s AND source_identity = %s AND format = %s AND requested_format = %s LIMIT 1', $this->get_media_queue_table_name(), $kind, $identity, $format, $requested));
			if ('' !== (string) $wpdb->last_error) { return new WP_Error('media_queue_read_failed', __('Conversion status could not be read. Retry this entry.', 'ultracache'), array('status' => 500)); }
			if (null === $status || in_array($status, array('done', 'skipped'), true)) {
				// There is no future completion event to wait for. This page has just been invalidated.
				$now = current_time('mysql');
				$updated = $wpdb->update($this->get_media_page_refs_table_name(), array('status' => 'complete', 'completed_at' => $now, 'purged_at' => $now, 'updated_at' => $now), array('page_url_hash' => md5($url), 'source_kind' => $kind, 'source_identity' => $identity, 'format' => $format, 'requested_format' => $requested));
				if (false === $updated) { return new WP_Error('media_reference_status_failed', __('The cached page was cleared, but the recovered association status could not be saved.', 'ultracache'), array('status' => 500)); }
			}
			return true;
		}

		private function mark_on_demand_affected_media_processed($attachment_id, $format, array $result) {
			$attachment_id = absint($attachment_id);
			if ($attachment_id <= 0) {
				return array();
			}
			return $this->mark_on_demand_affected_source_processed('attachment', hash('sha256', 'attachment:' . $attachment_id), $format, $result, '');
		}


		/** Error metadata is best effort and never permission to perform selected resource work. */
		private function record_homepage_media_error($code, $message, array $details = array(), array $retry = array()) {
			try {
				$detail = wp_json_encode($details);
				if (!is_string($detail)) { $detail = 'JSON detail encoding failed: ' . json_last_error_msg() . "\n" . var_export($details, true); }
				if (!class_exists('Ultra_Cache_Error_History')) { return 'Error History is unavailable.'; }
				if (!Ultra_Cache_Error_History::record('media_worker', $code, $message,
					array('stage' => (string) ($details['stage'] ?? 'homepage-media'), 'detail' => $detail), $retry)) {
					return (string) Ultra_Cache_Error_History::get_record_error();
				}
			} catch (Throwable $error) { return $error->getMessage(); }
			return '';
		}

		private function media_page_publication_error_columns_available() {
			if (array_key_exists('publication_error_columns', $this->media_page_refs_schema_request_memo)) {
				return $this->media_page_refs_schema_request_memo['publication_error_columns'];
			}
			global $wpdb;
			$columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $this->get_media_page_refs_table_name()));
			$cause = (string) $wpdb->last_error;
			$available = '' === $cause && is_array($columns)
				&& in_array('purge_error_stage', $columns, true) && in_array('purge_error', $columns, true);
			$this->media_page_refs_schema_request_memo['publication_error_columns'] = $available;
			$this->media_page_refs_schema_request_memo['publication_error_columns_cause'] = $cause;
			if (!$available) {
				$this->record_homepage_media_error('publication_error_metadata_unavailable',
					'' !== $cause ? $cause : __('Page-publication error columns are unavailable; conversion and purge remain available.', 'ultracache'),
					array('stage' => 'publication-error-schema'));
			}
			return $available;
		}

		/** Store the current error on the existing page resource, without vetoing its purge. */
		private function save_media_page_publication_error($url, $stage, $message) {
			if (!$this->media_page_publication_error_columns_available()) { return $this->media_page_refs_schema_request_memo['publication_error_columns_cause'] ?: 'Page-publication error columns are unavailable.'; }
			global $wpdb;
			$updated = $wpdb->update($this->get_media_page_refs_table_name(),
				array('purge_error_stage' => (string) $stage, 'purge_error' => (string) $message, 'updated_at' => current_time('mysql')),
				array('page_url_hash' => md5((string) $url)));
			return false === $updated ? (string) $wpdb->last_error : '';
		}

		private function record_media_page_publication_failure($stage, $message, array $context = array()) {
			if ('' === trim((string) $message)) { $message = __('The image page-publication operation could not complete.', 'ultracache'); }
			$retry = !empty($context['url']) ? array('type' => 'media_page_publication', 'url' => $context['url']) : array();
			if (!empty($context['url'])) {
				try { $error = $this->save_media_page_publication_error($context['url'], $stage, $message); }
				catch (Throwable $storage_error) { $error = $storage_error->getMessage(); }
				if ('' !== $error) { $context['errorPersistenceError'] = $error; }
			}
			// The existing retry entry remains an explicit resource Retry, never execution authority.
			try {
				$detail = wp_json_encode(array_merge($context, array('stage' => $stage, 'error' => $message)));
				if (!is_string($detail)) { $detail = 'JSON detail encoding failed: ' . json_last_error_msg() . "\n" . var_export($context, true); }
				if (class_exists('Ultra_Cache_Error_History')) {
					Ultra_Cache_Error_History::record('media_reference', 'page_publication_failed', $message,
						array_merge($context, array('stage' => $stage, 'detail' => $detail)), $retry);
				}
			} catch (Throwable $history_error) { unset($history_error); }
		}

		private function mark_on_demand_affected_source_processed($source_kind, $source_identity, $format, array $result, $requested_format = '') {
			$source_kind = sanitize_key((string) $source_kind);
			$source_identity = strtolower(trim((string) $source_identity));
			$format = $this->normalize_media_queue_format($format);
			$requested_format = in_array(strtolower((string) $requested_format), array('avif', 'webp'), true) ? strtolower((string) $requested_format) : '';
			if (!in_array($source_kind, array('attachment', 'local_asset'), true) || !preg_match('/^[a-f0-9]{64}$/', $source_identity) || !$this->ensure_media_page_refs_table()) { return array(); }
			global $wpdb;
			$now = current_time('mysql');
			$converted = $this->media_result_has_available_output($result);
			// A page-wide ACK may predate this source becoming available. Clear
			// that older outcome once, without replaying it for every reuse.
			$first_available = $converted ? 'converted = 0' : '0';
			$first_outcome = $this->media_page_publication_error_columns_available()
				? ", purge_error_stage = CASE WHEN " . $first_available . " THEN '' ELSE purge_error_stage END, purge_error = CASE WHEN " . $first_available . " THEN NULL ELSE purge_error END" : '';
			$completed = $wpdb->query($wpdb->prepare(
				"UPDATE %i SET status = 'complete', purged_at = CASE WHEN " . $first_available . " THEN NULL ELSE purged_at END" . $first_outcome . ", converted = GREATEST(converted, %d), completed_at = %s, updated_at = %s WHERE source_kind = %s AND source_identity = %s AND format = %s AND requested_format = %s",
				$this->get_media_page_refs_table_name(), $converted ? 1 : 0, $now, $now, $source_kind, $source_identity, $format, $requested_format
			));
			if (false === $completed) { $this->record_homepage_media_error('page_publication_tracking_failed', (string) $wpdb->last_error, array('stage' => 'source_completion', 'source_kind' => $source_kind, 'source_identity' => $source_identity)); }
			return $this->get_ready_on_demand_affected_page_urls();
		}

		private function media_result_has_available_output(array $result) {
			return !empty($result['converted']) || !empty($result['alreadyOptimized']) || (int) ($result['skippedExisting'] ?? 0) > 0 || ((int) ($result['avif'] ?? 0) + (int) ($result['webp'] ?? 0)) > 0;
		}

		/** Publish actual unit progress for manual and background callers alike. */
		private function publish_on_demand_media_result(array $result, $source_kind, $source_identity, $format, $requested_format = '', $publish_pages = true) {
			$available = $this->media_result_has_available_output($result);
			$generated = !empty($result['converted']) || ((int) ($result['avif'] ?? 0) + (int) ($result['webp'] ?? 0)) > 0;
			if ($available && $this->ensure_media_page_refs_table()) {
				global $wpdb;
				$now = current_time('mysql');
				// New bytes refresh pages even while siblings remain pending. A
				// lookup of unchanged ready bytes preserves their completed purge;
				// newly discovered/unpublished references still drain below.
				$reset_outcome = $this->media_page_publication_error_columns_available() ? ", purge_error_stage = '', purge_error = NULL" : '';
				$updated = $wpdb->query($wpdb->prepare(
					"UPDATE %i SET converted = 1, purge_ready_at = %s, purged_at = NULL, updated_at = %s" . $reset_outcome . " WHERE source_kind = %s AND source_identity = %s AND format = %s AND requested_format = %s AND (%d = 1 OR converted = 0)",
					$this->get_media_page_refs_table_name(), $now, $now, $source_kind, $source_identity, $this->normalize_media_queue_format($format), $requested_format, $generated ? 1 : 0
				));
				if (false === $updated) { $this->record_homepage_media_error('page_publication_tracking_failed', (string) $wpdb->last_error, array('stage' => 'unit_progress', 'source_kind' => $source_kind, 'source_identity' => $source_identity)); }
			}
			if ($available || !empty($result['onDemandAffectedPagePurgeReadyUrls'])) {
				// A new actual output is a fresh publication event even after an older failure.
				$fresh_urls = (array) ($result['onDemandAffectedPagePurgeReadyUrls'] ?? array());
				if ($generated) {
					global $wpdb;
					$fresh_urls = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT page_url FROM %i WHERE source_kind=%s AND source_identity=%s AND format=%s AND requested_format=%s",
						$this->get_media_page_refs_table_name(), $source_kind, $source_identity, $this->normalize_media_queue_format($format), $requested_format));
					if ('' !== (string) $wpdb->last_error) { $this->record_homepage_media_error('page_publication_tracking_failed', (string) $wpdb->last_error, array('stage' => 'fresh_publication_lookup')); }
				}
				if ($publish_pages) {
					$failures = array(); $tracking_errors = array();
					$result['onDemandAffectedPagesPurged'] = $this->purge_ready_on_demand_affected_pages((array) $fresh_urls, $failures, $tracking_errors);
					if ($failures) { $result['pagePublicationFailures'] = $failures; }
					if ($tracking_errors) { $result['pagePublicationTrackingErrors'] = $tracking_errors; }
					$result['onDemandAffectedPagePurgeReadyUrls'] = array();
				} else {
					// The batch caller publishes these durable references once after
					// recording its unit results; standalone callers publish above.
					$result['onDemandAffectedPagePurgeReadyUrls'] = array_values(array_unique(array_merge((array) $fresh_urls, $this->get_ready_on_demand_affected_page_urls())));
				}
			}
			return $result;
		}

		private function mark_on_demand_affected_pages_purged(array $urls) {
			$urls = array_values(array_unique(array_filter(array_map('strval', $urls))));
			if (empty($urls)) { return 0; }
			if (!$this->ensure_media_page_refs_table()) { return new WP_Error('media_page_publication_tracking_failed', __('Affected page references could not be opened.', 'ultracache'), array('status' => 500, 'stage' => 'purge_acknowledgement')); }

			global $wpdb;
			$table = $this->get_media_page_refs_table_name();
			$now = current_time('mysql');
			$count = 0;
			foreach ($urls as $url) {
				$page_key = md5($url);
				$updated = $wpdb->query($wpdb->prepare(
					"UPDATE %i SET purged_at = %s, purge_attempts = 0, updated_at = %s WHERE page_url_hash = %s",
					$table,
					$now,
					$now,
					$page_key
				));
				if (false === $updated) { return new WP_Error('media_page_publication_tracking_failed', $wpdb->last_error ?: __('The page purge could not be acknowledged.', 'ultracache'), array('status' => 500, 'stage' => 'purge_acknowledgement')); }
				if ($this->media_page_publication_error_columns_available()) {
					$cleared = $wpdb->update($table, array('purge_error_stage' => '', 'purge_error' => null), array('page_url_hash' => $page_key));
					if (false === $cleared) { $this->record_homepage_media_error('publication_error_clear_failed', (string) $wpdb->last_error, array('stage' => 'publication-error-clear', 'url' => $url)); }
				}
				if (is_numeric($updated) && (int) $updated > 0) {
					$count++;
				}
			}

			return $count;
		}

		/** The global HTML/CSS purge already covered these pending URL invalidations. */
		public function retire_media_page_invalidations_after_cache_flush() {
			if (!$this->ensure_media_page_refs_table()) { return false; }
			global $wpdb;
			$now = current_time('mysql');
			$errors = $this->media_page_publication_error_columns_available() ? ", purge_error_stage='', purge_error=NULL" : '';
			return false !== $wpdb->query($wpdb->prepare(
				"UPDATE %i SET purged_at=%s, purge_attempts=0, updated_at=%s" . $errors . " WHERE converted=1 AND (purged_at IS NULL OR purged_at='0000-00-00 00:00:00')",
				$this->get_media_page_refs_table_name(), $now, $now));
		}


		/** Actual unpublished resource events; a recorded successful purge is not an ACK permission. */
		private function media_page_unpublished_sql($prefix = '') {
			$pending = $prefix . "converted=1 AND (" . $prefix . "purged_at IS NULL OR " . $prefix . "purged_at='0000-00-00 00:00:00')";
			if ($this->media_page_publication_error_columns_available()) {
				$pending .= " AND COALESCE(" . $prefix . "purge_error_stage,'') <> 'purged_ack_tracking'";
			}
			return $pending;
		}

		private function get_ready_on_demand_affected_page_urls($limit = null) {
			if (!$this->ensure_media_page_refs_table()) { return array(); }
			global $wpdb;
			$unpublished = $this->media_page_unpublished_sql();
			$error_filter = $this->media_page_publication_error_columns_available() ? " AND MAX((" . $unpublished . ") AND COALESCE(purge_error, '') <> '') = 0" : '';
			$sql = $wpdb->prepare(
				"SELECT MAX(page_url) FROM %i GROUP BY page_url_hash HAVING MAX(" . $unpublished . ") = 1" . $error_filter . " ORDER BY MIN(id) ASC",
				$this->get_media_page_refs_table_name()
			);
			if (null !== $limit) { $sql .= $wpdb->prepare(' LIMIT %d', max(1, (int) $limit)); }
			$rows = $wpdb->get_col($sql);
			if ('' !== $wpdb->last_error) { $this->record_homepage_media_error('page_publication_tracking_failed', (string) $wpdb->last_error, array('stage' => 'ready_pages')); return array(); }
			return array_values(array_filter(array_map(array($this, 'normalize_on_demand_affected_page_url'), (array) $rows)));
		}

		private function purge_on_demand_media_page($url) {
			$url = $this->normalize_on_demand_affected_page_url($url);
			if ('' === $url) { return new WP_Error('media_page_publication_failed', __('The affected page URL is not a local cache URL.', 'ultracache'), array('status' => 400, 'stage' => 'page_purge')); }
			$engine = class_exists('Ultra_Cache_Engine') ? Ultra_Cache_Engine::get_instance() : null;
			$invalidated_count = 0;
			try {
				$purged = $engine && $engine->purge_urls(array($url), 'media-on-demand', array('reason' => 'on-demand-media-ready', 'count' => 1, 'legacy_media_output_ready' => true), $invalidated_count);
				if (!$purged) { return new WP_Error('media_page_publication_failed', __('The page cache could not be invalidated after image conversion.', 'ultracache'), array('status' => 500, 'stage' => 'page_purge')); }
			} catch (Throwable $error) {
				return new WP_Error('media_page_publication_failed', $error->getMessage(), array('status' => 500, 'stage' => 'page_purge'));
			}
			// The actual page purge succeeded. Its ACK is tracking, never a second
			// condition for the selected conversion/publication to have succeeded.
			try { $acknowledged = $this->mark_on_demand_affected_pages_purged(array($url)); }
			catch (Throwable $error) { $acknowledged = new WP_Error('media_page_publication_tracking_failed', $error->getMessage()); }
			$result = array('success' => true, 'onDemandAffectedPagesPurged' => $invalidated_count,
				'onDemandAffectedPagesUnchanged' => $invalidated_count ? 0 : 1);
			if (is_wp_error($acknowledged)) {
				$cause = $acknowledged->get_error_message();
				$result['publicationTrackingError'] = $cause;
				$result['publicationTrackingErrorStage'] = 'purge_acknowledgement';
				// This typed outcome records a real successful purge on the same refs.
				// New output clears it atomically before its own fresh publication.
				try { $persistence_error = $this->save_media_page_publication_error($url, 'purged_ack_tracking', $cause); }
				catch (Throwable $error) { $persistence_error = $error->getMessage(); }
				if ('' !== $persistence_error) { $result['publicationTrackingPersistenceError'] = $persistence_error; }
				$history_error = $this->record_homepage_media_error('page_publication_tracking_failed', $cause,
					array_merge($result, array('stage' => 'purge_acknowledgement', 'url' => $url)));
				if ('' !== $history_error) { $result['historyError'] = $history_error; }
			}
			return $result;
		}

		public function retry_failed_media_page_publication(array $retry, $automatic = false) {
			$engine = class_exists('Ultra_Cache_Engine') ? Ultra_Cache_Engine::get_instance() : null;
			if (!$engine) { return new WP_Error('media_page_publication_failed', __('The page cache owner is unavailable.', 'ultracache'), array('stage' => 'page_purge')); }
			$owner = $engine->acquire_storage_publication_owner();
			if (is_wp_error($owner)) { return $owner; }
			try { return $this->retry_owned_media_page_publication($retry, $automatic); }
			finally { if (is_resource($owner)) { flock($owner, LOCK_UN); fclose($owner); } }
		}

		/** Selection, invalidation and acknowledgement share the native purge barrier. */
		private function retry_owned_media_page_publication(array $retry, $automatic) {
			global $wpdb;
			$url = $this->normalize_on_demand_affected_page_url((string) ($retry['url'] ?? ''));
			if ('' !== $url && $this->ensure_media_page_refs_table()) {
				$table = $this->get_media_page_refs_table_name();
				// A batch's URL array may predate Purge All. Never replay work that
				// the full purge has already covered, including explicit stale Retry.
				$pending = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE page_url_hash=%s AND " . $this->media_page_unpublished_sql() . ' LIMIT 1', $table, md5($url)));
				if ('' !== $wpdb->last_error) { return new WP_Error('media_page_publication_tracking_failed', $wpdb->last_error, array('stage' => 'publication-selection')); }
				if (!$pending) { return array('success' => true, 'onDemandAffectedPagesPurged' => 0, 'onDemandAffectedPagesUnchanged' => 1); }
				$recorded = $wpdb->query($wpdb->prepare('UPDATE %i SET purge_attempts = purge_attempts + 1 WHERE page_url_hash = %s', $table, md5($url)));
				if (false === $recorded) { $this->record_homepage_media_error('publication_attempt_record_failed', (string) $wpdb->last_error, array('stage' => 'publication-attempt', 'url' => $url)); }
			}
			$result = $this->purge_on_demand_media_page((string) ($retry['url'] ?? ''));
			if (is_wp_error($result)) { $this->record_media_page_publication_failure($result->get_error_data()['stage'] ?? 'page_purge', $result->get_error_message(), array('url' => (string) ($retry['url'] ?? ''))); }
			else {
				// The actual purge succeeded, even if ACK tracking failed. History is
				// diagnostic bookkeeping, never permission to publish the page.
				try { Ultra_Cache_Error_History::resolve_retry_resource('media_reference', 'page_publication_failed', array('type' => 'media_page_publication', 'url' => (string) ($retry['url'] ?? ''))); }
				catch (Throwable $error) { $this->record_homepage_media_error('publication_history_resolution_failed', $error->getMessage(), array('stage' => 'publication-history-resolution', 'url' => (string) ($retry['url'] ?? ''))); }
			}
			return $result;
		}

		private function purge_ready_on_demand_affected_pages(array $urls, array &$failures = array(), array &$tracking_errors = array()) {
			if (class_exists('Ultra_Cache_Engine') && Ultra_Cache_Engine::get_instance()->is_cache_publication_retired()) { return 0; }
			$urls = array_values(array_unique(array_filter(array_merge($urls, $this->get_ready_on_demand_affected_page_urls()))));
			$count = 0;
			foreach ($urls as $url) {
				$result = $this->retry_failed_media_page_publication(array('url' => $url), true);
				if (is_wp_error($result) && 'cache_publication_retired' === $result->get_error_code()) { return $count; }
				if (!is_wp_error($result)) {
					$count += (int) $result['onDemandAffectedPagesPurged'];
					if (!empty($result['publicationTrackingError'])) { $tracking_errors[] = array_merge($result, array('url' => $url)); }
				}
				else { $failures[] = array('url' => $url, 'stage' => (string) ($result->get_error_data()['stage'] ?? 'page_purge'), 'message' => $result->get_error_message()); }
			}
			if (empty($failures) && !empty($this->get_ready_on_demand_affected_page_urls(1)) && $this->is_background_media_queue_enabled()) { $this->schedule_background_generation_queue(60); }
			return $count;
		}

		private function maybe_queue_missing_local_asset_media($public_url, array $source, $missing_format, $discovery_reason = 'missing', array $source_signature = array()) {
			$missing_format = strtolower((string) $missing_format);
			$discovery_reason = strtolower((string) $discovery_reason);
			if (!in_array($discovery_reason, array('missing', 'stale'), true)) {
				return false;
			}
			if (!in_array($missing_format, array('avif', 'webp'), true) || !$this->media_output_mode_allows($missing_format)) {
				return false;
			}
			$source_identity = strtolower(trim((string) ($source['source_identity'] ?? '')));
			$existing_status = '';
			if (preg_match('/^[a-f0-9]{64}$/', $source_identity)) {
				$existing_status = method_exists($this, 'get_existing_on_demand_media_queue_status')
					? $this->get_existing_on_demand_media_queue_status('local_asset', $source_identity, 'best', $missing_format, 0, $public_url)
					: '';
				if (is_string($existing_status) && '' !== $existing_status && 'done' !== $existing_status) {
					if (in_array($existing_status, array('pending', 'processing'), true)) {
						$this->record_on_demand_affected_source_page('local_asset', $source_identity, 'best', $missing_format, 0, $missing_format, true, $source);
					}
					return false;
				}
			}
			$normalized = $this->normalize_local_asset_queue_source($source, $missing_format);
			if (empty($normalized)) {
				return false;
			}
			$discovery_key = 'local_asset|' . $normalized['source_identity'] . '|' . $missing_format;
			$already_discovered = isset($this->on_demand_queue_discovery_seen[$discovery_key]);
			if ($already_discovered) {
				return false;
			}
			$this->on_demand_queue_discovery_seen[$discovery_key] = true;
			// The ordinary variant lookup already found this concrete output missing
			// or stale. A historical DONE row is not the generated file itself.
			$requeue_completed = 'done' === $existing_status;
			$message = 'Queued by on-demand ' . $discovery_reason . ' local-asset discovery (' . $missing_format . '). Current request stayed lookup-only.';
			$queued = $this->upsert_normalized_local_asset_media_queue_item($normalized, 'pending', $message, 0, $requeue_completed, !$requeue_completed);
			if (!$queued) {
				$race_status = method_exists($this, 'get_existing_on_demand_media_queue_status')
					? $this->get_existing_on_demand_media_queue_status('local_asset', $normalized['source_identity'], 'best', $missing_format, 0, $public_url)
					: '';
				if (in_array($race_status, array('pending', 'processing'), true)) {
					$this->record_on_demand_affected_source_page('local_asset', $normalized['source_identity'], 'best', $missing_format, 0, $missing_format, true, $normalized);
				}
				return false;
			}
			if (!$this->last_media_queue_upsert_created_work()) {
				return false;
			}
			$this->record_on_demand_affected_source_page('local_asset', $normalized['source_identity'], 'best', $missing_format, 0, $missing_format, true, $normalized);
			if (method_exists($this, 'remember_on_demand_media_queue_status')) {
				$this->remember_on_demand_media_queue_status('local_asset', $normalized['source_identity'], 'best', $missing_format, 0, 'pending');
			}
			// Enqueueing a local source changes neither library inventory nor output files.
			// The worker invalidates their diagnostics when it records the actual result.
			$this->queue_background_generation_dispatch('on_demand_local_asset');
			return true;
		}



		/** A terminal canonical source is resolved even if its reference completion copy was not saved. */
		private function homepage_media_unresolved_source_sql() {
			return "(r.status <> 'complete' AND (q.id IS NULL OR q.status NOT IN ('done', 'skipped')))";
		}

		/** A relation registered after conversion still needs its own page invalidation, not a fabricated output. */
		private function homepage_media_unpublished_sql() {
			$late = "r.status <> 'complete' AND r.converted=0 AND q.status IN ('done', 'skipped') AND (r.purged_at IS NULL OR r.purged_at='0000-00-00 00:00:00')";
			if ($this->media_page_publication_error_columns_available()) { $late .= " AND COALESCE(r.purge_error_stage,'') <> 'purged_ack_tracking'"; }
			return '(' . $this->media_page_unpublished_sql('r.') . ' OR (' . $late . '))';
		}

		/** Actual unresolved work, including failed/missing rows which must remain visible. */
		private function homepage_media_source_filter_sql($source_keys)
		{
			if (null === $source_keys) { return ''; }
			if (!$source_keys) { return ' AND 0=1'; }
			global $wpdb;
			return $wpdb->prepare(" AND CONCAT(r.source_identity,'|',r.requested_format) IN (" . implode(',', array_fill(0, count($source_keys), '%s')) . ')', $source_keys);
		}

		private function get_homepage_media_pending_summary($page_hash, $source_keys = null) {
			global $wpdb;
			$scope = $this->homepage_media_source_filter_sql($source_keys);
			$unresolved = $this->homepage_media_unresolved_source_sql();
			$unpublished = $this->homepage_media_unpublished_sql();
			$row = $wpdb->get_row($wpdb->prepare(
				"SELECT COALESCE(SUM(" . $unresolved . "),0) AS pending, COALESCE(SUM(" . $unresolved . " AND q.id IS NULL),0) AS missing, COALESCE(SUM(" . $unresolved . " AND q.status='failed'),0) AS failed, COALESCE(SUM(" . $unresolved . " AND q.id IS NOT NULL AND q.status<>'failed'),0) AS available, COALESCE(SUM(" . $unpublished . "),0) AS publication_pending FROM %i r LEFT JOIN %i q ON q.source_kind=r.source_kind AND q.source_identity=r.source_identity AND q.format=r.format AND q.requested_format=r.requested_format WHERE r.page_url_hash=%s" . $scope,
				$this->get_media_page_refs_table_name(), $this->get_media_queue_table_name(), $page_hash), ARRAY_A);
			if ('' !== (string) $wpdb->last_error || !is_array($row)) {
				$cause = (string) $wpdb->last_error;
				return $this->homepage_media_worker_failure('homepage_progress_failed', '' !== $cause ? $cause : __('Homepage progress could not be read.', 'ultracache'), '');
			}
			$progress = array('success' => true, 'pending' => (int) $row['pending'], 'failed' => (int) $row['failed'], 'missing' => (int) $row['missing'], 'available' => (int) $row['available'], 'publicationPending' => (int) $row['publication_pending']);
			if ($progress['publicationPending'] > 0 && $this->media_page_publication_error_columns_available()) {
				$error = $wpdb->get_row($wpdb->prepare("SELECT r.purge_error_stage,r.purge_error FROM %i r LEFT JOIN %i q ON q.source_kind=r.source_kind AND q.source_identity=r.source_identity AND q.format=r.format AND q.requested_format=r.requested_format WHERE r.page_url_hash=%s" . $scope . " AND " . $unpublished . " AND COALESCE(r.purge_error,'')<>'' ORDER BY r.updated_at DESC,r.id DESC LIMIT 1", $this->get_media_page_refs_table_name(), $this->get_media_queue_table_name(), $page_hash), ARRAY_A);
				if ('' !== (string) $wpdb->last_error) { $progress['publicationErrorReadError'] = (string) $wpdb->last_error; $this->record_homepage_media_error('publication_error_read_failed', $progress['publicationErrorReadError'], array('stage' => 'publication-error-read')); }
				elseif (is_array($error)) { $progress['publicationError'] = (string) $error['purge_error']; $progress['publicationErrorStage'] = (string) $error['purge_error_stage']; }
			}
			if ($this->media_page_publication_error_columns_available()) {
				$tracking = $wpdb->get_row($wpdb->prepare("SELECT purge_error FROM %i r WHERE r.page_url_hash=%s" . $scope . " AND (purged_at IS NULL OR purged_at='0000-00-00 00:00:00') AND purge_error_stage='purged_ack_tracking' ORDER BY updated_at DESC,id DESC LIMIT 1", $this->get_media_page_refs_table_name(), $page_hash), ARRAY_A);
				if ('' !== (string) $wpdb->last_error) { $progress['publicationTrackingReadError'] = (string) $wpdb->last_error; $this->record_homepage_media_error('page_publication_tracking_failed', $progress['publicationTrackingReadError'], array('stage' => 'purge-tracking-read')); }
				elseif (is_array($tracking)) { $progress['publicationTrackingError'] = (string) $tracking['purge_error']; $progress['publicationTrackingErrorStage'] = 'purge_acknowledgement'; }
			}
			$progress['complete'] = 0 === $progress['pending'] && 0 === $progress['publicationPending'];
			$progress['hasMore'] = $progress['available'] > 0 || $progress['publicationPending'] > 0;
			return $progress;
		}

		/** Dispatch context identifies the selected job; optional work copies never route workers. */
		private function get_homepage_media_dispatch($token = '') {
			$lock = ultracache_get_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK, true);
			if ('' !== (string) $token && (string) ($lock['token'] ?? '') !== (string) $token) { return array(); }
			$payload = (array) ($lock['payload'] ?? array());
			if (!empty($lock['token']) && (!isset($payload['context']) || !is_string($payload['context']) || '' === $payload['context'])) { throw new RuntimeException('The media dispatcher context is unavailable in its stored payload.'); }
			if (($payload['context'] ?? '') !== 'homepage_manual') { return array(); }
			if (empty($payload['pageUrl']) || empty($payload['manualToken'])) { throw new RuntimeException('The homepage dispatcher is missing its selected page or manual owner.'); }
			return array('token' => (string) ($lock['token'] ?? ''), 'pageUrl' => (string) ($payload['pageUrl'] ?? ''), 'manualToken' => (string) ($payload['manualToken'] ?? ''), 'sourceKeys' => $payload['sourceKeys'] ?? null, 'expired' => !empty($lock['expired']));
		}

		public function is_homepage_media_dispatch($token) {
			return '' !== (string) $token && !empty($this->get_homepage_media_dispatch($token));
		}

		public function is_homepage_media_worker($token) {
			$work = $this->get_homepage_media_dispatch($token);
			return !empty($work) && '' !== $work['pageUrl'] && !$work['expired']
				&& $this->owns_manual_media_conversion_session($work['manualToken']);
		}

		private function homepage_media_worker_failure($code, $message, $page_url) {
			$result = array('success' => false, 'reason' => $code, 'message' => $message, 'complete' => false, 'processing' => false);
			$error = $this->record_homepage_media_error($code, $message, array('stage' => 'homepage-process', 'url' => $page_url));
			if ('' !== $error) { $result['historyError'] = $error; }
			return $result;
		}

		private function homepage_media_progress_result(array $progress) {
			if (empty($progress['success'])) { return $progress; }
			if (!empty($progress['publicationError']) && $progress['publicationPending'] > 0) {
				return array_merge($progress, array('success' => false, 'reason' => 'homepage_publication_failed', 'message' => $progress['publicationError'], 'stage' => $progress['publicationErrorStage'], 'processing' => false, 'complete' => false));
			}
			if ($progress['pending'] > 0 && 0 === $progress['available']) {
				return array_merge($progress, array('success' => false, 'reason' => 'homepage_media_incomplete', 'processing' => false, 'complete' => false,
					'message' => sprintf(__('Homepage media still has %1$d failed item(s) and %2$d missing queue item(s). Other available homepage work was checked. Repair the source and use Retry failed media, or refresh discovery for missing items.', 'ultracache'), $progress['failed'], $progress['missing'])));
			}
			return $progress;
		}

		private function homepage_media_process_state($work_token = '') {
			$lock = ultracache_get_lock(self::MEDIA_QUEUE_PROCESS_LOCK, true);
			$active = $this->media_queue_process_lock_active($lock);
			$matching = $active && '' !== (string) $work_token
				&& hash_equals((string) ($lock['payload']['homepageWorkId'] ?? ''), hash('sha256', (string) $work_token));
			return array('active' => $active, 'matching' => $matching);
		}

		/** Start/poll actual work using its existing dispatcher and physical resource coordinator. */
		public function request_homepage_media_work($page_url, $manual_token, $work_token = '', $source_keys = null) {
			$page_url = esc_url_raw((string) $page_url); $manual_token = sanitize_text_field((string) $manual_token);
			if ('' === $page_url || !$this->owns_manual_media_conversion_session($manual_token)) { return array('success' => false, 'reason' => 'manual_session_lost', 'message' => __('The dashboard media-conversion session expired or changed owner.', 'ultracache')); }
			$renewed = $this->renew_manual_media_conversion_session($manual_token); if (empty($renewed['success'])) { return $renewed; }
			try {
				if ($this->is_media_background_work_paused()) { return array('success' => false, 'reason' => 'background_paused', 'message' => __('Media generation is paused by an administrator.', 'ultracache')); }
				if (!$this->ensure_media_page_refs_table() || !$this->ensure_media_queue_table()) { return $this->homepage_media_worker_failure('homepage_storage_failed', __('The media queue tables are not available.', 'ultracache'), $page_url); }
				$progress = $this->homepage_media_progress_result($this->get_homepage_media_pending_summary(md5($page_url), $source_keys));
				$continue_available = 'homepage_publication_failed' === ($progress['reason'] ?? '') && (int) ($progress['available'] ?? 0) > 0;
				if ((empty($progress['success']) && !$continue_available) || !empty($progress['complete'])) { return array_merge($progress, array('processing' => false, 'message' => $progress['message'] ?? __('Homepage media checkpoint reached.', 'ultracache'))); }
				$work = $this->get_homepage_media_dispatch();
				$same = !empty($work) && $work['manualToken'] === $manual_token && $work['pageUrl'] === $page_url && $work['sourceKeys'] === $source_keys;
				$execution = $this->homepage_media_process_state($same ? $work['token'] : (string) $work_token);
				if ($execution['active']) {
					return array_merge($progress, array('processing' => true, 'workerActive' => $execution['matching'], 'waitingForProcess' => !$execution['matching'], 'workToken' => $same ? $work['token'] : (string) $work_token, 'pollAfterMs' => 1000, 'message' => $progress['message'] ?? ($execution['matching'] ? __('Homepage image conversion is continuing.', 'ultracache') : __('Another media conversion unit is still finishing.', 'ultracache'))));
				}
				$token = $same ? $work['token'] : $this->normalize_manual_media_conversion_token($work_token);
				if ('' === $token) { $token = wp_generate_uuid4(); }
				$context = array('context' => 'homepage_manual', 'pageUrl' => $page_url, 'manualToken' => $manual_token, 'sourceKeys' => $source_keys, 'acquired_at' => time());
				if (!$same || $work['expired']) {
					if (!ultracache_acquire_lock(self::MEDIA_BACKGROUND_DISPATCH_LOCK, $token, $this->get_background_generation_dispatch_lock_ttl('homepage_manual'), $context)) { return array('success' => false, 'reason' => 'locked', 'message' => __('Another media dispatcher is still finishing.', 'ultracache')); }
				} elseif (!$this->renew_background_generation_dispatch_lock($token, $this->get_background_generation_dispatch_lock_ttl('homepage_manual'), 'homepage_manual')) {
					return $this->homepage_media_worker_failure('homepage_dispatch_renew_failed', __('The homepage dispatcher could not be renewed.', 'ultracache'), $page_url);
				}
				if (!$this->send_background_generation_worker_request($token)) { return $this->homepage_media_worker_failure('homepage_worker_dispatch_failed', __('The homepage media worker request could not be sent. Its ownership was retained because delivery is uncertain.', 'ultracache'), $page_url); }
				return array_merge($progress, array('processing' => true, 'workToken' => $token, 'pollAfterMs' => 1000, 'total' => $progress['pending'], 'message' => $progress['message'] ?? __('Homepage image conversion is continuing.', 'ultracache')));
			} catch (Throwable $error) { return $this->homepage_media_worker_failure('homepage_coordinator_failed', $error->getMessage(), $page_url); }
		}

		/** Physical owner releases its dispatcher after actual completion or a real failure. */
		private function finish_homepage_media_work($token, array &$result) {
			if (empty($result['success']) || !empty($result['complete'])) {
				try { $this->release_background_generation_dispatch_lock($token); }
				catch (Throwable $error) {
					$result['dispatchReleaseError'] = $error->getMessage();
					$this->record_homepage_media_error('homepage_dispatch_release_failed', $error->getMessage(), array('stage' => 'homepage-release', 'job_id' => hash('sha256', (string) $token)));
				}
			}
		}

		private function cancel_queued_homepage_media_work($manual_token) {
			try {
				// Manual ownership has already been released; a fresh worker must recheck it.
				$work = $this->get_homepage_media_dispatch();
				if (empty($work) || $work['manualToken'] !== $manual_token) { return; }
				$execution = $this->homepage_media_process_state($work['token']);
				if ($execution['matching']) { return; }
				$this->release_background_generation_dispatch_lock($work['token']);
			} catch (Throwable $error) { $this->record_homepage_media_error('homepage_cancel_observation_failed', $error->getMessage(), array('stage' => 'homepage-cancel')); }
		}

		/** The existing physical coordinator owns the whole unit, publication and release. */
		private function run_homepage_media_worker($token) {
			$physical = ''; $owned_work = false; $work = array();
			try {
				$physical = $this->acquire_media_queue_process_lock('homepage_manual', array('homepageWorkId' => hash('sha256', (string) $token)));
				if ('' === $physical) { return array('success' => false, 'reason' => 'locked'); }
				$work = $this->get_homepage_media_dispatch($token);
				if (empty($work) || !$this->owns_background_generation_dispatch_lock($token)) { return array('success' => false, 'reason' => 'stale_dispatch'); }
				$owned_work = true;
				if (!$this->owns_manual_media_conversion_session($work['manualToken'])) {
					$result = array('success' => false, 'reason' => 'manual_session_lost'); $this->finish_homepage_media_work($token, $result); return $result;
				}
				if ($this->is_media_background_work_paused()) {
					$result = array('success' => false, 'reason' => 'background_paused'); $this->finish_homepage_media_work($token, $result); return $result;
				}
				$progress = $this->homepage_media_progress_result($this->get_homepage_media_pending_summary(md5($work['pageUrl']), $work['sourceKeys']));
				$continue_available = 'homepage_publication_failed' === ($progress['reason'] ?? '') && (int) ($progress['available'] ?? 0) > 0;
				$result = (empty($progress['success']) && !$continue_available) || !empty($progress['complete']) ? $progress : $this->process_homepage_affected_media_batch($work['pageUrl'], $work['manualToken'], $physical, $work['sourceKeys']);
				$this->finish_homepage_media_work($token, $result);
				return $result;
			} catch (Throwable $error) {
				$result = $this->homepage_media_worker_failure('homepage_worker_failed', $error->getMessage(), (string) ($work['pageUrl'] ?? ''));
				if ($owned_work) { $this->finish_homepage_media_work($token, $result); }
				return $result;
			} finally {
				if ('' !== $physical) {
					try { $this->release_media_queue_process_lock($physical); }
					catch (Throwable $error) { $this->record_homepage_media_error('homepage_physical_release_failed', $error->getMessage(), array('stage' => 'homepage-physical-release', 'job_id' => hash('sha256', (string) $token))); }
				}
			}
		}

		/**
		 * Process one conversion unit for media discovered on a public page.
		 *
		 * This is intentionally page-scoped: the homepage checkpoint is reached when
		 * no pending affected-page references remain for home_url('/'). Both Media
		 * Library attachments and local theme/plugin assets use the existing queue
		 * processors and conversion pipeline.
		 *
		 * @param string $page_url Public page URL.
		 * @param string $manual_token Owner token for the dashboard media session.
		 * @return array<string,mixed>
		 */
		public function process_homepage_affected_media_batch($page_url, $manual_token, $process_token = '', $source_keys = null) {
			$page_url = esc_url_raw((string) $page_url);
			$manual_token = sanitize_text_field((string) $manual_token);
			if ('' === $page_url || '' === $manual_token || !$this->owns_manual_media_conversion_session($manual_token)) {
				return array('success' => false, 'reason' => 'manual_session_lost', 'message' => __('The dashboard media-conversion session expired or changed owner.', 'ultracache'));
			}
			if (!$this->ensure_media_page_refs_table() || !$this->ensure_media_queue_table()) {
				return array('success' => false, 'reason' => 'media_tables_unavailable', 'message' => __('The media queue tables are not available.', 'ultracache'));
			}
			$this->renew_manual_media_conversion_session($manual_token);
			global $wpdb;
			$page_hash = md5($page_url);
			$before = $this->get_homepage_media_pending_summary($page_hash, $source_keys);
			if (empty($before['success'])) { return $before; }
			$result = array(); $source_kind = ''; $attachment_id = 0;
			if ($before['available'] > 0) {
				// A terminal failed file remains unresolved for Retry, but cannot sit
				// in front of every independent source on the same homepage.
				$queue_row = $wpdb->get_row($wpdb->prepare(
					"SELECT q.* FROM %i r INNER JOIN %i q ON q.source_kind=r.source_kind AND q.source_identity=r.source_identity AND q.format=r.format AND q.requested_format=r.requested_format WHERE r.page_url_hash=%s" . $this->homepage_media_source_filter_sql($source_keys) . " AND " . $this->homepage_media_unresolved_source_sql() . " AND q.status <> 'failed' ORDER BY r.id ASC LIMIT 1",
					$this->get_media_page_refs_table_name(), $this->get_media_queue_table_name(), $page_hash
				), ARRAY_A);
				if ($wpdb->last_error !== '') { return $this->media_queue_batch_failure('homepage_select', $wpdb->last_error); }
				if (is_array($queue_row)) {
					$source_kind = sanitize_key((string) $queue_row['source_kind']);
					$source_identity = (string) $queue_row['source_identity'];
					$format = $this->normalize_media_queue_format($queue_row['format']);
					$requested_format = (string) $queue_row['requested_format'];
					$attachment_id = (int) $queue_row['attachment_id'];
					$owns_lock = '' === (string) $process_token;
					$lock_token = $owns_lock ? $this->acquire_media_queue_process_lock('homepage_manual') : (string) $process_token;
					if ('' === $lock_token) { return array('success' => false, 'reason' => 'locked', 'message' => __('Another media conversion unit is still finishing.', 'ultracache')); }
					try {
						if (!$this->owns_media_queue_process_lock($lock_token)) { return array('success' => false, 'reason' => 'locked'); }
						$result = 'local_asset' === $source_kind ? $this->process_queued_local_asset($queue_row, $lock_token) : $this->process_queued_attachment($attachment_id, $format, true, $lock_token, $manual_token);
					} finally { if ($owns_lock) { $this->release_media_queue_process_lock($lock_token); } }
					if (empty($result['success']) && !in_array((string) ($result['queueStatus'] ?? ''), array('pending', 'done', 'skipped', 'failed'), true)) { return array_merge(array('success' => false, 'reason' => 'conversion_failed'), $result); }
				}
			}
			if (0 === $before['available'] && $before['publicationPending'] > 0 && empty($before['publicationError'])) {
				$published = $this->retry_failed_media_page_publication(array('url' => $page_url), true);
				if (is_wp_error($published)) { $result['pagePublicationFailures'][] = array('url' => $page_url, 'stage' => (string) ($published->get_error_data()['stage'] ?? 'page_purge'), 'message' => $published->get_error_message()); }
				else { $result = array_merge($result, $published); }
			}
			$after = $this->get_homepage_media_pending_summary($page_hash, $source_keys);
			if (empty($after['success'])) { return $after; }
			$progress = array_merge($after, array('complete' => !empty($after['complete']), 'hasMore' => $after['available'] > 0 || $after['publicationPending'] > 0,
				'onDemandAffectedPagesPurged' => (int) ($result['onDemandAffectedPagesPurged'] ?? 0),
				'total' => max($before['pending'], $after['pending']), 'processed' => max(0, $before['pending'] - $after['pending']),
				'sourceKind' => $source_kind, 'attachmentId' => $attachment_id));
			if (!empty($result['publicationTrackingError'])) { $progress['publicationTrackingError'] = $result['publicationTrackingError']; $progress['publicationTrackingErrorStage'] = $result['publicationTrackingErrorStage']; }
			if (!empty($result['pagePublicationTrackingErrors'])) { $progress['pagePublicationTrackingErrors'] = $result['pagePublicationTrackingErrors']; }
			foreach ((array) ($result['pagePublicationFailures'] ?? array()) as $failure) {
				if (($failure['url'] ?? '') === $page_url) { return array_merge($progress, array('success' => false, 'reason' => 'homepage_publication_failed', 'message' => $failure['message'], 'stage' => $failure['stage'], 'complete' => false)); }
			}
			$publication = $this->homepage_media_progress_result($after);
			if (empty($publication['success']) && 'homepage_publication_failed' === ($publication['reason'] ?? '')) { return array_merge($progress, $publication); }
			if ($after['pending'] > 0 && $after['available'] === 0) {
				$message = sprintf(__('Homepage media still has %1$d failed item(s) and %2$d missing queue item(s). Other available homepage work was checked. Repair the source and use Retry failed media, or refresh discovery for missing items.', 'ultracache'), $after['failed'], $after['missing']);
				if ($after['missing'] > 0) { Ultra_Cache_Error_History::record('media_queue', 'homepage_queue_item_missing', $message, array('url' => $page_url, 'missing' => $after['missing'])); }
				return array_merge($progress, array('success' => false, 'reason' => 'homepage_media_incomplete', 'message' => $message));
			}
			if (!empty($result) && empty($result['success']) && ($result['queueStatus'] ?? '') === 'failed') {
				return array_merge($result, $progress, array('success' => false, 'reason' => 'conversion_failed', 'message' => (string) ($result['failureDetail'] ?? __('One homepage image failed. Continuing other available images.', 'ultracache'))));
			}
			return array_merge($progress, array('message' => $progress['complete'] ? __('Homepage media checkpoint reached.', 'ultracache') : __('Homepage image conversion is continuing.', 'ultracache')));
		}


	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
}
