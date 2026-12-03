<?php
/**
 * Font CSS and rendered HTML transformation helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Font_CSS_Trait
{

    private function canonicalize_google_fonts_stylesheet_url($url)
    {
        $url = $this->decode_google_fonts_html_url((string) $url);
        if ('' === $url) {
            return '';
        }

        if (0 === strpos($url, '//')) {
            $url = 'https:' . $url;
        }

        if (!$this->is_google_fonts_stylesheet_url($url)) {
            return $url;
        }

        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        if ('' === $scheme) {
            $url = 'https://' . ltrim($url, '/');
        } elseif ('http' === $scheme) {
            $url = set_url_scheme($url, 'https');
        }

        $fragment_pos = strpos($url, '#');
        if (false !== $fragment_pos) {
            $url = substr($url, 0, $fragment_pos);
        }

        return $url;
    }


    private function append_google_fonts_display_swap($url)
    {
        $url = $this->canonicalize_google_fonts_stylesheet_url($url);
        if ('' === $url || !$this->is_google_fonts_stylesheet_url($url)) {
            return $url;
        }

        // Google CSS2 repeats family= for multiple requested fonts. Parsing the
        // whole query into a PHP map silently drops every family but the last.
        // Change only display values and preserve every other authored query byte.
        $query_start = strpos($url, '?');
        if (false === $query_start) {
            return $url . '?display=swap';
        }
        $query = substr($url, $query_start + 1);
        $parts = explode('&', $query);
        $found = false;
        foreach ($parts as $index => $part) {
            $equals = strpos($part, '=');
            $key = false === $equals ? $part : substr($part, 0, $equals);
            if ('display' !== urldecode($key)) { continue; }
            $parts[$index] = $key . '=swap';
            $found = true;
        }
        if (!$found) {
            return $url . ('' === $query ? '' : '&') . 'display=swap';
        }
        return substr($url, 0, $query_start + 1) . implode('&', $parts);
    }


    private function apply_final_google_fonts_rewrite_before_cache_store($html)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $has_google_fonts_stylesheet = false !== stripos($html, 'fonts.googleapis.com');
        $has_google_fonts_hint = false !== stripos($html, 'fonts.gstatic.com');
        if (!$has_google_fonts_stylesheet && !$has_google_fonts_hint) {
            return $html;
        }

        $settings = $this->get_settings();
        if (!empty($settings['google_fonts_local_optimization'])) {
            if ($has_google_fonts_stylesheet) {
                return $this->rewrite_google_fonts_links_to_local_in_html($html);
            }

            return $this->remove_google_fonts_remote_resource_hints($html);
        }

        if ($has_google_fonts_stylesheet && !empty($settings['google_fonts_swap'])) {
            return $this->rewrite_google_fonts_display_swap_in_html($html);
        }

        return $html;
    }


    private function apply_final_font_display_rewrite_before_cache_store($html, $relocate_runtime = true)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $policy = $this->get_font_optimization_policy();
        if (!empty($policy['font_display_css']) || !empty($policy['delay_icon_fonts']) || !empty($policy['google_fonts_local'])) {
            $html = $this->prepare_font_display_native_source_bootstrap($html, $relocate_runtime);
        }
        if (empty($policy['font_display_css'])) { return $html; }
        if (false === stripos($html, '<link') || false === stripos($html, '.css')) { return $html; }
        return $this->normalize_linked_local_stylesheet_font_display_in_html($html);
    }

    private function should_force_template_buffer_for_google_fonts_cleanup()
    {
        if (is_admin() || wp_doing_ajax() || wp_is_json_request()) {
            return false;
        }

        $settings = $this->get_settings();
        $policy = $this->get_font_optimization_policy(is_array($settings) ? $settings : array());
        return !empty($settings['google_fonts_local_optimization']) || !empty($settings['google_fonts_swap']) || !empty($policy['local_font_css_rewrite']);
    }

    public function apply_live_google_fonts_output_cleanup($html)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $html = $this->apply_final_google_fonts_rewrite_before_cache_store($html);
        $policy = $this->get_font_optimization_policy();
        if (!empty($policy['font_display_css'])) {
            $html = $this->normalize_inline_style_font_display_in_html($html);
        }
        if (!empty($policy['font_css_links'])) {
            $html = $this->optimize_self_hosted_font_css_links($html);
        }
        return $this->apply_final_font_display_rewrite_before_cache_store($html);
    }



    private function rewrite_google_fonts_display_swap_in_html($html)
    {
        if (false === stripos((string) $html, 'fonts.googleapis.com')) {
            return $html;
        }

        $processed = $this->rewrite_google_fonts_link_hrefs_with_processor($html, false);
        return is_string($processed) ? $processed : $html;
    }


    private function rewrite_google_fonts_links_to_local_in_html($html)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        if (false === stripos($html, 'fonts.googleapis.com')) {
            return false !== stripos($html, 'fonts.gstatic.com') ? $this->remove_google_fonts_remote_resource_hints($html) : $html;
        }

        $processed = $this->rewrite_google_fonts_link_hrefs_with_processor($html, true);
        if (!is_string($processed)) {
            $processed = $html;
        }

        // A failed localization keeps the remote stylesheet and its connection hints.
        return $this->remove_google_fonts_remote_resource_hints($processed);
    }


    private function remove_google_fonts_remote_resource_hints($html)
    {
        $html = (string) $html;
        if ('' === $html || (false === stripos($html, 'fonts.googleapis.com') && false === stripos($html, 'fonts.gstatic.com'))) {
            return $html;
        }

        foreach ($this->collect_stylesheet_link_attributes_from_html($html) as $link) {
            if ($this->is_google_fonts_stylesheet_url($link['href'])) { return $html; }
        }
        if (!empty($this->extract_google_fonts_stylesheet_urls_from_html($html))) { return $html; }

        return $this->remove_google_fonts_remote_resource_hints_with_processor($html);
    }


    private function remove_google_fonts_remote_resource_hints_with_processor($html)
    {
        if (!$this->html_tag_processor_available()) {
            return $html;
        }

        try {
            $processor = new WP_HTML_Tag_Processor((string) $html);
            $changed = false;

            while ($processor->next_tag('LINK')) {
                $href = $processor->get_attribute('href');
                if (null === $href || false === $href) {
                    continue;
                }

                $href = $this->decode_google_fonts_html_url((string) $href);
                $host = rtrim(strtolower((string) wp_parse_url(0 === strpos($href, '//') ? 'https:' . $href : $href, PHP_URL_HOST)), '.');
                if (!in_array($host, array('fonts.googleapis.com', 'fonts.gstatic.com'), true)) {
                    continue;
                }

                $rel = strtolower(trim((string) $processor->get_attribute('rel')));
                if (!in_array($rel, array('dns-prefetch', 'preconnect'), true)) {
                    continue;
                }

                /*
                 * WP_HTML_Tag_Processor does not remove full nodes. Neutralize the
                 * remote font resource hint by removing the attributes that make the
                 * browser initiate the connection.
                 */
                $processor->remove_attribute('rel');
                $processor->remove_attribute('href');
                $processor->remove_attribute('crossorigin');
                $processor->set_attribute('data-ultracache-google-fonts-hint-removed', '1');
                $changed = true;
            }

            if (!$changed) {
                return $html;
            }

            $updated_html = $processor->get_updated_html();
            return is_string($updated_html) && '' !== $updated_html ? $updated_html : $html;
        } catch (\Throwable $e) {
            return $html;
        }
    }


    private function rewrite_google_fonts_link_hrefs_with_processor($html, $localize = false)
    {
        if (!$this->html_tag_processor_available()) {
            return null;
        }

        try {
            $processor = new WP_HTML_Tag_Processor((string) $html);
            $changed = false;

            while ($processor->next_tag()) {
                if ('LINK' !== strtoupper((string) $processor->get_tag())) {
                    continue;
                }

                $source_attribute = 'href';
                $href = $processor->get_attribute($source_attribute);
                if (null === $href || false === $href) {
                    // Consent retains the source in inert metadata. Prepare that
                    // URL without activating the stylesheet or changing its owner.
                    foreach (array('data-href', 'data-src') as $attribute) {
                        $source = $processor->get_attribute($attribute);
                        if (is_string($source) && $this->is_google_fonts_stylesheet_url($source)) {
                            $source_attribute = $attribute;
                            $href = $source;
                            break;
                        }
                    }
                    if (null === $href || false === $href) { continue; }
                }

                $href = $this->decode_google_fonts_html_url((string) $href);
                if (!$this->is_google_fonts_stylesheet_url($href)) {
                    continue;
                }

                $rel = strtolower((string) $processor->get_attribute('rel'));
                $as = strtolower((string) $processor->get_attribute('as'));
                if (false !== strpos($rel, 'preconnect') || false !== strpos($rel, 'dns-prefetch')) {
                    continue;
                }
                if ('' !== $rel && false === strpos($rel, 'stylesheet') && !('preload' === $rel && 'style' === $as)) {
                    continue;
                }

                // Local selection must prepare the validated source before
                // native parsing, not contact Google and replace it afterward.
                // Display-only sources retain their native/runtime preparation.
                if ((!empty($localize) || !empty($this->get_settings()['google_fonts_swap'])) && $this->google_stylesheet_has_integrity($processor)) {
                    if (!empty($localize) && preg_match('/(?:^|[\t\n\f\r ])stylesheet(?:$|[\t\n\f\r ])/i', $rel)) {
                        $prepared = $this->prepare_static_local_google_integrity_link($processor, $href);
                        if (is_wp_error($prepared)) {
                            $this->record_static_google_integrity_source_error($href, $prepared);
                        } elseif (is_array($prepared)) {
                            $processor->set_attribute($source_attribute, $prepared['href']);
                            $processor->set_attribute('integrity', $prepared['integrity']);
                            $changed = true;
                        }
                    }
                    continue;
                }
                $updated_href = $this->append_google_fonts_display_swap($href);
                if (!empty($localize)) {
                    $localized_href = $this->get_google_fonts_url_for_current_request($updated_href, true);
                    if (is_string($localized_href) && '' !== $localized_href) {
                        $updated_href = $localized_href;
                    }
                }

                if ($updated_href !== $href) {
                    $processor->set_attribute($source_attribute, $updated_href);
                    $changed = true;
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


    private function google_stylesheet_has_integrity($processor)
    {
        $value = $processor->get_attribute('integrity');
        return is_string($value) && preg_match('/(?:^|[\t\n\f\r ])(?:sha256|sha384|sha512)-[A-Za-z0-9+\/_=-]+(?:\?[^\s]*)?(?=$|[\t\n\f\r ])/i', preg_replace('/^[\x09-\x0D\x20]+|[\x09-\x0D\x20]+$/', '', $value));
    }

    /** Localize only exact original-SRI bytes, before emitting the native LINK. */
    private function prepare_static_local_google_integrity_link($processor, $source)
    {
        try {
            $crossorigin = $processor->get_attribute('crossorigin');
            if (null === $crossorigin) {
                return new WP_Error('google_font_integrity_cors', __('The original cross-origin stylesheet requires a crossorigin attribute for native integrity validation.', 'ultracache'), array('status' => 409, 'stage' => 'missing-crossorigin'));
            }
            // Native CORS settings use anonymous for present empty/invalid
            // values. Only the exact ASCII-insensitive keyword uses credentials.
            $credentials = is_string($crossorigin) && 'use-credentials' === strtolower($crossorigin);
            $request_url = $this->get_current_request_url();
            $page = wp_parse_url('' !== $request_url ? $request_url : home_url('/'));
            if (!is_array($page) || empty($page['host']) || empty($page['scheme']) || !in_array(strtolower($page['scheme']), array('http', 'https'), true)) {
                return new WP_Error('google_font_integrity_origin', __('The rendered document origin is unavailable for original stylesheet CORS validation.', 'ultracache'), array('status' => 409));
            }
            $scheme = strtolower($page['scheme']);
            $port = isset($page['port']) && (int) $page['port'] !== ('https' === $scheme ? 443 : 80) ? ':' . (int) $page['port'] : '';
            $origin = $scheme . '://' . strtolower($page['host']) . $port;
            // Use the existing Local Google Fonts fetch policy, not an invented
            // browser identity. Only the supplied strongest hash authorizes use.
            // A navigation's Origin can be a referrer; the CSS request's Origin
            // is the actual rendered document origin above.
            $prepared = $this->prepare_google_font_display_integrity_source($source,
                (string) $processor->get_attribute('integrity'), $this->get_google_fonts_remote_user_agent(),
                ultracache_server_value('HTTP_ACCEPT_LANGUAGE'), $origin);
            if (is_wp_error($prepared)) { return $prepared; }
            if (!is_array($prepared) || ($prepared['source'] ?? null) !== $source) {
                return new WP_Error('google_font_integrity_static_result', __('The validated Google stylesheet preparation returned a different original source.', 'ultracache'), array('status' => 409));
            }
            if ('unchanged' === ($prepared['status'] ?? '')) { return null; }
            if ('ready' !== ($prepared['status'] ?? '') || empty($prepared['target'])) {
                return new WP_Error('google_font_integrity_static_result', __('The validated Google stylesheet preparation returned no generated target.', 'ultracache'), array('status' => 503));
            }
            $cors = $prepared['cors'] ?? array();
            $allowed_origin = (string) ($cors['allowOrigin'] ?? '');
            if ($credentials ? ($allowed_origin !== $origin || 'true' !== (string) ($cors['allowCredentials'] ?? ''))
                : ('*' !== $allowed_origin && $origin !== $allowed_origin)) {
                return new WP_Error('google_font_integrity_cors', __('The original Google stylesheet does not satisfy this LINK\'s cross-origin integrity requirements.', 'ultracache'), array('status' => 409, 'stage' => $credentials ? 'credentialed-crossorigin' : 'anonymous-crossorigin'));
            }
            $algorithms = array();
            $metadata = preg_replace('/^[\x09-\x0D\x20]+|[\x09-\x0D\x20]+$/', '', (string) $processor->get_attribute('integrity'));
            foreach (preg_split('/[\t\n\f\r ]+/', $metadata) as $token) {
                if (preg_match('/^(sha256|sha384|sha512)-([A-Za-z0-9+\/_=-]+)(?:\?[^\s]*)?$/iD', $token, $match)) { $algorithms[strtolower($match[1])] = true; }
            }
            $integrity = array();
            foreach ($algorithms as $algorithm => $unused) {
                $digest = $prepared['integrity']['target'][$algorithm] ?? null;
                $bytes = is_string($digest) ? base64_decode($digest, true) : false;
                if (false === $bytes || strlen($bytes) !== strlen(hash($algorithm, '', true))) {
                    return new WP_Error('google_font_integrity_static_target', __('The generated Google stylesheet has no valid target integrity hash.', 'ultracache'), array('status' => 503, 'algorithm' => $algorithm));
                }
                $integrity[] = $algorithm . '-' . $digest;
            }
            if (empty($integrity)) {
                return new WP_Error('google_font_integrity_metadata', __('Supported nonempty stylesheet integrity metadata is required.', 'ultracache'), array('status' => 400));
            }
            return array('href' => (string) $prepared['target'], 'integrity' => implode(' ', $integrity));
        } catch (\Throwable $error) {
            return new WP_Error('google_font_integrity_static_preparation', $error->getMessage(), array('status' => 503));
        }
    }

    /** Diagnostic storage is independent of native source/target delivery. */
    private function record_static_google_integrity_source_error($source, $error)
    {
        try {
            $saved = Ultra_Cache_Error_History::record('font_css', $error->get_error_code(), $error->get_error_message(),
                array('url' => $source, 'stage' => 'google-font-integrity-static-source', 'detail' => wp_json_encode($error->get_error_data())));
            if (!$saved) { error_log('UltraCache static Google font source: ' . $error->get_error_message() . ' Diagnostic storage failed: ' . Ultra_Cache_Error_History::get_record_error()); }
        } catch (\Throwable $history_error) {
            error_log('UltraCache static Google font source: ' . $error->get_error_message() . ' Diagnostic storage failed: ' . $history_error->getMessage());
        }
    }

    /** Preserve native sources; an actually running helper owns preparation. */
    private function prepare_static_google_integrity_links($html)
    {
        if (empty($this->get_settings()['google_fonts_swap'])) { return $html; }
        $changes = array();
        foreach (ultracache_scan_raw_html_tags($html, array('link')) as $tag) {
            if (!empty($tag['closing'])) { continue; }
            $p = new WP_HTML_Tag_Processor($tag['raw']);
            if (!$p->next_tag('LINK') || null !== $p->get_attribute('data-ultracache-google-sri-pause')) { continue; }
            $href = $p->get_attribute('href');
            if (!is_string($href) || !$this->is_google_fonts_stylesheet_url($href) || !$this->google_stylesheet_has_integrity($p)
                || !preg_match('/(?:^|[\t\n\f\r ])stylesheet(?:$|[\t\n\f\r ])/i', (string) $p->get_attribute('rel'))
                || $this->append_google_fonts_display_swap($href) === $href) { continue; }
            // Tag presence does not establish runtime execution (CSP, network,
            // or scripting policy may prevent it). Keep the original native
            // stylesheet usable until the running helper takes ownership.
            $p->set_attribute('data-ultracache-google-sri-pause', true);
            $changes[] = array('offset' => $tag['offset'], 'length' => strlen($tag['raw']),
                'html' => $p->get_updated_html());
        }
        foreach (array_reverse($changes) as $change) { $html = substr_replace($html, $change['html'], $change['offset'], $change['length']); }
        return $html;
    }

    private function safe_google_fonts_preg_replace_callback($pattern, callable $callback, $subject, $limit = -1)
    {
        $subject = (string) $subject;
        if ('' === $subject) {
            return $subject;
        }

        $result = @preg_replace_callback($pattern, $callback, $subject, (int) $limit);
        if (!is_string($result)) {
            $this->record_html_rewrite_safety_bailout('google-fonts-css-regex', 'preg-replace-failed');
            return $subject;
        }

        return $result;
    }



private function decode_google_fonts_html_url($url)
    {
        $url = str_replace('\\/', '/', (string) $url);
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = str_replace('&amp;', '&', $url);
        return trim($url);
    }


    private function optimize_self_hosted_font_css_links($html)
    {
        $policy = $this->get_font_optimization_policy();
        $processed = $this->optimize_self_hosted_font_css_links_with_processor($html);
        if (is_string($processed)) {
            $html = $processed;
        }
        if (!empty($policy['self_hosted_css'])) {
            $html = $this->rewrite_inline_font_face_ttf_sources_to_linked_woff2($html);
        }
        return $html;
    }


    private function normalize_linked_local_stylesheet_font_display_in_html($html)
    {
        $html = (string) $html;
        if ('' === $html || false === stripos($html, '<link') || false === stripos($html, '.css')) {
            return $html;
        }

        if (!$this->html_tag_processor_available()) {
            return $html;
        }

        try {
            $processor = new WP_HTML_Tag_Processor($html);
            $changed = false;

            while ($processor->next_tag('LINK')) {
                $rel = $processor->get_attribute('rel');
                if (!is_string($rel) || false === stripos($rel, 'stylesheet')) {
                    continue;
                }

                if (null !== $processor->get_attribute('data-ultracache-font-display-patch') || null !== $processor->get_attribute('data-ultracache-delayed-icon-fonts')) {
                    continue;
                }

                $href = $processor->get_attribute('href');
                if (!is_string($href) || '' === $href) {
                    continue;
                }

                $asset = $this->get_optimized_font_css_asset_for_current_request($href);
                if (empty($asset['css_url'])) {
                    continue;
                }

                if (!$this->replace_local_font_stylesheet_link($processor, $asset)) {
                    continue;
                }
                $processor->set_attribute('data-ultracache-css-role', 'optimized-css');
                $processor->set_attribute('data-ultracache-font-display-normalized', '1');
                $processor->set_attribute('data-ultracache-css-blocking-reason', 'font-display-normalized-preserve-layout');
                $changed = true;
            }

            if (!$changed) {
                return $html;
            }

            $updated_html = $processor->get_updated_html();
            return is_string($updated_html) && '' !== $updated_html ? $updated_html : $html;
        } catch (\Throwable $e) {
            return $html;
        }
    }


    private function optimize_self_hosted_font_css_links_with_processor($html)
    {
        if (!$this->html_tag_processor_available()) {
            return null;
        }

        try {
            $processor = new WP_HTML_Tag_Processor((string) $html);
            $policy = $this->get_font_optimization_policy();
            $changed = false;
            $delayed_assets = array();

            while ($processor->next_tag('LINK')) {
                $href = $processor->get_attribute('href');
                if (!is_string($href) || '' === $href) {
                    continue;
                }

                $rel = $processor->get_attribute('rel');
                if (!is_string($rel) || false === stripos($rel, 'stylesheet')) {
                    continue;
                }

                $is_bundle = null !== $processor->get_attribute('data-ultracache-frontpage-css') || null !== $processor->get_attribute('data-ultracache-page-css-bundle');
                $id = $processor->get_attribute('id');
                if (is_string($id) && in_array($id, array('ultracache-page-css-bundle', 'ultracache-frontpage-css'), true)) {
                    $is_bundle = true;
                }

                $normalized_href = $this->normalize_public_resource_url($href);
                if ('' !== $normalized_href) {
                    $normalized_path = strtolower((string) wp_parse_url($normalized_href, PHP_URL_PATH));
                    if (ultracache_generated_asset_reference_matches($normalized_path, array('css-bundles'))) {
                        $is_bundle = true;
                    }
                }
                if ($is_bundle) { continue; }
                $asset = $this->get_optimized_font_css_asset_for_current_request($href);
                if (empty($asset['css_url']) || !$this->replace_local_font_stylesheet_link($processor, $asset)) {
                    continue;
                }
                if (!empty($asset['fontDisplayPrepared'])) {
                    $processor->set_attribute('data-ultracache-font-display-prepared-source', (string) $asset['css_url']);
                }
                if (!empty($asset['sourceUnchanged']) && !empty($asset['activeCssIsMixed'])) {
                    // The ordered bundler can consume this original directly;
                    // an intermediate css-font-mix copy adds no font change.
                    $processor->set_attribute('data-ultracache-font-mix-source', '1');
                }
                if (!empty($policy['delay_icon_fonts']) && !empty($asset['delayedFontUrl'])) {
                    $asset['sourceMedia'] = $processor->get_attribute('media');
                    $delayed_assets[] = $asset;
                }
                $asset_role = $this->get_generated_font_css_asset_role($asset);
                if ('' !== $asset_role) {
                    $processor->set_attribute('data-ultracache-css-role', $asset_role);
                    if ('optimized-css' === $asset_role) {
                        $processor->set_attribute('data-ultracache-css-blocking-reason', 'optimized-css-layout-risk');
                    } elseif ('font-css' === $asset_role) {
                        $processor->set_attribute('data-ultracache-css-blocking-reason', 'font-css-text-metric-risk');
                    }
                }
                $changed = true;
            }

            if (!$changed) {
                return null;
            }

            $updated_html = $processor->get_updated_html();
            if (!is_string($updated_html) || '' === $updated_html) {
                return null;
            }

            if (!empty($delayed_assets)) {
                $updated_html = $this->inject_delayed_font_css_links($updated_html, $delayed_assets);
            }

            return $updated_html;
        } catch (\Throwable $e) {
            return null;
        }
    }


    /**
     * Update an existing local stylesheet's integrity along with its bytes.
     *
     * @param string|false|null $verified_target_css Exact mergeable bytes, false
     *     when native browser authorization must stay on the individual LINK,
     *     or null when no recognized integrity constraint exists.
     */
    private function replace_local_font_stylesheet_link($processor, array $asset, &$verified_target_css = null)
    {
        $verified_target_css = null;
        $integrity = $processor->get_attribute('integrity');
        $pattern = '~(^|[\x09-\x0D\x20])(sha256|sha384|sha512)-([A-Za-z0-9+/_=-]+)((?:\?[^\x09-\x0D\x20]*)?)(?=$|[\x09-\x0D\x20])~i';
        if (is_string($integrity) && preg_match_all($pattern, $integrity, $tokens, PREG_SET_ORDER)) {
            $hashes = array(); $ambiguous = false !== strpos($integrity, "\x0B");
            foreach ($tokens as $token) {
                $algorithm = strtolower($token[2]);
                $ambiguous = $ambiguous || $algorithm !== $token[2];
                $hashes[$algorithm][] = base64_decode(strtr($token[3], '-_', '+/'), true);
            }
            $source_url = html_entity_decode((string) $processor->get_attribute('href'), ENT_QUOTES | ENT_HTML5);
            $source_path = $this->resolve_local_path_from_public_url($this->normalize_public_resource_url($source_url));
            $target_path = isset($asset['file']) ? (string) $asset['file'] : $this->resolve_local_path_from_public_url((string) $asset['css_url']);
            $source_css = '' !== $source_path ? ultracache_guarded_asset_file_get_contents($source_path, 'font-css', 'font_integrity_source', true) : false;
            $target_css = $target_path === $source_path ? $source_css
                : ('' !== $target_path ? ultracache_guarded_asset_file_get_contents($target_path, 'font-css', 'font_integrity_target', true) : false);
            $failure = ''; $source_hashes = array(); $target_hashes = array(); $common_authorized = false;
            if (!is_string($source_css) || !is_string($target_css)) {
                $failure = __('Could not read the source or generated stylesheet to update its integrity.', 'ultracache');
            } else {
                foreach (array_keys($hashes) as $algorithm) {
                    $source_hashes[$algorithm] = hash($algorithm, $source_css, true);
                    $target_hashes[$algorithm] = hash($algorithm, $target_css, true);
                }
                $strongest = isset($hashes['sha512']) ? 'sha512' : (isset($hashes['sha384']) ? 'sha384' : 'sha256');
                foreach ($tokens as $token) {
                    if ($token[2] === $strongest && $token[1] !== "\x0B"
                        && base64_decode(strtr($token[3], '-_', '+/'), true) === $source_hashes[$strongest]) {
                        $common_authorized = true;
                    }
                }
                if (!$ambiguous && !in_array($source_hashes[$strongest], $hashes[$strongest], true)) {
                    $failure = __('The source stylesheet does not match its existing integrity hash.', 'ultracache');
                }
            }
            if ('' === $failure) {
                // Keep the browser's actual token recognition unchanged. Update
                // only digests that authorize the source; invalid tokens retain
                // their native rejection/ignored status, including their case/VT.
                $updated = preg_replace_callback($pattern, static function ($token) use ($source_hashes, $target_hashes, &$failure) {
                    $name = strtolower($token[2]);
                    $provided = base64_decode(strtr($token[3], '-_', '+/'), true);
                    if ($provided !== $source_hashes[$name]) {
                        if ($provided === $target_hashes[$name]) {
                            $failure = __('An integrity token accepts the generated CSS but does not authorize its source. The original stylesheet was preserved.', 'ultracache');
                        }
                        return $token[0];
                    }
                    $replacement = base64_encode($target_hashes[$name]);
                    if (false !== strpbrk($token[3], '-_')) { $replacement = strtr($replacement, '+/', '-_'); }
                    if (false === strpos($token[3], '=')) { $replacement = rtrim($replacement, '='); }
                    return $token[1] . $token[2] . '-' . $replacement . ($token[4] ?? '');
                }, $integrity);
            }
            if ('' !== $failure) {
                Ultra_Cache_Error_History::record('font_css', 'stylesheet_integrity_failed', $failure, array('url' => $source_url, 'action' => 'rewrite_stylesheet', 'stage' => 'integrity'));
                return false;
            }
            $processor->set_attribute('integrity', $updated);
            // A browser-dependent authorization must remain on its own LINK;
            // it is not permission to merge those bytes into another stylesheet.
            $verified_target_css = $ambiguous && !$common_authorized ? false : $target_css;
        }
        $original_href = $processor->get_attribute('href');
        if (null === $processor->get_attribute('data-ultracache-css-source')
            && is_string($original_href) && $original_href !== (string) $asset['css_url']) {
            $processor->set_attribute('data-ultracache-css-source', $original_href);
        }
        $processor->set_attribute('href', esc_url((string) $asset['css_url']));
        return true;
    }

    private function rewrite_inline_font_face_ttf_sources_to_linked_woff2($html)
    {
        $html = (string) $html;
        if ('' === $html || false === stripos($html, '.ttf')) {
            return $html;
        }

        $registry = $this->build_linked_woff2_font_face_registry_from_html($html);

        $changed = false;
        $updated = $html;

        if (false !== stripos($updated, '@font-face')) {
            // 2.56.195: final generic TTF cleanup. Bundle replacement can remove
            // the stylesheet links that originally exposed matching WOFF2 @font-face
            // declarations, then leave inline @font-face TTF blocks in the final HTML.
            // Rewrite any local @font-face TTF declaration using the full active
            // stylesheet/manifest WOFF2 registry, not a vendor-specific target.
            $font_face_updated = preg_replace_callback(
                '~(<style\b[^>]*>)([\s\S]*?)(</style\s*>)~i',
                function ($style_matches) use ($registry, &$changed) {
                    $style_css = isset($style_matches[2]) ? (string) $style_matches[2] : '';
                    if ('' === $style_css || false === stripos($style_css, '@font-face')) {
                        return (string) ($style_matches[0] ?? '');
                    }

                    $rewritten_css = ultracache_css_rewrite_font_face_blocks($style_css, function ($block) use ($registry, &$changed) {
                        $block = (string) $block;
                        if ('' === $block || false === stripos($block, '.ttf')) {
                            return $block;
                        }

                        $rewritten = $this->rewrite_inline_font_face_ttf_css_with_woff2_registry($block, $registry);
                        if (is_string($rewritten) && $rewritten !== $block) {
                            $changed = true;
                            return $rewritten;
                        }

                        return $block;
                    });

                    if ($rewritten_css === $style_css) {
                        return (string) ($style_matches[0] ?? '');
                    }

                    return (string) $style_matches[1] . $rewritten_css . (string) $style_matches[3];
                },
                $updated
            );

            if (is_string($font_face_updated) && '' !== $font_face_updated) {
                $updated = $font_face_updated;
            }
        }

        return $changed ? $updated : $html;
    }


    private function rewrite_inline_font_face_ttf_css_with_woff2_registry($css, array $registry)
    {
        $css = (string) $css;
        if ('' === $css || false === stripos($css, '@font-face') || false === stripos($css, '.ttf')) {
            return $css;
        }

        $changed = false;
        $updated = ultracache_css_rewrite_font_face_blocks($css, function ($block) use ($registry, &$changed) {
            $block = (string) $block;
            if ('' === $block || false === stripos($block, '.ttf')) {
                return $block;
            }

            $family_key = $this->normalize_font_face_family_key($this->extract_font_face_css_declaration($block, 'font-family'));
            if ('' === $family_key) {
                return $this->normalize_font_face_display_in_css($block);
            }

            $style_key = $this->normalize_font_face_style_key($this->extract_font_face_css_declaration($block, 'font-style'));
            $weight_range = $this->normalize_font_face_weight_range($this->extract_font_face_css_declaration($block, 'font-weight'));
            $shared = $this->reuse_linked_woff2_font_face($block, $registry[$family_key][$style_key] ?? array(), $weight_range);
            if ($shared !== $block) { $changed = true; return $shared; }
            $replacement_url = $this->find_same_path_preferred_font_url_for_font_face_ttf_block($block, false);
            if ('' === $replacement_url) {
                $replacement_url = $this->find_matching_woff2_font_face_url($registry, $family_key, $style_key, $weight_range);
            }
            if ('' === $replacement_url) {
                foreach (ultracache_font_css_split_src_items(ultracache_font_css_extract_declaration($block, 'src')) as $item) {
                    $ttf_url = $this->extract_first_ttf_url_from_css_src_item($item);
                    if ('' === $ttf_url) { continue; }
                    $replacement_url = $this->get_compressed_local_font_url($ttf_url);
                    if ('' !== $replacement_url) { break; }
                }
            }
            if ('' === $replacement_url) {
                return $this->normalize_font_face_display_in_css($block);
            }

            $slash_escaped = false !== strpos($block, '\\/');
            $replacement_url = $this->prepare_font_url_for_inline_replacement($replacement_url, $slash_escaped);
            if ('' === $replacement_url) {
                return $this->normalize_font_face_display_in_css($block);
            }

            $replacement_format = $this->get_font_format_for_font_url($replacement_url);
            $new_src = 'url(' . $replacement_url . ') format("' . $replacement_format . '")';
            $rewritten = ultracache_font_css_replace_declaration_value($block, 'src', $new_src);
            if (!is_string($rewritten) || '' === $rewritten || $rewritten === $block) {
                return $this->normalize_font_face_display_in_css($block);
            }

            $rewritten = $this->normalize_font_face_display_in_css($rewritten);
            if ($rewritten !== $block) {
                $changed = true;
            }

            return $rewritten;
        });

        return is_string($updated) && $changed ? $updated : $css;
    }

    /** Reuse each provider subset URL across weights, keeping families separate. */
    private function reuse_linked_woff2_font_face($block, array $entries, array $weight)
    {
        $stretch = strtolower(trim($this->extract_font_face_css_declaration($block, 'font-stretch'))) ?: 'normal';
        $style = strtolower(trim($this->extract_font_face_css_declaration($block, 'font-style'))) ?: 'normal';
        $range = $this->extract_font_face_css_declaration($block, 'unicode-range');
        $faces = array();
        foreach ($entries as $entry) {
            if (empty($entry['unconditional']) || $stretch !== $entry['stretch'] || $style !== $entry['style_value']
                || $weight['min'] < $entry['weight']['min'] || $weight['max'] > $entry['weight']['max']) { continue; }
            $shared_range = $this->intersect_font_unicode_ranges($range, $entry['unicode_range']);
            if (null === $shared_range) { continue; }
            $path = ultracache_local_path_from_public_url($entry['url'], array('woff2'));
            if ('' === $path || !$this->cached_google_font_file_is_valid($path, 'woff2')) { continue; }
            $url = $this->prepare_font_url_for_inline_replacement($entry['url']);
            if ('' === $url) { continue; }
            $face = ultracache_font_css_replace_declaration_value($block, 'src', 'url("' . $url . '") format("woff2")');
            if ('' !== $shared_range) {
                $face = '' === $range ? ultracache_font_css_append_declaration($face, 'unicode-range:' . $shared_range . ';')
                    : ultracache_font_css_replace_declaration_value($face, 'unicode-range', $shared_range);
            }
            // Later equivalent declarations follow the provider's source order.
            unset($faces[$shared_range]);
            $faces[$shared_range] = $this->normalize_font_face_display_in_css($face);
        }
        return $faces ? implode("\n", $faces) : $block;
    }

    /** Intersect authored subsets instead of extending one font's character range. */
    private function intersect_font_unicode_ranges($left, $right)
    {
        if ('' === trim($left)) { return $right; }
        if ('' === trim($right)) { return $left; }
        $parse = static function ($value) {
            $ranges = array();
            foreach (explode(',', $value) as $part) {
                if (!preg_match('/^\s*U\+([0-9a-f?]{1,6})(?:-([0-9a-f]{1,6}))?\s*$/i', $part, $match)) { return array(); }
                $min = hexdec(str_replace('?', '0', $match[1]));
                $max = isset($match[2]) ? hexdec($match[2]) : hexdec(str_replace('?', 'F', $match[1]));
                $ranges[] = array($min, $max);
            }
            return $ranges;
        };
        $matches = array();
        foreach ($parse($left) as $a) {
            foreach ($parse($right) as $b) {
                $min = max($a[0], $b[0]); $max = min($a[1], $b[1]);
                if ($min > $max) { continue; }
                $value = 'U+' . strtoupper(dechex($min));
                if ($max !== $min) { $value .= '-' . strtoupper(dechex($max)); }
                $matches[$value] = $value;
            }
        }
        return $matches ? implode(',', $matches) : null;
    }

    private function rewrite_font_face_ttf_sources_to_preferred_formats($css, $base_url = '', &$choices = null)
    {
        $css = (string) $css;
        if ('' === $css || false === stripos($css, '.ttf')) {
            return $css;
        }

        $base_url = '' !== (string) $base_url ? (string) $base_url : home_url('/');
        $changed = false;
        $updated = ultracache_css_rewrite_font_face_blocks($css, function ($block) use ($base_url, &$changed, &$choices) {
            $block = (string) $block;
            if ('' === $block || false === stripos($block, '.ttf')) {
                return $block;
            }

            $block_changed = false;
            $src = ultracache_font_css_extract_declaration($block, 'src');
            $rewritten = $block;
            if ('' !== trim($src)) {
                $items = function_exists('ultracache_font_css_split_src_items') ? ultracache_font_css_split_src_items($src) : array_map('trim', explode(',', $src));
                if (!empty($items)) {
                    $has_better_source = false;
                    foreach ($items as $item) {
                        $item_lc = strtolower((string) $item);
                        if (false !== strpos($item_lc, '.woff2') || false !== strpos($item_lc, "format('woff2')") || false !== strpos($item_lc, 'format("woff2")') || preg_match('/format\(\s*woff2\s*\)/i', $item_lc)) {
                            $has_better_source = true;
                            break;
                        }
                        if (false !== strpos($item_lc, '.woff') || false !== strpos($item_lc, "format('woff')") || false !== strpos($item_lc, 'format("woff")') || preg_match('/format\(\s*woff\s*\)/i', $item_lc)) {
                            $has_better_source = true;
                        }
                    }

                    $seen = array();
                    $kept = array();
                    foreach ($items as $item) {
                        $item = trim((string) $item);
                        if ('' === $item) {
                            continue;
                        }

                        $is_ttf_item = (false !== stripos($item, '.ttf')) || (bool) preg_match('/format\(\s*["\']?truetype["\']?\s*\)/i', $item);
                        if ($is_ttf_item) {
                            $ttf_url = $this->extract_first_ttf_url_from_css_src_item($item, $base_url);
                            $replacement_url = '';
                            if ('' !== $ttf_url) {
                                $replacement_url = is_array($choices) && array_key_exists($ttf_url, $choices['ttf'] ?? array())
                                    ? $choices['ttf'][$ttf_url] : $this->find_same_path_preferred_font_url_for_ttf_url($ttf_url);
                                if (is_array($choices)) { $choices['ttf'][$ttf_url] = $replacement_url; }
                            }
                            if ('' !== $replacement_url) {
                                $format = $this->get_font_format_for_font_url($replacement_url);
                                $item = 'url("' . esc_url_raw($replacement_url) . '") format("' . $format . '")';
                                $block_changed = true;
                            } elseif ($has_better_source) {
                                $block_changed = true;
                                continue;
                            }
                        }

                        $key = strtolower((string) preg_replace('/\s+/', '', $item));
                        if (isset($seen[$key])) {
                            $block_changed = true;
                            continue;
                        }
                        $seen[$key] = true;
                        $kept[] = $item;
                    }

                    if (!empty($kept)) {
                        $candidate = ultracache_font_css_replace_declaration_value($block, 'src', implode(',', $kept));
                        if (is_string($candidate) && '' !== $candidate) {
                            $rewritten = $candidate;
                        }
                    }
                }
            }

            if (!is_string($rewritten) || '' === $rewritten) {
                return $block;
            }

            $rewritten = $this->normalize_font_face_display_in_css($rewritten);
            if ($block_changed || $rewritten !== $block) {
                $changed = true;
                return $rewritten;
            }

            return $block;
        });

        return is_string($updated) && $changed ? $updated : $css;
    }



private function prepare_font_url_for_inline_replacement($url, $slash_escaped = false)
    {
        $url = $this->normalize_public_resource_url((string) $url);
        if ('' === $url) {
            return '';
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $is_local = '' !== $host && (
            function_exists('ultracache_is_local_site_url')
                ? ultracache_is_local_site_url($url)
                : $host === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))
        );
        if ($is_local) {
            $path = (string) wp_parse_url($url, PHP_URL_PATH);
            $query = (string) wp_parse_url($url, PHP_URL_QUERY);
            if ('' !== $path) {
                $url = $path . ('' !== $query ? ('?' . $query) : '');
            }
        }

        $url = esc_url_raw($url);
        if ('' === $url) {
            return '';
        }

        return $slash_escaped ? str_replace('/', '\/', $url) : $url;
    }

    private function inject_runtime_font_css_url_map($html)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $map = array();

        $html_map = $this->build_runtime_font_css_url_map_from_html($html);
        if (!empty($html_map)) {
            $this->remember_runtime_font_css_url_mappings($html_map);
            $map = array_merge($map, $html_map);
        }

        if (false !== stripos($html, 'data-ultracache-page-css-bundle=') || false !== stripos($html, 'data-ultracache-frontpage-css=')) {
            $bundle_map = $this->build_runtime_font_css_url_map_from_bundle_manifest();
            if (!empty($bundle_map)) {
                $this->remember_runtime_font_css_url_mappings($bundle_map);
                $map = array_merge($map, $bundle_map);
            }
        }

        $map = $this->normalize_runtime_font_css_url_map($map);
        $this->save_runtime_local_font_css_url_map($map);

        return $html;
    }

    private function normalize_inline_style_font_display_in_html($html)
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<style') || false === stripos($html, '@font-face')) {
            return $html;
        }

        // STYLE-looking text in a script, comment or inert template is not CSS
        // owned by this subsystem. Editing it also conflicts with JS routing.
        $tags = ultracache_scan_raw_html_tags($html, array('style'));
        $edits = array();
        foreach ($tags as $index => $tag) {
            $close = $tags[$index + 1] ?? array();
            if ($tag['closing'] || empty($close['closing'])) { continue; }
            $css = substr($html, $tag['end'], $close['offset'] - $tag['end']);
            if ('' === $css || false === stripos($css, '@font-face')) { continue; }
            $processor = new WP_HTML_Tag_Processor($tag['raw'] . '</style>');
            if (!$processor->next_tag('STYLE')) { continue; }
            $type = strtolower(trim((string) $processor->get_attribute('type')));
            if ('' !== $type && 'text/css' !== $type) { continue; }
            $patched_css = $this->normalize_font_face_display_in_css($css);
            if (!is_string($patched_css) || $patched_css === $css) { continue; }
            $processor->set_attribute('data-ultracache-inline-font-display-patched', '1');
            $open = substr($processor->get_updated_html(), 0, -strlen('</style>'));
            $edits[] = array($tag['offset'], $close['end'] - $tag['offset'], $open . $patched_css . $close['raw']);
        }
        foreach (array_reverse($edits) as $edit) {
            $html = substr_replace($html, $edit[2], $edit[0], $edit[1]);
        }
        return $html;
    }


    private function rewrite_self_hosted_font_css_content($css, $source_url, ?array &$google_import_stats = null, $normalize_font_display = true, &$url_normalized_source = null)
    {
        $css = $this->normalize_protocol_relative_urls_in_css($css, $source_url);
        $url_normalized_source = $css;
        $css = $this->rewrite_google_fonts_imports_in_css($css, $source_url, $google_import_stats);
        $policy = $this->get_font_optimization_policy();
        if (!empty($policy['self_hosted_css'])) {
            $css = $this->rewrite_font_face_ttf_sources_to_preferred_formats($css, $source_url);
        }
        $font_display_stats = null;
        return $normalize_font_display ? $this->normalize_font_face_display_in_css($css, $font_display_stats, null, $source_url) : $css;
    }


    private function rewrite_google_fonts_imports_in_css($css, $source_url, ?array &$stats = null)
    {
        $css = (string) $css;
        if ('' === $css || false === stripos($css, 'fonts.googleapis.com')) {
            return $css;
        }

        if (null === $stats) {
            $stats = array();
        }

        foreach (array('found', 'localized', 'displaySwapOnly', 'unchanged', 'remainingRemote') as $key) {
            if (!isset($stats[$key])) {
                $stats[$key] = 0;
            }
        }

        $settings = $this->get_settings();
        $localize = !empty($settings['google_fonts_local_optimization']);
        $swap = !empty($settings['google_fonts_swap']) || $localize;

        $updated = $this->safe_google_fonts_preg_replace_callback('/@import\s+(?:url\(\s*"([^"]+)"\s*\)|url\(\s*\'([^\']+)\'\s*\)|url\(\s*([^)]+?)\s*\)|"([^"]+)"|\'([^\']+)\')([^;]*);/i', function ($matches) use ($source_url, $localize, $swap, &$stats) {
            $import_url = '';
            for ($i = 1; $i <= 5; $i++) {
                if (isset($matches[$i]) && '' !== trim((string) $matches[$i])) {
                    $import_url = trim((string) $matches[$i]);
                    break;
                }
            }

            if ('' === $import_url) {
                return (string) $matches[0];
            }

            $absolute = $this->absolutize_public_resource_url($this->decode_google_fonts_html_url($import_url), $source_url);
            if ('' === $absolute || !$this->is_google_fonts_stylesheet_url($absolute)) {
                return (string) $matches[0];
            }

            $stats['found']++;
            $suffix = isset($matches[6]) ? trim((string) $matches[6]) : '';
            $rewritten_url = $swap ? $this->append_google_fonts_display_swap($absolute) : $absolute;
            $localized_url = '';

            if ($localize) {
                $localized_url = $this->get_google_fonts_url_for_current_request($rewritten_url, true);
                if (is_string($localized_url) && '' !== $localized_url) {
                    $rewritten_url = $localized_url;
                    $stats['localized']++;
                } else {
                    $stats['remainingRemote']++;
                }
            } elseif ($rewritten_url !== $absolute) {
                $stats['displaySwapOnly']++;
            }

            if ($rewritten_url === $import_url) {
                $stats['unchanged']++;
                return (string) $matches[0];
            }

            return '@import url("' . esc_url_raw($rewritten_url) . '")' . ('' !== $suffix ? ' ' . $suffix : '') . ';';
        }, $css);

        return is_string($updated) && '' !== $updated ? $updated : $css;
    }


    private function normalize_font_face_display_in_css($css, &$stats = null, $replace_blocking_display = null, $source_url = '')
    {
        $css = (string) $css;
        if (null === $stats || !is_array($stats)) {
            $stats = array();
        }
        foreach (array('fontFaceBlocksScanned', 'fontDisplayAdded', 'fontDisplayExisting', 'fontFaceBlocksChanged') as $key) {
            if (!isset($stats[$key])) {
                $stats[$key] = 0;
            }
        }

        if ('' === $css || false === stripos($css, '@font-face')) {
            return $css;
        }

        if (null === $replace_blocking_display) {
            // The explicit Font Display control owns replacing blocking values.
            // Self-hosted format optimization alone only fills missing display.
            $policy = $this->get_font_optimization_policy();
            $replace_blocking_display = !empty($policy['font_display']);
        }

        return ultracache_css_rewrite_font_face_blocks(
            $css,
            function ($block) use (&$stats, $replace_blocking_display) {
                $block = (string) $block;
                $stats['fontFaceBlocksScanned']++;
                $declaration_scan = ultracache_font_css_scan_declarations($block);
                if (!empty($declaration_scan['malformed'])) {
                    return $block;
                }

                // Every operation below reads this unchanged block. Share its
                // actual parse rather than rescanning embedded font data for
                // the lookup, value read and eventual single mutation.
                $display = ultracache_font_css_find_declaration($block, 'font-display', $declaration_scan);
                if (!empty($display)) {
                    $value = strtolower(trim(ultracache_font_css_extract_declaration($block, 'font-display', $declaration_scan)));
                    $stats['fontDisplayExisting']++;
                    if ($replace_blocking_display && in_array($value, array('auto', 'block'), true)) {
                        $updated_block = ultracache_font_css_replace_declaration_value($block, 'font-display', 'swap', $declaration_scan);
                        if ($updated_block !== $block) {
                            $stats['fontFaceBlocksChanged']++;
                            return $updated_block;
                        }
                    }
                    return $block;
                }

                $updated_block = ultracache_font_css_append_declaration($block, 'font-display: swap;', $declaration_scan);
                if ($updated_block !== $block) {
                    $stats['fontDisplayAdded']++;
                    $stats['fontFaceBlocksChanged']++;
                    return $updated_block;
                }

                return $block;
            },
            $source_url
        );
    }


    private function normalize_protocol_relative_urls_in_css($css, $source_url)
    {
        // Font CSS moves through the same source-bound relocation as other
        // stylesheets. Only real URL tokens are references; displayed strings,
        // comments and parentheses inside a quoted URL retain their meaning.
        return $this->relocate_css_asset_urls($css, $source_url);
    }
}
