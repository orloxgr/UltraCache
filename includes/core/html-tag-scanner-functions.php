<?php
/**
 * Dependency-free raw HTML opening-tag scanner helpers.
 *
 * These helpers preserve original bytes and byte offsets. They do not build an
 * HTML tree, but they skip comments, quoted attributes and raw/inert container
 * contents so tag-looking text is not treated as a live document element.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Balanced inert template subtree, including raw-text and commented content. */
function ultracache_html_inert_template_pattern()
{
    return <<<'UC_TEMPLATE_PATTERN'
(?<uc_template><template(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*>
    (?:
        <!--.*?(?:-->|\z)
        |<(?<uc_template_raw>script|style|textarea|title|xmp|iframe|noembed|noframes)(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*>.*?(?:</\k<uc_template_raw>(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*>|\z)
        |(?&uc_template)
        |[^<]++
        |<(?!/?template(?=[\s/>]))
    )*
    (?:(?<uc_template_close></template(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*>)|\z)
)
UC_TEMPLATE_PATTERN;
}

/**
 * Find a SCRIPT end tag using HTML script-data escape transitions.
 * SCRIPT-looking text inside a legacy <!-- wrapper can enter double-escaped
 * data, where the first </script> returns to escaped data rather than closing.
 * @see https://html.spec.whatwg.org/multipage/parsing.html#script-data-state
 */
function ultracache_html_script_end_tag($html, $offset, $end_offset)
{
    $state = 'data';
    while ($offset < $end_offset && preg_match('~<!--|-->|</?script(?=[\x09\x0A\x0C\x0D />])~i', $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
        $token = strtolower($match[0][0]);
        $start = $match[0][1];
        if ($start + strlen($token) > $end_offset) { return false; }
        $offset = $start + strlen($token);
        if ('<!--' === $token) {
            if ('data' === $state) { $state = 'escaped'; }
            // The opening dashes also participate in <!--> / <!---> endings.
            $offset = $start + 2;
        } elseif ('-->' === $token) {
            $state = 'data';
        } elseif ('<script' === $token) {
            if ('escaped' === $state) { $state = 'double-escaped'; }
        } elseif ('double-escaped' === $state) {
            $state = 'escaped';
        } else {
            if (!preg_match('~\G</script(?=[\x09\x0A\x0C\x0D />])(?:"[^"]*"|\'[^\']*\'|[^\'">])*>~i', $html, $closing, PREG_OFFSET_CAPTURE, $start)) { return false; }
            return $start + strlen($closing[0][0]) <= $end_offset ? $closing : false;
        }
    }
    return false;
}

if (!function_exists('ultracache_scan_raw_html_tags')) {
    /**
     * Scan raw HTML tags while respecting quoted attributes and raw/inert containers.
     *
     * @param string        $html          Source HTML.
     * @param array<string> $allowed_names Optional case-insensitive tag allowlist.
     * @param int           $start_offset  Inclusive byte offset.
     * @param int|null      $end_offset    Exclusive byte offset.
     * @param int           $maximum_tags  Maximum returned tags, or zero for no explicit limit.
     * @return array<int,array{name:string,raw:string,offset:int,end:int,closing:bool,self_closing:bool}>
     */
    function ultracache_scan_raw_html_tags($html, array $allowed_names = array(), $start_offset = 0, $end_offset = null, $maximum_tags = 0)
    {
        if (!is_string($html) || '' === $html) {
            return array();
        }

        $length = strlen($html);
        $start_offset = max(0, min($length, (int) $start_offset));
        $end_offset = null === $end_offset ? $length : max($start_offset, min($length, (int) $end_offset));
        $maximum_tags = max(0, (int) $maximum_tags);

        $allowed = array();
        foreach ($allowed_names as $allowed_name) {
            $allowed_name = strtolower(trim((string) $allowed_name));
            if ('' !== $allowed_name && preg_match('/^[a-z][a-z0-9:_-]*$/', $allowed_name)) {
                $allowed[$allowed_name] = true;
            }
        }

        $raw_containers = array(
            'script'   => true,
            'style'    => true,
            'textarea' => true,
            'title'    => true,
            'template' => true,
            'noscript' => true,
            'xmp' => true,
            'iframe' => true,
            'noembed' => true,
            'noframes' => true,
        );

        $tags = array();
        // Establish lexical context before returning a requested sub-range.
        $offset = 0;
        while ($offset < $end_offset) {
            $tag_start = strpos($html, '<', $offset);
            if (false === $tag_start || $tag_start >= $end_offset) {
                break;
            }

            if (0 === substr_compare($html, '<!--', $tag_start, 4)) {
                $comment_end = strpos($html, '-->', $tag_start + 4);
                if (false === $comment_end || $comment_end >= $end_offset) {
                    break;
                }
                $offset = $comment_end + 3;
                continue;
            }

            if (0 === substr_compare($html, '<![CDATA[', $tag_start, 9)) {
                $cdata_end = strpos($html, ']]>', $tag_start + 9);
                if (false === $cdata_end || $cdata_end >= $end_offset) {
                    break;
                }
                $offset = $cdata_end + 3;
                continue;
            }

            $cursor = $tag_start + 1;
            if ($cursor >= $end_offset) {
                break;
            }
            if ('!' === $html[$cursor] || '?' === $html[$cursor]) {
                $declaration_end = strpos($html, '>', $cursor + 1);
                if (false === $declaration_end || $declaration_end >= $end_offset) {
                    break;
                }
                $offset = $declaration_end + 1;
                continue;
            }

            $closing = false;
            if ('/' === $html[$cursor]) {
                $closing = true;
                ++$cursor;
            }
            if ($cursor >= $end_offset || !preg_match('/[A-Za-z]/', $html[$cursor])) {
                $offset = $tag_start + 1;
                continue;
            }

            $name_start = $cursor;
            $cursor += strspn($html, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789:_-', $cursor, $end_offset - $cursor);
            $name = strtolower(substr($html, $name_start, $cursor - $name_start));
            if ('' === $name || ($cursor < $end_offset && false === strpos(" \t\r\n\f/>", $html[$cursor]))) {
                $offset = $tag_start + 1;
                continue;
            }

            $tag_end = -1;
            while ($cursor < $end_offset) {
                // Skip ordinary attribute bytes in C; only quotes and the tag
                // delimiter require a state transition. A quoted > is data.
                $cursor += strcspn($html, "\"'>", $cursor, $end_offset - $cursor);
                if ($cursor >= $end_offset) { break; }
                if ('>' === $html[$cursor]) {
                    $tag_end = $cursor + 1;
                    break;
                }
                $quote_end = strpos($html, $html[$cursor], $cursor + 1);
                if (false === $quote_end || $quote_end >= $end_offset) { break; }
                $cursor = $quote_end + 1;
            }
            if ($tag_end < 0) {
                break;
            }

            $raw = substr($html, $tag_start, $tag_end - $tag_start);
            $before_close = rtrim(substr($raw, 0, -1));
            $self_closing = !$closing && '' !== $before_close && '/' === substr($before_close, -1);

            if ($tag_start >= $start_offset && (empty($allowed) || isset($allowed[$name]))) {
                $tags[] = array(
                    'name' => $name,
                    'raw' => $raw,
                    'offset' => $tag_start,
                    'end' => $tag_end,
                    'closing' => $closing,
                    'self_closing' => $self_closing,
                );
                if ($maximum_tags > 0 && count($tags) >= $maximum_tags) {
                    break;
                }
            }

            if (!$closing && 'plaintext' === $name) {
                break;
            }
            if (!$closing && 'template' === $name) {
                $template_match = array();
                if (!preg_match('~\\G' . ultracache_html_inert_template_pattern() . '~isx', $html, $template_match, PREG_OFFSET_CAPTURE, $tag_start)) {
                    break;
                }
                $offset = $tag_start + strlen($template_match[0][0]);
                if ($offset > $end_offset) { break; }
                $template_close = $template_match['uc_template_close'] ?? array('', -1);
                if ('' !== $template_close[0] && $template_close[1] >= $start_offset && (empty($allowed) || isset($allowed['template']))) {
                    $tags[] = array('name' => 'template', 'raw' => $template_close[0], 'offset' => $template_close[1], 'end' => $offset, 'closing' => true, 'self_closing' => false);
                    if ($maximum_tags > 0 && count($tags) >= $maximum_tags) { break; }
                }
                continue;
            }
            if (!$closing && isset($raw_containers[$name])) {
                $end_match = array();
                if ('script' === $name) {
                    $end_match = ultracache_html_script_end_tag($html, $tag_end, $end_offset);
                    if (false === $end_match) { break; }
                } elseif (!preg_match('~</' . preg_quote($name, '~') . '(?=[\\s/>])(?:"[^"]*"|\'[^\']*\'|[^\'">])*>~i', $html, $end_match, PREG_OFFSET_CAPTURE, $tag_end)) {
                    break;
                }
                $closing_start = $end_match[0][1];
                $closing_end = $closing_start + strlen($end_match[0][0]);
                if ($closing_start >= $end_offset || $closing_end > $end_offset) {
                    break;
                }
                if ($closing_start >= $start_offset && (empty($allowed) || isset($allowed[$name]))) {
                    $tags[] = array(
                        'name' => $name,
                        'raw' => substr($html, $closing_start, $closing_end - $closing_start),
                        'offset' => $closing_start,
                        'end' => $closing_end,
                        'closing' => true,
                        'self_closing' => false,
                    );
                    if ($maximum_tags > 0 && count($tags) >= $maximum_tags) {
                        break;
                    }
                }
                $offset = $closing_end;
                continue;
            }

            $offset = $tag_end;
        }

        return $tags;
    }
}

if (!function_exists('ultracache_rewrite_final_html_structure')) {
    /**
     * Apply final URL/placeholder rewrites in one PCRE-level structural pass.
     *
     * The full-document matcher skips comments and raw/inert containers in C
     * before invoking PHP only for actual opening tags. Attribute rewrites use
     * quote-skipping PCRE so attribute-looking text inside another value is not
     * interpreted as a real attribute.
     *
     * @param string              $html            Full frontend HTML.
     * @param array<string,mixed> $context         Optional finalizer context.
     * @param array|callable      $settings_source Settings or lazy settings provider.
     * @return string
     */
    function ultracache_rewrite_final_html_structure($html, array $context = array(), $settings_source = array())
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $needs_control_args = false !== stripos($html, 'ultracache_');
        $needs_link_placeholders = false !== stripos($html, '<link') && false !== stripos($html, 'data-ultracache-');

        $roots = array();
        if (function_exists('ultracache_generated_asset_public_path')) {
            $roots[] = ultracache_generated_asset_public_path();
        }
        if (function_exists('ultracache_optimized_images_storage_url_path')) {
            $roots[] = ultracache_optimized_images_storage_url_path();
        }
        $roots = array_values(array_unique(array_filter(array_map(static function ($root) {
            $root = '/' . ltrim((string) $root, '/');
            return '/' === $root ? '' : rtrim($root, '/') . '/';
        }, $roots))));

        $needs_generated_urls = false;
        if (!empty($roots) && (false !== stripos($html, 'http://') || false !== stripos($html, 'https://'))) {
            foreach ($roots as $root) {
                if (false !== stripos($html, $root)) {
                    $needs_generated_urls = true;
                    break;
                }
            }
        }

        if (!$needs_control_args && !$needs_link_placeholders && !$needs_generated_urls) {
            return $html;
        }

        $settings = array();
        if ($needs_link_placeholders) {
            if (is_callable($settings_source)) {
                $candidate_settings = call_user_func($settings_source);
                $settings = is_array($candidate_settings) ? $candidate_settings : array();
            } elseif (is_array($settings_source)) {
                $settings = $settings_source;
            }
        }
        $debug_enabled = !empty($settings['debug_headers_enabled']) || !empty($settings['debugHeadersEnabled']);

        $charset = function_exists('get_bloginfo') ? (string) get_bloginfo('charset') : '';
        if ('' === $charset) {
            $charset = 'UTF-8';
        }

        $control_args = array(
            'ultracache_revalidate', 'ultracache_rt', 'ultracache_rv',
            'ultracache_store_profile', 'ultracache_callback_profile', 'ultracache_store_profile_verbose',
            'ultracache_store_profile_verbose_settings', 'ultracache_profile_bypass', 'ultracache_profile_run',
            'ultracache_runtime_js_scan', 'ultracache_runtime_js_scan_id', 'ultracache_runtime_js_scan_token',
            'ultracache_runtime_js_scan_nonce', 'ultracache_runtime_js_scan_mode', 'ultracache_runtime_js_scan_context',
        );

        $hosts = array();
        if ($needs_generated_urls && function_exists('wp_parse_url')) {
            $host_candidates = array();
            if (function_exists('home_url')) { $host_candidates[] = home_url('/'); }
            if (function_exists('site_url')) { $host_candidates[] = site_url('/'); }
            if (function_exists('content_url')) { $host_candidates[] = content_url('/'); }
            if (!empty($context['url'])) { $host_candidates[] = (string) $context['url']; }
            if (!empty($context['request_url'])) { $host_candidates[] = (string) $context['request_url']; }
            foreach ($host_candidates as $candidate) {
                $host = wp_parse_url((string) $candidate, PHP_URL_HOST);
                if (is_string($host) && '' !== $host) {
                    $hosts[strtolower($host)] = true;
                }
            }
        }

        $rewrite_value = static function ($value) use ($needs_generated_urls, $needs_control_args, $hosts, $roots, $control_args) {
            if ($needs_generated_urls && !empty($hosts) && function_exists('wp_parse_url') && function_exists('wp_make_link_relative')) {
                $scheme = strtolower((string) wp_parse_url($value, PHP_URL_SCHEME));
                $host = wp_parse_url($value, PHP_URL_HOST);
                if (
                    in_array($scheme, array('http', 'https'), true)
                    && is_string($host)
                    && '' !== $host
                    && isset($hosts[strtolower($host)])
                ) {
                    $path = wp_parse_url($value, PHP_URL_PATH);
                    if (is_string($path) && '' !== $path) {
                        foreach ($roots as $root) {
                            if (0 === strpos($path, $root)) {
                                $relative = wp_make_link_relative($value);
                                if (is_string($relative) && '' !== $relative) {
                                    $value = $relative;
                                }
                                break;
                            }
                        }
                    }
                }
            }

            if ($needs_control_args && false !== stripos($value, 'ultracache_') && function_exists('remove_query_arg')) {
                $clean_value = remove_query_arg($control_args, $value);
                if (is_string($clean_value)) {
                    $value = $clean_value;
                }
            }
            return $value;
        };

        $candidate_value_markers = array();
        if ($needs_control_args) {
            $candidate_value_markers[] = 'ultracache_';
        }
        if ($needs_generated_urls) {
            foreach ($roots as $root) {
                $candidate_value_markers[] = preg_quote($root, '~');
            }
        }
        $candidate_value_pattern = implode('|', array_values(array_unique(array_filter($candidate_value_markers))));
        if ('' === $candidate_value_pattern && !$needs_link_placeholders) {
            return $html;
        }

        $document_pattern_template = <<<'UC_DOCUMENT_PATTERN'
~(?(DEFINE)%2$s)(?:
    <!--.*?(?:-->|\z)
    |<!\[CDATA\[.*?(?:\]\]>|\z)
    |<\?[^>]*?(?:\?>|\z)
    |<![^>]*>
    |(?&uc_template)
    |<plaintext(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*>.*\z
)(*SKIP)(*F)
|(?<uc_raw_open><(?<uc_raw>script|style|textarea|title|noscript|xmp|iframe|noembed|noframes)(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*?>)(?<uc_raw_body>.*?(?:</\k<uc_raw>(?=[\s/>])(?:"[^"]*"|'[^']*'|[^'">])*>|\z))
|<(?<uc_link>link)(?=[\s/>])(?=(?:"[^"]*"|'[^']*'|[^'">])*\sdata-ultracache-[A-Za-z0-9_:-]+(?=\s|=|/?>))(?:"[^"]*"|'[^']*'|[^'">])*?>
|<(?<uc_tag>[A-Za-z][A-Za-z0-9:_-]*)(?=(?:"[^"]*"|'[^']*'|[^'">])*\s(?:href|src|srcset|imagesrcset|action|formaction|poster|data-[a-z0-9_-]*(?:url|href|src|srcset))\s*=\s*(?:"[^"]*(?:%1$s)[^"]*"|'[^']*(?:%1$s)[^']*'|[^\s>]*(?:%1$s)[^\s>]*))(?:"[^"]*"|'[^']*'|[^'">])*?>~isx
UC_DOCUMENT_PATTERN;
        $value_pattern_for_regex = '' !== $candidate_value_pattern ? $candidate_value_pattern : '(?!)';
        $document_pattern = sprintf($document_pattern_template, $value_pattern_for_regex, ultracache_html_inert_template_pattern());

        $attribute_pattern = <<<'UC_ATTRIBUTE_PATTERN'
