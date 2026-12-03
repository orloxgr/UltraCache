<?php
/** Installed resolver metadata over the existing authenticated capabilities operation. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Public_Selection_Registration
{
    const STATE = 'ultracache_state:public_selection';
    private static $pending = false;
    private static $retiring = null;

    /** Stable frontend base; language routes and the WP core/admin path are not separate applications. */
    public static function scope()
    {
        return ultracache_varnish_public_selection_scope();
    }

    private static function declaration()
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $settings = Ultra_Cache_WP::get_settings();
        $names = Ultra_Cache_Public_Variants::configured_names();
        $declaration = array('enabled' => !empty($connection['enabled']) && !empty($settings['enabled']),
            'wordpressPolicy' => $settings['cookie_policy_digest'], 'names' => $names, 'scope' => self::scope(),
            'reusePolicy' => ultracache_varnish_private_reuse_policy(),
            'fragmentDeliveryVersion' => 1, 'fragmentDeliveryRoute' => wp_make_link_relative(site_url('/index.php')),
            'fragmentCachingEnabled' => ultracache_fragment_caching_enabled(),
            'fragmentSubsetVersion' => 1,
            'fragmentReuseVersion' => 1,
            'publicSourceVersion' => 1, 'publicSourceProjectionVersion' => 1,
            'inlineVersion' => function_exists('ultracache_varnish_inline_selection_supported')
                && Ultra_Cache_Guest_Publication::available() ? 1 : 0,
            'personalSelectionVersion' => function_exists('ultracache_varnish_personal_selection_supported')
                && Ultra_Cache_Guest_Publication::available() ? 1 : 0,
            'guestPublicEsiVersion' => function_exists('ultracache_varnish_guest_public_esi_supported')
                && Ultra_Cache_Guest_Publication::available() ? 1 : 0,
            'fragmentPublicSeedVersion' => function_exists('ultracache_varnish_fragment_public_seed_supported')
                && Ultra_Cache_Guest_Publication::available() ? 1 : 0,
            'backendFeaturesVersion' => function_exists('ultracache_varnish_backend_features_supported') ? 1 : 0,
            'guestPolicy' => Ultra_Cache_Guest_Publication::available() ? Ultra_Cache_Guest_Publication::policy() : '');
        return !empty($connection['enabled']) ? $declaration : self::teardown_declaration($declaration);
    }

    /** Parent OFF retains fragments; actual connection retirement removes participation. */
    private static function teardown_declaration(array $declaration)
    {
        $declaration['enabled'] = false;
        unset($declaration['fragmentDeliveryVersion'], $declaration['fragmentDeliveryRoute'], $declaration['fragmentCachingEnabled'], $declaration['fragmentSubsetVersion'], $declaration['fragmentReuseVersion']);
        return $declaration;
    }

    private static function identity(array $declaration, array $connection)
    {
        return hash('sha256', serialize(array($declaration, $connection['mode'], $connection['servers'],
            ultracache_get_configured_site_origin())));
    }

    public static function schedule() { self::$pending = true; }

    /** Application storage when no native transport exists, not a failed-native fallback. */
    public static function sql_fragment_transport_is_available(array $connection)
    {
        if (empty($connection['enabled']) || 'admin' === ($connection['mode'] ?? null)) { return true; }
        if ('http' !== ($connection['mode'] ?? null) || empty($connection['servers'])) { return false; }
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (($state['identity'] ?? null) !== self::identity(self::declaration(), $connection)) { return false; }
        foreach ($connection['servers'] as $endpoint) {
            $accepted = $state['endpoints'][$endpoint] ?? array();
            // "available" is produced only by a successful authenticated capabilities
            // response. Basic advertises no native selection/fragment participation.
            // Unknown, failed and native-capable endpoints never authorize SQL here.
            if ('available' !== ($accepted['status'] ?? null) || false !== ($accepted['supported'] ?? null)) { return false; }
        }
        return true;
    }

    /** Exact accepted parent gate: using it never purges individual fragments. */
    public static function parent_delivery_is_registered()
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? null) || empty($connection['servers'])) { return false; }
        $declaration = self::declaration();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (($state['identity'] ?? null) !== self::identity($declaration, $connection)) { return false; }
        foreach ($connection['servers'] as $endpoint) {
            $registered = $state['endpoints'][$endpoint] ?? array(); $selection = $registered['selection'] ?? array();
            if (empty($registered['registered']) || ($selection['enabled'] ?? null) !== $declaration['enabled']
                || ($selection['scope'] ?? null) !== $declaration['scope']
                || ($selection['wordpressPolicy'] ?? null) !== $declaration['wordpressPolicy']
                || ($selection['fragmentDeliveryVersion'] ?? null) !== 1
                || ($selection['fragmentDeliveryRoute'] ?? null) !== $declaration['fragmentDeliveryRoute']
                || ($selection['fragmentCachingEnabled'] ?? null) !== $declaration['fragmentCachingEnabled']) { return false; }
        }
        return true;
    }

    /** Tagged guest bodies require the additive, authenticated fragment capability. */
    public static function fragment_anonymous_authority_is_registered()
    {
        if (!self::parent_delivery_is_registered()) { return false; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        foreach ($connection['servers'] as $endpoint) {
            if (true !== ($state['endpoints'][$endpoint]['selection']['fragmentAnonymousAuthorityDeclared'] ?? null)) { return false; }
        }
        return true;
    }

    /** Scheduled subsets require local support or every accepted native endpoint. */
    public static function fragment_subset_is_available()
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (self::sql_fragment_transport_is_available($connection)) { return true; }
        if (!self::parent_delivery_is_registered()) { return false; }
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        foreach ($connection['servers'] as $endpoint) {
            if (true !== ($state['endpoints'][$endpoint]['selection']['fragmentSubsetDeclared'] ?? null)) { return false; }
        }
        return true;
    }

    public static function fragment_reuse_is_registered()
    {
        if (!self::parent_delivery_is_registered()) { return false; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        foreach ($connection['servers'] as $endpoint) {
            if (true !== ($state['endpoints'][$endpoint]['selection']['fragmentReuseDeclared'] ?? null)) { return false; }
        }
        return true;
    }

    /** Compressed native batches require every authenticated, registered endpoint. */
    public static function fragment_batch_compression_is_registered()
    {
        if (!self::parent_delivery_is_registered()) { return false; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        foreach ($connection['servers'] as $endpoint) {
            if (true !== ($state['endpoints'][$endpoint]['selection']['fragmentBatchCompressionDeclared'] ?? null)) { return false; }
        }
        return true;
    }

    /** Local accepted metadata only; Basic/standalone never start private mutation journals. */
    public static function has_private_mutation_contract(array $connection)
    {
        if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? null) || empty($connection['servers'])) { return false; }
        $declaration = self::declaration();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (($state['identity'] ?? null) !== self::identity($declaration, $connection)) { return false; }
        foreach ($connection['servers'] as $endpoint) {
            $registered = $state['endpoints'][$endpoint] ?? array(); $selection = $registered['selection'] ?? array();
            if (empty($registered['registered']) || 1 !== ($selection['privateAuthorityVersion'] ?? null)
                || ($selection['scope'] ?? null) !== $declaration['scope']
                || ($selection['wordpressPolicy'] ?? null) !== $declaration['wordpressPolicy']) { return false; }
            if (empty($declaration['enabled']) && (($selection['enabled'] ?? null) !== false
                || ($selection['fragmentDeliveryVersion'] ?? null) !== 1
                || ($selection['fragmentDeliveryRoute'] ?? null) !== $declaration['fragmentDeliveryRoute']
                || ($selection['fragmentCachingEnabled'] ?? null) !== $declaration['fragmentCachingEnabled'])) { return false; }
        }
        return true;
    }

    /** A completed source replaces only its own parent, never sibling cookie/image objects. */
    public static function owns_publication_replacement()
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $declaration = self::declaration();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (empty($declaration['enabled']) || 'http' !== $connection['mode'] || empty($connection['key'])
            || empty($connection['servers']) || ($state['identity'] ?? '') !== self::identity($declaration, $connection)) { return false; }
        foreach ($connection['servers'] as $endpoint) {
            $registered = $state['endpoints'][$endpoint] ?? array();
            $selection = $registered['selection'] ?? array();
            if (empty($registered['registered']) || (1 !== ($selection['publicationReselectVersion'] ?? 0)
                    && 1 !== ($registered['publicationReselectObserved'] ?? 0))
                || ($selection['wordpressPolicy'] ?? '') !== $declaration['wordpressPolicy']
                || ($selection['scope'] ?? '') !== $declaration['scope']
                || !preg_match('/\A[a-f0-9]{64}\z/D', $selection['epoch'] ?? '')
                || !preg_match('/\A[a-f0-9]{64}\z/D', $selection['nativePolicy'] ?? '')) { return false; }
        }
        return true;
    }

    /** Called only after the existing authenticated prepare and actual source manifest validate. */
    public static function observe_publication_reselect(array $entry, array $manifest)
    {
        if ('prepare' !== ($entry['phase'] ?? '')
            || '1' !== ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLICATION_RESELECT_VERSION')) { return; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $declaration = self::declaration();
        if (empty($declaration['enabled']) || 'http' !== $connection['mode'] || empty($connection['key'])
            || !hash_equals($connection['key'], ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_AUTHORIZATION'))
            || ($manifest['context']['policy'] ?? '') !== $declaration['wordpressPolicy']) { return; }
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        $identity = self::identity($declaration, $connection);
        if (($state['identity'] ?? '') !== $identity) { return; }
        $epoch = ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_EPOCH');
        $native = ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_NATIVE_POLICY');
        $matches = array();
        foreach ($connection['servers'] as $endpoint) {
            $registered = $state['endpoints'][$endpoint] ?? array();
            $selection = $registered['selection'] ?? array();
            if (!empty($registered['registered']) && preg_match('/\A[a-f0-9]{64}\z/D', $epoch)
                && preg_match('/\A[a-f0-9]{64}\z/D', $native) && ($selection['epoch'] ?? '') === $epoch
                && ($selection['nativePolicy'] ?? '') === $native && ($selection['scope'] ?? '') === $declaration['scope']
                && ($selection['wordpressPolicy'] ?? '') === $declaration['wordpressPolicy']) { $matches[] = $endpoint; }
        }
        // A request cannot grant a feature to an endpoint it does not identify.
        if (1 !== count($matches)) { return; }
        $endpoint = $matches[0];
        if (1 === ($state['endpoints'][$endpoint]['publicationReselectObserved'] ?? 0)) { return; }
        $expected = $state['endpoints'][$endpoint];
        ultracache_mutate_state_record(self::STATE, static function ($current) use ($identity, $endpoint, $expected) {
            if (($current['identity'] ?? '') === $identity && ($current['endpoints'][$endpoint] ?? null) === $expected) {
                $current['endpoints'][$endpoint]['publicationReselectObserved'] = 1;
            }
            return $current;
        });
    }

    /** The first Warm after an upgrade must declare its current policy before loopback I/O. */
    public static function prepare_warm()
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (empty($connection['enabled']) || 'http' !== $connection['mode'] || empty($connection['key'])) { return; }
        $declaration = self::declaration();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (($state['identity'] ?? '') === self::identity($declaration, $connection)) { return; }
        self::schedule();
        self::synchronize();
    }

    /** Authenticate a bounded refill of the existing stateful public parent, never a visitor request. */
    public static function warm_parent_headers($url, $accept)
    {
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $declaration = self::declaration();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (empty($declaration['enabled']) || empty($connection['enabled']) || 'http' !== $connection['mode'] || empty($connection['key'])
            || ($state['identity'] ?? '') !== self::identity($declaration, $connection)) { return false; }
        $parts = wp_parse_url($url);
        if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', array('http', 'https'), true)) { return false; }
        $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        foreach (($state['endpoints'] ?? array()) as $endpoint) {
            $selection = $endpoint['selection'] ?? array();
            if (empty($endpoint['registered']) || 1 !== ($selection['warmProjectionVersion'] ?? 0)
                || ($selection['guestPolicy'] ?? '') !== $declaration['guestPolicy']
                || ($selection['wordpressPolicy'] ?? '') !== $declaration['wordpressPolicy']
                || ($selection['scope'] ?? '') !== $declaration['scope']) { continue; }
            // The public-only delivery contract is an authenticated opt-in.
            // Older accepted endpoints retain the original signed parent flow.
            $public_only = 1 === ($selection['warmDeliveryVersion'] ?? 0);
            $message = implode("\n", array_merge($public_only
                ? array('ultracache-warm-projection-v2', 'parent-v1', 'public-parent-only', 'GET')
                : array('ultracache-warm-projection-v1', 'parent-v1', 'GET'), array(
                $selection['canonicalHost'] ?? strtolower($parts['host']), $uri, $parts['scheme'], (string) $accept,
                $selection['scope'], $selection['nativePolicy'], $selection['wordpressPolicy'],
                $selection['guestPolicy'], $selection['epoch'])));
            $headers = array('X-UltraCache-Warm-Projection' => 'parent-v1',
                'X-UltraCache-Warm-Projection-Authorization' => 'v1:' . hash_hmac('sha256', $message, $connection['key']));
            if ($public_only) { $headers['X-UltraCache-Warm-Delivery'] = 'public-parent-only'; }
            return $headers;
        }
        return false;
    }

    /** Retain the old request-local transport before changing a connection; never persist its key. */
    public static function before_settings($value, $old)
    {
        $keys = array_fill_keys(array('varnishCliEnabled', 'varnishConnectionConfigured', 'varnishCliServers', 'varnishCliMode'), true);
        if (array_intersect_key((array) $value, $keys) !== array_intersect_key((array) $old, $keys)) {
            self::capture_retiring();
        }
        return $value;
    }

    private static function capture_retiring()
    {
        if (null !== self::$retiring) { return; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $connection['siteOrigin'] = ultracache_get_configured_site_origin();
        self::$retiring = array('connection' => $connection, 'declaration' => self::declaration());
    }

    public static function before_home($value, $old)
    {
        if ($value !== $old) { self::capture_retiring(); }
        return $value;
    }

    public static function changed($name, $old = null, $value = null)
    {
        if (in_array($name, array('_wcml_settings', 'active_plugins', 'active_sitewide_plugins', 'home', ULTRACACHE_SETTINGS_KEY), true)) { self::schedule(); }
    }

    /** Hints only trigger an authenticated probe to saved endpoints; they cannot install actions. */
    public static function observe_origin()
    {
        if ('1' !== ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_VERSION')) { return; }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        if (empty($connection['enabled']) || 'http' !== $connection['mode']) { return; }
        $declaration = self::declaration();
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (($state['identity'] ?? '') !== self::identity($declaration, $connection)) { self::schedule(); return; }
        $epoch = ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_EPOCH');
        $native = ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_NATIVE_POLICY');
        foreach (($state['endpoints'] ?? array()) as $endpoint) {
            if (!empty($endpoint['registered']) && ($endpoint['selection']['epoch'] ?? '') === $epoch
                && ($endpoint['selection']['nativePolicy'] ?? '') === $native
                && ('1' !== ultracache_server_value('HTTP_X_ULTRACACHE_VCL_GUEST_PUBLICATION_VERSION')
                    || ($endpoint['selection']['guestPolicy'] ?? '') === $declaration['guestPolicy'])) { return; }
        }
        self::schedule();
    }

    public static function synchronize()
    {
        if (!self::$pending) { return; }
        self::$pending = false;
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $declaration = self::declaration();
        if (is_array(self::$retiring) && !empty(self::$retiring['connection']['enabled'])) {
            $retiring = self::$retiring; self::$retiring = null;
            Ultra_Cache_WP::register_varnish_public_selection(self::teardown_declaration($retiring['declaration']), $retiring['connection']);
        }
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        // Standalone sites do not make a network request or create a registration row.
        if (empty($connection['enabled']) && !$state) { return; }
        $results = Ultra_Cache_WP::register_varnish_public_selection($declaration, $connection);
        if (!$results) { return; }
        $payload = array('identity' => self::identity($declaration, $connection), 'declaration' => $declaration,
            'endpoints' => $results);
        if ($payload === $state) { return; }
        ultracache_mutate_state_record(self::STATE, static fn() => $payload);
    }

    public static function deactivate()
    {
        $state = ultracache_get_state_record_read_only(self::STATE)['payload'] ?? array();
        if (!$state) { return; }
        Ultra_Cache_WP::register_varnish_public_selection(self::teardown_declaration(self::declaration()));
        // A later activation must register again even within the same native epoch.
        ultracache_delete_state_record(self::STATE);
    }
}

add_action('plugins_loaded', array('Ultra_Cache_Public_Selection_Registration', 'observe_origin'), PHP_INT_MAX - 1);
add_filter('pre_update_option_' . ULTRACACHE_SETTINGS_KEY, array('Ultra_Cache_Public_Selection_Registration', 'before_settings'), 20, 2);
add_filter('pre_update_option_home', array('Ultra_Cache_Public_Selection_Registration', 'before_home'), 20, 2);
add_action('updated_option', array('Ultra_Cache_Public_Selection_Registration', 'changed'), 30, 3);
add_action('added_option', array('Ultra_Cache_Public_Selection_Registration', 'changed'), 30, 2);
add_action('update_site_option', array('Ultra_Cache_Public_Selection_Registration', 'changed'), 30, 1);
add_action('add_site_option', array('Ultra_Cache_Public_Selection_Registration', 'changed'), 30, 1);
add_action('shutdown', array('Ultra_Cache_Public_Selection_Registration', 'synchronize'), 110);
add_action('deactivate_' . plugin_basename(ULTRACACHE_FILE), array('Ultra_Cache_Public_Selection_Registration', 'deactivate'), 5);
