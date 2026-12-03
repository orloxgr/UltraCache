<?php
/**
 * LCP HTML rewrite, lazy-loading, and boundary-defer helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_LCP_HTML_Rewrite_Trait
{
    private $lcp_fallback_preload_media = null;

private function apply_lcp_priority_pipeline($html, array $settings, $slider_safe_mode, $page_url = '')
    {
        if (empty($settings['lcp_image_priority'])) {
            return $html;
        }

        $require_browser_observed_credentials = !empty($slider_safe_mode)
            && $this->is_lcp_request_credentials_preload_contract_enabled($settings);
        // Cron/REST warm workers already supply the rendered page's URL. Their
        // own request URI must never select another page's LCP observations.
        $html = $this->apply_html_rewrite_safely($html, 'browser-observed-lcp-preloads', function ($html) use ($require_browser_observed_credentials, $page_url) {
            return $this->inject_observed_lcp_priority_preloads($html, $require_browser_observed_credentials, $page_url);
        });

        $observed_viewports = array();
        $covered_viewports = array();
        foreach ($this->get_lcp_observation_records_for_current_request($page_url) as $selector_records) {
            foreach ((array) $selector_records as $viewport => $record) {
                if (!is_array($record) || empty($record['observation_count']) || 'unknown' === ($record['resource_type'] ?? 'unknown')) { continue; }
                $covered_viewports[(string) $viewport] = true;
                if ('locked' === ($record['learning_state'] ?? '')) { $observed_viewports[(string) $viewport] = true; }
            }
        }
        if (isset($observed_viewports['mobile'], $observed_viewports['tablet'], $observed_viewports['desktop'])) {
            return $this->apply_html_rewrite_safely($html, 'browser-observed-lcp-markup', function ($html) use ($page_url) {
                return $this->apply_observed_lcp_priority_markup($html, $page_url);
            });
        }

        $previous_media = $this->lcp_fallback_preload_media;
        if (!empty($covered_viewports)) {
            $fallback_media = array();
            foreach (array('mobile', 'tablet', 'desktop') as $viewport) {
                if (!isset($covered_viewports[$viewport])) { $fallback_media[] = $this->get_lcp_observation_viewport_media($viewport); }
            }
            $this->lcp_fallback_preload_media = implode(', ', $fallback_media);
        }
        try {
            if (!empty($slider_safe_mode)) {
                $html = $this->apply_html_rewrite_safely($html, 'sr7-first-slide-lcp-priority', function ($html) {
                    return $this->apply_sr7_first_slide_lcp_priority_markup($html);
                });
                $html = $this->apply_html_rewrite_safely($html, 'safe-lcp-priority-preloads', function ($html) use ($require_browser_observed_credentials) {
                    return $this->inject_safe_lcp_priority_preloads($html, $require_browser_observed_credentials);
                });
                return $this->apply_html_rewrite_safely($html, 'lcp-preload-guard-cleanup', function ($html) {
                    return $this->cleanup_ambiguous_sr7_generated_lcp_preloads($html);
                });
            }

            return $this->apply_html_rewrite_safely($html, 'lcp-image-markup', function ($html) {
                return $this->optimize_lcp_image_markup($html);
            });
        } finally { $this->lcp_fallback_preload_media = $previous_media; }
    }

private function apply_lcp_boundary_defer_to_html($html, array $settings = array())
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<script')) {
            return $html;
        }

        $boundary = $this->find_lcp_boundary_offset($html);
        if ($boundary <= 0) {
            return $html;
        }

        $script_tags = $this->get_lcp_boundary_external_script_tags($html);
        if (empty($script_tags)) {
            return $html;
        }

        $out = '';
        $last = 0;
        $changed = false;

        foreach ($script_tags as $record) {
            $tag = isset($record['tag']) ? (string) $record['tag'] : '';
            $offset = isset($record['offset']) ? (int) $record['offset'] : -1;
            if ('' === $tag || $offset < $boundary) {
                continue;
            }

            $replacement = $this->maybe_build_lcp_boundary_delayed_script_tag($tag, $settings);
            if (!is_string($replacement) || '' === $replacement || $replacement === $tag) {
                continue;
            }

            $out .= substr($html, $last, $offset - $last) . $replacement;
            $last = $offset + strlen($tag);
            $changed = true;
        }

        if (!$changed) {
            return $html;
        }

        return $out . substr($html, $last);
    }

/**
 * Restore generic DELAY decisions that conflict with the page's LCP execution
 * fingerprint. Visible user lists remain higher authority; this pass only
 * vetoes generic UltraCache delay reasons and always restores to ordered DEFER.
 */
