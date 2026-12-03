<?php
/**
 * WordPress nonce fragments shared by the native ESI providers.
 *
 * Independently implemented for UltraCache. The pinned LiteSpeed 7.9.2 behavior
 * comparison and its execution limits are recorded in docs/LITESPEED-VARNISH-PARITY.md.
 * Action patterns are explicit integrations, not a promise to intercept every
 * plugin nonce. No LiteSpeed implementation is included here.
 *
 * @package UltraCache
 */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_Nonces
{
    private static $actions = array();
    private static $identities = array();
    private static $original_values = array();
    private static $observed_valid_until = null;

    /** Observe native WordPress creation/verification, without replacing its functions. */
    public static function observe_lifetime($seconds, $action)
    {
        $half = (float) $seconds / 2;
        // The hook runs inside the actual native tick calculation. Observe all
        // actions: a renderer can emit a native nonce not selected for ESI.
        $deadline = $half > 0 ? (int) floor((ceil(time() / $half) + 1) * $half) : time();
        self::$observed_valid_until = null === self::$observed_valid_until
            ? $deadline : min(self::$observed_valid_until, $deadline);
        if (null !== self::scope($action)) { self::$actions[(string) $action] = true; }
        return $seconds;
    }

    /** Bound newly rendered private HTML containing native nonces as well. */
    public static function observed_valid_until() { return self::$observed_valid_until; }

    public static function observe_identity($uid, $action)
    {
        self::$identities[(string) $action] = $uid;
        return $uid;
    }

    /** Observe only native UID-0 values confined to supported hidden form inputs. */
    public static function capture_public_form_nonces($html)
    {
        if (!Ultra_Cache_Guest_Publication::cookie_delivery_enabled() || !is_string($html) || is_user_logged_in()
            || '' !== wp_get_session_token()) { return array(); }
        $forms = array();
        foreach (array_keys(self::$actions) as $action) {
            // Explicit private action registrations can acquire a session later.
            // Public actions and arbitrary unobserved tokens need no such refresh.
            if ('private' !== self::scope($action)) { continue; }
            $current = wp_create_nonce($action);
            if (!empty(self::$identities[$action])) { continue; }
            $previous = substr(wp_hash((wp_nonce_tick($action) - 1) . '|' . $action . '|0|' . wp_get_session_token(), 'nonce'), -12, 10);
            foreach (array_unique(array($current, $previous)) as $value) {
                if (false !== strpos($html, $value) && false !== wp_verify_nonce($value, $action)) { $forms[$value] = (string) $action; }
            }
        }
        return self::confined_form_nonces($html, $forms);
    }

    /** A signed form binding must not silently rewrite JS or another token location. */
    public static function confined_form_nonces($html, array $forms)
    {
        if (!$forms || !is_string($html)) { return array(); }
        $counts = array_fill_keys(array_keys($forms), 0);
        $tags = new WP_HTML_Tag_Processor($html);
        $in_form = false;
        while ($tags->next_tag(array('tag_closers' => 'visit'))) {
            if ('FORM' === $tags->get_tag()) { $in_form = !$tags->is_tag_closer(); continue; }
            if (!$in_form || 'INPUT' !== $tags->get_tag() || null !== $tags->get_attribute('form')
                || 'hidden' !== strtolower((string) $tags->get_attribute('type'))) { continue; }
            $value = $tags->get_attribute('value');
            if (is_string($value) && isset($counts[$value])) { ++$counts[$value]; }
        }
        return array_filter($forms, static function ($action, $value) use ($html, $counts) {
            return is_string($action) && 'private' === self::scope($action) && preg_match('/\A[a-f0-9]{10}\z/D', (string) $value)
                && $counts[$value] > 0 && substr_count($html, (string) $value) === $counts[$value];
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** Public additions use the same action/pattern + optional private notation. */
    public static function scope($action)
    {
        $patterns = array(
            'wp_rest', 'cmreg_registration_nonce private', 'role_nonce private', 'wdap-call-nonce private',
            'seopress_cookies_user_consent_nonce', 'swpmtxnonce', '_tec_view_rest_nonce_primary', '_tec_view_rest_nonce_secondary',
            'wdt*', '_vcnonce', 'data-vc-public-nonce', 'rating_nonce', 'timeline_nonce', 'blog_feed_nonce', 'wsf_post',
            'edd-* private', 'edd_* private', 'wpmenucart private', 'acf_nonce', 'af_form_nonce', 'af_submission_*',
            'woocommerce-* private', 'woocommerce_* private', 'pa-blog-widget-nonce', 'wpuf* private', 'form_nonce',
            'tgmpa-*', 'bulk-*', 'wpda-*', 'elementor-pro-frontend', 'elementor-conversion-center-click', 'gform_*',
        );
        // Register the real provider's actions only while that integration is
        // loaded. Keep the existing public filter authoritative for callers.
        if (defined('CFCORE_VER')) {
            $patterns[] = 'caldera_forms_front_*';
        }
        if (defined('ET_CORE')) {
            $patterns = array_merge($patterns, array('et-pb-contact-form-submit', 'et_frontend_nonce', 'et_ab_log_nonce'));
        }
        if (defined('YITH_WCWL')) {
            foreach (array('add_to_wishlist', 'remove_from_wishlist', 'reload_wishlist_and_adding_elem',
                'load_mobile', 'delete_item', 'save_title', 'save_privacy', 'load_fragments') as $action_name) {
                $patterns[] = $action_name . ' private';
            }
        }
        if (defined('WC_GATEWAY_PPEC_VERSION')) {
            $patterns = array_merge($patterns, array('_wc_ppec_update_shipping_costs_nonce private',
                '_wc_ppec_start_checkout_nonce private', '_wc_ppec_generate_cart_nonce private'));
        }
        if (function_exists('current_user_switched')) {
            $old_user = current_user_switched();
            if ($old_user instanceof WP_User && $old_user->ID > 0) {
                // The provider determines the actual switch-back identity; a
                // wildcard must not authorize another user's switch action.
                $patterns[] = 'switch_to_olduser_' . $old_user->ID;
            }
        }
        $patterns = apply_filters('ultracache_esi_nonce_actions', $patterns);
        foreach ((array) $patterns as $entry) {
            $parts = preg_split('/\s+/', trim((string) $entry));
            $pattern = str_replace('\\*', '.*', preg_quote($parts[0], '~'));
            if (preg_match('~\A' . $pattern . '\z~D', (string) $action)) {
                return isset($parts[1]) && 'private' === $parts[1] ? 'private' : 'public';
            }
        }
        return null;
    }

    /** Register before the template buffer decision, using the existing signed endpoints. */
    public static function register_fragments()
    {
        foreach (array('varnish', 'litespeed') as $provider) {
            $register = 'ultracache_register_' . $provider . '_esi_fragment';
            foreach ('varnish' === $provider ? array('public', 'private', 'adaptive') : array('public', 'private') as $identity) {
                $scope = 'public' === $identity ? 'public' : 'private';
                $register('wordpress-nonce-' . $identity, array(
                    'scope' => $scope, 'ttl' => DAY_IN_SECONDS / 2,
                    'cache_claim' => 'varnish' === $provider && 'private' === $scope ? array(__CLASS__, 'cache_claim') : null,
                    'guest_public' => true,
                    'renderer' => array(__CLASS__, 'render'), 'fallback' => '',
                    'context_keys' => 'adaptive' === $identity ? array('action', 'identity') : array('action'),
                    'needs_main_query' => false,
                    'cookie_names' => 'adaptive' === $identity ? array(LOGGED_IN_COOKIE) : array(),
                    'cookie_prefixes' => array_merge(array('wp_woocommerce_session_'),
                        'private' === $scope && defined('YITH_WCWL') ? array('yith_wcwl_session_') : array()),
                ));
            }
        }
    }

    /** Only the adaptive descriptor needs the new WordPress identity transport. */
    public static function auth_transport_names(array $names, array $definition)
    {
        if ('wordpress-nonce-adaptive' === ($definition['id'] ?? '')
            && ultracache_varnish_esi_adaptive_nonce_identity_is_declared()) {
            $names[] = LOGGED_IN_COOKIE;
        }
        return array_values(array_unique($names));
    }

    public static function auth_transport_prefixes(array $prefixes, array $definition)
    {
        if ('wordpress-nonce-adaptive' === ($definition['id'] ?? '')
            && ultracache_varnish_esi_adaptive_nonce_identity_is_declared()) {
            $prefixes[] = 'wp_woocommerce_session_';
        }
        return array_values(array_unique($prefixes));
    }

    /** Resolve the signed adaptive claim; ordinary fragments never acquire identity. */
    public static function resolve_varnish_definition(array $definition, array $context, $selector)
    {
        if ('wordpress-nonce-adaptive' !== ($definition['id'] ?? '')) {
            return '' === $selector ? $definition
                : new WP_Error('ultracache_esi_nonce_identity_unexpected', 'An identity selector requires a signed adaptive nonce descriptor.');
        }
        if ('wordpress' !== $selector || 'wordpress' !== ($context['identity'] ?? '')
            || null === self::scope($context['action'] ?? '')) {
            return new WP_Error('ultracache_esi_nonce_identity_invalid', 'The adaptive nonce identity claim is invalid.');
        }
        if (!ultracache_varnish_esi_adaptive_nonce_identity_is_declared()
            || !ultracache_varnish_esi_private_definition_is_enabled($definition)) {
            return new WP_Error('ultracache_esi_nonce_identity_unavailable', 'The adaptive nonce transport is unavailable.');
        }
        $private = 'private' === self::scope($context['action'])
            || Ultra_Cache_Varnish_Delivery::is_preparing()
            || ('1' === trim((string) ultracache_server_value('HTTP_X_ESI_PRIVATE_REQUEST'))
                && absint(ultracache_server_value('HTTP_X_ESI_REQUEST_LEVEL')) > 0);
        $definition['scope'] = $private ? 'private' : 'public';
        $definition['ttl'] = self::ttl($context['action']);
        return $definition;
    }

    /** Cache the actual native nonce, bounded by its identity and natural tick. */
    public static function cache_claim(array $context, array $definition)
    {
        if (Ultra_Cache_Varnish_Public_Selection::is_guest_request()) {
            return self::with_guest_identity($context, static function () use ($context, $definition) {
                return self::native_cache_claim($context, $definition);
            });
        }
        return self::native_cache_claim($context, $definition);
    }

    private static function native_cache_claim(array $context, array $definition)
    {
        $action = (string) ($context['action'] ?? '');
        if (null === self::scope($action) || 'private' !== ($definition['scope'] ?? '')) { return null; }
        $nonce = self::native_render($context, $definition);
        if (is_wp_error($nonce) || !is_string($nonce) || 1 !== wp_verify_nonce($nonce, $action)) { return null; }
        $generation = hash('sha256', $action . '|' . $nonce);
        if (is_user_logged_in()) {
            $claim = Ultra_Cache_Varnish_Delivery::wordpress_cache_claim($generation);
        } elseif (!empty(self::$identities[$action])) {
            // Only the actual Woo nonce identity is supported here. Unknown
            // nonce_user_logged_out providers keep their native rendering until
            // their real identity/lifecycle is integrated, rather than guessing.
            $session = function_exists('WC') && WC() ? WC()->session : null;
            $claim = is_object($session) && is_callable(array($session, 'get_customer_id'))
                && (string) $session->get_customer_id() === (string) self::$identities[$action]
                ? Ultra_Cache_Varnish_Delivery::woocommerce_cache_claim($generation) : null;
        } else {
            $claim = '' === wp_get_session_token()
                ? array('identity' => 'wordpress-nonce|uid-0', 'identityState' => 'anonymous', 'generation' => $generation, 'expires' => PHP_INT_MAX) : null;
        }
        if (!is_array($claim)) { return null; }
        // Authentication and Woo identity can appear after a UID-0 render.
        // Bind their absence too, without requiring older VCL transports to
        // forward new authentication inputs to legacy child endpoints.
        $inputs = Ultra_Cache_Varnish_Delivery::woocommerce_inputs();
        if (null === $inputs) {
            $inputs = Ultra_Cache_Varnish_Delivery::private_inputs(array(LOGGED_IN_COOKIE), array('wp_woocommerce_session_'));
        }
        $claim['inputs'] = $inputs;
        $claim['identityInputs'] = $inputs;
        $half_life = (float) apply_filters('nonce_life', DAY_IN_SECONDS, $action) / 2;
        if ($half_life <= 0) { return null; }
        // WordPress accepts the current and previous ticks. Do not cache past
        // the instant that this particular value ceases to verify natively.
        $claim['expires'] = min($claim['expires'], (int) floor((wp_nonce_tick($action) + 1) * $half_life));
        if ('anonymous' === ($claim['identityState'] ?? null)) {
            // This native UID-0 nonce has no session issuer. Its declared
            // inputs still bind authentication/session changes, and its actual
            // nonce deadline remains the limit on body reuse.
            $claim['cookieWork'] = array('state' => 'none', 'validUntil' => $claim['expires']);
        } elseif (is_int($claim['cookieWork']['validUntil'] ?? null)) {
            // The provider's no-issuance interval can outlive this nonce.
            // Retain its real proof only through the shorter native lifetime.
            $claim['cookieWork']['validUntil'] = min($claim['cookieWork']['validUntil'], $claim['expires']);
        }
        return $claim['expires'] > time() ? $claim : null;
    }

    public static function render(array $context, array $definition)
    {
        if (Ultra_Cache_Varnish_Public_Selection::is_guest_request()) {
            return self::with_guest_identity($context, static function () use ($context, $definition) {
                return self::native_render($context, $definition);
            });
        }
        return self::native_render($context, $definition);
    }

    private static function native_render(array $context, array $definition)
    {
        $action = (string) ($context['action'] ?? '');
        $scope = self::scope($action);
        if (null === $scope || ('private' === $scope && 'private' !== $definition['scope'])) {
            return new WP_Error('ultracache_esi_nonce_action_unavailable', 'The nonce action is not registered for this ESI scope.');
        }
        if ('wordpress-nonce-adaptive' === ($definition['id'] ?? '') && 'wordpress' !== ($context['identity'] ?? '')) {
            return new WP_Error('ultracache_esi_nonce_identity_invalid', 'The adaptive nonce identity claim is invalid.');
        }
        $nonce = wp_create_nonce($action);
        if ('public' === $definition['scope'] && (is_user_logged_in() || !empty(self::$identities[$action]))) {
            return new WP_Error('ultracache_esi_nonce_private_identity', 'This nonce uses a visitor session and requires a private fragment.');
        }
        return $nonce;
    }

    /** Carry opaque signed markers through HTML/JSON rewrites, never visitor nonce values. */
    public static function prepare($html, $provider)
    {
        if (!is_string($html) || '' === $html || empty(self::$actions)) { return $html; }
        $enabled = 'ultracache_' . $provider . '_esi_is_enabled';
        if (!$enabled()) { return $html; }
        $registry_class = 'varnish' === $provider ? 'Ultra_Cache_Varnish_ESI_Registry' : 'Ultra_Cache_LiteSpeed_ESI_Registry';
        $adaptive = 'varnish' === $provider && ultracache_varnish_esi_adaptive_nonce_identity_is_declared()
            ? $registry_class::instance()->get('wordpress-nonce-adaptive') : null;
        $adaptive = $adaptive && ultracache_varnish_esi_private_definition_is_enabled($adaptive) ? $adaptive : null;
        // Old VCL and native LiteSpeed retain their original logged-in output.
        if (is_user_logged_in() && !$adaptive) { return $html; }
        $native_attributes = array();
        if ('varnish' === $provider && empty(Ultra_Cache_WP::get_varnish_esi_capability_status()['attributeCompositionVerified'])) {
            $tags = new WP_HTML_Tag_Processor($html);
            while ($tags->next_tag()) {
                foreach ((array) $tags->get_attribute_names_with_prefix('') as $name) {
                    $value = $tags->get_attribute($name);
                    if (is_string($value)) { $native_attributes[] = $value; }
                }
            }
        }
        foreach (array_keys(self::$actions) as $action) {
            $nonce = wp_create_nonce($action);
            $values = array($nonce);
            // A provider can print its nonce before the native tick changes and
            // our final buffer pass can run afterwards. Recognize WordPress's
            // still-valid previous value too; never leave it in a public parent.
            // This only matches existing output, and the native verifier remains
            // authoritative, including when nonce functions are pluggable.
            $uid = self::$identities[$action] ?? get_current_user_id();
            $previous = substr(wp_hash((wp_nonce_tick($action) - 1) . '|' . $action . '|' . $uid . '|'
                . wp_get_session_token(), 'nonce'), -12, 10);
            if (false !== strpos($html, $previous) && 2 === wp_verify_nonce($previous, $action)) { $values[] = $previous; }
            $values = array_values(array_filter($values, static fn($value) => false !== strpos($html, $value)));
            if (!$values) { continue; }
            foreach ($native_attributes as $value) {
                foreach ($values as $native_value) { if (false !== strpos($value, $native_value)) { continue 3; } }
            }
            $uid = self::$identities[$action] ?? 0;
            $scope = self::scope($action);
            if (!is_user_logged_in() && !empty($uid)) {
                // Woo's real anonymous nonce identity is its customer/session ID.
                // Other integrations can keep their native nonce until their
                // actual session transport is declared, rather than use a wrong one.
                if (!function_exists('WC') || !WC()->session || (string) WC()->session->get_customer_id() !== (string) $uid) { continue; }
                $scope = 'private';
            }
            $definition = $adaptive ?: $registry_class::instance()->get('wordpress-nonce-' . $scope);
            $allowed = 'private' === $scope ? 'ultracache_' . $provider . '_esi_private_definition_is_enabled' : $enabled;
            if (!$definition || (!$adaptive && ('private' === $scope ? !$allowed($definition) : !$enabled()))) { continue; }
            $context = array('action' => (string) $action);
            if ($adaptive) { $context['identity'] = 'wordpress'; }
            $token = $registry_class::instance()->create_context_token($definition['id'], $context);
            if (is_wp_error($token)) { continue; }
            $marker = 'uc-esi-nonce-v1-' . $provider . '-' . $token;
            self::$original_values[$marker] = $values[0];
            $html = str_replace($values, $marker, $html);
        }
        return $html;
    }

    /** Expand only our signed nonce markers, after JS serialization and before delivery/storage. */
    public static function finalize($html, $browser = false)
    {
        if (!is_string($html) || false === strpos($html, 'uc-esi-nonce-v1-')) { return $html; }
        $new_session = false;
        $composition = array('varnish' => false, 'litespeed' => false);
        if ($browser) {
            foreach (headers_list() as $header) {
                if (preg_match('/^Set-Cookie:\s*wp_woocommerce_session_/i', $header)) { $new_session = true; }
                if (preg_match('/^Surrogate-Control:.*ESI\/1\.0/i', $header)) { $composition['varnish'] = true; }
                if (preg_match('/^X-LiteSpeed-Cache-Control:.*\besi=on\b/i', $header)) { $composition['litespeed'] = true; }
            }
        }
        return preg_replace_callback('/uc-esi-nonce-v1-(varnish|litespeed)-([A-Za-z0-9_-]+\.[a-f0-9]{64})/',
            static function ($match) use ($browser, $new_session, $composition) {
                $provider = $match[1];
                $class = 'varnish' === $provider ? 'Ultra_Cache_Varnish_ESI_Registry' : 'Ultra_Cache_LiteSpeed_ESI_Registry';
                $decoded = $class::instance()->decode_context_token($match[2]);
                if (is_wp_error($decoded) || !in_array($decoded['definition']['id'], array('wordpress-nonce-public', 'wordpress-nonce-private', 'wordpress-nonce-adaptive'), true)) {
                    return $match[0]; // An arbitrary producer's text is not our issued fragment.
                }
                $private = 'private' === $decoded['definition']['scope'];
                if ($browser && (!$composition[$provider] || ($private && $new_session))) {
                    // Private/BYPASS deliveries do not necessarily request ESI composition.
                    // A new response session cookie is not in the child's request either.
                    // Stored public HTML is finalized separately with signed includes.
                    return self::$original_values[$match[0]] ?? wp_create_nonce($decoded['context']['action']);
                }
                $args = array('ultracache_' . ('varnish' === $provider ? 'esi' : 'litespeed_esi') => $match[2]);
                if ('wordpress-nonce-adaptive' === $decoded['definition']['id']) {
                    $args['esi_identity'] = 'wordpress';
                    if ('private' === self::scope($decoded['context']['action'])) { $args['esi_scope'] = 'private'; }
                } elseif ($private && 'varnish' === $provider) { $args['esi_scope'] = 'private'; }
                $url = wp_make_link_relative(add_query_arg($args, home_url('/')));
                $control = 'litespeed' === $provider ? " cache-control='" . ($private ? 'no-cache' : 'public,max-age=' . self::ttl($decoded['context']['action'])) . "'" : '';
                return "<esi:include src='" . esc_attr($url) . "'" . $control . ' />';
            }, $html);
    }

    public static function ttl($action)
    {
        return max(1, (int) ceil(apply_filters('nonce_life', DAY_IN_SECONDS, $action) / 2));
    }

    /** Render the cookie-free form identity; private issuance refreshes it after cookies. */
    public static function render_guest(array $context, array $definition)
    {
        $refresh = false;
        $rendered = self::with_guest_identity($context, static function () use ($context, $definition) {
            $output = self::native_render($context, $definition);
            if (is_wp_error($output)) { return $output; }
            $deadline = self::guest_valid_until((string) ($context['action'] ?? ''), $output);
            return is_wp_error($deadline) ? $deadline : array('html' => $output, 'validUntil' => $deadline);
        }, $refresh);
        if (is_wp_error($rendered)) { return $rendered; }
        $rendered['formNonce'] = $refresh
            ? array('action' => (string) ($context['action'] ?? ''), 'nonce' => $rendered['html']) : null;
        return $rendered;
    }

    /** Guest bytes and their input claim use the same actual native nonce identity. */
    private static function with_guest_identity(array $context, callable $render, &$refresh = false)
    {
        $action = (string) ($context['action'] ?? '');
        $previous = self::$identities[$action] ?? null;
        $present = array_key_exists($action, self::$identities);
        $refresh = false;
        $isolate = static function ($uid, $requested) use ($action, &$refresh) {
            if ($requested !== $action || empty($uid) || is_user_logged_in()
                || !Ultra_Cache_WooCommerce_Application_State::is_guest_empty_cart()) { return $uid; }
            $native = array(WC()->session, 'maybe_update_nonce_user_logged_out');
            // Isolate only Woo's actual newly-created session identity. Other
            // nonce identity filters retain their native result and protection.
            if (is_callable($native) && false !== has_filter('nonce_user_logged_out', $native)
                && (string) call_user_func($native, 0, $action) === (string) $uid) {
                $refresh = true;
                return 0;
            }
            return $uid;
        };
        add_filter('nonce_user_logged_out', $isolate, PHP_INT_MAX - 1, 2);
        try {
            return $render();
        } finally {
            remove_filter('nonce_user_logged_out', $isolate, PHP_INT_MAX - 1);
            if ($present) { self::$identities[$action] = $previous; }
            else { unset(self::$identities[$action]); }
        }
    }

    /** Native UID-0 output is reusable until its real WordPress validity ends. */
    public static function guest_valid_until($action, $output)
    {
        $current = wp_create_nonce($action);
        if (is_user_logged_in() || !empty(self::$identities[$action]) || '' !== wp_get_session_token()
            || !is_string($output) || !hash_equals($current, $output) || 1 !== wp_verify_nonce($output, $action)) {
            return new WP_Error('ultracache_guest_nonce_identity', 'The nonce requires its actual visitor identity.', array(
                'action' => (string) $action, 'identityBound' => !empty(self::$identities[$action]),
                'sessionBound' => '' !== wp_get_session_token(),
                'valueCurrent' => is_string($output) && hash_equals($current, $output)));
        }
        $half_life = (float) apply_filters('nonce_life', DAY_IN_SECONDS, $action) / 2;
        return min((int) floor((wp_nonce_tick($action) + 1) * $half_life), time() + self::ttl($action));
    }

    /** Canonicalize our signed directives only in the metadata reader's local copy. */
    public static function metadata_html($html, $provider, callable $register)
    {
        $html = self::finalize($html);
        return preg_replace_callback("~<esi:include src='([^']+)'(?: cache-control='[^']+')? />~",
            static function ($match) use ($provider, $register) {
                $query = wp_parse_url(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_QUERY);
                parse_str((string) $query, $args);
                $key = 'varnish' === $provider ? 'ultracache_esi' : 'ultracache_litespeed_esi';
                if (!is_string($args[$key] ?? null)) { return $match[0]; }
                $class = 'varnish' === $provider ? 'Ultra_Cache_Varnish_ESI_Registry' : 'Ultra_Cache_LiteSpeed_ESI_Registry';
                $decoded = $class::instance()->decode_context_token($args[$key]);
                if (is_wp_error($decoded) || !in_array($decoded['definition']['id'], array('wordpress-nonce-public', 'wordpress-nonce-private', 'wordpress-nonce-adaptive'), true)) { return $match[0]; }
                $canonical = str_replace("'", '"', $match[0]);
                $register($canonical, $decoded['definition']);
                return $canonical;
            }, $html);
    }
}

add_filter('nonce_life', array('Ultra_Cache_ESI_Nonces', 'observe_lifetime'), PHP_INT_MAX, 2);
add_filter('nonce_user_logged_out', array('Ultra_Cache_ESI_Nonces', 'observe_identity'), PHP_INT_MAX, 2);
add_action('wp_loaded', array('Ultra_Cache_ESI_Nonces', 'register_fragments'), 0);
add_filter('ultracache_esi_private_transport_cookie_names', array('Ultra_Cache_ESI_Nonces', 'auth_transport_names'), 10, 2);
add_filter('ultracache_esi_private_transport_cookie_prefixes', array('Ultra_Cache_ESI_Nonces', 'auth_transport_prefixes'), 10, 2);
