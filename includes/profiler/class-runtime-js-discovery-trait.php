<?php
if (!defined('ABSPATH')) { exit; }

/** Admin-only, resumable source discovery. Budgets are per request, never total coverage limits. */
trait Ultra_Cache_Runtime_JS_Discovery_Trait
{
    private $runtime_js_scan_discovery_view = null;
    private $runtime_js_scan_discovery_read_errors = array();
    private $runtime_js_scan_discovery_content = array();

    /** One source search per missing-symbol family within this Browser Runtime Scan.
     * Page inventories and repair decisions are always analyzed again.
     */
    private function runtime_js_scan_discovery_reuse(&$work, array $errors, $scan_id)
    {
        $work['cacheChecked'] = true;
        if ('' === $scan_id || !$work['lookupTokens'] || $work['pending'] !== array_column($work['roots'], 'dir')) { return; }
        $tokens = array_keys($work['lookupTokens']); sort($tokens, SORT_STRING);
        $messages = array_values(array_unique(array_column($errors, 'message'))); sort($messages, SORT_STRING);
        $work['sourceSearchId'] = $scan_id;
        $work['cacheKey'] = hash('sha256', wp_json_encode(array(ULTRACACHE_VERSION, $work['roots'], $tokens, $messages)));
        $record = ultracache_get_state_record_checked('ultracache_state:runtime_js.source_discovery', false);
        $state = $record['state']['payload'] ?? array();
        $snapshot = ($state['scanId'] ?? '') === $scan_id ? ($state['searches'][$work['cacheKey']] ?? array()) : array();
        if (!$snapshot) { return; }
        $work['candidates'] = $snapshot['candidates'];
        $work['filesRead'] = $snapshot['filesRead']; $work['entriesVisited'] = $snapshot['entriesVisited'];
        $work['pending'] = array(); $work['batch'] = array(); $work['suggestions'] = $work['inventorySuggestions'] ?? array();
        $work['errorCursor'] = 0; $work['phase'] = 'reconcile'; $work['sourceSearchReused'] = true;
    }

    private function runtime_js_scan_discovery_save_snapshot(array $work)
    {
        if (empty($work['cacheKey']) || !empty($work['sourceSearchReused']) || !empty($work['errors'])) { return; }
        $scan_id = $work['sourceSearchId']; $key = $work['cacheKey'];
        $snapshot = array('candidates' => $work['candidates'], 'filesRead' => $work['filesRead'], 'entriesVisited' => $work['entriesVisited']);
        // Keep only the current scan's source evidence. A new scan starts fresh.
        $saved = ultracache_mutate_state_record('ultracache_state:runtime_js.source_discovery', static function ($state) use ($scan_id, $key, $snapshot) {
            if (($state['scanId'] ?? '') !== $scan_id) { $state = array('scanId' => $scan_id, 'searches' => array()); }
            $state['searches'][$key] = $snapshot;
            return $state;
        });
        if (empty($saved['success'])) {
            Ultra_Cache_Error_History::record('scanner', 'source_search_cache_failed', 'Source scan completed, but its reusable source evidence could not be saved.', array('severity' => 'warning'));
        }
    }

    private function runtime_js_scan_discovery_read($file)
    {
        if (array_key_exists($file, $this->runtime_js_scan_discovery_content)) { return $this->runtime_js_scan_discovery_content[$file]; }
        $content = ultracache_guarded_asset_file_get_contents($file, 'js', 'runtime_js_source_discovery', true);
        if (!is_string($content)) { $this->runtime_js_scan_discovery_read_errors[$file] = 'Source file read failed; resume to retry.'; }
        // Per-request cache only; never store plugin source code in the queue.
        $this->runtime_js_scan_discovery_content[$file] = $content;
        return $content;
    }


    private function runtime_js_scan_discovery_roots()
    {
        $roots = $this->runtime_js_scan_theme_stage_roots();
        foreach ($this->runtime_js_scan_active_plugin_slugs() as $slug) {
            $dir = ultracache_plugin_root_dir($slug);
            $roots[] = array('dir' => $dir, 'uri' => ultracache_plugin_root_uri($slug), 'slug' => $slug, 'stage' => 'active plugin');
        }
        return $roots;
    }

