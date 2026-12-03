<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Cache_Decision_Trait
{
        private $session_bound_nonce_actions = array();

        /** Observe the real nonce identity without changing the token or session. */
        public function record_session_bound_nonce_identity($uid, $action)
        {
            if (!empty($uid) && !is_user_logged_in()) {
                $this->session_bound_nonce_actions[(string) $action] = true;
            }
            return $uid;
        }

        /** Only a nonce retained in the public body prevents sharing that body. */
        private function get_session_bound_nonce_action($html)
        {
            foreach (array_keys($this->session_bound_nonce_actions) as $action) {
                if (false !== strpos($html, wp_create_nonce($action))) {
                    return sanitize_key($action);
                }
            }
            return '';
        }

        private function get_dynamic_query_args()
        {
            $args = array(
                'add-to-cart',
                'wc-ajax',
                'remove_item',
                'undo_item',
                'apply_coupon',
                'remove_coupon',
                'order_again',
            );

            if (function_exists('ultracache_get_woocommerce_dynamic_query_keys')) {
                $args = array_merge($args, ultracache_get_woocommerce_dynamic_query_keys());
            }

            $normalized = array();
            foreach ($args as $arg) {
                $arg = function_exists('ultracache_normalize_query_policy_key')
                    ? ultracache_normalize_query_policy_key($arg)
                    : sanitize_key((string) $arg);
                if ('' !== $arg) {
                    $normalized[$arg] = $arg;
                }
            }

            return array_values($normalized);
        }

        private function get_hard_security_excluded_paths()
        {
            $paths = array(
                function_exists('ultracache_wordpress_admin_public_path') ? ultracache_wordpress_admin_public_path() : '',
                '/wp-login.php',
                '/wp-json/',
                '/xmlrpc.php',
                '/wp-cron.php',
                '/wp-comments-post.php',
                '/wc-api/',
                '/ultracache-varnishtest/',
            );

            $settings = $this->get_settings();
            if (!empty($settings['woo_safe_mode']) && function_exists('ultracache_get_woocommerce_dynamic_paths')) {
                $paths = array_merge($paths, ultracache_get_woocommerce_dynamic_paths());
            }

            return array_values(array_unique(array_filter($paths)));
        }

        private function merge_hard_security_excluded_paths(array $excluded_paths)
        {
            return array_values(array_unique(array_merge($excluded_paths, $this->get_hard_security_excluded_paths())));
        }

        private function get_response_cookie_cache_policy(array $cookie_names, array $settings)
        {
            return function_exists('ultracache_response_cookie_cache_policy')
                ? ultracache_response_cookie_cache_policy($cookie_names, $settings)
                : array(
                    'decision' => 'reject',
                    'reason' => 'response-cookie-policy-unavailable',
                    'matchedCookies' => array_values($cookie_names),
                    'knownSafe' => false,
                );
        }

        private function cookie_name_matches_pattern($cookie_name, $pattern)
        {
            return function_exists('ultracache_cookie_name_matches_pattern')
                && ultracache_cookie_name_matches_pattern($cookie_name, $pattern);
        }

        private function cookie_name_matches_any_pattern($cookie_name, array $patterns)
        {
            return function_exists('ultracache_cookie_name_matches_any_pattern')
                && ultracache_cookie_name_matches_any_pattern($cookie_name, $patterns);
        }

        /** Whether one incoming cookie is part of the WooCommerce LiteSpeed ESI shared-parent contract. */
        private function is_litespeed_woocommerce_esi_session_cookie_name($cookie_name)
        {
            $cookie_name = strtolower(trim((string) $cookie_name));
            if ('' === $cookie_name) {
                return false;
            }

            return in_array($cookie_name, array('woocommerce_items_in_cart', 'woocommerce_cart_hash'), true)
                || 0 === strpos($cookie_name, 'wp_woocommerce_session_');
        }

        /**
         * Whether the managed LiteSpeed rules routed this request into the Woo ESI vary bucket.
         *
         * The marker is emitted by the UltraCache-managed .htaccess block. Requiring it
         * prevents PHP from relaxing Woo session-cookie bypass when the server-side vary
         * contract is absent, stale, or not active for this request.
         */
        private function is_litespeed_woocommerce_esi_request_bucket_marked()
        {
            foreach (array(
                'ULTRACACHE_LSCACHE_WOO_ESI',
                'REDIRECT_ULTRACACHE_LSCACHE_WOO_ESI',
                'REDIRECT_REDIRECT_ULTRACACHE_LSCACHE_WOO_ESI',
            ) as $key) {
                if ('1' === trim((string) ultracache_server_value($key))) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Whether Woo session cookies may provision a verified native LiteSpeed ESI parent.
         *
         * This is a read-only runtime predicate. It performs no server detection and no
         * managed-rule writes; persisted LiteSpeed ESI capability remains authoritative.
         */
        private function can_provision_litespeed_woocommerce_esi_shared_parent(array $settings)
        {
            if (!$this->is_litespeed_woocommerce_esi_request_bucket_marked()) {
                return false;
            }

            if (!method_exists($this, 'is_litespeed_html_cache_enabled') || !$this->is_litespeed_html_cache_enabled($settings)) {
                return false;
            }

            if (!function_exists('ultracache_litespeed_esi_is_configured') || !ultracache_litespeed_esi_is_configured()) {
                return false;
            }

            return class_exists('WooCommerce') || function_exists('WC');
        }

        private function get_internal_control_query_args()
        {
            return array(
                'ultracache_revalidate',
                'ultracache_rt',
                'ultracache_rv',
                'ultracache_store_profile',
                'ultracache_callback_profile',
                'ultracache_store_profile_verbose',
                'ultracache_store_profile_verbose_settings',
                'ultracache_profile_bypass',
                'ultracache_profile_run',
                'ultracache_runtime_js_scan',
                'ultracache_runtime_js_scan_id',
                'ultracache_runtime_js_scan_token',
                'ultracache_runtime_js_scan_nonce',
                'ultracache_runtime_js_scan_mode',
                'ultracache_runtime_js_scan_context',
            );
        }

        private function query_contains_internal_control_keys($query)
        {
            if ('' === (string) $query) {
                return false;
            }

            parse_str((string) $query, $query_vars);
            if (empty($query_vars) || !is_array($query_vars)) {
                return false;
            }

            $lookup = array_fill_keys($this->get_internal_control_query_args(), true);
            foreach (array_keys($query_vars) as $query_key) {
                $normalized_key = (string) $query_key;
                if (isset($lookup[$normalized_key])) {
                    return true;
                }
            }

            return false;
        }

        private function request_has_internal_control_markers($query = '')
        {
            if ($this->query_contains_internal_control_keys($query)) {
                return true;
            }

            $headers = array(
                'HTTP_X_ULTRACACHE_DELIVERY_PHASE',
                'HTTP_X_ULTRACACHE_DELIVERY_MANIFEST',
                'HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION',
                'HTTP_X_ULTRACACHE_REVALIDATE',
                'HTTP_X_ULTRACACHE_RUNTIME_TOKEN',
                'HTTP_X_ULTRACACHE_TOKEN',
                'HTTP_X_ULTRACACHE_PROFILE_BYPASS',
                'HTTP_X_ULTRACACHE_STORE_PROFILE',
                'HTTP_X_ULTRACACHE_STORE_PROFILE_VERBOSE',
                'HTTP_X_ULTRACACHE_STORE_PROFILE_VERBOSE_SETTINGS',
                'HTTP_X_ULTRACACHE_CALLBACK_PROFILE',
            );
            foreach ($headers as $header) {
                if (Ultra_Cache_Varnish_Public_Selection::is_request()
                    && in_array($header, array('HTTP_X_ULTRACACHE_DELIVERY_PHASE', 'HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'), true)) { continue; }
                if ('' !== trim((string) ultracache_server_value($header))) {
                    return true;
                }
            }

            return false;
        }

        private function has_invalid_internal_control_request($query = '')
        {
            if (!$this->request_has_internal_control_markers($query)) {
                return false;
            }

            if ($this->is_internal_revalidate_request() || $this->is_profile_bypass_request()) {
                return false;
            }

            // Authenticated warm and CSS loopbacks carry the runtime-control
            // token without pretending to be revalidation/profile requests.
            // Treat the existing context-specific contract as authoritative.
            if (function_exists('ultracache_is_authenticated_internal_request')) {
                if (
                    ultracache_is_authenticated_internal_request('warm') ||
                    ultracache_is_authenticated_internal_request('css')
                ) {
                    return false;
                }
            }

            if (function_exists('ultracache_request_profiler_enabled') && ultracache_request_profiler_enabled()) {
                return false;
            }

            return true;
        }

        private function normalize_configured_excluded_query_args(array $excluded_query_args)
        {
            if (function_exists('ultracache_build_query_cache_policy')) {
                $policy = ultracache_build_query_cache_policy(false, array(), $excluded_query_args);
                return (array) ($policy['hard_blocked_keys'] ?? array());
            }

            return array_values(array_unique($excluded_query_args));
        }

        private function query_contains_excluded_keys($query, array $excluded_query_args)
        {
            if ('' === (string) $query) {
                return false;
            }

            $lookup = array();
            foreach ($excluded_query_args as $excluded_query_arg) {
                $normalized_arg = (string) $excluded_query_arg;
                if ('' !== $normalized_arg) {
                    $lookup[$normalized_arg] = true;
                }
            }

            if (empty($lookup)) {
                return false;
            }

            parse_str((string) $query, $query_vars);
            foreach (array_keys($query_vars) as $query_key) {
                $normalized_key = (string) $query_key;
                if ('' !== $normalized_key && isset($lookup[$normalized_key])) {
                    return true;
                }
            }

            return false;
        }

        private function get_query_allowlist(array $settings = array())
        {
            if (empty($settings)) {
                $settings = $this->get_settings();
            }

            if (function_exists('ultracache_get_query_cache_policy')) {
                $policy = ultracache_get_query_cache_policy($settings);
                return (array) ($policy['allowlist'] ?? array());
            }

            if (empty($settings['cache_query_allowlist']) || !is_array($settings['cache_query_allowlist'])) {
                return array();
            }

            return array_values(array_unique(array_filter(array_map('strval', $settings['cache_query_allowlist']), 'strlen')));
        }

        private function get_wpml_parameter_cache_contract()
        {
            if (!function_exists('ultracache_multilingual_get_parameter_cache_contract')) {
                return array(
                    'version' => 1,
                    'enabled' => false,
                    'query_key' => 'lang',
                    'languages' => array(),
                    'default_language' => '',
                    'fingerprint' => '',
                );
            }

            $contract = ultracache_multilingual_get_parameter_cache_contract();
            if (function_exists('ultracache_wpml_normalize_parameter_cache_contract')) {
                $contract = ultracache_wpml_normalize_parameter_cache_contract($contract);
            }

            return is_array($contract) ? $contract : array();
        }

        /**
         * Evaluate one query string against the generic allowlist and the
         * additive WPML parameter-language structural key.
         *
         * WPML itself accepts the frontend `lang` parameter only when its raw
         * scalar value exactly matches an active language. UltraCache mirrors
         * that contract so alternate spellings/casing cannot alias a cache key
         * to a request that WPML would route differently.
         *
         * @param string $query    Raw query string.
         * @param array  $settings UltraCache settings.
         * @return array<string,mixed>
         */
        private function evaluate_query_for_cache($query, array $settings = array())
        {
            $query = (string) $query;
            if ('' === $query) {
                return array(
                    'cacheable' => true,
                    'reason' => '',
                    'rejected_key' => '',
                    'normalized_vars' => array(),
                    'normalized_query' => '',
                    'wpml_parameter_candidate' => false,
                    'wpml_parameter_language' => '',
                );
            }

            parse_str($query, $query_vars);
            if (empty($query_vars) || !is_array($query_vars)) {
                return array(
                    'cacheable' => false,
                    'reason' => 'invalid-query',
                    'rejected_key' => '',
                    'normalized_vars' => array(),
                    'normalized_query' => '',
                    'wpml_parameter_candidate' => false,
                    'wpml_parameter_language' => '',
                );
            }

            if (empty($settings)) {
                $settings = $this->get_settings();
            }

            $generic_enabled = !empty($settings['cache_query_strings']);
            $generic_allowlist = $this->get_query_allowlist($settings);
            $generic_lookup = array();
            foreach ($generic_allowlist as $allowed_key) {
                $allowed_key = (string) $allowed_key;
                if ('' !== $allowed_key) {
                    $generic_lookup[$allowed_key] = true;
                }
            }

            $wpml_contract = $this->get_wpml_parameter_cache_contract();
            $wpml_enabled = !empty($wpml_contract['enabled']);
            $wpml_key = $wpml_enabled ? (string) ($wpml_contract['query_key'] ?? 'lang') : '';
            $wpml_languages = $wpml_enabled && is_array($wpml_contract['languages'] ?? null)
                ? array_values($wpml_contract['languages'])
                : array();

            $normalized = array();
            $wpml_candidate = false;
            $wpml_language = '';

            foreach ($query_vars as $query_key => $query_value) {
                $raw_key = (string) $query_key;
                $normalized_key = $raw_key;
                if ('' === $normalized_key) {
                    return array(
                        'cacheable' => false,
                        'reason' => 'query-arg-not-allowlisted',
                        'rejected_key' => $raw_key,
                        'normalized_vars' => array(),
                        'normalized_query' => '',
                        'wpml_parameter_candidate' => $wpml_candidate,
                        'wpml_parameter_language' => $wpml_language,
                    );
                }

                if ($wpml_enabled && $raw_key === $wpml_key) {
                    $wpml_candidate = true;
                    if (!is_string($query_value) || !in_array($query_value, $wpml_languages, true)) {
                        return array(
                            'cacheable' => false,
                            'reason' => 'wpml-language-invalid',
                            'rejected_key' => $raw_key,
                            'normalized_vars' => array(),
                            'normalized_query' => '',
                            'wpml_parameter_candidate' => true,
                            'wpml_parameter_language' => '',
                        );
                    }

                    $wpml_language = $query_value;
                    $normalized[$wpml_key] = $query_value;
                    continue;
                }

                if (!$generic_enabled) {
                    return array(
                        'cacheable' => false,
                        'reason' => 'query-strings-disabled',
                        'rejected_key' => $raw_key,
                        'normalized_vars' => array(),
                        'normalized_query' => '',
                        'wpml_parameter_candidate' => $wpml_candidate,
                        'wpml_parameter_language' => $wpml_language,
                    );
                }

                if (empty($generic_lookup)) {
                    return array(
                        'cacheable' => false,
                        'reason' => 'query-allowlist-empty',
                        'rejected_key' => $raw_key,
                        'normalized_vars' => array(),
                        'normalized_query' => '',
                        'wpml_parameter_candidate' => $wpml_candidate,
                        'wpml_parameter_language' => $wpml_language,
                    );
                }

                if (!isset($generic_lookup[$normalized_key])) {
                    return array(
                        'cacheable' => false,
                        'reason' => 'query-arg-not-allowlisted',
                        'rejected_key' => $raw_key,
                        'normalized_vars' => array(),
                        'normalized_query' => '',
                        'wpml_parameter_candidate' => $wpml_candidate,
                        'wpml_parameter_language' => $wpml_language,
                    );
                }

                $normalized[$normalized_key] = $this->sort_query_value_for_cache($query_value);
            }

            if (empty($normalized)) {
                return array(
                    'cacheable' => false,
                    'reason' => 'invalid-query',
                    'rejected_key' => '',
                    'normalized_vars' => array(),
                    'normalized_query' => '',
                    'wpml_parameter_candidate' => $wpml_candidate,
                    'wpml_parameter_language' => $wpml_language,
                );
            }

            ksort($normalized);
            return array(
                'cacheable' => true,
                'reason' => '',
                'rejected_key' => '',
                'normalized_vars' => $normalized,
                'normalized_query' => http_build_query($normalized, '', '&', PHP_QUERY_RFC3986),
                'wpml_parameter_candidate' => $wpml_candidate,
                'wpml_parameter_language' => $wpml_language,
            );
        }

        private function sort_query_value_for_cache($value)
        {
            if (function_exists('ultracache_sort_query_policy_value')) {
                return ultracache_sort_query_policy_value($value);
            }

            if (!is_array($value)) {
                return $value;
            }

            foreach ($value as $key => $child) {
                $value[$key] = $this->sort_query_value_for_cache($child);
            }

            if (array_keys($value) === range(0, count($value) - 1)) {
                return array_values($value);
            }

            ksort($value);
            return $value;
        }

        private function normalize_query_vars_for_cache($query, array $allowlist = array())
        {
            if (is_string($query)) {
                parse_str($query, $query_vars);
            } elseif (is_array($query)) {
                $query_vars = $query;
            } else {
                $query_vars = array();
            }

            if (empty($query_vars) || !is_array($query_vars)) {
                return array();
            }

            $lookup = array();
            foreach ($allowlist as $allowed_key) {
                $allowed_key = (string) $allowed_key;
                if ('' !== $allowed_key) {
                    $lookup[$allowed_key] = true;
                }
            }

            $filtered = array();
            foreach ($query_vars as $query_key => $query_value) {
                $raw_key = (string) $query_key;
                $normalized_key = $raw_key;
                if ('' === $normalized_key) {
                    continue;
                }
                if (!empty($lookup) && !isset($lookup[$normalized_key])) {
                    continue;
                }

                $filtered[$normalized_key] = $this->sort_query_value_for_cache($query_value);
            }

            if (empty($filtered)) {
                return array();
            }

            ksort($filtered);
            return $filtered;
        }

        private function build_normalized_query_string_for_cache($query, array $allowlist = array())
        {
            /*
             * Query-string HTML cache variants are intentionally allowlist-only.
             * An enabled query-string switch with an empty allowlist must not cache
             * every tracking/session/bot query as a separate homepage variant.
             */
            if (empty($allowlist)) {
                return '';
            }

            $filtered = $this->normalize_query_vars_for_cache($query, $allowlist);
            if (empty($filtered)) {
                return '';
            }

            return http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
        }

        private function get_first_non_allowlisted_query_key($query, array $allowlist = array())
        {
            if ('' === (string) $query) {
                return '';
            }

            if (is_string($query)) {
                parse_str($query, $query_vars);
            } elseif (is_array($query)) {
                $query_vars = $query;
            } else {
                $query_vars = array();
            }

            if (empty($query_vars) || !is_array($query_vars)) {
                return '';
            }

            $lookup = array();
            foreach ($allowlist as $allowed_key) {
                $allowed_key = (string) $allowed_key;
                if ('' !== $allowed_key) {
                    $lookup[$allowed_key] = true;
                }
            }

            if (empty($lookup)) {
                return '';
            }

            foreach (array_keys($query_vars) as $query_key) {
                $raw_key = (string) $query_key;
                $normalized_key = $raw_key;
                if ('' === $normalized_key || !isset($lookup[$normalized_key])) {
                    return '' !== $normalized_key ? $normalized_key : $raw_key;
                }
            }

            return '';
        }

        private function query_has_cacheable_allowlisted_variant($query, array $allowlist = array())
        {
            if ('' === (string) $query || empty($allowlist)) {
                return false;
            }

            if ('' !== $this->get_first_non_allowlisted_query_key($query, $allowlist)) {
                return false;
            }

            return !empty($this->normalize_query_vars_for_cache($query, $allowlist));
        }

        private function get_matching_path_rule($path, array $rules)
        {
            foreach ($rules as $rule) {
                if ($this->matches_path_rule($path, $rule)) {
                    return (string) $rule;
                }
            }

            return '';
        }

        private function get_matching_query_arg($query, array $candidate_args)
        {
            if ('' === (string) $query) {
                return '';
            }

            $lookup = array();
            foreach ($candidate_args as $candidate_arg) {
                $normalized_arg = (string) $candidate_arg;
                if ('' !== $normalized_arg) {
                    $lookup[$normalized_arg] = true;
                }
            }

            if (empty($lookup)) {
                return '';
            }

            parse_str((string) $query, $query_vars);
            foreach (array_keys($query_vars) as $query_key) {
                $normalized_key = (string) $query_key;
                if ('' !== $normalized_key && isset($lookup[$normalized_key])) {
                    return $normalized_key;
                }
            }

            return '';
        }

        private function normalize_inspection_url($url)
        {
            $url = trim((string) $url);
            if ('' === $url) {
                return '';
            }

            if (0 === strpos($url, '//')) {
                $home_parts = wp_parse_url(home_url('/'));
                $scheme = !empty($home_parts['scheme']) ? strtolower((string) $home_parts['scheme']) : 'https';
                return esc_url_raw($scheme . ':' . $url);
            }

            $parts = wp_parse_url($url);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                return esc_url_raw($url);
            }

            if ('/' === substr($url, 0, 1) || '?' === substr($url, 0, 1) || '#' === substr($url, 0, 1)) {
                return esc_url_raw(home_url($url));
            }

            return esc_url_raw(home_url('/' . ltrim($url, '/')));
        }

        private function get_bypass_reason_label($reason)
        {
            $labels = array(
                'cacheable'                 => 'Cacheable',
                'invalid-url'               => 'Invalid URL',
                'disabled'                  => 'Page caching is disabled',
                'non-local-url'             => 'URL is not local to this site',
                'excluded-path'             => 'Excluded by path rule',
                'excluded-query-arg'        => 'Excluded by query-arg rule',
                'query-strings-disabled'    => 'Query strings are not cached',
                'query-allowlist-empty'     => 'Query-string caching requires a whitelist',
                'query-arg-not-allowlisted' => 'Query arg is not in the cache allowlist',
                'wpml-language-invalid'      => 'WPML language parameter is not an active language',
                'invalid-query'              => 'Query string is not cacheable',
                'woocommerce-dynamic-path'  => 'WooCommerce dynamic path bypass',
                'woocommerce-dynamic-query' => 'WooCommerce dynamic query bypass',
                'woocommerce-cart'          => 'WooCommerce cart bypass',
                'woocommerce-checkout'      => 'WooCommerce checkout bypass',
                'woocommerce-account'       => 'WooCommerce account bypass',
                'woocommerce-endpoint'      => 'WooCommerce endpoint bypass',
                'woocommerce-contract-unavailable' => 'WooCommerce routing contract unavailable',
            );

            return isset($labels[$reason]) ? $labels[$reason] : ucwords(str_replace(array('-', '_'), ' ', (string) $reason));
        }

        private function is_woocommerce_dynamic_request($url = '', array $settings = array())
        {
            if (empty($settings)) {
                $settings = $this->get_settings();
            }

            $safe_mode = !empty($settings['woo_safe_mode']);

            /*
             * Safe Mode adds route exclusions. WooCommerce's own no-cache
             * response and private-session checks remain in the shared evaluator.
             * Cart-changing/query actions below must still reach WooCommerce
             * rather than being replaced by a cache hit in either mode.
             */
            if ($safe_mode && function_exists('is_cart') && is_cart()) {
                $this->last_bypass_reason = 'woocommerce-cart';
                return true;
            }

            if ($safe_mode && function_exists('is_checkout') && is_checkout()) {
                $this->last_bypass_reason = 'woocommerce-checkout';
                return true;
            }

            if ($safe_mode && function_exists('is_account_page') && is_account_page()) {
                $this->last_bypass_reason = 'woocommerce-account';
                return true;
            }

            if ($safe_mode && function_exists('is_wc_endpoint_url') && is_wc_endpoint_url()) {
                $this->last_bypass_reason = 'woocommerce-endpoint';
                return true;
            }

            if (empty($url)) {
                $url = $this->get_current_request_url();
            }

            if (empty($url)) {
                return false;
            }

            $parts = wp_parse_url($url);
            $path  = isset($parts['path']) ? $this->normalize_path_value((string) $parts['path']) : '/';
            $query = isset($parts['query']) ? (string) $parts['query'] : '';

            $dynamic_paths = function_exists('ultracache_get_woocommerce_dynamic_paths')
                ? ultracache_get_woocommerce_dynamic_paths()
                : array();

            if ($safe_mode && $this->path_matches_any_rule($path, $dynamic_paths)) {
                $this->last_bypass_reason = 'woocommerce-dynamic-path';
                return true;
            }

            if ($safe_mode && function_exists('ultracache_match_woocommerce_dynamic_query_rule')
                && '' !== ultracache_match_woocommerce_dynamic_query_rule($url)
            ) {
                $this->last_bypass_reason = 'woocommerce-dynamic-query';
                return true;
            }

            if ($this->query_contains_excluded_keys($query, $this->get_dynamic_query_args())) {
                $this->last_bypass_reason = 'woocommerce-dynamic-query';
                return true;
            }

            return false;
        }

        private function get_revalidate_secret()
        {
            return function_exists('ultracache_runtime_control_secret') ? ultracache_runtime_control_secret() : wp_hash('ultracache-revalidate-v1');
        }

        private function is_valid_revalidate_token($token)
        {
            if (!function_exists('ultracache_validate_runtime_control_token')) {
                return false;
            }

            return ultracache_validate_runtime_control_token($token, $this->get_revalidate_secret());
        }

        private function is_internal_revalidate_request()
        {
            $request_flag = sanitize_text_field(ultracache_query_value('ultracache_revalidate'));
            $header_flag  = sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_REVALIDATE'));
            if ('1' !== $request_flag && '1' !== $header_flag) {
                return false;
            }
            if ('1' !== sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_INTERNAL_REQUEST'))) {
                return false;
            }

            $token = sanitize_text_field(ultracache_query_value('ultracache_rt'));
            if ('' === $token) {
                $token = ultracache_runtime_control_request_token();
            }

            if ('' === $token) {
                return false;
            }

            return $this->is_valid_revalidate_token($token);
        }

        public function filter_authenticated_internal_canonical_redirect($redirect_url, $requested_url)
        {
            unset($requested_url);

            if ($this->is_internal_revalidate_request()) {
                return false;
            }

            $css_scan_request = '1' === sanitize_text_field(ultracache_query_value('ultracache_frontpage_css_scan'))
                && function_exists('ultracache_is_authenticated_internal_request')
                && ultracache_is_authenticated_internal_request('css');

            return $css_scan_request ? false : $redirect_url;
        }

        /** Core's router must describe the public page, not its authenticated Warm transport URL. */
        public function filter_internal_source_interactivity_data($data)
        {
            if (!is_array($data) || !$this->is_internal_revalidate_request()
                || !is_string($data['state']['core/router']['url'] ?? null) || !function_exists('get_self_link')) { return $data; }
            $native_url = get_self_link();
            // Only Core's own current-request URL is transport metadata. Leave
            // another provider's deliberate router state and all other fields.
            if ($data['state']['core/router']['url'] === $native_url) {
                $data['state']['core/router']['url'] = remove_query_arg($this->get_internal_control_query_args(), $native_url);
            }
            return $data;
        }

        private function is_profile_bypass_request()
        {
            $header_flag = sanitize_text_field(ultracache_server_value('HTTP_X_ULTRACACHE_PROFILE_BYPASS'));
            $query_flag = sanitize_text_field(ultracache_query_value('ultracache_profile_bypass'));
            if ('1' !== $header_flag && 'true' !== strtolower((string) $header_flag) && '1' !== $query_flag && 'true' !== strtolower((string) $query_flag)) {
                return false;
            }

            $token = ultracache_runtime_control_request_token();
            if ('' === $token) {
                $token = sanitize_text_field(ultracache_query_value('ultracache_rt'));
            }
            if ('' === $token) {
                return false;
            }

            return $this->is_valid_revalidate_token($token);
        }

        /**
         * Map one cache decision reason to the canonical public HTML eligibility state.
         *
         * CACHEABLE is eligible for anonymous shared HTML cache. PRIVATE is tied to
         * visitor/session identity. BYPASS covers operational, routing, or explicit
         * policy exclusions that are not themselves an identity-bearing request.
         *
         * @param bool   $cacheable Whether public shared cache is allowed.
         * @param string $reason    Canonical decision reason.
         * @return string
         */
        private function get_cache_eligibility_state_for_reason($cacheable, $reason)
        {
            if ($cacheable) {
                return 'CACHEABLE';
            }

            $reason = sanitize_key((string) $reason);
            if (
                'authorization' === $reason
                || 'logged-in-user' === $reason
                || 0 === strpos($reason, 'cookie-')
                || in_array(
                    $reason,
                    array(
                        'woocommerce-cart',
                        'woocommerce-checkout',
                        'woocommerce-account',
                        'woocommerce-endpoint',
                        'woocommerce-dynamic-path',
                        'woocommerce-dynamic-query',
                    ),
                    true
                )
            ) {
                return 'PRIVATE';
            }

            return 'BYPASS';
        }

        /**
         * Build the canonical cache eligibility contract used by cache backends.
         *
         * @param bool   $cacheable Whether public shared cache is allowed.
         * @param string $reason    Canonical decision reason.
         * @param string $context   Decision context: request, preload, or inspection.
         * @return array<string,mixed>
         */
        private function build_cache_eligibility_decision($cacheable, $reason = 'cacheable', $context = 'request')
        {
            $cacheable = (bool) $cacheable;
            $reason = trim((string) $reason);
            if ('' === $reason) {
                $reason = $cacheable ? 'cacheable' : 'bypass';
            }

            $state = $this->get_cache_eligibility_state_for_reason($cacheable, $reason);

            return array(
                'state' => $state,
                'cacheable' => 'CACHEABLE' === $state,
                'reason' => $reason,
                'reasonLabel' => $this->get_bypass_reason_label($reason),
                'context' => sanitize_key((string) $context),
            );
        }

        /**
         * Persist the most recent decision for backend translation and diagnostics.
         *
         * @param array<string,mixed> $decision Canonical eligibility decision.
         * @return array<string,mixed>
         */
        private function remember_cache_eligibility_decision(array $decision)
        {
            $this->last_cache_eligibility = $decision;
            $this->last_bypass_reason = !empty($decision['cacheable'])
                ? ''
                : (string) ($decision['reason'] ?? 'bypass');

            return $decision;
        }

        /**
         * Return the most recently evaluated cache eligibility contract.
         *
         * @return array<string,mixed>
         */
        public function get_last_cache_eligibility_decision()
        {
            return is_array($this->last_cache_eligibility)
                ? $this->last_cache_eligibility
                : $this->build_cache_eligibility_decision(false, 'not-evaluated', 'request');
        }

        /**
         * Evaluate the current request and return one canonical cache eligibility object.
         *
         * @param string $url Optional request URL override.
         * @param bool $require_page_cache False checks public content admission independently of HTML caching.
         * @return array<string,mixed>
         */
        public function get_cache_eligibility_decision($url = '', $require_page_cache = true)
        {
            $previous_reason = $this->last_bypass_reason;
            $previous_esi = $this->litespeed_woocommerce_esi_provisional_request;
            try {
                $bypass = $this->evaluate_request_cache_bypass($url, $require_page_cache);
                $reason = $bypass ? (string) $this->last_bypass_reason : 'cacheable';
                $decision = $this->build_cache_eligibility_decision(!$bypass, $reason, $require_page_cache ? 'request' : 'public-asset');
                return $require_page_cache ? $this->remember_cache_eligibility_decision($decision) : $decision;
            } finally {
                if (!$require_page_cache) {
                    // A public asset check is not a new HTML-cache decision.
                    $this->last_bypass_reason = $previous_reason;
                    $this->litespeed_woocommerce_esi_provisional_request = $previous_esi;
                }
            }
        }

        /**
         * Backward-compatible boolean adapter around the canonical eligibility contract.
         *
         * @param string $url Optional request URL override.
         * @return bool
         */
        public function should_bypass_cache($url = '')
        {
            $decision = $this->get_cache_eligibility_decision($url);
            return empty($decision['cacheable']);
        }

        /**
         * Legacy request checks retained as the single evaluator behind the canonical
         * cache eligibility object.
         *
         * @param string $url Optional request URL override.
         * @return bool
         */
        private function evaluate_request_cache_bypass($url = '', $require_page_cache = true)
        {
            $this->profile_request_checkpoint('should_bypass_start');
            $this->last_bypass_reason = '';
            $this->litespeed_woocommerce_esi_provisional_request = false;
            $this->profile_request_checkpoint('should_bypass_before_get_settings');
            $settings = $this->get_settings();
            $this->profile_request_checkpoint('should_bypass_after_get_settings', array(
                'settings_count' => is_array($settings) ? count($settings) : 0,
            ));

            $this->profile_request_checkpoint('should_bypass_before_basic_checks');
            // Authenticated raw warm requests only render a source document;
            // cache_output_callback returns it without frontend storage. Keep
            // all actual page/request checks below for that render as well.
            if ($require_page_cache && empty($settings['enabled']) && empty($settings['build_cache_on_visit'])
                && !$this->is_warm_raw_source_loopback_request()) {
                $this->last_bypass_reason = 'disabled';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
                $this->last_bypass_reason = 'donotcachepage';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            $application_private_reason = $this->get_application_private_reason();
            if ('' !== $application_private_reason) {
                $this->last_bypass_reason = $application_private_reason;
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            if (wp_doing_ajax() || wp_doing_cron()) {
                $this->last_bypass_reason = 'ajax-or-cron';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            if (function_exists('is_admin') && is_admin()) {
                $this->last_bypass_reason = 'admin';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            if (function_exists('is_feed') && is_feed()) {
                $this->last_bypass_reason = 'feed';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            if (function_exists('is_preview') && is_preview()) {
                $this->last_bypass_reason = 'preview';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            if (function_exists('is_customize_preview') && is_customize_preview()) {
                $this->last_bypass_reason = 'customize-preview';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            $request_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
            if (!in_array($request_method, array('GET', 'HEAD'), true)) {
                $this->last_bypass_reason = 'request-method';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }
            // The early drop-in and full WordPress HIT path serve the same HTML
            // publication. Explicit JSON/XML requests retain application delivery.
            if (!ultracache_page_cache_accepts_html(ultracache_server_value('HTTP_ACCEPT'))) {
                $this->last_bypass_reason = 'non-html-request';
                return true;
            }
            $this->profile_request_checkpoint('should_bypass_after_basic_checks', array('request_method' => $request_method));

            $authorization = trim((string) ultracache_server_value('HTTP_AUTHORIZATION'));
            $redirect_authorization = trim((string) ultracache_server_value('REDIRECT_HTTP_AUTHORIZATION'));
            $php_auth_user = trim((string) ultracache_server_value('PHP_AUTH_USER'));
            if ('' !== $authorization || '' !== $redirect_authorization || '' !== $php_auth_user) {
                $this->last_bypass_reason = 'authorization';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }

            $this->profile_request_checkpoint('should_bypass_before_internal_revalidate');
            if ($this->is_internal_revalidate_request()) {
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => 'internal-revalidate-allowed'));
                return false;
            }
            // Browser revalidation does not make application HTML private;
            // authenticated internal sources keep their own explicit contract.
            if ($this->has_invalid_internal_control_request(ultracache_server_value('QUERY_STRING'))) {
                $this->last_bypass_reason = 'invalid-internal-control';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }
            $this->profile_request_checkpoint('should_bypass_after_internal_revalidate');

            $this->profile_request_checkpoint('should_bypass_before_woocommerce_dynamic');
            if ($this->is_woocommerce_dynamic_request($url, $settings)) {
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => (string) $this->last_bypass_reason));
                return true;
            }
            $this->profile_request_checkpoint('should_bypass_after_woocommerce_dynamic');

            $this->profile_request_checkpoint('should_bypass_before_user_check');
            if (function_exists('is_user_logged_in') && is_user_logged_in() && empty($settings['cache_logged_in_users'])) {
                $this->last_bypass_reason = 'logged-in-user';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }
            $this->profile_request_checkpoint('should_bypass_after_user_check');

            $allow_litespeed_woo_esi_provisional = $this->can_provision_litespeed_woocommerce_esi_shared_parent($settings);
            // Saved policy owns cookie eligibility. ESI changes fragment delivery,
            // never the administrator's Private/Shared/variant decision.
            foreach (ultracache_page_cache_cookie_policy_request_names((array) $_COOKIE, ultracache_server_value('HTTP_COOKIE')) as $cookie_name) {
                $panel_rule = ultracache_cookie_policy_rule_for_name($cookie_name, (array) ($settings['cookie_policy_rules'] ?? array()));
                if ('private' === ($panel_rule['action'] ?? '')) {
                    $this->last_bypass_reason = 'cookie-policy-private-' . $panel_rule['scope'] . '-' . $cookie_name;
                    return true;
                }
                if ($allow_litespeed_woo_esi_provisional && 'variant' !== ($panel_rule['action'] ?? '')
                    && $this->is_litespeed_woocommerce_esi_session_cookie_name($cookie_name)) {
                    $this->litespeed_woocommerce_esi_provisional_request = true;
                }
            }

            if (empty($url)) {
                $this->profile_request_checkpoint('should_bypass_before_current_url');
                $url = $this->get_current_request_url();
                $this->profile_request_checkpoint('should_bypass_after_current_url', array('url_length' => strlen((string) $url)));
            }

            $this->profile_request_checkpoint('should_bypass_before_local_url_check');
            if (empty($url) || !$this->is_cacheable_local_url($url)) {
                $this->last_bypass_reason = 'non-local-url';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }
            $this->profile_request_checkpoint('should_bypass_after_local_url_check');

            $this->profile_request_checkpoint('should_bypass_before_url_parse');
            $parts = wp_parse_url($url);
            $path = isset($parts['path']) ? $this->normalize_path_value((string) $parts['path']) : '/';
            $query = isset($parts['query']) ? (string) $parts['query'] : '';
            if ($this->has_invalid_internal_control_request($query)) {
                $this->last_bypass_reason = 'invalid-internal-control';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }
            if ('' !== $query) {
                parse_str($query, $ultracache_query_vars_for_cacheability);
                unset(
                    $ultracache_query_vars_for_cacheability['ultracache_revalidate'],
                    $ultracache_query_vars_for_cacheability['ultracache_rt'],
                    $ultracache_query_vars_for_cacheability['ultracache_rv'],
                    $ultracache_query_vars_for_cacheability['ultracache_store_profile'],
                    $ultracache_query_vars_for_cacheability['ultracache_callback_profile'],
                    $ultracache_query_vars_for_cacheability['ultracache_store_profile_verbose'],
                    $ultracache_query_vars_for_cacheability['ultracache_store_profile_verbose_settings'],
                    $ultracache_query_vars_for_cacheability['ultracache_profile_bypass'],
                    $ultracache_query_vars_for_cacheability['ultracache_profile_run']
                );
                $query = !empty($ultracache_query_vars_for_cacheability) ? http_build_query($ultracache_query_vars_for_cacheability) : '';
            }
            $this->profile_request_checkpoint('should_bypass_after_url_parse', array('path' => substr((string) $path, 0, 160), 'query_length' => strlen($query)));

            $excluded_paths = !empty($settings['excluded_paths']) && is_array($settings['excluded_paths']) ? $settings['excluded_paths'] : array();
            $excluded_paths = $this->merge_hard_security_excluded_paths($excluded_paths);
            $this->profile_request_checkpoint('should_bypass_before_excluded_path_rules', array('rule_count' => count($excluded_paths)));
            if ($this->path_matches_any_rule($path, $excluded_paths)) {
                $this->last_bypass_reason = 'excluded-path';
                $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                return true;
            }
            $this->profile_request_checkpoint('should_bypass_after_excluded_path_rules');

            $excluded_query_args = !empty($settings['excluded_query_args']) && is_array($settings['excluded_query_args']) ? $settings['excluded_query_args'] : array();
            $excluded_query_args = $this->normalize_configured_excluded_query_args($excluded_query_args);
            if ('' !== $query) {
                $this->profile_request_checkpoint('should_bypass_before_excluded_query_args', array('rule_count' => count($excluded_query_args)));
                if ($this->query_contains_excluded_keys($query, $excluded_query_args)) {
                    $this->last_bypass_reason = 'excluded-query-arg';
                    $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                    return true;
                }
                $this->profile_request_checkpoint('should_bypass_after_excluded_query_args');

                $this->profile_request_checkpoint('should_bypass_before_query_allowlist');
                $query_allowlist = $this->get_query_allowlist($settings);
                $this->profile_request_checkpoint('should_bypass_after_query_allowlist', array('allowlist_count' => count($query_allowlist)));

                $this->profile_request_checkpoint('should_bypass_before_query_variant');
                $query_evaluation = $this->evaluate_query_for_cache($query, $settings);
                if (empty($query_evaluation['cacheable'])) {
                    $this->last_bypass_reason = sanitize_key((string) ($query_evaluation['reason'] ?? 'query-arg-not-allowlisted'));
                    $this->profile_request_checkpoint('should_bypass_return', array('reason' => $this->last_bypass_reason));
                    return true;
                }
                $this->profile_request_checkpoint('should_bypass_after_query_variant', array(
                    'wpml_parameter_language' => (string) ($query_evaluation['wpml_parameter_language'] ?? ''),
                ));
            }

            $this->profile_request_checkpoint('should_bypass_return', array('reason' => 'cacheable'));
            return false;
        }

        private function normalize_url($url)
        {
            $url = trim((string) $url);
            if ('' === $url) {
                return '';
            }

            $parts = wp_parse_url($url);
            if (empty($parts['host'])) {
                return '';
            }

            $settings = $this->get_settings();

            $scheme = !empty($parts['scheme']) ? strtolower((string) $parts['scheme']) : 'http';
            $host = function_exists('ultracache_normalize_host')
                ? ultracache_normalize_host((string) $parts['host'])
                : strtolower(rtrim(trim((string) $parts['host']), '.'));
            if ('' === $host) {
                return '';
            }
            $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
            $path = isset($parts['path']) ? '/' . ltrim((string) $parts['path'], '/') : '/';
            $query = '';

            if (!empty($parts['query'])) {
                $query_evaluation = $this->evaluate_query_for_cache((string) $parts['query'], $settings);
                if (empty($query_evaluation['cacheable'])) {
                    return '';
                }
                $query = (string) ($query_evaluation['normalized_query'] ?? '');
            }

            return $scheme . '://' . $host . $port . $path . ($query ? '?' . $query : '');
        }

        public function is_cacheable_local_url($url)
        {
            $url = trim((string) $url);
            if ('' === $url) {
                return false;
            }

            if (function_exists('ultracache_is_strict_frontend_loopback_url')) {
                return ultracache_is_strict_frontend_loopback_url($url);
            }

            $parts = wp_parse_url($url);
            $home_parts = wp_parse_url(home_url('/'));
            if (empty($parts['scheme']) || empty($parts['host']) || empty($home_parts['host'])) {
                return false;
            }

            if (!in_array(strtolower((string) $parts['scheme']), array('http', 'https'), true)) {
                return false;
            }

            return strtolower((string) $parts['host']) === strtolower((string) $home_parts['host']);
        }

        public function inspect_url($url)
        {
            $input_url = trim((string) $url);
            $absolute_url = $this->normalize_inspection_url($input_url);
            $settings = $this->get_settings();
            $decision_parts = '' !== $absolute_url ? wp_parse_url($absolute_url) : array();
            $path = isset($decision_parts['path']) ? $this->normalize_path_value((string) $decision_parts['path']) : '/';
            $query = isset($decision_parts['query']) ? (string) $decision_parts['query'] : '';
            $normalized_url = '' !== $absolute_url ? $this->normalize_url($absolute_url) : '';
            $parts = !empty($decision_parts) && is_array($decision_parts) ? $decision_parts : array();
            $query_vars = array();
            if ('' !== $query) {
                parse_str($query, $query_vars);
            }

            $excluded_paths = !empty($settings['excluded_paths']) && is_array($settings['excluded_paths']) ? $settings['excluded_paths'] : array();
            $excluded_query_args = !empty($settings['excluded_query_args']) && is_array($settings['excluded_query_args']) ? $settings['excluded_query_args'] : array();
            $excluded_query_args = $this->normalize_configured_excluded_query_args($excluded_query_args);
            $dynamic_paths = !empty($settings['woo_safe_mode']) && function_exists('ultracache_get_woocommerce_dynamic_paths')
                ? ultracache_get_woocommerce_dynamic_paths()
                : array();
            $dynamic_query_args = $this->get_dynamic_query_args();

            $matched_excluded_path_rule = '' !== $normalized_url ? $this->get_matching_path_rule($path, $excluded_paths) : '';
            $matched_excluded_query_arg = '' !== $query ? $this->get_matching_query_arg($query, $excluded_query_args) : '';
            $query_allowlist = $this->get_query_allowlist($settings);
            $query_evaluation = '' !== $query
                ? $this->evaluate_query_for_cache($query, $settings)
                : array('cacheable' => true, 'reason' => '', 'rejected_key' => '', 'wpml_parameter_language' => '');
            $query_rejection_reason = (string) ($query_evaluation['reason'] ?? '');
            $matched_non_allowlisted_query_arg = 'query-arg-not-allowlisted' === $query_rejection_reason
                ? (string) ($query_evaluation['rejected_key'] ?? '')
                : '';
            $matched_woo_path_rule = '' !== $absolute_url ? $this->get_matching_path_rule($path, $dynamic_paths) : '';
            $matched_woo_query_route = !empty($settings['woo_safe_mode']) && '' !== $absolute_url && function_exists('ultracache_match_woocommerce_dynamic_query_rule')
                ? ultracache_match_woocommerce_dynamic_query_rule($absolute_url)
                : '';
            $matched_woo_query_arg = '' !== $query ? $this->get_matching_query_arg($query, $dynamic_query_args) : '';

            $reason = 'cacheable';
            $matched_woo_rule = '';
            $matched_woo_rule_type = '';

            if ('' === $input_url || '' === $absolute_url) {
                $reason = 'invalid-url';
            } elseif (empty($settings['enabled'])) {
                $reason = 'disabled';
            } elseif (!$this->is_cacheable_local_url($absolute_url)) {
                $reason = 'non-local-url';
            } elseif ('' !== $matched_woo_path_rule) {
                $reason = 'woocommerce-dynamic-path';
                $matched_woo_rule = $matched_woo_path_rule;
                $matched_woo_rule_type = 'path';
            } elseif ('' !== $matched_woo_query_route) {
                $reason = 'woocommerce-dynamic-query';
                $matched_woo_rule = $matched_woo_query_route;
                $matched_woo_rule_type = 'query-route';
            } elseif ('' !== $matched_woo_query_arg) {
                $reason = 'woocommerce-dynamic-query';
                $matched_woo_rule = $matched_woo_query_arg;
                $matched_woo_rule_type = 'query';
            } elseif ('' !== $matched_excluded_path_rule) {
                $reason = 'excluded-path';
            } elseif ('' !== $matched_excluded_query_arg) {
                $reason = 'excluded-query-arg';
            } elseif ('' !== $query && empty($query_evaluation['cacheable'])) {
                $reason = sanitize_key((string) ($query_evaluation['reason'] ?? 'query-arg-not-allowlisted'));
            }

            $cacheable = 'cacheable' === $reason;
            $cache_paths = array();
            if ($cacheable && '' !== $normalized_url) {
                $cache_paths = array(
                    'html' => $this->get_cache_path($normalized_url),
                );
            }

            $eligibility_state = $this->get_cache_eligibility_state_for_reason($cacheable, $reason);

            return array(
                'success'                 => true,
                'inputUrl'                => $input_url,
                'url'                     => $absolute_url,
                'normalizedUrl'           => $normalized_url,
                'cacheable'               => $cacheable,
                'eligibilityState'        => $eligibility_state,
                'reason'                  => $reason,
                'reasonLabel'             => $this->get_bypass_reason_label($reason),
                'local'                   => '' !== $absolute_url ? $this->is_cacheable_local_url($absolute_url) : false,
                'host'                    => isset($parts['host']) ? (string) $parts['host'] : '',
                'path'                    => isset($parts['path']) ? (string) $parts['path'] : '',
                'normalizedPath'          => $path,
                'query'                   => $query,
                'queryArgKeys'            => array_values(array_map('strval', array_keys($query_vars))),
                'matchedExcludedPathRule' => $matched_excluded_path_rule,
                'matchedExcludedQueryArg' => $matched_excluded_query_arg,
                'matchedNonAllowlistedQueryArg' => $matched_non_allowlisted_query_arg,
                'matchedWooRule'          => $matched_woo_rule,
                'matchedWooRuleType'      => $matched_woo_rule_type,
                'pageCacheEnabled'        => !empty($settings['enabled']),
                'wooSafeModeEnabled'      => !empty($settings['woo_safe_mode']),
                'cacheQueryStrings'       => !empty($settings['cache_query_strings']),
                'wpmlParameterCacheActive' => !empty($this->get_wpml_parameter_cache_contract()['enabled']),
                'wpmlParameterLanguage'   => (string) ($query_evaluation['wpml_parameter_language'] ?? ''),
                'cachePaths'              => $cache_paths,
                'simulationNote'          => 'Inspection simulates an anonymous frontend request. Admin login state and browser cookies are ignored.',
            );
        }

        private function get_current_request_scheme()
        {
            $is_ssl = ultracache_server_flag_enabled('HTTPS')
                || ('443' === ultracache_server_value('SERVER_PORT'));

            if ($is_ssl) {
                return 'https';
            }

            $forwarded_proto_parts = explode(',', ultracache_server_value('HTTP_X_FORWARDED_PROTO'));
            $forwarded_proto = strtolower(trim((string) reset($forwarded_proto_parts)));
            if ('https' === $forwarded_proto) {
                return 'https';
            }

            $forwarded_scheme = strtolower(trim((string) ultracache_server_value('HTTP_X_FORWARDED_SCHEME')));
            if ('https' === $forwarded_scheme) {
                return 'https';
            }

            $forwarded_ssl = strtolower(trim((string) ultracache_server_value('HTTP_X_FORWARDED_SSL')));
            if (in_array($forwarded_ssl, array('on', '1', 'true', 'https'), true)) {
                return 'https';
            }

            $frontend_https = strtolower(trim((string) ultracache_server_value('HTTP_FRONT_END_HTTPS')));
            if (in_array($frontend_https, array('on', '1', 'true'), true)) {
                return 'https';
            }

            $cloudfront_proto = strtolower(trim((string) ultracache_server_value('HTTP_CLOUDFRONT_FORWARDED_PROTO')));
            if ('https' === $cloudfront_proto) {
                return 'https';
            }

            $cf_visitor = (string) ultracache_server_value('HTTP_CF_VISITOR');
            if (false !== stripos($cf_visitor, '"scheme":"https"')) {
                return 'https';
            }

            return 'http';
        }

        private function get_current_request_url()
        {
            if (!empty($this->collector_request_url)) { return $this->collector_request_url; }
            if (empty($_SERVER['HTTP_HOST']) || empty($_SERVER['REQUEST_URI'])) {
                return '';
            }

            $scheme_value = $this->get_current_request_scheme();
            $scheme = $scheme_value . '://';
            $raw_host = ultracache_server_value('HTTP_HOST');
            $host = ultracache_get_validated_http_host($raw_host, 'engine_current_request_url');
            if ('' === $host) {
                return '';
            }

            $uri = ultracache_server_value('REQUEST_URI');
            $authority = wp_parse_url($scheme . $raw_host);
            $port = is_array($authority) && !empty($authority['port']) ? ':' . (int) $authority['port'] : '';
            $url = $scheme . $host . $port . $uri;
            $parts = wp_parse_url($url);
            if (!is_array($parts) || empty($parts['host'])) {
                return esc_url_raw($url);
            }

            $path = isset($parts['path']) ? '/' . ltrim((string) $parts['path'], '/') : '/';
            $query = '';
            if (!empty($parts['query'])) {
                parse_str((string) $parts['query'], $query_vars);
                unset($query_vars['ultracache_revalidate'], $query_vars['ultracache_rt'], $query_vars['ultracache_rv'], $query_vars['ultracache_store_profile'], $query_vars['ultracache_callback_profile'], $query_vars['ultracache_store_profile_verbose'], $query_vars['ultracache_store_profile_verbose_settings'], $query_vars['ultracache_profile_bypass'], $query_vars['ultracache_profile_run'], $query_vars['ultracache_runtime_js_scan'], $query_vars['ultracache_runtime_js_scan_id'], $query_vars['ultracache_runtime_js_scan_token'], $query_vars['ultracache_runtime_js_scan_nonce'], $query_vars['ultracache_runtime_js_scan_mode'], $query_vars['ultracache_runtime_js_scan_context']);
                if (!empty($query_vars)) {
                    ksort($query_vars);
                    $query = http_build_query($query_vars);
                }
            }

            return esc_url_raw($scheme . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . $path . ($query ? '?' . $query : ''));
        }

        private function evaluate_preload_cache_bypass($url, array $args = array())
        {
            $this->last_bypass_reason = '';
            $settings = $this->get_settings();
            $ignore_runtime_bypass = !empty($args['ignore_runtime_bypass']);

            // Preloading is requested work. The automatic frontend delivery
            // switch is checked by its request path, not by this URL policy.
            if (!$ignore_runtime_bypass && defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
                $this->last_bypass_reason = 'donotcachepage';
                return true;
            }

            if ($this->is_woocommerce_dynamic_request($url, $settings)) {
                return true;
            }

            if (empty($url) || !$this->is_cacheable_local_url($url)) {
                $this->last_bypass_reason = 'non-local-url';
                return true;
            }

            $parts = wp_parse_url($url);
            $path = isset($parts['path']) ? $this->normalize_path_value((string) $parts['path']) : '/';
            $query = isset($parts['query']) ? (string) $parts['query'] : '';
            if ($this->has_invalid_internal_control_request($query)) {
                $this->last_bypass_reason = 'invalid-internal-control';
                return true;
            }

            $excluded_paths = !empty($settings['excluded_paths']) && is_array($settings['excluded_paths']) ? $settings['excluded_paths'] : array();
            $excluded_paths = $this->merge_hard_security_excluded_paths($excluded_paths);
            if ($this->path_matches_any_rule($path, $excluded_paths)) {
                $this->last_bypass_reason = 'excluded-path';
                return true;
            }

            $excluded_query_args = !empty($settings['excluded_query_args']) && is_array($settings['excluded_query_args']) ? $settings['excluded_query_args'] : array();
            $excluded_query_args = $this->normalize_configured_excluded_query_args($excluded_query_args);
            if ('' !== $query) {
                if ($this->query_contains_excluded_keys($query, $excluded_query_args)) {
                    $this->last_bypass_reason = 'excluded-query-arg';
                    return true;
                }

                $query_evaluation = $this->evaluate_query_for_cache($query, $settings);
                if (empty($query_evaluation['cacheable'])) {
                    $this->last_bypass_reason = sanitize_key((string) ($query_evaluation['reason'] ?? 'query-arg-not-allowlisted'));
                    return true;
                }
            }

            return false;
        }

        /**
         * Evaluate a preload target using the same canonical eligibility states.
         *
         * @param string $url  Absolute local URL.
         * @param array  $args Preload evaluation options.
         * @return array<string,mixed>
         */
        private function get_preload_cache_eligibility_decision($url, array $args = array())
        {
            $bypass = $this->evaluate_preload_cache_bypass($url, $args);
            $reason = $bypass ? (string) $this->last_bypass_reason : 'cacheable';

            return $this->remember_cache_eligibility_decision(
                $this->build_cache_eligibility_decision(!$bypass, $reason, 'preload')
            );
        }

        /**
         * Backward-compatible preload boolean adapter.
         *
         * @param string $url  Absolute local URL.
         * @param array  $args Preload evaluation options.
         * @return bool
         */
        private function should_bypass_preload_url($url, array $args = array())
        {
            $decision = $this->get_preload_cache_eligibility_decision($url, $args);
            return empty($decision['cacheable']);
        }
}
