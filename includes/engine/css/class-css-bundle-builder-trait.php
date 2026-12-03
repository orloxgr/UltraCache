<?php
/**
 * CSS bundle discovery, source collection, stylesheet preparation, and bundle construction.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_CSS_Bundle_Builder_Trait
{

    /** Provenance comments must not change identical CSS after cache regeneration. */
    private function get_css_bundle_source_label($url, $is_inline)
    {
        // Resolution, source details and linked-source fingerprints keep the
        // complete URL. Only the comment omits a link's cache-busting version;
        // inline provenance still omits its document query/fragment.
        return $is_inline ? substr($url, 0, strcspn($url, '?#')) : remove_query_arg('ver', $url);
    }

    /** Authenticated rendered sources are collected before CSS delivery transforms. */
    private function is_css_source_render_request()
    {
        return $this->is_warm_raw_source_loopback_request() || $this->is_frontpage_css_scan_mode();
    }

private function is_frontpage_css_scan_mode()
    {
        return '1' === sanitize_text_field(ultracache_query_value('ultracache_frontpage_css_scan'))
            && function_exists('ultracache_is_authenticated_internal_request')
            && ultracache_is_authenticated_internal_request('css');
    }

private function get_css_bundle_scope(array $settings = array())
    {
        $scope = isset($settings['css_bundle_scope']) ? strtolower(trim((string) $settings['css_bundle_scope'])) : 'homepage';
        return in_array($scope, array('homepage', 'shared', 'per-page'), true) ? $scope : 'homepage';
    }

/** Resolve the bundle owner's homepage from the page URL, including admin warm targets. */
private function get_css_bundle_home_url_for_page($url)
    {
        if (function_exists('ultracache_multilingual_get_public_url_language')) {
            $language = ultracache_multilingual_get_public_url_language((string) $url);
            if ('' !== $language && function_exists('ultracache_multilingual_get_language_home_urls')) {
                $homes = ultracache_multilingual_get_language_home_urls();
                if (!empty($homes[$language])) { return (string) $homes[$language]; }
            }
        }
        return home_url('/');
    }

private function is_frontpage_request_url($url = '')
    {
        $current_url = '' !== (string) $url ? (string) $url : $this->get_current_request_url();
        $normalized_current = $this->normalize_url($current_url);
        if ('' === $normalized_current) {
            return false;
        }

        $targets = function_exists('ultracache_get_frontpage_warm_targets')
            ? ultracache_get_frontpage_warm_targets()
            : array(home_url('/'));
        foreach ((array) $targets as $target) {
            $normalized_target = $this->normalize_url((string) $target);
            if ('' !== $normalized_target && $normalized_current === $normalized_target) {
                return true;
            }
        }

        return false;
    }

public function warm_frontpage_html(array $args = array())
    {
        $targets = function_exists('ultracache_get_frontpage_warm_targets')
            ? ultracache_get_frontpage_warm_targets()
            : array(home_url('/'));
        $results = array();
        foreach ((array) $targets as $frontpage_url) {
            $frontpage_url = esc_url_raw((string) $frontpage_url);
            if ('' === $frontpage_url) {
                continue;
            }

            $result = $this->warm_url($frontpage_url, $args);
            if (!empty($result['success'])) {
                $result['message'] = 'Front page HTML cache warmed.';
                if (!empty($result['files']) && is_array($result['files'])) {
                    $result['message'] .= ' Generated ' . count($result['files']) . ' cache file(s).';
                }
            }
            $results[] = $result;

            if (!empty($result['ownershipLost'])) {
                break;
            }
        }

        return function_exists('ultracache_summarize_frontpage_warm_results')
            ? ultracache_summarize_frontpage_warm_results($results, 'Front page HTML warm')
            : (isset($results[0]) ? $results[0] : array('success' => false, 'message' => 'No front page warm target was available.'));
    }

public function warm_frontpage_html_with_css(array $args = array())
    {
        $targets = function_exists('ultracache_get_frontpage_warm_targets')
            ? ultracache_get_frontpage_warm_targets()
            : array(home_url('/'));
        $results = array();
        foreach ((array) $targets as $frontpage_url) {
            $frontpage_url = esc_url_raw((string) $frontpage_url);
            if ('' === $frontpage_url) {
                continue;
            }
            $result = $this->build_frontpage_css_bundle($frontpage_url, $args);
            $results[] = $result;
            if (!empty($result['ownershipLost'])) {
                break;
            }
        }

        return function_exists('ultracache_summarize_frontpage_warm_results')
            ? ultracache_summarize_frontpage_warm_results($results, 'Front page HTML + CSS warm')
            : (isset($results[0]) ? $results[0] : array('success' => false, 'message' => 'No front page CSS warm target was available.'));
    }

public function build_frontpage_css_bundle($url = '', array $args = array())
    {
        $args = is_array($args) ? $args : array();
        $heartbeat = isset($args['_warm_pipeline_heartbeat']) && is_callable($args['_warm_pipeline_heartbeat'])
            ? $args['_warm_pipeline_heartbeat']
            : null;
        unset($args['_warm_pipeline_heartbeat']);
        $run_heartbeat = static function ($stage) use ($heartbeat) {
            if (!is_callable($heartbeat)) {
                return true;
            }
            try {
                return false !== call_user_func($heartbeat, sanitize_key((string) $stage));
            } catch (Throwable $error) {
                unset($error);
                return false;
            }
        };
        $source_html = isset($args['source_html']) && is_string($args['source_html']) ? (string) $args['source_html'] : '';
        unset($args['source_html']);
        $skip_final_warm = !empty($args['skip_final_warm']);
        $ignore_runtime_bypass = !empty($args['ignore_runtime_bypass']);
        $default_request_timeout = function_exists('ultracache_get_php_max_execution_time_seconds')
            ? ultracache_get_php_max_execution_time_seconds()
            : max(0, (int) ini_get('max_execution_time'));
        $request_timeout = isset($args['request_timeout']) ? max(0, (int) $args['request_timeout']) : $default_request_timeout;
        $frontpage_url = '' !== (string) $url ? esc_url_raw((string) $url) : home_url('/');
        $result = array(
            'success' => false,
            'skipped' => false,
            'url' => $frontpage_url,
            'message' => '',
            'bundleCount' => 0,
            'bundleFile' => '',
            'bundleUrl' => '',
            'sourceUrls' => array(),
            'stats' => $this->get_default_frontpage_css_stats(),
            'warmResult' => array(),
        );

        if (!$this->is_cacheable_local_url($frontpage_url)) {
            $result['message'] = 'Page is not a local cacheable URL.';
            $this->record_last_css_bundle_summary($result);
            return $result;
        }

        $publication_source = $this->capture_page_cache_source($frontpage_url);
        try {
        $scan = '' !== $source_html
            ? array('success' => true, 'message' => '', 'html' => $source_html, 'source' => 'captured-warm-html')
            : $this->fetch_frontpage_css_source_html($frontpage_url, $request_timeout);
        if (empty($scan['success']) || empty($scan['html'])) {
            $result['message'] = !empty($scan['message']) ? (string) $scan['message'] : 'Could not fetch page HTML.';
            $result['retryable'] = !empty($scan['retryable']);
            $result['terminal'] = empty($scan['retryable']);
            $result['failureClass'] = sanitize_key((string) ($scan['failureClass'] ?? 'css-source-fetch'));
            $this->record_last_css_bundle_summary($result);
            return $result;
        }

        if (!$run_heartbeat('css-source-after')) {
            $result['ownershipLost'] = true;
            $result['retryable'] = true;
            $result['terminal'] = false;
            $result['failureClass'] = 'ownership-lost';
            $result['message'] = __('Warm-up ownership changed after CSS source discovery.', 'ultracache');
            return $result;
        }

        $prepared = $this->build_frontpage_css_bundle_from_html((string) $scan['html'], $frontpage_url, '', $run_heartbeat);
        if (!empty($prepared['stats']) && is_array($prepared['stats'])) {
            $result['stats'] = $prepared['stats'];
        }

        if (empty($prepared['success'])) {
            $result['skipped'] = !empty($prepared['skipped']);
            $result['ownershipLost'] = !empty($prepared['ownershipLost']);
            $result['retryable'] = !empty($prepared['retryable']);
            $result['terminal'] = array_key_exists('terminal', $prepared) ? !empty($prepared['terminal']) : empty($result['retryable']);
            $result['failureClass'] = sanitize_key((string) ($prepared['failureClass'] ?? ''));
            $result['message'] = !empty($prepared['message']) ? (string) $prepared['message'] : 'Could not build CSS bundle.';
            if (empty($result['ownershipLost'])) {
                $this->record_last_css_bundle_summary($result);
            }
            return $result;
        }

        if (!$run_heartbeat('css-manifest-before')) {
            $result['ownershipLost'] = true;
            $result['retryable'] = true;
            $result['terminal'] = false;
            $result['failureClass'] = 'ownership-lost';
            $result['message'] = __('Warm-up ownership changed before the CSS manifest could be committed.', 'ultracache');
            return $result;
        }

        $entry = $this->build_frontpage_css_manifest_entry($frontpage_url, $prepared);
        $manifest = $this->commit_frontpage_css_manifest_entry($frontpage_url, $entry, null, $publication_source);
        if (false === $manifest) {
            $result['retryable'] = true;
            $result['terminal'] = false;
            $result['failureClass'] = 'css-manifest-write';
            $result['message'] = 'CSS bundle manifest could not be committed. ' . $this->get_last_cache_write_error_message();
            $this->record_last_css_bundle_summary($result);
            return $result;
        }
        $warm_result = $skip_final_warm ? array('success' => true, 'skipped' => true, 'message' => __('Final HTML warm skipped because the caller will warm the page after the CSS bundle is available.', 'ultracache')) : $this->warm_url($frontpage_url, array(
            'force_refresh'         => true,
            'ignore_runtime_bypass' => $ignore_runtime_bypass,
        ));
        $verification = $skip_final_warm ? array(
            'checked' => false,
            'cachedHtmlAvailable' => false,
            'containsCssBundle' => false,
            'cssBundleRefs' => 0,
            'stylesheetLinks' => 0,
            'inspectedFile' => '',
            'message' => __('Final HTML warm skipped; caller must verify after writing cached HTML.', 'ultracache'),
        ) : $this->inspect_css_bundle_html_after_warm($frontpage_url, is_array($warm_result) ? $warm_result : array(), (string) ($prepared['bundleUrl'] ?? ''), (array) ($prepared['bundles'] ?? array()));
        $bundle_bytes = array_sum(array_map(static fn($group) => is_readable($group['bundleFile']) ? (int) filesize($group['bundleFile']) : 0,
            !empty($prepared['bundles']) ? $prepared['bundles'] : array($prepared)));
        $warm_success = $skip_final_warm || !empty($warm_result['success']);
        $injection_verified = $skip_final_warm || !empty($verification['containsCssBundle']);

        $result['bundleCount'] = (int) ($prepared['bundleCount'] ?? 1);
        $result['bundleUrls'] = array_column($prepared['bundles'] ?? array($prepared), 'bundleUrl');
        $result['bundleFiles'] = array_column($prepared['bundles'] ?? array($prepared), 'bundleFile');
        $result['bundleFile'] = (string) $prepared['bundleFile'];
        $result['bundleUrl'] = (string) $prepared['bundleUrl'];
        $result['bundleBytes'] = $bundle_bytes;
        $result['delayedFontFile'] = (string) ($prepared['delayedFontFile'] ?? '');
        $result['delayedFontUrl'] = (string) ($prepared['delayedFontUrl'] ?? '');
        $result['delayedFontBytes'] = isset($prepared['delayedFontBytes']) ? (int) $prepared['delayedFontBytes'] : 0;
        $result['delayedFontFaceBlocks'] = isset($prepared['delayedFontFaceBlocks']) ? (int) $prepared['delayedFontFaceBlocks'] : 0;
        $result['delayedFontFamilies'] = isset($prepared['delayedFontFamilies']) && is_array($prepared['delayedFontFamilies']) ? $prepared['delayedFontFamilies'] : array();
        $result['delayedFontPatterns'] = isset($prepared['delayedFontPatterns']) && is_array($prepared['delayedFontPatterns']) ? $prepared['delayedFontPatterns'] : array();
        $result['sourceUrls'] = array_values(array_unique(array_map('strval', (array) ($prepared['sourceUrls'] ?? array()))));
        $result['sourceDetails'] = isset($prepared['sourceDetails']) && is_array($prepared['sourceDetails']) ? $prepared['sourceDetails'] : array();
        $result['sourceBytesTotal'] = isset($prepared['sourceBytesTotal']) ? (int) $prepared['sourceBytesTotal'] : 0;
        $result['sourceHtmlReused'] = '' !== $source_html;
        $result['warmResult'] = is_array($warm_result) ? $warm_result : array();
        $result['warmVerification'] = is_array($verification) ? $verification : array();

        $verified_cached_html = !$skip_final_warm && !empty($verification['cachedHtmlAvailable']) && !empty($verification['containsCssBundle']);
        $result['warmVerifiedAfterTimeout'] = (!$skip_final_warm && !$warm_success && $verified_cached_html);

        // A heavy loopback warm can time out at the HTTP client while the generated page
        // still reaches the cache write path. Treat that state as a verified success only
        // when the post-warm cache inspection proves the cached HTML exists and contains
        // the freshly generated CSS bundle marker/reference. This keeps automation stable
        // without hiding genuine failed warms or missing bundle injection.
        $result['success'] = ($skip_final_warm || $warm_success || !empty($result['warmVerifiedAfterTimeout'])) && $injection_verified;

        $warm_status = $skip_final_warm ? 'skipped' : (!empty($warm_result['success']) ? 'success' : (!empty($result['warmVerifiedAfterTimeout']) ? 'verified-after-timeout' : 'failed'));
        $warm_message = !$skip_final_warm && !empty($warm_result['message']) ? ' (' . (string) $warm_result['message'] . ')' : '';
        $contains_label = $skip_final_warm ? 'not checked' : (!empty($verification['containsCssBundle']) ? 'yes' : 'no');
        $result['message'] = 'Built ' . $result['bundleCount'] . ' CSS bundle(s) from ' . max(0, (int) ($result['stats']['bundled'] ?? 0)) . ' stylesheet(s), including inline styles.'
            . ' Bundle bytes: ' . $bundle_bytes . '.'
            . (!empty($result['delayedFontFaceBlocks']) ? ' Delayed icon font-face blocks: ' . (int) $result['delayedFontFaceBlocks'] . ' (' . (int) $result['delayedFontBytes'] . ' bytes).' : '')
            . ' Final page warm: ' . $warm_status . $warm_message . '.'
            . ' Cached HTML contains CSS bundle: ' . $contains_label . '.'
            . (!$skip_final_warm ? ' CSS bundle refs in cached HTML: ' . (int) ($verification['cssBundleRefs'] ?? 0) . '. Stylesheet links in cached HTML: ' . (int) ($verification['stylesheetLinks'] ?? 0) . '.' : '');
        if (!empty($result['warmVerifiedAfterTimeout'])) {
            $result['message'] .= ' Warning: the loopback HTTP client timed out, but cached HTML was readable and contains the CSS bundle, so the warm is treated as verified.';
        } elseif (!$skip_final_warm && !$warm_success) {
            $result['message'] .= ' Warning: final page warm did not complete and cached HTML could not be verified, so cached HTML may remain stale.';
        } elseif (!$skip_final_warm && !$injection_verified) {
            $result['message'] .= ' Warning: CSS bundle was built but was not found in cached HTML.';
        }
        $this->record_cache_event('page-css-bundle-build', array(
            'url' => $frontpage_url,
            'bundleFile' => $result['bundleFile'],
            'sourceCount' => count($result['sourceUrls']),
            'delayedFontFaceBlocks' => (int) ($result['delayedFontFaceBlocks'] ?? 0),
        ));
        $this->record_last_css_bundle_summary($result);

        return $result;
        } finally { $this->release_page_cache_source($publication_source); }
    }

