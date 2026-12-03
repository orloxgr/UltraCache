<?php
/**
 * Persistent browser-observed LCP storage.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_LCP_Observation_Storage_Trait
{
    private $lcp_observation_mutation_active = false;
    private $lcp_manual_selector_request_cache = array();

    /** Serialize page changes; manual choices commit in the owned state store with mappings. */
    private function mutate_lcp_observation_page($page_hash, callable $mutation, $manual_choice = false)
    {
        global $wpdb;
        if ($this->lcp_observation_mutation_active) { return $mutation(); }
        if (!self::ensure_lcp_observations_table() || !function_exists('ultracache_acquire_lock')) {
            return new WP_Error('ultracache_lcp_storage', __('LCP storage is unavailable.', 'ultracache'), array('status' => 500));
        }
        $lock = 'ultracache_lcp_page_' . $page_hash;
        $token = wp_generate_uuid4();
        if (!ultracache_acquire_lock($lock, $token, 30)) {
            return new WP_Error('ultracache_lcp_busy', __('LCP page is being updated. Retry shortly.', 'ultracache'), array('status' => 409));
        }
        $transaction = false;
        try {
            // Core options can be MyISAM: manual choices and mappings belong
            // in the plugin's own transaction, not a cross-engine option write.
            $tables = array(self::get_lcp_observations_table_name());
            if ($manual_choice) { $tables[] = ultracache_get_locks_table_name(); }
            foreach (array_unique($tables) as $table) {
                $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
                $supports = $wpdb->get_var($wpdb->prepare('SELECT TRANSACTIONS FROM information_schema.ENGINES WHERE ENGINE = %s', (string) ($status['Engine'] ?? '')));
                if ('YES' !== strtoupper((string) $supports)) {
                    return new WP_Error('ultracache_lcp_transactions', __('LCP updates require transactional database tables.', 'ultracache'), array('status' => 500));
                }
            }
            if (false === $wpdb->query('START TRANSACTION')) { return new WP_Error('ultracache_lcp_storage', __('LCP transaction could not start.', 'ultracache'), array('status' => 500)); }
            $transaction = true;
            $this->lcp_observation_mutation_active = true;
            $result = $mutation();
            if (is_wp_error($result)) { return $result; }
            if (false === $result || false === $wpdb->query('COMMIT')) { return new WP_Error('ultracache_lcp_storage', __('LCP update could not be committed.', 'ultracache'), array('status' => 500)); }
            $transaction = false;
            return $result;
        } catch (\Throwable $error) {
            return new WP_Error('ultracache_lcp_storage', __('LCP update failed.', 'ultracache'), array('status' => 500));
        } finally {
            if ($transaction) { $wpdb->query('ROLLBACK'); }
            $this->lcp_observation_mutation_active = false;
            unset($this->lcp_manual_selector_request_cache[ultracache_get_locks_table_name() . '|' . $page_hash]);
            ultracache_release_lock($lock, $token);
        }
    }

    private function sanitize_lcp_page_manual_selector($selector)
    {
        $selector = preg_replace('/[\r\n\t]+/', ' ', (string) $selector);
        $selector = trim(wp_strip_all_tags((string) $selector));
        return preg_match('/[\x00-\x1F\x7F]/', $selector) ? '' : $selector;
    }

    private function get_lcp_page_manual_selector_state_name($page_hash)
    {
        $page_hash = strtolower(trim((string) $page_hash));
        return preg_match('/\A[a-f0-9]{64}\z/D', $page_hash) ? 'ultracache_state:lcp.manual.' . $page_hash : '';
    }

    private function get_lcp_page_manual_selector_by_hash($page_hash, $request_snapshot = false)
    {
        global $wpdb;
        $state_name = $this->get_lcp_page_manual_selector_state_name($page_hash);
        if ('' === $state_name) { return ''; }
        $cache_key = ultracache_get_locks_table_name() . '|' . strtolower(trim((string) $page_hash));
        if ($request_snapshot && array_key_exists($cache_key, $this->lcp_manual_selector_request_cache)) {
            $state = $this->lcp_manual_selector_request_cache[$cache_key];
        } else {
            $table = ultracache_get_locks_table_name();
            // The schema-version option is not the choice's authority. A lost
            // marker must not make a saved (or cleared) choice disappear.
            $exists = $this->query_lcp_diagnostics('get_var', 'manual_choice_table', $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $row = $exists === $table ? $this->query_lcp_diagnostics('get_row', 'manual_choice', $wpdb->prepare(
                "SELECT payload, revision FROM %i WHERE lock_name=%s AND record_kind='state'", $table, $state_name
            ), ARRAY_A) : null;
            $state = is_array($row) ? array('payload' => json_decode((string) $row['payload'], true)) : array();
            if ($request_snapshot) { $this->lcp_manual_selector_request_cache[$cache_key] = $state; }
        }
        if ($state) {
            // An explicit empty selector clears the per-page override.
            if (!isset($state['payload']['selector']) || !is_string($state['payload']['selector'])) {
                throw new RuntimeException(__('The stored Manual LCP selector is invalid.', 'ultracache'));
            }
            return $this->sanitize_lcp_page_manual_selector($state['payload']['selector']);
        }
        return '';
    }

    /** Called only inside the page mutation's existing transaction and lock. */
    private function store_lcp_page_manual_selector_choice($page_hash, $selector)
    {
        global $wpdb;
        $name = $this->get_lcp_page_manual_selector_state_name($page_hash);
        $payload = wp_json_encode(array('selector' => $selector));
        if (!$this->lcp_observation_mutation_active || '' === $name || !is_string($payload)) { return false; }
        $table = ultracache_get_locks_table_name(); $now = time();
        $written = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (lock_name, record_kind, token, payload, revision, acquired_at, updated_at, expires_at)
            VALUES (%s, 'state', %s, %s, 1, %d, %d, 0)
            ON DUPLICATE KEY UPDATE record_kind='state', payload=VALUES(payload), revision=revision+1, updated_at=VALUES(updated_at), expires_at=0",
            $table, $name, wp_generate_uuid4(), $payload, $now, $now
        ));
        return false !== $written && $payload === $wpdb->get_var($wpdb->prepare(
            "SELECT payload FROM %i WHERE lock_name=%s AND record_kind='state'", $table, $name
        ));
    }

    private function record_lcp_manual_choice_failure($code, $message, $stage)
    {
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('lcp', $code, $message, array('stage' => $stage));
            }
        } catch (Throwable $error) { unset($error); }
    }

    private function get_lcp_page_manual_selector_for_url($page_url)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        if ('' === $page_url) { return ''; }
        // Frontend passes share a request snapshot of owned state only.
        return $this->get_lcp_page_manual_selector_by_hash(hash('sha256', $page_url), true);
    }

    private function replace_lcp_page_manual_selector_rows($table, $page_hash, $page_url, $selector)
    {
        if (!$this->lcp_observation_mutation_active) {
            $result = $this->mutate_lcp_observation_page($page_hash, function () use ($table, $page_hash, $page_url, $selector) {
                return $this->replace_lcp_page_manual_selector_rows($table, $page_hash, $page_url, $selector);
            });
            return !is_wp_error($result) && (bool) $result;
        }
        global $wpdb;

        $selector_hash = $this->get_lcp_observation_selector_hash($selector);
        if (64 !== strlen($selector_hash)) {
            return false;
        }

        $now = time();
        $candidate_window = wp_json_encode(array());

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Creates the three authoritative viewport rows for one explicitly saved UltraCache manual LCP selector.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO %i (
                    page_url_hash, page_url, selector_hash, selector, viewport, element_tag,
                    resource_type, resource_url_hash, resource_url, observation_source,
                    observation_count, status, learning_state, confirmation_count, candidate_window,
                    locked_at, last_refresh_at, first_seen, last_seen, confirmed_at, updated_at
                ) VALUES
                    (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s, %d, %s, %d, %d, %d, %d, %d, %d),
                    (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s, %d, %s, %d, %d, %d, %d, %d, %d),
                    (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s, %d, %s, %d, %d, %d, %d, %d, %d)
                ON DUPLICATE KEY UPDATE
                    page_url = VALUES(page_url),
                    selector = VALUES(selector),
                    element_tag = VALUES(element_tag),
                    resource_type = VALUES(resource_type),
                    resource_url_hash = VALUES(resource_url_hash),
                    resource_url = VALUES(resource_url),
                    observation_source = VALUES(observation_source),
                    observation_count = VALUES(observation_count),
                    status = VALUES(status),
                    learning_state = VALUES(learning_state),
                    confirmation_count = VALUES(confirmation_count),
                    candidate_window = VALUES(candidate_window),
                    locked_at = VALUES(locked_at),
                    last_refresh_at = VALUES(last_refresh_at),
                    first_seen = VALUES(first_seen),
                    last_seen = VALUES(last_seen),
                    confirmed_at = VALUES(confirmed_at),
                    updated_at = VALUES(updated_at)",
                $table,
                $page_hash,
                $page_url,
                $selector_hash,
                $selector,
                'mobile',
                '',
                'unknown',
                '',
                '',
                'manual',
                0,
                'confirmed',
                'locked',
                0,
                $candidate_window,
                $now,
                0,
                0,
                0,
                $now,
                $now,
                $page_hash,
                $page_url,
                $selector_hash,
                $selector,
                'tablet',
                '',
                'unknown',
                '',
                '',
                'manual',
                0,
                'confirmed',
                'locked',
                0,
                $candidate_window,
                $now,
                0,
                0,
                0,
                $now,
                $now,
                $page_hash,
                $page_url,
                $selector_hash,
                $selector,
                'desktop',
                '',
                'unknown',
                '',
                '',
                'manual',
                0,
                'confirmed',
                'locked',
                0,
                $candidate_window,
                $now,
                0,
                0,
                0,
                $now,
                $now
            )
        );
        if (false === $inserted) {
            return false;
        }

        if (!$this->ultracache_reset_lcp_page_probe_evidence($table, $page_hash, $page_url, $now)) { return false; }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stales only competing mappings for the same explicitly overridden page.
        $staled = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, updated_at = %d WHERE page_url_hash = %s AND selector_hash <> %s AND status IN (%s, %s)',
                $table,
                'stale',
                $now,
                $page_hash,
                $selector_hash,
                'confirmed',
                'pending'
            )
        );

        return false !== $staled;
    }

    public function save_lcp_page_manual_selector($page_hash, $selector)
    {
        global $wpdb;

        $page_hash = strtolower(trim((string) $page_hash));
        $selector = $this->sanitize_lcp_page_manual_selector($selector);
        if ('' === $this->get_lcp_page_manual_selector_state_name($page_hash)) {
            return new WP_Error('ultracache_invalid_lcp_page_hash', __('Invalid LCP page identifier.', 'ultracache'), array('status' => 400));
        }
        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return new WP_Error('ultracache_lcp_table_unavailable', __('The LCP observations table is unavailable.', 'ultracache'), array('status' => 500));
        }

        $table = self::get_lcp_observations_table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads one administrator-selected UltraCache-owned page scope.
        $page_url = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT page_url FROM %i WHERE page_url_hash = %s ORDER BY id ASC LIMIT 1',
                $table,
                $page_hash
            )
        );
        $page_url = $this->normalize_lcp_observation_page_url((string) $page_url);
        if ('' === $page_url) {
            return new WP_Error('ultracache_lcp_page_missing', __('The selected LCP URL no longer exists.', 'ultracache'), array('status' => 404));
        }

        $mutation = $this->mutate_lcp_observation_page($page_hash, function () use ($wpdb, $table, $page_hash, $page_url, $selector) {
            if ('' === $selector) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Clears only the removed manual scope for one administrator-selected page.
                $deleted = $wpdb->delete(
                    $table,
                    array('page_url_hash' => $page_hash, 'observation_source' => 'manual'),
                    array('%s', '%s')
                );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reopens the page for automatic discovery after its manual override is cleared.
                $updated = $wpdb->update(
                    $table,
                    array(
                        'learning_state'     => 'learning',
                        'confirmation_count' => 0,
                        'candidate_window'   => wp_json_encode(array()),
                        'locked_at'          => 0,
                        'updated_at'         => time(),
                    ),
                    array('page_url_hash' => $page_hash),
                    array('%s', '%d', '%s', '%d', '%d'),
                    array('%s')
                );
                if (false === $deleted || false === $updated) { return false; }
            } else {
                if (!$this->replace_lcp_page_manual_selector_rows($table, $page_hash, $page_url, $selector)) {
                    return new WP_Error('ultracache_lcp_manual_mapping_failed', __('The LCP mapping could not be updated.', 'ultracache'), array('status' => 500));
                }
            }
            return $this->store_lcp_page_manual_selector_choice($page_hash, $selector);
        }, true);
        if (is_wp_error($mutation)) { return $mutation; }

        $this->reset_cache_write_error();
        $purged = method_exists($this, 'purge_page_cache_url_only')
            ? (bool) $this->purge_page_cache_url_only($page_url)
            : (method_exists($this, 'purge_url') ? (bool) $this->purge_url($page_url) : false);
        $purge_error = $purged ? array() : $this->get_last_cache_write_error();
        $cacheable_scope = $this->is_lcp_observation_page_cacheable_url($page_url);
        $refresh_queued = $cacheable_scope && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'enqueue_lcp_refresh_url')
            ? (bool) Ultra_Cache_WP::enqueue_lcp_refresh_url($page_url) : null;
        $message = '' === $selector
            ? __('Manual LCP selector cleared for this URL.', 'ultracache') : __('Manual LCP selector saved for this URL.', 'ultracache');
        if (!$cacheable_scope) {
            $message .= ' ' . __('This URL is outside the current cache scope; no new cache refresh was queued.', 'ultracache');
        } elseif (false === $refresh_queued) {
            $message .= ' ' . __('The page refresh could not be queued automatically.', 'ultracache');
        }

        $result = array(
            'success'        => true,
            'manualSelectorSaved' => true,
            'pageHash'       => $page_hash,
            'pageUrl'        => $page_url,
            'manualSelector' => $selector,
            'purged'         => $purged,
            'refreshQueued'  => $refresh_queued,
            'refreshSkippedReason' => !$cacheable_scope ? 'url-not-cacheable' : '',
            'message'        => $message,
        );
        if ($cacheable_scope && !$purged) {
            $result['success'] = false;
            $result['status'] = 500;
            $result['cacheError'] = $purge_error;
            $message = __('The Manual LCP selector was saved, but the page cache could not be cleared. Retry Save after resolving the cache error.', 'ultracache');
            if (!empty($purge_error['message'])) { $message .= ' ' . $purge_error['message']; }
            $result['message'] = $message;
            return new WP_Error('ultracache_lcp_manual_cache_purge_failed', $message, $result);
        }
        return $result;
    }

    public static function get_lcp_observations_db_version()
    {
        return '6';
    }

    public static function get_lcp_observations_db_version_option_key()
    {
        return 'ultracache_lcp_observations_db_version';
    }

    public static function get_lcp_observations_table_name()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return '';
        }

        $table = $wpdb->prefix . 'ultracache_lcp_observations';
        return function_exists('ultracache_validate_custom_table_name')
            ? ultracache_validate_custom_table_name($table, 'lcp_observations')
            : $table;
    }

    public static function lcp_observations_table_exists()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return false;
        }

        $table = self::get_lcp_observations_table_name();
        if ('' === $table) {
            return false;
        }

        $cache_key = 'ultracache_lcp_observations_table_exists_' . md5($table);
        $found = false;
        $cached = wp_cache_get($cache_key, 'ultracache', false, $found);
        if ($found && is_bool($cached)) {
            return $cached;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Schema existence check for an UltraCache-owned custom table; cached below.
        $found_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        $exists = (string) $found_table === (string) $table;
        wp_cache_set($cache_key, $exists, 'ultracache', HOUR_IN_SECONDS);

        return $exists;
    }

    private static function invalidate_lcp_observations_table_exists_cache()
    {
        $table = self::get_lcp_observations_table_name();
        if ('' !== $table) {
            wp_cache_delete('ultracache_lcp_observations_table_exists_' . md5($table), 'ultracache');
        }
    }

    public static function ensure_lcp_observations_table($force_check = false)
    {
        global $wpdb;
        static $ensured = null;

        if ($force_check) {
            $ensured = null;
            self::invalidate_lcp_observations_table_exists_cache();
        }

        if (true === $ensured) {
            return true;
        }

        if ((defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) || !($wpdb instanceof wpdb)) {
            return false;
        }

        $table = self::get_lcp_observations_table_name();
        if ('' === $table) {
            return false;
        }

        $version = (string) get_option(self::get_lcp_observations_db_version_option_key(), '');
        if (!$force_check && self::get_lcp_observations_db_version() === $version) {
            $ensured = true;
            return true;
        }
        if (self::get_lcp_observations_db_version() === $version && self::lcp_observations_table_exists()) {
            $ensured = true;
            return true;
        }

        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
            return false;
        }

        $charset_collate = ultracache_sql_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            page_url_hash char(64) NOT NULL DEFAULT '',
            page_url text NOT NULL,
            selector_hash char(64) NOT NULL DEFAULT '',
            selector longtext NOT NULL,
            viewport varchar(12) NOT NULL DEFAULT '',
            element_tag varchar(80) NOT NULL DEFAULT '',
            resource_type varchar(20) NOT NULL DEFAULT 'unknown',
            resource_url_hash char(64) NOT NULL DEFAULT '',
            resource_url text NULL,
            request_credentials_mode varchar(20) NOT NULL DEFAULT 'unknown',
            observation_source varchar(32) NOT NULL DEFAULT 'browser',
            observation_count bigint(20) unsigned NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'confirmed',
            learning_state varchar(20) NOT NULL DEFAULT 'locked',
            confirmation_count bigint(20) unsigned NOT NULL DEFAULT 2,
            candidate_window longtext NULL,
            locked_at bigint(20) unsigned NOT NULL DEFAULT 0,
            last_refresh_at bigint(20) unsigned NOT NULL DEFAULT 0,
            first_seen bigint(20) unsigned NOT NULL DEFAULT 0,
            last_seen bigint(20) unsigned NOT NULL DEFAULT 0,
            confirmed_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            page_probe_state varchar(20) NOT NULL DEFAULT '',
            page_probe_count smallint(5) unsigned NOT NULL DEFAULT 0,
            page_probe_last_status smallint(5) unsigned NOT NULL DEFAULT 0,
            page_probe_last_at bigint(20) unsigned NOT NULL DEFAULT 0,
            page_probe_next_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY page_selector_viewport (page_url_hash, selector_hash, viewport),
            KEY page_viewport (page_url_hash, viewport),
            KEY status_last_seen (status, last_seen),
            KEY updated_id (updated_at, id),
            KEY status_updated (status, updated_at, id),
            KEY status_learning_probe (status, learning_state, page_probe_next_at, updated_at, id),
            KEY learning_state_updated (learning_state, updated_at, id),
            KEY source_updated (observation_source, updated_at, id),
            KEY viewport_updated (viewport, updated_at, id),
            KEY resource_url_hash (resource_url_hash)
        ) {$charset_collate};";

        dbDelta($sql);
        self::invalidate_lcp_observations_table_exists_cache();

        if (self::lcp_observations_table_exists()) {
            // Do not publish the new schema version if an ALTER was rejected.
            // Selectors are not indexed directly; their complete value is paired
            // with the existing fixed-size selector_hash index.
            $selector_column = $wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i WHERE Field = %s', $table, 'selector'), ARRAY_A);
            if ('longtext' !== strtolower((string) ($selector_column['Type'] ?? ''))) {
                if (class_exists('Ultra_Cache_Error_History')) {
                    Ultra_Cache_Error_History::record('lcp', 'lcp_schema_update_failed', __('The LCP selector storage could not be upgraded. Check the database ALTER permission and retry the operation.', 'ultracache'));
                }
                return false;
            }
            update_option(self::get_lcp_observations_db_version_option_key(), self::get_lcp_observations_db_version(), false);
            $ensured = true;
            return true;
        }

        return false;
    }

    private function get_stale_lcp_observation_retention_seconds()
    {
        return (int) apply_filters('ultracache_stale_lcp_observation_retention_seconds', 30 * DAY_IN_SECONDS);
    }

    private function get_pending_lcp_observation_retention_seconds()
    {
        return (int) apply_filters('ultracache_pending_lcp_observation_retention_seconds', 30 * DAY_IN_SECONDS);
    }

    private function get_lcp_observation_page_hash($page_url)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        return '' === $page_url ? '' : hash('sha256', $page_url);
    }

    /**
     * Read one exact LCP observation row with the prepared statement at the database sink.
     *
     * @param string $table          Validated UltraCache observations table.
     * @param string $page_url_hash  Normalized page URL hash.
     * @param string $page_url       Normalized page URL.
     * @param string $selector_hash  Validated selector hash.
     * @param string $viewport       Validated viewport.
     * @return array<string,mixed>|null
     */
    private function select_lcp_observation_row_from_db($table, $page_url_hash, $page_url, $selector_hash, $viewport)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads one UltraCache-owned LCP mapping row for comparison before an atomic upsert.
        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT page_url, selector_hash, selector, viewport, element_tag, resource_type, resource_url, request_credentials_mode, observation_source, observation_count, status, learning_state, confirmation_count, candidate_window, locked_at, last_refresh_at, first_seen, last_seen, confirmed_at, updated_at FROM %i WHERE page_url_hash = %s AND page_url = %s AND selector_hash = %s AND viewport = %s LIMIT 1',
                $table,
                $page_url_hash,
                $page_url,
                $selector_hash,
                $viewport
            ),
            ARRAY_A
        );
    }

    private function get_lcp_observation_row($page_url, $selector_hash, $viewport)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        $selector_hash = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $selector_hash));
        $viewport = sanitize_key((string) $viewport);

        if (
            '' === $page_url
            || !$this->is_lcp_observation_page_eligible_url($page_url)
            || 64 !== strlen($page_url_hash)
            || 64 !== strlen($selector_hash)
            || !in_array($viewport, array('mobile', 'tablet', 'desktop'), true)
            || !self::ensure_lcp_observations_table()
        ) {
            return array();
        }

        $table = self::get_lcp_observations_table_name();
        $row = $this->select_lcp_observation_row_from_db($table, $page_url_hash, $page_url, $selector_hash, $viewport);
        if (!is_array($row) && !$this->lcp_observation_mutation_active && self::has_lcp_observation_database_error() && self::ensure_lcp_observations_table(true)) {
            $row = $this->select_lcp_observation_row_from_db($table, $page_url_hash, $page_url, $selector_hash, $viewport);
        }

        return is_array($row) ? $row : array();
    }

    /**
     * Read confirmed mappings for one page and retain only configured manual selectors.
     *
     * The database query uses a fixed prepared template. Selector hashes are already
     * validated by the caller and are matched in PHP so Plugin Check can verify the
     * complete prepared statement without a generated IN clause.
     *
     * @param string            $table           Validated observations table.
     * @param string            $page_url_hash   Normalized page URL hash.
     * @param string            $page_url        Normalized page URL.
     * @param array<int,string> $selector_hashes Validated selector hashes.
     * @return array<int,array<string,mixed>>|null
     */
    private function select_lcp_observation_records_for_page_from_db($table, $page_url_hash, $page_url, array $selector_hashes)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the bounded set of confirmed UltraCache-owned LCP mappings for one exact page before matching configured manual selector hashes in PHP.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, page_url, selector_hash, selector, viewport, element_tag, resource_type, resource_url, request_credentials_mode, observation_source, observation_count, status, learning_state, confirmation_count, candidate_window, locked_at, last_refresh_at, first_seen, last_seen, confirmed_at, updated_at FROM %i WHERE page_url_hash = %s AND page_url = %s AND status = %s ORDER BY confirmed_at DESC, updated_at DESC, observation_count DESC, id DESC',
                $table,
                $page_url_hash,
                $page_url,
                'confirmed'
            ),
            ARRAY_A
        );

        if (!is_array($rows)) {
            return null;
        }

        $allowed_selector_hashes = array_fill_keys($selector_hashes, true);

        return array_values(array_filter($rows, static function ($row) use ($allowed_selector_hashes) {
            $selector_hash = is_array($row) ? strtolower((string) ($row['selector_hash'] ?? '')) : '';
            return isset($allowed_selector_hashes[$selector_hash]);
        }));
    }

    private function get_lcp_observation_records_for_page_from_db($page_url, array $selector_hashes)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        $selector_hashes = array_values(array_unique(array_filter(array_map(static function ($hash) {
            $hash = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $hash));
            return 64 === strlen($hash) ? $hash : '';
        }, $selector_hashes))));

        if ('' === $page_url || !$this->is_lcp_observation_page_eligible_url($page_url) || 64 !== strlen($page_url_hash) || empty($selector_hashes) || !self::ensure_lcp_observations_table()) {
            return array();
        }

        $table = self::get_lcp_observations_table_name();
        $rows = $this->select_lcp_observation_records_for_page_from_db($table, $page_url_hash, $page_url, $selector_hashes);
        if (!is_array($rows) && self::has_lcp_observation_database_error() && self::ensure_lcp_observations_table(true)) {
            $rows = $this->select_lcp_observation_records_for_page_from_db($table, $page_url_hash, $page_url, $selector_hashes);
        }

        return is_array($rows) ? $rows : array();
    }

    /**
     * Read confirmed automatic mappings for one page.
     *
     * @param string $table         Validated observations table.
     * @param string $page_url_hash Normalized page URL hash.
     * @param string $page_url      Normalized page URL.
     * @return array<int,array<string,mixed>>|null
     */
    private function select_automatic_lcp_observation_records_from_db($table, $page_url_hash, $page_url)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads confirmed automatic UltraCache LCP mappings for one page.
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, page_url, selector_hash, selector, viewport, element_tag, resource_type, resource_url, request_credentials_mode, observation_source, observation_count, status, learning_state, confirmation_count, candidate_window, locked_at, last_refresh_at, first_seen, last_seen, confirmed_at, updated_at FROM %i WHERE page_url_hash = %s AND page_url = %s AND observation_source = %s AND status = %s ORDER BY confirmed_at DESC, updated_at DESC, observation_count DESC, id DESC',
                $table,
                $page_url_hash,
                $page_url,
                'automatic',
                'confirmed'
            ),
            ARRAY_A
        );
    }

    private function get_automatic_lcp_observation_records_for_page_from_db($page_url)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        if ('' === $page_url || !$this->is_lcp_observation_page_eligible_url($page_url) || 64 !== strlen($page_url_hash) || !self::ensure_lcp_observations_table()) {
            return array();
        }

        $table = self::get_lcp_observations_table_name();
        $rows = $this->select_automatic_lcp_observation_records_from_db($table, $page_url_hash, $page_url);
        if (!is_array($rows) && self::has_lcp_observation_database_error() && self::ensure_lcp_observations_table(true)) {
            $rows = $this->select_automatic_lcp_observation_records_from_db($table, $page_url_hash, $page_url);
        }

        return is_array($rows) ? $rows : array();
    }

    /**
     * Read the active winner for one page and viewport.
     *
     * @param string $table         Validated observations table.
     * @param string $page_url_hash Normalized page URL hash.
     * @param string $page_url      Normalized page URL.
     * @param string $viewport      Validated viewport.
     * @return array<string,mixed>|null
     */
    private function select_confirmed_lcp_observation_winner_from_db($table, $page_url_hash, $page_url, $viewport)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the active UltraCache LCP winner for one page and viewport.
        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT page_url, selector_hash, selector, viewport, element_tag, resource_type, resource_url, request_credentials_mode, observation_source, observation_count, status, learning_state, confirmation_count, candidate_window, locked_at, last_refresh_at, first_seen, last_seen, confirmed_at, updated_at FROM %i WHERE page_url_hash = %s AND page_url = %s AND viewport = %s AND status = %s ORDER BY confirmed_at DESC, updated_at DESC, observation_count DESC, id DESC LIMIT 1',
                $table,
                $page_url_hash,
                $page_url,
                $viewport,
                'confirmed'
            ),
            ARRAY_A
        );
    }

    private function get_confirmed_lcp_observation_winner_for_page_viewport($page_url, $viewport)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        $viewport = sanitize_key((string) $viewport);
        if (
            '' === $page_url
            || !$this->is_lcp_observation_page_eligible_url($page_url)
            || 64 !== strlen($page_url_hash)
            || !in_array($viewport, array('mobile', 'tablet', 'desktop'), true)
            || !self::ensure_lcp_observations_table()
        ) {
            return array();
        }

        $table = self::get_lcp_observations_table_name();
        $row = $this->select_confirmed_lcp_observation_winner_from_db($table, $page_url_hash, $page_url, $viewport);
        if (!is_array($row) && self::has_lcp_observation_database_error() && self::ensure_lcp_observations_table(true)) {
            $row = $this->select_confirmed_lcp_observation_winner_from_db($table, $page_url_hash, $page_url, $viewport);
        }

        return is_array($row) ? $row : array();
    }

    /**
     * Report whether the previous LCP database operation failed.
     *
     * @return bool
     */
    private static function has_lcp_observation_database_error()
    {
        global $wpdb;

        return $wpdb instanceof wpdb && '' !== (string) $wpdb->last_error;
    }

    /**
     * Execute the atomic LCP observation upsert.
     */
    private function execute_lcp_observation_upsert($table, array $record)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic upsert into the UltraCache-owned persistent LCP mapping table.
        return $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO %i (
                    page_url_hash, page_url, selector_hash, selector, viewport, element_tag,
                    resource_type, resource_url_hash, resource_url, request_credentials_mode, observation_source,
                    observation_count, status, learning_state, confirmation_count, candidate_window,
                    locked_at, last_refresh_at, first_seen, last_seen, confirmed_at, updated_at
                ) VALUES (
                    %s, %s, %s, %s, %s, %s,
                    %s, %s, %s, %s, %s,
                    %d, %s, %s, %d, %s,
                    %d, %d, %d, %d, %d, %d
                ) ON DUPLICATE KEY UPDATE
                    first_seen = IF(status = %s, VALUES(first_seen), first_seen),
                    page_url = VALUES(page_url),
                    selector = VALUES(selector),
                    element_tag = VALUES(element_tag),
                    resource_type = VALUES(resource_type),
                    resource_url_hash = VALUES(resource_url_hash),
                    resource_url = VALUES(resource_url),
                    request_credentials_mode = VALUES(request_credentials_mode),
                    observation_source = VALUES(observation_source),
                    observation_count = VALUES(observation_count),
                    status = VALUES(status),
                    learning_state = VALUES(learning_state),
                    confirmation_count = VALUES(confirmation_count),
                    candidate_window = VALUES(candidate_window),
                    locked_at = VALUES(locked_at),
                    last_refresh_at = VALUES(last_refresh_at),
                    last_seen = VALUES(last_seen),
                    confirmed_at = VALUES(confirmed_at),
                    updated_at = VALUES(updated_at)",
                $table,
                $record['page_url_hash'],
                $record['page_url'],
                $record['selector_hash'],
                $record['selector'],
                $record['viewport'],
                $record['element_tag'],
                $record['resource_type'],
                $record['resource_url_hash'],
                $record['resource_url'],
                $record['request_credentials_mode'],
                $record['observation_source'],
                $record['observation_count'],
                $record['status'],
                $record['learning_state'],
                $record['confirmation_count'],
                $record['candidate_window'],
                $record['locked_at'],
                $record['last_refresh_at'],
                $record['now'],
                $record['now'],
                $record['confirmed_at'],
                $record['now'],
                'stale'
            )
        );
    }

    private function stale_competing_lcp_observations($table, $now, $page_url_hash, $page_url, $viewport, $selector_hash)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Updates only competing UltraCache-owned mappings for the same page and viewport.
        return $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, updated_at = %d WHERE page_url_hash = %s AND page_url = %s AND viewport = %s AND selector_hash <> %s AND status IN (%s, %s)',
                $table,
                'stale',
                $now,
                $page_url_hash,
                $page_url,
                $viewport,
                $selector_hash,
                'confirmed',
                'pending'
            )
        );
    }

    private function upsert_lcp_observation_row(array $record)
    {
        if (!self::ensure_lcp_observations_table()) {
            return false;
        }

        $page_url = $this->normalize_lcp_observation_page_url($record['page_url'] ?? '');
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        $selector_hash = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) ($record['selector_hash'] ?? '')));
        $selector = (string) ($record['selector'] ?? '');
        $viewport = sanitize_key((string) ($record['viewport'] ?? ''));
        $element_tag = substr(sanitize_key((string) ($record['element_tag'] ?? '')), 0, 80);
        $resource_type = sanitize_key((string) ($record['resource_type'] ?? 'unknown'));
        $resource_url = esc_url_raw((string) ($record['resource_url'] ?? ''));
        $resource_url_hash = '' === $resource_url ? '' : hash('sha256', $resource_url);
        $request_credentials_mode = $this->normalize_lcp_request_credentials_mode($record['request_credentials_mode'] ?? 'unknown');
        $observation_source = sanitize_key((string) ($record['observation_source'] ?? 'manual'));
        $observation_count = max(1, absint($record['observation_count'] ?? 1));
        $status = sanitize_key((string) ($record['status'] ?? 'confirmed'));
        $learning_state = sanitize_key((string) ($record['learning_state'] ?? 'locked'));
        $confirmation_count = max(0, absint($record['confirmation_count'] ?? 0));
        $candidate_window = (string) ($record['candidate_window'] ?? '[]');
        $decoded_window = json_decode($candidate_window, true);
        $candidate_window = wp_json_encode(is_array($decoded_window) ? array_slice($decoded_window, -3) : array());
        $locked_at = 'locked' === $learning_state ? max(1, absint($record['locked_at'] ?? time())) : 0;
        $last_refresh_at = absint($record['last_refresh_at'] ?? 0);
        $now = max(1, absint($record['observed_at'] ?? time()));
        $confirmed_at = 'confirmed' === $status ? max(1, absint($record['confirmed_at'] ?? $now)) : 0;

        if (
            '' === $page_url
            || !$this->is_lcp_observation_page_eligible_url($page_url)
            || 64 !== strlen($page_url_hash)
            || 64 !== strlen($selector_hash)
            || '' === $selector
            || !in_array($viewport, array('mobile', 'tablet', 'desktop'), true)
            || !in_array($resource_type, array('text', 'image', 'background', 'poster', 'video', 'unknown'), true)
            || !in_array($observation_source, array('manual', 'automatic', 'browser'), true)
            || !in_array($status, array('pending', 'confirmed'), true)
            || !in_array($learning_state, array('learning', 'locked'), true)
        ) {
            return false;
        }

        $prepared = array(
            'page_url_hash'      => $page_url_hash,
            'page_url'           => $page_url,
            'selector_hash'      => $selector_hash,
            'selector'           => $selector,
            'viewport'           => $viewport,
            'element_tag'        => $element_tag,
            'resource_type'      => $resource_type,
            'resource_url_hash'  => $resource_url_hash,
            'resource_url'             => $resource_url,
            'request_credentials_mode' => $request_credentials_mode,
            'observation_source'       => $observation_source,
            'observation_count'  => $observation_count,
            'status'             => $status,
            'learning_state'     => $learning_state,
            'confirmation_count' => $confirmation_count,
            'candidate_window'   => $candidate_window,
            'locked_at'          => $locked_at,
            'last_refresh_at'    => $last_refresh_at,
            'now'                => $now,
            'confirmed_at'       => $confirmed_at,
        );

        $table = self::get_lcp_observations_table_name();
        $result = $this->execute_lcp_observation_upsert($table, $prepared);
        if (false === $result && !$this->lcp_observation_mutation_active && self::ensure_lcp_observations_table(true)) {
            $result = $this->execute_lcp_observation_upsert($table, $prepared);
        }
        if (false === $result) {
            return false;
        }

        if (!$this->ultracache_reset_lcp_page_probe_evidence($table, $page_url_hash, $page_url, $now)) { return false; }

        if ('confirmed' === $status && false === $this->stale_competing_lcp_observations($table, $now, $page_url_hash, $page_url, $viewport, $selector_hash)) { return false; }

        if (!$this->lcp_observation_mutation_active) { $this->maybe_cleanup_lcp_observations_table(); }
        return true;
    }

    private function update_lcp_observation_selector_statuses($table, $now, array $selector_hashes)
    {
        global $wpdb;

        if (empty($selector_hashes)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Synchronizes only UltraCache-owned persistent LCP mappings after an explicit settings save.
            return $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET status = %s, updated_at = %d WHERE status = %s AND observation_source IN (%s, %s)',
                    $table,
                    'stale',
                    $now,
                    'confirmed',
                    'manual',
                    'browser'
                )
            );
        }

        $affected_rows = 0;

        // Automatic mappings cannot match configured manual-selector hashes. Stale all
        // confirmed automatic winners in one fixed prepared update when manual mode is active.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Synchronizes only UltraCache-owned persistent LCP mappings after an explicit settings save.
        $automatic_result = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, updated_at = %d WHERE status = %s AND observation_source = %s',
                $table,
                'stale',
                $now,
                'confirmed',
                'automatic'
            )
        );
        if (false === $automatic_result) {
            return false;
        }
        $affected_rows += (int) $automatic_result;

        // Manual and legacy-browser selector hashes are few and stable. Read their distinct
        // hashes with a fixed query, then stale only removed hashes through fixed updates.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads UltraCache-owned selector hashes during an explicit settings synchronization.
        $stored_selector_hashes = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT DISTINCT selector_hash FROM %i WHERE status = %s AND observation_source IN (%s, %s)',
                $table,
                'confirmed',
                'manual',
                'browser'
            )
        );
        if (!is_array($stored_selector_hashes) || self::has_lcp_observation_database_error()) {
            return false;
        }

        $configured_selector_hashes = array_fill_keys($selector_hashes, true);
        foreach ($stored_selector_hashes as $stored_selector_hash) {
            $stored_selector_hash = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $stored_selector_hash));
            if (64 !== strlen($stored_selector_hash) || isset($configured_selector_hashes[$stored_selector_hash])) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stales one removed UltraCache-owned manual selector mapping through a fixed prepared statement.
            $selector_result = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET status = %s, updated_at = %d WHERE status = %s AND selector_hash = %s AND observation_source IN (%s, %s)',
                    $table,
                    'stale',
                    $now,
                    'confirmed',
                    $stored_selector_hash,
                    'manual',
                    'browser'
                )
            );
            if (false === $selector_result) {
                return false;
            }
            $affected_rows += (int) $selector_result;
        }

        return $affected_rows;
    }

    /**
     * Mark confirmed mappings for selectors removed from the current settings
     * as stale without touching still-configured selectors.
     *
     * @param array<int,string> $selectors Current manual LCP selectors.
     * @return int|false Number of affected rows, or false on failure.
     */
    public function sync_lcp_observation_selectors(array $selectors)
    {
        if (!self::ensure_lcp_observations_table()) {
            return false;
        }

        $selector_hashes = array();
        foreach ($selectors as $selector) {
            $selector_hash = $this->get_lcp_observation_selector_hash($selector);
            if (64 === strlen($selector_hash)) {
                $selector_hashes[$selector_hash] = true;
            }
        }
        $selector_hashes = array_keys($selector_hashes);
        $table = self::get_lcp_observations_table_name();
        $now = time();

        $result = $this->update_lcp_observation_selector_statuses($table, $now, $selector_hashes);
        if (false === $result && self::ensure_lcp_observations_table(true)) {
            $result = $this->update_lcp_observation_selector_statuses($table, $now, $selector_hashes);
        }

        return false === $result ? false : (int) $result;
    }

    /**
     * Normalize server-side LCP diagnostics list arguments.
     *
     * @param array<string,mixed> $query Raw list arguments.
     * @return array<string,mixed>
     */
    private function normalize_lcp_observation_diagnostics_query(array $query)
    {
        $tab = sanitize_key((string) ($query['tab'] ?? 'attention'));
        if (!in_array($tab, array('attention', 'confirmed', 'pending', 'stale', 'all'), true)) {
            $tab = 'attention';
        }

        $source = sanitize_key((string) ($query['source'] ?? 'all'));
        if (!in_array($source, array('all', 'automatic', 'manual'), true)) {
            $source = 'all';
        }

        $viewport = sanitize_key((string) ($query['viewport'] ?? 'all'));
        if (!in_array($viewport, array('all', 'mobile', 'tablet', 'desktop'), true)) {
            $viewport = 'all';
        }

        $resource_type = sanitize_key((string) ($query['resourceType'] ?? $query['resource_type'] ?? 'all'));
        if (!in_array($resource_type, array('all', 'text', 'image', 'background', 'poster', 'video', 'unknown'), true)) {
            $resource_type = 'all';
        }

        $refresh_status = sanitize_key((string) ($query['refreshStatus'] ?? $query['refresh_status'] ?? 'all'));
        if (!in_array($refresh_status, array('all', 'pending', 'done', 'error', 'none'), true)) {
            $refresh_status = 'all';
        }

        $per_page = absint($query['perPage'] ?? $query['per_page'] ?? 20);
        if (!in_array($per_page, array(20, 50, 100), true)) {
            $per_page = 20;
        }

        $search = sanitize_text_field((string) ($query['search'] ?? ''));
        if ('*' === trim($search)) {
            $search = '';
        }

        $cursor = sanitize_text_field((string) ($query['cursor'] ?? ''));
        $cursor_values = $this->decode_lcp_observation_diagnostics_cursor($cursor);

        return array(
            'tab'           => $tab,
            'source'        => $source,
            'viewport'      => $viewport,
            'resourceType'  => $resource_type,
            'refreshStatus' => $refresh_status,
            'search'        => $search,
            'perPage'       => $per_page,
            'cursor'        => $cursor_values ? $cursor : '',
            'cursorValues'  => $cursor_values,
        );
    }

    /**
     * Decode a stable updated_at/id cursor used by the LCP diagnostics list.
     *
     * @param string $cursor Encoded cursor.
     * @return array<string,int>
     */
    private function decode_lcp_observation_diagnostics_cursor($cursor)
    {
        $cursor = trim((string) $cursor);
        if ('' === $cursor || strlen($cursor) > 180) {
            return array();
        }

        $padding = strlen($cursor) % 4;
        if ($padding) {
            $cursor .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (!is_string($decoded) || '' === $decoded) {
            return array();
        }

        $payload = json_decode($decoded, true);
        if (!is_array($payload)) {
            return array();
        }

        $updated_at = absint($payload['updatedAt'] ?? 0);
        $id = absint($payload['id'] ?? 0);
        if ($updated_at < 1 || $id < 1) {
            return array();
        }

        return array('updatedAt' => $updated_at, 'id' => $id);
    }

    /**
     * Encode an updated_at/id cursor for the next LCP diagnostics page.
     *
     * @param array<string,mixed> $row Last returned database row.
     * @return string
     */
    private function encode_lcp_observation_diagnostics_cursor(array $row)
    {
        $updated_at = absint($row['updated_at'] ?? 0);
        $id = absint($row['id'] ?? 0);
        if ($updated_at < 1 || $id < 1) {
            return '';
        }

        $encoded = base64_encode(wp_json_encode(array('updatedAt' => $updated_at, 'id' => $id)));
        return rtrim(strtr($encoded, '+/', '-_'), '=');
    }

    /** Only diagnostic reads use this boundary; failed reads are never empty data. */
    private function query_lcp_diagnostics($operation, $stage, $query, $output = OBJECT)
    {
        global $wpdb;
        $result = 'get_var' === $operation
            ? $wpdb->get_var($query)
            : $wpdb->{$operation}($query, $output);
        if ('' !== (string) $wpdb->last_error) {
            // Do not copy SQL or stored selector/URL values into diagnostics.
            throw new RuntimeException(sprintf(
                /* translators: %s: diagnostic collection stage. */
                __('Could not read LCP diagnostics (%s).', 'ultracache'), (string) $stage
            ));
        }
        return $result;
    }

    /** Return the validated cron-warm queue table when it exists. */
    private function get_lcp_diagnostics_queue_table()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb)) {
            return '';
        }

        $queue_table = function_exists('ultracache_validate_custom_table_name')
            ? ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_cron_warm_queue', 'cron_warm_queue')
            : $wpdb->prefix . 'ultracache_cron_warm_queue';
        if ('' === $queue_table) {
            return '';
        }

        $cache_key = 'ultracache_cron_warm_queue_table_exists_' . md5((string) $queue_table);
        $found = false;
        $cached = wp_cache_get($cache_key, 'ultracache', false, $found);
        if ($found && is_bool($cached)) {
            return $cached ? $queue_table : '';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Schema existence check for an UltraCache-owned custom table; cached below.
        $found_table = $this->query_lcp_diagnostics('get_var', 'queue_table', $wpdb->prepare('SHOW TABLES LIKE %s', $queue_table));
        $exists = (string) $found_table === (string) $queue_table;
        wp_cache_set($cache_key, $exists, 'ultracache', HOUR_IN_SECONDS);

        return $exists ? $queue_table : '';
    }

    /**
     * Normalize the fixed SQL gate values used by the LCP diagnostics queries.
     *
     * Query structure remains static at every database sink. Only allowlisted
     * values and escaped LIKE terms are bound through wpdb::prepare().
     *
     * @param array<string,mixed> $query       Normalized diagnostics query.
     * @param bool                $with_cursor Whether to apply the cursor boundary.
     * @return array<string,mixed>
     */
    private function get_lcp_observation_diagnostics_filter_state(array $query, $with_cursor)
    {
        global $wpdb;

        $tab = (string) $query['tab'];
        $tab_status = in_array($tab, array('confirmed', 'pending', 'stale'), true) ? $tab : '';
        $source = (string) $query['source'];
        $viewport = (string) $query['viewport'];
        $resource_type = (string) $query['resourceType'];
        $refresh_status = (string) $query['refreshStatus'];
        $refresh_match = in_array($refresh_status, array('pending', 'done', 'error'), true) ? $refresh_status : '';
        $search = (string) $query['search'];
        $like = '' === $search ? '' : '%' . $wpdb->esc_like($search) . '%';
        $cursor_values = $with_cursor && !empty($query['cursorValues'])
            ? (array) $query['cursorValues']
            : array();
        $cursor_updated_at = absint($cursor_values['updatedAt'] ?? 0);
        $cursor_id = absint($cursor_values['id'] ?? 0);
        $cursor_enabled = $cursor_updated_at > 0 && $cursor_id > 0;

        return array(
            'tabAll'                  => 'all' === $tab ? 1 : 0,
            'tabAttention'            => 'attention' === $tab ? 1 : 0,
            'tabStatus'               => $tab_status,
            'sourceAll'               => 'all' === $source ? 1 : 0,
            'source'                  => $source,
            'viewportAll'             => 'all' === $viewport ? 1 : 0,
            'viewport'                => $viewport,
            'resourceTypeAll'         => 'all' === $resource_type ? 1 : 0,
            'resourceType'            => $resource_type,
            'refreshAll'              => 'all' === $refresh_status ? 1 : 0,
            'refreshNone'             => 'none' === $refresh_status ? 1 : 0,
            'refreshMatch'            => $refresh_match,
            'refreshWithoutQueue'     => in_array($refresh_status, array('all', 'none'), true) ? 1 : 0,
            'searchEmpty'             => '' === $search ? 1 : 0,
            'searchLike'              => $like,
            'cursorDisabled'          => $cursor_enabled ? 0 : 1,
            'cursorUpdatedAt'         => $cursor_updated_at,
            'cursorId'                => $cursor_id,
        );
    }


    /**
     * Normalize the compact URL-grouped LCP diagnostics query.
     *
     * @param array<string,mixed> $query Raw query.
     * @return array<string,mixed>
     */
    private function normalize_lcp_observation_url_list_query(array $query)
    {
        $search = sanitize_text_field((string) ($query['search'] ?? ''));
        if ('*' === trim($search)) {
            $search = '';
        }

        $cursor = sanitize_text_field((string) ($query['cursor'] ?? ''));
        $cursor_values = $this->decode_lcp_observation_url_cursor($cursor);

        return array(
            'search'         => $search,
            'cursor'         => $cursor_values ? $cursor : '',
            'cursorValues'   => $cursor_values,
            'includeSummary' => !array_key_exists('includeSummary', $query) || !empty($query['includeSummary']),
            'perPage'        => 10,
        );
    }

    /**
     * Decode a compact URL-list cursor.
     *
     * @param string $cursor Encoded cursor.
     * @return array<string,mixed>
     */
    private function decode_lcp_observation_url_cursor($cursor)
    {
        $cursor = trim((string) $cursor);
        if ('' === $cursor || strlen($cursor) > 180) {
            return array();
        }

        $padding = strlen($cursor) % 4;
        if ($padding) {
            $cursor .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (!is_string($decoded) || '' === $decoded) {
            return array();
        }

        $payload = json_decode($decoded, true);
        if (!is_array($payload)) {
            return array();
        }

        $updated_at = absint($payload['updatedAt'] ?? 0);
        $page_hash = strtolower(trim((string) ($payload['pageHash'] ?? '')));
        if ($updated_at < 1 || !preg_match('/^[a-f0-9]{64}$/', $page_hash)) {
            return array();
        }

        return array(
            'updatedAt' => $updated_at,
            'pageHash'  => $page_hash,
        );
    }

    /**
     * Encode a compact URL-list cursor.
     *
     * @param array<string,mixed> $row Last URL-group row.
     * @return string
     */
    private function encode_lcp_observation_url_cursor(array $row)
    {
        $updated_at = absint($row['updated_at'] ?? 0);
        $page_hash = strtolower(trim((string) ($row['page_url_hash'] ?? '')));
        if ($updated_at < 1 || !preg_match('/^[a-f0-9]{64}$/', $page_hash)) {
            return '';
        }

        $encoded = base64_encode(wp_json_encode(array(
            'updatedAt' => $updated_at,
            'pageHash'  => $page_hash,
        )));
        return rtrim(strtr($encoded, '+/', '-_'), '=');
    }

    /**
     * Return the lightweight LCP diagnostics summary.
     *
     * @param string $table       LCP observations table.
     * @param string $queue_table Warm queue table, when available.
     * @return array<string,mixed>
     */
    private function get_lcp_observation_compact_summary($table, $queue_table)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One aggregate over the UltraCache-owned diagnostics table, loaded only after the accordion opens.
        $summary_row = $this->query_lcp_diagnostics('get_row', 'observation_summary',
            $wpdb->prepare(
                "SELECT
                    COUNT(DISTINCT CASE WHEN status = %s THEN page_url_hash ELSE NULL END) AS learned_pages,
                    SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS confirmed_mappings,
                    SUM(CASE WHEN status = %s AND learning_state = %s THEN 1 ELSE 0 END) AS learning_mappings,
                    SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS stale_mappings,
                    MAX(last_seen) AS last_observation_at
                FROM %i",
                'confirmed',
                'confirmed',
                'confirmed',
                'learning',
                'stale',
                $table
            ),
            ARRAY_A
        );
        $summary_row = is_array($summary_row) ? $summary_row : array();

        $pending_refreshes = 0;
        $failed_refreshes = 0;
        if ('' !== $queue_table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One aggregate over UltraCache-owned LCP refresh jobs.
            $queue_summary = $this->query_lcp_diagnostics('get_row', 'refresh_summary',
                $wpdb->prepare(
                    'SELECT SUM(CASE WHEN status IN (%s, %s) THEN 1 ELSE 0 END) AS pending_refreshes, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS failed_refreshes FROM %i WHERE job_type = %s',
                    'pending',
                    'processing',
                    'error',
                    $queue_table,
                    'lcp_refresh'
                ),
                ARRAY_A
            );
            $queue_summary = is_array($queue_summary) ? $queue_summary : array();
            $pending_refreshes = absint($queue_summary['pending_refreshes'] ?? 0);
            $failed_refreshes = absint($queue_summary['failed_refreshes'] ?? 0);
        }

        $last_successful_refresh = get_option('ultracache_lcp_last_refresh', array());
        $last_successful_refresh = is_array($last_successful_refresh) ? $last_successful_refresh : array();

        return array(
            'learnedPages'          => absint($summary_row['learned_pages'] ?? 0),
            'confirmedMappings'     => absint($summary_row['confirmed_mappings'] ?? 0),
            'learningMappings'      => absint($summary_row['learning_mappings'] ?? 0),
            'pendingRefreshes'      => max(0, $pending_refreshes),
            'failedRefreshes'       => max(0, $failed_refreshes),
            'staleMappings'         => absint($summary_row['stale_mappings'] ?? 0),
            'lastObservationAt'     => absint($summary_row['last_observation_at'] ?? 0),
            'lastSuccessfulRefresh' => array(
                'url'       => esc_url_raw((string) ($last_successful_refresh['url'] ?? '')),
                'timestamp' => absint($last_successful_refresh['timestamp'] ?? 0),
                'message'   => sanitize_text_field((string) ($last_successful_refresh['message'] ?? '')),
            ),
        );
    }

    /**
     * Return ten compact URL groups without loading mapping details.
     *
     * @param array<string,mixed> $query Query.
     * @return array<string,mixed>
     */
    public function get_lcp_observation_diagnostics_list_snapshot($query = array())
    {
        global $wpdb;

        $query = $this->normalize_lcp_observation_url_list_query(is_array($query) ? $query : array());
        $fallback = array(
            'available' => false,
            'message'   => __('The LCP observations table is not available.', 'ultracache'),
            'summary'   => array(
                'learnedPages'          => 0,
                'confirmedMappings'     => 0,
                'learningMappings'      => 0,
                'pendingRefreshes'      => 0,
                'failedRefreshes'       => 0,
                'staleMappings'         => 0,
                'lastObservationAt'     => 0,
                'lastSuccessfulRefresh' => array(),
            ),
            'urls'       => array(),
            'query'      => array(
                'search'         => (string) $query['search'],
                'cursor'         => (string) $query['cursor'],
                'includeSummary' => !empty($query['includeSummary']),
            ),
            'pagination' => array(
                'perPage'    => 10,
                'returned'   => 0,
                'hasMore'    => false,
                'nextCursor' => '',
            ),
        );

        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return $fallback;
        }

        $table = self::get_lcp_observations_table_name();
        if ('' === $table) {
            return $fallback;
        }

        $queue_table = $this->get_lcp_diagnostics_queue_table();
        $summary = !empty($query['includeSummary'])
            ? $this->get_lcp_observation_compact_summary($table, $queue_table)
            : null;
        $search = (string) $query['search'];
        $search_empty = '' === $search ? 1 : 0;
        $search_like = '' === $search ? '' : '%' . $wpdb->esc_like($search) . '%';
        $cursor_values = (array) ($query['cursorValues'] ?? array());
        $cursor_updated_at = absint($cursor_values['updatedAt'] ?? 0);
        $cursor_page_hash = strtolower((string) ($cursor_values['pageHash'] ?? ''));
        $cursor_disabled = ($cursor_updated_at > 0 && preg_match('/^[a-f0-9]{64}$/', $cursor_page_hash)) ? 0 : 1;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Returns at most eleven compact URL groups for cursor pagination.
        $rows = $this->query_lcp_diagnostics('get_results', 'url_groups',
            $wpdb->prepare(
                "SELECT
                    page_url_hash,
                    MAX(page_url) AS page_url,
                    MAX(updated_at) AS updated_at,
                    MAX(last_seen) AS last_seen,
                    COUNT(*) AS mapping_count,
                    SUM(CASE WHEN status = 'confirmed' AND learning_state = 'locked' THEN 1 ELSE 0 END) AS locked_count,
                    SUM(CASE WHEN status = 'confirmed' AND learning_state = 'learning' THEN 1 ELSE 0 END) AS learning_count,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                    SUM(CASE WHEN status = 'stale' THEN 1 ELSE 0 END) AS stale_count
                FROM %i
                WHERE (%d = 1 OR page_url LIKE %s)
                GROUP BY page_url_hash
                HAVING (%d = 1 OR updated_at < %d OR (updated_at = %d AND page_url_hash < %s))
                ORDER BY updated_at DESC, page_url_hash DESC
                LIMIT %d",
                $table,
                $search_empty,
                $search_like,
                $cursor_disabled,
                $cursor_updated_at,
                $cursor_updated_at,
                $cursor_page_hash,
                11
            ),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : array();

        $has_more = count($rows) > 10;
        if ($has_more) {
            array_pop($rows);
        }

        $viewport_rows = array();
        $hashes = array_values(array_filter(array_map(
            static function ($row) {
                $hash = strtolower(trim((string) ($row['page_url_hash'] ?? '')));
                return preg_match('/^[a-f0-9]{64}$/', $hash) ? $hash : '';
            },
            $rows
        )));
        if ($hashes) {
            $hashes = array_slice($hashes, 0, 10);
            $hashes = array_pad($hashes, 10, str_repeat('0', 64));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Loads compact states only for the ten visible URL groups.
            $viewport_rows = $this->query_lcp_diagnostics('get_results', 'viewport_states',
                $wpdb->prepare(
                    "SELECT page_url_hash, viewport, status, learning_state, confirmation_count
                    FROM %i
                    WHERE page_url_hash IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                    ORDER BY page_url_hash ASC, FIELD(viewport, 'mobile', 'tablet', 'desktop') ASC, id ASC",
                    $table,
                    $hashes[0],
                    $hashes[1],
                    $hashes[2],
                    $hashes[3],
                    $hashes[4],
                    $hashes[5],
                    $hashes[6],
                    $hashes[7],
                    $hashes[8],
                    $hashes[9]
                ),
                ARRAY_A
            );
            $viewport_rows = is_array($viewport_rows) ? $viewport_rows : array();
        }

        $viewport_states = array();
        foreach ($viewport_rows as $viewport_row) {
            $hash = strtolower(trim((string) ($viewport_row['page_url_hash'] ?? '')));
            $viewport = sanitize_key((string) ($viewport_row['viewport'] ?? ''));
            if (!preg_match('/^[a-f0-9]{64}$/', $hash) || !in_array($viewport, array('mobile', 'tablet', 'desktop'), true)) {
                continue;
            }

            $status = sanitize_key((string) ($viewport_row['status'] ?? ''));
            $learning_state = sanitize_key((string) ($viewport_row['learning_state'] ?? 'locked'));
            $state = 'attention';
            if ('stale' === $status) {
                $state = 'stale';
            } elseif ('confirmed' === $status && 'locked' === $learning_state) {
                $state = 'locked';
            } elseif ('confirmed' === $status && 'learning' === $learning_state) {
                $state = 'learning';
            } elseif ('pending' === $status) {
                $state = 'learning';
            }

            if (!isset($viewport_states[$hash][$viewport]) || in_array($state, array('stale', 'learning'), true)) {
                $viewport_states[$hash][$viewport] = array(
                    'state'         => $state,
                    'confirmations' => absint($viewport_row['confirmation_count'] ?? 0),
                );
            }
        }

        $urls = array();
        foreach ($rows as $row) {
            $page_hash = strtolower(trim((string) ($row['page_url_hash'] ?? '')));
            if (!preg_match('/^[a-f0-9]{64}$/', $page_hash)) {
                continue;
            }

            $mapping_count = max(0, absint($row['mapping_count'] ?? 0));
            $locked_count = max(0, absint($row['locked_count'] ?? 0));
            $learning_count = max(0, absint($row['learning_count'] ?? 0));
            $pending_count = max(0, absint($row['pending_count'] ?? 0));
            $stale_count = max(0, absint($row['stale_count'] ?? 0));
            $overall_state = 'attention';
            if ($stale_count > 0) {
                $overall_state = 'stale';
            } elseif ($learning_count > 0 || $pending_count > 0) {
                $overall_state = 'learning';
            } elseif ($mapping_count > 0 && $locked_count === $mapping_count) {
                $overall_state = 'locked';
            }

            $urls[] = array(
                'pageHash'     => $page_hash,
                'pageUrl'      => esc_url_raw((string) ($row['page_url'] ?? '')),
                'state'        => $overall_state,
                'mappingCount' => $mapping_count,
                'lastSeen'     => absint($row['last_seen'] ?? 0),
                'updatedAt'    => absint($row['updated_at'] ?? 0),
                'viewports'    => isset($viewport_states[$page_hash]) ? $viewport_states[$page_hash] : array(),
            );
        }

        $next_cursor = $has_more && !empty($rows)
            ? $this->encode_lcp_observation_url_cursor($rows[count($rows) - 1])
            : '';

        return array(
            'available' => true,
            'message'   => empty($urls)
                ? __('No LCP-discovered URLs match the current search.', 'ultracache')
                : __('Only the visible URL list is loaded. Mapping details are requested after you select a URL.', 'ultracache'),
            'summary'   => $summary,
            'urls'      => $urls,
            'query'     => array(
                'search'         => (string) $query['search'],
                'cursor'         => (string) $query['cursor'],
                'includeSummary' => !empty($query['includeSummary']),
            ),
            'pagination' => array(
                'perPage'    => 10,
                'returned'   => count($urls),
                'hasMore'    => $has_more,
                'nextCursor' => $next_cursor,
            ),
        );
    }

    /**
     * Return complete mapping details for one URL hash.
     *
     * @param string $page_hash SHA-256 page URL hash.
     * @return array<string,mixed>
     */
    public function get_lcp_observation_diagnostics_detail_snapshot($page_hash)
    {
        global $wpdb;

        $page_hash = strtolower(trim((string) $page_hash));
        $fallback = array(
            'available' => false,
            'message'   => __('The selected LCP URL is unavailable.', 'ultracache'),
            'pageHash'  => '',
            'pageUrl'   => '',
            'mappings'  => array(),
        );
        if (!preg_match('/^[a-f0-9]{64}$/', $page_hash)) {
            return $fallback;
        }
        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return $fallback;
        }

        $table = self::get_lcp_observations_table_name();
        if ('' === $table) {
            return $fallback;
        }
        $queue_table = $this->get_lcp_diagnostics_queue_table();

        if ('' !== $queue_table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Loads details only for one administrator-selected page hash.
            $rows = $this->query_lcp_diagnostics('get_results', 'mapping_details',
                $wpdb->prepare(
                    "SELECT
                        o.id,
                        o.page_url,
                        o.selector_hash,
                        o.selector,
                        o.viewport,
                        o.element_tag,
                        o.resource_type,
                        o.resource_url,
                        o.request_credentials_mode,
                        o.observation_source,
                        o.observation_count,
                        o.status,
                        o.learning_state,
                        o.confirmation_count,
                        o.candidate_window,
                        o.locked_at,
                        o.last_refresh_at,
                        o.first_seen,
                        o.last_seen,
                        o.confirmed_at,
                        o.updated_at,
                        COALESCE(q.status, '') AS warm_refresh_status,
                        COALESCE(q.result_message, '') AS warm_refresh_message,
                        COALESCE(q.updated_at, 0) AS warm_refresh_updated_at,
                        COALESCE(q.processed_at, 0) AS warm_refresh_processed_at
                    FROM %i AS o
                    LEFT JOIN %i AS q
                        ON q.job_type = %s
                        AND q.url_hash = SHA1(o.page_url)
                    WHERE o.page_url_hash = %s
                    ORDER BY FIELD(o.viewport, 'mobile', 'tablet', 'desktop') ASC, o.id ASC",
                    $table,
                    $queue_table,
                    'lcp_refresh',
                    $page_hash
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Loads details only for one administrator-selected page hash.
            $rows = $this->query_lcp_diagnostics('get_results', 'mapping_details',
                $wpdb->prepare(
                    "SELECT
                        id,
                        page_url,
                        selector_hash,
                        selector,
                        viewport,
                        element_tag,
                        resource_type,
                        resource_url,
                        request_credentials_mode,
                        observation_source,
                        observation_count,
                        status,
                        learning_state,
                        confirmation_count,
                        candidate_window,
                        locked_at,
                        last_refresh_at,
                        first_seen,
                        last_seen,
                        confirmed_at,
                        updated_at,
                        '' AS warm_refresh_status,
                        '' AS warm_refresh_message,
                        0 AS warm_refresh_updated_at,
                        0 AS warm_refresh_processed_at
                    FROM %i
                    WHERE page_url_hash = %s
                    ORDER BY FIELD(viewport, 'mobile', 'tablet', 'desktop') ASC, id ASC",
                    $table,
                    $page_hash
                ),
                ARRAY_A
            );
        }
        $rows = is_array($rows) ? $rows : array();
        $manual_selector = $this->get_lcp_page_manual_selector_by_hash($page_hash);
        // Diagnostics expose the stored state, including stale/unselected history.
        // Reading details must not reconfirm mappings or depend on current cache admission.
        if (!$rows) {
            return $fallback;
        }

        $last_successful_refresh = get_option('ultracache_lcp_last_refresh', array());
        $last_successful_refresh = is_array($last_successful_refresh) ? $last_successful_refresh : array();
        $page_url = esc_url_raw((string) ($rows[0]['page_url'] ?? ''));
        $mappings = array();

        foreach ($rows as $row) {
            $queue_status = sanitize_key((string) ($row['warm_refresh_status'] ?? ''));
            $queue_message = sanitize_text_field((string) ($row['warm_refresh_message'] ?? ''));
            $queue_updated_at = absint($row['warm_refresh_updated_at'] ?? 0);
            $queue_processed_at = absint($row['warm_refresh_processed_at'] ?? 0);
            if (
                '' === $queue_status
                && '' !== $page_url
                && $page_url === esc_url_raw((string) ($last_successful_refresh['url'] ?? ''))
                && absint($last_successful_refresh['timestamp'] ?? 0) > 0
            ) {
                $queue_status = 'done';
                $queue_message = sanitize_text_field((string) ($last_successful_refresh['message'] ?? ''));
                $queue_updated_at = absint($last_successful_refresh['timestamp'] ?? 0);
                $queue_processed_at = absint($last_successful_refresh['timestamp'] ?? 0);
            }

            $candidate_window = json_decode((string) ($row['candidate_window'] ?? '[]'), true);
            $candidate_window = is_array($candidate_window) ? array_slice($candidate_window, -3) : array();
            $candidate_fingerprints = array();
            foreach ($candidate_window as $candidate) {
                if (!is_array($candidate)) {
                    continue;
                }
                $fingerprint = sanitize_text_field((string) ($candidate['fingerprint'] ?? ''));
                if ('' !== $fingerprint) {
                    $candidate_fingerprints[] = $fingerprint;
                }
            }

            $mappings[] = array(
                'id'                   => absint($row['id'] ?? 0),
                'selectorHash'         => sanitize_text_field((string) ($row['selector_hash'] ?? '')),
                'selector'             => (string) ($row['selector'] ?? ''),
                'viewport'             => sanitize_key((string) ($row['viewport'] ?? '')),
                'elementTag'           => sanitize_key((string) ($row['element_tag'] ?? '')),
                'resourceType'         => sanitize_key((string) ($row['resource_type'] ?? 'unknown')),
                'resourceUrl'             => esc_url_raw((string) ($row['resource_url'] ?? '')),
                'requestCredentialsMode' => $this->normalize_lcp_request_credentials_mode($row['request_credentials_mode'] ?? 'unknown'),
                'observationSource'       => sanitize_key((string) ($row['observation_source'] ?? 'browser')),
                'observationCount'     => absint($row['observation_count'] ?? 0),
                'status'               => sanitize_key((string) ($row['status'] ?? '')),
                'learningState'        => sanitize_key((string) ($row['learning_state'] ?? 'locked')),
                'confirmationCount'    => absint($row['confirmation_count'] ?? 0),
                'candidateFingerprints'=> $candidate_fingerprints,
                'lockedAt'             => absint($row['locked_at'] ?? 0),
                'lastRefreshAt'        => absint($row['last_refresh_at'] ?? 0),
                'firstSeen'            => absint($row['first_seen'] ?? 0),
                'lastSeen'             => absint($row['last_seen'] ?? 0),
                'confirmedAt'          => absint($row['confirmed_at'] ?? 0),
                'updatedAt'            => absint($row['updated_at'] ?? 0),
                'warmRefreshStatus'    => '' === $queue_status ? 'none' : $queue_status,
                'warmRefreshMessage'   => $queue_message,
                'warmRefreshUpdatedAt' => $queue_updated_at,
                'warmRefreshDoneAt'    => $queue_processed_at,
            );
        }

        return array(
            'available' => true,
            'message'   => __('Full mapping details were loaded only for the selected URL.', 'ultracache'),
            'pageHash'       => $page_hash,
            'pageUrl'        => $page_url,
            'manualSelector' => $manual_selector,
            'mappings'       => $mappings,
        );
    }

    /**
     * Build a paginated dashboard snapshot for browser-observed LCP mappings.
     *
     * @param array<string,mixed>|int $query Query filters, or a legacy numeric row limit.
     * @return array<string,mixed>
     */
    public function get_lcp_observation_diagnostics_snapshot($query = array())
    {
        global $wpdb;

        if (is_numeric($query)) {
            $query = array('perPage' => absint($query), 'tab' => 'all');
        }
        $query = is_array($query) ? $query : array();
        $query = $this->normalize_lcp_observation_diagnostics_query($query);

        $fallback = array(
            'available' => false,
            'message'   => __('The LCP observations table is not available.', 'ultracache'),
            'summary'   => array(
                'learnedPages'          => 0,
                'allMappings'           => 0,
                'attentionMappings'     => 0,
                'confirmedMappings'     => 0,
                'pendingObservations'   => 0,
                'pendingRefreshes'      => 0,
                'failedRefreshes'       => 0,
                'staleMappings'         => 0,
                'lastObservationAt'     => 0,
                'lastSuccessfulRefresh' => array(),
            ),
            'records'    => array(),
            'query'      => $query,
            'pagination' => array(
                'perPage'       => (int) $query['perPage'],
                'returned'      => 0,
                'totalFiltered' => 0,
                'hasMore'       => false,
                'nextCursor'    => '',
            ),
        );

        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return $fallback;
        }

        $table = self::get_lcp_observations_table_name();
        if ('' === $table) {
            return $fallback;
        }
        $queue_table = $this->get_lcp_diagnostics_queue_table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only aggregate over the UltraCache-owned LCP diagnostics table.
        $summary_row = $this->query_lcp_diagnostics('get_row', 'mapping_summary',
            $wpdb->prepare(
                "SELECT
                    COUNT(DISTINCT CASE WHEN status = %s THEN page_url_hash ELSE NULL END) AS learned_pages,
                    SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS confirmed_mappings,
                    SUM(CASE WHEN status = %s AND learning_state = %s THEN 1 ELSE 0 END) AS learning_mappings,
                    SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS pending_observations,
                    SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS stale_mappings,
                    MAX(last_seen) AS last_observation_at
                FROM %i",
                'confirmed',
                'confirmed',
                'confirmed',
                'learning',
                'pending',
                'stale',
                $table
            ),
            ARRAY_A
        );
        $summary_row = is_array($summary_row) ? $summary_row : array();

        $pending_refreshes = 0;
        $failed_refreshes = 0;
        if ('' !== $queue_table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only aggregate over UltraCache LCP refresh jobs.
            $queue_summary = $this->query_lcp_diagnostics('get_row', 'refresh_summary',
                $wpdb->prepare(
                    'SELECT SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS pending_refreshes, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS failed_refreshes FROM %i WHERE job_type = %s',
                    'pending',
                    'error',
                    $queue_table,
                    'lcp_refresh'
                ),
                ARRAY_A
            );
            $queue_summary = is_array($queue_summary) ? $queue_summary : array();
            $pending_refreshes = absint($queue_summary['pending_refreshes'] ?? 0);
            $failed_refreshes = absint($queue_summary['failed_refreshes'] ?? 0);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact Attention-tab count without loading matching rows.
            $attention_mappings = (int) $this->query_lcp_diagnostics('get_var', 'attention_count',
                $wpdb->prepare(
                    "SELECT COUNT(*)
                    FROM %i AS o
                    LEFT JOIN %i AS q
                        ON q.job_type = %s
                        AND q.url_hash = SHA1(o.page_url)
                    WHERE o.status IN ('pending', 'stale')
                        OR q.status IN ('pending', 'error')",
                    $table,
                    $queue_table,
                    'lcp_refresh'
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact Attention-tab count without loading matching rows.
            $attention_mappings = (int) $this->query_lcp_diagnostics('get_var', 'attention_count',
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM %i WHERE status IN ('pending', 'stale')",
                    $table
                )
            );
        }

        $count_filter = $this->get_lcp_observation_diagnostics_filter_state($query, false);
        $row_filter = $this->get_lcp_observation_diagnostics_filter_state($query, true);
        $row_limit = (int) $query['perPage'] + 1;

        if ('' !== $queue_table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server-side filtered count avoids loading all mappings in the browser.
            $total_filtered = (int) $this->query_lcp_diagnostics('get_var', 'filtered_count',
                $wpdb->prepare(
                    "SELECT COUNT(*)
                    FROM %i AS o
                    LEFT JOIN %i AS q
                        ON q.job_type = %s
                        AND q.url_hash = SHA1(o.page_url)
                    WHERE (
                            %d = 1
                            OR (%d = 1 AND (o.status IN ('pending', 'stale') OR q.status IN ('pending', 'error')))
                            OR (%s <> '' AND o.status = %s)
                        )
                        AND (%d = 1 OR o.observation_source = %s)
                        AND (%d = 1 OR o.viewport = %s)
                        AND (%d = 1 OR o.resource_type = %s)
                        AND (
                            %d = 1
                            OR (%d = 1 AND q.id IS NULL)
                            OR (%s <> '' AND q.status = %s)
                        )
                        AND (%d = 1 OR o.page_url LIKE %s OR o.selector LIKE %s OR o.resource_url LIKE %s)
                        AND (%d = 1 OR o.updated_at < %d OR (o.updated_at = %d AND o.id < %d))",
                    $table,
                    $queue_table,
                    'lcp_refresh',
                    $count_filter['tabAll'],
                    $count_filter['tabAttention'],
                    $count_filter['tabStatus'],
                    $count_filter['tabStatus'],
                    $count_filter['sourceAll'],
                    $count_filter['source'],
                    $count_filter['viewportAll'],
                    $count_filter['viewport'],
                    $count_filter['resourceTypeAll'],
                    $count_filter['resourceType'],
                    $count_filter['refreshAll'],
                    $count_filter['refreshNone'],
                    $count_filter['refreshMatch'],
                    $count_filter['refreshMatch'],
                    $count_filter['searchEmpty'],
                    $count_filter['searchLike'],
                    $count_filter['searchLike'],
                    $count_filter['searchLike'],
                    $count_filter['cursorDisabled'],
                    $count_filter['cursorUpdatedAt'],
                    $count_filter['cursorUpdatedAt'],
                    $count_filter['cursorId']
                )
            );

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server-side cursor pagination returns only the requested LCP diagnostics page.
            $rows = $this->query_lcp_diagnostics('get_results', 'mapping_rows',
                $wpdb->prepare(
                    "SELECT
                        o.id,
                        o.page_url,
                        o.selector_hash,
                        o.selector,
                        o.viewport,
                        o.element_tag,
                        o.resource_type,
                        o.resource_url,
                        o.request_credentials_mode,
                        o.observation_source,
                        o.observation_count,
                        o.status,
                        o.learning_state,
                        o.confirmation_count,
                        o.locked_at,
                        o.first_seen,
                        o.last_seen,
                        o.confirmed_at,
                        o.updated_at,
                        COALESCE(q.status, '') AS warm_refresh_status,
                        COALESCE(q.result_message, '') AS warm_refresh_message,
                        COALESCE(q.updated_at, 0) AS warm_refresh_updated_at,
                        COALESCE(q.processed_at, 0) AS warm_refresh_processed_at
                    FROM %i AS o
                    LEFT JOIN %i AS q
                        ON q.job_type = %s
                        AND q.url_hash = SHA1(o.page_url)
                    WHERE (
                            %d = 1
                            OR (%d = 1 AND (o.status IN ('pending', 'stale') OR q.status IN ('pending', 'error')))
                            OR (%s <> '' AND o.status = %s)
                        )
                        AND (%d = 1 OR o.observation_source = %s)
                        AND (%d = 1 OR o.viewport = %s)
                        AND (%d = 1 OR o.resource_type = %s)
                        AND (
                            %d = 1
                            OR (%d = 1 AND q.id IS NULL)
                            OR (%s <> '' AND q.status = %s)
                        )
                        AND (%d = 1 OR o.page_url LIKE %s OR o.selector LIKE %s OR o.resource_url LIKE %s)
                        AND (%d = 1 OR o.updated_at < %d OR (o.updated_at = %d AND o.id < %d))
                    ORDER BY o.updated_at DESC, o.id DESC
                    LIMIT %d",
                    $table,
                    $queue_table,
                    'lcp_refresh',
                    $row_filter['tabAll'],
                    $row_filter['tabAttention'],
                    $row_filter['tabStatus'],
                    $row_filter['tabStatus'],
                    $row_filter['sourceAll'],
                    $row_filter['source'],
                    $row_filter['viewportAll'],
                    $row_filter['viewport'],
                    $row_filter['resourceTypeAll'],
                    $row_filter['resourceType'],
                    $row_filter['refreshAll'],
                    $row_filter['refreshNone'],
                    $row_filter['refreshMatch'],
                    $row_filter['refreshMatch'],
                    $row_filter['searchEmpty'],
                    $row_filter['searchLike'],
                    $row_filter['searchLike'],
                    $row_filter['searchLike'],
                    $row_filter['cursorDisabled'],
                    $row_filter['cursorUpdatedAt'],
                    $row_filter['cursorUpdatedAt'],
                    $row_filter['cursorId'],
                    $row_limit
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server-side filtered count avoids loading all mappings in the browser.
            $total_filtered = (int) $this->query_lcp_diagnostics('get_var', 'filtered_count',
                $wpdb->prepare(
                    "SELECT COUNT(*)
                    FROM %i AS o
                    WHERE (
                            %d = 1
                            OR (%d = 1 AND o.status IN ('pending', 'stale'))
                            OR (%s <> '' AND o.status = %s)
                        )
                        AND (%d = 1 OR o.observation_source = %s)
                        AND (%d = 1 OR o.viewport = %s)
                        AND (%d = 1 OR o.resource_type = %s)
                        AND %d = 1
                        AND (%d = 1 OR o.page_url LIKE %s OR o.selector LIKE %s OR o.resource_url LIKE %s)
                        AND (%d = 1 OR o.updated_at < %d OR (o.updated_at = %d AND o.id < %d))",
                    $table,
                    $count_filter['tabAll'],
                    $count_filter['tabAttention'],
                    $count_filter['tabStatus'],
                    $count_filter['tabStatus'],
                    $count_filter['sourceAll'],
                    $count_filter['source'],
                    $count_filter['viewportAll'],
                    $count_filter['viewport'],
                    $count_filter['resourceTypeAll'],
                    $count_filter['resourceType'],
                    $count_filter['refreshWithoutQueue'],
                    $count_filter['searchEmpty'],
                    $count_filter['searchLike'],
                    $count_filter['searchLike'],
                    $count_filter['searchLike'],
                    $count_filter['cursorDisabled'],
                    $count_filter['cursorUpdatedAt'],
                    $count_filter['cursorUpdatedAt'],
                    $count_filter['cursorId']
                )
            );

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server-side cursor pagination returns only the requested LCP diagnostics page.
            $rows = $this->query_lcp_diagnostics('get_results', 'mapping_rows',
                $wpdb->prepare(
                    "SELECT
                        o.id,
                        o.page_url,
                        o.selector_hash,
                        o.selector,
                        o.viewport,
                        o.element_tag,
                        o.resource_type,
                        o.resource_url,
                        o.request_credentials_mode,
                        o.observation_source,
                        o.observation_count,
                        o.status,
                        o.learning_state,
                        o.confirmation_count,
                        o.locked_at,
                        o.first_seen,
                        o.last_seen,
                        o.confirmed_at,
                        o.updated_at,
                        '' AS warm_refresh_status,
                        '' AS warm_refresh_message,
                        0 AS warm_refresh_updated_at,
                        0 AS warm_refresh_processed_at
                    FROM %i AS o
                    WHERE (
                            %d = 1
                            OR (%d = 1 AND o.status IN ('pending', 'stale'))
                            OR (%s <> '' AND o.status = %s)
                        )
                        AND (%d = 1 OR o.observation_source = %s)
                        AND (%d = 1 OR o.viewport = %s)
                        AND (%d = 1 OR o.resource_type = %s)
                        AND %d = 1
                        AND (%d = 1 OR o.page_url LIKE %s OR o.selector LIKE %s OR o.resource_url LIKE %s)
                        AND (%d = 1 OR o.updated_at < %d OR (o.updated_at = %d AND o.id < %d))
                    ORDER BY o.updated_at DESC, o.id DESC
                    LIMIT %d",
                    $table,
                    $row_filter['tabAll'],
                    $row_filter['tabAttention'],
                    $row_filter['tabStatus'],
                    $row_filter['tabStatus'],
                    $row_filter['sourceAll'],
                    $row_filter['source'],
                    $row_filter['viewportAll'],
                    $row_filter['viewport'],
                    $row_filter['resourceTypeAll'],
                    $row_filter['resourceType'],
                    $row_filter['refreshWithoutQueue'],
                    $row_filter['searchEmpty'],
                    $row_filter['searchLike'],
                    $row_filter['searchLike'],
                    $row_filter['searchLike'],
                    $row_filter['cursorDisabled'],
                    $row_filter['cursorUpdatedAt'],
                    $row_filter['cursorUpdatedAt'],
                    $row_filter['cursorId'],
                    $row_limit
                ),
                ARRAY_A
            );
        }

        $rows = is_array($rows) ? $rows : array();
        $has_more = count($rows) > (int) $query['perPage'];
        if ($has_more) {
            array_pop($rows);
        }
        $next_cursor = $has_more && !empty($rows)
            ? $this->encode_lcp_observation_diagnostics_cursor($rows[count($rows) - 1])
            : '';

        $last_successful_refresh = get_option('ultracache_lcp_last_refresh', array());
        $last_successful_refresh = is_array($last_successful_refresh) ? $last_successful_refresh : array();
        $records = array();
        foreach ($rows as $row) {
            $page_url = esc_url_raw((string) ($row['page_url'] ?? ''));
            $queue = array(
                'status'         => sanitize_key((string) ($row['warm_refresh_status'] ?? '')),
                'result_message' => (string) ($row['warm_refresh_message'] ?? ''),
                'updated_at'     => absint($row['warm_refresh_updated_at'] ?? 0),
                'processed_at'   => absint($row['warm_refresh_processed_at'] ?? 0),
            );
            if (
                '' === $queue['status']
                && '' !== $page_url
                && $page_url === esc_url_raw((string) ($last_successful_refresh['url'] ?? ''))
                && absint($last_successful_refresh['timestamp'] ?? 0) > 0
            ) {
                $queue = array(
                    'status'         => 'done',
                    'result_message' => (string) ($last_successful_refresh['message'] ?? ''),
                    'updated_at'     => absint($last_successful_refresh['timestamp'] ?? 0),
                    'processed_at'   => absint($last_successful_refresh['timestamp'] ?? 0),
                );
            }
            $records[] = array(
                'id'                   => absint($row['id'] ?? 0),
                'pageUrl'              => $page_url,
                'selectorHash'         => sanitize_text_field((string) ($row['selector_hash'] ?? '')),
                'selector'             => (string) ($row['selector'] ?? ''),
                'viewport'             => sanitize_key((string) ($row['viewport'] ?? '')),
                'elementTag'           => sanitize_key((string) ($row['element_tag'] ?? '')),
                'resourceType'         => sanitize_key((string) ($row['resource_type'] ?? 'unknown')),
                'resourceUrl'             => esc_url_raw((string) ($row['resource_url'] ?? '')),
                'requestCredentialsMode' => $this->normalize_lcp_request_credentials_mode($row['request_credentials_mode'] ?? 'unknown'),
                'observationSource'       => sanitize_key((string) ($row['observation_source'] ?? 'browser')),
                'observationCount'     => absint($row['observation_count'] ?? 0),
                'status'               => sanitize_key((string) ($row['status'] ?? '')),
                'learningState'        => sanitize_key((string) ($row['learning_state'] ?? 'locked')),
                'confirmationCount'    => absint($row['confirmation_count'] ?? 0),
                'lockedAt'             => absint($row['locked_at'] ?? 0),
                'firstSeen'            => absint($row['first_seen'] ?? 0),
                'lastSeen'             => absint($row['last_seen'] ?? 0),
                'confirmedAt'          => absint($row['confirmed_at'] ?? 0),
                'updatedAt'            => absint($row['updated_at'] ?? 0),
                'warmRefreshStatus'    => '' === $queue['status'] ? 'none' : $queue['status'],
                'warmRefreshMessage'   => sanitize_text_field((string) ($queue['result_message'] ?? '')),
                'warmRefreshUpdatedAt' => absint($queue['updated_at'] ?? 0),
                'warmRefreshDoneAt'    => absint($queue['processed_at'] ?? 0),
            );
        }

        $all_rows = absint($summary_row['confirmed_mappings'] ?? 0)
            + absint($summary_row['pending_observations'] ?? 0)
            + absint($summary_row['stale_mappings'] ?? 0);

        return array(
            'available' => true,
            'homeUrl'   => esc_url_raw(home_url('/')),
            'message'   => $all_rows < 1
                ? __('No browser-observed LCP mappings have been recorded yet. Enable LCP Frontend Discovery and visit cacheable public pages without query parameters.', 'ultracache')
                : (empty($records)
                    ? __('No LCP observations match the current server-side filters.', 'ultracache')
                    : __('Browser-observed LCP mappings are stored persistently; each page and viewport stops discovery after a two-of-three confirmation.', 'ultracache')),
            'summary'   => array(
                'learnedPages'          => absint($summary_row['learned_pages'] ?? 0),
                'allMappings'           => max(0, $all_rows),
                'attentionMappings'     => max(0, $attention_mappings),
                'confirmedMappings'     => absint($summary_row['confirmed_mappings'] ?? 0),
                'learningMappings'      => absint($summary_row['learning_mappings'] ?? 0),
                'pendingObservations'   => absint($summary_row['pending_observations'] ?? 0),
                'pendingRefreshes'      => max(0, $pending_refreshes),
                'failedRefreshes'       => max(0, $failed_refreshes),
                'staleMappings'         => absint($summary_row['stale_mappings'] ?? 0),
                'lastObservationAt'     => absint($summary_row['last_observation_at'] ?? 0),
                'lastSuccessfulRefresh' => array(
                    'url'       => esc_url_raw((string) ($last_successful_refresh['url'] ?? '')),
                    'timestamp' => absint($last_successful_refresh['timestamp'] ?? 0),
                    'message'   => sanitize_text_field((string) ($last_successful_refresh['message'] ?? '')),
                ),
            ),
            'records'    => $records,
            'query'      => array(
                'tab'           => (string) $query['tab'],
                'source'        => (string) $query['source'],
                'viewport'      => (string) $query['viewport'],
                'resourceType'  => (string) $query['resourceType'],
                'refreshStatus' => (string) $query['refreshStatus'],
                'search'        => (string) $query['search'],
                'perPage'       => (int) $query['perPage'],
                'cursor'        => (string) $query['cursor'],
            ),
            'pagination' => array(
                'perPage'       => (int) $query['perPage'],
                'returned'      => count($records),
                'totalFiltered' => max(0, $total_filtered),
                'hasMore'       => $has_more,
                'nextCursor'    => $next_cursor,
            ),
        );
    }

    /**
     * Execute an administrator-requested LCP mapping action.
     *
     * @param int    $record_id Observation row ID.
     * @param string $action    forget, relearn, or refresh.
     * @return array<string,mixed>|WP_Error
     */
    public function perform_lcp_observation_admin_action($record_id, $action)
    {
        global $wpdb;

        $record_id = absint($record_id);
        $action = sanitize_key((string) $action);
        if ($record_id < 1 || !in_array($action, array('forget', 'relearn', 'refresh'), true)) {
            return new WP_Error('ultracache_invalid_lcp_action', __('Invalid LCP observation action.', 'ultracache'), array('status' => 400));
        }
        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return new WP_Error('ultracache_lcp_table_unavailable', __('The LCP observations table is unavailable.', 'ultracache'), array('status' => 500));
        }

        $table = self::get_lcp_observations_table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads one administrator-selected UltraCache-owned diagnostics row.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, page_url, selector_hash, viewport, status, observation_source FROM %i WHERE id = %d LIMIT 1',
                $table,
                $record_id
            ),
            ARRAY_A
        );
        if (!is_array($row)) {
            return new WP_Error('ultracache_lcp_record_missing', __('The selected LCP mapping no longer exists.', 'ultracache'), array('status' => 404));
        }

        $page_url = $this->normalize_lcp_observation_page_url((string) ($row['page_url'] ?? ''));
        // Resetting/deleting an existing diagnostic row does not require current
        // discovery admission. Only actual HTML refresh depends on cache scope.
        $cacheable_scope = '' !== $page_url && $this->is_lcp_observation_page_cacheable_url($page_url);
        if ('refresh' === $action && !$cacheable_scope) {
            return new WP_Error('ultracache_lcp_cache_refresh_unavailable', __('HTML cache refresh is unavailable for this URL under the current Page Cache settings.', 'ultracache'), array('status' => 400));
        }

        $now = time();
        if ('forget' === $action) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit administrator deletion of one UltraCache-owned diagnostics row.
            $changed = $wpdb->delete($table, array('id' => $record_id), array('%d'));
        } elseif ('relearn' === $action) {
            // Keep the current mapping active as a fallback while clearing only its learning evidence.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit administrator reset of one UltraCache-owned discovery row.
            $changed = $wpdb->update(
                $table,
                array(
                    'status'             => 'confirmed',
                    'learning_state'     => 'learning',
                    'confirmation_count' => 0,
                    'candidate_window'   => wp_json_encode(array()),
                    'locked_at'          => 0,
                    'updated_at'         => $now,
                ),
                array('id' => $record_id),
                array('%s', '%s', '%d', '%s', '%d', '%d'),
                array('%d')
            );
        } else {
            $changed = 0;
        }
        if (false === $changed) {
            return new WP_Error('ultracache_lcp_action_failed', __('The LCP mapping could not be updated.', 'ultracache'), array('status' => 500));
        }

        $purged = false;
        if ('' !== $page_url && method_exists($this, 'purge_page_cache_url_only')) {
            $purged = (bool) $this->purge_page_cache_url_only($page_url);
        } elseif ('' !== $page_url && method_exists($this, 'purge_url')) {
            $purged = (bool) $this->purge_url($page_url);
        }

        $refresh_queued = null;
        $refresh_error = null;
        if ('relearn' !== $action && $cacheable_scope && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'enqueue_lcp_refresh_url')) {
            $refresh_queued = (bool) Ultra_Cache_WP::enqueue_lcp_refresh_url($page_url, $refresh_error);
        }
        if ('refresh' === $action && true !== $refresh_queued) {
            return is_wp_error($refresh_error) ? $refresh_error : new WP_Error('ultracache_lcp_refresh_enqueue_failed',
                __('The LCP page refresh could not be queued.', 'ultracache'), array('status' => 500));
        }

        $message = 'relearn' === $action
            ? __('LCP discovery was reset for this viewport. The current mapping remains active until new visits confirm a replacement.', 'ultracache')
            : ('forget' === $action ? __('LCP mapping forgotten.', 'ultracache') : __('LCP page-cache refresh requested.', 'ultracache'));
        if ('forget' === $action && !$cacheable_scope) {
            $message .= ' ' . __('This URL is outside the current cache scope; no new cache refresh was queued.', 'ultracache');
        }
        if ('relearn' !== $action && false === $refresh_queued) {
            $message .= ' ' . __('The page refresh could not be queued automatically.', 'ultracache');
            if (is_wp_error($refresh_error)) { $message .= ' ' . $refresh_error->get_error_message(); }
        }

        return array(
            'success'       => true,
            'action'        => $action,
            'recordId'      => $record_id,
            'pageUrl'       => $page_url,
            'purged'        => $purged,
            'refreshQueued' => $refresh_queued,
            'refreshSkippedReason' => 'forget' === $action && !$cacheable_scope ? 'url-not-cacheable' : '',
            'message'       => $message,
        );
    }

    private function ultracache_get_lcp_orphan_probe_minimum_age_seconds()
    {
        $seconds = (int) apply_filters('ultracache_lcp_orphan_probe_minimum_age_seconds', 7 * DAY_IN_SECONDS);
        return max(DAY_IN_SECONDS, $seconds);
    }

    private function ultracache_get_lcp_orphan_probe_interval_seconds()
    {
        $seconds = (int) apply_filters('ultracache_lcp_orphan_probe_interval_seconds', 6 * HOUR_IN_SECONDS);
        return max(HOUR_IN_SECONDS, $seconds);
    }

    private function ultracache_get_lcp_orphan_probe_batch_limit()
    {
        $limit = (int) apply_filters('ultracache_lcp_orphan_probe_batch_limit', 5);
        return max(1, min(20, $limit));
    }

    private function ultracache_get_lcp_orphan_confirmation_threshold()
    {
        $threshold = (int) apply_filters('ultracache_lcp_orphan_confirmation_threshold', 2);
        return max(2, min(5, $threshold));
    }

    private function ultracache_classify_lcp_page_probe_status($status_code)
    {
        $status_code = absint($status_code);
        if (in_array($status_code, array(404, 410), true)) {
            return 'missing';
        }
        if (in_array($status_code, array(301, 308), true)) {
            return 'redirect';
        }
        if (($status_code >= 200 && $status_code < 300) || in_array($status_code, array(304, 401, 403), true)) {
            return 'live';
        }
        return 'indeterminate';
    }

    private function ultracache_build_lcp_page_probe_transition($previous_state, $previous_count, $status_code, $now)
    {
        $previous_state = sanitize_key((string) $previous_state);
        $previous_count = max(0, absint($previous_count));
        $status_code = absint($status_code);
        $now = max(1, absint($now));
        $state = $this->ultracache_classify_lcp_page_probe_status($status_code);
        $threshold = $this->ultracache_get_lcp_orphan_confirmation_threshold();
        $count = 0;
        $action = 'none';

        if (in_array($state, array('missing', 'redirect'), true)) {
            $count = $state === $previous_state ? $previous_count + 1 : 1;
            if ($count >= $threshold) {
                $action = 'missing' === $state ? 'delete' : 'stale';
            }
        }

        $next_at = $now + (
            'live' === $state
                ? $this->ultracache_get_lcp_orphan_probe_minimum_age_seconds()
                : $this->ultracache_get_lcp_orphan_probe_interval_seconds()
        );

        return array(
            'state'      => $state,
            'count'      => $count,
            'statusCode' => $status_code,
            'lastAt'     => $now,
            'nextAt'     => $next_at,
            'action'     => $action,
            'threshold'  => $threshold,
        );
    }

    private function ultracache_reset_lcp_page_probe_evidence($table, $page_url_hash, $page_url, $now = 0)
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb) || '' === (string) $table || 64 !== strlen((string) $page_url_hash) || '' === (string) $page_url) {
            return false;
        }

        $now = max(1, absint($now ?: time()));
        $next_at = $now + $this->ultracache_get_lcp_orphan_probe_minimum_age_seconds();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Resets bounded page-lifecycle evidence only for one exact UltraCache-owned LCP page after a live WordPress event or observation.
        return false !== $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET page_probe_state = %s, page_probe_count = 0, page_probe_last_status = 0, page_probe_last_at = %d, page_probe_next_at = %d WHERE page_url_hash = %s AND page_url = %s AND (page_probe_state <> %s OR page_probe_count > 0 OR page_probe_last_status > 0 OR page_probe_next_at = 0 OR page_probe_next_at <= %d)",
                $table,
                '',
                $now,
                $next_at,
                $page_url_hash,
                $page_url,
                '',
                $now
            )
        );
    }

    private function ultracache_delete_lcp_observations_for_page_url($page_url)
    {
        global $wpdb;

        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        if ('' === $page_url || 64 !== strlen($page_url_hash)) {
            return array('success' => false, 'rowsDeleted' => 0, 'pageUrl' => '');
        }

        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return array('success' => false, 'rowsDeleted' => 0, 'pageUrl' => $page_url);
        }

        $table = self::get_lcp_observations_table_name();
        $deleted = $this->mutate_lcp_observation_page($page_url_hash, function () use ($wpdb, $table, $page_url_hash, $page_url) {
            $rows = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE page_url_hash=%s AND page_url=%s', $table, $page_url_hash, $page_url));
            if (false === $rows || !$this->store_lcp_page_manual_selector_choice($page_url_hash, '')) { return false; }
            return array('rows' => absint($rows));
        }, true);
        if (is_wp_error($deleted)) {
            $this->record_lcp_manual_choice_failure('lcp_page_lifecycle_failed', $deleted->get_error_message(), 'deleted-page-manual-choice');
        }
        return array('success' => !is_wp_error($deleted), 'rowsDeleted' => is_wp_error($deleted) ? 0 : $deleted['rows'], 'pageUrl' => $page_url);
    }

    public function ultracache_delete_lcp_observations_for_post($post_id)
    {
        $post_id = absint($post_id);
        if ($post_id < 1 || !function_exists('get_permalink')) {
            return array('success' => false, 'rowsDeleted' => 0, 'pageUrl' => '');
        }
        $page_url = get_permalink($post_id);
        return $this->ultracache_delete_lcp_observations_for_page_url(is_string($page_url) ? $page_url : '');
    }

    public function ultracache_reset_lcp_observation_lifecycle_for_post($post_id)
    {
        global $wpdb;

        $post_id = absint($post_id);
        if ($post_id < 1 || !function_exists('get_permalink') || !($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return false;
        }

        $page_url = get_permalink($post_id);
        $page_url = $this->normalize_lcp_observation_page_url(is_string($page_url) ? $page_url : '');
        $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
        if ('' === $page_url || 64 !== strlen($page_url_hash)) {
            return false;
        }

        return $this->ultracache_reset_lcp_page_probe_evidence(
            self::get_lcp_observations_table_name(),
            $page_url_hash,
            $page_url,
            time()
        );
    }

    private function ultracache_select_lcp_orphan_probe_candidates($table, $now, $limit)
    {
        global $wpdb;

        $now = max(1, absint($now));
        $limit = max(1, min(20, absint($limit)));
        $eligible_before = max(0, $now - $this->ultracache_get_lcp_orphan_probe_minimum_age_seconds());

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Selects a bounded set of exact UltraCache-owned confirmed page scopes for lifecycle verification.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_url_hash, page_url, MIN(page_probe_state) AS page_probe_state, MAX(page_probe_state) AS page_probe_state_max, MIN(page_probe_count) AS page_probe_count, MAX(page_probe_count) AS page_probe_count_max, MIN(page_probe_last_status) AS page_probe_last_status, MIN(page_probe_last_at) AS page_probe_last_at, MIN(page_probe_next_at) AS page_probe_next_at FROM %i WHERE status = %s AND learning_state = %s AND updated_at <= %d AND (page_probe_next_at = 0 OR page_probe_next_at <= %d) GROUP BY page_url_hash, page_url ORDER BY MIN(page_probe_next_at) ASC, MIN(id) ASC LIMIT %d",
                $table,
                'confirmed',
                'locked',
                $eligible_before,
                $now,
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : array();
    }

    private function ultracache_probe_lcp_observation_page_url($page_url)
    {
        if (!function_exists('wp_safe_remote_head')) {
            return array('statusCode' => 0, 'method' => 'none');
        }

        $args = array(
            'timeout'     => 5,
            'redirection' => 0,
            'headers'     => array(
                'Accept'     => 'text/html,application/xhtml+xml',
                'User-Agent' => 'UltraCache-LCP-Lifecycle/' . (defined('ULTRACACHE_VERSION') ? ULTRACACHE_VERSION : 'unknown'),
            ),
        );
        $response = wp_safe_remote_head($page_url, $args);
        $method = 'HEAD';
        if (is_wp_error($response)) {
            return array('statusCode' => 0, 'method' => $method);
        }

        $status_code = absint(wp_remote_retrieve_response_code($response));
        if (in_array($status_code, array(405, 501), true) && function_exists('wp_safe_remote_get')) {
            $args['limit_response_size'] = 1;
            $response = wp_safe_remote_get($page_url, $args);
            $method = 'GET';
            $status_code = is_wp_error($response) ? 0 : absint(wp_remote_retrieve_response_code($response));
        }

        return array('statusCode' => $status_code, 'method' => $method);
    }

    private function ultracache_store_lcp_page_probe_transition($table, array $candidate, array $transition)
    {
        global $wpdb;

        $page_url_hash = (string) ($candidate['page_url_hash'] ?? '');
        $page_url = (string) ($candidate['page_url'] ?? '');
        $previous_state = sanitize_key((string) ($candidate['page_probe_state'] ?? ''));
        $previous_count = max(0, absint($candidate['page_probe_count'] ?? 0));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap update prevents stale lifecycle probes from overriding a newer live-page reset.
        return $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET page_probe_state = %s, page_probe_count = %d, page_probe_last_status = %d, page_probe_last_at = %d, page_probe_next_at = %d WHERE page_url_hash = %s AND page_url = %s AND page_probe_state = %s AND page_probe_count = %d',
                $table,
                (string) ($transition['state'] ?? 'indeterminate'),
                absint($transition['count'] ?? 0),
                absint($transition['statusCode'] ?? 0),
                absint($transition['lastAt'] ?? time()),
                absint($transition['nextAt'] ?? time()),
                $page_url_hash,
                $page_url,
                $previous_state,
                $previous_count
            )
        );
    }

    private function ultracache_apply_lcp_page_probe_terminal_action($table, array $candidate, array $transition)
    {
        global $wpdb;

        $action = sanitize_key((string) ($transition['action'] ?? 'none'));
        if (!in_array($action, array('delete', 'stale'), true)) {
            return array('action' => 'none', 'rows' => 0);
        }

        $page_url_hash = (string) ($candidate['page_url_hash'] ?? '');
        $page_url = (string) ($candidate['page_url'] ?? '');
        $state = sanitize_key((string) ($transition['state'] ?? ''));
        $threshold = max(2, absint($transition['threshold'] ?? 2));
        $now = max(1, absint($transition['lastAt'] ?? time()));

        $result = $this->mutate_lcp_observation_page($page_url_hash, function () use ($wpdb, $table, $page_url_hash, $page_url, $state, $threshold, $now, $action) {
            if ('delete' === $action) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes only an exact page scope after the persisted consecutive-missing proof reaches the configured threshold.
                $rows = $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM %i WHERE page_url_hash = %s AND page_url = %s AND page_probe_state = %s AND page_probe_count >= %d',
                        $table,
                        $page_url_hash,
                        $page_url,
                        $state,
                        $threshold
                    )
                );
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stales only an exact page scope after repeated permanent-redirect proof; normal stale retention performs eventual deletion.
                $rows = $wpdb->query(
                    $wpdb->prepare(
                        'UPDATE %i SET status = %s, updated_at = %d WHERE page_url_hash = %s AND page_url = %s AND page_probe_state = %s AND page_probe_count >= %d AND status IN (%s, %s)',
                        $table,
                        'stale',
                        $now,
                        $page_url_hash,
                        $page_url,
                        $state,
                        $threshold,
                        'confirmed',
                        'pending'
                    )
                );
            }

            if (false === $rows || ($rows > 0 && !$this->store_lcp_page_manual_selector_choice($page_url_hash, ''))) { return false; }
            return array('rows' => absint($rows));
        }, true);
        if (is_wp_error($result)) {
            $this->record_lcp_manual_choice_failure('lcp_page_lifecycle_failed', $result->get_error_message(), 'terminal-probe-manual-choice');
            return array('action' => 'none', 'rows' => 0, 'error' => true);
        }
        $rows = $result['rows'];

        return array('action' => $rows > 0 ? $action : 'none', 'rows' => $rows);
    }

    public function ultracache_run_lcp_observation_lifecycle_cleanup(array $args = array())
    {
        global $wpdb;

        $summary = array(
            'success'       => false,
            'candidates'    => 0,
            'probed'        => 0,
            'live'          => 0,
            'missing'       => 0,
            'redirect'      => 0,
            'indeterminate' => 0,
            'deletedPages'  => 0,
            'deletedRows'   => 0,
            'staledPages'   => 0,
            'staledRows'    => 0,
            'raceSkipped'   => 0,
            'invalidSkipped'=> 0,
            'errors'        => 0,
        );
        if (!($wpdb instanceof wpdb) || !self::ensure_lcp_observations_table()) {
            return $summary;
        }

        $now = max(1, absint($args['now'] ?? time()));
        $limit = isset($args['limit']) ? max(1, min(20, absint($args['limit']))) : $this->ultracache_get_lcp_orphan_probe_batch_limit();
        $table = self::get_lcp_observations_table_name();
        $candidates = $this->ultracache_select_lcp_orphan_probe_candidates($table, $now, $limit);
        $this->maybe_cleanup_lcp_observations_table();
        $summary['success'] = true;
        $summary['candidates'] = count($candidates);

        foreach ($candidates as $candidate) {
            $page_url = $this->normalize_lcp_observation_page_url((string) ($candidate['page_url'] ?? ''));
            $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
            if ('' === $page_url || !hash_equals((string) ($candidate['page_url_hash'] ?? ''), $page_url_hash) || !$this->is_lcp_observation_page_eligible_url($page_url)) {
                $summary['invalidSkipped']++;
                continue;
            }
            if (
                (string) ($candidate['page_probe_state'] ?? '') !== (string) ($candidate['page_probe_state_max'] ?? '')
                || absint($candidate['page_probe_count'] ?? 0) !== absint($candidate['page_probe_count_max'] ?? 0)
            ) {
                $this->ultracache_reset_lcp_page_probe_evidence($table, $page_url_hash, $page_url, $now);
                $summary['raceSkipped']++;
                continue;
            }

            $probe = $this->ultracache_probe_lcp_observation_page_url($page_url);
            $transition = $this->ultracache_build_lcp_page_probe_transition(
                (string) ($candidate['page_probe_state'] ?? ''),
                absint($candidate['page_probe_count'] ?? 0),
                absint($probe['statusCode'] ?? 0),
                $now
            );
            $summary['probed']++;
            $state = (string) ($transition['state'] ?? 'indeterminate');
            if (isset($summary[$state])) {
                $summary[$state]++;
            }

            $stored = $this->ultracache_store_lcp_page_probe_transition($table, $candidate, $transition);
            if (false === $stored || 0 === absint($stored)) {
                $summary['raceSkipped']++;
                continue;
            }

            $terminal = $this->ultracache_apply_lcp_page_probe_terminal_action($table, $candidate, $transition);
            if (!empty($terminal['error'])) { $summary['success'] = false; $summary['errors']++; }
            if ('delete' === ($terminal['action'] ?? '')) {
                $summary['deletedPages']++;
                $summary['deletedRows'] += absint($terminal['rows'] ?? 0);
            } elseif ('stale' === ($terminal['action'] ?? '')) {
                $summary['staledPages']++;
                $summary['staledRows'] += absint($terminal['rows'] ?? 0);
            }
        }

        return $summary;
    }

    private function maybe_cleanup_lcp_observations_table()
    {
        global $wpdb;

        $cleanup_key = 'ultracache_lcp_observations_cleanup_v2';
        if (!self::ensure_lcp_observations_table() || !function_exists('ultracache_acquire_lock')) {
            return;
        }

        $cleanup_token = 'lcp-cleanup-' . wp_generate_uuid4();
        if (!ultracache_acquire_lock(
            $cleanup_key,
            $cleanup_token,
            MINUTE_IN_SECONDS,
            array('type' => 'lcp_observations_cleanup', 'phase' => 'running')
        )) {
            return;
        }

        $now = time();
        $stale_retention = max(DAY_IN_SECONDS, $this->get_stale_lcp_observation_retention_seconds());
        $pending_retention = max(DAY_IN_SECONDS, $this->get_pending_lcp_observation_retention_seconds());
        $stale_cutoff = max(0, $now - $stale_retention);
        $pending_cutoff = max(0, $now - $pending_retention);
        $table = self::get_lcp_observations_table_name();

        // Confirmed mappings persist until they are replaced or explicitly
        // forgotten. Old stale competitors and unconfirmed legacy pending rows
        // are pruned in bounded batches without limiting total stored pages.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cleanup for stale UltraCache-owned LCP mapping rows.
        $stale_deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE status = %s AND last_seen > 0 AND last_seen < %d LIMIT 500', $table, 'stale', $stale_cutoff));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cleanup for old unconfirmed UltraCache-owned LCP mapping rows.
        $pending_deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE status = %s AND last_seen > 0 AND last_seen < %d LIMIT 500', $table, 'pending', $pending_cutoff));

        $more_batches_may_exist = 500 === absint($stale_deleted) || 500 === absint($pending_deleted);
        if (function_exists('ultracache_renew_lock')) {
            ultracache_renew_lock(
                $cleanup_key,
                $cleanup_token,
                $more_batches_may_exist ? 5 * MINUTE_IN_SECONDS : 6 * HOUR_IN_SECONDS,
                array(
                    'type' => 'lcp_observations_cleanup',
                    'phase' => 'cooldown',
                    'moreBatchesMayExist' => $more_batches_may_exist,
                    'completedAt' => time(),
                )
            );
        }
    }
}
