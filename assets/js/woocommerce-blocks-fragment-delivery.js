(function () {
    'use strict';
    var component = 'woocommerce-block-mini-cart', revision = 0, ready;
    var unlock = 'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';
    function nativeReady(api) {
        function available() { return typeof api.store('woocommerce/mini-cart', {}, {lock: unlock}).actions.openDrawer === 'function'; }
        if (available()) { return Promise.resolve(); }
        var handle = 'woocommerce/mini-cart-js-module';
        function script() { return document.getElementById(handle) || document.querySelector('script[data-ultracache-handle="' + handle + '"]'); }
        if (!script()) { return Promise.reject(new Error('The native mini-cart module is unavailable')); }
        return new Promise(function (resolve, reject) {
            function remove() { document.removeEventListener('load', settled, true); document.removeEventListener('error', settled, true); window.removeEventListener('load', completed); }
            function loaded() { remove(); if (available()) { resolve(); } else { reject(new Error('The native mini-cart module did not initialize')); } }
            function failed() { remove(); reject(new Error('The native mini-cart module could not load')); }
            function settled(event) {
                var target = event.target;
                if (!target || target.tagName !== 'SCRIPT' || (target.id !== handle && target.getAttribute('data-ultracache-handle') !== handle)) { return; }
                if (event.type === 'load') { loaded(); } else { failed(); }
            }
            function completed() {
                if (available()) { remove(); resolve(); }
                else {
                    var current = script(), state = current && current.getAttribute('data-ultracache-load-state');
                    // A registered DELAY placeholder has no live id and is
                    // replaced at release. Observe its actual script event;
                    // window.load does not mean that deferred work completed.
                    if (state === 'error' || state === 'not-inserted'
                        || (current && current.type === 'module' && current.hasAttribute('src') && state !== 'loading' && state !== 'pending')) { failed(); }
                }
            }
            document.addEventListener('load', settled, true); document.addEventListener('error', settled, true);
            window.addEventListener('load', completed, {once: true});
            if (document.readyState === 'complete') { completed(); }
        });
    }
    function dependencies() {
        if (!ready) {
            ready = import('@wordpress/interactivity').then(function (api) {
                var core = api.privateApis('I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WordPress.');
                if (typeof core.render !== 'function' || typeof core.toVdom !== 'function' || typeof core.getRegionRootFragment !== 'function') {
                    throw new Error('Scoped native Interactivity rendering is unavailable');
                }
                return Promise.all([core.initialVdomPromise, nativeReady(api)]).then(function () { return {api: api, core: core}; });
            });
        }
        return ready;
    }
    function between(slot) {
        var range = document.createRange(); range.setStartAfter(slot.start); range.setEndBefore(slot.end); return range;
    }
    window.ultracacheFragments.register(component, {
        snapshot: function () { return revision; },
        prepare: async function (updates, snapshot) {
            var native = await dependencies(), data = null, dataSlot = null, regions = [], inline = [];
            updates.forEach(function (update) {
                var content = between(update.slot).createContextualFragment(update.result.html);
                var envelope = content.querySelector('script[id="wp-script-module-data-@wordpress/interactivity"]');
                if (envelope) {
                    if (data) { throw new Error('Repeated native module data'); }
                    data = JSON.parse(envelope.textContent); dataSlot = update.slot; return;
                }
                var root = content.firstElementChild;
                if (root && root.matches('[data-wp-interactive="woocommerce/mini-cart"]')
                    && (root.classList.contains('wc-block-mini-cart') || root.classList.contains('wc-block-components-drawer__screen-overlay'))) {
                    regions.push({slot: update.slot, next: root}); return;
                }
                if (root && root.matches('script[id="wc-settings-js-before"],script[id="wc-blocks-middleware-js-before"]')) {
                    inline.push({slot: update.slot, content: content}); return;
                }
                throw new Error('Unknown native mini-cart bundle part');
            });
            if (!data || !data.state || !data.state.woocommerce || !data.state.woocommerce.cart || regions.length < 2) {
                throw new Error('Incomplete native mini-cart bundle');
            }
            var config = window.ultracacheWooBlocksFragmentConfig;
            if (!config || !Array.isArray(config.namespaces)) { throw new Error('Native component ownership is unavailable'); }
            var configs = [];
            config.namespaces.forEach(function (name) {
                if (!data.config || !data.config[name]) { return; }
                var current = native.api.getConfig(name);
                if (current !== native.api.getConfig(name)) { throw new Error('A native component configuration was not bootstrapped'); }
                configs.push({target: current, value: data.config[name]});
            });
            return {native: native, data: data, dataSlot: dataSlot, regions: regions, inline: inline, configs: configs, snapshot: snapshot};
        },
        apply: function (plan) {
            // A native mutation already owns its newer UI. A late pre-mutation
            // fragment must not overwrite that state or close its live drawer.
            if (plan.snapshot !== revision && window.ultracacheFragments.hasRendered(component)) { return []; }
            var api = plan.native.api, core = plan.native.core, inserted = [];
            var cart = api.store('woocommerce', {}, {lock: unlock}).state;
            cart.cart = plan.data.state.woocommerce.cart;
            var products = api.store('woocommerce/products', {}, {lock: unlock}).state;
            ['products', 'productVariations'].forEach(function (field) {
                if (plan.data.state['woocommerce/products'] && plan.data.state['woocommerce/products'][field]) {
                    products[field] = Object.assign({}, products[field], plan.data.state['woocommerce/products'][field]);
                }
            });
            plan.configs.forEach(function (entry) { Object.assign(entry.target, entry.value); });
            between(plan.dataSlot).deleteContents();
            plan.regions.forEach(function (region) {
                var range = between(region.slot), current = region.slot.start.nextElementSibling;
                if (!current || current === region.slot.end || !current.matches('[data-wp-interactive="woocommerce/mini-cart"]')) {
                    range.deleteContents(); range.insertNode(region.next); current = region.next;
                }
                var root = core.getRegionRootFragment(current); core.render(core.toVdom(region.next), root);
                inserted = inserted.concat(Array.from(root.childNodes));
            });
            plan.inline.forEach(function (entry) {
                var nodes = Array.from(entry.content.childNodes), range = between(entry.slot);
                range.deleteContents(); range.insertNode(entry.content); inserted = inserted.concat(nodes);
            });
            return inserted;
        }
    });
    ['wc-blocks_added_to_cart', 'wc-blocks_removed_from_cart'].forEach(function (name) {
        document.addEventListener(name, function () {
            ++revision;
            if (!window.ultracacheFragments.hasRendered(component)) { window.ultracacheFragments.refresh([component]); }
        });
    });
}());
