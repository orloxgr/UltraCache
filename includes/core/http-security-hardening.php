<?php
/**
 * HTTP trust hardening for UltraCache internal control requests.
 *
 * This layer only narrows existing HTTP/loopback policy. It does not create
 * new trusted origins or relax the configured infrastructure socket contract.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Return one canonical HTTP(S) origin tuple.
 *
 * @param string $url Absolute URL.
 * @return array<string,mixed>|false
 */
function ultracache_http_hardening_origin_tuple($url)
{
    $parts = wp_parse_url(trim((string) $url));
    if (!is_array($parts)) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = function_exists('ultracache_normalize_host')
        ? ultracache_normalize_host((string) ($parts['host'] ?? ''))
        : strtolower(trim((string) ($parts['host'] ?? '')));

    if (!in_array($scheme, array('http', 'https'), true) || '' === $host) {
        return false;
    }
    if (!empty($parts['user']) || !empty($parts['pass'])) {
        return false;
    }

    $port = isset($parts['port'])
        ? (int) $parts['port']
        : (function_exists('ultracache_get_default_port_for_scheme')
            ? (int) ultracache_get_default_port_for_scheme($scheme)
            : ('https' === $scheme ? 443 : 80));

    if ($port <= 0 || $port > 65535) {
        return false;
    }

    return array(
        'scheme' => $scheme,
        'host'   => $host,
        'port'   => $port,
        'key'    => $scheme . '|' . $host . '|' . $port,
    );
}

/**
 * Return exact configured frontend origins as scheme+host+port tuples.
 *
 * @return array<string,bool>
 */
function ultracache_http_hardening_trusted_frontend_origins()
{
    $origins = array();
    $entries = array();

    if (function_exists('ultracache_get_public_site_topology')) {
        $topology = ultracache_get_public_site_topology();
        if (is_array($topology) && is_array($topology['multilingualPublicUrls'] ?? null)) {
            $entries = $topology['multilingualPublicUrls'];
        }
    }

    if (empty($entries)) {
        foreach (array(
            function_exists('home_url') ? home_url('/') : '',
            function_exists('site_url') ? site_url('/') : '',
        ) as $url) {
            $tuple = ultracache_http_hardening_origin_tuple($url);
            if (is_array($tuple)) {
                $origins[$tuple['key']] = true;
            }
        }
        return $origins;
    }

    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }

        $scheme = strtolower((string) ($entry['scheme'] ?? ''));
        $host = function_exists('ultracache_normalize_host')
            ? ultracache_normalize_host((string) ($entry['host'] ?? ''))
            : strtolower(trim((string) ($entry['host'] ?? '')));
        if (!in_array($scheme, array('http', 'https'), true) || '' === $host) {
            continue;
        }

        $port = (int) ($entry['port'] ?? 0);
        if ($port <= 0) {
            $port = function_exists('ultracache_get_default_port_for_scheme')
                ? (int) ultracache_get_default_port_for_scheme($scheme)
                : ('https' === $scheme ? 443 : 80);
        }
        if ($port <= 0 || $port > 65535) {
            continue;
        }

        $origins[$scheme . '|' . $host . '|' . $port] = true;
    }

    return $origins;
}

/**
 * Enforce exact frontend origin identity on the existing strict loopback gate.
 *
 * @param bool   $allowed Existing guard decision.
 * @param string $url     Requested URL.
 * @return bool
 */
function ultracache_http_hardening_filter_strict_loopback_url($allowed, $url)
{
    if (!$allowed) {
        return false;
    }

    $tuple = ultracache_http_hardening_origin_tuple($url);
    if (!is_array($tuple)) {
        return false;
    }

    $trusted = ultracache_http_hardening_trusted_frontend_origins();
    return isset($trusted[$tuple['key']]);
}

/**
 * Return whether a request carries UltraCache internal control credentials.
 *
 * @param string $url  Request URL.
 * @param array  $args WordPress HTTP args.
 * @return bool
 */
function ultracache_http_hardening_has_internal_credentials($url, array $args)
{
    $headers = $args['headers'] ?? array();
    if (is_object($headers) && method_exists($headers, 'getAll')) {
        $headers = $headers->getAll();
    }

    foreach ((array) $headers as $name => $value) {
        $name = strtolower(trim((string) $name));
        if (0 !== strpos($name, 'x-ultracache-')) {
            continue;
        }

        if (is_array($value)) {
            $value = implode(',', array_map('strval', $value));
        }
        if ('' !== trim((string) $value)) {
            return true;
        }
    }

    $query = (string) wp_parse_url((string) $url, PHP_URL_QUERY);
    if ('' === $query) {
        return false;
    }

    $values = array();
    parse_str($query, $values);
    foreach (array(
        'ultracache_rt',
        'ultracache_runtime_js_scan_token',
        'ultracache_critical_css_frame',
        'ultracache_critical_css_source',
        'ultracache_runtime_js_scan_nonce',
        'ultracache_vcl_signature',
        'ultracache_signature',
    ) as $key) {
        if (isset($values[$key]) && '' !== trim((string) $values[$key])) {
            return true;
        }
    }

    return false;
}

