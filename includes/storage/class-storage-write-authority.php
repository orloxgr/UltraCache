<?php
/** Small SQL authority predicate shared with the compiled early object-cache runtime. */
defined('ABSPATH') || exit;

if (!class_exists('Ultra_Cache_Storage_Write_Authority', false)) {
    final class Ultra_Cache_Storage_Write_Authority
    {
        public static function clause($table, $revision, $incarnation)
        {
            global $wpdb;
            if (!preg_match('/\A[A-Za-z0-9_]+ultracache_storage_lifecycle\z/D', (string) $table)
                || !is_int($revision) || $revision < 1 || !preg_match('/\A[a-f0-9]{32}\z/D', (string) $incarnation)) { return '0'; }
            return $wpdb->prepare('EXISTS (SELECT 1 FROM %i WHERE singleton=1 AND storage_revision=%d AND incarnation=%s AND status=%s)',
                $table, $revision, $incarnation, 'ready');
        }

        /** False means retired; null preserves an actual unavailable SQL authority. */
        public static function is_current($table, $revision, $incarnation)
        {
            global $wpdb;
            $suppressed = $wpdb->suppress_errors(true);
            try {
                $value = $wpdb->get_var('SELECT ' . self::clause($table, $revision, $incarnation));
                $cause = (string) $wpdb->last_error;
                if ('' === $cause) { return '1' === (string) $value; }
                // Absence after complete teardown is normal cancellation. A
                // failed metadata read cannot turn a real SQL fault into success.
                $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                if ('' === (string) $wpdb->last_error && null === $found) { return false; }
                $wpdb->last_error = $cause;
                return null;
            } finally { $wpdb->suppress_errors($suppressed); }
        }
    }
}