private function inspect_css_bundle_html_after_warm($url, array $warm_result = array(), $expected_bundle_url = '', array $expected_groups = array())
    {
        $verification = array(
            'checked' => true,
            'cachedHtmlAvailable' => false,
            'containsCssBundle' => false,
            'cssBundleRefs' => 0,
            'stylesheetLinks' => 0,
            'inspectedFile' => '',
            'inspectedFiles' => array(),
            'inspectedFileCount' => 0,
            'filesWithCssBundle' => 0,
            'filesWithoutCssBundle' => 0,
            'mixedCssBundleState' => false,
            'message' => '',
        );

        $files = array();
        if (!empty($warm_result['files']) && is_array($warm_result['files'])) {
            foreach ($warm_result['files'] as $file) {
                $file = (string) $file;
                if ('' !== $file) {
                    $files[] = $file;
                }
            }
        }

        $files = array_values(array_unique($files));
        if (empty($files)) {
            $verification['message'] = 'Warm generated files list was empty; CSS bundle verification cannot be performed accurately.';
            return $verification;
        }

        $required_file_count = count($files);
        $max_files = 10;
        $files = array_slice($files, 0, $max_files);
        $verification['expectedBundleUrl'] = (string) $expected_bundle_url;
        $verification['expectedBundleCount'] = count($expected_groups);
        $required_bucket_count = count(array_unique((array) ($warm_result['buckets'] ?? array())));
        $verification['verificationComplete'] = $required_file_count <= $max_files
            && $required_file_count >= $required_bucket_count && empty($warm_result['ownershipLost']);
        $expected_parts = wp_parse_url((string) $expected_bundle_url);

        foreach ($files as $file) {
            $file_result = array(
                'file' => $file,
                'readable' => false,
                'containsCssBundle' => false,
                'cssBundleRefs' => 0,
                'stylesheetLinks' => 0,
            );

            $html = ultracache_safe_file_get_contents($file);
            if (!is_string($html) || '' === $html) {
                $verification['verificationComplete'] = false;
                ++$verification['filesWithoutCssBundle'];
                $verification['inspectedFiles'][] = $file_result;
                continue;
            }

            $file_result['readable'] = true;
            $verification['cachedHtmlAvailable'] = true;
            if ('' === (string) $verification['inspectedFile']) {
                $verification['inspectedFile'] = $file;
            }

            $link_scan = $this->collect_css_bundle_link_tags_from_html($html, false);
            $contains_expected = false;
            foreach ((array) ($link_scan['linkTags'] ?? array()) as $tag_html) {
                if ($this->html_tag_rel_contains_stylesheet((string) $tag_html)) {
                    $file_result['stylesheetLinks']++;
                    $href = html_entity_decode((string) $this->extract_attribute_from_html_tag($tag_html, 'href'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $parts = wp_parse_url($href);
                    // Match the exact generated asset path, allowing CDN authority/version aliases.
                    if (is_array($expected_parts) && is_array($parts) && !empty($expected_parts['path'])
                        && ($parts['path'] ?? '') === $expected_parts['path']) { $contains_expected = true; }
                }
            }

            if ($expected_groups) {
                $found = array();
                foreach (ultracache_scan_raw_html_tags($html, array('link', 'style')) as $tag) {
                    if ($tag['closing']) { continue; }
                    $processor = new WP_HTML_Tag_Processor($tag['raw'] . ('style' === $tag['name'] ? '</style>' : ''));
                    if (!$processor->next_tag()) { continue; }
                    if (null === $processor->get_attribute('data-ultracache-page-css-bundle')) { continue; }
                    $group_number = (int) $processor->get_attribute('data-ultracache-css-bundle-group');
                    $expected = $expected_groups[$group_number - 1] ?? array();
                    if ($expected && $processor->get_attribute('data-ultracache-css-bundle-signature') === $expected['bundleContentHash']) {
                        $found[$group_number] = true;
                    }
                }
                $contains_expected = count($found) === count($expected_groups);
            }

            $lower_html = strtolower($html);
            $css_bundle_marker = function_exists('ultracache_generated_asset_public_path') ? strtolower(ultracache_generated_asset_public_path('css-bundles')) : '';
            $path_refs = '' !== $css_bundle_marker ? substr_count($lower_html, $css_bundle_marker) : 0;
            $marker_refs = substr_count($lower_html, 'data-ultracache-page-css-bundle=') + substr_count($lower_html, 'id="ultracache-page-css-bundle"') + substr_count($lower_html, "id='ultracache-page-css-bundle'");
            $file_result['cssBundleRefs'] = max((int) $path_refs, (int) $marker_refs);
            $file_result['containsCssBundle'] = '' !== (string) $expected_bundle_url ? $contains_expected : $file_result['cssBundleRefs'] > 0;

            $verification['cssBundleRefs'] = max((int) $verification['cssBundleRefs'], (int) $file_result['cssBundleRefs']);
            $verification['stylesheetLinks'] = max((int) $verification['stylesheetLinks'], (int) $file_result['stylesheetLinks']);
            if (!empty($file_result['containsCssBundle'])) {
                $verification['containsCssBundle'] = true;
                $verification['filesWithCssBundle']++;
                $verification['inspectedFile'] = $file;
            } else {
                $verification['filesWithoutCssBundle']++;
            }

            $verification['inspectedFiles'][] = $file_result;
        }

        $verification['inspectedFileCount'] = count($verification['inspectedFiles']);
        $verification['mixedCssBundleState'] = $verification['filesWithCssBundle'] > 0 && $verification['filesWithoutCssBundle'] > 0;
        if ('' !== (string) $expected_bundle_url) {
            $verification['containsCssBundle'] = $verification['verificationComplete']
                && $required_file_count > 0 && $verification['filesWithCssBundle'] === $required_file_count;
        }

        if (empty($verification['cachedHtmlAvailable'])) {
            $verification['message'] = 'No readable generated cache HTML file was available after warm.';
            return $verification;
        }

        if (!empty($verification['containsCssBundle'])) {
            $verification['message'] = 'Generated cached HTML contains a CSS bundle reference.';
            if (!empty($verification['mixedCssBundleState'])) {
                $verification['message'] .= ' Mixed cache variants detected: ' . (int) $verification['filesWithCssBundle'] . ' with bundle, ' . (int) $verification['filesWithoutCssBundle'] . ' without bundle.';
            }
        } else {
            $verification['message'] = '' !== (string) $expected_bundle_url
                ? 'The new CSS bundle could not be verified in every required cached HTML variant.'
                : 'Generated cached HTML files do not contain a CSS bundle reference.';
        }

        return $verification;
    }

private function build_css_bundle_link_tag_from_processor($processor)
    {
        if (!is_object($processor) || !method_exists($processor, 'get_attribute')) {
            return '';
        }

        $attributes = array(
            'rel',
            'href',
            'media',
            'onload',
            'disabled',
            'data-href',
            'data-src',
            'data-ultracache-frontpage-css',
            'data-ultracache-page-css-bundle',
            'data-ultracache-async-css',
        );

        // This rebuilds an existing stylesheet tag from final rendered HTML for diagnostics/manifest comparison.
        // wp_enqueue_style() cannot be used here because the original stylesheet has already been printed.
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Reconstructs an already-rendered stylesheet tag for internal diagnostics and manifest comparison.
        $tag = '<link';
        foreach ($attributes as $attribute) {
            $value = $processor->get_attribute($attribute);
            if (null === $value || false === $value) {
                continue;
            }

            if (true === $value) {
                $value = 'disabled' === $attribute ? 'disabled' : '';
            }

            $tag .= ' ' . $attribute . '="' . esc_attr((string) $value) . '"';
        }

        return $tag . ' />';
    }

private function collect_css_bundle_link_tags_from_html($html, $head_only = true)
    {
        $result = array(
            'headFound' => false,
            'linkTags' => array(),
        );

        if (!$this->html_tag_processor_available()) {
            return $result;
        }

        try {
            $processor = new WP_HTML_Tag_Processor((string) $html);
            $inside_head = false;

            while ($processor->next_tag(array('tag_closers' => 'visit'))) {
                $tag_name = strtoupper((string) $processor->get_tag());
                $is_closer = $processor->is_tag_closer();

                if ('HEAD' === $tag_name) {
                    $result['headFound'] = true;
                    $inside_head = !$is_closer;
                    continue;
                }

                if ($head_only && !$inside_head) {
                    if (!empty($result['headFound']) && 'BODY' === $tag_name && !$is_closer) {
                        break;
                    }
                    continue;
                }

                if ('LINK' !== $tag_name || $is_closer) {
                    continue;
                }

                $tag_html = $this->build_css_bundle_link_tag_from_processor($processor);
                if ('' !== $tag_html) {
                    $result['linkTags'][] = $tag_html;
                }
            }
        } catch (\Throwable $e) {
            return $result;
        }

        return $result;
    }

private function fetch_frontpage_css_source_html($url, $request_timeout = 0, $capture_registry = false, $raw_source = false, ?array $cookie_scan = null, $media_discovery = false)
    {
        $request_timeout = max(0, (int) $request_timeout);
        $scan_url = ($capture_registry || $raw_source) ? $url : add_query_arg(
            array(
                'ultracache_frontpage_css_scan' => 1,
                'ultracache_css_v' => rawurlencode(ULTRACACHE_VERSION),
            ),
            $url
        );

        $runtime_token = function_exists('ultracache_create_runtime_control_token')
            ? ultracache_create_runtime_control_token()
            : '';
        if ('' === $runtime_token) {
            return array(
                'success' => false,
                'retryable' => false,
                'failureClass' => 'css-source-authentication',
                'message' => __('Could not authenticate the internal CSS source request.', 'ultracache'),
                'html' => '',
            );
        }

        $cookie_scan_started = null !== $cookie_scan ? hrtime(true) : null;
        $response = ultracache_safe_loopback_remote_request(
            $scan_url,
            array(
                'method' => 'GET',
                'timeout' => $request_timeout,
                'redirection' => 0,
                'sslverify' => $this->should_verify_loopback_ssl($scan_url),
                'user-agent' => !empty($cookie_scan['requestConditions']['userAgent']) ? $cookie_scan['requestConditions']['userAgent']
                    : 'Mozilla/5.0 (compatible; UltraCache-CSSBundle/' . ULTRACACHE_VERSION . '; +https://wordpress.org)',
                'headers' => array_filter(array(
                    'Cache-Control' => 'no-cache',
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => $cookie_scan['requestConditions']['acceptLanguage'] ?? '',
                    'PageSpeed' => 'off',
                    'ModPagespeed' => 'off',
                    'X-UltraCache-CSS-Bundle' => '1',
                    'X-UltraCache-Internal-Request' => '1',
                    'X-UltraCache-Runtime-Token' => $runtime_token,
                    'X-UltraCache-Warm' => ($capture_registry || $raw_source) ? '1' : '',
                    'X-UltraCache-Warm-Source' => ($capture_registry || $raw_source) ? 'raw-v1' : '',
                    'X-UltraCache-Media-Discovery' => $media_discovery ? 'native-images-v1' : '',
                    'X-UltraCache-Warm-Registry' => $capture_registry ? '1' : '',
                    'X-UltraCache-Force-Refresh' => $raw_source ? '1' : '',
                    'X-UltraCache-Cookie-Scan' => $cookie_scan['requestId'] ?? '',
                    'X-UltraCache-Part-Scan-Sample' => $cookie_scan['partSample'] ?? '',
                    'X-UltraCache-Part-Scan-Token' => $cookie_scan['partToken'] ?? '',
                    'Cookie' => $cookie_scan['cookieHeader'] ?? '',
                )),
            ),
            'css_bundle_scan'
        );

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'retryable' => true,
                'failureClass' => 'css-source-network',
                'message' => $response->get_error_message(),
                'html' => '',
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $html = (string) wp_remote_retrieve_body($response);
        if (200 !== $code || '' === $html) {
            $is_redirect = in_array($code, array(301, 302, 303, 307, 308), true);
            $retryable = 0 === $code || 408 === $code || 425 === $code || 429 === $code || $code >= 500 || (200 === $code && '' === $html);
            return array(
                'success' => false,
                'retryable' => $retryable,
                'failureClass' => $is_redirect ? 'css-source-canonical-redirect' : ($retryable ? 'css-source-http-transient' : 'css-source-http-terminal'),
                'httpCode' => $code,
                'message' => $is_redirect
                    ? (null !== $cookie_scan ? 'Cookie Scan target redirected; the selected URL was not scanned.'
                        : 'Remote page redirected; the exact CSS source URL was not scanned.')
                    : (200 !== $code ? sprintf('Remote page returned HTTP %d: %s', $code, $url)
                        : sprintf('Remote page returned an empty body: %s', $url)),
                'html' => '',
            );
        }
        if (!$this->is_html_loopback_response($response, $html)) {
            return array(
                'success' => false,
                'retryable' => false,
                'failureClass' => 'css-source-non-html',
                'message' => __('Remote page did not return an HTML Content-Type.', 'ultracache'),
                'html' => '',
            );
        }

        $registry_error = (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry-error');
        if ($capture_registry && '' !== $registry_error) {
            return array('success' => false, 'message' => rawurldecode($registry_error), 'html' => '');
        }
        $result = array('success' => true, 'message' => '', 'html' => $html,
            'registry_key' => (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry'));
        if (null !== $cookie_scan) {
            $proof = (string) wp_remote_retrieve_header($response, 'x-ultracache-cookie-scan-render');
            if (!hash_equals($cookie_scan['requestId'], $proof)
                || 'wp-engine' !== (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-source-origin')
                || 'raw-v1' !== (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-body-contract')) {
                return array('success' => false, 'failureClass' => 'cookie-scan-source-unverified', 'html' => '',
                    'message' => 'A fresh independent WordPress source render was not confirmed.',
                    'sourceEvidence' => array('requestMatched' => hash_equals($cookie_scan['requestId'], $proof),
                        'originMatched' => 'wp-engine' === (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-source-origin'),
                        'bodyContract' => (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-body-contract')));
            }
            $result['sourceRender'] = array('requestId' => $proof, 'stage' => 'source', 'independent' => true,
                'durationMs' => round((hrtime(true) - $cookie_scan_started) / 1000000, 2),
                'requestConditions' => $cookie_scan['requestConditions'] ?? array(),
                'context' => (string) wp_remote_retrieve_header($response, 'x-ultracache-cookie-scan-context'));
            $result['responseCookies'] = array_map(static fn($cookie) => array('name' => $cookie->name, 'value' => $cookie->value,
                'domain' => $cookie->domain, 'path' => $cookie->path, 'expires' => $cookie->expires), wp_remote_retrieve_cookies($response));
            if (!empty($cookie_scan['partSample'])) {
                // Preserve the actual Set-Cookie wire value for controlled
                // diagnostic inputs; WP_Http_Cookie decodes values for callers.
                $native = isset($response['http_response']) && method_exists($response['http_response'], 'get_response_object')
                    ? $response['http_response']->get_response_object() : null;
                $headers = is_object($native) ? ($native->headers ?? null) : null;
                $result['responseCookieFields'] = is_object($headers) && method_exists($headers, 'getValues')
                    ? (array) $headers->getValues('set-cookie') : (array) wp_remote_retrieve_header($response, 'set-cookie');
            }
        }
        return $result;
    }

private function build_frontpage_css_bundle_from_html($html, $page_url, $mode = '', $heartbeat = null)
    {
        $settings = $this->get_settings();
        $mode = in_array((string) $mode, array('safe', 'aggressive', 'full'), true) ? (string) $mode : (string) ($settings['homepage_css_bundle_mode'] ?? 'safe');
        $mode = in_array($mode, array('safe', 'aggressive', 'full'), true) ? $mode : 'safe';
        return $this->build_ordered_page_css_bundles((string) $html, $page_url, $mode, $heartbeat, array(), true);
    }

private function is_homepage_css_bundle_allowed_media($media, $mode = 'safe')
    {
        $mode = strtolower(trim((string) $mode));
        $media = strtolower(trim((string) $media));
        if ('' === $media || 'all' === $media) {
            return true;
        }

        // Full CSS Bundle accepts every normal local stylesheet media value.
        // Non-all media are wrapped with the original media query in the bundle,
        // so print/speech/responsive semantics remain preserved.
        if ('full' === $mode) {
            return true;
        }

        if (!in_array($mode, array('aggressive', 'leftover'), true)) {
            return false;
        }

        if (false !== strpos($media, 'print') || false !== strpos($media, 'speech')) {
            return false;
        }

        return (0 === strpos($media, 'screen') || 0 === strpos($media, 'all '));
    }

    /** An absent, valueless or empty handler has no callback code to transfer. */
    private function css_bundle_link_has_load_handler_code($processor)
    {
        $value = $processor->get_attribute('onload');
        return is_string($value) && '' !== trim($value, "\x09\x0a\x0c\x0d\x20");
    }

private function get_safe_frontpage_stylesheet_asset($tag_html, $page_url = '', $mode = 'safe')
    {
        $tag_html = (string) $tag_html;
        $processor = new WP_HTML_Tag_Processor($tag_html);
        if (!$processor->next_tag('LINK') || !$this->html_rel_attribute_contains_stylesheet($processor->get_attribute('rel'))) {
            return array();
        }

        foreach (array('data-ultracache-frontpage-css', 'data-ultracache-page-css-bundle', 'data-ultracache-async-css') as $attribute) {
            if (null !== $processor->get_attribute($attribute)) { return array(); }
        }

        if ($this->css_bundle_link_has_load_handler_code($processor)) { return array(); }
        if (null !== $processor->get_attribute('disabled')) { return array(); }

        $href = $processor->get_attribute('href');
        $href = is_string($href) ? $href : '';
        if ('' === $href) {
            return array();
        }

        $media = strtolower(trim((string) ($processor->get_attribute('media') ?? '')));
        if (!$this->is_homepage_css_bundle_allowed_media($media, $mode)) {
            return array();
        }

        $absolute_url = $this->absolutize_public_resource_url($href, '' !== (string) $page_url ? (string) $page_url : home_url('/'));
        if ('' === $absolute_url) {
            return array();
        }

        if ($this->should_async_external_css_win_bundle_for_url($absolute_url)) {
            return array();
        }

        if ($this->should_exclude_stylesheet_url_by_fragments($absolute_url, $this->get_homepage_css_bundle_exclude_fragments())) {
            return array();
        }

        $host = (string) wp_parse_url($absolute_url, PHP_URL_HOST);
        if ('' === $host || (function_exists('ultracache_is_local_site_url') && !ultracache_is_local_site_url($absolute_url))) {
            return array();
        }
        if (!function_exists('ultracache_is_local_site_url')) {
            $home_host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            if ('' === $home_host || strtolower($host) !== strtolower($home_host)) {
                return array();
            }
        }

        $path = (string) wp_parse_url($absolute_url, PHP_URL_PATH);
        if ('' === $path || '.css' !== strtolower(substr($path, -4))) {
            return array();
        }
        if ($this->is_ultracache_generated_css_output_url($absolute_url)) {
            return array();
        }

        $local_path = $this->resolve_local_path_from_public_url($absolute_url);
        if ('' === $local_path || !is_readable($local_path)) {
            return array();
        }

        $verified_css = null;
        if (null !== $processor->get_attribute('integrity')
            && (!$this->replace_local_font_stylesheet_link($processor, array('css_url' => $absolute_url, 'file' => $local_path), $verified_css)
                || false === $verified_css)) { return array(); }

        return array(
            'url' => $absolute_url,
            'path' => $local_path,
            'media' => $media,
            'integritySourceCss' => $verified_css,
        );
    }

private function is_css_bundle_media_wrapper_safe($media)
    {
        $media = trim((string) $media);
        if ('' === $media || 'all' === strtolower($media)) {
            return false;
        }

        return !preg_match('/[{}<>]/', $media);
    }

private function normalize_icon_font_pattern($pattern)
    {
        $pattern = strtolower(trim((string) $pattern));
        $pattern = preg_replace('/\s+/', ' ', $pattern);
        return is_string($pattern) ? $pattern : '';
    }

private function normalize_icon_font_pattern_list(array $patterns)
    {
        $normalized = array();
        foreach ($patterns as $pattern) {
            $pattern = $this->normalize_icon_font_pattern($pattern);
            if ('' !== $pattern) {
                $normalized[$pattern] = true;
            }
        }

        return array_keys($normalized);
    }

private function icon_font_text_matches_patterns($text, array $patterns, &$matched_pattern = '')
    {
        $text = $this->normalize_icon_font_pattern($text);
        if ('' === $text || empty($patterns)) {
            return false;
        }

        $compact_text = preg_replace('/[\s_-]+/', '', $text);
        $compact_text = is_string($compact_text) ? $compact_text : '';

        foreach ($patterns as $pattern) {
            $pattern = $this->normalize_icon_font_pattern($pattern);
            if ('' === $pattern) {
                continue;
            }

            $compact_pattern = preg_replace('/[\s_-]+/', '', $pattern);
            $compact_pattern = is_string($compact_pattern) ? $compact_pattern : '';
            if (false !== strpos($text, $pattern)
                || ('' !== $compact_text && '' !== $compact_pattern && false !== strpos($compact_text, $compact_pattern))) {
                $matched_pattern = $pattern;
                return true;
            }
        }

        return false;
    }

private function extract_font_family_from_font_face_block($block)
    {
        return trim(trim(ultracache_font_css_extract_declaration((string) $block, 'font-family')), "\"' \t\r\n");
    }

private function should_delay_css_font_face_block($block, $css_context, array $settings, &$meta = array())
    {
        $block = (string) $block;
        $css_context = (string) $css_context;
        $family = $this->extract_font_family_from_font_face_block($block);
        $combined = strtolower($family . "\n" . $block);
        $meta = array(
            'family' => $family,
            'matchedPattern' => '',
            'reason' => '',
        );

        $exclude_patterns = $this->normalize_icon_font_pattern_list((array) ($settings['delay_icon_fonts_exclude_list'] ?? array()));
        $include_patterns = $this->normalize_icon_font_pattern_list((array) ($settings['delay_icon_fonts_list'] ?? array()));

        $matched = '';
        if ($this->icon_font_text_matches_patterns($combined, $exclude_patterns, $matched)) {
            $meta['matchedPattern'] = $matched;
            $meta['reason'] = 'excluded';
            return false;
        }

        if ($this->icon_font_text_matches_patterns($combined, $include_patterns, $matched)) {
            $meta['matchedPattern'] = $matched;
            $meta['reason'] = 'user-pattern';
            return true;
        }

        if (empty($settings['delay_icon_fonts_auto_detect'])) {
            return false;
        }

        unset($css_context);
        /*
         * Hidden broad icon-font auto-detection is disabled. The frontend
         * scanner can append detected font family/file fragments into the
         * visible Delay These Fonts / Patterns list.
         */
        return false;
    }

private function split_delayed_icon_font_faces_from_css($css, $source_url, array $settings, &$font_choices = null)
    {
        $css = (string) $css;
        $result = array(
            'body' => $css,
            'delayedCss' => '',
            'delayedCount' => 0,
            'families' => array(),
            'patterns' => array(),
        );

        if ('' === $css || empty($settings['delay_icon_fonts'])) {
            return $result;
        }

        if (false === stripos($css, '@font-face')) {
            return $result;
        }

        $result['body'] = ultracache_css_rewrite_font_face_blocks($css, function ($block, $index, $range) use (&$result, $css, $source_url, $settings, &$font_choices) {
            $block = (string) $block;
            $meta = array();
            if (!$this->should_delay_css_font_face_block($block, $css, $settings, $meta)) {
                return $block;
            }

            $family = isset($meta['family']) ? trim((string) $meta['family']) : '';
            $pattern = isset($meta['matchedPattern']) ? trim((string) $meta['matchedPattern']) : '';
            if ('' !== $family) {
                $result['families'][] = $family;
            }
            if ('' !== $pattern) {
                $result['patterns'][] = $pattern;
            }
            $delayed_block = $this->normalize_protocol_relative_urls_in_css($block, $source_url);
            if (!empty($settings['self_hosted_font_css_optimization']) && false !== stripos($delayed_block, '.ttf')) {
                // 2.56.197: delayed icon-font CSS must also prefer same-path
                // WOFF2/WOFF siblings. The generic inline cleanup is not enough
                // for quoted src() values and multi-source icon font declarations.
                $preferred_delayed_block = $this->rewrite_font_face_ttf_sources_to_preferred_formats($delayed_block, $source_url, $font_choices);
                if (is_string($preferred_delayed_block) && '' !== trim($preferred_delayed_block)) {
                    $delayed_block = $preferred_delayed_block;
                }
            }
            if (!empty($settings['self_hosted_font_css_optimization']) && function_exists('ultracache_optimize_font_face_block')) {
                $delayed_stats = array(
                    'fontDisplayAdded' => 0,
                    'duplicateSrcRemoved' => 0,
                    'ttfSourcesRemoved' => 0,
                    'fontFaceBlocksChanged' => 0,
                );
                $optimized_delayed_block = ultracache_optimize_font_face_block($delayed_block, $delayed_stats);
                if (is_string($optimized_delayed_block) && '' !== trim($optimized_delayed_block)) {
                    $delayed_block = $optimized_delayed_block;
                }
            } elseif (!empty($settings['google_fonts_swap']) || !empty($settings['self_hosted_font_css_optimization'])) {
                $delayed_block = $this->normalize_font_face_display_in_css($delayed_block);
            }

            $result['delayedCount']++;
            foreach ($range['scopes'] as $scope) {
                if (ultracache_css_is_font_delay_scope($scope['header'])) { return $delayed_block; }
            }
            return "\n@media ultracache-delayed-fonts, (scripting: none) {\n" . $delayed_block . "\n}\n";
        }, $source_url, true);

        if (!is_string($result['body'])) {
            $result['body'] = $css;
            return $result;
        }

        if ($result['delayedCount'] > 0) {
            $result['families'] = array_values(array_unique(array_map('strval', $result['families'])));
            $result['patterns'] = array_values(array_unique(array_map('strval', $result['patterns'])));
        }

        return $result;
    }

    /** A failed file operation is incomplete work, not an inapplicable CSS stage. */
    private function css_bundle_io_failure($message, array $stats = array(), $atomic_write = false)
    {
        if ($atomic_write) {
            $error = $this->get_last_atomic_write_error();
            if (!empty($error['message'])) {
                $message .= ' ' . $error['message'] . ' [' . ($error['code'] ?? 'atomic-write') . ']';
            }
        }
        return array('success' => false, 'skipped' => false, 'retryable' => true, 'terminal' => false,
            'failureClass' => 'css-bundle-io', 'message' => $message, 'stats' => $stats);
    }

private function build_frontpage_css_bundle_file($page_url, array $assets, $mode = 'safe', $heartbeat = null, $capture_image_sources = false, &$font_choices = null)
    {
        $run_heartbeat = static function ($stage) use ($heartbeat) {
            if (!is_callable($heartbeat)) {
                return true;
            }
            try {
                return false !== call_user_func($heartbeat, sanitize_key((string) $stage));
            } catch (Throwable $error) {
                unset($error);
                return false;
            }
        };
        $ownership_lost = static function (array $stats) {
            return array(
                'success' => false,
                'skipped' => false,
                'ownershipLost' => true,
                'retryable' => true,
                'terminal' => false,
                'failureClass' => 'ownership-lost',
                'message' => __('Warm-up ownership changed before the CSS bundle result could be committed.', 'ultracache'),
                'stats' => $stats,
            );
        };
        $dir = $this->get_frontpage_css_dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $signature_parts = array();
        $bundle_body = '';
        $bundle_charset = '';
        $bundle_imports = array();
        $used_urls = array();
        $source_details = array();
        $image_sources = $capture_image_sources ? array() : null;
        $image_variants = $capture_image_sources ? array() : null;
        $source_bytes_total = 0;
        $delayed_font_css = '';
        $delayed_font_families = array();
        $delayed_font_patterns = array();
        $settings = $this->get_settings();
        $font_policy = $this->get_font_optimization_policy($settings);
        $stats = array(
            'bundled' => 0,
            'skipped' => 0,
            'unresolved' => 0,
            'delayedFontFaceBlocks' => 0,
            'delayedFontFamilies' => array(),
            'delayedFontPatterns' => array(),
            'cssImageUrlsScanned' => 0,
            'cssImageUrlsRewritten' => 0,
            'cssImageUrlsImageSet' => 0,
            'cssImageUrlsSkipped' => 0,
            'fontDisplayAdded' => 0,
            'fontFaceBlocksScanned' => 0,
        );

        foreach ($assets as $asset) {
            $path = (string) ($asset['path'] ?? '');
            $url = (string) ($asset['url'] ?? '');
            $media = strtolower(trim((string) ($asset['media'] ?? '')));
            $is_inline = 'inline' === ($asset['kind'] ?? '');
            $source = isset($asset['bundleSource']) && is_array($asset['bundleSource']) ? $asset['bundleSource'] : array();
            $captured = isset($source['css']) && is_string($source['css']);
            if ('' === $url || (!$is_inline && ('' === $path || (!$captured && !is_readable($path))))) {
                return $this->css_bundle_io_failure(__('A stylesheet could not be read.', 'ultracache'), $stats);
            }

            $css = $captured ? $source['css'] : ($is_inline ? (string) $asset['inlineCss'] : ultracache_guarded_asset_file_get_contents($path, 'css', 'frontpage_css_bundle_asset', false));
            if (!is_string($css)) {
                return $this->css_bundle_io_failure(__('A stylesheet could not be read.', 'ultracache'), $stats);
            }
            if ('' === $css) {
                $stats['skipped']++;
                continue;
            }

            $original_bytes = strlen($css);
            $source_label = $this->get_css_bundle_source_label($url, $is_inline);
            $signature_parts[] = $is_inline ? 'inline|' . $source_label . '|' . $media . '|' . hash('sha256', $css)
                : $url . '|' . (string) ($captured ? $source['mtime'] : ultracache_safe_filemtime($path, 'frontpage_css_bundle_signature')) . '|' . $media . '|' . hash('sha256', $css);
            $prepared_css = $captured && isset($source['prepared']) && is_array($source['prepared']) && $source['media'] === $media
                ? $source['prepared'] : $this->prepare_css_asset_for_bundle($css, $url, $media, true, $font_choices);
            if (!empty($used_urls) && !empty($prepared_css['imports'])) {
                $prepared_css['eligible'] = false;
                $prepared_css['failureReason'] = 'late-stylesheet-import-order';
            }
            if (empty($prepared_css['eligible'])) {
                $failure_reason = isset($prepared_css['failureReason']) ? sanitize_key((string) $prepared_css['failureReason']) : 'unsupported-css-semantics';
                return array(
                    'success' => false,
                    'skipped' => true,
                    'semanticRejected' => true,
                    'failureClass' => $failure_reason,
                    'message' => __('A stylesheet was excluded because its media, import, or charset semantics could not be preserved in a bundle.', 'ultracache'),
                    'stats' => $stats,
                    'sourceUrls' => array_values(array_unique(array_map('strval', array_merge($used_urls, array($url))))),
                );
            }
            $prepared_body = isset($prepared_css['body']) ? (string) $prepared_css['body'] : '';
            $css_image_stats = array();
            $prepared_body = $this->rewrite_stylesheet_css_image_urls_for_media_optimization($prepared_body, $url, $css_image_stats, $image_sources, $image_variants);
            foreach (array('cssImageUrlsScanned', 'cssImageUrlsRewritten', 'cssImageUrlsImageSet', 'cssImageUrlsSkipped') as $css_image_stat_key) {
                $stats[$css_image_stat_key] = max(0, (int) ($stats[$css_image_stat_key] ?? 0)) + max(0, (int) ($css_image_stats[$css_image_stat_key] ?? 0));
            }
            $font_display_stats = array();
            if (!empty($font_policy['bundle_font_display'])) {
                $prepared_body = $this->normalize_font_face_display_in_css($prepared_body, $font_display_stats, null, $url);
                $stats['fontDisplayAdded'] += max(0, (int) ($font_display_stats['fontDisplayAdded'] ?? 0));
                $stats['fontFaceBlocksScanned'] += max(0, (int) ($font_display_stats['fontFaceBlocksScanned'] ?? 0));
            }
            $font_split = !empty($font_policy['delay_icon_fonts']) ? $this->split_delayed_icon_font_faces_from_css($prepared_body, $url, $settings, $font_choices) : array('body' => $prepared_body, 'delayedCss' => '', 'delayedCount' => 0, 'families' => array(), 'patterns' => array());
            if (!empty($font_split['delayedCount'])) {
                $prepared_body = (string) ($font_split['body'] ?? $prepared_body);
                $delayed_font_css .= "\n" . (string) ($font_split['delayedCss'] ?? '');
                $delayed_font_families = array_values(array_unique(array_merge($delayed_font_families, (array) ($font_split['families'] ?? array()))));
                $delayed_font_patterns = array_values(array_unique(array_merge($delayed_font_patterns, (array) ($font_split['patterns'] ?? array()))));
                $stats['delayedFontFaceBlocks'] += max(0, (int) ($font_split['delayedCount'] ?? 0));
            }
            $source_bytes_total += $original_bytes;
            $source_details[] = array(
                'url' => $url,
                'bytes' => $original_bytes,
                'preparedBytes' => strlen($prepared_body),
                'type' => $is_inline ? 'inline-css' : $this->get_css_bundle_source_type($url),
                'media' => $media,
                'delayedFontFaceBlocks' => max(0, (int) ($font_split['delayedCount'] ?? 0)),
                'cssImageUrlsScanned' => max(0, (int) ($css_image_stats['cssImageUrlsScanned'] ?? 0)),
                'cssImageUrlsRewritten' => max(0, (int) ($css_image_stats['cssImageUrlsRewritten'] ?? 0)),
                'cssImageUrlsImageSet' => max(0, (int) ($css_image_stats['cssImageUrlsImageSet'] ?? 0)),
                'cssImageUrlsSkipped' => max(0, (int) ($css_image_stats['cssImageUrlsSkipped'] ?? 0)),
            );
            if ('' === $bundle_charset && !empty($prepared_css['charset'])) {
                $bundle_charset = (string) $prepared_css['charset'];
            }
            foreach ((array) ($prepared_css['imports'] ?? array()) as $import_rule) {
                $import_rule = trim((string) $import_rule);
                if ('' === $import_rule) {
                    continue;
                }
                $bundle_imports[] = $import_rule;
            }

            $bundle_body .= "
/* UltraCache CSS Bundle Source: " . $source_label . " */
";
            if ('' !== $media && 'all' !== $media && $this->is_css_bundle_media_wrapper_safe($media)) {
                $bundle_body .= "@media " . $media . " {\n" . $prepared_body . "\n}\n";
            } else {
                $bundle_body .= $prepared_body . "
";
            }
            if (!$is_inline) { $used_urls[] = $url; }
            $stats['bundled']++;
        }

        if ($stats['bundled'] < 1 || '' === trim($bundle_body)) {
            return array(
                'success' => false,
                'skipped' => true,
                'message' => __('Not enough non-empty stylesheets were eligible for bundling.', 'ultracache'),
                'stats' => $stats,
                'sourceUrls' => array_values(array_unique(array_map('strval', $used_urls))),
            );
        }

        $bundle_prelude = '';
        if ('' !== trim($bundle_charset)) {
            $bundle_prelude .= trim($bundle_charset) . "
";
        }
        if (!empty($bundle_imports)) {
            $bundle_prelude .= implode("
", $bundle_imports) . "

";
        }

        $mode = in_array((string) $mode, array('safe', 'aggressive', 'full', 'leftover'), true) ? (string) $mode : 'safe';
        $bundle_content = trim($bundle_prelude . trim($bundle_body)) . "
";
        // Each source was normalized before its font split; concatenation adds no font descriptors.
        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $bundle_content = trim(ultracache_strip_source_mapping_url_comments($bundle_content)) . "
";
        }
        $bundle_content = $this->minify_css_if_enabled($bundle_content, $used_urls ?? array());
        $content_hash = md5($bundle_content);
        $signature = md5($mode . '|' . implode('||', $signature_parts) . '|' . $content_hash);
        $filename = 'bundle-' . $mode . '-' . $signature . '.css';
        $file = $dir . $filename;
        clearstatcache(true, $file);
        $existing_hash = (is_readable($file) && filesize($file) > 0) ? md5_file($file) : '';
        if ($existing_hash !== $content_hash) {
            if (!$run_heartbeat('css-bundle-file-commit-before')) {
                return $ownership_lost($stats);
            }
            if (!$this->write_cache_variant_atomically($file, $bundle_content)) {
                return $this->css_bundle_io_failure(__('Could not write the generated CSS bundle file.', 'ultracache'), $stats, true);
            }
        }
        clearstatcache(true, $file);
        $verified_hash = (is_readable($file) && filesize($file) > 0) ? md5_file($file) : '';
        if ($verified_hash !== $content_hash) {
            return $this->css_bundle_io_failure(__('Generated CSS bundle file failed verification.', 'ultracache'), $stats);
        }

        $delayed_font_file = '';
        $delayed_font_url = '';
        $delayed_font_bytes = 0;
        if ('' !== trim($delayed_font_css)) {
            $delayed_font_content = trim($delayed_font_css) . "\n";
            if (function_exists('ultracache_strip_source_mapping_url_comments')) {
                $delayed_font_content = trim(ultracache_strip_source_mapping_url_comments($delayed_font_content)) . "\n";
            }
            if (false !== stripos($delayed_font_content, '.ttf')) {
                $delayed_font_content = $this->rewrite_font_face_ttf_sources_to_preferred_formats($delayed_font_content, home_url('/'), $font_choices);
                $delayed_font_content = trim((string) $delayed_font_content) . "\n";
            }
            $delayed_font_display_stats = array();
            if (!empty($font_policy['bundle_font_display'])) {
                $delayed_font_content = $this->normalize_font_face_display_in_css($delayed_font_content, $delayed_font_display_stats);
                $stats['fontDisplayAdded'] += max(0, (int) ($delayed_font_display_stats['fontDisplayAdded'] ?? 0));
                $stats['fontFaceBlocksScanned'] += max(0, (int) ($delayed_font_display_stats['fontFaceBlocksScanned'] ?? 0));
            }
            $delayed_font_hash = md5($delayed_font_content);
            $delayed_font_filename = 'bundle-' . $mode . '-' . $signature . '-delayed-fonts.css';
            $delayed_font_file = $dir . $delayed_font_filename;
            clearstatcache(true, $delayed_font_file);
            $existing_delayed_hash = (is_readable($delayed_font_file) && filesize($delayed_font_file) > 0) ? md5_file($delayed_font_file) : '';
            if ($existing_delayed_hash !== $delayed_font_hash) {
                if (!$run_heartbeat('css-delayed-font-file-commit-before')) {
                    return $ownership_lost($stats);
                }
                if (!$this->write_cache_variant_atomically($delayed_font_file, $delayed_font_content)) {
                    return $this->css_bundle_io_failure(__('Could not write the delayed icon-font CSS companion file.', 'ultracache'), $stats, true);
                }
            }
            clearstatcache(true, $delayed_font_file);
            $verified_delayed_hash = (is_readable($delayed_font_file) && filesize($delayed_font_file) > 0) ? md5_file($delayed_font_file) : '';
            if ($verified_delayed_hash !== $delayed_font_hash) {
                return $this->css_bundle_io_failure(__('Delayed icon-font CSS companion file failed verification.', 'ultracache'), $stats);
            }
            $delayed_font_bytes = (int) filesize($delayed_font_file);
            $delayed_font_url = ultracache_generated_asset_url('css-bundles', $delayed_font_filename);
            $delayed_font_url = $this->normalize_public_resource_url($delayed_font_url);
        }

        $stats['delayedFontFamilies'] = array_values(array_unique(array_map('strval', $delayed_font_families)));
        $stats['delayedFontPatterns'] = array_values(array_unique(array_map('strval', $delayed_font_patterns)));

        $message = 'Prepared ' . $mode . ' CSS bundle.';
        if (!empty($bundle_imports)) {
            $message .= ' Hoisted ' . count($bundle_imports) . ' @import rule(s).';
        }
        if ($stats['delayedFontFaceBlocks'] > 0) {
            $message .= ' Delayed ' . (int) $stats['delayedFontFaceBlocks'] . ' icon font-face block(s).';
        }
        if (!empty($stats['cssImageUrlsRewritten'])) {
            $message .= ' Rewrote ' . (int) $stats['cssImageUrlsRewritten'] . ' CSS background image URL(s).';
        }
        if ($stats['skipped'] > 0) {
            $message .= ' Skipped ' . (int) $stats['skipped'] . ' empty stylesheet(s).';
        }

        $bundle_url = ultracache_generated_asset_url('css-bundles', $filename);
        $bundle_url = $this->normalize_public_resource_url($bundle_url);

        return array(
            'success' => true,
            'file' => $file,
            'url' => $bundle_url,
            'message' => $message,
            'stats' => $stats,
            'mode' => $mode,
            'signature' => $signature,
            'contentHash' => $content_hash,
            'delayedFontFile' => $delayed_font_file,
            'delayedFontUrl' => $delayed_font_url,
            'delayedFontBytes' => $delayed_font_bytes,
            'delayedFontFaceBlocks' => (int) ($stats['delayedFontFaceBlocks'] ?? 0),
            'delayedFontFamilies' => (array) ($stats['delayedFontFamilies'] ?? array()),
            'delayedFontPatterns' => (array) ($stats['delayedFontPatterns'] ?? array()),
            'sourceUrls' => array_values(array_unique(array_map('strval', $used_urls))),
            'sourceDetails' => $this->normalize_css_bundle_source_details($source_details),
            'imageSourceFingerprints' => is_array($image_sources) ? array_values($image_sources) : array(),
            'imageVariantUrls' => is_array($image_variants) ? $image_variants : array(),
            'sourceBytesTotal' => (int) $source_bytes_total,
        );
    }

private function rewrite_stylesheet_css_image_urls_for_media_optimization($css, $source_url, array &$stats = array(), &$image_sources = null, &$image_variants = null)
    {
        $css = (string) $css;
        if ('' === $css || (false === stripos($css, 'url(') && false === stripos($css, 'image-set'))) {
            return $css;
        }

        if (!class_exists('Ultra_Cache_Media_Converter') || !method_exists('Ultra_Cache_Media_Converter', 'get_instance')) {
            return $css;
        }

        $converter = Ultra_Cache_Media_Converter::get_instance();
        if (!is_object($converter) || !method_exists($converter, 'rewrite_css_image_urls_for_stylesheet')) {
            return $css;
        }

        $media_stats = array();
        $capture_source = is_array($image_sources) ? function ($url) use (&$image_sources) {
            if (isset($image_sources[$url])) { return $image_sources[$url]; }
            $snapshot = $this->ultracache_build_frontpage_css_source_fingerprint($url);
            // Keep an unresolved dependency visible so it cannot become a reusable manifest.
            return $snapshot ?: array('url' => $url);
        } : null;
        try {
            $rewritten = $converter->rewrite_css_image_urls_for_stylesheet($css, (string) $source_url, $media_stats, $capture_source);
        } catch (\Throwable $e) {
            return $css;
        }

        if (is_array($image_variants)) {
            $image_variants = array_replace($image_variants, (array) ($media_stats['imageVariantUrls'] ?? array()));
        }
        if (is_array($image_sources)) {
            foreach ((array) ($media_stats['imageSourceFingerprints'] ?? array()) as $snapshot) {
                $url = $snapshot['url'];
                // A source which changed within this build has no single captured version.
                $image_sources[$url] = isset($image_sources[$url]) && $image_sources[$url] !== $snapshot
                    ? array('url' => $url) : $snapshot;
            }
        }
        if (is_array($media_stats)) {
            foreach (array('cssImageUrlsScanned', 'cssImageUrlsRewritten', 'cssImageUrlsImageSet', 'cssImageUrlsSkipped') as $key) {
                $stats[$key] = max(0, (int) ($stats[$key] ?? 0)) + max(0, (int) ($media_stats[$key] ?? 0));
            }
        }

        return is_string($rewritten) && '' !== $rewritten ? $rewritten : $css;
    }

/** Ignore comments and quoted CSS text when locating actual syntax tokens. */
private function get_css_bundle_literal_skip_pattern()
    {
        return <<<'REGEX'
(?:"(?:[^"\\]++|\\.)*+"|'(?:[^'\\]++|\\.)*+'|/\*[\s\S]*?\*/)(*SKIP)(*F)|
REGEX;
    }

private function get_css_bundle_url_token_pattern()
    {
        $token = <<<'REGEX'
url\(\s*("(?:[^"\\]++|\\.)*+"|'(?:[^'\\]++|\\.)*+'|(?:[^\\\s()'\"]++|\\.)++)\s*\)
REGEX;
        return '~' . $this->get_css_bundle_literal_skip_pattern() . $token . '~is';
    }

private function get_css_bundle_import_pattern()
    {
        return '~' . $this->get_css_bundle_literal_skip_pattern() . <<<'REGEX'
@import\s+(?:url\(\s*"((?:[^"\\]++|\\.)++)"\s*\)|url\(\s*'((?:[^'\\]++|\\.)++)'\s*\)|url\(\s*((?:[^\\\s()'"]++|\\.)++)\s*\)|"((?:[^"\\]++|\\.)++)"|'((?:[^'\\]++|\\.)++)')([^;]*);~is
REGEX;
    }

private function prepare_css_asset_for_bundle($css, $source_url, $link_media = '', $normalize_font_display = true, &$font_choices = null)
    {
        $css = (string) $css;
        $link_media = trim((string) $link_media);
        $result = array(
            'body' => '',
            'imports' => array(),
            'charset' => '',
            'charsetName' => '',
            'eligible' => true,
            'failureReason' => '',
        );
        if ('' === $css) {
            return $result;
        }

        $tokenization_failure = static fn() => array_merge($result, array('eligible' => false, 'failureReason' => 'css-tokenization-failed'));
        $namespace = preg_match('~' . $this->get_css_bundle_literal_skip_pattern() . '@namespace\b~is', $css);
        if (false === $namespace) { return $tokenization_failure(); }
        if ($namespace) {
            $result['eligible'] = false;
            $result['failureReason'] = 'stylesheet-namespace-scope';
            return $result;
        }

        if ('' !== $link_media && 'all' !== strtolower($link_media) && !$this->is_css_bundle_media_wrapper_safe($link_media)) {
            $result['eligible'] = false;
            $result['failureReason'] = 'unsupported-link-media';
            return $result;
        }

        $css = preg_replace('/^\xEF\xBB\xBF/', '', $css);
        $comments = array();
        $masked_css = preg_replace_callback('/\/\*[\s\S]*?\*\//', function ($matches) use (&$comments) {
            $key = '___ULTRACACHE_CSS_COMMENT_' . count($comments) . '___';
            $comments[$key] = (string) $matches[0];
            return $key;
        }, $css);
        if (!is_string($masked_css)) { return $tokenization_failure(); }

        $charset_names = array();
        $masked_css = preg_replace_callback('~' . $this->get_css_bundle_literal_skip_pattern() . '@charset\s+(["\'])([^"\']+)\1\s*;~is', function ($matches) use (&$charset_names) {
            $normalized = $this->normalize_css_bundle_charset_name((string) ($matches[2] ?? ''));
            if ('' !== $normalized) {
                $charset_names[$normalized] = true;
            }
            return "\n";
        }, $masked_css);
        if (!is_string($masked_css)) { return $tokenization_failure(); }

        if (!empty($charset_names)) {
            $declared_charsets = array_keys($charset_names);
            if (1 !== count($declared_charsets) || 'utf-8' !== (string) $declared_charsets[0]) {
                $result['eligible'] = false;
                $result['failureReason'] = 'unsupported-charset';
                return $result;
            }
            $result['charsetName'] = 'utf-8';
            $result['charset'] = '@charset "UTF-8";';
        }

        $imports = array();
        $eligible = true;
        $failure_reason = '';
        $import_pattern = $this->get_css_bundle_import_pattern();
        if (false === preg_match_all($import_pattern, $masked_css, $import_matches, PREG_OFFSET_CAPTURE)) { return $tokenization_failure(); }
        $import_cursor = 0;
        foreach ((array) ($import_matches[0] ?? array()) as $import_match) {
            $preamble = substr($masked_css, $import_cursor, $import_match[1] - $import_cursor);
            $preamble = str_replace(array_keys($comments), '', $preamble);
            if ('' !== trim($preamble)) {
                // Layer order statements and body rules must never be crossed by import hoisting.
                $result['eligible'] = false;
                $result['failureReason'] = 'css-import-preamble-order';
                return $result;
            }
            $import_cursor = $import_match[1] + strlen($import_match[0]);
        }
        $masked_css = preg_replace_callback($import_pattern, function ($matches) use (&$imports, &$eligible, &$failure_reason, $source_url, $link_media, &$font_choices) {
            $import_url = '';
            for ($i = 1; $i <= 5; $i++) {
                if (isset($matches[$i]) && '' !== trim((string) $matches[$i])) {
                    $import_url = trim((string) $matches[$i]);
                    break;
                }
            }
            $suffix = isset($matches[6]) ? trim((string) $matches[6]) : '';
            $prepared_import = $this->prepare_css_import_rule_for_bundle($import_url, $suffix, (string) $matches[0], $source_url, $link_media, $font_choices);
            if (empty($prepared_import['eligible'])) {
                $eligible = false;
                if ('' === $failure_reason) {
                    $failure_reason = isset($prepared_import['failureReason']) ? (string) $prepared_import['failureReason'] : 'unsupported-import';
                }
                return "\n";
            }
            $rewritten = isset($prepared_import['rule']) ? trim((string) $prepared_import['rule']) : '';
            if ('' !== $rewritten) {
                $imports[] = $rewritten;
            }
            return "\n";
        }, $masked_css);
        if (!is_string($masked_css)) { return $tokenization_failure(); }

        if (!$eligible) {
            $result['eligible'] = false;
            $result['failureReason'] = '' !== $failure_reason ? $failure_reason : 'unsupported-import';
            return $result;
        }

        if (!empty($comments)) {
            $masked_css = strtr($masked_css, $comments);
        }

        $body = $this->rewrite_frontpage_css_urls_for_bundle($masked_css, $source_url, $normalize_font_display, $font_choices);
        if (!is_string($body)) { return $tokenization_failure(); }
        $result['body'] = $body;
        $result['imports'] = $imports;
        return $result;
    }

private function normalize_css_bundle_charset_name($charset)
    {
        $charset = strtolower(trim((string) $charset));
        $charset = str_replace('_', '-', $charset);
        $charset = preg_replace('/\s+/', '', $charset);
        if (!is_string($charset) || '' === $charset) {
            return '';
        }

        if (in_array($charset, array('utf8', 'utf-8', 'unicode-1-1-utf-8'), true)) {
            return 'utf-8';
        }

        return $charset;
    }

private function normalize_css_bundle_media_condition($media)
    {
        $media = strtolower(trim((string) $media));
        $media = preg_replace('/\s+/', ' ', $media);
        return is_string($media) ? $media : '';
    }

private function consume_css_import_function_qualifier($suffix, $keyword)
    {
        $suffix = ltrim((string) $suffix);
        $keyword = strtolower(trim((string) $keyword));
        if ('' === $suffix || '' === $keyword || 0 !== stripos($suffix, $keyword)) {
            return array('matched' => false, 'token' => '', 'remainder' => $suffix);
        }

        $length = strlen($keyword);
        $next = substr($suffix, $length, 1);
        if ('' !== $next && !preg_match('/[\s(]/', $next)) {
            return array('matched' => false, 'token' => '', 'remainder' => $suffix);
        }

        $cursor = $length;
        while (isset($suffix[$cursor]) && preg_match('/\s/', $suffix[$cursor])) {
            $cursor++;
        }

        if (!isset($suffix[$cursor]) || '(' !== $suffix[$cursor]) {
            if ('layer' === $keyword) {
                return array(
                    'matched' => true,
                    'token' => trim(substr($suffix, 0, $length)),
                    'remainder' => ltrim(substr($suffix, $length)),
                );
            }
            return array('matched' => false, 'token' => '', 'remainder' => $suffix);
        }

        $depth = 0;
        $quote = '';
        $escaped = false;
        $total = strlen($suffix);
        for ($i = $cursor; $i < $total; $i++) {
            $char = $suffix[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ('\\' === $char) {
                $escaped = true;
                continue;
            }
            if ('' !== $quote) {
                if ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ('"' === $char || "'" === $char) {
                $quote = $char;
                continue;
            }
            if ('(' === $char) {
                $depth++;
            } elseif (')' === $char) {
                $depth--;
                if (0 === $depth) {
                    return array(
                        'matched' => true,
                        'token' => trim(substr($suffix, 0, $i + 1)),
                        'remainder' => ltrim(substr($suffix, $i + 1)),
                    );
                }
            }
        }

        return array('matched' => false, 'token' => '', 'remainder' => $suffix);
    }

private function split_css_import_suffix_for_bundle($suffix)
    {
        $remaining = trim((string) $suffix);
        $qualifiers = array();
        foreach (array('layer', 'supports') as $keyword) {
            $consumed = $this->consume_css_import_function_qualifier($remaining, $keyword);
            if (!empty($consumed['matched'])) {
                $qualifiers[] = trim((string) ($consumed['token'] ?? ''));
                $remaining = trim((string) ($consumed['remainder'] ?? ''));
            }
        }

        return array(
            'qualifiers' => array_values(array_filter($qualifiers, static function ($value) {
                return '' !== trim((string) $value);
            })),
            'media' => $remaining,
        );
    }

private function prepare_css_import_rule_for_bundle($import_url, $suffix, $fallback_rule, $source_url, $link_media = '', &$font_choices = null)
    {
        $choice_args = array($import_url, $suffix, $fallback_rule, $source_url, $link_media);
        $choice_key = hash('sha256', serialize($choice_args));
        if (is_array($font_choices) && isset($font_choices['imports'][$choice_key])) {
            return $font_choices['imports'][$choice_key]['result'];
        }
        $import_url = $this->runtime_font_css_decode_url(trim((string) $import_url));
        $suffix = trim((string) $suffix);
        $link_media = trim((string) $link_media);
        if ('all' === strtolower($link_media)) {
            $link_media = '';
        }
        if ('' === $import_url) {
            return array('eligible' => false, 'rule' => '', 'failureReason' => 'invalid-import-url');
        }

        $parts = $this->split_css_import_suffix_for_bundle($suffix);
        $qualifiers = isset($parts['qualifiers']) && is_array($parts['qualifiers']) ? $parts['qualifiers'] : array();
        $import_media = isset($parts['media']) ? trim((string) $parts['media']) : '';
        if ('' !== $link_media && '' !== $import_media
            && $this->normalize_css_bundle_media_condition($link_media) !== $this->normalize_css_bundle_media_condition($import_media)) {
            return array('eligible' => false, 'rule' => '', 'failureReason' => 'import-media-intersection-unsupported');
        }

        $effective_media = '' !== $import_media ? $import_media : $link_media;
        $effective_suffix_parts = $qualifiers;
        if ('' !== $effective_media) {
            $effective_suffix_parts[] = $effective_media;
        }
        $effective_suffix = trim(implode(' ', $effective_suffix_parts));

        $lower = strtolower($import_url);
        foreach (array('data:', 'blob:', 'about:', 'javascript:', '#') as $prefix) {
            if (0 === strpos($lower, $prefix)) {
                if ('' === $link_media && $effective_suffix === $suffix) {
                    return array('eligible' => true, 'rule' => trim((string) $fallback_rule), 'failureReason' => '');
                }
                return array('eligible' => false, 'rule' => '', 'failureReason' => 'unsupported-import-url');
            }
        }

        $absolute = $this->absolutize_decoded_css_bundle_url($import_url, $source_url);
        if ('' === $absolute) {
            return array('eligible' => false, 'rule' => '', 'failureReason' => 'unresolved-import-url');
        }

        $rule = '@import url("' . esc_url_raw($absolute) . '")' . ('' !== $effective_suffix ? ' ' . $effective_suffix : '') . ';';
        if (false !== stripos($absolute, 'fonts.googleapis.com') && method_exists($this, 'rewrite_google_fonts_imports_in_css')) {
            $google_import_stats = array();
            $rewritten_rule = $this->rewrite_google_fonts_imports_in_css($rule, $source_url, $google_import_stats);
            if (is_string($rewritten_rule) && '' !== $rewritten_rule) {
                $rule = trim($rewritten_rule);
            }
        }

        $result = array('eligible' => true, 'rule' => $rule, 'failureReason' => '');
        if (is_array($font_choices) && false !== stripos($absolute, 'fonts.googleapis.com')) {
            $font_choices['imports'][$choice_key] = array('args' => $choice_args, 'result' => $result);
        }
        return $result;
    }

/** Resolve a decoded CSS URL, preserving URI characters that the generic quote trimmer removes. */
private function absolutize_decoded_css_bundle_url($url, $source_url)
    {
        $url = trim(str_replace(array("\t", "\r", "\n"), '', (string) $url), "\x00..\x20");
        $url = str_replace('\\', '/', $url);
        $url = preg_replace_callback('~[\x00-\x20"<>`{}]~', static function ($match) {
            return rawurlencode($match[0]);
        }, $url);
        return WP_Http::make_absolute_url($url, (string) $source_url !== '' ? $source_url : home_url('/'));
    }

/** Relocate one CSS resource without changing its rule order or font policy. */
private function relocate_css_asset_urls($css, $source_url)
    {
        $css = (string) $css;
        if ('' === $css) {
            return '';
        }

        // Use the same lexical spans as image rewriting: unknown functions,
        // escaped identifiers and displayed strings are not resource URLs.
        foreach (array_reverse(ultracache_css_image_units($css)) as $unit) {
            $reference = $this->runtime_font_css_decode_url($unit['url']);
            if ('' === $reference || preg_match('~^(?:data:|blob:|about:|javascript:|#)~i', $reference)) { continue; }
            $absolute = $this->absolutize_decoded_css_bundle_url($reference, $source_url);
            if ('' === $absolute) { continue; }
            $local = $this->normalize_google_fonts_cache_url_for_css($absolute);
            $url = esc_url_raw('' !== $local ? $local : $absolute);
            $original = substr($css, $unit['start'], $unit['length']);
            if (in_array($original[0], array('"', "'"), true)) {
                $replacement = '"' . $url . '"' . substr($original, ultracache_css_image_token_end($original, 0));
            } else {
                $end = ultracache_css_image_token_end($original, strpos($original, '('));
                $replacement = 'url("' . $url . '")' . substr($original, $end);
            }
            $css = substr_replace($css, $replacement, $unit['start'], $unit['length']);
        }

        if (false !== stripos($css, '@import')) {
            // url() imports were handled above. Quoted imports also need an
            // absolute base when the intact stylesheet moves directories.
            $css = preg_replace_callback($this->get_css_bundle_import_pattern(), function ($matches) use ($source_url) {
                $reference = isset($matches[4]) && '' !== $matches[4] ? $matches[4] : ($matches[5] ?? '');
                if ('' === $reference) { return $matches[0]; }
                $reference = $this->runtime_font_css_decode_url($reference);
                if (preg_match('~^(?:data:|blob:|about:|javascript:|#)~i', $reference)) { return $matches[0]; }
                $absolute = $this->absolutize_decoded_css_bundle_url($reference, $source_url);
                return '' === $absolute ? $matches[0] : '@import url("' . esc_url_raw($absolute) . '")' . ($matches[6] ?? '') . ';';
            }, $css);
        }
        return $css;
    }

private function rewrite_frontpage_css_urls_for_bundle($css, $source_url, $normalize_font_display = true, &$font_choices = null)
    {
        $css = $this->relocate_css_asset_urls($css, $source_url);
        if (!is_string($css) || '' === $css) { return $css; }
        $css = $this->normalize_google_fonts_cache_urls_in_css($css);
        $policy = $this->get_font_optimization_policy();

        if (!empty($policy['self_hosted_css'])) {
            $css = $this->rewrite_font_face_ttf_sources_to_preferred_formats($css, $source_url, $font_choices);
        }
        $font_display_stats = null;
        return $normalize_font_display && !empty($policy['bundle_font_display']) ? $this->normalize_font_face_display_in_css($css, $font_display_stats, null, $source_url) : $css;
    }

private function get_leftover_css_bundle_default_stats()
    {
        return array(
            'enabled' => true,
            'success' => false,
            'candidate_count' => 0,
            'run_count' => 0,
            'replaced_link_count' => 0,
            'skipped_protected_count' => 0,
            'skipped_nonlocal_count' => 0,
            'skipped_unreadable_count' => 0,
            'skipped_async_count' => 0,
            'skipped_media_count' => 0,
            'skipped_existing_bundle_count' => 0,
            'skipped_reason' => '',
            'bundle_url' => '',
            'bundle_file' => '',
            'bundle_urls' => array(),
            'bundle_files' => array(),
            'bundle_bytes' => 0,
            'source_bytes_total' => 0,
            'source_urls' => array(),
            'protected_urls' => array(),
        );
    }

private function record_leftover_css_bundle_profile(array $stats)
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }
        $this->store_profile['leftover_css_bundle'] = $stats;
    }

private function get_leftover_css_bundle_candidate_from_tag($tag_html, $page_url, array $settings = array())
    {
        $processor = new WP_HTML_Tag_Processor((string) $tag_html);
        if (!$processor->next_tag('LINK')) { return array('asset' => array(), 'skip' => 'not-stylesheet'); }
        return $this->get_leftover_css_bundle_candidate_from_link_processor($processor, $page_url, $settings);
    }

private function get_leftover_css_bundle_candidate_from_link_processor($processor, $page_url, array $settings = array())
    {
        $rel = is_object($processor) && method_exists($processor, 'get_attribute') ? $processor->get_attribute('rel') : null;
        if (!$this->html_rel_attribute_contains_stylesheet($rel)) {
            return array('asset' => array(), 'skip' => 'not-stylesheet');
        }

        foreach (array('data-ultracache-frontpage-css', 'data-ultracache-page-css-bundle', 'data-ultracache-leftover-css-bundle', 'data-ultracache-async-css') as $attribute) {
            if (null !== $processor->get_attribute($attribute)) {
                return array('asset' => array(), 'skip' => 'existing-bundle');
            }
        }

        if ($this->css_bundle_link_has_load_handler_code($processor)) { return array('asset' => array(), 'skip' => 'async'); }
        if (null !== $processor->get_attribute('disabled')) { return array('asset' => array(), 'skip' => 'async'); }

        $href = $processor->get_attribute('href');
        $href = is_string($href) ? html_entity_decode($href, ENT_QUOTES | ENT_HTML5) : '';
        if ('' === $href) {
            return array('asset' => array(), 'skip' => 'unresolved');
        }

        $media = $processor->get_attribute('media');
        $media = strtolower(trim(is_string($media) ? $media : ''));
        if (!$this->is_homepage_css_bundle_allowed_media($media, 'leftover')) {
            return array('asset' => array(), 'skip' => 'media');
        }

        $absolute_url = $this->absolutize_public_resource_url($href, '' !== (string) $page_url ? (string) $page_url : home_url('/'));
        if ('' === $absolute_url) {
            return array('asset' => array(), 'skip' => 'unresolved');
        }

        if ($this->should_async_external_css_win_bundle_for_url($absolute_url)) {
            return array('asset' => array(), 'skip' => 'external-css-async-wins-bundle', 'url' => $absolute_url, 'reason' => 'external_css_async_wins_bundle');
        }

        if ($this->should_exclude_stylesheet_url_by_fragments($absolute_url, $this->get_homepage_css_bundle_exclude_fragments())) {
            return array('asset' => array(), 'skip' => 'protected', 'url' => $absolute_url, 'reason' => __('CSS Bundle Exclusions matched', 'ultracache'));
        }

        $tag_context = $this->get_leftover_css_bundle_link_context_from_processor($processor);
        $slider_fragment = !empty($settings['slider_safe_mode']) ? $this->get_matching_fragment('', $absolute_url, $tag_context, $this->get_slider_hero_protected_fragments()) : '';
        if ('' !== $slider_fragment) {
            return array('asset' => array(), 'skip' => 'protected', 'url' => $absolute_url, 'reason' => sprintf(
                /* translators: %s: matched slider/hero stylesheet fragment. */
                __('slider/hero stylesheet fragment: %s', 'ultracache'),
                $slider_fragment
            ));
        }

        $host = (string) wp_parse_url($absolute_url, PHP_URL_HOST);
        if ('' === $host || (function_exists('ultracache_is_local_site_url') && !ultracache_is_local_site_url($absolute_url))) {
            return array('asset' => array(), 'skip' => 'nonlocal');
        }
        if (!function_exists('ultracache_is_local_site_url')) {
            $home_host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            if ('' === $home_host || strtolower($host) !== strtolower($home_host)) {
                return array('asset' => array(), 'skip' => 'nonlocal');
            }
        }

        $path = (string) wp_parse_url($absolute_url, PHP_URL_PATH);
        if ('' === $path || '.css' !== strtolower(substr($path, -4))) {
            return array('asset' => array(), 'skip' => 'nonlocal');
        }
        if ($this->is_ultracache_generated_css_output_url($absolute_url)) {
            return array('asset' => array(), 'skip' => 'ultracache-generated-css');
        }

        $local_path = $this->resolve_local_path_from_public_url($absolute_url);
        if ('' === $local_path || !is_readable($local_path)) {
            return array('asset' => array(), 'skip' => 'unreadable', 'url' => $absolute_url);
        }

        $verified_css = null;
        if (null !== $processor->get_attribute('integrity')
            && (!$this->replace_local_font_stylesheet_link($processor, array('css_url' => $absolute_url, 'file' => $local_path), $verified_css)
                || false === $verified_css)) { return array('asset' => array(), 'skip' => 'integrity', 'url' => $absolute_url); }

        return array(
            'asset' => array(
                'url' => $absolute_url,
                'path' => $local_path,
                'media' => $media,
                'integritySourceCss' => $verified_css,
            ),
            'skip' => '',
        );
    }

private function get_leftover_css_bundle_link_context_from_processor($processor)
    {
        if (!is_object($processor) || !method_exists($processor, 'get_attribute')) {
            return '';
        }

        $parts = array();
        foreach (array('id', 'class', 'href', 'media', 'data-ultracache-css-role') as $attribute) {
            $value = $processor->get_attribute($attribute);
            if (is_string($value) && '' !== $value) {
                $parts[] = $attribute . '=' . $value;
            }
        }

        return implode(' ', $parts);
    }

private function get_font_mix_css_bundle_default_stats()
    {
        return array(
            'enabled' => true,
            'success' => false,
            'candidate_count' => 0,
            'run_count' => 0,
            'replaced_link_count' => 0,
            'skipped_nonlocal_count' => 0,
            'skipped_unreadable_count' => 0,
            'skipped_async_count' => 0,
            'skipped_media_count' => 0,
            'skipped_existing_bundle_count' => 0,
            'skipped_excluded_count' => 0,
            'skipped_reason' => '',
            'bundle_url' => '',
            'bundle_file' => '',
            'bundle_urls' => array(),
            'bundle_files' => array(),
            'delayed_font_url' => '',
            'delayed_font_file' => '',
            'delayed_font_urls' => array(),
            'delayed_font_files' => array(),
            'delayed_font_bytes' => 0,
            'delayed_font_face_blocks' => 0,
            'bundle_bytes' => 0,
            'source_bytes_total' => 0,
            'source_urls' => array(),
            'source_details' => array(),
        );
    }

private function record_font_mix_css_bundle_profile(array $stats)
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }
        $this->store_profile['font_mix_css_bundle'] = $stats;
    }

