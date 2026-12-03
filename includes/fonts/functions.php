<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Conservative CSS minifier for generated UltraCache CSS assets.
 * Keeps CSS semantics intact; intended for generated/cache copies, not source files.
 */
function ultracache_css_minify_preserve_strings($css)
{
    $css = (string) $css;
    if ('' === $css) {
        return '';
    }

    // Protect lexical boundaries before reducing whitespace. Selector colons,
    // calc operators, escapes and custom-property values are not punctuation
    // that can be compacted independently of their grammar.
    $tokens = array();
    $prefix = '___ULTRACACHE_CSS_STRING_';
    while (false !== strpos($css, $prefix)) { $prefix .= '_'; }
    $prepared = '';
    $length = strlen($css); $cursor = 0; $statement_start = true;
    while ($cursor < $length) {
        $ch = $css[$cursor];
        if ('/' === $ch && $cursor + 1 < $length && '*' === $css[$cursor + 1]) {
            $end = strpos($css, '*/', $cursor + 2);
            // Replacing a comment with a space can introduce a descendant
            // combinator; removing it can join otherwise distinct tokens.
            $end = false === $end ? $length : $end + 2;
        } elseif ('"' === $ch || "'" === $ch) {
            $end = ultracache_css_quoted_string_end($css, $cursor, $length);
            $end = false === $end ? $length : $end;
            $statement_start = false;
        } elseif ('\\' === $ch) {
            $end = ultracache_css_escape_end($css, $cursor);
            $statement_start = false;
        } elseif ($statement_start && '--' === substr($css, $cursor, 2)) {
            $end = ultracache_css_value_end($css, $cursor);
            $statement_start = false;
        } elseif (('u' === $ch || 'U' === $ch) && 0 === strncasecmp(substr($css, $cursor, 4), 'url(', 4)
            && (0 === $cursor || !preg_match('/[a-zA-Z0-9_\\x80-\\xff-]/', $css[$cursor - 1]))) {
            $end = ultracache_css_value_end($css, $cursor, true);
            $statement_start = false;
        } else {
            $prepared .= $ch;
            if ('{' === $ch || ';' === $ch || '}' === $ch) { $statement_start = true; }
            elseif (!str_contains(" \t\r\n\f", $ch)) { $statement_start = false; }
            $cursor++;
            continue;
        }
        $key = $prefix . count($tokens) . '___';
        $tokens[$key] = substr($css, $cursor, $end - $cursor);
        $prepared .= $key;
        $cursor = $end;
    }

    $css = preg_replace('/[ \t\r\n\f]+/', ' ', $prepared);
    $css = preg_replace('/[ \t\r\n\f]*([{};])[ \t\r\n\f]*/', '$1', (string) $css);
    $css = preg_replace('/;}/', '}', (string) $css);
    $css = trim((string) $css, " \t\r\n\f");

    return strtr($css, $tokens);
}

/** Include a hex escape's terminator, separately from any following combinator. */
function ultracache_css_escape_end($css, $start)
{
    $length = strlen($css); $end = $start + 1;
    if ($end >= $length) { return $length; }
    if (str_contains('0123456789abcdefABCDEF', $css[$end])) {
        $digits = 0;
        while ($end < $length && $digits < 6 && str_contains('0123456789abcdefABCDEF', $css[$end])) { $end++; $digits++; }
        if ($end < $length && str_contains(" \t\r\n\f", $css[$end])) {
            if ("\r" === $css[$end] && "\n" === ($css[$end + 1] ?? '')) { $end++; }
            $end++;
        }
        return $end;
    }
    return min($length, $end + (("\r" === $css[$end] && "\n" === ($css[$end + 1] ?? '')) ? 2 : 1));
}

/** Preserve an opaque declaration value or url() token, including nested syntax. */
function ultracache_css_value_end($css, $start, $url = false)
{
    $length = strlen($css); $stack = array();
    for ($cursor = $start; $cursor < $length; $cursor++) {
        $ch = $css[$cursor];
        if ('\\' === $ch) { $cursor = ultracache_css_escape_end($css, $cursor) - 1; continue; }
        if ('"' === $ch || "'" === $ch) {
            $end = ultracache_css_quoted_string_end($css, $cursor, $length);
            if (false === $end) { return $length; }
            $cursor = $end - 1; continue;
        }
        if ('/' === $ch && '*' === ($css[$cursor + 1] ?? '')) {
            $end = strpos($css, '*/', $cursor + 2);
            if (false === $end) { return $length; }
            $cursor = $end + 1; continue;
        }
        if (!$stack && (';' === $ch || '}' === $ch)) { return $cursor; }
        if ('(' === $ch || '[' === $ch || '{' === $ch) { $stack[] = array('('=>')', '['=>']', '{'=>'}')[$ch]; }
        elseif (')' === $ch || ']' === $ch || '}' === $ch) {
            if (!$stack || array_pop($stack) !== $ch) { return $length; }
            if ($url && !$stack) { return $cursor + 1; }
        }
    }
    return $length;
}

