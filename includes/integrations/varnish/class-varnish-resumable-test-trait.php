<?php
if (!defined('ABSPATH')) { exit; }

/** Persisted probe-family progress; each call performs one real unit of work. */
trait Ultra_Cache_WP_Varnish_Resumable_Test_Trait
{
    /** Warm one real route request at a time; defer the origin change until the command. */
    private static function prepare_varnish_http_probe_route_step(array $state, $timeout, $production_only = false, array $reserved = array())
    {
        try {
            if (empty($state['identifier'])) {
                $state['identifier'] = self::generate_varnish_canary_identifier();
                $canary = self::write_varnish_canary_generation($state['identifier'], 1);
                if (is_wp_error($canary)) { throw new RuntimeException($canary->get_error_message()); }
                $state['canary'] = $canary;
                $state += array('routeIndex' => 0, 'failures' => 0, 'attempts' => array(), 'routeState' => array());
            }
            $routes = array(
                array('route' => 'application-path', 'url' => $state['canary']['applicationUrl'], 'runtimeEligible' => true),
                array('route' => 'application-query', 'url' => $state['canary']['queryUrl'], 'runtimeEligible' => true),
            );
            if (!$production_only) {
                $routes[] = array('route' => 'direct-upload', 'url' => $state['canary']['directUrl'], 'runtimeEligible' => false);
            }
            if ($state['routeIndex'] >= count($routes)) {
                return array('done' => true, 'ready' => false, 'state' => $state);
            }
            $candidate = $routes[$state['routeIndex']];
            $batch = self::probe_varnish_canary_route_step($state['identifier'], $candidate['route'],
                $candidate['url'], $timeout, '', $state['routeState']);
            $state['routeState'] = $batch['state'];
            if (empty($batch['done']) && 'beforeInvalidation' === ($batch['state']['phase'] ?? '')) {
                $state = array_merge($state, $candidate);
                $state['runtimeNormalization'] = $production_only
                    ? self::get_varnish_production_canary_normalization($candidate['url'], $reserved) : array();
                if (!$production_only || !empty($state['runtimeNormalization']['eligible'])) {
                    return array('done' => false, 'ready' => true, 'state' => $state);
                }
                $attempt = $batch['state']['result'];
                $attempt['status'] = $state['runtimeNormalization']['status'];
                $attempt['message'] = $state['runtimeNormalization']['message'];
            } elseif (empty($batch['done'])) {
                return array('done' => false, 'ready' => false, 'state' => $state);
            } else { $attempt = $batch['result']; }
            $attempt['runtimeEligible'] = $candidate['runtimeEligible'];
            $state['attempts'][] = $attempt;
            ++$state['routeIndex']; $state['failures'] = 0; $state['routeState'] = array();
            return array('done' => false, 'ready' => false, 'state' => $state);
        } catch (Throwable $error) {
            if (!empty($state['identifier'])) { self::delete_varnish_canary($state['identifier']); }
            throw $error;
        }
    }

    private static function complete_varnish_http_probe_route(array $state, array $attempt)
    {
        $attempt['runtimeEligible'] = $state['runtimeEligible'];
        if (!empty($state['runtimeNormalization'])) { $attempt['runtimeNormalization'] = $state['runtimeNormalization']['normalized']; }
        $attempts = $state['attempts']; $attempts[] = $attempt;
        $result = array('success' => !empty($attempt['cacheable']), 'runtimeEligible' => $state['runtimeEligible'],
            'route' => $state['route'], 'url' => $state['url'], 'attempt' => $attempt, 'attempts' => $attempts);
        if (!empty($state['runtimeNormalization'])) {
            $result['normalizedUrl'] = $state['runtimeNormalization']['normalized']['url'];
            $result['dedupeKey'] = $state['runtimeNormalization']['normalized']['dedupeKey'];
        }
        return $result;
    }

