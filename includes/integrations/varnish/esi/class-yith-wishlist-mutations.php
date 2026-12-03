<?php
/**
 * Native YITH object and typed data-store mutation observation.
 *
 * The official Woo data-store filter adds transparent before-write observation
 * for native assignment, bulk deletion and the structured session-renewal API.
 * Arbitrary raw templates and directly instantiated stock stores remain outside
 * that typed boundary. No emitted SQL is inspected or rewritten.
 * An owner assigned only inside native create() is unavailable at its earlier
 * object-save hook and remains uncertain. No issuer or expiry is fabricated.
 * Hooked CLI/cron writes lazily use the configured native execution owner.
 * Registering hooks or reading evidence does not activate it. Raw paths above
 * remain unqualified; observing an object save is not complete reuse permission.
 */
defined('ABSPATH') || exit;
require_once dirname(__DIR__, 3) . '/storage/class-sql-coordination-connection.php';

final class Ultra_Cache_YITH_Wishlist_Mutations
{
    private static $models = array();

    /** Read the actual current provider model; do not issue a guest or render HTML. */
    public static function capture_evidence()
    {
        try {
            if (!function_exists('YITH_WCWL_Session') || !class_exists('YITH_WCWL_Wishlist_Factory')) {
                throw new RuntimeException('native-yith-provider-unavailable');
            }
            if ('Ultra_Cache_YITH_Wishlist_Data_Store' !== WC_Data_Store::load('wishlist')->get_current_class_name()) {
                throw new RuntimeException('native-yith-data-store-unqualified');
            }
            $user = (int) get_current_user_id();
            if ($user > 0) {
                $auth = Ultra_Cache_Varnish_Delivery::wordpress_cache_claim('evidence-only');
                if (!is_array($auth)) { throw new RuntimeException('native-yith-identity-unavailable'); }
                $base = 'yith-wishlist-user|' . $user;
                $primary = $base . '|' . $auth['identity']; $expires = (int) $auth['expires'];
                $query = array('user_id' => $user, 'session_id' => false);
            } else {
                $session = YITH_WCWL_Session(); $cookie = $session->get_session_cookie();
                if (!is_array($cookie) || !is_string($cookie['session_id'] ?? null) || '' === $cookie['session_id']
                    || $cookie['session_id'] !== $session->maybe_get_session_id()) { throw new RuntimeException('native-yith-identity-unavailable'); }
                $base = $primary = 'yith-wishlist|' . $cookie['session_id'];
                $expires = min((int) ($cookie['session_expiration'] ?? 0), (int) ($cookie['session_expiring'] ?? 0));
                $query = array('user_id' => false, 'session_id' => $cookie['session_id']);
            }
            if ($expires <= time()) { throw new RuntimeException('native-yith-expiry-unavailable'); }
            $lists = YITH_WCWL_Wishlist_Factory::get_wishlists($query + array('limit' => 0, 'show_empty' => true, 'wishlist_visibility' => 'all'));
            if (!is_array($lists) || !$lists) { throw new RuntimeException('native-yith-anchor-unavailable'); }
            $models = array();
            foreach ($lists as $list) {
                if (!($list instanceof YITH_WCWL_Wishlist) || $list->get_id() < 1) { throw new RuntimeException('native-yith-model-unavailable'); }
                $models[$list->get_id()] = $list;
            }
            // Preserve native request objects that were actually mutated; a
            // fresh cached object must not hide their failed/uncommitted changes.
            foreach (self::$models as $object) {
                if ($object instanceof YITH_WCWL_Wishlist && $object->get_id() < 1 && $object->get_changes()
                    && ($user > 0 ? (int) $object->get_user_id('edit') === $user : $object->get_session_id('edit') === $query['session_id'])) {
                    throw new RuntimeException('native-yith-model-not-committed');
                }
                if ($object instanceof YITH_WCWL_Wishlist_Item && $object->get_id() < 1 && $object->get_changes()
                    && isset($models[$object->get_wishlist_id('edit')])) { throw new RuntimeException('native-yith-model-not-committed'); }
                if ($object instanceof YITH_WCWL_Wishlist && isset($models[$object->get_id()])) { $models[$object->get_id()] = $object; }
            }
            ksort($models, SORT_NUMERIC); $anchor = (int) array_key_first($models);
            $snapshot = self::evidence_snapshot($anchor);
            if ($snapshot['ownerTag'] !== self::evidence_tag($base) || self::model_state($models) !== $snapshot['model']) {
                throw new RuntimeException('native-yith-model-not-committed');
            }
            $reference = array('type' => 'yith-wishlist-state-v1', 'authority' => self::evidence_authority(),
                'anchorId' => $anchor, 'ownerTag' => self::evidence_tag($base), 'primaryTag' => self::evidence_tag($primary),
                'expires' => $expires, 'fingerprint' => $snapshot['fingerprint']);
            return self::evidence_result($reference, $snapshot);
        } catch (Throwable $error) { return self::unknown_evidence($error->getMessage()); }
    }

