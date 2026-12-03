<?php
/** Signed, claim-bound delivery comparisons; never writes site settings. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Part_Delivery_Preview
{
    const QUERY = 'ultracache_part_measure';
    private static $forced = null;
    private static $site_query_policy = null;

    /** Only the signed isolated publication is being built, never the enclosing POST response. */
    public static function is_preparing() { return null !== self::$forced; }

    public static function issue($url, $component, $mode, $job, $claim, $kind = 'part')
    {
        $payload = rtrim(strtr(base64_encode(wp_json_encode(array('url' => $url, 'component' => $component,
            'mode' => $mode, 'job' => $job, 'claim' => $claim, 'kind' => $kind, 'version' => ULTRACACHE_VERSION, 'nonce' => bin2hex(random_bytes(12)),
            'revision' => hash('sha256', serialize(get_option(ULTRACACHE_SETTINGS_KEY, array())))))), '+/', '-_'), '=');
        return add_query_arg(self::QUERY, $payload . '.' . ultracache_internal_sign('part-delivery-preview', $payload), $url);
    }

    private static function decode($url)
    {
        $query = array(); parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $token = $query[self::QUERY] ?? null;
        if (!is_string($token) || strlen($token) > 8192 || !function_exists('wp_salt')) { return null; }
        $pieces = explode('.', $token);
        if (count($pieces) !== 2 || !ultracache_internal_verify('part-delivery-preview', $pieces[0], $pieces[1])) { return null; }
        $value = json_decode((string) base64_decode(strtr($pieces[0], '-_', '+/'), true), true);
        $parent_url = remove_query_arg(self::QUERY, $url);
        // The cookie issuer adds its independently signed operation to this
        // same page. Preserve its comparison settings without authorizing a
        // different parent route or bypassing the issuer's own validation.
        if (is_string($query['ultracache_guest_cookie_delivery'] ?? null)) {
            $parent_url = remove_query_arg('ultracache_guest_cookie_delivery', $parent_url);
        }
        $kind = is_array($value) ? ($value['kind'] ?? 'part') : '';
        if (!is_array($value) || !is_string($value['component'] ?? null) || !in_array($kind, array('part', 'frontend'), true)
            || ('part' === $kind && !in_array($value['mode'] ?? '', array('native', 'ajax', 'esi'), true))
            || ('frontend' === $kind && (($value['version'] ?? '') !== ULTRACACHE_VERSION || !in_array($value['mode'] ?? '', array('baseline', 'css-minification', 'native-css', 'critical-async', 'main-thread-relief'), true)))
            || !hash_equals(hash('sha256', serialize(get_option(ULTRACACHE_SETTINGS_KEY, array()))), $value['revision'] ?? '')
            || (!isset($query['ultracache_esi']) && !isset($query['ultracache_fragment_delivery'])
                && $parent_url !== ($value['url'] ?? null))) { return null; }
        if (wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url($value['url'], PHP_URL_HOST)) { return null; }
        $pending = Ultra_Cache_Rest_API::get_instance()->part_measurement_preview_context($value);
        if (!$pending) { return null; }
        if ('frontend' === $kind) {
            $value['settingsPatch'] = $pending['patch'];
            if (!empty($pending['stagedCriticalId'])) { $value['stagedCriticalId'] = $pending['stagedCriticalId']; }
        }
        $value['token'] = $token;
        return $value;
    }

    /** Child endpoints retain their existing descriptor signature and authorization. */
    public static function append($url)
    {
        $context = self::current();
        return $context ? add_query_arg(self::QUERY, $context['token'], $url) : $url;
    }

    public static function matches($token)
    {
        $context = self::current();
        return $context && is_string($token) && hash_equals($context['token'], $token);
    }

    public static function current()
    {
        static $request_url = null, $request_context = null;
        if (self::$forced) { return self::$forced; }
        if (!isset($_GET[self::QUERY]) || !function_exists('ultracache_get_configured_site_origin')) { return null; }
        $url = ultracache_get_configured_site_origin() . (string) ultracache_server_value('REQUEST_URI');
        if ($request_url !== $url) { $request_url = $url; $request_context = self::decode($url); }
        return $request_context;
    }

    public static function settings(array $settings)
    {
        $context = self::current();
        if (!$context) { return $settings; }
        self::$site_query_policy = ultracache_build_query_cache_policy(!empty($settings['cacheQueryStringsEnabled']),
            $settings['cacheQueryStringAllowlist'] ?? '', $settings['cacheExceptionQueryArgs'] ?? '');
        if (($context['kind'] ?? 'part') === 'frontend') {
            $settings = array_replace($settings, $context['settingsPatch']);
        } else {
            $settings['fragmentDeliveryModes'][$context['component']] = $context['mode'];
        }
        // Keep the opaque experiment identity in a distinct HTML cache key.
        $settings['cacheQueryStringsEnabled'] = true;
        $settings['cacheQueryStringAllowlist'] = trim((string) ($settings['cacheQueryStringAllowlist'] ?? '')) . "\n" . self::QUERY;
        return $settings;
    }

    /** A signed comparison has its own key, not a new site transport policy. */
    public static function site_query_policy(array $settings)
    {
        return self::current() && self::$site_query_policy
            ? self::$site_query_policy : ultracache_get_query_cache_policy($settings);
    }

    public static function prepare($url)
    {
        $context = self::decode($url);
        if (!$context) { return new WP_Error('part_preview_expired', 'The comparison request is no longer active. Run Compare browser again.'); }
        self::$forced = $context;
        Ultra_Cache_WP::reset_settings_cache(false);
        try {
            Ultra_Cache_ESI_WordPress_Parts::register_selected();
            return Ultra_Cache_Engine::get_instance()->warm_page_pipeline($url, array(
                'warm_context' => 'runtime-scan', 'build_css_bundle' => false,
                'include_varnish' => false, 'include_litespeed' => false));
        } finally {
            self::$forced = null;
            Ultra_Cache_WP::reset_settings_cache(false);
        }
    }

    public static function hit_header(array $public_cookies = array())
    {
        if (headers_sent()) { return; }
        foreach (self::hit_headers($public_cookies) as $header) { header($header, false); }
    }

    /** Forward the same verified reader evidence through public selection. */
    public static function hit_headers(array $public_cookies = array())
    {
        $context = self::current();
        $settings = $context ? Ultra_Cache_WP::get_settings() : array();
        $cookie_context = $context ? ultracache_internal_sign('part-cookie-context',
            ($settings['cookie_policy_digest'] ?? '') . '|' . ultracache_page_cache_cookie_variant_key($public_cookies)) : '';
        return $context ? array('Server-Timing: uc-part-hit;desc="' . $context['mode'] . '"',
            'Server-Timing: uc-part-context;desc="' . $cookie_context . '"',
            'X-UltraCache-Part-Measurement: ' . $context['mode']) : array();
    }
}
