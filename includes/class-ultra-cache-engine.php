<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/core/html-cache-functions.php';
require_once __DIR__ . '/core/page-cache-snapshot-functions.php';
require_once __DIR__ . '/core/srcset-functions.php';
require_once __DIR__ . '/core/html-tag-scanner-functions.php';
require_once __DIR__ . '/engine/class-engine-response-headers-trait.php';
require_once __DIR__ . '/integrations/varnish/esi/class-varnish-esi-rendering-trait.php';
require_once __DIR__ . '/integrations/litespeed/esi/class-litespeed-esi-rendering-trait.php';
require_once __DIR__ . '/engine/class-engine-litespeed-response-trait.php';
require_once __DIR__ . '/engine/class-engine-conditional-response-trait.php';
require_once __DIR__ . '/engine/class-engine-storage-trait.php';
require_once __DIR__ . '/engine/class-engine-cookie-static-trait.php';
require_once __DIR__ . '/engine/class-engine-css-bundle-trait.php';
require_once __DIR__ . '/engine/class-engine-font-optimization-trait.php';
require_once __DIR__ . '/engine/class-engine-lcp-slider-trait.php';
require_once __DIR__ . '/engine/class-engine-js-optimization-trait.php';
require_once __DIR__ . '/engine/class-engine-media-image-trait.php';
require_once __DIR__ . '/engine/class-engine-iframe-lazy-load-trait.php';
require_once __DIR__ . '/engine/class-engine-html-output-trait.php';
require_once __DIR__ . '/engine/class-engine-cache-decision-trait.php';
require_once __DIR__ . '/engine/class-engine-warm-crawl-trait.php';
require_once __DIR__ . '/engine/class-engine-profile-document-trait.php';
require_once __DIR__ . '/engine/class-engine-profiling-metrics-trait.php';
require_once __DIR__ . '/engine/class-engine-dropin-lifecycle-trait.php';
require_once __DIR__ . '/engine/class-engine-cache-diagnostics-trait.php';
require_once __DIR__ . '/engine/class-engine-async-css-trait.php';
require_once __DIR__ . '/engine/class-engine-frontend-assets-trait.php';
require_once __DIR__ . '/integrations/woocommerce/class-woocommerce-varnish-esi-trait.php';
require_once __DIR__ . '/integrations/woocommerce/class-woocommerce-async-cart-trait.php';
require_once __DIR__ . '/integrations/woocommerce/class-woocommerce-litespeed-esi-trait.php';
require_once __DIR__ . '/integrations/elementor/class-elementor-page-css-dependency-trait.php';
require_once __DIR__ . '/integrations/elementor/class-elementor-js-compatibility-trait.php';
require_once __DIR__ . '/integrations/translatepress/class-translatepress-mutation-trait.php';
require_once __DIR__ . '/maintenance/class-update-cache-purge-trait.php';
require_once __DIR__ . '/collector/class-processing-storage-trait.php';
require_once __DIR__ . '/collector/class-engine-collector-trait.php';
require_once __DIR__ . '/collector/class-engine-warm-collector-trait.php';
require_once __DIR__ . '/collector/class-engine-php-session-trait.php';
require_once __DIR__ . '/collector/subsystems/class-delivery.php';
require_once __DIR__ . '/collector/subsystems/class-javascript.php';
require_once __DIR__ . '/collector/subsystems/class-images.php';
require_once __DIR__ . '/collector/subsystems/class-styles.php';
require_once __DIR__ . '/collector/subsystems/class-cleanup.php';

class Ultra_Cache_Engine
{
    use Ultra_Cache_Engine_Response_Headers_Trait;
    use Ultra_Cache_Engine_Varnish_ESI_Rendering_Trait;
    use Ultra_Cache_Engine_LiteSpeed_ESI_Rendering_Trait;
    use Ultra_Cache_Engine_LiteSpeed_Response_Trait;
    use Ultra_Cache_Engine_Conditional_Response_Trait;
    use Ultra_Cache_Engine_Storage_Trait;
    use Ultra_Cache_Engine_Cookie_Static_Trait;
    use Ultra_Cache_Engine_CSS_Bundle_Trait;
    use Ultra_Cache_Engine_Font_Optimization_Trait;
    use Ultra_Cache_Engine_LCP_Slider_Trait;
    use Ultra_Cache_Engine_JS_Optimization_Trait;
    use Ultra_Cache_Engine_Media_Image_Trait;
    use Ultra_Cache_Engine_Iframe_Lazy_Load_Trait;
    use Ultra_Cache_Engine_HTML_Output_Trait;
    use Ultra_Cache_Engine_Cache_Decision_Trait;
    use Ultra_Cache_Engine_Warm_Crawl_Trait;
    use Ultra_Cache_Engine_Profiling_Metrics_Trait;
    use Ultra_Cache_Engine_Dropin_Lifecycle_Trait;
    use Ultra_Cache_Engine_Cache_Diagnostics_Trait;
    use Ultra_Cache_Engine_Async_CSS_Trait;
    use Ultra_Cache_Engine_Frontend_Assets_Trait;
    use Ultra_Cache_Engine_WooCommerce_Varnish_ESI_Trait;
    use Ultra_Cache_Engine_WooCommerce_Async_Cart_Trait;
    use Ultra_Cache_Engine_WooCommerce_LiteSpeed_ESI_Trait;
    use Ultra_Cache_Engine_Elementor_Page_CSS_Dependency_Trait;
    use Ultra_Cache_Engine_Elementor_JS_Compatibility_Trait;
    use Ultra_Cache_Engine_TranslatePress_Mutation_Trait;
    use Ultra_Cache_Engine_Update_Cache_Purge_Trait;
    use Ultra_Cache_Processing_Storage_Trait;
    use Ultra_Cache_Engine_Collector_Trait;
    use Ultra_Cache_Engine_Warm_Collector_Trait;
    use Ultra_Cache_Engine_PHP_Session_Trait;
    use Ultra_Cache_Collector_Delivery_Trait;
    use Ultra_Cache_Collector_JavaScript_Trait;
    use Ultra_Cache_Collector_Images_Trait;
    use Ultra_Cache_Collector_Styles_Trait;
    use Ultra_Cache_Collector_Cleanup_Trait;

    /** @var Ultra_Cache_Engine|null */
    private static $instance = null;

    /** @var bool */
    private $buffering = false;

    /** @var bool */
    private $template_enhancement_buffer_required = false;

    /** @var bool */
    private $template_enhancement_buffer_started = false;

    /** @var array<string,mixed> */
    private $template_enhancement_buffer_decision = array();

    /** @var bool */
    private $template_enhancement_callbacks_registered = false;

    /** @var bool */
    private $template_enhancement_esi_callback_registered = false;

    /** @var bool */
    private $template_enhancement_litespeed_esi_callback_registered = false;

    /** @var bool */
    private $litespeed_esi_parent_response_enabled = false;

    /** @var bool */
    private $litespeed_woocommerce_esi_provisional_request = false;

    /** @var bool */
    private $template_enhancement_google_fonts_callback_registered = false;

    /** @var bool */
    private $template_enhancement_esi_late_registration_compatibility = false;

    /** @var bool */
    private $template_enhancement_litespeed_esi_late_registration_compatibility = false;

    /** @var bool */
    private $diagnostic_fallback_output_buffer_active = false;

    /** @var int */
    private $diagnostic_fallback_output_buffer_level = 0;

    /** @var bool */
    private $diagnostic_fallback_output_buffer_used = false;

    /** @var bool */
    private $final_page_output_buffer_active = false;

    /** @var int */
    private $final_page_output_buffer_level = 0;

    /** @var bool */
    private $final_page_output_buffer_used = false;

    /** An already published response must never enter the HTML transform again. */
    private $final_page_output_buffer_passthrough = false;

    /** @var bool */
    private $cache_output_callback_ran = false;

    /** @var string */
    private $last_bypass_reason = '';

    /** @var array<string, mixed> */
    private $last_cache_eligibility = array(
        'state' => 'BYPASS',
        'cacheable' => false,
        'reason' => 'not-evaluated',
        'reasonLabel' => 'Not evaluated',
        'context' => 'request',
    );

    /** @var array<string, resource> */
    private $runtime_locks = array();

    /** Actual HTML mutation owners; reentrant callers share the same file handles. */
    private $page_cache_mutation_locks = array();

    /** Exclusive publication barrier held by a cache purge. */
    private $runtime_publication_barriers = array();
    /** Request-local references; closed owners are pruned before admission. */
    private $runtime_publication_readers = array();
    private $page_cache_source = null;

    /** @var bool */
    private $google_fonts_async_pending = false;

    /** @var bool */
    private $google_fonts_sync_build_mode = false;

    /** @var array<string, string> */
    private $google_fonts_last_build_failure = array();

    /** @var array<string, string>|null */
    private $runtime_font_css_url_map = null;

    /** @var array<string, string> */
    private $runtime_font_css_url_map_current_request = array();

    /** @var array<string, array<string, mixed>> */
    private $delayed_font_css_assets_current_request = array();

    /** @var array<string, array<string, mixed>> */
    private $cls_dimension_resolution_cache_current_request = array();


    /** @var string */
    private $page_cache_generation_lock_name = '';

    /** @var bool A purge invalidated the page being rendered by this request. */
    private $page_cache_render_aborted_by_purge = false;

