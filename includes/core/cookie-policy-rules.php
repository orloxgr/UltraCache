<?php
/** Executable scoped cookie choices; semantics shared with panel cookie_admin.py. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/page-cache-snapshot-functions.php';

/** Shared literal-name contract; names are data, never regular expressions. */
function ultracache_cookie_policy_valid_name($name)
{
    return is_string($name) && $name === trim($name)
        && 1 === preg_match('/\A[^\x00-\x1f\x7f;="{}]+\z/uD', $name)
        && !preg_match('/\A[\p{Z}\x{0085}]|[\p{Z}\x{0085}]\z/uD', $name);
}

function ultracache_normalize_cookie_policy_choices($value)
{
    if (null === $value) { return array('schemaVersion' => 1, 'rules' => array()); }
    if (is_object($value)) { $value = get_object_vars($value); }
    if (!is_array($value) || 1 !== ($value['schemaVersion'] ?? null)
        || count($value) !== 2 || !isset($value['rules']) || !is_array($value['rules']) || !array_is_list($value['rules'])) {
        throw new InvalidArgumentException('Unsupported cookie choices schema');
    }
    $rules = array(); $identities = array(); $matches = array();
    foreach ($value['rules'] as $raw) {
        if (is_object($raw)) { $raw = get_object_vars($raw); }
        if (!is_array($raw) || count($raw) !== 4 || count(array_intersect(array_keys($raw), array('id', 'match', 'description', 'action'))) !== 4) {
            throw new InvalidArgumentException('Cookie rules need id, literal match, description and action');
        }
        $identity = $raw['id']; $match = $raw['match'];
        if (!is_string($identity) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9:._-]*\z/', $identity) || isset($identities[$identity])) {
            throw new InvalidArgumentException('Cookie rule identifiers must be unique literal identifiers');
        }
        $identities[$identity] = true;
        if (is_object($match)) { $match = get_object_vars($match); }
        if (!is_array($match) || count($match) !== 2 || !isset($match['kind'], $match['value'])
            || !in_array($match['kind'], array('exact', 'prefix'), true)
            || !ultracache_cookie_policy_valid_name($match['value'])) {
            throw new InvalidArgumentException('Use a literal cookie name or prefix');
        }
        if (!is_string($raw['description']) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $raw['description'])) {
            throw new InvalidArgumentException('Cookie description must be plain text');
        }
        if (!in_array($raw['action'], array('automatic', 'shared', 'variant', 'private'), true)) {
            throw new InvalidArgumentException('Unknown cookie action');
        }
        $key = $match['kind'] . ':' . $match['value'];
        if (isset($matches[$key]) && $matches[$key] !== $raw['action']) {
            throw new InvalidArgumentException('The same cookie match has conflicting actions in this scope');
        }
        $matches[$key] = $raw['action'];
        $rules[] = array('id' => $identity, 'match' => array('kind' => $match['kind'], 'value' => $match['value']),
            'description' => $raw['description'], 'action' => $raw['action']);
    }
    usort($rules, static fn($a, $b) => strcmp($a['id'], $b['id']));
    return array('schemaVersion' => 1, 'rules' => $rules);
}

function ultracache_normalize_cookie_policy_snapshot($value)
{
    if (is_object($value)) { $value = get_object_vars($value); }
    if (!is_array($value) || 1 !== ($value['schemaVersion'] ?? null) || count($value) !== 3
        || !array_key_exists('central', $value) || !array_key_exists('site', $value)) {
        throw new InvalidArgumentException('Unsupported scoped cookie snapshot');
    }
    return array('schemaVersion' => 1, 'central' => ultracache_normalize_cookie_policy_choices($value['central']),
        'site' => ultracache_normalize_cookie_policy_choices($value['site']));
}

/** Whether a higher-priority match covers every cookie in the lower match. */
function ultracache_cookie_policy_match_covers(array $pattern, array $match)
{
    return $pattern === $match || ('prefix' === $pattern['kind'] && str_starts_with($match['value'], $pattern['value']));
}

