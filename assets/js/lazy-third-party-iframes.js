(function (window, document) {
	'use strict';

	var selector = 'iframe[data-ultracache-lazy-iframe="1"][data-ultracache-iframe-src]';
	var observer = null;
	var mutationObserver = null;
	var pending = [];
	var viewportCheckScheduled = false;

	function activate(frame) {
		if (!frame || frame.getAttribute('data-ultracache-iframe-activated') === '1') {
			return;
		}

		var source = frame.getAttribute('data-ultracache-iframe-src');
		if (!source) {
			return;
		}

		frame.setAttribute('data-ultracache-iframe-activated', '1');
		frame.setAttribute('loading', 'eager');
		frame.setAttribute('src', source);
		frame.removeAttribute('data-ultracache-iframe-src');
		if (observer) {
			observer.unobserve(frame);
		}
		var index = pending.indexOf(frame);
		if (index !== -1) { pending.splice(index, 1); }
	}

	function checkViewport() {
		viewportCheckScheduled = false;
		var width = window.innerWidth || document.documentElement.clientWidth;
		var height = window.innerHeight || document.documentElement.clientHeight;
		pending.slice().forEach(function (frame) {
			if (!document.documentElement.contains(frame)) { return; }
			var box = frame.getBoundingClientRect();
			if (box.bottom >= -400 && box.top <= height + 400 && box.right >= 0 && box.left <= width) { activate(frame); }
		});
	}

	function scheduleViewportCheck() {
		if (observer || viewportCheckScheduled) { return; }
		viewportCheckScheduled = true;
		if (window.requestAnimationFrame) { window.requestAnimationFrame(checkViewport); }
		else { window.setTimeout(checkViewport, 0); }
	}

	function bindInteraction(frame) {
		if (!frame || frame.__ultracacheIframeInteractionBound) {
			return;
		}

		frame.__ultracacheIframeInteractionBound = true;
		frame.setAttribute('data-ultracache-iframe-interaction-bound', '1');
		['pointerenter', 'mouseenter', 'focus'].forEach(function (eventName) {
			frame.addEventListener(eventName, function () {
				activate(frame);
			}, { once: true, passive: true });
		});

		function bindBlankDocument() {
			try {
				var frameDocument = frame.contentDocument;
				if (!frameDocument || frame.__ultracacheIframeBlankDocument === frameDocument) {
					return;
				}
				frame.__ultracacheIframeBlankDocument = frameDocument;
				frame.setAttribute('data-ultracache-iframe-blank-bound', '1');
				['pointerdown', 'touchstart', 'keydown', 'focusin'].forEach(function (eventName) {
					frameDocument.addEventListener(eventName, function () {
						activate(frame);
					}, { once: true, passive: eventName !== 'keydown' });
				});
			} catch (error) {
				// The blank placeholder may already have been activated cross-origin.
			}
		}

		frame.addEventListener('load', bindBlankDocument, { once: true });
		bindBlankDocument();
	}

	function observe(frame) {
		if (!frame || frame.__ultracacheIframeObserved) {
			return;
		}

		// DOM attributes survive cloneNode; observer/listener registrations do not.
		frame.__ultracacheIframeObserved = true;
		frame.setAttribute('data-ultracache-iframe-observed', '1');
		// Only running code makes the frame inert. The delivered HTML retains its
		// source and native loading policy if this runtime is blocked or missing.
		frame.removeAttribute('src');
		bindInteraction(frame);
		if (observer) {
			observer.observe(frame);
		} else {
			pending.push(frame);
			scheduleViewportCheck();
		}
	}

	function scan(root) {
		var scope = root && root.querySelectorAll ? root : document;
		if (scope.matches && scope.matches(selector)) {
			observe(scope);
		}
		Array.prototype.forEach.call(scope.querySelectorAll(selector), observe);
	}

	function start() {
		if ('IntersectionObserver' in window) {
			observer = new window.IntersectionObserver(function (entries) {
				entries.forEach(function (entry) {
					if (entry.isIntersecting || entry.intersectionRatio > 0) {
						activate(entry.target);
					}
				});
			}, {
				root: null,
				rootMargin: '400px 0px',
				threshold: 0.01
			});
		}

		scan(document);
		if (!observer) {
			window.addEventListener('scroll', scheduleViewportCheck, { passive: true, capture: true });
			window.addEventListener('resize', scheduleViewportCheck, { passive: true });
			window.addEventListener('load', scheduleViewportCheck, { once: true });
		}
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', function () { scan(document); scheduleViewportCheck(); }, { once: true });
		}

		if ('MutationObserver' in window && document.documentElement) {
			mutationObserver = new window.MutationObserver(function (records) {
				records.forEach(function (record) {
					if (record.type === 'attributes') { scan(record.target); return; }
					Array.prototype.forEach.call(record.addedNodes || [], function (node) {
						if (node && node.nodeType === 1) {
							scan(node);
						}
					});
				});
			});
			mutationObserver.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-ultracache-lazy-iframe', 'data-ultracache-iframe-src'] });
		}
	}

	// Observe parser-created frames before native lazy loading schedules them.
	start();
}(window, document));
