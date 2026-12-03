<?php
/**
 * Canonical frontend request policy helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/cookie-policy-catalogue.php';

/**
 * Logged-in frontend requests must receive the normal WordPress output without
 * UltraCache frontend performance transformations.
 *
 * Browser Runtime Scan anonymous passes run in a credentialless browser frame,
 * so WordPress resolves them as anonymous from the beginning of the request.
 * No user impersonation is performed here or by the scanner.
 *
 * @return bool
 */
function ultracache_should_bypass_logged_in_frontend_optimizations()
{
    // Warm finalization may run inside an authenticated admin/REST request while
    // transforming HTML that was rendered by a separate anonymous frontend
    // source loopback. In that narrowly scoped context the source document is
    // public visitor HTML and must receive the normal frontend transformations.
    if (!empty($GLOBALS['ultracache_anonymous_public_cache_transform'])) {
        return false;
    }

    return function_exists('is_user_logged_in') && is_user_logged_in();
}

/** An original cold response uses native assets; captured workers still optimize. */
function ultracache_is_first_visit_background_response()
{
    return empty($GLOBALS['ultracache_anonymous_public_cache_transform'])
        && !empty($GLOBALS['ultracache_first_visit_background_response']);
}

function ultracache_should_bypass_frontend_optimizations()
{
    // This authenticated operation returns cookies/JSON, not a page to analyze.
    if (class_exists('Ultra_Cache_Guest_Publication', false) && Ultra_Cache_Guest_Publication::is_issuer()) { return true; }
    // A validated ESI endpoint owns its fragment output. The surrounding
    // WordPress output buffer must not treat it as a complete public page
    // (CSS manifest lookup, bundle scheduling, fonts and page helpers).
    // These actions run after endpoint token and transport checks, so an
    // untrusted query argument cannot disable normal page transformations.
    if (function_exists('did_action') && (did_action('ultracache_before_esi_fragment_render')
        || did_action('ultracache_litespeed_esi_before_fragment_render'))) {
        return true;
    }

    return ultracache_should_bypass_logged_in_frontend_optimizations()
        || ultracache_is_first_visit_background_response();
}

/**
 * Query arguments used only by Browser Runtime Scan control/diagnostic requests.
 *
 * @return array<int,string>
 */
function ultracache_runtime_js_scan_control_query_args()
{
    return array(
        'ultracache_runtime_js_scan',
        'ultracache_runtime_js_scan_id',
        'ultracache_runtime_js_scan_token',
        'ultracache_critical_css_frame',
        'ultracache_critical_css_source',
        'uc_critical_mode',
        'ultracache_runtime_js_scan_nonce',
        'ultracache_runtime_js_scan_mode',
        'ultracache_runtime_js_scan_context',
        'ultracache_rt',
    );
}

/**
 * Normalize a same-site scan target while removing scanner-only query arguments.
 *
 * @param string $url Target URL.
 * @return string
 */
