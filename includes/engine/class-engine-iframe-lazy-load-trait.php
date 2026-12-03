<?php
/**
 * Strict viewport-based lazy loading for eligible third-party iframes.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Iframe_Lazy_Load_Trait
{
    /**
     * Mark eligible third-party iframes for native lazy loading and parser-early enhancement.
     *
     * @param string $html Source HTML.
     * @return string
     */
    private function apply_lazy_load_third_party_iframes_to_html($html, $target_url = '')
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<iframe')) {
            return $html;
        }

        if (!class_exists('WP_HTML_Tag_Processor') || $this->should_skip_lazy_third_party_iframes_for_request($target_url)) {
            return $html;
        }

        $processor = new WP_HTML_Tag_Processor($html);
        $changed = false;
        while ($processor->next_tag('IFRAME')) {
            $source = $processor->get_attribute('src');
            $source = is_scalar($source) ? trim(html_entity_decode((string) $source, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
            if ($this->should_skip_lazy_third_party_iframe($processor, $source)) {
                continue;
            }

            // Keep functional HTML when scripting is disabled or the helper
            // cannot execute. The parser-early helper owns stricter admission.
            $processor->set_attribute('data-ultracache-iframe-src', $source);
            $processor->set_attribute('data-ultracache-lazy-iframe', '1');
            $processor->set_attribute('loading', 'lazy');
            $changed = true;
        }

        return $changed ? $processor->get_updated_html() : $html;
    }

    /**
     * Decide whether the current request must keep every iframe eager.
     *
     * @return bool
     */
    private function should_skip_lazy_third_party_iframes_for_request($target_url = '')
    {
        $settings = $this->get_settings();
        $url = '' !== $target_url ? $target_url : $this->get_current_request_url();
        $uri = ultracache_server_value('REQUEST_URI');
        $parts = wp_parse_url($url);
        if ('' === $target_url && is_array($parts) && !empty($parts['scheme']) && !empty($parts['host']) && '' !== $uri) {
            // Keep authored query ordering for literal URL-fragment matching.
            $url = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . '/' . ltrim($uri, '/');
        } elseif ('' === $url) {
            $url = $uri;
        }
        $skip = $this->lazy_iframe_url_matches_exclusions($url, (array) ($settings['lazy_load_third_party_iframe_page_exclude_list'] ?? array()));
        return (bool) apply_filters('ultracache_lazy_third_party_iframes_skip_request', $skip);
    }

    /**
     * Decide whether one iframe is eligible for strict lazy loading.
     *
     * @param WP_HTML_Tag_Processor $processor Current tag processor.
     * @param string                $source    Decoded source URL.
     * @return bool
     */
    private function should_skip_lazy_third_party_iframe($processor, $source)
    {
        if ('' === $source || !$this->is_third_party_http_iframe_url($source)) {
            return true;
        }

        if (null !== $processor->get_attribute('srcdoc')) {
            return true;
        }

        foreach (array('data-ultracache-lazy-iframe', 'data-ultracache-iframe-fallback', 'data-ultracache-no-lazy-iframe', 'data-no-lazy', 'data-skip-lazy') as $attribute) {
            if (null !== $processor->get_attribute($attribute)) {
                return true;
            }
        }

        if ('eager' === strtolower(trim((string) $processor->get_attribute('loading')))) {
            return true;
        }

        if ($this->is_critical_third_party_iframe_url($source)) {
            return true;
        }

        return (bool) apply_filters('ultracache_lazy_third_party_iframe_should_skip', false, $source);
    }

    /**
     * Check whether an iframe URL is an absolute HTTP(S) third-party URL.
     *
     * @param string $source Source URL.
     * @return bool
     */
    private function is_third_party_http_iframe_url($source)
    {
        $source = trim((string) $source);
        if (0 === strpos($source, '//')) {
            $source = (is_ssl() ? 'https:' : 'http:') . $source;
        }

        $scheme = strtolower((string) wp_parse_url($source, PHP_URL_SCHEME));
        $host = strtolower(rtrim((string) wp_parse_url($source, PHP_URL_HOST), '.'));
        if (!in_array($scheme, array('http', 'https'), true) || '' === $host) {
            return false;
        }

        if (function_exists('ultracache_is_strict_frontend_loopback_url') && ultracache_is_strict_frontend_loopback_url($source)) {
            return false;
        }

        $home = home_url('/');
        $home_scheme = strtolower((string) wp_parse_url($home, PHP_URL_SCHEME));
        $home_host = strtolower(rtrim((string) wp_parse_url($home, PHP_URL_HOST), '.'));
        $home_port = (int) wp_parse_url($home, PHP_URL_PORT);
        $source_port = (int) wp_parse_url($source, PHP_URL_PORT);
        if ($home_port < 1) {
            $home_port = 'https' === $home_scheme ? 443 : 80;
        }
        if ($source_port < 1) {
            $source_port = 'https' === $scheme ? 443 : 80;
        }
        if ('' !== $home_host && $home_scheme === $scheme && $home_host === $host && $home_port === $source_port) {
            return false;
        }

        return true;
    }

    /** Apply saved source URL exclusions and explicit integration filters. */
    private function is_critical_third_party_iframe_url($source)
    {
        $settings = $this->get_settings();
        $excluded = $this->lazy_iframe_url_matches_exclusions($source, (array) ($settings['lazy_load_third_party_iframe_exclude_list'] ?? array()));
        // Preserve the existing extension hook without a built-in provider veto.
        return (bool) apply_filters('ultracache_lazy_third_party_iframe_is_critical', $excluded, $source);
    }

    private function lazy_iframe_url_matches_exclusions($url, array $fragments)
    {
        $url = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ($fragments as $fragment) {
            $fragment = trim(html_entity_decode((string) $fragment, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ('' !== $fragment && false !== stripos($url, $fragment)) {
                return true;
            }
        }
        return false;
    }
}
