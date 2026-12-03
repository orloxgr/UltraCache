<?php
/** On-demand browser evidence in the existing owner-scoped part analysis job. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-part-delivery-preview.php';
require_once __DIR__ . '/class-frontend-optimization-trait.php';

trait Ultra_Cache_Part_Browser_Measurement_Trait
{
    use Ultra_Cache_Frontend_Optimization_Trait;
    /** Signed preview credentials live only while their existing diagnostic claim is active. */
    public function part_measurement_preview_is_active(array $context)
    {
        return (bool) $this->part_measurement_preview_context($context);
    }

    /** One active diagnostic claim authorizes both part and frontend previews. */
    public function part_measurement_preview_context(array $context)
    {
        if (!is_string($context['job'] ?? null) || !preg_match('/\Aps[0-9]+_[a-f0-9]{32}\z/D', $context['job'])) { return false; }
        $job = $this->runtime_js_diagnostic_queue_get_job($context['job'], false);
        $pending = $job['result']['measurementPending'] ?? null;
        if (!$job || $job['scanType'] !== 'part-site' || $job['status'] !== 'done' || !is_array($pending)) { return false; }
        if (!user_can((int) ($job['payload']['owner'] ?? 0), 'manage_options')) { return false; }
        foreach (array('claim' => 'id', 'component' => 'component', 'mode' => 'mode', 'url' => 'url') as $key => $field) {
            if (!is_string($context[$key] ?? null) || !hash_equals((string) ($pending[$field] ?? ''), $context[$key])) { return false; }
        }
        if (($context['kind'] ?? 'part') !== ($pending['kind'] ?? 'part')) { return false; }
        if (($pending['kind'] ?? '') === 'frontend') {
            if (($pending['phase'] ?? '') !== 'measuring' || !is_array($pending['patch'] ?? null) || empty($pending['criticalRevision'])
                || !hash_equals($pending['criticalRevision'], $this->frontend_optimization_critical_revision())) { return false; }
        }
        $pending['owner'] = $job['payload']['owner'];
        return $pending;
    }

    /** Site transport evidence is independent of this admin REST response's native delivery. */
    private function part_measurement_capabilities($definition = null)
    {
        $public = Ultra_Cache_WP::is_varnish_esi_capability_verified();
        return array('publicEsi' => $public, 'privateEsi' => $public && $definition
            && Ultra_Cache_WP::is_varnish_private_esi_capability_verified()
            && ultracache_varnish_esi_private_definition_transport_is_declared($definition));
    }

    private function part_measurement_context(array $settings, $component)
    {
        // Only this explicit per-part delivery choice may differ between cycles.
        $settings['fragmentDeliveryModes'][$component] = 'native';
        ksort($settings['fragmentDeliveryModes'], SORT_STRING);
        return hash('sha256', Ultra_Cache_WP::get_frontend_settings_identity($settings)
            . Ultra_Cache_Cookie_Policy_Editor::decision_context($settings)
            . serialize(array($settings['pageCacheEnabled'] ?? null, $settings['buildCacheOnVisit'] ?? null)));
    }

    private function part_measurement_visits($visits)
    {
        if (!is_array($visits) || count($visits) !== 2 || array_keys($visits) !== array(0, 1)) {
            return new WP_Error('part_measurement_visits', 'A measurement cycle contains exactly two visits.', array('status' => 400));
        }
        $clean = array();
        foreach ($visits as $visit) {
            if (!is_array($visit)) { return new WP_Error('part_measurement_visit', 'Invalid browser observation.', array('status' => 400)); }
            $row = array();
            foreach (array('visible', 'complete', 'partInserted') as $key) {
                if (!is_bool($visit[$key] ?? null)) { return new WP_Error('part_measurement_visit', 'Invalid browser observation state.', array('status' => 400)); }
                $row[$key] = $visit[$key];
            }
            foreach (array('environment', 'contentHash', 'publicContext') as $key) {
                $value = $visit[$key] ?? '';
                if (!is_string($value) || ($value !== '' && !preg_match('/\A[a-f0-9]{64}\z/D', $value))) {
                    return new WP_Error('part_measurement_visit', 'Invalid browser observation fingerprint.', array('status' => 400));
                }
                $row[$key] = $value;
            }
            foreach (array('errorCount', 'fragmentErrors', 'fragmentRequests') as $key) {
                $value = $visit[$key] ?? null;
                if (!is_int($value) || $value < 0 || $value > 100000) { return new WP_Error('part_measurement_visit', 'Invalid observation count.', array('status' => 400)); }
                $row[$key] = $value;
            }
            foreach (array('ttfbMs', 'responseMs', 'fcpMs', 'lcpMs', 'cls', 'partReadyMs', 'readyMs') as $key) {
                $value = $visit[$key] ?? null;
                if (null !== $value && ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0)) {
                    return new WP_Error('part_measurement_visit', 'Invalid observation timing.', array('status' => 400));
                }
                $row[$key] = null === $value ? null : round((float) $value, 3);
            }
            $error = $visit['error'] ?? '';
            if (!in_array($error, array('', 'cancelled', 'load-failed', 'redirected', 'unavailable', 'capture-failed', 'delivery-mismatch', 'fragment-failed'), true)) {
                return new WP_Error('part_measurement_visit', 'Invalid observation failure.', array('status' => 400));
            }
            $row['error'] = $error;
            $row['cacheHit'] = true === ($visit['cacheHit'] ?? false);
            $clean[] = $row;
        }
        return $clean;
    }

    private function part_scan_measurement(WP_REST_Request $request, array $job)
    {
        if ($job['status'] !== 'done') { return new WP_Error('part_measurement_not_ready', 'Finish the part scan before measuring delivery.', array('status' => 409)); }
        $result = $job['result']; $operation = (string) $request->get_param('operation');
        $pending = $result['measurementPending'] ?? null;
        if ($operation === 'measure-start') {
            if ($pending) { return new WP_Error('part_measurement_busy', 'Another measurement cycle is still active. Cancel it before starting another.', array('status' => 409)); }
            $component = $request->get_param('component'); $url = $request->get_param('url');
            if (!is_string($component) || !is_string($url)) { return new WP_Error('part_measurement_target', 'Invalid measurement target.', array('status' => 400)); }
            $cases = $result['findings'][$component] ?? array();
            $parts = array_column($job['payload']['catalogue'], null, 'id');
            if (!isset($parts[$component]) || !in_array($url, array_column($cases, 'url'), true)
                || !ultracache_is_strict_frontend_loopback_url($url)) {
                return new WP_Error('part_measurement_target', 'Choose a page where this part was observed.', array('status' => 400));
            }
            $settings = Ultra_Cache_WP::get_dashboard_settings();
            $requested_mode = $request->get_param('deliveryMode');
            $mode = $requested_mode ?: ($settings['fragmentDeliveryModes'][$component] ?? $settings['fragmentDeliveryDefault'] ?? $parts[$component]['defaultMode']);
            $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($component);
            $scope = $settings['fragmentScopes'][$component] ?? $parts[$component]['scope'];
            $capabilities = $this->part_measurement_capabilities($definition);
            if (!in_array($mode, $parts[$component]['modes'], true) || ($mode === 'esi'
                && empty($capabilities[$scope === 'private' ? 'privateEsi' : 'publicEsi']))) {
                $message = 'This part does not support the selected delivery mode.';
                if ($mode === 'esi' && in_array('esi', $parts[$component]['modes'], true)) {
                    $capability = method_exists('Ultra_Cache_WP', 'get_varnish_esi_capability_status')
                        ? Ultra_Cache_WP::get_varnish_esi_capability_status() : array();
                    $message = empty($capability['configured']) ? 'No active Varnish connection is available.'
                        : (empty($capability['effective']) ? ($capability['message'] ?? 'Public ESI delivery has not been verified.')
                            : ($scope === 'private' ? 'Private ESI delivery has not been verified for this part.' : 'Public ESI delivery is unavailable for this request.'));
                    $message .= ' Check Server > Varnish Diagnostics and Redetect Varnish Capabilities.';
                }
                return new WP_Error('part_measurement_unavailable', $message, array('status' => 409));
            }
            $pending = array('id' => bin2hex(random_bytes(16)), 'component' => $component, 'url' => $url, 'mode' => $mode,
                'context' => $this->part_measurement_context($settings, $component),
                'settings' => Ultra_Cache_WP::get_frontend_settings_identity($settings), 'startedAt' => time());
            if ($requested_mode) {
                $pending['previewUrl'] = Ultra_Cache_Part_Delivery_Preview::issue($url, $component, $mode, $job['id'], $pending['id']);
            }
            $result['measurementPending'] = $pending;
        } else {
            $token = $request->get_param('measurementId');
            if (!$pending || !is_string($token) || !hash_equals($pending['id'], $token)) {
                return new WP_Error('part_measurement_expired', 'This measurement cycle was cancelled, completed or replaced. Start a new cycle.', array('status' => 409));
            }
            if ($operation === 'measure-prepare') {
                if (empty($pending['previewUrl'])) { return new WP_Error('part_preview_missing', 'Start a delivery comparison first.', array('status' => 409)); }
                $prepared = Ultra_Cache_Part_Delivery_Preview::prepare($pending['previewUrl']);
                if (is_wp_error($prepared)) { return $prepared; }
                if (empty($prepared['success'])) {
                    return new WP_Error('part_preview_prepare_failed', (string) ($prepared['message'] ?? 'The selected delivery could not be prepared.'), array('status' => 409));
                }
                $pending['prepared'] = true;
                $result['measurementPending'] = $pending;
            } elseif ($operation === 'measure-save') {
                if (!empty($pending['previewUrl']) && empty($pending['prepared'])) {
                    return new WP_Error('part_preview_not_prepared', 'Prepare this comparison before recording visits.', array('status' => 409));
                }
                $visits = $this->part_measurement_visits($request->get_param('visits'));
                if (is_wp_error($visits)) { return $visits; }
                $settings = Ultra_Cache_WP::get_dashboard_settings();
                if (!hash_equals($pending['settings'], Ultra_Cache_WP::get_frontend_settings_identity($settings))
                    || !hash_equals($pending['context'], $this->part_measurement_context($settings, $pending['component']))) {
                    return new WP_Error('part_measurement_changed', 'Settings or providers changed during this cycle. Repeat the measurement.', array('status' => 409));
                }
                $component = $pending['component'];
                $cycle = array_intersect_key($pending, array_flip(array('mode', 'url', 'context')))
                    + array('measuredAt' => time(), 'visits' => $visits, 'basis' => 'administrator-browser-two-anonymous-visits');
                $measurements = $result['browserMeasurements'][$component] ?? array();
                $cycles = $measurements['cycles'] ?? array();
                if (isset($measurements['baseline']['mode'])) { $cycles[$measurements['baseline']['mode']] = $measurements['baseline']; }
                if (isset($measurements['candidate']['mode'])) { $cycles[$measurements['candidate']['mode']] = $measurements['candidate']; }
                // Repeating the baseline mode refreshes it; retain at most one candidate.
                $baseline = $measurements['baseline'] ?? null;
                if (!$baseline || $baseline['mode'] === $cycle['mode']) {
                    $measurements = array('baseline' => $cycle);
                } else {
                    $measurements['candidate'] = $cycle;
                    $measurements['comparison'] = Ultra_Cache_Part_Delivery_Analysis::compare($baseline, $cycle);
                }
                $cycles[$cycle['mode']] = $cycle;
                $measurements['cycles'] = $cycles;
                $result['browserMeasurements'][$component] = $measurements;
            }
            if ($operation !== 'measure-prepare') { unset($result['measurementPending']); }
        }
        $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('result' => $result, 'scan_id' => 'pm_' . bin2hex(random_bytes(16))),
            array('status' => 'done', 'scan_id' => $job['scanId']));
        return $saved ? $this->part_scan_response($saved, array('measurement' => $operation === 'measure-start'
            ? array_intersect_key($pending, array_flip(array('id', 'component', 'url', 'mode', 'previewUrl'))) : null))
            : new WP_Error('part_measurement_conflict', 'The analysis changed. Read the current result and retry.', array('status' => 409));
    }
}
