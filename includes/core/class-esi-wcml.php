<?php
/** WCML owns its one-shot cart refresh; the existing private region owns delivery. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_WCML
{
    const FRAGMENT_ID = 'woocommerce-multilingual-cart-fragments-reset';
    private static $callback = null;
    private static $unisolated = false;

    private static function document_context()
    {
        return !ultracache_should_bypass_logged_in_frontend_optimizations()
            && !is_admin() && !wp_doing_ajax() && !wp_doing_cron() && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    public static function register()
    {
        global $woocommerce_wpml;
        if (!function_exists('wcml_is_multi_currency_on') || !wcml_is_multi_currency_on()
            || !is_object($woocommerce_wpml) || !is_callable(array($woocommerce_wpml, 'get_multi_currency'))) { return; }
        $callback = array($woocommerce_wpml->get_multi_currency(), 'maybe_reset_cart_fragments');
        $priority = has_action('wp_footer', $callback);
        if (false === $priority || !is_callable($callback)) { return; }
        self::$callback = $callback;
        remove_action('wp_footer', $callback, $priority);
        add_action('wp_footer', array(__CLASS__, 'output'), $priority);
        ultracache_register_varnish_esi_fragment(self::FRAGMENT_ID, array('scope' => 'private', 'ttl' => 0,
            'renderer' => array(__CLASS__, 'render'), 'fallback' => '', 'context_keys' => array(),
            'needs_main_query' => false, 'cookie_prefixes' => array('wp_woocommerce_session_')));
    }

    private static function enabled()
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get(self::FRAGMENT_ID);
        return $definition && ultracache_varnish_esi_private_definition_is_enabled($definition);
    }

    public static function private_reason()
    {
        if (!self::document_context() || !self::$callback) { return ''; }
        if (self::$unisolated) { return 'wcml-native-cart-fragments-reset'; }
        return !self::enabled() && function_exists('wcml_user_store_get') && wcml_user_store_get('client_currency_switched')
            ? 'wcml-native-cart-fragments-reset' : '';
    }

    public static function output()
    {
        if (self::document_context() && self::enabled()) {
            $markup = ultracache_get_varnish_esi_fragment_markup(self::FRAGMENT_ID);
            if (str_contains($markup, '<!--ultracache-esi-start:v1:')) {
                echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing signed fragment markup.
                return;
            }
        }
        if (self::$callback) {
            ob_start();
            try { call_user_func(self::$callback); $html = ob_get_contents(); }
            finally { ob_end_clean(); }
            if ('' !== $html && self::document_context()) { self::$unisolated = true; }
            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Unchanged native provider output.
        }
    }

    public static function render(array $context, array $definition)
    {
        if (!self::$callback) { return new WP_Error('ultracache_wcml_provider', 'The native WCML cart refresh callback is unavailable.'); }
        call_user_func(self::$callback);
        return '';
    }
}

add_action('wp_loaded', array('Ultra_Cache_ESI_WCML', 'register'), 1);
