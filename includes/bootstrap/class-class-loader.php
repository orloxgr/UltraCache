<?php
/**
 * Exact-map loader for the primary UltraCache classes.
 *
 * Procedural helpers and trait aggregators keep their explicit load order.
 * This loader defers only standalone plugin-owned classes until first use.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Ultra_Cache_Class_Loader
{
    /** @var bool */
    private static $registered = false;

    /**
     * Register the UltraCache class loader once.
     *
     * @return bool
     */
    public static function register()
    {
        if (self::$registered) {
            return true;
        }

        self::$registered = spl_autoload_register(array(__CLASS__, 'autoload'), true, true);

        return self::$registered;
    }

    /**
     * Load an exact plugin-owned class mapping.
     *
     * @param string $class Class name requested by PHP.
     * @return void
     */
    public static function autoload($class)
    {
        if (!is_string($class) || '' === $class) {
            return;
        }

        $map = self::get_class_map();
        if (!isset($map[$class])) {
            return;
        }

        $file = ULTRACACHE_PATH . $map[$class];
        if (!is_readable($file)) {
            return;
        }

        ultracache_request_profile_checkpoint('dependency_load_start', array('file' => basename($file)));
        require_once $file;
        ultracache_request_profile_checkpoint('dependency_load_end', array('file' => basename($file)));
    }

    /**
     * Return the exact primary-class map.
     *
     * @return array<string,string>
     */
    private static function get_class_map()
    {
        return array(
            'Ultra_Cache_Engine'               => 'includes/class-ultra-cache-engine.php',
            'Ultra_Cache_Storage_Lifecycle'    => 'includes/storage/class-storage-lifecycle.php',
            'Ultra_Cache_SQL_Coordination_Connection' => 'includes/storage/class-sql-coordination-connection.php',
            'Ultra_Cache_Varnish_Private_Intents' => 'includes/integrations/varnish/esi/class-private-intents.php',
            'Ultra_Cache_Varnish_Private_Mutations' => 'includes/integrations/varnish/esi/class-private-mutations.php',
            'Ultra_Cache_Varnish_Private_Intent_Drain' => 'includes/integrations/varnish/esi/class-private-intent-drain.php',
            'Ultra_Cache_Varnish_Mutation_Wire' => 'includes/integrations/varnish/esi/class-mutation-wire.php',
            'Ultra_Cache_Varnish_Backend_Mutations' => 'includes/integrations/varnish/esi/class-backend-mutations.php',
            'Ultra_Cache_Varnish_Mutation_Coverage' => 'includes/integrations/varnish/esi/class-mutation-coverage.php',
            'Ultra_Cache_Varnish_Private_Reuse_Recipe' => 'includes/integrations/varnish/esi/class-private-reuse-recipe.php',
            'Ultra_Cache_Varnish_Private_Reuse_Finalization' => 'includes/integrations/varnish/esi/class-private-reuse-finalization.php',
            'Ultra_Cache_WordPress_Session_Mutations' => 'includes/integrations/varnish/esi/class-wordpress-session-mutations.php',
            'Ultra_Cache_WordPress_Comment_State' => 'includes/integrations/varnish/esi/class-wordpress-comment-state.php',
            'Ultra_Cache_WordPress_Comment_Mutations' => 'includes/integrations/varnish/esi/class-wordpress-comment-mutations.php',
            'Ultra_Cache_WordPress_Comment_Query_State' => 'includes/integrations/varnish/esi/class-wordpress-comment-query-state.php',
            'Ultra_Cache_YITH_Wishlist_Mutations' => 'includes/integrations/varnish/esi/class-yith-wishlist-mutations.php',
            'Ultra_Cache_WooCommerce_Tracked_Session' => 'includes/integrations/woocommerce/class-woocommerce-tracked-session.php',
            'Ultra_Cache_WooCommerce_Product_Mutations' => 'includes/integrations/woocommerce/class-woocommerce-product-mutations.php',
            'Ultra_Cache_Cookie_Policy_Control' => 'includes/class-cookie-policy-control.php',
            'Ultra_Cache_Cookie_Policy_Editor' => 'includes/class-cookie-policy-editor.php',
            'Ultra_Cache_Media_Converter'      => 'includes/class-media-converter.php',
            'Ultra_Cache_Object_Cache_Manager' => 'includes/class-object-cache-manager.php',
            'Ultra_Cache_Rest_API'             => 'includes/class-rest-api.php',
            'Ultra_Cache_Critical_CSS'         => 'includes/class-critical-css.php',
            'Ultra_Cache_Error_History'        => 'includes/class-error-history.php',
            'Ultra_Cache_Frontend_Error_Reporter' => 'includes/class-frontend-error-reporter.php',
            'Ultra_Cache_Runtime_Font_CSS'      => 'includes/class-runtime-font-css.php',
            'Ultra_Cache_WP_CLI'               => 'includes/class-wp-cli.php',
        );
    }
}
