<?php
/** Explicit Cookie Scan work shares the profiler's discovery and diagnostic storage owners. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-cookie-scan-comparison.php';

trait Ultra_Cache_Cookie_Scan_Trait
{
    private $cookie_scan_browser_authorizations = array();

    /** Browser-reported evidence is descriptive, never issuer authorization. */
    private function cookie_scan_delivery_evidence($value)
    {
        if (null === $value || array() === $value) { return null; }
        if (!is_array($value) || !in_array($value['mode'] ?? null, array('enabled', 'omitted'), true)) {
            return new WP_Error('cookie_scan_delivery_evidence', 'Invalid cookie delivery observation.', array('status' => 400));
        }
        $result = array('mode' => $value['mode'], 'basis' => 'reported-by-administrator-browser');
        foreach (array('available', 'completed', 'success', 'reload', 'writerObservationTruncated') as $key) {
            if (array_key_exists($key, $value)) {
                if (!is_bool($value[$key]) && null !== $value[$key]) {
                    return new WP_Error('cookie_scan_delivery_evidence', 'Invalid cookie delivery result.', array('status' => 400));
                }
                $result[$key] = $value[$key];
            }
        }
        foreach (array('requestCount', 'skippedCount', 'status') as $key) {
            if (isset($value[$key])) {
                if (!is_int($value[$key]) || $value[$key] < 0 || $value[$key] > 10000) {
                    return new WP_Error('cookie_scan_delivery_evidence', 'Invalid cookie delivery count or status.', array('status' => 400));
                }
                $result[$key] = $value[$key];
            }
        }
        if (isset($value['durationMs'])) {
            if (!is_numeric($value['durationMs']) || !is_finite((float) $value['durationMs']) || $value['durationMs'] < 0) {
                return new WP_Error('cookie_scan_delivery_evidence', 'Invalid cookie delivery duration.', array('status' => 400));
            }
            $result['durationMs'] = round((float) $value['durationMs'], 2);
        }
        foreach (array('issuedCookieNames', 'observedCookieNames') as $key) {
            $names = $value[$key] ?? array();
            if (!is_array($names) || count($names) > 200) {
                return new WP_Error('cookie_scan_delivery_evidence', 'Invalid observed cookie names.', array('status' => 400));
            }
            foreach ($names as $name) {
                if (!is_string($name) || !ultracache_cookie_policy_valid_name($name)) {
                    return new WP_Error('cookie_scan_delivery_evidence', 'Invalid observed cookie name.', array('status' => 400));
                }
            }
            $result[$key] = array_values(array_unique($names));
        }
        $writes = $value['browserWrites'] ?? array();
        if (!is_array($writes) || count($writes) > 200) {
            return new WP_Error('cookie_scan_delivery_evidence', 'Invalid browser cookie observations.', array('status' => 400));
        }
        $result['browserWrites'] = array();
        foreach ($writes as $write) {
            if (!is_array($write) || !is_string($write['name'] ?? null) || !ultracache_cookie_policy_valid_name($write['name'])) {
                return new WP_Error('cookie_scan_delivery_evidence', 'Invalid browser cookie writer.', array('status' => 400));
            }
            $script = isset($write['script']) && is_string($write['script']) ? wp_parse_url($write['script']) : false;
            $source = is_array($script) && in_array($script['scheme'] ?? '', array('http', 'https'), true) && !empty($script['host'])
                && !isset($script['user']) && !isset($script['pass'])
                ? $script['scheme'] . '://' . $script['host'] . (isset($script['port']) ? ':' . $script['port'] : '') . ($script['path'] ?? '/') : null;
            $result['browserWrites'][] = array('name' => $write['name'], 'script' => $source);
        }
        $result['writerObservation'] = ($value['writerObservation'] ?? '') === 'document-cookie-setter' ? 'document-cookie-setter' : 'unavailable';
        // Credentialless sibling frames share an ephemeral top-level store.
        // These samples never establish independent clean owner contexts.
        $result['contextIsolation'] = 'independent-contexts-unverified';
        return $result;
    }

    /** Keep issuance evidence separate from the HTML Shared/Vary/Private proposal. */
    private function cookie_scan_issuance_finding($name, array $samples, array $part_dependencies = array())
    {
        $server = false; $writers = array(); $observations = array();
        $omitted_write = false; $omitted_complete = false; $anonymous_observed = false;
        foreach ($samples as $sample) {
            $server = $server || array_key_exists($name, $sample['responseCookieFingerprints'] ?? array())
                || in_array($name, $sample['responseCookieNames'] ?? array(), true);
            $evidence = $sample['sourceRender']['cookieDelivery'] ?? null;
            if (!is_array($evidence)) { continue; }
            $wrote_here = false;
            foreach ($evidence['browserWrites'] ?? array() as $write) {
                if ($write['name'] === $name) {
                    $writers[$write['script'] ?? 'unattributed'] = $write['script'] ?? null;
                    $wrote_here = true;
                }
            }
            $anonymous_observed = $anonymous_observed || ($sample['context'] ?? '') === 'anonymous';
            // Presence in the shared temporary jar is not proof of creation.
            // Bind the actual setter observation and omitted request to the
            // same anonymous sample, not another URL or logged-in document.
            $omitted_here = ($sample['context'] ?? '') === 'anonymous' && ($evidence['mode'] ?? '') === 'omitted'
                && !empty($evidence['completed']) && ($evidence['requestCount'] ?? null) === 0;
            $omitted_complete = $omitted_complete || $omitted_here;
            $omitted_write = $omitted_write || ($omitted_here && $wrote_here
                && in_array($name, $evidence['observedCookieNames'] ?? array(), true));
            $observations[] = array('url' => $sample['url'], 'context' => $sample['context'], 'mode' => $evidence['mode'],
                'available' => $evidence['available'] ?? false, 'completed' => $evidence['completed'] ?? false,
                'requestCount' => $evidence['requestCount'] ?? 0, 'durationMs' => $evidence['durationMs'] ?? null,
                'status' => $evidence['status'] ?? null, 'success' => $evidence['success'] ?? null,
                'issuedByOperation' => in_array($name, $evidence['issuedCookieNames'] ?? array(), true),
                'browserVisible' => in_array($name, $evidence['observedCookieNames'] ?? array(), true),
                'browserWriteObserved' => $wrote_here,
                'contextIsolation' => $evidence['contextIsolation'], 'writerObservationTruncated' => !empty($evidence['writerObservationTruncated']),
                'basis' => $evidence['basis']);
        }
        $related = array();
        foreach ($part_dependencies as $part) {
            $matches = in_array($name, $part['cookieNames'], true);
            foreach ($part['cookiePrefixes'] as $prefix) { $matches = $matches || str_starts_with($name, $prefix); }
            if ($matches) { $related[] = array('id' => $part['id'], 'label' => $part['label'], 'scope' => $part['scope'],
                'fullRequestContext' => $part['fullRequestContext'], 'basis' => $part['basis'], 'scanId' => $part['scanId'],
                'reviewRequired' => !empty($part['reviewRequired'])); }
        }
        $reason = !$anonymous_observed ? 'No anonymous browser observation was retained for this cookie.'
            : (!$omitted_complete ? 'The scan did not complete an anonymous observation without the extra initialization request.'
                : ($server ? 'The server set this cookie, but the scan did not demonstrate that a separate initialization request is required.'
                    : 'The scan did not observe this cookie being written in the anonymous document without the extra request. A cookie already present is not proof of its creation.'));
        return array('analysisVersion' => 1, 'serverObserved' => $server, 'browserWriteObserved' => (bool) $writers,
            'browserWriters' => array_values($writers), 'deliveryObservations' => $observations,
            'relatedParts' => $related,
            'recommendation' => $omitted_write ? 'native' : null,
            'recommendationBasis' => $omitted_write ? 'anonymous-browser-write-without-extra-request' : 'inconclusive',
            'reason' => $omitted_write
                ? 'The browser wrote this cookie in an anonymous observation with zero extra initialization requests. No cookie-triggered request is needed for that observed browser creation.' : $reason,
            'limits' => 'This proposal concerns observed cookie creation. It does not verify untested consent states, session forms or server tracking. Native provider and explicitly required application work remain active.');
    }

    /** Grant only one planned URL, a live work owner and a short-lived token. */
    public function cookie_scan_browser_permission(WP_REST_Request $request)
    {
        $id = (string) $request->get_param('jobId');
        if (!preg_match('/\Acs([0-9]+)_[a-f0-9]{32}\z/', $id, $matches)) {
            return new WP_Error('cookie_scan_grant', 'Cookie Scan grant is invalid.', array('status' => 403));
        }
        $owner = (int) $matches[1]; $job = $this->cookie_scan_owned_work($id, $owner);
        $url = (string) $request->get_param('url');
        if (!$job || 'running' !== $job['status'] || !user_can($owner, 'manage_options')
            || !in_array($url, array_column($job['payload']['targets'], 'url'), true)
            || !ultracache_runtime_js_scan_verify_token((string) $request->get_param('token'), $id, $url, $grant, 'cookie-observation')) {
            return new WP_Error('cookie_scan_grant', 'Cookie Scan grant expired, changed or is invalid.', array('status' => 403));
        }
        // REST may clear cookie-auth identity without a REST nonce. Validate the
        // real logged-in cookie without changing WordPress's current user.
        $actual = isset($_COOKIE[LOGGED_IN_COOKIE]) ? (int) wp_validate_auth_cookie(wp_unslash($_COOKIE[LOGGED_IN_COOKIE]), 'logged_in') : 0;
        if ($actual && $actual !== $owner) { return new WP_Error('cookie_scan_owner', 'This session belongs to a different user.', array('status' => 403)); }
        $context = $actual ? 'logged-in' : 'anonymous';
        if ($context !== $request->get_param('context')) {
            return new WP_Error('cookie_scan_context', 'The browser session does not match the selected scan context.', array('status' => 409));
        }
        $this->cookie_scan_browser_authorizations[spl_object_id($request)] = $owner;
        return true;
    }

    /** Preserve request wire bytes: PHP has already URL-decoded and slashed $_COOKIE. */
    private function cookie_scan_request_cookies()
    {
        $cookies = array();
        foreach (ultracache_esi_cookie_wire_pairs((string) ($_SERVER['HTTP_COOKIE'] ?? '')) as $pair) {
            if ($pair[2] && ultracache_cookie_policy_valid_name($pair[0])) {
                if (isset($cookies[$pair[0]]) && $cookies[$pair[0]] !== $pair[1]) {
                    return new WP_Error('cookie_scan_ambiguous_cookie', 'Duplicate browser cookie names have different path or domain values. This source context cannot be represented as a single cookie map.', array('status' => 409));
                }
                $cookies[$pair[0]] = $pair[1];
            }
        }
        return $cookies;
    }

    /** Receive actual browser cookies, including HttpOnly, without exporting values to JS. */
    public function cookie_scan_browser_capture(WP_REST_Request $request)
    {
        $key = spl_object_id($request); $owner = $this->cookie_scan_browser_authorizations[$key] ?? 0;
        unset($this->cookie_scan_browser_authorizations[$key]);
        if (!$owner) { return new WP_Error('cookie_scan_grant', 'A verified Cookie Scan grant is required.', array('status' => 403)); }
        $cookies = $this->cookie_scan_request_cookies();
        if (is_wp_error($cookies)) { return $cookies; }
        $capture = new WP_REST_Request('POST');
        foreach (array('operation' => 'capture', 'jobId' => $request->get_param('jobId'), 'url' => $request->get_param('url'),
            'sampleKey' => $request->get_param('sampleKey'), 'context' => $request->get_param('context'), 'cookies' => $cookies) as $name => $value) {
            $capture->set_param($name, $value);
        }
        $response = $this->cookie_scan_save_for_owner($capture, $owner);
        if ($response instanceof WP_REST_Response) {
            $data = $response->get_data(); unset($data['issuedCookies']); $response->set_data($data);
        }
        return $response;
    }

    /** Redacted site findings for the existing editor; originals stay owner-scoped. */
    public function cookie_scan_latest_findings()
    {
        global $wpdb;
        if (!$this->ensure_runtime_js_diagnostic_queue_table()) { return null; }
        $row = $wpdb->get_row($wpdb->prepare('SELECT job_id,status,payload,result,updated_at FROM %i WHERE scan_type=%s AND (status=%s OR progress_current>0) ORDER BY updated_at DESC,job_id DESC LIMIT 1',
            $this->runtime_js_diagnostic_queue_table_name(), 'cookie-site', 'done'), ARRAY_A);
        if (!$row) { return null; }
        $result = maybe_unserialize($row['result']);
        $payload = maybe_unserialize($row['payload']);
        if (empty($result['findings']) && (!empty($payload['samples']) || !empty($payload['failures']))) {
            $findings = array();
            foreach ($payload['samples'] as $sample) {
                foreach (array_unique(array_merge($sample['cookieNames'], $sample['responseCookieNames'])) as $name) {
                    if (!isset($findings[$name])) { $findings[$name] = array('name' => $name, 'urls' => array(), 'contexts' => array(),
                        'observedVia' => array(), 'observedValueCount' => null, 'comparisons' => array(), 'recommendation' => null,
                        'reason' => 'The scan has not completed. These observations are retained; value cardinality and isolated effects remain inconclusive.'); }
                    $findings[$name]['urls'][$sample['url']] = true; $findings[$name]['contexts'][$sample['context']] = true;
                    $findings[$name]['observedVia'][$sample['stage']] = true;
                }
            }
            foreach ($findings as &$finding) {
                foreach (array('urls', 'contexts', 'observedVia') as $field) { $finding[$field] = array_keys($finding[$field]); }
            }
            unset($finding);
            $result = array('findings' => array_values($findings), 'sampleInventory' => $payload['samples'], 'scope' => 'incomplete-scan',
                'failures' => array_values($payload['failures'] ?? array()));
        }
        // Upgrade derived admin findings from retained compact metadata. Do
        // not re-render pages, read private bodies or change any saved choice.
        if ($row['status'] === 'done' && !empty($payload['samples']) && !empty($result['findings'])) {
            foreach ($result['findings'] as &$finding) {
                if (($finding['issuance']['analysisVersion'] ?? 0) === 1) { continue; }
                $related = $finding['issuance']['relatedParts'] ?? array();
                $finding['issuance'] = $this->cookie_scan_issuance_finding($finding['name'], $payload['samples']);
                $finding['issuance']['relatedParts'] = $related;
            }
            unset($finding);
        }
        return array('id' => $row['job_id'], 'status' => $row['status'], 'updatedAt' => (int) $row['updated_at'], 'result' => is_array($result) ? $result : array(),
            'decisionContext' => $payload['decisionContext'] ?? null,
            'originalsAvailable' => str_starts_with($row['job_id'], 'cs' . get_current_user_id() . '_'));
    }

    private function cookie_scan_work_response(array $job, array $extra = array())
    {
        $payload = $job['payload'];
        $response = new WP_REST_Response(array_merge(array('success' => true, 'work' => array(
            'id' => $job['id'], 'status' => $job['status'], 'message' => $job['message'],
            'createdAt' => $job['createdAt'], 'updatedAt' => $job['updatedAt'],
            'targets' => $payload['targets'], 'policyDigest' => $payload['policyDigest'],
            'catalogueVersion' => $payload['catalogueVersion'],
            'samples' => $payload['samples'] ?? array(), 'analyses' => $payload['analyses'] ?? array(),
            'findings' => $job['result']['findings'] ?? array(),
            'failures' => array_values($payload['failures'] ?? array()),
            'lastFailure' => $payload['lastFailure'] ?? null)), $extra), 200);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    private function cookie_scan_owned_work($id, $owner = null)
    {
        $owner = null === $owner ? get_current_user_id() : $owner;
        $prefix = 'cs' . $owner . '_';
        if (!is_string($id) || !str_starts_with($id, $prefix) || !preg_match('/\Acs[0-9]+_[a-f0-9]{32}\z/', $id)) { return null; }
        $this->runtime_js_diagnostic_queue_delete_cache($id);
        $job = $this->runtime_js_diagnostic_queue_get_job($id);
        return is_array($job) && 'cookie-site' === $job['scanType']
            && $owner === ($job['payload']['owner'] ?? 0) ? $job : null;
    }

    public function cookie_scan_work_read(WP_REST_Request $request)
    {
        $job = $this->cookie_scan_owned_work($request->get_param('jobId'));
        if (!$job) { return new WP_Error('cookie_scan_not_found', 'Cookie Scan work was not found.', array('status' => 404)); }
        $sample_id = (string) $request->get_param('sampleId');
        if ('' !== $sample_id) {
            $sample = $this->runtime_js_diagnostic_queue_get_job($sample_id);
            if (!$sample || 'cookie-sample' !== $sample['scanType'] || ($sample['payload']['parentId'] ?? '') !== $job['id']) {
                return new WP_Error('cookie_scan_sample_not_found', 'Cookie Scan sample was not found.', array('status' => 404));
            }
            // Only an explicit same-owner sample read returns the original body.
            return $this->cookie_scan_work_response($job, array('sample' => $sample['payload']));
        }
        return $this->cookie_scan_work_response($job);
    }

    public function cookie_scan_work_save(WP_REST_Request $request)
    {
        return $this->cookie_scan_save_for_owner($request, get_current_user_id());
    }

    private function cookie_scan_save_for_owner(WP_REST_Request $request, $owner)
    {
        $operation = (string) $request->get_param('operation');
        if ('start' === $operation) {
            $plan = $this->cookie_scan_targets($request)->get_data();
            $id = 'cs' . $owner . '_' . sprintf('%016x', (int) (microtime(true) * 1000000)) . bin2hex(random_bytes(8));
            $job = $this->runtime_js_diagnostic_queue_insert_job(array('job_id' => $id, 'scan_type' => 'cookie-site',
                'scan_id' => $id, 'status' => 'running', 'target_url' => home_url('/'), 'progress_current' => 0,
                'message' => 'Cookie Scan plan selected. Browser discovery and independent renders have not completed.',
                'payload' => array('owner' => $owner, 'targets' => $plan['targets'],
                    'policyDigest' => $plan['policyDigest'], 'catalogueVersion' => $plan['catalogueVersion'],
                    'decisionContext' => Ultra_Cache_Cookie_Policy_Editor::decision_context(Ultra_Cache_WP::get_dashboard_settings()), 'samples' => array())));
            return $job ? $this->cookie_scan_work_response($job)
                : new WP_Error('cookie_scan_storage', 'Cookie Scan work could not be stored.', array('status' => 500));
        }
        $job = $this->cookie_scan_owned_work($request->get_param('jobId'), $owner);
        if (!$job) { return new WP_Error('cookie_scan_not_found', 'Cookie Scan work was not found.', array('status' => 404)); }
        if ('grant' === $operation) {
            $url = (string) $request->get_param('url');
            if ('running' !== $job['status'] || !in_array($url, array_column($job['payload']['targets'], 'url'), true)) {
                return new WP_Error('cookie_scan_grant', 'Choose a planned URL from active work.', array('status' => 409));
            }
            return $this->cookie_scan_work_response($job, array('browserToken' => ultracache_runtime_js_scan_mint_token($job['id'], $url, 'manual', 'cookie-observation'),
                'browserEndpoint' => rest_url('ultracache/v1/cookie-scan/browser')));
        }
        if (in_array($operation, array('analyse', 'finish'), true)) { return $this->cookie_scan_analyse_work($job, $request); }
        if ('cancel' === $operation) {
            $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'cancelled',
                'scan_id' => $job['id'], 'finished_at' => time(), 'message' => 'Cookie Scan cancelled. Completed evidence is retained; policy was not changed.'),
                array('status' => $job['status'], 'scan_id' => $job['scanId']));
            return $saved ? $this->cookie_scan_work_response($saved)
                : new WP_Error('cookie_scan_changed', 'Cookie Scan state changed; reload its current progress.', array('status' => 409));
        }
        if (!in_array($operation, array('capture', 'observe', 'fail'), true)) { return new WP_Error('cookie_scan_operation', 'Unknown Cookie Scan operation.', array('status' => 400)); }
        if ('running' !== $job['status']) { return new WP_Error('cookie_scan_inactive', 'Cookie Scan is not ready for another capture.', array('status' => 409)); }
        if (!hash_equals($job['payload']['policyDigest'], Ultra_Cache_WP::get_settings()['cookie_policy_digest'])) {
            return new WP_Error('cookie_scan_policy_changed', 'The cookie policy changed after this scan started. Start a new scan for comparable evidence.', array('status' => 409));
        }
        $url = (string) $request->get_param('url');
        $key = (string) $request->get_param('sampleKey');
        $context = (string) $request->get_param('context');
        $stage = 'observe' === $operation ? (string) ($request->get_param('stage') ?: 'browser-dom') : 'source';
        if (!in_array($stage, array('source', 'browser-dom', 'delivered-html'), true)) {
            return new WP_Error('cookie_scan_stage', 'Unknown Cookie Scan evidence stage.', array('status' => 400));
        }
        $cookies = 'fail' === $operation ? array() : $request->get_param('cookies');
        if ('capture' === $operation && 'logged-in' === $context && is_array($cookies)) {
            // The selected logged-in source uses the administrator's actual
            // request session. HttpOnly credentials never need to enter JS.
            $session_cookies = $this->cookie_scan_request_cookies();
            if (is_wp_error($session_cookies)) { return $session_cookies; }
            $cookies = array_merge($session_cookies, $cookies);
        }
        if (!in_array($url, array_column($job['payload']['targets'], 'url'), true)
            || !preg_match('/\A[a-zA-Z0-9_.:-]{1,80}\z/', $key)
            || !in_array($context, array('anonymous', 'logged-in'), true) || !is_array($cookies)) {
            return new WP_Error('cookie_scan_capture', 'Choose a planned URL, valid sample identity, context and cookie map.', array('status' => 400));
        }
        $fingerprints = array();
        foreach ($cookies as $name => $value) {
            if (!is_string($name) || !ultracache_cookie_policy_valid_name($name) || !is_string($value)) {
                return new WP_Error('cookie_scan_capture', 'Cookie names and values must be valid strings.', array('status' => 400));
            }
            $fingerprints[$name] = wp_hash($value, 'auth');
        }
        ksort($fingerprints, SORT_STRING);
        $sample_id = 'cc' . $owner . '_' . sha1($job['id'] . '|' . $key);
        $prior = 'fail' === $operation ? null : $this->runtime_js_diagnostic_queue_get_job($sample_id);
        if ($prior) {
            if ('cookie-sample' !== $prior['scanType'] || ($prior['payload']['parentId'] ?? '') !== $job['id']
                || ($prior['payload']['url'] ?? '') !== $url || ($prior['payload']['context'] ?? '') !== $context
                || ($prior['payload']['stage'] ?? 'source') !== $stage
                || ($prior['payload']['cookieFingerprints'] ?? array()) !== $fingerprints) {
                return new WP_Error('cookie_scan_sample_conflict', 'This sample identity already describes different inputs.', array('status' => 409));
            }
            return $this->cookie_scan_work_response($job, array('reusedCase' => true, 'sampleId' => $sample_id));
        }
        // Existing SQL status compare-and-swap owns each step. Cancellation can
        // retire an in-flight capture without that old request resurrecting it.
        $claim_id = 'csc_' . bin2hex(random_bytes(16));
        $claimed = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'capturing', 'scan_id' => $claim_id,
            'message' => 'Collecting an independent WordPress source render.'), array('status' => 'running', 'scan_id' => $job['scanId']));
        if (!$claimed) { return new WP_Error('cookie_scan_busy', 'Another Cookie Scan step owns this work.', array('status' => 409)); }
        $sample = null;
        try {
            if ('fail' === $operation) {
                $message = sanitize_text_field((string) $request->get_param('observationNote'));
                if ('' === $message) { throw new RuntimeException('The incomplete target needs an explicit reason.'); }
                $payload = $job['payload'];
                $payload['failures'][hash('sha256', $url . '|' . $context)] = array('url' => $url, 'context' => $context, 'sampleKey' => $key, 'message' => $message);
                $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'running', 'scan_id' => $job['id'], 'payload' => $payload,
                    'progress_current' => max(1, min(99, count($payload['samples']))), 'message' => 'An incomplete target was recorded. Other selected targets may continue.'),
                    array('status' => 'capturing', 'scan_id' => $claim_id));
                if (!$saved) { throw new RuntimeException('Cookie Scan changed while recording the incomplete target.'); }
                return $this->cookie_scan_work_response($saved);
            }
            if ('observe' === $operation) {
                $html = $request->get_param('html');
                if (!is_string($html) || '' === $html) { throw new RuntimeException('The complete browser DOM sample is required.'); }
                $delivery_evidence = $this->cookie_scan_delivery_evidence($request->get_param('deliveryEvidence'));
                if (is_wp_error($delivery_evidence)) { throw new RuntimeException($delivery_evidence->get_error_message()); }
                $captured = array('success' => true, 'html' => $html, 'responseCookies' => array(),
                    'sourceRender' => array('stage' => $stage, 'independent' => false, 'context' => $context,
                        'cookieDelivery' => $delivery_evidence,
                        'processingState' => sanitize_text_field((string) $request->get_param('processingState')),
                        'observationNote' => sanitize_text_field((string) $request->get_param('observationNote')),
                        'contextVerification' => 'reported-by-administrator-browser'));
            } else {
                $captured = Ultra_Cache_Engine::get_instance()->capture_cookie_scan_source($url, $cookies);
            }
            if (empty($captured['success'])) { throw new RuntimeException($captured['message'] ?? 'Source render failed.'); }
            if ($context !== ($captured['sourceRender']['context'] ?? '')) {
                throw new RuntimeException('WordPress resolved a different login context. This sample cannot represent the requested state.');
            }
            $response_names = array_values(array_unique(array_column($captured['responseCookies'], 'name')));
            $summary = array('id' => $sample_id, 'key' => $key, 'url' => $url, 'context' => $context,
                'stage' => $captured['sourceRender']['stage'],
                'cookieNames' => array_keys($fingerprints), 'responseCookieNames' => $response_names,
                'bytes' => strlen($captured['html']), 'bodyHash' => hash('sha256', $captured['html']),
                'sourceRender' => $captured['sourceRender']);
            $sample = $this->runtime_js_diagnostic_queue_insert_job(array('job_id' => $sample_id, 'scan_type' => 'cookie-sample',
                'scan_id' => $job['id'], 'status' => 'done', 'target_url' => $url, 'scan_context' => $context,
                'progress_current' => 100, 'finished_at' => time(), 'message' => 'Original independent source sample retained.',
                'payload' => array_merge($summary, array('parentId' => $job['id'], 'cookieFingerprints' => $fingerprints,
                    'responseCookieFingerprints' => array_column(array_map(static fn($cookie) => array('name' => $cookie['name'],
                        'fingerprint' => wp_hash((string) $cookie['value'], 'auth')), $captured['responseCookies']), 'fingerprint', 'name'),
                    'html' => $captured['html']))));
            if (!$sample) { throw new RuntimeException('The original Cookie Scan sample could not be retained.'); }
            $payload = $job['payload']; $payload['samples'][] = $summary; unset($payload['lastFailure']);
            $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'running', 'scan_id' => $job['id'], 'payload' => $payload,
                'progress_current' => min(99, count($payload['samples'])),
                'message' => 'Source sample retained. Browser and comparison work may remain.'), array('status' => 'capturing', 'scan_id' => $claim_id));
            if (!$saved) { throw new RuntimeException('Cookie Scan was cancelled or changed while the source render was running.'); }
            // Issued values are returned only to this explicit administrator
            // operation, never persisted in the work summary or logged.
            return $this->cookie_scan_work_response($saved, array('sampleId' => $sample_id,
                'issuedCookies' => $captured['responseCookies'], 'reusedCase' => false));
        } catch (Throwable $error) {
            if ($sample) { $this->runtime_js_diagnostic_queue_delete_job($sample_id); }
            $payload = $job['payload']; $payload['lastFailure'] = $error->getMessage();
            $payload['failures'][hash('sha256', $url . '|' . $context)] = array('url' => $url, 'context' => $context, 'sampleKey' => $key, 'message' => $error->getMessage());
            $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'running', 'scan_id' => $job['id'], 'payload' => $payload,
                'progress_current' => max(1, min(99, count($payload['samples']))),
                'message' => 'Cookie Scan capture needs attention; no policy was changed.'), array('status' => 'capturing', 'scan_id' => $claim_id));
            return new WP_Error('cookie_scan_capture_failed', $error->getMessage(), array('status' => 409));
        }
    }

    /** Analyse retained sources in URL/context-sized steps, never anonymous vs authenticated. */
    private function cookie_scan_analyse_work(array $job, WP_REST_Request $request)
    {
        if ('running' !== $job['status']) { return new WP_Error('cookie_scan_inactive', 'Cookie Scan is not ready for analysis.', array('status' => 409)); }
        $operation = (string) $request->get_param('operation');
        $url = (string) $request->get_param('url'); $context = (string) $request->get_param('context');
        if ('analyse' === $operation && (!in_array($url, array_column($job['payload']['targets'], 'url'), true)
            || !in_array($context, array('anonymous', 'logged-in'), true))) {
            return new WP_Error('cookie_scan_analysis', 'Choose a planned URL and context.', array('status' => 400));
        }
        if (!hash_equals($job['payload']['policyDigest'], Ultra_Cache_WP::get_settings()['cookie_policy_digest'])) {
            return new WP_Error('cookie_scan_policy_changed', 'The cookie policy changed during this scan. Start a new scan.', array('status' => 409));
        }
        $claim = 'csa_' . bin2hex(random_bytes(16));
        if (!$this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'analysing', 'scan_id' => $claim),
            array('status' => 'running', 'scan_id' => $job['scanId']))) {
            return new WP_Error('cookie_scan_busy', 'Another step owns this Cookie Scan.', array('status' => 409));
        }
        $payload = $job['payload'];
        try {
            $samples = array();
            foreach ($payload['samples'] as $summary) {
                if ('analyse' === $operation && ('source' !== $summary['stage'] || $url !== $summary['url'] || $context !== $summary['context'])) { continue; }
                // Finish needs compact metadata only. Do not accumulate all page
                // bodies in either this array or the request's object cache.
                $stored = $this->runtime_js_diagnostic_queue_get_job($summary['id'], false);
                if (!$stored || ($stored['payload']['parentId'] ?? '') !== $job['id']) { throw new RuntimeException('An original Cookie Scan sample is missing.'); }
                $sample = $stored['payload']; if ('finish' === $operation) { unset($sample['html']); }
                $samples[] = $sample;
            }
            $analyses = $payload['analyses'] ?? array();
            if ('analyse' === $operation) {
                $groups = array();
                foreach ($samples as $sample) {
                    if ('source' !== $sample['stage'] || $url !== $sample['url'] || $context !== $sample['context']) { continue; }
                    $identity = hash('sha256', serialize(array($sample['cookieFingerprints'], $sample['sourceRender']['requestConditions'] ?? array())));
                    $groups[$identity][] = $sample;
                }
                $groups = array_values($groups); $comparisons = array(); $base = $groups[0] ?? array();
                foreach (array_slice($groups, 1) as $candidate) {
                    $changed = array();
                    foreach (array_unique(array_merge(array_keys($base[0]['cookieFingerprints']), array_keys($candidate[0]['cookieFingerprints']))) as $name) {
                        if (($base[0]['cookieFingerprints'][$name] ?? null) !== ($candidate[0]['cookieFingerprints'][$name] ?? null)) { $changed[] = $name; }
                    }
                    $assessment = Ultra_Cache_Cookie_Scan_Comparison::assess(array_column($base, 'html'), array_column($candidate, 'html'));
                    $conditions_match = ($base[0]['sourceRender']['requestConditions'] ?? array()) === ($candidate[0]['sourceRender']['requestConditions'] ?? array());
                    $comparisons[] = array('changedCookies' => $changed, 'baselineIds' => array_column($base, 'id'),
                        'candidateIds' => array_column($candidate, 'id'), 'assessment' => $assessment,
                        'attribution' => !$conditions_match ? 'different-request-conditions' : (count($changed) === 1 ? 'single-observed-cookie' : 'correlated-cookie-group'));
                }
                $analyses[hash('sha256', $url . '|' . $context)] = array('url' => $url, 'context' => $context,
                    'stage' => 'source', 'stateCount' => count($groups), 'comparisons' => $comparisons,
                    'coverage' => count($groups) < 2 ? 'No alternate observed cookie state; effect remains inconclusive.'
                        : 'Finite observed states only. Other consent, application and session states may remain untested.');
                $payload['analyses'] = $analyses;
            }
            $result = array();
            if ('finish' === $operation) {
                $part_dependencies = $this->part_scan_cookie_dependencies();
                $findings = array();
                foreach ($samples as $sample) {
                    foreach (array('cookieFingerprints' => 'request', 'responseCookieFingerprints' => 'http-response') as $field => $via) {
                        foreach ($sample[$field] ?? array() as $name => $fingerprint) {
                            if (!isset($findings[$name])) { $findings[$name] = array('name' => $name, 'urls' => array(), 'contexts' => array(),
                                'observedVia' => array(), 'valueSet' => array(), 'comparisons' => array(), 'recommendation' => null); }
                            $findings[$name]['urls'][$sample['url']] = true;
                            $findings[$name]['contexts'][$sample['context']] = true;
                            $findings[$name]['observedVia']['browser-dom' === $sample['stage'] ? 'browser-visible' : $via] = true;
                            $findings[$name]['valueSet'][$fingerprint] = true;
                        }
                    }
                    foreach ($sample['sourceRender']['cookieDelivery']['browserWrites'] ?? array() as $write) {
                        $name = $write['name'];
                        if (!isset($findings[$name])) { $findings[$name] = array('name' => $name, 'urls' => array(), 'contexts' => array(),
                            'observedVia' => array(), 'valueSet' => array(), 'comparisons' => array(), 'recommendation' => null); }
                        $findings[$name]['urls'][$sample['url']] = true;
                        $findings[$name]['contexts'][$sample['context']] = true;
                        $findings[$name]['observedVia']['browser-write'] = true;
                    }
                }
                foreach ($analyses as $analysis) {
                    foreach ($analysis['comparisons'] as $comparison) {
                        foreach ($comparison['changedCookies'] as $name) {
                            if (!isset($findings[$name])) { continue; }
                            $findings[$name]['comparisons'][] = array('url' => $analysis['url'], 'context' => $analysis['context']) + $comparison;
                        }
                    }
                }
                foreach ($findings as &$finding) {
                    $finding['urls'] = array_keys($finding['urls']); $finding['contexts'] = array_keys($finding['contexts']);
                    $finding['observedVia'] = array_keys($finding['observedVia']);
                    $finding['observedValueCount'] = count($finding['valueSet']); unset($finding['valueSet']);
                    $proposal = Ultra_Cache_Cookie_Scan_Comparison::propose($finding['comparisons'],
                        ultracache_cookie_policy_for_name($finding['name']));
                    $finding['recommendation'] = $proposal['recommendation'];
                    $finding['reason'] = $proposal['reason'];
                    $finding['issuance'] = $this->cookie_scan_issuance_finding($finding['name'], $samples, $part_dependencies);
                }
                unset($finding); ksort($findings, SORT_STRING);
                $result = array('findings' => array_values($findings), 'scope' => 'finite-observed-states',
                    'failures' => array_values($payload['failures'] ?? array()),
                    'sampleInventory' => $payload['samples'], 'policyDigest' => $payload['policyDigest'], 'catalogueVersion' => $payload['catalogueVersion'],
                    'sourceSamples' => count(array_filter($samples, static fn($sample) => 'source' === $sample['stage'])),
                    'browserSamples' => count(array_filter($samples, static fn($sample) => 'browser-dom' === $sample['stage'])),
                    'deliveredHtmlSamples' => count(array_filter($samples, static fn($sample) => 'delivered-html' === $sample['stage'])),
                    'analysedUrlContexts' => count($analyses), 'policyChanged' => false);
            }
            $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'finish' === $operation ? 'done' : 'running',
                'scan_id' => $job['id'], 'payload' => $payload, 'result' => $result,
                'finished_at' => 'finish' === $operation ? time() : 0,
                'progress_current' => 'finish' === $operation ? 100 : min(99, count($payload['samples'])),
                'message' => 'finish' === $operation ? 'Cookie Scan ended. Review findings and unresolved evidence; no policy was applied.' : 'Source comparison retained.'),
                array('status' => 'analysing', 'scan_id' => $claim));
            if (!$saved) { throw new RuntimeException('Cookie Scan changed while analysis was running.'); }
            return $this->cookie_scan_work_response($saved);
        } catch (Throwable $error) {
            $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'running', 'scan_id' => $job['id']), array('status' => 'analysing', 'scan_id' => $claim));
            return new WP_Error('cookie_scan_analysis_failed', $error->getMessage(), array('status' => 409));
        }
    }

    /** Resolve the representative URLs once; subsequent passes use the saved plan. */
    public function cookie_scan_targets(WP_REST_Request $request)
    {
        $existing = $this->runtime_js_scan_targets($request)->get_data();
        $targets = (array) ($existing['targets'] ?? array());
        $seen = array_fill_keys(array_column($targets, 'url'), true);
        $add = static function ($role, $label, $url, $object_id = 0) use (&$targets, &$seen) {
            if (is_wp_error($url)) { return; }
            $url = ultracache_runtime_js_scan_normalize_target_url((string) $url);
            if ('' === $url) { return; }
            if (isset($seen[$url])) {
                // The ordinary product sample can already be this variable
                // product. Keep one URL while retaining its variation coverage.
                if ('variable-product' === $role) {
                    foreach ($targets as $index => $target) {
                        if ($target['url'] === $url) { $targets[$index] = array('role' => $role, 'label' => $label, 'url' => $url, 'objectId' => (int) $object_id); break; }
                    }
                }
                return;
            }
            $seen[$url] = true;
            $targets[] = array('role' => $role, 'label' => $label, 'url' => $url, 'objectId' => (int) $object_id);
        };
        $sample_post = static function ($type, array $extra = array()) {
            $ids = get_posts(array_merge(array('post_type' => $type, 'post_status' => 'publish',
                'posts_per_page' => 1, 'orderby' => 'rand', 'fields' => 'ids', 'no_found_rows' => true,
                'suppress_filters' => false, 'has_password' => false), $extra));
            return (int) ($ids[0] ?? 0);
        };
        $sample_term = static function ($taxonomy) {
            $total = wp_count_terms(array('taxonomy' => $taxonomy, 'hide_empty' => true, 'hierarchical' => false));
            if (is_wp_error($total) || (int) $total < 1) { return null; }
            $terms = get_terms(array('taxonomy' => $taxonomy, 'hide_empty' => true, 'hierarchical' => false, 'number' => 1,
                'orderby' => 'term_id', 'order' => 'ASC', 'offset' => wp_rand(0, (int) $total - 1)));
            return is_wp_error($terms) ? null : ($terms[0] ?? null);
        };
        $post_id = $sample_post('post');
        if ($post_id) { $add('post', __('Random published post', 'ultracache'), get_permalink($post_id), $post_id); }
        $term = $sample_term('category');
        if ($term) { $add('category', __('Post category', 'ultracache'), get_term_link($term), $term->term_id); }
        foreach (get_post_types(array('public' => true, '_builtin' => false), 'objects') as $type) {
            if ('product' === $type->name || empty($type->publicly_queryable)) { continue; }
            $id = $sample_post($type->name);
            if (!$id) { continue; }
            $add('custom-post', $type->labels->singular_name, get_permalink($id), $id);
            if ($type->has_archive) { $add('custom-archive', $type->labels->name, get_post_type_archive_link($type->name)); }
            break;
        }
        if (!empty($existing['woocommerce'])) {
            $term = $sample_term('product_cat');
            if ($term) { $add('product-category', __('Product category', 'ultracache'), get_term_link($term), $term->term_id); }
            $id = $sample_post('product', array('tax_query' => array(array('taxonomy' => 'product_type', 'field' => 'slug', 'terms' => 'variable'))));
            if ($id) { $add('variable-product', __('Variable product', 'ultracache'), get_permalink($id), $id); }
        }
        return new WP_REST_Response(array('success' => true, 'targets' => $targets,
            'targetCount' => count($targets), 'woocommerce' => !empty($existing['woocommerce']),
            'catalogueVersion' => ultracache_cookie_policy_catalogue()['version'],
            'policyDigest' => Ultra_Cache_WP::get_settings()['cookie_policy_digest'],
            'message' => __('Sample URLs are selected once per scan. Repeated and changed-cookie renders use these same URLs.', 'ultracache')), 200);
    }
}