/** Return the byte after a closing quote, honoring escapes and the caller's syntax boundary. */
function ultracache_css_quoted_string_end($text, $start, $limit = null)
{
    $limit = null === $limit ? strlen($text) : $limit;
    $quote = $text[$start];
    $cursor = $start + 1;
    while ($cursor < $limit) {
        // Literal runs (notably embedded WOFF data) contain no syntax to parse.
        $cursor += strcspn($text, $quote . '\\', $cursor, $limit - $cursor);
        if ($cursor >= $limit) { return false; }
        if ($text[$cursor] === $quote) { return $cursor + 1; }
        $cursor += $cursor + 1 < $limit ? 2 : 1;
    }
    return false;
}

/**
 * Scan CSS for complete @font-face blocks while respecting comments, strings,
 * escapes, and balanced braces. Malformed structural input is reported so
 * callers can leave third-party CSS unchanged.
 *
 * @return array{blocks:array<int,string>,ranges:array<int,array<string,int>>,malformed:bool,errorOffset:int}
 */
function ultracache_css_scan_font_face_blocks($css, $source_url = '')
{
    $scan = ultracache_css_scan_font_face_syntax($css);
    if (empty($scan['malformed'])) { return $scan; }

    static $reported = array();
    $css = (string) $css;
    $offset = (int) $scan['errorOffset'];
    $identity = '' !== (string) $source_url ? (string) $source_url : hash('sha256', $css);
    $key = 'font-css-incomplete|' . $identity . '|' . hash('sha256', substr($css, max(0, $offset)));
    if (isset($reported[$key])) { return $scan; }
    $message = sprintf('Incomplete CSS syntax at byte %d. %d complete @font-face rule(s) remain available; the incomplete portion is kept unchanged.', $offset, count($scan['ranges']));
    try {
        if (class_exists('Ultra_Cache_Error_History')) {
            $saved = Ultra_Cache_Error_History::record('font_css', 'incomplete_syntax', $message,
                array('url' => (string) $source_url, 'stage' => 'font-face-scan', 'source_identity' => hash('sha256', $css),
                    'detail' => json_encode(array('errorOffset' => $offset, 'completeFontFaces' => count($scan['ranges']))), 'severity' => 'warning'), array(), $key);
            if ($saved) { $reported[$key] = true; return $scan; }
            $scan['diagnosticError'] = Ultra_Cache_Error_History::get_record_error();
        } else { $scan['diagnosticError'] = 'Dashboard message storage is unavailable.'; }
    } catch (\Throwable $error) { $scan['diagnosticError'] = $error->getMessage(); }
    // A failed diagnostic write cannot cancel independent CSS transformations.
    // Do not remember failed delivery: a later scan can retry the real writer.
    try { error_log('UltraCache font CSS: ' . $message . ' Dashboard message delivery failed: ' . $scan['diagnosticError']); }
    catch (\Throwable $error) { /* The actual scan still exposes diagnosticError. */ }
    return $scan;
}