/** Site before central; exact before longest prefix, then stable literal order. */
function ultracache_resolve_cookie_policy_rules(array $snapshot)
{
    $snapshot = ultracache_normalize_cookie_policy_snapshot($snapshot); $resolved = array();
    $seen_matches = array(); $prefixes = array();
    foreach (array('site', 'central') as $scope) {
        $rows = $snapshot[$scope]['rules'];
        usort($rows, static function ($a, $b) {
            return (('exact' !== $a['match']['kind']) <=> ('exact' !== $b['match']['kind']))
                ?: (strlen($b['match']['value']) <=> strlen($a['match']['value']))
                ?: strcmp($a['match']['value'], $b['match']['value']) ?: strcmp($a['id'], $b['id']);
        });
        foreach ($rows as $row) {
            $match_key = $row['match']['kind'] . ':' . $row['match']['value'];
            $covered = isset($seen_matches[$match_key]);
            // Only prefixes can cover a different literal match. Exact names
            // need one lookup instead of a scan of all earlier exact names.
            foreach ($covered ? array() : $prefixes as $prior) {
                if (ultracache_cookie_policy_match_covers($prior['match'], $row['match'])) { $covered = true; break; }
            }
            if (!$covered) {
                $row['scope'] = $scope; $resolved[] = $row; $seen_matches[$match_key] = true;
                if ('prefix' === $row['match']['kind']) { $prefixes[] = $row; }
            }
        }
    }
    return $resolved;
}

/** Values never enter rule selection or its diagnostic result. */
function ultracache_cookie_policy_rule_for_name($name, array $rules)
{
    return ultracache_page_cache_cookie_policy_rule($name, $rules);
}

