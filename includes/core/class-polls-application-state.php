<?php
/** Native WP-Polls output depends on voting state, not only cookie names. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Polls_Application_State
{
    private static $rendered = false;

    public static function observe_render()
    {
        self::$rendered = true;
    }

    public static function private_reason()
    {
        if (!self::$rendered || is_admin() || wp_doing_ajax() || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST)) { return ''; }
        return 'wp-polls-native-voting-state';
    }
}

// Observe the provider's actual vote/results rendering, including widgets and
// template calls. Preserve its markup, actions, issuers and native Ajax replies.
add_action('wp_polls_display_pollvote', array('Ultra_Cache_Polls_Application_State', 'observe_render'));
add_action('wp_polls_display_pollresult', array('Ultra_Cache_Polls_Application_State', 'observe_render'));
