<?php
/** Report-only browser diagnostics; no admin permission or cache mutation. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Frontend_Error_Reporter
{
    public static function config()
    {
        if (!ultracache_dashboard_messages_enabled() || !ultracache_debug_enabled()) { return array(); }
        $version = (string) ULTRACACHE_VERSION;
        return array(
            'enabled' => true,
            // Resolve against the page origin, including cached HTTP -> HTTPS delivery.
            'endpoint' => wp_make_link_relative(rest_url('ultracache/v1/errors/frontend')),
            'version' => $version,
            'signature' => ultracache_internal_sign('frontend-error-report', $version),
        );
    }

    public static function permission(WP_REST_Request $request)
    {
        if (!ultracache_dashboard_messages_enabled()) { return true; }
        if (!ultracache_debug_enabled()) {
            return new WP_Error('frontend_debug_disabled', __('UltraCache frontend diagnostics are disabled.', 'ultracache'), array('status' => 403));
        }
        $version = $request->get_param('version');
        $signature = $request->get_param('signature');
        // This public, purpose-bound capability only appends client diagnostics.
        // Cached pages may report their executed version after an update; no expiry
        // or current-generation gate may silently discard their actual failures.
        if (!is_string($version) || !is_string($signature)
            || !ultracache_internal_verify('frontend-error-report', $version, $signature)) {
            return new WP_Error('frontend_error_report_invalid', __('Invalid frontend diagnostic capability.', 'ultracache'), array('status' => 403));
        }
        return true;
    }

    public static function request(WP_REST_Request $request)
    {
        if (!ultracache_dashboard_messages_enabled()) { return array('success' => true, 'disabled' => true); }
        // Cached Debug-ON pages cannot keep writing after the setting is OFF.
        if (!ultracache_debug_enabled()) {
            return new WP_Error('frontend_debug_disabled', __('UltraCache frontend diagnostics are disabled.', 'ultracache'), array('status' => 403));
        }
        $fields = array();
        foreach (array('eventId', 'helper', 'stage', 'message', 'url', 'page', 'target') as $name) {
            $value = $request->get_param($name);
            if (!is_string($value)) {
                return new WP_Error('frontend_error_report_fields', __('Frontend diagnostic fields must be strings.', 'ultracache'), array('status' => 400));
            }
            $fields[$name] = $value;
        }
        if (!in_array($fields['helper'], array('stylesheet-loader', 'async-css-runtime', 'font-delay-cssom',
            'dynamic-icon-font-delay', 'font-delay-source-events', 'font-display-cssom-patch',
            'runtime-font-css-map', 'fragment-delivery', 'sr7-module-fetch', 'guest-cookie-delivery'), true)) {
            return new WP_Error('frontend_diagnostic_source_invalid', __('Only UltraCache runtime diagnostics are accepted.', 'ultracache'), array('status' => 400));
        }
        $count = filter_var($request->get_param('occurrences'), FILTER_VALIDATE_INT);
        if ('' === trim($fields['eventId']) || '' === trim($fields['message']) || false === $count || $count < 1) {
            return new WP_Error('frontend_error_report_fields', __('An event ID, message and positive occurrence count are required.', 'ultracache'), array('status' => 400));
        }
        $evidence = array();
        $reported_evidence = $request->get_param('evidence');
        // Browser evidence is untrusted diagnostic data, never a policy input.
        // Accept only these scalar fields; never persist arbitrary object trees.
        if (is_array($reported_evidence)) {
            foreach (array('managedStylesheet', 'reason', 'eventTrusted', 'element', 'connected', 'rel', 'media', 'crossOrigin', 'integrityPresent',
                'sheetAvailable', 'documentState', 'visibility', 'pageLeaving', 'importRulesReadable', 'sameOrigin',
                'resourceMatch', 'responseStatus', 'startTime', 'responseEnd', 'duration', 'transferSize', 'encodedBodySize',
                'decodedBodySize', 'initiatorType', 'nextHopProtocol', 'deliveryType', 'contentType', 'cspDirective', 'cspAtMs',
                'cspMatch', 'dispatchStack', 'errorAtMs', 'inFrame', 'ultracacheRuntimeScan', 'ultracacheAsyncCss',
                'ultracacheDelayedIcons', 'ultracacheFontDelayPrepared', 'ultracacheFontDisplayPrepared',
                'stylesheetDisabled', 'targetMedia', 'cssRole') as $name) {
                if (isset($reported_evidence[$name]) && is_scalar($reported_evidence[$name])) { $evidence[$name] = $reported_evidence[$name]; }
            }
        }
        if ('stylesheet-loader' === $fields['helper'] && true !== ($evidence['managedStylesheet'] ?? false)) {
            return new WP_Error('frontend_diagnostic_source_invalid', __('Only UltraCache-managed stylesheet diagnostics are accepted.', 'ultracache'), array('status' => 400));
        }
        $detail = array('page' => $fields['page'], 'target' => $fields['target'], 'version' => $request->get_param('version'));
        if ($evidence) { $detail['evidence'] = $evidence; }
        $context = array(
            'source_kind' => 'browser-reported', 'source_identity' => $fields['helper'],
            'stage' => $fields['stage'], 'url' => $fields['url'],
            'detail' => wp_json_encode($detail, JSON_UNESCAPED_SLASHES),
        );
        $source = 'async-css-runtime' === $fields['helper'] || 'stylesheet-load' === $fields['stage'] ? 'frontend_css'
            : (in_array($fields['helper'], array('sr7-module-fetch', 'fragment-delivery', 'guest-cookie-delivery'), true) ? 'frontend_js' : 'frontend_font');
        $ok = Ultra_Cache_Error_History::record($source, 'helper_failure', $fields['message'], $context, array(),
            'frontend:' . $fields['eventId'], true, absint($request->get_param('firstSeen')), $count, absint($request->get_param('lastSeen')));
        if (!$ok) {
            return new WP_Error('frontend_error_history_unavailable', Ultra_Cache_Error_History::get_record_error(), array('status' => 500));
        }
        return array('success' => true, 'eventId' => $fields['eventId'], 'occurrences' => $count);
    }
}
