<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_HTML_Output_Trait
{
        /** Reuse the native read cursor while callers inspect the same tag bytes. */
        private $html_attribute_reader_source = null;
        private $html_attribute_reader = null;

        private function get_public_resource_origin_type($url)
        {
            $url = (string) $url;
            $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            $path = strtolower((string) wp_parse_url($url, PHP_URL_PATH));
            if ('' !== $host) {
                $is_local = function_exists('ultracache_is_public_site_url')
                    ? ultracache_is_public_site_url($url)
                    : $host === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
                if (!$is_local) {
                    return 'external';
                }
            }
            $core_markers = array_values(array_filter(array(
                function_exists('ultracache_wordpress_includes_public_path') ? ultracache_wordpress_includes_public_path() : '',
                function_exists('ultracache_wordpress_admin_public_path') ? ultracache_wordpress_admin_public_path() : '',
            )));
            if (function_exists('ultracache_public_path_contains_any') && ultracache_public_path_contains_any($path, $core_markers)) {
                return 'core';
            }

            $generated_marker = function_exists('ultracache_generated_asset_public_path') ? ultracache_generated_asset_public_path() : '';
            if ('' !== $generated_marker && function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, $generated_marker)) {
                return 'ultracache-cache';
            }
            $cache_marker = function_exists('ultracache_content_cache_storage_url') ? (string) wp_parse_url(ultracache_content_cache_storage_url(), PHP_URL_PATH) : '';
            if ('' !== $cache_marker && function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, $cache_marker)) {
                return 'ultracache-cache';
            }
            if (function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, ultracache_plugins_public_path())) {
                return 'plugin';
            }
            if (function_exists('ultracache_public_path_contains_any') && ultracache_public_path_contains_any($path, ultracache_themes_public_paths())) {
                return 'theme';
            }
            if (function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, ultracache_uploads_public_path())) {
                return 'uploads';
            }
            return 'local';
        }

        private function get_public_resource_path_fragment($url)
        {
            $path = (string) wp_parse_url((string) $url, PHP_URL_PATH);
            if ('' === $path) {
                $path = (string) $url;
            }
            $path = rawurldecode($path);
            $path = preg_replace('/[\r\n\t]+/', '', $path);
            return trim((string) $path);
        }

        private function html_tag_has_attribute($tag, $attribute)
        {
            $tag = (string) $tag;
            $attribute = preg_quote((string) $attribute, '/');
            return (bool) preg_match('/\s' . $attribute . '(?:\s*=|\s|>|\/)/i', $tag);
        }

        private function get_html_offset_location($offset, $head_end)
        {
            $offset = (int) $offset;
            $head_end = is_int($head_end) ? $head_end : -1;
            return ($head_end < 0 || $offset <= $head_end) ? 'head' : 'body';
        }

        private function get_html_tag_ranges_by_name($html, $tag_name)
        {
            $html = is_string($html) ? $html : (string) $html;
            $tag_name = preg_replace('/[^a-z0-9_-]/i', '', (string) $tag_name);
            if ('' === $html || '' === $tag_name) {
                return array();
            }

            $ranges = array();
            if (preg_match_all("/<" . preg_quote($tag_name, "/") . "\\b[^>]*>[\\s\\S]*?<\\/" . preg_quote($tag_name, "/") . ">/i", $html, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ((array) $matches[0] as $match) {
                    $start = isset($match[1]) ? (int) $match[1] : -1;
                    $text = isset($match[0]) ? (string) $match[0] : '';
                    if ($start >= 0 && '' !== $text) {
                        $ranges[] = array($start, $start + strlen($text));
                    }
                }
            }

            return $ranges;
        }

        private function is_html_offset_inside_ranges($offset, array $ranges)
        {
            $offset = (int) $offset;
            foreach ($ranges as $range) {
                if (!is_array($range) || count($range) < 2) {
                    continue;
                }
                if ($offset >= (int) $range[0] && $offset < (int) $range[1]) {
                    return true;
                }
            }
            return false;
        }

        private function get_matching_fragment($handle, $url, $tag, array $fragments)
        {
            $haystacks = array(
                strtolower(trim((string) $handle)),
                strtolower(trim((string) $url)),
                strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH)),
                strtolower((string) $tag),
            );
            foreach ($fragments as $fragment) {
                $fragment = strtolower(trim((string) $fragment));
                if ('' === $fragment) {
                    continue;
                }
                foreach ($haystacks as $haystack) {
                    if ('' !== $haystack && false !== strpos($haystack, $fragment)) {
                        return $fragment;
                    }
                }
            }
            return '';
        }

        private function apply_html_rewrite_safely($html, $label, callable $callback, $profile = true)
        {
            if (!is_string($html) || '' === $html) {
                return $html;
            }

            if ($profile && $this->is_store_profiler_enabled()) {
                return $this->profile_store_stage($label, $html, function ($html) use ($label, $callback) {
                    return $this->apply_html_rewrite_safely($html, $label, $callback, false);
                });
            }

            $original = $html;
            try {
                $candidate = $callback($html);
            } catch (\Throwable $e) {
                $this->record_html_rewrite_safety_bailout($label, 'exception', $e->getMessage());
                return $original;
            }

            if (!is_string($candidate)) {
                $this->record_html_rewrite_safety_bailout($label, 'non-string');
                return $original;
            }

            return $candidate;
        }

        private function apply_html_array_rewrite_safely($html, $label, callable $callback, $profile = true)
        {
            $result = array(
                'html' => $html,
                'safe' => true,
            );

            if (!is_string($html) || '' === $html) {
                return $result;
            }

            if ($profile && $this->is_store_profiler_enabled()) {
                $before = $html;
                $before_bytes = strlen($before);
                $start = microtime(true);
                $candidate = $this->apply_html_array_rewrite_safely($html, $label, $callback, false);
                $duration_ms = (int) round((microtime(true) - $start) * 1000);
                $candidate_html = isset($candidate['html']) && is_string($candidate['html']) ? $candidate['html'] : $html;
                $after_bytes = strlen($candidate_html);
                $this->store_profile['stages'][] = array_merge(array(
                    'stage' => sanitize_key((string) $label),
                    'bytes_in' => (int) $before_bytes,
                    'bytes_out' => (int) $after_bytes,
                    'delta_bytes' => (int) ($after_bytes - $before_bytes),
                    'duration_ms' => $duration_ms,
                    'safe' => !empty($candidate['safe']) ? 'true' : 'false',
                ), $this->collect_store_profile_html_counts($candidate_html));
                return $candidate;
            }

            try {
                $candidate = $callback($html);
            } catch (\Throwable $e) {
                $this->record_html_rewrite_safety_bailout($label, 'exception', $e->getMessage());
                $result['safe'] = false;
                return $result;
            }

            if (!is_array($candidate)) {
                $this->record_html_rewrite_safety_bailout($label, 'non-array');
                $result['safe'] = false;
                return $result;
            }

            if (!isset($candidate['html']) || !is_string($candidate['html'])) {
                $this->record_html_rewrite_safety_bailout($label, 'non-string-html');
                $result['safe'] = false;
                return $result;
            }
            $candidate_html = $candidate['html'];

            $candidate['html'] = $candidate_html;
            $candidate['safe'] = true;
            return $candidate;
        }

        private function record_html_rewrite_safety_bailout($label, $reason, $detail = '')
        {
            if (!empty($this->collector_request_url)) { $this->collector_rewrite_failures[] = $label . ': ' . $reason . '. ' . $detail; }
            $label = sanitize_key((string) $label);
            $reason = sanitize_key((string) $reason);
            if ('' === $label) {
                $label = 'unknown';
            }
            if ('' === $reason) {
                $reason = 'unknown';
            }

            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('html_rewrite', 'rewrite_failed', trim(sprintf(
                    /* translators: 1: transformation stage, 2: failure type, 3: exception detail. */
                    __('HTML transformation failed in %1$s (%2$s). %3$s', 'ultracache'),
                    $label, $reason, (string) $detail
                )), array('stage' => $label, 'detail' => $reason));
            }

        }

        private function get_frontend_rewrite_profile($html, array $settings = array())
        {
            $slider_safe_mode = !empty($settings['slider_safe_mode']) && $this->should_use_safe_frontend_optimization_mode($html);
            $safe_mode = $slider_safe_mode;

            $reason = '';
            if ($slider_safe_mode) {
                $reason = 'slider-hero-detected';
            }

            return array(
                'slider_safe_mode' => (bool) $slider_safe_mode,
                'safe_mode' => (bool) $safe_mode,
                'reason' => $reason,
            );
        }

        private function apply_frontend_performance_optimizations($html, array $context = array())
        {
            $this->last_source_analysis_notices = array();
            if (!is_string($html) || '' === $html) {
                return $html;
            }

            if (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations()) {
                return $html;
            }

            $target_url = '';
            if (!empty($context['url'])) {
                $target_url = esc_url_raw((string) $context['url']);
            } elseif (!empty($context['request_url'])) {
                $target_url = esc_url_raw((string) $context['request_url']);
            }

            $html = $this->normalize_protocol_relative_urls_in_html($html);

            if ($this->is_frontpage_css_scan_mode()) {
                return $html;
            }

            $settings = $this->get_settings();
            if (!empty($settings['protect_elementor_compatibility'])) {
                $settings = $this->apply_elementor_js_compatibility_context($html, $settings);
            }
            $html = $this->apply_html_rewrite_safely($html, 'normalize-script-loading-attrs', function ($html) use ($settings) {
                return $this->normalize_protected_script_loading_attributes_in_html($html, $settings);
            });
            $rewrite_profile = $this->get_frontend_rewrite_profile($html, $settings);
            $slider_safe_mode = !empty($rewrite_profile['slider_safe_mode']);
            $safe_mode = !empty($rewrite_profile['safe_mode']);

            // Explicit resource selections have their own saved list. The chain
            // switch controls automatic discovery and selected chain rewrites.
            $html = $this->apply_html_rewrite_safely($html, 'manual-critical-preloads', function ($html) use ($settings) {
                return $this->inject_manual_critical_preload_links($html, $settings);
            });
            if (!empty($settings['critical_request_chain_relief'])) {
                $html = $this->apply_html_rewrite_safely($html, 'critical-request-chain-relief', function ($html) use ($settings) {
                    return $this->apply_critical_request_chain_relief($html, $settings);
                });
            }

            if (!empty($settings['async_css_include_list'])) {
                $manual_async = $this->rewrite_safe_async_css_links($html, true);
                $html = $manual_async['html'];
            }

            if ($this->is_asset_cleanup_selected_for_request($settings)) {
                $html = $this->apply_html_rewrite_safely($html, 'asset-chain-cleanup', function ($html) use ($settings) {
                    return $this->apply_asset_chain_cleanup_to_html($html, $settings);
                });
            }

            $html = $this->prepare_wpbakery_carousel_layout($html, $settings);
            $html = $this->apply_selected_css_bundles($html, $settings, $target_url);

            if (!empty($settings['cls_dimensions'])) {
                $cls_dimensions_result = $this->apply_html_array_rewrite_safely($html, 'cls-dimensions', function ($html) {
                    return $this->inject_safe_cls_dimensions($html);
                });
                if (is_array($cls_dimensions_result)) {
                    if (!empty($cls_dimensions_result['safe'])) {
                        $html = isset($cls_dimensions_result['html']) && is_string($cls_dimensions_result['html']) ? $cls_dimensions_result['html'] : $html;

                    }
                }
            }

            $html = $this->apply_selected_font_styles($html, $settings, $target_url);

            if (!empty($settings['delay_js_include_list']) || !empty($settings['delay_non_critical_js']) || !empty($settings['delay_safe_third_party_js']) || !empty($settings['delay_functional_third_party_js']) || !empty($settings['delay_all_third_party_js'])) {
                $html = $this->apply_html_rewrite_safely($html, 'delay-selected-pattern-scripts', function ($html) use ($settings) {
                    return $this->delay_third_party_analytics_scripts_in_html($html, $settings);
                });
            }

            if (!empty($settings['media_optimization_enabled']) && !empty($settings['lcp_image_priority'])) {
                // LCP discovers the same native sources the browser will use.
                // Later media reconciliation still owns generated/late CSS.
                $html = Ultra_Cache_Media_Converter::get_instance()->rewrite_picture_image_markup_with_context($html, $context);
            }
            $html = $this->apply_lcp_priority_pipeline($html, $settings, $slider_safe_mode, $target_url);

            if (!empty($settings['lazy_load_images'])) {
                $html = $this->apply_html_rewrite_safely($html, 'lazy-load-async-images', function ($html) use ($settings) {
                    return $this->apply_lazy_load_images_to_html($html, $settings);
                });
            }

            if (!empty($settings['lazy_load_third_party_iframes'])) {
                $html = $this->apply_html_rewrite_safely($html, 'lazy-load-third-party-iframes', function ($html) {
                    return $this->apply_lazy_load_third_party_iframes_to_html($html);
                });
            }

            if ($this->should_apply_lcp_boundary_defer($settings, $slider_safe_mode)) {
                $html = $this->apply_html_rewrite_safely($html, 'lcp-boundary-defer', function ($html) use ($settings) {
                    return $this->apply_lcp_boundary_defer_to_html($html, $settings);
                });
            }

            if (!empty($settings['delay_all_js'])) {
                $html = $this->apply_html_rewrite_safely($html, 'delay-all-js-final-pass', function ($html) use ($settings) {
                    return $this->apply_defer_all_js_to_html($html, $settings);
                });
            }

            if (!empty($settings['defer_js']) && empty($settings['delay_all_js'])) {
                $html = $this->apply_html_rewrite_safely($html, 'reconcile-registered-defer-routes', function ($html) use ($settings) {
                    return $this->ultracache_reconcile_registered_defer_html_routes($html, $settings);
                });
            }

            if (!empty($settings['defer_all_js']) && empty($settings['delay_all_js'])) {
                $html = $this->apply_html_rewrite_safely($html, 'native-defer-all-js-inline-externalize', function ($html) use ($settings) {
                    return $this->apply_native_defer_all_js_to_html($html, $settings);
                });
            }

            if (!empty($settings['delay_js_include_list']) || !empty($settings['delay_all_js']) || !empty($settings['defer_js']) || !empty($settings['delay_safe_third_party_js']) || !empty($settings['delay_functional_third_party_js']) || !empty($settings['delay_all_third_party_js']) || !empty($settings['delay_non_critical_js'])) {
                $html = $this->apply_html_rewrite_safely($html, 'restore-user-excluded-delayed-js', function ($html) use ($settings) {
                    return $this->restore_user_excluded_delayed_scripts_in_html($html, $settings);
                });
            }

            if (!empty($settings['delay_js_include_list']) || !empty($settings['defer_js']) || !empty($settings['defer_all_js']) || !empty($settings['delay_all_js']) || !empty($settings['delay_safe_third_party_js']) || !empty($settings['delay_functional_third_party_js']) || !empty($settings['delay_all_third_party_js']) || !empty($settings['delay_non_critical_js']) || !empty($settings['lcp_boundary_defer'])) {
                $html = $this->apply_html_rewrite_safely($html, 'normalize-js-dependency-lanes', function ($html) use ($settings, $context) {
                    $profile_dependencies = $this->is_store_profiler_enabled();
                    if ($profile_dependencies) { $this->profile_request_checkpoint('js_inline_companion_groups_start'); }
                    $html = $this->ultracache_normalize_inline_companion_group_lanes_in_html($html, $settings);
                    if ($profile_dependencies) { $this->profile_request_checkpoint('js_inline_companion_groups_end'); }
                    if ($profile_dependencies) { $this->profile_request_checkpoint('js_source_dependency_routes_start'); }
                    $html = $this->ultracache_apply_final_source_dependency_routes($html, $settings,
                        (string) ($context['url'] ?? $context['request_url'] ?? $this->get_current_request_url()));
                    if ($profile_dependencies) { $this->profile_request_checkpoint('js_source_dependency_routes_end'); }
                    return $html;
                });

                $html = $this->apply_html_rewrite_safely($html, 'dedupe-final-js-execution-identities', function ($html) {
                    return $this->ultracache_dedupe_final_script_execution_identities_in_html($html);
                });

                $html = $this->apply_html_rewrite_safely($html, 'delayed-script-preloads', function ($html) use ($context) {
                    return $this->ultracache_remove_delayed_script_preloads_in_html($html,
                        (string) ($context['url'] ?? $context['request_url'] ?? $this->get_current_request_url()));
                });

                $html = $this->apply_html_rewrite_safely($html, 'collect-non-native-inline-registry', function ($html) use ($settings) {
                    return $this->ultracache_collect_non_native_inline_registry_in_html($html, $settings);
                });

                $html = $this->apply_html_rewrite_safely($html, 'parser-early-interaction-capture', function ($html) {
                    return $this->ultracache_place_interaction_capture_before_page_scripts($html);
                });
            }

            if (class_exists('Ultra_Cache_Part_Delivery_Preview', false)
                && (Ultra_Cache_Part_Delivery_Preview::current()['kind'] ?? '') === 'frontend') {
                // Explicit observation remains early when the selected JS strategy is Native.
                $html = $this->ultracache_place_interaction_capture_before_page_scripts($html);
            }
            $html = $this->apply_selected_stylesheet_compatibility($html, $settings);

            return $html;
        }

        /** Shared CSS builders and replacements for cache, Warm and collector callers. */
        private function apply_selected_css_bundles($html, array $settings, $target_url)
        {
            $async_css_build_queued = false;
            if (!empty($settings['homepage_css_bundle'])) {
                $bundle_mode = isset($settings['homepage_css_bundle_mode']) ? strtolower(trim((string) $settings['homepage_css_bundle_mode'])) : 'safe';
                $bundle_mode = in_array($bundle_mode, array('safe', 'aggressive', 'full'), true) ? $bundle_mode : 'safe';
                $bundle_scope = $this->get_css_bundle_scope($settings);

                // A failed route's error document is not a new page to build.
                // Keep existing CSS delivery and explicit Warm independent of
                // automatic first-visit discovery, including Page Cache OFF.
                $entry_response_error = (function_exists('is_404') && is_404()) || (int) http_response_code() >= 400;
                // Each ordered bundle replaces its own sources at their original position.
                if ('' !== $bundle_mode && !$entry_response_error && !$this->is_ultracache_internal_loopback_request()) {
                    $is_frontpage_context = '' !== $target_url ? $this->is_frontpage_request_url($target_url) : $this->is_frontpage_request_url();
                    if ('per-page' === $bundle_scope || ('homepage' === $bundle_scope && $is_frontpage_context) || ('shared' === $bundle_scope && $is_frontpage_context)) {
                        if (!empty($settings['page_css_bundle_on_entry'])) {
                            $this->profile_store_event('build_page_css_bundle_on_entry', $html, function ($html) use ($settings) {
                                $this->maybe_build_page_css_bundle_on_entry($html, $settings);
                                return true;
                            });
                        } elseif (!empty($settings['page_css_bundle_async_on_entry'])) {
                            $async_css_build_queued = $this->profile_store_event('queue_page_css_bundle_async_on_entry', $html, function ($html) use ($settings) {
                                return $this->maybe_enqueue_page_css_bundle_async_on_entry($settings);
                            });
                        }
                    }
                }

                if ('' !== $bundle_mode) {
                    $bundle_entry_url = '' !== $target_url ? $target_url : $this->get_current_request_url();
                    $bundle_home_url = $this->get_css_bundle_home_url_for_page($bundle_entry_url);
                    if ('homepage' === $bundle_scope) {
                        $is_frontpage_context = '' !== $target_url ? $this->is_frontpage_request_url($target_url) : $this->is_frontpage_request_url();
                        if ($is_frontpage_context) {
                            $html = $this->apply_html_rewrite_safely($html, 'replace-homepage-css-bundle', function ($html) use ($bundle_home_url, $bundle_entry_url) {
                                return $this->maybe_replace_page_stylesheet_links_with_bundle($html, $bundle_home_url, $bundle_entry_url);
                            });
                        }
                    } elseif ('shared' === $bundle_scope) {
                        $html = $this->apply_html_rewrite_safely($html, 'replace-shared-css-bundle', function ($html) use ($bundle_home_url, $bundle_entry_url) {
                            return $this->maybe_replace_page_stylesheet_links_with_bundle($html, $bundle_home_url, $bundle_entry_url);
                        });
                    } else {
                        $html = $this->apply_html_rewrite_safely($html, 'replace-page-css-bundle', function ($html) use ($bundle_entry_url) {
                            return $this->maybe_replace_page_stylesheet_links_with_bundle($html, $bundle_entry_url, $bundle_entry_url);
                        });
                    }
                }
            }

            if (!empty($settings['leftover_css_bundle']) && !empty($settings['homepage_css_bundle']) && isset($bundle_mode) && in_array((string) $bundle_mode, array('safe', 'aggressive', 'full'), true)) {
                // Consolidate Remaining CSS is an independent post-bundle pass. It should
                // follow the user's leftoverCssBundleEnabled setting regardless of the
                // selected main CSS bundle mode; the mode only controls the main bundle.
                $html = $this->profile_store_stage('consolidate-leftover-css-bundle', $html, function ($html) use ($settings, $async_css_build_queued) {
                    return $this->maybe_consolidate_leftover_stylesheet_links($html, $settings, !$async_css_build_queued);
                });
            }



            return $html;
        }

        private function apply_selected_font_styles($html, array $settings, $target_url)
        {
            if (!empty($settings['google_fonts_local_optimization'])) {
                $html = $this->apply_html_rewrite_safely($html, 'google-fonts-local-links', function ($html) {
                    return $this->rewrite_google_fonts_links_to_local_in_html($html);
                });
            } elseif (!empty($settings['google_fonts_swap'])) {
                $html = $this->apply_html_rewrite_safely($html, 'google-fonts-display-swap', function ($html) {
                    return $this->rewrite_google_fonts_display_swap_in_html($html);
                });
            }


            $font_policy = $this->get_font_optimization_policy($settings);

            if (!empty($font_policy['font_display_css'])) {
                $html = $this->apply_html_rewrite_safely($html, 'central-inline-font-display-normalize', function ($html) {
                    return $this->normalize_inline_style_font_display_in_html($html);
                });
            }

            if (!empty($font_policy['font_css_links'])) {
                $html = $this->apply_html_rewrite_safely($html, 'self-hosted-font-css-links', function ($html) {
                    return $this->optimize_self_hosted_font_css_links($html);
                });
            }

            if (!empty($font_policy['self_hosted_css']) && false !== stripos((string) $html, '.ttf')) {
                $html = $this->apply_html_rewrite_safely($html, 'final-generic-ttf-font-face-cleanup', function ($html) {
                    return $this->rewrite_inline_font_face_ttf_sources_to_linked_woff2($html);
                });
            }

            if (!empty($font_policy['runtime_rewrite'])) {
                // Runtime font CSS rewrites are intentionally allowed during slider/hero safe mode.
                // The helper only rewrites late stylesheet href attributes via MutationObserver and
                // does not alter slider markup, script ordering, or LCP preload selection.
                $html = $this->apply_html_rewrite_safely($html, 'runtime-font-css-map', function ($html) {
                    return $this->inject_runtime_font_css_url_map($html);
                });
            }

            if (!empty($settings['font_mix_css_bundle'])) {
                $html = $this->profile_store_stage('consolidate-font-mix-css-bundle', $html, function ($html) use ($settings, $target_url) {
                    return $this->maybe_consolidate_font_mix_stylesheet_links($html, $settings, $target_url);
                });
            }

            if (!empty($settings['media_optimization_enabled']) || !empty($settings['css_minification']) || !empty($settings['remove_unused_static_css'])) {
                $html = $this->apply_html_rewrite_safely($html, 'linked-css-media-url-rewrite', function ($html) {
                    return $this->rewrite_linked_local_stylesheet_media_urls_in_html($html);
                });
            }

            if (!empty($settings['async_css_include_list']) || !empty($settings['async_css']) || !empty($settings['async_external_css']) || !empty($settings['async_consent_css_auto']) || !empty($settings['aggressive_async_css']) || !empty($settings['font_mix_css_bundle_async'])) {
                $html = $this->apply_async_css_links_to_html($html);
            }

            if (!empty($font_policy['delay_icon_fonts'])) {
                $html = $this->prepare_delayed_font_sources_in_html($html, $target_url);
            }

            return $html;
        }

        /** Stabilize the native single-slide, horizontal auto-height layout. */
        private function prepare_wpbakery_carousel_layout($html, array $settings)
        {
            if (empty($settings['protect_wpbakery_animations']) || !$this->html_tag_processor_available()
                || false === strpos($html, 'vc_images_carousel')) { return $html; }
            $processor = new WP_HTML_Tag_Processor($html);
            $found = false;
            while ($processor->next_tag('DIV')) {
                if (!$processor->has_class('vc_images_carousel') || $processor->has_class('vc_build')
                    || 'vc_carousel' !== $processor->get_attribute('data-ride')
                    || 'horizontal' !== $processor->get_attribute('data-mode')
                    || '1' !== $processor->get_attribute('data-per-view')
                    || 'false' !== $processor->get_attribute('data-partial')
                    || 'yes' !== $processor->get_attribute('data-auto-height')) { continue; }
                $processor->set_attribute('data-ultracache-vc-layout', '1');
                $found = true;
            }
            if (!$found) { return $html; }
            $updated = $processor->get_updated_html();
            if (false !== strpos($updated, 'id="ultracache-wpbakery-carousel-layout-css"')) { return $updated; }
            // A normal local stylesheet can be consolidated by the selected CSS
            // bundler and does not require relaxing an inline-style CSP.
            $nonce = '';
            $styles = new WP_HTML_Tag_Processor($html);
            while ($styles->next_tag()) {
                if (!in_array($styles->get_tag(), array('STYLE', 'LINK'), true)) { continue; }
                $value = $styles->get_attribute('nonce');
                if (is_string($value) && '' !== $value) { $nonce = ' nonce="' . esc_attr($value) . '"'; break; }
            }
            $href = add_query_arg('ver', ULTRACACHE_VERSION, ULTRACACHE_URL . 'assets/css/wpbakery-carousel-layout.css');
            $link = '<link rel="stylesheet" id="ultracache-wpbakery-carousel-layout-css" href="' . esc_url($href) . '"' . $nonce . '>';
            // Keep the helper adjacent to authored styles so an enabled bundle
            // can consume it without crossing inline-CSS cascade boundaries.
            foreach (ultracache_scan_raw_html_tags($updated, array('link')) as $tag) {
                if ($tag['closing']) { continue; }
                $node = new WP_HTML_Tag_Processor($tag['raw']);
                if (!$node->next_tag()) { continue; }
                $rels = preg_split('/\s+/', strtolower((string) $node->get_attribute('rel')));
                if (in_array('stylesheet', $rels, true)) {
                    return substr_replace($updated, $link . "\n", $tag['offset'], 0);
                }
            }
            $result = $this->insert_html_before_closing_head($updated, $link);
            return $result === $updated ? $html : $result;
        }

        private function apply_selected_stylesheet_compatibility($html, array $settings)
        {
            // Each LINK occurrence participates in the authored cascade. Native
            // resource caching handles repeated URLs without removing that order.
            $html = $this->apply_html_rewrite_safely($html, 'sr7-stylesheet-preload-compat', function ($html) use ($settings) {
                return $this->prepare_sr7_stylesheet_preload_compatibility($html, $settings);
            });

            return $html;
        }

        private function apply_critical_request_chain_relief($html, array $settings = array())
        {
            if (!is_string($html) || '' === $html) {
                return $html;
            }

            $html = $this->inject_detected_slider_fetch_preloads($html, $settings);

            return $html;
        }

        private function is_asset_cleanup_selected_for_request(array $settings, $request_url = '')
        {
            return (!empty($settings['asset_cleanup_woo_product_assets']) || !empty($settings['asset_cleanup_product_filter_assets']) || !empty($settings['asset_cleanup_woo_blocks_css']))
                && !$this->current_request_matches_asset_cleanup_exclusion($settings, $request_url);
        }

        private function apply_asset_chain_cleanup_to_html($html, array $settings = array(), $selected_for_request = null)
        {
            if (!is_string($html) || '' === $html) {
                return $html;
            }

            $selected_for_request = $selected_for_request ?? $this->is_asset_cleanup_selected_for_request($settings);
            if (!$selected_for_request || $this->html_has_asset_cleanup_exclusion($html, $settings)) { return $html; }

            if (!empty($settings['asset_cleanup_woo_product_assets']) && !$this->html_has_single_product_context($html)) {
                $html = $this->remove_asset_tags_matching_fragments($html, $this->get_woocommerce_product_asset_cleanup_fragments(), $settings);
            }

            if (!empty($settings['asset_cleanup_product_filter_assets']) && !$this->html_has_product_filter_context($html)) {
                $html = $this->remove_asset_tags_matching_fragments($html, $this->get_product_filter_asset_cleanup_fragments(), $settings);
            }

            if (!empty($settings['asset_cleanup_woo_blocks_css']) && !$this->html_has_woocommerce_block_context($html)) {
                $html = $this->remove_asset_tags_matching_fragments($html, array('wc-blocks.css', 'wc-blocks-style', 'woocommerce-blocks'), $settings);
            }

            return $html;
        }

        private function remove_asset_tags_matching_fragments($html, array $fragments, array $settings = array())
        {
            if (empty($fragments)) {
                return $html;
            }

            $processed = $this->remove_asset_tags_matching_fragments_with_processor($html, $fragments, $settings);
            return is_string($processed) ? $processed : $html;
        }

        private function remove_asset_tags_matching_fragments_with_processor($html, array $fragments, array $settings = array())
        {
            if (!is_string($html) || '' === $html) { return null; }
            $records = ultracache_scan_raw_html_tags($html, array('script', 'link', 'style'));
            $excluded = $this->get_asset_cleanup_exclude_fragments($settings);
            $protected = $this->get_asset_cleanup_required_resources($records, $fragments, $settings);
            $selected = array(); $families = array();
            foreach ($records as $index => $record) {
                if (!empty($record['closing']) || !in_array($record['name'], array('script', 'link'), true)) { continue; }
                $attrs = $this->extract_html_tag_attributes($record['raw']);
                $url = 'script' === $record['name'] ? (string) ($attrs['src'] ?? $attrs['data-ultracache-src'] ?? '') : (string) ($attrs['href'] ?? '');
                $handle = (string) ($attrs['data-ultracache-handle'] ?? '');
                if ('' === $handle) { $handle = preg_replace('script' === $record['name'] ? '/-js$/' : '/-css$/', '', (string) ($attrs['id'] ?? $attrs['data-ultracache-id'] ?? '')); }
                if ('' === $url || !$this->asset_matches_fragment_list($handle, $url, $fragments)
                    || $this->asset_matches_fragment_list($handle, $url, $excluded)
                    || isset($protected['handles'][$record['name']][$handle]) || isset($protected['urls'][$url])) { continue; }
                $selected[$index] = true;
                if ('' !== $handle) {
                    foreach ('script' === $record['name'] ? array('-js-before', '-js-after', '-js-extra') : array('-inline-css') as $suffix) { $families[$handle . $suffix] = true; }
                }
            }
            // Remove only explicit family identities belonging to an asset that
            // was actually selected, never arbitrary neighboring inline code.
            foreach ($records as $index => $record) {
                if (!empty($record['closing']) || !in_array($record['name'], array('script', 'style'), true)) { continue; }
                $attrs = $this->extract_html_tag_attributes($record['raw']);
                $id = (string) ($attrs['id'] ?? $attrs['data-ultracache-id'] ?? '');
                if (isset($families[$id]) && empty($attrs['src']) && empty($attrs['data-ultracache-src'])) { $selected[$index] = true; }
            }
            $spans = array();
            foreach (array_keys($selected) as $index) {
                $record = $records[$index]; $end = $record['end'];
                if ('link' !== $record['name']) {
                    $close = $records[$index + 1] ?? array();
                    if (empty($close['closing']) || ($close['name'] ?? '') !== $record['name']) {
                        if (class_exists('Ultra_Cache_Error_History')) { Ultra_Cache_Error_History::record('html', 'asset_cleanup_incomplete_tag', __('Asset cleanup could not remove an incomplete script or style element.', 'ultracache'), array('stage' => 'asset-cleanup', 'detail' => $record['name'])); }
                        continue;
                    }
                    $end = $close['end'];
                }
                $spans[$record['offset']] = $end;
            }
            if (!$spans) { return null; }
            krsort($spans, SORT_NUMERIC);
            foreach ($spans as $start => $end) { $html = substr_replace($html, '', $start, $end - $start); }
            return $html;
        }

        private function get_asset_cleanup_exclude_fragments(array $settings = array())
        {
            $user_list = array();
            if (isset($settings['asset_cleanup_exclude_list']) && is_array($settings['asset_cleanup_exclude_list'])) {
                $user_list = $settings['asset_cleanup_exclude_list'];
            }

            return array_values(array_unique(array_filter(array_map('strval', $user_list), 'strlen')));
        }

        private function current_request_matches_asset_cleanup_exclusion(array $settings = array(), $request_url = '')
        {
            $request_uri = function_exists('ultracache_server_value') ? strtolower(sanitize_text_field(ultracache_server_value('REQUEST_URI'))) : '';
            if ('' !== $request_url) {
                $parts = wp_parse_url($request_url);
                $request_uri = strtolower(sanitize_text_field(($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '')));
            }
            if ('' === $request_uri) {
                return false;
            }

            foreach ($this->get_asset_cleanup_exclude_fragments($settings) as $fragment) {
                $fragment = strtolower(trim((string) $fragment));
                if ('' !== $fragment && false !== strpos($request_uri, $fragment)) {
                    return true;
                }
            }

            return false;
        }

        private function html_has_asset_cleanup_exclusion($html, array $settings = array())
        {
            $haystack = strtolower((string) $html);
            $resources = null;
            if ('' === $haystack) {
                return false;
            }

            foreach ($this->get_asset_cleanup_exclude_fragments($settings) as $fragment) {
                $fragment = strtolower(trim((string) $fragment));
                if ('' === $fragment) { continue; }
                // An asset match is scoped to that asset, even if its name is
                // repeated in inline configuration. Literal HTML/code markers
                // that do not identify an asset still protect the whole page.
                if ($this->asset_cleanup_fragment_identifies_resource($html, $fragment, $resources)) { continue; }
                if (false !== strpos($haystack, $fragment)) {
                    return true;
                }
            }

            return false;
        }

        private function asset_cleanup_fragment_identifies_resource($html, $fragment, &$resources)
        {
            if (null === $resources) {
                $resources = array();
                foreach (ultracache_scan_raw_html_tags((string) $html, array('script', 'link', 'style')) as $record) {
                    $identity = $this->get_asset_cleanup_resource_identity($record);
                    if ($identity) { $resources[] = $identity; }
                }
            }
            foreach ($resources as list($kind, $handle, $url)) {
                if ($this->asset_matches_fragment_list($handle, $url, array($fragment))) { return true; }
            }
            return false;
        }

        private function get_asset_cleanup_resource_identity(array $record)
        {
            if (!empty($record['closing']) || !in_array($record['name'], array('script', 'link', 'style'), true)) { return array(); }
            $attrs = $this->extract_html_tag_attributes($record['raw']);
            $kind = 'script' === $record['name'] ? 'script' : 'link';
            $url = 'script' === $kind ? (string) ($attrs['src'] ?? $attrs['data-ultracache-src'] ?? '') : (string) ($attrs['href'] ?? '');
            $handle = (string) ($attrs['data-ultracache-handle'] ?? '');
            $id = (string) ($attrs['id'] ?? $attrs['data-ultracache-id'] ?? '');
            if ('' === $handle) { $handle = preg_replace('script' === $kind ? '/-js(?:-(?:before|after|extra|translations))?$/' : '/(?:-inline)?-css$/', '', $id); }
            if ('' === $url) {
                $owned_inline = !empty($attrs['data-ultracache-handle']) || preg_match('script' === $kind ? '/-js(?:-(?:before|after|extra|translations))?$/' : '/-inline-css$/', $id);
                if (!$owned_inline) { return array(); }
            }
            return array($kind, $handle, $url);
        }

        /** Carry actual rendered dependencies across the raw-source warm boundary. */
        private function annotate_asset_cleanup_source_dependencies($html)
        {
            if (!$this->is_asset_cleanup_selected_for_request($this->get_settings())) { return $html; }
            global $wp_scripts, $wp_styles;
            $changes = array();
            foreach (ultracache_scan_raw_html_tags((string) $html, array('script', 'link', 'style')) as $record) {
                $identity = $this->get_asset_cleanup_resource_identity($record);
                if (!$identity) { continue; }
                list($kind, $handle) = $identity;
                $registry = 'script' === $kind ? $wp_scripts : $wp_styles;
                if ('' === $handle || !is_object($registry) || !isset($registry->registered[$handle])) { continue; }
                $seen = array($handle => true); $dependencies = array(); $pending = array($handle);
                while ($pending) {
                    $current = array_pop($pending);
                    foreach ((array) ($registry->registered[$current]->deps ?? array()) as $dependency) {
                        $dependency = (string) $dependency;
                        if ('' === $dependency || isset($seen[$dependency])) { continue; }
                        $seen[$dependency] = true; $dependencies[] = $dependency; $pending[] = $dependency;
                    }
                }
                if (!$dependencies) { continue; }
                // Raw-text openers need a closing token for WordPress to expose
                // their attributes. Only replace the original opener below.
                $closing = in_array($record['name'], array('script', 'style'), true) ? '</' . $record['name'] . '>' : '';
                $processor = new WP_HTML_Tag_Processor($record['raw'] . $closing);
                if (!$processor->next_tag()) { continue; }
                $processor->set_attribute('data-ultracache-handle', $handle);
                $processor->set_attribute('data-ultracache-asset-deps', wp_json_encode($dependencies));
                $tag = $processor->get_updated_html();
                if ('' !== $closing) { $tag = substr($tag, 0, -strlen($closing)); }
                $changes[$record['offset']] = array(strlen($record['raw']), $tag);
            }
            krsort($changes, SORT_NUMERIC);
            foreach ($changes as $offset => list($length, $tag)) { $html = substr_replace($html, $tag, $offset, $length); }
            return $html;
        }

        /** Surviving printed resources keep their actual declared WP dependencies. */
        private function get_asset_cleanup_required_resources(array $records, array $fragments, array $settings)
        {
            $result = array('handles' => array('script' => array(), 'link' => array()), 'urls' => array());
            $excluded = $this->get_asset_cleanup_exclude_fragments($settings);
            $resources = array(); $candidates = array('script' => array(), 'link' => array()); $declared = array('script' => array(), 'link' => array());
            foreach ($records as $record) {
                $identity = $this->get_asset_cleanup_resource_identity($record);
                if (!$identity) { continue; }
                list($kind, $handle, $url) = $identity; $resources[] = $identity;
                $attrs = $this->extract_html_tag_attributes($record['raw']);
                $dependencies = json_decode((string) ($attrs['data-ultracache-asset-deps'] ?? ''), true);
                if (is_array($dependencies)) {
                    foreach ($dependencies as $dependency) { if (is_string($dependency) && '' !== $dependency) { $declared[$kind][$handle][$dependency] = true; } }
                }
                if ('' !== $url && '' !== $handle && $this->asset_matches_fragment_list($handle, $url, $fragments)) { $candidates[$kind][$handle] = true; }
            }
            foreach ($resources as list($kind, $handle, $url)) {
                $candidate = isset($candidates[$kind][$handle]) || ('' !== $url && $this->asset_matches_fragment_list($handle, $url, $fragments));
                if (!$candidate || $this->asset_matches_fragment_list($handle, $url, $excluded)) {
                    if ('' !== $url) { $result['urls'][$url] = true; }
                    if ('' !== $handle) { $result['handles'][$kind][$handle] = true; }
                }
            }
            global $wp_scripts, $wp_styles;
            foreach (array('script' => $wp_scripts, 'link' => $wp_styles) as $kind => $registry) {
                $pending = array_keys($result['handles'][$kind]);
                while ($pending) {
                    $handle = array_pop($pending);
                    $dependencies = array_merge(array_keys($declared[$kind][$handle] ?? array()), (array) ($registry->registered[$handle]->deps ?? array()));
                    foreach ($dependencies as $dependency) {
                        $dependency = (string) $dependency;
                        if (isset($result['handles'][$kind][$dependency])) { continue; }
                        $result['handles'][$kind][$dependency] = true; $pending[] = $dependency;
                    }
                }
            }
            foreach ($resources as list($kind, $handle, $url)) {
                if ('' !== $url && isset($result['handles'][$kind][$handle])) { $result['urls'][$url] = true; }
            }
            return $result;
        }

        /** Read component identity from real rendered elements, not asset/text payloads. */
        private function html_has_rendered_element_identity_marker($html, array $markers)
        {
            foreach (ultracache_scan_raw_html_tags((string) $html) as $record) {
                if (!empty($record['closing']) || in_array($record['name'], array('script', 'style', 'link', 'meta', 'base', 'head', 'title', 'template', 'noscript', 'textarea'), true)) { continue; }
                $processor = new WP_HTML_Tag_Processor($record['raw']);
                if (!$processor->next_tag()) { continue; }
                $identity = $record['name'] . ' ' . (string) $processor->get_attribute('class') . ' ' . (string) $processor->get_attribute('id');
                foreach ((array) $processor->get_attribute_names_with_prefix('data-') as $attribute) { $identity .= ' ' . $attribute; }
                $css_class = $processor->get_attribute('data-css-class');
                if (is_string($css_class)) { $identity .= ' data-css-class="' . $css_class . '"'; }
                foreach ($markers as $marker) {
                    if (false !== stripos($identity, $marker)) { return true; }
                }
            }
            return false;
        }

        private function html_has_single_product_context($html)
        {
            return $this->html_has_rendered_element_identity_marker($html, array('single-product', 'product_title', 'woocommerce-product-gallery', 'summary entry-summary'));
        }

        private function html_has_product_filter_context($html)
        {
            return $this->html_has_rendered_element_identity_marker($html, array('woocommerce-products-filter', 'woof_', 'woof_container', 'wpf-', 'berocket', 'data-css-class="woof"', 'ion.rangeSlider'));
        }

        private function html_has_woocommerce_block_context($html)
        {
            if ($this->html_has_rendered_element_identity_marker($html, array('wp-block-woocommerce', 'wc-block-'))) { return true; }

            // WooCommerce's active block-notice renderer can insert its first
            // banner into this real container after an Ajax coupon/cart action.
            // Classic notices do not use Blocks CSS; page roles alone do not
            // establish any dependency on it.
            if (!function_exists('WC') || !$this->html_has_rendered_element_identity_marker($html, array('woocommerce-notices-wrapper'))) { return false; }
            return (function_exists('wp_is_block_theme') && wp_is_block_theme())
                || (bool) apply_filters('woocommerce_use_block_notices_in_classic_theme', false);
        }

        /**
         * Configure WordPress Core speculative loading from the UltraCache setting.
         *
         * WordPress 6.8+ owns the actual speculation rules output.
         * Use Core filters to control delivery while preserving Core's rule
         * matching and script output.
         *
         * @param array<string, string>|null $config Core speculative loading configuration.
         * @return array<string, string>|null
         */
        public function filter_speculation_rules_configuration($config)
        {
            $settings = $this->get_settings();
            if (!$this->should_enable_speculation_rules_prefetch_for_request($settings)) {
                return null;
            }

            // The selected switch owns enablement; Core's default null (for
            // example with plain permalinks) is not another approval step.
            $config = is_array($config) ? $config : array();
            $config['mode'] = 'prefetch';
            $config['eagerness'] = 'moderate';

            return $config;
        }

        /**
         * Add UltraCache's visible path exclusions to Core speculative loading.
         *
         * @param string[] $href_exclude_paths Existing additional exclude paths.
         * @param string   $mode               Speculative loading mode.
         * @return string[]
         */
        public function filter_speculation_rules_href_exclude_paths($href_exclude_paths, $mode = 'prefetch')
        {
            $settings = $this->get_settings();
            if (!$this->should_enable_speculation_rules_prefetch_for_request($settings)) {
                return is_array($href_exclude_paths) ? $href_exclude_paths : array();
            }

            $paths = is_array($href_exclude_paths) ? $href_exclude_paths : array();
            foreach ($this->get_speculation_rules_prefetch_exclude_paths($settings) as $path) {
                $paths[] = $path;
            }

            $paths = array_filter(array_map('strval', $paths));

            return array_values(array_unique($paths));
        }

        /**
         * Determine whether Core speculative loading is enabled for this request.
         *
         * @param array<string, mixed> $settings Runtime settings.
         * @return bool
         */
        private function should_enable_speculation_rules_prefetch_for_request(array $settings = array())
        {
            if (empty($settings['speculation_rules_enabled'])) {
                return false;
            }

            if (is_admin() || is_user_logged_in() || is_preview() || is_feed() || is_trackback() || is_robots()) {
                return false;
            }

            if ('' !== sanitize_text_field(ultracache_query_value('preview')) || '' !== sanitize_text_field(ultracache_query_value('customize_changeset_uuid')) || '' !== sanitize_text_field(ultracache_query_value('customize_autosaved'))) {
                return false;
            }

            if (function_exists('is_search') && is_search()) {
                return false;
            }

            if (function_exists('is_cart') && is_cart()) {
                return false;
            }

            if (function_exists('is_checkout') && is_checkout()) {
                return false;
            }

            if (function_exists('is_account_page') && is_account_page()) {
                return false;
            }

            return true;
        }

        /**
         * Build additional path exclusions for WordPress Core speculative loading.
         *
         * @param array<string, mixed> $settings Runtime settings.
         * @return string[]
         */
        private function get_speculation_rules_prefetch_exclude_paths(array $settings = array())
        {
            $paths = array(
                '/*\\?(.+)',
                '/wc-api/*',
                '/logout*',
            );

            if (function_exists('ultracache_get_woocommerce_dynamic_paths')) {
                foreach (ultracache_get_woocommerce_dynamic_paths() as $dynamic_path) {
                    foreach ($this->convert_path_to_speculation_href_patterns($dynamic_path) as $pattern) {
                        $paths[] = $pattern;
                    }
                }
            }

            $excluded_paths = array();
            if (!empty($settings['excluded_paths']) && is_array($settings['excluded_paths'])) {
                $excluded_paths = $settings['excluded_paths'];
            }

            foreach ($excluded_paths as $path) {
                foreach ($this->convert_path_to_speculation_href_patterns($path) as $pattern) {
                    $paths[] = $pattern;
                }
            }

            return array_values(array_unique($paths));
        }

        /** Keep the same directory boundary as the actual cache-path matcher. */
        private function convert_path_to_speculation_href_patterns($path)
        {
            $path = trim((string) $path);
            if ('' === $path) { return array(); }
            $path = preg_replace('#https?://[^/]+#i', '', $path);
            if (!is_string($path) || '' === $path) { return array(); }
            if ('/' !== $path[0]) { $path = '/' . $path; }
            if ('/' === $path || '/*' === $path) { return array($path); }
            // Cache matching normalizes its trailing slash and treats the
            // directory itself plus descendants as the selected path family.
            if ('*' === substr($path, -1)) { $path = substr($path, 0, -1); }
            $path = rtrim($path, '/');
            return array($path, $path . '/*');
        }

        private function should_use_safe_frontend_optimization_mode($html)
        {
            if (!is_string($html) || '' === $html) {
                return false;
            }

            if ($this->has_fragile_revslider_shell($html) || $this->html_has_slider_safe_mode_marker($html)) {
                return true;
            }

            $html_lc = strtolower($html);
            $empty_custom_elements = 0;
            if (preg_match_all('/<([a-z][a-z0-9]*-[a-z0-9-]*)\b[^>]*>\s*<\/\1>/i', $html, $matches)) {
                $empty_custom_elements = is_array($matches[0]) ? count($matches[0]) : 0;
            }

            $has_client_bootstrap = false;
            foreach (array(
                'data-reactroot',
                '__next',
                'astro-island',
                'ng-version',
                'window.__nuxt',
                'window.__remixcontext',
                'customElements.define',
            ) as $marker) {
                if (false !== strpos($html_lc, strtolower($marker))) {
                    $has_client_bootstrap = true;
                    break;
                }
            }

            if ($empty_custom_elements >= 8 && $has_client_bootstrap) {
                return true;
            }

            return false;
        }




