/* UltraCache Admin - Media Library replacement state and workflow orchestration */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before media-replacement.js.');
	}

	const core = admin.get('core');
	const api = admin.get('api');
	const jobs = admin.get('jobs');
	if (!core || !api || !jobs) {
		throw new Error('UltraCache admin core/api/jobs modules are required before media-replacement.js.');
	}

	const { useState, useEffect, useRef, __, reportNonFatalAdminError } = core;
	const { apiRequest } = api;
	const { createJobRunner } = jobs;
	const MEDIA_REPLACEMENT_SESSION_STORAGE_KEY = 'ultracache-media-replacement-session-v1';

	function normalizeMediaLibraryReplacementSessionToken(token) {
		return String(token || '').replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 128);
	}

	function loadMediaLibraryReplacementSessionToken() {
		try {
			return normalizeMediaLibraryReplacementSessionToken(window.sessionStorage.getItem(MEDIA_REPLACEMENT_SESSION_STORAGE_KEY));
		} catch (error) {
			return '';
		}
	}

	function persistMediaLibraryReplacementSessionToken(token) {
		const normalizedToken = normalizeMediaLibraryReplacementSessionToken(token);
		try {
			if (normalizedToken) {
				window.sessionStorage.setItem(MEDIA_REPLACEMENT_SESSION_STORAGE_KEY, normalizedToken);
			} else {
				window.sessionStorage.removeItem(MEDIA_REPLACEMENT_SESSION_STORAGE_KEY);
			}
		} catch (error) {
			reportNonFatalAdminError('media-replacement.session-token.persist', error, { severity: 'warning', dedupeKey: 'media-replacement.session-token.persist' });
		}
		return normalizedToken;
	}


	function useMediaReplacementState(initialStatus) {
		const [mediaLibraryReplacementBusy, setMediaLibraryReplacementBusy] = useState(false);
		const [mediaLibraryReplacementStatus, setMediaLibraryReplacementStatus] = useState(initialStatus);
		const [mediaLibraryReplacementPreview, setMediaLibraryReplacementPreview] = useState(null);
		const [mediaLibraryReplacementPreviewOpen, setMediaLibraryReplacementPreviewOpen] = useState(false);
		const [mediaLibraryReplacementDbPreview, setMediaLibraryReplacementDbPreview] = useState(null);
		const [mediaLibraryReplacementDbPreviewOpen, setMediaLibraryReplacementDbPreviewOpen] = useState(false);
		const [mediaLibraryReplacementBlockersModal, setMediaLibraryReplacementBlockersModal] = useState({
			open: false,
			loading: false,
			payload: null,
			error: '',
		});
		const mediaLibraryReplacementBlockers = mediaLibraryReplacementBlockersModal && mediaLibraryReplacementBlockersModal.payload
			? mediaLibraryReplacementBlockersModal.payload
			: null;
		const mediaLibraryReplacementBlockersOpen = !!(
			mediaLibraryReplacementBlockersModal
			&& mediaLibraryReplacementBlockersModal.open
			&& mediaLibraryReplacementBlockersModal.payload
		);
		const setMediaLibraryReplacementBlockersOpen = (nextOpen) => {
			setMediaLibraryReplacementBlockersModal((current) => {
				const currentState = current && typeof current === 'object' ? current : {};
				const open = typeof nextOpen === 'function'
					? !!nextOpen(!!currentState.open)
					: !!nextOpen;
				return Object.assign({}, currentState, { open: open && !!currentState.payload });
			});
		};
		const [mediaLibraryReplacementBlockerDecisions, setMediaLibraryReplacementBlockerDecisions] = useState({});
		const [mediaLibraryReplacementCleanupPreview, setMediaLibraryReplacementCleanupPreview] = useState(null);
		const [mediaLibraryReplacementCleanupPreviewOpen, setMediaLibraryReplacementCleanupPreviewOpen] = useState(false);
		const [mediaLibraryReplacementWarningAction, setMediaLibraryReplacementWarningAction] = useState('');
		const [mediaLibraryReplacementWarningConfirmation, setMediaLibraryReplacementWarningConfirmation] = useState('');
		const mediaLibraryReplacementSessionTokenRef = useRef(loadMediaLibraryReplacementSessionToken());
		const mediaLibraryReplacementStatusRefreshInFlightRef = useRef(false);

		return {
			mediaLibraryReplacementBusy,
			setMediaLibraryReplacementBusy,
			mediaLibraryReplacementStatus,
			setMediaLibraryReplacementStatus,
			mediaLibraryReplacementPreview,
			setMediaLibraryReplacementPreview,
			mediaLibraryReplacementPreviewOpen,
			setMediaLibraryReplacementPreviewOpen,
			mediaLibraryReplacementDbPreview,
			setMediaLibraryReplacementDbPreview,
			mediaLibraryReplacementDbPreviewOpen,
			setMediaLibraryReplacementDbPreviewOpen,
			mediaLibraryReplacementBlockersModal,
			setMediaLibraryReplacementBlockersModal,
			mediaLibraryReplacementBlockers,
			mediaLibraryReplacementBlockersOpen,
			setMediaLibraryReplacementBlockersOpen,
			mediaLibraryReplacementBlockerDecisions,
			setMediaLibraryReplacementBlockerDecisions,
			mediaLibraryReplacementCleanupPreview,
			setMediaLibraryReplacementCleanupPreview,
			mediaLibraryReplacementCleanupPreviewOpen,
			setMediaLibraryReplacementCleanupPreviewOpen,
			mediaLibraryReplacementWarningAction,
			setMediaLibraryReplacementWarningAction,
			mediaLibraryReplacementWarningConfirmation,
			setMediaLibraryReplacementWarningConfirmation,
			mediaLibraryReplacementSessionTokenRef,
			mediaLibraryReplacementStatusRefreshInFlightRef,
		};
	}

	function useMediaReplacementWorkflow(config) {
		const source = config && typeof config === 'object' ? config : {};
		const {
			mediaLibraryReplacementBusy,
			setMediaLibraryReplacementBusy,
			mediaLibraryReplacementStatus,
			setMediaLibraryReplacementStatus,
			mediaLibraryReplacementPreview,
			setMediaLibraryReplacementPreview,
			mediaLibraryReplacementPreviewOpen,
			setMediaLibraryReplacementPreviewOpen,
			mediaLibraryReplacementDbPreview,
			setMediaLibraryReplacementDbPreview,
			mediaLibraryReplacementDbPreviewOpen,
			setMediaLibraryReplacementDbPreviewOpen,
			mediaLibraryReplacementBlockersModal,
			setMediaLibraryReplacementBlockersModal,
			mediaLibraryReplacementBlockers,
			mediaLibraryReplacementBlockersOpen,
			setMediaLibraryReplacementBlockersOpen,
			mediaLibraryReplacementBlockerDecisions,
			setMediaLibraryReplacementBlockerDecisions,
			mediaLibraryReplacementCleanupPreview,
			setMediaLibraryReplacementCleanupPreview,
			mediaLibraryReplacementCleanupPreviewOpen,
			setMediaLibraryReplacementCleanupPreviewOpen,
			mediaLibraryReplacementWarningAction,
			setMediaLibraryReplacementWarningAction,
			mediaLibraryReplacementWarningConfirmation,
			setMediaLibraryReplacementWarningConfirmation,
			mediaLibraryReplacementSessionTokenRef,
			mediaLibraryReplacementStatusRefreshInFlightRef,
			busy,
			mediaConversionTestBusy,
			process,
			cancelRequestedRef,
			setBusy,
			setProcess,
			updateProcessState,
			pushToast,
			getMediaConversionTestCacheBust,
		} = source;
		const reportedStatusErrorsRef = useRef([]);

		async function refreshMediaLibraryReplacementWorkflowStatus() {
			if (mediaLibraryReplacementStatusRefreshInFlightRef.current) {
				return mediaLibraryReplacementStatus || null;
			}

			mediaLibraryReplacementStatusRefreshInFlightRef.current = true;
			try {
				const response = await apiRequest('media_library_replacement_status', {
					cacheBust: getMediaConversionTestCacheBust(),
				});
				setMediaLibraryReplacementStatus(response || null);
				const diagnosticErrors = [
					['media-replacement.rollback-status', String(response && response.rollback && response.rollback.originalsReadError || '')],
					['media-replacement.item-statistics', String(response && (response.summaryReadError || response.delete && response.delete.summaryReadError) || '')],
					['media-replacement.rollback-destination-statistics', String(response && response.rollback && response.rollback.destinationStatisticsReadError || '')],
					['media-replacement.rollback-destination-failure-state', String(response && response.rollback && response.rollback.destinationFailureStateWriteError || '')],
					['media-replacement.rollback-database-statistics', String(response && response.rollback && response.rollback.databaseStatisticsReadError || '')],
					['media-replacement.rollback-theme-statistics', String(response && response.rollback && response.rollback.themeStatisticsReadError || '')],
					['media-replacement.rollback-metadata-statistics', String(response && response.rollback && response.rollback.metadataStatisticsReadError || '')],
					['media-replacement.rollback-progress-state', String(response && response.rollback && response.rollback.progressStateWriteError || '')],
				].filter((entry) => entry[1]);
				for (const [context, message] of diagnosticErrors) {
					if (!reportedStatusErrorsRef.current.includes(message)) {
						try {
							reportNonFatalAdminError(context, new Error(message), {
								severity: 'warning', userVisible: true, pushToast, toastText: message,
							});
						} catch (ignored) {
							// The returned diagnostic remains visible in workflow status;
							// its reporting cannot stop the selected independent action.
						}
					}
				}
				reportedStatusErrorsRef.current = diagnosticErrors.map((entry) => entry[1]);
				if (response && response.replacementSession && response.replacementSession.active === false) {
					mediaLibraryReplacementSessionTokenRef.current = persistMediaLibraryReplacementSessionToken('');
				}
				return response;
			} finally {
				mediaLibraryReplacementStatusRefreshInFlightRef.current = false;
			}
		}

		function rememberMediaLibraryReplacementResult(section, result) {
			setMediaLibraryReplacementStatus((current) => {
				const next = Object.assign({}, current || {}, { [section]: result });
				if (typeof result.workflowStage === 'string') { next.workflowStage = result.workflowStage; }
				if (typeof result.workflowVerifyCompleted === 'boolean') { next.workflowVerifyCompleted = result.workflowVerifyCompleted; }
				if (section === 'do' && result.verify && typeof result.verify === 'object') { next.verify = result.verify; }
				if (section === 'verify' && result.delete && typeof result.delete === 'object') { next.delete = result.delete; }
				if (section === 'prepare' && result.do && typeof result.do === 'object') { next.do = result.do; }
				return next;
			});
		}

		function refreshMediaLibraryReplacementStatusAfterWork(section, result) {
			// The action response is the actual result. Display refresh is independent.
			rememberMediaLibraryReplacementResult(section, result);
			refreshMediaLibraryReplacementWorkflowStatus().catch((error) => {
				reportNonFatalAdminError('media-replacement.' + section + '-status-refresh', error, {
					severity: 'error', userVisible: true, pushToast,
					toastText: __('The replacement action returned its result, but dashboard status could not be refreshed: ', 'ultracache') + (error.message || String(error)),
				});
			});
		}

		function mediaLibraryReplacementStatusNeedsPolling(status) {
			if (!status || typeof status !== 'object') {
				return false;
			}

			const session = status.replacementSession && typeof status.replacementSession === 'object'
				? status.replacementSession
				: {};
			return session.active === true;
		}

		useEffect(() => {
			let disposed = false;
			const refreshInitialReplacementStatus = async () => {
				if (disposed) {
					return;
				}
				try {
					await refreshMediaLibraryReplacementWorkflowStatus();
				} catch (error) {
					reportNonFatalAdminError('media-replacement.status-refresh', error, { severity: 'warning', dedupeKey: 'media-replacement.status-refresh', dedupeWindowMs: 30000 });
				}
			};

			refreshInitialReplacementStatus();
			return () => {
				disposed = true;
			};
		}, []);

		const mediaLibraryReplacementPollingActive = mediaLibraryReplacementBusy
			|| mediaLibraryReplacementStatusNeedsPolling(mediaLibraryReplacementStatus);

		useEffect(() => {
			if (!mediaLibraryReplacementPollingActive) {
				return undefined;
			}

			let disposed = false;
			let timeoutId = 0;
			const clearScheduledRefresh = () => {
				if (timeoutId) {
					window.clearTimeout(timeoutId);
					timeoutId = 0;
				}
			};
			const scheduleRefresh = () => {
				clearScheduledRefresh();
				if (disposed || (typeof document !== 'undefined' && document.hidden)) {
					return;
				}
				timeoutId = window.setTimeout(refreshReplacementStatus, 10000);
			};
			const refreshReplacementStatus = async () => {
				timeoutId = 0;
				if (disposed || (typeof document !== 'undefined' && document.hidden)) {
					return;
				}
				try {
					await refreshMediaLibraryReplacementWorkflowStatus();
				} catch (error) {
					reportNonFatalAdminError('media-replacement.status-refresh', error, { severity: 'warning', dedupeKey: 'media-replacement.status-refresh', dedupeWindowMs: 30000 });
				} finally {
					if (!disposed) {
						scheduleRefresh();
					}
				}
			};
			const handleVisibilityChange = () => {
				if (document.hidden) {
					clearScheduledRefresh();
					return;
				}
				scheduleRefresh();
			};

			scheduleRefresh();
			document.addEventListener('visibilitychange', handleVisibilityChange);
			return () => {
				disposed = true;
				clearScheduledRefresh();
				document.removeEventListener('visibilitychange', handleVisibilityChange);
			};
		}, [mediaLibraryReplacementPollingActive]);

		async function loadMediaLibraryReplacementPreviewPage(offset = 0) {
			const response = await apiRequest('media_library_replacement_preview', {
				cacheBust: getMediaConversionTestCacheBust(),
				limit: 200,
				offset: Math.max(0, Number(offset || 0)),
			});
			setMediaLibraryReplacementPreview(response || null);
			return response;
		}


		function canRefreshMediaLibraryReplacementMappingPreview(response) {
			if (!response || !response.success || response.blocked || response.emptyRegistry || response.restartBlocked) {
				return false;
			}
			const status = response.status ? String(response.status) : '';
			return status !== 'blocked_no_candidates' && status !== 'empty_registry';
		}

		function canRefreshMediaLibraryReplacementDatabasePreview(response) {
			if (!response || !response.success || response.blocked || response.emptyRegistry || response.restartBlocked) {
				return false;
			}
			const status = response.status ? String(response.status) : '';
			return status !== 'blocked_no_candidates' && status !== 'empty_registry';
		}

		function getMediaLibraryReplacementNextActionKey() {
			if (mediaLibraryReplacementBusy) {
				return '';
			}

			const statusData = mediaLibraryReplacementStatus && typeof mediaLibraryReplacementStatus === 'object' ? mediaLibraryReplacementStatus : {};
			const mappingSummary = mediaLibraryReplacementPreview && mediaLibraryReplacementPreview.summary && typeof mediaLibraryReplacementPreview.summary === 'object' ? mediaLibraryReplacementPreview.summary : {};
			const dbSummary = mediaLibraryReplacementDbPreview && mediaLibraryReplacementDbPreview.summary && typeof mediaLibraryReplacementDbPreview.summary === 'object' ? mediaLibraryReplacementDbPreview.summary : (statusData.summary && typeof statusData.summary === 'object' ? statusData.summary : {});
			const status = statusData.status ? String(statusData.status) : '';
			if (statusData.blocked || statusData.emptyRegistry || statusData.restartBlocked || status === 'blocked_no_candidates' || status === 'empty_registry') {
				return 'restart';
			}
			if (status === 'preparing' || status === 'prepared') {
				return statusData.hasMore ? 'prepare' : 'preview';
			}
			if (status === 'copying') {
				return 'copy';
			}
			if (status === 'metadata_preparing') {
				return 'metadata_prepare';
			}
			if (status === 'metadata_ready') {
				return 'metadata_apply';
			}
			if (status === 'metadata_applying') {
				return 'metadata_apply';
			}
			if (status === 'metadata_updated') {
				return 'refs_scan';
			}
			if (status === 'ref_indexing' || status === 'ref_indexed') {
				return statusData.hasMore ? 'refs_scan' : 'refs_match';
			}
			if (status === 'refs_matching' || status === 'refs_matched') {
				return statusData.hasMore ? 'refs_match' : 'db_preview';
			}
			if (status === 'db_replacing') {
				return 'db_apply';
			}
			if (status === 'db_replaced') {
				return 'db_verify';
			}
			if (status === 'db_verifying') {
				return 'db_verify';
			}
			if (status === 'db_verified') {
				return 'theme_css_scan';
			}
			if (status === 'theme_css_scanning') {
				return 'theme_css_scan';
			}
			if (status === 'theme_css_scanned') {
				return 'theme_css_preview';
			}
			if (status === 'theme_css_preview') {
				return Number(statusData.themeCssPendingRefs || 0) > 0 ? 'theme_css_apply' : 'cleanup_preview';
			}
			if (status === 'theme_css_applying' || status === 'theme_css_applied') {
				return Number(statusData.themeCssAppliedRefs || 0) > 0 || Number(statusData.themeCssVerifyFailedRefs || 0) > 0 ? 'theme_css_verify' : 'cleanup_preview';
			}
			if (status === 'theme_css_verifying') {
				return 'theme_css_verify';
			}
			if (status === 'theme_css_verified') {
				return 'cleanup_preview';
			}
			if (status === 'cleanup_applying') {
				return 'cleanup_apply';
			}
			if (status === 'cleanup_previewing') {
				return 'cleanup_preview';
			}
			if (status === 'cleanup_preview') {
				return Number(statusData.cleanupCandidates || 0) > 0 && !statusData.cleanupBlockedItems ? 'cleanup_apply' : 'cleanup_preview';
			}

			if (Number(dbSummary.pendingRefs || 0) > 0) {
				return 'db_apply';
			}
			if (Number(dbSummary.replacedRefs || 0) > Number(dbSummary.verifiedRefs || 0)) {
				return 'db_verify';
			}
			if (Number(dbSummary.verifyFailedRefs || 0) > 0) {
				return 'db_verify';
			}
			if (Number(dbSummary.totalRefs || 0) > 0 && Number(dbSummary.verifiedRefs || 0) + Number(dbSummary.notNeededRefs || 0) >= Number(dbSummary.totalRefs || 0)) {
				if (typeof statusData.themeCssRefs === 'undefined') {
					return 'theme_css_scan';
				}
				if (Number(statusData.themeCssPendingRefs || 0) > 0) {
					return status === 'theme_css_preview' ? 'theme_css_apply' : 'theme_css_preview';
				}
				if (Number(statusData.themeCssAppliedRefs || 0) > 0 || Number(statusData.themeCssVerifyFailedRefs || 0) > 0) {
					return 'theme_css_verify';
				}
				if (mediaLibraryReplacementCleanupPreview && mediaLibraryReplacementCleanupPreview.cleanupReady && Number(mediaLibraryReplacementCleanupPreview.cleanupCandidates || 0) > 0) {
					return 'cleanup_apply';
				}
				return 'cleanup_preview';
			}

			if (Number(statusData.remainingToCopy || 0) > 0 || Number(mappingSummary.matched || 0) > 0) {
				return 'copy';
			}
			if (Number(statusData.remainingMetadata || 0) > 0 || Number(statusData.copied || 0) > 0 || Number(mappingSummary.copied || 0) > 0) {
				return 'metadata_prepare';
			}
			if (Number(statusData.metadataPrepared || 0) > 0 || Number(mappingSummary.metadata_ready || 0) > 0) {
				return 'metadata_apply';
			}
			if (Number(statusData.metadataUpdated || 0) > 0 || Number(mappingSummary.metadata_updated || 0) > 0) {
				return 'refs_scan';
			}
			if (Number(statusData.referencesFound || 0) > 0 && Number(statusData.matchedRefs || 0) <= 0) {
				return 'refs_match';
			}
			if (Number(statusData.matchedRefs || 0) > 0) {
				return 'db_preview';
			}

			return 'preview';
		}

		function getMediaLibraryReplacementActionClass(actionKey, baseClass) {
			return String(baseClass || '');
		}

		function getMediaLibraryReplacementWorkflowStage() {
			const statusData = mediaLibraryReplacementStatus && typeof mediaLibraryReplacementStatus === 'object' ? mediaLibraryReplacementStatus : {};
			const persistedStage = statusData.workflowStage ? String(statusData.workflowStage) : '';
			if (['prepare', 'do', 'verify', 'delete', 'rollback', 'complete'].indexOf(persistedStage) !== -1) {
				if ('delete' === persistedStage && !statusData.workflowVerifyCompleted) {
					return 'verify';
				}
				return persistedStage;
			}
			const cleanupDeleted = Number(statusData.cleanupDeleted || 0);
			const cleanupCandidates = Number(statusData.cleanupCandidates || 0);
			const cleanupFailed = Number(statusData.cleanupFailed || 0);
			const cleanupBlocked = Number(statusData.cleanupBlockedItems || 0);

			if ('complete' === persistedStage && cleanupDeleted > 0 && cleanupCandidates <= 0 && cleanupFailed <= 0 && cleanupBlocked <= 0) {
				return 'complete';
			}

			const nextAction = getMediaLibraryReplacementNextActionKey();
			let derivedStage = 'prepare';
			if (['prepare', 'preview', 'copy', 'metadata_prepare', 'refs_scan', 'refs_match', 'db_preview', 'theme_css_scan', 'theme_css_preview'].indexOf(nextAction) !== -1) {
				derivedStage = 'prepare';
			} else if (['metadata_apply', 'db_apply', 'theme_css_apply'].indexOf(nextAction) !== -1) {
				derivedStage = 'do';
			} else if (['db_verify', 'theme_css_verify', 'cleanup_preview'].indexOf(nextAction) !== -1) {
				derivedStage = 'verify';
			} else if (nextAction === 'cleanup_apply') {
				derivedStage = 'delete';
			}

			if ('prepare' === derivedStage) {
				return 'prepare';
			}

			if (['do', 'verify', 'delete', 'rollback'].indexOf(persistedStage) !== -1 && persistedStage === derivedStage) {
				return persistedStage;
			}

			return derivedStage;
		}

		function getMediaLibraryReplacementStepInactiveReason(step, stage) {
			if (stage === 'complete') {
				return __('Media Library replacement is complete for this workflow.', 'ultracache');
			}
			if (step === 'prepare') {
				return stage === 'prepare' ? '' : __('Prepare is complete for the current workflow.', 'ultracache');
			}
			if (step === 'do') {
				if (stage === 'prepare') {
					return __('Prepare the replacement plan first.', 'ultracache');
				}
				return stage === 'do' ? '' : __('Do is complete for the current workflow.', 'ultracache');
			}
			if (step === 'verify') {
				if (stage === 'prepare') {
					return __('Prepare the replacement plan first.', 'ultracache');
				}
				if (stage === 'do') {
					return __('Run Do first.', 'ultracache');
				}
				return stage === 'verify' ? '' : __('Verify is complete for the current workflow.', 'ultracache');
			}
			if (step === 'delete') {
				if (stage === 'prepare') {
					return __('Prepare the replacement plan first.', 'ultracache');
				}
				if (stage === 'do') {
					return __('Run Do first.', 'ultracache');
				}
				if (stage === 'verify') {
					return __('Run Verify first.', 'ultracache');
				}
			}
			return '';
		}

		function isMediaLibraryReplacementReadinessRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.readinessRunnerReady === true);
		}

		function getMediaLibraryReplacementReadinessStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.readiness && typeof mediaLibraryReplacementStatus.readiness === 'object'
				? mediaLibraryReplacementStatus.readiness
				: {};
		}

		async function manageMediaLibraryReplacementSession(action, token = '', activeStep = 'readiness') {
			const response = await apiRequest('media_library_replacement_session', {
				action: String(action || ''),
				token: String(token || mediaLibraryReplacementSessionTokenRef.current || ''),
				activeStep: String(activeStep || 'readiness'),
			});
			if (response && response.token) {
				mediaLibraryReplacementSessionTokenRef.current = persistMediaLibraryReplacementSessionToken(response.token);
			}
			if (action === 'pause' || action === 'end') {
				mediaLibraryReplacementSessionTokenRef.current = persistMediaLibraryReplacementSessionToken('');
			}
			return response || {};
		}

		async function runMediaLibraryReplacementReadiness(forceRestart = false, continueToPrepare = false) {
			if (!isMediaLibraryReplacementReadinessRunnerReady() || busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			let latestReadiness = getMediaLibraryReplacementReadinessStatus();
			let resetPending = !!forceRestart || latestReadiness.status === 'idle' || latestReadiness.status === 'failed' || latestReadiness.inventoryComplete;
			const job = {
				type: 'media_replacement_readiness',
				label: __('Checking Replacement Readiness', 'ultracache'),
				processed: resetPending ? 0 : Math.max(0, Number(latestReadiness.scannedAttachments || 0)),
				total: Math.max(0, Number(latestReadiness.candidateAttachments || 0)),
				hasMore: true,
				cursor: String(latestReadiness.status || ''),
				batchSize: 1,
				logs: [resetPending ? __('Starting a fresh replacement readiness inventory.', 'ultracache') : __('Resuming the server-side replacement readiness inventory.', 'ultracache')],
				showWhenInactive: true,
			};

			const runner = createJobRunner({
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => { cancelRequestedRef.current = false; },
				setBusy: (value) => {
					setBusy(!!value);
					setMediaLibraryReplacementBusy(!!value);
				},
				updateProcessState,
				persistJobState: () => {},
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media_replacement_readiness',
				beginExclusiveSession: async (state, preferredToken) => {
					const response = await manageMediaLibraryReplacementSession('begin', preferredToken, 'readiness');
					if (!response.success || !response.token) {
						throw new Error(response.message || __('Could not acquire Media Library replacement ownership.', 'ultracache'));
					}
					return String(response.token);
				},
				endExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('end', token, 'readiness');
						return true;
					} catch (error) {
						return false;
					}
				},
				pauseExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'readiness');
						return true;
					} catch (error) {
						return false;
					}
				},
				failExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'readiness');
						return true;
					} catch (error) {
						return false;
					}
				},
				shouldReleaseExclusiveSessionOnExit: () => true,
				fetchBatch: async (type, cursor) => {
					const complete = !resetPending && !!latestReadiness.inventoryComplete && !latestReadiness.hasMore;
					return {
						items: complete ? [] : [{ reset: resetPending }],
						total: Math.max(0, Number(latestReadiness.candidateAttachments || 0)),
						processed: Math.max(0, Number(latestReadiness.scannedAttachments || 0)),
						hasMore: !complete,
						nextCursor: String(latestReadiness.status || cursor || ''),
					};
				},
				getBatchStatePatch: (state, batch) => ({
					total: Math.max(0, Number(batch.total || 0)),
					processed: Math.max(0, Number(batch.processed || state.processed || 0)),
				}),
				processItem: async (type, item, isCancelled, token) => {
					const renewal = await manageMediaLibraryReplacementSession('renew', token, 'readiness');
					if (!renewal.success) {
						throw new Error(renewal.message || __('The Media Library replacement lease was lost.', 'ultracache'));
					}
					const response = await apiRequest('media_library_replacement_readiness_scan', {
						reset: !!(item && item.reset),
						limit: 50,
					});
					resetPending = false;
					latestReadiness = response || {};
					rememberMediaLibraryReplacementResult('readiness', latestReadiness);
					return {
						line: response.message || __('Replacement readiness chunk complete.', 'ultracache'),
						progressIncrement: Math.max(0, Number(response.batchScanned || 0)),
						successIncrement: 0,
						skippedIncrement: 0,
						failedIncrement: 0,
					};
				},
				buildCompletionNotice: () => {
					if (latestReadiness.readyForReplacement) {
						return { type: 'success', text: continueToPrepare
							? __('File readiness complete. Continuing automatically to Prepare.', 'ultracache')
							: __('Replacement readiness complete. Every required target-format file is ready.', 'ultracache') };
					}
					if (continueToPrepare && latestReadiness.inventoryComplete) {
						return { type: 'warning', text: __('Readiness inventory complete. Continuing to Prepare so blocker groups can be classified and reviewed.', 'ultracache') };
					}

					const blockedVariants = Math.max(0,
						Number(latestReadiness.missingVariants || 0)
						+ Number(latestReadiness.staleVariants || 0)
						+ Number(latestReadiness.failedVariants || 0)
						+ Number(latestReadiness.pendingVariants || 0)
					);
					const guidance = blockedVariants > 0
						? __('Please run “Scan Media Library & Repair Status” and rerun “Start / Resume Conversion”.', 'ultracache')
						: '';
					const message = latestReadiness.message || __('Replacement readiness completed with blockers.', 'ultracache');

					return { type: 'warning', text: guidance ? message + ' ' + guidance : message };
				},
				onCompleted: () => { refreshMediaLibraryReplacementStatusAfterWork('readiness', latestReadiness); },
				markProcessComplete: () => {
					setProcess((current) => Object.assign({}, current, { active: false, complete: true, cancellable: false, cancelRequested: false, showWhenInactive: true }));
				},
				getFailureText: () => __('Replacement readiness failed.', 'ultracache'),
				onReleaseFailure: () => pushToast({ type: 'warning', text: __('Replacement readiness finished, but its dashboard lease could not be released immediately.', 'ultracache') }),
				onPaused: () => {
					refreshMediaLibraryReplacementStatusAfterWork('readiness', latestReadiness);
					setProcess((current) => Object.assign({}, current, { active: false, complete: false, cancellable: false, showWhenInactive: true }));
					pushToast({ type: 'success', text: __('Replacement readiness paused. Resume continues from the saved server cursor.', 'ultracache') });
				},
			});
			const outcome = await runner(job, false, mediaLibraryReplacementSessionTokenRef.current || '');
			// The shared runner clears its transient Cancel flag on exit. Carry
			// the actual user outcome to the caller before starting another phase.
			return Object.assign({}, latestReadiness, { userCancelled: !!(outcome && outcome.paused) });
		}

		function isMediaLibraryReplacementPrepareRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.prepareRunnerReady === true);
		}

		function getMediaLibraryReplacementPrepareStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.prepare && typeof mediaLibraryReplacementStatus.prepare === 'object'
				? mediaLibraryReplacementStatus.prepare
				: {};
		}

		async function runMediaLibraryReplacementPrepare(forceRestart = false, readinessOverride = null, readinessJustCompleted = false, prepareOverride = null) {
			if ((!prepareOverride && !isMediaLibraryReplacementPrepareRunnerReady()) || busy || mediaConversionTestBusy || (mediaLibraryReplacementBusy && !prepareOverride)) {
				return;
			}

			const readiness = readinessOverride && typeof readinessOverride === 'object'
				? readinessOverride
				: getMediaLibraryReplacementReadinessStatus();

			let latestPrepare = prepareOverride && typeof prepareOverride === 'object'
				? prepareOverride
				: getMediaLibraryReplacementPrepareStatus();
			let resetPending = !!forceRestart || (latestPrepare.prepareFailed && !latestPrepare.canRetryPrepare) || (!latestPrepare.activeStep && !latestPrepare.prepareComplete && Math.max(0, Number(latestPrepare.processed || 0)) === 0);
			const job = {
				type: 'media_replacement_prepare',
				label: __('Preparing Media Library Replacement', 'ultracache'),
				statisticsAvailable: resetPending || latestPrepare.statisticsAvailable !== false,
				processed: resetPending ? 0 : Math.max(0, Number(latestPrepare.processed || 0)),
				total: resetPending ? 0 : Math.max(0, Number(latestPrepare.total || 0)),
				hasMore: true,
				cursor: String(latestPrepare.activeStep || ''),
				batchSize: 1,
				logs: readinessJustCompleted
					? [
						readiness.readyForReplacement ? __('File readiness completed. Available replacement files were checked.', 'ultracache') : __('Readiness reported file issues. Prepare will record decisions for the actual files.', 'ultracache'),
						resetPending ? __('Continuing automatically with a fresh server-backed Prepare plan.', 'ultracache') : __('Continuing automatically from the saved Prepare phase and cursor.', 'ultracache'),
					]
					: [resetPending ? __('Starting a fresh server-backed Prepare plan.', 'ultracache') : __('Resuming Prepare from its saved server phase and cursor.', 'ultracache')],
				showWhenInactive: true,
			};

			const runner = createJobRunner({
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => { cancelRequestedRef.current = false; },
				setBusy: (value) => {
					setBusy(!!value);
					setMediaLibraryReplacementBusy(!!value);
				},
				updateProcessState,
				persistJobState: () => {},
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media_replacement_prepare',
				beginExclusiveSession: async (state, preferredToken) => {
					const response = await manageMediaLibraryReplacementSession('begin', preferredToken, 'prepare');
					if (!response.success || !response.token) {
						throw new Error(response.message || __('Could not acquire Media Library replacement Prepare ownership.', 'ultracache'));
					}
					return String(response.token);
				},
				endExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('end', token, 'prepare');
						return true;
					} catch (error) {
						return false;
					}
				},
				pauseExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'prepare');
						return true;
					} catch (error) {
						return false;
					}
				},
				failExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'prepare');
						return true;
					} catch (error) {
						return false;
					}
				},
				shouldReleaseExclusiveSessionOnExit: () => true,
				fetchBatch: async (type, cursor) => {
					const complete = !resetPending && !!latestPrepare.prepareComplete && !latestPrepare.hasMore;
					const decisionsRequired = !resetPending && !!latestPrepare.decisionsRequired;
					const stopped = complete || decisionsRequired;
					return {
						items: stopped ? [] : [{ reset: resetPending }],
						statisticsAvailable: latestPrepare.statisticsAvailable !== false,
						total: Math.max(0, Number(latestPrepare.total || 0)),
						processed: Math.max(0, Number(latestPrepare.processed || 0)),
						hasMore: !stopped,
						nextCursor: String(latestPrepare.activeStep || cursor || ''),
					};
				},
				getBatchStatePatch: (state, batch) => ({
					statisticsAvailable: batch.statisticsAvailable !== false,
					total: Math.max(0, Number(batch.total || 0)),
					processed: Math.max(0, Number(batch.processed || state.processed || 0)),
				}),
				processItem: async (type, item, isCancelled, token) => {
					const renewal = await manageMediaLibraryReplacementSession('renew', token, 'prepare');
					if (!renewal.success) {
						throw new Error(renewal.message || __('The Media Library replacement Prepare lease was lost.', 'ultracache'));
					}
                    let response;
                    try {
                        response = await apiRequest('media_library_replacement_prepare', {
                            reset: !!(item && item.reset),
                            sessionToken: String(token || ''),
                            collisionPolicy: 'block',
                            limit: 50,
                        });
                    } catch (error) {
                        response = error && error.data;
                        if (!response || !response.partial || !response.hasMore || response.retryRequired || response.prepareFailed) { throw error; }
                        pushToast({ type: 'error', text: error.message || response.message });
                    }
					resetPending = false;
					latestPrepare = response && typeof response === 'object' ? response : {};
					rememberMediaLibraryReplacementResult('prepare', latestPrepare);
					if (response.statisticsError) { pushToast({ type: 'error', text: __('Prepare work was saved, but statistics could not be read: ', 'ultracache') + response.statisticsError }); }
					return {
						line: response.message || __('Prepare chunk complete.', 'ultracache'),
						progressIncrement: Math.max(0, Number(response.batchProcessed || 0)),
						successIncrement: 0,
						skippedIncrement: 0,
						failedIncrement: 0,
					};
				},
				buildCompletionNotice: () => latestPrepare.prepareComplete
					? { type: 'success', text: __('Prepare complete. Do processes each selected resource.', 'ultracache') }
					: (latestPrepare.decisionsRequired
						? { type: 'warning', text: latestPrepare.message || __('Prepare found blocker decisions that must be resolved.', 'ultracache') }
						: { type: 'warning', text: latestPrepare.message || __('Prepare stopped before completion.', 'ultracache') }),
				onCompleted: () => { refreshMediaLibraryReplacementStatusAfterWork('prepare', latestPrepare); },
				markProcessComplete: () => {
					setProcess((current) => Object.assign({}, current, { active: false, complete: true, cancellable: false, cancelRequested: false, showWhenInactive: !latestPrepare.decisionsRequired }));
				},
				getFailureText: () => __('Media Library replacement Prepare failed.', 'ultracache'),
				onReleaseFailure: () => pushToast({ type: 'warning', text: __('Prepare finished, but its dashboard lease could not be released immediately.', 'ultracache') }),
				onPaused: () => {
					refreshMediaLibraryReplacementStatusAfterWork('prepare', latestPrepare);
					setProcess((current) => Object.assign({}, current, { active: false, complete: false, cancellable: false, showWhenInactive: true }));
					pushToast({ type: 'success', text: __('Prepare paused. Resume continues from the saved server phase and cursor.', 'ultracache') });
				},
			});
			return runner(job, false, mediaLibraryReplacementSessionTokenRef.current || '');
		}

		function getMediaLibraryReplacementPrepareLabel() {
			if (mediaLibraryReplacementBusy && process && ['media_replacement_readiness', 'media_replacement_prepare'].includes(String(process.type || ''))) {
				return __('Preparing Replacement…', 'ultracache');
			}

			if (mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.replacementPolicyChanged && !mediaLibraryReplacementStatus.formatLocked) {
				return __('Rebuild Preparation', 'ultracache');
			}

			const prepare = getMediaLibraryReplacementPrepareStatus();
			if (prepare.canRetryPrepare) {
				return __('Retry Prepare', 'ultracache');
			}
			if (prepare.decisionsRequired) {
				return __('Preparation Decisions Required', 'ultracache');
			}
			if (prepare.prepareComplete) {
				return __('Preparation Complete', 'ultracache');
			}
			if (prepare.prepareFailed) {
				return __('Preparation Failed', 'ultracache');
			}

			const readiness = getMediaLibraryReplacementReadinessStatus();
			if (
				readiness.status === 'scanning'
				|| readiness.status === 'paused'
				|| !!prepare.activeStep
				|| ['registry_scan', 'copy', 'validate', 'metadata_plan', 'database_scan', 'database_match', 'database_preview', 'theme_css_scan', 'theme_css_preview', 'pre_do_validate', 'prepare_complete'].includes(String(prepare.activeStep || ''))
			) {
				return __('Resume Preparation', 'ultracache');
			}
			if (readiness.inventoryComplete && !readiness.readyForReplacement) {
				return __('Continue Preparation', 'ultracache');
			}
			return __('Prepare Replacement', 'ultracache');
		}

		function isMediaLibraryReplacementDoRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.doRunnerReady === true);
		}

		function getMediaLibraryReplacementDoStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.do && typeof mediaLibraryReplacementStatus.do === 'object'
				? mediaLibraryReplacementStatus.do
				: {};
		}

		async function runMediaLibraryReplacementDo(doOverride = null) {
			if ((!doOverride && !isMediaLibraryReplacementDoRunnerReady()) || busy || mediaConversionTestBusy || (mediaLibraryReplacementBusy && !doOverride)) {
				return;
			}

			let latestDo = doOverride && typeof doOverride === 'object'
				? doOverride
				: getMediaLibraryReplacementDoStatus();
			if (latestDo.doFailed) {
				pushToast({ type: 'error', text: latestDo.message || __('Do failed after destructive work started. Resume the current recovery path or use explicit rollback/uninstall.', 'ultracache') });
				return;
			}
			if (latestDo.doComplete) {
				pushToast({ type: 'success', text: __('Do is already complete. Run Verify next.', 'ultracache') });
				return;
			}
			if (!latestDo.doReady) {
				pushToast({ type: 'error', text: latestDo.message || __('Complete Prepare before running Do.', 'ultracache') });
				return;
			}

			const job = {
				type: 'media_replacement_do',
				label: __('Applying Media Library Replacement', 'ultracache'),
				processed: Math.max(0, Number(latestDo.processed || 0)),
				statisticsAvailable: latestDo.metadataStatisticsAvailable !== false && latestDo.databaseStatisticsAvailable !== false && latestDo.themeCssStatisticsAvailable !== false,
				total: Math.max(0, Number(latestDo.total || 0)),
				hasMore: true,
				cursor: String(latestDo.activeStep || ''),
				batchSize: 1,
				logs: [latestDo.activeStep && latestDo.activeStep !== 'prepare_complete'
					? __('Resuming Do from its saved server phase.', 'ultracache')
					: __('Starting the server-backed Do phase.', 'ultracache')],
				showWhenInactive: true,
			};

			const runner = createJobRunner({
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => { cancelRequestedRef.current = false; },
				setBusy: (value) => {
					setBusy(!!value);
					setMediaLibraryReplacementBusy(!!value);
				},
				updateProcessState,
				persistJobState: () => {},
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media_replacement_do',
				beginExclusiveSession: async (state, preferredToken) => {
					const response = await manageMediaLibraryReplacementSession('begin', preferredToken, 'do');
					if (!response.success || !response.token) {
						throw new Error(response.message || __('Could not acquire Media Library replacement Do ownership.', 'ultracache'));
					}
					return String(response.token);
				},
				endExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('end', token, 'do');
						return true;
					} catch (error) {
						return false;
					}
				},
				pauseExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'do');
						return true;
					} catch (error) {
						return false;
					}
				},
				failExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'do');
						await refreshMediaLibraryReplacementWorkflowStatus();
						return true;
					} catch (error) {
						return false;
					}
				},
				shouldReleaseExclusiveSessionOnExit: () => true,
				fetchBatch: async (type, cursor) => {
					if (latestDo.doFailed) {
						throw new Error(latestDo.message || __('Media Library replacement Do failed.', 'ultracache'));
					}
					const complete = !!latestDo.doComplete && !latestDo.hasMore;
					return {
						items: complete ? [] : [{}],
						statisticsAvailable: latestDo.metadataStatisticsAvailable !== false && latestDo.databaseStatisticsAvailable !== false && latestDo.themeCssStatisticsAvailable !== false,
						total: Math.max(0, Number(latestDo.total || 0)),
						processed: Math.max(0, Number(latestDo.processed || 0)),
						hasMore: !complete,
						nextCursor: String(latestDo.activeStep || cursor || ''),
					};
				},
				getBatchStatePatch: (state, batch) => ({
					statisticsAvailable: batch.statisticsAvailable !== false,
					total: Math.max(0, Number(batch.total || 0)),
					processed: Math.max(0, Number(batch.processed || state.processed || 0)),
				}),
				processItem: async (type, item, isCancelled, token) => {
					const renewal = await manageMediaLibraryReplacementSession('renew', token, 'do');
					if (!renewal.success) {
						throw new Error(renewal.message || __('The Media Library replacement Do lease was lost.', 'ultracache'));
					}
					let response;
					try {
						response = await apiRequest('media_library_replacement_do', { sessionToken: String(token || ''), limit: 50 });
					} catch (error) {
						response = error && error.data;
						if (!response || !response.partial || !response.doReady || !response.hasMore || response.doFailed) { throw error; }
						pushToast({ type: 'error', text: error.message || response.message });
					}
					latestDo = response && typeof response === 'object' ? response : {};
					rememberMediaLibraryReplacementResult('do', latestDo);
					return {
						line: response.message || __('Do chunk complete.', 'ultracache'),
						progressIncrement: Math.max(0, Number(response.batchProcessed || 0)),
						successIncrement: 0,
						skippedIncrement: 0,
						failedIncrement: 0,
					};
				},
				buildCompletionNotice: () => latestDo.doComplete
					? { type: 'success', text: latestDo.message || __('Media Library replacement and Flush All completed. Run Verify before deleting original JPG/PNG files.', 'ultracache') }
					: { type: 'warning', text: latestDo.message || __('Do stopped before completion.', 'ultracache') },
				onCompleted: () => { refreshMediaLibraryReplacementStatusAfterWork('do', latestDo); },
				markProcessComplete: () => {
					setProcess((current) => Object.assign({}, current, { active: false, complete: true, cancellable: false, cancelRequested: false, showWhenInactive: true }));
				},
				getFailureText: () => __('Media Library replacement Do failed.', 'ultracache'),
				onReleaseFailure: () => pushToast({ type: 'warning', text: __('Do finished, but its dashboard lease could not be released immediately.', 'ultracache') }),
				onPaused: () => {
					refreshMediaLibraryReplacementStatusAfterWork('do', latestDo);
					setProcess((current) => Object.assign({}, current, { active: false, complete: false, cancellable: false, showWhenInactive: true }));
					pushToast({ type: 'success', text: __('Do paused. Resume continues from the saved metadata, database, or Theme CSS phase.', 'ultracache') });
				},
			});
			return runner(job, false, mediaLibraryReplacementSessionTokenRef.current || '');
		}

		function getMediaLibraryReplacementDoLabel() {
			if (mediaLibraryReplacementBusy && process && String(process.type || '') === 'media_replacement_do') {
				return __('Applying Replacement…', 'ultracache');
			}
			const doStatus = getMediaLibraryReplacementDoStatus();
			if (doStatus.doComplete) {
				return __('Replacement Applied', 'ultracache');
			}
			if (doStatus.doFailed) {
				return __('Replacement Failed', 'ultracache');
			}
			if (['metadata_apply', 'database_apply', 'theme_css_apply'].includes(String(doStatus.activeStep || '')) || doStatus.runStatus === 'paused') {
				return __('Resume Replacement', 'ultracache');
			}
			return __('Apply Replacement', 'ultracache');
		}


		function isMediaLibraryReplacementVerifyRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.verifyRunnerReady === true);
		}

		function getMediaLibraryReplacementVerifyStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.verify && typeof mediaLibraryReplacementStatus.verify === 'object'
				? mediaLibraryReplacementStatus.verify
				: {};
		}

		async function runMediaLibraryReplacementVerify() {
			if (!isMediaLibraryReplacementVerifyRunnerReady() || busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			let latestVerify = getMediaLibraryReplacementVerifyStatus();
			if (!latestVerify.verifyReady && !latestVerify.verifyComplete) {
				pushToast({ type: 'error', text: latestVerify.message || __('Verify is blocked until Do is complete.', 'ultracache') });
				return;
			}

			const retrying = !!latestVerify.verifyFailed || !!latestVerify.verifyComplete;
			// A new click requests real work, even when the previous pass completed.
			let firstChunkPending = true;
			const job = {
				type: 'media_replacement_verify',
				label: __('Verifying Media Library Replacement', 'ultracache'),
				processed: retrying ? 0 : Math.max(0, Number(latestVerify.processed || 0)),
				statisticsAvailable: latestVerify.statisticsAvailable !== false,
				total: Math.max(0, Number(latestVerify.total || 0)),
				hasMore: true,
				cursor: String(latestVerify.activeStep || ''),
				batchSize: 1,
				logs: [retrying
					? __('Retrying Verify from a fresh destination and metadata validation pass.', 'ultracache')
					: (latestVerify.activeStep && latestVerify.activeStep !== 'do_complete'
						? __('Resuming Verify from its saved server phase.', 'ultracache')
						: __('Starting the server-backed Verify phase.', 'ultracache'))],
				showWhenInactive: true,
			};

			const runner = createJobRunner({
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => { cancelRequestedRef.current = false; },
				setBusy: (value) => {
					setBusy(!!value);
					setMediaLibraryReplacementBusy(!!value);
				},
				updateProcessState,
				persistJobState: () => {},
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media_replacement_verify',
				beginExclusiveSession: async (state, preferredToken) => {
					const response = await manageMediaLibraryReplacementSession('begin', preferredToken, 'verify');
					if (!response.success || !response.token) {
						throw new Error(response.message || __('Could not acquire Media Library replacement Verify ownership.', 'ultracache'));
					}
					return String(response.token);
				},
				endExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('end', token, 'verify');
						return true;
					} catch (error) {
						return false;
					}
				},
				pauseExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'verify');
						return true;
					} catch (error) {
						return false;
					}
				},
				failExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'verify');
						await refreshMediaLibraryReplacementWorkflowStatus();
						return true;
					} catch (error) {
						return false;
					}
				},
				shouldReleaseExclusiveSessionOnExit: () => true,
				fetchBatch: async (type, cursor) => {
					const complete = !firstChunkPending && !!latestVerify.verifyComplete && !latestVerify.hasMore;
					return {
						items: complete ? [] : [{}],
						statisticsAvailable: latestVerify.statisticsAvailable !== false,
						total: Math.max(0, Number(latestVerify.total || 0)),
						processed: Math.max(0, Number(latestVerify.processed || 0)),
						hasMore: !complete,
						nextCursor: String(latestVerify.activeStep || cursor || ''),
					};
				},
				getBatchStatePatch: (state, batch) => ({
					statisticsAvailable: batch.statisticsAvailable !== false,
					total: Math.max(0, Number(batch.total || 0)),
					processed: Math.max(0, Number(batch.processed || state.processed || 0)),
				}),
				processItem: async (type, item, isCancelled, token) => {
					const renewal = await manageMediaLibraryReplacementSession('renew', token, 'verify');
					if (!renewal.success) {
						throw new Error(renewal.message || __('The Media Library replacement Verify lease was lost.', 'ultracache'));
					}
					let response = null;
					try {
						response = await apiRequest('media_library_replacement_verify', {
							sessionToken: String(token || ''),
							limit: 50,
						});
					} catch (error) {
						const errorData = error && error.data && typeof error.data === 'object' ? error.data : {};
						if (errorData.partial && errorData.verifyReady && errorData.hasMore && !errorData.verifyFailed) {
							response = errorData;
						} else {
							const blockers = Array.isArray(errorData.blockers)
								? errorData.blockers
								: (Array.isArray(errorData.cleanupBlockers) ? errorData.cleanupBlockers : []);
							if (blockers.length > 0) {
								const blockerText = blockers.map((blocker) => {
									const message = blocker && blocker.message ? String(blocker.message) : __('Verify cleanup blocker.', 'ultracache');
									const count = Math.max(0, Number(blocker && blocker.count ? blocker.count : 0));
									return count > 0 ? (message + ' (' + count + ')') : message;
								}).join(' · ');
								error.message = String(error.message || __('Media Library replacement Verify failed.', 'ultracache')) + ' ' + blockerText;
						}
							throw error;
						}
					}
					latestVerify = response && typeof response === 'object' ? response : {};
					rememberMediaLibraryReplacementResult('verify', latestVerify);
					firstChunkPending = false;
					if (response && response.cleanupPreview) {
						setMediaLibraryReplacementCleanupPreview(response.cleanupPreview);
					}
					return {
						line: response.message || __('Verify chunk complete.', 'ultracache'),
						progressIncrement: Math.max(0, Number(response.batchProcessed || 0)),
						successIncrement: 0,
						skippedIncrement: 0,
						failedIncrement: 0,
					};
				},
				buildCompletionNotice: () => latestVerify.verifyComplete
					? { type: 'success', text: __('Verify complete. Review Cleanup Preview before deleting originals.', 'ultracache') }
					: { type: 'warning', text: latestVerify.message || __('Verify stopped before completion.', 'ultracache') },
				onCompleted: () => { refreshMediaLibraryReplacementStatusAfterWork('verify', latestVerify); },
				markProcessComplete: () => {
					setProcess((current) => Object.assign({}, current, { active: false, complete: true, cancellable: false, cancelRequested: false, showWhenInactive: true }));
				},
				getFailureText: () => __('Media Library replacement Verify failed.', 'ultracache'),
				onReleaseFailure: () => pushToast({ type: 'warning', text: __('Verify finished, but its dashboard lease could not be released immediately.', 'ultracache') }),
				onPaused: () => {
					refreshMediaLibraryReplacementStatusAfterWork('verify', latestVerify);
					setProcess((current) => Object.assign({}, current, { active: false, complete: false, cancellable: false, showWhenInactive: true }));
					pushToast({ type: 'success', text: __('Verify paused. Resume continues from the saved file, metadata, database, Theme CSS, or cleanup phase.', 'ultracache') });
				},
			});
			return runner(job, false, mediaLibraryReplacementSessionTokenRef.current || '');
		}

		function getMediaLibraryReplacementVerifyLabel() {
			if (mediaLibraryReplacementBusy && process && String(process.type || '') === 'media_replacement_verify') {
				return __('Verifying Replacement…', 'ultracache');
			}
			const verifyStatus = getMediaLibraryReplacementVerifyStatus();
			if (verifyStatus.verifyComplete) {
				return __('Verify Again', 'ultracache');
			}
			if (verifyStatus.verifyFailed) {
				return __('Retry Verification', 'ultracache');
			}
			if (['destination_verify', 'metadata_verify', 'database_verify', 'theme_css_verify', 'cleanup_preview'].includes(String(verifyStatus.activeStep || '')) || verifyStatus.runStatus === 'paused') {
				return __('Resume Verification', 'ultracache');
			}
			return __('Verify Replacement', 'ultracache');
		}


		function isMediaLibraryReplacementRollbackRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.rollbackRunnerReady === true);
		}

		function getMediaLibraryReplacementRollbackStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.rollback && typeof mediaLibraryReplacementStatus.rollback === 'object'
				? mediaLibraryReplacementStatus.rollback
				: {};
		}

		async function runMediaLibraryReplacementRollback() {
			if (!isMediaLibraryReplacementRollbackRunnerReady() || busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			let latestRollback = getMediaLibraryReplacementRollbackStatus();
			if (latestRollback.rollbackComplete) {
				pushToast({ type: 'success', text: __('Rollback Replacement is already complete.', 'ultracache') });
				return;
			}
			if (!latestRollback.rollbackAvailable) {
				pushToast({ type: 'error', text: latestRollback.message || __('There are no applied replacement changes available to roll back.', 'ultracache') });
				return;
			}
			// A Retry revisits actual references and metadata, including earlier
			// completed records. Pending summaries are not this attempt's total.
			const initialPending = 0;
			const job = {
				type: 'media_replacement_rollback',
				label: __('Rolling Back Media Library Replacement', 'ultracache'),
				processed: 0,
				total: initialPending,
				hasMore: true,
				cursor: String(latestRollback.activeStep || ''),
				batchSize: 1,
				logs: [latestRollback.rollbackActive
					? __('Resuming Rollback Replacement from its saved server phase.', 'ultracache')
					: __('Starting the server-backed Rollback Replacement.', 'ultracache')],
				showWhenInactive: true,
			};

			const runner = createJobRunner({
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => { cancelRequestedRef.current = false; },
				setBusy: (value) => {
					setBusy(!!value);
					setMediaLibraryReplacementBusy(!!value);
				},
				updateProcessState,
				persistJobState: () => {},
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media_replacement_rollback',
				beginExclusiveSession: async (state, preferredToken) => {
					const response = await manageMediaLibraryReplacementSession('begin', preferredToken, 'rollback');
					if (!response.success || !response.token) {
						throw new Error(response.message || __('Could not acquire Rollback Replacement ownership.', 'ultracache'));
					}
					return String(response.token);
				},
				endExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('end', token, 'rollback');
						return true;
					} catch (error) {
						return false;
					}
				},
				pauseExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'rollback');
						return true;
					} catch (error) {
						return false;
					}
				},
				failExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'rollback');
						await refreshMediaLibraryReplacementWorkflowStatus();
						return true;
					} catch (error) {
						return false;
					}
				},
				shouldReleaseExclusiveSessionOnExit: () => true,
				fetchBatch: async (type, cursor) => {
					const complete = !!latestRollback.rollbackComplete && !latestRollback.hasMore;
					return {
						items: complete ? [] : [{}],
						total: initialPending,
						processed: 0,
						hasMore: !complete,
						nextCursor: String(latestRollback.activeStep || cursor || ''),
					};
				},
				getBatchStatePatch: (state, batch) => ({
					total: Math.max(0, Number(batch.total || initialPending || 0)),
					processed: Math.max(0, Number(batch.processed || 0), Number(state.processed || 0)),
				}),
				processItem: async (type, item, isCancelled, token) => {
					const renewal = await manageMediaLibraryReplacementSession('renew', token, 'rollback');
					if (!renewal.success) {
						throw new Error(renewal.message || __('The Rollback Replacement lease was lost.', 'ultracache'));
					}
					let response;
					try {
						response = await apiRequest('media_library_replacement_rollback', {
							sessionToken: String(token || ''), limit: 50,
						});
					} catch (error) {
						response = error && error.data;
						if (!response || !response.rollbackActive || !response.hasMore) { throw error; }
						if (Array.isArray(response.errors) && response.errors.length) { pushToast({ type: 'error', text: error.message || response.message }); }
					}
					latestRollback = response && typeof response === 'object' ? response : {};
					rememberMediaLibraryReplacementResult('rollback', latestRollback);
					if (Array.isArray(response.warnings)) { response.warnings.forEach((warning) => { if (warning.message) { pushToast({ type: 'error', text: warning.message }); } }); }
					return {
						line: response.message || __('Rollback Replacement chunk complete.', 'ultracache'),
						progressIncrement: Math.max(0, Number(response.batchProcessed || 0)),
						successIncrement: Math.max(0, Number(response.batchRestored || 0)),
						skippedIncrement: 0,
						failedIncrement: Math.max(0, Number(response.batchFailed || 0)),
					};
				},
				buildCompletionNotice: () => latestRollback.rollbackComplete
					? { type: 'success', text: __('Rollback Replacement complete. Restart Replacement Plan before preparing another replacement.', 'ultracache') }
					: { type: 'warning', text: latestRollback.message || __('Rollback Replacement stopped before completion.', 'ultracache') },
				onCompleted: () => { refreshMediaLibraryReplacementStatusAfterWork('rollback', latestRollback); },
				markProcessComplete: () => {
					setProcess((current) => Object.assign({}, current, { active: false, complete: true, cancellable: false, cancelRequested: false, showWhenInactive: true }));
				},
				getFailureText: () => __('Rollback Replacement failed.', 'ultracache'),
				onReleaseFailure: () => pushToast({ type: 'warning', text: __('Rollback Replacement finished, but its dashboard lease could not be released immediately.', 'ultracache') }),
				onPaused: () => {
					refreshMediaLibraryReplacementStatusAfterWork('rollback', latestRollback);
					setProcess((current) => Object.assign({}, current, { active: false, complete: false, cancellable: false, showWhenInactive: true }));
					pushToast({ type: 'success', text: __('Rollback Replacement paused. Resume continues from the saved restore phase.', 'ultracache') });
				},
			});
			return runner(job, false, mediaLibraryReplacementSessionTokenRef.current || '');
		}

		function getMediaLibraryReplacementRollbackLabel() {
			if (mediaLibraryReplacementBusy && process && String(process.type || '') === 'media_replacement_rollback') {
				return __('Rolling Back Replacement…', 'ultracache');
			}
			const rollback = getMediaLibraryReplacementRollbackStatus();
			if (rollback.rollbackComplete) {
				return __('Replacement Rolled Back', 'ultracache');
			}
			if (rollback.rollbackFailed && !rollback.rollbackActive) { return __('Retry Rollback Replacement', 'ultracache'); }
			if (['rollback_database', 'rollback_theme_css', 'rollback_metadata', 'rollback_files', 'rollback_flush'].includes(String(rollback.activeStep || ''))) {
				return __('Resume Rollback Replacement', 'ultracache');
			}
			return __('Rollback Replacement', 'ultracache');
		}


		function isMediaLibraryReplacementDeleteRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.deleteRunnerReady === true);
		}

		function getMediaLibraryReplacementDeleteStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.delete && typeof mediaLibraryReplacementStatus.delete === 'object'
				? mediaLibraryReplacementStatus.delete
				: {};
		}

		async function runMediaLibraryReplacementDelete() {
			if (!isMediaLibraryReplacementDeleteRunnerReady() || busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			let latestDelete = getMediaLibraryReplacementDeleteStatus();
			if (latestDelete.deleteComplete) {
				pushToast({ type: 'success', text: __('Delete Originals is already complete.', 'ultracache') });
				return;
			}
			if (!latestDelete.deleteReady) {
				pushToast({ type: 'error', text: latestDelete.message || __('Delete Originals is blocked until Verify completes cleanly.', 'ultracache') });
				return;
			}

			const startingFresh = String(latestDelete.activeStep || '') === 'verify_complete';
			if (startingFresh && typeof window !== 'undefined' && typeof window.confirm === 'function') {
				const confirmed = window.confirm(__('Delete all verified original JPG/PNG files for this replacement workflow? The copied AVIF/WebP files, switched attachment metadata, verified database references, and verified Theme CSS will remain. Keep an external backup until testing is complete.', 'ultracache'));
				if (!confirmed) {
					return;
				}
				try {
					const confirmation = await apiRequest('media_library_replacement_delete_confirm', {});
					latestDelete = confirmation && typeof confirmation === 'object' ? confirmation : latestDelete;
					if (!confirmation || !confirmation.success) {
						throw new Error(confirmation && confirmation.message ? confirmation.message : __('The server did not confirm the current verified cleanup plan.', 'ultracache'));
					}
				} catch (error) {
					pushToast({ type: 'error', text: error && error.message ? error.message : __('Could not create a fresh Delete Originals confirmation.', 'ultracache') });
					return;
				}
			}

			const retrying = !!latestDelete.deleteFailed;
			const job = {
				type: 'media_replacement_delete',
				label: __('Deleting Verified Original Images', 'ultracache'),
				processed: Math.max(0, Number(latestDelete.processed || 0)),
				statisticsAvailable: latestDelete.statisticsAvailable !== false,
				total: Math.max(0, Number(latestDelete.total || 0)),
				hasMore: true,
				cursor: String(latestDelete.activeStep || ''),
				batchSize: 1,
				logs: [retrying
					? __('Retrying failed cleanup rows after revalidating each original and replacement file.', 'ultracache')
					: (latestDelete.activeStep === 'delete_originals'
						? __('Resuming Delete Originals from the remaining server rows.', 'ultracache')
						: __('Starting the server-backed Delete Originals phase.', 'ultracache'))],
				showWhenInactive: true,
			};

			const runner = createJobRunner({
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => { cancelRequestedRef.current = false; },
				setBusy: (value) => {
					setBusy(!!value);
					setMediaLibraryReplacementBusy(!!value);
				},
				updateProcessState,
				persistJobState: () => {},
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media_replacement_delete',
				beginExclusiveSession: async (state, preferredToken) => {
					const response = await manageMediaLibraryReplacementSession('begin', preferredToken, 'delete');
					if (!response.success || !response.token) {
						throw new Error(response.message || __('Could not acquire Delete Originals ownership.', 'ultracache'));
					}
					return String(response.token);
				},
				endExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('end', token, 'delete');
						return true;
					} catch (error) {
						return false;
					}
				},
				pauseExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'delete');
						return true;
					} catch (error) {
						return false;
					}
				},
				failExclusiveSession: async (state, token) => {
					try {
						await manageMediaLibraryReplacementSession('pause', token, 'delete');
						await refreshMediaLibraryReplacementWorkflowStatus();
						return true;
					} catch (error) {
						return false;
					}
				},
				shouldReleaseExclusiveSessionOnExit: () => true,
				fetchBatch: async (type, cursor) => {
					if (latestDelete.deleteFailed && !latestDelete.deleteReady) {
						throw new Error(latestDelete.message || __('Delete Originals failed.', 'ultracache'));
					}
					const complete = !!latestDelete.deleteComplete && !latestDelete.hasMore;
					return {
						items: complete ? [] : [{}],
						statisticsAvailable: latestDelete.statisticsAvailable !== false,
						total: Math.max(0, Number(latestDelete.total || 0)),
						processed: Math.max(0, Number(latestDelete.processed || 0)),
						hasMore: !complete,
						nextCursor: String(latestDelete.activeStep || cursor || ''),
					};
				},
				getBatchStatePatch: (state, batch) => ({
					statisticsAvailable: batch.statisticsAvailable !== false,
					total: Math.max(0, Number(batch.total || 0)),
					processed: Math.max(0, Number(batch.processed || state.processed || 0)),
				}),
				processItem: async (type, item, isCancelled, token) => {
					const renewal = await manageMediaLibraryReplacementSession('renew', token, 'delete');
					if (!renewal.success) {
						throw new Error(renewal.message || __('The Delete Originals lease was lost.', 'ultracache'));
					}
					let response;
					try {
						response = await apiRequest('media_library_replacement_delete', {
							sessionToken: String(token || ''),
							limit: 50,
						});
					} catch (error) {
						response = error && error.data;
						if (!response || !response.deleteActive || !response.hasMore || !(Number(response.batchProcessed) > 0)) {
							throw error;
						}
						if (Array.isArray(response.errors) && response.errors.length) {
							pushToast({ type: 'error', text: error.message || response.message });
						}
					}
					latestDelete = response && typeof response === 'object' ? response : {};
					rememberMediaLibraryReplacementResult('delete', latestDelete);
					return {
						line: response.message || __('Delete Originals chunk complete.', 'ultracache'),
						progressIncrement: Math.max(0, Number(response.batchProcessed || 0)),
						successIncrement: Math.max(0, Number(response.batchDeleted || 0)),
						skippedIncrement: Math.max(0, Number(response.batchAlreadyMissing || 0)),
						failedIncrement: Math.max(0, Number(response.batchFailed || 0)),
					};
				},
				buildCompletionNotice: () => latestDelete.deleteComplete
					? { type: 'success', text: __('Delete Originals complete. Review the site and retain your external backup until testing is finished.', 'ultracache') }
					: { type: 'warning', text: latestDelete.message || __('Delete Originals stopped before completion.', 'ultracache') },
				onCompleted: () => { refreshMediaLibraryReplacementStatusAfterWork('delete', latestDelete); },
				markProcessComplete: () => {
					setProcess((current) => Object.assign({}, current, { active: false, complete: true, cancellable: false, cancelRequested: false, showWhenInactive: true }));
				},
				getFailureText: () => __('Delete Originals failed.', 'ultracache'),
				onReleaseFailure: () => pushToast({ type: 'warning', text: __('Delete Originals finished, but its dashboard lease could not be released immediately.', 'ultracache') }),
				onPaused: () => {
					refreshMediaLibraryReplacementStatusAfterWork('delete', latestDelete);
					setProcess((current) => Object.assign({}, current, { active: false, complete: false, cancellable: false, showWhenInactive: true }));
					pushToast({ type: 'success', text: __('Delete Originals paused. Resume continues from the remaining verified server rows.', 'ultracache') });
				},
			});
			return runner(job, false, mediaLibraryReplacementSessionTokenRef.current || '');
		}

		function getMediaLibraryReplacementDeleteLabel() {
			if (mediaLibraryReplacementBusy && process && String(process.type || '') === 'media_replacement_delete') {
				return __('Deleting Original Files…', 'ultracache');
			}
			const deleteStatus = getMediaLibraryReplacementDeleteStatus();
			if (deleteStatus.deleteComplete) {
				return __('Original Files Deleted', 'ultracache');
			}
			if (deleteStatus.deleteFailed) {
				return __('Retry Original File Deletion', 'ultracache');
			}
			if (deleteStatus.activeStep === 'delete_originals' || deleteStatus.runStatus === 'paused') {
				return __('Resume Original File Deletion', 'ultracache');
			}
			return __('Delete Original Files', 'ultracache');
		}

		function isMediaLibraryReplacementRunnerReady() {
			return !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.runnerReady === true);
		}

		function getMediaLibraryReplacementRecoveryStatus() {
			return mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.recovery && typeof mediaLibraryReplacementStatus.recovery === 'object'
				? mediaLibraryReplacementStatus.recovery
				: {};
		}

		function isMediaLibraryReplacementOwnedByAnotherDashboard() {
			const recovery = getMediaLibraryReplacementRecoveryStatus();
			return !!recovery.activeElsewhere && !mediaLibraryReplacementSessionTokenRef.current;
		}

		function closeMediaLibraryReplacementWarning() {
			setMediaLibraryReplacementWarningAction('');
			setMediaLibraryReplacementWarningConfirmation('');
		}

		function openMediaLibraryReplacementWarning(action) {
			setMediaLibraryReplacementWarningConfirmation('');
			setMediaLibraryReplacementWarningAction(String(action || 'prepare'));
		}

		function shouldConfirmMediaLibraryReplacementPrepare() {
			const prepare = getMediaLibraryReplacementPrepareStatus();
			return (!prepare.activeStep && !prepare.prepareComplete) || (!!prepare.prepareFailed && !prepare.canRetryPrepare);
		}

		async function confirmMediaLibraryReplacementWarning() {
			if (String(mediaLibraryReplacementWarningConfirmation || '').trim() !== 'ok') {
				return;
			}

			const action = String(mediaLibraryReplacementWarningAction || '');
			closeMediaLibraryReplacementWarning();
			if (action === 'restart') {
				return restartMediaLibraryReplacementWorkflow(true);
			}
			return prepareMediaLibraryReplacementWorkflow(false, true);
		}

		async function restartMediaLibraryReplacementWorkflow(confirmationGranted = false) {
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			const recovery = getMediaLibraryReplacementRecoveryStatus();
			if (!recovery.canRestart) {
				pushToast({ type: 'error', text: recovery.restartBlockedReason || __('The current replacement plan cannot be restarted.', 'ultracache') });
				return;
			}
			if (confirmationGranted !== true) {
				openMediaLibraryReplacementWarning('restart');
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				const response = await apiRequest('media_library_replacement_restart', {});
				mediaLibraryReplacementSessionTokenRef.current = persistMediaLibraryReplacementSessionToken('');
				setMediaLibraryReplacementPreview(null);
				setMediaLibraryReplacementPreviewOpen(false);
				setMediaLibraryReplacementDbPreview(null);
				setMediaLibraryReplacementDbPreviewOpen(false);
				setMediaLibraryReplacementBlockersModal({
					open: false,
					loading: false,
					payload: null,
					error: '',
				});
				setMediaLibraryReplacementBlockerDecisions({});
				setMediaLibraryReplacementCleanupPreview(null);
				setMediaLibraryReplacementCleanupPreviewOpen(false);
				setMediaLibraryReplacementStatus(response || null);
				refreshMediaLibraryReplacementStatusAfterWork('restart', response);
				pushToast({ type: 'success', text: response && response.message ? response.message : __('The replacement plan was cleared.', 'ultracache') });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('The replacement plan could not be restarted.', 'ultracache') });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		async function recoverMediaLibraryReplacementWorkflow(mode) {
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			const recoveryMode = String(mode || 'continue') === 'restart_database' ? 'restart_database' : 'continue';
			setMediaLibraryReplacementBusy(true);
			let response = null;
			try {
				response = await apiRequest('media_library_replacement_recover', { mode: recoveryMode });
				if (response && response.success && response.do) {
					refreshMediaLibraryReplacementStatusAfterWork('do', response.do);
				}
				pushToast({
					type: response && response.success ? (response.warning ? 'warning' : 'success') : 'error',
					text: response && response.message ? response.message : __('Media Library replacement recovery is ready.', 'ultracache'),
				});
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('Media Library replacement recovery failed.', 'ultracache') });
				return;
			} finally {
				setMediaLibraryReplacementBusy(false);
			}

			if (!response || !response.success) {
				return;
			}

			if (String(response.nextStage || '') === 'prepare') {
				await runMediaLibraryReplacementPrepare(
					false,
					response.readiness && typeof response.readiness === 'object' ? response.readiness : getMediaLibraryReplacementReadinessStatus(),
					false,
					response.prepare && typeof response.prepare === 'object' ? response.prepare : null
				);
				const preparedWorkflow = await refreshMediaLibraryReplacementWorkflowStatus();
				if (preparedWorkflow && preparedWorkflow.prepare && preparedWorkflow.prepare.prepareComplete) {
					return runMediaLibraryReplacementDo(
						preparedWorkflow.do && typeof preparedWorkflow.do === 'object' ? preparedWorkflow.do : null
					);
				}
				return;
			}

			return runMediaLibraryReplacementDo(
				response.do && typeof response.do === 'object' ? response.do : null
			);
		}


		function getMediaLibraryReplacementRunnerUnavailableMessage() {
			return __('The Media Library replacement runner is unavailable. Refresh the dashboard to load the current plugin state.', 'ultracache');
		}

		function showMediaLibraryReplacementRunnerUnavailable() {
			pushToast({ type: 'error', text: getMediaLibraryReplacementRunnerUnavailableMessage() });
		}

		function getMediaLibraryReplacementWorkflowButtonState(step, deleteReason = '') {
			const stage = getMediaLibraryReplacementWorkflowStage();
			const prepareStatus = getMediaLibraryReplacementPrepareStatus();
			const isCurrent = stage === step;
			let reason = '';
			if (isMediaLibraryReplacementOwnedByAnotherDashboard()) {
				const recovery = getMediaLibraryReplacementRecoveryStatus();
				reason = recovery.leaseExpiresAt
					? __('This replacement workflow is running in another dashboard. It can be resumed here after that lease is paused or expires.', 'ultracache')
					: __('This replacement workflow is running in another dashboard.', 'ultracache');
			} else if (step === 'prepare' && isMediaLibraryReplacementReadinessRunnerReady() && isMediaLibraryReplacementPrepareRunnerReady()) {
				const replacementPolicyChanged = !!(mediaLibraryReplacementStatus && mediaLibraryReplacementStatus.replacementPolicyChanged && !mediaLibraryReplacementStatus.formatLocked);
				if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
					reason = __('Media Library replacement is busy.', 'ultracache');
				} else if (replacementPolicyChanged) {
					reason = '';
				} else if (prepareStatus.prepareFailed && !prepareStatus.canRetryPrepare) {
					reason = __('Preparation failed. Open Advanced / Recovery and click “Restart Replacement Plan”, then run “Prepare Replacement” again.', 'ultracache');
				} else if (prepareStatus.decisionsRequired) {
					reason = prepareStatus.message || __('Open Decide Blockers and resolve every blocker group to finalize Prepare.', 'ultracache');
				} else if (prepareStatus.prepareComplete) {
					reason = __('Prepare is complete for the current workflow.', 'ultracache');
				} else if (!isCurrent) {
					reason = getMediaLibraryReplacementStepInactiveReason(step, stage);
				}
			} else if (step === 'do' && isMediaLibraryReplacementDoRunnerReady()) {
				const doStatus = getMediaLibraryReplacementDoStatus();
				if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
					reason = __('Media Library replacement is busy.', 'ultracache');
				} else if (doStatus.doFailed) {
					reason = doStatus.message || __('Do failed after destructive work started. Resume the current recovery path or use explicit rollback/uninstall.', 'ultracache');
				} else if (!isCurrent) {
					reason = getMediaLibraryReplacementStepInactiveReason(step, stage);
				} else if (!doStatus.doReady && !doStatus.doComplete) {
					reason = doStatus.message || __('Complete Prepare before running Do.', 'ultracache');
				}
			} else if (step === 'verify' && isMediaLibraryReplacementVerifyRunnerReady()) {
				const verifyStatus = getMediaLibraryReplacementVerifyStatus();
				if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
					reason = __('Media Library replacement is busy.', 'ultracache');
				} else if (!isCurrent && !verifyStatus.verifyComplete) {
					reason = getMediaLibraryReplacementStepInactiveReason(step, stage);
				} else if (!verifyStatus.verifyReady && !verifyStatus.verifyComplete) {
					reason = verifyStatus.message || __('Verify is blocked until Do is complete.', 'ultracache');
				}
			} else if (!isMediaLibraryReplacementRunnerReady()) {
				reason = getMediaLibraryReplacementRunnerUnavailableMessage();
			} else if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				reason = __('Media Library replacement is busy.', 'ultracache');
			} else if (step === 'delete' && isCurrent && deleteReason) {
				reason = deleteReason;
			} else if (!isCurrent) {
				reason = getMediaLibraryReplacementStepInactiveReason(step, stage);
			}
			return {
				stage,
				current: isCurrent,
				disabled: !!reason,
				reason,
				restartOnClick: false,
			};
		}

		function getMediaLibraryReplacementWorkflowButtonClass(state) {
			const baseClass = 'uc-btn w-full text-white py-3 font-bold';
			return baseClass + (state && state.disabled && !state.current ? ' opacity-50 cursor-not-allowed grayscale' : '');
		}




		function getMediaLibraryReplacementDeleteDisabledReason() {
			const rollbackStatus = getMediaLibraryReplacementRollbackStatus();
			if (rollbackStatus.rollbackComplete) {
				return __('Rollback Replacement is complete. Restart Replacement Plan before deleting original files.', 'ultracache');
			}
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return __('Media Library replacement is busy.', 'ultracache');
			}
			if (!isMediaLibraryReplacementDeleteRunnerReady()) {
				return __('The resumable Delete Originals runner is not available.', 'ultracache');
			}

			const deleteStatus = getMediaLibraryReplacementDeleteStatus();
			if (deleteStatus.deleteComplete) {
				return __('Delete Originals is complete for this workflow.', 'ultracache');
			}
			if (!deleteStatus.deleteReady) {
				return deleteStatus.message || __('Run Verify first. Delete Originals unlocks only after verification and cleanup readiness are clean.', 'ultracache');
			}
			return '';
		}

		async function prepareMediaLibraryReplacementWorkflow(forceRestart = false, confirmationGranted = false) {
			if (!confirmationGranted && (forceRestart || shouldConfirmMediaLibraryReplacementPrepare())) {
				openMediaLibraryReplacementWarning('prepare');
				return;
			}

			let readiness = getMediaLibraryReplacementReadinessStatus();
			let readinessJustCompleted = false;

			if (!readiness.inventoryComplete || forceRestart || !getMediaLibraryReplacementPrepareStatus().activeStep) {
				// Keep target generation, but its inventory is not approval for Prepare.
				try {
					const readinessResult = await runMediaLibraryReplacementReadiness(!!forceRestart, true);
					if (readinessResult && readinessResult.userCancelled) return;
					if (readinessResult && typeof readinessResult === 'object') { readiness = readinessResult; }
				}
				catch (error) {
					reportNonFatalAdminError('media-replacement.readiness', error, { severity: 'error' });
					pushToast({ type: 'error', text: error && error.message ? error.message : __('Replacement readiness failed.', 'ultracache') });
				}
				if (cancelRequestedRef.current) return;
				readinessJustCompleted = !!readiness.inventoryComplete;
			}

			if (cancelRequestedRef.current) return;

			return runMediaLibraryReplacementPrepare(!!forceRestart, readiness, readinessJustCompleted);
		}

		async function doMediaLibraryReplacementWorkflow() {
			return runMediaLibraryReplacementDo();
		}

		async function verifyMediaLibraryReplacementWorkflow() {
			return runMediaLibraryReplacementVerify();
		}

		async function deleteMediaLibraryReplacementOriginalsWorkflow() {
			return runMediaLibraryReplacementDelete();
		}

		async function prepareMediaLibraryReplacementFoundation(forceRestart = false) {
			return prepareMediaLibraryReplacementWorkflow(!!forceRestart);
		}

		async function openMediaLibraryReplacementPreviewModal() {
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				const response = await loadMediaLibraryReplacementPreviewPage(0);
				setMediaLibraryReplacementPreview(response || null);
				setMediaLibraryReplacementPreviewOpen(true);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media Library replacement preview could not be loaded.' });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		async function changeMediaLibraryReplacementPreviewPage(offset) {
			if (mediaLibraryReplacementBusy) {
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				await loadMediaLibraryReplacementPreviewPage(offset);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media Library replacement preview page could not be loaded.' });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}




		async function loadMediaLibraryReplacementDbPreviewPage(offset = 0) {
			const response = await apiRequest('media_library_replacement_db_preview', {
				cacheBust: getMediaConversionTestCacheBust(),
				limit: 200,
				offset: Math.max(0, Number(offset || 0)),
			});
			setMediaLibraryReplacementDbPreview(response || null);
			return response;
		}

		async function openMediaLibraryReplacementDbPreviewModal() {
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) {
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				const response = await loadMediaLibraryReplacementDbPreviewPage(0);
				setMediaLibraryReplacementDbPreview(response || null);
				setMediaLibraryReplacementDbPreviewOpen(true);
				pushToast({
					type: response && response.success && !response.blocked ? 'success' : 'error',
					text: response && response.message ? response.message : __('Media Library replacement database preview loaded.', 'ultracache'),
				});
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media Library replacement database preview could not be loaded.' });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		async function changeMediaLibraryReplacementDbPreviewPage(offset) {
			if (mediaLibraryReplacementBusy) {
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				await loadMediaLibraryReplacementDbPreviewPage(offset);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media Library replacement database preview page could not be loaded.' });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		function getMediaLibraryReplacementBlockerDecisionsFromResponse(response) {
			const decisions = {};
			(response && Array.isArray(response.groups) ? response.groups : []).forEach((group) => {
				if (group && group.code && group.decision) {
					decisions[String(group.code)] = String(group.decision);
				}
			});
			(response && Array.isArray(response.items) ? response.items : []).forEach((item) => {
				// An older saved value has unknown scope. Display it from the page
				// data, but only submit it if the user actually changes that file.
				if (item && item.id && item.decision && item.decisionOrigin !== 'legacy') {
					decisions['item:' + String(item.id)] = String(item.decision);
				}
			});
			return decisions;
		}

		function assertMediaLibraryReplacementBlockersResponse(response) {
			if (!response || response.success !== true) {
				throw new Error(response && response.message ? String(response.message) : __('Blocker decisions could not be loaded.', 'ultracache'));
			}
			if (!Array.isArray(response.groups) || !Array.isArray(response.items)) {
				throw new Error(__('The blocker response is incomplete.', 'ultracache'));
			}
			return response;
		}

		async function fetchMediaLibraryReplacementBlockersPage(offset = 0, blockerCode = '') {
			return apiRequest('media_library_replacement_blockers', {
				cacheBust: getMediaConversionTestCacheBust(),
				blockerCode: blockerCode || '',
				limit: 100,
				offset: Math.max(0, Number(offset || 0)),
			});
		}

		async function loadMediaLibraryReplacementBlockersPage(offset = 0, blockerCode = '', resetDecisions = false, openWhenLoaded = false) {
			const response = await fetchMediaLibraryReplacementBlockersPage(offset, blockerCode);
			assertMediaLibraryReplacementBlockersResponse(response);
			if (response.statisticsError) { pushToast({ type: 'error', text: __('Blocker choices loaded, but statistics could not be read: ', 'ultracache') + response.statisticsError }); }
			const decisions = getMediaLibraryReplacementBlockerDecisionsFromResponse(response);
			if (resetDecisions) {
				setMediaLibraryReplacementBlockerDecisions(decisions);
			} else {
				setMediaLibraryReplacementBlockerDecisions((current) => Object.assign({}, decisions, current || {}));
			}
			setMediaLibraryReplacementBlockersModal((current) => {
				const currentState = current && typeof current === 'object' ? current : {};
				return {
					open: openWhenLoaded ? true : !!currentState.open,
					loading: false,
					payload: response,
					error: '',
				};
			});
			return response;
		}

		async function openMediaLibraryReplacementBlockersModal() {
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy) return;
			setMediaLibraryReplacementBusy(true);
			setMediaLibraryReplacementBlockersModal({
				open: false,
				loading: true,
				payload: null,
				error: '',
			});
			try {
				await loadMediaLibraryReplacementBlockersPage(0, '', true, true);
			} catch (error) {
				const message = error && error.message ? error.message : __('Blocker decisions could not be loaded.', 'ultracache');
				setMediaLibraryReplacementBlockersModal({
					open: false,
					loading: false,
					payload: null,
					error: message,
				});
				pushToast({ type: 'error', text: message });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		async function changeMediaLibraryReplacementBlockersPage(offset, blockerCode = '') {
			if (mediaLibraryReplacementBusy) return;
			setMediaLibraryReplacementBusy(true);
			try {
				await loadMediaLibraryReplacementBlockersPage(offset, blockerCode, false, true);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('Blocker page could not be loaded.', 'ultracache') });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		async function saveMediaLibraryReplacementBlockerDecisions() {
			const preview = mediaLibraryReplacementBlockers && typeof mediaLibraryReplacementBlockers === 'object' ? mediaLibraryReplacementBlockers : {};
			const groups = Array.isArray(preview.groups) ? preview.groups : [];
			const decisionState = mediaLibraryReplacementBlockerDecisions || {};
			const decisions = groups.map((group) => ({ blockerCode: String(group.code || ''), decision: String(decisionState[String(group.code || '')] || '') }));
			const itemDecisions = Object.keys(decisionState).filter((key) => key.indexOf('item:') === 0).map((key) => ({
				itemId: Math.max(0, Number(key.slice(5) || 0)),
				decision: String(decisionState[key] || ''),
			})).filter((entry) => entry.itemId > 0);
			const legacyResolutions = groups.map((group) => ({
				blockerCode: String(group.code || ''),
				resolution: String(decisionState['legacy:' + String(group.code || '')] || ''),
			})).filter((entry) => entry.resolution);
			if (decisions.some((entry) => !entry.blockerCode || !entry.decision)) {
				pushToast({ type: 'error', text: __('Choose a group decision for every blocker group. Individual file decisions can then override the group policy.', 'ultracache') }); return;
			}
			setMediaLibraryReplacementBusy(true);
			try {
				const response = await apiRequest('media_library_replacement_blocker_decisions', { decisions, itemDecisions, legacyResolutions });
				setMediaLibraryReplacementBlockersOpen(false);
				if (response.prepare) { rememberMediaLibraryReplacementResult('prepare', response.prepare); }
				if (response.statisticsError) { pushToast({ type: 'error', text: __('Blocker decisions were saved, but statistics could not be read: ', 'ultracache') + response.statisticsError }); }
				pushToast({ type: 'success', text: response.message || __('Blocker decisions saved.', 'ultracache') });
				if (response && response.resumePrepare) {
					const prepareOverride = response.prepare;
					setMediaLibraryReplacementBusy(false);
					return runMediaLibraryReplacementPrepare(false, getMediaLibraryReplacementReadinessStatus(), false, prepareOverride);
				}
				refreshMediaLibraryReplacementStatusAfterWork('prepare', response.prepare);
			} catch (error) { pushToast({ type: 'error', text: error && error.message ? error.message : __('Blocker decisions could not be saved.', 'ultracache') }); }
			finally { setMediaLibraryReplacementBusy(false); }
		}

		async function loadMediaLibraryReplacementCleanupPreviewPage(offset = 0) {
			const response = await apiRequest('media_library_replacement_cleanup_preview', {
				cacheBust: getMediaConversionTestCacheBust(),
				limit: 200,
				offset: Math.max(0, Number(offset || 0)),
			});
			setMediaLibraryReplacementCleanupPreview(response || null);
			return response;
		}

		async function openMediaLibraryReplacementCleanupPreviewModal() {
			if (busy || mediaConversionTestBusy || mediaLibraryReplacementBusy || !isMediaLibraryReplacementRunnerReady()) {
				showMediaLibraryReplacementRunnerUnavailable();
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				await loadMediaLibraryReplacementCleanupPreviewPage(0);
				setMediaLibraryReplacementCleanupPreviewOpen(true);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('Media Library replacement cleanup preview could not be loaded.', 'ultracache') });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}


		async function changeMediaLibraryReplacementCleanupPreviewPage(offset) {
			if (mediaLibraryReplacementBusy) {
				return;
			}

			setMediaLibraryReplacementBusy(true);
			try {
				await loadMediaLibraryReplacementCleanupPreviewPage(offset);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Media Library replacement cleanup preview page could not be loaded.' });
			} finally {
				setMediaLibraryReplacementBusy(false);
			}
		}

		function closeMediaLibraryReplacementCleanupPreviewModal() {
			setMediaLibraryReplacementCleanupPreviewOpen(false);
		}













		return {
			refreshMediaLibraryReplacementWorkflowStatus,
			loadMediaLibraryReplacementPreviewPage,
			canRefreshMediaLibraryReplacementMappingPreview,
			canRefreshMediaLibraryReplacementDatabasePreview,
			getMediaLibraryReplacementNextActionKey,
			getMediaLibraryReplacementActionClass,
			getMediaLibraryReplacementWorkflowStage,
			getMediaLibraryReplacementStepInactiveReason,
			isMediaLibraryReplacementReadinessRunnerReady,
			getMediaLibraryReplacementReadinessStatus,
			manageMediaLibraryReplacementSession,
			runMediaLibraryReplacementReadiness,
			isMediaLibraryReplacementPrepareRunnerReady,
			getMediaLibraryReplacementPrepareStatus,
			runMediaLibraryReplacementPrepare,
			getMediaLibraryReplacementPrepareLabel,
			isMediaLibraryReplacementDoRunnerReady,
			getMediaLibraryReplacementDoStatus,
			runMediaLibraryReplacementDo,
			getMediaLibraryReplacementDoLabel,
			isMediaLibraryReplacementVerifyRunnerReady,
			getMediaLibraryReplacementVerifyStatus,
			runMediaLibraryReplacementVerify,
			getMediaLibraryReplacementVerifyLabel,
			isMediaLibraryReplacementRollbackRunnerReady,
			getMediaLibraryReplacementRollbackStatus,
			runMediaLibraryReplacementRollback,
			getMediaLibraryReplacementRollbackLabel,
			isMediaLibraryReplacementDeleteRunnerReady,
			getMediaLibraryReplacementDeleteStatus,
			runMediaLibraryReplacementDelete,
			getMediaLibraryReplacementDeleteLabel,
			isMediaLibraryReplacementRunnerReady,
			getMediaLibraryReplacementRecoveryStatus,
			isMediaLibraryReplacementOwnedByAnotherDashboard,
			restartMediaLibraryReplacementWorkflow,
			recoverMediaLibraryReplacementWorkflow,
			closeMediaLibraryReplacementWarning,
			confirmMediaLibraryReplacementWarning,
			getMediaLibraryReplacementRunnerUnavailableMessage,
			showMediaLibraryReplacementRunnerUnavailable,
			getMediaLibraryReplacementWorkflowButtonState,
			getMediaLibraryReplacementWorkflowButtonClass,
			getMediaLibraryReplacementDeleteDisabledReason,
			prepareMediaLibraryReplacementWorkflow,
			doMediaLibraryReplacementWorkflow,
			verifyMediaLibraryReplacementWorkflow,
			deleteMediaLibraryReplacementOriginalsWorkflow,
			prepareMediaLibraryReplacementFoundation,
			openMediaLibraryReplacementPreviewModal,
			changeMediaLibraryReplacementPreviewPage,
			loadMediaLibraryReplacementDbPreviewPage,
			openMediaLibraryReplacementDbPreviewModal,
			changeMediaLibraryReplacementDbPreviewPage,
			loadMediaLibraryReplacementBlockersPage,
			openMediaLibraryReplacementBlockersModal,
			changeMediaLibraryReplacementBlockersPage,
			saveMediaLibraryReplacementBlockerDecisions,
			loadMediaLibraryReplacementCleanupPreviewPage,
			openMediaLibraryReplacementCleanupPreviewModal,
			changeMediaLibraryReplacementCleanupPreviewPage,
			closeMediaLibraryReplacementCleanupPreviewModal,
		};
	}

	admin.define('mediaReplacement', {
		useMediaReplacementState,
		useMediaReplacementWorkflow,
	});
})(window);
