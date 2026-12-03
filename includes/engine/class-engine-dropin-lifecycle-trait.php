<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Activation, cache directory, advanced-cache drop-in, and recursive cleanup helpers for the engine.
 */
trait Ultra_Cache_Engine_Dropin_Lifecycle_Trait
{
        public static function activate()
        {
            self::ensure_cache_directories();
            self::setup_advanced_cache();
        }

        public static function deactivate()
        {
            self::maybe_remove_advanced_cache();
        }

        public static function ensure_cache_directories()
        {
            $dirs = array(
                ULTRACACHE_CACHE_DIR,
                ULTRACACHE_AVIF_DIR,
                ULTRACACHE_WEBP_DIR,
                ultracache_generated_asset_dir('google-fonts'),
            );

            foreach ($dirs as $dir) {
                if (!file_exists($dir)) {
                    wp_mkdir_p($dir);
                }

                $index_file = trailingslashit($dir) . 'index.php';
                if (!file_exists($index_file)) {
                    ultracache_safe_file_put_contents($index_file, "<?php\n// Silence is golden.\n");
                }
            }
        }

        public static function setup_advanced_cache($profile = false)
        {
            return Ultra_Cache_Storage_Lifecycle::with_current_configuration(
                static fn()=>self::setup_advanced_cache_owned($profile));
        }

        private static function setup_advanced_cache_owned($profile)
        {
            $profile = (bool) $profile;
            $checkpoint = function ($stage, array $extra = array()) use ($profile) {
                if ($profile && function_exists('ultracache_request_profile_checkpoint')) {
                    ultracache_request_profile_checkpoint('advanced_cache_setup_' . $stage, $extra);
                }
            };

            $target = function_exists('ultracache_dropin_path') ? ultracache_dropin_path('advanced-cache.php') : '';
            if ('' === $target) {
                $checkpoint('skipped', array('reason' => 'filesystem_unavailable'));
                return;
            }
            $marker = 'UltraCache advanced-cache drop-in';


            $checkpoint('template_read_start');
            $dropin = self::get_advanced_cache_dropin_contents();
            $checkpoint('template_read_end', array('dropin_bytes' => strlen((string) $dropin)));
            if ('' === $dropin) {
                $checkpoint('skipped', array('reason' => 'template_empty'));
                return;
            }

            if (ultracache_dropin_exists('advanced-cache.php')) {
                $checkpoint('existing_read_start', array('target' => basename((string) $target)));
                $existing = ultracache_read_dropin('advanced-cache.php');
                $checkpoint('existing_read_end', array('existing_bytes' => is_string($existing) ? strlen($existing) : 0));
                if (is_string($existing) && $existing === $dropin) {
                    $checkpoint('unchanged', array('result' => 'already_current'));
                    return;
                }

                if (is_string($existing) && '' !== $existing && false === strpos($existing, $marker)) {
                    $conflict_status = class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_cache_conflict_preflight_status')
                        ? Ultra_Cache_WP::get_cache_conflict_preflight_status(true, false)
                        : array('blocked' => true);
                    if (!empty($conflict_status['blocked'])) {
                        $checkpoint('skipped', array('reason' => 'active_foreign_page_cache'));
                        return;
                    }
                    if (!ultracache_delete_dropin('advanced-cache.php')) {
                        $checkpoint('skipped', array('reason' => 'foreign_dropin_remove_failed'));
                        return;
                    }
                }
            }

            $checkpoint('write_start');
            if (!ultracache_write_dropin('advanced-cache.php', $dropin)) {
                $checkpoint('write_failed');
                return;
            }
            $checkpoint('write_end', array('result' => 'written'));
        }

        public static function get_advanced_cache_dropin_status()
        {
            $status = array(
                'exists' => false,
                'readable' => false,
                'has_marker' => false,
                'build' => '',
                'expected_build' => defined('ULTRACACHE_VERSION') ? (string) ULTRACACHE_VERSION : '',
                'config_hash' => '',
                'expected_config_hash' => self::get_embedded_runtime_config_hash(),
                'config_in_sync' => false,
                'healthy' => false,
                'reason' => '',
            );

            $target = function_exists('ultracache_dropin_path') ? ultracache_dropin_path('advanced-cache.php') : '';
            if ('' === $target) {
                $status['reason'] = 'filesystem_unavailable';
                return $status;
            }
            $contents = ultracache_read_dropin('advanced-cache.php');
            $status['readable'] = is_string($contents);
            $status['exists'] = $status['readable'];
            if (!$status['readable']) {
                // A denied metadata probe does not establish that the runtime
                // is missing. Keep real read failure distinct from absence.
                $missing = false;
                try {
                    $status['exists'] = ultracache_dropin_exists('advanced-cache.php');
                    $filesystem = ultracache_get_wp_filesystem();
                    $listing_error = '';
                    $missing = $filesystem && ultracache_dropin_provider_confirms_absence($filesystem,
                        ultracache_filesystem_provider_path($filesystem, $target), $listing_error);
                } catch (\Throwable $error) { /* The actual read already reports its failure; status remains read_failed. */ }
                $status['reason'] = $missing ? 'missing' : 'read_failed';
                return $status;
            }

            if (!is_string($contents) || '' === $contents) {
                $status['reason'] = 'read_failed';
                return $status;
            }

            $status['has_marker'] = false !== strpos($contents, 'UltraCache advanced-cache drop-in');
            if (preg_match('/Drop-in Build:\s*([^\r\n*]+)/', $contents, $matches)) {
                $status['build'] = trim((string) $matches[1]);
            }
            if (preg_match('/Embedded Runtime Config Hash:\s*([a-f0-9]{64})/i', $contents, $matches)) {
                $status['config_hash'] = strtolower(trim((string) $matches[1]));
            }
            $status['config_in_sync'] = '' !== $status['config_hash']
                && hash_equals((string) $status['expected_config_hash'], (string) $status['config_hash']);

            if (!$status['has_marker']) {
                $status['reason'] = 'foreign_dropin';
                return $status;
            }

            if ('' !== $status['expected_build'] && '' !== $status['build'] && $status['build'] !== $status['expected_build']) {
                $status['reason'] = 'stale_build';
                return $status;
            }

            if ('' === $status['build']) {
                $status['reason'] = 'build_marker_missing';
                return $status;
            }

            if (!$status['config_in_sync']) {
                $status['reason'] = 'embedded_config_stale';
                return $status;
            }

            $status['healthy'] = true;
            $status['reason'] = 'current';
            return $status;
        }

