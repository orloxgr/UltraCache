<?php
/** Shared lexical JavaScript block boundaries; source is never executed. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_JS_Source_Block_Trait
{
    /**
     * Read one existing JavaScript object's or call's balanced source boundary.
     *
     * Shared by the existing jQuery alias/IIFE proof and Elementor event-map
     * inspection. The original conservative brace extractor remains unchanged
     * for the fixers that depend on it. This skips strings, comments,
     * and regex literals so regex quantifiers such as /x{1,3}/ cannot corrupt
     * brace depth. An optional code visitor sees only executable tokens (and
     * opening quotes), with their object depth, for own-property inspection.
     */
    private function runtime_js_scan_extract_js_brace_block_lexical($content, $open_brace_offset, $max_chars = 6000, $on_code = null)
    {
        $content = (string) $content;
        $length = strlen($content);
        $open_brace_offset = (int) $open_brace_offset;
        $opening = $content[$open_brace_offset] ?? '';
        if ($open_brace_offset < 0 || $open_brace_offset >= $length || !in_array($opening, array('{', '('), true)) {
            return '';
        }
        $closing = '(' === $opening ? ')' : '}';

        $limit = min($length, $open_brace_offset + max(128, (int) $max_chars));
        $depth = 1;
        $quote = '';
        $escape = false;
        $line_comment = false;
        $block_comment = false;
        $regex = false;
        $regex_class = false;
        $observe_code = is_callable($on_code);

        for ($i = $open_brace_offset + 1; $i < $limit; $i++) {
            $char = $content[$i];
            $next = ($i + 1 < $limit) ? $content[$i + 1] : '';

            if ($line_comment) {
                if ("\n" === $char || "\r" === $char) {
                    $line_comment = false;
                }
                continue;
            }

            if ($block_comment) {
                if ('*' === $char && '/' === $next) {
                    $block_comment = false;
                    $i++;
                }
                continue;
            }

            if ('' !== $quote) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ('\\' === $char) {
                    $escape = true;
                    continue;
                }
                if ($char === $quote) {
                    $quote = '';
                }
                continue;
            }

            if ($regex) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ('\\' === $char) {
                    $escape = true;
                    continue;
                }
                if ('[' === $char) {
                    $regex_class = true;
                    continue;
                }
                if (']' === $char && $regex_class) {
                    $regex_class = false;
                    continue;
                }
                if ('/' === $char && !$regex_class) {
                    $regex = false;
                    while ($i + 1 < $limit && preg_match('/[A-Za-z]/', $content[$i + 1])) {
                        $i++;
                    }
                }
                continue;
            }

            if (in_array($char, array("'", '"', '`'), true)) {
                if ($observe_code) {
                    $literal_end = $on_code($i, $depth);
                    if (is_int($literal_end) && $literal_end > $i && $literal_end < $limit) {
                        $i = $literal_end;
                        continue;
                    }
                }
                $quote = $char;
                continue;
            }

            if ('/' === $char && '/' === $next) {
                $line_comment = true;
                $i++;
                continue;
            }

            if ('/' === $char && '*' === $next) {
                $block_comment = true;
                $i++;
                continue;
            }

            if ('/' === $char && $this->runtime_js_scan_js_slash_starts_regex($content, $i, $open_brace_offset)) {
                $regex = true;
                $regex_class = false;
                $escape = false;
                continue;
            }

            if ($observe_code) { $on_code($i, $depth); }
            if ($opening === $char) {
                $depth++;
                continue;
            }

            if ($closing === $char) {
                $depth--;
                if (0 === $depth) {
                    return substr($content, $open_brace_offset, ($i - $open_brace_offset) + 1);
                }
            }
        }

        return '';
    }

    /**
     * Conservative JavaScript regex-literal discriminator for the additive
     * lexical brace fallback. Division remains the default when the preceding
     * token can end an expression.
     */
    private function runtime_js_scan_js_slash_starts_regex($content, $slash_offset, $floor_offset = 0)
    {
        $content = (string) $content;
        $slash_offset = (int) $slash_offset;
        $floor_offset = max(0, (int) $floor_offset);
        if ($slash_offset <= $floor_offset || '/' !== ($content[$slash_offset] ?? '')) {
            return true;
        }

        $i = $slash_offset - 1;
        while ($i >= $floor_offset && ctype_space($content[$i])) {
            $i--;
        }
        if ($i < $floor_offset) {
            return true;
        }

        $previous = $content[$i];
        if (false !== strpos('([{:;,=!?&|+-*%^~<>', $previous)) {
            return true;
        }
        if (')' === $previous || ']' === $previous || '}' === $previous
            || '"' === $previous || "'" === $previous || '`' === $previous
            || preg_match('/[A-Za-z0-9_$]/', $previous)) {
            $word_end = $i;
            while ($i >= $floor_offset && preg_match('/[A-Za-z_$]/', $content[$i])) {
                $i--;
            }
            $word = strtolower(substr($content, $i + 1, $word_end - $i));
            return in_array($word, array(
                'return', 'throw', 'case', 'delete', 'typeof', 'void', 'new',
                'in', 'of', 'instanceof', 'yield', 'await', 'else', 'do',
            ), true);
        }

        return false;
    }

}
