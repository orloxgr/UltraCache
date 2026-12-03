(function (window, document) {
    'use strict';

    var current = document.currentScript;
    if (!current || current.getAttribute('data-ultracache-inline-registry-dispatched') === '1') {
        return;
    }

    function decodeAttrs(value) {
        value = String(value || '');
        if (!value) {
            return {};
        }
        try {
            return JSON.parse(decodeURIComponent(escape(window.atob(value)))) || {};
        } catch (e) {
            return {};
        }
    }

    function readRegistry(key) {
        if (window.__ultracacheInlineRegistryV1 && window.__ultracacheInlineRegistryV1.entries
            && window.__ultracacheInlineRegistryV1.entries[key]) {
            return window.__ultracacheInlineRegistryV1;
        }

        var node = document.getElementById('ultracache-inline-registry-v1');
        if (!node) {
            return null;
        }

        try {
            var parsed = JSON.parse(node.textContent || '{}');
            if (!parsed || typeof parsed !== 'object' || !parsed.entries || typeof parsed.entries !== 'object') {
                return null;
            }
            window.__ultracacheInlineRegistryV1 = parsed;
            return parsed;
        } catch (e) {
            return null;
        }
    }

    var key = String(current.getAttribute('data-ultracache-inline-registry-key') || '');
    var retried = false;
    function dispatch() {
    if (current.getAttribute('data-ultracache-inline-registry-dispatched') === '1') { return; }
    var registry = readRegistry(key);
    var entry = registry && registry.entries ? registry.entries[key] : null;
    if (!key || !entry || typeof entry.code !== 'string') {
        try { current.setAttribute('data-ultracache-inline-registry-missing', '1'); } catch (e) {}
        // A parser-early dispatcher can precede the body manifest. Retry once
        // after parsing; never poll forever or execute guessed source.
        if (key && !retried && document.readyState === 'loading' && document.addEventListener) {
            retried = true;
            document.addEventListener('DOMContentLoaded', dispatch, {once: true});
        }
        return;
    }

    var script = document.createElement('script');
    var attrs = decodeAttrs(current.getAttribute('data-ultracache-inline-registry-attrs'));
    Object.keys(attrs).forEach(function (name) {
        if (!name || name === 'src' || name === 'async' || name === 'defer' || name === 'data-wp-strategy' || name.indexOf('data-ultracache-') === 0) {
            return;
        }
        try {
            script.setAttribute(name, String(attrs[name]));
        } catch (e) {}
    });

    script.setAttribute('data-ultracache-inline-registry-executed', '1');
    script.setAttribute('data-ultracache-inline-registry-key', key);
    script.setAttribute('data-ultracache-inline-fingerprint', String(entry.fingerprint || ''));
    script.setAttribute('data-ultracache-finder-bypass', '1');
    if (entry.handle) {
        script.setAttribute('data-ultracache-handle', String(entry.handle));
    }

    try {
        script.text = entry.code;
    } catch (e) {
        script.textContent = entry.code;
    }

    if (!current.parentNode) {
        return;
    }

    current.setAttribute('data-ultracache-inline-registry-dispatched', '1');
    try {
        current.parentNode.replaceChild(script, current);
        current.removeAttribute('data-ultracache-inline-registry-missing');
    } catch (error) {
        current.removeAttribute('data-ultracache-inline-registry-dispatched');
        throw error;
    }
    }
    dispatch();
}(window, document));
