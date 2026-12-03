<?php
/** Ordered page bundles: inline styles join their neighbours; exclusions divide runs. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Engine_CSS_Bundle_Order_Trait
{
    /** Positions from a fresh build belong only to its exact input and context. */
    private $ordered_css_source_capture = null;

    /** Exact markup plus resolved URI context permits reuse on compatible pages. */
    private function css_bundle_input_identity($html, $url, $mode = 'leftover')
    {
        $origin = array_intersect_key((array) wp_parse_url($url), array_flip(array('scheme', 'host', 'port')));
        $parts = array($origin, $this->get_css_bundle_build_settings_identity($mode));
        $base_url = $url; $base_found = false; $inside_head = false;
        $tags = ultracache_scan_raw_html_tags($html, array('head', 'base', 'link', 'style'));
        foreach ($tags as $index => $tag) {
            if ('head' === $tag['name']) {
                if ($tag['closing']) { break; }
                $inside_head = true; continue;
            }
            if (!$inside_head || $tag['closing']) { continue; }
            $processor = new WP_HTML_Tag_Processor($tag['raw'] . ('style' === $tag['name'] ? '</style>' : ''));
            if (!$processor->next_tag()) { continue; }
            if ('base' === $tag['name']) {
                $href = $processor->get_attribute('href');
                if (!$base_found && is_string($href)) { $base_url = $this->absolutize_public_resource_url($href, $url); $base_found = true; }
                $parts[] = array($tag['raw'], $base_url); continue;
            }
            if ('link' === $tag['name']) {
                if (!$this->html_rel_attribute_contains_stylesheet($processor->get_attribute('rel'))) { continue; }
                $href = $processor->get_attribute('href');
                $source_url = is_string($href) ? $this->absolutize_public_resource_url(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $base_url) : '';
                $part = array($tag['raw'], $source_url);
                // Normal bundle reuse must notice a previously missing/excluded
                // local source becoming readable, not just the files bundled before.
                if ('leftover' !== $mode) { $part[] = $this->ultracache_build_frontpage_css_source_fingerprint($source_url); }
                $parts[] = $part;
                continue;
            }
            $close = $tags[$index + 1] ?? array();
            $end = 'style' === ($close['name'] ?? '') && !empty($close['closing']) ? $close['end'] : strlen($html);
            $css = substr($html, $tag['end'], ('style' === ($close['name'] ?? '') ? $close['offset'] : strlen($html)) - $tag['end']);
            $references = array_column(ultracache_css_image_units($css), 'url');
            if (preg_match_all($this->get_css_bundle_import_pattern(), $css, $imports, PREG_SET_ORDER)) {
                foreach ($imports as $import) { for ($i = 1; $i <= 5; $i++) { if ('' !== ($import[$i] ?? '')) { $references[] = $import[$i]; break; } } }
            }
            $contexts = array();
            foreach ($references as $reference) {
                $reference = $this->runtime_font_css_decode_url($reference);
                if ('' === $reference || preg_match('~^(?:data:|blob:|about:|javascript:|#)~i', $reference)) { continue; }
                $contexts[] = $this->absolutize_decoded_css_bundle_url($reference, $base_url);
            }
            $parts[] = array(substr($html, $tag['offset'], $end - $tag['offset']), $contexts);
        }
        return hash('sha256', serialize($parts));
    }

    /** Read real head elements with byte ranges; comments and inert markup are ignored. */
    private function collect_ordered_page_css_runs($html, $page_url, $mode, $source_map = null, array $settings = array(), &$font_choices = null)
    {
        $runs = array();
        $run = array();
        // Font-Mix has always covered rendered styles in both head and body.
        $whole_document = 'font-mix' === $mode;
        $inside_head = $whole_document;
        $base_url = $page_url;
        $base_found = false;
        $stats = $this->get_default_frontpage_css_stats();
        $skipped = array();
        $candidate_count = 0;
        $settings = $settings ?: $this->get_settings();
        $flush = static function () use (&$runs, &$run) {
            if ($run) { $runs[] = $run; $run = array(); }
        };
        $tags = ultracache_scan_raw_html_tags($html, array('head', 'base', 'link', 'style'));
        foreach ($tags as $index => $tag) {
            if ('head' === $tag['name']) {
                if ($tag['closing']) { if (!$whole_document) { break; } continue; }
                $inside_head = true;
                continue;
            }
            if (!$inside_head || $tag['closing']) { continue; }
            // The HTML API needs a complete raw-text element even when reading attributes only.
            $processor = new WP_HTML_Tag_Processor($tag['raw'] . ('style' === $tag['name'] ? '</style>' : ''));
            if (!$processor->next_tag()) { continue; }
            if ('base' === $tag['name']) {
                $href = $processor->get_attribute('href');
                if (!$base_found && is_string($href)) {
                    $base_url = $this->absolutize_public_resource_url($href, $page_url);
                    $base_found = true;
                }
                continue;
            }
            $end = $tag['end'];
            if ('style' === $tag['name']) {
                $close = $tags[$index + 1] ?? array();
                if ('style' !== ($close['name'] ?? '') || empty($close['closing'])) { $flush(); continue; }
                $end = $close['end'];
                $css = substr($html, $tag['end'], $close['offset'] - $tag['end']);
                $type = $processor->get_attribute('type');
                $owned = null !== $processor->get_attribute('data-ultracache-page-css-bundle')
                    || null !== $processor->get_attribute('data-ultracache-leftover-css-bundle')
                    || null !== $processor->get_attribute('data-ultracache-font-mix-css-bundle')
                    || null !== $processor->get_attribute('data-ultracache-critical-css')
                    || 'ultracache-critical-css' === $processor->get_attribute('id');
                if ($owned || (is_string($type) && '' !== $type && 'text/css' !== strtolower(trim($type)))
                    || null !== $processor->get_attribute('title') || null !== $processor->get_attribute('disabled')) {
                    $flush(); continue;
                }
                $media = (string) ($processor->get_attribute('media') ?? '');
                $asset = array('kind' => 'inline', 'inlineCss' => $css, 'url' => $base_url, 'media' => $media);
                // Compare the resolved CSS, so identical inline rules can also share a
                // homepage bundle. Relative URLs still resolve against the actual page.
                $resolved = $this->prepare_css_asset_for_bundle($css, $base_url, $media, true, $font_choices);
                $sequence = array('kind' => 'inline', 'hash' => hash('sha256', wp_json_encode(array($media, $resolved))));
            } else {
                if (!$this->html_rel_attribute_contains_stylesheet($processor->get_attribute('rel'))) { continue; }
                $stats['scanned']++;
                $href = $processor->get_attribute('href');
                $url = is_string($href) ? $this->absolutize_public_resource_url(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $base_url) : '';
                $separate = null !== $processor->get_attribute('title')
                    || in_array('alternate', preg_split('/\s+/', strtolower((string) $processor->get_attribute('rel'))), true);
                $separate_reason = $separate ? 'stylesheet-set' : '';
                if ($this->css_bundle_link_has_load_handler_code($processor)) { $separate = true; $separate_reason = 'async'; }
                // data-href/data-src are metadata, not native async or disabled state.
                // The actual href supplies the source; real callbacks retain their own delivery.
                if (null !== $processor->get_attribute('disabled')) { $separate = true; $separate_reason = 'async'; }
                if ($separate) { $skipped[] = array('skip' => $separate_reason, 'url' => $url); $stats['skipped']++; $flush(); continue; }
                // A visible blocking exception must keep its source identity and
                // position, rather than disappear inside an asynchronous bundle.
                $async_selected = !empty($settings['async_css']) || !empty($settings['aggressive_async_css'])
                    || ('font-mix' === $mode && !empty($settings['font_mix_css_bundle_async']));
                if ($async_selected && $this->should_exclude_stylesheet_url_by_fragments($url,
                    $this->get_async_css_exclude_fragments(), $this->build_async_css_processor_tag_context($processor))) {
                    $skipped[] = array('skip' => 'excluded', 'url' => $url, 'reason' => 'async_exclude_list');
                    $stats['skipped']++; $flush(); continue;
                }
                if (is_array($source_map)) {
                    $asset = $this->css_bundle_rendered_stylesheet_matches_source_urls($url, $source_map, 'leftover' !== $mode)
                        ? array('url' => $url) : array();
                } elseif ('font-mix' === $mode) {
                    $candidate = $this->get_font_mix_css_bundle_candidate_from_link_processor($processor, $base_url);
                    $asset = $candidate['asset'] ?? array();
                    if (!$asset) { $skipped[] = $candidate; }
                } elseif ('leftover' === $mode) {
                    $candidate = $this->get_leftover_css_bundle_candidate_from_link_processor($processor, $base_url, $settings);
                    $asset = $candidate['asset'] ?? array();
                    if (!$asset) { $skipped[] = $candidate; }
                } else {
                    $asset = $this->get_safe_frontpage_stylesheet_asset($tag['raw'], $base_url, $mode);
                }
                if (!$asset) { $stats['skipped']++; $flush(); continue; }
                $candidate_count++;
                $asset['kind'] = 'link';
                $media = strtolower(trim((string) ($processor->get_attribute('media') ?? '')));
                $sequence = array('kind' => 'link', 'url' => $url, 'media' => '' === $media ? 'all' : $media);
            }
            // A scoped/unsupported stylesheet stays in place and divides only its own run.
            // A later @import starts a new bundle so it cannot be hoisted ahead of earlier rules.
            if (null === $source_map) {
                // Consume the exact SRI-checked bytes when the candidate already
                // supplied them, rather than rereading a mutable source file.
                $css = 'inline' === $asset['kind'] ? $asset['inlineCss']
                    : (isset($asset['integritySourceCss']) ? $asset['integritySourceCss']
                        : ultracache_guarded_asset_file_get_contents($asset['path'], 'css', 'ordered_page_css_source', false));
                if (!is_string($css)) { $stats['unresolved']++; $flush(); continue; }
                $prepared = 'inline' === $asset['kind'] ? $resolved
                    : $this->prepare_css_asset_for_bundle($css, $asset['url'], $asset['media'] ?? '', true, $font_choices);
                if (empty($prepared['eligible'])) { $stats['skipped']++; $flush(); continue; }
                if (!empty($prepared['imports'])) { $flush(); }
                // Carry this operation's actual input and result into its
                // builder. Reading/preparing the same stylesheet again repeats
                // font localization/conversion as well as CSS parsing.
                $asset['bundleSource'] = array('css' => $css, 'prepared' => $prepared,
                    'media' => trim((string) ($asset['media'] ?? '')),
                    'mtime' => 'inline' === $asset['kind'] ? 0 : ultracache_safe_filemtime($asset['path'], 'ordered_page_css_source'));
            }
            $run[] = array('asset' => $asset, 'sequence' => $sequence, 'offset' => $tag['offset'], 'end' => $end);
        }
        $flush();
        return array('runs' => $runs, 'stats' => $stats, 'skippedCandidates' => $skipped, 'candidateCount' => $candidate_count);
    }

    private function build_ordered_page_css_bundles($html, $page_url, $mode, $heartbeat = null, array $settings = array(), $capture_image_sources = false)
    {
        $this->ordered_css_source_capture = null;
        $capture_settings = $this->get_css_bundle_build_settings_identity($mode);
        $profile_bundle = $this->is_store_profiler_enabled();
        if ($profile_bundle) { $this->profile_request_checkpoint('css_ordered_collection_start', array('mode' => $mode)); }
        $font_choices = $capture_image_sources ? array() : null;
        $scan = $this->collect_ordered_page_css_runs($html, $page_url, $mode, null, $settings, $font_choices);
        if ($profile_bundle) { $this->profile_request_checkpoint('css_ordered_collection_end', array('mode' => $mode, 'runs' => count($scan['runs']))); }
        $stats = $scan['stats'];
        $bundles = array(); $captured_groups = array();
        foreach ($scan['runs'] as $run) {
            $assets = array_column($run, 'asset');
            // Inline-only groups already have no stylesheet request to combine.
            if (!array_filter($assets, static fn($asset) => 'link' === $asset['kind'])) { continue; }
            if ($profile_bundle) { $this->profile_request_checkpoint('css_ordered_build_start', array('mode' => $mode, 'sources' => count($assets))); }
            $bundle = $this->build_frontpage_css_bundle_file($page_url, $assets, $mode, $heartbeat, $capture_image_sources, $font_choices);
            if ($profile_bundle) { $this->profile_request_checkpoint('css_ordered_build_end', array('mode' => $mode, 'success' => !empty($bundle['success']))); }
            if (empty($bundle['success'])) {
                if (!empty($bundle['semanticRejected']) || (!empty($bundle['skipped']) && isset($bundle['stats']['bundled']) && 0 === $bundle['stats']['bundled'])) { continue; }
                return array_merge($bundle, array('skippedCandidates' => $scan['skippedCandidates'], 'candidateCount' => $scan['candidateCount']));
            }
            $fingerprints = array();
            if ($capture_image_sources) {
                foreach ($assets as $asset) {
                    if ('link' === $asset['kind']) {
                        $fingerprints[] = $this->ultracache_build_frontpage_css_source_fingerprint($asset['url'], $asset['bundleSource']['css']);
                    }
                }
            }
            $bundles[] = array(
                'bundleFile' => $bundle['file'], 'bundleUrl' => $bundle['url'],
                // Empty files still belong to the source sequence and must be
                // matched and fingerprinted if they later acquire content.
                'sourceUrls' => array_values(array_unique(array_column(array_filter($assets,
                    static fn($asset) => 'link' === $asset['kind']), 'url'))),
                'sourceSequence' => array_column($run, 'sequence'),
                'bundleSignature' => $bundle['signature'], 'bundleContentHash' => $bundle['contentHash'],
                'delayedFontFile' => $bundle['delayedFontFile'], 'delayedFontUrl' => $bundle['delayedFontUrl'],
                'delayedFontBytes' => $bundle['delayedFontBytes'], 'delayedFontFaceBlocks' => $bundle['delayedFontFaceBlocks'],
                'sourceBytesTotal' => $bundle['sourceBytesTotal'],
                'sourceDetails' => $bundle['sourceDetails'],
                'imageSourceFingerprints' => $bundle['imageSourceFingerprints'],
                'imageVariantUrls' => $bundle['imageVariantUrls'],
            );
            if ($capture_image_sources) { $bundles[array_key_last($bundles)]['sourceFingerprints'] = $fingerprints; }
            $captured_groups[] = array_map(static fn($record) => array(
                'offset' => $record['offset'], 'end' => $record['end'], 'sequence' => $record['sequence']), $run);
            foreach ($bundle['stats'] as $key => $value) {
                if (is_array($value)) { $stats[$key] = array_values(array_unique(array_merge($stats[$key] ?? array(), $value))); }
                else { $stats[$key] = (int) ($stats[$key] ?? 0) + (int) $value; }
            }
        }
        if (!$bundles) {
            return array('success' => false, 'skipped' => true, 'message' => __('No eligible local stylesheet groups were found for CSS bundling.', 'ultracache'), 'stats' => $stats,
                'skippedCandidates' => $scan['skippedCandidates'], 'candidateCount' => $scan['candidateCount']);
        }
        $result = $bundles[0]; // Compatibility fields identify the first asset, never a combined cross-boundary file.
        $result['bundles'] = $bundles;
        $result['orderedFormat'] = 1;
        $result['bundleCount'] = count($bundles);
        $result['mode'] = $mode;
        $result['success'] = true;
        $result['skipped'] = false;
        $result['stats'] = $stats;
        $result['skippedCandidates'] = $scan['skippedCandidates'];
        $result['candidateCount'] = $scan['candidateCount'];
        $result['delayedFontFamilies'] = $stats['delayedFontFamilies'];
        $result['delayedFontPatterns'] = $stats['delayedFontPatterns'];
        $result['sourceDetails'] = array_merge(...array_column($bundles, 'sourceDetails'));
        $result['imageSourceFingerprints'] = array_merge(...array_column($bundles, 'imageSourceFingerprints'));
        $result['imageVariantUrls'] = array_replace(...array_column($bundles, 'imageVariantUrls'));
        if ($capture_image_sources) {
            $result['sourceFingerprints'] = array_merge(...array_column($bundles, 'sourceFingerprints'));
            $result['fontChoices'] = $font_choices;
        }
        $result['message'] = sprintf(__('Prepared %d ordered CSS bundle(s).', 'ultracache'), count($bundles));
        $result['sourceUrls'] = array_values(array_unique(array_merge(...array_column($bundles, 'sourceUrls'))));
        foreach (array('sourceBytesTotal', 'delayedFontBytes', 'delayedFontFaceBlocks') as $key) {
            $result[$key] = array_sum(array_column($bundles, $key));
        }
        $this->ordered_css_source_capture = array('html' => hash('sha256', $html), 'url' => $page_url,
            'settings' => $capture_settings, 'entry' => $this->ordered_css_capture_identity($result), 'groups' => $captured_groups);
        return $result;
    }

    private function ordered_css_capture_identity(array $entry)
    {
        $groups = array();
        foreach ($entry['bundles'] as $bundle) {
            $groups[] = array($bundle['bundleSignature'] ?? '', $bundle['sourceSequence'] ?? array());
        }
        return hash('sha256', serialize(array($entry['mode'], $groups)));
    }

    /** Shared entries still match the current document's actual source sequence. */
    private function match_ordered_css_bundle_records(array $runs, array $expected, array &$claimed, $page_url)
    {
        foreach ($runs as $run) {
            for ($start = 0; $start + count($expected) <= count($run); $start++) {
                $records = array_slice($run, $start, count($expected)); $matches = true;
                foreach ($expected as $i => $source) {
                    $actual = $records[$i]['sequence'];
                    if (isset($claimed[$records[$i]['offset']]) || $source['kind'] !== $actual['kind']) { $matches = false; break; }
                    if ('inline' === $source['kind']) {
                        if ($source['hash'] !== $actual['hash']) { $matches = false; break; }
                    } else {
                        if ($source['media'] !== $actual['media']) { $matches = false; break; }
                        $map = array_fill_keys($this->get_css_bundle_url_match_variants($source['url'], $page_url), true);
                        if (!$this->css_bundle_rendered_stylesheet_matches_source_urls($actual['url'], $map)) { $matches = false; break; }
                    }
                }
                if ($matches) { yield $records; }
            }
        }
    }

    /** Place each prepared group at its first source, removing only that group's sources. */
    private function replace_ordered_page_css_bundles($html, array $entry, $page_url)
    {
        $capture = $this->ordered_css_source_capture;
        $this->ordered_css_source_capture = null;
        $same_capture = is_array($capture) && $capture['url'] === $page_url
            && hash_equals($capture['html'], hash('sha256', $html))
            && hash_equals($capture['settings'], $this->get_css_bundle_build_settings_identity($entry['mode']))
            && hash_equals($capture['entry'], $this->ordered_css_capture_identity($entry));
        if (!$same_capture) {
            $source_map = array();
            $source_urls = $entry['sourceUrls'];
            if ('leftover' === $entry['mode']) {
                // Reuse has already matched the exact CSS markup and resolved URL context.
                $source_urls = array();
                foreach ($entry['bundles'] as $bundle) {
                    foreach ($bundle['sourceSequence'] ?? array() as $source) {
                        if ('link' === $source['kind']) { $source_urls[] = $source['url']; }
                    }
                }
            }
            foreach ($source_urls as $url) {
                if ($this->should_exclude_stylesheet_url_by_fragments($url, $this->get_homepage_css_bundle_exclude_fragments())) { continue; }
                foreach ($this->get_css_bundle_url_match_variants($url, $page_url) as $variant) { $source_map[$variant] = true; }
            }
            if ('leftover' !== $entry['mode']) { $source_map = $this->expand_css_bundle_source_urls_with_rewrite_aliases($source_map); }
            $scan = $this->collect_ordered_page_css_runs($html, $page_url, $entry['mode'], $source_map);
        }
        $settings = $this->get_settings();
        $is_leftover = 'leftover' === $entry['mode'];
        $edits = array();
        $claimed = array();
        $bundled_font_sources = array();
        foreach ($entry['bundles'] as $number => $bundle) {
            $expected = $bundle['sourceSequence'] ?? array();
            if (!$expected) { continue; }
            $record_sets = $same_capture ? array($capture['groups'][$number])
                : $this->match_ordered_css_bundle_records($scan['runs'], $expected, $claimed, $page_url);
            foreach ($record_sets as $records) {
                if (!empty($bundle['delayedFontUrl'])) {
                    foreach ($expected as $source) {
                        if ('link' === $source['kind']) { $bundled_font_sources[] = $source['url']; }
                    }
                }
                $role = $this->get_generated_css_bundle_role_from_mode($entry['mode']);
                $marker = $is_leftover ? 'data-ultracache-leftover-css-bundle' : 'data-ultracache-page-css-bundle';
                $attrs = ' ' . $marker . '="1" data-ultracache-css-bundle-group="' . ($number + 1)
                    . '" data-ultracache-css-bundle-signature="' . esc_attr($bundle['bundleContentHash'])
                    . '" data-ultracache-css-role="' . esc_attr($role) . '"';
                if (!$is_leftover && !empty($settings['homepage_css_bundle_inline'])) {
                    $css = ultracache_guarded_asset_file_get_contents($bundle['bundleFile'], 'css', 'ordered_page_css_inline', false);
                    $css = $this->prepare_inline_css_bundle_for_style_tag($css);
                    if ('' === $css) { continue; }
                    $markup = '<style' . $attrs . '>' . $css . '</style>';
                } else {
                    $markup = '<link rel="stylesheet" href="' . esc_url($bundle['bundleUrl']) . '"' . $attrs . '>';
                }
                $delayed_url = (string) ($bundle['delayedFontUrl'] ?? '');
                if ('' !== $delayed_url && false === strpos($html, esc_url($delayed_url))) {
                    $markup .= '<link rel="stylesheet" href="' . esc_url($delayed_url)
                        . '" media="print" data-ultracache-target-media="all" data-ultracache-delayed-icon-fonts="1"'
                        . ' data-ultracache-delayed-font-source="' . esc_url($delayed_url) . '"'
                        . ' data-ultracache-css-role="delayed-fonts-css" data-ultracache-css-async-reason="delayed-fonts">';
                }
                foreach ($records as $i => $record) {
                    $edits[] = array('offset' => $record['offset'], 'length' => $record['end'] - $record['offset'], 'text' => 0 === $i ? $markup : '');
                    $claimed[$record['offset']] = true;
                }
            }
        }
        usort($edits, static fn($a, $b) => $b['offset'] <=> $a['offset']);
        foreach ($edits as $edit) { $html = substr_replace($html, $edit['text'], $edit['offset'], $edit['length']); }
        $html = $this->retire_bundled_source_font_companions($html, $bundled_font_sources);
        return $this->ensure_delayed_font_noscript_links($html);
    }
}
