<?php
/**
 * Versioned UltraCache HTTP/VCL contract helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Contract_Trait
{
    /**
     * Return the current optional HTTP/VCL contract version.
     *
     * @return int
     */
    private static function get_varnish_http_contract_version()
    {
        return 2;
    }

    /**
     * Validate the configured token as an HTTP field value, without provider policy.
     *
     * @param mixed $token Raw token.
     * @return string
     */
    private static function sanitize_varnish_http_contract_token($token)
    {
        $token = (string) $token;
        if ('' === $token || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $token)) {
            return '';
        }

        return $token;
    }

    /**
     * Normalize one comma-separated contract capability list.
     *
     * @param mixed $value Raw header value or list.
     * @return array<int,string>
     */
    private static function sanitize_varnish_http_contract_capabilities($value)
    {
        $items = is_array($value) ? $value : preg_split('/\s*,\s*/', strtolower((string) $value));
        $allowed = array(
            'exact-purge',
            'exact-ban',
            'batch-ban',
            'html-ban',
            'host-ban',
            'soft-purge',
            'origin-revalidation',
            'swr',
            'public-esi',
            'private-esi',
            'html-variants',
            'woocommerce-shared-parent',
            'public-selection',
        );
        $clean = array();
        foreach ((array) $items as $item) {
            $item = sanitize_key((string) $item);
            if (in_array($item, $allowed, true)) {
                $clean[$item] = true;
            }
        }

        return array_keys($clean);
    }

    /**
     * Return whether a contract capability was advertised.
     *
     * @param array  $contract   Contract result.
     * @param string $capability Capability key.
     * @return bool
     */
    private static function varnish_http_contract_has_capability(array $contract, $capability)
    {
        return in_array(
            sanitize_key((string) $capability),
            self::sanitize_varnish_http_contract_capabilities($contract['capabilities'] ?? array()),
            true
        );
    }

    /**
     * Send one bounded request to the optional UltraCache VCL contract.
     *
     * @param array  $endpoint          Normalized HTTP endpoint.
     * @param string $target_url        Direct endpoint URL.
     * @param string $host_header       WordPress virtual host.
     * @param int    $timeout_s         Timeout.
     * @param string $operation         Structured operation.
     * @param string $object_expression Optional obj.* BAN expression.
     * @param string $token             Shared HTTP control token.
     * @return array<string,mixed>
     */
    private static function send_varnish_http_contract_request(
        array $endpoint,
        $target_url,
        $host_header,
        $timeout_s,
        $operation,
        $object_expression = '',
        $token = '',
        ?array $public_selection = null,
        ?array $private_authority = null
    ) {
        $started_at = microtime(true);
        $endpoint_label = self::normalize_varnish_metrics_endpoint_label($endpoint);
        $operation = sanitize_key((string) $operation);
        $raw_token = (string) $token;
        $token = self::sanitize_varnish_http_contract_token($raw_token);
        $object_expression = trim((string) $object_expression);
        $allowed_operations = array(
            'capabilities',
            'exact-purge',
            'exact-ban',
            'batch-ban',
            'html-ban',
            'host-ban',
        );
        $authority_operation = in_array($operation, self::varnish_private_authority_operations(), true);
        if ($authority_operation) { $allowed_operations[] = $operation; }
        if (!in_array($operation, $allowed_operations, true)) {
            return array(
                'ok' => false,
                'contractAvailable' => false,
                'status' => 'unsupported-operation',
                'detail' => self::sanitize_varnish_string('Unsupported UltraCache VCL contract operation.'),
                'code' => 0,
            );
        }
        if ('' === $token) {
            $token_status = '' === $raw_token ? 'token-not-configured' : 'token-invalid';
            return array(
                'ok' => false,
                'contractAvailable' => false,
                'status' => $token_status,
                'detail' => self::sanitize_varnish_string(
                    'token-invalid' === $token_status
                        ? 'The optional UltraCache VCL contract token contains bytes that cannot be sent in an HTTP header.'
                        : 'The optional UltraCache VCL contract requires an HTTP token/control key.'
                ),
                'code' => 0,
            );
        }
        if ('' !== $object_expression) {
            if (preg_match('/[\r\n\x00-\x1F\x7F]/', $object_expression)) {
                return array(
                    'ok' => false,
                    'contractAvailable' => true,
                    'status' => 'invalid-expression',
                    'detail' => self::sanitize_varnish_string('The UltraCache VCL object expression contains invalid control bytes.'),
                    'code' => 0,
                );
            }
        }

        $headers = array(
            'Host' => strtolower(trim((string) $host_header)),
            'X-UltraCache-Contract' => (string) self::get_varnish_http_contract_version(),
            'X-UltraCache-Operation' => $operation,
            'X-UltraCache-Token' => $token,
        );
        if ('' !== $object_expression) {
            $headers['X-UltraCache-Object-Expression'] = $object_expression;
        }
        if ($authority_operation) {
            $authority_headers = self::varnish_private_authority_headers($operation, $private_authority ?? array());
            if (is_wp_error($authority_headers)) {
                return array('ok' => false, 'contractAvailable' => false, 'status' => 'invalid-private-authority',
                    'detail' => $authority_headers->get_error_message(), 'code' => 0);
            }
            $headers += $authority_headers;
        }
        if ('capabilities' === $operation) {
            $headers['X-UltraCache-Public-Selection-Scope'] = $public_selection['scope'] ?? Ultra_Cache_Public_Selection_Registration::scope();
        }
        if ('capabilities' === $operation && null !== $public_selection) {
            $headers['X-UltraCache-Public-Selection-Version'] = '1';
            $headers['X-UltraCache-Public-Selection-Enabled'] = !empty($public_selection['enabled']) ? '1' : '0';
            $headers['X-UltraCache-Public-Selection-WordPress-Policy'] = $public_selection['wordpressPolicy'];
            $headers['X-UltraCache-Public-Selection-Cookies'] = implode(',', $public_selection['names']);
            if (1 === ($public_selection['fragmentDeliveryVersion'] ?? null)) {
                $route = $public_selection['fragmentDeliveryRoute'] ?? '';
                if (!is_string($route) || !preg_match('~\A/(?:[^\x00-\x20\x7f?#\\\\]*/)?index[.]php\z~D', $route)
                    || !is_bool($public_selection['fragmentCachingEnabled'] ?? null)) {
                    return array('ok' => false, 'contractAvailable' => false, 'status' => 'invalid-fragment-delivery',
                        'detail' => 'The registered fragment route or caching control is invalid.', 'code' => 0);
                }
                $headers['X-UltraCache-Fragment-Delivery-Version'] = '1';
                $headers['X-UltraCache-Fragment-Delivery-Route'] = $route;
                $headers['X-UltraCache-Fragment-Caching-Enabled'] = $public_selection['fragmentCachingEnabled'] ? '1' : '0';
                $headers['X-UltraCache-Fragment-Subset'] = 'indices-v1';
                $headers['X-UltraCache-Fragment-Reuse'] = 'native-v1';
            }
            if (1 === ($public_selection['backendFeaturesVersion'] ?? null)) {
                $headers['X-UltraCache-Public-Selection-Backend-Features-Version'] = '1';
            }
            if (1 === ($public_selection['publicSourceVersion'] ?? null)) {
                $headers['X-UltraCache-Public-Selection-Public-Source-Version'] = '1';
            }
            if (1 === ($public_selection['publicSourceProjectionVersion'] ?? null)) {
                if (1 !== ($public_selection['publicSourceVersion'] ?? null)) {
                    return array('ok' => false, 'contractAvailable' => false, 'status' => 'invalid-public-projection',
                        'detail' => 'Public projection requires the public source contract.', 'code' => 0);
                }
                $headers['X-UltraCache-Public-Selection-Public-Source-Projection-Version'] = '1';
            }
            if (1 === ($public_selection['inlineVersion'] ?? null)) {
                if (1 !== ($public_selection['publicSourceProjectionVersion'] ?? null) || empty($public_selection['guestPolicy'])) {
                    return array('ok' => false, 'contractAvailable' => false, 'status' => 'invalid-inline-selection',
                        'detail' => 'Inline selection requires the public projection and guest contracts.', 'code' => 0);
                }
                $headers['X-UltraCache-Public-Selection-Inline-Version'] = '1';
            }
            if (1 === ($public_selection['personalSelectionVersion'] ?? null)) {
                if (1 !== ($public_selection['publicSourceProjectionVersion'] ?? null) || empty($public_selection['guestPolicy'])) {
                    return array('ok' => false, 'contractAvailable' => false, 'status' => 'invalid-personal-selection',
                        'detail' => 'Personal selection requires the public projection and guest contracts.', 'code' => 0);
                }
                $headers['X-UltraCache-Public-Selection-Personal-Version'] = '1';
            }
            if (!empty($public_selection['guestPolicy'])) {
                $headers['X-UltraCache-Public-Selection-Guest-Version'] = '1';
                $headers['X-UltraCache-Public-Selection-Guest-Policy'] = $public_selection['guestPolicy'];
            }
            if (1 === ($public_selection['guestPublicEsiVersion'] ?? null)) {
                $headers['X-UltraCache-Public-Selection-Guest-Public-ESI-Version'] = '1';
            }
            if (1 === ($public_selection['fragmentPublicSeedVersion'] ?? null)) {
                $headers['X-UltraCache-Fragment-Public-Seed-Version'] = '1';
            }
            if (!empty($public_selection['reusePolicy'])) {
                if (!is_string($public_selection['reusePolicy']) || !preg_match('/\A[a-f0-9]{64}\z/D', $public_selection['reusePolicy'])) {
                    return array('ok' => false, 'contractAvailable' => false, 'status' => 'invalid-private-authority',
                        'detail' => 'The private authority policy digest is invalid.', 'code' => 0);
                }
                $headers['X-UltraCache-Public-Selection-Reuse-Version'] = '1';
                $headers['X-UltraCache-Public-Selection-Reuse-Policy'] = $public_selection['reusePolicy'];
            }

        }

        $response = ultracache_safe_configured_infrastructure_remote_request($target_url, array(
            'method' => 'PURGE',
            'timeout' => max(1, min(15, (int) $timeout_s)),
            'blocking' => true,
            'redirection' => 0,
            'headers' => $headers,
            'body' => '',
        ), 'configured_varnish_contract_request');

        if (is_wp_error($response)) {
            $result = array(
                'ok' => false,
                'contractAvailable' => false,
                'status' => 'request-error',
                'detail' => self::sanitize_varnish_string($response->get_error_message()),
                'code' => 0,
            );
            self::record_varnish_endpoint_result(
                $endpoint_label,
                'http-contract',
                false,
                (microtime(true) - $started_at) * 1000,
                (string) $result['detail']
            );
            return $result;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $message = trim((string) wp_remote_retrieve_response_message($response));
        $version = absint(self::get_varnish_response_header($response, 'x-ultracache-vcl-contract'));
        $adapter = sanitize_key(self::get_varnish_response_header($response, 'x-ultracache-vcl-adapter'));
        $result_header = sanitize_key(self::get_varnish_response_header($response, 'x-ultracache-vcl-result'));
        $response_operation = sanitize_key(self::get_varnish_response_header($response, 'x-ultracache-vcl-operation'));
        $auth = sanitize_key(self::get_varnish_response_header($response, 'x-ultracache-vcl-auth'));
        $capabilities = self::sanitize_varnish_http_contract_capabilities(
            self::get_varnish_response_header($response, 'x-ultracache-vcl-capabilities')
        );
        // Version and authenticated operation semantics define compatibility;
        // the advertised adapter identifies its implementation, not approval.
        $contract_available = self::get_varnish_http_contract_version() === $version;
        $authenticated = $contract_available && 'token' === $auth;
        $ok = $contract_available
            && $authenticated
            && $code >= 200
            && $code < 300
            && 'ok' === $result_header
            && $operation === $response_operation;

        if ($ok) {
            $status = 'available';
        } elseif ($contract_available && 501 === $code) {
            $status = 'contract-disabled';
        } elseif ($contract_available && 403 === $code) {
            $status = 'authentication-failed';
        } elseif ($contract_available && 400 === $code) {
            $status = 'operation-rejected';
        } elseif (!$contract_available && $code >= 200 && $code < 300) {
            $status = 'contract-not-advertised';
        } else {
            $status = $contract_available ? 'contract-failed' : 'contract-unavailable';
        }

        $detail = 'HTTP ' . $code . ('' !== $message ? ' ' . $message : '') . ' · ' . $status;
        $result = array(
            'ok' => $ok,
            'contractAvailable' => $contract_available,
            'authenticated' => $authenticated,
            'status' => $status,
            'detail' => self::sanitize_varnish_string($detail),
            'code' => $code,
            'version' => $version,
            'adapter' => $adapter,
            'operation' => $response_operation,
            'result' => $result_header,
            'capabilities' => $capabilities,
            'publicSelection' => $ok ? self::read_varnish_public_selection_contract($response) : null,
            // Optional server execution metadata never grants content/cache authority.
            'parallelESI' => $ok && 'capabilities' === $operation
                ? self::read_varnish_parallel_esi_contract($response) : null,
        );
        if ($authority_operation) {
            $authority = $authenticated && $operation === $response_operation
                ? self::read_varnish_private_authority($response, $code, $private_authority, $host_header, $operation) : null;
            $result['privateAuthority'] = $authority;
            if ($ok && null === $authority) {
                $ok = $result['ok'] = false;
                $result['status'] = 'invalid-private-authority-response';
                $result['detail'] = 'The private authority response did not match its authenticated context.';
            }
        }
        self::record_varnish_endpoint_result(
            $endpoint_label,
            'http-contract',
            $ok,
            (microtime(true) - $started_at) * 1000,
            (string) $result['detail']
        );

        return $result;
    }

    private static function varnish_private_authority_operations()
    {
        return array('private-authority-context', 'private-mutation-begin', 'private-mutation-commit',
            'private-mutation-ack', 'private-generation-publish', 'private-tag-retire', 'delivery-reuse-context');
    }

    /** Internal owner calls only. No new public REST route or UI action. */
    public static function varnish_private_authority($endpoint_label, $operation, array $context, array $connection = array())
    {
        if (!in_array($operation, self::varnish_private_authority_operations(), true)) {
            return new WP_Error('ultracache_private_authority_operation', 'Unknown private authority operation.');
        }
        $connection = $connection ?: self::get_varnish_cli_settings();
        $endpoint_check = self::validate_varnish_http_endpoint($endpoint_label);
        $endpoint = !empty($endpoint_check['valid']) ? self::normalize_varnish_endpoint($endpoint_label) : array();
        if (!$endpoint || 'http' !== ($connection['mode'] ?? '') || empty($connection['connectionConfigured'])
            || empty($connection['key']) || !in_array($endpoint_label, $connection['servers'] ?? array(), true)) {
            return new WP_Error('ultracache_private_authority_connection', 'No configured private authority endpoint is available.');
        }
        $context['scope'] = $context['scope'] ?? Ultra_Cache_Public_Selection_Registration::scope();
        if ('private-authority-context' !== $operation && !isset($context['observation'])) {
            $context['observation'] = 'identity';
        }
        $origin = $connection['siteOrigin'] ?? ultracache_get_configured_site_origin();
        return self::send_varnish_http_contract_request($endpoint,
            self::build_varnish_target_url($endpoint, '/__ultracache-vcl-contract-v2'),
            self::get_varnish_public_url_authority($origin), $connection['timeout'], $operation, '', $connection['key'], null, $context);
    }

    private static function varnish_private_authority_headers($operation, array $context)
    {
        $map = array('scope' => 'Public-Selection-Scope', 'tag' => 'Private-Tag', 'epoch' => 'Private-Epoch',
            'incarnation' => 'Private-Incarnation', 'scopeRevision' => 'Private-Scope-Revision', 'revision' => 'Private-Expected-Revision',
            'transaction' => 'Private-Transaction', 'lease' => 'Private-Lease', 'generation' => 'Private-Generation',
            'requestId' => 'Private-Request-Id', 'challenge' => 'Private-Challenge', 'recipeDigest' => 'Delivery-Reuse-Recipe',
            'deliveryRequestId' => 'Delivery-Request', 'originalUrl' => 'Delivery-Original-URL', 'observation' => 'Private-Observation');
        $required = array('scope');
        if (isset($context['observation']) && 'identity' !== $context['observation']) {
            return new WP_Error('ultracache_private_observation', 'Only registered identity and tag observations are supported.');
        }
        if ('private-authority-context' !== $operation) { $required = array_merge($required, array('epoch', 'incarnation')); }
        if (!in_array($operation, array('private-authority-context', 'delivery-reuse-context'), true)) { $required[] = 'scopeRevision'; $required[] = 'tag'; }
        if (in_array($operation, array('private-mutation-begin', 'private-mutation-commit', 'private-mutation-ack'), true)) { $required[] = 'transaction'; }
        if (in_array($operation, array('private-mutation-commit', 'private-mutation-ack'), true)) { $required[] = 'lease'; }
        if (in_array($operation, array('private-mutation-begin', 'private-generation-publish', 'private-tag-retire'), true)) { $required[] = 'revision'; }
        if ('private-generation-publish' === $operation) { $required[] = 'generation'; }
        if ('delivery-reuse-context' === $operation) { $required = array_merge($required, array('requestId', 'challenge', 'recipeDigest')); }
        if (isset($context['requestId']) !== isset($context['challenge'])
            || array_diff($required, array_keys($context)) || array_diff(array_keys($context), array_keys($map))) {
            return new WP_Error('ultracache_private_authority_fields', 'Private authority context fields are incomplete or unknown.');
        }
        $headers = array();
        foreach ($context as $key => $value) {
            $valid = is_string($value) && ('scope' === $key ? ultracache_varnish_public_scope_is_valid($value)
                : ('observation' === $key ? 'identity' === $value : preg_match('/\A[a-f0-9]{64}\z/D', $value)));
            if ('deliveryRequestId' === $key) { $valid = is_string($value) && preg_match('/\A[1-9][0-9]*\z/D', $value); }
            if ('originalUrl' === $key) {
                $valid = is_string($value) && str_starts_with($value, '/') && !str_starts_with($value, '//')
                    && !preg_match('/[\x00-\x20\x7F#]/', $value) && !str_contains($value, chr(92));
            }
            if (!$valid) { return new WP_Error('ultracache_private_authority_value', 'Private authority context contains an invalid field.'); }
            $headers['X-UltraCache-' . $map[$key]] = $value;
        }
        return $headers;
    }

    /** Registered namespace and actual tag facts, never an application-idleness proof. */
    private static function read_varnish_private_authority($response, $code, array $expected, $host, $operation = '')
    {
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $request_authority = strtolower(trim((string) $host));
        // The native site's canonical hostname omits the transport port and
        // terminal DNS dot. Retain exact-authority peers, but accept only this
        // same hostname's canonical spelling, never another response-selected host.
        $canonical_host = strtolower(rtrim((string) parse_url('http://' . $request_authority, PHP_URL_HOST), '.'));
        if (!is_array($data) || 1 !== ($data['schemaVersion'] ?? null) || !is_bool($data['accepted'] ?? null)
            || $data['accepted'] !== (200 === $code) || !is_string($data['reason'] ?? null)
            || !preg_match('/\A[a-z][a-z0-9-]*\z/D', $data['reason'])
            || ($data['scope'] ?? null) !== ($expected['scope'] ?? null)
            || !in_array($data['scopeState'] ?? null, array('ready', 'unbound'), true)
            || !is_string($data['siteId'] ?? null) || '' === $data['siteId']
            || !in_array($data['canonicalHost'] ?? null, array_filter(array($request_authority, $canonical_host)), true)) { return null; }
        foreach (array('epoch', 'incarnation', 'scopeRevision', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $key) {
            if (!is_string($data[$key] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $data[$key])) { return null; }
        }
        if (isset($data['observation']) && 'identity' !== $data['observation']) { return null; }
        foreach (array('tag', 'transaction', 'lease', 'generation', 'revision', 'committedRevision', 'requestId', 'challenge',
            'recipeDigest', 'publicationDigest', 'representation') as $key) {
            if (isset($data[$key]) && (!is_string($data[$key]) || !preg_match('/\A[a-f0-9]{64}\z/D', $data[$key]))) { return null; }
        }
        if (array_key_exists('contentRevision', $data) && (!is_string($data['contentRevision'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', $data['contentRevision']))) { return null; }
        foreach (array('tag', 'transaction', 'lease', 'generation', 'epoch', 'incarnation', 'requestId', 'challenge', 'recipeDigest', 'deliveryRequestId') as $key) {
            if ($data['accepted'] && isset($expected[$key]) && ($data[$key] ?? null) !== $expected[$key]) {
                if (('mutation-acknowledged' === $data['reason'] && in_array($key, array('transaction', 'lease'), true))
                    || ('tag-retired' === $data['reason'] && 'tag' === $key)) { continue; }
                return null;
            }
        }
        if (isset($data['tag']) && (!in_array($data['state'] ?? null, array('dirty', 'unbound', 'clean'), true)
            || !is_int($data['remainingMutations'] ?? null) || $data['remainingMutations'] < 0)) { return null; }
        if (isset($data['state']) && (('dirty' === $data['state']) !== ($data['remainingMutations'] > 0)
            || ('clean' === $data['state'] && !isset($data['generation'])))) { return null; }
        if (isset($data['transaction']) && (!is_bool($data['active'] ?? null) || !isset($data['lease']))) { return null; }
        if (isset($data['deliveryRequestId']) && (!is_string($data['deliveryRequestId'])
            || !preg_match('/\A[1-9][0-9]*\z/D', $data['deliveryRequestId']))) { return null; }
        if ($data['accepted'] && isset($expected['recipeDigest'])) {
            if (true !== ($data['provisional'] ?? null) || array() !== ($data['cachedFragments'] ?? null)) { return null; }
            $bound = 'parent-bound' === ($data['contextState'] ?? null);
            if (!$bound && 'unqualified' !== ($data['contextState'] ?? null)) { return null; }
            if (($data['parentIdentitySource'] ?? null) !== ($bound ? 'native-selected-parent' : 'none')
                || $bound !== isset($data['publicationDigest']) || $bound !== isset($data['representation'])) { return null; }
        }
        return $data;
    }

    /**
     * Probe the optional versioned HTTP/VCL contract on one endpoint.
     *
     * @param string $endpoint_label Configured endpoint label.
     * @param array  $settings       Normalized settings.
     * @param int    $timeout        Timeout.
     * @return array<string,mixed>
     */
    private static function probe_varnish_http_contract($endpoint_label, array $settings, $timeout, ?array $public_selection = null)
    {
        $endpoint_label = self::normalize_varnish_registry_endpoint($endpoint_label);
        $endpoint_check = self::validate_varnish_http_endpoint($endpoint_label);
        if (empty($endpoint_check['valid'])) {
            return array(
                'ok' => false,
                'contractAvailable' => false,
                'status' => 'invalid-endpoint',
                'detail' => self::sanitize_varnish_string((string) ($endpoint_check['message'] ?? 'Invalid Varnish endpoint.')),
                'capabilities' => array(),
            );
        }
        $endpoint = self::normalize_varnish_endpoint($endpoint_label);
        if (empty($endpoint)) {
            return array(
                'ok' => false,
                'contractAvailable' => false,
                'status' => 'invalid-endpoint',
                'detail' => self::sanitize_varnish_string('Invalid Varnish endpoint.'),
                'capabilities' => array(),
            );
        }
        $stable_origin = $settings['siteOrigin'] ?? (function_exists('ultracache_get_configured_site_origin') ? ultracache_get_configured_site_origin() : home_url('/'));
        $site_host = self::get_varnish_public_url_authority($stable_origin);
        if ('' === $site_host) {
            $site_host = (string) $endpoint['host'];
        }
        $target_url = self::build_varnish_target_url($endpoint, '/__ultracache-vcl-contract-v2');

        return self::send_varnish_http_contract_request(
            $endpoint,
            $target_url,
            $site_host,
            $timeout,
            'capabilities',
            '',
            (string) ($settings['key'] ?? ''),
            $public_selection
        );
    }

    /** Strict additive metadata. Missing/invalid pESI cannot disable ordinary ESI. */
    private static function sanitize_varnish_parallel_esi_contract($value)
    {
        if (!is_array($value) || 1 !== ($value['schemaVersion'] ?? null)) { return null; }
        $clean = array('schemaVersion' => 1);
        foreach (array('installed', 'available', 'enabled', 'verified', 'effective') as $field) {
            if (!is_bool($value[$field] ?? null)) { return null; }
            $clean[$field] = $value[$field];
        }
        foreach (array('fingerprint', 'qualification') as $field) {
            $id = $value[$field] ?? null;
            if (null !== $id && (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/D', $id))) { return null; }
            $clean[$field] = $id;
        }
        if (($clean['available'] && !$clean['installed'])
            || ($clean['verified'] && (!$clean['available'] || null === $clean['fingerprint'] || null === $clean['qualification']))
            || (!$clean['verified'] && null !== $clean['qualification'])
            || ($clean['effective'] && (!$clean['enabled'] || !$clean['available'] || !$clean['verified']))) { return null; }
        return $clean;
    }

    /** Called only for a successful token-authenticated capabilities response. */
    private static function read_varnish_parallel_esi_contract($response)
    {
        $read = static fn($suffix) => (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-parallel-esi-' . $suffix);
        if ('1' !== $read('version')) { return null; }
        $value = array('schemaVersion' => 1);
        foreach (array('installed', 'available', 'enabled', 'verified', 'effective') as $field) {
            $wire = $read($field);
            if (!in_array($wire, array('0', '1'), true)) { return null; }
            $value[$field] = '1' === $wire;
        }
        foreach (array('fingerprint', 'qualification') as $field) {
            $wire = $read($field);
            $value[$field] = '' === $wire ? null : $wire;
        }
        return self::sanitize_varnish_parallel_esi_contract($value);
    }

    /** Authenticated metadata only: native actions never replace WordPress choices. */
    private static function read_varnish_public_selection_contract($response)
    {
        $read = static fn($suffix) => (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-public-selection-' . $suffix);
        if ('1' !== $read('version')) { return null; }
        $epoch = $read('epoch'); $native = $read('native-policy'); $wordpress = $read('wordpress-policy'); $scope = $read('scope');
        $actions = json_decode($read('actions'));
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $epoch) || !preg_match('/\A[a-f0-9]{64}\z/D', $native)
            || ('' !== $wordpress && (!preg_match('/\A[a-f0-9]{64}\z/D', $wordpress) || !ultracache_varnish_public_scope_is_valid($scope)))
            || ('' === $wordpress && '' !== $scope) || !($actions instanceof stdClass)) { return null; }
        foreach (get_object_vars($actions) as $name => $action) {
            if (!ultracache_cookie_policy_valid_name((string) $name) || !in_array($action, array('shared', 'variant', 'private'), true)) { return null; }
        }
        $selection = array('version' => 1, 'epoch' => $epoch, 'nativePolicy' => $native,
            'wordpressPolicy' => $wordpress, 'actions' => get_object_vars($actions), 'scope' => $scope);
        $parent_enabled = $read('enabled');
        if ('' !== $parent_enabled) {
            if (!in_array($parent_enabled, array('0', '1'), true) || '' === $wordpress) { return null; }
            $selection['enabled'] = '1' === $parent_enabled;
        }
        $fragment_version = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-delivery-version');
        $fragment_route = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-delivery-route');
        $fragment_caching = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-caching-enabled');
        if ('' !== $fragment_version || '' !== $fragment_route || '' !== $fragment_caching) {
            if ('1' !== $fragment_version || !in_array($fragment_caching, array('0', '1'), true)
                || !preg_match('~\A/(?:[^\x00-\x20\x7f?#\\\\]*/)?index[.]php\z~D', $fragment_route)) { return null; }
            $selection['fragmentDeliveryVersion'] = 1; $selection['fragmentDeliveryRoute'] = $fragment_route;
            $selection['fragmentCachingEnabled'] = '1' === $fragment_caching;
        }
        $anonymous_authority = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-anonymous-authority');
        if ('' !== $anonymous_authority) {
            if ('1' !== $anonymous_authority || '' === $wordpress || 1 !== ($selection['fragmentDeliveryVersion'] ?? null)) { return null; }
            $selection['fragmentAnonymousAuthorityDeclared'] = true;
        }
        $batch_compression = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-batch-compression');
        $fragment_subset = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-subset');
        $fragment_reuse = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-reuse');
        if ('' !== $fragment_reuse) {
            if ('native-v1' !== $fragment_reuse || '' === $wordpress || 1 !== ($selection['fragmentDeliveryVersion'] ?? null)) { return null; }
            $selection['fragmentReuseDeclared'] = true;
        }
        if ('' !== $fragment_subset) {
            if ('indices-v1' !== $fragment_subset || '' === $wordpress || 1 !== ($selection['fragmentDeliveryVersion'] ?? null)) { return null; }
            $selection['fragmentSubsetDeclared'] = true;
        }
        if ('' !== $batch_compression) {
            if ('deflate-v1' !== $batch_compression || '' === $wordpress || 1 !== ($selection['fragmentDeliveryVersion'] ?? null)) { return null; }
            $selection['fragmentBatchCompressionDeclared'] = true;
        }
        $canonical_host = $read('canonical-host');
        if ('' !== $canonical_host) {
            $authority = wp_parse_url('http://' . $canonical_host);
            if (!is_array($authority) || empty($authority['host'])
                || preg_match('/[\x00-\x20\x7f\\\\\/]/', $canonical_host)
                || array_diff(array_keys($authority), array('scheme', 'host', 'port'))) { return null; }
            $selection['canonicalHost'] = strtolower($canonical_host);
        }
        $guest_version = (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-guest-publication-version');
        $guest_policy = (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-guest-publication-policy');
        if ('1' === $guest_version) {
            if ('' !== $guest_policy && !preg_match('/\A[a-f0-9]{64}\z/D', $guest_policy)) { return null; }
            $selection['guestVersion'] = 1; $selection['guestPolicy'] = $guest_policy;
        } elseif ('' !== $guest_version || '' !== $guest_policy) { return null; }
        $guest_public_esi = self::get_varnish_response_header($response, 'x-ultracache-vcl-guest-public-esi-version');
        if ('' !== $guest_public_esi) {
            if ('1' !== $guest_public_esi || 1 !== ($selection['guestVersion'] ?? null)) { return null; }
            $selection['guestPublicEsiVersion'] = 1;
        }
        $public_seed = self::get_varnish_response_header($response, 'x-ultracache-vcl-fragment-public-seed-version');
        if ('' !== $public_seed) {
            if ('1' !== $public_seed || 1 !== ($selection['guestPublicEsiVersion'] ?? null)
                || 1 !== ($selection['fragmentDeliveryVersion'] ?? null)) { return null; }
            $selection['fragmentPublicSeedVersion'] = 1;
        }
        if ('1' === (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-warm-projection-version')) {
            $selection['warmProjectionVersion'] = 1;
        }
        if ('1' === (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-warm-delivery-version')) {
            $selection['warmDeliveryVersion'] = 1;
        }
        if ('1' === (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-publication-reselect-version')) {
            $selection['publicationReselectVersion'] = 1;
        }
        if ('1' === (string) self::get_varnish_response_header($response, 'x-ultracache-vcl-private-authority-version')) {
            $selection['privateAuthorityVersion'] = 1;
        }
        $backend_features = $read('backend-features-version');
        if ('' !== $backend_features) {
            if ('1' !== $backend_features) { return null; }
            $selection['backendFeaturesVersion'] = 1;
        }
        $source_version = $read('public-source-version');
        if ('' !== $source_version) {
            if ('1' !== $source_version) { return null; }
            $selection['publicSourceVersion'] = 1;
        }
        $projection_version = $read('public-source-projection-version');
        if ('' !== $projection_version) {
            if ('1' !== $projection_version || 1 !== ($selection['publicSourceVersion'] ?? null)) { return null; }
            $selection['publicSourceProjectionVersion'] = 1;
        }
        $inline_version = $read('inline-version');
        if ('' !== $inline_version) {
            if ('1' !== $inline_version || 1 !== ($selection['publicSourceProjectionVersion'] ?? null)
                || 1 !== ($selection['guestVersion'] ?? null)) { return null; }
            $selection['inlineVersion'] = 1;
        }
        $personal_version = self::get_varnish_response_header($response, 'x-ultracache-vcl-personal-selection-version');
        if ('' !== $personal_version) {
            if ('1' !== $personal_version || 1 !== ($selection['publicSourceProjectionVersion'] ?? null)
                || 1 !== ($selection['guestVersion'] ?? null)) { return null; }
            $selection['personalSelectionVersion'] = 1;
        }
        return $selection;
    }

    /** Reuse capabilities on each actual configured endpoint; this never purges or warms. */
    public static function register_varnish_public_selection(array $declaration, array $connection = array())
    {
        $connection = $connection ?: self::get_varnish_cli_settings();
        if ('http' !== ($connection['mode'] ?? '') || empty($connection['connectionConfigured']) || empty($connection['key'])) { return array(); }
        $results = array();
        foreach ($connection['servers'] as $endpoint) {
            $probe = self::probe_varnish_http_contract($endpoint, $connection, $connection['timeout']);
            if (!empty($probe['ok']) && is_array($probe['publicSelection'] ?? null)) {
                $probe = self::probe_varnish_http_contract($endpoint, $connection, $connection['timeout'], $declaration);
            }
            $selected = $probe['publicSelection'] ?? null;
            $fragments = 1 === ($declaration['fragmentDeliveryVersion'] ?? null);
            // Private reuse is an optional extension. A legacy resolver's base
            // registration remains valid; actual reuse needs its accepted native
            // context and matching producer policy in the backend owner.
            $registered = !empty($probe['ok']) && is_array($selected)
                && ((!empty($declaration['enabled']) || $fragments) ? $selected['scope'] === $declaration['scope'] && $selected['wordpressPolicy'] === $declaration['wordpressPolicy']
                    && array_keys($selected['actions']) === $declaration['names']
                    && (empty($selected['guestVersion']) || ($selected['guestPolicy'] ?? '') === ($declaration['guestPolicy'] ?? ''))
                    : '' === $selected['wordpressPolicy']);
            if ($registered && empty($declaration['enabled']) && $fragments) {
                $registered = ($selected['enabled'] ?? null) === false
                    && ($selected['fragmentDeliveryVersion'] ?? null) === 1
                    && ($selected['fragmentDeliveryRoute'] ?? null) === $declaration['fragmentDeliveryRoute']
                    && ($selected['fragmentCachingEnabled'] ?? null) === $declaration['fragmentCachingEnabled'];
            }
            if ($registered && isset($selected['enabled']) && $selected['enabled'] !== (bool) $declaration['enabled']) { $registered = false; }
            $results[$endpoint] = array('registered' => $registered, 'supported' => is_array($selected),
                'status' => $probe['status'], 'detail' => $probe['detail'], 'selection' => $selected,
                'parallelESI' => $probe['parallelESI'] ?? null);
        }
        return $results;
    }

    /**
     * Return one current authenticated contract profile for a configured endpoint.
     *
     * @param string $endpoint_label Endpoint label.
     * @param array  $settings       Normalized settings.
     * @return array<string,mixed>
     */
    private static function get_varnish_http_contract_runtime_profile($endpoint_label, array $settings = array())
    {
        if (empty($settings)) {
            $settings = self::get_varnish_cli_settings();
        }
        if ('http' !== self::sanitize_varnish_mode($settings['mode'] ?? 'http')) {
            return array();
        }
        $endpoint_label = self::normalize_varnish_registry_endpoint($endpoint_label);
        $key = self::get_varnish_registry_endpoint_key('http', $endpoint_label);
        if ('' === $key) {
            return array();
        }
        $profiles = self::get_current_varnish_endpoint_capability_profiles($settings);
        $profile = is_array($profiles[$key] ?? null) ? $profiles[$key] : array();
        if (
            self::get_varnish_http_contract_version() !== absint($profile['contractVersion'] ?? 0)
            || empty($profile['contractAuthenticated'])
        ) {
            return array();
        }

        return $profile;
    }

    /**
     * Convert one portable BAN expression into the object metadata contract.
     *
     * @param string $expression Portable BAN expression.
     * @return string
     */
    private static function build_varnish_object_metadata_expression($expression)
    {
        $expression = trim((string) $expression);
        if (
            '' === $expression
            || preg_match('/[\r\n\x00-\x1F\x7F]/', $expression)
            || preg_match('/\b(?:bereq|beresp|resp|client|server|storage)[.]/i', $expression)
        ) {
            return '';
        }

        $expression = preg_replace(
            array('/\breq[.]http[.]host\b/', '/\breq[.]url\b/'),
            array('obj.http.X-Cache-Object-Host', 'obj.http.X-Cache-Object-URL'),
            $expression
        );
        if (!is_string($expression) || preg_match('/\breq[.]/i', $expression)) {
            return '';
        }

        return $expression;
    }

    /**
     * Match ordinary authority metadata and Hestia's existing canonical host.
     *
     * Hestia removes the public port before hashing and recording object hosts.
     * Its stored site marker qualifies that second predicate; ordinary caches
     * retain exact authority matching, including their distinct port objects.
     * BAN supports conjunction, so the two alternatives use separate commands.
     *
     * @param string $expression Portable BAN expression.
     * @return array<int,string>
     */
    private static function build_varnish_admin_object_expressions($expression)
    {
        $object_expression = self::build_varnish_object_metadata_expression($expression);
        if ('' === $object_expression) {
            return array();
        }

        $expressions = array($object_expression);
        if (preg_match('/^obj[.]http[.]X-Cache-Object-Host == "([^"\\\\]+)"/', $object_expression, $match)) {
            $host = $match[1];
            $canonical_host = strtolower(preg_replace('/[.]$/', '', preg_replace('/:[0-9]+$/', '', $host)));
            if ($canonical_host !== $host) {
                $expressions[] = 'obj.http.X-HVH-Site ~ "." && obj.http.X-Cache-Object-Host == "'
                    . self::escape_varnish_vcl_string($canonical_host) . '"'
                    . substr($object_expression, strlen($match[0]));
            }
        }

        return $expressions;
    }

    /**
     * Classify one object expression into the structured contract operation.
     *
     * @param string $expression Object-side BAN expression.
     * @return string
     */
    private static function classify_varnish_contract_ban_operation($expression)
    {
        $expression = (string) $expression;
        if (false !== strpos($expression, 'obj.http.Content-Type')) {
            return 'html-ban';
        }
        if (
            false === strpos($expression, 'obj.http.X-Cache-Object-URL')
            || preg_match('/obj[.]http[.]X-Cache-Object-URL\s*~\s*"(?:[.]\*|\^?[.]\*\$?)"/', $expression)
        ) {
            return 'host-ban';
        }
        // Only the producer's outer multi-path group denotes a batch. A
        // literal escaped pipe in one exact URL is not another target.
        if (preg_match('/obj[.]http[.]X-Cache-Object-URL\s*~\s*"\^\(\?:/', $expression)) {
            return 'batch-ban';
        }

        return 'exact-ban';
    }

    /**
     * Send one authenticated object-side BAN through the current contract.
     *
     * @param string $endpoint_label Configured endpoint label.
     * @param int    $timeout        Timeout.
     * @param string $expression     Portable BAN expression.
     * @param array  $settings       Normalized settings.
     * @param bool   $diagnostic_probe Whether to bypass behavior proof gates for this diagnostic command.
     * @return array<string,mixed>
     */
    private static function send_varnish_http_contract_ban($endpoint_label, $timeout, $expression, array $settings = array(), $diagnostic_probe = false, $public_host = '')
    {
        if (empty($settings)) {
            $settings = self::get_varnish_cli_settings();
        }
        $profile = self::get_varnish_http_contract_runtime_profile($endpoint_label, $settings);
        if ($diagnostic_probe) {
            $contract = self::probe_varnish_http_contract($endpoint_label, $settings, $timeout);
            if (!empty($contract['ok']) && !empty($contract['authenticated'])) {
                $profile = array(
                    'adapter' => sanitize_key((string) ($contract['adapter'] ?? '')),
                    'contractVersion' => absint($contract['version'] ?? 0),
                    'contractAuthenticated' => true,
                    'contractCapabilities' => self::sanitize_varnish_http_contract_capabilities($contract['capabilities'] ?? array()),
                );
            } else {
                return array(
                    'ok' => false,
                    'contractAvailable' => !empty($contract['contractAvailable']),
                    'status' => sanitize_key((string) ($contract['status'] ?? 'contract-unavailable')),
                    'detail' => self::sanitize_varnish_string((string) ($contract['detail'] ?? 'The versioned VCL contract is not available for this endpoint.')),
                    'code' => absint($contract['code'] ?? 0),
                );
            }
        }
        if (empty($profile)) {
            return array(
                'ok' => false,
                'contractAvailable' => false,
                'status' => 'contract-not-verified',
                'detail' => self::sanitize_varnish_string('The versioned VCL contract is not verified for this endpoint.'),
                'code' => 0,
            );
        }
        $object_expression = self::build_varnish_object_metadata_expression($expression);
        if ('' === $object_expression) {
            return array(
                'ok' => false,
                'contractAvailable' => true,
                'status' => 'invalid-expression',
                'detail' => self::sanitize_varnish_string('Could not convert the BAN expression into the bounded object metadata contract.'),
                'code' => 0,
            );
        }
        $operation = self::classify_varnish_contract_ban_operation($object_expression);
        if ('' === $operation) {
            return array('ok' => false, 'contractAvailable' => true, 'status' => 'invalid-expression',
                'detail' => self::sanitize_varnish_string('The object expression does not identify a supported VCL operation.'), 'code' => 0);
        }

        $endpoint_check = self::validate_varnish_http_endpoint($endpoint_label);
        $endpoint = !empty($endpoint_check['valid']) ? self::normalize_varnish_endpoint($endpoint_label) : array();
        if (empty($endpoint)) {
            return array(
                'ok' => false,
                'contractAvailable' => true,
                'status' => 'invalid-endpoint',
                'detail' => self::sanitize_varnish_string((string) ($endpoint_check['message'] ?? 'Invalid Varnish endpoint.')),
                'code' => 0,
            );
        }
        $site_host = strtolower(trim((string) $public_host));
        if ('' === $site_host) {
            $stable_origin = function_exists('ultracache_get_configured_site_origin') ? ultracache_get_configured_site_origin() : home_url('/');
            $site_host = self::get_varnish_public_url_authority($stable_origin);
        }
        if ('' === $site_host) {
            $site_host = (string) $endpoint['host'];
        }
        $target_url = self::build_varnish_target_url($endpoint, '/__ultracache-vcl-contract-v2');

        return self::send_varnish_http_contract_request(
            $endpoint,
            $target_url,
            $site_host,
            $timeout,
            $operation,
            $object_expression,
            (string) ($settings['key'] ?? '')
        );
    }

    /**
     * Send one exact PURGE through a probed contract, including canary runs.
     *
     * @param string $endpoint_label Configured endpoint label.
     * @param string $url            Same-origin URL.
     * @param int    $timeout        Timeout.
     * @param array  $settings         Normalized settings.
     * @param bool   $diagnostic_probe Whether this is a scoped pre-proof diagnostic operation.
     * @return array<string,mixed>
     */
    private static function send_varnish_http_contract_exact_purge($endpoint_label, $url, $timeout, array $settings = array(), $diagnostic_probe = false)
    {
        if (empty($settings)) {
            $settings = self::get_varnish_cli_settings();
        }
        if ($diagnostic_probe
            && (!method_exists(static::class, 'is_varnish_capability_probe_authorized')
                || !self::is_varnish_capability_probe_authorized('targeted', array(
                    'strategy' => 'exact-purge',
                    'requestedScope' => 'exact-url',
                    'endpoints' => array($endpoint_label),
                    'urls' => array($url),
                )))) {
            return array(
                'ok' => false,
                'contractAvailable' => true,
                'status' => 'diagnostic-probe-not-authorized',
                'detail' => self::sanitize_varnish_string('The exact-PURGE diagnostic operation is outside the active scoped capability probe.'),
                'code' => 0,
            );
        }
        $endpoint_check = self::validate_varnish_http_endpoint($endpoint_label);
        $endpoint = !empty($endpoint_check['valid']) ? self::normalize_varnish_endpoint($endpoint_label) : array();
        if (empty($endpoint)) {
            return array(
                'ok' => false,
                'contractAvailable' => true,
                'status' => 'invalid-endpoint',
                'detail' => self::sanitize_varnish_string((string) ($endpoint_check['message'] ?? 'Invalid Varnish endpoint.')),
                'code' => 0,
            );
        }
        $parts = wp_parse_url((string) $url);
        $path = is_array($parts) && !empty($parts['path']) ? (string) $parts['path'] : '/';
        if (is_array($parts) && !empty($parts['query'])) {
            $path .= '?' . (string) $parts['query'];
        }
        $site_host = self::get_varnish_public_url_authority($url);
        if ('' === $site_host) { $site_host = (string) $endpoint['host']; }
        $target_url = self::build_varnish_target_url($endpoint, $path);

        return self::send_varnish_http_contract_request(
            $endpoint,
            $target_url,
            $site_host,
            $timeout,
            'exact-purge',
            '',
            (string) ($settings['key'] ?? '')
        );
    }

    /**
     * Clear failed optional contract metadata, preserving independent behavior.
     *
     * @param string $endpoint_label Endpoint label.
     * @param array  $result         Contract response.
     * @param array  $settings       Normalized settings.
     * @return void
     */
    private static function record_varnish_http_contract_failure($endpoint_label, array $result, array $settings = array())
    {
        $status = sanitize_key((string) ($result['status'] ?? ''));
        if (!in_array($status, array('contract-disabled', 'authentication-failed', 'contract-not-advertised', 'contract-unavailable'), true)) {
            return;
        }
        if (empty($settings)) {
            $settings = self::get_varnish_cli_settings();
        }
        self::update_varnish_endpoint_capability_profile(
            'http',
            $endpoint_label,
            array(
                'contractAuthenticated' => false,
                'contractId' => '',
                'contractCapabilities' => array(),
                'contractReportedAt' => time(),
                'contractVersion' => 1,
                'contractStatus' => $status,
                'contractMessage' => self::sanitize_varnish_string((string) ($result['detail'] ?? 'The optional VCL contract is not available.')),
            ),
            $settings
        );
    }
}
