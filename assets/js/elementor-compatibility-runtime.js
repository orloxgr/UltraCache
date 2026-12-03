(function () {
	'use strict';

	if (window.__ultracacheElementorCompatibilityRuntimeV1) {
		return;
	}
	window.__ultracacheElementorCompatibilityRuntimeV1 = 1;

	function root() {
		return document.documentElement || document.body || document.head;
	}

	function mark(key, value) {
		try {
			var target = root();
			if (target) {
				target.setAttribute('data-ultracache-delay-' + key, String(value));
			}
		} catch (e) {}
	}

	function afterDomReady(callback, delay) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', function () {
				setTimeout(callback, delay || 0);
			}, { once: true });
			return;
		}
		setTimeout(callback, delay || 0);
	}

	function afterLoad(callback, delay) {
		if (document.readyState === 'complete') {
			setTimeout(callback, delay || 0);
			return;
		}
		window.addEventListener('load', function () {
			setTimeout(callback, delay || 0);
		}, { once: true });
	}

	// jQuery loaded with defer can resolve ready while later deferred addon
	// scripts are still downloading. Keep only Elementor's native init callback
	// behind the browser's deferred-script boundary, without holding other ready work.
	function preserveDeferredFrontendInit() {
		var navigation = window.performance && performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
		if (document.readyState === 'complete' || (navigation && navigation.domContentLoadedEventStart)) { return; }
		var pending = true, target = null, original = null, wrapped = null;
		function install() {
			var jq = window.jQuery;
			if (target || !jq || !jq.fn || typeof jq.fn.ready !== 'function') { return; }
			target = jq.fn;
			original = target.ready;
			wrapped = function (callback) {
				var script = document.currentScript;
				if (pending && typeof callback === 'function' && script && script.defer && script.id === 'elementor-frontend-js') {
					var receiver = this, args = arguments;
					document.addEventListener('DOMContentLoaded', function () { original.apply(receiver, args); }, { once: true });
					mark('elementor-init-dom-ready', '1');
					return this;
				}
				return original.apply(this, arguments);
			};
			target.ready = wrapped;
		}
		install();
		document.addEventListener('load', install, true);
		document.addEventListener('DOMContentLoaded', function () {
			pending = false;
			document.removeEventListener('load', install, true);
			if (target && target.ready === wrapped) { target.ready = original; }
		}, { once: true });
	}

	function hasElementorInlineBg(node) {
		try {
			return !!(node && ((node.style && (node.style.backgroundImage || node.style.background))
				|| (node.querySelector && node.querySelector('[style*="background-image"],[style*="background:"]'))));
		} catch (e) {
			return false;
		}
	}

	var selector = '.e-con.e-parent:not(.e-lazyloaded):not(.e-no-lazyload)';
	var scheduled = false;
	var scanParents = null;
	var scanIndex = 0;
	var rescanRequested = false;
	var observer = null;
	var observerViewportHeight = 0;

	function revealNode(node) {
		if (!node || !node.classList || node.isConnected === false || !node.matches(selector) || !hasElementorInlineBg(node)) {
			return false;
		}
		node.classList.add('e-lazyloaded');
		node.setAttribute('data-ultracache-elementor-bg-lazy-class', '1');
		return true;
	}

	function getObserver(viewportHeight) {
		if (!window.IntersectionObserver) {
			return null;
		}
		if (observer && observerViewportHeight === viewportHeight) {
			return observer;
		}
		if (observer) {
			observer.disconnect();
		}
		observerViewportHeight = viewportHeight;
		observer = new window.IntersectionObserver(function (entries, currentObserver) {
			var revealed = 0;
			for (var i = 0; i < entries.length; i++) {
				var entry = entries[i];
				if (entry.target.isConnected === false || !entry.target.matches(selector)) {
					currentObserver.unobserve(entry.target);
					continue;
				}
				var rect = entry.boundingClientRect || { top: 0, bottom: 0 };
				if (!entry.isIntersecting || !(rect.top < viewportHeight * 2 && rect.bottom > -viewportHeight)) {
					continue;
				}
				if (revealNode(entry.target)) {
					revealed++;
				}
				currentObserver.unobserve(entry.target);
			}
			if (revealed) {
				mark('elementor-bg-lazy-observer-revealed', revealed);
			}
		}, {
			root: null,
			rootMargin: viewportHeight + 'px 0px ' + viewportHeight + 'px 0px',
			threshold: 0
		});
		return observer;
	}

	function revealElementorLazyBgs() {
		try {
			var viewportHeight = Math.max(window.innerHeight || 0, 600);
			if (!scanParents) {
				scanParents = Array.prototype.slice.call(document.querySelectorAll(selector));
				scanIndex = 0;
				rescanRequested = false;
			}
			var parents = scanParents;
			var checked = 0;
			var revealed = 0;
			var observed = 0;
			var currentObserver = getObserver(viewportHeight);
			var directReveals = [];
			var fallbackReads = [];

			for (; scanIndex < parents.length && checked < 80; scanIndex++) {
				var i = scanIndex;
				var node = parents[i];
				checked++;
				if (node.isConnected === false || !node.matches(selector) || !hasElementorInlineBg(node)) {
					continue;
				}
				// Native intersection entries already contain layout geometry. Let
				// that observer handle the first parents too, instead of forcing a
				// synchronous style/layout flush while async CSS is being applied.
				if (!currentObserver && i < 3) {
					var earlyRect = node.getBoundingClientRect ? node.getBoundingClientRect() : { top: 0, bottom: 0 };
					if (earlyRect.top < viewportHeight * 2 && earlyRect.bottom > -viewportHeight) {
						directReveals.push(node);
						continue;
					}
				}

				if (currentObserver) {
					currentObserver.observe(node);
					observed++;
					continue;
				}
				var rect = node.getBoundingClientRect ? node.getBoundingClientRect() : { top: 0, bottom: 0 };
				fallbackReads.push({ node: node, top: rect.top, bottom: rect.bottom });
			}

			for (var d = 0; d < directReveals.length; d++) {
				if (revealNode(directReveals[d])) {
					revealed++;
				}
			}
			for (var j = 0; j < fallbackReads.length; j++) {
				var item = fallbackReads[j];
				if (item.top < viewportHeight * 2 && item.bottom > -viewportHeight && revealNode(item.node)) {
					revealed++;
				}
			}
			var more = scanIndex < parents.length;
			if (!more) { scanParents = null; }
			if (more || rescanRequested) { queue(false); }
			mark('elementor-bg-lazy-checked', checked);
			mark('elementor-bg-lazy-revealed', revealed);
			mark('elementor-bg-lazy-observed', observed);
			mark('elementor-bg-lazy-fallback-reads', fallbackReads.length);
		} catch (e) {
			mark('elementor-bg-lazy-error', '1');
		}
	}

	function queue(rescan) {
		if (rescan !== false) { rescanRequested = true; }
		if (scheduled) { return; }
		scheduled = true;
		var callback = function () {
			scheduled = false;
			revealElementorLazyBgs();
		};
		if (window.requestAnimationFrame) { window.requestAnimationFrame(callback); }
		else { setTimeout(callback, 80); }
	}

	function schedule() {
		afterDomReady(queue, 0);
		afterDomReady(queue, 250);
		afterLoad(queue, 0);
		['scroll', 'resize', 'orientationchange', 'touchstart', 'pointerdown'].forEach(function (eventName) {
			window.addEventListener(eventName, queue, { passive: true });
		});
		document.addEventListener('elementor/lazyload/observe', queue);
		afterDomReady(function () {
			if (typeof window.MutationObserver === 'function' && document.documentElement) {
				var mutationObserver = new window.MutationObserver(function (records) {
					for (var i = 0; i < records.length; i++) {
						var added = records[i].addedNodes || [];
						for (var j = 0; j < added.length; j++) {
							var node = added[j];
							if (node.nodeType !== 1) { continue; }
							var target = records[i].target;
							if (node.matches('.e-con.e-parent') || node.querySelector('.e-con.e-parent')
								|| (target && target.closest && target.closest('.e-con.e-parent'))) {
								queue();
								return;
							}
						}
					}
				});
				mutationObserver.observe(document.documentElement, { childList: true, subtree: true });
			}
		}, 0);
	}

	preserveDeferredFrontendInit();
	schedule();
}());
