<?php
/**
 * Engine-level page and generated frontend asset purge after successful updates.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Update_Cache_Purge_Trait
{
    private $last_update_purge_result = array();

    public function get_last_update_purge_result()
    {
        return $this->last_update_purge_result;
    }

    private function run_update_purge_stage($stage, callable $operation)
    {
        try {
            $success = false !== $operation();
            $message = $success ? '' : 'Post-update cache operation failed: ' . $stage . '.';
        } catch (Throwable $error) {
            $success = false;
            $message = $error->getMessage();
        }
        $this->last_update_purge_result['stages'][$stage] = array('success' => $success, 'message' => $message);
        if (!$success) {
            try { Ultra_Cache_WP::record_cache_purge_error('update_cache', $stage . '_failed', $message, array('stage' => $stage, 'action' => 'update_purge')); }
            catch (Throwable $ignored) { /* Diagnostics never cancel independent clearing. */ }
        }
        return $success;
    }

    /**
     * Purge page HTML and generated frontend assets after a successful update.
     *
     * Object-cache and optimized-media directories are intentionally untouched.
     *
     * @param array $context Update context for diagnostics.
     * @return bool
     */
    public function purge_frontend_cache_after_update(array $context = array())
    {
        $this->last_update_purge_result = array('success' => false, 'stages' => array());
        // Share the actual HTML mutation barrier with other full-page purges.
        // A separate update lock allowed a writer to commit after this purge
        // had already returned success. No content/generation approval is needed.
        $lock_name = 'purge-all';
        try {
            $this->acquire_page_cache_purge_ownership(180);
        } catch (Throwable $error) {
            $this->last_update_purge_result['message'] = $error->getMessage();
            return false;
        }

        try {
            $this->retire_own_render_for_page_purge();
            if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'reset_cron_warmup_queue_after_cache_flush')) {
                try {
                    $queue_reset = Ultra_Cache_WP::reset_cron_warmup_queue_after_cache_flush('update_purge');
                    if (is_array($queue_reset) && empty($queue_reset['queueResetSuccess'])) {
                        $this->record_update_warm_reset_failure((string) ($queue_reset['lastError'] ?? $queue_reset['message'] ?? 'Warm queue reset failed.'));
                    }
                } catch (Throwable $error) {
                    $this->record_update_warm_reset_failure($error->getMessage());
                }
            }

            // Existing exclusive publication ownership drains actual writes.
            // Source invalidation at deletion prevents old renders republishing;
            // the update does not wait for whole WordPress/loopback renders.
            $html_cleared = $this->run_update_purge_stage('html', function () {
                return $this->purge_cache_directory_preserving_google_fonts();
            });
            if ($html_cleared && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'mark_all_cache_asset_refs_inactive')) {
                try { Ultra_Cache_WP::mark_all_cache_asset_refs_inactive(); }
                catch (Throwable $ignored) { /* Reference bookkeeping cannot veto independent clearing. */ }
            }

            // Remove manifests/maps so new frontend output is rebuilt, while
            // retaining old hashed assets for stale browser/proxy HTML until
            // normal generated-asset cleanup ages them out.
            $css_cleared = $this->run_update_purge_stage('css_manifest', function () {
                return $this->delete_frontpage_css_bundle();
            });
            $fonts_cleared = $this->run_update_purge_stage('font_maps', function () {
                return $this->clear_runtime_font_css_map_cache();
            });
            $success = $html_cleared && $css_cleared && $fonts_cleared;
            $this->last_update_purge_result['success'] = $success;
            self::ensure_cache_directories();

            $this->invalidate_dashboard_cache_activity_snapshot();
            $payload = array(
                'scope'       => 'update',
                'update_type' => sanitize_key((string) ($context['update_type'] ?? '')),
                'bulk'        => !empty($context['bulk']),
                'items'       => array_values(array_filter((array) ($context['items'] ?? array()), 'is_scalar')),
            );
            $this->record_cache_event('purge-after-update', $payload);

            $payload['success'] = $success;
            try { do_action('ultracache_after_update_purge', $payload); }
            catch (Throwable $error) {
                try { Ultra_Cache_WP::record_cache_purge_error('update_cache', 'update_hook_failed', $error->getMessage(), array('stage' => 'after-update-purge', 'action' => 'update_purge')); }
                catch (Throwable $ignored) { /* Clearing already happened. */ }
            }
            return $success;
        } finally {
            $this->release_runtime_lock($lock_name, true);
        }
    }

    private function record_update_warm_reset_failure($message)
    {
        if (!class_exists('Ultra_Cache_Error_History')) { return; }
        try {
            Ultra_Cache_Error_History::record('update_cache', 'warm_queue_reset_failed',
                'Post-update warm queue reset failed; cache invalidation was still attempted.',
                array('stage' => 'warm-queue-reset', 'detail' => (string) $message));
        } catch (Throwable $ignored) { /* Diagnostic failure does not cancel invalidation. */ }
    }

}