    /** Retire the actual lost object, preserving its attempts and automatic retry position. */
    private static function retire_varnish_http_probe_canary(array &$state, $role, ?array $attempt = null)
    {
        $canary = $state[$role];
        foreach ((array) ($canary['attempts'] ?? array()) as $previous) {
            if (!empty($previous['url'])) { $state['cleanupUrls'][] = $previous['url']; }
        }
        if (!empty($canary['url'])) { $state['cleanupUrls'][] = $canary['url']; }
        if (!empty($canary['identifier'])) { self::delete_varnish_canary($canary['identifier']); }
        if (null === $attempt) { $state[$role] = array(); return; }
        $attempt['runtimeEligible'] = $canary['runtimeEligible'];
        $attempts = $canary['attempts']; $attempts[] = $attempt;
        $index = $canary['routeIndex']; $failures = (int) $canary['failures'];
        // Only actual failed retention consumes this resource's retry policy.
        if ('not-cached' !== $attempt['status'] || ++$failures >= 3) { ++$index; $failures = 0; }
        $state[$role] = array('routeIndex' => $index, 'failures' => $failures, 'attempts' => $attempts, 'routeState' => array());
    }

    /** Persisted HTTP endpoint protocol; causal command/scope observations stay adjacent. */
    private static function run_varnish_http_endpoint_probe_step(array $state, $endpoint, array $settings, $timeout, $strategy)
    {
        unset($state['message']);
        self::begin_varnish_test_run();
        try {
            if (empty($state)) {
                $state = array('testedAt' => time(), 'phase' => 'contract', 'target' => array(), 'control' => array(),
                    'route_selection' => array('attempts' => array()), 'steps' => array(), 'invalidation' => array(),
                    'contract' => array(), 'observation_proof' => array(), 'scope_control' => array(),
                    'url' => '', 'route' => '', 'cleanupUrls' => array(), 'cleanup_results' => array(), 'local_cleanup' => false);
            }
            if ('contract' === $state['phase']) {
                $state['contract'] = self::probe_varnish_http_contract($endpoint, $settings, $timeout);
                $state['phase'] = 'prepare-target';
                return array('done' => false, 'state' => $state);
            }
            if ('prepare-target' === $state['phase'] || 'prepare-control' === $state['phase']) {
                $role = 'prepare-target' === $state['phase'] ? 'target' : 'control';
                $normalized = 'control' === $role ? self::normalize_varnish_invalidation_url($state['target']['url']) : array();
                try {
                    $batch = self::prepare_varnish_http_probe_route_step($state[$role], $timeout,
                        'control' === $role, array((string) ($normalized['dedupeKey'] ?? '')));
                } catch (Throwable $error) {
                    if ('target' === $role) { throw $error; }
                    $state['scope_control'] = array('available' => false, 'verified' => false, 'changed' => false,
                        'status' => 'control-prepare-failed', 'message' => self::sanitize_varnish_string($error->getMessage()));
                    Ultra_Cache_Error_History::record('varnish', 'scope_control_prepare_failed',
                        $state['scope_control']['message'], array('stage' => 'scope-control'));
                    $state['phase'] = 'command';
                    return array('done' => false, 'state' => $state);
                }
                $state[$role] = $batch['state'];
                if (!empty($batch['ready'])) {
                    $state['phase'] = 'target' === $role && !empty($state['target']['runtimeEligible']) ? 'prepare-control' : 'command';
                } elseif (!empty($batch['done'])) {
                    $selection = array('success' => false, 'runtimeEligible' => false, 'route' => '', 'url' => '',
                        'attempt' => array(), 'attempts' => $state[$role]['attempts']);
                    if ('target' === $role) { $state['route_selection'] = $selection; $state['phase'] = 'cleanup'; }
                    else {
                        $state['scope_control'] = array('identifier' => $state['control']['identifier'],
                            'available' => false, 'verified' => false, 'changed' => false,
                            'status' => 'control-not-cacheable', 'routeSelection' => $selection);
                        $state['phase'] = 'command';
                    }
                }
                return array('done' => false, 'state' => $state);
            }
            if ('command' === $state['phase']) {
                // These are the existing before/after measurements, placed next
                // to their command rather than replaced by an age/approval gate.
                $target = $state['target'];
                $batch = self::probe_varnish_canary_route_step($target['identifier'], $target['route'],
                    $target['url'], $timeout, '', $target['routeState']);
                $attempt = $batch['result'];
                if (empty($attempt['cacheable'])) {
                    self::retire_varnish_http_probe_canary($state, 'target', $attempt);
                    self::retire_varnish_http_probe_canary($state, 'control');
                    $state['scope_control'] = array(); $state['phase'] = 'prepare-target';
                    $state['message'] = 'The target canary was not retained; rebuilding this endpoint probe automatically.';
                    return array('done' => false, 'state' => $state);
                }
                $state['route_selection'] = self::complete_varnish_http_probe_route($target, $attempt);
                $state['url'] = $target['url']; $state['route'] = $target['route']; $state['steps'] = $attempt['steps'];
                if (!empty($state['control']['url']) && empty($state['scope_control']['status'])) {
                    $control = $state['control'];
                    $batch = self::probe_varnish_canary_route_step($control['identifier'], $control['route'],
                        $control['url'], $timeout, '', $control['routeState']);
                    if (empty($batch['result']['cacheable'])) {
                        self::retire_varnish_http_probe_canary($state, 'control', $batch['result']);
                        $state['phase'] = 'prepare-control';
                        $state['message'] = 'The scope canary was not retained; rebuilding this endpoint probe automatically.';
                        return array('done' => false, 'state' => $state);
                    }
                    $state['scope_control'] = array('identifier' => $control['identifier'], 'available' => true,
                        'verified' => false, 'changed' => false, 'status' => 'cached-before-operation',
                        'routeSelection' => self::complete_varnish_http_probe_route($control, $batch['result']));
                }
                $state['invalidation'] = self::run_varnish_basic_test_invalidation($state['url'], $endpoint, $state['contract'], $strategy);
                if (!empty($state['invalidation']['contractFallbackUsed']) && is_array($state['invalidation']['contract'] ?? null)) {
                    $state['contract'] = $state['invalidation']['contract'];
                }
                if (!empty($state['invalidation']['success'])) {
                    $state['scope_control'] = self::observe_varnish_scope_control($state['scope_control'], $timeout);
                    $state['phase'] = 'observe';
                } else { $state['phase'] = 'cleanup'; }
                return array('done' => false, 'state' => $state);
            }
            if ('observe' === $state['phase']) {
                $target = $state['target'];
                if (!is_file(self::get_varnish_canary_path($target['identifier']))) {
                    $written = self::write_varnish_canary_generation($target['identifier'], 2);
                    if (is_wp_error($written)) { throw new RuntimeException($written->get_error_message()); }
                }
                $batch = self::run_varnish_canary_post_operation_proof_step(
                    static function ($index) use ($state, $timeout) {
                        $step = 0 === $index ? 'endpoint_canary_after_invalidation' : (1 === $index
                            ? 'endpoint_canary_refill_verification' : 'endpoint_canary_observation_retry_' . ($index - 1));
                        return self::run_varnish_public_capability_observation_request($state['url'], $step, $timeout);
                    }, $target['identifier'], 2, array(), 2, $state['observationState'] ?? array());
                $state['observationState'] = $batch['state'];
                if (!empty($batch['done'])) {
                    $state['observation_proof'] = $batch['result'];
                    foreach ($batch['result']['attempts'] as $index => $step) {
                        $key = 0 === $index ? 'afterInvalidation' : (1 === $index ? 'verification' : 'observationRetry' . ($index - 1));
                        $state['steps'][$key] = $step;
                    }
                    $state['phase'] = 'cleanup';
                }
                return array('done' => false, 'state' => $state);
            }
            if ('cleanup' === $state['phase']) {
                foreach (array('target', 'control') as $role) {
                    $canary = $state[$role];
                    foreach ((array) ($canary['attempts'] ?? array()) as $attempt) {
                        if (!empty($attempt['url'])) { $state['cleanupUrls'][] = $attempt['url']; }
                    }
                    if (!empty($canary['url'])) { $state['cleanupUrls'][] = $canary['url']; }
                }
                $state['cleanupUrls'] = array_values(array_unique($state['cleanupUrls']));
                $index = count($state['cleanup_results']);
                if (isset($state['cleanupUrls'][$index])) {
                    try {
                        $state['cleanup_results'][] = self::run_varnish_basic_test_invalidation(
                            $state['cleanupUrls'][$index], $endpoint, $state['contract'], $strategy);
                    } catch (Throwable $error) {
                        $failed = self::varnish_probe_exception_result('endpoint-cleanup', $error, array('detail' => $endpoint));
                        $state['cleanup_results'][] = array('success' => false, 'message' => $failed['message']);
                    }
                    return array('done' => false, 'state' => $state);
                }
                $state['local_cleanup'] = !empty($state['target']['identifier'])
                    && self::delete_varnish_canary($state['target']['identifier']);
                if (!empty($state['control']['identifier'])) { self::delete_varnish_canary($state['control']['identifier']); }
                $state['phase'] = 'done';
                return array('done' => true, 'state' => $state);
            }
            return array('done' => 'done' === $state['phase'], 'state' => $state);
        } catch (Throwable $error) {
            foreach (array('target', 'control') as $role) {
                if (!empty($state[$role]['identifier'])) { self::delete_varnish_canary($state[$role]['identifier']); }
            }
            throw $error;
        } finally { self::end_varnish_test_run(); }
    }

