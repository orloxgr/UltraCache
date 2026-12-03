<?php
/** Native image-sequence conversion at the actual source/output operation. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_Animation_Encoder_Trait {
    private function convert_media_imagick_sequence($decoded, $source, $destination, $format, $quality, $max_side, $generation, array $admission, $timeline = null) {
        $sequence = null;
        $temporary = '';
        $stage = 'normalize'; $engine = 'imagick'; $output_engine = 'imagick-sequence';
        try {
            $mime = is_array($timeline) ? $timeline['mime'] : '';
            if (is_array($timeline)) {
                $index = 0;
                foreach ($decoded as $frame) {
                    $control = $timeline['frames'][$index] ?? null;
                    if ('image/webp' === $mime && 0 === $index && $control
                        && !$frame->getImageAlphaChannel()
                        && $frame->getImageWidth() === $timeline['width'] && $frame->getImageHeight() === $timeline['height']
                        && ($control['width'] !== $timeline['width'] || $control['height'] !== $timeline['height'])) {
                        // Some WebP readers expand an opaque first fragment to
                        // the canvas and lose the alpha of the outside pixels.
                        // Restore its real source rectangle before coalescing.
                        $frame->cropImage($control['width'], $control['height'], $control['x'], $control['y']);
                        $frame->setImagePage($timeline['width'], $timeline['height'], $control['x'], $control['y']);
                    }
                    if ('image/webp' === $mime && $control && !$frame->getImageAlphaChannel()
                        && ($control['width'] !== $timeline['width'] || $control['height'] !== $timeline['height'])) {
                        $frame->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
                    }
                    $frame->setImageBackgroundColor(new ImagickPixel('transparent'));
                    // Native WebP readers can round millisecond delays to
                    // centiseconds. Use the actual container's playback units.
                    if ($control) {
                        $frame->setImageDelay($control['delay']);
                        $frame->setImageTicksPerSecond($control['ticks']);
                    }
                    if (null !== $timeline['iterations']) { $frame->setImageIterations($timeline['iterations']); }
                    $index++;
                }
                $decoded->setFirstIterator();
            }
            // Coalescing applies the source offsets, blend and disposal before
            // resizing full canvases. Resizing individual delta rectangles would
            // change the displayed sequence and its compositing coordinates.
            $sequence = $decoded->coalesceImages();
            $source_profile = $this->inspect_media_source_color_profile($source);
            $ignore_profile = $this->should_ignore_media_color_profile_preservation();
            $source_profiles = is_array($timeline) ? ($timeline['profiles'] ?? array()) : $this->capture_media_imagick_color_profiles($decoded);
            if (!is_array($source_profiles)) { $source_profiles = array(); }
            $rgb_context = $source_profiles ? $this->read_media_rgb_profile_cicp($source_profiles) : ($timeline['nclx'] ?? null);
            $cicp_to_srgb = 'webp' === $format && $rgb_context
                && (in_array($rgb_context['transfer'], array(16, 18), true)
                    || (!$source_profiles && (!in_array($rgb_context['primaries'], array(1, 2), true)
                        || !in_array($rgb_context['transfer'], array(13, 2), true))));
            if ($cicp_to_srgb && !$ignore_profile) { $source_profiles = array('icc' => $this->load_media_srgb_profile()); }
            $requires_profile = 'image/avif' === $mime && is_array($timeline) && array_key_exists('profiles', $timeline)
                ? !empty($source_profiles) : !empty($source_profile['hasProfile']);
            $color_context = 'avif' === $format && !$source_profiles && is_array($timeline) ? ($timeline['nclx'] ?? null) : null;
            if ($color_context && in_array($color_context['primaries'], array(1, 2), true)
                && in_array($color_context['transfer'], array(13, 2), true)) { $color_context = null; }
            foreach ($sequence as $frame) {
                $delay = $frame->getImageDelay();
                $ticks = $frame->getImageTicksPerSecond();
                $iterations = $frame->getImageIterations();
                if ($cicp_to_srgb) { $this->convert_media_cicp_image_to_srgb($frame, $rgb_context); }
                if (!$this->normalize_media_imagick_orientation($frame, $source)
                    || !$this->resize_media_imagick_image_to_max_side($frame, $max_side)) {
                    $this->record_media_conversion_failure('imagick', 'animation_normalization_failed', __('Imagick could not normalize or resize an animation frame.', 'ultracache'), $stage);
                    return false;
                }
                $profiles = $ignore_profile ? array() : $this->capture_media_imagick_color_profiles($frame);
                if (!$ignore_profile && $source_profiles) {
                    // Container-global/selected-track ICC applies to every
                    // displayed frame even when the raster adapter omits it.
                    $profiles = array_merge(is_array($profiles) ? $profiles : array(), $source_profiles);
                }
                if (false === $profiles && !$requires_profile) { $profiles = array(); }
                if (false === $profiles || (!$ignore_profile && $requires_profile && !$profiles)) {
                    $this->record_media_conversion_failure('imagick', 'animation_profile_unreadable', __('Imagick could not read an animation frame color profile.', 'ultracache'), $stage);
                    return false;
                }
                $profiles = $this->prepare_media_imagick_rgb_profiles($frame, $profiles, $ignore_profile);
                if ('webp' === $format && $sequence->getNumberImages() > 1 && !$ignore_profile && $profiles) {
                    $srgb = $this->load_media_srgb_profile();
                    if (!in_array($srgb, $profiles, true) && !$this->convert_media_imagick_image_to_srgb($frame, $profiles)) {
                        throw new RuntimeException('The native color manager could not normalize the actual animated WebP colors to sRGB.');
                    }
                    $profiles = array('icc' => $srgb);
                }
                if ('avif' !== $format) { $frame->setImageFormat($format); }
                $frame->setImageCompressionQuality((int) $quality);
                if (!$this->strip_and_restore_media_imagick_color_profiles($frame, $profiles)) {
                    $this->record_media_conversion_failure('imagick', 'animation_profile_restore_failed', __('Imagick could not restore an animation frame color profile.', 'ultracache'), $stage);
                    return false;
                }
                // Metadata cleanup must not remove playback state. Every frame
                // is now a complete canvas, including its transparent pixels.
                $frame->setImagePage(0, 0, 0, 0);
                $frame->setImageDelay($delay);
                $frame->setImageTicksPerSecond($ticks);
                $frame->setImageIterations($iterations);
                $frame->setImageDispose(Imagick::DISPOSE_BACKGROUND);
            }
            $sequence->setFirstIterator();
            $temporary = $this->create_media_output_temp_path($destination, $format);
            if (!$temporary) {
                $this->record_media_conversion_failure('imagick', 'temporary_output_unavailable', __('A temporary animation output could not be created.', 'ultracache'), 'storage');
                return false;
            }
            $stage = 'encode';
            $written = false; $native_error = null;
            try { if (!$color_context) { $written = $sequence->writeImages($format . ':' . $temporary, true); } }
            catch (Throwable $error) { $native_error = $error; }
            if ('avif' === $format
                && (!$written || ($sequence->getNumberImages() > 1 && !$this->native_media_output_contains_animation($temporary, $format)))) {
                $engine = 'native-avif';
                $written = $this->write_native_avif_sequence($sequence, $temporary, $quality, $engine, $color_context);
                $output_engine = $engine . '-avif-sequence';
            } elseif ($native_error) { throw $native_error; }
            if (!$written) {
                $this->record_media_conversion_failure($engine, 'animation_write_failed', __('The native encoder could not write the requested image sequence.', 'ultracache'), $stage);
                return false;
            }
            if ('webp' === $format && !$ignore_profile && $profiles) { $this->write_native_webp_color_profile($temporary, $profiles); }
            $stage = 'validation';
            // A multi-image AVIF collection is not an animated AVIF. Verify the
            // actual written container before publishing an apparent success.
            if ($sequence->getNumberImages() > 1 && !$this->native_media_output_contains_animation($temporary, $format)) {
                $this->record_media_conversion_failure($engine, 'animation_not_preserved', sprintf(__('The native %s encoder wrote an output without the requested animation.', 'ultracache'), strtoupper($format)), 'validation');
                return false;
            }
            if (!$ignore_profile && !empty($profiles) && !$this->verify_media_imagick_output_color_profiles($temporary, $profiles, $admission)) {
                $this->record_media_conversion_failure($engine, 'animation_profile_not_preserved', __('The native encoder discarded the animation color profile.', 'ultracache'), 'validation');
                return false;
            }
            if ($color_context) {
                $actual = null;
                $primary_profiles = array();
                foreach ($this->read_native_avif_tracks($temporary, $primary_profiles, $actual) as $track) {
                    if (!$track['auxiliary']) { $actual = $track['nclx']; if ($track['enabled']) { break; } }
                }
                if (!$actual || $actual['primaries'] !== $color_context['primaries'] || $actual['transfer'] !== $color_context['transfer']) {
                    throw new RuntimeException('The native AVIF writer discarded the selected color track primaries or transfer characteristics.');
                }
            }
            return $this->commit_media_output_temp_file($temporary, $destination, $format, $output_engine, $source, $generation);
        } catch (Throwable $error) {
            $this->record_media_conversion_failure($engine, 'animation_exception', $error->getMessage(), $stage);
            return false;
        } finally {
            if (is_object($sequence)) { $sequence->clear(); }
            if ($temporary) { $this->cleanup_media_output_temp_file($temporary); }
        }
    }

    /** Read the same native input owned by the decoder callback; no second provider read. */
    private function read_native_media_animation_timeline($path, $mime, $include_profiles = true) {
            $handle = fopen($path, 'rb');
            if (!is_resource($handle)) { throw new RuntimeException('The animation source could not be opened for its playback metadata.'); }
            try {
                $size = fstat($handle)['size'];
                $webp = 'image/webp' === $mime;
                $out = array('mime' => $mime, 'width' => 0, 'height' => 0, 'iterations' => null, 'frames' => array(), 'profiles' => array());
                $u24 = static fn($bytes) => ord($bytes[0]) | (ord($bytes[1]) << 8) | (ord($bytes[2]) << 16);
                for ($offset = $webp ? 12 : 8; $offset <= $size - ($webp ? 8 : 12);) {
                    fseek($handle, $offset); $head = fread($handle, 8);
                    if (strlen($head) !== 8) { throw new RuntimeException('The animation source chunk header could not be read.'); }
                    $length = unpack($webp ? 'Vlength' : 'Nlength', substr($head, $webp ? 4 : 0, 4))['length'];
                    $type = substr($head, $webp ? 0 : 4, 4);
                    if ($length > $size - $offset - ($webp ? 8 : 12)) { throw new RuntimeException('The animation source chunk extends beyond its actual bytes.'); }
                    if ($webp && 'ICCP' === $type && $length > 0 && $include_profiles) {
                        $out['profiles']['icc'] = fread($handle, $length);
                        if (strlen($out['profiles']['icc']) !== $length) { throw new RuntimeException('The source WebP ICC profile is truncated.'); }
                    } elseif (!$webp && 'iCCP' === $type) {
                        if ($include_profiles) {
                            $data = fread($handle, $length);
                            if (strlen($data) !== $length) { throw new RuntimeException('The PNG ICC chunk is truncated.'); }
                            $out['profiles'] = $this->read_native_png_color_profiles($path, $data);
                        }
                    } elseif ($webp && 'VP8X' === $type && $length >= 10) {
                        $data = fread($handle, 10); $out['width'] = $u24(substr($data, 4, 3)) + 1; $out['height'] = $u24(substr($data, 7, 3)) + 1;
                    } elseif ($webp && 'ANIM' === $type && $length >= 6) {
                        $data = fread($handle, 6); $out['iterations'] = unpack('vloops', substr($data, 4, 2))['loops'];
                    } elseif ($webp && 'ANMF' === $type && $length >= 16) {
                        $data = fread($handle, 16);
                        $out['frames'][] = array('x' => $u24(substr($data, 0, 3)) * 2, 'y' => $u24(substr($data, 3, 3)) * 2,
                            'width' => $u24(substr($data, 6, 3)) + 1, 'height' => $u24(substr($data, 9, 3)) + 1,
                            'delay' => $u24(substr($data, 12, 3)), 'ticks' => 1000);
                    } elseif (!$webp && 'IHDR' === $type && $length >= 8) {
                        $data = unpack('Nwidth/Nheight', fread($handle, 8)); $out['width'] = $data['width']; $out['height'] = $data['height'];
                    } elseif (!$webp && 'acTL' === $type && $length === 8) {
                        $data = fread($handle, 8); $out['iterations'] = unpack('Nloops', substr($data, 4, 4))['loops'];
                    } elseif (!$webp && 'fcTL' === $type && $length === 26) {
                        $data = fread($handle, 26); $delay = unpack('nnum/nden', substr($data, 20, 4));
                        $out['frames'][] = array('delay' => $delay['num'], 'ticks' => $delay['den'] ?: 100);
                    }
                    $offset += 8 + $length + ($webp ? $length % 2 : 4);
                }
                return $out;
            } finally { fclose($handle); }
    }

    /** Read only the native temporary file just created by this encode. */
    private function native_media_output_contains_animation($file, $format) {
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) {
            $error = error_get_last();
            throw new RuntimeException('The native animation output could not be read. ' . ($error['message'] ?? ''));
        }
        try {
            $size = fstat($handle)['size'];
            if ('webp' === $format) {
                $head = fread($handle, 12);
                if (strlen($head) !== 12 || substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WEBP') { return false; }
                $animation = false;
                for ($offset = 12; $offset <= $size - 8;) {
                    fseek($handle, $offset); $head = fread($handle, 8);
                    if (strlen($head) !== 8) { return false; }
                    $length = unpack('Vlength', substr($head, 4, 4))['length'];
                    if ($length > $size - $offset - 8) { return false; }
                    $type = substr($head, 0, 4);
                    if ('ANIM' === $type) { $animation = true; }
                    if ('ANMF' === $type && $animation) { return true; }
                    $offset += 8 + $length + ($length % 2);
                }
                return false;
            }
            if ('avif' === $format) {
                for ($offset = 0; $offset <= $size - 8;) {
                    fseek($handle, $offset); $head = fread($handle, 8);
                    if (strlen($head) !== 8) { return false; }
                    $length = unpack('Nlength', substr($head, 0, 4))['length'];
                    $header_size = 8;
                    if (1 === $length) {
                        $bytes = fread($handle, 8);
                        if (strlen($bytes) !== 8) { return false; }
                        $parts = unpack('Nhigh/Nlow', $bytes);
                        if ($parts['high'] > intdiv(PHP_INT_MAX - $parts['low'], 4294967296)) { return false; }
                        $length = $parts['high'] * 4294967296 + $parts['low']; $header_size = 16;
                    } elseif (0 === $length) { $length = $size - $offset; }
                    if ($length < $header_size || $length > $size - $offset) { return false; }
                    if ('ftyp' === substr($head, 4, 4)) {
                        $brands = fread($handle, $length - $header_size);
                        if (strlen($brands) < 8) { return false; }
                        if ('avis' === substr($brands, 0, 4)) { return true; }
                        for ($i = 8; $i <= strlen($brands) - 4; $i += 4) { if ('avis' === substr($brands, $i, 4)) { return true; } }
                        return false;
                    }
                    $offset += $length;
                }
            }
            return false;
        } finally { fclose($handle); }
    }
}
