/* Native load state used by CSS delivery, independent of diagnostic reporting. */
(function () {
    'use strict';
    if (window.ultracacheGetStylesheetLoadFailure) { return; }
    var failures = new WeakMap();
    window.ultracacheGetStylesheetLoadFailure = function (node, sheet) {
        var failure = failures.get(node);
        if (!failure) { return null; }
        var current = node.sheet;
        if (arguments.length < 2) { sheet = current; }
        return current === failure.sheet && sheet === failure.sheet
            && (sheet ? sheet.href === failure.url : node.href === failure.url) ? failure : null;
    };
    document.addEventListener('load', function (event) {
        if (event.isTrusted === true) { failures.delete(event.target); }
    }, true);
    document.addEventListener('error', function (event) {
        var node = event.target;
        if (event.isTrusted !== true || !node || node.nodeType !== 1 || node.tagName !== 'LINK'
            || !/(^|\s)stylesheet(\s|$)/i.test(node.rel || '')) { return; }
        failures.set(node, Object.freeze({url: node.href, sheet: node.sheet, event: event}));
    }, true);
}());
