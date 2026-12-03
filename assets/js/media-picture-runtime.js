(function () {
    'use strict';
    if (window.ultracacheMediaPictureRuntime || !window.MutationObserver) { return; }
    window.ultracacheMediaPictureRuntime = true;
    var marker = 'data-ultracache-picture-binding';
    var imageSelector = 'img[data-ultracache-picture-image]';
    var bindings = new WeakMap();
    var urlNames = ['src', 'data-src', 'data-lazy-src', 'data-lazyload'];
    var setNames = ['srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset'];
    var boundaryNames = ['type', 'media', 'sizes', 'width', 'height'];
    var names = urlNames.concat(setNames, boundaryNames);

    // imagesLoaded's detached IMG probe otherwise fetches the fallback before
    // a lazy PICTURE has currentSrc. Preserve its existing probe/event lifecycle
    // with the same native source family; never change the displayed element.
    function bindImageProbes() {
        var library = window.imagesLoaded, prototype = library && library.prototype;
        if (!prototype || typeof prototype.addImage !== 'function' || prototype.ultracachePictureProbes) { return; }
        var addImage = prototype.addImage;
        prototype.ultracachePictureProbes = true;
        prototype.addImage = function () {
            if (!Array.isArray(this.images)) { return addImage.apply(this, arguments); }
            var start = this.images.length, result = addImage.apply(this, arguments);
            this.images.slice(start).forEach(function (probe) {
                var check = probe.check;
                if (typeof check !== 'function') { return; }
                probe.check = function () {
                    var image = this.img, picture = image && image.parentElement;
                    if (!image || !image.matches(imageSelector) || !picture || picture.tagName !== 'PICTURE'
                        || image.currentSrc || typeof this.getIsImageComplete !== 'function' || this.getIsImageComplete()
                        || typeof this.handleEvent !== 'function' || typeof this.unbindEvents !== 'function') {
                        return check.apply(this, arguments);
                    }
                    var width = image.getBoundingClientRect().width;
                    var auto = image.loading === 'lazy' && width > 0;
                    var wrapper = document.createElement('picture');
                    directSources(picture).forEach(function (source) {
                        var copy = source.cloneNode(false);
                        if (auto && /^auto(?:\s*,|$)/i.test(copy.sizes)) { copy.sizes = width + 'px'; }
                        wrapper.appendChild(copy);
                    });
                    var proxy = this.proxyImage = new Image();
                    ['crossorigin', 'referrerpolicy', 'width', 'height', 'sizes', 'fetchpriority'].forEach(function (name) {
                        var value = image.getAttribute(name);
                        if (value !== null) { proxy.setAttribute(name, name === 'sizes' && auto && /^auto(?:\s*,|$)/i.test(value) ? width + 'px' : value); }
                    });
                    proxy.addEventListener('load', this); proxy.addEventListener('error', this);
                    image.addEventListener('load', this); image.addEventListener('error', this);
                    // Sources precede the probe before assigning fallback URLs,
                    // so the browser never observes an orphan fallback IMG.
                    wrapper.appendChild(proxy);
                    if (image.hasAttribute('srcset')) { proxy.srcset = image.srcset; }
                    proxy.src = image.src;
                };
            });
            return result;
        };
    }
    bindImageProbes();
    document.addEventListener('load', function (event) {
        if (event.target && event.target.tagName === 'SCRIPT') { bindImageProbes(); }
    }, true);

    function binding(node) {
        var raw = node.getAttribute(marker), stored = bindings.get(node);
        if (stored && stored.raw === raw) { return stored.value; }
        var value = null;
        try {
            value = JSON.parse(raw);
            if (!value || !value.original || !value.written) { value = null; }
        } catch (error) { /* Only producer-bound sources are managed. */ }
        bindings.set(node, {raw: raw, value: value});
        return value;
    }
    function normalize(value, urls) {
        value = String(value || '').trim();
        if (urls && value) {
            try { return new URL(value, document.baseURI).href; } catch (error) { return value; }
        }
        return value.replace(/\s+/g, ' ');
    }
    function familyChanged(node, data, fields, urls) {
        var expected = new Set(), current = [];
        fields.forEach(function (name) {
            [data.original[name], data.written[name]].forEach(function (value) {
                if (typeof value === 'string' && value.trim()) { expected.add(normalize(value, urls)); }
            });
            var value = node.getAttribute(name);
            if (value && !(urls && /^(?:data:|about:)/i.test(value.trim()))) { current.push(normalize(value, urls)); }
        });
        if (!current.length) {
            // Lazy loaders may move an attribute within its family, but deleting
            // a complete live/deferred source family is an authored change.
            return expected.size > 0 && fields.some(function (name) {
                var value = data.written[name];
                return value && !(urls && /^(?:data:|about:)/i.test(value.trim()));
            });
        }
        return current.some(function (value) { return !expected.has(value); });
    }
    function changed(node, data) {
        return data && (familyChanged(node, data, urlNames, true) || familyChanged(node, data, setNames, false));
    }
    function directSources(picture) {
        return Array.prototype.filter.call(picture.children, function (node) { return node.tagName === 'SOURCE'; });
    }
    function imageIn(picture) {
        return Array.prototype.find.call(picture.children, function (node) { return node.matches(imageSelector); });
    }
    function retire(image, picture) {
        directSources(picture).forEach(function (source) {
            var kind = source.getAttribute('data-ultracache-picture-source');
            if (kind === 'generated') { source.remove(); return; }
            if (kind !== 'authored') { return; }
            var data = binding(source);
            if (data) {
                names.forEach(function (name) {
                    var original = data.original[name], written = data.written[name];
                    // Restore only our own unchanged edit. An application's new
                    // value belongs to the application, including removal.
                    if (original !== written && source.getAttribute(name) === (written === undefined ? null : written)) {
                        if (original === undefined) { source.removeAttribute(name); }
                        else { source.setAttribute(name, original); }
                    }
                });
            }
            source.removeAttribute('data-ultracache-picture-source'); source.removeAttribute(marker);
        });
        image.removeAttribute('data-ultracache-picture-image'); image.removeAttribute(marker);
        picture.removeAttribute('data-ultracache-picture');
    }
    function reconcile(image) {
        var picture = image.parentElement;
        if (!picture || picture.tagName !== 'PICTURE') { return; }
        var data = binding(image), stale = changed(image, data);
        directSources(picture).forEach(function (source) {
            if (source.getAttribute('data-ultracache-picture-source') === 'authored') {
                var sourceData = binding(source);
                if (changed(source, sourceData) || sourceData && boundaryNames.some(function (name) {
                    var written = sourceData.written[name];
                    return source.getAttribute(name) !== (written === undefined ? null : written);
                })) { stale = true; }
            }
        });
        if (stale) { retire(image, picture); return; }
        // IMG sizes changes must also affect sources derived from that IMG;
        // independently authored art-direction sources retain their own sizes.
        directSources(picture).forEach(function (source) {
            if (source.getAttribute('data-ultracache-picture-from') !== 'image') { return; }
            ['sizes', 'width', 'height'].forEach(function (name) {
                var value = image.getAttribute(name);
                if (value === null) { source.removeAttribute(name); }
                else if (source.getAttribute(name) !== value) { source.setAttribute(name, value); }
            });
        });
    }
    function scan(root) {
        if (root.nodeType === 1 && root.matches(imageSelector)) { reconcile(root); }
        if (root.querySelectorAll) { root.querySelectorAll(imageSelector).forEach(reconcile); }
    }
    var observer = new MutationObserver(function (records) {
        var pending = new Set();
        records.forEach(function (record) {
            if (record.type === 'attributes') {
                var target = record.target;
                if (target.matches(imageSelector)) { pending.add(target); }
                else if (target.tagName === 'SOURCE' && target.getAttribute('data-ultracache-picture-source') === 'authored'
                    && target.parentElement && target.parentElement.tagName === 'PICTURE') {
                    var image = imageIn(target.parentElement); if (image) { pending.add(image); }
                }
            } else {
                record.addedNodes.forEach(function (node) {
                    if (node.nodeType !== 1) { return; }
                    if (node.tagName === 'SOURCE' && !node.hasAttribute('data-ultracache-picture-source')
                        && record.target.tagName === 'PICTURE') {
                        var image = imageIn(record.target); if (image) { retire(image, record.target); }
                    }
                    scan(node);
                });
            }
        });
        pending.forEach(function (image) { if (image.matches(imageSelector)) { reconcile(image); } });
    });
    observer.observe(document, {subtree: true, childList: true, attributes: true, attributeFilter: names});
    scan(document);
})();
