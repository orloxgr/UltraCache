(function () {
    'use strict';
    if (window.ultracacheFragments) { return; }
    var groups = new Map(), manifests = new WeakSet(), starts = new WeakSet(), handlers = new Map(), scanQueued = false;
    function notifyState() { document.dispatchEvent(new CustomEvent('ultracache:fragments-state')); }
    function report(error, stage) {
        var config = window.ultracacheFrontendErrorReporterConfig;
        if (!config || config.enabled !== true) { return; }
        var entry = {stage: stage, message: String(error && error.message || error)};
        if (typeof window.ultracacheReportFrontendError === 'function') { window.ultracacheReportFrontendError('fragment-delivery', entry); }
        else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({helper: 'fragment-delivery', entry: entry}); }
    }
    function endpoint(value) {
        if (typeof value !== 'string' || value.charAt(0) !== '/') { throw new Error('Invalid fragment endpoint'); }
        var url = new URL(value, location.href);
        if (url.origin !== location.origin) { throw new Error('Invalid fragment origin'); }
        return url.href;
    }
    function active(group) { return group.slots.filter(function (slot) { return slot.activated && slot.start.isConnected && slot.end.isConnected; }); }
    function failure(slot, code) {
        if (!slot.start.isConnected || !slot.end.isConnected) { return; }
        slot.rendered = false;
        slot.error = code;
        var previous = slot.end.previousElementSibling;
        if (previous && previous.hasAttribute('data-ultracache-fragment-error')) { previous.remove(); }
        var error = document.createElement('span');
        error.setAttribute('role', 'alert'); error.setAttribute('data-ultracache-fragment-error', code);
        error.textContent = slot.errorText;
        slot.end.before(error);
        notifyState();
    }
    async function apply(group, results, revision, snapshots, expected) {
        if (revision !== group.revision) { return; }
        var rows = new Map();
        results.forEach(function (row) {
            if (!row || typeof row.url !== 'string' || rows.has(row.url) || !expected.has(row.url)
                || !Number.isInteger(row.status) || (row.status === 200 && typeof row.html !== 'string')
                || (row.status !== 200 && (!row.error || typeof row.error.code !== 'string'))) {
                throw new Error('Invalid fragment result');
            }
            rows.set(row.url, row);
        });
        if (rows.size !== expected.size) { throw new Error('Incomplete fragment response'); }
        var slots = active(group).filter(function (slot) { return expected.has(slot.url); });
        slots.forEach(function (slot) { slot.dirty = false; });
        var inserted = [], components = new Set(), emitted = group.emitted, custom = new Map();
        slots.forEach(function (slot) {
            if (!handlers.has(slot.component)) { return; }
            if (!custom.has(slot.component)) { custom.set(slot.component, []); }
            custom.get(slot.component).push({slot: slot, result: rows.get(slot.url)});
        });
        var prepared = await Promise.all(Array.from(custom, function (entry) {
            var id = entry[0], updates = entry[1];
            if (updates.some(function (update) { return update.result.status !== 200; })) {
                return {id: id, updates: updates, error: new Error('A component bundle is incomplete')};
            }
            return Promise.resolve(handlers.get(id).prepare(updates, snapshots.get(id)))
                .then(function (plan) { return {id: id, updates: updates, plan: plan}; })
                .catch(function (error) { return {id: id, updates: updates, error: error}; });
        }));
        if (revision !== group.revision) { return; }
        prepared.forEach(function (entry) {
            try {
                if (entry.error) { throw entry.error; }
                var nodes = handlers.get(entry.id).apply(entry.plan);
                if (!Array.isArray(nodes)) { throw new Error('Invalid component insertion result'); }
                inserted = inserted.concat(nodes); components.add(entry.id);
                entry.updates.forEach(function (update) { update.slot.rendered = true; delete update.slot.error; update.slot.renderedAt = performance.now(); });
            } catch (error) {
                entry.updates.forEach(function (update) { failure(update.slot, update.result.error && update.result.error.code || 'renderer-failed'); });
                report(error, 'component-insertion');
            }
        });
        slots.forEach(function (slot) {
            if (custom.has(slot.component)) { return; }
            var row = rows.get(slot.url);
            if (row.status !== 200) { failure(slot, row.error.code); return; }
            var range = document.createRange(); range.setStartAfter(slot.start); range.setEndBefore(slot.end);
            var content = range.createContextualFragment(row.html);
            // A full HTML document implicitly closes an LI before another LI.
            // Fragment parsing has no open outer LI to close. For a slot that
            // owns its entire LI host, preserve that native sibling boundary
            // without reparsing/replacing the surrounding menu or its listeners.
            var host = slot.start.parentElement;
            if (host && host.localName === 'li' && slot.end.parentNode === host
                && Array.from(content.childNodes).some(function (node) { return node.nodeType === 1 && node.localName === 'li'; })
                && Array.from(content.childNodes).every(function (node) {
                    return node.nodeType === 8 || (node.nodeType === 3 && !node.textContent.trim())
                        || (node.nodeType === 1 && node.localName === 'li');
                })) {
                var siblings = Array.from(host.childNodes), begin = siblings.indexOf(slot.start), end = siblings.indexOf(slot.end);
                if (siblings.slice(0, begin).concat(siblings.slice(end + 1)).every(function (node) {
                    return node.nodeType === 3 && !node.textContent.trim();
                })) {
                    range.deleteContents();
                    host.after(slot.start, slot.end);
                    range.setStartAfter(slot.start); range.setEndBefore(slot.end);
                }
            }
            // Repeated placements share one result. Do not execute the same
            // result's executable scripts again for each identical occurrence.
            if (emitted.has(slot.url)) {
                content.querySelectorAll('script').forEach(function (script) {
                    var type = (script.getAttribute('type') || '').trim().toLowerCase();
                    if (!type || type === 'module' || /^(?:text|application)\/(?:java|ecma)script$/.test(type)) { script.remove(); }
                });
            }
            emitted.add(slot.url);
            var nodes = Array.from(content.childNodes);
            range.deleteContents(); range.insertNode(content);
            slot.rendered = true;
            delete slot.error;
            slot.renderedAt = performance.now();
            inserted = inserted.concat(nodes); components.add(slot.component);
        });
        document.dispatchEvent(new CustomEvent('ultracache:fragments-ready', {detail: {nodes: inserted, components: Array.from(components)}}));
        notifyState();
    }
    function fetchGroup(group) {
        if (group.running) { return; }
        var pending = active(group).filter(function (slot) { return slot.dirty; });
        if (!pending.length) { return; }
        var revision = group.revision, snapshots = new Map(), expected = new Set(pending.map(function (slot) { return slot.url; }));
        pending.forEach(function (slot) { slot.dirty = false; });
        group.running = true;
        handlers.forEach(function (handler, id) { snapshots.set(id, handler.snapshot ? handler.snapshot() : null); });
        var missing = new Set(Array.from(expected).filter(function (url) { return !group.results.has(url); })), work;
        if (!missing.size) { work = Promise.resolve([]); }
        else if (group.batch) {
            var request = endpoint(group.batch);
            if (group.subset) {
                var indices = Array.from(missing, function (url) { return group.indices.get(url); }).sort(function (a, b) { return a - b; });
                if (indices.some(function (index) { return !Number.isSafeInteger(index) || index < 0; })) { throw new Error('Invalid fragment subset'); }
                request += '&ultracache_fragment_subset=' + indices.join(',');
            } else {
                // Legacy integrations execute the complete immediate batch.
                missing = new Set(group.urls);
            }
            work = fetch(request, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})
                .then(function (response) {
                    if (!response.ok) { throw new Error('Fragment request returned HTTP ' + response.status); }
                    return response.json();
                }).then(function (data) {
                    if (!data || data.schemaVersion !== 1 || !Array.isArray(data.results)) { throw new Error('Invalid fragment response'); }
                    return data.results;
                });
        } else {
            work = Promise.all(Array.from(missing, function (url) {
                return fetch(endpoint(url), {credentials: 'omit', cache: 'no-store', headers: {Accept: 'text/html'}})
                    .then(function (response) {
                        if (response.status !== 200) { return {url: url, status: response.status, error: {code: 'renderer-failed'}}; }
                        return response.text().then(function (html) { return {url: url, status: 200, html: html}; });
                    });
            }));
        }
        work.then(function (results) {
            if (revision !== group.revision) { return; }
            var received = new Set();
            results.forEach(function (row) {
                if (!row || !missing.has(row.url) || received.has(row.url)) { throw new Error('Unexpected fragment result'); }
                received.add(row.url);
            });
            if (received.size !== missing.size) { throw new Error('Incomplete fragment response'); }
            // In-document results allow repeated placements activated later to
            // reuse this response. Explicit refresh retires these results.
            results.forEach(function (row) { group.results.set(row.url, row); group.emitted.delete(row.url); });
            return apply(group, Array.from(expected, function (url) { return group.results.get(url); }), revision, snapshots, expected);
        }).catch(function (error) {
            if (revision === group.revision) { pending.forEach(function (slot) { failure(slot, 'renderer-failed'); }); }
            report(error, 'fragment-request');
        }).finally(function () {
            group.running = false;
            if (active(group).some(function (slot) { return slot.dirty; })) { queueMicrotask(function () { fetchGroup(group); }); }
        });
    }
    function refresh(components) {
        groups.forEach(function (group) {
            var slots = active(group).filter(function (slot) { return !components || components.indexOf(slot.component) !== -1; });
            if (!slots.length) { return; }
            // An in-flight group revision is retired as a whole; restore every
            // uncompleted active placement so a concurrent update cannot lose it.
            ++group.revision;
            active(group).forEach(function (slot) {
                if (!slot.rendered || slots.indexOf(slot) !== -1) { slot.dirty = true; delete slot.error; group.results.delete(slot.url); }
            });
            fetchGroup(group);
        });
    }
    var viewportObserver = null, viewportCallbacks = new Map(), loadCallbacks = [], loadBound = false;
    function afterPageLoad(callback) {
        if (document.readyState === 'complete') { callback(); return; }
        loadCallbacks.push(callback);
        if (loadBound) { return; }
        loadBound = true;
        // One native load listener activates its members together. Separate
        // listeners permit a microtask checkpoint/request between each member.
        window.addEventListener('load', function () {
            var callbacks = loadCallbacks; loadCallbacks = [];
            callbacks.forEach(function (activate) { activate(); });
        }, {once: true});
    }
    function schedulePart(slot, group, timing) {
        timing = timing || {trigger: 'immediate', delayMs: 0};
        if (['immediate', 'load', 'viewport'].indexOf(timing.trigger) === -1
            || !Number.isInteger(timing.delayMs) || timing.delayMs < 0 || timing.delayMs > 2147483647) { throw new Error('Invalid fragment timing'); }
        if (group.batch && !group.subset && (timing.trigger !== 'immediate' || timing.delayMs)) { throw new Error('Fragment subset transport is unavailable'); }
        function activate() {
            if (slot.activated || !slot.start.isConnected || !slot.end.isConnected) { return; }
            slot.activated = true; slot.dirty = true;
            queueMicrotask(function () { fetchGroup(group); });
        }
        var triggered = false;
        function trigger() {
            if (triggered) { return; } triggered = true;
            if (timing.delayMs) { window.setTimeout(activate, timing.delayMs); } else { activate(); }
        }
        function afterLoad() {
            afterPageLoad(trigger);
        }
        if (timing.trigger === 'immediate') { trigger(); }
        else if (timing.trigger === 'load') { afterLoad(); }
        else if (!('IntersectionObserver' in window)) { afterLoad(); }
        else {
            if (!viewportObserver) {
                viewportObserver = new IntersectionObserver(function (entries) {
                    entries.forEach(function (entry) {
                        if (!entry.isIntersecting) { return; }
                        var callbacks = viewportCallbacks.get(entry.target) || [];
                        viewportCallbacks.delete(entry.target); viewportObserver.unobserve(entry.target);
                        callbacks.forEach(function (callback) { callback(); });
                    });
                }, {rootMargin: '200px'});
            }
            var target = slot.start.nextElementSibling;
            if (!target || target === slot.end) { afterLoad(); return; }
            var callbacks = viewportCallbacks.get(target) || [];
            callbacks.push(trigger); viewportCallbacks.set(target, callbacks); viewportObserver.observe(target);
        }
    }
    function newGroup(batch, subset) {
        return {batch: batch, subset: subset, slots: [], urls: new Set(), indices: new Map(),
            results: new Map(), emitted: new Set(), revision: 0, running: false};
    }
    function scan() {
        scanQueued = false;
        var pending = Array.from(document.querySelectorAll('script[data-ultracache-fragment-delivery="1"]'))
            .filter(function (node) { return !manifests.has(node); });
        if (!pending.length) { return; }
        // Comments delimit owned ranges without becoming CSS element children.
        // Index once for the new manifests, not on every part or DOM mutation.
        var markers = new Map(), walker = document.createTreeWalker(document.documentElement, NodeFilter.SHOW_COMMENT), marker;
        while ((marker = walker.nextNode())) {
            var match = /^ultracache-fragment-start:v1:([a-f0-9]{64})$/.exec(marker.data);
            if (!match) { continue; }
            if (!markers.has(match[1])) { markers.set(match[1], []); }
            markers.get(match[1]).push(marker);
        }
        pending.forEach(function (node) {
            try {
                var data = JSON.parse(node.textContent);
                if (data.version !== 1 || !data.placements || !data.public) { throw new Error('Invalid fragment placements'); }
                var privateGroup = data.batch ? groups.get(data.batch) : null;
                if (data.batch && !privateGroup) { endpoint(data.batch); privateGroup = newGroup(data.batch, data.batchSubset === true); groups.set(data.batch, privateGroup); }
                var changed = new Set();
                Object.keys(data.placements).forEach(function (key) {
                    if (!/^[a-f0-9]{64}$/.test(key)) { throw new Error('Invalid placement identity'); }
                    var placement = data.placements[key]; endpoint(placement.url);
                    var group = privateGroup;
                    if (Object.prototype.hasOwnProperty.call(data.public, key)) {
                        // Independent public URLs complete and refresh separately.
                        // A registered renderer owns a component bundle: keep its
                        // related rows together for prepare/apply and its snapshot.
                        // The complete signed URL remains the result identity.
                        var publicKey = 'public:' + (handlers.has(placement.component)
                            ? 'component:' + placement.component : 'url:' + placement.url);
                        group = groups.get(publicKey);
                        if (!group) { group = newGroup(null, false); groups.set(publicKey, group); }
                    }
                    if (!group) { throw new Error('Missing fragment batch'); }
                    if (group.batch) { group.urls.add(placement.url); group.indices.set(placement.url, placement.batchIndex); }
                    (markers.get(key) || []).forEach(function (start) {
                        if (starts.has(start)) { return; }
                        var end = start.nextSibling;
                        while (end && !(end.nodeType === 8 && end.data === 'ultracache-fragment-end:v1:' + key)) { end = end.nextSibling; }
                        if (!end) { throw new Error('Fragment placement is incomplete'); }
                        starts.add(start); var slot = {start: start, end: end, url: placement.url, component: placement.component,
                            cookieNames: placement.cookieNames, cookiePrefixes: placement.cookiePrefixes,
                            errorText: data.errorText || 'This section could not be refreshed.', activated: false, dirty: false};
                        group.slots.push(slot); schedulePart(slot, group, placement.timing);
                        changed.add(group);
                    });
                });
                manifests.add(node);
                changed.forEach(fetchGroup);
            } catch (error) { report(error, 'fragment-placement'); }
        });
        if (pending.length) { notifyState(); }
    }
    function scheduleScan() { if (!scanQueued) { scanQueued = true; queueMicrotask(scan); } }
    function componentState(component) {
        var state = {count: 0, pending: 0, failed: 0, readyMs: null};
        groups.forEach(function (group) {
            group.slots.filter(function (slot) { return slot.component === component && slot.start.isConnected && slot.end.isConnected; })
                .forEach(function (slot) {
                    state.count++;
                    if (slot.error) { state.failed++; }
                    else if (!slot.rendered || typeof slot.renderedAt !== 'number') { state.pending++; }
                    else { state.readyMs = Math.max(state.readyMs || 0, slot.renderedAt); }
                });
        });
        return state;
    }
    window.ultracacheFragments = {refresh: refresh, register: function (component, handler) {
        if (typeof component !== 'string' || handlers.has(component) || !handler
            || typeof handler.prepare !== 'function' || typeof handler.apply !== 'function') { throw new Error('Invalid component lifecycle'); }
        handlers.set(component, handler);
    }, renderedNodes: function () {
        var nodes = new Set();
        groups.forEach(function (group) {
            active(group).filter(function (slot) { return slot.rendered; }).forEach(function (slot) {
                for (var node = slot.start.nextSibling; node && node !== slot.end; node = node.nextSibling) {
                    if (node.nodeType === 1) { nodes.add(node); }
                }
            });
        });
        return Array.from(nodes);
    }, state: componentState, renderTime: function (component) {
        var times = [], pending = false;
        groups.forEach(function (group) {
            active(group).filter(function (slot) { return slot.component === component; }).forEach(function (slot) {
                if (!slot.rendered || typeof slot.renderedAt !== 'number') { pending = true; }
                else { times.push(slot.renderedAt); }
            });
        });
        return pending || !times.length ? null : Math.max.apply(null, times);
    }, hasRendered: function (component) {
        var rendered = false;
        groups.forEach(function (group) {
            if (active(group).some(function (slot) { return slot.component === component && slot.rendered === true; })) { rendered = true; }
        });
        return rendered;
    }};
    function start() {
        scan();
        new MutationObserver(scheduleScan).observe(document.documentElement, {childList: true, subtree: true});
        document.addEventListener('ultracache:cookies-ready', function (event) {
            var names = event.detail && event.detail.cookieNames;
            if (!Array.isArray(names)) { refresh(); return; }
            var components = new Set();
            groups.forEach(function (group) {
                active(group).forEach(function (slot) {
                    if (!Array.isArray(slot.cookieNames) || !Array.isArray(slot.cookiePrefixes)
                        || names.some(function (name) { return slot.cookieNames.indexOf(name) !== -1
                            || slot.cookiePrefixes.some(function (prefix) { return name.indexOf(prefix) === 0; }); })) {
                        components.add(slot.component);
                    }
                });
            });
            if (components.size) { refresh(Array.from(components)); }
        });
        window.addEventListener('pageshow', function (event) { if (event.persisted) { refresh(); } });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start, {once: true}); }
    else { start(); }
}());
