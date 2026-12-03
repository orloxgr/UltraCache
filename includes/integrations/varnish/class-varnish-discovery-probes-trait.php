<?php
/**
 * Lightweight Varnish discovery HTTP probes.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Discovery_Probes_Trait
{
    /**
     * Read portable Varnish evidence from one HTTP response.
     *
     * @param array|WP_Error $response HTTP response.
     * @return array
     */
    private static function get_varnish_discovery_http_evidence($response)
    {
        if (is_wp_error($response)) {
            return array(
                'detected' => false,
                'xVarnish' => '',
                'via' => '',
                'server' => '',
                'age' => '',
            );
        }

        $x_varnish = self::get_varnish_response_header($response, 'x-varnish');
        $via = self::get_varnish_response_header($response, 'via');
        $server = self::get_varnish_response_header($response, 'server');
        $x_cache = self::get_varnish_response_header($response, 'x-cache');
        $x_cache_status = self::get_varnish_response_header($response, 'x-cache-status');
        $x_varnish_cache = self::get_varnish_response_header($response, 'x-varnish-cache');
        $combined = strtolower($via . ' ' . $server . ' ' . $x_cache . ' ' . $x_cache_status . ' ' . $x_varnish_cache);

        return array(
            'detected' => '' !== $x_varnish || false !== strpos($combined, 'varnish'),
            'xVarnish' => $x_varnish,
            'via' => $via,
            'server' => $server,
            'age' => self::get_varnish_response_header($response, 'age'),
        );
    }

    /**
     * Identify a listener using portable Varnish evidence, without proving control capability.
     *
     * @param array|WP_Error $response HTTP response.
     * @return array
     */
    private static function classify_varnish_discovery_listener_response($response)
    {
        if (is_wp_error($response)) {
            return array(
                'accepted' => false,
                'httpCode' => 0,
                'detail' => self::sanitize_varnish_string($response->get_error_message()),
                'varnishEvidence' => false,
                'authenticationRequired' => false,
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $message = trim((string) wp_remote_retrieve_response_message($response));
        $body = trim((string) wp_remote_retrieve_body($response));
        $summary = trim(wp_strip_all_tags($body));
        $summary = preg_replace('/\s+/', ' ', (string) $summary);
        $summary = self::sanitize_varnish_string($summary);
        if (function_exists('mb_substr')) {
            $summary = mb_substr($summary, 0, 240, 'UTF-8');
        } else {
            $summary = self::sanitize_varnish_string(substr($summary, 0, 240));
        }

        $evidence = self::get_varnish_discovery_http_evidence($response);
        $authentication_required = !empty($evidence['detected']) && in_array($code, array(401, 403, 407), true);
        // A 404/405 can still identify a control-only listener. This is always
        // an unverified candidate; only the separate canary can prove invalidation.
        $accepted = !empty($evidence['detected']) && $code >= 200 && $code < 500 && !$authentication_required;

        $detail = 'HTTP ' . $code . ('' !== $message ? ' ' . $message : '');
        if ('' !== $summary) {
            $detail .= ' · ' . $summary;
        } elseif ('' === $message) {
            $detail .= ' HEAD';
        }

        return array(
            'accepted' => $accepted,
            'httpCode' => $code,
            'detail' => self::sanitize_varnish_string($detail),
            'varnishEvidence' => !empty($evidence['detected']),
            'actionConfirmed' => false,
            'authenticationRequired' => $authentication_required,
        );
    }

    /**
     * Read a candidate listener without invalidation or configured credentials.
     *
     * @param array  $candidate      Candidate endpoint.
     * @param string $site_host      Canonical host.
     * @param string $site_scheme    Canonical public scheme.
     * @param string $request_target Canonical homepage request target.
     * @param int    $timeout        Timeout seconds.
     * @return array
     */
    private static function probe_varnish_discovery_listener(array $candidate, $site_host, $site_scheme, $request_target, $timeout)
    {
        $endpoint = self::build_varnish_discovery_endpoint_label(
            (string) ($candidate['scheme'] ?? 'http'),
            (string) ($candidate['host'] ?? ''),
            (int) ($candidate['port'] ?? 0)
        );
        if ('' === $endpoint) {
            return array('accepted' => false, 'httpCode' => 0, 'detail' => 'Invalid candidate endpoint.');
        }

        $request_target = '/' . ltrim((string) $request_target, '/');
        $headers = array(
            'Host' => (string) $site_host,
            'X-Forwarded-Proto' => (string) $site_scheme,
            'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
            'Accept-Encoding' => 'identity',
        );

        $response = ultracache_safe_configured_infrastructure_remote_request($endpoint . $request_target, array(
            'method' => 'HEAD',
            'timeout' => max(1, (int) $timeout),
            'redirection' => 0,
            'headers' => $headers,
            'cookies' => array(),
        ), 'configured_varnish_discovery_listener');

        $result = self::classify_varnish_discovery_listener_response($response);
        $result['endpoint'] = $endpoint;
        $result['method'] = 'HEAD';
        return $result;
    }
}
