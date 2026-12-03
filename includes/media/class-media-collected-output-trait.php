<?php
/** Immutable collector outputs through the existing media encoders. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Media_Collected_Output_Trait
{
    private $collected_image_lookup = null;
    private $manual_media_discovery = false;

    /** Explicit discovery uses the same semantic media parser and queue as delivery. */
    public function discover_homepage_media_from_html($html, $url, $manual_token, array $stylesheets = array(), $force_regenerate_existing = false)
    {
        if (!$this->owns_manual_media_conversion_session($manual_token)) {
            return array('success' => false, 'found' => 0, 'ready' => 0, 'pending' => 0, 'unsupported' => 0,
                'skipped_sources' => array(), 'delivery_checked' => false, 'source_keys' => array(),
                'errors' => array(__('The dashboard media session changed owner.', 'ultracache')));
        }
        $sources = array(); $keys = array(); $ready = array(); $unsupported = array(); $errors = array(); $seen = array();
        $lookup = function ($image_url, $format) use (&$sources, &$keys, &$ready, &$unsupported, &$errors, &$seen, $force_regenerate_existing) {
            $key = $image_url . '|' . $format;
            if (isset($seen[$key])) { return false; } $seen[$key] = true;
            try {
                $source = $this->get_local_image_source_descriptor_from_public_url($image_url);
                if (!$source) { $unsupported[$image_url] = array('url' => $image_url,
                    'reason' => __('Not a readable supported local image.', 'ultracache')); return false; }
                $sources[$source['source_identity']] = true;
                $plan = $this->describe_collected_image($image_url, $format);
                // A stem-based legacy file has no source/quality/profile identity.
                // Explicit conversion must verify the same plan as page Warm.
                if (isset($plan['original_url']) || (!$force_regenerate_existing && $plan && $this->collected_image_is_ready($plan))) {
                    $ready[$source['source_identity'] . '|' . $format] = true; return false;
                }
                $reason = $force_regenerate_existing ? $this->get_media_queue_force_regenerate_marker(0)
                    : __('Requested by homepage image optimization.', 'ultracache');
                $stored = $this->upsert_local_asset_media_queue_item($source, $format, 'pending', $reason, 0, true, false);
                if (!$stored && 'preserved' !== $this->get_last_media_queue_upsert_effect()) {
                    global $wpdb;
                    $cause = (string) $wpdb->last_error;
                    if ('' === $cause) {
                        $cause = !$this->is_source_file_supported_for_format($source['local_path'], $format)
                            ? __('The source is not a readable supported image.', 'ultracache')
                            : __('The image could not be registered in the queue.', 'ultracache');
                    }
                    $errors[] = $image_url . ' (' . strtoupper($format) . '): ' . $cause;
                    return false;
                }
                if (!$this->record_on_demand_affected_source_page('local_asset', $source['source_identity'], 'best', $format, 0, $format, true, $source)) {
                    $errors[] = $image_url . ': ' . __('The image-to-page association could not be saved.', 'ultracache');
                }
                $keys[$source['source_identity'] . '|' . $format] = true;
            } catch (Throwable $error) {
                $errors[] = $image_url . ' (' . strtoupper($format) . '): ' . $error->getMessage();
            }
            return false; // Discovery never rewrites or publishes this source HTML.
        };
        $previous = $this->manual_media_discovery; $this->manual_media_discovery = true;
        try {
            $this->with_collected_image_context(array('source' => 'manual',
                'url' => $url, 'public_cache_storage' => true), $lookup, function () use ($html, $stylesheets) {
                foreach (ultracache_scan_raw_html_tags($html) as $tag) {
                    if ($tag['closing'] || in_array($tag['name'], array('template', 'noscript'), true)) { continue; }
                    if ('style' === $tag['name']) {
                        $end = stripos($html, '</style', $tag['end']);
                        if (false !== $end) { $this->rewrite_inline_style_block_image_urls(substr($html, $tag['offset'], $end - $tag['offset']) . '</style>'); }
                    } else {
                        $this->rewrite_html_image_urls_with_tag_processor($tag['raw']);
                        $this->rewrite_inline_style_block_image_urls($tag['raw']);
                    }
                }
                foreach ($stylesheets as $stylesheet) {
                    $stats = array(); $this->rewrite_css_image_urls_for_stylesheet($stylesheet['css'], $stylesheet['url'], $stats);
                }
            });
        } finally { $this->manual_media_discovery = $previous; }
        return array('success' => !$errors, 'found' => count($sources), 'ready' => count($ready),
            'unsupported' => count($unsupported), 'skipped_sources' => array_values($unsupported),
            'pending' => count($keys), 'delivery_checked' => false,
            'source_keys' => array_keys($keys), 'errors' => $errors);
    }

    public function describe_collected_image($url, $format)
    {
        $source = $this->get_local_image_source_descriptor_from_public_url($url);
        if (!$source) { return null; }
        if (!in_array($format, array('avif', 'webp'), true)) { throw new RuntimeException('Unknown collected image format.'); }
        // The requested representation already exists. Keep its original URL,
        // animation and profile; no encoder or derivative task is required.
        if ($this->source_file_matches_target_format($source['local_path'], $format)) {
            return array('original_url' => $url);
        }
        $digest = $this->with_native_media_source_file($source['local_path'], static fn($path) => hash_file('sha256', $path));
        if (!is_string($digest)) { throw new RuntimeException('The image source could not be read: ' . $url); }
        $quality = $this->get_media_encoder_quality($format);
        $key = hash('sha256', serialize(array('image-variant-v1', $source['source_identity'], $digest, $format, $quality,
            $this->should_ignore_media_color_profile_preservation())));
        $file = trailingslashit('avif' === $format ? ULTRACACHE_AVIF_DIR : ULTRACACHE_WEBP_DIR) . 'variants/' . $key . '.' . $format;
        $base_url = 'avif' === $format ? ULTRACACHE_AVIF_URL : ULTRACACHE_WEBP_URL;
        return array('processing_key' => $key, 'source' => $source, 'source_sha256' => $digest,
            'format' => $format, 'quality' => $quality, 'file' => $file,
            'url' => trailingslashit($base_url) . 'variants/' . $key . '.' . $format);
    }

    public function collected_image_is_ready(array $plan)
    {
        return $this->is_valid_generated_media_file($plan['file'], $plan['format'], 'collector_image_result');
    }

    /** Ordinary HTML can use a completed immutable resource without page cache. */
    private function get_existing_collected_image_url_from_public_url($url, $format)
    {
        $directory = trailingslashit('avif' === $format ? ULTRACACHE_AVIF_DIR : ULTRACACHE_WEBP_DIR) . 'variants';
        try {
            $filesystem = $this->optimized_storage_filesystem();
            // A fresh installation has no immutable outputs to identify yet.
            if (!$filesystem || !$filesystem->is_dir(ultracache_filesystem_provider_path($filesystem, $directory))) { return false; }
            $plan = $this->describe_collected_image($url, $format);
            if (!$plan) { return false; }
            if (isset($plan['original_url'])) { return $plan['original_url']; }
            return $this->collected_image_is_ready($plan) ? $plan['url'] : false;
        } catch (Throwable $error) {
            ultracache_filesystem_failure('collected image lookup failed', array('path' => $directory, 'source' => $url,
                'format' => $format, 'context' => 'media-existing-collected-output', 'native_error' => $error->getMessage()));
            return false;
        }
    }

    public function existing_collected_image_lookup(array $plan)
    {
        $lookup = $this->get_optimized_media_variant_lookup_from_source_descriptor($plan['source'], $plan['format']);
        if (empty($lookup['url'])) {
            // Lookup-only delivery still depends on this source. A later manual
            // batch must refresh its pages without enabling automatic generation.
            $this->record_on_demand_affected_source_page('local_asset', $plan['source']['source_identity'],
                'best', $plan['format'], 0, $plan['format'], true, $plan['source'], false);
        }
        return $lookup;
    }

    public function collected_image_source_is_current(array $plan)
    {
        $current = $this->with_native_media_source_file($plan['source']['local_path'], static fn($path) => hash_file('sha256', $path));
        return is_string($current) && hash_equals($plan['source_sha256'], $current);
    }

    public function generate_collected_image(array $plan)
    {
        if ($this->is_media_background_work_paused()) { return new WP_Error('background_paused', 'Media generation is paused by an administrator.'); }
        $staged = $plan['file'] . '.staged-' . str_replace('-', '', wp_generate_uuid4()) . '.' . $plan['format'];
        try {
            $generated = $this->generate_local_asset_variant($plan['source'], $plan['format'], $staged, $plan['quality']);
            if (!$generated) {
                $failure = $this->get_last_media_conversion_failure();
                return new WP_Error($failure['failureCode'] ?: ($failure['skippedReason'] ?: 'collector_image_conversion_failed'),
                    $failure['failureDetail'] ?: ($failure['skipDetail'] ?: 'The selected image output was not produced.'), $failure);
            }
            // The encoder has already checked its actual source generation.
            // Bind that staged output to the content digest used by this task
            // before making its reusable public pathname visible.
            if (!$this->collected_image_source_is_current($plan)) {
                return new WP_Error('collector_image_source_changed', 'The image source changed during conversion.');
            }
            $filesystem = $this->optimized_storage_filesystem();
            $failure = static function ($stage, $reason = '') use ($plan) {
                return ultracache_filesystem_failure('collected image publication failed', array('path' => $plan['file'], 'context' => 'collector_image', 'stage' => $stage, 'reason' => $reason));
            };
            if (!$filesystem || !ultracache_publish_prepared_file($filesystem, $staged, $plan['file'], null, $failure)) {
                return new WP_Error('collector_image_publication_failed', 'The selected image output could not be published.');
            }
            $this->optimized_storage_forget_path($plan['file']);
            return $plan['file'];
        } finally {
            if ($this->optimized_storage_path_exists($staged, true)) { ultracache_safe_unlink($staged, 'collector_image_stage_cleanup'); }
        }
    }

    /** The existing semantic rewriter chooses which attributes/CSS may change. */
    public function rewrite_collected_images($html, array $context, $lookup = null)
    {
        return $this->with_collected_image_context($context, $lookup, fn() => $this->rewrite_html_image_urls($html));
    }

    public function rewrite_collected_image_markup($html, array $context, $lookup)
    {
        return $this->with_collected_image_context($context, $lookup, fn() => $this->finalize_native_media_provider_markup(
            $this->rewrite_html_image_urls_with_tag_processor($html)));
    }

    public function rewrite_collected_style_blocks($html, &$response_headers = null)
    {
        return $this->rewrite_inline_style_block_image_urls($html, $response_headers);
    }

    public function with_collected_image_context(array $context, $lookup, callable $process)
    {
        $previous = $this->collected_image_lookup;
        $this->collected_image_lookup = $lookup;
        try { return $this->with_media_rewrite_context($context, $process); }
        finally { $this->collected_image_lookup = $previous; }
    }
}