/**
 * Force credential-bearing requests onto strict TLS and explicit redirects.
 *
 * @param array  $args Parsed WordPress HTTP args.
 * @param string $url  Request URL.
 * @return array
 */
function ultracache_http_hardening_filter_request_args($args, $url)
{
    if (!is_array($args) || !ultracache_http_hardening_has_internal_credentials($url, $args)) {
        return $args;
    }

    if (!array_key_exists('_ultracache_internal_redirect_limit', $args)) {
        $args['_ultracache_internal_redirect_limit'] = max(0, min(5, (int) ($args['redirection'] ?? 0)));
        $args['_ultracache_internal_redirect_hops'] = 0;
    }

    $args['redirection'] = 0;

    if (array_key_exists('sslverify', $args) && false === $args['sslverify']) {
        $args['_ultracache_blocked_tls_downgrade'] = true;
    }
    $args['sslverify'] = true;

    return $args;
}

/**
 * Stop an attempted insecure TLS retry before any second network request.
 *
 * @param mixed  $preempt     Existing preempted response.
 * @param array  $parsed_args Parsed WordPress HTTP args.
 * @param string $url         Request URL.
 * @return mixed
 */
function ultracache_http_hardening_block_tls_downgrade($preempt, $parsed_args, $url)
{
    if (null !== $preempt && false !== $preempt) {
        return $preempt;
    }

    if (!is_array($parsed_args) || empty($parsed_args['_ultracache_blocked_tls_downgrade'])) {
        return $preempt;
    }

    if (!ultracache_http_hardening_has_internal_credentials($url, $parsed_args)) {
        return $preempt;
    }

    return new WP_Error(
        'ultracache_internal_tls_downgrade_blocked',
        function_exists('__')
            ? __('UltraCache blocked an internal control request from retrying without TLS certificate verification.', 'ultracache')
            : 'UltraCache blocked an internal control request from retrying without TLS certificate verification.'
    );
}

/**
 * Follow only exact-origin GET/HEAD redirects for credential-bearing requests.
 *
 * WordPress automatic redirect handling is disabled for these requests because
 * Requests forwards the original headers to the redirect destination. This
 * callback preserves legitimate canonical redirects by reissuing only an exact
 * scheme+host+port hop after the normal UltraCache loopback gate accepts it.
 *
 * @param array|WP_Error $response    HTTP response.
 * @param array          $parsed_args Parsed WordPress HTTP args.
 * @param string         $url         Request URL.
 * @return array|WP_Error
 */
function ultracache_http_hardening_follow_internal_redirect($response, $parsed_args, $url)
{
    if (!is_array($parsed_args) || !ultracache_http_hardening_has_internal_credentials($url, $parsed_args)) {
        return $response;
    }
    if ($response instanceof WP_Error) {
        return $response;
    }

    $limit = max(0, min(5, (int) ($parsed_args['_ultracache_internal_redirect_limit'] ?? 0)));
    $hops = max(0, (int) ($parsed_args['_ultracache_internal_redirect_hops'] ?? 0));
    if ($limit <= 0 || $hops >= $limit) {
        return $response;
    }

    $method = strtoupper((string) ($parsed_args['method'] ?? 'GET'));
    if (!in_array($method, array('GET', 'HEAD'), true)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    if (!in_array($code, array(301, 302, 303, 307, 308), true)) {
        return $response;
    }

    $location = trim((string) wp_remote_retrieve_header($response, 'location'));
    if ('' === $location || !function_exists('ultracache_make_absolute_frontend_probe_url')) {
        return $response;
    }

    $next = ultracache_make_absolute_frontend_probe_url($location, $url);
    $current_origin = ultracache_http_hardening_origin_tuple($url);
    $next_origin = ultracache_http_hardening_origin_tuple($next);
    if (!is_array($current_origin) || !is_array($next_origin) || $current_origin['key'] !== $next_origin['key']) {
        return $response;
    }

    if (!function_exists('ultracache_is_trusted_loopback_url') || !ultracache_is_trusted_loopback_url($next)) {
        return $response;
    }

    $next_args = $parsed_args;
    $next_args['redirection'] = 0;
    $next_args['sslverify'] = true;
    $next_args['_ultracache_internal_redirect_hops'] = $hops + 1;
    unset($next_args['_ultracache_blocked_tls_downgrade']);

    return wp_safe_remote_request($next, $next_args);
}

if (function_exists('add_filter')) {
    add_filter('ultracache_is_strict_frontend_loopback_url', 'ultracache_http_hardening_filter_strict_loopback_url', PHP_INT_MAX, 2);
    add_filter('http_request_args', 'ultracache_http_hardening_filter_request_args', PHP_INT_MAX, 2);
    add_filter('pre_http_request', 'ultracache_http_hardening_block_tls_downgrade', PHP_INT_MAX, 3);
    add_filter('http_response', 'ultracache_http_hardening_follow_internal_redirect', PHP_INT_MAX, 3);
}
