(function () {
	'use strict';

	if (window.__ultracacheWooCartFragmentsDelay) {
		return;
	}
	window.__ultracacheWooCartFragmentsDelay = 1;

	var config = window.ultracacheWooCartFragmentsDelayConfig || {};
	var autoEvents = Array.isArray(config.autoEvents) ? config.autoEvents : [];
	var autoAfterLoad = !!config.autoAfterLoad;
	var autoTimerEnabled = config.autoTimerEnabled !== false;
	var autoDelayMs = typeof config.autoDelayMs === 'number' ? config.autoDelayMs : parseInt(config.autoDelayMs || 50, 10);
	var skipCartCookies = config.skipCartCookies !== false;
	var released = false;
	var queue = [];
	var $ = null;

	if (!isFinite(autoDelayMs) || autoDelayMs < 0) {
		autoDelayMs = 50;
	}

	function root() {
		return document.documentElement || document.body || document.head;
	}

	function mark(key, value) {
		try {
			var target = root();
			if (target) {
				target.setAttribute('data-ultracache-wc-fragments-' + key, String(value));
			}
		} catch (e) {}
	}

	function hasCartCookie() {
		if (!skipCartCookies) {
			return false;
		}

		return String(document.cookie || '').split(';').some(function (part) {
			var separator = part.indexOf('=');
			var name = (separator < 0 ? part : part.slice(0, separator)).trim().toLowerCase();
			return name === 'woocommerce_items_in_cart' || name === 'woocommerce_cart_hash' ||
				name.indexOf('wp_woocommerce_session_') === 0;
		});
	}

	function bodyHasUnsafeWooContext() {
		try {
			var body = document.body;
			if (!body || !body.className) {
				return false;
			}

			var classes = ' ' + String(body.className || '').toLowerCase() + ' ';
			return classes.indexOf(' woocommerce-cart ') !== -1 ||
				classes.indexOf(' woocommerce-checkout ') !== -1 ||
				classes.indexOf(' woocommerce-account ') !== -1;
		} catch (e) {
			return false;
		}
	}

	function isCartFragmentsRequest(options) {
		try {
			var params = window.wc_cart_fragments_params;
			if (!params || typeof params.wc_ajax_url !== 'string') { return false; }
			var template = params.wc_ajax_url;
			var base = document.baseURI || window.location.href;
			var expected = new URL(template.replace('%%endpoint%%', 'get_refreshed_fragments'), base);
			var actual = new URL(String(options.url || ''), base);
			if ((expected.protocol !== 'http:' && expected.protocol !== 'https:')
				|| actual.username !== expected.username || actual.password !== expected.password) { return false; }
			var method = String(options.type || 'GET').toUpperCase();
			// jQuery serializes data before prefilters, but appends GET data later.
			if (/^(GET|HEAD)$/.test(method) && options.data) {
				if (typeof options.data !== 'string') { return false; }
				actual.search += (actual.search ? '&' : '?') + options.data;
			}
			if (actual.origin !== expected.origin || actual.pathname !== expected.pathname) { return false; }
			var wanted = expected.searchParams.getAll('wc-ajax');
			var actions = actual.searchParams.getAll('wc-ajax');
			if (wanted.length === 1) {
				if (wanted[0] !== 'get_refreshed_fragments' || actions.length !== 1 || actions[0] !== wanted[0]) { return false; }
			} else if (wanted.length || actions.length || template.split('?')[0].indexOf('%%endpoint%%') === -1) {
				return false;
			}
			var coherent = true;
			expected.searchParams.forEach(function (value, key) {
				if (key === 'wc-ajax' || key === '_') { return; }
				var values = expected.searchParams.getAll(key);
				var received = actual.searchParams.getAll(key);
				if (JSON.stringify(values) !== JSON.stringify(received)) { coherent = false; }
			});
			return coherent;
		} catch (error) { return false; }
	}

	function isImmediateCommerceInteraction(target) {
		try {
			if (!target || !target.closest) { return false; }
			if (target.closest('.add_to_cart_button, .single_add_to_cart_button, [name="add-to-cart"], .woocommerce-mini-cart, .widget_shopping_cart, form.cart, form.checkout')) { return true; }
			var link = target.closest('a[href]');
			if (!link) { return false; }
			var base = document.baseURI || window.location.href;
			var actual = new URL(link.href, base);
			return [config.cartUrl, config.checkoutUrl].some(function (url) {
				if (typeof url !== 'string' || !url) { return false; }
				var expected = new URL(url, base);
				if (actual.origin !== expected.origin || actual.pathname.replace(/\/+$/, '') !== expected.pathname.replace(/\/+$/, '')) { return false; }
				var matches = true;
				expected.searchParams.forEach(function (value, key) {
					if (JSON.stringify(actual.searchParams.getAll(key)) !== JSON.stringify(expected.searchParams.getAll(key))) { matches = false; }
				});
				return matches;
			});
		} catch (e) {
			return false;
		}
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

	function replay(item) {
		if (item && !item.completed && typeof item.start === 'function') { item.start(); }
	}

	function release(reason) {
		if (released) {
			return;
		}

		released = true;
		mark('released', reason || 'timer');
		mark('released-count', queue.length);

		while (queue.length) {
			replay(queue.shift());
		}
	}

	function deferFragmentWire(options, originalOptions, request) {
		var dataType = options.dataTypes && options.dataTypes[0] || '*';
		if (released || options.async === false || options.crossDomain || options.username || options.password || (dataType !== '*' && dataType !== 'json')
			|| hasCartCookie() || bodyHasUnsafeWooContext() || !isCartFragmentsRequest(options)
			|| typeof options.xhr !== 'function') { return; }
		var factory = options.xhr;
		var timeoutMs = Math.max(0, Number(options.timeout) || 0);
		var item = { completed: false, queued: false, sendInvoked: false, bypass: false, timer: null, probe: null, start: null };
		// Retain the helper's existing network timeout clock: waiting for user
		// interaction is not time spent on the wire. jQuery still owns jqXHR.
		options.timeout = 0;
		function startTimeout() {
			if (options.async !== false && options.timeout === 0 && timeoutMs > 0 && item.timer === null && !item.completed) {
				item.timer = setTimeout(function () { request.abort('timeout'); }, timeoutMs);
			}
		}
		request.always(function () {
			item.completed = true;
			if (item.timer !== null) { clearTimeout(item.timer); }
			if (item.probe !== null) { clearTimeout(item.probe); }
			var index = queue.indexOf(item);
			if (index !== -1) { queue.splice(index, 1); mark('queued', queue.length); }
		});
		options.xhr = function () {
			// beforeSend/other prefilters can change routing or the timeout after
			// admission. Unknown/new request semantics retain the native wire.
			var dataTypeNow = options.dataTypes && options.dataTypes[0] || '*';
			if (options.async === false || options.timeout !== 0 || options.crossDomain || options.username || options.password
				|| (dataTypeNow !== '*' && dataTypeNow !== 'json') || !isCartFragmentsRequest(options)) { item.bypass = true; }
			var xhr = factory.apply(this, arguments);
			var send = xhr && xhr.send;
			if (!xhr || typeof send !== 'function') { startTimeout(); return xhr; }
			try {
				var queuedSend = function () {
					if (this !== xhr || item.completed) { return send.apply(this, arguments); }
					if (item.queued) { throw new DOMException('A send is already queued', 'InvalidStateError'); }
					item.sendInvoked = true;
					var args = arguments;
					item.start = function () {
						if (item.completed) { return; }
						startTimeout();
						try { send.apply(xhr, args); }
						catch (error) { mark('send-exception', '1'); request.abort('error'); }
					};
					if (released || item.bypass || hasCartCookie() || bodyHasUnsafeWooContext()) {
						item.start();
					} else {
						item.queued = true;
						queue.push(item);
						mark('queued', queue.length);
					}
				};
				xhr.send = queuedSend;
				if (xhr.send !== queuedSend) { throw new Error('XHR send hook was not installed'); }
			} catch (error) {
				// A frozen/custom XHR must retain its native request and timeout.
				item.bypass = true;
				startTimeout();
				mark('send-hook-unavailable', '1');
			}
			return xhr;
		};
		// An application-supplied transport may never use the XHR factory. Keep
		// its original timeout and don't leave it waiting on our release gate.
		item.probe = setTimeout(function () {
			if (!item.sendInvoked && !item.completed) { item.bypass = true; startTimeout(); }
		}, 0);
	}

	function install() {
		if (hasCartCookie() || bodyHasUnsafeWooContext()) {
			mark('skipped', 'cart-context');
			return;
		}

		$ = window.jQuery;
		if (!$ || typeof $.ajax !== 'function' || typeof $.Deferred !== 'function') {
			mark('skipped', 'missing-jquery');
			return;
		}

		if (typeof $.ajaxPrefilter !== 'function') { mark('skipped', 'missing-native-ajax-prefilter'); return; }
		// No $.ajax wrapper, proxy Deferred or second Ajax call: native jQuery
		// handles callbacks, headers, mime, state and completion exactly once.
		$.ajaxPrefilter(deferFragmentWire);

		mark('active', '1');
		mark('auto-delay-ms', autoDelayMs);
		mark('auto-after-load', autoAfterLoad ? '1' : '0');
		mark('auto-timer-enabled', autoTimerEnabled ? '1' : '0');
		mark('auto-events', autoEvents.join(','));

		if (autoEvents && autoEvents.length) {
			autoEvents.forEach(function (eventName) {
				window.addEventListener(eventName, function () {
					release(eventName);
				}, { passive: true, once: true });
			});
		}

		document.addEventListener('click', function (event) {
			if (isImmediateCommerceInteraction(event && event.target ? event.target : null)) {
				release('commerce-interaction');
			}
		}, true);

		if ($ && $.fn && typeof $(document).on === 'function') {
			$(document).on('adding_to_cart added_to_cart removed_from_cart wc_fragments_refreshed', function (event) {
				release(event && event.type ? event.type : 'woocommerce-event');
			});
		}

		if (autoAfterLoad) {
			afterLoad(function () {
				release('load');
			}, 0);
		}

		if (autoTimerEnabled) {
			afterDomReady(function () {
				release('timer');
			}, autoDelayMs);
		}
	}

	// Both the WordPress helper and its bundled activation declare jQuery as
	// a dependency. Install at that dependency boundary instead of imposing
	// a separate polling deadline on the same dependency.
	install();
}());
