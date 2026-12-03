<?php
/** Source attribution for observed session_start callers, not a public verdict. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_PHP_Session_Source_Inspector
{
    public static function inspect_file(string $file, int $line, string $provider_name): array
    {
        // One observed caller, not a traversal of installed themes/plugins.
        set_error_handler(static fn() => true);
        try {
            $local = realpath($file);
            $source = $local !== false && is_file($local) ? file_get_contents($local) : false;
        }
        finally { restore_error_handler(); }
        if (!is_string($source)) { return array('reason' => 'caller-source-unreadable'); }
        $facts = self::inspect($source, $line, $provider_name);
        $facts['sourceHash'] = hash('sha256', $source);
        $facts['callerHash'] = hash('sha256', $file);
        return $facts;
    }

    public static function inspect(string $source, int $line, string $provider_name): array
    {
        try { $raw = token_get_all($source, TOKEN_PARSE); }
        catch (ParseError $failure) { return array('reason' => 'caller-source-unparseable'); }
        $tokens = array(); $at = 1;
        $facts = array('reason' => '', 'line' => $line, 'startCalls' => array(), 'identityCalls' => array(),
            'stateAccess' => array(), 'providerCalls' => array(), 'indirectReferences' => array(),
            'cookieReferences' => array(), 'dynamicEvaluation' => array(), 'namespacePresent' => false, 'useStatements' => array(),
            'attributedStart' => false, 'simpleStart' => false, 'guardedStart' => false, 'standaloneStart' => false,
            'unguardedIdentityCalls' => array());
        foreach ($raw as $token) {
            $kind = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;
            $where = is_array($token) ? $token[2] : $at;
            $at = $where + substr_count($text, "\n");
            if (in_array($kind, array(T_COMMENT, T_DOC_COMMENT, T_WHITESPACE), true)) { continue; }
            if ($kind === T_NAMESPACE) { $facts['namespacePresent'] = true; }
            if ($kind === T_USE) { $facts['useStatements'][] = $where; }
            if ($kind === T_VARIABLE && $text === '$_SESSION') { $facts['stateAccess'][] = $where; }
            if ($kind === T_EVAL) { $facts['dynamicEvaluation'][] = $where; }
            if (in_array($kind, array(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML), true)) {
                if ($provider_name !== '' && strpos($text, $provider_name) !== false) { $facts['cookieReferences'][] = $where; }
                if (preg_match('/\bsession_(?:id|start|set_save_handler)\b|\$_SESSION/i', $text)) { $facts['indirectReferences'][] = $where; }
            }
            if ($kind === T_INLINE_HTML || $kind === T_OPEN_TAG || $kind === T_CLOSE_TAG) { continue; }
            $value = $text;
            if (in_array($kind, array(T_IF, T_FUNCTION, T_NEW), true)) { $value = strtolower($text); }
            if ($kind === T_CONSTANT_ENCAPSED_STRING && ($text === "''" || $text === '""')) { $value = '<empty>'; }
            $tokens[] = array('text' => $value, 'kind' => $kind, 'line' => $where);
        }
        $starts = $identities = array();
        foreach ($tokens as $index => $token) {
            if (($tokens[$index + 1]['text'] ?? '') !== '(' || !in_array($token['kind'], array(T_STRING, T_NAME_FULLY_QUALIFIED), true)
                || in_array($tokens[$index - 1]['text'] ?? '', array('->', '?->', '::', 'function', 'new'), true)) { continue; }
            $name = strtolower(ltrim($token['text'], '\\'));
            if ($name === 'session_start') { $starts[] = $index; $facts['startCalls'][] = $token['line']; }
            if ($name === 'session_id') { $identities[] = $index; $facts['identityCalls'][] = $token['line']; }
            if (in_array($name, array('session_set_save_handler','session_save_path','session_module_name','session_name',
                'session_cache_limiter','session_regenerate_id','session_destroy','session_abort','session_reset'), true)) {
                $facts['providerCalls'][] = $token['line'];
            }
            if ($name === 'ini_set') {
                $argument = $tokens[$index + 2]['text'] ?? '';
                if (preg_match('/^[\'"]session\./i', $argument)) { $facts['providerCalls'][] = $token['line']; }
            }
        }
        $values = array_column($tokens, 'text'); $guarded_identities = array();
        foreach ($tokens as $index => $token) {
            if (in_array($token['kind'], array(T_STRING, T_NAME_FULLY_QUALIFIED), true) && ($values[$index + 1] ?? '') === '(') {
                $values[$index] = strtolower(ltrim($token['text'], '\\'));
            }
        }
        $conditions = array(
            array('session_id','(',')','==','<empty>'), array('session_id','(',')','===','<empty>'),
            array('<empty>','==','session_id','(',')'), array('<empty>','===','session_id','(',')'),
            array('!','session_id','(',')'),
            array('session_status','(',')','!==','PHP_SESSION_ACTIVE'),
            array('session_status','(',')','===','PHP_SESSION_NONE'));
        foreach ($starts as $start) {
            if ($tokens[$start]['line'] !== $line) { continue; }
            $facts['attributedStart'] = count(array_filter($starts, static fn($i) => $tokens[$i]['line'] === $line)) === 1;
            if (($values[$start + 1] ?? '') !== '(' || ($values[$start + 2] ?? '') !== ')' || ($values[$start + 3] ?? '') !== ';') { continue; }
            $facts['simpleStart'] = true;
            foreach ($conditions as $condition) {
                foreach (array(true, false) as $braces) {
                    $prefix = array_merge(array('if','('), $condition, array(')'), $braces ? array('{') : array());
                    $begin = $start - count($prefix);
                    if ($begin < 0 || array_slice($values, $begin, count($prefix)) !== $prefix) { continue; }
                    if ($braces && ($values[$start + 4] ?? '') !== '}') { continue; }
                    $facts['guardedStart'] = true;
                    foreach ($identities as $identity) { if ($identity >= $begin && $identity < $start) { $guarded_identities[] = $identity; } }
                }
            }
            $previous = $values[$start - 1] ?? null;
            if ($previous === null || in_array($previous, array(';','{','}'), true)) { $facts['standaloneStart'] = true; }
        }
        foreach ($identities as $identity) {
            if (!in_array($identity, $guarded_identities, true)) { $facts['unguardedIdentityCalls'][] = $tokens[$identity]['line']; }
        }
        return $facts;
    }
}
