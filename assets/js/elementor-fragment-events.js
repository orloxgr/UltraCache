/* The selected Elementor integration initializes only Ajax-owned new elements. */
(function () {
    'use strict';
    if (window.ultracacheElementorFragmentEvents || !window.jQuery || !window.ultracacheFragments) { return; }
    window.ultracacheElementorFragmentEvents = true;
    var initialized = new WeakSet(), connected = null;

    function remember(scope) {
        var node = scope && (scope.nodeType === 1 ? scope : scope[0]);
        if (node) { initialized.add(node); }
    }
    function rememberNativeDocuments(frontend) {
        // Elementor's document snapshot owns its initial scheduled callbacks.
        // Do not initialize those nodes again while its native timers are pending.
        Object.values(frontend.documentsManager.documents || {}).forEach(function (document) {
            var elements = document.elements && document.elements.$elements;
            if (elements && typeof elements.each === 'function') {
                elements.each(function (_, element) { remember(element); });
            }
        });
    }
    function connect() {
        var frontend = window.elementorFrontend;
        if (!frontend || !frontend.hooks || !frontend.elementsHandler
            || typeof frontend.elementsHandler.runReadyTrigger !== 'function') { return null; }
        if (connected !== frontend) {
            connected = frontend;
            frontend.hooks.addAction('frontend/element_ready/global', remember);
            frontend.on('components:init', synchronize);
        }
        if (!frontend.documentsManager) { return null; }
        rememberNativeDocuments(frontend);
        return frontend;
    }
    function initialize(nodes) {
        var frontend = connect();
        if (!frontend) { return; }
        var elements = new Set();
        nodes.forEach(function (node) {
            if (!node || node.nodeType !== 1 || !node.isConnected) { return; }
            if (node.matches('.elementor-element')) { elements.add(node); }
            node.querySelectorAll('.elementor-element').forEach(function (element) { elements.add(element); });
        });
        elements.forEach(function (element) {
            if (initialized.has(element)) { return; }
            initialized.add(element);
            try { frontend.elementsHandler.runReadyTrigger(window.jQuery(element)); }
            catch (error) {
                initialized.delete(element);
                // Preserve the native exception without abandoning other parts.
                window.setTimeout(function () { throw error; }, 0);
            }
        });
    }
    function synchronize() { initialize(window.ultracacheFragments.renderedNodes()); }
    document.addEventListener('ultracache:fragments-ready', function (event) {
        initialize(event.detail && Array.isArray(event.detail.nodes) ? event.detail.nodes : []);
    });
    window.jQuery(window).on('elementor/frontend/init.ultracacheFragments', function () { connect(); });
    // A completed fragment can precede this bridge or the provider itself.
    synchronize();
}());