function ultracache_css_scan_font_face_syntax($css)
{
    $css = (string) $css;
    $result = array(
        'blocks' => array(),
        'ranges' => array(),
        'malformed' => false,
        'errorOffset' => -1,
    );

    if ('' === $css || false === stripos($css, '@font-face')) {
        return $result;
    }

    $len = strlen($css);
    $keyword = '@font-face';
    $keyword_len = strlen($keyword);
    $i = 0;

    while ($i < $len) {
        $i += strcspn($css, '/"\'\\@', $i, $len - $i);
        if ($i >= $len) { break; }
        $ch = $css[$i];

        if ('/' === $ch && $i + 1 < $len && '*' === $css[$i + 1]) {
            $comment_end = strpos($css, '*/', $i + 2);
            if (false === $comment_end) {
                $result['malformed'] = true;
                $result['errorOffset'] = $i;
                return $result;
            }
            $i = $comment_end + 2;
            continue;
        }

        if ('"' === $ch || "'" === $ch) {
            $quote_start = $i;
            $end = ultracache_css_quoted_string_end($css, $i, $len);
            if (false === $end) {
                $result['malformed'] = true;
                $result['errorOffset'] = $quote_start;
                return $result;
            }
            $i = $end;
            continue;
        }

        if ('\\' === $ch && $i + 1 < $len) {
            $i += 2;
            continue;
        }

        if ('@' !== $ch || 0 !== strncasecmp(substr($css, $i, $keyword_len), $keyword, $keyword_len)) {
            $i++;
            continue;
        }

        $previous = $i > 0 ? $css[$i - 1] : '';
        $after_index = $i + $keyword_len;
        $after = $after_index < $len ? $css[$after_index] : '';
        if (('' !== $previous && preg_match('/[A-Za-z0-9_\\-]/', $previous))
            || ('' !== $after && preg_match('/[A-Za-z0-9_\\-]/', $after))) {
            $i++;
            continue;
        }

        $cursor = $after_index;
        while ($cursor < $len) {
            if (preg_match('/\\s/', $css[$cursor])) {
                $cursor++;
                continue;
            }
            if ('/' === $css[$cursor] && $cursor + 1 < $len && '*' === $css[$cursor + 1]) {
                $comment_end = strpos($css, '*/', $cursor + 2);
                if (false === $comment_end) {
                    $result['malformed'] = true;
                    $result['errorOffset'] = $cursor;
                    return $result;
                }
                $cursor = $comment_end + 2;
                continue;
            }
            break;
        }

        if ($cursor >= $len || '{' !== $css[$cursor]) {
            $i++;
            continue;
        }

        $start = $i;
        $open_brace = $cursor;
        $depth = 0;
        $j = $open_brace;
        $end = null;
        while ($j < $len) {
            $j += strcspn($css, '/"\'\\{}', $j, $len - $j);
            if ($j >= $len) { break; }
            $block_ch = $css[$j];

            if ('/' === $block_ch && $j + 1 < $len && '*' === $css[$j + 1]) {
                $comment_end = strpos($css, '*/', $j + 2);
                if (false === $comment_end) {
                    $result['malformed'] = true;
                    $result['errorOffset'] = $j;
                    return $result;
                }
                $j = $comment_end + 2;
                continue;
            }

            if ('"' === $block_ch || "'" === $block_ch) {
                $quote_start = $j;
                $end_quote = ultracache_css_quoted_string_end($css, $j, $len);
                if (false === $end_quote) {
                    $result['malformed'] = true;
                    $result['errorOffset'] = $quote_start;
                    return $result;
                }
                $j = $end_quote;
                continue;
            }

            if ('\\' === $block_ch && $j + 1 < $len) {
                $j += 2;
                continue;
            }

            if ('{' === $block_ch) {
                $depth++;
                $j++;
                continue;
            }

            if ('}' === $block_ch) {
                $depth--;
                $j++;
                if (0 === $depth) {
                    $end = $j;
                    break;
                }
                if ($depth < 0) {
                    $result['malformed'] = true;
                    $result['errorOffset'] = $j - 1;
                    return $result;
                }
                continue;
            }

            $j++;
        }

        if (null === $end) {
            $result['malformed'] = true;
            $result['errorOffset'] = $start;
            return $result;
        }

        $block = substr($css, $start, $end - $start);
        $result['blocks'][] = $block;
        $result['ranges'][] = array(
            'start' => $start,
            'length' => $end - $start,
            'openBrace' => $open_brace,
            'closeBrace' => $end - 1,
        );
        $i = $end;
    }

    return $result;
}

/**
 * Rewrite complete @font-face blocks without reconstructing untouched CSS.
 * Complete rules remain independent of a later incomplete CSS tail.
 * Unparsed bytes are copied unchanged rather than reconstructed or repaired.
 */
function ultracache_css_rewrite_font_face_blocks($css, callable $callback, $source_url = '', $include_scopes = false)
{
    $css = (string) $css;
    $scan = ultracache_css_scan_font_face_blocks($css, $source_url);
    if (empty($scan['ranges'])) {
        return $css;
    }
    $scopes = $include_scopes ? ultracache_css_font_face_scopes($css, $scan['ranges']) : array();

    $output = '';
    $cursor = 0;
    $changed = false;
    foreach ($scan['ranges'] as $index => $range) {
        $start = (int) $range['start'];
        $length = (int) $range['length'];
        $block = substr($css, $start, $length);
        if ($include_scopes) { $range['scopes'] = $scopes[$index] ?? array(); }
        $replacement = $callback($block, (int) $index, $range);
        if (!is_string($replacement)) {
            $replacement = $block;
        }
        $output .= substr($css, $cursor, $start - $cursor) . $replacement;
        $cursor = $start + $length;
        if ($replacement !== $block) {
            $changed = true;
        }
    }
    $output .= substr($css, $cursor);

    return $changed ? $output : $css;
}

