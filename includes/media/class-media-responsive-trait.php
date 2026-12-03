<?php
/** Opt-in responsive delivery using actual WordPress attachment metadata. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_Responsive_Trait
{
    private function responsive_image_delivery_enabled()
    {
        $settings = class_exists('Ultra_Cache_WP') ? Ultra_Cache_WP::get_dashboard_settings()
            : get_option('ultracache_settings', array());
        return !empty($settings['mediaResponsiveImagesEnabled']);
    }

    /** The native attachment callback supplies identity without a URL-to-ID query. */
    public function rewrite_attachment_image_markup($html, $attachment_id, $size = 'thumbnail', $icon = false, $attributes = array())
    {
        $fragment = did_action('ultracache_before_esi_fragment_render') || did_action('ultracache_litespeed_esi_before_fragment_render');
        if ($fragment || !ultracache_should_bypass_frontend_optimizations()) {
            $html = $this->prepare_responsive_image_markup($html, (int) $attachment_id);
        }
        return $this->rewrite_filtered_content_image_urls($html);
    }

    private function prepare_responsive_image_markup($html, $attachment_id = 0)
    {
        if (!$this->is_media_optimization_enabled() || !$this->responsive_image_delivery_enabled()
            || !is_string($html) || false === stripos($html, '<img')) { return $html; }
        $edits = array(); $depth = 0; $image_list = false;
        foreach (ultracache_scan_raw_html_tags($html, array('picture', 'img', 'image_lists')) as $tag) {
            if ('picture' === $tag['name']) { $depth = max(0, $depth + ($tag['closing'] ? -1 : 1)); continue; }
            if ('image_lists' === $tag['name']) { $image_list = !$tag['closing']; continue; }
            if ($depth || $image_list || $tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']); $parser->next_tag('IMG');
            foreach (array('srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset') as $name) {
                if (is_string($parser->get_attribute($name)) && '' !== trim($parser->get_attribute($name))) { continue 2; }
            }
            $id = $attachment_id;
            if (!$id && preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $parser->get_attribute('class'), $match)) { $id = (int) $match[1]; }
            if (!$id) { continue; }
            $url = ''; $family = 'srcset';
            foreach (array('data-src'=>'data-srcset', 'data-lazy-src'=>'data-lazy-srcset', 'data-lazyload'=>'data-lazyload-srcset', 'src'=>'srcset') as $source => $target) {
                $value = $parser->get_attribute($source);
                if (is_string($value) && $this->get_local_image_source_descriptor_from_public_url($value)) { $url = $value; $family = $target; break; }
            }
            if ('' === $url) { continue; }
            if ('srcset' !== $family && $this->picture_image_url_is_live($parser, $url)) { $family = 'srcset'; }
            $descriptor = $this->get_local_image_source_descriptor_from_public_url($url);
            $metadata = wp_get_attachment_metadata($id);
            if (!$metadata || empty($metadata['file']) || 'uploads' !== ($descriptor['source_scope'] ?? '')) { continue; }
            $relative = wp_normalize_path($descriptor['source_relative_path']); $geometry = null;
            $files = array(array('file'=>$metadata['file'] ?? '', 'width'=>$metadata['width'] ?? 0, 'height'=>$metadata['height'] ?? 0));
            $directory = dirname($metadata['file']);
            foreach ($metadata['sizes'] ?? array() as $entry) {
                $entry['file'] = ('.' === $directory ? '' : $directory . '/') . $entry['file']; $files[] = $entry;
            }
            foreach ($files as $entry) {
                if (wp_normalize_path($entry['file']) === $relative) { $geometry = array((int) $entry['width'], (int) $entry['height']); break; }
            }
            if (!$geometry || min($geometry) <= 0) { continue; }
            // Capture Core's computed candidates before a provider may disable
            // them. The visible switch authorizes this fallback, not a vendor rule.
            $core_sources = array(); $core_sizes = null;
            $capture_sources = static function ($sources, $size, $src, $meta, $image_id) use (&$core_sources, $id) {
                if ((int) $image_id === $id) { $core_sources = $sources; } return $sources;
            };
            $capture_sizes = static function ($sizes) use (&$core_sizes) { $core_sizes = $sizes; return $sizes; };
            add_filter('wp_calculate_image_srcset', $capture_sources, PHP_INT_MIN, 5);
            add_filter('wp_calculate_image_sizes', $capture_sizes, PHP_INT_MIN);
            try {
                $srcset = wp_calculate_image_srcset($geometry, $url, $metadata, $id);
                $sizes = wp_calculate_image_sizes($geometry, $url, $metadata, $id);
            } finally {
                remove_filter('wp_calculate_image_srcset', $capture_sources, PHP_INT_MIN);
                remove_filter('wp_calculate_image_sizes', $capture_sizes, PHP_INT_MIN);
            }
            if (!$srcset && is_array($core_sources)) {
                $srcset = implode(', ', array_map(static fn($entry) => $entry['url'] . ' ' . $entry['value'] . $entry['descriptor'], $core_sources));
            }
            $candidates = array();
            foreach (ultracache_parse_srcset_candidates($srcset) as $candidate) {
                if (preg_match('/^[1-9]\d*w$/D', $candidate['descriptor']) && $this->get_local_image_source_descriptor_from_public_url($candidate['url'])) {
                    $candidates[] = $candidate['url'] . ' ' . $candidate['descriptor'];
                }
            }
            if (count($candidates) < 2) { continue; }
            if (!is_string($sizes) || '' === trim($sizes)) { $sizes = $core_sizes; }
            $authored_sizes = $parser->get_attribute('sizes');
            if (!is_string($authored_sizes) || '' === trim($authored_sizes)) {
                if (!is_string($sizes) || '' === trim($sizes)) { continue; }
                $parser->set_attribute('sizes', $sizes);
            }
            $parser->set_attribute($family, implode(', ', $candidates));
            $updated = wp_img_tag_add_auto_sizes($parser->get_updated_html());
            $edits[] = array($tag['offset'], $tag['end'] - $tag['offset'], $updated);
        }
        foreach (array_reverse($edits) as [$offset, $length, $updated]) { $html = substr_replace($html, $updated, $offset, $length); }
        return $html;
    }
}
