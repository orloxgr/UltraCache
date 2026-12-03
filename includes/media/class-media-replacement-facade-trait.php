<?php
/**
 * Compatibility facade for the UltraCache Media Library replacement service.
 */

defined('ABSPATH') || exit;

trait Ultra_Cache_Media_Replacement_Facade_Trait {

	/**
	 * Media Library replacement service.
	 *
	 * @var Ultra_Cache_Media_Replacement_Manager|null
	 */
	private $media_replacement_manager = null;

	/**
	 * Load the Media Library replacement service implementation on demand.
	 *
	 * The compatibility facade remains available on every media converter load,
	 * while the manager and its large implementation traits are parsed only when
	 * a dashboard REST, WP-CLI, cron, or direct replacement call actually needs them.
	 *
	 * @return void
	 */
	private function load_media_replacement_manager_class() {
		if (class_exists('Ultra_Cache_Media_Replacement_Manager', false)) {
			return;
		}

		require_once ultracache_plugin_dir('includes/media/class-media-replacement-manager.php');

		if (!class_exists('Ultra_Cache_Media_Replacement_Manager', false)) {
			throw new RuntimeException('UltraCache Media Library replacement service could not be loaded.');
		}
	}

	/**
	 * Read the independent Media Library replacement target format.
	 *
	 * @return string
	 */
	private function get_media_replacement_format() {
		if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
			$settings = Ultra_Cache_WP::get_settings();
			$format = isset($settings['media_replacement_format']) ? strtolower(trim((string) $settings['media_replacement_format'])) : 'webp';
		} else {
			$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
			$format = isset($settings['mediaReplacementFormat']) ? strtolower(trim((string) $settings['mediaReplacementFormat'])) : 'webp';
		}