    /** Locate only a native PK, then enumerate its owner's lists/items in SQL. */
    public static function read_evidence($reference)
    {
        try {
            $fields = array('type', 'authority', 'anchorId', 'ownerTag', 'primaryTag', 'expires', 'fingerprint');
            if (!is_array($reference) || count($reference) !== count($fields) || array_diff(array_keys($reference), $fields)
                || 'yith-wishlist-state-v1' !== ($reference['type'] ?? null)
                || ($reference['authority'] ?? null) !== self::evidence_authority()
                || !is_int($reference['anchorId'] ?? null) || $reference['anchorId'] < 1
                || !is_int($reference['expires'] ?? null) || $reference['expires'] <= time()) {
                throw new RuntimeException('invalid-native-yith-reference');
            }
            foreach (array('ownerTag', 'primaryTag', 'fingerprint') as $field) {
                if (!is_string($reference[$field] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $reference[$field])) {
                    throw new RuntimeException('invalid-native-yith-reference');
                }
            }
            return self::evidence_result($reference, self::evidence_snapshot($reference['anchorId'], false));
        } catch (Throwable $error) { return self::unknown_evidence($error->getMessage()); }
    }

    private static function evidence_result(array $reference, array $snapshot)
    {
        if ($snapshot['ownerTag'] !== $reference['ownerTag'] || $snapshot['expires'] < $reference['expires'] || $reference['expires'] <= time()) {
            throw new RuntimeException('native-yith-owner-or-deadline-changed');
        }
        $generation = hash('sha256', "yith-wishlist-state-v1\0" . $snapshot['fingerprint']);
        return array('known' => true, 'matches' => hash_equals($reference['fingerprint'], $snapshot['fingerprint']),
            'reference' => $reference, 'fingerprint' => $snapshot['fingerprint'],
            'dependencies' => array($reference['ownerTag'] => $generation, $reference['primaryTag'] => $generation),
            'qualification' => 'committed-yith-dependency-only-not-auth-validation-or-clean');
    }

    private static function unknown_evidence($reason)
    {
        return array('known' => false, 'matches' => false, 'dependencies' => array(),
            'reason' => in_array($reason, array('native-yith-provider-unavailable', 'native-yith-data-store-unqualified', 'native-yith-identity-unavailable',
                'native-yith-expiry-unavailable', 'native-yith-anchor-unavailable', 'native-yith-model-unavailable',
                'native-yith-model-not-committed', 'native-yith-owner-or-deadline-changed', 'invalid-native-yith-reference'), true)
                ? $reason : 'native-yith-evidence-unavailable');
    }

    private static function evidence_tag($identity)
    {
        return substr(Ultra_Cache_Varnish_Delivery::private_owner_tag($identity), strlen('uc-owner-'));
    }

    private static function evidence_authority()
    {
        global $wpdb;
        if (!defined('ULTRACACHE_STORAGE_INCARNATION') || '' === ULTRACACHE_STORAGE_INCARNATION) { throw new RuntimeException('native-storage-incarnation-unavailable'); }
        return hash('sha256', serialize(array(DB_HOST, DB_NAME, $wpdb->prefix, get_current_blog_id(), ULTRACACHE_STORAGE_INCARNATION)));
    }

