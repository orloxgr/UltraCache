/* Complete guest HTML is already delivered; real cookie issuance runs afterwards. */
(function () {
    'use strict';
    // Only the active same-origin admin scanner owns this frame. Ordinary
    // documents install no observer, collect no timings and make no scan calls.
    var observation = null;
    try {
        if (window.parent !== window && window.frameElement && window.parent.UltraCacheAdmin
            && typeof window.parent.UltraCacheAdmin.cookieScanDelivery === 'function') {
            observation = window.parent.UltraCacheAdmin.cookieScanDelivery(window.frameElement, location.href);
        }
    } catch (_) { observation = null; }
    var entry = document.querySelector('meta[name="ultracache-guest-cookie-delivery"]');
    if (!entry) {
        if (observation && typeof observation.noWork === 'function') { observation.noWork(); }
        return;
    }
    var formNonces = [], nonceValues = Object.create(null), delivery = null, ready = false;
    var pendingForms = new WeakSet();
    try { formNonces = JSON.parse(entry.getAttribute('data-form-nonces') || '[]').map(String); } catch (error) { return; }
    function formInputs(form) {
        return Array.prototype.filter.call(form.querySelectorAll('input[type="hidden"]'), function (input) {
            return formNonces.indexOf(input.value) !== -1;
        });
    }
    function refreshInputs(root) {
        Array.prototype.forEach.call(root.querySelectorAll('input[type="hidden"]'), function (input) {
            if (Object.prototype.hasOwnProperty.call(nonceValues, input.value)) {
                input.value = nonceValues[input.value];
                input.setAttribute('value', input.value);
            }
        });
    }
    function deliver() {
        if (delivery) { return delivery; }
        if (observation && observation.omit === true) { observation.skipped(); return; }
        var marker, target;
        try { marker = new URL(entry.content, location.href); target = new URL(location.href); } catch (error) { return; }
        if (marker.origin !== location.origin || !marker.searchParams.has('ultracache_guest_cookie_delivery')
            || target.searchParams.has('ultracache_guest_cookie_delivery')) { return; }
        // Shared HTML must not substitute the warming visitor's campaign URL.
        // The native private POST verifies this route against the signed key.
        target.hash = '';
        target.search += (target.search ? '&' : '?') + 'ultracache_guest_cookie_delivery='
            + encodeURIComponent(marker.searchParams.get('ultracache_guest_cookie_delivery'));
        var status = 0;
        function failed() {
            if (!window.ultracacheFrontendErrorReporterConfig || window.ultracacheFrontendErrorReporterConfig.enabled !== true) { return; }
            var diagnostic = {stage: 'cookie-delivery', url: target.origin + target.pathname,
                message: status ? 'Independent cookie delivery returned HTTP ' + status + '.'
                    : 'Independent cookie delivery did not complete; no HTTP status was exposed.',
                evidence: {responseStatus: status}};
            if (typeof window.ultracacheReportFrontendError === 'function') {
                window.ultracacheReportFrontendError('guest-cookie-delivery', diagnostic);
            }
        }
        var observedStart = observation ? performance.now() : 0;
        if (observation) { observation.started(); }
        function observedResult(success, names, reload) {
            if (observation) { observation.finished({success: success, status: status,
                durationMs: performance.now() - observedStart, cookieNames: names || [], reload: reload === true}); }
        }
        delivery = fetch(target.href, {method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error'})
            .then(function (response) {
                status = response.status;
                if (!response.ok) { throw new Error('Guest delivery failed'); }
                return response.json();
            }).then(function (data) {
                if (data && data.reload === true) { observedResult(true, [], true); location.reload(); return false; }
                if (!data || !Array.isArray(data.cookieNames) || data.cookieNames.some(function (name) { return typeof name !== 'string'; })) {
                    throw new Error('Guest cookie delivery result is invalid');
                }
                formNonces.forEach(function (value) {
                    if (!data || !data.nonces || typeof data.nonces[value] !== 'string' || !data.nonces[value]) {
                        throw new Error('Guest form preparation failed');
                    }
                    nonceValues[value] = data.nonces[value];
                });
                refreshInputs(document); ready = true; entry.remove();
                document.dispatchEvent(new CustomEvent('ultracache:cookies-ready', {detail: {cookieNames: data.cookieNames}}));
                observedResult(true, data.cookieNames, false);
                return true;
            }).catch(function () { observedResult(false); failed(); delivery = null; return false; });
        return delivery;
    }
    // Only forms carrying the signed publication's session-dependent nonce need
    // to wait. Normal forms, Ajax APIs and the site's fetch/XHR remain native.
    if (formNonces.length) {
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form || form.tagName !== 'FORM' || !formInputs(form).length) { return; }
            if (ready) { refreshInputs(form); return; }
            event.preventDefault(); event.stopImmediatePropagation();
            if (pendingForms.has(form)) { return; }
            pendingForms.add(form);
            var submitter = event.submitter || null, operation = deliver();
            if (!operation) { pendingForms.delete(form); return; }
            operation.then(function (ok) {
                pendingForms.delete(form);
                if (!ok || !form.isConnected) { return; }
                refreshInputs(form);
                if (typeof form.requestSubmit === 'function') {
                    if (submitter && submitter.form === form) { form.requestSubmit(submitter); }
                    else { form.requestSubmit(); }
                }
            });
        }, true);
    }
    // Supported forms initialize in the submit handler above. Their mere
    // presence is not permission to bootstrap WordPress on every page view.
    if (entry.getAttribute('data-cookie-initialization') === '1') {
        if (document.readyState === 'complete') { deliver(); }
        else { window.addEventListener('load', deliver, {once: true}); }
    } else if (observation && typeof observation.formOnly === 'function') { observation.formOnly(); }
}());