    private function runtime_js_scan_discovery_begin()
    {
        $roots = $this->runtime_js_scan_discovery_roots();
        return array('roots' => $roots, 'pending' => array_column($roots, 'dir'), 'visited' => array(),
            'batch' => array(), 'candidates' => array(), 'suggestions' => array(), 'errors' => array(),
            'lookupTokens' => array(), 'filesRead' => 0, 'entriesVisited' => 0, 'errorCursor' => 0, 'phase' => 'inventory');
    }

    private function runtime_js_scan_discovery_path($path)
    {
        return untrailingslashit(wp_normalize_path((string) $path));
    }

    private function runtime_js_scan_discovery_files($root)
    {
        $root = trailingslashit($this->runtime_js_scan_discovery_path($root));
        if (is_array($this->runtime_js_scan_discovery_view)) {
            return array_values(array_filter($this->runtime_js_scan_discovery_view, static function ($file) use ($root) {
                return 0 === strpos(wp_normalize_path($file), $root);
            }));
        }
        // Legacy synchronous callers retain full coverage. The dashboard uses the resumable queue.
        $work = array('pending' => array(untrailingslashit($root)), 'visited' => array(), 'errors' => array(), 'entriesVisited' => 0);
        $files = array();
        do {
            $files = array_merge($files, $this->runtime_js_scan_discovery_next($work));
        } while (!empty($work['pending']));
        return $files;
    }

    private function runtime_js_scan_discovery_next(&$work)
    {
        $files = array();
        $until = microtime(true) + 0.4;
        while (!empty($work['pending']) && count($files) < 20 && microtime(true) < $until) {
            $entry = array_pop($work['pending']);
            if (is_array($entry)) {
                if ($entry['cursor'] >= count($entry['items'])) { continue; }
                $path = $entry['dir'] . '/' . $entry['items'][$entry['cursor']++];
                $work['pending'][] = $entry;
            } else { $path = $entry; }
            $path = $this->runtime_js_scan_discovery_path($path);
            ++$work['entriesVisited'];
            if (is_dir($path)) {
                $canonical = realpath($path);
                if (false === $canonical) { $work['errors'][$path] = 'Directory could not be resolved.'; continue; }
                $canonical = $this->runtime_js_scan_discovery_path($canonical);
                if (isset($work['visited'][$canonical])) { continue; }
                $items = @scandir($path);
                if (!is_array($items)) { $work['errors'][$path] = 'Directory could not be read; resume to retry.'; continue; }
                $work['visited'][$canonical] = true;
                // Git metadata is not installed theme/plugin source. Vendor, tests and deep trees are included.
                $items = array_values(array_diff($items, array('.', '..', '.git')));
                $work['pending'][] = array('dir' => $path, 'items' => $items, 'cursor' => 0);
            } elseif (!file_exists($path)) {
                $work['errors'][$path] = 'Selected source entry is unavailable; resume to retry or start a fresh scan after removing it.';
            } elseif (preg_match('/\.m?js$/i', $path)) {
                if (!is_file($path) || !is_readable($path)) { $work['errors'][$path] = 'Script could not be read; resume to retry.'; continue; }
                $files[] = $path;
            }
        }
        return $files;
    }

    private function runtime_js_scan_discovery_merge_suggestions(array $previous, array $incoming)
    {
        // Prefer a later, complete-context result to the provisional per-batch fallback.
        return $this->runtime_js_scan_finalize_suggestions(array_merge($incoming, $previous));
    }

