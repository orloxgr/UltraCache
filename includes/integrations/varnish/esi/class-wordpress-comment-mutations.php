<?php
/** Native comments SQL observation; content dependencies are not visitor identities. */
defined('ABSPATH') || exit;

final class Ultra_Cache_WordPress_Comment_Mutations
{
    private static $busy = false;
    private static $uncertain = false;
    private static $owner = null;

    public static function post_identity($post)
    {
        $id = $post instanceof WP_Post ? $post->ID : $post;
        if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]*\z/D', (string) $id)
            || strlen((string) $id) > strlen((string) PHP_INT_MAX)
            || (strlen((string) $id) === strlen((string) PHP_INT_MAX) && strcmp((string) $id, (string) PHP_INT_MAX) > 0)) {
            throw new InvalidArgumentException('A comments post dependency needs a positive native post ID.');
        }
        return 'wordpress-comments-post|' . $id;
    }

    public static function fallback_identity() { return 'wordpress-comments-content|v1'; }
    public static function policy() { return hash('sha256', 'wordpress-comments-query-observer-v2|recognized-content-writes|literal-insert|content-fallback'); }

    /** Registration is inert: no discovery, SQL, provider initialization or RPC. */
    public static function register()
    {
        $callback = array(__CLASS__, 'query');
        if (false === has_filter('query', $callback)) { add_filter('query', $callback, PHP_INT_MAX); }
    }

    /** Our installed observer and actual relevant-write failures only. */
    public static function coverage()
    {
        $installed = false !== has_filter('query', array(__CLASS__, 'query'));
        $known = $installed && !self::$uncertain;
        return array('known' => $known, 'policy' => self::policy(),
            'reason' => $known ? '' : ($installed ? 'comments-write-observation-unqualified' : 'comments-observer-not-installed'));
    }

    /** WPDB calls this before physical SQL, including raw Core writes and CLI. */
    public static function query($sql)
    {
        global $wpdb;
        if (!is_string($sql)) { return $sql; }
        $plan = self::classify($sql, (string) ($wpdb->comments ?? ''), (string) ($wpdb->commentmeta ?? ''));
        if (null === $plan['identity']) { return $sql; }
        if (self::$busy) {
            if (null !== $plan['identity']) {
                self::$uncertain = true;
                self::decline(self::$owner);
            }
            return $sql; // Coordination reads must not recursively start RPC.
        }
        self::$busy = true;
        try {
            $owner = self::mutation_owner();
            if (!$owner) { return $sql; }
            self::$owner = $owner;
            // Only an observed write to the real comments tables has authority
            // to invalidate comment-dependent content. Driver classes and other
            // callbacks cannot turn an unrelated read into a content mutation.
            $identity = $plan['identity'];
            $entry = $owner->before($identity, PHP_INT_MAX);
            if (is_wp_error($entry) || !is_array($entry)
                || 'begun' !== ($entry['payload']['phase'] ?? null)
                || true !== ($entry['payload']['details']['nativeBeginConfirmed'] ?? null)) {
                self::$uncertain = true; self::decline($owner);
            }
        } catch (Throwable $error) {
            self::$uncertain = true; self::decline(self::$owner);
        } finally { self::$busy = false; self::$owner = null; }
        return $sql; // Never replace SQL, business results, transactions or errors.
    }

    private static function decline($owner)
    {
        if (!is_object($owner)) { return; }
        try { $owner->decline_body_reuse('comment-provider-write-unconfirmed'); }
        catch (Throwable $error) { /* Missing acknowledgement never becomes known/CLEAN. */ }
    }

    private static function mutation_owner()
    {
        if (!class_exists('Ultra_Cache_Varnish_Private_Mutations')) { return null; }
        $owner = Ultra_Cache_Varnish_Private_Mutations::current();
        if ($owner) { return $owner; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? null)
            || empty($connection['key']) || empty($connection['servers'])
            || !Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection)) { return null; }
        $owner = Ultra_Cache_Varnish_Private_Mutations::for_native_write($connection,
            Ultra_Cache_Public_Selection_Registration::scope(), ultracache_varnish_private_reuse_policy());
        return is_wp_error($owner) ? null : $owner;
    }

    /** Tokenize literals separately from identifiers; executable comments are opaque. */
    private static function tokens($sql)
    {
        $tokens = array(); $length = strlen($sql); $ambiguous = false;
        for ($i = 0; $i < $length;) {
            $c = $sql[$i];
            if (str_contains(" \t\r\n\v\f", $c)) { ++$i; continue; }
            if ('#' === $c || ('-' === $c && '-' === ($sql[$i + 1] ?? '')
                && (!isset($sql[$i + 2]) || ord($sql[$i + 2]) <= 32))) {
                $end = strpos($sql, "\n", $i); $i = false === $end ? $length : $end + 1; continue;
            }
            if ('/' === $c && '*' === ($sql[$i + 1] ?? '')) {
                if ('!' === ($sql[$i + 2] ?? '') || ('M' === strtoupper($sql[$i + 2] ?? '') && '!' === ($sql[$i + 3] ?? ''))) { return false; }
                $end = strpos($sql, '*/', $i + 2); if (false === $end) { return false; }
                $i = $end + 2; continue;
            }
            if ('`' === $c || "'" === $c || '"' === $c) {
                $quote = $c; $value = ''; ++$i; $closed = false;
                while ($i < $length) {
                    $c = $sql[$i++];
                    if ($c === $quote) {
                        if ($i < $length && $sql[$i] === $quote) { $value .= $quote; ++$i; continue; }
                        $closed = true; break;
                    }
                    if ('\\' === $c && '`' !== $quote) {
                        // SQL mode can change backslash semantics. Never use
                        // such a statement to prove a narrow insert destination.
                        $ambiguous = true;
                        if ($i < $length) { $value .= $sql[$i++]; }
                    } else { $value .= $c; }
                }
                if (!$closed) { return false; }
                $tokens[] = array('`' === $quote ? 'id' : 'string', $value); continue;
            }
            if (preg_match('/[A-Za-z0-9_$]/', $c)) {
                $start = $i++;
                while ($i < $length && preg_match('/[A-Za-z0-9_$]/', $sql[$i])) { ++$i; }
                $tokens[] = array('id', substr($sql, $start, $i - $start)); continue;
            }
            $tokens[] = array('symbol', $c); ++$i;
        }
        return array('tokens' => $tokens, 'ambiguous' => $ambiguous);
    }

    private static function word(array $tokens, $index, $word)
    {
        return 'id' === ($tokens[$index][0] ?? null) && 0 === strcasecmp($tokens[$index][1], $word);
    }

    /** Exact current table name, with an optional explicit database qualifier. */
    private static function table(array $tokens, &$index, $comments, $meta)
    {
        if ('id' !== ($tokens[$index][0] ?? null)) { return null; }
        $name = $tokens[$index++][1];
        if ('.' === ($tokens[$index][1] ?? null)) {
            if ('id' !== ($tokens[$index + 1][0] ?? null)) { return null; }
            $database = $name; $name = $tokens[$index + 1][1]; $index += 2;
            if (!defined('DB_NAME') || $database !== DB_NAME) { return null; }
        }
        return 0 === strcasecmp($name, $comments) && '' !== $comments ? 'comments'
            : (0 === strcasecmp($name, $meta) && '' !== $meta ? 'meta' : 'other');
    }

    /** A narrow provable INSERT; all other actual comments writes use fallback. */
    private static function insert_post(array $tokens, $index)
    {
        if ('(' !== ($tokens[$index++][1] ?? null)) { return null; }
        $columns = array();
        do {
            if ('id' !== ($tokens[$index][0] ?? null)) { return null; }
            $column = strtolower($tokens[$index++][1]);
            if (in_array($column, $columns, true)) { return null; }
            $columns[] = $column; $separator = $tokens[$index++][1] ?? null;
        } while (',' === $separator);
        if (')' !== $separator || !self::word($tokens, $index++, 'VALUES') || '(' !== ($tokens[$index++][1] ?? null)) { return null; }
        $position = array_search('comment_post_id', $columns, true);
        if (false === $position) { return null; }
        $values = array(); $value = array(); $depth = 0;
        for (; isset($tokens[$index]); ++$index) {
            $token = $tokens[$index];
            if ('symbol' === $token[0]) {
                if ('(' === $token[1]) { ++$depth; }
                elseif (')' === $token[1]) {
                    if (!$depth) { $values[] = $value; ++$index; break; } --$depth;
                } elseif (',' === $token[1] && !$depth) { $values[] = $value; $value = array(); continue; }
            }
            $value[] = $token;
        }
        if (count($values) !== count($columns) || count($values[$position] ?? array()) !== 1) { return null; }
        foreach ($values as $literal) {
            if (count($literal) !== 1 || ('string' !== $literal[0][0]
                && ('id' !== $literal[0][0] || (!preg_match('/\A[0-9]+\z/D', $literal[0][1])
                    && !in_array(strtoupper($literal[0][1]), array('NULL', 'TRUE', 'FALSE'), true))))) { return null; }
        }
        if (';' === ($tokens[$index][1] ?? null)) { ++$index; }
        if (isset($tokens[$index])) { return null; } // No multirow/SELECT/ON DUPLICATE/second statement.
        $token = $values[$position][0];
        if (!in_array($token[0], array('id', 'string'), true) || !preg_match('/\A[0-9]+\z/D', $token[1])) { return null; }
        $id = ltrim($token[1], '0');
        try { return self::post_identity($id); } catch (Throwable $error) { return null; }
    }

    /** No SQL/RPC or row lookup: ambiguous targeting never races a row move. */
    private static function classify($sql, $comments, $meta)
    {
        $none = array('identity' => null, 'qualified' => true);
        $fallback = array('identity' => self::fallback_identity(), 'qualified' => true);
        $unknown = array('identity' => null, 'qualified' => false);
        // The ordinary read case has the same result as the full lexer. Do
        // not tokenize every frontend SELECT. Executable comments and possible
        // statement boundaries still take the conservative complete parser.
        if (preg_match('/\A\s*(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql)
            && !str_contains($sql, ';') && !str_contains($sql, '/*!') && false === stripos($sql, '/*M!')) { return $none; }
        $lexed = self::tokens($sql);
        if (false === $lexed) { return $unknown; }
        $tokens = $lexed['tokens'];
        if (!$tokens) { return $none; }
        foreach ($tokens as $position => $token) {
            if ('symbol' === $token[0] && ';' === $token[1] && $position !== count($tokens) - 1) { return $unknown; }
        }
        $verb = strtoupper($tokens[0][1]);
        // MariaDB SET STATEMENT ... FOR can execute a nested write. A SET
        // prefix alone is therefore not proof of a read/session-only statement.
        if ('SET' === $verb) {
            foreach ($tokens as $position => $token) { if (self::word($tokens, $position, 'FOR')) { return $unknown; } }
            return $none;
        }
        if (in_array($verb, array('SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE'), true)
            || ('START' === $verb && self::word($tokens, 1, 'TRANSACTION'))) { return $none; }
        if (in_array($verb, array('INSERT', 'REPLACE'), true)) {
            $index = 1;
            while (isset($tokens[$index]) && !self::word($tokens, $index, 'INTO')) { ++$index; }
            if (!isset($tokens[$index])) { return $unknown; }
            ++$index; $kind = self::table($tokens, $index, $comments, $meta);
            if ('other' === $kind) { return $none; }
            if (null === $kind) { return $unknown; }
            if ('comments' === $kind && 'INSERT' === $verb && self::word($tokens, 1, 'INTO') && !$lexed['ambiguous']) {
                $identity = self::insert_post($tokens, $index);
                if (null !== $identity) { return array('identity' => $identity, 'qualified' => true); }
            }
            return $fallback;
        }
        if ('UPDATE' === $verb || 'DELETE' === $verb) {
            $seen = false; $expect = 'UPDATE' === $verb; $index = 1;
            for (; isset($tokens[$index]); ++$index) {
                if (self::word($tokens, $index, 'SET') || self::word($tokens, $index, 'WHERE')) { break; }
                if (self::word($tokens, $index, 'LOW_PRIORITY') || self::word($tokens, $index, 'IGNORE')) { continue; }
                if (self::word($tokens, $index, 'FROM') || self::word($tokens, $index, 'JOIN') || self::word($tokens, $index, 'STRAIGHT_JOIN') || self::word($tokens, $index, 'USING')
                    || ',' === $tokens[$index][1]) { $expect = true; continue; }
                if ($expect) {
                    $kind = self::table($tokens, $index, $comments, $meta); $seen = true; $expect = false; --$index;
                    if ('comments' === $kind || 'meta' === $kind) { return $fallback; }
                    if (null === $kind) { return $unknown; }
                }
            }
            return $seen ? $none : $unknown;
        }
        if (in_array($verb, array('ALTER', 'TRUNCATE', 'DROP', 'CREATE'), true)) {
            $index = 1;
            if (self::word($tokens, $index, 'TEMPORARY')) { ++$index; }
            if (self::word($tokens, $index, 'TABLE')) { ++$index; }
            if (self::word($tokens, $index, 'IF')) {
                ++$index;
                if (self::word($tokens, $index, 'NOT')) { ++$index; }
                if (self::word($tokens, $index, 'EXISTS')) { ++$index; }
            }
            $kind = self::table($tokens, $index, $comments, $meta);
            if ('comments' === $kind || 'meta' === $kind) { return $fallback; }
        }
        // An opaque statement is not evidence that comments changed. Core and
        // recognized content writes own invalidation; no application-wide proof.
        return $unknown;
    }
}
