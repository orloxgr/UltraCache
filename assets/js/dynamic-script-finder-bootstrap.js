(function (window, document) {
    'use strict';

    if (window.__ultracacheDynamicScriptFinderV31211) {
        return;
    }

    function decodeConfig(encoded) {
        encoded = String(encoded || '').trim();
        if (!encoded) {
            return {};
        }
        try {
            encoded = encoded.replace(/-/g, '+').replace(/_/g, '/');
            while (encoded.length % 4) {
                encoded += '=';
            }
            var binary = window.atob(encoded);
            var json = binary;
            try {
                json = decodeURIComponent(Array.prototype.map.call(binary, function (ch) {
                    return '%' + ('00' + ch.charCodeAt(0).toString(16)).slice(-2);
                }).join(''));
            } catch (e) {}
            return JSON.parse(json) || {};
        } catch (e) {
            return {};
        }
    }

    var config = window.ultracacheDynamicScriptFinderConfig || {};
    var bootstrapPolicy = decodeConfig(config.encodedPolicy || '');
    var nativePatterns = Array.isArray(bootstrapPolicy.nativePatterns) ? bootstrapPolicy.nativePatterns.map(function (item) {
        return String(item || '').trim().toLowerCase();
    }).filter(Boolean) : [];
    var deferPatterns = Array.isArray(bootstrapPolicy.deferPatterns) ? bootstrapPolicy.deferPatterns.map(function (item) {
        return String(item || '').trim().toLowerCase();
    }).filter(Boolean) : [];
    var realCookieBannerCompatibility = !!bootstrapPolicy.realCookieBannerCompatibility;
    var realCookieBannerInfrastructurePatterns = Array.isArray(bootstrapPolicy.realCookieBannerInfrastructurePatterns) ? bootstrapPolicy.realCookieBannerInfrastructurePatterns.map(function (item) {
        return String(item || '').trim().toLowerCase();
    }).filter(Boolean) : [];
    var complianzCompatibility = !!bootstrapPolicy.complianzCompatibility;
    var complianzInfrastructurePatterns = Array.isArray(bootstrapPolicy.complianzInfrastructurePatterns) ? bootstrapPolicy.complianzInfrastructurePatterns.map(function (item) {
        return String(item || '').trim().toLowerCase();
    }).filter(Boolean) : [];
    var releasePhase = 0;
    var classifier = null;
    var executor = null;
    var auditRecorder = null;
    var internalMutation = false;
    var registrySequence = 0;
    var registryStats = { seen: 0, native: 0, defer: 0, delay: 0, pending: 0, escaped: 0 };
    var registryWeak = typeof window.WeakMap === 'function' ? new window.WeakMap() : null;
    var writeRegistry = Object.create(null);
    var writeRegistryCount = 0;
    var pendingConnectedDispatch = [];
    var dispatchingPendingConnected = false;
    var freshScripts = typeof window.WeakMap === 'function' ? new window.WeakMap() : null;
    var freshFallback = [];
    var freshCount = 0;
    var connectionObserver = null;

    var NodeProto = window.Node && window.Node.prototype;
    var ElementProto = window.Element && window.Element.prototype;
    var ScriptProto = window.HTMLScriptElement && window.HTMLScriptElement.prototype;
    var DocumentProto = window.Document && window.Document.prototype;
    var DocumentFragmentProto = window.DocumentFragment && window.DocumentFragment.prototype;
    var RangeProto = window.Range && window.Range.prototype;
    var cloneNode = NodeProto && NodeProto.cloneNode;
    var appendChild = NodeProto && NodeProto.appendChild;
    var insertBefore = NodeProto && NodeProto.insertBefore;
    var replaceChild = NodeProto && NodeProto.replaceChild;
    var setAttribute = ElementProto && ElementProto.setAttribute;
    var getAttribute = ElementProto && ElementProto.getAttribute;
    var removeAttribute = ElementProto && ElementProto.removeAttribute;
    var hasAttribute = ElementProto && ElementProto.hasAttribute;
    var write = DocumentProto && DocumentProto.write;
    var writeln = DocumentProto && DocumentProto.writeln;
    var documentOpen = DocumentProto && DocumentProto.open;
    var documentClose = DocumentProto && DocumentProto.close;
    var srcDescriptor = ScriptProto ? Object.getOwnPropertyDescriptor(ScriptProto, 'src') : null;
    var elementAppend = ElementProto && ElementProto.append;
    var elementPrepend = ElementProto && ElementProto.prepend;
    var elementBefore = ElementProto && ElementProto.before;
    var elementAfter = ElementProto && ElementProto.after;
    var elementReplaceWith = ElementProto && ElementProto.replaceWith;
    var elementReplaceChildren = ElementProto && ElementProto.replaceChildren;
    var elementInsertAdjacentElement = ElementProto && ElementProto.insertAdjacentElement;
    var documentAppend = DocumentProto && DocumentProto.append;
    var documentPrepend = DocumentProto && DocumentProto.prepend;
    var documentReplaceChildren = DocumentProto && DocumentProto.replaceChildren;
    var fragmentAppend = DocumentFragmentProto && DocumentFragmentProto.append;
    var fragmentPrepend = DocumentFragmentProto && DocumentFragmentProto.prepend;
    var fragmentReplaceChildren = DocumentFragmentProto && DocumentFragmentProto.replaceChildren;
    var rangeInsertNode = RangeProto && RangeProto.insertNode;

    function attr(node, name) {
        try {
            return String(getAttribute.call(node, name) || '');
        } catch (e) {
            return '';
        }
    }

    function has(node, name) {
        try {
            return !!hasAttribute.call(node, name);
        } catch (e) {
            return false;
        }
    }

    function put(node, name, value) {
        internalMutation = true;
        try { setAttribute.call(node, name, String(value)); } catch (e) {}
        internalMutation = false;
    }

    function remove(node, name) {
        internalMutation = true;
        try { removeAttribute.call(node, name); } catch (e) {}
        internalMutation = false;
    }

    function isScript(node) {
        return !!(node && String(node.tagName || node.nodeName || '').toLowerCase() === 'script');
    }

    function executable(node) {
        var type = attr(node, 'type').toLowerCase();
        if (!type || type === 'module') { return true; }
        var classic = type.replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '');
        return ['application/ecmascript', 'application/javascript', 'application/x-ecmascript', 'application/x-javascript', 'text/ecmascript', 'text/javascript', 'text/javascript1.0', 'text/javascript1.1', 'text/javascript1.2', 'text/javascript1.3', 'text/javascript1.4', 'text/javascript1.5', 'text/jscript', 'text/livescript', 'text/x-ecmascript', 'text/x-javascript'].indexOf(classic) !== -1;
    }

    function hasExecutablePayload(node, prospectiveSrc) {
        if (String(prospectiveSrc || attr(node, 'src') || '').trim()) {
            return true;
        }
        return String(node && (typeof node.__ultracacheWriteBody === 'string' ? node.__ultracacheWriteBody : (node.text || node.textContent)) || '').trim() !== '';
    }

    function isFreshScript(node) {
        return freshScripts ? freshScripts.has(node) : freshFallback.indexOf(node) !== -1;
    }

    function rememberFreshScript(node) {
        if (!isScript(node)) { return; }
        var ownerDocument = node.ownerDocument;
        var ownerView = ownerDocument && ownerDocument.defaultView || window;
        if ((typeof ownerView.HTMLScriptElement === 'function' && !(node instanceof ownerView.HTMLScriptElement))
            || isFreshScript(node)) { return; }
        // A script created in an accessible frame can later be adopted here.
        // Track its native connections there too, so an already-started script
        // is retired before main-document insertion, just like our own nodes.
        if (connectionObserver && ownerDocument && ownerDocument !== document) {
            connectionObserver.observe(ownerDocument, { childList: true, subtree: true });
        }
        if (freshScripts) { freshScripts.set(node, true); }
        else { freshFallback.push(node); }
        // Use the real executing bootstrap, not a predicted source dependency.
        var creator = document.currentScript;
        var queuePattern = creator && attr(creator, 'data-ultracache-queue-pattern');
        if (queuePattern) { put(node, 'data-ultracache-inherited-safe-pattern', queuePattern); }
        freshCount++;
    }

    function forgetFreshScript(node) {
        if (!isFreshScript(node)) { return; }
        if (freshScripts) { freshScripts.delete(node); }
        else { freshFallback.splice(freshFallback.indexOf(node), 1); }
        freshCount--;
    }

    function scriptNodes(node) {
        if (isScript(node)) { return [node]; }
        return node && node.querySelectorAll ? Array.prototype.slice.call(node.querySelectorAll('script')) : [];
    }

    function ownedHeldScript(node) {
        var entry = freshScripts && registryWeak ? registryWeak.get(node) : node && node.__ultracacheRuntimeRegistryEntry;
        return !!(entry && entry.seen && attr(node, 'data-ultracache-dynamic') === '1'
            && attr(node, 'type') === 'text/ultracache-delayed-js');
    }

    // A cached native insertion method can connect/execute a known fresh node
    // without entering our wrappers. Drain that connection history before any
    // later insertion, rather than treating an already-started script as new.
    function retireNativeConnections(records) {
        if (!freshCount && !writeRegistryCount) { return; }
        for (var i = 0; i < records.length; i++) {
            var roots = Array.prototype.slice.call(records[i].addedNodes || []).concat(Array.prototype.slice.call(records[i].removedNodes || []));
            // Setting text on an empty connected script can start it natively.
            if (isScript(records[i].target)) { roots.push(records[i].target); }
            for (var j = 0; j < roots.length; j++) {
                var scripts = scriptNodes(roots[j]);
                for (var k = 0; k < scripts.length; k++) {
                    if (writeRegistryCount && attr(scripts[k], 'data-ultracache-write-registry')) { registryEntry(scripts[k]); }
                    if (isFreshScript(scripts[k]) && !ownedHeldScript(scripts[k]) && hasExecutablePayload(scripts[k], '')) {
                        forgetFreshScript(scripts[k]);
                    }
                }
            }
        }
    }

    function drainNativeConnections() {
        if (connectionObserver && (freshCount || writeRegistryCount)) { retireNativeConnections(connectionObserver.takeRecords()); }
    }

    function canPrepareDynamicScript(node) {
        drainNativeConnections();
        return isFreshScript(node) || ownedHeldScript(node);
    }

    function rememberFreshCopies(original, copy) {
        if (!freshCount || (!isScript(copy) && !copy.firstChild)) { return; }
        var originals = scriptNodes(original);
        var copies = scriptNodes(copy);
        for (var i = 0; i < copies.length; i++) {
            if (isFreshScript(originals[i])) { rememberFreshScript(copies[i]); }
        }
    }

    var factoryPrototypes = typeof window.WeakSet === 'function' ? new window.WeakSet() : null;
    var factoryPrototypeFallback = [];
    function observeScriptFactories(view) {
        var proto = view.Document && view.Document.prototype;
        if (!proto || (factoryPrototypes ? factoryPrototypes.has(proto) : factoryPrototypeFallback.indexOf(proto) !== -1)) { return; }
        if (factoryPrototypes) { factoryPrototypes.add(proto); }
        else { factoryPrototypeFallback.push(proto); }
        ['createElement', 'createElementNS'].forEach(function (name) {
            var original = proto[name];
            if (typeof original !== 'function') { return; }
            proto[name] = function () {
                var node = original.apply(this, arguments);
                rememberFreshScript(node);
                return node;
            };
        });
        if (typeof proto.importNode === 'function') {
            var importNode = proto.importNode;
            proto.importNode = function (node) {
                drainNativeConnections();
                var copy = importNode.apply(this, arguments);
                rememberFreshCopies(node, copy);
                return copy;
            };
        }
        var rangeProto = view.Range && view.Range.prototype;
        if (rangeProto && typeof rangeProto.createContextualFragment === 'function') {
            var contextualFragment = rangeProto.createContextualFragment;
            rangeProto.createContextualFragment = function () {
                var fragment = contextualFragment.apply(this, arguments);
                scriptNodes(fragment).forEach(rememberFreshScript);
                return fragment;
            };
        }
        // Capture a same-origin factory when the author actually obtains its
        // realm, including frames created inside an already observed realm.
        // Native getters retain the browser's origin and sandbox checks.
        var iframeProto = view.HTMLIFrameElement && view.HTMLIFrameElement.prototype;
        var frameDocumentDescriptor = iframeProto && Object.getOwnPropertyDescriptor(iframeProto, 'contentDocument');
        if (frameDocumentDescriptor && typeof frameDocumentDescriptor.get === 'function') {
            ['contentWindow', 'contentDocument'].forEach(function (name) {
                var descriptor = Object.getOwnPropertyDescriptor(iframeProto, name);
                if (!descriptor || !descriptor.configurable || typeof descriptor.get !== 'function') { return; }
                var originalGet = descriptor.get;
                descriptor.get = function () {
                    var value = originalGet.call(this);
                    var frameDocument = name === 'contentDocument' ? value : frameDocumentDescriptor.get.call(this);
                    if (frameDocument && frameDocument.defaultView) { observeScriptFactories(frameDocument.defaultView); }
                    return value;
                };
                Object.defineProperty(iframeProto, name, descriptor);
            });
        }
    }
    observeScriptFactories(window);


    if (typeof window.MutationObserver === 'function') {
        connectionObserver = new window.MutationObserver(function (records) {
            retireNativeConnections(records);
            // A captured handoff may connect through a cached native API.
            // Its actual connection wakes delivery without another DOM call.
            dispatchPendingConnected();
        });
        connectionObserver.observe(document, { childList: true, subtree: true });
    }

    if (typeof cloneNode === 'function') {
        NodeProto.cloneNode = function (deep) {
            drainNativeConnections();
            var copy = cloneNode.apply(this, arguments);
            rememberFreshCopies(this, copy);
            return copy;
        };
    }

    function authorOptOut(node) {
        // Same explicit author declarations as the registered/HTML PHP router.
        var disabledValues = ['false', '0', 'off', 'no'];
        if (has(node, 'data-cfasync') && disabledValues.indexOf(attr(node, 'data-cfasync').trim().toLowerCase()) !== -1) {
            return true;
        }
        var markers = ['data-no-defer', 'data-noptimize', 'data-no-optimize',
            'data-skip-moving', 'data-skip-lazy-load', 'nitro-exclude', 'data-dont-merge',
            'data-wpmeteor-nooptimize', 'data-pagespeed-no-defer', 'consent-skip-blocker',
            'data-consent-skip-blocker'];
        for (var i = 0; i < markers.length; i++) {
            if (has(node, markers[i]) && disabledValues.indexOf(attr(node, markers[i]).trim().toLowerCase()) === -1) {
                return true;
            }
        }
        return false;
    }

    // Complianz copies attributes from its inert template to the executable
    // script it creates after authorization. Preserve that native scheduling;
    // an UltraCache interaction/timer must not become a second consent gate.
    // This only marks optimizer ownership: it never changes type/src or calls
    // the CMP's release API. Rejection and revocation remain with Complianz.
    if (complianzCompatibility && document.addEventListener) {
        document.addEventListener('cmplz_before_category', function () {
            if (!document.querySelectorAll || typeof window.cmplz_has_consent !== 'function') { return; }
            var templates = document.querySelectorAll('script[type="text/plain"][data-category],script[type="text/plain"][data-service]');
            for (var i = 0; i < templates.length; i++) {
                var template = templates[i];
                var category = attr(template, 'data-category');
                var service = attr(template, 'data-service');
                try {
                    var allowed = service
                        ? typeof window.cmplz_has_service_consent === 'function' && window.cmplz_has_service_consent(service, category) === true
                        : !!category && window.cmplz_has_consent(category) === true;
                    if (allowed) { put(template, 'data-no-defer', '1'); }
                } catch (e) {}
            }
        });
    }

    function internalBypass(node) {
        return attr(node, 'data-ultracache-finder-bypass') === '1'
            || attr(node, 'data-ultracache-delayed') === '1';
    }

    function registryEntry(node) {
        if (!node) {
            return null;
        }
        var entry = null;
        if (registryWeak) {
            try { entry = registryWeak.get(node) || null; } catch (e) {}
        } else {
            try { entry = node.__ultracacheRuntimeRegistryEntry || null; } catch (e) {}
        }
        var transfer = attr(node, 'data-ultracache-write-registry');
        if (!entry && transfer && writeRegistry[transfer]) {
            entry = writeRegistry[transfer];
            delete writeRegistry[transfer];
            writeRegistryCount--;
            remove(node, 'data-ultracache-write-registry');
            if (registryWeak) { registryWeak.set(node, entry); }
            else { node.__ultracacheRuntimeRegistryEntry = entry; }
            if (entry.writeRoute) { queueWriteDispatch(node, entry.writeRoute); delete entry.writeRoute; }
        }
        if (!entry) {
            entry = { id: ++registrySequence, seen: false, lane: '', pending: false, escaped: false };
            if (registryWeak) {
                try { registryWeak.set(node, entry); } catch (e) {}
            } else {
                try { node.__ultracacheRuntimeRegistryEntry = entry; } catch (e) {}
            }
        }
        return entry;
    }

    function registerSeen(node) {
        var entry = registryEntry(node);
        if (entry && !entry.seen) {
            entry.seen = true;
            registryStats.seen++;
            put(node, 'data-ultracache-runtime-seen', '1');
        }
        return entry;
    }

    function registerPending(node) {
        var entry = registerSeen(node);
        if (!entry) {
            return;
        }
        if (!entry.pending) {
            entry.pending = true;
            registryStats.pending++;
        }
        put(node, 'data-ultracache-runtime-lane', 'pending');
        put(node, 'data-ultracache-runtime-reason', 'dynamic-unclassified');
    }

    function registerFinal(node, route, caughtBy) {
        var lane = route && ['native', 'defer', 'delay'].indexOf(String(route.lane || '').toLowerCase()) !== -1
            ? String(route.lane || '').toLowerCase()
            : '';
        var entry = registerSeen(node);
        if (!entry || !lane) {
            if (entry && !entry.escaped) {
                entry.escaped = true;
                registryStats.escaped++;
            }
            put(node, 'data-ultracache-runtime-escaped', '1');
            return false;
        }
        if (entry.pending) {
            entry.pending = false;
            registryStats.pending = Math.max(0, registryStats.pending - 1);
        }
        if (entry.lane && registryStats[entry.lane] > 0) {
            registryStats[entry.lane]--;
        }
        entry.lane = lane;
        registryStats[lane]++;
        put(node, 'data-ultracache-runtime-lane', lane);
        put(node, 'data-ultracache-runtime-reason', String(route.reason || 'dynamic-classified'));
        put(node, 'data-ultracache-runtime-caught-by', String(caughtBy || 'dynamic-finder'));
        put(node, 'data-ultracache-runtime-interaction-eligible', route.interactionEligible === false ? '0' : '1');
        if (route.ruleId) {
            put(node, 'data-ultracache-runtime-rule', String(route.ruleId));
        }
        if (route.matchedPattern) {
            put(node, 'data-ultracache-runtime-pattern', String(route.matchedPattern));
        }
        return true;
    }

    function registrySnapshot() {
        var classified = registryStats.native + registryStats.defer + registryStats.delay;
        return {
            seen: registryStats.seen,
            native: registryStats.native,
            defer: registryStats.defer,
            delay: registryStats.delay,
            pending: registryStats.pending,
            escaped: registryStats.escaped,
            classified: classified,
            invariantPassed: registryStats.escaped === 0 && registryStats.pending === 0 && registryStats.seen === classified
        };
    }

    function controlledRouteNeedsDispatch(route) {
        if (!route) {
            return false;
        }
        if (route.lane === 'defer') {
            return true;
        }
        return route.lane === 'delay' && canExecute(route);
    }

    function heldRoute(node) {
        if (!node || attr(node, 'data-ultracache-dynamic') !== '1' || attr(node, 'type') !== 'text/ultracache-delayed-js') {
            return null;
        }
        var lane = attr(node, 'data-ultracache-runtime-lane').toLowerCase();
        if (['defer', 'delay'].indexOf(lane) === -1) {
            return null;
        }
        return {
            lane: lane,
            reason: attr(node, 'data-ultracache-runtime-reason') || 'dynamic-classified',
            ruleId: attr(node, 'data-ultracache-runtime-rule'),
            matchedPattern: attr(node, 'data-ultracache-runtime-pattern'),
            interactionEligible: attr(node, 'data-ultracache-runtime-interaction-eligible') !== '0'
        };
    }

    function dispatchControlled(node, route, streamBatch) {
        if (!node || !route || typeof executor !== 'function') {
            return false;
        }
        try {
            executor(node, route, streamBatch);
            return true;
        } catch (e) {
            var entry = registryEntry(node);
            if (entry && !entry.escaped) {
                entry.escaped = true;
                registryStats.escaped++;
            }
            put(node, 'data-ultracache-runtime-escaped', '1');
            return false;
        }
    }

    function notifyAudit(node, route, prospectiveSrc, caughtBy) {
        if (typeof auditRecorder !== 'function' || !route || ['native', 'defer', 'delay'].indexOf(String(route.lane || '').toLowerCase()) === -1) {
            return;
        }
        try {
            auditRecorder(node, route, String(prospectiveSrc || attr(node, 'src') || attr(node, 'data-ultracache-src') || ''), String(caughtBy || 'dynamic-finder'));
        } catch (e) {}
    }

    function runtimeCandidateHaystack(node, src) {
        var haystack = String(src || attr(node, 'src') || '') + ' ' + attr(node, 'id') + ' ';
        if (!src) {
            haystack += String(typeof node.__ultracacheWriteBody === 'string' ? node.__ultracacheWriteBody : (node.text || node.textContent || ''));
        }
        if (node.attributes) {
            try {
                for (var i = 0; i < node.attributes.length; i++) {
                    var item = node.attributes[i], name = String(item.name).toLowerCase();
                    if (name.indexOf('data-ultracache-') !== 0 && !(name === 'type' && item.value === 'text/ultracache-delayed-js')) {
                        haystack += ' ' + item.name + '=' + String(item.value || '');
                    }
                }
            } catch (e) {}
        }
        var originalAttrs = decodeConfig(attr(node, 'data-ultracache-attrs'));
        Object.keys(originalAttrs).forEach(function (name) {
            if (name.toLowerCase().indexOf('data-ultracache-') !== 0) {
                haystack += ' ' + name + '=' + String(originalAttrs[name] || '');
            }
        });
        return haystack.toLowerCase();
    }

    function firstRuntimePattern(haystack, patterns) {
        for (var i = 0; i < patterns.length; i++) {
            if (patterns[i] && haystack.indexOf(patterns[i]) !== -1) {
                return patterns[i];
            }
        }
        return '';
    }

    function visibleNative(node, src) {
        return !!firstRuntimePattern(runtimeCandidateHaystack(node, src), nativePatterns);
    }

    function realCookieBannerInfrastructure(node, src) {
        if (!realCookieBannerCompatibility || !realCookieBannerInfrastructurePatterns.length) {
            return '';
        }
        return firstRuntimePattern(runtimeCandidateHaystack(node, src), realCookieBannerInfrastructurePatterns);
    }

    function complianzInfrastructure(node, src) {
        if (!complianzCompatibility || !complianzInfrastructurePatterns.length) {
            return '';
        }
        return firstRuntimePattern(runtimeCandidateHaystack(node, src), complianzInfrastructurePatterns);
    }

    function encodeAttrs(node) {
        var attrs = {};
        try {
            for (var i = 0; node.attributes && i < node.attributes.length; i++) {
                var item = node.attributes[i];
                if (!item || !item.name) {
                    continue;
                }
                var name = String(item.name).toLowerCase();
                if (name === 'src' || name.indexOf('data-ultracache-') === 0) {
                    continue;
                }
                attrs[item.name] = String(item.value || '');
            }
            return window.btoa(unescape(encodeURIComponent(JSON.stringify(attrs))));
        } catch (e) {
            return '';
        }
    }

    function canExecute(route) {
        if (!route || route.lane !== 'delay') {
            return true;
        }
        return route.interactionEligible ? releasePhase >= 1 : releasePhase >= 2;
    }

    function hold(node, route, prospectiveSrc) {
        var src = String(prospectiveSrc || attr(node, 'src') || '');
        var attrs = encodeAttrs(node);
        var originalType = attr(node, 'type');
        if (attrs) {
            put(node, 'data-ultracache-attrs', attrs);
        }
        put(node, 'data-ultracache-original-type', originalType);
        if (src) {
            put(node, 'data-ultracache-src', src);
            remove(node, 'src');
        } else {
            put(node, 'data-ultracache-inline', '1');
        }
        put(node, 'data-ultracache-dynamic', '1');
        if (!route || route.lane === 'pending') {
            put(node, 'data-ultracache-dynamic-unclassified', '1');
            put(node, 'data-ultracache-delay-reason', 'dynamic-unclassified');
        } else {
            put(node, 'data-ultracache-delay-reason', route.reason || 'dynamic-delay');
            if (route.matchedPattern) {
                put(node, 'data-ultracache-delay-pattern', route.matchedPattern);
            }
        }
        put(node, 'type', 'text/ultracache-delayed-js');
    }

    function prepare(node, prospectiveSrc, caughtBy) {
        caughtBy = String(caughtBy || 'dynamic-finder');
        // Dynamic inert RCB templates retain provider ownership when cloned
        // after consent. This never changes their type or executable source.
        if (realCookieBannerCompatibility && isScript(node) && attr(node, 'type').toLowerCase() === 'application/consent'
            && attr(node, 'consent-required') && attr(node, 'consent-by') && attr(node, 'consent-id')) {
            put(node, 'data-no-defer', '1');
        }
        if (!isScript(node) || !executable(node) || !hasExecutablePayload(node, prospectiveSrc)) {
            return { lane: 'native', executable: false };
        }
        if (internalBypass(node)) {
            return { lane: 'native', executable: true, internal: true };
        }
        registerSeen(node);
        if (authorOptOut(node)) {
            var optOutRoute = { lane: 'native', reason: 'explicit-author-optimizer-opt-out', ruleId: 'explicit-author-opt-out', interactionEligible: true };
            registerFinal(node, optOutRoute, caughtBy);
            notifyAudit(node, optOutRoute, prospectiveSrc, caughtBy);
            return optOutRoute;
        }
        if (visibleNative(node, prospectiveSrc)) {
            var nativeRoute = { lane: 'native', reason: 'visible-do-not-defer-or-delay', ruleId: 'visible-native', interactionEligible: true };
            registerFinal(node, nativeRoute, caughtBy);
            notifyAudit(node, nativeRoute, prospectiveSrc, caughtBy);
            return nativeRoute;
        }
        // Visible Defer precedes integration defaults in the unified policy.
        // Before its classifier is ready, keep that choice pending instead of
        // letting an early CMP-native shortcut execute it irreversibly.
        var visibleDeferPattern = firstRuntimePattern(runtimeCandidateHaystack(node, prospectiveSrc), deferPatterns);
        var rcbInfrastructurePattern = !visibleDeferPattern && realCookieBannerInfrastructure(node, prospectiveSrc);
        if (rcbInfrastructurePattern) {
            var rcbRoute = { lane: 'native', reason: 'explicit-real-cookie-banner-compatibility', ruleId: 'explicit-integration', matchedPattern: rcbInfrastructurePattern, interactionEligible: true };
            registerFinal(node, rcbRoute, caughtBy);
            notifyAudit(node, rcbRoute, prospectiveSrc, caughtBy);
            return rcbRoute;
        }
        var complianzInfrastructurePattern = !visibleDeferPattern && complianzInfrastructure(node, prospectiveSrc);
        if (complianzInfrastructurePattern) {
            var complianzRoute = { lane: 'native', reason: 'explicit-complianz-compatibility', ruleId: 'explicit-integration', matchedPattern: complianzInfrastructurePattern, interactionEligible: true };
            registerFinal(node, complianzRoute, caughtBy);
            notifyAudit(node, complianzRoute, prospectiveSrc, caughtBy);
            return complianzRoute;
        }
        var route = classifier ? classifier(node, String(prospectiveSrc || attr(node, 'src') || ''), false) : { lane: 'pending' };
        if (!route || ['pending', 'native', 'defer', 'delay'].indexOf(String(route.lane || '').toLowerCase()) === -1) {
            route = { lane: 'native', reason: 'dynamic-classification-failsafe', ruleId: 'dynamic-failsafe', interactionEligible: true };
        }
        route.lane = String(route.lane || '').toLowerCase();
        if (route.lane === 'pending') {
            registerPending(node);
            hold(node, route, prospectiveSrc);
            return route;
        }
        registerFinal(node, route, caughtBy);
        notifyAudit(node, route, prospectiveSrc, caughtBy);
        if (route.lane === 'defer' || route.lane === 'delay') {
            hold(node, route, prospectiveSrc);
        }
        return route;
    }

    function prepareTree(node, caughtBy) {
        var actions = [];
        drainNativeConnections();
        // Before release, no newly created script or pending Defer handoff
        // means unrelated DOM insertions need no descendant query. Delayed
        // placeholders are discovered by the release pass when connected.
        if (!freshCount && !pendingConnectedDispatch.length && releasePhase === 0) { return actions; }
        var scripts = scriptNodes(node);
        for (var i = 0; i < scripts.length; i++) {
            var script = scripts[i];
            if (!isFreshScript(script) && !ownedHeldScript(script)) { continue; }
            var route = heldRoute(script) || prepare(script, '', caughtBy);
            if (route && route.executable !== false) { forgetFreshScript(script); }
            if (route && controlledRouteNeedsDispatch(route)) {
                actions.push({ node: script, route: route });
            }
        }
        return actions;
    }

    function rememberPendingConnectedDispatch(node) {
        if (!node || pendingConnectedDispatch.indexOf(node) !== -1) {
            return;
        }
        pendingConnectedDispatch.push(node);
    }

    function dispatchPendingConnected() {
        if (dispatchingPendingConnected || !pendingConnectedDispatch.length) {
            return;
        }
        dispatchingPendingConnected = true;
        try {
            do {
                // Claim the batch before executing scripts: their native
                // reinsertion and callbacks can reenter these same DOM APIs.
                var batch = pendingConnectedDispatch;
                pendingConnectedDispatch = [];
                for (var i = 0; i < batch.length; i++) {
                    var node = batch[i];
                    if (!node) { continue; }
                    if (!node.isConnected) {
                        rememberPendingConnectedDispatch(node);
                        continue;
                    }
                    var route = heldRoute(node);
                    if (route && controlledRouteNeedsDispatch(route)) {
                        dispatchControlled(node, route);
                    }
                }
                // Process work connected by this batch without recursively
                // draining the same owners or spinning on detached elements.
            } while (pendingConnectedDispatch.some(function (node) {
                return node && node.isConnected && controlledRouteNeedsDispatch(heldRoute(node));
            }));
        } finally {
            dispatchingPendingConnected = false;
        }
    }

    function dispatchPrepared(actions) {
        for (var i = 0; i < actions.length; i++) {
            if (!actions[i].node) {
                continue;
            }
            if (actions[i].node.isConnected) {
                var pendingIndex = pendingConnectedDispatch.indexOf(actions[i].node);
                if (pendingIndex !== -1) { pendingConnectedDispatch.splice(pendingIndex, 1); }
                dispatchControlled(actions[i].node, actions[i].route);
            } else {
                rememberPendingConnectedDispatch(actions[i].node);
            }
        }
        dispatchPendingConnected();
    }

    function patch(name, original) {
        if (!NodeProto || typeof original !== 'function') {
            return;
        }
        NodeProto[name] = function (node) {
            var actions = !internalMutation ? prepareTree(node, 'dynamic-finder') : [];
            var result = original.apply(this, arguments);
            dispatchPrepared(actions);
            return result;
        };
    }

    function patchVariadicOn(proto, name, original) {
        if (!proto || typeof original !== 'function') {
            return;
        }
        proto[name] = function () {
            var actions = [];
            if (!internalMutation) {
                for (var i = 0; i < arguments.length; i++) {
                    var found = prepareTree(arguments[i], 'dynamic-finder');
                    if (found.length) {
                        actions = actions.concat(found);
                    }
                }
            }
            var result = original.apply(this, arguments);
            dispatchPrepared(actions);
            return result;
        };
    }

    function patchSingleInsertionOn(proto, name, original, nodeIndex) {
        if (!proto || typeof original !== 'function') {
            return;
        }
        proto[name] = function () {
            var node = arguments[nodeIndex || 0];
            var actions = !internalMutation ? prepareTree(node, 'dynamic-finder') : [];
            var result = original.apply(this, arguments);
            dispatchPrepared(actions);
            return result;
        };
    }

    patch('appendChild', appendChild);
    patch('insertBefore', insertBefore);
    patch('replaceChild', replaceChild);
    patchVariadicOn(ElementProto, 'append', elementAppend);
    patchVariadicOn(ElementProto, 'prepend', elementPrepend);
    patchVariadicOn(ElementProto, 'before', elementBefore);
    patchVariadicOn(ElementProto, 'after', elementAfter);
    patchVariadicOn(ElementProto, 'replaceWith', elementReplaceWith);
    patchVariadicOn(ElementProto, 'replaceChildren', elementReplaceChildren);
    patchSingleInsertionOn(ElementProto, 'insertAdjacentElement', elementInsertAdjacentElement, 1);
    patchVariadicOn(DocumentProto, 'append', documentAppend);
    patchVariadicOn(DocumentProto, 'prepend', documentPrepend);
    patchVariadicOn(DocumentProto, 'replaceChildren', documentReplaceChildren);
    patchVariadicOn(DocumentFragmentProto, 'append', fragmentAppend);
    patchVariadicOn(DocumentFragmentProto, 'prepend', fragmentPrepend);
    patchVariadicOn(DocumentFragmentProto, 'replaceChildren', fragmentReplaceChildren);
    patchSingleInsertionOn(RangeProto, 'insertNode', rangeInsertNode, 0);

    if (ElementProto && typeof setAttribute === 'function') {
        ElementProto.setAttribute = function (name, value) {
            if (!internalMutation && isScript(this) && String(name).toLowerCase() === 'src' && this.isConnected && canPrepareDynamicScript(this)) {
                var route = prepare(this, String(value || ''), 'dynamic-finder-setAttribute-src');
                if (route && route.executable !== false) { forgetFreshScript(this); }
                if (route && (route.lane === 'pending' || route.lane === 'defer' || route.lane === 'delay')) {
                    if (controlledRouteNeedsDispatch(route)) {
                        dispatchControlled(this, route);
                    }
                    return;
                }
            }
            return setAttribute.apply(this, arguments);
        };
    }

    if (srcDescriptor && typeof srcDescriptor.get === 'function' && typeof srcDescriptor.set === 'function') {
        try {
            Object.defineProperty(ScriptProto, 'src', {
                configurable: srcDescriptor.configurable !== false,
                enumerable: !!srcDescriptor.enumerable,
                get: srcDescriptor.get,
                set: function (value) {
                    if (!internalMutation && this.isConnected && canPrepareDynamicScript(this)) {
                        var route = prepare(this, String(value || ''), 'dynamic-finder-src-property');
                        if (route && route.executable !== false) { forgetFreshScript(this); }
                        if (route && (route.lane === 'pending' || route.lane === 'defer' || route.lane === 'delay')) {
                            if (controlledRouteNeedsDispatch(route)) {
                                dispatchControlled(this, route);
                            }
                            return;
                        }
                    }
                    return srcDescriptor.set.call(this, value);
                }
            });
        } catch (e) {}
    }

    function rewriteWrite(value) {
        var html = String(value || '');
        if (html.toLowerCase().indexOf('<script') === -1 || html.toLowerCase().indexOf('</script>') === -1 || !document.createElement) {
            return html;
        }
        try {
            var template = document.createElement('template');
            if (!template || !('content' in template)) {
                return html;
            }
            template.innerHTML = html;
            var scripts = template.content.querySelectorAll ? template.content.querySelectorAll('script') : [];
            for (var i = 0; i < scripts.length; i++) {
                prepare(scripts[i], '', 'dynamic-finder-document-write');
            }
            return template.innerHTML;
        } catch (e) {
            return html;
        }
    }

    function writeArguments(args) {
        var values = Array.prototype.slice.call(args);
        // Native write concatenates string arguments before tokenization. Do
        // not stringify other values here: coercion and TrustedHTML belong to
        // the native sink, including their receiver/error/side-effect behavior.
        if (!values.length || values.some(function (value) { return typeof value !== 'string'; })
            || (window.trustedTypes && window.trustedTypes.defaultPolicy)) {
            return values;
        }
        return [rewriteWrite(values.join(''))];
    }

    var writeState = null;
    var writeSequence = 0;
    var writeDepth = 0;
    var writeBlocking = null;
    var writeDispatch = [];
    var writeDispatchScheduled = false;
    var nativeWriteOwner = null;
    var nativeWriteOwnerSet = false;

    function newWriteState() {
        return { pending: '', raw: '', script: null, templates: 0, foreign: 0, owner: document.currentScript };
    }

    function writeTagEnd(value) {
        var quote = '';
        for (var i = 1; i < value.length; i++) {
            var ch = value.charAt(i);
            if (quote) { if (ch === quote) { quote = ''; } }
            else if (ch === '"' || ch === "'") { quote = ch; }
            else if (ch === '>') { return i + 1; }
        }
        return 0;
    }

    function writePendingSuffix(value, token) {
        for (var length = Math.min(value.length, token.length); length > 0; length--) {
            if (token.indexOf(value.slice(-length).toLowerCase()) === 0) { return length; }
        }
        return 0;
    }

    function restoreWriteScript(entry) {
        if (!entry || !entry.node) { return; }
        var node = entry.node;
        remove(node, 'data-ultracache-write-pending');
        if (!entry.held) { return; }
        if (entry.typePresent) { put(node, 'type', entry.type); } else { remove(node, 'type'); }
        if (entry.srcPresent) { put(node, 'src', entry.src); }
        entry.held = false;
    }

    function beginWriteScript(header) {
        var template = document.createElement('template');
        template.innerHTML = header + '</script>';
        var node = template.content.firstChild;
        if (!isScript(node)) { return header; }
        if (writeBlocking) {
            // A preceding native external script has paused the real parser.
            // No DOM node exists yet: queue a complete classified packet at
            // closure rather than leaving an unresolvable inert opening tag.
            writeState.script = { node: node, template: template, buffered: true, held: false, parts: [] };
            return null;
        }
        var entry = { node: null, held: executable(node) && !authorOptOut(node) && !internalBypass(node),
            type: attr(node, 'type'), typePresent: node.hasAttribute('type'),
            src: attr(node, 'src'), srcPresent: node.hasAttribute('src'), parts: [] };
        var token = String(++writeSequence);
        put(node, 'data-ultracache-write-pending', token);
        if (entry.held) { put(node, 'type', 'text/ultracache-write-pending'); remove(node, 'src'); }
        var serialized = template.innerHTML;
        writeState.script = entry;
        write.call(document, serialized.slice(0, writeTagEnd(serialized)));
        entry.node = document.querySelector('script[data-ultracache-write-pending="' + token + '"]');
        return null;
    }

    function writeScriptCanClose(entry, closing) {
        if (!entry || !entry.node) { return true; }
        var body = entry.parts ? entry.parts.join('') : String(entry.node.textContent || '');
        // The browser owns script-data escaping, including <!-- <script> and
        // double-escaped closing tags. Avoid mirroring its tokenizer in JS.
        if (body.indexOf('<!--') === -1 || !/<script/i.test(body)) { return true; }
        var probe = document.createElement('template');
        probe.innerHTML = '<script>' + body + closing + '<i data-ultracache-write-end="1"></i>';
        return !!probe.content.querySelector('[data-ultracache-write-end="1"]');
    }

    function writeScriptBody(value) {
        var entry = writeState.script;
        if (entry) { entry.parts.push(value); }
        if ((!entry || !entry.buffered) && value) { write.call(document, value); }
    }

    function markBlockingWriteScript(entry, route) {
        var node = entry && entry.node;
        if (!node || entry.buffered || writeBlocking || !route || route.lane !== 'native' || !executable(node)
            || !attr(node, 'src') || node.hasAttribute('async') || node.hasAttribute('defer')
            || node.hasAttribute('nomodule') || attr(node, 'type').toLowerCase().trim() === 'module') { return; }
        writeBlocking = node;
        var clear = function () { if (writeBlocking === node) { writeBlocking = null; } };
        node.addEventListener('load', clear, { once: true });
        node.addEventListener('error', clear, { once: true });
    }

    function queueWriteDispatch(node, route) {
        writeDispatch.push({ node: node, route: route });
        if (writeDispatchScheduled) { return; }
        writeDispatchScheduled = true;
        var flush = function () {
            writeDispatchScheduled = false;
            var ready = writeDispatch.filter(function (item) {
                return item.node && item.node.isConnected && controlledRouteNeedsDispatch(item.route);
            });
            writeDispatch = [];
            if (ready.length) {
                dispatchControlled(ready[0].node, ready[0].route, ready.map(function (item) { return item.node; }));
            }
        };
        if (typeof window.queueMicrotask === 'function') { window.queueMicrotask(flush); }
        else if (window.Promise) { window.Promise.resolve().then(flush); }
        else { window.setTimeout(flush, 0); }
    }

    function flushUnfinishedWrite() {
        if (!writeState) { return; }
        var entry = writeState.script;
        if (entry && entry.buffered) {
            entry.node.textContent = entry.parts.join('');
            var markup = entry.template.innerHTML;
            // A native close/coercion owns the unfinished input. Never invent
            // a closing tag that the caller did not write.
            write.call(document, markup.slice(0, markup.lastIndexOf('</script>')));
        } else { restoreWriteScript(entry); }
        if (writeState.pending) { write.call(document, writeState.pending); }
        writeState = null;
    }

    function streamWrite(input) {
        input = writeState.pending + input;
        writeState.pending = '';
        while (input) {
            if (!writeState) { writeState = newWriteState(); }
            // A native script can synchronously write another partial token
            // while its closing tag is consumed. Nested input precedes ours.
            if (writeState.pending) { input = writeState.pending + input; writeState.pending = ''; }
            var raw = writeState.raw;
            var end = 0;
            if (raw) {
                if (raw === 'plaintext') { write.call(document, input); return; }
                var token = raw === 'comment' ? '-->' : '</' + raw;
                var match = raw === 'comment' ? /--!?\>/.exec(input) : new RegExp('</' + raw + '(?=[\\t\\n\\f\\r />])', 'i').exec(input);
                if (!match) {
                    var suffix = writePendingSuffix(input, token);
                    if (raw === 'comment') { suffix = Math.max(suffix, writePendingSuffix(input, '--!>')); }
                    writeState.pending = suffix ? input.slice(-suffix) : '';
                    var text = suffix ? input.slice(0, -suffix) : input;
                    if (text) { writeScriptBody(text); }
                    return;
                }
                if (match.index) { writeScriptBody(input.slice(0, match.index)); input = input.slice(match.index); }
                end = raw === 'comment' ? match[0].length : writeTagEnd(input);
                if (!end) { writeState.pending = input; return; }
                var closing = input.slice(0, end);
                input = input.slice(end);
                var entry = writeState.script;
                if (entry && entry.buffered) { entry.node.textContent = entry.parts.join(''); }
                if (raw === 'script' && !writeScriptCanClose(entry, closing)) { writeScriptBody(closing); continue; }
                var route = null;
                if (raw === 'script' && entry && entry.node) {
                    restoreWriteScript(entry);
                    // Chromium may defer publishing script text to the DOM
                    // until its closing token. Classify the complete written
                    // input without mutating or duplicating that parser text.
                    entry.node.__ultracacheWriteBody = entry.parts.join('');
                    try {
                        put(entry.node, 'data-ultracache-document-write', '1');
                        route = prepare(entry.node, '', 'dynamic-finder-document-write');
                    } finally { delete entry.node.__ultracacheWriteBody; }
                    markBlockingWriteScript(entry, route);
                }
                writeState.raw = '';
                writeState.script = null;
                // Restoring a NATIVE route before this write preserves the
                // parser's synchronous inline / blocking external semantics.
                if (entry && entry.buffered) {
                    if (route && ['pending', 'defer', 'delay'].indexOf(route.lane) !== -1) {
                        var savedEntry = registryEntry(entry.node);
                        writeRegistry[String(savedEntry.id)] = savedEntry;
                        writeRegistryCount++;
                        if (route.lane !== 'pending') { savedEntry.writeRoute = route; }
                        put(entry.node, 'data-ultracache-write-registry', String(savedEntry.id));
                    }
                    write.call(document, entry.template.innerHTML);
                } else {
                    write.call(document, closing);
                    if (entry && route && controlledRouteNeedsDispatch(route)) { queueWriteDispatch(entry.node, route); }
                }
                continue;
            }
            var start = input.indexOf('<');
            if (start === -1) { write.call(document, input); return; }
            if (start) { write.call(document, input.slice(0, start)); input = input.slice(start); }
            if (input.length === 1 || input === '</' || '<!--'.indexOf(input) === 0) {
                if (input !== '<!--') { writeState.pending = input; return; }
            }
            if (input.slice(0, 4) === '<!--') {
                writeState.raw = 'comment'; write.call(document, '<!--'); input = input.slice(4); continue;
            }
            if (!/^<(?:\/?[a-z]|!|\?)/i.test(input)) { write.call(document, '<'); input = input.slice(1); continue; }
            end = writeTagEnd(input);
            if (!end) { writeState.pending = input; return; }
            var header = input.slice(0, end);
            input = input.slice(end);
            var name = /^<(\/?)([a-z][a-z0-9:-]*)/i.exec(header);
            if (name) {
                var tag = name[2].toLowerCase();
                var close = !!name[1];
                if (tag === 'template') { writeState.templates = Math.max(0, writeState.templates + (close ? -1 : 1)); }
                if ((tag === 'svg' || tag === 'math') && (close || !/\/>$/.test(header))) { writeState.foreign = Math.max(0, writeState.foreign + (close ? -1 : 1)); }
                if (!close && !writeState.foreign && /^(script|style|textarea|title|xmp|iframe|noembed|noframes|noscript|plaintext)$/.test(tag)) {
                    writeState.raw = tag;
                    if (tag === 'script' && !writeState.templates) { header = beginWriteScript(header); }
                }
            }
            if (header !== null) { write.call(document, header); }
        }
    }

    function performWrite(receiver, args, newline) {
        var original = newline ? writeln : write;
        if (receiver !== document) { return original.apply(receiver, args); }
        var owner = document.currentScript;
        if (!writeDepth && writeState && writeState.owner !== owner) {
            flushUnfinishedWrite();
        }
        if (nativeWriteOwnerSet && nativeWriteOwner !== owner) { nativeWriteOwnerSet = false; }
        var values = Array.prototype.slice.call(args);
        if (values.some(function (value) { return typeof value !== 'string'; })
            || (window.trustedTypes && window.trustedTypes.defaultPolicy) || nativeWriteOwnerSet) {
            flushUnfinishedWrite();
            nativeWriteOwner = owner; nativeWriteOwnerSet = true;
            return original.apply(receiver, args);
        }
        // Minimal DOM harnesses retain the existing whole-packet path. Browsers
        // use their live parser, so open script nodes and body text stay visible.
        if (!document.querySelector) { return original.apply(receiver, writeArguments(args)); }
        if (!writeState) { writeState = newWriteState(); }
        try { writeDepth++; streamWrite(values.join('') + (newline ? '\n' : '')); }
        catch (error) { restoreWriteScript(writeState && writeState.script); writeState = null; throw error; }
        finally { writeDepth--; }
    }

    if (DocumentProto && typeof write === 'function') {
        DocumentProto.write = function () {
            return performWrite(this, arguments, false);
        };
    }
    if (DocumentProto && typeof writeln === 'function') {
        DocumentProto.writeln = function () {
            return performWrite(this, arguments, true);
        };
    }
    if (DocumentProto && typeof documentOpen === 'function') {
        DocumentProto.open = function () {
            var result = documentOpen.apply(this, arguments);
            if (this === document && arguments.length < 3) {
                writeState = null; writeBlocking = null; nativeWriteOwnerSet = false;
            }
            return result;
        };
    }
    if (DocumentProto && typeof documentClose === 'function') {
        DocumentProto.close = function () {
            if (this === document) { flushUnfinishedWrite(); }
            return documentClose.apply(this, arguments);
        };
    }

    function adoptWrittenScripts() {
        if (!writeRegistryCount || !document.querySelectorAll) { return; }
        var nodes = document.querySelectorAll('script[data-ultracache-write-registry]');
        for (var i = 0; i < nodes.length; i++) { registryEntry(nodes[i]); }
    }
    if (document.addEventListener) { document.addEventListener('DOMContentLoaded', adoptWrittenScripts, { once: true }); }

    window.__ultracacheDynamicScriptFinderV31211 = {
        setClassifier: function (callback) {
            classifier = typeof callback === 'function' ? callback : null;
        },
        setExecutor: function (callback) {
            executor = typeof callback === 'function' ? callback : null;
        },
        setAuditRecorder: function (callback) {
            auditRecorder = typeof callback === 'function' ? callback : null;
        },
        setReleasePhase: function (phase) {
            phase = parseInt(phase, 10) || 0;
            if (phase > releasePhase) {
                releasePhase = Math.min(2, phase);
            }
        },
        getReleasePhase: function () {
            return releasePhase;
        },
        getRegistrySnapshot: function () {
            return registrySnapshot();
        },
        getPendingNodes: function () {
            adoptWrittenScripts();
            if (!document.querySelectorAll) {
                return [];
            }
            return Array.prototype.slice.call(document.querySelectorAll('script[type="text/ultracache-delayed-js"][data-ultracache-dynamic-unclassified="1"]'));
        },
        resolvePending: function (node, route) {
            if (!node) {
                return;
            }
            remove(node, 'data-ultracache-dynamic-unclassified');
            if (route && ['native', 'defer', 'delay'].indexOf(String(route.lane || '').toLowerCase()) !== -1) {
                registerFinal(node, route, 'dynamic-finder-pending-resolve');
            }
            if (route && route.lane === 'delay') {
                put(node, 'data-ultracache-delay-reason', route.reason || 'dynamic-delay');
                if (route.matchedPattern) {
                    put(node, 'data-ultracache-delay-pattern', route.matchedPattern);
                }
            }
            notifyAudit(node, route, attr(node, 'data-ultracache-src') || attr(node, 'src'), 'dynamic-finder-pending-resolve');
        }
    };

}(window, document));
