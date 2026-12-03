<?php
/** The synchronous Warm caller uses the same captured inputs and durable results. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Engine_Warm_Collector_Trait
{
    /** Explicit conversion discovery needs native parts, not delivery placeholders. */
    public function is_native_media_discovery_source()
    {
        return 'native-images-v1' === ultracache_server_value('HTTP_X_ULTRACACHE_MEDIA_DISCOVERY')
            && $this->is_warm_raw_source_loopback_request();
    }
    /** Explicit diagnostics reuse raw-source transport, without publishing or warming HTML. */
    public function capture_cookie_scan_source($url, array $cookies, array $part_scan = array())
    {
        $url = ultracache_runtime_js_scan_normalize_target_url($url);
        if ('' === $url) { return array('success' => false, 'message' => 'Cookie Scan requires a same-site URL.'); }
        $wire = array();
        foreach ($cookies as $name => $value) {
            if (!ultracache_cookie_policy_valid_name($name) || !is_string($value)
                || preg_match('/[\x00-\x20\x7f;]/', $name . $value)) {
                return array('success' => false, 'message' => 'A cookie cannot be represented as a valid request header.'
                    . (ultracache_cookie_policy_valid_name($name) ? ' Cookie: ' . $name . '.' : ' The cookie name is invalid.'));
            }
            $wire[] = $name . '=' . $value;
        }
        $conditions = array('userAgent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'acceptLanguage' => (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        foreach ($conditions as $value) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value)) { return array('success' => false, 'message' => 'A browser request condition contains an invalid header character.'); }
        }
        return $this->fetch_frontpage_css_source_html($url, 0, false, true,
            array('requestId' => bin2hex(random_bytes(16)), 'cookieHeader' => implode('; ', $wire), 'requestConditions' => $conditions,
                'partSample' => $part_scan['sample'] ?? '', 'partToken' => $part_scan['token'] ?? ''));
    }

    /** Fresh media discovery reuses raw Warm transport, without a cache/bundle build. */
    public function discover_frontpage_media($url, $manual_token, $force_regenerate_existing = false)
    {
        $media = Ultra_Cache_Media_Converter::get_instance();
        if (!$media->owns_manual_media_conversion_session($manual_token)) {
            return array('success' => false, 'message' => __('The dashboard media session is no longer owned by this action.', 'ultracache'));
        }
        $source = $this->fetch_frontpage_css_source_html($url, 0, false, true, null, true);
        if (empty($source['success'])) { return $source; }
        $styles = array(); $pending = array(); $seen = array(); $errors = array();
        foreach (ultracache_scan_raw_html_tags($source['html'], array('link')) as $raw) {
            $tag = new WP_HTML_Tag_Processor($raw['raw']); $tag->next_tag();
            if (!$this->html_rel_attribute_contains_stylesheet($tag->get_attribute('rel')) || null !== $tag->get_attribute('disabled')) { continue; }
            $href = $tag->get_attribute('href');
            if (is_string($href) && '' !== $href) { $pending[] = $this->absolutize_public_resource_url($href, $url); }
        }
        while ($pending) {
            $stylesheet = array_pop($pending);
            if (isset($seen[$stylesheet])) { continue; } $seen[$stylesheet] = true;
            $path = $this->resolve_local_path_from_public_url($stylesheet);
            if ('' !== $path) {
                $css = ultracache_guarded_asset_file_get_contents($path, 'css', 'homepage_media_discovery', false);
            } else {
                $response = ultracache_safe_remote_request($stylesheet, array('method' => 'GET', 'timeout' => 0), 'homepage_media_stylesheet');
                $css = !is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response) ? wp_remote_retrieve_body($response) : false;
            }
            if (!is_string($css)) { $errors[] = sprintf(__('Could not read homepage stylesheet: %s', 'ultracache'), $stylesheet); continue; }
            $styles[] = array('url' => $stylesheet, 'css' => $css);
            foreach ($this->runtime_font_css_imports($css, $stylesheet) as $import) { $pending[] = $import['url']; }
        }
        $result = $media->discover_homepage_media_from_html($source['html'], $url, $manual_token, $styles, $force_regenerate_existing);
        $result['errors'] = array_merge($errors, $result['errors']);
        $result['success'] = !$result['errors'];
        $result['message'] = sprintf(__('Found %1$d homepage image source(s); selected conversions: %2$d ready, %3$d pending.', 'ultracache'),
            $result['found'], $result['ready'], count($result['source_keys']));
        if ($result['errors']) { $result['message'] .= ' ' . implode(' | ', $result['errors']); }
        if ($result['unsupported']) { $result['message'] .= ' ' . sprintf(__('%d non-local or unsupported image source(s) remain unchanged.', 'ultracache'), $result['unsupported']); }
        return $result;
    }

    private function capture_warm_collector_registry($url, $html = '')
    {
        global $wp_scripts, $wp_styles;
        $source_headers = ultracache_page_cache_source_response_headers();
        $registry = array('url' => $url, 'capture_id' => wp_generate_uuid4(),
            'locale' => ultracache_varnish_esi_get_current_locale(),
            'language' => ultracache_varnish_esi_get_current_language(),
            'cookie_vary_owned' => !ultracache_page_cache_headers_vary_cookie($source_headers),
            'public_cookies' => ultracache_page_cache_public_cookie_values((array) ($this->get_settings()['cookie_policy_rules'] ?? array()),
                (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE')),
            'settings_identity' => $this->collector_settings_identity(),
            'scripts' => $this->collector_capture_registry($wp_scripts),
            'styles' => $this->collector_capture_registry($wp_styles),
            'esi_provenance' => $this->collector_esi_provenance(),
            'source_cookie_names' => ultracache_page_cache_source_cookie_names($source_headers),
            'source_form_nonces' => Ultra_Cache_ESI_Nonces::capture_public_form_nonces($html),
            'guest_cookie_runtime' => Ultra_Cache_Guest_Publication::runtime_requested(),
            'response_headers' => ultracache_page_cache_capture_response_headers($source_headers),
            'litespeed_tags' => $this->get_litespeed_semantic_tags_for_current_query($url));
        return $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::save_context($registry));
    }

    /** Read the authenticated source render, including its issued ESI bytes. */
    private function read_warm_collector_registry($url, $registry_key)
    {
        if (!is_string($registry_key) || !preg_match('/\A[a-f0-9]{64}\z/D', $registry_key)) {
            throw new RuntimeException('The Warm render did not return its captured dependency registry.');
        }
        $registry = $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::get_context($registry_key));
        // The source provider may resolve a public variant without an incoming
        // cookie. Bind both URLs using that same authenticated captured context.
        $file = $this->get_cache_path($url, $registry['public_cookies'] ?? array());
        if ($this->get_cache_path($registry['url'], $registry['public_cookies'] ?? array()) !== $file) {
            throw new RuntimeException('The Warm source URL changed after dependency capture.');
        }
        // The authenticated response body is the final source. Other output
        // buffers may legitimately change it after this dependency snapshot;
        // capture_collector_page fingerprints the actual received HTML.
        if (!hash_equals($registry['settings_identity'], $this->collector_settings_identity())) {
            throw new RuntimeException('The selected Warm settings changed after dependency capture.');
        }
        return $registry;
    }

    private function process_warm_collector_page($html, $url, $registry_key, array $source, $heartbeat = null, $build_css_bundle = false, $force_apache_static_alias = false, array $session_admission = array(), ?array $source_registry = null)
    {
        $previous_transform = $GLOBALS['ultracache_anonymous_public_cache_transform'] ?? null;
        $GLOBALS['ultracache_anonymous_public_cache_transform'] = true;
        try {
            $registry = $source_registry ?? $this->read_warm_collector_registry($url, $registry_key);
            $context = $registry;
            if ($session_admission) {
                if (empty($this->get_settings()['unused_php_session_cache_enabled'])
                    || !hash_equals($this->collector_settings_identity(), $session_admission['settings_identity'] ?? '')
                    || !hash_equals(hash('sha256', $html), $session_admission['source_body_hash'] ?? '')) {
                    throw new RuntimeException('The PHP session source approval is no longer current.');
                }
                $context['php_session_public'] = $session_admission;
            }
            $context['source'] = $source; $context['synchronous'] = true; $context['build_css_bundle'] = $build_css_bundle;
            $context['force_apache_static_alias'] = $force_apache_static_alias;
            $subsystems = $this->collector_selected_subsystems($this->get_settings(), $url);
            if ($build_css_bundle && !in_array('styles', $subsystems, true)) { $subsystems[] = 'styles'; }
            $page = $this->capture_collector_page($html, $url, $subsystems, $context);
            $jobs = $this->collect_captured_page($page['version'], true);
            if (is_wp_error($jobs)) { return $jobs; }
            foreach ($jobs as $subsystem => $key) {
                $row = Ultra_Cache_Processing_Results::get($key);
                if (is_wp_error($row)) { return $row; }
                if (is_array($row) && 'done' === $row['state']) { continue; }
                $stage = 'styles' === $subsystem ? 'css' : 'subsystem-' . $subsystem;
                if (is_callable($heartbeat) && false === $heartbeat($stage . '-before')) {
                    throw new RuntimeException('Warm ownership was lost before ' . $subsystem . '.');
                }
                if (is_array($row) && 'done' !== $row['state']) {
                    // Independent ready results survive another subsystem's
                    // failure. Warm publishes only after all selected work is done.
                    $processed = $this->process_collector_result($key, false, true);
                    if (is_wp_error($processed) && 'collector_source_retired' === $processed->get_error_code()) { return $processed; }
                }
                if (is_callable($heartbeat) && false === $heartbeat($stage . '-after')) {
                    throw new RuntimeException('Warm ownership was lost after ' . $subsystem . '.');
                }
            }
            $result = $this->publish_collector_page($page['version'], true);
            if (!is_wp_error($result) && isset($jobs['styles'])) {
                $row = Ultra_Cache_Processing_Results::get($jobs['styles']);
                $styles = $this->collector_result_output($jobs['styles']);
                $result['cssBundle'] = $styles['css_bundle'] ?? null;
            }
            return $result;
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            return new WP_Error('collector_source_retired', $retired->getMessage());
        } catch (Throwable $failure) {
            $this->collector_record_failure('warm_processing_failed', $failure->getMessage(), array('url' => $url, 'stage' => 'warm'));
            return new WP_Error('warm_processing_failed', $failure->getMessage());
        } finally {
            if (null === $previous_transform) { unset($GLOBALS['ultracache_anonymous_public_cache_transform']); }
            else { $GLOBALS['ultracache_anonymous_public_cache_transform'] = $previous_transform; }
        }
    }
}
