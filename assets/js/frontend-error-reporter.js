(function () {
    'use strict';
    var cfg = window.ultracacheFrontendErrorReporterConfig || {};
    if (cfg.enabled !== true || window.__ultracacheFrontendErrorReporter) { return; }
    window.__ultracacheFrontendErrorReporter = 1;
    window.ultracacheFrontendErrorReporterConfig = cfg;
    var helpers = ['stylesheet-loader', 'async-css-runtime', 'font-delay-cssom', 'dynamic-icon-font-delay',
        'font-delay-source-events', 'font-display-cssom-patch', 'runtime-font-css-map', 'fragment-delivery', 'sr7-module-fetch', 'guest-cookie-delivery'];
    function ownedReport(helper, entry) {
        return helpers.indexOf(helper) !== -1 && (helper !== 'stylesheet-loader'
            || !!(entry.evidence && entry.evidence.managedStylesheet === true));
    }
    var early = window.__ultracacheFrontendErrorQueue || [], pending = new Map(), events = new Map();
    var inFlight = new Set(), queued = new Set(), scheduled = false;
    var storageKey = 'ultracache:frontend-errors:' + cfg.endpoint;
    var stats = {reported: 0, queuedBeforeStart: early.length, acknowledged: 0, pending: 0, deliveryFailures: [], storageError: ''};
    window.ultracacheFrontendErrorReporterStats = stats;
    // One owner for the native stylesheet error, independent of how many font
    // optimizers inspect the source. No probe fetch or stylesheet retry is made.
    var stylesheetPolicies = new Map(), stylesheetEvents = new WeakSet(), stylesheetResponses = new WeakMap();
    function rememberStylesheetResponse(node, response) {
        var seen = stylesheetResponses.get(node);
        if (!seen) { seen = new Set(); stylesheetResponses.set(node, seen); }
        var key = JSON.stringify([response.name, response.startTime, response.responseEnd]);
        if (seen.has(key)) { return false; }
        seen.add(key); return true;
    }
    var leaving = false;
    window.addEventListener('pagehide', function () { leaving = true; });
    window.addEventListener('pageshow', function () { leaving = false; });
    document.addEventListener('load', function (event) {
        if (event.target && event.target.href) { stylesheetPolicies.delete(event.target.href); }
    }, true);
    document.addEventListener('securitypolicyviolation', function (event) {
        if (event.disposition !== 'enforce' || !/^style-src(?:-elem)?$/.test(event.effectiveDirective)) { return; }
        stylesheetPolicies.set(event.blockedURI, {directive: event.effectiveDirective, at: performance.now()});
    }, true);
    function managedStylesheet(node) {
        return !!(node && node.nodeType === 1 && node.matches && node.matches(
            '[data-ultracache-async-css],[data-ultracache-delayed-icon-fonts],[data-ultracache-font-delay-root],'
            + '[data-ultracache-font-delay-prepared-source],[data-ultracache-font-display-prepared-source],'
            + '[data-ultracache-font-display-patch],[data-ultracache-css-role]'));
    }
    function stylesheetError(event) {
        if (cfg.enabled !== true || !managedStylesheet(event.target)) { return; }
        var node = event.target;
        if (!node || node.nodeType !== 1 || stylesheetEvents.has(event)) { return; }
        var tag = String(node.tagName).toLowerCase();
        if (tag !== 'style' && !(tag === 'link' && /(^|\s)stylesheet(\s|$)/i.test(node.rel || ''))) { return; }
        stylesheetEvents.add(event);
        var url = node.href || document.URL, at = performance.now();
        var evidence = {managedStylesheet: true, eventTrusted: event.isTrusted === true, element: tag, connected: node.isConnected,
            rel: node.rel || '', media: node.media || '', crossOrigin: node.crossOrigin || '',
            integrityPresent: !!node.integrity, sheetAvailable: !!node.sheet,
            documentState: document.readyState, visibility: document.visibilityState, pageLeaving: leaving,
            inFrame: window.parent !== window,
            ultracacheRuntimeScan: !!(window.ultracacheRuntimeJsScanConfig && window.ultracacheRuntimeJsScanConfig.scanId),
            ultracacheAsyncCss: node.hasAttribute('data-ultracache-async-css'),
            ultracacheDelayedIcons: node.hasAttribute('data-ultracache-delayed-icon-fonts'),
            ultracacheFontDelayPrepared: node.hasAttribute('data-ultracache-font-delay-prepared-source'),
            ultracacheFontDisplayPrepared: node.hasAttribute('data-ultracache-font-display-prepared-source') || node.hasAttribute('data-ultracache-font-display-patch'),
            stylesheetDisabled: node.disabled === true,
            targetMedia: node.getAttribute('data-ultracache-target-media') || '',
            cssRole: node.getAttribute('data-ultracache-css-role') || ''};
        if (!evidence.eventTrusted) { evidence.dispatchStack = String(new Error('Stylesheet error event dispatch').stack || ''); }
        if (tag === 'style') {
            try {
                var imports = node.sheet && Array.from(node.sheet.cssRules).filter(function (rule) { return rule.type === CSSRule.IMPORT_RULE; });
                if (imports && imports.length === 1) { url = imports[0].href; }
            } catch (error) { evidence.importRulesReadable = false; }
        }
        try { evidence.sameOrigin = new URL(url, document.baseURI).origin === location.origin; }
        catch (error) { evidence.sameOrigin = false; }
        // Resource Timing and CSP events may be queued with the same native
        // error. Read their evidence on the next task, without delaying CSS.
        window.setTimeout(function () {
            var entries = window.performance && performance.getEntriesByName ? performance.getEntriesByName(url, 'resource') : [];
            var resource = entries.length ? entries[entries.length - 1] : null;
            if (resource) {
                // The browser exposes a URL entry, not a request ID. Keep that
                // correlation limit explicit for reloads of the same resource.
                evidence.resourceMatch = 'latest-url-entry-not-request-id';
                // A latest URL entry is not a native event/request identity.
                // It may silence completed-entry rediscovery, never a distinct
                // native error (including a new rejection of the same URL).
                if (evidence.eventTrusted && resource.responseStatus >= 400) { rememberStylesheetResponse(node, resource); }
                ['responseStatus', 'startTime', 'responseEnd', 'duration', 'transferSize', 'encodedBodySize',
                    'decodedBodySize', 'initiatorType', 'nextHopProtocol', 'deliveryType', 'contentType'].forEach(function (key) {
                    if (typeof resource[key] === 'number' || typeof resource[key] === 'string') { evidence[key] = resource[key]; }
                });
            } else { evidence.resourceMatch = 'no-resource-timing-entry'; }
            var policy = stylesheetPolicies.get(url);
            var reason, message;
            if (!evidence.eventTrusted) {
                reason = 'synthetic-error-event';
                message = 'A script dispatched a stylesheet error event; this is not proof of a failed network request.';
            } else if (policy) {
                reason = 'csp-blocked'; evidence.cspDirective = policy.directive; evidence.cspAtMs = policy.at;
                evidence.cspMatch = 'same-url-observation-not-request-id';
                stylesheetPolicies.delete(url);
                message = 'The browser reported an enforced CSP block for this URL under ' + policy.directive + '. Details include the observation time and URL correlation.';
            } else if (resource && resource.responseStatus >= 400) {
                reason = 'resource-http-error';
                message = 'Stylesheet load failed; the latest browser response for this URL was HTTP ' + resource.responseStatus + '.';
            } else if (resource && resource.responseStatus >= 200 && resource.responseStatus < 400) {
                reason = 'browser-rejected-http-response';
                message = 'Stylesheet load failed despite an HTTP ' + resource.responseStatus + ' response for this URL. Inspect MIME type, integrity and browser policy; the load event does not identify which check failed.';
            } else {
                reason = 'browser-load-failure-without-http-status';
                message = 'Stylesheet load failed without an HTTP status exposed by the browser. Network failure, cancellation and browser rejection cannot be distinguished from this event.';
            }
            evidence.reason = reason; evidence.errorAtMs = at;
            report('stylesheet-loader', {stage: 'stylesheet-load', url: url, target: node.id ? '#' + node.id : '', message: message, evidence: evidence});
        }, 0);
    }
    window.ultracacheReportStylesheetLoadError = stylesheetError;
    document.addEventListener('error', stylesheetError, true);
    // Deferred helpers can discover an already completed HTTP failure. The
    // parser-early observer may have reported its native error in the prior
    // task; share that exact Resource Timing entry without issuing a probe.
    window.ultracacheReportCompletedStylesheetFailure = function (node, response) {
        if (cfg.enabled !== true || !managedStylesheet(node) || !response || !(response.responseStatus >= 400)) { return; }
        window.setTimeout(function () {
            if (!rememberStylesheetResponse(node, response)) { return; }
            report('stylesheet-loader', {stage: 'stylesheet-load', url: response.name,
                target: node.id ? '#' + node.id : '',
                message: 'Stylesheet load failed; the latest browser response for this URL was HTTP ' + response.responseStatus + '.',
                evidence: {managedStylesheet: true, reason: 'resource-http-error', resourceMatch: 'completed-url-entry-not-request-id',
                    responseStatus: response.responseStatus, startTime: response.startTime,
                    responseEnd: response.responseEnd, duration: response.duration}});
        }, 0);
    };
    function diagnostic(error) {
        try { console.error('UltraCache frontend Error History delivery: ' + String(error && error.message || error)); }
        catch (ignored) { /* A failed diagnostic must not affect font processing. */ }
    }
    function persist() {
        stats.pending = pending.size;
        try {
            if (pending.size) { sessionStorage.setItem(storageKey, JSON.stringify(Array.from(pending.values()))); }
            else { sessionStorage.removeItem(storageKey); }
            stats.storageError = '';
        } catch (error) { stats.storageError = String(error && error.message || error); diagnostic(error); }
    }
    try {
        var saved = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) { saved.forEach(function (entry) { if (entry && typeof entry.eventId === 'string' && ownedReport(entry.helper, entry)) { pending.set(entry.eventId, entry); } }); }
    } catch (error) { stats.storageError = String(error && error.message || error); diagnostic(error); }
    stats.pending = pending.size;
    function schedule(eventId) {
        if (cfg.enabled !== true) { return; }
        if (typeof eventId === 'string') { queued.add(eventId); }
        else { pending.forEach(function (entry) { queued.add(entry.eventId); }); }
        if (scheduled || !queued.size) { return; }
        scheduled = true;
        Promise.resolve().then(function () {
            scheduled = false;
            var ready = Array.from(queued); queued.clear();
            ready.forEach(deliver);
        });
    }
    function deliver(eventId) {
        if (cfg.enabled !== true) { return; }
        var entry = pending.get(eventId);
        if (!entry || inFlight.has(eventId)) { return; }
        // Only successive counts of this same event share an acknowledgement.
        // A pending response cannot hold unrelated diagnostics or their retry.
        inFlight.add(eventId);
        // Snapshot the cumulative count. Another failure can arrive in flight.
        var payload = Object.assign({}, entry);
        return Promise.resolve().then(function () {
            return fetch(cfg.endpoint, {method: 'POST', credentials: 'omit',
                headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload)});
        }).then(function (response) {
            return response.json().then(function (body) {
                if (body && body.code === 'frontend_debug_disabled') {
                    cfg.enabled = false; pending.clear(); events.clear(); queued.clear(); persist(); return;
                }
                if (!response.ok || !body || body.success !== true || body.eventId !== payload.eventId || body.occurrences !== payload.occurrences) {
                    throw new Error('HTTP ' + response.status + ': ' + String(body && (body.message || body.code) || 'No diagnostic acknowledgement.'));
                }
                stats.acknowledged++;
                var current = pending.get(payload.eventId);
                if (current && current.occurrences === payload.occurrences) { pending.delete(payload.eventId); }
                persist();
            });
        }).catch(function (error) {
            stats.deliveryFailures.push({eventId: payload.eventId, message: String(error && error.message || error)});
            diagnostic(error); // Keep the exact pending event for a later real retry.
        }).then(function () {
            inFlight.delete(eventId);
            var current = pending.get(eventId);
            // A new occurrence during delivery is still requested work.
            // Retry that updated event only, without resending other failures.
            if (current && current.occurrences !== payload.occurrences) { schedule(eventId); }
        });
    }
    function flush() {
        pending.forEach(function (entry) { deliver(entry.eventId); });
    }
    function report(helper, entry) {
        if (cfg.enabled !== true || !ownedReport(helper, entry)) { return; }
        try {
            var identity = JSON.stringify([helper, entry.stage, entry.url, entry.target || '', entry.message, location.href,
                entry.evidence && entry.evidence.reason || '']);
            var event = events.get(identity), now = Math.floor(Date.now() / 1000);
            if (!event) {
                var id = window.crypto && typeof window.crypto.randomUUID === 'function' ? window.crypto.randomUUID() : Date.now() + '-' + Math.random().toString(36).slice(2);
                event = {eventId: id, helper: String(helper), stage: String(entry.stage || ''), message: String(entry.message || ''),
                    url: String(entry.url || ''), target: String(entry.target || ''), page: location.href,
                    firstSeen: now, lastSeen: now, occurrences: 0, version: cfg.version, signature: cfg.signature};
                events.set(identity, event);
            }
            if (entry.evidence && typeof entry.evidence === 'object') { event.evidence = entry.evidence; }
            event.occurrences++; event.lastSeen = now; stats.reported++;
            pending.set(event.eventId, event); persist(); schedule(event.eventId);
        } catch (error) { diagnostic(error); }
    }
    window.ultracacheReportFrontendError = report;
    window.ultracacheFlushFrontendErrors = flush;
    window.__ultracacheFrontendErrorQueue = [];
    early.forEach(function (item) { report(item.helper, item.entry); });
    window.addEventListener('online', schedule);
    window.addEventListener('pagehide', function () {
        // Beacon has no acknowledgement. Retain events until a later response
        // confirms storage; the existing cumulative event key makes replay safe.
        if (cfg.enabled !== true || typeof navigator.sendBeacon !== 'function') { return; }
        pending.forEach(function (entry) {
            try { navigator.sendBeacon(cfg.endpoint, new Blob([JSON.stringify(entry)], {type: 'application/json'})); }
            catch (error) { diagnostic(error); }
        });
    });
    if (pending.size) { schedule(); }
})();