private function restore_lcp_protected_delayed_scripts_in_html($html, array $settings = array())
    {
        if (empty($settings['lcp_image_priority']) || !is_string($html) || '' === $html || false === stripos($html, 'text/ultracache-delayed-js')) {
            return $html;
        }

        $context = $this->ultracache_get_lcp_protection_context($html);
        if ('none' === (string) ($context['source'] ?? 'none') || empty($context['tokens'])) {
            return $html;
        }

        $records = $this->collect_script_dependency_records_from_html($html);
        if (empty($records)) {
            return $html;
        }

        $generic_delay_reasons = array(
            'delay-all-js',
            'lcp-boundary-defer',
            'non-critical-first-party',
            'non-critical-first-party-aggressive',
        );
        $replacements = array();
        foreach ($records as $index => $record) {
            if (empty($record['delayed']) || empty($record['has_src'])) {
                continue;
            }
            $open = (string) ($record['open'] ?? '');
            $reason = sanitize_key((string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-delay-reason'));
            if (!in_array($reason, $generic_delay_reasons, true)) {
                continue;
            }

            $handle = (string) ($record['handle'] ?? '');
            $src = (string) ($record['src'] ?? '');
            $matched = $this->ultracache_lcp_protection_context_matches_script($handle, $src, $open, $settings, $context);
            if ('' === $matched) {
                continue;
            }

            $replacement = $this->ultracache_build_script_record_for_lane($record, 'defer', $settings, 'lcp-protected');
            if (!is_string($replacement) || '' === $replacement || $replacement === (string) ($record['tag'] ?? '')) {
                continue;
            }
            $replacement = $this->ultracache_add_lcp_protection_attributes_to_script_tag(
                $replacement,
                (string) ($context['source'] ?? 'lcp'),
                $matched
            );
            $replacements[(int) $index] = $replacement;
        }

        if (empty($replacements)) {
            return $html;
        }
        return $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
    }

private function ultracache_add_lcp_protection_attributes_to_script_tag($tag, $source, $matched)
    {
        if (!is_string($tag) || '' === $tag || false === stripos($tag, '<script')) {
            return $tag;
        }
        try {
            if (class_exists('WP_HTML_Tag_Processor')) {
                $processor = new WP_HTML_Tag_Processor($tag);
                if ($processor->next_tag('SCRIPT')) {
                    $processor->set_attribute('data-ultracache-lcp-protected', '1');
                    $processor->set_attribute('data-ultracache-lcp-source', sanitize_key((string) $source));
                    $processor->set_attribute('data-ultracache-lcp-evidence', sanitize_html_class((string) $matched));
                    $updated = $processor->get_updated_html();
                    if (is_string($updated) && '' !== $updated) {
                        return $updated;
                    }
                }
            }
        } catch (Throwable $error) {
            return $tag;
        }
        return $tag;
    }

private function get_lcp_boundary_external_script_tags($html)
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<script')) {
            return array();
        }

        $script_tags = array();
        foreach ($this->ultracache_collect_script_tag_spans($html) as $span) {
            if ('' === $this->extract_attribute_from_html_tag($span['open'], 'src')) {
                continue;
            }
            $script_tags[] = array('tag' => $span['tag'], 'offset' => $span['offset']);
        }

        return $script_tags;
    }

private function apply_lazy_load_images_to_html($html, array $settings = array())
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<img')) {
            return $html;
        }

        $start_offset = 0;

        if (!empty($settings['lcp_image_priority'])) {
            $boundary = $this->find_lcp_boundary_offset($html);
            if ($boundary > 0) {
                // Boundary offsets are exclusive tag/block ends, never URL positions.
                $start_offset = (int) $boundary;
            }
        }

        $head = (0 < $start_offset) ? substr($html, 0, $start_offset) : '';
        $tail = (0 < $start_offset) ? substr($html, $start_offset) : $html;
        if (!is_string($tail) || '' === $tail || false === stripos($tail, '<img')) {
            return $html;
        }

        $rewritten = $this->lazy_load_images_in_html_fragment($tail);
        if (!is_string($rewritten) || $rewritten === $tail) {
            return $html;
        }

        return $head . $rewritten;
    }

