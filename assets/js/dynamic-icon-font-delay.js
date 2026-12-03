(function () {
    'use strict';
    var debug = !!(window.ultracacheFrontendErrorReporterConfig && window.ultracacheFrontendErrorReporterConfig.enabled === true);
    if (window.__ultracacheDynamicIconFontDelay) { return; }
    window.__ultracacheDynamicIconFontDelay = 1;

    var cfg = window.ultracacheDynamicIconFontDelayConfig || {};
    var head = document.head;
    var states = new WeakMap();
    var delayedGroups = new WeakSet();
    var stats = debug ? (window.ultracacheFontDelayCssom && window.ultracacheFontDelayCssom.stats
        || {delayedFontFaces: 0, activatedFontFaces: 0, totalMatchMs: 0, maxMatchMs: 0, failures: []}) : null;
    if (debug) {
        Object.assign(stats, {calls: 0, stylesheetChecks: 0, matches: 0, patchedRules: 0,
        totalPatchMs: 0, maxPatchMs: 0, uninspectedStylesheets: []});
        window.ultracacheIconFontDelayTiming = stats;
    }

    function normalize(value) { return String(value || '').toLowerCase().trim(); }
    var includes = (Array.isArray(cfg.patterns) ? cfg.patterns : []).filter(function (value) { return normalize(value); });
    if (!head) { return; }

    function report(stage, node, error) {
        if (!debug) { return; }
        var entry = {stage: stage, url: node.href || document.URL, message: String(error && error.message || error)};
        stats.failures.push(entry);
        try {
            if (window.ultracacheReportFrontendError) { window.ultracacheReportFrontendError('dynamic-icon-font-delay', entry); }
            else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({helper: 'dynamic-icon-font-delay', entry: entry}); }
        } catch (reportError) { /* Keep the local failure and continue independent fonts. */ }
        // The existing Runtime Site Scan console collector receives real failures.
        // Reporting cannot cancel the stylesheet or another font's activation.
        if (window.console && typeof window.console.error === 'function') {
            try { window.console.error('UltraCache dynamic font ' + stage + ': ' + entry.url + ': ' + entry.message); }
            catch (reportError) { /* The exact failure remains available in stats. */ }
        }
    }
    function preparedMedia(media) {
        return media && normalize(media.mediaText) === 'ultracache-delayed-fonts, (scripting: none)';
    }
    function preparedSource(node) {
        if (!node || node.nodeType !== 1) { return false; }
        var binding = node.getAttribute('data-ultracache-font-delay-prepared-source');
        if (!binding) { return false; }
        if (normalize(node.tagName) === 'style') { return binding === 'inline'; }
        try {
            var source = new URL(binding, node.baseURI).href;
            return source === node.href || node.sheet && source === node.sheet.href;
        } catch (error) { return false; }
    }
    var reportedResourceErrors = new Set();
    function reportCompletedResourceFailure(node) {
        if (!debug) { return; }
        if (!window.performance || typeof performance.getEntriesByName !== 'function') { return; }
        var entries = performance.getEntriesByName(node.href, 'resource');
        entries.forEach(function (entry) {
            if (entry.initiatorType !== 'link' || !(entry.responseStatus >= 400)) { return; }
            var identity = entry.name + '|' + entry.startTime + '|' + entry.responseEnd;
            if (reportedResourceErrors.has(identity)) { return; }
            reportedResourceErrors.add(identity);
            // This is a completed actual request, not a verdict on a later
            // pending reload of this URL. It never cancels current activation.
            if (typeof window.ultracacheReportCompletedStylesheetFailure === 'function') {
                window.ultracacheReportCompletedStylesheetFailure(node, entry);
            } else {
                report('stylesheet-load', {href: entry.name}, new Error('Font stylesheet request returned HTTP ' + entry.responseStatus + '.'));
            }
        });
    }
    function activateGroups(node, groups) {
        if (!groups.length) { return; }
        if (debug) { stats.matches++; node.setAttribute('data-ultracache-dynamic-icon-font', '1'); }
        window.requestAnimationFrame(function () {
            groups.forEach(function (group) {
                try {
                    group.media.mediaText = 'all';
                    if (debug) { stats.activatedFontFaces++; }
                } catch (error) { report('activate-font-rule', node, error); }
            });
        });
    }
    function process(node, state) {
        if (state.done || !node.sheet) { return; }
        state.sheet = node.sheet;
        state.done = true;
        var started = debug ? performance.now() : 0, delayed_before = debug ? stats.delayedFontFaces : 0, groups = [], visited = new WeakSet();
        var stack = [];
        function enter(owner, sheet) {
            if (visited.has(owner) || delayedGroups.has(owner)) { return; }
            visited.add(owner);
            try {
                // Internal traversal need not expose every rule through the
                // application's live CSSOM view. prepareRule still owns fonts.
                var rules = owner.cssRules, cssom = window.ultracacheFontDelayCssom;
                if (cssom) { rules = cssom.nativeRuleList(rules); }
                stack.push({owner: owner, sheet: sheet, rules: rules, index: 0});
            }
            catch (error) {
                var url = sheet.href || node.href || document.URL;
                if (error instanceof DOMException && error.name === 'SecurityError') {
                    // Native opacity does not establish that this sheet contains
                    // a selected font. Keep the uninspected source explicit,
                    // without claiming a transformation or changing its load.
                    if (debug) { stats.uninspectedStylesheets.push({url: url, state: 'uninspected', reason: 'origin-clean', message: error.message}); }
                } else { report('read-cssom', {href: url}, error); }
            }
        }
        try {
            enter(node.sheet, node.sheet);
            while (stack.length) {
                var frame = stack[stack.length - 1];
                if (frame.index >= frame.rules.length) { stack.pop(); continue; }
                var index = frame.index++, rule = frame.rules[index];
                if (!rule || delayedGroups.has(rule)) { continue; }
                if (rule.type === CSSRule.MEDIA_RULE && preparedMedia(rule.media)) {
                    delayedGroups.add(rule); groups.push(rule); if (debug) { stats.delayedFontFaces++; }
                } else if (rule.type === CSSRule.FONT_FACE_RULE) {
                    try {
                        // One controller preserves native rule/declaration exposure
                        // and owns later edits as well as the initial activation.
                        if (window.ultracacheFontDelayCssom.prepareRule(frame.owner, index, true)) { if (debug) { stats.patchedRules++; } }
                    } catch (error) { report('delay-font-rule', node, error); }
                } else if (rule.type === CSSRule.IMPORT_RULE && rule.styleSheet) {
                    enter(rule.styleSheet, rule.styleSheet);
                } else if ('cssRules' in rule) {
                    enter(rule, frame.sheet);
                }
            }
        } catch (error) { report('process-cssom', node, error); }
        activateGroups(node, groups);
        if (debug && !groups.length && stats.delayedFontFaces > delayed_before) {
            stats.matches++; node.setAttribute('data-ultracache-dynamic-icon-font', '1');
        }
        if (debug) {
            var elapsed = performance.now() - started;
            stats.totalPatchMs += elapsed; stats.maxPatchMs = Math.max(stats.maxPatchMs, elapsed);
        }
    }
    function eligible(node) {
        if (!node || node.nodeType !== 1) { return false; }
        var tag = normalize(node.tagName);
        if (tag === 'style') {
            var type = normalize(node.getAttribute('type'));
            return !type || type === 'text/css';
        }
        if (tag !== 'link' || !/(^|\s)stylesheet(\s|$)/i.test(node.getAttribute('rel') || '')) { return false; }
        if (!node.getAttribute('href')) { return false; }
        // A real source failure has already been reported by the early event
        // owner. This complete retained CSS is intentionally active: ordinary
        // layout/fonts must not be delayed again after the selected operation failed.
        var retained = node.getAttribute('data-ultracache-font-delay-retained-source');
        if (retained) {
            try {
                var retainedUrl = new URL(retained, node.baseURI).href;
                if (retainedUrl === node.href || node.sheet && retainedUrl === node.sheet.href) { return false; }
            } catch (error) { /* A later independent href retains normal processing. */ }
        }
        // This exact source was already split by the PHP font producer and is
        // activated by the native LINK controller. Do not delay its faces twice.
        // A later href change retains ordinary dynamic processing, even if the
        // producer's data attributes remain on the same element.
        var prepared = node.getAttribute('data-ultracache-delayed-font-source');
        if (prepared && node.hasAttribute('data-ultracache-delayed-icon-fonts')) {
            try {
                var preparedUrl = new URL(prepared, node.baseURI).href;
                // Edge can retain the prior sheet while a new href is pending.
                // That old prepared sheet still belongs to the LINK controller.
                if (preparedUrl === node.href || node.sheet && preparedUrl === node.sheet.href) { return false; }
            }
            catch (error) { /* Unresolved identity does not complete a new source. */ }
        }
        // The actual CSSOM origin-clean flag owns read/write permission.
        // Cross-origin sheets loaded with CORS can be just as readable as
        // same-origin sheets; an unreadable sheet reports its native cause.
        return true;
    }
    function prepare(node) {
        if (debug) { stats.calls++; }
        if (!includes.length && !preparedSource(node)) { states.delete(node); return null; }
        if (!eligible(node)) { states.delete(node); return null; }
        var signature = normalize(node.tagName) === 'style' ? node.textContent : node.href;
        var previous = states.get(node);
        // A LINK can load a new CSSStyleSheet even when its URL is unchanged.
        // A completed earlier source does not complete this new native load.
        if (previous && previous.signature === signature && (!previous.done || previous.sheet === node.sheet)) { return null; }
        if (debug) { stats.stylesheetChecks++; }
        var state = {signature: signature, done: false, sheet: null};
        states.set(node, state);
        return {node: node, state: state};
    }
    function collect(node, records) {
        if (!node || !node.nodeType) { return; }
        var record = prepare(node); if (record) { records.push(record); }
        if (node.querySelectorAll) {
            Array.prototype.forEach.call(node.querySelectorAll('link[rel][href],style'), function (child) {
                var childRecord = prepare(child); if (childRecord) { records.push(childRecord); }
            });
        }
    }
    function finish(records) {
        records.forEach(function (record) {
            if (record.node.sheet) { process(record.node, record.state); }
        });
    }
    function wrap(parent, method, multiple) {
        var original = parent && parent[method];
        if (typeof original !== 'function') { return; }
        parent[method] = function () {
            var records = [];
            for (var i = 0; i < (multiple ? arguments.length : Math.min(arguments.length, 1)); i++) { collect(arguments[i], records); }
            var result;
            try { result = original.apply(this, arguments); }
            catch (error) {
                records.forEach(function (record) { states.delete(record.node); });
                throw error;
            }
            finish(records); return result;
        };
    }
    // Keep source media and ordinary CSS delivery native. Process selected faces
    // before application listeners observe the completed stylesheet load.
    document.addEventListener('load', function (event) {
        prepare(event.target);
        var state = states.get(event.target); if (state) { process(event.target, state); }
    }, true);
    // Native failure state is retained independently; Debug reports only managed sources.
    [head, document.body].forEach(function (parent) {
        wrap(parent, 'appendChild'); wrap(parent, 'insertBefore'); wrap(parent, 'replaceChild');
        wrap(parent, 'append', true); wrap(parent, 'prepend', true);
    });
    var observer = new MutationObserver(function (mutations) {
        var records = [];
        mutations.forEach(function (mutation) {
            if (mutation.type === 'attributes') { collect(mutation.target, records); }
            else if (mutation.type === 'characterData') { collect(mutation.target.parentNode, records); }
            else if (normalize(mutation.target.tagName) === 'style') { collect(mutation.target, records); }
            Array.prototype.forEach.call(mutation.addedNodes, function (node) { collect(node, records); });
        });
        finish(records);
    });
    observer.observe(document.documentElement, {childList: true, subtree: true, characterData: true,
        attributes: true, attributeFilter: ['href', 'rel', 'type']});
    // Prepared static sources already hold selected faces before this defer
    // helper starts. Do not rewrite arbitrary application-held initial rules.
    Array.prototype.forEach.call(document.querySelectorAll('[data-ultracache-font-delay-prepared-source]'), function (node) {
        if (!preparedSource(node)) { return; }
        reportCompletedResourceFailure(node);
        var record = prepare(node);
        if (record && node.sheet) { process(node, record.state); }
    });
}());
