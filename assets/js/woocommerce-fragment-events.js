/* Classic WooCommerce events depend on jQuery; shared fragment fetching does not. */
(function () {
    'use strict';
    if (window.ultracacheWooFragmentEvents || !window.jQuery || !window.ultracacheFragments) { return; }
    window.ultracacheWooFragmentEvents = true;
    var body = window.jQuery(document.body), component = 'woocommerce-mini-cart';
    function refreshed() { body.trigger('wc_fragments_refreshed'); }
    body.on('added_to_cart removed_from_cart updated_wc_div updated_cart_totals', function () {
        window.ultracacheFragments.refresh([component]);
    });
    document.addEventListener('ultracache:fragments-ready', function (event) {
        if (event.detail && Array.isArray(event.detail.components) && event.detail.components.indexOf(component) !== -1) { refreshed(); }
    });
    // A fast fragment may already be visible when its native event library
    // becomes available. Initialize that existing output once; do not refetch it.
    if (window.ultracacheFragments.hasRendered(component)) { refreshed(); }
}());
