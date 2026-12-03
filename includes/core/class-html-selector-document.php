<?php
/** Read-only CSS selection over WordPress' parsed HTML tree, retaining original byte spans. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-html-document-inspector.php';
require_once __DIR__ . '/html-tag-scanner-functions.php';

class Ultra_Cache_HTML_Selector_Reader extends Ultra_Cache_HTML_Document_Inspector
{
    // This reader never edits HTML. Do not impose the editor's arbitrary bookmark count on tree depth.
    const MAX_BOOKMARKS = PHP_INT_MAX;

    public function source_span()
    {
        if (!WP_HTML_Tag_Processor::set_bookmark('ultracache-selector-cursor')) { return null; }
        $span = $this->bookmarks['ultracache-selector-cursor'];
        WP_HTML_Tag_Processor::release_bookmark('ultracache-selector-cursor');
        return array('start' => $span->start, 'length' => $span->length);
    }
}

/** CSS tokens are consumed completely; an unknown construct is never treated as a matching prefix. */
class Ultra_Cache_CSS_Selector_Parser
{
    private $source;
    private $at = 0;
    private $inside_has;

    public function __construct($source, $inside_has = false) { $this->source = (string) $source; $this->inside_has = $inside_has; }
    private function peek() { return $this->source[$this->at] ?? ''; }
    private function invalid() { throw new InvalidArgumentException('The static selector resolver could not parse this selector at byte ' . $this->at . '.'); }

    private function whitespace()
    {
        $space = false;
        while ($this->at < strlen($this->source)) {
            if (str_contains(" \t\r\n\f", $this->peek())) { $space = true; $this->at++; continue; }
            if (substr($this->source, $this->at, 2) !== '/*') { break; }
            $end = strpos($this->source, '*/', $this->at + 2);
            if (false === $end) { $this->invalid(); }
            $this->at = $end + 2;
        }
        return $space;
    }

    private static function utf8($value)
    {
        if ($value <= 0 || $value > 0x10ffff || ($value >= 0xd800 && $value <= 0xdfff)) { $value = 0xfffd; }
        if ($value < 0x80) { return chr($value); }
        if ($value < 0x800) { return chr(0xc0 | ($value >> 6)) . chr(0x80 | ($value & 63)); }
        if ($value < 0x10000) { return chr(0xe0 | ($value >> 12)) . chr(0x80 | (($value >> 6) & 63)) . chr(0x80 | ($value & 63)); }
        return chr(0xf0 | ($value >> 18)) . chr(0x80 | (($value >> 12) & 63)) . chr(0x80 | (($value >> 6) & 63)) . chr(0x80 | ($value & 63));
    }

