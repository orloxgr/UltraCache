<?php
/** Pre-header composition and application-validated private fragment cache claims. */
if (!defined('ABSPATH')) { exit; }

require_once dirname(__DIR__, 3) . '/storage/class-fragment-cache.php';
require_once __DIR__ . '/class-fragment-operation-trait.php';

final class Ultra_Cache_Varnish_Delivery
{
    use Ultra_Cache_Fragment_Operation_Trait;
    private static $preparing = false;
    private static $document = false;
    private static $capture_active = false;
    private static $capture_parts = array();
    private static $private_document_entry = null;
    private static $capture_pending_private = false;
    private static $request_snapshot_prepared = false;
    private static $contained_fragment_error = false;
    private static $cookie_delivery_manifest = null;

    public static function is_preparing() { return self::$preparing; }
    public static function is_document() { return self::$document; }
    public static function is_private_document() { return null !== self::$private_document_entry; }

    /** Rendering mode only; an ordinary action never becomes a delivery envelope. */
    public static function renders_private_document()
    {
        // Only the isolated, signed preview publication is being converted.
        // The enclosing POST still owns its private/native response afterward.
        if (class_exists('Ultra_Cache_Part_Delivery_Preview', false) && Ultra_Cache_Part_Delivery_Preview::is_preparing()) { return false; }
        return self::is_private_document() || (class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)
            && Ultra_Cache_Varnish_Backend_Mutations::is_native_action_response());
    }

    /** Only aggregate actual registered-renderer fallback in this private request. */
    public static function note_contained_fragment_error()
    {
        if (self::$preparing || self::renders_private_document()) { self::$contained_fragment_error = true; }
    }

    /** Native diagnostics consume this before delivery; never a late parent header. */
    private static function send_contained_error_diagnostic($successful)
    {
        header_remove('X-UltraCache-ESI-Error-Contained');
        if ($successful && self::$contained_fragment_error && ultracache_debug_enabled()) {
            header('X-UltraCache-ESI-Error-Contained: 1');
        }
    }

    /** Request-owned protocol result, consumed by the native continuation before storage. */
    public static function send_delivery_outcome($successful)
    {
        header_remove('X-UltraCache-Delivery-Outcome');
        self::send_contained_error_diagnostic($successful);
        if (!$successful || '1' !== (string) ultracache_server_value('HTTP_X_ULTRACACHE_VCL_DELIVERY_OUTCOME_VERSION')) { return; }
        if (self::feature_is_declared('deliveryOutcomeDeclared', 'HTTP_X_ULTRACACHE_VCL_DELIVERY_OUTCOME_VERSION')) {
            header('X-UltraCache-Delivery-Outcome: ' . (self::$contained_fragment_error ? 'degraded' : 'verified'));
        }
    }

    /** Native output is provisional until the authenticated selected manifest is checked. */
    public static function awaits_manifest() { return self::$capture_pending_private; }

    /** Reuse the same real private renderer after a verified new-entry snapshot selection. */
    public static function prepare_selected_fragments(array $manifest, array &$claims = array())
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_request() || self::$preparing) { return self::error('selection-context'); }
        self::$preparing = true;
        try {
            $fragments = Ultra_Cache_WP::instance()->render_selected_publication_fragments($manifest);
            $claims = Ultra_Cache_WP::instance()->get_varnish_private_reuse_claims();
            return $fragments;
        }
        finally { self::$preparing = false; }
    }

    /** Same provider/context owner; only declarations for an actual guest expansion. */
    public static function guest_fragment_claim(array $decoded, array $manifest, $url)
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_guest_request() || self::$preparing) { return null; }
        self::$preparing = true;
        try { return Ultra_Cache_WP::instance()->get_guest_publication_fragment_claim($decoded, $manifest, $url); }
        finally { self::$preparing = false; }
    }

    /** Compile through the same render/context owner during an authenticated guest fill. */
    public static function render_guest_fragment(array $decoded, $prepared = null)
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_guest_request() || self::$preparing) { return self::error('guest-context'); }
        self::$preparing = true;
        try { return Ultra_Cache_WP::instance()->render_guest_publication_fragment($decoded, $prepared); }
        finally { self::$preparing = false; }
    }

    /** One request-owned wire buffer, below the existing frontend engine buffer. */
    public static function begin_capture()
    {
        $entry = $GLOBALS['ultracache_varnish_delivery_entry'] ?? null;
        if (self::$capture_active || !is_array($entry) || 'prepare' !== ($entry['phase'] ?? '')
            || !self::private_document_is_declared()) { return; }
        self::$capture_active = true;
        // An application may print its whole response and exit before template_include.
        // Until the normal encoder takes ownership, render that response natively,
        // without introducing ESI directives into a complete private document.
        self::$private_document_entry = $entry;
        self::$capture_pending_private = true;
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        add_filter('ultracache_esi_enabled', array(__CLASS__, 'native_template_esi_enabled'), PHP_INT_MAX);
        add_filter('ultracache_esi_private_enabled', array(__CLASS__, 'native_template_esi_enabled'), PHP_INT_MAX);
        ob_start(array(__CLASS__, 'finish_capture'));
    }

    /** Only wire encoding runs here; all providers/templates already ran as ordinary PHP. */
    public static function finish_capture($bytes, $phase)
    {
        if (0 === ($phase & PHP_OUTPUT_HANDLER_CLEAN)) { self::$capture_parts[] = $bytes; }
        if (0 === ($phase & PHP_OUTPUT_HANDLER_FINAL)) { return ''; }
        $html = implode('', self::$capture_parts);
        self::$capture_parts = array(); self::$capture_active = false;
        if (!self::is_private_document()) { return $html; }
        $entry = self::$private_document_entry;
        try {
            $authorized = !self::$capture_pending_private
                || (!is_wp_error(self::manifest_for_entry($entry)) && self::private_document_is_declared());
            $status = (int) http_response_code();
            $content_type = 'text/html; charset=' . get_option('blog_charset', 'UTF-8');
            foreach (headers_list() as $field) {
                if (0 === stripos($field, 'Content-Type:')) { $content_type = trim(substr($field, strlen('Content-Type:'))); }
            }
            $json = $authorized && $status >= 200 && $status <= 599 && !preg_match('/[\r\n\x00]/', $content_type)
                && preg_match('~\Atext/html(?:\s*;|\z)~i', $content_type)
                ? json_encode(array('schemaVersion' => 1, 'requestId' => $entry['requestId'], 'originalUrl' => $entry['originalUrl'],
                    'privateDocument' => array('status' => $status, 'contentType' => $content_type,
                        'bodyBase64' => base64_encode(in_array($status, array(204, 304), true) ? '' : $html))), JSON_UNESCAPED_SLASHES) : false;
            if (is_array(self::$cookie_delivery_manifest) && $authorized && $status >= 200 && $status < 300
                && preg_match('~\Atext/html(?:\s*;|\z)~i', $content_type)
                && '' === Ultra_Cache_WooCommerce_Application_State::private_reason_for_manifest(self::$cookie_delivery_manifest)
                && '' === Ultra_Cache_ESI_Comments::private_reason() && '' === Ultra_Cache_ESI_User_Switching::private_reason()
                && '' === Ultra_Cache_ESI_WCML::private_reason() && '' === Ultra_Cache_ESI_YITH_Wishlist::private_reason()
                && '' === Ultra_Cache_ESI_WordPress_Parts::private_reason()
                && self::cookie_delivery_is_declared()) {
                // The actual template/footer/shutdown issuer has run. Its newly
                // rendered body is request-owned; reuse only the selected public
                // snapshot and keep every Set-Cookie on this private response.
                self::$preparing = true; self::$document = false;
                $prepared = Ultra_Cache_WP::instance()->prepare_varnish_delivery_fragments(self::$cookie_delivery_manifest, $entry);
                $json = is_wp_error($prepared) ? false : $prepared;
            }
            if (!headers_sent()) {
                foreach (array('Content-Length', 'Content-Encoding', 'ETag', 'Last-Modified', 'Expires',
                    'X-UltraCache-ESI-Shared-Parent', 'X-UltraCache-Delivery-Prepare', 'X-UltraCache-Delivery-Parent-Source',
                    'X-UltraCache-Delivery-Recovery', 'X-UltraCache-Cookie-Delivery') as $name) { header_remove($name); }
                status_header(is_string($json) ? 200 : 500);
                // CGI otherwise treats a retained Location with an implicit
                // 200 as a 302 before Varnish can decode the original status.
                if (is_string($json) && str_contains(PHP_SAPI, 'cgi')) { header('Status: 200 OK'); }
                header('Content-Type: application/vnd.ultracache.delivery+json');
                header('Cache-Control: private, no-store, max-age=0');
                header('Surrogate-Control: no-store');
                header('X-UltraCache-Cacheable: 0');
                self::send_delivery_outcome(is_string($json) && $status >= 200 && $status < 400);
                header('X-UltraCache-Page-Cacheable: 0');
            }
            return is_string($json) ? $json : '';
        } finally {
            self::$preparing = false; self::$document = false;
            self::$private_document_entry = null; self::$capture_pending_private = false;
            self::$cookie_delivery_manifest = null;
        }
    }

    /** Dynamic ESI is unnecessary inside this already-private complete document. */
    public static function native_template_esi_enabled($enabled)
    {
        return self::renders_private_document() ? false : $enabled;
    }

    private static function private_document_is_declared()
    {
        return self::is_declared() && self::feature_is_declared('privateDocumentDeclared',
            'HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_DOCUMENT_VERSION');
    }

    private static function begin_private_document(array $entry)
    {
        if (!self::$capture_active || !self::private_document_is_declared()) {
            return self::error('private-document-unavailable');
        }
        self::$private_document_entry = $entry;
        self::$capture_pending_private = false;
        self::$preparing = true; self::$document = true;
        // Keep the authenticated complete document until PHP's final buffer
        // drain, including native shutdown/session hooks and their output.
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        add_filter('ultracache_esi_enabled', array(__CLASS__, 'native_template_esi_enabled'), PHP_INT_MAX);
        add_filter('ultracache_esi_private_enabled', array(__CLASS__, 'native_template_esi_enabled'), PHP_INT_MAX);
        return true;
    }

    /** Compose only the visitor copy after the ordinary request stored its public source. */
    public static function render_document(array $manifest)
    {
        if (self::$preparing) { return self::error('nested-document'); }
        self::$preparing = true;
        self::$document = true;
        try { return Ultra_Cache_WP::instance()->render_varnish_document_fragments($manifest); }
        catch (Throwable $error) { return self::error('document-provider-failed'); }
        finally { self::$document = false; self::$preparing = false; }
    }

    public static function request_snapshot_is_declared()
    {
        return self::$preparing && !self::$document && self::feature_is_declared('requestSnapshotDeclared',
            'HTTP_X_ULTRACACHE_DELIVERY_REQUEST_SNAPSHOT_VERSION');
    }

    public static function private_cache_is_declared()
    {
        if (!ultracache_fragment_caching_enabled()) { return false; }
        if (self::is_fragment_operation()) { return self::$preparing; }
        return self::$preparing && !self::$document && self::feature_is_declared('privateCacheDeclared',
            'HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_CACHE_VERSION');
    }

    /** A helper for integrations whose output really belongs to a validated WP session. */
    public static function wordpress_cache_claim($generation)
    {
        $id = (int) wp_validate_auth_cookie('', 'logged_in');
        $token = wp_get_session_token();
        if ($id < 1 || '' === $token || $id !== get_current_user_id()) { return null; }
        $cookie = wp_parse_auth_cookie('', 'logged_in');
        if (!is_array($cookie) || (int) ($cookie['expiration'] ?? 0) <= time()) { return null; }
        $session = WP_Session_Tokens::get_instance($id)->get($token);
        if (!is_array($session) || (int) ($session['expiration'] ?? 0) <= time()) { return null; }
        $expires = min((int) $session['expiration'], (int) $cookie['expiration']);
        return array('identity' => 'wordpress|' . $id . '|' . $token,
            'generation' => $generation, 'expires' => $expires,
            'cookieWork' => array('state' => 'none', 'validUntil' => $expires),
            'identityState' => 'personal', 'inputs' => self::private_inputs(array(LOGGED_IN_COOKIE)),
            'identityInputs' => self::private_inputs(array(LOGGED_IN_COOKIE)),
            'tags' => array(self::private_owner_tag('wordpress-user|' . $id)));
    }

    /** Explicit Private overrides reuse validated native identities, never a guessed cookie identity. */
    public static function operator_private_cache_claim(array $context, array $definition)
    {
        $generation = hash('sha256', wp_json_encode(array($definition['policy_identity'], $context,
            ultracache_server_value('HTTP_COOKIE'))));
        $claim = self::woocommerce_cache_claim($generation) ?: self::wordpress_cache_claim($generation);
        if (!is_array($claim)) { return null; }
        // Unknown render dependencies cannot authorize the proxy to bypass PHP.
        // SQL reuse remains bound to the actual full request and validated owner.
        unset($claim['identityState'], $claim['identityInputs'], $claim['inputs'], $claim['cookieWork']);
        return $claim;
    }

    /** Trusted provider inputs, separate from legacy child transport declarations. */
    public static function private_inputs(array $names = array(), array $prefixes = array())
    {
        // Native determine_current_user checks auth/secure_auth before its
        // logged_in fallback. Their absence matters as much as their presence.
        $names = array_values(array_unique(array_merge($names, array(LOGGED_IN_COOKIE, AUTH_COOKIE, SECURE_AUTH_COOKIE))));
        $prefixes = array_values(array_unique($prefixes));
        sort($names, SORT_STRING); sort($prefixes, SORT_STRING);
        return array('cookieNames' => $names, 'cookiePrefixes' => $prefixes,
            'phpMaxInputVars' => (int) ini_get('max_input_vars'));
    }

    /** Actual handler cookie plus absent/present authentication are both dependencies. */
    public static function woocommerce_inputs()
    {
        $session = function_exists('WC') && WC() ? WC()->session : null;
        if (!($session instanceof WC_Session_Handler)) { return null; }
        $properties = (array) $session;
        $cookie = $properties["\0*\0_cookie"] ?? null;
        return is_string($cookie) && '' !== $cookie ? self::private_inputs(array(LOGGED_IN_COOKIE, $cookie)) : null;
    }

    /** Existing Woo sessions use Woo's signed-cookie validation and current customer state. */
    public static function woocommerce_cache_claim($generation)
    {
        $session = function_exists('WC') && WC() ? WC()->session : null;
        if (!is_object($session) || !is_callable(array($session, 'get_session_cookie'))
            || !is_callable(array($session, 'get_customer_id')) || !is_callable(array($session, 'has_session'))
            || !$session->has_session()) { return null; }
        $cookie = $session->get_session_cookie(); // Native HMAC and expiration validation.
        if (!is_array($cookie) || !is_string($cookie[0] ?? null) || '' === $cookie[0]
            || !hash_equals((string) $session->get_customer_id(), $cookie[0]) || (int) ($cookie[1] ?? 0) <= time()) { return null; }
        // Core can renew its handler/database deadlines during initialization
        // without replacing the incoming cookie. Its old renewal threshold is
        // then no longer the current provider deadline. Keep the original
        // signed cookie's absolute expiration as a hard upper bound.
        $expiring = (int) ($cookie[2] ?? $cookie[1]);
        $expiration = (int) $cookie[1];
        if ($session instanceof WC_Session_Handler) {
            $properties = (array) $session;
            $expiring = (int) ($properties["\0*\0_session_expiring"] ?? $expiring);
            $expiration = (int) ($properties["\0*\0_session_expiration"] ?? $expiration);
        }
        $expires = min((int) $cookie[1], $expiring, $expiration);
        if ($expires <= time()) { return null; }
        $identity = 'woocommerce|' . $cookie[0];
        $tags = array(self::private_owner_tag($identity));
        if (is_user_logged_in()) {
            $wordpress = self::wordpress_cache_claim($generation);
            if (!is_array($wordpress)) { return null; }
            // A logged-in Woo customer ID is shared by that user's devices;
            // its session-bound nonces are not. Keep cart invalidation shared,
            // while isolating each authenticated browser's private objects.
            $identity .= '|' . $wordpress['identity'];
            $expires = min($expires, $wordpress['expires']);
            $tags = array_merge($tags, $wordpress['tags']);
        }
        $inputs = self::woocommerce_inputs();
        return array('identity' => $identity, 'generation' => $generation, 'expires' => $expires,
            'tags' => $tags, 'identityState' => 'personal', 'inputs' => $inputs, 'identityInputs' => $inputs,
            'cookieWork' => array('state' => 'none', 'validUntil' => $expires));
    }

    /** Stable, site-bound revocation tag; raw session IDs never leave PHP. */
    public static function private_owner_tag($identity)
    {
        // site_url() rewrites its scheme for the current request. A native
        // metadata continuation can use HTTP for the same HTTPS installation;
        // it must find the original owner's journal, not mint another tag.
        $site = defined('WP_SITEURL') ? WP_SITEURL : get_option('siteurl');
        $base = ultracache_normalize_configured_site_base($site);
        if ('' === $base) { return ''; }
        return 'uc-owner-' . ultracache_internal_sign('esi-private-owner',
            get_current_blog_id() . '|' . $base . '|' . (string) $identity);
    }

    /** The trusted integration supplies current identity, mutable state and absolute expiry. */
    public static function private_cache_claim(array $definition, array $context, array $manifest, $url, $observe_namespace = false)
    {
        if (!self::private_cache_is_declared() || 'private' !== ($definition['scope'] ?? '')
            || (int) ($definition['ttl'] ?? 0) < 1 || !is_callable($definition['cache_claim'] ?? null)) { return null; }
        $owner = class_exists('Ultra_Cache_Varnish_Private_Mutations', false) ? Ultra_Cache_Varnish_Private_Mutations::current() : null;
        if ($owner && !$owner->private_body_cache_allowed()) { return null; }
        try { $claim = call_user_func($definition['cache_claim'], $context, $definition); }
        catch (Throwable $e) { return self::error('private-claim-failed'); }
        if (is_wp_error($claim)) { return $claim; }
        if (null === $claim || false === $claim) { return null; }
        if (!is_array($claim) || !is_string($claim['identity'] ?? null) || '' === $claim['identity']
            || !is_string($claim['generation'] ?? null) || '' === $claim['generation']
            || !is_int($claim['expires'] ?? null)) { return self::error('private-claim-invalid'); }
        $now = microtime(true);
        $deadline = min($claim['expires'], $now + (int) $definition['ttl']);
        if ($deadline <= $now) { return null; }
        if (!empty($definition['delivery_selectable'])) {
            $claim['contentTags'][] = Ultra_Cache_Fragment_Cache::component_tag($definition['id']);
        }
        // A public HTML rebuild does not change this provider's private state.
        // Keep representation, real owner/state and dependency revisions below.
        $payload_fields = array('blog' => get_current_blog_id(), 'site' => site_url('/'), 'fragment' => $url,
            'representation' => $manifest['context'],
            'identity' => $claim['identity'], 'state' => $claim['generation'], 'expiry' => $claim['expires'],
            'ttl' => (int) $definition['ttl']);
        $tags = ultracache_normalize_litespeed_cache_tags(array_merge(
            (array) ($claim['tags'] ?? array()), (array) ($claim['contentTags'] ?? array()), array(self::private_owner_tag($claim['identity']))));
        $identity = self::reuse_identity($claim, $tags);
        $namespace = null; $cache_read_allowed = true; $observation = null;
        $sql_generation = null;
        if (self::fragment_uses_sql()) {
            $sql = Ultra_Cache_Fragment_Cache::namespace($tags);
            if (is_wp_error($sql)) { return $sql; }
            $sql_generation = $sql['generation'];
            $payload_fields['sqlNamespace'] = $sql;
        }
        if ($owner) {
            if (!$owner->private_body_cache_allowed()) { return null; } // The provider claim may itself have performed a real write.
            $namespace = $owner->cache_namespace(is_array($identity) ? $identity['tags'] : array(), $cache_read_allowed, $observation);
            if (is_wp_error($namespace)) { return null; } // Native rendering continues; do not reuse an old body after failed observation.
            $payload_fields['authorityNamespace'] = $namespace;
        }
        $payload = wp_json_encode($payload_fields, JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) { return self::error('private-claim-encoding'); }
        return array('key' => ultracache_internal_sign('esi-private-object', $payload), 'deadline' => $deadline,
            'ownerKey' => ultracache_internal_sign('fragment-owner', $claim['identity']), 'sqlGeneration' => $sql_generation,
            'cacheReadAllowed' => $cache_read_allowed,
            'authorityNamespace' => $namespace, 'debugAuthority' => $observe_namespace ? $observation : null,
            'tags' => implode(' ', $tags), 'reuseIdentity' => $identity,
            'reuseCookieWork' => self::reuse_cookie_work($claim),
            'reuseInputs' => is_array($identity) ? self::reuse_inputs($definition, $claim, $identity) : null);
    }

    /** Real provider lifecycle bounds, separate from HTML policy and renderer TTL. */
    private static function reuse_cookie_work(array $claim)
    {
        $work = $claim['cookieWork'] ?? null;
        return is_array($work) && count($work) === 2 && 'none' === ($work['state'] ?? null)
            && is_int($work['validUntil'] ?? null) && $work['validUntil'] > time()
            && $work['validUntil'] <= $claim['expires'] ? $work : null;
    }

    private static function reuse_inputs(array $definition, array $claim, array $identity)
    {
        $inputs = $identity['identityInputs'];
        $explicit = array_key_exists('inputs', $claim);
        $declared = $explicit ? $claim['inputs'] : $inputs;
        if (!is_array($declared) || ($declared['phpMaxInputVars'] ?? null) !== $inputs['phpMaxInputVars']) { return null; }
        foreach (array('cookieNames' => 'cookie_names', 'cookiePrefixes' => 'cookie_prefixes') as $key => $legacy) {
            if (!is_array($declared[$key] ?? null)) { return null; }
            // A trusted explicit claim declares its complete render inputs.
            // Legacy transport permissions are not additional dependencies.
            // Identity inputs always remain bound; older claims retain their
            // existing transport-derived declaration when none was supplied.
            $inputs[$key] = array_merge($inputs[$key], $declared[$key], $explicit ? array() : (array) ($definition[$legacy] ?? array()));
        }
        $normalized = ultracache_esi_cookie_input_projection($inputs, '');
        return is_wp_error($normalized) ? null : $normalized['inputs'];
    }

    /** Trusted provider fact, not inferred from cookie absence or a Shared choice. */
    private static function reuse_identity(array $claim, array $tags)
    {
        $state = $claim['identityState'] ?? null;
        if (!in_array($state, array('personal', 'anonymous'), true) || !is_array($claim['identityInputs'] ?? null)) { return null; }
        $projection = ultracache_esi_cookie_input_projection($claim['identityInputs'], '');
        if (is_wp_error($projection) || $projection['inputs']['phpMaxInputVars'] !== (int) ini_get('max_input_vars')) { return null; }
        $owners = array();
        if ('personal' === $state) {
            foreach ($tags as $tag) {
                if (preg_match('/\Auc-owner-([a-f0-9]{64})\z/D', $tag, $matched)) { $owners[] = $matched[1]; }
            }
        } else {
            // Anonymous content dependencies revoke a comment/template view;
            // they never create an authenticated visitor or identity-map owner.
            foreach ($claim['contentTags'] ?? array() as $tag) {
                if (!is_string($tag) || !preg_match('/\Auc-owner-([a-f0-9]{64})\z/D', $tag, $matched)) { return null; }
                $owners[] = $matched[1];
            }
        }
        return array('identityState' => $state, 'identityInputs' => $projection['inputs'],
            'owner' => 'personal' === $state ? substr(self::private_owner_tag($claim['identity']), strlen('uc-owner-')) : null,
            'tags' => array_values(array_unique($owners)), 'validUntil' => $claim['expires']);
    }

    /** Keep raw provider fields request-local, solely to detect renderer side effects. */
    public static function cookie_headers()
    {
        return array_values(array_filter(headers_list(), static function ($field) {
            return (bool) preg_match('/\ASet-Cookie(?:2)?\s*:/i', $field);
        }));
    }

    /** Required lifecycle inputs only; unrelated cookies remain provider-owned. Values stay in memory. */
    public static function cookie_headers_for_inputs(array $headers, array $inputs)
    {
        $selected = array();
        foreach ($headers as $header) {
            if (!is_string($header) || !preg_match('/\ASet-Cookie(?:2)?\s*:\s*(.*)\z/iD', $header, $match)) { continue; }
            $pair = explode(';', $match[1], 2)[0];
            $projection = ultracache_esi_cookie_input_projection($inputs, $pair);
            if (is_wp_error($projection)) { return null; }
            if ($projection['groups']) { $selected[] = $header; }
        }
        return $selected;
    }

    /** Compute the remaining budget after all other fragments have finished. */
    public static function private_cache_descriptor(array $claim, &$body_valid_until = null)
    {
        $body_valid_until = null;
        // A renderer may emit native nonces inside its HTML. Include all
        // observed natural deadlines after every renderer has finished, so a
        // later renderer cannot leave an earlier object reusable for too long.
        $nonce_deadline = Ultra_Cache_ESI_Nonces::observed_valid_until();
        if (null !== $nonce_deadline) { $claim['deadline'] = min($claim['deadline'], $nonce_deadline); }
        $now = microtime(true);
        $remaining = max(0, (int) floor($claim['deadline'] - $now));
        if ($remaining > 0) { $body_valid_until = (int) floor($now + $remaining); }
        return $remaining > 0 ? array('key' => $claim['key'], 'ttl' => $remaining, 'tags' => $claim['tags']) : null;
    }

    /** The original public snapshot stays request-owned even if a provider invalidates its path. */
    public static function public_parent(array $manifest)
    {
        $capture = $GLOBALS['ultracache_varnish_delivery_snapshot'] ?? null;
        if (!self::request_snapshot_is_declared() || !is_array($capture)
            || !is_string($capture['snapshot']['body'] ?? null)
            || !hash_equals($manifest['generation'], (string) ($capture['manifest']['generation'] ?? ''))) {
            return self::error('request-snapshot-unavailable');
        }
        // Honor an actual application purge/replacement during provider work:
        // finish this selected response but never refill stale bytes as fresh.
        $current = isset($capture['file']) ? ultracache_page_cache_read_publication_header($capture['file']) : null;
        $selected_pointer = (string) ($capture['snapshot']['metadata']['esi']['deliveryPrepare'] ?? '');
        $current_pointer = (string) ($current['esi']['deliveryPrepare'] ?? '');
        $remaining = $current && '' !== $selected_pointer && hash_equals($selected_pointer, $current_pointer)
            ? max(0, (int) ($capture['remainingFresh'] ?? 0)) : 0;
        if (isset($capture['snapshot']['metadata']['processing'])
            && 'done' !== ($capture['snapshot']['metadata']['processing']['state'] ?? '')) { $remaining = 0; }
        self::$request_snapshot_prepared = true;
        return array('generation' => $manifest['generation'], 'bodyBase64' => base64_encode($capture['snapshot']['body']),
            'freshRemaining' => $remaining);
    }

    /** The current backend request can negotiate without rewriting older stored proof. */
    private static function authenticated_protocol_request()
    {
        if (self::fragment_uses_native()) { return true; } // Already authenticated before restoring the signed source route.
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (empty($connection['enabled']) || 'http' !== $connection['mode'] || '' === $connection['key']) { return false; }
        if ('public-select' === ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_PHASE')) {
            return class_exists('Ultra_Cache_Varnish_Public_Selection', false)
                && Ultra_Cache_Varnish_Public_Selection::is_request()
                && hash_equals($connection['key'], ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'));
        }
        $server = array();
        foreach (array('REQUEST_METHOD', 'REQUEST_URI', 'HTTP_X_ULTRACACHE_DELIVERY_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PHASE', 'HTTP_X_ULTRACACHE_DELIVERY_REQUEST',
            'HTTP_X_ULTRACACHE_DELIVERY_ORIGINAL_URL', 'HTTP_X_ULTRACACHE_DELIVERY_MANIFEST',
            'HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION') as $name) {
            $server[$name] = ultracache_server_value($name);
        }
        return is_array(ultracache_varnish_delivery_entry($server, $connection['key']));
    }

    private static function feature_is_declared($feature, $header)
    {
        if ('1' !== ultracache_server_value($header)) { return false; }
        $capability = Ultra_Cache_WP::get_varnish_esi_capability_status();
        return (!empty($capability['effective']) && !empty($capability[$feature]))
            || self::authenticated_protocol_request();
    }

    /** Public-only batches require explicit negotiation and an authenticated owner. */
    public static function public_seed_is_declared()
    {
        return '1' === ultracache_server_value('HTTP_X_ULTRACACHE_VCL_FRAGMENT_PUBLIC_SEED_VERSION')
            && (self::fragment_uses_native()
                || self::feature_is_declared('fragmentPublicSeedDeclared', 'HTTP_X_ULTRACACHE_VCL_FRAGMENT_PUBLIC_SEED_VERSION'));
    }

    /** Existing capability observation, with a request-owned authenticated negotiation. */
    public static function is_declared()
    {
        $capability = Ultra_Cache_WP::get_varnish_esi_capability_status();
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        // Admin/local credentials need their own proven site credential path;
        // never send or accept a global varnishadm secret as an origin credential.
        return !empty($connection['enabled']) && 'http' === $connection['mode'] && '' !== $connection['key']
            && ((!empty($capability['effective']) && !empty($capability['deliveryContinuationDeclared']))
                || self::authenticated_protocol_request());
    }

    /** A separately negotiated execution path, never inferred from a cookie name. */
    public static function cookie_delivery_is_declared()
    {
        $capability = Ultra_Cache_WP::get_varnish_esi_capability_status();
        return self::is_declared() && (!empty($capability['cookieDeliveryDeclared'])
            || self::feature_is_declared('cookieDeliveryDeclared', 'HTTP_X_ULTRACACHE_VCL_COOKIE_DELIVERY_VERSION'));
    }

    /** Record real source cookie work even when the saved extended proof predates it.
     * Execution still requires the authenticated, versioned cookie protocol in validate().
     */
    public static function cookie_delivery_can_be_recorded()
    {
        $capability = Ultra_Cache_WP::get_varnish_esi_capability_status();
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        return !empty($connection['enabled']) && 'http' === $connection['mode'] && '' !== $connection['key']
            && (!empty($capability['effective']) || self::authenticated_protocol_request());
    }

    private static function error($code)
    {
        return new WP_Error('ultracache_delivery_' . $code, 'The request-owned ESI delivery could not be prepared: ' . $code . '.');
    }

    /** Bind the existing public representation, excluding all private cookie values. */
    private static function context(array $settings, array $context = array())
    {
        $values = $context['public_cookies'] ?? ultracache_page_cache_public_cookie_values((array) ($settings['cookie_policy_rules'] ?? array()),
            (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
        return ultracache_varnish_delivery_context((string) ($settings['cookie_policy_digest'] ?? ''),
            $context['bucket'] ?? 'html',
            $values, $context['locale'] ?? ultracache_varnish_esi_get_current_locale(),
            $context['language'] ?? ultracache_varnish_esi_get_current_language());
    }

    /** Public placement metadata only; the actual request still supplies its owner. */
    public static function create_fragment_batch($source_url, array $settings, array $fragments, array $context = array(), $scope = 'private')
    {
        $source_url = ultracache_normalize_cache_significant_page_url($source_url, $settings);
        if ('' === $source_url || !ultracache_is_strict_frontend_loopback_url($source_url)) {
            return self::error('fragment_batch_source');
        }
        return self::encode_fragment_batch(wp_make_link_relative($source_url), self::context($settings, $context), $fragments, $scope);
    }

    /** Select only existing signed placements, preserving their exact source/context/counts. */
    public static function select_fragment_batch($token, array $urls)
    {
        $batch = self::decode_fragment_batch($token);
        if (is_wp_error($batch)) { return $batch; }
        $selected = array();
        foreach ($urls as $url) {
            if (!is_string($url) || !isset($batch['fragments'][$url])) { return self::error('fragment_batch_selection'); }
            $selected[$url] = $batch['fragments'][$url];
        }
        return self::encode_fragment_batch($batch['sourceUrl'], $batch['context'], $selected, $batch['scope'] ?? 'private');
    }

    private static function encode_fragment_batch($source_url, array $context, array $fragments, $scope = 'private')
    {
        if (!in_array($scope, array('private', 'public'), true)) { return self::error('fragment_batch_scope'); }
        ksort($fragments, SORT_STRING);
        $rows = array();
        foreach ($fragments as $url => $occurrences) { $rows[] = array('url' => $url, 'occurrences' => $occurrences); }
        $checked = self::fragment_batch_rows($rows, true, $scope);
        if (is_wp_error($checked)) { return $checked; }
        $payload = array('schemaVersion' => 'public' === $scope ? 2 : 1, 'sourceUrl' => $source_url, 'context' => $context, 'fragments' => $rows);
        if ('public' === $scope) { $payload['scope'] = 'public'; }
        $json = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) { return self::error('fragment_batch_encoding'); }
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $compact = self::compress_fragment_batch($json);
        if (is_string($compact) && strlen($compact) < strlen($encoded)) { $encoded = $compact; }
        $token = $encoded . '.' . ultracache_internal_sign('fragment-delivery-v1', $encoded);
        $url = add_query_arg('ultracache_fragment_delivery', $token, site_url('/index.php'));
        if (class_exists('Ultra_Cache_Part_Delivery_Preview', false)) { $url = Ultra_Cache_Part_Delivery_Preview::append($url); }
        return array('url' => wp_make_link_relative($url),
            'token' => $token, 'requestDigest' => self::fragment_batch_digest($token));
    }

    /** Decode once; a valid signed placement is not personal cache authorization. */
    public static function decode_fragment_batch($token, $validate_descriptors = true, $subset = null)
    {
        if (!is_string($token) || !preg_match('/\A([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/D', $token, $match)
            || !ultracache_internal_verify('fragment-delivery-v1', $match[1], $match[2])) {
            return self::error('fragment_batch_signature');
        }
        $json = self::fragment_batch_payload($match[1]);
        if (is_wp_error($json)) { return $json; }
        $payload = json_decode($json, true);
        $public = is_array($payload) && 2 === ($payload['schemaVersion'] ?? null) && 'public' === ($payload['scope'] ?? null);
        if (!is_array($payload) || count($payload) !== ($public ? 5 : 4)
            || array_diff(array_keys($payload), $public ? array('schemaVersion', 'sourceUrl', 'context', 'fragments', 'scope')
                : array('schemaVersion', 'sourceUrl', 'context', 'fragments'))
            || (!$public && 1 !== ($payload['schemaVersion'] ?? null))
            || wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== $json) {
            // Re-encoding also rejects duplicate JSON members and lossy numeric values.
            return self::error('fragment_batch_schema');
        }
        $source = $payload['sourceUrl'] ?? null;
        if (!is_string($source) || !str_starts_with($source, '/') || str_starts_with($source, '//')
            || preg_match('/[\x00-\x20\x7f#\\\\]/', $source)
            || !ultracache_is_strict_frontend_loopback_url(ultracache_get_configured_site_origin() . $source)) {
            return self::error('fragment_batch_source');
        }
        $context = $payload['context'] ?? null;
        if (!is_array($context) || count($context) !== 5
            || array_diff(array_keys($context), array('policy', 'bucket', 'cookies', 'locale', 'language'))
            || !is_string($context['policy'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $context['policy'])
            || 'html' !== ($context['bucket'] ?? null)
            || !is_string($context['cookies'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $context['cookies'])
            || !is_string($context['locale'] ?? null) || !is_string($context['language'] ?? null)) {
            return self::error('fragment_batch_context');
        }
        $fragments = self::fragment_batch_rows($payload['fragments'] ?? null, false);
        if (is_wp_error($fragments)) { return $fragments; }
        $selected = self::fragment_batch_subset($fragments, $subset);
        if (is_wp_error($selected)) { return $selected; }
        if ($validate_descriptors) {
            foreach ($selected as $url => $count) {
                $decoded = $public ? self::public_fragment($url) : self::fragment($url);
                if (is_wp_error($decoded)) { return $decoded; }
            }
        }
        $result = array('sourceUrl' => $source, 'context' => $context, 'fragments' => $selected,
            'subset' => $subset, 'requestDigest' => self::fragment_batch_digest($token, $subset));
        if ($public) { $result['scope'] = 'public'; }
        return $result;
    }

    /** Select only authenticated row positions; never accept a client-supplied URL or count. */
    private static function fragment_batch_subset(array $fragments, $subset)
    {
        if (null === $subset) { return $fragments; }
        if (!is_string($subset) || !preg_match('/\A(?:0|[1-9][0-9]*)(?:,(?:0|[1-9][0-9]*))*\z/D', $subset)) {
            return self::error('fragment_batch_subset');
        }
        $urls = array_keys($fragments); $selected = array(); $previous = -1;
        foreach (explode(',', $subset) as $value) {
            $index = (int) $value;
            if ((string) $index !== $value || $index <= $previous || !isset($urls[$index])) {
                return self::error('fragment_batch_subset');
            }
            $selected[$urls[$index]] = $fragments[$urls[$index]]; $previous = $index;
        }
        return $selected;
    }

    /** A self-contained encoding; neither a second store nor a private cache claim. */
    private static function compress_fragment_batch($json)
    {
        if (!self::fragment_batch_zlib_available()) { return null; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $native = !Ultra_Cache_Public_Selection_Registration::sql_fragment_transport_is_available($connection);
        if ($native && (!Ultra_Cache_Public_Selection_Registration::fragment_batch_compression_is_registered()
            || empty($connection['key']))) { return null; }
        $compressed = gzdeflate($json);
        if (!is_string($compressed)) { return null; }
        $length = pack('J', strlen($json));
        $mac = str_repeat("\0", 32);
        if ($native) {
            $mac = self::fragment_batch_native_mac($length, $compressed, Ultra_Cache_Public_Selection_Registration::scope(), $connection['key']);
        }
        return 'z1_' . rtrim(strtr(base64_encode(chr($native ? 1 : 0) . $length . $mac . $compressed), '+/', '-_'), '=');
    }

    private static function fragment_batch_native_mac($length, $compressed, $scope, $secret)
    {
        $domain = 'ultracache-fragment-batch-deflate-v1';
        $frame = pack('N', strlen($domain)) . $domain . pack('N', strlen($scope)) . $scope . $length . $compressed;
        $key = hash_hmac('sha256', 'ultracache-delivery-reuse-key-v1', $secret, true);
        return hash_hmac('sha256', $frame, $key, true);
    }

    private static function fragment_batch_zlib_available()
    {
        foreach (array('gzdeflate', 'inflate_init', 'inflate_add', 'inflate_get_status', 'inflate_get_read_len') as $function) {
            if (!function_exists($function)) { return false; }
        }
        return true;
    }

    /** Called only after the outer WordPress MAC has authenticated every encoded byte. */
    private static function fragment_batch_payload($encoded)
    {
        $compact = str_starts_with($encoded, 'z1_');
        $base64 = $compact ? substr($encoded, 3) : $encoded;
        $bytes = base64_decode(strtr($base64, '-_', '+/'), true);
        if (!is_string($bytes) || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $base64) {
            return self::error('fragment_batch_encoding');
        }
        if (!$compact) { return $bytes; }
        if (!self::fragment_batch_zlib_available() || strlen($bytes) < 42) { return self::error('fragment_batch_compression'); }
        $flag = ord($bytes[0]);
        $length = unpack('Jlength', substr($bytes, 1, 8))['length'];
        if (!in_array($flag, array(0, 1), true) || !is_int($length) || $length < 1
            || (0 === $flag && substr($bytes, 9, 32) !== str_repeat("\0", 32))) {
            return self::error('fragment_batch_compression');
        }
        $compressed = substr($bytes, 41);
        $stream = @inflate_init(ZLIB_ENCODING_RAW);
        if (false === $stream) { return self::error('fragment_batch_compression'); }
        $json = ''; $size = strlen($compressed);
        // Bound each output increment against the authenticated declared size.
        for ($offset = 0; $offset < $size; $offset += 256) {
            $chunk = @inflate_add($stream, substr($compressed, $offset, 256), $offset + 256 >= $size ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if (!is_string($chunk) || strlen($chunk) > $length - strlen($json)) { return self::error('fragment_batch_compression'); }
            $json .= $chunk;
            if (ZLIB_STREAM_END === inflate_get_status($stream) && $offset + 256 < $size) { return self::error('fragment_batch_compression'); }
        }
        if (strlen($json) !== $length || ZLIB_STREAM_END !== inflate_get_status($stream)
            || inflate_get_read_len($stream) !== $size) { return self::error('fragment_batch_compression'); }
        return $json;
    }

    /** Run after the existing signed locale/language context has been established. */
    public static function validate_fragment_batch($token, array $settings, array $context = array(), $subset = null)
    {
        $batch = self::decode_fragment_batch($token, true, $subset);
        if (is_wp_error($batch)) { return $batch; }
        if ($batch['context'] !== self::context($settings, $context)) { return self::error('fragment_batch_context_changed'); }
        return $batch;
    }

    public static function fragment_batch_digest($token, $subset = null)
    {
        return null === $subset ? hash('sha256', "ultracache-fragment-delivery-v1\n" . $token)
            : hash('sha256', "ultracache-fragment-delivery-subset-v1\n" . $token . "\n" . $subset);
    }

    /** Same canonical private/adaptive descriptors and counts as ESI, never a batch cache key. */
    private static function fragment_batch_rows($rows, $validate_descriptors = true, $scope = 'private')
    {
        if (!is_array($rows) || !array_is_list($rows) || !$rows) { return self::error('fragment_batch_empty'); }
        $fragments = array(); $total = 0;
        $path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 2 || array_diff(array_keys($row), array('url', 'occurrences'))
                || !is_string($row['url'] ?? null) || !is_int($row['occurrences'] ?? null) || $row['occurrences'] < 1
                || $total > PHP_INT_MAX - $row['occurrences'] || isset($fragments[$row['url']])) {
                return self::error('fragment_batch_rows');
            }
            $url = $row['url'];
            if ($validate_descriptors) {
                $decoded = 'public' === $scope ? self::public_fragment($url) : self::fragment($url);
                if (is_wp_error($decoded)) { return $decoded; }
            }
            $parts = wp_parse_url($url); $query = array();
            parse_str($parts['query'] ?? '', $query);
            if (($parts['path'] ?? '') !== $path
                || http_build_query($query, '', '&', PHP_QUERY_RFC3986) !== ($parts['query'] ?? '')) {
                return self::error('fragment_batch_canonical_uri');
            }
            $fragments[$url] = $row['occurrences']; $total += $row['occurrences'];
        }
        return $fragments;
    }

    /** A public plan must contain positively signed PUBLIC definitions, never private selectors. */
    public static function public_fragment($url)
    {
        if (!is_string($url) || !str_starts_with($url, '/') || str_starts_with($url, '//')
            || preg_match('/[\x00-\x20\x7f#\\\\]/', $url)) { return self::error('fragment_url'); }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || array_diff(array_keys($parts), array('path', 'query'))
            || ($parts['path'] ?? '') !== (string) wp_parse_url(home_url('/'), PHP_URL_PATH)) { return self::error('fragment_url'); }
        parse_str($parts['query'] ?? '', $query);
        if (count($query) !== 1 || !is_string($query['ultracache_esi'] ?? null)
            || http_build_query($query, '', '&', PHP_QUERY_RFC3986) !== ($parts['query'] ?? '')) { return self::error('fragment_query'); }
        $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token($query['ultracache_esi']);
        if (is_wp_error($decoded)) { return $decoded; }
        // The authenticated source owner deliberately disables live ESI markup
        // while collecting a document. That rendering gate is not token scope.
        if ('public' !== ($decoded['definition']['scope'] ?? '')) { return self::error('fragment_scope'); }
        $decoded['selector'] = '';
        return $decoded;
    }

    /** Decode only an existing signed private-capable registry URL; never fetch URLs. */
    public static function fragment($url)
    {
        if (!is_string($url) || '' === $url || '/' !== $url[0] || str_starts_with($url, '//')
            || preg_match('/[\x00-\x20\x7f#]/', $url)) { return self::error('fragment_url'); }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || isset($parts['host']) || isset($parts['scheme'])) { return self::error('fragment_url'); }
        parse_str((string) ($parts['query'] ?? ''), $query);
        $allowed = array('ultracache_esi', 'esi_scope', 'esi_identity');
        if (class_exists('Ultra_Cache_Part_Delivery_Preview', false)
            && Ultra_Cache_Part_Delivery_Preview::matches($query['ultracache_part_measure'] ?? null)) { $allowed[] = 'ultracache_part_measure'; }
        if (array_diff(array_keys($query), $allowed)
            || !is_string($query['ultracache_esi'] ?? null)) { return self::error('fragment_query'); }
        $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token($query['ultracache_esi']);
        if (is_wp_error($decoded)) { return $decoded; }
        if ('private' !== ($decoded['definition']['scope'] ?? '')) { return self::error('fragment_scope'); }
        $selector = $query['esi_identity'] ?? '';
        if (!is_string($selector) || ('wordpress-nonce-adaptive' === $decoded['definition']['id']
            ? ('wordpress' !== $selector || 'wordpress' !== ($decoded['context']['identity'] ?? ''))
            : ('' !== $selector || 'private' !== ($query['esi_scope'] ?? '')))) { return self::error('fragment_identity'); }
        $decoded['selector'] = $selector;
        return $decoded;
    }

    /** Recover the actual signed private work from a publication without batch metadata. */
    public static function publication_private_fragments($html, $expected_count)
    {
        $fragments = array();
        // Match the writer's local metadata view of our signed nonce directives.
        // Their stored wire form uses single quotes; never rewrite the publication.
        $html = Ultra_Cache_ESI_Nonces::metadata_html((string) $html, 'varnish', static function () {});
        preg_match_all('/<esi:include\s+src="(\/[^"<>]+)"(?:\s+onerror="continue")?\s*\/>/i', (string) $html, $matches);
        foreach ($matches[1] ?? array() as $source) {
            $url = html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
            if ('private' !== ($query['esi_scope'] ?? '') && 'wordpress' !== ($query['esi_identity'] ?? '')) { continue; }
            $decoded = self::fragment($url);
            if (is_wp_error($decoded)) { return $decoded; }
            $fragments[$url] = 1 + ($fragments[$url] ?? 0);
        }
        if (array_sum($fragments) !== (int) $expected_count) { return self::error('publication_private_coverage'); }
        ksort($fragments, SORT_STRING);
        return $fragments;
    }

    /** Manifest belongs in the existing parent publication, with its existing lifetime. */
    public static function create($url, array $settings, array $fragments, array $context = array())
    {
        $url = ultracache_normalize_cache_significant_page_url($url, $settings);
        $cookie_delivery = true === ($context['cookieDelivery'] ?? false);
        if ('' === $url || (!$fragments && !$cookie_delivery)
            || ($cookie_delivery && !self::cookie_delivery_can_be_recorded())) { return self::error('empty_manifest'); }
        foreach ($fragments as $fragment_url => $occurrences) {
            if (!is_int($occurrences) || $occurrences < 1 || is_wp_error(self::fragment($fragment_url))) {
                return self::error('fragment_manifest');
            }
        }
        $generation = $context['generation'] ?? '';
        if (!is_string($generation) || !preg_match('/\A[a-f0-9]{64}\z/D', $generation)) { return self::error('generation'); }
        ksort($fragments, SORT_STRING);
        $manifest = array('version' => 2, 'url' => $url, 'context' => self::context($settings, $context),
            'generation' => $generation, 'fragments' => $fragments);
        if ($cookie_delivery) { $manifest['cookieDelivery'] = true; }
        $locator = array('version' => 2, 'url' => $url,
            'representation' => ultracache_varnish_delivery_digest($manifest['context']), 'generation' => $generation,
            'fragments' => ultracache_varnish_delivery_digest($fragments));
        if ($cookie_delivery) { $locator['cookieDelivery'] = true; }
        $json = wp_json_encode($locator, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) { return self::error('encoding'); }
        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $token = $payload . '.' . ultracache_internal_sign('esi-delivery', $payload);
        return array('deliveryPrepare' => wp_make_link_relative(add_query_arg('ultracache_delivery', $token, site_url('/index.php'))),
            'deliveryManifest' => $manifest);
    }

    /** Manifest header is decoded once by Varnish; do not urldecode it again. */
    public static function validate($token, $url, array $settings, array $manifest)
    {
        if (!is_string($token) || !preg_match('/\A([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/D', $token, $match)
            || !ultracache_internal_verify('esi-delivery', $match[1], $match[2])) { return self::error('signature'); }
        if (!ultracache_varnish_delivery_matches_manifest($token, $manifest)
            || !hash_equals($manifest['url'], ultracache_normalize_cache_significant_page_url($url, $settings))
            || $manifest['context'] !== self::context($settings)) { return self::error('binding'); }
        if (!empty($manifest['cookieDelivery']) && (!self::cookie_delivery_is_declared()
            || '1' !== ultracache_server_value('HTTP_X_ULTRACACHE_COOKIE_DELIVERY')
            || '1' !== ultracache_server_value('HTTP_X_ULTRACACHE_VCL_COOKIE_DELIVERY_VERSION'))) { return self::error('cookie-delivery-binding'); }
        $total = 0;
        foreach ($manifest['fragments'] as $fragment_url => $occurrences) {
            if (!is_int($occurrences) || $occurrences < 1 || $occurrences > PHP_INT_MAX - $total
                || is_wp_error(self::fragment($fragment_url))) { return self::error('fragment_manifest'); }
            $total += $occurrences;
        }
        return $manifest;
    }

    /** The same authenticated publication binding applies to normal and early responses. */
    private static function manifest_for_entry(array $entry)
    {
        if (!self::is_declared()) { return self::error('entry'); }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (!hash_equals($connection['key'], ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'))) {
            return self::error('entry');
        }
        $origin = wp_parse_url(home_url('/'));
        $url = $origin['scheme'] . '://' . $origin['host']
            . (isset($origin['port']) ? ':' . $origin['port'] : '') . $entry['originalUrl'];
        $snapshot = $GLOBALS['ultracache_varnish_delivery_snapshot'] ?? null;
        if (null === $snapshot && 'prepare' === $entry['phase']) {
            // The early drop-in is optional. The normal PHP owner must bind the
            // SAME selected publication when it did not run; never substitute
            // another generation/context or render a replacement private page.
            $settings = Ultra_Cache_WP::get_settings();
            $public = ultracache_page_cache_public_cookie_values((array) ($settings['cookie_policy_rules'] ?? array()),
                (array) $_COOKIE, ultracache_server_value('HTTP_COOKIE'));
            $file = Ultra_Cache_Engine::get_instance()->get_cache_path($url, $public);
            $opened = '' !== $file ? ultracache_page_cache_open_snapshot($file) : null;
            $bound = is_array($opened) ? ultracache_varnish_delivery_bind_snapshot($entry, $opened,
                $url, 'html', $public, $settings['cookie_policy_digest']) : false;
            if (is_array($bound)) {
                $fresh = max(60, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS);
                $allowed = !empty($settings['stale_while_revalidate_enabled'])
                    ? max($fresh, (int) ($settings['cache_max_stale_minutes'] ?? 2880) * MINUTE_IN_SECONDS) : $fresh;
                $remaining = (int) floor($opened['mtime'] + $allowed - $opened['captured_at']);
                if ($remaining >= 0) {
                    $snapshot = array('snapshot' => $opened, 'manifest' => $bound, 'file' => $file,
                        'remainingFresh' => max(0, (int) floor($opened['mtime'] + $fresh - $opened['captured_at'])),
                        'remainingAllowed' => $remaining);
                    $GLOBALS['ultracache_varnish_delivery_snapshot'] = $snapshot;
                }
            }
        }
        return 'prepare' === $entry['phase'] && is_array($snapshot) && is_array($snapshot['manifest'] ?? null)
            ? self::validate($entry['manifest'], $url, Ultra_Cache_WP::get_settings(), $snapshot['manifest'])
            : self::error('snapshot-not-captured');
    }

    /** Execute after ordinary route/query/template_redirect bootstrap, before a template. */
    public static function maybe_serve($template)
    {
        if (Ultra_Cache_Varnish_Public_Selection::is_request()) { return $template; }
        $server = array();
        foreach (array('REQUEST_METHOD', 'REQUEST_URI', 'HTTP_X_ULTRACACHE_DELIVERY_VERSION',
            'HTTP_X_ULTRACACHE_DELIVERY_PHASE', 'HTTP_X_ULTRACACHE_DELIVERY_REQUEST',
            'HTTP_X_ULTRACACHE_DELIVERY_ORIGINAL_URL', 'HTTP_X_ULTRACACHE_DELIVERY_MANIFEST',
            'HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION') as $field) {
            $value = ultracache_server_value($field);
            if ('' !== $value) { $server[$field] = $value; }
        }
        $entry = ultracache_varnish_delivery_entry($server, ultracache_get_varnish_password());
        if (null === $entry) { return $template; }
        // This path now owns the wire, including its errors. It must not be
        // re-encoded as an early complete document by the lower buffer.
        self::$private_document_entry = null; self::$capture_pending_private = false;
        $output = self::error('entry');
        if (is_array($entry) && self::is_declared()) {
            $connection = Ultra_Cache_WP::get_varnish_cli_settings();
            if (hash_equals($connection['key'], $server['HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'])) {
                $manifest = self::manifest_for_entry($entry);
                if (!is_wp_error($manifest)) {
                    Ultra_Cache_Public_Selection_Registration::observe_publication_reselect($entry, $manifest);
                    if ('' !== Ultra_Cache_WooCommerce_Application_State::private_reason_for_manifest($manifest)
                        || '' !== Ultra_Cache_ESI_Comments::private_reason()
                        || '' !== Ultra_Cache_ESI_User_Switching::private_reason()
                        || '' !== Ultra_Cache_ESI_WCML::private_reason()
                        || '' !== Ultra_Cache_ESI_YITH_Wishlist::private_reason()
                        || '' !== Ultra_Cache_ESI_WordPress_Parts::private_reason()) {
                        $private = self::begin_private_document($entry);
                        if (!is_wp_error($private)) { return $template; }
                        $output = $private; // Refuse before the old backend can consume a notice/template.
                    } else {
                        if (true === ($manifest['cookieDelivery'] ?? false) && !$manifest['fragments']) {
                            self::$cookie_delivery_manifest = $manifest;
                            self::$private_document_entry = $entry;
                            self::$capture_pending_private = false;
                            if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
                            return $template;
                        }
                        self::$preparing = true;
                        try { $output = Ultra_Cache_WP::instance()->prepare_varnish_delivery_fragments($manifest, $entry); }
                        finally { self::$preparing = false; }
                    }
                } else { $output = $manifest; }
            }
        }
        if (is_wp_error($output)) {
            do_action('ultracache_esi_endpoint_error', $output, 'delivery-prepare');
        }
        if (!headers_sent()) {
            foreach (array('Content-Length', 'ETag', 'Last-Modified', 'Surrogate-Control', 'Expires') as $name) { header_remove($name); }
            status_header(is_wp_error($output) ? 500 : 200);
            header('Content-Type: application/vnd.ultracache.delivery+json');
            header('Cache-Control: private, no-store, max-age=0');
            header('Surrogate-Control: no-store');
            header('X-UltraCache-Cacheable: 0');
            header('X-Content-Type-Options: nosniff');
            self::send_delivery_outcome(!is_wp_error($output));
            if (!is_wp_error($output) && self::$request_snapshot_prepared) {
                header('X-UltraCache-Delivery-Recovery: request-snapshot-v1');
            } elseif (!is_wp_error($output) && '1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_RECOVERY_VERSION')) {
                header('X-UltraCache-Delivery-Recovery: public-snapshot-v1');
            }
        }
        if (!is_wp_error($output)) { echo $output; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private JSON wire.
        exit;
    }
}

// Capture only this optional authenticated wire, before wp_magic_quotes(). The
// normal no-header path does not load its owner, open SQL or probe an endpoint.
if (isset($_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT']) && is_string($_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT'])
    && '' !== $_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT']) {
    $ultracache_mutation_header = $_SERVER['HTTP_X_ULTRACACHE_MUTATION_CONTEXT'];
    $ultracache_mutation_method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
    $ultracache_mutation_uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    // Core pluggable functions are now available when this hook runs. Follow
    // our first-install storage bootstrap (-PHP_INT_MAX), before another
    // plugin can terminate plugins_loaded without the real original journal.
    add_action('plugins_loaded', static function () use ($ultracache_mutation_header, $ultracache_mutation_method, $ultracache_mutation_uri) {
        Ultra_Cache_Varnish_Backend_Mutations::begin($ultracache_mutation_header, $ultracache_mutation_method, $ultracache_mutation_uri);
    }, -PHP_INT_MAX + 1);
    unset($ultracache_mutation_header, $ultracache_mutation_method, $ultracache_mutation_uri);
}
