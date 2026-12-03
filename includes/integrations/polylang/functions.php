<?php
/** Polylang language, translated-object and public URL adapter. */
if (!defined('ABSPATH')) { exit; }

/** Do not bootstrap Polylang before its own initialization. */
function ultracache_polylang_is_active()
{
    return defined('POLYLANG_VERSION') && function_exists('PLL')
        && function_exists('pll_languages_list') && function_exists('pll_home_url')
        && is_object(PLL()) && isset(PLL()->model, PLL()->links_model);
}

function ultracache_polylang_normalize_language_code($code)
{
    $code = strtolower(trim((string) $code));
    return preg_match('/^[a-z0-9_-]+$/', $code) ? $code : '';
}

function ultracache_polylang_get_default_language()
{
    return ultracache_polylang_is_active() ? ultracache_polylang_normalize_language_code(pll_default_language()) : '';
}

function ultracache_polylang_get_current_language()
{
    return ultracache_polylang_is_active() ? ultracache_polylang_normalize_language_code(pll_current_language()) : '';
}

function ultracache_polylang_get_active_language_codes()
{
    if (!ultracache_polylang_is_active()) { return array(); }
    $codes = array_values(array_unique(array_filter(array_map('ultracache_polylang_normalize_language_code',
        pll_languages_list(array('hide_empty' => false, 'fields' => 'slug'))))));
    $default = ultracache_polylang_get_default_language();
    if (in_array($default, $codes, true)) {
        $codes = array_values(array_diff($codes, array($default)));
        array_unshift($codes, $default);
    }
    return $codes;
}

function ultracache_polylang_get_active_languages()
{
    $languages = array();
    $names = ultracache_polylang_is_active() ? pll_languages_list(array('hide_empty' => false, 'fields' => 'name')) : array();
    $codes = ultracache_polylang_is_active() ? pll_languages_list(array('hide_empty' => false, 'fields' => 'slug')) : array();
    foreach ($codes as $index => $code) {
        $code = ultracache_polylang_normalize_language_code($code);
        if ('' !== $code) {
            $languages[$code] = array('code' => $code, 'native_name' => (string) ($names[$index] ?? $code),
                'active' => $code === ultracache_polylang_get_current_language(), 'provider' => 'polylang');
        }
    }
    return $languages;
}

function ultracache_polylang_get_language_home_urls()
{
    $homes = array();
    foreach (ultracache_polylang_get_active_language_codes() as $code) {
        $url = pll_home_url($code);
        $url = is_string($url) ? esc_url_raw($url, array('http', 'https')) : '';
        if ('' !== $url) { $homes[$code] = $url; }
    }
    return $homes;
}

function ultracache_polylang_get_url_mode()
{
    if (!ultracache_polylang_is_active()) { return 'unknown'; }
    $mode = (int) PLL()->options['force_lang'];
    if (in_array($mode, array(2, 3), true)) { return 'domain'; }
    return $mode === 1 ? 'directory' : 'parameter';
}

/** Routing roots differ from static front-page permalinks in Polylang. */
function ultracache_polylang_get_language_root_urls()
{
    $roots = array();
    foreach (ultracache_polylang_get_active_language_codes() as $code) {
        $roots[$code] = (string) PLL()->links_model->home_url($code);
    }
    return $roots;
}

/** Classify only provider-owned origins; Polylang directory parsing alone ignores hosts. */
function ultracache_polylang_get_public_url_language($url)
{
    if (!ultracache_polylang_is_active()) { return ''; }
    $parts = wp_parse_url((string) $url);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? '', array('http', 'https'), true) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) { return ''; }
    $homes = ultracache_polylang_get_language_root_urls();
    $origin = static function (array $p) {
        return strtolower((string) ($p['scheme'] ?? '')) . '://' . strtolower((string) ($p['host'] ?? ''))
            . ':' . (int) ($p['port'] ?? (('https' === ($p['scheme'] ?? '')) ? 443 : 80));
    };
    $owned = false;
    foreach ($homes as $home) {
        $p = wp_parse_url($home);
        $base_path = trailingslashit((string) ($p['path'] ?? '/'));
        if ($origin($parts) === $origin($p) && 0 === strpos(trailingslashit($parts['path'] ?? '/'), $base_path)) { $owned = true; break; }
    }
    if (!$owned) { return ''; }
    $code = ultracache_polylang_normalize_language_code(PLL()->links_model->get_language_from_url((string) $url));
    if (isset($homes[$code])) { return $code; }
    $query = array();
    parse_str((string) ($parts['query'] ?? ''), $query);
    if (isset($query['lang'])) { return ''; }
    if ('parameter' === ultracache_polylang_get_url_mode()) {
        $id = url_to_postid((string) $url);
        $language = $id > 0 ? ultracache_polylang_normalize_language_code(pll_get_post_language($id)) : '';
        if (isset($homes[$language])) { return $language; }
    }
    $default = ultracache_polylang_get_default_language();
    $p = isset($homes[$default]) ? wp_parse_url($homes[$default]) : array();
    return !empty($p) && $origin($p) === $origin($parts)
        && 0 === strpos(trailingslashit($parts['path'] ?? '/'), trailingslashit($p['path'] ?? '/')) ? $default : '';
}

/** Resolve actual translation IDs; never manufacture a translated post slug. */
function ultracache_polylang_get_translated_object_id($id, $type, $code)
{
    if (!ultracache_polylang_is_active() || !in_array($code, ultracache_polylang_get_active_language_codes(), true)) { return 0; }
    if (taxonomy_exists($type)) {
        return pll_is_translated_taxonomy($type) ? (int) pll_get_term($id, $code) : (int) $id;
    }
    return pll_is_translated_post_type($type) ? (int) pll_get_post($id, $code) : (int) $id;
}

function ultracache_polylang_get_element_language_code($id, $type)
{
    if (!ultracache_polylang_is_active()) { return ''; }
    return ultracache_polylang_normalize_language_code(taxonomy_exists($type) ? pll_get_term_language($id) : pll_get_post_language($id));
}

function ultracache_polylang_translate_url($url, $code)
{
    $url = (string) $url;
    if (!in_array($code, ultracache_polylang_get_active_language_codes(), true)
        || '' === ultracache_polylang_get_public_url_language($url)) { return $url; }
    $homes = ultracache_polylang_get_language_home_urls();
    foreach ($homes as $home) {
        if (untrailingslashit($url) === untrailingslashit($home)) { return $homes[$code]; }
    }
    $id = url_to_postid($url);
    if ($id > 0) {
        $translated = ultracache_polylang_get_translated_object_id($id, get_post_type($id), $code);
        return $translated > 0 ? (string) get_permalink($translated) : '';
    }
    $language = PLL()->model->get_language($code);
    return $language ? (string) PLL()->links_model->switch_language_in_link($url, $language) : $url;
}

/** Polylang's supported compatibility action switches without issuing a cookie. */
function ultracache_polylang_run_in_language($code, callable $callback)
{
    if (!in_array($code, ultracache_polylang_get_active_language_codes(), true) || !has_action('wpml_switch_language')) {
        return call_user_func($callback);
    }
    $previous = ultracache_polylang_get_current_language();
    if ($previous === $code) { return call_user_func($callback); }
    do_action('wpml_switch_language', $code, false);
    try { return call_user_func($callback); }
    finally { do_action('wpml_switch_language', '' !== $previous ? $previous : 'all', false); }
}
