<?php
/**
 * Lightweight Varnish configuration discovery orchestration.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Discovery_Trait
{
    /**
     * Test configured and locally derived HTTP listener candidates with
     * read-only requests. Control capability remains
     * unverified until the separate isolated canary succeeds.
     *
     * @return array
     */
    public static function discover_varnish_configuration()
    {
        self::reset_settings_cache();
        $settings = self::get_varnish_cli_settings();
        $home_url = home_url('/');
        $home = wp_parse_url($home_url);
        $site_host = self::normalize_varnish_discovery_host($home['host'] ?? '');
        $site_scheme = 'https' === strtolower((string) ($home['scheme'] ?? '')) ? 'https' : 'http';
        $home_request_target = isset($home['path']) && '' !== (string) $home['path'] ? (string) $home['path'] : '/';
        $timeout = max(1, (int) ($settings['timeout'] ?? 2));
        $method = 'PURGE' === strtoupper((string) ($settings['method'] ?? 'BAN')) ? 'PURGE' : 'BAN';

        if ('' === $site_host || !ultracache_is_trusted_loopback_url($home_url)) {
            return array(
                'success' => false,
                'verified' => false,
                'status' => 'site-url-unavailable',
                'message' => __('The canonical site URL is unavailable for Varnish discovery.', 'ultracache'),
            );
        }

        $hosts = self::get_varnish_discovery_hosts($settings);
        $ports = self::get_varnish_discovery_ports($settings);
        $candidates = array();
        $authentication_candidate = array();

        if ('http' === (string) ($settings['mode'] ?? 'http')) {
            foreach ((array) ($settings['servers'] ?? array()) as $terminal) {
                $configured = self::parse_varnish_discovery_http_endpoint($terminal);
                if (empty($configured)) {
                    continue;
                }
                $configured['source'] = 'configured';
                $candidates[] = $configured;
            }
        }

        foreach ($hosts as $host_info) {
            foreach ($ports as $port) {
                $candidates[] = array(
                    'scheme' => in_array((int) $port, array(443, 8443), true) ? 'https' : 'http',
                    'host' => (string) ($host_info['host'] ?? ''),
                    'port' => (int) $port,
                    'source' => (string) ($host_info['source'] ?? 'server'),
                );
            }
        }

        $candidates = self::deduplicate_varnish_discovery_candidates($candidates);

        self::begin_varnish_test_run();
        try {
            foreach ($candidates as $candidate) {
                $result = self::probe_varnish_discovery_listener(
                    $candidate,
                    $site_host,
                    $site_scheme,
                    $home_request_target,
                    $timeout
                );

                if (!empty($result['accepted'])) {
                    $endpoint = (string) ($result['endpoint'] ?? '');
                    return array(
                        'success' => true,
                        'verified' => false,
                        'status' => 'candidate-found',
                        'message' => sprintf(
                            /* translators: %s: Varnish endpoint. */
                            __('Found a Varnish listener candidate at %s. The control method and exact invalidation remain unverified until the isolated canary test succeeds.', 'ultracache'),
                            $endpoint
                        ),
                        'configuration' => array(
                            'varnishConnectionConfigured' => true,
                            'varnishCliMode' => 'http',
                            'varnishCliServers' => $endpoint,
                            'varnishCliTimeoutSeconds' => $timeout,
                            'varnishCliMethod' => $method,
                            'varnishInvalidationStrategy' => (string) ($settings['invalidationStrategy'] ?? strtolower($method)),
                            'varnishFlushScope' => (string) ($settings['flushScope'] ?? 'auto'),
                        ),
                    );
                }

                if (empty($authentication_candidate) && !empty($result['authenticationRequired'])) {
                    $authentication_candidate = array(
                        'endpoint' => (string) ($result['endpoint'] ?? ''),
                        'method' => $method,
                    );
                }
            }
        } finally {
            self::end_varnish_test_run();
        }

        if (!empty($authentication_candidate['endpoint'])) {
            $method = in_array((string) ($authentication_candidate['method'] ?? ''), array('PURGE', 'BAN'), true)
                ? (string) $authentication_candidate['method']
                : 'PURGE';
            return array(
                'success' => true,
                'verified' => false,
                'status' => 'http-token-required',
                'message' => __('A Varnish HTTP listener was found, but it requires a token or control key.', 'ultracache'),
                'configuration' => array(
                    'varnishConnectionConfigured' => true,
                    'varnishCliMode' => 'http',
                    'varnishCliServers' => (string) $authentication_candidate['endpoint'],
                    'varnishCliTimeoutSeconds' => $timeout,
                    'varnishCliMethod' => $method,
                    'varnishInvalidationStrategy' => (string) ($settings['invalidationStrategy'] ?? strtolower($method)),
                    'varnishFlushScope' => (string) ($settings['flushScope'] ?? 'auto'),
                ),
                'requiresToken' => true,
            );
        }

        return array(
            'success' => false,
            'verified' => false,
            'status' => 'not-found',
            'message' => __('No tested HTTP listener returned Varnish evidence.', 'ultracache'),
        );
    }
}