    private static function evidence_snapshot($anchor, $include_model = true)
    {
        return Ultra_Cache_SQL_Coordination_Connection::with_connection('yith-wishlist-evidence', static function () use ($anchor, $include_model) {
            global $wpdb;
            $db = Ultra_Cache_SQL_Coordination_Connection::database('yith-wishlist-evidence');
            $tables = self::evidence_tables();
            if (!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
                || !$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) { throw new RuntimeException('native-yith-snapshot-unavailable'); }
            $read = static function ($sql) use ($wpdb, $db) {
                $result = $db->query($wpdb->remove_placeholder_escape($sql));
                if (!$result) { throw new RuntimeException('native-yith-snapshot-unavailable'); }
                try { return $result->fetch_all(MYSQLI_ASSOC); } finally { $result->free(); }
            };
            $current = static function () use ($read) {
                $rows = $read('SELECT ' . Ultra_Cache_Storage_Lifecycle::request_write_clause() . ' AS current_storage');
                if ('1' !== (string) ($rows[0]['current_storage'] ?? '')) { throw new RuntimeException('native-storage-authority-retired'); }
            };
            try {
                $current();
                $found = $read($wpdb->prepare('SELECT * FROM %i WHERE ID=%d', $tables['lists'], $anchor));
                if (1 !== count($found)) { throw new RuntimeException('native-yith-anchor-unavailable'); }
                $user = (int) $found[0]['user_id']; $sid = $found[0]['session_id'];
                if ($user > 0) {
                    $where = $wpdb->prepare('l.user_id=%d', $user); $base = 'yith-wishlist-user|' . $user;
                    $expires = self::user_expiry($user);
                } elseif (is_string($sid) && '' !== $sid) {
                    $where = $wpdb->prepare('l.session_id=%s AND (l.user_id IS NULL OR l.user_id=0)', $sid); $base = 'yith-wishlist|' . $sid;
                    $expires = 0;
                } else { throw new RuntimeException('native-yith-identity-unavailable'); }
                // Native owner columns are used exactly. Stock YITH 4.21 lacks
                // owner indexes; no PHP-wide scan or schema migration is hidden here.
                $lists = $read($wpdb->prepare('SELECT l.* FROM %i AS l WHERE ', $tables['lists']) . $where . ' ORDER BY l.ID');
                $items = $read($wpdb->prepare('SELECT i.* FROM %i AS i INNER JOIN %i AS l ON l.ID=i.wishlist_id WHERE ',
                    $tables['items'], $tables['lists']) . $where . ' ORDER BY i.ID');
                $meta = $read($wpdb->prepare('SELECT m.* FROM %i AS m INNER JOIN %i AS i ON i.ID=m.yith_wcwl_item_id INNER JOIN %i AS l ON l.ID=i.wishlist_id WHERE ',
                    $tables['meta'], $tables['items'], $tables['lists']) . $where . ' ORDER BY m.meta_id');
                if ($user < 1) {
                    $deadline = $read($wpdb->prepare('SELECT UNIX_TIMESTAMP(MAX(l.expiration)) AS expires FROM %i AS l WHERE ', $tables['lists']) . $where);
                    $expires = (int) ($deadline[0]['expires'] ?? 0);
                }
                $model = null;
                if ($include_model) {
                    $model = array('lists' => array(), 'items' => array());
                    foreach ($lists as $row) {
                        $data = array('id' => $row['ID'], 'privacy' => $row['wishlist_privacy'], 'user_id' => $row['user_id'],
                            'session_id' => $row['session_id'], 'name' => wc_clean(stripslashes($row['wishlist_name'] ?? '')),
                            'slug' => $row['wishlist_slug'], 'token' => $row['wishlist_token'], 'is_default' => $row['is_default'],
                            'date_added' => $row['dateadded'], 'expiration' => $row['expiration']);
                        $model['lists'][(int) $row['ID']] = self::canonical_list($data);
                    }
                    foreach ($items as $row) {
                        $data = array('id' => $row['ID'], 'wishlist_id' => $row['wishlist_id'], 'product_id' => $row['prod_id'],
                            'user_id' => $row['user_id'], 'quantity' => $row['quantity'], 'position' => $row['position'],
                            'original_price' => $row['original_price'], 'original_currency' => $row['original_currency'],
                            'on_sale' => $row['on_sale'], 'date_added' => $row['dateadded']);
                        $model['items'][(int) $row['ID']] = self::canonical_item($data, array());
                    }
                    foreach ($meta as $row) {
                        $model['items'][(int) $row['yith_wcwl_item_id']]['meta'][(int) $row['meta_id']] = array('id' => (int) $row['meta_id'],
                            'key' => (string) $row['meta_key'], 'value' => maybe_unserialize($row['meta_value']));
                    }
                }
                if ($expires <= time()) { throw new RuntimeException('native-yith-expiry-unavailable'); }
                return array('ownerTag' => self::evidence_tag($base), 'expires' => $expires, 'model' => $model,
                    'fingerprint' => hash('sha256', serialize(array('lists' => $lists, 'items' => $items, 'meta' => $meta))));
            } finally { $db->rollback(); $current(); }
        });
    }

