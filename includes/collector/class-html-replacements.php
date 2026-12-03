<?php
/** Extract original-byte replacements while reusing whole-document rewriters. */
if (!defined('ABSPATH')) { exit; }

class Ultra_Cache_HTML_Replacements
{
    public static function capture($original, callable $rewrite)
    {
        $positions = array(0 => true);
        $raw = array_fill_keys(array('script', 'style', 'textarea', 'title', 'iframe', 'noembed', 'noframes', 'noscript', 'template', 'xmp'), true);
        $container = '';
        foreach (ultracache_scan_raw_html_tags($original) as $tag) {
            if ('' !== $container) {
                if ($tag['closing'] && $container === $tag['name']) {
                    $positions[$tag['end']] = true; $container = '';
                }
                continue;
            }
            $positions[$tag['offset']] = true;
            // WordPress' full HTML parser rejects comments after BODY/HTML.
            // Keep synthetic boundaries inside the document; the existing
            // final-tail capture below still records every remaining byte.
            if ($tag['closing'] && in_array($tag['name'], array('body', 'html'), true)) { break; }
            if (!$tag['closing'] && isset($raw[$tag['name']])) { $container = $tag['name']; }
            else { $positions[$tag['end']] = true; }
        }
        ksort($positions, SORT_NUMERIC);
        $prefix = 'ultracache-piece-' . hash('sha256', $original) . '-';
        while (false !== strpos($original, $prefix)) { $prefix .= '-'; }
        $marked = ''; $cursor = 0; $markers = array();
        foreach ($positions as $offset => $unused) {
            $marker = '<!--' . $prefix . $offset . '-->';
            $marked .= substr($original, $cursor, $offset - $cursor) . $marker;
            $markers[$offset] = $marker; $cursor = $offset;
        }
        $marked .= substr($original, $cursor);
        $updated = $rewrite($marked);
        if (!is_string($updated)) { throw new RuntimeException('The subsystem did not return an HTML document.'); }
        $edits = array(); $html = ''; $source_cursor = 0; $result_cursor = 0;
        foreach ($markers as $offset => $marker) {
            $found = strpos($updated, $marker, $result_cursor);
            if (false === $found) { throw new RuntimeException('The subsystem lost an original HTML piece boundary.'); }
            $before = substr($original, $source_cursor, $offset - $source_cursor);
            $after = substr($updated, $result_cursor, $found - $result_cursor);
            self::append($before, $after, $source_cursor, $edits);
            $html .= $after; $source_cursor = $offset; $result_cursor = $found + strlen($marker);
        }
        $after = substr($updated, $result_cursor);
        self::append(substr($original, $source_cursor), $after, $source_cursor, $edits);
        return array('html' => $html . $after, 'replacements' => $edits);
    }

    private static function append($before, $after, $offset, array &$edits)
    {
        if ($before === $after) { return; }
        // Keep an unchanged inline-CSS attribute outside neighboring image
        // edits (e.g. src / style / srcset). Its CSS and CSP belong to Styles.
        // Use the same quote-skipping attribute grammar as final HTML rewrite;
        // attribute-looking text inside another quoted value is not an anchor.
        if (false !== stripos($before, 'style')
            && preg_match('~\A<[a-z][a-z0-9:_-]*(?=[\s/>])(?:"[^"]*"|\'[^\']*\'|[^\'">])*>\z~is', $before)
            && preg_match('~\A<[a-z][a-z0-9:_-]*(?=[\s/>])(?:"[^"]*"|\'[^\']*\'|[^\'">])*>\z~is', $after)) {
            $attribute = '~(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|\s+style\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~is';
            if (preg_match($attribute, $before, $left, PREG_OFFSET_CAPTURE)
                && preg_match($attribute, $after, $right, PREG_OFFSET_CAPTURE)
                && $left[0][0] === $right[0][0]) {
                self::append(substr($before, 0, $left[0][1]), substr($after, 0, $right[0][1]), $offset, $edits);
                $end = $left[0][1] + strlen($left[0][0]);
                self::append(substr($before, $end), substr($after, $right[0][1] + strlen($right[0][0])), $offset + $end, $edits);
                return;
            }
        }
        $prefix = 0; $shared = min(strlen($before), strlen($after));
        while ($prefix < $shared && $before[$prefix] === $after[$prefix]) { $prefix++; }
        $suffix = 0;
        while ($suffix < $shared - $prefix && $before[strlen($before) - $suffix - 1] === $after[strlen($after) - $suffix - 1]) { $suffix++; }
        $length = strlen($before) - $prefix - $suffix;
        $edits[] = array('offset' => $offset + $prefix, 'length' => $length,
            'sha256' => hash('sha256', substr($before, $prefix, $length)),
            'html' => substr($after, $prefix, strlen($after) - $prefix - $suffix));
    }
}
