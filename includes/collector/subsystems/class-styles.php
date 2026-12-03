<?php
/** Ordered CSS/font outputs, using the same builders as synchronous Warm. */
if (!defined('ABSPATH')) { exit; }
require_once dirname(__DIR__) . '/class-html-replacements.php';

trait Ultra_Cache_Collector_Styles_Trait
{
    /** A captured document is the source; no second frontend render is needed. */
    private function prepare_captured_css_bundle($html, $url, array $settings, $prepare_owner = false)
    {
        if (empty($settings['homepage_css_bundle'])) { return; }
        $scope = $this->get_css_bundle_scope($settings);
        $front = $this->is_frontpage_request_url($url);
        if (!$front && ('shared' === $scope || ($prepare_owner && 'homepage' === $scope))) {
            $url = $this->get_css_bundle_home_url_for_page($url);
            $entry = $this->get_frontpage_css_manifest_entry($url);
            if ($entry) {
                return array_merge($entry, array('success' => true, 'skipped' => false, 'outcome' => 'reused',
                    'bundleCount' => count($entry['bundles'] ?? array($entry)), 'message' => 'Reused the homepage CSS bundle.'));
            }
            // Preparing a homepage bundle needs its source, not a prior
            // manual homepage Warm. Fetch only that input; never warm its HTML.
            $cleanup_selected = $this->is_asset_cleanup_selected_for_request($settings, $url);
            $scan = $this->fetch_frontpage_css_source_html($url, 0, $cleanup_selected);
            if (empty($scan['success'])) {
                throw new RuntimeException($url . ': ' . ($scan['message'] ?? 'The shared CSS source could not be read.')
                    . (isset($scan['httpCode']) ? ' HTTP ' . $scan['httpCode'] : ''));
            }
            $html = $scan['html'];
            if ($cleanup_selected) {
                $registry = $this->read_warm_collector_registry($url,$scan['registry_key']);
                // The authenticated response body is the final HTML; later output
                // buffers may alter it after the dependency registry was captured.
                $cleanup = $this->process_collected_cleanup(array_merge($registry,
                    array('html' => $html, 'url' => $url, 'settings' => $settings, 'subsystems' => array('cleanup'))));
                $composition = Ultra_Cache_HTML_Composer::compose($html, $cleanup['groups']);
                if ($composition['errors'] || $composition['pending']) { throw new RuntimeException($url . ': the shared CSS source cleanup is incomplete.'); }
                $html = $composition['html'];
            }
            $html = $this->prepare_collected_styles_source($html, $url, $settings);
        } elseif ('per-page' !== $scope && !$front) { return; }
        $input_identity = $this->css_bundle_input_identity($html, $url, $settings['homepage_css_bundle_mode']);
        $prepared = $this->get_frontpage_css_manifest_entry($url, null, $input_identity);
        if ($prepared) {
            $prepared = array_merge($prepared, array('success' => true, 'skipped' => false, 'outcome' => 'reused',
                'message' => 'Reused the validated ordered CSS bundle.'));
        } else {
            $prepared = $this->build_frontpage_css_bundle_from_html($html, $url, $settings['homepage_css_bundle_mode']);
            if (!empty($prepared['success'])) { $prepared['sourceInputIdentity'] = $input_identity; }
        }
        if (!empty($prepared['success'])) {
            $entry = $this->build_frontpage_css_manifest_entry($url, $prepared);
            $node_key='';
            if (false === $this->commit_frontpage_css_manifest_entry($url, $entry, null, null, $node_key)) { throw new RuntimeException('The ordered CSS bundle manifest could not be published.'); }
            $prepared['collector_css_node']=$node_key;
            $prepared['collector_css_fields']=array_keys($this->compact_frontpage_css_manifest_entry($entry));
        } elseif (empty($prepared['skipped']) || !empty($prepared['skippedCandidates'])) {
            throw new RuntimeException($prepared['message'] ?? 'The selected CSS bundle could not be built.');
        }
        return $prepared;
    }

    private function prepare_collected_styles_source($html, $url, array $settings)
    {
        $html = $this->prepare_wpbakery_carousel_layout($html, $settings);
        $html = $this->reconcile_elementor_page_css_dependencies($html, array('url' => $url, 'request_url' => $url));
        $elementor_error = $this->get_elementor_page_css_dependency_error();
        if ('' !== $elementor_error) { throw new RuntimeException($elementor_error); }
        return !empty($settings['async_css_include_list'])
            ? $this->rewrite_safe_async_css_links($html, true)['html'] : $html;
    }

