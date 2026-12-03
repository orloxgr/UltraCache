<?php
/** Lossless declared ESI context and explicit size policy shared by both providers. */
if (!defined('ABSPATH')) { exit; }

function ultracache_esi_normalize_context_keys(array $keys)
{
    $result = array();
    foreach ($keys as $key) {
        $key = sanitize_key((string) $key);
        if ('' !== $key) { $result[$key] = $key; }
    }
    return array_values($result);
}

/** Report the real cause and policy, without context values or a logging dependency. */
function ultracache_esi_context_error($provider, array $definition, $reason, $message, array $detail = array())
{
    $code = ($provider === 'litespeed' ? 'ultracache_litespeed_esi_context_' : 'ultracache_esi_context_') . $reason;
    try {
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record($provider . '_esi', $code, $message,
                array('stage' => 'context-normalization', 'source_identity' => (string) ($definition['id'] ?? 'context-policy'),
                    'detail' => wp_json_encode($detail, JSON_UNESCAPED_SLASHES)));
        }
    } catch (Throwable $error) { unset($error); }
    return new WP_Error($code, $message, $detail);
}

/** All declared keys participate; zero/nonpositive limits mean unlimited. */
function ultracache_esi_normalize_context($provider, array $definition, array $context)
{
    $allowed = array_fill_keys((array) ($definition['context_keys'] ?? array()), true);
    if (!$allowed && $context) {
        return ultracache_esi_context_error($provider, $definition, 'not_allowed', 'This ESI fragment does not accept context values.');
    }
    $max_value = max(0, (int) ($definition['max_context_value_bytes'] ?? 0));
    $max_bytes = max(0, (int) ($definition['max_context_bytes'] ?? 0));
    $normalized = array();
    foreach ($context as $key => $value) {
        $key = (string) $key;
        if ('' === $key || sanitize_key($key) !== $key || !isset($allowed[$key])) {
            return ultracache_esi_context_error($provider, $definition, 'key_not_allowed', 'The ESI fragment context contains an unsupported key.');
        }
        if (is_float($value) && is_finite($value)) { $value = (string) $value; }
        if (!is_string($value) && !is_int($value) && !is_bool($value)) {
            return ultracache_esi_context_error($provider, $definition, 'value_invalid', 'ESI fragment context values must be finite scalar data.');
        }
        if (is_string($value) && $max_value > 0 && strlen($value) > $max_value) {
            return ultracache_esi_context_error($provider, $definition, 'value_too_long',
                'An ESI fragment context value exceeds the explicitly configured byte limit.',
                array('contextKey' => $key, 'maxValueBytes' => $max_value, 'actualValueBytes' => strlen($value)));
        }
        $normalized[$key] = $value;
    }
    ksort($normalized);
    // Do not use wp_json_encode's UTF-8 repair: a signed context must not silently lose bytes.
    $encoded = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded)) {
        return ultracache_esi_context_error($provider, $definition, 'encode_failed',
            'The ESI fragment context cannot be encoded as JSON without changing its data.', array('jsonError' => json_last_error_msg()));
    }
    if ($max_bytes > 0 && strlen($encoded) > $max_bytes) {
        return ultracache_esi_context_error($provider, $definition, 'too_large',
            'The ESI fragment context exceeds the explicitly configured JSON-byte limit.',
            array('maxContextBytes' => $max_bytes, 'actualContextBytes' => strlen($encoded)));
    }
    return $normalized;
}
