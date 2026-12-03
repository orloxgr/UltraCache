<?php
/**
 * One-to-one local stylesheet mirrors for selected CSS transformations.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_CSS_Media_Rewrite_Trait
{
    /**
     * A complete static document is a proof boundary, not a sampled DOM.
     * Executable/deferred scripts, fragment placeholders and embedded documents
     * can introduce selectors later; those documents retain all authored CSS.
     */
    private function static_css_selector_inventory($html)
    {
        if (!class_exists('WP_HTML_Processor') || !preg_match('/^\s*<!doctype\s+html\s*>/i', $html)
            || false !== stripos($html, 'ultracache-esi-') || false !== stripos($html, '<esi:')
            || false !== stripos($html, 'data-ultracache-fragment')) { return null; }
        $eligibility = $this->get_cache_eligibility_decision('', false);
        if (empty($eligibility['cacheable'])) { return null; }
        $processor = WP_HTML_Processor::create_full_parser($html);
        if (!$processor) { return null; }
        $tokens = array('.' => array(), '#' => array());
        while ($processor->next_tag()) {
            $tag = $processor->get_tag();
            if ($processor->get_namespace() !== 'html' || false !== strpos($tag, '-') || false !== strpos($tag, ':')
                || in_array($tag, array('SCRIPT', 'IFRAME', 'FRAME', 'OBJECT', 'EMBED', 'TEMPLATE', 'NOSCRIPT', 'PORTAL'), true)
                || ('META' === $tag && 'refresh' === strtolower((string) $processor->get_attribute('http-equiv')))) {
                return null;
            }
            foreach ((array) $processor->get_attribute_names_with_prefix('') as $name) {
                $value = $processor->get_attribute($name);
                if (0 === stripos($name, 'on') || 'contenteditable' === strtolower($name)
                    || (is_string($value) && preg_match('/^\s*javascript\s*:/i', $value))) { return null; }
            }
            $id = $processor->get_attribute('id');
            if (is_string($id) && '' !== $id) { $tokens['#'][$id] = true; }
            $classes = $processor->get_attribute('class');
            if (is_string($classes)) {
                foreach (preg_split('/[\x20\t\r\n\f]+/', $classes, -1, PREG_SPLIT_NO_EMPTY) as $class) { $tokens['.'][$class] = true; }
            }
        }
        return null === $processor->get_last_error() && !$processor->paused_at_incomplete_token() ? $tokens : null;
    }

    /** Only absent simple top-level class/ID rules qualify; all other syntax stays. */
    private function remove_proven_unused_static_css($css, array $tokens, &$removed)
    {
        $removed = 0; $result = ''; $start = 0; $header_end = null; $stack = array(); $nested = false;
        $length = strlen($css);
        for ($cursor = 0; $cursor < $length; $cursor++) {
            $ch = $css[$cursor];
            if ('\\' === $ch) { $cursor = ultracache_css_escape_end($css, $cursor) - 1; continue; }
            if ('"' === $ch || "'" === $ch) {
                $end = ultracache_css_quoted_string_end($css, $cursor, $length);
                if (false === $end) { $removed = 0; return $css; }
                $cursor = $end - 1; continue;
            }
            if ('/' === $ch && '*' === ($css[$cursor + 1] ?? '')) {
                $end = strpos($css, '*/', $cursor + 2);
                if (false === $end) { $removed = 0; return $css; }
                $cursor = $end + 1; continue;
            }
            if (in_array($ch, array('(', '[', '{'), true)) {
                if (!$stack && '{' === $ch) { $header_end = $cursor; $nested = false; }
                elseif ('{' === $ch && null !== $header_end) { $nested = true; }
                $stack[] = array('(' => ')', '[' => ']', '{' => '}')[$ch]; continue;
            }
            if (in_array($ch, array(')', ']', '}'), true)) {
                if (!$stack || array_pop($stack) !== $ch) { $removed = 0; return $css; }
                if ($stack || '}' !== $ch || null === $header_end) { continue; }
                $header = trim(substr($css, $start, $header_end - $start));
                $body = substr($css, $header_end + 1, $cursor - $header_end - 1);
                $absent = !$nested && false === strpos($body, '/*') && false === strpos($body, '@')
                    && preg_match('/^[.#][_a-zA-Z][_a-zA-Z0-9-]*(?:\s*,\s*[.#][_a-zA-Z][_a-zA-Z0-9-]*)*$/D', $header);
                if ($absent) {
                    foreach (preg_split('/\s*,\s*/', $header) as $selector) {
                        if (isset($tokens[$selector[0]][substr($selector, 1)])) { $absent = false; break; }
                    }
                }
                if ($absent) { $removed++; }
                else { $result .= substr($css, $start, $cursor + 1 - $start); }
                $start = $cursor + 1; $header_end = null;
            } elseif (';' === $ch && !$stack) {
                $result .= substr($css, $start, $cursor + 1 - $start); $start = $cursor + 1;
            }
        }
        if ($stack) { $removed = 0; return $css; }
        return $result . substr($css, $start);
    }

    /** The same visible minification policy applies to standalone and bundled CSS. */
    private function css_minification_applies_to_sources(array $sources, $settings = null)
    {
        $settings = is_array($settings) ? $settings : $this->get_settings();
        if (empty($settings['css_minification'])) { return false; }
        // Exclusions follow source identities across the existing font/media mirrors.
        if (!empty($settings['css_minification_exclude_list'])) {
            $pending = $sources; $seen = array();
            while ($pending) {
                $url = array_pop($pending);
                if (isset($seen[$url])) { continue; } $seen[$url] = true;
                if (!$this->is_ultracache_generated_css_output_url($url)) { continue; }
                $row = Ultra_Cache_WP::get_css_rewrite_map_by_generated_url($url);
                if (!is_array($row) || empty($row['source_url'])) { return false; }
                $sources[] = $row['source_url']; $pending[] = $row['source_url'];
            }
        }
        foreach ((array) ($settings['css_minification_exclude_list'] ?? array()) as $pattern) {
            $pattern = trim((string) $pattern);
            if ('' === $pattern) { continue; }
            foreach ($sources as $source) {
                if (false !== stripos((string) $source, $pattern)) { return false; }
            }
        }
        return true;
    }

    private function minify_css_if_enabled($css, array $sources = array())
    {
        if (!$this->css_minification_applies_to_sources($sources)) { return $css; }
        $minified = ultracache_css_minify_preserve_strings($css);
        return strlen($minified) < strlen($css) ? $minified : $css;
    }

    private function rewrite_linked_local_stylesheet_media_urls_in_html($html)
    {
        $html = is_string($html) ? $html : '';
        if ('' === $html || false === stripos($html, '<link') || false === stripos($html, '.css') || !$this->html_tag_processor_available()) {
            return $html;
        }

        try {
            $processor = new WP_HTML_Tag_Processor($html);
            $changed = false;
            $settings = $this->get_settings();
            $tokens = !empty($settings['remove_unused_static_css']) ? $this->static_css_selector_inventory($html) : null;

            while ($processor->next_tag('LINK')) {
                if (!$this->html_rel_attribute_contains_stylesheet($processor->get_attribute('rel'))) {
                    continue;
                }

                if (null !== $processor->get_attribute('data-ultracache-css-media-rewritten')) {
                    continue;
                }

                $href = $processor->get_attribute('href');
                if (!is_string($href) || '' === trim($href)) {
                    continue;
                }

                $asset = $this->build_media_rewritten_css_asset_for_current_request($href, $tokens);
                if (empty($asset['css_url'])) {
                    continue;
                }

                // Reuse the existing source-byte SRI operation at the actual
                // standalone rewrite, including unchanged font sources.
                if (!$this->replace_local_font_stylesheet_link($processor, $asset)) { continue; }
                if (!empty($asset['fontDisplayPrepared'])) {
                    $processor->set_attribute('data-ultracache-font-display-prepared-source', (string) $asset['css_url']);
                }
                if (null === $processor->get_attribute('data-ultracache-css-source')) {
                    $processor->set_attribute('data-ultracache-css-source', $href);
                }
                $processor->set_attribute('data-ultracache-css-role', 'optimized-css');
                if (!empty($asset['cssImageUrlOptimization']['rewritten'])) {
                    $processor->set_attribute('data-ultracache-css-blocking-reason', 'optimized-css-layout-risk');
                    $processor->set_attribute('data-ultracache-css-media-rewritten', '1');
                } else {
                    // A reduced mirror retains the source's existing delivery decision.
                    $processor->set_attribute('data-ultracache-css-delivery-source', $href);
                }
                if (!empty($asset['cssMinified'])) { $processor->set_attribute('data-ultracache-css-minified', '1'); }
                if (!empty($asset['cssUnusedRulesRemoved'])) { $processor->set_attribute('data-ultracache-css-unused-rules-removed', (string) $asset['cssUnusedRulesRemoved']); }
                $changed = true;
            }

            if (!$changed) {
                return $html;
            }

            $updated = $processor->get_updated_html();
            return is_string($updated) && '' !== $updated ? $updated : $html;
        } catch (\Throwable $e) {
            $this->record_html_rewrite_safety_bailout('linked-css-optimization', 'exception', $e->getMessage());
            return $html;
        }
    }

    private function build_media_rewritten_css_asset_for_current_request($url, $tokens = null)
    {
        static $request_assets = array();

        $absolute_url = $this->absolutize_public_resource_url((string) $url, home_url('/'));
        $source_url = $this->normalize_public_resource_url($absolute_url);
        if ('' === $source_url) {
            return array();
        }

        $settings = $this->get_settings();
        $minify = $this->css_minification_applies_to_sources(array($source_url), $settings);
        $prune = is_array($tokens) && !empty($settings['remove_unused_static_css']);
        foreach ((array) ($settings['remove_unused_static_css_exclude_list'] ?? array()) as $pattern) {
            if ('' !== trim((string) $pattern) && false !== stripos($source_url, trim((string) $pattern))) { $prune = false; }
        }
        // A bundle may contain an excluded source: do not guess its original identities.
        if ($prune && !empty($settings['remove_unused_static_css_exclude_list']) && $this->is_ultracache_generated_css_output_url($source_url)) { $prune = false; }
        $request_key = $source_url . '|' . hash('sha256', serialize(array($minify, $settings['media_optimization_enabled'] ?? false,
            $settings['media_output_mode'] ?? '', $settings['media_fallback_format'] ?? '', $prune ? $tokens : null)));
        if (array_key_exists($request_key, $request_assets)) {
            return is_array($request_assets[$request_key]) ? $request_assets[$request_key] : array();
        }

        $request_assets[$request_key] = array();

        $source_host = strtolower((string) wp_parse_url($source_url, PHP_URL_HOST));
        $source_url_path = strtolower((string) wp_parse_url($source_url, PHP_URL_PATH));
        $is_local = function_exists('ultracache_is_local_site_url')
            ? ultracache_is_local_site_url($source_url)
            : $source_host === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        if ('' === $source_host || !$is_local || '.css' !== substr($source_url_path, -4)) {
            return array();
        }

        if (!$prune && $this->is_ultracache_generated_css_output_url($source_url)) {
            return array();
        }

        $source_path = $this->resolve_local_path_from_public_url($source_url);
        if ('' === $source_path || !is_readable($source_path)) {
            return array();
        }

        $css = ultracache_guarded_asset_file_get_contents($source_path, 'optimized-css', 'build_media_rewritten_css_asset', true);
        if (!is_string($css) || '' === $css || (!$prune && !$minify && false === stripos($css, 'url(') && false === stripos($css, 'image-set'))) {
            return array();
        }

        // This resource stays a separate stylesheet. Bundle-only namespace,
        // import-hoisting and charset restrictions do not apply, and image
        // rewriting must not run the independent font conversion pipeline.
        $normalized_css = $this->relocate_css_asset_urls($css, $source_url);
        if (!is_string($normalized_css) || '' === trim($normalized_css)) {
            return array();
        }

        $stats = array();
        $rewritten_css = $this->rewrite_stylesheet_css_image_urls_for_media_optimization($normalized_css, $source_url, $stats);
        if (!is_string($rewritten_css) || '' === trim($rewritten_css)) {
            return array();
        }
        $minified_css = $minify ? $this->minify_css_if_enabled($rewritten_css, array($source_url)) : $rewritten_css;
        $minified = strlen($minified_css) < strlen($rewritten_css);
        $removed = 0;
        if ($prune) { $minified_css = $this->remove_proven_unused_static_css($minified_css, $tokens, $removed); }
        // Empty reduced output still uses a valid stylesheet and preserves link/SRI semantics.
        if ($removed && '' === trim($minified_css)) { $minified_css = "/* No matching static rules. */\n"; }
        if (empty($stats['cssImageUrlsRewritten']) && ((!$minified && !$removed) || strlen($minified_css) >= strlen($css))) { return array(); }
        $rewritten_css = $minified_css;

        $font_policy = $this->get_font_optimization_policy();
        if (!empty($font_policy['font_display_css'])) {
            $font_stats = array();
            $rewritten_css = $this->normalize_font_face_display_in_css($rewritten_css, $font_stats, null, $source_url);
        }

        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $rewritten_css = trim((string) ultracache_strip_source_mapping_url_comments($rewritten_css));
        }
        if ('' === $rewritten_css) {
            return array();
        }
        $rewritten_css .= "\n";

        $dir = ultracache_generated_asset_dir('optimized-css');
        if ('' === $dir) {
            return array();
        }
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!is_dir($dir)) {
            return array();
        }

        $index_file = $dir . 'index.php';
        if (!file_exists($index_file)) {
            ultracache_safe_file_put_contents($index_file, "<?php\n// Silence is golden.\n");
        }

        $content_hash = md5($rewritten_css);
        $filename = ($removed ? 'css-used-' : (empty($stats['cssImageUrlsRewritten']) ? 'css-minify-' : 'css-media-')) . md5($source_url . '|' . $content_hash) . '.css';
        $file = $dir . $filename;
        $existing_hash = is_readable($file) && filesize($file) > 0 ? md5_file($file) : '';
        if ($existing_hash !== $content_hash && !$this->write_cache_variant_atomically($file, $rewritten_css)) {
            return array();
        }

        clearstatcache(true, $file);
        $verified_hash = is_readable($file) && filesize($file) > 0 ? md5_file($file) : '';
        if ($verified_hash !== $content_hash) {
            return array();
        }

        $asset = array(
            'css_url' => ultracache_generated_asset_url('optimized-css', $filename),
            'file' => $file,
            'fontDisplayPrepared' => !empty($font_policy['font_display_css']) && !$this->runtime_font_css_imports($rewritten_css, $source_url),
            'sourceUrl' => $source_url,
            'sourceBytes' => strlen($css),
            'cssBytes' => strlen($rewritten_css),
            'cssMinified' => $minified,
            'cssUnusedRulesRemoved' => $removed,
            'cssImageUrlOptimization' => array(
                'sourceUrl' => $source_url,
                'scanned' => max(0, (int) ($stats['cssImageUrlsScanned'] ?? 0)),
                'rewritten' => max(0, (int) ($stats['cssImageUrlsRewritten'] ?? 0)),
                'imageSet' => max(0, (int) ($stats['cssImageUrlsImageSet'] ?? 0)),
                'skipped' => max(0, (int) ($stats['cssImageUrlsSkipped'] ?? 0)),
            ),
        );

        // A page-specific subset must never become a global source URL replacement.
        // Its containing HTML publication already owns the immutable asset reference.
        if (!$removed && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'record_css_rewrite_map')) {
            Ultra_Cache_WP::record_css_rewrite_map($source_url, (string) $asset['css_url'], array(
                'source_path' => $source_path,
                'generated_path' => $file,
                'optimization_type' => empty($stats['cssImageUrlsRewritten']) ? 'css-minify' : 'css-media-rewrite',
                'content_hash' => $content_hash,
            ));
        }

        $request_assets[$request_key] = $asset;
        return $asset;
    }
}
