<?php
/**
 * CSS bundle paths, SQL selections, runtime statistics, and build metadata.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_CSS_Bundle_Storage_Trait
{

/** @var array<string,bool> */
private $frontpage_css_manifest_freshness_cache_current_request = array();

private function get_frontpage_css_dir()
    {
        return ultracache_generated_asset_dir('css-bundles');
    }

private function get_css_bundle_registry_identity()
    {
        return $this->get_frontpage_css_dir() . 'registry';
    }

private function get_css_bundle_manifest_max_entries()
    {
        // Warmed pages retain their usable bundle lookup. Only an explicit
        // site extension may choose to limit the per-page manifest entries.
        $max = apply_filters('ultracache_css_bundle_manifest_max_entries', null);
        return null === $max ? null : max(0, (int) $max);
    }

private function normalize_frontpage_css_source_urls_for_manifest(array $source_urls)
    {
        $normalized = array();
        foreach ($source_urls as $source_url) {
            $url = trim((string) $source_url);
            if ('' === $url) {
                continue;
            }
            $normalized[$url] = true;
        }
        return array_keys($normalized);
    }

private function ultracache_build_frontpage_css_source_fingerprint($source_url, $contents = null)
    {
        $url = trim((string) $source_url);
        if ('' === $url) {
            return array();
        }

        $path = $this->resolve_local_path_from_public_url($url);
        if ('' === (string) $path || !is_readable((string) $path)) {
            return array();
        }

        $resolved_path = realpath((string) $path);
        $canonical_path = false !== $resolved_path ? (string) $resolved_path : (string) $path;
        $canonical_path = wp_normalize_path($canonical_path);
        if ('' === $canonical_path) {
            return array();
        }

        clearstatcache(true, (string) $path);
        $bytes = function_exists('ultracache_safe_filesize')
            ? (int) ultracache_safe_filesize((string) $path, 'frontpage_css_manifest_source_fingerprint')
            : (int) filesize((string) $path);
        $mtime = function_exists('ultracache_safe_filemtime')
            ? (int) ultracache_safe_filemtime((string) $path, 'frontpage_css_manifest_source_fingerprint')
            : (int) filemtime((string) $path);
        if ($bytes < 0 || $mtime <= 0) {
            return array();
        }
        // Equal size and mtime do not establish equal stylesheet content.
        $digest = is_string($contents) ? hash('sha256', $contents) : hash_file('sha256', (string) $path);
        if (is_string($contents)) { $bytes = strlen($contents); }
        if (!is_string($digest)) { return array(); }

        return array(
            'url' => $url,
            'pathHash' => hash('sha256', $canonical_path),
            'mtime' => $mtime,
            'bytes' => $bytes,
            'sha256' => $digest,
        );
    }

private function ultracache_normalize_frontpage_css_source_fingerprints_for_manifest(array $fingerprints)
    {
        $normalized = array();
        foreach ($fingerprints as $fingerprint) {
            if (!is_array($fingerprint)) {
                continue;
            }

            $url = trim((string) ($fingerprint['url'] ?? ''));
            $path_hash = strtolower(trim((string) ($fingerprint['pathHash'] ?? '')));
            $mtime = isset($fingerprint['mtime']) ? (int) $fingerprint['mtime'] : 0;
            $bytes = isset($fingerprint['bytes']) ? (int) $fingerprint['bytes'] : -1;
            $digest = (string) ($fingerprint['sha256'] ?? '');
            if ('' === $url || 1 !== preg_match('/^[a-f0-9]{64}$/', $path_hash) || $mtime <= 0 || $bytes < 0 || 1 !== preg_match('/^[a-f0-9]{64}$/', $digest)) {
                continue;
            }

            $record = array(
                'url' => $url,
                'pathHash' => $path_hash,
                'mtime' => $mtime,
                'bytes' => $bytes,
                'sha256' => $digest,
            );
            if (isset($normalized[$url]) && $normalized[$url] !== $record) { return array(); }
            $normalized[$url] = $record;
        }

        ksort($normalized, SORT_STRING);
        return array_values($normalized);
    }

