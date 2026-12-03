/* Delay selected CSSOM faces while retaining their native rule and declaration. */
(function () {
    'use strict';
    var debug = !!(window.ultracacheFrontendErrorReporterConfig && window.ultracacheFrontendErrorReporterConfig.enabled === true);
    if (window.ultracacheFontDelayCssom) { return; }
    var cfg = window.ultracacheFontDelayCssomConfig || {};
    var stats = debug ? {delayedFontFaces: 0, activatedFontFaces: 0, totalMatchMs: 0, maxMatchMs: 0, failures: []} : null;
    var sheetProto = CSSStyleSheet.prototype, groupProto = CSSGroupingRule.prototype;
    var ruleProto = CSSRule.prototype, listProto = CSSRuleList.prototype;
    var sheetRules = Object.getOwnPropertyDescriptor(sheetProto, 'cssRules');
    var groupRules = Object.getOwnPropertyDescriptor(groupProto, 'cssRules');
    var styleProto = window.CSSStyleRule && CSSStyleRule.prototype;
    var styleRules = styleProto && Object.getOwnPropertyDescriptor(styleProto, 'cssRules');
    var styleInsert = styleRules && styleProto.insertRule, styleDelete = styleRules && styleProto.deleteRule;
    var nativeParent = Object.getOwnPropertyDescriptor(ruleProto, 'parentRule');
    var sheetInsert = sheetProto.insertRule, sheetDelete = sheetProto.deleteRule;
    var groupInsert = groupProto.insertRule, groupDelete = groupProto.deleteRule;
    var nativeItem = listProto.item;
    var nativeLength = Object.getOwnPropertyDescriptor(listProto, 'length');
    var declarationProto = CSSStyleDeclaration.prototype;
    var nativePropertyGet = declarationProto.getPropertyValue, nativePropertySet = declarationProto.setProperty;
    var managed = new WeakMap(), gates = new WeakMap(), views = new WeakMap(), targets = new WeakMap();
    var declarations = new WeakMap();
    var pending = new Set(), scheduled = false;

    function report(stage, owner, error) {
        if (!debug) { return; }
        var entry = {stage: stage, url: owner && (owner.href || owner.parentStyleSheet && owner.parentStyleSheet.href) || document.URL,
            message: String(error && error.message || error)};
        stats.failures.push(entry);
        try {
            if (window.ultracacheReportFrontendError) { window.ultracacheReportFrontendError('font-delay-cssom', entry); }
            else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({helper: 'font-delay-cssom', entry: entry}); }
        } catch (error) { /* Keep the actual local failure; other CSS still executes. */ }
        try { console.error('UltraCache CSSOM font delay ' + stage + ': ' + entry.url + ': ' + entry.message); }
        catch (error) { /* The failure remains in stats and the error queue. */ }
    }
    function normalize(value) { return String(value || '').toLowerCase().trim(); }
    function compact(value) { return normalize(value).replace(/[^a-z0-9]+/g, ''); }
    function patterns(values) {
        return (Array.isArray(values) ? values : []).map(function (value) {
            return {raw: normalize(value), compact: compact(value)};
        }).filter(function (value) { return value.raw; });
    }
    var includes = patterns(cfg.patterns), excludes = patterns(cfg.excludePatterns);
    function matches(text, list) {
        var raw = normalize(text), packed = compact(text);
        return list.some(function (value) { return raw.indexOf(value.raw) !== -1 || value.compact && packed.indexOf(value.compact) !== -1; });
    }
    function decodedCss(value) {
        return value.replace(/\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\n\r\f])?|(\r\n|[\n\r\f])|(.))/gi, function (_, hex, newline, char) {
            if (hex) { var point = parseInt(hex, 16); return String.fromCodePoint(point && point <= 0x10ffff && !(point >= 0xd800 && point <= 0xdfff) ? point : 0xfffd); }
            return newline ? '' : char;
        });
    }
    function selected(rule, style) {
        var started = debug ? performance.now() : 0;
        var source = nativePropertyGet.call(style || rule.style, 'src');
        var text = nativePropertyGet.call(style || rule.style, 'font-family') + ' ' + source;
        var sheet = rule.parentStyleSheet;
        source.replace(/url\(\s*(?:"((?:\\.|[^"\\])*)"|'((?:\\.|[^'\\])*)'|([^)]*))\s*\)/gi, function (_, doubleQuoted, singleQuoted, unquoted) {
            var value = decodedCss(doubleQuoted !== undefined ? doubleQuoted : singleQuoted !== undefined ? singleQuoted : unquoted.trim());
            try { text += ' ' + new URL(value, sheet && sheet.href || document.baseURI).href; }
            catch (error) { /* Preserve the original source's native invalid-URL behavior. */ }
            return _;
        });
        var match = matches(text, includes) && !matches(text, excludes);
        if (debug) {
            var elapsed = performance.now() - started;
            stats.totalMatchMs += elapsed; stats.maxMatchMs = Math.max(stats.maxMatchMs, elapsed);
        }
        return match;
    }
    function rawRules(owner) {
        if (owner instanceof CSSStyleSheet) { return sheetRules.get.call(owner); }
        // Edge exposes nesting on CSSStyleRule without inheriting CSSGroupingRule.
        if (styleRules && owner instanceof CSSStyleRule) { return styleRules.get.call(owner); }
        return groupRules.get.call(owner);
    }
    function exposed(rule, index) {
        if (rule && rule.type === CSSRule.FONT_FACE_RULE && !managed.has(rule)) {
            var owner = nativeParent.get.call(rule) || rule.parentStyleSheet;
            if (owner) {
                try {
                    // Prepare before the application obtains its first rule or
                    // declaration. A later source observer must retain that object.
                    // Reading CSSOM alone does not select or delay a font.
                    processRule(owner, index, false);
                    rule = rawRules(owner)[index];
                } catch (error) { report('expose-font-rule', owner, error); }
            }
        }
        return gates.get(rule) || rule;
    }
    function ruleList(list) {
        var view = views.get(list);
        if (view) { return view; }
        view = new Proxy(list, {
            get: function (target, key) {
                var value = Reflect.get(target, key, target);
                return typeof key === 'string' && /^(0|[1-9][0-9]*)$/.test(key) ? exposed(value, +key) : value;
            },
            getOwnPropertyDescriptor: function (target, key) {
                var descriptor = Reflect.getOwnPropertyDescriptor(target, key);
                if (descriptor && 'value' in descriptor && typeof key === 'string' && /^(0|[1-9][0-9]*)$/.test(key)) {
                    descriptor.value = exposed(descriptor.value, +key);
                }
                return descriptor;
            }
        });
        views.set(list, view); targets.set(view, list);
        return view;
    }
    // Keep the live list acquired before an insertion live at the same index.
    [[sheetProto, 'cssRules', sheetRules], [groupProto, 'cssRules', groupRules], [styleProto, 'cssRules', styleRules],
        [sheetProto, 'rules', Object.getOwnPropertyDescriptor(sheetProto, 'rules')]].forEach(function (entry) {
        var descriptor = entry[2];
        if (!descriptor) { return; }
        Object.defineProperty(entry[0], entry[1], Object.assign({}, descriptor, {
            get: function () { return ruleList(descriptor.get.call(this)); }
        }));
    });
    listProto.item = function () {
        var args = Array.prototype.slice.call(arguments), index = args[0];
        if (index !== null && (typeof index === 'object' || typeof index === 'function')) {
            var authoredIndex = index;
            args[0] = {};
            // Native item owns brand checks and conversion order. Capture the
            // accepted index without invoking application conversion twice.
            args[0][Symbol.toPrimitive] = function () { index = +authoredIndex; return index; };
        }
        var rule = nativeItem.apply(targets.get(this) || this, args);
        return exposed(rule, index >>> 0);
    };
    Object.defineProperty(listProto, 'length', Object.assign({}, nativeLength, {
        get: function () { return nativeLength.get.call(targets.get(this) || this); }
    }));
    Object.defineProperty(ruleProto, 'parentRule', Object.assign({}, nativeParent, {
        get: function () {
            var meta = managed.get(this);
            if (!meta) { return nativeParent.get.call(this); }
            return meta.owner instanceof CSSStyleSheet ? null : nativeParent.get.call(meta.gate) === meta.owner ? meta.owner : null;
        }
    }));
    function activate() {
        scheduled = false;
        var current = Array.from(pending); pending.clear();
        current.forEach(function (gate) {
            if (!gate.parentStyleSheet) { return; }
            try { gate.media.mediaText = 'all'; if (debug) { stats.activatedFontFaces++; } }
            catch (error) { report('activate-font-rule', gate, error); }
        });
    }
    function hold(gate) {
        if (!pending.has(gate)) { pending.add(gate); if (debug) { stats.delayedFontFaces++; } }
        if (!scheduled) {
            scheduled = true;
            try { requestAnimationFrame(activate); }
            catch (error) { activate(); report('schedule-font-activation', gate, error); }
        }
    }
    function fontInputs(style) {
        return nativePropertyGet.call(style, 'font-family') + '\0' + nativePropertyGet.call(style, 'src');
    }
    function declarationChanged(style) {
        var meta = declarations.get(style);
        if (!meta) { return; }
        try {
            var inputs = fontInputs(style);
            if (inputs === meta.inputs) { return; }
            meta.inputs = inputs;
            if (!meta.gate.parentStyleSheet) { return; }
            meta.needsActivation = false;
            if (selected(meta.face, style)) {
                meta.gate.media.mediaText = 'not all'; hold(meta.gate);
            } else {
                var released = pending.delete(meta.gate);
                meta.gate.media.mediaText = 'all';
                if (debug && released) { stats.activatedFontFaces++; }
            }
        } catch (error) { report('edit-font-rule', meta.face, error); }
    }
    ['setProperty', 'removeProperty'].forEach(function (method) {
        var original = declarationProto[method];
        declarationProto[method] = function () {
            var result = original.apply(this, arguments);
            declarationChanged(this); return result;
        };
    });
    var nativeText = Object.getOwnPropertyDescriptor(declarationProto, 'cssText');
    Object.defineProperty(declarationProto, 'cssText', Object.assign({}, nativeText, {
        set: function (value) {
            var result = nativeText.set.call(this, value);
            declarationChanged(this); return result;
        }
    }));
    function watchDeclaration(face, meta) {
        var style = face.style;
        declarations.set(style, meta); meta.inputs = fontInputs(style);
        [['fontFamily', 'font-family'], ['font-family', 'font-family'], ['src', 'src']].forEach(function (entry) {
            var key = entry[0], name = entry[1], owner = style, descriptor;
            if (!(key in style)) { return; } // An expando is not a native font descriptor.
            while (owner && !(descriptor = Object.getOwnPropertyDescriptor(owner, key))) { owner = Object.getPrototypeOf(owner); }
            Object.defineProperty(style, key, {
                configurable: true, enumerable: descriptor ? descriptor.enumerable : true,
                get: descriptor && descriptor.get || function () { return nativePropertyGet.call(this, name); },
                set: function (value) {
                    var result = descriptor && descriptor.set
                        ? descriptor.set.call(this, value) : nativePropertySet.call(this, name, value);
                    declarationChanged(this); return result;
                }
            });
        });
    }
    function processRule(owner, index, activateSelected) {
        var rules = rawRules(owner), rule = rules[index];
        if (!rule) { return false; }
        if (gates.has(rule)) {
            var prepared = managed.get(gates.get(rule));
            if (activateSelected === false || !prepared.needsActivation) { return false; }
            prepared.needsActivation = false;
            if (selected(prepared.face)) { rule.media.mediaText = 'not all'; hold(rule); }
            return true;
        }
        if (rule.type === CSSRule.FONT_FACE_RULE) {
            // A source scan owns no application references. Leave unrelated
            // native faces intact; public exposure/insert hooks still prepare
            // their retained rule/declaration before an author can edit it.
            if (activateSelected === true && managed.has(rule)) { return false; }
            var insert = owner instanceof CSSStyleSheet ? sheetInsert : styleRules && owner instanceof CSSStyleRule ? styleInsert : groupInsert;
            var remove = owner instanceof CSSStyleSheet ? sheetDelete : styleRules && owner instanceof CSSStyleRule ? styleDelete : groupDelete;
            var gate = null;
            try {
                var delayed = activateSelected !== false && selected(rule);
                if (activateSelected === true && !delayed) { return false; }
                insert.call(owner, '@media ' + (delayed ? 'not all' : 'all') + ' {' + rule.cssText + '}', index);
                gate = rules[index];
                var face = rawRules(gate)[0];
                var meta = {owner: owner, gate: gate, face: face, needsActivation: activateSelected === false};
                gates.set(gate, face); managed.set(face, meta); watchDeclaration(face, meta);
                remove.call(owner, index + 1);
                if (delayed) { hold(gate); }
                return true;
            } catch (error) {
                if (gate && rules[index] === gate) { remove.call(owner, index); }
                throw error;
            }
        } else if ('cssRules' in rule) { processSheet(rule); }
    }
    function processSheet(owner) {
        var rules = rawRules(owner);
        for (var index = 0; index < rules.length; index++) { processRule(owner, index); }
    }
    [[sheetProto, sheetInsert], [groupProto, groupInsert], [styleProto, styleInsert]].forEach(function (entry) {
        if (!entry[1]) { return; }
        entry[0].insertRule = function () {
            var index = entry[1].apply(this, arguments);
            try { processRule(this, index); }
            catch (error) { report('insertRule', this, error); }
            return index;
        };
    });
    var originalAddRule = sheetProto.addRule;
    if (typeof originalAddRule === 'function') {
        sheetProto.addRule = function () {
            var args = Array.prototype.slice.call(arguments), index = args[2];
            if (index !== undefined) {
                // Let native addRule convert selector/declarations first. Capture
                // its index conversion once, without rescanning existing rules or
                // invoking the caller's valueOf/Symbol.toPrimitive a second time.
                var authoredIndex = index;
                args[2] = {};
                args[2][Symbol.toPrimitive] = function () { index = +authoredIndex; return index; };
            }
            var result = originalAddRule.apply(this, args);
            try {
                index = index === undefined ? rawRules(this).length - 1 : index >>> 0;
                processRule(this, index);
            } catch (error) { report('addRule', this, error); }
            return result;
        };
    }
    ['replaceSync', 'replace'].forEach(function (method) {
        var original = sheetProto[method];
        if (typeof original !== 'function') { return; }
        sheetProto[method] = function () {
            var result = original.apply(this, arguments);
            if (method === 'replace') {
                return result.then(function (sheet) {
                    try { processSheet(sheet); } catch (error) { report(method, sheet, error); }
                    return sheet;
                });
            }
            try { processSheet(this); } catch (error) { report(method, this, error); }
            return result;
        };
    });
    window.ultracacheFontDelayCssom = {nativeInsert: sheetInsert, nativeGroupInsert: groupInsert, prepareRule: processRule,
        nativeRuleList: function (list) { return targets.get(list) || list; }};
    if (debug) { window.ultracacheFontDelayCssom.stats = stats; }
}());
