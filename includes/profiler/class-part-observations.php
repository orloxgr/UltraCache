<?php
/** Request-local natural render observations, activated only by an authenticated explicit scan. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Part_Observations
{
    private static $active = false;
    private static $source_request = false;
    private static $rows = array();
    private static $counts = array();
    private static $restore = array();
    private static $writer;
    private static $pending = array();
    private static $echoes = array();
    private static $active_components = array();
    private static $mini_cart_frames = array();

    public static function active() { return self::$active; }
    /** Verified for the whole request, including Core's later output-buffer flush. */
    public static function source_request() { return self::$source_request; }

    /** Never invokes a callback: instrument the registered callbacks used by the actual page. */
    public static function begin(callable $writer)
    {
        if (self::$active) { return false; }
        self::$active = true; self::$source_request = true; self::$writer = $writer;
        self::$rows = self::$counts = self::$pending = self::$echoes = array();
        global $shortcode_tags, $wp_registered_widgets;
        foreach ((array) $shortcode_tags as $name => $callback) {
            if (!is_callable($callback)) { continue; }
            $wrapped = self::wrapper('shortcode', (string) $name, $callback);
            $shortcode_tags[$name] = $wrapped;
            self::$restore[] = static function () use ($name, $callback, $wrapped) {
                global $shortcode_tags;
                if (($shortcode_tags[$name] ?? null) === $wrapped) { $shortcode_tags[$name] = $callback; }
            };
        }
        add_filter('do_shortcode_tag', array(__CLASS__, 'shortcode_output'), PHP_INT_MAX, 2);
        // The existing classic mini-cart adapter also supports direct theme
        // calls. Observe its natural hooks without running an extra renderer.
        add_action('woocommerce_before_mini_cart', array(__CLASS__, 'begin_mini_cart'), PHP_INT_MIN);
        add_action('woocommerce_after_mini_cart', array(__CLASS__, 'end_mini_cart'), PHP_INT_MAX);
        foreach ((array) $wp_registered_widgets as $id => $widget) {
            $callback = $widget['callback'] ?? null;
            if (!is_array($callback) || !($callback[0] instanceof WP_Widget) || !is_callable($callback)) { continue; }
            $wrapped = self::wrapper('widget', get_class($callback[0]), $callback, (string) $id);
            $wp_registered_widgets[$id]['callback'] = $wrapped;
            self::$restore[] = static function () use ($id, $callback, $wrapped) {
                global $wp_registered_widgets;
                if (($wp_registered_widgets[$id]['callback'] ?? null) === $wrapped) { $wp_registered_widgets[$id]['callback'] = $callback; }
            };
        }
        if (class_exists('WP_Block_Type_Registry')) {
            foreach (WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
                $callback = $type->render_callback;
                if (!is_callable($callback)) { continue; }
                $wrapped = self::wrapper('block', (string) $name, $callback);
                $type->render_callback = $wrapped;
                add_filter('render_block_' . $name, array(__CLASS__, 'block_output'), PHP_INT_MAX, 2);
                self::$restore[] = static function () use ($type, $callback, $wrapped, $name) {
                    if ($type->render_callback === $wrapped) { $type->render_callback = $callback; }
                    remove_filter('render_block_' . $name, array(__CLASS__, 'block_output'), PHP_INT_MAX);
                };
            }
        }
        // Finish while WordPress/SQL are available, before Core flushes buffers.
        add_action('shutdown', array(__CLASS__, 'finish'), 0);
        return true;
    }

    private static function wrapper($kind, $name, $callback, $native_id = '')
    {
        return static function (...$args) use ($kind, $name, $callback, $native_id) {
            if (!self::$active) { return call_user_func_array($callback, $args); }
            $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
            $id = $registry->native_part_component($kind, $name) ?: 'wordpress-' . $kind . '-' . hash('sha256', $name);
            $ordinal = self::$counts[$id] ?? 0; self::$counts[$id] = $ordinal + 1;
            $key = $id . ':' . $ordinal;
            $level = ob_get_level(); $echoed = ''; $started = hrtime(true); $failure = null;
            ob_start(static function ($chunk) use (&$echoed) { $echoed .= $chunk; return $chunk; });
            $returned = null;
            self::$active_components[$id] = (self::$active_components[$id] ?? 0) + 1;
            try { $returned = call_user_func_array($callback, $args); }
            catch (Throwable $error) { $failure = get_class($error); throw $error; }
            finally {
                $elapsed = max(0, (hrtime(true) - $started) / 1000000);
                --self::$active_components[$id];
                $complete = ob_get_level() === $level + 1;
                // Do not close another provider's buffers or replace its errors.
                if ($complete) { ob_end_flush(); }
                $html = $complete ? $echoed . (is_string($returned) || is_numeric($returned) ? (string) $returned : '') : null;
                self::$rows[$key] = array('component' => $id, 'kind' => $kind, 'name' => $name, 'appearance' => $ordinal + 1,
                    'nativeId' => $native_id, 'renderMs' => round($elapsed, 3), 'bytes' => is_string($html) ? strlen($html) : null,
                    'html' => $html, 'boundary' => 'native-callback', 'complete' => $complete && null === $failure,
                    'error' => $failure ?: ($complete ? null : 'output-buffer-changed'));
                self::$echoes[$key] = $echoed;
                if ($kind !== 'widget') { self::$pending[$kind . ':' . $name][] = $key; }
            }
            return $returned;
        };
    }

    public static function begin_mini_cart()
    {
        $id = 'woocommerce-mini-cart';
        if (!self::$active || !empty(self::$active_components[$id]) || !Ultra_Cache_Varnish_ESI_Registry::instance()->get($id)) {
            self::$mini_cart_frames[] = null; return;
        }
        $ordinal = self::$counts[$id] ?? 0; self::$counts[$id] = $ordinal + 1;
        $key = $id . ':' . $ordinal;
        self::$rows[$key] = array('component' => $id, 'kind' => 'native-hooks', 'name' => 'woocommerce_mini_cart',
            'appearance' => $ordinal + 1, 'nativeId' => '', 'renderMs' => null, 'bytes' => null, 'html' => null,
            'boundary' => 'woocommerce-mini-cart-hooks', 'complete' => false, 'error' => 'render-boundary-not-completed');
        self::$mini_cart_frames[] = array('key' => $key, 'level' => ob_get_level(), 'started' => hrtime(true));
        ob_start();
    }

    public static function end_mini_cart()
    {
        $frame = array_pop(self::$mini_cart_frames);
        if (!$frame || !self::$active) { return; }
        $complete = ob_get_level() === $frame['level'] + 1;
        $html = $complete ? ob_get_contents() : null;
        if ($complete) { ob_end_flush(); }
        self::$rows[$frame['key']] = array_merge(self::$rows[$frame['key']], array(
            'renderMs' => round(max(0, (hrtime(true) - $frame['started']) / 1000000), 3),
            'html' => $html, 'bytes' => is_string($html) ? strlen($html) : null, 'complete' => $complete,
            'error' => $complete ? null : 'output-buffer-changed'));
    }

    public static function shortcode_output($output, $name) { return self::final_output('shortcode', $name, $output); }
    public static function block_output($output, $block) { return self::final_output('block', $block['blockName'] ?? '', $output); }
    private static function final_output($kind, $name, $output)
    {
        $pending = $kind . ':' . $name;
        if (self::$active && !empty(self::$pending[$pending])) {
            $key = array_pop(self::$pending[$pending]);
            if (self::$rows[$key]['complete'] && is_string($output)) {
                self::$rows[$key]['html'] = self::$echoes[$key] . $output;
                self::$rows[$key]['bytes'] = strlen(self::$rows[$key]['html']);
                self::$rows[$key]['boundary'] = 'native-output-filter';
            }
        }
        return $output;
    }

    public static function finish()
    {
        if (!self::$active) { return; }
        self::$active = false;
        remove_filter('do_shortcode_tag', array(__CLASS__, 'shortcode_output'), PHP_INT_MAX);
        remove_action('woocommerce_before_mini_cart', array(__CLASS__, 'begin_mini_cart'), PHP_INT_MIN);
        remove_action('woocommerce_after_mini_cart', array(__CLASS__, 'end_mini_cart'), PHP_INT_MAX);
        foreach (self::$restore as $restore) { $restore(); }
        self::$restore = array();
        $settings = Ultra_Cache_WP::get_settings();
        $values = ultracache_page_cache_public_cookie_values((array) ($settings['cookie_policy_rules'] ?? array()),
            (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
        $observed = array_fill_keys(array_column(self::$rows, 'component'), true);
        // Frontend registrations can differ from the planning/admin request.
        // Retain the actual source declaration for every observed selectable
        // component; this is diagnostic evidence, not an operational inventory.
        $catalogue = array_values(array_filter(Ultra_Cache_Varnish_ESI_Registry::instance()->get_component_summaries(),
            static fn($component) => isset($observed[$component['id']])));
        $result = array('version' => 1, 'parts' => array_values(self::$rows),
            'catalogue' => $catalogue,
            'publicContext' => is_array($values) ? hash('sha256', wp_json_encode($values)) : null,
            'loginContext' => is_user_logged_in() ? 'logged-in' : 'anonymous',
            'userId' => get_current_user_id(),
            'cache' => array('varnish' => 'BYPASS-DIAGNOSTIC', 'fragment' => 'NOT-USED'),
            'boundary' => 'native-callback', 'inclusiveTimings' => true);
        try { call_user_func(self::$writer, $result); }
        catch (Throwable $error) { do_action('ultracache_part_scan_capture_error', $error); }
    }
}
