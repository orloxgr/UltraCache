/* UltraCache Admin - Explicit viewport-scoped Critical CSS generation and preview. */
(function (window) {
	'use strict';
	const admin = window.UltraCacheAdmin;
	const core = admin.get('core'), ui = admin.get('ui'), api = admin.get('api');
	const {h, useState, useEffect, useRef, __} = core;
	const {Card, Button, ToggleRow, NumberRow, SaveableTextAreaField} = ui;
	const lines = value => String(value || '').split(/\r?\n/).map(s => s.trim()).filter(Boolean);
	const family = value => value.replace(/["']/g, '').trim().toLowerCase();
    const candidateListeners = new Set();
    const notifyCandidateChanged = () => candidateListeners.forEach(listener => listener());
	function recordOperationFailure(stage, failure) {
		try {
			core.reportNonFatalAdminError('criticalCss.' + stage, failure, {severity: 'error'});
		} catch (ignored) { /* The original action and inline error keep their own result. */ }
	}

	// CSSOM supplies parsed rules; rewrite only url() tokens, never declarations/selectors by regex.
	function absoluteUrls(text, base) {
		let output = '', index = 0;
		while (index < text.length) {
			const start = index, character = text[index];
			if (character === '"' || character === "'") {
				index++;
				while (index < text.length) {
					if (text[index] === '\\') { index += 2; continue; }
					if (text[index++] === character) break;
				}
				output += text.slice(start, index); continue;
			}
			if (text.slice(index, index + 2) === '/*') {
				const end = text.indexOf('*/', index + 2); index = end === -1 ? text.length : end + 2;
				output += text.slice(start, index); continue;
			}
			const token = /[uU]/.test(character) && !/[\w-]/.test(text[index - 1] || '') && text.slice(index).match(/^url\(\s*(?:"((?:\\.|[^"\\])*)"|'((?:\\.|[^'\\])*)'|((?:\\.|[^)\\])*?))\s*\)/i);
			if (token) {
				const value = String(token[1] ?? token[2] ?? token[3] ?? '').trim().replace(/\\(?:([a-f0-9]{1,6})(?:\r\n|\s)?|([^\r\n]))/gi,
					(_, hex, escaped) => hex ? String.fromCodePoint(Math.min(parseInt(hex, 16) || 65533, 1114111)) : escaped);
				if (!value || /^(?:data:|#)/i.test(value)) output += token[0];
				else { try { output += 'url(' + JSON.stringify(new URL(value, base).href) + ')'; } catch (error) { throw new Error('A CSS asset URL could not be resolved: ' + value); } }
				index += token[0].length; continue;
			}
			output += character; index++;
		}
		return output;
	}

	function querySelector(selector) {
		return selector.replace(/::(?:before|after|first-letter|first-line|marker|placeholder|selection)\b/g, '')
			.replace(/:not\(\s*:(?:hover|focus-visible|focus-within|focus|active|visited)\s*\)/g, '')
			.replace(/:(?:hover|focus-visible|focus-within|focus|active|visited)\b/g, '');
	}

	async function extract(document, options, progress, signal) {
		const view = document.defaultView, forced = [], forcedTokens = new Set(), warnings = [], sources = [], trace = options.debug ? [] : null;
		const fonts = new Set(), animations = new Set(), evidence = new WeakMap();
        const initialDocument = options.initialHtml ? new view.DOMParser().parseFromString(options.initialHtml, 'text/html') : null;
        const namespaceHeaders = new WeakMap(), treeStates = new WeakMap(), probes = new Map();
        let currentTree = document, scopeRoots, ruleSelection, nativeMatches;
        function selectTree(tree) {
            currentTree = tree;
            if (!treeStates.has(tree)) treeStates.set(tree, {scopeRoots: new WeakMap(), selection: new WeakMap(), matches: new WeakMap()});
            const state = treeStates.get(tree);
            scopeRoots = state.scopeRoots; ruleSelection = state.selection; nativeMatches = state.matches;
        }
        selectTree(document);
        const trees = [document], seenTrees = new Set(trees);
        const shadowRoots = document[view.Symbol.for('ultracache.critical.shadowRoots')];
        for (let index = 0; index < trees.length; index++) for (const node of trees[index].querySelectorAll('*')) {
            const root = node.shadowRoot || shadowRoots?.get(node);
            if (root && !seenTrees.has(root)) { seenTrees.add(root); trees.push(root); }
        }
        const parentOf = node => node.parentElement || node.getRootNode()?.host || null;
        function treePath(tree) {
            const path = [];
            for (let root = tree; root !== document && root.host; root = root.host.getRootNode()) {
                const host = root.host, outer = host.getRootNode();
                path.unshift({id: host.id || '', tag: host.localName, ordinal: Array.from(outer.querySelectorAll('*')).filter(node => node.localName === host.localName).indexOf(host)});
            }
            return path;
        }
		const probeProperty = '--ultracache-critical-' + Date.now().toString(36) + Math.random().toString(36).slice(2);
		let ruleCount = 0, retained = 0, fontCount = 0, animationCount = 0;
        const fetched = new Map(), acquiredImports = new WeakMap(), acquisitionWarnings = new Set(), liveSourceUrls = new Set();
        let parser = null;
        function acquisitionFailure(url, error) {
            if (signal.aborted) throw error;
            const message = url + ': CSS acquisition failed (' + (error.message || error.name) + ').';
            if (!acquisitionWarnings.has(message)) {
                acquisitionWarnings.add(message); warnings.push(message);
                recordOperationFailure('stylesheetRead', new Error(message));
            }
        }
        function readExternal(url) {
            if (!fetched.has(url)) fetched.set(url, (async () => {
                // A normal non-CORS LINK may apply public CDN CSS while cssRules
                // remains opaque. Read a separate response; leave that LINK intact.
                let css, base, transport;
                try {
                    const response = await window.fetch(url, {credentials: 'omit', signal});
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    css = await response.text(); base = response.url || url; transport = 'cors-response';
                } catch (browserError) {
                    if (signal.aborted) throw browserError;
                    try {
                        const response = await api.apiRequest('critical_css_action', {action: 'read-stylesheet', url}, {signal});
                        if (signal.aborted) throw new Error('Scan cancelled.');
                        css = response.css; base = response.url; transport = 'server-response';
                    } catch (serverError) {
                        throw new Error('Browser: ' + browserError.message + '; server: ' + serverError.message);
                    }
                }
                if (!parser) {
                    parser = window.document.createElement('iframe'); parser.hidden = true;
                    parser.title = 'Critical CSS rule parser'; window.document.body.append(parser);
                }
                const style = parser.contentDocument.createElement('style');
                // Native parsing, including @import grammar, without applying CSS
                // to the measured page or loading these parser-only imports.
                style.media = 'not all'; style.textContent = css; parser.contentDocument.head.append(style);
                return {rules: Array.from(style.sheet.cssRules), base, transport};
            })());
            return fetched.get(url);
        }
        async function acquireImports(rules, base, ancestors) {
            for (const rule of rules) {
                if (rule.type === 3) {
                    const url = new URL(rule.href, base).href;
                    if (ancestors.includes(canonical(url))) continue;
                    let child;
                    try {
                        const parsed = parser && rule.parentStyleSheet?.ownerNode?.ownerDocument === parser.contentDocument;
                        // A native unloaded conditional import is still native;
                        // parser-only imports need their own readable response.
                        if (!rule.styleSheet && !parsed) continue;
                        if (rule.styleSheet) child = {url, rules: Array.from(rule.styleSheet.cssRules), nativeReadable: true};
                    } catch (ignored) { /* Read the actual external response below. */ }
                    if (!child) {
                        try {
                            const result = await readExternal(url);
                            child = {url, rules: result.rules, base: result.base, nativeReadable: false};
                        } catch (error) { acquisitionFailure(url, error); continue; }
                    }
                    acquiredImports.set(rule, child);
                    await acquireImports(child.rules, child.base || url, ancestors.concat(canonical(url)));
                } else if (rule.cssRules) await acquireImports(Array.from(rule.cssRules), base, ancestors);
            }
        }
        const canonical = url => {const parsed = new URL(url, document.baseURI); parsed.hash = ''; return parsed.href;};
        try {
		for (const selector of lines(options.include)) {
			try { for (const tree of trees) forced.push(...tree.querySelectorAll(selector)); } catch (error) { throw new Error('Invalid include selector: ' + selector); }
			forcedTokens.add(selector);
		}
		for (const root of forced) {
			if (root.id) forcedTokens.add('#' + view.CSS.escape(root.id));
			root.classList.forEach(value => forcedTokens.add('.' + view.CSS.escape(value)));
		}
		function dependencies(computed) {
			computed.fontFamily.split(',').forEach(value => fonts.add(family(value)));
			computed.animationName.split(',').forEach(value => { if (value.trim() !== 'none') animations.add(value.trim()); });
		}
		function hasClipping(style) {
			return (style.clip && style.clip !== 'auto') || (style.clipPath && style.clipPath !== 'none');
		}
		function visible(node) {
			if (evidence.has(node)) return evidence.get(node);
			const rect = node.getBoundingClientRect(), computed = view.getComputedStyle(node);
			const forcedMatch = forced.some(root => root === node || root.contains(node));
			// A hidden menu/modal has no box to intersect the viewport. Its
			// hiding rules must still apply before the full stylesheet arrives.
			const hidden = computed.display === 'none', clipped = hasClipping(computed);
			// Accessible labels may combine clipping with an offscreen position.
			// Omitting those rules makes their text visible before full CSS loads.
			const match = forcedMatch || hidden || clipped || (rect.bottom > 0 && rect.right > 0 && rect.top < options.height && rect.left < options.width
				&& rect.width > 0 && rect.height > 0);
			if (match && !hidden) dependencies(computed);
			const result = match ? (forcedMatch ? 'forced selector' : (hidden ? 'hidden element' : (clipped ? 'clipped element' : 'first viewport / ancestor'))) : '';
			evidence.set(node, result); return result;
		}
		function scopedSelector(selector) {
			// A scoped selector is relative unless it contains :scope or &.
			// Keep commas in functional selectors/attributes/strings in their list item.
			const selectors = [];
			let part = '', anchored = false, depth = 0, brackets = 0, quote = '';
			function append() {
				selectors.push((/^[>+~]/.test(part.trimStart()) || !anchored ? ':scope ' : '') + part);
				part = ''; anchored = false;
			}
			for (let index = 0; index < selector.length; index++) {
				const char = selector[index];
				if (char === '\\') { part += char + (selector[++index] || ''); continue; }
				if (quote) { part += char; if (char === quote) quote = ''; continue; }
				if (char === '"' || char === "'") { quote = char; part += char; continue; }
				if (char === '/' && selector[index + 1] === '*') {
					const end = selector.indexOf('*/', index + 2);
					if (end === -1) { part += selector.slice(index); break; }
					part += selector.slice(index, end + 2); index = end + 1; continue;
				}
				if (!brackets && (char === '&' || (char === ':' && /^:scope(?![\w-])/i.test(selector.slice(index))))) anchored = true;
				if (char === '[') brackets++;
				else if (char === ']') brackets--;
				else if (!brackets && char === '(') depth++;
				else if (!brackets && char === ')') depth--;
				if (char === ',' && !depth && !brackets) append();
				else part += char;
			}
			append(); return selectors.join(',');
		}
		function inScope(node, context) {
			return context.root.contains(node) && !context.limits.some(limit => limit.contains(node));
		}
		function scopedNodes(selector, context, relative = true) {
			const normalized = querySelector(selector), query = relative ? scopedSelector(normalized) : normalized, nodes = Array.from(context.root.querySelectorAll(query));
			// Element.querySelectorAll omits its own root even when :scope matches it.
			if (context.root.nodeType === 1 && context.root.matches(query)) nodes.unshift(context.root);
			return nodes.filter(node => inScope(node, context));
		}
		function ruleScopes(rule, contexts) {
			const scopes = [];
			for (const outer of contexts ? contexts() : [{root: document, limits: []}]) {
				const roots = rule.start === null ? [scopeRoots.get(rule.parentStyleSheet) || document.documentElement] : scopedNodes(rule.start, outer, !!contexts);
				for (const root of roots) {
					if (!inScope(root, outer)) continue;
					const own = {root, limits: []};
					const limits = rule.end === null ? [] : scopedNodes(rule.end, own).filter(node => node !== root);
					scopes.push({root, limits: outer.limits.concat(limits)});
				}
			}
			return scopes;
		}
		// Fetched CSS is parsed in another iframe: instanceof against the
		// measured page's CSSScopeRule would miss its native scope rules.
		const isScopeRule = rule => Object.prototype.toString.call(rule) === '[object CSSScopeRule]';
		const isDeclarations = rule => Object.prototype.toString.call(rule) === '[object CSSNestedDeclarations]';
		function declarationOwner(rule) {
			for (let parent = rule.parentRule; parent; parent = parent.parentRule) {
				if (parent.type === 1 || isScopeRule(parent)) return parent;
			}
			return null;
		}
		function effectiveSelector(rule) {
			if (!isDeclarations(rule)) return rule.selectorText;
			const owner = declarationOwner(rule);
			return owner?.type === 1 ? owner.selectorText : ':scope';
		}
		function hasStyleContext(rule) {
			for (let parent = rule.parentRule; parent; parent = parent.parentRule) if (parent.type === 1) return true;
			return false;
		}
		function namespaceHeader(sheet) {
			if (!namespaceHeaders.has(sheet)) namespaceHeaders.set(sheet, Array.from(sheet.cssRules).filter(rule => rule.type === 10).map(rule => rule.cssText).join('\n'));
			return namespaceHeaders.get(sheet);
		}
		function rootSelector(root) {
            if (root?.host) return ':host';
            const path = [];
            for (let node = root; node && node.nodeType === 1; node = node.parentElement) {
                const parent = node.parentElement || (node.getRootNode()?.host ? node.getRootNode() : null);
                path.unshift(parent ? '*|*:nth-child(' + (Array.prototype.indexOf.call(parent.children, node) + 1) + ')' : '*|*:root');
			}
			return path.join(' > ');
		}
		function probeGroupPrefix(rule) {
			if (isScopeRule(rule)) {
				const start = rule.start === null ? rootSelector(scopeRoots.get(rule.parentStyleSheet) || document.documentElement) : querySelector(rule.start);
				return '@scope (' + start + ')' + (rule.end === null ? '' : ' to (' + querySelector(rule.end) + ')') + '{';
			}
			if (rule.type === 1) return querySelector(rule.selectorText) + '{';
			return groupPrelude(rule);
		}
		function groupPrelude(rule) {
			// Native group preludes may contain quoted braces and escaped tokens.
			let quote = '', depth = 0;
			for (let index = 0; index < rule.cssText.length; index++) {
				const char = rule.cssText[index];
				if (char === '\\') { index++; continue; }
				if (quote) { if (char === quote) quote = ''; continue; }
				if (char === '"' || char === "'") { quote = char; continue; }
				if (char === '(' || char === '[') depth++;
				else if (char === ')' || char === ']') depth--;
				else if (char === '{' && !depth) return rule.cssText.slice(0, index + 1);
			}
			throw new Error('Native CSS grouping rule has no body.');
		}
        function nativeRuleMatch(rule, header) {
            if (nativeMatches.has(rule)) return nativeMatches.get(rule);
            if (!probes.has(currentTree)) {
                const property = probeProperty + '-' + probes.size;
                if (view.CSS.registerProperty) view.CSS.registerProperty({name: property, syntax: '*', inherits: false, initialValue: '0'});
                const sheet = new view.CSSStyleSheet(); currentTree.adoptedStyleSheets.push(sheet);
                probes.set(currentTree, {sheet, property, nodes: elements.filter(visible)});
            }
            const probe = probes.get(currentTree);
            let css = probe.property + ':1!important;';
            if (!isDeclarations(rule)) css = querySelector(rule.selectorText) + '{' + css + '}';
            for (let parent = rule.parentRule; parent; parent = parent.parentRule) {
                if (Object.prototype.toString.call(parent) !== '[object CSSStartingStyleRule]') css = probeGroupPrefix(parent) + css + '}';
            }
            const reset = currentTree === document ? '*|*' : '*|*, :host, ::slotted(*)';
            probe.sheet.replaceSync(header + '\n' + reset + '{' + probe.property + ':0!important;}\n' + css);
            const node = probe.nodes.find(node => view.getComputedStyle(node).getPropertyValue(probe.property).trim() === '1');
            const reason = node ? visible(node) : '';
            nativeMatches.set(rule, reason); return reason;
        }
		function matches(rule, contexts) {
			const selector = effectiveSelector(rule);
			// Retain authored state variants even when the state class is absent during scanning.
			for (const token of forcedTokens) {
				const index = selector.indexOf(token);
				if (index !== -1 && !/[\w-]/.test(selector[index + token.length] || '') && (index === 0 || !/[\w-]/.test(selector[index - 1]))) return 'forced selector / state';
			}
			try {
				const header = namespaceHeader(rule.parentStyleSheet);
				if (currentTree !== document || header || isDeclarations(rule) || hasStyleContext(rule)) return nativeRuleMatch(rule, header);
				const nodes = contexts ? contexts().flatMap(context => scopedNodes(selector, context)) : document.querySelectorAll(querySelector(selector));
				for (const node of nodes) { const reason = visible(node); if (reason) return reason; }
                // Widgets can remove their initial placeholders before the scan.
                // Keep their authored hiding rules for the next document's first paint.
                if (!contexts && rule.style.display === 'none' && initialDocument?.querySelector(querySelector(selector))) return 'initial hidden element';
                if (!contexts && hasClipping(rule.style) && initialDocument?.querySelector(querySelector(selector))) return 'initial clipped element';
				return '';
			} catch (error) { return 'selector retained conservatively'; }
		}
		// Include inherited font/animation dependencies even when a rule only styles an ancestor.
		const elements = trees.flatMap(tree => Array.from(tree.querySelectorAll(tree === document ? 'body, body *' : '*')));
		elements.forEach(visible);
		for (const node of elements) {
			if (!evidence.get(node)) continue;
			for (let parent = parentOf(node); parent; parent = parentOf(parent)) {
				if (evidence.get(parent)) break;
				evidence.set(parent, 'ancestor of visible / included element');
				dependencies(view.getComputedStyle(parent));
			}
		}
        const sheets = [], runtimeSlots = new Map();
        const contexts = trees.flatMap(tree => {
            const owned = Array.from(tree.styleSheets), adopted = Array.from(tree.adoptedStyleSheets || []);
            return [...owned.map(sheet => ({sheet, tree, adopted: false})), ...adopted.map((sheet, ordinal) => ({sheet, tree, adopted: true, ordinal}))];
        });
        const nativeSheets = contexts.map(context => context.sheet);
        for (let position = 0; position < nativeSheets.length; position++) {
            const {sheet, tree, adopted, ordinal} = contexts[position], node = sheet.ownerNode;
            selectTree(tree);
            if (!node && !adopted) continue;
            const index = node ? node.getAttribute('data-uc-critical-source') : null;
            const runtime = index === null;
            let location = null;
            if (adopted) {
                location = {before: null, ordinal, id: '', url: '', kind: 'adopted', disabled: sheet.disabled};
            } else if (runtime) {
                const next = contexts.slice(position + 1).find(other => other.tree === tree && other.sheet.ownerNode?.hasAttribute('data-uc-critical-source'))?.sheet;
                const before = next ? Number(next.ownerNode.getAttribute('data-uc-critical-source')) : null;
                if (!runtimeSlots.has(tree)) runtimeSlots.set(tree, new Map());
                const slots = runtimeSlots.get(tree), ordinal = slots.get(before) || 0;
                slots.set(before, ordinal + 1);
                location = {before, ordinal, id: node.id || '', url: sheet.href || '', kind: node.localName, disabled: sheet.disabled};
            }
            const source = {index: adopted ? 'adopted:' + location.ordinal : (runtime ? 'runtime:' + position : Number(index)), url: sheet.href || (adopted ? 'adopted stylesheet #' + location.ordinal : (runtime ? 'runtime style #' + position : 'inline #' + index)), kept: 0, total: 0, readable: false, disabled: sheet.disabled};
            if (tree !== document) { source.tree = treePath(tree); if (location) location.tree = source.tree; }
            sources.push(source);
            let rules, base = sheet.href || document.baseURI;
            try { rules = Array.from(sheet.cssRules); source.nativeReadable = true; }
            catch (error) {
                source.nativeReadable = false;
                if (!sheet.href) { source.reason = error.message; acquisitionFailure(source.url, error); continue; }
                try {
                    const result = await readExternal(sheet.href); rules = result.rules; base = result.base;
                    source.acquisition = result.transport; source.baseUrl = base; source.snapshot = 'native-url'; liveSourceUrls.add(sheet.href);
                    if (location) location.nativeOpaque = true;
                } catch (failure) { source.reason = failure.message; acquisitionFailure(source.url, failure); continue; }
            }
            source.readable = true;
            // A separately parsed response still belongs to the original page
            // owner, not the hidden parsing iframe, for an implicit @scope.
            if (rules[0]?.parentStyleSheet) scopeRoots.set(rules[0].parentStyleSheet, node?.parentElement || (tree === document ? document.documentElement : tree));
            await acquireImports(rules, base, [canonical(base)]);
            sheets.push({rules, source, location, tree, media: adopted ? sheet.media.mediaText : (node.media || ''), base, disabled: source.disabled});
        }
        const imports = [], snapshotImports = [], warned = new Set(); let importSerial = 0;
        const importPrefix = 'ultracache-critical-import:' + (options.scanId || (Date.now().toString(36) + Math.random().toString(36).slice(2))) + ':';
        function imported(rule, base, ancestors, source) {
            const url = new URL(rule.href, base).href;
            if (ancestors.includes(canonical(url))) return {url, rules: [], cycle: true};
            if (acquiredImports.has(rule)) return acquiredImports.get(rule);
            try {
                if (!rule.styleSheet) return {url, rules: null}; // Native unloaded conditions stay native.
                return {url, rules: Array.from(rule.styleSheet.cssRules)};
            } catch (error) {
                const key = url + ':' + error.name;
                if (!warned.has(key)) {
                    warned.add(key); warnings.push(url + ': imported CSS is not readable (' + error.name + '); its native import is retained.');
                }
                return {url, rules: null};
            }
        }
        function importRule(rule, url) {
            // Change only the first URL/string token of a browser-serialized import.
            // The browser still owns layer(), supports() and media-list semantics.
            return rule.cssText.replace(/^@import\s+(?:url\(\s*(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|(?:\\.|[^)\\])*?)\s*\)|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')/i,
                '@import url(' + JSON.stringify(url) + ')');
        }
        function serializeImport(rule, source, base, ancestors, critical, contexts) {
            const child = imported(rule, base, ancestors, source);
            if (!child.rules) return importRule(rule, child.url);
            if (!critical && child.nativeReadable === false) { liveSourceUrls.add(child.url); return importRule(rule, child.url); }
            const graph = critical ? imports : snapshotImports;
            const token = importPrefix + (critical ? 'critical:' : 'snapshot:') + importSerial++;
            // Serialize descendants first; resource publication then needs no graph approval pass.
            const css = serialize(child.rules, source, child.base || child.url, ancestors.concat(canonical(child.url)), critical, contexts);
            graph.push({token, css, originalUrl: child.url});
            if (critical) (source.imports ||= []).push({url: child.url, cycle: !!child.cycle});
            return importRule(rule, token);
        }
        function selectRules(rules, source, base, ancestors, contexts) {
            let selected = '';
            for (const rule of rules) {
                let reason = rule.type === 1 || isDeclarations(rule) ? matches(rule, contexts) : '';
                let descendant = '';
                if (rule.type === 3) {
                    const child = imported(rule, base, ancestors, source);
                    if (child.rules) descendant = selectRules(child.rules, source, child.base || child.url, ancestors.concat(canonical(child.url)), contexts);
                } else if (rule.cssRules && rule.type !== 7) {
                    const nested = isScopeRule(rule) ? () => ruleScopes(rule, contexts) : contexts;
                    descendant = selectRules(Array.from(rule.cssRules), source, base, ancestors, nested);
                }
                if (!reason && descendant) reason = 'ancestor rule for selected nested CSS';
                if (rule.type === 1 || isDeclarations(rule)) ruleSelection.set(rule, reason);
                if (!selected) selected = reason || descendant;
            }
            return selected;
        }
        function selectionReason(rule) {
            if (isDeclarations(rule)) {
                const owner = declarationOwner(rule);
                // Later declaration runs belong to the same retained style rule.
                // Keep their actual positions, including runs inside conditions.
                if (owner?.type === 1 && ruleSelection.get(owner)) return ruleSelection.get(rule) || 'declarations of retained ancestor rule';
            }
            return ruleSelection.get(rule) || '';
        }
        function serialize(rules, source, base, ancestors, critical, contexts) {
            const output = [];
            for (const rule of rules) {
                if (rule.type === 3) { output.push(serializeImport(rule, source, base, ancestors, critical, contexts)); }
                else if (!critical) { output.push(rule.cssText); }
                else if (rule.type === 1 || isDeclarations(rule)) {
                    ruleCount++; source.total++;
                    const reason = selectionReason(rule);
                    if (!reason) continue;
                    source.kept++; retained++;
                    rule.style.fontFamily.split(',').filter(Boolean).forEach(value => fonts.add(family(value)));
                    rule.style.animationName.split(',').filter(Boolean).forEach(value => animations.add(value.trim()));
                    if (trace) trace.push({selector: effectiveSelector(rule), source: base, reason, css: rule.cssText, ...(isDeclarations(rule) ? {nestedDeclarations: true} : {})});
                    const children = Array.from(rule.cssRules || []);
                    output.push(children.length ? groupPrelude(rule) + rule.style.cssText + '\n' + serialize(children, source, base, ancestors, true, contexts) + '}' : rule.cssText);
                } else if (rule.type === 5) {
                    if (fonts.has(family(rule.style.getPropertyValue('font-family')))) { output.push(rule.cssText); fontCount++; }
                } else if (rule.type === 7) {
                    if (animations.has(rule.name)) { output.push(rule.cssText); animationCount++; }
                } else if (rule.type === 10) { output.push(rule.cssText); }
                else if (rule.cssRules) {
                    const nested = isScopeRule(rule) ? () => ruleScopes(rule, contexts) : contexts;
                    const children = serialize(Array.from(rule.cssRules), source, base, ancestors, true, nested);
                    if (children || /^\s*@layer\b/i.test(rule.cssText)) output.push(groupPrelude(rule) + children + '}');
                } else if (/^\s*@(?:layer\s+[^{}]+;|property\b)/i.test(rule.cssText)) { output.push(rule.cssText); }
            }
            return absoluteUrls(output.join('\n'), base);
        }
		// Discover dependencies before emitting any source, then retain original cascade order.
		function discover(rules, source, base, ancestors, contexts) {
			for (const rule of rules) {
                if (rule.type === 3) {
                    const child = imported(rule, base, ancestors, source);
                    if (child.rules) discover(child.rules, source, child.base || child.url, ancestors.concat(canonical(child.url)), contexts);
				} else if ((rule.type === 1 || isDeclarations(rule)) && selectionReason(rule)) {
					rule.style.fontFamily.split(',').filter(Boolean).forEach(value => fonts.add(family(value)));
					rule.style.animationName.split(',').filter(Boolean).forEach(value => animations.add(value.trim()));
                }
                if (rule.cssRules && rule.type !== 7) {
                    const nested = isScopeRule(rule) ? () => ruleScopes(rule, contexts) : contexts;
                    discover(Array.from(rule.cssRules), source, base, ancestors, nested);
                }
			}
		}
		for (const item of sheets) if (!item.disabled) { selectTree(item.tree); selectRules(item.rules, item.source, item.base, [canonical(item.base)]); }
		for (const item of sheets) if (!item.disabled) { selectTree(item.tree); discover(item.rules, item.source, item.base, [canonical(item.base)]); }
        const parts = [], runtime = [], styles = [];
        for (const item of sheets) {
            selectTree(item.tree);
            const fullCss = serialize(item.rules, item.source, item.base, [canonical(item.base)], false);
            if (!item.location && item.source.nativeReadable) styles.push({source: item.source.index, css: fullCss});
            // A page-disabled source is not first-viewport CSS. Keep its full
            // snapshot/native owner so the page can still enable it normally.
            if (item.disabled && !item.location) continue;
            // Runtime records retain their captured full body and disabled state.
            if (item.media && !view.matchMedia(item.media).matches) continue;
            const start = imports.length;
            const css = item.disabled ? '' : serialize(item.rules, item.source, item.base, [canonical(item.base)], true);
            const part = {source: item.source.index, css, media: item.media, hasImports: item.rules.some(rule => rule.type === 3), imports: imports.slice(start).map(node => node.token)};
            if (item.location) runtime.push({...part, ...item.location, fullCss});
            else parts.push(part);
        }
        progress('Saving candidate; public delivery settings remain unchanged.');
        return {parts, runtime, imports, snapshotImports, styles, sources: sources.filter(source => source.readable && typeof source.index === 'number').map(source => source.index),
            report: {rules: ruleCount, retained, fonts: fontCount, animations: animationCount, width: options.width, height: options.height, warnings, sources, liveSourceUrls: Array.from(liveSourceUrls),
                ...(trace ? {trace, traceLimited: false} : {})}};
        } finally {
            for (const [tree, probe] of probes) {
                const index = tree.adoptedStyleSheets.indexOf(probe.sheet);
                if (index !== -1) tree.adoptedStyleSheets.splice(index, 1);
            }
            parser?.remove();
        }
	}

    function waitForScanStage(work, signal) {
        return new Promise((resolve, reject) => {
            const cancelled = () => { signal.removeEventListener('abort', cancelled); reject(signal.reason || new Error('Scan cancelled.')); };
            if (signal.aborted) { cancelled(); return; }
            signal.addEventListener('abort', cancelled, {once: true});
            Promise.resolve(work).then(value => { signal.removeEventListener('abort', cancelled); resolve(value); },
                error => { signal.removeEventListener('abort', cancelled); reject(error); });
        });
    }

    async function observeScriptRelease(doc, signal, progress) {
        const view = doc.defaultView, root = doc.documentElement;
        if (root.getAttribute('data-ultracache-delay-loader') !== 'active') {
            if (view.ultracacheDelayedJsLoaderConfig) throw new Error('The configured JavaScript loader did not initialize. Check its network or console error before regenerating.');
            return 'not-used';
        }
        const terminal = () => ['1', 'empty', 'with-errors'].includes(root.getAttribute('data-ultracache-delay-all-done'));
        if (!terminal()) {
            const automatic = root.getAttribute('data-ultracache-delay-auto-timer-enabled') === '1'
                || root.getAttribute('data-ultracache-delay-auto-after-load') === 'true'
                || root.getAttribute('data-ultracache-delay-all-started') === '1';
            // Observe the loader's own selected release; never trigger it here.
            if (!automatic) return 'interaction-pending';
            progress('Waiting for the configured JavaScript release to complete.');
            let completed;
            const countProgress = () => {
                const total = Number(root.getAttribute('data-ultracache-delay-all-count')) || 0;
                const loaded = Math.max(Number(root.getAttribute('data-ultracache-delay-all-ordered-completed')) || 0,
                    Number(root.getAttribute('data-ultracache-delay-all-parallel-completed')) || 0);
                if (total) progress('Loading JavaScript: ' + loaded + ' of ' + total + '.');
            };
            const observer = new view.MutationObserver(countProgress);
            observer.observe(root, {attributes: true, attributeFilter: ['data-ultracache-delay-all-count',
                'data-ultracache-delay-all-ordered-completed', 'data-ultracache-delay-all-parallel-completed']});
            try {
                await waitForScanStage(new Promise(resolve => {
                    completed = () => resolve();
                    view.addEventListener('ultracache:delayed-scripts-done', completed, {once: true});
                    if (terminal()) resolve();
                }), signal);
            } finally { observer.disconnect(); view.removeEventListener('ultracache:delayed-scripts-done', completed); }
        }
        if (root.getAttribute('data-ultracache-delay-all-done') === 'with-errors') {
            throw new Error('The configured JavaScript release reported failed resources. Check its network errors before regenerating.');
        }
        return 'complete';
    }

    async function observeStylesheetCompletion(doc, signal, progress) {
        const view = doc.defaultView, observer = view[Symbol.for('ultracache.critical.stylesheetCompletion')];
        if (!observer) throw new Error('Could not verify stylesheet completion in the scan frame. Full CSS is unchanged.');
        const completed = new Map();
        for (;;) {
            if (observer.requests()) {
                progress('Waiting for application requests: ' + observer.requests() + '.');
                await waitForScanStage(observer.waitForRequests(), signal);
                await waitForScanStage(new Promise(resolve => view.requestAnimationFrame(resolve)), signal);
                continue;
            }
            const pending = observer.links().filter(node => completed.get(node) !== node.href);
            if (!pending.length) break;
            let count = 0;
            progress('Loading stylesheets: 0 of ' + pending.length + '.');
            await waitForScanStage(Promise.all(pending.map(async node => {
                const state = await observer.wait(node);
                if (state.error) throw new Error('A stylesheet failed to load in the scan frame: ' + state.href);
                completed.set(node, state.href); count++;
                progress('Loading stylesheets: ' + count + ' of ' + pending.length + '.');
            })), signal);
            // Native load handlers can append another stylesheet. Let that
            // rendering opportunity finish before reading the current owners.
            await waitForScanStage(new Promise(resolve => view.requestAnimationFrame(resolve)), signal);
        }
        return {stylesheets: completed.size, requests: observer.requestTotal() - observer.continuingRequests(), continuing: observer.continuingRequests()};
    }

    async function observeFontCompletion(doc, signal, progress) {
        progress('Waiting for fonts and initial layout.');
        await waitForScanStage(doc.fonts?.ready || Promise.resolve(), signal);
        const failed = doc.fonts ? [...doc.fonts].filter(face => face.status === 'error') : [];
        if (failed.length) throw new Error(failed.length + ' font face(s) failed to load. Check their network errors before regenerating.');
    }

	async function autodetect(prepared, options, signal, progress) {
		if (!window.isSecureContext || !('credentialless' in window.HTMLIFrameElement.prototype)) {
			throw new Error('Use Chrome or Edge in a secure context to run anonymous Critical CSS Autodetect.');
		}
		const frame = document.createElement('iframe');
		let form;
		frame.credentialless = true; frame.setAttribute('credentialless', '');
		frame.title = 'UltraCache Critical CSS scan'; frame.setAttribute('aria-hidden', 'true');
		frame.style.cssText = 'position:fixed;left:0;top:0;opacity:0;z-index:-1000;pointer-events:none;border:0;max-width:none;';
		frame.width = options.width; frame.height = options.height;
		try {
			await new Promise((resolve, reject) => {
				const finish = callback => value => { signal.removeEventListener('abort', aborted); callback(value); };
				const aborted = finish(reject);
				signal.addEventListener('abort', aborted, {once: true});
				frame.onload = event => {
					try { if (frame.contentWindow.location.href === 'about:blank') return; }
					catch (error) { finish(reject)(error); return; }
					finish(resolve)(event);
				};
				frame.onerror = finish(reject);
				if (signal.aborted) { aborted(new Error('Scan cancelled.')); return; }
				if (prepared.snapshot) {
					// Use a native HTTP document to retain its origin and authored CSP;
					// no data URL, srcdoc inheritance or snapshot-sized query string.
					frame.name = 'ultracache-critical-' + prepared.job;
					document.body.appendChild(frame);
					form = document.createElement('form'); form.hidden = true;
					form.method = 'POST'; form.action = prepared.frame; form.target = frame.name;
					const resource = document.createElement('input'); resource.type = 'hidden';
					resource.name = 'ultracache_critical_css_snapshot'; resource.value = JSON.stringify(prepared.snapshot);
					form.appendChild(resource); document.body.appendChild(form);
					HTMLFormElement.prototype.submit.call(form);
				} else { frame.src = prepared.frame; document.body.appendChild(frame); }
			});
			const doc = frame.contentDocument;
			if (!doc || frame.contentWindow.credentialless !== true || doc.querySelector('meta[name="ultracache-critical-frame"]')?.content !== prepared.job) throw new Error('Could not verify the anonymous homepage scan frame.');
			const scriptRelease = await observeScriptRelease(doc, signal, progress);
			const loadedStylesheets = await observeStylesheetCompletion(doc, signal, progress);
            await observeFontCompletion(doc, signal, progress);
			// fonts.ready resolves when the browser completes the requested font layout.
			// Flush its current layout instead of guessing an observation delay.
			doc.documentElement.getBoundingClientRect();
			if (signal.aborted) throw new Error('Scan cancelled.');
			progress('Finding first-viewport CSS and dependencies.');
			const result = await extract(doc, {...options, initialHtml: prepared.snapshot ? JSON.parse(prepared.snapshot.data).html : ''}, progress, signal);
			result.report.visitorContext = 'anonymous';
			result.report.scriptRelease = scriptRelease;
			result.report.loadedStylesheets = loadedStylesheets.stylesheets;
			result.report.completedApplicationRequests = loadedStylesheets.requests;
			result.report.continuingApplicationRequests = loadedStylesheets.continuing;
			if (scriptRelease === 'interaction-pending') result.report.warnings.push('Full CSS stays blocking because scripts await interaction. To test asynchronous CSS, select an automatic JavaScript release and run Autodetect again.');
			if (loadedStylesheets.continuing) result.report.warnings.push('Live application updates were detected. Full CSS keeps its normal delivery.');
			return result;
		} finally { frame.onload = null; frame.onerror = null; frame.remove(); form?.remove(); }
	}

	function ViewportNumberRow({value, onCommit, ...props}) {
		const [draft, setDraft] = useState(String(value)), [error, setError] = useState('');
		const dirty = useRef(false), currentDraft = useRef(String(value));
		useEffect(() => { if (!dirty.current) { currentDraft.current = String(value); setDraft(String(value)); } }, [value]);
		async function commit(event) {
			const input = event.target;
			if (!input || input.type !== 'number' || !dirty.current) return;
			const text = input.value, number = Number(text);
			if (!text.trim() || !Number.isInteger(number) || !input.checkValidity()) {
				setError('Enter a complete whole number of at least ' + props.min + '.');
				return;
			}
			setError('');
			if (number === Number(value)) { dirty.current = false; return; }
			const result = await onCommit(number);
			if (result !== false && currentDraft.current === text) dirty.current = false;
		}
		return h('div', {onBlur: commit, onKeyDown: event => { if (event.key === 'Enter' && event.target.type === 'number') { event.preventDefault(); event.target.blur(); } }}, [
			h(NumberRow, {...props, key: 'input', value: draft, description: __('Saved when you leave the field or press Enter.', 'ultracache'),
				onChange: value => { dirty.current = true; currentDraft.current = value; setDraft(value); setError(''); }}),
			error ? h('p', {key: 'error', role: 'alert'}, error) : null,
		]);
	}

    async function generateCandidate(settings, signal, progress, comparison = {}) {
        const source = await api.apiRequest('critical_css_action', {action: 'source'}, {signal});
        const response = await window.fetch(source.url, {credentials: 'omit', cache: 'no-store', redirect: 'error', signal,
            headers: {Accept: 'text/html,image/avif,image/webp,*/*;q=0.8'}});
        if (!response.ok) throw new Error('Public homepage returned HTTP ' + response.status + '. Full CSS is unchanged.');
        const html = await response.text();
        const prepared = await api.apiRequest('critical_css_action', {action: 'prepare', html, source: source.source}, {signal});
        const result = await autodetect(prepared, {width: settings.criticalCssViewportWidth || 1350, height: settings.criticalCssViewportHeight || 940,
            scanId: prepared.job, include: settings.criticalCssIncludeSelectors, debug: !!settings.criticalCssDebugEnabled}, signal, progress);
        if (signal.aborted) throw signal.reason || new Error('Scan cancelled.');
        return api.apiRequest('critical_css_action', {action: 'store', job: prepared.job, snapshot: prepared.snapshot, ...result, ...comparison}, {signal});
    }

	function CriticalCssCard({settings, busy, onSettingsChange, waitForSettingsSave}) {
		const [status, setStatus] = useState(null), [working, setWorking] = useState(false), [message, setMessage] = useState(''), [error, setError] = useState('');
		const [candidateRevision, setCandidateRevision] = useState(0);
		const [preview, setPreview] = useState(null), [mode, setMode] = useState('baseline');
		const controller = useRef(null), mounted = useRef(true);
		const identity = JSON.stringify(Object.keys(settings).filter(key => /css|font|javascript|defer|delay|slider|lcp|mediaOutput|mediaFallback/i.test(key)).map(key => [key, settings[key]]));
		useEffect(() => { mounted.current = true; return () => { mounted.current = false; controller.current?.abort(); }; }, []);
		useEffect(() => { const changed = () => setCandidateRevision(value => value + 1); candidateListeners.add(changed); return () => candidateListeners.delete(changed); }, []);
		useEffect(() => { let current = true; setPreview(null); Promise.resolve(waitForSettingsSave ? waitForSettingsSave() : true).then(() => api.apiRequest('critical_css_status')).then(result => { if (current) setStatus(result); }).catch(failure => { recordOperationFailure('status', failure); if (current) setError(failure.message); }); return () => { current = false; }; }, [identity, candidateRevision]);
		async function run(action) {
			setError(''); setWorking(true); setPreview(null); setMessage(action === 'prepare' ? 'Loading public homepage…' : 'Preparing preview…');
			controller.current = new AbortController();
			try {
				if (action === 'preview') {
					const prepared = await api.apiRequest('critical_css_action', {action: 'preview'});
					if (mounted.current && !controller.current.signal.aborted) { setPreview({...prepared.frames, viewport: prepared.viewport}); setMode('baseline'); setMessage('Comparing the saved Autodetect snapshot.'); }
					return;
				}
				const viewportInputs = document.querySelectorAll('.uc-critical-css-card input[type="number"]');
				if (Array.from(viewportInputs).some(input => !input.value.trim() || !input.checkValidity())) throw new Error('Enter complete, valid viewport dimensions before scanning or previewing.');
				if (waitForSettingsSave && !await waitForSettingsSave()) throw new Error('Settings are still saving. Retry after they finish.');
                const saved = await generateCandidate(settings, controller.current.signal, setMessage);
				if (mounted.current) {
					setStatus(saved);
					setMessage(saved.cacheRefresh?.success ? 'Candidate saved. The homepage cache was cleared; the next visit uses the new Critical CSS.' : 'Candidate saved. Review it in Preview / Compare.');
					if (saved.cacheRefresh && !saved.cacheRefresh.success) setError('Candidate saved, but homepage cache refresh failed: ' + saved.cacheRefresh.message);
				}
			} catch (failure) {
				if (!controller.current?.signal.aborted) { recordOperationFailure(action, failure); }
				if (mounted.current) {
					setError(controller.current?.signal.aborted ? 'Scan cancelled.' : failure.message || 'Critical CSS scan failed.');
				}
			}
			finally { if (mounted.current) setWorking(false); }
		}
		const disabled = !!busy || working;
		const change = async (patch) => {
			setPreview(null); setError(''); setMessage('');
			try {
				await onSettingsChange(patch);
				if (waitForSettingsSave && !await waitForSettingsSave()) throw new Error('Settings could not be saved. Review the error and retry.');
				const refreshed = await api.apiRequest('critical_css_status');
				if (mounted.current) setStatus(refreshed);
				return refreshed;
			} catch (failure) { recordOperationFailure('settingsRefresh', failure); if (mounted.current) setError(failure.message); return false; }
		};
		const field = (key, label, description, placeholder) => h(SaveableTextAreaField, {key, label: __(label, 'ultracache'), description: __(description, 'ultracache'),
			value: settings[key] || '', onSave: value => change({[key]: value}), disabled, placeholder});
		return h(Card, {title: __('Critical CSS', 'ultracache'), description: __('Autodetect creates a homepage draft for the selected viewport in your browser. Review it before enabling public delivery.', 'ultracache'), className: 'uc-critical-css-card', style: {gridColumn: '1 / -1'}}, [
			h(ToggleRow, {key: 'enabled', label: __('Enable Critical CSS', 'ultracache'), description: __('Use the saved candidate on the public homepage within its scanned screen range until the next Autodetect. With Async Remaining CSS OFF, full static stylesheets remain blocking; captured runtime styles can still be prepared early. Regenerate after layout or CSS changes. New stylesheets without an extracted part keep their normal full delivery.', 'ultracache'),
				checked: !!settings.criticalCssEnabled, disabled: disabled || (!settings.criticalCssEnabled && status?.status !== 'ready'), onChange: value => change({criticalCssEnabled: value})}),
			h(ToggleRow, {key: 'async', label: __('Async Remaining CSS', 'ultracache'), description: __('Load the remaining homepage CSS asynchronously within the mobile or desktop range of the saved draft. Other screens, pages and stylesheets without an extracted part keep full CSS delivery. Review Preview / Compare before enabling.', 'ultracache'),
				checked: !!settings.criticalCssAsyncEnabled, disabled: disabled || !settings.criticalCssEnabled, onChange: value => change({criticalCssAsyncEnabled: value})}),
			settings.asyncCssEnabled ? h('div', {key: 'standalone-async', className: 'uc-critical-css-standalone-async', role: 'note'}, [
				h('strong', {key: 'title'}, __('Existing standalone Async Remaining CSS is ON', 'ultracache')),
				h('p', {key: 'explanation'}, __('Your existing setting is preserved. It selects stylesheets independently of Critical CSS. To switch, run Autodetect and review Preview / Compare and Keep stylesheets blocking, then choose Use Critical CSS + Async. That enables the saved homepage Critical CSS and its async remainder, and turns off the standalone setting. Aggressive Async CSS remains independent.', 'ultracache')),
				h('div', {key: 'choices', className: 'flex flex-wrap gap-3'}, [
					h(Button, {key: 'switch', disabled: disabled || status?.status !== 'ready', onClick: () => change({asyncCssEnabled: false, criticalCssEnabled: true, criticalCssAsyncEnabled: true})}, __('Use Critical CSS + Async', 'ultracache')),
					h(Button, {key: 'disable', variant: 'light', disabled, onClick: () => change({asyncCssEnabled: false})}, __('Turn off standalone async CSS', 'ultracache')),
				]),
			]) : null,
			h('details', {key: 'rules', className: 'mt-4'}, [
				h('summary', {key: 'summary'}, __('Viewport and inclusion rules', 'ultracache')),
			h('label', {key: 'viewport-preset', className: 'block my-3'}, [__('Scan viewport ', 'ultracache'), h('select', {value: (settings.criticalCssViewportWidth || 1350) < 1025 ? 'mobile' : 'desktop', disabled, onChange: event => change(event.target.value === 'mobile' ? {criticalCssViewportWidth: 412, criticalCssViewportHeight: 823} : {criticalCssViewportWidth: 1350, criticalCssViewportHeight: 940})}, [h('option', {value: 'mobile'}, __('Mobile', 'ultracache')), h('option', {value: 'desktop'}, __('Desktop', 'ultracache'))])]),
			h(ViewportNumberRow, {key: 'width', label: __('Viewport width', 'ultracache'), value: settings.criticalCssViewportWidth || 1350, min: 1, disabled, onCommit: value => change({criticalCssViewportWidth: value})}),
			h(ViewportNumberRow, {key: 'height', label: __('Viewport height', 'ultracache'), value: settings.criticalCssViewportHeight || 940, min: 1, disabled, onCommit: value => change({criticalCssViewportHeight: value})}),
			field('criticalCssIncludeSelectors', 'Always include selectors', 'One CSS selector per line. Include rules matching these elements and their descendants, including hidden menu/slider states.', '#masthead\n.main-navigation'),
			field('criticalCssKeepBlockingList', 'Keep stylesheets blocking', 'One stylesheet ID or URL fragment per line. Separate from bundle exclusions. Authored media conditions and load handlers remain effective.', '/theme/essential.css'),
			field('criticalCssExcludedUrls', 'Exclude URLs from Critical CSS', 'One URL fragment per line. The saved homepage draft applies only to its scanned screen range.', '/excluded-path/'),
			]),
			h(ToggleRow, {key: 'debug', label: __('Critical CSS debug', 'ultracache'), description: __('Record rule → source → inclusion reason during the next scan. Detailed traces are not collected when off.', 'ultracache'),
				checked: !!settings.criticalCssDebugEnabled, disabled, onChange: value => change({criticalCssDebugEnabled: value})}),
			h('div', {key: 'actions', className: 'flex flex-wrap gap-3 mt-4'}, [
				h(Button, {key: 'detect', disabled: disabled || !status, onClick: () => run('prepare')}, working ? __('Working…', 'ultracache') : __('Autodetect Critical CSS', 'ultracache')),
				h(Button, {key: 'preview', variant: 'light', disabled: disabled || (!status?.previewAvailable && status?.status !== 'ready'), onClick: () => run('preview')}, __('Preview / Compare', 'ultracache')),
				working ? h(Button, {key: 'cancel', variant: 'light', onClick: () => controller.current?.abort()}, __('Cancel', 'ultracache')) : null,
			]),
			h('p', {key: 'delivery-guide', className: 'uc-critical-css-delivery-guide'}, __('Autodetect → Preview / Compare → Enable Critical CSS. Saving delivery settings clears the HTML cache automatically. Warm Up Homepage prepares the changed page before visitors arrive; a separate Flush is not required.', 'ultracache')),
			message ? h('p', {key: 'message', role: 'status'}, message) : null,
			error ? h('p', {key: 'error', role: 'alert', style: {color: '#c93535'}}, error) : null,
			status ? h('p', {key: 'status'}, 'Candidate: ' + status.status + (status.generatedAt ? ' · ' + status.generatedAt : '') + (status.bytes ? ' · ' + status.bytes.toLocaleString() + ' bytes' : '')) : null,
			status?.homepage ? h('p', {key: 'target'}, __('Target: ', 'ultracache') + status.homepage) : null,
			status?.report?.width && status?.report?.height ? h('p', {key: 'coverage'}, __('Saved viewport: ', 'ultracache') + status.report.width + ' × ' + status.report.height + (status.report.width < 1025 ? __(' · Public coverage: homepage on screens up to 1024 px wide.', 'ultracache') : __(' · Public coverage: homepage on screens at least 1025 px wide.', 'ultracache'))) : null,
			status?.report ? h('div', {key: 'report'}, [
				h('p', {key: 'counts'}, status.report.retained + ' / ' + status.report.rules + ' style rules · ' + status.report.fonts + ' font faces · ' + status.report.animations + ' animations'),
				status.report.liveSourceUrls?.length ? h('p', {key: 'native-sources'}, __('Compare keeps external stylesheets at their original URLs to preserve browser behavior. Those external files are read again when the comparison opens.', 'ultracache')) : null,
				...(status.report.warnings || []).map((warning, index) => h('p', {key: 'warning-' + index}, warning)),
				settings.criticalCssDebugEnabled ? h('details', {key: 'debug'}, [h('summary', {key: 'label'}, __('Scan debug: sources and inclusion reasons', 'ultracache')), h('pre', {key: 'json', style: {whiteSpace: 'pre-wrap', maxHeight: '360px', overflow: 'auto'}}, JSON.stringify(status.report, null, 2))]) : null,
			]) : null,
			preview ? h('div', {key: 'preview-panel', className: 'mt-4'}, [
				h('p', {key: 'help'}, __('Critical CSS preview withholds the remaining static styles within the saved screen range. Styles created by scripts keep their normal full loading. Then test Async full CSS and menu/slider behavior.', 'ultracache')),
				h('div', {key: 'buttons', className: 'flex flex-wrap gap-3'}, ['baseline', 'critical-only', 'async'].map(value => h(Button, {key: value, variant: mode === value ? undefined : 'light', onClick: () => setMode(value)}, ({baseline: 'Full CSS baseline', 'critical-only': 'Critical CSS preview', async: 'Critical + Async full CSS'})[value])).concat([h(Button, {key: 'close', variant: 'light', onClick: () => setPreview(null)}, __('Close preview', 'ultracache'))])),
				h('div', {key: 'frame-wrap', style: {overflow: 'auto', maxHeight: '1000px', marginTop: '16px', border: '1px solid #aaa'}}, h('iframe', {key: mode, src: preview[mode], title: 'Critical CSS preview: ' + mode, width: preview.viewport?.width || settings.criticalCssViewportWidth || 1350, height: preview.viewport?.height || settings.criticalCssViewportHeight || 940, style: {maxWidth: 'none', border: 0, display: 'block'}})),
			]) : null,
		]);
	}
	admin.define('criticalCss', {CriticalCssCard, extract, absoluteUrls, generateCandidate, notifyCandidateChanged, observeScriptRelease, observeStylesheetCompletion, observeFontCompletion, waitForScanStage});
})(window);