/** Retain the actual enclosing rule headers for font ranges in one source pass. */
function ultracache_css_font_face_scopes($css, array $ranges)
{
    $length = strlen($css); $at = 0; $boundary = 0; $next = 0;
    $parentheses = 0; $brackets = 0; $stack = array(); $result = array();
    while ($at < $length && isset($ranges[$next])) {
        $at += strcspn($css, '/"\'\\{};()[]', $at, $length - $at);
        if ($at >= (int) $ranges[$next]['start']) {
            $result[$next] = $stack;
            $at = (int) $ranges[$next]['start'] + (int) $ranges[$next]['length'];
            $boundary = $at; $next++; continue;
        }
        if ($at >= $length) { break; }
        $char = $css[$at];
        if ('/' === $char && '*' === ($css[$at + 1] ?? '')) {
            $end = strpos($css, '*/', $at + 2);
            if (false === $end) { break; }
            $at = $end + 2; continue;
        }
        if ('"' === $char || "'" === $char) {
            $end = ultracache_css_quoted_string_end($css, $at, $length);
            if (false === $end) { break; }
            $at = $end; continue;
        }
        if ('\\' === $char) { $at += 2; continue; }
        if ('(' === $char) { $parentheses++; }
        elseif (')' === $char) { $parentheses = max(0, $parentheses - 1); }
        elseif (0 === $parentheses) {
            if ('[' === $char) { $brackets++; }
            elseif (']' === $char) { $brackets = max(0, $brackets - 1); }
            elseif (0 === $brackets) {
                if ('{' === $char) {
                    $stack[] = array('header' => substr($css, $boundary, $at - $boundary), 'start' => $at);
                    $boundary = $at + 1;
                } elseif ('}' === $char) {
                    array_pop($stack); $boundary = $at + 1;
                } elseif (';' === $char) { $boundary = $at + 1; }
            }
        }
        $at++;
    }
    return $result;
}

/** The producer's inactive group is an activation instruction, not an origin approval. */
function ultracache_css_is_font_delay_scope($header)
{
    return 1 === preg_match('/^@media\s+ultracache-delayed-fonts\s*,\s*\(\s*scripting\s*:\s*none\s*\)\s*$/i',
        trim(ultracache_css_strip_comments_preserve_strings((string) $header)));
}

/** Retain complete ordinary CSS if its readable font-delay source really fails. */
function ultracache_css_activate_prepared_font_groups($css)
{
    $scan = ultracache_css_scan_font_face_blocks($css);
    $edits = array();
    foreach (ultracache_css_font_face_scopes($css, $scan['ranges']) as $scopes) {
        foreach ($scopes as $scope) {
            if (!ultracache_css_is_font_delay_scope($scope['header'])) { continue; }
            $edits[$scope['start']] = array('at' => $scope['start'] - strlen($scope['header']), 'length' => strlen($scope['header']));
        }
    }
    krsort($edits, SORT_NUMERIC);
    foreach ($edits as $edit) { $css = substr_replace($css, "\n@media all ", $edit['at'], $edit['length']); }
    return $css;
}

/** Keep shared ancestors shared, including anonymous layers, in an extracted stream. */
function ultracache_css_join_scoped_blocks(array $blocks)
{
    $output = ''; $open = array();
    foreach ($blocks as $block) {
        $scopes = $block['scopes']; $common = 0;
        while (isset($open[$common], $scopes[$common]) && $open[$common]['start'] === $scopes[$common]['start']) { $common++; }
        $output .= str_repeat("}\n", count($open) - $common);
        foreach (array_slice($scopes, $common) as $scope) { $output .= $scope['header'] . "{\n"; }
        $output .= $block['css'] . "\n"; $open = $scopes;
    }
    return $output . str_repeat("}\n", count($open));
}

/**
 * Remove CSS comments while preserving quoted strings and escapes.
 */
function ultracache_css_strip_comments_preserve_strings($css)
{
    $css = (string) $css;
    $len = strlen($css);
    $out = '';
    $i = 0;
    while ($i < $len) {
        $end = $i + strcspn($css, '/"\'', $i, $len - $i);
        if ($end > $i) {
            $out .= substr($css, $i, $end - $i);
            $i = $end;
            if ($i >= $len) { break; }
        }
        $ch = $css[$i];
        if ('/' === $ch && $i + 1 < $len && '*' === $css[$i + 1]) {
            $end = strpos($css, '*/', $i + 2);
            if (false === $end) {
                return $css;
            }
            $i = $end + 2;
            continue;
        }
        if ('"' === $ch || "'" === $ch) {
            $end = ultracache_css_quoted_string_end($css, $i, $len);
            if (false === $end) { return $out . substr($css, $i); }
            $out .= substr($css, $i, $end - $i);
            $i = $end;
            continue;
        }
        $out .= $ch;
        $i++;
    }
    return $out;
}

