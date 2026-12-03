<?php
/**
 * LCP preload candidate parsing, validation, and injection helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_LCP_Preload_Trait
{
private function inject_manual_critical_preload_links($html, array $settings = array())
    {
        if (false === stripos((string) $html, '</head>')) {
            return $html;
        }

        $links = array();
        $resource_lines = isset($settings['critical_resource_preload_list']) && is_array($settings['critical_resource_preload_list']) ? $settings['critical_resource_preload_list'] : array();

        foreach ($resource_lines as $line) {
            $candidate = $this->parse_critical_preload_line($line, '');
            if (!empty($candidate['url'])) {
                $links[] = $candidate;
            }
        }

        $html = $this->inject_critical_preload_link_candidates($html, $links);
        if (!$links) { return $html; }

        // An explicitly selected SR7 JSON uses the same native transport as its
        // consumer, including a later consumer absent from the initial DOM.
        $native = array(); $selected = array();
        foreach ($this->get_sr7_pending_module_fetches($html) as $id) {
            $native[$this->normalize_public_resource_url($this->get_sr7_module_fetch_url($id))] = $id;
        }
        $native_tools = false;
        foreach (ultracache_scan_raw_html_tags($html, array('script')) as $tag) {
            if (!empty($tag['closing'])) { continue; }
            if ('tp-tools' === $this->extract_attribute_from_html_tag($tag['raw'], 'data-ultracache-handle')
                || 'tp-tools-js' === $this->extract_attribute_from_html_tag($tag['raw'], 'id')) {
                $native_tools = true; break;
            }
        }
        // Match this site's real REST route, including plain permalinks. A
        // generic fetch keeps its link when no provider transport is delivered.
        $template = preg_quote($this->normalize_public_resource_url($this->get_sr7_module_fetch_url('ULTRACACHE_MODULE_ID')), '~');
        $module_pattern = '~^' . str_replace('ULTRACACHE_MODULE_ID', '([0-9]+)', $template) . '$~D';
        foreach ($links as $candidate) {
            if ('fetch' !== $candidate['as']) { continue; }
            $url = $this->normalize_public_resource_url($candidate['url']);
            if (isset($native[$url])) { $selected[] = $native[$url]; }
            elseif ($native_tools && preg_match($module_pattern, $url, $match)) { $selected[] = $match[1]; }
        }
        return $selected ? $this->inject_sr7_native_module_fetches($html, $selected) : $html;
    }

private function parse_critical_preload_line($line, $forced_as = '')
    {
        $line = trim((string) $line);
        if ('' === $line || '#' === $line[0]) {
            return array('url' => '', 'as' => '');
        }

        $as = strtolower(trim((string) $forced_as));
        $url = $line;

        if (preg_match('/^(script|style|image|font|fetch|document)\s+(.+)$/i', $line, $matches)) {
            $as = strtolower((string) $matches[1]);
            $url = trim((string) $matches[2]);
        }

        $url = $this->absolutize_public_resource_url($url, home_url('/'));
        if ('' === $url || 0 === strpos($url, 'data:') || 0 === strpos($url, '#')) {
            return array('url' => '', 'as' => '');
        }

        if ('' === $as) {
            $as = $this->infer_preload_as_from_url($url);
        }

        return array('url' => $url, 'as' => $as);
    }

private function infer_preload_as_from_url($url)
    {
        $path = strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH));
        if (preg_match('/\.css$/', $path)) {
            return 'style';
        }
        if (preg_match('/\.js$/', $path)) {
            return 'script';
        }
        if (preg_match('/\.(woff2?|ttf|otf)$/', $path)) {
            return 'font';
        }
        if (preg_match('/\.(avif|webp|png|jpe?g|gif|svg)$/', $path)) {
            return 'image';
        }

        return 'fetch';
    }

private function inject_critical_preload_link_candidates($html, array $candidates)
    {
        if (empty($candidates) || false === stripos((string) $html, '</head>')) {
            return $html;
        }

        $tags = array();
        $seen = array();
        foreach ($candidates as $candidate) {
            $url = isset($candidate['url']) ? esc_url((string) $candidate['url']) : '';
            $as = isset($candidate['as']) ? strtolower(trim((string) $candidate['as'])) : 'fetch';
            if (!in_array($as, array('script', 'style', 'image', 'font', 'fetch', 'document'), true)) {
                $as = 'fetch';
            }
            $identity = $as . '|' . $this->normalize_public_resource_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));
            if ('' === $url || isset($seen[$identity])) { continue; }
            $credentials = in_array($as, array('font', 'fetch'), true) ? 'anonymous' : 'none';
            $seen[$identity] = true;
            $existing = $this->find_equivalent_resource_preload($html, $url, $as, $credentials);
            if ($existing) {
                $existing->set_attribute('data-ultracache-critical-chain', '1');
                if ('image' === $as) { $existing->set_attribute('fetchpriority', 'high'); }
                $html = $existing->get_updated_html();
                continue;
            }

            $attrs = 'rel="preload" as="' . esc_attr($as) . '" href="' . $url . '"';
            if ('image' === $as) {
                $attrs .= ' fetchpriority="high"';
            } elseif ('font' === $as) {
                $extension = strtolower(pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                $font_types = array('woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf');
                if (isset($font_types[$extension])) { $attrs .= ' type="' . esc_attr($font_types[$extension]) . '"'; }
                $attrs .= ' crossorigin';
            } elseif ('fetch' === $as) {
                $attrs .= ' crossorigin';
            }

            // This injects a final-HTML preload discovered after LCP/critical-chain analysis.
            // It is not an enqueued stylesheet/script, so wp_enqueue_style() / wp_enqueue_script() is not applicable.
            // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Adds a post-render critical-chain preload after LCP analysis, outside the enqueue lifecycle.
            $tags[] = '<link ' . $attrs . ' data-ultracache-critical-chain="1">';
        }

        if (empty($tags)) {
            return $html;
        }

        return $this->insert_html_before_closing_head($html, implode("\n", $tags));
    }

private function inject_safe_lcp_priority_preloads($html, $require_observed_credentials = false)
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '</head')) {
            return $html;
        }

        // Slider-safe pages must not emit a server-guessed image preload while
        // the runtime request credentials mode is unknown. The browser-observed
        // preload path runs before this method and becomes authoritative once an
        // exact none/anonymous/use-credentials mode has been persisted.
        if ($require_observed_credentials) {
            return $html;
        }

        $manual_candidate = $this->find_manual_lcp_candidate($html);
        if (null !== $manual_candidate && !empty($manual_candidate['url'])) {
            return $this->inject_lcp_preload_link($html, $manual_candidate['url']);
        }

        if ($this->has_manual_lcp_selector_configuration()) {
            $manual_selector_candidates = $this->find_manual_lcp_hero_selector_candidates($html, 1);
            if (!empty($manual_selector_candidates) && !empty($manual_selector_candidates[0]['url'])) {
                return $this->inject_lcp_preload_link($html, $manual_selector_candidates[0]['url']);
            }

            // A selector identifies an element, not an arbitrary descendant image.
            // Dynamic/text targets wait for browser observation instead of falling
            // through to slider-specific or generic image guessing.
            return $html;
        }

        $sr7_confirmed_module_bg_candidates = $this->find_confirmed_sr7_module_bg_lcp_preload_candidates($html, 1);
        if (!empty($sr7_confirmed_module_bg_candidates)) {
            return $this->inject_lcp_preload_link($html, $sr7_confirmed_module_bg_candidates[0]['url']);
        }

        $sr7_first_slide_candidates = $this->find_sr7_first_slide_lcp_candidates($html, 1);
        if (!empty($sr7_first_slide_candidates)) {
            return $this->inject_lcp_preload_link($html, $sr7_first_slide_candidates[0]['url']);
        }

        $sr7_markup_candidates = $this->find_marked_sr7_lcp_preload_candidates($html, 1);
        if (!empty($sr7_markup_candidates)) {
            return $this->inject_lcp_preload_link($html, $sr7_markup_candidates[0]['url']);
        }

        $sr7_static_candidates = $this->find_sr7_static_slide_lcp_candidates($html, 1);
        if (!empty($sr7_static_candidates)) {
            return $this->inject_lcp_preload_link($html, $sr7_static_candidates[0]['url']);
        }

        $sr7_candidate = $this->find_best_sr7_lcp_candidate($html);
        if (null !== $sr7_candidate && !empty($sr7_candidate['url'])) {
            if ($this->is_sr7_generated_image_list_url($sr7_candidate['url']) && empty($sr7_candidate['sr7_verified_first_slide'])) {
                return $html;
            }
            return $this->inject_lcp_preload_link($html, $sr7_candidate['url']);
        }

        return $html;
    }

private function lcp_preload_credentials_mode($attribute)
    {
        if (null === $attribute || false === $attribute) { return 'none'; }
        return 'use-credentials' === strtolower(trim((string) $attribute)) ? 'use-credentials' : 'anonymous';
    }

    /** Preserve the image's source-selection inputs instead of preloading a guessed candidate. */
    private function get_lcp_image_preload_context($html, $src)
    {
        $context = array('responsive' => false, 'credentials' => 'none');
        if (!$this->html_tag_processor_available()) { $context['responsive'] = true; return $context; }
        $normalized_src = $this->normalize_public_resource_url($src);
        try {
            $processor = new WP_HTML_Tag_Processor($html);
            $picture = false;
            $picture_urls = array();
            $picture_sources = array();
            $selection_attributes = static function ($processor, array $names) {
                $attributes = array();
                foreach ($names as $name) {
                    $value = $processor->get_attribute($name);
                    if (null !== $value && false !== $value) { $attributes[$name] = true === $value ? '' : (string) $value; }
                }
                return $attributes;
            };
            while ($processor->next_tag(array('tag_closers' => 'visit'))) {
                $tag = $processor->get_tag();
                if ('PICTURE' === $tag) { $picture = !$processor->is_tag_closer(); $picture_urls = array(); $picture_sources = array(); continue; }
                if ($processor->is_tag_closer() || !in_array($tag, array('IMG', 'SOURCE'), true)) { continue; }
                $srcset = (string) $processor->get_attribute('srcset');
                $urls = array_merge(array((string) $processor->get_attribute('src')), ultracache_extract_srcset_urls($srcset));
                // Learned/manual targets retain the canonical original URL.
                // Match that identity while preloading only the actual native
                // source chain, including a WebP IMG fallback.
                $binding = $processor->get_attribute('data-ultracache-picture-binding');
                $binding = is_string($binding) ? json_decode($binding, true) : null;
                if (is_array($binding['original'] ?? null)) {
                    foreach (array('src', 'data-src', 'data-lazy-src', 'data-lazyload') as $name) {
                        if (is_string($binding['original'][$name] ?? null)) { $urls[] = $binding['original'][$name]; }
                    }
                    foreach (array('srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset') as $name) {
                        if (is_string($binding['original'][$name] ?? null)) { $urls = array_merge($urls, ultracache_extract_srcset_urls($binding['original'][$name])); }
                    }
                }

                if ('SOURCE' === $tag) {
                    if ($picture) {
                        $picture_urls = array_merge($picture_urls, $urls);
                        $picture_sources[] = $selection_attributes($processor, array('srcset', 'sizes', 'type', 'media', 'width', 'height'));
                    }
                    continue;
                }
                $all_urls = array_filter(array_merge($picture_urls, $urls), 'strlen');
                $matched = false;
                $single_url = true;
                foreach ($all_urls as $url) {
                    if ($this->normalize_public_resource_url($url) === $normalized_src) { $matched = true; }
                    else { $single_url = false; }
                }
                if (!$matched) { continue; }
                $context = array('responsive' => $picture || '' !== trim($srcset), 'credentials' => $this->lcp_preload_credentials_mode($processor->get_attribute('crossorigin')));
                if ($picture && !$single_url) {
                    $context['picture_sources'] = $picture_sources;
                    $context['picture_image'] = $selection_attributes($processor, array('src', 'srcset', 'sizes', 'crossorigin', 'referrerpolicy', 'width', 'height'));
                    return $context;
                }
                $context['src'] = (string) $processor->get_attribute('src');
                if ($context['responsive']) {
                    $context['srcset'] = '' !== trim($srcset) ? $srcset : (string) $src;
                    $context['sizes'] = (string) $processor->get_attribute('sizes');
                    $context['referrerpolicy'] = (string) $processor->get_attribute('referrerpolicy');
                }
                return $context;
            }
        } catch (\Throwable $error) { $context['responsive'] = true; }
        return $context;
    }

    /** Use native PICTURE first-match selection rather than guessing a format or media branch. */
    private function inject_native_picture_lcp_preload($html, array $context, $required_media)
    {
        $data = array('sources' => $context['picture_sources'], 'image' => $context['picture_image'], 'media' => $required_media);
        $json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (false === $json) {
            Ultra_Cache_Error_History::record('lcp', 'picture_preload_encoding_failed', json_last_error_msg());
            return $html;
        }
        $key = hash('sha256', $json);
        if (!function_exists('ultracache_scan_raw_html_tags')) { require_once dirname(__DIR__, 2) . '/core/html-tag-scanner-functions.php'; }
        $source_nonce = '';
        foreach (ultracache_scan_raw_html_tags($html, array('script')) as $token) {
            if ($token['closing']) { continue; }
            $processor = new WP_HTML_Tag_Processor($token['raw'] . '</script>');
            if (!$processor->next_tag('SCRIPT')) { continue; }
            if ($key === $processor->get_attribute('data-ultracache-lcp-picture-preload')) { return $html; }
            if ('' === $source_nonce && is_string($processor->get_attribute('nonce'))) { $source_nonce = $processor->get_attribute('nonce'); }
        }
        $attributes = array('data-ultracache-lcp-picture-preload' => $key);
        if ('' !== $source_nonce) { $attributes['nonce'] = $source_nonce; }
        $tag = $this->build_native_picture_preload_tag($data, $attributes);
        $offset = null;
        $in_head = false;
        foreach (ultracache_scan_raw_html_tags($html, array('head', 'meta', 'base')) as $token) {
            if ('head' === $token['name']) {
                if ($token['closing']) { break; }
                $in_head = true;
                $offset = $token['end'];
            } elseif ($in_head && !$token['closing']) {
                // Respect authored encoding, viewport, CSP and base metadata
                // before the browser starts selecting/fetching the image.
                $offset = $token['end'];
            }
        }
        return null === $offset ? $html : substr($html, 0, $offset) . $tag . substr($html, $offset);
    }

    /** One native source-selection preloader shared by LCP and authored image hints. */
    public function build_native_picture_preload_tag(array $data, array $attributes = array())
    {
        $json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (false === $json) {
            Ultra_Cache_Error_History::record('media', 'picture_preload_encoding_failed', json_last_error_msg());
            return '';
        }
        $code = <<<'JS'
(function(data){
 if(data.media&&!window.matchMedia(data.media).matches)return;
 var picture=document.createElement('picture'),image=new Image(),i,key,source;
 for(i=0;i<data.sources.length;i++){source=document.createElement('source');for(key in data.sources[i])source.setAttribute(key,data.sources[i][key]);picture.appendChild(source);}
 for(key in data.image)if(key!=='src'&&key!=='srcset')image.setAttribute(key,data.image[key]);
 if(!image.getAttribute('fetchpriority'))image.fetchPriority='high';image.loading='eager';picture.appendChild(image);
 if('srcset'in data.image)image.setAttribute('srcset',data.image.srcset);
 if('src'in data.image)image.setAttribute('src',data.image.src);
 (window.__ultracachePicturePreloads=window.__ultracachePicturePreloads||[]).push(image);
})(JSON.parse(document.currentScript.getAttribute('data-ultracache-lcp-picture-data')));
JS;
        $attributes = array_replace(array(
            'data-ultracache-handle' => 'ultracache-lcp-picture-preload',
            'data-no-optimize' => '1',
        ), $attributes, array('data-ultracache-lcp-picture-data' => $json));
        $tag = wp_get_inline_script_tag($code, $attributes);
        // The captured document owns CSP authorization, not the later worker's nonce filter.
        if (isset($attributes['nonce']) && is_string($attributes['nonce']) && '' !== $attributes['nonce']) {
            $tag = $this->set_or_add_html_tag_attribute($tag, 'nonce', $attributes['nonce']);
        }
        return $this->ultracache_add_classification_audit_attributes_to_script_tag($tag,
            array('lane' => 'native', 'reason' => 'native-picture-selection-before-body', 'rule_id' => 'lcp-picture-preload'),
            'ultracache-lcp-picture-preload', '', 'lcp-picture-preload');
    }

    private function inject_responsive_lcp_preload_link($html, array $context, $required_media)
    {
        $attributes = array('rel' => 'preload', 'as' => 'image', 'imagesrcset' => $context['srcset'], 'imagesizes' => '' !== $context['sizes'] ? $context['sizes'] : '100vw');
        foreach (array('src' => 'href', 'referrerpolicy' => 'referrerpolicy') as $source => $target) {
            if ('' !== $context[$source]) { $attributes[$target] = $context[$source]; }
        }
        if ('' !== $required_media) { $attributes['media'] = $required_media; }
        if ('none' !== $context['credentials']) { $attributes['crossorigin'] = $context['credentials']; }

        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('LINK')) {
            if (!in_array('preload', preg_split('/\s+/', strtolower(trim((string) $processor->get_attribute('rel')))), true)
                || 'image' !== strtolower((string) $processor->get_attribute('as'))
                || $context['credentials'] !== $this->lcp_preload_credentials_mode($processor->get_attribute('crossorigin'))) { continue; }
            $equivalent = true;
            foreach (array('href', 'imagesrcset', 'imagesizes', 'media', 'referrerpolicy') as $name) {
                if (trim((string) $processor->get_attribute($name)) !== trim((string) ($attributes[$name] ?? ''))) { $equivalent = false; break; }
            }
            if (!$equivalent) { continue; }
            $processor->set_attribute('fetchpriority', 'high');
            $processor->set_attribute('data-ultracache-lcp-preload', '1');
            $processor->set_attribute('data-ultracache-lcp-preload-reason', 'lcp-image-priority');
            return $processor->get_updated_html();
        }

        $attributes['fetchpriority'] = 'high';
        $attributes['data-ultracache-lcp-preload'] = '1';
        $attributes['data-ultracache-lcp-preload-reason'] = 'lcp-image-priority';
        $link = '<link';
        foreach ($attributes as $name => $value) { $link .= ' ' . $name . '="' . esc_attr($value) . '"'; }
        return $this->insert_html_before_closing_head($html, $link . '>');
    }

    private function lcp_existing_preload_matches_context($processor, $credentials_mode, $required_media = '')
    {
        $media = strtolower(trim((string) $processor->get_attribute('media')));
        return (in_array($media, array('', 'all', 'screen'), true) || ('' !== $required_media && $media === strtolower($required_media)))
            && null === $processor->get_attribute('imagesrcset') && null === $processor->get_attribute('imagesizes')
            && $credentials_mode === $this->lcp_preload_credentials_mode($processor->get_attribute('crossorigin'));
    }