private function lazy_load_images_in_html_fragment($html)
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<img')) {
            return $html;
        }

        if (!class_exists('WP_HTML_Tag_Processor')) {
            return $html;
        }

        try {
            $processor = new WP_HTML_Tag_Processor($html);
            $changed = false;
            while ($processor->next_tag('IMG')) {
                $attributes = array(
                    'src' => $processor->get_attribute('src'),
                    'srcset' => $processor->get_attribute('srcset'),
                    'class' => $processor->get_attribute('class'),
                    'id' => $processor->get_attribute('id'),
                    'alt' => $processor->get_attribute('alt'),
                    'width' => $processor->get_attribute('width'),
                    'height' => $processor->get_attribute('height'),
                    'loading' => $processor->get_attribute('loading'),
                    'decoding' => $processor->get_attribute('decoding'),
                    'fetchpriority' => $processor->get_attribute('fetchpriority'),
                    'data-ultracache-lcp' => $processor->get_attribute('data-ultracache-lcp'),
                    'data-ultracache-sr7-lcp' => $processor->get_attribute('data-ultracache-sr7-lcp'),
                    'data-no-lazy' => $processor->get_attribute('data-no-lazy'),
                    'data-skip-lazy' => $processor->get_attribute('data-skip-lazy'),
                );

                if ($this->should_skip_lazy_load_image($attributes)) {
                    continue;
                }

                $loading = $processor->get_attribute('loading');
                if (null === $loading || false === $loading || '' === trim((string) $loading)) {
                    $processor->set_attribute('loading', 'lazy');
                    $changed = true;
                }

                $decoding = $processor->get_attribute('decoding');
                if (null === $decoding || false === $decoding || '' === trim((string) $decoding)) {
                    $processor->set_attribute('decoding', 'async');
                    $changed = true;
                }

                if (null === $processor->get_attribute('data-ultracache-lazy-image')) {
                    $processor->set_attribute('data-ultracache-lazy-image', '1');
                    $changed = true;
                }
            }

            if ($changed) {
                $updated = $processor->get_updated_html();
                return is_string($updated) && '' !== $updated ? $updated : $html;
            }
        } catch (\Throwable $e) {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('html', 'image_lazy_rewrite_failed', __('Image lazy-loading could not be applied to the generated HTML.', 'ultracache'));
            }
            return $html;
        }

        return $html;
    }

private function should_skip_lazy_load_image(array $attributes)
    {
        $loading = strtolower(trim((string) (isset($attributes['loading']) ? $attributes['loading'] : '')));
        if ('eager' === $loading) {
            return true;
        }

        $fetchpriority = strtolower(trim((string) (isset($attributes['fetchpriority']) ? $attributes['fetchpriority'] : '')));
        if ('high' === $fetchpriority) {
            return true;
        }

        if ('' !== trim((string) (isset($attributes['data-ultracache-lcp']) ? $attributes['data-ultracache-lcp'] : '')) || '' !== trim((string) (isset($attributes['data-ultracache-sr7-lcp']) ? $attributes['data-ultracache-sr7-lcp'] : ''))) {
            return true;
        }

        if ('' !== trim((string) (isset($attributes['data-no-lazy']) ? $attributes['data-no-lazy'] : '')) || '' !== trim((string) (isset($attributes['data-skip-lazy']) ? $attributes['data-skip-lazy'] : ''))) {
            return true;
        }

        $src = trim((string) (isset($attributes['src']) ? $attributes['src'] : ''));
        $srcset = trim((string) (isset($attributes['srcset']) ? $attributes['srcset'] : ''));
        if ('' === $src && '' === $srcset) {
            return true;
        }

        // Honor explicit author opt-outs, never words in alt/URL/ID or guessed size.
        $classes = preg_split('/\s+/', strtolower(trim((string) ($attributes['class'] ?? ''))));
        if (array_intersect(array('skip-lazy', 'no-lazy', 'nolazy'), $classes)) { return true; }

        return false;
    }

