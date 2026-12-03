<?php
/** Native Woo application state, independent of Cookie Database classification. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_WooCommerce_Application_State
{
    const FRAGMENT_ID = 'woocommerce-application-state';
    private static $observed_notices = false;
    private static $unisolated_cart = false;
    private static $blocks_delivery_observed = false;
    private static $blocks_delivery_complete = true;
    private static $blocks_delivery_refusals = array();

    /** A badge alone cannot attest the native drawer and global client data. */
    public static function observe_blocks_delivery($complete, $reason = '', $stage = '')
    {
        self::$blocks_delivery_observed = true;
        self::$blocks_delivery_complete = self::$blocks_delivery_complete && true === $complete;
        if (true !== $complete) {
            $reason = sanitize_key($reason ?: 'unspecified'); $stage = sanitize_key($stage ?: 'capture');
            self::$blocks_delivery_refusals[$stage . ':' . $reason] = array('stage' => $stage, 'reason' => $reason);
            if (function_exists('ultracache_debug_enabled') && ultracache_debug_enabled() && !headers_sent()) {
                header('X-UltraCache-Woo-Blocks-Refusal: ' . $stage . ':' . $reason);
            }
            do_action('ultracache_woocommerce_blocks_esi_refusal', $reason, $stage);
        }
    }

    public static function blocks_delivery_diagnostics()
    {
        return array('observed' => self::$blocks_delivery_observed, 'complete' => self::$blocks_delivery_complete,
            'refusals' => array_values(self::$blocks_delivery_refusals));
    }
    private static $observed_private_route = '';

    /** Observe native Woo privacy, without changing its headers or the route-exclusion switch. */
    public static function observe_native_route_privacy($headers)
    {
        if (!self::is_document_context() || empty($GLOBALS['wp_query']) || !function_exists('WC') || !WC()
            || !is_array($headers) || !preg_match('/(?:^|,)\s*(?:private|no-store)(?:\s*,|\s*$|\s*=)/i', (string) ($headers['Cache-Control'] ?? ''))) {
            return $headers;
        }
        // WC_Cache_Helper sends these headers before Woo's cart/checkout
        // conditional flags are ready. Match its actual configured page IDs,
        // rather than the later conditionals or guessed URL paths.
        foreach (array('cart', 'checkout', 'myaccount') as $route) {
            $page_id = wc_get_page_id($route);
            if ($page_id > 0 && is_page($page_id)) {
                self::$observed_private_route = 'woocommerce-private-route-' . ('myaccount' === $route ? 'account' : $route);
                break;
            }
        }
        return $headers;
    }

    /** A document with no private region still needs native state before HIT delivery. */
    public static function register_fragment()
    {
        if (!function_exists('WC') || !WC()) { return; }
        ultracache_register_varnish_esi_fragment(self::FRAGMENT_ID, array('scope' => 'private', 'ttl' => self::cache_ttl(),
            'cache_claim' => array(__CLASS__, 'cache_claim'),
            'guest_public' => true,
            'renderer' => static function () { return ''; }, 'fallback' => '', 'context_keys' => array(),
            'cookie_prefixes' => array('wp_woocommerce_session_')));
    }

    /** Reuse the configured fresh lifetime; the real session deadline is tighter. */
    public static function cache_ttl()
    {
        $settings = Ultra_Cache_WP::get_settings();
        return max(1, (int) ($settings['cache_fresh_ttl_minutes'] ?? 1440)) * MINUTE_IN_SECONDS;
    }

    /** Select the native extension without opening an observer or a control connection. */
    public static function session_handler($handler)
    {
        $active = class_exists('Ultra_Cache_Varnish_Private_Mutations', false)
            && Ultra_Cache_Varnish_Private_Mutations::current();
        if ('WC_Session_Handler' === $handler && ($active || null !== self::native_write_connection())) {
            $handler = 'Ultra_Cache_WooCommerce_Tracked_Session';
        }
        // Observe the actual factory invocation without replaying callbacks at
        // response closure or changing the provider's selected handler.
        if ($active || (class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)
            && Ultra_Cache_Varnish_Backend_Mutations::is_active())) {
            Ultra_Cache_Varnish_Mutation_Coverage::record_factory($handler, 'woocommerce_session_handler',
                array(__CLASS__, __FUNCTION__), 'Ultra_Cache_WooCommerce_Tracked_Session');
        }
        return $handler;
    }

    /** Installed settings only; actual write methods lazily acquire their owner. */
    public static function native_write_connection()
    {
        try {
            $connection = Ultra_Cache_WP::get_varnish_cli_settings();
            if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? '')
                || empty($connection['key']) || empty($connection['servers'])
                || (empty(Ultra_Cache_WP::get_settings()['enabled'])
                    && !Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection))) { return null; }
            return $connection;
        } catch (Throwable $error) { return null; }
    }

    /** An explicit native delete/renew can target a row without a browser session. */
    public static function session_mutation_deadline($customer_id, $handler)
    {
        try {
            global $wpdb;
            $properties = (array) $handler;
            $table = $properties["\0*\0_table"] ?? null;
            if ('Ultra_Cache_WooCommerce_Tracked_Session' !== get_class($handler)
                || $table !== $wpdb->prefix . 'woocommerce_sessions' || !is_scalar($customer_id) || '' === (string) $customer_id) {
                throw new RuntimeException('native-session-mutation-owner-unqualified');
            }
            return Ultra_Cache_SQL_Coordination_Connection::with_connection('woocommerce-mutation-owner',
                static function () use ($customer_id, $table) {
                    global $wpdb;
                    $db = Ultra_Cache_SQL_Coordination_Connection::database('woocommerce-mutation-owner');
                    $sql = $wpdb->prepare('SELECT session_expiry FROM %i WHERE session_key=%s LIMIT 1', $table, $customer_id);
                    $result = $db->query($wpdb->remove_placeholder_escape($sql));
                    if (!$result) { throw new RuntimeException('native-session-mutation-read-failed'); }
                    try { $row = $result->fetch_assoc(); } finally { $result->free(); }
                    return array('known' => true, 'found' => is_array($row),
                        'expires' => is_array($row) ? (int) $row['session_expiry'] : 0);
                });
        } catch (Throwable $error) {
            return new WP_Error('ultracache_woocommerce_mutation_unknown', 'Native session mutation owner could not be observed.',
                array('reason' => $error->getMessage()));
        }
    }

    /** One native state claim shared by the cart renderer and its admission probe. */
    public static function cache_claim()
    {
        $woo = function_exists('WC') ? WC() : null;
        if (!$woo || !($woo->session instanceof WC_Session) || !$woo->cart) {
            return self::decline_cache_claim('native-cart-unavailable');
        }
        if (self::$observed_notices || $woo->session->get('wc_notices', array())) {
            return self::decline_cache_claim('pending-notices');
        }
        $generation = self::native_render_generation();
        if (null === $generation) { return self::decline_cache_claim('native-generation-unavailable'); }
        $claim = Ultra_Cache_Varnish_Delivery::woocommerce_cache_claim($generation);
        if (is_array($claim)) {
            $ids = array();
            foreach ($woo->cart->get_cart() as $item) {
                $ids[] = $item['product_id'] ?? 0;
                $ids[] = $item['variation_id'] ?? 0;
            }
            $claim['contentTags'] = Ultra_Cache_WooCommerce_Product_Mutations::content_tags($ids);
            return $claim;
        }
        // A real native, stateless empty cart has no personal storage owner to
        // authenticate or renew. Do not create a Woo session just to cache it.
        // Bind the actual handler cookie (including absence) and authentication
        // inputs so a later real cart/session can never reuse this identity.
        $properties = (array) $woo->session;
        if (!($woo->session instanceof WC_Session_Handler) || is_user_logged_in()
            || '' !== wp_get_session_token() || ($woo->session->has_session() && !self::is_guest_empty_cart())
            || false !== $woo->session->get_session_cookie() || !$woo->cart->is_empty()
            || array() !== ($properties["\0*\0_data"] ?? null)) {
            return self::decline_cache_claim('stateless-cart-identity-unavailable');
        }
        $inputs = Ultra_Cache_Varnish_Delivery::woocommerce_inputs();
        if (!is_array($inputs)) { return self::decline_cache_claim('native-cookie-inputs-unavailable'); }
        return array('identity' => 'woocommerce|stateless-empty', 'identityState' => 'anonymous',
            'generation' => $generation, 'expires' => PHP_INT_MAX,
            'inputs' => $inputs, 'identityInputs' => $inputs,
            'cookieWork' => array('state' => 'none', 'validUntil' => PHP_INT_MAX));
    }

    /** The existing guest renderer has no incoming Woo owner, even after native issuance. */
    public static function is_guest_empty_cart()
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_guest_request() || is_user_logged_in()
            || '' !== wp_get_session_token() || !function_exists('WC') || !WC()
            || !(WC()->session instanceof WC_Session_Handler) || !WC()->cart || !WC()->cart->is_empty()) { return false; }
        $session = WC()->session;
        $properties = (array) $session;
        $cookie = $properties["\0*\0_cookie"] ?? null;
        if (!is_string($cookie) || '' === $cookie || array_key_exists($cookie, (array) $_COOKIE)
            || array() !== ($properties["\0*\0_data"] ?? null) || false !== $session->get_session_cookie()) { return false; }
        $inputs = Ultra_Cache_Varnish_Delivery::woocommerce_inputs();
        $projection = is_array($inputs)
            ? ultracache_esi_cookie_input_projection($inputs, ultracache_server_value('HTTP_COOKIE')) : null;
        return is_array($projection) && !$projection['groups'];
    }

    /** Existing Advanced Debug only; never serialize session/customer values. */
    private static function decline_cache_claim($reason)
    {
        if (!ultracache_debug_enabled()) { return null; }
        try {
            $woo = function_exists('WC') ? WC() : null;
            $session = $woo ? $woo->session : null;
            $cart = $woo ? $woo->cart : null;
            $data = is_object($session) ? (((array) $session)["\0*\0_data"] ?? null) : null;
            $native = $session instanceof WC_Session_Handler;
            $properties = is_object($session) ? (array) $session : array();
            $cookie_name = $native ? ($properties["\0*\0_cookie"] ?? null) : null;
            $issued = false;
            foreach (headers_list() as $line) {
                if (preg_match('/\ASet-Cookie:\s*([^=;\s]+)=/i', $line, $match)
                    && $match[1] === $cookie_name) { $issued = true; break; }
            }
            Ultra_Cache_WP::record_cache_purge_error('varnish', 'woocommerce_private_cache_claim_declined',
                'WooCommerce fragment cache claim declined: ' . $reason . '.',
                array('action' => 'private_fragment_reuse', 'stage' => 'woocommerce-provider-claim',
                    'url' => strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'),
                    'detail' => wp_json_encode(array('reason' => $reason, 'nativeHandler' => $native,
                        'loggedIn' => is_user_logged_in(), 'authTokenPresent' => '' !== wp_get_session_token(),
                        'hasSession' => $native ? $session->has_session() : null,
                        'validSessionCookie' => $native ? is_array($session->get_session_cookie()) : null,
                        'requestCookiePresent' => is_string($cookie_name) ? array_key_exists($cookie_name, (array) $_COOKIE) : null,
                        'nativeHasCookie' => $native ? (bool) ($properties["\0*\0_has_cookie"] ?? false) : null,
                        'responseCookiePresent' => $issued,
                        'cartEmpty' => $cart ? $cart->is_empty() : null,
                        'sessionDataKeys' => is_array($data) ? array_keys($data) : null,
                        'observedNotices' => (bool) self::$observed_notices))));
        } catch (Throwable $ignored) {}
        return null;
    }

    /** Same-request render coherence is needed even without a reusable browser identity. */
    public static function native_render_generation()
    {
        $woo = function_exists('WC') ? WC() : null;
        if (!$woo || !($woo->session instanceof WC_Session) || !$woo->cart) { return null; }
        // WC_Session_Handler::get_session_data() reads the persisted snapshot,
        // not the current native _data that extensions can change in memory.
        // Read that WC_Session-owned protected slot without changing the
        // handler or forcing an early database write. Unsupported handlers do
        // not receive a fabricated claim.
        $properties = (array) $woo->session;
        $data = $properties["\0*\0_data"] ?? null;
        if (!is_array($data)) { return null; }
        // Include native session/customer data, not just the item count. A
        // changed coupon, address or third-party session field changes the key.
        // Only its digest enters the claim; personal state stays inside PHP.
        return hash('sha256', serialize(array($data,
            $woo->cart->get_cart_hash(), $woo->cart->get_totals(),
            $woo->customer ? $woo->customer->get_data() : null, get_woocommerce_currency())));
    }

    /**
     * Observe actual committed native storage, without saving early or trusting
     * Woo's _dirty flag/object cache after a failed or uncommitted SQL write.
     * This snapshot alone does not settle outstanding writers or grant reuse.
     */
    public static function persistence_evidence($customer_id = null, $handler = null)
    {
        $session = null !== $handler ? $handler : (function_exists('WC') && WC() ? WC()->session : null);
        if (!($session instanceof WC_Session_Handler)) { return null; }
        $properties = (array) $session;
        $table = $properties["\0*\0_table"] ?? null;
        $data = $properties["\0*\0_data"] ?? null;
        $expiration = $properties["\0*\0_session_expiration"] ?? null;
        $customer_id = null === $customer_id ? $session->get_customer_id() : (string) $customer_id;
        if (!is_string($table) || '' === $table || !is_array($data) || !is_numeric($expiration)
            || '' === (string) $customer_id) { return null; }
        try {
            return Ultra_Cache_SQL_Coordination_Connection::with_connection('woocommerce-persistence',
                static function () use ($session, $table, $data, $expiration, $customer_id) {
                    global $wpdb;
                    $db = Ultra_Cache_SQL_Coordination_Connection::database('woocommerce-persistence');
                    $sql = $wpdb->prepare('SELECT session_id,session_key,session_value,session_expiry FROM %i WHERE session_key=%s LIMIT 1',
                        $table, $customer_id);
                    $result = @$db->query($wpdb->remove_placeholder_escape($sql));
                    if (false === $result) { throw new RuntimeException('session-read-failed-' . $db->errno); }
                    try { $row = $result->fetch_assoc(); } finally { $result->free(); }
                    $current = hash('sha256', maybe_serialize($data));
                    $persisted = is_array($row) ? hash('sha256', $row['session_value']) : null;
                    $expires = is_array($row) ? (int) $row['session_expiry'] : 0;
                    $fingerprint = is_array($row) && $table === $wpdb->prefix . 'woocommerce_sessions' ? self::row_fingerprint($row) : null;
                    return array('known' => true, 'found' => is_array($row), 'currentDigest' => $current,
                        'persistedDigest' => $persisted, 'expires' => $expires, 'currentExpires' => (int) $expiration,
                        'reference' => is_array($fingerprint) ? array('version' => 1, 'provider' => 'woocommerce-session',
                            'rowId' => (int) $row['session_id'], 'owner' => $fingerprint['owner']) : null,
                        'fingerprint' => $fingerprint,
                        'matches' => (string) $customer_id === (string) $session->get_customer_id()
                            && null !== $persisted && hash_equals($current, $persisted)
                            && $expires >= (int) $expiration && $expires > time());
                });
        } catch (Throwable $error) {
            return new WP_Error('ultracache_woocommerce_persistence', 'Committed WooCommerce session state could not be observed.',
                array('reason' => $error->getMessage()));
        }
    }

    /** Indexed committed-state read after the original PHP ended; no cookie or issuer needed. */
    public static function read_evidence(array $reference)
    {
        if (1 !== ($reference['version'] ?? null) || 'woocommerce-session' !== ($reference['provider'] ?? null)
            || !is_int($reference['rowId'] ?? null) || $reference['rowId'] < 1
            || !is_string($reference['owner'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $reference['owner'])
            || count($reference) !== 4) {
            return new WP_Error('ultracache_woocommerce_reference', 'A qualified native session record reference is required.');
        }
        try {
            return Ultra_Cache_SQL_Coordination_Connection::with_connection('woocommerce-persistence', static function () use ($reference) {
                global $wpdb;
                $db = Ultra_Cache_SQL_Coordination_Connection::database('woocommerce-persistence');
                $sql = $wpdb->prepare('SELECT session_id,session_key,session_value,session_expiry FROM %i WHERE session_id=%d LIMIT 1',
                    $wpdb->prefix . 'woocommerce_sessions', $reference['rowId']);
                $result = @$db->query($wpdb->remove_placeholder_escape($sql));
                if (false === $result) { throw new RuntimeException('session-reference-read-failed-' . $db->errno); }
                try { $row = $result->fetch_assoc(); } finally { $result->free(); }
                $fingerprint = is_array($row) ? self::row_fingerprint($row) : null;
                $owner_matches = is_array($fingerprint) && hash_equals($reference['owner'], $fingerprint['owner']);
                return array('known' => true, 'found' => is_array($row), 'ownerMatches' => $owner_matches,
                    'fingerprint' => $owner_matches ? $fingerprint : null);
            });
        } catch (Throwable $error) {
            return new WP_Error('ultracache_woocommerce_reference_read', 'Committed native session state is unavailable.', array('reason' => $error->getMessage()));
        }
    }

    /** Per native cart dependency, shared across its different renderer/nonce bodies. */
    private static function row_fingerprint(array $row)
    {
        if (!isset($row['session_id'], $row['session_key'], $row['session_value'], $row['session_expiry'])
            || (int) $row['session_id'] < 1 || !is_string($row['session_key']) || '' === $row['session_key']
            || !is_string($row['session_value']) || (int) $row['session_expiry'] < 1) { return null; }
        $owner = substr(Ultra_Cache_Varnish_Delivery::private_owner_tag('woocommerce|' . $row['session_key']), strlen('uc-owner-'));
        $digest = hash('sha256', $row['session_value']); $expires = (int) $row['session_expiry'];
        return array('owner' => $owner, 'dataDigest' => $digest, 'expires' => $expires,
            'generation' => hash('sha256', serialize(array('woocommerce-session-v2', (int) $row['session_id'], $owner, $digest))));
    }

    /** Inspect the selected signed definitions, rather than site-wide ESI availability. */
    public static function manifest_has_cart_delivery(array $manifest)
    {
        $block_plans = array();
        foreach (array_keys($manifest['fragments'] ?? array()) as $url) {
            $fragment = Ultra_Cache_Varnish_Delivery::fragment($url);
            if (is_wp_error($fragment) || 'woocommerce-block-mini-cart' !== $fragment['definition']['id']) { continue; }
            $context = $fragment['context']; $engine = Ultra_Cache_Engine::get_instance();
            $plan = $engine->decode_woocommerce_blocks_esi_plan($context);
            if (is_wp_error($plan)) { return false; }
            $key = hash('sha256', $context['plan']);
            $block_plans[$key]['required'] = $plan['parts'];
            $block_plans[$key]['actual'][] = $engine->resolve_woocommerce_blocks_esi_part($context, $plan);
        }
        foreach ($block_plans as $entry) {
            sort($entry['required']); sort($entry['actual']);
            if ($entry['required'] !== $entry['actual']) { return false; }
        }
        foreach (array_keys($manifest['fragments'] ?? array()) as $url) {
            $fragment = Ultra_Cache_Varnish_Delivery::fragment($url);
            if (is_wp_error($fragment)) { continue; }
            $definition = $fragment['definition'];
            if (self::FRAGMENT_ID === $definition['id']) { continue; }
            if ('woocommerce-mini-cart' === $definition['id']
                || (is_callable($definition['cache_claim'] ?? null)
                    && in_array('wp_woocommerce_session_', (array) ($definition['cookie_prefixes'] ?? array()), true))) { return true; }
        }
        return false;
    }

    public static function has_active_cart()
    {
        return function_exists('WC') && WC() && WC()->cart && WC()->cart->get_cart_contents_count() > 0;
    }

    /** Empty carts/notices do not need another scan of the selected manifest. */
    public static function private_reason_for_manifest(array $manifest)
    {
        return self::private_reason(self::has_active_cart() ? self::manifest_has_cart_delivery($manifest) : null);
    }

    private static function is_document_context()
    {
        return !is_admin() && !wp_doing_ajax() && !wp_doing_cron() && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    /** Remember real pending messages before Woo's native renderer consumes them. */
    public static function observe_notices()
    {
        if (!function_exists('WC') || !WC() || !WC()->session || !function_exists('wc_notice_count')
            || !self::is_document_context()) { return; }
        if (wc_notice_count() > 0) { self::$observed_notices = true; }
    }

    /** Woo calls this before wc_print_notices clears the native session messages. */
    public static function notice_types($types)
    {
        self::observe_notices();
        return $types;
    }

    public static function private_reason($selected_cart_delivery = null)
    {
        if (!self::is_document_context()) { return ''; }
        if (self::$blocks_delivery_observed && !self::$blocks_delivery_complete) { return 'woocommerce-block-bundle-unisolated'; }
        if ('' !== self::$observed_private_route) { return self::$observed_private_route; }
        self::observe_notices();
        if (self::$observed_notices) { return 'woocommerce-notices'; }
        if (self::$unisolated_cart) { return 'woocommerce-cart-without-fragment-delivery'; }
        if (self::has_active_cart()) {
            // The authenticated handoff suppresses ESI markup while ordinary
            // WordPress bootstrap runs. That provisional output mode says
            // nothing about the selected parent's actual cart fragments.
            // Keep notices/routes above private, and decide cart admission
            // from the manifest once route/bootstrap preparation finishes.
            if (null === $selected_cart_delivery
                && (Ultra_Cache_Varnish_Delivery::awaits_manifest()
                    || Ultra_Cache_Varnish_Public_Selection::awaits_route())) { return ''; }
            $settings = Ultra_Cache_WP::get_settings();
            $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-mini-cart');
            $blocks = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-block-mini-cart');
            $cart_delivery = (is_array($definition) && 'ajax' === ultracache_fragment_delivery_mode($definition)
                    && ultracache_fragment_definition_is_enabled($definition))
                || (is_array($blocks) && 'ajax' === ultracache_fragment_delivery_mode($blocks)
                    && ultracache_fragment_definition_is_enabled($blocks))
                || (null !== $selected_cart_delivery ? $selected_cart_delivery
                    : (is_array($definition) && ultracache_fragment_definition_is_enabled($definition)));
            $cart_delivery = $cart_delivery
                || (function_exists('ultracache_litespeed_esi_is_enabled') && ultracache_litespeed_esi_is_enabled());
            if (!$cart_delivery) { self::$unisolated_cart = true; return 'woocommerce-cart-without-fragment-delivery'; }
        }
        return '';
    }
}

// Native Woo transactional shortcodes consume visitor state. Discovery of
// their registered callback does not make that state a shared public fragment.
add_filter('ultracache_wordpress_part_declaration', static function ($declaration, $kind, $name) {
    if ($kind === 'shortcode' && class_exists('WC_Shortcodes')
        && in_array($name, array('woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'woocommerce_order_tracking'), true)) {
        $declaration['scope'] = 'private'; $declaration['scope_source'] = 'provider-declaration';
        $declaration['cookie_names'] = array(LOGGED_IN_COOKIE);
        $declaration['cookie_prefixes'] = array('wp_woocommerce_session_');
        $declaration['requires_full_request_context'] = true;
    }
    return $declaration;
}, 10, 3);
add_action('wp', array('Ultra_Cache_WooCommerce_Application_State', 'observe_notices'), -1001);
add_filter('woocommerce_session_handler', array('Ultra_Cache_WooCommerce_Application_State', 'session_handler'), PHP_INT_MAX);
add_action('init', array('Ultra_Cache_WooCommerce_Application_State', 'register_fragment'), 20);
add_filter('woocommerce_notice_types', array('Ultra_Cache_WooCommerce_Application_State', 'notice_types'), PHP_INT_MAX);
add_filter('nocache_headers', array('Ultra_Cache_WooCommerce_Application_State', 'observe_native_route_privacy'), PHP_INT_MAX);