/**
 * Parse top-level declarations inside one complete @font-face block.
 *
 * @return array{declarations:array<int,array<string,mixed>>,malformed:bool,closeBrace:int}
 */
function ultracache_font_css_scan_declarations($block)
{
    $block = (string) $block;
    $scan = ultracache_css_scan_font_face_blocks($block);
    if (!empty($scan['malformed']) || 1 !== count($scan['ranges']) || 0 !== (int) $scan['ranges'][0]['start'] || strlen($block) !== (int) $scan['ranges'][0]['length']) {
        return array('declarations' => array(), 'malformed' => true, 'closeBrace' => -1);
    }

    $open = (int) $scan['ranges'][0]['openBrace'];
    $close = (int) $scan['ranges'][0]['closeBrace'];
    $declarations = array();
    $segment_start = $open + 1;
    $colon = null;
    $paren_depth = 0;
    $bracket_depth = 0;
    $i = $segment_start;

    $consume_segment = static function ($segment_end, $has_semicolon) use (&$declarations, &$colon, &$segment_start, $block) {
        $raw = substr($block, $segment_start, $segment_end - $segment_start);
        $plain = trim(ultracache_css_strip_comments_preserve_strings($raw));
        if ('' === $plain) {
            $segment_start = $segment_end + ($has_semicolon ? 1 : 0);
            $colon = null;
            return true;
        }
        if (null === $colon || $colon < $segment_start || $colon >= $segment_end) {
            return false;
        }
        $property_raw = substr($block, $segment_start, $colon - $segment_start);
        $property = strtolower(trim(ultracache_css_strip_comments_preserve_strings($property_raw)));
        if (!preg_match('/^-?[A-Za-z_][A-Za-z0-9_\\-]*$/', $property)) {
            return false;
        }
        $value_start = $colon + 1;
        $value_end = $segment_end;
        while ($value_start < $value_end && preg_match('/\\s/', $block[$value_start])) {
            $value_start++;
        }
        while ($value_end > $value_start && preg_match('/\\s/', $block[$value_end - 1])) {
            $value_end--;
        }
        $declarations[] = array(
            'property' => $property,
            'start' => $segment_start,
            'end' => $segment_end + ($has_semicolon ? 1 : 0),
            'valueStart' => $value_start,
            'valueEnd' => $value_end,
            'hasSemicolon' => (bool) $has_semicolon,
        );
        $segment_start = $segment_end + ($has_semicolon ? 1 : 0);
        $colon = null;
        return true;
    };

    while ($i < $close) {
        $i += strcspn($block, '/"\'\\()[]:;{}', $i, $close - $i);
        if ($i >= $close) { break; }
        $ch = $block[$i];
        if ('/' === $ch && $i + 1 < $close && '*' === $block[$i + 1]) {
            $end = strpos($block, '*/', $i + 2);
            if (false === $end || $end >= $close) {
                return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
            }
            $i = $end + 2;
            continue;
        }
        if ('"' === $ch || "'" === $ch) {
            $end = ultracache_css_quoted_string_end($block, $i, $close);
            if (false === $end) {
                return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
            }
            $i = $end;
            continue;
        }
        if ('\\' === $ch && $i + 1 < $close) {
            $i += 2;
            continue;
        }
        if ('(' === $ch) {
            $paren_depth++;
            $i++;
            continue;
        }
        if (')' === $ch) {
            if (0 === $paren_depth) {
                return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
            }
            $paren_depth--;
            $i++;
            continue;
        }
        if ('[' === $ch) {
            $bracket_depth++;
            $i++;
            continue;
        }
        if (']' === $ch) {
            if (0 === $bracket_depth) {
                return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
            }
            $bracket_depth--;
            $i++;
            continue;
        }
        if (0 === $paren_depth && 0 === $bracket_depth) {
            if (':' === $ch) {
                if (null !== $colon) {
                    return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
                }
                $colon = $i;
                $i++;
                continue;
            }
            if (';' === $ch) {
                if (!$consume_segment($i, true)) {
                    return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
                }
                $i++;
                continue;
            }
            if ('{' === $ch || '}' === $ch) {
                return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
            }
        }
        $i++;
    }

    if (0 !== $paren_depth || 0 !== $bracket_depth || !$consume_segment($close, false)) {
        return array('declarations' => array(), 'malformed' => true, 'closeBrace' => $close);
    }

    return array('declarations' => $declarations, 'malformed' => false, 'closeBrace' => $close);
}

