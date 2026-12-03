<?php
/**
 * Ultra Cache Media Path Url Trait for UltraCache media converter.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Path_Url_Trait
{

		private function get_avif_path_from_source($source_file) {
			$relative_path = $this->get_uploads_relative_path_from_source($source_file);
			$optimized_relative_path = function_exists('ultracache_build_optimized_media_relative_path')
				? ultracache_build_optimized_media_relative_path($relative_path, 'avif')
				: false;

			if (!$optimized_relative_path) {
				return false;
			}

			return trailingslashit(ULTRACACHE_AVIF_DIR) . $optimized_relative_path;
		}

		private function get_webp_path_from_source($source_file) {
			$relative_path = $this->get_uploads_relative_path_from_source($source_file);
			if (!$relative_path || !$this->is_webp_fallback_source_file($source_file)) {
				return false;
			}

			$optimized_relative_path = function_exists('ultracache_build_optimized_media_relative_path')
				? ultracache_build_optimized_media_relative_path($relative_path, 'webp')
				: false;

			if (!$optimized_relative_path) {
				return false;
			}

			return trailingslashit(ULTRACACHE_WEBP_DIR) . $optimized_relative_path;
		}

		private function optimized_storage_filesystem() {
			$filesystem = function_exists('ultracache_get_wp_filesystem') ? ultracache_get_wp_filesystem() : false;
			if ($filesystem !== $this->optimized_storage_owner) {
				$this->optimized_variant_exists_memo = array();
				$this->optimized_variant_freshness_memo = array();
				$this->optimized_source_fingerprint_memo = array();
				$this->media_source_decode_inspection_memo = array();
				$this->media_source_animation_inspection_memo = array();
				$this->media_source_color_profile_inspection_memo = array();
				$this->media_source_orientation_inspection_memo = array();
				$this->optimized_storage_owner = $filesystem;
			}
			return $filesystem;
		}

		private function optimized_storage_path_exists($path, $refresh = false) {
			$path = is_string($path) ? wp_normalize_path($path) : '';
			if ('' === $path) {
				return false;
			}

			$filesystem = $this->optimized_storage_filesystem();
			$key = 'exists|' . $path;
			if (!$refresh && isset($this->optimized_variant_exists_memo[$key])) {
				return (bool) $this->optimized_variant_exists_memo[$key];
			}

			try {
				if (!$filesystem) {
					return ultracache_filesystem_failure('media path lookup failed', array('path' => $path, 'context' => 'media-path-exists', 'reason' => 'wp-filesystem-unavailable'));
				}
				$provider_path = ultracache_filesystem_provider_path($filesystem, $path);
				$exists = $filesystem->exists($provider_path) && $filesystem->is_file($provider_path);
			} catch (Throwable $error) {
				unset($this->optimized_variant_exists_memo[$key]);
				return ultracache_filesystem_failure('media path lookup failed', array('path' => $path, 'context' => 'media-path-exists', 'native_error' => $error->getMessage()));
			}

			// A miss must not conceal output produced later in this same request.
			if ($exists) { $this->optimized_variant_exists_memo[$key] = true; }
			else { unset($this->optimized_variant_exists_memo[$key]); }
			return (bool) $exists;
		}

		private function optimized_storage_readable_source_exists($path) {
			$path = is_string($path) ? wp_normalize_path($path) : '';
			if ('' === $path) {
				return false;
			}

			try {
				$filesystem = $this->optimized_storage_filesystem();
				if (!$filesystem) {
					return ultracache_filesystem_failure('media path lookup failed', array('path' => $path, 'context' => 'media-source-readable', 'reason' => 'wp-filesystem-unavailable'));
				}
				$provider_path = ultracache_filesystem_provider_path($filesystem, $path);
				return $filesystem->exists($provider_path) && $filesystem->is_file($provider_path) && $filesystem->is_readable($provider_path);
			} catch (Throwable $error) {
				return ultracache_filesystem_failure('media path lookup failed', array('path' => $path, 'context' => 'media-source-readable', 'native_error' => $error->getMessage()));
			}
		}

		private function optimized_storage_ensure_directory($dir) {
			$dir = is_string($dir) ? wp_normalize_path($dir) : '';
			if ('' === $dir) {
				return false;
			}

			// This media path is resolved by the converter/replacement operation.
			// Its public uploads destination is not a generated-cache-only root.
			$ready = ultracache_filesystem_mkdir($dir, defined('FS_CHMOD_DIR') ? FS_CHMOD_DIR : 0755, true, 'media-storage-directory');

			if ($ready) {
				$this->optimized_storage_harden_upload_permissions($dir, 'directory');
			}

			return (bool) $ready;
		}

		private function optimized_storage_get_uploads_basedir() {
			$uploads = function_exists('ultracache_uploads_base_info') ? ultracache_uploads_base_info() : wp_upload_dir(null, false);
			if (empty($uploads['basedir'])) {
				return '';
			}

			return untrailingslashit(wp_normalize_path((string) $uploads['basedir']));
		}

		private function optimized_storage_path_is_inside_uploads($path) {
			$path = is_string($path) ? wp_normalize_path($path) : '';
			$base = $this->optimized_storage_get_uploads_basedir();
			if ('' === $path || '' === $base) {
				return false;
			}

			$path = untrailingslashit($path);
			return $path === $base || 0 === strpos($path . '/', trailingslashit($base));
		}

		private function optimized_storage_chmod_path($path, $mode) {
			$path = is_string($path) ? wp_normalize_path($path) : '';
			$mode = absint($mode);
			if ('' === $path || $mode <= 0) {
				return false;
			}

			$context = array('path' => $path, 'mode' => $mode, 'context' => 'media-permissions');
			try {
				$filesystem = $this->optimized_storage_filesystem();
				if (!$filesystem) {
					$context['reason'] = 'wp-filesystem-unavailable';
					return ultracache_filesystem_failure('media permissions failed', $context);
				}
				if (!$filesystem->chmod(ultracache_filesystem_provider_path($filesystem, $path), $mode)) {
					$context['reason'] = 'provider-returned-false';
					return ultracache_filesystem_failure('media permissions failed', $context);
				}
				return true;
			} catch (Throwable $error) {
				$context['native_error'] = $error->getMessage();
				return ultracache_filesystem_failure('media permissions failed', $context);
			}
		}

		private function optimized_storage_harden_upload_permissions($path, $type = 'file') {
			$path = is_string($path) ? wp_normalize_path($path) : '';
			$type = ('directory' === $type) ? 'directory' : 'file';
			if ('' === $path || !$this->optimized_storage_path_is_inside_uploads($path)) {
				return false;
			}

			$base = $this->optimized_storage_get_uploads_basedir();
			$dir = ('directory' === $type) ? untrailingslashit($path) : dirname($path);
			$dir_mode = defined('FS_CHMOD_DIR') ? FS_CHMOD_DIR : 0755;
			$file_mode = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;

			$ok = true;
			try {
				$filesystem = $this->optimized_storage_filesystem();
				if (!$filesystem) {
					return ultracache_filesystem_failure('media permissions failed', array('path' => $path, 'context' => 'media-upload-permissions', 'reason' => 'wp-filesystem-unavailable'));
				}
				if ('' !== $base && $this->optimized_storage_path_is_inside_uploads($dir)) {
					$current = $base;
					$ok = $this->optimized_storage_chmod_path($current, $dir_mode) && $ok;
					$relative_dir = ltrim(substr(untrailingslashit($dir), strlen($base)), '/');
					foreach (array_filter(explode('/', $relative_dir), 'strlen') as $segment) {
						$current = trailingslashit($current) . $segment;
						if ($filesystem->is_dir(ultracache_filesystem_provider_path($filesystem, $current))) {
							$ok = $this->optimized_storage_chmod_path($current, $dir_mode) && $ok;
						}
					}
				}

				if ('file' === $type && $filesystem->is_file(ultracache_filesystem_provider_path($filesystem, $path))) {
					$ok = $this->optimized_storage_chmod_path($path, $file_mode) && $ok;
				}

				return $ok;
			} catch (Throwable $error) {
				return ultracache_filesystem_failure('media permissions failed', array('path' => $path, 'context' => 'media-upload-permissions', 'native_error' => $error->getMessage()));
			}
		}

		private function optimized_storage_forget_path($path) {
			$path = is_string($path) ? wp_normalize_path($path) : '';
			if ('' !== $path) {
				unset($this->optimized_variant_exists_memo['exists|' . $path]);
				$this->optimized_variant_freshness_memo = array();
				$this->optimized_source_fingerprint_memo = array();
				$this->media_source_decode_inspection_memo = array();
				$this->media_source_animation_inspection_memo = array();
				$this->media_source_color_profile_inspection_memo = array();
				$this->media_source_orientation_inspection_memo = array();
				// Encoders and replacement call this after actual storage work.
				// Public URL answers depend on those files too, including cached
				// misses and a WebP answer chosen before AVIF became available.
				$this->optimized_public_url_lookup_memo = array();
				$this->local_public_image_source_memo = array();
				$this->terminal_public_media_lookup_memo = array();
			}
		}

		private function normalize_uploads_relative_image_path($relative_path) {
			return function_exists('ultracache_normalize_media_source_relative_path')
				? ultracache_normalize_media_source_relative_path($relative_path)
				: false;
		}

		private function get_uploads_source_path_from_relative_path($relative_path) {
			$relative_path = $this->normalize_uploads_relative_image_path($relative_path);
			$uploads = ultracache_uploads_base_info();
			if (!$relative_path || empty($uploads['basedir'])) {
				return false;
			}

			$filesystem = $this->optimized_storage_filesystem();
			if ($filesystem && get_class($filesystem) !== 'WP_Filesystem_Direct') {
				return trailingslashit(wp_normalize_path($uploads['basedir'])) . $relative_path;
			}
			$uploads_root = realpath((string) $uploads['basedir']);
			$source_real = realpath(trailingslashit((string) $uploads['basedir']) . $relative_path);
			if (!is_string($uploads_root) || '' === $uploads_root || !is_string($source_real) || '' === $source_real) {
				return false;
			}

			return $this->path_is_within_root($source_real, $uploads_root) ? wp_normalize_path($source_real) : false;
		}

		private function get_optimized_source_fingerprint($source_file, $refresh = false) {
			$source_file = is_string($source_file) ? wp_normalize_path($source_file) : '';
			if ('' === $source_file) {
				return array('exists' => false, 'mtime' => 0, 'size' => 0);
			}

			$this->optimized_storage_filesystem();
			$key = 'source|' . md5($source_file);
			if (!$refresh && isset($this->optimized_source_fingerprint_memo[$key])) {
				return (array) $this->optimized_source_fingerprint_memo[$key];
			}

			if (!$this->optimized_storage_readable_source_exists($source_file)) {
				$fingerprint = array('exists' => false, 'mtime' => 0, 'size' => 0);
				unset($this->optimized_source_fingerprint_memo[$key]);
				return $fingerprint;
			}

			if ($refresh) {
				clearstatcache(true, $source_file);
			}

			$mtime = function_exists('ultracache_safe_filemtime')
				? ultracache_safe_filemtime($source_file, 'media_variant_source_fingerprint_mtime')
				: false;
			$size = function_exists('ultracache_safe_filesize')
				? ultracache_safe_filesize($source_file, 'media_variant_source_fingerprint_size')
				: false;
			$fingerprint = array(
				'exists' => true,
				'mtime' => false === $mtime ? 0 : max(0, (int) $mtime),
				'size' => false === $size ? 0 : max(0, (int) $size),
			);
			$this->optimized_source_fingerprint_memo[$key] = $fingerprint;
			return $fingerprint;
		}

		private function get_optimized_variant_freshness_state($source_file, $optimized_path, $refresh = false) {
			$source_file = is_string($source_file) ? wp_normalize_path($source_file) : '';
			$optimized_path = is_string($optimized_path) ? wp_normalize_path($optimized_path) : '';
			if ('' === $source_file || '' === $optimized_path) {
				return 'invalid';
			}

			$this->optimized_storage_filesystem();
			$key = 'freshness|' . md5($source_file . '|' . $optimized_path);
			if (!$refresh && isset($this->optimized_variant_freshness_memo[$key])) {
				return (string) $this->optimized_variant_freshness_memo[$key];
			}

			$source_fingerprint = $this->get_optimized_source_fingerprint($source_file, $refresh);
			if (empty($source_fingerprint['exists'])) {
				unset($this->optimized_variant_freshness_memo[$key]);
				return 'source_missing';
			}

			if (!$this->optimized_storage_path_exists($optimized_path, $refresh)) {
				unset($this->optimized_variant_freshness_memo[$key]);
				return 'missing';
			}

			if ($refresh) {
				clearstatcache(true, $optimized_path);
			}

			$source_mtime = (int) ($source_fingerprint['mtime'] ?? 0);
			$variant_size = function_exists('ultracache_safe_filesize') ? ultracache_safe_filesize($optimized_path, 'media_variant_serving_output_size') : false;
			if (false === $variant_size || (int) $variant_size < 1) {
				unset($this->optimized_variant_freshness_memo[$key]);
				return 'invalid';
			}
			$variant_mtime = function_exists('ultracache_safe_filemtime')
				? ultracache_safe_filemtime($optimized_path, 'media_variant_serving_output_freshness')
				: false;

			if ($source_mtime <= 0 || false === $variant_mtime || (int) $variant_mtime <= 0) {
				unset($this->optimized_variant_freshness_memo[$key]);
				return 'indeterminate';
			}

			$state = ((int) $variant_mtime >= $source_mtime) ? 'fresh' : 'stale';
			$this->optimized_variant_freshness_memo[$key] = $state;
			return $state;
		}

		private function get_optimized_media_variant_lookup($relative_path, $format) {
			$format = strtolower((string) $format);
			$relative_path = $this->normalize_uploads_relative_image_path($relative_path);
			if (!$relative_path || !in_array($format, array('avif', 'webp'), true)) {
				return array('status' => 'invalid', 'url' => false);
			}

			$optimized_relative_path = function_exists('ultracache_build_optimized_media_relative_path')
				? ultracache_build_optimized_media_relative_path($relative_path, $format)
				: false;
			$base_dir = ('avif' === $format)
				? (defined('ULTRACACHE_AVIF_DIR') ? ULTRACACHE_AVIF_DIR : '')
				: (defined('ULTRACACHE_WEBP_DIR') ? ULTRACACHE_WEBP_DIR : '');
			$source_file = $this->get_uploads_source_path_from_relative_path($relative_path);

			if (!is_string($optimized_relative_path) || '' === $optimized_relative_path || '' === (string) $base_dir || !$source_file) {
				return array('status' => $source_file ? 'invalid' : 'source_missing', 'url' => false);
			}

			$optimized_path = trailingslashit((string) $base_dir) . $optimized_relative_path;
			$status = $this->get_optimized_variant_freshness_state($source_file, $optimized_path);
			$source_fingerprint = $this->get_optimized_source_fingerprint($source_file);
			$lookup = array(
				'status' => $status,
				'url' => false,
				'sourcePath' => $source_file,
				'optimizedPath' => $optimized_path,
				'sourceMtime' => (int) ($source_fingerprint['mtime'] ?? 0),
				'sourceSize' => (int) ($source_fingerprint['size'] ?? 0),
			);
			if ('fresh' !== $status) {
				return $lookup;
			}

			$lookup['url'] = $this->get_root_relative_optimized_media_url($format, $optimized_relative_path);
			return $lookup;
		}

		private function get_existing_optimized_url_from_uploads_relative_path($relative_path, $format) {
			$lookup = $this->get_optimized_media_variant_lookup($relative_path, $format);
			return !empty($lookup['url']) ? (string) $lookup['url'] : false;
		}

		private function get_local_asset_optimized_media_variant_lookup(array $source, $format) {
			$format = strtolower((string) $format);
			$relative_path = function_exists('ultracache_build_local_asset_optimized_media_relative_path')
				? ultracache_build_local_asset_optimized_media_relative_path($source, $format)
				: false;
			$base_dir = function_exists('ultracache_local_asset_optimized_images_storage_dir')
				? ultracache_local_asset_optimized_images_storage_dir($format)
				: '';
			$source_file = isset($source['local_path']) ? wp_normalize_path((string) $source['local_path']) : '';

			if (!is_string($relative_path) || '' === $relative_path || '' === (string) $base_dir || '' === $source_file) {
				return array('status' => '' === $source_file ? 'source_missing' : 'invalid', 'url' => false);
			}

			$optimized_path = trailingslashit((string) $base_dir) . $relative_path;
			$status = $this->get_optimized_variant_freshness_state($source_file, $optimized_path);
			$source_fingerprint = $this->get_optimized_source_fingerprint($source_file);
			$lookup = array(
				'status' => $status,
				'url' => false,
				'sourcePath' => $source_file,
				'optimizedPath' => $optimized_path,
				'optimizedRelativePath' => $relative_path,
				'sourceScope' => (string) ($source['source_scope'] ?? ''),
				'sourceOwner' => (string) ($source['source_owner'] ?? ''),
				'sourceIdentity' => (string) ($source['source_identity'] ?? ''),
				'sourceMtime' => (int) ($source_fingerprint['mtime'] ?? 0),
				'sourceSize' => (int) ($source_fingerprint['size'] ?? 0),
			);
			if ('fresh' !== $status) {
				return $lookup;
			}

			$base_path = function_exists('ultracache_local_asset_optimized_images_storage_url_path')
				? ultracache_local_asset_optimized_images_storage_url_path($format)
				: '';
			if ('' === $base_path) {
				$lookup['status'] = 'invalid';
				return $lookup;
			}

			$lookup['url'] = trailingslashit($base_path) . implode('/', array_map('rawurlencode', explode('/', $relative_path)));
			return $lookup;
		}

		private function get_optimized_media_variant_lookup_from_source_descriptor(array $source, $format) {
			if (function_exists('ultracache_get_optimized_media_variant_lookup_for_source')) {
				return ultracache_get_optimized_media_variant_lookup_for_source($source, $format);
			}

			$scope = (string) ($source['source_scope'] ?? '');
			if ('uploads' === $scope) {
				$relative_path = (string) ($source['source_relative_path'] ?? '');
				return '' !== $relative_path
					? $this->get_optimized_media_variant_lookup($relative_path, $format)
					: array('status' => 'invalid', 'url' => false);
			}

			return $this->get_local_asset_optimized_media_variant_lookup($source, $format);
		}

		private function get_public_url_lookup_cache_key($format, $public_url) {
			$format = strtolower((string) $format);
			$normalized = $this->normalize_public_url($public_url);
			if ('' === $normalized) {
				$normalized = trim((string) $public_url);
			}

			$context = method_exists($this, 'get_media_generation_context') ? $this->get_media_generation_context() : 'frontend';
			return $format . '|' . $context . '|lookup|' . md5($normalized);
		}

		private function memoize_public_url_lookup($key, $value) {
			if (is_string($key) && '' !== $key) {
				$this->optimized_public_url_lookup_memo[$key] = $value ? (string) $value : false;
			}

			return $value ? (string) $value : false;
		}

		private function get_avif_url_from_source($source_file) {
			$relative_path = $this->get_uploads_relative_path_from_source($source_file);
			return $relative_path ? $this->get_existing_optimized_url_from_uploads_relative_path($relative_path, 'avif') : false;
		}

		private function get_webp_url_from_source($source_file) {
			$relative_path = $this->get_uploads_relative_path_from_source($source_file);
			return $relative_path ? $this->get_existing_optimized_url_from_uploads_relative_path($relative_path, 'webp') : false;
		}

		private function get_root_relative_optimized_media_url($format, $relative_path) {
			$format = strtolower((string) $format);
			$relative_path = ltrim(str_replace('\\', '/', (string) $relative_path), '/');
			if ('' === $relative_path || !in_array($format, array('avif', 'webp'), true)) {
				return false;
			}

			foreach (explode('/', $relative_path) as $segment) {
				if ('' === $segment || '.' === $segment || '..' === $segment) {
					return false;
				}
			}

			$base_url = ('avif' === $format && defined('ULTRACACHE_AVIF_URL')) ? ULTRACACHE_AVIF_URL : (defined('ULTRACACHE_WEBP_URL') ? ULTRACACHE_WEBP_URL : '');
			$base_path = (string) wp_parse_url((string) $base_url, PHP_URL_PATH);
			if ('' === $base_path) {
				$base_path = ultracache_optimized_images_storage_url_path($format);
			}

			$base_path = '/' . ltrim(str_replace('\\', '/', (string) $base_path), '/');
			return trailingslashit($base_path) . $relative_path;
		}

		/**
		 * Read queue-backed terminal decisions before normal variant lookup.
		 *
		 * `known=false` means the caller must use the normal filesystem discovery path.
		 * FAILED/SKIPPED retain their actual terminal result. Completed source/unit
		 * rows use the ordinary concrete variant lookup instead of a recorded URL.
		 *
		 * @param string $public_url Public source URL.
		 * @param string $format     avif or webp.
		 * @param array|null $source Already resolved physical source, when available.
		 * @return array{known:bool,status:string,url:string|false}
		 */
		private function get_terminal_media_variant_lookup_from_public_url($public_url, $format, ?array $source = null) {
			$format = strtolower(trim((string) $format));
			$normalized = $this->normalize_public_url($public_url);
			$source_key = null === $source ? '' : '|resolved|' . wp_json_encode(array(
				$source['source_scope'] ?? '', $source['source_owner'] ?? '',
				$source['source_relative_path'] ?? '', $source['source_identity'] ?? '',
			));
			$memo_key = $format . '|terminal|' . md5(('' !== $normalized ? $normalized : (string) $public_url) . $source_key);
			if (isset($this->terminal_public_media_lookup_memo[$memo_key])) {
				return (array) $this->terminal_public_media_lookup_memo[$memo_key];
			}

			$unknown = array('known' => false, 'status' => '', 'url' => false);
			if (!in_array($format, array('avif', 'webp'), true)
				|| (null === $source && !function_exists('ultracache_local_public_source_identity_descriptor'))
				|| self::MEDIA_QUEUE_DB_VERSION !== (string) get_option(self::MEDIA_QUEUE_DB_VERSION_OPTION, '')
				|| self::MEDIA_QUEUE_UNITS_DB_VERSION !== (string) get_option(self::MEDIA_QUEUE_UNITS_DB_VERSION_OPTION, '')) {
				$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
				return $unknown;
			}

			// Concrete variant lookup already resolved this image. Consult that
			// same source's queue state instead of deriving another identity from
			// its URL. URL-only inventory callers retain their existing lookup.
			$source = $source ?? ultracache_local_public_source_identity_descriptor(
				$public_url, array('jpg', 'jpeg', 'png', 'webp', 'avif'));
			if (empty($source)) {
				$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
				return $unknown;
			}

			$scope = (string) ($source['source_scope'] ?? '');
			if ('uploads' === $scope) {
				$relative_path = function_exists('ultracache_normalize_media_source_relative_path')
					? ultracache_normalize_media_source_relative_path((string) ($source['source_relative_path'] ?? ''), $format)
					: false;
				if (!$relative_path) {
					$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
					return $unknown;
				}

				$row = method_exists($this, 'get_latest_media_queue_unit_state_by_source_path')
					? $this->get_latest_media_queue_unit_state_by_source_path($relative_path, $format)
					: array();
				if (!is_array($row)) {
					$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
					return $unknown;
				}

				$status = strtolower((string) ($row['status'] ?? ''));
				if (!in_array($status, array('done', 'failed', 'skipped'), true)) {
					$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
					return $unknown;
				}
				if ('done' === $status) {
					$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
					return $unknown;
				}
				$result = array('known' => true, 'status' => $status, 'url' => false);
				$this->terminal_public_media_lookup_memo[$memo_key] = $result;
				return $result;
			}

			$source_identity = strtolower(trim((string) ($source['source_identity'] ?? '')));
			if (!preg_match('/^[a-f0-9]{64}$/', $source_identity)) {
				$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
				return $unknown;
			}
			$status = method_exists($this, 'get_existing_on_demand_media_queue_status')
				? $this->get_existing_on_demand_media_queue_status('local_asset', $source_identity, 'best', $format, 0, $public_url)
				: '';
			if (!in_array($status, array('done', 'failed', 'skipped'), true)) {
				$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
				return $unknown;
			}
			if ('done' === $status) {
				// A completed queue row cannot establish that its derived file is
				// still present. Use the normal concrete variant lookup below.
				$this->terminal_public_media_lookup_memo[$memo_key] = $unknown;
				return $unknown;
			}
			$url = false;
			$result = array('known' => true, 'status' => $status, 'url' => $url ?: false);
			$this->terminal_public_media_lookup_memo[$memo_key] = $result;
			return $result;
		}

		private function get_local_image_source_descriptor_from_public_url($public_url) {
			$normalized = $this->normalize_public_url($public_url);
			$key = md5('' !== $normalized ? $normalized : (string) $public_url);
			if (isset($this->local_public_image_source_memo[$key])) {
				return $this->local_public_image_source_memo[$key];
			}

			$descriptor = function_exists('ultracache_local_public_source_descriptor')
				? ultracache_local_public_source_descriptor(
					$public_url,
					array('jpg', 'jpeg', 'png', 'webp', 'avif')
				)
				: array();
			if (is_array($descriptor) && $descriptor) {
				$this->local_public_image_source_memo[$key] = $descriptor;
				return $descriptor;
			}
			// Another component can create this source before the next lookup.
			unset($this->local_public_image_source_memo[$key]);
			return array();
		}

		private function maybe_queue_missing_optimized_media_for_source($public_url, array $source, $format, $reason, array $fingerprint = array()) {
			$reason = strtolower(trim((string) $reason));
			if (!in_array($reason, array('missing', 'stale'), true)) {
				return false;
			}

			// Honor an explicit site-selected attempt limit across all source kinds;
			// otherwise discovery processes the whole document.
			if (!method_exists($this, 'consume_on_demand_queue_discovery_attempt') || !$this->consume_on_demand_queue_discovery_attempt()) {
				return false;
			}

			if (function_exists('fastcgi_finish_request') && 'cli' !== PHP_SAPI
                && !$this->media_rewrite_cache_storage_context && 'frontend' === $this->media_generation_context) {
                $page = $this->get_current_on_demand_affected_page_url();
                $key = ($source['source_identity'] ?? $public_url) . '|' . $format . '|' . $page;
                $this->background_generation_pending_sources[$key] = array('url' => $public_url, 'source' => $source,
                    'format' => $format, 'reason' => $reason, 'fingerprint' => $fingerprint, 'page' => $page);
                $this->queue_background_generation_dispatch('on_demand_source_discovery');
                return false;
            }

			// On-demand work belongs to this physical image, independently of
			// attachment ownership and unreferenced sibling sizes. The existing
			// local-source worker uses the normal uploads destination too.
			return method_exists($this, 'maybe_queue_missing_local_asset_media')
				? $this->maybe_queue_missing_local_asset_media($public_url, $source, $format, $reason, $fingerprint)
				: false;
		}

		private function get_avif_url_from_public_url($public_url) {
            if (is_callable($this->collected_image_lookup)) { return call_user_func($this->collected_image_lookup, $public_url, 'avif'); }
			$key = $this->get_public_url_lookup_cache_key('avif', $public_url);
			if (isset($this->optimized_public_url_lookup_memo[$key])) {
				return $this->optimized_public_url_lookup_memo[$key];
			}

			$source = $this->get_local_image_source_descriptor_from_public_url($public_url);
			if (empty($source)) {
				return false;
			}

			$collected_url = $this->get_existing_collected_image_url_from_public_url($public_url, 'avif');
			if ($collected_url) { return $this->memoize_public_url_lookup($key, $collected_url); }
			$lookup = $this->get_optimized_media_variant_lookup_from_source_descriptor($source, 'avif');
			if (!empty($lookup['url'])) {
				return $this->memoize_public_url_lookup($key, (string) $lookup['url']);
			}

			// Queue history describes an attempt, not the current physical output.
			// Reuse an available derivative before consulting failed/skipped work.
			$terminal = $this->get_terminal_media_variant_lookup_from_public_url($public_url, 'avif', $source);
			if (!empty($terminal['known'])) {
				return $this->memoize_public_url_lookup($key, !empty($terminal['url']) ? (string) $terminal['url'] : false);
			}

			if (in_array((string) ($lookup['status'] ?? ''), array('missing', 'stale'), true)) {
				$this->maybe_queue_missing_optimized_media_for_source(
					$public_url,
					$source,
					'avif',
					(string) $lookup['status'],
					array(
						'mtime' => (int) ($lookup['sourceMtime'] ?? 0),
						'size' => (int) ($lookup['sourceSize'] ?? 0),
					)
				);
			}
			return $this->memoize_public_url_lookup($key, false);
		}

		private function get_webp_url_from_public_url($public_url) {
            if (is_callable($this->collected_image_lookup)) { return call_user_func($this->collected_image_lookup, $public_url, 'webp'); }
			$key = $this->get_public_url_lookup_cache_key('webp', $public_url);
			if (isset($this->optimized_public_url_lookup_memo[$key])) {
				return $this->optimized_public_url_lookup_memo[$key];
			}

			$source = $this->get_local_image_source_descriptor_from_public_url($public_url);
			if (empty($source)) {
				return false;
			}

			$collected_url = $this->get_existing_collected_image_url_from_public_url($public_url, 'webp');
			if ($collected_url) { return $this->memoize_public_url_lookup($key, $collected_url); }
			$lookup = $this->get_optimized_media_variant_lookup_from_source_descriptor($source, 'webp');
			if (!empty($lookup['url'])) {
				return $this->memoize_public_url_lookup($key, (string) $lookup['url']);
			}

			// Queue history describes an attempt, not the current physical output.
			// Reuse an available derivative before consulting failed/skipped work.
			$terminal = $this->get_terminal_media_variant_lookup_from_public_url($public_url, 'webp', $source);
			if (!empty($terminal['known'])) {
				return $this->memoize_public_url_lookup($key, !empty($terminal['url']) ? (string) $terminal['url'] : false);
			}

			if (in_array((string) ($lookup['status'] ?? ''), array('missing', 'stale'), true)) {
				$this->maybe_queue_missing_optimized_media_for_source(
					$public_url,
					$source,
					'webp',
					(string) $lookup['status'],
					array(
						'mtime' => (int) ($lookup['sourceMtime'] ?? 0),
						'size' => (int) ($lookup['sourceSize'] ?? 0),
					)
				);
			}
			return $this->memoize_public_url_lookup($key, false);
		}

		private function normalize_local_path_for_compare($path) {
			return rtrim(str_replace('\\', '/', (string) $path), '/');
		}

		private function path_is_within_root($path, $root) {
			$path = $this->normalize_local_path_for_compare($path);
			$root = $this->normalize_local_path_for_compare($root);

			if ('' === $path || '' === $root) {
				return false;
			}

			return $path === $root || 0 === strpos($path, $root . '/');
		}

		private function get_uploads_relative_path_from_source($source_file) {
			$uploads = ultracache_uploads_base_info();

			if (empty($uploads['basedir'])) {
				return false;
			}

			$filesystem = $this->optimized_storage_filesystem();
			if ($filesystem && get_class($filesystem) !== 'WP_Filesystem_Direct') {
				// These are WordPress logical coordinates. A different host's
				// realpath cannot resolve or authorize the selected provider's file.
				$root = untrailingslashit(wp_normalize_path($uploads['basedir']));
				$source = wp_normalize_path($source_file);
				if (!$this->path_is_within_root($source, $root)) { return false; }
				return $this->normalize_uploads_relative_image_path(ltrim(substr($source, strlen($root)), '/'));
			}
			$uploads_root = realpath($uploads['basedir']);
			$source_real  = realpath($source_file);

			if (!is_string($uploads_root) || '' === $uploads_root || !is_string($source_real) || '' === $source_real) {
				return false;
			}

			if (!$this->path_is_within_root($source_real, $uploads_root)) {
				return false;
			}

			$relative_path = ltrim(substr($this->normalize_local_path_for_compare($source_real), strlen($this->normalize_local_path_for_compare($uploads_root))), '/');
			return '' !== $relative_path ? $relative_path : false;
		}

		private function get_uploads_relative_path_from_public_url($public_url) {
			$source = $this->get_local_image_source_descriptor_from_public_url($public_url);
			if (empty($source) || 'uploads' !== (string) ($source['source_scope'] ?? '')) {
				return false;
			}

			$relative_path = (string) ($source['source_relative_path'] ?? '');
			return '' !== $relative_path ? $relative_path : false;
		}

		private function normalize_public_url($public_url) {
			return function_exists('ultracache_normalize_public_url') ? ultracache_normalize_public_url($public_url) : trim((string) $public_url);
		}

        /**
         * A scalar attribute cannot encode a native source chain. Keep the configured
         * fallback there; PICTURE, CSS and the explicit SR adapter select the main.
         * Original is the real authored resource and does not need a derivative.
         */
        private function get_scalar_image_fallback_url($url) {
            if (!$this->is_media_optimization_enabled() || 'webp' !== $this->get_media_fallback_format()) { return false; }
            return $this->get_webp_url_from_public_url($url);
        }
}
