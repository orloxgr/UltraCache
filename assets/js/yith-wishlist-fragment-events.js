/* Initialize selected YITH fragments through the provider's own public lifecycle. */
(function () {
    'use strict';
    if (window.ultracacheYithFragmentEvents || !window.jQuery || !window.wp || !window.wp.hooks || !window.ultracacheFragments) { return; }
    window.ultracacheYithFragmentEvents = true;
    var components = ['yith-wishlist-button', 'yith-wishlist-table'];
    function initialize() {
        window.wp.hooks.doAction('yith_wcwl_init_add_to_wishlist_components');
        window.jQuery(document).trigger('yith_wcwl_reload_after_ajax');
    }
    document.addEventListener('ultracache:fragments-ready', function (event) {
        if (event.detail && Array.isArray(event.detail.components)
            && event.detail.components.some(function (component) { return components.indexOf(component) !== -1; })) { initialize(); }
    });
    // Native mutation responses already carry their updated HTML. Initialize it
    // without issuing another UltraCache refresh or rerunning global handlers.
    window.jQuery(document.body).on('yith_wcwl_fragments_replaced', initialize);
    if (components.some(function (component) { return window.ultracacheFragments.hasRendered(component); })) { initialize(); }
}());
