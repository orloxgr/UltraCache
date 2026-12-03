<?php
/** Observe native WordPress session-token metadata before Core persists it. */
defined('ABSPATH') || exit;
require_once dirname(__DIR__, 3) . '/storage/class-sql-coordination-connection.php';

final class Ultra_Cache_WordPress_Session_Mutations
{
    private static $expected_tokens = array();

    /** Current validated auth + native model matched to independent committed rows. */
    public static function capture_evidence()
    {
        try {
            $claim = Ultra_Cache_Varnish_Delivery::wordpress_cache_claim('evidence-only');
            $id = (int) get_current_user_id();
            if (!is_array($claim) || $id < 1) { throw new RuntimeException('validated-wordpress-session-unavailable'); }
            if ('WP_User_Meta_Session_Tokens' !== get_class(WP_Session_Tokens::get_instance($id))) {
                throw new RuntimeException('native-session-manager-unqualified');
            }
            $snapshot = self::committed_evidence($id);
            $model = get_user_meta($id, 'session_tokens', false);
            if ($model !== $snapshot['model'] || (isset(self::$expected_tokens[$id]) && self::$expected_tokens[$id] !== $snapshot['model'])) {
                throw new RuntimeException('native-session-model-not-committed');
            }
            $reference = array('type' => 'wordpress-session-tokens-v1', 'authority' => self::evidence_authority(),
                'userId' => $id, 'primaryTag' => self::evidence_tag($claim['identity']),
                'ownerTag' => self::evidence_tag('wordpress-user|' . $id), 'expires' => (int) $claim['expires'],
                'fingerprint' => $snapshot['fingerprint']);
            return self::evidence_result($reference, $snapshot);
        } catch (Throwable $error) { return self::unknown_evidence($error->getMessage()); }
    }

    /** Dependency reread only: never re-authenticates the original browser token. */
    public static function read_evidence($reference)
    {
        try {
            $fields = array('type', 'authority', 'userId', 'primaryTag', 'ownerTag', 'expires', 'fingerprint');
            if (!is_array($reference) || count($reference) !== count($fields) || array_diff(array_keys($reference), $fields)
                || 'wordpress-session-tokens-v1' !== ($reference['type'] ?? null)
                || ($reference['authority'] ?? null) !== self::evidence_authority()
                || !is_int($reference['userId'] ?? null) || $reference['userId'] < 1
                || !is_int($reference['expires'] ?? null) || $reference['expires'] <= time()
                || ($reference['ownerTag'] ?? null) !== self::evidence_tag('wordpress-user|' . $reference['userId'])) {
                throw new RuntimeException('invalid-native-session-reference');
            }
            foreach (array('primaryTag', 'ownerTag', 'fingerprint') as $field) {
                if (!is_string($reference[$field] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $reference[$field])) {
                    throw new RuntimeException('invalid-native-session-reference');
                }
            }
            return self::evidence_result($reference, self::committed_evidence($reference['userId']));
        } catch (Throwable $error) { return self::unknown_evidence($error->getMessage()); }
    }

    private static function evidence_result(array $reference, array $snapshot)
    {
        if ($snapshot['expires'] < $reference['expires'] || $reference['expires'] <= time()) {
            throw new RuntimeException('native-session-deadline-unavailable');
        }
        $generation = hash('sha256', "wordpress-session-tokens-v1\0" . $snapshot['fingerprint']);
        return array('known' => true, 'matches' => hash_equals($reference['fingerprint'], $snapshot['fingerprint']),
            'reference' => $reference, 'fingerprint' => $snapshot['fingerprint'],
            'dependencies' => array($reference['primaryTag'] => $generation, $reference['ownerTag'] => $generation),
            'qualification' => 'committed-dependency-only-not-auth-validation-or-clean');
    }

    private static function unknown_evidence($reason)
    {
        return array('known' => false, 'matches' => false, 'dependencies' => array(),
            'reason' => in_array($reason, array('validated-wordpress-session-unavailable', 'native-session-model-not-committed',
                'native-session-manager-unqualified',
                'invalid-native-session-reference', 'native-session-deadline-unavailable', 'native-user-anchor-unavailable',
                'native-session-anchor-unavailable', 'native-session-expiry-unavailable'), true) ? $reason : 'native-session-evidence-unavailable');
    }

    private static function evidence_tag($identity)
    {
        return substr(Ultra_Cache_Varnish_Delivery::private_owner_tag($identity), strlen('uc-owner-'));
    }

    private static function evidence_authority()
    {
        global $wpdb;
        if (!defined('ULTRACACHE_STORAGE_INCARNATION') || '' === ULTRACACHE_STORAGE_INCARNATION) {
            throw new RuntimeException('native-storage-incarnation-unavailable');
        }
        return hash('sha256', serialize(array(DB_HOST, DB_NAME, $wpdb->prefix, get_current_blog_id(), ULTRACACHE_STORAGE_INCARNATION)));
    }

