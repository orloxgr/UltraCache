<?php
/** Read-only document metadata from WordPress' HTML parser; never serializes or rewrites the input. */
if (!defined('ABSPATH')) { exit; }

class Ultra_Cache_HTML_Document_Inspector extends WP_HTML_Processor
{
    public function uses_quirks_case_matching()
    {
        return self::QUIRKS_MODE === $this->compat_mode;
    }
}
