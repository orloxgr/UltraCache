<?php
/** Native sRGB fallback for decoded CICP colour. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_CICP_Color_Profile_Trait {
    /** ICC takes precedence over container primaries/transfer for decoded RGB. */
    private function read_media_rgb_profile_cicp(array $profiles) {
        foreach ($profiles as $profile) {
            if (strlen($profile) < 132 || 'RGB ' !== substr($profile, 16, 4)) { continue; }
            $count = unpack('Nvalue', substr($profile, 128, 4))['value'];
            if ($count > intdiv(strlen($profile) - 132, 12)) { continue; }
            for ($index = 0; $index < $count; $index++) {
                $entry = 132 + 12 * $index;
                if ('cicp' !== substr($profile, $entry, 4)) { continue; }
                $tag = unpack('Noffset/Nsize', substr($profile, $entry + 4, 8));
                if ($tag['size'] < 12 || $tag['offset'] > strlen($profile) - $tag['size']
                    || 'cicp' !== substr($profile, $tag['offset'], 4)) { continue; }
                $color = unpack('Cprimaries/Ctransfer/Cmatrix/Crange', substr($profile, $tag['offset'] + 8, 4));
                return array('primaries' => $color['primaries'], 'transfer' => $color['transfer'],
                    'matrix' => $color['matrix'], 'fullRange' => (bool) $color['range']);
            }
        }
        return null;
    }

    /** Convert actual RGB samples to sRGB; tone-map HDR for SDR output. */
    private function convert_media_cicp_image_to_srgb($image, array $color) {
        $temporary = $this->create_temp_file('ultracache-srgb-rgb');
        if (!$temporary) { throw new RuntimeException('Temporary storage for sRGB colour conversion is unavailable.'); }
        $pixels = null; $decoded = null; $single = null;
        try {
            $single = $image->getImage(); $single->stripImage(); $single->setImageDepth(16); $single->setImageFormat('pam');
            if (!$single->writeImage('PAM:' . $temporary)) { throw new RuntimeException('The actual RGB samples could not be written for sRGB conversion.'); }
            $hdr = in_array($color['transfer'], array(16, 18), true);
            $primaries = 2 === $color['primaries'] ? 1 : $color['primaries'];
            $transfer = 2 === $color['transfer'] ? 13 : $color['transfer'];
            $filter = 'format=gbrapf32le,zscale=primariesin=' . $primaries . ':transferin=' . $transfer
                . ':matrixin=gbr:rangein=full:primaries=bt709:transfer=' . ($hdr ? 'linear' : 'iec61966-2-1')
                . ':matrix=gbr:range=full';
            if ($hdr) {
                // PQ coding peak / HLG reference display, relative to 203 cd/m2
                // SDR white. Mobius retains shadows and compresses highlights.
                $peak = 16 === $transfer ? 10000 / 203 : 1000 / 203;
                $filter .= ':npl=203,tonemap=mobius:param=0.3:desat=0:peak=' . sprintf('%.12F', $peak)
                    . ',zscale=primaries=bt709:transfer=iec61966-2-1:matrix=gbr:range=full:npl=203';
            }
            $filter .= ',format=rgba';
            $pixels = $this->run_native_media_process(array('ffmpeg', '-hide_banner', '-loglevel', 'error', '-protocol_whitelist', 'file,pipe',
                '-f', 'image2pipe', '-c:v', 'pam', '-i', $temporary, '-vf', $filter, '-frames:v', '1', '-f', 'image2pipe', '-c:v', 'pam', 'pipe:1'));
            $decoded = new Imagick();
            if (!$decoded->readImageFile($pixels) || !$image->setImage($decoded)) { throw new RuntimeException('The native colour transform did not return an sRGB image.'); }
        } finally {
            if (is_resource($pixels)) { fclose($pixels); }
            if (is_object($decoded)) { $decoded->clear(); }
            if (is_object($single)) { $single->clear(); }
            if (is_file($temporary) && !@unlink($temporary)) { ultracache_filesystem_failure('native sRGB RGB cleanup failed', array('path' => $temporary, 'context' => 'media_srgb_normalize_cleanup')); }
        }
    }

}