/** Canonical Python-compatible JSON for policy identities, not visitor payloads. */
function ultracache_cookie_policy_canonical_json($value)
{
    $sort = static function ($part) use (&$sort) {
        $object = is_object($part);
        if ($object) { $part = get_object_vars($part); }
        if (!is_array($part)) { return $part; }
        if (!$object && array_is_list($part)) { return array_map($sort, $part); }
        ksort($part, SORT_STRING); $result = new stdClass();
        foreach ($part as $key => $child) { $result->{$key} = $sort($child); }
        return $result;
    };
    return json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function ultracache_cookie_policy_effective_digest($host, array $snapshot)
{
    $rules = array();
    foreach (ultracache_resolve_cookie_policy_rules($snapshot) as $row) {
        $rules[] = array('scope' => $row['scope'], 'match' => $row['match'], 'action' => $row['action']);
    }
    return ultracache_cookie_policy_rules_digest($host, $rules);
}

function ultracache_cookie_policy_rules_digest($host, array $rules)
{
    return hash('sha256', ultracache_cookie_policy_canonical_json(array('host' => $host, 'rules' => $rules)));
}

/** Shared persisted scopes for standalone choices and explicit signed imports. */
function ultracache_cookie_policy_empty_panel_state()
{
    return array('requestId' => '', 'host' => '', 'policy' => array('schemaVersion' => 1,
        'central' => ultracache_normalize_cookie_policy_choices(null), 'site' => ultracache_normalize_cookie_policy_choices(null)));
}

function ultracache_cookie_policy_compiled_rules(array $state)
{
    $rules = array();
    foreach (ultracache_resolve_cookie_policy_rules($state['policy']) as $row) {
        $rules[] = array('scope' => $row['scope'], 'match' => $row['match'], 'action' => $row['action']);
    }
    return $rules;
}

/** Immutable editorial defaults are compiled at build time, not from CSV on visits. */
function ultracache_cookie_policy_defaults()
{
    static $defaults;
    if (null === $defaults) {
        $defaults = require dirname(__DIR__, 2) . '/resources/cookie-policies/defaults.php';
    }
    return $defaults;
}

/**
 * Retire unchanged generated central defaults without changing administrator
 * choices. Site rules and edited/imported custom central rules retain ownership.
 * This is an upgrade proposal, not a different visitor-time resolver.
 */
function ultracache_cookie_policy_shared_defaults_state(array $state)
{
    $legacy = require dirname(__DIR__, 2) . '/resources/cookie-policies/legacy-default-identities.php';
    $kept = array(); $retired = false;
    foreach ($state['policy']['central']['rules'] as $rule) {
        $identity = hash('sha256', ultracache_cookie_policy_canonical_json($rule));
        if (in_array($identity, $legacy[$rule['id']] ?? array(), true)) {
            $retired = true;
        } else {
            $kept[$rule['id']] = $rule;
        }
    }
    if (!$retired) { return $state; }
    $matches = array();
    foreach ($kept as $rule) { $matches[$rule['match']['kind'] . ':' . $rule['match']['value']] = true; }
    foreach (ultracache_cookie_policy_defaults()['rules'] as $rule) {
        if (!isset($kept[$rule['id']]) && !isset($matches[$rule['match']['kind'] . ':' . $rule['match']['value']])) {
            $kept[$rule['id']] = $rule;
        }
    }
    $state['policy']['central'] = ultracache_normalize_cookie_policy_choices(array(
        'schemaVersion' => 1, 'rules' => array_values($kept)));
    return $state;
}

/** Empty signed snapshots clear ownership; they do not disable standalone defaults. */
function ultracache_cookie_policy_is_managed(array $state)
{
    return '' !== (string) ($state['host'] ?? '')
        && (!empty($state['policy']['central']['rules']) || !empty($state['policy']['site']['rules']));
}

/** One snapshot for local editing and all runtime consumers. */
function ultracache_cookie_policy_runtime_snapshot(array $state)
{
    if (ultracache_cookie_policy_is_managed($state)) {
        return $state['policy'];
    }
    return array('schemaVersion' => 1,
        'central' => array('schemaVersion' => 1, 'rules' => ultracache_cookie_policy_defaults()['rules']),
        'site' => $state['policy']['site'] ?? ultracache_normalize_cookie_policy_choices(null));
}

/** Nonempty imported snapshots freeze defaults; local choices share the same resolver. */
function ultracache_cookie_policy_runtime_rules(array $state)
{
    if (!empty($state['policy']['site']['rules']) || ultracache_cookie_policy_is_managed($state)) {
        return ultracache_cookie_policy_compiled_rules(array('policy' => ultracache_cookie_policy_runtime_snapshot($state)));
    }
    static $rules;
    if (null === $rules) { $rules = ultracache_cookie_policy_compiled_rules(array('policy' => ultracache_cookie_policy_runtime_snapshot($state))); }
    return $rules;
}

/** Ordered literal matches for Apache; automatic/site exclusions keep priority. */
function ultracache_cookie_policy_action_pattern(array $rules, $action, array $except_names = array())
{
    $patterns = ultracache_cookie_policy_action_patterns($rules, $action, $except_names);
    return empty($patterns) ? '' : '(?:' . implode('|', $patterns) . ')';
}

/** Apache has an 8190-byte configuration line limit. Split alternatives, never rules. */
function ultracache_cookie_policy_action_patterns(array $rules, $action, array $except_names = array())
{
    $prior = array(); $exact = array(); $selected = array();
    $literal = static fn($value) => preg_replace_callback('/[^A-Za-z0-9_-]/',
        static fn($match) => sprintf('\\x%02x', ord($match[0])), $value);
    foreach ($rules as $rule) {
        $name = $literal($rule['match']['value'])
            . ('prefix' === $rule['match']['kind'] ? '[^=;]*?' : '');
        if ($rule['action'] === $action) {
            // Resolved exact names cannot be covered by an earlier rule.
            // Prefixes only need guards for intersecting, different decisions.
            if ('exact' === $rule['match']['kind']) { $exact[] = $name; }
            else {
                $overrides = array();
                foreach ($prior as $earlier) {
                    if ($earlier['action'] !== $action && str_starts_with($earlier['match']['value'], $rule['match']['value'])) {
                        $overrides[] = $literal($earlier['match']['value'])
                            . ('prefix' === $earlier['match']['kind'] ? '[^=;]*?' : '');
                    }
                }
                $selected[] = (empty($overrides) ? '' : '(?!(?:' . implode('|', $overrides) . ')[[:space:]]*=)')
                    . $name . '[[:space:]]*=';
            }
        }
        $prior[] = $rule;
    }
    $names = array(); $length = 0;
    foreach ($exact as $name) {
        if ($names && $length + strlen($name) > 4000) {
            $selected[] = '(?:' . implode('|', $names) . ')[[:space:]]*='; $names = array(); $length = 0;
        }
        $names[] = $name; $length += strlen($name) + 1;
    }
    if ($names) { $selected[] = '(?:' . implode('|', $names) . ')[[:space:]]*='; }
    $except = array_map(static fn($name) => ultracache_cookie_policy_regex_literal((string) $name), $except_names);
    $prefix = '(?:^|;)[[:space:]]*' . (empty($except) ? '' : '(?!(?:' . implode('|', $except) . ')[[:space:]]*=)');
    $patterns = array(); $alternatives = array(); $length = strlen($prefix);
    foreach ($selected as $alternative) {
        if ($alternatives && $length + strlen($alternative) > 6000) {
            $patterns[] = $prefix . '(?:' . implode('|', $alternatives) . ')'; $alternatives = array(); $length = strlen($prefix);
        }
        $alternatives[] = $alternative; $length += strlen($alternative) + 1;
    }
    if ($alternatives) { $patterns[] = $prefix . '(?:' . implode('|', $alternatives) . ')'; }
    return $patterns;
}

/** Data is PCRE hex bytes, never quoted Apache configuration text. */
function ultracache_cookie_policy_regex_literal($value)
{
    return implode('', array_map(static fn($byte) => sprintf('\\x%02x', ord($byte)), str_split($value)));
}