    public function runtime_js_diagnostic_queue_run(WP_REST_Request $request)
    {
        $id = sanitize_text_field((string) $request->get_param('jobId'));
        $token = wp_generate_uuid4();
        $lock = 'ultracache_runtime_js_source:' . md5($id);
        if (!ultracache_acquire_lock($lock, $token, 90)) {
            $held = ultracache_get_lock($lock);
            if (!empty($held['token']) && ($held['expiresAt'] ?? 0) > time()) {
                $this->runtime_js_diagnostic_queue_delete_cache($id);
                return new WP_REST_Response($this->runtime_js_diagnostic_queue_response($this->runtime_js_diagnostic_queue_get_job($id)), 200);
            }
            return new WP_REST_Response(array('success' => false, 'message' => __('Source scan could not acquire its storage lock. Retry the queue.', 'ultracache')), 500);
        }
        try {
            $this->runtime_js_diagnostic_queue_delete_cache($id);
            $job = $this->runtime_js_diagnostic_queue_get_job($id);
            if (!is_array($job)) { return new WP_REST_Response(array('success' => false, 'message' => 'Diagnostic job not found.'), 404); }
            if ('running' !== $job['status'] || 'console' !== $job['scanType'] || empty($job['payload']['sourceWork'])) {
                return new WP_REST_Response($this->runtime_js_diagnostic_queue_response($job), 200);
            }
            $until = microtime(true) + 1.0;
            do {
                $payload = $job['payload'];
                $work = $payload['sourceWork'];
                // Ignore legacy provisional suppression state; raw errors still get analyzed.
                unset($work['resolvedFailures'], $work['jqueryContexts']);
                $errors = $payload['analysisErrors'];
                $scripts = $payload['analysisScripts'];
                if ('inventory' === $work['phase']) {
                    $errors = $this->runtime_js_scan_expand_abbreviated_stack_sources($errors, $scripts);
                    $payload['analysisErrors'] = $errors;
                }
                $analysis_errors = 'inventory' === $work['phase'] ? $errors : ($work['sourceErrors'] ?? $errors);
                if (empty($work['lookupTokens'])) {
                    foreach ($analysis_errors as $error) {
                        $message = (string) ($error['message'] ?? ''); $detail = (string) ($error['detail'] ?? '');
                        foreach (array_merge($this->runtime_js_scan_extract_missing_symbols_from_error($message, $detail), $this->runtime_js_scan_error_theme_lookup_tokens($message, $detail)) as $lookup) {
                            $work['lookupTokens'][(string) $lookup] = true;
                        }
                    }
                }
                if (empty($work['cacheChecked']) && !$work['filesRead'] && 'files' === $work['phase']) {
                    $this->runtime_js_scan_discovery_reuse($work, $analysis_errors, (string) ($payload['sourceSearchId'] ?? ''));
                }
                if ('files' === $work['phase'] && empty($work['batch'])) {
                    $work['batch'] = $this->runtime_js_scan_discovery_next($work);
                    $work['errorCursor'] = 0;
                    if (empty($work['pending']) && empty($work['batch'])) { $work['phase'] = 'reconcile'; $work['suggestions'] = $work['inventorySuggestions'] ?? array(); $work['errorCursor'] = 0; }
                }
                $view = 'inventory' === $work['phase'] ? array() : ('reconcile' === $work['phase'] ? array_keys($work['candidates']) : $work['batch']);
                $this->runtime_js_scan_discovery_view = $view;
                foreach ($view as $file) {
                    $content = $this->runtime_js_scan_discovery_read($file);
                    // Preserve matching providers AND consumers across batch boundaries, even when a
                    // provisional batch cannot yet produce a complete relationship/suggestion.
                    foreach ($work['lookupTokens'] as $lookup => $unused) {
                        if (is_string($content) && false !== stripos($content, $lookup)) { $work['candidates'][$file] = true; break; }
                    }
                }
                // Each accepted error is processed; the cursor continues on the next POST.
                $part = array_slice($analysis_errors, $work['errorCursor'], 10);
                $scan = array('suggestions' => array());
                if ('inventory' === $work['phase']) {
                    foreach ($part as $error) {
                        $finding = $this->build_runtime_js_scan_suggestions(array($error), $scripts);
                        $scan['suggestions'] = array_merge($scan['suggestions'], $finding['suggestions']);
                        // An explicit repair from this page is enough for a browser
                        // trial. Merely excluding the failing stack source is not.
                        $has_repair = (bool) array_filter($finding['suggestions'], static function ($item) {
                            return 'recommended' === ($item['confidence'] ?? '') && !empty($item['preferredTarget'])
                                && !empty($item['appendable']) && !in_array($item['symbol'] ?? '',
                                    array('runtime error stack source', 'persistent exact runtime source'), true);
                        });
                        if (!$has_repair) { $work['sourceErrors'][] = $error; }
                    }
                } else { $scan = $this->build_runtime_js_scan_suggestions($part, $scripts); }
                $work['suggestions'] = $this->runtime_js_scan_discovery_merge_suggestions($work['suggestions'], $scan['suggestions']);
                foreach ($scan['suggestions'] as $suggestion) {
                    foreach ($work['roots'] as $root) {
                        $url = (string) ($suggestion['definingScriptUrl'] ?? '');
                        $uri = trailingslashit((string) $root['uri']);
                        if (0 === strpos($url, $uri)) {
                            $candidate = $this->runtime_js_scan_local_file_path_from_script_src($url);
                            if ('' !== $candidate) { $work['candidates'][$candidate] = true; }
                        }
                    }
                }
                $work['errorCursor'] += count($part);
                $done = false;
                if ($work['errorCursor'] >= count($analysis_errors)) {
                    if ('inventory' === $work['phase']) {
                        $work['inventorySuggestions'] = $work['suggestions'];
                        $work['errorCursor'] = 0;
                        if (empty($work['sourceErrors'])) {
                            $done = true; $work['pageEvidenceOnly'] = true; $work['pending'] = array();
                        } else { $work['phase'] = 'files'; $work['lookupTokens'] = array(); }
                    }
                    elseif ('reconcile' === $work['phase']) { $done = true; }
                    else {
                        $work['filesRead'] += count($work['batch']);
                        $work['batch'] = array();
                        $work['errorCursor'] = 0;
                        if (empty($work['pending'])) { $work['phase'] = 'reconcile'; $work['suggestions'] = $work['inventorySuggestions'] ?? array(); }
                    }
                }
                $coverage = array('scope' => !empty($work['pageEvidenceOnly']) ? 'Scripts and inline code present on the scanned page' : 'Active plugins, active child/parent theme; all JS/MJS including vendor and deep directories',
                    'pageEvidenceOnly' => !empty($work['pageEvidenceOnly']),
                    'filesScanned' => $work['filesRead'], 'entriesVisited' => $work['entriesVisited'],
                    'sourceSearchReused' => !empty($work['sourceSearchReused']),
                    'complete' => $done && empty($work['errors']), 'readErrors' => $work['errors']);
                $dashboard = array_merge($payload['consoleMetadata'], array('available' => true, 'source' => 'console-paste-runtime-engine',
                    'runtimeErrorCount' => count($errors), 'errors' => $errors, 'resourceErrors' => array(), 'resourceErrorCount' => 0,
                    'suggestions' => $work['suggestions'], 'suggestionCount' => count($work['suggestions']),
                    'missingCount' => count(array_filter($work['suggestions'], static function ($item) { return empty($item['alreadyExcluded']); })),
                    'scannedUrl' => $job['targetUrl'], 'scriptInventoryCount' => count($scripts),
                    'scriptInventorySummary' => $this->runtime_js_scan_inventory_summary($scripts), 'scanContext' => 'console-paste',
                    'analysisFinished' => $done, 'completed' => $done && empty($work['errors']), 'sourceCoverage' => $coverage));
                $work['errors'] = array_merge($work['errors'], $this->runtime_js_scan_discovery_read_errors);
                $coverage['readErrors'] = $work['errors'];
                $coverage['complete'] = $done && empty($work['errors']);
                $dashboard['sourceCoverage'] = $coverage;
                $dashboard['completed'] = $coverage['complete'];
                $dashboard['persistentListedFailureCount'] = count(array_filter($work['suggestions'], static function ($item) { return !empty($item['stillFailingWhileListed']); }));
                $dashboard['alreadyExcludedCount'] = count($work['suggestions']) - $dashboard['missingCount'];
                $work['hadReadFailure'] = !empty($work['hadReadFailure']) || ($done && !empty($work['errors']));
                $payload['sourceWork'] = $work;
                $message = !empty($work['pageEvidenceOnly']) ? sprintf('Page script analysis completed: %d browser errors; codebase search was not needed.', count($errors))
                    : sprintf('Source scan: %d script files; %d errors. %s', $work['filesRead'], count($errors),
                    $done ? (empty($work['errors']) ? 'Completed.' : 'Read failures remain; Resume retries them.') : 'Next batch continues automatically.');
                $changes = array('payload' => $payload, 'message' => $message,
                    'result' => $this->runtime_js_diagnostic_queue_result_from_scan($dashboard, array('errors' => $errors, 'scripts' => $scripts)),
                    'progress_current' => $done ? 100 : 50);
                if ($done) { $changes['status'] = empty($work['errors']) ? 'done' : 'failed'; $changes['finished_at'] = time(); }
                $job['payload'] = $payload;
                // Amortize WordPress bootstrap across ordinary small source batches.
                // Keep their complete provider/consumer reconciliation and bounded memory.
                $this->runtime_js_scan_discovery_view = null;
                $this->runtime_js_scan_jquery_provider_results = array();
                $this->runtime_js_scan_discovery_content = array();
                $this->runtime_js_scan_discovery_read_errors = array();
            } while (!$done && microtime(true) < $until);
            $saved = $this->runtime_js_diagnostic_queue_update_job($id, $changes, array('status' => 'running', 'scan_id' => $job['scanId']));
            if (!$saved) {
                // Pause/cancel may have won while this batch was computing. Never resurrect it.
                $this->runtime_js_diagnostic_queue_delete_cache($id);
                $saved = $this->runtime_js_diagnostic_queue_get_job($id);
                if (is_array($saved) && 'running' === $saved['status'] && $saved['scanId'] === $job['scanId']) {
                    return new WP_REST_Response(array('success' => false, 'message' => __('Could not save source scan progress. The previous cursor is retained; Resume retries it.', 'ultracache')), 500);
                }
            }
            if (is_array($saved) && 'done' === $saved['status']) { $this->runtime_js_scan_discovery_save_snapshot($saved['payload']['sourceWork']); }
            if (is_array($saved) && class_exists('Ultra_Cache_Error_History') && !empty($saved['payload']['sourceWork']['hadReadFailure'])) {
                $history_key = 'source-discovery:' . $id;
                if ('failed' === $saved['status']) {
                    Ultra_Cache_Error_History::record('scanner', 'source_read_failed', $message,
                        array('job_id' => $id, 'url' => $job['targetUrl'], 'detail' => wp_json_encode($work['errors'])), array(), $history_key, true);
                } elseif ('done' === $saved['status']) { Ultra_Cache_Error_History::resolve_key($history_key); }
            }
            return new WP_REST_Response($this->runtime_js_diagnostic_queue_response($saved), 200);
        } finally {
            $this->runtime_js_scan_discovery_view = null;
            $this->runtime_js_scan_jquery_provider_results = array();
            $this->runtime_js_scan_discovery_content = array();
            $this->runtime_js_scan_discovery_read_errors = array();
            ultracache_release_lock($lock, $token);
        }
    }

    private function runtime_js_scan_normalize_functional_checks($checks)
    {
        $out = array();
        foreach ((array) $checks as $check) {
            if (!is_array($check)) { continue; }
            $item = array();
            foreach (array('id', 'adapter', 'status', 'action', 'expected', 'before', 'after', 'reason', 'source', 'viewport') as $key) {
                $item[$key] = sanitize_text_field((string) ($check[$key] ?? ''));
            }
            $item['testScope'] = 'Programmatic DOM/JS interaction; trusted user input and visual correctness are not certified.';
            $out[] = $item;
        }
        return $out;
    }
}
