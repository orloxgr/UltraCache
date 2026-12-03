<?php
/** Incremental image-function boundaries over an already persistent CSS source. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Media_Replacement_Theme_CSS_Lexer_Trait
{
    private function normalize_media_replacement_theme_css_lexer($lexer)
    {
        $lexer = is_array($lexer) ? $lexer : array();
        $mode = (string) ($lexer['mode'] ?? 'code');
        $name = strtolower((string) ($lexer['name'] ?? ''));
        $names = array('url', 'image-set', '-webkit-image-set');
        $prefix = false;
        foreach ($names as $candidate) { if ('' !== $name && 0 === strpos($candidate, $name)) { $prefix = true; } }
        return array(
            'mode' => in_array($mode, array('code', 'slash', 'comment', 'string'), true) ? $mode : 'code',
            'quote' => in_array($lexer['quote'] ?? '', array('"', "'"), true) ? $lexer['quote'] : '',
            'escape' => !empty($lexer['escape']), 'star' => !empty($lexer['star']),
            'identifier' => !empty($lexer['identifier']),
            'name' => $prefix ? $name : '', 'space' => !empty($lexer['space']),
            'name_start' => max(0, (int) ($lexer['name_start'] ?? 0)),
            'function_start' => max(0, (int) ($lexer['function_start'] ?? 0)),
            'depth' => max(0, (int) ($lexer['depth'] ?? 0)),
        );
    }

    /** Return only complete functions. Opaque comments/strings need no carry. */
    private function advance_media_replacement_theme_css_lexer(array &$state, $chunk, $eof)
    {
        $chunk = (string) $chunk;
        $base = (int) $state['source_offset'] - strlen($chunk);
        if (empty($state['lexer'])) {
            // Old v3 cursors retain a suffix beginning at a lexical boundary.
            // Reinterpret that suffix once; future requests retain offsets only.
            $legacy = $this->decode_media_replacement_theme_css_stream_carry($state);
            $base -= strlen($legacy); $chunk = $legacy . $chunk;
            $state['source_emit_offset'] = $base;
        }
        $state['carry_b64'] = '';
        $lex = $this->normalize_media_replacement_theme_css_lexer($state['lexer'] ?? array());
        $length = strlen($chunk); $ranges = array(); $names = array('url', 'image-set', '-webkit-image-set');
        for ($i = 0; $i < $length;) {
            $char = $chunk[$i];
            if ('comment' === $lex['mode']) {
                if ($lex['star'] && '/' === $char) { $lex['mode'] = 'code'; $lex['star'] = false; $i++; continue; }
                $end = strpos($chunk, '*/', $i);
                if (false === $end) { $lex['star'] = '*' === $chunk[$length - 1]; break; }
                $i = $end + 2; $lex['mode'] = 'code'; $lex['star'] = false; continue;
            }
            if ('string' === $lex['mode']) {
                if ($lex['escape']) { $lex['escape'] = false; $i++; continue; }
                $i += strcspn($chunk, $lex['quote'] . '\\', $i);
                if ($i >= $length) { break; }
                if ('\\' === $chunk[$i]) { $lex['escape'] = true; $i++; continue; }
                $lex['mode'] = 'code'; $lex['quote'] = ''; $i++; continue;
            }
            if ('slash' === $lex['mode']) {
                $lex['mode'] = 'code';
                if ('*' === $char) { $lex['mode'] = 'comment'; $lex['star'] = false; $i++; continue; }
            }
            if ($lex['escape']) {
                $lex['escape'] = false;
                if (0 === $lex['depth']) { $lex['identifier'] = strspn($char, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-') > 0; }
                $i++; continue;
            }
            if ($lex['depth'] > 0) {
                if ('\\' === $char) { $lex['escape'] = true; }
                elseif ('"' === $char || "'" === $char) { $lex['mode'] = 'string'; $lex['quote'] = $char; }
                elseif ('/' === $char) { $lex['mode'] = 'slash'; }
                elseif ('(' === $char) { $lex['depth']++; }
                elseif (')' === $char && 0 === --$lex['depth']) { $ranges[] = array($lex['function_start'], $base + $i + 1); }
                $i++; continue;
            }
            $identifier = strspn($char, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-') > 0;
            if ('' !== $lex['name']) {
                if ($identifier && !$lex['space']) {
                    $name = $lex['name'] . strtolower($char); $prefix = false;
                    foreach ($names as $candidate) { if (0 === strpos($candidate, $name)) { $prefix = true; break; } }
                    $lex['name'] = $prefix ? $name : ''; $lex['identifier'] = true; $i++; continue;
                }
                if (strspn($char, " \t\n\r\f\v") && in_array($lex['name'], $names, true)) {
                    $lex['space'] = true; $lex['identifier'] = false; $i++; continue;
                }
                if ('(' === $char && in_array($lex['name'], $names, true)) {
                    $lex['function_start'] = $lex['name_start']; $lex['depth'] = 1;
                    $lex['name'] = ''; $lex['space'] = false; $lex['identifier'] = false; $i++; continue;
                }
                $lex['name'] = ''; $lex['space'] = false;
            }
            if ($identifier) {
                if (!$lex['identifier'] && in_array(strtolower($char), array('u', 'i', '-'), true)) {
                    $lex['name'] = strtolower($char); $lex['name_start'] = $base + $i;
                }
                $lex['identifier'] = true;
            } else {
                $lex['identifier'] = false;
                if ('\\' === $char) { $lex['escape'] = true; }
                elseif ('/' === $char) { $lex['mode'] = 'slash'; }
                elseif ('"' === $char || "'" === $char) { $lex['mode'] = 'string'; $lex['quote'] = $char; }
            }
            $i++;
        }
        $until = $state['source_offset'];
        if (!$eof) {
            if ($lex['depth'] > 0) { $until = $lex['function_start']; }
            elseif ('' !== $lex['name']) { $until = $lex['name_start']; }
        }
        $state['lexer'] = $lex;
        return array('ranges' => $ranges, 'until' => $until);
    }

    private function media_replacement_theme_css_stream_failure(array $state, $stage)
    {
        $message = sprintf(__('Theme CSS processing could not finish during %s. Retry the operation.', 'ultracache'), $stage);
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('media_replacement', 'theme_css_stream_failed', $message,
                    array('action' => $state['mode'], 'stage' => $stage, 'file' => $state['file_path']));
            }
        } catch (Throwable $error) { /* The original read/write failure remains authoritative. */ }
        return array('success' => false, 'message' => $message);
    }

    private function append_media_replacement_theme_css_stream_output(array &$state, $output)
    {
        if (false === $this->write_media_replacement_theme_css_stream_chunk($state['temp_path'], $state['output_offset'], $output, 'media_library_replacement_theme_css_output_stream')) { return false; }
        $state = $this->append_media_replacement_theme_css_output_checksum($state, $output, false);
        $state['output_offset'] += strlen($output);
        return true;
    }

    /** The source itself is the persistent spool; no SQL-sized CSS payload. */
    private function process_media_replacement_theme_css_lexical_chunk(array &$state, $chunk, $eof, $visitor = null)
    {
        $work = $this->advance_media_replacement_theme_css_lexer($state, $chunk, $eof);
        if (count($work['ranges']) > 1) {
            // Keep one native reference lookup/transform per read rather than
            // reloading the complete file registry separately for every URL.
            $last = $work['ranges'][count($work['ranges']) - 1];
            $work['ranges'] = array(array($work['ranges'][0][0], $last[1]));
        }
        $cursor = (int) $state['source_emit_offset'];
        foreach (array_merge($work['ranges'], array(array($work['until'], $work['until']))) as $range) {
            list($start, $end) = $range;
            if ('apply' === $state['mode']) {
                // Copy opaque input in fixed reads, including comments/strings
                // that span any number of earlier scanner requests.
                while ($cursor < $start) {
                    $length = min($start - $cursor, $this->get_media_replacement_theme_css_stream_chunk_size());
                    $read = $this->read_media_replacement_theme_css_stream_chunk($state['file_path'], $cursor, $length, 'media_library_replacement_theme_css_copy');
                    if (!is_array($read) || strlen($read['data']) !== $length) { return $this->media_replacement_theme_css_stream_failure($state, 'opaque_read'); }
                    if (!$this->append_media_replacement_theme_css_stream_output($state, $read['data'])) { return $this->media_replacement_theme_css_stream_failure($state, 'output_write'); }
                    $cursor += $length;
                }
            }
            $cursor = $start;
            if ($end === $start) { continue; }
            // A complete URL/image-set is the semantic replacement unit. Read
            // it once, rather than re-encoding/re-parsing its prefix per request.
            $read = $this->read_media_replacement_theme_css_stream_chunk($state['file_path'], $start, $end - $start, 'media_library_replacement_theme_css_unit');
            if (!is_array($read) || strlen($read['data']) !== $end - $start) { return $this->media_replacement_theme_css_stream_failure($state, 'unit_read'); }
            $unit = $read['data'];
            if (is_callable($visitor)) {
                $visited = $visitor($unit, $start, $end);
                if (is_array($visited) && empty($visited['success'])) { return $visited; }
            } elseif ('scan' === $state['mode']) {
                try {
                    $inserted = $this->insert_media_replacement_theme_css_stream_references($state['file_path'], $state['relative_path'], $unit);
                } catch (Throwable $error) {
                    return array('success' => false, 'code' => 'theme_css_reference_scan_failed', 'message' =>
                        $state['file_path'] . ' ' . $error->getMessage());
                }
                if (false === $inserted) {
                    global $wpdb;
                    return array('success' => false, 'code' => 'theme_css_reference_write_failed', 'message' =>
                        __('Theme CSS image reference could not be written:', 'ultracache') . ' ' . $state['file_path'] . ' ' . (string) $wpdb->last_error);
                }
                $state['inserted_refs'] += $inserted;
            } elseif ('apply' === $state['mode']) {
                $output = $this->transform_media_replacement_theme_css_segment($state['file_path'], $unit, $state);
                if (!$this->append_media_replacement_theme_css_stream_output($state, $output)) { return $this->media_replacement_theme_css_stream_failure($state, 'output_write'); }
            } elseif ('verify' === $state['mode']) { $this->inspect_media_replacement_theme_css_verify_segment($state['file_path'], $unit); }
            $cursor = $end;
        }
        $state['source_emit_offset'] = $cursor;
        return array('success' => true);
    }
}
