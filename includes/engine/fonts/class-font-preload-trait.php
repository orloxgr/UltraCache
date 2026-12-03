<?php
/**
 * Font stylesheet enqueues and delayed-source delivery helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Font_Preload_Trait
{

    public function filter_google_fonts_resource_hints($urls, $relation_type)
    {
        if (!is_array($urls)) {
            return $urls;
        }

        $relation_type = strtolower((string) $relation_type);
        if (!in_array($relation_type, array('dns-prefetch', 'preconnect'), true)) {
            return $urls;
        }

        if ((function_exists('is_admin') && is_admin()) || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return $urls;
        }

        $settings = $this->get_settings();
        if (empty($settings['google_fonts_local_optimization'])) {
            return $urls;
        }

        $filtered = array();
        foreach ($urls as $key => $value) {
            if ($this->is_google_fonts_resource_hint_value($value)) {
                continue;
            }

            $filtered[$key] = $value;
        }

        return $filtered;
    }


    private function is_google_fonts_resource_hint_value($value)
    {
        if (is_string($value)) {
            return $this->is_google_fonts_resource_hint_url($value);
        }

        if (is_array($value)) {
            foreach (array('href', 'url', 0) as $key) {
                if (isset($value[$key]) && is_string($value[$key]) && $this->is_google_fonts_resource_hint_url($value[$key])) {
                    return true;
                }
            }
        }

        return false;
    }


    private function is_google_fonts_resource_hint_url($url)
    {
        $url = $this->decode_google_fonts_html_url((string) $url);
        if ('' === $url) {
            return false;
        }

        if (0 === strpos($url, '//')) {
            $url = 'https:' . $url;
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ('' === $host) {
            $fallback_host = ltrim($url, '/');
            $cut_at = strlen($fallback_host);

            foreach (array('/', '?', '#') as $separator) {
                $position = strpos($fallback_host, $separator);
                if (false !== $position && $position < $cut_at) {
                    $cut_at = $position;
                }
            }

            $host = strtolower(trim(substr($fallback_host, 0, $cut_at)));
        }

        return in_array($host, array('fonts.googleapis.com', 'fonts.gstatic.com'), true);
    }

    public function enqueue_runtime_font_helpers()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return;
        }

        $settings = $this->get_settings();
        $policy = $this->get_font_optimization_policy($settings);

        $has_dynamic_fonts = !empty($policy['delay_icon_fonts']) && !empty($settings['delay_icon_fonts_list']);
        if ($has_dynamic_fonts || !empty($policy['runtime_rewrite']) || !empty($policy['font_display_css']) || !empty($policy['google_fonts_local'])) {
            $this->ultracache_enqueue_frontend_js_helper('ultracache-stylesheet-load-state', 'stylesheet-load-state.js', array(), false);
            $reporter = 'ultracache-frontend-error-reporter';
            if ($this->ultracache_enqueue_frontend_js_helper($reporter, 'frontend-error-reporter.js', array(), false)) {
                $this->ultracache_add_frontend_js_helper_data($reporter, 'ultracacheFrontendErrorReporterConfig', Ultra_Cache_Frontend_Error_Reporter::config());
            }
        }

        if (!empty($policy['delay_icon_fonts'])) {
            $patterns = isset($settings['delay_icon_fonts_list']) && is_array($settings['delay_icon_fonts_list'])
                ? array_values(array_filter(array_map('sanitize_text_field', $settings['delay_icon_fonts_list'])))
                : array();
            $exclude_patterns = isset($settings['delay_icon_fonts_exclude_list']) && is_array($settings['delay_icon_fonts_exclude_list'])
                ? array_values(array_filter(array_map('sanitize_text_field', $settings['delay_icon_fonts_exclude_list'])))
                : array();

            if (!empty($patterns)) {
                $this->ultracache_enqueue_frontend_js_helper('ultracache-font-delay-source-events', 'font-delay-source-events.js', array(), false);
                $cssom_delay_handle = 'ultracache-font-delay-cssom';
                $this->ultracache_enqueue_frontend_js_helper($cssom_delay_handle, 'font-delay-cssom.js', array(), false);
                $this->ultracache_add_frontend_js_helper_data($cssom_delay_handle, 'ultracacheFontDelayCssomConfig', array(
                    'patterns' => $patterns, 'excludePatterns' => $exclude_patterns,
                ));
                $dynamic_icon_handle = 'ultracache-dynamic-icon-font-delay';
                if ($this->ultracache_enqueue_frontend_js_helper($dynamic_icon_handle, 'dynamic-icon-font-delay.js', array(), false)) {
                    $this->ultracache_add_frontend_js_helper_data($dynamic_icon_handle, 'ultracacheDynamicIconFontDelayConfig', array(
                        'patterns'        => $patterns,
                        'excludePatterns' => $exclude_patterns,
                    ));
                }
            }
        }

        // Runtime href rewriting does not independently request font-display.
        // Only the current explicit display/self-hosted policy owns that change.
        if (!empty($policy['font_display_css']) || !empty($policy['google_fonts_local'])) {
            $cssom_handle = 'ultracache-font-display-cssom-patch';
            $this->ultracache_enqueue_frontend_js_helper($cssom_handle, 'font-display-cssom-patch.js', array(), false);
            $this->ultracache_add_frontend_js_helper_data($cssom_handle, 'ultracacheFontDisplayCssomConfig', array(
                'replaceBlockingFontDisplay' => !empty($policy['font_display']),
                'normalizeFontDisplayCss' => !empty($policy['font_display_css']),
                'localGoogleFonts' => !empty($policy['google_fonts_local']),
                'imports' => Ultra_Cache_Runtime_Font_CSS::config(),
            ));
        }
        if (!empty($policy['runtime_rewrite'])) {
            $this->ultracache_enqueue_frontend_js_helper('ultracache-runtime-font-css-map', 'runtime-font-css-map.js', array(), false);
        }
    }

    /** Keep the existing native bundle and its configs ahead of author CSS creation. */
    private function prepare_font_display_native_source_bootstrap($html, $relocate = true)
    {
        $spans = $this->ultracache_collect_script_tag_spans($html);
        $handle = 'ultracache-runtime-native';
        $owned = false;
        foreach ($spans as $span) {
            if ($handle . '-js' !== $this->extract_attribute_from_html_tag($span['open'], 'id')
                || 'native' !== $this->extract_attribute_from_html_tag($span['open'], 'data-ultracache-runtime-bundle')) { continue; }
            $modules = explode(',', (string) $this->extract_attribute_from_html_tag($span['open'], 'data-ultracache-modules'));
            if (in_array('font-display-cssom-patch', $modules, true) || in_array('font-delay-source-events', $modules, true)) { $owned = true; break; }
        }
        if (!$owned) { return $html; }
        // Parsed source pauses have the actual native helper packet as owner.
        $html = $this->prepare_static_google_integrity_links($html);
        // Collector subsystems own their CSS edits, but the shared source
        // runtime packet is positioned once, after their groups compose.
        if (!$relocate) { return $html; }
        $spans = $this->ultracache_collect_script_tag_spans($html);
        $packet = '';
        $moves = array();
        foreach ($spans as $span) {
            $id = (string) $this->extract_attribute_from_html_tag($span['open'], 'id');
            if (preg_match('/^' . preg_quote($handle, '/') . '-js(?:-before|-after|-extra|-translations)?$/D', $id)) {
                // Preserve original bodies, nonce/CSP attributes and companion order.
                $packet .= $span['tag'];
                $moves[] = $span;
            }
        }
        $offset = (int) $spans[0]['offset'];
        // Failed parser-created prepared stylesheets can finish before a later
        // script. Install their event owner before the first such LINK too.
        foreach (ultracache_scan_raw_html_tags($html, array('link')) as $tag) {
            if (!empty($tag['closing'])) { continue; }
            $link = new WP_HTML_Tag_Processor($tag['raw']);
            if ($link->next_tag('LINK') && (null !== $link->get_attribute('data-ultracache-font-delay-root') || null !== $link->get_attribute('data-ultracache-google-sri-pause'))) {
                $offset = min($offset, (int) $tag['offset']);
                break;
            }
        }
        foreach (array_reverse($moves) as $span) {
            $html = substr_replace($html, '', $span['offset'], strlen($span['tag']));
        }
        return substr($html, 0, $offset) . $packet . substr($html, $offset);
    }

    /** Publish after ordinary style enqueues, immediately before lane finalization. */
    public function prepare_runtime_font_css_map_data()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) { return; }
        $policy = $this->get_font_optimization_policy();
        if (empty($policy['runtime_rewrite'])) { return; }
        $this->ultracache_add_frontend_js_helper_data('ultracache-runtime-font-css-map', 'ultracacheRuntimeFontCssMapConfig', $this->get_runtime_font_css_url_map_enqueue_data());
    }

    private function get_runtime_font_css_url_map_enqueue_data()
    {
        $map = array(); $integrity = array();
        $policy = $this->get_font_optimization_policy();
        if (!empty($policy['font_css_links'])) {
            // History identifies sources. Its old generated URL is never output.
            $known = array_merge($this->get_runtime_local_font_css_url_map(), $this->runtime_font_css_url_map_current_request);
            $sources = array_merge(array_keys($known), $this->collect_enqueued_local_stylesheet_urls_for_font_display_patch());
            $entry = $this->get_frontpage_css_manifest_entry($this->get_current_request_url());
            $sources = array_merge($sources, (array) ($entry['sourceUrls'] ?? array()));
            foreach (array_unique(array_filter(array_map('strval', $sources))) as $source) {
                $source = $this->normalize_public_resource_url($source);
                $failure = '';
                $asset = $this->get_runtime_font_css_asset($source, $failure);
                if (empty($asset['css_url']) || $asset['css_url'] === $source) { continue; }
                $map[$source] = (string) $asset['css_url'];
                $integrity[$source] = $asset['integrity'];
            }
        }
        $map = $this->save_runtime_local_font_css_url_map($map);
        return array('map' => $map, 'integrity' => $integrity, 'count' => count($map), 'source' => 'current-source-policy',
            'discovery' => !empty($policy['font_css_links']) ? Ultra_Cache_Runtime_Font_CSS::config() : null);
    }

    public function enqueue_local_font_display_patch_stylesheet()
    {
        // Full output processing normalizes the current CSS after bundling.
        // Do not inject an earlier generated patch into its raw source sequence.
        if ($this->is_css_source_render_request() || $this->buffering || $this->final_page_output_buffer_active || $this->is_runtime_js_scan_request()
            || false !== has_filter('wp_template_enhancement_output_buffer', array($this, 'apply_live_frontend_optimizations_output'))
            || Ultra_Cache_Critical_CSS::has_source_output_buffer()) { return; }
        if ((function_exists('is_admin') && is_admin()) || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return;
        }

        $settings = $this->get_settings();
        if (empty($settings['google_fonts_swap'])) {
            return;
        }

        $source_urls = $this->collect_enqueued_local_stylesheet_urls_for_font_display_patch();
        if (empty($source_urls)) {
            return;
        }

        $asset = $this->build_combined_local_font_display_patch_asset($source_urls);
        if (empty($asset['css_url'])) {
            return;
        }

        $href = esc_url_raw((string) $asset['css_url']);
        if ('' === $href) {
            return;
        }

        wp_register_style(
            'ultracache-font-display-patch',
            $href,
            array(),
            defined('ULTRACACHE_VERSION') ? ULTRACACHE_VERSION : null
        );
        wp_enqueue_style('ultracache-font-display-patch');
    }

    public function add_local_font_display_patch_style_attributes($html, $handle, $href, $media)
    {
        if (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations()) {
            return $html;
        }

        if ('ultracache-font-display-patch' !== (string) $handle || '' === (string) $html) {
            return $html;
        }

        if ($this->html_tag_processor_available()) {
            try {
                $processor = new WP_HTML_Tag_Processor((string) $html);
                if ($processor->next_tag('LINK')) {
                    $processor->set_attribute('data-ultracache-font-display-patch', '1');
                    $processor->set_attribute('data-ultracache-css-role', 'font-display-patch');
                    $updated = $processor->get_updated_html();
                    return is_string($updated) && '' !== $updated ? $updated : $html;
                }
            } catch (\Throwable $e) {
                return $html;
            }
        }

        // Supported WordPress versions provide WP_HTML_Tag_Processor. If it is unavailable or cannot process the tag, keep the original WordPress-generated markup instead of using a raw regex fallback.
        return $html;
    }


    /** Retire companions only after their active source was replaced by a bundle. */
    private function retire_bundled_source_font_companions($html, array $sources)
    {
        $retired = array();
        foreach ($sources as $source) {
            $source = $this->normalize_public_resource_url($source);
            $asset = $this->delayed_font_css_assets_current_request[$source] ?? array();
            if (empty($asset['delayedFontUrl']) || empty($asset['css_url']) || $this->html_link_href_exists($html, $asset['css_url'])) {
                continue;
            }
            $retired[$this->normalize_public_resource_url($asset['delayedFontUrl'])] = true;
        }
        if (empty($retired)) { return $html; }
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('LINK')) {
            $href = (string) $processor->get_attribute('href');
            $href = $this->normalize_public_resource_url($this->absolutize_public_resource_url($href, home_url('/')));
            if (!isset($retired[$href])) { continue; }
            foreach (array('href', 'rel', 'as', 'data-ultracache-delayed-icon-fonts', 'data-ultracache-async-css-fallback') as $attribute) {
                $processor->remove_attribute($attribute);
            }
            $processor->set_attribute('data-ultracache-delayed-font-replaced-by-bundle', '1');
        }
        return $processor->get_updated_html();
    }

    /** Every actual delayed link needs the same delivery when JavaScript is off. */
    private function ensure_delayed_font_noscript_links($html)
    {
        $managed = array(); $fallbacks = array();
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('LINK')) {
            $href = (string) $processor->get_attribute('href');
            if ('' === $href) { continue; }
            $href = $this->normalize_public_resource_url($this->absolutize_public_resource_url($href, home_url('/')));
            if (null !== $processor->get_attribute('data-ultracache-delayed-icon-fonts')) {
                $media = trim((string) $processor->get_attribute('data-ultracache-target-media'));
                $media = '' !== $media ? $media : 'all';
                $managed[$href . '|' . $media] = array($href, $media);
            } elseif (null !== $processor->get_attribute('data-ultracache-async-css-fallback')) {
                $media = trim((string) $processor->get_attribute('media'));
                $fallbacks[$href . '|' . ('' !== $media ? $media : 'all')] = true;
            }
        }
        $markup = '';
        foreach ($managed as $key => $entry) {
            if (!isset($fallbacks[$key])) { $markup .= $this->build_async_css_noscript_fallback_link($entry[0], $entry[1]); }
        }
        if ('' === $markup) { return $html; }
        $updated = $this->insert_html_before_closing_head($html, $markup);
        return $updated !== $html ? $updated : $html . "\n" . $markup;
    }

    private function inject_delayed_font_css_links($html, array $assets, $id_prefix = 'ultracache-delayed-font-css')
    {
        $links = array();
        $existing = array();
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('LINK')) {
            if (null === $processor->get_attribute('data-ultracache-delayed-icon-fonts')) {
                continue;
            }
            $href = (string) $processor->get_attribute('href');
            $href = $this->normalize_public_resource_url($this->absolutize_public_resource_url($href, home_url('/')));
            $target = trim((string) $processor->get_attribute('data-ultracache-target-media'));
            $existing[$href . '|' . ('' !== $target ? $target : 'all')] = true;
        }
        foreach ($assets as $asset) {
            $url = isset($asset['delayedFontUrl']) ? (string) $asset['delayedFontUrl'] : '';
            if ('' === $url) {
                continue;
            }
            $media = isset($asset['sourceMedia']) && is_string($asset['sourceMedia']) ? trim($asset['sourceMedia']) : '';
            $media = '' !== $media ? $media : 'all';
            $key = $this->normalize_public_resource_url($url) . '|' . $media;
            if (isset($existing[$key])) {
                continue;
            }
            $id = (string) $id_prefix . '-' . substr(hash('sha256', $key), 0, 16);
            // Intentional final HTML output: the selected font faces are only
            // known after reading this rendered page's stylesheet links, after
            // WordPress's enqueue phase. Emit their real CSS rather than skip
            // the selected extraction because an earlier enqueue was impossible.
            // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
            $links[$key] = '<link rel="stylesheet" id="' . esc_attr($id) . '" href="' . esc_url($url)
                . '" media="print" data-ultracache-target-media="' . esc_attr($media)
                . '" data-ultracache-delayed-icon-fonts="1" data-ultracache-css-role="delayed-fonts-css"'
                . ' data-ultracache-delayed-font-source="' . esc_url($url) . '"'
                . ' data-ultracache-css-async-reason="delayed-fonts">'
                . $this->build_async_css_noscript_fallback_link($url, $media);
        }
        if (empty($links)) {
            return $html;
        }
        $markup = implode("\n", $links);
        $updated = $this->insert_html_before_closing_head($html, $markup);
        // Rendered fragments need the same linked asset even without a head.
        return $updated !== $html ? $updated : $html . "\n" . $markup;
    }
}
