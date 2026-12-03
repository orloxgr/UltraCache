<?php
/**
 * HTML variant and response-header policy for the UltraCache engine.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Response_Headers_Trait
{
    /**
     * Return the configured positive shared-cache TTL in seconds.
     *
     * @param array $settings Optional normalized settings.
     * @return int
     */
    private function get_shared_cache_html_ttl_seconds(array $settings = array())
    {
        if (empty($settings)) {
            $settings = $this->get_settings();
        }

        $delivery_enabled = !empty($settings['shared_cache_delivery_enabled']);
        if (!$delivery_enabled) {
            return 0;
        }

        $minutes = absint($settings['cache_fresh_ttl_minutes'] ?? $settings['shared_cache_managed_ttl_minutes'] ?? 1440);

        return max(1, min(525600, $minutes)) * MINUTE_IN_SECONDS;
    }

    /**
     * Return the configured stale-while-revalidate window in seconds.
     *
     * @param array $settings Optional normalized settings.
     * @return int
     */
    private function get_shared_cache_stale_while_revalidate_seconds(array $settings = array())
    {
        if (empty($settings)) {
            $settings = $this->get_settings();
        }

        if ($this->get_shared_cache_html_ttl_seconds($settings) <= 0) { return 0; }

        $seconds = isset($settings['varnish_stale_while_revalidate_seconds'])
            ? absint($settings['varnish_stale_while_revalidate_seconds'])
            : 0;

        return max(0, $seconds);
    }

    /**
     * Classify the public HTML independently of this response's cookie wire.
     * The active policy can reject a private response; an allowed cookie does
     * not require a second clean visitor to approve the same public body.
     *
     * @return array<string,mixed>
     */
    private function get_public_shared_cache_response_policy()
    {
        if (!empty($this->page_cache_render_aborted_by_purge)) {
            return array('decision' => 'forbid', 'reason' => 'render-invalidated-by-purge', 'cookieNames' => array(), 'cookiePolicy' => array());
        }
        $set_cookie_values = array();
        $forbid_reason = '';

        foreach (headers_list() as $header_line) {
            $header_line = (string) $header_line;
            if (0 === stripos($header_line, 'Set-Cookie:')) {
                $set_cookie_values[] = trim(substr($header_line, strlen('Set-Cookie:')));
                continue;
            }
            // Browser cache headers do not override the application decision.
            // Native PHP sessions emit no-cache/Pragma automatically; like
            // LSCache's application header, our cacheable/TTL contract is
            // independent of that browser policy. Explicit surrogate privacy
            // and the active response-cookie policy remain separate signals.
            if (0 === stripos($header_line, 'Surrogate-Control:') && 1 === preg_match('/(?:^|[,\s])(private|no-store)(?:$|[,=\s])/', strtolower($header_line))) {
                $forbid_reason = 'surrogate-control-private';
                continue;
            }
        }

        if ('' !== $forbid_reason) {
            return array(
                'decision' => 'forbid',
                'reason' => $forbid_reason,
                'cookieNames' => array(),
                'cookiePolicy' => array(),
            );
        }

        if (empty($set_cookie_values)) {
            return array(
                'decision' => 'allow',
                'reason' => 'clean-public-response',
                'cookieNames' => array(),
                'cookiePolicy' => array(),
            );
        }

        $cookie_names = function_exists('ultracache_extract_set_cookie_names')
            ? ultracache_extract_set_cookie_names($set_cookie_values)
            : array();
        $settings = $this->get_settings();
        $cookie_policy = function_exists('ultracache_response_cookie_cache_policy')
            ? ultracache_response_cookie_cache_policy($cookie_names, $settings)
            : array('decision' => 'reject', 'reason' => 'response-cookie-policy-unavailable');

        if ('allow' !== (string) ($cookie_policy['decision'] ?? '')) {
            return array(
                'decision' => 'forbid',
                'reason' => sanitize_key((string) ($cookie_policy['reason'] ?? 'response-cookie-rejected')),
                'cookieNames' => $cookie_names,
                'cookiePolicy' => $cookie_policy,
            );
        }

        return array(
            // The body decision follows the active cookie policy. Cookie wire
            // fields remain owned by this response and are excluded from every
            // stored publication; their presence is not a second HTML veto.
            'decision' => 'allow',
            'reason' => sanitize_key((string) ($cookie_policy['reason'] ?? 'public-response-cookie')),
            'cookieNames' => $cookie_names,
            'cookiePolicy' => $cookie_policy,
        );
    }

    /**
     * Whether the current representation must not be stored in shared cache.
     *
     * @return bool
     */
    private function response_forbids_public_shared_cache()
    {
        $policy = $this->get_public_shared_cache_response_policy();
        return 'allow' !== (string) ($policy['decision'] ?? 'forbid');
    }

    /**
     * Whether this response may approve a shared parent for composition
     * candidate requests in the Varnish handshake.
     *
     * Approval is emitted only for anonymous/non-candidate responses that are
     * already cacheable and contain registered private-capable fragments.
     * Candidate misses keep their real cookies at the origin.
     * A candidate may refill Varnish from an already-public local ESI
     * snapshot; a newly personalized candidate render remains uncacheable.
     *
     * @param bool  $cacheable   Whether the response may enter shared cache.
     * @param array $esi_metadata Normalized ESI parent metadata.
     * @param bool $cached_varnish_esi_parent The reader validated this exact public snapshot.
     * @return bool
     */
    private function should_approve_varnish_esi_shared_parent($cacheable, array $esi_metadata, $cached_varnish_esi_parent = false)
    {
        if (!$cacheable || empty($esi_metadata)) {
            return false;
        }

        $fragment_count = max(0, (int) ($esi_metadata['fragmentCount'] ?? 0));
        $private_count = max(0, min($fragment_count, (int) ($esi_metadata['privateCount'] ?? 0)));
        if ($private_count <= 0) {
            return false;
        }

        return $cached_varnish_esi_parent || '1' !== trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_ESI_CANDIDATE'));
    }

    /**
     * Send the standard shared-cache contract for a public HTML response.
     *
     * @param bool  $cacheable   Whether this response should receive a positive shared TTL.
     * @param array $esi_metadata Optional normalized ESI parent metadata.
     * @return void
     */
    private function send_standard_shared_html_headers($cacheable = true, array $esi_metadata = array(), $cached_varnish_esi_parent = false)
    {
        if (headers_sent()) {
            return;
        }

        $settings = $this->get_settings();
        $seconds = $this->get_shared_cache_html_ttl_seconds($settings);
        if ($seconds <= 0) {
            // Browser reuse still has to recheck this request's cookies.
            if (!$cacheable) {
                header('Cache-Control: private, no-store, max-age=0, must-revalidate', true);
            } else {
                foreach (headers_list() as $line) {
                    if (0 === stripos($line, 'Cache-Control:')) { return; }
                }
                header('Cache-Control: max-age=0, must-revalidate', true);
            }
            return;
        }

        $esi_metadata = method_exists($this, 'normalize_page_cache_esi_metadata')
            ? $this->normalize_page_cache_esi_metadata($esi_metadata)
            : $esi_metadata;
        $is_esi_parent = (int) ($esi_metadata['fragmentCount'] ?? 0) > 0;
        if ($is_esi_parent && function_exists('header_remove')) {
            header_remove('ETag');
            header_remove('Last-Modified');
        }
        $esi_count = $is_esi_parent ? max(1, (int) ($esi_metadata['fragmentCount'] ?? 1)) : 0;
        $esi_public_count = $is_esi_parent ? max(0, min($esi_count, (int) ($esi_metadata['publicCount'] ?? $esi_count))) : 0;
        $esi_private_count = $is_esi_parent ? max(0, min($esi_count - $esi_public_count, (int) ($esi_metadata['privateCount'] ?? 0))) : 0;
        $esi_unique_count = $is_esi_parent ? max(1, min($esi_count, (int) ($esi_metadata['uniqueFragmentCount'] ?? $esi_count))) : 0;
        $esi_min_ttl = $is_esi_parent ? max(0, (int) ($esi_metadata['minTtl'] ?? 0)) : 0;
        $esi_max_ttl = $is_esi_parent ? max($esi_min_ttl, (int) ($esi_metadata['maxTtl'] ?? $esi_min_ttl)) : 0;

        if (!$cacheable) {
            header('Cache-Control: private, no-store, max-age=0, must-revalidate', true);
            header('Surrogate-Control: ' . ($is_esi_parent ? 'content="ESI/1.0", no-store' : 'no-store'), true);
            header('X-UltraCache-Cacheable: 0');
            header('X-UltraCache-Page-Cacheable: 0');
            header('X-UltraCache-Shared-Cache-State: forbidden-page-policy');
            header('X-UltraCache-Surrogate-TTL: 0');
            header('X-UltraCache-Stale-While-Revalidate: 0');
            if ($is_esi_parent) {
                header('X-UltraCache-ESI: 1');
                header('X-UltraCache-ESI-Count: ' . (string) $esi_count);
                header('X-UltraCache-ESI-Public-Count: ' . (string) $esi_public_count);
                header('X-UltraCache-ESI-Private-Count: ' . (string) $esi_private_count);
                header('X-UltraCache-ESI-Unique-Count: ' . (string) $esi_unique_count);
                header('X-UltraCache-ESI-TTL-Min: ' . (string) $esi_min_ttl);
                header('X-UltraCache-ESI-TTL-Max: ' . (string) $esi_max_ttl);
            }
            return;
        }

        $shared_policy = $this->get_public_shared_cache_response_policy();
        $shared_decision = (string) ($shared_policy['decision'] ?? 'forbid');
        if ('allow' !== $shared_decision) {
            if ($is_esi_parent) {
                // A genuine private response policy still permits composition
                // for this visitor, without granting its body a shared lifetime.
                header('Surrogate-Control: content="ESI/1.0", no-store', true);
            }
            header('X-UltraCache-Cacheable: 0');
            header('X-UltraCache-Page-Cacheable: 0');
            header('X-UltraCache-Shared-Cache-State: forbidden-response-policy');
            $shared_reason = sanitize_key((string) ($shared_policy['reason'] ?? ''));
            if ('' !== $shared_reason) {
                header('X-UltraCache-Shared-Cache-Reason: ' . substr($shared_reason, 0, 100));
            }
            header('X-UltraCache-Surrogate-TTL: 0');
            header('X-UltraCache-Stale-While-Revalidate: 0');
            return;
        }

        $stale_seconds = $this->get_shared_cache_stale_while_revalidate_seconds($settings);
        $cache_control = 'public, max-age=0, s-maxage=' . (string) $seconds
            . ', stale-while-revalidate=' . (string) $stale_seconds;

        $browser_policy_present = false;
        foreach (headers_list() as $line) {
            if (0 === stripos($line, 'Cache-Control:')) { $browser_policy_present = true; break; }
        }
        if (!$browser_policy_present) { header('Cache-Control: ' . $cache_control, true); }
        if (true === ($esi_metadata['cookieDelivery'] ?? false) && !empty($esi_metadata['deliveryPrepare'])) {
            header('X-UltraCache-Cookie-Delivery: 1');
            header('X-UltraCache-Delivery-Prepare: ' . $esi_metadata['deliveryPrepare']);
            header('X-UltraCache-ESI-Private-Count: 0');
        }
        if ($is_esi_parent) {
            header('Surrogate-Control: content="ESI/1.0"', true);
            header('X-UltraCache-ESI: 1');
            header('X-UltraCache-ESI-Count: ' . (string) $esi_count);
            header('X-UltraCache-ESI-Public-Count: ' . (string) $esi_public_count);
            header('X-UltraCache-ESI-Private-Count: ' . (string) $esi_private_count);
            header('X-UltraCache-ESI-Unique-Count: ' . (string) $esi_unique_count);
            header('X-UltraCache-ESI-TTL-Min: ' . (string) $esi_min_ttl);
            header('X-UltraCache-ESI-TTL-Max: ' . (string) $esi_max_ttl);
            if ($this->should_approve_varnish_esi_shared_parent($cacheable, $esi_metadata, $cached_varnish_esi_parent)) {
                header('X-UltraCache-ESI-Shared-Parent: 1');
                if (!empty($esi_metadata['deliveryPrepare'])) {
                    header('X-UltraCache-Delivery-Prepare: ' . $esi_metadata['deliveryPrepare']);
                }
            }
        }
        header('X-UltraCache-Cacheable: 1');
        header('X-UltraCache-Page-Cacheable: 1');
        header('X-UltraCache-Shared-Cache-State: ready');
        header('X-UltraCache-Surrogate-TTL: ' . (string) $seconds);
        header('X-UltraCache-Stale-While-Revalidate: ' . (string) $stale_seconds);
        header('X-UltraCache-Shared-Cache-Mode: managed');
    }

    /** Actual personal application regions, independently of cookie classification. */
    private function get_application_private_reason()
    {
        $reason = Ultra_Cache_WooCommerce_Application_State::private_reason();
        if ('' === $reason) { $reason = Ultra_Cache_ESI_Widgets::private_reason(); }
        if ('' === $reason) { $reason = Ultra_Cache_ESI_WordPress_Parts::private_reason(); }
        if ('' === $reason) { $reason = Ultra_Cache_ESI_YITH_Wishlist::private_reason(); }
        if ('' === $reason) { $reason = Ultra_Cache_ESI_User_Switching::private_reason(); }
        if ('' === $reason) { $reason = Ultra_Cache_ESI_WCML::private_reason(); }
        if ('' === $reason) { $reason = Ultra_Cache_Polls_Application_State::private_reason(); }
        return '' !== $reason ? $reason : Ultra_Cache_ESI_Comments::private_reason();
    }

    /**
     * Send every configured shared HTML cache contract.
     *
     * @param bool        $cacheable Whether this response may enter public shared cache.
     * @param string      $url          Optional exact public URL.
     * @param array       $esi_metadata Optional normalized ESI parent metadata.
     * @return void
     */
    private function send_shared_html_cache_headers($cacheable = true, $url = '', array $esi_metadata = array(), $semantic_tags = null, $cached_varnish_esi_parent = false)
    {
        if (!empty($GLOBALS['ultracache_php_session_source'])) { return; }
        if (empty($this->get_settings()['enabled'])) { $cacheable = false; }
        $application_private = $this->get_application_private_reason();
        if ('' !== $application_private) {
            $cacheable = false;
            if (!headers_sent()) {
                header('X-UltraCache-Application-Private: ' . $application_private);
                header('Cache-Control: private, no-store, max-age=0, must-revalidate');
                header('Surrogate-Control: no-store');
                header('X-UltraCache-Cacheable: 0');
                header('X-UltraCache-Page-Cacheable: 0');
                header_remove('X-UltraCache-ESI-Shared-Parent');
                header_remove('X-UltraCache-Delivery-Prepare');
                header_remove('X-UltraCache-Delivery-Parent-Source');
            }
        }
        if (!empty($this->page_cache_render_aborted_by_purge)) {
            $cacheable = false;
            // This correctness boundary also applies with shared-cache TTL OFF.
            if (!headers_sent()) {
                header('Cache-Control: private, no-store, max-age=0, must-revalidate', true);
                header('Surrogate-Control: no-store', true);
            }
        }
        $this->send_standard_shared_html_headers($cacheable, $esi_metadata, $cached_varnish_esi_parent);
        if (!headers_sent()) {
            if ($cacheable && $this->woocommerce_async_cart_parent_approved()
                && '1' !== trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_ESI_CANDIDATE'))) {
                header('X-UltraCache-Woo-Async-Parent: 1');
            } else { header_remove('X-UltraCache-Woo-Async-Parent'); }
        }
        $this->send_litespeed_shared_html_headers($cacheable, $url, $semantic_tags);
    }

    /**
     * Send the canonical cookie-policy and encoding Vary headers.
     *
     * @return void
     */
    private function send_html_variant_headers($cookie_vary_owned = false)
    {
        if (headers_sent()) {
            return;
        }

        $settings = $this->get_settings();
        ultracache_page_cache_send_variant_headers(
            (array) ($settings['cookie_policy_rules'] ?? array()), $settings['cookie_policy_digest'] ?? '', $cookie_vary_owned);


    }
}