    public function process_collected_styles(array $input)
    {
        $previous_styles = $GLOBALS['wp_styles'] ?? null; $previous_scripts = $GLOBALS['wp_scripts'] ?? null;
        $GLOBALS['wp_styles'] = $this->collector_asset_registry('WP_Styles', $input['styles']);
        $GLOBALS['wp_scripts'] = $this->collector_asset_registry('WP_Scripts', $input['scripts']);
        $fields = array('ultracache_frontend_runtime_included_modules', 'ultracache_frontend_runtime_requested_modules',
            'ultracache_frontend_runtime_auto_modules', 'ultracache_frontend_runtime_module_configs',
            'ultracache_frontend_runtime_module_script_data', 'ultracache_frontend_runtime_bundle_assets');
        $previous_runtime = array();
        foreach ($fields as $field) { $previous_runtime[$field] = $this->$field; $this->$field = array(); }
        $previous_sync = $this->google_fonts_sync_build_mode;
        $this->google_fonts_sync_build_mode = true;
        $previous_font_assets = $this->compressed_local_font_assets;
        $this->compressed_local_font_assets = array();
        $this->clear_google_fonts_last_build_failure();
        $assets = array(); $dependencies = array(); $helpers = ''; $bundle_result = null;
        $converter = Ultra_Cache_Media_Converter::get_instance();
        $lookup = !empty($input['settings']['media_optimization_enabled']) ? $this->collected_image_lookup($input, $converter, $assets, $dependencies) : null;
        $previous_source = $this->page_cache_source; $css_source = null;
        $source_headers = array_map(static fn($line) => base64_decode($line, true), $input['response_headers'] ?? array());
        $response_headers = $source_headers;
        try {
            $css_source = $this->collector_import_source($input);
            $this->page_cache_source = $css_source;
            $result = $converter->with_collected_image_context(array('source' => 'warm',
                'url' => $input['url'], 'public_cache_storage' => true), $lookup, function () use ($input, $converter, &$helpers, &$bundle_result, &$response_headers) {
                return Ultra_Cache_HTML_Replacements::capture($input['html'], function ($html) use ($input, $converter, &$helpers, &$bundle_result, &$response_headers) {
                    $settings = $input['settings'];
                    $html = $this->prepare_collected_styles_source($html, $input['url'], $settings);
                    $bundle_settings = $settings;
                    if (!empty($input['build_css_bundle'])) { $bundle_settings['homepage_css_bundle'] = true; }
                    $bundle_result = $this->prepare_captured_css_bundle($html, $input['url'], $bundle_settings, !empty($input['build_css_bundle']));
                    // Direct work above replaces both old entry-time paths.
                    $settings['page_css_bundle_on_entry'] = false; $settings['page_css_bundle_async_on_entry'] = false;
                    $html = $this->apply_selected_css_bundles($html, $settings, $input['url']);
                    $html = $this->apply_selected_font_styles($html, $settings, $input['url']);
                    if (!empty($settings['media_optimization_enabled'])) { $html = $converter->rewrite_collected_style_blocks($html, $response_headers); }
                    $html = $this->apply_final_google_fonts_rewrite_before_cache_store($html);
                    $html = $this->apply_final_font_display_rewrite_before_cache_store($html, false);
                    $html = $this->apply_selected_stylesheet_compatibility($html, $settings);
                    $html = Ultra_Cache_Critical_CSS::apply($html, $input['url']);
                    $failure = $this->get_google_fonts_last_build_failure();
                    if ($failure) { throw new RuntimeException($failure['message'] . ' ' . $failure['url']); }
                    $this->enqueue_runtime_font_helpers();
                    $this->enqueue_async_css_runtime_helper();
                    $this->prepare_runtime_font_css_map_data();
                    $helpers = $this->collector_runtime_markup('styles', $input['html']);
                    if ('' !== $helpers) { $html = $this->insert_html_before_closing_head($html, $helpers); }
                    return $html;
                });
            });
            // Registry retention includes potential font companions. Only
            // files actually referenced by this HTML are publication inputs.
            foreach (Ultra_Cache_WP::extract_generated_css_asset_refs($result['html'], false) as $reference) {
                $path = ultracache_generated_asset_dir($reference['asset_bucket'], $reference['asset_basename']);
                $assets[$path] = $path;
            }
            foreach ($this->compressed_local_font_assets as $path) { $assets[$path] = $path; }
            foreach ($this->ultracache_collect_script_tag_spans($helpers) as $span) {
                $src = $this->extract_attribute_from_html_tag($span['open'], 'src');
                if (!$src) { continue; }
                $path = ultracache_local_path_from_public_url($src, array('js', 'mjs'));
                if ('' !== $path) { $assets[$path] = $path; }
            }
            $css_node=$bundle_result['collector_css_node']??'';
            if (''!==$css_node) {
                foreach ($bundle_result['collector_css_fields'] as $field) { unset($bundle_result[$field]); }
                unset($bundle_result['collector_css_fields'],$bundle_result['collector_css_node']);
            }
            $output = array('css_node_key'=>$css_node,'css_bundle' => $bundle_result, 'result_dependencies' => array_values($dependencies), 'groups' => array('styles' => array(
                'replacements' => $result['replacements'], 'assets' => array_values($assets), 'dependencies' => array())));
            if ($response_headers !== $source_headers) { $output['groups']['styles']['response_headers'] = ultracache_page_cache_capture_response_headers($response_headers); }
            return $output;
        } finally {
            if (is_array($css_source)) { $this->release_page_cache_source($css_source); }
            $this->page_cache_source = $previous_source;
            $GLOBALS['wp_styles'] = $previous_styles; $GLOBALS['wp_scripts'] = $previous_scripts;
            foreach ($previous_runtime as $field => $value) { $this->$field = $value; }
            $this->google_fonts_sync_build_mode = $previous_sync;
            $this->compressed_local_font_assets = $previous_font_assets;
        }
    }
}
