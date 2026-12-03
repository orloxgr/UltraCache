<?php
/** Lossless local font compression performed by the existing styles worker. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Engine_Font_Compression_Trait
{
    private $compressed_local_font_assets = array();

    private function get_compressed_local_font_url($url)
    {
        // The collector/Warm owns preparation. Visitors never compress fonts.
        if (!$this->should_build_google_fonts_synchronously()) { return ''; }
        $path = ultracache_local_path_from_public_url($url, array('ttf'));
        if ('' === $path) { return ''; }
        $source = ultracache_guarded_asset_file_get_contents($path, '', 'local-font-compression', true);
        if (!is_string($source)) { throw new RuntimeException('Local font could not be read: ' . $url); }
        $name = 'compressed-' . hash('sha256', $source) . '.woff';
        $file = ultracache_generated_asset_dir('font-css', $name);
        if (!isset($this->compressed_local_font_assets[$file])) {
            if (!$this->cached_google_font_file_is_valid($file, 'woff')) {
                $compressed = $this->compress_local_sfnt_to_woff($source, $url);
                if (strlen($compressed) >= strlen($source)) { return ''; }
                if (!wp_mkdir_p(dirname($file)) || !$this->publish_google_fonts_asset($file, $compressed, 'local-font-compression')) {
                    throw new RuntimeException('Compressed local font could not be published: ' . $url);
                }
            }
            $this->compressed_local_font_assets[$file] = $file;
        }
        return ultracache_generated_asset_url('font-css', $name);
    }

    private function local_font_table_checksum($bytes)
    {
        $bytes .= str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
        return '' === $bytes ? 0 : (array_sum(unpack('N*', $bytes)) & 0xffffffff);
    }

    /** WOFF 1 packages every original SFNT table; no glyphs or descriptors change. */
    private function compress_local_sfnt_to_woff($source, $url)
    {
        if (!$this->google_font_container_header_is_valid($source, strlen($source), 'ttf')) {
            throw new RuntimeException('Local font has an invalid SFNT directory: ' . $url);
        }
        if (!function_exists('gzcompress')) {
            throw new RuntimeException('Local font compression requires PHP zlib: ' . $url);
        }
        $count = unpack('nvalue', substr($source, 4, 2))['value'];
        $tables = array(); $sfnt_size = 12 + 16 * $count;
        for ($i = 0; $i < $count; ++$i) {
            $record = unpack('a4tag/Nchecksum/Noffset/Nlength', substr($source, 12 + 16 * $i, 16));
            $tag = $record['tag'];
            $bytes = substr($source, $record['offset'], $record['length']);
            $checksum_bytes = 'head' === $tag ? substr_replace($bytes, "\0\0\0\0", 8, 4) : $bytes;
            if (isset($tables[$tag]) || $this->local_font_table_checksum($checksum_bytes) !== $record['checksum']) {
                throw new RuntimeException('Local font table checksum is invalid (' . $tag . '): ' . $url);
            }
            $tables[$tag] = array('record' => $record, 'bytes' => $bytes);
            $sfnt_size += ($record['length'] + 3) & ~3;
        }
        if ($this->local_font_table_checksum($source) !== 0xb1b0afba) {
            throw new RuntimeException('Local font checksum is invalid: ' . $url);
        }
        // Keep physical table order too, so SFNT reconstruction preserves checksums.
        uasort($tables, static fn($a, $b) => $a['record']['offset'] <=> $b['record']['offset']);
        $entries = array(); $body = ''; $offset = 44 + 20 * $count;
        foreach ($tables as $tag => $table) {
            $bytes = $table['bytes']; $record = $table['record'];
            $compressed = gzcompress($bytes, 9);
            if (false === $compressed) { throw new RuntimeException('Local font table compression failed: ' . $url); }
            if (strlen($compressed) >= strlen($bytes)) { $compressed = $bytes; }
            $length = strlen($compressed);
            $entries[$tag] = pack('a4NNNN', $tag, $offset, $length, strlen($bytes), $record['checksum']);
            $compressed .= str_repeat("\0", (4 - $length % 4) % 4);
            $body .= $compressed; $offset += strlen($compressed);
        }
        ksort($entries, SORT_STRING);
        return 'wOFF' . substr($source, 0, 4) . pack('NnnNnnNNNNN', $offset, $count, 0, $sfnt_size, 1, 0, 0, 0, 0, 0, 0)
            . implode('', $entries) . $body;
    }
}
