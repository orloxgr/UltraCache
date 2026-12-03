(function () {
    'use strict';
    var debug = !!(window.ultracacheFrontendErrorReporterConfig && window.ultracacheFrontendErrorReporterConfig.enabled === true);
    if (window.__ultracacheFontDisplayCssomPatch) { return; }
    window.__ultracacheFontDisplayCssomPatch = 1;
    var cfg = window.ultracacheFontDisplayCssomConfig || {};
    // Google localization owns LINK delivery, not unrelated font-display rules.
    var normalizeFontDisplayCss = cfg.normalizeFontDisplayCss !== false;
    var localGoogleFonts = cfg.localGoogleFonts === true;

    var stats = debug ? {runs: 0, sheets: 0, ruleChecks: 0, patchedRules: 0, totalMs: 0, failures: [], failedStylesheets: []} : null;
    var knownSheets = debug ? new WeakSet() : null, pending = new Set(), scheduled = false;
    var observedLoadFailures = debug ? new WeakSet() : null;
    var liveLinkedSources = new WeakMap(), establishedLinkedSheets = new WeakSet();
    if (debug) { window.ultracacheFontDisplayCssomStats = stats; }

    function mark(key, value) {
        if (!debug) { return; }
        var root = document.documentElement;
        if (root) { root.setAttribute('data-ultracache-font-display-' + key, String(value)); }
    }
    function report(stage, owner, error) {
        if (!debug) { return; }
        var url = document.URL;
        try { var sheet = owner && (owner.parentStyleSheet || owner); url = sheet && sheet.href || url; }
        catch (metadataError) { /* A rejected prototype hook need not have a source sheet. */ }
        var entry = {stage: stage, url: url, message: String(error && error.message || error)};
        stats.failures.push(entry);
        try {
            if (window.ultracacheReportFrontendError) { window.ultracacheReportFrontendError('font-display-cssom-patch', entry); }
            else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({helper: 'font-display-cssom-patch', entry: entry}); }
        } catch (reportError) { /* Keep the local failure and continue independent fonts. */ }
        try {
            if (window.console && typeof window.console.error === 'function') {
                window.console.error('UltraCache runtime font display ' + stage + ': ' + entry.url + ': ' + entry.message);
            }
        } catch (reportError) { /* Diagnostics cannot veto the source or independent work. */ }
    }
    var sheetProto = window.CSSStyleSheet && window.CSSStyleSheet.prototype;
    var groupProto = window.CSSGroupingRule && window.CSSGroupingRule.prototype;
    var nativeInsert = sheetProto && sheetProto.insertRule, nativeDelete = sheetProto && sheetProto.deleteRule;
    var nativeGroupInsert = groupProto && groupProto.insertRule, nativeGroupDelete = groupProto && groupProto.deleteRule;
    // Private source parsing must not activate the independent font-delay policy.
    // Public wrappers still call the current methods, preserving both selected features.
    var delayCssom = window.ultracacheFontDelayCssom;
    var parserInsert = delayCssom ? delayCssom.nativeInsert : nativeInsert;
    var parserGroupInsert = delayCssom ? delayCssom.nativeGroupInsert : nativeGroupInsert;
    var nativeAppend = Node.prototype.appendChild;
    var textDescriptor = Object.getOwnPropertyDescriptor(Node.prototype, 'textContent');
    var nativeSetText = textDescriptor.set, nativeGetText = textDescriptor.get;
    var nativeData = Object.getOwnPropertyDescriptor(CharacterData.prototype, 'data').set;
    var nativeTreeWalker = Document.prototype.createTreeWalker;
    var nativeSheetHref = Object.getOwnPropertyDescriptor(StyleSheet.prototype, 'href').get;
    var nativeSheetOwner = Object.getOwnPropertyDescriptor(StyleSheet.prototype, 'ownerNode').get;
    var nativeRuleSheet = Object.getOwnPropertyDescriptor(CSSRule.prototype, 'parentStyleSheet').get;
    var nativeBaseURI = Object.getOwnPropertyDescriptor(Node.prototype, 'baseURI').get;
    function isStyleSheet(value) {
        // Rule groups are common during traversal, but the StyleSheet getter
        // throws on every one. Keep its native brand check for other objects,
        // including stylesheets from another realm.
        if (value instanceof CSSRule) { return false; }
        try { nativeSheetHref.call(value); return true; }
        catch (brandError) { return false; }
    }
    function sourceBase(target) {
        var sheet = target, href;
        try { href = nativeSheetHref.call(sheet); }
        catch (brandError) { sheet = nativeRuleSheet.call(target); href = sheet && nativeSheetHref.call(sheet); }
        if (href) { return href; }
        var node = sheet && nativeSheetOwner.call(sheet);
        return nativeBaseURI.call(node || document);
    }

    function googleStylesheetSource(source) {
        return /^https?:$/.test(source.protocol) && source.hostname === 'fonts.googleapis.com';
    }
    function googleSwapSource(source) {
        if (!googleStylesheetSource(source)) { return ''; }
        source.protocol = 'https:';
        var query = source.search.slice(1), parts = query.split('&'), found = false;
        parts = parts.map(function (part) {
            if (!(new URLSearchParams(part)).has('display')) { return part; }
            found = true;
            var equals = part.indexOf('=');
            return (equals < 0 ? part : part.slice(0, equals)) + '=swap';
        });
        source.search = found ? parts.join('&') : query + (query ? '&' : '') + 'display=swap';
        return source.href;
    }
    function preparedGoogleStylesheet(sheet) {
        var href = nativeSheetHref.call(sheet);
        if (!href) { return false; }
        var source = new URL(href, document.baseURI);
        if (!googleStylesheetSource(source)) { return false; }
        var display = source.searchParams.getAll('display');
        return display.length > 0 && display.every(function (value) { return value === 'swap'; });
    }
    var localHosts = new Set([location.hostname.replace(/^www\./i, '').toLowerCase()]);
    ((cfg.imports && cfg.imports.localHosts) || []).forEach(function (host) {
        localHosts.add(String(host).replace(/^www\./i, '').toLowerCase());
    });
    function fontDisplayStylesheet(sheet) {
        var href = nativeSheetHref.call(sheet);
        if (!href) { return true; } // Inline and constructed local sources.
        var source = new URL(href, document.baseURI);
        if (cfg.replaceBlockingFontDisplay && googleStylesheetSource(source)) { return true; }
        if (source.origin === location.origin || source.protocol === 'data:') { return true; }
        return /^https?:$/.test(source.protocol)
            && localHosts.has(source.hostname.replace(/^www\./i, '').toLowerCase());
    }

    var privateImportPrefix = 'data:application/octet-stream,', privateParseSerial = 0;
    function privateSheet(text) {
        var inactive = document.implementation.createHTMLDocument(''), style = inactive.createElement('style');
        // Private parsing must never populate the real import URL's loader/cache.
        // Standards-mode CSS rejects the explicit non-CSS data MIME type:
        // https://drafts.csswg.org/cssom/#fetch-a-css-style-sheet
        // Keep the private parse distinct from a later real STYLE with the same
        // source. Firefox can otherwise expose the face rule but omit its native
        // FontFace after the identical source was parsed in an inactive document.
        var source = isolateImportUrls(text), marker = '/* UltraCache private font parse ' + (++privateParseSerial) + ' */';
        source = source.charCodeAt(0) === 0xfeff ? source[0] + marker + source.slice(1) : marker + source;
        nativeSetText.call(style, source); nativeAppend.call(inactive.head, style);
        return style.sheet;
    }
    function displayNeeded(value) {
        return !value || (cfg.replaceBlockingFontDisplay && (value === 'auto' || value === 'block'));
    }
    // An opaque local sheet still exposes its CSS-connected native FontFaces.
    // Use the existing server preparation's selected source descriptors. No
    // replacement LINK, duplicate face, font fetch or stylesheet edit is needed.
    window.ultracacheApplyRuntimeFontDisplay = function (node, descriptions) {
        if (!normalizeFontDisplayCss || !node.sheet || !fontDisplayStylesheet(node.sheet)) { return; }
        var keys = ['family', 'style', 'weight', 'stretch', 'unicodeRange', 'featureSettings',
            'variationSettings', 'ascentOverride', 'descentOverride', 'lineGapOverride'];
        descriptions.forEach(function (description) {
            try {
                var options = Object.assign({}, description); delete options.family;
                // Native descriptor parsing/serialization; this face is never
                // added to a FontFaceSet or loaded.
                var parsed = new FontFace(description.family, 'local("UltraCache descriptor parsing")', options);
                document.fonts.forEach(function (face) {
                    if (face.display !== parsed.display || !keys.every(function (key) { return face[key] === parsed[key]; })) { return; }
                    face.display = 'swap';
                    if (debug && face.display === 'swap') { stats.nativeFaces = (stats.nativeFaces || 0) + 1; }
                    else if (debug) { stats.unsupportedFaces = (stats.unsupportedFaces || 0) + 1; }
                });
            } catch (error) { report('native-font-display', node.sheet, error); }
        });
        if (debug) { mark('native-faces', stats.nativeFaces || 0); mark('unsupported-faces', stats.unsupportedFaces || 0); }
    };
    var opaqueDisplaySources = new WeakMap();
    function prepareOpaqueFontDisplay(node) {
        if (!normalizeFontDisplayCss || !cfg.imports || !cfg.imports.endpoint || !node.isConnected || !node.sheet) { return false; }
        var source = new URL(node.href, document.baseURI);
        if (!/^https?:$/.test(source.protocol) || !localHosts.has(source.hostname.replace(/^www\./i, '').toLowerCase())) { return false; }
        var previous = opaqueDisplaySources.get(node);
        if (previous && previous.source === source.href && previous.sheet === node.sheet) { return true; }
        var record = {source: source.href, sheet: node.sheet};
        opaqueDisplaySources.set(node, record);
        // The original sheet remains loaded and author-owned. This existing
        // source reader returns descriptors only; Advanced Rewrite stays OFF.
        Promise.resolve().then(function () {
            return window.fetch(new URL(cfg.imports.endpoint, document.baseURI).href, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({source: record.source, mode: 'font-display', version: cfg.imports.version, signature: cfg.imports.signature})
            });
        }).then(function (response) {
            return response.json().catch(function (error) {
                throw new Error('Local Font Display source response could not be read as JSON (HTTP '
                    + response.status + ', Content-Type ' + (response.headers.get('Content-Type') || 'missing')
                    + '): ' + String(error && error.message || error));
            }).then(function (body) {
                if (!response.ok) { throw new Error('HTTP ' + response.status + ': ' + (body.message || 'Local Font Display source read failed.')); }
                return body;
            });
        }).then(function (body) {
            (body.warnings || []).forEach(function (warning) { report('source-font-display', {href: warning.url || record.source}, new Error(warning.message)); });
            if (body.status !== 'ready' || body.source !== record.source || !Array.isArray(body.displayFaces)) { throw new Error('Local Font Display returned no source descriptors.'); }
            if (node.isConnected && node.href === record.source && node.sheet === record.sheet) {
                window.ultracacheApplyRuntimeFontDisplay(node, body.displayFaces);
            }
        }).catch(function (error) {
            if (opaqueDisplaySources.get(node) === record) { opaqueDisplaySources.delete(node); }
            report('source-font-display', {href: record.source}, error);
        });
        return true;
    }
    // Source offsets only; the browser remains the CSS grammar authority.
    // Comments, quoted strings, escapes and URL/function contents are not rules.
    // Escape lengths and URL/string token boundaries: CSS Syntax 3, section 4.3.
    // https://www.w3.org/TR/css-syntax-3/#tokenizer-algorithms
    function sourceTokens(text) {
        var result = [], length = text.length, i = 0;
        function white(c) { return /[\t\n\f\r ]/.test(c); }
        function nameChar(c) { return c && (/[a-z0-9_-]/i.test(c) || c.charCodeAt(0) >= 128 || c === '\\'); }
        function name(at) {
            var start = at, value = '';
            while (at < length && nameChar(text[at])) {
                if (text[at] !== '\\') { value += text[at++]; continue; }
                if (at + 1 >= length || /[\n\r\f]/.test(text[at + 1])) { break; }
                at++;
                var hex = '', count = 0;
                while (count < 6 && /[0-9a-f]/i.test(text[at] || '') && at < length) { hex += text[at++]; count++; }
                if (hex) {
                    var point = parseInt(hex, 16);
                    value += String.fromCodePoint(!point || point > 0x10ffff || point >= 0xd800 && point <= 0xdfff ? 0xfffd : point);
                    if (at < length && white(text[at])) { if (text[at] === '\r' && text[at + 1] === '\n') { at++; } at++; }
                } else { value += text[at++]; }
            }
            return {kind: 'name', start: start, end: at, value: value.toLowerCase()};
        }
        function comment(at) { var end = text.indexOf('*/', at + 2); return end < 0 ? length : end + 2; }
        function quoted(at) {
            var quote = text[at++];
            while (at < length) {
                if (text[at] === quote) { return at + 1; }
                if (/[\n\r\f]/.test(text[at])) { return at; }
                if (text[at] === '\\') { at++; if (text[at] === '\r' && text[at + 1] === '\n') { at++; } }
                at++;
            }
            return at;
        }
        function unquotedUrl(at) {
            while (at < length) {
                if (text[at] === ')') { return at + 1; }
                if (text[at] === '\\') { at++; }
                at++;
            }
            return at;
        }
        function functionEnd(at, value) {
            var first = at + 1;
            while (first < length && white(text[first])) { first++; }
            if (value === 'url' && text[first] !== '"' && text[first] !== "'") { return unquotedUrl(first); }
            var depth = 1; at++;
            while (at < length) {
                var c = text[at];
                if (c === '/' && text[at + 1] === '*') { at = comment(at); continue; }
                if (c === '"' || c === "'") { at = quoted(at); continue; }
                if (nameChar(c)) {
                    var word = name(at);
                    if (word.end > at) {
                        if (word.value === 'url' && text[word.end] === '(') {
                            var content = word.end + 1; while (content < length && white(text[content])) { content++; }
                            if (text[content] !== '"' && text[content] !== "'") { at = unquotedUrl(content); continue; }
                        }
                        at = word.end; continue;
                    }
                }
                if (c === '(') { depth++; }
                if (c === ')' && !--depth) { return at + 1; }
                at++;
            }
            return at;
        }
        while (i < length) {
            var c = text[i], start = i;
            if (white(c)) { i++; continue; }
            if (c === '/' && text[i + 1] === '*') { i = comment(i); continue; }
            if (c === '"' || c === "'") { i = quoted(i); result.push({kind: 'string', start: start, end: i}); continue; }
            var atRule = c === '@', word = name(atRule ? i + 1 : i);
            if (word.end > (atRule ? i + 1 : i)) {
                word.start = start; word.kind = atRule ? 'at' : 'name'; i = word.end;
                if (!atRule && text[i] === '(') { i = functionEnd(i, word.value); word.kind = 'function'; word.end = i; }
                result.push(word); continue;
            }
            result.push({kind: c, start: i, end: ++i});
        }
        return result;
    }
    function sourceEdits(text) {
        var tokens = sourceTokens(text), groups = [];
        for (var i = 0; i < tokens.length; i++) {
            if (tokens[i].kind !== 'at' || tokens[i].value !== 'font-face') { continue; }
            var open = i + 1;
            while (open < tokens.length && tokens[open].kind !== '{' && tokens[open].kind !== ';' && tokens[open].kind !== '}') { open++; }
            if (!tokens[open] || tokens[open].kind !== '{') { continue; }
            var end = open + 1, depth = 1;
            while (end < tokens.length) {
                if (tokens[end].kind === '{') { depth++; }
                if (tokens[end].kind === '}' && !--depth) { break; }
                end++;
            }
            var limit = end < tokens.length ? tokens[end].end : text.length;
            var face = privateSheet(text.slice(tokens[i].start, limit)).cssRules[0];
            if (!face || face.type !== CSSRule.FONT_FACE_RULE) { i = end; continue; }
            var display = face.style.getPropertyValue('font-display').trim().toLowerCase(), edits = [];
            if (!displayNeeded(display)) { i = end; continue; }
            if (!display) {
                edits.push({start: tokens[open].end, end: tokens[open].end, value: 'font-display:swap;'});
            } else {
                var declaration = open + 1, declarationDepth = 0;
                for (var j = declaration; j <= end; j++) {
                    if (j < end && tokens[j].kind === '{') { declarationDepth++; }
                    if (j < end && tokens[j].kind === '}') { declarationDepth--; }
                    if (j < end && (tokens[j].kind !== ';' || declarationDepth)) { continue; }
                    var key = tokens[declaration], colon = tokens[declaration + 1], value = tokens[declaration + 2];
                    if (key && key.kind === 'name' && key.value === 'font-display'
                        && colon && colon.kind === ':' && value && value.kind === 'name'
                        && declaration + 3 === j && (value.value === 'auto' || value.value === 'block')) {
                        edits.push({start: value.start, end: value.end, value: 'swap'});
                    }
                    declaration = j + 1;
                }
            }
            if (edits.length) { groups.push(edits); }
            i = end;
        }
        return groups;
    }
    function editSource(text, edits) {
        edits = edits.slice().sort(function (a, b) { return b.start - a.start; });
        edits.forEach(function (edit) { text = text.slice(0, edit.start) + edit.value + text.slice(edit.end); });
        return text;
    }
    function nativeDisplayChanges(before, after) {
        var changed = 0, valid = true;
        function descriptors(rule) {
            return JSON.stringify(Array.from(rule.style).filter(function (key) { return key !== 'font-display'; }).map(function (key) {
                return [key, rule.style.getPropertyValue(key), rule.style.getPropertyPriority(key)];
            }));
        }
        function compare(left, right) {
            if (left.cssRules.length !== right.cssRules.length) { valid = false; return; }
            for (var i = 0; valid && i < left.cssRules.length; i++) {
                var a = left.cssRules[i], b = right.cssRules[i];
                if (a.type !== b.type) { valid = false; break; }
                if (a.type === CSSRule.FONT_FACE_RULE) {
                    var oldDisplay = a.style.getPropertyValue('font-display').trim().toLowerCase();
                    var newDisplay = b.style.getPropertyValue('font-display').trim().toLowerCase();
                    if (descriptors(a) !== descriptors(b)) { valid = false; break; }
                    if (oldDisplay !== newDisplay) {
                        if (!displayNeeded(oldDisplay) || newDisplay !== 'swap') { valid = false; break; }
                        changed++;
                        // Restore only the private comparison copy. Its enclosing
                        // native cssText must then equal every original rule.
                        (right === after ? parserInsert : parserGroupInsert).call(right, a.cssText, i);
                        (right === after ? nativeDelete : nativeGroupDelete).call(right, i + 1);
                    }
                } else if ('cssRules' in a && 'cssRules' in b) { compare(a, b); }
            }
        }
        compare(before, after);
        function css(sheet) { return Array.from(sheet.cssRules, serializePrivateRule).join('\n'); }
        return valid && css(before) === css(after) ? changed : 0;
    }
    function importUrlContent(text, token) {
        var start = token.start, limit = token.end, quote = '';
        if (token.kind === 'function') {
            start = text.indexOf('(', start) + 1;
            while (start < limit && /[\t\n\f\r ]/.test(text[start])) { start++; }
        }
        if (text[start] === '"' || text[start] === "'") { quote = text[start++]; }
        var end = start;
        while (end < limit) {
            var c = text[end];
            if (quote ? c === quote : c === ')' || /[\t\n\f\r ]/.test(c)) { break; }
            if (c !== '\\') { end++; continue; }
            end++;
            var count = 0;
            while (end < limit && count < 6 && /[0-9a-f]/i.test(text[end])) { end++; count++; }
            if (count && end < limit && /[\t\n\f\r ]/.test(text[end])) {
                if (text[end] === '\r' && text[end + 1] === '\n') { end++; }
                end++;
            } else if (!count && end < limit) {
                if (text[end] === '\r' && text[end + 1] === '\n') { end++; }
                end++;
            }
        }
        return {start: start, end: end, quote: quote};
    }
    function importUrlValue(url, quote) {
        // Preserve the authored token boundaries, including native-valid EOF.
        // The browser parses the rule; only URL content bytes are substituted.
        return url.replace(/[\\'"\t\n\f\r ()]/g, function (c) {
            if (quote) { return c === '\\' || c === quote ? '\\' + c : c; }
            return '%' + c.charCodeAt(0).toString(16).toUpperCase();
        });
    }
    function isolateImportUrls(text) {
        var tokens = sourceTokens(text), edits = [], depth = 0;
        for (var i = 0; i < tokens.length; i++) {
            var token = tokens[i];
            if (token.kind === '{') { depth++; }
            if (token.kind === '}') { depth = Math.max(0, depth - 1); }
            if (depth || token.kind !== 'at' || token.value !== 'import') { continue; }
            var value = tokens[i + 1];
            if (!value || (value.kind !== 'string' && !(value.kind === 'function' && value.value === 'url'))) { continue; }
            var span = importUrlContent(text, value);
            edits.push({start: span.start, end: span.start, value: privateImportPrefix});
        }
        return editSource(text, edits);
    }
    function serializePrivateRule(rule) {
        var text = rule.cssText;
        if (rule.type !== CSSRule.IMPORT_RULE) { return text; }
        var tokens = sourceTokens(text), span = importUrlContent(text, tokens[1]);
        // Remove only the private prefix inserted in this import URL. An
        // authored data URL retains its own original prefix and all other bytes.
        if (text.slice(span.start, span.start + privateImportPrefix.length) !== privateImportPrefix) {
            throw new Error('The private CSS import URL could not be restored.');
        }
        return text.slice(0, span.start) + text.slice(span.start + privateImportPrefix.length);
    }
    function preparedImportSource(source, endpoint, base) {
        if (source.origin !== endpoint.origin || source.pathname !== endpoint.pathname) { return source; }
        var route = endpoint.searchParams.get('rest_route');
        if (route && source.searchParams.get('rest_route') !== route) { return source; }
        var marker = /(?:^\?|&)source=/.exec(source.search);
        if (!marker) { return null; }
        var payload = source.search.slice(marker.index + marker[0].length);
        if (payload.slice(0, 3) !== '%22') { return null; }
        var end = payload.indexOf('%22', 3);
        if (end < 0) { return null; }
        // The original URL is one encoded JSON string. Later native source
        // appends remain URL data, including percent escapes and parameter names
        // that also occur in the endpoint's own authorization query.
        var original = JSON.parse(decodeURIComponent(payload.slice(0, end + 3)));
        return new URL(original + payload.slice(end + 3) + source.hash, base);
    }
    function collectImportSourceEdits(text, prepared) {
        if (!cfg.replaceBlockingFontDisplay && (!cfg.imports || !cfg.imports.endpoint)) { return []; }
        var base = prepared.base ? prepared.base() : document.baseURI;
        var sheet = privateSheet(text), imports = Array.from(sheet.cssRules).filter(function (rule) {
            return rule.type === CSSRule.IMPORT_RULE;
        });
        if (!imports.length) { return []; }
        var accepted = new Set(imports.map(function (rule) { return rule.href; }));
        var tokens = sourceTokens(text), edits = [], depth = 0;
        for (var i = 0; i < tokens.length; i++) {
            var token = tokens[i];
            if (token.kind === '{') { depth++; }
            if (token.kind === '}') { depth = Math.max(0, depth - 1); }
            if (depth || token.kind !== 'at' || token.value !== 'import') { continue; }
            var value = tokens[i + 1];
            if (!value || (value.kind !== 'string' && !(value.kind === 'function' && value.value === 'url'))) { continue; }
            var end = i + 2;
            while (end < tokens.length && tokens[end].kind !== ';' && tokens[end].kind !== '{' && tokens[end].kind !== '}') { end++; }
            var limit = end < tokens.length ? tokens[end].end : text.length;
            var candidate = privateSheet(text.slice(token.start, limit)).cssRules;
            if (candidate.length !== 1 || candidate[0].type !== CSSRule.IMPORT_RULE) { continue; }
            try {
                var isolated = candidate[0].href;
                if (!accepted.has(isolated)) { continue; }
                if (isolated.slice(0, privateImportPrefix.length) !== privateImportPrefix) {
                    throw new Error('The private CSS import URL could not be decoded.');
                }
                var original = isolated.slice(privateImportPrefix.length);
                var source = new URL(original, base);
                // The Google request stays browser-owned and needs no local REST
                // preparation endpoint. Local CSS retains its existing contract.
                var target = cfg.replaceBlockingFontDisplay ? googleSwapSource(source) : '';
                if (!target) {
                    if (!cfg.imports || !cfg.imports.endpoint) { continue; }
                    var endpoint = new URL(cfg.imports.endpoint, document.baseURI);
                    source = preparedImportSource(source, endpoint, base);
                    if (!source || source.origin !== location.origin || !/\.css$/i.test(source.pathname)) { continue; }
                    endpoint.searchParams.set('version', cfg.imports.version);
                    endpoint.searchParams.set('signature', cfg.imports.signature);
                    endpoint.searchParams.set('source', JSON.stringify(source.href));
                    target = endpoint.href;
                }
                var span = importUrlContent(text, value);
                edits.push({start: span.start, end: span.end, value: importUrlValue(target, span.quote)});
            } catch (error) { report('prepare-css-import', null, error); }
        }
        return edits;
    }
    function importSourceEdits(text, prepared) {
        try { return collectImportSourceEdits(text, prepared); }
        catch (error) { report('prepare-css-import', null, error); return []; }
    }
    function normalizeDomSource(text, prepared) {
        var original = text, groups = sourceEdits(text), imports = importSourceEdits(text, prepared);
        if (!groups.length) { prepared.edits = imports; return editSource(text, imports); }
        var edits = [];
        groups.forEach(function (group) { group.forEach(function (edit) { edits.push(edit); }); });
        var proposed = editSource(text, edits);
        var count = nativeDisplayChanges(privateSheet(text), privateSheet(proposed));
        if (count) { prepared.count += count; prepared.edits = edits.concat(imports); return editSource(text, prepared.edits); }
        // An at-rule-looking custom-property value is not a font rule. Keep
        // independent real faces working when one lexical candidate is inert.
        var accepted = [], total = 0;
        groups.reverse().forEach(function (group) {
            var next = editSource(text, group), changed = nativeDisplayChanges(privateSheet(text), privateSheet(next));
            if (changed) { text = next; total += changed; accepted = accepted.concat(group); }
        });
        prepared.count += total; prepared.edits = accepted.concat(imports);
        return editSource(original, prepared.edits);
    }
    function normalizeSource(text, singleRule, prepared) {
        if (!normalizeFontDisplayCss) { return text; }
        if (text.indexOf('@') < 0) { return text; }
        try {
            if (prepared.domSource) { return normalizeDomSource(text, prepared); }
            text = editSource(text, importSourceEdits(text, prepared));
            // Parse in a document without a browsing context. Its imports and
            // relative URLs remain source; no source resource is fetched here.
            var sheet = privateSheet(singleRule ? '' : text), count = 0;
            if (singleRule) {
                // Full stylesheet parsing silently drops invalid trailing input.
                // insertRule must instead retain its own native syntax failure.
                try { parserInsert.call(sheet, isolateImportUrls(text), 0); }
                catch (invalidSource) { return text; }
            }
            var stack = [sheet];
            while (stack.length) {
                var owner = stack.pop(), rules = owner.cssRules;
                for (var i = 0; i < rules.length; i++) {
                    var rule = rules[i];
                    if (rule.type === CSSRule.FONT_FACE_RULE) {
                        var display = rule.style.getPropertyValue('font-display').trim().toLowerCase();
                        if (!display || (cfg.replaceBlockingFontDisplay && (display === 'auto' || display === 'block'))) {
                            var insert = owner === sheet ? parserInsert : parserGroupInsert;
                            var remove = owner === sheet ? nativeDelete : nativeGroupDelete;
                            // Only private, unexposed rules are replaced. The
                            // actual target creates the caller's original rule.
                            insert.call(owner, '@font-face{' + rule.style.cssText + ';font-display:swap;}', i);
                            remove.call(owner, i + 1); count++;
                        }
                    } else if ('cssRules' in rule) { stack.push(rule); }
                }
            }
            if (!count) { return text; }
            prepared.count += count;
            return Array.from(sheet.cssRules, serializePrivateRule).join('\n');
        } catch (error) {
            report('prepare-css-source', null, error);
            return text;
        }
    }
    function sourceArgument(value, singleRule, prepared) {
        if (!normalizeFontDisplayCss) { return value; }
        return stringArgument(value, function (text) { return normalizeSource(text, singleRule, prepared); });
    }
    function stringArgument(value, transform) {
        function map(result) { return typeof result === 'string' ? transform(result) : result; }
        if (typeof value === 'string') {
            return {[Symbol.toPrimitive]: function () { return map(value); }};
        }
        if (value === null || (typeof value !== 'object' && typeof value !== 'function')) { return value; }
        var argument = {};
        // Let the target native method choose and order DOMString conversion.
        // Preserve the caller's getters, receiver and frozen properties.
        [Symbol.toPrimitive, 'toString', 'valueOf'].forEach(function (key) {
            Object.defineProperty(argument, key, {get: function () {
                var property = Reflect.get(value, key, value);
                return typeof property === 'function' ? function () {
                    return map(Reflect.apply(property, value, arguments));
                } : property;
            }});
        });
        return argument;
    }
    var loadingSheets = new Set(), loadingScheduled = false, nativeSetTimeout = window.setTimeout;
    function loadingSheetActive(sheet) {
        var root = sheet;
        while (root.parentStyleSheet) { root = root.parentStyleSheet; }
        var node = root.ownerNode;
        // Inactive/disconnected source has no requested load. Connection is
        // already observed separately. A replaced sheet is no longer this work.
        return !!(node && node.isConnected && node.ownerDocument.defaultView && node.sheet === root);
    }
    function inspectWhenLoaded(sheet) {
        if (!loadingSheetActive(sheet)) { return; }
        loadingSheets.add(sheet);
        if (loadingScheduled) { return; }
        loadingScheduled = true;
        nativeSetTimeout.call(window, function () {
            loadingScheduled = false;
            var sheets = Array.from(loadingSheets); loadingSheets.clear();
            sheets.forEach(function (current) {
                if (loadingSheetActive(current)) { inspect(current); }
            });
        }, 0);
    }
    function inspect(owner) {
        if (!normalizeFontDisplayCss || !owner) { return; }
        var start = debug ? performance.now() : 0, stack = [owner], visited = new WeakSet();
        if (debug) { stats.runs++; }
        while (stack.length) {
            var current = stack.pop();
            if (!current || visited.has(current)) { continue; }
            visited.add(current);
            try {
                if (current.type === CSSRule.FONT_FACE_RULE) {
                    if (debug) { stats.ruleChecks++; }
                    var display = current.style.getPropertyValue('font-display').trim().toLowerCase();
                    if (!display || (cfg.replaceBlockingFontDisplay && (display === 'auto' || display === 'block'))) {
                        current.style.setProperty('font-display', 'swap'); if (debug) { stats.patchedRules++; }
                    }
                } else if (current.type === CSSRule.IMPORT_RULE && current.styleSheet) {
                    stack.push(current.styleSheet);
                } else if ('cssRules' in current) {
                    // The provider request already applies this selected policy.
                    // Reading its opaque CSSOM adds no font transformation.
                    if (isStyleSheet(current)
                        && (!fontDisplayStylesheet(current) || preparedGoogleStylesheet(current))) { continue; }
                    var rules = current.cssRules;
                    if (delayCssom) { rules = delayCssom.nativeRuleList(rules); }
                    if (debug && typeof current.type !== 'number' && !knownSheets.has(current)) {
                        knownSheets.add(current); stats.sheets++;
                    }
                    for (var i = rules.length - 1; i >= 0; i--) { stack.push(rules[i]); }
                }
            } catch (error) {
                // insertRule imports need not emit another STYLE load event.
                // Resume this actual pending sheet until CSSOM becomes readable;
                // a real later mutation failure still reaches the reporter.
                if (error && error.name === 'InvalidAccessError' && isStyleSheet(current)) {
                    inspectWhenLoaded(current); continue;
                }
                // Delegate an actually opaque linked local source to the same
                // server pipeline. Readable rules and native CSSOM hooks still
                // run normally; a later caller href change is a new source.
                var node = current === owner && owner.ownerNode;
                if (error && error.name === 'SecurityError' && node) {
                    // A trusted native failure already owns this exact LINK
                    // source/sheet. Do not rediscover its unreadable CSSOM as
                    // another helper failure or fetch descriptors for failed CSS.
                    var failure = window.ultracacheGetStylesheetLoadFailure
                        && window.ultracacheGetStylesheetLoadFailure(node, current);
                    if (failure) {
                        if (debug && !observedLoadFailures.has(failure)) {
                            observedLoadFailures.add(failure);
                            stats.failedStylesheets.push({url: failure.url, reason: 'native-stylesheet-load-failed'});
                        }
                        continue;
                    }
                    var live = liveLinkedSources.get(node);
                    if (live && live.url === node.href && live.url === current.href
                        && !establishedLinkedSheets.has(current)) {
                        // A newly inserted/changed LINK can expose an unreadable
                        // sheet before its native load/error task. Its real load
                        // event resumes inspection; an error has its own owner.
                        continue;
                    }
                    try {
                        if ((window.ultracacheRuntimeFontCssPrepared && window.ultracacheRuntimeFontCssPrepared(node))
                            || (window.ultracacheDiscoverRuntimeFontCss && window.ultracacheDiscoverRuntimeFontCss(node))
                            || prepareOpaqueFontDisplay(node)) { continue; }
                    } catch (handoffError) { report('delegate-cssom', current, handoffError); }
                }
                report('process-cssom', current, error);
            }
        }
        if (debug) {
            stats.totalMs += performance.now() - start;
            mark('cssom-sheets', stats.sheets); mark('cssom-rules', stats.patchedRules);
        }
    }
    function cssNode(node) {
        if (!node || node.nodeType !== 1) { return false; }
        var tag = String(node.tagName).toLowerCase();
        return tag === 'style' || tag === 'link';
    }
    function inspectNode(node) {
        if (adoptParsedGoogleIntegrity(node)) { return; }
        if (cssNode(node) && node.sheet) {
            var prepared = node.getAttribute('data-ultracache-font-display-prepared-source');
            try { if (prepared && node.sheet.href && new URL(prepared, node.baseURI).href === node.sheet.href) { return; } }
            catch (metadataError) { /* Unbound metadata does not complete this native stylesheet. */ }
            // The runtime compiler already applies this policy to the complete
            // local import graph. Reading its rules again can clone shared
            // stylesheet contents and change native font selection in Firefox.
            // Bind to the actual loaded sheet, including an old sheet retained
            // while a caller's new href is pending. Authored CSSOM hooks still
            // process real rule insertions and replacements directly.
            if (window.ultracacheRuntimeFontCssPrepared && window.ultracacheRuntimeFontCssPrepared(node.sheet)) { return; }
            inspect(node.sheet);
        }
    }
    function enqueue(node) {
        if (!cssNode(node)) { return; }
        pending.add(node);
        if (!scheduled) {
            scheduled = true;
            Promise.resolve().then(function () {
                scheduled = false;
                var nodes = Array.from(pending); pending.clear(); nodes.forEach(inspectNode);
            });
        }
    }
    function collect(node) {
        if (!node) { return; }
        observeLinkedSource(node);
        enqueue(node);
        if (node.querySelectorAll) {
            Array.prototype.forEach.call(node.querySelectorAll('style,link[rel][href]'), function (child) {
                observeLinkedSource(child); enqueue(child);
            });
        }
    }
    function observeLinkedSource(node) {
        if (cssNode(node) && String(node.tagName).toLowerCase() === 'link' && node.href) {
            liveLinkedSources.set(node, {url: node.href});
        }
    }
    function hook(proto, method, singleRule, asynchronous) {
        if (!normalizeFontDisplayCss) { return; }
        var original = proto && proto[method];
        if (typeof original !== 'function') { return; }
        var wrapped = function () {
            var target = this, prepared = {count: 0, base: function () {
                return sourceBase(target);
            }}, args = Array.prototype.slice.call(arguments);
            // addRule has separate selector/declaration arguments; its native
            // grammar still runs before the ordinary readable-rule inspection.
            if (args.length && method !== 'addRule') { args[0] = sourceArgument(args[0], singleRule, prepared); }
            var result = original.apply(this, args);
            if (asynchronous) {
                // Inspect the browser's completed rules before the caller resumes.
                // Return this chain: a native rejection remains a rejection of
                // the caller's Promise, without an orphan diagnostic branch.
                return result.then(function (sheet) {
                    if (debug) { stats.patchedRules += prepared.count; }
                    try { inspect(sheet); }
                    catch (error) { report(method, sheet, error); }
                    return sheet;
                });
            }
            if (debug) { stats.patchedRules += prepared.count; }
            try { inspect(singleRule ? this.cssRules[result] : this); }
            catch (error) { report(method, this, error); }
            return result;
        };
        try { proto[method] = wrapped; }
        catch (error) { report('install-' + method, proto, error); }
    }

    hook(sheetProto, 'insertRule', true);
    hook(sheetProto, 'addRule', false);
    hook(sheetProto, 'replaceSync', false);
    hook(sheetProto, 'replace', false, true);
    hook(groupProto, 'insertRule', true);

    // STYLE text must be prepared before connection/parsing can expose its
    // native rules to application code. An observer is already too late.
    var nativeNodeType = Object.getOwnPropertyDescriptor(Node.prototype, 'nodeType').get;
    var nativeParent = Object.getOwnPropertyDescriptor(Node.prototype, 'parentNode').get;
    var nativeTagName = Object.getOwnPropertyDescriptor(Element.prototype, 'tagName').get;
    var nativeLocalName = Object.getOwnPropertyDescriptor(Element.prototype, 'localName').get;
    function isStyleText(node) {
        try {
            if (nativeNodeType.call(node) === 3) { node = nativeParent.call(node); }
            return node && nativeTagName.call(node).toLowerCase() === 'style';
        } catch (brandError) { return false; } // The original setter owns brand errors.
    }
    function prepareStyleSource(node) {
        if (!normalizeFontDisplayCss || !isStyleText(node)) { return; }
        try {
            if (nativeNodeType.call(node) === 3) { node = nativeParent.call(node); }
            var text = nativeGetText.call(node), prepared = {count: 0, domSource: true};
            var normalized = normalizeSource(text, false, prepared);
            if (normalized === text) { return; }
            // Apply the same sparse edits across the original text nodes.
            // Unrelated bytes and node boundaries remain where the app put them.
            var walker = nativeTreeWalker.call(document, node, NodeFilter.SHOW_TEXT);
            var current = walker.nextNode(), nodes = [], offset = 0;
            while (current) {
                var length = nativeGetText.call(current).length;
                nodes.push({node: current, start: offset, end: offset + length});
                offset += length; current = walker.nextNode();
            }
            prepared.edits.slice().sort(function (a, b) { return b.start - a.start; }).forEach(function (edit) {
                var inserted = false;
                nodes.forEach(function (entry) {
                    var insertion = edit.start === edit.end;
                    var touches = insertion ? !inserted && edit.start >= entry.start && edit.start <= entry.end
                        : edit.start < entry.end && edit.end > entry.start;
                    if (!touches) { return; }
                    var from = Math.max(0, edit.start - entry.start);
                    var to = Math.min(entry.end, edit.end) - entry.start;
                    var value = nativeGetText.call(entry.node);
                    nativeData.call(entry.node, value.slice(0, from) + (inserted ? '' : edit.value) + value.slice(to));
                    inserted = true;
                });
            });
            if (debug) { stats.patchedRules += prepared.count; }
        } catch (error) { report('prepare-style-source', node, error); }
    }
    if (normalizeFontDisplayCss) { try {
        Object.defineProperty(Node.prototype, 'textContent', {
            configurable: textDescriptor.configurable, enumerable: textDescriptor.enumerable,
            get: textDescriptor.get,
            set: function (value) {
                if (!isStyleText(this)) { return nativeSetText.call(this, value); }
                if (nativeNodeType.call(this) === 3) {
                    var textResult = nativeSetText.call(this, value);
                    prepareStyleSource(this); return textResult;
                }
                var prepared = {count: 0, domSource: true};
                var result = nativeSetText.call(this, sourceArgument(value, false, prepared));
                if (debug) { stats.patchedRules += prepared.count; }
                return result;
            }
        });
    } catch (error) { report('install-textContent', null, error); } }
    // Prepare detached Google LINK sources before native connection. STYLE
    // text keeps its existing native-first validation and sparse-edit path.
    var nativeGetAttribute = Element.prototype.getAttribute;
    var nativeSetAttribute = Element.prototype.setAttribute;
    var nativeRemoveAttribute = Element.prototype.removeAttribute;
    var nativeIsConnected = Object.getOwnPropertyDescriptor(Node.prototype, 'isConnected').get;
    var nativeLinkRel = Object.getOwnPropertyDescriptor(HTMLLinkElement.prototype, 'rel').get;
    var nativeLinkCrossOrigin = Object.getOwnPropertyDescriptor(HTMLLinkElement.prototype, 'crossOrigin').get;
    var nativeLinkDisabled = Object.getOwnPropertyDescriptor(HTMLLinkElement.prototype, 'disabled');
    var nativeElementQuery = Element.prototype.querySelectorAll;
    var nativeFragmentQuery = DocumentFragment.prototype.querySelectorAll;
    function hasSourceIntegrity(node) {
        // Known source validation must still run against its original bytes.
        // An unsupported-only algorithm does not create a source constraint.
        // Reuse the current source-map's supported nonempty hash-token grammar.
        // The unchanged attribute still belongs to native verification; ignored
        // bare/unsupported metadata must not prevent ordinary URL preparation.
        var value = nativeGetAttribute.call(node, 'integrity') || '';
        value = value.replace(/^[\x09-\x0D\x20]+|[\x09-\x0D\x20]+$/g, '');
        return value.split(/[\t\n\f\r ]+/).some(function (token) {
            return /^(sha256|sha384|sha512)-([A-Za-z0-9+\/_=-]+)(?:\?[^\s]*)?$/i.test(token);
        });
    }
    var googleIntegrityPending = new WeakMap();
    function googleIntegrityRecord(node, original, rel) {
        if ((!cfg.replaceBlockingFontDisplay && !localGoogleFonts) || (!localGoogleFonts && !hasSourceIntegrity(node))
            || !/(^|[\t\n\f\r ])stylesheet([\t\n\f\r ]|$)/i.test(rel)) { return null; }
        var source = new URL(original, nativeBaseURI.call(node));
        if (!googleStylesheetSource(source) || (!localGoogleFonts && googleSwapSource(new URL(source.href)) === source.href)) { return null; }
        if (!cfg.imports || !cfg.imports.endpoint) {
            report('prepare-google-integrity', {href: source.href}, new Error('The font CSS preparation endpoint is unavailable.'));
            return null;
        }
        var previous = googleIntegrityPending.get(node);
        return {node: node, original: original, source: source.href, integritySource: true,
            localPrebuilt: localGoogleFonts, hasIntegrity: hasSourceIntegrity(node),
            desiredDisabled: previous && googleIntegrityOwned(previous) ? previous.desiredDisabled : nativeGetAttribute.call(node, 'disabled'),
            integrity: nativeGetAttribute.call(node, 'integrity'), crossOrigin: nativeGetAttribute.call(node, 'crossorigin'), rel: rel};
    }
    function adoptParsedGoogleIntegrity(node) {
        var desired;
        try {
            // Most attribute writes belong to ordinary page elements. Avoid a
            // throwing LINK getter for each one; real LINKs retain that check.
            if (nativeLocalName.call(node) !== 'link') { return false; }
            nativeLinkRel.call(node); // Native brand check; no author getters.
            if (nativeGetAttribute.call(node, 'data-ultracache-google-sri-pause') === null) { return false; }
            desired = nativeGetAttribute.call(node, 'disabled');
            if (!nativeIsConnected.call(node)) {
                // A detached author's next write owns the ordinary node state.
                // Reconnection will use the normal synchronous LINK preparation.
                nativeRemoveAttribute.call(node, 'data-ultracache-google-sri-pause');
                nativeRemoveAttribute.call(node, 'data-ultracache-google-sri-disabled');
                restoreGoogleDisabled({node: node, desiredDisabled: desired});
                return false;
            }
            var source = nativeGetAttribute.call(node, 'href');
            var record = source && googleIntegrityRecord(node, source, nativeLinkRel.call(node));
            nativeRemoveAttribute.call(node, 'data-ultracache-google-sri-pause');
            nativeRemoveAttribute.call(node, 'data-ultracache-google-sri-disabled');
            if (record) {
                record.desiredDisabled = desired;
                // Acquire the pause only while its real runtime owner runs.
                // The original source remains protected by native SRI if the
                // parser started its ordinary request before this adoption.
                nativeLinkDisabled.set.call(node, true);
                startGoogleIntegrity(record);
                return true;
            }
            restoreGoogleDisabled({node: node, desiredDisabled: desired});
        } catch (error) {
            // Non-LINK/receiver brand rejection belongs to its native caller.
            try { nativeLinkRel.call(node); } catch (brandError) { return false; }
            report('prepare-parsed-google-integrity', node, error);
            if (desired !== undefined) { restoreGoogleDisabled({node: node, desiredDisabled: desired}); }
        }
        return false;
    }
    function holdGoogleIntegrity(record, records) {
        nativeLinkDisabled.set.call(record.node, true);
        records.push(record);
    }
    function restoreGoogleDisabled(record) {
        if (record.desiredDisabled === null) { nativeRemoveAttribute.call(record.node, 'disabled'); }
        else { nativeSetAttribute.call(record.node, 'disabled', record.desiredDisabled); }
    }
    function googleIntegrityOwned(record) {
        return googleIntegrityPending.get(record.node) === record && nativeGetAttribute.call(record.node, 'href') === record.original;
    }
    function releaseReplacedGoogleIntegrity(node) {
        var record = googleIntegrityPending.get(node);
        // Only a successful authored href write reaches here. A new Google
        // record owns its own pause; another source keeps its native load.
        if (record && !googleIntegrityOwned(record)) {
            googleIntegrityPending.delete(node);
            restoreGoogleDisabled(record);
        }
    }
    function googleIntegrityAttributesMatch(record) {
        return nativeGetAttribute.call(record.node, 'integrity') === record.integrity
            && nativeGetAttribute.call(record.node, 'crossorigin') === record.crossOrigin
            && nativeLinkRel.call(record.node) === record.rel;
    }
    function refreshGoogleIntegrity(record) {
        if (!googleIntegrityOwned(record)) { return; }
        var next = googleIntegrityRecord(record.node, record.original, nativeLinkRel.call(record.node));
        googleIntegrityPending.delete(record.node);
        if (next) { startGoogleIntegrity(next); return; }
        var target = googleLinkHref(record.node, record.original, []);
        nativeSetAttribute.call(record.node, 'href', target);
        restoreGoogleDisabled(record);
    }
    function originalGoogleIntegrity(record) {
        if (!googleIntegrityOwned(record)) { return; }
        if (!googleIntegrityAttributesMatch(record)) { refreshGoogleIntegrity(record); return; }
        googleIntegrityPending.delete(record.node);
        restoreGoogleDisabled(record);
    }
    function preparedGoogleIntegrity(record, body) {
        var cors = body.cors || {}, mode = nativeLinkCrossOrigin.call(record.node);
        // Retargeting must not turn a source rejected by native SRI/CORS into a
        // trusted local stylesheet. These are the original LINK's CORS terms.
        if (mode === null || (mode === 'use-credentials'
            ? cors.allowOrigin !== location.origin || cors.allowCredentials !== 'true'
            : cors.allowOrigin !== '*' && cors.allowOrigin !== location.origin)) {
            throw new Error('The original Google stylesheet does not satisfy this LINK\'s cross-origin integrity requirements.');
        }
        var algorithms = Object.create(null);
        record.integrity.replace(/^[\x09-\x0D\x20]+|[\x09-\x0D\x20]+$/g, '').split(/[\t\n\f\r ]+/).forEach(function (token) {
            var match = /^(sha256|sha384|sha512)-([A-Za-z0-9+\/_=-]+)(?:\?[^\s]*)?$/i.exec(token);
            if (match) { var name = match[1].toLowerCase(); (algorithms[name] || (algorithms[name] = [])).push(match[2]); }
        });
        function digest(value) {
            try { return window.atob(value.replace(/-/g, '+').replace(/_/g, '/')); }
            catch (error) { return null; }
        }
        var strongest = algorithms.sha512 ? 'sha512' : algorithms.sha384 ? 'sha384' : 'sha256';
        var metadata = body.integrity, source = metadata && metadata.source, target = metadata && metadata.target;
        if (!source || !target || !source[strongest] || !algorithms[strongest].some(function (value) {
            var actual = digest(source[strongest]); return actual !== null && actual === digest(value);
        })) { throw new Error('Prepared Google CSS does not match the original source integrity metadata.'); }
        return Object.keys(algorithms).map(function (name) {
            if (!target[name] || digest(target[name]) === null) { throw new Error('Prepared Google CSS has no valid target integrity hash.'); }
            return name + '-' + target[name];
        }).join(' ');
    }
    function startGoogleIntegrity(record) {
        googleIntegrityPending.set(record.node, record);
        Promise.resolve().then(function () {
            if (!googleIntegrityOwned(record)) { return null; }
            return window.fetch(new URL(cfg.imports.endpoint, document.baseURI).href, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({source: record.source, integrity: record.integrity || '',
                    mode: record.localPrebuilt ? 'google-local-prebuilt' : undefined,
                    crossorigin: record.crossOrigin, version: cfg.imports.version, signature: cfg.imports.signature})
            });
        }).then(function (response) {
            if (!response) { return null; }
            return response.json().then(function (body) {
                if (!response.ok) { throw new Error('HTTP ' + response.status + ' ' + (body.code || '') + ': ' + (body.message || 'Google font CSS preparation failed.')); }
                return body;
            });
        }).then(function (body) {
            if (!body || !googleIntegrityOwned(record)) { return; }
            if (!googleIntegrityAttributesMatch(record)) { refreshGoogleIntegrity(record); return; }
            if (body.source !== record.source) { throw new Error('Google font CSS preparation returned a different source.'); }
            if (body.status === 'unchanged') { originalGoogleIntegrity(record); return; }
            if (body.status !== 'ready' || !body.target) { throw new Error('Google font CSS preparation returned no generated result.'); }
            var integrity = record.hasIntegrity ? preparedGoogleIntegrity(record, body) : record.integrity;
            var target = new URL(body.target, document.baseURI);
            if (record.localPrebuilt) {
                if (body.cache !== 'prebuilt' || target.origin !== location.origin) {
                    throw new Error('Google localization returned no existing same-origin prebuilt stylesheet.');
                }
                // Ordinary sources keep absent SRI/CORS attributes absent. A
                // present CORS setting still belongs to the original source.
                if (!record.hasIntegrity && record.crossOrigin !== null) {
                    var cors = body.cors || {}, mode = nativeLinkCrossOrigin.call(record.node);
                    if (mode === 'use-credentials'
                        ? cors.allowOrigin !== location.origin || cors.allowCredentials !== 'true'
                        : cors.allowOrigin !== '*' && cors.allowOrigin !== location.origin) {
                        throw new Error('The original Google stylesheet does not satisfy this LINK\'s cross-origin requirements.');
                    }
                }
            }
            target = target.href;
            // The real native LINK loads only after source validation and target
            // preparation. Independent nodes and DOM operations never await it.
            googleIntegrityPending.delete(record.node);
            try {
                if (record.hasIntegrity) { nativeSetAttribute.call(record.node, 'integrity', integrity); }
                nativeSetAttribute.call(record.node, 'href', target);
                restoreGoogleDisabled(record);
            } catch (error) {
                if (record.hasIntegrity && nativeGetAttribute.call(record.node, 'integrity') === integrity) { nativeSetAttribute.call(record.node, 'integrity', record.integrity); }
                if (nativeGetAttribute.call(record.node, 'href') === target) { nativeSetAttribute.call(record.node, 'href', record.original); }
                restoreGoogleDisabled(record);
                report('prepare-google-integrity', {href: record.source}, error);
                throw error;
            }
        }).catch(function (error) {
            if (!googleIntegrityOwned(record)) { return; } // A real caller replaced or removed this source.
            report('prepare-google-integrity', {href: record.source}, error);
            originalGoogleIntegrity(record);
        });
    }
    function completeGoogleWrites(records) {
        records.forEach(function (record) {
            try {
                if (!record.integritySource) { return; }
                if (!nativeIsConnected.call(record.node)) { restoreGoogleDisabled(record); return; }
                startGoogleIntegrity(record);
            } catch (error) {
                // Preparation failures cannot replace a successful native DOM
                // action with a fabricated insertion/property-set exception.
                report('prepare-google-integrity', record.node, error);
                restoreGoogleLinks([record]);
            }
        });
    }
    function prepareGoogleLink(node, records) {
        var original, target;
        try {
            if (nativeLocalName.call(node) !== 'link') { return; }
            // Native getters establish the actual LINK identity without running
            // application property getters or coercing non-Node arguments.
            var rel = nativeLinkRel.call(node);
            // This parsed resource already carries its own native pause.
            // Connected adoption/MO owns it; failed insertion leaves it intact.
            if (nativeGetAttribute.call(node, 'data-ultracache-google-sri-pause') !== null) { return; }
            if (nativeIsConnected.call(node) || !/(^|[\t\n\f\r ])stylesheet([\t\n\f\r ]|$)/i.test(rel)) { return; }
            original = nativeGetAttribute.call(node, 'href');
            if (!original) { return; }
            if (localGoogleFonts || hasSourceIntegrity(node)) {
                var integrityRecord = googleIntegrityRecord(node, original, rel);
                if (integrityRecord) { holdGoogleIntegrity(integrityRecord, records); }
                return;
            }
            target = googleSwapSource(new URL(original, nativeBaseURI.call(node)));
            if (!target || target === original) { return; }
        } catch (nativeValueError) { return; } // Original native action owns invalid inputs.
        try {
            nativeSetAttribute.call(node, 'href', target);
            records.push({node: node, original: original, target: target});
        } catch (error) { report('prepare-google-link', node, error); }
    }
    function collectGoogleLinks(node, records) {
        var type;
        try { type = nativeNodeType.call(node); }
        catch (brandError) { return; }
        if (type !== 1 && type !== 11) { return; }
        if (type === 1) { prepareGoogleLink(node, records); }
        var descendants = (type === 1 ? nativeElementQuery : nativeFragmentQuery).call(node, 'link[rel][href]');
        Array.prototype.forEach.call(descendants, function (link) { prepareGoogleLink(link, records); });
    }
    function prepareGoogleLinkArguments(receiver, args, multiple, records) {
        if (!cfg.replaceBlockingFontDisplay && !localGoogleFonts) { return; }
        try { nativeNodeType.call(receiver); }
        catch (brandError) { return; } // Preserve the original method's receiver error.
        for (var i = 0; i < (multiple ? args.length : Math.min(1, args.length)); i++) {
            collectGoogleLinks(args[i], records);
        }
    }
    function restoreGoogleLinks(records) {
        records.forEach(function (record) {
            try {
                if (record.integritySource) {
                    var current = googleIntegrityPending.get(record.node);
                    // A failed replacement must not briefly enable the still
                    // owned original while its real preparation is pending.
                    if (!current || current === record || !googleIntegrityOwned(current)) { restoreGoogleDisabled(record); }
                    return;
                }
                // Only undo this preparation; a later authored href stays owned
                // by the author even if the surrounding native insertion fails.
                if (nativeGetAttribute.call(record.node, 'href') !== record.target) { return; }
                nativeSetAttribute.call(record.node, 'href', record.original);
            } catch (error) { report('restore-google-link', record.node, error); }
        });
    }
    function googleLinkHref(node, value, records) {
        try {
            if ((!cfg.replaceBlockingFontDisplay && !localGoogleFonts) || !nativeIsConnected.call(node)
                || !/(^|[\t\n\f\r ])stylesheet([\t\n\f\r ]|$)/i.test(nativeLinkRel.call(node))) { return value; }
            if (localGoogleFonts || hasSourceIntegrity(node)) {
                var record = googleIntegrityRecord(node, value, nativeLinkRel.call(node));
                if (record) { holdGoogleIntegrity(record, records); }
                return value;
            }
            return googleSwapSource(new URL(value, nativeBaseURI.call(node))) || value;
        } catch (nativeValueError) { return value; } // The native setter owns invalid inputs.
    }
    function googleLinkRel(node, value, records) {
        try {
            nativeLinkRel.call(node); // Establish LINK identity before touching its href.
            if ((!cfg.replaceBlockingFontDisplay && !localGoogleFonts) || !nativeIsConnected.call(node)
                || !/(^|[\t\n\f\r ])stylesheet([\t\n\f\r ]|$)/i.test(value)) { return value; }
            var original = nativeGetAttribute.call(node, 'href');
            if (!original) { return value; }
            if (localGoogleFonts || hasSourceIntegrity(node)) {
                var record = googleIntegrityRecord(node, original, value);
                if (record) { holdGoogleIntegrity(record, records); }
                return value;
            }
            var target = googleSwapSource(new URL(original, nativeBaseURI.call(node)));
            if (target && target !== original) {
                nativeSetAttribute.call(node, 'href', target);
                records.push({node: node, original: original, target: target});
            }
        } catch (error) { report('prepare-google-link-rel', node, error); }
        return value;
    }
    ['href', 'rel'].forEach(function (name) {
        var descriptor = Object.getOwnPropertyDescriptor(HTMLLinkElement.prototype, name);
        if (!descriptor || typeof descriptor.set !== 'function') { return; }
        try {
            Object.defineProperty(HTMLLinkElement.prototype, name, Object.assign({}, descriptor, {set: function (value) {
                adoptParsedGoogleIntegrity(this);
                if (!cfg.replaceBlockingFontDisplay && !localGoogleFonts) { return descriptor.set.call(this, value); }
                var node = this, records = [];
                // Conversion still runs inside the native setter, exactly once.
                // The selected source is prepared before its native load starts.
                try {
                    var result = descriptor.set.call(node, stringArgument(value, function (text) {
                        return name === 'href' ? googleLinkHref(node, text, records) : googleLinkRel(node, text, records);
                    }));
                    completeGoogleWrites(records);
                    if (name === 'href') { releaseReplacedGoogleIntegrity(node); }
                    return result;
                } catch (nativeError) { restoreGoogleLinks(records); throw nativeError; }
            }}));
        } catch (error) { report('install-link-' + name, null, error); }
    });
    var nativeOwnerDocument = Object.getOwnPropertyDescriptor(Node.prototype, 'ownerDocument').get;
    var nativeContentType = Object.getOwnPropertyDescriptor(Document.prototype, 'contentType').get;
    var nativeString = String;
    try {
        Object.defineProperty(HTMLLinkElement.prototype, 'disabled', Object.assign({}, nativeLinkDisabled, {set: function (value) {
            adoptParsedGoogleIntegrity(this);
            var record = googleIntegrityPending.get(this);
            if (record && googleIntegrityOwned(record)) {
                // Preserve the author's desired state while this one native
                // load waits for its source validation and generated hash.
                record.desiredDisabled = value ? '' : null;
                return nativeLinkDisabled.set.call(this, true);
            }
            return nativeLinkDisabled.set.call(this, value);
        }}));
    } catch (error) { report('install-link-disabled', null, error); }
    try {
        Element.prototype.removeAttribute = function (name) {
            adoptParsedGoogleIntegrity(this);
            var node = this, record = googleIntegrityPending.get(node);
            if (!record || !googleIntegrityOwned(record) || arguments.length < 1 || typeof name === 'symbol') {
                return nativeRemoveAttribute.apply(node, arguments);
            }
            var converted = nativeString(name), attribute = converted;
            if (nativeContentType.call(nativeOwnerDocument.call(node)) === 'text/html') { attribute = attribute.toLowerCase(); }
            record = googleIntegrityPending.get(node); // Name conversion can run real application code.
            var args = Array.prototype.slice.call(arguments); args[0] = converted;
            if (record && googleIntegrityOwned(record) && attribute === 'disabled') { record.desiredDisabled = null; return; }
            var result = nativeRemoveAttribute.apply(node, args);
            if (record && attribute === 'href' && googleIntegrityPending.get(node) === record) {
                googleIntegrityPending.delete(node); restoreGoogleDisabled(record);
            }
            return result;
        };
    } catch (error) { report('install-removeAttribute', null, error); }
    try {
        Element.prototype.setAttribute = function (name, value) {
            adoptParsedGoogleIntegrity(this);
            if (!cfg.replaceBlockingFontDisplay && !localGoogleFonts) { return nativeSetAttribute.apply(this, arguments); }
            var node = this, records = [], ordinaryElement;
            try {
                ordinaryElement = nativeLocalName.call(node) !== 'link';
                if (!ordinaryElement) { nativeLinkRel.call(node); }
            }
            catch (brandError) { return nativeSetAttribute.apply(node, arguments); }
            if (ordinaryElement) { return nativeSetAttribute.apply(node, arguments); }
            if (arguments.length < 2 || typeof name === 'symbol') { return nativeSetAttribute.apply(node, arguments); }
            // DOMString name conversion precedes value conversion. Perform it
            // once, retaining native Symbol and required-argument failures.
            // Unrelated attribute values keep their original identity, including
            // Trusted Types values; only href/rel source values are prepared.
            var attribute = nativeString(name), convertedName = attribute;
            if (nativeContentType.call(nativeOwnerDocument.call(node)) === 'text/html') { attribute = attribute.toLowerCase(); }
            var args = Array.prototype.slice.call(arguments);
            args[0] = convertedName;
            if (attribute === 'href' || attribute === 'rel') {
                args[1] = stringArgument(value, function (text) {
                    if (attribute === 'href') { return googleLinkHref(node, text, records); }
                    return googleLinkRel(node, text, records);
                });
            }
            try {
                var result = nativeSetAttribute.apply(node, args), record = googleIntegrityPending.get(node);
                if (attribute === 'disabled' && record && googleIntegrityOwned(record)) {
                    record.desiredDisabled = nativeGetAttribute.call(node, 'disabled');
                }
                completeGoogleWrites(records);
                if (attribute === 'href') { releaseReplacedGoogleIntegrity(node); }
                return result;
            }
            catch (nativeError) { restoreGoogleLinks(records); throw nativeError; }
        };
    } catch (error) { report('install-setAttribute', null, error); }
    function hookStyleWriter(proto, name, setter) {
        var descriptor = setter && Object.getOwnPropertyDescriptor(proto, name);
        var original = setter ? descriptor && descriptor.set : proto && proto[name];
        if (typeof original !== 'function') { return; }
        var linkWriter = !setter && ['appendChild', 'insertBefore', 'replaceChild', 'append', 'prepend', 'replaceChildren'].indexOf(name) >= 0;
        var multiple = name === 'append' || name === 'prepend' || name === 'replaceChildren';
        if (!normalizeFontDisplayCss && !linkWriter) { return; }
        var wrapped = function () {
            var preparedLinks = [];
            if (linkWriter) { prepareGoogleLinkArguments(this, arguments, multiple, preparedLinks); }
            var result;
            try { result = original.apply(this, arguments); }
            catch (nativeError) { restoreGoogleLinks(preparedLinks); throw nativeError; }
            completeGoogleWrites(preparedLinks);
            // STYLE brand/conversion/TrustedHTML validation still happens first.
            prepareStyleSource(this);
            return result;
        };
        try {
            if (setter) { Object.defineProperty(proto, name, Object.assign({}, descriptor, {set: wrapped})); }
            else { proto[name] = wrapped; }
        } catch (error) { report('install-' + name, null, error); }
    }
    ['appendChild', 'insertBefore', 'replaceChild', 'removeChild', 'normalize'].forEach(function (name) {
        hookStyleWriter(Node.prototype, name, false);
    });
    ['append', 'prepend', 'replaceChildren', 'insertAdjacentText', 'insertAdjacentHTML'].forEach(function (name) {
        hookStyleWriter(Element.prototype, name, false);
    });
    hookStyleWriter(Element.prototype, 'innerHTML', true);
    hookStyleWriter(HTMLStyleElement.prototype, 'text', true);
    ['appendData', 'deleteData', 'insertData', 'replaceData'].forEach(function (name) {
        hookStyleWriter(CharacterData.prototype, name, false);
    });
    ['data', 'nodeValue'].forEach(function (name) {
        hookStyleWriter(name === 'data' ? CharacterData.prototype : Node.prototype, name, true);
    });

    // Actual source completion needs no delayed whole-document sweep.
    document.addEventListener('load', function (event) {
        if (event.isTrusted && cssNode(event.target) && event.target.sheet) { establishedLinkedSheets.add(event.target.sheet); }
        inspectNode(event.target);
    }, true);
    // Native failure state is retained independently; Debug reports only managed sources.
    var observer = new MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
            if (mutation.type === 'attributes') {
                observeLinkedSource(mutation.target);
                var integrityPending = googleIntegrityPending.get(mutation.target);
                if (integrityPending && googleIntegrityOwned(integrityPending)
                    && !googleIntegrityAttributesMatch(integrityPending)) { refreshGoogleIntegrity(integrityPending); }
            }
            if (mutation.type === 'characterData') { enqueue(mutation.target.parentNode); }
            else {
                enqueue(mutation.target);
                Array.prototype.forEach.call(mutation.addedNodes || [], collect);
            }
        });
    });
    observer.observe(document.documentElement, {childList: true, subtree: true, characterData: true,
        attributes: true, attributeFilter: ['href', 'rel', 'type', 'integrity', 'crossorigin']});
    mark('cssom-observer', 'active');
    // Finish the current bundle's helper initialization before this first scan.
    // Readable rules and hooks remain independent if the source helper failed;
    // no timeout, dependency-failure veto or repeated waiting is introduced.
    Promise.resolve().then(function () {
        Array.prototype.forEach.call(document.querySelectorAll('link[data-ultracache-google-sri-pause]'), adoptParsedGoogleIntegrity);
        Array.prototype.forEach.call(document.styleSheets, function (sheet) {
            // The initial scan must use the same prepared-source ownership as
            // load events and later DOM changes. Reading a completed source's
            // CSSOM can itself split shared native font faces in Firefox.
            if (sheet.ownerNode) { establishedLinkedSheets.add(sheet); inspectNode(sheet.ownerNode); }
            else { inspect(sheet); }
        });
        Array.prototype.forEach.call(document.adoptedStyleSheets || [], inspect);
    });
}());
