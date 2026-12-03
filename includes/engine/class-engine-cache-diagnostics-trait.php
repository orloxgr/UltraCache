<?php
/** Cache resource measurements and operational diagnostics, without request counters. */
if (!defined('ABSPATH')) { exit; }
trait Ultra_Cache_Engine_Cache_Diagnostics_Trait
{
        private function record_last_css_bundle_summary(array $result = array())
        {
            if (!function_exists('update_option')) {
                return;
            }

            $stats = isset($result['stats']) && is_array($result['stats']) ? $result['stats'] : array();
            $verification = isset($result['warmVerification']) && is_array($result['warmVerification']) ? $result['warmVerification'] : array();
            $source_urls = isset($result['sourceUrls']) && is_array($result['sourceUrls']) ? array_values(array_unique(array_map('strval', $result['sourceUrls']))) : array();

            $summary = array(
                'version' => (defined('ULTRACACHE_VERSION') ? (string) ULTRACACHE_VERSION : ''),
                'success' => !empty($result['success']),
                'message' => isset($result['message']) ? (string) $result['message'] : '',
                'bundleCount' => max(0, (int) ($result['bundleCount'] ?? 0)),
                'bundleFile' => isset($result['bundleFile']) ? (string) $result['bundleFile'] : '',
                'bundleUrl' => isset($result['bundleUrl']) ? (string) $result['bundleUrl'] : '',
                'bundleBytes' => max(0, (int) ($result['bundleBytes'] ?? 0)),
                'delayedFontFile' => isset($result['delayedFontFile']) ? (string) $result['delayedFontFile'] : '',
                'delayedFontUrl' => isset($result['delayedFontUrl']) ? (string) $result['delayedFontUrl'] : '',
                'delayedFontBytes' => max(0, (int) ($result['delayedFontBytes'] ?? 0)),
                'delayedFontFaceBlocks' => max(0, (int) ($result['delayedFontFaceBlocks'] ?? ($stats['delayedFontFaceBlocks'] ?? 0))),
                'stylesBundled' => max(0, (int) ($stats['bundled'] ?? 0)),
                'stylesScanned' => max(0, (int) ($stats['scanned'] ?? 0)),
                'stylesSkipped' => max(0, (int) ($stats['skipped'] ?? 0)),
                'stylesUnresolved' => max(0, (int) ($stats['unresolved'] ?? 0)),
                'sourceUrlCount' => count($source_urls),
                'sourceUrls' => array_slice($source_urls, 0, 25),
                'warmVerification' => array(
                    'checked' => !empty($verification['checked']),
                    'cachedHtmlAvailable' => !empty($verification['cachedHtmlAvailable']),
                    'containsCssBundle' => !empty($verification['containsCssBundle']),
                    'cssBundleRefs' => max(0, (int) ($verification['cssBundleRefs'] ?? 0)),
                    'stylesheetLinks' => max(0, (int) ($verification['stylesheetLinks'] ?? 0)),
                    'message' => isset($verification['message']) ? (string) $verification['message'] : '',
                ),
                'time' => current_time('timestamp'),
                'time_mysql' => current_time('mysql'),
            );

            update_option('ultracache_last_css_bundle_summary', $summary, false);
        }

        public static function get_stats()
        {
            $count = 0;
            $size = 0;

            if (is_dir(ULTRACACHE_CACHE_DIR)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator(ULTRACACHE_CACHE_DIR, FilesystemIterator::SKIP_DOTS)
                );

                foreach ($iterator as $item) {
                    if ($item->isFile()) {
                        $size += (int) $item->getSize();
                        if ('html' === strtolower($item->getExtension())) {
                            $count++;
                        }
                    }
                }
            }

            return array(
                    'pageCacheFiles' => $count,
                    'cacheSizeBytes' => $size,
                    'cacheSizeHuman' => function_exists('size_format') ? size_format($size, 2) : (string) $size,
            );
        }

        private function record_cache_event($type, array $payload = array())
        {
            $bucket = '';
            if (!empty($payload['bucket'])) {
                $bucket = (string) $payload['bucket'];
            } elseif (!empty($payload['file'])) {
                $bucket = $this->infer_html_representation_from_cache_path($payload['file']);
            } elseif (!empty($payload['files']) && is_array($payload['files'])) {
                foreach ($payload['files'] as $file) {
                    $bucket = $this->infer_html_representation_from_cache_path($file);
                    if ('' !== $bucket) {
                        break;
                    }
                }
            }

            $event = array_merge(
                array(
                    'type'      => (string) $type,
                    'status'    => (string) $type,
                    'time'      => current_time('timestamp'),
                    'time_mysql'=> current_time('mysql'),
                    'bucket'    => $bucket,
                    'reason'    => isset($payload['reason']) ? (string) $payload['reason'] : '',
                    'payload'   => $payload,
                ),
                $payload
            );

            if (!function_exists('ultracache_mutate_state_record')) {
                return;
            }

            $payload = array(
                'event' => $event,
                'recordedAt' => time(),
                'contractVersion' => 1,
            );
            return self::mutate_dashboard_diagnostic_state(
                'ultracache_state:dashboard.last_cache_event',
                static function () use ($payload) {
                    return $payload;
                },
                $payload
            );
        }

        private static function mutate_dashboard_diagnostic_state($state_name, callable $mutator, array $initial_payload)
        {
            try {
                $result = ultracache_mutate_state_record($state_name, $mutator, 3, $initial_payload);
            } catch (Throwable $error) {
                $result = array('success' => false, 'reason' => 'storage_exception', 'error' => $error->getMessage());
            }
            if (!empty($result['success'])) { return true; }
            if (class_exists('Ultra_Cache_Error_History')) {
                try {
                    Ultra_Cache_Error_History::record('cache_diagnostics', 'dashboard_state_failed',
                        __('Cache dashboard data could not be updated.', 'ultracache'),
                        array('stage' => (string) $state_name, 'reason' => (string) ($result['reason'] ?? ''),
                            'detail' => (string) ($result['error'] ?? '')));
                } catch (Throwable $ignored) { /* Diagnostic storage is independent of cache work. */ }
            }
            return false;
        }
}
