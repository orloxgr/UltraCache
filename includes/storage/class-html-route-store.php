<?php
/** Observed public-cookie choices and the native static routes compiled from them. */
defined('ABSPATH') || exit;

final class Ultra_Cache_HTML_Route_Store
{
    public static function table()
    {
        global $wpdb;
        return ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_html_routes', 'html_routes');
    }

    /** Only the common schema lifecycle initializes this entity. */
    public static function install()
    {
        global $wpdb;
        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) { return false; }
        $table = self::table();
        if ('' === $table) { return false; }
        dbDelta("CREATE TABLE {$table} (
            family_key char(64) NOT NULL,
            variant_key char(64) NOT NULL,
            family_path longblob NOT NULL,
            cookie_values longblob NOT NULL,
            active_route tinyint(1) NOT NULL DEFAULT 1,
            PRIMARY KEY  (family_key,variant_key)
        ) ENGINE=InnoDB " . ultracache_sql_charset_collate());
        return '' === (string) $wpdb->last_error && $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }

    public static function entries($family, $active_only = true)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT variant_key,cookie_values FROM %i WHERE family_key=%s AND '
            . Ultra_Cache_Storage_Lifecycle::request_write_clause() . ($active_only ? ' AND active_route=1' : '')
            . ' ORDER BY variant_key', self::table(), hash('sha256', $family)), ARRAY_A);
        if ('' !== (string) $wpdb->last_error) { throw new RuntimeException('Static HTML routes could not be read. ' . $wpdb->last_error); }
        $entries = array();
        foreach ($rows as $row) {
            $values = json_decode((string) $row['cookie_values'], true);
            if (!is_array($values) || !hash_equals($row['variant_key'], ultracache_page_cache_cookie_variant_key($values))
                || false === ultracache_page_cache_public_cookie_header($values)) {
                throw new RuntimeException('A stored static HTML cookie route is invalid.');
            }
            $entries[$row['variant_key']] = $values;
        }
        return $entries;
    }

    /** Remember actual publication inputs even when no static alias can be served. */
    public static function observe($family, array $values)
    {
        self::write($family, ultracache_page_cache_cookie_variant_key($values), $values, false);
    }

    /** Caller owns the same native family/publication lock as HTML mutation. */
    public static function change($family, $variant, $values)
    {
        self::write($family, $variant, $values, true);
    }

    private static function write($family, $variant, $values, $activate)
    {
        global $wpdb;
        $table = self::table(); $authority = Ultra_Cache_Storage_Lifecycle::request_write_clause();
        if (null === $values) {
            // Clearing an alias retires its rewrite, not the observed render
            // inputs. A later Clear -> Warm must still rebuild this choice.
            $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET active_route=0 WHERE family_key=%s AND variant_key=%s AND ' . $authority,
                $table, hash('sha256', $family), $variant));
        } else {
            $payload = wp_json_encode($values);
            if (!is_string($payload) || !hash_equals($variant, ultracache_page_cache_cookie_variant_key($values))
                || false === ultracache_page_cache_public_cookie_header($values)) { throw new RuntimeException('The static HTML cookie choice is invalid.'); }
            $changed = $wpdb->query($wpdb->prepare('INSERT INTO %i (family_key,variant_key,family_path,cookie_values,active_route)
                SELECT %s,%s,%s,%s,%d FROM DUAL WHERE ' . $authority . ' ON DUPLICATE KEY UPDATE family_path=VALUES(family_path),cookie_values=VALUES(cookie_values)'
                . ($activate ? ',active_route=1' : ''),
                $table, hash('sha256', $family), $variant, $family, $payload, $activate ? 1 : 0));
        }
        if (false === $changed) { throw new RuntimeException('Static HTML routes could not be updated. ' . $wpdb->last_error); }
        if (0 === $changed && true !== Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            throw new RuntimeException('Static HTML routing belongs to removed or replaced storage.');
        }
    }

    /** Retired cache namespaces are no longer useful as render inputs either. */
    public static function forget($family, $variant)
    {
        global $wpdb;
        if (false === $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE family_key=%s AND variant_key=%s AND '
            . Ultra_Cache_Storage_Lifecycle::request_write_clause(), self::table(), hash('sha256', $family), $variant))) {
            throw new RuntimeException('Retired HTML routes could not be removed. ' . $wpdb->last_error);
        }
    }

    /** Explicit administrator cleanup; current static routes remain authoritative. */
    public static function forget_history()
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE active_route=0 AND '
            . Ultra_Cache_Storage_Lifecycle::request_write_clause(), self::table()));
        $failure = Ultra_Cache_Storage_Lifecycle::mutation_failure($changed, 'cookie_history_cleanup_failed');
        if (is_wp_error($failure)) { throw new RuntimeException($failure->get_error_message()); }
        return (int) $changed;
    }

    /** Stream the primary key; no full-site registry is loaded into PHP. */
    public static function rows()
    {
        global $wpdb;
        $family = $variant = '';
        do {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT family_key,variant_key,family_path,active_route FROM %i WHERE
                (family_key>%s OR (family_key=%s AND variant_key>%s)) AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause()
                . ' ORDER BY family_key,variant_key LIMIT 256', self::table(), $family, $family, $variant), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { throw new RuntimeException('Static HTML route cleanup could not be read. ' . $wpdb->last_error); }
            foreach ($rows as $row) { $family = $row['family_key']; $variant = $row['variant_key']; yield $row; }
        } while (256 === count($rows));
    }
}
