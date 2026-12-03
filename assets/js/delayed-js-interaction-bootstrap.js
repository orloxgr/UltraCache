(function (window) {
    'use strict';

    if (window.__ultracacheDelayedJsEarlyInteractionV125) {
        return;
    }

    function createInteractionNotification(eventNames, notificationEvents) {
        if (!eventNames.length) {
            return { capture: function () { return false; }, deliver: function () {}, stop: function () {}, pending: function () { return 0; } };
        }
        var originalAdd = window.EventTarget.prototype.addEventListener;
        var originalRemove = window.EventTarget.prototype.removeEventListener;
        var records = new WeakMap();
        var pending = [];
        var pendingEvents = new WeakMap();
        var accepting = true;
        var delivering = false;
        var types = Array.isArray(notificationEvents) ? notificationEvents.slice() : eventNames.slice();
        var associatedTypes = types.filter(function (type) { return eventNames.indexOf(type) === -1; });
        var activations = new WeakMap();
        var activationEpoch = 0;
        var pressedKeys = new Map();
        var pressedPointers = new Map();
        var pointerNotifications = eventNames.indexOf('pointerdown') !== -1 && types.indexOf('click') !== -1;
        var pendingCallback = null;
        var propertyDescriptors = [];
        var abortDescriptor = window.AbortSignal && Object.getOwnPropertyDescriptor(window.AbortSignal.prototype, 'aborted');
        var legacyWindowEvent = Object.getOwnPropertyDescriptor(window, 'event');
        for (var owner = Object.getPrototypeOf(window); !legacyWindowEvent && owner; owner = Object.getPrototypeOf(owner)) {
            legacyWindowEvent = Object.getOwnPropertyDescriptor(owner, 'event');
        }

        function aborted(signal) {
            return !!(signal && abortDescriptor && abortDescriptor.get.call(signal));
        }
        function list(target) {
            var value = records.get(target);
            if (!value) { value = []; records.set(target, value); }
            return value;
        }
        function declaresWordPressHandler(target, type) {
            return target && target.nodeType === 1 && typeof target.hasAttribute === 'function'
                && (target.hasAttribute('data-wp-on--' + type) || target.hasAttribute('data-wp-on-async--' + type));
        }
        function awaitsWordPressHandler(snapshot) {
            return snapshot.path.some(function (target) {
                return declaresWordPressHandler(target, snapshot.event.type) && !list(target).some(function (record) {
                    return record.type === snapshot.event.type && !record.property && !record.removed && !aborted(record.signal);
                });
            });
        }
        function property(target, type) {
            for (var i = 0; i < propertyDescriptors.length; i++) {
                var item = propertyDescriptors[i];
                if (item.type !== type || (item.own ? target !== item.prototype : !item.prototype.isPrototypeOf(target))) { continue; }
                var callback = item.descriptor.get.call(target);
                var values = list(target);
                var active = values.find(function (record) { return record.property && record.type === type && !record.removed; });
                if (callback === null) { if (active) { active.removed = true; } return; }
                if (!active) {
                    active = { property: true, type: type, capture: false, removed: false, descriptor: item.descriptor };
                    values.push(active);
                }
                if (callback !== active.wrapper) {
                    active.callback = callback;
                    if (!active.wrapper) { active.wrapper = propertyWrapper(active); }
                    item.descriptor.set.call(target, active.wrapper);
                }
                return;
            }
        }
        function callbackOf(record, target) {
            return record.callback;
        }
        function invokeCallback(callback, target, event) {
            if (typeof callback === 'function') { return callback.call(target, event); }
            var handler = callback && callback.handleEvent;
            if (typeof handler !== 'function') { throw new TypeError('The event listener handleEvent member is not callable.'); }
            return handler.call(callback, event);
        }
        function nativeContext(snapshot, target, event) {
            var path = event.composedPath();
            snapshot.contexts.set(target, { target: event.target, path: path,
                windowEvent: legacyWindowEvent && legacyWindowEvent.get ? legacyWindowEvent.get.call(window) : undefined });
            if (path.length > snapshot.path.length) { snapshot.path = path; }
            if (snapshot.activation && event.type === 'click' && path.length) { bindActivation(snapshot.activation, path[0]); }
        }
        function bindActivation(activation, target) {
            if (activations.get(target) === activation) { return; }
            activations.set(target, activation); activation.targets.push(target);
        }
        function beginActivation(snapshot) {
            var activation = { last: snapshot, snapshots: [snapshot], targets: [], epoch: activationEpoch, settled: false, retries: [] };
            snapshot.activation = activation;
            bindActivation(activation, snapshot.target);
            // This closes the native activation's association window at task
            // settlement. Retained events have no time limit and stay queued.
            window.setTimeout(function () {
                activation.targets.forEach(function (target) { if (activations.get(target) === activation) { activations.delete(target); } });
                activation.targets = [];
                activation.settled = true;
                var retries = activation.retries; activation.retries = [];
                retries.forEach(function (retry) {
                    try { retry(); } catch (error) { window.reportError(error); }
                });
            }, 0);
        }
        function nextNativeAction(event) { if (event.isTrusted) { activationEpoch++; } }
        if (associatedTypes.length) { ['keydown', 'pointerdown', 'touchstart'].forEach(function (type) { originalAdd.call(window, type, nextNativeAction, true); }); }
        if (pointerNotifications) {
            // Native release can be a later task. Only its matching trusted
            // pointer click consumes this press; a target alone proves nothing.
            originalAdd.call(window, 'pointerup', function (event) {
                if (!event.isTrusted) { return; }
                var press = pressedPointers.get(event.pointerId);
                if (!press) { return; }
                if (press.pointerType !== event.pointerType || press.button !== event.button) { pressedPointers.delete(event.pointerId); return; }
                press.released = true;
            }, true);
            originalAdd.call(window, 'pointercancel', function (event) {
                if (event.isTrusted) { pressedPointers.delete(event.pointerId); }
            }, true);
        }
        function invokeWithLegacyContext(callback, target, event, snapshot, context) {
            var previous = Object.getOwnPropertyDescriptor(window, 'event');
            var effective = previous || legacyWindowEvent;
            if (!legacyWindowEvent || !legacyWindowEvent.get || !effective || effective.get !== legacyWindowEvent.get || effective.configurable === false) {
                return invokeCallback(callback, target, event);
            }
            var desired = context ? context.windowEvent : event;
            var root = typeof target.getRootNode === 'function' ? target.getRootNode() : null;
            if (!context && root instanceof window.ShadowRoot) {
                desired = undefined;
                snapshot.contexts.forEach(function (value, invocationTarget) {
                    if (typeof invocationTarget.getRootNode === 'function' && invocationTarget.getRootNode() === root) { desired = value.windowEvent; }
                });
            }
            var baseline = legacyWindowEvent.get.call(window);
            var current = function () {
                // A nested native dispatch owns its own Window.event. Once it
                // returns, expose the retained callback's original context.
                var nativeEvent = legacyWindowEvent.get.call(window);
                return nativeEvent !== baseline ? nativeEvent : desired;
            };
            Object.defineProperty(window, 'event', { configurable: true, enumerable: effective.enumerable, get: current, set: effective.set });
            try { return invokeCallback(callback, target, event); }
            finally {
                var after = Object.getOwnPropertyDescriptor(window, 'event');
                // Keep an application's deliberate replacement of Window.event.
                if (after && after.get === current) {
                    if (previous) { Object.defineProperty(window, 'event', previous); }
                    else { delete window.event; }
                }
            }
        }
        function propertyWrapper(record) {
            return function (event) {
                var snapshot = pendingEvents.get(event);
                if (snapshot && !delivering) { nativeContext(snapshot, this, event); return; }
                return invokeCallback(record.callback, this, event);
            };
        }
        function propertyValue(target, type, nativeValue) {
            var values = records.get(target) || [];
            var active = values.find(function (record) { return record.property && record.type === type && !record.removed && record.wrapper === nativeValue; });
            return active ? active.callback : nativeValue;
        }
        function conversion(type, options) {
            var converted = { capture: false, once: false, passive: null, signal: null };
            // Let the native method perform its own brand check and conversion
            // order. Record the values it reads, without reading user getters a
            // second time. Getter receivers remain the original options object.
            converted.typeArgument = { toString: function () {
                if (typeof type === 'symbol') { throw new TypeError('An event type cannot be a Symbol.'); }
                converted.type = String(type); return converted.type;
            } };
            converted.optionsArgument = options;
            if (options && (typeof options === 'object' || typeof options === 'function')) {
                converted.optionsArgument = new Proxy(options, { get: function (object, key) {
                    var value = Reflect.get(object, key, object);
                    if (key === 'capture' || key === 'once') { converted[key] = !!value; }
                    else if (key === 'passive') { converted.passive = value === undefined ? null : !!value; }
                    else if (key === 'signal') { converted.signal = value; }
                    return value;
                } });
            } else { converted.capture = !!options; }
            return converted;
        }
        window.EventTarget.prototype.addEventListener = function (type, callback, options) {
            if (arguments.length < 2) { return originalAdd.apply(this, arguments); }
            if (typeof type === 'string' && types.indexOf(type) === -1) { return originalAdd.apply(this, arguments); }
            if (callback !== null && callback !== undefined && typeof callback !== 'object' && typeof callback !== 'function') { return originalAdd.apply(this, arguments); }
            // Native EventTarget methods use their realm's Window when called
            // without a receiver (including destructured window methods).
            // Track that same target rather than storing null/undefined keys.
            var target = this === null || this === undefined ? window : this;
            var converted = conversion(type, options);
            var record = { callback: callback, removed: false };
            var wrapper = callback === null || callback === undefined ? callback : function (event) {
                var snapshot = pendingEvents.get(event);
                if (snapshot && !delivering) { nativeContext(snapshot, this, event); return; }
                if (record.once) { record.removed = true; }
                return invokeCallback(callback, this, event);
            };
            // Snapshot any existing property handler before this listener's
            // native registration, preserving its activation position.
            if (typeof type === 'string' && types.indexOf(type) !== -1) { property(target, type); }
            var result = originalAdd.call(target, converted.typeArgument, wrapper, converted.optionsArgument);
            record.type = converted.type;
            record.capture = converted.capture;
            record.once = converted.once;
            var document = window.document;
            record.passive = converted.passive === null
                ? ['touchstart', 'touchmove', 'wheel', 'mousewheel'].indexOf(record.type) !== -1
                    && (target === window || target === document || target === document.documentElement || target === document.body)
                : converted.passive;
            record.signal = converted.signal;
            record.wrapper = wrapper;
            if (!callback || aborted(record.signal)) { return result; }
            var values = list(target);
            var duplicate = values.find(function (value) {
                return !value.property && !value.removed && !aborted(value.signal) && value.type === record.type && value.capture === record.capture && value.callback === callback;
            });
            if (duplicate) { originalRemove.call(target, record.type, wrapper, record.capture); }
            else {
                values.push(record);
                if (pendingCallback && declaresWordPressHandler(target, record.type) && pending.some(function (snapshot) {
                    return snapshot.event.type === record.type && snapshot.path.indexOf(target) !== -1;
                })) { pendingCallback(); }
            }
            return result;
        };
        window.EventTarget.prototype.removeEventListener = function (type, callback, options) {
            if (arguments.length < 2) { return originalRemove.apply(this, arguments); }
            if (typeof type === 'string' && types.indexOf(type) === -1) { return originalRemove.apply(this, arguments); }
            var target = this === null || this === undefined ? window : this;
            var converted = conversion(type, options);
            var result = originalRemove.call(target, converted.typeArgument, callback, converted.optionsArgument);
            var values = records.get(target) || [];
            for (var i = 0; i < values.length; i++) {
                var record = values[i];
                if (!record.property && !record.removed && record.type === converted.type && record.capture === converted.capture && record.callback === callback) {
                    originalRemove.call(target, record.type, record.wrapper, record.capture);
                    record.removed = true;
                }
            }
            return result;
        };
        // Property setters preserve the browser-compiled handler and its real
        // activation slot. No inline handler is compiled by UltraCache.
        [window.HTMLElement, window.SVGElement, window.Document, window.Window].forEach(function (constructor) {
            if (!constructor) { return; }
            types.forEach(function (type) {
                var prototype = constructor.prototype;
                var descriptor = Object.getOwnPropertyDescriptor(prototype, 'on' + type);
                if (!descriptor || !descriptor.get || !descriptor.set || !descriptor.configurable) { return; }
                propertyDescriptors.push({ prototype: prototype, descriptor: descriptor, type: type });
                Object.defineProperty(prototype, 'on' + type, Object.assign({}, descriptor, {
                    get: function () { return propertyValue(this, type, descriptor.get.call(this)); },
                    set: function (value) { property(this, type); descriptor.set.call(this, value); property(this, type); }
                }));
            });
        });
        types.forEach(function (type) {
            var descriptor = Object.getOwnPropertyDescriptor(window, 'on' + type);
            if (!descriptor || !descriptor.get || !descriptor.set || !descriptor.configurable) { return; }
            propertyDescriptors.push({ prototype: window, own: true, descriptor: descriptor, type: type });
            Object.defineProperty(window, 'on' + type, Object.assign({}, descriptor, {
                get: function () { return propertyValue(this, type, descriptor.get.call(this)); },
                set: function (value) { property(this, type); descriptor.set.call(this, value); property(this, type); }
            }));
        });
        var originalSet = window.Element.prototype.setAttribute;
        var originalRemoveAttribute = window.Element.prototype.removeAttribute;
        window.Element.prototype.setAttribute = function (name, value) {
            var type = typeof name === 'string' && name.slice(0, 2).toLowerCase() === 'on' ? name.slice(2).toLowerCase() : '';
            if (types.indexOf(type) !== -1) { property(this, type); }
            var result = originalSet.apply(this, arguments);
            if (types.indexOf(type) !== -1) { property(this, type); }
            return result;
        };
        window.Element.prototype.removeAttribute = function (name) {
            var type = typeof name === 'string' && name.slice(0, 2).toLowerCase() === 'on' ? name.slice(2).toLowerCase() : '';
            if (types.indexOf(type) !== -1) { property(this, type); }
            var result = originalRemoveAttribute.apply(this, arguments);
            if (types.indexOf(type) !== -1) { property(this, type); }
            return result;
        };

        function capture(event, currentTarget) {
            if (!accepting || delivering || !event || types.indexOf(event.type) === -1) { return false; }
            if (pendingEvents.has(event)) { return true; }
            var activation = null;
            var previous = null;
            if (pointerNotifications && event.type === 'click' && event.isTrusted) {
                var pointer = pressedPointers.get(event.pointerId);
                pressedPointers.delete(event.pointerId);
                if (pointer && pointer.released && pointer.pointerType === event.pointerType && pointer.button === event.button) {
                    previous = pointer.snapshot;
                }
            }
            if (associatedTypes.indexOf(event.type) !== -1) {
                if (event.type === 'click' && previous) {
                    // This click starts its own native input/change task below,
                    // while preserving order after the actual earlier press.
                } else if (event.type === 'keyup' && event.isTrusted) {
                    // A real release can occur in a later task, after the
                    // keydown's own activation window has already settled.
                    var key = (event.code || event.key) + ':' + event.location;
                    var press = pressedKeys.get(key);
                    if (!press) { return false; }
                    pressedKeys.delete(key);
                    previous = press.activation ? press.activation.last : press;
                    activation = press.activation && !press.activation.settled ? press.activation : null;
                } else {
                    activation = event.isTrusted ? activations.get(event.target) : null;
                    if (!activation || activation.epoch !== activationEpoch) { return false; }
                }
            }
            var path = event.composedPath();
            path.forEach(function (target) { property(target, event.type); });
            var snapshot = { event: event, path: path, target: event.target, contexts: new Map() };
            if (activation) { snapshot.previous = activation.last; snapshot.activation = activation; activation.last = snapshot; activation.snapshots.push(snapshot); }
            else if ((event.type === 'click' || event.type === 'keydown') && associatedTypes.length) { beginActivation(snapshot); }
            if (previous) { snapshot.previous = previous; }
            if (pointerNotifications && event.type === 'pointerdown' && event.isTrusted) {
                pressedPointers.set(event.pointerId, { snapshot: snapshot, pointerType: event.pointerType, button: event.button, released: false });
            }
            if (event.type === 'keydown' && event.isTrusted) {
                pressedKeys.set((event.code || event.key) + ':' + event.location, snapshot);
            }
            nativeContext(snapshot, currentTarget || window, event);
            pending.push(snapshot); pendingEvents.set(event, snapshot);
            if (pendingCallback) { pendingCallback(); }
            // The browser traverses the real path, including closed roots. Our
            // listener/property wrappers retain each native context; application
            // callbacks wait without preventing or redispatching the default.
            return true;
        }
        associatedTypes.forEach(function (type) {
            originalAdd.call(window, type, function (event) { capture(event, window); }, true);
        });
        var originalAttachShadow = window.Element.prototype.attachShadow;
        window.Element.prototype.attachShadow = function () {
            var root = originalAttachShadow.apply(this, arguments);
            types.forEach(function (type) {
                originalAdd.call(root, type, function (event) {
                    var snapshot = pendingEvents.get(event);
                    if (!snapshot && associatedTypes.indexOf(type) !== -1) { capture(event, root); snapshot = pendingEvents.get(event); }
                    if (!snapshot || delivering) { return; }
                    nativeContext(snapshot, root, event);
                    event.composedPath().forEach(function (target) { property(target, type); });
                }, true);
            });
            return root;
        };
        function inside(root, target) {
            if (!target || typeof target.getRootNode !== 'function') { return false; }
            var current = target.getRootNode();
            while (current instanceof window.ShadowRoot) {
                if (current === root) { return true; }
                current = current.host.getRootNode();
            }
            return false;
        }
        function retarget(target, current) {
            while (target && typeof target.getRootNode === 'function') {
                var root = target.getRootNode();
                if (!(root instanceof window.ShadowRoot) || inside(root, current)) { return target; }
                target = root.host;
            }
            return target;
        }
        function visiblePath(path, current) {
            return path.filter(function (target) {
                if (!target || typeof target.getRootNode !== 'function') { return true; }
                var root = target.getRootNode();
                while (root instanceof window.ShadowRoot) {
                    if (root.mode === 'closed' && !inside(root, current)) { return false; }
                    root = root.host.getRootNode();
                }
                return true;
            });
        }
        function deliverOne(snapshot) {
            var event = snapshot.event;
            var path = snapshot.path;
            var preventDefault = event.preventDefault;
            var saved = {};
            var stopped = false, immediate = false, passive = false;
            var currentPath = path;
            var keys = ['target', 'currentTarget', 'eventPhase', 'composedPath', 'preventDefault', 'stopPropagation', 'stopImmediatePropagation', 'cancelBubble', 'returnValue'];
            keys.forEach(function (key) { saved[key] = Object.getOwnPropertyDescriptor(event, key); });
            Object.defineProperties(event, {
                target: { configurable: true, value: snapshot.target },
                composedPath: { configurable: true, value: function () { return currentPath.slice(); } },
                preventDefault: { configurable: true, value: function () { if (!passive) { preventDefault.call(event); } } },
                stopPropagation: { configurable: true, value: function () { stopped = true; } },
                stopImmediatePropagation: { configurable: true, value: function () { stopped = true; immediate = true; } },
                cancelBubble: { configurable: true, get: function () { return stopped; }, set: function (value) { if (value) { stopped = true; } } },
                returnValue: { configurable: true, get: function () { return !event.defaultPrevented; }, set: function (value) { if (!value && !passive) { preventDefault.call(event); } } }
            });
            function invoke(target, capturePhase, phase) {
                property(target, event.type);
                var context = snapshot.contexts.get(target);
                var adjustedTarget = context ? context.target : retarget(path[0], target);
                currentPath = context ? context.path : visiblePath(path, target);
                Object.defineProperties(event, { target: { configurable: true, value: adjustedTarget }, currentTarget: { configurable: true, value: target }, eventPhase: { configurable: true, value: adjustedTarget === target ? 2 : phase } });
                var values = (records.get(target) || []).slice();
                for (var i = 0; i < values.length && !immediate; i++) {
                    var record = values[i];
                    if (record.type !== event.type || record.removed || record.capture !== capturePhase || aborted(record.signal)) { continue; }
                    var callback = callbackOf(record, target);
                    if (!callback) { continue; }
                    if (record.once) { record.removed = true; originalRemove.call(target, record.type, record.wrapper, record.capture); }
                    passive = !!record.passive;
                    try { if (invokeWithLegacyContext(callback, target, event, snapshot, context) === false && record.property) { event.preventDefault(); } }
                    catch (error) { window.reportError(error); }
                }
            }
            try {
                for (var i = path.length - 1; i >= 0 && !stopped; i--) { invoke(path[i], true, i === 0 ? 2 : 1); }
                if (!stopped) {
                    for (var j = 0; j < path.length && !stopped; j++) {
                        invoke(path[j], false, j === 0 ? 2 : 3);
                        if (!event.bubbles) { break; }
                    }
                }
            } finally {
                keys.forEach(function (key) { if (saved[key]) { Object.defineProperty(event, key, saved[key]); } else { delete event[key]; } });
                pendingEvents.delete(event);
            }
        }
        function deliver(ready, resume) {
            var selective = typeof ready === 'function';
            var retry = typeof resume === 'function' ? resume : function () { deliver(ready, resume); };
            if (!selective) {
                // Native input/change can still follow click's propagation.
                // Finish capturing that activation before ending notification.
                var active = pending.find(function (snapshot) { return snapshot.activation && !snapshot.activation.settled; });
                if (active) { active.activation.retries.push(retry); return; }
                accepting = false;
                pressedKeys.clear(); pressedPointers.clear();
            }
            var waiting = pending; pending = [];
            var retained = [];
            try {
                while (waiting.length) {
                    var snapshot = waiting[0];
                    if (snapshot.previous && pendingEvents.has(snapshot.previous.event)) { retained.push(waiting.shift()); continue; }
                    if (snapshot.activation && !snapshot.activation.settled) {
                        if (snapshot.activation.retries.indexOf(retry) === -1) { snapshot.activation.retries.push(retry); }
                        retained.push(waiting.shift()); continue;
                    }
                    // Readiness can run an owned ready initializer. Its real
                    // native events belong to the pending queue too, whereas
                    // nested events during callback delivery keep native order.
                    var related = (snapshot.activation ? snapshot.activation.snapshots : [snapshot]).map(function (item) {
                        return { event: item.event, path: item.path.slice() };
                    });
                    // WordPress hydrates its declared handlers asynchronously
                    // after module evaluation. Keep this actual activation until
                    // the native listener is installed, rather than losing it.
                    if (awaitsWordPressHandler(snapshot) || (selective && !ready(snapshot.event, snapshot.path.slice(), related))) { retained.push(waiting.shift()); continue; }
                    waiting.shift(); delivering = true;
                    try { deliverOne(snapshot); } finally { delivering = false; }
                }
            }
            finally { delivering = false; pending = retained.concat(waiting, pending); }
        }
        return {
            capture: capture, deliver: deliver,
            stop: function () { accepting = false; pressedKeys.clear(); pressedPointers.clear(); },
            pending: function () { return pending.length; },
            setPendingCallback: function (callback) { pendingCallback = callback; if (pending.length && pendingCallback) { pendingCallback(); } }
        };
    }

    function decodeOpaqueConfig(encoded) {
        encoded = String(encoded || '').trim();
        if (!encoded) {
            return null;
        }

        try {
            encoded = encoded.replace(/-/g, '+').replace(/_/g, '/');
            while (encoded.length % 4) {
                encoded += '=';
            }
            var binary = window.atob(encoded);
            var json = binary;
            if (typeof window.TextDecoder === 'function' && typeof window.Uint8Array === 'function') {
                var bytes = new window.Uint8Array(binary.length);
                for (var i = 0; i < binary.length; i++) {
                    bytes[i] = binary.charCodeAt(i);
                }
                json = new window.TextDecoder('utf-8').decode(bytes);
            } else {
                try {
                    json = decodeURIComponent(Array.prototype.map.call(binary, function (ch) {
                        return '%' + ('00' + ch.charCodeAt(0).toString(16)).slice(-2);
                    }).join(''));
                } catch (e) {}
            }
            var parsed = JSON.parse(json);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    var config = window.ultracacheDelayedJsInteractionBootstrapConfig || null;
    if (!config) {
        var bootstrapDocument = window.document || (typeof document !== 'undefined' ? document : null);
        var bootstrapScript = bootstrapDocument
            ? (bootstrapDocument.currentScript || (typeof bootstrapDocument.getElementById === 'function' ? bootstrapDocument.getElementById('ultracache-delayed-js-interaction-bootstrap-js') : null))
            : null;
        var opaqueConfig = bootstrapScript && typeof bootstrapScript.getAttribute === 'function'
            ? bootstrapScript.getAttribute('data-ultracache-config')
            : '';
        config = decodeOpaqueConfig(opaqueConfig);
    }
    config = config || {};
    var configuredEvents = Array.isArray(config.autoEvents) ? config.autoEvents : [];
    var priorities = {
        mousemove: 1,
        touchstart: 2,
        pointerdown: 3,
        keydown: 4,
        click: 5
    };
    var listeners = [];
    var notification = createInteractionNotification(configuredEvents, config.notificationEvents);
    var state = {
        snapshot: null,
        notification: notification,
        stop: stop
    };

    window.__ultracacheDelayedJsEarlyInteractionV125 = state;

    function snapshotEvent(event) {
        if (!event || !event.type || !event.target || typeof event.target.dispatchEvent !== 'function') {
            return null;
        }

        var type = String(event.type || '').toLowerCase();
        return {
            type: type,
            priority: priorities[type] || 0,
            target: event.target
        };
    }

    function capture(event) {
        notification.capture(event);
        var snapshot = snapshotEvent(event);
        if (!snapshot) {
            return;
        }

        if (!state.snapshot || snapshot.priority >= state.snapshot.priority) {
            state.snapshot = snapshot;
        }
    }

    function stop() {
        for (var i = 0; i < listeners.length; i++) {
            try {
                window.removeEventListener(listeners[i].name, listeners[i].handler, listeners[i].options);
            } catch (e) {}
        }
        listeners.length = 0;
    }

    configuredEvents.forEach(function (eventName) {
        eventName = String(eventName || '').toLowerCase();
        if (!priorities[eventName]) {
            return;
        }

        var options = { passive: true, capture: true };
        var handler = function (event) {
            capture(event);
        };
        listeners.push({ name: eventName, handler: handler, options: options });
        window.addEventListener(eventName, handler, options);
    });

}(window));