    private function escape($in_string = false)
    {
        $this->at++;
        if ('' === $this->peek()) { $this->invalid(); }
        if (preg_match('/\G[0-9a-fA-F]{1,6}/A', $this->source, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
            if ('' !== $this->peek() && str_contains(" \t\r\n\f", $this->peek())) {
                $was_cr = $this->peek() === "\r"; $this->at++;
                if ($was_cr && $this->peek() === "\n") { $this->at++; }
            }
            return self::utf8(hexdec($match[0]));
        }
        if (str_contains("\r\n\f", $this->peek())) {
            if (!$in_string) { $this->invalid(); }
            $was_cr = $this->peek() === "\r"; $this->at++;
            if ($was_cr && $this->peek() === "\n") { $this->at++; }
            return '';
        }
        return $this->source[$this->at++];
    }

    private function identifier()
    {
        $result = ''; $first = true;
        while ($this->at < strlen($this->source)) {
            $c = $this->peek();
            if ($c === '\\') { $result .= $this->escape(); $first = false; continue; }
            $allowed = preg_match($first ? '/[A-Za-z_\x80-\xff-]/' : '/[A-Za-z0-9_\x80-\xff-]/', $c);
            if (!$allowed) { break; }
            if ($first && $c === '-' && isset($this->source[$this->at + 1]) && ctype_digit($this->source[$this->at + 1])) { $this->invalid(); }
            $result .= $c; $this->at++; $first = false;
        }
        if ('' === $result || '-' === $result) { $this->invalid(); }
        return $result;
    }

    private function string_value()
    {
        $quote = $this->source[$this->at++]; $value = '';
        while ($this->at < strlen($this->source)) {
            if ($this->peek() === $quote) { $this->at++; return $value; }
            if (str_contains("\r\n\f", $this->peek())) { $this->invalid(); }
            $value .= $this->peek() === '\\' ? $this->escape(true) : $this->source[$this->at++];
        }
        $this->invalid();
    }

    private function argument()
    {
        $start = ++$this->at; $depth = 1; $quote = '';
        while ($this->at < strlen($this->source)) {
            $c = $this->peek();
            if ($c === '\\') { $this->escape(true); continue; }
            if ('' !== $quote) { if ($c === $quote) { $quote = ''; } $this->at++; continue; }
            if ($c === '"' || $c === "'") { $quote = $c; $this->at++; continue; }
            if (substr($this->source, $this->at, 2) === '/*') { $end = strpos($this->source, '*/', $this->at + 2); if (false === $end) { $this->invalid(); } $this->at = $end + 2; continue; }
            if ($c === '(') { $depth++; }
            if ($c === ')' && --$depth === 0) { $value = substr($this->source, $start, $this->at - $start); $this->at++; return $value; }
            $this->at++;
        }
        $this->invalid();
    }

    /** Namespace prefixes have no resolver in a DOM query; * and empty are explicit. */
    private function qualified_name($attribute = false)
    {
        $namespace = $attribute ? '' : '*';
        if ($this->peek() === '|') {
            $namespace = ''; $this->at++; $this->comments();
            $wildcard = $this->peek() === '*';
            $name = $wildcard ? $this->source[$this->at++] : $this->identifier();
        } else {
            $wildcard = $this->peek() === '*';
            $name = $wildcard ? $this->source[$this->at++] : $this->identifier();
            $this->comments();
            if ($this->peek() === '|' && (!$attribute || substr($this->source, $this->at, 2) !== '|=')) {
                // Unlike stylesheet @namespace rules, querySelector has no named bindings.
                // This syntax failure is local to an alternative in :is() / :where().
                if ($name !== '*') { $this->invalid(); }
                $namespace = '*'; $this->at++; $this->comments();
                $wildcard = $this->peek() === '*';
                $name = $wildcard ? $this->source[$this->at++] : $this->identifier();
            }
        }
        if ($attribute && $wildcard) { $this->invalid(); }
        return array($name, $namespace, $wildcard);
    }

    private function comments()
    {
        while (substr($this->source, $this->at, 2) === '/*') {
            $end = strpos($this->source, '*/', $this->at + 2);
            if (false === $end) { $this->invalid(); }
            $this->at = $end + 2;
        }
    }

    private function attribute()
    {
        $this->at++; $this->whitespace();
        [$name, $namespace] = $this->qualified_name(true);
        $this->whitespace();
        if ($this->peek() === ']') { $this->at++; return array('attribute', $name, '', '', '', $namespace); }
        $operator = substr($this->source, $this->at, 2);
        if (in_array($operator, array('~=', '|=', '^=', '$=', '*='), true)) { $this->at += 2; }
        elseif ($this->peek() === '=') { $operator = '='; $this->at++; }
        else { $this->invalid(); }
        $this->whitespace(); $value = in_array($this->peek(), array('"', "'"), true) ? $this->string_value() : $this->identifier();
        $this->whitespace(); $modifier = '';
        if ($this->peek() !== ']') { $modifier = strtolower($this->identifier()); if (!in_array($modifier, array('i', 's'), true)) { $this->invalid(); } $this->whitespace(); }
        if ($this->peek() !== ']') { $this->invalid(); } $this->at++;
        return array('attribute', $name, $operator, $value, $modifier, $namespace);
    }

    private function pseudo()
    {
        $this->at++; $name = strtolower($this->identifier());
        if ($this->peek() !== '(') {
            if (!in_array($name, array('root', 'scope', 'empty', 'any-link', 'link', 'visited', 'enabled', 'disabled', 'required', 'optional', 'read-only', 'read-write', 'placeholder-shown', 'open', 'checked', 'indeterminate', 'default', 'first-child', 'last-child', 'only-child', 'first-of-type', 'last-of-type', 'only-of-type'), true)) {
                throw new InvalidArgumentException('Static matching is not implemented for :' . $name . '.', 1);
            }
            return array('pseudo', $name, null);
        }
        $argument = $this->argument();
        if ($name === 'dir') {
            $parser = new self($argument); $parser->whitespace(); $direction = strtolower($parser->identifier()); $parser->whitespace();
            if ($parser->peek() !== '') { $parser->invalid(); }
            // A single unknown identifier is a valid selector which matches nothing.
            return array('pseudo', $name, $direction);
        }
        if ($name === 'lang') {
            $parser = new self($argument); $ranges = array(); $parser->whitespace();
            do {
                $ranges[] = in_array($parser->peek(), array('"', "'"), true) ? $parser->string_value() : $parser->identifier();
                $parser->whitespace();
                if ($parser->peek() !== ',') { break; }
                $parser->at++; $parser->whitespace();
            } while (true);
            if ($parser->peek() !== '') { $parser->invalid(); }
            return array('pseudo', $name, $ranges);
        }
        if (in_array($name, array('is', 'where', 'not', 'has'), true)) {
            if ($name === 'has' && $this->inside_has) { $this->invalid(); }
            $parser = new self($argument, $this->inside_has || $name === 'has');
            return array('pseudo', $name, $parser->parse($name === 'has', $name === 'is' || $name === 'where'));
        }
        if (in_array($name, array('nth-child', 'nth-last-child', 'nth-of-type', 'nth-last-of-type'), true)) {
            if (!preg_match('/^\s*(odd|even|[+-]?\d*n(?:\s*[+-]\s*\d+)?|[+-]?\d+)(?:\s+of\s+(.+))?\s*$/is', $argument, $m)) { $this->invalid(); }
            $formula = strtolower(preg_replace('/[\t\r\n\f ]+/', '', $m[1])); $a = 0; $b = 0;
            if ($formula === 'odd' || $formula === 'even') { $a = 2; $b = $formula === 'odd' ? 1 : 0; }
            elseif (str_contains($formula, 'n')) { preg_match('/^([+-]?\d*)n([+-]\d+)?$/', $formula, $n); $a = in_array($n[1], array('', '+'), true) ? 1 : ($n[1] === '-' ? -1 : (int) $n[1]); $b = (int) ($n[2] ?? 0); }
            else { $b = (int) $formula; }
            $of = isset($m[2]) ? (new self($m[2], $this->inside_has))->parse() : null;
            if ($of && str_contains($name, 'of-type')) { $this->invalid(); }
            return array('pseudo', $name, array('a' => $a, 'b' => $b, 'of' => $of));
        }
        throw new InvalidArgumentException('Static matching is not implemented for :' . $name . '().', 1);
    }

    private function compound()
    {
        $tests = array();
        if ('' !== $this->peek() && !str_contains('#.[:>+~,)', $this->peek())) {
            [$name, $namespace, $wildcard] = $this->qualified_name(); $tests[] = array('tag', $name, $namespace, $wildcard);
        }
        while ('' !== $this->peek()) {
            $c = $this->peek();
            if ($c === '#' || $c === '.') { $this->at++; $tests[] = array($c === '#' ? 'id' : 'class', $this->identifier()); }
            elseif ($c === '[') { $tests[] = $this->attribute(); }
            elseif ($c === ':') { $tests[] = $this->pseudo(); }
            elseif (substr($this->source, $this->at, 2) === '/*') { $end = strpos($this->source, '*/', $this->at + 2); if (false === $end) { $this->invalid(); } $this->at = $end + 2; }
            else { break; }
        }
        if (!$tests) { $this->invalid(); }
        return $tests;
    }

    /** :is/:where parse alternatives independently, including valid empty lists. */
    private function forgiving_list($relative)
    {
        $groups = array(); $start = 0; $stack = array(); $quote = ''; $length = strlen($this->source);
        for ($at = 0; $at <= $length; $at++) {
            $c = $this->source[$at] ?? '';
            if ('' !== $c && $c === '\\') { $at++; continue; }
            if ('' !== $quote) { if ($c === $quote) { $quote = ''; } continue; }
            if ($c === '"' || $c === "'") { $quote = $c; continue; }
            if (substr($this->source, $at, 2) === '/*') {
                $end = strpos($this->source, '*/', $at + 2);
                if (false === $end) { $this->invalid(); }
                $at = $end + 1; continue;
            }
            if ('' !== $c && str_contains('([{', $c)) { $stack[] = $c; continue; }
            $pairs = array(')' => '(', ']' => '[', '}' => '{');
            if (isset($pairs[$c]) && end($stack) === $pairs[$c]) { array_pop($stack); continue; }
            if ($at === $length || ($c === ',' && !$stack)) {
                $member = substr($this->source, $start, $at - $start); $start = $at + 1;
                try {
                    $parsed = (new self($member, $this->inside_has))->parse($relative);
                    foreach ($parsed as $chain) { $groups[] = $chain; }
                } catch (InvalidArgumentException $error) {
                    // Syntax failure is local to this forgiving alternative.
                    // Valid but unresolved dynamic state semantics stay explicit.
                    if (1 === $error->getCode()) { throw $error; }
                }
            }
        }
        return $groups;
    }

    public function parse($relative = false, $forgiving = false)
    {
        if ($forgiving) { return $this->forgiving_list($relative); }
        $groups = array(); $this->whitespace();
        do {
            $chain = array(); $combinator = '';
            if ($relative) { $chain[] = array('tests' => array(array('pseudo', 'scope', null)), 'combinator' => ''); $combinator = ' '; }
            if ($relative && '' !== $this->peek() && str_contains('>+~', $this->peek())) { $combinator = $this->source[$this->at++]; $this->whitespace(); }
            while (true) {
                $chain[] = array('tests' => $this->compound(), 'combinator' => $combinator);
                $space = $this->whitespace(); $next = $this->peek();
                if ('' === $next || ',' === $next) { break; }
                if (str_contains('>+~', $next)) { $combinator = $this->source[$this->at++]; $this->whitespace(); }
                elseif ($space) { $combinator = ' '; }
                else { $this->invalid(); }
            }
            $groups[] = $chain;
            if ($this->peek() !== ',') { break; } $this->at++; $this->whitespace();
        } while (true);
        if ('' !== $this->peek()) { $this->invalid(); }
        return $groups;
    }
}

class Ultra_Cache_HTML_Selector_Document
{
    private $html;
    private $nodes = array();
    private $error = '';
    private $quirks = false;
    private $built = false;
    private $html_error = '';
    private $disabled_states = array();
    private $checked_states = null;
    private $indeterminate_states = array();
    private $default_states = array();
    private $editable_states = null;
    private $languages = null;
    private $directions = null;
    private $collect_direction_text = false;
    private $direction_contents = null;

