<?php
/** Complete private-cookie selection shared by both native ESI providers. */
if (!defined('ABSPATH')) { exit; }

/** Producer protocol semantics; unrelated plugin releases do not change this namespace. */
function ultracache_varnish_private_reuse_policy()
{
    return hash('sha256', 'ultracache-private-reuse-v1|committed-provider-state|original-inputs|required-cookie-lifecycle|authority-body-namespace|anonymous-content-dependencies|event-driven-tag-invalidation|fragment-dependency-namespace|producer-7|producer-only-completion|private-fragment-lifecycle|component-policy-dependencies');
}

/** Cookie identifiers are tokens; a token's length or position is not an eligibility rule. */
function ultracache_esi_normalize_cookie_identifiers(array $values)
{
    $normalized = array();
    foreach ($values as $value) {
        $value = trim((string) $value);
        if ('' !== $value && preg_match("/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $value)) { $normalized[$value] = $value; }
    }
    return array_values($normalized);
}

/** Retain the policy failure without cookie values or a logging dependency. */
function ultracache_esi_private_cookie_error($provider, array $definition, $reason, $message, array $detail)
{
    $code = ($provider === 'litespeed' ? 'ultracache_litespeed_esi_private_cookie_' : 'ultracache_esi_private_cookie_') . $reason;
    try {
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record($provider . '_esi', $code, $message,
                array('stage' => 'private-cookie-selection', 'source_identity' => (string) ($definition['id'] ?? 'private-policy'),
                    'detail' => wp_json_encode($detail, JSON_UNESCAPED_SLASHES)));
        }
    } catch (Throwable $error) { unset($error); }
    return new WP_Error($code, $message, $detail);
}

/**
 * Lexical wire pairs, retaining duplicates and the distinction from a bare name.
 * Cookie selection and reusable input binding share this parser.
 */
function ultracache_esi_cookie_wire_pairs($cookie_header)
{
    $pairs = array();
    foreach (explode(';', (string) $cookie_header) as $pair) {
        $pair = ltrim($pair, " \t");
        $equals = strpos($pair, '=');
        $pairs[] = false === $equals ? array($pair, '', false)
            : array(substr($pair, 0, $equals), substr($pair, $equals + 1), true);
    }
    return $pairs;
}

/**
 * Deterministic consumed-input bytes, not a cookie cacheability/issuance policy.
 * Values remain request-local. Unsupported matching syntax leaves the request
 * on ordinary preparation; it never changes Shared/Variant/Private decisions.
 */
function ultracache_esi_cookie_input_projection(array $inputs, $cookie_header)
{
    if (!is_int($inputs['phpMaxInputVars'] ?? null) || $inputs['phpMaxInputVars'] < 0 || $inputs['phpMaxInputVars'] > 0xffffffff) {
        return new WP_Error('ultracache_reuse_input_parser', 'The actual PHP cookie parser budget is required.');
    }
    $normalized = array();
    foreach (array('cookieNames', 'cookiePrefixes') as $kind) {
        if (!isset($inputs[$kind]) || !is_array($inputs[$kind])) {
            return new WP_Error('ultracache_reuse_input_declaration', 'A complete cookie input declaration is required.');
        }
        $values = array();
        foreach ($inputs[$kind] as $value) {
            if (!is_string($value) || !preg_match("/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $value)) {
                return new WP_Error('ultracache_reuse_input_declaration', 'A cookie input selector is not a qualified token.');
            }
            $values[$value] = $value;
        }
        $normalized[$kind] = array_values($values);
        sort($normalized[$kind], SORT_STRING);
    }
    $normalized['phpMaxInputVars'] = $inputs['phpMaxInputVars'];
    if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', (string) $cookie_header)) {
        return new WP_Error('ultracache_reuse_input_syntax', 'Cookie input bytes cannot qualify for reusable delivery.');
    }
    $names = array_map(static fn($value) => str_replace('.', '_', $value), $normalized['cookieNames']);
    $prefixes = array_map(static fn($value) => str_replace('.', '_', $value), $normalized['cookiePrefixes']);
    $groups = array();
    $php_count = 0;
    foreach (ultracache_esi_cookie_wire_pairs($cookie_header) as [$name, $value, $has_equals]) {
        if ('' === $name) { continue; } // PHP does not count empty-name/whitespace tokens.
        $php_count++;
        // Native PHP flat keys normalize dots/spaces. Bracket forms can create
        // arrays or scalar/array collisions and are not silently flattened.
        $base = explode('[', $name, 2)[0];
        $php_name = str_replace(array('.', ' '), '_', $base);
        $possible = array($php_name);
        $bracket = strpos($name, '[');
        if (false !== $bracket && $bracket > 0 && false === strpos($name, ']', $bracket)) {
            // PHP treats a first unmatched '[' as a flat-name fallback and
            // mangles the entire remaining name, rather than only its base.
            $possible[] = str_replace(array('.', ' ', '['), '_', $name);
        }
        $matched = false;
        foreach ($possible as $candidate) {
            if (in_array($candidate, $names, true)) { $matched = true; break; }
            foreach ($prefixes as $prefix) {
                if (str_starts_with($candidate, $prefix)) { $matched = true; break 2; }
            }
        }
        if (!$matched) { continue; }
        if ($php_count > $inputs['phpMaxInputVars']) {
            return new WP_Error('ultracache_reuse_input_budget', 'A consumed cookie lies beyond the actual PHP input budget.');
        }
        if (!$has_equals || !preg_match("/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $name)) {
            return new WP_Error('ultracache_reuse_input_ambiguous', 'A consumed cookie input requires ordinary request preparation.');
        }
        $groups[$php_name][] = array($name, $value);
    }
    ksort($groups, SORT_STRING);
    $lp = static fn($value) => pack('N', strlen($value)) . $value;
    $frame = $lp('ultracache-cookie-inputs-v1') . pack('N', $inputs['phpMaxInputVars']);
    foreach (array('cookieNames', 'cookiePrefixes') as $kind) {
        $frame .= pack('N', count($normalized[$kind]));
        foreach ($normalized[$kind] as $value) { $frame .= $lp($value); }
    }
    $frame .= pack('N', count($groups));
    foreach ($groups as $name => $pairs) {
        $frame .= $lp((string) $name) . pack('N', count($pairs));
        foreach ($pairs as [$wire_name, $wire_value]) { $frame .= $lp($wire_name) . $lp($wire_value); }
    }
    return array('inputs' => $normalized, 'groups' => $groups, 'frame' => $frame);
}

/** Bind only an authenticated native context and the complete consumed inputs. */
function ultracache_esi_cookie_input_binding(array $context, array $projection, $credential)
{
    if (!is_string($credential) || '' === $credential || !is_string($projection['frame'] ?? null)) {
        return new WP_Error('ultracache_reuse_input_binding', 'A native credential and qualified input frame are required.');
    }
    $lp = static fn($value) => pack('N', strlen($value)) . $value;
    $message = $lp('ultracache-delivery-reuse-binding-v2');
    foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'nativePolicy', 'wordpressPolicy',
        'reusePolicy', 'representation', 'recipeDigest') as $index => $field) {
        $value = $context[$field] ?? null;
        if (!is_string($value) || '' === $value || preg_match('/[\x00-\x1F\x7F]/', $value)
            || ($index >= 3 && !preg_match('/\A[a-f0-9]{64}\z/D', $value))) {
            return new WP_Error('ultracache_reuse_input_binding_context', 'The accepted native reuse context is incomplete.');
        }
        $message .= $lp($value);
    }
    $message .= $lp($projection['frame']);
    $key = hash_hmac('sha256', 'ultracache-delivery-reuse-key-v1', $credential, true);
    return hash_hmac('sha256', $message, $key);
}

