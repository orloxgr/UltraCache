<?php
/**
 * WooCommerce classic mini-cart integration for private Varnish ESI fragments.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-woocommerce-blocks-esi-trait.php';

trait Ultra_Cache_Engine_WooCommerce_Varnish_ESI_Trait
{
    use Ultra_Cache_Engine_WooCommerce_Blocks_ESI_Trait;
    /** @var bool */
    private $woocommerce_varnish_esi_mini_cart_rendered = false;

    /** A real semantic template render was replaced by its signed fragment. */
    private $woocommerce_varnish_esi_semantic_mini_cart_present = false;

    /** @var bool */
    private $woocommerce_varnish_esi_fragment_registered = false;

    /** @var array<int,array<string,mixed>> */
    private $woocommerce_varnish_esi_template_stack = array();

    /** @var array<int,string> */
    private $woocommerce_varnish_esi_auto_marker_stack = array();

    /** @var array<string,array<string,string>> */
    private $woocommerce_varnish_esi_auto_marker_contexts = array();

    /** @var array<string,string> */
    private $woocommerce_varnish_esi_secondary_fragment_snapshot = array();

    /** Successfully retained secondary-fragment diagnostics in this request. */
    private $woocommerce_varnish_esi_secondary_fragment_errors = array();

    /** @var bool */
    private $woocommerce_varnish_esi_secondary_fragments_collected = false;

    /** @var int */
    private $woocommerce_varnish_esi_fragment_render_depth = 0;

    /** @var bool */
    private $woocommerce_varnish_esi_runtime_enabled = false;

    /**
     * Register WooCommerce ESI hooks.
     *
     * @return void
     */
    private function register_woocommerce_varnish_esi_hooks()
    {
        $this->register_woocommerce_blocks_esi_hooks();
        add_action('init', array($this, 'register_woocommerce_varnish_esi_mini_cart_fragment'), 20);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_woocommerce_fragment_event_runtime'), -992);
        add_action('wp_enqueue_scripts', array($this, 'prepare_woocommerce_async_cart_polling_handoff'), PHP_INT_MAX);
        add_filter('wc_facebook_pixel_id', array($this, 'filter_varnish_esi_facebook_pixel_id'));
        add_filter('pre_http_request', array($this, 'filter_woocommerce_fragment_pixel_metadata_request'), 0, 3);
        add_filter('ultracache_esi_private_transport_cookie_names', array($this, 'filter_woocommerce_varnish_esi_transport_cookie_names'), 20);
        add_filter('ultracache_esi_private_transport_cookie_prefixes', array($this, 'filter_woocommerce_varnish_esi_transport_cookie_prefixes'), 20);
        add_filter('ultracache_esi_private_definition_transport_declared', array($this, 'filter_woocommerce_varnish_esi_transport_declaration'), 20, 2);
        add_filter('woocommerce_add_to_cart_fragments', array($this, 'filter_woocommerce_varnish_esi_mini_cart_fragments'), PHP_INT_MAX);
        add_action('woocommerce_before_template_part', array($this, 'track_woocommerce_varnish_esi_template_start'), PHP_INT_MIN, 4);
        add_action('woocommerce_after_template_part', array($this, 'track_woocommerce_varnish_esi_template_end'), PHP_INT_MAX, 4);
        add_action('woocommerce_before_mini_cart', array($this, 'mark_woocommerce_varnish_esi_auto_mini_cart_start'), PHP_INT_MIN);
        add_action('woocommerce_after_mini_cart', array($this, 'mark_woocommerce_varnish_esi_auto_mini_cart_end'), PHP_INT_MAX);
        add_action('wp_footer', array($this, 'collect_woocommerce_varnish_esi_secondary_fragments'), 0);
        add_action('wp_footer', array($this, 'ensure_woocommerce_varnish_esi_mini_cart_runtime'), 1);
        add_action('wp_print_footer_scripts', array($this, 'collect_woocommerce_varnish_esi_secondary_fragments'), PHP_INT_MIN);
        add_action('wp_print_footer_scripts', array($this, 'ensure_woocommerce_varnish_esi_mini_cart_runtime'), 0);
    }

    /** A fragment endpoint does not render a document's advertising pixel. */
    public function filter_varnish_esi_facebook_pixel_id($pixel_id)
    {
        // Meta initializes its pixel at init, before WordPress resolves query
        // variables. Its AAM settings HTTP request is unrelated to rendering
        // fragments. Use the provider's public filter, without changing saved
        // settings, HTTP results, catalog synchronization or cart/session hooks.
        // Endpoint intent is sufficient here: no private data is granted and
        // the ESI endpoint retains all token/scope/transport validation. Invalid
        // fragment requests do not need a pixel either.
        return '' !== trim(ultracache_query_value('ultracache_esi')) ? '' : $pixel_id;
    }

    /** A JSON cart refresh does not emit the pixel's document initialization. */
    public function filter_woocommerce_fragment_pixel_metadata_request($response, $args, $url)
    {
        // Keep Meta's pixel and fragment/event hooks enabled. Its automatic
        // matching configuration is used for document init and order billing,
        // neither of which runs in Woo's get_refreshed_fragments response.
        // Returning an actual omission error avoids a fake HTTP/cache success;
        // the provider handles unavailable AAM independently of cart fragments.
        if (false !== $response || 'get_refreshed_fragments' !== ultracache_query_value('wc-ajax')
            || !is_string($url) || !preg_match('~\Ahttps://connect\.facebook\.net/signals/config/json/[0-9]+\z~D', $url)) {
            return $response;
        }
        return new WP_Error('ultracache_cart_fragment_unused_metadata', __('Automatic matching metadata is not needed to deliver cart fragments.', 'ultracache'));
    }

    /**
     * Whether WooCommerce classic cart APIs are available.
     *
     * @return bool
     */
    private function is_woocommerce_varnish_esi_adapter_available()
    {
        return function_exists('WC')
            && function_exists('woocommerce_mini_cart')
            && (class_exists('WooCommerce') || defined('WC_VERSION'));
    }

    /**
     * Return the stable fragment ID.
     *
     * @return string
     */
    private function get_woocommerce_varnish_esi_mini_cart_fragment_id()
    {
        return 'woocommerce-mini-cart';
    }

    /**
     * Register the private classic mini-cart fragment and shortcode.
     *
     * @return void
     */
    public function register_woocommerce_varnish_esi_mini_cart_fragment()
    {
        if (!$this->is_woocommerce_varnish_esi_adapter_available()) {
            return;
        }

        add_shortcode('ultracache_esi_mini_cart', array($this, 'shortcode_woocommerce_varnish_esi_mini_cart'));
        add_shortcode('ultracache_varnish_esi_mini_cart', array($this, 'shortcode_woocommerce_varnish_esi_mini_cart'));

        if ($this->woocommerce_varnish_esi_fragment_registered || !function_exists('ultracache_register_varnish_esi_fragment')) {
            return;
        }

        $result = ultracache_register_varnish_esi_fragment(
            $this->get_woocommerce_varnish_esi_mini_cart_fragment_id(),
            array(
                'label' => __('WooCommerce classic mini-cart', 'ultracache'),
                'delivery_modes' => array('native', 'esi', 'ajax'),
                'native_parts' => array('widget' => array('WC_Widget_Cart'),
                    'shortcode' => array('ultracache_esi_mini_cart', 'ultracache_varnish_esi_mini_cart')),
                'scope'                   => 'private',
                'guest_public'            => true,
                'ttl'                     => Ultra_Cache_WooCommerce_Application_State::cache_ttl(),
                'cache_claim'             => array('Ultra_Cache_WooCommerce_Application_State', 'cache_claim'),
                'cookie_names'            => array(
                    'woocommerce_items_in_cart',
                    'woocommerce_cart_hash',
                ),
                'cookie_prefixes'         => array('wp_woocommerce_session_'),
                'renderer'                => array($this, 'render_woocommerce_varnish_esi_mini_cart_fragment'),
                'fallback'                => $this->get_woocommerce_varnish_esi_mini_cart_fallback(),
                'context_keys'            => array('mode', 'template', 'path', 'args', 'selector'),
                'needs_main_query'         => false,
            )
        );

        if (true === $result) {
            $this->woocommerce_varnish_esi_fragment_registered = true;
            return;
        }

        if (is_wp_error($result)) {
            do_action('ultracache_woocommerce_esi_registration_error', $result);
        }
    }

    /**
     * Track the active WooCommerce template context using WooCommerce's public
     * template hooks. The classic mini-cart semantic hooks fire while this
     * frame is active, which lets UltraCache preserve the actual logical
     * template identifier and arguments without theme or filesystem guesses.
     *
     * @param string $template_name Logical WooCommerce template name.
     * @param string $template_path Template override path.
     * @param string $located       Resolved template filesystem path.
     * @param array  $args          Template arguments.
     * @return void
     */
    public function track_woocommerce_varnish_esi_template_start($template_name, $template_path, $located, $args)
    {
        $this->woocommerce_varnish_esi_template_stack[] = array(
            'template_name' => is_string($template_name) ? $template_name : '',
            'template_path' => is_string($template_path) ? $template_path : '',
            'located'       => is_string($located) ? $located : '',
            'args'          => is_array($args) ? $args : array(),
        );
        // The private renderer returns this whole template, including theme
        // prefixes/suffixes outside Woo's inner mini-cart semantic hooks.
        if ('cart/mini-cart.php' === (string) $template_name
            && $this->should_mark_woocommerce_varnish_esi_auto_mini_cart()) {
            $this->mark_woocommerce_varnish_esi_auto_mini_cart_start();
            $index = count($this->woocommerce_varnish_esi_template_stack) - 1;
            // Pair the attempt even if context encoding failed and no marker
            // was emitted; the original template then remains intact once.
            $this->woocommerce_varnish_esi_template_stack[$index]['template_marker'] = true;
        }
    }

    /**
     * Close the most recent WooCommerce template frame.
     *
     * @param string $template_name Logical WooCommerce template name.
     * @param string $template_path Template override path.
     * @param string $located       Resolved template filesystem path.
     * @param array  $args          Template arguments.
     * @return void
     */
    public function track_woocommerce_varnish_esi_template_end($template_name, $template_path, $located, $args)
    {
        unset($template_name, $template_path, $located, $args);
        if (!empty($this->woocommerce_varnish_esi_template_stack)) {
            if (!empty(end($this->woocommerce_varnish_esi_template_stack)['template_marker'])) { $this->mark_woocommerce_varnish_esi_auto_mini_cart_end(); }
            array_pop($this->woocommerce_varnish_esi_template_stack);
        }
    }

    /**
     * Whether automatic classic mini-cart ESI markers may be emitted for this
     * frontend template render.
     *
     * @return bool
     */
    private function should_mark_woocommerce_varnish_esi_auto_mini_cart()
    {
        if ($this->woocommerce_varnish_esi_fragment_render_depth > 0 || !$this->is_woocommerce_varnish_esi_adapter_available()) {
            return false;
        }
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-mini-cart');
        if (is_array($definition) && 'native' === ultracache_fragment_delivery_mode($definition)) { return false; }
        if (is_admin() || (function_exists('wp_doing_ajax') && wp_doing_ajax()) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return false;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }
        if ($this->woocommerce_async_cart_enabled()) { return true; }
        if ($this->get_woocommerce_semantic_esi_provider() === 'litespeed') { return true; }
        if (!function_exists('ultracache_varnish_esi_is_enabled') || !ultracache_varnish_esi_is_enabled()) {
            return false;
        }
        if (!$this->is_woocommerce_varnish_esi_browser_opt_in_effective()) {
            return false;
        }
        return true;
    }

    /** Share the existing Woo template/context capture with the active native adapter. */
    private function get_woocommerce_semantic_esi_provider()
    {
        return !$this->woocommerce_async_cart_enabled() && $this->is_woocommerce_litespeed_esi_adapter_available()
            ? 'litespeed' : 'varnish';
    }

    /** Report context transport failures without replacing the original template. */
    private function woocommerce_esi_template_context_error($reason, $message, array $detail = array())
    {
        if ($this->woocommerce_async_cart_enabled()) { $this->woocommerce_async_cart_failed = true; }
        return ultracache_esi_fragment_error('varnish', array('id' => $this->get_woocommerce_varnish_esi_mini_cart_fragment_id()),
            $reason, $message, 'woo-template-context', $detail);
    }

    /** Relative Woo template identifiers use WordPress path validation, without a byte budget. */
    private function is_woocommerce_esi_relative_template_path($path, $allow_empty = false)
    {
        return ($allow_empty || '' !== $path) && false === strpos($path, "\0")
            && '/' !== substr($path, 0, 1) && '\\' !== substr($path, 0, 1)
            && 0 === validate_file($path);
    }

    /**
     * Transport the complete JSON-representable argument array, with original
     * keys, scalar types and nested data. Never repair UTF-8 or coerce objects.
     *
     * @return string|WP_Error
     */
    private function encode_woocommerce_varnish_esi_auto_template_args(array $args)
    {
        // Use the JSON API's supported depth range, not a smaller plugin budget.
        try {
            $json = json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR, 2147483647);
        } catch (Throwable $error) {
            return $this->woocommerce_esi_template_context_error('template_args_encode_failed',
                'The WooCommerce template arguments cannot be encoded without changing their data.',
                array('exceptionType' => get_class($error), 'jsonError' => $error instanceof JsonException ? $error->getMessage() : ''));
        }
        $decoded = json_decode($json, true, 2147483647);
        if ($decoded !== $args) {
            return $this->woocommerce_esi_template_context_error('template_args_type_changed',
                'The WooCommerce template arguments contain data that cannot be reconstructed through JSON with its original types.');
        }
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array|WP_Error Complete arguments from the already verified signed context. */
    private function decode_woocommerce_varnish_esi_auto_template_args($encoded)
    {
        $encoded = (string) $encoded;
        if ('' === $encoded || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $encoded)) {
            return $this->woocommerce_esi_template_context_error('template_args_invalid', 'The WooCommerce template argument encoding is invalid.');
        }
        $padding = strlen($encoded) % 4;
        $json = base64_decode(strtr($encoded . ($padding ? str_repeat('=', 4 - $padding) : ''), '-_', '+/'), true);
        $decoded = is_string($json) ? json_decode($json, true, 2147483647) : null;
        if (!is_array($decoded) || JSON_ERROR_NONE !== json_last_error()) {
            return $this->woocommerce_esi_template_context_error('template_args_invalid',
                'The WooCommerce template arguments are not a valid JSON array.', array('jsonError' => json_last_error_msg()));
        }
        return $decoded;
    }

    /**
     * Start a trusted marker around a classic mini-cart rendered through the
     * WooCommerce semantic mini-cart contract.
     *
     * @return void
     */
    public function mark_woocommerce_varnish_esi_auto_mini_cart_start()
    {
        // Pair every semantic start/end, including a render whose context fails.
        $this->woocommerce_varnish_esi_auto_marker_stack[] = '';
        if (Ultra_Cache_Varnish_Delivery::renders_private_document()) {
            // Native markup still needs its ordinary cart-fragments runtime.
            $this->woocommerce_varnish_esi_mini_cart_rendered = true;
            return;
        }
        if (!empty($this->woocommerce_varnish_esi_template_stack) && !empty(end($this->woocommerce_varnish_esi_template_stack)['template_marker'])) { return; }
        if (!$this->should_mark_woocommerce_varnish_esi_auto_mini_cart()) {
            return;
        }

        $native_litespeed = 'litespeed' === $this->get_woocommerce_semantic_esi_provider();
        if ($native_litespeed) { $this->register_woocommerce_litespeed_esi_mini_cart_fragment(); }
        else { $this->register_woocommerce_varnish_esi_mini_cart_fragment(); }
        if (!($native_litespeed ? $this->woocommerce_litespeed_esi_fragment_registered : $this->woocommerce_varnish_esi_fragment_registered)
            || !function_exists('wp_generate_uuid4')) {
            return;
        }

        /*
         * Prefer the exact WooCommerce template contract when a normal
         * wc_get_template() frame is available. Some themes render the same
         * public mini-cart semantic hooks outside that wrapper; those renders
         * deliberately fall back to the stable woocommerce_mini_cart() API
         * instead of guessing a theme, filename, or filesystem location.
         */
        $context = array('mode' => 'classic');
        if (!empty($this->woocommerce_varnish_esi_template_stack)) {
            $index = count($this->woocommerce_varnish_esi_template_stack) - 1;
            $frame = $this->woocommerce_varnish_esi_template_stack[$index] ?? array();
            $template_name = (string) ($frame['template_name'] ?? '');
            $template_path = (string) ($frame['template_path'] ?? '');
            if (!$this->is_woocommerce_esi_relative_template_path($template_name)
                || !$this->is_woocommerce_esi_relative_template_path($template_path, true)) {
                $this->woocommerce_esi_template_context_error('template_path_invalid', 'The WooCommerce template context requires valid relative template paths.');
                return;
            }
            $encoded_args = $this->encode_woocommerce_varnish_esi_auto_template_args((array) ($frame['args'] ?? array()));
            if (is_wp_error($encoded_args)) { return; }
            $context = array('mode' => 'auto', 'template' => $template_name, 'path' => $template_path, 'args' => $encoded_args);
        }

        $marker_token = strtolower(str_replace('-', '', wp_generate_uuid4()));
        if (1 !== preg_match('/^[a-f0-9]{32}$/', $marker_token)) {
            return;
        }

        $this->woocommerce_varnish_esi_auto_marker_stack[count($this->woocommerce_varnish_esi_auto_marker_stack) - 1] = $marker_token;
        $this->woocommerce_varnish_esi_auto_marker_contexts[$marker_token] = $context;
        $this->woocommerce_varnish_esi_mini_cart_rendered = true;

        if ($native_litespeed) { $this->woocommerce_litespeed_esi_mini_cart_rendered = true; }

        echo '<!--ultracache-woocommerce-mini-cart-auto-start:v2:' . esc_html($marker_token) . '-->'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted non-visible marker consumed by the WordPress template enhancement buffer.
    }

    /**
     * End the most recent trusted automatic classic mini-cart marker.
     *
     * @return void
     */
    public function mark_woocommerce_varnish_esi_auto_mini_cart_end()
    {
        if (empty($this->woocommerce_varnish_esi_auto_marker_stack)) {
            return;
        }
        $marker_token = (string) array_pop($this->woocommerce_varnish_esi_auto_marker_stack);
        if ('' === $marker_token) { return; }
        echo '<!--ultracache-woocommerce-mini-cart-auto-end:v2:' . esc_html($marker_token) . '-->'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted non-visible marker consumed by the WordPress template enhancement buffer.
    }

    /**
     * Reserve the ESI browser opt-in factory before the three-lane bundles are finalized.
     * The module is activated only if finalized HTML actually contains a trusted
     * ESI mini-cart marker, preserving the existing semantic gate without a late
     * fourth JavaScript request.
     *
     * @return void
     */
    public function reserve_woocommerce_varnish_esi_browser_opt_in_runtime_module()
    {
        if (!$this->is_woocommerce_varnish_esi_browser_opt_in_effective()
            || !method_exists($this, 'ultracache_reserve_frontend_runtime_module')) {
            return;
        }

        $this->ultracache_reserve_frontend_runtime_module('ultracache-woocommerce-esi-optin');
    }

    /**
     * Convert trusted WooCommerce semantic markers into the existing UltraCache
     * Varnish ESI placeholder format. The captured theme HTML remains the exact
     * inline fallback; only the private subrequest is rendered dynamically.
     *
     * @param string $html Full WordPress template output.
     * @return string
     */
    private function apply_woocommerce_varnish_esi_auto_mini_cart_placeholders($html)
    {
        if (!is_string($html) || '' === $html) {
            return $html;
        }
        $html = $this->apply_woocommerce_blocks_esi_placeholders($html);

        if (!$this->woocommerce_async_cart_enabled()) { $html = $this->apply_woocommerce_varnish_esi_canonical_mini_cart_placeholder($html); }
        $html = $this->apply_woocommerce_varnish_esi_semantic_mini_cart_placeholders($html);

        if (!$this->woocommerce_varnish_esi_mini_cart_rendered) {
            return $html;
        }

        $html = $this->apply_woocommerce_varnish_esi_secondary_fragment_placeholders($html);
        return $this->woocommerce_async_cart_enabled() ? $html : $this->inject_woocommerce_varnish_esi_browser_opt_in_helper($html);
    }

    /**
     * Whether finalized HTML contains a WooCommerce mini-cart marker understood
     * by the browser opt-in helper. Keep this exact and aligned with
     * assets/js/woocommerce-esi-optin.js; do not infer theme-specific markup.
     *
     * @param string $html Full template output.
     * @return bool
     */
    private function html_has_woocommerce_varnish_esi_browser_opt_in_marker($html)
    {
        if (!is_string($html) || '' === $html) {
            return false;
        }

        return false !== stripos($html, 'data-ultracache-esi-adapter="woocommerce-classic-mini-cart"')
            || false !== stripos($html, "data-ultracache-esi-adapter='woocommerce-classic-mini-cart'")
            || false !== stripos($html, 'data-ultracache-esi-auto="woocommerce-mini-cart"')
            || false !== stripos($html, "data-ultracache-esi-auto='woocommerce-mini-cart'");
    }

    /**
     * Inject the tiny browser opt-in helper only when finalized HTML actually
     * contains a WooCommerce ESI mini-cart marker. This runs after the normal
     * enqueue/final-JS rewrite phase because canonical WooCommerce placeholders
     * are discovered only in the finalized template buffer.
     *
     * @param string $html Full template output.
     * @return string
     */
    private function inject_woocommerce_varnish_esi_browser_opt_in_helper($html)
    {
        if (
            !is_string($html)
            || '' === $html
            || !$this->is_woocommerce_varnish_esi_browser_opt_in_effective()
            || (!$this->html_has_woocommerce_varnish_esi_browser_opt_in_marker($html) && !$this->woocommerce_varnish_esi_semantic_mini_cart_present)
            || false !== stripos($html, 'data-ultracache-runtime-activation="woocommerce-esi-optin"')
            || false !== stripos($html, "data-ultracache-runtime-activation='woocommerce-esi-optin'")
            || !method_exists($this, 'ultracache_render_frontend_runtime_module_activation')
        ) {
            return $html;
        }

        $handle = 'ultracache-woocommerce-esi-optin';
        $markup = $this->ultracache_render_frontend_runtime_module_activation($handle);
        if (!is_string($markup) || '' === trim($markup)) {
            return $html;
        }
        if ($this->woocommerce_varnish_esi_semantic_mini_cart_present) {
            // The existing helper can identify its own proven semantic adapter.
            // Mark its script rather than adding a node to the theme's cart DOM.
            $tag = new WP_HTML_Tag_Processor($markup);
            if ($tag->next_tag('SCRIPT')) {
                $tag->set_attribute('data-ultracache-esi-auto', 'woocommerce-mini-cart');
                $markup = $tag->get_updated_html();
            }
        }

        $body_close = stripos($html, '</body');
        if (false !== $body_close) {
            return substr($html, 0, $body_close) . $markup . "\n" . substr($html, $body_close);
        }

        $html_close = stripos($html, '</html');
        if (false !== $html_close) {
            return substr($html, 0, $html_close) . $markup . "\n" . substr($html, $html_close);
        }

        return $html . "\n" . $markup;
    }

    /** Rewrite every live canonical empty container, retaining unrelated source bytes. */
    private function rewrite_woocommerce_esi_empty_cart_containers($html, $fragment, array $attributes)
    {
        require_once dirname(__DIR__, 2) . '/core/html-tag-scanner-functions.php';
        $tags = ultracache_scan_raw_html_tags($html, array('div'));
        $pieces = array(); $cursor = 0; $replacements = 0; $count = count($tags);
        for ($index = 0; $index + 1 < $count; $index++) {
            $open = $tags[$index]; $close = $tags[$index + 1];
            if ($open['closing'] || !$close['closing']) { continue; }
            $inside = substr($html, $open['end'], $close['offset'] - $open['end']);
            if (strspn($inside, " \t\r\n\f") !== strlen($inside)) { continue; }
            $processor = new WP_HTML_Tag_Processor($open['raw']);
            if (!$processor->next_tag() || !$processor->has_class('widget_shopping_cart_content')) { continue; }
            foreach ($attributes as $name => $value) {
                if (null === $processor->get_attribute($name)) { $processor->set_attribute($name, $value); }
            }
            $pieces[] = substr($html, $cursor, $open['offset'] - $cursor);
            $pieces[] = $processor->get_updated_html() . $fragment;
            $cursor = $open['end']; $replacements++;
        }
        if (!$replacements) { return array($html, 0); }
        $pieces[] = substr($html, $cursor);
        return array(implode('', $pieces), $replacements);
    }

    /** A notification failure must not discard the already completed HTML rewrite. */
    private function notify_woocommerce_esi_canonical_placeholders($provider, $replacements)
    {
        $hook = $provider === 'litespeed' ? 'ultracache_woocommerce_litespeed_esi_canonical_placeholder_detected' : 'ultracache_woocommerce_esi_canonical_placeholder_detected';
        try { do_action($hook, $replacements); }
        catch (Throwable $error) {
            ultracache_esi_fragment_error($provider, array('id' => 'woocommerce-mini-cart'), 'notification_failed',
                'The WooCommerce ESI placeholder notification failed after the HTML rewrite completed.', 'woo-canonical-notification',
                array('replacements' => $replacements, 'exceptionType' => get_class($error), 'notificationError' => $error->getMessage()));
        }
    }

    /**
     * Convert WooCommerce's canonical empty classic-cart widget container into
     * a private ESI include while preserving the theme-owned outer element.
     *
     * WC_Widget_Cart deliberately renders an empty
     * `div.widget_shopping_cart_content` placeholder in the page and the
     * WooCommerce refreshed-fragments contract fills the same container later.
     * Matching only that empty canonical element avoids theme detection,
     * template-path assumptions, CSS false positives, and arbitrary DOM guesses.
     *
     * @param string $html Full WordPress template output.
     * @return string
     */
    private function apply_woocommerce_varnish_esi_canonical_mini_cart_placeholder($html)
    {
        if (
            $this->woocommerce_varnish_esi_fragment_render_depth > 0
            || !$this->is_woocommerce_varnish_esi_adapter_available()
            || !$this->is_woocommerce_varnish_esi_browser_opt_in_effective()
            || !function_exists('ultracache_varnish_esi_is_enabled')
            || !ultracache_varnish_esi_is_enabled()
        ) {
            return $html;
        }

        $this->register_woocommerce_varnish_esi_mini_cart_fragment();
        if (!$this->woocommerce_varnish_esi_fragment_registered) {
            return $html;
        }

        $registry = class_exists('Ultra_Cache_Varnish_ESI_Registry') ? Ultra_Cache_Varnish_ESI_Registry::instance() : null;
        $fragment_id = $this->get_woocommerce_varnish_esi_mini_cart_fragment_id();
        $definition = $registry ? $registry->get($fragment_id) : null;
        if (
            !$registry
            || !is_array($definition)
            || !function_exists('ultracache_varnish_esi_private_definition_is_enabled')
            || !ultracache_varnish_esi_private_definition_is_enabled($definition)
        ) {
            return $html;
        }

        $context = array('mode' => 'classic');
        $normalized_context = $registry->normalize_context($definition, $context);
        if (is_wp_error($normalized_context)) {
            do_action('ultracache_woocommerce_esi_auto_context_error', $normalized_context, $context);
            return $html;
        }

        $token = $registry->create_context_token($fragment_id, $normalized_context);
        if (is_wp_error($token)) {
            do_action('ultracache_woocommerce_esi_auto_context_error', $token, $context);
            return $html;
        }

        $placeholder = '<!--ultracache-esi-start:v1:' . $token . '--><!--ultracache-esi-end:v1:' . $token . '-->';
        [$rewritten, $replacements] = $this->rewrite_woocommerce_esi_empty_cart_containers($html, $placeholder,
            array('data-ultracache-esi-auto' => 'woocommerce-mini-cart'));

        if (!is_string($rewritten) || $replacements <= 0) {
            return $html;
        }

        $this->woocommerce_varnish_esi_mini_cart_rendered = true;
        $this->notify_woocommerce_esi_canonical_placeholders('varnish', $replacements);
        return $rewritten;
    }

    /**
     * Convert WooCommerce semantic mini-cart markers into trusted ESI
     * placeholders. The fallback remains the exact HTML already rendered by
     * the active theme/plugin. No template filename is required when the
     * semantic hooks fire outside wc_get_template().
     *
     * @param string $html Full WordPress template output.
     * @return string
     */
    private function apply_woocommerce_varnish_esi_semantic_mini_cart_placeholders($html)
    {
        if (empty($this->woocommerce_varnish_esi_auto_marker_contexts)
            || false === strpos($html, '<!--ultracache-woocommerce-mini-cart-auto-start:v2:')) {
            return $html;
        }

        $provider = $this->get_woocommerce_semantic_esi_provider();
        $registry = 'litespeed' === $provider ? Ultra_Cache_LiteSpeed_ESI_Registry::instance() : Ultra_Cache_Varnish_ESI_Registry::instance();
        $enabled = 'ultracache_' . $provider . '_esi_private_definition_is_enabled';
        if (!$registry || !function_exists($enabled)) {
            return $this->strip_woocommerce_varnish_esi_auto_markers($html);
        }

        $fragment_id = $this->get_woocommerce_varnish_esi_mini_cart_fragment_id();
        $definition = $registry->get($fragment_id);
        if (!is_array($definition) || (!$this->woocommerce_async_cart_enabled() && !$enabled($definition))) {
            return $this->strip_woocommerce_varnish_esi_auto_markers($html);
        }

        $contexts = $this->woocommerce_varnish_esi_auto_marker_contexts;
        $pattern = '/<!--ultracache-woocommerce-mini-cart-auto-start:v2:([a-f0-9]{32})-->(.*?)<!--ultracache-woocommerce-mini-cart-auto-end:v2:\\1-->/s';
        $rewritten = preg_replace_callback(
            $pattern,
            function ($matches) use ($registry, $fragment_id, $definition, $contexts, $provider) {
                $marker_token = isset($matches[1]) ? (string) $matches[1] : '';
                $fallback = isset($matches[2]) ? (string) $matches[2] : '';
                if (!isset($contexts[$marker_token])) {
                    return $fallback;
                }

                if (is_wp_error(ultracache_esi_bound_fragment_output('varnish', $definition, $fallback, 'woo-inline-fallback'))) {
                    if ($this->woocommerce_async_cart_enabled()) { $this->woocommerce_async_cart_failed = true; }
                    return $fallback;
                }

                $context = $contexts[$marker_token];
                $normalized_context = $registry->normalize_context($registry->get($fragment_id), $context);
                if (is_wp_error($normalized_context)) {
                    if ($this->woocommerce_async_cart_enabled()) { $this->woocommerce_async_cart_failed = true; }
                    do_action('ultracache_woocommerce_esi_auto_context_error', $normalized_context, $context);
                    return $fallback;
                }
                $token = $registry->create_context_token($fragment_id, $normalized_context);
                if (is_wp_error($token)) {
                    if ($this->woocommerce_async_cart_enabled()) { $this->woocommerce_async_cart_failed = true; }
                    do_action('ultracache_woocommerce_esi_auto_context_error', $token, $context);
                    return $fallback;
                }

                $this->woocommerce_varnish_esi_semantic_mini_cart_present = true;
                if ($this->woocommerce_async_cart_enabled()) { return $this->get_woocommerce_async_cart_placeholder($token); }
                $prefix = 'litespeed' === $provider ? 'ultracache-litespeed-esi' : 'ultracache-esi';
                return '<!--' . $prefix . '-start:v1:' . $token . '-->'
                    . $fallback
                    . '<!--' . $prefix . '-end:v1:' . $token . '-->';
            },
            $html
        );

        $html = is_string($rewritten) ? $rewritten : $html;
        return $this->strip_woocommerce_varnish_esi_auto_markers($html);
    }

    /**
     * Remove only request-local automatic marker comments emitted by UltraCache.
     *
     * @param string $html Full template output.
     * @return string
     */
    private function strip_woocommerce_varnish_esi_auto_markers($html)
    {
        foreach (array_keys($this->woocommerce_varnish_esi_auto_marker_contexts) as $marker_token) {
            $html = str_replace(
                array(
                    '<!--ultracache-woocommerce-mini-cart-auto-start:v2:' . $marker_token . '-->',
                    '<!--ultracache-woocommerce-mini-cart-auto-end:v2:' . $marker_token . '-->',
                ),
                '',
                (string) $html
            );
        }
        return (string) $html;
    }

    /**
     * Return whether one WooCommerce cart-fragment value is passive
     * enough to be replayed as an independent private ESI fragment.
     *
     * This intentionally excludes the full mini-cart body: the semantic
     * before/after hooks own that primary fragment. The cart-fragments contract
     * is used here for theme/plugin counters, badges, totals, and similarly
     * passive HTML only.
     *
     * @param string $selector Fragment selector.
     * @param string $markup   Fragment HTML.
     * @return bool
     */
    private function is_woocommerce_varnish_esi_secondary_fragment_safe($selector, $markup)
    {
        $selector = trim((string) $selector);
        $markup = (string) $markup;
        if ('' === $selector || '' === $markup) {
            return false;
        }
        // The canonical cart root already belongs to the semantic adapter.
        // A provider's larger wrapper can include that cart AND its badge;
        // rejecting a descendant left the badge in the shared document.
        $root = new WP_HTML_Tag_Processor($markup);
        if ($root->next_tag() && ($root->has_class('woocommerce-mini-cart') || $root->has_class('widget_shopping_cart_content'))) {
            return false;
        }
        if (preg_match('~<(?:script|style|iframe|object|embed|form|input|textarea|select|button|link|meta|base|noscript|esi:[a-z][a-z0-9-]*)(?=[\s/>])~i', $markup)) {
            return false;
        }
        return true;
    }

    /**
     * Record secondary fragments returned through WooCommerce's public
     * cart-fragments filter contract.
     *
     * @param array $fragments WooCommerce fragment map.
     * @return void
     */
    private function record_woocommerce_varnish_esi_secondary_fragments(array $fragments)
    {
        foreach ($fragments as $selector => $markup) {
            if (!is_string($selector) || !is_string($markup)) {
                continue;
            }
            if (!$this->is_woocommerce_varnish_esi_secondary_fragment_safe($selector, $markup)) {
                continue;
            }
            $this->woocommerce_varnish_esi_secondary_fragment_snapshot[$selector] = $markup;
        }
    }

    /**
     * Ask the normal WooCommerce cart-fragments filter chain for theme/plugin
     * secondary fragments before the WordPress template enhancement buffer is
     * finalized. No HTTP loopback and no additional output buffer is created.
     *
     * @return void
     */
    public function collect_woocommerce_varnish_esi_secondary_fragments()
    {
        if ($this->woocommerce_varnish_esi_secondary_fragments_collected
            || $this->woocommerce_varnish_esi_fragment_render_depth > 0
            || !function_exists('ultracache_varnish_esi_is_enabled')
            || (!$this->woocommerce_async_cart_enabled() && !ultracache_varnish_esi_is_enabled())) {
            return;
        }

        $this->woocommerce_varnish_esi_secondary_fragments_collected = true;
        $fragments = apply_filters('woocommerce_add_to_cart_fragments', array());
        if (is_array($fragments)) {
            $this->record_woocommerce_varnish_esi_secondary_fragments($fragments);
        }
    }

    /** Retain actual resolution failures without making diagnostics an execution dependency. */
    private function report_woocommerce_varnish_esi_secondary_fragment_error($selector, $message)
    {
        $key = hash('sha256', $selector . '|' . $message);
        if (isset($this->woocommerce_varnish_esi_secondary_fragment_errors[$key])) { return; }
        try {
            if (class_exists('Ultra_Cache_Error_History') && Ultra_Cache_Error_History::record('varnish', 'woocommerce_secondary_esi_resolution_failed',
                $message, array('stage' => 'woocommerce-secondary-esi', 'source_identity' => $selector, 'url' => $this->get_current_request_url()))) {
                $this->woocommerce_varnish_esi_secondary_fragment_errors[$key] = true;
            }
        } catch (Throwable $error) { unset($error); }
    }

    /** Match actual source elements, independently of copies or the snapshot's current cart value. */
    private function get_woocommerce_varnish_esi_secondary_fragment_ranges($document, $selector)
    {
        $matches = $document->query_all($selector);
        if ('' !== $document->get_error()) {
            $this->report_woocommerce_varnish_esi_secondary_fragment_error($selector, $document->get_error());
            return array();
        }
        $ranges = array(); $covered_until = -1;
        foreach ($matches as $match) {
            if (null === $match['offset']) {
                $this->report_woocommerce_varnish_esi_secondary_fragment_error($selector, 'The matched implied HTML element has no original opening tag to wrap.');
                continue;
            }
            // Replacing a matching ancestor also removes matching descendants, as in Woo's replaceWith contract.
            if ($match['offset'] < $covered_until) { continue; }
            $markup = $document->get_source_block($match);
            $ranges[] = array('offset' => $match['offset'], 'length' => strlen($markup), 'markup' => $markup);
            $covered_until = $match['end'];
        }
        return $ranges;
    }

    /**
     * Wrap selected live cart-fragment elements with trusted ESI placeholders.
     * Original markup is the fallback; the signed subrequest uses Woo's current fragment map.
     *
     * @param string $html Full WordPress template output.
     * @return string
     */
    private function apply_woocommerce_varnish_esi_secondary_fragment_placeholders($html)
    {
        if (empty($this->woocommerce_varnish_esi_secondary_fragment_snapshot)) {
            return $html;
        }

        $registry = class_exists('Ultra_Cache_Varnish_ESI_Registry') ? Ultra_Cache_Varnish_ESI_Registry::instance() : null;
        $fragment_id = $this->get_woocommerce_varnish_esi_mini_cart_fragment_id();
        $definition = $registry ? $registry->get($fragment_id) : null;
        if (!$registry || !is_array($definition) || !function_exists('ultracache_varnish_esi_private_definition_is_enabled')
            || (!$this->woocommerce_async_cart_enabled() && !ultracache_varnish_esi_private_definition_is_enabled($definition))) {
            return $html;
        }

        require_once dirname(__DIR__, 2) . '/core/class-html-selector-document.php';
        foreach ($this->woocommerce_varnish_esi_secondary_fragment_snapshot as $selector => $snapshot) {
            $document = new Ultra_Cache_HTML_Selector_Document($html);
            $ranges = $this->get_woocommerce_varnish_esi_secondary_fragment_ranges($document, $selector);
            if (!$ranges) { continue; }
            $context = array(
                'mode'     => 'fragment',
                // The filter chain can recover the exact key without transporting or truncating its CSS text.
                'selector' => 'sha256:' . hash('sha256', $selector),
            );
            $normalized_context = $registry->normalize_context($definition, $context);
            if (is_wp_error($normalized_context)) {
                $this->report_woocommerce_varnish_esi_secondary_fragment_error($selector, $normalized_context->get_error_message());
                continue;
            }
            $token = $registry->create_context_token($fragment_id, $normalized_context);
            if (is_wp_error($token)) {
                $this->report_woocommerce_varnish_esi_secondary_fragment_error($selector, $token->get_error_message());
                continue;
            }
            foreach (array_reverse($ranges) as $range) {
                $placeholder = $this->woocommerce_async_cart_enabled() ? $this->get_woocommerce_async_cart_placeholder($token) : '<!--ultracache-esi-start:v1:' . $token . '-->'
                    . $range['markup']
                    . '<!--ultracache-esi-end:v1:' . $token . '-->';
                $html = substr_replace($html, $placeholder, $range['offset'], $range['length']);
            }
        }

        return $html;
    }

    /**
     * Decode one signed secondary fragment selector.
     *
     * @param string $encoded Encoded selector.
     * @return string
     */
    private function decode_woocommerce_varnish_esi_secondary_fragment_selector($encoded)
    {
        $encoded = trim((string) $encoded);
        if ('' === $encoded || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $encoded)) {
            return '';
        }
        $padding = strlen($encoded) % 4;
        if ($padding > 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }
        $selector = base64_decode(strtr($encoded, '-_', '+/'), true);
        if (!is_string($selector) || '' === trim($selector)) {
            return '';
        }
        return $selector;
    }

    /**
     * Add exact WooCommerce cookies to the declared private transport policy.
     *
     * Actual enablement remains gated by the WooCommerce-specific Varnish
     * capability proof.
     *
     * @param array $names Existing exact cookie names.
     * @return array
     */
    public function filter_woocommerce_varnish_esi_transport_cookie_names(array $names)
    {
        $names[] = 'woocommerce_items_in_cart';
        $names[] = 'woocommerce_cart_hash';
        return array_values(array_unique($names));
    }

    /**
     * Add the WooCommerce session-cookie prefix to the transport declaration.
     *
     * @param array $prefixes Existing cookie prefixes.
     * @return array
     */
    public function filter_woocommerce_varnish_esi_transport_cookie_prefixes(array $prefixes)
    {
        $prefixes[] = 'wp_woocommerce_session_';
        return array_values(array_unique($prefixes));
    }

    /**
     * Require a WooCommerce-specific end-to-end cookie transport proof.
     *
     * @param bool  $declared   Whether the generic policy covers the definition.
     * @param array $definition Fragment definition.
     * @return bool
     */
    public function filter_woocommerce_varnish_esi_transport_declaration($declared, array $definition)
    {
        if ('woocommerce-block-mini-cart' === ($definition['id'] ?? '') && !Ultra_Cache_Varnish_Delivery::is_declared()) { return false; }
        if (!in_array((string) ($definition['id'] ?? ''), array($this->get_woocommerce_varnish_esi_mini_cart_fragment_id(), 'woocommerce-block-mini-cart'), true)) {
            return (bool) $declared;
        }

        return (bool) $declared
            && class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'is_varnish_woocommerce_esi_capability_verified')
            && Ultra_Cache_WP::is_varnish_woocommerce_esi_capability_verified();
    }

    /**
     * Render the live classic mini-cart inside the standard WooCommerce
     * fragment replacement container.
     *
     * @param array $context    Signed fragment context; automatic renders carry the WooCommerce template contract.
     * @param array $definition Fragment definition.
     * @return string|WP_Error
     */
    public function render_woocommerce_varnish_esi_mini_cart_fragment(array $context = array(), array $definition = array())
    {
        unset($definition);

        if (!$this->is_woocommerce_varnish_esi_adapter_available()) {
            return new WP_Error(
                'ultracache_woocommerce_esi_unavailable',
                __('WooCommerce classic mini-cart APIs are unavailable.', 'ultracache')
            );
        }

        try {
            $woocommerce = WC();
            if ((!isset($woocommerce->cart) || null === $woocommerce->cart) && function_exists('wc_load_cart')) {
                wc_load_cart();
                $woocommerce = WC();
            }
        } catch (Throwable $e) {
            do_action('ultracache_woocommerce_esi_render_error', $e);
            return new WP_Error(
                'ultracache_woocommerce_esi_cart_unavailable',
                __('The WooCommerce cart could not be loaded.', 'ultracache')
            );
        }

        if (!isset($woocommerce->cart) || null === $woocommerce->cart) {
            return new WP_Error(
                'ultracache_woocommerce_esi_cart_unavailable',
                __('The WooCommerce cart is unavailable.', 'ultracache')
            );
        }

        $mode = (string) ($context['mode'] ?? '');

        if ('fragment' === $mode) {
            $identity = (string) ($context['selector'] ?? '');
            $hashed = (bool) preg_match('/^sha256:[a-f0-9]{64}$/', $identity);
            $selector = $hashed ? '' : $this->decode_woocommerce_varnish_esi_secondary_fragment_selector($identity);
            if (!$hashed && '' === $selector) {
                return new WP_Error('ultracache_woocommerce_esi_fragment_selector_invalid', __('The WooCommerce cart-fragment selector is invalid.', 'ultracache'));
            }
            $this->woocommerce_varnish_esi_fragment_render_depth++;
            try {
                $fragments = apply_filters('woocommerce_add_to_cart_fragments', array());
                if ($hashed) {
                    foreach ((array) $fragments as $candidate => $markup) {
                        if (is_string($candidate) && hash_equals($identity, 'sha256:' . hash('sha256', $candidate))) { $selector = $candidate; break; }
                    }
                }
                if (!is_array($fragments) || !isset($fragments[$selector]) || !is_string($fragments[$selector])) {
                    return new WP_Error(
                        'ultracache_woocommerce_esi_fragment_unavailable',
                        __('The WooCommerce cart fragment is unavailable.', 'ultracache')
                    );
                }
                $markup = (string) $fragments[$selector];
                if (!$this->is_woocommerce_varnish_esi_secondary_fragment_safe($selector, $markup)) {
                    return new WP_Error(
                        'ultracache_woocommerce_esi_fragment_unsafe',
                        __('The WooCommerce cart fragment is not eligible for private ESI.', 'ultracache')
                    );
                }
                return $markup;
            } finally {
                $this->woocommerce_varnish_esi_fragment_render_depth = max(0, $this->woocommerce_varnish_esi_fragment_render_depth - 1);
            }
        }

        if ('classic' === $mode) {
            $this->woocommerce_varnish_esi_fragment_render_depth++;
            try {
                woocommerce_mini_cart();
                return '';
            } catch (Throwable $e) {
                do_action('ultracache_woocommerce_esi_render_error', $e);
                return new WP_Error(
                    'ultracache_woocommerce_esi_template_render_failed',
                    __('The WooCommerce mini-cart could not be rendered.', 'ultracache')
                );
            } finally {
                $this->woocommerce_varnish_esi_fragment_render_depth = max(0, $this->woocommerce_varnish_esi_fragment_render_depth - 1);
            }
        }

        if ('auto' === $mode) {
            $template_name = (string) ($context['template'] ?? '');
            $template_path = (string) ($context['path'] ?? '');
            if (!$this->is_woocommerce_esi_relative_template_path($template_name)
                || !$this->is_woocommerce_esi_relative_template_path($template_path, true)
                || !function_exists('wc_get_template_html')) {
                return $this->woocommerce_esi_template_context_error('template_path_invalid', 'The WooCommerce template context requires valid relative template paths.');
            }
            $template_args = $this->decode_woocommerce_varnish_esi_auto_template_args((string) ($context['args'] ?? ''));
            if (is_wp_error($template_args)) { return $template_args; }

            $this->woocommerce_varnish_esi_fragment_render_depth++;
            try {
                return (string) wc_get_template_html($template_name, $template_args, $template_path);
            } catch (Throwable $e) {
                do_action('ultracache_woocommerce_esi_render_error', $e);
                return new WP_Error(
                    'ultracache_woocommerce_esi_template_render_failed',
                    __('The WooCommerce mini-cart template could not be rendered.', 'ultracache')
                );
            } finally {
                $this->woocommerce_varnish_esi_fragment_render_depth = max(0, $this->woocommerce_varnish_esi_fragment_render_depth - 1);
            }
        }

        $this->woocommerce_varnish_esi_fragment_render_depth++;
        try {
            echo '<div class="widget_shopping_cart_content ultracache-esi-mini-cart" data-ultracache-esi-mini-cart="live">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static adapter wrapper captured by the registered ESI renderer buffer.
            woocommerce_mini_cart();
            echo '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static adapter wrapper captured by the registered ESI renderer buffer.
            return '';
        } catch (Throwable $e) {
            do_action('ultracache_woocommerce_esi_render_error', $e);
            return new WP_Error(
                'ultracache_woocommerce_esi_template_render_failed',
                __('The WooCommerce mini-cart template could not be rendered.', 'ultracache')
            );
        } finally {
            $this->woocommerce_varnish_esi_fragment_render_depth = max(0, $this->woocommerce_varnish_esi_fragment_render_depth - 1);
        }
    }

    /**
     * Return a generic, non-personalized fallback.
     *
     * @return string
     */
    private function get_woocommerce_varnish_esi_mini_cart_fallback()
    {
        $cart_url = function_exists('ultracache_get_woocommerce_page_url') ? ultracache_get_woocommerce_page_url('cart') : '';
        if ('' === $cart_url) {
            return '';
        }
        $cart_url = esc_url($cart_url);

        return '<div class="widget_shopping_cart_content ultracache-esi-mini-cart" data-ultracache-esi-mini-cart="fallback">'
            . '<p class="woocommerce-mini-cart__empty-message">'
            . '<a href="' . $cart_url . '">' . esc_html__('View cart', 'ultracache') . '</a>'
            . '</p></div>';
    }

    /**
     * Return the mini-cart fragment markup for templates.
     *
     * @param array $args Optional wrapper arguments.
     * @return string
     */
    public function get_woocommerce_varnish_esi_mini_cart_markup(array $args = array())
    {
        if (!$this->is_woocommerce_varnish_esi_adapter_available()) {
            return '';
        }

        $this->register_woocommerce_varnish_esi_mini_cart_fragment();
        if (!$this->woocommerce_varnish_esi_fragment_registered) {
            return $this->get_woocommerce_varnish_esi_mini_cart_fallback();
        }
        $this->woocommerce_varnish_esi_mini_cart_rendered = true;

        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get($this->get_woocommerce_varnish_esi_mini_cart_fragment_id());
        if (is_array($definition) && 'native' === ultracache_fragment_delivery_mode($definition)) {
            return Ultra_Cache_WP::instance()->render_varnish_private_document_definition($definition, array());
        }

        if ($this->woocommerce_async_cart_enabled()) {
            $token = Ultra_Cache_Varnish_ESI_Registry::instance()->create_context_token($this->get_woocommerce_varnish_esi_mini_cart_fragment_id(), array());
            if (!is_wp_error($token)) {
                $fragment = $this->get_woocommerce_async_cart_placeholder($token);
            } else {
                $this->woocommerce_esi_template_context_error($token->get_error_code(), $token->get_error_message());
                $fragment = $this->get_woocommerce_varnish_esi_mini_cart_fallback();
            }
        } else {
            $fragment = function_exists('ultracache_get_varnish_esi_fragment_markup')
                ? ultracache_get_varnish_esi_fragment_markup($this->get_woocommerce_varnish_esi_mini_cart_fragment_id())
                : $this->get_woocommerce_varnish_esi_mini_cart_fallback();
        }

        $classes = array('ultracache-esi-mini-cart-shell');
        foreach (preg_split('/\s+/', (string) ($args['class'] ?? '')) as $class_name) {
            $class_name = sanitize_html_class($class_name);
            if ('' !== $class_name) {
                $classes[] = $class_name;
            }
        }
        $classes = array_values(array_unique($classes));

        $markup = '<div class="' . esc_attr(implode(' ', $classes)) . '" data-ultracache-esi-adapter="woocommerce-classic-mini-cart">'
            . $fragment
            . '</div>';

        return (string) apply_filters('ultracache_woocommerce_esi_mini_cart_markup', $markup, $args);
    }

    /**
     * Render the mini-cart shortcode.
     *
     * @param array|string $atts Shortcode attributes.
     * @return string
     */
    public function shortcode_woocommerce_varnish_esi_mini_cart($atts = array())
    {
        $atts = shortcode_atts(
            array('class' => ''),
            is_array($atts) ? $atts : array(),
            'ultracache_esi_mini_cart'
        );

        return $this->get_woocommerce_varnish_esi_mini_cart_markup($atts);
    }

    /**
     * Whether this request rendered the classic ESI mini-cart adapter.
     *
     * @return bool
     */
    private function is_woocommerce_varnish_esi_mini_cart_rendered_for_request()
    {
        return $this->woocommerce_varnish_esi_mini_cart_rendered;
    }

    /**
     * Whether the verified WooCommerce ESI adapter may opt this browser into
     * the shared-parent Varnish handshake.
     *
     * @return bool
     */
    private function is_woocommerce_varnish_esi_browser_opt_in_effective()
    {
        return class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'is_varnish_woocommerce_esi_capability_verified')
            && Ultra_Cache_WP::is_varnish_woocommerce_esi_capability_verified();
    }

    /**
     * Ensure the native cart-fragments runtime remains available when the
     * classic adapter is present. This intentionally overrides UltraCache's
     * optional empty-cart suppression and delay controls for this request.
     *
     * @return void
     */
    public function ensure_woocommerce_varnish_esi_mini_cart_runtime()
    {
        if (!function_exists('wp_enqueue_script') || !$this->is_woocommerce_varnish_esi_adapter_available()) {
            return;
        }
        // Ajax placements have one common refresh owner. Do not force the
        // separate native cart-fragments poller onto the same component.
        if ($this->woocommerce_async_cart_enabled()) {
            $this->prepare_woocommerce_async_cart_polling_handoff();
            return;
        }

        if ($this->woocommerce_varnish_esi_runtime_enabled || !$this->woocommerce_varnish_esi_mini_cart_rendered) {
            return;
        }
        $this->woocommerce_varnish_esi_runtime_enabled = true;

        wp_dequeue_script('ultracache-woocommerce-cart-fragments-delay');
        if (wp_script_is('wc-cart-fragments', 'registered')) {
            wp_enqueue_script('wc-cart-fragments');
        }

        do_action('ultracache_woocommerce_esi_runtime_enabled');
    }

    /**
     * Ensure add-to-cart responses contain the classic mini-cart selector used
     * by the adapter. WooCommerce's cart-fragments runtime replaces this exact
     * container after add/remove cart events.
     *
     * @param array $fragments Existing fragments.
     * @return array
     */
    public function filter_woocommerce_varnish_esi_mini_cart_fragments(array $fragments)
    {
        if ($this->is_woocommerce_varnish_esi_adapter_available() && $this->woocommerce_varnish_esi_fragment_render_depth <= 0) {
            $this->record_woocommerce_varnish_esi_secondary_fragments($fragments);
        }

        /*
         * Preserve WooCommerce/theme fragment output exactly as registered.
         * WooCommerce itself owns the canonical classic mini-cart fragment;
         * UltraCache no longer overwrites that public contract.
         */
        return $fragments;
    }
}