    /** This reference schema names native YITH tables, without booting YITH. */
    private static function evidence_tables()
    {
        global $wpdb;
        $native = array('lists' => array('yith_wcwl_wishlists', 'yith_wcwl_lists'),
            'items' => array('yith_wcwl_items', 'yith_wcwl'), 'meta' => array('yith_wcwl_itemmeta', 'yith_wcwl_itemmeta'));
        $tables = array();
        foreach ($native as $kind => $definition) {
            $table = $wpdb->prefix . $definition[1];
            if (!preg_match('/\A[A-Za-z0-9_]+\z/D', $table)
                || (isset($wpdb->{$definition[0]}) && $wpdb->{$definition[0]} !== $table)) {
                throw new RuntimeException('native-yith-table-reference-unqualified');
            }
            $tables[$kind] = $table;
        }
        return $tables;
    }

    private static function model_state(array $lists)
    {
        $state = array('lists' => array(), 'items' => array());
        foreach ($lists as $list) {
            if ($list->get_changes()) { throw new RuntimeException('native-yith-model-not-committed'); }
            $data = $list->get_data(); $data['token'] = $list->get_token();
            if (!empty($data['meta_data'])) { throw new RuntimeException('native-yith-model-unavailable'); }
            $state['lists'][$list->get_id()] = self::canonical_list($data);
            foreach ($list->get_items() as $item) {
                foreach (self::$models as $tracked) {
                    if ($tracked instanceof YITH_WCWL_Wishlist_Item && $tracked->get_id() > 0 && $tracked->get_id() === $item->get_id()) { $item = $tracked; }
                }
                if ($item->get_id() < 1 || $item->get_changes()) { throw new RuntimeException('native-yith-model-not-committed'); }
                $meta = array();
                foreach ($item->get_meta_data() as $entry) {
                    $entry = $entry->get_data();
                    $meta[(int) $entry['id']] = array('id' => (int) $entry['id'], 'key' => (string) $entry['key'], 'value' => $entry['value']);
                }
                ksort($meta, SORT_NUMERIC); $state['items'][$item->get_id()] = self::canonical_item($item->get_data(), $meta);
            }
        }
        ksort($state['lists'], SORT_NUMERIC); ksort($state['items'], SORT_NUMERIC); return $state;
    }

    private static function canonical_list(array $data)
    {
        $out = array();
        foreach (array('id', 'privacy', 'user_id', 'is_default') as $key) { $out[$key] = (int) ($data[$key] ?? 0); }
        foreach (array('session_id', 'name', 'slug', 'token') as $key) { $out[$key] = (string) ($data[$key] ?? ''); }
        foreach (array('date_added', 'expiration') as $key) { $out[$key] = self::date_value($data[$key] ?? null); }
        return $out;
    }

    private static function canonical_item(array $data, array $meta)
    {
        $out = array();
        foreach (array('id', 'wishlist_id', 'product_id', 'user_id', 'quantity', 'position', 'on_sale') as $key) { $out[$key] = (int) ($data[$key] ?? 0); }
        $out['original_price'] = wc_format_decimal($data['original_price'] ?? 0);
        $out['original_currency'] = (string) ($data['original_currency'] ?? '');
        $out['date_added'] = self::date_value($data['date_added'] ?? null); $out['meta'] = $meta; return $out;
    }

    private static function date_value($value)
    {
        if (null === $value || '' === $value || false === $value) { return 0; }
        if ($value instanceof DateTimeInterface) { return $value->getTimestamp(); }
        return wc_string_to_datetime($value)->getTimestamp();
    }
    /** Lightweight registration, including CLI/cron; never create a YITH session. */
    public static function register()
    {
        foreach (array('woocommerce_before_data_object_save' => array('save', 2),
            'yith_wcwl_before_delete_wishlist' => array('delete_list', 1),
            'yith_wcwl_before_delete_wishlist_item' => array('delete_item', 1)) as $hook => $definition) {
            $callback = array(__CLASS__, $definition[0]);
            if (false === has_action($hook, $callback)) { add_action($hook, $callback, PHP_INT_MAX, $definition[1]); }
        }
        if (false === has_filter('woocommerce_data_stores', array(__CLASS__, 'data_stores'))) {
            add_filter('woocommerce_data_stores', array(__CLASS__, 'data_stores'), PHP_INT_MAX);
        }
        if (false === has_filter('woocommerce_wishlist_data_store', array(__CLASS__, 'store_selection'))) {
            add_filter('woocommerce_wishlist_data_store', array(__CLASS__, 'store_selection'), PHP_INT_MAX);
        }
        foreach (array('add', 'update', 'delete') as $operation) {
            $hook = $operation . '_yith_wcwl_item_meta';
            $callback = array(__CLASS__, 'add' === $operation ? 'item_metadata' : 'item_metadata_change');
            if (false === has_action($hook, $callback)) { add_action($hook, $callback, PHP_INT_MIN, 'add' === $operation ? 3 : 4); }
        }
    }