private function get_font_mix_css_bundle_candidate_from_link_processor($processor, $page_url)
    {
        $rel = is_object($processor) && method_exists($processor, 'get_attribute') ? $processor->get_attribute('rel') : null;
        if (!$this->html_rel_attribute_contains_stylesheet($rel)) {
            return array('asset' => array(), 'skip' => 'not-stylesheet');
        }

        foreach (array('data-ultracache-frontpage-css', 'data-ultracache-page-css-bundle', 'data-ultracache-leftover-css-bundle', 'data-ultracache-font-mix-css-bundle', 'data-ultracache-async-css') as $attribute) {
            if (null !== $processor->get_attribute($attribute)) {
                return array('asset' => array(), 'skip' => 'existing-bundle');
            }
        }

        if ($this->css_bundle_link_has_load_handler_code($processor)) { return array('asset' => array(), 'skip' => 'async'); }
        if (null !== $processor->get_attribute('disabled')) { return array('asset' => array(), 'skip' => 'async'); }

        $href = $processor->get_attribute('href');
        $href = is_string($href) ? html_entity_decode($href, ENT_QUOTES | ENT_HTML5) : '';
        if ('' === $href) {
            return array('asset' => array(), 'skip' => 'unresolved');
        }

        $media = $processor->get_attribute('media');
        $media = strtolower(trim(is_string($media) ? $media : ''));
        if (!$this->is_homepage_css_bundle_allowed_media($media, 'leftover')) {
            return array('asset' => array(), 'skip' => 'media');
        }

        $absolute_url = $this->absolutize_public_resource_url($href, '' !== (string) $page_url ? (string) $page_url : home_url('/'));
        if ('' === $absolute_url) {
            return array('asset' => array(), 'skip' => 'unresolved');
        }

        $url_path = strtolower((string) wp_parse_url($absolute_url, PHP_URL_PATH));
        $original_source = '1' === $processor->get_attribute('data-ultracache-font-mix-source')
            && '.css' === substr($url_path, -4);
        if (!$original_source && !$this->is_font_mix_css_bundle_source_url_path($url_path)) {
            return array('asset' => array(), 'skip' => 'not-font-mix');
        }

        // The public href has already been optimized. Apply the user's exclusions
        // to both that href and the actual source rewritten in this response.
        $exclusions = $this->get_homepage_css_bundle_exclude_fragments();
        $excluded = $this->should_exclude_stylesheet_url_by_fragments($absolute_url, $exclusions);
        foreach ($this->runtime_font_css_url_map_current_request as $source_url => $generated_url) {
            if ($this->normalize_public_resource_url($absolute_url) === $generated_url
                && $this->should_exclude_stylesheet_url_by_fragments($source_url, $exclusions)) {
                $excluded = true;
                break;
            }
        }
        if ($excluded) { return array('asset' => array(), 'skip' => 'excluded', 'url' => $absolute_url); }

        // Unchanged local font CSS can enter this same ordered run without an
        // intermediate mirror. Generated inputs retain their configured bucket
        // mapping, including an uploads/CDN origin.
        $local_path = $original_source ? $this->resolve_local_path_from_public_url($absolute_url)
            : $this->resolve_generated_stylesheet_path($absolute_url, array('optimized-css'));
        $local_path_normalized = str_replace('\\', '/', (string) $local_path);
        if ('' === $local_path || !is_readable($local_path) || (!$original_source
            && (!function_exists('ultracache_generated_asset_local_path_matches') || !ultracache_generated_asset_local_path_matches($local_path_normalized, array('optimized-css'))))) {
            return array('asset' => array(), 'skip' => 'unreadable');
        }

        $verified_css = null;
        if (null !== $processor->get_attribute('integrity')
            && (!$this->replace_local_font_stylesheet_link($processor, array('css_url' => $absolute_url, 'file' => $local_path), $verified_css)
                || false === $verified_css)) {
            return array('asset' => array(), 'skip' => 'integrity', 'url' => $absolute_url);
        }

        return array(
            'asset' => array(
                'url' => $this->normalize_public_resource_url($absolute_url),
                'path' => $local_path,
                'media' => $media,
                'integritySourceCss' => $verified_css,
            ),
            'skip' => '',
        );
    }

