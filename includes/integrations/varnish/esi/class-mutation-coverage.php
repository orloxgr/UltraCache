<?php
/** Observe the real selected provider factory; never gate unrelated cache HITs. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Varnish_Mutation_Coverage
{
    /** Called only by the provider's actual factory filter. */
    public static function record_factory($value, $hook, array $callback, $expected_class)
    {
        global $wp_filter;
        $class = is_object($value) ? get_class($value) : $value;
        $seen = false; $later = false;
        foreach (($wp_filter[$hook]->callbacks ?? array()) as $callbacks) {
            foreach ($callbacks as $registered) {
                if ($registered['function'] === $callback) { $seen = true; }
                elseif ($seen) { $later = true; }
            }
        }
        if ($class !== $expected_class || !$seen || $later) {
            if (class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)) {
                Ultra_Cache_Varnish_Backend_Mutations::decline_coverage();
            }
        }
        return $value;
    }
}
