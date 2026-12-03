<?php
/**
 * Plugin Name: UltraCache - Cache and Speed Optimization
 * Plugin URI: https://github.com/orloxgr/ultracache
 * Description: WordPress page cache, object cache, media optimization, Varnish purge tools, warm-up, and performance diagnostics.
 * Version: 3.13.18
 * Author: Byron Iniotakis
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ultracache
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('ULTRACACHE_VERSION')) {
    define('ULTRACACHE_VERSION', '3.13.18');
}
if (!defined('ULTRACACHE_FILE')) {
    define('ULTRACACHE_FILE', __FILE__);
}
if (!defined('ULTRACACHE_BASENAME')) {
    define('ULTRACACHE_BASENAME', plugin_basename(__FILE__));
}
if (!defined('ULTRACACHE_PATH')) {
    define('ULTRACACHE_PATH', plugin_dir_path(__FILE__));
}
if (!defined('ULTRACACHE_URL')) {
    $ultracache_plugin_url = plugin_dir_url(__FILE__);
    $ultracache_public_scheme = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_SCHEME));
    if (in_array($ultracache_public_scheme, array('http', 'https'), true)) {
        $ultracache_plugin_url = set_url_scheme($ultracache_plugin_url, $ultracache_public_scheme);
    }
    define('ULTRACACHE_URL', $ultracache_plugin_url);
    unset($ultracache_plugin_url, $ultracache_public_scheme);
}

require_once ULTRACACHE_PATH . 'includes/core/functions.php';
require_once ULTRACACHE_PATH . 'includes/core/lifecycle-contract.php';
require_once ULTRACACHE_PATH . 'includes/core/html-cache-functions.php';
require_once ULTRACACHE_PATH . 'includes/core/srcset-functions.php';
if (isset($_GET['ultracache_part_measure'])) {
    require_once ULTRACACHE_PATH . 'includes/profiler/class-part-delivery-preview.php';
}
require_once ULTRACACHE_PATH . 'includes/integrations/varnish/esi/functions.php';
require_once ULTRACACHE_PATH . 'includes/integrations/varnish/esi/class-varnish-delivery.php';
require_once ULTRACACHE_PATH . 'includes/integrations/varnish/esi/class-public-selection.php';
require_once ULTRACACHE_PATH . 'includes/integrations/varnish/esi/class-guest-publication.php';
require_once ULTRACACHE_PATH . 'includes/integrations/litespeed/esi/functions.php';
require_once ULTRACACHE_PATH . 'includes/core/class-esi-nonces.php';
require_once ULTRACACHE_PATH . 'includes/core/class-esi-widgets.php';
require_once ULTRACACHE_PATH . 'includes/core/class-esi-wordpress-parts.php';
if (isset($_SERVER['HTTP_X_ULTRACACHE_PART_SCAN_SAMPLE'])
    && is_string($_SERVER['HTTP_X_ULTRACACHE_PART_SCAN_SAMPLE'])
    && preg_match('/\Apt[0-9]+_[a-f0-9]{40}\z/D', $_SERVER['HTTP_X_ULTRACACHE_PART_SCAN_SAMPLE'])) {
    require_once ULTRACACHE_PATH . 'includes/profiler/part-scan-bootstrap.php';
}
require_once ULTRACACHE_PATH . 'includes/core/class-esi-comments.php';
require_once ULTRACACHE_PATH . 'includes/core/class-esi-yith-wishlist.php';
require_once ULTRACACHE_PATH . 'includes/core/class-esi-user-switching.php';
require_once ULTRACACHE_PATH . 'includes/core/class-public-variants.php';
require_once ULTRACACHE_PATH . 'includes/core/class-esi-wcml.php';
require_once ULTRACACHE_PATH . 'includes/core/class-polls-application-state.php';
require_once ULTRACACHE_PATH . 'includes/integrations/woocommerce/class-woocommerce-application-state.php';
require_once ULTRACACHE_PATH . 'includes/integrations/woocommerce/functions.php';
require_once ULTRACACHE_PATH . 'includes/bootstrap/class-class-loader.php';
Ultra_Cache_Class_Loader::register();
if (!defined('ULTRACACHE_SETTINGS_KEY')) {
    define('ULTRACACHE_SETTINGS_KEY', 'ultracache_settings');
}
require_once ULTRACACHE_PATH . 'includes/integrations/varnish/esi/class-public-selection-registration.php';
if (!defined('ULTRACACHE_CRON_WARM_STATE_KEY')) {
    define('ULTRACACHE_CRON_WARM_STATE_KEY', 'ultracache_cron_warm_state');
}
if (!defined('ULTRACACHE_CRON_WARM_LOCK_KEY')) {
    define('ULTRACACHE_CRON_WARM_LOCK_KEY', 'ultracache_cron_warm_lock');
}
if (!defined('ULTRACACHE_MANUAL_WARM_STATE_KEY')) {
    define('ULTRACACHE_MANUAL_WARM_STATE_KEY', 'ultracache_manual_warm_state');
}
if (!defined('ULTRACACHE_CRAWL_SCOPE_SUMMARY_KEY')) {
    define('ULTRACACHE_CRAWL_SCOPE_SUMMARY_KEY', 'ultracache_crawl_scope_summary');
}
if (!defined('ULTRACACHE_WP_CACHE_MANAGED_KEY')) {
    define('ULTRACACHE_WP_CACHE_MANAGED_KEY', 'ultracache_wp_cache_managed');
}
if (!defined('ULTRACACHE_CACHE_DIR')) {
    define('ULTRACACHE_CACHE_DIR', ultracache_content_cache_storage_dir());
}
if (!defined('ULTRACACHE_OPTIMIZED_IMAGES_DIR')) {
    define('ULTRACACHE_OPTIMIZED_IMAGES_DIR', ultracache_optimized_images_storage_dir());
}
if (!defined('ULTRACACHE_OPTIMIZED_IMAGES_URL')) {
    define('ULTRACACHE_OPTIMIZED_IMAGES_URL', ultracache_optimized_images_storage_url_path());
}
if (!defined('ULTRACACHE_AVIF_DIR')) {
    define('ULTRACACHE_AVIF_DIR', ultracache_optimized_images_storage_dir('avif'));
}
if (!defined('ULTRACACHE_AVIF_URL')) {
    define('ULTRACACHE_AVIF_URL', ultracache_optimized_images_storage_url_path('avif'));
}
if (!defined('ULTRACACHE_WEBP_DIR')) {
    define('ULTRACACHE_WEBP_DIR', ultracache_optimized_images_storage_dir('webp'));
}
if (!defined('ULTRACACHE_WEBP_URL')) {
    define('ULTRACACHE_WEBP_URL', ultracache_optimized_images_storage_url_path('webp'));
}
if (!defined('ULTRACACHE_OBJECT_CACHE_DIR')) {
    define('ULTRACACHE_OBJECT_CACHE_DIR', ultracache_object_cache_storage_dir());
}


require_once ULTRACACHE_PATH . 'includes/bootstrap/class-ultra-cache-wp-definition.php';

function ultracache_ultracache()
{
    if ('' === Ultra_Cache_Storage_Lifecycle::current_hint() && !did_action('plugins_loaded')) {
        // Core has not loaded pluggable functions while including active plugins.
        // Only the first storage initialization is deferred; normal boot is unchanged.
        static $scheduled = false;
        if (!$scheduled) { add_action('plugins_loaded', 'ultracache_ultracache', -PHP_INT_MAX); $scheduled = true; }
        return null;
    }
    $storage = Ultra_Cache_WP::ensure_sql_storage_revision();
    if (is_wp_error($storage)) {
        add_action('admin_notices', static function () use ($storage) {
            if (current_user_can('manage_options')) { echo '<div class="notice notice-error"><p>' . esc_html('UltraCache SQL storage initialization needs attention: ' . $storage->get_error_message()) . '</p></div>'; }
        });
        return null;
    }
    if (!defined('ULTRACACHE_STORAGE_INCARNATION')) { define('ULTRACACHE_STORAGE_INCARNATION', $storage); }
    return Ultra_Cache_WP::instance();
}

register_activation_hook(__FILE__, array('Ultra_Cache_WP', 'activate'));
register_deactivation_hook(__FILE__, array('Ultra_Cache_WP', 'deactivate'));
ultracache_ultracache();
// Ordinary requests do not load the private session observer or its SQL store.
if (isset($_SERVER['HTTP_X_ULTRACACHE_SESSION_SOURCE'])) {
    require_once ULTRACACHE_PATH . 'includes/session/class-php-session-source.php';
    Ultra_Cache_PHP_Session_Source::bootstrap();
}