private function ultracache_build_frontpage_css_source_fingerprints(array $source_urls)
    {
        $source_urls = $this->normalize_frontpage_css_source_urls_for_manifest($source_urls);
        $fingerprints = array();
        foreach ($source_urls as $source_url) {
            $fingerprint = $this->ultracache_build_frontpage_css_source_fingerprint($source_url);
            if (empty($fingerprint)) {
                return array();
            }
            $fingerprints[] = $fingerprint;
        }

        return $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest($fingerprints);
    }

private function ultracache_is_frontpage_css_manifest_source_fresh(array $entry, &$current_inputs = null)
    {
        $source_urls = $this->normalize_frontpage_css_source_urls_for_manifest((array) ($entry['sourceUrls'] ?? array()));
        $expected = $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest((array) ($entry['sourceFingerprints'] ?? array()));
        $image_urls = $this->normalize_frontpage_css_source_urls_for_manifest((array) ($entry['imageSourceUrls'] ?? array()));
        $image_expected = $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest((array) ($entry['imageSourceFingerprints'] ?? array()));
        if (empty($source_urls) || count($source_urls) !== count($expected) || count($image_urls) !== count($image_expected)) { return false; }
        $cache_payload = wp_json_encode(array($expected, $image_expected));
        $cache_key = is_string($cache_payload) ? hash('sha256', $cache_payload) : '';
        if ('' !== $cache_key && array_key_exists($cache_key, $this->frontpage_css_manifest_freshness_cache_current_request)) {
            if (!$this->frontpage_css_manifest_freshness_cache_current_request[$cache_key]) { return false; }
        } else {
            if (!is_array($current_inputs)) { $current_inputs = array(); }
            $actual = array();
            foreach (array($source_urls, $image_urls) as $urls) {
                $facts = array();
                foreach ($urls as $source_url) {
                    if (!array_key_exists($source_url, $current_inputs)) { $current_inputs[$source_url] = $this->ultracache_build_frontpage_css_source_fingerprint($source_url); }
                    $facts[] = $current_inputs[$source_url];
                }
                $actual[] = $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest($facts);
            }
            $fresh = $expected === $actual[0] && $image_expected === $actual[1];
            if ('' !== $cache_key) { $this->frontpage_css_manifest_freshness_cache_current_request[$cache_key] = $fresh; }
            if (!$fresh) { return false; }
        }
        foreach ((array) ($entry['leftover']['missingSourceUrls'] ?? array()) as $missing_url) {
            $path = $this->resolve_local_path_from_public_url($missing_url);
            if ('' !== $path && is_readable($path)) { return false; }
        }
        foreach ((array) ($entry['fontChoices']['ttf'] ?? array()) as $font_url => $preferred) {
            if ($this->find_same_path_preferred_font_url_for_ttf_url($font_url) !== $preferred) { return false; }
        }
        foreach ((array) ($entry['fontChoices']['imports'] ?? array()) as $choice) {
            if ($this->prepare_css_import_rule_for_bundle(...$choice['args']) !== $choice['result']) { return false; }
        }
        // A source mismatch must not start work for obsolete image references.
        // Ready lookups always run in the caller's current asset/result context.
        $image_variants = (array) ($entry['imageVariantUrls'] ?? array());
        if ($image_variants) {
            $converter = Ultra_Cache_Media_Converter::get_instance();
            foreach ($image_variants as $image_url => $variants) {
                if ($converter->get_css_image_variant_urls($image_url) !== $variants) { return false; }
            }
        }
        return true;
    }