    public static function store_selection($store)
    {
        return Ultra_Cache_Varnish_Mutation_Coverage::record_factory($store, 'woocommerce_wishlist_data_store',
            array(__CLASS__, __FUNCTION__), 'Ultra_Cache_YITH_Wishlist_Data_Store');
    }

    /** Genuine pre-SQL metadata actions, after native identical/missing-row early returns. */
    public static function item_metadata($object_id, $key, $value = null)
    {
        if (self::has_observed_item($object_id)) { return; }
        self::observe(static function () use ($object_id) { return self::item((int) $object_id); });
    }

    private static function has_observed_item($object_id)
    {
        if ((int) $object_id < 1) { return false; }
        foreach (self::$models as $model) {
            if ($model instanceof YITH_WCWL_Wishlist_Item && $model->get_id() === (int) $object_id) {
                return true; // Its real before-object-save owner lease stays active through this PHP.
            }
        }
        return false;
    }

    public static function item_metadata_change($meta_ids, $object_id, $key, $value)
    {
        try {
            // Core delete_metadata(delete_all=true) retains the caller's object
            // ID even when selected rows belong to OTHER items. Inspect its
            // real pre-SQL selected PKs before borrowing any existing owner lease.
            $ids = array_values(array_unique(array_filter(array_map('absint', (array) $meta_ids))));
            $table = _get_meta_table('yith_wcwl_item');
            if (!$ids || !is_string($table) || '' === $table) { throw new RuntimeException('native-item-meta-selection-unavailable'); }
            global $wpdb;
            $rows = $wpdb->get_results($wpdb->prepare('SELECT meta_id,yith_wcwl_item_id FROM %i WHERE meta_id IN ('
                . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge(array($table), $ids)), ARRAY_A);
            if ('' !== $wpdb->last_error || !is_array($rows) || count($rows) !== count($ids)) {
                throw new RuntimeException('native-item-meta-selection-unavailable');
            }
            foreach ($rows as $row) {
                self::item_metadata((int) $row['yith_wcwl_item_id'], $key, $value);
            }
        } catch (Throwable $error) {
            try {
                $owner = self::mutation_owner();
                if ($owner) { $owner->decline_body_reuse('wishlist-metadata-owner-unavailable'); }
                Ultra_Cache_WP::record_cache_purge_error('varnish', 'wishlist_metadata_invalidation_failed',
                    'Wishlist metadata invalidation could not identify its owner.', array('stage' => 'wishlist-metadata'));
            } catch (Throwable $ignored) {}
        }
    }

