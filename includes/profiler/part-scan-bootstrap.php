<?php
/** Explicit diagnostic source entry. No observer, SQL or callbacks for normal Warm/visits. */
defined('ABSPATH') || exit;
add_action('wp', static function () {
    if ('raw-v1' !== ultracache_server_value('HTTP_X_ULTRACACHE_WARM_SOURCE')
        || !ultracache_is_authenticated_internal_request('warm')) { return; }
    $url = ultracache_get_configured_site_origin() . (string) ultracache_server_value('REQUEST_URI');
    Ultra_Cache_Rest_API::get_instance()->begin_part_scan_observation(
        (string) ultracache_server_value('HTTP_X_ULTRACACHE_PART_SCAN_SAMPLE'),
        (string) ultracache_server_value('HTTP_X_ULTRACACHE_PART_SCAN_TOKEN'), $url);
}, -1000);