    /** The Admin primary protocol retains real responses and resources between requests. */
    private static function run_varnish_admin_primary_probe_step(array $state, array $settings)
    {
        $timeout = max(1, (int) ($settings['timeout'] ?? 5));
        unset($state['message']);
        self::begin_varnish_test_run();
        try {
            if (empty($state)) {
                $identifier = self::generate_varnish_canary_identifier();
                $canary = self::write_varnish_canary_generation($identifier, 1);
                $state = array('identifier' => $identifier, 'testedAt' => time(), 'phase' => 'route',
                    'routeIndex' => 0, 'routeFailures' => 0, 'routeState' => array(),
                    'route_selection' => array('success' => false, 'attempts' => array()),
                    'steps' => array(), 'observation_proof' => array(), 'invalidation' => array('success' => false, 'details' => array()),
                    'cleanup_invalidation' => array(), 'cleanupUrls' => array(), 'cleanupResults' => array(),
                    'url' => '', 'route' => '', 'contract' => array(), 'local_cleanup' => false);
                if (is_wp_error($canary)) {
                    $state['errorResult'] = array('success' => false, 'verified' => false, 'testType' => 'basic',
                        'capabilityTest' => 'exact-url-canary', 'operationType' => 'diagnostic-exact-url-test',
                        'status' => 'canary-write-failed', 'message' => self::sanitize_varnish_string($canary->get_error_message()), 'time' => $state['testedAt']);
                    return array('done' => true, 'state' => $state);
                }
                $state['canary'] = $canary;
                return array('done' => false, 'state' => $state);
            }
            $identifier = $state['identifier'];
            $endpoints = array_values(array_unique((array) ($settings['servers'] ?? array())));
            if ('route' === $state['phase']) {
                $routes = array(
                    array('route' => 'application-path', 'url' => $state['canary']['applicationUrl'], 'runtimeEligible' => true),
                    array('route' => 'application-query', 'url' => $state['canary']['queryUrl'], 'runtimeEligible' => true),
                    array('route' => 'direct-upload', 'url' => $state['canary']['directUrl'], 'runtimeEligible' => false),
                );
                $candidate = $routes[$state['routeIndex']];
                $batch = self::probe_varnish_canary_route_step($identifier, $candidate['route'], $candidate['url'], $timeout, '', $state['routeState']);
                $state['routeState'] = $batch['state'];
                if (empty($batch['done'])) { return array('done' => false, 'state' => $state); }
                $attempt = $batch['result']; $attempt['runtimeEligible'] = $candidate['runtimeEligible'];
                $state['route_selection']['attempts'][] = $attempt;
                if (!empty($attempt['cacheable'])) {
                    $state['route_selection'] = array_merge($state['route_selection'], array('success' => true,
                        'runtimeEligible' => $candidate['runtimeEligible'], 'route' => $candidate['route'], 'url' => $candidate['url'], 'attempt' => $attempt));
                    $state['url'] = $candidate['url']; $state['route'] = $candidate['route']; $state['steps'] = $attempt['steps'];
                    $state['commandResults'] = array(); $state['commandIndex'] = 0; $state['phase'] = 'invalidate';
                    // Keep the first control command adjacent to the actual
                    // cached-generation observation; do not repeat a GET gate.
                } else {
                    if ('not-cached' === $attempt['status'] && ++$state['routeFailures'] < 3) {
                        $state['cleanupUrls'][] = $candidate['url'];
                        self::delete_varnish_canary($identifier);
                        $state['identifier'] = self::generate_varnish_canary_identifier();
                        $canary = self::write_varnish_canary_generation($state['identifier'], 1);
                        if (is_wp_error($canary)) { throw new RuntimeException($canary->get_error_message()); }
                        $state['canary'] = $canary; $state['routeState'] = array();
                        $state['message'] = 'The canary object was not retained; rebuilding this probe automatically.';
                        return array('done' => false, 'state' => $state);
                    }
                    ++$state['routeIndex']; $state['routeFailures'] = 0; $state['routeState'] = array();
                    if ($state['routeIndex'] < count($routes)) { return array('done' => false, 'state' => $state); }
                    $state['phase'] = 'cleanup'; $state['cleanupIndex'] = 0;
                }
            }
            if ('invalidate' === $state['phase']) {
                $endpoint = $endpoints[$state['commandIndex']];
                try { $response = self::run_varnish_basic_test_invalidation($state['url'], $endpoint); }
                catch (Throwable $error) {
                    $failed = self::varnish_probe_exception_result('admin-control', $error, array('detail' => $endpoint));
                    $response = array('success' => false, 'message' => $failed['message'],
                        'details' => array(array('server' => $endpoint, 'success' => false, 'detail' => $failed['message'])));
                }
                $state['commandResults'][] = $response; ++$state['commandIndex'];
                if ($state['commandIndex'] >= count($endpoints)) {
                    $state['invalidation'] = self::merge_varnish_admin_probe_commands($state['commandResults']);
                    $state['phase'] = !empty($state['invalidation']['success']) ? 'observe' : 'cleanup';
                    $state['cleanupUrls'][] = $state['url']; $state['cleanupIndex'] = 0;
                }
                return array('done' => false, 'state' => $state);
            }
            if ('observe' === $state['phase']) {
                if (!is_file(self::get_varnish_canary_path($identifier))) {
                    $written = self::write_varnish_canary_generation($identifier, 2);
                    if (is_wp_error($written)) { throw new RuntimeException($written->get_error_message()); }
                }
                $batch = self::run_varnish_canary_post_operation_proof_step(
                    static function ($index) use ($state, $timeout) {
                        $step = 0 === $index ? 'canary_after_invalidation' : (1 === $index ? 'canary_refill_verification' : 'canary_observation_retry_' . ($index - 1));
                        return self::run_varnish_behavior_request($state['url'], $step, $timeout);
                    }, $identifier, 2, array(), 2, $state['observationState'] ?? array());
                $state['observationState'] = $batch['state'];
                if (!empty($batch['done'])) {
                    $state['observation_proof'] = $batch['result'];
                    foreach ($batch['result']['attempts'] as $index => $step) {
                        $name = 0 === $index ? 'afterInvalidation' : (1 === $index ? 'verification' : 'observationRetry' . ($index - 1));
                        $state['steps'][$name] = $step;
                    }
                    $state['phase'] = 'cleanup';
                }
                return array('done' => false, 'state' => $state);
            }
            if ('cleanup' === $state['phase']) {
                $urls = array_values(array_unique($state['cleanupUrls']));
                $total = count($urls) * count($endpoints);
                if (($state['cleanupIndex'] ?? 0) < $total) {
                    $index = $state['cleanupIndex'];
                    $url = $urls[intdiv($index, count($endpoints))]; $endpoint = $endpoints[$index % count($endpoints)];
                    try { $state['cleanupResults'][] = self::run_varnish_basic_test_invalidation($url, $endpoint); }
                    catch (Throwable $error) {
                        $failed = self::varnish_probe_exception_result('admin-canary-cleanup', $error, array('detail' => $endpoint));
                        $state['cleanupResults'][] = array('success' => false, 'message' => $failed['message'], 'details' => array());
                    }
                    ++$state['cleanupIndex'];
                    return array('done' => false, 'state' => $state);
                }
                $state['cleanup_invalidation'] = self::merge_varnish_admin_probe_commands($state['cleanupResults']);
                $state['local_cleanup'] = self::delete_varnish_canary($identifier); $state['phase'] = 'done';
                return array('done' => true, 'state' => $state);
            }
            return array('done' => 'done' === $state['phase'], 'state' => $state);
        } catch (Throwable $error) {
            if (!empty($state['identifier'])) { self::delete_varnish_canary($state['identifier']); }
            throw $error;
        } finally { self::end_varnish_test_run(); }
    }

