<?php
/**
 * Native WordPress widgets delivered through the shared signed fragment registry.
 *
 * A parent carries widget/sidebar/post identifiers, never a visitor's rendered
 * widget, instance settings or personalized wrapper arguments. WordPress reads
 * the current instance and runs its own sidebar/display filters in the child.
 *
 * @package UltraCache
 */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_Widgets
{
    private static $profiles = array();
    private static $rendering = false;
    private static $unisolated_private_widget = false;

    /** A declared personal widget rendered inline cannot enter shared HTML. */
    public static function private_reason()
    {
        return self::$unisolated_private_widget ? 'private-widget-without-fragment-delivery' : '';
    }

    private static function native_instance($instance, array $definition)
    {
        if ('private' === $definition['scope'] && (($definition['scope_source'] ?? '') === 'operator' || empty($definition['auto_discovered'])
            || 'native' !== ultracache_fragment_delivery_mode($definition))) { self::$unisolated_private_widget = true; }
        return $instance;
    }

    /** Register a native widget adapter using the existing fragment definition API. */
    public static function register($widget_class, array $definition)
    {
        if (!is_string($widget_class) || !is_subclass_of($widget_class, 'WP_Widget')) {
            return new WP_Error('ultracache_esi_widget_class_invalid', 'The ESI widget must be a registered WordPress widget class.');
        }
        if (isset(self::$profiles[$widget_class])) {
            return new WP_Error('ultracache_esi_widget_already_registered', 'The ESI widget adapter is already registered.');
        }
        $id = 'wordpress-widget-' . hash('sha256', $widget_class);
        $args = array_merge($definition, array(
            'renderer' => array(__CLASS__, 'render'),
            'fallback' => '',
            'context_keys' => array('widget', 'sidebar', 'post', 'page_uri'),
            'needs_main_query' => false,
        ));
        $result = ultracache_register_varnish_esi_fragment($id, $args);
        if (is_wp_error($result)) { return $result; }
        self::$profiles[$widget_class] = $id;
        return true;
    }

    /** Woo's existing widget uses its real viewed-products cookie and native tracking. */
    public static function register_defaults()
    {
        if (!isset(self::$profiles['WC_Widget_Recently_Viewed']) && class_exists('WC_Widget_Recently_Viewed')) {
            $result = self::register('WC_Widget_Recently_Viewed', array(
                'label' => __('WooCommerce recently viewed products', 'ultracache'),
                'delivery_modes' => array('native', 'esi', 'ajax'),
                'native_parts' => array('widget' => array('WC_Widget_Recently_Viewed')),
                'scope' => 'private',
                'ttl' => 0,
                'cookie_names' => array('woocommerce_recently_viewed'),
            ));
            if (is_wp_error($result)) { do_action('ultracache_esi_widget_registration_error', $result); }
        }
    }

    /** Declare only this adapter's known native cookie when the VCL supports it. */
    public static function transport_names(array $names, array $definition)
    {
        if (($definition['id'] ?? '') === (self::$profiles['WC_Widget_Recently_Viewed'] ?? null)
            && ultracache_varnish_esi_extended_cookie_transport_is_declared()) {
            $names[] = 'woocommerce_recently_viewed';
        }
        return array_values(array_unique($names));
    }

    /** Keep native rendering intact unless the actual signed transport is available. */
    public static function prepare($instance, $widget, $args)
    {
        if (false === $instance || self::$rendering || empty(self::$profiles) || !($widget instanceof WP_Widget)
            || !is_array($args) || !is_array($instance)) { return $instance; }
        $class = get_class($widget);
        if (!isset(self::$profiles[$class]) || ultracache_should_bypass_logged_in_frontend_optimizations() || is_admin()
            || wp_doing_ajax() || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST)) { return $instance; }
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get(self::$profiles[$class]);
        if (!$definition) { return $instance; }
        if (!ultracache_fragment_definition_is_enabled($definition)) { return self::native_instance($instance, $definition); }

        // the_widget() can supply arbitrary inline instances and wrappers. Do
        // not serialize those into a shared parent or substitute sidebar data.
        $widget_id = isset($args['widget_id']) ? (string) $args['widget_id'] : '';
        $sidebar_id = isset($args['id']) ? (string) $args['id'] : '';
        if (!self::find_widget($widget_id, $sidebar_id, $class)) { return self::native_instance($instance, $definition); }
        $object = get_queried_object();
        $context = array('widget' => $widget_id, 'sidebar' => $sidebar_id, 'page_uri' => ultracache_esi_parent_request_uri(),
            'post' => $object instanceof WP_Post ? (int) $object->ID : 0);
        $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
        $token = $registry->create_context_token($definition['id'], $context);
        if (is_wp_error($token)) {
            do_action('ultracache_esi_widget_context_error', $token);
            return self::native_instance($instance, $definition);
        }
        // Use the framework's native buffering/availability checks. Its private
        // fallback is static, so no personalized widget HTML enters the parent.
        $markup = ultracache_get_varnish_esi_fragment_markup($definition['id'], $context);
        if (!str_contains($markup, '<!--ultracache-esi-start:v1:' . $token . '-->')) { return self::native_instance($instance, $definition); }
        echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing signed ESI markup, not widget input.
        return false;
    }

    /** Resolve only the currently registered, assigned native widget callback. */
    private static function find_widget($widget_id, $sidebar_id, $class)
    {
        global $wp_registered_widgets, $wp_registered_sidebars;
        if ('' === $widget_id || '' === $sidebar_id || !isset($wp_registered_sidebars[$sidebar_id])
            || !isset($wp_registered_widgets[$widget_id]['callback'])) { return null; }
        $callback = $wp_registered_widgets[$widget_id]['callback'];
        $widget = is_array($callback) ? ($callback[0] ?? null) : null;
        if (!($widget instanceof WP_Widget) || get_class($widget) !== $class) { return null; }
        $sidebars = wp_get_sidebars_widgets();
        return in_array($widget_id, (array) ($sidebars[$sidebar_id] ?? array()), true) ? $widget : null;
    }

    /** Render the actual current WordPress instance under its public post context. */
    public static function render(array $context, array $definition)
    {
        return ultracache_esi_with_parent_request($context['page_uri'] ?? '', static fn() => self::render_native($context, $definition));
    }

    private static function render_native(array $context, array $definition)
    {
        $class = array_search($definition['id'] ?? '', self::$profiles, true);
        if (false === $class || self::$rendering
            || !self::find_widget((string) ($context['widget'] ?? ''), (string) ($context['sidebar'] ?? ''), $class)) {
            return new WP_Error('ultracache_esi_widget_unavailable', 'The signed widget is no longer registered in this sidebar.');
        }
        // WP_Query::the_post() sets these native template globals. Preserve
        // absence as well as value when restoring the surrounding request.
        $keys = array('wp_query', 'wp_the_query', 'post', 'product', 'id', 'authordata',
            'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages');
        $saved = array();
        foreach ($keys as $key) { $saved[$key] = array(array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null); }
        $post_id = absint($context['post'] ?? 0);
        self::$rendering = true;
        try {
            if ($post_id > 0) {
                $post = get_post($post_id);
                if (!$post || 'publish' !== $post->post_status) {
                    return new WP_Error('ultracache_esi_widget_post_unavailable', 'The signed widget post context is no longer public.');
                }
                $query = new WP_Query(array('p' => $post_id, 'post_type' => $post->post_type,
                    'post_status' => 'publish', 'no_found_rows' => true, 'ignore_sticky_posts' => true));
                if (!$query->have_posts()) {
                    return new WP_Error('ultracache_esi_widget_post_unavailable', 'The signed widget post context could not be loaded.');
                }
                $GLOBALS['wp_query'] = $query;
                $GLOBALS['wp_the_query'] = $query;
                $query->the_post();
                if ('WC_Widget_Recently_Viewed' === $class && function_exists('wc_track_product_view')
                    && (!Ultra_Cache_Varnish_Delivery::is_preparing() || Ultra_Cache_Varnish_Delivery::is_fragment_operation())) {
                    // Let Woo issue its own cookie. The endpoint/proxy cookie
                    // delivery contract is qualified separately in #956; never
                    // manufacture or write a tracking cookie here ourselves.
                    // ESI preparation already ran template_redirect. The Ajax
                    // operation serves before that hook's ordinary providers,
                    // so its restored product route still needs native tracking.
                    wc_track_product_view();
                }
            }
            return wp_render_widget((string) $context['widget'], (string) $context['sidebar']);
        } finally {
            foreach ($saved as $key => $state) {
                if ($state[0]) { $GLOBALS[$key] = $state[1]; }
                else { unset($GLOBALS[$key]); }
            }
            self::$rendering = false;
        }
    }
}

add_action('wp_loaded', array('Ultra_Cache_ESI_Widgets', 'register_defaults'), 1);
add_filter('widget_display_callback', array('Ultra_Cache_ESI_Widgets', 'prepare'), PHP_INT_MAX, 3);
add_filter('ultracache_esi_private_transport_cookie_names', array('Ultra_Cache_ESI_Widgets', 'transport_names'), 10, 2);
