<?php
/** Provider relationships required by known frontend integrations. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_WP_Script_Dependency_Contracts_Trait
{
    /** Complete missing provider edges before WordPress prints or UltraCache routes scripts. */
    public static function ultracache_complete_frontend_script_dependencies()
    {
        if (!function_exists('wp_scripts')) { return; }
        $scripts = wp_scripts();
        $providers = array(
            // Elementor Pro handlers read elementorProFrontend at evaluation.
            'pro-elements-handlers' => 'elementor-pro-frontend',
            // HUSKY sections immediately read the before-inline configuration
            // attached to woof_front, even when no section has a selected value.
            'woof_sections_html_items' => 'woof_front',
        );
        foreach ($providers as $handle => $provider) {
            $consumer = $scripts->registered[$handle] ?? null;
            if (!$consumer || empty($scripts->registered[$provider])) { continue; }
            $consumer->deps = array_values(array_unique(array_merge((array) $consumer->deps, array($provider))));
        }
    }
}