~(?:"[^"]*"|'[^']*')(*SKIP)(*F)|(\s+)(href|src|srcset|imagesrcset|action|formaction|poster|data-[a-z0-9_-]*(?:url|href|src|srcset))(\s*=\s*)(?:(['"])(.*?)\4|([^\s>]+))~is
UC_ATTRIBUTE_PATTERN;
        $href_pattern = <<<'UC_HREF_PATTERN'
~(?:"[^"]*"|'[^']*')(*SKIP)(*F)|\s+href(?=\s|=|/?>)~i
UC_HREF_PATTERN;
        $uc_attribute_pattern = <<<'UC_ATTRIBUTE_MARKER_PATTERN'
~(?:"[^"]*"|'[^']*')(*SKIP)(*F)|\s+(data-ultracache-[A-Za-z0-9_:-]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))~is
UC_ATTRIBUTE_MARKER_PATTERN;

        $rewritten = preg_replace_callback(
            $document_pattern,
            static function ($tag_match) use (
                $needs_control_args,
                $needs_generated_urls,
                $needs_link_placeholders,
                $debug_enabled,
                $charset,
                $control_args,
                $hosts,
                $roots,
                $attribute_pattern,
                $href_pattern,
                $uc_attribute_pattern,
                $rewrite_value
            ) {
                $tail = (string) ($tag_match['uc_raw_body'] ?? '');
                $tag = (string) (!empty($tag_match['uc_raw_open']) ? $tag_match['uc_raw_open'] : ($tag_match[0] ?? ''));
                $tag_name = strtolower((string) (!empty($tag_match['uc_raw']) ? $tag_match['uc_raw'] : (!empty($tag_match['uc_link']) ? $tag_match['uc_link'] : ($tag_match['uc_tag'] ?? ''))));
                if ('' === $tag || '' === $tag_name) {
                    return $tag . $tail;
                }

                if ($needs_link_placeholders && 'link' === $tag_name && false !== stripos($tag, 'data-ultracache-')) {
                    $has_href = 1 === preg_match($href_pattern, $tag);
                    $matches = array();
                    preg_match_all($uc_attribute_pattern, $tag, $matches, PREG_SET_ORDER);
                    $uc_attrs = array();
                    foreach ($matches as $attribute) {
                        $name = strtolower((string) ($attribute[1] ?? ''));
                        if ('' === $name) {
                            continue;
                        }
                        $value = isset($attribute[2]) && '' !== $attribute[2]
                            ? (string) $attribute[2]
                            : (isset($attribute[3]) && '' !== $attribute[3] ? (string) $attribute[3] : (string) ($attribute[4] ?? ''));
                        $uc_attrs[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    if (!$has_href && !empty($uc_attrs)) {
                        if (!$debug_enabled) {
                            return '';
                        }
                        $parts = array();
                        foreach ($uc_attrs as $name => $value) {
                            $value = preg_replace('/\\s+/', ' ', (string) $value);
                            $parts[] = $name . '=' . $value;
                        }
                        $summary = implode('; ', $parts);
                        $summary = str_replace(array('--', '<', '>'), array('—', '&lt;', '&gt;'), $summary);
                        return '<!-- UltraCache removed link placeholder: ' . substr($summary, 0, 900) . ' -->';
                    }
                }

                if (!$needs_control_args && !$needs_generated_urls) {
                    return $tag . $tail;
                }

                $updated = preg_replace_callback(
                    $attribute_pattern,
                    static function ($matches) use ($charset, $rewrite_value) {
                        $prefix = (string) ($matches[1] ?? ' ');
                        $attribute = (string) ($matches[2] ?? '');
                        $equals = (string) ($matches[3] ?? '=');
                        $quote = (string) ($matches[4] ?? '');
                        $raw_value = '' !== $quote
                            ? (string) ($matches[5] ?? '')
                            : (string) ($matches[6] ?? '');
                        if ('' === $attribute || '' === $raw_value) {
                            return (string) ($matches[0] ?? '');
                        }

                        $value = html_entity_decode($raw_value, ENT_QUOTES | ENT_HTML5, $charset);
                        if ('' === $value) {
                            return (string) ($matches[0] ?? '');
                        }
                        $original_value = $value;

                        $is_srcset = 'srcset' === substr(strtolower($attribute), -6);
                        $value = $is_srcset && function_exists('ultracache_rewrite_srcset_urls')
                            ? ultracache_rewrite_srcset_urls($value, $rewrite_value) : $rewrite_value($value);

                        if ($value === $original_value) {
                            return (string) ($matches[0] ?? '');
                        }
                        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, $charset);
                        if (!is_string($escaped) || '' === $escaped) {
                            return (string) ($matches[0] ?? '');
                        }
                        return $prefix . $attribute . $equals . ('' !== $quote ? $quote . $escaped . $quote : $escaped);
                    },
                    $tag
                );

                return (is_string($updated) ? $updated : $tag) . $tail;
            },
            $html
        );

        return is_string($rewritten) ? $rewritten : $html;
    }
}
