/* Admin Runtime Scan only. No visitor test clicks and no server-side browser dependency. */
(function (window) {
	'use strict';
	function identity(element) {
		if (element.id) { return '#' + element.id; }
		var parts = [];
		while (element && element !== document.documentElement) {
			var parent = element.parentElement;
			if (!parent) { break; }
			parts.unshift(element.tagName.toLowerCase() + ':nth-child(' + (Array.prototype.indexOf.call(parent.children, element) + 1) + ')');
			element = parent;
		}
		return parts.join('>');
	}
	function waitFor(predicate, timeout) {
		return new Promise(function (resolve) {
			var until = Date.now() + timeout;
			function poll() {
				var value = false;
				try { value = predicate(); } catch (error) {}
				if (value || Date.now() >= until) { resolve(!!value); }
				else { window.setTimeout(poll, 50); }
			}
			poll();
		});
	}
	function visible(element) {
		if (!element) { return false; }
		var style = window.getComputedStyle(element);
		return style.display !== 'none' && style.visibility !== 'hidden' && element.getClientRects().length > 0;
	}
	function source(pattern) {
		return Array.prototype.map.call(document.scripts, function (script) { return script.src || script.getAttribute('data-ultracache-src') || ''; })
			.filter(function (url) { return pattern.test(url); })[0] || '';
	}
	window.UltraCacheRuntimeFunctionalChecks = async function () {
		var results = [];
		var scope = 'Programmatic DOM/JS interaction; trusted user input and visual correctness are not certified.';
		var viewport = window.innerWidth + 'x' + window.innerHeight;
		async function check(element, adapter, action, expected, run) {
			var item = { id: identity(element), adapter: adapter, action: action, expected: expected, status: 'unsupported', reason: '', before: '', after: '', source: '', viewport: viewport, testScope: scope };
			try { await run(item); }
			catch (error) { item.status = 'failed'; item.reason = String(error.message || error); }
			results.push(item);
		}
		var menus = document.querySelectorAll('button[aria-controls][aria-expanded]');
		for (var menu of menus) {
			var controlled = document.getElementById(menu.getAttribute('aria-controls'));
			if (!controlled || !(menu.closest('nav,header,[role="navigation"]') || controlled.matches('nav,ul,[role="menu"],[role="navigation"]'))) { continue; }
			await check(menu, 'aria-menu', 'click-toggle-and-restore', 'aria-expanded changes and the controlled menu becomes visible; original state restored', async function (item) {
				if (!visible(menu) || menu.disabled || (menu.form && menu.type === 'submit')) { item.reason = 'Menu toggle is not actionable in this viewport.'; return; }
				var before = menu.getAttribute('aria-expanded');
				item.before = before;
				try {
					menu.click();
					var changed = await waitFor(function () { return menu.getAttribute('aria-expanded') !== before && (before === 'true' || visible(controlled)); }, 1200);
					item.after = menu.getAttribute('aria-expanded');
					item.status = changed ? 'passed' : 'failed';
					item.reason = changed ? '' : 'Toggle did not produce the expected menu state.';
				} finally {
					if (menu.getAttribute('aria-expanded') !== before) { menu.click(); }
					if (!await waitFor(function () { return menu.getAttribute('aria-expanded') === before; }, 1200)) { item.status = 'failed'; item.reason = 'Menu did not return to its initial state.'; }
				}
			});
		}
		var sliders = document.querySelectorAll('.swiper,.swiper-container,.slick-slider,.rev_slider');
		for (var slider of sliders) {
			var jq = window.jQuery;
			var swiper = slider.swiper;
			var adapter = slider.matches('.rev_slider') ? 'revolution' : (slider.matches('.slick-slider') ? 'slick' : 'swiper');
			await check(slider, adapter, 'advance-one-slide-and-restore', 'active slide index changes', async function (item) {
				var read, next, restore, count, pause = function () {}, resume = function () {}, settled = function () { return true; };
				if (adapter === 'swiper' && swiper && !swiper.destroyed) {
					count = swiper.slides && swiper.slides.length;
                    settled = function () { return !swiper.animating; };
					read = function () { return Number(swiper.realIndex); };
					next = function () { swiper.slideNext(0); };
					restore = function (index) { if (swiper.params && swiper.params.loop && swiper.slideToLoop) { swiper.slideToLoop(index, 0); } else { swiper.slideTo(index, 0); } };
					if (swiper.autoplay && swiper.autoplay.running) { pause = function () { swiper.autoplay.stop(); }; resume = function () { swiper.autoplay.start(); }; }
					item.source = source(/swiper[^/]*\.m?js/i);
				} else if (adapter === 'slick' && jq && slider.slick && typeof jq(slider).slick === 'function') {
					var slick = slider.slick;
					count = slick.slideCount;
                    settled = function () { return !slick.animating; };
					read = function () { return Number(slick.currentSlide); };
					next = function () { jq(slider).slick('slickNext'); };
					restore = function (index) { jq(slider).slick('slickGoTo', index, true); };
					if (slick.options.autoplay && !slick.paused) { pause = function () { jq(slider).slick('slickPause'); }; resume = function () { jq(slider).slick('slickPlay'); }; }
					item.source = source(/slick[^/]*\.m?js/i);
				} else if (adapter === 'revolution' && jq && typeof jq(slider).revnext === 'function' && typeof jq(slider).revcurrentslide === 'function') {
					count = slider.querySelectorAll('li[data-index],rs-slide').length;
					read = function () { return Number(jq(slider).revcurrentslide()); };
					next = function () { jq(slider).revnext(); };
					restore = function (index) { if (typeof jq(slider).revshowslide === 'function') { jq(slider).revshowslide(index); } };
					item.source = source(/(?:jquery\.themepunch\.revolution|rbtools|rs6)[^/]*\.m?js/i);
				} else { item.reason = 'Slider markup recognized, but no initialized supported runtime API is available for a test.'; return; }
				if (count < 2) { item.reason = 'Slider has fewer than two slides.'; return; }
				if (!Number.isFinite(read())) { item.reason = 'The exposed slider API does not return a measurable slide index.'; return; }
				pause();
                await waitFor(settled, 2500);
				var before = read();
				item.before = String(before);
				try {
					next();
					var changed = await waitFor(function () { return Number.isFinite(read()) && read() !== before; }, 2500);
					item.after = String(read()); item.status = changed ? 'passed' : 'failed';
					if (!changed) { item.reason = 'Slider API did not advance its active index.'; }
				} finally {
                    await waitFor(settled, 2500);
                    restore(before);
                    if (!await waitFor(function () { return read() === before; }, 2500)) { item.status = 'failed'; item.reason = 'Slider did not return to its initial index.'; }
                    resume();
                }
			});
		}
		for (var form of document.querySelectorAll('form.variations_form')) {
			await check(form, 'woocommerce-variation', 'select-valid-variation-and-restore', 'variation_id equals the selected published in-stock variation and its result is visible', async function (item) {
				var jq = window.jQuery;
				var variations = jq && jq(form).data('product_variations');
				if (!Array.isArray(variations)) { item.reason = 'AJAX variation catalogue is not present; no combination was guessed.'; return; }
				var selects = Array.from(form.querySelectorAll('select[name^="attribute_"]'));
				var variation = variations.find(function (candidate) {
					return candidate.is_in_stock !== false && candidate.variation_is_active !== false && selects.length && selects.every(function (select) {
						var value = candidate.attributes[select.name];
						return Array.from(select.options).some(function (option) { return option.value && (!value || option.value === value); });
					});
				});
				if (!variation) { item.reason = 'No selectable in-stock variation in the supplied catalogue.'; return; }
				var original = selects.map(function (select) { return select.value; });
				item.before = JSON.stringify(original);
				item.action = 'select-variation-' + variation.variation_id;
				item.source = source(/add-to-cart-variation(?:\.min)?\.js/i);
				try {
					selects.forEach(function (select) {
						select.value = variation.attributes[select.name] || Array.from(select.options).find(function (option) { return !!option.value; }).value;
						jq(select).trigger('change');
					});
					var input = form.querySelector('input.variation_id');
					var ok = await waitFor(function () { return input && Number(input.value) === Number(variation.variation_id) && visible(form.querySelector('.single_variation_wrap')); }, 2500);
					item.after = input ? input.value : '';
					item.status = ok ? 'passed' : 'failed';
					if (!ok) { item.reason = 'Variation selection did not update the expected product state.'; }
				} finally { selects.forEach(function (select, index) { select.value = original[index]; jq(select).trigger('change'); }); }
			});
		}
		if (!results.length) { results.push({ id: 'page', adapter: 'unrecognized', status: 'unsupported', reason: 'No supported menu, slider or variation scenario was identified.', testScope: scope, viewport: viewport }); }
		return results;
	};
}(window));