private function find_lcp_boundary_offset($html)
    {
        if (!is_string($html) || '' === $html) {
            return -1;
        }

        $manual_target = $this->find_manual_lcp_selector_target($html);
        if (!empty($manual_target['boundary_offset'])) {
            return max(1, (int) $manual_target['boundary_offset']);
        }

        // Browser-observed mappings are the persistent frontend truth. Once a
        // mapping exists, use its actual selector/resource boundary before the
        // provisional server-side SR7/generic heuristic.
        $observed_boundary = $this->ultracache_find_observed_lcp_boundary_offset($html);
        if ($observed_boundary > 0) {
            return max(1, (int) $observed_boundary);
        }

        $candidate = $this->find_manual_lcp_candidate($html);
        if (null === $candidate) {
            $candidate = $this->find_best_sr7_lcp_candidate($html);
        }
        if (null === $candidate) {
            $candidate = $this->find_best_lcp_candidate_with_tag_processor($html);
        }
        if (null === $candidate || empty($candidate['url'])) {
            return -1;
        }

        if (!empty($candidate['is_sr7'])) {
            $owner_boundary = $this->find_sr7_visual_boundary_offset($html, $candidate);
            if ($owner_boundary > 0) { return $owner_boundary; }
        }

        if (!empty($candidate['boundary_offset'])) {
            return max(1, (int) $candidate['boundary_offset']);
        }

        foreach (array('raw_url', 'url') as $key) {
            if (!empty($candidate[$key])) {
                $end = $this->find_lcp_resource_tag_boundary($html, (string) $candidate[$key]);
                if ($end > 0) { return $end; }
            }
        }

        return -1;
    }

private function get_lcp_boundary_visible_js_exclusion_fragments(array $settings = array())
    {
        $fragments = array();

        foreach (array('defer_js_exclude_list', 'delay_non_critical_js_exclude_list') as $key) {
            if (isset($settings[$key]) && is_array($settings[$key])) {
                $fragments = array_merge($fragments, $settings[$key]);
            }
        }

        foreach (array('deferJsExcludeList', 'delayNonCriticalJsExcludeList') as $key) {
            if (empty($settings[$key])) {
                continue;
            }

            $value = $settings[$key];
            if (is_array($value)) {
                $fragments = array_merge($fragments, $value);
                continue;
            }

            foreach (preg_split('/\r\n|\r|\n/', (string) $value) as $line) {
                $fragments[] = $line;
            }
        }

        $fragments = array_values(array_unique(array_filter(array_map('strval', $fragments), static function ($item) {
            return '' !== trim((string) $item);
        })));

        return $fragments;
    }

private function lcp_boundary_script_matches_visible_js_exclusions($handle, $src, $tag, array $settings = array())
    {
        $fragments = $this->get_lcp_boundary_visible_js_exclusion_fragments($settings);
        if (empty($fragments)) {
            return false;
        }

        return $this->script_matches_fragment_list_from_haystacks(
            $this->build_js_exclusion_match_haystacks($handle, $src, $tag, ''),
            $fragments
        );
    }

private function should_delay_lcp_boundary_script($handle, $src, $tag, array $settings = array())
    {
        $src = trim((string) $src);
        if ('' === $src || false === stripos((string) $tag, '<script')) {
            return false;
        }

        if (!$this->is_delayable_external_script_tag($tag)) {
            return false;
        }

        if (!$this->is_same_host_public_url($src)) {
            return false;
        }

        if ($this->lcp_boundary_script_matches_visible_js_exclusions($handle, $src, $tag, $settings)) {
            return false;
        }

        if ($this->should_native_defer_all_local_script($src, $settings)) {
            return false;
        }

        if ($this->is_js_excluded_by_user_patterns($handle, $src, $tag, '', $settings)) {
            return false;
        }

        if ($this->is_script_user_force_deferred($handle, $src, $tag, $settings)) {
            return false;
        }

        if ($this->should_protect_elementor_compatibility_script($handle, $src, $tag, $settings)) {
            return false;
        }

        return true;
    }