    private static function committed_evidence($id)
    {
        return Ultra_Cache_SQL_Coordination_Connection::with_connection('wordpress-session-evidence', static function () use ($id) {
            global $wpdb;
            $db = Ultra_Cache_SQL_Coordination_Connection::database('wordpress-session-evidence');
            if (!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
                || !$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) { throw new RuntimeException('native-evidence-snapshot-unavailable'); }
            $current = static function () use ($db, $wpdb) {
                $result = $db->query($wpdb->remove_placeholder_escape('SELECT ' . Ultra_Cache_Storage_Lifecycle::request_write_clause()));
                if (!$result) { throw new RuntimeException('native-storage-authority-unavailable'); }
                try { $row = $result->fetch_row(); if ('1' !== (string) ($row[0] ?? '')) { throw new RuntimeException('native-storage-authority-retired'); } }
                finally { $result->free(); }
            };
            try {
                $current();
                $sql = $wpdb->prepare('SELECT ID FROM %i WHERE ID=%d', $wpdb->users, $id);
                $user = $db->query($wpdb->remove_placeholder_escape($sql));
                if (!$user || 1 !== $user->num_rows) { throw new RuntimeException('native-user-anchor-unavailable'); }
                $user->free();
                $sql = $wpdb->prepare('SELECT umeta_id,user_id,meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id',
                    $wpdb->usermeta, $id, 'session_tokens');
                $result = $db->query($wpdb->remove_placeholder_escape($sql));
                if (!$result) { throw new RuntimeException('native-session-evidence-unavailable'); }
                $rows = $result->fetch_all(MYSQLI_ASSOC); $result->free();
                if (!$rows) { throw new RuntimeException('native-session-anchor-unavailable'); }
                $model = array();
                foreach ($rows as $row) { $model[] = maybe_unserialize($row['meta_value']); }
                $expires = self::deadline($model);
                if (null === $expires || $expires <= time()) { throw new RuntimeException('native-session-expiry-unavailable'); }
                return array('model' => $model, 'expires' => $expires, 'fingerprint' => hash('sha256', serialize($rows)));
            } finally { $db->rollback(); $current(); }
        });
    }
    /** Hook registration does no SQL/RPC; an actual metadata write activates lazily. */
    public static function register()
    {
        foreach (array('add' => 'add', 'update' => 'update', 'delete' => 'delete') as $hook => $method) {
            $callback = array(__CLASS__, $method);
            if (false === has_filter($hook . '_user_metadata', $callback)) {
                add_filter($hook . '_user_metadata', $callback, PHP_INT_MAX, 5);
            }
        }
        foreach (array('add_user_meta' => array('user_metadata_add', 3),
            'update_user_meta' => array('user_metadata_change', 4),
            'delete_user_meta' => array('user_metadata_change', 4),
            'delete_user' => array('user_delete', 1)) as $hook => $definition) {
            $callback = array(__CLASS__, $definition[0]);
            if (false === has_action($hook, $callback)) { add_action($hook, $callback, PHP_INT_MAX, $definition[1]); }
        }
        if (false === has_filter('wp_pre_insert_user_data', array(__CLASS__, 'user_data'))) {
            add_filter('wp_pre_insert_user_data', array(__CLASS__, 'user_data'), PHP_INT_MAX, 4);
        }
        if (false === has_filter('session_token_manager', array(__CLASS__, 'session_manager'))) {
            add_filter('session_token_manager', array(__CLASS__, 'session_manager'), PHP_INT_MAX);
        }
    }

    public static function session_manager($manager)
    {
        return Ultra_Cache_Varnish_Mutation_Coverage::record_factory($manager, 'session_token_manager',
            array(__CLASS__, __FUNCTION__), 'WP_User_Meta_Session_Tokens');
    }

    public static function user_metadata_add($user_id, $key, $value)
    {
        if ('session_tokens' === $key) { return; } // The exact native token owner is already fenced above.
        self::user_write($user_id);
    }