/** Only settings which select or transform the bundle's captured sources. */
private function get_css_bundle_build_settings_identity($mode = null)
    {
        $settings = $this->get_settings();
        $relevant = array_intersect_key($settings, array_flip(array(
            'css_minification', 'css_minification_exclude_list', 'homepage_css_bundle_exclude_list', 'google_fonts_swap', 'google_fonts_local_optimization',
            'self_hosted_font_css_optimization', 'delay_icon_fonts', 'delay_icon_fonts_list',
            'delay_icon_fonts_exclude_list', 'delay_icon_fonts_auto_detect',
            'async_external_css', 'async_external_css_exclude_list', 'critical_request_chain_relief', 'delay_js_include_list', 'async_css_include_list',
            'async_css', 'aggressive_async_css', 'font_mix_css_bundle_async', 'async_css_exclude_list',
            'asset_cleanup_woo_product_assets', 'asset_cleanup_product_filter_assets',
            'asset_cleanup_woo_blocks_css', 'asset_cleanup_exclude_list', 'slider_safe_mode', 'protect_wpbakery_animations', 'media_optimization_enabled')));
        if (!empty($settings['media_optimization_enabled'])) {
            $relevant += array_intersect_key($settings, array_flip(array('media_output_mode', 'media_fallback_format',
                'media_quality', 'media_generate_on_demand', 'media_ignore_color_profile_preservation')));
        }
        $relevant['mode'] = null === $mode ? ($settings['homepage_css_bundle_mode'] ?? 'safe') : $mode;
        $relevant['ordered_source_revision'] = 7; // Preserve source SRI before consolidation.
        ksort($relevant);
        return hash('sha256', serialize($relevant));
    }

private function build_frontpage_css_manifest_entry($url, array $prepared)
    {
        $source_urls = $this->normalize_frontpage_css_source_urls_for_manifest((array) ($prepared['sourceUrls'] ?? array()));
        $source_fingerprints = array_key_exists('sourceFingerprints', $prepared)
            ? $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest($prepared['sourceFingerprints'])
            : $this->ultracache_build_frontpage_css_source_fingerprints($source_urls);
        $image_sources = array();
        foreach ((array) ($prepared['imageSourceFingerprints'] ?? array()) as $snapshot) {
            $image_url = $snapshot['url'];
            $image_sources[$image_url] = isset($image_sources[$image_url]) && $image_sources[$image_url] !== $snapshot
                ? array('url' => $image_url) : $snapshot;
        }
        return array(
            'normalizedUrl' => $this->normalize_url((string) $url),
            'bundleFile' => (string) ($prepared['bundleFile'] ?? ''),
            'bundleUrl' => (string) ($prepared['bundleUrl'] ?? ''),
            'orderedFormat' => (int) ($prepared['orderedFormat'] ?? 0),
            'bundles' => (array) ($prepared['bundles'] ?? array()),
            'sourceUrls' => $source_urls,
            'sourceFingerprints' => $source_fingerprints,
            'imageSourceUrls' => $this->normalize_frontpage_css_source_urls_for_manifest(array_column($image_sources, 'url')),
            'imageSourceFingerprints' => $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest($image_sources),
            'imageVariantUrls' => (array) ($prepared['imageVariantUrls'] ?? array()),
            'fontChoices' => (array) ($prepared['fontChoices'] ?? array()),
            'sourceInputIdentity' => (string) ($prepared['sourceInputIdentity'] ?? ''),
            'leftover' => (array) ($prepared['leftover'] ?? array()),
            'sourceCount' => count($source_urls),
            'bundleCount' => (int) ($prepared['bundleCount'] ?? 1),
            'mode' => (string) ($prepared['mode'] ?? 'safe'),
            'buildSettingsIdentity' => $this->get_css_bundle_build_settings_identity($prepared['mode'] ?? 'safe'),
            'bundleSignature' => (string) ($prepared['bundleSignature'] ?? ''),
            'bundleContentHash' => (string) ($prepared['bundleContentHash'] ?? ''),
            'delayedFontFile' => (string) ($prepared['delayedFontFile'] ?? ''),
            'delayedFontUrl' => (string) ($prepared['delayedFontUrl'] ?? ''),
            'delayedFontBytes' => isset($prepared['delayedFontBytes']) ? (int) $prepared['delayedFontBytes'] : 0,
            'delayedFontFaceBlocks' => isset($prepared['delayedFontFaceBlocks']) ? (int) $prepared['delayedFontFaceBlocks'] : 0,
            'sourceBytesTotal' => isset($prepared['sourceBytesTotal']) ? (int) $prepared['sourceBytesTotal'] : 0,
            'time' => current_time('timestamp'),
            'time_mysql' => current_time('mysql'),
        );
    }

