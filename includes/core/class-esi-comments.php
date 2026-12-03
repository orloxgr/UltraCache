<?php
/** Native comment templates through the existing request-owned ESI delivery. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_Comments
{
    const FRAGMENT_ID = 'wordpress-comments-template';
    private static $rendering = false;
    private static $arguments = array();
    private static $templates = array();
    private static $unisolated = false;
    private static $models = array();

    public static function register()
    {
        ultracache_register_varnish_esi_fragment(self::FRAGMENT_ID, array(
            'guest_public' => true,
            'scope' => 'private', 'ttl' => 12 * HOUR_IN_SECONDS, 'cache_claim' => array(__CLASS__, 'cache_claim'),
            'renderer' => array(__CLASS__, 'render'), 'fallback' => '',
            'context_keys' => array('post', 'file', 'separate', 'cpage'), 'needs_main_query' => false,
            'cookie_names' => array(LOGGED_IN_COOKIE), 'cookie_prefixes' => array('comment_author_'),
        ));
        Ultra_Cache_WordPress_Comment_Query_State::register();
    }

    /** Native content evidence and actual form inputs, without a fabricated session. */
    public static function cache_claim(array $context, array $definition)
    {
        $coverage = Ultra_Cache_WordPress_Comment_Mutations::coverage();
        if (empty($coverage['known']) || !self::model_observers_covered()) { return null; }
        $post = get_post(absint($context['post'] ?? 0));
        if (!$post || 'publish' !== $post->post_status || '' !== $post->post_password) { return null; }
        $evidence = Ultra_Cache_WordPress_Comment_State::capture_evidence((int) $post->ID);
        if (empty($evidence['known'])) { return null; }
        if (is_user_logged_in()) {
            $claim = Ultra_Cache_Varnish_Delivery::wordpress_cache_claim($evidence['fingerprint']);
        } elseif (function_exists('WC') && WC() && WC()->session) {
            $claim = Ultra_Cache_WooCommerce_Application_State::cache_claim();
        } else {
            $claim = '' === wp_get_session_token() ? array('identity' => 'wordpress-comments|uid-0',
                'identityState' => 'anonymous', 'generation' => '', 'expires' => PHP_INT_MAX,
                'cookieWork' => array('state' => 'none', 'validUntil' => PHP_INT_MAX)) : null;
        }
        if (!is_array($claim)) { return null; }
        $inputs = $claim['inputs'] ?? Ultra_Cache_Varnish_Delivery::private_inputs();
        $inputs['cookiePrefixes'] = array_values(array_unique(array_merge($inputs['cookiePrefixes'], array('comment_author_'))));
        $claim['inputs'] = $inputs; $claim['identityInputs'] = $inputs;
        $commenter = wp_get_current_commenter();
        $preview = function_exists('wp_get_unapproved_comment_author_email') ? wp_get_unapproved_comment_author_email() : $commenter['comment_author_email'];
        $claim['generation'] = hash('sha256', serialize(array($evidence['fingerprint'], $claim['generation'],
            $commenter, $preview, $context, array_intersect_key($_GET, array('unapproved' => true, 'moderation-hash' => true)))));
        $claim['contentTags'] = array(Ultra_Cache_WordPress_Comment_State::post_tag($post->ID), Ultra_Cache_WordPress_Comment_State::fallback_tag());
        if (!empty($_GET['unapproved']) && !empty($_GET['moderation-hash'])) {
            $comment = get_comment((int) $_GET['unapproved']);
            if ($comment && is_string($_GET['moderation-hash']) && hash_equals($_GET['moderation-hash'], wp_hash($comment->comment_date_gmt))) {
                $expires = strtotime($comment->comment_date_gmt . '+10 minutes');
                if ($expires > time()) { $claim['expires'] = min($claim['expires'], $expires); }
            }
        }
        if (get_option('close_comments_for_old_posts')) {
            $days = (int) get_option('close_comments_days_old');
            $closes = (int) get_post_time('U', true, $post) + $days * DAY_IN_SECONDS;
            if ($days > 0 && $closes > time()) { $claim['expires'] = min($claim['expires'], $closes); }
        }
        if (isset($claim['cookieWork']['validUntil'])) { $claim['cookieWork']['validUntil'] = min($claim['cookieWork']['validUntil'], $claim['expires']); }
        return $claim;
    }

    public static function observe_comment($comment)
    {
        if (self::$rendering && $comment instanceof WP_Comment) { self::$models['comments'][(int) $comment->comment_ID] = get_object_vars($comment); }
        return $comment;
    }

    public static function observe_metadata($value, $object_id, $meta_key, $single, $meta_type = '')
    {
        if (self::$rendering) {
            if (null !== $value) { self::$models['unsupported'] = true; }
            self::$models['metadata'][$meta_type][(int) $object_id] = true;
        }
        return $value;
    }

    public static function observe_comments($comments, $post_id)
    {
        if (self::$rendering) {
            foreach ((array) $comments as $comment) {
                if (!($comment instanceof WP_Comment)) { self::$models['unsupported'] = true; }
                else { self::observe_comment($comment); }
            }
        }
        return $comments;
    }

    private static function model_observers_covered()
    {
        global $wp_filter;
        foreach (array('get_comment' => 'observe_comment', 'comments_array' => 'observe_comments', 'get_comment_metadata' => 'observe_metadata', 'get_post_metadata' => 'observe_metadata') as $hook => $method) {
            $last = null;
            foreach ($wp_filter[$hook]->callbacks ?? array() as $callbacks) {
                foreach ($callbacks as $callback) { $last = $callback['function']; }
            }
            if ($last !== array(__CLASS__, $method)) { return false; }
        }
        return true;
    }

    /** wpDiscuz has additional personal state beyond the native pending list. */
    public static function private_reason()
    {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) { return ''; }
        if (defined('WPDISCUZ_DS') || class_exists('WpdiscuzCore', false)) {
            $commenter = wp_get_current_commenter();
            if (strlen((string) $commenter['comment_author']) > 0) { return 'wpdiscuz-personal-comment-state'; }
        }
        return self::$unisolated ? 'private-comments-without-fragment-delivery' : '';
    }

    private static function enabled()
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get(self::FRAGMENT_ID);
        return !self::$rendering && self::needs_isolation() && $definition && ultracache_varnish_esi_private_definition_is_enabled($definition);
    }

    /** Private cookie choices already bypass lookup; keep ordinary guest caching. */
    private static function needs_isolation()
    {
        // Logged-in pages keep native output under the existing engine policy;
        // its ESI conversion callback is absent on those requests.
        if (ultracache_should_bypass_logged_in_frontend_optimizations()) { return false; }
        $rules = Ultra_Cache_WP::get_settings()['cookie_policy_rules'];
        foreach (array('comment_author_' . COOKIEHASH, 'comment_author_email_' . COOKIEHASH,
            'comment_author_url_' . COOKIEHASH, LOGGED_IN_COOKIE) as $name) {
            $rule = ultracache_cookie_policy_rule_for_name($name, $rules);
            if (($rule['action'] ?? 'shared') !== 'private') { return true; }
        }
        return false;
    }

    /** The shared source queries only approved comments; the child runs native visibility. */
    public static function public_query($args)
    {
        $post = get_post();
        if (self::enabled() && $post && 'publish' === $post->post_status && '' === $post->post_password) {
            unset($args['include_unapproved']);
        }
        return $args;
    }

    /** Capture the actual caller's file argument before theme/plugin selection. */
    public static function remember_argument($template)
    {
        if (!self::$rendering) {
            $root = trailingslashit(get_stylesheet_directory());
            self::$arguments[] = str_starts_with($template, $root) ? '/' . substr($template, strlen($root)) : null;
        }
        return $template;
    }

    /** Wrap the selected file in-place, preserving comment-template local variables. */
    public static function capture_template($template)
    {
        if (self::$rendering) { return $template; }
        $file = array_pop(self::$arguments);
        $post = get_post();
        if (!self::needs_isolation() || !is_string($file) || !$post || 'publish' !== $post->post_status || '' !== $post->post_password
            || is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) { return $template; }
        // Follow the same fallback order as comments_template(), including a
        // child theme with no comments.php and plugin-selected template files.
        $selected = is_file($template) ? $template : trailingslashit(get_template_directory()) . $file;
        if (!is_file($selected)) { $selected = ABSPATH . WPINC . '/theme-compat/comments.php'; }
        self::$templates[] = array('template' => $selected, 'context' => array('post' => $post->ID, 'file' => $file,
            'cpage' => absint(get_query_var('cpage'))));
        return ULTRACACHE_PATH . 'templates/esi-comments-template.php';
    }

    public static function take_template()
    {
        return array_pop(self::$templates);
    }

    public static function markup(array $frame)
    {
        if (self::enabled()) {
            $markup = ultracache_get_varnish_esi_fragment_markup(self::FRAGMENT_ID, $frame['context']);
            if (str_contains($markup, '<!--ultracache-esi-start:v1:')) { return $markup; }
        }
        // An unavailable transport keeps the actual theme/provider template.
        // It cannot publish that personal form/list as a shared page.
        self::$unisolated = true;
        return null;
    }

    /** Re-run the original native API, with its current theme/plugin filters. */
    public static function render(array $context, array $definition)
    {
        $post = get_post(absint($context['post'] ?? 0));
        $file = $context['file'] ?? '';
        if (self::$rendering || !$post || 'publish' !== $post->post_status || '' !== $post->post_password || !is_string($file)
            || !str_starts_with($file, '/') || str_contains($file, "\0")) {
            return new WP_Error('ultracache_esi_comments_context_unavailable', 'The native comment template context is unavailable.');
        }
        $keys = array('wp_query', 'wp_the_query', 'post', 'product', 'id', 'authordata', 'currentday', 'currentmonth',
            'page', 'pages', 'multipage', 'more', 'numpages', 'comment', 'withcomments', 'overridden_cpage', 'user_login', 'user_identity');
        $saved = array();
        foreach ($keys as $key) { $saved[$key] = array(array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null); }
        self::$rendering = true;
        self::$models = array('comments' => array(), 'metadata' => array());
        $snapshot = Ultra_Cache_WordPress_Comment_State::snapshot($post->ID);
        if (is_array($snapshot)) { Ultra_Cache_WordPress_Comment_Query_State::begin($snapshot); }
        try {
            $query = new WP_Query(array('p' => $post->ID, 'post_type' => $post->post_type, 'post_status' => 'publish',
                'no_found_rows' => true, 'ignore_sticky_posts' => true, 'cpage' => absint($context['cpage'] ?? 0)));
            if (!$query->have_posts()) { return new WP_Error('ultracache_esi_comments_post_unavailable', 'The comment post is no longer public.'); }
            $GLOBALS['wp_query'] = $query; $GLOBALS['wp_the_query'] = $query; $query->the_post();
            comments_template($file, !empty($context['separate']));
            if (is_array($snapshot)) {
                $queries = Ultra_Cache_WordPress_Comment_Query_State::finish();
                $models = array_merge(self::$models, $queries);
                $models['unsupported'] = !empty(self::$models['unsupported']) || !empty($queries['unsupported']);
                foreach (array_keys(self::$models['metadata']['comment'] ?? array()) as $id) { $models['commentMeta'][$id] = wp_cache_get($id, 'comment_meta'); }
                if (isset(self::$models['metadata']['post'][$post->ID])) { $models['postMeta'] = wp_cache_get($post->ID, 'post_meta'); }
                Ultra_Cache_WordPress_Comment_State::rendered($post->ID, $models);
                $snapshot = null;
            }
            return '';
        } finally {
            if (is_array($snapshot)) { Ultra_Cache_WordPress_Comment_Query_State::finish(); Ultra_Cache_WordPress_Comment_State::rendered($post->ID, array('unsupported' => true)); }
            foreach ($saved as $key => $value) {
                if ($value[0]) { $GLOBALS[$key] = $value[1]; } else { unset($GLOBALS[$key]); }
            }
            self::$rendering = false;
        }
    }

    /** Public comment changes use the existing post/related-page invalidation. */
    public static function changed($comment_id, $comment = null)
    {
        $comment = $comment instanceof WP_Comment ? $comment : get_comment($comment_id);
        if ($comment && '1' === (string) $comment->comment_approved) {
            Ultra_Cache_Engine::get_instance()->handle_comment_update((int) $comment->comment_post_ID);
        }
    }

    public static function transitioned($new, $old, $comment)
    {
        if ($new !== $old && ($new === 'approved' || $old === 'approved')) {
            Ultra_Cache_Engine::get_instance()->handle_comment_update((int) $comment->comment_post_ID);
        }
    }
}