    public static function user_metadata_change($meta_ids, $user_id, $key, $value)
    {
        if ((int) $user_id > 0 || 'session_tokens' === $key) { self::user_metadata_add($user_id, $key, $value); return; }
        // Native delete_all supplies selected metadata IDs, not one owner ID.
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) $meta_ids))));
        if (!$ids) { return; }
        global $wpdb;
        try {
            $users = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT user_id FROM %i WHERE umeta_id IN ('
                . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge(array($wpdb->usermeta), $ids)));
            if ('' !== $wpdb->last_error || !is_array($users)) { throw new RuntimeException('usermeta-selection-unavailable'); }
            foreach ($users as $id) { self::user_write((int) $id); }
        } catch (Throwable $error) {
            try { Ultra_Cache_WP::record_cache_purge_error('varnish', 'user_metadata_invalidation_failed',
                'User metadata invalidation could not identify its affected owners.', array('action' => 'invalidate_private_fragments', 'stage' => 'user-metadata')); }
            catch (Throwable $ignored) {}
        }
    }

    public static function user_data($data, $update = false, $user_id = null, $userdata = array())
    {
        self::user_write($user_id);
        return $data;
    }

    public static function user_delete($user_id) { self::user_write($user_id); }

    private static function user_write($user_id)
    {
        try {
            $owner = self::mutation_owner();
            // Token fingerprints cannot attest account/profile/persistent-cart
            // contents. Genuine pre-SQL metadata actions run after native no-ops.
            if ($owner && (int) $user_id > 0) { $owner->before('wordpress-user|' . (int) $user_id, PHP_INT_MAX); }
        } catch (Throwable $error) { /* Preserve native metadata persistence. */ }
    }

    public static function add($check, $user_id, $key, $value, $unique)
    {
        self::observe($check, $user_id, $key, $value, false);
        return $check;
    }

    public static function update($check, $user_id, $key, $value, $previous)
    {
        self::observe($check, $user_id, $key, $value, false);
        return $check;
    }

    public static function delete($check, $user_id, $key, $value, $delete_all)
    {
        self::observe($check, $user_id, $key, null, (bool) $delete_all);
        return $check;
    }

    private static function observe($check, $user_id, $key, $new_tokens, $all)
    {
        // These native metadata filters run before persistence, including CLI
        // and cron. Earlier short circuits and unrelated metadata stay untouched.
        if (null !== $check || 'session_tokens' !== $key) { return; }
        $user_id = (int) $user_id;
        if (!$all && $user_id < 1) { return; }
        $owner = self::mutation_owner();
        if (!$owner) { return; }
        if (!$all) { self::$expected_tokens[$user_id] = null === $new_tokens ? array() : array($new_tokens); }
        try {
            $stored = self::stored_tokens($all ? null : $user_id);
            if (!$all) {
                $stored[$user_id] = $stored[$user_id] ?? array();
                if (null !== $new_tokens) { $stored[$user_id][] = $new_tokens; }
            }
            foreach ($stored as $id => $sets) {
                if ($all) { self::$expected_tokens[$id] = array(); }
                $expires = self::deadline($sets);
                // Zero means unavailable, not a fabricated provider TTL. The
                // existing controller records uncertainty without cancelling Core.
                $owner->before('wordpress-user|' . $id, null === $expires ? 0 : $expires);
            }
        } catch (Throwable $error) {
            // Neither a database error nor cache notification failure may turn a
            // native login/logout/token mutation into a failed auth operation.
            try { $owner->before($user_id > 0 ? 'wordpress-user|' . $user_id : '', 0); }
            catch (Throwable $ignored) {}
        }
    }

    /** Use the installed site's authority, never a fabricated signed HTTP request. */
    private static function mutation_owner()
    {
        try {
            if (!class_exists('Ultra_Cache_Varnish_Private_Mutations')) { return null; }
            $owner = Ultra_Cache_Varnish_Private_Mutations::current();
            if ($owner) { return $owner; }
            $connection = Ultra_Cache_WP::get_varnish_cli_settings();
            if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? '')
                || empty($connection['key']) || empty($connection['servers'])) { return null; }
            if (!Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection)) { return null; }
            $owner = Ultra_Cache_Varnish_Private_Mutations::for_native_write($connection,
                Ultra_Cache_Public_Selection_Registration::scope(), ultracache_varnish_private_reuse_policy());
            return is_wp_error($owner) ? null : $owner;
        } catch (Throwable $error) {
            // A cache-control outage must not cancel a native authentication write.
            return null;
        }
    }

    private static function stored_tokens($user_id)
    {
        return Ultra_Cache_SQL_Coordination_Connection::with_connection('wordpress-session-observation',
            static function () use ($user_id) {
                global $wpdb;
                $db = Ultra_Cache_SQL_Coordination_Connection::database('wordpress-session-observation');
                $sql = $wpdb->prepare('SELECT user_id,meta_value FROM %i WHERE meta_key=%s', $wpdb->usermeta, 'session_tokens');
                if (null !== $user_id) { $sql .= $wpdb->prepare(' AND user_id=%d', $user_id); }
                $result = @$db->query($wpdb->remove_placeholder_escape($sql));
                if (false === $result) { throw new RuntimeException('native-session-records-unavailable'); }
                $sets = array();
                try {
                    while ($row = $result->fetch_assoc()) {
                        $id = (int) $row['user_id'];
                        if ($id < 1) { throw new RuntimeException('native-session-owner-unavailable'); }
                        $sets[$id][] = maybe_unserialize($row['meta_value']);
                    }
                } finally { $result->free(); }
                return $sets;
            });
    }

    /** Latest actual old/new token expiry protects the shared user-revocation tag. */
    private static function deadline(array $sets)
    {
        $latest = 0;
        foreach ($sets as $tokens) {
            if (!is_array($tokens)) { return null; }
            foreach ($tokens as $session) {
                // Core's native store also accepts its legacy integer expirations.
                $value = is_array($session) ? ($session['expiration'] ?? null) : $session;
                if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value)) {
                    $digits = ltrim($value, '0'); $max = (string) PHP_INT_MAX;
                    if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
                        return null;
                    }
                    $value = (int) $value;
                }
                if (!is_int($value) || $value < 1) { return null; }
                $latest = max($latest, $value);
            }
        }
        return $latest > 0 ? $latest : null;
    }
}