        private static function get_embedded_runtime_config_json()
        {
            $runtime = array();
            if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_embedded_runtime_config')) {
                $runtime = Ultra_Cache_WP::get_embedded_runtime_config();
            }

            $json = wp_json_encode(is_array($runtime) ? $runtime : array(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return is_string($json) ? $json : '{}';
        }

        private static function get_embedded_runtime_config_hash()
        {
            return hash('sha256', self::get_embedded_runtime_config_json());
        }

        public static function get_advanced_cache_dropin_contents()
        {
            $template = ultracache_plugin_dir('templates/advanced-cache-template.php');
            $dropin = (string) ultracache_read_installed_plugin_file('templates/advanced-cache-template.php', 'advanced_cache_template');
            if ('' === $dropin) {
                ultracache_filesystem_failure('advanced-cache generation failed', array('context' => 'generate-advanced-cache', 'path' => $template, 'stage' => 'template-read', 'reason' => 'required-template-empty-or-read-failed'));
                return '';
            }

            if (function_exists('ultracache_harden_advanced_cache_query_identity_template')) {
                $dropin = ultracache_harden_advanced_cache_query_identity_template($dropin);
                if ('' === $dropin) {
                    ultracache_filesystem_failure('advanced-cache generation failed', array('context' => 'generate-advanced-cache', 'path' => $template, 'stage' => 'query-identity-generation', 'reason' => 'template-contract-mismatch'));
                    return '';
                }
            }

            $snapshot_source = ultracache_read_installed_plugin_file('includes/core/page-cache-snapshot-functions.php', 'page_cache_snapshot_source');
            if (!is_string($snapshot_source) || 0 !== strpos($snapshot_source, '<?php')) { return ''; }
            $dropin = str_replace('/*__ULTRACACHE_PAGE_CACHE_SNAPSHOT_FUNCTIONS__*/', substr($snapshot_source, 5), $dropin);


            return str_replace(
                array(
                    '__ULTRACACHE_DROPIN_BUILD__',
                    '__ULTRACACHE_SITE_NAMESPACE_SEED__',
                    '__ULTRACACHE_PHP_SESSION_HIT_FILE__',
                    '__ULTRACACHE_REUSE_FINALIZATION_FILE__',
                    '__ULTRACACHE_CACHE_DIR__',
                    '__ULTRACACHE_RUNTIME_CONFIG_JSON__',
                    '__ULTRACACHE_RUNTIME_CONFIG_HASH__',
                ),
                array(
                    ULTRACACHE_VERSION,
                    ultracache_php_string_literal(ultracache_site_namespace_seed()),
                    ultracache_php_string_literal(ultracache_plugin_dir('includes/session/class-php-session-public-hit.php')),
                    ultracache_php_string_literal(ultracache_plugin_dir('includes/integrations/varnish/esi/class-reuse-finalization-bootstrap.php')),
                    ultracache_php_string_literal(untrailingslashit(ULTRACACHE_CACHE_DIR)),
                    ultracache_php_string_literal(self::get_embedded_runtime_config_json()),
                    self::get_embedded_runtime_config_hash(),
                ),
                $dropin
            );
        }

        public static function maybe_remove_advanced_cache()
        {
            $target = function_exists('ultracache_dropin_path') ? ultracache_dropin_path('advanced-cache.php') : '';
            if ('' === $target) {
                return false;
            }
            $contents = ultracache_read_dropin('advanced-cache.php');
            if (!is_string($contents)) {
                $filesystem = ultracache_get_wp_filesystem();
                $listing_error = '';
                return $filesystem && ultracache_dropin_provider_confirms_absence($filesystem,
                    ultracache_filesystem_provider_path($filesystem, $target), $listing_error);
            }
            if (ultracache_is_owned_dropin_contents('advanced-cache.php', $contents)) {
                return ultracache_delete_dropin('advanced-cache.php');
            }
            return true;
        }

        private function recursive_delete($dir)
        {
            if (is_link($dir) || !is_dir($dir)) {
                return $this->delete_page_cache_data_path($dir, false, 'page_cache_recursive_delete');
            }
            $items = $this->scan_page_cache_data_directory($dir, 'page_cache_recursive_delete');
            if (!is_array($items)) { return false; }
            $deleted = true;
            foreach ($items as $item) {
                if ('.' === $item || '..' === $item) { continue; }
                $path = $dir . DIRECTORY_SEPARATOR . $item;
                if (is_dir($path) && !is_link($path)) {
                    if (!$this->recursive_delete($path)) { $deleted = false; }
                } elseif (!$this->delete_page_cache_data_path($path, false, 'page_cache_recursive_delete')) { $deleted = false; }
            }
            return $deleted && $this->delete_page_cache_data_path($dir, true, 'page_cache_recursive_delete');
        }

}
