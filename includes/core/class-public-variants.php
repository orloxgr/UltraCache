<?php
/** Actual application-resolved public context, independent of incoming cookie storage. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Public_Variants
{
    private static $resolved = array();
    private static $sync_pending = false;
    private static $invalidation_pending = false;
    private static $route_ready = false;

    /** Saved provider activation is available when regenerating the early cache layer. */
    public static function configured_names()
    {
        $plugins = array_merge((array) get_option('active_plugins', array()),
            array_keys((array) get_site_option('active_sitewide_plugins', array())));
        $settings = get_option('_wcml_settings', array());
        $names = in_array('woocommerce-multilingual/wpml-woocommerce.php', $plugins, true)
            && is_array($settings) && 2 === (int) ($settings['enable_multi_currency'] ?? 0)
            ? array('wcml_client_currency', 'wcml_client_currency_language') : array();
        // The saved main-file identity also works during plugin activation,
        // before its ordinary WooCommerce initialization has created the object.
        if (in_array('woocommerce-aelia-currencyswitcher.php', array_map('basename', $plugins), true)
            || is_object($GLOBALS['woocommerce-aelia-currencyswitcher'] ?? null)) {
            $names = array_merge($names, array('aelia_cs_selected_currency', 'aelia_customer_country',
                'aelia_customer_state', 'aelia_tax_exempt'));
        }
        return $names;
    }

    public static function requires_resolution(array $rules)
    {
        foreach (self::configured_names() as $name) {
            if ('variant' === (ultracache_cookie_policy_rule_for_name($name, $rules)['action'] ?? 'shared')) { return true; }
        }
        return false;
    }

    /** Select the provider's own supported store; it still creates every cookie itself. */
    public static function wcml_store($strategy, $key)
    {
        return in_array($key, array('wcml_client_currency', 'wcml_client_currency_language'), true)
            ? 'cookie' : $strategy;
    }

    public static function resolve()
    {
        if (is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)
            || (defined('REST_REQUEST') && REST_REQUEST)) { return; }
        global $woocommerce_wpml;
        if (function_exists('wcml_is_multi_currency_on') && wcml_is_multi_currency_on()
            && is_object($woocommerce_wpml) && is_callable(array($woocommerce_wpml, 'get_multi_currency'))) {
            $provider = $woocommerce_wpml->get_multi_currency();
            $provider->get_client_currency();
        }
        self::capture_issued_values();
    }

    /** Observe the original issuers; related country/tax providers keep their own lifecycle. */
    private static function capture_issued_values(?array $rules = null)
    {
        $rules = $rules ?? (array) (Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array());
        $origin = null;
        // Read the actual issuer's wire bytes, including encoded values and deletion.
        // Never change $_COOKIE/HTTP_COOKIE or invent a provider cookie/session.
        foreach (headers_list() as $header) {
            if (0 !== stripos($header, 'Set-Cookie:')) { continue; }
            $parts = explode(';', trim(substr($header, strlen('Set-Cookie:'))));
            $equals = strpos($parts[0], '=');
            if (false === $equals) { continue; }
            $name = substr($parts[0], 0, $equals);
            if ('variant' !== (ultracache_cookie_policy_rule_for_name($name, $rules)['action'] ?? 'shared')) { continue; }
            $value = substr($parts[0], $equals + 1);
            // Use Core's HTTP cookie implementation for actual scope and expiry,
            // including Max-Age precedence. A cookie for another path/domain is
            // not the current route's public rendering input. Parse each field
            // separately so another scoped field cannot erase a matching one.
            $origin = $origin ?? new \WpOrg\Requests\Iri(ultracache_get_configured_site_origin()
                . (ultracache_server_value('REQUEST_URI') ?: '/'));
            $fields = new \WpOrg\Requests\Response\Headers(array('Set-Cookie' => trim(substr($header, strlen('Set-Cookie:')))));
            $cookies = \WpOrg\Requests\Cookie::parse_from_headers($fields, $origin);
            $cookie = $cookies[$name] ?? null;
            if (!$cookie || !$cookie->uri_matches($origin)) { continue; }
            self::$resolved[$name] = $cookie->is_expired() ? null : $value;
        }
    }

    /** Logical public values only; the visible Cookie Database action stays authoritative. */
    public static function project(array $values, array $rules)
    {
        self::capture_issued_values($rules);
        foreach (self::$resolved as $name => $value) {
            if ('variant' !== (ultracache_cookie_policy_rule_for_name($name, $rules)['action'] ?? 'shared')) { continue; }
            if (null === $value) { unset($values[$name]); }
            else { $values[$name] = base64_encode($value); }
        }
        ksort($values, SORT_STRING);
        return $values;
    }

    public static function resolved_values() { self::capture_issued_values(); return self::$resolved; }

    /** Measured input/issuer values only; expected absence is not an invented value. */
    public static function projection(array $settings, ?array $expected = null)
    {
        $rules = (array) ($settings['cookie_policy_rules'] ?? array());
        $values = ultracache_page_cache_public_cookie_values($rules, (array) $_COOKIE, ultracache_server_value('HTTP_COOKIE'));
        foreach (self::resolved_values() as $name => $value) {
            if ('variant' === (ultracache_cookie_policy_rule_for_name((string) $name, $rules)['action'] ?? 'shared')) {
                $values[$name] = null === $value ? null : base64_encode($value);
            }
        }
        // A source's Variant-only Cookie cannot encode known absence. Retain an
        // authenticated null row only while no actual input or issuer replaced it.
        foreach (($expected['cookieValues'] ?? array()) as $row) {
            if (null === $row['valueBase64'] && !array_key_exists($row['name'], $values)
                && 'variant' === (ultracache_cookie_policy_rule_for_name($row['name'], $rules)['action'] ?? 'shared')) {
                $values[$row['name']] = null;
            }
        }
        ksort($values, SORT_STRING); $rows = array();
        foreach ($values as $name => $value) { $rows[] = array('name' => (string) $name, 'valueBase64' => $value); }
        return array('version' => 1,
            'bucket' => 'html',
            'locale' => ultracache_varnish_esi_get_current_locale(), 'language' => ultracache_varnish_esi_get_current_language(),
            'cookieValues' => $rows);
    }

    /** Application-resolved variants need the native route lifecycle before any local HIT too. */
    public static function awaits_route()
    {
        return !self::$route_ready && !is_admin() && !wp_doing_ajax() && !wp_doing_cron()
            && !(defined('WP_CLI') && WP_CLI) && !(defined('REST_REQUEST') && REST_REQUEST)
            && self::requires_resolution((array) (Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array()));
    }

    public static function route_ready($template)
    {
        // WooCommerce/Aelia and other native route callbacks may issue cookies
        // after the early WCML resolver. Select their actual final wire values.
        self::capture_issued_values();
        $waiting = self::awaits_route(); self::$route_ready = true;
        if ($waiting && !Ultra_Cache_Varnish_Public_Selection::is_request()) {
            Ultra_Cache_Engine::get_instance()->maybe_start_buffering();
        }
        return $template;
    }

    public static function changed($option, $old = null, $value = null)
    {
        if (in_array($option, array('_wcml_settings', 'active_plugins', 'active_sitewide_plugins'), true)) { self::$sync_pending = true; }
        if ('_wcml_settings' === $option) {
            $keys = array_fill_keys(array('enable_multi_currency', 'currency_mode', 'currency_options', 'default_currencies', 'currencies_order'), true);
            if (array_intersect_key((array) $old, $keys) !== array_intersect_key((array) $value, $keys)) { self::$invalidation_pending = true; }
        }
    }

    public static function sync()
    {
        if (!self::$sync_pending) { return; }
        self::$sync_pending = false;
        if (self::$invalidation_pending) {
            self::$invalidation_pending = false;
            Ultra_Cache_Engine::get_instance()->purge_html_cache_for_delivery_change();
        }
        Ultra_Cache_Engine::setup_advanced_cache();
        Ultra_Cache_WP::sync_apache_static_html_delivery_rules();
    }
}

add_filter('wcml_user_store_strategy', array('Ultra_Cache_Public_Variants', 'wcml_store'), 10, 2);
// Native currency constructors can register WordPress scripts. Calling them in
// a negative init priority initializes WP_Scripts once in its constructor and
// again at init:0, duplicating package inline code/nonces. Wait for native init;
// route_ready still observes final issuer values before any selected cache HIT.
add_action('wp_loaded', array('Ultra_Cache_Public_Variants', 'resolve'), -2000);
add_filter('ultracache_public_cookie_values', array('Ultra_Cache_Public_Variants', 'project'), 10, 2);
add_filter('template_include', array('Ultra_Cache_Public_Variants', 'route_ready'), PHP_INT_MAX - 1);
add_action('updated_option', array('Ultra_Cache_Public_Variants', 'changed'), 20, 3);
add_action('added_option', array('Ultra_Cache_Public_Variants', 'changed'), 20, 2);
add_action('update_site_option', static function ($name, $value, $old) { Ultra_Cache_Public_Variants::changed($name, $old, $value); }, 20, 3);
add_action('add_site_option', array('Ultra_Cache_Public_Variants', 'changed'), 20, 2);
add_action('shutdown', array('Ultra_Cache_Public_Variants', 'sync'), 100);
