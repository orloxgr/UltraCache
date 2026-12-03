<?php
/**
 * Unified per-page warm pipeline.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Warm_Page_Pipeline_Trait
{
    /**
     * Run selected page stages through their actual resource writers.
     * Queue ownership remains with the caller; SQL reservation metadata does
     * not approve or cancel an independent warm request.
     *
     * @param string $url  Local public URL.
     * @param array  $args Pipeline arguments.
     * @return array
     */
    public function warm_page_pipeline($url, array $args = array())
    {
        $source_cutoff = $args['_warm_step_state']['cutoff'] ?? microtime(true);
        $source_generation = $args['_warm_step_state']['generation'] ?? Ultra_Cache_WP::get_warmup_generation();
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (!empty($connection['enabled']) && 'http' === ($connection['mode'] ?? null)) {
            $index = Ultra_Cache_Varnish_Private_Intents::prepare_work_index();
            if (is_wp_error($index) || empty($index['known'])) {
                return array('success' => false, 'cached' => false, 'retryable' => true,
                    'stage' => 'storage', 'failureClass' => 'private-execution-index-unavailable',
                    'message' => __('Private execution work index could not be prepared.', 'ultracache'));
            }
        }
        $context = sanitize_key((string) ($args['warm_context'] ?? 'warm'));
        $execution_profile = $this->get_warm_pipeline_execution_profile($context);
        $args['execution_profile'] = (string) $execution_profile['key'];
        if (!isset($args['time_budget'])) {
            $args['time_budget'] = (int) $execution_profile['pageTimeBudget'];
        }
        $queue_heartbeat = isset($args['_queue_lease_heartbeat']) && is_callable($args['_queue_lease_heartbeat'])
            ? $args['_queue_lease_heartbeat']
            : null;
        unset($args['_queue_lease_heartbeat']);

        // A global UI/WP-CLI/cron owner must still hold its exact committed
        // token/generation before it claims its queued work. Independent calls
        // do not provide this callback; their writers coordinate actual mutations.
        if (is_callable($queue_heartbeat)) {
            try {
                if (false === call_user_func($queue_heartbeat, 'url-claim-before')) {
                    return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline');
                }
            } catch (Throwable $error) {
                unset($error);
                return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline');
            }
        }

        $checkpoints = array();
        $previous_checkpoint = $source_cutoff;
        $heartbeat = static function ($stage) use ($queue_heartbeat, &$checkpoints, &$previous_checkpoint, $source_cutoff) {
            $now = microtime(true);
            $checkpoints[] = array('stage' => sanitize_key((string) $stage),
                'elapsedMs' => (int) round(($now - $previous_checkpoint) * 1000),
                'totalMs' => (int) round(($now - $source_cutoff) * 1000));
            $previous_checkpoint = $now;
            return !is_callable($queue_heartbeat) || false !== call_user_func($queue_heartbeat, $stage);
        };
        if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'pipeline-start')) {
            return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline');
        }

        $public_contexts = $args['_warm_step_state']['contexts'] ?? $this->select_warm_public_contexts($url, $args);
        if (is_wp_error($public_contexts)) {
            return array('success' => false, 'cached' => false, 'retryable' => true,
                'failureClass' => $public_contexts->get_error_code(), 'message' => $public_contexts->get_error_message());
        }
        $args['_warm_public_contexts'] = $public_contexts;

        // Purge and publication coordinate at their actual cache mutation
        // resources. A separate URL reservation cannot cancel this request.
        if (!empty($args['purge_target_first'])) {
            unset($args['purge_target_first']);
            if (!method_exists($this, 'purge_url') || !$this->purge_url($url)) {
                return array(
                    'success' => false,
                    'skipped' => false,
                    'retryable' => false,
                    'terminal' => true,
                    'failureClass' => 'target-purge-failed',
                    'url' => esc_url_raw((string) $url),
                    'stage' => 'purge',
                    'stageStatus' => 'failed',
                    'message' => __('Selected URL could not be invalidated before warm-up.', 'ultracache'),
                );
            }
            if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'target-purged')) {
                return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline');
            }
        } else {
            unset($args['purge_target_first']);
        }

        $args['_warm_pipeline_heartbeat'] = $heartbeat;
        $result = in_array($context, array('warm', 'manual', 'ui', 'dashboard', 'cli'), true)
            && !array_key_exists('public_cookies', $args)
            ? $this->run_warm_pipeline_with_pending_page_work($url, $args)
            : $this->run_warm_page_pipeline($url, $args);
        // Selected style optimization is already part of successful HTML
        // publication, including bundles built without a separate CSS request.
        $covers_active_delivery = (!Ultra_Cache_WP::should_include_varnish_in_site_warmup() || !empty($args['include_varnish']))
            && (!Ultra_Cache_WP::should_include_litespeed_in_site_warmup() || !empty($args['include_litespeed']));
        // Reconcile only this completed URL. No global import/content batch is
        // executed here. A subset of cookie contexts cannot cover the family.
        if (!empty($result['success']) && $covers_active_delivery && !array_key_exists('public_cookies', $args)
            && in_array($context, array('warm', 'manual', 'ui', 'dashboard', 'cli'), true)) {
            $covered = $this->record_completed_warm_source($url, $result, $source_cutoff, $source_generation);
            if (is_wp_error($covered)) {
                $result['success'] = false;
                $result['retryable'] = true;
                $result['failedStage'] = 'completion';
                $result['failureClass'] = $covered->get_error_code();
                $result['message'] = $covered->get_error_message();
                $result['pipeline']['status'] = 'partial';
                $result['pipeline']['success'] = false;
                $result['pipeline']['retryable'] = true;
                $result['pipeline']['message'] = $result['message'];
            }
        }
        $result['durationMs'] = (int) round((microtime(true) - $source_cutoff) * 1000);
        $result['checkpoints'] = $checkpoints;
        return $result;
    }

    /** Fulfill existing selected work without draining or reserving other URLs. */
    private function run_warm_pipeline_with_pending_page_work($url, array $args)
    {
        $row = Ultra_Cache_WP::claim_pending_page_work_for_foreground_warm($url);
        if (is_wp_error($row)) {
            return array('success' => false, 'retryable' => true,
                'failureClass' => $row->get_error_code(), 'message' => $row->get_error_message());
        }
        if (!$row) { return $this->run_warm_page_pipeline($url, $args); }
        $queue_owner = $row;
        $original_heartbeat = $args['_warm_pipeline_heartbeat'] ?? null;
        $renewed_at = microtime(true);
        $args['_warm_pipeline_heartbeat'] = static function ($stage) use ($original_heartbeat, &$renewed_at, $row) {
            if (microtime(true) - $renewed_at >= 15) {
                // Queue bookkeeping does not approve or cancel this independent
                // Warm. A lost token is reported by the guarded final commit.
                Ultra_Cache_WP::renew_foreground_warm_page_work($row);
                $renewed_at = microtime(true);
            }
            return !is_callable($original_heartbeat) || false !== call_user_func($original_heartbeat, $stage);
        };
        try {
            $result = $this->run_warm_page_pipeline($url, $args);
            $commit = Ultra_Cache_WP::finish_foreground_warm_page_work($row, $result);
            if (is_wp_error($commit)) {
                $result['success'] = false;
                $result['retryable'] = true;
                $result['failureClass'] = $commit->get_error_code();
                $result['message'] = $commit->get_error_message();
                $result['pipeline']['status'] = 'partial';
                $result['pipeline']['success'] = false;
                $result['pipeline']['retryable'] = true;
                $result['pipeline']['message'] = $result['message'];
            } else {
                $row = array();
                $result['selectedQueueOutcome'] = $commit;
            }
            return $result;
        } finally {
            try {
                if ($row) { Ultra_Cache_WP::finish_foreground_warm_page_work($row); }
            } finally {
                Ultra_Cache_WP::release_foreground_warm_page_work_owner($queue_owner);
            }
        }
    }

    private function completed_warm_source_state_name($url)
    {
        return 'ultracache_state:completed_page_warm:' . hash('sha256', $this->normalize_url($url));
    }

    /** Same native URL publication owner and SQL coordination entity as other warm state. */
    private function record_completed_warm_source($url, array $result, $cutoff, $generation)
    {
        $file = $this->get_cache_path($url, array());
        $lock = $this->acquire_page_cache_variant_family_lock($file);
        if (empty($lock['acquired'])) { return new WP_Error('warm_completion_busy', 'The selected URL is changing before Warm completion.'); }
        try {
            if ($generation !== Ultra_Cache_WP::get_warmup_generation()) {
                return new WP_Error('warm_completion_retired', 'Flush All retired this Warm before completion.');
            }
            if (empty($result['files'])) { return new WP_Error('warm_completion_publication_missing', 'Warm returned no selected HTML publications.'); }
            foreach ($result['files'] as $published) {
                if (!ultracache_page_cache_open_snapshot($published)) {
                    return new WP_Error('warm_completion_publication_changed', 'A selected publication disappeared before Warm completion.');
                }
            }
            $write = ultracache_mutate_state_record($this->completed_warm_source_state_name($url),
                static fn($current) => array('generation' => $generation,
                    'coversChangesThrough' => max($cutoff, ($current['generation'] ?? null) === $generation
                        ? (float) ($current['coversChangesThrough'] ?? 0) : 0)), 5, array());
            return !empty($write['success']) ? true : new WP_Error('warm_completion_write_failed', 'The selected URL completion could not be recorded.');
        } finally { $this->release_page_cache_variant_family_lock($lock); }
    }

    /** Caller owns the selected URL's native publication mutex. */
    private function completed_warm_covers_change($url, $changed_at)
    {
        if ($changed_at <= 0) { return false; }
        $read = ultracache_get_state_record_checked($this->completed_warm_source_state_name($url), false);
        if (empty($read['success'])) { throw new RuntimeException('The selected URL Warm completion could not be read.'); }
        $receipt = $read['state']['payload'] ?? array();
        return $changed_at > 0 && ($receipt['generation'] ?? null) === Ultra_Cache_WP::get_warmup_generation()
            && (float) ($receipt['coversChangesThrough'] ?? 0) >= $changed_at;
    }

    /**
     * Run every selected warm stage for one local page before reporting completion.
     *
     * Dashboard, cron, and warm-after-flush paths use this same per-page
     * contract so selected HTML, CSS, Varnish, and LiteSpeed work completes
     * before the page is reported as finished.
     *
     * @param string $url  Local public URL.
     * @param array  $args Pipeline arguments.
     * @return array
     */
    private function run_warm_page_pipeline($url, array $args = array())
    {
        $args = is_array($args) ? $args : array();
        $heartbeat = isset($args['_warm_pipeline_heartbeat']) && is_callable($args['_warm_pipeline_heartbeat'])
            ? $args['_warm_pipeline_heartbeat']
            : null;
        unset($args['_warm_pipeline_heartbeat']);

        $url = esc_url_raw((string) $url);
        $build_css_bundle = !empty($args['build_css_bundle']);
        $include_varnish = !empty($args['include_varnish']);
        $include_litespeed = !empty($args['include_litespeed']);
        $warm_context = sanitize_key((string) ($args['warm_context'] ?? 'manual'));
        $external_refills_best_effort = 'runtime_scan' === $warm_context;
        $execution_profile = sanitize_key((string) ($args['execution_profile'] ?? ''));
        if ('' === $execution_profile) {
            $execution_profile = (string) $this->get_warm_pipeline_execution_profile($warm_context)['key'];
        }
        $requires_verified_origin = !empty($args['requires_verified_origin']);
        $allowed_stage_names = array('html', 'css_bundle', 'lcp_refresh', 'varnish', 'litespeed');
        $required_stages = isset($args['required_stages']) && is_array($args['required_stages'])
            ? array_values(array_unique(array_intersect($allowed_stage_names, array_map('sanitize_key', $args['required_stages']))))
            : array('html');
        $completed_stages = isset($args['completed_stages']) && is_array($args['completed_stages'])
            ? array_values(array_unique(array_intersect($allowed_stage_names, array_map('sanitize_key', $args['completed_stages']))))
            : array();
        $html_precompleted = in_array('html', $completed_stages, true);
        $css_precompleted = in_array('css_bundle', $completed_stages, true);
        $lcp_precompleted = in_array('lcp_refresh', $completed_stages, true);
        $varnish_precompleted = in_array('varnish', $completed_stages, true);
        $litespeed_precompleted = in_array('litespeed', $completed_stages, true);
        $lcp_refresh_pending = in_array('lcp_refresh', $required_stages, true)
            && !$lcp_precompleted;
        $css_stage_pending = $build_css_bundle && !$css_precompleted;

        $stages = array(
            'html' => $this->get_warm_pipeline_stage($html_precompleted ? 'completed' : 'planned', true, $html_precompleted ? __('HTML cache was already satisfied by a frontend visit.', 'ultracache') : '', array('source' => $html_precompleted ? 'frontend-visit' : '')),
            'css' => $this->get_warm_pipeline_stage($css_precompleted ? 'completed' : ($build_css_bundle ? 'planned' : 'disabled'), $build_css_bundle, $css_precompleted ? __('CSS bundle stage was already completed.', 'ultracache') : ''),
            'lcp' => $this->get_warm_pipeline_stage($lcp_precompleted ? 'completed' : ($lcp_refresh_pending ? 'planned' : 'disabled'), $lcp_precompleted || $lcp_refresh_pending, $lcp_precompleted ? __('LCP refresh stage was already completed.', 'ultracache') : ''),
            'varnish' => $this->get_warm_pipeline_stage($varnish_precompleted ? 'completed' : ($include_varnish ? 'planned' : 'disabled'), $include_varnish || $varnish_precompleted, $varnish_precompleted ? __('Varnish stage was already completed.', 'ultracache') : ''),
            'litespeed' => $this->get_warm_pipeline_stage($litespeed_precompleted ? 'completed' : ($include_litespeed ? 'planned' : 'disabled'), $include_litespeed || $litespeed_precompleted, $litespeed_precompleted ? __('LiteSpeed stage was already completed.', 'ultracache') : ''),
        );

        if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'preflight-before')) {
            return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline', $stages);
        }
        $preflight = $this->get_warm_pipeline_preflight($url);
        $preflight['executionProfile'] = $execution_profile;
        if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'preflight-after')) {
            return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline', $stages, $preflight);
        }
        if ('css-bundle' === $warm_context && $css_stage_pending && array('css_bundle') === $required_stages
            && !$include_varnish && !$include_litespeed) {
            $stages['html'] = $this->get_warm_pipeline_stage('disabled', false);
            if (!empty($preflight['eligible'])) {
                return $this->run_warm_css_resource_pipeline($url, $stages, $preflight, $heartbeat);
            }
        }
        if (empty($preflight['eligible'])) {
            $message = (string) ($preflight['message'] ?? __('URL is not eligible for HTML warm-up.', 'ultracache'));
            foreach ($stages as $stage_key => $stage) {
                if (!empty($stage['required'])) {
                    $stages[$stage_key] = $this->get_warm_pipeline_stage('skipped', true, $message, array(
                        'reason' => (string) ($preflight['reason'] ?? 'ineligible'),
                        'retryable' => false,
                        'failureClass' => 'ineligible',
                    ));
                }
            }

            $result = array(
                'success' => false,
                'cached' => false,
                'skipped' => true,
                'retryable' => false,
                'terminal' => true,
                'url' => $url,
                'message' => $message,
                'files' => array(),
                'pipeline' => $this->build_warm_pipeline_summary($url, $stages, 'skipped', $message, $preflight),
            );
            // First-visit CSS jobs prepare resources, not a cacheable HTML
            // document. Query admission must not cancel that independent work.
            // Other exclusions (private/action/admin URLs) still stop the job.
            if ('css-bundle' === $warm_context && $css_stage_pending
                && in_array($preflight['reason'] ?? '', array('query-arg-not-allowlisted', 'query-strings-disabled', 'query-allowlist-empty'), true)) {
                return $this->run_warm_css_resource_pipeline($url, $stages, $preflight, $heartbeat, $message);
            }
            return $result;
        }

        if (!$html_precompleted && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'prepare_varnish_esi_for_warm')) {
            $capability = Ultra_Cache_WP::prepare_varnish_esi_for_warm($heartbeat);
            if (!empty($capability['ownershipLost']) || !$this->invoke_warm_pipeline_heartbeat($heartbeat, 'varnish-esi-ready')) {
                return $this->get_warm_pipeline_ownership_lost_result($url, 'pipeline', $stages, $preflight);
            }
        }

        $warm_args = $args;
        // Execute the stages selected by this pipeline. An absent CSS request
        // is HTML-only here, rather than an invitation to the engine's auto mode.
        $warm_args['build_css_bundle'] = $build_css_bundle;
        unset($warm_args['include_varnish'], $warm_args['include_litespeed'], $warm_args['warm_context'], $warm_args['requires_verified_origin'], $warm_args['required_stages'], $warm_args['completed_stages']);
        $warm_args['_warm_pipeline_heartbeat'] = $heartbeat;

        $reuse_frontend_html = false;
        $frontend_cache = array();
        if ($html_precompleted && count($args['_warm_public_contexts'] ?? array()) <= 1
            && !$css_stage_pending && !$lcp_refresh_pending && method_exists($this, 'get_warmed_html_state')) {
            $frontend_cache = $this->get_warmed_html_state($url);
            $reuse_frontend_html = !empty($frontend_cache['htmlComplete']);
        }

        if ($reuse_frontend_html) {
            $result = array(
                'success' => true,
                'cached' => true,
                'skipped' => false,
                'retryable' => false,
                'terminal' => false,
                'url' => $url,
                'message' => __('HTML cache already exists from a frontend visit; continuing with the remaining pipeline stages.', 'ultracache'),
                'files' => array_values((array) ($frontend_cache['files'] ?? array())),
                'buckets' => array_values((array) ($frontend_cache['cachedBuckets'] ?? array())),
                'visitSatisfied' => true,
            );
        } else {
            $warm_result = $this->warm_url($url, $warm_args);
            $result = is_array($warm_result) ? $warm_result : array();
            if (!empty($result['ownershipLost'])) {
                return $this->get_warm_pipeline_ownership_lost_result($url, 'html', $stages, $preflight);
            }
            if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'html-after')) {
                return $this->get_warm_pipeline_ownership_lost_result($url, 'html', $stages, $preflight);
            }
        }

        $html_status = !empty($result['success']) ? (!empty($result['dependencyWarnings']) ? 'warning' : 'completed') : (!empty($result['skipped']) ? 'skipped' : 'failed');
        $html_retryable = 'failed' === $html_status && !empty($result['retryable']);
        $stages['html'] = $this->get_warm_pipeline_stage(
            $html_status,
            true,
            (string) ($result['message'] ?? ''),
            array(
                'cached' => !empty($result['cached']),
                'fileCount' => isset($result['files']) && is_array($result['files']) ? count($result['files']) : 0,
                'bucketCount' => isset($result['buckets']) && is_array($result['buckets']) ? count($result['buckets']) : 0,
                'cachedBuckets' => array_values(array_map('strval', (array) ($result['cachedBuckets'] ?? array()))),
                'failedBuckets' => array_values(array_map('strval', (array) ($result['failedBuckets'] ?? array()))),
                'bucketErrors' => is_array($result['bucketErrors'] ?? null) ? $result['bucketErrors'] : array(),
                'dependencyWarnings' => array_values((array) ($result['dependencyWarnings'] ?? array())),
                'responseCookieNames' => array_values(array_map('strval', (array) ($result['responseCookieNames'] ?? array()))),
                'responseCookiePolicies' => array_values(array_map('strval', (array) ($result['responseCookiePolicies'] ?? array()))),
                'retryable' => $html_retryable,
                'failureClass' => sanitize_key((string) ($result['failureClass'] ?? '')),
            )
        );

        // Report actual selected bundle work even for an HTML Warm that did not
        // explicitly request an additional CSS stage.
        $build_css_bundle = $build_css_bundle || !empty($result['cssBundle']);
        $css_retryable = false;
        if ($build_css_bundle && !$css_precompleted) {
            $css_result = isset($result['cssBundle']) && is_array($result['cssBundle']) ? $result['cssBundle'] : array();
            $css_status = !empty($css_result['success']) ? 'completed' : (!empty($css_result['skipped']) && empty($css_result['retryable']) ? 'skipped' : 'failed');
            $css_retryable = 'failed' === $css_status && !empty($css_result['retryable']);
            $stages['css'] = $this->get_warm_pipeline_stage(
                $css_status,
                true,
                (string) ($css_result['message'] ?? __('CSS bundle result was not returned.', 'ultracache')),
                array(
                    'bundleCount' => absint($css_result['bundleCount'] ?? 0),
                    'bundleFile' => sanitize_text_field((string) ($css_result['bundleFile'] ?? '')),
                    'retryable' => $css_retryable,
                    'failureClass' => sanitize_key((string) ($css_result['failureClass'] ?? '')),
                )
            );
        }

        $html_completed = in_array($html_status, array('completed', 'warning'), true);
        $css_completed = !$build_css_bundle || in_array((string) $stages['css']['status'], array('completed', 'skipped'), true);
        $lcp_required = $lcp_precompleted || $lcp_refresh_pending;
        $lcp_completed = !$lcp_required || $lcp_precompleted;
        if ($lcp_refresh_pending) {
            if ($html_completed) {
                $lcp_completed = true;
                $stages['lcp'] = $this->get_warm_pipeline_stage(
                    'completed',
                    true,
                    __('The page-specific LCP refresh completed with the HTML regeneration.', 'ultracache')
                );
            } elseif ('skipped' === $html_status) {
                $lcp_completed = true;
                $stages['lcp'] = $this->get_warm_pipeline_stage(
                    'skipped',
                    true,
                    __('The LCP refresh was skipped with the ineligible HTML page.', 'ultracache'),
                    array('reason' => 'dependency')
                );
            } else {
                $stages['lcp'] = $this->get_warm_pipeline_stage(
                    'skipped',
                    false,
                    __('The LCP refresh is waiting for the HTML stage to complete.', 'ultracache'),
                    array('reason' => 'dependency')
                );
            }
        }
        $varnish_required = $varnish_precompleted;
        $varnish_completed = true;
        $varnish_retryable = false;

        if ($include_varnish && !$varnish_precompleted) {
            if (!$html_completed || !$css_completed) {
                $blocked_message = __('Varnish warm-up skipped because an earlier page stage did not complete.', 'ultracache');
                $stages['varnish'] = $this->get_warm_pipeline_stage('skipped', false, $blocked_message, array('reason' => 'dependency'));
            } elseif (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'refill_varnish_after_site_warm')) {
                $varnish_required = true;
                $varnish_completed = $external_refills_best_effort;
                $unavailable_message = __('Varnish warm-up integration is unavailable.', 'ultracache');
                $stages['varnish'] = $this->get_warm_pipeline_stage(
                    $external_refills_best_effort ? 'warning' : 'failed',
                    true,
                    $unavailable_message,
                    array(
                        'retryable' => false,
                        'failureClass' => 'integration-unavailable',
                    )
                );
            } else {
                if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'varnish-before')) {
                    return $this->get_warm_pipeline_ownership_lost_result($url, 'varnish', $stages, $preflight);
                }
                // The queued background worker orders durable invalidation first.
                // Foreground owners use the existing direct purge/refill path;
                // their ownership deliberately pauses the auxiliary queue.
                $varnish_result = 'cron' === $execution_profile
                    ? $this->get_warm_refill_dependency_result('varnish', $url, $result) : null;
                if (null === $varnish_result) {
                    if (is_callable($args['_warm_step_checkpoint'] ?? null)) {
                        $result['_warm_step'] = array('state' => $args['_warm_step_state']['varnish'] ?? array(),
                            'checkpoint' => $args['_warm_step_checkpoint']);
                    }
                    $varnish_result = Ultra_Cache_WP::refill_varnish_after_site_warm(
                        $url,
                        $result,
                        $warm_context,
                        $requires_verified_origin,
                        $heartbeat
                    );
                    unset($result['_warm_step']);
                }
                $result['varnishRefill'] = is_array($varnish_result) ? $varnish_result : array();
                unset($result['forceRefreshDetails']);
                if (!empty($varnish_result['ownershipLost']) || !$this->invoke_warm_pipeline_heartbeat($heartbeat, 'varnish-after')) {
                    return $this->get_warm_pipeline_ownership_lost_result($url, 'varnish', $stages, $preflight);
                }

                $varnish_skipped = !empty($varnish_result['skipped']);
                $varnish_required = !$varnish_skipped;
                $varnish_stage_retryable = !$varnish_skipped && empty($varnish_result['success']) && !empty($varnish_result['retryable']);
                $varnish_status = $varnish_skipped
                    ? 'disabled'
                    : (!empty($varnish_result['success'])
                        ? (!empty($varnish_result['warning']) ? 'warning' : 'completed')
                        : ($external_refills_best_effort ? 'warning' : 'failed'));
                if (!empty($varnish_result['deferred'])) { $varnish_status = 'deferred'; }
                $varnish_retryable = in_array($varnish_status, array('failed', 'deferred'), true) && $varnish_stage_retryable;
                $varnish_completed = !$varnish_required || 'completed' === $varnish_status
                    || ($external_refills_best_effort && 'warning' === $varnish_status);
                $stages['varnish'] = $this->get_warm_pipeline_stage(
                    $varnish_status,
                    $varnish_required,
                    (string) ($varnish_result['message'] ?? ''),
                    array(
                        'variantCount' => absint($varnish_result['variantCount'] ?? 0),
                        'refilledCount' => absint($varnish_result['refilledCount'] ?? 0),
                        'requestCompletedCount' => absint($varnish_result['requestCompletedCount'] ?? 0),
                        'cacheObservedCount' => absint($varnish_result['cacheObservedCount'] ?? 0),
                        'privateFragmentDeliveryVerifiedVariantCount' => absint($varnish_result['privateFragmentDeliveryVerifiedVariantCount'] ?? 0),
                        'publicParentObjectVerifiedCount' => absint($varnish_result['publicParentObjectVerifiedCount'] ?? 0),
                        'guestPopulationObservedCount' => absint($varnish_result['guestPopulationObservedCount'] ?? 0),
                        'invalidationCompleted' => !empty($varnish_result['invalidationCompleted']),
                        'originRevalidationRequired' => !empty($varnish_result['originRevalidationRequired']),
                        'fallbackBlocked' => !empty($varnish_result['fallbackBlocked']),
                        'esiParentVariantCount' => absint($varnish_result['esiParentVariantCount'] ?? 0),
                        'esiFragmentReferenceCount' => absint($varnish_result['esiFragmentReferenceCount'] ?? 0),
                        'esiUniqueFragmentReferenceCount' => absint($varnish_result['esiUniqueFragmentReferenceCount'] ?? 0),
                        'esiMinTtl' => absint($varnish_result['esiMinTtl'] ?? 0),
                        'esiMaxTtl' => absint($varnish_result['esiMaxTtl'] ?? 0),
                        'retryable' => $varnish_stage_retryable,
                        'nextAttemptAt' => (int) ($varnish_result['nextAttemptAt'] ?? 0),
                        'failureClass' => sanitize_key((string) ($varnish_result['failureClass'] ?? '')),
                        'refillDetails' => is_array($varnish_result['details'] ?? null)
                            ? array_slice($varnish_result['details'], 0, 3)
                            : array(),
                    )
                );

            }
        }

        $litespeed_required = $litespeed_precompleted;
        $litespeed_completed = true;
        $litespeed_retryable = false;

        if ($include_litespeed && !$litespeed_precompleted) {
            if (!$html_completed || !$css_completed) {
                $blocked_message = __('LiteSpeed warm-up skipped because an earlier page stage did not complete.', 'ultracache');
                $stages['litespeed'] = $this->get_warm_pipeline_stage('skipped', false, $blocked_message, array('reason' => 'dependency'));
            } elseif (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'refill_litespeed_after_site_warm')) {
                $litespeed_required = true;
                $litespeed_completed = $external_refills_best_effort;
                $unavailable_message = __('LiteSpeed warm-up integration is unavailable.', 'ultracache');
                $stages['litespeed'] = $this->get_warm_pipeline_stage(
                    $external_refills_best_effort ? 'warning' : 'failed',
                    true,
                    $unavailable_message,
                    array(
                        'retryable' => false,
                        'failureClass' => 'integration-unavailable',
                    )
                );
            } else {
                if (!$this->invoke_warm_pipeline_heartbeat($heartbeat, 'litespeed-before')) {
                    return $this->get_warm_pipeline_ownership_lost_result($url, 'litespeed', $stages, $preflight);
                }
                // The queued background worker orders durable invalidation first.
                // Foreground owners use the existing direct purge/refill path;
                // their ownership deliberately pauses the auxiliary queue.
                $litespeed_result = 'cron' === $execution_profile
                    ? $this->get_warm_refill_dependency_result('litespeed', $url, $result) : null;
                if (null === $litespeed_result) {
                    $litespeed_result = Ultra_Cache_WP::refill_litespeed_after_site_warm(
                        $url,
                        $result,
                        $warm_context,
                        false,
                        $heartbeat
                    );
                }
                $result['liteSpeedRefill'] = is_array($litespeed_result) ? $litespeed_result : array();
                unset($result['forceRefreshDetails']);
                if (!empty($litespeed_result['ownershipLost']) || !$this->invoke_warm_pipeline_heartbeat($heartbeat, 'litespeed-after')) {
                    return $this->get_warm_pipeline_ownership_lost_result($url, 'litespeed', $stages, $preflight);
                }

                $litespeed_skipped = !empty($litespeed_result['skipped']);
                $litespeed_required = !$litespeed_skipped;
                $litespeed_stage_retryable = !$litespeed_skipped && empty($litespeed_result['success']) && !empty($litespeed_result['retryable']);
                $litespeed_status = $litespeed_skipped
                    ? 'disabled'
                    : (!empty($litespeed_result['success'])
                        ? (!empty($litespeed_result['warning']) ? 'warning' : 'completed')
                        : ($external_refills_best_effort ? 'warning' : 'failed'));
                if (!empty($litespeed_result['deferred'])) { $litespeed_status = 'deferred'; }
                $litespeed_retryable = in_array($litespeed_status, array('failed', 'deferred'), true) && $litespeed_stage_retryable;
                $litespeed_completed = !$litespeed_required || in_array($litespeed_status, array('completed', 'warning'), true);
                $stages['litespeed'] = $this->get_warm_pipeline_stage(
                    $litespeed_status,
                    $litespeed_required,
                    (string) ($litespeed_result['message'] ?? ''),
                    array(
                        'variantCount' => absint($litespeed_result['variantCount'] ?? 0),
                        'refilledCount' => absint($litespeed_result['refilledCount'] ?? 0),
                        'verifiedCount' => absint($litespeed_result['verifiedCount'] ?? 0),
                        'verified' => !empty($litespeed_result['verified']),
                        'invalidationCompleted' => !empty($litespeed_result['invalidationCompleted']),
                        'retryable' => $litespeed_stage_retryable,
                        'nextAttemptAt' => (int) ($litespeed_result['nextAttemptAt'] ?? 0),
                        'failureClass' => sanitize_key((string) ($litespeed_result['failureClass'] ?? '')),
                        'refillDetails' => is_array($litespeed_result['details'] ?? null)
                            ? array_slice($litespeed_result['details'], 0, 3)
                            : array(),
                    )
                );
            }
        }

        $fragments_completed = true;
        $fragments_retryable = false;
        if ($html_completed && $css_completed && $varnish_completed && $litespeed_completed
            && !empty($stages['html']['required'])) {
            $fragments = $this->warm_page_fragments($url, $result, $heartbeat);
            if (!empty($fragments['ownershipLost'])) {
                return $this->get_warm_pipeline_ownership_lost_result($url, 'fragments', $stages, $preflight);
            }
            $result['fragmentWarm'] = $fragments;
            $fragments_completed = !empty($fragments['success']);
            $fragments_retryable = !$fragments_completed && !empty($fragments['retryable']);
            $stages['fragments'] = $this->get_warm_pipeline_stage(empty($fragments['required']) ? 'disabled'
                : ($fragments_completed ? 'completed' : 'failed'), !empty($fragments['required']),
                (string) $fragments['message'], $fragments);
        }
        $pipeline_success = $html_completed && $css_completed && $lcp_completed && $varnish_completed && $litespeed_completed && $fragments_completed;
        $pipeline_retryable = !$pipeline_success && ($html_retryable || $css_retryable || $varnish_retryable || $litespeed_retryable || $fragments_retryable);
        $pipeline_has_completed_stage = false;
        $pipeline_has_failed_stage = false;
        $pipeline_has_warning_stage = false;
        $pipeline_has_deferred_stage = false;
        $next_dependency_at = 0;
        foreach ($stages as $stage_result) {
            if (empty($stage_result['required'])) {
                continue;
            }
            $stage_status = sanitize_key((string) ($stage_result['status'] ?? ''));
            if ('completed' === $stage_status) {
                $pipeline_has_completed_stage = true;
            } elseif ('warning' === $stage_status) {
                $pipeline_has_completed_stage = true;
                $pipeline_has_warning_stage = true;
            } elseif ('deferred' === $stage_status) {
                $pipeline_has_deferred_stage = true;
                $next = (int) ($stage_result['details']['nextAttemptAt'] ?? (time() + 1));
                $next_dependency_at = $next_dependency_at ? min($next_dependency_at, $next) : $next;
            } elseif ('failed' === $stage_status) {
                $pipeline_has_failed_stage = true;
            }
        }
        $pipeline_partial = !$pipeline_success && $pipeline_has_completed_stage && $pipeline_has_failed_stage;
        $pipeline_status = $pipeline_success
            ? ($pipeline_has_warning_stage ? 'completed_with_warnings' : 'completed')
            : (!empty($result['skipped']) ? 'skipped' : ($pipeline_partial ? 'partial' : 'failed'));
        $pipeline_message = $pipeline_success
            ? ($pipeline_has_warning_stage
                ? __('The page cache warmed successfully; see the reported non-blocking warnings.', 'ultracache')
                : __('All selected warm-up stages completed for this page.', 'ultracache'))
            : (string) ($result['message'] ?? __('One or more selected warm-up stages did not complete.', 'ultracache'));

        $result['deferred'] = !$pipeline_success && $pipeline_has_deferred_stage && !$pipeline_has_failed_stage;
        if ($result['deferred']) {
            $result['nextAttemptAt'] = max(time() + 1, $next_dependency_at);
            $pipeline_status = 'deferred';
            $pipeline_message = __('Local page stages completed; the selected external refill is waiting for its matching queued invalidation.', 'ultracache');
        }
        $result['success'] = $pipeline_success;
        $result['retryable'] = $pipeline_retryable;
        $result['terminal'] = !$pipeline_success && !$pipeline_retryable;
        $result['partial'] = $pipeline_partial;
        $result['warning'] = $pipeline_partial || ($pipeline_success && $pipeline_has_warning_stage);
        $result['auxiliaryWarnings'] = array();
        foreach ($stages as $stage_name => $stage_result) {
            if ('warning' !== sanitize_key((string) ($stage_result['status'] ?? ''))) {
                continue;
            }
            $stage_details = is_array($stage_result['details'] ?? null) ? $stage_result['details'] : array();
            $result['auxiliaryWarnings'][] = array(
                'stage' => sanitize_key((string) $stage_name),
                'message' => sanitize_text_field((string) ($stage_result['message'] ?? '')),
                'failureClass' => sanitize_key((string) ($stage_details['failureClass'] ?? '')),
                'retryable' => !empty($stage_details['retryable']),
            );
        }
        if (!$pipeline_success && $html_completed) {
            if ($varnish_required && !$varnish_completed && $litespeed_required && !$litespeed_completed) {
                $result['message'] = __('The page cache warmed, but the selected Varnish and LiteSpeed refills did not complete.', 'ultracache');
            } elseif ($varnish_required && !$varnish_completed) {
                $result['message'] = __('The page cache warmed, but the selected Varnish refill did not complete.', 'ultracache');
            } elseif ($litespeed_required && !$litespeed_completed) {
                $result['message'] = __('The page cache warmed, but the selected LiteSpeed refill did not complete.', 'ultracache');
            }
        }
        if (!$pipeline_success) {
            foreach ($stages as $stage_name => $stage_result) {
                if (empty($stage_result['required']) || 'failed' !== sanitize_key((string) ($stage_result['status'] ?? ''))) {
                    continue;
                }

                $stage_details = is_array($stage_result['details'] ?? null) ? $stage_result['details'] : array();
                $stage_failure_class = sanitize_key((string) ($stage_details['failureClass'] ?? ''));
                $result['failedStage'] = sanitize_key((string) $stage_name);
                $result['failureClass'] = '' !== $stage_failure_class ? $stage_failure_class : sanitize_key((string) $stage_name . '-failed');
                $result['failureMessage'] = sanitize_text_field((string) ($stage_result['message'] ?? ''));
                $result['failureDetails'] = $stage_details;
                break;
            }
        } else {
            $result['failureClass'] = '';
            unset($result['failedStage'], $result['failureMessage'], $result['failureDetails']);
        }

        if (!empty($result['deferred'])) {
            $waiting = array();
            foreach ($stages as $stage_result) {
                if ('deferred' === $stage_result['status']) { $waiting[] = $stage_result['message']; }
            }
            $pipeline_message = implode(' | ', $waiting);
            $result['message'] = $pipeline_message;
        }
        if (!$pipeline_success && !$result['deferred']) {
            $failures = array();
            foreach ($stages as $stage_name => $stage_result) {
                if (!empty($stage_result['required']) && 'failed' === ($stage_result['status'] ?? '')
                    && '' !== trim((string) ($stage_result['message'] ?? ''))) {
                    $failures[] = strtoupper($stage_name) . ': ' . trim($stage_result['message']);
                }
            }
            if ($failures) {
                $result['message'] = implode(' | ', $failures);
                $pipeline_message = $result['message'];
            }
        }
        $result['pipeline'] = $this->build_warm_pipeline_summary($url, $stages, $pipeline_status, $pipeline_message, $preflight);

        return $result;
    }


    /** Prepare requested CSS without running unrelated HTML subsystems. */
    private function run_warm_css_resource_pipeline($url, array $stages, array $preflight, $heartbeat, $html_message = '')
    {
        $css = $this->build_frontpage_css_bundle($url, array(
            'skip_final_warm' => true,
            '_warm_pipeline_heartbeat' => $heartbeat,
        ));
        if (!empty($css['ownershipLost']) || !$this->invoke_warm_pipeline_heartbeat($heartbeat, 'css-after')) {
            return $this->get_warm_pipeline_ownership_lost_result($url, 'css', $stages, $preflight);
        }
        $css_status = !empty($css['success']) ? 'completed' : (!empty($css['skipped']) ? 'skipped' : 'failed');
        $stages['css'] = $this->get_warm_pipeline_stage($css_status, true, (string) ($css['message'] ?? ''), array(
            'bundleCount' => absint($css['bundleCount'] ?? 0),
            'retryable' => !empty($css['retryable']),
            'failureClass' => (string) ($css['failureClass'] ?? ''),
        ));
        $success = !empty($css['success']);
        $retryable = !$success && !empty($css['retryable']);
        $message = (string) ($css['message'] ?? '') . ('' !== $html_message ? ' HTML cache skipped: ' . $html_message : '');
        $result = array('success' => $success, 'cached' => false, 'skipped' => !empty($css['skipped']),
            'retryable' => $retryable, 'terminal' => !$success && !$retryable,
            'failureClass' => (string) ($css['failureClass'] ?? ''), 'url' => $url, 'files' => array(),
            'cssBundle' => $css, 'message' => $message,
            'pipeline' => $this->build_warm_pipeline_summary($url, $stages, $css_status, $message, $preflight));

        return $result;
    }

    /** Local HTML/CSS stays usable while a matching external invalidation waits. */
    private function get_warm_refill_dependency_result($backend, $url, array $warm_result)
    {
        $dependency = Ultra_Cache_WP::get_warm_refill_invalidation_dependency($backend, $url, 'litespeed' === $backend ? null : array());
        if (is_wp_error($dependency) && 'warm_dependency_tags' === $dependency->get_error_code()) {
            $tags = array(); $read = false;
            foreach ((array) ($warm_result['files'] ?? array()) as $file) {
                $file = ultracache_normalize_filesystem_path_for_guard((string) $file);
                if (!ultracache_path_is_within_root($file, ULTRACACHE_CACHE_DIR)
                    || 1 !== preg_match('/^index-[a-f0-9]{32}\.html$/', basename($file))) { continue; }
                $publication = ultracache_page_cache_read_metadata($file);
                $payload = is_array($publication) ? array('tags' => $publication['tags']) : null;
                if (!is_array($payload) || !isset($payload['tags']) || !is_array($payload['tags'])) { $read = false; break; }
                $tags = array_merge($tags, $payload['tags']); $read = true;
            }
            if ($read) { $dependency = Ultra_Cache_WP::get_warm_refill_invalidation_dependency($backend, $url, $tags); }
        }
        if (is_wp_error($dependency)) {
            if (class_exists('Ultra_Cache_Error_History')) {
                try { Ultra_Cache_Error_History::record('warm_queue', 'refill_dependency_unavailable',
                    'A selected refill dependency could not be resolved; completed local cache work remains available.',
                    array('url' => (string) $url, 'stage' => $backend . '-dependency', 'detail' => $dependency->get_error_message()));
                } catch (Throwable $ignored) {}
            }
            return array('success' => false, 'retryable' => true, 'failureClass' => $dependency->get_error_code(), 'message' => $dependency->get_error_message());
        }
        if (empty($dependency['pending'])) { return null; }
        return array('success' => false, 'deferred' => true, 'skipped' => false, 'retryable' => true,
            'terminal' => false, 'failureClass' => 'invalidation-pending', 'nextAttemptAt' => $dependency['nextAttemptAt'],
            'message' => sprintf(__('Local cache is available; %1$s refill is waiting for queued invalidation #%2$d (%3$s).', 'ultracache'), $backend, $dependency['id'], $dependency['url']));
    }



    /**
     * Run one internal ownership heartbeat without exposing callback failures.
     *
     * @param callable|null $heartbeat Internal ownership callback.
     * @param string        $stage     Current pipeline stage.
     * @return bool
     */
    private function invoke_warm_pipeline_heartbeat($heartbeat, $stage)
    {
        if (!is_callable($heartbeat)) {
            return true;
        }

        try {
            return false !== call_user_func($heartbeat, sanitize_key((string) $stage));
        } catch (Throwable $error) {
            unset($error);
            return false;
        }
    }

    /**
     * Return a retryable result when the calling queue lost its ownership.
     *
     * @param string $url       Local page URL.
     * @param string $stage     Current stage.
     * @param array  $stages    Existing stage results.
     * @param array  $preflight Existing preflight result.
     * @return array
     */
    private function get_warm_pipeline_ownership_lost_result($url, $stage = 'pipeline', array $stages = array(), array $preflight = array())
    {
        $url = esc_url_raw((string) $url);
        $stage = sanitize_key((string) $stage);
        $message = __('Warm-up ownership expired or was transferred before the current stage completed.', 'ultracache');
        if (empty($stages)) {
            return array(
                'success' => false,
                'skipped' => false,
                'retryable' => true,
                'terminal' => false,
                'ownershipLost' => true,
                'failureClass' => 'ownership-lost',
                'url' => $url,
                'stage' => $stage,
                'stageStatus' => 'failed',
                'message' => $message,
            );
        }

        $failed_stage = isset($stages[$stage]) ? $stage : '';
        if ('' === $failed_stage) {
            foreach ($stages as $stage_key => $stage_result) {
                if ('planned' === sanitize_key((string) ($stage_result['status'] ?? '')) && !empty($stage_result['required'])) {
                    $failed_stage = (string) $stage_key;
                    break;
                }
            }
        }
        if ('' !== $failed_stage && isset($stages[$failed_stage])) {
            $stages[$failed_stage] = $this->get_warm_pipeline_stage('failed', true, $message, array(
                'retryable' => true,
                'failureClass' => 'ownership-lost',
            ));
        }
        return array(
            'success' => false,
            'cached' => false,
            'skipped' => false,
            'retryable' => true,
            'terminal' => false,
            'ownershipLost' => true,
            'failureClass' => 'ownership-lost',
            'url' => $url,
            'message' => $message,
            'files' => array(),
            'pipeline' => $this->build_warm_pipeline_summary($url, $stages, 'failed', $message, $preflight),
        );
    }



    /**
     * Resolve the execution profile without changing the common page pipeline.
     *
     * The profile controls only bounded per-page work budgets. URL discovery,
     * stage ordering, locking, eligibility, and completion remain identical.
     *
     * @param string $context Warm source context.
     * @return array{key:string,pageTimeBudget:int,hardCap:int}
     */
    private function get_warm_pipeline_execution_profile($context)
    {
        $context = sanitize_key((string) $context);
        $max_execution = function_exists('ultracache_get_php_max_execution_time_seconds')
            ? ultracache_get_php_max_execution_time_seconds()
            : max(0, (int) ini_get('max_execution_time'));
        if ('cli' === $context) {
            return array('key' => 'cli', 'pageTimeBudget' => $max_execution, 'hardCap' => $max_execution);
        }
        if (in_array($context, array('manual', 'ui', 'dashboard', 'diagnostic', 'runtime_scan'), true)) {
            return array('key' => 'ui', 'pageTimeBudget' => $max_execution, 'hardCap' => $max_execution);
        }
        if (in_array($context, array('visit', 'frontend', 'revalidate'), true)) {
            return array('key' => 'visit', 'pageTimeBudget' => $max_execution, 'hardCap' => $max_execution);
        }
        return array('key' => 'cron', 'pageTimeBudget' => $max_execution, 'hardCap' => $max_execution);
    }

    /**
     * Expose the shared preflight decision to queue producers.
     *
     * @param string $url Local public URL.
     * @return array
     */
    public function get_warm_pipeline_eligibility($url)
    {
        return $this->get_warm_pipeline_preflight($url);
    }

    /**
     * Reject known non-HTML endpoints before any warm request is made.
     *
     * @param string $url Local public URL.
     * @return array
     */
    private function get_warm_pipeline_preflight($url)
    {
        $url = esc_url_raw((string) $url);
        if ('' === $url || !$this->is_cacheable_local_url($url)) {
            return array(
                'eligible' => false,
                'reason' => 'non-local-url',
                'message' => __('Only local site URLs can be warmed.', 'ultracache'),
            );
        }

        if (method_exists($this, 'is_feed_url') && $this->is_feed_url($url)) {
            return array(
                'eligible' => false,
                'reason' => 'feed',
                'message' => __('Feed URLs are not HTML warm-up targets.', 'ultracache'),
            );
        }

        $parts = wp_parse_url($url);
        $path = isset($parts['path']) ? strtolower((string) $parts['path']) : '/';
        $query = isset($parts['query']) ? (string) $parts['query'] : '';
        $normalized_path = '/' . ltrim($path, '/');

        if (
            '/wp-json' === untrailingslashit($normalized_path)
            || 0 === strpos($normalized_path, '/wp-json/')
            || '/xmlrpc.php' === $normalized_path
            || preg_match('#(?:^|/)(?:wp-sitemap[^/]*|sitemap[^/]*)\.xml(?:\.gz)?$#', $normalized_path)
            || preg_match('#\.(?:xml|json|rss|atom)(?:\.gz)?$#', $normalized_path)
        ) {
            return array(
                'eligible' => false,
                'reason' => 'non-html-endpoint',
                'message' => __('This endpoint is not an HTML warm-up target.', 'ultracache'),
            );
        }

        if ('' !== $query) {
            wp_parse_str($query, $query_vars);
            if (isset($query_vars['rest_route']) || isset($query_vars['feed'])) {
                return array(
                    'eligible' => false,
                    'reason' => isset($query_vars['feed']) ? 'feed' : 'rest',
                    'message' => __('This endpoint is not an HTML warm-up target.', 'ultracache'),
                );
            }
        }

        // Use the actual preload URL policy, not a frontend inspection whose
        // master delivery switch may be off while explicit work is requested.
        if (method_exists($this, 'get_preload_cache_eligibility_decision')) {
            $decision = $this->get_preload_cache_eligibility_decision($url, array('ignore_runtime_bypass' => true));
            if (empty($decision['cacheable'])) {
                $decision_reason = sanitize_key((string) ($decision['reason'] ?? 'not-cacheable'));
                $reason_label = trim((string) ($decision['reasonLabel'] ?? ''));
                return array(
                    'eligible' => false,
                    'reason' => '' !== $decision_reason ? $decision_reason : 'not-cacheable',
                    'message' => '' !== $reason_label
                        ? $reason_label
                        : __('The page cache policy excludes this URL.', 'ultracache'),
                );
            }
        }

        return array(
            'eligible' => true,
            'reason' => '',
            'message' => '',
        );
    }

    /**
     * Create one normalized pipeline stage result.
     *
     * @param string $status  Stage status.
     * @param bool   $required Whether this stage is required.
     * @param string $message Stage message.
     * @param array  $details Additional bounded details.
     * @return array
     */
    private function get_warm_pipeline_stage($status, $required, $message = '', array $details = array())
    {
        $status = sanitize_key((string) $status);
        if (!in_array($status, array('planned', 'completed', 'warning', 'skipped', 'failed', 'disabled', 'deferred'), true)) {
            $status = 'failed';
        }

        return array(
            'status' => $status,
            'required' => (bool) $required,
            'message' => sanitize_text_field((string) $message),
            'details' => $details,
        );
    }

    /**
     * Whether any failed stage explicitly identified a transient condition.
     *
     * @param array $stages Pipeline stage results.
     * @return bool
     */
    private function warm_pipeline_stages_have_retryable_failure(array $stages)
    {
        foreach ($stages as $stage) {
            if (
                'failed' === sanitize_key((string) ($stage['status'] ?? ''))
                && !empty($stage['details']['retryable'])
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build the common per-page result contract.
     *
     * @param string $url       Local public URL.
     * @param array  $stages    Stage results.
     * @param string $status    Overall status.
     * @param string $message   Overall message.
     * @param array  $preflight Preflight result.
     * @return array
     */
    private function build_warm_pipeline_summary($url, array $stages, $status, $message, array $preflight)
    {
        $counts = array(
            'completed' => 0,
            'warning' => 0,
            'skipped' => 0,
            'failed' => 0,
            'disabled' => 0,
            'planned' => 0,
            'deferred' => 0,
        );
        foreach ($stages as $stage) {
            $stage_status = sanitize_key((string) ($stage['status'] ?? 'failed'));
            if (isset($counts[$stage_status])) {
                ++$counts[$stage_status];
            }
        }

        return array(
            'version' => 2,
            'url' => esc_url_raw((string) $url),
            'status' => sanitize_key((string) $status),
            'success' => in_array(sanitize_key((string) $status), array('completed', 'completed_with_warnings'), true),
            'hasWarnings' => $counts['warning'] > 0,
            'retryable' => $counts['deferred'] > 0 || ($counts['failed'] > 0 && $this->warm_pipeline_stages_have_retryable_failure($stages)),
            'message' => sanitize_text_field((string) $message),
            'executionProfile' => sanitize_key((string) ($preflight['executionProfile'] ?? '')),
            'preflight' => array(
                'eligible' => !empty($preflight['eligible']),
                'reason' => sanitize_key((string) ($preflight['reason'] ?? '')),
            ),
            'counts' => $counts,
            'stages' => $stages,
        );
    }
}
