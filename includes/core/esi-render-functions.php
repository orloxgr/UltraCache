<?php
/** Complete ESI output and explicit render policy shared by native providers. */
if (!defined('ABSPATH')) { exit; }

/** Public provider defaults follow the HTML owner unless the provider declares a TTL. */
function ultracache_esi_default_public_ttl()
{
    if (!class_exists('Ultra_Cache_WP')) { return 86400; }
    $settings = Ultra_Cache_WP::get_dashboard_settings();
    $settings['fragmentLifetime'] = 'html';
    return Ultra_Cache_WP::get_fragment_default_lifetime($settings);
}

/** The parent route is signed data; comparison/issuer credentials are transport only. */
function ultracache_esi_parent_request_uri()
{
    $uri = ultracache_server_value('REQUEST_URI');
    if ('' === $uri) { return '/'; }
    $question = strpos($uri, '?');
    if (false === $question) { return $uri; }
    $controls = array_merge(ultracache_runtime_js_scan_control_query_args(), array(
        'ultracache_revalidate', 'ultracache_rv', 'ultracache_store_profile', 'ultracache_callback_profile',
        'ultracache_store_profile_verbose', 'ultracache_store_profile_verbose_settings', 'ultracache_profile_bypass',
        'ultracache_profile_run', 'ultracache_part_measure', 'ultracache_guest_cookie_delivery'));
    $pairs = explode('&', substr($uri, $question + 1)); $kept = array(); $removed = false;
    foreach ($pairs as $pair) {
        $name = urldecode(explode('=', $pair, 2)[0]);
        if (in_array($name, $controls, true)) { $removed = true; }
        else { $kept[] = $pair; }
    }
    return $removed ? substr($uri, 0, $question) . ($kept ? '?' . implode('&', $kept) : '') : $uri;
}

/** Native callbacks see their signed page request, never the fragment transport. */
function ultracache_esi_with_parent_request($uri, callable $render)
{
    if ('' === $uri) { return $render(); }
    $parts = is_string($uri) ? wp_parse_url($uri) : false;
    if (!is_array($parts) || !str_starts_with($uri, '/') || str_starts_with($uri, '//')
        || isset($parts['host']) || isset($parts['scheme']) || isset($parts['fragment'])
        || str_contains($parts['path'] ?? '', '\\') || preg_match('/[\x00-\x1f\x7f]/', $uri)) {
        return new WP_Error('ultracache_esi_parent_request_invalid', 'The signed fragment page request is invalid.');
    }
    $server = array();
    foreach (array('REQUEST_URI', 'QUERY_STRING', 'REQUEST_METHOD') as $key) {
        $server[$key] = array(array_key_exists($key, $_SERVER), $_SERVER[$key] ?? null);
    }
    $get = $_GET; $post = $_POST; $request = $_REQUEST;
    parse_str((string) ($parts['query'] ?? ''), $query);
    $_SERVER['REQUEST_URI'] = wp_slash($uri);
    $_SERVER['QUERY_STRING'] = wp_slash((string) ($parts['query'] ?? ''));
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = wp_slash($query); $_POST = array(); $_REQUEST = $_GET;
    try { return $render(); }
    finally {
        $_GET = $get; $_POST = $post; $_REQUEST = $request;
        foreach ($server as $key => $saved) { if ($saved[0]) { $_SERVER[$key] = $saved[1]; } else { unset($_SERVER[$key]); } }
    }
}

/** Observers and error storage cannot replace the actual render/policy result. */
function ultracache_esi_fragment_error($provider, array $definition, $reason, $message, $stage, array $detail = array(), $notification = null)
{
    $prefix = $provider === 'litespeed' ? 'ultracache_litespeed_esi_' : 'ultracache_esi_';
    $code = $prefix . $reason;
    if (is_callable($notification)) {
        try { $notification(); }
        catch (Throwable $error) { $detail['notificationError'] = $error->getMessage(); }
    }
    try {
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record($provider . '_esi', $code, $message,
                array('stage' => $stage, 'source_identity' => (string) ($definition['id'] ?? 'fragment-render'),
                    'detail' => wp_json_encode($detail, JSON_UNESCAPED_SLASHES)));
        }
    } catch (Throwable $error) { unset($error); }
    return new WP_Error($code, $message, $detail);
}