private function compact_frontpage_css_manifest_entry(array $entry)
    {
        if (empty($entry)) {
            return array();
        }

        $source_urls = $this->normalize_frontpage_css_source_urls_for_manifest((array) ($entry['sourceUrls'] ?? array()));
        if (empty($source_urls) && !empty($entry['sourceDetails']) && is_array($entry['sourceDetails'])) {
            foreach ((array) $entry['sourceDetails'] as $detail) {
                if (is_array($detail) && !empty($detail['url'])) {
                    $source_urls[] = (string) $detail['url'];
                }
            }
            $source_urls = $this->normalize_frontpage_css_source_urls_for_manifest($source_urls);
        }

        $source_fingerprints = $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest((array) ($entry['sourceFingerprints'] ?? array()));

        $compact = array(
            'normalizedUrl' => isset($entry['normalizedUrl']) ? (string) $entry['normalizedUrl'] : '',
            'bundleFile' => isset($entry['bundleFile']) ? (string) $entry['bundleFile'] : '',
            'bundleUrl' => isset($entry['bundleUrl']) ? (string) $entry['bundleUrl'] : '',
            'orderedFormat' => (int) ($entry['orderedFormat'] ?? 0),
            'sourceSequence' => (array) ($entry['sourceSequence'] ?? array()),
            'sourceUrls' => $source_urls,
            'sourceFingerprints' => $source_fingerprints,
            'imageSourceUrls' => $this->normalize_frontpage_css_source_urls_for_manifest((array) ($entry['imageSourceUrls'] ?? array())),
            'imageSourceFingerprints' => $this->ultracache_normalize_frontpage_css_source_fingerprints_for_manifest((array) ($entry['imageSourceFingerprints'] ?? array())),
            'imageVariantUrls' => (array) ($entry['imageVariantUrls'] ?? array()),
            'fontChoices' => (array) ($entry['fontChoices'] ?? array()),
            'sourceInputIdentity' => (string) ($entry['sourceInputIdentity'] ?? ''),
            'leftover' => (array) ($entry['leftover'] ?? array()),
            'sourceCount' => isset($entry['sourceCount']) ? max(0, (int) $entry['sourceCount']) : count($source_urls),
            'bundleCount' => isset($entry['bundleCount']) ? max(0, (int) $entry['bundleCount']) : 1,
            'mode' => isset($entry['mode']) ? (string) $entry['mode'] : 'safe',
            'buildSettingsIdentity' => (string) ($entry['buildSettingsIdentity'] ?? ''),
            'bundleSignature' => isset($entry['bundleSignature']) ? (string) $entry['bundleSignature'] : '',
            'bundleContentHash' => isset($entry['bundleContentHash']) ? (string) $entry['bundleContentHash'] : '',
            'htmlLifetimeSeconds' => max(0, (int) ($entry['htmlLifetimeSeconds'] ?? 0)),
            'delayedFontFile' => isset($entry['delayedFontFile']) ? (string) $entry['delayedFontFile'] : '',
            'delayedFontUrl' => isset($entry['delayedFontUrl']) ? (string) $entry['delayedFontUrl'] : '',
            'delayedFontBytes' => isset($entry['delayedFontBytes']) ? max(0, (int) $entry['delayedFontBytes']) : 0,
            'delayedFontFaceBlocks' => isset($entry['delayedFontFaceBlocks']) ? max(0, (int) $entry['delayedFontFaceBlocks']) : 0,
            'sourceBytesTotal' => isset($entry['sourceBytesTotal']) ? max(0, (int) $entry['sourceBytesTotal']) : 0,
            'time' => isset($entry['time']) ? max(0, (int) $entry['time']) : 0,
            'time_mysql' => isset($entry['time_mysql']) ? (string) $entry['time_mysql'] : '',
        );

        if (!empty($entry['bundles'])) {
            $compact['bundles'] = array_map(array($this, 'compact_frontpage_css_manifest_entry'), $entry['bundles']);
        }

        if ('' === $compact['normalizedUrl'] && !empty($entry['url'])) {
            $compact['normalizedUrl'] = $this->normalize_url((string) $entry['url']);
        }
        if ($compact['sourceCount'] <= 0) {
            $compact['sourceCount'] = count($source_urls);
        }

        return $compact;
    }

