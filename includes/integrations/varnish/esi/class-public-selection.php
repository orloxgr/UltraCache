<?php
/** One authenticated original-route operation selects an actual public publication. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Varnish_Public_Selection
{
    private static $entry = null;
    private static $snapshot = null;
    private static $payload = null;
    private static $native = true;
    private static $parts = array();
    private static $ready = false;
    private static $streaming = false;
    private static $reuse_candidate = null;
    private static $source_decline = null;
    private static $resolved_projection = null;
    private static $inline_input_projection = null;
    private static $guest_compiling = false;

    public static function is_request() { return is_array(self::$entry); }
    public static function is_guest_request()
    {
        // The combined operation renders the actual owner's fragments first.
        // Guest nonce/identity handling is scoped to the optional compilation.
        return self::is_request() && !empty(self::$entry['guest'])
            && (!self::is_personal_request() || self::$guest_compiling);
    }
    public static function is_personal_request() { return self::is_request() && true === (self::$entry['personalSelection'] ?? false); }
    public static function is_public_source() { return self::is_request() && true === (self::$entry['publicSource'] ?? false); }
    public static function is_resolver() { return self::is_request() && 'resolver-v1' === (self::$entry['sourceRole'] ?? null); }
    public static function is_inline_request() { return self::is_request() && true === (self::$entry['inlineSelection'] ?? false); }
    public static function is_private_fallback() { return self::is_request() && !empty(self::$entry['privateFallback']); }
    public static function awaits_route() { return self::is_request() && (!self::$ready || self::is_private_fallback()); }
    public static function needs_cookie_lifecycle()
    {
        return true === (self::$snapshot['snapshot']['metadata']['esi']['cookieDelivery'] ?? false);
    }

    public static function begin()
    {
        if ('public-select' !== ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_PHASE')) { return; }
        $settings = Ultra_Cache_WP::get_settings();
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $server = ultracache_varnish_backend_features_expand($_SERVER);
        if (false === $server) { ultracache_varnish_delivery_refuse(403, 'public-selection-binding'); }
        foreach (array('REQUEST_METHOD', 'REQUEST_URI', 'HTTP_X_ULTRACACHE_DELIVERY_PHASE',
            'HTTP_X_ULTRACACHE_DELIVERY_VERSION', 'HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SELECTION_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_REQUEST', 'HTTP_X_ULTRACACHE_DELIVERY_ORIGINAL_URL',
            'HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION', 'HTTP_X_ULTRACACHE_DELIVERY_POLICY',
            'HTTP_X_ULTRACACHE_DELIVERY_WORDPRESS_POLICY', 'HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SELECTION_ACTIONS',
            'HTTP_X_ULTRACACHE_DELIVERY_PUBLIC_SELECTION_SCOPE') as $name) {
            $server[$name] = ultracache_server_value($name);
        }
        $entry = ultracache_varnish_public_selection_entry($server, $connection['key'], $settings['cookie_policy_digest'],
            Ultra_Cache_Public_Selection_Registration::scope());
        if (!is_array($entry) || 'http' !== $connection['mode']) {
            header('Content-Type: application/vnd.ultracache.delivery+json');
            ultracache_varnish_delivery_refuse(403, 'public-selection-binding');
        }
        foreach (($entry['expectedProjection']['cookieValues'] ?? array()) as $row) {
            // Actions is the registered provider-name subset. Generic issuers can
            // introduce another actual Variant name; current WP policy owns it.
            if ('variant' !== (ultracache_cookie_policy_rule_for_name($row['name'], (array) $settings['cookie_policy_rules'])['action'] ?? 'shared')) {
                ultracache_varnish_delivery_refuse(403, 'public-projection-policy');
            }
        }
        $entry = Ultra_Cache_Guest_Publication::entry($entry);
        if (!is_array($entry)) { ultracache_varnish_delivery_refuse(403, 'guest-publication-binding'); }
        self::$entry = $entry;
        if (self::is_inline_request()) {
            if (!self::is_guest_request()) { ultracache_varnish_delivery_refuse(403, 'inline-guest-binding'); }
            $values = ultracache_page_cache_public_cookie_values((array) $settings['cookie_policy_rules'],
                (array) $_COOKIE, ultracache_server_value('HTTP_COOKIE'), false);
            $rows = array();
            foreach ($values as $name => $value) { $rows[] = array('name' => (string) $name, 'valueBase64' => $value); }
            self::$inline_input_projection = array('version' => 1, 'bucket' => 'html',
                'locale' => ultracache_varnish_esi_get_current_locale(), 'language' => ultracache_varnish_esi_get_current_language(),
                'cookieValues' => $rows);
        }
        if (self::is_public_source() || self::is_resolver()) {
            // The complete-guest transport expands ESI; it is a different owner.
            if (self::is_guest_request() && !self::is_inline_request()) { ultracache_varnish_delivery_refuse(403, 'conflicting-source-role'); }
            // Only parent work receives a Variant-only Cookie projection. The
            // resolver keeps the original visitor input and actual issuer authority.
            $source_names = ultracache_page_cache_cookie_policy_request_names((array) $_COOKIE, ultracache_server_value('HTTP_COOKIE'));
            $non_public = array_filter($source_names, static function ($name) use ($settings) {
                return 'variant' !== (ultracache_cookie_policy_rule_for_name($name, (array) $settings['cookie_policy_rules'])['action'] ?? 'shared');
            });
            if (self::is_public_source() && ($non_public || '' !== ultracache_server_value('HTTP_AUTHORIZATION')
                || isset($_SERVER['PHP_AUTH_USER']) || isset($_SERVER['PHP_AUTH_PW'])
                || (1 !== (self::$entry['projectionVersion'] ?? null)
                    && Ultra_Cache_Public_Variants::requires_resolution((array) $settings['cookie_policy_rules'])))) {
                self::decline_source('public-projection-required'); exit;
            }
            self::guard_source_request();
            add_action('parse_request', array(__CLASS__, 'guard_source_route'), PHP_INT_MIN);
            add_action('init', array(__CLASS__, 'guard_source_request'), PHP_INT_MIN);
            add_action('wp_loaded', array(__CLASS__, 'guard_source_request'), PHP_INT_MIN);
            add_action('wp', array(__CLASS__, 'guard_source_page'), PHP_INT_MIN);
        }
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        add_filter('ultracache_esi_enabled', array(__CLASS__, 'native_document'), PHP_INT_MAX);
        add_filter('ultracache_esi_private_enabled', array(__CLASS__, 'native_document'), PHP_INT_MAX);
        // Ordinary I/O chunking lets an actual non-HTML download remain a
        // stream. It is not a response-size limit and does not reject bytes.
        ob_start(array(__CLASS__, 'finish'), 8192);
        add_filter('template_include', array(__CLASS__, 'choose_delivery'), PHP_INT_MAX);
        add_action('shutdown', array(__CLASS__, 'prepare'), 0);
    }

    public static function native_document($enabled) { return self::is_request() && self::$native ? false : $enabled; }

    /** HTML-source work must not dispatch a second API or action callback. */
    public static function guard_source_request()
    {
        if (!self::is_public_source() && !self::is_resolver()) { return; }
        $reason = '';
        if (!defined('WP_USE_THEMES') || !WP_USE_THEMES || is_admin() || wp_doing_ajax() || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            $reason = 'non-template-request';
        } else {
            $inspection = Ultra_Cache_Engine::get_instance()->inspect_url(ultracache_get_configured_site_origin() . self::$entry['originalUrl']);
            if (empty($inspection['cacheable'])) { $reason = 'request-policy:' . ($inspection['reason'] ?? 'unavailable'); }
        }
        if ('' !== $reason) { self::decline_source($reason); exit; }
    }

    public static function guard_source_route($wp)
    {
        if ((self::is_public_source() || self::is_resolver()) && !empty($wp->query_vars['rest_route'])) {
            self::decline_source('rest-request'); exit; // Before Core rest_api_loaded.
        }
    }

    public static function guard_source_page()
    {
        if (!self::is_public_source()) { return; }
        $decision = Ultra_Cache_Engine::get_instance()->public_selection_eligibility();
        if (empty($decision['cacheable'])) { self::decline_source('page-policy:' . ($decision['reason'] ?? 'unavailable')); exit; }
    }

    /** A source refusal is never a visitor document or a contained empty success. */
    private static function decline_source($reason)
    {
        self::$source_decline = ultracache_varnish_metadata_failure_reason($reason);
        if (headers_sent()) { return; }
        $remove = array('Content-Length', 'Content-Encoding', 'ETag', 'Last-Modified', 'Expires', 'Location',
            'X-UltraCache-Delivery-Prepare', 'X-UltraCache-ESI-Shared-Parent', 'X-UltraCache-Delivery-Outcome');
        if (!self::is_resolver()) { $remove = array_merge($remove, array('Set-Cookie', 'Set-Cookie2')); }
        foreach ($remove as $name) { header_remove($name); }
        status_header(409);
        if (str_contains(PHP_SAPI, 'cgi')) { header('Status: 409 Conflict'); }
        header('Cache-Control: private, no-store'); header('Surrogate-Control: no-store');
        header('Content-Length: 0');
        header('X-UltraCache-Delivery-Public-Source-Version: 1');
        header('X-UltraCache-Delivery-Public-Source-Outcome: unavailable');
        header('X-UltraCache-Delivery-Public-Source-Reason: ' . self::$source_decline);
    }

    public static function choose_delivery($template)
    {
        if (self::is_inline_request()) {
            $projection = Ultra_Cache_Public_Variants::projection(Ultra_Cache_WP::get_settings());
            if ($projection !== self::$inline_input_projection) {
                // A real issuer/locale change still needs the existing pure
                // source context. Do not mutate this request's Cookie inputs.
                self::$resolved_projection = $projection;
                exit;
            }
            self::$entry['expectedProjection'] = $projection;
        }
        // All native template_redirect callbacks (tracking, sessions, redirects)
        // run once on the original route before a public snapshot can end PHP.
        if ((!self::is_inline_request() && self::is_resolver()) || (self::is_public_source() && 1 === (self::$entry['projectionVersion'] ?? null))) {
            $projection = Ultra_Cache_Public_Variants::projection(Ultra_Cache_WP::get_settings(), self::$entry['expectedProjection'] ?? null);
            if (self::is_resolver()) {
                // This phase alone retains the visitor's original Cookie. The
                // later pure/public and personal phases receive resolved values.
                Ultra_Cache_Engine::get_instance()->remember_public_cookie_request(
                    ultracache_get_configured_site_origin() . self::$entry['originalUrl']);
            }
            if (self::is_resolver() || $projection !== self::$entry['expectedProjection']) {
                self::$resolved_projection = $projection;
                exit; // Real route callbacks completed; never enter a wrong template.
            }
        }
        if (!self::is_public_source() && isset(self::$entry['expectedProjection'])
            && Ultra_Cache_Public_Variants::projection(Ultra_Cache_WP::get_settings(), self::$entry['expectedProjection']) !== self::$entry['expectedProjection']) {
            // The personal owner cannot re-run business callbacks or use source A
            // under context B. Render its actual document in this same request.
            self::$entry['privateFallback'] = true;
        }
        // Keep existing read/buffering guards closed for the entire fallback.
        // The ordinary application renders once into our private document owner.
        if (self::is_private_fallback()) { return $template; }
        self::$ready = true;
        self::$native = false;
        $engine = Ultra_Cache_Engine::get_instance();
        $eligibility = $engine->public_selection_eligibility();
        if (self::is_public_source() && empty($eligibility['cacheable'])) {
            self::decline_source('page-policy:' . ($eligibility['reason'] ?? 'unavailable')); exit;
        }
        if (empty($eligibility['cacheable'])) { self::$native = true; }
        $engine->maybe_start_buffering();
        return $template;
    }

    /** Called by the existing verified cache reader/writer, never an alternative storage path. */
    public static function capture(array $snapshot, $file, $url, $fresh_remaining, $cache_hit = false)
    {
        if (!self::is_request() || self::$native || !is_string($snapshot['body'] ?? null)
            || !is_array($snapshot['metadata'] ?? null) || isset($snapshot['metadata']['php_session_public'])) { return false; }
        self::$snapshot = array('snapshot' => $snapshot, 'file' => $file, 'url' => $url,
            'deadline' => microtime(true) + max(0, (float) $fresh_remaining), 'cacheHit' => true === $cache_hit);
        return true;
    }

    private static function selected(array $capture, $source_only = false)
    {
        $snapshot = $capture['snapshot']; $metadata = $snapshot['metadata'];
        $public_source = self::is_public_source() || $source_only;
        // A cold collector publishes native assets before its final composition.
        // That intermediate generation can change before the personal phase,
        // even when public inputs are identical. Use the existing typed source
        // refusal/private-document fallback until the actual publication is done.
        if ($public_source && isset($metadata['processing'])
            && 'done' !== ($metadata['processing']['state'] ?? '')) {
            return new WP_Error('ultracache_public_source_preparing', 'The public HTML composition is not complete.');
        }
        $settings = Ultra_Cache_WP::get_settings();
        $context = ultracache_varnish_delivery_context($settings['cookie_policy_digest'],
            'html',
            ultracache_page_cache_public_cookie_values($settings['cookie_policy_rules'], (array) $_COOKIE, ultracache_server_value('HTTP_COOKIE')),
            ultracache_varnish_esi_get_current_locale(), ultracache_varnish_esi_get_current_language());
        $manifest = $metadata['esi']['deliveryManifest'] ?? null;
        if (!is_array($manifest) || !$manifest) {
            // Ordinary ESI publications can predate negotiation of the batch
            // transport. Their signed private includes still need real renders;
            // an absent batch manifest never means that the HTML has zero work.
            $private = Ultra_Cache_Varnish_Delivery::publication_private_fragments($snapshot['body'],
                $metadata['esi']['privateCount'] ?? 0);
            if (is_wp_error($private)) { return $private; }
            $manifest = array('version' => 2, 'url' => $capture['url'], 'context' => $context,
                'generation' => hash('sha256', $snapshot['body']), 'fragments' => $private);
            if ($private) {
                $pointer = Ultra_Cache_Varnish_Delivery::create($capture['url'], $settings, $private,
                    array('generation' => $manifest['generation']));
                if (is_wp_error($pointer)) { return $pointer; }
                $completed = Ultra_Cache_Engine::get_instance()->complete_selected_publication_manifest($capture, $pointer);
                if (is_wp_error($completed)) { return $completed; }
                $snapshot = $completed; $metadata = $completed['metadata']; $manifest = $metadata['esi']['deliveryManifest'];
            }
        }
        if (!hash_equals($manifest['generation'] ?? '', hash('sha256', $snapshot['body']))
            || !hash_equals($manifest['context']['policy'] ?? '', self::$entry['wordpressPolicyDigest'])
            || !hash_equals($manifest['url'] ?? '', ultracache_normalize_cache_significant_page_url($capture['url'], $settings))
            || $manifest['context'] !== $context) {
            return new WP_Error('ultracache_public_selection_snapshot', 'The selected publication binding changed.');
        }
        Ultra_Cache_Engine::get_instance()->remember_public_cookie_request($capture['url']);
        $locator = array('version' => 2, 'url' => $manifest['url'],
            'representation' => ultracache_varnish_delivery_digest($manifest['context']), 'generation' => $manifest['generation'],
            'fragments' => ultracache_varnish_delivery_digest($manifest['fragments']));
        $cookie_delivery = true === ($manifest['cookieDelivery'] ?? false);
        if ($cookie_delivery) { $locator['cookieDelivery'] = true; }
        $encoded = rtrim(strtr(base64_encode(wp_json_encode($locator, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $token = $encoded . '.' . ultracache_internal_sign(($manifest['fragments'] || $cookie_delivery) ? 'esi-delivery' : 'public-selection', $encoded);
        $guest_claims = array();
        $fragments = $public_source ? array() : Ultra_Cache_Varnish_Delivery::prepare_selected_fragments($manifest, $guest_claims);
        if (is_wp_error($fragments)) { return $fragments; }
        self::$reuse_candidate = !$public_source && !self::is_inline_request() && !self::is_personal_request()
            && class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)
            ? Ultra_Cache_Varnish_Backend_Mutations::candidate_for_delivery($manifest) : null;
        $updates = array();
        foreach (Ultra_Cache_Public_Variants::resolved_values() as $name => $value) {
            $action = 1 === (self::$entry['projectionVersion'] ?? null)
                ? (ultracache_cookie_policy_rule_for_name((string) $name, (array) $settings['cookie_policy_rules'])['action'] ?? 'shared')
                : (self::$entry['actions'][$name] ?? 'shared');
            if ('variant' === $action) {
                $updates[] = array('name' => $name, 'valueBase64' => null === $value ? null : base64_encode($value));
            }
        }
        $headers = array();
        $public_lines = array();
        foreach (($metadata['response_headers'] ?? array()) as $line) {
            $decoded = is_string($line) ? base64_decode($line, true) : false;
            if (is_string($decoded)) { $public_lines[] = $decoded; }
        }
        // Publications can originate through an actual proxy. Apply the same
        // representation-header boundary used by the writer and public readers;
        // adapter diagnostics/scratch fields never belong to a selected parent.
        $vary = array();
        foreach (ultracache_page_cache_capture_response_headers($public_lines) as $line) {
            $decoded = base64_decode($line, true);
            if (preg_match('/\A(?:Content-Type|WWW-Authenticate|Authorization|Proxy-Authorization):/i', $decoded)) { continue; }
            if (0 === stripos($decoded, 'Vary:')) {
                foreach (explode(',', substr($decoded, 5)) as $value) {
                    $value = trim($value); if ('' !== $value) { $vary[strtolower($value)] = $value; }
                }
                continue;
            }
            $headers[] = $decoded;
        }
        // The writer deliberately excludes this request's owned canonical Vary
        // from stored source fields. Rebuild the normal reader contract here,
        // including Cookie ownership, rather than publishing an unvaried parent.
        $rules = (array) ($settings['cookie_policy_rules'] ?? array());
        foreach (explode(',', ultracache_page_cache_html_vary( $rules)) as $value) {
            $value = trim($value); $vary[strtolower($value)] = $value;
        }
        $headers[] = 'Vary: ' . implode(', ', array_values($vary));
        $headers[] = 'X-UltraCache-Cacheable: 1';
        $headers[] = 'X-UltraCache-Page-Cacheable: 1';
        if (ultracache_page_cache_requires_cookie_vary($rules)) {
            $headers[] = 'X-UltraCache-Cookie-Settings: ' . $settings['cookie_policy_digest'];
            if (!empty($metadata['cookie_vary_owned'])) {
                $headers[] = 'X-UltraCache-Cookie-Vary: policy-only';
            }
        }
        $count = array_sum($manifest['fragments']);
        $headers[] = 'Content-Type: text/html; charset=' . get_option('blog_charset', 'UTF-8');
        if (!empty($capture['cacheHit']) && class_exists('Ultra_Cache_Part_Delivery_Preview', false)) {
            $headers = array_merge($headers, Ultra_Cache_Part_Delivery_Preview::hit_headers((array) ($metadata['public_cookies'] ?? array())));
        }
        $headers[] = 'X-UltraCache-Delivery-Prepare: ' . wp_make_link_relative(add_query_arg('ultracache_delivery', $token, site_url('/index.php')));
        $headers[] = 'X-UltraCache-ESI-Private-Count: ' . $count;
        if ($cookie_delivery) { $headers[] = 'X-UltraCache-Cookie-Delivery: 1'; }
        if ((int) ($metadata['esi']['fragmentCount'] ?? 0) > 0) {
            $headers[] = 'Surrogate-Control: content="ESI/1.0"';
            $headers[] = 'X-UltraCache-ESI: 1';
            foreach (array('Count' => 'fragmentCount', 'Public-Count' => 'publicCount', 'Unique-Count' => 'uniqueFragmentCount',
                'TTL-Min' => 'minTtl', 'TTL-Max' => 'maxTtl') as $name => $key) {
                $headers[] = 'X-UltraCache-ESI-' . $name . ': ' . max(0, (int) ($metadata['esi'][$key] ?? 0));
            }
        }
        if ($count > 0) {
            $headers[] = 'X-UltraCache-ESI-Shared-Parent: 1';
        }
        $current = ultracache_page_cache_open_snapshot($capture['file']);
        $remaining = $current && hash_equals(hash('sha256', $current['body']), $manifest['generation'])
            ? max(0, (int) floor($capture['deadline'] - microtime(true))) : 0;
        // A cold collector's intermediate bytes may serve this request, but
        // must not become a durable parent/complete guest before its final write.
        if (isset($metadata['processing']) && 'done' !== ($metadata['processing']['state'] ?? '')) { $remaining = 0; }
        $result = array('policyDigest' => self::$entry['policyDigest'], 'wordpressPolicyDigest' => self::$entry['wordpressPolicyDigest'],
            'cookieUpdates' => $updates, 'manifest' => $token, 'occurrences' => $count,
            'publicParent' => array('generation' => $manifest['generation'], 'bodyBase64' => base64_encode($snapshot['body']), 'freshRemaining' => $remaining),
            'headers' => $headers, 'renderedFragments' => $fragments);
        if ($cookie_delivery) { $result['cookieDelivery'] = true; }
        if (1 === (self::$entry['projectionVersion'] ?? null)) {
            $result['resolvedPublic'] = Ultra_Cache_Public_Variants::projection($settings, self::$entry['expectedProjection'] ?? null);
            if (isset(self::$entry['expectedProjection']) && $result['resolvedPublic'] !== self::$entry['expectedProjection']) {
                return new WP_Error('ultracache_public_projection_changed', 'The public projection changed during rendering.');
            }
        }
        if ($public_source) {
            unset($result['cookieUpdates'], $result['renderedFragments']);
            $result['publicSource'] = array('version' => 1, 'role' => 'parent-v1');
            return $result; // ESI stays intact; no guest expansion or private admission.
        }
        if (self::is_inline_request() && isset($metadata['processing'])
            && 'done' !== ($metadata['processing']['state'] ?? '')) {
            // Background optimization is expected here, not a failed guest
            // operation. The inline owner delivers this parent with TTL zero.
            return $result;
        }
        $guest_result = null;
        if (self::is_guest_request() || (self::is_personal_request() && !empty(self::$entry['guest']) && $remaining > 0)) {
            self::$guest_compiling = true;
            try { $guest = Ultra_Cache_Guest_Publication::compile($result, $capture, self::$entry, $manifest, $guest_claims); }
            finally { self::$guest_compiling = false; }
            if (!is_wp_error($guest)) {
                $guest_result = array(isset($guest['publicIncludes']) ? 'guestComposition' : 'guestPublic' => $guest);
                if (!self::is_personal_request()) { return $guest_result; }
            } else {
                // This authenticated transport can still return its ordinary parent.
                // Preserve why the requested complete guest document was declined.
                header('X-UltraCache-Guest-Fallback: ' . sanitize_key($guest->get_error_code()));
                $cause = $guest->get_error_data();
                if ('ultracache_guest_nonce_identity' === $guest->get_error_code() && is_array($cause)) {
                    header('X-UltraCache-Guest-Nonce-Action: ' . sanitize_key($cause['action'] ?? ''));
                    header('X-UltraCache-Guest-Nonce-Binding: ' . (!empty($cause['identityBound']) ? 'identity'
                        : (!empty($cause['sessionBound']) ? 'session-token' : (!empty($cause['valueCurrent']) ? 'verification' : 'value'))));
                }
                if ('ultracache_guest_nonce_location' === $guest->get_error_code() && is_array($cause)) {
                    header('X-UltraCache-Guest-Nonce-Location: ' . sanitize_key($cause['action'] ?? '') . ':' . (int) ($cause['inputs'] ?? 0) . ':' . (int) ($cause['occurrences'] ?? 0));
                }
                do_action('ultracache_esi_endpoint_error', $guest, 'guest-publication');
            }
        }
        if (self::is_personal_request()) {
            // Optional nested work must not renew the selected parent or attach
            // a private reuse candidate captured before that work completed.
            $current = ultracache_page_cache_open_snapshot($capture['file']);
            $result['publicParent']['freshRemaining'] = $current
                && hash_equals($manifest['generation'], hash('sha256', $current['body']))
                && (!isset($current['metadata']['processing']) || 'done' === ($current['metadata']['processing']['state'] ?? ''))
                ? min($remaining, max(0, (int) floor($capture['deadline'] - microtime(true)))) : 0;
            if ($result['publicParent']['freshRemaining'] <= 0) { $guest_result = null; }
            // This attaches the renderer's existing candidate. Its native
            // finalizer still owns actual provider-state revalidation.
            self::$reuse_candidate = class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)
                ? Ultra_Cache_Varnish_Backend_Mutations::candidate_for_delivery($manifest) : null;
            return array('personalSelection' => array_merge(array('selectedPublic' => $result), $guest_result ?? array()));
        }
        return $result;
    }

    /** Providers may buffer output; prepare through ordinary PHP before the final wire callback. */
    public static function prepare()
    {
        if (null !== self::$source_decline) { self::decline_source(self::$source_decline); return; }
        if (null !== self::$resolved_projection || self::is_private_fallback()) { return; }
        if (self::is_resolver() && !self::is_inline_request()) {
            // Commit the refusal before SAPI finalizes the output handler's
            // status line. The handler still owns suppression of every byte.
            self::decline_source('public-projection-unavailable');
            return;
        }
        Ultra_Cache_Engine::get_instance()->flush_final_page_output_buffer_on_shutdown();
        if (self::$snapshot) {
            $source = self::is_inline_request() ? self::selected(self::$snapshot, true) : null;
            self::$payload = self::selected(self::$snapshot);
            if (self::is_inline_request() && is_array(self::$payload)) {
                $guest_key = isset(self::$payload['guestComposition']) ? 'guestComposition' : 'guestPublic';
                if (isset(self::$payload[$guest_key]) && is_array($source)) {
                    self::$payload = array('inlineSelection' => array('sourcePublic' => $source,
                        $guest_key => self::$payload[$guest_key]));
                } elseif (!isset(self::$payload[$guest_key])) {
                    // This original visitor can use the current parent and its
                    // rendered parts even while background optimization owns a
                    // later generation. Never retain this intermediate response.
                    self::$payload['publicParent']['freshRemaining'] = 0;
                    self::$payload = array('inlineSelection' => array('selectedPublic' => self::$payload));
                } else {
                    self::$payload = $source; // Preserve a real source error.
                }
            }
        }
        if (self::is_public_source() && (!self::$snapshot || is_wp_error(self::$payload))) {
            self::decline_source(is_wp_error(self::$payload) ? self::$payload->get_error_code() : 'public-snapshot-unavailable');
        }
    }

    public static function finish($bytes, $phase)
    {
        if (!self::is_inline_request() && (self::is_public_source() || self::is_resolver()) && null === self::$resolved_projection) {
            foreach (headers_list() as $field) {
                if (0 === stripos($field, 'Content-Type:') && !preg_match('~\Atext/html(?:\s*;|\z)~i', trim(substr($field, 13)))) {
                    self::$source_decline = 'non-html-response';
                }
            }
            if (null !== self::$source_decline) {
                if ($phase & PHP_OUTPUT_HANDLER_FINAL) { self::decline_source(self::$source_decline); }
                return '';
            }
        }
        if (self::$streaming) { return ($phase & PHP_OUTPUT_HANDLER_CLEAN) ? '' : $bytes; }
        if (!self::$snapshot && !self::$payload && !($phase & PHP_OUTPUT_HANDLER_CLEAN)) {
            foreach (headers_list() as $field) {
                $type = 0 === stripos($field, 'Content-Type:') ? trim(substr($field, 13)) : '';
                if ('' !== $type && !preg_match('~\Atext/html(?:\s*;|\z)~i', $type)) {
                    self::$streaming = true;
                    $prefix = implode('', self::$parts); self::$parts = array();
                    return $prefix . $bytes;
                }
            }
        }
        if (0 === ($phase & PHP_OUTPUT_HANDLER_CLEAN)) { self::$parts[] = $bytes; }
        if (0 === ($phase & PHP_OUTPUT_HANDLER_FINAL)) { return ''; }
        $body = implode('', self::$parts); self::$parts = array();
        $envelope = array('schemaVersion' => 1, 'requestId' => self::$entry['requestId'], 'originalUrl' => self::$entry['originalUrl']);
        if (null !== self::$resolved_projection) { $envelope['resolvedPublic'] = self::$resolved_projection; }
        elseif (is_wp_error(self::$payload)) { $envelope['error'] = self::$payload->get_error_code(); }
        elseif (is_array(self::$payload) && isset(self::$payload['inlineSelection'])) { $envelope['inlineSelection'] = self::$payload['inlineSelection']; }
        elseif (is_array(self::$payload) && isset(self::$payload['personalSelection'])) {
            $envelope['personalSelection'] = self::$payload['personalSelection'];
            if (is_array(self::$reuse_candidate)) { $envelope['reuseCandidate'] = self::$reuse_candidate; }
        }
        elseif (is_array(self::$payload) && isset(self::$payload['guestPublic'])) { $envelope['guestPublic'] = self::$payload['guestPublic']; }
        elseif (is_array(self::$payload) && isset(self::$payload['guestComposition'])) { $envelope['guestComposition'] = self::$payload['guestComposition']; }
        elseif (is_array(self::$payload)) {
            $envelope['selectedPublic'] = self::$payload;
            if (is_array(self::$reuse_candidate)) { $envelope['reuseCandidate'] = self::$reuse_candidate; }
        }
        else {
            $type = 'text/html; charset=' . get_option('blog_charset', 'UTF-8');
            foreach (headers_list() as $field) { if (0 === stripos($field, 'Content-Type:')) { $type = trim(substr($field, 13)); } }
            $status = (int) http_response_code();
            $envelope['privateDocument'] = array('status' => $status >= 200 && $status <= 599 ? $status : 200,
                'contentType' => $type, 'bodyBase64' => base64_encode(in_array($status, array(204, 304), true) ? '' : $body));
            if (self::is_inline_request()) {
                $envelope['inlineSelection'] = array('privateDocument' => $envelope['privateDocument']);
                unset($envelope['privateDocument']);
            } elseif (self::is_personal_request()) {
                $envelope['personalSelection'] = array('privateDocument' => $envelope['privateDocument']);
                unset($envelope['privateDocument']);
            }
        }
        $json = wp_json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!headers_sent()) {
            foreach (array('Content-Length', 'Content-Encoding', 'ETag', 'Last-Modified', 'Expires', 'X-UltraCache-Delivery-Prepare', 'X-UltraCache-ESI-Shared-Parent') as $name) { header_remove($name); }
            status_header(200); header('Content-Type: application/vnd.ultracache.delivery+json');
            if (self::is_public_source()) {
                header_remove('Set-Cookie'); header_remove('Set-Cookie2');
                header('X-UltraCache-Delivery-Public-Source-Version: 1');
                header('X-UltraCache-Delivery-Public-Source-Outcome: ' . (null !== self::$resolved_projection ? 'resolved' : 'captured'));
            }
            if (isset($envelope['inlineSelection'])) {
                foreach (array('X-UltraCache-Delivery-Public-Source-Version', 'X-UltraCache-Delivery-Public-Source-Outcome',
                    'X-UltraCache-Delivery-Public-Source-Reason', 'X-UltraCache-Delivery-Guest-Publication-Version') as $field) { header_remove($field); }
                header('X-UltraCache-Delivery-Inline-Selection-Version: 1');
            } elseif (self::is_resolver()) {
                // Keep every actual visitor-owned issuer field; source work never
                // promotes its own Set-Cookie into the resolver's authority.
                header('X-UltraCache-Delivery-Public-Source-Version: 1');
                header('X-UltraCache-Delivery-Public-Source-Outcome: resolved');
            }
            // Keep the application's actual Location in the request-owned handoff.
            // CGI must not turn the transport's HTTP 200 back into an implicit 302.
            if (str_contains(PHP_SAPI, 'cgi')) { header('Status: 200 OK'); }
            header('Cache-Control: private, no-store, max-age=0'); header('Surrogate-Control: no-store');
            header('X-UltraCache-Delivery-Public-Selection-Version: 1');
            if (self::is_personal_request()) {
                // Issuer cookies belong to this actual request, never to the
                // optional cacheable guest candidate nested in its envelope.
                header_remove('X-UltraCache-Delivery-Guest-Publication-Version');
                header('X-UltraCache-Delivery-Personal-Version: 1');
            }
            if (isset($envelope['guestPublic']) || isset($envelope['guestComposition'])) {
                // Actual issuer work was captured for its separate browser request.
                // This authenticated public fill carries no visitor cookie fields.
                header_remove('Set-Cookie'); header_remove('Set-Cookie2');
                header('X-UltraCache-Delivery-Guest-Publication-Version: 1');
            }
            // A selected parent includes every manifest render. A native complete
            // document needs its actual successful status; an error envelope or
            // encoding failure never proves successful private delivery.
            if (!self::is_public_source() && !self::is_resolver()) {
                $delivered = $envelope['personalSelection'] ?? $envelope;
                Ultra_Cache_Varnish_Delivery::send_delivery_outcome(is_string($json)
                    && (isset($delivered['selectedPublic']) || (isset($delivered['privateDocument'])
                        && $delivered['privateDocument']['status'] >= 200 && $delivered['privateDocument']['status'] < 400)));
            } else { header_remove('X-UltraCache-Delivery-Outcome'); }
        }
        return is_string($json) ? $json : '';
    }
}

add_action('plugins_loaded', array('Ultra_Cache_Varnish_Public_Selection', 'begin'), PHP_INT_MAX);
