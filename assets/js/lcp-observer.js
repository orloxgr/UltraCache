(function () {
    "use strict";

    if (window.__ultracacheLcpObserverV122) {
        return;
    }
    window.__ultracacheLcpObserverV122 = 1;

    var config = window.ultracacheLcpObserverConfig || {};
    var mode = config.mode === "automatic" ? "automatic" : "manual";
    var selectors = Array.isArray(config.manualSelectors) ? config.manualSelectors : [];
    var automatic = config.automatic && typeof config.automatic === "object" ? config.automatic : {};
    var observeRequestCredentials = !!config.observeRequestCredentials;

    if (!config.ajaxUrl || !config.pageUrl || !("PerformanceObserver" in window)) {
        return;
    }
    var expiresAt = Number(config.expiresAt || 0);
    if (expiresAt > 0 && Math.floor(Date.now() / 1000) >= expiresAt) {
        return;
    }
    if (mode === "manual" && !selectors.length) {
        return;
    }
    if (mode === "automatic" && (!automatic.hash || !automatic.token)) {
        return;
    }

    function viewportBucket() {
        if (typeof window.matchMedia !== "function") {
            return "desktop";
        }
        if (window.matchMedia("(max-width: 767px)").matches) {
            return "mobile";
        }
        if (window.matchMedia("(max-width: 1024px)").matches) {
            return "tablet";
        }
        return "desktop";
    }

    var currentViewport = viewportBucket();
    function lockedEverywhere(item) {
        return item && item.locked && item.locked.mobile && item.locked.tablet && item.locked.desktop;
    }
    if (mode === "automatic" && lockedEverywhere(automatic)) { return; }
    if (mode === "manual" && selectors.every(lockedEverywhere)) { return; }

    var latest = null;
    var sent = false;
    var inFlight = false;
    var observer = null;
    var fallbackTimer = 0;
    var requestCredentialsBridge = window.__ultracacheLcpRequestCredentialsV124 || null;
    var runtimeImageRequestModes = requestCredentialsBridge && requestCredentialsBridge.modes
        ? requestCredentialsBridge.modes
        : Object.create(null);
    var restoreRuntimeImageObserver = requestCredentialsBridge && typeof requestCredentialsBridge.restore === "function"
        ? function () { requestCredentialsBridge.restore(); }
        : null;

    function absoluteUrl(url) {
        var value = String(url || "").trim();
        if (!value) {
            return "";
        }
        try {
            return new URL(value, document.baseURI).href;
        } catch (error) {
            return value;
        }
    }

    function normalizeRequestCredentialsMode(value, image) {
        var mode = value === null || typeof value === "undefined" ? "" : String(value).toLowerCase();
        if (mode === "use-credentials") {
            return "use-credentials";
        }
        if (mode === "anonymous") {
            return "anonymous";
        }
        if (mode === "") {
            try {
                return image && typeof image.hasAttribute === "function" && image.hasAttribute("crossorigin") ? "anonymous" : "none";
            } catch (error) {
                return "none";
            }
        }
        return "none";
    }

    function requestCredentialsModeForObservation(element, resourceUrl, resourceType) {
        if (!observeRequestCredentials || ["image", "background", "poster"].indexOf(resourceType) === -1) {
            return "unknown";
        }

        var tag = element && element.tagName ? String(element.tagName).toLowerCase() : "";
        if ((tag === "img" || tag === "image") && element) {
            return normalizeRequestCredentialsMode(element.crossOrigin, element);
        }

        // The LCP entry identifies the painted CSS background, not a helper
        // Image that happened to fetch the same URL. CSS background requests
        // use no-CORS even when a slider's image loader uses anonymous CORS.
        if (resourceType === "background") {
            return "none";
        }

        var normalizedUrl = absoluteUrl(resourceUrl);
        if (normalizedUrl && runtimeImageRequestModes[normalizedUrl]) {
            return runtimeImageRequestModes[normalizedUrl];
        }

        return "unavailable";
    }

    function extractCssUrl(value) {
        var match = String(value || "").match(/url\(\s*["']?([^"')]+)["']?\s*\)/i);
        return match && match[1] ? absoluteUrl(match[1]) : "";
    }

    function escapeIdentifier(value) {
        if (window.CSS && typeof window.CSS.escape === "function") {
            return window.CSS.escape(String(value || ""));
        }
        return String(value || "").replace(/[^A-Za-z0-9_-]/g, "\\$&");
    }

    function elementDescriptor(element) {
        if (!element || element.nodeType !== 1) {
            return "unknown";
        }
        var tag = element.tagName ? String(element.tagName).toLowerCase() : "unknown";
        if (element.id) {
            return "#" + escapeIdentifier(element.id);
        }
        var classes = [];
        if (element.classList && element.classList.length) {
            for (var i = 0; i < element.classList.length && classes.length < 3; i++) {
                var className = String(element.classList[i] || "").trim();
                if (className) {
                    classes.push("." + escapeIdentifier(className));
                }
            }
        }
        return tag + classes.join("");
    }

    function manualPlainIdTarget(selector) {
        return /^[A-Za-z0-9_-]+$/.test(String(selector || "")) ? document.getElementById(selector) : null;
    }

    function findSelectorMatch(element) {
        if (!element || element.nodeType !== 1) {
            return null;
        }
        for (var i = 0; i < selectors.length; i++) {
            var item = selectors[i] || {};
            if (item.locked && item.locked[currentViewport]) {
                continue;
            }
            try {
                var plainTarget = manualPlainIdTarget(item.selector);
                if (item.selector && (plainTarget ? plainTarget === element : element.matches(item.selector))) {
                    return item;
                }
            } catch (error) {}
        }
        for (var j = 0; j < selectors.length; j++) {
            var scoped = selectors[j] || {};
            if (!scoped.selector || (scoped.locked && scoped.locked[currentViewport])) {
                continue;
            }
            try {
                var plainTarget = manualPlainIdTarget(scoped.selector);
                var nodes = plainTarget ? [plainTarget] : document.querySelectorAll(scoped.selector);
                for (var n = 0; n < nodes.length; n++) {
                    if (nodes[n] === element || nodes[n].contains(element)) {
                        return scoped;
                    }
                }
            } catch (error) {}
        }
        return null;
    }

    function firstVideoSourceUrl(element) {
        if (!element || typeof element.querySelector !== "function") {
            return "";
        }
        try {
            var source = element.querySelector("source[src]");
            return source ? absoluteUrl(source.currentSrc || source.src || source.getAttribute("src") || "") : "";
        } catch (error) {
            return "";
        }
    }

    function classify(entry, element) {
        var tag = element && element.tagName ? String(element.tagName).toLowerCase() : "";
        var entryUrl = entry && entry.url ? absoluteUrl(entry.url) : "";
        var url = entryUrl;
        var type = "unknown";

        if (tag === "video") {
            var posterUrl = absoluteUrl(element.poster || element.getAttribute("poster") || "");
            var videoUrl = absoluteUrl(element.currentSrc || element.src || element.getAttribute("src") || "") || firstVideoSourceUrl(element);

            if (posterUrl && (!entryUrl || entryUrl === posterUrl)) {
                url = posterUrl;
                type = "poster";
            } else {
                url = entryUrl || videoUrl || posterUrl;
                type = (entryUrl || videoUrl) ? "video" : (posterUrl ? "poster" : "unknown");
            }
        } else if (tag === "img" || tag === "image") {
            var directImageUrl = absoluteUrl(element.currentSrc || element.src || element.getAttribute("src") || "");
            url = entryUrl || directImageUrl;
            type = url ? "image" : "unknown";
        } else {
            if (!url && window.getComputedStyle) {
                try {
                    url = extractCssUrl(window.getComputedStyle(element).backgroundImage);
                } catch (error) {}
            }
            type = url ? "background" : "text";
        }
        return {
            resourceType: type,
            resourceUrl: url,
            requestCredentialsMode: requestCredentialsModeForObservation(element, url, type),
            tag: tag,
            elementSelector: elementDescriptor(element)
        };
    }

    function remember(entry) {
        var element = entry && entry.element ? entry.element : null;
        if (!element) {
            return;
        }
        currentViewport = viewportBucket();
        var selector = mode === "automatic" ? automatic : findSelectorMatch(element);
        if (!selector || !selector.hash || !selector.token || (selector.locked && selector.locked[currentViewport])) {
            latest = null;
            return;
        }
        latest = {selector: selector, observed: classify(entry, element), viewport: currentViewport};
    }

    function clearFallbackTimer() {
        if (fallbackTimer) {
            window.clearTimeout(fallbackTimer);
            fallbackTimer = 0;
        }
    }

    function sendObservation() {
        if (sent || inFlight || !latest || !latest.selector || !latest.observed) {
            return;
        }
        clearFallbackTimer();
        if (observer && typeof observer.disconnect === "function") {
            observer.disconnect();
        }
        if (typeof restoreRuntimeImageObserver === "function") {
            restoreRuntimeImageObserver();
        }
        sent = true;
        inFlight = true;
        var body = new URLSearchParams();
        body.set("action", config.action || "ultracache_lcp_observation");
        body.set("pageUrl", config.pageUrl);
        body.set("mode", mode);
        body.set("token", latest.selector.token || "");
        body.set("selectorHash", latest.selector.hash || "");
        body.set("viewport", latest.viewport);
        body.set("resourceType", latest.observed.resourceType || "unknown");
        body.set("resourceUrl", latest.observed.resourceUrl || "");
        body.set("requestCredentialsMode", latest.observed.requestCredentialsMode || "unknown");
        body.set("tag", latest.observed.tag || "");
        body.set("elementSelector", latest.observed.elementSelector || "unknown");
        var sampleId = "";
        try {
            var bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            for (var n = 0; n < bytes.length; n++) { sampleId += ("0" + bytes[n].toString(16)).slice(-2); }
        } catch (error) {
            for (var j = 0; j < 32; j++) { sampleId += Math.floor(Math.random() * 16).toString(16); }
        }
        body.set("sampleId", sampleId);
        function markDelivery(value) {
            try { document.documentElement.setAttribute("data-ultracache-lcp-observation", value); } catch (error) {}
        }
        function deliver(attempt) {
            inFlight = true;
            var retryable = true;
            Promise.resolve().then(function () {
                return fetch(config.ajaxUrl, {
                    method: "POST", credentials: "same-origin",
                    headers: {"Content-Type": "application/x-www-form-urlencoded;charset=UTF-8"},
                    body: body.toString(), keepalive: true
                });
            }).then(function (response) {
                retryable = response.status >= 500 || response.status === 429 || response.status === 409;
                if (!response.ok) { throw new Error("LCP observation HTTP " + response.status); }
                retryable = false;
                return response.json();
            }).then(function (result) {
                if (!result || !result.success) { throw new Error("LCP observation was not acknowledged"); }
                markDelivery("acknowledged");
            }).catch(function () {
                if (retryable && attempt < 2) {
                    markDelivery("retrying");
                    window.setTimeout(function () { deliver(attempt + 1); }, 750);
                } else { markDelivery("failed"); }
            }).finally(function () { inFlight = false; });
        }
        deliver(1);
    }

    try {
        observer = new PerformanceObserver(function (list) {
            var entries = list.getEntries();
            for (var i = 0; i < entries.length; i++) {
                remember(entries[i]);
            }
        });
        observer.observe({type: "largest-contentful-paint", buffered: true});
    } catch (error) {
        if (typeof restoreRuntimeImageObserver === "function") {
            restoreRuntimeImageObserver();
        }
        return;
    }

    function finalizeObservation() {
        if (sent) { return; }
        if (observer && typeof observer.takeRecords === "function") {
            var pendingEntries = observer.takeRecords();
            for (var i = 0; i < pendingEntries.length; i++) {
                remember(pendingEntries[i]);
            }
        }
        sendObservation();
        if (!sent) {
            sent = true;
            clearFallbackTimer();
            if (observer) { observer.disconnect(); }
            if (typeof restoreRuntimeImageObserver === "function") { restoreRuntimeImageObserver(); }
        }
    }

    function scheduleTimedFinalization() {
        if (fallbackTimer || sent) {
            return;
        }
        fallbackTimer = window.setTimeout(finalizeObservation, 5000);
    }

    window.addEventListener("pagehide", finalizeObservation, {once: true});
    document.addEventListener("visibilitychange", function () {
        if (document.visibilityState === "hidden") { finalizeObservation(); }
    });

    if (document.readyState === "complete") {
        scheduleTimedFinalization();
    } else {
        window.addEventListener("load", scheduleTimedFinalization, {once: true});
    }
}());
