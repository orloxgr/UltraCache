<?php
/** Native YITH wishlist buttons through the existing request-owned private delivery. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_YITH_Wishlist
{
    const FRAGMENT_ID = 'yith-wishlist-button';
    const TABLE_FRAGMENT_ID = 'yith-wishlist-table';
    private static $rendering = false;
    private static $unisolated = false;
    private static $unisolated_table = false;
    private static $shortcodes = array();
    private const OPTIONS = array('label', 'added_label', 'browse_label', 'already_in_label',
        'icon', 'added_icon', 'custom_icon', 'custom_added_icon', 'ajax_loading');
    private const TABLE_OPTIONS = array('per_page', 'current_page', 'pagination', 'no_interactions', 'layout');

    private static function is_document_context()
    {
        // The engine leaves logged-in frontend output native and does not
        // register its ESI conversion pass. Keep the provider's actual HTML.
        return !ultracache_should_bypass_logged_in_frontend_optimizations()
            && !is_admin() && !wp_doing_ajax() && !wp_doing_cron() && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    public static function register()
    {
        if (!class_exists('YITH_WCWL_Add_To_Wishlist_Button')) { return; }
        ultracache_register_varnish_esi_fragment(self::FRAGMENT_ID, array(
            'label' => __('YITH Wishlist button', 'ultracache'), 'delivery_modes' => array('native', 'esi', 'ajax'),
            'native_parts' => array('shortcode' => array('yith_wcwl_add_to_wishlist')),
            'guest_public' => true,
            'scope' => 'private', 'ttl' => Ultra_Cache_WooCommerce_Application_State::cache_ttl(),
            'cache_claim' => array(__CLASS__, 'cache_claim'), 'renderer' => array(__CLASS__, 'render'), 'fallback' => '',
            'context_keys' => array_merge(array('post', 'product', 'is_single'), self::OPTIONS),
            'needs_main_query' => false, 'cookie_names' => array(LOGGED_IN_COOKIE),
            'cookie_prefixes' => array('yith_wcwl_session_'),
        ));
        ultracache_register_varnish_esi_fragment(self::TABLE_FRAGMENT_ID, array(
            'label' => __('YITH Wishlist table', 'ultracache'), 'delivery_modes' => array('native', 'esi', 'ajax'),
            'native_parts' => array('shortcode' => array('yith_wcwl_wishlist')),
            'guest_public' => true,
            'scope' => 'private', 'ttl' => Ultra_Cache_WooCommerce_Application_State::cache_ttl(),
            'cache_claim' => array(__CLASS__, 'cache_claim'), 'renderer' => array(__CLASS__, 'render_table'), 'fallback' => '',
            'context_keys' => array_merge(array('post', 'page'), self::TABLE_OPTIONS),
            'needs_main_query' => false, 'cookie_names' => array(LOGGED_IN_COOKIE),
            'cookie_prefixes' => array('yith_wcwl_session_'),
        ));
        // The native inline region also needs a storage decision when ESI is
        // OFF. Run before the ordinary cache callback, not only in its ESI pass.
        add_filter('wp_template_enhancement_output_buffer', array(__CLASS__, 'prepare'), 99);
        add_action('wp_enqueue_scripts', array(Ultra_Cache_Engine::get_instance(), 'enqueue_yith_wishlist_fragment_runtime'), 20);
    }

    public static function ajax_selected()
    {
        foreach (array(self::FRAGMENT_ID, self::TABLE_FRAGMENT_ID) as $id) {
            $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($id);
            if ($definition && 'ajax' === ultracache_fragment_delivery_mode($definition)) { return true; }
        }
        return false;
    }

    /** Keep the provider's actual registered/enqueued script dependencies and lanes. */
    public static function frontend_script_dependencies()
    {
        $dependencies = array();
        foreach (array('yith-wcwl-add-to-wishlist', 'jquery-yith-wcwl', 'jquery-yith-wcwl-user') as $handle) {
            if (wp_script_is($handle, 'enqueued')) { $dependencies[] = $handle; }
        }
        return $dependencies;
    }

    /** Validate the provider's actual identity without creating a wishlist/session. */
    public static function cache_claim(array $context = array())
    {
        if (!function_exists('YITH_WCWL_Session') || !class_exists('YITH_WCWL_Wishlist_Factory')) { return null; }
        $session = YITH_WCWL_Session();
        $cookie_name = is_callable(array($session, 'get_session_cookie_name')) ? $session->get_session_cookie_name() : null;
        $inputs = is_string($cookie_name) && '' !== $cookie_name
            ? Ultra_Cache_Varnish_Delivery::private_inputs(array(LOGGED_IN_COOKIE, $cookie_name)) : null;
        if (is_user_logged_in()) {
            $claim = Ultra_Cache_Varnish_Delivery::wordpress_cache_claim('pending');
            if (is_array($claim)) {
                // Wishlist mutations have their own shared dependency; native
                // authentication remains the separate inherited user-wide tag.
                $base = 'yith-wishlist-user|' . get_current_user_id();
                $claim['identity'] = $base . '|' . $claim['identity'];
                $claim['tags'] = array_merge(array(Ultra_Cache_Varnish_Delivery::private_owner_tag($base)), $claim['tags']);
            }
            $query = array('user_id' => get_current_user_id(), 'session_id' => false);
        } else {
            $cookie = $session->get_session_cookie(); // Native provider HMAC validation.
            $id = $session->maybe_get_session_id(); // Never the session-creating getter.
            if (!is_array($cookie)) {
                // A newly created identity belongs to the current response;
                // its cookie has not yet returned as an authenticated input.
                if ($id) { return null; }
                return array('identity' => 'yith-wishlist|uid-0',
                    'identityState' => 'anonymous',
                    'generation' => hash('sha256', 'no-native-wishlist-session'), 'expires' => PHP_INT_MAX,
                    'contentTags' => Ultra_Cache_WooCommerce_Product_Mutations::content_tags(array($context['product'] ?? 0)),
                    'cookieWork' => array('state' => 'none', 'validUntil' => PHP_INT_MAX),
                    'inputs' => $inputs, 'identityInputs' => $inputs);
            }
            if (!is_string($cookie['session_id'] ?? null) || '' === $cookie['session_id']
                || !hash_equals((string) $id, $cookie['session_id'])) { return null; }
            $expires = min((int) ($cookie['session_expiration'] ?? 0), (int) ($cookie['session_expiring'] ?? 0));
            if ($expires <= time()) { return null; }
            $claim = array('identity' => 'yith-wishlist|' . $id, 'identityState' => 'personal', 'generation' => 'pending', 'expires' => $expires,
                'cookieWork' => array('state' => 'none', 'validUntil' => $expires));
            $query = array('user_id' => false, 'session_id' => $id);
        }
        if (!is_array($claim)) { return null; }
        $claim['inputs'] = $inputs;
        $claim['identityInputs'] = $claim['inputs'];
        $lists = YITH_WCWL_Wishlist_Factory::get_wishlists($query);
        if (!is_array($lists)) { return null; }
        $state = array(); $products = array($context['product'] ?? 0);
        foreach ($lists as $list) {
            if (!($list instanceof YITH_WCWL_Wishlist)) { return null; }
            $items = array();
            foreach ($list->get_items() as $item) {
                if (!($item instanceof YITH_WCWL_Wishlist_Item)) { return null; }
                $items[$item->get_id()] = $item->get_data();
                $products[] = $items[$item->get_id()]['product_id'] ?? 0;
            }
            $state[$list->get_id()] = array($list->get_data(), $items);
        }
        $claim['generation'] = hash('sha256', serialize($state));
        $claim['contentTags'] = Ultra_Cache_WooCommerce_Product_Mutations::content_tags($products);
        return $claim;
    }

    public static function private_reason()
    {
        if (!class_exists('YITH_WCWL_Add_To_Wishlist_Button') || !self::is_document_context()) { return ''; }
        // This is the provider's actual personal page, not a guessed URL or cookie veto.
        if (function_exists('yith_wcwl_is_wishlist_page') && yith_wcwl_is_wishlist_page()) { return 'yith-personal-wishlist-page'; }
        if (self::$unisolated_table) { return 'yith-wishlist-table-without-fragment-delivery'; }
        return self::$unisolated ? 'yith-wishlist-button-without-fragment-delivery' : '';
    }

    private static function native_region($html, $fragment)
    {
        if (self::TABLE_FRAGMENT_ID === $fragment) { self::$unisolated_table = true; }
        else { self::$unisolated = true; }
        return $html;
    }

    private static function markup($html, array $context, $fragment = self::FRAGMENT_ID)
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($fragment);
        if (!$definition || !ultracache_fragment_definition_is_enabled($definition)) {
            return self::native_region($html, $fragment);
        }
        $markup = ultracache_get_varnish_esi_fragment_markup($fragment, $context);
        if (!str_contains($markup, '<!--ultracache-esi-start:v1:')) {
            return self::native_region($html, $fragment);
        }
        return $markup;
    }

    /** Isolate a current-visitor wishlist embedded by the native shortcode/block/widget. */
    public static function table_shortcode($html, $tag, $atts)
    {
        if ('yith_wcwl_wishlist' !== $tag || self::$rendering || !self::is_document_context()
            || Ultra_Cache_Varnish_Delivery::is_preparing() || !class_exists('YITH_WCWL_Shortcode')
            || (function_exists('yith_wcwl_is_wishlist_page') && yith_wcwl_is_wishlist_page())) { return $html; }
        $atts = is_array($atts) ? $atts : array();
        // A supplied/route-selected wishlist token is not public placement data.
        // Preserve that native output; never serialize the token into a parent.
        if (!empty($atts['wishlist_id']) || !empty($atts['action_params']) || get_query_var('wishlist_id')
            || get_query_var(YITH_WCWL()->wishlist_param)
            || array_diff(array_keys($atts), array_merge(self::TABLE_OPTIONS, array('wishlist_id', 'action_params')))) {
            return self::native_region($html, self::TABLE_FRAGMENT_ID);
        }
        $post = get_queried_object();
        $context = array('post' => $post instanceof WP_Post ? (int) $post->ID : 0,
            'page' => max(1, (int) get_query_var('paged')));
        foreach (self::TABLE_OPTIONS as $key) {
            if (isset($atts[$key])) {
                if (!is_scalar($atts[$key])) { return self::native_region($html, self::TABLE_FRAGMENT_ID); }
                $context[$key] = $atts[$key];
            }
        }
        return self::markup($html, $context, self::TABLE_FRAGMENT_ID);
    }

    /** Real provider rendering and identity, with only public caller options in context. */
    public static function render_table(array $context)
    {
        if (self::$rendering || !class_exists('YITH_WCWL_Shortcode')) {
            return new WP_Error('ultracache_yith_unavailable', 'The native wishlist table is unavailable.');
        }
        $keys = array('wp_query', 'wp_the_query', 'post', 'product', 'id', 'authordata',
            'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages',
            'yith_wcwl_is_wishlist', 'yith_wcwl_wishlist_token');
        $saved = array();
        foreach ($keys as $key) { $saved[$key] = array(array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null); }
        self::$rendering = true;
        try {
            $query = new WP_Query();
            $post_id = absint($context['post'] ?? 0);
            if ($post_id) {
                $post = get_post($post_id);
                if (!$post || 'publish' !== $post->post_status || '' !== $post->post_password) {
                    return new WP_Error('ultracache_yith_context_unavailable', 'The wishlist placement is no longer public.');
                }
                $query->query(array('p' => $post_id, 'post_type' => $post->post_type, 'post_status' => 'publish',
                    'no_found_rows' => true, 'ignore_sticky_posts' => true));
                if (!$query->have_posts()) { return new WP_Error('ultracache_yith_context_unavailable', 'The wishlist placement is unavailable.'); }
            }
            $query->set('paged', max(1, (int) ($context['page'] ?? 1)));
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = $query;
            if ($query->have_posts()) { $query->the_post(); }
            $args = array();
            foreach (self::TABLE_OPTIONS as $key) { if (isset($context[$key])) { $args[$key] = $context[$key]; } }
            return YITH_WCWL_Shortcode::wishlist($args);
        } finally {
            foreach ($saved as $key => $state) {
                if ($state[0]) { $GLOBALS[$key] = $state[1]; } else { unset($GLOBALS[$key]); }
            }
            self::$rendering = false;
        }
    }

    private static function context($product, $single)
    {
        $post = get_queried_object();
        return array('post' => $post instanceof WP_Post ? (int) $post->ID : 0,
            'product' => absint($product), 'is_single' => (bool) $single);
    }

    /** Modern YITH emits empty React containers, with private exists/kind among its attributes. */
    public static function prepare($html)
    {
        if (self::$rendering || !self::is_document_context() || Ultra_Cache_Varnish_Delivery::is_preparing()
            || !class_exists('YITH_WCWL_Add_To_Wishlist_Button') || !is_string($html)
            || !str_contains($html, 'yith-add-to-wishlist-button-block')) { return $html; }
        $changes = array();
        foreach (ultracache_scan_raw_html_tags($html, array('div')) as $tag) {
            if ($tag['closing']) { continue; }
            $processor = new WP_HTML_Tag_Processor($tag['raw']);
            if (!$processor->next_tag() || !$processor->has_class('yith-add-to-wishlist-button-block')) { continue; }
            if (array_diff(preg_split('/\s+/', trim((string) $processor->get_attribute('class'))),
                    array('yith-add-to-wishlist-button-block', 'yith-add-to-wishlist-button-block--single'))
                || array_diff($processor->get_attribute_names_with_prefix(''), array('class', 'data-product-id', 'data-attributes'))) {
                // Do not discard a caller's extra wrapper classes/attributes.
                self::$unisolated = true; continue;
            }
            $end = $tag['end'];
            // Only the native empty component is replaceable. Keep custom contents intact.
            if (!preg_match('~\G\s*</div\s*>~i', $html, $closing, 0, $end)) {
                self::$unisolated = true; continue;
            }
            $attrs = json_decode((string) $processor->get_attribute('data-attributes'), true);
            $product = $processor->get_attribute('data-product-id');
            if (!is_array($attrs) || !is_string($product) || !ctype_digit($product) || (int) $product <= 0) {
                self::$unisolated = true; continue;
            }
            $context = self::context($product, !empty($attrs['is_single']));
            foreach (array('add_label' => 'label', 'added_label' => 'added_label', 'browse_label' => 'browse_label',
                'already_in_label' => 'already_in_label', 'icon' => 'icon', 'added_icon' => 'added_icon') as $source => $target) {
                if (isset($attrs[$source]) && is_string($attrs[$source])) { $context[$target] = $attrs[$source]; }
            }
            // No exists/kind, wishlist object/token, cookie or personal fallback enters the parent.
            $length = $end + strlen($closing[0]) - $tag['offset'];
            $original = substr($html, $tag['offset'], $length);
            $changes[] = array($tag['offset'], $length, self::markup($original, $context));
        }
        foreach (array_reverse($changes) as $change) { $html = substr_replace($html, $change[2], $change[0], $change[1]); }
        return $html;
    }

    /** The legacy provider's automatic button uses this same native shortcode. */
    public static function before_shortcode($output, $tag, $atts)
    {
        if (false !== $output || self::$rendering || !self::is_document_context() || 'yith_wcwl_add_to_wishlist' !== $tag
            || !class_exists('YITH_WCWL_Add_To_Wishlist_Button')
            || 'php-templates' !== YITH_WCWL_Add_To_Wishlist_Button::get_rendering_method()) { return $output; }
        self::$shortcodes[] = is_array($atts) ? $atts : array();
        return $output;
    }

    public static function after_shortcode($output, $tag)
    {
        if (self::$rendering || 'yith_wcwl_add_to_wishlist' !== $tag || !self::$shortcodes) { return $output; }
        $atts = array_pop(self::$shortcodes);
        $button = YITH_WCWL_Add_To_Wishlist_Button::get($atts);
        $context = self::context($button->get_product_id(), $button->get_is_single());
        foreach (self::OPTIONS as $key) {
            if (isset($atts[$key]) && (is_string($atts[$key]) || is_bool($atts[$key]))) { $context[$key] = $atts[$key]; }
        }
        return self::markup($output, $context);
    }

    /** Direct legacy renders without caller arguments remain native and private. */
    public static function legacy_output($html)
    {
        if (!self::$rendering && !self::$shortcodes && self::is_document_context()) { self::$unisolated = true; }
        return $html;
    }

    public static function render(array $context)
    {
        if (self::$rendering || !class_exists('YITH_WCWL_Add_To_Wishlist_Button')) {
            return new WP_Error('ultracache_yith_unavailable', 'The native wishlist button is unavailable.');
        }
        $product = wc_get_product(absint($context['product'] ?? 0));
        if (!$product || 'publish' !== $product->get_status() || '' !== get_post_field('post_password', $product->get_id())) {
            return new WP_Error('ultracache_yith_product_unavailable', 'The wishlist product is no longer public.');
        }
        $keys = array('wp_query', 'wp_the_query', 'post', 'product', 'id', 'authordata',
            'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages');
        $saved = array();
        foreach ($keys as $key) { $saved[$key] = array(array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null); }
        self::$rendering = true;
        try {
            $post_id = absint($context['post'] ?? 0);
            $query = new WP_Query();
            if ($post_id) {
                $post = get_post($post_id);
                if (!$post || 'publish' !== $post->post_status || '' !== $post->post_password) {
                    return new WP_Error('ultracache_yith_context_unavailable', 'The wishlist parent is no longer public.');
                }
                $query->query(array('p' => $post_id, 'post_type' => $post->post_type, 'post_status' => 'publish',
                    'no_found_rows' => true, 'ignore_sticky_posts' => true));
                if (!$query->have_posts()) {
                    return new WP_Error('ultracache_yith_context_unavailable', 'The native wishlist parent query could not be resolved.');
                }
            }
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = $query;
            if ($query->have_posts()) { $query->the_post(); }
            $GLOBALS['product'] = $product;
            $args = array('product_id' => $product->get_id(), 'is_single' => !empty($context['is_single']));
            foreach (self::OPTIONS as $key) { if (isset($context[$key])) { $args[$key] = $context[$key]; } }
            // Native code reads the actual current visitor's wishlist and creates its own state/URLs.
            return YITH_WCWL_Add_To_Wishlist_Button::get($args)->render(true);
        } finally {
            foreach ($saved as $key => $state) {
                if ($state[0]) { $GLOBALS[$key] = $state[1]; } else { unset($GLOBALS[$key]); }
            }
            self::$rendering = false;
        }
    }
}

add_action('wp_loaded', array('Ultra_Cache_ESI_YITH_Wishlist', 'register'), 1);
add_filter('pre_do_shortcode_tag', array('Ultra_Cache_ESI_YITH_Wishlist', 'before_shortcode'), PHP_INT_MAX, 3);
add_filter('do_shortcode_tag', array('Ultra_Cache_ESI_YITH_Wishlist', 'after_shortcode'), PHP_INT_MAX, 2);
add_filter('do_shortcode_tag', array('Ultra_Cache_ESI_YITH_Wishlist', 'table_shortcode'), PHP_INT_MAX, 3);
add_filter('yith_wcwl_add_to_wishlist_button_html', array('Ultra_Cache_ESI_YITH_Wishlist', 'legacy_output'), PHP_INT_MAX);