/** Zero/nonpositive is unlimited; an explicit budget applies to the complete result. */
function ultracache_esi_bound_fragment_output($provider, array $definition, $output, $stage = 'renderer-output')
{
    $output = (string) $output;
    $limit = max(0, (int) ($definition['max_output_bytes'] ?? 0));
    if ($limit > 0 && strlen($output) > $limit) {
        return ultracache_esi_fragment_error($provider, $definition, 'fragment_output_too_large',
            'The ESI fragment output exceeds the explicitly configured byte limit.', $stage,
            array('maxOutputBytes' => $limit, 'actualOutputBytes' => strlen($output)));
    }
    return $output;
}

/** Render once. A time policy measures completed work; it does not abort PHP execution. */
function ultracache_esi_render_fragment($provider, array $definition, array $context, $mode)
{
    $stage = $mode === 'fallback' ? 'fallback' : 'renderer';
    $callback = $mode === 'fallback' ? ($definition['fallback'] ?? '') : ($definition['renderer'] ?? null);
    if (is_string($callback) && !is_callable($callback)) {
        return ultracache_esi_bound_fragment_output($provider, $definition, $callback, $stage . '-output');
    }
    if (!is_callable($callback)) {
        return ultracache_esi_fragment_error($provider, $definition, 'renderer_not_callable', 'The ESI fragment renderer is not callable.', $stage);
    }
    $prefix = $provider === 'litespeed' ? 'ultracache_litespeed_esi_' : 'ultracache_esi_';
    $level = ob_get_level(); $started = microtime(true); ob_start();
    try {
        $returned = call_user_func($callback, $context, $definition);
        if (ob_get_level() <= $level) { throw new RuntimeException('The ESI fragment renderer closed the UltraCache output buffer.'); }
        $echoed = '';
        while (ob_get_level() > $level) { $echoed = (string) ob_get_clean() . $echoed; }
    } catch (Throwable $error) {
        while (ob_get_level() > $level) { ob_end_clean(); }
        return ultracache_esi_fragment_error($provider, $definition, 'fragment_render_failed',
            'The ESI fragment renderer failed.', $stage, array('exceptionType' => get_class($error), 'exceptionMessage' => $error->getMessage()),
            static function () use ($prefix, $definition, $error) { do_action($prefix . 'fragment_render_error', $definition['id'] ?? '', $error); });
    }
    if (is_wp_error($returned)) {
        // Preserve the renderer's actual code/data, without logging its output or context.
        ultracache_esi_fragment_error($provider, $definition, 'fragment_render_returned_error',
            'The ESI fragment renderer returned an error.', $stage, array('rendererErrorCode' => $returned->get_error_code()));
        return $returned;
    }
    $elapsed = max(0, (int) round((microtime(true) - $started) * 1000));
    $limit = max(0, (int) ($definition['max_render_ms'] ?? 0));
    if ($limit > 0 && $elapsed > $limit) {
        return ultracache_esi_fragment_error($provider, $definition, 'fragment_render_timeout',
            'The ESI fragment renderer exceeded the explicitly configured time budget.', $stage,
            array('maxRenderMs' => $limit, 'actualRenderMs' => $elapsed),
            static function () use ($prefix, $definition, $elapsed, $limit) { do_action($prefix . 'fragment_render_timeout', $definition['id'] ?? '', $elapsed, $limit); });
    }
    $output = $echoed;
    if (is_string($returned) || is_numeric($returned)) { $output .= (string) $returned; }
    return ultracache_esi_bound_fragment_output($provider, $definition, $output, $stage . '-output');
}