private function maybe_build_lcp_boundary_delayed_script_tag($tag, array $settings = array())
    {
        $tag = (string) $tag;
        if ('' === $tag || false === stripos($tag, '<script')) {
            return $tag;
        }
        if (false !== stripos($tag, 'type="text/ultracache-delayed-js"') || false !== stripos($tag, "type='text/ultracache-delayed-js'") || false !== stripos($tag, 'data-ultracache-src=')) {
            return $tag;
        }

        $src = $this->extract_attribute_from_html_tag($tag, 'src');
        if ('' === $src) {
            return $tag;
        }

        $handle = $this->infer_script_handle_from_tag($tag, $src);
        if ('' === $handle) {
            $handle = $src;
        }

        if ($this->is_script_user_force_deferred($handle, $src, $tag, $settings)) {
            return $this->add_defer_attribute_to_script_tag($tag, true);
        }

        if ($this->should_protect_elementor_compatibility_script($handle, $src, $tag, $settings)) {
            return $this->add_defer_attribute_to_script_tag($tag, true);
        }

        if ($this->should_protect_wpbakery_animation_script($handle, $src, $tag, $settings)) {
            return $this->add_defer_attribute_to_script_tag($tag, true);
        }

        if ($this->should_delay_lcp_boundary_script($handle, $src, $tag, $settings)) {
            return $this->build_delayed_script_tag($tag, $handle, $src, 'lcp-boundary');
        }

        return $tag;
    }

private function optimize_lcp_image_markup($html)
    {
        if (false === stripos($html, '</head')) {
            return $html;
        }

        $manual_candidate = $this->find_manual_lcp_candidate($html);
        if (null !== $manual_candidate) {
            return $this->apply_lcp_candidate_optimizations($html, $manual_candidate);
        }

        $manual_selector_candidates = $this->find_manual_lcp_hero_selector_candidates($html, 1);
        if (!empty($manual_selector_candidates) && !empty($manual_selector_candidates[0])) {
            return $this->apply_lcp_candidate_optimizations($html, $manual_selector_candidates[0]);
        }
        if ($this->has_manual_lcp_selector_configuration()) {
            return $html;
        }

        $has_standard_images = false !== stripos($html, '<img');
        $has_sr7_markup = false !== stripos($html, '<sr7-') || false !== stripos($html, 'sr7-module') || false !== stripos($html, $this->get_revslider_uploads_public_path_marker());
        $manual_configuration = $this->get_effective_manual_lcp_configuration();
        $has_manual_lcp_override = !empty($manual_configuration['images']);
        if (!$has_standard_images && !$has_sr7_markup && !$has_manual_lcp_override) {
            return $html;
        }

        if (!$this->html_tag_processor_available()) {
            return $html;
        }

        return $this->optimize_lcp_image_markup_with_tag_processor($html);
    }

private function set_lcp_marker_on_start_tag($tag, $is_sr7 = false)
    {
        $tag = (string) $tag;
        if ('' === $tag) {
            return $tag;
        }

        $attribute = $is_sr7 ? 'data-ultracache-sr7-lcp' : 'data-ultracache-lcp';
        if (false !== stripos($tag, $attribute . '=')) {
            return $tag;
        }

        return $this->set_or_add_html_tag_attribute($tag, $attribute, '1');
    }

private function optimize_lcp_image_markup_with_tag_processor($html)
    {
        $best = $this->find_best_sr7_lcp_candidate($html);

        foreach ($this->get_lcp_opening_tag_processors($html) as $opening) {
            $candidate = $this->extract_best_lcp_candidate_from_current_tag($opening['processor']);
            if (null === $candidate) {
                continue;
            }

            if (null === $best || $this->compare_lcp_candidates_by_score_then_area($candidate, $best) < 0) {
                $best = $candidate;
            }
        }

        $wp_post_image_candidate = $this->find_first_wp_post_image_lcp_candidate($html);
        if ($this->should_prefer_wp_post_image_lcp_candidate($wp_post_image_candidate, $best)) {
            $best = $wp_post_image_candidate;
        }

        return $this->apply_lcp_candidate_optimizations($html, $best);
    }

private function apply_lcp_candidate_optimizations($html, $best)
    {
        if (null === $best || empty($best['url'])) {
            return $html;
        }

        $updated = $this->boost_lcp_candidate_markup($html, $best);
        $preload = $this->inject_lcp_preload_link($updated, $best['url']);


        return $preload;
    }