    /** Preserve actual per-endpoint command responses without inventing a set result. */
    private static function merge_varnish_admin_probe_commands(array $responses)
    {
        $success = !empty($responses); $details = array(); $message = '';
        foreach ($responses as $response) {
            $success = $success && !empty($response['success']);
            $details = array_merge($details, (array) ($response['details'] ?? array()));
            if (empty($response['success'])) { $message = (string) ($response['message'] ?? 'Admin command failed.'); }
        }
        return array('success' => $success, 'details' => $details, 'message' => $message,
            'testedExactCapabilities' => !empty($responses) ? array('exactBan') : array(),
            'verifiedExactCapability' => $success ? 'exactBan' : '');
    }

    public static function run_varnish_basic_test_step(array $state = array(), $diagnostic_enable = false)
    {
        self::reset_settings_cache();
        $settings = self::get_varnish_cli_settings();
        if ($diagnostic_enable && !empty($settings['connectionConfigured']) && !empty($settings['servers'])) {
            $settings['enabled'] = true;
        }
        // Remember the connection being tested, never its password. Resolve the
        // real credential afresh on each request without serializing it in a job.
        if (isset($state['connection'])) { $settings = array_replace($settings, $state['connection']); }
        self::set_varnish_cli_settings_diagnostic_override($settings);
        try {
            if (empty($state)) {
                if (empty($settings['support']['available']) || empty($settings['enabled']) || empty($settings['servers'])
                    || ('admin' === $settings['mode'] && empty($settings['secretConfigured']))) {
                    $result = self::varnish_test_behavior($settings);
                    return array('done' => true, 'success' => !empty($result['success']), 'result' => self::store_varnish_basic_test_result($result, $settings), 'state' => array());
                }
                // The capability probes create their own controlled targets.
                // Resolving the homepage or detecting generic proxy headers here
                // renders unrelated frontend work without contributing to them.
                $state = array('cursor' => 0, 'units' => array(), 'endpointProofs' => array(), 'secondary' => array(),
                    'connection' => array_intersect_key($settings, array_flip(array('enabled', 'connectionConfigured', 'mode', 'servers', 'servers_raw', 'timeout', 'method', 'invalidationStrategy', 'flushScope'))));
                if ('http' === $settings['mode']) {
                    foreach ($settings['servers'] as $endpoint) {
                        $endpoint = self::normalize_varnish_registry_endpoint($endpoint);
                        if ('' === $endpoint) { continue; }
                        $first = 'PURGE' === strtoupper((string) $settings['method']) ? 'purge' : 'ban';
                        foreach (array($first, 'purge' === $first ? 'ban' : 'purge') as $strategy) {
                            $state['units'][] = array('phase' => 'endpoint', 'endpoint' => $endpoint, 'strategy' => $strategy);
                        }
                    }
                }
                foreach (array('primary', 'esi', 'batch_ban', 'flush_topology', 'soft_purge', 'finish') as $phase) {
                    $state['units'][] = array('phase' => $phase);
                }
                return self::varnish_probe_step_progress($state, 'Varnish test prepared.');
            }

            $unit = $state['units'][$state['cursor']];
            $phase = $unit['phase'];
            $timeout = max(1, (int) $settings['timeout']);
            $message = 'Varnish test: ' . str_replace('_', ' ', $phase) . ' completed.';
            try {
                switch ($phase) {
                    case 'endpoint':
                        $batch = self::run_varnish_http_endpoint_probe_step($state['endpointProbe'] ?? array(),
                            $unit['endpoint'], $settings, $timeout, $unit['strategy']);
                        if (empty($batch['done'])) {
                            $state['endpointProbe'] = $batch['state'];
                            return self::varnish_probe_step_progress($state, $batch['state']['message']
                                ?? ('Varnish HTTP ' . strtoupper($unit['strategy']) . ': ' . $batch['state']['phase'] . '.'));
                        }
                        $observation = self::run_varnish_endpoint_exact_canary($unit['endpoint'], $settings, $timeout,
                            $unit['strategy'], $batch['state']);
                        unset($state['endpointProbe']);
                        $state['endpointProofs'][$unit['endpoint']][$unit['strategy']] = $observation;
                        if (!empty($observation['probeException'])) {
                            $state['probeErrors'][] = array('phase' => 'endpoint', 'endpoint' => $unit['endpoint'],
                                'method' => strtoupper($unit['strategy']), 'message' => $observation['message']);
                            $message = 'Varnish endpoint ' . strtoupper($unit['strategy']) . ' failed: ' . $observation['message'];
                        }
                        break;
                    case 'primary':
                        if ('http' === $settings['mode']) {
                            $state['primary'] = self::run_varnish_multi_endpoint_exact_canaries($settings, $state['endpointProofs']);
                        } else {
                            $batch = self::run_varnish_admin_primary_probe_step($state['adminPrimaryProbe'] ?? array(), $settings);
                            if (empty($batch['done'])) {
                                $state['adminPrimaryProbe'] = $batch['state'];
                                return self::varnish_probe_step_progress($state, $batch['state']['message'] ?? ('Varnish Admin canary: ' . $batch['state']['phase'] . '.'));
                            }
                            $state['primary'] = self::run_varnish_primary_behavior_test($settings, $batch['state']);
                            unset($state['adminPrimaryProbe']);
                        }
                        break;
                    case 'esi':
                    case 'batch_ban':
                        $state['secondary'][$phase] = self::run_varnish_secondary_capability_probe($phase, $settings);
                        break;
                    case 'flush_topology':
                        $overrides = array();
                        foreach ($state['endpointProofs'] as $endpoint => $proofs) {
                            $purge = !empty($proofs['purge']['exactInvalidationVerified']);
                            $ban = !empty($proofs['ban']['exactInvalidationVerified']);
                            if ($purge || $ban) { $overrides[$endpoint] = $purge && !$ban ? 'PURGE' : ($ban && !$purge ? 'BAN' : $settings['method']); }
                        }
                        if (!isset($state['topologyProbe'])) {
                            $state['topologyProbe'] = array('cursor' => 0, 'units' => self::get_varnish_flush_topology_probe_units($settings, $overrides), 'results' => array());
                            return self::varnish_probe_step_progress($state, 'Varnish test: independent site-flush scope/method probes prepared.');
                        }
                        $topology = &$state['topologyProbe'];
                        if (isset($topology['units'][$topology['cursor']])) {
                            $probe_unit = $topology['units'][$topology['cursor']];
                            $probe_result = self::run_varnish_flush_topology_probe_unit($probe_unit, $settings, $timeout);
                            $topology['results'][] = array('unit' => $probe_unit, 'result' => $probe_result);
                            $topology['cursor']++;
                            $message = 'Varnish site-flush test: ' . $probe_unit['method'] . ' / ' . $probe_unit['scope']
                                . ' — ' . ($probe_result['status'] ?? 'completed') . ' (' . $topology['cursor'] . '/' . count($topology['units']) . ').';
                            return self::varnish_probe_step_progress($state, $message);
                        }
                        $state['secondary'][$phase] = self::run_varnish_flush_topology_capability_probe($settings, $timeout, $overrides, $topology['results']);
                        unset($topology, $state['topologyProbe']);
                        $state['secondary'][$phase]['exactInvalidationVerified'] = !empty($state['primary']['anyExactInvalidationVerified']) || !empty($state['primary']['exactInvalidationVerified']);
                        break;
                    case 'soft_purge':
                        $endpoints = array_values(array_unique(array_filter(array_map(
                            array(static::class, 'normalize_varnish_registry_endpoint'), (array) ($settings['servers'] ?? array())))));
                        if ('http' !== ($settings['mode'] ?? 'http') || empty($settings['staleWhileRevalidateSeconds']) || !$endpoints) {
                            $state['secondary'][$phase] = self::run_varnish_secondary_capability_probe($phase, $settings);
                            break;
                        }
                        $soft = &$state['softProbe'];
                        if (!is_array($soft)) { $soft = array('cursor' => 0, 'results' => array(), 'endpointState' => array()); }
                        if ($soft['cursor'] < count($endpoints)) {
                            $endpoint = $endpoints[$soft['cursor']];
                            $batch = self::run_varnish_endpoint_soft_purge_canary_step($endpoint, $settings, $timeout, $soft['endpointState']);
                            if (empty($batch['done'])) {
                                $soft['endpointState'] = $batch['state'];
                                return self::varnish_probe_step_progress($state, 'Varnish soft purge: observing the cached-to-fresh generation transition on ' . $endpoint . '.');
                            }
                            $soft['results'][] = $batch['result']; $soft['cursor']++; $soft['endpointState'] = array();
                            return self::varnish_probe_step_progress($state, 'Varnish soft purge endpoint completed: ' . $endpoint . '.');
                        }
                        $state['secondary'][$phase] = self::run_varnish_soft_purge_capability_probe($settings, $timeout, $soft['results']);
                        unset($soft, $state['softProbe']);
                        break;
                    case 'finish':
                        $result = self::complete_resumable_varnish_test_result($state);
                        $result = self::store_varnish_basic_test_result($result, $settings);
                        try {
                            $result['varnishDiagnostics'] = self::get_varnish_dashboard_diagnostics();
                        } catch (Throwable $error) {
                            $message = self::sanitize_varnish_string($error->getMessage());
                            $result['varnishDiagnosticsError'] = $message;
                            $result['message'] = trim(($result['message'] ?? '') . ' Varnish diagnostics refresh failed: ' . $message);
                            Ultra_Cache_Error_History::record('varnish', 'diagnostics_refresh_failed', $message, array('stage' => 'capability-test-report'));
                        }
                        return array('done' => true, 'success' => !empty($result['success']), 'result' => $result, 'state' => array(), 'message' => $result['message'] ?? 'Varnish test completed.');
                }
            } catch (Throwable $error) {
                $failed = self::varnish_probe_exception_result($phase, $error);
                $message = $failed['message'];
                if ('endpoint' === $phase) {
                    $failed['endpoint'] = $unit['endpoint']; $failed['method'] = strtoupper($unit['strategy']);
                    $state['endpointProofs'][$unit['endpoint']][$unit['strategy']] = $failed;
                    unset($state['endpointProbe']);
                }
                elseif ('primary' === $phase) { $state['primary'] = $failed; unset($state['adminPrimaryProbe']); }
                elseif ('finish' === $phase) { throw $error; }
                else { $state['secondary'][$phase] = $failed; }
                $state['probeErrors'][] = array('phase' => $phase, 'message' => $message);
                $message = 'Varnish test: ' . str_replace('_', ' ', $phase) . ' failed. ' . $message;
            }
            $state['cursor']++;
            return self::varnish_probe_step_progress($state, $message);
        } finally {
            self::clear_varnish_cli_settings_diagnostic_override();
        }
    }

