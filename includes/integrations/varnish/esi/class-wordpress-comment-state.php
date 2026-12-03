<?php
/** Committed native comment content, separate from a visitor's form identity. */
defined('ABSPATH') || exit;
require_once dirname(__DIR__, 3) . '/storage/class-sql-coordination-connection.php';

final class Ultra_Cache_WordPress_Comment_State
{
    private static $rendered = array();
    private static $snapshots = array();
    private static $references = array();

    /** Native view configuration can change without a comment-table write. */
    public static function register()
    {
        $hooks = array('pre_update_option' => array('option_update', 3), 'add_option' => array('option_add', 2),
            'delete_option' => array('option_delete', 1), 'wp_insert_post_data' => array('post_data', 4),
            'before_delete_post' => array('post_delete', 2), 'add_post_meta' => array('post_meta_add', 3),
            'update_post_meta' => array('post_meta_update', 4), 'delete_post_meta' => array('post_meta_change', 4));
        foreach ($hooks as $hook => $definition) {
            if (false === has_filter($hook, array(__CLASS__, $definition[0]))) {
                add_filter($hook, array(__CLASS__, $definition[0]), PHP_INT_MAX, $definition[1]);
            }
        }
    }

    public static function option_update($value, $name, $old)
    {
        if (in_array($name, self::option_names(), true) && $value !== $old && maybe_serialize($value) !== maybe_serialize($old)) { self::fence(); }
        return $value;
    }
    public static function option_add($name, $value) { if (in_array($name, self::option_names(), true)) { self::fence(); } }
    public static function option_delete($name) { if (in_array($name, self::option_names(), true)) { self::fence(); } }
    public static function post_data($data, $postarr, $raw = array(), $update = false)
    {
        if ($update && !empty($postarr['ID']) && ('publish' === ($data['post_status'] ?? '') || self::public_post($postarr['ID']))) { self::fence((int) $postarr['ID']); }
        return $data;
    }
    public static function post_delete($id, $post = null) { if (self::public_post($id)) { self::fence((int) $id); } }
    public static function post_meta_add($id, $key, $value) { if (self::public_post($id)) { self::fence((int) $id); } }
    public static function post_meta_update($meta_ids, $id, $key, $value) { if (self::public_post($id)) { self::fence((int) $id); } }
    public static function post_meta_change($meta_ids, $id, $key, $value)
    {
        if (!self::connection()) { return; }
        global $wpdb;
        // Core's delete_all selects rows from multiple posts but leaves $id
        // equal to the caller's object ID. The selected primary keys identify
        // the actual dependencies before those rows disappear.
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $meta_ids), static fn($id) => $id > 0)));
        $posts = array();
        foreach (array_chunk($ids, 200) as $chunk) {
            $selected = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT post_id FROM %i WHERE meta_id IN ('
                . implode(',', array_fill(0, count($chunk), '%d')) . ')', array_merge(array($wpdb->postmeta), $chunk)));
            foreach ((array) $selected as $post) { $posts[(int) $post] = true; }
        }
        foreach (array_keys($posts) as $post) { if (self::public_post($post)) { self::fence($post); } }
    }

    private static function public_post($id)
    {
        $post = get_post((int) $id);
        return $post instanceof WP_Post && 'publish' === $post->post_status;
    }

    private static function connection()
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        return !empty($connection['enabled']) && 'http' === ($connection['mode'] ?? null) && !empty($connection['key'])
            && !empty($connection['servers'])
            && Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection) ? $connection : null;
    }

    private static function fence($post = 0)
    {
        try {
            $connection = self::connection();
            if (!$connection) { return; }
            $owner = Ultra_Cache_Varnish_Private_Mutations::current();
            if (!$owner) { $owner = Ultra_Cache_Varnish_Private_Mutations::for_native_write($connection,
                Ultra_Cache_Public_Selection_Registration::scope(), ultracache_varnish_private_reuse_policy()); }
            if (!is_wp_error($owner)) { $owner->before($post > 0 ? 'wordpress-comments-post|' . $post : 'wordpress-comments-content|v1', PHP_INT_MAX); }
        } catch (Throwable $error) { /* Keep the native option/post API's result. */ }
    }

    public static function option_names()
    {
        return array('comment_registration', 'require_name_email', 'show_comments_cookies_opt_in',
            'thread_comments', 'thread_comments_depth', 'default_comments_page', 'page_comments',
            'comments_per_page', 'comment_order', 'close_comments_for_old_posts', 'close_comments_days_old',
            'default_comment_status', 'default_ping_status', 'date_format', 'time_format', 'timezone_string', 'gmt_offset',
            'woocommerce_enable_reviews', 'woocommerce_enable_review_rating', 'woocommerce_review_rating_required',
            'woocommerce_review_rating_verification_required', 'woocommerce_review_rating_verification_label');
    }

    public static function post_tag($post)
    {
        return Ultra_Cache_Varnish_Delivery::private_owner_tag('wordpress-comments-post|' . (int) $post);
    }

    public static function fallback_tag()
    {
        return Ultra_Cache_Varnish_Delivery::private_owner_tag('wordpress-comments-content|v1');
    }

    /** Request-local source evidence for the actual renderer; never persisted. */
    public static function snapshot($post)
    {
        return self::$snapshots[(int) $post] ?? null;
    }

    public static function rendered($post, array $models)
    {
        self::$rendered[(int) $post] = $models;
    }

    public static function capture_evidence($post)
    {
        try {
            $post = (int) $post;
            $snapshot = self::committed($post, self::$rendered[$post]['queries'] ?? array());
            self::$snapshots[$post] = $snapshot;
            if (!self::row_matches($snapshot['post'], get_post($post))) { throw new RuntimeException('comment-post-model-not-committed'); }
            foreach (self::option_names() as $name) {
                $expected = isset($snapshot['options'][$name]) ? maybe_unserialize($snapshot['options'][$name]['option_value']) : null;
                $actual = get_option($name, null);
                if (is_scalar($expected) && is_scalar($actual) ? (string) $expected !== (string) $actual : $expected !== $actual) {
                    throw new RuntimeException('comment-option-model-not-committed');
                }
            }
            $models = self::$rendered[$post] ?? null;
            if (is_array($models)) {
                if (!empty($models['unsupported'])) { throw new RuntimeException('comment-render-model-unqualified'); }
                foreach ($models['comments'] ?? array() as $id => $model) {
                    if (!isset($snapshot['comments'][$id]) || !self::row_matches($snapshot['comments'][$id], $model)) {
                        throw new RuntimeException('comment-model-not-committed');
                    }
                }
                foreach ($models['commentMeta'] ?? array() as $id => $values) {
                    if (!is_array($values) || $values !== ($snapshot['commentMeta'][$id] ?? array())) {
                        throw new RuntimeException('comment-meta-model-not-committed');
                    }
                }
                if (array_key_exists('postMeta', $models) && $models['postMeta'] !== $snapshot['postMeta']) {
                    throw new RuntimeException('comment-post-meta-model-not-committed');
                }
            }
            $reference = array('type' => 'wordpress-comments-post-v1', 'authority' => self::authority(),
                'postId' => $post, 'postTag' => self::opaque(self::post_tag($post)),
                'fallbackTag' => self::opaque(self::fallback_tag()), 'fingerprint' => $snapshot['fingerprint']);
            $result = self::result($reference, $snapshot); self::$references[$post] = $reference;
            return $result;
        } catch (Throwable $error) {
            unset(self::$references[(int) $post], self::$snapshots[(int) $post]);
            return self::unknown($error->getMessage());
        }
    }

    public static function capture_set(array $posts)
    {
        $posts = array_unique(array_map('intval', $posts)); sort($posts, SORT_NUMERIC); $references = array();
        foreach ($posts as $post) {
            if (!isset(self::$references[$post])) { return self::unknown('comment-reference-unqualified'); }
            $references[] = self::$references[$post];
        }
        return $references ? array('known' => true, 'reference' => array('type' => 'wordpress-comments-set-v1', 'posts' => $references))
            : self::unknown('comment-reference-unqualified');
    }

    public static function read_set($reference)
    {
        if (!is_array($reference) || count($reference) !== 2 || 'wordpress-comments-set-v1' !== ($reference['type'] ?? null)
            || !is_array($reference['posts'] ?? null) || !$reference['posts'] || !array_is_list($reference['posts'])) { return self::unknown('comment-reference-unqualified'); }
        $dependencies = array(); $previous = 0;
        foreach ($reference['posts'] as $post) {
            if (!is_array($post) || !is_int($post['postId'] ?? null) || $post['postId'] <= $previous) { return self::unknown('comment-reference-unqualified'); }
            $previous = $post['postId']; $current = self::read_evidence($post);
            if (empty($current['known']) || empty($current['matches'])) { return self::unknown('comment-reference-unqualified'); }
            foreach ($current['dependencies'] as $tag => $generation) {
                if (isset($dependencies[$tag]) && $dependencies[$tag] !== $generation) { return self::unknown('comment-reference-unqualified'); }
                $dependencies[$tag] = $generation;
            }
        }
        return array('known' => true, 'matches' => true, 'dependencies' => $dependencies);
    }

    /** Independent committed reread only; no commenter, template or issuer replay. */
    public static function read_evidence($reference)
    {
        try {
            $fields = array('type', 'authority', 'postId', 'postTag', 'fallbackTag', 'fingerprint');
            if (!is_array($reference) || count($reference) !== count($fields) || array_diff(array_keys($reference), $fields)
                || 'wordpress-comments-post-v1' !== ($reference['type'] ?? null)
                || self::authority() !== ($reference['authority'] ?? null)
                || !is_int($reference['postId'] ?? null) || $reference['postId'] < 1
                || self::opaque(self::post_tag($reference['postId'])) !== ($reference['postTag'] ?? null)
                || self::opaque(self::fallback_tag()) !== ($reference['fallbackTag'] ?? null)
                || !is_string($reference['fingerprint'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $reference['fingerprint'])) {
                throw new RuntimeException('comment-reference-unqualified');
            }
            return self::result($reference, self::committed($reference['postId']));
        } catch (Throwable $error) { return self::unknown($error->getMessage()); }
    }

    private static function result(array $reference, array $snapshot)
    {
        return array('known' => true, 'matches' => hash_equals($reference['fingerprint'], $snapshot['fingerprint']),
            'reference' => $reference, 'fingerprint' => $snapshot['fingerprint'],
            'dependencies' => array($reference['postTag'] => $snapshot['fingerprint'],
                // This is a comments-only mutation fence, not an assertion that
                // every site's comments have the same content. Actual BEGIN and
                // COMMIT each revoke its revision even for a repeated generation.
                $reference['fallbackTag'] => hash('sha256', 'native-comments-content-fence-v1')));
    }

    private static function authority()
    {
        global $wpdb;
        if (!defined('ULTRACACHE_STORAGE_INCARNATION') || '' === ULTRACACHE_STORAGE_INCARNATION) {
            throw new RuntimeException('comment-storage-authority-unavailable');
        }
        return hash('sha256', serialize(array(DB_HOST, DB_NAME, $wpdb->prefix, get_current_blog_id(), ULTRACACHE_STORAGE_INCARNATION)));
    }

    private static function opaque($tag) { return substr($tag, strlen('uc-owner-')); }

    private static function row_matches(array $row, $model)
    {
        $model = is_object($model) ? get_object_vars($model) : $model;
        if (!is_array($model)) { return false; }
        foreach ($row as $key => $value) {
            if (!array_key_exists($key, $model) || !is_scalar($model[$key]) || (string) $model[$key] !== (string) $value) { return false; }
        }
        return true;
    }

    private static function unknown($reason)
    {
        return array('known' => false, 'matches' => false, 'dependencies' => array(), 'reason' =>
            in_array($reason, array('comment-post-model-not-committed', 'comment-option-model-not-committed',
                'comment-model-not-committed', 'comment-meta-model-not-committed', 'comment-post-meta-model-not-committed',
                'comment-render-model-unqualified', 'comment-query-model-not-committed', 'comment-reference-unqualified', 'comment-post-not-public'), true)
                ? $reason : 'comment-content-evidence-unavailable');
    }

    private static function committed($post, array $queries = array())
    {
        if (!is_int($post) || $post < 1) { throw new RuntimeException('comment-reference-unqualified'); }
        return Ultra_Cache_SQL_Coordination_Connection::with_connection('wordpress-comment-evidence', static function () use ($post, $queries) {
            global $wpdb;
            $db = Ultra_Cache_SQL_Coordination_Connection::database('wordpress-comment-evidence');
            if (!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
                || !$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) { throw new RuntimeException('comment-snapshot-unavailable'); }
            $read = static function ($sql) use ($db, $wpdb) {
                $result = $db->query($wpdb->remove_placeholder_escape($sql));
                if (!$result) { throw new RuntimeException('comment-snapshot-read-unavailable'); }
                try { return $result->fetch_all(MYSQLI_ASSOC); } finally { $result->free(); }
            };
            $current = static function () use ($read) {
                $rows = $read('SELECT ' . Ultra_Cache_Storage_Lifecycle::request_write_clause() . ' AS current_storage');
                if ('1' !== (string) ($rows[0]['current_storage'] ?? '')) { throw new RuntimeException('comment-storage-authority-unavailable'); }
            };
            try {
                $current();
                $posts = $read($wpdb->prepare('SELECT * FROM %i WHERE ID=%d', $wpdb->posts, $post));
                $anchor = $posts[0] ?? null;
                if (!is_array($anchor) || 'publish' !== $anchor['post_status'] || '' !== $anchor['post_password']) {
                    throw new RuntimeException('comment-post-not-public');
                }
                // All statuses matter: pending comments are visible to their
                // native commenter. These are indexed reads for ONE post only.
                $comments = $read($wpdb->prepare('SELECT * FROM %i WHERE comment_post_ID=%d ORDER BY comment_ID', $wpdb->comments, $post));
                $meta = $read($wpdb->prepare('SELECT m.* FROM %i m INNER JOIN %i c ON c.comment_ID=m.comment_id WHERE c.comment_post_ID=%d ORDER BY m.meta_id',
                    $wpdb->commentmeta, $wpdb->comments, $post));
                $post_meta = $read($wpdb->prepare('SELECT * FROM %i WHERE post_id=%d ORDER BY meta_id', $wpdb->postmeta, $post));
                $names = self::option_names();
                $options = $read($wpdb->prepare('SELECT option_name,option_value FROM %i WHERE option_name IN ('
                    . implode(',', array_fill(0, count($names), '%s')) . ') ORDER BY option_name', array_merge(array($wpdb->options), $names)));
                $snapshot = array('post' => $anchor, 'comments' => array(), 'commentMeta' => array(), 'postMeta' => array(), 'options' => array(),
                    'fingerprint' => hash('sha256', serialize(array($anchor, $comments, $meta, $post_meta, $options))));
                foreach ($comments as $row) { $snapshot['comments'][(int) $row['comment_ID']] = $row; }
                foreach ($meta as $row) { $snapshot['commentMeta'][(int) $row['comment_id']][$row['meta_key']][] = $row['meta_value']; }
                foreach ($post_meta as $row) { $snapshot['postMeta'][$row['meta_key']][] = $row['meta_value']; }
                foreach ($options as $row) { $snapshot['options'][$row['option_name']] = $row; }
                foreach ($queries as $query) {
                    if (!is_string($query['sql'] ?? null) || !preg_match('/\A\s*SELECT\b/i', $query['sql'])) { throw new RuntimeException('comment-render-model-unqualified'); }
                    $rows = $read($query['sql']); $actual = array_map(static fn($row) => (string) reset($row), $rows);
                    if (!empty($query['count'])) {
                        if (count($actual) !== 1 || !is_numeric($query['ids']) || $actual[0] !== (string) $query['ids']) {
                            throw new RuntimeException('comment-query-model-not-committed');
                        }
                    } elseif (!is_array($query['ids']) || array_map('strval', $query['ids']) !== $actual) {
                        throw new RuntimeException('comment-query-model-not-committed');
                    }
                    if (!empty($query['checkFound'])) {
                        if (!is_string($query['foundSql'] ?? null) || !preg_match('/\A\s*SELECT\b/i', $query['foundSql'])) { throw new RuntimeException('comment-render-model-unqualified'); }
                        $found = $read($query['foundSql']);
                        if (count($found) !== 1 || (int) reset($found[0]) !== $query['found']) { throw new RuntimeException('comment-query-model-not-committed'); }
                    }
                }
                return $snapshot;
            } finally { $db->rollback(); $current(); }
        });
    }
}
