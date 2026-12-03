<?php
/**
 * Slider Revolution media adapter for UltraCache media optimization.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Slider_Revolution_Trait
{
    /**
     * Rewrite Slider Revolution's canonical image list after its own optimizer.
     *
     * Slider Revolution preserves the original image in `orig` and may replace
     * `src` with its own generated WebP at priority 10 on `sr_get_image_lists`.
     * UltraCache runs later and uses `orig` as the stable canonical source.
     * The shared final HTML carries configured, validated format candidates;
     * the existing SR7 resource integration selects them in the browser.
     * A real `src2` is treated as its own high-DPI source and is never synthesized
     * when absent.
     *
     * Missing canonical Slider Revolution images are inventoried into the normal
     * UltraCache background media queue. The current render remains lookup-only:
     * this callback never performs synchronous image conversion or waits for a
     * queued conversion to finish.
     *
     * @param mixed $images Slider Revolution image-list records.
     * @param mixed $output Slider Revolution output object.
     * @return mixed
     */
    public function filter_slider_revolution_image_lists($images, $output = null) {
        unset($output);

        if (!$this->is_slider_revolution_media_adapter_enabled() || !is_array($images) || empty($images)) {
            return $images;
        }

        $rewritten = array();
        $seen = array();

        foreach ($images as $image) {
            if (!is_array($image)) {
                $rewritten[] = $image;
                continue;
            }

            $current_src = isset($image['src']) && is_string($image['src']) ? trim($image['src']) : '';
            $original_src = isset($image['orig']) && is_string($image['orig']) ? trim($image['orig']) : '';

            // `orig` is the stable source identity. Never replace it with an
            // optimized URL because SR7 uses it to map JSON/PMH references.
            if ('' !== $original_src) {
                $this->maybe_inventory_slider_revolution_image_source($original_src);
                if ('' === $current_src) { $image['src'] = $original_src; }
            }

            // Preserve true Retina/high-DPI semantics. Only rewrite src2 when
            // Slider Revolution (or another integration) supplied it already.
            if (isset($image['src2']) && is_string($image['src2']) && '' !== trim($image['src2'])) {
                $src2 = trim($image['src2']);
                if ($src2 !== $original_src) {
                    $this->maybe_inventory_slider_revolution_image_source($src2);
                }

            }

            // Remove only records that are now byte-for-byte identical in all
            // fields. Different orig/src2/lib/alt/title metadata is preserved.
            $fingerprint = md5(serialize($image));
            if (isset($seen[$fingerprint])) {
                continue;
            }
            $seen[$fingerprint] = true;
            $rewritten[] = $image;
        }

        return $rewritten;
    }


    /** SR7 consumes scalar URLs. Publish the same selected chain before its native resource gate. */
    private function finalize_slider_revolution_image_lists($html) {
        if (!$this->is_slider_revolution_media_adapter_enabled() || !is_string($html)
            || false === stripos($html, '<image_lists')) { return $html; }
        $updated = preg_replace_callback('~<image_lists\b[^>]*>.*?</image_lists>~is', function ($matches) {
            $processor = new WP_HTML_Tag_Processor($matches[0]);
            while ($processor->next_tag('IMG')) {
                $original = $this->decode_slider_revolution_data_dbsrc((string) $processor->get_attribute('data-dbsrc'));
                if ('' === $original) { continue; }
                $this->maybe_inventory_slider_revolution_image_source($original);
                $selection = array('src' => $this->get_slider_revolution_image_selection($original));
                $src2 = $processor->get_attribute('data-src2');
                if (is_string($src2) && '' !== trim($src2)) {
                    $this->maybe_inventory_slider_revolution_image_source($src2);
                    $selection['src2'] = $this->get_slider_revolution_image_selection($src2);
                }
                $json = wp_json_encode($selection, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                if (false === $json) { continue; }
                // Canonical native URLs remain usable if scripts/CSP disallow the adapter.
                // This inert list is read by SR7 after the resource promise resolves.
                $processor->set_attribute('data-src', $original);
                $processor->set_attribute('data-ultracache-sr-images', $json);
            }
            return $processor->get_updated_html();
        }, $html);
        return is_string($updated) ? $updated : $html;
    }

    private function get_slider_revolution_image_selection($url) {
        $selection = array('original' => $url, 'main' => $this->get_media_output_mode(), 'fallback' => $this->get_media_fallback_format());
        // The same availability lookup used by native PICTURE participates in collector planning.
        foreach ($this->get_css_image_variant_urls($url) as $format => $variant) {
            $variant = $this->sanitize_media_format_candidate($variant, $url, $format);
            if ('' !== $variant) { $selection[$format] = $variant; }
        }
        return $selection;
    }

    /**
     * Decode Slider Revolution's base64 `data-dbsrc` canonical source URL.
     *
     * @param string $encoded Encoded data-dbsrc attribute value.
     * @return string Normalized local public URL, or an empty string when invalid.
     */
    private function decode_slider_revolution_data_dbsrc($encoded) {
        $encoded = html_entity_decode(trim((string) $encoded), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ('' === $encoded) {
            return '';
        }

        $encoded = preg_replace('/\s+/', '', $encoded);
        if (!is_string($encoded) || '' === $encoded) {
            return '';
        }

        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded) || '' === trim($decoded)) {
            return '';
        }

        $decoded = trim($decoded);
        $normalized = $this->normalize_public_url($decoded);
        if ('' === $normalized) {
            return '';
        }

        $source = $this->get_local_image_source_descriptor_from_public_url($normalized);
        if (empty($source)) {
            return '';
        }

        return $normalized;
    }

    /**
     * Whether the Slider Revolution media adapter is active for this request.
     *
     * The adapter is intentionally tied to the existing "Fix sliders / hero
     * sections" switch and Media Optimization. Real logged-in frontend requests
     * still bypass SR-specific rewriting, but scoped public cache-storage rewrites
     * must not inherit the authentication state of the admin/worker that launched
     * the warm job. Generic image rewriting remains independent.
     *
     * @return bool
     */
    private function is_slider_revolution_media_adapter_enabled() {
        if (!$this->is_media_optimization_enabled()) {
            return false;
        }

        $is_cache_storage_context = isset($this->media_rewrite_cache_storage_context)
            && true === $this->media_rewrite_cache_storage_context;

        if (
            !$is_cache_storage_context
            && function_exists('ultracache_should_bypass_frontend_optimizations')
            && ultracache_should_bypass_frontend_optimizations()
        ) {
            return false;
        }

        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
            $settings = Ultra_Cache_WP::get_settings();
            return !empty($settings['slider_safe_mode']);
        }

        $settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
        return !empty($settings['sliderSafeModeEnabled']);
    }


    /**
     * Inventory a canonical Slider Revolution source into the normal media queue.
     *
     * The parent queue format is `best`, so one queued attachment produces the
     * current output policy (AVIF and optional WebP fallback, or WebP-only). The
     * first missing/stale concrete format is only the discovery reason used by
     * the existing affected-page queue logic; no separate Slider queue exists.
     *
     * @param string $public_url Canonical local public image URL.
     * @return bool True when this call queued work, otherwise false.
     */
    private function maybe_inventory_slider_revolution_image_source($public_url) {
        $public_url = trim((string) $public_url);
        if ('' === $public_url || !method_exists($this, 'maybe_queue_missing_optimized_media_for_source')) {
            return false;
        }

        $formats = method_exists($this, 'get_best_media_conversion_formats')
            ? (array) $this->get_best_media_conversion_formats()
            : array('avif', 'webp');

        $needs_filesystem_lookup = false;
        foreach ($formats as $format) {
            $format = strtolower(trim((string) $format));
            if (!in_array($format, array('avif', 'webp'), true) || !$this->media_output_mode_allows($format)) {
                continue;
            }
            $terminal = method_exists($this, 'get_terminal_media_variant_lookup_from_public_url')
                ? $this->get_terminal_media_variant_lookup_from_public_url($public_url, $format)
                : array('known' => false);
            if (empty($terminal['known'])) {
                $needs_filesystem_lookup = true;
                break;
            }
        }
        if (!$needs_filesystem_lookup) {
            return false;
        }

        $source = $this->get_local_image_source_descriptor_from_public_url($public_url);
        if (empty($source)) {
            return false;
        }

        foreach ($formats as $format) {
            $format = strtolower(trim((string) $format));
            if (!in_array($format, array('avif', 'webp'), true) || !$this->media_output_mode_allows($format)) {
                continue;
            }

            $lookup = $this->get_optimized_media_variant_lookup_from_source_descriptor($source, $format);
            if (!empty($lookup['url'])) {
                continue;
            }

            $status = (string) ($lookup['status'] ?? 'missing');
            if (!in_array($status, array('missing', 'stale'), true)) {
                continue;
            }

            $queued = $this->maybe_queue_missing_optimized_media_for_source(
                $public_url,
                $source,
                $format,
                $status,
                array(
                    'mtime' => (int) ($lookup['sourceMtime'] ?? 0),
                    'size'  => (int) ($lookup['sourceSize'] ?? 0),
                )
            );
            if ($queued) {
                return true;
            }
        }

        return false;
    }

}