function ultracache_font_css_find_declaration($block, $property, $scan = null)
{
    $property = strtolower(trim((string) $property));
    $scan = null === $scan ? ultracache_font_css_scan_declarations($block) : $scan;
    if (!empty($scan['malformed'])) {
        return array();
    }
    foreach ($scan['declarations'] as $declaration) {
        if ($property === (string) $declaration['property']) {
            return $declaration;
        }
    }
    return array();
}

function ultracache_font_css_extract_declaration($block, $property, $scan = null)
{
    $declaration = ultracache_font_css_find_declaration((string) $block, (string) $property, $scan);
    if (empty($declaration)) {
        return '';
    }
    $value = substr((string) $block, (int) $declaration['valueStart'], (int) $declaration['valueEnd'] - (int) $declaration['valueStart']);
    return trim(ultracache_css_strip_comments_preserve_strings($value));
}

function ultracache_font_css_replace_declaration_value($block, $property, $value, $scan = null)
{
    $block = (string) $block;
    $declaration = ultracache_font_css_find_declaration($block, $property, $scan);
    if (empty($declaration)) {
        return $block;
    }
    $start = (int) $declaration['valueStart'];
    $length = (int) $declaration['valueEnd'] - $start;
    return substr_replace($block, (string) $value, $start, $length);
}

function ultracache_font_css_append_declaration($block, $declaration, $scan = null)
{
    $block = (string) $block;
    $scan = null === $scan ? ultracache_font_css_scan_declarations($block) : $scan;
    if (!empty($scan['malformed']) || (int) $scan['closeBrace'] < 0) {
        return $block;
    }

    $close = (int) $scan['closeBrace'];
    $before = substr($block, 0, $close);
    $trimmed = rtrim($before);
    $trailing = substr($before, strlen($trimmed));
    $declarations = isset($scan['declarations']) && is_array($scan['declarations']) ? $scan['declarations'] : array();
    $separator = '';
    if (!empty($declarations)) {
        $last_declaration = $declarations[count($declarations) - 1];
        $separator = !empty($last_declaration['hasSemicolon']) ? '' : ';';
    }
    $prefix = false !== strpos($block, "\n") ? "\n  " : '';

    return $trimmed . $separator . $prefix . trim((string) $declaration) . $trailing . substr($block, $close);
}

function ultracache_font_css_split_src_items($src)
{
    $items = array();
    $current = '';
    $depth = 0;
    $quote = '';
    $len = strlen((string) $src);
    for ($i = 0; $i < $len; $i++) {
        $ch = $src[$i];
        if ('' !== $quote) {
            $current .= $ch;
            if ('\\' === $ch && $i + 1 < $len) {
                $i++;
                $current .= $src[$i];
                continue;
            }
            if ($ch === $quote) {
                $quote = '';
            }
            continue;
        }
        if ('"' === $ch || "'" === $ch) {
            $quote = $ch;
            $current .= $ch;
            continue;
        }
        if ('(' === $ch) {
            $depth++;
            $current .= $ch;
            continue;
        }
        if (')' === $ch) {
            $depth = max(0, $depth - 1);
            $current .= $ch;
            continue;
        }
        if (',' === $ch && 0 === $depth) {
            $trimmed = trim($current);
            if ('' !== $trimmed) {
                $items[] = $trimmed;
            }
            $current = '';
            continue;
        }
        $current .= $ch;
    }
    $trimmed = trim($current);
    if ('' !== $trimmed) {
        $items[] = $trimmed;
    }
    return $items;
}

function ultracache_optimize_font_face_block($block, array &$stats)
{
    foreach (array('fontDisplayAdded', 'duplicateSrcRemoved', 'ttfSourcesRemoved', 'fontFaceBlocksChanged') as $key) {
        if (!isset($stats[$key])) {
            $stats[$key] = 0;
        }
    }

    $block = (string) $block;
    $original = $block;
    $declaration_scan = ultracache_font_css_scan_declarations($block);
    if (!empty($declaration_scan['malformed'])) {
        return $block;
    }

    $display = ultracache_font_css_find_declaration($block, 'font-display');
    if (empty($display)) {
        $updated = ultracache_font_css_append_declaration($block, 'font-display:swap;');
        if ($updated !== $block) {
            $block = $updated;
            $stats['fontDisplayAdded']++;
        }
    }

    $src = ultracache_font_css_extract_declaration($block, 'src');
    if ('' !== $src) {
        $items = ultracache_font_css_split_src_items($src);
        if (!empty($items)) {
            $seen = array();
            $kept = array();
            foreach ($items as $item) {
                $item = trim((string) $item);
                if ('' === $item) {
                    continue;
                }

                // Font names, URL paths and data bytes inside strings can differ
                // by case or whitespace. Deduplicate identical source entries.
                $item_key = $item;
                if (isset($seen[$item_key])) {
                    $stats['duplicateSrcRemoved']++;
                    continue;
                }

                $seen[$item_key] = true;
                $kept[] = $item;
            }

            if (!empty($kept)) {
                $block = ultracache_font_css_replace_declaration_value($block, 'src', implode(',', $kept));
            }
        }
    }

    $minified = ultracache_css_minify_preserve_strings($block);
    if ('' !== $minified) {
        $block = $minified;
    }

    if ($block !== $original) {
        $stats['fontFaceBlocksChanged']++;
    }

    return $block;
}

