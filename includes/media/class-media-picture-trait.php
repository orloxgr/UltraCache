<?php
/** Native image selection from the configured main/fallback chain. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_Picture_Trait
{
    /** The existing native LCP preloader must select from the same PICTURE. */
    private function picture_preload_selection(array $data)
    {
        $html = '<picture>';
        foreach ($data['sources'] as $attributes) {
            $html .= '<source';
            foreach (array('srcset', 'sizes', 'type', 'media', 'width', 'height') as $name) {
                if (isset($attributes[$name]) && is_string($attributes[$name])) {
                    $html .= ' ' . $name . '="' . esc_attr($attributes[$name]) . '"';
                }
            }
            $html .= '>';
        }
        $html .= '<img';
        foreach (array('src', 'srcset', 'sizes', 'crossorigin', 'referrerpolicy', 'fetchpriority', 'width', 'height') as $name) {
            if (isset($data['image'][$name]) && is_string($data['image'][$name])) {
                $html .= ' ' . $name . '="' . esc_attr($data['image'][$name]) . '"';
            }
        }
        $html = $this->rewrite_native_picture_markup($html . '></picture>');
        $processor = new WP_HTML_Tag_Processor($html); $data['sources'] = array();
        while ($processor->next_tag()) {
            $tag = $processor->get_tag();
            if (!in_array($tag, array('SOURCE', 'IMG'), true)) { continue; }
            $attributes = array();
            $names = 'SOURCE' === $tag ? array('srcset', 'sizes', 'type', 'media', 'width', 'height')
                : array('src', 'srcset', 'sizes', 'crossorigin', 'referrerpolicy', 'fetchpriority', 'width', 'height');
            foreach ($names as $name) {
                $value = $processor->get_attribute($name);
                if (is_string($value)) { $attributes[$name] = $value; }
            }
            if ('SOURCE' === $tag) { $data['sources'][] = $attributes; }
            else { $data['image'] = $attributes; }
        }
        return $data;
    }

    /** Available outputs only. A typed source may never contain an original of another MIME. */
    private function picture_srcset_for_format($srcset, $format)
    {
        $complete = true; $seen = false;
        $rewritten = ultracache_rewrite_srcset_urls($srcset, function ($url) use ($format, &$complete, &$seen) {
            $seen = true;
            $replacement = 'avif' === $format ? $this->get_avif_url_from_public_url($url) : $this->get_webp_url_from_public_url($url);
            $replacement = $this->sanitize_media_format_candidate($replacement, $url, $format);
            if ('' === $replacement || !preg_match('~\.' . $format . '(?:[?#]|$)~i', $replacement)) {
                $complete = false; return false;
            }
            return $replacement;
        });
        return $seen && $complete ? $rewritten : false;
    }

    /** Preserve one authored responsive/lazy family and its own descriptors. */
    private function picture_candidate_attributes($processor, $format, $source)
    {
        $attributes = array(); $seen = false;
        foreach (array('srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset') as $name) {
            $value = $processor->get_attribute($name);
            if (!is_string($value) || '' === trim($value)) { continue; }
            $replacement = $this->picture_srcset_for_format($value, $format);
            if (false === $replacement) { return false; }
            $attributes[$name] = $replacement; $seen = true;
        }
        if (!$source && !$seen) {
            // An authored deferred URL must remain deferred. Do not make a
            // placeholder's real image start loading by adding live srcset.
            foreach (array('data-src', 'data-lazy-src', 'data-lazyload', 'src') as $name) {
                $value = $processor->get_attribute($name);
                if (!is_string($value) || '' === trim($value)) { continue; }
                $replacement = $this->picture_srcset_for_format($value, $format);
                if (false === $replacement) { return false; }
                $attributes['src' === $name || $this->picture_image_url_is_live($processor, $value) ? 'srcset' : 'data-srcset'] = $replacement;
                $seen = true; break;
            }
        }
        if (!$seen) { return false; }
        foreach (array('sizes', 'media', 'width', 'height') as $name) {
            $value = $processor->get_attribute($name);
            if (is_string($value) && '' !== $value) { $attributes[$name] = $value; }
        }
        $attributes['type'] = 'image/' . $format;
        return $attributes;
    }

    /** A mirrored data-src is not a placeholder: the browser already loads src. */
    private function picture_image_url_is_live($processor, $url)
    {
        $live = $processor->get_attribute('src');
        if (!is_string($live) || preg_match('~^(?:data:|about:)~i', trim($live))) { return false; }
        $base = $this->media_rewrite_page_url_context ?: home_url('/');
        return WP_Http::make_absolute_url($live, $base) === WP_Http::make_absolute_url($url, $base);
    }

    /** Producer-owned attributes let dynamic consumers retire only our stale sources. */
    private function picture_binding_attributes($processor)
    {
        $attributes = array();
        foreach (array('src', 'data-src', 'data-lazy-src', 'data-lazyload', 'srcset',
            'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset', 'type', 'media', 'sizes', 'width', 'height') as $name) {
            $value = $processor->get_attribute($name);
            if (is_string($value)) { $attributes[$name] = $value; }
        }
        return $attributes;
    }

    private function picture_binding($original, $written)
    {
        return wp_json_encode(array('original' => $this->picture_binding_attributes($original),
            'written' => $this->picture_binding_attributes($written)), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    private function picture_source_markup(array $attributes, $from_image = false)
    {
        $html = '<source';
        foreach ($attributes as $name => $value) { $html .= ' ' . $name . '="' . esc_attr($value) . '"'; }
        return $html . ' data-ultracache-picture-source="generated" data-ultracache-picture-from="' . ($from_image ? 'image' : 'source') . '">';
    }

    /** Change the fallback IMG only when its complete family is available. */
    private function picture_fallback_image($raw, $format)
    {
        $processor = new WP_HTML_Tag_Processor($raw);
        if (!$processor->next_tag('IMG')) { return $raw; }
        $attributes = $this->picture_candidate_attributes($processor, $format, false);
        if (false === $attributes) { return $raw; }
        foreach (array('src', 'data-src', 'data-lazy-src', 'data-lazyload') as $name) {
            $value = $processor->get_attribute($name);
            if (!is_string($value) || '' === trim($value)) { continue; }
            // Non-image placeholders (data URIs etc.) keep their actual timing.
            if ('src' === $name && preg_match('~\A(?:data:|about:)~i', $value)) { continue; }
            $replacement = $this->picture_srcset_for_format($value, $format);
            if (false === $replacement) { return $raw; }
            $processor->set_attribute($name, $replacement);
        }
        foreach (array('srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset') as $name) {
            if (isset($attributes[$name]) && is_string($processor->get_attribute($name))) {
                $processor->set_attribute($name, $attributes[$name]);
            }
        }
        return $processor->get_updated_html();
    }

    /** Byte-bound/eventful hints retain their authored resource and image family. */
    private function picture_preserved_preload_ranges($html)
    {
        if (false === stripos($html, '<link')) { return array(); }
        $locks = array();
        $base = $this->get_media_inline_css_base_url($html);
        $identity = static function ($url) use ($base) {
            $url = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ('' !== $base) { $url = WP_Http::make_absolute_url($url, $base); }
            $url = preg_replace('~#.*$~', '', $url);
            return function_exists('ultracache_normalize_public_url') ? ultracache_normalize_public_url($url) : $url;
        };
        foreach (ultracache_scan_raw_html_tags($html, array('link')) as $tag) {
            if ($tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']);
            if (!$parser->next_tag('LINK') || !$this->is_image_preload_tag($parser)) { continue; }
            $preserve = false;
            foreach (array('integrity', 'onload', 'onerror', 'disabled') as $name) {
                if (null !== $parser->get_attribute($name)) { $preserve = true; }
            }
            if (!$preserve) { continue; }
            $urls = array_merge(array((string) $parser->get_attribute('href')),
                ultracache_extract_srcset_urls((string) $parser->get_attribute('imagesrcset')));
            foreach (array_filter($urls) as $url) { $locks[$identity($url)] = true; }
        }
        if (!$locks) { return array(); }
        $ranges = array(); $stack = array();
        foreach (ultracache_scan_raw_html_tags($html, array('picture', 'source', 'img')) as $tag) {
            if ('picture' === $tag['name']) {
                if (!$tag['closing']) { $stack[] = array('offset' => $tag['offset'], 'locked' => false); }
                elseif ($stack) {
                    $group = array_pop($stack);
                    if ($group['locked']) { $ranges[] = array($group['offset'], $tag['end']); }
                    if ($group['locked'] && $stack) { $stack[count($stack)-1]['locked'] = true; }
                }
                continue;
            }
            if ($tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']); $parser->next_tag();
            $attributes = $this->picture_binding_attributes($parser);
            $binding = $parser->get_attribute('data-ultracache-picture-binding');
            $binding = is_string($binding) ? json_decode($binding, true) : null;
            $families = array($attributes);
            if (is_array($binding['original'] ?? null)) { $families[] = $binding['original']; }
            $locked = false;
            foreach ($families as $family) {
                foreach ($family as $name => $value) {
                    if (!is_string($value)) { continue; }
                    $urls = str_ends_with($name, 'srcset') ? ultracache_extract_srcset_urls($value)
                        : (in_array($name, array('src', 'data-src', 'data-lazy-src', 'data-lazyload'), true) ? array($value) : array());
                    foreach ($urls as $url) { if (isset($locks[$identity($url)])) { $locked = true; } }
                }
            }
            if (!$locked) { continue; }
            if ($stack) { $stack[count($stack)-1]['locked'] = true; }
            else { $ranges[] = array($tag['offset'], $tag['end']); }
        }
        usort($ranges, static fn($a, $b) => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);
        $outer = array(); $end = -1;
        foreach ($ranges as $range) { if ($range[0] >= $end) { $outer[] = $range; $end = $range[1]; } }
        return $outer;
    }

    /** Undo only unchanged producer edits; preserve subsequent authored attributes. */
    private function restore_picture_media_edits($html)
    {
        $edits = array(); $has_source = false;
        $tokens = ultracache_scan_raw_html_tags($html, array('picture', 'source', 'img'));
        foreach ($tokens as $tag) {
            if ($tag['closing'] || 'picture' === $tag['name']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']); $parser->next_tag();
            $kind = $parser->get_attribute('data-ultracache-picture-source');
            if ('source' === $tag['name'] && 'generated' === $kind) {
                $edits[] = array($tag['offset'], $tag['end'] - $tag['offset'], ''); continue;
            }
            if ('source' === $tag['name']) { $has_source = true; }
            $binding = $parser->get_attribute('data-ultracache-picture-binding');
            $binding = is_string($binding) ? json_decode($binding, true) : null;
            if (!is_array($binding['original'] ?? null) || !is_array($binding['written'] ?? null)) { continue; }
            foreach (array_unique(array_merge(array_keys($binding['original']), array_keys($binding['written']))) as $name) {
                $original = $binding['original'][$name] ?? null; $written = $binding['written'][$name] ?? null;
                if ($original === $written || $parser->get_attribute($name) !== $written) { continue; }
                if (null === $original) { $parser->remove_attribute($name); }
                else { $parser->set_attribute($name, $original); }
            }
            foreach (array('data-ultracache-picture-binding', 'data-ultracache-picture-image', 'data-ultracache-picture-source') as $name) { $parser->remove_attribute($name); }
            $edits[] = array($tag['offset'], $tag['end'] - $tag['offset'], $parser->get_updated_html());
        }
        $strip_wrapper = false;
        foreach ($tokens as $tag) {
            if ('picture' !== $tag['name']) { continue; }
            if ($tag['closing']) {
                if ($strip_wrapper) { $edits[] = array($tag['offset'], $tag['end'] - $tag['offset'], ''); }
                $strip_wrapper = false; continue;
            }
            $parser = new WP_HTML_Tag_Processor($tag['raw']); $parser->next_tag();
            if (null === $parser->get_attribute('data-ultracache-picture')) { continue; }
            $parser->remove_attribute('data-ultracache-picture');
            $remaining = array_filter((array) $parser->get_attribute_names_with_prefix(''), static fn($name) => null !== $parser->get_attribute($name));
            $strip_wrapper = !$has_source && !$remaining;
            $edits[] = array($tag['offset'], $tag['end'] - $tag['offset'], $strip_wrapper ? '' : $parser->get_updated_html());
        }
        usort($edits, static fn($a, $b) => $b[0] <=> $a[0]);
        foreach ($edits as [$offset, $length, $value]) { $html = substr_replace($html, $value, $offset, $length); }
        return $html;
    }

    /**
     * Add native codec selection without moving or replacing authored elements.
     * Existing PICTURE media/source order remains the authority for art direction.
     * Raw/inert containers are excluded by the existing shared HTML scanner.
     */
    private function rewrite_native_picture_markup($html)
    {
        // A provider may retain only IMG from filtered attachment markup. Restore
        // our own unchanged fallback edits before selecting the current chain;
        // the surviving marker is not evidence that its SOURCE survived too.
        $orphaned = array(); $depth = 0; $image_list = false;
        foreach (ultracache_scan_raw_html_tags($html, array('picture', 'img', 'image_lists')) as $tag) {
            if ('image_lists' === $tag['name']) { $image_list = !$tag['closing']; continue; }
            if ('picture' === $tag['name']) { $depth = max(0, $depth + ($tag['closing'] ? -1 : 1)); continue; }
            if ($depth || $image_list || $tag['closing']) { continue; }
            $image = new WP_HTML_Tag_Processor($tag['raw']); $image->next_tag('IMG');
            if (null === $image->get_attribute('data-ultracache-picture-image')) { continue; }
            $restored = $this->restore_picture_media_edits($tag['raw']);
            if ($restored !== $tag['raw']) { $orphaned[] = array($tag['offset'], $tag['end'] - $tag['offset'], $restored); }
        }
        foreach (array_reverse($orphaned) as [$offset, $length, $replacement]) {
            $html = substr_replace($html, $replacement, $offset, $length);
        }
        $html = $this->prepare_responsive_image_markup($html);
        $edits = array(); $picture = false; $image_list = false;
        $preserved = $this->picture_preserved_preload_ranges($html);
        foreach ($preserved as [$start, $end]) { $edits[] = array($start, $end - $start, $this->restore_picture_media_edits(substr($html, $start, $end - $start))); }
        $main = $this->get_media_output_mode();
        $fallback = $this->get_media_fallback_format();
        foreach (ultracache_scan_raw_html_tags($html, array('picture', 'source', 'img', 'image_lists')) as $tag) {
            foreach ($preserved as [$start, $end]) { if ($tag['offset'] >= $start && $tag['offset'] < $end) { continue 2; } }
            if ('image_lists' === $tag['name']) { $image_list = !$tag['closing']; continue; }
            if ('picture' === $tag['name']) { $picture = !$tag['closing']; continue; }
            if ($tag['closing'] || $image_list || ('source' === $tag['name'] && !$picture)) { continue; }
            $processor = new WP_HTML_Tag_Processor($tag['raw']);
            if (!$processor->next_tag() || null !== $processor->get_attribute('data-ultracache-picture-source')
                || null !== $processor->get_attribute('data-ultracache-picture-image')) { continue; }
            $source = 'source' === $tag['name'];
            if ($source) {
                $type = $processor->get_attribute('type');
                if (is_string($type) && '' !== trim($type)
                    && !in_array(strtolower(trim($type)), array('image/jpeg', 'image/png', 'image/webp', 'image/avif'), true)) { continue; }
            }
            $attributes = $this->picture_candidate_attributes($processor, $main, $source);
            $fallback_attributes = 'webp' === $fallback ? $this->picture_candidate_attributes($processor, 'webp', $source) : false;
            if (false === $attributes && false === $fallback_attributes) { continue; }
            $selection = false === $attributes ? '' : $this->picture_source_markup($attributes, !$source);
            if ($source) {
                $original_source = new WP_HTML_Tag_Processor($tag['raw']); $original_source->next_tag('SOURCE');
                if (false !== $fallback_attributes) {
                    foreach ($fallback_attributes as $name => $value) { $processor->set_attribute($name, $value); }
                }
                $binding = $this->picture_binding($original_source, $processor);
                if (!is_string($binding)) { continue; }
                $processor->set_attribute('data-ultracache-picture-binding', $binding);
                $processor->set_attribute('data-ultracache-picture-source', 'authored');
                $replacement = $selection . $processor->get_updated_html();
            } else {
                $image = 'webp' === $fallback ? $this->picture_fallback_image($tag['raw'], 'webp') : $tag['raw'];
                $fallback_image = new WP_HTML_Tag_Processor($image);
                $fallback_image->next_tag('IMG');
                $binding = $this->picture_binding($processor, $fallback_image);
                if (!is_string($binding)) { continue; }
                $fallback_image->set_attribute('data-ultracache-picture-binding', $binding);
                $fallback_image->set_attribute('data-ultracache-picture-image', '1');
                $replacement = $selection . $fallback_image->get_updated_html();
                if (!$picture && '' !== $selection) { $replacement = '<picture data-ultracache-picture="1">' . $replacement . '</picture>'; }
            }
            $edits[] = array($tag['offset'], $tag['end'] - $tag['offset'], $replacement);
        }
        foreach (array_reverse($edits) as [$offset, $length, $replacement]) {
            $html = substr_replace($html, $replacement, $offset, $length);
        }
        return $html;
    }
}
