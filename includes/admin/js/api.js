/* UltraCache Admin - REST client and response normalization */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before api.js.');
	}

	const DEFAULT_QUEUE_BATCH_SIZE = 100;
	let ultracacheRestBase = '';
	let ultracacheRestNonce = '';
	let ultracacheRestNonceUrl = '';
	let ultracacheRestNonceRefreshPromise = null;
	let ultracacheRestNonceGeneration = 0;
	let ultracacheRestConfigurationGeneration = 0;
	let ultracacheFetch = null;
	let mediaReplacementConfirmationTokens = {};

	const mediaReplacementDestructiveTokenKeys = {
		media_library_replacement_delete: 'cleanupApply',
	};


	function captureMediaReplacementConfirmationTokens(data) {
		if (!data || typeof data !== 'object' || !data.confirmationTokens || typeof data.confirmationTokens !== 'object') {
			return;
		}
		Object.keys(data.confirmationTokens).forEach((key) => {
			const token = String(data.confirmationTokens[key] || '');
			if (token) {
				mediaReplacementConfirmationTokens[key] = token;
			}
		});
	}

	function configure(config) {
		const source = config && typeof config === 'object' ? config : {};
		ultracacheRestBase = String(source.restBase || '');
		ultracacheRestNonce = String(source.restNonce || '');
		ultracacheRestNonceUrl = String(source.restNonceUrl || '');
		ultracacheFetch = typeof source.fetch === 'function' ? source.fetch : null;
		ultracacheRestNonceGeneration += 1;
		ultracacheRestConfigurationGeneration += 1;
	}

	function captureRestNonceFromResponse(response, requestGeneration) {
		if (requestGeneration !== ultracacheRestNonceGeneration || !response || !response.ok || !response.headers || typeof response.headers.get !== 'function') {
			return;
		}

		const refreshedNonce = String(response.headers.get('X-WP-Nonce') || '').trim();
		if (refreshedNonce && refreshedNonce !== ultracacheRestNonce) {
			ultracacheRestNonce = refreshedNonce;
			ultracacheRestNonceGeneration += 1;
		}
	}

	function getUrlOrigin(url) {
		try {
			return new URL(String(url || ''), window.location.href).origin;
		} catch (error) {
			return '';
		}
	}

	function addNonceRefreshCacheBuster(url) {
		try {
			const parsed = new URL(String(url || ''), window.location.href);
			parsed.searchParams.set('_ultracache_nonce_refresh', String(Date.now()));
			return parsed.toString();
		} catch (error) {
			const separator = String(url || '').indexOf('?') === -1 ? '?' : '&';
			return String(url || '') + separator + '_ultracache_nonce_refresh=' + encodeURIComponent(String(Date.now()));
		}
	}

	function getRestAuthContext(requestUrl) {
		const adminOrigin = getUrlOrigin(ultracacheRestNonceUrl) || getUrlOrigin(window.location.href);
		const restOrigin = getUrlOrigin(requestUrl || ultracacheRestBase);
		return {
			adminOrigin: adminOrigin,
			restOrigin: restOrigin,
			sameOrigin: !!adminOrigin && !!restOrigin && adminOrigin === restOrigin,
		};
	}

	function getRestNonceFailureDetail(requestUrl, refreshSucceeded, refreshError) {
		const context = getRestAuthContext(requestUrl);
		const originDetail = context.adminOrigin && context.restOrigin
			? (' Admin origin: ' + context.adminOrigin + '; REST origin: ' + context.restOrigin + (context.sameOrigin ? ' (same origin).' : ' (different origins).'))
			: '';

		if (refreshError) {
			return ' Automatic WordPress REST nonce refresh also failed: ' + String(refreshError.message || refreshError) + originDetail;
		}

		if (refreshSucceeded) {
			return ' Automatic WordPress REST nonce refresh succeeded, but the fresh nonce was rejected on retry.' + originDetail +
				(context.sameOrigin
					? ' The authenticated WordPress session/cookie context changed or is being modified before the REST request reaches WordPress.'
					: ' The admin page and REST API are not using the same origin; their authenticated cookie context may not match.');
		}

		return originDetail;
	}

	async function refreshRestNonce() {
		if (ultracacheRestNonceRefreshPromise) {
			return ultracacheRestNonceRefreshPromise;
		}

		if (!ultracacheFetch || !ultracacheRestNonceUrl) {
			throw new Error('WordPress REST nonce refresh is unavailable.');
		}

		ultracacheRestNonceRefreshPromise = (async () => {
			const configurationGeneration = ultracacheRestConfigurationGeneration;
			const refreshUrl = addNonceRefreshCacheBuster(ultracacheRestNonceUrl);
			let response;

			try {
				response = await ultracacheFetch(refreshUrl, {
					method: 'GET',
					credentials: 'include',
					cache: 'no-store',
				});
			} catch (error) {
				throw new Error('WordPress REST nonce refresh request failed: ' + (error && error.message ? error.message : 'network error') + '.');
			}

			let nonce = '';
			try {
				nonce = String(await response.text()).trim();
			} catch (error) {
				throw new Error('WordPress REST nonce refresh returned HTTP ' + Number(response.status || 0) + ' but its response body could not be read.');
			}

			if (!response.ok || !nonce || nonce === '0' || nonce === '-1') {
				const bodyPreview = getRestBodyPreview(nonce);
				throw new Error(
					'WordPress REST nonce refresh returned HTTP ' + Number(response.status || 0) +
					(bodyPreview ? (' with response "' + bodyPreview + '"') : ' with an empty response') + '.'
				);
			}

			if (configurationGeneration !== ultracacheRestConfigurationGeneration) {
				throw new Error('WordPress REST client configuration changed during nonce refresh. Retry the action.');
			}
			ultracacheRestNonce = nonce;
			ultracacheRestNonceGeneration += 1;
			return nonce;
		})();

		try {
			return await ultracacheRestNonceRefreshPromise;
		} finally {
			ultracacheRestNonceRefreshPromise = null;
		}
	}

	function getRestErrorMessage(subAction, route, requestUrl, response, data, fallbackMessage) {
		const method = route && route.method ? String(route.method) : 'GET';
		const path = route && route.path ? '/' + String(route.path).replace(/^\/+/, '') : String(subAction || 'unknown');
		const status = response && typeof response.status !== 'undefined' ? Number(response.status || 0) : 0;
		const code = data && data.code ? String(data.code) : '';
		const message = fallbackMessage ||
			(data && data.message ? String(data.message) : '') ||
			(data && data.data && data.data.message ? String(data.data.message) : '') ||
			(status ? ('HTTP ' + status) : 'Request failed.');
		return 'UltraCache REST failed: ' + method + ' ' + path + (status ? (' returned HTTP ' + status) : '') + (code ? (' (' + code + ')') : '') + '. ' + message;
	}

	function getRestBodyPreview(body) {
		const preview = String(body || '').replace(/\s+/g, ' ').trim();
		return preview.length > 500 ? preview.slice(0, 500) : preview;
	}

	async function readActionResponse(response, requestOptions) {
		const contentType = response.headers && response.headers.get ? String(response.headers.get('Content-Type') || '') : '';
		if (!contentType.includes('application/x-ndjson')) { return { response, text: await response.text() }; }
		let pending = '', terminal = null;
		const consume = (line) => {
			if (!line.trim()) { return; }
			const frame = JSON.parse(line);
			if (frame.type === 'progress') {
				if (typeof requestOptions.onProgress === 'function') {
					try { requestOptions.onProgress(frame.job); }
					catch (error) {
						try {
							const core = typeof admin.get === 'function' ? admin.get('core') : null;
							if (core && core.reportNonFatalAdminError) { core.reportNonFatalAdminError('dashboard.action.progress', error, {severity: 'error'}); }
						} catch (reportError) { /* Progress reporting cannot cancel the action result. */ }
					}
				}
			} else if (frame.type === 'response' && !terminal && typeof frame.status === 'number' && frame.data && typeof frame.data === 'object') {
				terminal = frame;
			} else { throw new Error('The Warm response contained an invalid progress record.'); }
		};
		if (response.body && typeof response.body.getReader === 'function') {
			const reader = response.body.getReader(), decoder = new window.TextDecoder();
			try {
				while (true) {
					const part = await reader.read();
					if (part.done) { pending += decoder.decode(); break; }
					pending += decoder.decode(part.value, {stream: true});
					let end;
					while ((end = pending.indexOf('\n')) !== -1) { consume(pending.slice(0, end)); pending = pending.slice(end + 1); }
				}
			} finally { reader.releaseLock(); }
			consume(pending);
		} else { String(await response.text()).split('\n').forEach(consume); }
		if (!terminal) { throw new Error('The Warm execution response ended before its actual result was received.'); }
		return { response: {status: terminal.status, ok: terminal.status >= 200 && terminal.status < 300, headers: response.headers}, text: JSON.stringify(terminal.data) };
	}

	function parseRestJsonText(responseText) {
		const original = String(responseText || '');
		const trimmed = original.trim();
	
		if (!trimmed) {
			return { data: null, noisy: false, noisePreview: '' };
		}
	
		try {
			return { data: JSON.parse(trimmed), noisy: false, noisePreview: '' };
		} catch (directError) {
			// Continue with the noisy-response fallback below.
		}
	
		// Recover only a complete final JSON body after ordinary PHP diagnostics.
		// Never search scripts, proxy/error HTML or competing JSON fragments.
		let remaining = trimmed;
		let noise = '';
		for (let index = 0; index < 32; index += 1) {
			const warning = remaining.match(/^(?:<br\s*\/?>\s*)*(?:<b>)?(?:PHP )?(?:Warning|Notice|Deprecated|Strict Standards)(?:<\/b>)?:[^\r\n]*? on line (?:<b>)?\d+(?:<\/b>)?(?:<br\s*\/?>)?(?=\s|[\[{]|$)/i);
			if (!warning || noise.length + warning[0].length > 65536) { break; }
			const plainWarning = warning[0].replace(/<\/?b>|<br\s*\/?>/gi, '');
			if (/[<>]/.test(plainWarning)) { break; }
			noise += warning[0];
			remaining = remaining.slice(warning[0].length).trim();
			try {
				const data = JSON.parse(remaining);
				return {
					data,
					noisy: true,
					noisePreview: getRestBodyPreview(noise),
				};
			} catch (candidateError) {
				// Another complete PHP warning may precede the final response.
			}
		}
	
		return { data: null, noisy: false, noisePreview: '' };
	}

	async function apiRequest(subAction, params = {}, requestOptions = {}) {
		const warm = subAction === 'crawl_page';
		if (!warm && !['settings', 'save_settings'].includes(subAction)) { return apiRequestRaw(subAction, params, requestOptions); }
		// This is correlation, not authorization or permission to perform work.
		const random = new Uint8Array(16);
		if (window.crypto && window.crypto.getRandomValues) { window.crypto.getRandomValues(random); }
		else { for (let i = 0; i < random.length; i += 1) { random[i] = Math.floor(Math.random() * 256); } }
		const id = warm && requestOptions.warmOperationId ? String(requestOptions.warmOperationId)
			: (warm ? 'ultracache_warm_' : 'ultracache_settings_') + Array.from(random, byte => byte.toString(16).padStart(2, '0')).join('');
		const options = Object.assign({}, requestOptions, warm ? { warmOperationId: id } : { settingsOperationId: id });
		const cancelled = () => warm && typeof requestOptions.shouldCancel === 'function' && requestOptions.shouldCancel();
		const paused = () => ({ observationPaused: true, operationId: id });
		const report = (stage, error) => {
			const core = typeof admin.get === 'function' ? admin.get('core') : null;
			if (core && typeof core.reportNonFatalAdminError === 'function') { core.reportNonFatalAdminError((warm ? 'warm.' : 'settings.') + stage, error, { severity: 'error' }); }
		};
		let originalError = null;
		// A saved page operation already sent its POST. Resume only observes it.
		if (!(warm && requestOptions.observeOnly && requestOptions.warmOperationId)) {
			if (typeof requestOptions.onOperationStart === 'function') {
				try { await requestOptions.onOperationStart(id); }
				catch (error) { report('operation-checkpoint', error); }
			}
			try { return await apiRequestRaw(subAction, params, options); }
			catch (error) {
				const actualResult = error.data && (warm ? typeof error.data.success === 'boolean' : error.data.settingsSaved !== undefined);
				if (actualResult || (error.rest && error.rest.status >= 400 && error.rest.status < 500)
					|| (requestOptions.signal && requestOptions.signal.aborted)) { throw error; }
				originalError = error;
				report('execution-response', error);
			}
		}
		while (true) {
			if (cancelled()) { return paused(); }
			let response;
			try { response = await apiRequestRaw('queue_status', { id }, requestOptions); }
			catch (readError) {
				if (readError.operationUnconfirmed || (requestOptions.signal && requestOptions.signal.aborted)
					|| (readError.rest && [401, 403].includes(Number(readError.rest.status)))) {
					if (warm) { readError.operationUnconfirmed = true; readError.operationId = id; }
					throw readError;
				}
				report('result-read', readError);
				if (cancelled()) { return paused(); }
				await new Promise(resolve => window.setTimeout(resolve, 500));
				continue;
			}
			const job = response && response.job;
			if (!job || job.id !== id) {
				report('result-read', new Error('Result observation did not contain the original operation.'));
				await new Promise(resolve => window.setTimeout(resolve, 500));
				continue;
			}
			if (typeof requestOptions.onProgress === 'function') { requestOptions.onProgress(job); }
			if (['done', 'failed'].includes(job.status)) {
				const result = job.result || { success: false, message: job.message };
				if (job.status === 'failed' || (result.success === false && !result.skipped)) {
					const error = new Error(result.message || job.message || 'Operation failed.');
					error.data = result;
					error.rest = Object.assign({}, originalError && originalError.rest, { status: Number(job.responseHttpStatus || job.settingsHttpStatus || 500), code: result.code || 'operation_failed', message: error.message });
					throw error;
				}
				return result;
			}
			await new Promise(resolve => window.setTimeout(resolve, 500));
		}
	}

	async function apiRequestRaw(subAction, params = {}, requestOptions = {}) {
		const routes = {
			critical_css_status: { path: 'critical-css', method: 'GET' },
			critical_css_action: { path: 'critical-css', method: 'POST' },
			stats: { path: 'stats', method: 'GET' },
            cookie_policy_editor: { path: 'cookie-policies', method: 'GET' },
            cookie_policy_save: { path: 'cookie-policies', method: 'POST' },
            cookie_policy_clean_history: { path: 'cookie-policies/clean-history', method: 'POST' },
            cookie_scan_targets: { path: 'cookie-scan/targets', method: 'GET' },
            part_scan_read: { path: 'part-scan/work', method: 'GET' },
            part_scan_work: { path: 'part-scan/work', method: 'POST' },
            cookie_scan_read: { path: 'cookie-scan/work', method: 'GET' },
            cookie_scan_work: { path: 'cookie-scan/work', method: 'POST' },
			processing_progress: { path: 'processing-progress', method: 'GET' },
			purge_all: { path: 'purge-all', method: 'POST' },
			storage_diagnostics_refresh: { path: 'diagnostics/storage/refresh', method: 'POST' },
			lcp_observations_query: { path: 'lcp-observations', method: 'GET' },
			lcp_observation_detail: { path: 'lcp-observations/detail', method: 'GET' },
			lcp_observation_manual_selector: { path: 'lcp-observations/manual-selector', method: 'POST' },
			lcp_observation_action: { path: 'lcp-observations/action', method: 'POST' },
			compression_capabilities: { path: 'compression/capabilities', method: 'POST' },
			setup_plan: { path: 'setup/plan', method: 'GET' },
			setup_apache_static_capability: { path: 'setup/apache-static-capability', method: 'POST' },
			setup_wizard_status: { path: 'setup/wizard', method: 'GET' },
			setup_wizard_update: { path: 'setup/wizard', method: 'POST' },
			get_crawl_urls: { path: 'crawl-urls', method: 'GET' },
			inspect_url: { path: 'inspect-url', method: 'POST' },
			crawl_page: { path: 'crawl-page', method: 'POST' },
			build_frontpage_css: { path: 'build-frontpage-css', method: 'POST' },
			warm_frontpage_html: { path: 'warm-frontpage-html', method: 'POST' },
			warm_frontpage_html_css: { path: 'warm-frontpage-html-css', method: 'POST' },
			get_media_ids: { path: 'media-ids', method: 'GET' },
			optimize_id: { path: 'optimize-id', method: 'POST' },
			optimize_local_asset: { path: 'optimize-local-asset', method: 'POST' },
			optimize_media: { path: 'optimize-media', method: 'POST' },
			media_conversion_test_latest: { path: 'media/conversion-test', method: 'GET' },
			media_conversion_test_run: { path: 'media/conversion-test', method: 'POST' },
			media_library_replacement_status: { path: 'media/library-replacement/status', method: 'GET' },
			media_library_replacement_session: { path: 'media/library-replacement/session', method: 'POST' },
			media_library_replacement_restart: { path: 'media/library-replacement/restart', method: 'POST' },
			media_library_replacement_recover: { path: 'media/library-replacement/recover', method: 'POST' },
			media_library_replacement_readiness_status: { path: 'media/library-replacement/readiness', method: 'GET' },
			media_library_replacement_readiness_scan: { path: 'media/library-replacement/readiness', method: 'POST' },
			media_library_replacement_blockers: { path: 'media/library-replacement/blockers', method: 'GET' },
			media_library_replacement_blocker_decisions: { path: 'media/library-replacement/blockers', method: 'POST' },
			media_library_replacement_prepare: { path: 'media/library-replacement/prepare', method: 'POST' },
			media_library_replacement_do: { path: 'media/library-replacement/do', method: 'POST' },
			media_library_replacement_verify: { path: 'media/library-replacement/verify', method: 'POST' },
			media_library_replacement_rollback: { path: 'media/library-replacement/rollback', method: 'POST' },
			media_library_replacement_delete_confirm: { path: 'media/library-replacement/delete/confirm', method: 'POST' },
			media_library_replacement_delete: { path: 'media/library-replacement/delete', method: 'POST' },
			media_library_replacement_preview: { path: 'media/library-replacement/preview', method: 'GET' },
			media_library_replacement_db_preview: { path: 'media/library-replacement/replacements/preview', method: 'GET' },
			media_library_replacement_cleanup_preview: { path: 'media/library-replacement/cleanup/preview', method: 'GET' },
			media_queue_status: { path: 'media-queue/status', method: 'GET' },
			media_queue_rebuild: { path: 'media-queue/rebuild', method: 'POST' },
			media_queue_process: { path: 'media-queue/process', method: 'POST' },
			media_homepage_discover: { path: 'media-queue/homepage-discover', method: 'POST' },
			media_homepage_process: { path: 'media-queue/homepage-process', method: 'POST' },
			media_manual_session: { path: 'media-queue/manual-session', method: 'POST' },
			media_background_control: { path: 'media-queue/background-work', method: 'POST' },
			media_queue_retry_failed: { path: 'media-queue/retry-failed', method: 'POST' },
			media_queue_requeue_completed_regeneration: { path: 'media-queue/requeue-completed-regeneration', method: 'POST' },
			media_queue_clear_completed: { path: 'media-queue/clear-completed', method: 'POST' },
			varnish_queue_failures: { path: 'varnish/queue-failures', method: 'GET' },
			varnish_discover: { path: 'varnish/discover', method: 'POST' },
			varnish_test: { path: 'varnish/test', method: 'POST' },
			varnish_behavior_test: { path: 'varnish/test-behavior', method: 'POST' },
			varnish_performance_snapshot: { path: 'varnish/performance-snapshot', method: 'POST' },
			varnish_flush_all: { path: 'varnish/flush-all', method: 'POST' },
			opcache_flush: { path: 'opcache/flush', method: 'POST' },
			apcu_flush: { path: 'apcu/flush', method: 'POST' },
			litespeed_flush: { path: 'litespeed/flush', method: 'POST' },
			external_caches_redetect: { path: 'external-caches/redetect', method: 'POST' },
			object_cache_test: { path: 'object-cache/backend-test', method: 'POST' },
			object_cache_flush: { path: 'object-cache/flush', method: 'POST' },
			cache_conflicts_status: { path: 'cache-conflicts/status', method: 'POST' },
			remove_conflicting_cache_dropins: { path: 'cache-conflicts/remove-dropins', method: 'POST' },
			performance_profile_last: { path: 'performance-profile/last', method: 'GET' },
			performance_profile_clear: { path: 'performance-profile/clear', method: 'POST' },
			runtime_js_scan_targets: { path: 'runtime-js-scan/targets', method: 'GET' },
			runtime_js_scan_work_read: { path: 'runtime-js-scan/work', method: 'GET' },
			runtime_js_scan_work_save: { path: 'runtime-js-scan/work', method: 'POST' },
			runtime_js_scan_strategy_state: { path: 'runtime-js-scan/strategy-state', method: 'POST' },
			runtime_js_scan_token: { path: 'runtime-js-scan/token', method: 'POST' },
			runtime_js_scan_report: { path: 'runtime-js-scan/report', method: 'GET' },
			runtime_js_scan_submit: { path: 'runtime-js-scan/report', method: 'POST' },
			runtime_js_scan_parse_console: { path: 'runtime-js-scan/parse-console', method: 'POST' },
			runtime_js_diagnostic_queue_run: { path: 'runtime-js-diagnostic-queue/run', method: 'POST' },
			runtime_js_diagnostic_queue_start: { path: 'runtime-js-diagnostic-queue/start', method: 'POST' },
			runtime_js_diagnostic_queue_status: { path: 'runtime-js-diagnostic-queue/status', method: 'GET' },
			runtime_js_diagnostic_queue_pause: { path: 'runtime-js-diagnostic-queue/pause', method: 'POST' },
			runtime_js_diagnostic_queue_resume: { path: 'runtime-js-diagnostic-queue/resume', method: 'POST' },
			runtime_js_diagnostic_queue_cancel: { path: 'runtime-js-diagnostic-queue/cancel', method: 'POST' },
			manual_warm_session: { path: 'manual-warm/session', method: 'POST' },
			cron_warm_start: { path: 'cron-warm/start', method: 'POST' },
			cron_warm_stop: { path: 'cron-warm/stop', method: 'POST' },
			cron_warm_tick: { path: 'cron-warm/tick', method: 'POST' },
			admin_theme: { path: 'admin-theme', method: 'POST' },
			settings: { path: 'settings', method: 'POST' },
			read_settings: { path: 'settings', method: 'GET' },
			crawl_scope_summary: { path: 'crawl-scope-summary', method: 'GET' },
			errors_get: { path: 'errors', method: 'GET' },
			errors_update: { path: 'errors', method: 'POST' },
			save_settings: { path: 'settings', method: 'POST' },
			queue_action: { path: 'action-queue', method: 'POST' },
			queue_clear_history: { path: 'action-queue-history', method: 'POST' },
			queue_status: { path: 'action-queue/{id}', method: 'GET' },
			queue_run: { path: 'action-queue/{id}/run', method: 'POST' },
			delete_all_data: { path: 'delete-all-data', method: 'POST' },
			populate_query_allowlist: { path: 'query-string-allowlist/populate', method: 'POST' },
			font_patterns_scan: { path: 'font-patterns/scan-frontpage', method: 'POST' },
		};
	
		const route = routes[subAction];
		if (!route || !ultracacheRestBase) {
			throw new Error('REST route not available for action: ' + subAction);
		}
		if (!ultracacheFetch) {
			throw new Error('Browser fetch API is not available for UltraCache REST action: ' + subAction);
		}
	
		let payload = params;
		let requestUrl = ultracacheRestBase + route.path;
		if ((subAction === 'queue_status' || subAction === 'queue_run') && params && params.id) {
			requestUrl = ultracacheRestBase + route.path.replace('{id}', encodeURIComponent(String(params.id)));
		}
	
		if (route.method === 'GET' && params && typeof params === 'object') {
			const query = new URLSearchParams();
			Object.keys(params).forEach((key) => {
				if ((subAction === 'queue_status' || subAction === 'queue_run') && key === 'id') {
					return;
				}
				if (typeof params[key] === 'undefined' || params[key] === null || params[key] === '') {
					return;
				}
				query.append(key, String(params[key]));
			});
			const queryString = query.toString();
			if (queryString) {
				requestUrl += (requestUrl.indexOf('?') === -1 ? '?' : '&') + queryString;
			}
		}
	
		if (subAction === 'settings') {
			let normalizedValue = params.value;
			if (params.value === '1' || params.value === true) {
				normalizedValue = true;
			} else if (params.value === '0' || params.value === false) {
				normalizedValue = false;
			}
			payload = {
				[params.key]: normalizedValue,
			};
		} else if (subAction === 'save_settings') {
			payload = params.settings_json ? JSON.parse(params.settings_json) : {};
		} else if (subAction === 'queue_action') {
			payload = {
				action: params.action || '',
				params: params.params || {},
			};
			if (params.work && typeof params.work === 'object') { payload.work = params.work; }
			if (params.prepareOnly === true) { payload.prepareOnly = true; }
		} else if (subAction === 'varnish_behavior_test') {
			payload = Object.assign({ resumable: true }, params);
		}

		const confirmationTokenKey = mediaReplacementDestructiveTokenKeys[subAction] || '';
		if (route.method !== 'GET' && confirmationTokenKey && payload && typeof payload === 'object' && !payload.confirmationToken) {
			payload = Object.assign({}, payload, {
				confirmationToken: mediaReplacementConfirmationTokens[confirmationTokenKey] || '',
			});
		}
	
		let response = null;
		let data = null;
		let responseText = '';
		let trimmedResponseText = '';
		let nonceRetryAttempted = false;
		let nonceRefreshSucceeded = false;
		let nonceRefreshError = null;

		while (true) {
			const requestNonceGeneration = ultracacheRestNonceGeneration;
			response = null;
			data = null;
			responseText = '';
			trimmedResponseText = '';

			try {
				response = await ultracacheFetch(requestUrl, {
					...(requestOptions.signal ? {signal: requestOptions.signal} : {}),
					method: route.method,
					credentials: 'include',
					cache: 'no-store',
					headers: {
						'X-WP-Nonce': ultracacheRestNonce || '',
						...(subAction === 'queue_run' ? {Accept: 'application/x-ndjson, application/json'} : {}),
						...(requestOptions.settingsOperationId ? { 'X-UltraCache-Settings-Operation': requestOptions.settingsOperationId } : {}),
						...(requestOptions.warmOperationId ? { 'X-UltraCache-Warm-Operation': requestOptions.warmOperationId } : {}),
						...(route.method !== 'GET' ? { 'Content-Type': 'application/json' } : {}),
					},
					...(route.method !== 'GET' ? { body: JSON.stringify(payload) } : {}),
				});
			} catch (error) {
				const wrapped = new Error(getRestErrorMessage(subAction, route, requestUrl, { status: 0 }, null, error && error.message ? error.message : 'Network request failed.'));
				wrapped.data = null;
				wrapped.rest = { action: subAction, method: route.method, path: route.path, url: requestUrl, status: 0, code: 'network_error' };
				throw wrapped;
			}

			captureRestNonceFromResponse(response, requestNonceGeneration);

			try {
				const received = await readActionResponse(response, requestOptions);
				response = received.response;
				responseText = received.text;
			} catch (error) {
				const wrapped = new Error(getRestErrorMessage(subAction, route, requestUrl, response, null, error && error.message ? error.message : 'Could not read response body.'));
				wrapped.data = null;
				wrapped.rest = {
					action: subAction,
					method: route.method,
					path: route.path,
					url: requestUrl,
					status: response.status,
					code: 'response_body_unreadable',
				};
				throw wrapped;
			}

			trimmedResponseText = String(responseText || '').trim();
			if (trimmedResponseText) {
				const parsedResponse = parseRestJsonText(responseText);
				data = parsedResponse.data;

				if (!data) {
					const preview = getRestBodyPreview(trimmedResponseText);
					const wrapped = new Error(getRestErrorMessage(
						subAction,
						route,
						requestUrl,
						response,
						null,
						'Invalid JSON response. Response preview: ' + (preview || '[empty]')
					));
					wrapped.data = null;
					wrapped.rest = {
						action: subAction,
						method: route.method,
						path: route.path,
						url: requestUrl,
						status: response.status,
						code: 'invalid_json',
						bodyPreview: preview,
					};
					throw wrapped;
				}

				if (parsedResponse.noisy) {
					if (data && typeof data === 'object') {
						try {
							Object.defineProperty(data, '__ultracacheNoisyRestResponse', {
								value: {
									action: subAction,
									method: route.method,
									path: route.path,
									status: response.status,
									preview: parsedResponse.noisePreview || '',
								},
								enumerable: false,
							});
						} catch (propertyError) {
							data.__ultracacheNoisyRestResponse = { action: subAction, method: route.method, path: route.path, status: response.status, preview: parsedResponse.noisePreview || '' };
						}
					}
				}
			}

			if (
				!nonceRetryAttempted &&
				response.status === 403 &&
				data &&
				String(data.code || '') === 'rest_cookie_invalid_nonce'
			) {
				nonceRetryAttempted = true;
				if (requestNonceGeneration !== ultracacheRestNonceGeneration) {
					// Another request already advanced the nonce while this one ran.
					continue;
				}
				try {
					await refreshRestNonce();
					nonceRefreshSucceeded = true;
				} catch (nonceError) {
					nonceRefreshError = nonceError instanceof Error ? nonceError : new Error(String(nonceError || 'Unknown nonce refresh failure.'));
					break;
				}
				continue;
			}

			break;
		}
	
		captureMediaReplacementConfirmationTokens(data);

		if (!response.ok) {
			let message = getRestErrorMessage(subAction, route, requestUrl, response, data, '');
			if (
				response.status === 403 &&
				data &&
				String(data.code || '') === 'rest_cookie_invalid_nonce'
			) {
				message += getRestNonceFailureDetail(requestUrl, nonceRefreshSucceeded, nonceRefreshError);
			}
			const error = new Error(message);
			error.data = data;
			error.rest = {
				action: subAction,
				method: route.method,
				path: route.path,
				url: requestUrl,
				status: response.status,
				code: data && data.code ? String(data.code) : '',
				message: data && data.message ? String(data.message) : '',
				nonceRefreshAttempted: nonceRetryAttempted,
				nonceRefreshSucceeded: nonceRefreshSucceeded,
				nonceRefreshError: nonceRefreshError ? String(nonceRefreshError.message || nonceRefreshError) : '',
				authContext: getRestAuthContext(requestUrl),
			};
			throw error;
		}
	
		if (!trimmedResponseText && response.status !== 204) {
			const error = new Error(getRestErrorMessage(subAction, route, requestUrl, response, null, 'Empty response body.'));
			error.data = null;
			error.rest = {
				action: subAction,
				method: route.method,
				path: route.path,
				url: requestUrl,
				status: response.status,
				code: 'empty_response',
			};
			throw error;
		}
	
		if (data && data.job && data.job.status === 'unconfirmed') {
			const error = new Error(data.job.message || 'The original action result is unconfirmed.');
			error.operationUnconfirmed = true;
			error.operationId = data.job.id;
			error.data = data;
			error.rest = { action: subAction, method: route.method, path: route.path, status: response.status, code: 'action_result_unconfirmed', message: error.message };
			throw error;
		}

		if (data && data.success === false && !data.skipped && !route.allowFailureResult) {
			const responseMessage =
				(data.data && data.data.message) ||
				data.message ||
				'Request failed.';
			const error = new Error('UltraCache request failed: ' + route.method + ' /' + route.path + '. ' + responseMessage);
			error.data = data;
			error.rest = {
				action: subAction,
				method: route.method,
				path: route.path,
				url: requestUrl,
				status: response.status,
				code: data && data.code ? String(data.code) : '',
				message: responseMessage,
			};
			throw error;
		}
	
		if (subAction === 'varnish_behavior_test' && data && data.job) {
			let job = data.job;
			const jobId = job.id;
			let observationOnly = false;
			while (job && !['done', 'failed'].includes(job.status)) {
				if (typeof requestOptions.onProgress === 'function') { requestOptions.onProgress(job); }
				let next;
				try {
					next = await apiRequest(observationOnly ? 'queue_status' : 'queue_run', { id: jobId }, requestOptions);
					if (!next || !next.job || next.job.id !== jobId) {
						throw new Error('Varnish test progress response did not contain its original job.');
					}
				} catch (error) {
					const actual = error && error.data && error.data.job;
					if (actual && actual.id === jobId && ['done', 'failed'].includes(actual.status)) {
						job = actual;
						break;
					}
					if ((error.rest && error.rest.status >= 400 && error.rest.status < 500)
						|| (requestOptions.signal && requestOptions.signal.aborted)) { throw error; }
					// A lost reply does not establish the outcome of the known job.
					// Read that same durable row before its next resumable step.
					const core = typeof admin.get === 'function' ? admin.get('core') : null;
					if (core && typeof core.reportNonFatalAdminError === 'function') {
						core.reportNonFatalAdminError(observationOnly ? 'varnish.test.result-read' : 'varnish.test.execution-response', error, { severity: 'error' });
					}
					observationOnly = true;
					await new Promise(resolve => window.setTimeout(resolve, 200));
					continue;
				}
				job = next.job;
				observationOnly = false;
				if (job && !['done', 'failed'].includes(job.status)) { await new Promise(resolve => window.setTimeout(resolve, 200)); }
			}
			if (!job) { throw new Error('Varnish test progress response did not contain its job.'); }
			if (typeof requestOptions.onProgress === 'function') { requestOptions.onProgress(job); }
			const result = job.result || { success: false, message: job.message || 'Varnish test failed.' };
			if (job.status === 'failed') {
				const error = new Error(result.message || job.message || 'Varnish test failed.');
				error.data = result;
				error.rest = { action: subAction, method: route.method, path: route.path, status: response.status, code: 'varnish_test_failed' };
				throw error;
			}
			return result;
		}
		return data;
	}

	function normalizeBatchResponse(data, cursor, limit) {
		const normalizedCursor = typeof cursor === 'string' ? cursor : '';
		const normalizedLimit = Math.max(1, Number(limit || DEFAULT_QUEUE_BATCH_SIZE));
	
		if (Array.isArray(data)) {
			const total = data.length;
			// A bare legacy array supplies no resumable server cursor. Treat the
			// supplied inventory as complete instead of truncating and looping it.
			const items = data.slice();
			return {
				items,
				total,
				cursor: normalizedCursor,
				limit: Math.max(normalizedLimit, total),
				nextCursor: '',
				nextOffset: items.length,
				processed: items.length,
				hasMore: false,
			};
		}
	
		if (!data || typeof data !== 'object') {
			throw new Error('UltraCache REST failed: batch endpoint returned an invalid payload. Expected a JSON object or array.');
		}
	
		const source = data;
		const items = Array.isArray(source.items) ? source.items : [];
		const queue = source.queue && typeof source.queue === 'object' ? source.queue : null;
		const total = Math.max(items.length, Number(source.total || 0));
		const queueCompleted = queue
			? Math.max(0, Number(queue.done || 0)) + Math.max(0, Number(queue.skipped || 0)) + Math.max(0, Number(queue.failed || 0))
			: 0;
		const processed = typeof source.processed !== 'undefined'
			? Math.max(0, Number(source.processed || 0))
			: Math.max(0, Number(source.nextOffset ? source.nextOffset : items.length));
		const nextCursor = typeof source.nextCursor === 'string' ? source.nextCursor : '';
		const queueBuilding = queue ? !queue.buildComplete : false;
		const hasMore = typeof source.hasMore !== 'undefined' ? !!source.hasMore : !!nextCursor;
		const waitingForQueueBuild = !!source.waitingForQueueBuild || (queueBuilding && !items.length && hasMore);
		const retryAfterMs = waitingForQueueBuild
			? Math.max(250, Math.min(5000, Number(source.retryAfterMs || 500)))
			: 0;
	
		return {
			items,
			discoveryErrorCount: Math.max(0, Number(source.discoveryErrorCount || 0)),
			discoveryErrors: Array.isArray(source.discoveryErrors) ? source.discoveryErrors : [],
			diagnosticErrors: Array.isArray(source.diagnosticErrors) ? source.diagnosticErrors : [],
			total,
			workTotal: typeof source.workTotal !== 'undefined' ? Math.max(0, Number(source.workTotal || 0)) : total,
			attachmentTotal: typeof source.attachmentTotal !== 'undefined' ? Math.max(0, Number(source.attachmentTotal || total)) : total,
			cursor: typeof source.cursor === 'string' ? source.cursor : normalizedCursor,
			limit: typeof source.limit !== 'undefined' ? Number(source.limit || normalizedLimit) : normalizedLimit,
			nextCursor: nextCursor,
			nextOffset: typeof source.nextOffset !== 'undefined' ? Number(source.nextOffset || processed) : processed,
			processed: processed,
			queueCompleted: queueCompleted,
			queueStatusErrors: Array.isArray(source.statusErrors) ? source.statusErrors : (queue && Array.isArray(queue.statusErrors) ? queue.statusErrors : []),
			queueBuilding: queueBuilding,
			waitingForQueueBuild: waitingForQueueBuild,
			retryAfterMs: retryAfterMs,
			queueWaitReason: source.queueWaitReason ? String(source.queueWaitReason) : '',
			queueProgressToken: source.queueProgressToken ? String(source.queueProgressToken) : '',
			buildGeneration: source.buildGeneration ? String(source.buildGeneration) : (queue && queue.rebuildGeneration ? String(queue.rebuildGeneration) : ''),
			buildOffset: typeof source.buildOffset !== 'undefined' ? Math.max(0, Number(source.buildOffset || 0)) : (queue ? Math.max(0, Number(queue.buildOffset || 0)) : 0),
			queuePending: queue ? Math.max(0, Number(queue.pending || 0)) : 0,
			queueFailed: queue ? Math.max(0, Number(queue.failed || 0)) : 0,
			queueLocalAssetFailed: queue ? Math.max(0, Number(queue.localAssetFailed || 0)) : 0,
			queueSkipped: queue ? Math.max(0, Number(queue.skipped || 0)) : 0,
			queueAlreadyOptimized: queue ? Math.max(0, Number(queue.alreadyOptimized || queue.skipped || 0)) : 0,
			queueUnitParentTotal: queue ? Math.max(0, Number(queue.unitParentTotal || 0)) : 0,
			queueUnitRequiredParentTotal: queue ? Math.max(0, Number(queue.unitRequiredParentTotal || 0)) : 0,
			queueUnitMaterializedParents: queue ? Math.max(0, Number(queue.unitMaterializedParents || 0)) : 0,
			queueUnitMaterializedRequiredParents: queue ? Math.max(0, Number(queue.unitMaterializedRequiredParents || 0)) : 0,
			queueUnitUnmaterializedParents: queue ? Math.max(0, Number(queue.unitUnmaterializedParents || 0)) : 0,
			queueUnitCoverageComplete: queue ? !!queue.unitCoverageComplete : false,
			queueUnitTotal: queue ? Math.max(0, Number(queue.unitTotal || 0)) : 0,
			queueUnitRequiredTotal: queue ? Math.max(0, Number(queue.unitRequiredTotal || 0)) : 0,
			queueUnitRequiredCompleted: queue ? Math.max(0, Number(queue.unitRequiredCompleted || 0)) : 0,
			queueUnitPending: queue ? Math.max(0, Number(queue.unitPending || 0)) : 0,
			queueUnitProcessing: queue ? Math.max(0, Number(queue.unitProcessing || 0)) : 0,
			queueUnitDone: queue ? Math.max(0, Number(queue.unitDone || 0)) : 0,
			queueUnitFailed: queue ? Math.max(0, Number(queue.unitFailed || 0)) : 0,
			queueUnitSkipped: queue ? Math.max(0, Number(queue.unitSkipped || 0)) : 0,
			queueUnitRemaining: queue ? Math.max(0, Number(queue.unitRemaining || 0)) : 0,
			queueUnitOutstanding: queue ? Math.max(0, Number(queue.unitOutstanding || 0)) : 0,
			queueUnitInventoryComplete: queue ? !!queue.unitInventoryComplete : false,
			queueUnitIsComplete: queue ? !!queue.unitIsComplete : false,
			queueIsComplete: queue ? !!queue.isComplete : !!source.complete,
			needsRepair: queue ? !!queue.needsRepair : false,
			repair: source.repair && typeof source.repair === 'object' ? source.repair : null,
			message: source.message ? String(source.message) : '',
			hasMore: hasMore,
		};
	}

	admin.define('api', {
		configure,
		apiRequest,
		normalizeBatchResponse,
	});
})(window);
