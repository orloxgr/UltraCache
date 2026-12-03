<?php
/** Fresh native comment queries only while filling our own private fragment. */
defined('ABSPATH') || exit;

final class Ultra_Cache_WordPress_Comment_Query_State
{
    private static $active = false;
    private static $unsupported = false;
    private static $reason = '';
    private static $plans;
    private static $children = array();

    public static function register()
    {
        foreach (array('comments_pre_query' => 'query', 'the_comments' => 'comments', 'found_comments_query' => 'found') as $hook => $method) {
            if (false === has_filter($hook, array(__CLASS__, $method))) { add_filter($hook, array(__CLASS__, $method), PHP_INT_MAX, 2); }
        }
    }

    public static function begin(array $snapshot)
    {
        self::$plans = new SplObjectStorage(); self::$children = array(); self::$unsupported = false; self::$reason = '';
        foreach ($snapshot['comments'] ?? array() as $id => $row) { self::$children[(int) $row['comment_parent']][] = (int) $id; }
        self::$active = true;
    }

    public static function query($result, $query)
    {
        if (!self::$active) { return $result; }
        if (null !== $result || !($query instanceof WP_Comment_Query) || 'WP_Comment_Query' !== get_class($query) || !self::covered()) {
            self::$unsupported = true; self::$reason = 'native-query-observation-unavailable'; return $result;
        }
        // cache_domain is Core's query namespace. Never evict another user's
        // public query entry or replace Core's actual query/filter execution.
        $query->query_vars['cache_domain'] = 'ultracache-private-comments-v1';
        $defaults = (new ReflectionProperty(WP_Comment_Query::class, 'query_var_defaults'))->getValue($query);
        if (!is_array($defaults) || !array_key_exists('cache_domain', $defaults)) { self::$unsupported = true; self::$reason = 'native-query-cache-domain-unavailable'; return $result; }
        $args = wp_array_slice_assoc($query->query_vars, array_keys($defaults));
        $children_hash = md5(serialize($args));
        unset($args['fields'], $args['update_comment_meta_cache'], $args['update_comment_post_cache']);
        $plan = array('key' => 'get_comments:' . md5(serialize($args)), 'childrenHash' => $children_hash,
            'salt' => wp_cache_get_last_changed('comment'), 'childrenKeys' => array());
        self::forget($plan['key'], $plan['salt']);
        self::$plans[$query] = $plan;
        return $result;
    }

    public static function comments($comments, $query)
    {
        if (!self::$active || !self::$plans->contains($query) || empty($query->query_vars['hierarchical'])) { return $comments; }
        $plan = self::$plans[$query]; $parents = array(); $seen = array();
        // Core normalizes parent/hierarchy arguments while compiling the main
        // SQL. Its descendant key uses those FINAL arguments, not the pre-query key.
        $defaults = (new ReflectionProperty(WP_Comment_Query::class, 'query_var_defaults'))->getValue($query);
        $plan['childrenHash'] = md5(serialize(wp_array_slice_assoc($query->query_vars, array_keys($defaults))));
        foreach ((array) $comments as $comment) {
            $id = is_object($comment) ? (int) $comment->comment_ID : (int) $comment;
            if ($id > 0) { $parents[] = $id; }
        }
        // Core's descendant cache is separate from its top-level result. Clear
        // only this private query's reachable parent keys before Core fills it.
        while ($parents) {
            $id = array_pop($parents);
            if (isset($seen[$id])) { continue; } $seen[$id] = true;
            $key = 'get_comment_child_ids:' . $id . ':' . $plan['childrenHash'];
            self::forget($key, $plan['salt']); $plan['childrenKeys'][] = $key;
            foreach (self::$children[$id] ?? array() as $child) { $parents[] = $child; }
        }
        self::$plans[$query] = $plan;
        return $comments;
    }

    public static function found($sql, $query)
    {
        if (self::$active && self::$plans->contains($query)) {
            $plan = self::$plans[$query]; $plan['foundSql'] = $sql; self::$plans[$query] = $plan;
        }
        return $sql;
    }

    public static function finish()
    {
        $queries = array(); $unsupported = self::$unsupported || !self::covered(); self::$active = false;
        if (!self::covered()) { self::$reason = 'native-query-observer-tail-unavailable'; }
        foreach (self::$plans ?? array() as $query) {
            $plan = self::$plans[$query];
            try {
                $cached = self::get($plan['key'], $plan['salt']);
                if (!is_array($cached) || !array_key_exists('comment_ids', $cached)
                    || !array_key_exists('found_comments', $cached) || !is_string($query->request) || '' === $query->request) {
                    $unsupported = true; self::$reason = 'native-query-result-evidence-unavailable'; continue;
                }
                $queries[] = array('sql' => $query->request, 'ids' => $cached['comment_ids'],
                    'count' => !empty($query->query_vars['count']), 'checkFound' => isset($plan['foundSql']),
                    // Core does not execute a found-rows query for an unpaged
                    // result (or an empty result). Its default zero is not the
                    // value of an imaginary SELECT FOUND_ROWS() after our read.
                    'foundSql' => $plan['foundSql'] ?? null, 'found' => (int) $cached['found_comments']);
            } finally {
                self::forget($plan['key'], $plan['salt']);
                foreach ($plan['childrenKeys'] as $key) { self::forget($key, $plan['salt']); }
            }
        }
        self::$plans = null; self::$children = array();
        return array('queries' => $queries, 'unsupported' => $unsupported || self::$unsupported, 'reason' => self::$reason);
    }

    private static function get($key, $salt)
    {
        return function_exists('wp_cache_get_salted') ? wp_cache_get_salted($key, 'comment-queries', $salt)
            : wp_cache_get($key . ':' . $salt, 'comment-queries');
    }

    private static function forget($key, $salt)
    {
        // Core currently exposes salted get/set but no salted delete. A short
        // false sentinel forces its native MISS and expires; no random keys or
        // persistent per-render records are introduced.
        $ok = function_exists('wp_cache_set_salted') ? wp_cache_set_salted($key, false, 'comment-queries', $salt, 1)
            : wp_cache_set($key . ':' . $salt, false, 'comment-queries', 1);
        if (!$ok) { self::$unsupported = true; self::$reason = 'private-query-cache-unavailable'; }
    }

    private static function covered()
    {
        global $wp_filter;
        foreach (array('comments_pre_query' => 'query', 'the_comments' => 'comments', 'found_comments_query' => 'found') as $hook => $method) {
            $last = null;
            foreach ($wp_filter[$hook]->callbacks ?? array() as $callbacks) {
                foreach ($callbacks as $callback) { $last = $callback['function']; }
            }
            if ($last !== array(__CLASS__, $method)) { return false; }
        }
        return true;
    }
}