private function boost_lcp_candidate_markup($html, array $candidate)
    {
        $raw_url = isset($candidate['raw_url']) ? (string) $candidate['raw_url'] : '';
        $attribute = isset($candidate['attribute']) ? (string) $candidate['attribute'] : '';
        $tag = isset($candidate['tag']) ? strtoupper((string) $candidate['tag']) : '';
        if ('' === $raw_url || '' === $attribute || '' === $tag) {
            return $html;
        }

        if ('IMG' !== $tag && 'VIDEO' !== $tag && 'SR7-IMG' !== $tag) {
            return $html;
        }

        if (!empty($candidate['is_manual_selector'])) {
            // The resource URL can occur outside the block the user selected.
            // Keep its native byte span instead of boosting the first equal URL.
            $target = $this->find_manual_lcp_selector_target($html);
            if (isset($target['offset'], $target['boundary_offset'])) {
                $start = (int) $target['offset'];
                $length = (int) $target['boundary_offset'] - $start;
                $block = substr($html, $start, $length);
                $processed = $this->boost_lcp_candidate_markup_with_processor($block, $candidate, $tag, $attribute, $raw_url);
                return is_string($processed) ? substr_replace($html, $processed, $start, $length) : $html;
            }
        }
        $processed = $this->boost_lcp_candidate_markup_with_processor($html, $candidate, $tag, $attribute, $raw_url);
        return is_string($processed) ? $processed : $html;
    }

private function boost_lcp_candidate_markup_with_processor($html, array $candidate, $tag, $attribute, $raw_url)
    {
        if (!$this->html_tag_processor_available() || !is_string($html) || '' === $html) {
            return null;
        }

        $tag = strtoupper((string) $tag);
        $tag_name = ('SR7-IMG' === $tag) ? 'SR7-IMG' : $tag;
        $attribute = strtolower((string) $attribute);
        $normalized_raw_url = $this->normalize_public_resource_url($raw_url);

        try {
            $changed = false;
            $updated_html = null;
            foreach ($this->get_lcp_opening_tag_processors($html, $tag_name) as $opening) {
                $processor = $opening['processor'];
                $value = $processor->get_attribute($attribute);
                if (!$this->lcp_candidate_attribute_value_matches($value, $attribute, $normalized_raw_url, $raw_url)) {
                    continue;
                }

                if ('high' !== (string) $processor->get_attribute('fetchpriority')) {
                    $processor->set_attribute('fetchpriority', 'high');
                    $changed = true;
                }

                $marker_attribute = ('SR7-IMG' === $tag || !empty($candidate['is_sr7'])) ? 'data-ultracache-sr7-lcp' : 'data-ultracache-lcp';
                if (null === $processor->get_attribute($marker_attribute)) {
                    $processor->set_attribute($marker_attribute, '1');
                    $changed = true;
                }

                if (!empty($candidate['lcp_reason']) && (string) $processor->get_attribute('data-ultracache-lcp-reason') !== (string) $candidate['lcp_reason']) {
                    $processor->set_attribute('data-ultracache-lcp-reason', (string) $candidate['lcp_reason']);
                    $changed = true;
                }
                if (isset($candidate['score']) && (string) $processor->get_attribute('data-ultracache-lcp-score') !== (string) (int) $candidate['score']) {
                    $processor->set_attribute('data-ultracache-lcp-score', (string) (int) $candidate['score']);
                    $changed = true;
                }

                if (!empty($candidate['is_sr7'])) {
                    if (!empty($candidate['sr7_role']) && (string) $processor->get_attribute('data-ultracache-sr7-role') !== (string) $candidate['sr7_role']) {
                        $processor->set_attribute('data-ultracache-sr7-role', (string) $candidate['sr7_role']);
                        $changed = true;
                    }
                }

                if ('IMG' === $tag || 'SR7-IMG' === $tag) {
                    $loading = $processor->get_attribute('loading');
                    if (null === $loading || false === $loading || 'lazy' === strtolower((string) $loading)) {
                        $processor->set_attribute('loading', 'eager');
                        $changed = true;
                    }

                    if (null === $processor->get_attribute('decoding')) {
                        $processor->set_attribute('decoding', 'sync');
                        $changed = true;
                    }
                }

                $updated_html = substr_replace($html, $processor->get_updated_html(), $opening['tag']['offset'], strlen($opening['tag']['raw']));
                break;
            }

            if (!$changed) {
                return null;
            }

            return is_string($updated_html) && '' !== $updated_html ? $updated_html : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
