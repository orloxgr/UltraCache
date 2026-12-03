<?php
/** JavaScript produces one coherent replacement group for the original page. */
if (!defined('ABSPATH')) exit;

trait Ultra_Cache_Collector_JavaScript_Trait
{
    public function process_collected_javascript(array $input)
    {
        $original = (string) $input['html'];
        $settings = $input['settings'];
        $url = (string) ($input['url'] ?? $input['request_url'] ?? '');
        $this->last_source_analysis_notices = array();
        $previous_scripts = $GLOBALS['wp_scripts'] ?? null;
        $runtime_fields = array('ultracache_frontend_runtime_included_modules', 'ultracache_frontend_runtime_requested_modules', 'ultracache_frontend_runtime_auto_modules', 'ultracache_frontend_runtime_module_configs', 'ultracache_frontend_runtime_module_script_data', 'ultracache_frontend_runtime_bundle_assets');
        $previous_runtime = array();
        foreach ($runtime_fields as $field) { $previous_runtime[$field] = $this->$field; $this->$field = array(); }
        try {
            $GLOBALS['wp_scripts'] = $this->collector_asset_registry(WP_Scripts::class, (array) ($input['scripts'] ?? array()));
            $result = $this->ultracache_collect_javascript_replacements($original, function ($html) use ($settings, $url) {
                if (!empty($settings['protect_elementor_compatibility'])) $settings = $this->apply_elementor_js_compatibility_context($html, $settings);
                $records = $this->collect_script_dependency_records_from_html($html); $routes = array();
                foreach ($records as $index => $record) {
                    if (empty($record['has_src']) || empty($record['registered_handle'])) continue;
                    $tag = $this->defer_scripts($record['tag'], $record['registered_handle'], $record['src']);
                    if ($tag !== $record['tag']) $routes[$index] = $tag;
                }
                $html = $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $routes);
                $helpers = $this->ultracache_collected_javascript_helpers($html);
                if ($helpers !== '') {
                    $records = $this->ultracache_collect_script_tag_spans($html);
                    $at = $records ? $records[0]['offset'] : stripos($html, '</head>');
                    $html = substr_replace($html, $helpers, $at === false ? 0 : $at, 0);
                }
                $html = $this->normalize_protected_script_loading_attributes_in_html($html, $settings);
                $profile = $this->get_frontend_rewrite_profile($html, $settings);
                if (!empty($settings['critical_request_chain_relief']) || !empty($settings['delay_non_critical_js']) || !empty($settings['delay_safe_third_party_js']) || !empty($settings['delay_functional_third_party_js']) || !empty($settings['delay_all_third_party_js'])) {
                    $html = $this->delay_third_party_analytics_scripts_in_html($html, $settings);
                }
                $html = $this->restore_lcp_protected_delayed_scripts_in_html($html, $settings);
                if ($this->should_apply_lcp_boundary_defer($settings, !empty($profile['slider_safe_mode']))) $html = $this->apply_lcp_boundary_defer_to_html($html, $settings);
                if (!empty($settings['delay_all_js'])) $html = $this->apply_defer_all_js_to_html($html, $settings);
                if (!empty($settings['defer_js']) && empty($settings['delay_all_js'])) $html = $this->ultracache_reconcile_registered_defer_html_routes($html, $settings);
                if (!empty($settings['defer_all_js']) && empty($settings['delay_all_js'])) $html = $this->apply_native_defer_all_js_to_html($html, $settings);
                $selected = !empty($settings['critical_request_chain_relief']) || !empty($settings['defer_js']) || !empty($settings['defer_all_js']) || !empty($settings['delay_all_js']) || !empty($settings['delay_safe_third_party_js']) || !empty($settings['delay_functional_third_party_js']) || !empty($settings['delay_all_third_party_js']) || !empty($settings['delay_non_critical_js']) || !empty($settings['lcp_boundary_defer']);
                if ($selected) {
                    $html = $this->restore_user_excluded_delayed_scripts_in_html($html, $settings);
                    $html = $this->ultracache_normalize_inline_companion_group_lanes_in_html($html, $settings);
                    $html = $this->ultracache_apply_final_source_dependency_routes($html, $settings, $url);
                    if ($this->last_source_analysis_notices) {
                        $causes = array();
                        foreach ($this->last_source_analysis_notices as $notice) $causes[] = (string) ($notice['detail'] ?? $notice['coverage']);
                        throw new RuntimeException('JavaScript source analysis is incomplete: ' . implode('; ', array_unique($causes)));
                    }
                    $html = $this->ultracache_dedupe_final_script_execution_identities_in_html($html);
                    $html = $this->ultracache_remove_delayed_script_preloads_in_html($html, $url);
                    $html = $this->ultracache_collect_non_native_inline_registry_in_html($html, $settings);
                    $html = $this->ultracache_place_interaction_capture_before_page_scripts($html, true);
                }
                return $html;
            });
            $assets = array(); $original_assets = array();
            foreach ($this->collect_script_dependency_records_from_html($original) as $record) {
                if (empty($record['src'])) continue;
                $path = ultracache_local_path_from_public_url($record['src'], array('js', 'mjs'));
                if ($path !== '') $original_assets[$path] = true;
            }
            foreach ($this->collect_script_dependency_records_from_html($result['html']) as $record) {
                if (empty($record['src'])) continue;
                $path = ultracache_local_path_from_public_url($record['src'], array('js', 'mjs'));
                if ($path === '' || isset($original_assets[$path])) continue;
                $filesystem = ultracache_get_wp_filesystem();
                if (!$filesystem || !$filesystem->exists(ultracache_filesystem_provider_path($filesystem, $path))) throw new RuntimeException('JavaScript asset is not ready: ' . $path);
                $assets[$path] = $path;
            }
            return array('groups' => array(array('id' => 'javascript', 'replacements' => $result['replacements'], 'assets' => array_values($assets), 'dependencies' => array())));
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            throw $retired;
        } catch (Throwable $error) {
            return new WP_Error('ultracache_javascript_incomplete', $error->getMessage(), array('subsystem' => 'javascript', 'url' => $url, 'version' => $input['version'] ?? ''));
        } finally {
            if ($previous_scripts === null) unset($GLOBALS['wp_scripts']); else $GLOBALS['wp_scripts'] = $previous_scripts;
            foreach ($previous_runtime as $field => $value) $this->$field = $value;
        }
    }

    /** Build this subsystem's helpers with the existing module/config producers. */
    private function ultracache_collected_javascript_helpers($html)
    {
        $this->enqueue_delayed_script_loader();
        $this->enqueue_elementor_compatibility_runtime_helper();
        $this->enqueue_woocommerce_cart_fragments_delay_helper();
        $this->enqueue_woocommerce_variable_product_interaction_guard();
        $this->enqueue_mailerlite_lazy_nonce_helper();
        return $this->collector_runtime_markup('javascript', $html);
    }

    /** Track original byte positions while existing rewriters edit script tags. */
    private function ultracache_collect_javascript_replacements($original, callable $rewrite)
    {
        $positions = array(0 => true, strlen($original) => true);
        foreach ($this->ultracache_collect_script_tag_spans($original) as $span) {
            $positions[$span['offset']] = true;
            $positions[$span['offset'] + strlen($span['tag'])] = true;
        }
        foreach (ultracache_scan_raw_html_tags($original, array('head', 'body', 'html')) as $token) {
            $positions[$token['offset']] = true;
            $positions[$token['end']] = true;
        }
        ksort($positions, SORT_NUMERIC);
        $prefix = 'ultracache-js-' . hash('sha256', $original) . '-';
        while (strpos($original, $prefix) !== false) $prefix .= '-';
        $marked = ''; $last = 0; $markers = array();
        foreach ($positions as $offset => $_) {
            $marker = '<!--' . $prefix . $offset . '-->';
            $marked .= substr($original, $last, $offset - $last) . $marker;
            $markers[$offset] = $marker; $last = $offset;
        }
        $marked .= substr($original, $last);
        $updated = $rewrite($marked);
        $replacements = array(); $last = 0; $cursor = 0; $html = '';
        foreach ($markers as $offset => $marker) {
            $at = strpos($updated, $marker, $cursor);
            if ($at === false) throw new RuntimeException('JavaScript rewrite lost an original page boundary.');
            $before = substr($original, $last, $offset - $last);
            $after = substr($updated, $cursor, $at - $cursor);
            $this->ultracache_collect_javascript_segment_replacement($before, $after, $last, $replacements);
            $html .= $after; $last = $offset; $cursor = $at + strlen($marker);
        }
        $after = substr($updated, $cursor);
        $this->ultracache_collect_javascript_segment_replacement(substr($original, $last), $after, $last, $replacements);
        $html .= $after;
        return array('html' => $html, 'replacements' => $replacements);
    }

    private function ultracache_collect_javascript_segment_replacement($before, $after, $offset, array &$replacements)
    {
        if ($before === $after) return;
        // Keep helpers at the original boundary instead of borrowing a shared
        // '<' from the following HTML tag when minimizing an insertion.
        if ($before !== '' && str_ends_with($after, $before)) {
            $replacements[] = array('offset' => $offset, 'length' => 0, 'sha256' => hash('sha256', ''), 'html' => substr($after, 0, strlen($after) - strlen($before)));
            return;
        }
        if ($before !== '' && str_starts_with($after, $before)) {
            $replacements[] = array('offset' => $offset + strlen($before), 'length' => 0, 'sha256' => hash('sha256', ''), 'html' => substr($after, strlen($before)));
            return;
        }
        $prefix = 0; $shared = min(strlen($before), strlen($after));
        while ($prefix < $shared && $before[$prefix] === $after[$prefix]) $prefix++;
        $suffix = 0;
        while ($suffix < $shared - $prefix && $before[strlen($before) - $suffix - 1] === $after[strlen($after) - $suffix - 1]) $suffix++;
        $length = strlen($before) - $prefix - $suffix;
        $bytes = substr($before, $prefix, $length);
        $replacements[] = array('offset' => $offset + $prefix, 'length' => $length, 'sha256' => hash('sha256', $bytes), 'html' => substr($after, $prefix, strlen($after) - $prefix - $suffix));
    }
}
