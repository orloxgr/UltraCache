<?php
/**
 * UltraCache advanced-cache drop-in.
 * Marker: UltraCache advanced-cache drop-in
 * Drop-in Build: __ULTRACACHE_DROPIN_BUILD__
 * Embedded Runtime Config Hash: __ULTRACACHE_RUNTIME_CONFIG_HASH__
 */
if (!defined('ABSPATH')) {
    return;
}

/*__ULTRACACHE_PAGE_CACHE_SNAPSHOT_FUNCTIONS__*/

$ultracache_finalize_entry = ultracache_varnish_reuse_finalization_entry($_SERVER,
    defined('ULTRACACHE_VARNISH_PASSWORD') ? ULTRACACHE_VARNISH_PASSWORD : '');
if (null !== $ultracache_finalize_entry) {
    // This internal phase must terminate here even on refusal. It cannot fall
    // through to a normal page, provider bootstrap, canonical redirect or issuer.
    $ultracache_finalize_result = null;
    $ultracache_finalize_output = '';
    if (is_array($ultracache_finalize_entry)) {
        $ultracache_finalize_module = __ULTRACACHE_REUSE_FINALIZATION_FILE__;
        if (is_readable($ultracache_finalize_module)) {
            ob_start();
            try {
                require_once $ultracache_finalize_module;
                $ultracache_finalize_result = Ultra_Cache_Varnish_Reuse_Finalization_Bootstrap::run($_SERVER, ULTRACACHE_VARNISH_PASSWORD);
            } catch (Throwable $ultracache_finalize_error) {
                $ultracache_finalize_result = null;
            } finally { $ultracache_finalize_output = ob_get_clean(); }
        }
    }
    $ultracache_finalize_cookies = array_filter(headers_list(), static fn($line) => preg_match('/\ASet-Cookie(?:2)?\s*:/i', $line));
    $ultracache_finalize_remaining = is_array($ultracache_finalize_result)
        ? (int) ($ultracache_finalize_result['reuse']['admission']['validUntil'] ?? 0) - time() : 0;
    $ultracache_finalize_json = $ultracache_finalize_remaining > 0 && '' === $ultracache_finalize_output && !$ultracache_finalize_cookies
        ? json_encode($ultracache_finalize_result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : false;
    header_remove('Set-Cookie'); header_remove('Set-Cookie2'); header_remove('Content-Length');
    header_remove('ETag'); header_remove('Last-Modified'); header_remove('Expires');
    header('Cache-Control: private, no-store'); header('Surrogate-Control: no-store');
    if (is_string($ultracache_finalize_json)) {
        http_response_code(200);
        header('Content-Type: application/vnd.ultracache.reuse+json');
        header('X-UltraCache-Delivery-Reuse-Outcome: finalized');
        header('X-UltraCache-Delivery-Reuse-Fresh-Remaining: ' . $ultracache_finalize_remaining);
        echo $ultracache_finalize_json;
    } else {
        http_response_code(false === $ultracache_finalize_entry ? 403 : 204);
        // A verified pending observer is recoverable; an unknown result,
        // protocol side effect or error remains a terminal refusal. No pending
        // response is a cache object or permission to reuse private content.
        $ultracache_finalize_pending = is_array($ultracache_finalize_entry) && '' === $ultracache_finalize_output
            && !$ultracache_finalize_cookies && function_exists('is_wp_error') && is_wp_error($ultracache_finalize_result)
            && 'ultracache_private_finalization_pending' === $ultracache_finalize_result->get_error_code();
        header('X-UltraCache-Delivery-Reuse-Outcome: ' . ($ultracache_finalize_pending ? 'pending' : 'declined'));
        $ultracache_finalize_reason = false === $ultracache_finalize_entry ? 'invalid-entry' : 'finalization-unavailable';
        if ($ultracache_finalize_cookies) { $ultracache_finalize_reason = 'unexpected-protocol-cookie'; }
        elseif ('' !== $ultracache_finalize_output) { $ultracache_finalize_reason = 'unexpected-protocol-output'; }
        elseif (function_exists('is_wp_error') && is_wp_error($ultracache_finalize_result)) {
            $ultracache_finalize_data = $ultracache_finalize_result->get_error_data();
            $ultracache_finalize_reason = is_array($ultracache_finalize_data)
                ? ($ultracache_finalize_data['reason'] ?? $ultracache_finalize_result->get_error_code()) : $ultracache_finalize_result->get_error_code();
        } elseif (is_array($ultracache_finalize_result)) { $ultracache_finalize_reason = 'finalization-deadline-unavailable'; }
        if (is_string($ultracache_finalize_reason) && preg_match('/\A[a-z][a-z0-9:_-]*\z/D', $ultracache_finalize_reason)) {
            header('X-UltraCache-Delivery-Reuse-Reason: ' . $ultracache_finalize_reason);
        }
    }
    exit;
}

// Fragment operations always bootstrap their real application/session. Their
// signed batch and any native authorization are verified by the common owner.
if (array_key_exists('ultracache_fragment_delivery', $_GET)) { return; }

$ultracache_public_selection_entry = ultracache_varnish_public_selection_entry($_SERVER,
    defined('ULTRACACHE_VARNISH_PASSWORD') ? ULTRACACHE_VARNISH_PASSWORD : '');
if (null !== $ultracache_public_selection_entry) {
    if (false === $ultracache_public_selection_entry) { ultracache_varnish_delivery_refuse(403, 'public-selection-entry'); }
    $GLOBALS['ultracache_varnish_public_selection_entry'] = $ultracache_public_selection_entry;
    return; // Real provider bootstrap chooses the target; no old source manifest exists yet.
}

// Do not serve public HTML to an authenticated, request-owned prepare operation.
// No URL/query rewriting: filter_input and plugins see the actual original page.
$ultracache_delivery_entry = ultracache_varnish_delivery_entry($_SERVER,
    defined('ULTRACACHE_VARNISH_PASSWORD') ? ULTRACACHE_VARNISH_PASSWORD : '');
if (null !== $ultracache_delivery_entry) {
    if (false === $ultracache_delivery_entry) {
        http_response_code(403);
        header('Cache-Control: private, no-store');
        header('Surrogate-Control: no-store');
        exit;
    }
    $GLOBALS['ultracache_varnish_delivery_entry'] = $ultracache_delivery_entry;
}

// A native application fetch needs the real execution owner and its receipt,
// even if anonymous HTML is already stored. The native cache can still serve
// a complete HIT before this boundary. Header presence only selects the normal
// bootstrap; the producer authenticates it and grants no authority from this.
// Authenticated snapshot/finalization phases retain their own early owners.
if (null === $ultracache_delivery_entry
    && isset($_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT'])
    && is_string($_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT'])
    && '' !== $_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT']) { return; }

function ultracache_advanced_cache_normalize_cache_host_segment($host) {
    $host = strtolower(rtrim(trim((string) $host), '.'));
    if ('' === $host) {
        return 'site';
    }

    if ('[' === substr($host, 0, 1) && ']' === substr($host, -1)) {
        return 'ipv6-' . substr(hash('sha256', $host), 0, 32);
    }

    $host = preg_replace('/[^a-z0-9._-]+/', '-', $host);
    $host = is_string($host) ? trim($host, '-') : '';
    if ('' === $host || '.' === $host || '..' === $host) {
        return 'site';
    }

    return $host;
}

function ultracache_advanced_cache_normalize_query_policy_key($key) {
    if (is_array($key) || is_object($key)) {
        return '';
    }
    return (string) $key;
}

function ultracache_advanced_cache_normalize_query_policy_keys($keys) {
    if (!is_array($keys)) {
        $keys = preg_split('/\r?\n/', (string) $keys);
    }
    $normalized = array();
    foreach ((array) $keys as $key) {
        $key = ultracache_advanced_cache_normalize_query_policy_key(trim((string) $key));
        if ('' !== $key) {
            $normalized[$key] = true;
        }
    }
    $normalized = array_keys($normalized);
    sort($normalized, SORT_STRING);
    return $normalized;
}

function ultracache_advanced_cache_build_query_cache_policy($enabled, $allowlist = array(), $excluded_query_args = array()) {
    $configured_allowlist = ultracache_advanced_cache_normalize_query_policy_keys($allowlist);
    $hard_blocked_keys = ultracache_advanced_cache_normalize_query_policy_keys($excluded_query_args);
    $hard_lookup = array_fill_keys($hard_blocked_keys, true);
    $effective_allowlist = array_values(array_filter($configured_allowlist, static function ($key) use ($hard_lookup) {
        return !isset($hard_lookup[$key]);
    }));
    $enabled = (bool) $enabled;
    $fingerprint_material = implode("\n", array(
        'ultracache-query-cache-policy-v1',
        $enabled ? '1' : '0',
        json_encode($effective_allowlist),
        json_encode($hard_blocked_keys),
    ));
    return array(
        'version' => 1,
        'enabled' => $enabled,
        'configured_allowlist' => $configured_allowlist,
        'allowlist' => $effective_allowlist,
        'hard_blocked_keys' => $hard_blocked_keys,
        'fingerprint' => hash('sha256', $fingerprint_material),
    );
}

function ultracache_advanced_cache_normalize_query_cache_policy($policy, $fallback = array()) {
    $policy = is_array($policy) ? $policy : array();
    $fallback = is_array($fallback) ? $fallback : array();
    $enabled = array_key_exists('enabled', $policy) ? !empty($policy['enabled']) : !empty($fallback['cache_query_strings']);
    $allowlist = array_key_exists('configured_allowlist', $policy)
        ? $policy['configured_allowlist']
        : (array_key_exists('allowlist', $policy) ? $policy['allowlist'] : ($fallback['cache_query_allowlist'] ?? array()));
    $excluded = array_merge(
        (array) ($policy['hard_blocked_keys'] ?? array()),
        (array) ($fallback['excluded_query_args'] ?? array())
    );
    return ultracache_advanced_cache_build_query_cache_policy($enabled, $allowlist, $excluded);
}

function ultracache_advanced_cache_normalize_wpml_parameter_cache_contract($contract) {
    $contract = is_array($contract) ? $contract : array();
    $languages = array();
    foreach ((array) ($contract['languages'] ?? array()) as $language_code) {
        if (is_array($language_code) || is_object($language_code)) {
            continue;
        }
        $language_code = strtolower(trim((string) $language_code));
        if ('' !== $language_code && 1 === preg_match('/^[a-z0-9_-]+$/', $language_code)) {
            $languages[$language_code] = true;
        }
    }
    $languages = array_keys($languages);
    sort($languages, SORT_STRING);

    $default_language = strtolower(trim((string) ($contract['default_language'] ?? '')));
    if ('' === $default_language || 1 !== preg_match('/^[a-z0-9_-]+$/', $default_language) || !in_array($default_language, $languages, true)) {
        $default_language = '';
    }

    $query_key = strtolower(trim((string) ($contract['query_key'] ?? 'lang')));
    if ('lang' !== $query_key) {
        $query_key = 'lang';
    }

    $enabled = !empty($contract['enabled']) && !empty($languages);
    $fingerprint_material = implode("\n", array(
        'ultracache-wpml-parameter-cache-v1',
        $enabled ? '1' : '0',
        $query_key,
        implode(',', $languages),
        $default_language,
    ));

    return array(
        'version' => 1,
        'enabled' => $enabled,
        'query_key' => $query_key,
        'languages' => $languages,
        'default_language' => $default_language,
        'fingerprint' => hash('sha256', $fingerprint_material),
    );
}

function ultracache_advanced_cache_build_litespeed_query_cache_key_proof($policy = array()) {
    $policy = ultracache_advanced_cache_normalize_query_cache_policy($policy);
    $enabled = !empty($policy['enabled']);
    $allowlist = (array) ($policy['allowlist'] ?? array());
    $applicable = $enabled && !empty($allowlist);
    $requirements = array(
        'preserve_allowed_keys' => true,
        'reject_extra_keys' => true,
        'canonical_key_order' => true,
        'canonical_structured_value_order' => true,
        'rfc3986_encoding' => true,
        'distinct_allowed_values' => true,
    );
    $native_capabilities = array(
        'drop_exact_query_key' => true,
        'drop_prefix_query_key' => true,
        'canonical_key_order' => false,
        'canonical_structured_value_order' => false,
        'rfc3986_encoding' => false,
    );
    $missing_capabilities = array(
        'canonical_key_order',
        'canonical_structured_value_order',
        'rfc3986_encoding',
    );
    $operation_contract = array(
        'retrieval' => 'bypass',
        'storage' => 'no-cache',
        'exact_purge' => 'skip',
        'public_refill' => 'skip',
        'base_url_aliasing' => false,
    );
    $status = $applicable ? 'blocked' : 'not-applicable';
    $reason = $applicable
        ? 'native-query-key-modifiers-cannot-represent-ultracache-canonical-query'
        : 'query-cache-policy-disabled-or-empty';
    $fingerprint_material = implode("\n", array(
        'ultracache-litespeed-query-key-proof-v2',
        (string) ($policy['fingerprint'] ?? ''),
        $status,
        $reason,
        implode(',', array_keys(array_filter($requirements))),
        implode(',', array_keys(array_filter($native_capabilities))),
        implode(',', $missing_capabilities),
        implode(',', array(
            $operation_contract['retrieval'],
            $operation_contract['storage'],
            $operation_contract['exact_purge'],
            $operation_contract['public_refill'],
            $operation_contract['base_url_aliasing'] ? '1' : '0',
        )),
    ));
    return array(
        'version' => 2,
        'status' => $status,
        'verified' => false,
        'strategy' => 'native-query-key-modifiers',
        'safe_query_retrieval_enabled' => false,
        'policy_fingerprint' => (string) ($policy['fingerprint'] ?? ''),
        'fingerprint' => hash('sha256', $fingerprint_material),
        'reason' => $reason,
        'requirements' => $requirements,
        'native_capabilities' => $native_capabilities,
        'missing_capabilities' => $missing_capabilities,
        'operation_contract' => $operation_contract,
    );
}

function ultracache_advanced_cache_guard_normalize_path($path) {
    $path = is_string($path) ? trim($path) : '';
    if ('' === $path || false !== strpos($path, "\0")) {
        return '';
    }
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#/+#', '/', $path);
    return is_string($path) ? rtrim($path, '/') : '';
}

function ultracache_advanced_cache_guard_resolve_path($path, $must_exist = false) {
    $path = is_string($path) ? trim($path) : '';
    if ('' === $path || false !== strpos($path, "\0")) {
        return '';
    }
    $real = function_exists('realpath') ? realpath($path) : false;
    if (is_string($real) && '' !== $real) {
        return ultracache_advanced_cache_guard_normalize_path($real);
    }
    if ($must_exist) {
        return '';
    }
    $parent = dirname($path);
    $leaf = basename($path);
    if ('' === $leaf || '.' === $leaf || '..' === $leaf) {
        return '';
    }
    $real_parent = function_exists('realpath') ? realpath($parent) : false;
    if (is_string($real_parent) && '' !== $real_parent) {
        return ultracache_advanced_cache_guard_normalize_path(rtrim($real_parent, '/\\') . DIRECTORY_SEPARATOR . $leaf);
    }
    return ultracache_advanced_cache_guard_normalize_path($path);
}

function ultracache_advanced_cache_allowed_file_roots() {
    return array(__ULTRACACHE_CACHE_DIR__);
}

function ultracache_advanced_cache_is_allowed_file_path($path, $must_exist = false) {
    $resolved = ultracache_advanced_cache_guard_resolve_path($path, (bool) $must_exist);
    if ('' === $resolved) {
        return false;
    }
    foreach (ultracache_advanced_cache_allowed_file_roots() as $root) {
        $root = ultracache_advanced_cache_guard_resolve_path($root, false);
        if ('' === $root) {
            continue;
        }
        if ($resolved === $root || 0 === strpos($resolved, $root . '/')) {
            return true;
        }
    }
    return false;
}

function ultracache_advanced_cache_safe_file_get_contents($file) {
    return ultracache_advanced_cache_is_allowed_file_path($file, true) && is_readable($file) ? file_get_contents($file) : false;
}

function ultracache_advanced_cache_safe_file_put_contents($file, $data, $flags = 0, $context = '') {
    $file = is_string($file) ? trim($file) : '';
    if ('' === $file || !ultracache_advanced_cache_is_allowed_file_path($file, false)) {
        return false;
    }
    $dir = dirname($file);
    if ('' !== $dir && '.' !== $dir && !is_dir($dir)) {
        ultracache_advanced_cache_safe_mkdir($dir, 0755, true);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The path is restricted by ultracache_advanced_cache_is_allowed_file_path(); early drop-in writeability must be checked before WP_Filesystem is initialized.
    if ('' !== $dir && '.' !== $dir && (!is_dir($dir) || !is_writable($dir))) {
        if (is_dir($dir)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Repairs permissions only on an UltraCache-allowed cache directory before WP_Filesystem is initialized.
            @chmod($dir, 0755);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Rechecks the same UltraCache-allowed cache directory after the bounded permission repair.
        if (!is_dir($dir) || !is_writable($dir)) {
            return false;
        }
    }
    return @file_put_contents($file, $data, $flags);
}
function ultracache_advanced_cache_safe_unlink($file) {
    if (!ultracache_advanced_cache_is_allowed_file_path($file, false)) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only a path accepted by ultracache_advanced_cache_is_allowed_file_path() before WP_Filesystem is initialized.
    return !file_exists($file) ? true : @unlink($file);
}

function ultracache_advanced_cache_safe_rename($from, $to) {
    if (!ultracache_advanced_cache_is_allowed_file_path($from, true) || !ultracache_advanced_cache_is_allowed_file_path($to, false)) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic rename is restricted to two UltraCache-allowed cache paths before WP_Filesystem is initialized.
    return @rename($from, $to);
}

function ultracache_advanced_cache_safe_mkdir($dir, $mode = 0755, $recursive = true) {
    $dir = is_string($dir) ? trim($dir) : '';
    if ('' === $dir || !ultracache_advanced_cache_is_allowed_file_path($dir, false)) {
        return false;
    }
    if (is_dir($dir)) {
        return true;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates only an UltraCache-allowed cache directory before WP_Filesystem is initialized.
    return @mkdir($dir, $mode, $recursive) || is_dir($dir);
}


function ultracache_advanced_cache_safe_filemtime($file) {
    return ultracache_advanced_cache_is_allowed_file_path($file, true) && is_file($file) ? filemtime($file) : false;
}

function ultracache_advanced_cache_get_validator_metadata($file, $encoding_bucket = 'identity', $html = null, $snapshot = null) {
    if (null === $snapshot && null === $html) { $snapshot = ultracache_page_cache_open_snapshot($file); }
    if (null === $html && is_array($snapshot)) { $html = ultracache_page_cache_read_snapshot($snapshot); }
    return ultracache_page_cache_validator_metadata($html, $encoding_bucket, is_array($snapshot) ? $snapshot : array());
}

function ultracache_advanced_cache_send_validator_headers(array $metadata) {
    if (headers_sent()) {
        return;
    }
    if (!empty($metadata['etag'])) {
        header('ETag: ' . (string) $metadata['etag'], true);
        if (!empty($metadata['date'])) { header('Date: ' . gmdate('D, d M Y H:i:s', $metadata['date']) . ' GMT', true); }
        if (!empty($metadata['last_modified'])) { header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $metadata['last_modified']) . ' GMT', true); }
        else { header_remove('Last-Modified'); }
    }
}

function ultracache_advanced_cache_normalize_etag_for_comparison($etag) {
    $etag = trim((string) $etag);
    if (0 === stripos($etag, 'W/')) {
        $etag = trim(substr($etag, 2));
    }
    return $etag;
}

function ultracache_advanced_cache_if_none_match_matches($request_value, $current_etag) {
    $request_value = trim((string) $request_value);
    $current_etag = ultracache_advanced_cache_normalize_etag_for_comparison($current_etag);
    if ('' === $request_value || '' === $current_etag) {
        return false;
    }
    if ('*' === $request_value) {
        return true;
    }
    foreach (explode(',', $request_value) as $candidate) {
        $candidate = ultracache_advanced_cache_normalize_etag_for_comparison($candidate);
        if ('' !== $candidate && hash_equals($current_etag, $candidate)) {
            return true;
        }
    }
    return false;
}

function ultracache_advanced_cache_request_is_not_modified(array $metadata, $method) {
    $method = strtoupper((string) $method);
    if (!in_array($method, array('GET', 'HEAD'), true)) {
        return false;
    }

    $if_none_match = ultracache_advanced_cache_server_var('HTTP_IF_NONE_MATCH');
    if ('' !== trim($if_none_match)) {
        return ultracache_advanced_cache_if_none_match_matches($if_none_match, (string) ($metadata['etag'] ?? ''));
    }

    return ultracache_page_cache_if_modified_since_matches(ultracache_advanced_cache_server_var('HTTP_IF_MODIFIED_SINCE'), $metadata);
}

function ultracache_advanced_cache_send_not_modified_status() {
    if (headers_sent()) {
        return;
    }
    if (function_exists('header_remove')) {
        header_remove('Content-Type');
        header_remove('Content-Encoding');
        header_remove('Content-Length');
    }
    $protocol = ultracache_advanced_cache_server_var('SERVER_PROTOCOL', 'HTTP/1.1');
    header($protocol . ' 304 Not Modified', true, 304);
}

function ultracache_advanced_cache_safe_readfile($file, $cache_base_dir) {
    if (!ultracache_advanced_cache_is_valid_cache_payload_file($file, $cache_base_dir) || !is_readable($file)) {
        return false;
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile, WordPress.Security.EscapeOutput.OutputNotEscaped -- Early advanced-cache drop-in streams a validated full-page cache payload before WordPress is loaded.
    return readfile($file);
}

function ultracache_advanced_cache_safe_stream_socket_client($remote_socket, $timeout, &$errno = null, &$errstr = null, $flags = STREAM_CLIENT_CONNECT) {
    $timeout = max(0.05, (float) $timeout);
    return @stream_socket_client($remote_socket, $errno, $errstr, $timeout, $flags);
}

function ultracache_advanced_cache_write_all($stream, $payload) {
    if (!is_resource($stream) || !is_string($payload) || '' === $payload || strlen($payload) > 16384) {
        return false;
    }

    $length = strlen($payload);
    $written = 0;
    while ($written < $length) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The early drop-in sends one bounded authenticated loopback request before WordPress APIs are available.
        $chunk = @fwrite($stream, substr($payload, $written));
        if (!is_int($chunk) || $chunk <= 0) {
            return false;
        }
        $written += $chunk;
    }

    return true;
}


function ultracache_advanced_cache_debug_headers_enabled() {
    global $runtime_config;
    if (empty($runtime_config['debug_headers_enabled'])) {
        return false;
    }
    $flag = strtolower(ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_DEBUG', ''));
    return in_array($flag, array('1', 'true', 'yes', 'on'), true);
}

function ultracache_advanced_cache_normalize_cache_path($path) {
    $path = is_string($path) ? trim($path) : '';
    if ('' === $path) {
        return '';
    }
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#/+#', '/', $path);
    return is_string($path) ? rtrim($path, '/') : '';
}

function ultracache_advanced_cache_resolve_cache_path_for_compare($path, $must_exist = false) {
    $path = is_string($path) ? trim($path) : '';
    if ('' === $path) {
        return '';
    }

    if (function_exists('realpath')) {
        $real = realpath($path);
        if (is_string($real) && '' !== $real) {
            return ultracache_advanced_cache_normalize_cache_path($real);
        }

        if (!$must_exist) {
            $parent = dirname($path);
            $leaf = basename($path);
            $real_parent = realpath($parent);
            if (is_string($real_parent) && '' !== $real_parent && '' !== $leaf && '.' !== $leaf && '..' !== $leaf) {
                return ultracache_advanced_cache_normalize_cache_path(rtrim($real_parent, '/\\') . DIRECTORY_SEPARATOR . $leaf);
            }
        }

        if ($must_exist) {
            return '';
        }
    }

    return ultracache_advanced_cache_normalize_cache_path($path);
}

function ultracache_advanced_cache_is_path_within_base($path, $base_dir, $must_exist = false) {
    $resolved_path = ultracache_advanced_cache_resolve_cache_path_for_compare($path, (bool) $must_exist);
    $resolved_base = ultracache_advanced_cache_resolve_cache_path_for_compare($base_dir, true);
    if ('' === $resolved_path || '' === $resolved_base) {
        return false;
    }
    return $resolved_path === $resolved_base || 0 === strpos($resolved_path, $resolved_base . '/');
}

function ultracache_advanced_cache_is_cache_path($path, $base_dir, $must_exist = false) {
    $path = is_string($path) ? trim($path) : '';
    $base_dir = is_string($base_dir) ? trim($base_dir) : '';
    if ('' === $path || '' === $base_dir) {
        return false;
    }
    return ultracache_advanced_cache_is_path_within_base($path, $base_dir, (bool) $must_exist);
}

function ultracache_advanced_cache_is_valid_cache_payload_file($path, $base_dir) {
    if (!ultracache_advanced_cache_is_cache_path($path, $base_dir, true)) {
        return false;
    }

    $resolved = ultracache_advanced_cache_resolve_cache_path_for_compare($path, true);
    if ('' === $resolved) {
        return false;
    }

    return 1 === preg_match(
        '/\Aindex-[a-f0-9]{32}\.html(?:\.[a-f0-9]{64})?(?:\.(?:gz|br))?\z/',
        basename($resolved)
    );
}

function ultracache_advanced_cache_get_esi_metadata($cache_file, $base_dir, $publication = null) {
    $cache_file = is_string($cache_file) ? trim($cache_file) : '';
    $base_dir = is_string($base_dir) ? trim($base_dir) : '';
    if (
        '' === $cache_file ||
        '' === $base_dir ||
        !ultracache_advanced_cache_is_valid_cache_payload_file($cache_file, $base_dir)
    ) {
        return array();
    }

    $metadata = $publication['esi'] ?? null;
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
        'version' => 4,
        'fragmentCount' => $fragment_count,
        'publicCount' => $public_count,
        'privateCount' => $private_count,
        'uniqueFragmentCount' => $unique_fragment_count,
        'woocommerceMiniCart' => 4 === $version && !empty($metadata['woocommerceMiniCart']) && $private_count > 0,
        'deliveryPrepare' => ultracache_page_cache_delivery_prepare($metadata),
            'deliveryManifest' => is_array($metadata['deliveryManifest'] ?? null) ? $metadata['deliveryManifest'] : array(),
        'cookieDelivery' => true === ($metadata['cookieDelivery'] ?? false),
        'minTtl' => $min_ttl,
        'maxTtl' => $max_ttl,
    );
}

function ultracache_advanced_cache_get_litespeed_esi_metadata($cache_file, $base_dir, $publication = null, $snapshot = null) {
    $cache_file = is_string($cache_file) ? trim($cache_file) : '';
    $base_dir = is_string($base_dir) ? trim($base_dir) : '';
    if (
        '' === $cache_file ||
        '' === $base_dir ||
        !ultracache_advanced_cache_is_valid_cache_payload_file($cache_file, $base_dir)
    ) {
        return array();
    }

    $snapshot = is_array($snapshot) ? $snapshot : ultracache_page_cache_open_snapshot($cache_file);
    if (!$snapshot) { return array(); }
    return ultracache_litespeed_esi_metadata_for_snapshot($snapshot);
}

function ultracache_advanced_cache_create_runtime_control_token($secret, $issued_at = null) {
    $secret = is_string($secret) ? trim($secret) : '';
    if ('' === $secret) {
        return '';
    }
    $issued_at = null === $issued_at ? time() : (int) $issued_at;
    if ($issued_at <= 0) {
        return '';
    }
    $payload = 'v2|' . (string) $issued_at . '|ultracache-runtime-control';
    $mac = hash_hmac('sha256', $payload, $secret);
    return 'v2:' . (string) $issued_at . ':' . $mac;
}

function ultracache_advanced_cache_validate_runtime_control_token($token, $secret, $ttl = 900) {
    $token = is_scalar($token) ? trim((string) $token) : '';
    $secret = is_string($secret) ? trim($secret) : '';
    if ('' === $token || '' === $secret || strlen($token) > 160) {
        return false;
    }
    $parts = explode(':', $token);
    if (3 !== count($parts) || 'v2' !== $parts[0]) {
        return false;
    }
    $issued_at = (int) $parts[1];
    $mac = (string) $parts[2];
    $ttl = max(60, min(3600, (int) $ttl));
    $now = time();
    if ($issued_at <= 0 || $issued_at > ($now + 60) || ($now - $issued_at) > $ttl) {
        return false;
    }
    if (1 !== preg_match('/^[a-f0-9]{64}$/', $mac)) {
        return false;
    }
    $expected = hash_hmac('sha256', 'v2|' . (string) $issued_at . '|ultracache-runtime-control', $secret);
    return function_exists('hash_equals') ? hash_equals($expected, $mac) : $expected === $mac;
}

function ultracache_advanced_cache_runtime_control_secret() {
    $constant_names = array(
        'AUTH_KEY',
        'AUTH_SALT',
        'SECURE_AUTH_KEY',
        'SECURE_AUTH_SALT',
        'LOGGED_IN_KEY',
        'LOGGED_IN_SALT',
        'NONCE_KEY',
        'NONCE_SALT',
    );
    $material = array();
    foreach ($constant_names as $constant_name) {
        if (!defined($constant_name)) {
            continue;
        }
        $value = constant($constant_name);
        if (!is_scalar($value)) {
            continue;
        }
        $value = (string) $value;
        if ('' === $value || false !== stripos($value, 'put your unique phrase here')) {
            continue;
        }
        $material[] = $constant_name . '=' . $value;
    }
    return empty($material)
        ? ''
        : hash_hmac('sha256', 'ultracache-revalidate-v1', implode('|', $material));
}

function ultracache_advanced_cache_clean_server_text($value) {
    if (is_array($value) || is_object($value)) {
        return '';
    }
    $value = (string) $value;
    $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value);
    return is_string($value) ? trim($value) : '';
}

function ultracache_advanced_cache_server_var($key, $default = '') {
    if (!isset($_SERVER[$key])) {
        return $default;
    }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Early drop-in fallback is normalized immediately by ultracache_advanced_cache_clean_server_text(); the server key is internal and fixed by callers.
    $value = ultracache_advanced_cache_clean_server_text(function_exists('wp_unslash') ? wp_unslash($_SERVER[$key]) : $_SERVER[$key]);
    return '' === $value ? $default : $value;
}

function ultracache_advanced_cache_normalize_request_uri($uri) {
    $uri = ultracache_advanced_cache_clean_server_text($uri);
    if ('' === $uri) {
        return '';
    }
    if (strlen($uri) > 8192) {
        $uri = substr($uri, 0, 8192);
    }
    if (false !== strpos($uri, '://')) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
        $parsed = parse_url($uri);
        if (!is_array($parsed)) {
            return '';
        }
        $uri = (!empty($parsed['path']) ? (string) $parsed['path'] : '/');
        if (!empty($parsed['query'])) {
            $uri .= '?' . (string) $parsed['query'];
        }
    }
    if ('/' !== substr($uri, 0, 1)) {
        $uri = '/' . ltrim($uri, '/');
    }
    return $uri;
}

// Keep the ordinary early public-cache admission and selectors authoritative.
// An internal prepare must not fall through to provider bootstrap after a refusal.
$ultracache_delivery_selection_complete = false;
try {
$ultracache_read_file = static function ($file) {
    return ultracache_advanced_cache_safe_file_get_contents($file);
};
$ultracache_write_file = static function ($file, $data, $flags = 0) {
    return ultracache_advanced_cache_safe_file_put_contents($file, $data, $flags);
};
$ultracache_delete_file = static function ($file) {
    return ultracache_advanced_cache_safe_unlink($file);
};
$ultracache_move_file = static function ($from, $to) {
    return ultracache_advanced_cache_safe_rename($from, $to);
};
$ultracache_make_dir = static function ($dir, $mode = 0755, $recursive = true) {
    return ultracache_advanced_cache_safe_mkdir($dir, $mode, $recursive);
};
$ultracache_get_filemtime = static function ($file) {
    return ultracache_advanced_cache_safe_filemtime($file);
};
$ultracache_cache_base_dir = __ULTRACACHE_CACHE_DIR__;
$ultracache_advanced_cache_safe_readfile = static function ($file) use ($ultracache_cache_base_dir) {
    return ultracache_advanced_cache_safe_readfile($file, $ultracache_cache_base_dir);
};
$ultracache_advanced_cache_is_cache_path = static function ($path, $base_dir = null, $must_exist = false) use ($ultracache_cache_base_dir) {
    $base_dir = is_string($base_dir) && '' !== trim($base_dir) ? $base_dir : $ultracache_cache_base_dir;
    return ultracache_advanced_cache_is_cache_path($path, $base_dir, (bool) $must_exist);
};

// Use the same existing document boundary as the full WordPress engine.
if (!ultracache_page_cache_accepts_html(ultracache_advanced_cache_server_var('HTTP_ACCEPT', ''))) { return; }

$method = strtoupper((string) ultracache_advanced_cache_server_var('REQUEST_METHOD', 'GET'));
if (!in_array($method, array('GET', 'HEAD'), true)) {
    return;
}

$authorization = trim((string) ultracache_advanced_cache_server_var('HTTP_AUTHORIZATION', ''));
$redirect_authorization = trim((string) ultracache_advanced_cache_server_var('REDIRECT_HTTP_AUTHORIZATION', ''));
$php_auth_user = trim((string) ultracache_advanced_cache_server_var('PHP_AUTH_USER', ''));
if ('' !== $authorization || '' !== $redirect_authorization || '' !== $php_auth_user) {
    return;
}

// Browser reload/DevTools directives control the browser cache; they do not
// force a server HTML rebuild. Signed UltraCache refreshes are checked below.

$raw_http_host = ultracache_advanced_cache_server_var('HTTP_HOST', '');
$request_uri = ultracache_advanced_cache_normalize_request_uri(ultracache_advanced_cache_server_var('REQUEST_URI', ''));
if ('' === $raw_http_host || '' === $request_uri) {
    return;
}
if (strpos($request_uri, '/wp-admin/') === 0 || strpos($request_uri, '/wp-login.php') === 0) {
    return;
}

$runtime_config = array(
    'excluded_paths' => array(
        '/wp-admin/',
        '/wp-login.php',
        '/wc-api/',
        '/wp-json/',
    ),
    'excluded_query_args' => array(
        'preview',
        'customize_changeset_uuid',
        'customize_autosaved',
        'elementor-preview',
        'vc_editable',
        'et_fb',
        'add-to-cart',
        'wc-ajax',
        'remove_item',
        'undo_item',
        'apply_coupon',
        'remove_coupon',
        'order_again',
        'rest_route',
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
        'ultracache_probe_compression',
        'ultracache_sqlite_exposure_probe',
    ),
    'cache_query_strings'            => false,
    'cache_query_allowlist'          => array(),
    'query_cache_policy'             => ultracache_advanced_cache_build_query_cache_policy(false, array(), array()),
    'wpml_parameter_cache'            => ultracache_advanced_cache_normalize_wpml_parameter_cache_contract(array()),
    'multilingual_cache_provider'     => 'none',
    'litespeed_query_cache_key_proof' => ultracache_advanced_cache_build_litespeed_query_cache_key_proof(ultracache_advanced_cache_build_query_cache_policy(false, array(), array())),
    'cookie_policy_rules'           => array(),
    'cookie_policy_digest'          => '',
    'application_public_variants'    => false,
    'unused_php_session_cache_enabled' => false,
    'php_session_settings_identity' => '',
    'woo_safe_mode'                  => false,
    'woocommerce_contract_active'    => false,
    'woocommerce_contract_available' => false,
    'woocommerce_contract_fingerprint' => '',
    'woocommerce_dynamic_paths'      => array(),
    'woocommerce_dynamic_query_rules' => array(),
    'woocommerce_dynamic_query_keys' => array(),
    'debug_headers_enabled'          => false,
    'gzip_enabled'                   => false,
    'brotli_enabled'                 => false,
    'shared_cache_delivery_enabled'  => false,
    'shared_cache_delivery_mode'     => 'disabled',
    'shared_cache_ttl_minutes'       => 0,
    'shared_cache_managed_ttl_minutes' => 1440,
    'varnish_enabled'                => false,
    'varnish_connection_mode'        => '',
    'varnish_stale_while_revalidate_seconds' => 0,
    'litespeed_enabled'               => false,
    'litespeed_site_tag'              => '',
    'configured_site_base'           => '',
    'home_url'                       => '',
    'stale_while_revalidate_enabled' => false,
    'cache_fresh_ttl_minutes'        => 1440,
    'cache_max_stale_minutes'        => 2880,
    'trusted_hosts'                  => array(),
);
$ultracache_normalize_runtime_string_list = static function ($value, $pattern = null) {
    $items = is_array($value) ? $value : preg_split('/\r?\n/', (string) $value);
    if (!is_array($items)) {
        return array();
    }

    $normalized = array();
    foreach ($items as $item) {
        if (is_array($item) || is_object($item)) {
            continue;
        }
        $item = trim((string) $item);
        if ('' === $item) {
            continue;
        }
        $item = preg_replace('/[\x00-\x1F\x7F]/', '', $item);
        $item = is_string($item) ? trim($item) : '';
        if ('' === $item) {
            continue;
        }
        if (is_string($pattern) && '' !== $pattern) {
            $item = preg_replace($pattern, '', strtolower($item));
            $item = is_string($item) ? trim($item) : '';
            if ('' === $item) {
                continue;
            }
        }
        $normalized[$item] = true;
    }

    $normalized = array_keys($normalized);
    sort($normalized);
    return $normalized;
};
$ultracache_normalize_runtime_path = static function ($path) {
    $path = '/' . ltrim((string) $path, '/');
    return '/' === $path ? '/' : rtrim($path, '/') . '/';
};
$ultracache_normalize_runtime_path_list = static function ($value) use ($ultracache_normalize_runtime_string_list, $ultracache_normalize_runtime_path) {
    $paths = array();
    foreach ($ultracache_normalize_runtime_string_list($value) as $path_rule) {
        $wildcard = '*' === substr($path_rule, -1);
        if ($wildcard) {
            $path_rule = substr($path_rule, 0, -1);
        }
        $path_rule = $ultracache_normalize_runtime_path($path_rule);
        $paths[$path_rule . ($wildcard ? '*' : '')] = true;
    }

    $paths = array_keys($paths);
    sort($paths);
    return $paths;
};
$ultracache_normalize_woocommerce_query_rules = static function ($rules) use ($ultracache_normalize_runtime_path) {
    $normalized = array();
    foreach ((array) $rules as $rule) {
        if (!is_array($rule) || empty($rule['query']) || !is_array($rule['query'])) {
            continue;
        }

        $path = $ultracache_normalize_runtime_path($rule['path'] ?? '/');
        $query = array();
        $valid = true;
        foreach ($rule['query'] as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $valid = false;
                break;
            }
            $key = (string) $key;

            if (!is_string($key) || '' === $key) {
                $valid = false;
                break;
            }
            $query[$key] = (string) $value;
        }
        if (!$valid || empty($query)) {
            continue;
        }
        ksort($query);
        $encoded = json_encode(array('path' => $path, 'query' => $query));
        $fingerprint = hash('sha256', is_string($encoded) ? $encoded : serialize($query));
        $normalized[$fingerprint] = array('path' => $path, 'query' => $query);
    }

    $normalized = array_values($normalized);
    usort($normalized, static function ($a, $b) {
        return strcmp((string) json_encode($a), (string) json_encode($b));
    });
    return $normalized;
};
$ultracache_normalize_runtime_config = static function ($config) use ($runtime_config, $ultracache_normalize_runtime_string_list, $ultracache_normalize_runtime_path_list, $ultracache_normalize_woocommerce_query_rules) {
    $config = is_array($config) ? $config : array();

    $excluded_query_args = ultracache_advanced_cache_normalize_query_policy_keys($config['excluded_query_args'] ?? $runtime_config['excluded_query_args']);
    $query_cache_policy = ultracache_advanced_cache_normalize_query_cache_policy(
        $config['query_cache_policy'] ?? ($runtime_config['query_cache_policy'] ?? array()),
        array(
            'cache_query_strings' => !empty($config['cache_query_strings']),
            'cache_query_allowlist' => $config['cache_query_allowlist'] ?? $runtime_config['cache_query_allowlist'],
            'excluded_query_args' => $excluded_query_args,
        )
    );
    $cache_query_allowlist = (array) ($query_cache_policy['allowlist'] ?? array());
    $wpml_parameter_cache = ultracache_advanced_cache_normalize_wpml_parameter_cache_contract(
        $config['wpml_parameter_cache'] ?? ($runtime_config['wpml_parameter_cache'] ?? array())
    );
    $litespeed_query_cache_key_proof = ultracache_advanced_cache_build_litespeed_query_cache_key_proof($query_cache_policy);
    $fresh_ttl_minutes = isset($config['cache_fresh_ttl_minutes']) ? (int) $config['cache_fresh_ttl_minutes'] : (int) $runtime_config['cache_fresh_ttl_minutes'];
    $fresh_ttl_minutes = max(1, min(525600, $fresh_ttl_minutes));
    $max_stale_minutes = isset($config['cache_max_stale_minutes']) ? (int) $config['cache_max_stale_minutes'] : (int) $runtime_config['cache_max_stale_minutes'];
    $max_stale_minutes = max(1, min(525600, $max_stale_minutes));
    return array(
        'excluded_paths'                 => $ultracache_normalize_runtime_path_list($config['excluded_paths'] ?? $runtime_config['excluded_paths']),
        'excluded_query_args'            => $excluded_query_args,
        'cache_query_strings'            => !empty($query_cache_policy['enabled']),
        'cache_query_allowlist'          => $cache_query_allowlist,
        'query_cache_policy'             => $query_cache_policy,
        'wpml_parameter_cache'            => $wpml_parameter_cache,
        'multilingual_cache_provider'     => in_array((string) ($config['multilingual_cache_provider'] ?? 'none'), array('none', 'wpml', 'translatepress', 'polylang', 'ambiguous', 'blocked'), true) ? (string) ($config['multilingual_cache_provider'] ?? 'none') : 'blocked',
        'litespeed_query_cache_key_proof' => $litespeed_query_cache_key_proof,
        'cookie_policy_rules'           => is_array($config['cookie_policy_rules'] ?? null) ? $config['cookie_policy_rules'] : array(),
        'cookie_policy_digest'          => (string) ($config['cookie_policy_digest'] ?? ''),
        'application_public_variants'    => !empty($config['application_public_variants']),
        'unused_php_session_cache_enabled' => !empty($config['unused_php_session_cache_enabled']),
        'php_session_settings_identity' => (string) ($config['php_session_settings_identity'] ?? ''),
        'woo_safe_mode'                  => !empty($config['woo_safe_mode']),
        'woocommerce_contract_active'    => !empty($config['woocommerce_contract_active']),
        'woocommerce_contract_available' => !empty($config['woocommerce_contract_available']),
        'woocommerce_contract_fingerprint' => isset($config['woocommerce_contract_fingerprint']) && 1 === preg_match('/\A[a-f0-9]{64}\z/', (string) $config['woocommerce_contract_fingerprint']) ? (string) $config['woocommerce_contract_fingerprint'] : '',
        'woocommerce_dynamic_paths'      => $ultracache_normalize_runtime_path_list($config['woocommerce_dynamic_paths'] ?? $runtime_config['woocommerce_dynamic_paths']),
        'woocommerce_dynamic_query_rules' => $ultracache_normalize_woocommerce_query_rules($config['woocommerce_dynamic_query_rules'] ?? $runtime_config['woocommerce_dynamic_query_rules']),
        'woocommerce_dynamic_query_keys' => ultracache_advanced_cache_normalize_query_policy_keys($config['woocommerce_dynamic_query_keys'] ?? $runtime_config['woocommerce_dynamic_query_keys']),
        'debug_headers_enabled'          => !empty($config['debug_headers_enabled']),
        'gzip_enabled'                   => !empty($config['gzip_enabled']),
        'brotli_enabled'                 => !empty($config['brotli_enabled']),
        'shared_cache_delivery_enabled'  => !empty($config['shared_cache_delivery_enabled']),
        'shared_cache_delivery_mode'     => in_array(strtolower(trim((string) ($config['shared_cache_delivery_mode'] ?? 'disabled'))), array('managed', 'ttl-only', 'disabled'), true) ? strtolower(trim((string) $config['shared_cache_delivery_mode'])) : 'disabled',
        'shared_cache_ttl_minutes'       => max(0, min(525600, isset($config['shared_cache_ttl_minutes']) ? (int) $config['shared_cache_ttl_minutes'] : 0)),
        'shared_cache_managed_ttl_minutes' => max(1, min(525600, isset($config['shared_cache_managed_ttl_minutes']) ? (int) $config['shared_cache_managed_ttl_minutes'] : 1440)),
        'varnish_enabled'                => !empty($config['varnish_enabled']),
        'varnish_connection_mode'        => in_array($config['varnish_connection_mode'] ?? '', array('http', 'admin'), true) ? $config['varnish_connection_mode'] : '',
        'varnish_stale_while_revalidate_seconds' => max(0, isset($config['varnish_stale_while_revalidate_seconds']) ? (int) $config['varnish_stale_while_revalidate_seconds'] : 0),
        'litespeed_enabled'               => !empty($config['litespeed_enabled']),
        'litespeed_site_tag'              => isset($config['litespeed_site_tag']) && 1 === preg_match('/\Auc_s_[a-f0-9]{20}\z/', (string) $config['litespeed_site_tag']) ? (string) $config['litespeed_site_tag'] : '',
        'configured_site_base'           => isset($config['configured_site_base']) && is_scalar($config['configured_site_base']) ? trim(preg_replace('/[\x00-\x1F\x7F]/', '', (string) $config['configured_site_base'])) : '',
        'home_url'                       => isset($config['home_url']) && is_scalar($config['home_url']) ? trim(preg_replace('/[\x00-\x1F\x7F]/', '', (string) $config['home_url'])) : '',
        'stale_while_revalidate_enabled' => !empty($config['stale_while_revalidate_enabled']),
        'cache_fresh_ttl_minutes'        => $fresh_ttl_minutes,
        'cache_max_stale_minutes'        => $max_stale_minutes,
        'trusted_hosts'                  => $ultracache_normalize_runtime_string_list($config['trusted_hosts'] ?? $runtime_config['trusted_hosts']),
    );
};
$embedded_runtime_config = json_decode(__ULTRACACHE_RUNTIME_CONFIG_JSON__, true);
if (is_array($embedded_runtime_config)) {
    if (!array_key_exists('multilingual_cache_provider', $embedded_runtime_config)
        && !empty($embedded_runtime_config['wpml_parameter_cache']['enabled'])) {
        $embedded_runtime_config['multilingual_cache_provider'] = 'wpml';
    }
    $runtime_config = array_merge($runtime_config, $embedded_runtime_config);
}
$runtime_config = $ultracache_normalize_runtime_config($runtime_config);
// Real provider resolution selects a cached public variant after WordPress boots.
// This does not change any Shared/Variant/Private cookie decision.
if (!empty($runtime_config['application_public_variants']) && null === $ultracache_delivery_entry) { return; }
if (is_array($ultracache_delivery_entry)
    && (empty($runtime_config['varnish_enabled']) || 'http' !== $runtime_config['varnish_connection_mode'])) {
    ultracache_varnish_delivery_refuse(403, 'site-credential-unavailable');
}
if (in_array($runtime_config['multilingual_cache_provider'], array('ambiguous', 'blocked'), true)
    || (!empty($runtime_config['wpml_parameter_cache']['enabled']) && !in_array($runtime_config['multilingual_cache_provider'], array('wpml', 'polylang'), true))) {
    return;
}

$ultracache_runtime_control_secret = ultracache_advanced_cache_runtime_control_secret();

$ultracache_is_woocommerce_session_cookie_name = static function ($cookie_name) {
    $cookie_name = strtolower(trim((string) $cookie_name));
    if ('' === $cookie_name) {
        return false;
    }

    return in_array($cookie_name, array('woocommerce_items_in_cart', 'woocommerce_cart_hash'), true)
        || 0 === strpos($cookie_name, 'wp_woocommerce_session_');
};

$ultracache_has_woocommerce_session_cookie = false;
$ultracache_has_native_woocommerce_session = false;
$ultracache_native_session_name = !empty($runtime_config['unused_php_session_cache_enabled']) && function_exists('session_name') ? session_name() : '';
$ultracache_native_session_candidate = false;
foreach (ultracache_page_cache_cookie_policy_request_names((array) ($_COOKIE ?? array()), ultracache_advanced_cache_server_var('HTTP_COOKIE', '')) as $cookie_name) {
    if ($ultracache_native_session_name !== '' && $cookie_name === $ultracache_native_session_name) { $ultracache_native_session_candidate = true; }
    $ultracache_panel_cookie_rule = ultracache_page_cache_cookie_policy_rule($cookie_name, $runtime_config['cookie_policy_rules']);
    if ('private' === ($ultracache_panel_cookie_rule['action'] ?? '')) {
        // Defer only the central default for the actual native provider. The
        // snapshot and current state still have to approve delivery below.
        if ($cookie_name !== $ultracache_native_session_name || ($ultracache_panel_cookie_rule['scope'] ?? '') !== 'central') { return; }
    }
}
foreach (ultracache_page_cache_request_cookie_names((array) ($_COOKIE ?? array()), ultracache_advanced_cache_server_var('HTTP_COOKIE', '')) as $cookie_name) {
    $cookie_name = ultracache_advanced_cache_clean_server_text($cookie_name);
    if ($ultracache_is_woocommerce_session_cookie_name($cookie_name)) {
        $ultracache_has_woocommerce_session_cookie = true;
    }
    if (0 === strpos($cookie_name, 'wp_woocommerce_session_')) { $ultracache_has_native_woocommerce_session = true; }
}

$ultracache_initial_query_vars = array();
$ultracache_initial_query_string = ultracache_advanced_cache_server_var('QUERY_STRING', '');
if ('' !== $ultracache_initial_query_string) {
    parse_str($ultracache_initial_query_string, $ultracache_initial_query_vars);
}
$ultracache_runtime_request_token = ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_RUNTIME_TOKEN', '');
if ('' === $ultracache_runtime_request_token) {
    $ultracache_runtime_request_token = ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_TOKEN', '');
}
$revalidate_flag = isset($ultracache_initial_query_vars['ultracache_revalidate']) && is_scalar($ultracache_initial_query_vars['ultracache_revalidate'])
    ? ultracache_advanced_cache_clean_server_text($ultracache_initial_query_vars['ultracache_revalidate'])
    : '';
$revalidate_header = ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_REVALIDATE', '');
$revalidate_token = isset($ultracache_initial_query_vars['ultracache_rt']) && is_scalar($ultracache_initial_query_vars['ultracache_rt'])
    ? ultracache_advanced_cache_clean_server_text($ultracache_initial_query_vars['ultracache_rt'])
    : $ultracache_runtime_request_token;
$is_revalidate_request = (
    ('1' === $revalidate_flag || '1' === $revalidate_header)
    && '1' === ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_INTERNAL_REQUEST', '')
    && '' !== $ultracache_runtime_control_secret
    && ultracache_advanced_cache_validate_runtime_control_token($revalidate_token, $ultracache_runtime_control_secret)
);
if ($is_revalidate_request) {
    return;
}

$profile_bypass_header = ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_PROFILE_BYPASS', '');
$profile_bypass_token = $ultracache_runtime_request_token;
$is_profile_bypass_request = (
    ('1' === $profile_bypass_header || 'true' === strtolower((string) $profile_bypass_header))
    && '' !== $ultracache_runtime_control_secret
    && ultracache_advanced_cache_validate_runtime_control_token((string) $profile_bypass_token, $ultracache_runtime_control_secret)
);
if ($is_profile_bypass_request) {
    if (!headers_sent()) {
        header('X-Ultra-Cache-Profile-Bypass: advanced-cache');
    }
    return;
}

$ultracache_initial_internal_control = false;
if (!empty($ultracache_initial_query_vars) && is_array($ultracache_initial_query_vars)) {
    $ultracache_initial_internal_keys = array(
        'ultracache_revalidate' => true,
        'ultracache_rt' => true,
        'ultracache_rv' => true,
        'ultracache_store_profile' => true,
        'ultracache_callback_profile' => true,
        'ultracache_store_profile_verbose' => true,
        'ultracache_store_profile_verbose_settings' => true,
        'ultracache_profile_bypass' => true,
        'ultracache_profile_run' => true,
        'ultracache_runtime_js_scan' => true,
        'ultracache_runtime_js_scan_id' => true,
        'ultracache_runtime_js_scan_token' => true,
        'ultracache_runtime_js_scan_nonce' => true,
        'ultracache_runtime_js_scan_mode' => true,
        'ultracache_runtime_js_scan_context' => true,
    );
    foreach (array_keys($ultracache_initial_query_vars) as $ultracache_initial_query_key) {
        $ultracache_initial_query_key = (string) $ultracache_initial_query_key;
        if (isset($ultracache_initial_internal_keys[$ultracache_initial_query_key])) {
            $ultracache_initial_internal_control = true;
            break;
        }
    }
}
if (!$ultracache_initial_internal_control) {
    foreach (array(
        'HTTP_X_ULTRACACHE_REVALIDATE',
        'HTTP_X_ULTRACACHE_RUNTIME_TOKEN',
        'HTTP_X_ULTRACACHE_TOKEN',
        'HTTP_X_ULTRACACHE_PROFILE_BYPASS',
        'HTTP_X_ULTRACACHE_STORE_PROFILE',
        'HTTP_X_ULTRACACHE_STORE_PROFILE_VERBOSE',
        'HTTP_X_ULTRACACHE_STORE_PROFILE_VERBOSE_SETTINGS',
        'HTTP_X_ULTRACACHE_CALLBACK_PROFILE',
    ) as $ultracache_initial_header) {
        if ('' !== trim((string) ultracache_advanced_cache_server_var($ultracache_initial_header, ''))) {
            $ultracache_initial_internal_control = true;
            break;
        }
    }
}
if ($ultracache_initial_internal_control) {
    return;
}

$force_refresh_header = strtolower((string) ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_FORCE_REFRESH', ''));
$internal_header = (string) ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_INTERNAL_REQUEST', '');
$warm_header = (string) ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_WARM', '');
$force_refresh_token = $ultracache_runtime_request_token;
$force_refresh_valid = ('1' === $force_refresh_header || 'true' === $force_refresh_header)
    && ('1' === $internal_header || '1' === $warm_header)
    && '' !== $ultracache_runtime_control_secret
    && ultracache_advanced_cache_validate_runtime_control_token($force_refresh_token, $ultracache_runtime_control_secret);
if ($force_refresh_valid) {
    if (!headers_sent()) {
        header('X-Ultra-Cache-Force-Refresh: advanced-cache');
    }
    return;
}

$ultracache_queue_revalidate = static function ($target_url, $secret, $configured_site_base, array $public_cookies = array()) {
    $secret = (string) $secret;
    if ('' === $target_url || '' === $secret) {
        return false;
    }
    $public_cookie_header = ultracache_page_cache_public_cookie_header($public_cookies);
    if (false === $public_cookie_header) { return false; }
    $token = ultracache_advanced_cache_create_runtime_control_token($secret);
    if ('' === $token) {
        return false;
    }
    $separator = false !== strpos($target_url, '?') ? '&' : '?';
    try {
        $request_nonce = bin2hex(random_bytes(12));
    } catch (Throwable) {
        $request_nonce = substr(hash_hmac('sha256', $target_url . '|' . sprintf('%.6F', microtime(true)) . '|' . getmypid() . '|' . memory_get_usage(), $secret), 0, 24);
    }
    $request_url = $target_url . $separator . 'ultracache_revalidate=1&ultracache_rt=' . rawurlencode($token) . '&ultracache_rv=' . rawurlencode($request_nonce);
    $accept = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
    $parts = parse_url($request_url);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
    $home_parts = parse_url((string) $configured_site_base);
    if (empty($parts['host']) || empty($home_parts['host'])) {
        return false;
    }

    $scheme = !empty($parts['scheme']) ? strtolower((string) $parts['scheme']) : 'http';
    $host = strtolower((string) $parts['host']);
    $home_host = strtolower((string) $home_parts['host']);
    if (!in_array($scheme, array('http', 'https'), true) || $host !== $home_host) {
        return false;
    }

    $signature = hash_hmac('sha256', 'ultracache-varnish-origin-revalidation|' . (string) $configured_site_base, $secret);
    if ('' === $signature) {
        return false;
    }

    $port = isset($parts['port']) ? (int) $parts['port'] : ('https' === $scheme ? 443 : 80);
    $path = (!empty($parts['path']) ? (string) $parts['path'] : '/') . (!empty($parts['query']) ? '?' . (string) $parts['query'] : '');
    $remote = ('https' === $scheme ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $host_header = $host;
    if (!(('http' === $scheme && 80 === $port) || ('https' === $scheme && 443 === $port))) {
        $host_header .= ':' . (string) $port;
    }

    $errno = 0;
    $errstr = '';
    $fp = ultracache_advanced_cache_safe_stream_socket_client($remote, 0.5, $errno, $errstr, STREAM_CLIENT_CONNECT);
    if (!is_resource($fp)) {
        return false;
    }

    stream_set_blocking($fp, true);
    stream_set_timeout($fp, 0, 500000);
    $out = "GET {$path} HTTP/1.1\r\n";
    $out .= "Host: {$host_header}\r\n";
    $out .= "Connection: Close\r\n";
    $out .= "X-UltraCache-Warm: 1\r\n";
    $out .= "X-UltraCache-Internal-Request: 1\r\n";
    $out .= "X-UltraCache-Force-Refresh: 1\r\n";
    $out .= "X-UltraCache-Revalidate: 1\r\n";
    $out .= "X-UltraCache-Runtime-Token: {$token}\r\n";
    $out .= "X-UltraCache-VCL-Signature: {$signature}\r\n";
    $out .= "Accept: {$accept}\r\n";
    $out .= "Accept-Encoding: identity\r\n";
    if ('' !== $public_cookie_header) { $out .= "Cookie: {$public_cookie_header}\r\n"; }
    $out .= "Cache-Control: no-cache, no-store, must-revalidate, max-age=0\r\n";
    $out .= "Pragma: no-cache\r\n\r\n";
    $written = ultracache_advanced_cache_write_all($fp, $out);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the bounded authenticated early-bootstrap loopback stream.
    fclose($fp);

    return $written;
};

$normalize_path = static function ($path) {
    $path = '/' . ltrim((string) $path, '/');
    return '/' === $path ? '/' : rtrim($path, '/') . '/';
};

$path_matches_rule = static function ($path, $rule) use ($normalize_path) {
    $path = $normalize_path($path);
    $rule = trim((string) $rule);
    if ('' === $rule) {
        return false;
    }

    $wildcard = '*' === substr($rule, -1);
    if ($wildcard) {
        $rule = substr($rule, 0, -1);
    }

    $rule = $normalize_path($rule);
    if ('/' === $rule) {
        return $wildcard || '/' === $path;
    }

    if ($path === $rule) {
        return true;
    }

    return 0 === strpos($path, $rule);
};

$ultracache_sort_query_value = static function ($value) use (&$ultracache_sort_query_value) {
    if (!is_array($value)) {
        return $value;
    }

    foreach ($value as $key => $child) {
        $value[$key] = $ultracache_sort_query_value($child);
    }

    if (array_keys($value) === range(0, count($value) - 1)) {
        usort($value, static function ($a, $b) {
            return strcmp((string) json_encode($a), (string) json_encode($b));
        });
        return $value;
    }

    ksort($value);
    return $value;
};

$ultracache_normalize_query_vars = static function ($query_vars, $allowlist) use ($ultracache_sort_query_value) {
    if (!is_array($query_vars) || empty($query_vars) || empty($allowlist)) {
        return array();
    }

    $lookup = array();
    foreach ((array) $allowlist as $allowed_key) {
        $allowed_key = (string) $allowed_key;
        if ('' !== $allowed_key) {
            $lookup[$allowed_key] = true;
        }
    }

    $filtered = array();
    foreach ($query_vars as $query_key => $query_value) {
        $normalized_key = (string) $query_key;
        if ('' === $normalized_key) {
            continue;
        }
        if (!empty($lookup) && !isset($lookup[$normalized_key])) {
            continue;
        }

        $filtered[$normalized_key] = $ultracache_sort_query_value($query_value);
    }

    if (empty($filtered)) {
        return array();
    }

    ksort($filtered);
    return $filtered;
};

$ultracache_normalize_query_key = static function ($query_key) {
    $query_key = (string) $query_key;
    return is_string($query_key) ? $query_key : '';
};

$ultracache_evaluate_query_for_cache = static function ($query_vars, $runtime_config) use ($ultracache_sort_query_value, $ultracache_normalize_query_key) {
    if (!is_array($query_vars) || empty($query_vars)) {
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

    $query_policy = (array) ($runtime_config['query_cache_policy'] ?? array());
    $generic_enabled = !empty($query_policy['enabled']);
    $generic_allowlist = (array) ($query_policy['allowlist'] ?? ($runtime_config['cache_query_allowlist'] ?? array()));
    $generic_lookup = array();
    foreach ($generic_allowlist as $allowed_key) {
        $allowed_key = $ultracache_normalize_query_key($allowed_key);
        if ('' !== $allowed_key) {
            $generic_lookup[$allowed_key] = true;
        }
    }

    $wpml_contract = ultracache_advanced_cache_normalize_wpml_parameter_cache_contract(
        $runtime_config['wpml_parameter_cache'] ?? array()
    );
    $wpml_enabled = !empty($wpml_contract['enabled']);
    $wpml_key = $wpml_enabled ? (string) ($wpml_contract['query_key'] ?? 'lang') : '';
    $wpml_languages = $wpml_enabled ? (array) ($wpml_contract['languages'] ?? array()) : array();

    $normalized = array();
    $wpml_candidate = false;
    $wpml_language = '';

    foreach ($query_vars as $query_key => $query_value) {
        $raw_key = (string) $query_key;
        $normalized_key = $ultracache_normalize_query_key($raw_key);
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

        $normalized[$normalized_key] = $ultracache_sort_query_value($query_value);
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
};

$ultracache_get_first_non_allowlisted_query_key = static function ($query_vars, $allowlist) use ($ultracache_normalize_query_key) {
    if (!is_array($query_vars) || empty($query_vars)) {
        return '';
    }

    $lookup = array();
    foreach ((array) $allowlist as $allowed_key) {
        $allowed_key = $ultracache_normalize_query_key($allowed_key);
        if ('' !== $allowed_key) {
            $lookup[$allowed_key] = true;
        }
    }

    if (empty($lookup)) {
        return '';
    }

    foreach (array_keys($query_vars) as $query_key) {
        $normalized_key = $ultracache_normalize_query_key($query_key);
        if ('' === $normalized_key || !isset($lookup[$normalized_key])) {
            return '' !== $normalized_key ? $normalized_key : (string) $query_key;
        }
    }

    return '';
};

$ultracache_hard_security_paths = array_merge(
    array(
        '/wp-admin/',
        '/wp-login.php',
        '/wp-json/',
        '/xmlrpc.php',
        '/wp-cron.php',
        '/wp-comments-post.php',
        '/wc-api/',
        '/ultracache-varnishtest/',
    ),
    !empty($runtime_config['woo_safe_mode']) ? (array) ($runtime_config['woocommerce_dynamic_paths'] ?? array()) : array()
);
$ultracache_hard_security_paths = array_values(array_unique($ultracache_hard_security_paths));

$ultracache_internal_control_query_args = array(
    'ultracache_critical_css_source',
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

$ultracache_has_internal_control_query_marker = static function ($query_vars) use ($ultracache_normalize_query_key, $ultracache_internal_control_query_args) {
    if (!is_array($query_vars) || empty($query_vars)) {
        return false;
    }

    $lookup = array_fill_keys($ultracache_internal_control_query_args, true);
    foreach (array_keys($query_vars) as $query_key) {
        $query_key = $ultracache_normalize_query_key($query_key);
        if (isset($lookup[$query_key])) {
            return true;
        }
    }

    return false;
};

$ultracache_has_internal_control_header_marker = static function () {
    foreach (array(
        'HTTP_X_ULTRACACHE_REVALIDATE',
        'HTTP_X_ULTRACACHE_RUNTIME_TOKEN',
        'HTTP_X_ULTRACACHE_TOKEN',
        'HTTP_X_ULTRACACHE_PROFILE_BYPASS',
        'HTTP_X_ULTRACACHE_STORE_PROFILE',
        'HTTP_X_ULTRACACHE_STORE_PROFILE_VERBOSE',
        'HTTP_X_ULTRACACHE_STORE_PROFILE_VERBOSE_SETTINGS',
        'HTTP_X_ULTRACACHE_CALLBACK_PROFILE',
    ) as $header) {
        if ('' !== trim((string) ultracache_advanced_cache_server_var($header, ''))) {
            return true;
        }
    }

    return false;
};

$ultracache_parse_host_authority = static function ($authority) {
    $authority = trim((string) $authority);
    if ('' === $authority) {
        return array('host' => '', 'port' => 0);
    }

    if (false !== strpos($authority, ',')) {
        $parts = explode(',', $authority);
        $authority = (string) reset($parts);
    }

    $authority = preg_replace('/\s+/', '', $authority);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
    $parsed = parse_url('http://' . ltrim((string) $authority, '/'));
    $host = is_array($parsed) && !empty($parsed['host']) ? (string) $parsed['host'] : '';
    $port = is_array($parsed) && isset($parsed['port']) ? (int) $parsed['port'] : 0;

    $host = strtolower(rtrim(trim($host), '.'));
    if ('' === $host || !preg_match('/^(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])$/i', $host)) {
        return array('host' => '', 'port' => 0);
    }

    if ($port < 1 || $port > 65535) {
        $port = 0;
    }

    return array('host' => $host, 'port' => $port);
};

$ultracache_normalize_host = static function ($host) use ($ultracache_parse_host_authority) {
    $authority = $ultracache_parse_host_authority($host);
    return (string) ($authority['host'] ?? '');
};
$ultracache_trusted_hosts = array();
foreach ((array) ($runtime_config['trusted_hosts'] ?? array()) as $trusted_host) {
    $trusted_host = $ultracache_normalize_host($trusted_host);
    if ('' !== $trusted_host) {
        $ultracache_trusted_hosts[$trusted_host] = true;
    }
}
$incoming_authority = $ultracache_parse_host_authority($raw_http_host);
$incoming_host = (string) ($incoming_authority['host'] ?? '');
$incoming_port = max(0, (int) ($incoming_authority['port'] ?? 0));
if ('' === $incoming_host || empty($ultracache_trusted_hosts) || !isset($ultracache_trusted_hosts[$incoming_host])) {
    return;
}

$ultracache_detect_request_scheme = static function () {
    $https_value = strtolower((string) ultracache_advanced_cache_server_var('HTTPS', ''));
    $server_port = ultracache_advanced_cache_server_var('SERVER_PORT', '');
    $is_ssl = ('' !== $https_value && 'off' !== $https_value)
        || ('443' === $server_port);

    if ($is_ssl) {
        return 'https';
    }

    $forwarded_proto_parts = explode(',', ultracache_advanced_cache_server_var('HTTP_X_FORWARDED_PROTO', ''));
    $forwarded_proto = strtolower(trim((string) reset($forwarded_proto_parts)));
    if ('https' === $forwarded_proto) {
        return 'https';
    }

    $forwarded_scheme = strtolower(trim((string) ultracache_advanced_cache_server_var('HTTP_X_FORWARDED_SCHEME', '')));
    if ('https' === $forwarded_scheme) {
        return 'https';
    }

    $forwarded_ssl = strtolower(trim((string) ultracache_advanced_cache_server_var('HTTP_X_FORWARDED_SSL', '')));
    if (in_array($forwarded_ssl, array('on', '1', 'true', 'https'), true)) {
        return 'https';
    }

    $frontend_https = strtolower(trim((string) ultracache_advanced_cache_server_var('HTTP_FRONT_END_HTTPS', '')));
    if (in_array($frontend_https, array('on', '1', 'true'), true)) {
        return 'https';
    }

    $cloudfront_proto = strtolower(trim((string) ultracache_advanced_cache_server_var('HTTP_CLOUDFRONT_FORWARDED_PROTO', '')));
    if ('https' === $cloudfront_proto) {
        return 'https';
    }

    $cf_visitor = (string) ultracache_advanced_cache_server_var('HTTP_CF_VISITOR', '');
    if (false !== stripos($cf_visitor, '"scheme":"https"')) {
        return 'https';
    }

    return 'http';
};
$scheme = $ultracache_detect_request_scheme();
$url = $scheme . '://' . $incoming_host . ($incoming_port > 0 ? ':' . $incoming_port : '') . $request_uri;
// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
$parts = parse_url($url);
if (empty($parts['host'])) {
    return;
}

$path = isset($parts['path']) ? $normalize_path((string) $parts['path']) : '/';
foreach ($ultracache_hard_security_paths as $excluded_path) {
    if ($path_matches_rule($path, $excluded_path)) {
        return;
    }
}
foreach ((array) ($runtime_config['excluded_paths'] ?? array()) as $excluded_path) {
    if ($path_matches_rule($path, $excluded_path)) {
        return;
    }
}

$query_vars = array();
if (!empty($parts['query'])) {
    parse_str((string) $parts['query'], $query_vars);
}

$ultracache_normalize_woo_query_key = static function ($key) {
    return (string) $key;
};
$normalized_woo_query_vars = array();
foreach ((array) $query_vars as $query_key => $query_value) {
    if (is_array($query_value) || is_object($query_value)) {
        continue;
    }
    $query_key = $ultracache_normalize_woo_query_key($query_key);
    if ('' !== $query_key) {
        $normalized_woo_query_vars[$query_key] = (string) $query_value;
    }
}

$woo_route_query_rules = !empty($runtime_config['woo_safe_mode']) ? (array) ($runtime_config['woocommerce_dynamic_query_rules'] ?? array()) : array();
foreach ($woo_route_query_rules as $woo_query_rule) {
    if (!is_array($woo_query_rule) || $path !== (string) ($woo_query_rule['path'] ?? '/')) {
        continue;
    }
    $required = (array) ($woo_query_rule['query'] ?? array());
    if (empty($required)) {
        continue;
    }
    $matched = true;
    foreach ($required as $query_key => $query_value) {
        if (!array_key_exists($query_key, $normalized_woo_query_vars) || (string) $normalized_woo_query_vars[$query_key] !== (string) $query_value) {
            $matched = false;
            break;
        }
    }
    if ($matched) {
        return;
    }
}

$woo_dynamic_query_keys = array_fill_keys((array) ($runtime_config['woocommerce_dynamic_query_keys'] ?? array()), true);
foreach (array_keys($normalized_woo_query_vars) as $query_key) {
    if (isset($woo_dynamic_query_keys[$query_key])) {
        return;
    }
}

$excluded_query_args_lookup = array_fill_keys(
    (array) (($runtime_config['query_cache_policy']['hard_blocked_keys'] ?? array())),
    true
);
foreach (array_keys($query_vars) as $query_key) {
    $query_key = $ultracache_normalize_query_key($query_key);
    if ('' !== $query_key && isset($excluded_query_args_lookup[$query_key])) {
        return;
    }
}

$normalized_query_vars = array();
if (!empty($query_vars)) {
    $query_evaluation = $ultracache_evaluate_query_for_cache($query_vars, $runtime_config);
    if (empty($query_evaluation['cacheable'])) {
        return;
    }

    $normalized_query_vars = (array) ($query_evaluation['normalized_vars'] ?? array());
    if (empty($normalized_query_vars)) {
        return;
    }
}

$host = ultracache_advanced_cache_normalize_cache_host_segment((string) $parts['host']);
$cache_key_path = isset($parts['path']) ? trim((string) $parts['path'], '/') : '';
$cache_key_path = preg_replace('#[^A-Za-z0-9/_-]#', '-', $cache_key_path);
$cache_key_path = trim((string) $cache_key_path, '/');
if ('' === $cache_key_path) {
    $cache_key_path = 'index';
}

$normalized = $scheme . '://' . strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . '/' . ltrim((string) ($parts['path'] ?? '/'), '/');
if (!empty($normalized_query_vars)) {
    $cache_key_path .= '/.query-family-' . md5($normalized);
    $normalized .= '?' . http_build_query($normalized_query_vars, '', '&', PHP_QUERY_RFC3986);
}
$hash = md5($normalized);
if (ultracache_page_cache_has_cookie_variants($runtime_config['cookie_policy_rules'])) {
    $ultracache_public_cookies = ultracache_page_cache_public_cookie_values($runtime_config['cookie_policy_rules'],
        (array) ($_COOKIE ?? array()), ultracache_advanced_cache_server_var('HTTP_COOKIE', ''));
    $cache_key_path .= '/.cookie-' . ultracache_page_cache_cookie_variant_key($ultracache_public_cookies);
}
$cache_file = $ultracache_cache_base_dir . '/' . $host . '/' . $cache_key_path . '/index-' . $hash . '.html';
if (!ultracache_advanced_cache_is_valid_cache_payload_file($cache_file, $ultracache_cache_base_dir) || !is_readable($cache_file) || @filesize($cache_file) < 1) {
    return;
}

$publication_snapshot = ultracache_page_cache_open_snapshot($cache_file);
if (!$publication_snapshot) {
    if ($ultracache_native_session_candidate) { $GLOBALS['ultracache_php_session_hit_refusal'] = 'approval-unavailable'; }
    return;
}
$publication = $publication_snapshot['metadata'];
$ultracache_session_approval = $publication['php_session_public'] ?? null;
if (array_key_exists('php_session_public',$publication)) {
    if (empty($runtime_config['unused_php_session_cache_enabled'])) { $GLOBALS['ultracache_php_session_hit_refusal'] = 'feature-disabled'; return; }
    if (!is_array($ultracache_session_approval)
        || ($ultracache_session_approval['version'] ?? null) !== 1
        || !is_string($ultracache_session_approval['settings_identity'] ?? null)
        || !hash_equals($runtime_config['php_session_settings_identity'],$ultracache_session_approval['settings_identity'])) {
        $GLOBALS['ultracache_php_session_hit_refusal'] = 'approval-not-current'; return;
    }
    // A settings save can replace this file while FPM still executes its old
    // OPcache entry. Reuse the existing small drop-in header as the current
    // configuration authority; never query SQL/bootstrap WP for a session HIT.
    $ultracache_live_dropin = @fopen(__FILE__,'rb');
    $ultracache_live_header = $ultracache_live_dropin ? fread($ultracache_live_dropin,512) : false;
    if ($ultracache_live_dropin) { fclose($ultracache_live_dropin); }
    if (!is_string($ultracache_live_header)
        || !preg_match('/Embedded Runtime Config Hash: ([a-f0-9]{64})/',$ultracache_live_header,$ultracache_live_match)
        || !hash_equals('__ULTRACACHE_RUNTIME_CONFIG_HASH__',$ultracache_live_match[1])
        || !preg_match('/Drop-in Build: ([^\r\n]+)/',$ultracache_live_header,$ultracache_live_match)
        || trim($ultracache_live_match[1]) !== '__ULTRACACHE_DROPIN_BUILD__') {
        $GLOBALS['ultracache_php_session_hit_refusal'] = 'runtime-policy-not-current'; return;
    }
} elseif ($ultracache_native_session_candidate) { $GLOBALS['ultracache_php_session_hit_refusal'] = 'approval-unavailable'; return; }
$esi_metadata = ultracache_advanced_cache_get_esi_metadata($cache_file, $ultracache_cache_base_dir, $publication);
$is_esi_parent = !empty($esi_metadata);
// Settings invalidation normally retires this file. A retained publication
// still requires its proxy; never send raw directives after ESI delivery OFF.
if ($is_esi_parent && empty($runtime_config['varnish_enabled'])) { return; }
$litespeed_esi_metadata = !empty($runtime_config['litespeed_enabled'])
    ? ultracache_advanced_cache_get_litespeed_esi_metadata($cache_file, $ultracache_cache_base_dir, $publication, $publication_snapshot)
    : array();
$is_litespeed_esi_parent = !empty($litespeed_esi_metadata);

/*
 * WooCommerce session cookies remain a normal full-page cache bypass unless
 * this exact cache object is a verified Woo mini-cart ESI parent for the
 * selected native provider. A Varnish candidate can refill its proxy cache
 * from these already-public stored bytes, without rendering/storing a new
 * personalized document. All earlier request/path/cookie checks still apply.
 */
$ultracache_litespeed_woocommerce_shared_parent = false;
$ultracache_varnish_woocommerce_shared_parent = false;
if ($ultracache_has_woocommerce_session_cookie) {
    $ultracache_litespeed_woocommerce_shared_parent = !empty($runtime_config['litespeed_enabled'])
        && empty($runtime_config['varnish_enabled'])
        && $is_litespeed_esi_parent
        && !empty($litespeed_esi_metadata['woocommerceMiniCart']);

    $ultracache_varnish_woocommerce_shared_parent = ultracache_page_cache_is_varnish_woo_esi_cached_parent(
        !empty($runtime_config['varnish_enabled']), $esi_metadata,
        ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_ESI_CANDIDATE', ''),
        ultracache_advanced_cache_server_var('HTTP_SURROGATE_CAPABILITY', '')
    );
}

$ultracache_get_accept_encoding_quality = static function ($header_value, $encoding_name) {
    $header_value = strtolower((string) $header_value);
    $encoding_name = strtolower(trim((string) $encoding_name));
    if ('' === $header_value || '' === $encoding_name) {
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

        if ($token === $encoding_name) {
            return $quality;
        }

        if ('*' === $token) {
            $wildcard_quality = $quality;
        }
    }

    return null === $wildcard_quality ? 0.0 : (float) $wildcard_quality;
};

$encoding = (string) ultracache_advanced_cache_server_var('HTTP_ACCEPT_ENCODING', '');
$serve_file = $cache_file;
$encoding_bucket = 'identity';
$content_encoding = '';
$encoding_candidates = array();
$brotli_quality = $ultracache_get_accept_encoding_quality($encoding, 'br');
$gzip_quality = $ultracache_get_accept_encoding_quality($encoding, 'gzip');

if (!$is_esi_parent && !$is_litespeed_esi_parent && $brotli_quality > 0.0) {
    $encoding_candidates[] = array(
        'file'     => ultracache_page_cache_encoded_path($cache_file, $publication, 'br'),
        'bucket'   => 'brotli',
        'header'   => 'br',
        'quality'  => $brotli_quality,
        'priority' => 2,
    );
}
if (!$is_litespeed_esi_parent && $gzip_quality > 0.0) {
    $encoding_candidates[] = array(
        'file'     => ultracache_page_cache_encoded_path($cache_file, $publication, 'gz'),
        'bucket'   => 'gzip',
        'header'   => 'gzip',
        'quality'  => $gzip_quality,
        'priority' => 1,
    );
}

usort(
    $encoding_candidates,
    static function ($left, $right) {
        if ((float) $left['quality'] === (float) $right['quality']) {
            return (int) $right['priority'] <=> (int) $left['priority'];
        }
        return (float) $right['quality'] <=> (float) $left['quality'];
    }
);

foreach ($encoding_candidates as $candidate) {
    $candidate_file = (string) $candidate['file'];
    if (!$ultracache_advanced_cache_is_cache_path($candidate_file)) { continue; }
    if (!is_file($candidate_file) || !is_readable($candidate_file) || @filesize($candidate_file) < 1) {
        // A referenced encoding disappeared. WordPress can restore it from
        // the cached HTML and report real IO failure through Error History.
        return;
    }

    $serve_file = $candidate_file;
    $encoding_bucket = (string) $candidate['bucket'];
    $content_encoding = (string) $candidate['header'];
    break;
}



$ultracache_delivery_selection_complete = true;
} finally {
    if (is_array($ultracache_delivery_entry) && !$ultracache_delivery_selection_complete) {
        if (!headers_sent()) {
            foreach (ultracache_varnish_delivery_publication_conflict_headers($_SERVER,
                defined('ULTRACACHE_VARNISH_PASSWORD') ? ULTRACACHE_VARNISH_PASSWORD : '',
                'public-publication-unavailable', headers_list()) as $name => $value) { header($name . ': ' . $value); }
        }
        ultracache_varnish_delivery_refuse(409, 'public-publication-unavailable');
    }
}

/**
 * Normalize an exact public URL for the LiteSpeed URL-tag contract.
 *
 * @param string $url      Public URL.
 * @param string $home_url Canonical WordPress home URL.
 * @return string
 */
function ultracache_advanced_cache_normalize_litespeed_tag_url($url, $home_url = '')
{
    $url = trim(html_entity_decode((string) $url, ENT_QUOTES, 'UTF-8'));
    if ('' === $url || false !== strpos($url, "\0")) {
        return '';
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
    $home_parts = parse_url((string) $home_url);
    $preferred_scheme = is_array($home_parts) && !empty($home_parts['scheme'])
        ? strtolower((string) $home_parts['scheme'])
        : 'http';
    $home_host = is_array($home_parts) && !empty($home_parts['host'])
        ? strtolower((string) $home_parts['host'])
        : '';

    if (0 === strpos($url, '//')) {
        $url = $preferred_scheme . ':' . $url;
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return '';
    }

    $path = isset($parts['path']) ? rawurldecode((string) $parts['path']) : '';
    if ('' !== $path) {
        $path = '/' . ltrim(str_replace('\\', '/', $path), '/');
    }

    $normalized = '';
    if (!empty($parts['scheme'])) {
        $scheme = strtolower((string) $parts['scheme']);
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        if ('' !== $home_host && $home_host === $host && '' !== $preferred_scheme) {
            $scheme = $preferred_scheme;
        }
        $normalized .= $scheme . '://';
    }
    if (!empty($parts['user'])) {
        $normalized .= (string) $parts['user'];
        if (isset($parts['pass'])) {
            $normalized .= ':' . (string) $parts['pass'];
        }
        $normalized .= '@';
    }
    if (!empty($parts['host'])) {
        $normalized .= strtolower((string) $parts['host']);
    }
    if (!empty($parts['port'])) {
        $normalized .= ':' . (int) $parts['port'];
    }
    $normalized .= $path;

    return $normalized;
}

/**
 * Return the exact LiteSpeed URL tag used by the WordPress runtime.
 *
 * @param string $url      Public URL.
 * @param string $home_url Canonical WordPress home URL.
 * @return string
 */
function ultracache_advanced_cache_get_litespeed_url_tag($url, $home_url = '')
{
    $url = ultracache_advanced_cache_normalize_litespeed_tag_url($url, $home_url);
    return '' !== $url ? 'uc_u_' . substr(hash('sha256', $url), 0, 24) : '';
}


/** Read the validated semantic LiteSpeed tags stored with one cached HTML object. */
function ultracache_advanced_cache_get_litespeed_semantic_tags($cache_file, $base_dir, $publication = null)
{
    $cache_file = (string) $cache_file;
    if (!ultracache_advanced_cache_is_valid_cache_payload_file($cache_file, $base_dir)) { return array(); }
    $decoded = is_array($publication) ? array('version' => 1, 'tags' => $publication['tags']) : null;
    if (!is_array($decoded) || 1 !== (int) ($decoded['version'] ?? 0) || !is_array($decoded['tags'] ?? null)) {
        return array();
    }

    $tags = array();
    foreach ($decoded['tags'] as $tag) {
        $tag = is_scalar($tag) ? trim((string) $tag) : '';
        if ('' === $tag || 1 !== preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $tag)) {
            continue;
        }
        if (0 === strpos($tag, 'uc_s_') || 0 === strpos($tag, 'uc_u_')) {
            continue;
        }
        $tags[$tag] = $tag;
    }
    return array_values($tags);
}

/**
 * Send the public shared-cache contract for an UltraCache HTML object.
 *
 * @param array  $config    Runtime configuration.
 * @param bool   $cacheable Whether this response should receive a positive shared TTL.
 * @param string    $url                 Exact public request URL.
 * @param bool|null $litespeed_cacheable Optional LSCache-specific override.
 * @param array     $esi_metadata        Optional normalized Varnish ESI parent metadata.
 * @param array     $litespeed_semantic_tags Optional LiteSpeed semantic cache tags.
 * @param array     $litespeed_esi_metadata Optional native LiteSpeed ESI parent metadata.
 * @param bool      $litespeed_woocommerce_shared_parent Whether this request uses the Woo ESI shared-parent vary bucket.
 * @return void
 */
function ultracache_advanced_cache_send_shared_html_headers(array $config, $cacheable = true, $url = '', $litespeed_cacheable = null, array $esi_metadata = array(), array $litespeed_semantic_tags = array(), array $litespeed_esi_metadata = array(), $litespeed_woocommerce_shared_parent = false, $varnish_public_snapshot = false)
{
    $shared_cache_enabled = !empty($config['shared_cache_delivery_enabled']);
    $litespeed_enabled = !empty($config['litespeed_enabled']);
    $litespeed_esi_parent = $litespeed_enabled
        && !empty($litespeed_esi_metadata)
        && 2 === (int) ($litespeed_esi_metadata['version'] ?? 0)
        && (int) ($litespeed_esi_metadata['fragmentCount'] ?? 0) > 0;
    if (headers_sent()) { return; }
    if (!$shared_cache_enabled) {
        // Match PHP delivery: cached HTML must recheck cookies on navigation.
        $browser_policy_present = false;
        foreach (headers_list() as $line) {
            if (0 === stripos($line, 'Cache-Control:')) { $browser_policy_present = true; break; }
        }
        if (!$cacheable || !$browser_policy_present) {
            header('Cache-Control: ' . ($cacheable ? 'max-age=0, must-revalidate' : 'private, no-store, max-age=0, must-revalidate'), true);
        }
        if (!$litespeed_enabled) { return; }
    }

    $shared_cache_minutes = max(1, min(525600, (int) ($config['cache_fresh_ttl_minutes'] ?? $config['shared_cache_managed_ttl_minutes'] ?? 1440)));
    $shared_cache_seconds = $shared_cache_minutes * 60;
    $litespeed_minutes = max(1, min(525600, (int) ($config['cache_fresh_ttl_minutes'] ?? 1440)));
    $litespeed_seconds = $litespeed_minutes * 60;

    if ($shared_cache_enabled) {
        $is_esi_parent = (int) ($esi_metadata['fragmentCount'] ?? 0) > 0 && in_array((int) ($esi_metadata['version'] ?? 0), array(1, 2, 3, 4), true);
        if ($is_esi_parent && function_exists('header_remove')) {
            header_remove('ETag');
            header_remove('Last-Modified');
        }
        $esi_count = $is_esi_parent ? max(1, (int) ($esi_metadata['fragmentCount'] ?? 1)) : 0;
        $esi_public_count = $is_esi_parent ? max(0, min($esi_count, (int) ($esi_metadata['publicCount'] ?? $esi_count))) : 0;
        $esi_private_count = $is_esi_parent ? max(0, min($esi_count - $esi_public_count, (int) ($esi_metadata['privateCount'] ?? 0))) : 0;
        $esi_unique_count = $is_esi_parent ? max(1, min($esi_count, (int) ($esi_metadata['uniqueFragmentCount'] ?? $esi_count))) : 0;
        $esi_min_ttl = $is_esi_parent ? max(0, (int) ($esi_metadata['minTtl'] ?? 0)) : 0;
        $esi_max_ttl = $is_esi_parent ? max($esi_min_ttl, (int) ($esi_metadata['maxTtl'] ?? $esi_min_ttl)) : 0;

        if (!$cacheable) {
            header('Cache-Control: private, no-store, max-age=0, must-revalidate', true);
            header('Surrogate-Control: ' . ($is_esi_parent ? 'content="ESI/1.0", no-store' : 'no-store'), true);
            header('X-UltraCache-Cacheable: 0');
            header('X-UltraCache-Surrogate-TTL: 0');
            header('X-UltraCache-Stale-While-Revalidate: 0');
            if ($is_esi_parent) {
                header('X-UltraCache-ESI: 1');
                header('X-UltraCache-ESI-Count: ' . (string) $esi_count);
                header('X-UltraCache-ESI-Public-Count: ' . (string) $esi_public_count);
                header('X-UltraCache-ESI-Private-Count: ' . (string) $esi_private_count);
                header('X-UltraCache-ESI-Unique-Count: ' . (string) $esi_unique_count);
                header('X-UltraCache-ESI-TTL-Min: ' . (string) $esi_min_ttl);
                header('X-UltraCache-ESI-TTL-Max: ' . (string) $esi_max_ttl);
            }
        } else {
            $stale_seconds = max(0, (int) ($config['varnish_stale_while_revalidate_seconds'] ?? 0));
            $cache_control = 'public, max-age=0, s-maxage=' . (string) $shared_cache_seconds
                . ', stale-while-revalidate=' . (string) $stale_seconds;

            $browser_policy_present = false;
            foreach (headers_list() as $line) {
                if (0 === stripos($line, 'Cache-Control:')) { $browser_policy_present = true; break; }
            }
            if (!$browser_policy_present) { header('Cache-Control: ' . $cache_control, true); }
            if (true === ($esi_metadata['cookieDelivery'] ?? false) && !empty($esi_metadata['deliveryPrepare'])) {
                header('X-UltraCache-Cookie-Delivery: 1');
                header('X-UltraCache-Delivery-Prepare: ' . $esi_metadata['deliveryPrepare']);
                header('X-UltraCache-ESI-Private-Count: 0');
            }
            if ($is_esi_parent) {
                header('Surrogate-Control: content="ESI/1.0"', true);
                header('X-UltraCache-ESI: 1');
                header('X-UltraCache-ESI-Count: ' . (string) $esi_count);
                header('X-UltraCache-ESI-Public-Count: ' . (string) $esi_public_count);
                header('X-UltraCache-ESI-Private-Count: ' . (string) $esi_private_count);
                header('X-UltraCache-ESI-Unique-Count: ' . (string) $esi_unique_count);
                header('X-UltraCache-ESI-TTL-Min: ' . (string) $esi_min_ttl);
                header('X-UltraCache-ESI-TTL-Max: ' . (string) $esi_max_ttl);
                $esi_candidate = ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_ESI_CANDIDATE', '');
                if ($esi_private_count > 0 && ('1' !== $esi_candidate || $varnish_public_snapshot)) {
                    header('X-UltraCache-ESI-Shared-Parent: 1');
                    if (!empty($esi_metadata['deliveryPrepare'])) {
                        header('X-UltraCache-Delivery-Prepare: ' . $esi_metadata['deliveryPrepare']);
                    }
                }
            }
            header('X-UltraCache-Cacheable: 1');
            header('X-UltraCache-Surrogate-TTL: ' . (string) $shared_cache_seconds);
            header('X-UltraCache-Stale-While-Revalidate: ' . (string) $stale_seconds);
            header('X-UltraCache-Shared-Cache-Mode: managed');
        }
    }

    if (!$litespeed_enabled) {
        return;
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The advanced-cache drop-in loads before wp_parse_url() is available.
    $url_parts = parse_url((string) $url);
    $litespeed_cacheable = null === $litespeed_cacheable ? $cacheable : (bool) $litespeed_cacheable;
    $litespeed_cacheable = $litespeed_cacheable && (!is_array($url_parts) || empty($url_parts['query']))
        && !ultracache_page_cache_public_cookie_values((array) ($config['cookie_policy_rules'] ?? array()),
            (array) ($_COOKIE ?? array()), ultracache_advanced_cache_server_var('HTTP_COOKIE', ''));
    if (!$litespeed_cacheable) {
        header('X-LiteSpeed-Cache-Control: no-cache' . ($litespeed_esi_parent ? ',esi=on' : ''), true);
        if ($litespeed_esi_parent) {
            header('X-UltraCache-LiteSpeed-ESI: 1', true);
        }
        return;
    }

    $tags = array();
    $site_tag = isset($config['litespeed_site_tag']) ? (string) $config['litespeed_site_tag'] : '';
    if (1 === preg_match('/\Auc_s_[a-f0-9]{20}\z/', $site_tag)) {
        $tags[] = $site_tag;
    }

    $url_tag = ultracache_advanced_cache_get_litespeed_url_tag($url, (string) ($config['home_url'] ?? ''));
    if ('' !== $url_tag) {
        $tags[] = $url_tag;
    }
    foreach ($litespeed_semantic_tags as $semantic_tag) {
        $semantic_tag = is_scalar($semantic_tag) ? trim((string) $semantic_tag) : '';
        if ('' !== $semantic_tag && 1 === preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $semantic_tag)) {
            $tags[] = $semantic_tag;
        }
    }

    header('X-LiteSpeed-Cache-Control: public,max-age=' . (string) $litespeed_seconds . ($litespeed_esi_parent ? ',esi=on' : ''), true);
    if ($litespeed_esi_parent) {
        header('X-UltraCache-LiteSpeed-ESI: 1', true);
    }
    if (!empty($tags)) {
        header('X-LiteSpeed-Tag: ' . implode(',', array_values(array_unique($tags))), true);
    }

    if ($litespeed_woocommerce_shared_parent) {
        header('X-LiteSpeed-Vary: value=uc_woo_esi', true);
    }
}

$ultracache_delivery_snapshot_captured = false;
try {
$litespeed_semantic_tags = (!empty($runtime_config['litespeed_enabled']) || $is_litespeed_esi_parent)
    ? ultracache_advanced_cache_get_litespeed_semantic_tags($cache_file, $ultracache_cache_base_dir, $publication)
    : array();

$fresh_ttl = max(60, (int) ($runtime_config['cache_fresh_ttl_minutes'] ?? 1440) * 60);
$max_stale = max($fresh_ttl, (int) ($runtime_config['cache_max_stale_minutes'] ?? 2880) * 60);
// Freshness belongs to the captured atomic HTML publication.
$freshness_mtime = $publication_snapshot['mtime'];
$age = $freshness_mtime ? max(0, time() - (int) $freshness_mtime) : 0;
// An expired Apache alias returns through the ordinary WordPress cache
// reader, which renews expired HTML or republishes its current static alias.
if (!empty($_SERVER['REDIRECT_UC_STATIC_REBUILD'])) {
    return;
}
$serve_until = !empty($runtime_config['stale_while_revalidate_enabled']) ? $max_stale : $fresh_ttl;
if ($age > $serve_until) {
    return;
}

// Native WordPress can resolve DB-backed salts only after bootstrap. Let its
// normal stale-response path send the response and authenticate the background
// refresh, rather than claiming it was queued with an unavailable early key.
if (!empty($runtime_config['stale_while_revalidate_enabled']) && $age > $fresh_ttl
    && '' === $ultracache_runtime_control_secret) {
    return;
}

// Keep the selected payload stable through validator calculation and output.
// No reader lock, body-size limit or metadata sidecar is required for this snapshot.
$cached_html = 'identity' === $encoding_bucket
    ? ultracache_page_cache_read_snapshot($publication_snapshot)
    : ultracache_advanced_cache_safe_file_get_contents($serve_file);
if ((!is_string($cached_html) || '' === $cached_html) && 'identity' !== $encoding_bucket) {
    $cached_html = ultracache_page_cache_read_snapshot($publication_snapshot);
    $serve_file = $cache_file; $encoding_bucket = 'identity'; $content_encoding = '';
}
if (!is_string($cached_html) || '' === $cached_html) {
    return;
}

if (is_array($ultracache_delivery_entry)) {
    $delivery_manifest = ultracache_varnish_delivery_bind_snapshot($ultracache_delivery_entry, $publication_snapshot,
        $normalized, 'html', $ultracache_public_cookies ?? array(), $runtime_config['cookie_policy_digest']);
    if (false === $delivery_manifest) {
        if (!headers_sent()) {
            foreach (ultracache_varnish_delivery_publication_conflict_headers($_SERVER,
                defined('ULTRACACHE_VARNISH_PASSWORD') ? ULTRACACHE_VARNISH_PASSWORD : '',
                'publication-binding-mismatch', headers_list()) as $name => $value) { header($name . ': ' . $value); }
        }
        ultracache_varnish_delivery_refuse(409, 'publication-binding-mismatch');
    }
    $GLOBALS['ultracache_varnish_delivery_snapshot'] = array('snapshot' => $publication_snapshot, 'manifest' => $delivery_manifest,
        'file' => $cache_file,
        'remainingFresh' => max(0, (int) floor($freshness_mtime + $fresh_ttl - $publication_snapshot['captured_at'])),
        'remainingAllowed' => max(0, (int) floor($freshness_mtime + $serve_until - $publication_snapshot['captured_at'])));
    $ultracache_delivery_snapshot_captured = true;
    if ('parent-snapshot' === $ultracache_delivery_entry['phase']) {
        $remaining_fresh = max(0, (int) floor($freshness_mtime + $fresh_ttl - microtime(true)));
        $remaining_stale = max(0, (int) floor($freshness_mtime + $serve_until - microtime(true)) - $remaining_fresh);
        header('Content-Type: text/html; charset=UTF-8');
        ultracache_page_cache_send_variant_headers( $runtime_config['cookie_policy_rules'],
            $runtime_config['cookie_policy_digest'], !empty($publication['cookie_vary_owned']));
        ultracache_advanced_cache_send_shared_html_headers($runtime_config, true, $normalized, true,
            $esi_metadata, $litespeed_semantic_tags, $litespeed_esi_metadata, false, true);
        header('Cache-Control: public, max-age=0, s-maxage=' . $remaining_fresh . ', stale-while-revalidate=' . $remaining_stale, true);
        ultracache_page_cache_send_response_headers($publication['response_headers'] ?? null);
        header('X-UltraCache-Surrogate-TTL: ' . $remaining_fresh);
        header('X-UltraCache-Stale-While-Revalidate: ' . $remaining_stale);
        header('X-UltraCache-Delivery-Recovery: public-snapshot-v1');
        header('X-UltraCache-Delivery-Request: ' . $ultracache_delivery_entry['requestId']);
        header('X-UltraCache-Delivery-Original-URL: ' . $ultracache_delivery_entry['originalUrl']);
        echo $publication_snapshot['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Bound public publication.
        exit;
    }
    if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
    return; // WordPress and real providers now run against the unchanged original route.
}

// A Shared native session can be empty or contain a real cart/one-shot notice.
// This is not a cookie-policy bypass: let Woo validate/load its own state, then
// WordPress can still serve the same public HIT when that actual state permits.
// The native continuation already performs that bootstrap before delivery; keep
// its provider-free public snapshot path intact. Native LiteSpeed keeps its own
// existing ESI/identity path.
$ultracache_has_owned_prepare_path = !empty($runtime_config['varnish_enabled'])
    && '1' === ultracache_advanced_cache_server_var('HTTP_X_ULTRACACHE_ESI_CANDIDATE', '')
    && preg_match('~\bESI/1\.0\b~i', ultracache_advanced_cache_server_var('HTTP_SURROGATE_CAPABILITY', ''))
    && !empty($esi_metadata['deliveryPrepare']) && !empty($esi_metadata['privateCount']);
if (!empty($runtime_config['woocommerce_contract_active']) && $ultracache_has_native_woocommerce_session
    && empty($runtime_config['litespeed_enabled']) && !$ultracache_has_owned_prepare_path) {
    $GLOBALS['ultracache_woocommerce_application_bootstrap'] = true;
    return;
}

$ultracache_native_session_hit = null;
$ultracache_prepare_session_hit = static function () use ($ultracache_session_approval, $runtime_config, &$ultracache_native_session_hit) {
    if ($ultracache_session_approval === null) { return true; }
    $module = __ULTRACACHE_PHP_SESSION_HIT_FILE__;
    if (!is_readable($module)) { $GLOBALS['ultracache_php_session_hit_refusal'] = 'native-module-unavailable'; return false; }
    require_once $module;
    $ultracache_native_session_hit = Ultra_Cache_PHP_Session_Public_Hit::prepare($ultracache_session_approval,
        $runtime_config['php_session_settings_identity'], (array)($_COOKIE ?? array()), ultracache_advanced_cache_server_var('HTTP_COOKIE',''));
    if (!in_array($ultracache_native_session_hit['reason'],array('approved-current-empty-session','approved-new-native-session'),true)) {
        $GLOBALS['ultracache_php_session_hit_refusal'] = $ultracache_native_session_hit['reason']; return false;
    }
    return true;
};
$ultracache_send_session_hit_headers = static function () use (&$ultracache_native_session_hit) {
    if ($ultracache_native_session_hit === null) { return; }
    // Proxy objects have no same-request native state authority. They must pass
    // this response; UltraCache's local HTML HIT still avoids WordPress entirely.
    header('Cache-Control: private, no-store'); header('Surrogate-Control: no-store');
    header('X-LiteSpeed-Cache-Control: no-cache'); header('X-Accel-Expires: 0');
    header('X-UltraCache-Cacheable: 0'); header('X-UltraCache-Page-Cacheable: 0');
    header('X-UltraCache-Surrogate-TTL: 0'); header('X-UltraCache-Stale-While-Revalidate: 0');
    header('X-UltraCache-Shared-Cache-State: native-session-current-state-required');
    header('X-UltraCache-PHP-Session: '.$ultracache_native_session_hit['reason']);
};
$ultracache_send_delivery_parent_source = static function () use ($runtime_config, $esi_metadata, &$ultracache_native_session_hit) {
    // Ephemeral origin provenance: this branch served an existing public
    // publication without bootstrapping WordPress or running its providers.
    // Never write this proof into publication response-header metadata.
    if (empty($runtime_config['varnish_enabled']) || $ultracache_native_session_hit !== null
        || (empty($esi_metadata['privateCount']) && empty($esi_metadata['cookieDelivery'])) || empty($esi_metadata['deliveryPrepare'])) { return; }
    foreach (headers_list() as $field) {
        if (preg_match('/\ASet-Cookie\s*:/i', $field)) { return; }
    }
    header('X-UltraCache-Delivery-Parent-Source: public-snapshot-v1');
};

if (!empty($runtime_config['stale_while_revalidate_enabled']) && $age > $fresh_ttl && $age <= $max_stale) {
    // Confirm that the signed request was sent before claiming it was queued.
    // On a transport failure, normal WordPress still serves this stale object
    // and its dispatcher records the actual cause through Error History.
    if (!$ultracache_queue_revalidate($normalized, $ultracache_runtime_control_secret, (string) ($runtime_config['configured_site_base'] ?? ''), $ultracache_public_cookies ?? array())) {
        return;
    }
    if (!$ultracache_prepare_session_hit()) { return; }
    $validator_metadata = (empty($esi_metadata) && !$is_litespeed_esi_parent)
        ? ultracache_advanced_cache_get_validator_metadata($serve_file, $encoding_bucket, $cached_html, $publication_snapshot)
        : array();
    header('Content-Type: text/html; charset=UTF-8');
    ultracache_page_cache_send_variant_headers( $runtime_config['cookie_policy_rules'],
        $runtime_config['cookie_policy_digest'], !empty($publication_snapshot['metadata']['cookie_vary_owned']));
    ultracache_advanced_cache_send_shared_html_headers($runtime_config, false, $normalized, null, $esi_metadata, $litespeed_semantic_tags, $litespeed_esi_metadata, $ultracache_litespeed_woocommerce_shared_parent, $ultracache_varnish_woocommerce_shared_parent);
    ultracache_advanced_cache_send_validator_headers($validator_metadata);
    ultracache_page_cache_send_response_headers($publication_snapshot['metadata']['response_headers'] ?? null);
    $ultracache_send_session_hit_headers();
    $ultracache_send_delivery_parent_source();
    if (!empty($esi_metadata) && ultracache_advanced_cache_debug_headers_enabled()) {
        header('X-UltraCache-ESI-Validators: disabled');
    }
    if ($is_litespeed_esi_parent && ultracache_advanced_cache_debug_headers_enabled()) {
        header('X-UltraCache-LiteSpeed-ESI-Validators: disabled');
    }
    if (!empty($runtime_config['shared_cache_delivery_enabled']) || !empty($runtime_config['varnish_enabled']) || ultracache_advanced_cache_debug_headers_enabled()) {
    }
    if ('' !== $content_encoding) {
        header('Content-Encoding: ' . $content_encoding);
        header('X-UltraCache-Encoding: ' . $encoding_bucket);
    }
    header('X-Ultra-Cache: STALE');
    if (ultracache_advanced_cache_debug_headers_enabled()) {
        header('X-Ultra-Cache-Source: advanced-cache');
    }
    header('X-Ultra-Cache-Age: ' . (string) $age);
    header('X-Ultra-Cache-Revalidate: queued');
    if ('HEAD' !== $method) {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact validated full-page cache snapshot.
        echo $cached_html;
    }

    exit;
}

$is_esi_parent = !empty($esi_metadata);
if (!$ultracache_prepare_session_hit()) { return; }
$is_dynamic_esi_parent = $is_esi_parent || $is_litespeed_esi_parent;
$validator_metadata = $is_dynamic_esi_parent
    ? array()
    : ultracache_advanced_cache_get_validator_metadata($serve_file, $encoding_bucket, $cached_html, $publication_snapshot);
$not_modified = !$is_dynamic_esi_parent
    && !headers_sent()
    && !empty($validator_metadata)
    && ultracache_advanced_cache_request_is_not_modified($validator_metadata, $method);

if (!$not_modified) {
    header('Content-Type: text/html; charset=UTF-8');
}
ultracache_page_cache_send_variant_headers( $runtime_config['cookie_policy_rules'],
    $runtime_config['cookie_policy_digest'], !empty($publication_snapshot['metadata']['cookie_vary_owned']));
// The selected body and metadata come from this validated public publication.
// Earlier Woo/application admission remains separate from ESI parent approval.
ultracache_advanced_cache_send_shared_html_headers($runtime_config, true, $normalized, !$not_modified, $esi_metadata, $litespeed_semantic_tags, $litespeed_esi_metadata, $ultracache_litespeed_woocommerce_shared_parent, true);
ultracache_advanced_cache_send_validator_headers($validator_metadata);
ultracache_page_cache_send_response_headers($publication_snapshot['metadata']['response_headers'] ?? null, $not_modified);
ultracache_page_cache_send_processing_header($publication_snapshot['metadata']);
$ultracache_send_session_hit_headers();
$ultracache_send_delivery_parent_source();
if ($is_esi_parent && ultracache_advanced_cache_debug_headers_enabled()) {
    header('X-UltraCache-ESI-Validators: disabled');
}
if ($is_litespeed_esi_parent && ultracache_advanced_cache_debug_headers_enabled()) {
    header('X-UltraCache-LiteSpeed-ESI-Validators: disabled');
}
if (!empty($runtime_config['shared_cache_delivery_enabled']) || !empty($runtime_config['varnish_enabled']) || ultracache_advanced_cache_debug_headers_enabled()) {
}
if (!$not_modified && '' !== $content_encoding) {
    header('Content-Encoding: ' . $content_encoding);
    header('X-UltraCache-Encoding: ' . $encoding_bucket);
} elseif (ultracache_advanced_cache_debug_headers_enabled()) {
    header('X-UltraCache-Encoding: ' . $encoding_bucket);
}
header('X-Ultra-Cache: HIT');
if (ultracache_advanced_cache_debug_headers_enabled()) {
    header('X-Ultra-Cache-Source: advanced-cache');
}
header('X-Ultra-Cache-Age: ' . (string) $age);
if ($not_modified) {
    ultracache_advanced_cache_send_not_modified_status();
    exit;
}
if ('HEAD' !== $method) {
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact validated full-page cache snapshot.
    echo $cached_html;
}
exit;

} finally {
    if (is_array($ultracache_delivery_entry) && !$ultracache_delivery_snapshot_captured) {
        ultracache_varnish_delivery_refuse(409, 'public-publication-unavailable');
    }
}
