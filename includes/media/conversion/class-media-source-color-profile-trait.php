<?php
/**
 * UltraCache source color-profile inspection and Imagick color management.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Source_Color_Profile_Trait
{
    /** @var array<string,array<string,mixed>> */
    private $media_source_color_profile_inspection_memo = array();

    /**
     * Inspect supported containers for embedded color-profile metadata without decoding pixels.
     *
     * @param string $source_file Source image path.
     * @return array<string,mixed>
     */
    private function inspect_media_source_color_profile($source_file) {
        $source_file = (string) $source_file;
        $mtime = function_exists('ultracache_safe_filemtime') ? (int) ultracache_safe_filemtime($source_file, 'media_color_profile_source_mtime') : 0;
        $size = function_exists('ultracache_safe_filesize') ? (int) ultracache_safe_filesize($source_file, 'media_color_profile_source_size') : 0;
        $key = str_replace('\\', '/', $source_file) . '|' . $mtime . '|' . $size;
        if (isset($this->media_source_color_profile_inspection_memo[$key])) {
            return $this->media_source_color_profile_inspection_memo[$key];
        }

        $mime = $this->get_source_image_mime($source_file);
        $result = array(
            'hasProfile' => false,
            'determinate' => false,
            'detector' => 'unsupported',
            'mime' => $mime,
            'sourceFile' => $source_file,
        );

        if ('image/jpeg' === $mime) {
            $detected = $this->media_jpeg_has_icc_profile($source_file);
            $result['detector'] = 'jpeg-app2-icc';
        } elseif ('image/png' === $mime) {
            $detected = $this->media_png_has_icc_profile($source_file);
            $result['detector'] = 'png-iccp';
        } elseif ('image/webp' === $mime) {
            $detected = $this->media_webp_has_icc_profile($source_file);
            $result['detector'] = 'webp-iccp';
        } elseif ('image/avif' === $mime) {
            $nclx = array();
            $detected = $this->media_avif_has_icc_profile($source_file, $nclx);
            $result['nclx'] = $nclx;
            $result['detector'] = 'avif-colr';
        } else {
            $detected = null;
        }

        if (is_bool($detected)) {
            $result['hasProfile'] = $detected;
            $result['determinate'] = true;
        }

        $this->media_source_color_profile_inspection_memo[$key] = $result;
        if (empty($result['determinate']) && class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('media_inspection', 'color_profile_inconclusive',
                __('Color-profile inspection was inconclusive. Conversion can continue with the available encoders; preservation of unrecognized metadata is not confirmed.', 'ultracache'),
                array('severity' => 'warning', 'file' => $source_file, 'stage' => 'color_profile', 'detail' => wp_json_encode(array('detector' => $result['detector'], 'mime' => $mime))));
        }
        return $result;
    }

    private function should_ignore_media_color_profile_preservation() {
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
            $settings = Ultra_Cache_WP::get_settings();
            if (array_key_exists('media_ignore_color_profile_preservation', $settings)) {
                return !empty($settings['media_ignore_color_profile_preservation']);
            }
        }

        $settings = function_exists('get_option')
            ? get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array())
            : array();
        return !empty($settings['mediaIgnoreColorProfilePreservation']);
    }

    private function media_source_requires_color_managed_encoder($source_file) {
        if ($this->should_ignore_media_color_profile_preservation()) {
            return false;
        }

        $inspection = $this->inspect_media_source_color_profile($source_file);
        // Unknown metadata does not establish a profile requiring preservation.
        // An actual profile still follows the selected preservation policy.
        return !empty($inspection['hasProfile']) || ('image/avif' === ($inspection['mime'] ?? '') && !empty($inspection['nclx']));
    }

    private function get_color_profile_encoder_skip_message() {
        return __('The source image contains color-profile metadata that this encoder cannot preserve safely.', 'ultracache');
    }

    /** @return bool|null */
    private function media_jpeg_has_icc_profile($source_file) {
        if (!function_exists('ultracache_safe_stream_read_chunk') || !function_exists('ultracache_safe_filesize')) {
            return null;
        }
        $size = max(0, (int) ultracache_safe_filesize($source_file, 'media_color_profile_jpeg_size'));
        if ($size < 4) {
            return null;
        }
        $head = ultracache_safe_stream_read_chunk($source_file, 0, 2, 'media_color_profile_jpeg_header');
        if (!is_array($head) || "\xFF\xD8" !== (string) ($head['data'] ?? '')) {
            return null;
        }
        $offset = 2;
        while ($offset < $size) {
            $marker_read = ultracache_safe_stream_read_chunk($source_file, $offset, 2, 'media_color_profile_jpeg_marker');
            $marker_bytes = is_array($marker_read) ? (string) ($marker_read['data'] ?? '') : '';
            if (2 !== strlen($marker_bytes) || "\xFF" !== $marker_bytes[0]) {
                return null;
            }
            $marker = ord($marker_bytes[1]);
            $offset += 2;
            while (0xFF === $marker && $offset < $size) {
                $fill_read = ultracache_safe_stream_read_chunk($source_file, $offset, 1, 'media_color_profile_jpeg_fill');
                $fill = is_array($fill_read) ? (string) ($fill_read['data'] ?? '') : '';
                if (1 !== strlen($fill)) {
                    return null;
                }
                $marker = ord($fill);
                ++$offset;
            }
            if (0xD9 === $marker || 0xDA === $marker) {
                return false;
            }
            if (0x01 === $marker || ($marker >= 0xD0 && $marker <= 0xD8)) {
                continue;
            }
            if ($offset > $size - 2) {
                return null;
            }
            $length_read = ultracache_safe_stream_read_chunk($source_file, $offset, 2, 'media_color_profile_jpeg_length');
            $length_bytes = is_array($length_read) ? (string) ($length_read['data'] ?? '') : '';
            if (2 !== strlen($length_bytes)) {
                return null;
            }
            $length_data = unpack('nlength', $length_bytes);
            $segment_length = is_array($length_data) ? (int) ($length_data['length'] ?? 0) : 0;
            if ($segment_length < 2) {
                return null;
            }
            $payload_length = $segment_length - 2;
            $payload_offset = $offset + 2;
            if ($payload_offset > $size || $payload_length > $size - $payload_offset) {
                return null;
            }
            if (0xE2 === $marker && $payload_length >= 14) {
                $probe = ultracache_safe_stream_read_chunk($source_file, $payload_offset, min(32, $payload_length), 'media_color_profile_jpeg_app2');
                $bytes = is_array($probe) ? (string) ($probe['data'] ?? '') : '';
                if (0 === strpos($bytes, "ICC_PROFILE\x00")) {
                    return true;
                }
            }
            $offset = $payload_offset + $payload_length;
        }
        return null;
    }

    /** @return bool|null */
    private function media_png_has_icc_profile($source_file) {
        if (!function_exists('ultracache_safe_stream_read_chunk') || !function_exists('ultracache_safe_filesize')) {
            return null;
        }
        $size = max(0, (int) ultracache_safe_filesize($source_file, 'media_color_profile_png_size'));
        $signature = ultracache_safe_stream_read_chunk($source_file, 0, 8, 'media_color_profile_png_signature');
        if (!is_array($signature) || "\x89PNG\x0D\x0A\x1A\x0A" !== (string) ($signature['data'] ?? '')) {
            return null;
        }
        $offset = 8;
        while ($offset <= $size - 12) {
            $header = ultracache_safe_stream_read_chunk($source_file, $offset, 8, 'media_color_profile_png_chunk');
            $bytes = is_array($header) ? (string) ($header['data'] ?? '') : '';
            if (8 !== strlen($bytes)) {
                return null;
            }
            $length_data = unpack('Nlength', substr($bytes, 0, 4));
            $length = is_array($length_data) ? (int) ($length_data['length'] ?? -1) : -1;
            $type = substr($bytes, 4, 4);
            if ($length < 0 || $length > $size - $offset - 12) {
                return null;
            }
            if ('iCCP' === $type) {
                return true;
            }
            if ('IDAT' === $type || 'IEND' === $type) {
                return false;
            }
            $offset += 12 + $length;
        }
        return null;
    }

    /** @return bool|null */
    private function media_webp_has_icc_profile($source_file) {
        if (!function_exists('ultracache_safe_stream_read_chunk') || !function_exists('ultracache_safe_filesize')) {
            return null;
        }
        $size = max(0, (int) ultracache_safe_filesize($source_file, 'media_color_profile_webp_size'));
        $header = ultracache_safe_stream_read_chunk($source_file, 0, 12, 'media_color_profile_webp_header');
        $bytes = is_array($header) ? (string) ($header['data'] ?? '') : '';
        if (12 !== strlen($bytes) || 'RIFF' !== substr($bytes, 0, 4) || 'WEBP' !== substr($bytes, 8, 4)) {
            return null;
        }
        $declared = unpack('Vlength', substr($bytes, 4, 4));
        $declared_end = 8 + max(0, (int) ($declared['length'] ?? 0));
        if ($declared_end < 12 || $declared_end > $size) {
            return null;
        }
        $riff_end = $declared_end;
        $offset = 12;
        while ($offset <= $riff_end - 8) {
            $chunk = ultracache_safe_stream_read_chunk($source_file, $offset, 8, 'media_color_profile_webp_chunk');
            $chunk_bytes = is_array($chunk) ? (string) ($chunk['data'] ?? '') : '';
            if (8 !== strlen($chunk_bytes)) {
                return null;
            }
            $type = substr($chunk_bytes, 0, 4);
            $length_data = unpack('Vlength', substr($chunk_bytes, 4, 4));
            $length = is_array($length_data) ? (int) ($length_data['length'] ?? -1) : -1;
            $padded = $length + ($length % 2);
            if ($length < 0 || $padded > $riff_end - $offset - 8) {
                return null;
            }
            if ('ICCP' === $type) {
                return true;
            }
            $offset += 8 + $padded;
        }
        return $offset === $riff_end ? false : null;
    }

    /** @return bool|null */
    private function media_avif_has_icc_profile($source_file, &$nclx = null) {
        if (!ultracache_is_allowed_readable_path($source_file, 'media_color_profile_avif_header')) {
            return null;
        }
        // One inspection owns one source view. Reopening and authorizing the
        // pathname for every box header repeats filesystem work and can mix
        // different files if the pathname is replaced during the inspection.
        $result = $this->with_native_media_source_file($source_file, function ($native_file) use ($source_file, &$nclx) {
            $stream = ultracache_filesystem_open_stream($native_file, 'rb', $native_error);
            if (!is_resource($stream)) {
                ultracache_filesystem_failure('AVIF profile read open failed', array('path' => $source_file,
                    'context' => 'media_color_profile_avif_header', 'native_error' => $native_error));
                return null;
            }
            try {
                $stat = fstat($stream);
                $size = is_array($stat) ? (int) $stat['size'] : 0;
                if ($size < 16) { return null; }
                $reader = static function ($offset, $length, $context) use ($stream, $source_file) {
                    if (0 !== @fseek($stream, $offset)) {
                        ultracache_filesystem_failure('AVIF profile read seek failed', array('path' => $source_file,
                            'offset' => $offset, 'context' => $context));
                        return false;
                    }
                    $bytes = ultracache_safe_fread($stream, $length, $context);
                    return is_string($bytes) ? array('data' => $bytes) : false;
                };
                $header = $reader(0, 16, 'media_color_profile_avif_header');
                $bytes = is_array($header) ? (string) ($header['data'] ?? '') : '';
                if (16 !== strlen($bytes) || 'ftyp' !== substr($bytes, 4, 4)) { return null; }
                return array('icc' => $this->media_avif_box_range_has_icc_profile($reader, 0, $size, $nclx));
            } finally { fclose($stream); }
        });
        return is_array($result) ? $result['icc'] : null;
    }

    /**
     * Inspect the complete finite ISO-BMFF range for an AVIF colr property.
     * Unknown boxes are skipped by their declared size; a parent stack avoids
     * imposing a recursion-depth or total-box limit on readable metadata.
     *
     * @return bool|null
     */
    private function media_avif_box_range_has_icc_profile(callable $reader, $start, $end, &$nclx = null) {
        $start = max(0, (int) $start);
        $end = max($start, (int) $end);
        $offset = $start;
        $parents = array();
        while (true) {
            if ($offset === $end) {
                if (empty($parents)) { return false; }
                list($offset, $end) = array_pop($parents);
                continue;
            }
            if ($offset > $end - 8) {
                return null;
            }

            $header_read = $reader($offset, 8, 'media_color_profile_avif_box_header');
            $header = is_array($header_read) ? (string) ($header_read['data'] ?? '') : '';
            if (8 !== strlen($header)) {
                return null;
            }

            $size_data = unpack('Nsize', substr($header, 0, 4));
            $box_size = is_array($size_data) ? (int) ($size_data['size'] ?? 0) : 0;
            $box_type = substr($header, 4, 4);
            $header_size = 8;

            if (1 === $box_size) {
                if ($offset > $end - 16) {
                    return null;
                }
                $large_read = $reader($offset + 8, 8, 'media_color_profile_avif_large_box_size');
                $large = is_array($large_read) ? (string) ($large_read['data'] ?? '') : '';
                if (8 !== strlen($large)) {
                    return null;
                }
                $parts = unpack('Nhigh/Nlow', $large);
                $high = is_array($parts) ? max(0, (int) ($parts['high'] ?? 0)) : 0;
                $low = is_array($parts) ? max(0, (int) ($parts['low'] ?? 0)) : 0;
                if ($high > intdiv(PHP_INT_MAX - $low, 4294967296)) {
                    return null;
                }
                $box_size = ($high * 4294967296) + $low;
                $header_size = 16;
            } elseif (0 === $box_size) {
                $box_size = $end - $offset;
            }

            if ($box_size < $header_size || $box_size > $end - $offset) {
                return null;
            }

            $payload_start = $offset + $header_size;
            $box_end = $offset + $box_size;
            if ('colr' === $box_type) {
                if ($payload_start > $box_end - 4) {
                    return null;
                }
                $type_read = $reader($payload_start, 4, 'media_color_profile_avif_colr_type');
                $color_type = is_array($type_read) ? (string) ($type_read['data'] ?? '') : '';
                if ('rICC' === $color_type || 'prof' === $color_type) {
                    return true;
                }
                if ('nclx' === $color_type) {
                    if ($payload_start > $box_end - 11) { return null; }
                    $read = $reader($payload_start + 4, 7, 'media_color_profile_avif_nclx');
                    $bytes = is_array($read) ? (string) ($read['data'] ?? '') : '';
                    if (7 !== strlen($bytes)) { return null; }
                    if (!is_array($nclx)) { $nclx = array(); }
                    $nclx[] = unpack('nprimaries/ntransfer/nmatrix/Cflags', $bytes);
                }
            }

            $child_start = 0;
            if ('meta' === $box_type && $payload_start <= $box_end - 4) {
                $child_start = $payload_start + 4;
            } elseif (in_array($box_type, array('iprp', 'ipco'), true)) {
                $child_start = $payload_start;
            }
            if ($child_start > 0 && $child_start < $box_end) {
                $parents[] = array($box_end, $end);
                $offset = $child_start;
                $end = $box_end;
                continue;
            }

            $offset = $box_end;
        }
    }

    /** @return array<string,string>|false */
    private function capture_media_imagick_color_profiles($image) {
        if (!is_object($image) || !method_exists($image, 'getImageProfiles')) {
            return false;
        }
        $profiles = array();
        try {
            foreach (array('icc', 'icm') as $type) {
                $found = $image->getImageProfiles($type, true);
                if (!is_array($found)) {
                    continue;
                }
                foreach ($found as $name => $data) {
                    $data = (string) $data;
                    // The native decoder has already returned these bytes.
                    // A post-read size veto cannot protect that allocation and
                    // would misreport an available profile as unreadable.
                    if ('' === $data) {
                        continue;
                    }
                    $key = strtolower((string) $name);
                    if ('icc' !== $key && 'icm' !== $key) {
                        $key = $type;
                    }
                    $profiles[$key] = $data;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return $profiles;
    }

    private function strip_and_restore_media_imagick_color_profiles($image, array $profiles) {
        if (method_exists($image, 'stripImage')) {
            $image->stripImage();
        }
        if (empty($profiles)) {
            return true;
        }
        $has_setter = method_exists($image, 'setImageProfile');
        $has_profile = method_exists($image, 'profileImage');
        if (!$has_setter && !$has_profile) {
            return false;
        }
        foreach ($profiles as $type => $profile) {
            $restored = $has_setter
                ? $image->setImageProfile((string) $type, (string) $profile)
                : $image->profileImage((string) $type, (string) $profile);
            if (false === $restored) {
                return false;
            }
        }
        return true;
    }

    /** @return array<int,string> */
    private function get_media_color_profile_hashes(array $profiles) {
        $hashes = array();
        foreach ($profiles as $profile) {
            $profile = (string) $profile;
            if ('' !== $profile) {
                $hashes[] = hash('sha256', $profile);
            }
        }
        $hashes = array_values(array_unique($hashes));
        sort($hashes, SORT_STRING);
        return $hashes;
    }

    /** Read global PNG ICC metadata from the same actual native source callback. */
    private function read_native_png_color_profiles($path, $chunk) {
        $separator = strpos($chunk, "\0");
        if (false === $separator || $separator + 2 > strlen($chunk) || 0 !== ord($chunk[$separator + 1])) {
            throw new RuntimeException('The PNG ICC chunk has no supported compression field.');
        }
        if (function_exists('gzuncompress')) {
            $profile = @gzuncompress(substr($chunk, $separator + 2));
            if (false === $profile) { throw new RuntimeException('The PNG ICC profile could not be inflated.'); }
            return '' !== $profile ? array('icc' => $profile) : array();
        }
        // A metadata payload does not require the static PNG coder when the
        // native zlib reader is available. Use that coder only as a real fallback.
        $image = new Imagick();
        try {
            $image->pingImage('PNG:' . $path);
            $profiles = $this->capture_media_imagick_color_profiles($image);
            if (!$profiles) {
                $image->clear(); $image->readImage('PNG:' . $path);
                $profiles = $this->capture_media_imagick_color_profiles($image);
            }
            return is_array($profiles) ? $profiles : array();
        } finally { $image->clear(); }
    }

    /** Restore the container-global WebP ICC that native sequence writers omit. */
    private function write_native_webp_color_profile($file, array $profiles) {
        $profile = $profiles['icc'] ?? $profiles['icm'] ?? '';
        if ('' === $profile) { return true; }
        $input = fopen($file, 'rb'); $output = null; $temporary = '';
        if (!is_resource($input)) { throw new RuntimeException('The native WebP output could not be opened for its ICC metadata.'); }
        try {
            $size = fstat($input)['size']; $head = fread($input, 12);
            if (strlen($head) !== 12 || substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WEBP') { throw new RuntimeException('The native encoder did not write a WebP container.'); }
            $extended = null; $flags = 0; $existing = null;
            for ($offset = 12; $offset <= $size - 8;) {
                fseek($input, $offset); $head = fread($input, 8); $length = unpack('Vvalue', substr($head, 4, 4))['value']; $type = substr($head, 0, 4);
                if ($length > $size - $offset - 8) { throw new RuntimeException('The native WebP chunk extends beyond its bytes.'); }
                if ('VP8X' === $type) { $extended = fread($input, $length); if (strlen($extended) !== 10) { throw new RuntimeException('The native WebP canvas header is invalid.'); } }
                elseif ('ICCP' === $type) { $existing = fread($input, $length); }
                elseif ('ANIM' === $type) { $flags |= 2; }
                elseif ('ALPH' === $type) { $flags |= 16; }
                elseif ('VP8L' === $type && $length >= 5) { $data = fread($input, 5); if (unpack('Vbits', substr($data, 1, 4))['bits'] & 0x10000000) { $flags |= 16; } }
                $offset += 8 + $length + $length % 2;
            }
            if ($existing === $profile && null !== $extended && (ord($extended[0]) & 32)) { return true; }
            if (null === $extended) {
                $dimensions = getimagesize($file);
                $extended = chr($flags) . "\0\0\0" . substr(pack('V', $dimensions[0] - 1), 0, 3) . substr(pack('V', $dimensions[1] - 1), 0, 3);
            }
            $extended[0] = chr(ord($extended[0]) | 32);
            $temporary = tempnam(dirname($file), '.uc-icc-');
            if (false === $temporary) { throw new RuntimeException('Native WebP ICC working storage is unavailable.'); }
            $output = fopen($temporary, 'w+b');
            if (!is_resource($output)) { throw new RuntimeException('Native WebP ICC working output could not be opened.'); }
            $write = static function ($bytes) use ($output) {
                if (fwrite($output, $bytes) !== strlen($bytes)) { throw new RuntimeException('The native WebP ICC output could not be written completely.'); }
            };
            $write("RIFF\0\0\0\0WEBPVP8X" . pack('V', 10) . $extended);
            $write('ICCP' . pack('V', strlen($profile)) . $profile . (strlen($profile) % 2 ? "\0" : ''));
            for ($offset = 12; $offset <= $size - 8;) {
                fseek($input, $offset); $head = fread($input, 8); $length = unpack('Vvalue', substr($head, 4, 4))['value']; $type = substr($head, 0, 4);
                $total = 8 + $length + $length % 2;
                if (!in_array($type, array('ICCP', 'VP8X'), true)) {
                    fseek($input, $offset);
                    if (stream_copy_to_stream($input, $output, $total) !== $total) { throw new RuntimeException('The native WebP image chunks could not be copied completely.'); }
                }
                $offset += $total;
            }
            $length = ftell($output) - 8;
            // RIFF's actual size field is uint32; truncating it would corrupt
            // the generated container, rather than impose an application cap.
            if ($length > 4294967295) { throw new RuntimeException('The generated WebP exceeds the RIFF container size field.'); }
            fseek($output, 4); $write(pack('V', $length)); fclose($output); $output = null; fclose($input); $input = null;
            if (!rename($temporary, $file)) { throw new RuntimeException('The native WebP ICC output could not replace its working file.'); }
            $temporary = ''; clearstatcache(true, $file); return true;
        } finally {
            if (is_resource($input)) { fclose($input); }
            if (is_resource($output)) { fclose($output); }
            if ($temporary && is_file($temporary) && !@unlink($temporary)) { ultracache_filesystem_failure('native WebP ICC cleanup failed', array('path' => $temporary, 'context' => 'media_profile_output_cleanup')); }
        }
    }

    private function verify_media_imagick_output_color_profiles($output_file, array $expected_profiles, array $admission) {
        if (empty($expected_profiles)) {
            return true;
        }
        $format = strtolower(pathinfo($output_file, PATHINFO_EXTENSION));
        if ('avif' === $format) {
            $primary = array(); $tracks = $this->read_native_avif_tracks($output_file, $primary); $actual = $primary;
            if ($this->native_media_output_contains_animation($output_file, 'avif')) {
                $actual = array();
                foreach ($tracks as $track) {
                    if (empty($track['auxiliary'])) {
                        $actual = $track['profiles'];
                        if ($track['enabled']) { break; }
                    }
                }
            }
            return !array_diff($this->get_media_color_profile_hashes($expected_profiles), $this->get_media_color_profile_hashes($actual));
        }
        if ('webp' === $format) {
            $metadata = $this->read_native_media_animation_timeline($output_file, 'image/webp');
            return !array_diff($this->get_media_color_profile_hashes($expected_profiles), $this->get_media_color_profile_hashes($metadata['profiles']));
        }
        $decoded = null;
        $resource_state = array('applied' => false, 'previous' => array());
        try {
            $decoded = new Imagick();
            $resource_state = $this->apply_media_imagick_resource_limits($decoded, $admission);
            if (false === $resource_state) {
                return false;
            }
            $used_ping = method_exists($decoded, 'pingImage');
            $loaded = $used_ping ? $decoded->pingImage($output_file) : $decoded->readImage($output_file);
            if (!$loaded) {
                return false;
            }
            $actual = $this->capture_media_imagick_color_profiles($decoded);
            $expected_hashes = $this->get_media_color_profile_hashes($expected_profiles);
            if (is_array($actual) && empty(array_diff($expected_hashes, $this->get_media_color_profile_hashes($actual)))) {
                return true;
            }
            if (!$used_ping) {
                return false;
            }
            // Some native coders (including WebP) omit profiles during ping
            // even though a full read exposes the exact encoded ICC bytes.
            // Check the real output before claiming the delegate discarded it.
            $decoded->clear();
            if (!$decoded->readImage($output_file)) {
                return false;
            }
            $actual = $this->capture_media_imagick_color_profiles($decoded);
            return is_array($actual) && empty(array_diff($expected_hashes, $this->get_media_color_profile_hashes($actual)));
        } catch (\Throwable $e) {
            return false;
        } finally {
            if (is_object($decoded)) {
                if (!empty($resource_state['applied']) && !empty($resource_state['previous']) && is_array($resource_state['previous'])) {
                    $this->restore_media_imagick_resource_limits($decoded, $resource_state['previous']);
                }
                if (method_exists($decoded, 'clear')) {
                    $decoded->clear();
                }
                if (method_exists($decoded, 'destroy')) {
                    $decoded->destroy();
                }
            }
        }
    }

    private function load_media_srgb_profile() {
        $path = ultracache_plugin_dir('assets/diagnostics/ultracache-srgb.icc');
        // This fixed resource belongs to the executing plugin installation,
        // not to an independently selected public media filesystem.
        $profile = ultracache_read_installed_plugin_file('assets/diagnostics/ultracache-srgb.icc', 'media_color_profile_srgb_asset');
        if (!is_string($profile)) {
            return '';
        }
        if (strlen($profile) < 128 || 'acsp' !== substr($profile, 36, 4)) {
            ultracache_filesystem_failure('bundled media color profile invalid', array('path' => $path, 'context' => 'media_color_profile_srgb_asset'));
            return '';
        }
        return $profile;
    }

    /** Convert actual CMYK channels to the RGB representation required by the output. */
    private function prepare_media_imagick_rgb_profiles($image, array $profiles, $ignore) {
        if ($image->getImageColorspace() !== Imagick::COLORSPACE_CMYK) { return $profiles; }
        $source_profiles = $profiles ?: $this->capture_media_imagick_color_profiles($image);
        if ($source_profiles && $this->convert_media_imagick_image_to_srgb($image, $source_profiles)) {
            return $ignore ? array() : array('icc' => $this->load_media_srgb_profile());
        }
        if (!$ignore && $profiles) { throw new RuntimeException('The native color manager could not convert the actual CMYK profile to RGB.'); }
        if (!$image->transformImageColorspace(Imagick::COLORSPACE_SRGB)) { throw new RuntimeException('The native color manager could not convert CMYK pixels to RGB.'); }
        return array();
    }

    private function convert_media_imagick_image_to_srgb($image, array $source_profiles) {
        if (!is_object($image) || empty($source_profiles) || !method_exists($image, 'profileImage')) {
            return false;
        }
        $source_profile = reset($source_profiles);
        $srgb_profile = $this->load_media_srgb_profile();
        if (!is_string($source_profile) || '' === $source_profile || '' === $srgb_profile) {
            return false;
        }
        try {
            if (method_exists($image, 'stripImage')) {
                $image->stripImage();
            }
            if (false === $image->profileImage('icc', $source_profile)) {
                return false;
            }
            if (false === $image->profileImage('icc', $srgb_profile)) {
                return false;
            }
            if (method_exists($image, 'stripImage')) {
                $image->stripImage();
            }
            if (defined('Imagick::COLORSPACE_SRGB') && method_exists($image, 'setImageColorspace')) {
                $image->setImageColorspace(Imagick::COLORSPACE_SRGB);
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
