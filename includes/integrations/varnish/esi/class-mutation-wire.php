<?php
/** Request-bound revoke-only codec; no receipt grants persistence or cache reuse. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Varnish_Mutation_Wire
{
    private const FIELDS = array('siteId', 'canonicalHost', 'scopeDigest', 'epoch', 'incarnation',
        'nativePolicy', 'wordpressPolicy', 'reusePolicy', 'requestId', 'challenge');
    private const FINALIZE_CONTEXT = array('siteId', 'canonicalHost', 'scope', 'epoch', 'incarnation', 'scopeRevision',
        'nativePolicy', 'wordpressPolicy', 'reusePolicy', 'publicationDigest', 'representation', 'recipeDigest');
    /** Bind authenticated compact context to every outer delivery selector before SQL. */
    public static function verify_finalization(array $server, $secret)
    {
        $entry = ultracache_varnish_reuse_finalization_entry($server, $secret);
        if (!is_array($entry)) { return new WP_Error('ultracache_finalize_entry', 'The internal finalization entry is unavailable.'); }
        $value = self::authenticate_finalization($entry['contextHeader'], $server['REQUEST_METHOD'] ?? null, $entry['originalUrl'], $secret);
        if (is_wp_error($value)) { return $value; }
        foreach (array('requestId' => 'executionRequestId', 'challenge' => 'executionChallenge', 'deliveryRequestId' => 'requestId') as $field => $outer) {
            if (!hash_equals($value[$field], $entry[$outer])) { return new WP_Error('ultracache_finalize_owner', 'Finalization ownership changed.'); }
        }
        if (!hash_equals($value['context']['scope'], $entry['scope']) || !hash_equals($value['context']['recipeDigest'], $entry['recipeDigest'])) {
            return new WP_Error('ultracache_finalize_selection', 'Finalization selection changed.');
        }
        return $value;
    }

    /** Original native delivery proof, not a new provider execution or admission. */
    public static function authenticate_finalization($header, $method, $uri, $secret)
    {
        try {
            if ('GET' !== $method || !is_string($uri) || !str_starts_with($uri, '/') || str_starts_with($uri, '//')
                || preg_match('/[\x00-\x20\x7F#]/', $uri) || !is_string($header) || '' === $header
                || !is_string($secret) || '' === $secret) { throw new RuntimeException('finalize-request'); }
            $json = base64_decode($header, true);
            if (!is_string($json) || base64_encode($json) !== $header) { throw new RuntimeException('finalize-base64'); }
            $value = self::flat_context($json, true);
            $fields = array('version', 'requestId', 'challenge', 'deliveryRequestId', 'context', 'binding', 'inputEvidence', 'proof');
            if (1 !== ($value['version'] ?? null) || count($value) !== count($fields) || array_diff(array_keys($value), $fields)
                || !is_array($value['context'] ?? null) || count($value['context']) !== count(self::FINALIZE_CONTEXT)
                || array_diff(array_keys($value['context']), self::FINALIZE_CONTEXT)) { throw new RuntimeException('finalize-schema'); }
            foreach (array('requestId', 'challenge', 'binding', 'inputEvidence', 'proof') as $field) {
                if (!is_string($value[$field] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $value[$field])) {
                    throw new RuntimeException('finalize-field');
                }
            }
            if (!is_string($value['deliveryRequestId'] ?? null) || !preg_match('/\A[1-9][0-9]*\z/D', $value['deliveryRequestId'])) {
                throw new RuntimeException('finalize-delivery-owner');
            }
            foreach (self::FINALIZE_CONTEXT as $field) {
                $item = $value['context'][$field] ?? null;
                if (!is_string($item) || ('scope' === $field ? !ultracache_varnish_public_scope_matches_uri($item, $uri)
                    : ('canonicalHost' === $field ? '' === $item || preg_match('/[\x00-\x20\x7F]/', $item)
                        : !preg_match('siteId' === $field ? '/\A[a-f0-9]{32}\z/D' : '/\A[a-f0-9]{64}\z/D', $item)))) {
                    throw new RuntimeException('finalize-context-field');
                }
            }
            $frame = self::lp('ultracache-private-finalize-context-v1') . self::lp($method) . self::lp($uri);
            foreach (array('requestId', 'challenge', 'deliveryRequestId') as $field) { $frame .= self::lp($value[$field]); }
            foreach (self::FINALIZE_CONTEXT as $field) { $frame .= self::lp($value['context'][$field]); }
            $frame .= self::lp($value['binding']) . self::lp($value['inputEvidence']);
            $key = hash_hmac('sha256', 'ultracache-delivery-reuse-key-v1', $secret, true);
            if (!hash_equals(hash_hmac('sha256', $frame, $key), $value['proof'])) { throw new RuntimeException('finalize-proof'); }
            return $value;
        } catch (Throwable $error) { return self::error($error); }
    }

    /** Verify the actual method/URI and an independently accepted native context. */
    public static function verify($header, array $accepted, $method, $uri, $secret)
    {
        try {
            $context = self::authenticate($header, $method, $uri, $secret);
            if (is_wp_error($context)) { return $context; }
            foreach (array('siteId', 'canonicalHost', 'epoch', 'incarnation', 'nativePolicy', 'wordpressPolicy', 'reusePolicy') as $field) {
                if (!is_string($accepted[$field] ?? null) || !hash_equals($accepted[$field], $context[$field])) {
                    throw new RuntimeException('context-not-current');
                }
            }
            if (!is_string($accepted['scope'] ?? null) || !ultracache_varnish_public_scope_is_valid($accepted['scope'])
                || !hash_equals(hash('sha256', $accepted['scope']), $context['scopeDigest'])) { throw new RuntimeException('context-scope'); }
            return $context;
        } catch (Throwable $error) { return self::error($error); }
    }

    /** Cheap request proof before any RPC. This alone does NOT activate a provider. */
    public static function authenticate($header, $method, $uri, $secret)
    {
        try {
            if (!is_string($header) || '' === $header) { throw new RuntimeException('context-missing'); }
            $json = base64_decode($header, true);
            if (!is_string($json) || base64_encode($json) !== $header) { throw new RuntimeException('context-base64'); }
            $context = self::flat_context($json);
            $version = $context['schemaVersion'] ?? null;
            if (1 !== $version || count($context) !== 12
                || array_diff(array_keys($context), array_merge(array('schemaVersion', 'proof'), self::FIELDS))) {
                throw new RuntimeException('context-schema');
            }
            foreach (self::FIELDS as $field) {
                $value = $context[$field] ?? null;
                if (!is_string($value) || ('canonicalHost' === $field ? '' === $value || preg_match('/[\x00-\x20\x7F]/', $value)
                    : !preg_match('siteId' === $field ? '/\A[a-f0-9]{32}\z/D' : '/\A[a-f0-9]{64}\z/D', $value))) {
                    throw new RuntimeException('context-field');
                }
            }
            $context['method'] = $method; $context['url'] = $uri;
            self::verified_proof($context, $secret);
            return $context;
        } catch (Throwable $error) { return self::error($error); }
    }

    /** Encode actual intent IDs only. NONE is not a clean/no-work authorization. */
    public static function receipt(array $context, $state, array $transactions, $secret)
    {
        try {
            self::verified_proof($context, $secret);
            if (!in_array($state, array('none', 'dirty', 'scope'), true) || !array_is_list($transactions)
                || ('dirty' === $state) !== !empty($transactions) || count($transactions) > 0xffffffff) {
                throw new RuntimeException('receipt-state');
            }
            $pairs = array();
            foreach ($transactions as $pair) {
                if (!is_array($pair) || count($pair) !== 2 || array_diff(array_keys($pair), array('tag', 'transaction'))
                    || !is_string($pair['tag'] ?? null) || !is_string($pair['transaction'] ?? null)
                    || !preg_match('/\A[a-f0-9]{64}\z/D', $pair['tag']) || !preg_match('/\A[a-f0-9]{64}\z/D', $pair['transaction'])) {
                    throw new RuntimeException('receipt-pair');
                }
                $identity = $pair['tag'] . $pair['transaction'];
                if (isset($pairs[$identity])) { throw new RuntimeException('receipt-duplicate-pair'); }
                $pairs[$identity] = array('tag' => $pair['tag'], 'transaction' => $pair['transaction']);
            }
            ksort($pairs, SORT_STRING);
            $version = $context['schemaVersion'] ?? null;
            $frame = self::lp('ultracache-mutation-response-v' . $version) . self::lp($context['proof']);
            $frame .= self::lp($state) . pack('N', count($pairs));
            foreach ($pairs as $pair) { $frame .= self::lp($pair['tag']) . self::lp($pair['transaction']); }
            $value = array('schemaVersion' => $version, 'state' => $state, 'transactions' => array_values($pairs));
            $value['mac'] = hash_hmac('sha256', $frame, self::key($secret));
            return base64_encode(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (Throwable $error) { return self::error($error); }
    }

    private static function verified_proof(array $context, $secret)
    {
        $method = $context['method'] ?? null; $uri = $context['url'] ?? null;
        if (!is_string($method) || !preg_match("/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $method)
            || !is_string($uri) || !str_starts_with($uri, '/') || preg_match('/[\x00-\x20\x7F#]/', $uri)) {
            throw new RuntimeException('context-request');
        }
        $version = $context['schemaVersion'] ?? null;
        if (1 !== $version) { throw new RuntimeException('context-version'); }
        $frame = self::lp('ultracache-mutation-request-v' . $version);
        foreach (self::FIELDS as $field) {
            if (!is_string($context[$field] ?? null)) { throw new RuntimeException('context-field'); }
            $frame .= self::lp($context[$field]);
        }
        $frame .= self::lp($method) . self::lp($uri);
        if (!is_string($context['proof'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $context['proof'])
            || !hash_equals(hash_hmac('sha256', $frame, self::key($secret)), $context['proof'])) { throw new RuntimeException('context-proof'); }
    }

    /** Flat scalar wire schema: reject duplicate keys even when JSON-escaped. */
    private static function flat_context($json, $nested_context = false)
    {
        $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($value) || !preg_match('/\A\s*\{/', $json, $opening)) { throw new RuntimeException('context-json'); }
        $offset = strlen($opening[0]); $seen = array();
        $quoted = '"(?:[^"\\\\]|\\\\.)*"';
        $object = '\{(?:[^{}"]|' . $quoted . ')*\}';
        $pattern = '~\G\s*(?<key>' . $quoted . ')\s*:\s*(?<value>' . $quoted . '|[12]'
            . ($nested_context ? '|' . $object : '') . ')\s*(?<end>[,}])~s';
        do {
            if (1 !== preg_match($pattern, $json, $part, 0, $offset)) { throw new RuntimeException('context-json-scalar'); }
            $key = json_decode($part['key'], true, 8, JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) { throw new RuntimeException('context-duplicate-field'); }
            if ('{' === $part['value'][0]) {
                $allowed = is_array($nested_context) ? $nested_context : array('context');
                if (!$nested_context || !in_array($key, $allowed, true)) { throw new RuntimeException('context-json-nested'); }
                self::flat_context($part['value']);
            }
            $seen[$key] = true; $offset += strlen($part[0]);
        } while ('}' !== $part['end']);
        if (preg_match('/\S/', substr($json, $offset))) { throw new RuntimeException('context-json-trailing'); }
        return $value;
    }

    private static function lp($value)
    {
        if (strlen($value) > 0xffffffff) { throw new RuntimeException('context-framing'); }
        return pack('N', strlen($value)) . $value;
    }

    private static function key($secret)
    {
        if (!is_string($secret) || '' === $secret) { throw new RuntimeException('context-credential'); }
        return hash_hmac('sha256', 'ultracache-mutation-key-v1', $secret, true);
    }

    private static function error(Throwable $error)
    {
        return new WP_Error('ultracache_mutation_wire', 'The request-bound cache mutation message could not be verified or encoded.',
            array('reason' => $error->getMessage()));
    }
}