private function get_default_frontpage_css_stats()
    {
        return array(
            'scanned' => 0,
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
    }

/** Preserve the native SQL cause in the existing write diagnostics and history. */
private function report_css_store_failure($failure)
    {
        if (!is_wp_error($failure)) { return false; }
        $context = (array) $failure->get_error_data();
        $this->set_atomic_write_error($failure->get_error_code(), $failure->get_error_message(), $context);
        $this->set_cache_write_error($failure->get_error_code(), $failure->get_error_message(), $context);
        Ultra_Cache_Error_History::record('css_bundle', $failure->get_error_code(), $failure->get_error_message(), $context);
        return false;
    }

/** Commit one URL delta under the common publication/family mutation owner. */
private function commit_frontpage_css_manifest_entry($url, $entry, $mode = null, $source = null, &$node_key = null)
    {
        $key = $this->get_css_bundle_manifest_key($url, $mode, $entry['leftover']['inputIdentity'] ?? '');
        if ('' === $key) { return false; }
        $identity = $this->get_css_bundle_registry_identity();
        $owner = $this->acquire_page_cache_variant_family_lock($identity);
        if (empty($owner['acquired'])) { return false; }
        try {
            if (null !== $source && !$this->page_cache_source_is_current($source, $identity)) { return false; }
            $maximum = $this->get_css_bundle_manifest_max_entries();
            $previous = Ultra_Cache_CSS_Build_Store::references(null === $maximum ? $key : null);
            if (is_wp_error($previous)) { return $this->report_css_store_failure($previous); }
            if (null === $entry) {
                $saved = Ultra_Cache_CSS_Build_Store::forget($key);
            } else {
                $entry['htmlLifetimeSeconds'] = $this->get_css_bundle_cleanup_grace_seconds();
                $saved = Ultra_Cache_CSS_Build_Store::publish($key, $this->compact_frontpage_css_manifest_entry($entry), $node_key);
            }
            if (is_wp_error($saved)) { return $this->report_css_store_failure($saved); }
            $trimmed = Ultra_Cache_CSS_Build_Store::trim($maximum);
            if (is_wp_error($trimmed)) { return $this->report_css_store_failure($trimmed); }
            $active = Ultra_Cache_CSS_Build_Store::active_assets(array_column($previous, 'asset_key'));
            if (is_wp_error($active)) { return $this->report_css_store_failure($active); }
            $success = true;
            foreach ($previous as $reference) {
                if (!isset($active[$reference['asset_key']]) && !$this->retire_css_bundle_file($reference['file_path'], true, $reference['html_lifetime'])) { $success = false; }
            }
            $this->frontpage_css_manifest_freshness_cache_current_request = array();
            return $success;
        } finally {
            $this->release_page_cache_variant_family_lock($owner);
        }
    }

private function normalize_css_bundle_entry_for_manifest(array $entry)
    {
        if (!empty($entry['orderedFormat'])) {
            $entry['bundles'] = array_filter((array) ($entry['bundles'] ?? array()), array($this, 'normalize_css_bundle_entry_for_manifest'));
            return $entry['bundles'] ? $entry : array();
        }
        if (empty($entry['bundleFile']) || !is_readable((string) $entry['bundleFile']) || filesize((string) $entry['bundleFile']) <= 0) {
            return array();
        }

        // A face count can describe in-place delayed groups in the main bundle.
        // Only an actual companion reference requires a companion file.
        if (!empty($entry['delayedFontUrl']) || !empty($entry['delayedFontFile'])) {
            $delayed_file = isset($entry['delayedFontFile']) ? (string) $entry['delayedFontFile'] : '';
            if ('' === $delayed_file || !is_readable($delayed_file) || filesize($delayed_file) <= 0) {
                return array();
            }
        }

        return $entry;
    }

private function get_css_bundle_manifest_key($url, $mode = null, $input_identity = '')
    {
        $normalized = $this->normalize_url((string) $url);
        // Resource results remain reusable when this document has no HTML cache key.
        if ('' === $normalized && 'leftover' === $mode && '' !== $input_identity) { return 'leftover:' . $input_identity; }
        if ('' === $normalized && $this->is_cacheable_local_url($url)) {
            // A CSS result does not grant HTML cache eligibility. Preserve the
            // exact query context instead of aliasing it to the queryless page.
            $normalized = explode('#', (string) $url, 2)[0];
            return 'css-url:' . md5($normalized) . (null === $mode ? '' : ':' . $mode);
        }
        return '' === $normalized ? '' : md5($normalized) . (null === $mode ? '' : ':' . $mode);
    }

private function get_frontpage_css_manifest_entry($url = '', $mode = null, $input_identity = '')
    {
        $url = '' !== (string) $url ? (string) $url : $this->get_current_request_url();
        $key = $this->get_css_bundle_manifest_key($url, $mode, $input_identity);
        if ('' === $key) { return array(); }
        // Preserve the short consistent SQL snapshot, but a read that overlaps
        // Purge All simply uses native styles. It is not a rejected producer.
        $owner = $this->acquire_page_cache_variant_family_lock($this->get_css_bundle_registry_identity(), true);
        if (empty($owner['acquired'])) { return array(); }
        try {
            $entry = Ultra_Cache_CSS_Build_Store::get($key);
        } finally {
            $this->release_page_cache_variant_family_lock($owner);
        }
        if (is_wp_error($entry)) { $this->report_css_store_failure($entry); return array(); }
        // The SQL node snapshot is immutable. Font/import and image validation
        // can acquire their own publication owners; never run that work while
        // retaining the registry mutation mutex. Asset retirement keeps its
        // existing HTML lifetime and all physical/source checks still run.
        $settings_identity = $this->get_css_bundle_build_settings_identity($mode);
        $current_inputs = array();
        $validate = function ($candidate) use ($input_identity, $settings_identity, &$current_inputs) {
            if ('' !== $input_identity && (($candidate['sourceInputIdentity'] ?? '') ?: ($candidate['leftover']['inputIdentity'] ?? '')) !== $input_identity) { return array(); }
            $candidate = $this->normalize_css_bundle_entry_for_manifest($candidate);
            if (empty($candidate) || ($candidate['buildSettingsIdentity'] ?? '') !== $settings_identity
                || empty($candidate['bundleUrl']) || empty($candidate['sourceUrls']) || !is_array($candidate['sourceUrls'])) { return array(); }
            return $this->ultracache_is_frontpage_css_manifest_source_fresh($candidate, $current_inputs) ? $candidate : array();
        };
        $selected = $validate($entry);
        if ($selected || 'leftover' !== $mode || '' === $input_identity) { return $selected; }
        $cursor = '';
        do {
            $owner = $this->acquire_page_cache_variant_family_lock($this->get_css_bundle_registry_identity(), true);
            if (empty($owner['acquired'])) { return array(); }
            try {
                $page = Ultra_Cache_CSS_Build_Store::candidate_page($input_identity, $settings_identity, $cursor, $key);
            } finally {
                $this->release_page_cache_variant_family_lock($owner);
            }
            if (is_wp_error($page)) { $this->report_css_store_failure($page); return array(); }
            foreach ($page['entries'] as $candidate) {
                $selected = $validate($candidate);
                if ($selected) { return $selected; }
            }
            $cursor = $page['cursor'];
        } while (!$page['done']);
        return array();
    }
}