    public function __construct($html) { $this->html = (string) $html; }
    public function get_error() { return $this->error; }
    private static function lower($value) { return strtr((string) $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'); }

    private function build()
    {
        if ($this->built) { return; } $this->built = true;
        if ($this->collect_direction_text) { $this->direction_contents = array(); }
        $p = Ultra_Cache_HTML_Selector_Reader::create_full_parser($this->html); $stack = array(); $length = strlen($this->html); $open_details_groups = array();
        if (!$p) { $this->html_error = 'The WordPress HTML parser could not initialize.'; return; }
        while ($p->next_token()) {
            $depth = $p->get_current_depth(); $type = $p->get_token_type();
            if ($type !== '#tag') {
                if (in_array($type, array('#text', '#cdata-section'), true) && isset($stack[$depth - 1])) {
                    $text = $p->get_modifiable_text(); $parent = $stack[$depth - 1];
                    if ($text !== '' && !$this->nodes[$parent]['inert'] && !($this->nodes[$parent]['tag'] === 'TEMPLATE' && $this->nodes[$parent]['namespace'] === 'html')) {
                        $this->nodes[$parent]['text'] = true;
                        if ($this->collect_direction_text) { $this->direction_contents[$parent][] = $text; }
                    }
                }
                continue;
            }
            $span = $p->source_span(); $tag = $p->get_tag();
            if ($p->is_tag_closer()) {
                $id = $stack[$depth + 1] ?? null;
                if (null !== $id) {
                    $end = $span ? $span['start'] : $length;
                    if ($span && preg_match('~^</\s*' . preg_quote($tag, '~') . '(?=[\s>])~i', substr($this->html, $span['start'], $span['length']))) { $end += $span['length']; }
                    $this->nodes[$id]['end'] = $end;
                }
                foreach (array_keys($stack) as $d) { if ($d > $depth) { unset($stack[$d]); } }
                continue;
            }
            foreach (array_keys($stack) as $d) { if ($d >= $depth) { unset($stack[$d]); } }
            $parent = $stack[$depth - 1] ?? null; $names = $p->get_attribute_names_with_prefix(''); $attrs = array();
            foreach ((array) $names as $name) { $attrs[$name] = $p->get_attribute($name); }
            $inert = null !== $parent && ($this->nodes[$parent]['inert'] || ($this->nodes[$parent]['tag'] === 'TEMPLATE' && $this->nodes[$parent]['namespace'] === 'html'));
            // Parser insertion closes later open details in the same nonempty name group.
            // Retain the original source span while matching the actual initial DOM attributes.
            if (!$inert && $p->get_namespace() === 'html' && $tag === 'DETAILS'
                && array_key_exists('open', $attrs) && is_string($attrs['name'] ?? null) && $attrs['name'] !== '') {
                $group = 'name:' . $attrs['name'];
                if (isset($open_details_groups[$group])) { unset($attrs['open']); }
                else { $open_details_groups[$group] = true; }
            }
            $id = count($this->nodes); $physical = null !== $names && null !== $span;
            $raw = '';
            if ($physical) {
                // The HTML processor already established this token's live context.
                // Inspect its span only, rather than rescanning the document prefix for every node.
                $token = substr($this->html, $span['start'], $span['length']);
                $tags = ultracache_scan_raw_html_tags($token, array(), 0, null, 1);
                $raw = $tags[0]['raw'] ?? '';
            }
            $raw_text = !$p->expects_closer() ? $p->get_modifiable_text() : '';
            $this->nodes[$id] = array('tag' => $tag, 'namespace' => $p->get_namespace(), 'attributes' => $attrs, 'parent' => $parent,
                'children' => array(), 'text' => $raw_text !== '', 'inert' => $inert,
                'offset' => $physical ? $span['start'] : null, 'anchor' => $span ? $span['start'] : 0,
                'end' => !$p->expects_closer() && $span ? $span['start'] + $span['length'] : $length, 'tag_html' => $raw);
            if ($this->collect_direction_text && $raw_text !== '') { $this->direction_contents[$id][] = $raw_text; }
            if (null !== $parent && !($this->nodes[$parent]['tag'] === 'TEMPLATE' && $this->nodes[$parent]['namespace'] === 'html')) {
                $this->nodes[$parent]['children'][] = $id;
                if ($this->collect_direction_text) { $this->direction_contents[$parent][] = $id; }
            }
            if ($p->expects_closer()) { $stack[$depth] = $id; }
        }
        $this->quirks = $p->uses_quirks_case_matching();
        if ($p->get_last_error()) { $this->html_error = 'WordPress HTML parsing stopped: ' . $p->get_last_error(); }
    }

    private function attribute_matches($node, $test)
    {
        [, $name, $operator, $expected, $modifier] = $test;
        // This is an HTML document, including its foreign-content elements.
        // Attribute selector names are ASCII-insensitive; namespace/local name
        // still distinguish SVG xlink:href from an HTML literal xlink:href.
        $name = self::lower($name); $namespace = $test[5] ?? '';
        $keys = $namespace === '*' ? array_keys($node['attributes'])
            : (array_key_exists($name, $node['attributes']) ? array($name) : array());
        foreach ($keys as $qualified) {
            $local = self::lower($qualified); $attribute_namespace = '';
            if ($node['namespace'] !== 'html' && in_array($local, array(
                'xlink:actuate', 'xlink:arcrole', 'xlink:href', 'xlink:role', 'xlink:show', 'xlink:title', 'xlink:type',
                'xml:base', 'xml:lang', 'xml:space', 'xmlns', 'xmlns:xlink',
            ), true)) {
                $attribute_namespace = 'foreign';
                if (strpos($local, ':') !== false) { $local = substr($local, strpos($local, ':') + 1); }
            }
            if ($local !== $name || ($namespace !== '*' && $attribute_namespace !== '')) { continue; }
            if ($this->attribute_value_matches($node, $name, $node['attributes'][$qualified], $operator, $expected, $modifier)) { return true; }
        }
        return false;
    }

    private function attribute_value_matches($node, $name, $value, $operator, $expected, $modifier)
    {
        if ('' === $operator) { return true; }
        $actual = true === $value ? '' : (string) $value;
        // HTML Standard 4.16.2 defines these legacy HTML attribute-value comparisons.
        // https://html.spec.whatwg.org/multipage/semantics-other.html#case-sensitivity-of-selectors
        $html_insensitive = array('accept','accept-charset','align','alink','axis','bgcolor','charset','checked','clear','codetype','color','compact','declare','defer','dir','direction','disabled','enctype','face','frame','hreflang','http-equiv','lang','language','link','media','method','multiple','nohref','noresize','noshade','nowrap','readonly','rel','rev','rules','scope','scrolling','selected','shape','target','text','type','valign','valuetype','vlink');
        if ($modifier === 'i' || ($modifier !== 's' && $node['namespace'] === 'html' && in_array($name, $html_insensitive, true))) { $actual = self::lower($actual); $expected = self::lower($expected); }
        if ($operator === '=') { return $actual === $expected; }
        if ($operator === '|=') { return $actual === $expected || str_starts_with($actual, $expected . '-'); }
        if ('' === $expected) { return false; }
        if ($operator === '~=') { return !preg_match('/[\x09\x0a\x0c\x0d\x20]/', $expected) && in_array($expected, preg_split('/[\x09\x0a\x0c\x0d\x20]+/', $actual), true); }
        if ($operator === '^=') { return str_starts_with($actual, $expected); }
        if ($operator === '$=') { return str_ends_with($actual, $expected); }
        return str_contains($actual, $expected);
    }

    private function matches_groups($id, $groups, $scope)
    {
        foreach ($groups as $chain) { if ($this->matches_chain($id, $chain, count($chain) - 1, $scope)) { return true; } }
        return false;
    }

    /**
     * Initial native HTML control state, including fieldset/legend and select inheritance.
     * https://html.spec.whatwg.org/multipage/semantics-other.html#disabled-elements
     */
    private function control_disabled_state($id)
    {
        if (array_key_exists($id, $this->disabled_states)) { return $this->disabled_states[$id]; }
        $node = $this->nodes[$id]; $tag = self::lower($node['tag']);
        if ($node['namespace'] !== 'html' || !in_array($tag, array('button', 'input', 'select', 'textarea', 'fieldset', 'optgroup', 'option'), true)) {
            return $this->disabled_states[$id] = null;
        }
        if (array_key_exists('disabled', $node['attributes'])) { return $this->disabled_states[$id] = true; }
        if ($tag === 'optgroup') { return $this->disabled_states[$id] = false; }
        if ($tag === 'option') {
            for ($parent = $node['parent']; null !== $parent; $parent = $this->nodes[$parent]['parent']) {
                $ancestor = $this->nodes[$parent];
                if ($ancestor['namespace'] !== 'html') { continue; }
                if (in_array($ancestor['tag'], array('SELECT', 'HR', 'DATALIST', 'OPTION'), true)) { break; }
                if ($ancestor['tag'] === 'OPTGROUP') { return $this->disabled_states[$id] = array_key_exists('disabled', $ancestor['attributes']); }
            }
            return $this->disabled_states[$id] = false;
        }
        // Only the first legend child exempts its subtree from this fieldset.
        // An exemption does not exempt the control from an outer disabled fieldset.
        $branch = $id;
        for ($parent = $node['parent']; null !== $parent; $branch = $parent, $parent = $this->nodes[$parent]['parent']) {
            $ancestor = $this->nodes[$parent];
            if ($ancestor['namespace'] !== 'html' || $ancestor['tag'] !== 'FIELDSET' || !array_key_exists('disabled', $ancestor['attributes'])) { continue; }
            $legend = null;
            foreach ($ancestor['children'] as $child) {
                if ($this->nodes[$child]['namespace'] === 'html' && $this->nodes[$child]['tag'] === 'LEGEND') { $legend = $child; break; }
            }
            if ($branch !== $legend) { return $this->disabled_states[$id] = true; }
        }
        return $this->disabled_states[$id] = false;
    }

    /** Resolve association at this insertion point, or against the complete tree for a default button. */
    private function control_form_owner($id, array $first_ids)
    {
        $node = $this->nodes[$id]; $attrs = $node['attributes'];
        if (array_key_exists('form', $attrs)) {
            $target = $first_ids[is_string($attrs['form']) ? $attrs['form'] : ''] ?? null;
            return null !== $target && $this->nodes[$target]['namespace'] === 'html' && $this->nodes[$target]['tag'] === 'FORM' ? $target : -1;
        }
        for ($parent = $node['parent']; null !== $parent; $parent = $this->nodes[$parent]['parent']) {
            if ($this->nodes[$parent]['namespace'] === 'html' && $this->nodes[$parent]['tag'] === 'FORM') { return $parent; }
        }
        return -1;
    }

    private function control_is_submit_button($id)
    {
        $node = $this->nodes[$id]; $attrs = $node['attributes']; $type = self::lower($attrs['type'] ?? '');
        if ($node['tag'] === 'INPUT') { return in_array($type, array('submit', 'image'), true); }
        if ($node['tag'] !== 'BUTTON') { return false; }
        if ($type === 'submit') { return true; }
        if (in_array($type, array('button', 'reset'), true) || array_key_exists('command', $attrs) || array_key_exists('commandfor', $attrs)) { return false; }
        $parent = $node['parent'];
        return null === $parent || $this->nodes[$parent]['namespace'] !== 'html' || $this->nodes[$parent]['tag'] !== 'SELECT';
    }

    /** Initial control states share the native tree and radio association history. */
    private function initial_control_states()
    {
        if (null !== $this->checked_states) { return; }
        $this->checked_states = array();
        $first_ids = array(); $form_references = array(); $radio_owners = array(); $radio_groups = array(); $options = array(); $submits = array();
        $text = static fn($value) => is_string($value) ? $value : '';
        $move_radio = function ($id, $owner) use (&$radio_owners, &$radio_groups, $text) {
            $name = $text($this->nodes[$id]['attributes']['name'] ?? '');
            if (array_key_exists($id, $radio_owners)) {
                $previous = $radio_owners[$id];
                if ($previous === $owner) { return; }
                if ('' !== $name && ($radio_groups[$previous][$name] ?? null) === $id) { unset($radio_groups[$previous][$name]); }
            }
            $radio_owners[$id] = $owner;
            if ('' !== $name && $this->checked_states[$id]) {
                $previous = $radio_groups[$owner][$name] ?? null;
                if (null !== $previous) { $this->checked_states[$previous] = false; }
                $radio_groups[$owner][$name] = $id;
            }
        };
        foreach ($this->nodes as $id => $node) {
            if ($node['inert']) { continue; }
            $attrs = $node['attributes']; $identifier = $text($attrs['id'] ?? '');
            if ('' !== $identifier && !array_key_exists($identifier, $first_ids)) {
                $first_ids[$identifier] = $id;
                // A later form can acquire earlier controls. Preserve any radio
                // checkedness already changed while those controls had no owner.
                if ($node['namespace'] === 'html' && $node['tag'] === 'FORM') {
                    foreach ($form_references[$identifier] ?? array() as $radio) { $move_radio($radio, $id); }
                }
            }
            if ($node['namespace'] !== 'html') { continue; }
            if ($this->control_is_submit_button($id)) { $submits[] = $id; }
            if ($node['tag'] === 'PROGRESS') { $this->indeterminate_states[$id] = !array_key_exists('value', $attrs); }
            if ($node['tag'] === 'INPUT') {
                $type = self::lower($attrs['type'] ?? '');
                if (!in_array($type, array('checkbox', 'radio'), true)) { continue; }
                $this->checked_states[$id] = array_key_exists('checked', $attrs);
                $this->default_states[$id] = $this->checked_states[$id];
                if ($type !== 'radio') { continue; }
                if (array_key_exists('form', $attrs)) {
                    $reference = $text($attrs['form']); $form_references[$reference][] = $id;
                }
                $move_radio($id, $this->control_form_owner($id, $first_ids));
            } elseif ($node['tag'] === 'OPTION') {
                $this->checked_states[$id] = array_key_exists('selected', $attrs);
                $this->default_states[$id] = $this->checked_states[$id];
                $groups = 0;
                for ($parent = $node['parent']; null !== $parent; $parent = $this->nodes[$parent]['parent']) {
                    $ancestor = $this->nodes[$parent];
                    if ($ancestor['namespace'] !== 'html') { continue; }
                    if ($ancestor['tag'] === 'SELECT') { $options[$parent][] = $id; break; }
                    if (in_array($ancestor['tag'], array('OPTION', 'DATALIST', 'HR'), true)
                        || ($ancestor['tag'] === 'OPTGROUP' && ++$groups > 1)) { break; }
                }
            }
        }
        foreach ($radio_owners as $id => $owner) {
            $name = $text($this->nodes[$id]['attributes']['name'] ?? '');
            $this->indeterminate_states[$id] = '' === $name ? !$this->checked_states[$id] : !isset($radio_groups[$owner][$name]);
        }
        $defaults = array();
        foreach ($submits as $id) {
            $owner = $this->control_form_owner($id, $first_ids);
            if ($owner !== -1 && !isset($defaults[$owner])) { $defaults[$owner] = $id; $this->default_states[$id] = true; }
        }
        foreach ($options as $select => $list) {
            $attrs = $this->nodes[$select]['attributes'];
            if (array_key_exists('multiple', $attrs)) { continue; }
            $last = null; $first_enabled = null;
            foreach ($list as $option) {
                if ($this->checked_states[$option]) {
                    if (null !== $last) { $this->checked_states[$last] = false; }
                    $last = $option;
                }
                // Disabled select/fieldset state does not disable selection of
                // an option. The option's own/optgroup state owns this default.
                $disabled = $this->control_disabled_state($option);
                if (null === $first_enabled && !$disabled) { $first_enabled = $option; }
            }
            $size = '';
            if (preg_match('/^[\x09\x0a\x0c\x0d\x20]*\+?([0-9]+)/', $text($attrs['size'] ?? ''), $match)) { $size = ltrim($match[1], '0'); }
            if (null === $last && null !== $first_enabled && ('' === $size || '1' === $size)) { $this->checked_states[$first_enabled] = true; }
        }
    }

    /** Initial control mutability and editing hosts in the parsed source tree. */
    private function control_read_write_state($id)
    {
        $node = $this->nodes[$id];
        if ($node['namespace'] === 'html' && ($node['tag'] === 'INPUT' || $node['tag'] === 'TEXTAREA')) {
            // Missing/invalid input types are Text. Only these actual input
            // states exclude readonly; this is attribute applicability, not
            // a source/provider allowlist or permission to use the selector.
            if ($node['tag'] === 'INPUT' && in_array(self::lower($node['attributes']['type'] ?? ''),
                array('hidden', 'range', 'color', 'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button'), true)) { return false; }
            return !array_key_exists('readonly', $node['attributes']) && !$this->control_disabled_state($id);
        }
        if (null === $this->editable_states) {
            $this->editable_states = array();
            foreach ($this->nodes as $other => $candidate) {
                $editable = false;
                // The HTML editing definition admits HTML elements and svg/math
                // roots as editable descendants. Other foreign elements do not
                // propagate an HTML editing host through their subtree.
                $html = $candidate['namespace'] === 'html';
                $foreign_root = ($candidate['namespace'] === 'svg' && self::lower($candidate['tag']) === 'svg')
                    || ($candidate['namespace'] === 'math' && self::lower($candidate['tag']) === 'math');
                if ($html || $foreign_root) {
                    $value = $candidate['attributes']['contenteditable'] ?? null;
                    $state = true === $value ? '' : (null === $value ? null : self::lower($value));
                    if ($html && in_array($state, array('', 'true', 'plaintext-only'), true)) { $editable = true; }
                    elseif ($state !== 'false' && null !== $candidate['parent']) { $editable = $this->editable_states[$candidate['parent']]; }
                }
                $this->editable_states[$other] = $editable;
            }
        }
        // :read-only covers the remaining HTML elements, not every foreign
        // element. An editable svg/math root can still match :read-write.
        if ($node['namespace'] !== 'html' && !$this->editable_states[$id]) { return null; }
        return $this->editable_states[$id];
    }

    /** Initial placeholder state, using the actual HTML input value sanitization. */
    private function control_placeholder_shown_state($id)
    {
        $node = $this->nodes[$id]; $attrs = $node['attributes'];
        if ($node['namespace'] !== 'html' || !array_key_exists('placeholder', $attrs)) { return false; }
        // The native WordPress RCDATA reader already decodes character
        // references and skips the first textarea line feed. A value attribute
        // does not supply textarea's initial value; its parsed text does.
        if ($node['tag'] === 'TEXTAREA') { return !$node['text']; }
        if ($node['tag'] !== 'INPUT') { return false; }
        $type = self::lower($attrs['type'] ?? '');
        // These are HTML applicability states. Missing/invalid types retain
        // Text behavior, without choosing a browser's unsupported-type fallback.
        if (in_array($type, array('date', 'month', 'week', 'time', 'datetime-local', 'hidden', 'range', 'color',
            'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button'), true)) { return false; }
        $value = is_string($attrs['value'] ?? null) ? $attrs['value'] : '';
        if ($type === 'number') {
            // Invalid/non-finite initial numbers sanitize to the empty string.
            return !preg_match('/^-?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value)
                || !is_finite((float) $value);
        }
        $value = str_replace(array("\r", "\n"), '', $value);
        if ($type === 'url' || $type === 'email') { $value = trim($value, "\x09\x0a\x0c\x0d\x20"); }
        return $value === '';
    }

    /** Initial HTML language inheritance; foreign xml:lang is namespaced by the HTML parser. */
    private function initial_languages()
    {
        if (null !== $this->languages) { return; }
        $this->languages = array(); $default = '';
        foreach ($this->nodes as $node) {
            if ($node['inert'] || $node['namespace'] !== 'html' || $node['tag'] !== 'META') { continue; }
            $attrs = $node['attributes'];
            if (self::lower($attrs['http-equiv'] ?? '') !== 'content-language' || !array_key_exists('content', $attrs)) { continue; }
            $content = true === $attrs['content'] ? '' : (string) $attrs['content'];
            if (!str_contains($content, ',') && preg_match('/^[\x09\x0a\x0c\x0d\x20]*([^\x09\x0a\x0c\x0d\x20]+)/', $content, $match)) { $default = $match[1]; }
        }
        foreach ($this->nodes as $id => $node) {
            $attrs = $node['attributes'];
            if ($node['namespace'] !== 'html' && array_key_exists('xml:lang', $attrs)) { $value = $attrs['xml:lang']; }
            elseif (in_array($node['namespace'], array('html', 'svg'), true) && array_key_exists('lang', $attrs)) { $value = $attrs['lang']; }
            else { $value = null === $node['parent'] ? $default : $this->languages[$node['parent']]; }
            // A present empty/boolean attribute makes the language unknown; it does not inherit.
            $this->languages[$id] = true === $value ? '' : self::lower($value);
        }
    }

    /** RFC 4647 extended filtering, including the singleton boundary for extensions/private use. */
    private function language_matches($id, $ranges)
    {
        $this->initial_languages(); $language = $this->languages[$id];
        foreach ($ranges as $range) {
            $range = self::lower($range);
            if ($range === '') { if ($language === '') { return true; } continue; }
            if (!preg_match('/^(?:[a-z]{1,8}|\*)(?:-(?:[a-z0-9]{1,8}|\*))*$/D', $range)
                || !preg_match('/^[a-z]{1,8}(?:-[a-z0-9]{1,8})*$/D', $language)) { continue; }
            $wanted = explode('-', $range); $actual = explode('-', $language);
            if ($wanted[0] !== '*' && $wanted[0] !== $actual[0]) { continue; }
            $at = 1; $matched = true;
            for ($i = 1; $i < count($wanted); $i++) {
                if ($wanted[$i] === '*') { continue; }
                while (isset($actual[$at]) && $wanted[$i] !== $actual[$at] && strlen($actual[$at]) !== 1) { $at++; }
                if (!isset($actual[$at]) || $wanted[$i] !== $actual[$at]) { $matched = false; break; }
                $at++;
            }
            if ($matched) { return true; }
        }
        return false;
    }

    private static function selector_needs_direction_text(array $part)
    {
        if (($part[0] ?? null) === 'pseudo' && ($part[1] ?? null) === 'dir' && in_array($part[2], array('ltr', 'rtl'), true)) { return true; }
        foreach ($part as $child) { if (is_array($child) && self::selector_needs_direction_text($child)) { return true; } }
        return false;
    }

    private function direction_attribute_state($id)
    {
        $node = $this->nodes[$id];
        if ($node['namespace'] !== 'html') { return ''; }
        $value = self::lower($node['attributes']['dir'] ?? '');
        return in_array($value, array('ltr', 'rtl', 'auto'), true) ? $value : '';
    }

    /** Unicode first-strong classification, independent of optional Intl/new PCRE properties. */
    private function first_strong_direction($text)
    {
        static $patterns = null;
        if ($patterns === null) { $patterns = require dirname(__DIR__, 2) . '/resources/unicode-bidi-strong-17.0.0.php'; }
        $matched = preg_match($patterns['firstStrong'], $text, $match);
        if ($matched === false && preg_last_error() === PREG_BAD_UTF8_ERROR) {
            // HTML substitutes malformed UTF-8 with the neutral replacement character.
            $text = htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
            $matched = preg_match($patterns['firstStrong'], $text, $match);
        }
        if ($matched === false) { throw new RuntimeException('Unicode directionality matching failed: ' . preg_last_error_msg()); }
        if ($matched === 0) { return null; }
        $rtl = preg_match($patterns['rtl'], $match[0]);
        if ($rtl === false) { throw new RuntimeException('Unicode directionality matching failed: ' . preg_last_error_msg()); }
        return $rtl === 1 ? 'rtl' : 'ltr';
    }

    private function contained_text_direction($id)
    {
        foreach ($this->direction_contents[$id] ?? array() as $part) {
            if (is_string($part)) { $direction = $this->first_strong_direction($part); }
            else {
                $child = $this->nodes[$part];
                if ($child['namespace'] === 'html' && in_array($child['tag'], array('BDI', 'SCRIPT', 'STYLE', 'TEXTAREA'), true)) { continue; }
                if ($this->direction_attribute_state($part) !== '') { continue; }
                $direction = $this->contained_text_direction($part);
            }
            if ($direction !== null) { return $direction; }
        }
        return null;
    }

    /** Resolve immutable initial HTML directionality, preserving native text/child order. */
    private function initial_directions()
    {
        if ($this->directions !== null) { return; }
        if ($this->direction_contents === null) {
            // A prior non-direction query may have built only the ordinary projection.
            // Reuse this reader on the same immutable source when text is first needed.
            $reader = new self($this->html); $reader->collect_direction_text = true; $reader->build();
            if ($reader->html_error !== '') { throw new RuntimeException($reader->html_error); }
            $this->direction_contents = $reader->direction_contents;
        }
        $directions = array();
        foreach ($this->nodes as $id => $node) {
            $parent = $node['parent']; $inherited = $parent === null ? 'ltr' : $directions[$parent];
            $state = $this->direction_attribute_state($id);
            $html = $node['namespace'] === 'html';
            if ($node['inert']) { $directions[$id] = $inherited; continue; }
            if ($state === 'ltr' || $state === 'rtl') { $directions[$id] = $state; continue; }
            if ($state === 'auto' || ($state === '' && $html && $node['tag'] === 'BDI')) {
                if ($html && $node['tag'] === 'TEXTAREA') {
                    $text = implode('', array_filter($this->direction_contents[$id] ?? array(), 'is_string'));
                    $direction = $this->first_strong_direction($text);
                } elseif ($html && $node['tag'] === 'INPUT' && !in_array(self::lower($node['attributes']['type'] ?? ''),
                    array('checkbox', 'radio', 'file', 'image', 'range', 'color', 'number', 'date', 'datetime-local', 'month', 'week', 'time'), true)) {
                    $value = $node['attributes']['value'] ?? ''; $direction = $this->first_strong_direction(is_string($value) ? $value : '');
                } else { $direction = $this->contained_text_direction($id); }
                $directions[$id] = $direction ?? 'ltr';
            } elseif ($html && $node['tag'] === 'INPUT' && self::lower($node['attributes']['type'] ?? '') === 'tel') { $directions[$id] = 'ltr'; }
            else { $directions[$id] = $inherited; }
        }
        $this->directions = $directions;
    }

    private function pseudo_matches($id, $name, $argument, $scope)
    {
        $node = $this->nodes[$id];
        if ($name === 'root') { return null === $node['parent']; }
        if ($name === 'scope') { return $id === $scope; }
        if ($name === 'empty') { return !$node['text'] && !$node['children']; }
        if ($name === 'lang') { return $this->language_matches($id, $argument); }
        if ($name === 'dir') {
            if (!in_array($argument, array('ltr', 'rtl'), true)) { return false; }
            try { $this->initial_directions(); }
            catch (Throwable $error) { $this->error = $error->getMessage(); return false; }
            return $this->directions[$id] === $argument;
        }
        if ($name === 'placeholder-shown') { return $this->control_placeholder_shown_state($id); }
        if ($name === 'open') {
            // Initial picker/drop-down states are closed; an open attribute alone
            // applies to HTML details/dialog, independent of CSS visibility.
            return $node['namespace'] === 'html' && in_array($node['tag'], array('DETAILS', 'DIALOG'), true)
                && array_key_exists('open', $node['attributes']);
        }
        if ($name === 'read-only' || $name === 'read-write') {
            $writable = $this->control_read_write_state($id);
            return null !== $writable && ($name === 'read-write' ? $writable : !$writable);
        }
        if (in_array($name, array('checked', 'indeterminate', 'default'), true)) {
            $this->initial_control_states();
            if ($name === 'indeterminate') { return $this->indeterminate_states[$id] ?? false; }
            if ($name === 'default') { return $this->default_states[$id] ?? false; }
            return $this->checked_states[$id] ?? false;
        }
        if ($name === 'required' || $name === 'optional') {
            // HTML requiredness is independent of disabled/readonly and validity.
            // Invalid/missing input types use Text, not the nearest known spelling.
            // :optional applies only where required applies; it is not the
            // complement of :required over every element in the document.
            if ($node['namespace'] !== 'html') { return false; }
            $applicable = $node['tag'] === 'SELECT' || $node['tag'] === 'TEXTAREA'
                || ($node['tag'] === 'INPUT' && !in_array(self::lower($node['attributes']['type'] ?? ''),
                    array('hidden', 'range', 'color', 'submit', 'image', 'reset', 'button'), true));
            if (!$applicable) { return false; }
            $required = array_key_exists('required', $node['attributes']);
            return $name === 'required' ? $required : !$required;
        }
        if ($name === 'enabled' || $name === 'disabled') {
            $disabled = $this->control_disabled_state($id);
            return null !== $disabled && ($name === 'disabled' ? $disabled : !$disabled);
        }
        // Selector queries treat hyperlinks as unvisited, preserving native DOM-query privacy.
        // Never collect or infer a visitor's browsing history on the server.
        if ($name === 'visited') { return false; }
        if ($name === 'any-link' || $name === 'link') {
            $tag = self::lower($node['tag']);
            if ($node['namespace'] === 'html') { return in_array($tag, array('a', 'area'), true) && array_key_exists('href', $node['attributes']); }
            return $node['namespace'] === 'svg' && $tag === 'a'
                && (array_key_exists('href', $node['attributes']) || array_key_exists('xlink:href', $node['attributes']));
        }
        if (in_array($name, array('is', 'where', 'not'), true)) { $matches = $this->matches_groups($id, $argument, $scope); return $name === 'not' ? !$matches : $matches; }
        if ($name === 'has') {
            foreach ($this->nodes as $other => $candidate) { if (!$candidate['inert'] && $this->matches_groups($other, $argument, $id)) { return true; } }
            return false;
        }
        $siblings = null === $node['parent'] ? array($id) : $this->nodes[$node['parent']]['children'];
        if (str_contains($name, 'of-type')) { $siblings = array_values(array_filter($siblings, fn($other) => $this->nodes[$other]['tag'] === $node['tag'] && $this->nodes[$other]['namespace'] === $node['namespace'])); }
        if (is_array($argument) && $argument['of']) { $siblings = array_values(array_filter($siblings, fn($other) => $this->matches_groups($other, $argument['of'], $scope))); }
        $position = array_search($id, $siblings, true);
        if (false === $position) { return false; } $position++;
        if (str_starts_with($name, 'first-')) { return $position === 1; }
        if (str_starts_with($name, 'last-')) { return $position === count($siblings); }
        if (str_starts_with($name, 'only-')) { return count($siblings) === 1; }
        if (str_starts_with($name, 'nth-last-')) { $position = count($siblings) - $position + 1; }
        $difference = $position - $argument['b'];
        return $argument['a'] === 0 ? $difference === 0 : $difference % $argument['a'] === 0 && $difference / $argument['a'] >= 0;
    }

    private function matches_chain($id, $chain, $index, $scope)
    {
        if (null === $id) { return false; } $node = $this->nodes[$id];
        foreach ($chain[$index]['tests'] as $test) {
            [$kind, $value] = $test;
            if ($kind === 'tag') {
                if (($test[2] ?? '*') === '' && $node['namespace'] !== '') { return false; }
                if (!($test[3] ?? ($value === '*')) && self::lower($value) !== self::lower($node['tag'])) { return false; }
            }
            if ($kind === 'id' || $kind === 'class') {
                $actual = (string) ($node['attributes'][$kind] ?? '');
                if ($this->quirks) { $actual = self::lower($actual); $value = self::lower($value); }
                if ($kind === 'id' ? $actual !== $value : !in_array($value, preg_split('/[\x09\x0a\x0c\x0d\x20]+/', $actual), true)) { return false; }
            }
            if ($kind === 'attribute' && !$this->attribute_matches($node, $test)) { return false; }
            if ($kind === 'pseudo' && !$this->pseudo_matches($id, $value, $test[2], $scope)) { return false; }
        }
        if ($index === 0) { return true; }
        $relation = $chain[$index]['combinator']; $parent = $node['parent'];
        if ($relation === '>') { return $this->matches_chain($parent, $chain, $index - 1, $scope); }
        if ($relation === ' ') {
            while (null !== $parent) { if ($this->matches_chain($parent, $chain, $index - 1, $scope)) { return true; } $parent = $this->nodes[$parent]['parent']; }
            return false;
        }
        $siblings = null === $parent ? array($id) : $this->nodes[$parent]['children']; $position = array_search($id, $siblings, true);
        for ($i = $position - 1; $i >= 0; $i--) { if ($this->matches_chain($siblings[$i], $chain, $index - 1, $scope)) { return true; } if ($relation === '+') { break; } }
        return false;
    }

    private function select($selector, $first_only)
    {
        $this->error = '';
        try { $groups = (new Ultra_Cache_CSS_Selector_Parser($selector))->parse(); }
        catch (InvalidArgumentException $error) { $this->error = $error->getMessage(); return array(); }
        if (self::selector_needs_direction_text($groups)) { $this->collect_direction_text = true; }
        $this->build(); if ('' !== $this->html_error) { $this->error = $this->html_error; return array(); }
        $matches = array();
        foreach ($this->nodes as $id => $node) {
            if ($node['inert']) { continue; }
            $selected = $this->matches_groups($id, $groups, 0);
            if ($this->error !== '') { return array(); }
            if (!$selected) { continue; }
            $start = $node['offset'] ?? $node['anchor'];
            $matches[] = array('tag' => $node['tag'], 'attributes' => $node['attributes'], 'offset' => $node['offset'], 'anchor' => $start,
                'end' => $node['end'], 'tag_html' => $node['tag_html']);
            if ($first_only) { break; }
        }
        return $matches;
    }

    public function query_all($selector) { return $this->select($selector, false); }
    public function query_first($selector) { $matches = $this->select($selector, true); return $matches[0] ?? null; }
    public function get_source_block(array $record) { return substr($this->html, $record['anchor'], max(0, $record['end'] - $record['anchor'])); }
}
