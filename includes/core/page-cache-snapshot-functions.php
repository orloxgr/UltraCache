<?php
/** Portable page-cache snapshots; also embedded verbatim in advanced-cache.php. */
/** Match the engine's existing HTML-vs-explicit-JSON/XML request boundary. */
if (!function_exists('ultracache_page_cache_accepts_html')) {
    function ultracache_page_cache_accepts_html($accept) {
        $accept = strtolower((string) $accept);
        return '' === $accept || false !== strpos($accept, 'text/html')
            || 1 !== preg_match('~(?:application/json|application/xml|text/xml)~', $accept);
    }
}

/** Preserve genuine application variation on native aliases, without visitor values. */
if (!function_exists('ultracache_page_cache_publication_vary_tokens')) {
    function ultracache_page_cache_publication_vary_tokens(array $headers) {
        $tokens = array();
        foreach ($headers as $encoded) {
            $line = is_string($encoded) ? base64_decode($encoded, true) : false;
            if (!is_string($line) || 0 !== stripos($line, 'Vary:')) { continue; }
            foreach (explode(',', substr($line, 5)) as $value) {
                $value = trim($value);
                if (preg_match("/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $value)) { $tokens[strtolower($value)] = $value; }
            }
        }
        return array_values($tokens);
    }
}

if (!function_exists('ultracache_varnish_public_selection_scope')) {
    /** Same configured frontend scope, without loading registration lifecycle hooks. */
    function ultracache_varnish_public_selection_scope() {
        return (string) (wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_PATH) ?: '/');
    }
}
if (!function_exists('ultracache_varnish_public_scope_is_valid')) {
    function ultracache_varnish_public_scope_is_valid($scope) {
        return is_string($scope) && '' !== $scope && '/' === $scope[0] && str_ends_with($scope, '/')
            && !str_contains($scope, '//') && !preg_match('~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $scope);
    }
    function ultracache_varnish_public_scope_matches_uri($scope, $uri) {
        $path = explode('?', $uri, 2)[0];
        return ultracache_varnish_public_scope_is_valid($scope)
            && (str_starts_with($path, $scope) || ('/' !== $scope && rtrim($scope, '/') === $path));
    }
}
if (!function_exists('ultracache_varnish_public_projection_decode')) {
    /** JSON semantics, with duplicate members (including escaped spellings) refused. */
    function ultracache_varnish_public_projection_decode($wire) {
        if (!is_string($wire)) { return false; }
        try { $value = json_decode($wire, false, 512, JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { return false; }
        $pos = 0; $duplicate = false;
        $space = static function () use (&$pos, $wire) {
            while (isset($wire[$pos]) && str_contains(" \r\n\t", $wire[$pos])) { ++$pos; }
        };
        $string = static function () use (&$pos, $wire) {
            $start = $pos++;
            while (isset($wire[$pos])) {
                if ('\\' === $wire[$pos]) { $pos += 2; continue; }
                if ('"' === $wire[$pos++]) { break; }
            }
            return json_decode(substr($wire, $start, $pos - $start));
        };
        $walk = null;
        $walk = static function () use (&$walk, &$pos, &$duplicate, $wire, $space, $string) {
            $space(); $token = $wire[$pos] ?? '';
            if ('{' === $token) {
                ++$pos; $seen = array(); $space();
                if ('}' === ($wire[$pos] ?? '')) { ++$pos; return; }
                do {
                    $space(); $key = $string(); $id = base64_encode($key);
                    if (isset($seen[$id])) { $duplicate = true; } $seen[$id] = true;
                    $space(); ++$pos; $walk(); $space();
                    $separator = $wire[$pos++] ?? '';
                } while (',' === $separator);
            } elseif ('[' === $token) {
                ++$pos; $space();
                if (']' === ($wire[$pos] ?? '')) { ++$pos; return; }
                do { $walk(); $space(); $separator = $wire[$pos++] ?? ''; } while (',' === $separator);
            } elseif ('"' === $token) { $string(); }
            else { while (isset($wire[$pos]) && !str_contains(",]} \r\n\t", $wire[$pos])) { ++$pos; } }
        };
        $walk();
        if ($duplicate || !($value instanceof stdClass)) { return false; }
        $fields = get_object_vars($value); $keys = array_keys($fields); sort($keys);
        if ($keys !== array('bucket', 'cookieValues', 'language', 'locale', 'version')
            || 1 !== $value->version || !is_string($value->bucket) || !is_string($value->locale)
            || !is_string($value->language) || !is_array($value->cookieValues)) { return false; }
        $rows = array(); $previous = null;
        foreach ($value->cookieValues as $row) {
            if (!($row instanceof stdClass)) { return false; }
            $keys = array_keys(get_object_vars($row)); sort($keys);
            if ($keys !== array('name', 'valueBase64') || !is_string($row->name)
                || $row->name !== trim($row->name) || !preg_match('/\A[^\x00-\x1f\x7f;="{}]+\z/uD', $row->name)
                || preg_match('/\A[\p{Z}\x{0085}]|[\p{Z}\x{0085}]\z/uD', $row->name)
                || (null !== $previous && strcmp($previous, $row->name) >= 0)) { return false; }
            if (null !== $row->valueBase64 && (!is_string($row->valueBase64)
                || false === ($decoded = base64_decode($row->valueBase64, true))
                || base64_encode($decoded) !== $row->valueBase64)) { return false; }
            $rows[] = array('name' => $row->name, 'valueBase64' => $row->valueBase64); $previous = $row->name;
        }
        return array('version' => 1, 'bucket' => $value->bucket, 'locale' => $value->locale,
            'language' => $value->language, 'cookieValues' => $rows);
    }
}
/** Compact backend flags are an encoding only: all entry authentication and
 * URI/policy/scope checks still run. Mixed and ambiguous forms are rejected. */
if (!function_exists('ultracache_varnish_backend_feature_keys')) {
    function ultracache_varnish_backend_feature_keys() {
        return array(
            'HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_VERSION',
            'HTTP_X_ULTRACACHE_VCL_GUEST_PUBLICATION_VERSION',
            'HTTP_X_ULTRACACHE_VCL_GUEST_INPUTS_VERSION',
            'HTTP_X_ULTRACACHE_VCL_DELIVERY_OUTCOME_VERSION',
            'HTTP_X_ULTRACACHE_VCL_COOKIE_DELIVERY_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_REUSE_CANDIDATE_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_RECOVERY_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_REQUEST_SNAPSHOT_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_CACHE_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_DOCUMENT_VERSION',
            'HTTP_X_ULTRACACHE_FRAGMENT_DELIVERY_VERSION',
            'HTTP_X_ULTRACACHE_COOKIE_DELIVERY',
            'HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_PROJECTION_VERSION',
            'HTTP_X_ULTRACACHE_VCL_PUBLICATION_RESELECT_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SELECTION_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_GUEST_PUBLICATION_VERSION',
            'HTTP_X_ULTRACACHE_VCL_GUEST_PUBLIC_ESI_VERSION',
            'HTTP_X_ULTRACACHE_VCL_FRAGMENT_PUBLIC_SEED_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PERSONAL_VERSION',
        );
    }
    function ultracache_varnish_backend_features_expand(array $server) {
        $wire_key = 'HTTP_X_ULTRACACHE_BACKEND_FEATURES';
        if (!array_key_exists($wire_key, $server)) { return $server; }
        $wire = $server[$wire_key]; $keys = ultracache_varnish_backend_feature_keys();
        if (!is_string($wire) || !preg_match('/\A1\.([0-9a-f]{8})\z/D', $wire, $match)) { return false; }
        $bits = (int) hexdec($match[1]);
        if (0 !== ($bits & ~((1 << count($keys)) - 1))) { return false; }
        foreach ($keys as $key) { if (array_key_exists($key, $server)) { return false; } }
        foreach ($keys as $index => $key) { if ($bits & (1 << $index)) { $server[$key] = '1'; } }
        unset($server[$wire_key]);
        return $server;
    }
}

if (!function_exists('ultracache_varnish_public_selection_entry')) {
    // Paired with this reader: an old embedded drop-in cannot advertise support.
    function ultracache_varnish_backend_features_supported() { return true; }
    function ultracache_varnish_inline_selection_supported() { return true; }
    function ultracache_varnish_guest_public_esi_supported() { return true; }
    function ultracache_varnish_fragment_public_seed_supported() { return true; }
    function ultracache_varnish_personal_selection_supported() { return true; }
    /** New original-route entry has no old parent manifest; existing prepare stays strict. */
    function ultracache_varnish_public_selection_entry(array $server, $credential, $wordpress_policy = null, $scope = null) {
        $server = ultracache_varnish_backend_features_expand($server);
        if (false === $server) { return false; }
        if ('public-select' !== ($server['HTTP_X_ULTRACACHE_DELIVERY_PHASE'] ?? null)) { return null; }
        $names = array('VERSION', 'PUBLIC_SELECTION_VERSION', 'REQUEST', 'ORIGINAL_URL', 'AUTHORIZATION',
            'POLICY', 'WORDPRESS_POLICY', 'PUBLIC_SELECTION_ACTIONS', 'PUBLIC_SELECTION_SCOPE');
        $fields = array();
        foreach ($names as $name) {
            $key = 'HTTP_X_ULTRACACHE_DELIVERY_' . $name;
            if (!isset($server[$key]) || !is_string($server[$key])) { return false; }
            $fields[$name] = $server[$key];
        }
        $uri = $server['REQUEST_URI'] ?? null;
        if (!is_string($credential) || '' === $credential || !hash_equals($credential, $fields['AUTHORIZATION'])
            || 'GET' !== ($server['REQUEST_METHOD'] ?? null) || '1' !== $fields['VERSION'] || '1' !== $fields['PUBLIC_SELECTION_VERSION']
            || !preg_match('/\A[1-9][0-9]*\z/D', $fields['REQUEST'])
            || !is_string($uri) || '' === $uri || '/' !== $uri[0] || str_starts_with($uri, '//') || preg_match('/[\x00-\x20\x7f#]/', $uri)
            || !hash_equals($uri, $fields['ORIGINAL_URL']) || isset($server['HTTP_X_ULTRACACHE_DELIVERY_MANIFEST'])
            || !ultracache_varnish_public_scope_matches_uri($fields['PUBLIC_SELECTION_SCOPE'], $uri)
            || (null !== $scope && (!is_string($scope) || !hash_equals($scope, $fields['PUBLIC_SELECTION_SCOPE'])))
            || !preg_match('/\A[a-f0-9]{64}\z/D', $fields['POLICY']) || !preg_match('/\A[a-f0-9]{64}\z/D', $fields['WORDPRESS_POLICY'])
            || (null !== $wordpress_policy && (!is_string($wordpress_policy) || !hash_equals($wordpress_policy, $fields['WORDPRESS_POLICY'])))) { return false; }
        $actions = json_decode($fields['PUBLIC_SELECTION_ACTIONS']);
        if (JSON_ERROR_NONE !== json_last_error() || !($actions instanceof stdClass)) { return false; }
        foreach (get_object_vars($actions) as $name => $action) {
            $name = (string) $name;
            if ($name !== trim($name) || !preg_match('/\A[^\x00-\x1f\x7f;="{}]+\z/uD', $name)
                || preg_match('/\A[\p{Z}\x{0085}]|[\p{Z}\x{0085}]\z/uD', $name)
                || !in_array($action, array('shared', 'variant', 'private'), true)) { return false; }
        }
        // This flat map has string action values; duplicate property names are ambiguous wire data.
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"\s*:/s', $fields['PUBLIC_SELECTION_ACTIONS'], $keys);
        if (count($keys[0]) !== count(get_object_vars($actions))) { return false; }
        $entry = array('phase' => 'public-select', 'requestId' => $fields['REQUEST'], 'originalUrl' => $uri,
            'policyDigest' => $fields['POLICY'], 'wordpressPolicyDigest' => $fields['WORDPRESS_POLICY'],
            'actions' => get_object_vars($actions), 'scope' => $fields['PUBLIC_SELECTION_SCOPE']);
        $source = $server['HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_VERSION'] ?? null;
        $role = $server['HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_ROLE'] ?? null;
        $projection_version = $server['HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_PROJECTION_VERSION'] ?? null;
        $projection = $server['HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_PROJECTION'] ?? null;
        $fallback = $server['HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SOURCE_FALLBACK'] ?? null;
        if (null !== $source || null !== $role) {
            if ('1' !== $source || !in_array($role, array('parent-v1', 'resolver-v1'), true) || null !== $fallback) { return false; }
            $entry['publicSource'] = 'parent-v1' === $role;
            $entry['sourceRole'] = $role;
            if ('resolver-v1' === $role && ('1' !== $projection_version || null !== $projection)) { return false; }
        }
        if (null !== $projection_version || null !== $projection) {
            if ('1' !== $projection_version) { return false; }
            $entry['projectionVersion'] = 1;
            if (null !== $projection) {
                if (!is_string($projection) || false === ($json = base64_decode($projection, true))
                    || base64_encode($json) !== $projection || false === ($tuple = ultracache_varnish_public_projection_decode($json))) { return false; }
                $entry['expectedProjection'] = $tuple;
            } elseif ('resolver-v1' !== $role && null === $fallback) { return false; }
        }
        if ('parent-v1' === $role && 1 === ($entry['projectionVersion'] ?? null) && !isset($entry['expectedProjection'])) { return false; }
        if (null !== $fallback) {
            if (!in_array($fallback, array('unstable-public-projection', 'public-source-unavailable'), true)
                || null !== $source || null !== $role || null !== $projection) { return false; }
            $entry['privateFallback'] = true;
        }
        $inline = $server['HTTP_X_ULTRACACHE_DELIVERY_INLINE_SELECTION_VERSION'] ?? null;
        if (null !== $inline) {
            // This additive operation belongs only to the authenticated first
            // resolver. An actual visitor Cookie or authorization keeps its
            // existing source/personal owners; it is never erased to enter here.
            if ('1' !== $inline || 'resolver-v1' !== $role || '1' !== $projection_version
                || null !== $projection || null !== $fallback || isset($server['HTTP_COOKIE'])
                || '' !== (string) ($server['HTTP_AUTHORIZATION'] ?? '')
                || isset($server['PHP_AUTH_USER']) || isset($server['PHP_AUTH_PW'])) { return false; }
            $entry['inlineSelection'] = true;
        }
        $personal = $server['HTTP_X_ULTRACACHE_DELIVERY_PERSONAL_VERSION'] ?? null;
        if (null !== $personal) {
            // This negotiated operation retains the actual visitor Cookie. It
            // cannot be used by a source, resolver or inline guest operation.
            if ('1' !== $personal || null !== $role || null !== $source || null !== $inline
                || '1' !== $projection_version || !isset($entry['expectedProjection']) || null !== $fallback
                || '' !== (string) ($server['HTTP_AUTHORIZATION'] ?? '')
                || isset($server['PHP_AUTH_USER']) || isset($server['PHP_AUTH_PW'])) { return false; }
            $entry['personalSelection'] = true;
        }
        return $entry;
    }
}

if (!function_exists('ultracache_varnish_metadata_failure_reason')) {
    /** Protocol diagnostics never include SQL, arguments, paths or personal values. */
    function ultracache_varnish_metadata_failure_reason($message) {
        if (!is_string($message)) { return 'metadata-runtime-unavailable'; }
        if (preg_match('/\A[a-zA-Z][a-zA-Z0-9:_-]*\z/D', $message)) { return $message; }
        if (preg_match('/\ACall to undefined function ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\(\)/', $message, $missing)) {
            return 'metadata-function-unavailable:' . str_replace('\\', '_', $missing[1]);
        }
        if (preg_match('/\ACall to undefined method ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)\(\)/', $message, $missing)) {
            return 'metadata-method-unavailable:' . str_replace('\\', '_', $missing[1]) . ':' . $missing[2];
        }
        if (preg_match('/\A(?:Class|Interface|Trait) "([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)" not found/', $message, $missing)) {
            return 'metadata-class-unavailable:' . str_replace('\\', '_', $missing[1]);
        }
        return 'metadata-runtime-unavailable';
    }
}
if (!function_exists('ultracache_varnish_reuse_finalization_entry')) {
    /** Existing internal delivery phase; authenticate before any plugin/provider bootstrap. */
    function ultracache_varnish_reuse_finalization_entry(array $server, $credential) {
        if ('reuse-finalize' !== ($server['HTTP_X_ULTRACACHE_DELIVERY_PHASE'] ?? null)) { return null; }
        $fields = array('VERSION', 'REQUEST', 'ORIGINAL_URL', 'AUTHORIZATION', 'PUBLIC_SELECTION_SCOPE',
            'REUSE_VERSION', 'REUSE_RECIPE', 'REUSE_CONTEXT');
        $values = array();
        foreach ($fields as $field) {
            $value = $server['HTTP_X_ULTRACACHE_DELIVERY_' . $field] ?? null;
            if (!is_string($value) || '' === $value) { return false; }
            $values[$field] = $value;
        }
        $uri = $server['REQUEST_URI'] ?? null;
        $request = $server['HTTP_X_ULTRACACHE_PRIVATE_REQUEST_ID'] ?? null;
        $challenge = $server['HTTP_X_ULTRACACHE_PRIVATE_CHALLENGE'] ?? null;
        if (!is_string($credential) || '' === $credential || !hash_equals($credential, $values['AUTHORIZATION'])
            || '1' !== $values['VERSION'] || '1' !== $values['REUSE_VERSION'] || 'GET' !== ($server['REQUEST_METHOD'] ?? null)
            || 'GET' !== ($server['REQUEST_METHOD'] ?? null) || '1' !== $values['VERSION'] || '1' !== $values['REUSE_VERSION']
            || !preg_match('/\A[1-9][0-9]*\z/D', $values['REQUEST'])
            || !is_string($uri) || '' === $uri || '/' !== $uri[0] || str_starts_with($uri, '//')
            || preg_match('/[\x00-\x20\x7f#]/', $uri) || !hash_equals($uri, $values['ORIGINAL_URL'])
            || !ultracache_varnish_public_scope_matches_uri($values['PUBLIC_SELECTION_SCOPE'], $uri)
            || !is_string($request) || !preg_match('/\A[a-f0-9]{64}\z/D', $request)
            || !is_string($challenge) || !preg_match('/\A[a-f0-9]{64}\z/D', $challenge)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $values['REUSE_RECIPE'])
            || isset($server['HTTP_X_ULTRACACHE_MUTATION_CONTEXT']) || (isset($server['HTTP_COOKIE']) && '' !== $server['HTTP_COOKIE'])
            || isset($server['HTTP_X_ULTRACACHE_DELIVERY_MANIFEST'])) { return false; }
        return array('phase' => 'reuse-finalize', 'requestId' => $values['REQUEST'], 'originalUrl' => $uri,
            'scope' => $values['PUBLIC_SELECTION_SCOPE'], 'recipeDigest' => $values['REUSE_RECIPE'],
            'executionRequestId' => $request, 'executionChallenge' => $challenge, 'contextHeader' => $values['REUSE_CONTEXT']);
    }
}

if (!function_exists('ultracache_varnish_delivery_entry')) {
    /** Backend-only preparation keeps PHP's original URI/query inputs intact. */
    function ultracache_varnish_delivery_entry(array $server, $credential) {
        $server = ultracache_varnish_backend_features_expand($server);
        if (false === $server) { return false; }
        $fields = array('HTTP_X_ULTRACACHE_DELIVERY_VERSION', 'HTTP_X_ULTRACACHE_DELIVERY_PHASE',
            'HTTP_X_ULTRACACHE_DELIVERY_REQUEST', 'HTTP_X_ULTRACACHE_DELIVERY_ORIGINAL_URL',
            'HTTP_X_ULTRACACHE_DELIVERY_MANIFEST', 'HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION');
        $present = false;
        foreach (array_slice($fields, 1) as $field) { if (isset($server[$field])) { $present = true; } }
        if (!$present) { return null; }
        foreach ($fields as $field) { if (!isset($server[$field]) || !is_string($server[$field])) { return false; } }
        $credential = trim((string) $credential);
        $uri = (string) ($server['REQUEST_URI'] ?? '');
        if ('' === $credential || !hash_equals($credential, $server['HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'])
            || 'GET' !== ($server['REQUEST_METHOD'] ?? '')
            || '1' !== $server['HTTP_X_ULTRACACHE_DELIVERY_VERSION']
            || !in_array($server['HTTP_X_ULTRACACHE_DELIVERY_PHASE'], array('prepare', 'parent-snapshot'), true)
            || !preg_match('/\A[1-9][0-9]*\z/D', $server['HTTP_X_ULTRACACHE_DELIVERY_REQUEST'])
            || '' === $uri || '/' !== $uri[0] || str_starts_with($uri, '//') || preg_match('/[\x00-\x20\x7f#]/', $uri)
            || !hash_equals($uri, $server['HTTP_X_ULTRACACHE_DELIVERY_ORIGINAL_URL'])
            || !preg_match('/\A[A-Za-z0-9_-]+\.[a-f0-9]{64}\z/D', $server['HTTP_X_ULTRACACHE_DELIVERY_MANIFEST'])) {
            return false;
        }
        return array('requestId' => $server['HTTP_X_ULTRACACHE_DELIVERY_REQUEST'], 'originalUrl' => $uri,
            'manifest' => $server['HTTP_X_ULTRACACHE_DELIVERY_MANIFEST'], 'phase' => $server['HTTP_X_ULTRACACHE_DELIVERY_PHASE']);
    }
}

if (!function_exists('ultracache_varnish_delivery_publication_conflict_headers')) {
    /** Only the early drop-in's two publication exits may negotiate reselection.
     * The caller has not bootstrapped WordPress or run private providers.
     */
    function ultracache_varnish_delivery_publication_conflict_headers(array $server, $credential, $reason, array $response_headers = array()) {
        $server = ultracache_varnish_backend_features_expand($server);
        if (false === $server) { return array(); }
        if (headers_sent() || '1' !== ($server['HTTP_X_ULTRACACHE_VCL_PUBLICATION_RESELECT_VERSION'] ?? null)
            || !in_array($reason, array('publication-binding-mismatch', 'public-publication-unavailable'), true)) { return array(); }
        $entry = ultracache_varnish_delivery_entry($server, $credential);
        if (!is_array($entry) || 'prepare' !== $entry['phase']) { return array(); }
        foreach ($response_headers as $line) {
            if (is_string($line) && preg_match('/\A(?:Set-Cookie(?:2)?|Content-Encoding)\s*:/i', $line)) { return array(); }
        }
        foreach (ob_get_status(true) as $buffer) { if (!empty($buffer['buffer_used'])) { return array(); } }
        return array('X-UltraCache-Delivery-Conflict-Version' => '1',
            'X-UltraCache-Delivery-Conflict' => $reason,
            'X-UltraCache-Delivery-Request' => $entry['requestId'],
            'X-UltraCache-Delivery-Original-URL' => $entry['originalUrl'],
            'X-UltraCache-Delivery-Manifest-SHA256' => hash('sha256', $entry['manifest']), 'Content-Length' => '0');
    }
}

if (!function_exists('ultracache_page_cache_request_cookie_names')) {
    /** Preserve wire names such as `cart.state` which PHP maps to `cart_state`. */
    function ultracache_page_cache_request_cookie_names(array $cookies, $cookie_header) {
        $names = array_fill_keys(array_keys($cookies), true);
        foreach (explode(';', (string) $cookie_header) as $pair) {
            $equals = strpos($pair, '=');
            if (false === $equals) { continue; }
            $name = trim(substr($pair, 0, $equals));
            if ('' !== $name) { $names[$name] = true; }
        }
        return array_keys($names);
    }
}

if (!function_exists('ultracache_page_cache_delivery_prepare')) {
    /** Preserve only the signed relative metadata pointer in a parent publication. */
    function ultracache_page_cache_delivery_prepare(array $metadata) {
        $pointer = $metadata['deliveryPrepare'] ?? '';
        return is_string($pointer) && (!empty($metadata['privateCount']) || true === ($metadata['cookieDelivery'] ?? false))
            && preg_match('~\A/(?!/)[^?\x00-\x20\x7f#]*\?ultracache_delivery=[A-Za-z0-9_-]+\.[a-f0-9]{64}\z~D', $pointer)
            ? $pointer : '';
    }
}

if (!function_exists('ultracache_varnish_delivery_locator')) {
    /** Decode opaque public bindings; WordPress verifies the HMAC after bootstrap. */
    function ultracache_varnish_delivery_locator($token) {
        if (!is_string($token) || !preg_match('/\A([A-Za-z0-9_-]+)\.[a-f0-9]{64}\z/D', $token, $match)) { return false; }
        $json = base64_decode(strtr($match[1], '-_', '+/'), true);
        $value = is_string($json) ? json_decode($json, true) : null;
        $keys = array('version', 'url', 'representation', 'generation', 'fragments');
        if (is_array($value) && array_key_exists('cookieDelivery', $value)) {
            if (true !== $value['cookieDelivery']) { return false; }
            $keys[] = 'cookieDelivery';
        }
        return is_array($value) && array_keys($value) === $keys
            && 2 === $value['version'] && is_string($value['url']) && is_string($value['representation'])
            && is_string($value['generation']) && is_string($value['fragments']) ? $value : false;
    }

    function ultracache_varnish_delivery_digest($value) {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES);
        return is_string($json) ? hash('sha256', $json) : '';
    }

    /** Public context is independent of PHP user identity and private cookie values. */
    function ultracache_varnish_delivery_context($policy, $bucket, array $public_values, $locale, $language) {
        return array('policy' => (string) $policy, 'bucket' => (string) $bucket,
            'cookies' => ultracache_page_cache_cookie_variant_key($public_values),
            'locale' => (string) $locale, 'language' => (string) $language);
    }

    function ultracache_varnish_delivery_matches_manifest($token, array $manifest) {
        $locator = ultracache_varnish_delivery_locator($token);
        $keys = array('version', 'url', 'context', 'generation', 'fragments');
        $cookie_delivery = true === ($manifest['cookieDelivery'] ?? false);
        if (array_key_exists('cookieDelivery', $manifest)) { $keys[] = 'cookieDelivery'; }
        if (!$locator || array_keys($manifest) !== $keys
            || (array_key_exists('cookieDelivery', $manifest) && !$cookie_delivery)
            || $cookie_delivery !== ($locator['cookieDelivery'] ?? false)
            || 2 !== $manifest['version'] || !is_string($manifest['url']) || !is_string($manifest['generation'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', $manifest['generation']) || !is_array($manifest['context'])
            || array_keys($manifest['context']) !== array('policy', 'bucket', 'cookies', 'locale', 'language')
            || !is_array($manifest['fragments']) || (!$manifest['fragments'] && !$cookie_delivery)) { return false; }
        foreach ($manifest['context'] as $value) { if (!is_string($value)) { return false; } }
        $count = 0;
        foreach ($manifest['fragments'] as $url => $occurrences) {
            if (!is_string($url) || '' === $url || '/' !== $url[0] || str_starts_with($url, '//')
                || preg_match('/[\x00-\x20\x7f#]/', $url) || !is_int($occurrences) || $occurrences < 1
                || $occurrences > PHP_INT_MAX - $count) { return false; }
            $count += $occurrences;
        }
        return hash_equals($locator['url'], $manifest['url'])
            && hash_equals($locator['generation'], $manifest['generation'])
            && hash_equals($locator['representation'], ultracache_varnish_delivery_digest($manifest['context']))
            && hash_equals($locator['fragments'], ultracache_varnish_delivery_digest($manifest['fragments']));
    }

    /** Trust only the exact token published with these captured bytes, before any provider executes. */
    function ultracache_varnish_delivery_bind_snapshot(array $entry, array $snapshot, $url, $bucket, array $public_values, $policy) {
        $metadata = $snapshot['metadata'] ?? array();
        $esi = $metadata['esi'] ?? array();
        $pointer = ultracache_page_cache_delivery_prepare($esi);
        $prefix = '?ultracache_delivery=';
        $at = strpos($pointer, $prefix);
        $token = false === $at ? '' : substr($pointer, $at + strlen($prefix));
        $manifest = $esi['deliveryManifest'] ?? null;
        if (!is_string($snapshot['body'] ?? null) || !is_array($manifest)
            || isset($metadata['php_session_public']) || !hash_equals($token, $entry['manifest'])
            || !ultracache_varnish_delivery_matches_manifest($token, $manifest)
            || !hash_equals($manifest['url'], (string) $url)
            || !hash_equals($manifest['context']['policy'], (string) $policy)
            || !hash_equals($manifest['context']['bucket'], (string) $bucket)
            || !hash_equals($manifest['context']['cookies'], ultracache_page_cache_cookie_variant_key($public_values))
            || !hash_equals($manifest['generation'], hash('sha256', $snapshot['body']))
            || array_sum($manifest['fragments']) !== ($esi['privateCount'] ?? 0)) { return false; }
        return $manifest;
    }

    function ultracache_varnish_delivery_refuse($status, $reason) {
        if (!headers_sent()) {
            http_response_code($status);
            header('Cache-Control: private, no-store');
            header('Surrogate-Control: no-store');
            header('X-UltraCache-Delivery-Error: ' . $reason);
        }
        exit;
    }
}

if (!function_exists('ultracache_page_cache_cookie_policy_rule')) {
    /** Panel literals refer to wire names, not PHP's dot/space-to-underscore aliases. */
    function ultracache_page_cache_cookie_policy_request_names(array $cookies, $header) {
        return ultracache_page_cache_request_cookie_names('' === trim((string) $header) ? $cookies : array(), $header);
    }

    /** Ordered literal rules are compiled on save; names/values are not rewritten. */
    function ultracache_page_cache_cookie_policy_rule($name, array $rules) {
        $name = (string) $name;
        foreach ($rules as $row) {
            $match = $row['match'];
            if ($name === $match['value'] || ('prefix' === $match['kind'] && str_starts_with((string) $name, $match['value']))) { return $row; }
        }
        return null;
    }
}

if (!function_exists('ultracache_page_cache_has_cookie_variants')) {
    function ultracache_page_cache_has_cookie_variants(array $rules) {
        foreach ($rules as $row) { if ('variant' === $row['action']) { return true; } }
        return false;
    }

    function ultracache_page_cache_requires_cookie_vary(array $rules) {
        foreach ($rules as $row) { if (in_array($row['action'], array('variant', 'private'), true)) { return true; } }
        return false;
    }

    /** Only explicitly public values; base64 preserves wire bytes through Collector JSON. */
    function ultracache_page_cache_public_cookie_values(array $rules, array $cookies, $header, $resolve_issued = true) {
        $wire = array();
        if ('' !== trim((string) $header)) {
            foreach (explode(';', (string) $header) as $pair) {
                $equals = strpos($pair, '=');
                if (false === $equals) { continue; }
                $name = trim(substr($pair, 0, $equals));
                // PHP uses the first occurrence of a repeated wire name.
                if ('' !== $name && !array_key_exists($name, $wire)) { $wire[$name] = substr($pair, $equals + 1); }
            }
        } else {
            foreach ($cookies as $name => $value) { if (is_scalar($value)) { $wire[$name] = (string) $value; } }
        }
        $selected = array();
        foreach ($wire as $name => $value) {
            $rule = ultracache_page_cache_cookie_policy_rule((string) $name, $rules);
            if ('variant' === ($rule['action'] ?? '')) { $selected[$name] = base64_encode($value); }
        }
        if ($resolve_issued && function_exists('apply_filters')) { $selected = apply_filters('ultracache_public_cookie_values', $selected, $rules); }
        ksort($selected, SORT_STRING);
        return $selected;
    }

    /** Public variation is independent of tracking/consent cookies and header order. */
    function ultracache_page_cache_cookie_variant_key(array $values) {
        ksort($values, SORT_STRING);
        return hash('sha256', serialize($values));
    }

    /** Forward only selected public choices to the existing authenticated refresh. */
    function ultracache_page_cache_public_cookie_header(array $values) {
        $pairs = array();
        foreach ($values as $name => $encoded) {
            $value = is_string($encoded) ? base64_decode($encoded, true) : false;
            if (!is_string($value) || preg_match('/[\x00-\x1f\x7f;]/', (string) $name . $value)) { return false; }
            $pairs[] = (string) $name . '=' . $value;
        }
        return implode('; ', $pairs);
    }

    /** Reuse observed values as fresh public request inputs under the current policy. */
    function ultracache_page_cache_reproject_public_cookies(array $values, array $rules) {
        if (false === ultracache_page_cache_public_cookie_header($values)) { return false; }
        $selected = array();
        foreach ($values as $name => $encoded) {
            if (!is_string($name) || !is_string($encoded) || false === base64_decode($encoded, true)) { return false; }
            if ('variant' === (ultracache_page_cache_cookie_policy_rule($name, $rules)['action'] ?? 'shared')) {
                $selected[$name] = $encoded;
            }
        }
        ksort($selected, SORT_STRING);
        return false === ultracache_page_cache_public_cookie_header($selected) ? false : $selected;
    }

    function ultracache_page_cache_html_vary(array $rules) {
        return 'Accept-Encoding'
            . (ultracache_page_cache_requires_cookie_vary($rules) ? ', Cookie' : '');
    }

    function ultracache_page_cache_headers_vary_cookie($headers) {
        foreach (ultracache_page_cache_response_header_lines($headers) as $line) {
            if (0 !== stripos($line, 'Vary:')) { continue; }
            foreach (explode(',', substr($line, 5)) as $token) { if ('cookie' === strtolower(trim($token))) { return true; } }
        }
        return false;
    }

    /** Exclude only the canonical line actually emitted by this PHP request. */
    function ultracache_page_cache_source_response_headers() {
        $owned = $GLOBALS['ultracache_cookie_policy_vary_line'] ?? null; $removed = false; $source = array();
        foreach (headers_list() as $line) {
            if (!$removed && null !== $owned && $line === $owned) { $removed = true; continue; }
            $source[] = $line;
        }
        return $source;
    }

    /** Provenance comes from the captured source, never a visitor header. */
    function ultracache_page_cache_send_variant_headers(array $rules, $digest, $source_owned = false) {
        if (headers_sent()) { return; }
        $external = ultracache_page_cache_headers_vary_cookie(ultracache_page_cache_source_response_headers());
        $GLOBALS['ultracache_cookie_policy_external_vary'] = $external || !empty($GLOBALS['ultracache_cookie_policy_external_vary']);
        $owns_cookie = $source_owned && empty($GLOBALS['ultracache_cookie_policy_external_vary']);
        $line = 'Vary: ' . ultracache_page_cache_html_vary( $rules);
        if (!in_array($line, headers_list(), true)) {
            header($line, false);
            $GLOBALS['ultracache_cookie_policy_vary_line'] = $line;
        }
        header_remove('X-UltraCache-Cookie-Vary');
        if (ultracache_page_cache_requires_cookie_vary($rules) && preg_match('/\A[0-9a-f]{64}\z/', (string) $digest)) {
            header('X-UltraCache-Cookie-Settings: ' . $digest);
            if ($owns_cookie) { header('X-UltraCache-Cookie-Vary: policy-only'); }
        } else { header_remove('X-UltraCache-Cookie-Settings'); }
    }
}

if (!function_exists('ultracache_page_cache_source_cookie_names')) {
    /** Source lifecycle evidence is separate from shareable response headers. */
    function ultracache_page_cache_source_cookie_names($headers) {
        $values = array();
        foreach (ultracache_page_cache_response_header_lines($headers) as $line) {
            if (0 === stripos($line, 'Set-Cookie:')) { $values[] = trim(substr($line, 11)); }
        }
        return ultracache_extract_set_cookie_names($values);
    }
}

if (!function_exists('ultracache_page_cache_capture_response_headers')) {
    /** Normalize PHP header lines and actual WordPress HTTP header dictionaries. */
    function ultracache_page_cache_response_header_lines($headers) {
        $lines = array();
        foreach ($headers as $name => $values) {
            if (is_int($name)) {
                if (is_string($values)) { $lines[] = $values; }
                continue;
            }
            if (is_object($headers) && method_exists($headers, 'getValues')) {
                $values = $headers->getValues($name);
            }
            foreach ((array) $values as $value) {
                if (is_scalar($value)) { $lines[] = (string) $name . ': ' . (string) $value; }
            }
        }
        return $lines;
    }

    /** Save public representation fields, not this visitor's cookies or wire state. */
    function ultracache_page_cache_capture_response_headers($headers) {
        $fields = array();
        $excluded = array_fill_keys(array(
            'age', 'cache-status', 'connection', 'content-encoding',
            'content-length', 'content-range', 'date', 'etag', 'keep-alive',
            'last-modified', 'proxy-authenticate', 'proxy-authorization',
            'proxy-connection', 'server-timing', 'set-cookie', 'set-cookie2',
            'surrogate-control', 'te', 'trailer', 'transfer-encoding', 'upgrade', 'via', 'x-varnish',
        ), true);
        foreach (ultracache_page_cache_response_header_lines($headers) as $line) {
            $colon = strpos($line, ':');
            if (false === $colon) { continue; }
            $name = substr($line, 0, $colon);
            $value = trim(substr($line, $colon + 1), " \t");
            if (!preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $name)
                || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) { continue; }
            $key = strtolower($name);
            $fields[] = array($key, $name . ': ' . $value);
            if ('connection' === $key) {
                foreach (explode(',', $value) as $token) { $excluded[strtolower(trim($token))] = true; }
            }
        }
        $result = array();
        foreach ($fields as $field) {
            $name = $field[0];
            if (isset($excluded[$name])) { continue; }
            if ('x-ultracache-woo-async-parent' === $name && trim(substr($field[1], strpos($field[1], ':') + 1)) === '1') {
                $result[] = base64_encode('X-UltraCache-Woo-Async-Parent: 1'); continue;
            }
            if (isset($excluded[$name]) || 0 === strpos($name, 'x-ultra-cache')
                || 0 === strpos($name, 'x-ultracache') || 0 === strpos($name, 'x-litespeed-')
                || 0 === strpos($name, 'x-hestia-varnish') || 0 === strpos($name, 'x-webuzo-varnish')
                || 0 === strpos($name, 'x-cache') || 0 === strpos($name, 'x-scp-')
                || 0 === strpos($name, 'x-hvh-') || 0 === strpos($name, 'x-wv-')) { continue; }
            // Header values are wire bytes, not necessarily UTF-8 JSON strings.
            $result[] = base64_encode($field[1]);
        }
        return $result;
    }

    /** Replay fields from the same captured publication as its HTML, including repeats. */
    function ultracache_page_cache_send_response_headers($encoded, $not_modified = false) {
        if (!is_array($encoded) || headers_sent()) { return; }
        $lines = array();
        foreach ($encoded as $line) {
            $decoded = is_string($line) ? base64_decode($line, true) : false;
            if (is_string($decoded)) { $lines[] = $decoded; }
        }
        $replaced = array();
        $vary = array();
        foreach (ultracache_page_cache_capture_response_headers($lines) as $encoded_line) {
            $line = base64_decode($encoded_line, true);
            $colon = strpos($line, ':');
            $name = substr($line, 0, $colon);
            $key = strtolower($name);
            if ('vary' === $key) { $vary[] = substr($line, $colon + 1); continue; }
            if ($not_modified && 'content-type' === $key) { continue; }
            if (!isset($replaced[$key])) { header_remove($name); $replaced[$key] = true; }
            header($line, false);
        }
        if ($vary) {
            foreach (headers_list() as $line) {
                if (0 === stripos($line, 'Vary:')) { $vary[] = substr($line, 5); }
            }
            $tokens = array();
            foreach ($vary as $value) {
                foreach (explode(',', $value) as $token) {
                    $token = trim($token);
                    if ('' !== $token) { $tokens[strtolower($token)] = $token; }
                }
            }
            header('Vary: ' . implode(', ', array_values($tokens)), true);
        }
    }
}

if (!function_exists('ultracache_page_cache_is_varnish_woo_esi_cached_parent')) {
    /** Reuse public stored bytes under the native handshake, never a session render. */
    function ultracache_page_cache_is_varnish_woo_esi_cached_parent($enabled, array $esi, $candidate, $surrogate_capability) {
        return $enabled && '1' === trim((string) $candidate)
            && 1 === preg_match('~\bESI/1\.0\b~i', (string) $surrogate_capability)
            && 4 === (int) ($esi['version'] ?? 0) && !empty($esi['woocommerceMiniCart'])
            && (int) ($esi['fragmentCount'] ?? 0) > 0 && (int) ($esi['privateCount'] ?? 0) > 0;
    }
}

if (!function_exists('ultracache_page_cache_open_snapshot')) {
    /** Capture one publication once, releasing the file before another Windows writer replaces it. */
    function ultracache_page_cache_open_snapshot($file) {
        $captured_at = microtime(true);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Callers validate the owned canonical cache path.
        $handle = @fopen($file, 'rb');
        if (!$handle) { return false; }
        $stat = fstat($handle);
        $first = fgets($handle);
        if (!is_string($first)) { fclose($handle); return false; }
        $metadata = null;
        $prefix = '<!-- UltraCache publication: ';
        if (0 !== strpos($first, $prefix)) { fclose($handle); return false; }
        $line = rtrim($first, "\r\n");
        $raw = substr($line, strlen($prefix), -4);
        $metadata = substr($line, -4) === ' -->' ? json_decode((string) base64_decode($raw, true), true) : null;
        if (!is_array($metadata) || ($metadata['version'] ?? null) !== 1
            || !is_array($metadata['esi'] ?? null) || !is_array($metadata['lsesi'] ?? null)
            || !is_array($metadata['tags'] ?? null) || !is_array($metadata['encodings'] ?? null)) {
            fclose($handle); return false;
        }
        $tail = stream_get_contents($handle);
        fclose($handle);
        if (!is_string($tail)) { return false; }
        return array('body' => $tail, 'metadata' => $metadata, 'mtime' => (int) ($stat['mtime'] ?? 0), 'captured_at' => $captured_at);
    }

    /** Return the captured identity, excluding its internal metadata header. */
    function ultracache_page_cache_read_snapshot(array $snapshot) {
        return $snapshot['body'];
    }

    /** Metadata-only consumers also use the publication rather than a separate commit. */
    function ultracache_page_cache_read_metadata($file) {
        $snapshot = ultracache_page_cache_open_snapshot($file);
        if (!$snapshot) { return null; }
        return $snapshot['metadata'];
    }

    /** A new publication names its immutable standard gzip/Brotli bytes by content. */
    function ultracache_page_cache_encoded_path($file, $metadata, $encoding) {
        $digest = $metadata['encodings'][$encoding] ?? '';
        return is_string($digest) && preg_match('/\A[a-f0-9]{64}\z/', $digest)
            ? $file . '.' . $digest . '.' . $encoding : '';
    }
}

if (!function_exists('ultracache_page_cache_send_processing_header')) {
    /** Status belongs to this immutable publication; no collector lookup on HIT. */
    function ultracache_page_cache_send_processing_header($metadata) {
        $state = $metadata['processing']['state'] ?? '';
        if (!headers_sent() && in_array($state, array('preparing', 'done', 'failed'), true)) {
            header('X-UltraCache-Optimization: ' . $state);
        }
    }
}

if (!function_exists('ultracache_page_cache_validator_metadata')) {
    /** Validators and Date belong to the captured response, never a later pathname. */
    function ultracache_page_cache_validator_metadata($html, $encoding_bucket, array $snapshot = array()) {
        if (!is_string($html) || '' === $html) { return array(); }
        $encoding_bucket = strtolower(trim((string) $encoding_bucket));
        if (!in_array($encoding_bucket, array('identity', 'gzip', 'brotli'), true)) { $encoding_bucket = 'identity'; }
        $signature = hash('sha256', $encoding_bucket . ':' . hash('sha256', $html));
        $metadata = array('etag' => 'W/"uc-' . $signature . '"', 'size' => strlen($html), 'encoding' => $encoding_bucket);
        $date = (int) ($snapshot['captured_at'] ?? 0);
        if ($date > 0) {
            $metadata['date'] = $date;
            $modified = (int) ($snapshot['metadata']['last_modified'] ?? 0);
            // HTTP dates have only whole-second precision. A newly published
            // representation's upper-bound date cannot be emitted in the future.
            if ($modified > 0 && $modified <= $date) { $metadata['last_modified'] = $modified; }
        }
        return $metadata;
    }

    /** Evaluate normal IMS ordering against this publication's modification date. */
    function ultracache_page_cache_if_modified_since_matches($value, array $metadata) {
        if (empty($metadata['last_modified'])) { return false; }
        $value = trim((string) $value);
        // HTTP-date accepts IMF-fixdate and the two obsolete recipient formats.
        $day = '(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)';
        $month = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)';
        $clock = '[0-9]{2}:[0-9]{2}:[0-9]{2}';
        $pattern = '~\A(?:' . $day . ', [0-9]{2} ' . $month . ' [0-9]{4} ' . $clock . ' GMT'
            . '|(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday), [0-9]{2}-' . $month . '-[0-9]{2} ' . $clock . ' GMT'
            . '|' . $day . ' ' . $month . ' {1,2}[0-9]{1,2} ' . $clock . ' [0-9]{4})\z~i';
        if (!preg_match($pattern, $value)) { return false; }
        $parsed = date_parse($value);
        if (!empty($parsed['error_count']) || !empty($parsed['warning_count'])) { return false; }
        $timestamp = strtotime($value . (str_ends_with(strtoupper($value), 'GMT') ? '' : ' GMT'));
        return false !== $timestamp && $timestamp >= (int) $metadata['last_modified'];
    }
}

if (!function_exists('ultracache_page_cache_read_publication_header')) {
    /** Read only the current publication header; serving captures its HTML and metadata together. */
    function ultracache_page_cache_read_publication_header($file) {
        $handle = @fopen($file, 'rb');
        if (!$handle) { return null; }
        $line = fgets($handle); fclose($handle);
        $prefix = '<!-- UltraCache publication: ';
        if (!is_string($line) || 0 !== strpos($line, $prefix)) { return null; }
        $line = rtrim($line, "\r\n");
        if (substr($line, -4) !== ' -->') { return null; }
        $metadata = json_decode((string) base64_decode(substr($line, strlen($prefix), -4), true), true);
        return is_array($metadata) && ($metadata['version'] ?? null) === 1
            && is_array($metadata['esi'] ?? null) && is_array($metadata['lsesi'] ?? null)
            && is_array($metadata['tags'] ?? null) && is_array($metadata['encodings'] ?? null) ? $metadata : null;
    }

}
if (!function_exists('ultracache_normalize_litespeed_esi_metadata')) {
    /** Current LiteSpeed publications carry the issued fragment/cart identity. */
    function ultracache_normalize_litespeed_esi_metadata($metadata) {
        if (!is_array($metadata) || 2 !== (int) ($metadata['version'] ?? 0)) { return array(); }
        $count = max(0, min(64, (int) ($metadata['fragmentCount'] ?? 0)));
        if (!$count) { return array(); }
        return array('version' => (int) $metadata['version'], 'fragmentCount' => $count,
            'woocommerceMiniCart' => 2 === (int) $metadata['version'] && !empty($metadata['woocommerceMiniCart']));
    }

}
if (!function_exists('ultracache_litespeed_esi_metadata_for_snapshot')) {
    /** Native serving metadata belongs to these captured HTML bytes. */
    function ultracache_litespeed_esi_metadata_for_snapshot(array $snapshot) {
        return ultracache_normalize_litespeed_esi_metadata($snapshot['metadata']['lsesi'] ?? null);
    }
}