    private static function varnish_probe_step_progress(array $state, $message)
    {
        return array('done' => false, 'state' => $state, 'message' => $message);
    }

    private static function complete_resumable_varnish_test_result(array $state)
    {
        $result = $state['primary'];
        return array_merge(self::complete_varnish_test_capability_results($result, $state['secondary'],
            array_merge($state['primary']['probeErrors'] ?? array(), $state['probeErrors'] ?? array())), array('resumable' => true));
    }

    private static function complete_varnish_test_capability_results(array $result, array $secondary, array $errors)
    {
        $esi = $secondary['esi'];
        $batch = $secondary['batch_ban'];
        $flush = $secondary['flush_topology'];
        $soft = $secondary['soft_purge'];
        return array_merge($result, array(
            'esiTested' => !empty($esi['tested']), 'esiSupported' => !empty($esi['supported']),
            'esiVerified' => !empty($esi['verified']), 'esiEffective' => !empty($esi['effective']),
            'esiStatus' => (string) ($esi['status'] ?? 'not-tested'), 'esiMessage' => (string) ($esi['message'] ?? ''), 'esiCapability' => $esi,
            'batchBanSupported' => !empty($batch['supported']), 'batchBanCapability' => $batch,
            'htmlFlushSupported' => !empty($flush['htmlInvalidationVerified']), 'hostFlushSupported' => !empty($flush['entireHostVerified']), 'flushTopologyCapability' => $flush,
            'softPurgeSupported' => !empty($soft['supported']), 'softPurgeCapability' => $soft,
            'originRevalidationVerified' => !empty($soft['originRevalidationVerified']),
            'staleWhileRevalidateVerified' => !empty($soft['staleVerified']) && !empty($soft['freshHitVerified']),
            'probeErrors' => $errors,
        ));
    }
}
