<?php
/** Browser fragment operations share the existing registry, renderer and private claims. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Fragment_Operation_Trait
{
    private static $fragment_operation = null;
    private static $fragment_json = null;
    private static $fragment_status = 503;

    public static function is_fragment_operation() { return null !== self::$fragment_operation; }
    public static function fragment_uses_sql() { return self::is_fragment_operation() && !self::$fragment_operation['native']; }
    public static function fragment_uses_native() { return self::is_fragment_operation() && (bool) self::$fragment_operation['native']; }

    /** Verify the public placement before restoring its route; descriptor registration occurs later. */
    public static function begin_fragment_operation()
    {
        if (!array_key_exists('ultracache_fragment_delivery', $_GET)) { return; }
        $server = ultracache_varnish_backend_features_expand($_SERVER);
        if (false === $server) { self::fragment_error_response(403, 'context-unavailable'); }
        $uri = (string) ($server['REQUEST_URI'] ?? '');
        $parts = wp_parse_url($uri);
        $route = wp_make_link_relative(site_url('/index.php'));
        $query = is_array($parts) ? explode('&', $parts['query'] ?? '') : array();
        $pair = count($query) >= 1 && count($query) <= 2 ? explode('=', $query[0], 2) : array();
        $token = count($pair) === 2 && $pair[0] === 'ultracache_fragment_delivery' ? rawurldecode($pair[1]) : null;
        $subset = null;
        if (count($query) === 2) {
            $selection = explode('=', $query[1], 2);
            if (count($selection) !== 2 || $selection[0] !== 'ultracache_fragment_subset') {
                self::fragment_error_response(404, 'context-unavailable');
            }
            $subset = rawurldecode($selection[1]);
        }
        $decoded = ($server['REQUEST_METHOD'] ?? '') === 'GET' && ($parts['path'] ?? '') === $route
            ? self::decode_fragment_batch($token, false, $subset) : self::error('fragment_batch_route');
        if (is_wp_error($decoded)) { self::fragment_error_response(404, 'context-unavailable'); }
        $public = 'public' === ($decoded['scope'] ?? '');
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $native = null;
        if (isset($server['HTTP_X_ULTRACACHE_DELIVERY_PHASE'])) {
            $required = array('HTTP_X_ULTRACACHE_DELIVERY_VERSION' => '1', 'HTTP_X_ULTRACACHE_DELIVERY_PHASE' => 'fragment-prepare',
                'HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_CACHE_VERSION' => '1',
                'HTTP_X_ULTRACACHE_FRAGMENT_DELIVERY_VERSION' => '1', 'HTTP_X_ULTRACACHE_DELIVERY_ORIGINAL_URL' => $uri,
                'HTTP_X_ULTRACACHE_DELIVERY_MANIFEST' => $token,
                'HTTP_X_ULTRACACHE_FRAGMENT_DELIVERY_REQUEST_DIGEST' => $decoded['requestDigest']);
            $valid = !empty($connection['enabled']) && 'http' === $connection['mode'] && '' !== $connection['key']
                && is_string($server['HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'] ?? null)
                && hash_equals($connection['key'], $server['HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'])
                && preg_match('/\A[1-9][0-9]*\z/D', $server['HTTP_X_ULTRACACHE_DELIVERY_REQUEST'] ?? '');
            foreach ($required as $key => $value) { $valid = $valid && ($server[$key] ?? null) === $value; }
            if ($public) { $valid = $valid && '1' === ($server['HTTP_X_ULTRACACHE_VCL_FRAGMENT_PUBLIC_SEED_VERSION'] ?? null); }
            if (!$valid) { self::fragment_error_response(403, 'context-unavailable'); }
            if (($server['HTTP_X_ULTRACACHE_FRAGMENT_CACHING_ENABLED'] ?? null) !== (ultracache_fragment_caching_enabled() ? '1' : '0')) {
                self::fragment_error_response(409, 'fragment-disabled');
            }
            $native = array('requestId' => $server['HTTP_X_ULTRACACHE_DELIVERY_REQUEST'], 'originalUrl' => $uri);
        } elseif ($public) {
            // A signed public plan is metadata, not client authorization to
            // execute a native fill or to access the private operation grammar.
            self::fragment_error_response(403, 'context-unavailable');
        } elseif (!Ultra_Cache_Public_Selection_Registration::sql_fragment_transport_is_available($connection)) {
            // Native-capable/unknown proxies cannot fall back to a shadow SQL cache.
            // An authenticated Basic endpoint has no native fragment transport;
            // its Ajax components use the existing standalone application owner.
            self::fragment_error_response(503, 'fragment-disabled');
        }
        self::$fragment_operation = array('token' => $token, 'batch' => $decoded, 'native' => $native);
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        ob_start(array(__CLASS__, 'finish_fragment_operation'));
        // Before Core's wp_magic_quotes: restore raw route/query bytes once.
        $_SERVER['REQUEST_URI'] = $decoded['sourceUrl'];
        $_SERVER['QUERY_STRING'] = (string) wp_parse_url($decoded['sourceUrl'], PHP_URL_QUERY);
        parse_str($_SERVER['QUERY_STRING'], $source_query);
        $_GET = $source_query; $_REQUEST = array_merge($_POST, $_GET);
    }

    public static function serve_fragment_operation()
    {
        if (!self::is_fragment_operation()) { return; }
        $batch = self::validate_fragment_batch(self::$fragment_operation['token'], Ultra_Cache_WP::get_settings(),
            array(), self::$fragment_operation['batch']['subset']);
        if (is_wp_error($batch)) { self::fragment_error_response(409, 'context-unavailable'); }
        $manifest = array('context' => $batch['context'], 'fragments' => $batch['fragments']);
        $public = 'public' === ($batch['scope'] ?? '');
        self::$preparing = true;
        try { $result = $public ? Ultra_Cache_WP::instance()->render_public_fragment_operation_fragments($manifest)
            : Ultra_Cache_WP::instance()->render_fragment_operation_fragments($manifest); }
        catch (Throwable $error) { $result = new WP_Error('ultracache_fragment_failed', 'Fragment processing failed.'); }
        finally { self::$preparing = false; }
        if (is_wp_error($result)) { self::fragment_error_response(503, 'renderer-failed'); }
        if ($public) {
            if (!self::fragment_uses_native() || !self::public_seed_is_declared()) { self::fragment_error_response(403, 'context-unavailable'); }
            $native = self::$fragment_operation['native'];
            $response = array('schemaVersion' => 2, 'requestId' => $native['requestId'], 'originalUrl' => $native['originalUrl'],
                'requestDigest' => $batch['requestDigest'], 'renderedFragments' => array(), 'failedFragments' => array(),
                'publicFragmentsVersion' => 1, 'renderedPublicFragments' => $result['renderedPublicFragments'],
                'failedPublicFragments' => $result['failedPublicFragments']);
        } elseif (self::fragment_uses_native()) {
            $authority = self::qualify_fragment_authority($result['renderedFragments'],
                $result['claims'], $manifest);
            $native = self::$fragment_operation['native'];
            $response = array('schemaVersion' => 2, 'requestId' => $native['requestId'], 'originalUrl' => $native['originalUrl'],
                'requestDigest' => $batch['requestDigest'], 'renderedFragments' => $result['renderedFragments'],
                'failedFragments' => $result['failedFragments']);
            if (is_array($authority)) {
                $response['authority'] = $authority;
                $reuse = Ultra_Cache_Public_Selection_Registration::fragment_reuse_is_registered()
                    ? Ultra_Cache_Varnish_Backend_Mutations::fragment_reuse_admission($result['claims'], $authority) : null;
                if (is_array($reuse)) { $response['reuseAdmission'] = $reuse; }
            }
        } else {
            $results = array();
            foreach ($result['renderedFragments'] as $fragment) {
                $results[] = array('url' => $fragment['url'], 'status' => 200, 'html' => $fragment['html'],
                    'cacheScope' => $fragment['cacheScope'] ?? 'none');
            }
            foreach ($result['failedFragments'] as $fragment) {
                $results[] = array('url' => $fragment['url'], 'status' => $fragment['status'], 'error' => array('code' => $fragment['code']));
            }
            $response = array('schemaVersion' => 1, 'results' => $results);
        }
        self::$fragment_json = wp_json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::$fragment_status = is_string(self::$fragment_json) ? 200 : 503;
        exit;
    }

    /** An application claim becomes reusable only through the existing native dependency owner. */
    private static function qualify_fragment_authority(array &$fragments, array $claims, array $manifest)
    {
        $eligible = array();
        foreach ($fragments as &$fragment) {
            $claim = $claims[$fragment['url']] ?? null;
            $identity = is_array($claim) ? ($claim['identity'] ?? array()) : array();
            $anonymous = 'anonymous' === ($identity['identityState'] ?? null)
                && array_key_exists('owner', $identity) && null === $identity['owner'];
            $stateless = $anonymous && array() === ($identity['tags'] ?? null);
            if (!isset($fragment['cache']) || !is_array($claim) || (empty($identity['tags']) && !$stateless)
                || $fragment['cache'] !== $claim['cache']) { unset($fragment['cache']); continue; }
            if ($anonymous && ($stateless || Ultra_Cache_Public_Selection_Registration::fragment_anonymous_authority_is_registered())) {
                // Anonymous content can depend on products without acquiring a
                // personal owner. Publish exactly those existing dependencies;
                // the native authority still validates each revision/writer.
                $fragment['cache']['tags'] = implode(' ', array_map(static fn($tag) => 'uc-owner-' . $tag, $identity['tags']));
                $fragment['cache']['identityState'] = 'anonymous';
                $claim['cache'] = $fragment['cache'];
            }
            $eligible[$fragment['url']] = $claim;
        }
        unset($fragment);
        if (!$eligible) { return null; }
        $owner = Ultra_Cache_Varnish_Private_Mutations::current();
        $published = $owner ? $owner->publish_fragment_generations($eligible,
            Ultra_Cache_Varnish_Backend_Mutations::capture_fragment_dependencies($manifest)) : null;
        $authority = null;
        if (is_array($published)) {
            $frames = array_values($published['authority']);
            foreach ($published['scopeAuthority'] as $scope) { $frames[] = array('scope' => $scope); }
            foreach ($frames as $facts) {
                $first = reset($facts);
                if (!is_array($first)) { continue; }
                $base = array_intersect_key($first, array_flip(array('scope', 'epoch', 'incarnation', 'scopeRevision',
                    'nativePolicy', 'wordpressPolicy', 'reusePolicy')));
                $rows = array(); $valid = count($base) === 7;
                foreach ($eligible as $url => $claim) {
                    $dependencies = array();
                    foreach ($claim['identity']['tags'] as $tag) {
                        $fact = $facts[$tag] ?? array();
                        foreach ($base as $key => $value) { $valid = $valid && ($fact[$key] ?? null) === $value; }
                        $revision = $fact['contentRevision'] ?? $fact['revision'] ?? '';
                        $generation = $fact['generation'] ?? '';
                        $valid = $valid && ($fact['tag'] ?? null) === $tag && ($fact['state'] ?? null) === 'clean'
                            && ($fact['remainingMutations'] ?? null) === 0
                            && preg_match('/\A[a-f0-9]{64}\z/D', $revision) && preg_match('/\A[a-f0-9]{64}\z/D', $generation);
                        $dependencies[] = array('tag' => $tag, 'revision' => $revision, 'generation' => $generation);
                    }
                    $rows[] = array('url' => $url, 'authority' => $dependencies);
                }
                if ($valid) { $authority = $base + array('fragments' => $rows); break; }
            }
        }
        if (null === $authority) {
            foreach ($fragments as &$fragment) { unset($fragment['cache']); }
            unset($fragment);
            if (is_wp_error($published)) { do_action('ultracache_esi_endpoint_error', $published, 'fragment-authority'); }
        }
        return $authority;
    }

    /** Query-independent components retain the existing main-query optimization. */
    public static function fragment_needs_main_query()
    {
        if (!self::is_fragment_operation()) { return true; }
        foreach (self::$fragment_operation['batch']['fragments'] as $url => $occurrences) {
            $decoded = 'public' === (self::$fragment_operation['batch']['scope'] ?? '') ? self::public_fragment($url) : self::fragment($url);
            if (is_wp_error($decoded) || !empty($decoded['definition']['needs_main_query'])) { return true; }
        }
        return false;
    }

    /** Buffer encoding only: all renderer/database work happens before the SAPI final callback. */
    public static function finish_fragment_operation($bytes, $phase)
    {
        if (!($phase & PHP_OUTPUT_HANDLER_FINAL)) { return ''; }
        if (!headers_sent()) {
            foreach (array('Content-Length', 'Content-Encoding', 'Location', 'ETag', 'Last-Modified', 'Expires', 'Pragma', 'Vary') as $header) { header_remove($header); }
            if ('public' === (self::$fragment_operation['batch']['scope'] ?? '')) { header_remove('Set-Cookie'); }
            status_header(self::$fragment_status);
            header('Content-Type: ' . (self::fragment_uses_native() && self::$fragment_status === 200
                ? 'application/vnd.ultracache.fragment-delivery+json; version=1' : 'application/json; charset=UTF-8'));
            header('Cache-Control: private, no-store, max-age=0'); header('Surrogate-Control: no-store');
            header('X-Content-Type-Options: nosniff'); header('X-UltraCache-Cacheable: 0');
            if (self::fragment_uses_native()) { header('X-UltraCache-Fragment-Delivery-Version: 1'); }
        }
        return is_string(self::$fragment_json) ? self::$fragment_json : '{"schemaVersion":1,"error":{"code":"renderer-failed"}}';
    }

    private static function fragment_error_response($status, $code)
    {
        if (self::is_fragment_operation()) {
            self::$fragment_status = $status;
            self::$fragment_json = wp_json_encode(array('schemaVersion' => 1, 'error' => array('code' => $code)));
        } else {
            status_header($status); header('Content-Type: application/json; charset=UTF-8'); header('Cache-Control: private, no-store');
            header('Surrogate-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('X-UltraCache-Cacheable: 0');
            echo wp_json_encode(array('schemaVersion' => 1, 'error' => array('code' => $code)));
        }
        exit;
    }
}