/**
 * Extract top-level @font-face blocks and report whether meaningful non-font CSS remains.
 * The caller preserves mixed layout CSS in /optimized-css/; /font-css/ is font-only.
 */
function ultracache_extract_font_face_blocks_from_css($css, $source_url = '')
{
    $css = (string) $css;
    $scan = ultracache_css_scan_font_face_blocks($css, $source_url);

    $blocks = isset($scan['blocks']) && is_array($scan['blocks']) ? $scan['blocks'] : array();
    $remaining = $css;
    foreach (array_reverse((array) $scan['ranges']) as $range) {
        $start = (int) $range['start'];
        $length = (int) $range['length'];
        $remaining = substr($remaining, 0, $start) . str_repeat(' ', $length) . substr($remaining, $start + $length);
    }

    $non_font = preg_replace('#/\*(?!\!)[\s\S]*?\*/#', '', $remaining);
    if (!is_string($non_font)) {
        $non_font = $remaining;
    }
    $non_font = preg_replace('/@charset\s+[^;]+;/i', '', $non_font);
    $non_font = preg_replace('/@import\s+[^;]+;/i', '', (string) $non_font);
    if (!is_string($non_font)) {
        $non_font = $remaining;
    }
    $non_font_trimmed = trim($non_font);

    return array(
        'blocks' => $blocks,
        'remaining' => $remaining,
        'nonFontBytes' => strlen($non_font_trimmed),
        'hasNonFontCss' => '' !== $non_font_trimmed,
        'malformed' => !empty($scan['malformed']),
    );
}

/**
 * Optimize generated local font CSS copies.
 *
 * Rewrite font blocks in place so layout rules, conditional scopes, imports and
 * source order remain intact. The caller chooses the generated asset bucket.
 *
 * @return array{css:string,stats:array}
 */
function ultracache_optimize_generated_font_css($css, $source_url = '')
{
    $css = (string) $css;
    $stats = array(
        'sourceUrl' => (string) $source_url,
        'beforeBytes' => strlen($css),
        'afterBytes' => strlen($css),
        'fontFaceBlocksBefore' => 0,
        'fontFaceBlocksAfter' => 0,
        'fontFaceBlocksRemoved' => 0,
        'fontFaceBlocksChanged' => 0,
        'duplicateSrcRemoved' => 0,
        'ttfSourcesRemoved' => 0,
        'fontDisplayAdded' => 0,
        'minifyBytesSaved' => 0,
        'fontFaceOnlyExtraction' => false,
        'nonFontCssDetected' => false,
        'nonFontCssBytes' => 0,
        'skippedNonFontSource' => false,
    );

    if ('' === $css) {
        $stats['afterBytes'] = 0;
        return array('css' => '', 'stats' => $stats);
    }

    $extracted = ultracache_extract_font_face_blocks_from_css($css, $source_url);
    $blocks = isset($extracted['blocks']) && is_array($extracted['blocks']) ? $extracted['blocks'] : array();
    $stats['fontFaceBlocksBefore'] = count($blocks);
    $stats['nonFontCssBytes'] = max(0, (int) ($extracted['nonFontBytes'] ?? 0));
    $stats['nonFontCssDetected'] = !empty($extracted['hasNonFontCss']);

    if (empty($blocks)) {
        return array('css' => $css, 'stats' => $stats);
    }

    $optimized = ultracache_css_rewrite_font_face_blocks($css, static function ($block) use (&$stats) {
        return ultracache_optimize_font_face_block($block, $stats);
    }, $source_url);
    // Identical faces in different scopes/positions still participate in the
    // cascade. Do not flatten or globally deduplicate them.
    $stats['fontFaceBlocksAfter'] = count($blocks);
    $stats['afterBytes'] = strlen((string) $optimized);
    $stats['minifyBytesSaved'] = max(0, (int) $stats['beforeBytes'] - (int) $stats['afterBytes']);

    return array('css' => (string) $optimized, 'stats' => $stats);
}

