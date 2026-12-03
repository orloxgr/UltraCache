(function (document) {
	'use strict';
    var debug = !!(window.ultracacheFrontendErrorReporterConfig && window.ultracacheFrontendErrorReporterConfig.enabled === true);

	var selector = 'link[data-ultracache-async-css],link[data-ultracache-delayed-icon-fonts]';
	var started = window.performance && typeof window.performance.now === 'function' ? window.performance.now() : 0;
	var liveSources = new WeakSet(), failedSources = new WeakSet(), priorResponses = new WeakMap(), reportedResponses = new WeakMap();
	var stats = debug ? { failures: [] } : null;
	if (debug) { window.ultracacheAsyncCssRuntimeStats = stats; }

	function isManagedStylesheet(node) {
		return Boolean(node && node.nodeType === 1 && typeof node.matches === 'function' && node.matches(selector));
	}

	function getTargetMedia(link) {
		var target = link.getAttribute('data-ultracache-target-media');
		target = typeof target === 'string' ? target.trim() : '';
		return target || 'all';
	}

	function latestStylesheetResponse(link) {
		if (!window.performance || typeof window.performance.getEntriesByName !== 'function') { return null; }
		var entries = window.performance.getEntriesByName(link.href, 'resource');
		for (var i = entries.length - 1; i >= 0; i--) {
			var entry = entries[i];
			if (entry.initiatorType !== 'link') { continue; }
			// An observed source change/new node is not a retry of an old URL entry.
			if (liveSources.has(link) && (entry.startTime < started || priorResponses.get(link) === responseKey(entry))) { return null; }
			return entry;
		}
		return null;
	}

	function responseKey(response) {
		return response.name + '|' + response.startTime + '|' + response.responseEnd;
	}

	function observeLiveSource(link) {
		var response = latestStylesheetResponse(link);
		if (response) { priorResponses.set(link, responseKey(response)); }
		liveSources.add(link);
	}

	function reportStylesheetFailure(link, response, event) {
		failedSources.add(link);
		link.removeAttribute('data-ultracache-async-css-activated');
		if (!debug) { return; }
		var status = response && response.responseStatus >= 400 ? response.responseStatus : 0;
		if (status) {
			var key = response.startTime + '|' + response.responseEnd;
			var seen = reportedResponses.get(link);
			if (!seen) { seen = new Set(); reportedResponses.set(link, seen); }
			if (seen.has(key)) { return; }
			seen.add(key);
		}
		var entry = { stage: 'stylesheet-load', url: link.href || document.URL,
			target: link.id ? '#' + link.id : '',
			message: status ? 'Managed stylesheet returned HTTP ' + status + '.' : 'The managed stylesheet emitted a native load error; the browser did not expose its underlying cause.' };
		stats.failures.push(entry);
		try {
			if (event && typeof window.ultracacheReportStylesheetLoadError === 'function') { window.ultracacheReportStylesheetLoadError(event); }
			else if (status && typeof window.ultracacheReportCompletedStylesheetFailure === 'function') { window.ultracacheReportCompletedStylesheetFailure(link, response); }
			else if (typeof window.ultracacheReportFrontendError === 'function') { window.ultracacheReportFrontendError('async-css-runtime', entry); }
			else { (window.__ultracacheFrontendErrorQueue = window.__ultracacheFrontendErrorQueue || []).push({ helper: 'async-css-runtime', entry: entry }); }
		} catch (error) {
			// Diagnostic delivery cannot cancel another stylesheet's activation.
			try { window.console.error('UltraCache stylesheet error reporting: ' + String(error && error.message || error)); } catch (ignored) {}
		}
	}

	function activateStylesheet(link) {
		if (!isManagedStylesheet(link)) {
			return;
		}

		// The same LINK can complete a new source or reload. A previous activation
		// records that earlier load; it cannot prevent the current one applying.
		failedSources.delete(link);
		link.setAttribute('media', getTargetMedia(link));
		link.setAttribute('data-ultracache-async-css-activated', '1');
	}

	function prepareStylesheet(link) {
		if (!isManagedStylesheet(link)) {
			return;
		}

		if (failedSources.has(link)) { return; }
		var nativeFailure = window.ultracacheGetStylesheetLoadFailure
			&& window.ultracacheGetStylesheetLoadFailure(link);
		if (nativeFailure) {
			// A deferred helper may start after the native error. Reuse that
			// event's existing owner instead of marking an unreadable sheet active.
			reportStylesheetFailure(link, null, nativeFailure.event);
			return;
		}
		// Once observed live, native completion owns the result. A prior URL
		// response cannot establish failure for a new node or pending reload.
		var response = liveSources.has(link) ? null : latestStylesheetResponse(link);
		if (response && response.responseStatus >= 400) {
			// A failed initial response may precede this deferred helper. A native
			// sheet object alone does not certify successful stylesheet loading.
			reportStylesheetFailure(link, response);
			return;
		}
		if (link.sheet) {
			activateStylesheet(link);
		}
	}

	function scan(root, live) {
		if (!root) {
			return;
		}

		if (isManagedStylesheet(root)) {
			if (live) { observeLiveSource(root); }
			prepareStylesheet(root);
		}

		if (typeof root.querySelectorAll !== 'function') {
			return;
		}

		var links = root.querySelectorAll(selector);
		for (var index = 0; index < links.length; index++) {
			if (live) { observeLiveSource(links[index]); }
			prepareStylesheet(links[index]);
		}
	}

	document.addEventListener('load', function (event) {
		activateStylesheet(event.target);
	}, true);
	document.addEventListener('error', function (event) {
		if (isManagedStylesheet(event.target)) { reportStylesheetFailure(event.target, latestStylesheetResponse(event.target), event); }
	}, true);

	scan(document);

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			scan(document);
		}, { once: true });
	}

	if (typeof MutationObserver === 'function' && document.documentElement) {
		var observer = new MutationObserver(function (mutations) {
			for (var mutationIndex = 0; mutationIndex < mutations.length; mutationIndex++) {
				if (mutations[mutationIndex].type === 'attributes' && isManagedStylesheet(mutations[mutationIndex].target)) {
					observeLiveSource(mutations[mutationIndex].target);
					failedSources.delete(mutations[mutationIndex].target);
					mutations[mutationIndex].target.removeAttribute('data-ultracache-async-css-activated');
				}
				var addedNodes = mutations[mutationIndex].addedNodes || [];
				for (var nodeIndex = 0; nodeIndex < addedNodes.length; nodeIndex++) {
					scan(addedNodes[nodeIndex], true);
				}
			}
		});
		observer.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['href', 'rel', 'integrity', 'crossorigin'] });
	}
}(document));
