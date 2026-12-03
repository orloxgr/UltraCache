<?php
/** Original-document capture and publication, outside subsystem implementation. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-processing-results.php';
require_once __DIR__ . '/class-html-composer.php';

trait Ultra_Cache_Engine_Collector_Trait
{
    private $collector_pending_dispatch = array();
    private $collector_cold_response = false;
    private $collector_request_url = '';
    private $collector_rewrite_failures = array();

    /** Issued bytes belong to this captured render, never to arbitrary HTML. */
    private function collector_esi_provenance()
    {
        return array('varnish' => $this->ultracache_issued_esi_directives, 'woo_async' => $this->woocommerce_async_cart_parent_approved(),
            'ajax' => $this->ultracache_issued_ajax_placeholders, 'ajax_manifest' => $this->ultracache_ajax_manifest_markup,
            'litespeed' => $this->litespeed_esi_issued_blocks);
    }

    private function collector_asset_registry($class, array $snapshot)
    {
        $registry = new $class(); $registry->registered = array();
        foreach ($snapshot['registered'] ?? array() as $handle => $asset) {
            $dependency = new _WP_Dependency($handle, $asset['src'], $asset['deps'], $asset['ver'], $asset['args']);
            $dependency->extra = $asset['extra']; $registry->registered[$handle] = $dependency;
        }
        foreach (array('queue', 'done', 'groups') as $field) { $registry->$field = $snapshot[$field] ?? array(); }
        return $registry;
    }

    /** Print only this subsystem's already-built runtime modules. */
    private function collector_runtime_markup($subsystem, $original)
    {
        $this->ultracache_finalize_frontend_runtime_bundles();
        $scripts = wp_scripts(); $handles = array();
        foreach ($scripts->queue as $handle) {
            $bundle = $this->ultracache_get_frontend_runtime_bundle($handle);
            if ($bundle ? $this->ultracache_get_frontend_runtime_included_module_ids($bundle['id'])
                : $this->ultracache_is_frontend_runtime_module_included($handle)) { $handles[] = $handle; }
        }
        if (!$handles) { return ''; }
        // The captured source may already have printed a smaller lane (e.g.
        // LCP telemetry). This subsystem built a different packet under that
        // handle; print it under its subsystem id below. Author scripts and
        // their already-executed dependencies remain done.
        $scripts->done = array_values(array_diff($scripts->done, $handles));
        $route = function ($tag, $handle, $src) {
            if (!$this->ultracache_get_frontend_runtime_bundle($handle) && !$this->is_ultracache_frontend_js_helper_handle($handle)) { return $tag; }
            return $this->ultracache_finalize_runtime_bundle_activation_script_tag($this->defer_scripts($tag, $handle, $src), $handle, $src);
        };
        add_filter('script_loader_tag', $route, PHP_INT_MAX, 3);
        ob_start();
        try { $scripts->do_items($handles, false); $markup = ob_get_contents(); }
        finally { ob_end_clean(); remove_filter('script_loader_tag', $route, PHP_INT_MAX); }
        $nonce = '';
        foreach ($this->ultracache_collect_script_tag_spans($original) as $span) {
            $nonce = (string) $this->extract_attribute_from_html_tag($span['open'], 'nonce');
            if ('' !== $nonce) { break; }
        }
        $names = array();
        foreach ($this->ultracache_frontend_runtime_bundle_definitions() as $lane => $bundle) { $names[$bundle['handle']] = 'ultracache-runtime-' . $subsystem . '-' . $lane; }
        $processor = new WP_HTML_Tag_Processor($markup);
        while ($processor->next_tag('SCRIPT')) {
            $processor->set_attribute('data-ultracache-collector-runtime', $subsystem);
            if ('' !== $nonce) { $processor->set_attribute('nonce', $nonce); }
            foreach (array('id', 'data-ultracache-handle', 'data-ultracache-family') as $attribute) {
                $value = (string) $processor->get_attribute($attribute);
                foreach ($names as $before => $after) {
                    if ($value === $before || str_starts_with($value, $before . '-js')) { $processor->set_attribute($attribute, $after . substr($value, strlen($before))); }
                }
            }
            $dependencies = $processor->get_attribute('data-ultracache-deps');
            if (is_string($dependencies)) { $processor->set_attribute('data-ultracache-deps', implode(',', array_map(static fn($handle) => $names[$handle] ?? $handle, explode(',', $dependencies)))); }
        }
        return $processor->get_updated_html();
    }

    private function maybe_start_collected_cold_response()
    {
        $settings = $this->get_settings();
        if (empty($settings['build_cache_on_visit'])
            || (empty($settings['enabled']) && $this->has_fresh_prepared_html_for_current_request())) { return false; }
        if (is_user_logged_in() || $this->is_css_source_render_request() || $this->is_internal_revalidate_request()
            || $this->is_runtime_js_scan_request() || $this->request_has_internal_control_markers()) { return false; }
        // Plain page caching needs no processing capture, table or worker.
        if (!$this->collector_selected_subsystems($this->get_settings())) { return false; }
        $decision = $this->get_cache_eligibility_decision();
        if (empty($decision['cacheable'])) { return false; }
        if ($this->maybe_serve_cached_file_during_wp_boot('collected-hit')) { exit; }
        $this->collector_cold_response = true;
        // Existing request policy also covers converter/compatibility filters
        // outside the engine. The original response uses native site assets.
        $GLOBALS['ultracache_first_visit_background_response'] = true;
        add_action('template_redirect', array($this, 'maybe_start_buffering'), 0);
        add_filter('wp_should_output_buffer_template_for_enhancement', function ($required) {
            return $required || $this->template_enhancement_buffer_required;
        }, PHP_INT_MAX);
        return true;
    }

    private function collector_selected_subsystems(array $settings, $request_url = '')
    {
        $selected = array();
        if ($this->is_asset_cleanup_selected_for_request($settings, $request_url)) { $selected[] = 'cleanup'; }
        $styles_selected = !empty(Ultra_Cache_WP::get_dashboard_settings()['criticalCssEnabled']) || !empty($settings['critical_request_chain_relief']);
        foreach (array('media_optimization_enabled', 'homepage_css_bundle', 'font_mix_css_bundle', 'google_fonts_local_optimization', 'google_fonts_swap',
            'self_hosted_font_css_optimization', 'self_hosted_font_runtime_rewrite', 'async_css', 'async_external_css',
            'async_css_include_list', 'async_consent_css_auto', 'aggressive_async_css', 'delay_icon_fonts', 'protect_wpbakery_animations') as $setting) {
            if (!empty($settings[$setting])) { $styles_selected = true; break; }
        }
        if ($styles_selected) { $selected[] = 'styles'; }
        if (!empty($settings['media_optimization_enabled']) || !empty($settings['cls_dimensions']) || !empty($settings['lazy_load_images']) || !empty($settings['lcp_image_priority'])
            || !empty($settings['critical_resource_preload_list']) || !empty($settings['critical_request_chain_relief'])) { $selected[] = 'images'; }
        if (!empty($settings['lazy_load_third_party_iframes'])) { $selected[] = 'iframes'; }
        foreach (array('delay_js_include_list', 'defer_js', 'defer_all_js', 'delay_all_js', 'delay_safe_third_party_js',
            'delay_functional_third_party_js', 'delay_all_third_party_js', 'delay_non_critical_js', 'lcp_boundary_defer') as $setting) {
            if (!empty($settings[$setting])) { $selected[] = 'javascript'; break; }
        }
        return $selected;
    }

    /** These pages build their own immutable variants, independently of legacy outputs. */
    private function collector_generates_immutable_images()
    {
        $settings = $this->get_settings();
        return !empty($settings['media_optimization_enabled']) && !empty($settings['media_generate_on_demand']);
    }

    private function collected_cold_output($html)
    {
        $this->cache_output_callback_ran = true;
        $this->buffering = false; $this->template_enhancement_buffer_required = false;
        if (!is_string($html) || '' === $html) { $this->release_page_generation_lock(); return $html; }
        try { return $this->with_collector_operation(fn()=>$this->owned_collected_cold_output($html)); }
        catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            $this->release_page_generation_lock();
            return $this->retired_collector_output($html);
        }
        catch (Throwable $failure) {
            $this->collector_record_failure('collector_capture_failed',$failure->getMessage(),array('stage'=>'operation'));
            $this->send_shared_html_cache_headers(false);$this->send_debug_headers('SKIP','collector-capture-failed');
            $this->release_page_generation_lock();
            return $html;
        }
    }

    private function owned_collected_cold_output($html)
    {
        try {
            $this->require_current_collector_publication();
            // Dynamic/private output is decided in this request. ESI conversion
            // is delivery work, and cannot wait for a future optimization job.
            $html = $this->apply_varnish_esi_template_output_buffer($html);
            if (function_exists('ultracache_litespeed_esi_is_enabled') && ultracache_litespeed_esi_is_enabled()) {
                $html = $this->apply_woocommerce_litespeed_esi_auto_mini_cart_placeholders($html);
                $html = $this->apply_litespeed_esi_template_output_buffer($html);
            }
            $esi = $this->get_varnish_esi_parent_metadata_from_html($html);
            $lsesi = $this->get_litespeed_esi_parent_metadata_from_html($html);
            $reason = $this->get_skip_store_reason($html);
            if (!empty($this->litespeed_woocommerce_esi_provisional_request) && empty($lsesi['woocommerceMiniCart'])) {
                $reason = 'litespeed-woo-esi-parent-required';
            }
            if ('' !== $reason) {
                $this->send_shared_html_cache_headers(false, '', $esi);
                $this->send_debug_headers('SKIP', $reason);
                return $html;
            }
            $url = $this->get_current_request_url(); $file = $this->get_cache_path($url);
            $lock = $this->acquire_page_cache_variant_family_lock($file);
            if (empty($lock['acquired'])) {
                $this->require_current_collector_publication();
                throw new RuntimeException($lock['message'] ?? 'Could not acquire original HTML publication ownership.');
            }
            try {
                if (!$this->page_cache_source_is_current($this->page_cache_source, $file)) {
                    $write_error = $this->get_last_cache_write_error();
                    if ('render_invalidated_by_purge' === ($write_error['code'] ?? '')) {
                        $this->page_cache_render_aborted_by_purge = true;
                        $this->send_shared_html_cache_headers(false);
                        $this->send_debug_headers('SKIP', 'render-invalidated-by-purge');
                        return $html;
                    }
                    throw new RuntimeException($write_error['message']);
                }
                $page = $this->capture_collector_page($html, $url, $this->collector_selected_subsystems($this->get_settings()));
                $snapshot = null;
                if (!$this->write_cache_file($file, $html, $url, $page['litespeed_tags'], false, $snapshot, null, $this->page_cache_source,
                    array('version' => $page['version'], 'state' => 'preparing', 'defer_encodings' => true,
                        'cookie_vary_owned' => $page['cookie_vary_owned'],
                        'public_cookies' => $page['public_cookies'],
                        'immutable_images' => $this->collector_generates_immutable_images()))) {
                    $write_error = $this->get_last_cache_write_error();
                    if ('render_invalidated_by_purge' === ($write_error['code'] ?? '')) {
                        $this->page_cache_render_aborted_by_purge = true;
                        $this->send_shared_html_cache_headers(false);
                        $this->send_debug_headers('SKIP', 'render-invalidated-by-purge');
                        return $html;
                    }
                    throw new RuntimeException($write_error['message']);
                }
                if (is_array($snapshot)) {
                    Ultra_Cache_Varnish_Public_Selection::capture($snapshot, $file, $url,
                        max(60, (int) ($this->get_settings()['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS));
                }
                $collector_key = hash('sha256', 'collector-capture-v1|' . $page['version']);
                $registered = Ultra_Cache_Processing_Results::register_page('collector', $collector_key, $page['version']);
                $mapped = is_wp_error($registered) ? $registered : Ultra_Cache_WP::track_processing_result_references(
                    $file, $page['version'], array('collector' => $collector_key), $url);
                if (is_wp_error($mapped)) {
                    $this->collector_record_failure('collector_reference_failed', $mapped->get_error_message(), array('url' => $url, 'stage' => 'references'));
                }
            } finally { $this->release_page_cache_variant_family_lock($lock); }
            $this->send_shared_html_cache_headers(true, $url, $esi);
            $this->send_debug_headers('STORE');
            if (!headers_sent()) { header('X-UltraCache-Optimization: preparing'); }
            return 'HEAD' === strtoupper(ultracache_server_value('REQUEST_METHOD')) ? '' : $html;
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            return $this->retired_collector_output($html);
        } catch (Throwable $failure) {
            $this->collector_record_failure('collector_capture_failed', $failure->getMessage(), array('url' => $this->get_current_request_url(), 'stage' => 'capture'));
            $this->send_shared_html_cache_headers(false);
            $this->send_debug_headers('SKIP', 'collector-capture-failed');
            return $html;
        } finally { $this->release_page_generation_lock(); }
    }

    private function retired_collector_output($html)
    {
        $this->send_shared_html_cache_headers(false);
        $this->send_debug_headers('SKIP', 'render-invalidated-by-purge');
        return $html;
    }

    public function register_collector_worker_routes()
    {
        register_rest_route('ultracache/v1', '/collector/worker', array('methods' => 'POST',
            'permission_callback' => function ($request) {
                $kind = $request->get_param('kind'); $key = $request->get_param('key'); $signature = $request->get_param('signature');
                if (!in_array($kind, array('collect', 'process', 'google-fonts', 'php-session'), true) || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/D', $key) || !is_string($signature)) { return false; }
                return hash_equals(hash_hmac('sha256', $kind . ':' . $key, wp_salt('auth')), $signature);
            },
            'callback' => function ($request) {
                $kind = $request->get_param('kind'); $key = $request->get_param('key');
                // Run after Core has sent its REST headers. Sending the ACK in
                // the callback itself would make Core write headers again.
                add_filter('rest_pre_serve_request', function ($served, $response, $request) use ($kind, $key) {
                    if ('/ultracache/v1/collector/worker' !== $request->get_route()) { return $served; }
                ignore_user_abort(true);
                // A nonblocking Requests transport can still wait for response
                // headers. Acknowledge this authenticated delivery now; the
                // result is the durable processing record, never this HTTP ACK.
                status_header(202);
                header('Content-Length: 0');
                header('Connection: close');
                while (ob_get_level() > 0) {
                    $status = ob_get_status();
                    if (empty($status['flags']) || !($status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) { break; }
                    ob_end_clean();
                }
                flush();
                if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
                if ('collect' === $kind) {
                    $this->process_captured_collector_page($key);
                    return true;
                }
                if ('php-session' === $kind) { $this->process_queued_php_session_profile($key); }
                elseif ('google-fonts' === $kind) { $this->process_queued_google_fonts_result($key); }
                else { $this->process_collector_result($key); }
                return true;
                }, PHP_INT_MAX, 3);
                return new WP_REST_Response(null, 202);
            }));
    }

    private function collector_dispatch_worker($kind, $key)
    {
        $url = rest_url('ultracache/v1/collector/worker');
        $response = ultracache_safe_loopback_remote_request($url, array('method' => 'POST', 'blocking' => false, 'timeout' => 0,
            'redirection' => 0, 'headers' => array('Cache-Control' => 'no-store'),
            'body' => array('kind' => $kind, 'key' => $key, 'signature' => hash_hmac('sha256', $kind . ':' . $key, wp_salt('auth')))), 'collector-worker');
        if (is_wp_error($response)) {
            $this->collector_record_failure('collector_dispatch_failed', $response->get_error_message(), array('stage' => $kind, 'detail' => $key));
            return $response;
        }
        return true;
    }

    public function dispatch_captured_collector_pages()
    {
        if ($this->page_cache_publication_retired) { return; }
        if (!$this->collector_pending_dispatch && !$this->collector_pending_session_dispatch) { return; }
        $pending = $this->collector_pending_dispatch; $this->collector_pending_dispatch = array();
        $sessions = $this->collector_pending_session_dispatch; $this->collector_pending_session_dispatch = array();
        // Native session shutdown may still persist legitimate application
        // writes. Run investigation in the existing independent worker, so the
        // original visitor's lock is not held through six source renders.
        foreach ($sessions as $key => $queued) { $this->collector_dispatch_worker('php-session', $key); }
        if (!$pending) { return; }
        if (function_exists('fastcgi_finish_request') && 'cli' !== PHP_SAPI) {
            $previous_ignore = ignore_user_abort(true);
            try {
                if (fastcgi_finish_request()) {
                    // Keep this worker alive if a filter writes or flushes output
                    // after the response has closed. No additional FPM slot is needed.
                    foreach ($pending as $version => $queued) { $this->process_captured_collector_page($version); }
                    return;
                }
            } finally { ignore_user_abort($previous_ignore); }
        }
        foreach ($pending as $version => $queued) { $this->collector_dispatch_worker('collect', $version); }
    }

    private function process_captured_collector_page($version)
    {
        return $this->with_collector_worker_operation(fn()=>$this->process_owned_captured_collector_page($version));
    }

    private function process_owned_captured_collector_page($version)
    {
        $jobs = $this->collect_captured_page($version);
        // Retirement can happen before collection creates a processing plan.
        // There is no publication to perform for that retired/superseded work.
        // Real collection failures still publish their truthful failed state.
        if (is_wp_error($jobs) && in_array($jobs->get_error_code(), array('collector_source_retired', 'collector_publication_superseded'), true)) { return; }
        $publication = $this->publish_collector_page($version);
        if (is_wp_error($publication) && 'collector_source_retired' === $publication->get_error_code()) { return; }
        if (is_wp_error($jobs)) { return; }
        // An acknowledged worker already owns the execution context. Each
        // subsystem retains its normal result lock and publication checks.
        foreach ($jobs as $job) {
            $row = Ultra_Cache_Processing_Results::get($job);
            if (is_array($row) && 'queued' === $row['state']) { $this->process_collector_result($job); }
        }
    }

    private function collector_settings_identity()
    {
        // Operator/backend changes do not alter this render's selected output.
        // Share the same frontend policy used by normal Settings invalidation.
        return Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings());
    }

    /** Retain invalidation identity in the existing SQL capture, without filesystem links. */
    private function collector_export_source($version, $source = null, $resource_result = false)
    {
        $source = $source ?? $this->page_cache_source;
        if (!is_array($source) || !empty($source['error'])) {
            throw new RuntimeException('The original page invalidation state is unavailable.');
        }
        if (!empty($source['retired'])) { throw new Ultra_Cache_Collector_Publication_Retired('A real cache purge occurred after this page content was read.'); }
        $export = array();
        foreach ($source['entries'] as $path => $handle) {
            if (!is_resource($handle)) { $export[$path] = null; continue; }
            $stat = fstat($handle);
            if (!is_array($stat)) { throw new RuntimeException('The original invalidation entry could not be inspected.'); }
            $cause = '';
            $generation = $this->page_cache_file_operation(static fn() => stream_get_contents($handle, 65, 0), $cause);
            if (!is_string($generation) || !preg_match('/\A(?:[a-f0-9]{64})?\z/D', $generation)) {
                throw new RuntimeException('The page invalidation identity could not be read. ' . $cause);
            }
            // Existing empty entries stay valid. Every subsequent real purge
            // writes a new random generation, so inode reuse cannot revive one.
            $export[$path] = array('device' => (string) $stat['dev'], 'inode' => (string) $stat['ino'], 'generation' => $generation);
        }
        return $export;
    }

    private function collector_import_source(array $page)
    {
        $source = array('entries' => array(), 'error' => '');
        try {
            foreach ($page['source'] as $path => $reference) {
                if (!in_array($path, array($this->get_page_cache_invalidation_path(), $this->get_page_cache_invalidation_path($page['url'])), true)) {
                    throw new RuntimeException('Invalid collector source path.');
                }
                if (null === $reference) { $source['entries'][$path] = null; continue; }
                if (is_array($reference)) {
                    if (!is_string($reference['device'] ?? null) || !preg_match('/\A[0-9]+\z/D', $reference['device'])
                        || !is_string($reference['inode'] ?? null) || !preg_match('/\A[0-9]+\z/D', $reference['inode'])
                        || !is_string($reference['generation'] ?? null) || !preg_match('/\A(?:[a-f0-9]{64})?\z/D', $reference['generation'])) {
                        throw new RuntimeException('Invalid collector source identity.');
                    }
                    if (!ultracache_is_allowed_readable_path($path, 'collector_source')) { throw new RuntimeException('Collector source is outside readable storage.'); }
                    $cause = '';
                    if ($this->page_cache_data_path_is_absent($path, $cause)) { $source['retired'] = true; continue; }
                    $handle = $this->page_cache_file_operation(static fn() => fopen($path, 'rb'), $cause);
                    if (!is_resource($handle)) {
                        $observation_error = '';
                        if ($this->page_cache_data_path_is_absent($path, $observation_error)) { $source['retired'] = true; continue; }
                        throw new RuntimeException('Collector source entry could not be opened. ' . $cause);
                    }
                    $source['entries'][$path] = $handle;
                    $stat = fstat($handle);
                    $generation = $this->page_cache_file_operation(static fn() => stream_get_contents($handle, 65, 0), $cause);
                    if (!is_array($stat) || !is_string($generation)) { throw new RuntimeException('Collector source identity could not be inspected. ' . $cause); }
                    if ((string) $stat['dev'] !== $reference['device'] || (string) $stat['ino'] !== $reference['inode']
                        || !hash_equals($reference['generation'], $generation)) { $source['retired'] = true; }
                    continue;
                }
                // The only source paths accepted are the actual URL/global entries.
                if (!in_array($path, array($this->get_page_cache_invalidation_path(), $this->get_page_cache_invalidation_path($page['url'])), true)
                    || !preg_match('~\A(?:pages|results)/' . preg_quote($page['version'], '~') . '/source-[0-9]+\.json\z~D', $reference)) {
                    throw new RuntimeException('Invalid collector source reference.');
                }
                $cause = ''; $link = $this->collector_root() . $reference;
                if (!ultracache_is_allowed_readable_path($link, 'collector_source')) { throw new RuntimeException('Collector source link is outside readable storage.'); }
                $handle = $this->page_cache_file_operation(static fn() => fopen($link, 'rb'), $cause);
                if (!is_resource($handle)) { throw new RuntimeException('Collector source entry could not be opened. ' . $cause); }
                $source['entries'][$path] = $handle;
            }
        } catch (Throwable $failure) {
            $this->release_page_cache_source($source);
            throw $failure;
        }
        return $source;
    }

    private function collector_capture_registry($registry)
    {
        if (!is_object($registry)) { return array('registered' => array(), 'queue' => array()); }
        $registered = array();
        foreach ($registry->registered as $handle => $asset) {
            $registered[$handle] = array('handle' => $handle, 'src' => $asset->src,
                'deps' => $asset->deps, 'ver' => $asset->ver, 'args' => $asset->args, 'extra' => $asset->extra);
        }
        return array('registered' => $registered, 'queue' => $registry->queue,
            'done' => $registry->done, 'groups' => $registry->groups ?? array());
    }

    /** Lightweight capture only. Discovery and subsystem registration run later. */
    private function capture_collector_page($html, $url, array $subsystems, array $context = array())
    {
        return $this->with_collector_store_owner(fn() => $this->capture_owned_collector_page($html, $url, $subsystems, $context));
    }

    private function capture_owned_collector_page($html, $url, array $subsystems, array $context)
    {
        $this->require_current_collector_publication();
        global $wp_scripts, $wp_styles;
        $settings_identity = $this->collector_settings_identity();
        $scripts = $context['scripts'] ?? $this->collector_capture_registry($wp_scripts);
        $styles = $context['styles'] ?? $this->collector_capture_registry($wp_styles);
        $source = $context['source'] ?? $this->page_cache_source;
        // A new render is a new source observation even when its HTML bytes
        // match. Keep its page plan separate; resource builders reuse their
        // source-specific outputs instead of treating an older plan as fresh.
        $capture_id = $context['capture_id'] ?? wp_generate_uuid4();
        $public_cookies = $context['public_cookies'] ?? ultracache_page_cache_public_cookie_values(
            (array) ($this->get_settings()['cookie_policy_rules'] ?? array()), (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
        $source_headers = ultracache_page_cache_source_response_headers();
        $generation = array();
        foreach (($source['entries'] ?? array()) as $path => $handle) {
            $stat = is_resource($handle) ? fstat($handle) : null;
            $generation[$path] = is_array($stat) ? array($stat['dev'], $stat['ino']) : null;
        }
        $context_identity = hash('sha256', serialize(array($generation, $scripts, $styles, $capture_id, !empty($context['build_css_bundle']), $public_cookies)));
        $version = hash('sha256', $url . "\0" . $settings_identity . "\0" . $context_identity . "\0" . $html);
        $prefix = 'pages/' . $version . '/';
        $this->collector_write($prefix . 'original.html', $html);
        $page = array('version' => $version, 'url' => $url,
            'locale' => $context['locale'] ?? ultracache_varnish_esi_get_current_locale(),
            'language' => $context['language'] ?? ultracache_varnish_esi_get_current_language(),
            'cache_rel_path' => substr($this->get_cache_path($url, $public_cookies), strlen(trailingslashit(ULTRACACHE_CACHE_DIR))),
            'public_cookies' => $public_cookies,
            'cookie_vary_owned' => $context['cookie_vary_owned'] ?? !ultracache_page_cache_headers_vary_cookie($source_headers),
            'capture_id' => $capture_id,
            'settings_identity' => $settings_identity, 'context_identity' => $context_identity, 'html_ref' => $prefix . 'original.html',
            'php_session_public' => $context['php_session_public'] ?? null,
            'source' => $this->collector_export_source($version, $source),
            'scripts' => $scripts, 'styles' => $styles,
            'esi_provenance' => $context['esi_provenance'] ?? $this->collector_esi_provenance(),
            'build_css_bundle' => !empty($context['build_css_bundle']),
            'force_apache_static_alias' => !empty($context['force_apache_static_alias']),
            'subsystems' => $subsystems, 'created_at' => gmdate('c'),
            'source_cookie_names' => $context['source_cookie_names'] ?? ultracache_page_cache_source_cookie_names($source_headers),
            'source_form_nonces' => $context['source_form_nonces'] ?? Ultra_Cache_ESI_Nonces::capture_public_form_nonces($html),
            'guest_cookie_runtime' => $context['guest_cookie_runtime'] ?? Ultra_Cache_Guest_Publication::runtime_requested(),
            'response_headers' => $context['response_headers'] ?? ultracache_page_cache_capture_response_headers($source_headers),
            'litespeed_tags' => $context['litespeed_tags'] ?? $this->get_litespeed_semantic_tags_for_current_query($url));
        $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::save_capture($page));
        if (empty($context['synchronous'])) { $this->collector_pending_dispatch[$version] = true; }
        return $page;
    }

    /** The current version belongs to the atomically published HTML, not another commit. */
    private function collector_current_publication_version($file)
    {
        $publication = $this->page_cache_file_operation(static fn() => ultracache_page_cache_read_publication_header($file), $cause);
        if (!is_array($publication) && '' !== $cause) {
            throw new RuntimeException('The current HTML publication could not be read: ' . $cause);
        }
        return (string) ($publication['processing']['version'] ?? '');
    }

    /** Runs in a detached collector or selected Warm, never the visitor callback. */
    public function collect_captured_page($version, $synchronous = false)
    {
        return $this->with_collector_worker_operation(fn()=>$this->collect_owned_captured_page($version,$synchronous));
    }

    private function collect_owned_captured_page($version, $synchronous)
    {
        $lock = null; $source = null;
        try {
            $page = $this->collector_capture($version);
            if (!hash_equals($page['settings_identity'], $this->collector_settings_identity())) {
                throw new RuntimeException('Settings changed after this page was captured.');
            }
            $original = $this->collector_read($page['html_ref']);
            if (!hash_equals($page['version'], hash('sha256', $page['url'] . "\0" . $page['settings_identity'] . "\0" . $page['context_identity'] . "\0" . $original))) {
                throw new RuntimeException('The original HTML version no longer matches its input.');
            }
            $file = $this->get_cache_path($page['url'], $page['public_cookies'] ?? array());
            $lock = $this->acquire_page_cache_variant_family_lock($file);
            if (empty($lock['acquired'])) {
                $this->require_current_collector_publication();
                throw new RuntimeException($lock['message'] ?? 'Could not acquire page reference publication ownership.');
            }
            $source = $this->collector_import_source($page);
            if (!$this->page_cache_source_is_current($source, $file)) {
                $write_error = $this->get_last_cache_write_error();
                if ('render_invalidated_by_purge' === ($write_error['code'] ?? '')) {
                    return new WP_Error('collector_source_retired', $write_error['message'], array('url' => $page['url'], 'version' => $version));
                }
                throw new RuntimeException($write_error['message']);
            }
            // Detached work belongs to the latest captured plan. A selected
            // Warm prepares its own source without reserving the visitor slot.
            if (!$synchronous) {
                if ($this->collector_current_publication_version($file) !== $page['version']) {
                    return new WP_Error('collector_publication_superseded', 'This original HTML version was superseded before collection.',
                        array('url' => $page['url'], 'version' => $version));
                }
            }
            $collector_key = hash('sha256', 'collector-capture-v1|' . $page['version']);
            $collector = Ultra_Cache_Processing_Results::register_page('collector', $collector_key, $version);
            if (is_wp_error($collector)) { throw new RuntimeException($collector->get_error_message()); }
            $mapped = Ultra_Cache_WP::track_processing_result_references($file, $page['version'], array('collector' => $collector_key), $page['url'], false);
            if (is_wp_error($mapped)) { $this->collector_record_failure('collector_reference_failed', $mapped->get_error_message(), array('url' => $page['url'], 'stage' => 'references')); }
            if ('done' === $collector['state']) {
                $ready = $this->collector_plan($version);
                if (empty($ready['collection_error'])) { return $ready['jobs']; }
            }
            if ('queued' !== $collector['state']) {
                $queued = Ultra_Cache_Processing_Results::queue_again($collector_key);
                if (is_wp_error($queued)) { throw new RuntimeException($queued->get_error_message()); }
            }
            $started = Ultra_Cache_Processing_Results::start($collector_key);
            if (is_wp_error($started)) { throw new RuntimeException($started->get_error_message()); }
            if (!$started) { throw new RuntimeException('The collector could not enter processing.'); }
            // Every subsystem consumes this same captured document and context.
            $document_identity = hash('sha256', $page['url'] . "\0" . $page['settings_identity'] . "\0" . $page['context_identity'] . "\0" . $original);
            $jobs = array('collector' => $collector_key);
            $page['processing_html_ref'] = $page['html_ref'];
            $processing_html = $original;
            if (in_array('cleanup', $page['subsystems'], true)) {
                $cleanup_key = hash('sha256', 'collector-cleanup-v2|' . $document_identity);
                $jobs['cleanup'] = $cleanup_key;
                $previous_url = $this->collector_request_url;
                $this->collector_request_url = $page['url'];
                try {
                    $row = Ultra_Cache_Processing_Results::register_page('cleanup', $cleanup_key, $version);
                    if (is_wp_error($row)) { throw new RuntimeException($row->get_error_message()); }
                    if ('done' === $row['state']) {
                        $cleanup = $this->collector_result_output($cleanup_key);
                    } else {
                        // This collector owns the native page-family mutex.
                        // A prior collector's unfinished claim is no longer live.
                        if ('queued' !== $row['state']) {
                            $queued = Ultra_Cache_Processing_Results::queue_again($cleanup_key);
                            if (is_wp_error($queued)) { throw new RuntimeException($queued->get_error_message()); }
                        }
                        $started = Ultra_Cache_Processing_Results::start($cleanup_key);
                        if (is_wp_error($started) || !$started) { throw new RuntimeException('The cleanup result could not enter processing.'); }
                        $cleanup = $this->process_collected_cleanup(array_merge($page, array('html' => $original, 'settings' => $this->get_settings())));
                    }
                    $proof = Ultra_Cache_HTML_Composer::compose($original, $cleanup['groups']);
                    if ($proof['errors'] || $proof['pending']) { throw new RuntimeException('The resource-removal result does not match this original page.'); }
                    $removals = $cleanup['groups']['asset-cleanup']['replacements'];
                    usort($removals, static fn($a, $b) => $b['offset'] <=> $a['offset']);
                    foreach ($removals as $edit) {
                        if ('' !== $edit['html']) { throw new RuntimeException('Resource cleanup returned a change other than removal.'); }
                        // Consumers see only surviving resources. Equal byte
                        // length keeps all their edits tied to the original.
                        $processing_html = substr_replace($processing_html, str_repeat(' ', $edit['length']), $edit['offset'], $edit['length']);
                    }
                    if ('done' !== $row['state']) {
                        $saved = $this->collector_finish_output($cleanup_key, $cleanup);
                        if (is_wp_error($saved)) { throw new RuntimeException($saved->get_error_message()); }
                    }
                } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
                    throw $retired;
                } catch (Throwable $failure) {
                    $processing_html = $original;
                    $page['processing_html_ref'] = $page['html_ref'];
                    Ultra_Cache_Processing_Results::finish($cleanup_key, '', new WP_Error('collector_cleanup_failed', $failure->getMessage()));
                    $this->collector_record_failure('collector_cleanup_failed', $failure->getMessage(), array('url' => $page['url'], 'stage' => 'cleanup'));
                } finally { $this->collector_request_url = $previous_url; }
            }
            $projection_identity = hash('sha256', 'collector-input-v1|' . $page['version'] . '|' . hash('sha256', $processing_html));
            if ($processing_html !== $original) {
                $page['processing_html_ref'] = $this->collector_write('results/' . $projection_identity . '/input.html', $processing_html);
            }
            foreach ($page['subsystems'] as $subsystem) {
                if ('cleanup' === $subsystem) { continue; }
                $identity = in_array($subsystem, array('javascript', 'iframes'), true) ? $document_identity : $page['version'];
                $key = hash('sha256', 'collector-v4|' . $subsystem . '|' . $identity . '|' . hash('sha256', $processing_html));
                $jobs[$subsystem] = $key;
            }
            $page['jobs'] = $jobs;
            $plan_key = Ultra_Cache_Collector_Store::plan_key($page);
            if (is_wp_error($plan_key)) { throw new RuntimeException($plan_key->get_error_message()); }
            foreach ($jobs as $subsystem => $key) {
                if (in_array($subsystem,array('collector','cleanup'),true)) { continue; }
                $dependencies = $processing_html === $original ? array() : array($jobs['cleanup']);
                $row = Ultra_Cache_Processing_Results::register_page($subsystem, $key, $version, $plan_key, $dependencies);
                if (is_wp_error($row)) { throw new RuntimeException($row->get_error_message()); }
            }
            // Each work item retains its exact source view even if another
            // collection selects a newer plan while it runs.
            $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::save_plan($page));
            $mapped = Ultra_Cache_WP::track_processing_result_references($file, $page['version'], $jobs, $page['url'], false);
            if (is_wp_error($mapped)) { $this->collector_record_failure('collector_reference_failed', $mapped->get_error_message(), array('url' => $page['url'], 'stage' => 'references')); }
            $saved = $this->collector_finish_output($collector_key, array('groups' => array(), 'plan_key' => $plan_key));
            if (is_wp_error($saved)) { throw new RuntimeException($saved->get_error_message()); }
            return $jobs;
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            return new WP_Error('collector_source_retired', $retired->getMessage());
        } catch (Throwable $failure) {
            if (isset($collector_key)) { Ultra_Cache_Processing_Results::finish($collector_key, '', new WP_Error('capture_processing_failed', $failure->getMessage())); }
            if (isset($page) && is_array($page)) {
                $page['jobs'] = $jobs ?? (isset($collector_key) ? array('collector' => $collector_key) : array());
                $page['processing_html_ref'] = $page['processing_html_ref'] ?? $page['html_ref'];
                $page['collection_error'] = $failure->getMessage();
                try {
                    $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::save_plan($page));
                } catch (Throwable $state_failure) {
                    $this->collector_record_failure('collector_failure_state_failed', $state_failure->getMessage(), array('stage' => 'collect', 'detail' => $version));
                }
            }
            $this->collector_record_failure('capture_processing_failed', $failure->getMessage(), array('stage' => 'collect', 'detail' => $version));
            return new WP_Error('capture_processing_failed', $failure->getMessage());
        } finally {
            if (is_array($source)) { $this->release_page_cache_source($source); }
            if (is_array($lock)) { $this->release_page_cache_variant_family_lock($lock); }
        }
    }

    /** Each call executes one independent subsystem and records its actual result. */
    public function process_collector_result($key, $publish = true, $retry_failed = false)
    {
        return $this->with_collector_worker_operation(fn()=>$this->process_collector_result_with_operation($key,$publish,$retry_failed));
    }

    private function process_collector_result_with_operation($key, $publish, $retry_failed)
    {
        $busy = false;
        $lock = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-result-' . $key), LOCK_EX, $busy, 0, 'collector-result');
        if (!is_resource($lock)) { return new WP_Error('collector_result_lock_failed', 'Could not own the subsystem result.'); }
        try {
            $row = Ultra_Cache_Processing_Results::get($key);
            if (is_wp_error($row)) { return $row; }
            if (!is_array($row)) { return new WP_Error('collector_result_missing', 'The subsystem result is unavailable.'); }
            if ('retiring' === $row['state']) { return new WP_Error('collector_result_retired', 'This unreferenced result is being retired; only a new source registration can renew it.'); }
            if ('done' === $row['state']) { return $this->collector_result_output($key); }
            if ('failed' === $row['state'] && !$retry_failed) { return new WP_Error($row['error_code'], $row['error_message']); }
            if ('queued' !== $row['state']) {
                $queued = $this->with_collector_store_owner(function () use ($key, $row) {
                    if ('running' === $row['state']) {
                        // The actual output mutex is now ours, so this previous
                        // claim has no live writer. There is no lease deadline.
                        $this->collector_record_failure('collector_worker_interrupted', 'The previous subsystem writer ended before recording completion.',
                            array('stage' => $row['subsystem'], 'detail' => $key));
                    }
                    return Ultra_Cache_Processing_Results::queue_again($key);
                });
                if (is_wp_error($queued)) { return $queued; }
            }
            return $this->process_owned_collector_result($key, $publish, $row);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function process_owned_collector_result($key, $publish, array $row)
    {
        $page = null;
        $started = $this->with_collector_store_owner(function () use ($key, $row, &$page) {
            $page = $this->collector_processing_page($row);
            $this->require_current_collector_source($page);
            return Ultra_Cache_Processing_Results::start($key);
        });
        if (is_wp_error($started) || !$started) { return $started; }
        $finished = false;
        register_shutdown_function(function () use ($key, &$finished, &$page, $publish) {
            if ($finished || $this->page_cache_publication_retired) { return; }
            $error = error_get_last();
            $message = $error ? $error['message'] . ' (' . basename($error['file']) . ':' . $error['line'] . ')'
                : 'The server ended processing before a result was completed.';
            Ultra_Cache_Processing_Results::finish($key, '', new WP_Error('collector_worker_interrupted', $message));
            $this->collector_record_failure('collector_worker_interrupted', $message, array('stage' => 'subsystem', 'detail' => $key));
            if ($publish && is_array($page)) { $this->publish_collector_page($page['version']); }
        });
        $previous_transform = $GLOBALS['ultracache_anonymous_public_cache_transform'] ?? null;
        $previous_url = $this->collector_request_url;
        $GLOBALS['ultracache_anonymous_public_cache_transform'] = true;
        try {
            $row = Ultra_Cache_Processing_Results::get($key);
            if (is_wp_error($row) || !is_array($row)) { throw new RuntimeException('The processing record is unavailable.'); }
            $this->collector_request_url = $page['url'];
            $this->collector_rewrite_failures = array();
            if (!hash_equals($page['settings_identity'], $this->collector_settings_identity())) { throw new RuntimeException('Settings changed before subsystem processing.'); }
            $input = $page;
            $original = $this->collector_read($page['html_ref']);
            $input['html'] = $page['processing_html_ref'] === $page['html_ref'] ? $original : $this->collector_read($page['processing_html_ref']);
            $input['request_url'] = $page['url'];
            $input['settings'] = $this->get_settings();
            $input['dashboard_settings'] = Ultra_Cache_WP::get_dashboard_settings();
            $method = 'process_collected_' . str_replace('-', '_', $row['subsystem']);
            if (!method_exists($this, $method)) { throw new RuntimeException('Subsystem is not connected: ' . $row['subsystem']); }
            $result = $this->$method($input);
            $this->require_current_collector_publication();
            if ($this->collector_rewrite_failures) { throw new RuntimeException(implode('; ', $this->collector_rewrite_failures)); }
            if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
            if (!is_array($result) || !isset($result['groups']) || !is_array($result['groups'])) { throw new RuntimeException('Subsystem did not return replacement groups.'); }
            $proof_groups = $result['groups'];
            if ($page['processing_html_ref'] !== $page['html_ref']) {
                $cleanup_key = $page['jobs']['cleanup'];
                $cleanup = Ultra_Cache_Processing_Results::get($cleanup_key);
                if (is_wp_error($cleanup) || !is_array($cleanup) || 'done' !== $cleanup['state']) { throw new RuntimeException('The resource-removal input is unavailable.'); }
                $cleanup_result = $this->collector_result_output($cleanup_key);
                foreach ($result['groups'] as &$group) { $group['dependencies'] = array_values(array_unique(array_merge($group['dependencies'] ?? array(), array('asset-cleanup')))); }
                unset($group);
                $result['result_dependencies'] = array_values(array_unique(array_merge($result['result_dependencies'] ?? array(), array($cleanup_key))));
                $proof_groups = array_merge($cleanup_result['groups'], $result['groups']);
            }
            $proof = Ultra_Cache_HTML_Composer::compose($original, $proof_groups);
            if ($proof['errors'] || $proof['pending']) { throw new RuntimeException(implode('; ', $proof['errors']) ?: 'A replacement dependency is incomplete.'); }
            $saved = $this->collector_finish_output($key, $result, $page);
            if (is_wp_error($saved)) { throw new RuntimeException($saved->get_error_message()); }
            $finished = true;
            $published = $publish ? $this->publish_collector_page($page['version']) : true;
            return is_wp_error($published) ? $published : $this->collector_result_output($key);
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            $finished = true;
            return new WP_Error('collector_source_retired', $retired->getMessage());
        } catch (Throwable $failure) {
            $finished = true;
            $error = new WP_Error('collector_subsystem_failed', $failure->getMessage());
            Ultra_Cache_Processing_Results::finish($key, '', $error);
            $this->collector_record_failure('collector_subsystem_failed', $failure->getMessage(),
                array('stage' => isset($row['subsystem']) ? $row['subsystem'] : 'subsystem', 'url' => $page['url'] ?? '', 'detail' => $key));
            // A failure is a publication change too. There may be no later
            // successful worker left to expose the truthful final state.
            if ($publish && is_array($page)) { $this->publish_collector_page($page['version']); }
            return $error;
        } finally {
            $this->collector_request_url = $previous_url;
            if (null === $previous_transform) { unset($GLOBALS['ultracache_anonymous_public_cache_transform']); }
            else { $GLOBALS['ultracache_anonymous_public_cache_transform'] = $previous_transform; }
        }
    }

    public function publish_collector_page($version, $require_complete = false)
    {
        return $this->with_collector_worker_operation(fn()=>$this->publish_owned_collector_page($version,$require_complete));
    }

    private function publish_owned_collector_page($version, $require_complete)
    {
        $source = null; $lock = null;
        $previous_esi = $this->collector_esi_provenance();
        $previous_async_rendered = $this->woocommerce_async_cart_rendered;
        $previous_async_failed = $this->woocommerce_async_cart_failed;
        try {
            if (!preg_match('/\A[a-f0-9]{64}\z/D', $version)) { throw new RuntimeException('Invalid page version.'); }
            $page = $this->collector_plan($version);
            $this->ultracache_issued_esi_directives = $page['esi_provenance']['varnish'] ?? array();
            $this->ultracache_issued_ajax_placeholders = $page['esi_provenance']['ajax'] ?? array();
            $this->ultracache_ajax_manifest_markup = $page['esi_provenance']['ajax_manifest'] ?? '';
            $this->litespeed_esi_issued_blocks = $page['esi_provenance']['litespeed'] ?? array();
            $this->woocommerce_async_cart_rendered = !empty($page['esi_provenance']['woo_async']);
            $this->woocommerce_async_cart_failed = false;
            $file = $this->get_cache_path($page['url'], $page['public_cookies'] ?? array());
            // Serialize completion/composition with the same actual publication
            // mutex as purge and ordinary writers, never with a timed job lease.
            $lock = $this->acquire_page_cache_variant_family_lock($file);
            if (!empty($lock['required']) && empty($lock['acquired'])) {
                $this->require_current_collector_publication();
                throw new RuntimeException($lock['message'] ?? 'Page publication ownership is unavailable.');
            }
            if (!hash_equals($page['settings_identity'], $this->collector_settings_identity())) { throw new RuntimeException('Settings changed before page publication.'); }
            $source = $this->collector_import_source($page);
            if (!$this->page_cache_source_is_current($source, $file)) {
                $write_error = $this->get_last_cache_write_error();
                if ('render_invalidated_by_purge' === ($write_error['code'] ?? '')) {
                    return new WP_Error('collector_source_retired', $write_error['message'], array('url' => $page['url'], 'version' => $version));
                }
                throw new RuntimeException($write_error['message']);
            }
            if (!$require_complete) {
                if ($this->collector_current_publication_version($file) !== $version) {
                    // Another render already owns this URL. The completed
                    // subsystem result remains valid; its old parent must not
                    // replace the newer publication or become a failure event.
                    return new WP_Error('collector_publication_superseded', 'This original HTML version was superseded.',
                        array('url' => $page['url'], 'version' => $version));
                }
            }
            $groups = array(); $states = array();
            if (!empty($page['collection_error'])) { $states['collector'] = 'failed'; }
            foreach ($page['jobs'] as $subsystem => $key) {
                $row = Ultra_Cache_Processing_Results::get($key);
                if (is_wp_error($row) || !is_array($row)) { throw new RuntimeException('A processing result could not be read: ' . $subsystem); }
                $states[$subsystem] = $row['state'];
                if ('done' !== $row['state']) { continue; }
                $result = $this->collector_result_output($key);
                foreach ($result['groups'] as $group_key => $group) {
                    $id = is_string($group_key) ? $group_key : ($group['id'] ?? $subsystem . '-' . $group_key);
                    if (isset($groups[$id])) { throw new RuntimeException('Duplicate replacement group identity: ' . $id); }
                    $groups[$id] = $group;
                }
            }
            $composition = Ultra_Cache_HTML_Composer::compose($this->collector_read($page['html_ref']), $groups);
            foreach ($composition['errors'] as $group => $message) {
                $this->collector_record_failure('collector_replacement_failed', $message,
                    array('url' => $page['url'], 'stage' => $group, 'detail' => $version,
                        'conflict' => $composition['conflicts'][$group] ?? array()));
            }
            $snapshot = null;
            $composition['html'] = $this->normalize_protocol_relative_urls_in_html($composition['html']);
            $composition['html'] = ultracache_rewrite_final_html_structure($composition['html'], $page, $this->get_settings());
            $composition['html'] = $this->apply_fragment_ajax_manifest($composition['html'], $page['url'], array('public_cookies' => $page['public_cookies'] ?? array()));
            if (is_wp_error($composition['html'])) { return $composition['html']; }
            // The raw render can contain one native packet shared by font and
            // interaction helpers. Neither subsystem may independently move
            // those same source bytes in its replacement group.
            $composition['html'] = $this->prepare_font_display_native_source_bootstrap($composition['html']);
            $composition['html'] = $this->ultracache_place_interaction_capture_before_page_scripts($composition['html']);
            $composition['html'] = $this->ultracache_compact_composed_runtime_bundles($composition['html'], (string) $page['url']);
            // Already prepared assets and HTML: the writer performs publication,
            // encoding and integrity only, never another optimization pass.
            $header_fields = isset($groups['styles']['response_headers']) && in_array('styles', $composition['applied'], true)
                ? $groups['styles']['response_headers'] : $page['response_headers'];
            $headers = array_map(static fn($line) => base64_decode($line, true), $header_fields);
            if ($this->woocommerce_async_cart_parent_approved()) { $headers[] = 'X-UltraCache-Woo-Async-Parent: 1'; }
            $complete = !array_diff($states, array('done')) && !$composition['pending'] && !$composition['errors'];
            $state = $complete ? 'done' : ((in_array('failed', $states, true) || $composition['errors']) ? 'failed' : 'preparing');
            if ($require_complete && !$complete) {
                $causes = $composition['errors'];
                foreach ($page['jobs'] as $subsystem => $key) {
                    $row = Ultra_Cache_Processing_Results::get($key);
                    if (is_array($row) && 'done' !== $row['state']) { $causes[$subsystem] = $row['error_message'] ?: $row['state']; }
                }
                return new WP_Error('warm_subsystem_failed', 'Warm processing is incomplete: ' . implode('; ', array_map(
                    static fn($name, $cause) => $name . ': ' . $cause, array_keys($causes), array_values($causes))),
                    array('errors' => $causes, 'subsystems' => $states,
                        'sourceNotices' => isset($causes['javascript']) ? $this->get_source_analysis_notices() : array()));
            }
            // A selected Warm owns its completed publication, not the interval
            // spent building resources. Ordinary visits can finish meanwhile;
            // their plans must not cancel the requested, still-current source.
            if (!$this->write_cache_file($file, $composition['html'], $page['url'], $page['litespeed_tags'], !empty($page['force_apache_static_alias']), $snapshot, $headers, $source,
                array('version' => $version, 'state' => $state, 'subsystems' => $states,
                    'locale' => $page['locale'] ?? ultracache_varnish_esi_get_current_locale(),
                    'language' => $page['language'] ?? ultracache_varnish_esi_get_current_language(),
                    'cookie_vary_owned' => !empty($page['cookie_vary_owned']),
                    'public_cookies' => $page['public_cookies'] ?? array(),
                    'php_session_public' => $page['php_session_public'] ?? null,
                    'immutable_images' => $this->collector_generates_immutable_images()),
                array('source_cookie_names' => $page['source_cookie_names'] ?? array(),
                    'source_form_nonces' => $page['source_form_nonces'] ?? array(),
                    'guest_cookie_runtime' => !empty($page['guest_cookie_runtime'])))) {
                throw new RuntimeException($this->get_last_cache_write_error()['message']);
            }
            // Retire the previous publication's result references only after
            // replacing its HTML. An in-place Warm may still be serving it.
            $mapped = Ultra_Cache_WP::track_processing_result_references($file, $version, $page['jobs'], $page['url']);
            if (is_wp_error($mapped)) {
                $this->collector_record_failure('collector_reference_failed', $mapped->get_error_message(), array('url' => $page['url'], 'stage' => 'references'));
            }
            $publication = array('html' => $composition['html'], 'complete' => $complete, 'subsystems' => $states, 'snapshot' => $snapshot);
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            return new WP_Error('collector_source_retired', $retired->getMessage());
        } catch (Throwable $failure) {
            $this->collector_record_failure('collector_publication_failed', $failure->getMessage(), array('stage' => 'publish', 'detail' => $version));
            return new WP_Error('collector_publication_failed', $failure->getMessage());
        } finally {
            $this->ultracache_issued_esi_directives = $previous_esi['varnish'];
            $this->ultracache_issued_ajax_placeholders = $previous_esi['ajax'];
            $this->ultracache_ajax_manifest_markup = $previous_esi['ajax_manifest'];
            $this->litespeed_esi_issued_blocks = $previous_esi['litespeed'];
            $this->woocommerce_async_cart_rendered = $previous_async_rendered;
            $this->woocommerce_async_cart_failed = $previous_async_failed;
            if (is_array($source)) { $this->release_page_cache_source($source); }
            if (is_array($lock)) { $this->release_page_cache_variant_family_lock($lock); }
        }
        // In-place Warm owns its configured proxy refill stages. A negotiated
        // native parent detects its exact retired source and reselects it on
        // demand. URL-wide BAN here would evict unrelated warmed cookie/image
        // contexts. Older transports still need their existing invalidation.
        // Release publication ownership before any proxy network operation so
        // another ready subsystem can publish independently.
        $backends = array(); $delivery_errors = array();
        if (!$require_complete) {
            if (Ultra_Cache_WP::is_varnish_enabled() && !Ultra_Cache_Public_Selection_Registration::owns_publication_replacement()) {
                $backends['varnish'] = static fn() => Ultra_Cache_WP::varnish_flush_url($page['url'], 'hard', 'collector-publication');
            }
            if (!empty(Ultra_Cache_WP::get_dashboard_settings()['liteSpeedCacheEnabled'])) {
                $backends['litespeed'] = static fn() => Ultra_Cache_WP::purge_litespeed_urls(array($page['url']), false, 'collector-publication');
            }
        }
        foreach ($backends as $backend => $invalidate) {
            try {
                $delivery = $invalidate();
                if (empty($delivery['success'])) {
                    $causes = array();
                    foreach ($delivery['urlResults'] ?? array() as $url_result) {
                        if (empty($url_result['success']) && !empty($url_result['message'])) { $causes[] = $url_result['message']; }
                    }
                    throw new RuntimeException($causes ? implode('; ', $causes) : ($delivery['message'] ?? 'The exact URL invalidation failed.'));
                }
                $publication['delivery'][$backend] = $delivery;
            } catch (Throwable $failure) {
                $message = ('varnish' === $backend ? 'Varnish' : 'LiteSpeed') . ' publication for ' . $page['url'] . ': ' . $failure->getMessage();
                $delivery_errors[$backend] = $message;
                $this->collector_record_failure('collector_delivery_failed', $message, array('url' => $page['url'], 'stage' => $backend, 'detail' => $version));
            }
        }
        if ($delivery_errors) { return new WP_Error('collector_delivery_failed', implode('; ', $delivery_errors), array('status' => 500, 'htmlPublished' => true, 'errors' => $delivery_errors)); }
        return $publication;
    }
}
