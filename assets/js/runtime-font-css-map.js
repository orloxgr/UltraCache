(function () {
    'use strict';
    var debug = !!(window.ultracacheFrontendErrorReporterConfig && window.ultracacheFrontendErrorReporterConfig.enabled === true);
    if (window.__ultracacheRuntimeFontCssMap) { return; }
    window.__ultracacheRuntimeFontCssMap = 1;
    var cfg = window.ultracacheRuntimeFontCssMapConfig || {};
    var map = cfg.map || {}, metadata = cfg.integrity || {};
    var discovery = cfg.discovery, pendingSources = new Set(), generated = new Set();
    var localHosts = new Set([window.location.hostname.replace(/^www\./i, '').toLowerCase()]);
    ((discovery && discovery.localHosts) || []).forEach(function (host) { localHosts.add(String(host).replace(/^www\./i, '').toLowerCase()); });
    Object.keys(map).forEach(function (source) { try { generated.add(new URL(map[source], document.baseURI).href); } catch (error) { /* Normal rewrite retains native URL handling. */ } });
    var stats = debug ? {checks: 0, rewrites: 0, discoveries: 0, failures: []} : null;
    if (debug) { window.ultracacheRuntimeFontCssMapStats = stats; }

    function mark(key, value) {
        if (!debug) { return; }
        document.documentElement.setAttribute('data-ultracache-runtime-font-' + key, String(value));
    }
    function report(stage, source, target, error) {
        if (!debug) { return; }
        var entry = {stage: stage, url: source, target: target, message: String(error && error.message || error)};
        stats.failures.push(entry);
        try {
            if (window.ultracacheReportFrontendError) { window.ultracacheReportFrontendError('runtime-font-css-map', entry); }
            else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({helper: 'runtime-font-css-map', entry: entry}); }
        } catch (reportError) { /* Keep the local failure and continue independent fonts. */ }
        try {
            if (window.console && typeof window.console.error === 'function') {
                window.console.error('UltraCache runtime font CSS ' + stage + ': ' + source + ': ' + entry.message);
            }
        } catch (reportError) { /* The exact error remains in stats; independent sources continue. */ }
    }
    function digest(value) {
        try { return window.atob(value.replace(/-/g, '+').replace(/_/g, '/')); }
        catch (error) { return null; }
    }
    function integrityFor(node, source, target) {
        var value = String(node.getAttribute('integrity') || ''), algorithms = Object.create(null), ambiguous = /\x0B/.test(value);
        var pattern = /(^|[\x09-\x0D\x20])(sha256|sha384|sha512)-([A-Za-z0-9+\/_=-]+)((?:\?[^\x09-\x0D\x20]*)?)(?=$|[\x09-\x0D\x20])/ig;
        value.replace(pattern, function (token, prefix, algorithm, encoded) {
            var name = algorithm.toLowerCase();
            if (algorithm !== name) { ambiguous = true; }
            (algorithms[name] || (algorithms[name] = [])).push(digest(encoded));
            return token;
        });
        var names = Object.keys(algorithms);
        if (!names.length) { return null; }
        var entry = metadata[source], sourceHashes = Object.create(null), targetHashes = Object.create(null);
        if (!entry || !entry.source || !entry.target || names.some(function (name) {
            sourceHashes[name] = digest(entry.source[name]); targetHashes[name] = digest(entry.target[name]);
            return !sourceHashes[name] || !targetHashes[name];
        })) {
            report('integrity-metadata', source, target, new Error('Source/generated integrity data is unavailable. The original stylesheet retains its native integrity check.'));
            return false;
        }
        var strongest = algorithms.sha512 ? 'sha512' : algorithms.sha384 ? 'sha384' : 'sha256';
        if (!ambiguous && algorithms[strongest].indexOf(sourceHashes[strongest]) === -1) {
            report('source-integrity', source, target, new Error('The source stylesheet does not match its existing integrity hash.'));
            return false;
        }
        // Preserve algorithm spelling, separators and options: the browser owns
        // their interpretation. A valid source digest becomes a valid target
        // digest; an invalid/ignored token never becomes a new authorization.
        var collision = false;
        var updated = value.replace(pattern, function (token, prefix, algorithm, encoded, options) {
            var name = algorithm.toLowerCase(), provided = digest(encoded);
            if (provided !== sourceHashes[name]) {
                if (provided === targetHashes[name]) { collision = true; }
                return token;
            }
            var replacement = entry.target[name];
            if (/[-_]/.test(encoded)) { replacement = replacement.replace(/\+/g, '-').replace(/\//g, '_'); }
            if (encoded.indexOf('=') === -1) { replacement = replacement.replace(/=+$/, ''); }
            return prefix + algorithm + '-' + replacement + options;
        });
        if (collision) {
            report('source-integrity', source, target, new Error('An integrity token accepts the generated CSS but does not authorize its source. The original stylesheet was preserved.'));
            return false;
        }
        return updated;
    }
    function rewrite(node) {
        if (!node || node.nodeType !== 1 || String(node.tagName).toLowerCase() !== 'link'
            || !/(^|\s)stylesheet(\s|$)/i.test(node.getAttribute('rel') || '') || !node.getAttribute('href')) { return null; }
        if (debug) { stats.checks++; }
        var source;
        try { source = new URL(node.getAttribute('href'), document.baseURI).href; }
        catch (error) { return null; } // Native loading retains an invalid URL's behavior.
        if (!Object.prototype.hasOwnProperty.call(map, source) || !map[source] || source === map[source]) {
            discover(node, source);
            return null;
        }
        // A loaded sheet belongs to its author: changing href would reload it
        // and discard CSSOM edits. Prepared mappings apply before a new load.
        if (node.sheet) { return null; }
        var target = map[source], integrity = integrityFor(node, source, target);
        if (integrity === false) { return null; }
        return applyRewrite(node, source, target, integrity);
    }
    function applyRewrite(node, source, target, integrity) {
        var original = {node: node, href: node.getAttribute('href'), integrity: node.getAttribute('integrity'), hit: node.getAttribute('data-ultracache-runtime-font-rewrite-hit'), source: node.getAttribute('data-ultracache-css-source')};
        try {
            if (integrity !== null) { node.setAttribute('integrity', integrity); }
            if (original.source === null) { node.setAttribute('data-ultracache-css-source', source); }
            node.setAttribute('href', target);
            node.setAttribute('data-ultracache-runtime-font-rewrite-hit', '1');
            if (debug) { stats.rewrites++; }
            return original;
        } catch (error) { restore(original); report('rewrite-link', source, target, error); return null; }
    }
    function restore(record) {
        [['href', record.href], ['integrity', record.integrity], ['data-ultracache-runtime-font-rewrite-hit', record.hit], ['data-ultracache-css-source', record.source]].forEach(function (pair) {
            if (pair[1] === null) { record.node.removeAttribute(pair[0]); }
            else { record.node.setAttribute(pair[0], pair[1]); }
        });
    }
    function hasFontRules(sheet) {
        var stack = [sheet], visited = new WeakSet();
        while (stack.length) {
            var current = stack.pop();
            if (!current || visited.has(current)) { continue; }
            visited.add(current);
            if (current.type === CSSRule.FONT_FACE_RULE) { return true; }
            if (current.type === CSSRule.IMPORT_RULE) {
                if (/^https?:\/\/fonts\.googleapis\.com\//i.test(current.href || '')) { return true; }
                if (current.styleSheet) { stack.push(current.styleSheet); }
            } else if ('cssRules' in current) {
                var rules = current.cssRules;
                for (var i = 0; i < rules.length; i++) { stack.push(rules[i]); }
            }
        }
        return false;
    }
    function discover(node, source) {
        var sourceUrl = new URL(source);
        if (!discovery || !discovery.endpoint || !node.isConnected || generated.has(source)
            || !/^https?:$/.test(sourceUrl.protocol) || !localHosts.has(sourceUrl.hostname.replace(/^www\./i, '').toLowerCase()) || !node.sheet) { return false; }
        try { if (!hasFontRules(node.sheet)) { return false; } }
        catch (error) {
            // An opaque stylesheet still has a readable local server source.
            // The native pipeline can inspect it without changing crossorigin,
            // credentials or the browser's actual CSSOM access restrictions.
            if (!error || error.name !== 'SecurityError') { report('discover-cssom', source, '', error); return false; }
        }
        if (pendingSources.has(source)) { return true; }
        pendingSources.add(source);
        if (debug) { stats.discoveries++; }
        // The native source remains usable while its selected generated copy is
        // prepared. Independent styles and DOM insertion never await this POST.
        Promise.resolve().then(function () {
            return window.fetch(new URL(discovery.endpoint, document.baseURI).href, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({source: source, version: discovery.version, signature: discovery.signature})
            });
        }).then(function (response) {
            return response.json().then(function (body) {
                if (!response.ok) { throw new Error('HTTP ' + response.status + ': ' + (body.message || 'Runtime font CSS preparation failed.')); }
                return body;
            });
        }).then(function (body) {
            (body.warnings || []).forEach(function (warning) { report('discover-import', warning.url || source, '', new Error(warning.message)); });
            if (body.status === 'unchanged') { return; }
            if (body.status !== 'ready' || !body.target || !body.integrity) { throw new Error('Runtime font CSS preparation returned no generated result.'); }
            var targetUrl = new URL(body.target, document.baseURI);
            if (targetUrl.host === window.location.host && window.location.protocol === 'https:') { targetUrl.protocol = 'https:'; }
            var target = targetUrl.href;
            map[source] = target; metadata[source] = body.integrity; generated.add(target);
            if (node.isConnected && node.href === source && window.ultracacheApplyRuntimeFontDisplay) {
                window.ultracacheApplyRuntimeFontDisplay(node, body.displayFaces || []);
            }
            // Retain the first loaded sheet and its author edits. Later new
            // links can use this result without a second stylesheet load.
        }).catch(function (error) { report('discover-source', source, '', error); })
            .then(function () { pendingSources.delete(source); });
        return true;
    }
    window.ultracacheRuntimeFontCssPrepared = function (node) { return !!node && generated.has(node.href); };
    window.ultracacheDiscoverRuntimeFontCss = function (node) {
        if (!node || String(node.tagName).toLowerCase() !== 'link' || !/(^|\s)stylesheet(\s|$)/i.test(node.rel || '') || !node.href) { return false; }
        return discover(node, node.href);
    };
    function collect(node, records) {
        if (!node || !node.nodeType) { return; }
        var changed = rewrite(node); if (changed && records) { records.push(changed); }
        if (node.querySelectorAll) {
            Array.prototype.forEach.call(node.querySelectorAll('link[rel][href]'), function (link) {
                var child = rewrite(link); if (child && records) { records.push(child); }
            });
        }
    }
    function wrap(parent, method, multiple) {
        var original = parent && parent[method];
        if (typeof original !== 'function') { return; }
        parent[method] = function () {
            var records = [];
            for (var i = 0; i < (multiple ? arguments.length : Math.min(1, arguments.length)); i++) { collect(arguments[i], records); }
            try { return original.apply(this, arguments); }
            catch (error) {
                records.forEach(function (record) { restore(record); if (debug) { stats.rewrites--; } });
                throw error;
            }
        };
    }
    [document.head, document.body].forEach(function (parent) {
        wrap(parent, 'appendChild'); wrap(parent, 'insertBefore'); wrap(parent, 'replaceChild');
        wrap(parent, 'append', true); wrap(parent, 'prepend', true);
    });
    // Other native insertion and attribute-update paths remain observable for
    // the page's actual lifetime, without a count or time cutoff.
    var observer = new MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
            if (mutation.type === 'attributes') { rewrite(mutation.target); }
            else { Array.prototype.forEach.call(mutation.addedNodes, function (node) { collect(node); }); }
        });
    });
    observer.observe(document.documentElement, {childList: true, subtree: true, attributes: true, attributeFilter: ['href', 'rel', 'integrity']});
    document.addEventListener('load', function (event) { rewrite(event.target); }, true);
    document.addEventListener('error', function (event) {
        var node = event.target;
        if (node && node.getAttribute && node.hasAttribute('data-ultracache-runtime-font-rewrite-hit')) {
            report('stylesheet-load', node.getAttribute('data-ultracache-css-source') || node.href, node.href, new Error('The generated stylesheet could not be loaded.'));
        }
    }, true);
    mark('css-map-count', Object.keys(map).length); mark('css-map-source', cfg.source || 'empty');
    collect(document);
}());
