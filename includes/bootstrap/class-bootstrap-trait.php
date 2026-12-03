<?php
/**
 * Bootstrap dependency loading, hook registration, and component startup.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Bootstrap_Trait
{
    public static function instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        ultracache_request_profile_checkpoint('ultracache_wp_construct_start');
        $this->register_hooks();
        ultracache_request_profile_checkpoint('ultracache_hooks_registered');
    }

    private function load_rest_api_dependency()
    {
        return class_exists('Ultra_Cache_Rest_API');
    }

    private function load_wp_cli_dependency()
    {
        if (!defined('WP_CLI') || !WP_CLI) {
            return false;
        }

        return class_exists('Ultra_Cache_WP_CLI');
    }

    private function register_request_profile_hooks()
    {
        if (!ultracache_request_profiler_enabled()) {
            return;
        }

        $hooks = array(
            array('plugins_loaded', -1000, 'plugins_loaded_p-1000'),
            array('plugins_loaded', 0, 'plugins_loaded_p0'),
            array('plugins_loaded', 5, 'plugins_loaded_p5_components'),
            array('plugins_loaded', 18, 'plugins_loaded_p18_before_reconcile'),
            array('plugins_loaded', 19, 'plugins_loaded_p19_before_page_cache_reconcile'),
            array('plugins_loaded', 20, 'plugins_loaded_p20_before_object_cache_reconcile'),
            array('plugins_loaded', 22, 'plugins_loaded_p22_after_reconcile'),
            array('plugins_loaded', PHP_INT_MAX, 'plugins_loaded_end'),
            array('setup_theme', -1000, 'setup_theme_start'),
            array('setup_theme', PHP_INT_MAX, 'setup_theme_end'),
            array('after_setup_theme', -1000, 'after_setup_theme_start'),
            array('after_setup_theme', PHP_INT_MAX, 'after_setup_theme_end'),
            array('init', -1000, 'init_start'),
            array('init', PHP_INT_MAX, 'init_end'),
            array('wp_loaded', -1000, 'wp_loaded_start'),
            array('wp_loaded', PHP_INT_MAX, 'wp_loaded_end'),
            array('template_redirect', -1000, 'template_redirect_global_start'),
            array('template_redirect', PHP_INT_MAX, 'template_redirect_global_end'),
            array('wp_head', -1000, 'wp_head_start'),
            array('wp_head', PHP_INT_MAX, 'wp_head_end'),
            array('shutdown', -1000, 'shutdown_start'),
            array('shutdown', PHP_INT_MAX, 'shutdown_end'),
        );


        foreach ($hooks as $hook) {
            add_action($hook[0], function () use ($hook) {
                ultracache_request_profile_checkpoint($hook[2]);
            }, $hook[1]);
        }


        if (ultracache_request_callback_profiler_enabled()) {
            ultracache_request_profile_start_callback_observation();
        }
    }

    private function register_hooks()
    {
        // Native CLI/cron/auth writes also revoke cached private state. These
        // registrations do no SQL or RPC; the actual write activates its owner.
        Ultra_Cache_WordPress_Session_Mutations::register();
        Ultra_Cache_WordPress_Comment_Mutations::register();
        Ultra_Cache_WordPress_Comment_State::register();
        Ultra_Cache_YITH_Wishlist_Mutations::register();
        Ultra_Cache_WooCommerce_Product_Mutations::register();
        if (isset($_GET['ultracache_critical_css_frame'])) { Ultra_Cache_Critical_CSS::prepare_frame_request(); }
        if (isset($_GET['ultracache_critical_css_source'])) { Ultra_Cache_Critical_CSS::prepare_source_request(); }
        $this->register_request_profile_hooks();
        add_action('plugins_loaded', array(__CLASS__, 'maybe_run_schema_lifecycle_upgrade'), 1);
        add_action('plugins_loaded', array($this, 'bootstrap_components'), 5);
        add_action('admin_init', array('Ultra_Cache_Cookie_Policy_Control', 'maybe_upgrade_shared_defaults'));
        add_action('wp_loaded', array(__CLASS__, 'flush_object_cache_runtime_errors'), PHP_INT_MAX);
        add_action('shutdown', array(__CLASS__, 'flush_object_cache_runtime_errors'), PHP_INT_MAX);
        add_action('ultracache_dashboard_messages_cleanup', array('Ultra_Cache_Error_History', 'cleanup'));
        add_action('update_option_ultracache_settings', array('Ultra_Cache_Error_History', 'reconcile_cleanup'));
        add_action('add_option_ultracache_settings', array('Ultra_Cache_Error_History', 'reconcile_cleanup'));
        if (in_array(ultracache_dashboard_messages_retention(), array('1h', '12h', '24h', '7d'), true)) {
            add_action('wp_loaded', array('Ultra_Cache_Error_History', 'reconcile_cleanup'));
        }
        add_action('plugins_loaded', array(__CLASS__, 'maybe_upgrade_cache_asset_reference_index'), 6);
        add_action('rest_api_init', array($this, 'bootstrap_rest_api'), 0);
        add_filter('action_scheduler_async_request_sleep_seconds', static function ($seconds) {
            if ($seconds <= 0) { return $seconds; }
            // Keep pacing when another action can run after the pause,
            // including work scheduled during it. Otherwise release PHP.
            $pending = ActionScheduler::store()->query_actions(array(
                'status' => ActionScheduler_Store::STATUS_PENDING,
                'date' => new DateTime('@' . (time() + (int) $seconds)),
                'date_compare' => '<=',
                'per_page' => 1,
            ));
            return $pending ? $seconds : 0;
        });
        add_action('plugins_loaded', array($this, 'maybe_upgrade_loaded_object_cache_dropin'), 18);
        if (self::should_run_bootstrap_reconcile_hooks()) {
            add_action('plugins_loaded', array($this, 'reconcile_page_cache_dropin'), 19);
            add_action('plugins_loaded', array($this, 'reconcile_object_cache_dropin'), 20);
        }
        add_filter('query_vars', array($this, 'register_varnish_esi_query_var'));
        add_filter('query_vars', array($this, 'register_litespeed_esi_query_var'));
        add_filter('query_vars', array($this, 'register_varnish_canary_query_var'));
        add_filter('posts_pre_query', array($this, 'maybe_bypass_varnish_esi_fragment_main_query'), -20000, 2);
        add_filter('posts_pre_query', array($this, 'maybe_bypass_litespeed_esi_fragment_main_query'), -19999, 2);
        add_action('template_redirect', array($this, 'maybe_serve_varnish_canary'), -30000);
        add_action('plugins_loaded', array('Ultra_Cache_Varnish_Delivery', 'begin_fragment_operation'), PHP_INT_MAX - 3);
        add_action('template_redirect', array('Ultra_Cache_Varnish_Delivery', 'serve_fragment_operation'), -25000);
        add_action('template_redirect', array($this, 'maybe_serve_varnish_esi_fragment'), -20000);
        add_action('template_redirect', array($this, 'maybe_serve_litespeed_esi_fragment'), -19999);
        add_filter('template_include', array('Ultra_Cache_Varnish_Delivery', 'maybe_serve'), PHP_INT_MAX);
        add_action('init', array('Ultra_Cache_Varnish_Delivery', 'begin_capture'), -1002);
        add_action('init', array($this, 'maybe_mark_ultracache_admin_no_cache'), 0);
        add_action('admin_init', array(__CLASS__, 'maybe_sync_litespeed_cache_rules_schema'), -110);
        add_action('admin_init', array(__CLASS__, 'maybe_sync_woocommerce_endpoint_contract'), -90);
        add_action('admin_init', array(__CLASS__, 'register_dashboard_setting'), 0);
        add_action('updated_option', array(__CLASS__, 'maybe_schedule_woocommerce_endpoint_contract_sync_from_option'), 20, 3);
        add_action('added_option', array(__CLASS__, 'maybe_schedule_woocommerce_endpoint_contract_sync_from_option'), 20, 2);
        add_action('activated_plugin', array(__CLASS__, 'maybe_sync_litespeed_rules_for_plugin_state_change'), 20, 2);
        add_action('deactivated_plugin', array(__CLASS__, 'maybe_sync_litespeed_rules_for_plugin_state_change'), 20, 2);
        add_action('save_post_page', array(__CLASS__, 'maybe_schedule_woocommerce_endpoint_contract_sync_from_page'), 100, 1);
        add_action('shutdown', array(__CLASS__, 'maybe_run_scheduled_woocommerce_endpoint_contract_sync'), PHP_INT_MAX - 40);
        add_action('admin_init', array($this, 'maybe_intercept_plugin_deactivation_request'), -1000);
        add_action('wp_ajax_ultracache_rcb_scanner_reset_frame', array(__CLASS__, 'ultracache_render_real_cookie_banner_scanner_reset_frame'));
        add_action('wp_ajax_nopriv_ultracache_rcb_scanner_reset_frame', array(__CLASS__, 'ultracache_render_real_cookie_banner_scanner_reset_frame'));
        add_action('wp_ajax_ultracache_complianz_scanner_reset_frame', array(__CLASS__, 'ultracache_render_complianz_scanner_reset_frame'));
        add_action('wp_ajax_nopriv_ultracache_complianz_scanner_reset_frame', array(__CLASS__, 'ultracache_render_complianz_scanner_reset_frame'));
        add_action('admin_init', array(__CLASS__, 'cleanup_legacy_dropin_backup_directory'), 1);
        add_action('template_redirect', array($this, 'maybe_serve_html_compression_probe'), -10000);
        add_action('admin_init', array($this, 'maybe_send_ultracache_admin_no_cache_headers'), 0);
        add_action('admin_menu', array($this, 'register_admin_menu'));
        add_action('admin_menu', array($this, 'register_plugin_deactivation_page'));
        add_action('network_admin_menu', array($this, 'register_plugin_deactivation_page'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_plugin_deactivation_assets'));
        add_filter('admin_body_class', array($this, 'add_ultracache_admin_theme_body_class'));
        add_action('admin_enqueue_scripts', array($this, 'suppress_conflicting_admin_assets'), 999);
        // This late page-specific hook only dequeues the same dashboard-only conflicting assets after registration.
        add_action('admin_print_scripts-toplevel_page_ultracache', array($this, 'suppress_conflicting_admin_assets'), 1);
        add_action('admin_print_footer_scripts-toplevel_page_ultracache', array($this, 'suppress_conflicting_admin_assets'), 1);
        add_action('admin_notices', array($this, 'render_admin_notice'));
        add_action('admin_bar_menu', array($this, 'register_admin_bar_menu'), 100);
        add_action('init', array($this, 'handle_admin_bar_actions'));
        add_filter('cron_schedules', array($this, 'register_cron_schedules'));
        add_action('ultracache_scheduled_cache_cleanup', array($this, 'handle_scheduled_cache_cleanup'));
        add_action('ultracache_scheduled_cache_cleanup_retry', array(__CLASS__, 'run_deferred_scheduled_cache_cleanup'), 10, 1);
        add_action('ultracache_cache_asset_refs_gc', array($this, 'handle_cache_asset_refs_gc'));
        add_action('ultracache_cache_asset_refs_gc_catchup', array($this, 'handle_cache_asset_refs_gc_catchup'));
        add_action('ultracache_cron_warm_tick', array($this, 'handle_cron_warm_tick'));
        add_action('ultracache_cron_warm_tick_kickoff', array($this, 'handle_cron_warm_tick_kickoff'));
        add_action('wp_loaded', array(__CLASS__, 'maybe_reconcile_multilingual_topology_on_wp_loaded'), 40);
        add_action('wp', array(__CLASS__, 'maybe_reconcile_multilingual_topology_on_wp'), 40);
        add_action('wpml_update_active_languages', array(__CLASS__, 'mark_wpml_topology_reconciliation_pending'), PHP_INT_MAX, 1);
        add_action('update_option_icl_sitepress_settings', array(__CLASS__, 'invalidate_wpml_settings_cache'), PHP_INT_MAX, 2);
        add_action('update_option__wpml_inactive', array(__CLASS__, 'invalidate_wpml_activation_cache'), PHP_INT_MAX, 2);
        add_action('update_option_active_plugins', array(__CLASS__, 'invalidate_multilingual_plugins_cache'), PHP_INT_MAX, 2);
        add_action('update_site_option_active_sitewide_plugins', array(__CLASS__, 'invalidate_network_multilingual_plugins_cache'), PHP_INT_MAX, 3);
        add_action('add_site_option_active_sitewide_plugins', array(__CLASS__, 'invalidate_added_network_multilingual_plugins_cache'), PHP_INT_MAX, 2);
        add_action('delete_site_option_active_sitewide_plugins', array(__CLASS__, 'invalidate_deleted_multilingual_option_cache'), PHP_INT_MAX, 1);
        foreach (array('icl_sitepress_settings', '_wpml_inactive', 'active_plugins') as $topology_option) {
            add_action('add_option_' . $topology_option, array(__CLASS__, 'invalidate_added_multilingual_option_cache'), PHP_INT_MAX, 2);
        }
        add_action('deleted_option', array(__CLASS__, 'invalidate_deleted_multilingual_option_cache'), PHP_INT_MAX, 1);
        add_action('update_option_trp_settings', array(__CLASS__, 'mark_translatepress_topology_reconciliation_pending'), PHP_INT_MAX, 3);
        add_action('deleted_term', array(__CLASS__, 'invalidate_deleted_polylang_language_cache'), PHP_INT_MAX, 3);
        add_action('update_option_polylang', array(__CLASS__, 'invalidate_polylang_settings_cache'), PHP_INT_MAX, 2);
        add_action('add_option_polylang', array(__CLASS__, 'invalidate_added_multilingual_option_cache'), PHP_INT_MAX, 2);
        add_action('pll_save_strings_translations', array(__CLASS__, 'invalidate_polylang_languages_cache'), PHP_INT_MAX, 0);
        foreach (array('pll_add_language', 'pll_update_language', 'pll_update_default_lang') as $language_action) {
            add_action($language_action, array(__CLASS__, 'invalidate_polylang_languages_cache'), PHP_INT_MAX, 0);
        }
        add_action('shutdown', array(__CLASS__, 'maybe_reconcile_multilingual_topology_on_shutdown'), PHP_INT_MAX - 100);
        add_action('wp_loaded', array($this, 'handle_cron_warm_worker_recovery'), 50);
        add_filter('upgrader_install_package_result', array($this, 'track_upgrader_install_package_result'), 20, 2);
        add_action('_core_updated_successfully', array($this, 'handle_core_updated_successfully'), 20, 0);
        add_action('upgrader_process_complete', array($this, 'handle_upgrader_process_complete'), 20, 2);
        add_action('ultracache_retry_update_purge', array($this, 'retry_update_cache_invalidation'));
        add_action('init', array($this, 'handle_internal_update_cache_worker'), 1);
        add_action('wp_loaded', array($this, 'maybe_schedule_update_cache_invalidation_retry'), 60);
        add_action('ultracache_after_purge_all', array($this, 'handle_varnish_after_purge_all'), 10, 1);
        add_action('ultracache_after_purge_all', array($this, 'handle_litespeed_after_purge_all'), 11, 1);
        add_action('ultracache_after_purge_all', array($this, 'handle_setup_work_after_purge_all'), 30, 1);
        add_action('ultracache_after_purge_urls', array($this, 'handle_varnish_after_purge_urls'), 10, 3);
        add_action('ultracache_after_purge_urls', array($this, 'handle_litespeed_after_purge_urls'), 11, 3);
        add_action('ultracache_esi_fragment_error_contained', array(__CLASS__, 'record_varnish_esi_fragment_contained_error'), 10, 4);
        self::set_elementor_cache_invalidation_hooks($this, true);
        add_filter('RCB/Customize/Updated', array(__CLASS__, 'ultracache_handle_real_cookie_banner_customize_updated'), PHP_INT_MAX, 1);
        add_filter('RCB/Settings/Updated', array(__CLASS__, 'ultracache_handle_real_cookie_banner_settings_updated'), PHP_INT_MAX, 2);
        add_filter('RCB/Revision/Hash', array(__CLASS__, 'ultracache_handle_real_cookie_banner_revision_hash'), PHP_INT_MAX, 2);
        add_filter('RCB/Localize', array(__CLASS__, 'ultracache_prepare_real_cookie_banner_service_scripts'), PHP_INT_MAX, 1);
        add_action('DevOwl/RealProductManager/LicenseActivation/StatusChanged/real-cookie-banner-pro', array(__CLASS__, 'ultracache_handle_real_cookie_banner_license_status_changed'), PHP_INT_MAX, 3);
        add_action('DevOwl/RealProductManager/LicenseActivation/StatusChanged/real-cookie-banner', array(__CLASS__, 'ultracache_handle_real_cookie_banner_license_status_changed'), PHP_INT_MAX, 3);
        add_action('update_option_cmplz_options', array(__CLASS__, 'ultracache_handle_complianz_options_updated'), PHP_INT_MAX, 3);
        add_action('wp_enqueue_scripts', array(__CLASS__, 'ultracache_complete_complianz_tcf_dependencies'), PHP_INT_MAX - 25);
        add_filter('cmplz_known_script_tags', array(__CLASS__, 'ultracache_complete_complianz_tiktok_consumers'), PHP_INT_MAX);
        // HUSKY and widget providers can register after wp_enqueue_scripts.
        add_action('wp_print_scripts', array(__CLASS__, 'ultracache_complete_frontend_script_dependencies'), PHP_INT_MAX);
        add_action('wp_print_footer_scripts', array(__CLASS__, 'ultracache_complete_frontend_script_dependencies'), 0);
        add_action('add_option_cmplz_options', array(__CLASS__, 'ultracache_handle_complianz_options_updated'), PHP_INT_MAX, 2);
        add_action('cmplz_after_saved_fields', array(__CLASS__, 'ultracache_handle_complianz_saved_fields'), PHP_INT_MAX, 1);
        add_action('cmplz_after_css_generation', array(__CLASS__, 'ultracache_handle_complianz_css_generation'), PHP_INT_MAX, 5);
        add_action('wp_loaded', array($this, 'maybe_fix_revslider_footer_conflict'), 1);
    }

    /** Healthy requests do not load the history writer or add logging queries. */
    public static function flush_object_cache_runtime_errors()
    {
        if (!ultracache_dashboard_messages_enabled()) { return; }
        if (empty($GLOBALS['ultracache_object_cache_errors']) || !empty($GLOBALS['ultracache_object_cache_error_delivery'])) { return; }
        $GLOBALS['ultracache_object_cache_error_delivery'] = true;
        try {
            foreach ($GLOBALS['ultracache_object_cache_errors'] as $key => $event) {
                $delivery_error = '';
                try {
                    $saved = Ultra_Cache_Error_History::record('object_cache', $event['code'], $event['message'],
                        array_merge($event['context'] ?? array(), array('file' => $event['file'], 'stage' => $event['stage'])), array(),
                        'object-cache-runtime|' . $key, false, $event['first'], $event['occurrences'], $event['last']);
                    if ($saved) { unset($GLOBALS['ultracache_object_cache_errors'][$key]); continue; }
                    $delivery_error = Ultra_Cache_Error_History::get_record_error();
                } catch (\Throwable $error) { $delivery_error = $error->getMessage(); }
                // Retain pending events for the later retry and a native record
                // if History remains unavailable until this request finishes.
                try {
                    error_log('UltraCache object cache runtime (' . $event['code'] . '): ' . $event['message']
                        . ('' !== $delivery_error ? ' History delivery failed: ' . $delivery_error : ''));
                } catch (\Throwable $error) { /* Diagnostics cannot cancel cache work. */ }
            }
        } finally {
            $GLOBALS['ultracache_object_cache_error_delivery'] = false;
        }
    }

    public function bootstrap_components()
    {
        $component_classes = array(
            array('Ultra_Cache_Engine', 'get_instance'),
            array('Ultra_Cache_Media_Converter', 'get_instance'),
        );

        foreach ($component_classes as $component) {
            list($class, $method) = $component;
            if (class_exists($class) && method_exists($class, $method)) {
                call_user_func(array($class, $method));
            }
        }

        ultracache_request_profile_checkpoint('ultracache_dependencies_loaded');
        $this->bootstrap_wp_cli();
    }

    public function bootstrap_rest_api()
    {
        if (!$this->load_rest_api_dependency()) {
            return;
        }

        if (!class_exists('Ultra_Cache_Rest_API') || !method_exists('Ultra_Cache_Rest_API', 'get_instance')) {
            return;
        }

        $rest_api = Ultra_Cache_Rest_API::get_instance();
        if ($rest_api && method_exists($rest_api, 'register_routes')) {
            $rest_api->register_routes();
        }
    }

    public function bootstrap_wp_cli()
    {
        if (!$this->load_wp_cli_dependency()) {
            return;
        }

        if (class_exists('Ultra_Cache_WP_CLI') && method_exists('Ultra_Cache_WP_CLI', 'register')) {
            Ultra_Cache_WP_CLI::register();
        }
    }

    protected static function maybe_translate($text)
    {
        $text = (string) $text;

        if ('' === $text || !did_action('init')) {
            return $text;
        }

        switch ($text) {
            case 'PHP Redis extension is not loaded on this server.':
                return __('PHP Redis extension is not loaded on this server.', 'ultracache');

            case 'Every minute for UltraCache':
                return __('Every minute for UltraCache', 'ultracache');

            case 'Query cache combination limit reached; this new query variant intentionally bypassed cache.':
                return __('Query cache combination limit reached; this new query variant intentionally bypassed cache.', 'ultracache');

            case 'Run Redetect Varnish Capabilities to verify end-to-end ESI processing.':
                return __('Run Redetect Varnish Capabilities to verify end-to-end ESI processing.', 'ultracache');

            case 'The ESI capability contract changed. Run Redetect Varnish Capabilities again.':
                return __('The ESI capability contract changed. Run Redetect Varnish Capabilities again.', 'ultracache');

            case 'The stored public-path ESI behavior proof expired. Run Redetect Varnish Capabilities again.':
                return __('The stored public-path ESI behavior proof expired. Run Redetect Varnish Capabilities again.', 'ultracache');

            case 'ESI proof is stored, but no active Varnish connection is configured. Registered fragments render inline fallback HTML.':
                return __('ESI proof is stored, but no active Varnish connection is configured. Registered fragments render inline fallback HTML.', 'ultracache');

            case 'No PHP compression support detected on this server.':
                return __('No PHP compression support detected on this server.', 'ultracache');

            case 'Brotli and gzip are available. UltraCache will prefer Brotli and fall back to gzip when needed.':
                return __('Brotli and gzip are available. UltraCache will prefer Brotli and fall back to gzip when needed.', 'ultracache');

            case 'Brotli is available on this server. UltraCache will prefer Brotli compression.':
                return __('Brotli is available on this server. UltraCache will prefer Brotli compression.', 'ultracache');

            case 'Brotli is not available on this server. UltraCache will use gzip compression instead.':
                return __('Brotli is not available on this server. UltraCache will use gzip compression instead.', 'ultracache');

            case 'Server-side compression is already active. UltraCache compression was not enabled.':
                return __('Server-side compression is already active. UltraCache compression was not enabled.', 'ultracache');

            case 'Server-managed HTML compression is active.':
                return __('Server-managed HTML compression is active.', 'ultracache');

            case 'Gzip and Brotli compression are available.':
                return __('Gzip and Brotli compression are available.', 'ultracache');

            case 'Brotli compression is available.':
                return __('Brotli compression is available.', 'ultracache');

            case 'Gzip compression is available.':
                return __('Gzip compression is available.', 'ultracache');

            case 'No supported HTML compression encoder is available.':
                return __('No supported HTML compression encoder is available.', 'ultracache');

            case 'The existing HTML page cache could not be cleared before changing the delivery mode. Please retry the setting change.':
                return __('The existing HTML page cache could not be cleared before changing the delivery mode. Please retry the setting change.', 'ultracache');

            case 'wp-config.php could not be located.':
                return __('wp-config.php could not be located.', 'ultracache');

            case 'wp-config.php could not be read.':
                return __('wp-config.php could not be read.', 'ultracache');

            case 'WP_CACHE is managed by UltraCache.':
                return __('WP_CACHE is managed by UltraCache.', 'ultracache');

            case 'WP_CACHE is already defined as true outside the UltraCache managed block.':
                return __('WP_CACHE is already defined as true outside the UltraCache managed block.', 'ultracache');

            case 'WP_CACHE is defined as false outside the UltraCache managed block and must be changed manually before page cache can be enabled.':
                return __('WP_CACHE is defined as false outside the UltraCache managed block and must be changed manually before page cache can be enabled.', 'ultracache');

            case 'WP_CACHE is not currently defined in wp-config.php. UltraCache can add it to its managed block.':
                return __('WP_CACHE is not currently defined in wp-config.php. UltraCache can add it to its managed block.', 'ultracache');

            case 'WP_CACHE is defined outside the UltraCache managed block in a non-standard way and must be changed manually before page cache can be enabled.':
                return __('WP_CACHE is defined outside the UltraCache managed block in a non-standard way and must be changed manually before page cache can be enabled.', 'ultracache');

            case 'W3 Total Cache':
                return __('W3 Total Cache', 'ultracache');

            case 'WP Rocket':
                return __('WP Rocket', 'ultracache');

            case 'WP Super Cache':
                return __('WP Super Cache', 'ultracache');

            case 'LiteSpeed Cache':
                return __('LiteSpeed Cache', 'ultracache');

            case 'SiteGround Optimizer':
                return __('SiteGround Optimizer', 'ultracache');

            case 'WP Fastest Cache':
                return __('WP Fastest Cache', 'ultracache');

            case 'Breeze':
                return __('Breeze', 'ultracache');

            case 'Redis Object Cache':
                return __('Redis Object Cache', 'ultracache');

            case 'Docket Cache':
                return __('Docket Cache', 'ultracache');

            case 'Object Cache Pro':
                return __('Object Cache Pro', 'ultracache');

            case 'Memcached Object Cache':
                return __('Memcached Object Cache', 'ultracache');

            case 'Powered Cache':
                return __('Powered Cache', 'ultracache');

            case 'Cache Enabler':
                return __('Cache Enabler', 'ultracache');

            case 'Autoptimize':
                return __('Autoptimize', 'ultracache');

            case 'Reverse Proxy Cache':
                return __('Reverse Proxy Cache', 'ultracache');

            case 'Read failed':
                return __('Read failed', 'ultracache');

            case 'UltraCache':
                return __('UltraCache', 'ultracache');

            case 'Strict local SSL verification failed and UltraCache temporarily retried the same-host HTTPS loopback request without certificate verification.':
                return __('Strict local SSL verification failed and UltraCache temporarily retried the same-host HTTPS loopback request without certificate verification.', 'ultracache');

            case 'Cron warm start suppressed for this purge.':
                return __('Cron warm start suppressed for this purge.', 'ultracache');

            case 'Cron warm up is disabled.':
                return __('Cron warm up is disabled.', 'ultracache');

            case 'Cron warm up after scheduled cleanup is disabled.':
                return __('Cron warm up after scheduled cleanup is disabled.', 'ultracache');

            case 'Cron warm up is paused because pages per minute is 0.':
                return __('Cron warm up is paused because pages per minute is 0.', 'ultracache');

            case 'Cron warm up is not available.':
                return __('Cron warm up is not available.', 'ultracache');

            case 'Cron warm up queued.':
                return __('Cron warm up queued.', 'ultracache');

            case 'Cron warm up stopped.':
                return __('Cron warm up stopped.', 'ultracache');

            case 'Background automation is yielding to an active foreground warm-up.':
                return __('Background automation is yielding to an active foreground warm-up.', 'ultracache');

            case 'Background automation yielded to an active foreground warm-up.':
                return __('Background automation yielded to an active foreground warm-up.', 'ultracache');

            case 'Background automation skipped this tick because a foreground warm-up has priority.':
                return __('Background automation skipped this tick because a foreground warm-up has priority.', 'ultracache');

            case "Queued Varnish invalidation used this tick's background URL budget; page automation will continue on the next tick.":
                return __("Queued Varnish invalidation used this tick's background URL budget; page automation will continue on the next tick.", 'ultracache');

            case 'Scheduled cache cleanup was skipped because a manual warm-up has priority.':
                return __('Scheduled cache cleanup was skipped because a manual warm-up has priority.', 'ultracache');

            case 'Invalid manual warm-up job type.':
                return __('Invalid manual warm-up job type.', 'ultracache');

            case 'A newer foreground warm-up owner replaced the previous session.':
                return __('A newer foreground warm-up owner replaced the previous session.', 'ultracache');

            case 'Manual warm-up started with priority over cron warm-up.':
                return __('Manual warm-up started with priority over cron warm-up.', 'ultracache');

            case 'Manual warm-up ownership could not be verified.':
                return __('Manual warm-up ownership could not be verified.', 'ultracache');

            case 'Manual warm-up paused. Background automation may continue.':
                return __('Manual warm-up paused. Background automation may continue.', 'ultracache');

            case 'Manual warm-up ownership released.':
                return __('Manual warm-up ownership released.', 'ultracache');

            case 'Cron warm up queue is idle.':
                return __('Cron warm up queue is idle.', 'ultracache');

            case 'Cron warm up tick skipped because another run is active.':
                return __('Cron warm up tick skipped because another run is active.', 'ultracache');

            case 'Varnish integration is disabled.':
                return __('Varnish integration is disabled.', 'ultracache');

            case 'Varnish integration is unavailable.':
                return __('Varnish integration is unavailable.', 'ultracache');

            case 'No Varnish endpoints are configured.':
                return __('No Varnish endpoints are configured.', 'ultracache');

            case 'Could not determine site host for Varnish.':
                return __('Could not determine site host for Varnish.', 'ultracache');

            case 'Invalid URL for Varnish purge.':
                return __('Invalid URL for Varnish purge.', 'ultracache');

            case 'No eligible local cache URLs were available for Varnish invalidation.':
                return __('No eligible local cache URLs were available for Varnish invalidation.', 'ultracache');

            case 'Could not determine site host for Varnish test.':
                return __('Could not determine site host for Varnish test.', 'ultracache');

            case 'Redis helper not available.':
                return __('Redis helper not available.', 'ultracache');

            case 'Object cache helper not available.':
                return __('Object cache helper not available.', 'ultracache');
        }

        return $text;
    }

    protected static function maybe_translate_sprintf($text)
    {
        $args = func_get_args();
        $text = (string) array_shift($args);
        $translated = $text;

        if (did_action('init')) {
            switch ($text) {
                case 'Every %d hour(s) for UltraCache':
                    /* translators: %d: Number of hours between UltraCache cleanup runs. */
                    $translated = __('Every %d hour(s) for UltraCache', 'ultracache');
                    break;

                case '%s detected. UltraCache hit counters reflect only requests that reach PHP/advanced-cache and may under-report public hits served before WordPress.':
                    /* translators: %s: Reverse proxy or server cache provider name. */
                    $translated = __('%s detected. UltraCache hit counters reflect only requests that reach PHP/advanced-cache and may under-report public hits served before WordPress.', 'ultracache');
                    break;

                case 'UltraCache %1$s · Bundle %2$s':
                    /* translators: 1: UltraCache plugin version, 2: hotfix bundle version. */
                    $translated = __('UltraCache %1$s · Bundle %2$s', 'ultracache');
                    break;

                case 'Varnish %1$s succeeded on %2$d endpoint(s).':
                    /* translators: 1: Varnish action label, 2: number of endpoints. */
                    $translated = __('Varnish %1$s succeeded on %2$d endpoint(s).', 'ultracache');
                    break;

                case 'Varnish %s failed on one or more endpoints.':
                    /* translators: %s: Varnish action label. */
                    $translated = __('Varnish %s failed on one or more endpoints.', 'ultracache');
                    break;

                case 'Varnish %1$s invalidated %2$d unique URL(s) with %3$d request(s).':
                    /* translators: 1: Varnish action label, 2: unique URL count, 3: request count. */
                    $translated = __('Varnish %1$s invalidated %2$d unique URL(s) with %3$d request(s).', 'ultracache');
                    break;

                case 'Varnish %s failed on one or more invalidation requests.':
                    /* translators: %s: Varnish action label. */
                    $translated = __('Varnish %s failed on one or more invalidation requests.', 'ultracache');
                    break;

                case 'Batch %1$d/%2$d · %3$d URL(s) · %4$s':
                    /* translators: 1: current batch, 2: total batches, 3: URL count, 4: endpoint response detail. */
                    $translated = __('Batch %1$d/%2$d · %3$d URL(s) · %4$s', 'ultracache');
                    break;

                case 'URL %1$d/%2$d · %3$s':
                    /* translators: 1: current URL, 2: total URLs, 3: endpoint response detail. */
                    $translated = __('URL %1$d/%2$d · %3$s', 'ultracache');
                    break;
            }
        }

        if (empty($args)) {
            return $translated;
        }

        return vsprintf($translated, $args);
    }

}
