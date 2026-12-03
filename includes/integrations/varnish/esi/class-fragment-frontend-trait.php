<?php
/** Public placements for the common fragment operation; no visitor values enter the parent. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Engine_Fragment_Frontend_Trait
{
    private $ultracache_issued_ajax_placeholders = array();
    private $ultracache_ajax_manifest_markup = '';

    /** Read the writer's owned data block, without interpreting arbitrary page content. */
    private function read_fragment_ajax_manifest($html)
    {
        $processor = new WP_HTML_Tag_Processor($html);
        $manifest = null;
        while ($processor->next_tag('SCRIPT')) {
            if ('1' !== $processor->get_attribute('data-ultracache-fragment-delivery')) { continue; }
            if (null !== $manifest || 'application/json' !== $processor->get_attribute('type')) {
                return new WP_Error('warm_fragment_manifest_invalid', 'The published fragment manifest is invalid.');
            }
            $manifest = json_decode($processor->get_modifiable_text(), true);
            if (!is_array($manifest) || 1 !== ($manifest['version'] ?? null)
                || !is_array($manifest['placements'] ?? null) || !is_array($manifest['public'] ?? null)
                || !(null === ($manifest['batch'] ?? null) || is_string($manifest['batch']))) {
                return new WP_Error('warm_fragment_manifest_invalid', 'The published fragment manifest is invalid.');
            }
        }
        return $manifest;
    }

    /** Shared signature/membership reader; no requests, renders or cache writes. */
    public function inspect_fragment_placements($url, $html)
    {
        $manifest = $this->read_fragment_ajax_manifest($html);
        if (is_wp_error($manifest)) { return $manifest; }
        $plan = array('public' => array(), 'private' => array(), 'batch' => null, 'batchToken' => null);
        if (null === $manifest) { return $plan; }
        $private = array(); $public = array(); $declared_public = array();
        foreach ($manifest['placements'] as $key => $placement) {
            $relative = is_array($placement) ? ($placement['url'] ?? null) : null;
            $parts = is_string($relative) ? wp_parse_url($relative) : false;
            $query = array();
            if (is_array($parts)) { parse_str($parts['query'] ?? '', $query); }
            if (!is_string($relative) || !str_starts_with($relative, '/') || str_starts_with($relative, '//')
                || !is_array($parts) || isset($parts['host']) || isset($parts['fragment'])
                || ($parts['path'] ?? '') !== wp_parse_url(home_url('/'), PHP_URL_PATH)
                || !is_string($query['ultracache_esi'] ?? null)
                || http_build_query($query, '', '&', PHP_QUERY_RFC3986) !== ($parts['query'] ?? '')
                || !is_string($key) || !hash_equals(hash('sha256', $relative), $key)) {
                return new WP_Error('warm_fragment_manifest_invalid', 'The published fragment placement is invalid.');
            }
            $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token($query['ultracache_esi']);
            if (is_wp_error($decoded)) { return $decoded; }
            $definition = $decoded['definition'];
            $is_public = 'public' === $definition['scope'];
            $comparison_query = class_exists('Ultra_Cache_Part_Delivery_Preview', false)
                && Ultra_Cache_Part_Delivery_Preview::matches($query['ultracache_part_measure'] ?? null);
            if (($placement['component'] ?? '') !== $definition['id'] || 'ajax' !== ultracache_fragment_delivery_mode($definition)
                || !ultracache_fragment_definition_is_enabled($definition)
                || count($query) !== ($is_public ? 1 : 2) + ($comparison_query ? 1 : 0)
                || (!$is_public && 'private' !== ($query['esi_scope'] ?? null))) {
                return new WP_Error('warm_fragment_context_changed', 'The selected fragment context is no longer available.');
            }
            if ($is_public) {
                if (($manifest['public'][$key] ?? null) !== $relative) {
                    return new WP_Error('warm_fragment_manifest_invalid', 'The published public fragment placement is invalid.');
                }
                $declared_public[$key] = true;
            }
            if ($is_public) { $public[$relative] = $definition['id']; }
            else { $private[$relative] = $definition['id']; }
        }
        if (array_diff_key($manifest['public'], $declared_public)) {
            return new WP_Error('warm_fragment_manifest_invalid', 'The published public fragment set is invalid.');
        }
        if ($private) {
            $batch_url = $manifest['batch'] ?? null;
            $parts = is_string($batch_url) ? wp_parse_url($batch_url) : false;
            $query = array();
            if (is_array($parts)) { parse_str($parts['query'] ?? '', $query); }
            $comparison_query = class_exists('Ultra_Cache_Part_Delivery_Preview', false)
                && Ultra_Cache_Part_Delivery_Preview::matches($query['ultracache_part_measure'] ?? null);
            if (!is_array($parts) || isset($parts['host']) || isset($parts['fragment'])
                || ($parts['path'] ?? '') !== wp_make_link_relative(site_url('/index.php'))
                || count($query) !== 1 + ($comparison_query ? 1 : 0) || !is_string($query['ultracache_fragment_delivery'] ?? null)
                || http_build_query($query, '', '&', PHP_QUERY_RFC3986) !== ($parts['query'] ?? '')) {
                return new WP_Error('warm_fragment_manifest_invalid', 'The published fragment batch is invalid.');
            }
            $decoded = Ultra_Cache_Varnish_Delivery::decode_fragment_batch($query['ultracache_fragment_delivery']);
            if (is_wp_error($decoded)) { return $decoded; }
            if ($decoded['sourceUrl'] !== wp_make_link_relative(ultracache_normalize_cache_significant_page_url($url, $this->get_settings()))) {
                return new WP_Error('warm_fragment_context_changed', 'The published fragment batch belongs to another page.');
            }
            if (array_diff_key($decoded['fragments'], $private) || array_diff_key($private, $decoded['fragments'])) {
                return new WP_Error('fragment_manifest_membership', 'The signed batch and actual private placements differ.');
            }
            $plan['batch'] = $batch_url; $plan['batchToken'] = $query['ultracache_fragment_delivery'];
        }
        $plan['public'] = $public; $plan['private'] = $private;
        return $plan;
    }
    public function enqueue_fragment_delivery_runtime()
    {
        if (!ultracache_fragment_ajax_is_selected() || is_admin() || wp_doing_ajax() || wp_doing_cron()
            || Ultra_Cache_Varnish_Delivery::is_fragment_operation()
            || ultracache_should_bypass_logged_in_frontend_optimizations()) { return false; }
        $enqueued = $this->ultracache_enqueue_frontend_js_helper('ultracache-fragment-delivery', 'fragment-delivery.js', array(), false);
        if (!empty($this->get_settings()['protect_elementor_compatibility']) && class_exists('Elementor\\Plugin')) {
            $this->ultracache_enqueue_frontend_js_helper('ultracache-elementor-fragment-events', 'elementor-fragment-events.js', array('jquery'), false);
        }
        return $enqueued;
    }

    public function enqueue_yith_wishlist_fragment_runtime()
    {
        if ($this->ultracache_is_frontend_runtime_module_requested('ultracache-fragment-delivery')
            && Ultra_Cache_ESI_YITH_Wishlist::ajax_selected()) {
            $this->ultracache_enqueue_frontend_js_helper('ultracache-yith-wishlist-fragment-events', 'yith-wishlist-fragment-events.js', array('jquery', 'wp-hooks'), false);
        }
    }

    /** Only a registered, selected component can emit an owned placement. */
    public function get_fragment_ajax_placeholder($token)
    {
        $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
        $decoded = $registry->decode_context_token($token);
        if (is_wp_error($decoded)) { return $decoded; }
        $definition = $decoded['definition'];
        if ('ajax' !== ultracache_fragment_delivery_mode($definition) || !ultracache_fragment_definition_is_enabled($definition)) {
            return new WP_Error('ultracache_fragment_delivery_unavailable', 'The selected fragment delivery is unavailable.');
        }
        $args = array('ultracache_esi' => $token);
        if ('private' === $definition['scope']) { $args['esi_scope'] = 'private'; }
        $url = wp_make_link_relative(add_query_arg($args, home_url('/')));
        if (class_exists('Ultra_Cache_Part_Delivery_Preview', false)) { $url = Ultra_Cache_Part_Delivery_Preview::append($url); }
        $key = hash('sha256', $url);
        // A private renderer's current output is never a shared fallback.
        $fallback = ultracache_render_varnish_esi_fragment_fallback_safely($registry, $definition, $decoded['context']);
        if (is_wp_error($fallback)) { return $fallback; }
        if ('' === $fallback) { $fallback = '<span role="status">' . esc_html__('Loading…', 'ultracache') . '</span>'; }
        $start = '<!--ultracache-fragment-start:v1:' . $key . '-->';
        $markup = $start . $fallback
            . '<!--ultracache-fragment-end:v1:' . $key . '-->';
        $this->ultracache_issued_ajax_placeholders[$start] = array('key' => $key, 'url' => $url,
            'component' => $definition['id'], 'scope' => $definition['scope']);
        return $markup;
    }

    /** The final page asks only for its actual placements and deduplicates repeated descriptors. */
    private function apply_fragment_ajax_manifest($html, $page_url = '', array $publication_context = array())
    {
        if (!is_string($html) || !$this->ultracache_issued_ajax_placeholders) { return $html; }
        if ('' !== $this->ultracache_ajax_manifest_markup) {
            $html = str_replace($this->ultracache_ajax_manifest_markup, '', $html);
        }
        $placements = array(); $private = array(); $public = array();
        $timings = (array) ($this->get_settings()['fragment_ajax_timing'] ?? array());
        $subset_available = Ultra_Cache_Public_Selection_Registration::fragment_subset_is_available();
        foreach ($this->ultracache_issued_ajax_placeholders as $markup => $placement) {
            $count = substr_count($html, $markup);
            if (!$count) { continue; }
            $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($placement['component']);
            $placements[$placement['key']] = array('url' => $placement['url'], 'component' => $placement['component'],
                'timing' => $timings[$placement['component']] ?? array('trigger' => 'immediate', 'delayMs' => 0),
                'cookieNames' => array_values((array) ($definition['cookie_names'] ?? array())),
                'cookiePrefixes' => array_values((array) ($definition['cookie_prefixes'] ?? array())));
            if ('private' === $placement['scope']) {
                $timing = $placements[$placement['key']]['timing'];
                if (!$subset_available && ('immediate' !== $timing['trigger'] || $timing['delayMs'] > 0)) {
                    return new WP_Error('ultracache_fragment_subset_unavailable', 'Update the connected cache integration before scheduling private Ajax parts.');
                }
                $private[$placement['url']] = ($private[$placement['url']] ?? 0) + $count;
            }
            else { $public[$placement['key']] = $placement['url']; }
        }
        if (!$placements) { return $html; }
        ksort($private, SORT_STRING);
        $indices = array_flip(array_keys($private));
        foreach ($placements as &$placement) {
            if (isset($indices[$placement['url']])) { $placement['batchIndex'] = $indices[$placement['url']]; }
        }
        unset($placement);
        $batch = null;
        if ($private) {
            $batch = Ultra_Cache_Varnish_Delivery::create_fragment_batch('' !== $page_url ? $page_url : $this->get_current_request_url(),
                $this->get_settings(), $private, $publication_context);
            if (is_wp_error($batch)) {
                do_action('ultracache_esi_endpoint_error', $batch, 'fragment-placement');
                return $batch;
            }
        }
        $json = wp_json_encode(array('version' => 1, 'batch' => is_array($batch) ? $batch['url'] : null,
            'placements' => $placements, 'public' => $public, 'batchSubset' => $subset_available,
            'errorText' => __('This section could not be refreshed.', 'ultracache')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (!is_string($json)) { return new WP_Error('ultracache_fragment_manifest_failed', 'The fragment placement could not be encoded.'); }
        $this->ultracache_ajax_manifest_markup = '<script type="application/json" data-ultracache-fragment-delivery="1">' . $json . '</script>';
        $position = strripos($html, '</body>');
        $html = false === $position ? $html . $this->ultracache_ajax_manifest_markup
            : substr_replace($html, $this->ultracache_ajax_manifest_markup, $position, 0);
        return $this->ultracache_ensure_frontend_runtime_module_in_html($html, 'ultracache-fragment-delivery');
    }
}
