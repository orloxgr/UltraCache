<?php
/** Native timed AVIF writing from the actual normalized image canvases. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_AVIF_Sequence_Encoder_Trait {
    private function write_native_avif_sequence($sequence, $destination, $quality, &$engine = null, $color_context = null) {
        $root = tempnam(sys_get_temp_dir(), 'ultracache-avif-');
        if (false === $root) { throw new RuntimeException('Temporary storage for AVIF frames is unavailable.'); }
        $files = array(); $created = false;
        try {
            if (!unlink($root) || !mkdir($root, 0700)) { throw new RuntimeException('A private native AVIF frame directory could not be created.'); }
            $created = true; $manifest = "ffconcat version 1.0\n"; $alpha = false; $last_duration = 0; $index = 0; $frame_args = array(); $icc_profile = ''; $frame_paths = array(); $animated = $sequence->getNumberImages() > 1;
            $sequence->setFirstIterator(); $iterations = $sequence->getImageIterations();
            foreach ($sequence as $frame) {
                $delay = $frame->getImageDelay(); $ticks = $frame->getImageTicksPerSecond();
                if ($ticks <= 0) { throw new RuntimeException('The decoded AVIF frame has no usable playback time base.'); }
                $name = 'frame-' . $index . '.png'; $path = $root . DIRECTORY_SEPARATOR . $name; $files[] = $path;
                $single = $frame->getImage();
                try {
                    // Lossless full canvases keep this bridge independent of
                    // FFmpeg's unavailable animated-WebP input decoder.
                    $alpha = $alpha || $single->getImageAlphaChannel();
                    $available_profiles = array_merge($single->getImageProfiles('icc', true), $single->getImageProfiles('icm', true));
                    if ('' === $icc_profile && $available_profiles) { $icc_profile = (string) reset($available_profiles); }
                    $single->setImageFormat('png');
                    if (!$single->writeImage($path)) { throw new RuntimeException('A native AVIF input frame could not be written.'); }
                } finally { $single->clear(); }
                $manifest .= 'file ' . $name . "\noption framerate 1000000\nduration " . sprintf('%.12F', $delay / $ticks) . "\n";
                $last_duration = (int) round($delay * 1000000 / $ticks);
                $frame_args = array_merge($frame_args, array('--duration', (string) $last_duration, $path)); $frame_paths[] = $path; $index++;
            }
            if ('' !== $icc_profile || $color_context) {
                // FFmpeg's native AV1 mux path drops PNG ICC metadata. The
                // libavif writer retains it in primary and temporal properties.
                $engine = 'avifenc';
                // PNG serialization can omit ICC even after the frame reports
                // it. Pass the actual source payload to the final writer.
                $args = array('avifenc', '--qcolor', (string) $quality, '--qalpha', '100');
                if ('' !== $icc_profile) {
                    $profile_file = $root . DIRECTORY_SEPARATOR . 'profile.icc'; $files[] = $profile_file;
                    if (file_put_contents($profile_file, $icc_profile) !== strlen($icc_profile)) { throw new RuntimeException('The native AVIF ICC payload could not be written completely.'); }
                    $args = array_merge($args, array('--icc', $profile_file));
                } else {
                    // The normalized canvases contain full-range RGB samples.
                    // Preserve their actual gamut/transfer and let libavif encode
                    // the RGB→YCbCr matrix, independent of the source matrix.
                    $args = array_merge($args, array('--ignore-icc', '--cicp', $color_context['primaries'] . '/' . $color_context['transfer'] . '/6'));
                }
                $args = array_merge($args, $animated ? array_merge(array('--timescale', '1000000', '--repetition-count',
                    0 === $iterations ? 'infinite' : (string) ($iterations - 1)), $frame_args) : $frame_paths, array($destination));
                $output = $this->run_native_media_process($args); fclose($output); return true;
            }
            $engine = 'ffmpeg';
            $list = $root . DIRECTORY_SEPARATOR . 'frames.ffconcat'; $files[] = $list;
            if (file_put_contents($list, $manifest) !== strlen($manifest)) { throw new RuntimeException('The native AVIF frame timeline could not be written completely.'); }
            // concat's per-file demuxer options require safe=0. Its manifest is
            // operation-owned, contains only our relative frame basenames and
            // never accepts source-provided paths or external data references.
            $args = array('ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-protocol_whitelist', 'file,pipe');
            $args = array_merge($args, $animated ? array('-safe', '0', '-i', $list) : array('-i', $frame_paths[0]));
            $color = 'format=gbrp,setparams=colorspace=gbr:color_primaries=bt709:color_trc=iec61966-2-1';
            if ($alpha) {
                $args = array_merge($args, array('-filter_complex', '[0:v]format=rgba,split[c0][a0];[c0]' . $color . '[c];[a0]alphaextract,setparams=colorspace=bt709:color_primaries=bt709:color_trc=linear:range=full[a]',
                    '-map', '[c]', '-map', '[a]', '-pix_fmt:v:0', 'gbrp', '-pix_fmt:v:1', 'gray', '-crf:v:1', '0', '-colorspace:v:1', 'bt709', '-color_range:v:1', 'pc'));
            } else { $args = array_merge($args, array('-vf', $color, '-pix_fmt', 'gbrp')); }
            // The final concat packet otherwise lasts one input tick, even
            // though its declared duration is longer. Actual packet timestamps
            // supply preceding durations; set the real final packet duration.
            $args = array_merge($args, array('-c:v', 'libaom-av1', '-crf:v:0', (string) round((100 - $quality) * 63 / 100)));
            $args = array_merge($args, $animated ? array('-fps_mode', 'passthrough', '-enc_time_base', '1:1000000',
                '-bsf:v', 'setts=duration=' . $last_duration . ':time_base=1/1000000', '-loop', (string) $iterations) : array('-frames:v', '1'), array('-f', 'avif', $destination));
            $output = $this->run_native_media_process($args); fclose($output);
            return true;
        } finally {
            foreach ($files as $file) {
                if (file_exists($file) && !@unlink($file)) { ultracache_filesystem_failure('native AVIF frame cleanup failed', array('path' => $file, 'context' => 'media_animation_encode_cleanup')); }
            }
            if ($created) {
                if (!@rmdir($root)) { ultracache_filesystem_failure('native AVIF frame directory cleanup failed', array('path' => $root, 'context' => 'media_animation_encode_cleanup')); }
            } elseif (is_file($root) && !@unlink($root)) { ultracache_filesystem_failure('native AVIF placeholder cleanup failed', array('path' => $root, 'context' => 'media_animation_encode_cleanup')); }
        }
    }
}