    /** @var bool */
    private $frontend_rendering_hooks_registered = false;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        $this->profile_request_checkpoint('engine_construct');
        $this->register_hooks();
    }

    /**
     * Determine whether the current request is the WordPress login screen.
     *
     * wp-login.php is not an admin request, so is_admin() alone cannot keep
     * frontend script, style, and output transforms away from its dependency
     * graph. Prefer WordPress' request predicate and retain bounded fallbacks
     * for bootstrap contexts where that predicate is unavailable.
     *
     * @return bool
     */
    private function is_wordpress_login_request()
    {
        if (function_exists('is_login') && is_login()) {
            return true;
        }

        $pagenow = isset($GLOBALS['pagenow']) && is_scalar($GLOBALS['pagenow'])
            ? strtolower((string) $GLOBALS['pagenow'])
            : '';
        if ('wp-login.php' === $pagenow) {
            return true;
        }

        foreach (array('SCRIPT_NAME', 'PHP_SELF') as $server_key) {
            $script_path = function_exists('ultracache_server_value')
                ? ultracache_server_value($server_key)
                : '';
            if ('' === $script_path) {
                continue;
            }

            $parsed_path = function_exists('wp_parse_url')
                ? wp_parse_url($script_path, PHP_URL_PATH)
                : $script_path;
            if ('wp-login.php' === strtolower(basename((string) $parsed_path))) {
                return true;
            }
        }

        return false;
    }

    private function register_hooks()
    {
        add_filter('script_module_data_@wordpress/interactivity', array($this, 'filter_internal_source_interactivity_data'), 20);
        add_action('rest_api_init', array($this, 'register_collector_worker_routes'));
        add_action('shutdown', array($this, 'dispatch_captured_collector_pages'), PHP_INT_MAX);
        $is_admin_request = function_exists('is_admin') && is_admin();
        $is_ajax_request = function_exists('wp_doing_ajax') && wp_doing_ajax();
        $is_cron_request = function_exists('wp_doing_cron') && wp_doing_cron();
        $is_rest_request = defined('REST_REQUEST') && REST_REQUEST;
        $is_login_request = $this->is_wordpress_login_request();
        $is_cli_request = defined('WP_CLI') && WP_CLI;
        $is_frontend_request = !$is_admin_request && !$is_ajax_request && !$is_cron_request && !$is_rest_request && !$is_login_request && !$is_cli_request;

        // Cache invalidation hooks are required in both frontend and admin
        // contexts. They do not mutate rendered admin assets or output.
        add_action('wp_after_insert_post', array($this, 'handle_post_update'), 20, 4);
        foreach (array('added_post_meta', 'updated_post_meta', 'deleted_post_meta') as $meta_hook) {
            add_action($meta_hook, array($this, 'handle_editor_post_meta_update'), 20, 4);
        }
        add_action('wpml_after_save_post', array($this, 'handle_wpml_after_save_post'), 20, 4);
        add_action('pll_save_post', array($this, 'handle_polylang_after_save_post'), 20, 1);
        add_action('pll_save_term', array($this, 'handle_polylang_after_save_term'), 20, 2);
        add_action('trp_save_editor_translations_regular_strings', array($this, 'handle_translatepress_regular_translation_save'), 20, 2);
        add_action('trp_save_editor_translations_gettext_strings', array($this, 'handle_translatepress_gettext_translation_save'), 20, 2);
        foreach (array('trp_update_post_slug', 'trp_update_term_slug', 'trp_update_taxonomy_slug', 'trp_update_post-type-base_slug', 'trp_update_other-slug_slug') as $translatepress_slug_hook) {
            add_action($translatepress_slug_hook, array($this, 'handle_translatepress_slug_update'), 20, 4);
        }
        add_action('before_delete_post', array($this, 'ultracache_delete_lcp_observations_for_post'), 10);
        add_action('before_delete_post', array($this, 'handle_post_deletion'), 20);
        add_action('wp_trash_post', array($this, 'ultracache_delete_lcp_observations_for_post'), 10);
        add_action('trashed_post', array($this, 'handle_post_deletion'), 20);
        add_action('untrashed_post', array($this, 'handle_post_update'), 20);
        add_action('woocommerce_product_object_updated_props', array($this, 'handle_woocommerce_object_update'), 20, 2);
        add_action('woocommerce_product_before_set_stock', array($this, 'capture_woocommerce_stock_before_update'), 20);
        add_action('woocommerce_variation_before_set_stock', array($this, 'capture_woocommerce_stock_before_update'), 20);
        add_action('woocommerce_product_set_stock', array($this, 'handle_woocommerce_object_update'), 20);
        add_action('woocommerce_variation_set_stock', array($this, 'handle_woocommerce_object_update'), 20);
        add_action('woocommerce_product_set_stock_status', array($this, 'handle_woocommerce_object_update'), 20);
        add_action('edit_terms', array($this, 'capture_term_before_update'), 20, 2);
        add_action('edited_term', array($this, 'handle_term_update'), 20, 3);
        add_action('created_term', array($this, 'handle_term_update'), 20, 3);
        add_action('pre_delete_term', array($this, 'handle_term_deletion'), 20, 2);
        add_action('set_object_terms', array($this, 'handle_object_terms_set'), 20, 6);
        add_action('wp_update_nav_menu', array($this, 'handle_navigation_update'), 20, 2);
        add_action('customize_save_after', array($this, 'handle_global_frontend_change'), 20);
        add_action('update_option_sidebars_widgets', array($this, 'handle_sidebars_widgets_update'), 20, 2);
        add_action('switch_theme', array($this, 'handle_global_frontend_change'), 20);
        add_action('update_option_show_on_front', array($this, 'handle_front_page_option_change'), 20, 2);
        add_action('update_option_page_on_front', array($this, 'handle_front_page_option_change'), 20, 2);
        add_action('update_option_page_for_posts', array($this, 'handle_front_page_option_change'), 20, 2);
        add_action('update_option_posts_per_page', array($this, 'handle_front_page_option_change'), 20, 2);
        add_action('update_option_permalink_structure', array($this, 'handle_global_frontend_change'), 20, 2);
        add_action('wp_ajax_ultracache_lcp_observation', array($this, 'handle_lcp_observation_ajax'));
        add_action('wp_ajax_nopriv_ultracache_lcp_observation', array($this, 'handle_lcp_observation_ajax'));
        add_action('pmxi_before_xml_import', array($this, 'handle_wp_all_import_start'), 10, 1);
        add_action('pmxi_saved_post', array($this, 'handle_wp_all_import_record_saved'), 20, 3);
        add_action('pmxi_after_xml_import', array($this, 'handle_wp_all_import_complete'), 10, 2);
        add_action('ultracache_flush_affected_url_batch', array($this, 'process_persisted_affected_url_batch'));
        add_action('shutdown', array($this, 'flush_translatepress_mutation_warm_hints'), PHP_INT_MAX - 30);
        add_action('shutdown', array($this, 'flush_request_affected_url_batch'), PHP_INT_MAX - 20);
        $this->register_woocommerce_varnish_esi_hooks();
        $this->register_woocommerce_litespeed_esi_hooks();
        if (!$is_frontend_request) {
            return;
        }

        // Reserve final capture before init-time consent/translation buffers.
        // Waiting until wp captures pre-consent HTML on both cold and Warm renders.
        add_action('init', array($this, 'capture_frontend_page_cache_source'), -1001);
        add_action('init', array($this, 'maybe_start_final_page_output_buffer'), -1000);
        add_action('init', array($this, 'profile_init_checkpoint'), 0);
        add_action('wp_loaded', array($this, 'profile_wp_loaded_checkpoint'), 0);
        // Drain our document before WordPress' priority-1 buffer flush. Native
        // provider generation (e.g. Elementor CSS) may itself need buffering.
        add_action('shutdown', array($this, 'flush_final_page_output_buffer_on_shutdown'), 0);
        // REST_REQUEST is only established during parse_request. Core REST
        // dispatch exits before wp, so defer rendering hooks until that boundary.
        add_action('wp', array($this, 'register_frontend_rendering_hooks'), -1000);
    }

    public function capture_frontend_page_cache_source()
    {
        if (!$this->is_warm_raw_source_loopback_request()) {
            $this->page_cache_source = $this->capture_page_cache_source($this->get_current_request_url());
        }
    }

    public function register_frontend_rendering_hooks()
    {
        if ($this->frontend_rendering_hooks_registered || is_admin() || wp_doing_ajax() || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST) || (defined('WP_CLI') && WP_CLI)
            || $this->is_wordpress_login_request() || $this->is_non_html_frontend_request()) {
            return;
        }
        $this->frontend_rendering_hooks_registered = true;
        if ($this->is_internal_revalidate_request()) {
            // The authenticated dispatcher closes its socket after sending.
            // That transport lifetime must not abort the actual refresh/store.
            ignore_user_abort(true);
        }
        // Browser discovery is independent of heavy first-visit optimization.
        add_filter('nonce_user_logged_out', array($this, 'record_session_bound_nonce_identity'), PHP_INT_MAX, 2);
        add_filter('wp_template_enhancement_output_buffer', array($this, 'finalize_esi_nonce_output'), PHP_INT_MAX);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_lcp_observer_runtime_helper'), -996);
        // Fragment delivery is functional page output, including the original
        // collected response that intentionally keeps native site assets.
        add_action('wp_enqueue_scripts', array($this, 'enqueue_fragment_delivery_runtime'), -993);
        add_action('wp_enqueue_scripts', array($this, 'ultracache_finalize_frontend_runtime_bundles'), PHP_INT_MAX - 100);
        if ($this->maybe_start_collected_cold_response()) {
            $this->maybe_start_final_page_output_buffer();
            return;
        }
        $this->maybe_start_final_page_output_buffer();
        add_action('wp_enqueue_scripts', array($this, 'reserve_woocommerce_varnish_esi_browser_opt_in_runtime_module'), -992);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_woocommerce_variable_product_interaction_guard'), 99);
        add_filter('wp_preload_resources', array($this, 'filter_woocommerce_variable_product_preloads'), 20);
        add_action('template_redirect', array($this, 'profile_template_redirect_checkpoint'), -1000);
        add_filter('redirect_canonical', array($this, 'filter_authenticated_internal_canonical_redirect'), 10, 2);
        add_action('template_redirect', array($this, 'maybe_start_buffering'), 0);
        add_action('wp_before_include_template', array($this, 'register_template_enhancement_output_callbacks'), 900);
        add_filter('wp_should_output_buffer_template_for_enhancement', array($this, 'should_force_template_enhancement_output_buffer'), PHP_INT_MAX);
        add_action('wp_template_enhancement_output_buffer_started', array($this, 'template_enhancement_output_buffer_started_checkpoint'), 0);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_delayed_script_loader'), -998);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_elementor_compatibility_runtime_helper'), -997);
        add_action('elementor/frontend/after_enqueue_scripts', array($this, 'complete_elementor_theme_script_dependencies'), PHP_INT_MAX);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_runtime_font_helpers'), -997);
        add_action('wp_enqueue_scripts', array($this, 'profile_wp_enqueue_scripts_start_checkpoint'), -1000);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_runtime_js_scan_collector'), -999);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_woocommerce_cart_fragments_delay_helper'), -995);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_mailerlite_lazy_nonce_helper'), 0);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_async_css_runtime_helper'), -994);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_media_picture_runtime'), -994);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_lazy_third_party_iframe_runtime_helper'), -993);
        add_action('wp_enqueue_scripts', array($this, 'prepare_runtime_font_css_map_data'), PHP_INT_MAX - 101);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_page_css_bundle_stylesheet'), 9999);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_delayed_icon_font_stylesheets'), 10000);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_local_font_display_patch_stylesheet'), 10001);
        add_filter('wp_speculation_rules_configuration', array($this, 'filter_speculation_rules_configuration'), 20);
        add_filter('wp_speculation_rules_href_exclude_paths', array($this, 'filter_speculation_rules_href_exclude_paths'), 20, 2);
        add_action('wp_enqueue_scripts', array($this, 'profile_wp_enqueue_scripts_end_checkpoint'), PHP_INT_MAX);
        add_action('shutdown', array($this, 'flush_diagnostic_fallback_output_buffer_on_shutdown'), PHP_INT_MAX - 4);
        add_action('shutdown', array($this, 'finalize_missing_output_buffer_store_profile'), PHP_INT_MAX - 3);
        add_action('shutdown', array($this, 'run_deferred_store_post_response_actions'), PHP_INT_MAX - 2);
        add_action('shutdown', array($this, 'release_page_generation_lock_on_shutdown'), PHP_INT_MAX - 1);
        add_action('shutdown', array($this, 'update_store_profile_after_shutdown'), PHP_INT_MAX);
        add_filter('script_loader_tag', array($this, 'defer_scripts'), 10, 3);
        add_filter('script_loader_tag', array($this, 'ultracache_finalize_runtime_bundle_activation_script_tag'), PHP_INT_MAX - 1, 3);
        add_filter('script_loader_tag', array($this, 'annotate_runtime_js_inventory_script_tag'), PHP_INT_MAX, 3);
        add_filter('style_loader_tag', array($this, 'add_local_font_display_patch_style_attributes'), 20, 4);
        add_filter('style_loader_tag', array($this, 'add_page_css_bundle_style_attributes'), 20, 4);
        add_filter('style_loader_tag', array($this, 'add_delayed_icon_font_style_attributes'), 20, 4);
        add_filter('wp_resource_hints', array($this, 'filter_google_fonts_resource_hints'), 20, 2);
        add_filter('woocommerce_get_script_data', array($this, 'filter_woocommerce_cart_fragments_script_data'), 20, 2);
    }

    private function get_final_page_buffer_request_method()
    {
        if (empty($_SERVER['REQUEST_METHOD']) || !is_scalar($_SERVER['REQUEST_METHOD'])) {
            return '';
        }

        return strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'])));
    }

    private function get_final_page_buffer_request_uri_parts()
    {
        if (empty($_SERVER['REQUEST_URI']) || !is_scalar($_SERVER['REQUEST_URI'])) {
            return array('', array());
        }

        $request_uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']));
        $path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
        $query_string = (string) wp_parse_url($request_uri, PHP_URL_QUERY);
        $query_args = array();

        if ('' !== $query_string) {
            wp_parse_str($query_string, $query_args);
        }

        return array(strtolower(trim($path, '/')), is_array($query_args) ? $query_args : array());
    }

    private function should_skip_final_page_buffer_for_non_html_request()
    {
        $method = $this->get_final_page_buffer_request_method();
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            return true;
        }

        return $this->is_non_html_frontend_request();
    }

    /** Document transformations share one content policy; HTML POSTs retain their transformations. */
    private function is_non_html_frontend_request()
    {
        if (function_exists('wp_is_json_request') && wp_is_json_request()) {
            return true;
        }

        if (function_exists('wp_is_serving_rest_request') && wp_is_serving_rest_request()) {
            return true;
        }

        list($path, $query_args) = $this->get_final_page_buffer_request_uri_parts();

        if ('' !== $path) {
            if ('robots.txt' === $path || 'favicon.ico' === $path) {
                return true;
            }

            if (0 === strpos($path, 'wp-json') || false !== strpos($path, '/wp-json/')) {
                return true;
            }

            if (0 === strpos($path, 'wp-sitemap') || false !== strpos($path, '/wp-sitemap') || 1 === preg_match('#(?:^|/)(?:wp-sitemap[^/]*\.xml|sitemap[^/]*\.xml|feed|rss|rss2|rdf|atom)(?:/|$)#', $path)) {
                return true;
            }
        }

        if (isset($query_args['rest_route']) || isset($query_args['feed']) || isset($query_args['wc-ajax'])) {
            return true;
        }

        $accept_header = '';
        if (!empty($_SERVER['HTTP_ACCEPT']) && is_scalar($_SERVER['HTTP_ACCEPT'])) {
            $accept_header = strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])));
        }

        if (!ultracache_page_cache_accepts_html($accept_header)) {
            return true;
        }

        return false;
    }

    private function should_start_final_page_output_buffer()
    {
        if ($this->final_page_output_buffer_active || $this->final_page_output_buffer_level > 0) {
            return false;
        }

        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('WP_CLI') && WP_CLI)) {
            return false;
        }

        if ($this->should_skip_final_page_buffer_for_non_html_request()) {
            return false;
        }

        $settings = $this->get_settings();
        if (empty($settings['enabled']) && empty($settings['build_cache_on_visit']) && !$this->is_warm_raw_source_loopback_request()
            && !$this->is_runtime_js_scan_request() && !$this->should_run_live_frontend_transformations()) {
            return false;
        }

        return true;
    }

    public function maybe_start_final_page_output_buffer()
    {
        if (!$this->should_start_final_page_output_buffer()) {
            return;
        }

        $this->final_page_output_buffer_active = true;
        $this->final_page_output_buffer_used = false;
        ob_start(array($this, 'final_page_output_buffer_callback'));
        $this->final_page_output_buffer_level = (int) ob_get_level();
        // The final document uses the same semantic media rewriter. Do not
        // parse nested content/block HTML repeatedly before that single pass.
        // Requests without this buffer (including AJAX fragments) retain them.
        if (class_exists('Ultra_Cache_Media_Converter', false)) {
            $media = Ultra_Cache_Media_Converter::get_instance();
            foreach (array('the_content', 'post_thumbnail_html', 'widget_text_content', 'render_block') as $hook) {
                remove_filter($hook, array($media, 'rewrite_filtered_content_image_urls'), 999);
            }
        }
        $this->profile_request_checkpoint('final_page_output_buffer_started', array(
            'level' => (string) $this->final_page_output_buffer_level,
        ));
    }

    public function final_page_output_buffer_callback($html)
    {
        $this->final_page_output_buffer_active = false;
        $this->final_page_output_buffer_level = 0;
        $this->final_page_output_buffer_used = true;
        if (!empty($GLOBALS['ultracache_php_session_source'])) { return $html; }

        if (!$this->page_cache_publication_retired && !empty($this->get_settings()['unused_php_session_cache_enabled'])) {
            try { $this->maybe_collect_unused_php_session((string)$html); }
            catch (Throwable $failure) {
                $this->collector_record_failure('session_profile_queue_failed','The session investigation could not capture its source.',
                    array('stage'=>'session-profile','exceptionClass'=>get_class($failure)));
            }
        }

        if ($this->final_page_output_buffer_passthrough || $this->cache_output_callback_ran) {
            return $html;
        }
        if (!$this->buffering) {
            $this->start_store_profile($html);
            $html = $this->is_runtime_js_scan_request()
                ? $this->runtime_js_scan_transform_output_callback($html)
                : $this->apply_live_frontend_optimizations_output($html);
            // Functional part delivery also belongs to an uncached response.
            // A late cache bypass must not leave our issued markers unresolved.
            $html = $this->apply_varnish_esi_template_output_buffer($html);
            $html = $this->finalize_esi_nonce_output($html);
            // Diagnostics also observe build-on-visit OFF and uncached pages.
            // Their final HTML is not a stored publication to read back.
            $this->finalize_store_profile('BYPASS', 'uncached-frontend-delivery', '', $html);
            return $html;
        }

        $this->profile_request_checkpoint('final_page_output_buffer_store_start', array(
            'html_bytes' => is_string($html) ? strlen($html) : 0,
        ));

        return $this->cache_output_callback($html);
    }

    public function flush_final_page_output_buffer_on_shutdown()
    {
        if (!$this->final_page_output_buffer_active || $this->final_page_output_buffer_level <= 0) {
            return;
        }

        $current_level = (int) ob_get_level();
        if ($current_level < $this->final_page_output_buffer_level) {
            $this->final_page_output_buffer_active = false;
            $this->profile_request_checkpoint('final_page_output_buffer_missing_on_shutdown', array(
                'current_level' => (string) $current_level,
                'expected_level' => (string) $this->final_page_output_buffer_level,
            ));
            return;
        }

        $this->profile_request_checkpoint('final_page_output_buffer_flush_start', array(
            'current_level' => (string) $current_level,
            'target_level' => (string) $this->final_page_output_buffer_level,
        ));

        while ((int) ob_get_level() >= $this->final_page_output_buffer_level) {
            $level_before = (int) ob_get_level();
            $status = ob_get_status(false);
            $removable = true;
            if (is_array($status) && isset($status['flags']) && defined('PHP_OUTPUT_HANDLER_REMOVABLE')) {
                $removable = (bool) ((int) $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE);
            }

            if (!$removable) {
                $this->profile_request_checkpoint('final_page_output_buffer_flush_step', array(
                    'level_before' => (string) $level_before,
                    'flushed' => 'no',
                    'reason' => 'buffer-not-removable',
                ));
                break;
            }

            if ($level_before === $this->final_page_output_buffer_level) {
                // Run the transformation as ordinary PHP, after closing our
                // buffer. An output display callback cannot start a provider's
                // own buffer, even when that provider is producing required CSS.
                $passthrough = $this->final_page_output_buffer_passthrough;
                $this->final_page_output_buffer_passthrough = true;
                try { $html = ob_get_clean(); }
                finally { $this->final_page_output_buffer_passthrough = $passthrough; }
                $flushed = is_string($html);
                if ($flushed) { echo $this->final_page_output_buffer_callback($html); }
            } else {
                $flushed = ob_end_flush();
            }
            $this->profile_request_checkpoint('final_page_output_buffer_flush_step', array(
                'level_before' => (string) $level_before,
                'flushed' => $flushed ? 'yes' : 'no',
                'buffering' => $this->buffering ? 'yes' : 'no',
            ));

            if (!$flushed || !$this->final_page_output_buffer_active) {
                break;
            }
        }
    }

    public function maybe_start_buffering()
    {
        if ($this->is_cookie_scan_source_request() || $this->is_native_media_discovery_source()) {
            // A diagnostic/media source is neither an admission nor a publication.
            // Preserve WordPress's actual authenticated/anonymous identity and
            // original body, even when normal public caching would bypass it.
            $this->final_page_output_buffer_passthrough = true;
            $this->send_authenticated_origin_headers();
            if (!headers_sent()) {
                header('X-UltraCache-Warm-Body-Contract: raw-v1');
                header('Cache-Control: private, no-store');
                header('Surrogate-Control: no-store');
            }
            return;
        }
        if (Ultra_Cache_Varnish_Public_Selection::awaits_route() || Ultra_Cache_Public_Variants::awaits_route()) { return; }
        // The authenticated source owns a private outer buffer; never read or
        // publish a public object, or obscure the application's own headers.
        if (!empty($GLOBALS['ultracache_php_session_source'])) { return; }
        if (isset($GLOBALS['ultracache_php_session_hit_refusal']) && !headers_sent()) {
            header('X-UltraCache-PHP-Session: '.$GLOBALS['ultracache_php_session_hit_refusal']);
        }
        $this->profile_request_checkpoint('maybe_start_buffering_start');
        $this->profile_request_checkpoint('maybe_start_buffering_before_reentry_check');
        if ($this->buffering) {
            $this->profile_request_checkpoint('maybe_start_buffering_reentry_return');
            return;
        }
        $this->profile_request_checkpoint('maybe_start_buffering_after_reentry_check');

        $this->profile_request_checkpoint('maybe_start_buffering_before_should_bypass');
        if ($this->maybe_serve_varnish_woocommerce_esi_cached_parent()) { exit; }
        $eligibility = $this->get_cache_eligibility_decision();
        $should_bypass = empty($eligibility['cacheable']);
        $eligibility_reason = (string) ($eligibility['reason'] ?? '');
        $eligibility_state = (string) ($eligibility['state'] ?? 'BYPASS');
        $this->profile_request_checkpoint('maybe_start_buffering_after_should_bypass', array(
            'result' => $should_bypass ? 'true' : 'false',
            'state' => $eligibility_state,
            'reason' => $eligibility_reason,
        ));
        if ($should_bypass) {
            $this->profile_request_checkpoint('bypass_selected', array(
                'state' => $eligibility_state,
                'reason' => $eligibility_reason,
            ));

            $this->send_shared_html_cache_headers(false);
            $this->send_debug_headers('BYPASS', $eligibility_reason);
            return;
        }

        $this->profile_request_checkpoint('early_hit_check_start');
        if ($this->maybe_serve_cached_file_during_wp_boot('early-hit')) {
            $this->profile_request_checkpoint('early_hit_served');
            if (Ultra_Cache_Varnish_Public_Selection::needs_cookie_lifecycle()) { return; }
            exit;
        }
        $this->profile_request_checkpoint('early_hit_check_end');

        $settings = $this->get_settings();
        if (!$this->is_warm_raw_source_loopback_request()
            && (empty($settings['build_cache_on_visit'])
                || (empty($settings['enabled']) && $this->has_fresh_prepared_html_for_current_request()))) {
            $this->send_shared_html_cache_headers(false);
            $this->send_debug_headers('BYPASS', empty($settings['build_cache_on_visit']) ? 'visit-build-disabled' : 'delivery-disabled');
            return;
        }

        $this->profile_request_checkpoint('page_generation_lock_before');
        $this->maybe_acquire_page_generation_lock();
        $this->profile_request_checkpoint('page_generation_lock_checked', array(
            'has_lock' => '' !== (string) $this->page_cache_generation_lock_name ? 'true' : 'false',
        ));
        $this->profile_request_checkpoint('send_debug_headers_start');
        $this->send_debug_headers('MISS');
        $this->profile_request_checkpoint('send_debug_headers_end');
        $this->buffering = true;
        $this->template_enhancement_buffer_required = !$this->final_page_output_buffer_active;
        $this->profile_request_checkpoint('buffer_start');
        if ($this->final_page_output_buffer_active) {
            $this->profile_request_checkpoint('final_page_output_buffer_store_deferred');
            return;
        }
        add_filter('wp_template_enhancement_output_buffer', array($this, 'cache_output_callback'), 100);
        $this->maybe_start_diagnostic_fallback_output_buffer();
    }

    private function should_start_diagnostic_fallback_output_buffer()
    {
        if (!$this->is_store_profiler_enabled()) {
            return false;
        }

        if ($this->diagnostic_fallback_output_buffer_active || $this->diagnostic_fallback_output_buffer_level > 0) {
            return false;
        }

        if (!$this->buffering || !$this->template_enhancement_buffer_required) {
            return false;
        }

        if (is_admin() || wp_doing_ajax()) {
            return false;
        }

        return true;
    }

    private function maybe_start_diagnostic_fallback_output_buffer()
    {
        if (!$this->should_start_diagnostic_fallback_output_buffer()) {
            return;
        }

        $this->diagnostic_fallback_output_buffer_active = true;
        $this->diagnostic_fallback_output_buffer_used = false;
        ob_start(array($this, 'diagnostic_fallback_output_buffer_callback'));
        $this->diagnostic_fallback_output_buffer_level = (int) ob_get_level();
        $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_started', array(
            'level' => (string) $this->diagnostic_fallback_output_buffer_level,
        ));
    }

    public function diagnostic_fallback_output_buffer_callback($html)
    {
        $this->diagnostic_fallback_output_buffer_active = false;
        $this->diagnostic_fallback_output_buffer_used = true;
        $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_callback', array(
            'html_bytes' => is_string($html) ? strlen($html) : 0,
            'buffering' => $this->buffering ? 'yes' : 'no',
            'template_buffer_required' => $this->template_enhancement_buffer_required ? 'yes' : 'no',
            'cache_output_callback_ran' => $this->cache_output_callback_ran ? 'yes' : 'no',
        ));

        if ($this->cache_output_callback_ran || !$this->buffering || !$this->template_enhancement_buffer_required) {
            return $html;
        }

        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_store_start');
        return $this->cache_output_callback($html);
    }

    public function flush_diagnostic_fallback_output_buffer_on_shutdown()
    {
        if (!$this->diagnostic_fallback_output_buffer_active || $this->diagnostic_fallback_output_buffer_level <= 0) {
            return;
        }

        if (!$this->is_store_profiler_enabled() || !$this->buffering || !$this->template_enhancement_buffer_required) {
            return;
        }

        $current_level = (int) ob_get_level();
        if ($current_level < $this->diagnostic_fallback_output_buffer_level) {
            $this->diagnostic_fallback_output_buffer_active = false;
            $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_missing_on_shutdown', array(
                'current_level' => (string) $current_level,
                'expected_level' => (string) $this->diagnostic_fallback_output_buffer_level,
            ));
            return;
        }

        $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_flush_start', array(
            'current_level' => (string) $current_level,
            'target_level' => (string) $this->diagnostic_fallback_output_buffer_level,
        ));

        while ((int) ob_get_level() >= $this->diagnostic_fallback_output_buffer_level) {
            $level_before = (int) ob_get_level();
            $status = ob_get_status(false);
            $removable = true;
            if (is_array($status) && isset($status['flags']) && defined('PHP_OUTPUT_HANDLER_REMOVABLE')) {
                $removable = (bool) ((int) $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE);
            }

            if (!$removable) {
                $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_flush_step', array(
                    'level_before' => (string) $level_before,
                    'flushed' => 'no',
                    'reason' => 'buffer-not-removable',
                ));
                break;
            }

            $flushed = ob_end_flush();
            $this->profile_request_checkpoint('diagnostic_fallback_output_buffer_flush_step', array(
                'level_before' => (string) $level_before,
                'flushed' => $flushed ? 'yes' : 'no',
                'buffering' => $this->buffering ? 'yes' : 'no',
            ));

            if (!$flushed || !$this->diagnostic_fallback_output_buffer_active || !$this->buffering) {
                break;
            }
        }
    }

    /** Register full-template transformation callbacks when this request requires them. */
    public function register_template_enhancement_output_callbacks()
    {
        if ($this->template_enhancement_callbacks_registered) {
            return;
        }
        $this->template_enhancement_callbacks_registered = true;

        if (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations()) {
            return;
        }

        $runtime_js_scan_required = method_exists($this, 'is_runtime_js_scan_request') && $this->is_runtime_js_scan_request();
        $cache_callback_registered = false !== has_filter('wp_template_enhancement_output_buffer', array($this, 'cache_output_callback'));
        // Source renders must reach the CSS collector before font links are rewritten.
        // The complete frontend pipeline already applies fonts after ordered bundling;
        // its cache callback may also be deferred until TranslatePress finishes.
        $full_pipeline_required = $cache_callback_registered || $this->buffering || $runtime_js_scan_required;
        $live_pipeline_required = !$this->final_page_output_buffer_active && !$full_pipeline_required && $this->should_run_live_frontend_transformations();
        if ($live_pipeline_required) {
            add_filter('wp_template_enhancement_output_buffer', array($this, 'apply_live_frontend_optimizations_output'), 100);
        }

        /*
         * Browser Runtime Scan must execute the same final frontend rewrite
         * pipeline as a real anonymous optimized visitor. The scan request is
         * intentionally cache-bypassed, so maybe_start_buffering() does not
         * register cache_output_callback(). Register a transform-only callback
         * on WordPress' template-enhancement buffer instead: it applies the
         * normal frontend transformations but never reads or writes page cache.
         */
        if ($runtime_js_scan_required && !$this->final_page_output_buffer_active) {
            if (!$cache_callback_registered) {
                add_filter('wp_template_enhancement_output_buffer', array($this, 'runtime_js_scan_transform_output_callback'), 100);
            }
        }

        $esi_enabled = function_exists('ultracache_varnish_esi_is_enabled') && ultracache_varnish_esi_is_enabled();
        $esi_diagnostics = array();
        $esi_has_fragments = false;
        if ($esi_enabled && class_exists('Ultra_Cache_Varnish_ESI_Registry')) {
            $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
            if (method_exists($registry, 'get_template_buffer_diagnostics')) {
                $candidate_diagnostics = $registry->get_template_buffer_diagnostics();
                if (is_array($candidate_diagnostics)) {
                    $esi_diagnostics = $candidate_diagnostics;
                }
            }
            $esi_has_fragments = method_exists($registry, 'has_fragments') && $registry->has_fragments();
        }

        /**
         * Allow integrations which intentionally register ESI fragments while
         * rendering the template to reserve the legacy full-buffer path.
         *
         * @param bool  $force_buffering Whether to reserve the ESI buffer.
         * @param array $diagnostics     Current ESI registry diagnostics.
         */
        $this->template_enhancement_esi_late_registration_compatibility = $esi_enabled
            && (bool) apply_filters(
                'ultracache_esi_force_template_buffer_for_late_registration',
                false,
                $esi_diagnostics
            );

        $litespeed_esi_enabled = function_exists('ultracache_litespeed_esi_is_enabled') && ultracache_litespeed_esi_is_enabled();
        $litespeed_esi_diagnostics = array();
        $litespeed_esi_has_fragments = false;
        if ($litespeed_esi_enabled && class_exists('Ultra_Cache_LiteSpeed_ESI_Registry')) {
            $litespeed_registry = Ultra_Cache_LiteSpeed_ESI_Registry::instance();
            if (method_exists($litespeed_registry, 'get_template_buffer_diagnostics')) {
                $candidate_litespeed_diagnostics = $litespeed_registry->get_template_buffer_diagnostics();
                if (is_array($candidate_litespeed_diagnostics)) {
                    $litespeed_esi_diagnostics = $candidate_litespeed_diagnostics;
                }
            }
            $litespeed_esi_has_fragments = method_exists($litespeed_registry, 'has_fragments') && $litespeed_registry->has_fragments();
        }
        $this->template_enhancement_litespeed_esi_late_registration_compatibility = $litespeed_esi_enabled
            && (bool) apply_filters(
                'ultracache_litespeed_esi_force_template_buffer_for_late_registration',
                false,
                $litespeed_esi_diagnostics
            );

        $output_filter_registered = function_exists('has_filter')
            && false !== has_filter('wp_template_enhancement_output_buffer');
        $finalized_action_registered = function_exists('has_action')
            && false !== has_action('wp_finalized_template_enhancement_output_buffer');
        $other_buffer_required = $this->template_enhancement_buffer_required
            || $runtime_js_scan_required
            || $live_pipeline_required
            || $output_filter_registered
            || $finalized_action_registered;

        if (
            ultracache_fragment_ajax_is_selected() || ($esi_enabled
            && (
                $esi_has_fragments
                || $this->template_enhancement_esi_late_registration_compatibility
                || $other_buffer_required
            ))
        ) {
            add_filter('wp_template_enhancement_output_buffer', array($this, 'apply_varnish_esi_template_output_buffer'), PHP_INT_MAX - 1);
            $this->template_enhancement_esi_callback_registered = true;
        }

        if (
            $litespeed_esi_enabled
            && (
                $litespeed_esi_has_fragments
                || $this->template_enhancement_litespeed_esi_late_registration_compatibility
                || $other_buffer_required
            )
        ) {
            add_filter('wp_template_enhancement_output_buffer', array($this, 'apply_litespeed_esi_template_output_buffer'), PHP_INT_MAX - 2);
            $this->template_enhancement_litespeed_esi_callback_registered = true;
        }

        $this->profile_request_checkpoint('template_enhancement_callbacks_registered', array(
            'frontend_callback' => $live_pipeline_required ? 'yes' : 'no',
            'google_fonts_callback' => $this->template_enhancement_google_fonts_callback_registered ? 'yes' : 'no',
            'esi_enabled' => $esi_enabled ? 'yes' : 'no',
            'esi_has_fragments' => $esi_has_fragments ? 'yes' : 'no',
            'esi_callback' => $this->template_enhancement_esi_callback_registered ? 'yes' : 'no',
            'esi_late_registration_compatibility' => $this->template_enhancement_esi_late_registration_compatibility ? 'yes' : 'no',
            'litespeed_esi_enabled' => $litespeed_esi_enabled ? 'yes' : 'no',
            'litespeed_esi_has_fragments' => $litespeed_esi_has_fragments ? 'yes' : 'no',
            'litespeed_esi_callback' => $this->template_enhancement_litespeed_esi_callback_registered ? 'yes' : 'no',
            'other_buffer_required' => $other_buffer_required ? 'yes' : 'no',
        ));
    }

    public function should_force_template_enhancement_output_buffer($should_buffer)
    {
        $this->register_template_enhancement_output_callbacks();

        if (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations()) {
            return $should_buffer;
        }
        if (ultracache_fragment_ajax_is_selected()) { return true; }

        $esi_diagnostics = array(
            'has_fragments' => false,
            'fragment_count' => 0,
            'fragment_count_at_decision' => 0,
            'late_fragment_count' => 0,
            'decision_observed' => false,
            'registered_after_init_started_count' => 0,
        );
        if (class_exists('Ultra_Cache_Varnish_ESI_Registry')) {
            $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
            if (method_exists($registry, 'note_template_buffer_decision')) {
                $candidate_diagnostics = $registry->note_template_buffer_decision();
                if (is_array($candidate_diagnostics)) {
                    $esi_diagnostics = array_merge($esi_diagnostics, $candidate_diagnostics);
                }
            }
        }

        $litespeed_esi_diagnostics = array(
            'has_fragments' => false,
            'fragment_count' => 0,
            'fragment_count_at_decision' => 0,
            'late_fragment_count' => 0,
            'decision_observed' => false,
            'registered_after_init_started_count' => 0,
        );
        if (class_exists('Ultra_Cache_LiteSpeed_ESI_Registry')) {
            $litespeed_registry = Ultra_Cache_LiteSpeed_ESI_Registry::instance();
            if (method_exists($litespeed_registry, 'note_template_buffer_decision')) {
                $candidate_litespeed_diagnostics = $litespeed_registry->note_template_buffer_decision();
                if (is_array($candidate_litespeed_diagnostics)) {
                    $litespeed_esi_diagnostics = array_merge($litespeed_esi_diagnostics, $candidate_litespeed_diagnostics);
                }
            }
        }

        if (method_exists($this, 'is_runtime_js_scan_request') && $this->is_runtime_js_scan_request()) {
            $this->record_template_enhancement_buffer_decision('runtime-js-scan', true, $esi_diagnostics);
            $this->profile_request_checkpoint('runtime_js_scan_template_buffer_forced');
            return true;
        }

        if ($this->template_enhancement_buffer_required) {
            $this->record_template_enhancement_buffer_decision('page-cache-store', true, $esi_diagnostics);
            $this->profile_request_checkpoint('template_enhancement_buffer_forced');
            return true;
        }

        if (false !== has_filter('wp_template_enhancement_output_buffer', array($this, 'apply_live_frontend_optimizations_output'))) {
            $this->record_template_enhancement_buffer_decision('live-frontend-optimizations', true, $esi_diagnostics);
            return true;
        }

        if (
            function_exists('ultracache_varnish_esi_is_enabled')
            && ultracache_varnish_esi_is_enabled()
            && (
                !empty($esi_diagnostics['has_fragments'])
                || $this->template_enhancement_esi_late_registration_compatibility
            )
        ) {
            $reason = !empty($esi_diagnostics['has_fragments'])
                ? 'esi-fragments'
                : 'esi-late-registration-compatibility';
            $this->record_template_enhancement_buffer_decision($reason, true, $esi_diagnostics);
            $this->profile_request_checkpoint('template_enhancement_buffer_for_esi_forced', array(
                'esi_has_fragments' => !empty($esi_diagnostics['has_fragments']) ? 'yes' : 'no',
                'esi_fragment_count' => (int) ($esi_diagnostics['fragment_count'] ?? 0),
                'esi_late_registration_compatibility' => $this->template_enhancement_esi_late_registration_compatibility ? 'yes' : 'no',
            ));
            return true;
        }

        if (
            function_exists('ultracache_litespeed_esi_is_enabled')
            && ultracache_litespeed_esi_is_enabled()
            && (
                !empty($litespeed_esi_diagnostics['has_fragments'])
                || $this->template_enhancement_litespeed_esi_late_registration_compatibility
            )
        ) {
            $reason = !empty($litespeed_esi_diagnostics['has_fragments'])
                ? 'litespeed-esi-fragments'
                : 'litespeed-esi-late-registration';
            $this->record_template_enhancement_buffer_decision($reason, true, $litespeed_esi_diagnostics);
            return true;
        }

        if (
            $should_buffer
            && function_exists('ultracache_varnish_esi_is_enabled')
            && ultracache_varnish_esi_is_enabled()
            && !$this->template_enhancement_esi_callback_registered
        ) {
            add_filter('wp_template_enhancement_output_buffer', array($this, 'apply_varnish_esi_template_output_buffer'), PHP_INT_MAX - 1);
            $this->template_enhancement_esi_callback_registered = true;
        }

        if (
            $should_buffer
            && function_exists('ultracache_litespeed_esi_is_enabled')
            && ultracache_litespeed_esi_is_enabled()
            && !$this->template_enhancement_litespeed_esi_callback_registered
        ) {
            add_filter('wp_template_enhancement_output_buffer', array($this, 'apply_litespeed_esi_template_output_buffer'), PHP_INT_MAX - 2);
            $this->template_enhancement_litespeed_esi_callback_registered = true;
        }

        $this->record_template_enhancement_buffer_decision(
            $should_buffer ? 'upstream-filter' : 'not-required',
            (bool) $should_buffer,
            $esi_diagnostics
        );

        return (bool) $should_buffer;
    }

    /**
     * Record the effective template-enhancement buffer decision.
     *
     * @param string $reason          Effective forcing reason.
     * @param bool   $required        Whether buffering is required.
     * @param array  $esi_diagnostics ESI registry state at decision time.
     * @return void
     */
    private function record_template_enhancement_buffer_decision($reason, $required, array $esi_diagnostics)
    {
        $this->template_enhancement_buffer_decision = array(
            'reason' => sanitize_key((string) $reason),
            'required' => (bool) $required,
            'esi_has_fragments' => !empty($esi_diagnostics['has_fragments']),
            'esi_fragment_count' => (int) ($esi_diagnostics['fragment_count'] ?? 0),
            'esi_fragment_count_at_decision' => (int) ($esi_diagnostics['fragment_count_at_decision'] ?? 0),
            'esi_late_fragment_count' => (int) ($esi_diagnostics['late_fragment_count'] ?? 0),
            'esi_registered_after_init_started_count' => (int) ($esi_diagnostics['registered_after_init_started_count'] ?? 0),
            'esi_registration_hooks' => implode(',', array_slice((array) ($esi_diagnostics['registration_hooks'] ?? array()), 0, 16)),
            'esi_callback_registered' => $this->template_enhancement_esi_callback_registered,
            'google_fonts_callback_registered' => $this->template_enhancement_google_fonts_callback_registered,
            'frontend_callback_registered' => false !== has_filter('wp_template_enhancement_output_buffer', array($this, 'apply_live_frontend_optimizations_output')),
            'esi_late_registration_compatibility' => $this->template_enhancement_esi_late_registration_compatibility,
        );

        $this->profile_request_checkpoint('template_enhancement_buffer_decision', array(
            'required' => $required ? 'yes' : 'no',
            'reason' => (string) $this->template_enhancement_buffer_decision['reason'],
            'esi_has_fragments' => $this->template_enhancement_buffer_decision['esi_has_fragments'] ? 'yes' : 'no',
            'esi_fragment_count' => (int) $this->template_enhancement_buffer_decision['esi_fragment_count'],
            'esi_fragment_count_at_decision' => (int) $this->template_enhancement_buffer_decision['esi_fragment_count_at_decision'],
            'esi_late_fragment_count' => (int) $this->template_enhancement_buffer_decision['esi_late_fragment_count'],
            'esi_registered_after_init_started_count' => (int) $this->template_enhancement_buffer_decision['esi_registered_after_init_started_count'],
            'esi_registration_hooks' => (string) $this->template_enhancement_buffer_decision['esi_registration_hooks'],
            'esi_callback_registered' => $this->template_enhancement_buffer_decision['esi_callback_registered'] ? 'yes' : 'no',
            'google_fonts_callback_registered' => $this->template_enhancement_buffer_decision['google_fonts_callback_registered'] ? 'yes' : 'no',
            'frontend_callback_registered' => $this->template_enhancement_buffer_decision['frontend_callback_registered'] ? 'yes' : 'no',
            'esi_late_registration_compatibility' => $this->template_enhancement_buffer_decision['esi_late_registration_compatibility'] ? 'yes' : 'no',
        ));
    }

    public function template_enhancement_output_buffer_started_checkpoint()
    {
        $this->template_enhancement_buffer_started = true;
        if (
            class_exists('Ultra_Cache_Varnish_ESI_Registry')
            && method_exists(Ultra_Cache_Varnish_ESI_Registry::instance(), 'note_template_buffer_started')
        ) {
            Ultra_Cache_Varnish_ESI_Registry::instance()->note_template_buffer_started();
        }
        if (
            class_exists('Ultra_Cache_LiteSpeed_ESI_Registry')
            && method_exists(Ultra_Cache_LiteSpeed_ESI_Registry::instance(), 'note_template_buffer_started')
        ) {
            Ultra_Cache_LiteSpeed_ESI_Registry::instance()->note_template_buffer_started();
        }
        $decision = is_array($this->template_enhancement_buffer_decision)
            ? $this->template_enhancement_buffer_decision
            : array();
        $this->profile_request_checkpoint('template_enhancement_buffer_started', array(
            'reason' => (string) ($decision['reason'] ?? 'unknown'),
            'esi_has_fragments' => !empty($decision['esi_has_fragments']) ? 'yes' : 'no',
            'esi_fragment_count_at_decision' => (int) ($decision['esi_fragment_count_at_decision'] ?? 0),
        ));
    }

    private function maybe_acquire_page_generation_lock()
    {
        if ($this->is_warm_raw_source_loopback_request()) {
            // This authenticated request only returns the source document.
            // warm_url() owns transformation and serialized publication; a
            // frontend build reservation here cannot protect that later write.
            return true;
        }
        $this->profile_request_checkpoint('page_generation_lock_before_current_url');
        $url = $this->get_current_request_url();
        $this->profile_request_checkpoint('page_generation_lock_after_current_url', array('url_empty' => '' === (string) $url ? 'yes' : 'no'));
        if ('' === $url) {
            return false;
        }

        $this->profile_request_checkpoint('page_generation_lock_before_cache_path');
        $file_path = $this->get_cache_path($url);
        $this->profile_request_checkpoint('page_generation_lock_after_cache_path', array('file_path_empty' => '' === (string) $file_path ? 'yes' : 'no'));
        if ('' === $file_path) {
            return false;
        }

        $this->maybe_cleanup_stale_page_generation_locks(10 * MINUTE_IN_SECONDS, 50);

        $lock_name = 'page-cache-build-' . md5($file_path);
        $this->profile_request_checkpoint('page_generation_lock_acquire_start');
        $busy = false;
        if ($this->acquire_runtime_lock($lock_name, 45, $busy)) {
            $this->page_cache_generation_lock_name = $lock_name;
            $this->profile_request_checkpoint('page_generation_lock_acquired');
            return true;
        }

        if ($busy && $this->is_internal_revalidate_request()) {
            // An actual renderer already owns this exact cache identity. Do not
            // render the origin again merely because the old stale file exists.
            status_header(202);
            nocache_headers();
            header('X-Ultra-Cache-Revalidate: in-progress');
            exit;
        }

        if (!$busy) {
            // Render coalescing is optional. Its real I/O failure is in History;
            // actual publication still takes the mandatory family/barrier FDs.
            return false;
        }
        $this->profile_request_checkpoint('page_generation_lock_wait_start');
        if ($this->acquire_runtime_lock($lock_name, 45, $busy, true)) {
            $this->page_cache_generation_lock_name = $lock_name;
            if ($this->maybe_serve_cache_file_path($file_path, 'HIT', 'stampede-wait')) { exit; }
            return true;
        }
        return false;
    }

    private function maybe_cleanup_stale_page_generation_locks($age_seconds = 600, $max_delete = 50)
    {
        static $checked = false;

        if ($checked) {
            return 0;
        }

        $checked = true;
        $probability = 2;
        if (function_exists('apply_filters')) {
            $probability = (int) apply_filters('ultracache_page_generation_lock_cleanup_probability', $probability);
        }
        $probability = max(0, min(100, (int) $probability));

        if ($probability < 100) {
            $roll = wp_rand(1, 100);
            if ($roll > $probability) {
                return 0;
            }
        }

        return $this->cleanup_stale_page_generation_locks($age_seconds, $max_delete);
    }

    private function cleanup_stale_page_generation_locks($age_seconds = 600, $max_delete = 50)
    {
        $dir = $this->get_runtime_locks_dir();
        if (!is_dir($dir) || !is_readable($dir)) {
            return 0;
        }

        $age_seconds = max(120, (int) $age_seconds);
        $max_delete = max(1, min(200, (int) $max_delete));
        $now = time();
        $deleted = 0;
        $files = (array) glob(trailingslashit($dir) . 'page-cache-build-*.lock');

        foreach ($files as $file) {
            $file = wp_normalize_path((string) $file);
            if (!$this->is_runtime_lock_file_path($file) || !is_file($file)) {
                continue;
            }

            $mtime = $this->page_cache_data_file_mtime($file, 'page_generation_lock_cleanup');
            if (!$mtime || ($now - (int) $mtime) < $age_seconds) {
                continue;
            }

            if ($this->delete_runtime_lock_file($file, 'page_generation_lock_cleanup')) {
                $deleted++;
            }

            if ($deleted >= $max_delete) {
                break;
            }
        }

        return $deleted;
    }

    private function release_page_generation_lock()
    {
        if ('' !== $this->page_cache_generation_lock_name) {
            $lock_name = $this->page_cache_generation_lock_name;
            $this->page_cache_generation_lock_name = '';
            $this->release_runtime_lock($lock_name);
        }
    }

    public function release_page_generation_lock_on_shutdown()
    {
        if ($this->is_internal_revalidate_request() && (int) http_response_code() >= 400) {
            $this->record_html_revalidation_failure($this->get_current_request_url(), 'response',
                'The authenticated refresh returned HTTP ' . (int) http_response_code() . '.');
        }
        $this->release_page_generation_lock();
    }


    /** Whether an HTML transformation is selected, independent of HTML storage. */
    public function has_selected_frontend_html_transformations(array $settings)
    {
        if (!empty($settings['critical_resource_preload_list']) || !empty($settings['critical_request_chain_relief'])
            || !$this->ultracache_all_js_optimization_disabled($settings)
            || $this->is_asset_cleanup_selected_for_request($settings)) {
            return true;
        }
        $fonts = $this->get_font_optimization_policy($settings);
        if (!empty($fonts['font_css_links']) || !empty($fonts['runtime_rewrite'])) {
            return true;
        }
        foreach (array('remove_unused_static_css', 'css_minification', 'homepage_css_bundle', 'font_mix_css_bundle', 'async_css', 'async_external_css',
            'async_css_include_list', 'async_consent_css_auto', 'aggressive_async_css', 'cls_dimensions',
            'lcp_image_priority', 'lazy_load_images', 'lazy_load_third_party_iframes', 'media_optimization_enabled') as $control) {
            if (!empty($settings[$control])) { return true; }
        }
        return !empty(Ultra_Cache_WP::get_dashboard_settings()['criticalCssEnabled']);
    }

    /** The normal template owns live HTML; source renderers finalize their own output. */
    private function should_run_live_frontend_transformations()
    {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)
            || is_feed() || is_robots() || is_trackback() || $this->is_css_source_render_request()
            || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())
            || Ultra_Cache_Critical_CSS::has_source_output_buffer()) {
            return false;
        }
        return $this->has_selected_frontend_html_transformations($this->get_settings());
    }

    /** Run selected transformations once, without page-cache lookup, publication or ESI parent preparation. */
    public function apply_live_frontend_optimizations_output($html)
    {
        if ($this->page_cache_publication_retired || !is_string($html) || '' === $html || $this->cache_output_callback_ran
            || false !== has_filter('wp_template_enhancement_output_buffer', array($this, 'cache_output_callback'))
            || !$this->should_run_live_frontend_transformations()) {
            return $html;
        }
        foreach (headers_list() as $header) {
            if (0 === stripos($header, 'Content-Type:')
                && false === stripos($header, 'text/html') && false === stripos($header, 'application/xhtml+xml')) {
                return $html;
            }
        }
        $url = $this->get_current_request_url();
        $this->start_store_profile($html);
        return $this->process_final_html_for_frontend_delivery($html, false, array(
            'source' => 'live-public',
            'url' => $url, 'request_url' => $url,
        ));
    }

    /** Clean final live HTML when no page-cache store callback is installed. */
    public function apply_live_asset_cleanup_output($html)
    {
        if ($this->page_cache_publication_retired || $this->cache_output_callback_ran || !is_string($html) || '' === $html
            || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) { return $html; }
        $settings = $this->get_settings();
        if (!$this->is_asset_cleanup_selected_for_request($settings)) { return $html; }
        return $this->apply_html_rewrite_safely($html, 'live-asset-chain-cleanup', function ($html) use ($settings) {
            return $this->apply_asset_chain_cleanup_to_html($html, $settings);
        });
    }

    /**
     * Apply the normal frontend transformation pipeline to an authorized
     * Browser Runtime Scan response without participating in page-cache
     * lookup/store semantics.
     *
     * @param string $html Full frontend HTML captured by WordPress' template
     *                     enhancement output buffer.
     * @return string
     */
    public function runtime_js_scan_transform_output_callback($html)
    {
        if (!method_exists($this, 'is_runtime_js_scan_request') || !$this->is_runtime_js_scan_request()) {
            return $html;
        }

        if (!is_string($html) || '' === $html) {
            return $html;
        }

        $target_url = function_exists('ultracache_runtime_js_scan_current_request_url')
            ? ultracache_runtime_js_scan_current_request_url()
            : $this->get_current_request_url();
        if ('' === (string) $target_url) {
            $target_url = $this->get_current_request_url();
        }

        $this->profile_request_checkpoint('runtime_js_scan_transform_start', array(
            'html_bytes' => strlen($html),
            'target_url' => (string) $target_url,
        ));

        $transformed = $this->process_final_html_for_cache_storage($html, false, array(
            'source'      => 'runtime-js-scan',
            'url'         => $target_url,
            'request_url' => $target_url,
        ));

        $this->profile_request_checkpoint('runtime_js_scan_transform_end', array(
            'html_bytes' => is_string($transformed) ? strlen($transformed) : 0,
        ));

        return is_string($transformed) ? $transformed : $html;
    }


    public function cache_output_callback($html)
    {
        return $this->finalize_esi_nonce_output($this->build_page_cache_output($html));
    }

    /** The public selector uses the existing application/privacy decision. */
    public function public_selection_eligibility() { return $this->get_cache_eligibility_decision(); }

    public function finalize_esi_nonce_output($html)
    {
        if (Ultra_Cache_Varnish_Public_Selection::is_request()) { return $html; }
        // Match the final document buffer's existing request policy. A resource
        // or JSON request may reach Core's template display handler, where a
        // private renderer cannot open its own buffer. Explicit anonymous Warm
        // transforms still finalize their separately rendered public document.
        if (empty($GLOBALS['ultracache_anonymous_public_cache_transform'])
            && $this->is_non_html_frontend_request()) { return $html; }
        // WordPress' inner enhancement buffer runs before the final cache
        // buffer. Keep signed markers until that owner has stored the public
        // document and selected the headers for this visitor's delivery.
        if ($this->final_page_output_buffer_active && !$this->cache_output_callback_ran) { return $html; }
        if (!$this->cache_output_callback_ran && is_string($html)
            && (false !== strpos($html, '<esi:include') || false !== strpos($html, 'uc-esi-nonce-v1-'))) {
            // A private/BYPASS render can still use the existing template ESI
            // adapter. Its fragments need composition, without making the
            // containing response shareable or storing visitor state.
            $esi = $this->get_varnish_esi_parent_metadata_from_html($html);
            if (!empty($esi)) { $this->send_shared_html_cache_headers(false, '', $esi); }
        }
        if ($this->is_warm_raw_source_loopback_request()) { return $html; }
        return Ultra_Cache_ESI_Nonces::finalize($this->compose_varnish_document_private_fragments($html), true);
    }

    private function build_page_cache_output($html)
    {
        if ($this->collector_cold_response) { return $this->collected_cold_output($html); }
        $this->cache_output_callback_ran = true;
        $this->profile_request_checkpoint('cache_output_callback_start', array(
            'html_bytes' => is_string($html) ? strlen($html) : 0,
            'buffer_started' => $this->template_enhancement_buffer_started ? 'yes' : 'no',
            'diagnostic_fallback_used' => $this->diagnostic_fallback_output_buffer_used ? 'yes' : 'no',
        ));
        $this->buffering = false;
        $this->template_enhancement_buffer_required = false;

        if (!is_string($html) || '' === $html) {
            $this->send_shared_html_cache_headers(false);
            if ($this->is_store_profiler_enabled()) {
                $this->start_store_profile_diagnostic_skip('empty-output');
                $this->finalize_store_profile('SKIP', 'empty-output', '');
            }
            $this->release_page_generation_lock();
            return $html;
        }

        $current_request_url = $this->get_current_request_url();
        if ($this->is_warm_raw_source_loopback_request()) {
            // warm_url() owns final cache transformation for authenticated source-render
            // loopbacks. Return the rendered document untouched so one source render can
            // be finalized independently for orig/WebP/AVIF without a second JS rewrite.
            // Preserve the render's native registries for the same subsystems
            // used by cold-page processing. Warm itself remains synchronous.
            $html = $this->apply_varnish_esi_template_output_buffer($html);
            if (function_exists('ultracache_litespeed_esi_is_enabled') && ultracache_litespeed_esi_is_enabled()) {
                $html = $this->apply_woocommerce_litespeed_esi_auto_mini_cart_placeholders($html);
                $html = $this->apply_litespeed_esi_template_output_buffer($html);
            }
            $registry_key = ''; $registry_error = '';
            if ('1' === ultracache_server_value('HTTP_X_ULTRACACHE_WARM_REGISTRY')) {
                try { $registry_key = $this->capture_warm_collector_registry($current_request_url, $html); }
                catch (Throwable $failure) {
                    $registry_error = $failure->getMessage();
                    $this->collector_record_failure('warm_source_capture_failed', $registry_error, array('url' => $current_request_url, 'stage' => 'source-capture'));
                }
            }
            if (!headers_sent()) {
                $source_cookie_settings = $this->get_settings();
                if (ultracache_page_cache_requires_cookie_vary((array) ($source_cookie_settings['cookie_policy_rules'] ?? array()))) {
                    ultracache_page_cache_send_variant_headers(
                        (array) $source_cookie_settings['cookie_policy_rules'], $source_cookie_settings['cookie_policy_digest'] ?? '',
                        !ultracache_page_cache_headers_vary_cookie(ultracache_page_cache_source_response_headers()));
                }
                header('X-UltraCache-Warm-Body-Contract: raw-v1');
                $application_private = $this->get_application_private_reason();
                $nonce_action = $this->get_session_bound_nonce_action($html);
                if ('' !== $application_private) {
                    // The native template has now exposed any personal region
                    // that could not be isolated. Its empty anonymous render is
                    // no more shareable than a later visitor's populated one.
                    header('X-Ultra-Cache: SKIP');
                    header('X-Ultra-Cache-Reason: ' . $application_private);
                    header('X-UltraCache-Application-Private: ' . $application_private);
                } elseif ('' !== $nonce_action) {
                    header('X-Ultra-Cache: SKIP');
                    header('X-Ultra-Cache-Reason: session-bound-nonce-' . $nonce_action);
                }
                if ('' !== $registry_key) { header('X-UltraCache-Warm-Registry: ' . $registry_key); }
                if ('' !== $registry_error) { header('X-UltraCache-Warm-Registry-Error: ' . rawurlencode($registry_error)); }
                header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
                header('Pragma: no-cache');
                if ($this->is_litespeed_html_cache_enabled()) {
                    // This frontend render owns the resolved WordPress dependency
                    // tags. Carry them to the warm writer without caching raw HTML.
                    $semantic_tags = $this->get_litespeed_semantic_tags_for_current_query($current_request_url);
                    header('X-LiteSpeed-Cache-Control: no-cache', true);
                    if (!empty($semantic_tags)) {
                        header('X-LiteSpeed-Tag: ' . implode(',', $semantic_tags), true);
                    }
                }
            }
            if ($this->is_internal_revalidate_request()) {
                if (!headers_sent()) {
                    header('X-Ultra-Cache-Revalidate: source-rendered');
                }
            }
            $this->release_page_generation_lock();
            return $html;
        }

        $this->start_store_profile($html);

        $html = $this->process_final_html_for_cache_storage($html, true, array(
            'source'      => 'store',
            'url'         => $current_request_url,
            'request_url' => $current_request_url,
        ));
        $esi_metadata = method_exists($this, 'get_varnish_esi_parent_metadata_from_html')
            ? $this->get_varnish_esi_parent_metadata_from_html($html)
            : array();
        $litespeed_esi_metadata = method_exists($this, 'get_litespeed_esi_parent_metadata_from_html')
            ? $this->get_litespeed_esi_parent_metadata_from_html($html)
            : array();

        $skip_reason = '';
        if (!empty($this->litespeed_woocommerce_esi_provisional_request)) {
            $verified_woo_esi_parent = !empty($litespeed_esi_metadata)
                && !empty($litespeed_esi_metadata['woocommerceMiniCart']);
            if (!$verified_woo_esi_parent) {
                $skip_reason = 'litespeed-woo-esi-parent-required';
            }
        }
        if ('' === $skip_reason) {
            $skip_reason = $this->get_skip_store_reason($html);
        }
        $this->send_response_cookie_diagnostic_headers($skip_reason);
        if ('' !== $skip_reason) {

            $this->send_shared_html_cache_headers(false, '', $esi_metadata);
            $this->send_debug_headers('SKIP', $skip_reason);
            $this->finalize_store_profile('SKIP', $skip_reason, '');
            $this->release_page_generation_lock();
            return $html;
        }

        $url = $current_request_url;
        $file_path = $this->get_cache_path($url);
        if (empty($file_path)) {
            $this->send_shared_html_cache_headers(false, '', $esi_metadata);
            $this->send_debug_headers('SKIP', 'empty-cache-path');
            $this->finalize_store_profile('SKIP', 'empty-cache-path', '');
            $this->release_page_generation_lock();
            return $html;
        }

        $store_write_started_at = microtime(true);
        $committed_snapshot = null;
        $write_ok = $this->profile_store_event('final_cache_write', $html, function ($html) use ($file_path, $url, &$committed_snapshot) {
            return $this->write_cache_file($file_path, $html, $url, null, false, $committed_snapshot, null, $this->page_cache_source);
        });
        $store_write_ms = (int) round((microtime(true) - $store_write_started_at) * 1000);
        if (!headers_sent()) {
            header('X-Ultra-Cache-Store-Write-Ms: ' . (string) $store_write_ms);
            $warning_threshold_ms = (int) apply_filters('ultracache_store_write_warning_ms', 1200);
            if ($store_write_ms >= max(250, $warning_threshold_ms)) {
                header('X-Ultra-Cache-Store-Warning: slow-write-' . (string) $store_write_ms . 'ms');
            }
        }
        if (!$write_ok || !file_exists($file_path)) {
            $write_error = $this->get_last_cache_write_error();
            if ('render_invalidated_by_purge' === ($write_error['code'] ?? '')) {
                $this->page_cache_render_aborted_by_purge = true;
            }
            $skip_reason = 'query_variant_limit_reached' === ($write_error['code'] ?? '') ? 'query_variant_limit_reached' : 'write-failed';

            $this->send_shared_html_cache_headers(false, '', $esi_metadata);
            $this->send_debug_headers('SKIP', $skip_reason);
            $this->finalize_store_profile('SKIP', $skip_reason, $file_path);
            $this->release_page_generation_lock();
            return $html;
        }

        if (Ultra_Cache_Varnish_Public_Selection::is_request() && is_array($committed_snapshot)) {
            Ultra_Cache_Varnish_Public_Selection::capture($committed_snapshot, $file_path, $url,
                max(60, (int) ($this->get_settings()['cache_fresh_ttl_minutes'] ?? 1440) * MINUTE_IN_SECONDS));
        }

        if ($this->is_internal_revalidate_request()) {
            if (!headers_sent()) {
                header('X-Ultra-Cache-Revalidate: refreshed');
            }
        }
        $is_esi_parent = !empty($esi_metadata);
        $is_dynamic_esi_parent = $is_esi_parent || !empty($litespeed_esi_metadata);
        $validator_metadata = $is_dynamic_esi_parent
            ? array()
            : $this->get_cached_html_validator_metadata($file_path, 'identity', $html, $committed_snapshot);
        $not_modified = !$is_dynamic_esi_parent
            && !headers_sent()
            && !empty($validator_metadata)
            && $this->cached_html_request_is_not_modified($validator_metadata);

        $this->send_shared_html_cache_headers(true, $url, $esi_metadata);
        $this->send_cached_html_validator_headers($validator_metadata);
        if ($is_dynamic_esi_parent && $this->should_send_source_debug_header()) {
            header('X-UltraCache-ESI-Validators: disabled');
        }
        $this->send_debug_headers('STORE');
        if (!headers_sent()) {
            header('X-Ultra-Cache-Store-Post-Response: deferred');
            if ($not_modified) {
                $this->send_cached_html_not_modified_status();
            }
        }
        $this->profile_request_checkpoint('cache_output_callback_end', array('html_bytes' => is_string($html) ? strlen($html) : 0));

        // Speed Diagnostics requests need the timing breakdown saved before the
        // dashboard REST request returns. Ordinary post-response work remains deferred.
        if ($this->is_store_profiler_enabled()) {
            $this->finalize_store_profile('STORE', '', $file_path);
        }

        $this->defer_store_post_response_action('store_success', array(
            'url' => $url,
            'file_path' => $file_path,
        ));
        $this->release_page_generation_lock();

        $method = strtoupper((string) ultracache_server_value('REQUEST_METHOD'));
        return ($not_modified || 'HEAD' === $method) ? '' : $html;
    }

    /** Full public optimization pipeline for an isolated baseline; never stores HTML or applies Critical CSS. */
    public function critical_css_baseline_output($html)
    {
        // Autodetect must extract from the same selected ordered stylesheet
        // outputs and immutable image URLs as later collector cache builds.
        $url = home_url('/');
        $settings = $this->get_settings();
        $context = array(
            'url' => $url, 'request_url' => $url,
            'skip_critical_css' => true,
        );
        $prepare = function () use ($html, $url, $settings, $context) {
            $this->prepare_captured_css_bundle($html, $url, $settings);
            return $this->process_final_html_for_cache_storage($html, false, $context);
        };
        if (empty($settings['media_optimization_enabled'])) { return $prepare(); }
        $assets = array(); $dependencies = array();
        $converter = Ultra_Cache_Media_Converter::get_instance();
        $lookup = $this->collected_image_lookup(array('settings' => $settings), $converter, $assets, $dependencies);
        return $converter->with_collected_image_context(array('source' => 'warm',
            'url' => $url, 'public_cache_storage' => true), $lookup, $prepare);
    }

    /**
     * Apply the final frontend rewrite pipeline before any HTML is stored in
     * UltraCache page-cache files for frontend delivery and admin baselines.
     * Warm and collected cold pages instead compose their shared subsystem
     * results, without running this complete pipeline again.
     *
     * @param string $html    Full frontend HTML.
     * @param bool   $profile Whether to record the outer store-profile stages.
     * @param array  $context Optional finalizer page and generation context.
     * @return string
     */
    private function process_final_html_for_cache_storage($html, $profile = true, array $context = array())
    {
        return $this->process_final_html_for_frontend_delivery($html, $profile, $context, true);
    }

    /** Shared transformation order; only storage callers prepare shared-cache ESI parents. */
    private function process_final_html_for_frontend_delivery($html, $profile, array $context, $for_cache_storage = false)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        if ($profile) {
            $html = $this->profile_store_stage('elementor-page-css-dependency-reconciliation', $html, function ($html) use ($context) {
                return $this->reconcile_elementor_page_css_dependencies($html, $context);
            });
            $html = $this->profile_store_stage('frontend_performance_optimizations_total', $html, function ($html) use ($context) {
                return $this->apply_frontend_performance_optimizations($html, $context);
            });
            $html = $this->profile_store_stage('final_google_fonts_rewrite_before_skip_check', $html, function ($html) {
                return $this->apply_final_google_fonts_rewrite_before_cache_store($html);
            });
            $html = $this->profile_store_stage('final-font-display-rewrite-before-store', $html, function ($html) {
                return $this->apply_final_font_display_rewrite_before_cache_store($html);
            });
            $html = $this->profile_store_stage('final-media-url-reconciliation', $html, function ($html) use ($context) {
                return $this->apply_final_media_html_rewrite($html, $context);
            });
            $html = $this->profile_store_stage('final-structural-html-rewrites', $html, function ($html) use ($context) {
                return ultracache_rewrite_final_html_structure($html, $context, function () {
                    return $this->get_settings();
                });
            });
            if ($for_cache_storage && method_exists($this, 'apply_woocommerce_varnish_esi_auto_mini_cart_placeholders')) {
                $html = $this->profile_store_stage('woocommerce-auto-esi-placeholder-preparation', $html, function ($html) {
                    return $this->apply_woocommerce_varnish_esi_auto_mini_cart_placeholders($html);
                });
            }
            if ($for_cache_storage && method_exists($this, 'apply_woocommerce_litespeed_esi_auto_mini_cart_placeholders')) {
                $html = $this->profile_store_stage('woocommerce-litespeed-auto-esi-placeholder-preparation', $html, function ($html) {
                    return $this->apply_woocommerce_litespeed_esi_auto_mini_cart_placeholders($html);
                });
            }
            if ($for_cache_storage) {
                $html = $this->profile_store_stage('final-esi-placeholder-conversion', $html, function ($html) {
                    return $this->apply_varnish_esi_placeholders_before_cache_store($html);
                });
            }
            if (
                $for_cache_storage && function_exists('ultracache_litespeed_esi_is_enabled')
                && ultracache_litespeed_esi_is_enabled()
                && method_exists($this, 'apply_litespeed_esi_template_output_buffer')
            ) {
                $html = $this->profile_store_stage('final-litespeed-esi-placeholder-conversion', $html, function ($html) {
                    return $this->apply_litespeed_esi_template_output_buffer($html);
                });
            }

            if (empty($context['skip_critical_css']) && !empty(Ultra_Cache_WP::get_dashboard_settings()['criticalCssEnabled'])) {
                $html = Ultra_Cache_Critical_CSS::apply($html, $context['url'] ?? $context['request_url'] ?? $this->get_current_request_url());
            }
            return is_string($html) ? $html : '';
        }

        $html = $this->reconcile_elementor_page_css_dependencies($html, $context);
        $html = $this->apply_frontend_performance_optimizations($html, $context);
        $html = $this->apply_final_google_fonts_rewrite_before_cache_store($html);
        $html = $this->apply_final_font_display_rewrite_before_cache_store($html);
        $html = $this->apply_final_media_html_rewrite($html, $context);
        $html = ultracache_rewrite_final_html_structure($html, $context, function () {
            return $this->get_settings();
        });
        if ($for_cache_storage && method_exists($this, 'apply_woocommerce_varnish_esi_auto_mini_cart_placeholders')) {
            $html = $this->apply_woocommerce_varnish_esi_auto_mini_cart_placeholders($html);
        }
        if ($for_cache_storage && method_exists($this, 'apply_woocommerce_litespeed_esi_auto_mini_cart_placeholders')) {
            $html = $this->apply_woocommerce_litespeed_esi_auto_mini_cart_placeholders($html);
        }
        if ($for_cache_storage) {
            $html = $this->apply_varnish_esi_placeholders_before_cache_store($html);
        }
        if (
            $for_cache_storage && function_exists('ultracache_litespeed_esi_is_enabled')
            && ultracache_litespeed_esi_is_enabled()
            && method_exists($this, 'apply_litespeed_esi_template_output_buffer')
        ) {
            $html = $this->apply_litespeed_esi_template_output_buffer($html);
        }

        if (empty($context['skip_critical_css']) && !empty(Ultra_Cache_WP::get_dashboard_settings()['criticalCssEnabled'])) {
            $html = Ultra_Cache_Critical_CSS::apply($html, $context['url'] ?? $context['request_url'] ?? $this->get_current_request_url());
        }
        return is_string($html) ? $html : '';
    }

    /**
     * Run the media converter's final full-document image URL reconciliation
     * after earlier final-output stages have injected generated CSS and font
     * assets, but before root-relative generated asset URL normalization.
     *
     * @param string $html    Full frontend HTML.
     * @param array  $context Finalizer page and generation context.
     * @return string
     */
    private function apply_final_media_html_rewrite($html, array $context = array())
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }

        if (!class_exists('Ultra_Cache_Media_Converter') || !method_exists('Ultra_Cache_Media_Converter', 'get_instance')) {
            return $html;
        }

        $converter = Ultra_Cache_Media_Converter::get_instance();
        if (!is_object($converter) || !method_exists($converter, 'rewrite_html_image_urls')) {
            return $html;
        }

        $rewritten = $converter->rewrite_html_image_urls_with_context($html, $context);

        return is_string($rewritten) && '' !== $rewritten ? $rewritten : $html;
    }


    private function get_skip_store_reason($html)
    {
        if ($this->page_cache_render_aborted_by_purge) {
            return 'render-invalidated-by-purge';
        }

        if (is_admin()) {
            return 'admin';
        }

        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
            return 'donotcachepage';
        }

        $application_private_reason = $this->get_application_private_reason();
        if ('' === $application_private_reason && Ultra_Cache_WooCommerce_Application_State::has_active_cart()) {
            $woocommerce_esi = $this->get_varnish_esi_parent_metadata_from_html($html);
            $application_private_reason = Ultra_Cache_WooCommerce_Application_State::private_reason_for_manifest(
                $woocommerce_esi['deliveryManifest'] ?? array());
        }
        if ('' !== $application_private_reason) { return $application_private_reason; }

        $nonce_action = $this->get_session_bound_nonce_action($html);
        if ('' !== $nonce_action) {
            return 'session-bound-nonce:' . $nonce_action;
        }

        $settings = $this->get_settings();
        if ($this->is_woocommerce_dynamic_request($this->get_current_request_url(), $settings)) {
            return 'woocommerce-dynamic';
        }

        if (function_exists('is_user_logged_in') && is_user_logged_in() && empty($settings['cache_logged_in_users'])) {
            return 'logged-in-user';
        }

        $status_code = function_exists('http_response_code') ? (int) http_response_code() : 200;
        if ($status_code && 200 !== $status_code) {
            return 'status-' . $status_code;
        }

        // Google Fonts localization is best-effort and must never block page-cache storage.
        // If local font CSS is still being built, the HTML keeps the original Google Fonts fallback
        // and the background/real-cron build can localize it on a later regeneration.

        if (false === stripos($html, '<html')) {
            return 'missing-html-tag';
        }

        if ($this->has_fragile_revslider_shell($html)) {
            return 'fragile-revslider-shell';
        }

        $response_cookie_names = $this->get_response_set_cookie_names();
        if (!empty($response_cookie_names)) {
            $response_cookie_policy = $this->get_response_cookie_cache_policy($response_cookie_names, $settings);
            if ('reject' === (string) ($response_cookie_policy['decision'] ?? '')) {
                $matched_cookies = array_values((array) ($response_cookie_policy['matchedCookies'] ?? array()));
                if ('private-response-cookie' === (string) ($response_cookie_policy['reason'] ?? '') && !empty($matched_cookies)) {
                    return 'set-cookie-private:' . implode(',', array_slice($matched_cookies, 0, 6));
                }
                return 'set-cookie:' . implode(',', array_slice($response_cookie_names, 0, 6));
            }
        }

        return '';
    }

    /** Facts for a private source, with all existing admission guards retained. */
    public function php_session_source_registry($html = '')
    {
        if (empty($GLOBALS['ultracache_php_session_source'])) {
            throw new RuntimeException('The session source registry requires a verified private source.');
        }
        return $this->capture_warm_collector_registry($this->get_current_request_url(), $html);
    }

    public function php_session_source_policy($html)
    {
        $privacy = array();
        foreach (headers_list() as $header) {
            if (stripos($header, 'Cache-Control:') === 0) {
                foreach (array('private', 'no-store', 'no-cache') as $directive) {
                    if (preg_match('/(?:^|[,\s])' . preg_quote($directive, '/') . '(?:$|[,=\s])/i', substr($header, 14))) { $privacy[$directive] = true; }
                }
            }
            if (stripos($header, 'Pragma:') === 0 && stripos($header, 'no-cache') !== false) { $privacy['pragma-no-cache'] = true; }
        }
        $skip = $this->get_skip_store_reason($html);
        if (str_starts_with($skip, 'session-bound-nonce:')) { $skip = 'session-bound-nonce'; }
        return array('eligibility' => $this->get_cache_eligibility_decision(), 'storeReason' => $skip,
            'responseCookieNames' => $this->get_response_set_cookie_names(),
            'applicationPrivacy' => array_keys($privacy), 'sessionBoundNonce' => $this->get_session_bound_nonce_action($html) !== '',
            'donotcachepage' => defined('DONOTCACHEPAGE') && DONOTCACHEPAGE);
    }

    private function get_response_set_cookie_names()
    {
        $names = array();
        foreach (headers_list() as $header) {
            $header = (string) $header;
            if (0 !== stripos($header, 'Set-Cookie:')) {
                continue;
            }
            $value = trim(substr($header, strlen('Set-Cookie:')));
            if ('' === $value) {
                continue;
            }
            $pair = explode(';', $value, 2);
            $name = trim((string) ($pair[0] ?? ''));
            $name = explode('=', $name, 2)[0];
            $name = preg_replace('/[^A-Za-z0-9_\-.]/', '', (string) $name);
            if ('' !== $name) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    private function send_response_cookie_diagnostic_headers($skip_reason = '')
    {
        if (headers_sent()) {
            return;
        }

        $cookie_names = $this->get_response_set_cookie_names();
        if (empty($cookie_names)) {
            return;
        }

        $is_set_cookie_rejection = 0 === strpos((string) $skip_reason, 'set-cookie');
        if (!$is_set_cookie_rejection && !$this->is_internal_revalidate_request() && !$this->should_send_source_debug_header()) {
            return;
        }

        $value = implode(',', array_slice($cookie_names, 0, 12));
        $value = substr((string) preg_replace('/[^A-Za-z0-9_,.\-]/', '', $value), 0, 180);
        if ('' !== $value) {
            header('X-Ultra-Cache-Set-Cookie-Names: ' . $value);
        }

        $settings = $this->get_settings();
        $policy = $this->get_response_cookie_cache_policy($cookie_names, $settings);
        $decision = sanitize_key((string) ($policy['decision'] ?? ''));
        $reason = sanitize_key((string) ($policy['reason'] ?? ''));
        $policy_header = trim($decision . ('' !== $reason ? '-' . $reason : ''), '-');
        if ('' !== $policy_header) {
            header('X-Ultra-Cache-Response-Cookie-Policy: ' . substr($policy_header, 0, 120));
        }
    }

    private function should_send_source_debug_header()
    {
        $settings = $this->get_settings();
        if (empty($settings['debug_headers_enabled']) && empty($settings['debugHeadersEnabled'])) {
            return false;
        }
        $flag = function_exists('ultracache_server_value') ? strtolower(trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_DEBUG'))) : '';
        return in_array($flag, array('1', 'true', 'yes', 'on'), true);
    }

    private function send_debug_headers($status, $reason = '')
    {
        if (headers_sent()) {
            return;
        }

        $status = strtoupper((string) preg_replace('/[^A-Z-]/', '', (string) $status));
        if ('' !== $status) {
            header('X-Ultra-Cache: ' . $status);
        }

        $this->send_html_variant_headers();

        $eligibility = $this->get_last_cache_eligibility_decision();
        $eligibility_state = strtoupper((string) ($eligibility['state'] ?? ''));
        if (in_array($eligibility_state, array('CACHEABLE', 'BYPASS', 'PRIVATE'), true)) {
            header('X-Ultra-Cache-Eligibility: ' . $eligibility_state);
        }

        if ('' !== $reason) {
            $reason = substr((string) preg_replace('/[^A-Za-z0-9_. -]/', '-', (string) $reason), 0, 120);
            header('X-Ultra-Cache-Reason: ' . $reason);
        }
    }


    private function get_settings()
    {
        $this->profile_settings_request_checkpoint('engine_get_settings_start');
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
            $this->profile_settings_request_checkpoint('engine_get_settings_before_wp_static');
            $settings = Ultra_Cache_WP::get_settings();
            $this->profile_settings_request_checkpoint('engine_get_settings_after_wp_static', array(
                'settings_count' => is_array($settings) ? count($settings) : 0,
            ));
            return !empty($_GET['ultracache_runtime_js_scan']) ? $this->get_runtime_js_scan_settings($settings) : $settings;
        }

        $this->profile_settings_request_checkpoint('engine_get_settings_before_raw_option');
        $saved = get_option(ULTRACACHE_SETTINGS_KEY, array());
        $settings = is_array($saved) ? $saved : array();
        $this->profile_settings_request_checkpoint('engine_get_settings_after_raw_option', array(
            'settings_count' => count($settings),
        ));
        return !empty($_GET['ultracache_runtime_js_scan']) ? $this->get_runtime_js_scan_settings($settings) : $settings;
    }



}
