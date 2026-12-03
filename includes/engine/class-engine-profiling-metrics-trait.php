<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Profiling_Metrics_Trait
{
    use Ultra_Cache_Engine_Profile_Document_Trait;

    /** @var bool|null */
    private $store_profile_enabled = null;

    /** @var array<string, mixed> */
    private $store_profile = array();

    /** @var float */
    private $store_profile_started_at = 0.0;

    /** @var array<int, array<string, mixed>> */
    private $store_profile_request_checkpoints = array();

    /** @var float */
    private $store_profile_last_checkpoint_at = 0.0;

    /**  bool */
    private $store_profile_shutdown_written = false;

    /** @var array<int, array<string, mixed>> */
    private $deferred_store_post_response_actions = array();

    public function profile_init_checkpoint()
    {
        $this->profile_request_checkpoint('init');
    }

    public function profile_wp_loaded_checkpoint()
    {
        $this->profile_request_checkpoint('wp_loaded');
    }

    public function profile_template_redirect_checkpoint()
    {
        $this->profile_request_checkpoint('template_redirect_start');
    }

    public function profile_wp_enqueue_scripts_start_checkpoint()
    {
        $this->profile_request_checkpoint('wp_enqueue_scripts_start');
    }

    public function profile_wp_enqueue_scripts_end_checkpoint()
    {
        $this->profile_request_checkpoint('wp_enqueue_scripts_end');
    }

    private function get_store_profile_request_started_at()
    {
        if (isset($_SERVER['REQUEST_TIME_FLOAT']) && is_numeric($_SERVER['REQUEST_TIME_FLOAT'])) {
            return (float) $_SERVER['REQUEST_TIME_FLOAT'];
        }

        if (isset($_SERVER['REQUEST_TIME']) && is_numeric($_SERVER['REQUEST_TIME'])) {
            return (float) $_SERVER['REQUEST_TIME'];
        }

        return $this->store_profile_started_at > 0 ? (float) $this->store_profile_started_at : microtime(true);
    }

    private function profile_request_checkpoint($stage, array $extra = array())
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }

        // One collector owns complete redaction and authoritative measured fields.
        if (function_exists('ultracache_request_profile_checkpoint')) {
            ultracache_request_profile_checkpoint($stage, $extra);
        }
    }

    private function profile_settings_request_checkpoint($stage, array $extra = array())
    {
        if (function_exists('ultracache_request_profile_verbose_settings_enabled') && !ultracache_request_profile_verbose_settings_enabled()) {
            return;
        }

        $this->profile_request_checkpoint($stage, $extra);
    }

    private function get_store_profile_request_checkpoints()
    {
        $external = function_exists('ultracache_get_request_profile_checkpoints') ? ultracache_get_request_profile_checkpoints() : array();
        $checkpoints = is_array($external) ? $external : array();

        if (empty($checkpoints)) {
            return array();
        }

        $indexed = array();
        foreach ($checkpoints as $index => $checkpoint) {
            if (!is_array($checkpoint)) {
                continue;
            }
            $checkpoint['_ultracache_order'] = $index;
            $indexed[] = $checkpoint;
        }

        usort($indexed, function ($a, $b) {
            $a_ms = isset($a['at_ms']) ? (int) $a['at_ms'] : 0;
            $b_ms = isset($b['at_ms']) ? (int) $b['at_ms'] : 0;
            if ($a_ms === $b_ms) {
                return (int) ($a['_ultracache_order'] ?? 0) <=> (int) ($b['_ultracache_order'] ?? 0);
            }
            return $a_ms <=> $b_ms;
        });

        $previous_at = 0;
        foreach ($indexed as $i => $checkpoint) {
            $at = isset($checkpoint['at_ms']) ? (int) $checkpoint['at_ms'] : 0;
            $checkpoint['since_previous_ms'] = 0 === $i ? $at : max(0, $at - $previous_at);
            unset($checkpoint['_ultracache_order']);
            $indexed[$i] = $checkpoint;
            $previous_at = $at;
        }

        return $indexed;
    }

    private function get_store_profile_request_phase_summary(array $checkpoints)
    {
        $wanted = array(
            'plugin_file_loaded',
            'ultracache_wp_construct_start',
            'ultracache_dependencies_loaded',
            'ultracache_hooks_registered',
            'plugins_loaded_p-1000',
            'plugins_loaded_p0',
            'plugins_loaded_p5_components',
            'engine_construct',
            'plugins_loaded_p18_before_reconcile',
            'plugins_loaded_p19_before_page_cache_reconcile',
            'page_cache_reconcile_skipped',
            'page_cache_reconcile_light_start',
            'page_cache_reconcile_light_end',
            'page_cache_reconcile_full_start',
            'advanced_cache_setup_template_read_start',
            'advanced_cache_setup_template_read_end',
            'advanced_cache_setup_existing_read_start',
            'advanced_cache_setup_existing_read_end',
            'advanced_cache_setup_unchanged',
            'advanced_cache_setup_write_temp_start',
            'advanced_cache_setup_write_temp_end',
            'advanced_cache_setup_rename_start',
            'advanced_cache_setup_rename_end',
            'page_cache_reconcile_full_end',
            'plugins_loaded_p20_before_object_cache_reconcile',
            'plugins_loaded_p22_after_reconcile',
            'plugins_loaded_end',
            'setup_theme_start',
            'setup_theme_end',
            'after_setup_theme_start',
            'after_setup_theme_end',
            'init_start',
            'init',
            'init_end',
            'wp_loaded_start',
            'wp_loaded',
            'wp_loaded_end',
            'template_redirect_global_start',
            'template_redirect_start',
            'maybe_start_buffering_start',
            'maybe_start_buffering_after_reentry_check',
            'maybe_start_buffering_before_should_bypass',
            'maybe_start_buffering_after_should_bypass',
            'early_hit_check_start',
            'early_hit_check_end',
            'page_generation_lock_before',
            'page_generation_lock_checked',
            'send_debug_headers_start',
            'send_debug_headers_end',
            'buffer_start',
            'diagnostic_fallback_output_buffer_started',
            'diagnostic_fallback_output_buffer_flush_start',
            'diagnostic_fallback_output_buffer_callback',
            'diagnostic_fallback_output_buffer_store_start',
            'cache_output_callback_start',
            'cache_output_callback_end',
            'output_buffer_callback_missing',
            'shutdown_start',
            'shutdown_end',
        );

        $by_stage = array();
        foreach ($checkpoints as $checkpoint) {
            if (!is_array($checkpoint) || empty($checkpoint['stage'])) {
                continue;
            }
            $stage = (string) $checkpoint['stage'];
            if (!isset($by_stage[$stage])) {
                $by_stage[$stage] = isset($checkpoint['at_ms']) ? (int) $checkpoint['at_ms'] : 0;
            }
        }

        $summary = array();
        $previous_stage = '';
        $previous_ms = null;
        foreach ($wanted as $stage) {
            if (!isset($by_stage[$stage])) {
                continue;
            }
            $at = (int) $by_stage[$stage];
            $summary[] = array(
                'stage' => $stage,
                'at_ms' => $at,
                'since_previous_wanted_ms' => null === $previous_ms ? $at : max(0, $at - (int) $previous_ms),
                'previous_stage' => $previous_stage,
            );
            $previous_stage = $stage;
            $previous_ms = $at;
        }

        return $summary;
    }

    private function get_store_profile_callback_timings()
    {
        if (function_exists('ultracache_get_request_profile_callback_timings')) {
            $timings = ultracache_get_request_profile_callback_timings();
            return is_array($timings) ? $timings : array();
        }

        return array();
    }

    private function get_store_profile_callback_timing_summary()
    {
        if (function_exists('ultracache_get_request_profile_callback_timing_summary')) {
            $summary = ultracache_get_request_profile_callback_timing_summary();
            return is_array($summary) ? $summary : array();
        }

        return array();
    }

    private function get_store_profile_settings_snapshot()
    {
        $settings = $this->get_settings();
        return array(
            'homepage_css_bundle' => !empty($settings['homepage_css_bundle']),
            'homepage_css_bundle_inline' => !empty($settings['homepage_css_bundle_inline']),
            'homepage_css_bundle_mode' => isset($settings['homepage_css_bundle_mode']) ? (string) $settings['homepage_css_bundle_mode'] : '',
            'css_bundle_scope' => isset($settings['css_bundle_scope']) ? (string) $settings['css_bundle_scope'] : '',
            'page_css_bundle_on_entry' => !empty($settings['page_css_bundle_on_entry']),
            'page_css_bundle_async_on_entry' => !empty($settings['page_css_bundle_async_on_entry']),
            'async_css' => !empty($settings['async_css']),
            'aggressive_async_css' => !empty($settings['aggressive_async_css']),
            'defer_js' => !empty($settings['defer_js']),
            'defer_all_js' => !empty($settings['defer_all_js']),
            'delay_safe_third_party_js' => !empty($settings['delay_safe_third_party_js']),
            'delay_non_critical_js' => !empty($settings['delay_non_critical_js']),
            'lcp_image_priority' => !empty($settings['lcp_image_priority']),
            'lcp_boundary_defer' => !empty($settings['lcp_boundary_defer']),
            'slider_safe_mode' => !empty($settings['slider_safe_mode']),
        );
    }

    private function get_store_profile_css_bundle_context(array $styles = array())
    {
        $context = $this->get_store_profile_main_css_bundle_context();
        $details = array();
        foreach ($context['source_top'] as $detail) {
            $detail['bundleRoles'] = array('main');
            $details[] = $detail;
        }
        // These are the actual sources consumed by this request's builders.
        // Font-Mix also operates independently of the main bundle.
        foreach (array('leftover_css_bundle' => 'remaining', 'font_mix_css_bundle' => 'font-mix') as $name => $role) {
            $bundle = $this->store_profile[$name] ?? array();
            if (empty($bundle['success'])) { continue; }
            $sources = $bundle['source_details'] ?? array();
            if (!$sources && !empty($bundle['source_urls'])) {
                $sources = $this->build_css_bundle_source_details_from_urls($bundle['source_urls']);
            }
            foreach ($sources as $detail) {
                $detail['bundleRoles'] = array($role);
                $details[] = $detail;
            }
        }
        $details = $this->normalize_css_bundle_source_details($details);
        $context['main_source_bytes_total'] = $context['source_bytes_total'];
        $context['source_top'] = $details;
        $context['all_source_count'] = count($details);
        $context['source_control_ready'] = !empty($details);
        $context['source_bytes_total'] = $this->sum_css_bundle_source_detail_bytes($details);
        $context['largest_source_bytes'] = (int) ($details[0]['bytes'] ?? 0);
        $context['largest_source_url'] = (string) ($details[0]['url'] ?? '');
        // A diagnostic must inventory the page even when no bundle was built.
        // Keep actual bundle membership separate for Wizard/profile consumers.
        foreach ($styles as $style) {
            if (!empty($style['isBundle']) || empty($style['url'])) { continue; }
            $url = $this->absolutize_public_resource_url($style['url'], $this->get_current_request_url());
            $source = $this->build_css_bundle_source_details_from_urls(array($url));
            if (!$source) { continue; }
            $source[0]['outsideBundle'] = true;
            $source[0]['renderBlocking'] = !empty($style['renderBlocking']);
            $details[] = $source[0];
        }
        $context['stylesheet_sources'] = $this->normalize_css_bundle_source_details($details);
        return $context;
    }

    private function get_store_profile_main_css_bundle_context()
    {
        $context = array(
            'entry_url' => '',
            'bundle_url' => '',
            'bundle_file' => '',
            'bundle_file_exists' => false,
            'bundle_file_bytes' => 0,
            'source_url_count' => 0,
            'source_bytes_total' => 0,
            'largest_source_bytes' => 0,
            'largest_source_url' => '',
            'source_top' => array(),
            'mode' => '',
            'large_bundle_warning' => false,
            'very_large_bundle_warning' => false,
            'source_control_ready' => false,
        );

        $settings = $this->get_settings();
        if (empty($settings['homepage_css_bundle'])) {
            return $context;
        }

        $scope = $this->get_css_bundle_scope($settings);
        $current_url = $this->get_current_request_url();
        $entry_url = $current_url;
        if ('homepage' === $scope || 'shared' === $scope) {
            $entry_url = home_url('/');
        }
        $context['entry_url'] = (string) $entry_url;

        $entry = $this->get_frontpage_css_manifest_entry($entry_url);
        if (empty($entry)) {
            return $context;
        }

        $bundle_file = isset($entry['bundleFile']) ? (string) $entry['bundleFile'] : (isset($entry['file']) ? (string) $entry['file'] : '');
        $context['bundle_url'] = isset($entry['bundleUrl']) ? (string) $entry['bundleUrl'] : '';
        $context['bundle_file'] = $bundle_file;
        $context['bundle_file_exists'] = ('' !== $bundle_file && is_readable($bundle_file));
        $context['bundle_file_bytes'] = $context['bundle_file_exists'] ? (int) filesize($bundle_file) : 0;
        if (!empty($entry['bundles'])) {
            $context['bundle_urls'] = array_column($entry['bundles'], 'bundleUrl');
            $context['bundle_files'] = array_column($entry['bundles'], 'bundleFile');
            $context['bundle_file_bytes'] = array_sum(array_map(static fn($file) => is_readable($file) ? (int) filesize($file) : 0, $context['bundle_files']));
            $context['bundle_file_exists'] = !in_array(false, array_map('is_readable', $context['bundle_files']), true);
        }
        $context['source_url_count'] = isset($entry['sourceUrls']) && is_array($entry['sourceUrls']) ? count($entry['sourceUrls']) : 0;
        $context['mode'] = isset($entry['mode']) ? (string) $entry['mode'] : '';

        $source_details = array();
        if (isset($entry['sourceDetails']) && is_array($entry['sourceDetails'])) {
            $source_details = $entry['sourceDetails'];
        } elseif (!empty($entry['sourceUrls']) && is_array($entry['sourceUrls'])) {
            $source_details = $this->build_css_bundle_source_details_from_urls((array) $entry['sourceUrls']);
        }

        $source_details = $this->normalize_css_bundle_source_details($source_details);
        $context['source_top'] = $source_details;
        $context['source_control_ready'] = !empty($context['source_top']);
        $context['source_bytes_total'] = isset($entry['sourceBytesTotal']) ? max(0, (int) $entry['sourceBytesTotal']) : $this->sum_css_bundle_source_detail_bytes($source_details);
        if (!empty($source_details[0])) {
            $context['largest_source_bytes'] = isset($source_details[0]['bytes']) ? (int) $source_details[0]['bytes'] : 0;
            $context['largest_source_url'] = isset($source_details[0]['url']) ? (string) $source_details[0]['url'] : '';
        }

        $context['large_bundle_warning'] = ($context['bundle_file_bytes'] > 153600);
        $context['very_large_bundle_warning'] = ($context['bundle_file_bytes'] > 204800);

        return $context;
    }

    private function is_ultracache_generated_css_output_url($url)
    {
        $path = strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH));
        if ('' === $path) {
            return false;
        }

        return ultracache_generated_asset_reference_matches($path, array('css-bundles', 'font-css', 'optimized-css'));
    }

    private function normalize_css_rewrite_map_lookup_url($url)
    {
        $url = trim((string) $url);
        if ('' === $url) {
            return '';
        }
        if (0 === strpos($url, '//')) {
            $url = (is_ssl() ? 'https:' : 'http:') . $url;
        } elseif (0 === strpos($url, '/')) {
            $url = home_url($url);
        }
        if (method_exists($this, 'normalize_public_resource_url')) {
            $normalized = $this->normalize_public_resource_url($url);
            if ('' !== $normalized) {
                return esc_url_raw((string) $normalized);
            }
        }
        return esc_url_raw($url);
    }

    private function map_generated_css_detail_to_original_source(array $detail)
    {
        $url = isset($detail['url']) ? $this->normalize_css_rewrite_map_lookup_url((string) $detail['url']) : '';
        if ('' === $url || !$this->is_ultracache_generated_css_output_url($url)) {
            return $detail;
        }

        $source_url = '';
        $source_path = '';
        $generated_url = $url;
        $generated_path = $this->resolve_local_path_from_public_url($generated_url);
        $generated_bytes = ('' !== $generated_path && is_readable($generated_path)) ? (int) filesize($generated_path) : max(0, (int) ($detail['bytes'] ?? 0));
        $optimization_type = 'ultracache-generated-css';

        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_css_rewrite_map_by_generated_url')) {
            $row = Ultra_Cache_WP::get_css_rewrite_map_by_generated_url($generated_url);
            if (is_array($row) && !empty($row['source_url'])) {
                $source_url = $this->normalize_css_rewrite_map_lookup_url((string) $row['source_url']);
                $source_path = isset($row['source_path']) ? wp_normalize_path((string) $row['source_path']) : '';
                $optimization_type = isset($row['optimization_type']) ? sanitize_key((string) $row['optimization_type']) : $optimization_type;
            }
        }

        if ('' === $source_url) {
            $detail['generatedUrl'] = $generated_url;
            $detail['generatedBytes'] = $generated_bytes;
            $detail['generatedOutputOnly'] = true;
            $detail['suggestedExclusion'] = '';
            return $detail;
        }

        $source_bytes = ('' !== $source_path && is_readable($source_path)) ? (int) filesize($source_path) : max(0, (int) ($detail['sourceBytes'] ?? $detail['bytes'] ?? 0));
        $detail['url'] = $source_url;
        $detail['bytes'] = $source_bytes;
        $detail['generatedUrl'] = $generated_url;
        $detail['generatedBytes'] = $generated_bytes;
        $detail['generatedOptimizationType'] = $optimization_type;
        $detail['rewrittenByUltraCache'] = true;
        return $detail;
    }

    private function get_css_bundle_source_type($url)
    {
        $path = strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH));
        if (function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, ultracache_plugins_public_path())) {
            return 'plugin';
        }
        if (function_exists('ultracache_public_path_contains_any') && ultracache_public_path_contains_any($path, ultracache_themes_public_paths())) {
            return 'theme';
        }
        if (function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, ultracache_generated_asset_public_path())) {
            return 'ultracache-generated';
        }
        if (function_exists('ultracache_public_path_contains') && ultracache_public_path_contains($path, ultracache_uploads_public_path())) {
            return 'uploads';
        }
        if (function_exists('ultracache_public_path_contains') && function_exists('ultracache_content_cache_public_path') && ultracache_public_path_contains($path, ultracache_content_cache_public_path())) {
            return 'ultracache-cache';
        }
        return 'local';
    }

    private function get_css_bundle_source_exclusion_suggestion($url)
    {
        $path = (string) wp_parse_url((string) $url, PHP_URL_PATH);
        $path = trim($path);
        if ('' === $path) {
            $path = trim((string) $url);
        }
        if ('' === $path) {
            return '';
        }
        $path = rawurldecode($path);
        $path = preg_replace('/[\r\n\t]+/', '', $path);
        return trim((string) $path);
    }

    private function build_css_bundle_source_details_from_urls(array $source_urls)
    {
        $details = array();
        foreach ($source_urls as $source_url) {
            $url = trim((string) $source_url);
            if ('' === $url) {
                continue;
            }
            $path = $this->resolve_local_path_from_public_url($url);
            $bytes = ('' !== $path && is_readable($path)) ? (int) filesize($path) : 0;
            $details[] = array(
                'url' => $url,
                'bytes' => $bytes,
                'preparedBytes' => 0,
                'type' => $this->get_css_bundle_source_type($url),
            );
        }
        return $details;
    }

    private function normalize_css_bundle_source_details(array $details)
    {
        $normalized = array();
        foreach ($details as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $detail = $this->map_generated_css_detail_to_original_source($detail);
            $url = isset($detail['url']) ? trim((string) $detail['url']) : '';
            if ('' === $url) {
                continue;
            }
            $bytes = isset($detail['bytes']) ? max(0, (int) $detail['bytes']) : 0;
            $prepared_bytes = isset($detail['preparedBytes']) ? max(0, (int) $detail['preparedBytes']) : 0;
            $css_image_urls_scanned = isset($detail['cssImageUrlsScanned']) ? max(0, (int) $detail['cssImageUrlsScanned']) : 0;
            $css_image_urls_rewritten = isset($detail['cssImageUrlsRewritten']) ? max(0, (int) $detail['cssImageUrlsRewritten']) : 0;
            $css_image_urls_image_set = isset($detail['cssImageUrlsImageSet']) ? max(0, (int) $detail['cssImageUrlsImageSet']) : 0;
            $css_image_urls_skipped = isset($detail['cssImageUrlsSkipped']) ? max(0, (int) $detail['cssImageUrlsSkipped']) : 0;
            $key = $url;
            if (isset($normalized[$key])) {
                $normalized[$key]['bytes'] = max((int) $normalized[$key]['bytes'], $bytes);
                $normalized[$key]['largeSourceWarning'] = $normalized[$key]['bytes'] > 51200;
                $normalized[$key]['bundleRoles'] = array_values(array_unique(array_merge($normalized[$key]['bundleRoles'], (array) ($detail['bundleRoles'] ?? array()))));
                $normalized[$key]['outsideBundle'] = $normalized[$key]['outsideBundle'] || !empty($detail['outsideBundle']);
                $normalized[$key]['renderBlocking'] = $normalized[$key]['renderBlocking'] || !empty($detail['renderBlocking']);
                $normalized[$key]['preparedBytes'] = max((int) $normalized[$key]['preparedBytes'], $prepared_bytes);
                $normalized[$key]['cssImageUrlsScanned'] = max(0, (int) ($normalized[$key]['cssImageUrlsScanned'] ?? 0)) + $css_image_urls_scanned;
                $normalized[$key]['cssImageUrlsRewritten'] = max(0, (int) ($normalized[$key]['cssImageUrlsRewritten'] ?? 0)) + $css_image_urls_rewritten;
                $normalized[$key]['cssImageUrlsImageSet'] = max(0, (int) ($normalized[$key]['cssImageUrlsImageSet'] ?? 0)) + $css_image_urls_image_set;
                $normalized[$key]['cssImageUrlsSkipped'] = max(0, (int) ($normalized[$key]['cssImageUrlsSkipped'] ?? 0)) + $css_image_urls_skipped;
                continue;
            }
            $normalized[$key] = array(
                'url' => $url,
                'bundleRoles' => array_values(array_unique((array) ($detail['bundleRoles'] ?? array()))),
                'outsideBundle' => !empty($detail['outsideBundle']),
                'renderBlocking' => !empty($detail['renderBlocking']),
                'bytes' => $bytes,
                'preparedBytes' => $prepared_bytes,
                'type' => isset($detail['type']) ? sanitize_key((string) $detail['type']) : $this->get_css_bundle_source_type($url),
                'suggestedExclusion' => !empty($detail['generatedOutputOnly']) || 'inline-css' === ($detail['type'] ?? '') ? '' : $this->get_css_bundle_source_exclusion_suggestion($url),
                'largeSourceWarning' => ($bytes > 51200),
                'generatedUrl' => isset($detail['generatedUrl']) ? (string) $detail['generatedUrl'] : '',
                'generatedBytes' => isset($detail['generatedBytes']) ? max(0, (int) $detail['generatedBytes']) : 0,
                'generatedOptimizationType' => isset($detail['generatedOptimizationType']) ? sanitize_key((string) $detail['generatedOptimizationType']) : '',
                'rewrittenByUltraCache' => !empty($detail['rewrittenByUltraCache']),
                'generatedOutputOnly' => !empty($detail['generatedOutputOnly']),
                'cssImageUrlsScanned' => $css_image_urls_scanned,
                'cssImageUrlsRewritten' => $css_image_urls_rewritten,
                'cssImageUrlsImageSet' => $css_image_urls_image_set,
                'cssImageUrlsSkipped' => $css_image_urls_skipped,
            );
        }

        $normalized = array_values($normalized);
        usort($normalized, function ($a, $b) {
            $a_bytes = isset($a['bytes']) ? (int) $a['bytes'] : 0;
            $b_bytes = isset($b['bytes']) ? (int) $b['bytes'] : 0;
            if ($a_bytes === $b_bytes) {
                return strcmp((string) ($a['url'] ?? ''), (string) ($b['url'] ?? ''));
            }
            return ($a_bytes < $b_bytes) ? 1 : -1;
        });

        return $normalized;
    }

    private function sum_css_bundle_source_detail_bytes(array $details)
    {
        $total = 0;
        foreach ($details as $detail) {
            if (is_array($detail) && isset($detail['bytes'])) {
                $total += max(0, (int) $detail['bytes']);
            }
        }
        return (int) $total;
    }

    private function sum_store_profile_regex_group_bytes($pattern, $html, $group = 1)
    {
        if (!is_string($html) || '' === $html) {
            return 0;
        }

        $count = preg_match_all($pattern, $html, $matches);
        if (!is_int($count) || $count <= 0 || empty($matches[$group]) || !is_array($matches[$group])) {
            return 0;
        }

        $bytes = 0;
        foreach ($matches[$group] as $match) {
            $bytes += strlen((string) $match);
        }

        return (int) $bytes;
    }

    private function is_store_profiler_enabled()
    {
        if (null !== $this->store_profile_enabled) {
            return (bool) $this->store_profile_enabled;
        }

        $this->store_profile_enabled = function_exists('ultracache_request_profiler_enabled') ? ultracache_request_profiler_enabled() : false;
        return (bool) $this->store_profile_enabled;
    }



    private function get_store_profile_run_id()
    {
        $run_id = sanitize_key((string) ultracache_query_value('ultracache_profile_run'));
        if ('' === $run_id) {
            $run_id = sanitize_key((string) ultracache_server_value('HTTP_X_ULTRACACHE_PROFILE_RUN'));
        }

        return '' !== $run_id ? substr($run_id, 0, 64) : '';
    }



    /** Preserve the existing seven-day run lifetime; no hidden report-count cap. */
    private function cleanup_old_store_profile_run_records()
    {
        global $wpdb;
        $tables = $this->private_profile_tables(); if (!$tables) { return false; }
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE profile_key<>%s AND updated_at<%d AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            $tables['heads'], '', time() - 7 * DAY_IN_SECONDS));
        return false !== $deleted && $this->cleanup_private_profile_documents();
    }

    private function persist_private_store_profile($context = 'store_profile_write')
    {
        if (empty($this->store_profile) || !is_array($this->store_profile)
            || (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS)) { return false; }
        $profile = $this->normalize_private_store_profile($this->store_profile);
        if (!$profile) { $this->record_store_profile_storage_failure('encoding', $context); return false; }
        $run_id = substr(sanitize_key((string) ($profile['profile_run_id'] ?? '')), 0, 64);
        $saved = $this->save_private_profile_record($profile, $run_id, $context);
        if ($this->private_profile_storage_retired) { return false; }
        if (!$this->cleanup_old_store_profile_run_records()) {
            Ultra_Cache_Error_History::record('speed_diagnostics', 'profile_history_cleanup_failed',
                __('Old speed diagnostic reports could not be cleaned.', 'ultracache'), array('stage' => 'document_cleanup'));
        }
        return $saved;
    }

    private function normalize_private_store_profile(array $profile)
    {
        $profile = ultracache_redact_complete_diagnostic_report($profile);
        $json = wp_json_encode($profile);
        return is_string($json) && '' !== $json ? $profile : array();
    }

    /** Persist failure identity without copying the private report or SQL. */
    private function record_store_profile_storage_failure($stage, $action, $reason = '')
    {
        Ultra_Cache_Error_History::record('speed_diagnostics', 'profile_storage_failed',
            __('The speed diagnostic report could not be saved.', 'ultracache'),
            array('stage' => (string) $stage, 'action' => (string) $action, 'detail' => (string) $reason));
    }

    public function get_store_profile_by_run_id($run_id)
    {
        $run_id = substr(sanitize_key((string) $run_id), 0, 64);
        if ('' === $run_id) {
            return array();
        }

        $record = $this->read_private_profile_record($run_id);
        if ((int) ($record['updatedAt'] ?? 0) < time() - 7 * DAY_IN_SECONDS) { return array(); }
        $data = $record['payload']['profile'] ?? array();
        return is_array($data) ? $this->normalize_private_store_profile($data) : array();
    }

    public function get_last_store_profile()
    {
        $record = $this->read_private_profile_record('');
        $data = $record['payload']['profile'] ?? array();
        return is_array($data) ? $this->normalize_private_store_profile($data) : array();
    }

    public function clear_last_store_profile()
    {
        global $wpdb;
        $tables = $this->private_profile_tables(); if (!$tables) { return false; }
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE profile_key=%s AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(), $tables['heads'], ''));
        return false !== $deleted && $this->cleanup_private_profile_documents();
    }

    private function initialize_store_profile($html, $initial_stage = 'original_wordpress_html')
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }

        if (!empty($this->store_profile)) {
            return;
        }

        $html = is_string($html) ? $html : (string) $html;
        $initial_stage = sanitize_key((string) $initial_stage);
        if ('' === $initial_stage) {
            $initial_stage = 'original_wordpress_html';
        }

        $this->store_profile_started_at = microtime(true);
        $request_id = gmdate('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 10);
        $this->store_profile = array(
            'label' => __('ULTRACACHE STORE PROFILE', 'ultracache'),
            'version' => defined('ULTRACACHE_VERSION') ? ULTRACACHE_VERSION : '',
            'request_id' => $request_id,
            'profile_run_id' => $this->get_store_profile_run_id(),
            'url' => $this->get_current_request_url(),
            'bucket' => 'html',
            'started_at_utc' => gmdate('c'),
            'started_at_site' => function_exists('current_time') ? current_time('mysql') : '',
            'request_profile' => array(
                'request_started_at_ms' => 0,
                'checkpoints' => $this->get_store_profile_request_checkpoints(),
            ),
            'settings_snapshot' => $this->get_store_profile_settings_snapshot(),
            'css_bundle_context' => $this->get_store_profile_css_bundle_context(),
            'stages' => array(),
        );

        $counts = $this->collect_store_profile_html_counts($html);
        $this->store_profile['stages'][] = array_merge(array(
            'stage' => $initial_stage,
            'bytes_in' => (int) strlen($html),
            'bytes_out' => (int) strlen($html),
            'delta_bytes' => 0,
            'duration_ms' => 0,
        ), $counts);
    }

    private function start_store_profile($html)
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }

        $this->profile_request_checkpoint('store_profile_start', array('html_bytes' => is_string($html) ? strlen($html) : 0));
        $this->initialize_store_profile($html, 'original_wordpress_html');
    }

    private function start_store_profile_diagnostic_skip($reason)
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }

        $reason = sanitize_key((string) $reason);
        $this->profile_request_checkpoint('store_profile_diagnostic_skip_start', array('reason' => $reason));
        $this->initialize_store_profile('', 'diagnostic_skip_' . ('' !== $reason ? $reason : 'unknown'));
    }

    private function profile_store_stage($stage, $html, callable $callback)
    {
        if (!$this->is_store_profiler_enabled()) {
            return $callback($html);
        }

        $before = is_string($html) ? $html : (string) $html;
        $before_bytes = strlen($before);
        $start = microtime(true);
        $result = $callback($html);
        $duration_ms = (int) round((microtime(true) - $start) * 1000);

        if (!is_string($result)) {
            $result = $html;
        }

        $after = (string) $result;
        $after_bytes = strlen($after);
        $this->store_profile['stages'][] = array_merge(array(
            'stage' => sanitize_key((string) $stage),
            'bytes_in' => (int) $before_bytes,
            'bytes_out' => (int) $after_bytes,
            'delta_bytes' => (int) ($after_bytes - $before_bytes),
            'duration_ms' => $duration_ms,
        ), $this->collect_store_profile_html_counts($after));

        return $result;
    }

    private function profile_store_event($stage, $html, callable $callback)
    {
        if (!$this->is_store_profiler_enabled()) {
            return $callback($html);
        }

        $before = is_string($html) ? $html : (string) $html;
        $before_bytes = strlen($before);
        $start = microtime(true);
        $result = $callback($html);
        $duration_ms = (int) round((microtime(true) - $start) * 1000);
        $after = is_string($html) ? $html : (string) $html;
        $after_bytes = strlen($after);

        $this->store_profile['stages'][] = array_merge(array(
            'stage' => sanitize_key((string) $stage),
            'bytes_in' => (int) $before_bytes,
            'bytes_out' => (int) $after_bytes,
            'delta_bytes' => (int) ($after_bytes - $before_bytes),
            'duration_ms' => $duration_ms,
            'result' => is_bool($result) ? ($result ? 'true' : 'false') : (is_scalar($result) ? (string) $result : gettype($result)),
        ), $this->collect_store_profile_html_counts($after));

        return $result;
    }

    private function sum_store_profile_page_css_inline_bytes($html)
    {
        if (!is_string($html) || '' === $html) {
            return 0;
        }

        $bytes = 0;
        $offset = 0;
        $needle = 'data-ultracache-page-css-bundle';
        while (false !== ($style_start = stripos($html, '<style', $offset))) {
            $tag_end = strpos($html, '>', $style_start);
            if (false === $tag_end) {
                break;
            }

            $open_tag = substr($html, $style_start, $tag_end - $style_start + 1);
            $close_tag = stripos($html, '</style>', $tag_end + 1);
            if (false === $close_tag) {
                break;
            }

            if (false !== stripos($open_tag, $needle)) {
                $bytes += max(0, $close_tag - $tag_end - 1);
            }

            $offset = $close_tag + 8;
        }

        return (int) $bytes;
    }

    private function count_store_profile_regex($pattern, $html)
    {
        if (!is_string($html) || '' === $html) {
            return 0;
        }

        $count = preg_match_all($pattern, $html, $matches);
        return is_int($count) ? (int) $count : 0;
    }

    private function get_style_critical_request_candidate($tag, $offset, $head_end, array $settings = array())
    {
        $href = html_entity_decode((string) $this->extract_attribute_from_html_tag($tag, 'href'), ENT_QUOTES | ENT_HTML5);
        if ('' === $href) {
            return array();
        }

        $media = strtolower(trim((string) $this->extract_attribute_from_html_tag($tag, 'media')));
        $is_print = (false !== strpos($media, 'print') || false !== strpos($media, 'speech'));
        $async_marker = (bool) preg_match('/\b(?:disabled|onload|data-ultracache-async-css|data-ultracache-page-css-bundle-fallback)\b/i', (string) $tag);
        $render_blocking = (!$is_print && !$async_marker);
        $origin = $this->get_public_resource_origin_type($href);
        $path = $this->get_public_resource_path_fragment($href);
        $is_bundle = ultracache_generated_asset_reference_matches($href, array('css-bundles'));
        $slider_fragment = !empty($settings['slider_safe_mode']) ? $this->get_matching_fragment('', $href, $tag, $this->get_slider_hero_protected_fragments()) : '';
        $bytes = 0;
        $local_path = $this->resolve_local_path_from_public_url($href);
        if ('' !== $local_path && is_readable($local_path)) {
            $bytes = (int) filesize($local_path);
        }

        $status = $render_blocking ? 'render-blocking' : 'non-blocking';
        $reason = $render_blocking ? 'stylesheet link without async/print/deferred marker' : 'async/deferred/print stylesheet';
        $suggested = 'Review before changing.';
        $protected = false;
        $protected_reason = '';
        if ($is_bundle) {
            $reason = 'external UltraCache CSS bundle is render-blocking';
            $suggested = 'Candidate for critical CSS split or deferred non-critical bundle mode.';
        } elseif ('' !== $slider_fragment) {
            $protected = true;
            $protected_reason = 'slider/hero stylesheet fragment: ' . $slider_fragment;
            $reason = $protected_reason;
            $suggested = 'Keep blocking if this slider/hero CSS is needed above the fold.';
        } elseif ($render_blocking && $bytes > 0 && $bytes <= 8192) {
            $suggested = 'Small stylesheet: candidate to fold into a critical/vendor CSS group.';
        } elseif ($render_blocking) {
            $suggested = 'Candidate for async CSS or bundle review after visual testing.';
        }

        return array(
            'type' => 'style',
            'url' => $href,
            'path' => $path,
            'origin' => $origin,
            'location' => $this->get_html_offset_location($offset, $head_end),
            'renderBlocking' => (bool) $render_blocking,
            'delayed' => false,
            'protected' => (bool) $protected,
            'protectedReason' => $protected_reason,
            'status' => $status,
            'reason' => $reason,
            'suggestedAction' => $suggested,
            'bytes' => $bytes,
            'isBundle' => (bool) $is_bundle,
        );
    }

    private function collect_store_profile_critical_request_chain($html)
    {
        $html = is_string($html) ? $html : (string) $html;
        $settings = $this->get_settings();
        $head_end = stripos($html, '</head>');
        $head_end = false === $head_end ? -1 : (int) $head_end;
        $noscript_ranges = $this->get_html_tag_ranges_by_name($html, 'noscript');

        $styles = array();
        $scripts = array();
        $render_blocking_styles = 0;
        $render_blocking_scripts = 0;
        $delayed_scripts = 0;
        $protected_scripts = 0;
        $protected_styles = 0;

        if ('' !== $html && preg_match_all('/<link\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ((array) $matches[0] as $match) {
                $tag = isset($match[0]) ? (string) $match[0] : '';
                $offset = isset($match[1]) ? (int) $match[1] : 0;
                if ($this->is_html_offset_inside_ranges($offset, $noscript_ranges)) {
                    continue;
                }
                if ('' === $tag || !$this->html_tag_rel_contains_stylesheet($tag)) {
                    continue;
                }
                $item = $this->get_style_critical_request_candidate($tag, $offset, $head_end, $settings);
                if (empty($item)) {
                    continue;
                }
                if (!empty($item['renderBlocking'])) {
                    $render_blocking_styles++;
                }
                if (!empty($item['protected'])) {
                    $protected_styles++;
                }
                $styles[] = $item;
            }
        }

        if ('' !== $html && preg_match_all('/<script\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ((array) $matches[0] as $match) {
                $tag = isset($match[0]) ? (string) $match[0] : '';
                $offset = isset($match[1]) ? (int) $match[1] : 0;
                if ('' === $tag) {
                    continue;
                }
                $item = $this->get_script_critical_request_candidate($tag, $offset, $head_end, $settings);
                if (empty($item)) {
                    continue;
                }
                if (!empty($item['renderBlocking'])) {
                    $render_blocking_scripts++;
                }
                if (!empty($item['delayed'])) {
                    $delayed_scripts++;
                }
                if (!empty($item['protected'])) {
                    $protected_scripts++;
                }
                $scripts[] = $item;
            }
        }

        return array(
            'available' => true,
            'render_blocking_style_count' => (int) $render_blocking_styles,
            'render_blocking_script_count' => (int) $render_blocking_scripts,
            'delayed_script_count' => (int) $delayed_scripts,
            'protected_script_count' => (int) $protected_scripts,
            'protected_style_count' => (int) $protected_styles,
            'style_candidates' => $styles,
            'script_candidates' => $scripts,
        );
    }

    private function collect_store_profile_render_blocking_css_counts($html)
    {
        $html = is_string($html) ? $html : (string) $html;
        $result = array(
            'render_blocking_stylesheet_links' => 0,
            'render_blocking_css_bundle_links' => 0,
            'render_blocking_non_bundle_stylesheet_links' => 0,
            'render_blocking_stylesheet_hrefs' => array(),
            'render_blocking_non_bundle_stylesheet_hrefs' => array(),
        );

        $noscript_ranges = $this->get_html_tag_ranges_by_name($html, 'noscript');
        if ('' === $html || !preg_match_all('/<link\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            return $result;
        }

        foreach ((array) $matches[0] as $match) {
            $tag_html = isset($match[0]) ? (string) $match[0] : '';
            $offset = isset($match[1]) ? (int) $match[1] : 0;
            if ($this->is_html_offset_inside_ranges($offset, $noscript_ranges)) {
                continue;
            }
            if (!$this->html_tag_rel_contains_stylesheet($tag_html)) {
                continue;
            }
            if (preg_match('/\b(?:disabled|onload|data-ultracache-async-css|data-ultracache-page-css-bundle-fallback)\b/i', $tag_html)) {
                continue;
            }

            $media = strtolower(trim((string) $this->extract_attribute_from_html_tag($tag_html, 'media')));
            if (false !== strpos($media, 'print') || false !== strpos($media, 'speech')) {
                continue;
            }

            $href = html_entity_decode((string) $this->extract_attribute_from_html_tag($tag_html, 'href'), ENT_QUOTES | ENT_HTML5);
            $result['render_blocking_stylesheet_links']++;
            if ('' !== $href) {
                $result['render_blocking_stylesheet_hrefs'][] = $href;
            }

            if (ultracache_generated_asset_reference_matches($href, array('css-bundles'))) {
                $result['render_blocking_css_bundle_links']++;
            } else {
                $result['render_blocking_non_bundle_stylesheet_links']++;
                if ('' !== $href) {
                    $result['render_blocking_non_bundle_stylesheet_hrefs'][] = $href;
                }
            }
        }

        return $result;
    }

    private function collect_store_profile_html_counts($html)
    {
        $html = is_string($html) ? $html : (string) $html;
        $render_blocking_css = $this->collect_store_profile_render_blocking_css_counts($html);

        return array_merge($render_blocking_css, array(
            'link_tags' => $this->count_store_profile_regex('/<link\b/i', $html),
            'stylesheet_links' => $this->count_store_profile_regex('/<link\b(?=[^>]*\brel\s*=)[^>]*stylesheet[^>]*>/i', $html),
            'script_tags' => $this->count_store_profile_regex('/<script\b/i', $html),
            'noscript_tags' => $this->count_store_profile_regex('/<noscript\b/i', $html),
            'fonts_googleapis_refs' => $this->count_store_profile_regex('/fonts\.googleapis\.com/i', $html),
            'local_google_fonts_refs' => $this->count_store_profile_regex('#uploads/ultracache/google-fonts#i', $html),
            'css_bundle_refs' => $this->count_store_profile_regex('#uploads/ultracache/css-bundles#i', $html),
            'page_css_bundle_markers' => $this->count_store_profile_regex('/\bdata-ultracache-page-css-bundle\s*=/i', $html),
            'page_css_bundle_external_links' => $this->count_store_profile_regex('/<link\b(?=[^>]*\bdata-ultracache-page-css-bundle\s*=)[^>]*>/i', $html),
            'page_css_bundle_inline_style_tags' => $this->count_store_profile_regex('/<style\b(?=[^>]*\bdata-ultracache-page-css-bundle\s*=)[^>]*>/i', $html),
            'page_css_bundle_inline_style_bytes' => $this->sum_store_profile_page_css_inline_bytes($html),
            'page_css_bundle_fallback_markers' => $this->count_store_profile_regex('/\bdata-ultracache-page-css-bundle-fallback\s*=/i', $html),
            'page_css_bundle_fallback_blocks' => $this->count_store_profile_regex('/\bdata-ultracache-page-css-bundle-fallback-block\s*=/i', $html),
            'page_css_bundle_fallback_links' => $this->count_store_profile_regex('/<link\b(?=[^>]*\bdata-ultracache-page-css-bundle-fallback\s*=)[^>]*>/i', $html),
            'leftover_css_bundle_refs' => $this->count_store_profile_regex('#uploads/ultracache/css-bundles#i', $html),
            'leftover_css_bundle_markers' => $this->count_store_profile_regex('/\bdata-ultracache-leftover-css-bundle\s*=/i', $html),
            'frontpage_css_bundle_markers' => $this->count_store_profile_regex('/\bdata-ultracache-frontpage-css\s*=/i', $html),
            'async_css_markers' => $this->count_store_profile_regex('/\bdata-ultracache-async-css\s*=/i', $html),
            'async_css_fallback_markers' => $this->count_store_profile_regex('/\bdata-ultracache-async-css-fallback\s*=/i', $html),
            'delayed_js_markers' => $this->count_store_profile_regex('/text\/ultracache-delayed-js/i', $html),
            'data_ultracache_src_markers' => $this->count_store_profile_regex('/\bdata-ultracache-src\s*=/i', $html),
            'lcp_priority_markers' => $this->count_store_profile_regex('/\bfetchpriority\s*=\s*["\']high/i', $html),
        ));
    }

    private function defer_store_post_response_action($type, array $payload = array())
    {
        $this->deferred_store_post_response_actions[] = array(
            'type' => sanitize_key((string) $type),
            'payload' => $payload,
        );
    }

    /**
     * Merge a real frontend cache result into the canonical warm queue.
     *
     * Authenticated warm loopbacks already own their queue row and must not be
     * reclassified as visitor work. Stale revalidation requests are allowed to
     * satisfy the HTML stage because they are the visit-triggered rebuild path.
     *
     * @param string $url    Local public URL.
     * @param string $source Visit source label.
     * @return array
     */
    private function record_frontend_visit_queue_satisfaction($url, $source = 'visit-store')
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url) {
            return array('matched' => false, 'updated' => false, 'completed' => false);
        }

        if (
            method_exists($this, 'is_authenticated_ultracache_internal_warm_request')
            && $this->is_authenticated_ultracache_internal_warm_request()
            // An independent revalidation also carries Warm:1; it has no warm
            // worker owning this row. Raw/ordinary warm requests still do.
            && (!$this->is_internal_revalidate_request() || $this->is_warm_raw_source_loopback_request())
        ) {
            return array('matched' => false, 'updated' => false, 'completed' => false, 'skipped' => 'internal-warm');
        }

        if (
            !method_exists($this, 'get_frontend_visit_cache_satisfaction')
            || !class_exists('Ultra_Cache_WP')
            || !method_exists('Ultra_Cache_WP', 'record_frontend_visit_cache_satisfaction')
        ) {
            return array('matched' => false, 'updated' => false, 'completed' => false);
        }

        $cache = $this->get_frontend_visit_cache_satisfaction($url);
        if (empty($cache['htmlComplete'])) {
            return array(
                'matched' => false,
                'updated' => false,
                'completed' => false,
                'requiredBuckets' => (array) ($cache['requiredBuckets'] ?? array()),
                'cachedBuckets' => (array) ($cache['cachedBuckets'] ?? array()),
            );
        }

        return Ultra_Cache_WP::record_frontend_visit_cache_satisfaction(
            $url,
            array('html'),
            sanitize_key((string) $source)
        );
    }

    public function run_deferred_store_post_response_actions()
    {
        if (empty($this->deferred_store_post_response_actions)) {
            return;
        }

        $actions = $this->deferred_store_post_response_actions;
        $this->deferred_store_post_response_actions = array();

        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }

            $type = isset($action['type']) ? sanitize_key((string) $action['type']) : '';
            $payload = isset($action['payload']) && is_array($action['payload']) ? $action['payload'] : array();

            if ('store_success' === $type) {
                $url = isset($payload['url']) ? (string) $payload['url'] : '';
                $file_path = isset($payload['file_path']) ? (string) $payload['file_path'] : '';


                $this->record_cache_event('store', array('url' => $url, 'file' => $file_path));
                $this->record_frontend_visit_queue_satisfaction(
                    $url,
                    method_exists($this, 'is_internal_revalidate_request') && $this->is_internal_revalidate_request()
                        ? 'visit-revalidate'
                        : 'visit-store'
                );
                $this->finalize_store_profile('STORE', '', $file_path);
            } elseif ('html_revalidate' === $type) {
                $this->dispatch_cached_html_revalidation($payload);
            } elseif ('visit_cache_satisfaction' === $type) {
                $url = isset($payload['url']) ? (string) $payload['url'] : '';
                $source = isset($payload['source']) ? (string) $payload['source'] : 'visit-hit';
                $this->record_frontend_visit_queue_satisfaction($url, $source);
            }
        }
    }

    public function finalize_missing_output_buffer_store_profile()
    {
        if (!$this->is_store_profiler_enabled()) {
            return;
        }

        if (!$this->buffering || !$this->template_enhancement_buffer_required) {
            return;
        }

        if (!empty($this->store_profile)) {
            return;
        }

        $reason = 'output-buffer-callback-not-run';
        $this->profile_request_checkpoint('output_buffer_callback_missing', array(
            'buffering' => $this->buffering ? 'yes' : 'no',
            'template_buffer_required' => $this->template_enhancement_buffer_required ? 'yes' : 'no',
            'template_buffer_started' => $this->template_enhancement_buffer_started ? 'yes' : 'no',
        ));
        $this->start_store_profile_diagnostic_skip($reason);
        $this->finalize_store_profile('SKIP', $reason, '');
        $this->buffering = false;
        $this->template_enhancement_buffer_required = false;
    }

    public function update_store_profile_after_shutdown()
    {
        if (!$this->is_store_profiler_enabled() || empty($this->store_profile) || $this->store_profile_shutdown_written) {
            return;
        }

        $this->profile_request_checkpoint('engine_shutdown_profile_update');
        $now_for_profile = microtime(true);
        $request_start_for_profile = $this->get_store_profile_request_started_at();
        $total_request_ms = (int) round(max(0, $now_for_profile - $request_start_for_profile) * 1000);
        $total_ms = $this->store_profile_started_at > 0 ? (int) round(($now_for_profile - $this->store_profile_started_at) * 1000) : 0;
        $merged_checkpoints = $this->get_store_profile_request_checkpoints();

        $this->store_profile['total_request_duration_ms'] = $total_request_ms;
        $this->store_profile['shutdown_updated_at_utc'] = gmdate('c');
        $this->store_profile['shutdown_total_duration_ms'] = $total_ms;
        $this->store_profile['peak_memory_bytes'] = function_exists('memory_get_peak_usage') ? (int) memory_get_peak_usage(true) : (int) ($this->store_profile['peak_memory_bytes'] ?? 0);
        $this->store_profile['request_profile'] = array(
            'request_started_at_ms' => 0,
            'mode' => !empty($GLOBALS['ultracache_request_profile_callback_observation_started']) ? 'callback' : ((function_exists('ultracache_request_profile_verbose_enabled') && ultracache_request_profile_verbose_enabled()) ? 'verbose' : 'compact'),
            'total_request_duration_ms' => $total_request_ms,
            'unmeasured_before_store_profile_ms' => max(0, $total_request_ms - $total_ms),
            'checkpoints' => $merged_checkpoints,
            'phase_summary' => $this->get_store_profile_request_phase_summary($merged_checkpoints),
            'callback_timings' => $this->get_store_profile_callback_timings(),
            'callback_timing_summary' => $this->get_store_profile_callback_timing_summary(),
            'callback_coverage' => ultracache_get_request_profile_callback_coverage(),
        );

        if ($this->persist_private_store_profile('store_profile_shutdown_write')) {
            $this->store_profile_shutdown_written = true;
        }
    }

    private function finalize_store_profile($status, $reason = '', $file_path = '', $delivered_html = null)
    {
        if (!$this->is_store_profiler_enabled() || empty($this->store_profile)) {
            return;
        }

        $this->profile_request_checkpoint('store_profile_finalize_start', array('status' => strtoupper((string) $status)));
        $now_for_profile = microtime(true);
        $request_start_for_profile = $this->get_store_profile_request_started_at();
        $total_request_ms = (int) round(max(0, $now_for_profile - $request_start_for_profile) * 1000);
        $total_ms = $this->store_profile_started_at > 0 ? (int) round(($now_for_profile - $this->store_profile_started_at) * 1000) : 0;
        $this->store_profile['status'] = strtoupper((string) $status);
        $this->store_profile['reason'] = (string) $reason;
        $this->store_profile['cache_file'] = (string) $file_path;
        $this->store_profile['total_duration_ms'] = $total_ms;
        $this->store_profile['peak_memory_bytes'] = function_exists('memory_get_peak_usage') ? (int) memory_get_peak_usage(true) : 0;
        $this->store_profile['finished_at_utc'] = gmdate('c');
        $this->store_profile['total_request_duration_ms'] = $total_request_ms;
        $merged_checkpoints = $this->get_store_profile_request_checkpoints();
        $this->store_profile['request_profile'] = array(
            'request_started_at_ms' => 0,
            'mode' => !empty($GLOBALS['ultracache_request_profile_callback_observation_started']) ? 'callback' : ((function_exists('ultracache_request_profile_verbose_enabled') && ultracache_request_profile_verbose_enabled()) ? 'verbose' : 'compact'),
            'total_request_duration_ms' => $total_request_ms,
            'unmeasured_before_store_profile_ms' => max(0, $total_request_ms - $total_ms),
            'checkpoints' => $merged_checkpoints,
            'phase_summary' => $this->get_store_profile_request_phase_summary($merged_checkpoints),
            'callback_timings' => $this->get_store_profile_callback_timings(),
            'callback_timing_summary' => $this->get_store_profile_callback_timing_summary(),
            'callback_coverage' => ultracache_get_request_profile_callback_coverage(),
        );
        $critical_request_html = is_string($delivered_html) ? $delivered_html : '';
        if (null === $delivered_html && '' !== (string) $file_path && is_readable((string) $file_path)) {
            $critical_request_html = ultracache_safe_file_get_contents((string) $file_path);
        }
        $this->store_profile['critical_request_chain'] = $this->collect_store_profile_critical_request_chain(is_string($critical_request_html) ? $critical_request_html : '');
        $this->store_profile['css_bundle_context_after'] = $this->get_store_profile_css_bundle_context($this->store_profile['critical_request_chain']['style_candidates']);
        $profile_run_id = sanitize_key((string) ($this->store_profile['profile_run_id'] ?? ''));
        if (0 === strpos($profile_run_id, 'jsdep_')) {
            $this->store_profile['js_delay_safety_scan'] = array(
                'available' => false,
                'skipped' => true,
                'reason' => 'resumable-strong-scan',
                'suggestion_count' => 0,
                'missing_count' => 0,
                'already_excluded_count' => 0,
                'suggestions' => array(),
            );
        } else {
            $this->store_profile['js_delay_safety_scan'] = $this->collect_store_profile_js_delay_safety_scan(is_string($critical_request_html) ? $critical_request_html : '');
        }

        $largest_delta = array('stage' => '', 'delta_bytes' => 0);
        $slowest = array('stage' => '', 'duration_ms' => 0);
        foreach ((array) ($this->store_profile['stages'] ?? array()) as $stage) {
            $delta = isset($stage['delta_bytes']) ? (int) $stage['delta_bytes'] : 0;
            $duration = isset($stage['duration_ms']) ? (int) $stage['duration_ms'] : 0;
            if ($delta > (int) $largest_delta['delta_bytes']) {
                $largest_delta = array('stage' => (string) ($stage['stage'] ?? ''), 'delta_bytes' => $delta);
            }
            if ($duration > (int) $slowest['duration_ms']) {
                $slowest = array('stage' => (string) ($stage['stage'] ?? ''), 'duration_ms' => $duration);
            }
        }
        $this->store_profile['largest_positive_delta'] = $largest_delta;
        $this->store_profile['slowest_stage'] = $slowest;

        $write_ok = $this->persist_private_store_profile('store_profile_write');

        if (!headers_sent()) {
            $status = strtoupper((string) $status);
            $reason_header = sanitize_key((string) $reason);
            header('X-Ultra-Cache-Store-Profile: ' . ($write_ok ? 'saved' : 'skipped'));
            header('X-Ultra-Cache-Store-Profile-Status: ' . $status);
            if ('' !== $reason_header || !$write_ok) {
                header('X-Ultra-Cache-Store-Profile-Reason: ' . ('' !== $reason_header ? $reason_header : 'profile-write-failed'));
            }
            header('X-Ultra-Cache-Store-Profile-Id: ' . substr((string) ($this->store_profile['request_id'] ?? ''), 0, 40));
            if (!empty($this->store_profile['profile_run_id'])) {
                header('X-Ultra-Cache-Store-Profile-Run: ' . substr((string) $this->store_profile['profile_run_id'], 0, 64));
            }
            header('X-Ultra-Cache-Store-Profile-Slowest: ' . substr((string) $slowest['stage'] . ':' . (string) $slowest['duration_ms'] . 'ms', 0, 120));
            header('X-Ultra-Cache-Store-Profile-Largest-Delta: ' . substr((string) $largest_delta['stage'] . ':' . (string) $largest_delta['delta_bytes'] . 'b', 0, 120));
        }
    }

    private function record_store_profile_async_css_diagnostics(array $stats)
    {
        if (!$this->is_store_profiler_enabled() || empty($this->store_profile)) {
            return;
        }

        $settings = $this->get_settings();
        $items = isset($stats['items']) && is_array($stats['items']) ? $stats['items'] : array();
        $reasons = isset($stats['reasons']) && is_array($stats['reasons']) ? $stats['reasons'] : array();
        arsort($reasons);

        $this->store_profile['async_css_diagnostics'] = array(
            'available' => true,
            'enabled' => !empty($settings['async_css']),
            'aggressive_enabled' => !empty($settings['aggressive_async_css']),
            'safe' => !isset($stats['safe']) || !empty($stats['safe']),
            'scanned' => isset($stats['scanned']) ? (int) $stats['scanned'] : 0,
            'rewritten' => isset($stats['rewritten']) ? (int) $stats['rewritten'] : 0,
            'skipped' => isset($stats['skipped']) ? (int) $stats['skipped'] : 0,
            'unresolved' => isset($stats['unresolved']) ? (int) $stats['unresolved'] : 0,
            'reason_counts' => $reasons,
            'items' => $items,
        );
    }

}
