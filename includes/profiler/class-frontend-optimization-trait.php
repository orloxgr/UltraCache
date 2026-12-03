<?php
/** Frontend comparisons reuse the part analysis job, preview claim and settings owner. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Frontend_Optimization_Trait
{
    /** The native Critical CSS validator supplies this already validated record. */
    public function stage_frontend_critical_candidate(WP_REST_Request $request, array $candidate)
    {
        $job = $this->part_scan_job((string) $request->get_param('comparisonJobId'));
        $pending = $job['result']['measurementPending'] ?? null;
        $claim = (string) $request->get_param('comparisonMeasurementId');
        if (!$job || !$pending || ($pending['kind'] ?? '') !== 'frontend' || ($pending['mode'] ?? '') !== 'critical-async'
            || ($pending['phase'] ?? '') !== 'extracting' || !hash_equals($pending['id'], $claim)) {
            return new WP_Error('frontend_critical_claim', 'This Critical CSS comparison was cancelled or replaced. The saved draft was retained.', array('status' => 409));
        }
        $settings = Ultra_Cache_WP::get_dashboard_settings();
        if (!hash_equals($pending['settings'], Ultra_Cache_WP::get_frontend_settings_identity($settings))
            || !hash_equals($pending['context'], $this->frontend_optimization_context($settings))
            || !hash_equals($pending['criticalRevision'], $this->frontend_optimization_critical_revision())) {
            return new WP_Error('frontend_critical_changed', 'Settings or the saved Critical CSS draft changed. The saved draft was retained.', array('status' => 409));
        }
        if (!in_array($candidate['report']['scriptRelease'] ?? '', array('complete', 'not-used'), true)
            || !empty($candidate['report']['continuingApplicationRequests']) || (empty($candidate['eligible']) && empty($candidate['runtime']))) {
            $reason=($candidate['report']['scriptRelease']??'')==='interaction-pending'
                ? 'JavaScript is waiting for interaction. Full CSS kept its normal delivery.'
                : (!empty($candidate['report']['continuingApplicationRequests']) ? 'Live application updates prevented a completed CSS capture. Full CSS was retained.'
                    : 'No stylesheet required asynchronous delivery. Full CSS was retained.');
            $result=$job['result'];unset($result['measurementPending']);
            $result['frontendOptimization']['status']='ready';$result['frontendOptimization']['message']=$reason;
            $result['frontendOptimization']['comparisons']['critical-async']=array('status'=>'unavailable','winner'=>null,'reason'=>$reason);
            $saved=$this->frontend_optimization_save_job($job,$result);
            return is_wp_error($saved)?$saved:$this->frontend_optimization_reply($saved);
        }
        // Keep the large draft out of the claim read on each cache HIT. This
        // is a child record in the same diagnostic queue, not another store.
        $candidate_id = 'fc' . get_current_user_id() . '_' . $pending['id'];
        $child = $this->runtime_js_diagnostic_queue_insert_job(array('job_id' => $candidate_id,
            'scan_type' => 'frontend-critical', 'scan_id' => $candidate_id, 'status' => 'done', 'target_url' => $pending['url'],
            'payload' => array('owner' => get_current_user_id(), 'parentId' => $job['id'], 'claim' => $pending['id'], 'role' => 'candidate'),
            'result' => array('candidate' => $candidate, 'revision' => hash('sha256',serialize(wp_json_encode($candidate)))),
            'message' => 'Critical CSS staged for an isolated frontend comparison.'));
        if (!$child) { return new WP_Error('frontend_critical_stage', 'The comparison draft could not be saved.', array('status' => 500)); }
        $pending['stagedCriticalId'] = $candidate_id; $pending['stagedCriticalRevision'] = $child['result']['revision']; $pending['phase'] = 'measuring';
        $result = $job['result']; $result['measurementPending'] = $pending;
        $saved = $this->frontend_optimization_save_job($job, $result);
        return is_wp_error($saved) ? $saved : $this->frontend_optimization_reply($saved,
            array_intersect_key($pending, array_flip(array('id', 'kind', 'mode', 'url', 'previewUrl', 'stagedCriticalId'))));
    }

    /** Loaded lazily by Critical CSS generation, never by an ordinary HIT claim check. */
    public function frontend_staged_critical_candidate(array $context)
    {
        $pending = $this->part_measurement_preview_context($context);
        $id = $pending['stagedCriticalId'] ?? '';
        $job = $id ? $this->runtime_js_diagnostic_queue_get_job($id, false) : null;
        return $job && $job['scanType'] === 'frontend-critical' && $job['status'] === 'done'
            && ($job['payload']['owner'] ?? null) === ($pending['owner'] ?? null)
            && ($job['payload']['role'] ?? '') === 'candidate'
            && ($job['payload']['parentId'] ?? '') === $context['job'] && ($job['payload']['claim'] ?? '') === $context['claim']
            && hash_equals((string)($pending['stagedCriticalRevision'] ?? ''),(string)($job['result']['revision'] ?? ''))
            && hash_equals((string)($job['result']['revision']??''),hash('sha256',serialize(wp_json_encode($job['result']['candidate']??null))))
            ? ($job['result']['candidate'] ?? null) : null;
    }

    private function frontend_critical_record($id, $parent_id, $role, $claim = null)
    {
        $child=is_string($id) ? $this->runtime_js_diagnostic_queue_get_job($id,false) : null;
        if (!$child || $child['scanType']!=='frontend-critical' || $child['status']!=='done'
            || ($child['payload']['owner']??null)!==get_current_user_id() || ($child['payload']['parentId']??'')!==$parent_id
            || ($child['payload']['role']??'')!==$role || (null!==$claim && ($child['payload']['claim']??'')!==$claim)) {
            return new WP_Error('frontend_critical_missing','The comparison draft or its restoration snapshot is unavailable. Current settings were retained.',array('status'=>409));
        }
        $result=$child['result'];
        $record='candidate'===$role?wp_json_encode($result['candidate']??null):($result['record']??null);
        if (!hash_equals((string)($result['revision']??''),hash('sha256',serialize($record)))) {
            return new WP_Error('frontend_critical_integrity','The retained Critical CSS comparison record changed. Current settings were retained.',array('status'=>409));
        }
        return $result;
    }

    private function frontend_critical_snapshot($parent_id,$claim)
    {
        $record=get_option(Ultra_Cache_Critical_CSS::OPTION,null);$id='fb'.get_current_user_id().'_'.$claim;
        if (null!==$record && (!is_string($record) || !isset(json_decode($record,true)['parts']))) {
            return new WP_Error('frontend_critical_snapshot','The saved Critical CSS draft could not be retained for restoration. Regenerate it before comparing settings.',array('status'=>409));
        }
        $child=$this->runtime_js_diagnostic_queue_insert_job(array('job_id'=>$id,'scan_type'=>'frontend-critical','scan_id'=>$id,
            'status'=>'done','target_url'=>home_url('/'),'message'=>'Previous Critical CSS draft for comparison restoration.',
            'payload'=>array('owner'=>get_current_user_id(),'parentId'=>$parent_id,'claim'=>$claim,'role'=>'previous'),
            'result'=>array('record'=>$record,'revision'=>hash('sha256',serialize($record)))));
        return $child ? array('id'=>$id,'revision'=>$child['result']['revision'])
            : new WP_Error('frontend_critical_snapshot','The previous Critical CSS draft could not be retained. Settings were not changed.',array('status'=>500));
    }

    private function frontend_critical_refresh()
    {
        try { $success=Ultra_Cache_Engine::get_instance()->purge_page_cache_url_only(home_url('/'),'critical-css-refresh'); }
        catch (Throwable $error) { return new WP_Error('frontend_critical_refresh',$error->getMessage(),array('status'=>500)); }
        return $success ? true : new WP_Error('frontend_critical_refresh',
            'The Critical CSS draft was saved, but the homepage cache could not be cleared. Check the accompanying cache error.',array('status'=>500));
    }

    private function frontend_optimization_keys()
    {
        return array('cssMinificationEnabled', 'homepageCssBundleEnabled', 'fontMixCssBundleEnabled',
            'leftoverCssBundleEnabled', 'criticalCssEnabled', 'criticalCssAsyncEnabled', 'asyncCssEnabled',
            'asyncExternalCssEnabled', 'asyncConsentCssAutoEnabled', 'aggressiveAsyncCssEnabled', 'mainThreadReliefEnabled');
    }

    private function frontend_optimization_critical_revision()
    {
        return hash('sha256', serialize(get_option(Ultra_Cache_Critical_CSS::OPTION, null)));
    }

    private function frontend_optimization_context(array $settings)
    {
        $other = $settings;
        foreach ($this->frontend_optimization_keys() as $key) { unset($other[$key]); }
        return hash('sha256', Ultra_Cache_WP::get_frontend_settings_identity($other)
            . Ultra_Cache_Cookie_Policy_Editor::decision_context($settings));
    }

    private function frontend_optimization_profiles(array $settings)
    {
        $profiles = array('baseline' => array('label' => 'Current settings', 'patch' => array()));
        if (empty($settings['cssMinificationEnabled'])) {
            $profiles['css-minification'] = array('label' => 'CSS minification', 'patch' => array('cssMinificationEnabled' => true));
        }
        $native = array_fill_keys(array('homepageCssBundleEnabled', 'fontMixCssBundleEnabled', 'leftoverCssBundleEnabled',
            'criticalCssEnabled', 'criticalCssAsyncEnabled', 'asyncCssEnabled', 'asyncExternalCssEnabled',
            'asyncConsentCssAutoEnabled', 'aggressiveAsyncCssEnabled'), false);
        if (array_filter(array_intersect_key($settings, $native))) {
            $profiles['native-css'] = array('label' => 'Native CSS delivery', 'patch' => $native);
        }
        $profiles['critical-async'] = array('label' => 'Fresh Critical CSS and async remainder', 'generateCritical'=>true,
            'patch' => array('criticalCssEnabled' => true, 'criticalCssAsyncEnabled' => true));
        if (empty($settings['mainThreadReliefEnabled']) && in_array($settings['javascriptStrategy'] ?? 'off', array('defer', 'delay'), true)) {
            $profiles['main-thread-relief'] = array('label' => 'Main Thread Relief', 'patch' => array('mainThreadReliefEnabled' => true));
        }
        return $profiles;
    }

    private function frontend_optimization_public_state(array $state)
    {
        $can_restore = !empty($state['lastApplied'])
            && hash_equals((string) $state['lastApplied']['settings'], Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings()))
            && hash_equals((string) ($state['criticalRevision'] ?? ''), $this->frontend_optimization_critical_revision());
        return array_intersect_key($state, array_flip(array('status', 'context', 'cycles', 'comparisons', 'baselineFrom', 'applied', 'message')))
            + array('canRollback' => $can_restore);
    }

    private function frontend_optimization_fingerprint(array $settings)
    {
        return hash('sha256', Ultra_Cache_WP::get_frontend_settings_identity($settings)
            . $this->frontend_optimization_critical_revision() . Ultra_Cache_Cookie_Policy_Editor::decision_context($settings));
    }

    private function frontend_optimization_save_job(array $job, array $result)
    {
        global $wpdb;
        $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('result' => $result, 'scan_id' => 'fo_' . bin2hex(random_bytes(16))),
            array('status' => 'done', 'scan_id' => $job['scanId']));
        if (!$saved && '' !== (string) $wpdb->last_error) {
            return new WP_Error('frontend_optimization_save', 'The comparison checkpoint could not be saved. ' . $wpdb->last_error, array('status' => 500));
        }
        return $saved ?: new WP_Error('frontend_optimization_conflict', 'The comparison changed. Read its current state before continuing.', array('status' => 409));
    }

    private function frontend_optimization_reply(array $job, $measurement = null)
    {
        $profiles=$this->frontend_optimization_profiles(Ultra_Cache_WP::get_dashboard_settings());
        if (!in_array(home_url('/'),array_column($job['payload']['targets'],'url'),true)) { unset($profiles['critical-async']); }
        return new WP_REST_Response(array('success' => true,
            'tuning' => $this->frontend_optimization_public_state($job['result']['frontendOptimization'] ?? array()),
            'measurement' => $measurement, 'settingKeys'=>$this->frontend_optimization_keys(), 'profiles'=>$profiles), 200);
    }

    private function frontend_optimization_visits($visits)
    {
        $clean = $this->part_measurement_visits($visits);
        if (is_wp_error($clean)) { return $clean; }
        foreach ($visits as $index => $visit) {
            $layout_hash = $visit['layoutHash'] ?? '';
            if (!is_string($layout_hash) || ('' !== $layout_hash && !preg_match('/\A[a-f0-9]{64}\z/D', $layout_hash))
                || (!empty($clean[$index]['complete']) && '' === $layout_hash)) {
                return new WP_Error('frontend_optimization_layout', 'A visible layout fingerprint is required for each visit.', array('status' => 400));
            }
            // An interrupted visit has no measured layout. Retain its failure;
            // comparison policy must never turn it into a speed winner.
            $clean[$index]['layoutHash'] = $layout_hash;
            foreach (array('failureStage', 'failureReason') as $key) {
                if (!is_string($visit[$key] ?? '')) {
                    return new WP_Error('frontend_optimization_failure', 'Invalid frontend failure evidence.', array('status' => 400));
                }
                $clean[$index][$key] = sanitize_textarea_field($visit[$key] ?? '');
            }
            foreach (array('encodedBytes', 'blockingMs') as $key) {
                $value = $visit[$key] ?? null;
                if (null !== $value && ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0)) {
                    return new WP_Error('frontend_optimization_metric', 'Invalid frontend observation metric.', array('status' => 400));
                }
                $clean[$index][$key] = null === $value ? null : round((float) $value, 3);
            }
        }
        return $clean;
    }

    private function frontend_optimization_compare(array $baseline, array $candidate)
    {
        $comparison = Ultra_Cache_Part_Delivery_Analysis::compare($baseline, $candidate);
        $visits = array_merge($baseline['visits'], $candidate['visits']);
        foreach ($visits as $visit) {
            foreach (array('fcpMs', 'lcpMs', 'cls', 'blockingMs') as $metric) {
                if (!is_numeric($visit[$metric] ?? null)) {
                    return array('status' => 'not-comparable', 'winner' => null,
                        'reason' => 'A paint, layout-shift or main-thread measurement was unavailable. Current settings were retained.');
                }
            }
        }
        if (count(array_unique(array_column($visits, 'layoutHash'))) !== 1 || empty($visits[0]['layoutHash'])) {
            return array('status' => 'not-comparable', 'winner' => null, 'reason' => 'The visible layout changed between visits. Current settings were retained.');
        }
        foreach (array('blockingMs') as $key) {
            $before = array_column($baseline['visits'], $key); $after = array_column($candidate['visits'], $key);
            if (count($before) === 2 && count($after) === 2 && !in_array(null, array_merge($before, $after), true) && min($after) > max($before)) {
                return array('status' => 'no-improvement', 'winner' => 'baseline', 'reason' => 'The candidate increased observed main-thread blocking.');
            }
        }
        if (($comparison['status'] ?? '') === 'inconclusive' && ($candidate['mode'] ?? '') === 'css-minification') {
            $before = array_column($baseline['visits'], 'encodedBytes'); $after = array_column($candidate['visits'], 'encodedBytes');
            if (count($before) === 2 && count($after) === 2 && !in_array(null, array_merge($before, $after), true)
                && max($after) < min($before) && isset($comparison['metrics']['cls'], $comparison['metrics']['lcpMs'], $comparison['metrics']['fcpMs'])
                && $comparison['metrics']['cls']['difference'] <= 0 && $comparison['metrics']['lcpMs']['difference'] <= 0
                && $comparison['metrics']['fcpMs']['difference'] <= 0) {
                $comparison = array('status' => 'candidate-smaller', 'winner' => $candidate['mode'],
                    'reason' => 'The candidate used fewer measured bytes with the same visible layout and no measured paint or layout-shift regression.');
            }
        }
        return $comparison;
    }

    private function frontend_optimization_work(WP_REST_Request $request, array $job)
    {
        if ($job['status'] !== 'done') { return new WP_Error('frontend_optimization_not_ready', 'Finish the cookie and part analysis before comparing frontend settings.', array('status' => 409)); }
        $operation = (string) $request->get_param('operation'); $result = $job['result'];
        $settings = Ultra_Cache_WP::get_dashboard_settings(); $identity = Ultra_Cache_WP::get_frontend_settings_identity($settings);
        $context = $this->frontend_optimization_context($settings); $critical_revision = $this->frontend_optimization_critical_revision();
        $state = $result['frontendOptimization'] ?? array(); $pending = $result['measurementPending'] ?? null;
        if ('optimize-recover' === $operation) {
            return Ultra_Cache_Storage_Lifecycle::with_current_configuration(function () use ($job) {
                return $this->frontend_optimization_finish_intent($job['id']);
            });
        }
        if ('optimize-start' === $operation) {
            if ($pending) { return new WP_Error('frontend_optimization_busy', 'Finish or cancel the active comparison first.', array('status' => 409)); }
            $profile = (string) $request->get_param('optimizationProfile'); $url = (string) $request->get_param('url');
            $profiles = $this->frontend_optimization_profiles($settings);
            if (!isset($profiles[$profile]) || !in_array($url, array_column($job['payload']['targets'], 'url'), true)
                || !ultracache_is_strict_frontend_loopback_url($url) || ('critical-async'===$profile && $url!==home_url('/'))) {
                return new WP_Error('frontend_optimization_target', 'Choose an available comparison and an analyzed public page.', array('status' => 400));
            }
            if (!hash_equals((string) ($job['payload']['decisionContext'] ?? ''), Ultra_Cache_Cookie_Policy_Editor::decision_context($settings))) {
                return new WP_Error('frontend_optimization_decisions_changed', 'Cookie or part decisions changed. Refresh their analysis before comparing settings.', array('status' => 409));
            }
            if ('baseline' === $profile && $state && (!hash_equals($state['context'], $context)
                || !hash_equals($state['settings'], $identity) || !hash_equals($state['criticalRevision'], $critical_revision))) {
                // An explicit new baseline can reuse analyzed targets when the
                // cookie/part decisions still match. Old evidence never applies
                // to the operator's intervening frontend or draft changes.
                $result['frontendOptimizationRuns'][] = $this->frontend_optimization_public_state($state);
                $state = array();
            }
            if (!$state) {
                $state = array('status' => 'measuring', 'context' => $context, 'settings' => $identity, 'criticalRevision' => $critical_revision,
                    'snapshot' => array_intersect_key($settings, array_fill_keys($this->frontend_optimization_keys(), true)),
                    'cycles' => array(), 'comparisons' => array(), 'applied' => array());
            }
            if (!hash_equals($state['context'], $context) || !hash_equals($state['settings'], $identity) || !hash_equals($state['criticalRevision'], $critical_revision)) {
                return new WP_Error('frontend_optimization_settings_changed', 'Settings or the Critical CSS draft changed. Current settings were retained.', array('status' => 409));
            }
            if ('baseline' !== $profile && empty($state['cycles']['baseline'])) {
                return new WP_Error('frontend_optimization_baseline', 'Measure the current settings first.', array('status' => 409));
            }
            $pending = array('id' => bin2hex(random_bytes(16)), 'kind' => 'frontend', 'phase' => 'critical-async'===$profile?'extracting':'measuring', 'component' => '__frontend__',
                'mode' => $profile, 'url' => $url, 'context' => $context, 'settings' => $identity, 'criticalRevision' => $critical_revision,
                'patch' => $profiles[$profile]['patch'], 'startedAt' => time());
            $pending['previewUrl'] = Ultra_Cache_Part_Delivery_Preview::issue($url, '__frontend__', $profile, $job['id'], $pending['id'], 'frontend');
            $state['status'] = 'measuring'; $result['frontendOptimization'] = $state; $result['measurementPending'] = $pending;
            $saved = $this->frontend_optimization_save_job($job, $result);
            return is_wp_error($saved) ? $saved : $this->frontend_optimization_reply($saved,
                array_intersect_key($pending, array_flip(array('id', 'kind', 'mode', 'url', 'previewUrl'))));
        }
        if ('optimize-apply' === $operation || 'optimize-rollback' === $operation) {
            return $this->frontend_optimization_change_settings($request, $job, $state, $settings);
        }
        $claim = (string) $request->get_param('measurementId');
        if (!$pending || ($pending['kind'] ?? '') !== 'frontend'
            || (!hash_equals($pending['id'], $claim) && !('optimize-cancel' === $operation && ($pending['phase'] ?? '') === 'applying'
                && !empty($pending['sourceClaim']) && hash_equals($pending['sourceClaim'], $claim)))) {
            return new WP_Error('frontend_optimization_claim', 'This comparison was cancelled, completed or replaced.', array('status' => 409));
        }
        if ('optimize-cancel' === $operation) {
            if (($pending['phase'] ?? '') === 'applying') { $pending['cancelRequested'] = true; $result['measurementPending'] = $pending; }
            else { unset($result['measurementPending']); }
            $state['status'] = 'cancelled'; $state['message'] = 'Comparison cancelled. Previously verified settings were retained.';
        } else {
            if (!hash_equals($pending['settings'], $identity) || !hash_equals($pending['context'], $context) || !hash_equals($pending['criticalRevision'], $critical_revision)) {
                return new WP_Error('frontend_optimization_settings_changed', 'Settings or the Critical CSS draft changed during the comparison.', array('status' => 409));
            }
            if ('optimize-prepare' === $operation) {
                if (($pending['phase']??'')!=='measuring' || ('critical-async'===$pending['mode'] && empty($pending['stagedCriticalId']))) {
                    return new WP_Error('frontend_critical_not_staged','Capture the comparison draft before preparing its browser visits.',array('status'=>409));
                }
                $prepared = Ultra_Cache_Part_Delivery_Preview::prepare($pending['previewUrl']);
                if (is_wp_error($prepared)) { return $prepared; }
                if (empty($prepared['success'])) { return new WP_Error('frontend_optimization_prepare', (string) ($prepared['message'] ?? 'The comparison could not be prepared.'), array('status' => 409)); }
                $pending['prepared'] = true; $result['measurementPending'] = $pending;
            } elseif ('optimize-save' === $operation) {
                if (empty($pending['prepared'])) { return new WP_Error('frontend_optimization_not_prepared', 'Prepare the comparison before recording visits.', array('status' => 409)); }
                $visits = $this->frontend_optimization_visits($request->get_param('visits'));
                if (is_wp_error($visits)) { return $visits; }
                $cycle = array_intersect_key($pending, array_flip(array('id', 'mode', 'url', 'context', 'patch')))
                    + array('visits' => $visits, 'measuredAt' => time(), 'basis' => 'two-anonymous-browser-visits');
                if ('baseline' === $pending['mode']) { $state['cycles'] = array(); $state['comparisons'] = array(); $state['criticalCandidates'] = array(); }
                $state['cycles'][$pending['mode']] = $cycle;
                if (!empty($pending['stagedCriticalId'])) {
                    $state['criticalCandidates'][$pending['mode']]=array('id'=>$pending['stagedCriticalId'],'revision'=>$pending['stagedCriticalRevision']);
                }
                if ('baseline' !== $pending['mode']) {
                    $state['comparisons'][$pending['mode']] = $this->frontend_optimization_compare($state['cycles']['baseline'], $cycle);
                }
                $state['status'] = 'ready'; unset($result['measurementPending']);
            } else { return new WP_Error('frontend_optimization_operation', 'Unknown frontend comparison operation.', array('status' => 400)); }
        }
        $result['frontendOptimization'] = $state; $saved = $this->frontend_optimization_save_job($job, $result);
        return is_wp_error($saved) ? $saved : $this->frontend_optimization_reply($saved);
    }

    private function frontend_optimization_change_settings(WP_REST_Request $request, array $job, array $state, array $settings)
    {
        // Reuse the settings owner's native configuration boundary. Recovery
        // waits for a real writer to finish; elapsed time never retires it.
        return Ultra_Cache_Storage_Lifecycle::with_current_configuration(function () use ($request, $job) {
            $fresh = $this->part_scan_job($job['id']);
            if (!$fresh) { return new WP_Error('frontend_optimization_missing', 'The comparison no longer exists.', array('status' => 404)); }
            Ultra_Cache_WP::reset_settings_cache(false);
            return $this->frontend_optimization_change_settings_owned($request, $fresh,
                $fresh['result']['frontendOptimization'] ?? array(), Ultra_Cache_WP::get_dashboard_settings());
        });
    }

    private function frontend_optimization_change_settings_owned(WP_REST_Request $request, array $job, array $state, array $settings)
    {
        $rollback = $request->get_param('operation') === 'optimize-rollback'; $result = $job['result'];
        if (!empty($result['measurementPending'])) { return new WP_Error('frontend_optimization_busy', 'Finish the active comparison before changing settings.', array('status' => 409)); }
        $profile = (string) $request->get_param('optimizationProfile');
        $cycle = $state['cycles'][$profile] ?? null; $comparison = $state['comparisons'][$profile] ?? null;
        if ($rollback) {
            $change = $state['lastApplied'] ?? null;
            if (!$change) { return new WP_Error('frontend_optimization_rollback', 'There is no applied comparison to restore.', array('status' => 409)); }
            $patch = $change['previous']; $expected = $change['settings'];
        } else {
            if (!$cycle || !$comparison || ($comparison['winner'] ?? '') !== $profile || 'baseline' === $profile
                || !hash_equals($cycle['id'], (string) $request->get_param('measurementId'))) {
                return new WP_Error('frontend_optimization_unqualified', 'Only a qualified measured improvement can be applied.', array('status' => 409));
            }
            $patch = $cycle['patch']; $expected = $state['settings'];
        }
        $critical_revision = $state['criticalRevision']; $previous = array_intersect_key($settings, array_fill_keys($this->frontend_optimization_keys(), true));
        if (!hash_equals($state['context'], $this->frontend_optimization_context($settings))) {
            return new WP_Error('frontend_optimization_context_changed', 'The site or its decisions changed. Current settings were retained.', array('status' => 409));
        }
        $expected_context = $state['context'];
        if (!hash_equals($expected, Ultra_Cache_WP::get_frontend_settings_identity($settings))
            || !hash_equals($critical_revision, $this->frontend_optimization_critical_revision())) {
            return new WP_Error('frontend_optimization_settings_changed', 'Settings or the Critical CSS draft changed. Current settings were retained.', array('status' => 409));
        }
        $target = Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::sanitize_dashboard_settings(array_replace($settings, $patch)));
        $intent_id=bin2hex(random_bytes(16));$critical_change=null;$target_critical=$critical_revision;
        $critical_ref=$rollback ? ($change['previousCriticalId']??null) : ($state['criticalCandidates'][$profile]['id']??null);
        if ($critical_ref) {
            $record=$this->frontend_critical_record($critical_ref,$job['id'],$rollback?'previous':'candidate',$rollback?null:$cycle['id']);
            if (is_wp_error($record)) { return $record; }
            if (!$rollback && !hash_equals((string)$state['criticalCandidates'][$profile]['revision'],(string)$record['revision'])) {
                return new WP_Error('frontend_critical_integrity','The candidate changed after measurement. Current settings were retained.',array('status'=>409));
            }
            $candidate=$rollback ? (null===$record['record']?null:json_decode($record['record'],true)) : ($record['candidate']??null);
            if ((null!==($record['record']??null) || !$rollback) && !is_array($candidate)) {
                return new WP_Error('frontend_critical_snapshot','The Critical CSS restoration record could not be decoded. Current settings were retained.',array('status'=>409));
            }
            $snapshot=$this->frontend_critical_snapshot($job['id'],$intent_id);
            if (is_wp_error($snapshot)) { return $snapshot; }
            $target_critical=$record['revision'];
            $critical_change=array('candidate'=>$candidate,'target'=>$target_critical,'previousId'=>$snapshot['id']);
        }
        $next = $state; $next['settings'] = $target;
        $next['criticalRevision']=$target_critical;
        if ($rollback) {
            $next['cycles'] = array('baseline' => $state['lastApplied']['baseline']);
            $next['baselineFrom'] = $state['lastApplied']['baselineFrom']; $next['comparisons'] = array();
            unset($next['lastApplied']); $next['message'] = 'Previous verified settings restored.';
            if (!empty($next['applied'])) { array_pop($next['applied']); }
        } else {
            $next['history'][] = array('baseline' => $state['cycles']['baseline'], 'candidate' => $cycle, 'comparison' => $comparison);
            $next['lastApplied'] = array('previous' => $previous, 'settings' => $target,
                'baseline' => $state['cycles']['baseline'], 'baselineFrom' => $state['baselineFrom'] ?? 'baseline');
            if ($critical_change) { $next['lastApplied']['previousCriticalId']=$critical_change['previousId']; }
            $next['applied'][] = array('profile' => $profile, 'measuredAt' => $cycle['measuredAt']);
            $next['baselineFrom'] = $profile; $next['cycles'] = array('baseline' => array_replace($cycle, array('mode' => 'baseline', 'patch' => array())));
            $next['comparisons'] = array(); $next['message'] = 'The measured improvement was saved through the normal settings controls.';
        }
        $pending = array('id' => $intent_id, 'kind' => 'frontend', 'phase' => 'applying', 'component' => '__frontend__',
            'mode' => $profile, 'patch' => $patch, 'previous' => $previous, 'settings' => $expected,
            'sourceClaim' => (string) $request->get_param('measurementId'),
            'target' => $target, 'criticalRevision' => $critical_revision, 'nextState' => $next);
        if ($critical_change) {
            $pending['targetCriticalRevision']=$target_critical;
            $pending['previousCriticalId']=$critical_change['previousId'];
        }
        $result['measurementPending'] = $pending; $state['status'] = 'applying'; $result['frontendOptimization'] = $state;
        $owned = $this->frontend_optimization_save_job($job, $result);
        if (is_wp_error($owned)) { return $owned; }
        if ($critical_change) {
            $active=$this->part_scan_job($job['id'])['result']['measurementPending']??null;
            $published=$active && ($active['id']??'')===$pending['id'] && empty($active['cancelRequested'])
                ? Ultra_Cache_Critical_CSS::publish_comparison_candidate($critical_change['candidate'],$critical_revision,$target_critical)
                : new WP_Error('frontend_optimization_cancelled','Comparison cancelled before publication.',array('status'=>409));
            if (is_wp_error($published)) {
                $finished=$this->frontend_optimization_finish_intent($job['id'],$pending['id']);
                return is_wp_error($finished)?$finished:$published;
            }
        }
        $saved_settings = Ultra_Cache_WP::persist_dashboard_settings(array_replace($settings, $patch), array('patch' => $patch,
            'preserveConfiguredInfrastructure' => true, 'authorizePatch' => function (array $fresh) use ($expected, $target_critical, $expected_context, $owned, $pending) {
                $job = $this->part_scan_job($owned['id']); $active = $job['result']['measurementPending'] ?? null;
                if (!$active || !hash_equals($active['id'], $pending['id']) || !empty($active['cancelRequested'])
                    || !hash_equals($expected, Ultra_Cache_WP::get_frontend_settings_identity($fresh))
                    || !hash_equals($expected_context, $this->frontend_optimization_context($fresh))
                    || !hash_equals($target_critical, $this->frontend_optimization_critical_revision())) {
                    return new WP_Error('frontend_optimization_settings_changed', 'Another change or cancellation occurred. Current settings were retained.', array('status' => 409));
                }
                return true;
            }));
        $checkpoint = $this->frontend_optimization_finish_intent($job['id'], $pending['id']);
        if (is_wp_error($saved_settings)) { return $saved_settings; }
        return $checkpoint;
    }

    /** Recover actual commits; restore our partial draft, never replay a settings write. */
    private function frontend_optimization_finish_intent($id, $claim = null)
    {
        $job = $this->part_scan_job($id); $pending = $job['result']['measurementPending'] ?? null;
        if (!$job || !$pending || ($pending['kind'] ?? '') !== 'frontend' || ($pending['phase'] ?? '') !== 'applying'
            || (null !== $claim && !hash_equals($pending['id'], $claim))) {
            return new WP_Error('frontend_optimization_checkpoint', 'No matching settings operation is pending.', array('status' => 409));
        }
        Ultra_Cache_WP::reset_settings_cache(false); $settings = Ultra_Cache_WP::get_dashboard_settings();
        $identity = Ultra_Cache_WP::get_frontend_settings_identity($settings);
        $result = $job['result']; $state = $result['frontendOptimization'];
        $critical=$this->frontend_optimization_critical_revision();$target_critical=$pending['targetCriticalRevision']??$pending['criticalRevision'];
        $same_context = hash_equals($state['context'], $this->frontend_optimization_context($settings));
        // A stopped operation may have published the approved draft before its
        // settings write. Restore only that exact owned partial publication.
        if ($same_context && !empty($pending['previousCriticalId']) && !hash_equals($pending['settings'],$pending['target'])
            && hash_equals($pending['settings'],$identity) && hash_equals($target_critical,$critical)
            && !hash_equals($pending['criticalRevision'],$target_critical)) {
            $previous=$this->frontend_critical_record($pending['previousCriticalId'],$id,'previous',$pending['id']);
            if (is_wp_error($previous)) { return $previous; }
            $record=null===$previous['record']?null:json_decode($previous['record'],true);
            if (null!==$previous['record'] && !is_array($record)) { return new WP_Error('frontend_critical_snapshot','The previous Critical CSS draft could not be decoded.',array('status'=>409)); }
            $restored=Ultra_Cache_Critical_CSS::publish_comparison_candidate($record,$target_critical,$previous['revision']);
            if (is_wp_error($restored)) { return $restored; }
            $critical=$restored['revision'];
            $refresh=$this->frontend_critical_refresh();if(is_wp_error($refresh)){return $refresh;}
        }
        if ($same_context && hash_equals($pending['target'], $identity) && hash_equals($target_critical,$critical)) {
            if (!empty($pending['targetCriticalRevision'])) {
                $refresh=$this->frontend_critical_refresh();if(is_wp_error($refresh)){return $refresh;}
            }
            $state = $pending['nextState']; $state['status'] = !empty($pending['cancelRequested']) ? 'cancelled' : 'ready';
        } elseif ($same_context && hash_equals($pending['settings'], $identity) && hash_equals($pending['criticalRevision'],$critical)) {
            $state['status'] = !empty($pending['cancelRequested']) ? 'cancelled' : 'ready';
            $state['message'] = 'The settings operation did not commit. Previous settings retained.';
        } else {
            $state['status'] = 'changed'; $state['message'] = 'Settings changed outside this comparison. Current settings retained; run a new analysis.';
        }
        unset($result['measurementPending']); $result['frontendOptimization'] = $state;
        $saved = $this->frontend_optimization_save_job($job, $result);
        return is_wp_error($saved) ? $saved : $this->frontend_optimization_reply($saved);
    }
}
