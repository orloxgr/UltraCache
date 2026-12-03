<?php
/**
 * Cache asset reference and CSS rewrite-map registries.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Cache_Asset_Registry_Trait
{
    /** Per-request memo for UltraCache custom-table existence/schema readiness. */
    private static $custom_table_schema_request_memo = array();

    private static function reset_custom_table_schema_request_memo($table = '')
    {
        $table = (string) $table;
        if ('' === $table) {
            self::$custom_table_schema_request_memo = array();
            return;
        }
        unset(self::$custom_table_schema_request_memo['exists:' . $table]);
    }

    private static function plugin_custom_table_exists($table, &$error = null)
    {
        global $wpdb;
        $error = '';

        if (!($wpdb instanceof wpdb) || !is_string($table) || '' === $table) {
            return false;
        }

        if (function_exists('ultracache_validate_custom_table_name')) {
            $table = ultracache_validate_custom_table_name($table, 'custom_table_exists');
            if ('' === $table) {
                return false;
            }
        }

        $memo_key = 'exists:' . $table;
        if (array_key_exists($memo_key, self::$custom_table_schema_request_memo)) {
            return (bool) self::$custom_table_schema_request_memo[$memo_key];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema existence check for a validated UltraCache-owned custom table.
        try {
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
            return false;
        }
        $error = (string) $wpdb->last_error;
        if ('' !== $error) {
            // Failed observation is not evidence of absence. A healthy lookup
            // later in this request must reach the database again.
            return false;
        }
        self::$custom_table_schema_request_memo[$memo_key] = ((string) $found === (string) $table);
        return (bool) self::$custom_table_schema_request_memo[$memo_key];
    }

    public static function get_cache_asset_refs_table_name()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'ultracache_cache_asset_refs';
        return function_exists('ultracache_validate_custom_table_name') ? ultracache_validate_custom_table_name($table, 'cache_asset_refs') : $table;
    }

    private static function get_cache_asset_refs_db_version()
    {
        return '3.1.0';
    }

    private static function get_cache_asset_refs_db_version_option_key()
    {
        return 'ultracache_cache_asset_refs_db_version';
    }

    public static function maybe_upgrade_cache_asset_reference_index()
    {
        if ((string) get_option(self::get_cache_asset_refs_db_version_option_key(), '') !== self::get_cache_asset_refs_db_version()) {
            self::ensure_cache_asset_refs_table();
        }
    }

    public static function ensure_cache_asset_refs_table($force_schema_verify = false)
    {
        global $wpdb;

        if ((defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) || !($wpdb instanceof wpdb)) {
            return false;
        }

        $table = self::get_cache_asset_refs_table_name();
        $version = (string) get_option(self::get_cache_asset_refs_db_version_option_key(), '');
        $force_schema_verify = (bool) $force_schema_verify;
        if (!$force_schema_verify && self::get_cache_asset_refs_db_version() === $version) {
            return true;
        }
        if ($force_schema_verify && self::get_cache_asset_refs_db_version() === $version && self::plugin_custom_table_exists($table)) {
            return true;
        }

        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
            return false;
        }
        self::reset_custom_table_schema_request_memo($table);
        $charset_collate = ultracache_sql_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            cache_hash char(40) NOT NULL DEFAULT '',
            cache_rel_path varchar(512) NOT NULL DEFAULT '',
            page_url text DEFAULT NULL,
            asset_bucket varchar(32) NOT NULL DEFAULT '',
            asset_basename varchar(191) NOT NULL DEFAULT '',
            asset_hash char(40) NOT NULL DEFAULT '',
            page_version char(64) NOT NULL DEFAULT '',
            piece_id varchar(191) NOT NULL DEFAULT '',
            active tinyint(1) NOT NULL DEFAULT 1,
            first_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            last_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            protect_until datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY cache_asset (cache_hash, asset_hash),
            KEY asset_protection (asset_bucket, active, protect_until),
            KEY asset_hash (asset_hash),
            KEY cache_hash (cache_hash),
            KEY page_result (page_version, asset_basename),
            KEY protect_until (protect_until)
        ) {$charset_collate};";

        dbDelta($sql);
        self::reset_custom_table_schema_request_memo($table);
        if (self::plugin_custom_table_exists($table)) {
            update_option(self::get_cache_asset_refs_db_version_option_key(), self::get_cache_asset_refs_db_version(), false);
            return true;
        }

        return false;
    }

    public static function get_css_rewrite_map_table_name()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'ultracache_css_rewrite_map';
        return function_exists('ultracache_validate_custom_table_name') ? ultracache_validate_custom_table_name($table, 'css_rewrite_map') : $table;
    }

    private static function get_css_rewrite_map_db_version()
    {
        return '1.0.0';
    }

    private static function get_css_rewrite_map_db_version_option_key()
    {
        return 'ultracache_css_rewrite_map_db_version';
    }

    public static function ensure_css_rewrite_map_table($force_schema_verify = false)
    {
        global $wpdb;

        if ((defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) || !($wpdb instanceof wpdb)) {
            return false;
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return false;
        }

        $version = (string) get_option(self::get_css_rewrite_map_db_version_option_key(), '');
        $force_schema_verify = (bool) $force_schema_verify;
        if (!$force_schema_verify && self::get_css_rewrite_map_db_version() === $version) {
            return true;
        }
        if ($force_schema_verify && self::get_css_rewrite_map_db_version() === $version && self::plugin_custom_table_exists($table)) {
            return true;
        }

        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
            return false;
        }
        self::reset_custom_table_schema_request_memo($table);
        $charset_collate = ultracache_sql_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_url_hash char(40) NOT NULL DEFAULT '',
            generated_url_hash char(40) NOT NULL DEFAULT '',
            source_url text NOT NULL,
            source_path varchar(512) NOT NULL DEFAULT '',
            source_handle varchar(191) NOT NULL DEFAULT '',
            generated_url text NOT NULL,
            generated_path varchar(512) NOT NULL DEFAULT '',
            generated_basename varchar(191) NOT NULL DEFAULT '',
            optimization_type varchar(32) NOT NULL DEFAULT '',
            content_hash char(32) NOT NULL DEFAULT '',
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            last_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY source_type (source_url_hash, optimization_type),
            KEY generated_url_hash (generated_url_hash),
            KEY generated_basename (generated_basename),
            KEY active_last_seen (active, last_seen),
            KEY optimization_type (optimization_type)
        ) {$charset_collate};";

        dbDelta($sql);
        self::reset_custom_table_schema_request_memo($table);
        if (self::plugin_custom_table_exists($table)) {
            update_option(self::get_css_rewrite_map_db_version_option_key(), self::get_css_rewrite_map_db_version(), false);
            return true;
        }

        return false;
    }

    private static function normalize_css_rewrite_map_url($url)
    {
        $url = trim((string) $url);
        if ('' === $url) {
            return '';
        }

        if (0 === strpos($url, '//')) {
            $url = (is_ssl() ? 'https:' : 'http:') . $url;
        } elseif (0 === strpos($url, '/')) {
            $url = home_url($url);
        }

        return esc_url_raw($url);
    }

    private static function get_css_rewrite_map_cache_group()
    {
        return 'ultracache_css_rewrite_map';
    }

    private static function get_css_rewrite_map_cache_key($kind, $url)
    {
        return 'ultracache_css_rewrite_map_' . sanitize_key((string) $kind) . '_' . sha1(self::normalize_css_rewrite_map_url($url));
    }

    private static function clear_css_rewrite_map_cache_for_urls($source_url, $generated_url, $optimization_type = '')
    {
        wp_cache_delete(self::get_css_rewrite_map_cache_key('source', $source_url), self::get_css_rewrite_map_cache_group());
        $optimization_type = sanitize_key((string) $optimization_type);
        if ('' !== $optimization_type) {
            wp_cache_delete(self::get_css_rewrite_map_cache_key('source_' . $optimization_type, $source_url), self::get_css_rewrite_map_cache_group());
        }
        wp_cache_delete(self::get_css_rewrite_map_cache_key('generated', $generated_url), self::get_css_rewrite_map_cache_group());
    }

    public static function record_css_rewrite_map($source_url, $generated_url, array $args = array())
    {
        global $wpdb;

        $source_url = self::normalize_css_rewrite_map_url($source_url);
        $generated_url = self::normalize_css_rewrite_map_url($generated_url);
        if ('' === $source_url || '' === $generated_url || $source_url === $generated_url || !($wpdb instanceof wpdb) || !self::ensure_css_rewrite_map_table()) {
            return false;
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return false;
        }

        $generated_path = isset($args['generated_path']) ? wp_normalize_path((string) $args['generated_path']) : '';
        $source_path = isset($args['source_path']) ? wp_normalize_path((string) $args['source_path']) : '';
        $generated_url_path = (string) wp_parse_url($generated_url, PHP_URL_PATH);
        $generated_basename = sanitize_file_name((string) wp_basename(rawurldecode($generated_url_path)));
        $optimization_type = sanitize_key((string) ($args['optimization_type'] ?? 'css-font-mix'));
        if ('' === $optimization_type) {
            $optimization_type = 'css-font-mix';
        }
        $content_hash = preg_replace('/[^a-f0-9]/i', '', (string) ($args['content_hash'] ?? ''));
        $content_hash = substr(strtolower((string) $content_hash), 0, 32);
        $source_handle = sanitize_key((string) ($args['source_handle'] ?? ''));
        $now = current_time('mysql', true);

        $row = array(
            'source_url_hash'    => sha1($source_url),
            'generated_url_hash' => sha1($generated_url),
            'source_url'         => $source_url,
            'source_path'        => substr($source_path, 0, 512),
            'source_handle'      => substr($source_handle, 0, 191),
            'generated_url'      => $generated_url,
            'generated_path'     => substr($generated_path, 0, 512),
            'generated_basename' => substr($generated_basename, 0, 191),
            'optimization_type'  => substr($optimization_type, 0, 32),
            'content_hash'       => $content_hash,
            'active'             => 1,
            'created_at'         => $now,
            'updated_at'         => $now,
            'last_seen'          => $now,
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- UltraCache-owned CSS rewrite-map upsert. The table has a plugin-owned unique key on source_url_hash + optimization_type; cache keys are cleared immediately after the atomic write.
        $result = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i
                    (source_url_hash, generated_url_hash, source_url, source_path, source_handle, generated_url, generated_path, generated_basename, optimization_type, content_hash, active, created_at, updated_at, last_seen)
                 VALUES
                    (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s, %s)
                 ON DUPLICATE KEY UPDATE
                    generated_url_hash = VALUES(generated_url_hash),
                    source_url = VALUES(source_url),
                    source_path = VALUES(source_path),
                    source_handle = VALUES(source_handle),
                    generated_url = VALUES(generated_url),
                    generated_path = VALUES(generated_path),
                    generated_basename = VALUES(generated_basename),
                    content_hash = VALUES(content_hash),
                    active = VALUES(active),
                    updated_at = VALUES(updated_at),
                    last_seen = VALUES(last_seen)',
                $table,
                $row['source_url_hash'],
                $row['generated_url_hash'],
                $row['source_url'],
                $row['source_path'],
                $row['source_handle'],
                $row['generated_url'],
                $row['generated_path'],
                $row['generated_basename'],
                $row['optimization_type'],
                $row['content_hash'],
                $row['active'],
                $row['created_at'],
                $row['updated_at'],
                $row['last_seen']
            )
        );
        if (false === $result) {
            self::record_css_rewrite_map_failure('write_failed', 'map_write', $row['optimization_type']);
        }
        self::clear_css_rewrite_map_cache_for_urls($source_url, $generated_url, $row['optimization_type']);
        return false !== $result;
    }

    /**
     * Return active CSS rewrite-map rows for one optimization type.
     *
     * The UltraCache-owned table is authoritative; callers may keep a
     * request-local memoized copy but must not mirror the map into transients.
     *
     * @param string $optimization_type Optimization type.
     * @param int    $limit             SQL page size; legacy argument name, not a total cutoff.
     * @param bool   $complete          Whether the full selected inventory was read.
     * @return array
     */
    public static function get_css_rewrite_maps_by_optimization_type($optimization_type, $limit = 5000, &$complete = null)
    {
        global $wpdb;

        $complete = false;
        $optimization_type = sanitize_key((string) $optimization_type);
        $limit = max(1, min(5000, absint($limit)));
        if ('' === $optimization_type || !($wpdb instanceof wpdb) || !self::ensure_css_rewrite_map_table()) {
            if ('' !== $optimization_type) { self::record_css_rewrite_map_failure('lookup_failed', 'schema', $optimization_type); }
            return array();
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return array();
        }

        $rows = array(); $cursor = 0;
        do {
            // Immutable primary keys avoid chasing newly inserted maps or moving
            // last_seen timestamps while enumerating this finite selected set.
            $after = $cursor ? $wpdb->prepare(' AND id < %d', $cursor) : '';
            try {
                $page = $wpdb->get_results($wpdb->prepare(
                    'SELECT id, source_url, source_path, generated_url, generated_path, optimization_type, content_hash, updated_at, last_seen FROM %i WHERE optimization_type = %s AND active = 1' . $after . ' ORDER BY id DESC LIMIT %d',
                    $table, $optimization_type, $limit
                ), ARRAY_A);
            } catch (Throwable $error) {
                self::record_css_rewrite_map_failure('lookup_failed', 'map_page', $optimization_type, $error->getMessage());
                return array();
            }
            if ('' !== (string) $wpdb->last_error || !is_array($page)) {
                self::record_css_rewrite_map_failure('lookup_failed', 'map_page', $optimization_type);
                return array();
            }
            foreach ($page as $row) { $rows[] = $row; }
            if ($page) { $cursor = (int) end($page)['id']; }
        } while (count($page) === $limit);

        // Retain the former result priority without using mutable timestamps as
        // a pagination cursor. IDs also let bulk mutation address this exact set.
        usort($rows, static function ($left, $right) {
            $date = strcmp((string) $right['last_seen'], (string) $left['last_seen']);
            return $date ?: ((int) $right['id'] <=> (int) $left['id']);
        });
        $complete = true;
        return $rows;
    }

    /**
     * Mark one CSS rewrite-map entry inactive.
     *
     * @param string $source_url        Original stylesheet URL.
     * @param string $optimization_type Optimization type.
     * @return bool
     */
    public static function deactivate_css_rewrite_map($source_url, $optimization_type)
    {
        global $wpdb;

        $source_url = self::normalize_css_rewrite_map_url($source_url);
        $optimization_type = sanitize_key((string) $optimization_type);
        if ('' === $source_url || '' === $optimization_type || !($wpdb instanceof wpdb) || !self::ensure_css_rewrite_map_table()) {
            return false;
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the generated URL required to invalidate the precise object-cache key before mutating the authoritative row.
        $generated_url = (string) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT generated_url FROM %i WHERE source_url_hash = %s AND optimization_type = %s LIMIT 1',
                $table,
                sha1($source_url),
                $optimization_type
            )
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative mutation of one UltraCache-owned rewrite-map row; related object-cache keys are invalidated immediately below.
        $updated = $wpdb->update(
            $table,
            array('active' => 0, 'updated_at' => current_time('mysql', true)),
            array('source_url_hash' => sha1($source_url), 'optimization_type' => $optimization_type),
            array('%d', '%s'),
            array('%s', '%s')
        );
        self::clear_css_rewrite_map_cache_for_urls($source_url, $generated_url, $optimization_type);
        return false !== $updated;
    }

    /**
     * Mark every active CSS rewrite-map entry for one type inactive.
     *
     * @param string $optimization_type Optimization type.
     * @param bool   $complete          Whether every selected database update completed.
     * @return int
     */
    public static function deactivate_css_rewrite_maps_by_optimization_type($optimization_type, &$complete = null)
    {
        global $wpdb;
        $complete = false;

        $optimization_type = sanitize_key((string) $optimization_type);
        if ('' === $optimization_type || !($wpdb instanceof wpdb) || !self::ensure_css_rewrite_map_table()) {
            return 0;
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return 0;
        }

        $read_complete = false;
        $rows = self::get_css_rewrite_maps_by_optimization_type($optimization_type, 5000, $read_complete);
        if (!$read_complete) { return 0; }
        $complete = true;
        $updated = 0;
        foreach (array_chunk($rows, 500) as $page) {
            $ids = array_map(static fn($row) => (int) $row['id'], $page);
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            try {
                $count = $wpdb->query($wpdb->prepare(
                    'UPDATE %i SET active = 0, updated_at = %s WHERE optimization_type = %s AND active = 1 AND id IN (' . $placeholders . ')',
                    array_merge(array($table, current_time('mysql', true), $optimization_type), $ids)
                ));
            } catch (Throwable $error) {
                $complete = false;
                self::record_css_rewrite_map_failure('update_failed', 'deactivate_page', $optimization_type, $error->getMessage());
                continue;
            }
            if (false === $count) { $complete = false; self::record_css_rewrite_map_failure('update_failed', 'deactivate_page', $optimization_type); }
            else { $updated += (int) $count; }
        }
        $flushed = false;
        if (function_exists('wp_cache_flush_group') && (!function_exists('wp_cache_supports') || wp_cache_supports('flush_group'))) {
            try { $flushed = (bool) wp_cache_flush_group(self::get_css_rewrite_map_cache_group()); }
            catch (Throwable $error) { self::record_css_rewrite_map_failure('cache_flush_failed', 'flush_group', $optimization_type, $error->getMessage()); }
        }
        if (!$flushed) {
            foreach ((array) $rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                self::clear_css_rewrite_map_cache_for_urls(
                    (string) ($row['source_url'] ?? ''),
                    (string) ($row['generated_url'] ?? ''),
                    $optimization_type
                );
            }
        }
        return is_numeric($updated) ? max(0, (int) $updated) : 0;
    }

    private static function record_css_rewrite_map_failure($code, $stage, $optimization_type, $detail = '', $identity = '')
    {
        global $wpdb;
        if ('' === $detail && $wpdb instanceof wpdb) { $detail = trim((string) $wpdb->last_error); }
        if (class_exists('Ultra_Cache_Error_History')) {
            try {
                Ultra_Cache_Error_History::record('css_rewrite_map', (string) $code,
                    __('CSS rewrite map processing could not finish completely.', 'ultracache'),
                    array('stage' => (string) $stage, 'source_kind' => (string) $optimization_type, 'source_identity' => (string) $identity, 'detail' => (string) $detail));
            } catch (Throwable $ignored) {
                // Diagnostic storage must not replace the actual operation result.
            }
        }
    }

    /** Cache actual rows and successful absence, never a failed observation. */
    private static function read_css_rewrite_map_row($query, $cache_key, $stage, $optimization_type = '')
    {
        global $wpdb;
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prepared exact lookup of an UltraCache-owned CSS rewrite map.
            $row = $wpdb->get_row($query, ARRAY_A);
        } catch (Throwable $error) {
            self::record_css_rewrite_map_failure('lookup_failed', $stage, $optimization_type, $error->getMessage(), $cache_key);
            return array();
        }
        $detail = (string) $wpdb->last_error;
        if ('' !== $detail) {
            self::record_css_rewrite_map_failure('lookup_failed', $stage, $optimization_type, $detail, $cache_key);
            return array();
        }
        $row = is_array($row) ? $row : array();
        wp_cache_set($cache_key, $row, self::get_css_rewrite_map_cache_group(), HOUR_IN_SECONDS);
        return $row;
    }

    public static function get_css_rewrite_map_by_generated_url($generated_url)
    {
        global $wpdb;

        $generated_url = self::normalize_css_rewrite_map_url($generated_url);
        if ('' === $generated_url || !($wpdb instanceof wpdb)) {
            return array();
        }

        // Runtime hot path: consult the object/request cache before touching schema readiness.
        // Negative lookups are cached as an empty array, so a cache hit can return with zero SQL.
        $cache_key = self::get_css_rewrite_map_cache_key('generated', $generated_url);
        $cache_found = false;
        $cached = wp_cache_get($cache_key, self::get_css_rewrite_map_cache_group(), false, $cache_found);
        if ($cache_found) {
            return is_array($cached) ? $cached : array();
        }

        if (!self::ensure_css_rewrite_map_table()) {
            return array();
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return array();
        }

        return self::read_css_rewrite_map_row(
            $wpdb->prepare('SELECT * FROM %i WHERE generated_url_hash = %s AND active = 1 ORDER BY last_seen DESC LIMIT 1', $table, sha1($generated_url)),
            $cache_key, 'generated_row'
        );
    }

    public static function get_css_rewrite_map_by_source_url($source_url, $optimization_type = '')
    {
        global $wpdb;

        $source_url = self::normalize_css_rewrite_map_url($source_url);
        if ('' === $source_url || !($wpdb instanceof wpdb)) {
            return array();
        }

        $optimization_type = sanitize_key((string) $optimization_type);
        $cache_key = self::get_css_rewrite_map_cache_key('source' . ('' !== $optimization_type ? '_' . $optimization_type : ''), $source_url);
        $cache_found = false;
        $cached = wp_cache_get($cache_key, self::get_css_rewrite_map_cache_group(), false, $cache_found);
        if ($cache_found) {
            return is_array($cached) ? $cached : array();
        }

        // Only a real cache miss reaches schema readiness and the indexed authoritative SELECT.
        if (!self::ensure_css_rewrite_map_table()) {
            return array();
        }

        $table = self::get_css_rewrite_map_table_name();
        if ('' === $table) {
            return array();
        }

        if ('' !== $optimization_type) {
            $query = $wpdb->prepare('SELECT * FROM %i WHERE source_url_hash = %s AND optimization_type = %s AND active = 1 ORDER BY last_seen DESC LIMIT 1', $table, sha1($source_url), $optimization_type);
        } else {
            $query = $wpdb->prepare('SELECT * FROM %i WHERE source_url_hash = %s AND active = 1 ORDER BY last_seen DESC LIMIT 1', $table, sha1($source_url));
        }
        return self::read_css_rewrite_map_row($query, $cache_key, 'source_row', $optimization_type);
    }

    private static function get_cache_asset_refs_protection_seconds()
    {
        $settings = self::get_settings();
        // References and retired files share the operator's HTML-TTL/Custom policy.
        // SQL updates preserve recorded deadlines instead of restarting the former
        // 48-hour default whenever a page is purged.
        $default = ultracache_css_bundle_retention_seconds($settings);
        $seconds = (int) apply_filters('ultracache_cache_asset_ref_protection_seconds', $default);
        return max(0, $seconds);
    }

    private static function normalize_cache_asset_cache_rel_path($cache_file)
    {
        $cache_file = wp_normalize_path((string) $cache_file);
        $root = defined('ULTRACACHE_CACHE_DIR') ? wp_normalize_path(trailingslashit(ULTRACACHE_CACHE_DIR)) : '';
        if ('' === $cache_file || '' === $root || 0 !== strpos($cache_file, $root)) {
            return '';
        }

        $relative = ltrim(substr($cache_file, strlen($root)), '/');
        $relative = preg_replace('#/+#', '/', (string) $relative);
        if ('' === $relative || strlen($relative) > 512 || false !== strpos($relative, '..')) {
            return '';
        }

        return $relative;
    }

    public static function extract_generated_css_asset_refs($html, $include_companions = true, $include_imports = true)
    {
        $html = (string) $html;
        $refs = array();
        $generated_base_path = function_exists('ultracache_generated_asset_public_path') ? ultracache_generated_asset_public_path() : '';
        if ('' === $html || '' === $generated_base_path || false === stripos($html, trim($generated_base_path, '/'))) {
            return $refs;
        }

        $generated_base_pattern = preg_quote(trailingslashit($generated_base_path), '~');
        $patterns = array(
            '~(?:https?:)?//[^\s"\'<>]+' . $generated_base_pattern . '(?:css-bundles|font-css|optimized-css)/[^\s"\'<>?#)]+\.css~i',
            '~' . $generated_base_pattern . '(?:css-bundles|font-css|optimized-css)/[^\s"\'<>?#)]+\.css~i',
        );


        foreach ($patterns as $pattern) {
            $matches = array();
            $matched = preg_match_all($pattern, $html, $matches);
            if (false === $matched || empty($matches[0]) || !is_array($matches[0])) {
                continue;
            }

            foreach ($matches[0] as $ref) {
                $path = (string) wp_parse_url((string) $ref, PHP_URL_PATH);
                if ('' === $path) {
                    $path = (string) $ref;
                }

                $path = rawurldecode((string) $path);
                $generated_ref_pattern = '#^' . preg_quote(trailingslashit($generated_base_path), '#') . '(css-bundles|font-css|optimized-css)/([^/]+\.css)$#i';
                if (!preg_match($generated_ref_pattern, $path, $match)) {
                    continue;
                }

                $bucket = strtolower((string) $match[1]);
                $basename = basename((string) $match[2]);
                if (!in_array($bucket, array('css-bundles', 'font-css', 'optimized-css'), true) || '' === $basename || !preg_match('/^[A-Za-z0-9_.-]+\.css$/', $basename)) {
                    continue;
                }

                $refs[$bucket . '/' . $basename] = array(
                    'asset_bucket' => $bucket,
                    'asset_basename' => $basename,
                );

                if ($include_companions && 'css-bundles' === $bucket && preg_match('/^bundle-[A-Za-z0-9_.-]+\.css$/', $basename)) {
                    $companion = preg_match('/-delayed-fonts\.css$/i', $basename)
                        ? (string) preg_replace('/-delayed-fonts\.css$/i', '.css', $basename)
                        : (string) preg_replace('/\.css$/i', '-delayed-fonts.css', $basename);
                    if ('' !== $companion && $companion !== $basename && preg_match('/^bundle-[A-Za-z0-9_.-]+\.css$/', $companion)) {
                        $refs['css-bundles/' . $companion] = array(
                            'asset_bucket' => 'css-bundles',
                            'asset_basename' => $companion,
                        );
                    }
                }
            }
        }

        // A generated parent can import other generated CSS without naming it
        // in HTML. Index those real dependencies at publication, not Cleanup.
        // The same set also supplies the collector's ready-asset checks.
        if ($include_imports) {
            $pending = array_values($refs); $visited = array();
            while ($pending) {
                $parent = array_pop($pending);
                $identity = $parent['asset_bucket'] . '/' . $parent['asset_basename'];
                if (isset($visited[$identity])) { continue; }
                $visited[$identity] = true;
                $file = ultracache_generated_asset_dir($parent['asset_bucket'], $parent['asset_basename']);
                // Potential delayed companions need not exist in this generation.
                if (!is_file($file)) { continue; }
                $css = ultracache_guarded_asset_file_get_contents($file, 'font-css', 'generated-css-import-references', true);
                if (!is_string($css)) { continue; }
                $source = ultracache_generated_asset_url($parent['asset_bucket'], $parent['asset_basename']);
                foreach (ultracache_css_imports($css) as $import) {
                    $url = WP_Http::make_absolute_url($import['url'], $source);
                    if ('' === ultracache_local_path_from_public_url($url, array('css'))) { continue; }
                    foreach (self::extract_generated_css_asset_refs($url, false, false) as $child) {
                        $key = $child['asset_bucket'] . '/' . $child['asset_basename'];
                        if (isset($refs[$key])) { continue; }
                        $refs[$key] = $child; $pending[] = $child;
                    }
                }
            }
        }

        // SQL batching/retention must not discard members of an HTML generation.
        // Legacy reconciliation uses canonical HTML, never a count threshold
        // as a certificate of old-index completeness.
        return array_values($refs);
    }

    public static function track_cache_asset_refs_for_file($cache_file, $html, &$success = null)
    {
        global $wpdb;
        $success = false;

        if (!($wpdb instanceof wpdb) || !self::ensure_cache_asset_refs_table()) {
            self::record_cache_asset_refs_write_failure('schema', $cache_file);
            return 0;
        }

        $cache_rel_path = self::normalize_cache_asset_cache_rel_path($cache_file);
        if ('' === $cache_rel_path) {
            self::record_cache_asset_refs_write_failure('cache_path', $cache_file, '', 'Cache reference path could not be represented in the registry.');
            return 0;
        }

        $refs = self::extract_generated_css_asset_refs($html);
        $table = self::get_cache_asset_refs_table_name();
        $cache_hash = sha1($cache_rel_path);
        $now = current_time('mysql');
        $protect_until = get_date_from_gmt(gmdate('Y-m-d H:i:s', time() + self::get_cache_asset_refs_protection_seconds()));

        if (empty($refs)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache build cleanup updates only UltraCache-owned asset refs for one cache file.
            $success = false !== self::run_cache_asset_refs_update($wpdb->prepare("UPDATE %i SET active = 0, last_seen = %s, protect_until = GREATEST(protect_until, %s) WHERE cache_hash = %s AND active = 1 AND asset_bucket IN ('css-bundles','font-css','optimized-css')", $table, $now, $protect_until, $cache_hash), 'empty_generation', $cache_file);
            return 0;
        }

        $seen = array();
        $writes_complete = true;
        foreach ($refs as $ref) {
            $bucket = isset($ref['asset_bucket']) ? (string) $ref['asset_bucket'] : '';
            $basename = isset($ref['asset_basename']) ? (string) $ref['asset_basename'] : '';
            if (!in_array($bucket, array('css-bundles', 'font-css', 'optimized-css'), true) || '' === $basename || !preg_match('/^[A-Za-z0-9_.-]+\.css$/', $basename)) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache build metadata upsert writes one bounded UltraCache-owned ref row per generated CSS asset.
            $written = self::run_cache_asset_refs_update(
                $wpdb->prepare(
                    'INSERT INTO %i (cache_hash, cache_rel_path, asset_bucket, asset_basename, asset_hash, active, first_seen, last_seen, protect_until) VALUES (%s, %s, %s, %s, %s, 1, %s, %s, %s) ON DUPLICATE KEY UPDATE cache_rel_path = VALUES(cache_rel_path), asset_bucket = VALUES(asset_bucket), asset_basename = VALUES(asset_basename), active = 1, last_seen = VALUES(last_seen), protect_until = GREATEST(protect_until, VALUES(protect_until))',
                    $table,
                    $cache_hash,
                    $cache_rel_path,
                    $bucket,
                    $basename,
                    sha1($bucket . '/' . $basename),
                    $now,
                    $now,
                    $protect_until
                ),
                'reference_upsert', $cache_file, $bucket . '/' . $basename
            );
            if (false === $written) {
                $writes_complete = false;
            } else {
                $seen[] = sha1($bucket . '/' . $basename);
            }
        }

        // Continue independent upserts, but a partial new inventory cannot prove
        // that an old reference disappeared. A healthy retry reconciles it.
        if (!$writes_complete) { return count($seen); }

        if (!empty($seen)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache build cleanup reads active UltraCache-owned refs for one generated cache file.
            try {
                $active_hashes = $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT asset_hash FROM %i WHERE cache_hash = %s AND active = 1 AND asset_bucket IN ('css-bundles','font-css','optimized-css')",
                        $table,
                        $cache_hash
                    )
                );
            } catch (Throwable $error) {
                self::record_cache_asset_refs_write_failure('active_refs_read', $cache_file, '', $error->getMessage());
                return count($seen);
            }
            if ('' !== (string) $wpdb->last_error || !is_array($active_hashes)) {
                self::record_cache_asset_refs_write_failure('active_refs_read', $cache_file);
                return count($seen);
            }

            $seen_lookup = array_fill_keys($seen, true);
            foreach ((array) $active_hashes as $asset_hash) {
                $asset_hash = is_scalar($asset_hash) ? (string) $asset_hash : '';
                if ('' === $asset_hash || isset($seen_lookup[$asset_hash])) {
                    continue;
                }

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache build cleanup deactivates stale refs only for the rewritten cache file.
                $updated = self::run_cache_asset_refs_update($wpdb->prepare(
                    'UPDATE %i SET active = 0, last_seen = %s, protect_until = GREATEST(protect_until, %s) WHERE cache_hash = %s AND asset_hash = %s',
                    $table, $now, $protect_until, $cache_hash, $asset_hash
                ), 'stale_reference', $cache_file, $asset_hash);
                if (false === $updated) { $writes_complete = false; }
            }
        }

        $success = $writes_complete;
        return count($seen);
    }

    /** Map a page version and replaceable piece to a durable processing result. */
    public static function track_processing_result_references($cache_file, $version, array $results, $page_url = '', $retire_previous = true)
    {
        global $wpdb;
        if (!self::ensure_cache_asset_refs_table()) { return new WP_Error('collector_reference_schema_failed', 'The cache-asset reference schema is unavailable.'); }
        $relative = self::normalize_cache_asset_cache_rel_path($cache_file);
        if ('' === $relative) { return new WP_Error('collector_reference_path_failed', 'The collected cache path cannot be represented in the asset registry.'); }
        $now = current_time('mysql');
        $table = self::get_cache_asset_refs_table_name();
        $active_hashes = array();
        foreach ($results as $piece => $processing_key) {
            $asset_hash = sha1($version . ':' . $piece . ':' . $processing_key);
            $written = self::run_cache_asset_refs_update($wpdb->prepare(
                "INSERT INTO %i (cache_hash,cache_rel_path,page_url,asset_bucket,asset_basename,asset_hash,page_version,piece_id,active,first_seen,last_seen,protect_until) VALUES (%s,%s,%s,'processing-result',%s,%s,%s,%s,1,%s,%s,%s) ON DUPLICATE KEY UPDATE active = 1,last_seen = VALUES(last_seen),page_url = VALUES(page_url)",
                $table, sha1($relative), $relative, $page_url, $processing_key,
                $asset_hash, $version, $piece, $now, $now, $now
            ), 'processing_reference', $cache_file, $processing_key);
            if (false === $written) { return new WP_Error('collector_reference_write_failed', 'The page processing reference could not be stored. ' . $wpdb->last_error); }
            $active_hashes[] = $asset_hash;
        }
        // Pending Warm work can coexist with the older HTML still being served.
        // Only an actual publication retires that publication's references.
        if (!$retire_previous) { return true; }
        // An updated source projection can replace a piece within the same
        // original page version as well as supersede an earlier page version.
        $retirement_sql = "UPDATE %i SET active = 0,last_seen = %s WHERE cache_hash = %s AND asset_bucket = 'processing-result' AND active = 1";
        $retirement_args = array($table, $now, sha1($relative));
        if ($active_hashes) {
            $retirement_sql .= ' AND asset_hash NOT IN (' . implode(',', array_fill(0, count($active_hashes), '%s')) . ')';
            $retirement_args = array_merge($retirement_args, $active_hashes);
        }
        $retired = self::run_cache_asset_refs_update($wpdb->prepare($retirement_sql, $retirement_args), 'processing_supersession', $cache_file, $version);
        return false === $retired ? new WP_Error('collector_reference_retirement_failed', 'The old page processing references could not be retired. ' . $wpdb->last_error) : true;
    }

    public static function mark_cache_asset_refs_inactive_for_cache_file($cache_file, &$success = null)
    {
        global $wpdb;
        $success = false;

        if (!($wpdb instanceof wpdb) || !self::ensure_cache_asset_refs_table()) {
            self::record_cache_asset_refs_write_failure('schema', $cache_file);
            return 0;
        }

        $cache_rel_path = self::normalize_cache_asset_cache_rel_path($cache_file);
        if ('' === $cache_rel_path) {
            self::record_cache_asset_refs_write_failure('cache_path', $cache_file, '', 'Cache reference path could not be represented in the registry.');
            return 0;
        }

        $table = self::get_cache_asset_refs_table_name();
        $now = current_time('mysql');
        $protect_until = get_date_from_gmt(gmdate('Y-m-d H:i:s', time() + self::get_cache_asset_refs_protection_seconds()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache purge updates only UltraCache-owned asset refs for one cache file.
        $updated = self::run_cache_asset_refs_update($wpdb->prepare('UPDATE %i SET active = 0, last_seen = %s, protect_until = GREATEST(protect_until, %s) WHERE cache_hash = %s AND active = 1', $table, $now, $protect_until, sha1($cache_rel_path)), 'deactivate_file', $cache_file);
        $success = false !== $updated;
        return is_numeric($updated) ? max(0, (int) $updated) : 0;
    }

    public static function mark_all_cache_asset_refs_inactive()
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb) || !self::ensure_cache_asset_refs_table()) {
            self::record_cache_asset_refs_write_failure('schema');
            return 0;
        }

        $table = self::get_cache_asset_refs_table_name();
        $now = current_time('mysql');
        $protect_until = get_date_from_gmt(gmdate('Y-m-d H:i:s', time() + self::get_cache_asset_refs_protection_seconds()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Purge-all deactivates only UltraCache-owned generated CSS ref rows while preserving stale-proxy protection.
        $updated = self::run_cache_asset_refs_update($wpdb->prepare('UPDATE %i SET active = 0, last_seen = %s, protect_until = GREATEST(protect_until, %s) WHERE active = 1', $table, $now, $protect_until), 'deactivate_all');
        return is_numeric($updated) ? max(0, (int) $updated) : 0;
    }

    /** Full purge removes references and rewrite selections rather than retaining them. */
    public static function purge_cache_asset_registries()
    {
        if (!self::ensure_cache_asset_refs_table() || !self::ensure_css_rewrite_map_table()) { return false; }
        return Ultra_Cache_Storage_Lifecycle::clear_cache_tables(array(
            self::get_cache_asset_refs_table_name(), self::get_css_rewrite_map_table_name()));
    }

    public static function get_protected_generated_css_basenames($bucket = 'css-bundles', &$complete = null)
    {
        global $wpdb;
        $complete = false;

        $bucket = strtolower(trim((string) $bucket));
        if (!in_array($bucket, array('css-bundles', 'font-css', 'optimized-css'), true) || !($wpdb instanceof wpdb) || !self::ensure_cache_asset_refs_table()) {
            return array();
        }

        $table = self::get_cache_asset_refs_table_name();
        $now = current_time('mysql');
        // The selected batch size controls pagination, never total coverage.
        $batch_size = (int) apply_filters('ultracache_cache_asset_ref_lookup_limit', 5000);
        $batch_size = max(100, min(20000, $batch_size));
        $protected = array();
        $cursor = '';
        do {
            // Binary identity/order preserves distinct filenames on case-sensitive
            // hosts and provides a stable keyset cursor across pages.
            $rows = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT BINARY asset_basename AS asset_basename FROM %i WHERE asset_bucket = %s AND (active = 1 OR protect_until >= %s) AND BINARY asset_basename > BINARY %s ORDER BY BINARY asset_basename LIMIT %d', $table, $bucket, $now, $cursor, $batch_size));
            if ('' !== (string) $wpdb->last_error || !is_array($rows)) {
                self::record_cache_asset_refs_lookup_failure('reference_page');
                return array();
            }
            foreach ($rows as $basename) {
                $basename = basename((string) $basename);
                if ('' !== $basename && preg_match('/^[A-Za-z0-9_.-]+\.css$/', $basename)) {
                    $protected[$basename] = true;
                }
            }
            if ($rows) { $cursor = (string) end($rows); }
        } while (count($rows) === $batch_size);

        $complete = true;
        return $protected;
    }

    private static function run_cache_asset_refs_update($query, $stage, $cache_file = '', $identity = '')
    {
        global $wpdb;
        try {
            $result = $wpdb->query($query);
        } catch (Throwable $error) {
            self::record_cache_asset_refs_write_failure($stage, $cache_file, $identity, $error->getMessage());
            return false;
        }
        if (false === $result) {
            self::record_cache_asset_refs_write_failure($stage, $cache_file, $identity);
        }
        return $result;
    }

    private static function record_cache_asset_refs_write_failure($stage, $cache_file = '', $identity = '', $detail = '')
    {
        global $wpdb;
        if ('' === $detail && $wpdb instanceof wpdb) { $detail = trim((string) $wpdb->last_error); }
        if (class_exists('Ultra_Cache_Error_History')) {
            try {
                Ultra_Cache_Error_History::record('asset_refs', 'write_failed',
                    __('Generated CSS references could not be updated completely.', 'ultracache'),
                    array('stage' => (string) $stage, 'file' => (string) $cache_file,
                        'source_identity' => (string) $identity, 'detail' => (string) $detail));
            } catch (Throwable $ignored) {
                // Failure to record bookkeeping diagnostics cannot cancel HTML.
            }
        }
    }

    private static function record_cache_asset_refs_lookup_failure($stage)
    {
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('asset_refs', 'lookup_failed',
                __('Generated CSS references could not be read completely. Cleanup remains incomplete.', 'ultracache'),
                array('stage' => (string) $stage));
        }
    }

    private static function record_cache_asset_refs_prune_failure($stage)
    {
        global $wpdb;
        $detail = $wpdb instanceof wpdb ? trim((string) $wpdb->last_error) : '';
        $message = __('Generated CSS reference cleanup could not finish.', 'ultracache');
        if ('' !== $detail) { $message .= ' ' . $detail; }
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('asset_refs_gc', 'prune_failed', $message, array('stage' => $stage));
        }
        return $message;
    }

    public static function prune_cache_asset_refs_table($limit = 1000)
    {
        global $wpdb;

        if (!($wpdb instanceof wpdb) || !self::ensure_cache_asset_refs_table()) {
            self::record_cache_asset_refs_prune_failure('schema');
            return 0;
        }

        $limit = max(25, min(5000, (int) $limit));
        $table = self::get_cache_asset_refs_table_name();
        $now = current_time('mysql');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded retention cleanup deletes only expired inactive UltraCache-owned generated CSS ref rows in index order.
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE active = 0 AND protect_until < %s ORDER BY protect_until ASC, id ASC LIMIT %d', $table, $now, $limit));
        if (false === $deleted) { self::record_cache_asset_refs_prune_failure('delete'); }
        return is_numeric($deleted) ? max(0, (int) $deleted) : 0;
    }

    public static function prune_cache_asset_refs_table_batched($max_delete = 25000, $batch_size = 5000, $time_budget_seconds = 3.0)
    {
        global $wpdb;

        $max_delete = max(1000, min(100000, (int) $max_delete));
        $batch_size = max(250, min(5000, (int) $batch_size));
        $time_budget_seconds = max(0.25, min(10.0, (float) $time_budget_seconds));
        $started = microtime(true);
        $deleted_total = 0;
        $batches = 0;
        $last_batch = 0;
        $failure = '';

        if (!($wpdb instanceof wpdb) || !self::ensure_cache_asset_refs_table()) {
            return array(
                'success' => false,
                'retryNeeded' => true,
                'message' => self::record_cache_asset_refs_prune_failure('schema'),
                'deleted' => 0,
                'batches' => 0,
                'lastBatchDeleted' => 0,
                'maxDelete' => $max_delete,
                'batchSize' => $batch_size,
                'elapsedSeconds' => round(max(0.0, microtime(true) - $started), 4),
                'backlogLikely' => false,
            );
        }

        $table = self::get_cache_asset_refs_table_name();
        $now = current_time('mysql');
        while ($deleted_total < $max_delete && (microtime(true) - $started) < $time_budget_seconds) {
            $remaining = $max_delete - $deleted_total;
            $requested = min($batch_size, $remaining);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Catch-up retention cleanup deletes only expired inactive UltraCache-owned generated CSS refs in bounded batches.
            $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE active = 0 AND protect_until < %s ORDER BY protect_until ASC, id ASC LIMIT %d', $table, $now, $requested));
            if (false === $deleted) {
                $failure = self::record_cache_asset_refs_prune_failure('delete');
                break;
            }
            $last_batch = is_numeric($deleted) ? max(0, (int) $deleted) : 0;
            $deleted_total += $last_batch;
            $batches++;

            if ($last_batch < $requested) {
                break;
            }
        }

        $elapsed = max(0.0, microtime(true) - $started);
        $budget_exhausted = $deleted_total >= $max_delete || $elapsed >= $time_budget_seconds;
        $backlog_likely = $budget_exhausted && $last_batch > 0;

        return array(
            'success' => '' === $failure,
            'retryNeeded' => '' !== $failure,
            'message' => $failure,
            'deleted' => $deleted_total,
            'batches' => $batches,
            'lastBatchDeleted' => $last_batch,
            'maxDelete' => $max_delete,
            'batchSize' => $batch_size,
            'elapsedSeconds' => round($elapsed, 4),
            'backlogLikely' => $backlog_likely,
        );
    }
}
