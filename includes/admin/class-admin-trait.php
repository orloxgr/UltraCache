<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Admin_Trait
{

    public function register_admin_menu()
    {
        add_menu_page(
            __('UltraCache', 'ultracache'),
            __('UltraCache', 'ultracache'),
            'manage_options',
            'ultracache',
            array($this, 'render_dashboard'),
            'dashicons-performance',
            100
        );
    }

    /**
     * Register the server-rendered deactivation choice screen without adding
     * another visible admin menu item.
     *
     * @return void
     */
    public function register_plugin_deactivation_page()
    {
        $capability = (function_exists('is_network_admin') && is_network_admin())
            ? 'manage_network_plugins'
            : 'activate_plugins';

        add_submenu_page(
            null,
            __('UltraCache deactivation', 'ultracache'),
            __('UltraCache deactivation', 'ultracache'),
            $capability,
            'ultracache-deactivation',
            array($this, 'render_plugin_deactivation_page')
        );
    }

    /**
     * Return the cleanup choices shared by the deactivation screen.
     *
     * @return array<int,array<string,string>>
     */
    private static function get_plugin_deactivation_cleanup_options()
    {
        return array(
            array(
                'value'       => 'plugin_only',
                'label'       => __('Only deactivate/delete the plugin', 'ultracache'),
                'description' => __('Keep settings, custom tables, runtime/cache files, and converted media.', 'ultracache'),
            ),
            array(
                'value'       => 'keep_settings',
                'label'       => __('Keep plugin settings', 'ultracache'),
                'description' => __('Keep settings. Remove custom tables and runtime/cache files when the plugin is deleted.', 'ultracache'),
            ),
            array(
                'value'       => 'keep_settings_tables',
                'label'       => __('Keep plugin settings and tables', 'ultracache'),
                'description' => __('Keep settings and UltraCache custom tables. Remove runtime/cache files when the plugin is deleted.', 'ultracache'),
            ),
            array(
                'value'       => 'delete_everything',
                'label'       => __('Delete everything', 'ultracache'),
                'description' => __('Remove UltraCache settings, custom tables, and runtime/cache files. Converted AVIF/WebP media folders remain.', 'ultracache'),
            ),
        );
    }

    /**
     * Persist one uninstall cleanup policy and verify the stored value.
     *
     * @param string $policy  Cleanup policy.
     * @param string $failure Original save failure, if the selected policy was not stored.
     * @return bool
     */
    private static function persist_uninstall_cleanup_policy($policy, &$failure = '')
    {
        global $wpdb;
        $failure = '';
        $policy = self::sanitize_uninstall_cleanup_policy($policy);
        $settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
        if (!is_array($settings)) {
            $settings = array();
        }

        $settings['uninstallCleanupPolicy'] = $policy;
        update_option(ULTRACACHE_SETTINGS_KEY, $settings, false);
        $write_error = (string) $wpdb->last_error;
        self::reset_settings_cache();

        $stored_settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
        $stored_policy = is_array($stored_settings) && isset($stored_settings['uninstallCleanupPolicy'])
            ? self::sanitize_uninstall_cleanup_policy($stored_settings['uninstallCleanupPolicy'])
            : '';

        $persisted = $policy === $stored_policy;
        if (!$persisted) {
            $failure = $write_error ?: __('The selected uninstall cleanup policy was not stored.', 'ultracache');
        }
        return $persisted;
    }

    /**
     * Intercept the standard WordPress Deactivate request before plugins.php
     * reaches deactivate_plugins(). The first request is redirected to a
     * server-rendered cleanup choice screen. The confirmed request stores the
     * policy and then falls through to the untouched WordPress core flow.
     *
     * @return void
     */
    public function maybe_intercept_plugin_deactivation_request()
    {
        global $pagenow;

        if ('plugins.php' !== (string) $pagenow) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The WordPress deactivation nonce is verified below before any redirect or write.
        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The WordPress deactivation nonce is verified below before any redirect or write.
        $plugin = isset($_REQUEST['plugin']) ? plugin_basename(sanitize_text_field(wp_unslash($_REQUEST['plugin']))) : '';
        if ('deactivate' !== $action || ULTRACACHE_BASENAME !== $plugin) {
            return;
        }

        if (!current_user_can('deactivate_plugin', ULTRACACHE_BASENAME)) {
            wp_die(esc_html__('Sorry, you are not allowed to deactivate this plugin.', 'ultracache'));
        }

        check_admin_referer('deactivate-plugin_' . ULTRACACHE_BASENAME);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Own confirmation nonce is verified immediately below.
        $confirmed = isset($_REQUEST['ultracache_cleanup_confirmed'])
            && '1' === sanitize_text_field(wp_unslash($_REQUEST['ultracache_cleanup_confirmed']));
        if ($confirmed) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Explicitly verified with wp_verify_nonce().
            $cleanup_nonce = isset($_REQUEST['ultracache_cleanup_nonce']) ? sanitize_text_field(wp_unslash($_REQUEST['ultracache_cleanup_nonce'])) : '';
            if (!wp_verify_nonce($cleanup_nonce, 'ultracache_confirm_deactivation')) {
                wp_die(esc_html__('The UltraCache deactivation confirmation expired. Please return to Plugins and try again.', 'ultracache'));
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Both WordPress and UltraCache nonces have already been verified.
            $policy = isset($_REQUEST['policy'])
                ? self::sanitize_uninstall_cleanup_policy(sanitize_text_field(wp_unslash($_REQUEST['policy'])))
                : 'delete_everything';

            $policy_failure = '';
            if (!self::persist_uninstall_cleanup_policy($policy, $policy_failure)) {
                $stored = get_option(ULTRACACHE_SETTINGS_KEY, array());
                $stored_policy = self::sanitize_uninstall_cleanup_policy(is_array($stored) ? ($stored['uninstallCleanupPolicy'] ?? '') : '');
                $labels = array_column(self::get_plugin_deactivation_cleanup_options(), 'label', 'value');
                $message = sprintf(
                    /* translators: 1: requested cleanup choice, 2: stored cleanup choice, 3: original save failure. */
                    __('The uninstall cleanup choice could not be saved. Requested: %1$s. Stored choice: %2$s. Cause: %3$s.', 'ultracache'),
                    $labels[$policy], $labels[$stored_policy], $policy_failure
                );
                if (class_exists('Ultra_Cache_Error_History')) {
                    Ultra_Cache_Error_History::record('deactivation', 'cleanup_policy_save_failed', $message,
                        array('action' => 'deactivate', 'stage' => 'policy_save', 'detail' => wp_json_encode(array('requestedPolicy' => $policy, 'storedPolicy' => $stored_policy, 'nativeError' => $policy_failure))));
                }
                // Combine this with any runtime cleanup failure after core updates state.
                self::report_deactivation_issue_after_core($message);
            }

            // Do not call deactivate_plugins() here. Returning lets the current
            // plugins.php request continue into the normal WordPress switch,
            // which re-checks the core nonce and performs the deactivation.
            return;
        }

        $screen_url = add_query_arg(
            array(
                'page' => 'ultracache-deactivation',
                'uc_deactivation_nonce' => wp_create_nonce('ultracache_deactivation_screen'),
            ),
            self_admin_url('admin.php')
        );
        wp_safe_redirect($screen_url);
        exit;
    }

    /**
     * Render the guaranteed server-side cleanup choice before deactivation.
     *
     * @return void
     */
    public function render_plugin_deactivation_page()
    {
        $capability = (function_exists('is_network_admin') && is_network_admin())
            ? 'manage_network_plugins'
            : 'activate_plugins';
        if (!current_user_can($capability) || !current_user_can('deactivate_plugin', ULTRACACHE_BASENAME)) {
            wp_die(esc_html__('Sorry, you are not allowed to deactivate this plugin.', 'ultracache'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen nonce validation.
        $screen_nonce = isset($_GET['uc_deactivation_nonce']) ? sanitize_text_field(wp_unslash($_GET['uc_deactivation_nonce'])) : '';
        if (!wp_verify_nonce($screen_nonce, 'ultracache_deactivation_screen')) {
            wp_die(esc_html__('The UltraCache deactivation request expired. Please return to Plugins and try again.', 'ultracache'));
        }

        $settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
        $current_policy = is_array($settings) && isset($settings['uninstallCleanupPolicy'])
            ? self::sanitize_uninstall_cleanup_policy($settings['uninstallCleanupPolicy'])
            : 'delete_everything';
        $theme = self::get_ultracache_admin_theme_preference();
        $action_url = self_admin_url('plugins.php');
        $cancel_url = self_admin_url('plugins.php');
        ?>
        <div class="ultracache-deactivation-overlay" data-uc-theme="<?php echo esc_attr($theme); ?>" role="presentation">
            <form class="ultracache-deactivation-dialog" method="post" action="<?php echo esc_url($action_url); ?>">
                <h1 id="ultracache-deactivation-title" class="ultracache-deactivation-title"><?php esc_html_e('UltraCache deactivation', 'ultracache'); ?></h1>
                <p id="ultracache-deactivation-intro" class="ultracache-deactivation-intro"><?php esc_html_e('Choose what UltraCache should remove if you delete the plugin after deactivation.', 'ultracache'); ?></p>
                <fieldset class="ultracache-deactivation-options" aria-labelledby="ultracache-deactivation-title" aria-describedby="ultracache-deactivation-intro">
                    <legend class="screen-reader-text"><?php esc_html_e('UltraCache deactivation', 'ultracache'); ?></legend>
                    <?php foreach (self::get_plugin_deactivation_cleanup_options() as $index => $option) : ?>
                        <?php $input_id = 'ultracache-uninstall-policy-' . (int) $index; ?>
                        <label class="ultracache-deactivation-option" for="<?php echo esc_attr($input_id); ?>">
                            <input
                                id="<?php echo esc_attr($input_id); ?>"
                                type="radio"
                                name="policy"
                                value="<?php echo esc_attr($option['value']); ?>"
                                <?php checked($current_policy, $option['value']); ?>
                            />
                            <span class="ultracache-deactivation-option-copy">
                                <span class="ultracache-deactivation-option-label"><?php echo esc_html($option['label']); ?></span>
                                <span class="ultracache-deactivation-option-description"><?php echo esc_html($option['description']); ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>

                <input type="hidden" name="action" value="deactivate" />
                <input type="hidden" name="plugin" value="<?php echo esc_attr(ULTRACACHE_BASENAME); ?>" />
                <input type="hidden" name="ultracache_cleanup_confirmed" value="1" />
                <input type="hidden" name="ultracache_cleanup_nonce" value="<?php echo esc_attr(wp_create_nonce('ultracache_confirm_deactivation')); ?>" />
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('deactivate-plugin_' . ULTRACACHE_BASENAME)); ?>" />

                <div class="ultracache-deactivation-actions">
                    <a class="button ultracache-deactivation-cancel" href="<?php echo esc_url($cancel_url); ?>"><?php esc_html_e('Cancel', 'ultracache'); ?></a>
                    <button type="submit" class="button button-primary ultracache-deactivation-confirm"><?php esc_html_e('Save choice and deactivate', 'ultracache'); ?></button>
                </div>
            </form>
        </div>
        <?php
    }


    public static function is_ultracache_admin_dashboard_request()
    {
        if (!function_exists('is_admin') || !is_admin()) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page detection; no state-changing action is performed.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ('ultracache' === $page) {
            return true;
        }

        if (function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen && 'toplevel_page_ultracache' === (string) $screen->id) {
                return true;
            }
        }

        return false;
    }

    public static function send_ultracache_admin_no_cache_headers()
    {
        if (headers_sent()) {
            return;
        }

        if (function_exists('nocache_headers')) {
            nocache_headers();
        }

        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', true);
        header('Pragma: no-cache', true);
        header('Expires: Wed, 11 Jan 1984 05:00:00 GMT', true);
        header('X-Accel-Expires: 0', true);
        header('Surrogate-Control: no-store', true);
        header('CDN-Cache-Control: no-store', true);
        header('X-LiteSpeed-Cache-Control: no-cache', true);
        header('X-UltraCache-Admin-No-Cache: 1', true);
    }

    public function maybe_mark_ultracache_admin_no_cache()
    {
        if (!self::is_ultracache_admin_dashboard_request()) {
            return;
        }

        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress cache plugins use DONOTCACHEPAGE as the standard no-cache signal.
            define('DONOTCACHEPAGE', true);
        }
    }

    public function maybe_send_ultracache_admin_no_cache_headers()
    {
        if (!self::is_ultracache_admin_dashboard_request()) {
            return;
        }

        $this->maybe_mark_ultracache_admin_no_cache();
        self::send_ultracache_admin_no_cache_headers();
    }

    public static function get_ultracache_admin_theme_preference()
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return 'native';
        }

        $theme = sanitize_key((string) get_user_meta($user_id, 'ultracache_admin_theme', true));
        return 'ultracache' === $theme ? 'ultracache' : 'native';
    }

    public function add_ultracache_admin_theme_body_class($classes)
    {
        if (!self::is_ultracache_admin_dashboard_request()) {
            return $classes;
        }

        $theme = self::get_ultracache_admin_theme_preference();
        return trim((string) $classes . ' ultracache-admin-theme-' . $theme);
    }

    public function render_dashboard()
    {
        $help_label = self::maybe_translate_sprintf(
            'Help for %s',
            (string) ULTRACACHE_VERSION
        );
        $help_aria_label = self::maybe_translate_sprintf(
            'Open help for UltraCache %s',
            (string) ULTRACACHE_VERSION
        );
        $rate_label = __('Rate us!', 'ultracache');
        $rate_aria_label = __('Open UltraCache reviews on WordPress.org', 'ultracache');
        $rate_url = 'https://wordpress.org/support/plugin/ultracache/reviews/#new-post';

        $admin_theme = self::get_ultracache_admin_theme_preference();

        echo '<div id="uc-dashboard" data-uc-theme="' . esc_attr($admin_theme) . '"></div>';
        echo '<a id="ultracache-rate-trigger" class="ultracache-version-badge ultracache-rate-badge" href="' . esc_url($rate_url) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr($rate_aria_label) . '">' . esc_html($rate_label) . '</a>';
        echo '<button type="button" id="ultracache-version-help-trigger" class="ultracache-version-badge" aria-label="' . esc_attr($help_aria_label) . '" aria-haspopup="dialog" aria-expanded="false" aria-controls="uc-version-help-modal">' . esc_html($help_label) . '</button>';
        echo '<div id="ultracache-root" style="display:none"></div>';
        echo '<div id="ultracache-admin-root" style="display:none"></div>';
    }

    public function enqueue_admin_assets($hook)
    {
        if ('toplevel_page_ultracache' !== $hook) {
            return;
        }

        wp_register_style(
            'ultracache-admin-css-tokens',
            ultracache_plugin_url('includes/admin/css/tokens.css'),
            array(),
            ULTRACACHE_VERSION
        );
        wp_register_style(
            'ultracache-admin-css-foundation',
            ultracache_plugin_url('includes/admin/css/foundation.css'),
            array('ultracache-admin-css-tokens'),
            ULTRACACHE_VERSION
        );
        wp_register_style(
            'ultracache-admin-css-components',
            ultracache_plugin_url('includes/admin/css/components.css'),
            array('ultracache-admin-css-foundation'),
            ULTRACACHE_VERSION
        );
        wp_register_style(
            'ultracache-admin-css-sections',
            ultracache_plugin_url('includes/admin/css/sections.css'),
            array('ultracache-admin-css-components'),
            ULTRACACHE_VERSION
        );
        wp_register_style(
            'ultracache-admin-css',
            ultracache_plugin_url('includes/admin/css/themes.css'),
            array('ultracache-admin-css-sections'),
            ULTRACACHE_VERSION
        );
        wp_enqueue_style('ultracache-admin-css');

        $admin_script_manifest = array(
            'ultracache-admin-namespace' => array(
                'path'      => 'includes/admin/js/namespace.js',
                'deps'      => array(),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-core' => array(
                'path'      => 'includes/admin/js/core.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-namespace'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-api' => array(
                'path'      => 'includes/admin/js/api.js',
                'deps'      => array('ultracache-admin-namespace'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-settings' => array(
                'path'      => 'includes/admin/js/settings.js',
                'deps'      => array('wp-i18n', 'ultracache-admin-core'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-dashboard-settings-actions' => array(
                'path'      => 'includes/admin/js/dashboard-settings-actions.js',
                'deps'      => array('wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-settings'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-help' => array(
                'path'      => 'includes/admin/js/help.js',
                'deps'      => array('ultracache-admin-core'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-ui' => array(
                'path'      => 'includes/admin/js/ui.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-theme' => array(
                'path'      => 'includes/admin/js/theme.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-diagnostics' => array(
                'path'      => 'includes/admin/js/diagnostics.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-settings', 'ultracache-admin-help', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-dashboard-sections' => array(
                'path'      => 'includes/admin/js/dashboard-sections.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-dashboard-diagnostics-ui' => array(
                'path'      => 'includes/admin/js/dashboard-diagnostics-ui.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-jobs' => array(
                'path'      => 'includes/admin/js/jobs.js',
                'deps'      => array('ultracache-admin-namespace', 'ultracache-admin-core', 'ultracache-admin-diagnostics'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-warmup' => array(
                'path'      => 'includes/admin/js/warmup.js',
                'deps'      => array('wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-media' => array(
                'path'      => 'includes/admin/js/media.js',
                'deps'      => array('wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-media-replacement' => array(
                'path'      => 'includes/admin/js/media-replacement.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-jobs'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-media-replacement-ui' => array(
                'path'      => 'includes/admin/js/media-replacement-ui.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-media-replacement'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-cache-shared' => array(
                'path'      => 'includes/admin/js/cache-shared.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-varnish-flush-scope' => array(
                'path'      => 'includes/admin/js/varnish-flush-scope.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-varnish' => array(
                'path'      => 'includes/admin/js/varnish.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-ui', 'ultracache-admin-cache-shared', 'ultracache-admin-varnish-flush-scope'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-cache' => array(
                'path'      => 'includes/admin/js/cache.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-help', 'ultracache-admin-ui', 'ultracache-admin-cache-shared', 'ultracache-admin-varnish'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-lifecycle' => array(
                'path'      => 'includes/admin/js/lifecycle.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-error-history'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-critical-css' => array(
                'path' => 'includes/admin/js/critical-css.js',
                'deps' => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module' => false,
            ),
            'ultracache-admin-error-history' => array(
                'path' => 'includes/admin/js/error-history.js',
                'deps' => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-ui'),
                'in_footer' => true,
                'module' => false,
            ),
            'ultracache-admin-dashboard-application' => array(
                'path'      => 'includes/admin/js/dashboard-application.js',
                'deps'      => array('wp-element', 'wp-i18n', 'ultracache-admin-core', 'ultracache-admin-api', 'ultracache-admin-settings', 'ultracache-admin-dashboard-settings-actions', 'ultracache-admin-dashboard-sections', 'ultracache-admin-dashboard-diagnostics-ui', 'ultracache-admin-help', 'ultracache-admin-ui', 'ultracache-admin-theme', 'ultracache-admin-diagnostics', 'ultracache-admin-jobs', 'ultracache-admin-warmup', 'ultracache-admin-media', 'ultracache-admin-media-replacement', 'ultracache-admin-media-replacement-ui', 'ultracache-admin-cache', 'ultracache-admin-lifecycle', 'ultracache-admin-critical-css'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-app' => array(
                'path'      => 'includes/admin/js/app.js',
                'deps'      => array('ultracache-admin-dashboard-application'),
                'in_footer' => true,
                'module'    => false,
            ),
            'ultracache-admin-js' => array(
                'path'      => 'includes/admin-dashboard.js',
                'deps'      => array('ultracache-admin-app'),
                'in_footer' => true,
                'module'    => true,
            ),
        );

        $scanner_debug_settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
        foreach ($admin_script_manifest as $handle => $asset) {
            $asset_version = ULTRACACHE_VERSION;
            // Debug sessions must see updated diagnostics without a release or
            // a browser-wide cache clear. No file stat on the debug-off path.
            if ('ultracache-admin-diagnostics' === $handle && !empty($scanner_debug_settings['openBrowserScannerInNewWindowEnabled'])) {
                $modified = @filemtime(ultracache_plugin_dir($asset['path']));
                if ($modified) { $asset_version .= '-debug-' . $modified; }
            }
            if (in_array($handle, array('ultracache-admin-critical-css', 'ultracache-admin-varnish', 'ultracache-admin-warmup'), true)) {
                $modified = @filemtime(ultracache_plugin_dir($asset['path']));
                if ($modified) { $asset_version .= '-build-' . $modified; }
            }
            wp_register_script(
                $handle,
                ultracache_plugin_url($asset['path']),
                $asset['deps'],
                $asset_version,
                array('in_footer' => $asset['in_footer'])
            );

            if (!empty($asset['module'])) {
                wp_script_add_data($handle, 'type', 'module');
            }

            wp_enqueue_script($handle);
        }

        wp_set_script_translations('ultracache-admin-settings', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-critical-css', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-dashboard-settings-actions', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-dashboard-sections', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-dashboard-diagnostics-ui', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-ui', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-theme', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-diagnostics', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-warmup', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-media', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-media-replacement', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-media-replacement-ui', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-cache', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-lifecycle', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-error-history', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-dashboard-application', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-app', 'ultracache', ultracache_plugin_dir('languages'));
        wp_set_script_translations('ultracache-admin-js', 'ultracache', ultracache_plugin_dir('languages'));

        $settings_for_client = self::get_dashboard_settings_for_client();
        $dashboard_stats = self::get_dashboard_stats_snapshot(60, false);

        // Runtime cache cards are lightweight admin visibility tools, not
        // counter/stat collection. Keep them available on first dashboard load
        // independently of manual object-cache measurements.
        if (empty($dashboard_stats['opcache']) && method_exists(__CLASS__, 'get_opcache_status_summary')) {
            $dashboard_stats['opcache'] = self::get_opcache_status_summary();
        }
        if (empty($dashboard_stats['apcu']) && method_exists(__CLASS__, 'get_apcu_status_summary')) {
            $dashboard_stats['apcu'] = self::get_apcu_status_summary();
        }
        if (empty($dashboard_stats['externalCaches']) && method_exists(__CLASS__, 'get_external_cache_detection')) {
            $dashboard_stats['externalCaches'] = self::get_external_cache_detection(false);
        }

        // Diagnostics remain independent of request counters.
        $dashboard_diagnostics = method_exists(__CLASS__, 'get_dashboard_diagnostics')
            ? self::get_dashboard_diagnostics()
            : (isset($dashboard_stats['diagnostics']) && is_array($dashboard_stats['diagnostics']) ? $dashboard_stats['diagnostics'] : array());

        $media_file_counts = array(
            'total'        => 0,
            'avif'         => 0,
            'webp'         => 0,
            'initialized'  => false,
            'needsRecount' => true,
            'updatedAt'    => 0,
            'recountedAt'  => 0,
        );
        $media = self::get_media_instance();
        if ($media && method_exists($media, 'get_media_file_counts')) {
            $current_counts = $media->get_media_file_counts();
            if (is_array($current_counts)) {
                $media_file_counts = $current_counts;
            }
        }

        $performance_profile = null;
        try {
            $saved_profile_response = Ultra_Cache_Rest_API::get_instance()->get_performance_profile_last();
            $saved_profile_data = $saved_profile_response->get_data();
            if ($saved_profile_response->get_status() >= 400) {
                throw new RuntimeException((string) ($saved_profile_data['message'] ?? __('Could not load the saved speed report.', 'ultracache')));
            }
            $performance_profile = !empty($saved_profile_data['performanceProfile']) ? $saved_profile_data['performanceProfile'] : null;
        } catch (Throwable $error) {
            try {
                Ultra_Cache_Error_History::record('speed_diagnostics', 'saved_profile_load_failed', $error->getMessage(), array('action' => 'dashboard_load'));
            } catch (Throwable $ignored) { /* An optional report cannot stop the dashboard. */ }
        }

        $query_capacity_contract = function_exists('ultracache_multilingual_get_parameter_cache_contract')
            ? ultracache_multilingual_get_parameter_cache_contract() : array();
        if (function_exists('ultracache_wpml_normalize_parameter_cache_contract')) {
            $query_capacity_contract = ultracache_wpml_normalize_parameter_cache_contract($query_capacity_contract);
        }
        $query_capacity_multiplier = !empty($query_capacity_contract['enabled']) && is_array($query_capacity_contract['languages'] ?? null)
            ? max(1, count(array_unique($query_capacity_contract['languages']))) : 1;

        $ultracache_runtime_config = array(
            'restBase'     => esc_url_raw(rest_url('ultracache/v1/')),
            'userId'       => get_current_user_id(),
            'restNonce'    => wp_create_nonce('wp_rest'),
            'restNonceUrl' => esc_url_raw(admin_url('admin-ajax.php?action=rest-nonce')),
            'frontendProbeUrl' => esc_url_raw(home_url('/')),
            'version'      => ULTRACACHE_VERSION,
            'queryCacheCapacity' => array('integerMax' => (string) PHP_INT_MAX, 'languageMultiplier' => $query_capacity_multiplier, 'parameterMode' => !empty($query_capacity_contract['enabled'])),
            'cwpVarnishTemplateUrl' => esc_url_raw(ultracache_plugin_url('resources/varnish/control-web-panel/ultracache-cwp-varnish.tpl')),
            'adminTheme'   => self::get_ultracache_admin_theme_preference(),
            'canManageInfrastructure' => current_user_can('manage_options') && (current_user_can('activate_plugins') || current_user_can('manage_network_plugins')),
            'stats'        => $dashboard_stats,
            'mediaFileCounts' => $media_file_counts,
            'mediaLibraryReplacementStatus' => ($media && method_exists($media, 'get_media_library_replacement_workflow_status')) ? $media->get_media_library_replacement_workflow_status() : array(),
            'settings'     => $settings_for_client,
            'defaults'     => self::get_dashboard_defaults_for_client(),
            'jsDelayDeferRecommendedExclusions' => implode("\n", self::get_broad_wp_dependency_preset_patterns()),
            'avifSupport'  => self::get_media_support_status(),
            'diagnostics'  => $dashboard_diagnostics,
            'performanceProfile' => $performance_profile,
            'crawlScopeSummary' => self::get_crawl_scope_summary(),
            'warmupGeneration' => method_exists(__CLASS__, 'get_warmup_generation') ? self::get_warmup_generation() : 0,
            'publicPaths' => array(
                'admin' => function_exists('ultracache_wordpress_admin_public_path') ? ultracache_wordpress_admin_public_path() : '',
                'includes' => function_exists('ultracache_wordpress_includes_public_path') ? ultracache_wordpress_includes_public_path() : '',
                'uploads' => function_exists('ultracache_uploads_public_path') ? ultracache_uploads_public_path() : '',
                'generatedAssets' => function_exists('ultracache_generated_asset_public_path') ? ultracache_generated_asset_public_path() : '',
                'plugins' => function_exists('ultracache_plugins_public_path') ? ultracache_plugins_public_path() : '',
                'themes' => function_exists('ultracache_themes_public_paths') ? ultracache_themes_public_paths() : array(),
                'woocommerce' => function_exists('ultracache_plugins_public_path') ? ultracache_plugins_public_path('woocommerce') : '',
                'jquery' => function_exists('ultracache_wordpress_includes_public_path') ? ultracache_wordpress_includes_public_path('js/jquery/jquery.min.js') : '',
                'wpUtil' => function_exists('ultracache_wordpress_includes_public_path') ? ultracache_wordpress_includes_public_path('js/wp-util.min.js') : '',
                'apiFetch' => function_exists('ultracache_wordpress_includes_public_path') ? ultracache_wordpress_includes_public_path('js/dist/api-fetch.min.js') : '',
            ),
        );
        $ultracache_runtime_config_json = wp_json_encode($ultracache_runtime_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (false === $ultracache_runtime_config_json) {
            $ultracache_runtime_config_json = '{}';
        }
        wp_add_inline_script('ultracache-admin-namespace', 'window.ultracacheData = ' . $ultracache_runtime_config_json . ';', 'before');
    }

    /**
     * Enqueue styling for the server-rendered deactivation choice screen.
     *
     * @param string $hook Current admin page hook suffix.
     * @return void
     */
    public function enqueue_plugin_deactivation_assets($hook)
    {
        // The deactivation flow is intentionally server-rendered. JavaScript
        // interception on plugins.php is not authoritative because admin DOM
        // markup and third-party event handlers can change independently of
        // WordPress' core deactivation request.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing for stylesheet enqueueing.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ('ultracache-deactivation' !== $page) {
            return;
        }

        wp_register_style(
            'ultracache-plugin-deactivation',
            ultracache_plugin_url('includes/admin/css/plugin-deactivation.css'),
            array(),
            ULTRACACHE_VERSION
        );
        wp_enqueue_style('ultracache-plugin-deactivation');
    }


    public function suppress_conflicting_admin_assets($hook = '')
    {
        $is_ultracache_screen = ('toplevel_page_ultracache' === (string) $hook);

        if (!$is_ultracache_screen && function_exists('get_current_screen')) {
            $screen = get_current_screen();
            $is_ultracache_screen = $screen && 'toplevel_page_ultracache' === (string) $screen->id;
        }

        if (!$is_ultracache_screen) {
            return;
        }

        // Elementor Notes can be enqueued on unrelated admin pages and may
        // throw "React is not defined" when its dependency chain is not
        // present. UltraCache does not use it, so keep the dashboard clean.
        $blocked_handles = array(
            'elementor-notes',
            'elementor-notes-app',
            'elementor-notes-app-initiator',
            'elementor-pro-notes',
            'elementor-pro-notes-app',
            'elementor-pro-notes-app-initiator',
        );

        foreach ($blocked_handles as $handle) {
            wp_dequeue_script($handle);
            wp_deregister_script($handle);
            wp_dequeue_style($handle);
            wp_deregister_style($handle);
        }

        global $wp_scripts, $wp_styles;

        if ($wp_scripts instanceof WP_Scripts) {
            foreach ((array) $wp_scripts->registered as $handle => $script) {
                $src = isset($script->src) ? (string) $script->src : '';
                $src_lc = strtolower($src);

                if (self::is_elementor_notes_asset($src_lc, false)) {
                    wp_dequeue_script($handle);
                    wp_deregister_script($handle);
                }
            }
        }

        if ($wp_styles instanceof WP_Styles) {
            foreach ((array) $wp_styles->registered as $handle => $style) {
                $src = isset($style->src) ? strtolower((string) $style->src) : '';

                if (self::is_elementor_notes_asset($src, true)) {
                    wp_dequeue_style($handle);
                    wp_deregister_style($handle);
                }
            }
        }
    }

    private static function is_elementor_notes_asset($src, $style)
    {
        $path = strtolower((string) wp_parse_url($src, PHP_URL_PATH));
        $names = $style ? array('notes.css', 'notes.min.css') : array('notes.js', 'notes.min.js', 'notes-app-initiator.js', 'notes-app-initiator.min.js');
        if (!in_array(basename($path), $names, true)) { return false; }
        $roots = array(plugins_url('elementor/'), plugins_url('elementor-pro/'));
        foreach (array('ELEMENTOR_URL', 'ELEMENTOR_PRO_URL', 'ELEMENTOR_ASSETS_URL', 'ELEMENTOR_PRO_ASSETS_URL') as $constant) {
            if (defined($constant)) { $roots[] = constant($constant); }
        }
        foreach ($roots as $root) {
            $prefix = trailingslashit(strtolower((string) wp_parse_url($root, PHP_URL_PATH)));
            if ('/' !== $prefix && 0 === strpos($path, $prefix)) { return true; }
        }
        return false;
    }

    public function maybe_fix_revslider_footer_conflict()
    {
        if (!is_admin()) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || 'toplevel_page_ultracache' !== (string) $screen->id) {
            return;
        }

        if (class_exists('RevSliderAdmin')) {
            remove_action('admin_footer', array('RevSliderAdmin', 'add_ajax_footer_functionality'));
        }
    }

    public function register_admin_bar_menu($admin_bar)
    {
        if (!is_admin_bar_showing() || !current_user_can('manage_options')) {
            return;
        }

        $admin_bar->add_node(
            array(
                'id'    => 'ultracache',
                'title' => __('UltraCache', 'ultracache'),
                'href'  => admin_url('admin.php?page=ultracache'),
                'meta'  => array('title' => __('UltraCache', 'ultracache')),
            )
        );

        if (self::current_user_can_purge_all_cache()) {
            $admin_bar->add_node(
                array(
                    'id'     => 'ultracache-purge-all',
                    'parent' => 'ultracache',
                    'title'  => __('Clear All Cache', 'ultracache'),
                    'href'   => wp_nonce_url(add_query_arg('ultracache_action', 'purge_all'), 'ultracache_purge_nonce'),
                )
            );
        }

        if (!is_admin()) {
            $admin_bar->add_node(
                array(
                    'id'     => 'ultracache-purge-page',
                    'parent' => 'ultracache',
                    'title'  => __('Clear This Page', 'ultracache'),
                    'href'   => wp_nonce_url(add_query_arg('ultracache_action', 'purge_page'), 'ultracache_purge_nonce'),
                )
            );
        }
    }


    /**
     * Return the persistent notice state name for one administrator or the
     * activation-wide fallback scope when no authenticated user exists.
     *
     * @param int|null $user_id Optional user ID.
     * @return string
     */
    private static function get_admin_notice_state_name($user_id = null)
    {
        $user_id = null === $user_id && function_exists('get_current_user_id')
            ? (int) get_current_user_id()
            : (int) $user_id;

        if ($user_id > 0) {
            return 'ultracache_state:admin.notice.user.' . $user_id;
        }

        return 'ultracache_state:admin.notice.global';
    }

    /**
     * Persist one bounded delete-on-read admin notice without using transients.
     *
     * @param string   $message_key Internal message key.
     * @param string   $type        Notice type.
     * @param int      $ttl         Logical expiry in seconds.
     * @param int|null $user_id     Optional target user ID.
     * @return bool
     */
    private static function persist_admin_notice($message_key, $type = 'success', $ttl = 60, $user_id = null)
    {
        $message_key = sanitize_key((string) $message_key);
        $type = sanitize_key((string) $type);
        $ttl = max(15, min(DAY_IN_SECONDS, (int) $ttl));
        $allowed_message_keys = array(
            'all_cache_cleared',
            'local_cache_cleared_varnish_incomplete',
            'local_cache_cleared_external_incomplete',
            'current_page_cache_cleared',
            'cache_purge_failed',
            'cache_purge_forbidden',
            'browser_cache_rules_sync_failed',
            'apache_static_rules_sync_failed',
            'litespeed_cache_rules_sync_failed',
        );
        if (!in_array($message_key, $allowed_message_keys, true)) {
            return false;
        }
        if (!in_array($type, array('success', 'warning', 'error', 'info'), true)) {
            $type = 'success';
        }
        if (class_exists('Ultra_Cache_Error_History') && ('error' === $type || in_array($message_key, array('browser_cache_rules_sync_failed', 'apache_static_rules_sync_failed', 'litespeed_cache_rules_sync_failed'), true))) {
            Ultra_Cache_Error_History::record('admin_notice', $message_key, self::resolve_admin_notice_message($message_key), array('action' => $message_key, 'severity' => $type));
        }
        if (!function_exists('ultracache_mutate_state_record')) { return false; }

        $resolved_user_id = null === $user_id && function_exists('get_current_user_id')
            ? (int) get_current_user_id()
            : max(0, (int) $user_id);
        $now = time();
        $payload = array(
            'schemaVersion' => 1,
            'messageKey' => $message_key,
            'type' => $type,
            'userId' => $resolved_user_id,
            'createdAt' => $now,
            'expiresAt' => $now + $ttl,
        );
        $result = ultracache_mutate_state_record(
            self::get_admin_notice_state_name($resolved_user_id),
            static function () use ($payload) {
                return $payload;
            },
            3,
            array()
        );

        return !empty($result['success']);
    }

    /**
     * Translate one known notice key only when the admin notice is rendered.
     *
     * @param string $message_key Internal message key.
     * @return string
     */
    private static function resolve_admin_notice_message($message_key)
    {
        switch (sanitize_key((string) $message_key)) {
            case 'all_cache_cleared':
                return __('UltraCache: local cache cleared.', 'ultracache');
            case 'local_cache_cleared_varnish_incomplete':
                return __('UltraCache: local cache cleared, but Varnish cache was not cleared. See Error History for the cause.', 'ultracache');
            case 'local_cache_cleared_external_incomplete':
                return __('UltraCache: local cache cleared, but one or more external caches were not cleared. See Error History for the cause.', 'ultracache');
            case 'current_page_cache_cleared':
                return __('UltraCache: current page cache cleared.', 'ultracache');
            case 'cache_purge_failed':
                return __('UltraCache: cache could not be cleared. Retry and check the cache status.', 'ultracache');
            case 'cache_purge_forbidden':
                return __('UltraCache: this cache purge requires the same infrastructure permission as the dashboard action.', 'ultracache');
            case 'browser_cache_rules_sync_failed':
                return __('UltraCache: Browser Cache Headers are enabled, but .htaccess could not be updated during activation. Check file permissions or disable Browser Cache Headers.', 'ultracache');
            case 'apache_static_rules_sync_failed':
                return __('UltraCache: Apache Static HTML Delivery is enabled, but .htaccess could not be updated during activation. Check file permissions or disable Apache Static HTML Delivery.', 'ultracache');
            case 'litespeed_cache_rules_sync_failed':
                return __('UltraCache: LiteSpeed HTML Cache is enabled, but .htaccess could not be updated during activation. Check file permissions or disable LiteSpeed HTML Cache.', 'ultracache');
            default:
                return '';
        }
    }

    /**
     * Consume the current administrator notice, preferring user-scoped state
     * over the activation-wide fallback state.
     *
     * @return array<string,mixed>
     */
    private static function consume_admin_notice()
    {
        if (!function_exists('ultracache_get_state_record') || !function_exists('ultracache_delete_state_record')) {
            return array();
        }

        $user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        $state_names = array(self::get_admin_notice_state_name($user_id));
        if ($user_id > 0) {
            $state_names[] = self::get_admin_notice_state_name(0);
        }

        foreach (array_values(array_unique($state_names)) as $state_name) {
            $record = ultracache_get_state_record($state_name);
            $payload = is_array($record['payload'] ?? null) ? $record['payload'] : array();
            if (empty($payload)) {
                continue;
            }

            ultracache_delete_state_record($state_name);
            $expires_at = max(0, (int) ($payload['expiresAt'] ?? 0));
            if ($expires_at > 0 && $expires_at < time()) {
                continue;
            }

            $target_user_id = max(0, (int) ($payload['userId'] ?? 0));
            if ($target_user_id > 0 && $target_user_id !== $user_id) {
                continue;
            }

            return $payload;
        }

        return array();
    }

    public static function current_user_can_purge_all_cache()
    {
        // Clearing the site's configured caches is a normal management action;
        // it does not edit infrastructure settings or install/activate plugins.
        return current_user_can('manage_options');
    }

    public function handle_admin_bar_actions()
    {
        if (empty($_GET['ultracache_action']) || !current_user_can('manage_options')) {
            return;
        }

        if (empty($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'ultracache_purge_nonce')) {
            return;
        }

        $engine = self::get_engine_instance();
        if (!$engine) {
            return;
        }

        $action = sanitize_key(wp_unslash($_GET['ultracache_action']));
        if ('purge_all' === $action && method_exists($engine, 'purge_all')) {
            if (!self::current_user_can_purge_all_cache()) {
                self::persist_admin_notice('cache_purge_forbidden', 'error', 60);
            } else {
                // Use the same complete operation as the dashboard, including
                // selected external caches and their precise failure history.
                $response = Ultra_Cache_Rest_API::get_instance()->purge_all();
                $result = $response->get_data();
                $purged = !empty($result['success']);
                $partial = !empty($result['partial']) && !empty($result['localCacheCleared']);
                self::persist_admin_notice($partial ? 'local_cache_cleared_external_incomplete' : ($purged ? 'all_cache_cleared' : 'cache_purge_failed'), $partial ? 'warning' : ($purged ? 'success' : 'error'), 60);
            }
        } elseif ('purge_page' === $action) {
            $purged = false;
            $url = self::get_current_url_without_plugin_args();
            if ($url) {
                if (method_exists($engine, 'purge_url')) {
                    $purged = (bool) $engine->purge_url($url);
                } elseif (method_exists($engine, 'purge_page_by_url')) {
                    $purged = (bool) $engine->purge_page_by_url($url);
                }

            }
            self::persist_admin_notice($purged ? 'current_page_cache_cleared' : 'cache_purge_failed', $purged ? 'success' : 'error', 60);
        }

        wp_safe_redirect(remove_query_arg(array('ultracache_action', '_wpnonce')));
        exit;
    }

    public function render_admin_notice()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $notice = self::consume_admin_notice();
        if (empty($notice)) {
            return;
        }

        $type = sanitize_key((string) ($notice['type'] ?? 'success'));
        if (!in_array($type, array('success', 'warning', 'error', 'info'), true)) {
            $type = 'success';
        }
        $message = self::resolve_admin_notice_message((string) ($notice['messageKey'] ?? ''));
        if ('' === trim($message)) {
            return;
        }

        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }


    private static function get_current_url_without_plugin_args()
    {
        if (empty($_SERVER['HTTP_HOST']) || empty($_SERVER['REQUEST_URI'])) {
            return '';
        }

        $is_ssl = ultracache_server_flag_enabled('HTTPS')
            || ('443' === ultracache_server_value('SERVER_PORT'));
        $scheme = $is_ssl ? 'https://' : 'http://';
        $raw_host = ultracache_server_value('HTTP_HOST');
        $host = ultracache_get_validated_http_host($raw_host, 'plugin_current_url');
        if ('' === $host) {
            return '';
        }

        $authority = wp_parse_url($scheme . $raw_host);
        $port = is_array($authority) && !empty($authority['port']) ? ':' . (int) $authority['port'] : '';
        $url = $scheme . $host . $port . ultracache_server_value('REQUEST_URI');

        return esc_url_raw(remove_query_arg(array('ultracache_action', '_wpnonce'), $url));
    }

}