/** Cross-route identity provenance only; never a private-body or policy grant. */
function ultracache_esi_cookie_identity_binding(array $context, array $projection, $credential)
{
    if (!is_string($credential) || '' === $credential || !is_string($projection['frame'] ?? null)) {
        return new WP_Error('ultracache_reuse_identity_binding', 'A native credential and identity input frame are required.');
    }
    $lp = static fn($value) => pack('N', strlen($value)) . $value;
    $message = $lp('ultracache-private-identity-binding-v1');
    foreach (array('siteId', 'canonicalHost', 'scope', 'epoch', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $index => $field) {
        $value = $context[$field] ?? null;
        if (!is_string($value) || '' === $value || preg_match('/[\x00-\x1F\x7F]/', $value)
            || ($index >= 3 && !preg_match('/\A[a-f0-9]{64}\z/D', $value))) {
            return new WP_Error('ultracache_reuse_identity_context', 'The accepted native identity context is incomplete.');
        }
        $message .= $lp($value);
    }
    $message .= $lp($projection['frame']);
    $key = hash_hmac('sha256', 'ultracache-delivery-reuse-key-v1', $credential, true);
    return hash_hmac('sha256', $message, $key);
}

/**
 * Select all declared wire pairs and build PHP-compatible request cookies.
 * Optional positive limits apply to the complete selected transport, never to unrelated input.
 * count is the PHP map count; wireCount is the number of distinct forwarded wire names.
 */
function ultracache_esi_filter_private_cookie_header($provider, array $definition, $cookie_header)
{
    if ('private' !== (string) ($definition['scope'] ?? '')) { return array('header' => '', 'cookies' => array(), 'count' => 0, 'wireCount' => 0); }
    $max_header = max(0, (int) ($definition['max_cookie_header_bytes'] ?? 0));
    $max_value = max(0, (int) ($definition['max_cookie_value_bytes'] ?? 0));
    $max_count = max(0, (int) ($definition['max_cookie_count'] ?? 0));
    $allowed_names = array_fill_keys((array) ($definition['cookie_names'] ?? array()), true);
    $allowed_prefixes = (array) ($definition['cookie_prefixes'] ?? array());
    $raw = array(); $decoded = array();
    foreach (ultracache_esi_cookie_wire_pairs($cookie_header) as [$name, $value, $has_equals]) {
        if (!$has_equals) { continue; }
        if (isset($raw[$name])) { continue; }
        $allowed = isset($allowed_names[$name]);
        if (!$allowed) {
            foreach ($allowed_prefixes as $prefix) { if ('' !== $prefix && str_starts_with($name, $prefix)) { $allowed = true; break; } }
        }
        if (!$allowed) { continue; }
        if (!preg_match("/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $name) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value)) {
            return ultracache_esi_private_cookie_error($provider, $definition, 'invalid',
                'A selected private ESI cookie cannot be represented in an HTTP Cookie header.', array('reason' => 'invalid-wire-syntax'));
        }
        if ($max_value > 0 && strlen($value) > $max_value) {
            return ultracache_esi_private_cookie_error($provider, $definition, 'value_too_large',
                'A selected private ESI cookie exceeds the explicitly configured value-byte limit.',
                array('cookieName' => $name, 'maxValueBytes' => $max_value, 'actualValueBytes' => strlen($value)));
        }
        $raw[$name] = $value;
        // For token names, PHP replaces dots with underscores without percent-decoding the name.
        $php_name = str_replace('.', '_', $name);
        if (!array_key_exists($php_name, $decoded)) { $decoded[$php_name] = rawurldecode($value); }
    }
    if ($max_count > 0 && count($raw) > $max_count) {
        return ultracache_esi_private_cookie_error($provider, $definition, 'count_exceeded',
            'Selected private ESI cookies exceed the explicitly configured cookie-count limit.',
            array('maxCookieCount' => $max_count, 'selectedWireCount' => count($raw)));
    }
    $pairs = array(); foreach ($raw as $name => $value) { $pairs[] = $name . '=' . $value; }
    $header = implode('; ', $pairs);
    if ($max_header > 0 && strlen($header) > $max_header) {
        return ultracache_esi_private_cookie_error($provider, $definition, 'header_too_large',
            'The selected private ESI Cookie header exceeds the explicitly configured byte limit.',
            array('maxHeaderBytes' => $max_header, 'selectedHeaderBytes' => strlen($header), 'selectedWireCount' => count($raw)));
    }
    return array('header' => $header, 'cookies' => $decoded, 'count' => count($decoded), 'wireCount' => count($raw));
}
