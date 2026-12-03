<?php
/** Font CSS imports retain native stylesheet boundaries and conditions. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Engine_Font_Runtime_Imports_Trait
{
    private function runtime_font_css_decode_url($raw)
    {
        return ultracache_css_import_decode_url($raw);
    }

    private function runtime_font_css_imports($css, $source)
    {
        $imports = ultracache_css_imports($css);
        foreach ($imports as &$import) {
            $import['url'] = $this->normalize_public_resource_url($this->absolutize_public_resource_url($import['url'], $source));
        }
        unset($import);
        return $imports;
    }

    private function runtime_font_css_import_body($body, array $imports, array $urls)
    {
        foreach (array_reverse($imports) as $import) {
            $url = $urls[$import['url']] ?? $import['url'];
            if ('' === $url) { continue; }
            // A copied parent keeps the original resolved import when a child
            // is unchanged or actually failed; relative paths must not relocate.
            $value = '"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), $url) . '"';
            $body = substr_replace($body, $value, $import['start'], $import['length']);
        }
        return $body;
    }

    private function get_runtime_font_css_asset($source, &$failure = null, $runtime = true)
    {
        $failure = '';
        $path = ultracache_local_path_from_public_url($source, array('css'));
        $raw = '' !== $path ? ultracache_guarded_asset_file_get_contents($path, 'font-css', 'runtime_font_css_source', true) : false;
        if (!is_string($raw)) { $failure = 'source-read'; return array(); }
        $asset = !$this->runtime_font_css_imports($raw, $source)
            ? $this->build_optimized_font_css_asset($source, $runtime, $failure, false, $raw)
            : $this->build_runtime_font_css_import_graph($source, $raw, $failure, $runtime);
        // Static delivery uses the same import compiler without enabling runtime
        // URL rewriting. Only an immutable completed result owns this signal.
        $policy = $this->get_font_optimization_policy();
        if ($runtime && !empty($policy['font_display_css']) && !empty($asset['css_url']) && !isset($asset['displayFaces'])) {
            $asset['displayFaces'] = $this->runtime_font_display_faces($raw);
        }
        if (!$runtime && !empty($policy['font_display_css']) && !empty($asset['css_url'])
            && $asset['css_url'] !== $source && empty($asset['warnings'])) {
            $asset['fontDisplayPrepared'] = true;
        }
        return $asset;
    }

    /** Only descriptors of source rules selected by the existing display policy. */
    private function runtime_font_display_faces($css)
    {
        $faces = array();
        ultracache_css_rewrite_font_face_blocks($css, function ($block) use (&$faces) {
            if (!$this->font_face_block_requires_display_normalization($block)) { return $block; }
            $scan = ultracache_font_css_scan_declarations($block); $face = array();
            foreach (array('family' => 'font-family', 'style' => 'font-style', 'weight' => 'font-weight',
                'stretch' => 'font-stretch', 'unicodeRange' => 'unicode-range', 'featureSettings' => 'font-feature-settings',
                'variationSettings' => 'font-variation-settings', 'ascentOverride' => 'ascent-override',
                'descentOverride' => 'descent-override', 'lineGapOverride' => 'line-gap-override', 'display' => 'font-display') as $key => $property) {
                $value = ultracache_font_css_extract_declaration($block, $property, $scan);
                if ('' !== $value) { $face[$key] = $value; }
            }
            if (!empty($face['family'])) { $faces[] = $face; }
            return $block;
        });
        return $faces;
    }

    /** Iterative SCCs keep native cycles intact, with no depth/count cutoff. */
    private function runtime_font_css_components(array $edges)
    {
        $seen = array(); $order = array(); $reverse = array();
        foreach ($edges as $source => $children) {
            $reverse[$source] = $reverse[$source] ?? array();
            foreach ($children as $child) { $reverse[$child][] = $source; }
            if (isset($seen[$source])) { continue; }
            $stack = array(array($source, false));
            while ($stack) {
                list($url, $done) = array_pop($stack);
                if ($done) { $order[] = $url; continue; }
                if (isset($seen[$url])) { continue; }
                $seen[$url] = true; $stack[] = array($url, true);
                foreach ($edges[$url] as $child) { if (!isset($seen[$child])) { $stack[] = array($child, false); } }
            }
        }
        $components = array(); $owners = array();
        foreach (array_reverse($order) as $source) {
            if (isset($owners[$source])) { continue; }
            $id = count($components); $component = array(); $stack = array($source);
            while ($stack) {
                $url = array_pop($stack);
                if (isset($owners[$url])) { continue; }
                $owners[$url] = $id; $component[] = $url;
                foreach ($reverse[$url] as $parent) { if (!isset($owners[$parent])) { $stack[] = $parent; } }
            }
            sort($component, SORT_STRING); $components[] = $component;
        }
        // Kosaraju returns parent components first; preparation needs children first.
        return array_reverse($components);
    }

    private function build_runtime_font_css_import_graph($source, $raw, &$failure, $runtime = true)
    {
        $nodes = array(); $seen = array(); $pending = array($source); $changed = false; $warnings = array();
        $policy = $this->get_font_optimization_policy(); $unchanged_source = array();
        while ($pending) {
            $url = array_pop($pending);
            if (isset($seen[$url])) { continue; }
            $seen[$url] = true;
            $path = ultracache_local_path_from_public_url($url, array('css'));
            $css = $url === $source ? $raw : ('' !== $path ? ultracache_guarded_asset_file_get_contents($path, 'font-css', 'runtime_font_css_import', true) : false);
            if (!is_string($css)) {
                $warnings[] = array('url' => $url, 'message' => 'Imported font CSS could not be read; its original import remains in place.');
                continue;
            }
            $part_failure = '';
            $prepared = $this->build_optimized_font_css_asset($url, $runtime, $part_failure, true, $css);
            if ($url === $source && !$runtime) { $unchanged_source = $prepared; }
            if ('' !== $part_failure) {
                $warnings[] = array('url' => $url, 'message' => 'Imported font CSS preparation failed: ' . $part_failure . '.');
                continue;
            }
            $body = $prepared['preparedCss'] ?? $this->rewrite_frontpage_css_urls_for_bundle($css, $url, false);
            $display_changed = false;
            if (!$runtime && empty($prepared) && !empty($policy['font_display_css'])) {
                // An already generated imported child still receives the current
                // selected display policy; it is not a new raw-source inventory.
                $normalized = $this->normalize_font_face_display_in_css($body);
                $display_changed = $normalized !== $body; $body = $normalized;
            }
            $before_minification = $body;
            $body = $this->minify_css_if_enabled($body, array($url));
            $node_changed = $body !== $before_minification || $display_changed || (isset($prepared['preparedCss']) && $prepared['preparedCss'] !== $css);
            $changed = $changed || $node_changed;
            $imports = $this->runtime_font_css_imports($body, $url);
            $nodes[$url] = array('path' => $path, 'source' => $css, 'body' => $body, 'imports' => $imports,
                'bucket' => $prepared['bucket'] ?? 'optimized-css',
                'changed' => $node_changed);
            foreach ($imports as $import) {
                $child = $import['url']; $child_path = (string) wp_parse_url($child, PHP_URL_PATH);
                if (ultracache_is_local_site_url($child) && strtolower(pathinfo($child_path, PATHINFO_EXTENSION)) === 'css'
                    && (!$runtime || !ultracache_generated_asset_reference_matches($child_path, array('css-bundles', 'font-css', 'optimized-css')))
                    && !isset($seen[$child])) { $pending[] = $child; }
            }
        }
        $edges = array();
        foreach ($nodes as $url => $node) {
            $edges[$url] = array_values(array_unique(array_filter(array_column($node['imports'], 'url'), static fn($child) => isset($nodes[$child]))));
        }
        if (!$changed) {
            $this->report_runtime_font_import_warnings($warnings);
            return array_merge(!$runtime ? $unchanged_source : array(), array('warnings' => $warnings));
        }
        $targets = array(); $assets = array();
        foreach ($this->runtime_font_css_components($edges) as $component) {
            $needs_copy = false;
            foreach ($component as $url) {
                $needs_copy = $needs_copy || $nodes[$url]['changed'];
                foreach ($edges[$url] as $child) { $needs_copy = $needs_copy || isset($targets[$child]); }
            }
            if (!$needs_copy) { continue; }
            $hash = hash_init('sha256');
            foreach ($component as $url) {
                $node = $nodes[$url];
                foreach (array($url, $node['body']) as $value) { hash_update($hash, strlen($value) . ':' . $value); }
                foreach ($edges[$url] as $child) {
                    if (isset($targets[$child])) {
                        foreach (array($child, $targets[$child]) as $value) { hash_update($hash, strlen($value) . ':' . $value); }
                    }
                }
            }
            $identity = hash_final($hash); $urls = $targets; $files = array();
            $cyclic = count($component) > 1 || in_array($component[0], $edges[$component[0]], true);
            foreach ($component as $url) {
                $bucket = $nodes[$url]['bucket'];
                $body = $this->runtime_font_css_import_body($nodes[$url]['body'], $nodes[$url]['imports'], $targets);
                // Acyclic leaves use exactly the existing artifact identity;
                // their URLs do not change merely because another parent imports them.
                $digest = $cyclic ? md5($identity . '|' . $url) : md5($url . '|' . md5($body));
                $name = ('optimized-css' === $bucket ? 'css-font-mix-' : '') . $digest . '.css';
                $urls[$url] = ultracache_generated_asset_url($bucket, $name);
                $files[$url] = ultracache_generated_asset_dir($bucket, $name);
            }
            $complete = true; $bodies = array();
            foreach ($component as $url) {
                $body = $this->runtime_font_css_import_body($nodes[$url]['body'], $nodes[$url]['imports'], $urls);
                $bodies[$url] = $body; $file = $files[$url];
                if (!is_dir(dirname($file))) { wp_mkdir_p(dirname($file)); }
                if ((!is_file($file) || !is_readable($file) || md5_file($file) !== md5($body))
                    && strlen($body) !== ultracache_safe_file_put_contents($file, $body, LOCK_EX, 'runtime imported font css')) {
                    $complete = false;
                    $warnings[] = array('url' => $url, 'message' => 'Imported font CSS could not be written; its dependent native import component remains in place.');
                }
            }
            // A real write failure makes these mutually dependent cycle URLs
            // unusable. Other independent components still finish and are kept.
            if (!$complete) { continue; }
            foreach ($component as $url) {
                $targets[$url] = $urls[$url];
                $integrity = array('source' => array(), 'target' => array());
                foreach (array('sha256', 'sha384', 'sha512') as $algorithm) {
                    $integrity['source'][$algorithm] = base64_encode(hash($algorithm, $nodes[$url]['source'], true));
                    $integrity['target'][$algorithm] = base64_encode(hash($algorithm, $bodies[$url], true));
                }
                $assets[$url] = array('css_url' => $urls[$url], 'file' => $files[$url], 'integrity' => $integrity,
                    'activeCssIsMixed' => 'optimized-css' === $nodes[$url]['bucket'],
                    'sourceBytes' => strlen($nodes[$url]['source']), 'cssBytes' => strlen($bodies[$url]));
            }
        }
        foreach ($assets as $url => $asset) {
            if ($url === $source) { continue; }
            Ultra_Cache_WP::record_css_rewrite_map($url, $asset['css_url'], array('source_path' => $nodes[$url]['path'],
                'generated_path' => $asset['file'], 'optimization_type' => 'runtime-font-css', 'content_hash' => md5_file($asset['file'])));
        }
        $this->report_runtime_font_import_warnings($warnings);
        if (!isset($assets[$source])) { $failure = 'import-asset-write'; return array(); }
        $assets[$source]['warnings'] = $warnings;
        if ($runtime && !empty($policy['font_display_css'])) {
            $faces = array();
            foreach ($nodes as $node) { $faces = array_merge($faces, $this->runtime_font_display_faces($node['source'])); }
            $assets[$source]['displayFaces'] = $faces;
        }
        return $assets[$source];
    }

    private function report_runtime_font_import_warnings(array $warnings)
    {
        foreach ($warnings as $warning) {
            try {
                $saved = Ultra_Cache_Error_History::record('font_css', 'import_preparation_failed', $warning['message'],
                    array('url' => $warning['url'], 'stage' => 'runtime-imports'));
                if (!$saved) { error_log('UltraCache runtime font import: ' . $warning['message'] . ' Diagnostic storage failed: ' . Ultra_Cache_Error_History::get_record_error()); }
            } catch (\Throwable $error) {
                // The same actual warning remains in the response for the
                // existing durable frontend reporter; diagnostics cannot veto CSS.
            }
        }
    }
}