function ultracache_runtime_js_scan_normalize_target_url($url)
{
    $url = trim((string) $url);
    if ('' === $url) {
        return '';
    }

    if (0 === strpos($url, '/')) {
        $url = home_url($url);
    } elseif (!preg_match('#^https?://#i', $url)) {
        $url = home_url('/' . ltrim($url, '/'));
    }

    $url = esc_url_raw($url);
    if ('' === $url) {
        return '';
    }

    $home = wp_parse_url(home_url('/'));
    $parts = wp_parse_url($url);
    if (!is_array($home) || !is_array($parts) || empty($parts['host'])) {
        return '';
    }

    $home_scheme = strtolower((string) ($home['scheme'] ?? 'http'));
    $scheme = strtolower((string) ($parts['scheme'] ?? $home_scheme));
    $host = strtolower((string) $parts['host']);
    $port = isset($parts['port']) ? (int) $parts['port'] : 0;
    if (!in_array($scheme, array('http', 'https'), true)) {
        return '';
    }

    if (function_exists('ultracache_is_strict_frontend_loopback_url')) {
        if (!ultracache_is_strict_frontend_loopback_url($url)) {
            return '';
        }
    } else {
        $home_host = strtolower((string) ($home['host'] ?? ''));
        $home_port = isset($home['port']) ? (int) $home['port'] : 0;
        if ('' === $home_host || $host !== $home_host || $port !== $home_port) {
            return '';
        }
    }

    $clean = remove_query_arg(ultracache_runtime_js_scan_control_query_args(), $url);
    $parts = wp_parse_url($clean);
    if (!is_array($parts)) {
        return '';
    }

    $path = isset($parts['path']) && '' !== (string) $parts['path'] ? (string) $parts['path'] : '/';
    $query = array();
    if (!empty($parts['query'])) {
        parse_str((string) $parts['query'], $query);
        if (is_array($query)) {
            ksort($query);
        } else {
            $query = array();
        }
    }

    $clean_scheme = strtolower((string) ($parts['scheme'] ?? $scheme));
    $clean_host = strtolower((string) ($parts['host'] ?? $host));
    $clean_port = isset($parts['port']) ? (int) $parts['port'] : $port;
    if (!in_array($clean_scheme, array('http', 'https'), true) || '' === $clean_host) {
        return '';
    }

    $authority = $clean_scheme . '://' . $clean_host;
    if ($clean_port > 0) {
        $authority .= ':' . $clean_port;
    }
    $normalized = $authority . $path;
    if (!empty($query)) {
        $normalized .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    return esc_url_raw($normalized);
}

/**
 * Build the current frontend request URL against the canonical home origin.
 *
 * @return string
 */
function ultracache_runtime_js_scan_current_request_url()
{
    $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_url(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '/';
    if ('' === $request_uri || '/' !== $request_uri[0]) {
        $request_uri = '/' . ltrim($request_uri, '/');
    }

    $home = wp_parse_url(home_url('/'));
    if (!is_array($home) || empty($home['host'])) {
        return '';
    }

    $url = strtolower((string) ($home['scheme'] ?? 'http')) . '://' . strtolower((string) $home['host']);
    if (!empty($home['port'])) {
        $url .= ':' . (int) $home['port'];
    }
    $url .= $request_uri;

    return ultracache_runtime_js_scan_normalize_target_url($url);
}

/**
 * Detect WordPress authentication cookies on a scanner request.
 *
 * @return bool
 */
function ultracache_runtime_js_scan_has_auth_cookie()
{
    foreach (array_keys((array) $_COOKIE) as $cookie_name) {
        $cookie_name = (string) $cookie_name;
        if (0 === strpos($cookie_name, 'wordpress_logged_in_') || 0 === strpos($cookie_name, 'wordpress_sec_')) {
            return true;
        }
        if (preg_match('/^wordpress_[a-f0-9]{32}$/i', $cookie_name)) {
            return true;
        }
    }

    return false;
}

/**
 * Return a stable token identity for a normalized frontend scan URL.
 *
 * WordPress canonical redirects commonly normalize a pretty-permalink path from
 * `/example` to `/example/`. The Browser Runtime Scan token must survive that
 * same-site canonical redirect, otherwise the redirected request cannot enable
 * the collector and the admin-side iframe waits forever for a report.
 *
 * Only the trailing slash of a non-root path is ignored. Scheme, host, port,
 * path content, and normalized query arguments remain part of the identity.
 *
 * @param string $url Target URL.
 * @return string
 */
function ultracache_runtime_js_scan_target_identity_url($url)
{
    $normalized = ultracache_runtime_js_scan_normalize_target_url($url);
    if ('' === $normalized) {
        return '';
    }

    $parts = wp_parse_url($normalized);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }

    $path = isset($parts['path']) && '' !== (string) $parts['path'] ? (string) $parts['path'] : '/';
    if ('/' !== $path) {
        $path = untrailingslashit($path);
        if ('' === $path) {
            $path = '/';
        }
    }

    $identity = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    if (!empty($parts['port'])) {
        $identity .= ':' . (int) $parts['port'];
    }
    $identity .= $path;
    if (!empty($parts['query'])) {
        $identity .= '?' . (string) $parts['query'];
    }

    return esc_url_raw($identity);
}

/**
 * Mint a short-lived diagnostic grant for one scan, purpose and same-site URL.
 * The default scope enables only the anonymous Runtime JS collector. Cookie
 * observations use a distinct scope and validate the durable work owner.
 *
 * @param string $scan_id Scan id.
 * @param string $target_url Target URL.
 * @param string $measurement_stage Measurement purpose bound to the scan token.
 * @param string $scope Diagnostic consumer; scopes cannot authorize one another.
 * @return string
 */
function ultracache_runtime_js_scan_mint_token($scan_id, $target_url, $measurement_stage = 'manual', $scope = 'runtime-js')
{
    $scan_id = sanitize_key((string) $scan_id);
    $target_identity = ultracache_runtime_js_scan_target_identity_url($target_url);
    if ('' === $scan_id || strlen($scan_id) > 64 || '' === $target_identity || !in_array($scope, array('runtime-js', 'cookie-observation', 'part-observation'), true)) {
        return '';
    }

    // Authorization must survive ordinary Object Cache eviction or recovery.
    // Sign its context instead of storing that context in an ephemeral transient.
    $record = wp_json_encode(array(
        'scan_id' => $scan_id,
        'measurement_stage' => in_array($measurement_stage, array('baseline', 'optimized'), true) ? $measurement_stage : 'manual',
        'target_hash' => hash('sha256', $target_identity),
        'expires_at' => time() + 300,
        'id' => wp_generate_password(24, false, false),
        'scope' => $scope,
    ));
    if (!is_string($record) || '' === $record) { return ''; }
    $payload = rtrim(strtr(base64_encode($record), '+/', '-_'), '=');
    return $payload . '.' . hash_hmac('sha256', 'ultracache-runtime-js-scan|' . $payload, wp_salt('auth'));
}

/** Verify purpose-bound diagnostic authorization and consume one durable grant. */
function ultracache_runtime_js_scan_verify_token($token, $scan_id, $request_url, &$context = null, $scope = 'runtime-js')
{
    $context = null;
    $token = sanitize_text_field((string) $token);
    $scan_id = sanitize_key((string) $scan_id);
    $request_identity = ultracache_runtime_js_scan_target_identity_url($request_url);
    $parts = explode('.', $token);
    if (2 !== count($parts) || '' === $scan_id || '' === $request_identity) { return false; }
    $signature = hash_hmac('sha256', 'ultracache-runtime-js-scan|' . $parts[0], wp_salt('auth'));
    if (!hash_equals($signature, $parts[1])) { return false; }
    $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
    $record = false !== $decoded ? json_decode($decoded, true) : null;
    if (!is_array($record)
        || !in_array($scope, array('runtime-js', 'cookie-observation', 'part-observation'), true)
        || ($record['scope'] ?? 'runtime-js') !== $scope
        || !hash_equals((string) ($record['scan_id'] ?? ''), $scan_id)
        || !hash_equals((string) ($record['target_hash'] ?? ''), hash('sha256', $request_identity))
        || (int) ($record['expires_at'] ?? 0) < time()) { return false; }

    // Keep the existing three-use replay protection. The atomic database-backed
    // grants already enforce it; a second transient counter and mutex are not
    // needed, and would make authorization depend on cache availability again.
    if (!function_exists('ultracache_acquire_lock')) { return false; }
    $lock_name = 'ultracache_rtscan_use_' . hash('sha256', $token);
    $owner = wp_generate_uuid4();
    for ($slot = 0; $slot < 3; $slot++) {
        $now = time();
        if ((int) $record['expires_at'] < $now) { return false; }
        if (ultracache_acquire_lock($lock_name . ':grant' . $slot, $owner, max(1, (int) $record['expires_at'] - $now + 1))) {
            $context = array('measurement_stage' => (string) $record['measurement_stage']);
            return true;
        }
    }
    return false;
}

/**
 * Normalize one cookie-pattern list shared by request and response policy.
 *
 * @param array|string $patterns Cookie-name patterns.
 * @return array<int,string>
 */
function ultracache_normalize_cookie_pattern_list($patterns)
{
    $normalized = array();
    foreach ((array) $patterns as $pattern) {
        if (is_array($pattern) || is_object($pattern)) {
            continue;
        }

        $pattern = trim((string) $pattern);
        if ('' === $pattern) {
            continue;
        }

        $pattern = preg_replace('/[\x00-\x1F\x7F]/', '', $pattern);
        $pattern = is_string($pattern) ? preg_replace('/[^A-Za-z0-9_\-.\*]/', '', $pattern) : '';
        $pattern = trim((string) $pattern);
        if ('' === $pattern || '*' === $pattern) {
            continue;
        }

        $normalized[strtolower($pattern)] = $pattern;
    }

    return array_values($normalized);
}

/**
 * Match one cookie name against one UltraCache cookie pattern.
 *
 * @param string $cookie_name Cookie name.
 * @param string $pattern     Pattern.
 * @return bool
 */
function ultracache_cookie_name_matches_pattern($cookie_name, $pattern)
{
    $cookie_name = strtolower(trim((string) $cookie_name));
    $pattern = strtolower(trim((string) $pattern));
    if ('' === $cookie_name || '' === $pattern || '*' === $pattern) {
        return false;
    }

    if (false !== strpos($pattern, '*')) {
        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/i';
        return 1 === preg_match($regex, $cookie_name);
    }

    return false !== strpos($cookie_name, $pattern);
}

/**
 * Match one cookie name against any UltraCache cookie pattern.
 *
 * @param string $cookie_name Cookie name.
 * @param array  $patterns    Patterns.
 * @return bool
 */
function ultracache_cookie_name_matches_any_pattern($cookie_name, array $patterns)
{
    foreach ($patterns as $pattern) {
        if (ultracache_cookie_name_matches_pattern($cookie_name, $pattern)) {
            return true;
        }
    }

    return false;
}

/**
 * Classify response cookie names using Cacheability Policy v2.
 *
 * @param array $cookie_names Cookie names only; values are never inspected or persisted.
 * @param array $settings     Runtime settings.
 * @return array<string,mixed>
 */
function ultracache_response_cookie_cache_policy(array $cookie_names, array $settings)
{
    $cookie_names = array_values(array_unique(array_filter(array_map('strval', $cookie_names))));
    if (empty($cookie_names)) {
        return array(
            'decision' => 'none',
            'reason' => 'no-response-cookies',
            'matchedCookies' => array(),
            'knownSafe' => false,
        );
    }

    $known_safe = true;
    foreach ($cookie_names as $cookie_name) {
        $rule = ultracache_cookie_policy_rule_for_name($cookie_name, (array) ($settings['cookie_policy_rules'] ?? array()));
        if ('private' === ($rule['action'] ?? '')) {
            return array('decision' => 'reject', 'reason' => 'cookie-policy-private-response-cookie',
                'matchedCookies' => array($cookie_name), 'knownSafe' => false);
        }
        $known_safe = $known_safe && 'shared' === ($rule['action'] ?? '');
    }

    return array(
        // The common policy classifies names. Set-Cookie values are never stored.
        'decision' => 'allow',
        'reason' => $known_safe ? 'known-safe-response-cookie' : 'public-response-cookie',
        'matchedCookies' => array(),
        'knownSafe' => $known_safe,
    );
}

/**
 * Extract cookie names from one or more Set-Cookie header values.
 *
 * @param string|array $header_values Set-Cookie values.
 * @return array<int,string>
 */
function ultracache_extract_set_cookie_names($header_values)
{
    $names = array();
    foreach ((array) $header_values as $header_value) {
        $header_value = trim((string) $header_value);
        if ('' === $header_value) {
            continue;
        }

        // Requests normally preserves separate values. Read the first literal
        // name without treating punctuation inside it as a field separator.
        $equals = strpos($header_value, '=');
        if (false === $equals) { continue; }
        $first_name = trim(substr($header_value, 0, $equals));
        if (ultracache_cookie_policy_valid_name($first_name)) { $names[$first_name] = $first_name; }
        // Retain support for clients which join subsequent Set-Cookie fields.
        if (preg_match_all('/,\s*([^;=,]+?)=/u', substr($header_value, $equals + 1), $matches)) {
            foreach ((array) ($matches[1] ?? array()) as $name) {
                $name = trim($name);
                // Preserve the same literal identity used by request rules;
                // punctuation must not turn a Private cookie into another name.
                if (ultracache_cookie_policy_valid_name($name)) {
                    $names[$name] = $name;
                }
            }
        }
    }

    return array_values($names);
}

/**
 * Extract Set-Cookie names from one WordPress HTTP API response.
 *
 * @param array|WP_Error $response WordPress HTTP response.
 * @return array<int,string>
 */
function ultracache_get_http_response_set_cookie_names($response)
{
    if (is_wp_error($response)) {
        return array();
    }

    return ultracache_extract_set_cookie_names(wp_remote_retrieve_header($response, 'set-cookie'));
}
