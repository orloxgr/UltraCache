<?php
/** Page-specific image markup, with source-specific reusable conversion results. */
if (!defined('ABSPATH')) { exit; }
require_once dirname(__DIR__) . '/class-html-replacements.php';
require_once dirname(__DIR__) . '/class-processing-results.php';

trait Ultra_Cache_Collector_Images_Trait
{
    public function process_collected_images(array $input)
    {
        $assets = array(); $dependencies = array(); $helpers = '';
        $converter = Ultra_Cache_Media_Converter::get_instance();
        $result = Ultra_Cache_HTML_Replacements::capture($input['html'], function ($html) use ($input, $converter, &$assets, &$dependencies, &$helpers) {
            $html = $this->inject_manual_critical_preload_links($html, $input['settings']);
            if (!empty($input['settings']['critical_request_chain_relief'])) { $html = $this->inject_detected_slider_fetch_preloads($html, $input['settings']); }
            if (!empty($input['settings']['cls_dimensions'])) {
                $dimensions = $this->inject_safe_cls_dimensions($html);
                $html = $dimensions['html'];
            }
            if (!empty($input['settings']['media_optimization_enabled'])) {
                $lookup = $this->collected_image_lookup($input, $converter, $assets, $dependencies);
                $html = $converter->rewrite_collected_image_markup($html, array('source' => 'warm',
                    'url' => $input['url'], 'public_cache_storage' => true), $lookup);
            }
            if (!empty($input['settings']['lcp_image_priority'])) {
                $profile = $this->get_frontend_rewrite_profile($html, $input['settings']);
                $html = $this->apply_lcp_priority_pipeline($html, $input['settings'], !empty($profile['slider_safe_mode']), $input['url']);
            }
            if (!empty($input['settings']['lazy_load_images'])) { $html = $this->apply_lazy_load_images_to_html($html, $input['settings']); }
            if (str_contains($html, 'data-ultracache-picture-image')) {
                $this->ultracache_enqueue_frontend_js_helper('ultracache-media-picture-runtime', 'media-picture-runtime.js', array(), false);
                $helpers = $this->collector_runtime_markup('images', $input['html']);
                if ('' !== $helpers) { $html = $this->insert_html_before_closing_head($html, $helpers); }
            }

            return $html;
        });
        foreach ($this->ultracache_collect_script_tag_spans($helpers) as $span) {
            $src = $this->extract_attribute_from_html_tag($span['open'], 'src');
            if (!$src) { continue; }
            $path = ultracache_local_path_from_public_url($src, array('js', 'mjs'));
            if ('' !== $path) { $assets[$path] = $path; }
        }
        return array('result_dependencies' => array_values($dependencies), 'groups' => array('images' => array(
            'replacements' => $result['replacements'], 'assets' => array_values($assets), 'dependencies' => array())));
    }

    private function collected_image_lookup(array $input, $converter, array &$assets, array &$dependencies)
    {
        $memo = array();
        return function ($url, $format) use ($input, $converter, &$assets, &$dependencies, &$memo) {
                    $identity = $format . ':' . $url;
                    if (array_key_exists($identity, $memo)) { return $memo[$identity]; }
                    $plan = $converter->describe_collected_image($url, $format);
                    if (null === $plan) { return $memo[$identity] = false; }
                    if (isset($plan['original_url'])) { return $memo[$identity] = $plan['original_url']; }
                    if (empty($input['settings']['media_generate_on_demand'])) {
                        // Generation OFF is a physical lookup. It does not need
                        // a result table/schema before using an existing file.
                        if (!$converter->collected_image_is_ready($plan)) {
                            $existing = $converter->existing_collected_image_lookup($plan);
                            if (!empty($existing['url']) && !empty($existing['optimizedPath'])) { $assets[$existing['optimizedPath']] = $existing['optimizedPath']; }
                            return $memo[$identity] = (!empty($existing['url']) ? $existing['url'] : false);
                        }
                    } else {
                    $ready = $this->prepare_collected_image_result($plan, $converter);
                    if (is_wp_error($ready)) { throw new RuntimeException($url . ': ' . $ready->get_error_message()); }
                    }
                    if (!$converter->collected_image_source_is_current($plan)) { throw new RuntimeException($url . ': the image source changed during processing.'); }
                    $assets[$plan['file']] = $plan['file']; $dependencies[$plan['processing_key']] = $plan['processing_key'];
                    return $memo[$identity] = $plan['url'];
                };
    }

    private function prepare_collected_image_result(array $plan, $converter)
    {
        $key = $plan['processing_key']; $busy = false;
        // The output itself is the shared resource. A native mutex releases on
        // server interruption; no lease clock or result-lifetime timer is needed.
        $lock = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-image-' . $key), LOCK_EX, $busy, 0, 'collector-image');
        if (!is_resource($lock)) { return new WP_Error('collector_image_lock_failed', 'Could not own image output publication.'); }
        try {
            $row = $this->with_collector_store_owner(static fn()=>Ultra_Cache_Processing_Results::register_asset('image-variant', $key, $plan));
            if (is_wp_error($row)) { return $row; }
            if ('done' === $row['state'] && $row['result_ref'] === $plan['file'] && $converter->collected_image_is_ready($plan)) { return true; }
            if ('queued' !== $row['state']) {
                if ('running' === $row['state']) {
                    $this->collector_record_failure('collector_image_interrupted', 'The previous image worker ended before recording completion.', array('stage' => 'images', 'detail' => $key));
                }
                $queued = Ultra_Cache_Processing_Results::queue_again($key);
                if (is_wp_error($queued)) { return $queued; }
            }
            $started = Ultra_Cache_Processing_Results::start($key);
            if (is_wp_error($started) || !$started) { return is_wp_error($started) ? $started : new WP_Error('collector_image_start_failed', 'The image result could not enter processing.'); }
            // A final immutable file has already passed the source-digest
            // publication fence, even if its metadata commit was interrupted.
            if (!$converter->collected_image_is_ready($plan)) {
                $generated = $converter->generate_collected_image($plan);
                if (is_wp_error($generated)) { Ultra_Cache_Processing_Results::finish($key, '', $generated); return $generated; }
            }
            return Ultra_Cache_Processing_Results::finish($key, $plan['file']);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }
}
