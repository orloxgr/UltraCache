/**
 * SR7 defines this predicate with ??=. Supply its stylesheet-only meaning before
 * the native loader starts: a preload fetch does not apply a stylesheet.
 */
(function () {
    'use strict';
    var tools = window._tpt = window._tpt || {};

    function identity(value) {
        try {
            var url = new URL(value, document.baseURI);
            // Match SR7's resource identity; its native loader ignores versions.
            url.hash = '';
            url.search = '';
            return url.href;
        } catch (error) {
            return String(value || '').split('#')[0].split('?')[0];
        }
    }

    if (typeof tools.isStylesheetLoaded !== 'function') { tools.isStylesheetLoaded = function (url) {
        var target = identity(url);
        var links = document.querySelectorAll('link[rel~="stylesheet"]');
        for (var index = 0; index < links.length; index++) {
            var link = links[index];
            if (identity(link.href) === target) {
                return true;
            }
        }
        return false;
    }; }
}());

/** The explicit SR7 integration selects inert image-list URLs before module registration. */
(function () {
    'use strict';
    var tools = window._tpt = window._tpt || {};
    if (tools.__ultracacheImageGate) { return; }
    var probes = {}, samples = {"webp": "data:image/webp;base64,UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v02aAA=", "avif": "data:image/avif;base64,AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADrbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAAB5pbG9jAAAAAEQAAAEAAQAAAAEAAAETAAAAFwAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAAEAAGF2MDFDb2xvcgAAAABqaXBycAAAAEtpcGNvAAAAFGlzcGUAAAAAAAAAAQAAAAEAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQABgAAAABdpcG1hAAAAAAAAAAEAAQQBAoMEAAAAH21kYXQSAAoFGAAGBCAyDBeACSSSRAAAeUzW6A=="};
    var png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    function supports(format) {
        if (!samples[format]) { return Promise.resolve(false); }
        if (probes[format]) { return probes[format]; }
        probes[format] = new Promise(function (resolve) {
            var picture = document.createElement('picture'), source = document.createElement('source'), image = new Image();
            source.type = 'image/' + format; source.srcset = samples[format]; picture.appendChild(source);
            image.onload = function () { resolve(image.currentSrc === samples[format] && image.naturalWidth > 0); };
            image.onerror = function () { resolve(false); };
            picture.appendChild(image); image.src = png;
        });
        return probes[format];
    }
    function select(chain) {
        if (!chain || typeof chain.original !== 'string') { return Promise.resolve(''); }
        return supports(chain.main).then(function (supported) {
            if (supported && chain[chain.main]) { return chain[chain.main]; }
            return supports(chain.fallback).then(function (fallback) {
                return fallback && chain[chain.fallback] ? chain[chain.fallback] : chain.original;
            });
        });
    }
    function prepare() {
        var nodes = document.querySelectorAll('image_lists img[data-ultracache-sr-images]');
        return Promise.all(Array.prototype.map.call(nodes, function (node) {
            var raw = node.getAttribute('data-ultracache-sr-images'), chains;
            try { chains = JSON.parse(raw); } catch (error) { return Promise.resolve(); }
            return Promise.all(Object.keys(chains).map(function (name) {
                if (name !== 'src' && name !== 'src2') { return Promise.resolve(); }
                var original = node.getAttribute('data-' + name);
                return select(chains[name]).then(function (url) {
                    // A provider/application update remains authoritative.
                    if (url && node.getAttribute('data-' + name) === original
                        && node.getAttribute('data-ultracache-sr-images') === raw) { node.setAttribute('data-' + name, url); }
                });
            }));
        }));
    }
    function wrap(callback) {
        if (typeof callback !== 'function') { return callback; }
        return function () {
            var args = arguments, result = callback.apply(this, args), required = args[0];
            if (!Array.isArray(required) || required.indexOf('DOM') < 0 || required.indexOf('module') < 0) { return result; }
            // Native SR7 returns a Promise; preserve its value/rejection and wait
            // for its DOM/resources before touching the provider's inert list.
            return Promise.resolve(result).then(function (value) {
                return prepare().then(function () { return value; });
            });
        };
    }
    // SR7 tools may load asynchronously after this parser-early integration.
    // Keep its undefined-before-registration contract and subsequent assignments.
    var descriptor = Object.getOwnPropertyDescriptor(tools, 'checkResources');
    if (descriptor && (descriptor.configurable === false || descriptor.get || descriptor.set)) { return; }
    var implementation = wrap(tools.checkResources);
    try {
        Object.defineProperty(tools, 'checkResources', {configurable: true, enumerable: true,
            get: function () { return implementation; }, set: function (value) { implementation = wrap(value); }});
        tools.__ultracacheImageGate = true;
    } catch (error) { /* Native provider delivery remains available. */ }
}());