private function html_tag_processor_available()
        {
            return class_exists('WP_HTML_Tag_Processor');
        }

        private function get_html_tag_attribute_with_processor($html, $attribute)
        {
            if (!$this->html_tag_processor_available()) {
                return null;
            }

            try {
                $html = (string) $html;
                if ($this->html_attribute_reader_source !== $html) {
                    // Raw-text opening tags are also passed without their body.
                    // Complete that fragment only for the reader, so WordPress
                    // can report exact attribute ownership instead of falling
                    // through to the regex reader.
                    $markup = $html;
                    if (preg_match('~^\s*<(script|style|textarea|title|xmp|iframe|noembed|noframes)\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>\s*$~iD', $html, $raw_text)) {
                        $markup .= '</' . $raw_text[1] . '>';
                    }
                    $processor = new WP_HTML_Tag_Processor($markup);
                    $this->html_attribute_reader = $processor->next_tag() ? $processor : false;
                    $this->html_attribute_reader_source = $html;
                }
                $processor = $this->html_attribute_reader;
                if (false === $processor) {
                    return null;
                }

                $value = $processor->get_attribute((string) $attribute);
                if (null === $value) {
                    // A parsed tag's missing attribute is authoritative. Regex
                    // fallback can mistake data-src for src or read script text.
                    return '';
                }

                if (true === $value) {
                    return (string) $attribute;
                }

                if (false === $value) {
                    return '';
                }

                return html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
            } catch (\Throwable $e) {
                return null;
            }
        }

        private function set_html_tag_attribute_with_processor($html, $attribute, $value)
        {
            if (!$this->html_tag_processor_available()) {
                return null;
            }

            try {
                $processor = new WP_HTML_Tag_Processor((string) $html);
                if (!$processor->next_tag()) {
                    return null;
                }

                $processor->set_attribute((string) $attribute, (string) $value);
                $updated = $processor->get_updated_html();
                return is_string($updated) && '' !== $updated ? $updated : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        private function remove_html_tag_attribute_with_processor($html, $attribute)
        {
            if (!$this->html_tag_processor_available()) {
                return null;
            }

            try {
                $processor = new WP_HTML_Tag_Processor((string) $html);
                if (!$processor->next_tag()) {
                    return null;
                }

                $processor->remove_attribute((string) $attribute);
                $updated = $processor->get_updated_html();
                return is_string($updated) && '' !== $updated ? $updated : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        private function remove_html_tag_attribute($html, $attribute)
        {
            $attribute = trim((string) $attribute);
            if ('' === $attribute) {
                return (string) $html;
            }

            $processed = $this->remove_html_tag_attribute_with_processor($html, $attribute);
            return is_string($processed) ? $processed : (string) $html;
        }

        private function set_or_add_html_tag_attribute($html, $attribute, $value)
        {
            $attribute = trim((string) $attribute);
            if ('' === $attribute) {
                return (string) $html;
            }

            $processed = $this->set_html_tag_attribute_with_processor($html, $attribute, $value);
            return is_string($processed) ? $processed : (string) $html;
        }

        private function html_link_href_exists($html, $href)
        {
            $href = html_entity_decode((string) $href, ENT_QUOTES, 'UTF-8');
            if ('' === $href || !is_string($html) || '' === $html || false === stripos($html, '<link')) {
                return false;
            }

            if ($this->html_tag_processor_available()) {
                try {
                    $processor = new WP_HTML_Tag_Processor($html);
                    $target = $this->normalize_public_resource_url($href);
                    while ($processor->next_tag('LINK')) {
                        $current = $processor->get_attribute('href');
                        if (!is_string($current) || '' === $current) {
                            continue;
                        }

                        $decoded_current = html_entity_decode($current, ENT_QUOTES, 'UTF-8');
                        if ($current === $href || $decoded_current === $href) {
                            return true;
                        }

                        if ('' !== $target && $this->normalize_public_resource_url($decoded_current) === $target) {
                            return true;
                        }
                    }
                } catch (\Throwable $e) {
                    // Fall through to the conservative string checks below.
                }
            }

            $escaped = esc_attr($href);
            return false !== strpos($html, 'href="' . $escaped . '"')
                || false !== strpos($html, "href='" . $escaped . "'")
                || false !== strpos($html, 'href="' . $href . '"')
                || false !== strpos($html, "href='" . $href . "'");
        }

        private function insert_html_before_closing_head($html, $markup)
        {
            return $this->insert_html_before_closing_tag($html, $markup, array('head'));
        }

        private function insert_html_before_closing_tag($html, $markup, array $tag_names)
        {
            if (!is_string($html) || '' === $html) {
                return $html;
            }

            $markup = (string) $markup;
            if ('' === trim($markup)) {
                return $html;
            }

            foreach (ultracache_scan_raw_html_tags($html, $tag_names) as $tag) {
                if ($tag['closing']) {
                    $head_close = $tag['offset'];
                    return substr($html, 0, $head_close) . rtrim($markup) . "\n" . substr($html, $head_close);
                }
            }

            return $html;
        }

        private function normalize_public_resource_url($url)
        {
            // CSS relocation must retain the source origin used by the browser.
            // Replacing its explicit scheme with Home's changes font CORS rules.
            return function_exists('ultracache_normalize_public_url') ? ultracache_normalize_public_url($url, array('preserve_scheme' => true)) : trim(html_entity_decode((string) $url, ENT_QUOTES, 'UTF-8'));
        }

        private function normalize_protocol_relative_urls_in_html($html)
        {
            $scheme = wp_parse_url(home_url('/'), PHP_URL_SCHEME);
            if (!$scheme) {
                $scheme = is_ssl() ? 'https' : 'http';
            }

            $processed = $this->normalize_protocol_relative_tag_attributes_with_processor($html, $scheme);
            if (is_string($processed)) {
                $html = $processed;
            }

            $html = (string) preg_replace_callback(
                "/(\b(?:src|href|poster|data-src|data-lazy-src|data-bg|data-background|data-bg-image|data-background-image)=)([\"'])(?:\/\/)/i",
                function ($matches) use ($scheme) {
                    return $matches[1] . $matches[2] . $scheme . '://';
                },
                (string) $html
            );

            $html = (string) preg_replace_callback(
                "/url\((\s*[\"']?)\/\//i",
                function ($matches) use ($scheme) {
                    return 'url(' . $matches[1] . $scheme . '://';
                },
                $html
            );

            $html = (string) preg_replace_callback(
                "/(\bsrcset=)([\"'])([^\"']+)\\2/i",
                function ($matches) use ($scheme) {
                    $rewritten = ultracache_rewrite_srcset_urls(
                        (string) $matches[3],
                        static function ($url) use ($scheme) {
                            return 0 === strpos((string) $url, '//')
                                ? (string) $scheme . ':' . (string) $url
                                : false;
                        }
                    );
                    return $matches[1] . $matches[2] . $rewritten . $matches[2];
                },
                $html
            );

            $html = (string) preg_replace_callback(
                "/([\"'])\/\/([^\"'\s<>]+)\1/",
                function ($matches) use ($scheme) {
                    return $matches[1] . $scheme . '://' . $matches[2] . $matches[1];
                },
                $html
            );

            return $html;
        }

        private function normalize_protocol_relative_tag_attributes_with_processor($html, $scheme)
        {
            if (!$this->html_tag_processor_available() || !is_string($html) || '' === $html || false === strpos($html, '//')) {
                return null;
            }

            try {
                $processor = new WP_HTML_Tag_Processor($html);
                $changed = false;
                $url_attributes = array('src', 'href', 'poster', 'data-src', 'data-lazy-src', 'data-bg', 'data-background', 'data-bg-image', 'data-background-image');

                while ($processor->next_tag()) {
                    foreach ($url_attributes as $attribute) {
                        $value = $processor->get_attribute($attribute);
                        if (!is_string($value) || '' === $value || 0 !== strpos($value, '//')) {
                            continue;
                        }

                        $processor->set_attribute($attribute, (string) $scheme . ':' . $value);
                        $changed = true;
                    }

                    $srcset = $processor->get_attribute('srcset');
                    if (is_string($srcset) && false !== strpos($srcset, '//')) {
                        $rewritten_srcset = ultracache_rewrite_srcset_urls(
                            $srcset,
                            static function ($url) use ($scheme) {
                                return 0 === strpos((string) $url, '//')
                                    ? (string) $scheme . ':' . (string) $url
                                    : false;
                            }
                        );
                        if ($rewritten_srcset !== $srcset) {
                            $processor->set_attribute('srcset', $rewritten_srcset);
                            $changed = true;
                        }
                    }

                    $style = $processor->get_attribute('style');
                    if (is_string($style) && false !== strpos($style, 'url(//')) {
                        $updated_style = (string) preg_replace('/url\((\s*[\"\']?)\/\//i', 'url($1' . $scheme . '://', $style);
                        if ($updated_style !== $style) {
                            $processor->set_attribute('style', $updated_style);
                            $changed = true;
                        }
                    }
                }

                if (!$changed) {
                    return null;
                }

                $updated_html = $processor->get_updated_html();
                return is_string($updated_html) && '' !== $updated_html ? $updated_html : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        private function resolve_local_path_from_public_url($url)
        {
            $generated = $this->resolve_generated_stylesheet_path($url);
            if ('' !== $generated) { return $generated; }
            return function_exists('ultracache_local_path_from_public_url') ? ultracache_local_path_from_public_url($url) : '';
        }

        private function absolutize_public_resource_url($url, $base_url = '')
        {
            $url = trim((string) $url, " \t\n\r\0\x0B\"'");
            if ('' === $url || 0 === strpos($url, 'data:') || 0 === strpos($url, 'about:') || '#' === $url[0]) {
                return $url;
            }

            if (0 === strpos($url, '//')) {
                return $this->normalize_public_resource_url($url);
            }

            if (preg_match('#^[a-z][a-z0-9+\-.]*:#i', $url)) {
                return $url;
            }

            $base = '' !== $base_url ? $this->normalize_public_resource_url($base_url) : home_url('/');
            $base_parts = wp_parse_url($base);
            if (empty($base_parts['host'])) {
                return $url;
            }

            $scheme = !empty($base_parts['scheme']) ? $base_parts['scheme'] : (is_ssl() ? 'https' : 'http');
            $host = $base_parts['host'];
            $port = isset($base_parts['port']) ? ':' . $base_parts['port'] : '';

            if ('/' === $url[0]) {
                return $scheme . '://' . $host . $port . $url;
            }

            $base_path = !empty($base_parts['path']) ? $base_parts['path'] : '/';
            $dir = preg_replace('#/[^/]*$#', '/', $base_path);
            $path = $dir . $url;

            $fragment = '';
            if (false !== strpos($path, '#')) {
                list($path, $fragment) = explode('#', $path, 2);
                $fragment = '#' . $fragment;
            }

            $query = '';
            if (false !== strpos($path, '?')) {
                list($path, $query) = explode('?', $path, 2);
                $query = '?' . $query;
            }

            $segments = array();
            foreach (explode('/', $path) as $segment) {
                if ('' === $segment || '.' === $segment) {
                    continue;
                }
                if ('..' === $segment) {
                    array_pop($segments);
                    continue;
                }
                $segments[] = $segment;
            }

            return $scheme . '://' . $host . $port . '/' . implode('/', $segments) . $query . $fragment;
        }

        private function strip_probable_frontend_authoring_assets($html)
        {
            if (false === stripos($html, '<script') && false === stripos($html, '<link')) {
                return $html;
            }

            $processed = $this->strip_probable_frontend_authoring_assets_with_processor($html);
            if (is_string($processed)) {
                return $processed;
            }

            foreach (array(
                '/<script\b[^>]*\bsrc=(\"|\')(.*?)\1[^>]*>\s*<\/script>/is',
                '/<link\b[^>]*\bhref=(\"|\')(.*?)\1[^>]*>/is',
            ) as $pattern) {
                $html = (string) preg_replace_callback(
                    $pattern,
                    function ($matches) {
                        $tag = (string) $matches[0];
                        $url = $this->extract_attribute_from_html_tag($tag, false !== stripos($tag, '<script') ? 'src' : 'href');
                        if ($this->should_strip_probable_frontend_authoring_asset($url, $tag)) {
                            return '';
                        }
                        return $tag;
                    },
                    $html
                );
            }

            return $html;
        }

        private function strip_probable_frontend_authoring_assets_with_processor($html)
        {
            if (!$this->html_tag_processor_available() || !is_string($html) || '' === $html || (false === stripos($html, '<script') && false === stripos($html, '<link'))) {
                return null;
            }

            require_once dirname(__DIR__) . '/core/class-html-current-tag-processor.php';
            try {
                $processor = new Ultra_Cache_HTML_Current_Tag_Processor($html);
                $changed = false;
                $tokens = array();
                $index = 0;

                while ($processor->next_tag()) {
                    $tag_name = strtoupper((string) $processor->get_tag());
                    if ('SCRIPT' !== $tag_name && 'LINK' !== $tag_name) {
                        continue;
                    }

                    $url = ('SCRIPT' === $tag_name) ? $processor->get_attribute('src') : $processor->get_attribute('href');
                    if (!is_string($url) || '' === $url) {
                        continue;
                    }

                    $tag_markup = $processor->current_tag_markup();
                    if (!$this->should_strip_probable_frontend_authoring_asset($url, $tag_markup)) {
                        continue;
                    }

                    $token = 'ultracache-strip-authoring-' . md5($tag_name . '|' . $url . '|' . (++$index));
                    $processor->set_attribute('data-ultracache-strip-authoring-token', $token);
                    $tokens[$token] = strtolower($tag_name);
                    $changed = true;
                }

                if (!$changed) {
                    return null;
                }

                $updated_html = $processor->get_updated_html();
                if (!is_string($updated_html) || '' === $updated_html) {
                    return null;
                }

                foreach ($tokens as $token => $tag_name) {
                    if ('script' === $tag_name) {
                        $pattern = '/<script\b(?=[^>]*\bdata-ultracache-strip-authoring-token=(\"|\')' . preg_quote($token, '/') . '\1)[^>]*>\s*<\/script>/is';
                    } else {
                        $pattern = '/<link\b(?=[^>]*\bdata-ultracache-strip-authoring-token=(\"|\')' . preg_quote($token, '/') . '\1)[^>]*>/i';
                    }
                    $updated_html = preg_replace($pattern, '', $updated_html, 1);
                }

                if (!is_string($updated_html) || false !== stripos($updated_html, 'data-ultracache-strip-authoring-token=')) {
                    return null;
                }

                return $updated_html;
            } catch (\Throwable $e) {
                return null;
            }
        }

        private function should_strip_probable_frontend_authoring_asset($url, $tag_html)
        {
            $url = strtolower($this->normalize_public_resource_url($url));
            $tag_html = strtolower((string) $tag_html);
            if ('' === $url) {
                return false;
            }

            $location_haystack = $url . ' ' . $tag_html;
            $is_plugin_or_theme = false;
            if (function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($location_haystack, ultracache_plugins_public_path())) {
                $is_plugin_or_theme = true;
            }
            if (!$is_plugin_or_theme && function_exists('ultracache_public_path_contains_any') && ultracache_public_path_contains_any($location_haystack, ultracache_themes_public_paths())) {
                $is_plugin_or_theme = true;
            }
            if (!$is_plugin_or_theme) {
                return false;
            }

            $authoring_patterns = array('/admin/', '/shortcode_generator/');
            $wordpress_admin_path = function_exists('ultracache_wordpress_admin_public_path') ? ultracache_wordpress_admin_public_path() : '';
            if ('' !== $wordpress_admin_path) {
                $authoring_patterns[] = $wordpress_admin_path;
            }

            foreach ($authoring_patterns as $pattern) {
                if (false !== strpos($url, $pattern)) {
                    return true;
                }
            }

            if ((false !== strpos($location_haystack, 'preview') || false !== strpos($location_haystack, 'backend'))
                && $is_plugin_or_theme) {
                return true;
            }

            return false;
        }
}
