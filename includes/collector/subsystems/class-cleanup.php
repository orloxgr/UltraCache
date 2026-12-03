<?php
/** Selected resource removal, using captured native dependency registries. */
if (!defined('ABSPATH')) { exit; }
require_once dirname(__DIR__) . '/class-html-replacements.php';

trait Ultra_Cache_Collector_Cleanup_Trait
{
    public function process_collected_cleanup(array $input)
    {
        $previous_scripts = $GLOBALS['wp_scripts'] ?? null;
        $previous_styles = $GLOBALS['wp_styles'] ?? null;
        $GLOBALS['wp_scripts'] = $this->collector_asset_registry('WP_Scripts', $input['scripts']);
        $GLOBALS['wp_styles'] = $this->collector_asset_registry('WP_Styles', $input['styles']);
        try {
            $selected = isset($input['subsystems']) ? in_array('cleanup', $input['subsystems'], true) : null;
            $result = Ultra_Cache_HTML_Replacements::capture($input['html'],
                fn($html) => $this->apply_asset_chain_cleanup_to_html($html, $input['settings'], $selected));
            return array('groups' => array('asset-cleanup' => array(
                'replacements' => $result['replacements'], 'assets' => array(), 'dependencies' => array())));
        } finally {
            $GLOBALS['wp_scripts'] = $previous_scripts;
            $GLOBALS['wp_styles'] = $previous_styles;
        }
    }
}
