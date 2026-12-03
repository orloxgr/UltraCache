<?php
/** Classic cart placements use the shared fragment operation and renderer. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Engine_WooCommerce_Async_Cart_Trait
{
    private $woocommerce_async_cart_rendered = false;
    private $woocommerce_async_cart_failed = false;
    private $woocommerce_async_cart_polling_handoff_added = false;

    /** Only the native provider event bridge depends on its jQuery lifecycle. */
    public function enqueue_woocommerce_fragment_event_runtime()
    {
        if ($this->ultracache_is_frontend_runtime_module_requested('ultracache-fragment-delivery')
            && $this->woocommerce_async_cart_enabled()) {
            $this->ultracache_enqueue_frontend_js_helper('ultracache-woocommerce-fragment-events', 'woocommerce-fragment-events.js', array('jquery'), false);
        }
    }

    /** Decide from the completed document before Woo's own ready callback.
     * Woo may localize at wp_head while our final buffer replaces cart markup
     * only after wp_footer. The owned placement survives insertion/refresh, so
     * the native guard is disabled only where separation actually succeeded.
     */
    public function prepare_woocommerce_async_cart_polling_handoff()
    {
        if ($this->woocommerce_async_cart_polling_handoff_added || !$this->woocommerce_async_cart_enabled()
            || !$this->ultracache_is_frontend_runtime_module_requested('ultracache-fragment-delivery')
            || !wp_script_is('wc-cart-fragments', 'registered') || wp_script_is('wc-cart-fragments', 'done')) { return; }
        $this->woocommerce_async_cart_polling_handoff_added = (bool) wp_add_inline_script('wc-cart-fragments',
            'jQuery(function(){document.querySelectorAll(\'script[data-ultracache-fragment-delivery="1"]\').forEach(function(node){var manifest;try{manifest=JSON.parse(node.textContent);}catch(error){return;}if(manifest&&manifest.version===1&&manifest.placements&&Object.values(manifest.placements).some(function(part){return part&&part.component==="woocommerce-mini-cart";})){window.wc_cart_fragments_params=void 0;}});});', 'before');
    }

    private function woocommerce_async_cart_enabled()
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-mini-cart');
        return $this->is_woocommerce_varnish_esi_adapter_available() && is_array($definition)
            && 'ajax' === ultracache_fragment_delivery_mode($definition);
    }

    private function get_woocommerce_async_cart_placeholder($token)
    {
        $placeholder = $this->get_fragment_ajax_placeholder($token);
        if (is_wp_error($placeholder)) {
            $this->woocommerce_async_cart_failed = true;
            do_action('ultracache_esi_endpoint_error', $placeholder, 'woocommerce-ajax-placement');
            return '';
        }
        $this->woocommerce_async_cart_rendered = true;
        return $placeholder;
    }

    /** Only this render's completed separation can qualify its public parent. */
    private function woocommerce_async_cart_parent_approved()
    {
        return $this->woocommerce_async_cart_rendered && !$this->woocommerce_async_cart_failed;
    }
}
