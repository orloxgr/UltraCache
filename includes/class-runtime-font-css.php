<?php
/** Prepare browser-discovered font stylesheets through their source-validated pipeline. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Runtime_Font_CSS
{
    /** Public, content-addressed generated CSS only: no caller path or fetching. */
    public static function delayed_stylesheet(WP_REST_Request $request)
    {
        $identity = (string) $request->get_param('identity');
        if (!preg_match('/^[a-f0-9]{64}$/D', $identity)) {
            return new WP_Error('font_delay_identity', __('Invalid delayed stylesheet identity.', 'ultracache'), array('status' => 400));
        }
        $directory = ultracache_generated_asset_dir('font-css');
        if ('' === $directory) { return new WP_Error('font_delay_storage', __('The generated font CSS directory is unavailable.', 'ultracache'), array('status' => 503)); }
        $file = ultracache_canonical_local_path_from_relative($directory, 'font-delay-root-' . $identity . '.css');
        if ('' === $file) {
            self::record_delayed_stylesheet_failure($request, 'delayed_root_missing', 'The generated delayed stylesheet is unavailable in its own cache directory.', array('source_identity' => $identity));
            return new WP_Error('font_delay_missing', __('The generated delayed stylesheet is unavailable in its own cache directory.', 'ultracache'), array('status' => 404));
        }
        $css = ultracache_guarded_asset_file_get_contents($file, 'font-css', 'font-delay-public-root', true);
        if (!is_string($css)) {
            self::record_delayed_stylesheet_failure($request, 'delayed_root_missing', 'The generated delayed stylesheet could not be read.', array('source_identity' => $identity, 'file' => $file));
            return new WP_Error('font_delay_missing', __('The generated delayed stylesheet could not be read.', 'ultracache'), array('status' => 404));
        }
        if (!hash_equals($identity, hash('sha256', $css))) {
            // An existing generated resource has actual wrong bytes. Reporting
            // failure cannot authorize those bytes or block another resource.
            self::record_delayed_stylesheet_failure($request, 'delayed_root_content_mismatch', 'The generated delayed stylesheet content does not match its URL.', array('file' => $file, 'source_identity' => $identity));
            return new WP_Error('font_delay_content', __('The generated delayed stylesheet content does not match its URL.', 'ultracache'), array('status' => 409));
        }
        add_filter('rest_pre_serve_request', static function ($served, $response, $actual_request) use ($request, $css) {
            if ($served || $actual_request !== $request) { return $served; }
            echo $css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact public CSS response, not HTML/JSON.
            return true;
        }, 10, 3);
        return new WP_REST_Response(null, 200, array('Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'public, max-age=31536000, immutable', 'ETag' => '"' . $identity . '"', 'X-Content-Type-Options' => 'nosniff'));
    }

    private static function record_delayed_stylesheet_failure($request, $code, $message, array $context)
    {
        // Reading public CSS never requires this claim. Only a missing-resource
        // History write needs evidence that this exact URL was issued by this
        // site; arbitrary unauthenticated hash probes must not create DB rows.
        $issued = $request->get_param('issued');
        if ('delayed_root_content_mismatch' !== $code
            && (!is_string($issued) || !ultracache_internal_verify('font-delay-issued-root', (string) $request->get_param('identity'), $issued))) { return; }
        $context['url'] = $request->get_route();
        $context['stage'] = 'font-delay-root-read';
        try {
            if (!Ultra_Cache_Error_History::record('font_css', $code, $message, $context)) {
                error_log('UltraCache delayed stylesheet: ' . $message . ' History: ' . Ultra_Cache_Error_History::get_record_error());
            }
        } catch (\Throwable $error) { error_log('UltraCache delayed stylesheet: ' . $message . ' History: ' . $error->getMessage()); }
    }

    public static function config()
    {
        $version = (string) ULTRACACHE_VERSION;
        return array(
            'endpoint' => wp_make_link_relative(rest_url('ultracache/v1/fonts/runtime-css')),
            'version' => $version,
            'signature' => ultracache_internal_sign('runtime-font-css', $version),
            'localHosts' => array_values((array) ultracache_get_trusted_hosts()),
        );
    }

    public static function permission(WP_REST_Request $request)
    {
        $version = $request->get_param('version');
        $signature = $request->get_param('signature');
        // Purpose-bound local CSS or source-integrity-validated Google POST preparation,
        // never settings or arbitrary fetching. Cached pages need no expiry gate.
        if (!is_string($version) || !is_string($signature)
            || !ultracache_internal_verify('runtime-font-css', $version, $signature)) {
            return new WP_Error('runtime_font_css_permission', __('Invalid runtime font CSS capability.', 'ultracache'), array('status' => 403));
        }
        return true;
    }

    public static function request(WP_REST_Request $request)
    {
        $source = $request->get_param('source');
        if (!is_string($source) || '' === trim($source)) {
            return new WP_Error('runtime_font_css_source', __('A local stylesheet URL is required.', 'ultracache'), array('status' => 400));
        }
        $integrity = $request->get_param('integrity');
        $host = strtolower((string) wp_parse_url($source, PHP_URL_HOST));
        $prebuilt_local = 'google-local-prebuilt' === $request->get_param('mode');
        if ('POST' === $request->get_method() && 'fonts.googleapis.com' === $host
            && ($prebuilt_local || (is_string($integrity)
            && preg_match('/(?:^|[\t\n\f\r ])(?:sha256|sha384|sha512)-[A-Za-z0-9+\/_=-]+(?:\?[^\s]*)?(?=$|[\t\n\f\r ])/i', preg_replace('/^[\x09-\x0D\x20]+|[\x09-\x0D\x20]+$/', '', $integrity))))) {
            // The actual HTTP request supplies the browser variant headers;
            // caller JSON parameters cannot spoof a different source variant.
            if ($prebuilt_local) {
                $result = Ultra_Cache_Engine::get_instance()->prepare_google_font_local_source(
                    $source, null === $integrity ? '' : $integrity, (string) $request->get_header('user-agent'),
                    (string) $request->get_header('accept-language'), (string) $request->get_header('origin'), $request->get_param('crossorigin'));
            } else {
                $result = Ultra_Cache_Engine::get_instance()->prepare_google_font_display_integrity_source(
                    $source, $integrity, (string) $request->get_header('user-agent'), (string) $request->get_header('accept-language'), (string) $request->get_header('origin'));
            }
            if (is_wp_error($result)) {
                try {
                    $saved = Ultra_Cache_Error_History::record('font_css', $result->get_error_code(),
                        $result->get_error_message(), array('url' => $source, 'stage' => $prebuilt_local ? 'google-font-local-prebuilt-source' : 'google-font-integrity-source', 'detail' => wp_json_encode($result->get_error_data())));
                    if (!$saved) { error_log('UltraCache Google font source: ' . $result->get_error_message() . ' Diagnostic storage failed: ' . Ultra_Cache_Error_History::get_record_error()); }
                } catch (\Throwable $history_error) {
                    error_log('UltraCache Google font source: ' . $result->get_error_message() . ' Diagnostic storage failed: ' . $history_error->getMessage());
                }
            }
            return $result;
        }
        return Ultra_Cache_Engine::get_instance()->prepare_runtime_font_css_source($source, 'font-display' === $request->get_param('mode'));
    }

    /** Native import loading receives prepared CSS before any rule is exposed. */
    public static function stylesheet(WP_REST_Request $request)
    {
        $result = null;
        $source = $request->get_param('source');
        if (is_string($source) && '"' === substr(ltrim($source), 0, 1)) {
            $decoded = json_decode($source, true);
            if (!is_string($decoded)) {
                $result = new WP_Error('runtime_font_css_source', __('The stylesheet URL encoding is invalid.', 'ultracache'), array('status' => 400));
            } else {
                $request->set_param('source', $decoded);
            }
        }
        if (null === $result) { $result = self::request($request); }
        if (is_wp_error($result)) {
            try {
                $saved = Ultra_Cache_Error_History::record('font_css', 'runtime_import_preparation_failed',
                    $result->get_error_message(), array('url' => $request->get_param('source'), 'stage' => 'runtime-import-fetch'));
                if (!$saved) { error_log('UltraCache runtime font import: ' . $result->get_error_message() . ' Diagnostic storage failed: ' . Ultra_Cache_Error_History::get_record_error()); }
            } catch (\Throwable $error) {
                error_log('UltraCache runtime font import: ' . $result->get_error_message() . ' Diagnostic storage failed: ' . $error->getMessage());
            }
            return $result;
        }
        // The engine validates the original local CSS path even when the current
        // settings request no transformation. No remote fetching or arbitrary redirect.
        $target = 'ready' === $result['status'] ? $result['target'] : $result['source'];
        return new WP_REST_Response(null, 302, array('Location' => $target, 'Cache-Control' => 'no-store'));
    }
}
