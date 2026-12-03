/* A captured source owns its slot in its actual document or shadow tree. */
(function () {
    'use strict';
    var config = __UC_RUNTIME_CONFIG__;
    var desktop = matchMedia(config.coverage || '(min-width:1025px)');
    if (!desktop.matches) return;
    var sources = config.sources, done = new Set(), assigned = new WeakMap(), loaded = new WeakSet(), fullApplied = new WeakSet();
    var originals = [], scanning = false, ended = false, roots = new Set(), runtimeParts = new Map();
    var hasAdopted = sources.some(function (source) { return source.kind === 'adopted'; });
    var hasTreeSources = hasAdopted || sources.some(function (source) { return (source.tree || []).length; });
    var adoptedParts = new Map(), generatedAdopted = new WeakSet(), nativeDisabled = new WeakMap(), adoptedQueued = false, adoptedHooks = [];
    var styleNonce = document.currentScript && document.currentScript.nonce;
    function shadowRoot(host) {
        var registered = document[Symbol.for('ultracache.critical.shadowRoots')];
        return host.shadowRoot || (registered && registered.get(host));
    }
    function sourceRoot(source) {
        var root = document;
        for (var step of source.tree || []) {
            var hosts = Array.from(root.querySelectorAll('*')).filter(function (node) { return node.localName === step.tag; });
            var host = step.id ? hosts.find(function (node) { return node.id === step.id; }) : hosts[step.ordinal];
            if (!host || !(root = shadowRoot(host))) return null;
        }
        return root;
    }
    function generated(node) {
        return node.hasAttribute('data-ultracache-critical-css') || node.hasAttribute('data-uc-critical-anchor') || node.hasAttribute('data-uc-critical-source');
    }
    function anchor(node) {
        return node.getAttribute('data-uc-critical-anchor') ?? node.getAttribute('data-uc-critical-source');
    }
    function watchTree(root) {
        if (roots.has(root)) return;
        roots.add(root); observer.observe(root, {childList: true, subtree: true, characterData: true});
        root.addEventListener('load', onLoad, true);
    }
    function discoverTrees() {
        watchTree(document);
        roots.forEach(function (root) {
            root.querySelectorAll('*').forEach(function (node) { var child = shadowRoot(node); if (child) watchTree(child); });
        });
    }
    function staticAnchor(root, index) {
        if (index === null || index === undefined) return null;
        return root.querySelector('[data-uc-critical-anchor="' + index + '"],[data-uc-critical-source="' + index + '"],[data-uc-critical-owner="' + index + '"]');
    }
    function ensureShadowParts() {
        sources.forEach(function (source, index) {
            if (!(source.tree || []).length || source.kind === 'adopted' || (!config.snapshot && done.has(index)) || (config.baseline && source.nativeOpaque) || (config.snapshot && source.nativeOpaque && !config.hold && done.has(index))) return;
            var root = sourceRoot(source); if (!root) return;
            watchTree(root);
            var part = runtimeParts.get(index);
            if (part && part.getRootNode() === root) return;
            if (part) part.remove();
            part = document.createElement('style');
            part.setAttribute('data-ultracache-critical-css', '1'); part.setAttribute('data-uc-critical-runtime', index);
            part.setAttribute('data-uc-critical-media', source.media || 'all');
            part.media = desktop.matches ? (source.media || 'all') : 'not all';
            if (styleNonce) part.nonce = styleNonce;
            part.textContent = source.css; runtimeParts.set(index, part);
            var before = staticAnchor(root, source.before);
            root.insertBefore(part, before || root.firstChild);
        });
    }
    function adoptedDescriptor(root) {
        var owner = root;
        while (owner) {
            var saved = adoptedHooks.find(function (entry) { return entry.owner === owner; });
            var descriptor = saved ? saved.descriptor : Object.getOwnPropertyDescriptor(owner, 'adoptedStyleSheets');
            if (descriptor) return descriptor;
            owner = Object.getPrototypeOf(owner);
        }
        return null;
    }
    function queueAdoptedScan() {
        if (!hasAdopted || ended || scanning || adoptedQueued) return;
        adoptedQueued = true;
        queueMicrotask(function () { adoptedQueued = false; scan(); });
    }
    function scanAdopted() {
        if (!hasAdopted) return;
        var groups = new Map();
        sources.forEach(function (source, index) {
            if (source.kind !== 'adopted') return;
            var root = sourceRoot(source); if (!root) return;
            if (!groups.has(root)) groups.set(root, []);
            groups.get(root).push(index);
            if (!adoptedParts.has(index) && (config.snapshot || !done.has(index))) {
                var part = new CSSStyleSheet({media: source.media || 'all'});
                generatedAdopted.add(part); part.replaceSync(source.css); adoptedParts.set(index, part);
            }
        });
        groups.forEach(function (indexes, root) {
            var descriptor = adoptedDescriptor(root), current = Array.from(Reflect.apply(descriptor.get, root, []));
            var native = current.filter(function (sheet) { return !generatedAdopted.has(sheet); });
            indexes.forEach(function (index) {
                var part = adoptedParts.get(index); if (!part) return;
                var source = sources[index], sheet = native[source.ordinal];
                part.disabled = !desktop.matches;
                if (!sheet || (source.hasRules && !sheet.cssRules.length)) return;
                if (config.snapshot) {
                    if (!nativeDisabled.has(sheet)) nativeDisabled.set(sheet, sheet.disabled);
                    sheet.disabled = desktop.matches ? true : nativeDisabled.get(sheet);
                    if (!config.hold && !config.baseline && !fullApplied.has(part)) { fullApplied.add(part); part.replaceSync(source.fullCss); }
                } else adoptedParts.delete(index);
                done.add(index);
            });
            var ordered = native.slice();
            indexes.filter(function (index) { return adoptedParts.has(index); }).sort(function (a, b) { return sources[a].ordinal - sources[b].ordinal; }).forEach(function (index) {
                var next = native[sources[index].ordinal];
                ordered.splice(next ? ordered.indexOf(next) : ordered.length, 0, adoptedParts.get(index));
            });
            if (current.length !== ordered.length || current.some(function (sheet, index) { return sheet !== ordered[index]; })) Reflect.apply(descriptor.set, root, [ordered]);
        });
    }
    function nativeNodes() {
        return Array.from(roots).flatMap(function (root) { return Array.from(root.querySelectorAll('style,link[rel~="stylesheet"]')); }).filter(function (node) { return !generated(node); });
    }
    function nextSource(node) {
        var nodes = node.getRootNode().querySelectorAll('[data-uc-critical-anchor],[data-uc-critical-source]');
        for (var next of nodes) if (node.compareDocumentPosition(next) & Node.DOCUMENT_POSITION_FOLLOWING) return Number(anchor(next));
        return null;
    }
    function locate(node, nodes, positional) {
        if (assigned.has(node)) return assigned.get(node);
        var kind = node.localName, id = node.id || '', url = kind === 'link' ? node.href : '', root = node.getRootNode();
        var found = sources.findIndex(function (source, index) {
            return !done.has(index) && sourceRoot(source) === root && source.kind === kind && ((source.id && source.id === id) || (source.url && source.url === url));
        });
        if (found < 0 && positional) {
            var before = nextSource(node);
            var ordinal = nodes.filter(function (other) { return other.getRootNode() === root && nextSource(other) === before; }).indexOf(node);
            found = sources.findIndex(function (source, index) { return !done.has(index) && sourceRoot(source) === root && source.kind === kind && source.before === before && source.ordinal === ordinal; });
        }
        if (found >= 0) assigned.set(node, found);
        return found;
    }
    function alignStaticParts() {
        roots.forEach(function (root) {
            root.querySelectorAll('[data-uc-critical-owner]').forEach(function (full) {
                var part = root.querySelector('[data-uc-critical-part="' + full.getAttribute('data-uc-critical-owner') + '"]');
                if (part && part.parentNode === full.parentNode && part.nextElementSibling !== full) full.before(part);
            });
        });
    }
    function ready(node, source) {
        if (!node.sheet) return false;
        if (source.hasImports || node.localName === 'link') return loaded.has(node);
        try { return !source.hasRules || node.sheet.cssRules.length > 0; } catch (error) { return loaded.has(node); }
    }
    function stop() {
        if (ended) return;
        ended = true; observer.disconnect(); roots.forEach(function (root) { root.removeEventListener('load', onLoad, true); });
        document.removeEventListener('ultracache-critical-shadow', onShadow); desktop.removeEventListener('change', scan);
        originals.forEach(function (entry) { if (entry.owner[entry.name] === entry.wrapper) entry.owner[entry.name] = entry.original; });
        adoptedHooks.forEach(function (entry) {
            var current = Object.getOwnPropertyDescriptor(entry.owner, 'adoptedStyleSheets');
            if (current.get === entry.hook.get && current.set === entry.hook.set) Object.defineProperty(entry.owner, 'adoptedStyleSheets', entry.descriptor);
        });
    }
    function scan() {
        if (scanning || ended) return;
        scanning = true;
        try {
            discoverTrees(); ensureShadowParts();
            roots.forEach(function (root) { root.querySelectorAll('[data-uc-critical-runtime]').forEach(function (part) {
                var media = desktop.matches ? part.getAttribute('data-uc-critical-media') : 'not all'; if (part.media !== media) part.media = media;
            }); });
            alignStaticParts(); scanAdopted();
            var nodes = nativeNodes();
            nodes.forEach(function (node) { locate(node, nodes, false); });
            nodes.forEach(function (node) {
                var index = locate(node, nodes, true); if (index < 0) return;
                var source = sources[index], root = node.getRootNode();
                var part = root.querySelector('[data-uc-critical-runtime="' + index + '"]');
                if (part && part.parentNode === node.parentNode && part.nextElementSibling !== node) node.before(part);
                if (!ready(node, source)) return;
                if (config.snapshot && source.nativeOpaque) {
                    if (config.hold) node.sheet.disabled = true;
                    else if (part) part.remove();
                } else if (config.snapshot) {
                    if (!nativeDisabled.has(node.sheet)) nativeDisabled.set(node.sheet, node.sheet.disabled);
                    node.sheet.disabled = desktop.matches ? true : nativeDisabled.get(node.sheet);
                    if (!config.hold && !config.baseline && part && !fullApplied.has(part)) { fullApplied.add(part); part.textContent = source.fullCss; }
                } else if (part) part.remove();
                done.add(index);
            });
            if (!config.snapshot && done.size === sources.length && document.readyState !== 'loading') stop();
        } finally { scanning = false; }
    }
    function onLoad(event) {
        if (event.target.matches && event.target.matches('style,link[rel~="stylesheet"]')) { loaded.add(event.target); scan(); }
        else if (hasAdopted && event.target.localName === 'script') scan();
    }
    function onShadow(event) { if (event.detail && event.detail.host) watchTree(event.detail); scan(); }
    function stylesheetMutation(record) {
        // Ordinary widget text/images do not change a stylesheet owner. Keep
        // full discovery for captured shadow/adopted trees and actual CSS nodes.
        if (record.target.nodeType === 1 && record.target.localName === 'style') return true;
        if (record.type === 'characterData') return record.target.parentElement && record.target.parentElement.localName === 'style';
        return Array.from(record.addedNodes).concat(Array.from(record.removedNodes)).some(function (node) {
            return node.nodeType === 1 && (node.matches('style,link,[data-uc-critical-anchor],[data-uc-critical-source],[data-uc-critical-owner]')
                || node.querySelector('style,link,[data-uc-critical-anchor],[data-uc-critical-source],[data-uc-critical-owner]'));
        });
    }
    var observer = new MutationObserver(function (records) {
        if (hasTreeSources || records.some(stylesheetMutation)) scan();
    });
    watchTree(document);
    document.addEventListener('ultracache-critical-shadow', onShadow);
    desktop.addEventListener('change', scan);
    ['insertRule', 'deleteRule', 'addRule', 'removeRule'].concat(hasAdopted ? ['replaceSync', 'replace'] : []).forEach(function (name) {
        var owner = CSSStyleSheet.prototype, original = owner[name];
        if (typeof original !== 'function') return;
        var wrapper = function () {
            var result = Reflect.apply(original, this, arguments), node = this.ownerNode;
            if (node && !generated(node) && (config.snapshot || (assigned.has(node) ? !done.has(assigned.get(node))
                : sources.some(function (source, index) { return !done.has(index) && source.kind === node.localName && sourceRoot(source) === node.getRootNode(); })))) scan();
            else if (hasAdopted && !node && !generatedAdopted.has(this)) {
                if (name === 'replace') return result.then(function (sheet) { queueMicrotask(queueAdoptedScan); return sheet; });
                queueAdoptedScan();
            }
            return result;
        };
        originals.push({owner: owner, name: name, original: original, wrapper: wrapper}); owner[name] = wrapper;
    });
    if (hasAdopted) {
        [Document.prototype, ShadowRoot.prototype].forEach(function (owner) {
            while (owner && !Object.getOwnPropertyDescriptor(owner, 'adoptedStyleSheets')) owner = Object.getPrototypeOf(owner);
            if (!owner || adoptedHooks.some(function (entry) { return entry.owner === owner; })) return;
            var descriptor = Object.getOwnPropertyDescriptor(owner, 'adoptedStyleSheets');
            var hook = {
                get: function () { var value = Reflect.apply(descriptor.get, this, []); queueAdoptedScan(); return value; },
                set: function (value) { var result = Reflect.apply(descriptor.set, this, [value]); scan(); return result; }
            };
            adoptedHooks.push({owner: owner, descriptor: descriptor, hook: hook});
            Object.defineProperty(owner, 'adoptedStyleSheets', Object.assign({}, descriptor, hook));
        });
    }
    document.addEventListener('DOMContentLoaded', scan, {once: true});
    scan();
})();
