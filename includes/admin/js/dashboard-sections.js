/* UltraCache Admin - Dashboard section and summary-card UI */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before dashboard-sections.js.');
	}

	function createDashboardSections(context) {
		if (!context || typeof context !== 'object') {
			throw new Error('UltraCache dashboard sections require a context object.');
		}

		const {
			h,
			__,
			classNames,
			formatNumber,
			formatPercent,
			formatLooseTime,
			StatusPill,
			formatStatsNumber,
			useState,
			useEffect,
			useRef,
			RuntimeScanProgressDialog,
			apiRequest,
			triggerFileDownload,
			Button,
			ToggleRow,
            CommittedNumberInput,
		} = context;

    // The active scanner registers exact iframe objects, not a public URL flag.
    // No cookie values or raw stacks leave this request-local observer.
    function observeCookieDelivery(frame, mode) {
        const win = frame.contentWindow, doc = win.document;
        const writes = [], issued = new Set();
        const state = {mode, available: true, requestCount: 0, skippedCount: 0,
            completed: false, success: null, status: null, durationMs: null, reload: false,
            contextIsolation: 'shared-credentialless-page-store', writerObservationTruncated: false};
        let resolveReady;
        const ready = new Promise(resolve => { resolveReady = resolve; });
        const scriptPath = () => {
            const current = doc.currentScript?.src;
            if (current) { try { const u = new URL(current, win.location.href); return u.origin + u.pathname; } catch (_) {} }
            return null;
        };
        // Wrapping only this diagnostic document preserves native cookie
        // semantics. Earlier writes and HttpOnly issuers remain unobserved.
        try {
            let owner = doc, descriptor = null;
            while (owner && !descriptor) { descriptor = Object.getOwnPropertyDescriptor(owner, 'cookie'); owner = Object.getPrototypeOf(owner); }
            if (descriptor?.get && descriptor?.set) {
                Object.defineProperty(doc, 'cookie', {configurable: true,
                    get() { return descriptor.get.call(doc); },
                    set(value) {
                        descriptor.set.call(doc, value);
                        const text = String(value), equals = text.indexOf('='), name = equals > 0 ? text.slice(0, equals).trim() : '';
                        if (name && !/[\x00-\x20\x7f;,=]/.test(name)) {
                            if (writes.length < 200) { writes.push({name, script: scriptPath()}); }
                            else { state.writerObservationTruncated = true; }
                        }
                    }});
                state.writerObservation = 'document-cookie-setter';
            } else { state.writerObservation = 'unavailable'; }
        } catch (_) { state.writerObservation = 'unavailable'; }
        return {ready, control: {omit: mode === 'omitted',
            skipped() { ++state.skippedCount; state.completed = true; resolveReady(); },
            noWork() { state.available = false; state.completed = true; resolveReady(); },
            formOnly() { state.completed = true; state.formOnly = true; resolveReady(); },
            started() { ++state.requestCount; },
            finished(result) {
                state.completed = true; state.success = result.success === true; state.status = result.status;
                state.durationMs = Math.round(result.durationMs * 100) / 100; state.reload = result.reload === true;
                result.cookieNames.forEach(name => issued.add(name)); resolveReady();
            }},
            snapshot() { return {...state, issuedCookieNames: [...issued], browserWrites: writes.slice(),
                observedCookieNames: doc.cookie.split(';').map(value => value.slice(0, value.indexOf('=')).trim()).filter(Boolean)}; }};
    }

	function CookieScan({ onComplete, autoStart = false, embedded = false, anonymousOnly = false, onSettled, onProgress }) {
		const [loggedIn, setLoggedIn] = useState(!anonymousOnly);
		const startedAutomatically = useRef(false);
		const [busy, setBusy] = useState(false), [error, setError] = useState('');
		const [dialog, setDialog] = useState({ open: false, percent: 0, status: '' });
		const active = useRef(null);
		const update = patch => setDialog(current => ({ ...current, ...patch }));
		const cancel = async () => {
			const run = active.current;
			if (!run) { return; }
			run.cancelled = true;
			if (run.cancelLoading) { run.cancelLoading(); }
			if (run.frame) { run.frame.remove(); }
			try { if (run.id) { await apiRequest('cookie_scan_work', { operation: 'cancel', jobId: run.id }); } }
			catch (failure) { setError(failure.message || String(failure)); }
		};
		useEffect(() => () => {
			const run = active.current;
			if (run) {
				run.cancelled = true; if (run.cancelLoading) { run.cancelLoading(); } if (run.frame) { run.frame.remove(); }
				if (run.id) { apiRequest('cookie_scan_work', { operation: 'cancel', jobId: run.id }).catch(() => {}); }
			}
		}, []);
		const runScan = async () => {
			if (active.current) { return; }
			const contexts = loggedIn ? ['anonymous', 'logged-in'] : ['anonymous'];
			const run = { id: null, cancelled: false, frame: null, cancelLoading: null, frames: new WeakMap() }; active.current = run;
			const previousBridge = admin.cookieScanDelivery;
			const bridge = (frame, url) => {
                const selected = run.frames.get(frame);
                if (!selected || run.cancelled || new URL(url).href.split('#')[0] !== new URL(selected.url).href.split('#')[0]) { return null; }
                if (!selected.observer) { selected.observer = observeCookieDelivery(frame, selected.mode); }
                return selected.observer.control;
            };
            admin.cookieScanDelivery = bridge;
			setBusy(true); setError(''); update({ open: true, busy: true, percent: 0, target: null, status: __('Finding representative pages…', 'ultracache') });
			const check = () => { if (run.cancelled) { throw new Error('Cookie Scan cancelled. Completed evidence was retained.'); } };
			const work = async params => {
				check(); const result = await apiRequest('cookie_scan_work', { jobId: run.id, ...params }); check(); return result;
			};
			let index = 0, outcome = null;
			try {
				if (!window.isSecureContext || !('credentialless' in window.HTMLIFrameElement.prototype)) {
					throw new Error('Cookie Scan requires Chrome or Edge in a secure context for isolated anonymous browser frames.');
				}
				const started = await apiRequest('cookie_scan_work', { operation: 'start' });
				run.id = started.work.id;
				if (run.cancelled) { await apiRequest('cookie_scan_work', { operation: 'cancel', jobId: run.id }); check(); }
				const targets = started.work.targets;
				if (!targets.length) { throw new Error('No public pages were available for Cookie Scan.'); }
				for (const target of targets) {
					for (const context of contexts) {
						check(); const prefix = 't' + index++ + ':' + context;
						try {
						update({ percent: 100 * (index - 1) / (targets.length * contexts.length), target: { ...target, number: index, count: targets.length * contexts.length },
							status: __('Capturing repeated independent source renders…', 'ultracache') + ' · ' + context });
						// The empty anonymous request and the real current login session
						// are valid baselines; no cookie values are invented.
						for (let repeat = 1; repeat <= 2; repeat++) {
							await work({ operation: 'capture', url: target.url, context, sampleKey: prefix + ':baseline:' + repeat, cookies: {} });
						}
						for (const deliveryMode of context === 'anonymous' ? ['omitted', 'enabled'] : ['enabled']) {
                        const frame = document.createElement('iframe'); run.frame = frame;
                        const selectedFrame = {url: target.url, mode: deliveryMode, observer: null};
                        run.frames.set(frame, selectedFrame);
						frame.title = 'UltraCache Cookie Scan: ' + target.label + ' · ' + context;
						if (context === 'anonymous') { frame.credentialless = true; frame.setAttribute('credentialless', ''); }
						frame.style.cssText = 'position:fixed;left:-20000px;width:1280px;height:900px;opacity:0;pointer-events:none'; frame.tabIndex = -1;
						try {
							await new Promise((resolve, reject) => {
								const finish = failure => {
                                    run.cancelLoading = null;
									frame.onload = null; frame.onerror = null;
									if (failure) { reject(failure); } else { resolve(); }
								};
								run.cancelLoading = () => finish(new Error('Cookie Scan cancelled. Completed evidence was retained.'));
								frame.onload = () => finish();
								frame.onerror = () => finish(new Error('Cookie Scan browser page could not load.'));
								frame.src = target.url; document.body.appendChild(frame);
							});
                            check();
                            if (selectedFrame.observer) {
                                update({status: (deliveryMode === 'omitted' ? __('Observing without the extra cookie request', 'ultracache')
                                    : __('Measuring normal cookie delivery', 'ultracache')) + ' · ' + target.label});
                                await new Promise((resolve, reject) => {
                                    run.cancelLoading = resolve;
                                    selectedFrame.observer.ready.then(resolve, reject);
                                });
                                run.cancelLoading = null; check();
                            }
							const frameWindow = frame.contentWindow, doc = frameWindow.document;
							if (new URL(frameWindow.location.href).href.split('#')[0] !== new URL(target.url).href.split('#')[0]) {
								throw new Error('The browser navigated away from the selected URL. This page/context remains incomplete.');
							}
							const captureState = async (state, observationNote = '') => {
								check(); update({ status: __('Discovering browser and HTTP cookies, then comparing fresh sources…', 'ultracache') + ' · ' + state });
								const cookies = Object.create(null);
								doc.cookie.split(';').forEach(part => { const pos = part.indexOf('='); if (pos > 0) { cookies[part.slice(0, pos).trim()] = part.slice(pos + 1); } });
								await work({ operation: 'observe', url: target.url, context, sampleKey: prefix + ':' + deliveryMode + ':' + state + ':dom', cookies, observationNote,
                                    deliveryEvidence: selectedFrame.observer ? selectedFrame.observer.snapshot()
                                        : {mode: deliveryMode, available: false, requestCount: 0, skippedCount: 0, completed: false},
									html: '<!doctype html>\n' + doc.documentElement.outerHTML });
								const delivered = await frameWindow.fetch(target.url, { credentials: 'include', cache: 'no-store' });
								if (!delivered.ok || !/text\/html/i.test(delivered.headers.get('Content-Type') || '')) {
									throw new Error('The ordinary document response was not successful HTML.');
								}
								await work({ operation: 'observe', stage: 'delivered-html', url: target.url, context, cookies,
									sampleKey: prefix + ':' + deliveryMode + ':' + state + ':delivered',
									processingState: delivered.headers.get('X-UltraCache-Optimization') || 'not-exposed',
									html: await delivered.text() });
								const grant = await work({ operation: 'grant', url: target.url });
								for (let repeat = 1; repeat <= 2; repeat++) {
									check();
									const response = await frameWindow.fetch(grant.browserEndpoint, { method: 'POST', credentials: 'include', cache: 'no-store',
										headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ jobId: run.id, url: target.url, context,
										token: grant.browserToken, sampleKey: prefix + ':' + deliveryMode + ':' + state + ':source:' + repeat }) });
									const result = await response.json();
									if (!response.ok || !result.success) { throw new Error(result.message || 'Cookie Scan browser source capture failed.'); }
									check();
								}
							};
							await captureState('observed');
							if (target.role === 'variable-product') {
								const form = doc.querySelector('form.variations_form');
								let variations = null;
								try { variations = JSON.parse(form?.getAttribute('data-product_variations') || 'null'); } catch (_) { variations = null; }
								const variation = Array.isArray(variations) ? variations.find(item => item.variation_id && item.attributes && typeof item.attributes === 'object' && item.is_in_stock !== false
									&& item.variation_is_active !== false && item.variation_is_visible !== false) : null;
								const selects = form ? [...form.querySelectorAll('select[name^="attribute_"]')] : [];
								let confirmed = false;
								if (variation && selects.length && selects.every(select => [...select.options].some(option => !option.disabled
									&& option.value && (!variation.attributes[select.name] || variation.attributes[select.name] === option.value)))) {
                                    confirmed = await new Promise(resolve => {
                                        let selecting = true, reset = false, settled = false;
                                        const jqueryForm = frameWindow.jQuery?.(form);
                                        const inspect = () => {
                                            const matched = String(form.querySelector('input[name="variation_id"]')?.value || '') === String(variation.variation_id);
                                            if (!selecting && (matched || reset)) { finish(matched); }
                                        };
                                        const unavailable = () => { reset = true; inspect(); };
                                        const found = () => { reset = false; inspect(); };
                                        const observer = new frameWindow.MutationObserver(inspect);
                                        const finish = matched => {
                                            if (settled) { return; } settled = true;
                                            observer.disconnect(); form.removeEventListener('change', inspect);
                                            jqueryForm?.off('found_variation.ultracacheCookieScan', found);
                                            jqueryForm?.off('reset_data.ultracacheCookieScan', unavailable);
                                            run.cancelLoading = null; resolve(matched);
                                        };
                                        observer.observe(form, {subtree: true, childList: true, attributes: true});
                                        form.addEventListener('change', inspect);
                                        jqueryForm?.on('found_variation.ultracacheCookieScan', found);
                                        jqueryForm?.on('reset_data.ultracacheCookieScan', unavailable);
                                        run.cancelLoading = () => finish(false);
                                        selects.forEach(select => {
                                            const option = [...select.options].find(option => !option.disabled && option.value
                                                && (!variation.attributes[select.name] || variation.attributes[select.name] === option.value));
                                            select.value = option.value;
                                        });
                                        selects.forEach(select => {
                                            select.dispatchEvent(new frameWindow.Event('change', { bubbles: true }));
                                        });
                                        selecting = false; inspect();
                                    });
                                    check();
								}
								if (confirmed) { await captureState('variation-confirmed', 'WooCommerce resolved an available variation from its actual frontend data.'); }
								else { await work({ operation: 'observe', url: target.url, context, sampleKey: prefix + ':' + deliveryMode + ':variation-unconfirmed', cookies: {},
									html: '<!doctype html>\n' + doc.documentElement.outerHTML,
									observationNote: 'No available variation transition was confirmed. Dynamic or missing variation data requires an interactive review; no combination was invented.' }); }
							}
						} finally { run.frames.delete(frame); frame.remove(); run.frame = null; }
                        }
						await work({ operation: 'analyse', url: target.url, context });
						} catch (failure) {
							check();
							await work({ operation: 'fail', url: target.url, context, sampleKey: prefix + ':incomplete', observationNote: failure.message || String(failure) });
						}
					}
				}
				const complete = await work({ operation: 'finish' });
				outcome = {status: complete.work.failures.length ? 'warning' : 'complete', jobId: run.id,
                    failures: complete.work.failures.length, message: __('Cookie findings are ready in Cookie Decisions.', 'ultracache')};
				update({ status: __('Cookie Scan complete. Findings are ready.', 'ultracache')
					+ (complete.work.failures.length ? ' ' + complete.work.failures.length + ' page/session checks could not finish.' : ''), percent: 100 });
				if (typeof onComplete === 'function') { await onComplete(); }
				update({ open: false });
			} catch (failure) {
				outcome = {status: 'warning', jobId: run.id, message: failure.message || String(failure)};
				setError(failure.message || String(failure)); update({ status: failure.message || String(failure) });
				if (!run.cancelled) { await cancel(); }
				if (typeof onComplete === 'function') {
					try { await onComplete(); } catch (refreshFailure) {
						setError((failure.message || String(failure)) + ' Findings refresh: ' + (refreshFailure.message || String(refreshFailure)));
					}
				}
			} finally {
                if (admin.cookieScanDelivery === bridge) {
                    if (previousBridge === undefined) { delete admin.cookieScanDelivery; } else { admin.cookieScanDelivery = previousBridge; }
                }
                active.current = null; setBusy(false); update({ busy: false });
                if (typeof onSettled === 'function') { onSettled(outcome || {status: 'warning', message: __('Cookie analysis was cancelled.', 'ultracache')}); }
            }
		};
		useEffect(() => { if (autoStart && !startedAutomatically.current) { startedAutomatically.current = true; runScan(); } }, [autoStart]);
        useEffect(() => { if (typeof onProgress === 'function' && dialog.status) { onProgress(dialog.status, dialog.percent); } }, [dialog.status, dialog.percent]);
		const progressDialog = h(RuntimeScanProgressDialog, { key: 'dialog', ...dialog, onCancel: cancel, onClose: () => update({ open: false }),
			scanTitle: __('Cookie Scan', 'ultracache'), scanEyebrow: __('Cookie Decisions', 'ultracache'),
			scanDescription: __('Checking representative pages automatically.', 'ultracache') });
        if (embedded) { return h('section', {className: 'uc-cookie-scan', 'aria-label': __('Cookie Decisions analysis', 'ultracache')}, progressDialog); }
		return h('section', { className: 'uc-cookie-scan' }, [
			error ? h('p', { key: 'error', role: 'alert', className: 'uc-warning-box' }, error) : null,
			h('div', { key: 'start', className: 'flex flex-wrap items-center gap-3' }, [
				h(Button, { key: 'run', disabled: busy, variant: 'primary', onClick: runScan }, __('Start Cookie Scan', 'ultracache')),
				h(ToggleRow, { key: 'login', label: __('Include current logged-in session', 'ultracache'), checked: loggedIn, disabled: busy, onChange: setLoggedIn }),
			]),
			progressDialog,
		]);
	}

    // Two ordinary anonymous navigations are requested explicitly from a finding.
    // This observer never changes frontend markup, delivery settings or cookies.
    async function observePartDeliveryVisit({host, url, component, mode, run}) {
        const digest = async value => [...new Uint8Array(await window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(value)))].map(byte => byte.toString(16).padStart(2, '0')).join('');
        const row = {visible: document.visibilityState === 'visible', complete: false, partInserted: false,
            environment: '', contentHash: '', publicContext: '', errorCount: 0, fragmentErrors: 0, fragmentRequests: 0,
            ttfbMs: null, responseMs: null, fcpMs: null, lcpMs: null, cls: null, partReadyMs: null, readyMs: null, cacheHit: false, error: ''};
        const frame = document.createElement('iframe'); run.frame = frame;
        frame.title = 'Anonymous delivery measurement'; frame.credentialless = true;
        frame.setAttribute('credentialless', ''); frame.setAttribute('sandbox', 'allow-same-origin allow-scripts allow-forms');
        frame.style.cssText = 'width:1280px;height:900px;border:0;transform-origin:top left;pointer-events:none';
        frame.style.transform = 'scale(' + Math.min(1, host.clientWidth / 1280) + ')';
        const observers = [], cleanups = [];
        const visibility = () => { if (document.visibilityState !== 'visible') { row.visible = false; } };
        document.addEventListener('visibilitychange', visibility);
        try {
            run.onProgress?.('Waiting for the page to finish loading…');
            await new Promise((resolve, reject) => {
                const finish = error => { frame.onload = null; frame.onerror = null; run.cancelLoading = null; error ? reject(error) : resolve(); };
                run.cancelLoading = () => finish(new Error('cancelled'));
                frame.onload = () => finish(); frame.onerror = () => finish(new Error('load-failed'));
                frame.src = url; host.appendChild(frame);
            });
            if (run.cancelled) { throw new Error('cancelled'); }
            const win = frame.contentWindow, doc = win.document;
            if (new URL(win.location.href).href !== new URL(url).href) { throw new Error('redirected'); }
            const performance = win.performance, nav = performance.getEntriesByType('navigation')[0];
            if (!nav || win.credentialless !== true) { throw new Error('unavailable'); }
            if (nav.responseStatus >= 400) { row.errorCount++; }
            const selectedPlacement = [...doc.querySelectorAll('script[data-ultracache-fragment-delivery="1"]')].some(node => {
                try { return Object.values(JSON.parse(node.textContent).placements || {}).some(placement => placement.component === component); } catch (_) { return false; }
            });
            if ((mode === 'ajax') !== selectedPlacement) { throw new Error('delivery-mismatch'); }
            if (mode === 'esi' && [...doc.getElementsByTagName('*')].some(node => node.tagName.toLowerCase() === 'esi:include')) { throw new Error('delivery-mismatch'); }
            row.ttfbMs = nav.responseStart; row.responseMs = nav.responseEnd;
            row.cacheHit = (nav.serverTiming || []).some(entry => entry.name === 'uc-part-hit' && entry.description === mode);
            row.publicContext = (nav.serverTiming || []).find(entry => entry.name === 'uc-part-context')?.description || '';
            const error = () => { row.errorCount++; };
            win.addEventListener('error', error, true); win.addEventListener('unhandledrejection', error);
            cleanups.push(() => { win.removeEventListener('error', error, true); win.removeEventListener('unhandledrejection', error); });
            let sessionStart = 0, sessionEnd = 0, sessionValue = 0;
            const observe = (type, callback) => {
                if (!win.PerformanceObserver?.supportedEntryTypes?.includes(type)) { return false; }
                const observer = new win.PerformanceObserver(list => list.getEntries().forEach(callback));
                observer.observe({type, buffered: true}); observers.push({observer, callback}); return true;
            };
            observe('largest-contentful-paint', entry => { row.lcpMs = entry.startTime; });
            if (observe('layout-shift', entry => {
                if (entry.hadRecentInput) { return; }
                if (entry.startTime - sessionEnd > 1000 || entry.startTime - sessionStart > 5000) { sessionStart = entry.startTime; sessionValue = 0; }
                sessionEnd = entry.startTime; sessionValue += entry.value; row.cls = Math.max(row.cls || 0, sessionValue);
            })) { row.cls = 0; }
            if (mode === 'ajax') {
                await new Promise((resolve, reject) => {
                    let settled = false;
                    const finish = failure => {
                        if (settled) { return; } settled = true; run.cancelLoading = null;
                        failure ? reject(new Error(failure)) : resolve();
                    };
                    const inspect = () => {
                        if (run.cancelled) { finish('cancelled'); return; }
                        const state = win.ultracacheFragments?.state?.(component);
                        if (state?.failed) { finish('fragment-failed'); return; }
                        if (state?.count > 0 && state.pending === 0 && typeof state.readyMs === 'number') {
                            row.partInserted = true; row.partReadyMs = state.readyMs; finish(); return;
                        }
                        run.onProgress?.(state?.count ? 'Waiting for the Ajax part to finish loading…' : 'Waiting for the fragment loader…');
                    };
                    doc.addEventListener('ultracache:fragments-ready', inspect);
                    doc.addEventListener('ultracache:fragments-state', inspect);
                    cleanups.push(() => { doc.removeEventListener('ultracache:fragments-ready', inspect); doc.removeEventListener('ultracache:fragments-state', inspect); });
                    run.cancelLoading = () => finish('cancelled'); inspect();
                });
            }
            if (run.cancelled) { throw new Error('cancelled'); }
            observers.forEach(({observer, callback}) => observer.takeRecords().forEach(callback));
            row.fcpMs = performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null;
            row.fragmentErrors = doc.querySelectorAll('[data-ultracache-fragment-error]').length;
            row.fragmentRequests = performance.getEntriesByType('resource').filter(entry => {
                const search = new URL(entry.name, url).searchParams;
                return search.has('ultracache_esi') || search.has('ultracache_fragment_delivery');
            }).length;
            row.environment = await digest(JSON.stringify({agent: win.navigator.userAgent, width: win.innerWidth, height: win.innerHeight,
                dpr: win.devicePixelRatio, language: win.navigator.language}));
            // Retain a digest, never page text, cookie values or signed request URLs.
            row.contentHash = await digest((doc.body?.innerText || '').replace(/\s+/g, ' ').trim());
            row.readyMs = mode === 'ajax' && !row.partInserted ? null : Math.max(nav.loadEventEnd || nav.responseEnd, row.partReadyMs || 0);
            row.complete = true;
        } catch (error) {
            row.error = ['cancelled', 'load-failed', 'redirected', 'unavailable', 'delivery-mismatch', 'fragment-failed'].includes(error.message) ? error.message : 'capture-failed';
        } finally {
            run.cancelLoading = null;
            observers.forEach(({observer}) => observer.disconnect()); cleanups.forEach(cleanup => cleanup());
            document.removeEventListener('visibilitychange', visibility); frame.remove(); run.frame = null;
        }
        return row;
    }
    /** Compare whole-page settings through the same owner-scoped preview claim. */
    async function observeFrontendVisit({host, measurement, run, viewport}) {
        const {observeScriptRelease, observeStylesheetCompletion, observeFontCompletion, waitForScanStage: wait} = admin.get('criticalCss');
        const digest = async value => [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value)))].map(byte => byte.toString(16).padStart(2, '0')).join('');
        const row = {visible: document.visibilityState === 'visible', complete: false, partInserted: false,
            environment: '', contentHash: '', layoutHash: '', publicContext: '', errorCount: 0, fragmentErrors: 0, fragmentRequests: 0,
            ttfbMs: null, responseMs: null, fcpMs: null, lcpMs: null, cls: null, partReadyMs: null, readyMs: null,
            encodedBytes: null, blockingMs: null, cacheHit: false, error: ''};
        const signal = run.controller.signal, frame = document.createElement('iframe'); run.frame = frame;
        frame.title = 'Anonymous frontend comparison'; frame.credentialless = true; frame.setAttribute('credentialless', '');
        frame.setAttribute('sandbox', 'allow-same-origin allow-scripts allow-forms');
        frame.style.cssText = 'border:0;pointer-events:none;transform-origin:top left;max-width:none;';
        frame.width = viewport.width; frame.height = viewport.height;
        // Fit the complete diagnostic viewport inside the admin viewer. Scaling
        // its outer box does not change the document's media-query viewport.
        const scale = Math.min(1, host.clientWidth / viewport.width, window.innerHeight * 0.6 / viewport.height);
        frame.style.transform = 'scale(' + scale + ')';
        host.style.height = (viewport.height * scale) + 'px'; host.style.overflow = 'hidden';
        const visibility = () => { if (document.visibilityState !== 'visible') row.visible = false; };
        document.addEventListener('visibilitychange', visibility);
        let stage = 'page-load';
        try {
            await wait(new Promise((resolve, reject) => {
                frame.onload = () => resolve(); frame.onerror = () => reject(new Error('load-failed'));
                frame.src = measurement.previewUrl; host.appendChild(frame); host.scrollIntoView({block: 'start'});
            }), signal);
            const win = frame.contentWindow, doc = win.document;
            if (win.location.href !== measurement.previewUrl) throw new Error('redirected');
            if (win.credentialless !== true) throw new Error('unavailable');
            if (measurement.stagedCriticalId && doc.querySelector('meta[name="ultracache-critical-comparison"]')?.content !== measurement.stagedCriticalId) {
                throw new Error('unavailable');
            }
            stage = 'page-observer';
            const observer = win[Symbol.for('ultracache.frontendObservation')];
            if (!observer) throw new Error('The frontend observation script did not initialize in the comparison page.');
            stage = 'script-release';
            const released = await observeScriptRelease(doc, signal, run.onProgress);
            if (released === 'interaction-pending') throw new Error('The comparison page requires interaction before its delayed scripts can finish.');
            stage = 'stylesheets';
            const completed = await observeStylesheetCompletion(doc, signal, run.onProgress);
            if (completed.continuing) throw new Error('Stylesheets are still pending in the comparison page.');
            stage = 'fonts';
            await observeFontCompletion(doc, signal, run.onProgress);
            const visible = node => { const r = node.getBoundingClientRect(), s = win.getComputedStyle(node);
                return r.width > 0 && r.height > 0 && r.bottom > 0 && r.right > 0 && r.top < win.innerHeight && r.left < win.innerWidth
                    && s.visibility === 'visible' && s.display !== 'none'; };
            stage = 'visible-images';
            await wait(Promise.all([...doc.images].filter(visible).map(image => image.decode())), signal);
            await wait(new Promise(resolve => win.requestAnimationFrame(resolve)), signal);
            stage = 'layout-measurement';
            const nav = win.performance.getEntriesByType('navigation')[0], metrics = observer.metrics(), nativeReady = win.performance.now();
            row.cacheHit = (nav.serverTiming || []).some(entry => entry.name === 'uc-part-hit' && entry.description === measurement.mode);
            row.publicContext = (nav.serverTiming || []).find(entry => entry.name === 'uc-part-context')?.description || '';
            row.environment = await digest(JSON.stringify({ua: win.navigator.userAgent, width: win.innerWidth, height: win.innerHeight,
                dpr: win.devicePixelRatio, language: win.navigator.language, previewScale: scale,
                viewerWidth: window.innerWidth, viewerHeight: window.innerHeight}));
            row.contentHash = await digest((doc.body?.innerText || '').replace(/\s+/g, ' ').trim());
            row.layoutHash = await digest(JSON.stringify([...doc.querySelectorAll('body *')].filter(visible).map(node => {
                const r = node.getBoundingClientRect(), s = win.getComputedStyle(node);
                return [node.tagName, ...['x', 'y', 'width', 'height'].map(key => Math.round(r[key] * 100) / 100),
                    s.display, s.color, s.backgroundColor, s.fontFamily, s.fontSize, s.fontWeight, s.lineHeight,
                    s.padding, s.margin, s.border, s.opacity, s.backgroundImage, s.borderImageSource,
                    node.localName === 'img' ? node.currentSrc : '',
                    ...['::before', '::after'].map(pseudo => { const style = win.getComputedStyle(node, pseudo);
                        return [style.content, style.display, style.fontFamily, style.color, style.backgroundImage]; })];
            })));
            Object.assign(row, metrics, {errorCount: metrics.errorCount + metrics.resourceErrors + (nav.responseStatus >= 400 ? 1 : 0),
                ttfbMs: nav.responseStart, responseMs: nav.responseEnd, readyMs: nativeReady,
                encodedBytes: nav.encodedBodySize + win.performance.getEntriesByType('resource').reduce((sum, entry) => sum + (entry.encodedBodySize || 0), 0),
                fragmentErrors: doc.querySelectorAll('[data-ultracache-fragment-error]').length, complete: true});
        } catch (error) {
            row.error = signal.aborted ? 'cancelled' : ['load-failed', 'redirected', 'unavailable'].includes(error.message) ? error.message : 'capture-failed';
            row.failureStage = stage;
            row.failureReason = String(error.message || error);
        } finally {
            document.removeEventListener('visibilitychange', visibility); frame.onload = null; frame.onerror = null;
            frame.remove(); run.frame = null; host.style.height = '';
        }
        return row;
    }

    function FrontendOptimization({jobId, settings = {}, autoStart = false, embedded = false, onProgress,
        onSettled, onSettingsChanged = () => {}, onBeforeCompare = () => {}, onBusyChange = () => {}}) {
        const run = useRef(null), host = useRef(null), started = useRef(false);
        const [busy, setBusy] = useState(false), [message, setMessage] = useState(''), [state, setState] = useState(null);
        const update = text => { setMessage(text); onProgress?.(text); };
        const request = (params, signal) => apiRequest('part_scan_work', {jobId, ...params}, signal ? {signal} : {});
        const cancel = () => { const current = run.current; if (!current) return;
            current.controller.abort(); current.frame?.remove();
            if (current.claim) request({operation: 'optimize-cancel', measurementId: current.claim}).catch(() => {});
        };
        useEffect(() => () => cancel(), []);
        useEffect(() => { let active = true;
            apiRequest('part_scan_read', {jobId}).then(result => { if (active && !run.current) setState(result.work?.frontendOptimization); }).catch(() => {});
            return () => { active = false; };
        }, [jobId]);
        const compare = async () => {
            if (run.current || !jobId) return;
            const current = {controller: new AbortController(), claim: '', frame: null, onProgress: update};
            run.current = current; setBusy(true);
            const signal = current.controller.signal;
            let outcome = {status: 'warning', jobId, message: 'Current settings retained.'}, browserStage = '';
            try {
                await onBeforeCompare();
                onBusyChange(true);
                let existing = (await apiRequest('part_scan_read', {jobId}, {signal})).work;
                if (existing.measurementPending?.kind === 'frontend' && existing.measurementPending.phase === 'applying') {
                    update('Reading the completed settings operation…');
                    const recovered=await request({operation: 'optimize-recover'}, signal); await onSettingsChanged(recovered.settingKeys);
                    existing = (await apiRequest('part_scan_read', {jobId}, {signal})).work;
                }
                if (existing.measurementPending) throw new Error('Finish or cancel the active browser comparison first.');
                const url = existing.targets?.find(target => target.role === 'frontpage')?.url || existing.targets?.[0]?.url;
                if (!url) throw new Error('No analyzed public page is available. Run the parts scan first.');
                const viewport = {width: Number(settings.criticalCssViewportWidth) || 1350, height: Number(settings.criticalCssViewportHeight) || 940};
                let profiles = ['baseline'], tested = new Set(), result, appliedCount = 0;
                while (profiles.length) {
                    const profile = profiles.shift(); if (tested.has(profile)) continue; tested.add(profile);
                    const started = await request({operation: 'optimize-start', optimizationProfile: profile, url}, signal);
                    let measurement = started.measurement; current.claim = measurement.id;
                    if(started.profiles[profile].generateCritical){
                        browserStage='critical-capture';update('Capturing a new Critical CSS draft for this comparison…');
                        result=await admin.get('criticalCss').generateCandidate(settings,signal,update,
                            {comparisonJobId:jobId,comparisonMeasurementId:measurement.id});
                        browserStage='';setState(result.tuning);
                        if(!result.measurement){current.claim='';continue;}
                        measurement=result.measurement;
                    }
                    update('Preparing ' + started.profiles[profile].label + '…');
                    await request({operation: 'optimize-prepare', measurementId: measurement.id}, signal);
                    const visits = [];
                    for (let visit = 1; visit <= 2; visit++) {
                        update(started.profiles[profile].label + ': visit ' + visit + ' of 2.');
                        visits.push(await observeFrontendVisit({host: host.current, measurement, run: current, viewport}));
                        if (signal.aborted) throw new Error('Comparison cancelled.');
                    }
                    result = await request({operation: 'optimize-save', measurementId: measurement.id, visits}, signal);
                    current.claim = ''; setState(result.tuning);
                    if (profile === 'baseline') {
                        if (visits.some(visit => !visit.visible || !visit.complete || !visit.cacheHit || visit.errorCount || visit.fragmentErrors || visit.error)) {
                            const failure = visits.find(visit => visit.error || !visit.complete);
                            throw new Error('The baseline did not complete two visible, error-free cache HIT visits. Current settings retained.'
                                + (failure ? ' ' + String(failure.failureStage || 'browser-visit') + ': ' + String(failure.failureReason || failure.error || 'Visit incomplete.') : ''));
                        }
                        profiles = Object.keys(result.profiles).filter(key => key !== 'baseline');
                    } else if (result.tuning.comparisons?.[profile]?.winner === profile) {
                        current.claim = measurement.id;
                        result = await request({operation: 'optimize-apply', optimizationProfile: profile, measurementId: measurement.id}, signal);
                        current.claim = ''; setState(result.tuning); appliedCount++; await onSettingsChanged(result.settingKeys);
                        profiles = Object.keys(result.profiles).filter(key => !tested.has(key));
                    }
                }
                const gaps=Object.values(result?.tuning.comparisons||{}).filter(item=>item.status==='unavailable').map(item=>item.reason);
                outcome = {status: 'complete', jobId, message: (appliedCount ? appliedCount + ' measured improvement(s) saved.' : 'No clear improvement. Current settings retained.')
                    + (gaps.length?' '+gaps.join(' '):'')};
            } catch (error) {
                if(browserStage&&!signal.aborted){try{admin.get('core').reportNonFatalAdminError('frontendComparison.'+browserStage,error,{severity:'error'});}catch(_){} }
                outcome.message = signal.aborted ? 'Comparison cancelled. Previously verified settings retained.' : String(error.message || error);
                if (current.claim) { try { await request({operation: 'optimize-cancel', measurementId: current.claim}); } catch (_) {} }
            } finally { run.current = null; setBusy(false); onBusyChange(false); update(outcome.message); onSettled?.(outcome); }
        };
        const rollback = async () => {
            const current = {controller: new AbortController(), claim: crypto.randomUUID().replaceAll('-', '')};
            run.current = current; setBusy(true); onBusyChange(true);
            try { const result = await request({operation: 'optimize-rollback', measurementId: current.claim}, current.controller.signal);
                setState(result.tuning); update(result.tuning.message); await onSettingsChanged(result.settingKeys); }
            catch (error) { update(current.controller.signal.aborted ? 'Restoration cancelled. Read the current settings before continuing.' : String(error.message || error)); }
            finally { run.current = null; setBusy(false); onBusyChange(false); }
        };
        useEffect(() => { if (autoStart && !started.current) { started.current = true; compare(); } }, [autoStart]);
        const ms = value => typeof value === 'number' ? value.toFixed(1) + ' ms' : '—';
        const labels={'baseline':'Current settings','css-minification':'CSS minification','native-css':'Native CSS delivery',
            'critical-async':'Fresh Critical CSS and async remainder','main-thread-relief':'Main Thread Relief'};
        return h('section', {className: 'uc-frontend-optimization', 'aria-label': 'Compare frontend settings'}, [
            !embedded ? h('p', {key: 'help'}, 'Compare CSS delivery, minification and Main Thread Relief with two anonymous browser visits per option. Save only measured improvements with matching visible content and layout. Your JavaScript release and cookie choices stay selected.') : null,
            h('p', {key: 'viewport'}, 'Comparison viewport: ' + (Number(settings.criticalCssViewportWidth) || 1350) + ' × ' + (Number(settings.criticalCssViewportHeight) || 940) + '.'),
            !embedded ? h(Button, {key: 'start', disabled: busy || !jobId, onClick: compare}, 'Compare and optimize frontend') : null,
            busy ? h(Button, {key: 'cancel', onClick: cancel}, 'Cancel comparison') : null,
            !busy && state?.canRollback ? h(Button, {key: 'restore', onClick: rollback}, 'Restore previous settings') : null,
            h('p', {key: 'status', role: 'status'}, message),
            state?.cycles ? h('table', {key: 'results', className: 'widefat'}, [
                h('thead', {key: 'head'}, h('tr', {}, ['Option', 'LCP 1', 'LCP 2', 'Result'].map(text => h('th', {key: text}, text)))),
                h('tbody', {key: 'body'}, [...new Set([...Object.keys(state.cycles),...Object.keys(state.comparisons||{})])].map(profile => h('tr', {key: profile}, [
                    h('td', {key: 'profile'}, labels[profile]||profile), h('td', {key: 'one'}, ms(state.cycles[profile]?.visits?.[0]?.lcpMs)),
                    h('td', {key: 'two'}, ms(state.cycles[profile]?.visits?.[1]?.lcpMs)), h('td', {key: 'result'}, state.comparisons?.[profile]?.reason || 'Current settings')]))),
            ]) : null,
            h('div', {key: 'preview', ref: host, 'aria-label': 'Anonymous comparison viewport'}),
        ]);
    }

	// Presentation only: retain the original comparison and policy authority.
    function PartScan({ components: available = [], settings = {}, onSetting = () => {}, disabled = false,
        autoStart = false, embedded = false, onSettled, onProgress, onBeforeCompare, onSettingsChanged, onBusyChange }) {
        const startedAutomatically = useRef(false);
        const [work, setWork] = useState(null), [busy, setBusy] = useState(false), [error, setError] = useState('');
        const [dialog, setDialog] = useState({open: false, busy: false, percent: 0, status: ''});
        const [review, setReview] = useState(null), run = useRef(null), reviewRequest = useRef(0);
        const [mode, setMode] = useState('quick'), [includeSession, setIncludeSession] = useState(false), [extraUrls, setExtraUrls] = useState('');
        const [expanded, setExpanded] = useState({}), [showUnobserved, setShowUnobserved] = useState(false);
        const [measurementUrls, setMeasurementUrls] = useState({});
        const [measurementFailures, setMeasurementFailures] = useState({});
        const [alsoCompareBrowsers, setAlsoCompareBrowsers] = useState(false);
        const accept = value => setWork(value);
        useEffect(() => {
            const controller = new AbortController();
            apiRequest('part_scan_read', {}, {signal: controller.signal}).then(result => { if (!run.current) { accept(result.work); } })
                .catch(failure => { if (!controller.signal.aborted) { setError(failure.message || String(failure)); } });
            return () => controller.abort();
        }, []);
        useEffect(() => () => {
            const current = run.current;
            if (!current?.controller) { return; }
            current.cancelled = true; current.controller?.abort(); current.cancelLoading?.(); current.frame?.remove();
            if (current.measurementId) { apiRequest('part_scan_work', {operation: 'measure-cancel', jobId: current.id, measurementId: current.measurementId}).catch(() => {}); }
        }, []);
        const cancel = async () => {
            const current = run.current; if (!current) { return; }
            const measurementId = current.measurementId; current.cancelled = true;
            current.controller?.abort(); current.cancelLoading?.();
            try { if (current.id) { accept((await apiRequest('part_scan_work', {operation: measurementId ? 'measure-cancel' : 'cancel',
                jobId: current.id, measurementId})).work); } }
            catch (failure) { setError(failure.message || String(failure)); }
        };
        const browserMeasurementSupported = () => window.isSecureContext && window.crypto?.subtle
            && 'credentialless' in window.HTMLIFrameElement.prototype;
        const measure = async (component, url, batch = null) => {
            if (run.current && run.current !== batch?.current) { return; }
            if (!browserMeasurementSupported()) {
                setError(__('Browser measurement requires Chrome or Edge in a secure context.', 'ultracache')); return;
            }
            const current = batch?.current || {id: work.id, cancelled: false, startedAt: Date.now(), controller: new AbortController()};
            current.controller ||= new AbortController(); run.current = current; setBusy(true); setError('');
            current.onProgress = message => setDialog(state => ({...state, status: (current.visitLabel || '') + ' · ' + __(message, 'ultracache')}));
            const targets = batch?.targets || [{component, url}];
            setMeasurementFailures(values => ({...values, ...Object.fromEntries(targets.map(target => [target.component.id, {}]))}));
            const hostReady = new Promise(resolve => { current.resolveHost = resolve; });
            setDialog({open: true, busy: true, percent: 0, measurement: true, status: __('Preparing delivery comparison…', 'ultracache'),
                scanContent: h('div', {ref: node => { if (node) { current.resolveHost(node); } },
                    style: {height: '360px', overflow: 'hidden', border: '1px solid #dcdcde'}, 'aria-label': __('Anonymous measurement preview', 'ultracache')})});
            try {
                const host = await hostReady;
                const refreshed = await apiRequest('part_scan_read', {jobId: current.id}, {signal: current.controller.signal}); accept(refreshed.work);
                if (refreshed.work.measurementPending) {
                    await apiRequest('part_scan_work', {operation: 'measure-cancel', jobId: current.id, measurementId: refreshed.work.measurementPending.id}, {signal: current.controller.signal});
                }
                const comparisons = targets.flatMap(target => ['native', 'ajax', 'esi'].filter(mode => (target.component.modes || []).includes(mode)
                    && refreshed.work.deliveryProposals?.[target.component.id]?.availability?.[mode]?.available !== false)
                    .map(deliveryMode => ({...target, deliveryMode})));
                let completed = 0, failures = 0;
                for (const {component, url, deliveryMode} of comparisons) {
                    if (current.cancelled) { break; }
                    current.saved = false;
                    setDialog(state => ({...state, target: {url, label: component.label, number: completed + 1, count: comparisons.length * 2},
                        status: component.label + ' · ' + __('Preparing cache for', 'ultracache') + ' ' + deliveryMode + '…'}));
                    try {
                        const prepared = await apiRequest('part_scan_work', {operation: 'measure-start', jobId: current.id, component: component.id, url, deliveryMode}, {signal: current.controller.signal});
                        const measurement = prepared.detail.measurement; current.measurementId = measurement.id; accept(prepared.work);
                        await apiRequest('part_scan_work', {operation: 'measure-prepare', jobId: current.id, measurementId: measurement.id}, {signal: current.controller.signal});
                        // HTTP preparation fills only this isolated comparison URL, not a browser visit.
                        // Fetch the prepared publication before the two timed document navigations.
                        const primed = await fetch(measurement.previewUrl, {credentials: 'omit', signal: current.controller.signal});
                        if (!primed.ok) { throw new Error(__('The comparison page could not be loaded.', 'ultracache')); }
                        await primed.arrayBuffer();
                        const visits = [];
                        for (let index = 0; index < 2 && !current.cancelled; index++) {
                            current.visitLabel = component.label + ' · ' + ({native: 'Native', ajax: 'Ajax + ESI', esi: 'ESI'}[deliveryMode]) + ' · ' + __('Visit', 'ultracache') + ' ' + (index + 1) + '/2';
                            setDialog(state => ({...state, percent: completed * 100 / (comparisons.length * 2),
                                target: {url: measurement.url, label: component.label, number: completed + 1, count: comparisons.length * 2},
                                timing: {startedAt: current.startedAt, stepStartedAt: Date.now(), completed, total: comparisons.length * 2, estimateMs: null},
                                status: current.visitLabel}));
                            visits.push(await observePartDeliveryVisit({host, url: measurement.previewUrl, component: component.id, mode: deliveryMode, run: current}));
                            completed++;
                        }
                        if (!current.cancelled) {
                            const saved = await apiRequest('part_scan_work', {operation: 'measure-save', jobId: current.id, measurementId: measurement.id, visits}, {signal: current.controller.signal});
                            current.saved = true; accept(saved.work);
                            if (visits.some(visit => visit.error || !visit.complete || !visit.cacheHit
                                || (deliveryMode === 'ajax' && !visit.partInserted))) { failures++; }
                        }
                    } catch (failure) {
                        if (current.cancelled) { break; }
                        failures++;
                        setMeasurementFailures(values => ({...values, [component.id]: {...values[component.id],
                            [deliveryMode]: failure.rest?.message || failure.message || String(failure)}}));
                    } finally {
                        if (current.measurementId && !current.saved && !current.cancelled) {
                            await apiRequest('part_scan_work', {operation: 'measure-cancel', jobId: current.id, measurementId: current.measurementId});
                        }
                        current.measurementId = null;
                    }
                }
                setDialog(state => ({...state, busy: false, percent: current.cancelled ? state.percent : 100, scanContent: null,
                    timing: state.timing ? {...state.timing, completed, total: comparisons.length * 2} : null,
                    status: current.cancelled ? __('Measurement cancelled.', 'ultracache') : failures
                        ? __('Some modes could not be measured. See the table below.', 'ultracache') : __('Comparison complete.', 'ultracache')}));
            } catch (failure) {
                if (!current.cancelled) { setError(failure.message || String(failure)); }
                setDialog(state => ({...state, busy: false, scanContent: null, status: current.cancelled
                    ? __('Measurement cancelled.', 'ultracache') : failure.message || String(failure)}));
            } finally {
                if (current.measurementId && !current.saved && !current.cancelled) {
                    try { await apiRequest('part_scan_work', {operation: 'measure-cancel', jobId: current.id, measurementId: current.measurementId}); } catch (_) {}
                }
                run.current = null; setBusy(false);
            }
        };
        const start = async resume => {
            if (run.current) { return; }
            if (alsoCompareBrowsers && !browserMeasurementSupported()) {
                setError(__('Browser measurement requires Chrome or Edge in a secure context.', 'ultracache')); return;
            }
            const current = {id: resume ? work?.id : null, cancelled: false, startedAt: Date.now(), samples: []}; run.current = current;
            setBusy(true); setError(''); setDialog({open: true, busy: true, percent: 0, status: __('Planning natural part observations…', 'ultracache')});
            try {
                let value = resume ? (await apiRequest('part_scan_read', {jobId: current.id})).work
                    : (await apiRequest('part_scan_work', {operation: 'start', mode, includeSession: mode === 'extensive' && includeSession,
                        additionalUrls: mode === 'extensive' ? extraUrls.split(/\r?\n/).map(url => url.trim()).filter(Boolean) : []})).work;
                current.id = value.id;
                if (current.cancelled) { value = (await apiRequest('part_scan_work', {operation: 'cancel', jobId: current.id})).work; }
                while (!current.cancelled && ['running', 'capturing'].includes(value.status)) {
                    const task = value.currentTask;
                    const phase = task?.prime ? __('Establishing anonymous visitor', 'ultracache')
                        : task?.operation === 'delivery-page' ? __('Checking delivered page', 'ultracache')
                        : task?.operation === 'delivery-fragment' ? __('Checking delivered fragment', 'ultracache')
                        : __('Capturing source callbacks', 'ultracache');
                    const visitor = task?.visitor === 'L' ? __('Current logged-in session', 'ultracache')
                        : __('Anonymous visitor', 'ultracache') + ' ' + (task?.visitor || '');
                    const cursor = value.cursor;
                    if (current.cursor !== cursor) { current.cursor = cursor; current.stepStartedAt = Date.now(); }
                    const stepStartedAt = current.stepStartedAt;
                    const mean = current.samples.length >= 3 ? current.samples.reduce((sum, ms) => sum + ms, 0) / current.samples.length : null;
                    accept(value); setDialog(state => ({...state, percent: value.progress, target: task,
                        status: task ? phase + ' · ' + visitor + (task.repeat ? ' · ' + __('Visit', 'ultracache') + ' ' + task.repeat : '')
                            + (task.parts?.length ? ' · ' + task.parts.join(', ') : '') : value.message,
                        timing: {startedAt: current.startedAt, stepStartedAt, completed: value.cursor, total: value.total,
                            estimateMs: mean === null ? null : mean * (value.total - value.cursor)}}));
                    if (value.status === 'capturing') {
                        await new Promise(resolve => window.setTimeout(resolve, 1000));
                        value = (await apiRequest('part_scan_read', {jobId: current.id})).work;
                    } else { value = (await apiRequest('part_scan_work', {operation: 'step', jobId: current.id})).work; }
                    if (value.cursor > cursor) { current.samples.push(Date.now() - stepStartedAt); }
                }
                accept(value);
                if (alsoCompareBrowsers && !current.cancelled && value.status === 'done') {
                    const parts = new Map((value.catalogue || []).map(part => [part.id, part]));
                    available.forEach(part => parts.set(part.id, {...parts.get(part.id), ...part}));
                    const targets = [...parts.values()].flatMap(component => {
                        const finding = value.findings?.[component.id]?.find(item => item.context === 'anonymous'
                            && item.metrics?.some(metric => metric.complete && Number.isFinite(metric.renderMs)));
                        return finding ? [{component, url: finding.url}] : [];
                    });
                    if (targets.length) { await measure(null, null, {current, targets}); return; }
                }
                setDialog(state => ({...state, busy: false, percent: value.progress, status: value.message,
                    timing: state.timing ? {...state.timing, completed: value.cursor, total: value.total} : null}));
                if (typeof onSettled === 'function') { onSettled({status: value.status === 'done' && !value.failures?.length ? 'complete' : 'warning',
                    jobId: value.id, failures: value.failures?.length || 0, message: value.status === 'done'
                        ? __('Part findings are ready in Dynamic parts, ESI & Ajax.', 'ultracache')
                        : __('Part analysis was skipped. Completed observations are retained.', 'ultracache')}); }
            } catch (failure) {
                setError(failure.message || String(failure)); setDialog(state => ({...state, busy: false, status: failure.message || String(failure)}));
                if (typeof onSettled === 'function') { onSettled({status: 'warning', message: failure.message || String(failure)}); }
            } finally { run.current = null; setBusy(false); }
        };
        useEffect(() => { if (autoStart && !startedAutomatically.current) { startedAutomatically.current = true; start(false); } }, [autoStart]);
        useEffect(() => { if (typeof onProgress === 'function' && dialog.status) { onProgress(dialog.status, dialog.percent); } }, [dialog.status, dialog.percent]);
        const progressDialog = h(RuntimeScanProgressDialog, {key: 'progress', ...dialog, onCancel: cancel, onClose: () => setDialog(state => ({...state, open: false})),
            scanTitle: dialog.measurement ? __('Compare browser', 'ultracache') : __('Analyze parts', 'ultracache'), scanEyebrow: __('Dynamic parts', 'ultracache'),
            scanDescription: dialog.measurement ? __('Two cache HIT visits per available delivery mode.', 'ultracache') : __('Observing representative pages automatically.', 'ultracache')});
        if (embedded) { return h('section', {className: 'uc-parts-scan', 'aria-label': __('Dynamic parts analysis', 'ultracache')}, progressDialog); }
        const closeReview = () => { ++reviewRequest.current; setReview(null); };
        const compare = async (component, cases, index = 0) => {
            const pairs = [];
            cases.forEach(item => {
                [['A1', 'B1', item.comparison, __('Two visitors', 'ultracache')],
                    ['A1', 'A2', item.baselineRepeats?.[0], __('Visitor A repeat', 'ultracache')],
                    ['B1', 'B2', item.candidateRepeats?.[0], __('Visitor B repeat', 'ultracache')],
                    ['L1', 'L2', item.context === 'logged-in' ? item.comparison : null, __('Current logged-in session repeat', 'ultracache')]].forEach(([left, right, comparison, title]) => {
                    if (item.references[left] && item.references[right] && comparison) { pairs.push({item, left, right, comparison,
                        url: item.url, label: title + ' · ' + item.url + ' · ' + __('Appearance', 'ultracache') + ' ' + item.appearance}); }
                });
            });
            const pair = pairs[index]; if (!pair) { return; }
            const request = ++reviewRequest.current;
            const delta = pair.comparison;
            const state = {name: component.label, componentId: component.id, comparisons: pairs, index, loading: true,
                labels: [sampleLabel(pair.left), sampleLabel(pair.right)], previewNote: __('Natural callback snapshots. Scripts and form actions are disabled; this preview does not test browser initialization.', 'ultracache'),
                explanation: {heading: pair.item.finding, difference: delta.identical ? __('No source differences in this pair.', 'ultracache')
                    : formatNumber(Math.max(delta.changedSpanBytesBefore, delta.changedSpanBytesAfter)) + ' ' + __('changed bytes', 'ultracache') + ' · ' + delta.changedSpanPercent.toFixed(3) + '%',
                    meaning: pair.item.proposal}};
            setReview(state);
            try {
                const refs = [pair.item.references[pair.left], pair.item.references[pair.right]];
                const results = await Promise.all(refs.map(ref => apiRequest('part_scan_read', {jobId: work.id, sampleId: ref.sampleId})));
                const samples = results.map((result, position) => {
                    const part = result.detail.sample.parts.find(row => row.component === component.id && row.appearance === refs[position].appearance);
                    if (!part?.complete || typeof part.html !== 'string') { throw new Error('The complete native part sample is unavailable.'); }
                    return {id: refs[position].sampleId, html: part.html, preview: cookieHtmlPreview(part.html, pair.url)};
                });
                if (request === reviewRequest.current) { setReview({...state, loading: false, samples,
                    regions: htmlDifferenceContext(samples[0].html, samples[1].html, delta.regions)}); }
            } catch (failure) { if (request === reviewRequest.current) { setReview({...state, loading: false, error: failure.message || String(failure)}); } }
        };
        const original = id => {
            const sample = review?.samples?.find(item => item.id === id); if (!sample) { return; }
            const url = URL.createObjectURL(new Blob([sample.html], {type: 'text/plain;charset=utf-8'})), link = document.createElement('a');
            link.href = url; link.download = 'part-source-' + id + '.html'; link.click(); URL.revokeObjectURL(url);
        };
        const sampleLabel = state => ({
            A1: __('Anonymous visitor A — first measurement', 'ultracache'),
            A2: __('Same anonymous visitor A — repeat measurement', 'ultracache'),
            B1: __('Independent anonymous visitor B — first measurement', 'ultracache'),
            B2: __('Same anonymous visitor B — repeat measurement', 'ultracache'),
            L1: __('Current logged-in session — first measurement', 'ultracache'),
            L2: __('Current logged-in session — repeat measurement', 'ultracache'),
        }[state] || state);
        const catalogue = new Map((work?.catalogue || []).map(part => [part.id, part]));
        available.forEach(part => catalogue.set(part.id, {...catalogue.get(part.id), ...part}));
        const components = [...catalogue.values()].sort((a, b) => a.label.localeCompare(b.label));
        const observed = components.filter(part => work?.findings?.[part.id]?.length);
        const unobserved = components.filter(part => !work?.findings?.[part.id]?.length);
        const patchMap = (key, id, choice) => {
            const values = {...settings[key]};
            if (choice === 'inherit') { delete values[id]; } else { values[id] = choice; }
            onSetting(key, values);
        };
        const select = (label, value, choices, onChange) => h('select', {value, 'aria-label': label,
            disabled: busy || disabled, className: 'uc-part-select', onChange: event => onChange(event.target.value)},
            choices.map(([key, text]) => h('option', {key, value: key}, text)));
        const sourceLabel = source => ({'operator': __('Manual choice', 'ultracache'), 'global': __('Global setting', 'ultracache'), 'html': __('HTML cache lifetime', 'ultracache'),
            'provider-declaration': __('Provider declaration', 'ultracache'), 'registry-default': __('Registry default', 'ultracache'),
            'definition-filter': __('Definition filter', 'ultracache'), 'fragment-cache-disabled': __('Fragment caching is off', 'ultracache'),
            'private-claim-unavailable': __('Provider has no reusable owner claim', 'ultracache')}[source] || source);
        const lifetimeInput = (value, onChange) => h(CommittedNumberInput, {type: 'number', min: 0, max: 2147483647, step: 1, value,
            'aria-label': __('Custom fragment lifetime in seconds', 'ultracache'), className: 'uc-part-number', disabled: busy || disabled,
            onChange: number => { if (Number.isInteger(number) && number >= 0 && number <= 2147483647) { onChange(number); } }});
        const table = parts => h('div', {className: 'overflow-x-auto mt-3'}, h('table', {className: 'uc-parts-table w-full text-sm text-left'}, [
            h('thead', null, h('tr', null, ['Part', 'Cache scope', 'Delivery', 'Time', 'HTML', 'Suggestion'].map(label => h('th', {key: label}, __(label, 'ultracache'))))),
            h('tbody', null, parts.flatMap(component => {
                const cases = work?.findings?.[component.id] || [], metrics = cases.flatMap(item => item.metrics || []);
                const completed = metrics.filter(row => row.complete && Number.isFinite(row.renderMs));
                const failed = metrics.filter(row => row.complete === false || row.error);
                const mean = completed.length ? (completed.reduce((total, row) => total + row.renderMs, 0) / completed.length).toFixed(2) : null;
                const pages = [...new Set(cases.map(item => item.url))], groups = new Map();
                cases.forEach(item => { const key = (item.context || 'anonymous') + ':' + item.status; if (!groups.has(key)) { groups.set(key, []); } groups.get(key).push(item); });
                const declared = component.declaredScope || component.scope;
                const scope = settings.fragmentScopes?.[component.id] || declared;
                const delivery = settings.fragmentDeliveryModes?.[component.id] || settings.fragmentDeliveryDefault || component.defaultMode;
                const ttl = settings.fragmentLifetimes?.[component.id] ?? admin.get('settings').getFragmentDefaultLifetime(settings);
                const ttlSource = Object.hasOwn(settings.fragmentLifetimes || {}, component.id) ? 'operator' : Number.isInteger(settings.fragmentLifetime) ? 'global' : 'html';
                const inputId = 'uc-part-findings-' + component.id;
                const canCompare = cases.some(item => Object.keys(item.references || {}).length >= 2);
                const details = expanded[component.id];
                const proposal = work?.deliveryProposals?.[component.id];
                const measurement = work?.browserMeasurements?.[component.id];
                const deliveryLabel = mode => ({native: 'Native', ajax: 'Ajax + ESI', esi: 'ESI'}[mode] || mode);
                const row = h('tr', {key: component.id, className: 'uc-part-row'}, [
                    h('th', {scope: 'row'}, component.label),
                    h('td', null, select(__('Cache scope for', 'ultracache') + ' ' + component.label, settings.fragmentScopes?.[component.id] || 'inherit',
                        [['inherit', __('Use declared policy', 'ultracache') + ' · ' + declared], ['public', __('Public', 'ultracache')], ['private', __('Private', 'ultracache')]],
                        choice => patchMap('fragmentScopes', component.id, choice))),
                    h('td', null, select(__('Delivery for', 'ultracache') + ' ' + component.label, settings.fragmentDeliveryModes?.[component.id] || 'inherit',
                        [['inherit', __('Use global', 'ultracache')], ...(component.modes || []).map(mode => [mode, {native: 'Native', ajax: 'Ajax + ESI cache', esi: 'ESI'}[mode]])],
                        choice => patchMap('fragmentDeliveryModes', component.id, choice))),
                    h('td', {title: __('Mean completed PHP callback time; includes nested work, not cache delivery time.', 'ultracache')}, mean === null ? '—' : mean + ' ms'),
                    h('td', null, h(Button, {disabled: !canCompare, onClick: () => compare(component, cases)}, __('Show HTML', 'ultracache'))),
                    h('td', null, [proposal?.recommendation ? h('span', {className: 'uc-part-suggestion'}, deliveryLabel(proposal.recommendation)) : null,
                        h(Button, {'aria-expanded': !!details, 'aria-controls': inputId,
                            onClick: () => setExpanded(values => ({...values, [component.id]: !values[component.id]}))}, __('Findings', 'ultracache'))]),
                ]);
                if (!details) { return [row]; }
                return [row, h('tr', {key: component.id + '-findings', className: 'uc-part-detail-row'}, h('td', {colSpan: 6}, h('div', {id: inputId, className: 'uc-part-findings'}, [
                    h('p', null, cases.length ? pages.length + ' ' + __('pages', 'ultracache') + ' · ' + cases.length + ' ' + __('appearances', 'ultracache')
                        + ' · ' + completed.length + ' ' + __('completed callback measurements', 'ultracache') : work
                        ? __('Not observed in the tested sample. It may be unused, used elsewhere, or rendered outside the instrumented callbacks. Run Extensive scan or add a relevant URL.', 'ultracache')
                        : __('Run Quick or Extensive scan to measure this registered part.', 'ultracache')),
                    failed.length ? h('p', {role: 'status'}, __('Some callback observations were incomplete or failed.', 'ultracache') + ' ' + failed.length
                        + ' · ' + [...new Set(failed.map(item => item.error || 'Incomplete callback output'))].join(' / ')) : null,
                    h('p', null, __('Current scope:', 'ultracache') + ' ' + scope + ' · ' + sourceLabel(settings.fragmentScopes?.[component.id] ? 'operator' : component.declaredScopeSource || component.scopeSource)),
                    h('p', null, __('Public shares output within the same public cookie context. Private isolates output by visitor. Use the Cache scope and Delivery choices above to change this part.', 'ultracache')),
                    work?.status === 'done' && pages.length ? h('div', {className: 'uc-part-browser-measurement'}, [
                        select(__('Comparison page for', 'ultracache') + ' ' + component.label, measurementUrls[component.id] || pages[0],
                            pages.map(url => [url, url]), url => setMeasurementUrls(values => ({...values, [component.id]: url}))),
                        h(Button, {disabled: busy || disabled, onClick: () => measure(component, measurementUrls[component.id] || pages[0])},
                            __('Compare browser', 'ultracache')),
                        h('table', {className: 'uc-part-comparison-times', title: __('Page load time, including the selected Ajax part when loaded later. Only verified cache HIT visits are shown.', 'ultracache')}, [
                            h('thead', null, h('tr', null, ['Visit', 'Native', 'Ajax + ESI', 'ESI'].map(label => h('th', {key: label}, __(label, 'ultracache'))))),
                            h('tbody', null, [0, 1].map(index => h('tr', {key: index}, [
                                h('th', {scope: 'row'}, __('Time', 'ultracache') + ' ' + (index + 1)),
                                ...['native', 'ajax', 'esi'].map(mode => {
                                    const cycle = measurement?.cycles?.[mode];
                                    const visit = cycle?.url === (measurementUrls[component.id] || pages[0]) ? cycle.visits[index] : null;
                                    const available = (component.modes || []).includes(mode) && proposal?.availability?.[mode]?.available !== false;
                                    const failure = measurementFailures[component.id]?.[mode];
                                    const value = failure || !available ? __('Unavailable', 'ultracache') : !visit ? '—'
                                        : visit.error ? visit.error : !visit.cacheHit ? __('Not a cache HIT', 'ultracache')
                                        : visit.readyMs == null ? __('Part not loaded', 'ultracache') : visit.readyMs.toFixed(1) + ' ms';
                                    return h('td', {key: mode, title: failure || (!available ? proposal?.availability?.[mode]?.reason : undefined)}, value);
                                }),
                            ]))),
                        ]),
                        ...['native', 'ajax', 'esi'].filter(mode => measurementFailures[component.id]?.[mode]
                            || proposal?.availability?.[mode]?.available === false).map(mode => h('p', {key: mode, role: 'status'},
                            deliveryLabel(mode) + ': ' + (measurementFailures[component.id]?.[mode] || proposal.availability[mode].reason))),
                    ]) : null,
                    h('div', {className: 'uc-part-lifetime'}, [h('strong', null, __('Lifetime', 'ultracache') + ': ' + ttl + ' s · ' + sourceLabel(ttlSource)),
                        h('p', null, __('Declared lifetime:', 'ultracache') + ' ' + (component.declaredTtl ?? component.ttl) + ' s. '
                            + (settings.fragmentCacheEnabled === false ? __('Fragment caching is off; output is rendered for every request.', 'ultracache') : '')),
                        select(__('Lifetime for', 'ultracache') + ' ' + component.label, Object.hasOwn(settings.fragmentLifetimes || {}, component.id) ? 'custom' : 'inherit',
                            [['inherit', __('Use global', 'ultracache')], ['custom', __('Custom lifetime', 'ultracache')]],
                            choice => patchMap('fragmentLifetimes', component.id, choice === 'inherit' ? 'inherit' : ttl)),
                        Object.hasOwn(settings.fragmentLifetimes || {}, component.id) ? lifetimeInput(ttl, value => patchMap('fragmentLifetimes', component.id, value)) : null,
                        scope === 'private' && component.privateCacheClaim === false ? h('p', null,
                            __('The declared provider has no reusable owner claim. Delivery remains private; lifetime alone cannot establish a valid identity. Keep native delivery or review the provider integration.', 'ultracache')) : null,
                    ]),
                    delivery === 'ajax' ? h('div', {className: 'uc-part-ajax-timing'}, [h('strong', null, __('Ajax start', 'ultracache')),
                        select(__('Ajax start for', 'ultracache') + ' ' + component.label, settings.fragmentAjaxTiming?.[component.id]?.trigger || 'immediate',
                            [['immediate', __('Immediately', 'ultracache')], ['load', __('After page load', 'ultracache')], ['viewport', __('Near viewport', 'ultracache')]],
                            trigger => patchMap('fragmentAjaxTiming', component.id, {trigger, delayMs: settings.fragmentAjaxTiming?.[component.id]?.delayMs || 0})),
                        h('label', null, [__('Extra delay (ms)', 'ultracache'), lifetimeInput(settings.fragmentAjaxTiming?.[component.id]?.delayMs || 0,
                            delayMs => patchMap('fragmentAjaxTiming', component.id, {trigger: settings.fragmentAjaxTiming?.[component.id]?.trigger || 'immediate', delayMs}))]),
                    ]) : null,
                    ...[...groups].map(([key, items]) => h('div', {key, className: 'uc-part-finding-group'}, [
                        h('p', null, items[0].finding + ' · ' + items.length + ' ' + __('appearances', 'ultracache')
                            + ' · ' + (items[0].context || 'anonymous')),
                        h('p', null, items[0].proposal),
                        h('details', null, [h('summary', null, __('Pages and appearances', 'ultracache')),
                            ...items.map((item, index) => h('p', {key: index}, item.url + ' · ' + __('Appearance', 'ultracache') + ' ' + item.appearance))]),
                    ])),
                    ...pages.map(url => {
                        const observed = work?.delivery?.[url], entries = observed?.fragments?.[component.id] || [];
                        return h('p', {key: url, className: 'text-xs'}, url + ' · ' + __('Actual delivery:', 'ultracache') + ' '
                            + (entries.length ? entries.map(entry => entry.varnish + ' · ' + entry.fragment + ' · ' + entry.durationMs + ' ms'
                                + (entry.transport === 'batch-aggregate' ? ' · ' + __('Batch aggregate; not a per-part measurement.', 'ultracache') : '')).join(' / ')
                                : __('Separate fragment delivery was not observed.', 'ultracache')));
                    }),
                    canCompare ? h(Button, {onClick: () => compare(component, cases)}, __('Review HTML differences', 'ultracache')) : null,
                ])))];
            })),
        ]));
        return h('section', {className: 'uc-part-scan mt-4'}, [
            h('h3', {key: 'title'}, __('Discover & configure parts', 'ultracache')),
            h('div', {className: 'flex flex-wrap gap-3', key: 'actions'}, [
                select(__('Analysis mode', 'ultracache'), mode, [['quick', __('Quick scan', 'ultracache')], ['extensive', __('Extensive scan', 'ultracache')]], setMode),
                h('label', {className: 'uc-part-compare-option'}, [
                    h('input', {type: 'checkbox', checked: alsoCompareBrowsers, disabled: busy || disabled,
                        'aria-describedby': 'uc-part-compare-note', onChange: event => setAlsoCompareBrowsers(event.target.checked)}),
                    ' ', __('Also compare browsers', 'ultracache')]),
                h(Button, {variant: 'primary', disabled: busy || disabled, onClick: () => start(false)}, __('Start scan', 'ultracache')),
                work && ['running', 'capturing'].includes(work.status) ? h(Button, {disabled: busy || disabled, onClick: () => start(true)}, __('Resume analysis', 'ultracache')) : null,
            ]),
            h('p', {id: 'uc-part-compare-note', key: 'browser-info', className: 'uc-part-compare-note text-sm'},
                __('Compares Native, Ajax + ESI and ESI with two browser visits per available mode. This can roughly triple scan time, but gives more accurate delivery suggestions based on measured browser load times.', 'ultracache')),
            h('p', {key: 'mode-info', className: 'text-sm'}, mode === 'quick'
                ? __('Representative pages; repeated source renders from two independent anonymous HTTP visitors.', 'ultracache')
                : __('More real content, page templates and archives, up to 40 URLs. Unused registrations are never executed just to obtain a measurement.', 'ultracache')),
            mode === 'extensive' ? h('div', {key: 'extensive'}, [
                h('label', null, [h('input', {type: 'checkbox', checked: includeSession, disabled: busy || disabled, onChange: event => setIncludeSession(event.target.checked)}),
                    ' ', __('Include current logged-in session', 'ultracache')]),
                h('p', {className: 'text-xs'}, __('Uses your current session without changing cart, wishlist or consent. Other users and unexercised application states remain untested.', 'ultracache')),
                h('label', null, [__('Additional canonical public page URLs — one per line', 'ultracache'),
                    h('textarea', {value: extraUrls, rows: 3, className: 'uc-part-extra-urls', disabled: busy || disabled, onChange: event => setExtraUrls(event.target.value)})]),
            ]) : null,
            error ? h('p', {role: 'alert', key: 'error'}, error) : null,
            work ? h('p', {className: 'text-sm mt-2', key: 'status'}, work.message) : null,
            work?.reviewRequired ? h('p', {key: 'review-required', className: 'text-sm'},
                __('Providers or related settings differ from this analysis. Existing choices remain active. Run a new scan to update its proposals, or review the individual controls manually.', 'ultracache')) : null,
            work?.failures?.length ? h('details', {key: 'gaps'}, [h('summary', null, __('Incomplete page observations', 'ultracache') + ' · ' + work.failures.length),
                h('p', null, __('These page failures do not establish that every registered part failed. Retry the scan or review the listed URL.', 'ultracache')),
                ...work.failures.map((failure, index) => h('p', {key: index}, failure.url + ' · ' + failure.visitor + ' · ' + failure.message))]) : null,
            work ? h('details', {key: 'coverage'}, [h('summary', null, __('What was tested', 'ultracache')),
                h('p', null, (work.mode || 'quick') + ' · ' + (work.contexts || ['anonymous']).join(' / ') + ' · ' + work.targets.length + ' URLs · '
                    + new Date(work.updatedAt * 1000).toLocaleString()),
                ...work.targets.map(target => h('p', {key: target.url}, target.label + ' · ' + target.url)),
                ...(work.limits || []).map((limit, index) => h('p', {key: index, className: 'text-xs text-zinc-400'}, limit))]) : null,
            observed.length ? h('div', {key: 'observed'}, table(observed)) : null,
            unobserved.length ? h('details', {key: 'unobserved', className: 'uc-parts-unobserved', onToggle: event => setShowUnobserved(event.currentTarget.open)}, [
                h('summary', null, (work ? __('Parts not observed in this scan', 'ultracache') : __('Available parts — run a scan to check usage', 'ultracache')) + ' · ' + unobserved.length),
                h('p', null, __('Registered parts may be unused, used on another page or state, or rendered outside the instrumented callbacks. Missing measurements do not prove they are unused.', 'ultracache')),
                showUnobserved ? table(unobserved) : null,
            ]) : null,
            work?.status === 'done' && !busy ? h(FrontendOptimization, {key: work.id, jobId: work.id, settings, onBeforeCompare, onSettingsChanged, onBusyChange}) : null,
            progressDialog,
            h(CookieHtmlDialog, {key: 'html', review, onClose: closeReview,
                onChoose: index => { const component = catalogue.get(review.componentId); compare(component, work.findings[component.id], index); },
                onOriginal: original, inventory: null}),
        ]);
    }

	function cookieComparisonText(comparison) {
		const assessment = comparison.assessment || {}, delta = assessment.comparison;
		const status = assessment.status;
		const heading = {
			'variable-renders': __('HTML changes even when the cookies stay the same.', 'ultracache'),
			'same-html': __('The tested cookie states returned identical HTML.', 'ultracache'),
			'different-html': __('The tested cookie states returned different HTML.', 'ultracache'),
			'insufficient-samples': __('Not enough completed repeat visits to compare this cookie.', 'ultracache'),
		}[status] || __('No completed HTML comparison is available.', 'ultracache');
		const percent = value => new Intl.NumberFormat(undefined, { maximumFractionDigits: 3 }).format(Number(value) || 0) + '%';
		const spans = result => result && !result.identical ? formatNumber((result.regions || []).length) + ' '
			+ __('changed regions', 'ultracache') + ' · ' + formatNumber(Math.max(result.changedSpanBytesBefore || 0, result.changedSpanBytesAfter || 0))
			+ ' bytes · ' + percent(result.changedSpanPercent) + ' ' + __('of the HTML lies within those regions.', 'ultracache') : '';
		const repeats = [...(assessment.baselineRepeats || []), ...(assessment.candidateRepeats || [])];
		const noise = repeats.filter(item => !item.identical).reduce((largest, item) => !largest || Number(item.changedSpanPercent || 0) > Number(largest.changedSpanPercent || 0) ? item : largest, null);
		return {
			heading, difference: spans(delta),
			repeats: status === 'variable-renders' && noise ? __('With unchanged cookies: ', 'ultracache') + spans(noise) : '',
			meaning: status === 'variable-renders' ? __('The scan cannot separate this cookie’s effect from changes already happening between visits. No policy change is proposed from this comparison.', 'ultracache')
				: (comparison.attribution === 'correlated-cookie-group' ? __('Several cookies changed together; the difference cannot be assigned to this cookie alone.', 'ultracache')
					: (comparison.attribution === 'different-request-conditions' ? __('Other request conditions changed too; this is not an isolated cookie comparison.', 'ultracache') : '')),
		};
	}

	/** Presentation only: retain byte-span evidence and add bounded UTF-8 context. */
	function htmlDifferenceContext(before, after, regions) {
		const encoder = new TextEncoder(), decoder = new TextDecoder();
		const inputs = [encoder.encode(before), encoder.encode(after)];
		const snippet = (bytes, offset, length) => {
			let first = Math.min(bytes.length, offset), last = Math.min(bytes.length, offset + length);
			while (first > 0 && (bytes[first] & 0xc0) === 0x80) { first--; }
			if (!length) { last = first; }
			while (last < bytes.length && (bytes[last] & 0xc0) === 0x80) { last++; }
			let start = Math.max(0, first - 160), end = Math.min(bytes.length, last + 160);
			while (start > 0 && (bytes[start] & 0xc0) === 0x80) { start--; }
			while (end < bytes.length && (bytes[end] & 0xc0) === 0x80) { end++; }
			return {prefix: decoder.decode(bytes.subarray(start, first)), changed: decoder.decode(bytes.subarray(first, last)),
				suffix: decoder.decode(bytes.subarray(last, end)), leading: start > 0, trailing: end < bytes.length};
		};
		return regions.map(region => ({before: snippet(inputs[0], region.beforeOffset, region.beforeBytes),
			after: snippet(inputs[1], region.afterOffset, region.afterBytes)}));
	}

	/** Inert visual snapshot. Stored scripts, navigation, forms and embeds cannot run. */
	function cookieHtmlPreview(html, url) {
		const base = new URL(url);
		if (!['https:', 'http:'].includes(base.protocol)) { throw new Error('Invalid HTML sample URL.'); }
		const doc = new DOMParser().parseFromString(html, 'text/html');
		doc.querySelectorAll('script, iframe, frame, frameset, object, embed, base, meta[http-equiv]').forEach(node => node.remove());
		doc.querySelectorAll('link').forEach(node => { if (node.rel.toLowerCase() !== 'stylesheet') { node.remove(); } });
		doc.querySelectorAll('*').forEach(node => {
			for (const attribute of [...node.attributes]) {
				if (/^on/i.test(attribute.name) || ['srcdoc', 'action', 'formaction', 'target', 'ping', 'autofocus'].includes(attribute.name)
					|| (/^(?:href|src|xlink:href)$/i.test(attribute.name) && /^\s*(?:javascript|vbscript):/i.test(attribute.value))) { node.removeAttribute(attribute.name); }
			}
			if (node.matches('a, area')) { node.removeAttribute('href'); node.removeAttributeNS('http://www.w3.org/1999/xlink', 'href'); }
		});
		const policy = doc.createElement('meta'); policy.httpEquiv = 'Content-Security-Policy';
		policy.content = "default-src 'none'; script-src 'none'; connect-src 'none'; style-src https: http: 'unsafe-inline'; img-src https: http: data:; font-src https: http: data:; form-action 'none'; base-uri " + base.origin;
		const baseNode = doc.createElement('base'); baseNode.href = base.href;
		doc.head.prepend(policy, baseNode);
		return '<!doctype html>\n' + doc.documentElement.outerHTML;
	}

	function CookieHtmlDialog({ review, onClose, onChoose, onOriginal, inventory }) {
		const dialogRef = useRef(null);
		admin.get('ui').useModalFocus(!!review, dialogRef, onClose);
		if (!review) { return null; }
		const selected = review.comparisons[review.index], explanation = review.explanation || (selected ? cookieComparisonText(selected) : null);
		const difference = (snippet, key, label) => h('pre', {key, 'aria-label': label}, [
			h('span', {key: 'prefix', className: 'uc-cookie-html-context'}, (snippet.leading ? '…' : '') + snippet.prefix),
			h('mark', {key: 'changed', className: 'uc-cookie-html-change',
				title: snippet.changed ? undefined : __('No text at this position', 'ultracache')}, snippet.changed || '∅'),
			h('span', {key: 'suffix', className: 'uc-cookie-html-context'}, snippet.suffix + (snippet.trailing ? '…' : '')),
		]);
		const content = h('div', { className: 'uc-runtime-scan-modal', role: 'presentation', onClick: onClose },
			h('section', { className: 'uc-runtime-scan-modal__dialog uc-cookie-html-dialog', ref: dialogRef, role: 'dialog', 'aria-modal': 'true',
				'aria-labelledby': 'uc-cookie-html-title', tabIndex: -1, onClick: event => event.stopPropagation() }, [
				h('div', { key: 'heading', className: 'flex items-center justify-between gap-3' }, [
					h('h3', { id: 'uc-cookie-html-title', key: 'title' }, __('HTML comparison: ', 'ultracache') + review.name),
					h(Button, { key: 'close', onClick: onClose }, __('Close HTML comparison', 'ultracache')),
				]),
				explanation ? h('div', { key: 'finding', className: 'uc-cookie-html-finding' }, [
					h('strong', { key: 'headline' }, explanation.heading),
					explanation.difference ? h('p', { key: 'delta' }, explanation.difference) : null,
					explanation.repeats ? h('p', { key: 'repeat' }, explanation.repeats) : null,
					explanation.meaning ? h('p', { key: 'meaning' }, explanation.meaning) : null,
				]) : null,
				review.comparisons.length > 1 ? h('select', { key: 'choose', className: 'uc-field-input', value: review.index,
                    'aria-label': __('Comparison page and measurements', 'ultracache'), onChange: event => onChoose(Number(event.target.value)) },
					review.comparisons.map((comparison, index) => h('option', { key: index, value: index }, comparison.label || comparison.url + ' · ' + (index + 1)))) : null,
				h('p', { key: 'url' }, selected?.url),
				h('p', { key: 'preview-note' }, review.previewNote || __('Two anonymous source snapshots. JavaScript and form actions are disabled in this preview.', 'ultracache')),
				review.error ? h('p', { key: 'error', role: 'alert', className: 'uc-warning-box' }, review.error) : null,
				review.loading ? h('p', { key: 'loading', role: 'status' }, __('Loading the stored HTML samples…', 'ultracache')) : null,
				review.samples ? h('div', { key: 'previews', className: 'uc-cookie-html-pair' }, review.samples.map((sample, index) => h('div', { key: sample.id }, [
					h('h4', { key: 'label' }, review.labels?.[index] || (index === 0 ? __('Before: baseline cookie state', 'ultracache') : __('After: observed cookie state', 'ultracache'))),
                    h('iframe', { key: 'frame', title: review.labels?.[index] || (index === 0 ? 'Anonymous HTML before' : 'Anonymous HTML after'), sandbox: '', referrerPolicy: 'no-referrer', srcDoc: sample.preview }),
					h(Button, { key: 'original', onClick: () => onOriginal(sample.id) }, __('Download original HTML', 'ultracache')),
				]))) : null,
				review.regions?.length ? h('details', { key: 'differences', className: 'uc-cookie-html-differences' }, [
					h('summary', { key: 'title' }, __('HTML differences with context', 'ultracache') + ' · ' + formatNumber(review.regions.length)),
					h('p', {key: 'legend'}, __('Highlighted text changed; surrounding HTML is shown for context. ∅ means no text at that position.', 'ultracache')),
					...review.regions.map((region, index) => h('section', { key: index }, [
						h('h4', { key: 'title' }, __('Difference ', 'ultracache') + (index + 1)),
						h('div', { key: 'pair', className: 'uc-cookie-html-pair' }, [
							difference(region.before, 'before', __('HTML difference before', 'ultracache')),
							difference(region.after, 'after', __('HTML difference after', 'ultracache')),
						]),
					])),
				]) : null,
				h('details', { key: 'samples' }, [
					h('summary', { key: 'heading' }, __('Other saved samples for this page', 'ultracache')),
					...(inventory || []).filter(sample => sample.url === selected?.url).map((sample, index) => h('p', { key: sample.id }, [
						({ source: __('PHP source HTML', 'ultracache'), 'browser-dom': __('Page after JavaScript', 'ultracache'), 'delivered-html': __('Delivered HTML', 'ultracache') }[sample.stage] || sample.stage)
							+ ' · ' + (sample.context === 'anonymous' ? __('Anonymous visitor', 'ultracache') : __('Logged-in visitor', 'ultracache')) + ' · ' + (index + 1) + ' ',
						h(Button, { key: 'download', onClick: () => onOriginal(sample.id) }, __('Download original HTML', 'ultracache')),
						])),
					]),
			]));
		return admin.get('core').ReactDOMApi.createPortal(content, document.getElementById('uc-dashboard') || document.body);
	}

	function CookiePolicyEditor() {
		const [model, setModel] = useState(null);
		const [choices, setChoices] = useState({});
        const [deliveryChoices, setDeliveryChoices] = useState({});
		const [extraRows, setExtraRows] = useState([]);
		const [selected, setSelected] = useState({});
		const [search, setSearch] = useState('');
		const [filter, setFilter] = useState('');
		const [source, setSource] = useState('');
		const [page, setPage] = useState(1);
		const [size, setSize] = useState(50);
		const [newName, setNewName] = useState('');
		const [newAction, setNewAction] = useState('shared');
		const [bulk, setBulk] = useState('shared');
		const [working, setWorking] = useState(false);
		const [error, setError] = useState('');
		const [notice, setNotice] = useState('');
		const [expandedFindings, setExpandedFindings] = useState({});
		const [review, setReview] = useState(null);
		const reviewRequest = useRef(0);
		const actions = { shared: __('Shared', 'ultracache'), variant: __('Vary', 'ultracache'), private: __('Private', 'ultracache') };
		const sources = { site: __('Local choice', 'ultracache'), inherited: __('Inherited', 'ultracache'), recognition: __('Recognition only', 'ultracache'), unknown: __('Unrecognized', 'ultracache') };
		const accept = policy => {
			setModel(policy); setChoices(Object.fromEntries(policy.choices.rules.map(rule => [rule.match.kind + ':' + rule.match.value, rule])));
            setDeliveryChoices(policy.deliveryChoices || {});
			setExtraRows([]); setSelected({});
		};
		useEffect(() => {
			const controller = new AbortController();
			apiRequest('cookie_policy_editor', {}, { signal: controller.signal }).then(result => accept(result.policy))
				.catch(failure => { if (!controller.signal.aborted) { setError(failure.message || String(failure)); } });
			return () => controller.abort();
		}, []);
		const change = (rows, action) => {
			setNotice('');
			setChoices(current => {
				const next = { ...current };
				rows.forEach(row => {
					if (action === 'inherit') { delete next[row.key]; }
					else { next[row.key] = { id: current[row.key]?.id || 'site:' + Array.from(window.crypto.getRandomValues(new Uint32Array(4)), value => value.toString(16)).join('-'),
						match: row.match, action, description: row.description || '' }; }
				});
				return next;
			});
		};
        const changeDelivery = (row, delivery) => {
            if (row.match.kind !== 'exact') { return; }
            setNotice(''); setDeliveryChoices(current => {
                const next = {...current};
                if (delivery === 'inherit') { delete next[row.match.value]; }
                else { next[row.match.value] = {delivery, reviewedContext: model.decisionContext}; }
                return next;
            });
        };
		const save = async () => {
			setWorking(true); setError(''); setNotice('');
			try {
				const result = await apiRequest('cookie_policy_save', { revision: model.revision,
					choices: { schemaVersion: 1, rules: Object.values(choices) },
                    deliveryRevision: model.deliveryRevision, deliveryChoices });
				accept(result.policy); setNotice(__('Cookie policy saved and applied.', 'ultracache'));
			} catch (failure) { setError(failure.message || String(failure)); }
			finally { setWorking(false); }
		};
		const reload = async () => {
			setWorking(true); setError(''); setNotice('');
			try { accept((await apiRequest('cookie_policy_editor')).policy); }
			catch (failure) { setError(failure.message || String(failure)); }
			finally { setWorking(false); }
		};
        const cleanHistory = async () => {
            setWorking(true); setError(''); setNotice('');
            try {
                const result = await apiRequest('cookie_policy_clean_history');
                setNotice(__('Historical cookie combinations removed: ', 'ultracache') + formatNumber(result.deleted));
            } catch (failure) { setError(failure.message || String(failure)); }
            finally { setWorking(false); }
        };
		const original = async sampleId => {
			setError('');
			try {
				const result = await apiRequest('cookie_scan_read', { jobId: model.scan.id, sampleId });
				const blob = new Blob([result.sample.html], { type: 'text/plain;charset=utf-8' });
				const url = URL.createObjectURL(blob), link = document.createElement('a');
				link.href = url; link.download = 'cookie-scan-' + sampleId + '.txt'; link.click(); URL.revokeObjectURL(url);
			} catch (failure) { setError(failure.message || String(failure)); }
		};
		const closeReview = () => { reviewRequest.current++; setReview(null); };
		const showHtml = async (row, index = 0) => {
			const comparisons = (row.finding?.comparisons || []).filter(item => item.context === 'anonymous' && item.baselineIds?.length && item.candidateIds?.length);
			const comparison = comparisons[index]; if (!comparison || !model.scan?.originalsAvailable) { return; }
			const request = ++reviewRequest.current;
			setReview({ name: row.match.value, row, comparisons, index, loading: true });
			try {
				const ids = [comparison.baselineIds[0], comparison.candidateIds[0]];
				const results = await Promise.all(ids.map(sampleId => apiRequest('cookie_scan_read', { jobId: model.scan.id, sampleId })));
				const samples = results.map((result, position) => {
					if (result.sample.context !== 'anonymous' || result.sample.stage !== 'source' || result.sample.url !== comparison.url) {
						throw new Error('The stored samples do not describe the same anonymous source page.');
					}
					return { id: ids[position], html: result.sample.html, preview: cookieHtmlPreview(result.sample.html, result.sample.url) };
				});
				const regions = htmlDifferenceContext(samples[0].html, samples[1].html, comparison.assessment.comparison?.regions || []);
				if (request === reviewRequest.current) { setReview({ name: row.match.value, row, comparisons, index, samples, regions, loading: false }); }
			} catch (failure) {
				if (request === reviewRequest.current) { setReview({ name: row.match.value, row, comparisons, index, loading: false, error: failure.message || String(failure) }); }
			}
		};
		const rows = [...(model?.rows || []), ...extraRows];
		const term = search.trim().toLowerCase();
		const filtered = rows.filter(row => (!term || [row.match.value, row.provider, row.category, row.description].join(' ').toLowerCase().includes(term))
			&& (!filter || (choices[row.key]?.action || row.inheritedAction) === filter)
			&& (!source || (choices[row.key] ? 'site' : row.source) === source));
		const pages = Math.max(1, Math.ceil(filtered.length / size));
		const currentPage = Math.min(page, pages);
		const visible = filtered.slice((currentPage - 1) * size, currentPage * size);
		const select = (value, onChange, options, label, key) => h('select', { key, value, disabled: working, 'aria-label': label,
			onChange: event => onChange(event.target.value), className: 'uc-field-input uc-field-select' }, Object.entries(options).map(([id, text]) => h('option', { key: id, value: id }, text)));
		const add = () => {
			const name = newName.trim();
			const prefix = name.endsWith('*');
			const value = prefix ? name.slice(0, -1) : name;
			if (!value || value !== value.trim() || /[\x00-\x1f\x7f;="{}]/.test(value)) { setError(__('Enter a literal cookie name, optionally ending in * for a prefix.', 'ultracache')); return; }
			const match = { kind: prefix ? 'prefix' : 'exact', value }; const key = match.kind + ':' + value;
			const row = rows.find(item => item.key === key) || { key, match, description: '', inheritedAction: 'shared', effectiveAction: 'shared', source: 'recognition' };
			if (!rows.some(item => item.key === key)) { setExtraRows(current => [...current, row]); }
			change([row], newAction); setNewName(''); setSearch(value); setFilter(''); setSource(''); setPage(1); setError('');
		};
        const renderCookieRow = (row, index) => {
            const finding = row.finding, issuance = finding?.issuance;
            const open = !!expandedFindings[row.key], detailId = 'uc-cookie-findings-' + index;
            const stripe = index % 2 === 0 ? ' uc-cookie-row--alternate' : '';
            const deliveryProposal = issuance?.recommendation;
            const deliveryLabels = {native: __('No cookie-triggered request', 'ultracache'), server: __('Separate server initialization', 'ultracache')};
            const main = h('tr', {key: row.key, className: 'uc-cookie-row' + stripe}, [
                h('td', {key: 'select'}, h('input', {type: 'checkbox', disabled: working, checked: !!selected[row.key], 'aria-label': row.match.value,
                    onChange: event => { const checked = event.target.checked; setSelected(current => ({...current, [row.key]: checked})); }})),
                h('td', {key: 'name'}, [h('code', {key: 'name'}, row.match.value + (row.match.kind === 'prefix' ? '*' : '')),
                    h('small', {key: 'provider'}, [row.provider, row.category].filter(Boolean).join(' · '))]),
                h('td', {key: 'choice', className: 'uc-cookie-choice'}, [
                    select(choices[row.key]?.action || row.inheritedAction, value => change([row], value), actions, __('Decision for ', 'ultracache') + row.match.value),
                    row.match.kind === 'exact' ? h('div', {key: 'initialization', className: 'uc-cookie-initialization'}, [
                        admin.get('ui').renderLabelWithHelp(__('Extra initialization', 'ultracache'),
                            __('Separate from HTML cache policy. Observed Set-Cookie alone does not start a request. Required application and session-form work remains active. Save & Apply commits this choice.', 'ultracache')),
                        select(deliveryChoices[row.match.value]?.delivery || 'inherit', value => changeDelivery(row, value),
                            {inherit: __('Only declared application work', 'ultracache'), ...deliveryLabels}, __('Initialization for ', 'ultracache') + row.match.value),
                        issuance ? h('div', {key: 'proposal', className: 'uc-cookie-initialization-proposal'}, [
                            h('strong', null, deliveryProposal ? __('Recommended: ', 'ultracache') + deliveryLabels[deliveryProposal] : __('No conclusion yet', 'ultracache')),
                            h('small', null, deliveryProposal === 'native' ? __('The browser wrote it without an extra request.', 'ultracache') : issuance.reason),
                            deliveryProposal ? h(Button, {disabled: working, onClick: () => changeDelivery(row, deliveryProposal)},
                                model.scan?.reviewRequired ? __('Review initialization proposal in draft', 'ultracache') : __('Use initialization proposal in draft', 'ultracache')) : null,
                        ]) : null,
                        deliveryChoices[row.match.value] && deliveryChoices[row.match.value].reviewedContext !== model.decisionContext
                            ? h('small', {key: 'review'}, [__('Providers or related settings changed. The saved choice remains active; review it.', 'ultracache'),
                                h(Button, {disabled: working, onClick: () => changeDelivery(row, deliveryChoices[row.match.value].delivery)}, __('Mark reviewed in draft', 'ultracache'))]) : null,
                    ]) : null,
                ]),
                h('td', {key: 'source'}, sources[choices[row.key] ? 'site' : row.source]),
                h('td', {key: 'active'}, [actions[row.effectiveAction], row.effectiveRule && row.effectiveRule.match.value !== row.match.value
                    ? h('small', {key: 'rule'}, row.effectiveRule.match.value + (row.effectiveRule.match.kind === 'prefix' ? '*' : '')) : null]),
                h('td', {key: 'finding'}, finding ? h('div', {className: 'uc-cookie-finding-summary'}, [
                    h('strong', {key: 'proposal'}, finding.recommendation ? __('HTML cache proposal: ', 'ultracache') + actions[finding.recommendation] : __('HTML cache: no conclusion', 'ultracache')),
                    h('p', {key: 'summary'}, (finding.comparisons || []).length
                        ? cookieComparisonText(finding.comparisons.find(item => item.assessment.status === 'variable-renders') || finding.comparisons[0]).heading
                        : __('No isolated comparison is available for this cookie.', 'ultracache')),
                    h('small', {key: 'values'}, (finding.observedValueCount === null ? __('Value count not assessed', 'ultracache') : formatNumber(finding.observedValueCount) + ' ' + __('observed values', 'ultracache'))
                        + ' · ' + formatNumber(finding.urls.length) + ' ' + __('pages', 'ultracache')),
                    h(Button, {key: 'details', 'aria-expanded': open, 'aria-controls': detailId,
                        onClick: () => setExpandedFindings(current => ({...current, [row.key]: !current[row.key]}))}, __('Finding details', 'ultracache')),
                ]) : __('Not observed in the latest scan.', 'ultracache')),
                h('td', {key: 'html'}, [h(Button, {key: 'show', disabled: working || !model.scan?.originalsAvailable || !(finding?.comparisons || []).some(item => item.context === 'anonymous' && item.baselineIds?.length && item.candidateIds?.length),
                    onClick: () => showHtml(row)}, __('Show HTML', 'ultracache')),
                    !(finding?.comparisons || []).some(item => item.context === 'anonymous') ? h('small', {key: 'unavailable'}, __('No anonymous comparison captured', 'ultracache')) : null]),
            ]);
            if (!open || !finding) { return [main]; }
            return [main, h('tr', {key: row.key + '-details', className: 'uc-cookie-detail-row' + stripe}, h('td', {colSpan: 7}, h('div', {id: detailId, className: 'uc-cookie-finding'}, [
                h('strong', {key: 'title'}, row.match.value + ' · ' + __('Findings', 'ultracache')),
                h('section', {key: 'html', className: 'uc-cookie-finding-section'}, [
                    h('strong', null, __('HTML cache', 'ultracache')), h('p', null, finding.reason),
                    ...(finding.comparisons || []).map((comparison, position) => {
                        const text = cookieComparisonText(comparison);
                        return h('div', {key: position, className: 'uc-cookie-comparison-summary'}, [
                            h('p', {key: 'page'}, (comparison.context === 'anonymous' ? __('Anonymous visitor', 'ultracache') : __('Logged-in visitor', 'ultracache')) + ' · ' + comparison.url),
                            h('p', {key: 'heading'}, text.heading), text.difference ? h('p', {key: 'delta'}, text.difference) : null,
                            text.repeats ? h('p', {key: 'repeats'}, text.repeats) : null, text.meaning ? h('p', {key: 'meaning'}, text.meaning) : null,
                        ]);
                    }),
                    finding.recommendation ? h(Button, {key: 'use', disabled: working, onClick: () => change([row], finding.recommendation)},
                        model.scan?.reviewRequired ? __('Review proposal in draft', 'ultracache') : __('Use proposal in draft', 'ultracache')) : null,
                    issuance?.relatedParts?.length ? h(Button, {key: 'parts', disabled: working, onClick: () => {
                        const card = document.getElementById('dynamic-parts-box');
                        const accordion = card?.querySelector('details');
                        if (accordion) { accordion.open = true; card.scrollIntoView({block: 'start'}); }
                    }}, __('Review related dynamic parts', 'ultracache')) : null,
                ]),
                issuance ? h('section', {key: 'issuance', className: 'uc-cookie-finding-section'}, [
                    h('strong', null, __('Cookie creation and extra requests', 'ultracache')),
                    h('p', null, deliveryProposal ? __('Initialization proposal: ', 'ultracache') + deliveryLabels[deliveryProposal] : __('Initialization: no conclusion yet', 'ultracache')),
                    h('p', null, issuance.reason), h('p', null, issuance.limits),
                    h('p', null, [issuance.serverObserved ? __('Observed in server Set-Cookie', 'ultracache') : null,
                        issuance.browserWriteObserved ? __('Observed document.cookie write', 'ultracache') : null].filter(Boolean).join(' · ')
                        || __('The actual cookie creator was not identified.', 'ultracache')),
                    ...(issuance.browserWriters || []).filter(Boolean).map((source, position) => h('p', {key: 'writer-' + position}, source)),
                    ...(issuance.deliveryObservations || []).map((item, position) => h('p', {key: 'delivery-' + position},
                        (item.mode === 'omitted' ? __('Extra cookie request omitted', 'ultracache') : __('Normal cookie delivery', 'ultracache'))
                        + ' · ' + item.url + ' · ' + item.context + ' · ' + item.requestCount + ' ' + __('requests', 'ultracache')
                        + (item.durationMs != null ? ' · ' + item.durationMs + ' ms' : '')
                        + ' · ' + (!item.available ? __('No delivery marker was observed', 'ultracache') : !item.completed ? __('Observation did not finish', 'ultracache')
                            : item.mode === 'enabled' && item.requestCount > 0 && item.success !== true ? __('Request failed', 'ultracache')
                            : item.browserVisible ? __('Cookie visible to JavaScript', 'ultracache') : __('Cookie not visible to JavaScript', 'ultracache'))
                        + (item.writerObservationTruncated ? ' · ' + __('Additional browser writes were not retained', 'ultracache') : ''))),
                    ...(issuance.relatedParts || []).map(part => h('p', {key: 'part-' + part.id},
                        __('Declared dependency in an observed part:', 'ultracache') + ' ' + part.label + ' · ' + part.scope
                        + (part.reviewRequired ? ' · ' + __('Part analysis needs review after provider or settings changes.', 'ultracache') : '')
                        + (part.fullRequestContext ? ' · ' + __('Full request context; this is not proof of an isolated cookie effect.', 'ultracache') : ''))),
                    h('p', null, __('These are sequential browser observations. Independent clean cookie contexts and functional equivalence have not yet been established.', 'ultracache')),
                ]) : null,
                row.description ? h('p', {key: 'description'}, row.description) : null,
                ...(row.reviewed?.sources || []).map((url, position) => h('p', {key: 'source-' + position}, h('a', {href: url, target: '_blank', rel: 'noreferrer'}, url))),
            ])))];
        };
		return h('section', { className: 'uc-cookie-policy-editor', 'aria-label': __('Cookie policy', 'ultracache') }, [
			h(CookieHtmlDialog, { key: 'html-review', review, onClose: closeReview, onChoose: index => showHtml(review.row, index), onOriginal: original,
				inventory: model?.scan?.result?.sampleInventory }),
			h(CookieScan, { key: 'scan', onComplete: async () => setModel((await apiRequest('cookie_policy_editor')).policy) }),
			h('p', { key: 'intro' }, __('Public pages share the same cached HTML by default. Plugins keep their normal cookie, consent and browser requests. The cookie database identifies providers and purposes; it does not create HTML variants. Scan to review observed changes and related dynamic parts. Save & Apply commits your choices.', 'ultracache')),
			model?.inheritedSource === 'Imported defaults' ? h('p', { key: 'panel-choices' }, __('Imported panel rules cannot replace conflicting local choices. Match the choices in both editors, or restore inherited choices here before importing.', 'ultracache')) : null,
			error ? h('p', { key: 'error', role: 'alert', className: 'uc-warning-box' }, error) : null,
			notice ? h('p', { key: 'notice', role: 'status' }, notice) : null,
			!model ? h('p', { key: 'loading' }, __('Loading cookie policy…', 'ultracache')) : h('div', { key: 'editor' }, [
				h('p', { key: 'site-only' }, __('Cookies observed on this site and your saved custom rules.', 'ultracache')),
				model.scan?.result ? h('div', { key: 'coverage', className: 'uc-cookie-scan-summary' }, [
					model.scan.reviewRequired ? h('p', {key: 'review'}, __('Scanner, providers or related settings changed since this evidence was collected. Saved choices remain active. Rescan for fresh evidence, or explicitly review a proposal in your draft before Save & Apply.', 'ultracache')) : null,
					h('p', { key: 'status' }, (model.scan.status === 'done' ? __('Scan complete', 'ultracache') : __('Scan incomplete', 'ultracache')) + ' · '
						+ formatNumber(new Set([...(model.scan.result.sampleInventory || []), ...(model.scan.result.failures || [])].map(sample => sample.url)).size) + ' ' + __('pages attempted', 'ultracache') + ' · '
						+ formatNumber(model.scan.result.findings?.length || 0) + ' ' + __('cookies found', 'ultracache')),
					...(model.scan.result.failures || []).map(failure => h('p', { key: 'failure:' + failure.url + ':' + failure.context, className: 'uc-warning-box' },
						__('Incomplete: ', 'ultracache') + failure.context + ' · ' + failure.url + ' · ' + failure.message)),
				]) : null,
				h('p', { key: 'inherited' }, __('Inherited source: ', 'ultracache') + model.inheritedSource + ' · ' + __('Active rules: ', 'ultracache') + formatNumber(model.runtime.ruleCount)),
				model.runtime.mode === 'unsupported-native-litespeed' ? h('p', { key: 'native-litespeed', className: 'uc-warning-box' }, __('Native LiteSpeed HTML Cache does not apply the bundled cookie policy. The active column shows the rules actually used; application authentication and cart protections remain in force.', 'ultracache')) : null,
				h('div', { key: 'filters', className: 'flex flex-wrap gap-3 mt-4' }, [
					h('input', { key: 'search', type: 'search', value: search, placeholder: __('Search cookies or providers', 'ultracache'), 'aria-label': __('Search cookies or providers', 'ultracache'), onChange: event => { setSearch(event.target.value); setPage(1); }, className: 'uc-field-input' }),
					select(filter, value => { setFilter(value); setPage(1); }, { '': __('All decisions', 'ultracache'), ...actions }, __('Filter decisions', 'ultracache'), 'decision'),
					select(source, value => { setSource(value); setPage(1); }, { '': __('All sources', 'ultracache'), ...sources }, __('Filter sources', 'ultracache'), 'source'),
					select(size, value => { setSize(Number(value)); setPage(1); }, { 50: '50', 100: '100', 500: '500', 10000: __('All', 'ultracache') }, __('Rows per page', 'ultracache'), 'size'),
				]),
				h('div', { key: 'bulk', className: 'flex flex-wrap gap-3 mt-4' }, [
					select(bulk, setBulk, { ...actions, inherit: __('Restore inheritance', 'ultracache') }, __('Bulk decision', 'ultracache'), 'action'),
					h(Button, { key: 'apply', disabled: working || !Object.values(selected).some(Boolean), onClick: () => change(rows.filter(row => selected[row.key]), bulk) }, __('Apply to selected', 'ultracache')),
					h(Button, { key: 'restore', disabled: working || !Object.keys(choices).length, onClick: () => { setChoices({}); setNotice(''); } }, __('Restore all inherited choices', 'ultracache')),
				]),
				h('div', { key: 'table', className: 'uc-cookie-policy-table-wrap mt-4' }, h('table', { className: 'uc-cookie-policy-table' }, [
                    h('colgroup', {key: 'columns'}, ['select', 'name', 'choice', 'source', 'active', 'findings', 'html'].map(name => h('col', {key: name, className: 'uc-cookie-col-' + name}))),
					h('thead', { key: 'head' }, h('tr', null, [
						h('th', { key: 'select' }, h('input', { type: 'checkbox', 'aria-label': __('Select visible cookies', 'ultracache'), disabled: working,
							checked: visible.length > 0 && visible.every(row => selected[row.key]), onChange: event => { const checked = event.target.checked; setSelected(current => ({ ...current, ...Object.fromEntries(visible.map(row => [row.key, checked])) })); } })),
						...['Cookie / provider', 'Choice', 'Source', 'Active decision', 'Findings', 'HTML'].map(label => h('th', { key: label }, label === 'Choice'
							? admin.get('ui').renderLabelWithHelp(__('Choice', 'ultracache'), __('Shared keeps the same public HTML regardless of this cookie. Vary separates public HTML by this cookie’s value. Private excludes matching requests and responses from shared HTML caching.', 'ultracache'))
							: __(label, 'ultracache'))),
					])),
					h('tbody', { key: 'body' }, visible.flatMap(renderCookieRow)),
				])),
				h('div', { key: 'pages', className: 'flex items-center gap-3 mt-4' }, [
					h(Button, { key: 'previous', disabled: currentPage <= 1, onClick: () => setPage(currentPage - 1) }, __('Previous', 'ultracache')),
					h('span', { key: 'count' }, formatNumber(filtered.length) + ' · ' + currentPage + ' / ' + pages),
					h(Button, { key: 'next', disabled: currentPage >= pages, onClick: () => setPage(currentPage + 1) }, __('Next', 'ultracache')),
				]),
				h('div', { key: 'add', className: 'flex flex-wrap gap-3 mt-4' }, [
					h('input', { key: 'name', value: newName, disabled: working, placeholder: __('Cookie name or prefix*', 'ultracache'), 'aria-label': __('Cookie name or prefix*', 'ultracache'), onChange: event => setNewName(event.target.value), className: 'uc-field-input' }),
					select(newAction, setNewAction, actions, __('New cookie decision', 'ultracache'), 'action'),
					h(Button, { key: 'add', disabled: working || !newName.trim(), onClick: add }, __('Add cookie', 'ultracache')),
				]),
				h('p', { key: 'pending', className: 'text-sm mt-4' }, __('Choices are drafts until Save & Apply succeeds. Active decision shows the currently published policy.', 'ultracache')),
				h('div', { key: 'actions', className: 'flex flex-wrap gap-3' }, [
					h(Button, { key: 'save', variant: 'primary', disabled: working, onClick: save }, working ? __('Applying…', 'ultracache') : __('Save & Apply', 'ultracache')),
					h(Button, { key: 'reload', disabled: working, onClick: reload }, __('Reload saved policy', 'ultracache')),
                h(Button, { key: 'clean-history', disabled: working, onClick: cleanHistory }, __('Clean historical cookie combinations', 'ultracache')),
				]),
            h('p', { key: 'clean-history-help', className: 'text-sm mt-3' }, __('Forget remembered cookie combinations used as additional Warm targets. Existing HTML, active static routes, scan findings and cookie choices are kept. Published combinations can still be warmed; new visits can record combinations again.', 'ultracache')),
			]),
		]);
	}


	function CookieDatabaseCard() {
		return h(CookiePolicyEditor);
	}

	function PageOptimizationProgress() {
		const [progress, setProgress] = useState(null);
		const [error, setError] = useState('');
		const [loading, setLoading] = useState(false);
		const [downloading, setDownloading] = useState(false);
		const [page, setPage] = useState(1);
		const [revision, setRevision] = useState(0);
		useEffect(() => {
			let active = true;
			const controller = new AbortController();
			const refresh = async () => {
				setLoading(true);
				try {
					const result = await apiRequest('processing_progress', { page, per_page: 20 }, { signal: controller.signal });
					if (active) { setProgress(result.progress); setError(''); if (result.progress.page !== page) { setPage(result.progress.page); } }
				} catch (failure) {
					if (active) { setError(failure.message || String(failure)); }
				} finally {
					if (active) { setLoading(false); }
				}
			};
			refresh();
			return () => { active = false; controller.abort(); };
		}, [page, revision]);
		const states = { queued: __('Waiting', 'ultracache'), running: __('Running', 'ultracache'),
			done: __('Complete', 'ultracache'), failed: __('Failed', 'ultracache'), unavailable: __('Unavailable', 'ultracache') };
		const names = { collector: __('Collection', 'ultracache'), cleanup: __('Asset Cleanup', 'ultracache'),
			styles: __('CSS & Fonts', 'ultracache'), images: __('Images', 'ultracache'),
			iframes: __('Iframes & Embeds', 'ultracache'), javascript: __('JavaScript', 'ultracache') };
		const time = value => value ? new Date(value).toLocaleString() : '—';
		const changePage = next => { setProgress(null); setPage(next); };
		const download = async () => {
			setDownloading(true);
			try {
				const result = await apiRequest('processing_progress', { export: true });
				triggerFileDownload('ultracache-page-progress.json', JSON.stringify({
					format: 'ultracache-page-progress', exportedAt: new Date().toISOString(), site: window.location.origin,
					scope: 'all', progress: result.progress,
				}, null, 2), 'application/json');
			} catch (failure) { setError(failure.message || String(failure)); }
			finally { setDownloading(false); }
		};
		return h('section', { className: 'uc-optimization-progress', 'aria-label': __('Page optimization progress', 'ultracache') }, [
			h('div', { className: 'flex flex-wrap items-start justify-between gap-4', key: 'head' }, [
				h('div', { key: 'copy' }, [
					h('p', { className: 'text-sm text-zinc-400 mt-2', key: 'description' }, __('Snapshot of page preparation. Use Refresh to receive current progress. Background optimization continues independently.', 'ultracache')),
				]),
				h('div', { className: 'flex flex-wrap gap-2', key: 'actions' }, [
					h(Button, { key: 'refresh', disabled: loading, onClick: () => setRevision(value => value + 1) }, __('Refresh', 'ultracache')),
					h(Button, { key: 'download', disabled: downloading, onClick: download }, __('Download JSON', 'ultracache')),
				]),
				]),
			error ? h('div', { className: 'uc-warning-box', role: 'alert', key: 'error' }, [
				__('Could not refresh progress.', 'ultracache') + ' ' + error,
				progress ? ' ' + __('Showing the last received state.', 'ultracache') : '',
			]) : null,
			!progress && !error ? h('p', { key: 'loading' }, __('Loading progress…', 'ultracache')) : null,
			progress ? h('div', { key: 'pages' }, [
				h('p', { className: 'text-xs text-zinc-500', key: 'observed' }, __('Last received', 'ultracache') + ': ' + time(progress.observedAt)),
				!progress.items.length ? h('p', { key: 'empty', 'data-optimization-empty': '1' }, __('No current page preparation is recorded. Visit a public page or run Warmup to prepare selected optimizations.', 'ultracache')) : null,
				...progress.items.map(item => {
					const publication = item.publication;
					const label = publication.current
						? ({ preparing: __('Preparing', 'ultracache'), done: __('Optimized HTML published', 'ultracache'), failed: __('Preparation failed', 'ultracache') }[publication.state] || __('Publication state unavailable', 'ultracache'))
						: (publication.available ? __('Another version of this page is being served', 'ultracache') : __('No HTML is published for this version', 'ultracache'));
					return h('article', { className: 'border border-zinc-700 rounded-xl p-4 mt-3', key: item.id, 'data-optimization-page': item.id, 'data-publication-state': publication.state }, [
						h('div', { className: 'flex flex-wrap justify-between gap-2', key: 'head' }, [
							item.url ? h('a', { href: item.url, target: '_blank', rel: 'noopener noreferrer', className: 'break-all', key: 'url' }, item.url) : h('span', { key: 'url' }, __('URL unavailable for this earlier capture', 'ultracache')),
							h('span', { className: 'text-xs text-zinc-400', key: 'variant' }, item.variant.toUpperCase()),
						]),
						h('p', { className: 'text-sm', key: 'publication' }, label),
						item.metadataError ? h('p', { className: 'uc-warning-box text-sm', key: 'metadata-error' }, item.metadataError) : null,
						...item.results.map(result => h('div', { className: 'uc-optimization-result border-t border-zinc-700 py-2', key: result.key || result.subsystem,
							'data-subsystem': result.subsystem, 'data-processing-state': result.state }, [
							h('div', { className: 'flex justify-between gap-4', key: 'state' }, [
								h('strong', { key: 'name' }, names[result.subsystem] || result.subsystem),
								h('span', { key: 'status' }, states[result.state] || result.state),
							]),
							result.errorMessage ? h('p', { className: 'text-sm break-words', key: 'failure' }, result.errorCode + ': ' + result.errorMessage) : null,
							h('div', { className: 'text-xs text-zinc-500 mt-1', key: 'times' }, [
								__('Created', 'ultracache') + ': ' + time(result.createdAt),
								result.startedAt ? ' · ' + __('Started', 'ultracache') + ': ' + time(result.startedAt) : '',
								result.completedAt ? ' · ' + __('Finished', 'ultracache') + ': ' + time(result.completedAt) : '',
							]),
							])),
						]);
					}),
				h('div', { className: 'flex items-center gap-3 mt-4', key: 'pagination' }, [
					h(Button, { key: 'previous', disabled: page <= 1, onClick: () => changePage(page - 1) }, __('Previous', 'ultracache')),
					h('span', { className: 'text-xs', key: 'count' }, __('Page', 'ultracache') + ' ' + page + ' / ' + Math.max(1, Math.ceil(progress.total / progress.perPage))),
					h(Button, { key: 'next', disabled: page * progress.perPage >= progress.total, onClick: () => changePage(page + 1) }, __('Next', 'ultracache')),
					]),
				]) : null,
			]);
	}

	function ActivitySummaryCard({ stats, cssBundleDiagnostics, open, onToggle }) {
        const last = (stats && stats.lastCacheEvent) || {};
        const statusRows = [
            ['Last cache event', false, last.status || last.type || '—'],
        ];
        const timelineRows = [
            ['Last event time', formatLooseTime(last)],
            ['Last event URL', last.url || (last.payload && last.payload.url)],
            ['Last event reason', last.reason],
        ];

		const cssSummary = cssBundleDiagnostics || {};
		const cssFiles = cssSummary.files || {};
		const cssManifest = cssSummary.manifest || {};
		const cssSummaryRows = [
			['Bundles built', false, formatStatsNumber(stats, cssSummary.bundlesBuilt)],
			['Styles bundled/scanned', false, formatStatsNumber(stats, cssSummary.stylesBundled) + ' / ' + formatStatsNumber(stats, cssSummary.stylesScanned)],
			['Skipped/unresolved', false, formatStatsNumber(stats, cssSummary.stylesSkipped) + ' / ' + formatStatsNumber(stats, cssSummary.stylesUnresolved)],
			['Last CSS bundle warm', false, formatLooseTime(cssSummary.lastWarm || null)],
			['Bundle files / delayed fonts', false, formatNumber(cssFiles.bundleFiles || 0) + ' / ' + formatNumber(cssFiles.delayedFontFiles || 0)],
			['SQL registry entries / sources', false, formatNumber(cssManifest.entries || 0) + ' / ' + formatNumber(cssManifest.sourceUrls || 0)],
			['Missing main/delayed files', false, formatNumber(cssManifest.missingBundleFiles || 0) + ' / ' + formatNumber(cssManifest.missingDelayedFontFiles || 0)],
		];

		function renderSummaryRows(rows) {
			return h('div', { className: 'space-y-3' }, rows.map((row) => h('div', { className: 'flex items-center justify-between gap-4 py-2', key: row[0] }, [
				h('div', { className: 'text-sm text-white' }, row[0]),
				h(StatusPill, { ok: false, text: row[2], tone: 'neutral' }),
			])));
		}

		function renderStackRows(rows) {
			return h('div', { className: 'space-y-3' }, rows.filter((row) => row[1] !== null && typeof row[1] !== 'undefined' && row[1] !== '').map((row) => h('div', { className: 'py-2', key: row[0] }, [
				h('div', { className: 'text-sm text-white mb-1' }, row[0]),
				h('div', { className: 'text-xs text-zinc-300 break-all whitespace-pre-wrap' }, String(row[1])),
			])));
		}

		return h('div', { className: 'uc-card' }, [
			h('details', { className: 'uc-accordion uc-accordion--card', key: 'activity-summary', open: !!open }, [
				h('summary', { className: 'uc-accordion__summary', onClick: function(event) { event.preventDefault(); if (onToggle) { onToggle(); } } }, [
					h('div', { className: 'uc-accordion__summary-copy', key: 'copy' }, [
						h('div', { className: 'uc-accordion__title' }, __("Activity Summary", 'ultracache')),
						h('div', { className: 'uc-accordion__description' }, __("Recent cache operations and CSS bundle diagnostics.", 'ultracache')),
					]),
					h('span', { className: 'uc-accordion__chevron', 'aria-hidden': 'true', key: 'chevron' }, '▸'),
				]),
				h('div', { className: 'uc-accordion__body' }, [
			h('div', { className: 'uc-diagnostic-group', key: 'activity-status' }, [
				h('div', { className: 'uc-section-title' }, __("Recent status", 'ultracache')),
				renderSummaryRows(statusRows),
			]),
			h('div', { className: 'uc-diagnostic-group', key: 'activity-css-bundle-summary' }, [
				h('div', { className: 'uc-section-title' }, __("CSS Bundle Summary", 'ultracache')),
				renderSummaryRows(cssSummaryRows),
			]),
			h('div', { className: 'uc-diagnostic-group', key: 'activity-timeline' }, [
				h('div', { className: 'uc-section-title' }, __("Recent activity", 'ultracache')),
				renderStackRows(timelineRows),
			]),
				]),
			]),
		]);
	}

		return {
			PageOptimizationProgress,
			CookieDatabaseCard,
			CookieScan,
            PartScan,
            FrontendOptimization,
			ActivitySummaryCard,
		};
	}

	admin.define('dashboardSections', { createDashboardSections });
})(window);
