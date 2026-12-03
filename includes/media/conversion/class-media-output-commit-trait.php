<?php
/**
 * Generated-media working output and publication helpers for UltraCache.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Output_Commit_Trait
{
    /** Native encoder working files and their same-directory provider staging paths. */
    private $native_media_output_files = array();

    /**
     * Build a native encoder working path, keeping provider staging in the destination directory.
     *
     * @return string|false
     */
    private function create_media_output_temp_path($dest_file, $format)
    {
        $dest_file = (string) $dest_file;
        $format = strtolower(trim((string) $format));
        if ('' === $dest_file || !in_array($format, array('avif', 'webp'), true)) {
            return false;
        }

        $dest_dir = dirname($dest_file);
        $filesystem = $this->optimized_storage_filesystem();
        $native = $filesystem && get_class($filesystem) === 'WP_Filesystem_Direct';
        if ($native && (!is_dir($dest_dir) || is_link($dest_dir))) {
            return false;
        }

        $token = function_exists('wp_generate_password')
            ? wp_generate_password(12, false, false)
            : str_replace('.', '', uniqid('', true));
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $token);
        if (!is_string($token) || '' === $token) {
            return false;
        }

        $stem = (string) pathinfo(basename($dest_file), PATHINFO_FILENAME);
        $stem = preg_replace('/[^A-Za-z0-9._-]/', '-', $stem);
        if (!is_string($stem) || '' === $stem) {
            $stem = 'generated-media';
        }

        $provider_temp = trailingslashit($dest_dir) . '.' . $stem . '.uc-tmp-' . $token . '.' . $format;
        if ($native) { return $provider_temp; }

        // GD/Imagick/Core image editors write native filenames, not arbitrary
        // WP_Filesystem coordinates. Keep their working output private locally;
        // publication still uses the operation's selected provider below.
        $temp = @tempnam(sys_get_temp_dir(), 'ultracache-output-');
        if (!is_string($temp) || $temp === '') {
            ultracache_filesystem_failure('native media output creation failed', array('path' => $dest_file, 'context' => 'media_native_output'));
            return false;
        }
        $native_temp = $temp . '.' . $format;
        if (!@rename($temp, $native_temp)) {
            if (!@unlink($temp)) { ultracache_filesystem_failure('native media output cleanup failed', array('path' => $temp, 'context' => 'media_native_output_cleanup')); }
            ultracache_filesystem_failure('native media output creation failed', array('path' => $dest_file, 'context' => 'media_native_output'));
            return false;
        }
        $this->native_media_output_files[$native_temp] = $provider_temp;
        return $native_temp;
    }

    /**
     * Remove a temporary generated-media output and clear storage memoization.
     */
    private function cleanup_media_output_temp_file($temp_file)
    {
        $temp_file = (string) $temp_file;
        if ('' === $temp_file) {
            return;
        }

        if (isset($this->native_media_output_files[$temp_file])) {
            if (file_exists($temp_file) && !@unlink($temp_file)) {
                ultracache_filesystem_failure('native media output cleanup failed', array('path' => $temp_file, 'context' => 'media_native_output_cleanup'));
                return;
            }
            // Encoders also clean in their own finally/error paths. Remember
            // this operation-owned native pathname so repeated cleanup never
            // interprets it as a path in a different filesystem.
            return;
        }

        if ($this->optimized_storage_path_exists($temp_file, true)) {
            ultracache_safe_unlink($temp_file, 'media_converter_atomic_temp_cleanup');
        }
        $this->optimized_storage_forget_path($temp_file);
        clearstatcache(true, $temp_file);
    }

    /**
     * Compare two output paths after separator normalization.
     */
    private function media_output_paths_match($left, $right)
    {
        $normalize = static function ($path) {
            $path = str_replace('\\', '/', (string) $path);
            return function_exists('wp_normalize_path') ? wp_normalize_path($path) : $path;
        };

        return $normalize($left) === $normalize($right);
    }

    /**
     * Validate and publish a generated-media temporary file through its selected filesystem.
     * Encoders supply the source size/mtime captured before loading pixels.
     */
    private function commit_media_output_temp_file($temp_file, $dest_file, $format, $engine, $source_file = '', array $source_generation = array())
    {
        $temp_file = (string) $temp_file;
        $dest_file = (string) $dest_file;
        $format = strtolower(trim((string) $format));
        $engine = sanitize_key((string) $engine);
        $source_file = is_string($source_file) ? wp_normalize_path($source_file) : '';
        if ('' === $engine) {
            $engine = 'encoder';
        }

        if (isset($this->native_media_output_files[$temp_file])) {
            $provider_temp = $this->native_media_output_files[$temp_file];
            try {
                $bytes = @file_get_contents($temp_file);
                if (!is_string($bytes) || $bytes === '') {
                    $this->record_media_conversion_failure($engine, 'native_output_unreadable', __('The native encoder output could not be read.', 'ultracache'), 'storage');
                    return false;
                }
                $written = ultracache_safe_file_put_contents($provider_temp, $bytes, 0, 'media_converter_native_output_stage');
                $copied = false === $written ? false : ultracache_safe_file_get_contents($provider_temp, 'media_converter_native_output_verify', true);
                if ($written !== strlen($bytes) || !is_string($copied) || $copied !== $bytes) {
                    $this->record_media_conversion_failure($engine, 'output_transfer_failed', __('The generated image could not be transferred completely to the selected filesystem.', 'ultracache'), 'storage');
                    return false;
                }
                unset($bytes, $copied);
                $this->optimized_storage_forget_path($provider_temp);
                return $this->commit_media_output_temp_file($provider_temp, $dest_file, $format, $engine, $source_file, $source_generation);
            } finally {
                $this->cleanup_media_output_temp_file($provider_temp);
                $this->cleanup_media_output_temp_file($temp_file);
            }
        }

        if ('' === $temp_file || '' === $dest_file || !$this->media_output_paths_match(dirname($temp_file), dirname($dest_file))) {
            $this->record_media_conversion_failure($engine, 'invalid_atomic_output_path', __('The generated image temporary path is not in the destination directory.', 'ultracache'), 'storage');
            $this->cleanup_media_output_temp_file($temp_file);
            return false;
        }

        if (!$this->is_valid_generated_media_file($temp_file, $format, 'media_converter_atomic_temp_validate')) {
            $this->record_media_conversion_failure($engine, 'invalid_generated_file', __('The encoder produced a temporary image that failed format validation.', 'ultracache'), 'validation');
            $this->cleanup_media_output_temp_file($temp_file);
            return false;
        }

        if ('' !== $source_file) {
            $current_source = $this->get_optimized_source_fingerprint($source_file, true);
            if (empty($source_generation)) { $source_generation = $current_source; }
            if (empty($current_source['exists']) || empty($current_source['mtime']) || empty($current_source['size'])) {
                $this->record_media_conversion_failure($engine, 'freshness_timestamp_unavailable', __('The source freshness could not be verified before publishing.', 'ultracache'), 'storage');
                $this->cleanup_media_output_temp_file($temp_file);
                return false;
            }
            if ((int) $current_source['mtime'] !== (int) ($source_generation['mtime'] ?? 0) || (int) $current_source['size'] !== (int) ($source_generation['size'] ?? 0)) {
                $this->record_media_conversion_failure($engine, 'source_changed_during_encode', __('The source changed while encoding; retry with the current source.', 'ultracache'), 'preflight');
                $this->cleanup_media_output_temp_file($temp_file);
                return false;
            }
            $source_mtime = (int) $source_generation['mtime'];
            $temp_mtime = ultracache_safe_filemtime($temp_file, 'media_converter_atomic_temp_mtime');
            if (false === $temp_mtime || (int) $temp_mtime <= 0) {
                $this->record_media_conversion_failure($engine, 'freshness_timestamp_unavailable', __('The temporary image freshness could not be verified.', 'ultracache'), 'storage');
                $this->cleanup_media_output_temp_file($temp_file);
                return false;
            }
            if ((int) $temp_mtime < $source_mtime) {
                if (!ultracache_safe_touch($temp_file, $source_mtime, 'media_converter_align_temporary_freshness') || (int) ultracache_safe_filemtime($temp_file, 'media_converter_aligned_temporary_mtime') < $source_mtime) {
                    $this->record_media_conversion_failure($engine, 'freshness_timestamp_alignment_failed', __('The temporary image freshness could not be aligned.', 'ultracache'), 'storage');
                    $this->cleanup_media_output_temp_file($temp_file);
                    return false;
                }
            }
        }

        $this->optimized_storage_harden_upload_permissions($temp_file, 'file');
        $this->optimized_storage_forget_path($temp_file);
        $this->optimized_storage_forget_path($dest_file);
        clearstatcache(true, $temp_file);
        clearstatcache(true, $dest_file);

        if ('' !== $source_file) {
            $current_source = $this->get_optimized_source_fingerprint($source_file, true);
            if ((int) ($current_source['mtime'] ?? 0) !== $source_mtime || (int) ($current_source['size'] ?? 0) !== (int) $source_generation['size']) {
                $this->record_media_conversion_failure($engine, 'source_changed_during_encode', __('The source changed before publishing; retry with the current source.', 'ultracache'), 'preflight');
                $this->cleanup_media_output_temp_file($temp_file);
                return false;
            }
        }

        if (!ultracache_safe_rename($temp_file, $dest_file, 'media_converter_atomic_commit')) {
            $this->record_media_conversion_failure($engine, 'atomic_commit_failed', __('The generated image could not be atomically committed.', 'ultracache'), 'storage');
            $this->cleanup_media_output_temp_file($temp_file);
            $this->optimized_storage_forget_path($dest_file);
            return false;
        }

        $this->optimized_storage_forget_path($temp_file);
        $this->optimized_storage_forget_path($dest_file);
        clearstatcache(true, $temp_file);
        clearstatcache(true, $dest_file);

        if ($this->optimized_storage_path_exists($temp_file, true) || !$this->optimized_storage_path_exists($dest_file, true)) {
            $this->record_media_conversion_failure($engine, 'atomic_commit_incomplete', __('The generated image commit did not produce the expected final file state.', 'ultracache'), 'storage');
            $this->cleanup_media_output_temp_file($temp_file);
            return false;
        }

        if (!$this->is_valid_generated_media_file($dest_file, $format, 'media_converter_atomic_final_validate')) {
            $this->record_media_conversion_failure($engine, 'invalid_generated_file', __('The atomically committed image failed final format validation.', 'ultracache'), 'validation');
            // Do not unlink a destination that may already belong to another writer.
            $this->optimized_storage_forget_path($dest_file);
            return false;
        }


        $this->optimized_storage_harden_upload_permissions($dest_file, 'file');
        $this->optimized_storage_forget_path($dest_file);
        return true;
    }
}
