<?php
/**
 * Native LiteSpeed ESI placeholder conversion.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_LiteSpeed_ESI_Rendering_Trait
{
    /** Exact blocks emitted from verified placeholders in this request. */
    private $litespeed_esi_issued_blocks = array();
    private $litespeed_esi_preserved_usage = array(0, 0);
    /**
     * Convert trusted LiteSpeed ESI placeholders in the final frontend HTML.
     *
     * @param string $html Full HTML.
     * @return string
     */
    public function apply_litespeed_esi_template_output_buffer($html)
    {
        if ($this->is_native_media_discovery_source() || $this->is_cookie_scan_source_request()
            || (class_exists('Ultra_Cache_Part_Observations', false) && Ultra_Cache_Part_Observations::source_request())) { return $html; }
        $html = Ultra_Cache_ESI_Nonces::prepare($html, 'litespeed');
        if (!is_string($html) || '' === $html || !function_exists('ultracache_litespeed_esi_is_enabled') || !ultracache_litespeed_esi_is_enabled()) {
            return $html;
        }
        $html = $this->reconcile_issued_litespeed_esi_blocks($html);
        if (false === strpos($html, '<!--ultracache-litespeed-esi-start:v1:')) {
            return $html;
        }

        $max_fragments = function_exists('ultracache_litespeed_esi_get_max_parent_fragments')
            ? ultracache_litespeed_esi_get_max_parent_fragments()
            : 0;
        $max_directive_bytes = function_exists('ultracache_litespeed_esi_get_max_parent_directive_bytes')
            ? ultracache_litespeed_esi_get_max_parent_directive_bytes()
            : 0;
        $emitted_fragments = $this->litespeed_esi_preserved_usage[0];
        $emitted_directive_bytes = $this->litespeed_esi_preserved_usage[1];
        $rejected = array();
        $pattern = '/<!--ultracache-litespeed-esi-start:v1:([A-Za-z0-9_-]+\.[a-f0-9]{64})-->(.*?)<!--ultracache-litespeed-esi-end:v1:\1-->/s';

        $rewritten = preg_replace_callback(
            $pattern,
            function ($matches) use (&$emitted_fragments, &$emitted_directive_bytes, &$rejected, $max_fragments, $max_directive_bytes) {
                $token = isset($matches[1]) ? (string) $matches[1] : '';
                $fallback = isset($matches[2]) ? (string) $matches[2] : '';
                $decoded = Ultra_Cache_LiteSpeed_ESI_Registry::instance()->decode_context_token($token);
                if (is_wp_error($decoded)) {
                    do_action('ultracache_litespeed_esi_placeholder_error', $decoded, $token);
                    return $fallback;
                }

                $definition = is_array($decoded['definition'] ?? null) ? $decoded['definition'] : array();
                $scope = 'private' === (string) ($definition['scope'] ?? '') ? 'private' : 'public';
                if ('private' === $scope && !ultracache_litespeed_esi_private_definition_is_enabled($definition)) {
                    return $fallback;
                }

                $endpoint_url = add_query_arg(array('ultracache_litespeed_esi' => $token), home_url('/'));
                $endpoint_url = wp_make_link_relative($endpoint_url);
                if (!is_string($endpoint_url) || '' === $endpoint_url || '/' !== substr($endpoint_url, 0, 1)) {
                    return $fallback;
                }

                if ('private' === $scope) {
                    // Mini-cart/session fragments must reflect current request state.
                    $cache_control = 'no-cache';
                } else {
                    $ttl = max(0, (int) ($definition['ttl'] ?? ultracache_esi_default_public_ttl()));
                    $cache_control = 'public,max-age=' . $ttl;
                }

                $include = '<esi:include src="' . esc_attr($endpoint_url) . '" cache-control="' . esc_attr($cache_control) . '" />';
                $escaped_fallback = $this->escape_litespeed_esi_fallback($fallback);
                $directive = '<esi:try><esi:attempt>' . $include . '</esi:attempt><esi:except>' . $escaped_fallback . '</esi:except></esi:try>';
                $directive_bytes = strlen($directive);
                if (ultracache_esi_parent_limit_exceeded($emitted_fragments, $emitted_directive_bytes, $directive_bytes, $max_fragments, $max_directive_bytes)) {
                    ultracache_esi_note_parent_limit($rejected, 'litespeed', $definition['id'] ?? '', $emitted_fragments, $emitted_directive_bytes, $directive_bytes);
                    return $fallback;
                }

                $emitted_fragments++;
                $emitted_directive_bytes += $directive_bytes;
                $this->litespeed_esi_issued_blocks[$directive] = array('fallback' => $escaped_fallback,
                    'fragmentId' => $definition['id'] ?? '',
                    'woocommerceMiniCart' => $this->is_litespeed_woocommerce_mini_cart_definition($definition));
                return $directive;
            },
            $html
        );

        if (!is_string($rewritten)) {
            return $html;
        }
        ultracache_esi_report_parent_limits('litespeed', 'parent-conversion', $max_fragments, $max_directive_bytes,
            array($emitted_fragments, $emitted_directive_bytes), $rejected, $this->get_current_request_url());

        if ($emitted_fragments > 0) {
            $this->enable_litespeed_esi_parent_response();
        }

        return $rewritten;
    }

    /**
     * Detect a finalized UltraCache native LiteSpeed ESI parent.
     *
     * This intentionally recognizes only the signed UltraCache ESI endpoint
     * emitted by apply_litespeed_esi_template_output_buffer(). LiteSpeed ESI is
     * runtime-gated and remains disabled when Varnish is the active frontend.
     *
     * @param string $html Final HTML.
     * @return array
     */
    private function get_litespeed_esi_parent_metadata_from_html($html)
    {
        $html = Ultra_Cache_ESI_Nonces::metadata_html($html, 'litespeed', function ($directive, $definition) {
            $this->litespeed_esi_issued_blocks[$directive] = array('fragmentId' => $definition['id'], 'fallback' => '');
        });
        if (
            !is_string($html)
            || '' === $html
            || !function_exists('ultracache_litespeed_esi_is_enabled')
            || !ultracache_litespeed_esi_is_enabled()
            || false === strpos($html, 'ultracache_litespeed_esi=')
        ) {
            return array();
        }

        $fragment_count = 0; $mini_cart = false;
        foreach ($this->litespeed_esi_issued_blocks as $block => $issued) {
            $occurrences = substr_count($html, $block);
            $fragment_count += $occurrences;
            if ($occurrences && !empty($issued['woocommerceMiniCart'])) { $mini_cart = true; }
        }
        if ($fragment_count <= 0) {
            return array();
        }

        return array(
            'version'             => 2,
            'fragmentCount'       => $fragment_count,
            'woocommerceMiniCart' => $mini_cart,
        );
    }

    /** A real registered private cart fragment, with its declared request transport. */
    private function is_litespeed_woocommerce_mini_cart_definition(array $definition)
    {
        $id = (string) ($definition['id'] ?? '');
        $owned = ($id === $this->get_woocommerce_litespeed_esi_mini_cart_fragment_id() && $this->woocommerce_litespeed_esi_fragment_registered)
            || ($id === $this->get_woocommerce_litespeed_esi_canonical_mini_cart_fragment_id() && $this->woocommerce_litespeed_esi_canonical_fragment_registered);
        return $owned && ultracache_litespeed_esi_private_definition_is_enabled($definition);
    }


    /** Escape ESI syntax only within the fallback wrapper UltraCache creates. */
    private function escape_litespeed_esi_fallback($fallback)
    {
        $fallback = preg_replace_callback('/<\s*(\/?)\s*esi(?=[:_])/i', static function ($match) {
            return '&lt;' . (!empty($match[1]) ? '/' : '') . 'esi';
        }, (string) $fallback);
        return (string) preg_replace('/<!--\s*esi\b/i', '&lt;!--esi', (string) $fallback);
    }

    /** Recount our exact issued blocks without claiming another integration's ESI. */
    private function reconcile_issued_litespeed_esi_blocks($html)
    {
        $this->litespeed_esi_preserved_usage = array(0, 0);
        $ranges = array();
        foreach ($this->litespeed_esi_issued_blocks as $block => $issued) {
            $offset = 0;
            while (false !== ($start = strpos($html, $block, $offset))) {
                $end = $start + strlen($block);
                $ranges[] = array($start, $end, $block, $issued['fallback'], $issued['fragmentId'] ?? '');
                $offset = $end;
            }
        }
        usort($ranges, static function ($a, $b) { return $a[0] <=> $b[0]; });
        $max_fragments = ultracache_litespeed_esi_get_max_parent_fragments();
        $max_bytes = ultracache_litespeed_esi_get_max_parent_directive_bytes();
        $output = ''; $cursor = 0; $rejected = array();
        foreach ($ranges as list($start, $end, $block, $fallback, $fragment_id)) {
            if ($start < $cursor) { continue; }
            $replacement = $fallback;
            if (!ultracache_esi_parent_limit_exceeded($this->litespeed_esi_preserved_usage[0], $this->litespeed_esi_preserved_usage[1], strlen($block), $max_fragments, $max_bytes)) {
                ++$this->litespeed_esi_preserved_usage[0];
                $this->litespeed_esi_preserved_usage[1] += strlen($block);
                $replacement = $block;
            } else {
                ultracache_esi_note_parent_limit($rejected, 'litespeed', $fragment_id,
                    $this->litespeed_esi_preserved_usage[0], $this->litespeed_esi_preserved_usage[1], strlen($block));
            }
            $output .= substr($html, $cursor, $start - $cursor) . $replacement;
            $cursor = $end;
        }
        ultracache_esi_report_parent_limits('litespeed', 'parent-reconciliation', $max_fragments, $max_bytes,
            $this->litespeed_esi_preserved_usage, $rejected, $this->get_current_request_url());
        return $output . substr($html, $cursor);
    }

    /**
     * Append esi=on to the native LiteSpeed parent cache contract.
     *
     * @return void
     */
    private function enable_litespeed_esi_parent_response()
    {
        if (!function_exists('ultracache_litespeed_esi_is_enabled') || !ultracache_litespeed_esi_is_enabled()) {
            return;
        }

        $this->litespeed_esi_parent_response_enabled = true;

        if (headers_sent()) {
            return;
        }

        $existing = '';
        foreach (headers_list() as $header_line) {
            if (0 === stripos((string) $header_line, 'X-LiteSpeed-Cache-Control:')) {
                $existing = trim(substr((string) $header_line, strlen('X-LiteSpeed-Cache-Control:')));
            }
        }

        if ('' === $existing) {
            $settings = $this->get_settings();
            $seconds = method_exists($this, 'get_litespeed_html_ttl_seconds')
                ? $this->get_litespeed_html_ttl_seconds($settings)
                : 0;
            if ($seconds <= 0) {
                return;
            }
            $existing = 'public,max-age=' . (string) $seconds;
        }

        if (false === stripos($existing, 'esi=on')) {
            $existing .= ',esi=on';
        }

        header('X-LiteSpeed-Cache-Control: ' . $existing, true);
        header('X-UltraCache-LiteSpeed-ESI: 1', true);
    }
}