add_action('wp_loaded', array('Ultra_Cache_ESI_Comments', 'register'), 1);
add_filter('comments_template', array('Ultra_Cache_ESI_Comments', 'remember_argument'), PHP_INT_MIN);
add_filter('comments_template', array('Ultra_Cache_ESI_Comments', 'capture_template'), PHP_INT_MAX);
add_filter('comments_template_query_args', array('Ultra_Cache_ESI_Comments', 'public_query'), PHP_INT_MAX);
add_filter('comments_template_top_level_query_args', array('Ultra_Cache_ESI_Comments', 'public_query'), PHP_INT_MAX);
add_filter('get_comment', array('Ultra_Cache_ESI_Comments', 'observe_comment'), PHP_INT_MAX);
add_filter('comments_array', array('Ultra_Cache_ESI_Comments', 'observe_comments'), PHP_INT_MAX, 2);
add_filter('get_comment_metadata', array('Ultra_Cache_ESI_Comments', 'observe_metadata'), PHP_INT_MAX, 5);
add_filter('get_post_metadata', array('Ultra_Cache_ESI_Comments', 'observe_metadata'), PHP_INT_MAX, 5);
add_action('wp_insert_comment', array('Ultra_Cache_ESI_Comments', 'changed'), 20, 2);
add_action('edit_comment', array('Ultra_Cache_ESI_Comments', 'changed'), 20, 2);
add_action('deleted_comment', array('Ultra_Cache_ESI_Comments', 'changed'), 20, 2);
add_action('transition_comment_status', array('Ultra_Cache_ESI_Comments', 'transitioned'), 20, 3);
