<?php
/** Runtime for the existing authenticated early delivery phase. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Varnish_Reuse_Finalization_Bootstrap
{
    private static $loaded = false;

    /** Yield between observations of this fill's own producer only. */
    public static function pause_observation()
    {
        usleep(25000);
    }

    /**
     * Root owns the trusted finalizer and response. The entry MUST terminate on
     * both success and refusal; returning to normal wp-settings is not allowed.
     * No request value names a callback/file, and no renderer/issuer is called.
     */
    public static function run(array $server, $credential, ?callable $finalizer = null)
    {
        $root = dirname(__DIR__, 4) . '/';
        // These definition-only dependencies need no wpdb, cache or provider.
        require_once ABSPATH . WPINC . '/class-wp-error.php';
        require_once $root . 'includes/core/page-cache-snapshot-functions.php';
        require_once __DIR__ . '/class-mutation-wire.php';
        $accepted = Ultra_Cache_Varnish_Mutation_Wire::verify_finalization($server, $credential);
        if (is_wp_error($accepted)) { return $accepted; }
        try {
            self::prepare_core();
            self::prepare_owners($root);
            // Resolve the real owner only after its definition/autoloader exists.
            // A caller-supplied early callback should likewise be a trusted closure.
            $finalizer = $finalizer ?? array('Ultra_Cache_Varnish_Private_Reuse_Finalization', 'complete');
            return $finalizer($accepted, $server['REQUEST_URI']);
        } catch (Throwable $error) {
            $reason = 'native-bootstrap-dependency-unavailable';
            if ($error instanceof RuntimeException) { $reason = $error->getMessage(); }
            elseif (preg_match('/\ACall to undefined function ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\(\)/', $error->getMessage(), $missing)) {
                $reason = 'native-bootstrap-function-unavailable:' . $missing[1];
            } elseif (preg_match('/\A(?:Class|Interface|Trait) "([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)" not found/', $error->getMessage(), $missing)) {
                $reason = 'native-bootstrap-class-unavailable:' . $missing[1];
            } elseif (preg_match('/\AUndefined constant "([A-Za-z_][A-Za-z0-9_]*)"/', $error->getMessage(), $missing)) {
                $reason = 'native-bootstrap-constant-unavailable:' . $missing[1];
            }
            return new WP_Error('ultracache_finalize_bootstrap', 'The early finalization runtime is unavailable.',
                array('reason' => $reason, 'dependency' => array('type' => get_class($error),
                    'file' => basename($error->getFile()), 'line' => $error->getLine())));
        }
    }

    /** Actual pre-plugin Core functions, native wpdb and request-local Core cache. */
    private static function prepare_core()
    {
        global $wpdb, $table_prefix;
        if (self::$loaded) { return; }
        if (did_action('muplugins_loaded') || did_action('plugins_loaded') || did_action('setup_theme') || did_action('init')
            || function_exists('WC') || class_exists('YITH_WCWL', false)) {
            throw new RuntimeException('normal-provider-bootstrap-already-ran');
        }
        // This phase cannot select an unresolved blog by silently assuming 1,
        // or execute arbitrary sunrise/db drop-ins to manufacture that context.
        if (is_multisite()) { throw new RuntimeException('native-multisite-context-not-yet-qualified'); }
        if (is_file(WP_CONTENT_DIR . '/db.php')) { throw new RuntimeException('custom-database-bootstrap-not-yet-qualified'); }
        foreach (array('class-wp-list-util.php', 'formatting.php', 'meta.php', 'functions.php',
            'class-wp-meta-query.php', 'class-wp-matchesmapregex.php', 'class-wp.php', 'pomo/mo.php', 'l10n.php') as $file) {
            if ('formatting.php' === $file && is_file(ABSPATH . WPINC . '/utf8.php')) { require_once ABSPATH . WPINC . '/utf8.php'; }
            require_once ABSPATH . WPINC . '/' . $file;
        }
        if (!isset($wpdb)) { require_wp_db(); }
        if (!($wpdb instanceof wpdb) || 'wpdb' !== get_class($wpdb) || !$wpdb->ready || !is_string($table_prefix)) {
            throw new RuntimeException('native-database-bootstrap-unavailable');
        }
        wp_set_wpdb_vars();
        if (!function_exists('wp_cache_get')) {
            // A private protocol read needs no external Redis/APCu/session boot.
            require_once ABSPATH . WPINC . '/cache.php';
            wp_cache_init();
        } elseif (!isset($GLOBALS['wp_object_cache']) || 'WP_Object_Cache' !== get_class($GLOBALS['wp_object_cache'])) {
            throw new RuntimeException('custom-early-object-cache-not-yet-qualified');
        }
        if (!defined('MULTISITE')) { define('MULTISITE', false); }
        require_once ABSPATH . WPINC . '/default-filters.php';
        require_once ABSPATH . WPINC . '/link-template.php';
        require_once ABSPATH . WPINC . '/general-template.php';
        require_once ABSPATH . WPINC . '/pluggable.php';
        // Existing settings use Core's pure schema validators. This does not
        // instantiate a REST server, register a route or dispatch a request.
        require_once ABSPATH . WPINC . '/rest-api.php';
        wp_plugin_directory_constants();
        if (!isset($GLOBALS['wp_plugin_paths'])) { $GLOBALS['wp_plugin_paths'] = array(); }
        wp_cookie_constants(); // Names only; never an auth/session cookie issuer.
        self::prepare_http();
    }

    /** Reuse WordPress's real HTTP implementation, not another infrastructure client. */
    private static function prepare_http()
    {
        $core = ABSPATH . WPINC . '/';
        require_once $core . 'Requests/src/Autoload.php';
        \WpOrg\Requests\Autoload::register();
        foreach (array('class-wp-http.php', 'class-wp-http-streams.php', 'class-wp-http-curl.php',
            'class-wp-http-proxy.php', 'class-wp-http-cookie.php', 'class-wp-http-encoding.php',
            'class-wp-http-response.php', 'class-wp-http-requests-response.php', 'class-wp-http-requests-hooks.php', 'http.php') as $file) {
            require_once $core . $file;
        }
    }

    private static function prepare_owners($root)
    {
        if (self::$loaded) { return; }
        foreach (array('ULTRACACHE_FILE' => $root . 'ultracache.php', 'ULTRACACHE_PATH' => $root,
            'ULTRACACHE_SETTINGS_KEY' => 'ultracache_settings', 'ULTRACACHE_CRON_WARM_STATE_KEY' => 'ultracache_cron_warm_state',
            'ULTRACACHE_CRON_WARM_LOCK_KEY' => 'ultracache_cron_warm_lock', 'ULTRACACHE_MANUAL_WARM_STATE_KEY' => 'ultracache_manual_warm_state',
            'ULTRACACHE_CRAWL_SCOPE_SUMMARY_KEY' => 'ultracache_crawl_scope_summary', 'ULTRACACHE_WP_CACHE_MANAGED_KEY' => 'ultracache_wp_cache_managed') as $key => $value) {
            if (!defined($key)) { define($key, $value); }
        }
        if (!defined('ULTRACACHE_VERSION')) { define('ULTRACACHE_VERSION', get_file_data(ULTRACACHE_FILE, array('version' => 'Version'))['version']); }
        if (!defined('ULTRACACHE_BASENAME')) { define('ULTRACACHE_BASENAME', plugin_basename(ULTRACACHE_FILE)); }
        if (!defined('ULTRACACHE_URL')) { define('ULTRACACHE_URL', plugin_dir_url(ULTRACACHE_FILE)); }
        require_once $root . 'includes/core/functions.php';
        require_once $root . 'includes/core/lifecycle-contract.php';
        require_once $root . 'includes/bootstrap/class-class-loader.php';
        Ultra_Cache_Class_Loader::register();
        // Read an already completed installation. Never initialize or migrate it.
        $hint = Ultra_Cache_Storage_Lifecycle::current_hint();
        if ('' === $hint) { throw new RuntimeException('completed-native-storage-unavailable'); }
        if (!defined('ULTRACACHE_STORAGE_INCARNATION')) { define('ULTRACACHE_STORAGE_INCARNATION', $hint); }
        if ($hint !== ULTRACACHE_STORAGE_INCARNATION || true !== Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            throw new RuntimeException('native-storage-authority-not-current');
        }
        require_once $root . 'includes/core/html-cache-functions.php';
        require_once $root . 'includes/core/srcset-functions.php';
        require_once $root . 'includes/integrations/varnish/esi/functions.php';
        require_once $root . 'includes/integrations/litespeed/esi/functions.php';
        require_once $root . 'includes/integrations/woocommerce/functions.php';
        require_once $root . 'includes/integrations/varnish/esi/class-varnish-delivery.php';
        require_once $root . 'includes/core/class-public-variants.php';
        require_once $root . 'includes/integrations/woocommerce/class-woocommerce-application-state.php';
        require_once $root . 'includes/bootstrap/class-ultra-cache-wp-definition.php';
        // Existing real classes remain lazy until the root finalizer needs them.
        self::$loaded = true;
    }
}
