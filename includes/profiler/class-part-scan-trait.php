<?php
/** Explicit part analysis in the existing owner-scoped diagnostic SQL jobs. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cookie-scan-comparison.php';
require_once __DIR__ . '/class-part-delivery-analysis.php';
require_once __DIR__ . '/class-part-browser-measurement-trait.php';

trait Ultra_Cache_Part_Scan_Trait
{
    use Ultra_Cache_Part_Browser_Measurement_Trait;
    /** Declared dependencies for actually observed parts; never inferred cookie reads. */
    public function part_scan_cookie_dependencies()
    {
        global $wpdb;
        if (!$this->ensure_runtime_js_diagnostic_queue_table()) { return array(); }
        $id = (string) $wpdb->get_var($wpdb->prepare('SELECT job_id FROM %i WHERE scan_type=%s AND status=%s AND job_id LIKE %s ORDER BY updated_at DESC,job_id DESC LIMIT 1',
            $this->runtime_js_diagnostic_queue_table_name(), 'part-site', 'done', $wpdb->esc_like('ps' . get_current_user_id() . '_') . '%'));
        $job = $this->part_scan_job($id);
        if (!$job) { return array(); }
        $review_required = !isset($job['payload']['decisionContext']) || !hash_equals($job['payload']['decisionContext'],
            Ultra_Cache_Cookie_Policy_Editor::decision_context(Ultra_Cache_WP::get_dashboard_settings()));
        $result = array();
        foreach ($job['payload']['catalogue'] as $part) {
            if (empty($job['result']['findings'][$part['id']])) { continue; }
            $result[] = array('id' => $part['id'], 'label' => $part['label'], 'scope' => $part['scope'],
                'cookieNames' => $part['cookieNames'] ?? array(), 'cookiePrefixes' => $part['cookiePrefixes'] ?? array(),
                'fullRequestContext' => !empty($part['requiresFullRequestContext']),
                'basis' => 'provider-declaration-and-observed-part', 'scanId' => $job['id'], 'reviewRequired' => $review_required);
        }
        return $result;
    }

    /** Alternatives are drafts; changing delivery never silently changes scope or TTL. */
    private function part_scan_delivery_proposals(array $job, array $settings)
    {
        if ($job['status'] !== 'done') { return array(); }
        // Source classifications describe the cookie/provider context sampled
        // by this scan. Do not turn old evidence into a new policy suggestion.
        if (!isset($job['payload']['decisionContext']) || !hash_equals($job['payload']['decisionContext'],
            Ultra_Cache_Cookie_Policy_Editor::decision_context($settings))) { return array(); }
        $proposals = array();
        foreach ($job['payload']['catalogue'] as $part) {
            $cases = $job['result']['findings'][$part['id']] ?? array();
            if (!$cases) { continue; }
            $delivered = array();
            foreach ($job['result']['delivery'] ?? array() as $page) {
                foreach ($page['fragments'][$part['id']] ?? array() as $sample) { $delivered[] = $sample; }
            }
            $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($part['id']);
            $proposals[$part['id']] = Ultra_Cache_Part_Delivery_Analysis::proposal($part, $cases, $delivered, $settings,
                $this->part_measurement_capabilities($definition));
            $measurement = $job['result']['browserMeasurements'][$part['id']] ?? array();
            $fastest = Ultra_Cache_Part_Delivery_Analysis::fastest($measurement['cycles'] ?? array(), $this->part_measurement_context($settings, $part['id']));
            if ($fastest && !empty($proposals[$part['id']]['availability'][$fastest]['available'])) {
                $proposals[$part['id']]['recommendation'] = $fastest;
                $proposals[$part['id']]['status'] = 'measured';
                $proposals[$part['id']]['speedCompared'] = true;
                continue;
            }
            $candidate = $measurement['candidate'] ?? array(); $comparison = $measurement['comparison'] ?? array();
            $winner = $comparison['winner'] ?? null;
            if ($winner && ($candidate['mode'] ?? '') === $proposals[$part['id']]['current']
                && ($candidate['context'] ?? '') === $this->part_measurement_context($settings, $part['id'])
                && !empty($proposals[$part['id']]['availability'][$winner]['available'])) {
                $proposals[$part['id']]['recommendation'] = $winner;
                $proposals[$part['id']]['status'] = 'measured';
                $proposals[$part['id']]['reason'] = $comparison['reason'];
                $proposals[$part['id']]['speedCompared'] = true;
            }
        }
        return $proposals;
    }
    private function part_scan_job($id, $owner = null)
    {
        $owner = null === $owner ? get_current_user_id() : $owner;
        if (!is_string($id) || !preg_match('/\Aps[0-9]+_[a-f0-9]{32}\z/D', $id)) { return null; }
        $job = $this->runtime_js_diagnostic_queue_get_job($id, false);
        return $job && $job['scanType'] === 'part-site' && ($job['payload']['owner'] ?? null) === $owner ? $job : null;
    }

    private function part_scan_response(array $job, array $extra = array())
    {
        $payload = $job['payload'];
        $settings = Ultra_Cache_WP::get_dashboard_settings();
        $review_required = !isset($payload['decisionContext']) || !hash_equals($payload['decisionContext'],
            Ultra_Cache_Cookie_Policy_Editor::decision_context($settings));
        $task = $payload['tasks'][$payload['cursor']] ?? null;
        $current = null;
        if ($task && !in_array($job['status'], array('done', 'cancelled', 'failed'), true)) {
            $index = $task['target'] ?? 0;
            $parts = array_column($payload['catalogue'], 'label', 'id');
            $current = array(
                // Fragment URLs can carry signed descriptors: expose the parent page only.
                'url' => $payload['targets'][$index]['url'],
                'label' => $payload['targets'][$index]['label'],
                'number' => $index + 1, 'count' => count($payload['targets']),
                'operation' => $task['operation'] ?? 'source',
                'visitor' => $task['visitor'], 'repeat' => $task['repeat'] ?? null,
                'prime' => !empty($task['prime']),
                'parts' => array_values(array_intersect_key($parts, array_fill_keys($task['components'] ?? array(), true))),
            );
        }
        return new WP_REST_Response(array('success' => true, 'work' => array(
            'id' => $job['id'], 'status' => $job['status'], 'message' => $job['message'],
            'progress' => $job['progressCurrent'], 'updatedAt' => $job['updatedAt'],
            'targets' => $job['payload']['targets'], 'cursor' => $job['payload']['cursor'],
            'total' => count($job['payload']['tasks']), 'findings' => $job['result']['findings'] ?? array(),
            'currentTask' => $current,
            'failures' => $job['result']['failures'] ?? array(),
            'delivery' => $job['result']['delivery'] ?? array(),
            'deliveryProposals' => $this->part_scan_delivery_proposals($job, $settings),
            'browserMeasurements' => $job['result']['browserMeasurements'] ?? array(),
            'frontendOptimization' => isset($job['result']['frontendOptimization'])
                ? $this->frontend_optimization_public_state($job['result']['frontendOptimization']) : null,
            'frontendOptimizationContext' => $this->frontend_optimization_fingerprint($settings),
            'measurementPending' => isset($job['result']['measurementPending'])
                ? array_intersect_key($job['result']['measurementPending'], array_flip(array('id', 'component', 'mode', 'kind', 'phase'))) : null,
            'reviewRequired' => $review_required,
            'catalogue' => $job['payload']['catalogue'],
            'mode' => $job['payload']['mode'] ?? 'quick',
            'contexts' => $job['payload']['contexts'] ?? array('anonymous'),
            'targetLimit' => 40,
            'limits' => array('Source callback output is compared, separately from browser DOM or visual appearance.',
                'Anonymous HTTP visitors use independent observed server-cookie inputs; JavaScript-only consent states are not exercised.',
                'Registered parts without observations may be unused, outside the sample, or rendered outside the instrumented callbacks. They are not proven unused.',
                'Only natural widget, shortcode and dynamic-block callbacks are timed. Direct theme PHP calls may not cross these boundaries.',
                'Logged-in samples, when selected, use the current administrator session. Cart, wishlist and consent are not changed by the scan.',
                'Repeated source requests keep the same cookie inputs; application state can still change.',
                'Callback timings include nested work. Do not add parent and child times together.',
                'A matching sample does not prove behavior for untested visitors, pages or application states.')),
            'detail' => $extra), 200);
    }

    public function part_scan_read(WP_REST_Request $request)
    {
        $id = (string) $request->get_param('jobId');
        if ('' === $id) {
            global $wpdb;
            if (!$this->ensure_runtime_js_diagnostic_queue_table()) { return new WP_REST_Response(array('success' => true, 'work' => null)); }
            $id = (string) $wpdb->get_var($wpdb->prepare('SELECT job_id FROM %i WHERE scan_type=%s AND job_id LIKE %s ORDER BY updated_at DESC,job_id DESC LIMIT 1',
                $this->runtime_js_diagnostic_queue_table_name(), 'part-site', $wpdb->esc_like('ps' . get_current_user_id() . '_') . '%'));
            if ('' === $id) { return new WP_REST_Response(array('success' => true, 'work' => null)); }
        }
        $job = $this->part_scan_job($id);
        if (!$job) { return new WP_Error('part_scan_not_found', 'Part analysis was not found.', array('status' => 404)); }
        $sample_id = (string) $request->get_param('sampleId');
        if ('' !== $sample_id) {
            $sample = $this->runtime_js_diagnostic_queue_get_job($sample_id, false);
            if (!$sample || $sample['scanType'] !== 'part-sample' || ($sample['payload']['parentId'] ?? null) !== $job['id']
                || ($sample['payload']['owner'] ?? null) !== get_current_user_id()) {
                return new WP_Error('part_scan_sample_not_found', 'The owner-scoped sample was not found.', array('status' => 404));
            }
            // Raw callback HTML is returned only by an explicit same-owner read.
            return $this->part_scan_response($job, array('sample' => $sample['result']));
        }
        return $this->part_scan_response($job);
    }

    public function part_scan_work(WP_REST_Request $request)
    {
        $operation = (string) $request->get_param('operation');
        if ('start' === $operation) { return $this->part_scan_start($request); }
        $job = $this->part_scan_job((string) $request->get_param('jobId'));
        if (!$job) { return new WP_Error('part_scan_not_found', 'Part analysis was not found.', array('status' => 404)); }
        if (0 === strpos($operation, 'optimize-')) { return $this->frontend_optimization_work($request, $job); }
        if (in_array($operation, array('measure-start', 'measure-prepare', 'measure-save', 'measure-cancel'), true)) {
            return $this->part_scan_measurement($request, $job);
        }
        if ('cancel' === $operation) {
            if (in_array($job['status'], array('done', 'cancelled'), true)) { return $this->part_scan_response($job); }
            $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'cancelled',
                'message' => 'Part analysis cancelled. Completed evidence was retained; settings were not changed.', 'finished_at' => time()),
                array('status' => $job['status'], 'scan_id' => $job['scanId']));
            return $saved ? $this->part_scan_response($saved) : new WP_Error('part_scan_changed', 'Part analysis changed.', array('status' => 409));
        }
        if ('step' !== $operation) { return new WP_Error('part_scan_operation', 'Unknown part analysis operation.', array('status' => 400)); }
        if ($job['status'] === 'capturing' || in_array($job['status'], array('done', 'cancelled', 'failed'), true)) { return $this->part_scan_response($job); }
        return $this->part_scan_step($job);
    }

    private function part_scan_start(WP_REST_Request $request)
    {
        $mode = (string) ($request->get_param('mode') ?: 'quick');
        if (!in_array($mode, array('quick', 'extensive'), true)) {
            return new WP_Error('part_scan_mode', 'Choose Quick or Extensive analysis.', array('status' => 400));
        }
        $include_session = true === $request->get_param('includeSession');
        if ($include_session && $mode !== 'extensive') {
            return new WP_Error('part_scan_context', 'Current-session observations require Extensive analysis.', array('status' => 400));
        }
        $plan = $this->cookie_scan_targets($request)->get_data();
        if ($mode === 'extensive') { $plan['targets'] = $this->part_scan_extensive_targets($plan['targets']); }
        $selected = (array) $request->get_param('targets');
        $additional = (array) $request->get_param('additionalUrls');
        if ($mode !== 'extensive' && $additional) { return new WP_Error('part_scan_targets', 'Additional URLs require Extensive analysis.', array('status' => 400)); }
        foreach (array_diff(array_unique(array_merge($selected, $additional)), array_column($plan['targets'], 'url')) as $url) {
            $normalized = ultracache_runtime_js_scan_normalize_target_url($url);
            $id = '' !== $normalized ? url_to_postid($normalized) : 0; $post = $id ? get_post($id) : null;
            if (!$post || !is_post_publicly_viewable($post) || '' !== $post->post_password
                || ultracache_runtime_js_scan_normalize_target_url(get_permalink($post)) !== $normalized) {
                return new WP_Error('part_scan_targets', 'Choose public sample URLs or a canonical public post URL.', array('status' => 400));
            }
            $plan['targets'][] = array('url' => $normalized, 'label' => wp_strip_all_tags(get_the_title($post)), 'role' => 'selected-post');
        }
        $selected = array_map('ultracache_runtime_js_scan_normalize_target_url', $selected);
        $targets = array_values(array_filter($plan['targets'], static fn($target) => !$selected || in_array($target['url'], $selected, true) || in_array($target['url'], $additional, true)));
        if (!$targets || array_diff($selected, array_column($targets, 'url'))) {
            return new WP_Error('part_scan_targets', 'Choose the listed public sample URLs.', array('status' => 400));
        }
        if (count($targets) > 40) { return new WP_Error('part_scan_targets', 'Choose at most 40 sample URLs per analysis.', array('status' => 400)); }
        $owner = get_current_user_id(); $id = 'ps' . $owner . '_' . bin2hex(random_bytes(16));
        $tasks = array();
        foreach (array('A', 'B') as $visitor) { $tasks[] = array('prime' => true, 'url' => $targets[0]['url'], 'visitor' => $visitor); }
        foreach ($targets as $index => $target) {
            foreach (array('A', 'B') as $visitor) {
                foreach (array(1, 2) as $repeat) { $tasks[] = array('prime' => false, 'target' => $index, 'url' => $target['url'], 'visitor' => $visitor, 'repeat' => $repeat); }
            }
            $tasks[] = array('operation' => 'delivery-page', 'target' => $index, 'url' => $target['url'], 'visitor' => 'A');
            if ($include_session) {
                foreach (array(1, 2) as $repeat) { $tasks[] = array('prime' => false, 'target' => $index, 'url' => $target['url'], 'visitor' => 'L', 'repeat' => $repeat); }
            }
        }
        $job = $this->runtime_js_diagnostic_queue_insert_job(array('job_id' => $id, 'scan_type' => 'part-site',
            'scan_id' => $id, 'status' => 'running', 'target_url' => $targets[0]['url'], 'progress_current' => 0,
            'message' => 'Part analysis planned. No settings were changed.',
            'payload' => array('owner' => $owner, 'targets' => $targets, 'tasks' => $tasks, 'cursor' => 0, 'samples' => array(),
                'mode' => $mode, 'contexts' => $include_session ? array('anonymous', 'logged-in') : array('anonymous'),
                'settingsIdentity' => Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings()),
                'decisionContext' => Ultra_Cache_Cookie_Policy_Editor::decision_context(Ultra_Cache_WP::get_dashboard_settings()),
                'jars' => array('A' => array(), 'B' => array()), 'policyDigest' => $plan['policyDigest'],
                'catalogue' => Ultra_Cache_Varnish_ESI_Registry::instance()->get_component_summaries()),
            'result' => array('findings' => array(), 'failures' => array(), 'delivery' => array())));
        return $job ? $this->part_scan_response($job) : new WP_Error('part_scan_storage', 'Part analysis could not be stored.', array('status' => 500));
    }

    /** Bounded on-demand discovery of real content, templates and archives; never render unused registrations. */
    private function part_scan_extensive_targets(array $targets)
    {
        $seen = array_fill_keys(array_column($targets, 'url'), true);
        $add = static function ($url, $label, $role) use (&$targets, &$seen) {
            if (is_wp_error($url) || count($targets) >= 40) { return; }
            $url = ultracache_runtime_js_scan_normalize_target_url((string) $url);
            if ('' === $url || isset($seen[$url])) { return; }
            $seen[$url] = true; $targets[] = array('url' => $url, 'label' => wp_strip_all_tags($label), 'role' => $role);
        };
        foreach (get_post_types(array('public' => true), 'objects') as $type) {
            if (empty($type->publicly_queryable) || 'attachment' === $type->name || count($targets) >= 40) { continue; }
            // Include page templates before repeating the default page layout.
            $posts = get_posts(array('post_type' => $type->name, 'post_status' => 'publish', 'posts_per_page' => $type->name === 'page' ? 20 : 3,
                'orderby' => 'ID', 'order' => 'DESC', 'has_password' => false, 'no_found_rows' => true, 'suppress_filters' => false));
            $templates = array();
            foreach ($posts as $post) {
                if (!is_post_publicly_viewable($post) || '' !== $post->post_password) { continue; }
                $template = get_page_template_slug($post) ?: 'default';
                if ($type->name === 'page' && isset($templates[$template])) { continue; }
                $templates[$template] = true;
                $add(get_permalink($post), get_the_title($post) . ' · ' . $type->labels->singular_name . ' · ' . $template, 'extended-content');
            }
            if ($type->has_archive) { $add(get_post_type_archive_link($type->name), $type->labels->name, 'extended-archive'); }
        }
        foreach (get_taxonomies(array('public' => true), 'objects') as $taxonomy) {
            if (empty($taxonomy->publicly_queryable) || count($targets) >= 40) { continue; }
            $terms = get_terms(array('taxonomy' => $taxonomy->name, 'hide_empty' => true, 'number' => 2, 'orderby' => 'count', 'order' => 'DESC'));
            if (is_wp_error($terms)) { continue; }
            foreach ($terms as $term) { $add(get_term_link($term), $taxonomy->labels->singular_name . ' · ' . $term->name, 'extended-taxonomy'); }
        }
        return $targets;
    }

    /** Called exclusively by the authenticated diagnostic source entry. */
    public function begin_part_scan_observation($id, $token, $url)
    {
        if (!ultracache_is_authenticated_internal_request('warm') || 'raw-v1' !== ultracache_server_value('HTTP_X_ULTRACACHE_WARM_SOURCE')
            || !is_string($id) || !preg_match('/\Apt[0-9]+_[a-f0-9]{40}\z/D', $id)
            || !ultracache_runtime_js_scan_verify_token($token, $id, $url, $grant, 'part-observation')) { return false; }
        $sample = $this->runtime_js_diagnostic_queue_get_job($id, false);
        if (!$sample || $sample['scanType'] !== 'part-sample' || $sample['status'] !== 'capturing'
            || ultracache_runtime_js_scan_target_identity_url($sample['payload']['url'] ?? '') !== ultracache_runtime_js_scan_target_identity_url($url)
            || !user_can($sample['payload']['owner'] ?? 0, 'manage_options')) { return false; }
        $parent = $this->part_scan_job($sample['payload']['parentId'], $sample['payload']['owner']);
        if (!$parent || $parent['status'] !== 'capturing' || $parent['scanId'] !== $sample['payload']['parentClaim']) { return false; }
        require_once __DIR__ . '/class-part-observations.php';
        return Ultra_Cache_Part_Observations::begin(function (array $observed) use ($sample, $parent) {
            $current = $this->part_scan_job($parent['id'], $sample['payload']['owner']);
            if (!$current || $current['status'] !== 'capturing' || $current['scanId'] !== $sample['payload']['parentClaim']) { return; }
            $this->runtime_js_diagnostic_queue_update_job($sample['id'], array('status' => 'done', 'result' => $observed,
                'finished_at' => time(), 'message' => 'Natural callback output and timing captured.'),
                array('status' => 'capturing', 'scan_id' => $sample['scanId']));
        });
    }

    private function part_scan_step(array $job)
    {
        if (($job['payload']['policyDigest'] ?? '') !== Ultra_Cache_WP::get_settings()['cookie_policy_digest']) {
            return new WP_Error('part_scan_policy_changed', 'The cookie policy changed. Start a new comparable analysis.', array('status' => 409));
        }
        if (isset($job['payload']['settingsIdentity']) && !hash_equals($job['payload']['settingsIdentity'],
            Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings()))) {
            return new WP_Error('part_scan_settings_changed', 'Frontend settings changed. Start a new comparable analysis.', array('status' => 409));
        }
        $cursor = $job['payload']['cursor']; $task = $job['payload']['tasks'][$cursor];
        $claim = 'psc_' . bin2hex(random_bytes(16));
        $claimed = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => 'capturing', 'scan_id' => $claim,
            'message' => 'Observing natural page callbacks: visitor ' . $task['visitor'] . ' · ' . $task['url']),
            array('status' => 'running', 'scan_id' => $job['scanId']));
        if (!$claimed) { return new WP_Error('part_scan_busy', 'Another analysis step owns this work.', array('status' => 409)); }
        if (($task['operation'] ?? 'source') !== 'source') { return $this->part_scan_delivery_step($job, $task, $claim); }
        $id = 'pt' . $job['payload']['owner'] . '_' . sha1($job['id'] . ':' . $cursor);
        $sample = $this->runtime_js_diagnostic_queue_insert_job(array('job_id' => $id, 'scan_type' => 'part-sample',
            'scan_id' => $claim, 'status' => 'capturing', 'target_url' => $task['url'],
            'payload' => array('parentId' => $job['id'], 'owner' => $job['payload']['owner'], 'url' => $task['url'], 'parentClaim' => $claim, 'task' => $task)));
        $payload = $job['payload']; $result = $job['result'];
        try {
            if (!$sample) { throw new RuntimeException('The observation sample could not be stored.'); }
            $session = $task['visitor'] === 'L';
            $cookies = $session ? $this->cookie_scan_request_cookies() : $this->part_scan_cookie_inputs($payload['jars'][$task['visitor']], $task['url']);
            if (is_wp_error($cookies)) { throw new RuntimeException($cookies->get_error_message()); }
            if ($session) {
                // Credentials stay request-local; persist only a keyed fingerprint.
                ksort($cookies, SORT_STRING); $fingerprint = wp_hash(wp_json_encode($cookies), 'auth');
                if (isset($payload['sessionFingerprint']) && !hash_equals($payload['sessionFingerprint'], $fingerprint)) {
                    throw new RuntimeException('The selected session cookies changed. Start a new comparable analysis.');
                }
                $payload['sessionFingerprint'] = $fingerprint;
            }
            $token = ultracache_runtime_js_scan_mint_token($id, $task['url'], 'manual', 'part-observation');
            $captured = Ultra_Cache_Engine::get_instance()->capture_cookie_scan_source($task['url'], $cookies, array('sample' => $id, 'token' => $token));
            if (empty($captured['success'])) { throw new RuntimeException($captured['message'] ?? 'The source render failed.'); }
            $observed = $this->runtime_js_diagnostic_queue_get_job($id, false);
            if (!$observed || $observed['status'] !== 'done' || ($observed['result']['loginContext'] ?? null) !== ($session ? 'logged-in' : 'anonymous')
                || ($session && ($observed['result']['userId'] ?? 0) !== $payload['owner'])) {
                throw new RuntimeException('The selected callback login context was not confirmed.');
            }
            $catalogue = array_column($payload['catalogue'], null, 'id');
            foreach ($observed['result']['catalogue'] ?? array() as $component) {
                // Never downgrade an already established personal declaration.
                if (!isset($catalogue[$component['id']]) || ($catalogue[$component['id']]['scope'] ?? '') !== 'private'
                    || ($component['scope'] ?? '') === 'private') { $catalogue[$component['id']] = $component; }
            }
            $payload['catalogue'] = array_values($catalogue);
            if ($task['prime']) { $payload['jars'][$task['visitor']] = $this->part_scan_cookie_jar($captured['responseCookieFields'] ?? array(), $task['url']); }
            $payload['samples'][$cursor] = $id;
        } catch (Throwable $error) {
            $result['failures'][] = array('url' => $task['url'], 'visitor' => $task['visitor'], 'context' => $task['visitor'] === 'L' ? 'logged-in' : 'anonymous', 'message' => $error->getMessage());
            if ($sample) { $this->runtime_js_diagnostic_queue_update_job($id, array('status' => 'failed',
                'message' => $error->getMessage(), 'finished_at' => time()), array('scan_id' => $claim)); }
        }
        if (empty($task['prime']) && $task['visitor'] === 'B' && $task['repeat'] === 2) {
            $cases = $this->part_scan_compare_target($payload, $task['target']);
            foreach ($cases as $component => $case_rows) { $result['findings'][$component] = array_merge($result['findings'][$component] ?? array(), $case_rows); }
        }
        if ($task['visitor'] === 'L' && $task['repeat'] === 2) {
            foreach ($this->part_scan_compare_target($payload, $task['target'], 'logged-in') as $component => $case_rows) {
                $result['findings'][$component] = array_merge($result['findings'][$component] ?? array(), $case_rows);
            }
        }
        $payload['cursor'] = $cursor + 1; $done = $payload['cursor'] >= count($payload['tasks']);
        $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => $done ? 'done' : 'running',
            'scan_id' => $job['id'], 'payload' => $payload, 'result' => $result, 'finished_at' => $done ? time() : 0,
            'progress_current' => max($job['progressCurrent'], (int) floor(100 * $payload['cursor'] / count($payload['tasks']))),
            'message' => $done ? ($result['failures'] ? 'Analysis completed with gaps. Settings were not changed.' : 'Analysis completed. Settings were not changed.') : 'Observation saved. Continuing the selected analysis.'),
            array('status' => 'capturing', 'scan_id' => $claim));
        return $saved ? $this->part_scan_response($saved) : new WP_Error('part_scan_changed', 'Analysis was cancelled or changed during capture.', array('status' => 409));
    }

    /** Wire-preserving, source-scoped observed cookies; never manufacture visitor values. */
    private function part_scan_cookie_jar(array $fields, $url)
    {
        $origin = wp_parse_url($url); $jar = array(); $now = time();
        foreach ($fields as $field) {
            if (!is_string($field) || '' === $field) { continue; }
            $segments = explode(';', $field); $pair = explode('=', array_shift($segments), 2);
            if (count($pair) !== 2 || !ultracache_cookie_policy_valid_name(trim($pair[0]))) { continue; }
            $attributes = array();
            foreach ($segments as $segment) { $pieces = explode('=', trim($segment), 2); $attributes[strtolower($pieces[0])] = $pieces[1] ?? ''; }
            $host = strtolower($origin['host']); $domain = strtolower(ltrim($attributes['domain'] ?? $host, '.'));
            if ($host !== $domain && !str_ends_with($host, '.' . $domain)) { continue; }
            $path = $attributes['path'] ?? rtrim(str_replace('\\', '/', dirname($origin['path'] ?? '/')), '/');
            if (!str_starts_with($path, '/')) { $path = '/'; } if ('' === $path) { $path = '/'; }
            $expires = isset($attributes['expires']) ? strtotime($attributes['expires']) : null;
            if (isset($attributes['max-age']) && preg_match('/\A-?[0-9]+\z/D', $attributes['max-age'])) {
                $age = (int) $attributes['max-age']; $expires = $age <= 0 ? 0 : ($age > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $age);
            }
            $name = trim($pair[0]);
            $jar[$domain . '|' . $path . '|' . $name] = array('name' => $name, 'value' => trim($pair[1]), 'domain' => $domain,
                'hostOnly' => !isset($attributes['domain']), 'path' => $path, 'secure' => isset($attributes['secure']),
                'expires' => is_int($expires) ? $expires : null);
        }
        return array_values($jar);
    }

    private function part_scan_cookie_inputs(array $jar, $url)
    {
        $target = wp_parse_url($url); $host = strtolower($target['host']); $path = $target['path'] ?? '/'; $cookies = array();
        foreach ($jar as $cookie) {
            if (is_int($cookie['expires']) && $cookie['expires'] <= time()) { continue; }
            if ($cookie['secure'] && ($target['scheme'] ?? '') !== 'https') { continue; }
            if ($host !== $cookie['domain'] && ($cookie['hostOnly'] || !str_ends_with($host, '.' . $cookie['domain']))) { continue; }
            $prefix = $cookie['path'];
            if ($path !== $prefix && !(str_starts_with($path, $prefix) && (str_ends_with($prefix, '/') || substr($path, strlen($prefix), 1) === '/'))) { continue; }
            if (isset($cookies[$cookie['name']]) && $cookies[$cookie['name']] !== $cookie['value']) {
                return new WP_Error('part_scan_ambiguous_cookie', 'Observed same-name cookies have different matching values. These inputs cannot be represented as a single request cookie map.');
            }
            $cookies[$cookie['name']] = $cookie['value'];
        }
        return $cookies;
    }

    /** Compare repeated natural appearances only within the same actual public context. */
    private function part_scan_compare_target(array $payload, $target, $context = 'anonymous')
    {
        $samples = array(); $appearances = array(); $contexts = array();
        foreach ($payload['tasks'] as $index => $task) {
            if (($task['operation'] ?? 'source') !== 'source' || !empty($task['prime']) || ($task['target'] ?? null) !== $target || !isset($payload['samples'][$index])) { continue; }
            if (($task['visitor'] === 'L') !== ($context === 'logged-in')) { continue; }
            $sample = $this->runtime_js_diagnostic_queue_get_job($payload['samples'][$index], false);
            if (!$sample || $sample['status'] !== 'done') { continue; }
            $state = $task['visitor'] . $task['repeat']; $contexts[$state] = $sample['result']['publicContext'] ?? null;
            foreach ($sample['result']['parts'] ?? array() as $part) {
                $key = $part['component'] . ':' . $part['appearance'];
                $appearances[$key] = array('component' => $part['component'], 'appearance' => $part['appearance'], 'kind' => $part['kind']);
                $samples[$key][$state] = array('id' => $sample['id'], 'part' => $part);
            }
        }
        $same_context = count($contexts) === 4 && !in_array(null, $contexts, true) && count(array_unique($contexts)) === 1;
        $cases = array();
        foreach ($appearances as $key => $identity) {
            $observations = $samples[$key]; $baseline = array(); $candidate = array(); $metrics = array(); $references = array();
            foreach ($context === 'logged-in' ? array('L1', 'L2') : array('A1', 'A2', 'B1', 'B2') as $state) {
                $observation = $observations[$state] ?? null; $part = $observation['part'] ?? array();
                if (isset($part['renderMs']) && is_numeric($part['renderMs'])) {
                    $metrics[] = array('state' => $state, 'renderMs' => $part['renderMs'], 'bytes' => $part['bytes'], 'complete' => $part['complete'], 'error' => $part['error'] ?? null);
                }
                if (empty($part['complete']) || !is_string($part['html'] ?? null)) { continue; }
                if ($state[0] === 'A' || $state[0] === 'L') { $baseline[] = $part['html']; } else { $candidate[] = $part['html']; }
                $references[$state] = array('sampleId' => $observation['id'], 'appearance' => $part['appearance']);
            }
            $assessment = Ultra_Cache_Cookie_Scan_Comparison::assess($baseline, $candidate);
            $status = $assessment['status'] === 'insufficient-samples' ? 'insufficient-samples'
                : ($same_context ? $assessment['status'] : 'public-contexts-differ');
            $text = array(
                'same-html' => 'Callback output matched in four repeated renders across two anonymous visitors. Untested states remain unverified.',
                'different-html' => 'Repeated output was stable for each visitor but differed between visitors. Review the changed source; this does not alone distinguish personal content from another public selector.',
                'variable-renders' => 'Output changed even in repeated requests with the same cookie inputs. The differences cannot be attributed to the visitor alone.',
                'insufficient-samples' => 'This appearance was not confirmed in all four repeated renders. Its visitor dependence remains unverified.',
                'public-contexts-differ' => 'The source requests did not establish one identical public cookie context. Do not infer personal content from these differences.',
            );
            if ($context === 'logged-in') {
                $delta = count($baseline) === 2 ? Ultra_Cache_Cookie_Scan_Comparison::compare($baseline[0], $baseline[1]) : null;
                $status = null === $delta ? 'insufficient-samples' : ($delta['identical'] ? 'same-session-html' : 'variable-session-renders');
                $text['same-session-html'] = 'Output matched in two renders of the current logged-in session. Other users and personal states were not compared.';
                $text['variable-session-renders'] = 'Output changed between repeated renders of the current logged-in session. Review the differences; this alone does not establish visitor dependence.';
                $assessment = array('comparison' => $delta, 'baselineRepeats' => array(), 'candidateRepeats' => array());
            }
            $comparison = $assessment['comparison'];
            $catalogue = array_column($payload['catalogue'], null, 'id');
            $declared_private = ($catalogue[$identity['component']]['scope'] ?? '') === 'private';
            $cases[$identity['component']][] = array('url' => $payload['targets'][$target]['url'], 'appearance' => $identity['appearance'],
                'context' => $context,
                'kind' => $identity['kind'], 'status' => $status, 'finding' => $text[$status],
                'proposal' => $declared_private ? (($catalogue[$identity['component']]['scopeSource'] ?? '') === 'operator'
                    ? 'Keep the operator-selected Private policy unless you deliberately change Cache scope. The scan does not change your choice.'
                    : 'Keep the provider-declared Private policy. Matching anonymous output does not test populated personal state.')
                    : ($status === 'same-html' ? 'Public for the tested inputs; untested states remain unverified.' : 'Review; keep the current choice.'),
                'metrics' => $metrics, 'references' => $references, 'comparison' => $comparison,
                'baselineRepeats' => $assessment['baselineRepeats'], 'candidateRepeats' => $assessment['candidateRepeats'],
                'cache' => array('varnish' => 'BYPASS-DIAGNOSTIC', 'fragment' => 'NOT-USED'));
        }
        return $cases;
    }

    /** Ordinary delivery observations: no privileged source headers, Warm, purge or profiling. */
    private function part_scan_delivery_step(array $job, array $task, $claim)
    {
        $payload = $job['payload']; $result = $job['result']; $target_url = $payload['targets'][$task['target']]['url'];
        try {
            $public = ($task['scope'] ?? '') === 'public';
            $url = $task['url'];
            if (str_starts_with($url, '/')) { $url = ultracache_get_configured_site_origin() . $url; }
            if (!ultracache_is_strict_frontend_loopback_url($url)) { throw new RuntimeException('The observed delivery URL is not a local frontend URL.'); }
            $cookies = $public ? array() : $this->part_scan_cookie_inputs($payload['jars']['A'], $url);
            if (is_wp_error($cookies)) { throw new RuntimeException($cookies->get_error_message()); }
            $wire = array();
            foreach ($cookies as $name => $value) {
                if (preg_match('/[\x00-\x20\x7f;]/', $name . $value)) { throw new RuntimeException('An observed cookie cannot be represented in the delivery request.'); }
                $wire[] = $name . '=' . $value;
            }
            $started = hrtime(true);
            $response = ultracache_safe_loopback_remote_request($url, array('method' => 'GET', 'timeout' => 0, 'redirection' => 0,
                'user-agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'UltraCache-Part-Analysis'),
                'headers' => array('Accept' => ($task['scope'] ?? '') === 'private' ? 'application/json' : ultracache_get_html_request_accept(),
                    'Accept-Language' => (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 'Cookie' => implode('; ', $wire))), 'part_analysis_delivery');
            $elapsed = round((hrtime(true) - $started) / 1000000, 2);
            if (is_wp_error($response)) { throw new RuntimeException($response->get_error_message()); }
            if (200 !== wp_remote_retrieve_response_code($response)) { throw new RuntimeException('Ordinary delivery returned HTTP ' . wp_remote_retrieve_response_code($response) . '.'); }
            $header = static fn($name) => (string) wp_remote_retrieve_header($response, $name);
            $via = stripos($header('via'), 'varnish') !== false;
            $varnish = $header('x-webuzo-varnish') ?: ($via ? $header('x-cache') : '');
            $native_reuse = strtoupper($header('x-ultracache-fragment-reuse'));
            if ((!$via && '' === $header('x-varnish')) || !in_array($native_reuse, array('HIT', 'MISS'), true)) { $native_reuse = ''; }
            $proxy_hit = strtoupper($varnish) === 'HIT' || $native_reuse === 'HIT';
            $origin = $header('x-ultracache-fragment-cache'); $aggregate = $header('x-ultracache-private-cache');
            $measurement = array('observedAt' => time(), 'durationMs' => $elapsed, 'bytes' => strlen(wp_remote_retrieve_body($response)),
                'varnish' => $varnish ?: 'NOT-EXPOSED', 'ultraCacheHtml' => $header('x-ultra-cache') ?: 'NOT-EXPOSED',
                'nativeBatchReuse' => $native_reuse ?: 'NOT-EXPOSED',
                'fragment' => !ultracache_fragment_caching_enabled() ? 'OFF' : ($proxy_hit ? 'ORIGIN-NOT-MEASURED' : ($origin ?: ($aggregate ?: 'NOT-EXPOSED'))),
                'storedOriginFragmentOutcome' => $proxy_hit ? $origin : '',
                'privateBatchAggregate' => $aggregate, 'basis' => 'response-headers', 'newRenderMs' => null);
            if (!$proxy_hit && $origin !== 'HIT' && $aggregate !== 'HIT' && is_numeric($header('x-ultracache-esi-render-ms'))) {
                $measurement['newRenderMs'] = (float) $header('x-ultracache-esi-render-ms');
            }
            if ($task['operation'] === 'delivery-page') {
                if (stripos($header('content-type'), 'text/html') === false) { throw new RuntimeException('The delivered page was not HTML.'); }
                $result['delivery'][$target_url]['page'] = $measurement;
                $plan = Ultra_Cache_Engine::get_instance()->inspect_fragment_placements($target_url, wp_remote_retrieve_body($response));
                if (is_wp_error($plan)) { throw new RuntimeException($plan->get_error_message()); }
                foreach ($plan['public'] as $relative => $component) {
                    $payload['tasks'][] = array('operation' => 'delivery-fragment', 'target' => $task['target'], 'url' => $relative,
                        'scope' => 'public', 'components' => array($component), 'visitor' => 'A');
                }
                if ($plan['private']) {
                    $payload['tasks'][] = array('operation' => 'delivery-fragment', 'target' => $task['target'], 'url' => $plan['batch'],
                        'scope' => 'private', 'components' => array_values(array_unique($plan['private'])),
                        'expectedUrls' => array_keys($plan['private']), 'visitor' => 'A');
                }
            } else {
                if (($task['scope'] ?? '') === 'private') {
                    $body = json_decode(wp_remote_retrieve_body($response), true);
                    $rows = is_array($body) && is_array($body['results'] ?? null) ? $body['results'] : array();
                    $expected = $task['expectedUrls']; $actual = array_column($rows, 'url');
                    sort($expected, SORT_STRING); sort($actual, SORT_STRING);
                    if (($body['schemaVersion'] ?? null) !== 1 || !$rows || $actual !== $expected
                        || array_filter($rows, static fn($row) => !is_array($row) || ($row['status'] ?? null) !== 200 || !is_string($row['html'] ?? null))) {
                        throw new RuntimeException('The delivered private batch contains incomplete fragment results.');
                    }
                } elseif (stripos($header('content-type'), 'text/html') === false) {
                    throw new RuntimeException('The delivered public fragment was not HTML.');
                }
                $measurement['transport'] = $task['scope'] === 'private' ? 'batch-aggregate' : 'public-fragment';
                foreach ($task['components'] as $component) { $result['delivery'][$target_url]['fragments'][$component][] = $measurement; }
            }
        } catch (Throwable $error) {
            $result['failures'][] = array('url' => $target_url, 'visitor' => 'A', 'message' => 'Delivery observation: ' . $error->getMessage());
        }
        ++$payload['cursor']; $done = $payload['cursor'] >= count($payload['tasks']);
        $saved = $this->runtime_js_diagnostic_queue_update_job($job['id'], array('status' => $done ? 'done' : 'running',
            'scan_id' => $job['id'], 'payload' => $payload, 'result' => $result, 'finished_at' => $done ? time() : 0,
            'progress_current' => max($job['progressCurrent'], (int) floor(100 * $payload['cursor'] / count($payload['tasks']))),
            'message' => $done ? ($result['failures'] ? 'Analysis completed with gaps. Settings were not changed.' : 'Analysis completed. Settings were not changed.')
                : 'Current delivery observed. Continuing without changing settings.'), array('status' => 'capturing', 'scan_id' => $claim));
        return $saved ? $this->part_scan_response($saved) : new WP_Error('part_scan_changed', 'Analysis was cancelled or changed during delivery observation.', array('status' => 409));
    }
}
