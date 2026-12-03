<?php
/** Native User Switching return links through request-owned private fragments. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_User_Switching
{
    const FRAGMENT_ID = 'wordpress-user-switching-return';
    private static $callbacks = array();
    private static $unisolated = false;

    private static function document_context()
    {
        return !ultracache_should_bypass_logged_in_frontend_optimizations()
            && !is_admin() && !wp_doing_ajax() && !wp_doing_cron() && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    public static function register()
    {
        if (!class_exists('user_switching') || !is_callable(array('user_switching', 'get_instance'))
            || !defined('USER_SWITCHING_OLDUSER_COOKIE')) { return; }
        $provider = user_switching::get_instance();
        foreach (array('footer' => 'wp_footer', 'meta' => 'wp_meta') as $slot => $hook) {
            $callback = array($provider, 'action_' . $hook);
            $priority = has_action($hook, $callback);
            if (false === $priority) { continue; }
            self::$callbacks[$slot] = $callback;
            remove_action($hook, $callback, $priority);
            add_action($hook, static function () use ($slot) { self::output($slot); }, $priority);
        }
        ultracache_register_varnish_esi_fragment(self::FRAGMENT_ID, array(
            // A verified guest fill can use the provider's actual anonymous
            // output. Switched visitors still use the private, uncached region.
            'guest_public' => true,
            'guest_inputs' => array(__CLASS__, 'guest_inputs'),
            'scope' => 'private', 'ttl' => 0, 'renderer' => array(__CLASS__, 'render'), 'fallback' => '',
            'context_keys' => array('slot', 'meta'), 'needs_main_query' => false,
            'cookie_names' => array(LOGGED_IN_COOKIE, USER_SWITCHING_COOKIE,
                USER_SWITCHING_SECURE_COOKIE, USER_SWITCHING_OLDUSER_COOKIE),
        ));
    }

    /** Absence of the native return-session inputs proves anonymous output only. */
    public static function guest_inputs()
    {
        $inputs=Ultra_Cache_Varnish_Delivery::private_inputs(array(USER_SWITCHING_COOKIE,
            USER_SWITCHING_SECURE_COOKIE,USER_SWITCHING_OLDUSER_COOKIE));
        foreach($inputs['cookieNames'] as $name) { if(array_key_exists($name,$_COOKIE)) { return null; } }
        if(is_user_logged_in() || ''!==wp_get_session_token() || user_switching::get_old_user() instanceof WP_User) { return null; }
        return $inputs;
    }

    private static function enabled()
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get(self::FRAGMENT_ID);
        return $definition && ultracache_varnish_esi_private_definition_is_enabled($definition);
    }

    /** A real native return-session region needs native delivery while ESI is OFF. */
    public static function private_reason()
    {
        if (!self::document_context() || !self::$callbacks || !function_exists('current_user_switched')) { return ''; }
        if (self::$unisolated) { return 'user-switching-native-return-link'; }
        if (self::enabled()) { return ''; }
        return current_user_switched() instanceof WP_User ? 'user-switching-native-return-link' : '';
    }

    public static function output($slot)
    {
        if (self::document_context() && self::enabled()) {
            $markup = ultracache_get_varnish_esi_fragment_markup(self::FRAGMENT_ID,
                array('slot' => $slot, 'meta' => did_action('wp_meta') > 0));
            if (str_contains($markup, '<!--ultracache-esi-start:v1:')) {
                echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing signed fragment markup.
                return;
            }
        }
        if (isset(self::$callbacks[$slot])) {
            ob_start();
            try { call_user_func(self::$callbacks[$slot]); $html = ob_get_contents(); }
            finally { ob_end_clean(); }
            if ('' !== $html && self::document_context()) { self::$unisolated = true; }
            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Unchanged native provider output.
        }
    }

    /** The provider owns authentication, the nonce, target URL and presentation. */
    public static function render(array $context, array $definition)
    {
        $slot = $context['slot'] ?? '';
        if (!is_string($slot) || !isset(self::$callbacks[$slot]) || !is_bool($context['meta'] ?? null)) {
            return new WP_Error('ultracache_user_switching_context', 'The native User Switching region is unavailable.');
        }
        // The original footer deliberately yields to an earlier wp_meta region.
        if ('footer' !== $slot || !$context['meta']) { call_user_func(self::$callbacks[$slot]); }
        return '';
    }
}

add_action('wp_loaded', array('Ultra_Cache_ESI_User_Switching', 'register'), 1);
