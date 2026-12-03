<?php
/** Decode the temporal AVIF tracks instead of its primary still-image item. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_AVIF_Sequence_Decoder_Trait {
    /** The primary item's colour associations are independent of other items. */
    private function read_native_avif_primary($image, $path) {
        $profiles = array(); $color = null;
        $this->read_native_avif_tracks($path, $profiles, $color);
        try {
            if (!$image->readImage($path)) { throw new RuntimeException('Imagick could not decode the AVIF primary image.'); }
        } catch (Throwable $decoder_error) {
            $image->clear();
            // Try the actual libavif decoder when Imagick has no HEIC reader.
            // Its primary-image decode also applies alpha, matrix and range.
            $temporary = $this->create_temp_file('ultracache-avif-primary');
            if (!$temporary) { throw new RuntimeException('Temporary storage for the AVIF primary decoder is unavailable.'); }
            $png = $temporary . '.png';
            try {
                $output = $this->run_native_media_process(array('avifdec', $path, $png)); fclose($output);
                if (!$image->readImage($png)) { throw new RuntimeException('Imagick could not read the decoded AVIF primary pixels.'); }
            } finally {
                foreach (array($png, $temporary) as $file) {
                    if (is_file($file) && !@unlink($file)) { ultracache_filesystem_failure('native AVIF primary cleanup failed', array('path' => $file, 'context' => 'media_primary_decode_cleanup')); }
                }
            }
        }
        return array('mime' => 'image/avif', 'width' => $image->getImageWidth(), 'height' => $image->getImageHeight(),
            'iterations' => null, 'frames' => array(), 'profiles' => $profiles, 'nclx' => $color);
    }

    private function read_native_avif_sequence($image, $path, $target_format = '') {
        $tracks = $this->read_native_avif_tracks($path);
        $probe = $this->run_native_media_process(array('ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-enable_drefs', '0',
            '-show_streams', '-show_frames', '-show_entries',
            'stream=index,id,codec_type,width,height,pix_fmt,time_base,duration_ts:frame=stream_index,best_effort_timestamp,duration,pkt_duration', '-of', 'json', $path));
        try { $metadata = json_decode(stream_get_contents($probe), true, 512, JSON_THROW_ON_ERROR); }
        finally { fclose($probe); }
        $streams = array();
        foreach ($metadata['streams'] ?? array() as $stream) {
            $id = intval($stream['id'] ?? '0', 0);
            // FFmpeg exposes both primary items and temporal tracks with the
            // same track ID. Only the temporal stream has a track duration.
            if ('video' === ($stream['codec_type'] ?? '') && isset($tracks[$id]) && isset($stream['duration_ts'])) {
                $streams[$id] = $stream;
            }
        }
        $color_id = null;
        foreach ($tracks as $id => $track) {
            if (isset($streams[$id]) && empty($track['auxiliary'])) {
                if (null === $color_id || $track['enabled']) { $color_id = $id; }
                if ($track['enabled']) { break; }
            }
        }
        if (null === $color_id) { throw new RuntimeException('The AVIF decoder did not expose a temporal color track.'); }
        $color = $streams[$color_id]; $alpha = null;
        foreach ($tracks as $id => $track) {
            if ($track['alpha'] && in_array($color_id, $track['auxiliary'], true)) {
                if (!isset($streams[$id])) { throw new RuntimeException('The AVIF decoder did not expose the referenced temporal alpha track.'); }
                $alpha = $streams[$id]; break;
            }
        }
        $time_base = explode('/', $color['time_base']);
        if (count($time_base) !== 2 || (int) $time_base[0] <= 0 || (int) $time_base[1] <= 0) {
            throw new RuntimeException('The AVIF temporal track has no usable time base.');
        }
        $frames = array_values(array_filter($metadata['frames'] ?? array(), static fn($frame) => $frame['stream_index'] === $color['index']));
        usort($frames, static fn($a, $b) => ($a['best_effort_timestamp'] ?? 0) <=> ($b['best_effort_timestamp'] ?? 0));
        $timeline = array('mime' => 'image/avif', 'width' => $color['width'], 'height' => $color['height'],
            'iterations' => $tracks[$color_id]['iterations'], 'frames' => array(), 'profiles' => $tracks[$color_id]['profiles'], 'nclx' => $tracks[$color_id]['nclx']);
        foreach ($frames as $index => $frame) {
            $duration = $frame['duration'] ?? $frame['pkt_duration'] ?? null;
            if (null === $duration && isset($frame['best_effort_timestamp'])) {
                $end = $frames[$index + 1]['best_effort_timestamp'] ?? $color['duration_ts'];
                $duration = $end - $frame['best_effort_timestamp'];
            }
            if (null === $duration || $duration < 0) { throw new RuntimeException('The AVIF decoder could not read a frame duration.'); }
            $timeline['frames'][] = array('delay' => (int) $duration * (int) $time_base[0], 'ticks' => (int) $time_base[1]);
        }
        if (!$timeline['frames']) { throw new RuntimeException('The AVIF temporal color track decoded no frames.'); }
        $filters = array(); $nclx = $timeline['nclx'];
        if ($nclx) {
            // The container's selected color track is authoritative. Native AV1
            // readers can omit this context even when the container supplies it.
            $pixels = (string) ($color['pix_fmt'] ?? '');
            if (0 === $nclx['matrix'] && str_starts_with($pixels, 'yuv444p')) {
                // Identity-matrix planes already store G/B/R. A YCbCr conversion
                // would change their actual samples before color management.
                $filters[] = 'mergeplanes=0x000102:format=' . str_replace('yuv444p', 'gbrp', $pixels);
            }
            $filters[] = 'setparams=colorspace=' . $nclx['matrix'] . ':color_primaries=' . $nclx['primaries']
                . ':color_trc=' . $nclx['transfer'] . ':range=' . ($nclx['fullRange'] ? 'full' : 'limited');
            $filters[] = 'format=gbrpf32le';
            // Preserve the decoded RGB context here. The common output path
            // applies any required sRGB fallback once, including ICC opt-out.

        }
        $filters[] = 'format=rgba'; $color_filter = implode(',', $filters);
        $args = array('ffmpeg', '-hide_banner', '-loglevel', 'error', '-protocol_whitelist', 'file,pipe', '-enable_drefs', '0', '-i', $path);
        if ($alpha) {
            $args = array_merge($args, array('-filter_complex', '[0:' . $color['index'] . ']' . $color_filter . '[color];[color][0:' . $alpha['index'] . ']alphamerge,format=rgba[frame]', '-map', '[frame]'));
        } else { $args = array_merge($args, array('-map', '0:' . $color['index'], '-vf', $color_filter)); }
        $args = array_merge($args, array('-fps_mode', 'passthrough', '-pix_fmt', 'rgba', '-f', 'image2pipe', '-c:v', 'pam', 'pipe:1'));
        $this->read_native_media_sequence_pixels($image, $args);
        return $timeline;
    }

    private function read_native_media_sequence_pixels($image, array $args) {
        $pixels = $this->run_native_media_process($args);
        try {
            if (!$image->readImageFile($pixels)) { throw new RuntimeException('Imagick could not read the decoded AVIF temporal frames.'); }
        } finally { fclose($pixels); }
        // PAM frames are complete displayed canvases, not delta overlays. Clear
        // each canvas before the next so transparent pixels replace old color.
        foreach ($image as $frame) {
            $frame->setImagePage(0, 0, 0, 0);
            $frame->setImageDispose(Imagick::DISPOSE_BACKGROUND);
        }
        $image->setFirstIterator();
        return true;
    }

    /** No shell, network input, shared filenames or extra diagnostic approval. */
    private function run_native_media_process(array $args) {
        $output = tmpfile(); $errors = tmpfile(); $process = null;
        if (!is_resource($output) || !is_resource($errors)) {
            if (is_resource($output)) { fclose($output); }
            if (is_resource($errors)) { fclose($errors); }
            throw new RuntimeException('Temporary storage for native media processing is unavailable.');
        }
        try {
            $process = proc_open($args, array(0 => array('pipe', 'r'), 1 => $output, 2 => $errors), $pipes, null, null, array('bypass_shell' => true));
            if (!is_resource($process)) { throw new RuntimeException('The native media process could not start: ' . $args[0]); }
            fclose($pipes[0]); $status = proc_close($process); $process = null;
            if (0 !== $status) {
                rewind($errors);
                throw new RuntimeException($args[0] . ' failed during native media processing (exit ' . $status . '): ' . trim(stream_get_contents($errors)));
            }
            rewind($output); return $output;
        } catch (Throwable $error) {
            fclose($output); throw $error;
        } finally {
            if (is_resource($process)) { proc_close($process); }
            fclose($errors);
        }
    }

    /** Track references and edit lists are playback semantics, not admission state. */
    private function read_native_avif_tracks($path, &$primary_profiles = null, &$primary_color = null) {
        $read_primary = func_num_args() > 1;
        $file = fopen($path, 'rb');
        if (!is_resource($file)) { throw new RuntimeException('The AVIF playback metadata could not be opened.'); }
        try {
            $read = static function ($offset, $length) use ($file) {
                if (0 === $length) { return ''; }
                if (fseek($file, $offset) !== 0) { throw new RuntimeException('The AVIF playback metadata could not be located.'); }
                $data = fread($file, $length);
                if (strlen($data) !== $length) { throw new RuntimeException('The AVIF playback metadata is truncated.'); }
                return $data;
            };
            $u32 = static fn($data) => unpack('Nvalue', $data)['value'];
            $u64 = static function ($data) {
                $parts = unpack('Nhigh/Nlow', $data);
                return $parts['high'] * 4294967296 + $parts['low'];
            };
            $pending = array(array(0, fstat($file)['size'], null, '')); $tracks = array();
            $properties = array(); $associations = array(); $primary_id = null; $primary_profiles = array(); $primary_color = null;
            while ($pending) {
                [$offset, $end, $track_index, $parent] = array_pop($pending);
                while ($offset < $end) {
                    if ($end - $offset < 8) { throw new RuntimeException('The AVIF playback box header is truncated.'); }
                    $head = $read($offset, 8); $length = $u32(substr($head, 0, 4)); $type = substr($head, 4, 4); $header = 8;
                    if (1 === $length) { $length = $u64($read($offset + 8, 8)); $header = 16; }
                    elseif (0 === $length) { $length = $end - $offset; }
                    if ($length < $header || $length > $end - $offset) { throw new RuntimeException('The AVIF playback box extends beyond its bytes.'); }
                    $data = $offset + $header; $size = $length - $header; $child = null; $context = $track_index;
                    $property = null;
                    if ('ipco' === $parent) { $property = count($properties) + 1; $properties[$property] = array(); }
                    if ('trak' === $type) {
                        $context = count($tracks); $tracks[] = array('id' => null, 'enabled' => false, 'duration' => 0, 'repeat' => false,
                            'editDuration' => 0, 'auxiliary' => array(), 'alpha' => false, 'iterations' => 1, 'profiles' => array(), 'nclx' => null);
                        $child = $data;
                    } elseif (in_array($type, array('moov', 'mdia', 'minf', 'stbl', 'edts', 'tref', 'iprp', 'ipco'), true)) { $child = $data; }
                    elseif ('meta' === $type && $read_primary) { $child = $data + 4; }
                    elseif ('stsd' === $type) { $child = $data + 8; }
                    elseif ('av01' === $type) { $child = $data + 78; }
                    elseif ('pitm' === $type && $read_primary) {
                        $version = ord($read($data, 1));
                        $primary_id = $version ? $u32($read($data + 4, 4)) : unpack('nvalue', $read($data + 4, 2))['value'];
                    } elseif ('ipma' === $type && $read_primary) {
                        $version = ord($read($data, 1)); $wide = (bool) ($u32($read($data, 4)) & 1);
                        $count = $u32($read($data + 4, 4)); $position = $data + 8;
                        for ($i = 0; $i < $count; $i++) {
                            $id = $version ? $u32($read($position, 4)) : unpack('nvalue', $read($position, 2))['value'];
                            $position += $version ? 4 : 2; $entries = ord($read($position++, 1));
                            for ($j = 0; $j < $entries; $j++) {
                                $value = $wide ? unpack('nvalue', $read($position, 2))['value'] : ord($read($position, 1));
                                $position += $wide ? 2 : 1;
                                $associations[$id][] = $value & ($wide ? 0x7fff : 0x7f);
                            }
                        }
                    } elseif ('colr' === $type && $size >= 11 && 'nclx' === $read($data, 4)) {
                        $color = unpack('nprimaries/ntransfer/nmatrix/Crange', $read($data + 4, 7));
                        $nclx = array('primaries' => $color['primaries'], 'transfer' => $color['transfer'],
                            'matrix' => $color['matrix'], 'fullRange' => (bool) ($color['range'] & 128));
                        if (null !== $track_index) { $tracks[$track_index]['nclx'] = $nclx; }
                        elseif (null !== $property) { $properties[$property]['nclx'] = $nclx; }
                    } elseif ('colr' === $type && $size > 4 && in_array($read($data, 4), array('prof', 'rICC'), true)) {
                        $profile = $read($data + 4, $size - 4);
                        if (null !== $track_index) { $tracks[$track_index]['profiles']['icc'] = $profile; }
                        elseif (null !== $property) { $properties[$property]['icc'] = $profile; }
                    }
                    elseif (null !== $track_index && 'tkhd' === $type) {
                        $version = ord($read($data, 1)); $flags = $u32($read($data, 4)) & 0xffffff;
                        $tracks[$track_index]['enabled'] = (bool) ($flags & 1);
                        $tracks[$track_index]['id'] = $u32($read($data + ($version ? 20 : 12), 4));
                        $tracks[$track_index]['duration'] = $version ? $u64($read($data + 28, 8)) : $u32($read($data + 20, 4));
                    } elseif (null !== $track_index && 'elst' === $type) {
                        $version = ord($read($data, 1)); $tracks[$track_index]['repeat'] = (bool) ($u32($read($data, 4)) & 1);
                        $count = $u32($read($data + 4, 4)); $entry_size = $version ? 20 : 12;
                        if ($count > intdiv($size - 8, $entry_size)) { throw new RuntimeException('The AVIF edit list is truncated.'); }
                        for ($i = 0; $i < $count; $i++) {
                            $entry = $data + 8 + $i * $entry_size;
                            $tracks[$track_index]['editDuration'] += $version ? $u64($read($entry, 8)) : $u32($read($entry, 4));
                        }
                    } elseif (null !== $track_index && 'auxl' === $type) {
                        for ($i = 0; $i <= $size - 4; $i += 4) { $tracks[$track_index]['auxiliary'][] = $u32($read($data + $i, 4)); }
                    } elseif (null !== $track_index && 'auxi' === $type && $size >= 4) {
                        $uri = rtrim($read($data + 4, $size - 4), "\0");
                        $tracks[$track_index]['alpha'] = in_array($uri, array('urn:mpeg:mpegB:cicp:systems:auxiliary:alpha', 'urn:mpeg:hevc:2015:auxid:1'), true);
                    }
                    // Visit children before following sibling boxes so their
                    // metadata retains the actual parent track context.
                    if (null !== $child) {
                        if ($child > $offset + $length) { throw new RuntimeException('The AVIF sample description is truncated.'); }
                        $pending[] = array($offset + $length, $end, $track_index, $parent);
                        $pending[] = array($child, $offset + $length, $context, $type);
                        break;
                    }
                    $offset += $length;
                }
            }
            foreach ($associations[$primary_id] ?? array() as $property) {
                $associated = $properties[$property] ?? array();
                if (isset($associated['icc'])) { $primary_profiles['icc'] = $associated['icc']; }
                if (isset($associated['nclx'])) { $primary_color = $associated['nclx']; }
            }
            $out = array();
            foreach ($tracks as $track) {
                if ($track['repeat']) {
                    // HEIF repeating edit lists use an indefinite track duration
                    // for infinite playback; finite duration covers all plays.
                    $track['iterations'] = $track['duration'] >= 9223372036854775807 ? 0
                        : ($track['editDuration'] > 0 ? (int) round($track['duration'] / $track['editDuration']) : null);
                }
                if (null !== $track['id']) { $out[$track['id']] = $track; }
            }
            return $out;
        } finally { fclose($file); }
    }
}
