(function () {
    'use strict';
    var debug = !!(window.ultracacheFrontendErrorReporterConfig && window.ultracacheFrontendErrorReporterConfig.enabled === true);
    if (window.__ultracacheFontDelaySourceEvents) { return; }
    window.__ultracacheFontDelaySourceEvents = 1;
    var stats = debug ? {failures: [], retentionRequests: [], retainedCssAfterFailure: []} : null;
    if (debug) { window.ultracacheFontDelaySourceEvents = stats; }
    var restoring = new WeakSet();
    function absolute(value, node) {
        if (typeof value !== 'string' || !value) { return ''; }
        try { return new URL(value, node.baseURI).href; } catch (error) { return ''; }
    }
    function report(stage, url, message) {
        if (!debug) { return; }
        var entry = {stage: stage, url: url, message: message};
        stats.failures.push(entry);
        try {
            if (window.ultracacheReportFrontendError) { window.ultracacheReportFrontendError('font-delay-source-events', entry); }
            else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({helper: 'font-delay-source-events', entry: entry}); }
        } catch (error) { /* Reporting cannot cancel retention of ordinary CSS. */ }
        try { console.error('UltraCache font delay ' + stage + ': ' + url + ': ' + message); }
        catch (error) { /* The exact failure remains in the event queue/stats. */ }
    }
    if (debug) { document.addEventListener('securitypolicyviolation', function (event) {
        if (event.disposition !== 'enforce' || !/^style-src(?:-elem)?$/.test(event.effectiveDirective)) { return; }
        var owned = Array.prototype.some.call(document.querySelectorAll('link[data-ultracache-font-delay-root]'), function (node) {
            return absolute(node.getAttribute('data-ultracache-font-delay-root'), node) === event.blockedURI;
        });
        if (owned) {
            report('stylesheet-policy', event.blockedURI, 'The browser blocked the delayed font stylesheet under ' + event.effectiveDirective
                + '. Font delay did not complete.');
        }
    }, true);
    document.addEventListener('load', function (event) {
        var node = event.target;
        if (!node || node.nodeType !== 1 || node.tagName !== 'LINK') { return; }
        var retained = node.getAttribute('data-ultracache-font-delay-retained-source');
        if (retained && absolute(retained, node) === node.href) {
            stats.retainedCssAfterFailure.push({failed: node.getAttribute('data-ultracache-font-delay-root'), target: node.href});
        }
    }, true);
    }
    document.addEventListener('error', function (event) {
        var node = event.target;
        if (!node || node.nodeType !== 1 || node.tagName !== 'LINK') { return; }
        var binding = node.getAttribute('data-ultracache-font-delay-root');
        if (!binding) { return; }
        var root = absolute(binding, node), failed = node.href;
        if (root !== failed) {
            var retained = node.getAttribute('data-ultracache-font-delay-retained-source');
            if (retained && absolute(retained, node) === failed) {
                report('stylesheet-retention-load', failed, 'The ordinary CSS retained after a delayed stylesheet failure also emitted a native load error; the browser did not expose its underlying cause.');
            }
            return;
        }
        report('stylesheet-load', failed, 'The delayed font stylesheet emitted a native load error; the browser did not expose its underlying cause. Font delay did not complete.');
        if (restoring.has(node)) { return; }
        var target = absolute(node.getAttribute('data-ultracache-font-delay-active-source'), node);
        if (!target || target === root) { return; }
        restoring.add(node);
        // Let this real error reach the application's existing handlers with
        // its original href. Preserve an independent repair made by a handler.
        Promise.resolve().then(function () {
            if (node.href !== failed) { return; }
            try {
                node.setAttribute('data-ultracache-font-delay-retained-source', target);
                node.href = target;
                if (debug) { stats.retentionRequests.push({failed: failed, target: target}); }
            } catch (error) { report('stylesheet-retention', failed, String(error && error.message || error)); }
        });
    }, true);
}());
