/* UltraCache Admin - Warm-up policy and dashboard orchestration */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before warmup.js.');
	}

	const core = admin.get('core');
	const api = admin.get('api');
	if (!core || !api) {
		throw new Error('UltraCache admin core/api modules are required before warmup.js.');
	}

	const { __, sleep, reportNonFatalAdminError } = core;
	const { apiRequest, normalizeBatchResponse } = api;

	const WARM_HTML_JOB_TYPES = ['warm', 'warm_menu'];
	const WARM_CSS_JOB_TYPES = [
		'warm_css',
		'warm_menu_css',
		'warm_css_homepage',
		'warm_menu_css_homepage',
		'warm_css_shared',
		'warm_menu_css_shared',
		'warm_css_per_page',
		'warm_menu_css_per_page',
	];
	function normalizeCssBundleScopeValue(scope) {
		scope = String(scope || 'homepage').toLowerCase();
		return ['homepage', 'shared', 'per-page'].indexOf(scope) !== -1 ? scope : 'homepage';
	}

	function getFirstVisitCssBundleHandling(settings) {
		settings = settings || {};
		if (!!settings.pageAsyncBundleOnEntryEnabled) {
			return 'async';
		}
		if (!!settings.pageCssBundleOnEntryEnabled) {
			return 'on_entry';
		}
		return 'none';
	}

	function getFirstVisitCssBundlePatch(value) {
		value = String(value || 'none').toLowerCase();
		if ('async' === value) {
			return { pageCssBundleOnEntryEnabled: false, pageAsyncBundleOnEntryEnabled: true };
		}
		if ('on_entry' === value) {
			return { pageCssBundleOnEntryEnabled: true, pageAsyncBundleOnEntryEnabled: false };
		}
		return { pageCssBundleOnEntryEnabled: false, pageAsyncBundleOnEntryEnabled: false };
	}

	function getCssWarmJobType(baseScope, cssBundleScope) {
		const prefix = baseScope === 'menu' ? 'warm_menu_css' : 'warm_css';
		const scope = normalizeCssBundleScopeValue(cssBundleScope);
		if ('shared' === scope) {
			return prefix + '_shared';
		}
		if ('per-page' === scope) {
			return prefix + '_per_page';
		}
		return prefix + '_homepage';
	}

	function getCssWarmBundleLabel(scope, plural) {
		scope = normalizeCssBundleScopeValue(scope);
		if ('shared' === scope) {
			return plural ? 'Shared CSS Bundles' : 'Shared CSS Bundle';
		}
		if ('per-page' === scope) {
			return plural ? 'Separate CSS Bundles' : 'Separate CSS Bundle';
		}
		return plural ? 'Homepage CSS Bundles' : 'Homepage CSS Bundle';
	}

	function isWarmJobType(type) {
		return WARM_HTML_JOB_TYPES.indexOf(type) !== -1 || WARM_CSS_JOB_TYPES.indexOf(type) !== -1;
	}

	function isWarmCssJobType(type) {
		return WARM_CSS_JOB_TYPES.indexOf(type) !== -1;
	}

	function shouldBuildCssBundleForWarmJob(type) {
		return isWarmCssJobType(type);
	}

	function getWarmScopeForType(type) {
		return String(type || '').indexOf('warm_menu') === 0 ? 'menu' : 'full';
	}

	function getManualWarmOperation(type) {
		return String(type || '').indexOf('warm_menu') === 0 ? 'menu' : 'full_site';
	}

	function getWarmRequestUrl(url) {
		try {
			const parsed = new URL(String(url || ''), window.location.origin);
			parsed.hash = '';
			['ultracache_revalidate', 'ultracache_rt', 'ultracache_rv', 'ultracache_frontpage_css_scan', 'ultracache_css_v'].forEach((key) => {
				parsed.searchParams.delete(key);
			});
			parsed.searchParams.sort();
			return parsed.toString();
		} catch (error) {
			return String(url || '').split('#')[0];
		}
	}

	function getPipelineStageLabel(stage) {
		if ('html' === stage) {
			return 'HTML';
		}
		if ('css' === stage) {
			return 'CSS';
		}
		if ('lcp' === stage) {
			return 'LCP';
		}
		if ('varnish' === stage) {
			return 'Varnish';
		}
		if ('litespeed' === stage) {
			return 'LiteSpeed';
		}
		return String(stage || 'Pipeline');
	}

	function getPipelineStageStatus(result, stage) {
		const pipeline = result && result.pipeline && typeof result.pipeline === 'object' ? result.pipeline : {};
		const stages = pipeline.stages && typeof pipeline.stages === 'object' ? pipeline.stages : {};
		const stageResult = stages[stage] && typeof stages[stage] === 'object' ? stages[stage] : {};
		return String(stageResult.status || '');
	}

	function buildExternalCacheVariantSummary(stageResult) {
		const details = stageResult && stageResult.details && typeof stageResult.details === 'object' ? stageResult.details : {};
		const rows = (Array.isArray(details.refillDetails) ? details.refillDetails : [])
			.filter((row) => row && String(row.bucket || '').toLowerCase() === 'html');
		if (!rows.length) { return ''; }
		const verified = rows.filter((row) => row.success && row.cacheObserved !== false
			&& String(row.cacheStatus || row.refillStatus || '').toUpperCase() !== 'INCONCLUSIVE').length;
		if (rows.length === 1) {
			return 'HTML ' + (verified === 1 ? '✓' : (rows[0].success ? '?' : '✗'));
		}
		return 'HTML ' + verified + '/' + rows.length + ' ' + __('public cookie contexts', 'ultracache');
	}

	function buildWarmPipelineSummary(result) {
		const pipeline = result && result.pipeline && typeof result.pipeline === 'object' ? result.pipeline : {};
		const stages = pipeline.stages && typeof pipeline.stages === 'object' ? pipeline.stages : {};
		const parts = [];
		['html', 'css', 'lcp', 'varnish', 'litespeed'].forEach((stage) => {
			const stageResult = stages[stage] && typeof stages[stage] === 'object' ? stages[stage] : null;
			if (!stageResult) {
				return;
			}
			const status = String(stageResult.status || '');
			if ('disabled' === status || 'planned' === status) {
				return;
			}
			const label = getPipelineStageLabel(stage);
			const reason = String(stageResult.message || '').trim();
			if ('completed' === status || 'warning' === status) {
				const variantSummary = ('varnish' === stage || 'litespeed' === stage)
					? buildExternalCacheVariantSummary(stageResult)
					: '';
				if (variantSummary) {
					parts.push(label + ' ' + variantSummary + ('warning' === status ? ' warning' + (reason ? ': ' + reason : '') : ''));
				} else {
					parts.push(label + ('warning' === status ? ' warning' + (reason ? ': ' + reason : '') : ' ✓'));
				}
				return;
			}
			if ('skipped' === status) {
				parts.push(label + ' skipped' + (reason ? ': ' + reason : ''));
				return;
			}
			if ('failed' === status) {
				const variantSummary = ('varnish' === stage || 'litespeed' === stage)
					? buildExternalCacheVariantSummary(stageResult)
					: '';
				parts.push(label + (variantSummary ? ' ' + variantSummary : ' failed') + (reason ? ': ' + reason : ''));
			}
		});
		return parts.length ? parts.join(' · ') : String(result && result.message ? result.message : 'Page pipeline completed.');
	}

	function buildQueuedWarmPipelineSuccess(completed, fallbackText) {
		const result = completed && completed.result && typeof completed.result === 'object' ? completed.result : {};
		const pipeline = result.pipeline && typeof result.pipeline === 'object' ? result.pipeline : {};
		const warmUrl = String(pipeline.url || result.url || '');
		if (!warmUrl) {
			return String(fallbackText || result.message || 'Homepage warm completed.');
		}

		if (result && result.skipped) {
			return 'Skipped: ' + getWarmRequestUrl(warmUrl) + (result.message ? ' — ' + String(result.message) : ' — ' + buildWarmPipelineSummary(result));
		}
		if (!result || !result.success) {
			return 'Failed: ' + getWarmRequestUrl(warmUrl) + (result && result.message ? ' — ' + String(result.message) : ' — Page pipeline failed.');
		}

		return 'Cached: ' + getWarmRequestUrl(warmUrl) + ' — ' + buildWarmPipelineSummary(result);
	}

	async function requestManualWarmPage(payload, shouldCancel, jobState, checkpointItem) {
		let attempts = 0;
		let operation = jobState && jobState.currentWarmOperation;
		if (!operation || operation.url !== payload.url) { operation = null; }
		const checkpoint = async value => {
			operation = value;
			if (typeof checkpointItem !== 'function') { return; }
			try { await checkpointItem({ currentWarmOperation: value }); }
			catch (error) { reportNonFatalAdminError('warmup.operation-checkpoint', error, { severity: 'error' }); }
		};
		while (true) {
			if (shouldCancel()) { return { paused: true, attempts }; }
			attempts += 1;
			let retry;
			try {
				if (typeof checkpointItem === 'function') {
					await checkpointItem({ currentItem: payload.url, currentStageLabel: 'Warming page…' });
				}
				const response = await apiRequest('crawl_page', payload, {
					shouldCancel,
					onProgress: job => {
						if (typeof checkpointItem === 'function') {
							Promise.resolve(checkpointItem({ currentItem: payload.url,
								currentStageLabel: String(job && job.message || 'Warming page…') }))
								.catch(error => reportNonFatalAdminError('warmup.progress-checkpoint', error, { severity: 'error' }));
						}
					},
					...(operation ? { warmOperationId: operation.id, observeOnly: true } : {}),
					onOperationStart: id => checkpoint({ id, url: payload.url }),
				});
				if (response && response.observationPaused) { return { paused: true, observationPaused: true, attempts }; }
				await checkpoint(null);
				if (!(response && response.coalesced)) { return Object.assign({}, response, { attempts }); }
				retry = response;
			} catch (error) {
				if (error && error.operationUnconfirmed) {
					reportNonFatalAdminError('warmup.result-unconfirmed', error, { severity: 'error' });
					return { paused: true, observationPaused: true, attempts };
				}
				const actual = error && error.data && typeof error.data === 'object' ? error.data : null;
				// A returned error is an actual known outcome, not an unknown lost reply.
				await checkpoint(null);
				if (actual && actual.ownershipLost) { return Object.assign({}, actual, { attempts }); }
				// Retry permission describes a possible future attempt, not work
				// that is still running. A completed HTTP/pipeline error belongs in
				// the failed list so the crawl can continue to its next URL.
				if (!(actual && (actual.coalesced || (actual.deferred === true && actual.retryable === true && actual.terminal !== true)))) {
					return Object.assign({}, actual || {}, { success: false, skipped: false, requestFailed: !actual, attempts,
						message: error && error.message ? String(error.message) : 'Request failed.' });
				}
				retry = actual;
			}
			// Only a returned, genuinely retryable outcome starts another attempt.
			// apiRequest observes a lost reply under its same ID instead of replay.
			reportNonFatalAdminError('warmup.page-retry', new Error(retry.message || 'Page work is not complete; retrying its returned outcome.'), { severity: 'error', dedupeWindowMs: 0 });
			if (typeof checkpointItem === 'function') {
				await checkpointItem({ currentItem: payload.url, currentStageLabel: String(retry.message || 'Waiting for page work…') });
			}
			if (shouldCancel()) { return { paused: true, attempts }; }
			await sleep(500);
		}
	}

	async function processJobItem(type, item, shouldCancel, manualSessionToken, jobState, checkpointItem) {
		if (shouldCancel()) {
			return {
				pauseItem: true,
				line: 'Paused before page pipeline: ' + item + '.',
			};
		}

		const result = await requestManualWarmPage({
			url: getWarmRequestUrl(item),
			buildCssBundle: shouldBuildCssBundleForWarmJob(type),
			manualToken: String(manualSessionToken || ''),
			manualWarm: true,
		}, shouldCancel, jobState, checkpointItem);

		if (result && result.paused) { return { pauseItem: true, line: result.observationPaused ? 'Observation paused; the original page result remains unconfirmed: ' + item + '. Resume observes the same operation.' : 'Paused before the next page attempt: ' + item + '.' }; }

		if (result && result.ownershipLost) {
			return {
				pauseItem: true,
				line: 'Foreground ownership transferred: ' + item + '.',
			};
		}
		if (result && result.skipped) {
			return {
				line: 'Skipped: ' + item + (result.message ? ' — ' + String(result.message) : ''),
				progressIncrement: 1,
				skippedIncrement: 1,
			};
		}

		if (!result || !result.success) {
			const attempts = Math.max(1, Number(result && result.attempts || 1));
			const message = 'Failed after ' + attempts + ' attempt' + (attempts === 1 ? '' : 's') + ': ' + item + (result && result.message ? ' — ' + String(result.message) : ' — Page pipeline failed.');
			reportNonFatalAdminError('warmup.page-failed', new Error(message), { severity: 'error', dedupeWindowMs: 0 });
			return {
				line: message,
				progressIncrement: 1,
				failedIncrement: 1,
			};
		}

		const canonicalUrl = result && result.pipeline && result.pipeline.url
			? getWarmRequestUrl(result.pipeline.url)
			: getWarmRequestUrl(item);
		const summary = buildWarmPipelineSummary(result);
		const canonicalNote = canonicalUrl !== getWarmRequestUrl(item) ? ' · Canonical URL: ' + canonicalUrl : '';
		await sleep(40);
		return {
			line: 'Cached: ' + item + ' — ' + summary + canonicalNote,
			progressIncrement: 1,
			successIncrement: 1,
			varnishWarmedIncrement: 'completed' === getPipelineStageStatus(result, 'varnish') ? 1 : 0,
			liteSpeedWarmedIncrement: 'completed' === getPipelineStageStatus(result, 'litespeed') ? 1 : 0,
		};
	}

	async function fetchJobBatch(type, cursor, limit, scope, state) {
        let sourceIndex = 0, sourceCursor = cursor || '';
        // These are the sources recorded by this work, not a new full-site crawl.
        const retries = state && state.retrySources;
        if (retries && sourceCursor) {
            const saved = JSON.parse(sourceCursor); sourceIndex = Number(saved.source || 0); sourceCursor = saved.cursor || '';
        }
        if (retries && sourceIndex >= retries.length) { return {items: [], total: Number(state.processed || 0), hasMore: false, nextCursor: ''}; }
        const response = await apiRequest('get_crawl_urls', Object.assign({
            cursor: sourceCursor, limit, scope: scope || getWarmScopeForType(type), operation: getManualWarmOperation(type),
            language: state && state.language ? String(state.language) : '',
        }, state && state.warmScopeSettings || {}, retries ? {retrySource: JSON.stringify(retries[sourceIndex])} : {}));
        const batch = normalizeBatchResponse(response, sourceCursor, limit);
        if (retries) {
            const nextSource = batch.hasMore ? sourceIndex : sourceIndex + 1;
            batch.hasMore = nextSource < retries.length;
            batch.nextCursor = batch.hasMore ? JSON.stringify({source: nextSource, cursor: nextSource === sourceIndex ? batch.nextCursor : ''}) : '';
            batch.total = Number(state.processed || 0) + batch.items.length;
            batch.discoveryErrorCount = Number(state.discoveryErrorCount || 0) + Number(batch.discoveryErrorCount || 0);
        }
        return batch;
	}

	function createController(config) {
		const source = config && typeof config === 'object' ? config : {};
		const getSettings = typeof source.getSettings === 'function' ? source.getSettings : function () { return {}; };
		const syncQueuedSettingsBeforeAction = typeof source.syncQueuedSettingsBeforeAction === 'function' ? source.syncQueuedSettingsBeforeAction : async function () {};
		const pushToast = typeof source.pushToast === 'function' ? source.pushToast : function () {};
		const queueDashboardAction = typeof source.queueDashboardAction === 'function' ? source.queueDashboardAction : async function () { return null; };
		const setHomepageHtmlBusy = typeof source.setHomepageHtmlBusy === 'function' ? source.setHomepageHtmlBusy : function () {};
		const setHomepageHtmlCssBusy = typeof source.setHomepageHtmlCssBusy === 'function' ? source.setHomepageHtmlCssBusy : function () {};
		const setAllUrlsCssBusy = typeof source.setAllUrlsCssBusy === 'function' ? source.setAllUrlsCssBusy : function () {};
		const setMenuUrlsCssBusy = typeof source.setMenuUrlsCssBusy === 'function' ? source.setMenuUrlsCssBusy : function () {};
		const getJobControls = typeof source.getJobControls === 'function' ? source.getJobControls : function () { return { canResume: false }; };
		const getSavedJob = typeof source.getSavedJob === 'function' ? source.getSavedJob : function () { return null; };
		const isBusy = typeof source.isBusy === 'function' ? source.isBusy : function () { return false; };
		const runJob = typeof source.runJob === 'function' ? source.runJob : async function () {};
		const getWarmupGeneration = typeof source.getWarmupGeneration === 'function' ? source.getWarmupGeneration : function () { return 0; };
		const hasMenuWarmScope = typeof source.hasMenuWarmScope === 'function' ? source.hasMenuWarmScope : function () { return false; };
		const getManualWarmLanguages = typeof source.getManualWarmLanguages === 'function' ? source.getManualWarmLanguages : function () { return ['']; };
		const defaultBatchSize = Math.max(1, Number(source.defaultBatchSize || 100));

		function getCurrentCssBundleScope() {
			const settings = getSettings();
			return normalizeCssBundleScopeValue(settings && settings.cssBundleScope);
		}

		function getOperationLanguageSequence(operation) {
			const raw = getManualWarmLanguages(String(operation || ''));
			const seen = {};
			return (Array.isArray(raw) ? raw : ['']).map((language) => String(language || '').trim()).filter((language) => {
				const key = language || '__default__';
				if (seen[key]) {
					return false;
				}
				seen[key] = true;
				return true;
			});
		}

		function getLanguageActionSuffix(language, index, total) {
			if (!language || total <= 1) {
				return '';
			}
			return ' [' + language + ' ' + String(index + 1) + '/' + String(total) + ']';
		}

		async function runCrawlerAcrossLanguages(config, forceRestart) {
			const sourceConfig = config && typeof config === 'object' ? config : {};
			const currentSettings = getSettings() || {};
			const warmScopeSettings = sourceConfig.warmScopeSettings || {
				warmMenuLocation: String(currentSettings.warmMenuLocation || ''),
				warmMenuDepth: String(currentSettings.warmMenuDepth || ''),
				warmFullSiteSources: String(currentSettings.warmFullSiteSources || ''),
			};
			const type = String(sourceConfig.type || 'warm');
			const operation = String(sourceConfig.operation || getManualWarmOperation(type));
            const continuation = sourceConfig.continuation || null;
            const menuSelection = {
                warmMenuLocation: String(warmScopeSettings.warmMenuLocation || ''), warmMenuDepth: String(warmScopeSettings.warmMenuDepth || ''),
            };
            const sources = String(warmScopeSettings.warmFullSiteSources || '');
            const scopeSelection = operation === 'menu' ? menuSelection : Object.assign({warmFullSiteSources: sources},
                sources.split(/[\s,]+/).includes('menus') ? menuSelection : {});
            const key = JSON.stringify({workId: String(continuation && continuation.workId || ''), type, scopeSelection});
            const previous = continuation && continuation.resumeState;
            const work = !forceRestart && previous && previous.key === key ? Object.assign({}, previous, {jobs: (previous.jobs || []).slice()}) : {key, jobs: [], completed: false};
            const languages = getOperationLanguageSequence(operation);
            if (Array.isArray(work.languages) && work.languages.length) { languages.splice(0, languages.length, ...work.languages); }
            work.languages = languages.slice();
            async function saveWork() {
                if (!continuation || typeof continuation.onCheckpoint !== 'function') { return; }
                try { await continuation.onCheckpoint(work); }
                catch (error) {
                    try { reportNonFatalAdminError('warmup.wizard-progress', error, {severity: 'error'}); }
                    catch (_) { /* Reporting transport must not cancel the selected crawl. */ }
                }
            }
            const terminal = job => job && !job.hasMore && !(job.pendingItems || []).length && Number(job.processed || 0) >= Number(job.total || 0);
            const healthy = job => terminal(job) && !Number(job.failedCount || 0) && !Number(job.discoveryErrorCount || 0) && !job.cssPreparationFailed;
            if (work.completed) { return true; }
            await saveWork();
			if (!languages.length) {
				pushToast({ type: 'warning', text: __('No multilingual language is enabled for this warm operation.', 'ultracache') });
				return false;
			}

			const controls = getJobControls(type);
			let startIndex = 0;
			let resumeJob = null;
			if (!forceRestart && controls.canResume && (!continuation || !work.jobs.length)) {
				resumeJob = getSavedJob();
				if (resumeJob && JSON.stringify(resumeJob.warmScopeSettings || null) !== JSON.stringify(warmScopeSettings)) {
					// A changed explicit selection is a new crawl, not an old cursor in another menu/source list.
					resumeJob = null;
				}
				const savedSequence = resumeJob && Array.isArray(resumeJob.languageSequence)
					? resumeJob.languageSequence.map((language) => String(language || ''))
					: languages;
				const savedLanguage = String(resumeJob && resumeJob.language || '');
				const savedIndex = Math.max(0, Number(resumeJob && resumeJob.languageIndex || 0));
				startIndex = savedIndex < savedSequence.length ? savedIndex : Math.max(0, savedSequence.indexOf(savedLanguage));
				if (savedSequence.length) {
					languages.splice(0, languages.length, ...savedSequence);
				}
			}

			work.languages = languages.slice();
			let succeeded = true;
			for (let index = startIndex; index < languages.length; index += 1) {
				const language = String(languages[index] || '');
                const stored = work.jobs[index];
                if (healthy(stored)) { continue; }
                if (stored && !terminal(stored)) { resumeJob = stored; }
                else if (stored && (Number(stored.failedCount || 0) > 0 || Number(stored.discoveryErrorCount || 0) > 0)
                    && ((stored.failedItems || []).length || (stored.discoverySources || []).length)) {
                    resumeJob = Object.assign({}, stored, {cursor: '', nextCursor: '', hasMore: !!(stored.discoverySources || []).length,
                        pendingItems: (stored.failedItems || []).slice(), failedItems: [], retrySources: (stored.discoverySources || []).slice(), discoverySources: [], discoveryErrorCount: 0,
                        processed: 0, total: (stored.failedItems || []).length, failedCount: 0, successCount: 0, skippedCount: 0,
                        logs: ['Retrying the failed URLs and discovery sources from this Wizard warm-up.'], manualSessionToken: '', startTime: Date.now()});
                }
				// An old failed homepage preflight left required CSS unfinished.
				// Resume its selected URLs through the actual per-page pipeline.
				if (resumeJob && resumeJob.cssPreparationFailed) { resumeJob = null; }

				const job = resumeJob
					? Object.assign({}, resumeJob, {
						language,
						languageSequence: languages.slice(),
						languageIndex: index,
					})
					: {
						type,
						scope: sourceConfig.scope || getWarmScopeForType(type),
						label: String(sourceConfig.label || 'Cache warming') + getLanguageActionSuffix(language, index, languages.length),
						cursor: '',
						nextCursor: '',
						processed: 0,
						total: 0,
						pendingItems: [],
						hasMore: true,
						logs: [String(sourceConfig.startLog || 'Starting cache crawler…') + getLanguageActionSuffix(language, index, languages.length)],
						startTime: Date.now(),
						batchSize: defaultBatchSize,
						warmupGeneration: Number(getWarmupGeneration() || 0),
						warmScopeSettings,
                        retainCompletedItems: !!continuation,
						language,
						languageSequence: languages.slice(),
						languageIndex: index,
					};

                const outcome = await runJob(job, !!forceRestart && index === startIndex, undefined, continuation ? {
                    onCheckpoint: async state => { work.jobs[index] = state; await saveWork(); },
                } : null);
                if (outcome && outcome.state) { work.jobs[index] = outcome.state; await saveWork(); }
				resumeJob = null;
				if (outcome && outcome.failed) {
					succeeded = false;
					continue;
				}
				if (!(outcome && outcome.completed)) {
					return false;
				}
				if (Number(outcome.state && outcome.state.failedCount || 0) > 0 || Number(outcome.state && outcome.state.discoveryErrorCount || 0) > 0) { succeeded = false; }
			}
			work.completed = succeeded;
			await saveWork();
			return succeeded;
		}

		async function warmFrontpageHtml(workOptions = {}) {
			await syncQueuedSettingsBeforeAction();
			const languages = getOperationLanguageSequence('homepage');
			if (!languages.length) {
				pushToast({ type: 'warning', text: __('No multilingual language is enabled for Warm Homepage.', 'ultracache') });
				return false;
			}
			let succeeded = true;
			setHomepageHtmlBusy(true);
			try {
				for (let index = 0; index < languages.length; index += 1) {
					const language = String(languages[index] || '');
					const suffix = getLanguageActionSuffix(language, index, languages.length);
					const completed = await queueDashboardAction('warm_frontpage_html', language ? { language } : {}, {
						queued: 'Frontpage HTML warm processing via dashboard' + suffix + '…',
						success: (job) => buildQueuedWarmPipelineSuccess(job, 'Frontpage HTML warm completed' + suffix + '.'),
						failed: 'Frontpage HTML warm failed' + suffix + '.',
						runningLabel: 'Warming' + suffix + '…',
					}, 'warm_frontpage_html' + (language ? '_' + language : ''), undefined, workOptions);
					if (!(completed && completed.status === 'done')) {
						succeeded = false;
					}
					// A failed language is already reported by its queued action.
					// Continue the other selected, independent homepage targets.
				}
			} finally {
				setHomepageHtmlBusy(false);
			}
			return succeeded;
		}

		async function warmFrontpageHtmlCss(workOptions = {}) {
			await syncQueuedSettingsBeforeAction();
			const languages = getOperationLanguageSequence('homepage');
			if (!languages.length) {
				pushToast({ type: 'warning', text: __('No multilingual language is enabled for Warm Homepage.', 'ultracache') });
				return false;
			}
			let succeeded = true;
			setHomepageHtmlCssBusy(true);
			try {
				for (let index = 0; index < languages.length; index += 1) {
					const language = String(languages[index] || '');
					const suffix = getLanguageActionSuffix(language, index, languages.length);
					const completed = await queueDashboardAction('warm_frontpage_html_css', language ? { language } : {}, {
						queued: 'Homepage HTML + CSS bundle warm processing via dashboard' + suffix + '…',
						success: (job) => buildQueuedWarmPipelineSuccess(job, 'Homepage HTML + CSS bundle warm completed' + suffix + '.'),
						failed: 'Homepage HTML + CSS bundle warm failed' + suffix + '.',
						runningLabel: 'Warming' + suffix + '…',
					}, 'warm_frontpage_html_css' + (language ? '_' + language : ''), undefined, workOptions);
					if (!(completed && completed.status === 'done')) {
						succeeded = false;
					}
					// A failed language is already reported by its queued action.
					// Continue the other selected, independent homepage targets.
				}
			} finally {
				setHomepageHtmlCssBusy(false);
			}
			return succeeded;
		}

		async function startWarmingAllWithFrontpageCss(forceRestart, warmScopeSettings = null, continuation = null) {
			forceRestart = !!forceRestart;
			await syncQueuedSettingsBeforeAction();
			if (isBusy()) {
				return;
			}

			const cssScope = getCurrentCssBundleScope();
			const jobType = getCssWarmJobType('full', cssScope);
			const bundleLabel = getCssWarmBundleLabel(cssScope, true);
			setAllUrlsCssBusy(true);
			try {
				return await runCrawlerAcrossLanguages({
					type: jobType,
					operation: 'full_site',
					warmScopeSettings,
					continuation,
					scope: 'full',
					label: 'Warming Full Site HTML Cache + ' + bundleLabel,
					startLog: 'Starting full site crawler + ' + bundleLabel + '…',
				}, forceRestart);
			} finally {
				setAllUrlsCssBusy(false);
			}
		}

		async function startMenuWarming(forceRestart, warmScopeSettings = null, continuation = null) {
			forceRestart = !!forceRestart;
			await syncQueuedSettingsBeforeAction();
			const settings = Object.assign({}, getSettings(), warmScopeSettings || {});
			if (!hasMenuWarmScope(settings)) {
				pushToast({ type: 'warning', text: __('Select a frontend menu and depth first.', 'ultracache') });
				return;
			}
			if (isBusy()) {
				return;
			}
			return await runCrawlerAcrossLanguages({
				type: 'warm_menu',
				operation: 'menu',
				warmScopeSettings,
				continuation,
				scope: 'menu',
				label: __('Warming Menu HTML Cache', 'ultracache'),
				startLog: 'Starting menu URL crawler…',
			}, forceRestart);
		}

		async function startMenuWarmingWithFrontpageCss(forceRestart, warmScopeSettings = null, continuation = null) {
			forceRestart = !!forceRestart;
			await syncQueuedSettingsBeforeAction();
			const settings = Object.assign({}, getSettings(), warmScopeSettings || {});
			if (!hasMenuWarmScope(settings)) {
				pushToast({ type: 'warning', text: __('Select a frontend menu and depth first.', 'ultracache') });
				return;
			}
			if (isBusy()) {
				return;
			}

			const cssScope = getCurrentCssBundleScope();
			const jobType = getCssWarmJobType('menu', cssScope);
			const bundleLabel = getCssWarmBundleLabel(cssScope, true);
			setMenuUrlsCssBusy(true);
			try {
				return await runCrawlerAcrossLanguages({
					type: jobType,
					operation: 'menu',
					warmScopeSettings,
					continuation,
					scope: 'menu',
					label: 'Warming Menu HTML Cache + ' + bundleLabel,
					startLog: 'Starting menu URL crawler + ' + bundleLabel + '…',
				}, forceRestart);
			} finally {
				setMenuUrlsCssBusy(false);
			}
		}

		async function startWarming(forceRestart, warmScopeSettings = null, continuation = null) {
			forceRestart = !!forceRestart;
			await syncQueuedSettingsBeforeAction();
			if (isBusy()) {
				return;
			}
			return await runCrawlerAcrossLanguages({
				type: 'warm',
				operation: 'full_site',
				warmScopeSettings,
				continuation,
				scope: 'full',
				label: __('Warming Full Site HTML Cache', 'ultracache'),
				startLog: 'Starting full site crawler…',
			}, forceRestart);
		}

		return {
			warmFrontpageHtml,
			warmFrontpageHtmlCss,
			startWarmingAllWithFrontpageCss,
			startMenuWarming,
			startMenuWarmingWithFrontpageCss,
			startWarming,
		};
	}

	admin.define('warmup', {
		normalizeCssBundleScopeValue,
		getFirstVisitCssBundleHandling,
		getFirstVisitCssBundlePatch,
		getCssWarmJobType,
		getCssWarmBundleLabel,
		isWarmJobType,
		isWarmCssJobType,
		getWarmScopeForType,
		getManualWarmOperation,
		processJobItem,
		fetchJobBatch,
		createController,
	});
})(window);