    /** Preserve third-party stores. Loading a read store never opens SQL/RPC. */
    public static function data_stores($stores)
    {
        if (!is_array($stores) || 'YITH_WCWL_Wishlist_Data_Store' !== ($stores['wishlist'] ?? null)
            || !class_exists('YITH_WCWL_Wishlist_Data_Store')) { return $stores; }
        // Do not fatally override a vendor API whose PHP signature has changed.
        foreach (array('assign_to_user' => 2, 'delete_items' => 1, 'delete_expired' => 0, 'update_raw' => 5) as $name => $count) {
            if (!method_exists('YITH_WCWL_Wishlist_Data_Store', $name)) { return $stores; }
            $method = new ReflectionMethod('YITH_WCWL_Wishlist_Data_Store', $name);
            if (!$method->isPublic() || $method->isFinal() || $method->hasReturnType() || count($method->getParameters()) !== $count) { return $stores; }
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->hasType() || $parameter->isPassedByReference()) { return $stores; }
            }
        }
        require_once __DIR__ . '/class-yith-wishlist-data-store.php';
        $stores['wishlist'] = 'Ultra_Cache_YITH_Wishlist_Data_Store';
        return $stores;
    }

    /** Typed native API: fence both real old guest and incoming logged-in owner. */
    public static function assign_to_user($session_id, $user_id)
    {
        self::observe(static function () use ($session_id, $user_id) {
            if (!is_string($session_id) || '' === $session_id || !is_numeric($user_id) || (int) $user_id < 1) {
                throw new RuntimeException('native-yith-assignment-owner-unavailable');
            }
            $rows = self::session_rows($session_id);
            $rows[] = array('user_id' => (int) $user_id);
            return $rows;
        });
    }

    public static function delete_items($wishlist)
    {
        self::observe(static function () use ($wishlist) {
            if (!($wishlist instanceof YITH_WCWL_Wishlist) || $wishlist->get_id() < 1) {
                throw new RuntimeException('native-yith-list-unavailable');
            }
            return self::lists(array($wishlist->get_id()));
        });
    }

    /** Same selector as native expiry cleanup, including each owner's live siblings. */
    public static function delete_expired()
    {
        self::observe(static function () {
            return self::query(static function () {
                global $wpdb;
                $table = self::evidence_tables()['lists'];
                return $wpdb->prepare('SELECT l.user_id,l.session_id,UNIX_TIMESTAMP(MAX(l.expiration)) AS expires FROM %i AS l'
                    . ' WHERE l.user_id IS NULL AND EXISTS (SELECT 1 FROM %i AS e WHERE e.session_id=l.session_id'
                    . ' AND e.user_id IS NULL AND e.expiration<NOW()) GROUP BY l.user_id,l.session_id', $table, $table);
            });
        });
    }

    /** Exact structured Session API arguments, never matching an emitted SQL string. */
    public static function renewal($columns, $values, $conditions, $condition_values)
    {
        if (array('expiration' => 'FROM_UNIXTIME(%d)') !== $columns || array('session_id' => '%s') !== $conditions
            || !is_array($values) || array_keys($values) !== array(0)
            || !is_array($condition_values) || array_keys($condition_values) !== array(0)) { return false; }
        self::observe(static function () use ($values, $condition_values) {
            $session = $condition_values[0]; $expires = $values[0];
            if (!is_string($session) || '' === $session || !is_int($expires) || $expires < 1) {
                throw new RuntimeException('native-yith-renewal-owner-unavailable');
            }
            $rows = self::session_rows($session);
            $rows[] = array('user_id' => 0, 'session_id' => $session, 'expires' => $expires);
            return $rows;
        });
        return true;
    }

    /** Unknown templates cannot supply a known/no-work receipt or invented owner. */
    public static function unqualified_raw()
    {
        self::observe(static function () { throw new RuntimeException('native-yith-raw-owner-unqualified'); });
    }

    private static function session_rows($session)
    {
        return self::query(static function () use ($session) {
            global $wpdb;
            return $wpdb->prepare('SELECT user_id,session_id,UNIX_TIMESTAMP(MAX(expiration)) AS expires FROM %i'
                . ' WHERE session_id=%s GROUP BY user_id,session_id', self::evidence_tables()['lists'], $session);
        });
    }

    public static function save($object, $store)
    {
        if (!($object instanceof YITH_WCWL_Wishlist) && !($object instanceof YITH_WCWL_Wishlist_Item)) { return; }
        self::$models[spl_object_id($object)] = $object;
        self::observe(static function () use ($object) {
            $rows = array();
            if ($object instanceof YITH_WCWL_Wishlist) {
                if ($object->get_id()) { $rows = self::lists(array($object->get_id())); }
                $expires = $object->get_expiration('edit');
                $rows[] = array('user_id' => $object->get_user_id('edit'), 'session_id' => $object->get_session_id('edit'),
                    'expires' => $expires instanceof DateTimeInterface ? $expires->getTimestamp() : 0);
            } else {
                if ($object->get_id()) { $rows = self::item($object->get_id()); }
                $ids = array_unique(array_filter(array($object->get_wishlist_id('edit'), $object->get_origin_wishlist_id())));
                if ($ids) { $rows = array_merge($rows, self::lists($ids)); }
            }
            return $rows;
        });
    }

    public static function delete_list($id) { self::observe(static function () use ($id) { return self::lists(array($id)); }); }
    public static function delete_item($id) { self::observe(static function () use ($id) { return self::item($id); }); }

    private static function observe(callable $facts)
    {
        $owner = self::mutation_owner();
        if (!$owner) { return; }
        try {
            $rows = $facts(); $observed = array();
            foreach ($rows as $row) {
                $id = (int) ($row['user_id'] ?? 0);
                $session = $row['session_id'] ?? '';
                if ($id > 0) {
                    $identity = 'yith-wishlist-user|' . $id;
                    $expires = self::user_expiry($id);
                } elseif (is_string($session) && '' !== $session) {
                    $identity = 'yith-wishlist|' . $session;
                    $expires = (int) ($row['expires'] ?? 0);
                    // This getter validates an already existing cookie and never
                    // invokes YITH's session-creating get_session_id/expiration.
                    if (function_exists('YITH_WCWL_Session')) {
                        $cookie = YITH_WCWL_Session()->get_session_cookie();
                        if (is_array($cookie) && ($cookie['session_id'] ?? null) === $session) {
                            $expires = max($expires, (int) ($cookie['session_expiration'] ?? 0));
                        }
                    }
                } else {
                    // Native create() can assign an owner after its object-save
                    // hook. Do not force its issuer or invent an anonymous owner.
                    $owner->before('', 0); continue;
                }
                if ($expires < 1) { $owner->before($identity, 0); continue; }
                $observed[$identity] = max($expires, $observed[$identity] ?? 0);
            }
            if (!$rows) { $owner->before('', 0); }
            foreach ($observed as $identity => $expires) { $owner->before($identity, $expires); }
        } catch (Throwable $error) {
            // Cache observation must never cancel the provider's own operation.
            try { $owner->before('', 0); } catch (Throwable $ignored) {}
        }
    }

    /** Actual write hooks alone may activate the installed site's native authority. */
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
            return null; // Preserve the provider's native operation on cache outages.
        }
    }

    private static function lists(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        if (!$ids) { return array(); }
        return self::query(static function ($db) use ($ids) {
            global $wpdb;
            if (!isset($wpdb->yith_wcwl_wishlists)) { throw new RuntimeException('native-wishlist-table-unavailable'); }
            return $wpdb->prepare('SELECT user_id,session_id,UNIX_TIMESTAMP(expiration) AS expires FROM %i WHERE ID IN ('
                . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge(array($wpdb->yith_wcwl_wishlists), $ids));
        });
    }

    private static function item($id)
    {
        if (absint($id) < 1) { return array(); }
        return self::query(static function ($db) use ($id) {
            global $wpdb;
            if (!isset($wpdb->yith_wcwl_items, $wpdb->yith_wcwl_wishlists)) { throw new RuntimeException('native-wishlist-table-unavailable'); }
            return $wpdb->prepare('SELECT l.user_id,l.session_id,UNIX_TIMESTAMP(l.expiration) AS expires FROM %i AS l INNER JOIN %i AS i ON i.wishlist_id=l.ID WHERE i.ID=%d',
                $wpdb->yith_wcwl_wishlists, $wpdb->yith_wcwl_items, $id);
        });
    }

    private static function user_expiry($id)
    {
        $rows = self::query(static function ($db) use ($id) {
            global $wpdb;
            return $wpdb->prepare('SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s', $wpdb->usermeta, $id, 'session_tokens');
        });
        $expires = 0;
        foreach ($rows as $row) {
            $tokens = maybe_unserialize($row['meta_value']);
            if (!is_array($tokens)) { return 0; }
            foreach ($tokens as $record) {
                $deadline = is_array($record) ? ($record['expiration'] ?? null) : $record;
                if (!is_int($deadline) || $deadline < 1) { return 0; }
                $expires = max($expires, $deadline);
            }
        }
        return $expires;
    }

    /** Read native committed owner facts without touching the business SQL link. */
    private static function query(callable $statement)
    {
        return Ultra_Cache_SQL_Coordination_Connection::with_connection('yith-wishlist-observation', static function () use ($statement) {
            global $wpdb;
            $db = Ultra_Cache_SQL_Coordination_Connection::database('yith-wishlist-observation');
            $result = @$db->query($wpdb->remove_placeholder_escape($statement($db)));
            if (false === $result) { throw new RuntimeException('native-wishlist-records-unavailable'); }
            $rows = array();
            try { while ($row = $result->fetch_assoc()) { $rows[] = $row; } }
            finally { $result->free(); }
            return $rows;
        });
    }
}
