<?php
/** Shared lexical CSS image references, including complete image-set options. */
if (!defined('ABSPATH')) { exit; }

/** Skip one CSS string/comment or balanced function without interpreting its contents. */
function ultracache_css_image_token_end($css, $start)
{
    $length = strlen($css);
    $quote = $css[$start] ?? '';
    if ('/' === $quote && '*' === ($css[$start + 1] ?? '')) {
        $end = strpos($css, '*/', $start + 2);
        return false === $end ? $length : $end + 2;
    }
    if ('"' === $quote || "'" === $quote) {
        for ($i = $start + 1; $i < $length; $i++) {
            if ('\\' === $css[$i]) { $i++; continue; }
            if ($quote === $css[$i]) { return $i + 1; }
        }
        return $length;
    }
    $depth = 1;
    for ($i = $start + 1; $i < $length; $i++) {
        if ('\\' === $css[$i]) { $i++; continue; }
        if ('"' === $css[$i] || "'" === $css[$i] || ('/' === $css[$i] && '*' === ($css[$i + 1] ?? ''))) { $i = ultracache_css_image_token_end($css, $i) - 1; continue; }
        if ('(' === $css[$i]) { $depth++; }
        if (')' === $css[$i] && 0 === --$depth) { return $i + 1; }
    }
    return $length;
}

/** Units are URL functions or complete image-set candidates, never displayed strings/comments. */
function ultracache_css_image_units($css, $candidates = false)
{
    $units = array(); $length = strlen($css);
    if ($candidates) {
        $start = 0;
        for ($i = 0; $i <= $length; $i++) {
            $char = $css[$i] ?? ',';
            if ('"' === $char || "'" === $char || '(' === $char || ('/' === $char && '*' === ($css[$i + 1] ?? ''))) { $i = ultracache_css_image_token_end($css, $i) - 1; continue; }
            if (',' !== $char) { continue; }
            $raw = substr($css, $start, $i - $start); $trimmed = ltrim($raw); $offset = $start + strlen($raw) - strlen($trimmed);
            // Comments are CSS whitespace before either candidate spelling.
            // Keep their original bytes outside the replacement span.
            while (0 === strpos($trimmed, '/*')) {
                $comment_end = strpos($trimmed, '*/', 2);
                if (false === $comment_end) { break; }
                $after_comment = substr($trimmed, $comment_end + 2);
                $next = ltrim($after_comment);
                $offset += $comment_end + 2 + strlen($after_comment) - strlen($next);
                $trimmed = $next;
            }
            $candidate = null;
            if (isset($trimmed[0]) && ('"' === $trimmed[0] || "'" === $trimmed[0])) {
                $end = ultracache_css_image_token_end($trimmed, 0);
                $candidate = array('valueStart' => 1, 'valueLength' => $end - 2, 'url' => substr($trimmed, 1, $end - 2));
            } else {
                $nested = ultracache_css_image_units($trimmed);
                if (!empty($nested) && 0 === $nested[0]['start']) { $candidate = $nested[0]; }
            }
            if ($candidate) { $candidate['start'] = $offset; $candidate['length'] = strlen(rtrim($trimmed)); $candidate['typed'] = true; $units[] = $candidate; }
            $start = $i + 1;
        }
        return $units;
    }
    // Let PCRE skip ordinary stylesheet bytes in C. Strings, comments and
    // escapes still own their complete spans before URL functions are read.
    $pattern = '~["\'\\\\]|/\*|(?<![a-z0-9_-])((?:-webkit-)?image-set|url)\s*\(~i';
    for ($i = 0; $i < $length; $i++) {
        if (!preg_match($pattern, $css, $token, PREG_OFFSET_CAPTURE, $i)) { break; }
        $i = $token[0][1];
        $char = $css[$i];
        if ('\\' === $char) { $i++; continue; }
        if ('"' === $char || "'" === $char || ('/' === $char && '*' === ($css[$i + 1] ?? ''))) { $i = ultracache_css_image_token_end($css, $i) - 1; continue; }
        $open = $i + strlen($token[0][0]) - 1; $end = ultracache_css_image_token_end($css, $open);
        if (')' !== ($css[$end - 1] ?? '')) { continue; }
        $inner = substr($css, $open + 1, $end - $open - 2);
        if ('url' !== strtolower($token[1][0])) {
            foreach (ultracache_css_image_units($inner, true) as $candidate) { $candidate['start'] += $open + 1; $units[] = $candidate; }
        } else {
            $value = trim($inner); $value_start = $open + 1 + strlen($inner) - strlen(ltrim($inner));
            if (strlen($value) >= 2 && in_array($value[0], array('"', "'"), true) && substr($value, -1) === $value[0]) { $value_start++; $value = substr($value, 1, -1); }
            $units[] = array('start' => $i, 'length' => $end - $i, 'valueStart' => $value_start - $i, 'valueLength' => strlen($value), 'url' => $value, 'typed' => false);
        }
        $i = $end - 1;
    }
    return $units;
}
