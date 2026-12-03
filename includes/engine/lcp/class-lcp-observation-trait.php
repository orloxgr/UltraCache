<?php
/**
 * Browser-observed LCP element/resource learning and page-specific preload helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_LCP_Observation_Trait
{

    private function get_lcp_observation_selector_hash($selector)
    {
        $selector = $this->normalize_manual_lcp_hero_selector($selector);
        return '' === $selector ? '' : hash('sha256', $selector);
    }

    private function get_automatic_lcp_observation_selector()
    {
        return '__ultracache_automatic_lcp__';
    }

    private function get_automatic_lcp_observation_selector_hash()
    {
        return hash('sha256', $this->get_automatic_lcp_observation_selector());
    }

    private function is_lcp_frontend_discovery_active(?array $settings = null)
    {
        $settings = null === $settings ? $this->get_settings() : $settings;
        if (empty($settings['lcp_image_priority']) || empty($settings['lcp_frontend_discovery'])) {
            return false;
        }

        $duration = sanitize_key((string) ($settings['lcp_frontend_discovery_duration'] ?? 'indefinitely'));
        if ('indefinitely' === $duration) {
            return true;
        }

        $expires_at = absint($settings['lcp_frontend_discovery_expires_at'] ?? 0);
        return $expires_at > time();
    }

    private function normalize_lcp_request_credentials_mode($mode, $fallback = 'unknown')
    {
        $mode = sanitize_key((string) $mode);
        $allowed = array('unknown', 'none', 'anonymous', 'use-credentials', 'conflict', 'unavailable');
        if (in_array($mode, $allowed, true)) {
            return $mode;
        }

        $fallback = sanitize_key((string) $fallback);
        return in_array($fallback, $allowed, true) ? $fallback : 'unknown';
    }

    private function is_lcp_request_credentials_preload_contract_enabled(array $settings)
    {
        return !empty($settings['slider_safe_mode'])
            && !empty($settings['lcp_image_priority']);
    }

    private function is_lcp_request_credentials_learning_enabled(array $settings)
    {
        return $this->is_lcp_request_credentials_preload_contract_enabled($settings)
            && $this->is_lcp_frontend_discovery_active($settings);
    }

    private function is_lcp_request_credentials_mode_preload_usable($mode)
    {
        return in_array($this->normalize_lcp_request_credentials_mode($mode), array('none', 'anonymous', 'use-credentials'), true);
    }

    private function normalize_lcp_resource_request_credentials_mode($resource_type, $mode)
    {
        // Background observations refer to the painted CSS image. A slider's
        // auxiliary Image request does not change CSS's no-CORS fetch mode.
        // Apply this to saved observations too, including already locked maps.
        return 'background' === $resource_type ? 'none' : $this->normalize_lcp_request_credentials_mode($mode);
    }

    private function is_lcp_frontend_discovery_audience_allowed(array $settings)
    {
        if (!empty($settings['lcp_frontend_discovery_admins_only'])) {
            return is_user_logged_in() && current_user_can('manage_options');
        }

        return true;
    }

    private function create_lcp_observation_token($page_url, $selector_hash)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        $selector_hash = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $selector_hash));
        if ('' === $page_url || 64 !== strlen($selector_hash)) {
            return '';
        }

        return hash_hmac('sha256', $page_url . '|' . $selector_hash, wp_salt('nonce'));
    }

    private function validate_lcp_observation_token($token, $page_url, $selector_hash)
    {
        $token = strtolower(trim((string) $token));
        if (64 !== strlen($token)) {
            return false;
        }

        $expected = $this->create_lcp_observation_token($page_url, $selector_hash);
        return '' !== $expected && hash_equals($expected, $token);
    }

    private function normalize_lcp_learning_candidate(array $candidate)
    {
        $resource_type = sanitize_key((string) ($candidate['resource_type'] ?? 'unknown'));
        if (!in_array($resource_type, array('text', 'image', 'background', 'poster', 'video', 'unknown'), true)) {
            $resource_type = 'unknown';
        }
        $resource_url = in_array($resource_type, array('image', 'background', 'poster', 'video'), true)
            ? $this->normalize_public_resource_url((string) ($candidate['resource_url'] ?? ''))
            : '';
        $element_tag = substr(sanitize_key((string) ($candidate['element_tag'] ?? '')), 0, 80);
        $request_credentials_mode = $this->normalize_lcp_resource_request_credentials_mode($resource_type, $candidate['request_credentials_mode'] ?? 'unknown');
        $selector = sanitize_text_field((string) ($candidate['selector'] ?? ''));
        if ('' === $selector) {
            $selector = '' !== $element_tag ? $element_tag : 'unknown';
        }

        $fingerprint = hash('sha256', wp_json_encode(array(
            'resource_type' => $resource_type,
            'resource_url'             => $resource_url,
            'request_credentials_mode' => $request_credentials_mode,
            'element_tag'              => $element_tag,
            'selector'                 => $selector,
        )));

        return array(
            'fingerprint'   => $fingerprint,
            'resource_type' => $resource_type,
            'resource_url'             => $resource_url,
            'request_credentials_mode' => $request_credentials_mode,
            'element_tag'              => $element_tag,
            'selector'                 => $selector,
            'observed_at'              => max(1, absint($candidate['observed_at'] ?? time())),
            'sample_id'                => preg_match('/^[a-f0-9]{32}$/', (string) ($candidate['sample_id'] ?? '')) ? (string) $candidate['sample_id'] : '',
        );
    }

    private function get_lcp_candidate_from_row(array $row)
    {
        if (empty($row)) {
            return array();
        }
        return $this->normalize_lcp_learning_candidate(array(
            'resource_type' => (string) ($row['resource_type'] ?? 'unknown'),
            'resource_url'             => (string) ($row['resource_url'] ?? ''),
            'request_credentials_mode' => (string) ($row['request_credentials_mode'] ?? 'unknown'),
            'element_tag'              => (string) ($row['element_tag'] ?? ''),
            'selector'      => (string) ($row['selector'] ?? ''),
            'observed_at'   => absint($row['last_seen'] ?? time()),
        ));
    }

    private function decode_lcp_candidate_window($value)
    {
        if (is_array($value)) {
            $decoded = $value;
        } else {
            $decoded = json_decode((string) $value, true);
        }
        if (!is_array($decoded)) {
            return array();
        }

        $window = array();
        foreach (array_slice($decoded, -3) as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $normalized = $this->normalize_lcp_learning_candidate($candidate);
            if (64 === strlen((string) ($normalized['fingerprint'] ?? ''))) {
                $window[] = $normalized;
            }
        }
        return $window;
    }

    private function evaluate_lcp_candidate_window(array $existing, array $candidate)
    {
        $candidate = $this->normalize_lcp_learning_candidate($candidate);
        $window = $this->decode_lcp_candidate_window($existing['candidate_window'] ?? '');
        $had_learning_observation = !empty($window) || absint($existing['confirmation_count'] ?? 0) > 0;
        $window[] = $candidate;
        $window = array_slice($window, -3);

        $counts = array();
        foreach ($window as $item) {
            $fingerprint = (string) ($item['fingerprint'] ?? '');
            if (64 === strlen($fingerprint)) {
                $counts[$fingerprint] = ($counts[$fingerprint] ?? 0) + 1;
            }
        }

        $winner_fingerprint = '';
        foreach ($counts as $fingerprint => $count) {
            if ($count >= 2) {
                $winner_fingerprint = $fingerprint;
                break;
            }
        }

        $active = $this->get_lcp_candidate_from_row($existing);
        if (!$had_learning_observation || empty($active)) {
            $active = $candidate;
        }
        if ('' !== $winner_fingerprint) {
            foreach (array_reverse($window) as $item) {
                if (hash_equals($winner_fingerprint, (string) ($item['fingerprint'] ?? ''))) {
                    $active = $item;
                    break;
                }
            }
        }

        $active_fingerprint = (string) ($active['fingerprint'] ?? '');
        $confirmation_count = 0;
        foreach ($window as $item) {
            if (64 === strlen($active_fingerprint) && hash_equals($active_fingerprint, (string) ($item['fingerprint'] ?? ''))) {
                $confirmation_count++;
            }
        }

        return array(
            'active'             => $active,
            'window'             => $window,
            'learning_state'     => '' !== $winner_fingerprint ? 'locked' : 'learning',
            'confirmation_count' => max(1, $confirmation_count),
            'locked_at'          => '' !== $winner_fingerprint ? time() : 0,
        );
    }

    private function lcp_observation_candidate_matches_record(array $record, $resource_type, $resource_url, $tag, $element_selector)
    {
        return (string) ($record['resource_type'] ?? '') === (string) $resource_type
            && $this->normalize_public_resource_url((string) ($record['resource_url'] ?? '')) === $this->normalize_public_resource_url((string) $resource_url)
            && (string) ($record['element_tag'] ?? '') === (string) $tag
            && (string) ($record['selector'] ?? '') === (string) $element_selector;
    }

    private function normalize_lcp_observation_page_url($url)
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url) {
            return '';
        }

        $parts = wp_parse_url($url);
        $home_parts = wp_parse_url(home_url('/'));
        if (!is_array($parts) || !is_array($home_parts) || empty($parts['host'])) {
            return '';
        }

        if (function_exists('ultracache_is_strict_frontend_loopback_url')) {
            if (!ultracache_is_strict_frontend_loopback_url($url)) {
                return '';
            }
        } elseif (empty($home_parts['host']) || strtolower((string) $parts['host']) !== strtolower((string) $home_parts['host'])) {
            return '';
        }

        $scheme = !empty($parts['scheme']) ? strtolower((string) $parts['scheme']) : (!empty($home_parts['scheme']) ? strtolower((string) $home_parts['scheme']) : 'https');
        if (!in_array($scheme, array('http', 'https'), true)) {
            return '';
        }

        $query = '';
        if (isset($parts['query']) && '' !== (string) $parts['query']) {
            // Use the same selected query dimensions and identity as HTML caching.
            // Never merge distinct page variants or retain arbitrary session args.
            $evaluation = $this->evaluate_query_for_cache((string) $parts['query']);
            if (empty($evaluation['cacheable'])) {
                return '';
            }
            $query = '?' . $evaluation['normalized_query'];
        }

        $path = isset($parts['path']) ? '/' . ltrim((string) $parts['path'], '/') : '/';
        $port = isset($parts['port']) ? ':' . absint($parts['port']) : '';
        return esc_url_raw($scheme . '://' . strtolower((string) $parts['host']) . $port . $path . $query);
    }

    /**
     * Confirm that an LCP observation URL maps to a page-cacheable frontend URL.
     *
     * @param string $url Candidate page URL.
     * @return bool
     */
    public function is_lcp_observation_page_cacheable_url($url)
    {
        $url = $this->normalize_lcp_observation_page_url($url);
        if (!$this->is_lcp_observation_page_eligible_url($url)) {
            return false;
        }
        if (method_exists($this, 'inspect_url')) {
            $inspection = $this->inspect_url($url);
            return is_array($inspection) && !empty($inspection['cacheable']);
        }
        return method_exists($this, 'is_cacheable_local_url') && $this->is_cacheable_local_url($url);
    }

    /** A public LCP target is independent of permission to store its HTML. */
    public function is_lcp_observation_page_eligible_url($url)
    {
        static $decisions = array();

        $url = $this->normalize_lcp_observation_page_url($url);
        if ('' === $url) {
            return false;
        }
        if (array_key_exists($url, $decisions)) {
            return (bool) $decisions[$url];
        }

        $parts = wp_parse_url($url);
        $path = is_array($parts) && isset($parts['path']) ? '/' . ltrim((string) $parts['path'], '/') : '/';
        $path = strtolower($path);
        if (
            '/wp-admin' === $path
            || 0 === strpos($path, '/wp-admin/')
            || '/wp-login.php' === $path
            || preg_match('#/feed(?:/|$)#', $path)
        ) {
            $decisions[$url] = false;
            return false;
        }

        $query_vars = array();
        if (is_array($parts) && !empty($parts['query'])) {
            parse_str((string) $parts['query'], $query_vars);
        }
        $non_cacheable_query_keys = array(
            's',
            'preview',
            'preview_id',
            'preview_nonce',
            'customize_changeset_uuid',
            'elementor-preview',
            'wc-ajax',
            'add-to-cart',
            'rest_route',
        );
        foreach ($non_cacheable_query_keys as $query_key) {
            if (array_key_exists($query_key, $query_vars)) {
                $decisions[$url] = false;
                return false;
            }
        }

        $decisions[$url] = true;
        return true;
    }

    /**
     * Return the validated hosts allowed for browser-observed LCP resources.
     *
     * WordPress/CDN integrations commonly rewrite the public content, plugin,
     * theme, or uploads base URL. Those filtered public bases are accepted in
     * addition to UltraCache's trusted site hosts.
     *
     * @param string $page_url Observed page URL.
     * @return array<int,string>
     */
    private function get_lcp_observation_allowed_resource_hosts($page_url)
    {
        $urls = array(
            home_url('/'),
            site_url('/'),
            content_url('/'),
            plugins_url('/'),
        );

        if (function_exists('get_template_directory_uri')) {
            $urls[] = get_template_directory_uri();
        }
        if (function_exists('get_stylesheet_directory_uri')) {
            $urls[] = get_stylesheet_directory_uri();
        }
        if (function_exists('wp_upload_dir')) {
            $uploads = wp_upload_dir(null, false);
            if (is_array($uploads) && !empty($uploads['baseurl'])) {
                $urls[] = (string) $uploads['baseurl'];
            }
        }

        $hosts = function_exists('ultracache_get_trusted_hosts')
            ? (array) ultracache_get_trusted_hosts()
            : array();
        foreach ($urls as $url) {
            $host = wp_parse_url((string) $url, PHP_URL_HOST);
            $host = function_exists('ultracache_normalize_host')
                ? ultracache_normalize_host($host)
                : strtolower(rtrim(trim((string) $host), '.'));
            if ('' !== $host) {
                $hosts[] = $host;
            }
        }

        $hosts = (array) apply_filters('ultracache_lcp_observation_allowed_resource_hosts', $hosts, $page_url);
        $hosts = array_values(array_unique(array_filter(array_map(static function ($host) {
            return function_exists('ultracache_normalize_host')
                ? ultracache_normalize_host($host)
                : strtolower(rtrim(trim((string) $host), '.'));
        }, $hosts))));

        return $hosts;
    }

    private function get_lcp_observation_records_for_page($page_url, array $selectors)
    {
        $page_url = $this->normalize_lcp_observation_page_url($page_url);
        if ('' === $page_url || !$this->is_lcp_observation_page_eligible_url($page_url)) {
            return array();
        }

        if (empty($selectors)) {
            $rows = $this->get_automatic_lcp_observation_records_for_page_from_db($page_url);
            $records = array();
            $viewport_winners = array();
            foreach ($rows as $record) {
                if (!is_array($record)) {
                    continue;
                }

                $hash = (string) ($record['selector_hash'] ?? '');
                $viewport = (string) ($record['viewport'] ?? '');
                if (
                    64 !== strlen($hash)
                    || !in_array($viewport, array('mobile', 'tablet', 'desktop'), true)
                    || isset($viewport_winners[$viewport])
                ) {
                    continue;
                }

                $record['tag'] = (string) ($record['element_tag'] ?? '');
                $record['hits'] = absint($record['observation_count'] ?? 0);
                $records[$hash][$viewport] = $record;
                $viewport_winners[$viewport] = true;
            }

            return $records;
        }

        $valid_hashes = array();
        foreach ($selectors as $selector) {
            $hash = $this->get_lcp_observation_selector_hash($selector);
            if ('' !== $hash) {
                $valid_hashes[$hash] = true;
            }
        }
        if (empty($valid_hashes)) {
            return array();
        }

        $rows = $this->get_lcp_observation_records_for_page_from_db($page_url, array_keys($valid_hashes));
        $records = array();
        $viewport_winners = array();
        foreach ($rows as $record) {
            if (!is_array($record)) {
                continue;
            }

            $hash = (string) ($record['selector_hash'] ?? '');
            $viewport = (string) ($record['viewport'] ?? '');
            if (
                !isset($valid_hashes[$hash])
                || !in_array($viewport, array('mobile', 'tablet', 'desktop'), true)
                || isset($viewport_winners[$viewport])
            ) {
                continue;
            }

            $record['tag'] = (string) ($record['element_tag'] ?? '');
            $record['hits'] = absint($record['observation_count'] ?? 0);
            $records[$hash][$viewport] = $record;
            $viewport_winners[$viewport] = true;
        }

        return $records;
    }

    private function get_lcp_observation_records_for_current_request($page_url = '')
    {
        static $records_by_key = array();

        $page_url = $this->normalize_lcp_observation_page_url('' !== (string) $page_url ? $page_url : $this->get_current_request_url());
        $manual_configuration = $this->get_effective_manual_lcp_configuration($page_url);
        if (!empty($manual_configuration['images'])) {
            return array();
        }
        $selectors = isset($manual_configuration['selectors']) && is_array($manual_configuration['selectors'])
            ? $manual_configuration['selectors']
            : array();

        $cache_key = md5($page_url . '|' . wp_json_encode(array_values($selectors)));
        if (isset($records_by_key[$cache_key])) {
            return $records_by_key[$cache_key];
        }

        $records_by_key[$cache_key] = $this->get_lcp_observation_records_for_page($page_url, $selectors);
        return $records_by_key[$cache_key];
    }

    private function has_confirmed_lcp_observation_for_current_request()
    {
        return !empty($this->get_lcp_observation_records_for_current_request());
    }


    /**
     * Build one page-scoped LCP protection context shared by the HTML boundary
     * logic and the JavaScript router.
     *
     * Authority order is intentional: an explicit manual target wins, then a
     * browser-confirmed locked mapping, then a browser learning mapping. The
     * server heuristic is available only when final HTML is supplied because it
     * is a provisional fallback, not a persistent browser truth.
     *
     * @param string $html Optional final HTML for server-side fallback evidence.
     * @return array<string,mixed>
     */
    private function ultracache_get_lcp_protection_context($html = '')
    {
        static $request_context = null;

        if ('' === (string) $html && is_array($request_context)) {
            return $request_context;
        }

        $page_url = $this->normalize_lcp_observation_page_url($this->get_current_request_url());
        $context = array(
            'source' => 'none',
            'pageUrl' => $page_url,
            'locked' => false,
            'selectors' => array(),
            'resourceUrls' => array(),
            'records' => array(),
            'tokens' => array(),
        );

        $manual = $this->get_effective_manual_lcp_configuration($page_url);
        $manual_selectors = isset($manual['selectors']) && is_array($manual['selectors'])
            ? array_values(array_filter(array_map('strval', $manual['selectors'])))
            : array();
        $manual_images = isset($manual['images']) && is_array($manual['images'])
            ? array_values(array_filter(array_map('strval', $manual['images'])))
            : array();

        if (!empty($manual_selectors) || !empty($manual_images)) {
            $context['source'] = 'manual';
            $context['locked'] = true;
            $context['selectors'] = $manual_selectors;
            $context['resourceUrls'] = $manual_images;
        } else {
            $grouped = $this->get_lcp_observation_records_for_current_request();
            $locked = array();
            $learning = array();
            foreach ($grouped as $viewport_records) {
                if (!is_array($viewport_records)) {
                    continue;
                }
                foreach ($viewport_records as $record) {
                    if (!is_array($record)) {
                        continue;
                    }
                    $state = sanitize_key((string) ($record['learning_state'] ?? 'learning'));
                    if ('locked' === $state) {
                        $locked[] = $record;
                    } else {
                        $learning[] = $record;
                    }
                }
            }

            $active_records = !empty($locked) ? $locked : $learning;
            if (!empty($active_records)) {
                $context['source'] = !empty($locked) ? 'browser-locked' : 'browser-learning';
                $context['locked'] = !empty($locked);
                $context['records'] = $active_records;
                foreach ($active_records as $record) {
                    $selector = trim((string) ($record['selector'] ?? ''));
                    $resource_url = trim((string) ($record['resource_url'] ?? ''));
                    if ('' !== $selector && 'unknown' !== strtolower($selector)) {
                        $context['selectors'][] = $selector;
                    }
                    if ('' !== $resource_url) {
                        $context['resourceUrls'][] = $resource_url;
                    }
                }
            }
        }

        if ('none' === $context['source'] && is_string($html) && '' !== $html) {
            $candidate = $this->find_best_sr7_lcp_candidate($html);
            if (null === $candidate) {
                $candidate = $this->find_best_lcp_candidate_with_tag_processor($html);
            }
            if (is_array($candidate) && !empty($candidate['url'])) {
                $context['source'] = 'server-heuristic';
                $context['resourceUrls'][] = (string) $candidate['url'];
                $context['records'][] = $candidate;
            }
        }

        $context['selectors'] = array_values(array_unique(array_filter(array_map('strval', $context['selectors']))));
        $context['resourceUrls'] = array_values(array_unique(array_filter(array_map('strval', $context['resourceUrls']))));
        $context['tokens'] = $this->ultracache_build_lcp_protection_tokens($context['selectors'], $context['resourceUrls']);

        if ('' === (string) $html) {
            $request_context = $context;
        }

        return $context;
    }

    /** Build distinctive, vendor-agnostic tokens from the LCP selector/resource fingerprint. */
    private function ultracache_build_lcp_protection_tokens(array $selectors, array $resource_urls)
    {
        $tokens = array();
        $stop = array_fill_keys(array(
            'active', 'background', 'banner', 'container', 'content', 'desktop', 'element',
            'first', 'frontend', 'header', 'hero', 'image', 'inner', 'last', 'loaded',
            'main', 'mobile', 'outer', 'page', 'poster', 'section', 'slide', 'slider',
            'tablet', 'video', 'wrapper',
        ), true);

        $add = static function ($token) use (&$tokens, $stop) {
            $token = strtolower(trim((string) $token));
            $token = trim($token, " .#:_\\/\t\n\r\0\x0B");
            if (strlen($token) < 5 || isset($stop[$token]) || preg_match('/^[0-9_-]+$/', $token)) {
                return;
            }
            $tokens[$token] = true;
        };

        foreach ($selectors as $selector) {
            $selector = str_replace('\\\\', '', (string) $selector);
            if (preg_match_all('/[#.]([A-Za-z_][A-Za-z0-9_-]{3,})/', $selector, $matches)) {
                foreach ((array) $matches[1] as $identifier) {
                    $add($identifier);
                    foreach (preg_split('/[-_]+/', (string) $identifier) as $part) {
                        $add($part);
                    }
                }
            }
        }

        foreach ($resource_urls as $resource_url) {
            $path = (string) wp_parse_url((string) $resource_url, PHP_URL_PATH);
            $base = rawurldecode((string) pathinfo($path, PATHINFO_FILENAME));
            $base = preg_replace('/-\d+x\d+$/', '', (string) $base);
            $add($base);
            foreach (preg_split('/[-_]+/', (string) $base) as $part) {
                $add($part);
            }
        }

        $result = array_keys($tokens);
        usort($result, static function ($a, $b) {
            $length = strlen((string) $b) <=> strlen((string) $a);
            return 0 !== $length ? $length : strcmp((string) $a, (string) $b);
        });
        return array_slice($result, 0, 24);
    }

    /** Expose request-scoped LCP tokens to the browser runtime policy. */
    private function ultracache_get_lcp_protection_patterns_for_current_request()
    {
        $context = $this->ultracache_get_lcp_protection_context();
        return isset($context['tokens']) && is_array($context['tokens']) ? array_values($context['tokens']) : array();
    }

    /**
     * Determine whether one local script has deterministic evidence tying it to
     * the current LCP fingerprint. This is intentionally page-scoped and only
     * scans local source during HTML/cache generation; static cache hits never
     * execute this classifier.
     *
     * @return string Matched LCP evidence token or an empty string.
     */
    private function ultracache_lcp_protection_context_matches_script($handle, $src, $tag = '', array $settings = array(), array $context_override = array())
    {
        if (empty($settings['lcp_image_priority'])) {
            return '';
        }

        $context = !empty($context_override) ? $context_override : $this->ultracache_get_lcp_protection_context();
        $tokens = isset($context['tokens']) && is_array($context['tokens']) ? $context['tokens'] : array();
        if (empty($tokens) || 'none' === (string) ($context['source'] ?? 'none')) {
            return '';
        }

        $haystack = strtolower((string) $handle . "\n" . (string) $src . "\n" . (string) $tag);
        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token));
            if (strlen($token) >= 5 && false !== strpos($haystack, $token)) {
                return $token;
            }
        }

        if (!$this->is_same_host_public_url($src) || !$this->is_local_wp_content_script_url($src)) {
            return '';
        }

        $local_path = $this->resolve_local_path_from_public_url($src);
        if ('' === $local_path || !is_readable($local_path)) {
            return '';
        }
        $size = (int) @filesize($local_path);
        if ($size <= 0 || $size > 1572864) {
            return '';
        }

        $mtime = (int) @filemtime($local_path);
        $cache_key = md5($local_path . '|' . $mtime . '|' . implode('|', $tokens));
        static $matches = array();
        if (array_key_exists($cache_key, $matches)) {
            return (string) $matches[$cache_key];
        }

        $source = function_exists('ultracache_guarded_asset_file_get_contents')
            ? ultracache_guarded_asset_file_get_contents($local_path, 'js', 'lcp_script_protection_match', true)
            : '';
        if (!is_string($source) || '' === $source) {
            $matches[$cache_key] = '';
            return '';
        }

        $source = strtolower($source);
        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token));
            if (strlen($token) >= 5 && false !== strpos($source, $token)) {
                $matches[$cache_key] = $token;
                return $token;
            }
        }

        $matches[$cache_key] = '';
        return '';
    }

    /** Match a browser-observed simple selector against one raw opening tag. */
    private function ultracache_observed_lcp_selector_matches_raw_tag($selector, $tag_name, $opening_tag)
    {
        $selector = trim(str_replace('\\\\', '', (string) $selector));
        $tag_name = strtolower(trim((string) $tag_name));
        if ('' === $selector || 'unknown' === strtolower($selector) || '' === $tag_name || '' === (string) $opening_tag) {
            return false;
        }

        if (preg_match('/^#([A-Za-z_][A-Za-z0-9_-]*)$/', $selector, $id_match)) {
            return (string) $this->extract_attribute_from_html_tag($opening_tag, 'id') === (string) $id_match[1];
        }

        if (!preg_match('/^([A-Za-z][A-Za-z0-9:-]*)?((?:\.[A-Za-z_][A-Za-z0-9_-]*)+)$/', $selector, $class_match)) {
            return false;
        }
        $selector_tag = strtolower((string) ($class_match[1] ?? ''));
        if ('' !== $selector_tag && $selector_tag !== $tag_name) {
            return false;
        }

        preg_match_all('/\.([A-Za-z_][A-Za-z0-9_-]*)/', (string) ($class_match[2] ?? ''), $required_matches);
        $required = array_values(array_filter((array) ($required_matches[1] ?? array())));
        if (empty($required)) {
            return false;
        }
        $classes = preg_split('/\s+/', trim((string) $this->extract_attribute_from_html_tag($opening_tag, 'class')));
        $class_map = array_fill_keys(array_filter(is_array($classes) ? $classes : array()), true);
        foreach ($required as $class_name) {
            if (!isset($class_map[$class_name])) {
                return false;
            }
        }
        return true;
    }

    /** Match resource URLs only in body element tags, never HEAD preloads or script text. */
    private function find_lcp_resource_tag_boundary($html, $resource_url)
    {
        $body = stripos($html, '<body');
        if (false === $body) { $head_end = stripos($html, '</head>'); $body = false === $head_end ? 0 : $head_end + 7; }
        $needles = array_unique(array($resource_url, esc_url($resource_url), esc_attr($resource_url), str_replace('&', '&amp;', $resource_url)));
        foreach (ultracache_scan_raw_html_tags($html, array(), $body) as $tag) {
            if (!empty($tag['closing']) || in_array($tag['name'], array('link', 'script', 'style'), true)) { continue; }
            foreach ($needles as $needle) {
                if ('' !== $needle && false !== strpos((string) $tag['raw'], $needle)) { return (int) $tag['end']; }
            }
        }
        return -1;
    }

    /** Find the final-HTML boundary represented by the browser mapping. */
    private function ultracache_find_observed_lcp_boundary_offset($html)
    {
        if (!is_string($html) || '' === $html) {
            return -1;
        }

        $context = $this->ultracache_get_lcp_protection_context();
        if (!in_array((string) ($context['source'] ?? ''), array('browser-locked', 'browser-learning'), true)) {
            return -1;
        }

        $boundaries = array();
        foreach ((array) ($context['records'] ?? array()) as $record) {
            if (!is_array($record)) {
                continue;
            }
            $resource_url = trim((string) ($record['resource_url'] ?? ''));
            if ('' !== $resource_url) {
                $end = $this->find_lcp_resource_tag_boundary($html, $resource_url);
                if ($end > 0) { $boundaries[] = $end; }
            }

            $selector = trim((string) ($record['selector'] ?? ''));
            $tag_name = strtolower(trim((string) ($record['element_tag'] ?? ($record['tag'] ?? ''))));
            if ('' === $selector || '' === $tag_name) {
                continue;
            }
            foreach ((array) ultracache_scan_raw_html_tags($html, array($tag_name)) as $tag_record) {
                if (!empty($tag_record['closing'])) {
                    continue;
                }
                $opening = (string) ($tag_record['raw'] ?? '');
                if (!$this->ultracache_observed_lcp_selector_matches_raw_tag($selector, $tag_name, $opening)) {
                    continue;
                }
                $end = (int) ($tag_record['end'] ?? 0);
                if ($end > 0) {
                    $boundaries[] = $end;
                }
                break;
            }
        }

        return empty($boundaries) ? -1 : max($boundaries);
    }

    private function observed_lcp_attribute_contains_url($value, array $resource_urls, $page_url)
    {
        $value = trim((string) $value);
        if ('' === $value || empty($resource_urls)) {
            return false;
        }

        foreach (ultracache_extract_srcset_urls($value) as $candidate_url) {
            $url = $this->absolutize_public_resource_url((string) $candidate_url, $page_url);
            $url = $this->normalize_public_resource_url($url);
            if ('' !== $url && isset($resource_urls[$url])) {
                return true;
            }
        }

        return false;
    }

    private function get_observed_lcp_processor_selector($processor, $tag)
    {
        $tag = strtolower((string) $tag);
        $id = trim((string) $processor->get_attribute('id'));
        if ('' !== $id) {
            return '#' . $id;
        }

        $classes = preg_split('/\s+/', trim((string) $processor->get_attribute('class')));
        $classes = array_values(array_filter(array_slice(is_array($classes) ? $classes : array(), 0, 3)));
        return $tag . (empty($classes) ? '' : '.' . implode('.', $classes));
    }

    private function observed_lcp_selector_matches_processor($selector, $processor, $tag)
    {
        $selector = trim((string) $selector);
        $tag = strtolower(trim((string) $tag));
        if ('' === $selector || '' === $tag) {
            return false;
        }

        if ($selector === $this->get_observed_lcp_processor_selector($processor, $tag)) {
            return true;
        }

        if (preg_match('/[\s>+~:\[]/', $selector)) {
            return false;
        }

        $selector = preg_replace('/\\\\(.)/s', '$1', $selector);
        if (!is_string($selector) || '' === $selector) {
            return false;
        }

        if (preg_match('/^#([A-Za-z0-9_-]+)$/', $selector, $id_only_match)) {
            return (string) $id_only_match[1] === trim((string) $processor->get_attribute('id'));
        }

        $selector_tag = '';
        if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*)/', $selector, $tag_match)) {
            $selector_tag = strtolower((string) $tag_match[1]);
            $selector = substr($selector, strlen((string) $tag_match[0]));
        } elseif (0 !== strpos($selector, '.')) {
            return false;
        }
        if ('' !== $selector_tag && $selector_tag !== $tag) {
            return false;
        }

        $id = '';
        if (preg_match('/#([A-Za-z0-9_-]+)/', $selector, $id_match)) {
            $id = (string) $id_match[1];
            if ($id !== trim((string) $processor->get_attribute('id'))) {
                return false;
            }
        }

        preg_match_all('/\.([A-Za-z0-9_-]+)/', $selector, $class_matches);
        $required_classes = isset($class_matches[1]) && is_array($class_matches[1]) ? $class_matches[1] : array();
        $recognized = ('' !== $id ? '#' . $id : '') . (empty($required_classes) ? '' : '.' . implode('.', $required_classes));
        if ('' === $recognized || $recognized !== $selector) {
            return false;
        }

        $classes = preg_split('/\s+/', trim((string) $processor->get_attribute('class')));
        $classes = is_array($classes) ? array_fill_keys(array_filter($classes), true) : array();
        foreach ($required_classes as $class_name) {
            if (!isset($classes[$class_name])) {
                return false;
            }
        }

        return true;
    }

    private function observed_lcp_video_selector_matches_processor($selector, $processor)
    {
        return $this->observed_lcp_selector_matches_processor($selector, $processor, 'video');
    }

    private function is_observed_lcp_selector_specific($selector, $tag)
    {
        $selector = trim((string) $selector);
        $tag = strtolower(trim((string) $tag));
        if ('' === $selector || '' === $tag || 'unknown' === strtolower($selector) || $selector === $tag) {
            return false;
        }
        if (preg_match('/[\s>+~:\[]/', $selector)) {
            return false;
        }

        return false !== strpos($selector, '#') || false !== strpos($selector, '.');
    }

    private function normalize_lcp_observation_policy_record(array $record, $viewport)
    {
        $viewport = sanitize_key((string) $viewport);
        if (!in_array($viewport, array('mobile', 'tablet', 'desktop'), true)) {
            return array();
        }

        $resource_type = sanitize_key((string) ($record['resource_type'] ?? ''));
        if (!in_array($resource_type, array('image', 'background', 'poster', 'video'), true)) {
            return array();
        }

        $resource_url = $this->normalize_public_resource_url((string) ($record['resource_url'] ?? ''));
        if ('' === $resource_url) {
            return array();
        }

        $tag = sanitize_key((string) ($record['element_tag'] ?? ($record['tag'] ?? '')));
        $selector = trim((string) ($record['selector'] ?? ''));

        $record['viewport'] = $viewport;
        $record['resource_type'] = $resource_type;
        $record['resource_url'] = $resource_url;
        $record['request_credentials_mode'] = $this->normalize_lcp_resource_request_credentials_mode($resource_type, $record['request_credentials_mode'] ?? 'unknown');
        $record['element_tag'] = $tag;
        $record['tag'] = $tag;
        $record['selector'] = $selector;

        return $record;
    }

    private function get_lcp_observation_resource_policy(array $records, $include_request_credentials_mode = false)
    {
        $required_viewports = array('mobile', 'tablet', 'desktop');
        $records_by_viewport = array();
        $duplicate_viewport = false;

        foreach ($records as $selector_records) {
            if (!is_array($selector_records)) {
                continue;
            }
            foreach ($selector_records as $viewport => $record) {
                if (!is_array($record)) {
                    continue;
                }
                $normalized = $this->normalize_lcp_observation_policy_record($record, $viewport);
                if (empty($normalized)) {
                    continue;
                }
                $viewport = (string) $normalized['viewport'];
                if (isset($records_by_viewport[$viewport])) {
                    $duplicate_viewport = true;
                    continue;
                }
                $records_by_viewport[$viewport] = $normalized;
            }
        }

        $ordered_records = array();
        foreach ($required_viewports as $viewport) {
            if (isset($records_by_viewport[$viewport])) {
                $ordered_records[$viewport] = $records_by_viewport[$viewport];
            }
        }

        $policy = array(
            'classification'    => 'ambiguous',
            'records_by_viewport' => $ordered_records,
            'universal'         => array(),
            'viewport_specific'  => array(),
            'ambiguous'         => $ordered_records,
        );

        if ($duplicate_viewport || count($ordered_records) !== count($required_viewports)) {
            return $policy;
        }

        $resource_keys = array();
        foreach ($ordered_records as $record) {
            $resource_key = (string) $record['resource_type'] . '|' . (string) $record['resource_url'];
            if ($include_request_credentials_mode) {
                $resource_key .= '|' . (string) ($record['request_credentials_mode'] ?? 'unknown');
            }
            $resource_keys[] = $resource_key;
        }
        $resource_keys = array_values(array_unique($resource_keys));
        if (1 !== count($resource_keys)) {
            $policy['classification'] = 'viewport_specific';
            $policy['viewport_specific'] = $ordered_records;
            $policy['ambiguous'] = array();
            return $policy;
        }

        $first = reset($ordered_records);
        $element_keys = array();
        foreach ($ordered_records as $record) {
            $element_keys[] = (string) $record['element_tag'] . '|' . (string) $record['selector'];
        }
        $same_element = 1 === count(array_unique($element_keys));
        $markup_eligible = $same_element
            && in_array((string) ($first['resource_type'] ?? ''), array('image', 'poster', 'video'), true)
            && $this->is_observed_lcp_selector_specific(
                (string) ($first['selector'] ?? ''),
                (string) ($first['element_tag'] ?? '')
            );

        $policy['classification'] = 'universal';
        $policy['universal'] = array(
            'record'         => $first,
            'records'        => $ordered_records,
            'markup_eligible' => $markup_eligible,
        );
        $policy['ambiguous'] = array();

        return $policy;
    }

    private function apply_observed_lcp_priority_markup($html, $page_url = '')
    {
        if (!is_string($html) || '' === $html || !$this->html_tag_processor_available()) {
            return $html;
        }

        $records = $this->get_lcp_observation_records_for_current_request($page_url);
        if (empty($records)) {
            return $html;
        }

        $policy = $this->get_lcp_observation_resource_policy($records);
        if ('universal' !== (string) ($policy['classification'] ?? '') || empty($policy['universal']['markup_eligible'])) {
            return $html;
        }

        $record = isset($policy['universal']['record']) && is_array($policy['universal']['record'])
            ? $policy['universal']['record']
            : array();
        $resource_type = (string) ($record['resource_type'] ?? '');
        $resource_url = (string) ($record['resource_url'] ?? '');
        $selector = (string) ($record['selector'] ?? '');
        $tag = (string) ($record['element_tag'] ?? '');
        if ('' === $resource_url || '' === $selector || '' === $tag) {
            return $html;
        }

        $page_url = $this->normalize_lcp_observation_page_url('' !== (string) $page_url ? $page_url : $this->get_current_request_url());

        try {
            if ('image' === $resource_type && 'img' === $tag) {
                $processor = new WP_HTML_Tag_Processor($html);
                while ($processor->next_tag('IMG')) {
                    if (!$this->observed_lcp_selector_matches_processor($selector, $processor, 'img')) {
                        continue;
                    }

                    $src = $this->absolutize_public_resource_url((string) $processor->get_attribute('src'), $page_url);
                    $src = $this->normalize_public_resource_url($src);
                    $srcset = (string) $processor->get_attribute('srcset');
                    $resource_urls = array($resource_url => true);
                    if ($resource_url !== $src && !$this->observed_lcp_attribute_contains_url($srcset, $resource_urls, $page_url)) {
                        continue;
                    }

                    $processor->set_attribute('fetchpriority', 'high');
                    $processor->set_attribute('loading', 'eager');
                    $processor->set_attribute('data-ultracache-lcp', '1');
                    return $processor->get_updated_html();
                }
                return $html;
            }

            if (in_array($resource_type, array('video', 'poster'), true) && 'video' === $tag) {
                $processor = new WP_HTML_Tag_Processor($html);
                while ($processor->next_tag('VIDEO')) {
                    if (!$this->observed_lcp_video_selector_matches_processor($selector, $processor)) {
                        continue;
                    }

                    $src = $this->normalize_public_resource_url($this->absolutize_public_resource_url((string) $processor->get_attribute('src'), $page_url));
                    $poster = $this->normalize_public_resource_url($this->absolutize_public_resource_url((string) $processor->get_attribute('poster'), $page_url));
                    if ('poster' === $resource_type && $poster !== $resource_url) {
                        continue;
                    }
                    if ('video' === $resource_type && '' !== $src && $src !== $resource_url) {
                        continue;
                    }

                    $processor->set_attribute('fetchpriority', 'high');
                    if ('video' === $resource_type) {
                        $processor->set_attribute('preload', 'auto');
                    }
                    $processor->remove_attribute('loading');
                    $processor->set_attribute('data-ultracache-lcp', '1');
                    return $processor->get_updated_html();
                }
            }

            return $html;
        } catch (Throwable $error) {
            return $html;
        }
    }

    private function get_lcp_observation_viewport_media($viewport)
    {
        if ('mobile' === $viewport) {
            return '(max-width: 767px)';
        }
        if ('tablet' === $viewport) {
            return '(min-width: 768px) and (max-width: 1024px)';
        }
        if ('desktop' === $viewport) {
            return '(min-width: 1025px)';
        }

        return '';
    }

    private function get_lcp_preload_tag_request_credentials_mode($tag)
    {
        $tag = (string) $tag;
        if (!preg_match('/\bcrossorigin(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/i', $tag, $matches)) {
            return 'none';
        }

        $value = '';
        foreach (array(1, 2, 3) as $index) {
            if (isset($matches[$index]) && '' !== (string) $matches[$index]) {
                $value = strtolower(trim((string) $matches[$index]));
                break;
            }
        }

        return 'use-credentials' === $value ? 'use-credentials' : 'anonymous';
    }

    private function html_has_observed_lcp_preload($html, $url, $media, $request_credentials_mode)
    {
        $url = $this->normalize_public_resource_url($url);
        if ('' === $url || false === stripos((string) $html, '<link')) {
            return false;
        }

        $tags = ultracache_scan_raw_html_tags((string) $html, array('link'));
        if (empty($tags)) {
            return false;
        }

        foreach ($tags as $record) {
            if (!empty($record['closing'])) {
                continue;
            }
            $tag = isset($record['raw']) ? (string) $record['raw'] : '';
            if ('' === $tag) {
                continue;
            }
            $rel = strtolower($this->extract_attribute_from_html_tag($tag, 'rel'));
            $as = strtolower($this->extract_attribute_from_html_tag($tag, 'as'));
            $href = $this->normalize_public_resource_url($this->extract_attribute_from_html_tag($tag, 'href'));
            $existing_media = trim($this->extract_attribute_from_html_tag($tag, 'media'));
            if (
                false !== strpos($rel, 'preload')
                && 'image' === $as
                && $href === $url
                && ('' === $existing_media || $existing_media === (string) $media)
                && $this->get_lcp_preload_tag_request_credentials_mode($tag) === $this->normalize_lcp_request_credentials_mode($request_credentials_mode, 'none')
            ) {
                return true;
            }
        }

        return false;
    }

    private function inject_observed_lcp_priority_preloads($html, $require_observed_credentials = false, $page_url = '')
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '</head>')) {
            return $html;
        }

        $page_url = $this->normalize_lcp_observation_page_url('' !== (string) $page_url ? $page_url : $this->get_current_request_url());
        $manual_configuration = $this->get_effective_manual_lcp_configuration($page_url);
        if (!empty($manual_configuration['images'])) {
            return $html;
        }
        $selectors = isset($manual_configuration['selectors']) && is_array($manual_configuration['selectors']) ? $manual_configuration['selectors'] : array();

        $records = $this->get_lcp_observation_records_for_page($page_url, $selectors);
        if (empty($records)) {
            return $html;
        }

        $policy = $this->get_lcp_observation_resource_policy($records, $require_observed_credentials);
        $preload_records = array();
        if ('universal' === (string) ($policy['classification'] ?? '')) {
            $record = isset($policy['universal']['record']) && is_array($policy['universal']['record'])
                ? $policy['universal']['record']
                : array();
            if (!empty($record)) {
                $preload_records[] = array('record' => $record, 'media' => '');
            }
        } else {
            foreach ((array) ($policy['records_by_viewport'] ?? array()) as $viewport => $record) {
                if (!is_array($record)) {
                    continue;
                }
                $media = $this->get_lcp_observation_viewport_media($viewport);
                if ('' !== $media) {
                    $preload_records[] = array('record' => $record, 'media' => $media);
                }
            }
        }

        $tags = array();
        $seen = array();
        foreach ($preload_records as $candidate) {
            $record = isset($candidate['record']) && is_array($candidate['record']) ? $candidate['record'] : array();
            $resource_type = (string) ($record['resource_type'] ?? '');
            $resource_url = $this->normalize_public_resource_url((string) ($record['resource_url'] ?? ''));
            $media = (string) ($candidate['media'] ?? '');
            $request_credentials_mode = $this->normalize_lcp_resource_request_credentials_mode(
                $resource_type,
                $require_observed_credentials
                    ? $this->normalize_lcp_request_credentials_mode($record['request_credentials_mode'] ?? 'unknown')
                    : ($this->is_same_origin_public_resource_url($resource_url) ? 'none' : 'anonymous')
            );
            if (
                !in_array($resource_type, array('image', 'background', 'poster'), true)
                || '' === $resource_url
                || !$this->is_lcp_candidate_image_url($resource_url)
                || !$this->is_lcp_request_credentials_mode_preload_usable($request_credentials_mode)
            ) {
                continue;
            }

            $dedupe_key = $resource_url . '|' . $media . '|' . $request_credentials_mode;
            if (isset($seen[$dedupe_key]) || $this->html_has_observed_lcp_preload($html, $resource_url, $media, $request_credentials_mode)) {
                continue;
            }
            $seen[$dedupe_key] = true;

            $href = esc_url($resource_url);
            if ('' === $href) {
                continue;
            }
            $tag = '<link rel="preload" as="image" href="' . $href . '"';
            $mime = $this->get_lcp_preload_image_type($resource_url);
            if ('' !== $mime) {
                $tag .= ' type="' . esc_attr($mime) . '"';
            }
            $tag .= ' fetchpriority="high" data-ultracache-lcp-preload="1" data-ultracache-lcp-preload-reason="browser-observed"';
            if ('' !== $media) {
                $tag .= ' media="' . esc_attr($media) . '"';
            }
            if ('anonymous' === $request_credentials_mode) {
                $tag .= ' crossorigin="anonymous"';
            } elseif ('use-credentials' === $request_credentials_mode) {
                $tag .= ' crossorigin="use-credentials"';
            }
            $tag .= '>';
            $tags[] = $tag;
        }

        return empty($tags) ? $html : $this->insert_html_before_closing_head($html, implode("\n", $tags));
    }

    public function enqueue_lcp_observer_runtime_helper()
    {
        if (is_admin()) {
            return;
        }

        $settings = $this->get_settings();
        if (!$this->is_lcp_frontend_discovery_active($settings) || !$this->is_lcp_frontend_discovery_audience_allowed($settings)) {
            return;
        }

        $credentials_learning_enabled = $this->is_lcp_request_credentials_learning_enabled($settings);
        $request_url = $this->get_current_request_url();
        $page_url = $this->normalize_lcp_observation_page_url($request_url);
        if ('' === $page_url || !$this->is_lcp_observation_page_eligible_url($page_url)) {
            return;
        }

        $manual_configuration = $this->get_effective_manual_lcp_configuration($page_url);
        $selectors = isset($manual_configuration['selectors']) && is_array($manual_configuration['selectors'])
            ? $manual_configuration['selectors']
            : array();
        $known = $this->get_lcp_observation_records_for_page($page_url, $selectors);
        $selector_data = array();
        $all_locked = true;

        $manual_viewport_locked = array('mobile' => false, 'tablet' => false, 'desktop' => false);
        if (!empty($selectors)) {
            foreach ($known as $viewport_records) {
                if (!is_array($viewport_records)) {
                    continue;
                }
                foreach ($viewport_records as $viewport => $record) {
                    if (
                        isset($manual_viewport_locked[$viewport])
                        && is_array($record)
                        && 'locked' === sanitize_key((string) ($record['learning_state'] ?? ''))
                    ) {
                        $manual_viewport_locked[$viewport] = true;
                    }
                }
            }
        }

        foreach ($selectors as $selector) {
            $selector = $this->normalize_manual_lcp_hero_selector($selector);
            $hash = $this->get_lcp_observation_selector_hash($selector);
            if ('' === $selector || '' === $hash) {
                continue;
            }
            $locked = array();
            foreach (array('mobile', 'tablet', 'desktop') as $viewport) {
                // One LCP winner is authoritative per page and viewport. Once
                // any configured selector is locked, no other selector for the
                // same viewport should keep the observer running.
                $locked[$viewport] = !empty($manual_viewport_locked[$viewport]);
                if (!$locked[$viewport]) {
                    $all_locked = false;
                }
            }
            $selector_data[] = array(
                'selector' => $selector,
                'hash'     => $hash,
                'token'    => $this->create_lcp_observation_token($page_url, $hash),
                'locked'   => $locked,
            );
        }

        $automatic_data = array();
        if (empty($selector_data)) {
            $automatic_hash = $this->get_automatic_lcp_observation_selector_hash();
            $locked = array();
            $all_locked = true;
            foreach (array('mobile', 'tablet', 'desktop') as $viewport) {
                $record = isset($known[$automatic_hash][$viewport]) && is_array($known[$automatic_hash][$viewport]) ? $known[$automatic_hash][$viewport] : array();
                // A locked viewport is immutable until the administrator
                // explicitly starts a new cycle with Forget mapping or Relearn.
                $locked[$viewport] = 'locked' === sanitize_key((string) ($record['learning_state'] ?? ''));
                if (!$locked[$viewport]) {
                    $all_locked = false;
                }
            }
            $automatic_data = array(
                'hash'   => $automatic_hash,
                'token'  => $this->create_lcp_observation_token($page_url, $automatic_hash),
                'locked' => $locked,
            );
        }

        if ($all_locked) {
            return;
        }

        $observer_config = array(
            'ajaxUrl'         => admin_url('admin-ajax.php'),
            'action'          => 'ultracache_lcp_observation',
            'pageUrl'         => $page_url,
            'mode'            => empty($selector_data) ? 'automatic' : 'manual',
            'expiresAt'                 => absint($settings['lcp_frontend_discovery_expires_at'] ?? 0),
            'observeRequestCredentials' => $credentials_learning_enabled,
            'manualSelectors'           => $selector_data,
            'automatic'       => $automatic_data,
        );

        /*
         * 3.11.24: keep only the image request-credentials hook parser-early.
         * The full LCP observer uses buffered PerformanceObserver entries and can
         * therefore execute with native defer without losing pre-defer LCP data.
         */
        if ($credentials_learning_enabled) {
            $bootstrap_handle = 'ultracache-lcp-request-credentials-bootstrap';
            if (!$this->ultracache_enqueue_frontend_js_helper($bootstrap_handle, 'lcp-request-credentials-bootstrap.js', array(), false)) {
                return;
            }
            $this->ultracache_add_frontend_js_helper_data($bootstrap_handle, 'ultracacheLcpObserverConfig', $observer_config);
        }

        $handle = 'ultracache-lcp-observer';
        if (!$this->ultracache_enqueue_frontend_js_helper($handle, 'lcp-observer.js', array(), false)) {
            return;
        }
        $this->ultracache_add_frontend_js_helper_script_data($handle, 'strategy', 'defer');

        if (!$credentials_learning_enabled) {
            $this->ultracache_add_frontend_js_helper_data($handle, 'ultracacheLcpObserverConfig', $observer_config);
        }
    }

    public function handle_lcp_observation_ajax()
    {
        // The discovery token is public page-scoped telemetry, not user
        // authentication. Fixed rows and 2-of-3 locking bound its state.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public page-scoped LCP telemetry uses a bounded signed discovery token instead of a logged-in user nonce.
        $request = isset($_POST) && is_array($_POST) ? wp_unslash($_POST) : array();
        $settings = $this->get_settings();
        if (!$this->is_lcp_frontend_discovery_active($settings)) {
            wp_send_json_error(array('message' => __('LCP frontend discovery is disabled or expired.', 'ultracache')), 403);
        }
        if (!$this->is_lcp_frontend_discovery_audience_allowed($settings)) {
            wp_send_json_error(array('message' => __('LCP frontend discovery is limited to administrators.', 'ultracache')), 403);
        }
        $credentials_learning_enabled = $this->is_lcp_request_credentials_learning_enabled($settings);

        $raw_page_url = isset($request['pageUrl']) ? (string) $request['pageUrl'] : '';
        $page_url = $this->normalize_lcp_observation_page_url($raw_page_url);
        $selector_hash = isset($request['selectorHash']) ? strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $request['selectorHash'])) : '';
        $token = isset($request['token']) ? sanitize_text_field($request['token']) : '';
        $mode = isset($request['mode']) ? sanitize_key($request['mode']) : '';
        $viewport = isset($request['viewport']) ? sanitize_key($request['viewport']) : '';
        $resource_type = isset($request['resourceType']) ? sanitize_key($request['resourceType']) : '';
        $resource_url = isset($request['resourceUrl']) ? esc_url_raw($request['resourceUrl']) : '';
        $request_credentials_mode = isset($request['requestCredentialsMode'])
            ? $this->normalize_lcp_request_credentials_mode($request['requestCredentialsMode'])
            : 'unknown';
        $tag = isset($request['tag']) ? sanitize_key($request['tag']) : '';
        $element_selector = isset($request['elementSelector']) ? sanitize_text_field($request['elementSelector']) : '';

        $source_url = ultracache_server_value('HTTP_ORIGIN');
        if ('' === $source_url) {
            $source_url = ultracache_server_value('HTTP_REFERER');
        }
        $source_host = strtolower((string) wp_parse_url($source_url, PHP_URL_HOST));
        $valid_source = '' !== $source_host && (
            function_exists('ultracache_is_public_site_url')
                ? ultracache_is_public_site_url($source_url)
                : $source_host === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))
        );
        if (!$valid_source) {
            wp_send_json_error(array('message' => __('Invalid LCP observation origin.', 'ultracache')), 403);
        }

        if ('' === $page_url || 64 !== strlen($selector_hash) || !$this->validate_lcp_observation_token($token, $page_url, $selector_hash)) {
            wp_send_json_error(array('message' => __('Invalid LCP observation token.', 'ultracache')), 403);
        }
        if (!$this->is_lcp_observation_page_eligible_url($page_url)) {
            wp_send_json_error(array('message' => __('LCP frontend discovery requires an eligible public frontend URL.', 'ultracache')), 400);
        }
        if (!in_array($viewport, array('mobile', 'tablet', 'desktop'), true) || !in_array($resource_type, array('text', 'image', 'background', 'poster', 'video', 'unknown'), true)) {
            wp_send_json_error(array('message' => __('Invalid LCP observation payload.', 'ultracache')), 400);
        }

        $sample_id = isset($request['sampleId']) && preg_match('/^[a-f0-9]{32}$/', (string) $request['sampleId']) ? (string) $request['sampleId'] : '';
        $page_hash = $this->get_lcp_observation_page_hash($page_url);
        $result = $this->mutate_lcp_observation_page($page_hash, function () use ($page_url, $selector_hash, $viewport, $mode, $resource_type, $resource_url, $request_credentials_mode, $tag, $element_selector, $credentials_learning_enabled, $sample_id) {
            return $this->store_lcp_observation_candidate($page_url, $selector_hash, $viewport, $mode, $resource_type, $resource_url, $request_credentials_mode, $tag, $element_selector, $credentials_learning_enabled, $sample_id);
        });
        if (is_wp_error($result)) { wp_send_json_error(array('message' => $result->get_error_message()), (int) ($result->get_error_data()['status'] ?? 500)); }

        $purged = false;
        $refresh_queued = false;
        if (!empty($result['shouldRefresh'])) {
            // Learning changes delivery priority, not page content. Keep the
            // ready page available until the queued force-origin refresh
            // publishes its replacement and invalidates the proxy afterwards.
            if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'enqueue_lcp_refresh_url')) {
                $refresh_queued = (bool) Ultra_Cache_WP::enqueue_lcp_refresh_url($page_url);
            }
        }

        unset($result['shouldRefresh']);
        $result['purged'] = $purged;
        $result['refreshQueued'] = $refresh_queued;
        $this->maybe_cleanup_lcp_observations_table();
        wp_send_json_success($result);
    }


    private function store_lcp_observation_candidate($page_url, $selector_hash, $viewport, $mode, $resource_type, $resource_url, $request_credentials_mode, $tag, $element_selector, $credentials_learning_enabled, $sample_id)
    {
        $manual_configuration = $this->get_effective_manual_lcp_configuration($page_url);
        $selectors = isset($manual_configuration['selectors']) && is_array($manual_configuration['selectors'])
            ? $manual_configuration['selectors']
            : array();
        $matched_selector = '';
        $observation_source = 'automatic';
        $row_selector_hash = $this->get_automatic_lcp_observation_selector_hash();
        if (!empty($selectors)) {
            if ('manual' !== $mode) {
                return new WP_Error('ultracache_lcp_observation', __('Manual LCP selectors take precedence over automatic discovery.', 'ultracache'), array('status' => 409));
            }
            foreach ($selectors as $selector) {
                if ($this->get_lcp_observation_selector_hash($selector) === $selector_hash) {
                    $matched_selector = $this->normalize_manual_lcp_hero_selector($selector);
                    break;
                }
            }
            if ('' === $matched_selector) {
                return new WP_Error('ultracache_lcp_observation', __('Unknown manual LCP selector.', 'ultracache'), array('status' => 400));
            }
            $observation_source = 'manual';
            $row_selector_hash = $selector_hash;
        } elseif ('automatic' !== $mode || !hash_equals($row_selector_hash, $selector_hash)) {
            return new WP_Error('ultracache_lcp_observation', __('Invalid automatic LCP discovery scope.', 'ultracache'), array('status' => 400));
        }

        if (in_array($resource_type, array('image', 'background', 'poster', 'video'), true)) {
            $resource_url = $this->absolutize_public_resource_url($resource_url, $page_url);
            $resource_host = wp_parse_url($resource_url, PHP_URL_HOST);
            $resource_host = function_exists('ultracache_normalize_host')
                ? ultracache_normalize_host($resource_host)
                : strtolower(rtrim(trim((string) $resource_host), '.'));
            $allowed_hosts = $this->get_lcp_observation_allowed_resource_hosts($page_url);
            $valid_resource = 'video' === $resource_type
                ? $this->is_lcp_candidate_video_url($resource_url)
                : $this->is_lcp_candidate_image_url($resource_url);
            if ('' === $resource_url || !$valid_resource || '' === $resource_host || !in_array($resource_host, $allowed_hosts, true)) {
                return new WP_Error('ultracache_lcp_observation', __('Invalid LCP resource URL.', 'ultracache'), array('status' => 400));
            }
        } else {
            $resource_url = '';
        }

        if (
            !$credentials_learning_enabled
            || !in_array($resource_type, array('image', 'background', 'poster'), true)
        ) {
            $request_credentials_mode = 'unknown';
        } elseif ('unknown' === $request_credentials_mode) {
            $request_credentials_mode = 'unavailable';
        }

        if ('automatic' === $observation_source) {
            if ('' === $element_selector) {
                $element_selector = '' !== $tag ? $tag : 'unknown';
            }
            $matched_selector = $element_selector;
        }

        global $wpdb;
        $existing = $this->get_lcp_observation_row($page_url, $row_selector_hash, $viewport);
        if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_lcp_read', __('LCP mapping could not be read.', 'ultracache'), array('status' => 500)); }
        if ('' !== $sample_id) {
            foreach ($this->decode_lcp_candidate_window($existing['candidate_window'] ?? '') as $sample) {
                if ($sample_id === ($sample['sample_id'] ?? '')) {
                    return array('stored' => false, 'changed' => false, 'status' => (string) ($existing['learning_state'] ?? 'learning'), 'duplicate' => true, 'shouldRefresh' => false);
                }
            }
        }
        $existing_is_locked = 'confirmed' === sanitize_key((string) ($existing['status'] ?? ''))
            && 'locked' === sanitize_key((string) ($existing['learning_state'] ?? ''));
        if ($existing_is_locked) {
            // Never enrich or otherwise mutate a locked mapping from public
            // telemetry. Forget mapping or Relearn is the only unlock path.
            $page_url_hash = $this->get_lcp_observation_page_hash($page_url);
            if (64 === strlen($page_url_hash) && self::ensure_lcp_observations_table()) {
                $this->ultracache_reset_lcp_page_probe_evidence(
                    self::get_lcp_observations_table_name(),
                    $page_url_hash,
                    $page_url,
                    time()
                );
            }
            return array(
                'stored'            => false,
                'changed'           => false,
                'status'            => 'locked',
                'observationCount'  => absint($existing['observation_count'] ?? 0),
                'confirmationCount' => absint($existing['confirmation_count'] ?? 2),
                'purged'            => false,
                'refreshQueued'     => false,
                'shouldRefresh'     => false,
            );
        }
        if ('confirmed' !== sanitize_key((string) ($existing['status'] ?? ''))) {
            $existing = array();
        }

        $candidate = $this->normalize_lcp_learning_candidate(array(
            'resource_type' => $resource_type,
            'resource_url'             => $resource_url,
            'request_credentials_mode' => $request_credentials_mode,
            'element_tag'              => $tag,
            'selector'      => $matched_selector,
            'observed_at'   => time(),
            'sample_id'     => $sample_id,
        ));
        $evaluation = $this->evaluate_lcp_candidate_window($existing, $candidate);
        $active = isset($evaluation['active']) && is_array($evaluation['active']) ? $evaluation['active'] : $candidate;
        $previous_active = $this->get_lcp_candidate_from_row($existing);
        $active_changed = empty($previous_active) || !hash_equals(
            (string) ($previous_active['fingerprint'] ?? ''),
            (string) ($active['fingerprint'] ?? '')
        );
        $was_locked = 'locked' === sanitize_key((string) ($existing['learning_state'] ?? ''));
        $is_locked = 'locked' === sanitize_key((string) ($evaluation['learning_state'] ?? 'learning'));
        $lock_transition = !$was_locked && $is_locked;
        $now = time();
        $should_refresh = $active_changed || $lock_transition;
        $last_refresh_at = absint($existing['last_refresh_at'] ?? 0);

        $stored = $this->upsert_lcp_observation_row(array(
            'page_url'           => $page_url,
            'selector_hash'      => $row_selector_hash,
            'selector'           => (string) ($active['selector'] ?? $matched_selector),
            'viewport'           => $viewport,
            'resource_type'      => (string) ($active['resource_type'] ?? $resource_type),
            'resource_url'             => (string) ($active['resource_url'] ?? $resource_url),
            'request_credentials_mode' => (string) ($active['request_credentials_mode'] ?? $request_credentials_mode),
            'element_tag'              => (string) ($active['element_tag'] ?? $tag),
            'observation_source' => $observation_source,
            'observation_count'  => max(1, absint($existing['observation_count'] ?? 0) + 1),
            'status'             => 'confirmed',
            'learning_state'     => $is_locked ? 'locked' : 'learning',
            'confirmation_count' => max(1, absint($evaluation['confirmation_count'] ?? 1)),
            'candidate_window'   => wp_json_encode($evaluation['window'] ?? array()),
            'locked_at'          => $is_locked ? max(1, absint($evaluation['locked_at'] ?? $now)) : 0,
            'last_refresh_at'    => $should_refresh ? $now : $last_refresh_at,
            'observed_at'        => $now,
        ));
        if (!$stored) {
            return new WP_Error('ultracache_lcp_observation', __('Unable to store the LCP discovery result.', 'ultracache'), array('status' => 500));
        }

        return array(
            'stored'            => true,
            'changed'           => $active_changed,
            'status'            => $is_locked ? 'locked' : 'learning',
            'observationCount'  => max(1, absint($existing['observation_count'] ?? 0) + 1),
            'confirmationCount' => max(1, absint($evaluation['confirmation_count'] ?? 1)),
            'observationSource' => $observation_source,
            'shouldRefresh' => $should_refresh,
        );
    }

}
