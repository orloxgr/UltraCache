<?php
/**
 * Final HTML conversion for UltraCache ESI placeholders.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-fragment-frontend-trait.php';

trait Ultra_Cache_Engine_Varnish_ESI_Rendering_Trait
{
    use Ultra_Cache_Engine_Fragment_Frontend_Trait;
    /** Exact directives issued from validated placeholders in this request. */
    private $ultracache_issued_esi_directives = array();
    private $ultracache_preserved_esi_usage = array(0, 0);

    /** The stored source stays public; this copy alone receives visitor renderer output. */
    private function compose_varnish_document_private_fragments($html)
    {
        if (!is_string($html) || '' === $html || headers_sent()
            || Ultra_Cache_Varnish_Delivery::is_preparing() || !Ultra_Cache_Varnish_Delivery::is_declared()
            || 'GET' !== strtoupper(ultracache_server_value('REQUEST_METHOD'))) { return $html; }
        $public = Ultra_Cache_ESI_Nonces::metadata_html($html, 'varnish', function ($directive, $definition) {
            $this->ultracache_issued_esi_directives[$directive] = array('fragmentId' => $definition['id']);
        });
        $esi = $this->get_varnish_esi_parent_metadata_from_html($public);
        if (empty($esi['privateCount']) || empty($esi['deliveryManifest']['fragments'])) { return $html; }

        // No personal body may retain approval to store this response, even if
        // its issuer cookies are Shared or proxy aggressive mode is enabled.
        $private_headers = function () use ($esi) {
            $this->send_shared_html_cache_headers(false, '', $esi);
            foreach (array('Content-Length', 'ETag', 'Last-Modified', 'X-UltraCache-ESI-Shared-Parent',
                'X-UltraCache-Delivery-Prepare', 'X-UltraCache-Delivery-Parent-Source') as $name) { header_remove($name); }
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
            header('Surrogate-Control: content="ESI/1.0", no-store');
            header('X-UltraCache-Cacheable: 0');
            header('X-UltraCache-Page-Cacheable: 0');
            header('X-UltraCache-ESI-Private-Count: ' . (int) $esi['privateCount']);
            header('X-UltraCache-Shared-Cache-State: personal-fragments');
            header('X-UltraCache-Shared-Cache-Reason: document-private-composition');
        };
        $private_headers();
        $fragments = Ultra_Cache_Varnish_Delivery::render_document($esi['deliveryManifest']);
        $outputs = array();
        if (is_wp_error($fragments)) {
            do_action('ultracache_esi_endpoint_error', $fragments, 'document-private-composition');
        } else {
            foreach ($fragments as $fragment) { $outputs[$fragment['url']] = $fragment['html']; }
        }
        $private_headers(); // Include any real provider/header side effects.
        return preg_replace_callback('~(<esi:include\s+src="(/[^"<>]+)"(?:\s+onerror="continue")?\s*/>)(?:\s*<esi:remove>(.*?)</esi:remove>)?~is',
            function ($match) use ($esi, $outputs) {
                if (empty($this->ultracache_issued_esi_directives[$match[1]])) { return $match[0]; }
                $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!isset($esi['deliveryManifest']['fragments'][$url])) { return $match[0]; }
                // A failed preparation uses our authored fallback in this
                // private delivery, rather than replaying its provider as ESI.
                return $outputs[$url] ?? ($match[3] ?? '');
            }, $public);
    }
    /**
     * Apply ESI conversion to WordPress template-enhancement output even when
     * the local page-cache STORE callback is not active.
     *
     * @param string $html Full frontend HTML.
     * @return string
     */
    public function apply_varnish_esi_template_output_buffer($html)
    {
        // A verified analysis observes native source, not a fragment delivery.
        // Core can flush this buffer after the observation writer has finished;
        // keep source isolation for that entire request, not only active timing.
        if ($this->is_native_media_discovery_source() || $this->is_cookie_scan_source_request()
            || (class_exists('Ultra_Cache_Part_Observations', false) && Ultra_Cache_Part_Observations::source_request())) { return $html; }
        $html = Ultra_Cache_ESI_YITH_Wishlist::prepare($html);
        $html = Ultra_Cache_ESI_Nonces::prepare($html, 'varnish');
        $state_guard = '';
        if (is_string($html) && false !== stripos($html, '<html') && function_exists('WC') && WC()
            && !Ultra_Cache_Varnish_Delivery::is_preparing() && Ultra_Cache_Varnish_Delivery::is_declared()
            && ultracache_varnish_esi_private_is_enabled() && !$this->woocommerce_async_cart_enabled()) {
            $state_guard = ultracache_get_varnish_esi_fragment_markup(Ultra_Cache_WooCommerce_Application_State::FRAGMENT_ID);
        }
        if (method_exists($this, 'apply_woocommerce_varnish_esi_auto_mini_cart_placeholders')) {
            $html = $this->apply_woocommerce_varnish_esi_auto_mini_cart_placeholders($html);
        }

        if (
            method_exists($this, 'profile_request_checkpoint')
            && method_exists($this, 'is_store_profiler_enabled')
            && $this->is_store_profiler_enabled()
        ) {
            $diagnostics = class_exists('Ultra_Cache_Varnish_ESI_Registry')
                && method_exists(Ultra_Cache_Varnish_ESI_Registry::instance(), 'get_template_buffer_diagnostics')
                ? Ultra_Cache_Varnish_ESI_Registry::instance()->get_template_buffer_diagnostics()
                : array();
            $this->profile_request_checkpoint('esi_template_output_buffer_apply', array(
                'html_bytes' => is_string($html) ? strlen($html) : 0,
                'marker_present' => is_string($html) && false !== strpos($html, '<!--ultracache-esi-start:v1:') ? 'yes' : 'no',
                'fragment_count' => (int) ($diagnostics['fragment_count'] ?? 0),
                'fragment_count_at_decision' => (int) ($diagnostics['fragment_count_at_decision'] ?? 0),
                'late_fragment_count' => (int) ($diagnostics['late_fragment_count'] ?? 0),
                'registered_after_init_started_count' => (int) ($diagnostics['registered_after_init_started_count'] ?? 0),
                'registration_hooks' => implode(',', array_slice((array) ($diagnostics['registration_hooks'] ?? array()), 0, 16)),
                'late_registration_hooks' => implode(',', array_slice((array) ($diagnostics['late_registration_hooks'] ?? array()), 0, 16)),
            ));
        }

        $html = $this->apply_varnish_esi_placeholders_before_cache_store($html);
        if ('' !== $state_guard && empty($this->get_varnish_esi_parent_metadata_from_html($html)['privateCount'])) {
            $position = strripos($html, '</body>');
            $html = false === $position ? $html . $state_guard
                : substr_replace($html, $state_guard, $position, 0);
            $html = $this->apply_varnish_esi_placeholders_before_cache_store($html);
        }
        $with_manifest = $this->apply_fragment_ajax_manifest($html);
        if (!is_wp_error($with_manifest)) { return $with_manifest; }
        $this->woocommerce_async_cart_failed = true;
        do_action('ultracache_esi_endpoint_error', $with_manifest, 'fragment-placement');
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        if (!headers_sent()) {
            status_header(503);
            header('Cache-Control: private, no-store');
            header('X-UltraCache-Cacheable: 0');
        }
        $notice = '<span role="alert" data-ultracache-fragment-error="context-unavailable">'
            . esc_html__('This section could not be refreshed.', 'ultracache') . '</span>';
        foreach ($this->ultracache_issued_ajax_placeholders as $placement) {
            $end = '<!--ultracache-fragment-end:v1:' . $placement['key'] . '-->';
            $html = str_replace($end, $notice . $end, $html);
        }
        return $html;
    }

    /**
     * Convert validated UltraCache placeholders to same-origin ESI markup.
     *
     * @param string $html Full frontend HTML.
     * @return string
     */
    private function apply_varnish_esi_placeholders_before_cache_store($html)
    {
        $private_document = Ultra_Cache_Varnish_Delivery::renders_private_document();
        if (!is_string($html) || '' === $html || !function_exists('ultracache_varnish_esi_is_enabled')
            || (!$private_document && !ultracache_varnish_esi_is_enabled() && !ultracache_fragment_ajax_is_selected())) {
            return $html;
        }
        if (false === strpos($html, '<!--ultracache-esi-start:v1:')) {
            // Only reconcile a repeated pass when this document still contains
            // directives that this engine actually issued. Other integrations'
            // ESI does not make it an UltraCache ESI parent.
            foreach ($this->ultracache_issued_esi_directives as $directive => $issued) {
                if (false !== strpos($html, $directive)) {
                    return $this->reconcile_issued_varnish_esi_blocks($html);
                }
            }
            return $html;
        }
        $html = $this->reconcile_issued_varnish_esi_blocks($html);
        $max_fragments = function_exists('ultracache_varnish_esi_get_max_parent_fragments')
            ? ultracache_varnish_esi_get_max_parent_fragments()
            : 0;
        $max_directive_bytes = function_exists('ultracache_varnish_esi_get_max_parent_directive_bytes')
            ? ultracache_varnish_esi_get_max_parent_directive_bytes()
            : 0;
        $emitted_fragments = $this->ultracache_preserved_esi_usage[0];
        $emitted_directive_bytes = $this->ultracache_preserved_esi_usage[1];
        $rejected = array();
        $pattern = '/<!--ultracache-esi-start:v1:([A-Za-z0-9_-]+\.[a-f0-9]{64})-->(.*?)<!--ultracache-esi-end:v1:\1-->/s';
        $rewritten = preg_replace_callback(
            $pattern,
            function ($matches) use (&$emitted_fragments, &$emitted_directive_bytes, &$rejected, $max_fragments, $max_directive_bytes, $private_document) {
                $token = isset($matches[1]) ? (string) $matches[1] : '';
                $fallback = isset($matches[2]) ? (string) $matches[2] : '';
                $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token($token);
                if (is_wp_error($decoded)) {
                    do_action('ultracache_esi_placeholder_error', $decoded, $token);
                    return $fallback;
                }

                $definition = is_array($decoded['definition'] ?? null) ? $decoded['definition'] : array();
                if ($private_document) {
                    return Ultra_Cache_WP::instance()->render_varnish_private_document_definition($definition, $decoded['context']);
                }
                if ('ajax' === ultracache_fragment_delivery_mode($definition)) {
                    $placeholder = $this->get_fragment_ajax_placeholder($token);
                    return is_wp_error($placeholder) ? $fallback : $placeholder;
                }
                $scope = 'private' === (string) ($definition['scope'] ?? '') ? 'private' : 'public';
                if (
                    'private' === $scope
                    && (
                        !function_exists('ultracache_varnish_esi_private_definition_is_enabled')
                        || !ultracache_varnish_esi_private_definition_is_enabled($definition)
                    )
                ) {
                    return $fallback;
                }

                $endpoint_args = array('ultracache_esi' => $token);
                if ('private' === $scope) {
                    $endpoint_args['esi_scope'] = 'private';
                }
                $endpoint_url = add_query_arg($endpoint_args, home_url('/'));
                if (class_exists('Ultra_Cache_Part_Delivery_Preview', false)) { $endpoint_url = Ultra_Cache_Part_Delivery_Preview::append($endpoint_url); }
                $endpoint_url = wp_make_link_relative($endpoint_url);
                if (!is_string($endpoint_url) || '' === $endpoint_url || '/' !== substr($endpoint_url, 0, 1)) {
                    return $fallback;
                }

                $onerror = 'private' === $scope
                    && function_exists('ultracache_varnish_esi_private_onerror_is_enabled')
                    && ultracache_varnish_esi_private_onerror_is_enabled()
                    ? ' onerror="continue"'
                    : '';
                $directive = '<esi:include src="' . esc_attr($endpoint_url) . '"' . $onerror . ' />';
                $directive_bytes = strlen($directive);
                if (ultracache_esi_parent_limit_exceeded($emitted_fragments, $emitted_directive_bytes, $directive_bytes, $max_fragments, $max_directive_bytes)) {
                    ultracache_esi_note_parent_limit($rejected, 'varnish', $definition['id'] ?? '', $emitted_fragments, $emitted_directive_bytes, $directive_bytes);
                    return $fallback;
                }

                $emitted_fragments++;
                $emitted_directive_bytes += $directive_bytes;
                $this->ultracache_issued_esi_directives[$directive] = array('fragmentId' => $definition['id'] ?? '');
                return $directive . '<esi:remove>' . $this->escape_varnish_esi_fallback($fallback) . '</esi:remove>';
            },
            $html
        );

        if (is_string($rewritten)) {
            // New placeholders may have been inside an already-issued fallback.
            // Reconcile the completed conversion through the same wrapper owner.
            $rewritten = $this->reconcile_issued_varnish_esi_blocks($rewritten);
            ultracache_esi_report_parent_limits('varnish', 'parent-conversion', $max_fragments, $max_directive_bytes,
                array($emitted_fragments, $emitted_directive_bytes), $rejected, $this->get_current_request_url());
            return $rewritten;
        }
        return $html;
    }

    /**
     * Return canonical metadata for an HTML document containing trusted ESI
     * includes generated by this engine.
     *
     * @param string $html Full frontend HTML.
     * @return array
     */
    private function get_varnish_esi_parent_metadata_from_html($html, $page_url = '', array $publication_context = array())
    {
        $identity_html = Ultra_Cache_ESI_Nonces::finalize($html);
        $html = Ultra_Cache_ESI_Nonces::metadata_html($identity_html, 'varnish', function ($directive, $definition) {
            $this->ultracache_issued_esi_directives[$directive] = array('fragmentId' => $definition['id']);
        });
        $html = (string) $html;
        if ('' === $html || empty($this->ultracache_issued_esi_directives) || false === stripos($html, '<esi:include')) {
            return array();
        }

        $count = preg_match_all('/<esi:include\s+src="(\/[^"<>]+)"(?:\s+onerror="continue")?\s*\/>/i', $html, $matches);
        $count = false === $count ? 0 : (int) $count;
        if ($count <= 0) {
            return array();
        }

        $fragment_ids = array();
        $ttl_values = array();
        $public_count = 0;
        $private_count = 0;
        $private_urls = array();
        $trusted_count = 0;
        foreach ((array) ($matches[1] ?? array()) as $index => $endpoint_url) {
            if (empty($this->ultracache_issued_esi_directives[(string) ($matches[0][$index] ?? '')])) { continue; }
            $endpoint_url = html_entity_decode((string) $endpoint_url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $query = (string) wp_parse_url($endpoint_url, PHP_URL_QUERY);
            if ('' === $query) {
                continue;
            }

            parse_str($query, $query_args);
            $token = isset($query_args['ultracache_esi']) && is_string($query_args['ultracache_esi'])
                ? rawurldecode($query_args['ultracache_esi'])
                : '';
            if ('' === $token) {
                continue;
            }

            $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token($token);
            if (is_wp_error($decoded)) {
                continue;
            }
            $trusted_count++;

            $definition = is_array($decoded['definition'] ?? null) ? $decoded['definition'] : array();
            $fragment_id = sanitize_key((string) ($definition['id'] ?? ''));
            if ('' !== $fragment_id) {
                $fragment_ids[$fragment_id] = true;
            }
            if ('private' === (string) ($definition['scope'] ?? '')) {
                $private_count++;
                $private_urls[$endpoint_url] = 1 + ($private_urls[$endpoint_url] ?? 0);
            } else {
                $public_count++;
                $ttl = max(0, (int) ($definition['ttl'] ?? 300));
                $ttl_values[] = $ttl;
            }
        }

        if (0 === $trusted_count) { return array(); }
        $metadata = array(
            'version'                 => 4,
            'fragmentCount'           => $trusted_count,
            'publicCount'             => $public_count,
            'privateCount'            => $private_count,
            'uniqueFragmentCount'     => count($fragment_ids),
            'woocommerceMiniCart'     => isset($fragment_ids['woocommerce-mini-cart']),
            'minTtl'                  => empty($ttl_values) ? 0 : min($ttl_values),
            'maxTtl'                  => empty($ttl_values) ? 0 : max($ttl_values),
        );
        if ($private_urls && Ultra_Cache_Varnish_Delivery::is_declared()) {
            $pointer = Ultra_Cache_Varnish_Delivery::create('' !== $page_url ? $page_url : $this->get_current_request_url(),
                $this->get_settings(), $private_urls, array_merge($publication_context, array('generation' => hash('sha256', $identity_html))));
            if (!is_wp_error($pointer)) { $metadata = array_merge($metadata, $pointer); }
            else { do_action('ultracache_esi_endpoint_error', $pointer, 'delivery-manifest'); }
        }
        return $metadata;
    }

    /** Escape ESI syntax only inside the fallback wrapper UltraCache creates. */
    private function escape_varnish_esi_fallback($fallback)
    {
        $fallback = preg_replace_callback('/<\s*(\/?)\s*esi:/i', static function ($match) {
            return '&lt;' . (!empty($match[1]) ? '/' : '') . 'esi:';
        }, (string) $fallback);
        return (string) preg_replace('/<!--\s*esi\b/i', '&lt;!--esi', (string) $fallback);
    }

    /** Recount/reconcile our issued wrappers; every byte outside them belongs to its producer. */
    private function reconcile_issued_varnish_esi_blocks($html)
    {
        $this->ultracache_preserved_esi_usage = array(0, 0);
        $ranges = array();
        foreach ($this->ultracache_issued_esi_directives as $directive => $issued) {
            $offset = 0;
            while (false !== ($start = strpos($html, $directive, $offset))) {
                $after = $start + strlen($directive);
                $whitespace = strspn($html, " \t\r\n\f", $after);
                $opening = $after + $whitespace;
                if ('<esi:remove>' !== substr($html, $opening, strlen('<esi:remove>'))) { $offset = $after; continue; }
                $content = $opening + strlen('<esi:remove>');
                $cursor = $content; $depth = 1; $end = false;
                // A later transform can wrap an already-issued fallback. Its
                // first closing tag belongs to the inner block, not this owner.
                while (preg_match('~</?esi:remove>~i', $html, $tag, PREG_OFFSET_CAPTURE, $cursor)) {
                    $depth += '/' === $tag[0][0][1] ? -1 : 1;
                    if (0 === $depth) { $end = $tag[0][1]; break; }
                    $cursor = $tag[0][1] + strlen($tag[0][0]);
                }
                if (false === $end) { break; }
                $ranges[] = array($start, $end + strlen('</esi:remove>'), $directive, substr($html, $content, $end - $content), substr($html, $after, $whitespace),
                    is_array($issued) ? ($issued['fragmentId'] ?? '') : '');
                $offset = $end + strlen('</esi:remove>');
            }
        }
        usort($ranges, static function ($a, $b) { return $a[0] <=> $b[0]; });
        $max_fragments = ultracache_varnish_esi_get_max_parent_fragments();
        $max_bytes = ultracache_varnish_esi_get_max_parent_directive_bytes();
        $output = ''; $cursor = 0; $rejected = array();
        foreach ($ranges as list($start, $end, $directive, $fallback, $whitespace, $fragment_id)) {
            if ($start < $cursor) { continue; } // An inner span is already inside the outer fallback.
            $fallback = $this->escape_varnish_esi_fallback($fallback);
            $replacement = $fallback;
            if (!ultracache_esi_parent_limit_exceeded($this->ultracache_preserved_esi_usage[0], $this->ultracache_preserved_esi_usage[1], strlen($directive), $max_fragments, $max_bytes)) {
                $this->ultracache_preserved_esi_usage[0]++;
                $this->ultracache_preserved_esi_usage[1] += strlen($directive);
                $replacement = $directive . $whitespace . '<esi:remove>' . $fallback . '</esi:remove>';
            } else {
                ultracache_esi_note_parent_limit($rejected, 'varnish', $fragment_id,
                    $this->ultracache_preserved_esi_usage[0], $this->ultracache_preserved_esi_usage[1], strlen($directive));
            }
            $output .= substr($html, $cursor, $start - $cursor) . $replacement;
            $cursor = $end;
        }
        ultracache_esi_report_parent_limits('varnish', 'parent-reconciliation', $max_fragments, $max_bytes,
            $this->ultracache_preserved_esi_usage, $rejected, $this->get_current_request_url());
        return $output . substr($html, $cursor);
    }

}
