/* UltraCache Admin - Media conversion policy and dashboard orchestration */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before media.js.');
	}

	const core = admin.get('core');
	const api = admin.get('api');
	if (!core || !api) {
		throw new Error('UltraCache admin core/api modules are required before media.js.');
	}

	const { __, sleep, formatNumber, refreshAfterCompletedWork } = core;
	const { apiRequest, normalizeBatchResponse } = api;
	let mediaUnitDelayMs = 250;

	function configure(config) {
		const source = config && typeof config === 'object' ? config : {};
		if (Number(source.unitDelayMs) >= 0) {
			mediaUnitDelayMs = Math.max(0, Number(source.unitDelayMs));
		}
	}

	function createMediaRebuildGeneration() {
		if (typeof window !== 'undefined' && window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
		return 'media-rebuild-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 14);
	}

	function getMediaConversionFailureData(error) {
		const data = error && error.data && typeof error.data === 'object' ? error.data : {};
		const status = error && error.rest ? Number(error.rest.status || 0) : 0;
		const reason = data.reason ? String(data.reason) : '';
		const queueStatus = data.queueStatus ? String(data.queueStatus) : '';
		const isConversionFailure = status === 422 && (
			reason === 'conversion_failed'
			|| reason === 'retry_limit'
			|| queueStatus === 'failed'
			|| Number(data.failedThisRun || 0) > 0
		);
		return isConversionFailure ? data : null;
	}

	function isRetryableMediaQueueLock(error) {
		const data = error && error.data && typeof error.data === 'object' ? error.data : {};
		const status = error && error.rest ? Number(error.rest.status || 0) : 0;
		const reason = data.reason ? String(data.reason) : '';
		return status === 409 && (reason === 'locked' || reason === 'already_claimed');
	}

	function formatMediaConversionFailureLine(item, data, error) {
		const parts = [String(item).startsWith('local_asset:') ? 'Failed local image #' + String(item).split(':')[1] : 'Failed attachment #' + item];
		if (data && data.sourceFile) {
			parts.push(String(data.sourceFile));
		}
		if (data && (data.attemptedFormat || data.requestedFormat)) {
			parts.push('format ' + String(data.attemptedFormat || data.requestedFormat).toUpperCase());
		}
		const attempt = Math.max(0, Number(data && data.failureAttempt ? data.failureAttempt : 0));
		const limit = Math.max(0, Number(data && data.failureLimit ? data.failureLimit : 0));
		if (attempt > 0) {
			parts.push('attempt ' + attempt + (limit > 0 ? '/' + limit : ''));
		}
		if (data && data.failureStage) {
			parts.push('stage ' + String(data.failureStage));
		}
		if (data && data.failureCode) {
			parts.push('code ' + String(data.failureCode));
		}
		const detail = data && (data.failureDetail || data.message)
			? String(data.failureDetail || data.message)
			: (error && error.message ? String(error.message) : 'The image conversion unit could not be generated.');
		return parts.join(' · ') + ' — ' + detail;
	}

	async function processJobItem(type, item, shouldCancel, manualSessionToken, jobState, checkpointItem) {
		const localAsset = /^local_asset:(\d+)$/.exec(String(item));
		const itemId = localAsset ? Number(localAsset[1]) : item;
		let complete = false;
		let totalUnits = 0;
		let avifCount = 0;
		let webpCount = 0;
		let alreadyOptimized = false;
		let queueStatus = '';
		let conversionFailureAttempts = 0;
		const semanticSkips = {};
		const checkpointsUnits = typeof checkpointItem === 'function';
		const checkpointUnits = () => {
			if (checkpointsUnits) {
				checkpointItem({
					unitCount: Number(jobState && jobState.unitCount || 0) + totalUnits,
					avifCount: Number(jobState && jobState.avifCount || 0) + avifCount,
					webpCount: Number(jobState && jobState.webpCount || 0) + webpCount,
				});
			}
		};

		while (!complete) {
			if (typeof shouldCancel === 'function' && shouldCancel()) {
				checkpointUnits();
				return { pauseItem: true, line: __('Media optimization paused after the current physical file. You can resume it later.', 'ultracache') };
			}

			let response = null;
			try {
				response = await apiRequest(localAsset ? 'optimize_local_asset' : 'optimize_id', {
					id: itemId,
					manual_token: manualSessionToken || '',
					force_regenerate: !!(jobState && jobState.forceRegenerateExisting),
				});
			} catch (error) {
				if (isRetryableMediaQueueLock(error)) {
					await sleep(500);
					continue;
				}

				const failure = getMediaConversionFailureData(error);
				if (!failure) {
					throw error;
				}

				conversionFailureAttempts += 1;
				const unitIncrement = Math.max(0, Number(failure.workCompletedThisRun || 0));
				totalUnits += unitIncrement;
				avifCount += Math.max(0, Number(failure.avif || 0));
				webpCount += Math.max(0, Number(failure.webp || 0));
				queueStatus = failure.queueStatus ? String(failure.queueStatus) : '';

				const attempt = Math.max(conversionFailureAttempts, Number(failure.failureAttempt || 0));
				const limit = Math.max(1, Number(failure.failureLimit || 3));
				const terminal = queueStatus === 'failed'
					|| String(failure.reason || '') === 'retry_limit'
					|| (limit > 0 && attempt >= limit);

				if (!terminal) {
					await sleep(mediaUnitDelayMs);
					continue;
				}

				return {
					line: formatMediaConversionFailureLine(item, failure, error),
					progressIncrement: 1,
					attachmentIncrement: localAsset ? 0 : 1,
					unitIncrement: checkpointsUnits ? 0 : totalUnits,
					avifIncrement: checkpointsUnits ? 0 : avifCount,
					webpIncrement: checkpointsUnits ? 0 : webpCount,
					successIncrement: 0,
					skippedIncrement: 0,
					failedIncrement: 1,
				};
			}

			if (!response || response.success === false) {
				throw new Error(
					response && response.message
						? response.message
						: 'Media optimization request failed. The job was paused and can be resumed.'
				);
			}

			const unitIncrement = Math.max(0, Number(response.workCompletedThisRun || 0));
			totalUnits += unitIncrement;
			avifCount += Math.max(0, Number(response.avif || 0));
			webpCount += Math.max(0, Number(response.webp || 0));
			checkpointUnits();
			queueStatus = response.queueStatus ? String(response.queueStatus) : '';
			alreadyOptimized = alreadyOptimized || !!response.alreadyOptimized || response.skippedReason === 'already_optimized';
			if (response.skippedReason && response.skippedReason !== 'already_optimized' && response.skippedReason !== 'no_supported_work') {
				const skippedFormat = response.skippedFormat ? String(response.skippedFormat).toUpperCase() : 'FORMAT';
				const skippedReason = String(response.skippedReason);
				const skippedDetail = response.skipDetail ? String(response.skipDetail) : '';
				semanticSkips[skippedFormat + '|' + skippedReason] = skippedFormat + ' skipped (' + skippedReason + ')' + (skippedDetail ? ': ' + skippedDetail : '');
			}
			complete = !!response.complete || queueStatus === 'done' || queueStatus === 'skipped';

			if (!complete) {
				await sleep(mediaUnitDelayMs);
			}
		}

		const skipped = queueStatus === 'skipped';
		const verb = (alreadyOptimized ? 'Already optimized ' : (skipped ? 'Checked ' : 'Processed ')) + (localAsset ? 'local image #' : 'attachment #');
		const statusSuffix = alreadyOptimized ? ' · up to date' : (queueStatus ? ' · ' + queueStatus : '');
		const semanticSkipSuffix = Object.keys(semanticSkips).length ? ' · ' + Object.values(semanticSkips).join(' · ') : '';
		return {
			line:
				verb + itemId
					+ ' · ' + totalUnits + ' unit' + (totalUnits === 1 ? '' : 's')
					+ ' completed · AVIF ' + avifCount
					+ ' · WebP ' + webpCount
					+ statusSuffix
					+ semanticSkipSuffix,
			progressIncrement: 1,
			attachmentIncrement: localAsset ? 0 : 1,
			unitIncrement: checkpointsUnits ? 0 : totalUnits,
			avifIncrement: checkpointsUnits ? 0 : avifCount,
			webpIncrement: checkpointsUnits ? 0 : webpCount,
			successIncrement: skipped ? 0 : 1,
			skippedIncrement: skipped ? 1 : 0,
			failedIncrement: 0,
		};
	}

	async function fetchJobBatch(cursor, limit, state) {
		const job = state || {};
		const discoveryState = job.outputDiscoveryState || { attachmentCursor: Number(job.outputDiscoveryCursor || 0), attachmentsDone: !!job.outputDiscoveryComplete };
		const response = await apiRequest('get_media_ids', {
			offset: Math.max(0, Number(cursor || 0)),
			limit,
			discover_outputs: !job.forceRegenerateExisting,
			discovery_complete: !!job.outputDiscoveryComplete && !!discoveryState.localsDone,
			discovery_state: JSON.stringify(discoveryState),
			discovery_cursor: Math.max(0, Number(job.outputDiscoveryCursor || 0)),
		});
		const batch = normalizeBatchResponse(response, cursor, limit);
		return Object.assign(batch, {
			outputDiscoveryCursor: Number(response.outputDiscoveryCursor || job.outputDiscoveryCursor || 0),
			outputDiscoveryState: response.outputDiscoveryState || discoveryState,
			outputDiscoveryComplete: response.outputDiscoveryComplete !== undefined ? !!response.outputDiscoveryComplete : !!job.outputDiscoveryComplete,
			outputDiscoveryFailures: response.outputDiscoveryFailures || [],
			outputRequeued: Math.max(0, Number(response.outputRequeued || 0)),
			queueBuilding: job.forceRegenerateExisting ? batch.queueBuilding : !(response.outputDiscoveryComplete !== undefined ? response.outputDiscoveryComplete : job.outputDiscoveryComplete),
		});
	}

	function manualSessionStorageKey() {
		return 'ultracache-manual-media-session-v1:' + String((window.ultracacheData || {}).restBase || '');
	}

	function readManualSessionToken() {
		try {
			return String(window.sessionStorage.getItem(manualSessionStorageKey()) || '');
		} catch (error) {
			core.reportNonFatalAdminError('media.manual-session.token-read', error, { severity: 'warning' });
			return '';
		}
	}

	function storeManualSessionToken(token, releasedOwner = '') {
		try {
			const key = manualSessionStorageKey();
			if (releasedOwner && window.sessionStorage.getItem(key) !== releasedOwner) { return; }
			if (token) { window.sessionStorage.setItem(key, token); }
			else { window.sessionStorage.removeItem(key); }
		} catch (error) {
			core.reportNonFatalAdminError('media.manual-session.token-store', error, { severity: 'warning' });
		}
	}

	async function beginManualSession(config) {
		const source = config && typeof config === 'object' ? config : {};
		let preferredToken = String(source.preferredToken || readManualSessionToken());
		for (;;) {
			const response = await apiRequest('media_manual_session', {
				media_format: String(source.mediaFormat || 'best'),
				session_action: 'start',
				token: preferredToken,
				work_id: String(source.workId || ''),
			});
			const token = response && response.token ? String(response.token) : '';
			if (!response || response.success === false || !token) {
				throw new Error(response && response.message ? response.message : 'Dashboard media conversion could not acquire exclusive queue ownership.');
			}
			storeManualSessionToken(token);
			if (typeof source.setToken === 'function') {
				source.setToken(token);
			}
			if (response.handoffPending) {
				preferredToken = token;
				if (typeof source.onWaiting === 'function') { source.onWaiting(response.message); }
				await sleep(500);
				continue;
			}
			return token;
		}
	}

	async function endManualSession(config) {
		const source = config && typeof config === 'object' ? config : {};
		const ownerToken = String(source.token || source.currentToken || '');
		if (!ownerToken) {
			return true;
		}
		let failure;
		try {
			const response = await apiRequest('media_manual_session', {
				media_format: String(source.mediaFormat || 'best'),
				session_action: 'stop',
				token: ownerToken,
				resume_background: source.resumeBackground !== false,
			});
			// The native API also acknowledges an already-expired/lost lease as
			// an idempotent stop: this token no longer owns server work.
			if (!response || (response.success !== true && response.reason !== 'manual_session_lost')) {
				failure = new Error(String(response && (response.message || response.reason) || 'The media session stop was not acknowledged.'));
			} else {
				storeManualSessionToken('', ownerToken);
				if (typeof source.clearToken === 'function') {
					source.clearToken(ownerToken);
				}
				return true;
			}
		} catch (error) {
			// Keep ownership available for a later confirmed stop/status recovery.
			failure = error;
		}
		if (typeof source.onFailure === 'function') {
			source.onFailure(failure);
		} else {
			core.reportNonFatalAdminError('media.manual-session.stop', failure, { severity: 'error' });
		}
		return false;
	}

	async function runHomepageMediaPhase(config) {
		const source = config && typeof config === 'object' ? config : {};
		const token = String(source.manualSessionToken || '');
		if (!token) {
			throw new Error('Homepage media conversion requires an active dashboard media session.');
		}
		const shouldSkip = typeof source.shouldSkip === 'function' ? source.shouldSkip : function () { return false; };
		const onProgress = typeof source.onProgress === 'function' ? source.onProgress : function () {};
		let initialPending = null;
		let lastPending = null;
		let workToken = '';
		while (true) {
			if (shouldSkip()) {
				return { success: true, skipped: true, complete: false, pending: Math.max(0, Number(lastPending || 0)) };
			}
			let response, unitFailed = false, noRunnableWork = false;
			try {
				response = await apiRequest('media_homepage_process', { manual_token: token, language: String(source.language || ''), work_token: workToken, ...(Array.isArray(source.sourceKeys) ? { source_keys: source.sourceKeys } : {}) });
			} catch (error) {
				const data = error && error.data && typeof error.data === 'object' ? error.data : {};
				if ((error && error.rest && Number(error.rest.status || 0) === 409) && String(data.reason || '') === 'locked') {
					await sleep(400);
					continue;
				}
				if (String(data.reason || '') === 'conversion_failed' && data.hasMore) {
					// The failed file remains visible in Error History and in the
					// pending total. Continue the independent work reported by PHP.
					response = data; unitFailed = true;
				} else if (String(data.reason || '') === 'homepage_publication_failed' && Number(data.available || 0) > 0) {
					// Keep the actual publication failure while processing other available images.
					response = data; unitFailed = true;
				} else if (String(data.reason || '') === 'homepage_media_incomplete'
					&& Number(data.pending || 0) > 0
					&& Number(data.failed || 0) === Number(data.pending || 0)
					&& Number(data.missing || 0) === 0 && Number(data.available || 0) === 0) {
					// Known terminal file failures are not unfinished discovery.
					// Keep their failure result and continue the independent library work.
					response = data; unitFailed = true; noRunnableWork = true;
				} else { throw error; }
			}
			if (!response || (response.success === false && !unitFailed)) {
				throw new Error(response && response.message ? response.message : 'Homepage media conversion failed.');
			}
			const pending = Math.max(0, Number(response.pending || 0));
			workToken = response.processing ? String(response.workToken || '') : '';
			const total = Math.max(pending, Number(response.total || 0));
			if (initialPending === null) {
				initialPending = Math.max(total, pending);
			}
			lastPending = pending;
			const completed = Math.max(0, Number(initialPending || 0) - pending);
			onProgress({
				pending,
				total: Math.max(Number(initialPending || 0), completed + pending),
				completed,
				complete: !!response.complete,
				sourceKind: String(response.sourceKind || ''),
				attachmentId: Math.max(0, Number(response.attachmentId || 0)),
				failed: Math.max(0, Number(response.failed || 0)),
				lastFailure: unitFailed ? String(response.message || response.failureDetail || 'Homepage image conversion failed.') : '',
			});
			if (noRunnableWork) {
				return Object.assign({}, response, { skipped: false, noRunnableWork: true });
			}
			if (response.complete) {
				return { success: true, skipped: false, complete: true, pending: 0, total: Math.max(0, Number(initialPending || 0)) };
			}
			await sleep(response.processing ? Math.max(mediaUnitDelayMs, Number(response.pollAfterMs || 1000)) : mediaUnitDelayMs);
		}
	}

	function createController(config) {
		const source = config && typeof config === 'object' ? config : {};
		const getJobControls = typeof source.getJobControls === 'function' ? source.getJobControls : function () { return { canResume: false }; };
		const getSavedJob = typeof source.getSavedJob === 'function' ? source.getSavedJob : function () { return null; };
		const isBusy = typeof source.isBusy === 'function' ? source.isBusy : function () { return false; };
		const runJob = typeof source.runJob === 'function' ? source.runJob : async function () {};
		const beginSession = typeof source.beginManualSession === 'function' ? source.beginManualSession : async function () { return ''; };
		const endSession = typeof source.endManualSession === 'function' ? source.endManualSession : async function () { return true; };
		const getSelectedMediaQueueFormat = typeof source.getSelectedMediaQueueFormat === 'function' ? source.getSelectedMediaQueueFormat : function () { return 'best'; };
		const applyMediaQueueStatus = typeof source.applyMediaQueueStatus === 'function' ? source.applyMediaQueueStatus : function () {};
		const setProcess = typeof source.setProcess === 'function' ? source.setProcess : function () {};
		const persistJobState = typeof source.persistJobState === 'function' ? source.persistJobState : function () {};
		const refreshMediaQueueStatus = typeof source.refreshMediaQueueStatus === 'function' ? source.refreshMediaQueueStatus : async function () { return null; };
		const refreshStats = typeof source.refreshStats === 'function' ? source.refreshStats : async function () {};
		const pushToast = typeof source.pushToast === 'function' ? source.pushToast : function () {};
		const setBusy = typeof source.setBusy === 'function' ? source.setBusy : function () {};
		const getCancelRequested = typeof source.getCancelRequested === 'function' ? source.getCancelRequested : function () { return false; };
		const setCancelRequested = typeof source.setCancelRequested === 'function' ? source.setCancelRequested : function () {};
		const getMediaBackgroundControlBusy = typeof source.getMediaBackgroundControlBusy === 'function' ? source.getMediaBackgroundControlBusy : function () { return false; };
		const setMediaBackgroundControlBusy = typeof source.setMediaBackgroundControlBusy === 'function' ? source.setMediaBackgroundControlBusy : function () {};
		const markMediaProcessCancelRequested = typeof source.markMediaProcessCancelRequested === 'function' ? source.markMediaProcessCancelRequested : function () {};
		const defaultBatchSize = Math.max(1, Number(source.defaultBatchSize || 100));
		const prepareHomepageDiscovery = typeof source.prepareHomepageDiscovery === 'function' ? source.prepareHomepageDiscovery : async function () {};
		const getHomepageLanguages = typeof source.getHomepageLanguages === 'function' ? source.getHomepageLanguages : function () { return ['']; };

		async function rebuildMediaQueueIndexForRegeneration(getPreparation, checkpoint, pause) {
			while (true) {
				if (pause()) { return false; }
				const preparation = getPreparation();
				let response;
				try {
					response = await apiRequest('media_queue_rebuild', {
						media_format: getSelectedMediaQueueFormat(), limit: 0,
						reset: preparation.resetRequested, time_budget: 20, generation: preparation.generation,
					});
				} catch (error) {
					const restCode = error && error.rest && error.rest.code ? String(error.rest.code) : '';
					if (restCode === 'media_queue_rebuild_locked' || !!(error && error.data && error.data.locked)) {
						await sleep(500);
						continue;
					}
					// Report incomplete discovery, but allow independently known queue
					// work to regenerate. The ordinary queue fetch retries discovery.
					checkpoint({ phase: 'requeue', discoveryErrors: Number(preparation.discoveryErrors || 0) + 1,
						retry: { phase: 'index', generation: preparation.generation, resetRequested: preparation.resetRequested, requeued: 0 } });
					core.reportNonFatalAdminError('media.preparation.index', error, { severity: 'error', userVisible: true, pushToast });
					return true;
				}
				if (!response || response.success === false) { throw new Error(response && response.message ? response.message : 'Media queue batch failed.'); }
				checkpoint({ resetRequested: false, generation: response.rebuildGeneration || preparation.generation,
					scanned: Math.max(0, Number(response.buildOffset || 0)), total: Math.max(0, Number(response.libraryTotal || response.total || 0)) });
				applyMediaQueueStatus(response);
				setProcess(prev => Object.assign({}, prev, { current: Number(response.buildOffset || 0), total: Number(response.libraryTotal || response.total || 0) }));
				if (!response.hasMore) { return true; }
				await sleep(80);
			}
		}

		async function requeueCompletedMediaForRegeneration(getPreparation, checkpoint, pause) {
			if (getPreparation().phase === 'index') {
				if (!await rebuildMediaQueueIndexForRegeneration(getPreparation, checkpoint, pause)) { return false; }
				checkpoint({ phase: 'requeue' });
				setProcess(prev => Object.assign({}, prev, { label: 'Preparing Media Regeneration', current: 0, total: 0 }));
			}
			while (getPreparation().phase === 'requeue') {
				if (pause()) { return false; }
				const response = await apiRequest('media_queue_requeue_completed_regeneration', { media_format: getSelectedMediaQueueFormat() });
				if (!response || response.success === false) { throw new Error(response && response.message ? response.message : 'Media queue batch failed.'); }
				checkpoint({ requeued: Number(getPreparation().requeued || 0) + Math.max(0, Number(response.requeued || 0)), phase: response.hasMore ? 'requeue' : 'preflight' });
				applyMediaQueueStatus(response);
				if (response.hasMore) { await sleep(80); }
			}
			return !pause();
		}

		async function runHomepagePriorityPhase(manualSessionToken, pause, reportFailure, onlyCurrentSources = false, forceRegenerateExisting = false) {
			setProcess(function (prev) {
				return Object.assign({}, prev, { label: 'Discovering Homepage Media', logs: (prev.logs || []).concat(['Refreshing homepage media discovery before conversion…']).slice(-50) });
			});
			if (pause()) { return false; }
			let discovery = [];
			try {
				discovery = await prepareHomepageDiscovery(manualSessionToken, forceRegenerateExisting) || [];
				for (const item of discovery) {
					setProcess(prev => Object.assign({}, prev, { logs: (prev.logs || []).concat([(item.language ? item.language + ': ' : '') + item.message]).slice(-50) }));
						for (const skipped of item.skipped_sources || []) {
							setProcess(prev => Object.assign({}, prev, {logs: (prev.logs || []).concat(['Skipped: ' + skipped.url + ' — ' + skipped.reason]).slice(-50)}));
						}
					pushToast({ type: item.success === false ? 'warning' : 'info', text: (item.language ? item.language + ': ' : '') + item.message });
					if (item.success === false) { reportFailure(new Error(item.message), 'discovery'); }
				}
			}
			catch (error) { reportFailure(error, 'discovery'); }
			if (pause()) { return false; }
			setProcess(function (prev) {
				return Object.assign({}, prev, { label: 'Optimizing Homepage Media', logs: (prev.logs || []).concat(['Converting homepage images first…']).slice(-50) });
			});
			for (const language of getHomepageLanguages()) {
				if (pause()) { return false; }
				const selection = discovery.find(item => item.language === language);
				if (onlyCurrentSources && !Array.isArray(selection && selection.source_keys)) { continue; }
				try { const result = await runHomepageMediaPhase({
					manualSessionToken, language, sourceKeys: onlyCurrentSources ? selection.source_keys : undefined,
					shouldSkip: getCancelRequested,
					onProgress: function (homepage) {
						setProcess(function (prev) {
							return Object.assign({}, prev, {
								label: 'Optimizing Homepage Media',
								current: Math.max(0, Number(homepage.completed || 0)),
								total: Math.max(0, Number(homepage.total || 0)),
								logs: homepage.lastFailure ? (prev.logs || []).concat([homepage.lastFailure]).slice(-50) : prev.logs,
							});
						});
					},
				}); if (result && result.success === false) { throw new Error(result.message || 'Homepage image optimization remains incomplete.'); } } catch (error) { reportFailure(new Error((language ? language + ': ' : '') + (error && error.message ? error.message : String(error))), 'conversion'); }
			}
			if (pause()) { return false; }
			setProcess(function (prev) {
				return Object.assign({}, prev, { logs: (prev.logs || []).concat([onlyCurrentSources ? 'Selected homepage media work checked.' : 'Available homepage media work checked; continuing with the Media Library.']).slice(-50) });
			});
			return true;
		}

		async function optimizeFrontpageImagesOnly(forceRegenerateExisting = false) {
			forceRegenerateExisting = !!forceRegenerateExisting;
			if (source.isBusy && source.isBusy()) { return; }
			const failures = []; let token = '', completed = false;
			const fail = error => {
				const message = error && error.message || String(error); failures.push(message);
				setProcess(prev => Object.assign({}, prev, { logs: (prev.logs || []).concat([message]).slice(-50) }));
			};
			setBusy(true); setCancelRequested(false);
			setProcess({ type: 'homepage-media', active: true, showWhenInactive: true, cancellable: true,
				cancelRequested: false, label: 'Discovering Homepage Media', current: 0, total: 0,
				logs: [forceRegenerateExisting ? 'Regeneration enabled for current homepage images. Existing optimized images will be rebuilt with the current conversion settings.' : 'Discovering current homepage images…'], startTime: Date.now() });
			pushToast({ type: 'info', text: 'Discovering current homepage images…' });
			try {
				if (source.syncBeforeAction) { await source.syncBeforeAction(); }
				token = await beginSession('');
				completed = await runHomepagePriorityPhase(token, getCancelRequested, fail, true, forceRegenerateExisting);
			} catch (error) { fail(error); }
			finally {
				if (token) { try { await endSession(token, false, error => { throw error; }); } catch (error) { fail(error); } }
				const cancelled = getCancelRequested();
				const message = failures.length ? failures.join(' | ') : (cancelled || !completed
					? 'Homepage image conversion paused. Pending work was retained.' : 'Selected homepage image conversions are ready. Browser delivery and responsive sizing were not checked by this action.');
				setProcess(prev => Object.assign({}, prev, { active: false, cancellable: false,
					complete: completed && !cancelled && !failures.length, failed: !!failures.length,
					label: failures.length ? 'Homepage image conversion needs attention' : (cancelled || !completed ? 'Homepage image conversion paused' : 'Homepage image conversion complete'),
					logs: (prev.logs || []).concat([message]).slice(-50) }));
				pushToast({ type: failures.length ? 'error' : (cancelled || !completed ? 'warning' : 'success'), text: message });
				setBusy(false);
				refreshAfterCompletedWork('media.homepage-complete', { 'media-queue-refresh': () => refreshMediaQueueStatus(false), 'stats-refresh': () => refreshStats() });
			}
		}

		let mediaOptimizationStartInFlight = false;

		function retainUnfinishedPreparation(outcome, fallback) {
			const lastState = outcome && outcome.state ? outcome.state : fallback;
			if (lastState.preparationRetry) {
				persistJobState(Object.assign({}, lastState, {
					preparation: lastState.preparationRetry, preparationRetry: null, hasMore: true,
					cursor: '', nextCursor: '', pendingItems: [], outputDiscoveryCursor: 0, outputDiscoveryComplete: false, outputDiscoveryState: {},
					logs: (lastState.logs || []).concat(['Discovery remains unfinished. Resume will retry it and continue the selected conversion.']).slice(-50),
				}));
				setProcess(prev => Object.assign({}, prev, { active: false, cancellable: false, label: 'Media discovery needs retry' }));
				pushToast({ type: 'warning', text: 'Media work stopped with discovery still unfinished. Resume will retry it and continue the selected conversion.' });
			}
		}

		async function startMediaOptimization(forceRestart, forceRegenerateExisting) {
			forceRestart = !!forceRestart;
			forceRegenerateExisting = !!forceRegenerateExisting;
			const savedJob = getSavedJob();
			const controls = getJobControls('media');
			const resume = !forceRestart && !!savedJob && controls.canResume && (savedJob.forceRegenerateExisting || !forceRegenerateExisting);
			if (mediaOptimizationStartInFlight || isBusy()) { return; }
			if (resume && !savedJob.preparation && !savedJob.preparationRetry) {
				try { const outcome = await runJob(savedJob, false); retainUnfinishedPreparation(outcome, savedJob); }
				catch (error) { pushToast({ type: 'error', text: error && error.message ? error.message : 'Media optimization could not resume.' }); }
				return;
			}
			if (resume) { forceRegenerateExisting = !!savedJob.forceRegenerateExisting; }
			let preparing = resume ? Object.assign({}, savedJob) : {
				type: 'media', hasMore: true, processed: 0, total: 0, startTime: Date.now(),
				forceRegenerateExisting, mode: forceRegenerateExisting ? 'regenerate_existing' : 'normal',
				logs: [forceRegenerateExisting ? 'Preparing media regeneration…' : 'Preparing media optimization…'],
				preparation: { phase: forceRegenerateExisting ? 'index' : 'homepage', generation: createMediaRebuildGeneration(), resetRequested: true, requeued: 0 },
			};
			if (resume) {
				preparing.preparation = preparing.preparationRetry || (preparing.preparation && preparing.preparation.retry) || preparing.preparation;
				preparing.preparationRetry = null;
				preparing.outputDiscoveryCursor = 0;
				preparing.outputDiscoveryComplete = false;
				preparing.outputDiscoveryState = {};
			}
			const checkpoint = patch => {
				preparing = Object.assign({}, preparing, { preparation: Object.assign({}, preparing.preparation, patch) });
				persistJobState(preparing);
			};
			const pause = () => {
				if (!getCancelRequested()) { return false; }
				preparing = Object.assign({}, preparing, { active: false, cancelRequested: true, logs: (preparing.logs || []).concat(['Media preparation paused. Resume will continue from the saved phase.']).slice(-50) });
				persistJobState(preparing);
				setProcess(prev => Object.assign({}, prev, { active: false, cancellable: false, cancelRequested: true }));
				pushToast({ type: 'success', text: __('Media preparation paused. Resume will continue from the saved phase.', 'ultracache') });
				return true;
			};
			mediaOptimizationStartInFlight = true;
			setBusy(true); setCancelRequested(false); persistJobState(preparing);
			setProcess({ type: 'media', active: true, showWhenInactive: true, cancellable: true, cancelRequested: false,
				label: forceRegenerateExisting ? 'Preparing Media Regeneration' : 'Preparing Media Optimization',
				current: Number(preparing.preparation.scanned || 0), total: Number(preparing.preparation.total || 0), logs: preparing.logs, startTime: preparing.startTime });
			let preflightSessionToken = ''; let handedToRunner = false;
			try {
				preflightSessionToken = await beginSession(preparing.manualSessionToken || '');
				preparing = Object.assign({}, preparing, { manualSessionToken: preflightSessionToken }); checkpoint({});
				if (pause()) { return; }
				if (preparing.preparation.phase === 'homepage') {
					if (!await runHomepagePriorityPhase(preflightSessionToken, pause, (error, stage) => {
						checkpoint({ discoveryErrors: Number(preparing.preparation.discoveryErrors || 0) + 1,
							retry: { phase: 'homepage', generation: preparing.preparation.generation, resetRequested: false, requeued: 0 } });
						core.reportNonFatalAdminError('media.preparation.homepage.' + stage, error, { severity: 'error', userVisible: true, pushToast });
					})) { return; }
					checkpoint({ phase: 'preflight' });
				}
				if (forceRegenerateExisting) {
					if (!await requeueCompletedMediaForRegeneration(() => preparing.preparation, checkpoint, pause)) { return; }
				}
				if (pause()) { return; }
				const preflight = await fetchJobBatch('', 1, preparing);
				preparing = Object.assign({}, preparing, { outputDiscoveryCursor: preflight.outputDiscoveryCursor || 0, outputDiscoveryState: preflight.outputDiscoveryState || {},
					outputDiscoveryComplete: !!preflight.outputDiscoveryComplete,
					outputDiscoveryErrors: Number(preparing.outputDiscoveryErrors || 0) + (preflight.outputDiscoveryFailures || []).length }); checkpoint({});
				if (preflight.queue) { applyMediaQueueStatus(preflight.queue); }
				if (pause()) { return; }
				if (!forceRegenerateExisting && !preparing.preparation.retry && preflight.queueIsComplete && !Number(preflight.queueFailed || 0) && !Number(preflight.queueLocalAssetFailed || 0) && !preflight.hasMore && !preparing.outputDiscoveryErrors && !(preflight.items && preflight.items.length)) {
					const completeText = 'Media optimization complete. No pending media items need optimization.';
					pushToast({ type: 'success', text: completeText });
					setProcess(prev => Object.assign({}, prev, { active: false, cancellable: false, label: __('Media optimization complete', 'ultracache'), logs: [completeText] }));
					persistJobState(null);
					refreshAfterCompletedWork('media.conversion-complete', { 'media-queue-refresh': () => refreshMediaQueueStatus(false), 'stats-refresh': () => refreshStats() });
					return;
				}
				const requeued = Number(preparing.preparation.requeued || 0);
				const initialLogs = forceRegenerateExisting
					? ['Rebuild existing optimized images is enabled; queued ' + formatNumber(requeued) + ' already optimized media items for regeneration.']
					: ['Background media generation paused; dashboard has exclusive conversion ownership.'];
				const ready = Object.assign({}, preparing, {
					outputDiscoveryErrors: Number(preparing.outputDiscoveryErrors || 0) + Number(preparing.preparation.discoveryErrors || 0),
					outputDiscoveryIncomplete: !!preparing.preparation.retry || (preflight.outputDiscoveryFailures || []).length > 0,
					preparationRetry: preparing.preparation.retry || ((preflight.outputDiscoveryFailures || []).length ? { phase: 'preflight', requeued: 0 } : null),
					queueStatusErrorCount: Number(preparing.queueStatusErrorCount || 0) + (preflight.queueStatusErrors || []).length,
					preparation: null, type: 'media', label: forceRegenerateExisting ? __('Regenerating Media', 'ultracache') : __('Checking Media', 'ultracache'),
					cursor: preflight.cursor || '', nextCursor: preflight.nextCursor || '', processed: Math.max(0, Number(preflight.queueCompleted || 0)),
					total: Math.max(0, Number(preflight.workTotal || preflight.total || 0)), pendingItems: Array.isArray(preflight.items) ? preflight.items.slice() : [],
					hasMore: !!preflight.hasMore, queueBuilding: !!preflight.queueBuilding, failedCount: Math.max(0, Number(preflight.queueFailed || 0)),
					logs: initialLogs, batchSize: defaultBatchSize, manualSessionToken: preflightSessionToken,
				});
				persistJobState(ready); handedToRunner = true;
				const outcome = await runJob(ready, false, preflightSessionToken); preflightSessionToken = '';
				retainUnfinishedPreparation(outcome, ready);
			} catch (error) {
				setProcess(prev => Object.assign({}, prev, { active: false, showWhenInactive: true, cancellable: false,
					logs: (prev.logs || []).concat([error && error.message ? error.message : 'Media optimization could not start.']).slice(-50) }));
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media optimization could not start.' });
			} finally {
				if (preflightSessionToken && !await endSession(preflightSessionToken)) {
					core.reportNonFatalAdminError('media.preparation.release', new Error('The media preparation session could not be released.'), {
						severity: 'warning', userVisible: true, pushToast,
						toastText: 'Media preparation stopped locally, but its server session could not be released. Resume to retry using the saved session.',
					});
				}
				if (!handedToRunner) { setBusy(false); }
				mediaOptimizationStartInFlight = false;
			}
		}

		async function runMediaQueueRestAction(action, label, successText, extraParams) {
			if (isBusy()) {
				return null;
			}
			setBusy(true);
			setProcess({
				type: 'media',
				active: true,
				showWhenInactive: true,
				label,
				current: 0,
				total: 0,
				logs: [label + '…'],
				startTime: Date.now(),
				cancellable: false,
				cancelRequested: false,
			});
			try {
				const params = Object.assign({ media_format: getSelectedMediaQueueFormat() }, extraParams || {});
				let response = null;
				let changedTotal = 0;
				do {
					response = await apiRequest(action, params);
					if (!response || response.success === false) {
						throw new Error(response && response.message ? response.message : 'Media queue batch failed.');
					}
					applyMediaQueueStatus(response);
					changedTotal += Math.max(0, Number((response && (response.retried || response.cleared || (response.repair && response.repair.requeued))) || 0));
					if (response && response.hasMore) {
						setProcess(function (prev) {
							return Object.assign({}, prev, {
								logs: (prev.logs || []).concat(['Processed ' + formatNumber(changedTotal) + ' row(s); continuing safely…']).slice(-50),
							});
						});
						await sleep(80);
					}
				} while (!response || response.hasMore);

				const message = action === 'media_queue_clear_completed'
					? 'Cleared ' + formatNumber(changedTotal) + ' completed media queue history row(s); retained ' + formatNumber(Math.max(0, Number(response && response.retainedForPublication || 0))) + ' source row(s) for unfinished page publication.'
					: (response && response.message ? String(response.message) : successText);
				const statusText = 'Queue: ' + formatNumber(response && response.total ? response.total : 0) + ' attachment(s), ' + formatNumber(response && response.pending ? response.pending : 0) + ' pending, ' + formatNumber(response && response.alreadyOptimized ? response.alreadyOptimized : 0) + ' already optimized, ' + formatNumber(response && response.failed ? response.failed : 0) + ' failed.';
				setProcess({
					type: 'media',
					active: false,
					showWhenInactive: true,
					label: label + ' complete',
					complete: true,
					current: Math.max(0, Number(response && response.total ? response.total : 0)),
					total: Math.max(0, Number(response && response.total ? response.total : 0)),
					logs: [message, statusText],
					startTime: Date.now(),
					cancellable: false,
					cancelRequested: false,
				});
				pushToast({ type: 'success', text: action === 'media_queue_clear_completed' ? message : successText });
				refreshAfterCompletedWork('media.queue-action-complete', {
					'media-queue-refresh': () => refreshMediaQueueStatus(false),
					'stats-refresh': () => refreshStats(),
				});
				return response;
			} catch (error) {
				setProcess(function (prev) {
					return Object.assign({}, prev, {
						type: 'media',
						active: false,
						showWhenInactive: true,
						cancellable: false,
						complete: false,
						logs: (prev.logs || []).concat([error && error.message ? error.message : 'Media queue action failed.']).slice(-50),
					});
				});
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media queue action failed.' });
				return null;
			} finally {
				setBusy(false);
			}
		}

		async function rebuildMediaQueue(forceRestart) {
			forceRestart = !!forceRestart;
			const controls = getJobControls('media_rebuild');
			const savedJob = getSavedJob();
			const isResume = !forceRestart && controls.canResume;
			if (!isResume && typeof window !== 'undefined' && typeof window.confirm === 'function') {
				if (!window.confirm('Rebuild and repair the full media queue? This scans the Media Library, verifies required optimized files, and does not delete existing AVIF/WebP files.')) {
					return;
				}
			}
			if (isBusy()) {
				return;
			}
			setBusy(true);
			setCancelRequested(false);
			const startedAt = Date.now();
			let totalScanned = isResume ? Math.max(0, Number(savedJob && savedJob.scanned ? savedJob.scanned : 0)) : 0;
			let totalQueued = isResume ? Math.max(0, Number(savedJob && savedJob.queued ? savedJob.queued : 0)) : 0;
			let rebuildGeneration = isResume && savedJob && savedJob.rebuildGeneration
				? String(savedJob.rebuildGeneration)
				: createMediaRebuildGeneration();
			let reset = forceRestart || !isResume || !!(savedJob && savedJob.resetRequested);
			const initialProcessed = isResume ? Math.max(0, Number(savedJob && savedJob.processed ? savedJob.processed : 0)) : 0;
			const initialTotal = isResume ? Math.max(0, Number(savedJob && savedJob.total ? savedJob.total : 0)) : 0;
			setProcess({
				type: 'media_rebuild',
				active: true,
				showWhenInactive: true,
				label: isResume ? 'Resuming Media Queue Rebuild / Repair' : 'Rebuilding / Repairing Media Queue',
				current: initialProcessed,
				total: initialTotal,
				logs: [],
				startTime: startedAt,
				cancellable: true,
				cancelRequested: false,
			});
			persistJobState({
				type: 'media_rebuild',
				processed: initialProcessed,
				total: initialTotal,
				scanned: totalScanned,
				queued: totalQueued,
				hasMore: true,
				logs: [],
				startTime: startedAt,
				rebuildGeneration, resetRequested: reset,
			});
			try {
				let response = null;
				do {
					if (getCancelRequested()) {
						const pausedJob = {
							type: 'media_rebuild',
							processed: response && response.buildOffset ? Number(response.buildOffset) : totalScanned,
							total: response && response.libraryTotal ? Number(response.libraryTotal) : (response && response.total ? Number(response.total) : 0),
							scanned: totalScanned,
							queued: totalQueued,
							hasMore: true,
							logs: [],
							startTime: startedAt,
							rebuildGeneration, resetRequested: reset,
						};
						persistJobState(pausedJob);
						setProcess(function (prev) { return Object.assign({}, prev, { active: false, cancellable: false, cancelRequested: true }); });
						pushToast({ type: 'success', text: __('Media queue rebuild/repair paused. You can resume it later.', 'ultracache') });
						return;
					}

					try {
						response = await apiRequest('media_queue_rebuild', {
							media_format: getSelectedMediaQueueFormat(),
							limit: 0,
							reset,
							time_budget: 20,
							generation: rebuildGeneration,
						});
					} catch (error) {
						const restCode = error && error.rest && error.rest.code ? String(error.rest.code) : '';
						const isLocked = restCode === 'media_queue_rebuild_locked' || !!(error && error.data && error.data.locked);
						if (isLocked) {
							await sleep(500);
							continue;
						}
						throw error;
					}

					if (!response || response.success === false) {
						throw new Error(response && response.message ? response.message : 'Media queue batch failed.');
					}
					reset = false;
					rebuildGeneration = response && response.rebuildGeneration ? String(response.rebuildGeneration) : rebuildGeneration;
					totalScanned += Math.max(0, Number(response && response.scanned ? response.scanned : 0));
					totalQueued += Math.max(0, Number(response && response.queued ? response.queued : 0));
					applyMediaQueueStatus(response);
					const total = Math.max(0, Number(response && response.libraryTotal ? response.libraryTotal : (response && response.total ? response.total : 0)));
					const rawCurrent = Math.max(0, Number(response && response.buildOffset ? response.buildOffset : totalScanned));
					const current = total > 0 ? Math.min(rawCurrent, total) : rawCurrent;
					setProcess(function (prev) { return Object.assign({}, prev, { current, total, cancellable: true }); });
					persistJobState({
						type: 'media_rebuild',
						processed: current,
						total,
						scanned: totalScanned,
						queued: totalQueued,
						hasMore: !!(response && response.hasMore),
						logs: [],
						startTime: startedAt,
						rebuildGeneration, resetRequested: reset,
					});
					await sleep(80);
				} while (!response || response.hasMore);

				setProcess(function (prev) {
					const finalTotal = Math.max(0, Number(response && response.libraryTotal ? response.libraryTotal : (prev.total || 0)));
					return Object.assign({}, prev, {
						active: false,
						cancellable: false,
						cancelRequested: false,
						showWhenInactive: true,
						label: __('Media Queue Rebuild / Repair complete', 'ultracache'),
						current: finalTotal,
						total: finalTotal,
						logs: [],
					});
				});
				persistJobState(null);
				pushToast({ type: 'success', text: __('Media queue rebuilt and repaired.', 'ultracache') });
				refreshAfterCompletedWork('media.queue-rebuild-complete', {
					'media-queue-refresh': () => refreshMediaQueueStatus(false),
					'stats-refresh': () => refreshStats(),
				});
			} catch (error) {
				setProcess(function (prev) {
					return Object.assign({}, prev, {
						active: false,
						cancellable: false,
						showWhenInactive: true,
						logs: (prev.logs || []).concat([error && error.message ? error.message : 'Media queue rebuild failed.']).slice(-50),
					});
				});
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media queue rebuild failed.' });
			} finally {
				setCancelRequested(false);
				setBusy(false);
			}
		}

		async function toggleMediaBackgroundWork(paused) {
			if (getMediaBackgroundControlBusy()) {
				return;
			}

			setMediaBackgroundControlBusy(true);
			if (paused) {
				setCancelRequested(true);
				markMediaProcessCancelRequested(true);
			}

			try {
				const response = await apiRequest('media_background_control', {
					media_format: getSelectedMediaQueueFormat(),
					paused: !!paused,
				});
				applyMediaQueueStatus(response);
				pushToast({
					type: 'success',
					text: paused
						? 'Media stop requested. The current physical file can finish; no new file will start until you resume. The queue and existing optimized files are preserved.'
						: 'Media generation resumed.',
				});
			} catch (error) {
				if (paused) {
					setCancelRequested(false);
					markMediaProcessCancelRequested(false);
				}
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media background control failed.' });
			} finally {
				setMediaBackgroundControlBusy(false);
			}
		}

		async function recountOptimizedImageFiles() {
			if (isBusy()) {
				return;
			}
			setBusy(true);
			try {
				const response = await refreshMediaQueueStatus(true);
				const counts = response && response.mediaFileCounts ? response.mediaFileCounts : {};
				const total = Math.max(0, Number(counts.total || 0));
				if (counts.persistenceError || counts.needsRecount) {
					const errors = Object.values(counts.scanErrors || {});
					if (counts.persistenceError) { errors.push(counts.persistenceError); }
					pushToast({ type: 'error', text: errors.join(' | ') || 'Some directories could not be counted. Completed directories were updated.' });
				} else {
					pushToast({ type: 'success', text: 'Optimized image file count updated. Found ' + formatNumber(total) + ' file' + (total === 1 ? '' : 's') + '.' });
				}
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Optimized image file recount failed.' });
			} finally {
				setBusy(false);
			}
		}

		async function retryFailedMediaQueue() {
			await runMediaQueueRestAction('media_queue_retry_failed', 'Retrying Failed Media', 'Failed media moved back to pending.');
		}

		async function clearCompletedMediaQueue() {
			if (typeof window !== 'undefined' && typeof window.confirm === 'function') {
				if (!window.confirm('Clear completed media queue rows? This does not delete optimized image files.')) {
					return;
				}
			}
			await runMediaQueueRestAction('media_queue_clear_completed', 'Clearing Completed Queue Rows', 'Completed media queue rows cleared.');
		}

		return {
			startMediaOptimization,
			optimizeFrontpageImagesOnly,
			runMediaQueueRestAction,
			rebuildMediaQueue,
			toggleMediaBackgroundWork,
			recountOptimizedImageFiles,
			retryFailedMediaQueue,
			clearCompletedMediaQueue,
		};
	}

	admin.define('media', {
		configure,
		processJobItem,
		fetchJobBatch,
		beginManualSession,
		endManualSession,
		runHomepageMediaPhase,
		createController,
	});
})(window);
