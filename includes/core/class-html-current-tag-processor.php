<?php
/** Native HTML cursor with access to the current opening tag's source bytes. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/html-tag-scanner-functions.php';

class Ultra_Cache_HTML_Current_Tag_Processor extends WP_HTML_Tag_Processor
{
    public function current_tag_markup()
    {
        // Flush earlier edits before taking the native cursor's byte span.
        $html = $this->get_updated_html();
        if (!$this->set_bookmark('ultracache-current-tag')) { return ''; }
        $span = $this->bookmarks['ultracache-current-tag'];
        $this->release_bookmark('ultracache-current-tag');
        // A native SCRIPT token also includes its raw text and closing tag.
        // The native cursor already established this token's lexical context.
        // Scan its own span instead of reparsing the preceding document.
        $markup = substr($html, $span->start, $span->length);
        $tags = ultracache_scan_raw_html_tags($markup, array(), 0, null, 1);
        return $tags ? $tags[0]['raw'] : '';
    }
}
