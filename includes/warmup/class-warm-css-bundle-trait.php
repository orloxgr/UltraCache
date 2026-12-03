<?php
/**
 * Warm crawl cache and CSS bundle invalidation integration.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Warm_CSS_Bundle_Trait
{
        private $last_purge_all_result = array();

        public function get_last_purge_all_result()
        {
            return $this->last_purge_all_result;
        }

        /** Report an actual operation; diagnostics never cancel later work. */
        private function run_purge_all_stage($stage, callable $operation, $failure_message)
        {
            $started = microtime(true);
            try {
                $result = $operation();
                $success = false !== $result && !is_wp_error($result);
                $message = $success ? '' : (is_wp_error($result) ? $result->get_error_message() : $failure_message);
            } catch (Throwable $error) {
                $success = false;
                $message = $error->getMessage();
            }
            $this->last_purge_all_result['stages'][$stage] = array('success' => $success, 'message' => $message,
                'durationMs' => round((microtime(true) - $started) * 1000, 2));
            if (!$success) {
                try { Ultra_Cache_WP::record_cache_purge_error('cache_purge', $stage . '_failed', $message, array('stage' => $stage)); }
                catch (Throwable $ignored) { /* Reporting is independent of cache operations. */ }
            }
            return $success;
        }
        private function purge_cache_directory_preserving_google_fonts($purge_all = false)
        {
            $deleted = $this->invalidate_page_cache_source();
            $root = trailingslashit(ULTRACACHE_CACHE_DIR);
            $items = $this->scan_page_cache_data_directory($root, 'purge_all_preserve_google_fonts');
            if (!is_array($items)) {
                return false;
            }

            foreach ($items as $item) {
                // Coordination inodes are not cached output: unlinking them
                // would split active owners. Full purge removes all cache bytes,
                // including private collector inputs and temporary workspaces.
                if (in_array($item, array('.', '..', 'locks', '.publication', 'google-fonts'), true)
                    || (!$purge_all && in_array($item, array('google-fonts', 'css-bundles', 'tmp', '.collector'), true))) {
                    continue;
                }

                $path = $root . $item;
                if (is_dir($path) && !is_link($path)) {
                    if (!$this->recursive_delete($path)) { $deleted = false; }
                } else {
                    if (!$this->delete_page_cache_data_path($path, false, 'purge_all')) { $deleted = false; }
                }
            }
            if (!empty($this->runtime_publication_barriers['purge-all'])) {
                // Exclusive publication ownership means no family FD or waiter
                // can exist here. Queued writers have not opened their family file.
                foreach (glob($this->get_runtime_locks_dir() . 'page-cache-family-*.lock') ?: array() as $marker) {
                    $this->delete_page_cache_data_path($marker, false, 'purge_retired_page_mutation_lock');
                }
            }
            return $deleted;
        }
        public function purge_html_cache_for_delivery_change()
        {
            return $this->purge_rendered_html_cache('purge-html-delivery-change');
        }
        public function purge_frontend_cache_for_lcp_discovery_change()
        {
            return $this->purge_rendered_html_cache('purge-lcp-discovery-settings');
        }
        private function purge_rendered_html_cache($event)
        {
            $owned = false;
            try {
                $this->acquire_page_cache_purge_ownership(60);
                $owned = true;
                $this->retire_own_render_for_page_purge();
                if (!$this->purge_cache_directory_preserving_google_fonts()) {
                    throw new RuntimeException('Some cached HTML files could not be removed. See the filesystem errors in Error History.');
                }
                // HTML was cleared. Follow-up bookkeeping cannot undo that or
                // cancel the selected settings/dictionary mutation.
                $followups = array(
                    'asset_references' => static function () {
                        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'mark_all_cache_asset_refs_inactive')) {
                            Ultra_Cache_WP::mark_all_cache_asset_refs_inactive();
                        }
                    },
                    'cache_directories' => static fn() => self::ensure_cache_directories(),
                    'dashboard' => fn() => $this->invalidate_dashboard_cache_activity_snapshot(),
                    'cache_event' => fn() => $this->record_cache_event($event),
                );
                foreach ($followups as $stage => $followup) {
                    try { $followup(); }
                    catch (Throwable $error) {
                        Ultra_Cache_WP::record_cache_purge_error('cache_purge', 'html_purge_followup_failed', $error->getMessage(), array('stage' => $stage, 'action' => $event));
                    }
                }
                return true;
            } catch (Throwable $error) {
                Ultra_Cache_WP::record_cache_purge_error('cache_purge', 'html_delivery_purge_failed', $error->getMessage(), array('action' => $event));
                return false;
            } finally {
                if ($owned) { $this->release_runtime_lock('purge-all', true); }
            }
        }
        public function purge_all($context = array())
        {
            $this->last_purge_all_result = array('success' => false, 'cacheCleared' => false, 'partial' => false, 'stages' => array());
            $context = is_array($context) ? $context : array();
            $reason = sanitize_key((string) ($context['reason'] ?? 'purge_all')) ?: 'purge_all';
            $source = sanitize_key((string) ($context['source'] ?? 'engine'));
            if (class_exists('Ultra_Cache_WP')) {
                Ultra_Cache_WP::reset_varnish_after_purge_all_result();
                Ultra_Cache_WP::reset_litespeed_after_purge_all_result();
            }
            // Page ownership applies to page mutations. Other cache layers can
            // still clear when a page lock, filesystem operation or setup fails.
            $this->run_purge_all_stage('page_coordination', function () use ($context, $reason) {
                if (!empty($this->page_cache_mutation_locks) || $this->has_page_cache_publication_readers()) {
                    throw new RuntimeException("Page clearing cannot run inside this request's active cache publication.");
                }
                return Ultra_Cache_Storage_Lifecycle::with_current_configuration(fn() => $this->purge_all_page_cache($context, $reason));
            },
                __('Page HTML/CSS coordination did not complete.', 'ultracache'));
            if (class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'flush_cache')) {
                $this->run_purge_all_stage('object_cache', static function () {
                    $result = Ultra_Cache_Object_Cache_Manager::flush_cache_with_report();
                    if (empty($result['success'])) { throw new RuntimeException((string) ($result['message'] ?? 'Object cache clearing failed.')); }
                    return true;
                }, __('Object cache clearing failed.', 'ultracache'));
            }
            if (function_exists('ultracache_clear_js_analysis_cache')) {
                $this->run_purge_all_stage('js_analysis', static function () {
                    global $wpdb;
                    $result = ultracache_clear_js_analysis_cache();
                    if (false === $result) { throw new RuntimeException(__('JavaScript analysis cache could not be cleared.', 'ultracache') . ' ' . (string) $wpdb->last_error); }
                    return true;
                }, __('JavaScript analysis cache could not be cleared.', 'ultracache'));
            }

            foreach (array(
                fn() => $this->invalidate_dashboard_cache_activity_snapshot(),
                fn() => $this->record_cache_event('purge-all', array('reason' => $reason, 'source' => $source)),
                static function () use ($reason, $source) {
                    // The existing history owner bypasses storage entirely when
                    // dashboard messages are disabled. Toast delivery is separate.
                    if (class_exists('Ultra_Cache_Error_History')) {
                        Ultra_Cache_Error_History::record('cache_purge', 'purge_all_triggered',
                            __('Purge All was triggered.', 'ultracache'),
                            array('severity' => 'info', 'reason' => $reason, 'source' => $source));
                    }
                },
            ) as $diagnostic) {
                try { $diagnostic(); }
                catch (Throwable $error) { Ultra_Cache_WP::record_cache_purge_error('cache_purge', 'diagnostic_failed', $error->getMessage()); }
            }
            $successes = array_column($this->last_purge_all_result['stages'], 'success');
            $success = !in_array(false, $successes, true);
            $this->last_purge_all_result['success'] = $success;
            $this->last_purge_all_result['partial'] = !$success && in_array(true, $successes, true);
            $cache_cleared = true;
            foreach (array('page_coordination', 'html', 'css_manifest', 'generated_assets', 'collector', 'asset_references', 'fragment_cache', 'object_cache', 'js_analysis') as $stage) {
                if (isset($this->last_purge_all_result['stages'][$stage]) && empty($this->last_purge_all_result['stages'][$stage]['success'])) { $cache_cleared = false; }
            }
            $this->last_purge_all_result['cacheCleared'] = $cache_cleared;
            $after_purge_payload = array(
                'scope' => 'all',
                'reason' => $reason,
                'source' => $source,
                'localFlush' => $this->last_purge_all_result,
            );

            try { do_action('ultracache_after_purge_all', $after_purge_payload); }
            catch (Throwable $error) { Ultra_Cache_WP::record_cache_purge_error('cache_purge', 'after_purge_callback_failed', $error->getMessage()); }
            // Consume the selected warm start's real result. An action callback
            // discarded this result, acknowledging a failed schedule as success.
            if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'maybe_start_cron_warmup_after_purge')) {
                $warm_started = $this->run_purge_all_stage('warm_after_flush', function () {
                    $warm = Ultra_Cache_WP::maybe_start_cron_warmup_after_purge('manual_purge', false);
                    $this->last_purge_all_result['warmAfterFlush'] = array_intersect_key($warm,
                        array_flip(array('success', 'skipped', 'deferred', 'reason', 'message', 'queued', 'warmedThisRun')));
                    if (empty($warm['success']) && empty($warm['skipped']) && empty($warm['deferred'])) {
                        throw new RuntimeException((string) ($warm['message'] ?? __('Warm-up after Flush All Cache could not be started.', 'ultracache')));
                    }
                    return true;
                }, __('Warm-up after Flush All Cache could not be started.', 'ultracache'));
                if (!$warm_started) {
                    $success = false;
                    $this->last_purge_all_result['success'] = false;
                    $this->last_purge_all_result['partial'] = in_array(true, array_column($this->last_purge_all_result['stages'], 'success'), true);
                }
            }
            return $success;
        }

        private function acquire_page_cache_purge_ownership($ttl)
        {
            if (!empty($this->page_cache_mutation_locks)) { throw new RuntimeException("Page HTML/CSS clearing cannot run inside this request's active page-cache mutation."); }
            $lock_name = 'purge-all';
            $this->reset_cache_write_error();
            error_clear_last();
            if (!$this->acquire_runtime_lock($lock_name, $ttl)) {
                $cause = $this->get_last_cache_write_error_message();
                if ('' === $cause) { $cause = (string) (error_get_last()['message'] ?? ''); }
                throw new RuntimeException('Could not acquire page HTML/CSS clearing ownership. ' . $cause);
            }
        }

        private function retire_own_render_for_page_purge()
        {
            $this->collector_pending_dispatch = array();
            $this->collector_pending_session_dispatch = array();
            $this->google_fonts_pending_dispatch = array();
            if (is_array($this->page_cache_source)) {
                $this->page_cache_render_aborted_by_purge = true;
                $this->release_page_cache_source($this->page_cache_source);
                $this->page_cache_source = null;
            }
            // A render reservation can be retired under the common publication
            // barrier; it must not veto invalidation or republish old output.
            if ('' !== $this->page_cache_generation_lock_name) {
                $this->page_cache_render_aborted_by_purge = true;
                $this->release_page_generation_lock();
            }
        }

        private function purge_all_page_cache(array $context, $reason)
        {
            $lock_name = 'purge-all';
            // Match the affected worker's lock order: batch owner, then page
            // publication barrier. Pending changes cannot be selected or
            // reinserted between the queue reset and the physical HTML purge.
            if (!$this->acquire_affected_url_batch_lock(180)) {
                throw new RuntimeException('Could not acquire pending content-change clearing ownership.');
            }
            $page_owned = false;
            try {
                $this->acquire_page_cache_purge_ownership(180);
                $page_owned = true;
                // Complianz can regenerate its banner CSS while WordPress is
                // rendering a cache MISS. Retire our own render reservation
                // under the global barrier instead of waiting on our own FD.
                // The response must never republish the render that was retired.
                $this->retire_own_render_for_page_purge();
                // Revoke existing producer source pins before clearing their
                // records. Computation outside the short publication lock may
                // finish, but cannot recreate retired output after this purge.
                if (!$this->invalidate_page_cache_source()) {
                    throw new RuntimeException('Cache publication work could not be retired.');
                }
                if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'reset_cron_warmup_queue_after_cache_flush')) {
                    $preserve_foreground_token = sanitize_text_field((string) ($context['preserve_foreground_warm_token'] ?? ''));
                    $this->run_purge_all_stage('warm_queue', static function () use ($reason, $preserve_foreground_token) {
                        $result = Ultra_Cache_WP::reset_cron_warmup_queue_after_cache_flush($reason, $preserve_foreground_token);
                        if (is_array($result) && empty($result['queueResetSuccess'])) {
                            throw new RuntimeException((string) ($result['lastError'] ?? $result['message'] ?? 'Warm queue reset failed.'));
                        }
                        return true;
                    }, __('Warm queue reset failed.', 'ultracache'));
                }
                $this->run_purge_all_stage('affected_queue', fn() => $this->reset_affected_url_batch_after_cache_flush(),
                    __('Pending content-change work could not be cleared.', 'ultracache'));
                $this->run_purge_all_stage('completed_warm_sources', static fn() => false !== ultracache_delete_coordination_records_by_prefix(
                    'state', 'ultracache_state:completed_page_warm:'),
                    __('Completed page Warm coordination could not be cleared.', 'ultracache'));
                $this->run_purge_all_stage('fragment_cache', static fn() => Ultra_Cache_Fragment_Cache::purge(),
                    __('Fragment cache could not be cleared.', 'ultracache'));
                if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'maybe_flush_elementor_cache_before_purge')) {
                    // The external-cache coordinator owns Elementor's result.
                    try { Ultra_Cache_WP::maybe_flush_elementor_cache_before_purge($context); }
                    catch (Throwable $error) { Ultra_Cache_WP::record_cache_purge_error('elementor', 'flush_all_failed', $error->getMessage()); }
                }

                $this->run_purge_all_stage('collector', static fn() => Ultra_Cache_Collector_Store::purge(),
                    __('Collector cache and processing work could not be cleared.', 'ultracache'));
                $html_cleared = $this->run_purge_all_stage('html', fn() => $this->purge_cache_directory_preserving_google_fonts(true),
                    __('Some HTML cache files could not be removed. See the filesystem errors in Error History.', 'ultracache'));
                if ($html_cleared) {
                    $this->run_purge_all_stage('asset_references', static fn() => Ultra_Cache_WP::purge_cache_asset_registries(),
                        __('Cache asset references and rewrite maps could not be cleared.', 'ultracache'));
                }
                $css_cleared = $this->run_purge_all_stage('css_manifest', fn() => $this->delete_frontpage_css_bundle('', true),
                    __('The CSS bundle manifest could not be cleared.', 'ultracache'));
                $this->run_purge_all_stage('generated_assets', function () {
                    $cleared = true;
                    foreach (array('font-css', 'optimized-css', 'deferred-inline-js', 'js-source-facts') as $bucket) {
                        if (!$this->recursive_delete(rtrim(ultracache_generated_asset_dir($bucket), '/\\'))) { $cleared = false; }
                    }
                    return $this->clear_runtime_font_css_map_cache() && $cleared;
                }, __('Some generated frontend cache files could not be removed.', 'ultracache'));
                self::ensure_cache_directories();
                if ($html_cleared && $css_cleared && class_exists('Ultra_Cache_Media_Converter')) {
                    $this->run_purge_all_stage('media_page_invalidations',
                        static fn() => Ultra_Cache_Media_Converter::get_instance()->retire_media_page_invalidations_after_cache_flush(),
                        __('Covered image page invalidations could not be retired.', 'ultracache'));
                }

                // Ownership completed; HTML/CSS and queue outcomes are reported
                // separately. A queue error does not mean cache deletion failed.
                return true;
            } finally {
                if ($page_owned) { $this->release_runtime_lock($lock_name, true); }
                $this->release_affected_url_batch_lock();
            }
        }
        public function purge_url($url)
        {
            return $this->purge_urls(array($url), 'url', array('url' => $url));
        }
        /**
         * Purge only page-cache variants for one URL while preserving generated
         * CSS bundles and their manifest entries.
         *
         * @param string $url Local page URL.
         * @param string $scope Reason reported to the normal purge integrations.
         * @return bool
         */
        public function purge_page_cache_url_only($url, $scope = 'lcp-refresh')
        {
            $normalized_url = $this->normalize_url($url);
            if ('' === $normalized_url || !$this->is_cacheable_local_url($normalized_url)) {
                return false;
            }

            $success = $this->purge_page_cache_variants_for_url($normalized_url);

            $this->record_cache_event('purge-' . sanitize_key((string) $scope), array(
                'scope'               => $scope,
                'url'                 => $normalized_url,
                'count'               => 1,
                'urls'                => array($normalized_url),
                'truncated'           => false,
                'preserve_css_bundle' => true,
            ));

            do_action('ultracache_after_purge_urls', array($normalized_url), $scope, array(
                'url'                 => $normalized_url,
                'preserve_css_bundle' => true,
            ));

            return $success;
        }
        private function purge_page_cache_variants_for_url($url, $legacy_media_ready = false, &$invalidated = null, $changed_at = 0)
        {
            $invalidated = true;
            $paths = $this->get_cache_paths_for_url($url);
            if (!$paths) { return true; }
            $lock = $this->acquire_page_cache_variant_family_lock(reset($paths));
            if (empty($lock['acquired'])) {
                $this->set_cache_write_error((string) ($lock['code'] ?? 'cache_mutation_lock_failed'),
                    (string) ($lock['message'] ?? 'Could not acquire URL cache deletion ownership.'), array('url' => $url, 'action' => 'purge_url'));
                return false;
            }
            try {
                if ($changed_at > 0 && $this->completed_warm_covers_change($url, $changed_at)) {
                    $invalidated = false;
                    return true;
                }
                if ($legacy_media_ready && $this->collector_generates_immutable_images()) {
                    $legacy = false;
                    foreach ($paths as $file) {
                        $cause = '';
                        if ($this->page_cache_data_path_is_absent($file, $cause)) { continue; }
                        if ('' !== $cause) {
                            $this->record_page_cache_publication_failure($file, 'media-availability-read', $url, $cause);
                            return false;
                        }
                        $publication = ultracache_page_cache_read_publication_header($file);
                        if (empty($publication['processing']['immutable_images'])) { $legacy = true; break; }
                    }
                    // Legacy derivative availability does not change original
                    // page content or the collector's immutable image inputs.
                    // Keep its existing publication and live source observation.
                    // Older/lookup-only HTML still takes the actual purge below.
                    if (!$legacy) { $invalidated = false; return true; }
                }
                if (!ultracache_delete_state_record($this->completed_warm_source_state_name($url))) {
                    $this->set_cache_write_error('warm_completion_retirement_failed',
                        'The selected URL Warm coordination could not be retired.', array('url' => $url, 'action' => 'purge_url'));
                    return false;
                }
                $success = $this->invalidate_page_cache_source($url);
                foreach ($paths as $file) { if (!$this->delete_cache_variants($file)) { $success = false; } }
                return $success;
            } finally { $this->release_page_cache_variant_family_lock($lock); }
        }
        public function purge_urls(array $urls, $scope = 'batch', array $payload = array(), &$invalidated_count = null)
        {
            $invalidated_count = 0;
            $purged_urls = array();
            $success = true;
            $unchanged = false;

            foreach ($urls as $url) {
                $normalized_url = $this->normalize_url($url);
                if ('' === $normalized_url || !$this->is_cacheable_local_url($normalized_url)) {
                    continue;
                }

                $invalidated = true;
                if (!$this->purge_page_cache_variants_for_url($normalized_url, !empty($payload['legacy_media_output_ready']), $invalidated,
                    (float) ($payload['_content_change_times'][$normalized_url] ?? 0))) {
                    if ($this->page_cache_publication_retired) { return false; }
                    $success = false;
                }
                if (!$invalidated) { $unchanged = true; continue; }

                $this->reset_atomic_write_error();
                if (!$this->delete_frontpage_css_bundle($normalized_url)) {
                    if ($this->page_cache_publication_retired) { return false; }
                    $success = false;
                    Ultra_Cache_WP::record_cache_purge_error('css_bundle', 'url_registry_purge_failed',
                        __('The page CSS bundle registry entry could not be cleared.', 'ultracache'), array(
                            'url' => $normalized_url,
                            'file' => $this->get_css_bundle_registry_identity(),
                            'action' => 'purge_url',
                            'detail' => wp_json_encode($this->get_last_atomic_write_error()),
                        ));
                }

                $purged_urls[$normalized_url] = $normalized_url;
            }

            if (empty($purged_urls)) {
                return $success && $unchanged;
            }

            $purged_urls = array_values($purged_urls);
            $invalidated_count = count($purged_urls);
            $primary_url = isset($purged_urls[0]) ? $purged_urls[0] : '';
            $event_payload = $payload;
            unset($event_payload['_content_change_times']);
            $this->record_cache_event(
                'purge-' . sanitize_key((string) $scope),
                array_merge(
                    array(
                        'scope'     => (string) $scope,
                        'url'       => $primary_url,
                        'count'     => count($purged_urls),
                        'urls'      => array_slice($purged_urls, 0, 20),
                        'truncated' => count($purged_urls) > 20,
                    ),
                    $event_payload
                )
            );

            do_action('ultracache_after_purge_urls', $purged_urls, (string) $scope, array_merge(array('url' => $primary_url), $payload));

            return $success;
        }
        public function purge_page_by_url($url)
        {
            return $this->purge_url($url);
        }
        public function purge_post_cache($post_id)
        {
            $this->purge_related_post_urls((int) $post_id);
        }
        private function purge_related_post_urls($post_id)
        {
            $post_id = (int) $post_id;
            $affected_plan = $this->get_affected_url_plan_for_post($post_id);
            $this->purge_urls(
                $affected_plan['purgeUrls'],
                'related-post',
                array(
                    'post_id'        => $post_id,
                    'warm_url_count' => count($affected_plan['warmUrls']),
                )
            );
        }
        private function invalidate_dashboard_cache_activity_snapshot()
        {
            if (!function_exists('ultracache_mutate_state_record')) {
                return;
            }

            return self::mutate_dashboard_diagnostic_state(
                'ultracache_state:dashboard.page_cache_activity',
                static function ($payload) {
                    $payload = is_array($payload) ? $payload : array();
                    $payload['dirty'] = true;
                    $payload['dirtyAt'] = time();
                    return $payload;
                },
                array(
                    'path' => '',
                    'modified' => 0,
                    'size' => 0,
                    'pageFiles' => 0,
                    'scannedFiles' => 0,
                    'partial' => false,
                    'partialReason' => '',
                    'computedAt' => 0,
                    'dirty' => true,
                    'dirtyAt' => time(),
                )
            );
        }
}
