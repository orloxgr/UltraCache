<?php
/** Small independent delivery transforms using the existing rewriters. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Collector_Delivery_Trait
{
    public function process_collected_iframes(array $input)
    {
        $replacements = array(); $assets = array();
        foreach (ultracache_scan_raw_html_tags($input['html'], array('iframe')) as $tag) {
            if ($tag['closing']) { continue; }
            // The WordPress processor needs a complete raw-text element before
            // exposing its opening tag. Only that original opening span changes.
            $updated = $this->apply_lazy_load_third_party_iframes_to_html($tag['raw'] . '</iframe>', $input['url']);
            $updated = substr($updated, 0, -strlen('</iframe>'));
            if ($updated === $tag['raw']) { continue; }
            $replacements[] = array('offset' => $tag['offset'], 'length' => strlen($tag['raw']),
                'sha256' => hash('sha256', $tag['raw']), 'html' => $updated);
        }
        if ($replacements) {
            $asset = ultracache_plugin_dir('assets/js/lazy-third-party-iframes.js');
            if (!is_readable($asset)) { return new WP_Error('collector_iframe_runtime_missing', 'The iframe runtime asset is unavailable.'); }
            $assets[] = $asset;
            $attributes = array('id' => 'ultracache-runtime-iframes',
                'src' => add_query_arg('ver', ULTRACACHE_VERSION, $this->ultracache_frontend_js_asset_url('lazy-third-party-iframes.js')),
                'data-ultracache-runtime' => 'iframes');
            foreach ($this->ultracache_collect_script_tag_spans($input['html']) as $span) {
                $nonce = (string) $this->extract_attribute_from_html_tag($span['open'], 'nonce');
                if ('' !== $nonce) { $attributes['nonce'] = $nonce; break; }
            }
            $helper = wp_get_script_tag($attributes);
            $offset = 0;
            foreach (ultracache_scan_raw_html_tags($input['html'], array('head')) as $tag) {
                if (!$tag['closing']) { $offset = $tag['end']; break; }
            }
            $replacements[] = array('offset' => $offset, 'length' => 0, 'sha256' => hash('sha256', ''), 'html' => $helper);
        }
        return array('groups' => array('iframes' => array('replacements' => $replacements, 'assets' => $assets, 'dependencies' => array())));
    }
}
