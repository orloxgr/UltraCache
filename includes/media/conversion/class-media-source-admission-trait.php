<?php
/**
 * UltraCache media source admission and decoder resource limits.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Source_Admission_Trait
{
	/**
	 * Per-request source geometry inspection memo.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private $media_source_decode_inspection_memo = array();

	/**
	 * Inspect source geometry without decoding the image pixels.
	 *
	 * @param string $source_file Source image path.
	 * @return array<string,mixed>
	 */
	private function inspect_media_source_for_decode($source_file) {
		return $this->apply_media_source_geometry_limits($this->inspect_media_source_header($source_file), $source_file);
	}

	/** Read header facts from the filesystem that owns the source. */
	private function inspect_media_source_header($source_file) {
		$source_file = (string) $source_file;
		$filesystem = $this->optimized_storage_filesystem();
		$native = $filesystem && get_class($filesystem) === 'WP_Filesystem_Direct';
		if ($native) {
			clearstatcache(true, $source_file);
			$stat = @stat($source_file);
		} else {
			$stat = $this->get_optimized_source_fingerprint($source_file, true);
		}
		$key = ($filesystem ? spl_object_id($filesystem) : 0) . '|' . str_replace('\\', '/', $source_file)
			. '|' . (int) ($stat['mtime'] ?? 0) . '|' . (int) ($stat['size'] ?? -1);
		if (isset($this->media_source_decode_inspection_memo[$key])) {
			return $this->media_source_decode_inspection_memo[$key];
		}

		$result = array(
			'valid'      => false,
			'code'       => 'source_dimensions_invalid',
			'width'      => 0,
			'height'     => 0,
			'pixels'     => 0,
			'bits'       => 0,
			'channels'   => 0,
			'mime'       => '',
			'sourceFile' => $source_file,
		);

		$dimensions = false;
		$bytes = null;
		if (!$native) {
			try {
				if (!$filesystem) { throw new RuntimeException('The source filesystem is unavailable.'); }
				$bytes = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $source_file));
				if (!is_string($bytes)) { throw new RuntimeException('The source image bytes could not be read.'); }
				if ($bytes !== '') { $dimensions = @getimagesizefromstring($bytes); }
			} catch (Throwable $error) {
				ultracache_filesystem_failure('media source header read failed', array('path' => $source_file,
					'context' => 'media_source_header', 'error' => $error->getMessage()));
			}
		} elseif (function_exists('wp_getimagesize')) {
			$dimensions = wp_getimagesize($source_file);
		} elseif (function_exists('getimagesize')) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Decoder admission converts image-header warnings into a typed preflight failure.
			$dimensions = @getimagesize($source_file);
		}

		if (!is_array($dimensions) || !isset($dimensions[0], $dimensions[1])) {
			if ($native) {
				$dimensions = $this->inspect_avif_source_dimensions_with_imagick($source_file);
			} elseif (is_string($bytes) && $bytes !== '') {
				$dimensions = $this->with_native_media_source_file($source_file,
					fn($path) => $this->inspect_avif_source_dimensions_with_imagick($source_file, $path), $bytes);
			}
		}

		if (!is_array($dimensions) || !isset($dimensions[0], $dimensions[1])) {
			return $result;
		}

		$width  = (int) $dimensions[0];
		$height = (int) $dimensions[1];
		$result['width']    = $width;
		$result['height']   = $height;
		$result['bits']     = isset($dimensions['bits']) ? max(0, (int) $dimensions['bits']) : 0;
		$result['channels'] = isset($dimensions['channels']) ? max(0, (int) $dimensions['channels']) : 0;
		$result['mime']     = isset($dimensions['mime']) ? strtolower(trim((string) $dimensions['mime'])) : '';

		if ($width <= 0 || $height <= 0) {
			return $result;
		}


		if ($width > intdiv(PHP_INT_MAX, $height)) {
			$result['code'] = 'source_pixel_count_excessive';
			return $result;
		}

		$pixels = $width * $height;
		$result['pixels'] = $pixels;

		$result['valid'] = true;
		$result['code']  = '';
		$this->media_source_decode_inspection_memo[$key] = $result;
		return $result;
	}

	/** Give filename-based native readers the actual selected-provider bytes. */
	private function with_native_media_source_file($source_file, callable $reader, $contents = null) {
		$temp = '';
		try {
			if ($contents === null) {
				$filesystem = $this->optimized_storage_filesystem();
				if ($filesystem && get_class($filesystem) === 'WP_Filesystem_Direct') {
					return $reader($source_file);
				}
				if (!$filesystem) { throw new RuntimeException('The source filesystem is unavailable.'); }
				$contents = $filesystem->get_contents(ultracache_filesystem_provider_path($filesystem, $source_file));
			}
			if (!is_string($contents)) { throw new RuntimeException('The source image bytes could not be read.'); }
			$temp = @tempnam(sys_get_temp_dir(), 'ultracache-source-');
			if (!is_string($temp) || $temp === '') { throw new RuntimeException('The native image working copy could not be created.'); }
			if (@file_put_contents($temp, $contents) !== strlen($contents)) { throw new RuntimeException('The native image working copy could not be written completely.'); }
			unset($contents);
			return $reader($temp);
		} catch (Throwable $error) {
			ultracache_filesystem_failure('native media source read failed', array('path' => $source_file,
				'context' => 'media_native_source', 'error' => $error->getMessage()));
			return false;
		} finally {
			if (is_string($temp) && $temp !== '' && is_file($temp) && !@unlink($temp)) {
				ultracache_filesystem_failure('native media source cleanup failed', array('path' => $temp, 'context' => 'media_native_source_cleanup'));
			}
		}
	}

	/** Apply explicitly configured integration limits to current header facts. */
	private function apply_media_source_geometry_limits(array $inspection, $source_file) {
		if (empty($inspection['valid'])) {
			return $inspection;
		}
		// No built-in pixel/dimension ceiling. Native encoders own their actual
		// format limits; existing integration hooks can request explicit limits.
		$max_dimension = max(0, (int) apply_filters('ultracache_media_decode_max_dimension', 0, $source_file, $inspection));
		if ($max_dimension > 0 && ($inspection['width'] > $max_dimension || $inspection['height'] > $max_dimension)) {
			$inspection['valid'] = false;
			$inspection['code'] = 'source_dimensions_excessive';
			return $inspection;
		}
		$max_pixels = max(0, (int) apply_filters('ultracache_media_decode_max_pixels', 0, $source_file, $inspection));
		if ($max_pixels > 0 && $inspection['pixels'] > $max_pixels) {
			$inspection['valid'] = false;
			$inspection['code'] = 'source_pixel_count_excessive';
		}
		return $inspection;
	}


	/**
	 * Inspect AVIF dimensions through the already verified Imagick decoder when
	 * the PHP image-header reader does not understand AVIF containers.
	 *
	 * @param string $source_file Source AVIF path.
	 * @return array<int|string,mixed>|false
	 */
	private function inspect_avif_source_dimensions_with_imagick($source_file, $native_file = null) {
		$source_file = (string) $source_file;
		$extension = strtolower((string) pathinfo($source_file, PATHINFO_EXTENSION));
		$native_file = $native_file ?? $source_file;
		$mime = function_exists('wp_get_image_mime') ? strtolower((string) wp_get_image_mime($native_file)) : '';
		if ('avif' !== $extension || 'image/avif' !== $mime || !$this->supports_imagick_avif_decode()) {
			return false;
		}
		if (!class_exists('Imagick') || !method_exists('Imagick', 'pingImage') || !method_exists('Imagick', 'getImageWidth') || !method_exists('Imagick', 'getImageHeight')) {
			return false;
		}

		$image = null;
		try {
			$image = new Imagick();

			if (!$image->pingImage($native_file)) {
				return false;
			}
			$width = (int) $image->getImageWidth();
			$height = (int) $image->getImageHeight();
			if ($width <= 0 || $height <= 0) {
				return false;
			}

			return array(
				0      => $width,
				1      => $height,
				'bits' => 8,
				'mime' => 'image/avif',
			);
		} catch (Throwable $e) {
			ultracache_debug_log('imagick AVIF dimension inspection failed', array(
				'file'  => wp_basename($source_file),
				'error' => sanitize_text_field($e->getMessage()),
			));
			return false;
		} finally {
			if (is_object($image)) {
				if (method_exists($image, 'clear')) {
					$image->clear();
				}
				if (method_exists($image, 'destroy')) {
					$image->destroy();
				}
			}
		}
	}

	/**
	 * Apply geometry-only admission before encoder discovery or construction.
	 *
	 * @param string $source_file Source image path.
	 * @return bool
	 */
	private function ensure_media_source_geometry_admitted($source_file) {
		$inspection = $this->inspect_media_source_for_decode($source_file);
		if (!empty($inspection['valid'])) {
			return true;
		}

		$code = isset($inspection['code']) ? sanitize_key((string) $inspection['code']) : 'source_dimensions_invalid';
		$message = __('The source image dimensions are invalid.', 'ultracache');
		if ('source_dimensions_excessive' === $code) {
			$message = __('The source image dimensions exceed the configured decode limit.', 'ultracache');
		} elseif ('source_pixel_count_excessive' === $code) {
			$message = __('The source image pixel count exceeds the configured decode limit.', 'ultracache');
		}

		$this->record_media_conversion_failure('source', $code, $message, 'preflight');
		return false;
	}

	/**
	 * Return a saturating integer multiplication result.
	 *
	 * @param int $left  Left operand.
	 * @param int $right Right operand.
	 * @return int
	 */
	private function multiply_media_decode_bytes_safely($left, $right) {
		$left  = max(0, (int) $left);
		$right = max(0, (int) $right);
		if (0 === $left || 0 === $right) {
			return 0;
		}
		if ($left > intdiv(PHP_INT_MAX, $right)) {
			return PHP_INT_MAX;
		}
		return $left * $right;
	}

	/**
	 * Add byte counts without integer overflow.
	 *
	 * @param int $left  Left bytes.
	 * @param int $right Right bytes.
	 * @return int
	 */
	private function add_media_decode_bytes_safely($left, $right) {
		$left  = max(0, (int) $left);
		$right = max(0, (int) $right);
		if ($left > PHP_INT_MAX - $right) {
			return PHP_INT_MAX;
		}
		return $left + $right;
	}

	/**
	 * Keep the historical per-engine estimate for diagnostics and explicit budgets.
	 *
	 * GD uses the width * height * 4 * 1.8 bitmap estimate plus fixed
	 * allocator overhead. Imagick and the unknown WordPress image-editor path use
	 * a more conservative Q16/pixel-cache estimate.
	 *
	 * @param array<string,mixed> $inspection Source geometry.
	 * @param string              $engine     Decoder engine.
	 * @return int
	 */
	private function estimate_media_source_decode_bytes(array $inspection, $engine) {
		$pixels = isset($inspection['pixels']) ? max(0, (int) $inspection['pixels']) : 0;
		$engine = sanitize_key((string) $engine);

		if ('gd' === $engine) {
			$scaled = $this->multiply_media_decode_bytes_safely($pixels, 72);
			$bitmap = PHP_INT_MAX === $scaled ? PHP_INT_MAX : intdiv($scaled + 9, 10);
			return $this->add_media_decode_bytes_safely($bitmap, 8 * 1024 * 1024);
		}

		$bitmap = $this->multiply_media_decode_bytes_safely($pixels, 12);
		return $this->add_media_decode_bytes_safely($bitmap, 16 * 1024 * 1024);
	}

	/**
	 * Report native PHP headroom and explicitly configured integration budgets.
	 *
	 * @param string              $engine     Decoder engine.
	 * @param array<string,mixed> $inspection Source geometry.
	 * @return array<string,int|bool>
	 */
	private function get_media_decode_memory_state($engine, array $inspection) {
		$memory_limit = function_exists('ultracache_parse_size_to_bytes')
			? (int) ultracache_parse_size_to_bytes((string) ini_get('memory_limit')) : 0;
		$memory_usage = max(0, (int) memory_get_usage(true));
		$reserve = max(0, (int) apply_filters('ultracache_media_decode_memory_reserve_bytes', 0, $engine, $inspection));
		$available = $memory_limit > 0 ? max(0, $memory_limit - $memory_usage - $reserve)
			: max(0, (int) apply_filters('ultracache_media_decode_unlimited_memory_budget_bytes', 0, $engine, $inspection));
		$configured = false !== has_filter('ultracache_media_decode_engine_memory_budget_bytes')
			|| ($memory_limit <= 0 && false !== has_filter('ultracache_media_decode_unlimited_memory_budget_bytes'))
			|| ($memory_limit > 0 && $reserve > 0);
		$budget = max(0, (int) apply_filters('ultracache_media_decode_engine_memory_budget_bytes', $available, $engine, $inspection));
		return array('limit' => $memory_limit, 'usage' => $memory_usage, 'reserve' => $reserve,
			'available' => $budget, 'configured' => $configured);
	}

	/**
	 * Determine whether Imagick can be bounded before source decoding.
	 *
	 * @return bool
	 */
	private function can_apply_media_imagick_resource_limits() {
		return class_exists('Imagick')
			&& method_exists('Imagick', 'setResourceLimit')
			&& method_exists('Imagick', 'getResourceLimit')
			&& defined('Imagick::RESOURCETYPE_MEMORY');
	}

	/**
	 * Build one typed decoder admission result.
	 *
	 * @param string $source_file Source image path.
	 * @param string $engine      Decoder engine.
	 * @return array<string,mixed>
	 */
	private function get_media_source_decode_admission($source_file, $engine) {
		$engine = sanitize_key((string) $engine);
		$inspection = $this->inspect_media_source_for_decode($source_file);
		$result = array(
			'allowed'        => false,
			'code'           => isset($inspection['code']) ? (string) $inspection['code'] : 'source_dimensions_invalid',
			'engine'         => $engine,
			'inspection'     => $inspection,
			'estimatedBytes' => 0,
			'memoryBudget'   => 0,
			'memoryState'    => array(),
			'resourceBounded'=> false,
		);

		if (empty($inspection['valid'])) {
			return $result;
		}

		$estimated = $this->estimate_media_source_decode_bytes($inspection, $engine);
		$memory = $this->get_media_decode_memory_state($engine, $inspection);
		$result['estimatedBytes'] = $estimated;
		$result['memoryBudget'] = isset($memory['available']) ? max(0, (int) $memory['available']) : 0;
		$result['memoryState'] = $memory;
		$result['resourceBounded'] = ('imagick' === $engine && $this->can_apply_media_imagick_resource_limits());

		// An estimate is not permission to attempt work under native limits.
		// Only a deliberately configured integration budget constrains it.
		if (!empty($memory['configured']) && $result['memoryBudget'] === 0) {
			$result['code'] = 'source_memory_budget_exceeded';
			return $result;
		}

		if (!empty($memory['configured']) && !$result['resourceBounded'] && $estimated > $result['memoryBudget']) {
			$result['code'] = 'source_memory_budget_exceeded';
			return $result;
		}

		$result['allowed'] = true;
		$result['code'] = '';
		return $result;
	}

	/**
	 * Enforce decoder-specific admission before any pixel decode.
	 *
	 * @param string $source_file Source image path.
	 * @param string $engine      Decoder engine.
	 * @return array<string,mixed>|false
	 */
	private function ensure_media_source_decode_admitted($source_file, $engine) {
		$admission = $this->get_media_source_decode_admission($source_file, $engine);
		if (!empty($admission['allowed'])) {
			return $admission;
		}

		$code = isset($admission['code']) ? sanitize_key((string) $admission['code']) : 'source_memory_budget_exceeded';
		$message = __('The source image cannot be decoded within the available memory budget.', 'ultracache');
		if ('source_dimensions_invalid' === $code) {
			$message = __('The source image dimensions are invalid.', 'ultracache');
		} elseif ('source_dimensions_excessive' === $code) {
			$message = __('The source image dimensions exceed the configured decode limit.', 'ultracache');
		} elseif ('source_pixel_count_excessive' === $code) {
			$message = __('The source image pixel count exceeds the configured decode limit.', 'ultracache');
		}

		$this->record_media_conversion_failure($engine, $code, $message, 'preflight');
		return false;
	}

	/**
	 * Build only explicitly configured Imagick MEMORY and MAP limits.
	 *
	 * @param array<string,mixed> $admission Decoder admission result.
	 * @return array<string,int>
	 */
	private function get_media_imagick_resource_plan(array $admission, array $current = array()) {
		$plan = array();
		if (!empty($admission['memoryState']['configured'])) {
			$plan['memory'] = max(0, (int) $admission['memoryBudget']);
		}
		foreach (array('memory', 'map') as $resource) {
			$hook = 'ultracache_media_imagick_' . $resource . '_limit_bytes';
			if (false !== has_filter($hook)) {
				$plan[$resource] = max(0, (int) apply_filters($hook, $plan[$resource] ?? ($current[$resource] ?? 0), $admission));
			}
		}
		return $plan;
	}

	/**
	 * Apply explicitly configured Imagick limits; otherwise preserve native policy.
	 *
	 * @param Imagick             $image     Empty Imagick instance.
	 * @param array<string,mixed> $admission Decoder admission result.
	 * @return array<string,mixed>|false
	 */
	private function apply_media_imagick_resource_limits($image, array $admission) {
		$wanted = array();
		if (!empty($admission['memoryState']['configured']) || false !== has_filter('ultracache_media_imagick_memory_limit_bytes')) {
			$wanted['memory'] = 'Imagick::RESOURCETYPE_MEMORY';
		}
		if (false !== has_filter('ultracache_media_imagick_map_limit_bytes')) {
			$wanted['map'] = 'Imagick::RESOURCETYPE_MAP';
		}
		if (!$wanted) {
			return array('applied' => false, 'previous' => array());
		}
		$previous = $current = array();
		try {
			foreach ($wanted as $name => $constant) {
				if (!defined($constant) || !method_exists($image, 'getResourceLimit') || !method_exists($image, 'setResourceLimit')) {
				return false;
				}
				$type = constant($constant);
				$current[$name] = (int) $image->getResourceLimit($type);
				$previous[$name] = array('type' => $type, 'limit' => $current[$name]);
			}
			$plan = $this->get_media_imagick_resource_plan($admission, $current);
			foreach ($plan as $name => $limit) {
				if (!$image->setResourceLimit($previous[$name]['type'], $limit)) {
					$this->restore_media_imagick_resource_limits($image, $previous);
					return false;
				}
			}
		} catch (Throwable $e) {
			$this->restore_media_imagick_resource_limits($image, $previous);
			return false;
		}
		return array('applied' => true, 'previous' => $previous, 'plan' => $plan);
	}

	/**
	 * Restore process-level Imagick resource limits after one conversion.
	 *
	 * @param Imagick                   $image    Imagick instance.
	 * @param array<string,array<string,mixed>> $previous Previous limits.
	 * @return void
	 */
	private function restore_media_imagick_resource_limits($image, array $previous) {
		foreach ($previous as $resource) {
			if (!isset($resource['type']) || !array_key_exists('limit', $resource) || null === $resource['limit']) {
				continue;
			}
			try {
				if (!$image->setResourceLimit((int) $resource['type'], (int) $resource['limit'])) {
					throw new RuntimeException('Imagick did not restore the previous resource limit.');
				}
			} catch (Throwable $e) {
				if (class_exists('Ultra_Cache_Error_History')) {
					Ultra_Cache_Error_History::record('media_conversion', 'resource_restore_failed', $e->getMessage(),
						array('stage' => 'resource_restore', 'resourceType' => (int) $resource['type'], 'previousLimit' => (int) $resource['limit']));
				}
				if (function_exists('ultracache_debug_log')) {
					ultracache_debug_log('imagick resource limit restore failed', array('error' => $e->getMessage()));
				}
			}
		}
	}
}
