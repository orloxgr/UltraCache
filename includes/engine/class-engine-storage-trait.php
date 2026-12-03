<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Storage_Trait
{
    private $last_cache_write_error = array();
    private $last_atomic_write_error = array();
    private $page_cache_publication_retired = false;

    public function is_cache_publication_retired()
    {
        return $this->page_cache_publication_retired;
    }

    private function reset_cache_write_error()
    {
        $this->last_cache_write_error = array();
    }

    private function set_cache_write_error($code, $message, array $context = array())
    {
        $this->last_cache_write_error = array_merge(
            array(
                'code'    => sanitize_key((string) $code),
                'message' => sanitize_text_field((string) $message),
            ),
            $context
        );
        // Expected query bypass and an already-recorded purge retirement are
        // outcomes, not another storage failure on each cancelled URL.
        if (!in_array($code, array('started', 'ok', 'query_variant_limit_reached'), true)
            && !($this->page_cache_publication_retired && 'cache_purge_in_progress' === $code && empty($context['severity']))) {
            try { Ultra_Cache_Error_History::record('html_cache', $code, $message, $context); }
            catch (Throwable $error) { error_log('UltraCache Error History failed for html_cache/' . $code . ': ' . $error->getMessage()); }
        }
    }

    private function get_last_cache_write_error()
    {
        return is_array($this->last_cache_write_error) ? $this->last_cache_write_error : array();
    }

    private function get_last_cache_write_error_message()
    {
        $error = $this->get_last_cache_write_error();
        if (empty($error['message'])) {
            return '';
        }

        $message = (string) $error['message'];
        if (!empty($error['code'])) {
            $message .= ' [' . (string) $error['code'] . ']';
        }

        if (!empty($error['missing']) && is_array($error['missing'])) {
            $message .= ' Missing: ' . implode(', ', array_slice(array_map('strval', $error['missing']), 0, 5));
        }

        if (!empty($error['file'])) {
            $message .= ' File: ' . basename((string) $error['file']);
        }

        return $message;
    }

    private function reset_atomic_write_error()
    {
        $this->last_atomic_write_error = array();
    }

    private function set_atomic_write_error($code, $message, array $context = array())
    {
        $this->last_atomic_write_error = array_merge(
            array(
                'code'    => sanitize_key((string) $code),
                'message' => sanitize_text_field((string) $message),
            ),
            $context
        );
    }

    private function get_last_atomic_write_error()
    {
        return is_array($this->last_atomic_write_error) ? $this->last_atomic_write_error : array();
    }

    private function is_warm_raw_source_loopback_request()
    {
        $source_contract = strtolower(trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_WARM_SOURCE')));
        if ('raw-v1' !== $source_contract) {
            return false;
        }

        return function_exists('ultracache_is_authenticated_internal_request')
            && ultracache_is_authenticated_internal_request('warm');
    }

    private function is_force_refresh_loopback_request()
    {
        $force_refresh = sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_FORCE_REFRESH'));
        if ('1' !== $force_refresh && 'true' !== strtolower((string) $force_refresh)) {
            return false;
        }

        $internal = sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_INTERNAL_REQUEST'));
        $warm = sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_WARM'));
        $profile = sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_STORE_PROFILE'));
        if ('1' !== $internal || ('1' !== $warm && '1' !== $profile)) {
            return false;
        }

        $token = ultracache_runtime_control_request_token();
        return '' !== $token
            && function_exists('ultracache_validate_runtime_control_token')
            && ultracache_validate_runtime_control_token($token);
    }

    public function is_cookie_scan_source_request()
    {
        return 1 === preg_match('/\A[a-f0-9]{32}\z/', (string) ultracache_server_value('HTTP_X_ULTRACACHE_COOKIE_SCAN'))
            && $this->is_warm_raw_source_loopback_request();
    }

    /** Emit origin evidence only after the existing internal-request checks. */
    public function send_authenticated_origin_headers()
    {
        if ($this->is_warm_raw_source_loopback_request()) {
            if (!headers_sent()) {
                header('X-UltraCache-Warm-Source-Origin: wp-engine');
                $cookie_scan = (string) ultracache_server_value('HTTP_X_ULTRACACHE_COOKIE_SCAN');
                if (preg_match('/\A[a-f0-9]{32}\z/', $cookie_scan)) {
                    // Echo only inside the authenticated source owner. A prior
                    // cached response cannot prove this fresh Cookie Scan render.
                    header('X-UltraCache-Cookie-Scan-Render: ' . $cookie_scan);
                    header('X-UltraCache-Cookie-Scan-Context: ' . (is_user_logged_in() ? 'logged-in' : 'anonymous'));
                }
                if ($this->is_force_refresh_loopback_request()) {
                    header('X-Ultra-Cache-Force-Refresh: wp-engine');
                }
            }
            return true;
        }

        if ($this->is_force_refresh_loopback_request()) {
            if (!headers_sent()) {
                header('X-Ultra-Cache-Force-Refresh: wp-engine');
            }
            return true;
        }

        return false;
    }

    /** Recover a Varnish parent miss from local public HTML before private rendering. */
    private function maybe_serve_varnish_woocommerce_esi_cached_parent()
    {
        $settings = $this->get_settings();
        if (empty($settings['varnish_cli_enabled'])
            || '1' !== trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_ESI_CANDIDATE'))) { return false; }
        foreach (ultracache_page_cache_request_cookie_names((array) $_COOKIE, ultracache_server_value('HTTP_COOKIE')) as $name) {
            if ($this->is_litespeed_woocommerce_esi_session_cookie_name($name)) {
                return $this->maybe_serve_cached_file_during_wp_boot('varnish-woo-esi-hit', true);
            }
        }
        return false;
    }

    /** Build-only mode reuses fresh work without serving its HTML response. */
    private function has_fresh_prepared_html_for_current_request()
    {
        $file = $this->get_cache_path($this->get_current_request_url());
        $snapshot = ultracache_page_cache_open_snapshot($file);
        if (!$snapshot || empty($snapshot['mtime'])) { return false; }
        $ttl = max(60, (int) ($this->get_settings()['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS);
        return time() - (int) $snapshot['mtime'] <= $ttl;
    }

    private function maybe_serve_cached_file_during_wp_boot($reason = 'early-hit', $require_varnish_woo_parent = false)
    {
        if (empty($this->get_settings()['enabled'])) { return false; }
        if (Ultra_Cache_Varnish_Public_Selection::awaits_route() || Ultra_Cache_Public_Variants::awaits_route()) { return false; }
        if ($this->send_authenticated_origin_headers()) { return false; }

        if ($this->is_profile_bypass_request()) {
            if (!headers_sent()) {
                header('X-Ultra-Cache-Profile-Bypass: wp-engine');
            }
            return false;
        }

        /*
         * A WooCommerce session routed into the native LiteSpeed ESI vary bucket
         * must never reuse UltraCache's anonymous early-hit object. The request
         * needs to continue through the normal render/store pipeline so the
         * shared Woo ESI bucket is first-filled with a verified ESI parent and
         * the private mini-cart is rendered for the current Woo session.
         *
         * This flag is set only by the LiteSpeed Woo ESI provisional contract;
         * Varnish and ordinary anonymous/page-cache early hits are unchanged.
         */
        if (!empty($this->litespeed_woocommerce_esi_provisional_request)) {
            $this->profile_request_checkpoint('early_hit_skipped_litespeed_woo_esi_provisional');
            return false;
        }

        $this->profile_request_checkpoint('early_hit_before_current_url');
        $url = $this->get_current_request_url();
        $this->profile_request_checkpoint('early_hit_after_current_url', array('url_length' => strlen((string) $url)));
        if ('' === $url) {
            return false;
        }

        $this->profile_request_checkpoint('early_hit_before_cache_path');
        $file_path = $this->get_cache_path($url);
        $this->profile_request_checkpoint('early_hit_after_cache_path', array('file_path_empty' => '' === (string) $file_path ? 'yes' : 'no'));
        $this->profile_request_checkpoint('early_hit_before_file_stat');
        if ('' === $file_path || !is_readable($file_path) || filesize($file_path) <= 0) {
            $this->profile_request_checkpoint('early_hit_no_file_return');
            return false;
        }
        $this->profile_request_checkpoint('early_hit_after_file_stat');

        return $this->maybe_serve_cache_file_path($file_path, 'HIT', $reason, $require_varnish_woo_parent);
    }

    private function get_accept_encoding_quality($header_value, $encoding)
    {
        $header_value = strtolower((string) $header_value);
        $encoding = strtolower(trim((string) $encoding));
        if ('' === $header_value || '' === $encoding) {
            return 0.0;
        }

        $wildcard_quality = null;
        foreach (explode(',', $header_value) as $item) {
            $parts = array_map('trim', explode(';', (string) $item));
            $token = strtolower((string) array_shift($parts));
            if ('' === $token) {
                continue;
            }

            $quality = 1.0;
            foreach ($parts as $parameter) {
                if (1 === preg_match('/\Aq\s*=\s*(0(?:\.\d+)?|1(?:\.0+)?)\z/i', (string) $parameter, $matches)) {
                    $quality = max(0.0, min(1.0, (float) $matches[1]));
                    break;
                }
            }

            if ($token === $encoding) {
                return $quality;
            }

            if ('*' === $token) {
                $wildcard_quality = $quality;
            }
        }

        return null === $wildcard_quality ? 0.0 : (float) $wildcard_quality;
    }

    private function select_cached_html_encoding_variant($file_path, $cache_root, $esi_parent = false, $litespeed_esi_parent = false, $publication = null, array $snapshot = array())
    {
        $selection = array(
            'file'     => (string) $file_path,
            'encoding' => 'identity',
            'header'   => '',
        );

        $accept_encoding = (string) ultracache_server_value('HTTP_ACCEPT_ENCODING');
        $brotli_quality = $this->get_accept_encoding_quality($accept_encoding, 'br');
        $gzip_quality = $this->get_accept_encoding_quality($accept_encoding, 'gzip');
        $candidates = array();

        if (!$esi_parent && !$litespeed_esi_parent && $brotli_quality > 0.0) {
            $candidates[] = array(
                'file'     => ultracache_page_cache_encoded_path($file_path, $publication, 'br'),
                'encoding' => 'brotli',
                'header'   => 'br',
                'quality'  => $brotli_quality,
                'priority' => 2,
            );
        }

        if (!$litespeed_esi_parent && $gzip_quality > 0.0) {
            $candidates[] = array(
                'file'     => ultracache_page_cache_encoded_path($file_path, $publication, 'gz'),
                'encoding' => 'gzip',
                'header'   => 'gzip',
                'quality'  => $gzip_quality,
                'priority' => 1,
            );
        }

        usort(
            $candidates,
            static function ($left, $right) {
                if ((float) $left['quality'] === (float) $right['quality']) {
                    return (int) $right['priority'] <=> (int) $left['priority'];
                }

                return (float) $right['quality'] <=> (float) $left['quality'];
            }
        );

        foreach ($candidates as $candidate) {
            $candidate_file = ultracache_normalize_filesystem_path_for_guard((string) $candidate['file']);
            $valid_name = 1 === preg_match(
                '/\Aindex-[a-f0-9]{32}\.html\.[a-f0-9]{64}(?:\.gz|\.br)\z/',
                basename($candidate_file)
            );
            if (
                !$valid_name
                || !ultracache_path_is_within_root($candidate_file, $cache_root)
            ) {
                continue;
            }
            if (!is_file($candidate_file) || !is_readable($candidate_file) || @filesize($candidate_file) < 1) {
                if (!empty($snapshot)) {
                    $this->restore_cached_html_encoding($candidate_file, $candidate['encoding'], $snapshot);
                }
                clearstatcache(true, $candidate_file);
                if (!is_file($candidate_file) || !is_readable($candidate_file) || @filesize($candidate_file) < 1) { continue; }
            }

            return array(
                'file'     => $candidate_file,
                'encoding' => (string) $candidate['encoding'],
                'header'   => (string) $candidate['header'],
            );
        }

        return $selection;
    }

    /** Repair this referenced representation without republishing or aging its HTML. */
    private function restore_cached_html_encoding($path, $encoding, array $snapshot)
    {
        $codec = 'brotli' === $encoding ? 'br' : 'gz';
        try {
            $body = ultracache_page_cache_read_snapshot($snapshot);
            if ('br' === $codec && function_exists('brotli_compress')) {
                $bytes = brotli_compress($body, 5, BROTLI_TEXT);
            } elseif ('gz' === $codec && function_exists('gzencode')) {
                $bytes = gzencode($body, 9);
            } else {
                throw new RuntimeException('The selected ' . $encoding . ' encoder is unavailable.');
            }
            if (is_string($bytes) && '' !== $bytes && $this->write_cache_variant_atomically($path, $bytes)) { return true; }
            $detail = is_string($bytes) ? wp_json_encode($this->get_last_atomic_write_error()) : 'The selected encoder did not return a representation.';
        } catch (Throwable $error) {
            $detail = $error->getMessage();
        }
        $this->record_page_cache_publication_failure($path, 'encoding-repair-' . $codec, $this->get_current_request_url(), $detail);
        return false;
    }

    private function maybe_serve_cache_file_path($file_path, $status = 'HIT', $reason = '', $require_varnish_woo_parent = false)
    {
        if (empty($this->get_settings()['enabled'])) { return false; }
        // Browser cache directives do not replace the signed source/refresh contract.
        // A signed revalidation is the rebuild, including when the existing
        // generation is still within its permitted stale age. Never satisfy it
        // from the very object it was dispatched to replace.
        if ($this->is_internal_revalidate_request()) { return false; }
        $file_path = (string) $file_path;
        $cache_root = defined('ULTRACACHE_CACHE_DIR') ? ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR) : '';
        $resolved_file = '' !== $file_path ? ultracache_normalize_filesystem_path_for_guard($file_path) : '';
        $valid_name = '' !== $resolved_file
            && 1 === preg_match('/\Aindex-[a-f0-9]{32}\.html\z/', basename($resolved_file));

        if (
            '' === $cache_root
            || '' === $resolved_file
            || !$valid_name
            || !ultracache_path_is_within_root($resolved_file, $cache_root)
            || !is_readable($resolved_file)
        ) {
            return false;
        }

        $base_file_path = $resolved_file;
        $snapshot = ultracache_page_cache_open_snapshot($base_file_path);
        if (!$snapshot) { return false; }
        $publication = $snapshot['metadata'];
        // A return from the native early gate must not become an unchecked
        // WordPress/wait-path HIT of the same session-dependent publication.
        if (array_key_exists('php_session_public',$publication)) { return false; }
        // The early drop-in can deliberately return for an expired generation.
        // Every later WordPress/wait-path read must honor the same selected age.
        $settings = $this->get_settings();
        $fresh_seconds = max(60, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS);
        $max_stale_seconds = max($fresh_seconds, (int) ($settings['cache_max_stale_minutes'] ?? 2880) * MINUTE_IN_SECONDS);
        $freshness_mtime = $snapshot['mtime'];
        $age = $freshness_mtime ? max(0, time() - (int) $freshness_mtime) : 0;
        $serve_until = !empty($settings['stale_while_revalidate_enabled']) ? $max_stale_seconds : $fresh_seconds;
        if ($age > $serve_until) {
            return false;
        }
        $esi_metadata = $this->normalize_page_cache_esi_metadata($publication['esi']);
        // A retained ESI publication is not an inline fallback. Let WordPress
        // render its native widget when proxy delivery has been disabled.
        if ($esi_metadata && empty($settings['varnish_cli_enabled'])) { return false; }
        if ($require_varnish_woo_parent && (
            !ultracache_page_cache_is_varnish_woo_esi_cached_parent(!empty($settings['varnish_cli_enabled']), $esi_metadata,
                ultracache_server_value('HTTP_X_ULTRACACHE_ESI_CANDIDATE'), ultracache_server_value('HTTP_SURROGATE_CAPABILITY'))
            || $this->evaluate_request_cache_bypass('', true)
        )) { return false; }
        $litespeed_esi_metadata = (
            function_exists('ultracache_litespeed_esi_is_enabled')
            && ultracache_litespeed_esi_is_enabled()
        ) ? $this->get_page_cache_litespeed_esi_metadata($base_file_path, $snapshot) : array();
        $is_litespeed_esi_parent = !empty($litespeed_esi_metadata);
        if ($is_litespeed_esi_parent) {
            $this->litespeed_esi_parent_response_enabled = true;
        }
        $variant = $this->select_cached_html_encoding_variant(
            $base_file_path,
            $cache_root,
            !empty($esi_metadata),
            $is_litespeed_esi_parent,
            $publication,
            $snapshot
        );
        $serve_file_path = (string) $variant['file'];
        $encoding_bucket = (string) $variant['encoding'];
        $content_encoding = (string) $variant['header'];
        $status = $age > $fresh_seconds ? 'STALE' : strtoupper((string) $status);
        $is_esi_parent = !empty($esi_metadata);
        $is_dynamic_esi_parent = $is_esi_parent || $is_litespeed_esi_parent;
        // Select response bytes once. A concurrent atomic publication may replace
        // the pathname, but it must not change this response after its ETag is chosen.
        $this->profile_request_checkpoint('early_hit_before_file_read', array(
            'file' => basename($serve_file_path), 'encoding' => $encoding_bucket,
        ));
        $html = 'identity' === $encoding_bucket ? ultracache_page_cache_read_snapshot($snapshot) : $this->read_page_cache_data_file($serve_file_path);
        if ((!is_string($html) || '' === $html) && 'identity' !== $encoding_bucket) {
            // An captured old publication survives replacement/purge; its
            // collected optional encoding never makes its HTML unreadable.
            $html = ultracache_page_cache_read_snapshot($snapshot);
            $serve_file_path = $base_file_path; $encoding_bucket = 'identity'; $content_encoding = '';
        }
        $this->profile_request_checkpoint('early_hit_after_file_read', array(
            'html_bytes' => is_string($html) ? strlen($html) : 0, 'encoding' => $encoding_bucket,
        ));
        if (!is_string($html) || '' === $html) {
            return false;
        }
        $validator_metadata = $is_dynamic_esi_parent
            ? array()
            : $this->get_cached_html_validator_metadata($serve_file_path, $encoding_bucket, $html, $snapshot);
        $not_modified = !$is_dynamic_esi_parent
            && !headers_sent()
            && 'STALE' !== $status
            && !empty($validator_metadata)
            && $this->cached_html_request_is_not_modified($validator_metadata);

        $visit_url = $this->get_current_request_url();
        if ($age <= $fresh_seconds && !$is_dynamic_esi_parent && $this->should_write_apache_static_html_alias($visit_url, $settings)) {
            $alias_path = $this->get_apache_static_html_alias_path_for_cache_file($base_file_path);
            if ('' !== $alias_path && (!empty($_SERVER['REDIRECT_UC_STATIC_REBUILD']) || !is_file(dirname($alias_path) . '/.htaccess'))) {
                // Upgrade existing aliases from this same cached generation.
                // A cache HIT must not renew its original creation time.
                $this->rebuild_apache_static_html_alias_from_cache_file($base_file_path, $visit_url, $settings);
            }
        }
        $revalidation_state = 'STALE' === $status
            ? $this->queue_cached_html_revalidation($visit_url) : '';
        if (!headers_sent()) {
            if (!$not_modified) {
                header('Content-Type: text/html; charset=UTF-8');
            }
            $this->send_html_variant_headers( !empty($publication['cookie_vary_owned']));
            if ($require_varnish_woo_parent) {
                $this->remember_cache_eligibility_decision($this->build_cache_eligibility_decision(true, 'cacheable', 'request'));
            }
            // These bytes are the validated public snapshot, including generic
            // private widgets/nonces. Woo session admission was checked above;
            // this provenance flag does not waive application state checks.
            $this->send_shared_html_cache_headers('STALE' !== $status, '', $esi_metadata, is_array($publication) ? $publication['tags'] : null, true);
            $this->send_cached_html_validator_headers($validator_metadata);
            ultracache_page_cache_send_response_headers($publication['response_headers'] ?? null, $not_modified);
            ultracache_page_cache_send_processing_header($publication);
            if ('HIT' === $status && class_exists('Ultra_Cache_Part_Delivery_Preview', false)) {
                Ultra_Cache_Part_Delivery_Preview::hit_header((array) ($publication['public_cookies'] ?? array()));
            }
            if ($is_esi_parent && $this->should_send_source_debug_header()) {
                header('X-UltraCache-ESI-Validators: disabled');
            }
            if ($is_litespeed_esi_parent && $this->should_send_source_debug_header()) {
                header('X-UltraCache-LiteSpeed-ESI-Validators: disabled');
            }
            if (!$not_modified && '' !== $content_encoding) {
                header('Content-Encoding: ' . $content_encoding);
                header('X-UltraCache-Encoding: ' . $encoding_bucket);
            } elseif ($this->should_send_source_debug_header()) {
                header('X-UltraCache-Encoding: ' . $encoding_bucket);
            }
            header('X-Ultra-Cache: ' . $status);
            if ('' !== $revalidation_state) { header('X-Ultra-Cache-Revalidate: ' . $revalidation_state); }
            $eligibility = method_exists($this, 'get_last_cache_eligibility_decision')
                ? $this->get_last_cache_eligibility_decision()
                : array();
            $eligibility_state = strtoupper((string) ($eligibility['state'] ?? ''));
            if (in_array($eligibility_state, array('CACHEABLE', 'BYPASS', 'PRIVATE'), true)) {
                header('X-Ultra-Cache-Eligibility: ' . $eligibility_state);
            }
            if ($this->should_send_source_debug_header()) {
                header('X-Ultra-Cache-Source: wp-engine');
            }
            header('X-Ultra-Cache-Age: ' . (string) $age);
            if ('' !== (string) $reason) {
                header('X-Ultra-Cache-Reason: ' . substr(preg_replace('/[^A-Za-z0-9_. -]/', '-', (string) $reason), 0, 120));
            }
            if ($not_modified) {
                $this->send_cached_html_not_modified_status();
            }
        }

        if (
            'STALE' !== $status && '' !== (string) $visit_url
            && class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'has_pending_canonical_warm_url_hint')
            && Ultra_Cache_WP::has_pending_canonical_warm_url_hint($visit_url)
        ) {
            $this->defer_store_post_response_action('visit_cache_satisfaction', array(
                'url' => $visit_url,
                'source' => 'visit-hit',
            ));
        }

        $this->final_page_output_buffer_passthrough = true;

        if (Ultra_Cache_Varnish_Public_Selection::capture($snapshot, $base_file_path, $visit_url,
            max(0, $freshness_mtime + $fresh_seconds - microtime(true)), 'HIT' === $status)) { return true; }

        if ($not_modified || 'HEAD' === strtoupper((string) ultracache_server_value('REQUEST_METHOD'))) {
            return true;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Full-page cache payload; canonical cache-root and strict UltraCache filename validation are enforced immediately before output.
        echo $html;
        return true;
    }

    /** Dispatch stale work; the actual renderer owns the common generation lock. */
    private function queue_cached_html_revalidation($url)
    {
        if (empty($this->get_settings()['build_cache_on_visit'])) { return ''; }
        $url = (string) $url;
        if ('' === $url) {
            $this->record_html_revalidation_failure($url, 'identity', 'The current page URL is unavailable.');
            return 'failed';
        }
        $this->defer_store_post_response_action('html_revalidate', array('url' => $url,
            'public_cookies' => ultracache_page_cache_public_cookie_values((array) ($this->get_settings()['cookie_policy_rules'] ?? array()),
                (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'))));
        return 'queued';
    }

    private function record_html_revalidation_failure($url, $stage, $detail)
    {
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('html_cache', 'revalidation_failed',
                __('HTML cache revalidation could not finish.', 'ultracache') . ' ' . $detail,
                array('url' => $url, 'stage' => $stage, 'detail' => $detail));
        }
    }

    /** Dispatch only after the stale response; never depend on the scheduled warm rate. */
    private function dispatch_cached_html_revalidation(array $payload)
    {
        $url = (string) ($payload['url'] ?? '');
        try {
            $token = ultracache_create_runtime_control_token($this->get_revalidate_secret());
            $public_cookie_header = ultracache_page_cache_public_cookie_header($payload['public_cookies'] ?? array());
            if (false === $public_cookie_header) { throw new RuntimeException('Public cookie variation could not be forwarded to the page refresh.'); }
            if ('' === $token) { throw new RuntimeException('The runtime revalidation token is unavailable.'); }
            if (function_exists('fastcgi_finish_request') && 'cli' !== PHP_SAPI) { fastcgi_finish_request(); }
            $request_url = add_query_arg(array('ultracache_revalidate' => '1', 'ultracache_rt' => $token,
                'ultracache_rv' => str_replace('-', '', wp_generate_uuid4())), $url);
            $curl_handle = null;
            $curl_failure = '';
            $capture = static function ($handle, $args, $target) use ($request_url, &$curl_handle) {
                if ($target === $request_url) { $curl_handle = $handle; }
            };
            $observe = static function () use (&$curl_handle, &$curl_failure) {
                if (null === $curl_handle || !function_exists('curl_errno')) { return; }
                $number = curl_errno($curl_handle);
                // Requests returns before checking cURL errors in nonblocking
                // mode. Waiting for a response after sending is expected; a
                // refused connection/TLS/DNS/send failure is an actual error.
                if ($number && !(CURLE_OPERATION_TIMEDOUT === $number
                    && curl_getinfo($curl_handle, CURLINFO_REQUEST_SIZE) > 0)) {
                    $curl_failure = 'cURL error ' . $number . ': ' . curl_error($curl_handle);
                }
                $curl_handle = null;
            };
            add_action('http_api_curl', $capture, PHP_INT_MAX, 3);
            add_action('requests-curl.after_send', $observe, PHP_INT_MAX);
            try {
                $response = ultracache_safe_loopback_remote_request($request_url, array('blocking' => false,
                    'timeout' => 0.01, 'redirection' => 0, 'headers' => array(
                        'X-UltraCache-Internal-Request' => '1', 'X-UltraCache-Warm' => '1',
                        'X-UltraCache-Force-Refresh' => '1', 'X-UltraCache-Revalidate' => '1', 'X-UltraCache-Runtime-Token' => $token,
                        'X-UltraCache-VCL-Signature' => ultracache_get_varnish_revalidation_vcl_signature(),
                        'Cookie' => $public_cookie_header,
                        'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0', 'Pragma' => 'no-cache',
                        'Accept-Encoding' => 'identity', 'Accept' => ultracache_get_html_request_accept())), 'wp-html-stale-revalidation');
            } finally {
                remove_action('http_api_curl', $capture, PHP_INT_MAX);
                remove_action('requests-curl.after_send', $observe, PHP_INT_MAX);
            }
            if ('' !== $curl_failure) { throw new RuntimeException($curl_failure); }
            if (is_wp_error($response)) { throw new RuntimeException(implode(', ', $response->get_error_codes()) . ': ' . implode('; ', $response->get_error_messages())); }
            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code && ($code < 200 || $code >= 300)) { throw new RuntimeException('HTTP ' . $code); }
        } catch (Throwable $error) {
            $this->record_html_revalidation_failure($url, 'dispatch', $error->getMessage());
        }
    }

    private function validate_cached_html_css_bundle_refs($html, $cache_file = '')
    {
        $html = (string) $html;
        if ('' === $html || !ultracache_generated_asset_reference_matches($html)) {
            return true;
        }

        $has_generated_css = ultracache_generated_asset_reference_matches($html, array('css-bundles', 'font-css', 'optimized-css'));
        if (!$has_generated_css) {
            return true;
        }

        $this->profile_request_checkpoint('css_bundle_ref_validation_before_scan');
        $missing = $this->get_missing_css_bundle_refs_from_html($html);
        $this->profile_request_checkpoint('css_bundle_ref_validation_after_scan', array('missing_count' => count($missing)));
        if (empty($missing)) {
            return true;
        }

        $cache_file = (string) $cache_file;
        if ('' !== $cache_file) {
            $this->delete_cache_variants($cache_file);
        }

        $this->record_cache_event('stale-generated-css-html-invalidated', array(
            'file' => $cache_file,
            'missing' => array_slice(array_values($missing), 0, 20),
            'missing_count' => count($missing),
        ));

        if (!headers_sent()) {
            header('X-Ultra-Cache-Stale-Generated-CSS: invalidated');
        }

        return false;
    }

    private function get_missing_css_bundle_refs_from_html($html)
    {
        $html = (string) $html;
        $missing = array();
        $generated_base_path = function_exists('ultracache_generated_asset_public_path') ? ultracache_generated_asset_public_path() : '';
        if ('' === $html || '' === $generated_base_path || false === stripos($html, trim($generated_base_path, '/'))) {
            return $missing;
        }

        $generated_base_pattern = preg_quote(trailingslashit($generated_base_path), '~');
        $generated_asset_patterns = array(
            '~(?:https?:)?//[^\s\"\'<>]+' . $generated_base_pattern . '(?:css-bundles|font-css|optimized-css)/[^\s\"\'<>?#)]+\.css~i',
            '~' . $generated_base_pattern . '(?:css-bundles|font-css|optimized-css)/[^\s\"\'<>?#)]+\.css~i',
        );


        $refs = array();
        $collect_generated_refs = function ($value) use (&$refs, $generated_asset_patterns) {
            $value = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
            if ('' === $value || !ultracache_generated_asset_reference_matches($value)) {
                return;
            }

            foreach ($generated_asset_patterns as $generated_asset_pattern) {
                $matches = array();
                $matched = preg_match_all($generated_asset_pattern, $value, $matches);
                if (false === $matched || empty($matches[0]) || !is_array($matches[0])) {
                    continue;
                }

                foreach ($matches[0] as $match) {
                    $refs[] = (string) $match;
                }
            }
        };

        /*
         * Only validate load-bearing generated CSS references. UltraCache stores
         * internal source/debug metadata in data-* attributes such as
         * data-ultracache-css-bundle-original-href. Those metadata URLs are not browser
         * requests and must not block page-cache writes when their generated
         * intermediate files have already been bundled/removed.
         */
        $link_tags = array();
        if (preg_match_all('#<link\b[^>]*>#i', $html, $link_tags) && !empty($link_tags[0])) {
            foreach ($link_tags[0] as $link_tag) {
                $attr_matches = array();
                if (!preg_match_all('/\s([A-Za-z_:][-A-Za-z0-9_:.]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/u', (string) $link_tag, $attr_matches, PREG_SET_ORDER)) {
                    continue;
                }

                foreach ($attr_matches as $attr_match) {
                    $attr_name = strtolower((string) $attr_match[1]);
                    if ('href' !== $attr_name) {
                        continue;
                    }

                    $attr_value = isset($attr_match[3]) && '' !== $attr_match[3]
                        ? (string) $attr_match[3]
                        : (isset($attr_match[4]) && '' !== $attr_match[4]
                            ? (string) $attr_match[4]
                            : (isset($attr_match[5]) ? (string) $attr_match[5] : ''));
                    $collect_generated_refs($attr_value);
                }
            }
        }

        $style_blocks = array();
        if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $style_blocks) && !empty($style_blocks[1])) {
            foreach ($style_blocks[1] as $style_block) {
                $collect_generated_refs($style_block);
            }
        }

        $style_attr_tags = array();
        if (preg_match_all('#<[^>]+\sstyle\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)[^>]*>#i', $html, $style_attr_tags) && !empty($style_attr_tags[0])) {
            foreach ($style_attr_tags[0] as $tag_with_style) {
                $attr_matches = array();
                if (!preg_match_all('/\s([A-Za-z_:][-A-Za-z0-9_:.]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/u', (string) $tag_with_style, $attr_matches, PREG_SET_ORDER)) {
                    continue;
                }

                foreach ($attr_matches as $attr_match) {
                    $attr_name = strtolower((string) $attr_match[1]);
                    if ('style' !== $attr_name) {
                        continue;
                    }

                    $attr_value = isset($attr_match[3]) && '' !== $attr_match[3]
                        ? (string) $attr_match[3]
                        : (isset($attr_match[4]) && '' !== $attr_match[4]
                            ? (string) $attr_match[4]
                            : (isset($attr_match[5]) ? (string) $attr_match[5] : ''));
                    $collect_generated_refs($attr_value);
                }
            }
        }

        $refs = array_values(array_unique(array_map('strval', $refs)));
        $allowed_dirs = array(
            'css-bundles' => wp_normalize_path(ultracache_generated_asset_dir('css-bundles')),
            'font-css' => wp_normalize_path(ultracache_generated_asset_dir('font-css')),
            'optimized-css' => wp_normalize_path(ultracache_generated_asset_dir('optimized-css')),
        );
        foreach ($refs as $ref) {
            $path = (string) wp_parse_url($ref, PHP_URL_PATH);
            if ('' === $path) {
                $path = $ref;
            }

            $generated_base_path = function_exists('ultracache_generated_asset_public_path') ? ultracache_generated_asset_public_path() : '';
            $generated_ref_pattern = '' !== $generated_base_path ? '#^' . preg_quote(trailingslashit($generated_base_path), '#') . '(css-bundles|font-css|optimized-css)/([^/]+\.css)$#i' : '';
            if ('' === $generated_ref_pattern || !preg_match($generated_ref_pattern, rawurldecode($path), $match)) {
                continue;
            }

            $bucket = strtolower((string) $match[1]);
            $basename = basename((string) $match[2]);
            if ('' === $basename || empty($allowed_dirs[$bucket]) || false === preg_match('/^[A-Za-z0-9_.-]+\.css$/', $basename)) {
                continue;
            }

            $file = wp_normalize_path($allowed_dirs[$bucket] . $basename);
            clearstatcache(true, $file);
            if (!is_readable($file) || filesize($file) <= 0) {
                $missing[$bucket . '/' . $basename] = $bucket . '/' . $basename;
            }
        }

        return array_values($missing);
    }

    /** Rebuild one old index while sharing the real cache writer's ownership. */
    public function rebuild_cached_html_asset_references($file_path)
    {
        $file_path = ultracache_normalize_filesystem_path_for_guard((string) $file_path);
        $root = ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR);
        if ('' === $file_path || !ultracache_path_is_within_root($file_path, $root)) {
            return array('status' => 'error', 'detail' => 'Legacy HTML path is outside cache storage.');
        }
        $lock = $this->acquire_page_cache_variant_family_lock($file_path);
        if (empty($lock['acquired'])) { return array('status' => 'error', 'detail' => (string) ($lock['message'] ?? 'Could not acquire HTML reference mutation ownership.')); }
        try {
            if (!is_file($file_path)) {
                $success = false;
                Ultra_Cache_WP::mark_cache_asset_refs_inactive_for_cache_file($file_path, $success);
                return array('status' => $success ? 'missing' : 'error', 'detail' => 'Legacy HTML is no longer present.');
            }
            $html = $this->read_page_cache_data_file($file_path, 'cache_asset_refs_legacy_html');
            if (!is_string($html) || '' === $html) { return array('status' => 'error', 'detail' => 'Legacy HTML could not be read completely.'); }
            $expected = count(Ultra_Cache_WP::extract_generated_css_asset_refs($html));
            $success = false;
            $recorded = Ultra_Cache_WP::track_cache_asset_refs_for_file($file_path, $html, $success);
            if (!$success || $recorded !== $expected) { return array('status' => 'error', 'detail' => 'The complete reference set could not be stored.'); }
            $current = $this->read_page_cache_data_file($file_path, 'cache_asset_refs_legacy_recheck');
            if ($current !== $html) { return array('status' => 'busy'); }
            return array('status' => 'rebuilt', 'count' => $recorded);
        } finally { $this->release_page_cache_variant_family_lock($lock); }
    }

    /** Attach recovered ESI work to the same publication before exposing its pointer. */
    public function complete_selected_publication_manifest(array $capture, array $pointer)
    {
        $file = ultracache_normalize_filesystem_path_for_guard((string) ($capture['file'] ?? ''));
        $root = ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR);
        if ('' === $file || !ultracache_path_is_within_root($file, $root)
            || false === Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            return new WP_Error('ultracache_publication_manifest_path', 'The selected publication cannot be completed in this storage.');
        }
        $source = $this->capture_page_cache_source($capture['url']);
        $lock = $this->acquire_page_cache_variant_family_lock($file);
        try {
            if (empty($lock['acquired']) || !$this->page_cache_source_is_current($source, $file)) {
                return new WP_Error('ultracache_publication_manifest_owner', 'The selected publication changed or its writer is busy.');
            }
            $current = ultracache_page_cache_open_snapshot($file);
            $completed_metadata = $capture['snapshot']['metadata'];
            $completed_metadata['esi'] = array_merge($completed_metadata['esi'], $pointer);
            if ($current && $current['body'] === $capture['snapshot']['body'] && $current['metadata'] === $completed_metadata) {
                return $current; // Another selector completed this same generation.
            }
            if (!$current || $current['body'] !== $capture['snapshot']['body'] || $current['metadata'] !== $capture['snapshot']['metadata']) {
                return new WP_Error('ultracache_publication_manifest_changed', 'The selected publication changed before its manifest could be completed.');
            }
            $current['metadata'] = $completed_metadata;
            $json = wp_json_encode($current['metadata'], JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || !$this->write_cache_variant_atomically($file,
                '<!-- UltraCache publication: ' . base64_encode($json) . " -->\n" . $current['body'], false, $current['mtime'])) {
                return new WP_Error('ultracache_publication_manifest_write', 'The selected publication manifest could not be published atomically.');
            }
            return $current;
        } finally {
            $this->release_page_cache_variant_family_lock($lock);
            $this->release_page_cache_source($source);
        }
    }

    /**
     * Observe actual invalidation entries before reading source content. Open
     * descriptors prevent inode reuse without holding a flock across WordPress
     * rendering or a loopback. Missing entries are the ordinary initial state;
     * only a real purge creates/replaces them, never a visit or a cache write.
     */
    private function get_page_cache_invalidation_path($url = null)
    {
        return trailingslashit(ULTRACACHE_CACHE_DIR) . '.publication/'
            . (null === $url ? 'all' : 'url-' . md5($this->normalize_url($url)));
    }

    private function capture_page_cache_source($url)
    {
        $source = array('entries' => array(), 'error' => '');
        $paths = array($this->get_page_cache_invalidation_path());
        if (null !== $url) { $paths[] = $this->get_page_cache_invalidation_path($url); }
        foreach ($paths as $path) {
            if (!ultracache_is_allowed_readable_path($path, 'page_cache_source')) {
                $source['error'] = 'Cache invalidation entry is outside allowed readable paths: ' . $path;
                break;
            }
            // Observe the ordinary absent state first. Only purges create
            // these persistent entries; a first creation during fopen/absence
            // fallback must not turn a real ENOENT into a false I/O failure.
            $observation_error = '';
            if ($this->page_cache_data_path_is_absent($path, $observation_error)) {
                $source['entries'][$path] = null;
                continue;
            }
            $cause = '';
            $handle = $this->page_cache_file_operation(static fn() => fopen($path, 'rb'), $cause);
            if (is_resource($handle)) {
                $source['entries'][$path] = $handle;
                continue;
            }
            $source['error'] = $cause . ' ' . $observation_error;
            break;
        }
        return $source;
    }

    private function release_page_cache_source(array $source)
    {
        foreach ($source['entries'] as $handle) {
            if (is_resource($handle)) { fclose($handle); }
        }
    }

    /** Called only inside the existing native publication/family critical section. */
    private function page_cache_source_is_current($source, $file_path)
    {
        if (!is_array($source) || !empty($source['error'])) {
            $cause = is_array($source) ? $source['error'] : 'Source observation was not started.';
            $this->set_cache_write_error('source_observation_failed', 'Could not observe cache invalidation before reading page content. ' . $cause,
                array('file' => $file_path, 'detail' => wp_json_encode(array('cause' => $cause))));
            return false;
        }
        if (!empty($source['retired'])) {
            $this->set_cache_write_error('render_invalidated_by_purge', 'A real cache purge occurred after this page content was read.',
                array('file' => $file_path, 'severity' => 'info'));
            return false;
        }
        foreach ($source['entries'] as $path => $handle) {
            $cause = '';
            if (is_resource($handle)) {
                $current = $this->runtime_lock_handle_names_path($handle, $path, $cause);
            } else {
                $current = $this->page_cache_data_path_is_absent($path, $cause);
            }
            if ($current) { continue; }
            if ('' !== $cause) {
                $this->set_cache_write_error('source_observation_failed', 'Could not compare the page source with the actual cache invalidation entry. ' . $cause,
                    array('file' => $file_path, 'detail' => wp_json_encode(array('path' => $path, 'cause' => $cause))));
            } else {
                $this->set_cache_write_error('render_invalidated_by_purge', 'A real cache purge occurred after this page content was read.',
                    array('file' => $file_path, 'detail' => wp_json_encode(array('path' => $path)), 'severity' => 'info'));
            }
            return false;
        }
        return true;
    }

    /** Rotate before deletion, under the same mutex used by the actual writer. */
    private function invalidate_page_cache_source($url = null)
    {
        $path = $this->get_page_cache_invalidation_path($url);
        if ($this->write_cache_variant_atomically($path, bin2hex(random_bytes(32)), true)) { return true; }
        $this->record_page_cache_publication_failure($path, 'invalidate-source', (string) $url);
        return false;
    }

    private function write_cache_file($file_path, $html, $url = '', $litespeed_semantic_tags = null, $force_apache_static_alias = false, &$committed_snapshot = null, $response_headers = null, $source = null, $prepared = false, array $publication_context = array())
    {
        $committed_snapshot = null;
        if ($this->page_cache_publication_retired) {
            $this->acquire_page_cache_publication_reader('page-publication');
            return false;
        }
        $html = Ultra_Cache_ESI_Nonces::finalize($html);
        $file_path = (string) $file_path;
        $this->reset_cache_write_error();
        if (is_array($prepared)) {
            $publication_context = array_merge($publication_context, array_intersect_key($prepared, array('public_cookies' => true, 'cookie_vary_owned' => true)));
        }
        $this->set_cache_write_error('started', 'Cache write started.', array('file' => $file_path));

        if (!$prepared) {
        $html = $this->profile_store_stage('final_google_fonts_rewrite_inside_write', $html, function ($html) {
            return $this->apply_final_google_fonts_rewrite_before_cache_store($html);
        });
        $html = $this->profile_store_stage('final_font_display_rewrite_inside_write', $html, function ($html) {
            return $this->apply_final_font_display_rewrite_before_cache_store($html);
        });
        }
        // Both normal and warm callers already ran the structural finalizer.
        // Repeating a regex placeholder pass here would corrupt preserved JS text.

        $family_lock = $this->acquire_page_cache_variant_family_lock($file_path);
        if (!empty($family_lock['required']) && empty($family_lock['acquired'])) {
            $this->set_cache_write_error(
                (string) ($family_lock['code'] ?? 'cache_mutation_lock_failed'),
                (string) ($family_lock['message'] ?? 'Could not acquire page-cache publication ownership.'),
                array('file' => $file_path, 'lock' => (string) ($family_lock['name'] ?? ''))
            );
            $this->record_cache_event('cache-mutation-lock-failed', $this->get_last_cache_write_error());
            return false;
        }

        try {
            if (!$this->page_cache_source_is_current($source, $file_path)) { return false; }
            $dir = dirname($file_path); $directory_error = '';
            if (!$this->ensure_page_cache_data_directory($dir, $directory_error)) {
                $this->set_cache_write_error('mkdir_failed', 'Could not create native cache directory.', array('file' => $file_path, 'dir' => $dir, 'stage' => 'directory-create', 'cause' => $directory_error));
                $this->record_cache_event('store-mkdir-failed', array('file' => $file_path, 'dir' => $dir, 'cause' => $directory_error));
                return false;
            }
            $capacity = $this->ensure_page_cache_variant_family_capacity($file_path, $url);
            if (empty($capacity['allowed'])) {
                $inventory_failed = 'query_variant_inventory_failed' === ($capacity['reason'] ?? '');
                $this->set_cache_write_error(
                    !empty($capacity['reason']) ? (string) $capacity['reason'] : 'query_variant_limit_reached',
                    $inventory_failed ? 'Could not enumerate cached query variants.' : 'Query-string cache variant limit reached; new variant bypassed.',
                    array_merge(array('file' => $file_path), is_array($capacity) ? $capacity : array())
                );
                $this->record_cache_event($inventory_failed ? 'query-variant-inventory-failed' : 'query-variant-limit-bypass', $this->get_last_cache_write_error());
                return false;
            }

            $missing_css_refs = $this->get_missing_css_bundle_refs_from_html($html);
            if (!empty($missing_css_refs)) {
                $this->set_cache_write_error('missing_generated_css_refs', 'Cached HTML references generated CSS files that are missing on disk.', array(
                    'file' => $file_path,
                    'missing' => array_slice(array_values($missing_css_refs), 0, 20),
                    'missing_count' => count($missing_css_refs),
                ));
                $this->record_cache_event('skip-store-missing-css-bundle-ref', array(
                    'file' => $file_path,
                    'missing' => array_slice(array_values($missing_css_refs), 0, 20),
                    'missing_count' => count($missing_css_refs),
                ));
                return false;
            }

            // Cookie decoration precedes ESI metadata: the manifest generation
            // must bind the final published bytes, including the signed marker.
            $settings = $this->get_settings();
            $source_headers = null === $response_headers ? ultracache_page_cache_source_response_headers() : $response_headers;
            $source_cookie_names = $publication_context['source_cookie_names'] ?? ultracache_page_cache_source_cookie_names($source_headers);
            $source_form_nonces = $publication_context['source_form_nonces'] ?? Ultra_Cache_ESI_Nonces::capture_public_form_nonces($html);
            // The HTML publication owns its public tuple even when optional
            // collector processing did not run. Warm needs the render inputs,
            // not a surviving optimization capture or an inferred cookie value.
            $public_cookies = $publication_context['public_cookies'] ?? ultracache_page_cache_public_cookie_values(
                (array) ($settings['cookie_policy_rules'] ?? array()), (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
            $public_cookies = ultracache_page_cache_reproject_public_cookies($public_cookies, (array) ($settings['cookie_policy_rules'] ?? array()));
            if (false === $public_cookies) {
                $this->set_cache_write_error('publication_public_context_invalid', 'The public cookie context is invalid.');
                return false;
            }
            $server_cookie_work = Ultra_Cache_Guest_Publication::cookie_delivery_enabled()
                && Ultra_Cache_Guest_Publication::work_is_required($url, $source_cookie_names, $source_form_nonces);
            $server_cookie_delivery = $server_cookie_work;
            $server_cookie_marker = '';
            $guest_cookie_runtime = $publication_context['guest_cookie_runtime'] ?? Ultra_Cache_Guest_Publication::runtime_requested();
            if ($server_cookie_delivery) {
                // Source callbacks may declare work even when a template never
                // prints its enqueued scripts. Deliver the existing DEFER module
                // in these actual bytes, independently of the worker's enqueue state.
                $html = $this->ultracache_ensure_frontend_runtime_module_in_html($html,
                    'ultracache-guest-cookie-delivery', $guest_cookie_runtime);
                $issuer_lifetime = max(60, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS);
                if (!empty($settings['stale_while_revalidate_enabled'])) {
                    $issuer_lifetime = max($issuer_lifetime, (int) ($settings['cache_max_stale_minutes'] ?? 2880) * MINUTE_IN_SECONDS);
                }
                $decorated = Ultra_Cache_Guest_Publication::decorate_source($html, $url, $source_cookie_names,
                    $guest_cookie_runtime,
                    time() + $issuer_lifetime, $public_cookies, $server_cookie_marker, $source_form_nonces);
                if (is_wp_error($decorated)) {
                    $this->set_cache_write_error($decorated->get_error_code(), $decorated->get_error_message()); return false;
                }
                $html = $decorated;
            }
            $esi_metadata = method_exists($this, 'get_varnish_esi_parent_metadata_from_html')
                ? $this->get_varnish_esi_parent_metadata_from_html($html, $url, array_merge(
                    array('bucket' => $this->infer_html_representation_from_cache_path($file_path)),
                    array_intersect_key(is_array($prepared) ? $prepared : $publication_context, array('public_cookies' => true, 'locale' => true, 'language' => true))))
                : array();
            $is_esi_parent = !empty($esi_metadata);
            $litespeed_esi_metadata = (
                function_exists('ultracache_litespeed_esi_is_enabled')
                && ultracache_litespeed_esi_is_enabled()
                && method_exists($this, 'get_litespeed_esi_parent_metadata_from_html')
            ) ? $this->get_litespeed_esi_parent_metadata_from_html($html) : array();
            $is_litespeed_esi_parent = !empty($litespeed_esi_metadata);
            $settings = $this->get_settings();
            if ($force_apache_static_alias) {
                // Capability probes must be able to create the exact static
                // alias they are testing without persisting the administrator
                // setting. The override exists only for this cache write.
                $settings['apache_static_html_delivery'] = true;
                $settings['apacheStaticHtmlDeliveryEnabled'] = true;
                $settings['litespeed_cache_enabled'] = false;
                $settings['liteSpeedCacheEnabled'] = false;
            }
            $can_resolve_litespeed_tags = !is_admin()
                && !(function_exists('wp_doing_ajax') && wp_doing_ajax())
                && !(function_exists('wp_doing_cron') && wp_doing_cron())
                && !(defined('REST_REQUEST') && REST_REQUEST);
            $litespeed_enabled = !empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled']);
            $requires_litespeed_metadata = $litespeed_enabled || $is_litespeed_esi_parent;
            if ($requires_litespeed_metadata && null === $litespeed_semantic_tags && $can_resolve_litespeed_tags && method_exists($this, 'get_litespeed_semantic_tags_for_current_query')) {
                $litespeed_semantic_tags = $this->get_litespeed_semantic_tags_for_current_query($url);
            }
            $publication = array('version' => 1, 'esi' => $esi_metadata, 'lsesi' => $litespeed_esi_metadata,
                'public_cookies' => $public_cookies,
                'source_cookie_names' => $source_cookie_names,
                'server_cookie_work' => $server_cookie_work,
                'server_cookie_initialization' => Ultra_Cache_Guest_Publication::cookie_delivery_enabled()
                    && Ultra_Cache_Guest_Publication::work_is_required($url, $source_cookie_names),
                'server_cookie_delivery' => (bool) $server_cookie_delivery,
                'server_cookie_delivery_marker' => $server_cookie_marker,
                'guest_cookie_runtime' => $guest_cookie_runtime,
                'tags' => $requires_litespeed_metadata && is_array($litespeed_semantic_tags)
                    ? $this->normalize_page_cache_litespeed_semantic_tags($litespeed_semantic_tags) : array(),
                'encodings' => array(), 'last_modified' => 0,
                'cookie_vary_owned' => array_key_exists('cookie_vary_owned', $publication_context)
                    ? (bool) $publication_context['cookie_vary_owned']
                    : !ultracache_page_cache_headers_vary_cookie(null === $response_headers ? ultracache_page_cache_source_response_headers() : $response_headers),
                'response_headers' => ultracache_page_cache_capture_response_headers(null === $response_headers ? ultracache_page_cache_source_response_headers() : $response_headers));
            if (is_array($prepared) && !empty($prepared['php_session_public'])) {
                if (empty($settings['unused_php_session_cache_enabled'])
                    || !hash_equals($this->collector_settings_identity(),$prepared['php_session_public']['settings_identity'] ?? '')) {
                    $this->set_cache_write_error('php_session_approval_changed','The PHP session approval changed before publication.'); return false;
                }
                $publication['php_session_public'] = $prepared['php_session_public'];
            }
            if (is_array($prepared)) { $publication['processing'] = array_diff_key($prepared, array('defer_encodings' => true, 'cookie_vary_owned' => true, 'public_cookies' => true, 'php_session_public'=>true)); }
            $previous_publication = is_readable($file_path) ? ultracache_page_cache_read_metadata($file_path) : null;
            foreach (array('gz', 'br') as $codec) {
                if (is_array($prepared) && !empty($prepared['defer_encodings'])) { continue; }
                $enabled = 'gz' === $codec
                    ? (!$is_litespeed_esi_parent && !empty($settings['gzip_enabled']) && function_exists('gzencode'))
                    : (!$is_esi_parent && !$is_litespeed_esi_parent && !empty($settings['brotli_enabled']) && function_exists('brotli_compress'));
                if (!$enabled) { continue; }
                $compressed = 'gz' === $codec ? gzencode($html, 9) : brotli_compress($html, 5, BROTLI_TEXT);
                $digest = is_string($compressed) ? hash('sha256', $compressed) : '';
                $encoded_file = $file_path . '.' . $digest . '.' . $codec;
                // This names the selected representation, not an availability
                // approval. Keep its reference after IO failure so the normal
                // reader can retry without republishing or aging the HTML.
                if ('' !== $digest) { $publication['encodings'][$codec] = $digest; }
                if ('' === $digest || !$this->write_cache_variant_atomically($encoded_file, $compressed)) {
                    $this->record_page_cache_publication_failure($file_path, 'encoding-' . $codec, $url,
                        is_string($compressed) ? '' : 'The selected encoder did not return a representation.');
                }
            }
            $json = wp_json_encode($publication, JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || '' === $json) {
                $this->delete_page_cache_encoding_objects($file_path, $previous_publication['encodings'] ?? array());
                $this->set_cache_write_error('publication_metadata_failed', 'Could not encode page-cache publication metadata.', array('file' => $file_path));
                $this->record_page_cache_publication_failure($file_path, 'metadata-encode', $url, json_last_error_msg());
                return false;
            }
            // Publish HTML with its essential metadata. No later date-metadata
            // failure can retract a successfully published page.
            $payload = '<!-- UltraCache publication: ' . base64_encode($json) . " -->\n" . $html;
            if (!$this->write_cache_variant_atomically($file_path, $payload, true)) {
                $atomic_error = $this->get_last_atomic_write_error();
                $this->delete_page_cache_encoding_objects($file_path, $previous_publication['encodings'] ?? array());
                $this->set_cache_write_error(
                    !empty($atomic_error['code']) ? (string) $atomic_error['code'] : 'atomic_write_failed',
                    !empty($atomic_error['message']) ? (string) $atomic_error['message'] : 'Atomic cache write failed.',
                    array_merge(array('file' => $file_path), is_array($atomic_error) ? $atomic_error : array())
                );
                $this->record_page_cache_publication_failure($file_path, 'html-commit', $url);
                return false;
            }
            $published_at = microtime(true);
            $committed_snapshot = array('body' => $html, 'metadata' => $publication,
                'mtime' => (int) $published_at, 'captured_at' => $published_at);
            $this->remember_public_cookie_context($file_path, $public_cookies, $url);
            // The issuer may add/delete public cookies during this render. Warm
            // must also know the original input which selected that publication.
            $this->remember_public_cookie_request($url);
            // First make HTML available. Then attach a date based on the actual
            // commit, rounded to the upper end of its HTTP second. Both commits
            // contain identical response bytes; no reader waits for this field.
            // ESI bodies are assembled dynamically and do not use static HTML validators.
            if (!$is_esi_parent && !$is_litespeed_esi_parent) {
                $dated_publication = $publication;
                $dated_publication['last_modified'] = (int) $published_at + 1;
                try {
                    $dated_json = wp_json_encode($dated_publication, JSON_UNESCAPED_SLASHES);
                    if (is_string($dated_json) && '' !== $dated_json
                        && $this->write_cache_variant_atomically($file_path, '<!-- UltraCache publication: ' . base64_encode($dated_json) . " -->\n" . $html, true)) {
                        $committed_snapshot['metadata'] = $dated_publication;
                    } else { $this->record_cached_html_date_failure($file_path, $url); }
                } catch (Throwable $error) { $this->record_cached_html_date_failure($file_path, $url, $error->getMessage()); }
            }
            $this->delete_page_cache_encoding_objects($file_path, $publication['encodings']);

            if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'track_cache_asset_refs_for_file')) {
                Ultra_Cache_WP::track_cache_asset_refs_for_file($file_path, $html);
            }

            if ($is_esi_parent || $is_litespeed_esi_parent || $litespeed_enabled || isset($publication['php_session_public'])) {
                // When LiteSpeed owns the outer HTML cache, its MISS path must
                // pass through advanced-cache.php so publication metadata can
                // be attached to every LSCache object. Direct Apache/LiteSpeed
                // static aliases cannot read per-page WordPress metadata.
                $this->delete_apache_static_html_aliases_for_cache_file($file_path, true);
            } else {
                $this->write_apache_static_html_alias_for_cache_file($file_path, $html, $url, $settings, null, $public_cookies, !empty($publication['cookie_vary_owned']), $publication['response_headers']);
            }

            $this->set_cache_write_error('ok', 'Cache file written successfully.', array(
                'file' => $file_path,
                'variant_family' => (string) ($capacity['hash'] ?? ''),
                'rotated_families' => array_values(array_map('strval', (array) ($capacity['rotatedFamilies'] ?? array()))),
            ));
            return true;
        } finally {
            $this->release_page_cache_variant_family_lock($family_lock);
        }
    }


    /**
     * Normalize ESI parent metadata from the current HTML publication.
     *
     * @param mixed $metadata Candidate metadata.
     * @return array
     */
    private function normalize_page_cache_esi_metadata($metadata)
    {
        if (!is_array($metadata)) {
            return array();
        }

        $version = (int) ($metadata['version'] ?? 0);
        if (4 !== $version) {
            return array();
        }

        $fragment_count = max(0, (int) ($metadata['fragmentCount'] ?? 0));
        $public_count = max(0, min($fragment_count, (int) ($metadata['publicCount'] ?? $fragment_count)));
        $private_count = max(0, min($fragment_count - $public_count, (int) ($metadata['privateCount'] ?? 0)));
        if (($fragment_count <= 0 || ($public_count + $private_count) <= 0) && true !== ($metadata['cookieDelivery'] ?? false)) {
            return array();
        }

        $unique_fragment_count = max(0, min($fragment_count, (int) ($metadata['uniqueFragmentCount'] ?? $fragment_count)));
        $min_ttl = max(0, (int) ($metadata['minTtl'] ?? 0));
        $max_ttl = max($min_ttl, (int) ($metadata['maxTtl'] ?? $min_ttl));

        return array(
            'version'                 => 4,
            'fragmentCount'           => $fragment_count,
            'publicCount'             => $public_count,
            'privateCount'            => $private_count,
            'uniqueFragmentCount'     => $unique_fragment_count,
            'woocommerceMiniCart'     => 4 === $version && !empty($metadata['woocommerceMiniCart']) && $private_count > 0,
            'deliveryPrepare'         => ultracache_page_cache_delivery_prepare($metadata),
            'deliveryManifest' => is_array($metadata['deliveryManifest'] ?? null) ? $metadata['deliveryManifest'] : array(),
            'cookieDelivery' => true === ($metadata['cookieDelivery'] ?? false),
            'minTtl'                  => $min_ttl,
            'maxTtl'                  => $max_ttl,
        );
    }






    /**
     * Read native LiteSpeed ESI metadata for one cached parent.
     *
     * @param string $file_path Identity HTML cache file.
     * @return array
     */
    private function get_page_cache_litespeed_esi_metadata($file_path, $snapshot = null)
    {
        $snapshot = is_array($snapshot) ? $snapshot : ultracache_page_cache_open_snapshot($file_path);
        return $snapshot ? ultracache_litespeed_esi_metadata_for_snapshot($snapshot) : array();
    }




    /** Freshness belongs to the current atomically published HTML. */
    private function get_page_cache_freshness_mtime($file_path)
    {
        return '' !== (string) $file_path && is_readable($file_path)
            ? max(0, (int) $this->page_cache_data_file_mtime($file_path, 'page_cache_payload_freshness')) : 0;
    }


    /** Normalize semantic tags carried by the current HTML publication. */
    private function normalize_page_cache_litespeed_semantic_tags(array $tags)
    {
        $normalized = function_exists('ultracache_normalize_litespeed_cache_tags')
            ? ultracache_normalize_litespeed_cache_tags($tags, 0)
            : array_values(array_unique(array_filter(array_map('strval', $tags))));
        return array_values(array_filter($normalized, static function ($tag) {
            return 0 !== strpos((string) $tag, 'uc_s_') && 0 !== strpos((string) $tag, 'uc_u_');
        }));
    }


    private function should_write_apache_static_html_alias($url, array $settings)
    {
        $url = trim((string) $url);
        if ('' === $url || empty($settings['apache_static_html_delivery'])) {
            return false;
        }
        if (Ultra_Cache_Public_Variants::requires_resolution((array) ($settings['cookie_policy_rules'] ?? array()))) { return false; }
        if (!empty($settings['litespeed_cache_enabled']) || !empty($settings['liteSpeedCacheEnabled'])) {
            return false;
        }

        $original_parts = wp_parse_url($url);
        if (!is_array($original_parts) || !empty($original_parts['query'])) {
            return false;
        }

        if (method_exists($this, 'is_cacheable_local_url') && !$this->is_cacheable_local_url($url)) {
            return false;
        }

        $normalized = method_exists($this, 'normalize_url') ? $this->normalize_url($url) : $url;
        if ('' === $normalized) {
            return false;
        }

        $normalized_parts = wp_parse_url($normalized);
        return is_array($normalized_parts) && empty($normalized_parts['query']);
    }

    private function get_apache_static_html_alias_path_for_cache_file($file_path)
    {
        if (!preg_match('/^index-[a-f0-9]{32}\.html$/', basename((string) $file_path))) { return ''; }
        return trailingslashit(dirname((string) $file_path)) . 'index.html';
    }

    /** Repair static delivery under the same actual ownership as publication/purge. */
    private function rebuild_apache_static_html_alias_from_cache_file($file_path, $url, array $settings)
    {
        $lock = $this->acquire_page_cache_variant_family_lock($file_path);
        if (empty($lock['acquired'])) {
            $this->record_apache_static_alias_failure($file_path, 'alias-ownership', $url,
                (string) ($lock['message'] ?? 'Could not acquire static alias mutation ownership.'));
            return false;
        }
        try {
            // The response may retain its captured old bytes, but static delivery
            // must follow the source that still exists after ownership is acquired.
            clearstatcache(true, $file_path);
            if (!is_file($file_path)) { return false; }
            error_clear_last();
            $snapshot = ultracache_page_cache_open_snapshot($file_path);
            if (!$snapshot) {
                $this->record_apache_static_alias_failure($file_path, 'alias-source', $url,
                    (string) (error_get_last()['message'] ?? 'The current cached HTML publication could not be read.'));
                return false;
            }
            $publication = $snapshot['metadata'];
            if (array_key_exists('php_session_public',$publication)) {
                return $this->delete_apache_static_html_aliases_for_cache_file($file_path,true);
            }
            $esi = $publication['esi'];
            $lsesi = function_exists('ultracache_litespeed_esi_is_enabled') && ultracache_litespeed_esi_is_enabled()
                ? $this->get_page_cache_litespeed_esi_metadata($file_path, $snapshot) : array();
            if (!empty($esi) || !empty($lsesi)) { return false; }
            $created_at = $snapshot['mtime'];
            return $this->write_apache_static_html_alias_for_cache_file($file_path,
                ultracache_page_cache_read_snapshot($snapshot), $url, $settings, $created_at, null, !empty($publication['cookie_vary_owned']), $publication['response_headers']);
        } finally { $this->release_page_cache_variant_family_lock($lock); }
    }

    private function write_apache_static_html_alias_for_cache_file($file_path, $html, $url, array $settings, $created_at = null, $public_cookies = null, $cookie_vary_owned = false, array $response_headers = array())
    {
        if (!$this->should_write_apache_static_html_alias($url, $settings)) {
            return false;
        }

        $alias_path = $this->get_apache_static_html_alias_path_for_cache_file($file_path);
        if ('' === $alias_path) {
            return false;
        }

        // Alias ownership is part of the same atomic HTML publication. A separate
        // .source commit cannot delete an already valid static page afterwards.
        $html = '<!-- UltraCache static source: ' . basename((string) $file_path) . " -->\n" . (string) $html;
        if (!$this->write_cache_variant_atomically($alias_path, $html)) {
            $this->record_apache_static_alias_failure($alias_path, 'alias-html', $url);
            $this->record_cache_event('apache-static-alias-write-failed', array(
                'file'  => (string) $file_path,
                'alias' => $alias_path,
            ));
            return false;
        }

        if (!empty($settings['gzip_enabled']) && function_exists('gzencode')) {
            $compressed = gzencode($html, 9);
            if (false === $compressed || !$this->write_cache_variant_atomically($alias_path . '.gz', $compressed)) {
                $this->record_apache_static_alias_failure($alias_path . '.gz', 'alias-gzip', $url, false === $compressed ? 'gzip encoding failed.' : '');
                $this->delete_page_cache_data_path($alias_path . '.gz');
            }
        } else {
            $this->delete_page_cache_data_path($alias_path . '.gz');
        }

        if (!empty($settings['brotli_enabled']) && function_exists('brotli_compress')) {
            $compressed = brotli_compress($html, 5, BROTLI_TEXT);
            if (false === $compressed || !$this->write_cache_variant_atomically($alias_path . '.br', $compressed)) {
                $this->record_apache_static_alias_failure($alias_path . '.br', 'alias-brotli', $url, false === $compressed ? 'Brotli encoding failed.' : '');
                $this->delete_page_cache_data_path($alias_path . '.br');
            }
        } else {
            $this->delete_page_cache_data_path($alias_path . '.br');
        }

        $created_at = null === $created_at ? (int) $this->page_cache_data_file_mtime($file_path, 'apache_static_generation_time') : (int) $created_at;
        $expires_at = $created_at + max(60, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS);
        $cookie_variants = ultracache_page_cache_has_cookie_variants((array) ($settings['cookie_policy_rules'] ?? array()));
        if (!$this->write_apache_static_html_expiry_rules($alias_path, $expires_at, $url,
            $cookie_vary_owned && ultracache_page_cache_requires_cookie_vary((array) ($settings['cookie_policy_rules'] ?? array())), $response_headers)) { return false; }
        if ($cookie_variants) {
            $public_cookies = $public_cookies ?? ultracache_page_cache_public_cookie_values((array) $settings['cookie_policy_rules'],
                (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
            if (!$this->update_cookie_static_router($alias_path, $public_cookies, $settings, $url)) { return false; }
        }

        $this->record_cache_event('apache-static-alias-written', array(
            'file'  => (string) $file_path,
            'alias' => $alias_path,
        ));

        return true;
    }

    /** Publish literal lifetimes as ordinary rewrite rules; no restricted file() expression. */
    private function write_apache_static_html_expiry_rules($alias_path, $expires_at, $url, $cookie_vary_owned = false, array $response_headers = array())
    {
        $rules_path = dirname($alias_path) . '/.htaccess';
        $existing = file_exists($rules_path) ? $this->read_page_cache_data_file($rules_path, 'apache_static_expiry_rules') : '';
        if (!is_string($existing)) {
            $this->record_apache_static_alias_failure($rules_path, 'alias-expiry', $url, 'Existing static lifetime rules could not be read.');
            return false;
        }
        $front_controller = trailingslashit((string) wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_PATH)) . 'index.php';
        $unmanaged = preg_replace('/^# BEGIN UltraCache Static Expiry\R.*?^# END UltraCache Static Expiry\R?/ms', '', $existing);
        $lines = array('# BEGIN UltraCache Static Expiry', '<IfModule mod_rewrite.c>', 'RewriteEngine On',
            'RewriteRule ^[.]htaccess$ - [F,L]',
            'RewriteCond %{ENV:REDIRECT_UC_STATIC_REQUEST} ^1$',
            'RewriteCond %{HTTP:X-UltraCache-Static-Epoch} ^t=([0-9]+)[0-9]{6}$ [NV]',
            'RewriteRule ^ - [E=UC_STATIC_NOW:%1]',
            'RewriteCond %{ENV:UC_STATIC_NOW} ^$ [OR]',
            'RewriteCond expr "env(\'UC_STATIC_NOW\') -gt \'' . (int) $expires_at . '\'"',
            'RewriteRule ^index[.]html(?:[.](?:gz|br))?$ ' . $front_controller . ' [L]',
            '</IfModule>', '<IfModule mod_headers.c>',
            '<FilesMatch "^index[.]html(?:[.](?:gz|br))?$">',
            $cookie_vary_owned && '' === trim($unmanaged) ? 'Header set X-UltraCache-Cookie-Vary "policy-only"' : 'Header unset X-UltraCache-Cookie-Vary',
            ...array_map(static fn($token) => 'Header merge Vary "' . $token . '"', ultracache_page_cache_publication_vary_tokens($response_headers)),
            '</FilesMatch>', '</IfModule>', '# END UltraCache Static Expiry');
        $contents = rtrim($unmanaged) . ('' !== trim($unmanaged) ? "\n" : '') . implode("\n", $lines) . "\n";
        if (!$this->write_cache_variant_atomically($rules_path, $contents)) {
            $this->record_apache_static_alias_failure($rules_path, 'alias-expiry', $url);
            return false;
        }
        return true;
    }

    private function record_apache_static_alias_failure($file, $stage, $url, $detail = '')
    {
        if (!class_exists('Ultra_Cache_Error_History')) { return; }
        try {
            if ('' === $detail) { $detail = wp_json_encode($this->get_last_atomic_write_error()); }
            Ultra_Cache_Error_History::record('cache_storage', 'static_alias_write_failed',
                'A static HTML alias representation could not be published; canonical HTML remains available.',
                array('file' => (string) $file, 'stage' => (string) $stage, 'url' => (string) $url, 'detail' => (string) $detail));
        } catch (Throwable $ignored) {
            // The real write outcome and canonical HTML do not depend on diagnostics.
        }
    }

    /** Aliases carry their owner atomically in the HTML payload. */
    private function get_apache_static_html_alias_source($alias_path, &$read_error)
    {
        $html = $this->read_page_cache_data_file($alias_path, 'apache_static_alias_source', $read_error, true);
        if (!is_string($html)) { return ''; }
        if (preg_match('/\A<!-- UltraCache static source: (index-[a-f0-9]{32}\.html) -->\r?\n/', $html, $match)) {
            return (string) $match[1];
        }
        return '';
    }

    private function delete_apache_static_html_aliases_for_cache_file($file, $force = false)
    {
        $alias_path = $this->get_apache_static_html_alias_path_for_cache_file($file);
        if ('' === $alias_path) {
            return true;
        }

        $source_path = $alias_path . '.source';
        if (!$force) {
            $read_error = '';
            $source = $this->get_apache_static_html_alias_source($alias_path, $read_error);
            // A real failed ownership read cannot authorize deleting another
            // URL's shared alias. Canonical deletion still proceeds at its caller.
            if ('' !== $read_error) { return false; }
            if ('' !== $source && $source !== basename((string) $file)) { return true; }
        }

        $deleted = true;
        foreach (array($alias_path, $alias_path . '.gz', $alias_path . '.br', $alias_path . '.expiry', $source_path) as $alias_variant) {
            if (!$this->delete_page_cache_data_path($alias_variant, false, 'apache_static_alias_delete')) { $deleted = false; }
        }
        $directory = dirname($alias_path);
        if (!is_file($directory . '/index.html')) {
            $rules_path = $directory . '/.htaccess';
            if (is_file($rules_path)) {
                $rules = $this->read_page_cache_data_file($rules_path, 'apache_static_expiry_cleanup');
                if (is_string($rules)) {
                    $remaining = preg_replace('/^# BEGIN UltraCache Static Expiry\R.*?^# END UltraCache Static Expiry\R?/ms', '', $rules);
                    if ('' === trim($remaining)) { $deleted = $this->delete_page_cache_data_path($rules_path) && $deleted; }
                    elseif ($remaining !== $rules) { $deleted = $this->write_cache_variant_atomically($rules_path, $remaining) && $deleted; }
                } else { $deleted = false; }
            }
            $deleted = $this->update_cookie_static_router($alias_path, null, $this->get_settings(), '') && $deleted;
        }
        return $deleted;
    }

    private function get_page_cache_query_variant_limit()
    {
        $settings = $this->get_settings();
        $level = in_array((string) ($settings['cache_query_combination_level'] ?? '2'), array('1', '2', '3', '4', 'all'), true)
            ? (string) ($settings['cache_query_combination_level'] ?? '2')
            : '2';

        if ('all' !== $level) {
            $limit = 1;
            for ($i = 0, $depth = (int) $level; $i < $depth; $i++) {
                $limit *= 8;
            }
        } else {
            $allowlist = method_exists($this, 'get_query_allowlist') ? $this->get_query_allowlist($settings) : array();
            $depth = count($allowlist);
            $limit = 1;
            for ($i = 0; $i < $depth; $i++) {
                if ($limit > intdiv(PHP_INT_MAX, 8)) {
                    $limit = PHP_INT_MAX;
                    break;
                }
                $limit *= 8;
            }
        }

        /*
         * WPML parameter-mode language is a bounded structural dimension, not
         * an arbitrary user query variant. Reserve one complete generic variant
         * family per active language so valid translations cannot exhaust each
         * other's query-variant capacity. Directory/domain modes do not add a
         * query dimension and therefore keep the historical limit unchanged.
         */
        $wpml_multiplier = 1;
        if (method_exists($this, 'get_wpml_parameter_cache_contract')) {
            $wpml_contract = $this->get_wpml_parameter_cache_contract();
            if (!empty($wpml_contract['enabled']) && is_array($wpml_contract['languages'] ?? null)) {
                $wpml_multiplier = max(1, count(array_values(array_unique($wpml_contract['languages']))));
            }
        }

        if ($wpml_multiplier > 1) {
            if ($limit > intdiv(PHP_INT_MAX, $wpml_multiplier)) {
                return PHP_INT_MAX;
            }
            $limit *= $wpml_multiplier;
        }

        return max(1, $limit);
    }

    private function parse_page_cache_variant_file($file_path)
    {
        $file_path = wp_normalize_path((string) $file_path);
        if ('' === $file_path) {
            return array();
        }

        $basename = basename($file_path);
        if (1 !== preg_match('/^index-([a-f0-9]{32})\.html$/', $basename, $matches)) {
            return array();
        }

        $dir = wp_normalize_path(dirname($file_path));
        $cache_root = defined('ULTRACACHE_CACHE_DIR') ? ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR) : '';
        if ('' === $cache_root || '' === $dir || !ultracache_path_is_within_root($dir, $cache_root)) {
            return array();
        }

        return array(
            'file' => $file_path,
            'dir' => $dir,
            'bucket' => 'html',
            'hash' => (string) $matches[1],
        );
    }

    private function get_page_cache_mutation_lock_name($file_path)
    {
        $directory = wp_normalize_path(dirname((string) $file_path));
        $directory = preg_replace('~/[.]cookie-[a-f0-9]{64}$~', '', $directory);
        return 'page-cache-family-' . md5($directory);
    }

    /** Share the existing publication owner for short SQL/native state mutations. */
    public function acquire_storage_publication_owner()
    {
        if (false===Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            return new WP_Error('ultracache_storage_retired','This request belongs to removed or replaced storage.');
        }
        $owner=null;
        if (empty($this->runtime_publication_barriers['purge-all'])) {
            $owner=$this->acquire_page_cache_publication_reader('storage-publication');
            if (!is_resource($owner)) { return new WP_Error($this->page_cache_publication_retired ? 'cache_publication_retired' : 'ultracache_storage_publication_owner',
                $this->get_last_cache_write_error()['message'] ?? 'Cache publication ownership is unavailable.', array('stage' => 'publication-admission')); }
        }
        if (false===Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            if (is_resource($owner)) { flock($owner,LOCK_UN);fclose($owner); }
            return new WP_Error('ultracache_storage_retired','This request belongs to removed or replaced storage.');
        }
        return $owner;
    }

    public function with_fragment_publication_owner(callable $operation)
    {
        $owner = $this->acquire_page_cache_publication_reader('fragment-cache-publication');
        if (!is_resource($owner)) { return false; }
        $owner_id = (int) $owner;
        try { return $operation(); }
        finally { flock($owner, LOCK_UN); fclose($owner); unset($this->runtime_publication_readers[$owner_id]); }
    }

    private function has_page_cache_publication_readers()
    {
        foreach ($this->runtime_publication_readers as $id => $handle) {
            if (!is_resource($handle)) { unset($this->runtime_publication_readers[$id]); }
        }
        return !empty($this->runtime_publication_readers);
    }

    /** Let a pending purge drain its existing readers instead of admitting more. */
    private function acquire_page_cache_publication_reader($context, $read_only = false)
    {
        if ($this->page_cache_publication_retired) {
            $this->last_cache_write_error = array('code' => 'cache_purge_in_progress',
                'message' => 'This request\'s cache publication work was retired by Purge All.');
            return false;
        }
        $admission = null; $busy = false;
        if (!$this->has_page_cache_publication_readers()) {
            // Reuse the actual purge owner. Do not wait here while a caller may
            // hold collector-operation ownership that the purge must also drain.
            $admission = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('purge-all'),
                LOCK_SH | LOCK_NB, $busy, 0, 'publication-admission');
            if (!is_resource($admission)) {
                if ($busy && !$read_only) {
                    // Retire this request's producer once. Its catch/shutdown
                    // paths must not start another subsystem or publication.
                    $this->page_cache_publication_retired = true;
                    $this->page_cache_render_aborted_by_purge = true;
                    $this->collector_pending_dispatch = array();
                    $this->collector_pending_session_dispatch = array();
                    $this->set_cache_write_error('cache_purge_in_progress',
                        'Purge All retired this request\'s cache publication work.', array('stage' => $context, 'severity' => 'info'));
                }
                return false;
            }
        }
        try {
            $handle = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('page-cache-publication'),
                LOCK_SH, $busy, 0, $context);
            if (is_resource($handle)) { $this->runtime_publication_readers[(int) $handle] = $handle; }
            return $handle;
        } finally {
            if (is_resource($admission)) { flock($admission, LOCK_UN); fclose($admission); }
        }
    }

    /**
     * Serialize mutations of one URL directory; immutable CSS readers share it.
     * Shared ownership of the publication barrier lets independent pages proceed;
     * a purge owns that same barrier exclusively until its metadata work finishes.
     */
    private function acquire_page_cache_variant_family_lock($file_path, $read_only = false)
    {
        $name = $this->get_page_cache_mutation_lock_name($file_path);
        $result = array('required' => true, 'acquired' => false, 'name' => $name, 'token' => '');
        if (isset($this->page_cache_mutation_locks[$name])) {
            $this->page_cache_mutation_locks[$name]['depth']++;
            $result['acquired'] = true;
            return $result;
        }

        $barrier = false;
        if (empty($this->runtime_publication_barriers['purge-all'])) {
            $barrier = $this->acquire_page_cache_publication_reader($read_only ? 'css-manifest-read' : 'page-publication', $read_only);
            if (!$barrier) {
                return array_merge($result, $this->get_last_cache_write_error());
            }
        }

        $path = $this->get_runtime_lock_file($name);
        // This file stays at a stable path: unlinking it would split queued owners.
        // CSS selection/node reads must not serialize independent visitors.
        // Writers and cleanup still own this same stable mutex exclusively.
        // Read-only callers release their snapshot before any mutation.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native family snapshot/mutation critical section.
        $family_busy = false;
        $handle = $this->acquire_runtime_lock_handle($path, $read_only ? LOCK_SH : LOCK_EX, $family_busy, 0, 'page-family-mutation');
        if (!$handle) {
            $failure = $this->get_last_cache_write_error();
            if ($barrier) { @flock($barrier, LOCK_UN); @fclose($barrier); }
            return array_merge($result, $failure);
        }
        $this->page_cache_mutation_locks[$name] = array('handle' => $handle, 'barrier' => $barrier, 'depth' => 1);
        $result['acquired'] = true;
        return $result;
    }

    private function release_page_cache_variant_family_lock(array $lock)
    {
        $name = (string) ($lock['name'] ?? '');
        if (empty($lock['acquired']) || !isset($this->page_cache_mutation_locks[$name])) { return; }
        if (--$this->page_cache_mutation_locks[$name]['depth'] > 0) { return; }
        $owner = $this->page_cache_mutation_locks[$name];
        unset($this->page_cache_mutation_locks[$name]);
        @flock($owner['handle'], LOCK_UN); @fclose($owner['handle']);
        if ($owner['barrier']) { @flock($owner['barrier'], LOCK_UN); @fclose($owner['barrier']); }
    }

    private function page_cache_variant_hash_exists($dir, $hash)
    {
        $dir = wp_normalize_path((string) $dir); $hash = strtolower((string) $hash);
        if ('' === $dir || 1 !== preg_match('/^[a-f0-9]{32}$/', $hash)) { return false; }
        $file = trailingslashit($dir) . 'index-' . $hash . '.html';
        clearstatcache(true, $file);
        return file_exists($file) || is_link($file);
    }

    private function count_page_cache_query_variant_hashes($dir, $canonical_hash, $stop_at, &$inventory_error = null)
    {
        $dir = wp_normalize_path((string) $dir);
        $canonical_hash = strtolower((string) $canonical_hash);
        $stop_at = max(1, (int) $stop_at);
        $entries = $this->scan_page_cache_data_directory($dir, 'query_variant_inventory', $inventory_error);
        if (!is_array($entries)) { return false; }
        $hashes = array();
        foreach ($entries as $entry) {
            if (1 !== preg_match('/^index-([a-f0-9]{32})\.html$/', $entry, $match)) { continue; }
            $hash = strtolower((string) $match[1]);
            if ('' !== $canonical_hash && $hash === $canonical_hash) { continue; }
            $hashes[$hash] = true;
            if (count($hashes) >= $stop_at) { return count($hashes); }
        }
        return count($hashes);
    }

    private function get_canonical_page_cache_hash_for_url($url)
    {
        $normalized = $this->normalize_url($url);
        if ('' === (string) $normalized) {
            return '';
        }

        $parts = wp_parse_url($normalized);
        if (empty($parts['host'])) {
            return '';
        }

        $scheme = !empty($parts['scheme']) ? strtolower((string) $parts['scheme']) : 'https';
        $host = strtolower((string) $parts['host']);
        $port = !empty($parts['port']) ? ':' . absint($parts['port']) : '';
        $path = isset($parts['path']) && '' !== (string) $parts['path'] ? (string) $parts['path'] : '/';
        $canonical_url = $scheme . '://' . $host . $port . $path;
        $canonical_file = $this->get_cache_path($canonical_url);
        $parsed = $this->parse_page_cache_variant_file($canonical_file);
        return !empty($parsed['hash']) ? (string) $parsed['hash'] : '';
    }

    private function ensure_page_cache_variant_family_capacity($file_path, $url = '')
    {
        $parsed = $this->parse_page_cache_variant_file($file_path);
        if (empty($parsed)) {
            return array('allowed' => true, 'hash' => '', 'familyExists' => false, 'queryVariant' => false);
        }

        $normalized = $this->normalize_url($url);
        $url_parts = '' !== (string) $normalized ? wp_parse_url($normalized) : array();
        $is_query_variant = !empty($url_parts['query']);
        $current_hash = (string) $parsed['hash'];

        // Canonical URLs do not consume query-variant capacity.
        if (!$is_query_variant) {
            return array(
                'allowed' => true,
                'hash' => $current_hash,
                'familyExists' => $this->page_cache_variant_hash_exists((string) $parsed['dir'], $current_hash),
                'queryVariant' => false,
            );
        }

        // Existing variants remain usable even after the family reaches its configured limit.
        if ($this->page_cache_variant_hash_exists((string) $parsed['dir'], $current_hash)) {
            return array(
                'allowed' => true,
                'hash' => $current_hash,
                'familyExists' => true,
                'queryVariant' => true,
                'familyCap' => $this->get_page_cache_query_variant_limit(),
            );
        }

        $cap = $this->get_page_cache_query_variant_limit();
        $canonical_hash = $this->get_canonical_page_cache_hash_for_url($normalized);
        $inventory_error = '';
        $family_count = $this->count_page_cache_query_variant_hashes((string) $parsed['dir'], $canonical_hash, $cap, $inventory_error);
        if (false === $family_count) {
            return array('allowed' => false, 'hash' => $current_hash, 'familyExists' => false, 'queryVariant' => true,
                'familyCap' => $cap, 'reason' => 'query_variant_inventory_failed', 'stage' => 'query-variant-inventory',
                'dir' => (string) $parsed['dir'], 'cause' => $inventory_error, 'detail' => $inventory_error);
        }
        if ($family_count >= $cap) {
            return array(
                'allowed' => false,
                'hash' => $current_hash,
                'familyExists' => false,
                'queryVariant' => true,
                'familyCount' => $family_count,
                'familyCap' => $cap,
                'capReached' => true,
                'reason' => 'query_variant_limit_reached',
            );
        }

        return array(
            'allowed' => true,
            'hash' => $current_hash,
            'familyExists' => false,
            'queryVariant' => true,
            'familyCount' => $family_count,
            'familyCap' => $cap,
        );
    }

    /** Read cache data in the same native namespace as its writer and snapshot reader. */
    private function read_page_cache_data_file($path, $context = '', &$native_error = null, $first_line = false)
    {
        $native_error = '';
        if (!ultracache_is_allowed_readable_path($path, $context)) {
            $native_error = 'Cache data is outside allowed readable paths.';
            return ultracache_filesystem_failure('page-cache native read blocked', array('path' => $path, 'context' => $context, 'stage' => 'path-validation', 'native_error' => $native_error));
        }
        $contents = $this->page_cache_file_operation(static function () use ($path, $first_line) {
            if (!$first_line) { return file_get_contents($path); }
            $handle = fopen($path, 'rb');
            if (!is_resource($handle)) { return false; }
            try { $line = fgets($handle); return false === $line && feof($handle) ? '' : $line; }
            finally { fclose($handle); }
        }, $native_error);
        if (is_string($contents)) { return $contents; }
        $observation_error = '';
        if ($this->page_cache_data_path_is_absent($path, $observation_error)) { $native_error = ''; return false; }
        return ultracache_filesystem_failure('page-cache native read failed', array('path' => $path, 'context' => $context,
            'stage' => 'file-read', 'native_error' => $native_error, 'observation_error' => $observation_error));
    }

    private function page_cache_data_file_mtime($path, $context = '')
    {
        if (!ultracache_is_allowed_readable_path($path, $context)) {
            return ultracache_filesystem_failure('page-cache native timestamp blocked', array('path' => $path, 'context' => $context, 'stage' => 'path-validation'));
        }
        $native_error = '';
        $mtime = $this->page_cache_file_operation(static fn() => filemtime($path), $native_error);
        if (false !== $mtime) { return $mtime; }
        $observation_error = '';
        if ($this->page_cache_data_path_is_absent($path, $observation_error)) { return false; }
        return ultracache_filesystem_failure('page-cache native timestamp failed', array('path' => $path, 'context' => $context,
            'stage' => 'file-timestamp', 'native_error' => $native_error, 'observation_error' => $observation_error));
    }

    /** A failed removal is optional only after a successful native parent observation. */
    private function page_cache_data_path_is_absent($path, &$observation_error)
    {
        $observation_error = ''; $child = rtrim((string) $path, '/\\');
        while ('' !== $child && dirname($child) !== $child) {
            $parent = dirname($child); $cause = '';
            $entries = $this->page_cache_file_operation(static fn() => scandir($parent, SCANDIR_SORT_NONE), $cause);
            if (is_array($entries)) { return !in_array(basename($child), $entries, true); }
            $observation_error .= ('' === $observation_error ? '' : ' | ') . $cause;
            $child = $parent;
        }
        return false;
    }

    private function delete_page_cache_data_path($path, $directory = false, $context = '')
    {
        $path = rtrim((string) $path, '/\\');
        // Unlink acts on the directory entry, never its symlink target. Validate
        // that entry's parent rather than following the target outside the cache.
        $link = is_link($path);
        $boundary = $link ? dirname($path) : $path;
        if (!ultracache_is_allowed_destructive_path($boundary, $context)) {
            return ultracache_filesystem_failure('page-cache removal path blocked', array('path' => $path, 'context' => $context, 'stage' => 'path-validation'));
        }
        // Clear already owns the URL family or global publication barrier.
        // Keep actual render inputs before unlinking their last publication,
        // including files whose earlier observation write did not succeed.
        // This is ordinary deletion lifecycle, not a one-version migration.
        if (!$directory && !$link && preg_match('/\Aindex-[a-f0-9]{32}[.]html\z/D', basename($path))
            && null !== $this->public_cookie_family_path($path) && is_file($path)) {
            $metadata = ultracache_page_cache_read_metadata($path);
            if (is_array($metadata['public_cookies'] ?? null)) {
                $this->remember_public_cookie_context($path, $metadata['public_cookies'], '');
            }
        }
        $directory = $directory && !$link; $cause = '';
        $removed = $this->page_cache_file_operation($directory ? static fn() => rmdir($path) : static fn() => unlink($path), $cause);
        clearstatcache(true, $path);
        if ($removed) { return true; }
        $observation_error = '';
        if ($this->page_cache_data_path_is_absent($path, $observation_error)) { return true; }
        return ultracache_filesystem_failure('page-cache native removal failed', array('path' => $path, 'context' => $context,
            'stage' => $directory ? 'directory-remove' : 'file-delete', 'native_error' => $cause, 'observation_error' => $observation_error));
    }

    private function scan_page_cache_data_directory($dir, $context, &$cause = null)
    {
        $cause = '';
        if (!ultracache_is_allowed_destructive_path($dir, $context)) {
            $cause = 'Cache directory is outside allowed destructive paths.';
            return ultracache_filesystem_failure('page-cache enumeration path blocked', array('dir' => $dir, 'context' => $context, 'stage' => 'path-validation', 'native_error' => $cause));
        }
        $entries = $this->page_cache_file_operation(static fn() => scandir($dir, SCANDIR_SORT_NONE), $cause);
        if (is_array($entries)) { return $entries; }
        $observation_error = '';
        if ($this->page_cache_data_path_is_absent($dir, $observation_error)) { $cause = ''; return array(); }
        return ultracache_filesystem_failure('page-cache native enumeration failed', array('dir' => $dir, 'context' => $context,
            'stage' => 'directory-enumerate', 'native_error' => $cause, 'observation_error' => $observation_error));
    }

    /** File-cache data shares the native namespace used by the early snapshot reader. */
    private function page_cache_file_operation(callable $operation, &$native_error)
    {
        $native_error = '';
        set_error_handler(static function ($severity, $message) use (&$native_error) {
            $native_error .= ('' === $native_error ? '' : ' | ') . (string) $message;
            return true;
        });
        try { return $operation(); }
        catch (\Throwable $error) { $native_error .= ('' === $native_error ? '' : ' | ') . $error->getMessage(); return false; }
        finally { restore_error_handler(); }
    }

    private function ensure_page_cache_data_directory($dir, &$cause)
    {
        $cause = '';
        if (is_dir($dir)) { return true; }
        if (!ultracache_is_allowed_writable_path($dir)) { $cause = 'Cache directory is outside allowed writable paths.'; return false; }
        return $this->page_cache_file_operation(static fn() => wp_mkdir_p($dir), $cause) || is_dir($dir);
    }

    private function write_cache_variant_atomically($path, $contents, $renew_freshness = false, $preserve_mtime = null)
    {
        return $this->with_cache_file_publication_owner($path,
            fn() => $this->write_owned_cache_variant_atomically($path, $contents, $renew_freshness, $preserve_mtime));
    }

    /** Fence only the actual file publication, never network/optimization work. */
    private function with_cache_file_publication_owner($path, callable $operation)
    {
        $owner = null;
        if (empty($this->runtime_publication_barriers['purge-all']) && !$this->has_page_cache_publication_readers()) {
            $owner = $this->acquire_page_cache_publication_reader('cache-file-publication');
            if (!is_resource($owner)) { return false; }
        }
        try {
            if (empty($this->runtime_publication_barriers['purge-all'])) {
                $this->require_current_collector_publication();
                if (is_array($this->page_cache_source) && !$this->page_cache_source_is_current($this->page_cache_source, $path)) { return false; }
            }
            return $operation();
        } finally {
            if (is_resource($owner)) {
                $id = (int) $owner; flock($owner, LOCK_UN); fclose($owner); unset($this->runtime_publication_readers[$id]);
            }
        }
    }

    private function write_owned_cache_variant_atomically($path, $contents, $renew_freshness = false, $preserve_mtime = null)
    {
        $path = (string) $path;
        $streamed = is_iterable($contents);
        if (!$streamed) { $contents = (string) $contents; }
        $this->reset_atomic_write_error();
        if (!$streamed && !$renew_freshness && is_readable($path)
            && ultracache_is_allowed_readable_path($path, 'atomic_write_compare_contents')) {
            $comparison_error = '';
            $size = $this->page_cache_file_operation(static fn() => filesize($path), $comparison_error);
            if (false !== $size && (int) $size === strlen($contents)) {
                $existing = $this->page_cache_file_operation(static fn() => hash_file('sha256', $path), $comparison_error);
                if (is_string($existing) && hash_equals($existing, hash('sha256', $contents))) {
                    $this->set_atomic_write_error('unchanged', 'Atomic write skipped because the existing cache representation is identical.', array('path' => $path));
                    return true;
                }
            }
        }
        if (!ultracache_is_allowed_writable_path($path)
            || in_array(strtolower((string) pathinfo($path, PATHINFO_EXTENSION)), array('php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'inc'), true)) {
            $this->set_atomic_write_error('atomic_path_blocked', 'Cache publication path is outside the allowed data-file boundary.', array('path' => $path, 'stage' => 'path-validation'));
            return false;
        }
        $dir = dirname($path); $directory_error = '';
        if (!$this->ensure_page_cache_data_directory($dir, $directory_error)) {
            $this->set_atomic_write_error('atomic_mkdir_failed', 'Could not create native cache directory for atomic write.', array('path' => $path, 'dir' => $dir, 'stage' => 'directory-create', 'cause' => $directory_error));
            return false;
        }
        $tmp = $path . '.tmp-' . uniqid('', true);
        if (!ultracache_is_allowed_writable_path($tmp)) {
            $this->set_atomic_write_error('atomic_path_blocked', 'Temporary cache path is outside allowed writable paths.', array('path' => $path, 'tmp' => $tmp, 'stage' => 'temporary-path'));
            return false;
        }
        $handle = null; $created = false; $published = false; $native_error = '';
        try {
            // Exclusive creation protects any pre-existing leaf without a
            // separate approval probe or a lock on this invocation's own file.
            $handle = $this->page_cache_file_operation(static fn() => fopen($tmp, 'xb'), $native_error);
            if (!is_resource($handle)) {
                $this->set_atomic_write_error('atomic_tmp_open_failed', 'Could not create temporary native cache file.', array('path' => $path, 'tmp' => $tmp, 'stage' => 'temporary-open', 'native_error' => $native_error));
                return false;
            }
            $created = true; $mode_error = '';
            if (!$this->page_cache_file_operation(static fn() => chmod($tmp, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644), $mode_error)) {
                ultracache_filesystem_failure('page-cache temporary permissions failed', array('path' => $tmp, 'context' => 'page-cache native publication', 'stage' => 'permissions', 'native_error' => $mode_error));
            }
            foreach ($streamed ? $contents : array($contents) as $part) {
                if (!is_string($part)) { throw new RuntimeException('Cache publication yielded a non-string chunk.'); }
                $length = strlen($part); $written = 0;
                while ($written < $length) {
                    $chunk = $this->page_cache_file_operation(static fn() => fwrite($handle, substr($part, $written)), $native_error);
                    if (false === $chunk || 0 === $chunk) {
                        $this->set_atomic_write_error('atomic_tmp_incomplete', 'Could not write the complete temporary native cache file.', array('path' => $path, 'tmp' => $tmp, 'stage' => 'temporary-write', 'written' => $written, 'expected' => $length, 'native_error' => $native_error));
                        return false;
                    }
                    $written += $chunk;
                }
            }
            if (!$this->page_cache_file_operation(static fn() => fflush($handle), $native_error)) {
                $this->set_atomic_write_error('atomic_tmp_flush_failed', 'Could not flush temporary native cache file.', array('path' => $path, 'tmp' => $tmp, 'stage' => 'temporary-flush', 'native_error' => $native_error));
                return false;
            }
            $closed = $this->page_cache_file_operation(static fn() => fclose($handle), $native_error); $handle = null;
            if (!$closed) {
                $this->set_atomic_write_error('atomic_tmp_close_failed', 'Could not close temporary native cache file.', array('path' => $path, 'tmp' => $tmp, 'stage' => 'temporary-close', 'native_error' => $native_error));
                return false;
            }
            if (null !== $preserve_mtime && !$this->page_cache_file_operation(static fn() => touch($tmp, (int) $preserve_mtime), $native_error)) {
                $this->set_atomic_write_error('atomic_timestamp_failed', 'Could not retain the original publication freshness.', array('path' => $path, 'stage' => 'temporary-timestamp', 'native_error' => $native_error));
                return false;
            }
            if (!$this->page_cache_file_operation(static fn() => rename($tmp, $path), $native_error)) {
                $this->set_atomic_write_error('atomic_rename_failed', 'Could not publish temporary native cache file.', array('path' => $path, 'tmp' => $tmp, 'stage' => 'publish', 'native_error' => $native_error));
                return false;
            }
            $published = true;
            clearstatcache(true, $tmp); clearstatcache(true, $path);
            $this->set_atomic_write_error('ok', 'Atomic write completed.', array('path' => $path));
            return true;
        } catch (Throwable $failure) {
            $this->set_atomic_write_error('atomic_content_failed', 'Cache content could not be prepared for atomic publication.', array('path' => $path, 'stage' => 'content', 'cause' => $failure->getMessage()));
            return false;
        } finally {
            if (is_resource($handle)) { $this->page_cache_file_operation(static fn() => fclose($handle), $native_error); }
            if ($created && !$published) {
                $cleanup_error = '';
                if (!$this->page_cache_file_operation(static fn() => unlink($tmp), $cleanup_error)) {
                    $listing_error = '';
                    $entries = $this->page_cache_file_operation(static fn() => scandir($dir), $listing_error);
                    if (!is_array($entries) || in_array(basename($tmp), $entries, true)) {
                        ultracache_filesystem_failure('page-cache temporary cleanup failed', array('path' => $tmp, 'context' => 'page-cache native publication', 'stage' => 'temporary-cleanup', 'native_error' => $cleanup_error, 'listing_error' => $listing_error));
                    }
                }
            }
        }
    }

    private function normalize_path_value($path)
    {
        $path = '/' . ltrim((string) $path, '/');
        return '/' === $path ? '/' : trailingslashit(rtrim($path, '/'));
    }

    private function matches_path_rule($path, $rule)
    {
        $path = $this->normalize_path_value($path);
        $rule = trim((string) $rule);
        if ('' === $rule) {
            return false;
        }

        $wildcard = '*' === substr($rule, -1);
        if ($wildcard) {
            $rule = substr($rule, 0, -1);
        }

        $rule = $this->normalize_path_value($rule);
        if ('/' === $rule) {
            return $wildcard || '/' === $path;
        }

        if ($path === $rule) {
            return true;
        }

        return 0 === strpos($path, $rule);
    }

    private function path_matches_any_rule($path, array $rules)
    {
        foreach ($rules as $rule) {
            if ($this->matches_path_rule($path, $rule)) {
                return true;
            }
        }

        return false;
    }

    private function get_runtime_lock_file($name)
    {
        $safe = preg_replace('/[^a-z0-9_-]/', '-', strtolower((string) $name));
        $safe = trim((string) $safe, '-');
        if ('' === $safe) {
            $safe = 'runtime';
        }

        $dir = trailingslashit(ULTRACACHE_CACHE_DIR) . 'locks/';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        return $dir . $safe . '.lock';
    }

    /** Remove unreferenced encoding objects under the existing canonical writer ownership. */
    private function delete_page_cache_encoding_objects($file, array $keep = array())
    {
        $entries = $this->scan_page_cache_data_directory(dirname($file), 'page_cache_encoding_cleanup');
        if (!is_array($entries)) { return false; }
        $deleted = true;
        $pattern = '/\A' . preg_quote(basename($file), '/') . '\.([a-f0-9]{64})\.(gz|br)\z/';
        foreach ($entries as $entry) {
            if (!preg_match($pattern, $entry, $match) || ($keep[$match[2]] ?? '') === $match[1]) { continue; }
            if (!$this->delete_page_cache_data_path(dirname($file) . '/' . $entry)) { $deleted = false; }
        }
        return $deleted;
    }

    /** Date metadata is optional: its failure cannot retract already published HTML. */
    private function record_cached_html_date_failure($file, $url, $detail = '')
    {
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('cache_storage', 'last_modified_write_failed',
                    'HTML cache stored; Last-Modified metadata could not be written.', array(
                        'file' => $file, 'stage' => 'last-modified-commit', 'url' => $url,
                        'detail' => '' !== $detail ? $detail : wp_json_encode($this->get_last_atomic_write_error())));
            }
        } catch (Throwable $error) { unset($error); }
    }

    /** Real publication failures remain visible; diagnostic storage cannot veto HTML. */
    private function record_page_cache_publication_failure($file, $stage, $url = '', $detail = '')
    {
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('cache_storage', 'page_cache_publication_failed',
                    'Page-cache publication failed at ' . $stage . '.', array(
                        'file' => $file, 'stage' => $stage, 'url' => $url,
                        'detail' => '' !== $detail ? $detail : wp_json_encode($this->get_last_atomic_write_error())));
            }
        } catch (Throwable $error) { unset($error); }
    }


    private function delete_cache_variants($file)
    {
        $lock = $this->acquire_page_cache_variant_family_lock($file);
        if (empty($lock['acquired'])) {
            $this->set_cache_write_error((string) ($lock['code'] ?? 'cache_mutation_lock_failed'),
                (string) ($lock['message'] ?? 'Could not acquire page-cache deletion ownership.'), array('file' => $file, 'action' => 'delete'));
            return false;
        }
        try {
            $deleted = $this->delete_page_cache_encoding_objects($file);
            $deleted = $this->delete_apache_static_html_aliases_for_cache_file($file) && $deleted;

            foreach (array($file, $file . '.gz', $file . '.br', $file . '.fresh', $file . '.esi', $file . '.lsesi', $file . '.lstags') as $variant) {
                if (!$this->delete_page_cache_data_path($variant, false, 'page_cache_variant_delete')) { $deleted = false; }
            }

            if ($deleted && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'mark_cache_asset_refs_inactive_for_cache_file')) {
                Ultra_Cache_WP::mark_cache_asset_refs_inactive_for_cache_file($file);
            }
            return $deleted;
        } finally { $this->release_page_cache_variant_family_lock($lock); }
    }

    public function get_cache_path($url, $public_cookies = null)
    {
        $normalized = $this->normalize_url($url);
        if (empty($normalized)) {
            return '';
        }

        $parts = wp_parse_url($normalized);
        $host = function_exists('ultracache_normalize_cache_host_segment')
            ? ultracache_normalize_cache_host_segment((string) ($parts['host'] ?? ''))
            : 'site';
        $path = isset($parts['path']) ? trim((string) $parts['path'], '/') : '';
        $path = preg_replace('#[^A-Za-z0-9/_-]#', '-', $path);
        $path = trim((string) $path, '/');
        if ('' === $path) {
            $path = 'index';
        }
        if (!empty($parts['query'])) {
            // Query quotas/locks must belong to the canonical URL, not its lossy
            // human-readable folder (/a.b/ and /a-b/ otherwise share a quota).
            $path .= '/.query-family-' . md5(preg_replace('/\?.*$/', '', $normalized));
        }

        $rules = (array) ($this->get_settings()['cookie_policy_rules'] ?? array());
        if (ultracache_page_cache_has_cookie_variants($rules)) {
            if (null === $public_cookies) {
                // Administrative/background URL work uses the anonymous source,
                // never the dashboard operator's browser cookie jar.
                $administrative = (defined('WP_CLI') && WP_CLI) || (defined('REST_REQUEST') && REST_REQUEST) || is_admin();
                $public_cookies = $administrative ? array() : ultracache_page_cache_public_cookie_values($rules,
                    (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
            }
            $path .= '/.cookie-' . ultracache_page_cache_cookie_variant_key($public_cookies);
        }

        $hash = md5($normalized);
        $base_dir = trailingslashit(ULTRACACHE_CACHE_DIR) . $host . '/' . $path;

        return trailingslashit($base_dir) . 'index-' . $hash . '.html';
    }

    /**
     * Verify the canonical publication for this URL's real cookie context.
     *
     * @param string $url Local public URL.
     * @return array
     */
    public function get_warmed_html_state($url)
    {
        if (Ultra_Cache_Public_Variants::requires_resolution((array) ($this->get_settings()['cookie_policy_rules'] ?? array()))) {
            // Administrative inspection has no visitor currency. Reuse exact
            // URL publication families; do not combine buckets from different
            // public contexts or inspect the dashboard operator's cookies.
            $families = array();
            foreach ($this->get_cache_paths_for_url($url) as $file) {
                $families[dirname($file)][$this->infer_html_representation_from_cache_path($file)] = $file;
            }
            $best = null;
            foreach ($families as $files) {
                $state = $this->get_frontend_visit_cache_satisfaction($url, $files);
                if ($state['htmlComplete']) { return $state; }
                if (null === $best || count($state['cachedBuckets']) > count($best['cachedBuckets'])) { $best = $state; }
            }
            if (null !== $best) { return $best; }
        }
        return $this->get_frontend_visit_cache_satisfaction($url);
    }

    private function get_frontend_visit_cache_satisfaction($url, array $files_by_bucket = array())
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url) {
            return array('htmlComplete' => false, 'requiredBuckets' => array(), 'cachedBuckets' => array(), 'files' => array());
        }

        $settings = $this->get_settings();
        $required_buckets = array('html');

        $cached_buckets = array();
        $files = array();
        $fresh_seconds = max(60, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS);
        foreach ($required_buckets as $bucket) {
            $file = $files_by_bucket ? ($files_by_bucket[$bucket] ?? '') : $this->get_cache_path($url);
            if ('' === (string) $file) {
                continue;
            }
            clearstatcache(true, $file);
            $mtime = $this->get_page_cache_freshness_mtime($file);
            if (is_readable($file) && filesize($file) > 0 && $mtime && max(0, time() - $mtime) <= $fresh_seconds) {
                $publication = ultracache_page_cache_read_metadata($file);
                if (isset($publication['processing']) && 'done' !== ($publication['processing']['state'] ?? '')) { continue; }
                $cached_buckets[] = $bucket;
                $files[] = $file;
            }
        }

        return array(
            'htmlComplete' => count($cached_buckets) === count($required_buckets),
            'requiredBuckets' => $required_buckets,
            'cachedBuckets' => $cached_buckets,
            'files' => $files,
        );
    }

    private function get_cache_paths_for_url($url)
    {
        $file = $this->get_cache_path($url);
        if (!$file) { return array(); }
        $files = array($file);
        // URL invalidation owns every actual public cookie context.
        if (preg_match('~[/\\\\][.]cookie-[a-f0-9]{64}$~', dirname($file))) {
            foreach (glob(dirname(dirname($file)) . '/.cookie-*/' . basename($file)) ?: array() as $variant_file) {
                if (preg_match('~[/\\\\][.]cookie-[a-f0-9]{64}$~', dirname($variant_file))) { $files[] = $variant_file; }
            }
        }
        return array_values(array_unique($files));
    }

    private function infer_html_representation_from_cache_path($path)
    {
        return preg_match('/\Aindex-[a-f0-9]{32}[.]html\z/D', basename((string) $path)) ? 'html' : '';
    }
}