private function html_has_equivalent_lcp_image_preload($html, $src, $credentials_mode = 'none', $required_media = '')
    {
        return null !== $this->find_equivalent_resource_preload($html, $src, 'image', $credentials_mode, $required_media);
    }

    private function find_equivalent_resource_preload($html, $src, $resource_as, $credentials_mode = 'none', $required_media = '')
    {
        if (!$this->html_tag_processor_available() || !is_string($html) || '' === $html || false === stripos($html, '<link')) {
            return null;
        }

        $normalized_src = $this->normalize_public_resource_url($src);
        if ('' === $normalized_src) {
            return null;
        }

        try {
            $processor = new WP_HTML_Tag_Processor($html);
            while ($processor->next_tag('LINK')) {
                $rel = $processor->get_attribute('rel');
                $as = $processor->get_attribute('as');
                $href = $processor->get_attribute('href');
                if (!is_string($rel) || !is_string($as) || !is_string($href)) {
                    continue;
                }

                if (!in_array('preload', preg_split('/\s+/', strtolower(trim($rel))), true) || $resource_as !== strtolower(trim($as))) {
                    continue;
                }

                if ($this->normalize_public_resource_url($href) === $normalized_src && $this->lcp_existing_preload_matches_context($processor, $credentials_mode, $required_media)) {
                    return $processor;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

private function inject_lcp_preload_link($html, $src)
    {
        if (isset($this->lcp_fallback_preload_media) && '' === $this->lcp_fallback_preload_media) { return $html; }
        $required_media = isset($this->lcp_fallback_preload_media) ? (string) $this->lcp_fallback_preload_media : '';
        $sr7_source_url = $this->resolve_sr7_generated_image_list_source_url($src, $html);
        if ('' !== $sr7_source_url) {
            $src = $sr7_source_url;
        }

        $context = $this->get_lcp_image_preload_context($html, $src);
        if (isset($context['picture_sources'])) { return $this->inject_native_picture_lcp_preload($html, $context, $required_media); }
        if (!empty($context['responsive'])) {
            return isset($context['srcset']) ? $this->inject_responsive_lcp_preload_link($html, $context, $required_media) : $html;
        }
        $src = !empty($context['src']) ? $context['src'] : $src;
        $credentials_mode = (string) $context['credentials'];
        $src = $this->prefer_existing_lcp_preload_equivalent_url($src);
        $src = esc_url($this->normalize_public_resource_url($src));
        if ('' === $src) {
            return $html;
        }

        // 2.56.192: never preload SR7 generated image-list placeholders under
        // /revslider/o/. They can be valid generated files but SR7 often does not
        // consume them immediately, which creates Chrome "preloaded but not used"
        // warnings. The actual rewritten first-slide/source image can still get
        // fetchpriority/runtime priority; ambiguous helper assets should not get
        // a network preload.
        if ($this->is_sr7_generated_image_list_url($src)) {
            return $html;
        }

        if ($this->should_skip_lcp_preload_url($src)) {
            return $html;
        }

        $is_same_origin = $this->is_same_origin_public_resource_url($src);
        $mime_type = $this->get_lcp_preload_image_type($src);

        $processed = $this->ensure_lcp_preload_link_with_processor($html, $src, $is_same_origin, $mime_type, $credentials_mode, $required_media);
        if (is_string($processed)) {
            return $processed;
        }

        if ($this->html_has_equivalent_lcp_image_preload($html, $src, $credentials_mode, $required_media)) {
            return $this->cleanup_ambiguous_sr7_generated_lcp_preloads($html);
        }

        $preload_href = esc_url($src);
        if ('' === $preload_href) {
            return $html;
        }

        // Intentional final HTML optimization output: LCP image preloads are inserted after analyzing the rendered hero/slider markup.
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Adds a post-render LCP image preload after analyzing final slider/hero markup.
        $link = '<link rel="preload" as="image" href="' . $preload_href . '"';
        if ('' !== $required_media) { $link .= ' media="' . esc_attr($required_media) . '"'; }
        if ('' !== $mime_type) {
            $link .= ' type="' . esc_attr($mime_type) . '"';
        }
        $link .= ' fetchpriority="high" data-ultracache-lcp-preload="1" data-ultracache-lcp-preload-reason="lcp-image-priority"';
        if ('none' !== $credentials_mode) {
            $link .= ' crossorigin="' . esc_attr($credentials_mode) . '"';
        }
        $link .= '>';
        if (false === stripos($html, '</head>')) {
            return $html;
        }

        return $this->insert_html_before_closing_head($html, $link);
    }

private function ensure_lcp_preload_link_with_processor($html, $src, $is_same_origin = false, $mime_type = '', $credentials_mode = 'none', $required_media = '')
    {
        if (!$this->html_tag_processor_available() || !is_string($html) || '' === $html || false === stripos($html, '<link')) {
            return null;
        }

        try {
            $processor = new WP_HTML_Tag_Processor($html);
            $changed = false;
            $found = false;
            $normalized_src = $this->normalize_public_resource_url($src);

            while ($processor->next_tag('LINK')) {
                $rel = $processor->get_attribute('rel');
                $as = $processor->get_attribute('as');
                $href = $processor->get_attribute('href');
                if (!is_string($rel) || !is_string($as) || !is_string($href)) {
                    continue;
                }

                if (false === stripos($rel, 'preload') || 'image' !== strtolower(trim($as))) {
                    continue;
                }

                if ($this->normalize_public_resource_url($href) !== $normalized_src) {
                    continue;
                }

                if (!$this->lcp_existing_preload_matches_context($processor, $credentials_mode, $required_media)) { continue; }

                $found = true;
                if ('high' !== (string) $processor->get_attribute('fetchpriority')) {
                    $processor->set_attribute('fetchpriority', 'high');
                    $changed = true;
                }
                if ('' !== (string) $mime_type && null === $processor->get_attribute('type')) {
                    $processor->set_attribute('type', (string) $mime_type);
                    $changed = true;
                }
                if ('1' !== (string) $processor->get_attribute('data-ultracache-lcp-preload')) {
                    $processor->set_attribute('data-ultracache-lcp-preload', '1');
                    $changed = true;
                }
                if (null === $processor->get_attribute('data-ultracache-lcp-preload-reason')) {
                    $processor->set_attribute('data-ultracache-lcp-preload-reason', 'lcp-image-priority');
                    $changed = true;
                }

                break;
            }

            if (!$found) {
                return null;
            }

            if (!$changed) {
                return (string) $html;
            }

            $updated_html = $processor->get_updated_html();
            return is_string($updated_html) && '' !== $updated_html ? $updated_html : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

private function is_same_origin_public_resource_url($url)
    {
        $url = $this->normalize_public_resource_url($url);
        if ('' === $url) {
            return false;
        }

        $url_host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ('' === $url_host) {
            return 0 === strpos($url, '/');
        }
        if (function_exists('ultracache_is_public_site_url')) {
            return ultracache_is_public_site_url($url);
        }

        $home_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        return '' !== $home_host && $url_host === $home_host;
    }

private function get_lcp_preload_image_type($url)
    {
        $path = strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH));
        if (preg_match('/\.avif$/i', $path)) {
            return 'image/avif';
        }
        if (preg_match('/\.webp$/i', $path)) {
            return 'image/webp';
        }
        if (preg_match('/\.jpe?g$/i', $path)) {
            return 'image/jpeg';
        }
        if (preg_match('/\.png$/i', $path)) {
            return 'image/png';
        }
        if (preg_match('/\.gif$/i', $path)) {
            return 'image/gif';
        }
        if (preg_match('/\.svg$/i', $path)) {
            return 'image/svg+xml';
        }

        return '';
    }

private function should_skip_lcp_preload_url($url)
    {
        $url = $this->normalize_public_resource_url($url);
        if ('' === $url) {
            return true;
        }

        return !$this->is_lcp_candidate_image_url($url);
    }

private function prefer_existing_lcp_preload_equivalent_url($url)
    {
        $url = $this->normalize_public_resource_url($url);
        if ('' === $url || !$this->is_lcp_candidate_image_url($url)) {
            return $url;
        }

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('/\.(?:avif|webp|svg)$/i', $path)) {
            return $url;
        }

        $settings = $this->get_settings();
        $media_enabled = !empty($settings['media_optimization_enabled']) || !empty($settings['mediaOptimizationEnabled']);
        if (!$media_enabled) {
            return $url;
        }

        $preferred = $this->prefer_existing_nextgen_public_image_url($url);
        $preferred = $this->normalize_public_resource_url($preferred);
        if ('' === $preferred || $preferred === $url || !$this->is_lcp_candidate_image_url($preferred)) {
            return $url;
        }

        $preferred_path = (string) wp_parse_url($preferred, PHP_URL_PATH);
        $format = strtolower((string) pathinfo($preferred_path, PATHINFO_EXTENSION));
        if (!in_array($format, array('avif', 'webp'), true) || !function_exists('ultracache_get_optimized_media_variant_lookup_for_public_url')) {
            return $url;
        }

        $lookup = ultracache_get_optimized_media_variant_lookup_for_public_url($url, $format);
        $expected = !empty($lookup['url']) ? $this->normalize_public_resource_url((string) $lookup['url']) : '';
        return '' !== $expected && $expected === $preferred ? $preferred : $url;
    }
}