private function is_font_mix_css_bundle_source_url_path($path)
    {
        $path = strtolower((string) $path);
        if ('' === $path || '.css' !== substr($path, -4)) {
            return false;
        }

        if (!function_exists('ultracache_generated_asset_reference_matches') || !ultracache_generated_asset_reference_matches($path, array('optimized-css'))) {
            return false;
        }

        return 0 === strpos((string) basename($path), 'css-font-mix-');
    }

private function build_font_mix_css_bundle_file(array $assets)
    {
        $dir = $this->get_frontpage_css_dir();
        if ('' === $dir) {
            return $this->css_bundle_io_failure('css-bundle-dir-unavailable');
        }
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $signature_parts = array();
        $bundle_body = '';
        $bundle_charset = '';
        $bundle_imports = array();
        $source_details = array();
        $source_bytes_total = 0;
        $used_urls = array();
        $delayed_font_css = '';
        $delayed_font_families = array();
        $delayed_font_patterns = array();
        $delayed_font_face_blocks = 0;
        $settings = $this->get_settings();
        $font_policy = $this->get_font_optimization_policy($settings);

        foreach ($assets as $asset) {
            $path = (string) ($asset['path'] ?? '');
            $url = (string) ($asset['url'] ?? '');
            $media = strtolower(trim((string) ($asset['media'] ?? '')));
            $is_inline = 'inline' === ($asset['kind'] ?? 'link');
            $source = isset($asset['bundleSource']) && is_array($asset['bundleSource']) ? $asset['bundleSource'] : array();
            $captured = isset($source['css']) && is_string($source['css']);
            if ('' === $url || (!$is_inline && ('' === $path || (!$captured && !is_readable($path))))) {
                return $this->css_bundle_io_failure(__('A generated font-mix stylesheet could not be read.', 'ultracache'));
            }

            $css = $captured ? $source['css'] : ($is_inline ? (string) ($asset['inlineCss'] ?? '')
                : ultracache_guarded_asset_file_get_contents($path, 'css', 'font_mix_css_bundle_asset', true));
            if (!is_string($css)) {
                return $this->css_bundle_io_failure(__('A generated font-mix stylesheet could not be read.', 'ultracache'));
            }
            if ('' === trim($css)) {
                continue;
            }

            $original_bytes = strlen($css);
            $source_label = $this->get_css_bundle_source_label($url, $is_inline);
            $signature_parts[] = $is_inline ? 'inline|' . $source_label . '|' . $media . '|' . hash('sha256', $css)
                : $url . '|' . (string) ($captured ? $source['mtime'] : ultracache_safe_filemtime($path, 'font_mix_css_bundle_signature')) . '|' . $original_bytes;
            $prepared_css = $captured && isset($source['prepared']) && is_array($source['prepared']) && $source['media'] === $media
                ? $source['prepared'] : $this->prepare_css_asset_for_bundle($css, $url, $media);
            if ('' !== $bundle_body && !empty($prepared_css['imports'])) {
                $prepared_css['eligible'] = false;
                $prepared_css['failureReason'] = 'late-stylesheet-import-order';
            }
            if (empty($prepared_css['eligible'])) {
                $failure_reason = isset($prepared_css['failureReason']) ? sanitize_key((string) $prepared_css['failureReason']) : 'unsupported-css-semantics';
                return array(
                    'success' => false,
                    'skipped' => true,
                    'semanticRejected' => true,
                    'failureClass' => $failure_reason,
                    'message' => __('A generated font-mix stylesheet was excluded because its media, import, or charset semantics could not be preserved in a bundle.', 'ultracache'),
                    'sourceUrls' => array_values(array_unique(array_map('strval', array_merge($used_urls, array($url))))),
                );
            }
            $prepared_body = isset($prepared_css['body']) ? (string) $prepared_css['body'] : '';
            $css_image_stats = array();
            $prepared_body = $this->rewrite_stylesheet_css_image_urls_for_media_optimization($prepared_body, $url, $css_image_stats);
            $font_split = !empty($font_policy['delay_icon_fonts']) ? $this->split_delayed_icon_font_faces_from_css($prepared_body, $url, $settings) : array('body' => $prepared_body, 'delayedCss' => '', 'delayedCount' => 0, 'families' => array(), 'patterns' => array());
            if (!empty($font_split['delayedCount'])) {
                $prepared_body = (string) ($font_split['body'] ?? $prepared_body);
                $delayed_font_css .= "\n" . (string) ($font_split['delayedCss'] ?? '');
                $delayed_font_families = array_values(array_unique(array_merge($delayed_font_families, (array) ($font_split['families'] ?? array()))));
                $delayed_font_patterns = array_values(array_unique(array_merge($delayed_font_patterns, (array) ($font_split['patterns'] ?? array()))));
                $delayed_font_face_blocks += max(0, (int) ($font_split['delayedCount'] ?? 0));
            }
            if ('' === trim($prepared_body)) {
                continue;
            }

            $source_bytes_total += $original_bytes;
            $source_details[] = array(
                'url' => $url,
                'bytes' => $original_bytes,
                'preparedBytes' => strlen($prepared_body),
                'type' => $is_inline ? 'inline' : 'font-mix-css',
                'media' => $media,
                'delayedFontFaceBlocks' => max(0, (int) ($font_split['delayedCount'] ?? 0)),
            );

            if ('' === $bundle_charset && !empty($prepared_css['charset'])) {
                $bundle_charset = (string) $prepared_css['charset'];
            }
            foreach ((array) ($prepared_css['imports'] ?? array()) as $import_rule) {
                $import_rule = trim((string) $import_rule);
                if ('' === $import_rule) {
                    continue;
                }
                $bundle_imports[] = $import_rule;
            }

            $bundle_body .= "\n/* UltraCache Font-Mix CSS Bundle Source: " . $source_label . " */\n";
            if ('' !== $media && 'all' !== $media && $this->is_css_bundle_media_wrapper_safe($media)) {
                $bundle_body .= "@media " . $media . " {\n" . $prepared_body . "\n}\n";
            } else {
                $bundle_body .= $prepared_body . "\n";
            }
            if (!$is_inline) { $used_urls[] = $url; }
        }

        if (count($used_urls) < 2 || '' === trim($bundle_body)) {
            return array(
                'success' => false,
                'skipped' => true,
                'message' => 'not-enough-non-empty-font-mix-css',
                'sourceUrls' => array_values(array_unique(array_map('strval', $used_urls))),
            );
        }

        $bundle_prelude = '';
        if ('' !== trim($bundle_charset)) {
            $bundle_prelude .= trim($bundle_charset) . "\n";
        }
        if (!empty($bundle_imports)) {
            $bundle_prelude .= implode("\n", $bundle_imports) . "\n\n";
        }

        $bundle_content = trim($bundle_prelude . trim($bundle_body)) . "\n";
        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $bundle_content = trim(ultracache_strip_source_mapping_url_comments($bundle_content)) . "\n";
        }
        $bundle_content = $this->minify_css_if_enabled($bundle_content, $used_urls ?? array());
        $content_hash = md5($bundle_content);
        $signature = md5('font-mix|' . implode('||', $signature_parts) . '|' . $content_hash);
        $filename = 'bundle-font-mix-' . $signature . '.css';
        $file = $dir . $filename;
        clearstatcache(true, $file);
        $existing_hash = (is_readable($file) && filesize($file) > 0) ? md5_file($file) : '';
        if ($existing_hash !== $content_hash) {
            if (!$this->write_cache_variant_atomically($file, $bundle_content)) {
                return $this->css_bundle_io_failure(__('Could not write the generated font-mix CSS bundle file.', 'ultracache'), array(), true);
            }
        }

        clearstatcache(true, $file);
        $verified_hash = (is_readable($file) && filesize($file) > 0) ? md5_file($file) : '';
        if ($verified_hash !== $content_hash) {
            return $this->css_bundle_io_failure(__('Generated font-mix CSS bundle file failed verification.', 'ultracache'));
        }

        $bundle_url = ultracache_generated_asset_url('css-bundles', $filename);
        $bundle_url = $this->normalize_public_resource_url($bundle_url);

        $delayed_font_file = '';
        $delayed_font_url = '';
        $delayed_font_bytes = 0;
        if ('' !== trim($delayed_font_css)) {
            $delayed_font_content = trim($delayed_font_css) . "\n";
            if (function_exists('ultracache_strip_source_mapping_url_comments')) {
                $delayed_font_content = trim(ultracache_strip_source_mapping_url_comments($delayed_font_content)) . "\n";
            }
            if (false !== stripos($delayed_font_content, '.ttf')) {
                $delayed_font_content = $this->rewrite_font_face_ttf_sources_to_preferred_formats($delayed_font_content, home_url('/'));
                $delayed_font_content = trim((string) $delayed_font_content) . "\n";
            }
            $delayed_font_display_stats = array();
            if (!empty($font_policy['bundle_font_display'])) {
                $delayed_font_content = $this->normalize_font_face_display_in_css($delayed_font_content, $delayed_font_display_stats);
            }

            if ('' !== trim($delayed_font_content) && false !== stripos($delayed_font_content, '@font-face')) {
                $delayed_dir = ultracache_generated_asset_dir('font-css');
                if ('' === $delayed_dir) {
                    return $this->css_bundle_io_failure(__('Delayed icon-font directory is unavailable.', 'ultracache'));
                }
                if (!is_dir($delayed_dir)) {
                    wp_mkdir_p($delayed_dir);
                }
                $delayed_index_file = $delayed_dir . 'index.php';
                if (!file_exists($delayed_index_file)) {
                    ultracache_safe_file_put_contents($delayed_index_file, "<?php\n// Silence is golden.\n");
                }

                $delayed_font_hash = md5('font-mix-delayed|' . implode('||', $signature_parts) . '|' . md5($delayed_font_content));
                $delayed_font_filename = 'delayed-font-mix-' . $delayed_font_hash . '.css';
                $delayed_font_file = $delayed_dir . $delayed_font_filename;
                clearstatcache(true, $delayed_font_file);
                $existing_delayed_hash = (is_readable($delayed_font_file) && filesize($delayed_font_file) > 0) ? md5_file($delayed_font_file) : '';
                $delayed_content_hash = md5($delayed_font_content);
                if ($existing_delayed_hash !== $delayed_content_hash) {
                    if (!$this->write_cache_variant_atomically($delayed_font_file, $delayed_font_content)) {
                        return $this->css_bundle_io_failure(__('Could not write the delayed font-mix icon-font CSS file.', 'ultracache'), array(), true);
                    }
                }
                clearstatcache(true, $delayed_font_file);
                $verified_delayed_hash = (is_readable($delayed_font_file) && filesize($delayed_font_file) > 0) ? md5_file($delayed_font_file) : '';
                if ($verified_delayed_hash !== $delayed_content_hash) {
                    return $this->css_bundle_io_failure(__('Delayed font-mix icon-font CSS file failed verification.', 'ultracache'));
                }

                $delayed_font_bytes = (int) filesize($delayed_font_file);
                $delayed_font_url = ultracache_generated_asset_url('font-css', $delayed_font_filename);
                $delayed_font_url = $this->normalize_public_resource_url($delayed_font_url);
            }
        }

        return array(
            'success' => true,
            'file' => $file,
            'url' => $bundle_url,
            'message' => 'Prepared font-mix CSS bundle.',
            'fontDisplayPrepared' => !empty($font_policy['font_display_css']) && empty($bundle_imports),
            'signature' => $signature,
            'contentHash' => $content_hash,
            'delayedFontFile' => $delayed_font_file,
            'delayedFontUrl' => $delayed_font_url,
            'delayedFontBytes' => $delayed_font_bytes,
            'delayedFontFaceBlocks' => (int) $delayed_font_face_blocks,
            'delayedFontFamilies' => array_values(array_unique(array_map('strval', $delayed_font_families))),
            'delayedFontPatterns' => array_values(array_unique(array_map('strval', $delayed_font_patterns))),
            'sourceUrls' => array_values(array_unique(array_map('strval', $used_urls))),
            'sourceDetails' => $this->normalize_css_bundle_source_details($source_details),
            'sourceBytesTotal' => (int) $source_bytes_total,
        );
    }
}
