<?php
/** Included in comments_template() scope, retaining the theme's native locals. */
if (!defined('ABSPATH')) { exit; }
$ultracache_comments_frame = Ultra_Cache_ESI_Comments::take_template();
if (is_array($ultracache_comments_frame)) {
    // This file executes in Core's comments_template() scope. Retain the
    // actual caller argument, even when its comments_by_type result is empty.
    // Result visibility must not change the shared fragment descriptor.
    $ultracache_comments_frame['context']['separate'] = (bool) ($separate_comments ?? false);
    $ultracache_comments_markup = Ultra_Cache_ESI_Comments::markup($ultracache_comments_frame);
    if (is_string($ultracache_comments_markup)) { echo $ultracache_comments_markup; }
    else { require $ultracache_comments_frame['template']; }
}