		return in_array($format, array('avif', 'webp'), true) ? $format : 'webp';
	}

	/**
	 * Get the Media Library replacement service.
	 *
	 * @return Ultra_Cache_Media_Replacement_Manager
	 */
	private function get_media_replacement_manager() {
		$this->load_media_replacement_manager_class();

		if (!$this->media_replacement_manager instanceof Ultra_Cache_Media_Replacement_Manager) {
			$this->media_replacement_manager = new Ultra_Cache_Media_Replacement_Manager(
				array(
					'get_avif_path_from_source'                     => function ($source_file) {
						return $this->get_avif_path_from_source($source_file);
					},
					'get_media_replacement_format'                 => function () {
						return $this->get_media_replacement_format();
					},
					'get_media_queue_table_name'                    => function () {
						return $this->get_media_queue_table_name();
					},
					'get_uploads_relative_path_from_source'         => function ($source_file) {
						return $this->get_uploads_relative_path_from_source($source_file);
					},
					'get_webp_path_from_source'                     => function ($source_file) {
						return $this->get_webp_path_from_source($source_file);
					},
					'is_valid_generated_media_file'                 => function ($file, $format, $context = '') {
						return $this->is_valid_generated_media_file($file, $format, $context);
					},
					'generate_replacement_source' => function ($source_file, $format) {
						$generated = 'avif' === $format ? $this->to_avif($source_file) : $this->to_webp($source_file);
						return array('success' => (bool) $generated, 'path' => 'avif' === $format ? $this->get_avif_path_from_source($source_file) : $this->get_webp_path_from_source($source_file),
							'message' => (string) (($this->last_media_conversion_failure['failureDetail'] ?? '') ?: ($this->last_media_conversion_failure['skipDetail'] ?? '')));
					},
					'media_queue_table_exists'                      => function () {
						return $this->media_queue_table_exists();
					},
					'optimized_storage_ensure_directory'            => function ($dir) {
						return $this->optimized_storage_ensure_directory($dir);
					},
					'optimized_storage_filesystem'                  => function () {
						return $this->optimized_storage_filesystem();
					},
					'optimized_storage_forget_path'                 => function ($path) {
						return $this->optimized_storage_forget_path($path);
					},
					'optimized_storage_harden_upload_permissions'   => function ($path, $type = 'file') {
						return $this->optimized_storage_harden_upload_permissions($path, $type);
					},
					'optimized_storage_path_exists'                 => function ($path, $refresh = false) {
						return $this->optimized_storage_path_exists($path, $refresh);
					},
					'optimized_storage_readable_source_exists'      => function ($path) {
						return $this->optimized_storage_readable_source_exists($path);
					},
					'path_is_within_root'                           => function ($path, $root) {
						return $this->path_is_within_root($path, $root);
					},
					'reconcile_media_queue_units_for_attachment'     => function ($attachment_id, $format, $create_parent = false) {
						return $this->reconcile_media_queue_units_for_attachment($attachment_id, $format, $create_parent);
					},
					'get_media_queue_readiness_diagnostics'       => function ($attachment_ids, $format) {
						return $this->get_media_queue_readiness_diagnostics($attachment_ids, $format);
					},
					'upsert_media_queue_item'                     => function ($attachment_id, $format, $status, $last_error, $attempts, $force_pending) {
						return $this->upsert_media_queue_item($attachment_id, $format, $status, $last_error, $attempts, $force_pending);
					},
					'process_media_queue_batch'                   => function (array $args) {
						return $this->process_media_queue_batch($args);
					},
				)
			);
		}

		return $this->media_replacement_manager;
	}

    /** Convert a failed durable progress write into the existing API error shape. */
    private function call_media_replacement_service($method, array $arguments = array()) {
        try {
            return $this->get_media_replacement_manager()->{$method}(...$arguments);
        } catch (Ultra_Cache_Media_Replacement_Storage_Exception $error) {
            $message = $error->getMessage();
            try {
                Ultra_Cache_Error_History::record('media_replacement', 'workflow_storage_failed', $message,
                    array('action' => $method, 'detail' => $message));
            } catch (Throwable $ignored) {
                // Diagnostics cannot replace the real storage failure or veto
                // other independent media operations.
            }
            return array('success' => false, 'storageError' => true, 'readyForReplacement' => false,
                'code' => 'media_replacement_state_not_saved',
                'message' => $message);
        }
    }

	public function prepare_media_library_replacement_foundation($args = array()) {
		return $this->call_media_replacement_service('prepare_media_library_replacement_foundation', array($args));
	}

	public function get_media_library_replacement_cleanup_preview($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_cleanup_preview', array($args));
	}

	public function scan_media_library_replacement_database_references($args = array()) {
		return $this->call_media_replacement_service('scan_media_library_replacement_database_references', array($args));
	}

	public function match_media_library_replacement_database_references($args = array()) {
		return $this->call_media_replacement_service('match_media_library_replacement_database_references', array($args));
	}

	public function apply_media_library_replacement_database_replacements($args = array()) {
		return $this->call_media_replacement_service('apply_media_library_replacement_database_replacements', array($args));
	}

	public function verify_media_library_replacement_database_replacements($args = array()) {
		return $this->call_media_replacement_service('verify_media_library_replacement_database_replacements', array($args));
	}

	public function rollback_media_library_replacement_database_replacements($args = array()) {
		return $this->call_media_replacement_service('rollback_media_library_replacement_database_replacements', array($args));
	}

	public function get_media_library_replacement_database_replacement_preview($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_database_replacement_preview', array($args));
	}

	public function copy_media_library_replacement_files($args = array()) {
		return $this->call_media_replacement_service('copy_media_library_replacement_files', array($args));
	}

	public function prepare_media_library_replacement_metadata_updates($args = array()) {
		return $this->call_media_replacement_service('prepare_media_library_replacement_metadata_updates', array($args));
	}

	public function apply_media_library_replacement_metadata_updates($args = array()) {
		return $this->call_media_replacement_service('apply_media_library_replacement_metadata_updates', array($args));
	}

	public function rollback_media_library_replacement_metadata_updates($args = array()) {
		return $this->call_media_replacement_service('rollback_media_library_replacement_metadata_updates', array($args));
	}

	public function get_media_library_replacement_readiness_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_readiness_status', array());
	}

	public function scan_media_library_replacement_readiness_inventory($args = array()) {
		return $this->call_media_replacement_service('scan_media_library_replacement_readiness_inventory', array($args));
	}

	public function get_media_library_replacement_blockers($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_blockers', array($args));
	}

	public function save_media_library_replacement_blocker_decisions($args = array()) {
		return $this->call_media_replacement_service('save_media_library_replacement_blocker_decisions', array($args));
	}

	public function scan_media_library_replacement_eligible_items($args = array()) {
		return $this->call_media_replacement_service('scan_media_library_replacement_eligible_items', array($args));
	}

	public function expand_media_library_replacement_intermediate_sizes($args = array()) {
		return $this->call_media_replacement_service('expand_media_library_replacement_intermediate_sizes', array($args));
	}

	public function ensure_media_replacement_tables() {
		return $this->call_media_replacement_service('ensure_media_replacement_tables', array());
	}

	public function get_media_library_replacement_session_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_session_status', array());
	}

	public function restart_media_library_replacement_workflow() {
		return $this->call_media_replacement_service('restart_media_library_replacement_workflow', array());
	}

	public function recover_media_library_replacement_do($mode = 'continue') {
		return $this->call_media_replacement_service('recover_media_library_replacement_do', array($mode));
	}

	public function manage_media_library_replacement_session($action, $token = '', $active_step = 'readiness', $owner = 'dashboard') {
		return $this->call_media_replacement_service('manage_media_library_replacement_session', array($action, $token, $active_step, $owner));
	}

	public function scan_media_library_replacement_theme_css_references($args = array()) {
		return $this->call_media_replacement_service('scan_media_library_replacement_theme_css_references', array($args));
	}

	public function get_media_library_replacement_theme_css_replacement_preview($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_theme_css_replacement_preview', array($args));
	}

	public function apply_media_library_replacement_theme_css_replacements($args = array()) {
		return $this->call_media_replacement_service('apply_media_library_replacement_theme_css_replacements', array($args));
	}

	public function verify_media_library_replacement_theme_css_replacements($args = array()) {
		return $this->call_media_replacement_service('verify_media_library_replacement_theme_css_replacements', array($args));
	}

	public function get_media_library_replacement_workflow_status($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_workflow_status', array($args));
	}

	public function get_media_library_replacement_mapping_preview($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_mapping_preview', array($args));
	}

	public function get_media_library_replacement_pre_do_guard($args = array()) {
		return $this->call_media_replacement_service('get_media_library_replacement_pre_do_guard', array($args));
	}

	public function get_media_library_replacement_prepare_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_prepare_status', array());
	}

	public function run_media_library_replacement_prepare_chunk($args = array()) {
		return $this->call_media_replacement_service('run_media_library_replacement_prepare_chunk', array($args));
	}

	public function get_media_library_replacement_do_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_do_status', array());
	}

	public function run_media_library_replacement_do_chunk($args = array()) {
		return $this->call_media_replacement_service('run_media_library_replacement_do_chunk', array($args));
	}

	public function get_media_library_replacement_verify_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_verify_status', array());
	}

	public function run_media_library_replacement_verify_chunk($args = array()) {
		return $this->call_media_replacement_service('run_media_library_replacement_verify_chunk', array($args));
	}

	public function get_media_library_replacement_rollback_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_rollback_status', array());
	}

	public function run_media_library_replacement_rollback_chunk($args = array()) {
		return $this->call_media_replacement_service('run_media_library_replacement_rollback_chunk', array($args));
	}

	public function get_media_library_replacement_delete_status() {
		return $this->call_media_replacement_service('get_media_library_replacement_delete_status', array());
	}

	public function confirm_media_library_replacement_delete($args = array()) {
		return $this->call_media_replacement_service('confirm_media_library_replacement_delete', array($args));
	}

	public function run_media_library_replacement_delete_chunk($args = array()) {
		return $this->call_media_replacement_service('run_media_library_replacement_delete_chunk', array($args));
	}
}