function ultracache_css_import_trivia_end($css, $cursor, $length)
{
    while ($cursor < $length) {
        $cursor += strspn($css, " \t\r\n\f", $cursor, $length - $cursor);
        if (substr($css, $cursor, 2) !== '/*') { break; }
        $end = strpos($css, '*/', $cursor + 2);
        if (false === $end) { return $length; }
        $cursor = $end + 2;
    }
    return $cursor;
}

function ultracache_css_import_decode_url($raw)
{
    if (false === strpos($raw, '\\')) { return $raw; }
    return preg_replace_callback('~\\\\(?:([a-f0-9]{1,6})(?:\r\n|[ \t\r\n\f])?|(\r\n|[\r\n\f])|(.))~is', static function ($escape) {
        if (isset($escape[1]) && '' !== $escape[1]) {
            $point = hexdec($escape[1]);
            if (!$point || $point > 0x10ffff || ($point >= 0xd800 && $point <= 0xdfff)) { $point = 0xfffd; }
            return html_entity_decode('&#' . $point . ';', ENT_QUOTES, 'UTF-8');
        }
        return $escape[3] ?? '';
    }, $raw);
}

/** Locate only import URL tokens; long strings/comments use native byte searches. */
function ultracache_css_imports($css)
{
    if (false === stripos($css, '@import')) { return array(); }
    $imports = array(); $length = strlen($css); $cursor = 0;
    while ($cursor < $length) {
        $cursor += strcspn($css, '/"\'\\@', $cursor, $length - $cursor);
        if ($cursor >= $length) { break; }
        $ch = $css[$cursor];
        if (substr($css, $cursor, 2) === '/*') {
            $end = strpos($css, '*/', $cursor + 2);
            if (false === $end) { break; }
            $cursor = $end + 2; continue;
        }
        if ('"' === $ch || "'" === $ch) {
            $end = ultracache_css_quoted_string_end($css, $cursor, $length);
            if (false === $end) { break; }
            $cursor = $end; continue;
        }
        if ('\\' === $ch) { $cursor += 2; continue; }
        if ('@' !== $ch || strcasecmp(substr($css, $cursor, 7), '@import') !== 0) { $cursor++; continue; }
        $after = $cursor + 7; $cursor = $after;
        $start = ultracache_css_import_trivia_end($css, $after, $length);
        if ($start >= $length || ($start === $after && '"' !== $css[$start] && "'" !== $css[$start])) { continue; }
        $function = strcasecmp(substr($css, $start, 4), 'url(') === 0;
        if ($function) { $start = ultracache_css_import_trivia_end($css, $start + 4, $length); }
        if ($start >= $length) { break; }
        $quote = $css[$start]; $quoted = '"' === $quote || "'" === $quote;
        if ($quoted) {
            $end = ultracache_css_quoted_string_end($css, $start, $length);
            if (false === $end) { break; }
            $raw = substr($css, $start + 1, $end - $start - 2);
            $valid = true; $scan = 0; $raw_length = strlen($raw);
            while ($scan < $raw_length) {
                $scan += strcspn($raw, "\\\r\n\f", $scan, $raw_length - $scan);
                if ($scan >= $raw_length) { break; }
                if ('\\' !== $raw[$scan]) { $valid = false; break; }
                $scan += substr($raw, $scan + 1, 2) === "\r\n" ? 3 : 2;
            }
            if (!$valid) { $cursor = $end; continue; }
        } elseif ($function) {
            $end = $start; $valid = true;
            while ($end < $length) {
                $byte = $css[$end];
                if (')' === $byte || false !== strpos(" \t\r\n\f", $byte)) { break; }
                if ('"' === $byte || "'" === $byte || '(' === $byte) { $valid = false; break; }
                if ('\\' === $byte) {
                    $end++;
                    if ($end >= $length || false !== strpos("\r\n\f", $css[$end])) { $valid = false; break; }
                    $hex = 0;
                    while ($end < $length && $hex < 6 && ctype_xdigit($css[$end])) { $end++; $hex++; }
                    if ($hex && $end < $length && false !== strpos(" \t\r\n\f", $css[$end])) {
                        if (substr($css, $end, 2) === "\r\n") { $end++; }
                        $end++;
                    } elseif (!$hex) { $end++; }
                } else { $end++; }
            }
            if (!$valid) { $cursor = $end + 1; continue; }
            $raw = substr($css, $start, $end - $start);
        } else { continue; }
        if ($function) {
            $close = ultracache_css_import_trivia_end($css, $end, $length);
            if ($close >= $length || ')' !== $css[$close]) { $cursor = $end; continue; }
            $cursor = $close + 1;
        } else { $cursor = $end; }
        $decoded = ultracache_css_import_decode_url($raw);
        $url = $decoded;
        $imports[] = array('start' => $start, 'length' => $end - $start, 'url' => $url);
    }
    return $imports;
}
