/* UltraCache Admin - Dashboard application */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before dashboard-application.js.');
	}

	function bootstrap() {
	const adminModules = window.UltraCacheAdmin;
	const core = adminModules && typeof adminModules.get === 'function' ? adminModules.get('core') : null;
	const api = adminModules && typeof adminModules.get === 'function' ? adminModules.get('api') : null;
	const settingsModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('settings') : null;
	const dashboardSettingsActionsModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('dashboardSettingsActions') : null;
	const dashboardSectionsModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('dashboardSections') : null;
	const dashboardDiagnosticsUiModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('dashboardDiagnosticsUi') : null;
	const help = adminModules && typeof adminModules.get === 'function' ? adminModules.get('help') : null;
	const ui = adminModules && typeof adminModules.get === 'function' ? adminModules.get('ui') : null;
	const themeModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('theme') : null;
	const diagnosticsModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('diagnostics') : null;
	const jobsModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('jobs') : null;
	const warmupModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('warmup') : null;
	const mediaModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('media') : null;
	const mediaReplacementModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('mediaReplacement') : null;
	const mediaReplacementUiModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('mediaReplacementUi') : null;
	const cacheModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('cache') : null;
	const criticalCssModule = adminModules.get('criticalCss');
	const { ErrorHistoryCard } = adminModules.get('errorHistory');
	const lifecycleModule = adminModules && typeof adminModules.get === 'function' ? adminModules.get('lifecycle') : null;
	if (!core || !api || !settingsModule || !dashboardSettingsActionsModule || !dashboardSectionsModule || !dashboardDiagnosticsUiModule || !help || !ui || !themeModule || !diagnosticsModule || !jobsModule || !warmupModule || !mediaModule || !mediaReplacementModule || !mediaReplacementUiModule || !cacheModule || !lifecycleModule || !criticalCssModule) {
		throw new Error('UltraCache admin core/api/settings/dashboard-settings-actions/dashboard-sections/dashboard-diagnostics-ui/help/ui/theme/diagnostics/jobs/warmup/media/media-replacement/media-replacement-ui/cache/lifecycle modules were not loaded.');
	}
	const {
		h,
		useState,
		useEffect,
		useRef,
		__,
		normalizePublicPath,
		joinPublicPath,
		classNames,
		isMobileViewport,
		formatNumber,
		formatCount,
		formatFileCount,
		formatDurationSeconds,
		formatEventTime,
		formatPercent,
		formatLooseTime,
		formatBytes,
		sleep,
		ignoreExpectedAdminFailure,
		reportNonFatalAdminError,
		refreshAfterCompletedWork,
	} = core;
	const { configure: configureApi, apiRequest } = api;
	const {
		configure: configureSettingsModule,
		CRITICAL_SETTING_KEYS,
		OPTIMAL_SETTINGS_RECIPE,
		getOptimalSettingsPatch,
		splitOptimalObjectCachePatch,
		splitOptimalCompressionPatch,
		normalizeJavascriptStrategy,
		getJavascriptStrategyValue,
		getJavascriptStrategyPatch,
		getJavascriptStrategyDescription,
		getFragmentDeliveryDescription,
		getWooCommerceCartFragmentsBehaviorValue,
		getWooCommerceCartFragmentsBehaviorPatch,
		getHtmlCompressionDeliveryValue,
		getHtmlCompressionDeliveryPatch,
		getHtmlCompressionDeliveryDescription,
		normalizeLineListItems,
		buildSettingsExportPayload,
		getTransferableSettingsFromImport,
		triggerFileDownload,
		mergeUniqueSettingLines,
		normalizeSettingListLines,
		removeOverlappingSettingLines,
	} = settingsModule;
	const { createDashboardSettingsActions } = dashboardSettingsActionsModule;
	const { createDashboardSections } = dashboardSectionsModule;
	const { createDashboardDiagnosticsUi } = dashboardDiagnosticsUiModule;
	const { renderLabelWithHelp, getOptionHelpText } = help;
	const {
		configure: configureUi,
		ToastViewport,
		SupportInlineCard,
		SupportModal,
		VersionHelpModal,
		Card,
		SettingsAccordionCard,
		Button,
		ToggleRow,
		SaveableTextAreaField,
		NumberRow,
        CommittedNumberInput,
		TextField,
		SelectField,
		CustomSelect,
		MultiSelectField,
		DetailRow,
		StatusPill,
		ProgressPanel,
	} = ui;
	const {
		THEME_NATIVE,
		THEME_ULTRACACHE,
		useAdminTheme,
		AdminThemeToggle,
	} = themeModule;
	const {
		configure: configureDiagnosticsModule,
		DeferDelayExclusionsField,
		CssBundleExclusionsDiagnosticsField,
		getNextMediaEtaCheckpoint,
		formatEtaDuration,
		PerformanceProfilerCard,
		sanitizeRuntimeJsScanDisplayUrl,
		buildRuntimeJsScanUrl,
		requestRuntimeJsConsoleFixer,
		runRuntimeSiteScanAction,
		RuntimeScanProgressDialog,
		runtimeSiteScanHasPendingWork,
		runtimeScanClassificationStatus,
	} = diagnosticsModule;
	const {
		configure: configureJobsModule,
		loadSavedJob,
		saveJob,
		clearSavedJob,
		getJobControls: getSavedJobControls,
		buildProcessState,
		createJobRunner,
	} = jobsModule;
	const {
		normalizeCssBundleScopeValue,
		getFirstVisitCssBundleHandling,
		getFirstVisitCssBundlePatch,
		getCssWarmJobType,
		getCssWarmBundleLabel,
		isWarmJobType,
		isWarmCssJobType,
		getWarmScopeForType,
		processJobItem: processWarmJobItem,
		fetchJobBatch: fetchWarmJobBatch,
		createController: createWarmupController,
	} = warmupModule;
	const {
		configure: configureMediaModule,
		processJobItem: processMediaJobItem,
		fetchJobBatch: fetchMediaJobBatch,
		beginManualSession: beginMediaManualSession,
		endManualSession: endMediaManualSession,
		runHomepageMediaPhase,
		createController: createMediaController,
	} = mediaModule;
	const { useMediaReplacementState, useMediaReplacementWorkflow } = mediaReplacementModule;
	const { CriticalCssCard } = criticalCssModule;
	const { createMediaReplacementUi } = mediaReplacementUiModule;
	const {
		getDefaultVarnishServersForMode,
		VarnishCard,
		OPcacheCard,
		APCuCard,
		getExternalCacheLayer,
		ExternalCacheCard,
		LiteSpeedCard,
		ExternalCacheFlushSettingsCard,
		RedisCard,
		isObjectCacheConnectionDirty,
		isVarnishFormDirty,
		getObjectCacheBackendChoices,
	} = cacheModule;
	const { VarnishCapabilityDialog } = adminModules.get('varnish');
	const {
		useDashboardState,
		useDashboardLifecycle,
		useProcessEta,
		findDashboardRoot,
		mountDashboard,
	} = lifecycleModule;

	configureUi({
		getOptionHelpText: (...args) => getOptionHelpText(...args),
		renderLabelWithHelp: (...args) => renderLabelWithHelp(...args),
		mergeUniqueSettingLines: (...args) => mergeUniqueSettingLines(...args),
		splitWarmSourceList: (...args) => splitWarmSourceList(...args),
		joinWarmSourceList: (...args) => joinWarmSourceList(...args),
	});

	const rootEl = findDashboardRoot(document);
	if (!rootEl) {
		return;
	}

	const ultracache = window.ultracacheData || {};
	const canManageInfrastructure = !!ultracache.canManageInfrastructure;
	configureApi({
		restBase: ultracache.restBase,
		restNonce: ultracache.restNonce,
		restNonceUrl: ultracache.restNonceUrl,
		fetch: (typeof window !== 'undefined' && window.fetch) ? window.fetch.bind(window) : null,
	});
	const initialSettings = ultracache.settings || {};
	const initialStats = ultracache.stats || {};
	const initialMediaFileCounts = ultracache.mediaFileCounts || { total: 0, avif: 0, webp: 0, initialized: false, needsRecount: true };
	const avifSupport = ultracache.avifSupport || { supported: false };
	const initialDiagnostics = ultracache.diagnostics || initialStats.diagnostics || {};
	const initialDefaults = ultracache.defaults || {};
	let crawlScopeSummary = ultracache.crawlScopeSummary || {};
	const initialWarmupGeneration = Math.max(0, Number(ultracache.warmupGeneration || 0));
	const frontendProbeUrl = ultracache.frontendProbeUrl || '/';
	const ultracachePublicPaths = (ultracache.publicPaths && typeof ultracache.publicPaths === 'object') ? ultracache.publicPaths : {};
	const pluginsPublicPath = normalizePublicPath(ultracachePublicPaths.plugins || '');
	const themesPublicPaths = Array.isArray(ultracachePublicPaths.themes) ? ultracachePublicPaths.themes.map(normalizePublicPath).filter(Boolean) : [];
	const uploadsPublicPath = normalizePublicPath(ultracachePublicPaths.uploads || '');
	const generatedAssetsPublicPath = normalizePublicPath(ultracachePublicPaths.generatedAssets || '');
	const woocommercePublicPath = normalizePublicPath(ultracachePublicPaths.woocommerce || '').toLowerCase();
	const jqueryPublicPath = normalizePublicPath(ultracachePublicPaths.jquery || '');
	const wpUtilPublicPath = normalizePublicPath(ultracachePublicPaths.wpUtil || '');
	const apiFetchPublicPath = normalizePublicPath(ultracachePublicPaths.apiFetch || '');
	configureSettingsModule({
		version: ultracache.version || '',
		siteOrigin: (window.location && window.location.origin) ? window.location.origin : '',
		woocommercePublicPath,
	});
	configureDiagnosticsModule({
		ultracache,
		pluginsPublicPath,
	});

	const CLEAR_NOTICE_DELAY = 4200;
	const SYSTEM_NOTICE_DELAY = 7000;
	const SYSTEM_NOTICE_COOLDOWN = 24 * 60 * 60 * 1000;
	const ACTION_QUEUE_POLL_DELAY = 750;
	const JOB_STORAGE_KEY = 'ultracache-dashboard-job-state-v3';
	const DEFAULT_QUEUE_BATCH_SIZE = 100;
	const MEDIA_UNIT_DELAY_MS = 250;

	configureJobsModule({
		storageKey: JOB_STORAGE_KEY,
		defaultBatchSize: DEFAULT_QUEUE_BATCH_SIZE,
		getNextEtaCheckpoint: getNextMediaEtaCheckpoint,
	});
	configureMediaModule({
		unitDelayMs: MEDIA_UNIT_DELAY_MS,
	});

	const {
		PageOptimizationProgress,
		CookieDatabaseCard,
		CookieScan,
        PartScan,
        FrontendOptimization,
		ActivitySummaryCard,
	} = createDashboardSections({
		h,
		useState,
		useEffect,
		useRef,
		RuntimeScanProgressDialog,
		apiRequest,
		triggerFileDownload,
		Button,
		ToggleRow,
		__,
        CommittedNumberInput,
		classNames,
		formatNumber,
		formatPercent,
		formatLooseTime,
		StatusPill,
		hasCacheMeasurements,
		formatStatsNumber,
	});

	const {
		DiagnosticsCard,
		AdvancedDiagnosticsCard,
		LcpDiagnosticsCard,
		FontPipelineDiagnosticsPanel,
		SettingsTransparencyPanel,
		SecurityCorrectnessPanel,
	} = createDashboardDiagnosticsUi({
		h,
		useState,
		useEffect,
		__,
		formatNumber,
		formatBytes,
		formatFileCount,
		formatCount,
		formatLooseTime,
		formatDurationSeconds,
		formatEventTime,
		getCssCleanupGraceLabel,
		getCssCleanupDeleteLimitLabel,
		DetailRow,
		StatusPill,
		ToggleRow,
		SelectField,
	});


	function hasCacheMeasurements(stats) {
		if (!stats || typeof stats !== 'object') {
			return false;
		}
		return (
			typeof stats.pageCacheFiles !== 'undefined' ||
			typeof stats.objectCacheEntries !== 'undefined' ||
			typeof stats.cacheSizeBytes !== 'undefined' ||
			typeof stats.cacheSizeHuman !== 'undefined'
		);
	}

	function formatStatsNumber(stats, value) {
		if (typeof value === 'undefined') return __('Not measured', 'ultracache');
		if (value === null) return __('Unavailable', 'ultracache');
		return formatNumber(value);
	}

	function getCssCleanupGraceLabel(storageCssBundles) {
		return storageCssBundles.graceSecondsLabel || formatDurationSeconds(storageCssBundles.graceSeconds || 0);
	}

	function getCssCleanupDeleteLimitLabel(storageCssBundles) {
		return storageCssBundles.cleanupDeleteLimitLabel || (formatNumber(storageCssBundles.cleanupDeleteLimit || 0) + ' files per cleanup run');
	}

	function getDefaultScheduledWarmLimit() {
		const value = Number(crawlScopeSummary.defaultScheduledWarmLimit || 9);
		return Number.isFinite(value) ? Math.max(1, value) : 9;
	}

	function getScheduledWarmLimitSummary(formValues, currentSettings) {
		formValues = formValues || {};
		currentSettings = currentSettings || {};
		const breakdown = Array.isArray(crawlScopeSummary.sourceBreakdown) ? crawlScopeSummary.sourceBreakdown : [];
		const selectedCap = Number(typeof formValues.scheduledWarmLimit !== 'undefined' ? formValues.scheduledWarmLimit : currentSettings.scheduledWarmLimit || 1);
		const summarySampleLimit = Number(crawlScopeSummary.summarySampleLimitPerLanguage || 0);
		const selectedSourceKeys = splitWarmSourceList(
			typeof currentSettings.warmFullSiteSources !== 'undefined'
				? currentSettings.warmFullSiteSources
				: (Array.isArray(crawlScopeSummary.selectedFullSiteSources) ? crawlScopeSummary.selectedFullSiteSources.join(',') : '')
		);
		const optionLabelMap = {};
		getFullSiteSourceOptions().forEach((option) => {
			if (option && option.value) {
				optionLabelMap[String(option.value)] = String(option.label || option.value);
			}
		});
		const countMap = {};
		breakdown.forEach((item) => {
			const key = String((item && item.key) || '').trim();
			if (key) {
				countMap[key] = Math.max(0, Number(item && item.count ? item.count : 0));
			}
		});
		const sourceCounts = crawlScopeSummary && crawlScopeSummary.sourceCounts && typeof crawlScopeSummary.sourceCounts === 'object' ? crawlScopeSummary.sourceCounts : {};
		Object.keys(sourceCounts).forEach((key) => {
			if (typeof countMap[key] === 'undefined') {
				countMap[key] = Math.max(0, Number(sourceCounts[key] || 0));
			}
		});
		if (typeof countMap.homepage === 'undefined' && Number(crawlScopeSummary.baseUrlCount || 0) > 0) {
			countMap.homepage = Math.max(0, Number(crawlScopeSummary.baseUrlCount || 0));
		}
		if (typeof countMap.menus === 'undefined' && Number(crawlScopeSummary.menuUrlCount || 0) > 0) {
			countMap.menus = Math.max(0, Number(crawlScopeSummary.menuUrlCount || 0));
		}
		const labelMap = {
			homepage: 'homepage',
			menus: 'menu',
			pages: 'pages',
			posts: 'posts',
			categories: 'categories',
			tags: 'tags',
			woocommerce_products: 'WooCommerce products',
			woocommerce_product_taxonomies: 'WooCommerce product categories/tags',
			custom_post_types: 'custom post types',
			custom_taxonomies: 'custom taxonomies',
		};
		const selectedItems = selectedSourceKeys
			.map((key) => {
				const cleanKey = String(key || '').trim();
				const rawLabel = labelMap[cleanKey] || optionLabelMap[cleanKey] || cleanKey || 'source';
				const count = Math.max(0, Number(countMap[cleanKey] || 0));
				return { key: cleanKey, label: rawLabel, count };
			})
			.filter((item) => item.key && item.count > 0);
		const discoveredTotal = selectedItems.reduce((total, item) => total + item.count, 0);
		let sourceText = '';
		let totalText = '';
		if (selectedItems.length) {
			sourceText = selectedItems.map((item) => item.label + ' ' + formatNumber(item.count) + ' URL' + (item.count === 1 ? '' : 's')).join(' | ');
			totalText = ' Selected-source count estimate: ' + formatNumber(discoveredTotal) + ' unique URL' + (discoveredTotal === 1 ? '' : 's') + '.';
		} else if (selectedSourceKeys.length) {
			sourceText = 'selected sources are saved; counts are being refreshed or no cacheable URLs were found for them yet';
		} else {
			sourceText = 'no full-site warm-up sources selected yet';
		}
		const capText = ' Current cap: ' + formatNumber(Number.isFinite(selectedCap) ? Math.max(0, selectedCap) : 0) + '.';
		const globalCapText = ' Warm-up continues until the selected sources are exhausted.' + (summarySampleLimit > 0 ? ' Dashboard source counts are estimates sampled from up to ' + formatNumber(summarySampleLimit) + ' URLs per language.' : '');

		return 'Cap for scheduled / cron warm-up. The sources are chosen from the "Full-site warm-up sources" setting in the Warm Cache box. Selected sources are: ' + sourceText + '. URLs are processed in the above priority order.' + totalText + capText + globalCapText;
	}

	function splitWarmSourceList(value) {
		const seen = {};
		const items = [];
		String(value || '').split(/[\r\n,]+/).forEach((item) => {
			item = String(item || '').trim();
			if (!item || seen[item]) { return; }
			seen[item] = true;
			items.push(item);
		});
		return items;
	}

	function joinWarmSourceList(items) {
		return (Array.isArray(items) ? items : []).map((item) => String(item || '').trim()).filter(Boolean).join(',');
	}

	function getWarmMenuOptions() {
		const options = Array.isArray(crawlScopeSummary.menuOptions) ? crawlScopeSummary.menuOptions : [];
		return [{ value: '', label: __("Select menu", 'ultracache') }].concat(options.map((option) => ({ value: String(option.value || option.location || ''), label: String(option.label || option.value || option.location || 'Menu') })).filter((option) => option.value || option.label));
	}

	function getWarmMenuDepthOptions() {
		const options = Array.isArray(crawlScopeSummary.menuDepthOptions) ? crawlScopeSummary.menuDepthOptions : [];
		return options.length ? options.map((option) => ({ value: String(option.value || ''), label: String(option.label || option.value || '') })) : [
			{ value: '', label: __("Select depth", 'ultracache') },
			{ value: '1', label: __("Depth 1", 'ultracache') },
			{ value: '2', label: __("Depth 2", 'ultracache') },
			{ value: '3', label: __("Depth 3", 'ultracache') },
			{ value: 'all', label: __("All depths", 'ultracache') },
		];
	}

	function getFullSiteSourceOptions() {
		const options = Array.isArray(crawlScopeSummary.fullSiteSourceOptions) ? crawlScopeSummary.fullSiteSourceOptions : [];
		return options.map((option) => ({ value: String(option.value || ''), label: String(option.label || option.value || '') })).filter((option) => option.value);
	}

	function hasMenuWarmScope(settingsValue) {
		const value = settingsValue || settingsRef.current || settings || {};
		return !!String(value.warmMenuLocation || '').trim() && ['1', '2', '3', 'all'].indexOf(String(value.warmMenuDepth || '').trim()) !== -1;
	}

	function getObjectEntriesHint(stats) {
		const parts = [];
		const backendLabel = (value) => {
			const normalized = String(value || '').toLowerCase();
			if (normalized === 'redis') return 'Redis';
			if (normalized === 'apcu') return 'APCu';
			if (normalized === 'sqlite') return 'SQLite';
			if (normalized === 'disk') return 'Disk';
			if (normalized === 'runtime') return 'Runtime-only';
			return value ? String(value).toUpperCase() : 'Unavailable';
		};
		const activeBackend = stats && (stats.objectCacheActiveBackend || stats.objectCacheBackend || stats.objectCacheStatsSource);
		const selectedBackend = stats && stats.objectCacheSelectedBackend;
		const fallbackBackend = stats && (stats.objectCacheFallbackBackend || (stats.objectCacheFallbackActive ? activeBackend : ''));
		if (activeBackend) {
			parts.push('Active: ' + backendLabel(activeBackend));
		}
		if (selectedBackend && activeBackend && String(selectedBackend) !== String(activeBackend)) {
			parts.push('Configured: ' + backendLabel(selectedBackend));
		}
		if (stats && stats.objectCacheFallbackActive) {
			parts.push(backendLabel(fallbackBackend) + ' fallback active');
		}
		if (stats && stats.objectCacheSizeHuman) {
			parts.push(stats.objectCacheSizeHuman);
		}
		if (stats && stats.objectCacheStatsPartial) {
			parts.push(stats.objectCacheStatsPartialReason || ('sampled, backend scan capped at ' + formatNumber(stats.objectCacheStatsLimit || 5000) + ' keys'));
		}
		if (stats && (typeof stats.objectCacheRedisEntries !== 'undefined' || typeof stats.objectCacheApcuEntries !== 'undefined' || typeof stats.objectCacheSqliteEntries !== 'undefined' || typeof stats.objectCacheDiskEntries !== 'undefined')) {
			parts.push('Redis ' + formatNumber(stats.objectCacheRedisEntries || 0));
			parts.push('APCu ' + formatNumber(stats.objectCacheApcuEntries || 0));
			parts.push('SQLite ' + formatNumber(stats.objectCacheSqliteEntries || 0));
			parts.push('Disk ' + formatNumber(stats.objectCacheDiskEntries || 0));
		}
		if (!parts.length) {
			parts.push('Object cache backend entries');
		}
		return parts.join(' · ');
	}



	async function processJobItem(type, item, shouldCancel, manualSessionToken = '', jobState, checkpointItem) {
		if (isWarmJobType(type)) {
			return processWarmJobItem(type, item, shouldCancel, manualSessionToken, jobState, checkpointItem);
		}
		return processMediaJobItem(type, item, shouldCancel, manualSessionToken, jobState, checkpointItem);
	}

	async function fetchJobBatch(type, cursor, limit, scope, state) {
		if (isWarmJobType(type)) {
			return fetchWarmJobBatch(type, cursor, limit, scope, state);
		}
		return fetchMediaJobBatch(cursor, limit, state);
	}





			function DelayedJsAutostartEventsField({ label, description, settings, onChange, disabled, tooltip }) {
		const options = [
			{ key: 'delayedJsAutostartAfterLoadEnabled', label: __('After page load', 'ultracache') },
			{ key: 'delayedJsAutostartMousemoveEnabled', label: __('Mouse move', 'ultracache') },
			{ key: 'delayedJsAutostartKeyboardEnabled', label: __('Keyboard', 'ultracache') },
			{ key: 'delayedJsAutostartTouchPointerEnabled', label: __('Touch / pointer', 'ultracache') },
			{ key: 'delayedJsAutostartClickEnabled', label: __('Click', 'ultracache') },
		];
		const selected = options.filter((option) => !!settings[option.key]);
		const helpText = getOptionHelpText(label, description, tooltip);
		return h('div', { className: 'uc-field-wrap' }, [
			label ? h('label', { className: 'block text-sm font-medium text-white' }, renderLabelWithHelp(label, helpText)) : null,
			description ? h('div', { className: 'text-xs text-zinc-500 mt-1 mb-2' }, description) : null,
			h('details', { className: classNames('uc-switch-dropdown', disabled ? 'opacity-60 pointer-events-none' : '') }, [
				h('summary', { className: 'uc-switch-dropdown-summary' }, [
					h('span', { key: 'label' }, selected.length ? (selected.length + ' trigger' + (selected.length === 1 ? '' : 's') + ' selected') : __('No event triggers selected', 'ultracache')),
					h('span', { key: 'icon', className: 'uc-select-icon', 'aria-hidden': 'true' }, '▾'),
				]),
				h('div', { className: 'uc-switch-dropdown-panel' }, options.map((option) => {
					const checked = !!settings[option.key];
					return h('label', { className: 'uc-switch-dropdown-row', key: option.key }, [
						h('span', { className: 'uc-switch-dropdown-text' }, option.label),
						h('span', { className: classNames('uc-toggle', disabled ? 'opacity-60 pointer-events-none' : '') }, [
							h('input', { type: 'checkbox', checked: checked, disabled: !!disabled, onChange: (event) => onChange(option.key, event.target.checked) }),
							h('span', { className: 'slider' }),
						]),
					]);
				})),
			]),
			h('div', { className: 'text-[11px] text-zinc-500 mt-2' }, selected.length ? ('Selected: ' + selected.length) : __('No event triggers selected. Delayed JS will release only by fallback timer.', 'ultracache')),
		]);
	}




	function FirstRunSetupWizard({ open, state, plan, loading, loadError, applying, applyComplete, progress, process, etaText, javascriptNotice, javascriptStrategyChoice, objectCacheBackend, objectCacheOptions, warmScope, menuLocation, menuDepth, fullSiteSources, menuOptions, menuDepthOptions, fullSiteSourceOptions, mediaStepActive, mediaSkipRequested, onJavascriptStrategyChoiceChange, onObjectCacheBackendChange, onWarmScopeChange, onMenuLocationChange, onMenuDepthChange, onFullSiteSourcesChange, onSkipMedia, onClose, onStart, onRetry, onRetryJavascript, onReviewServices, onApply, onFinish, serviceControls, serviceBusy, serviceScreen, serviceSelection, onServiceSelectionChange, onServiceNavigate, onRefreshServices, analysisContent, compareFrontend, onCompareFrontendChange }) {
		if (!open) {
			return null;
		}

		const wizardState = state && typeof state === 'object' ? state : {};
		javascriptNotice = javascriptNotice || String(wizardState.javascript_notice || '') || (wizardState.javascript_status === 'verified' ? '' : __('Automatic JavaScript verification has not been confirmed. A browser check is recommended.', 'ultracache'));
		const javascriptVerificationTitle = !javascriptNotice
			? __('Automated JavaScript checks are complete.', 'ultracache')
			: (wizardState.javascript_status === 'warning'
				? __('Configuration applied; JavaScript verification needs review.', 'ultracache')
				: __('Configuration applied; automatic JavaScript verification is incomplete.', 'ultracache'));
		const status = String(wizardState.status || 'pending');
		const currentStep = String(wizardState.current_step || 'welcome');
		const progressItems = Array.isArray(progress) ? progress : [];
		const done = status === 'completed' || currentStep === 'done';
		const verify = status === 'in_progress' && currentStep === 'verify' && !applying;
		const javascriptPending = runtimeSiteScanHasPendingWork(wizardState.javascript_scan);
		const welcome = status === 'pending' && currentStep === 'welcome' && !loading && !plan;
		const normalizedWarmScope = ['homepage', 'homepage_menu', 'full_site'].indexOf(String(warmScope || '')) !== -1 ? String(warmScope) : '';
		const menuChoiceReady = !!String(menuLocation || '').trim() && ['1', '2', '3', 'all'].indexOf(String(menuDepth || '').trim()) !== -1;
		const warmChoiceReady = normalizedWarmScope === 'homepage'
			|| (normalizedWarmScope === 'homepage_menu' && menuChoiceReady)
			|| (normalizedWarmScope === 'full_site' && !!String(fullSiteSources || '').trim());
		const normalizedJavascriptStrategyChoice = ['user_experience', 'speed'].indexOf(String(javascriptStrategyChoice || '')) !== -1 ? String(javascriptStrategyChoice) : 'user_experience';
		const serviceReview = ['analyze', 'configure'].includes(currentStep);
		const services = Array.isArray(serviceControls) ? serviceControls : [];
		const screens = ['choices'].concat(services.filter(service => serviceSelection && serviceSelection[service.key]).map(service => service.key));
		const screen = screens.includes(serviceScreen) ? serviceScreen : 'choices';
		const screenIndex = screens.indexOf(screen);
		const currentService = services.find(service => service.key === screen);
		const setupChoicesReady = !serviceBusy && !!normalizedJavascriptStrategyChoice && !!String(objectCacheBackend || '').trim() && warmChoiceReady;
		const lastErrorPhase = String(wizardState.last_error_phase || '');
		const errorPhaseTitles = {
			settings: __('Configuration needs attention.', 'ultracache'),
			page_delivery: __('Page delivery setup needs attention.', 'ultracache'),
			varnish: __('Varnish integration needs attention.', 'ultracache'),
			compression: __('HTML compression setup needs attention.', 'ultracache'),
			object_cache: __('Object Cache setup needs attention.', 'ultracache'),
			media: __('Media format setup needs attention.', 'ultracache'),
			query_allowlist: __('Query-string setup needs attention.', 'ultracache'),
			fonts: __('Font optimization needs attention.', 'ultracache'),
			integrations: __('Integration setup needs attention.', 'ultracache'),
			prepare_flush: __('Cache flush needs attention.', 'ultracache'),
			prepare_homepage: __('Homepage warm-up needs attention.', 'ultracache'),
			prepare_css_exclusions: __('CSS preparation needs attention.', 'ultracache'),
			prepare_media: __('Media preparation needs attention.', 'ultracache'),
			prepare_menu: __('Menu warm-up needs attention.', 'ultracache'),
			prepare_full_site: __('Full-site warm-up needs attention.', 'ultracache'),
			js_runtime_scan: __('JavaScript check needs attention.', 'ultracache'),
		};
		const persistedErrorTitle = errorPhaseTitles[lastErrorPhase] || __('Setup needs attention.', 'ultracache');
		const applyLabel = currentStep === 'prepare'
			? (wizardState.last_error ? __('Retry preparation', 'ultracache') : __('Continue preparation', 'ultracache'))
			: (currentStep === 'javascript' ? __('Continue JavaScript scan', 'ultracache')
				: (wizardState.last_error ? __('Retry configuration', 'ultracache') : __('Next', 'ultracache')));

		const close = () => {
			if (!applying && typeof onClose === 'function') {
				onClose();
			}
		};

		return h('div', {
			className: 'uc-media-test-modal uc-setup-modal uc-first-run-wizard',
			'data-setup-screen': serviceReview ? screen : currentStep,
			role: 'presentation',
			onClick: close,
			key: 'first-run-setup-wizard',
		}, [
			h('div', {
				className: 'uc-media-test-modal__dialog uc-setup-modal__dialog uc-first-run-wizard__dialog',
				role: 'dialog',
				'aria-modal': 'true',
				'aria-labelledby': 'uc-first-run-wizard-title',
				onClick: (event) => event.stopPropagation(),
				key: 'dialog',
			}, [
				h('button', {
					type: 'button',
					className: 'uc-media-test-modal__close',
					onClick: close,
					disabled: applying,
					'aria-label': __('Close setup wizard', 'ultracache'),
					key: 'close',
				}, '×'),
				h('div', { className: 'uc-support-modal__eyebrow', key: 'eyebrow' }, __('Setup Wizard', 'ultracache')),
				h('h3', { className: 'uc-support-modal__title', id: 'uc-first-run-wizard-title', key: 'title' }, done ? __('UltraCache is configured', 'ultracache') : (applying ? __('Please do not leave or close this page until the Setup Wizard finishes.', 'ultracache') : (verify ? __('Verify the website', 'ultracache') : __('UltraCache Setup Wizard', 'ultracache')))),

				welcome ? h('div', { className: 'uc-setup-modal__content', key: 'welcome' }, [
					h('p', { className: 'uc-support-modal__text', key: 'intro' }, __('UltraCache can analyze this website and apply the recommended performance configuration automatically. The setup uses live capability checks where required instead of guessing.', 'ultracache')),
					h('section', { className: 'uc-setup-modal__section', key: 'steps' }, [
						h('h4', { className: 'uc-setup-modal__section-title', key: 'title' }, __('What setup will do', 'ultracache')),
						h('div', { className: 'uc-setup-modal__progress-list', key: 'list' }, [
							h('div', { className: 'uc-setup-modal__progress-row', key: 'analyze' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '1'), h('span', { key: 'text' }, __('Analyze the server, WordPress site, integrations, media encoders, and warm-up scope.', 'ultracache'))]),
							h('div', { className: 'uc-setup-modal__progress-row', key: 'configure' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '2'), h('span', { key: 'text' }, __('Apply and verify the recommended cache, frontend, media, font, and integration settings.', 'ultracache'))]),
						h('div', { className: 'uc-setup-modal__progress-row', key: 'prepare' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '3'), h('span', { key: 'text' }, __('Flush cache, warm the site, and convert homepage images live before continuing setup.', 'ultracache'))]),
							h('div', { className: 'uc-setup-modal__progress-row', key: 'javascript' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '4'), h('span', { key: 'text' }, __('Run hidden browser runtime checks and repair only JavaScript problems that produce real runtime errors.', 'ultracache'))]),
						]),
					]),
				]) : null,

				loading ? h('div', { className: 'uc-setup-modal__loading', key: 'loading' }, [
					h('span', { className: 'uc-setup-modal__spinner', 'aria-hidden': 'true', key: 'spinner' }),
					h('span', { key: 'text' }, __('Analyzing this website…', 'ultracache')),
				]) : null,

				!loading && loadError ? h('div', { className: 'uc-setup-modal__notice uc-setup-modal__notice--error', key: 'load-error' }, [
					h('strong', { key: 'title' }, __('Website analysis failed.', 'ultracache')),
					h('span', { key: 'message' }, loadError),
					h(Button, { onClick: onRetry, disabled: applying, key: 'retry' }, __('Retry analysis', 'ultracache')),
				]) : null,

				!loading && !loadError && plan && !done && !verify && !applying ? h('div', { className: 'uc-setup-modal__content uc-setup-modal__content--review', key: 'review' }, [
					h('p', { className: 'uc-support-modal__text', key: 'intro' }, __('Choose the JavaScript optimization profile, Object Cache backend, and how far UltraCache should warm the website. The Wizard uses the existing UltraCache settings and subsystems.', 'ultracache')),
					(!serviceReview || screen === 'choices') ? h('section', { className: 'uc-setup-modal__section uc-setup-modal__section--choices', key: 'choices' }, [
						h('h4', { className: 'uc-setup-modal__section-title', key: 'title' }, __('Setup choices', 'ultracache')),
						h('div', { className: 'grid grid-cols-1 gap-4', key: 'fields' }, [
							h(SelectField, {
								label: __('JavaScript Strategy', 'ultracache'),
								description: __('Choose whether the Wizard prioritizes a faster automatic release for user interaction or the most aggressive delayed-JavaScript strategy.', 'ultracache'),
								value: normalizedJavascriptStrategyChoice,
								onChange: onJavascriptStrategyChoiceChange,
								disabled: applying,
								options: [
									{ value: 'user_experience', label: __('Optimize for User Experience', 'ultracache') },
									{ value: 'speed', label: __('Optimize for Speed', 'ultracache') },
								],
								key: 'javascript-strategy-choice',
							}),
                            h(ToggleRow, {key: 'compare-frontend', label: __('Compare and optimize frontend', 'ultracache'),
                                description: __('After Cookie Decisions and parts analysis, compare CSS delivery, CSS minification and Main Thread Relief. Each option uses two anonymous browser visits. Save measured improvements and retain the previous settings for restoration.', 'ultracache'),
                                checked: compareFrontend, onChange: onCompareFrontendChange, disabled: applying}),
							h(SelectField, {
								label: __('Object Cache', 'ultracache'),
								description: __('Choose an UltraCache Object Cache backend, or leave Object Cache management to another plugin/integration.', 'ultracache'),
								value: objectCacheBackend || '',
								onChange: onObjectCacheBackendChange,
								disabled: applying,
								options: Array.isArray(objectCacheOptions) ? objectCacheOptions : [],
								key: 'object-cache-choice',
							}),
							h(SelectField, {
								label: __('Warm-up', 'ultracache'),
								description: __('Choose how far the existing UltraCache warm-up flow should run after configuration.', 'ultracache'),
								value: normalizedWarmScope,
								onChange: onWarmScopeChange,
								disabled: applying,
								options: [
									...(normalizedWarmScope ? [] : [{ value: '', label: __('Select the scope to resume', 'ultracache') }]),
									{ value: 'homepage', label: __('Homepage', 'ultracache') },
									{ value: 'homepage_menu', label: __('Homepage + Menu', 'ultracache') },
									{ value: 'full_site', label: __('Full Site', 'ultracache') },
								],
								key: 'warm-scope-choice',
							}),
							normalizedWarmScope !== 'homepage' ? h(SelectField, {
								label: __('Menu warm-up', 'ultracache'),
								description: __('Choose any saved WordPress menu. Assigned/frontend menus are listed first; other saved menus run only when selected.', 'ultracache'),
								value: menuLocation || '',
								onChange: onMenuLocationChange,
								disabled: applying,
								options: Array.isArray(menuOptions) ? menuOptions : [],
								key: 'menu-location-choice',
							}) : null,
							normalizedWarmScope !== 'homepage' ? h(SelectField, {
								label: __('Menu depth', 'ultracache'),
								description: __('Depth 1 = top-level only. All = every child item in the selected menu.', 'ultracache'),
								value: menuDepth || '',
								onChange: onMenuDepthChange,
								disabled: applying,
								options: Array.isArray(menuDepthOptions) ? menuDepthOptions : [],
								key: 'menu-depth-choice',
							}) : null,
							normalizedWarmScope === 'full_site' ? h(MultiSelectField, {
								label: __('Full-site warm-up sources', 'ultracache'),
								description: __('Choose the URL sources used by the existing full-site warm-up flow.', 'ultracache'),
								value: fullSiteSources || '',
								onChange: onFullSiteSourcesChange,
								disabled: applying,
								options: Array.isArray(fullSiteSourceOptions) ? fullSiteSourceOptions : [],
								key: 'full-site-source-choice',
							}) : null,
						]),
					]) : null,
					serviceReview && screen === 'choices' ? h('section', { className: 'uc-setup-modal__section uc-wizard-services', key: 'services' }, [
						h('h4', { className: 'uc-setup-modal__section-title', key: 'title' }, __('Cache services', 'ultracache')),
						h('p', { className: 'uc-support-modal__text', key: 'intro' }, __('Select the connection pages to open next. Object Cache comes first, then Varnish. Unselected pages are skipped; existing connection settings are preserved.', 'ultracache')),
						h(Button, { onClick: onRefreshServices, disabled: serviceBusy, key: 'detect' }, __('Refresh service detection', 'ultracache')),
						...services.map(service => h(ToggleRow, { key: service.key, label: service.label,
							description: __('Open this service on its own setup page. Connection tests are optional.', 'ultracache'),
							checked: !!(serviceSelection && serviceSelection[service.key]), disabled: serviceBusy,
							onChange: value => onServiceSelectionChange(service.key, value) })),
					]) : null,
					serviceReview && currentService ? h('section', { className: 'uc-setup-modal__section uc-wizard-services', key: screen }, [
						h('h4', { className: 'uc-setup-modal__section-title', key: 'title' }, currentService.label),
						h('p', { className: 'uc-support-modal__text', key: 'intro' }, __('Next saves edited connection settings and continues. Back keeps your current entries. Connection tests are optional.', 'ultracache')),
						currentService.control,
					]) : null,
					h('details', { key: 'cookie-scan' }, [
						h('summary', { key: 'heading' }, __('Optional Cookie Scan and policy review', 'ultracache')),
						h(CookieDatabaseCard, { key: 'editor' }),
					]),
				]) : null,

				!applying && !done && wizardState.last_error ? h('div', { className: 'uc-setup-modal__notice uc-setup-modal__notice--error', key: 'persisted-error' }, [
					h('strong', { key: 'title' }, persistedErrorTitle),
					h('span', { key: 'message' }, String(wizardState.last_error || '')),
				]) : null,

				progressItems.length && !done ? h('section', { className: 'uc-setup-modal__section uc-setup-modal__progress', key: 'progress' }, [
					h('h4', { className: 'uc-setup-modal__section-title', key: 'title' }, __('Configuring UltraCache', 'ultracache')),
					h('div', { className: 'uc-setup-modal__progress-list', key: 'list' }, progressItems.map((item, index) => {
						const rawItemState = String(item && item.state || 'running');
						const itemState = rawItemState === 'done' ? 'complete' : rawItemState;
						const symbol = itemState === 'complete' ? '✓' : (itemState === 'warning' ? '!' : '●');
						return h('div', { className: classNames('uc-setup-modal__progress-row', 'is-' + itemState), key: String(item.phase || index) }, [
							h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, symbol),
							h('span', { key: 'message' }, String(item.message || '')),
						]);
					})),
				]) : null,

				applying && analysisContent ? h('section', {className: 'uc-setup-modal__section', key: 'cache-analysis'}, analysisContent) : null,

				applying && mediaStepActive ? h('div', { className: 'uc-setup-modal__actions', key: 'media-skip-actions' }, [
					h(Button, { onClick: onSkipMedia, disabled: !!mediaSkipRequested, key: 'skip-media' }, mediaSkipRequested ? __('Skipping after current image…', 'ultracache') : __('Skip image conversion', 'ultracache')),
				]) : null,

				applying && process && process.active ? h(ProgressPanel, {
					process,
					etaText,
					showWhenInactive: false,
					inline: true,
					key: 'live-operation-progress',
				}) : null,

				verify ? h('div', { className: 'uc-setup-modal__content', key: 'verify' }, [
                    h('section', {className: 'uc-setup-modal__section', key: 'cache-findings'},
                        [['cookie_analysis', 'Cookie Decisions', 'cookie-database-box'], ['part_analysis', 'Dynamic parts, ESI & Ajax', 'dynamic-parts-box']].map(([phase, label, anchor]) => {
                            const step = wizardState.configuration_steps?.[phase];
                            if (!step) { return null; }
                            const target = new URL(window.location.href); target.searchParams.set('tab', 'cache'); target.hash = anchor;
                            return h('div', {key: phase, className: 'uc-setup-modal__notice'}, [
                                h('strong', {key: 'title'}, __(label, 'ultracache')),
                                h('p', {key: 'result'}, step.message),
                                h('a', {key: 'review', href: target.href, target: '_blank', rel: 'noopener noreferrer'}, __('Review findings', 'ultracache'))]);
                        })),
					h('div', { className: 'uc-setup-modal__notice', key: 'notice' }, [
						h('strong', { key: 'title' }, javascriptVerificationTitle),
						h('span', { key: 'text' }, javascriptNotice ? String(javascriptNotice) : __('UltraCache compared an unoptimized Runtime Scan baseline with the optimized frontend, repaired the new deterministic JavaScript errors it found, and reached zero new runtime errors. One visual check remains because automated diagnostics cannot prove that every interactive component looks and behaves correctly.', 'ultracache')),
					]),
					h('section', { className: 'uc-setup-modal__section', key: 'manual-check' }, [
						h('h4', { className: 'uc-setup-modal__section-title', key: 'title' }, __('Verify visible interactions', 'ultracache')),
						h('div', { className: 'uc-setup-modal__progress-list', key: 'list' }, [
							h('div', { className: 'uc-setup-modal__progress-row is-complete', key: 'menu' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '•'), h('span', { key: 'text' }, __('Menu and mobile navigation', 'ultracache'))]),
							h('div', { className: 'uc-setup-modal__progress-row is-complete', key: 'slider' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '•'), h('span', { key: 'text' }, __('Sliders, popups, and other interactive widgets', 'ultracache'))]),
							h('div', { className: 'uc-setup-modal__progress-row is-complete', key: 'forms' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '•'), h('span', { key: 'text' }, __('Forms and search', 'ultracache'))]),
							h('div', { className: 'uc-setup-modal__progress-row is-complete', key: 'commerce' }, [h('span', { className: 'uc-setup-modal__progress-symbol', key: 'symbol' }, '•'), h('span', { key: 'text' }, __('Cart, checkout, and account flows when applicable', 'ultracache'))]),
						]),
					]),
				]) : null,

				done ? h('div', { className: 'uc-setup-modal__content', key: 'done' }, [
					h('div', { className: 'uc-setup-modal__notice', key: 'notice' }, [
						h('strong', { key: 'title' }, __('Recommended configuration applied.', 'ultracache')),
						h('span', { key: 'text' }, __('UltraCache has completed the Setup Wizard. You can change any individual setting from the dashboard at any time.', 'ultracache')),
					]),
				]) : null,

				h('div', { className: 'uc-setup-modal__actions', key: 'actions' }, [
					welcome ? h(Button, { onClick: onStart, disabled: applying, variant: 'primary', key: 'start' }, __('Next', 'ultracache')) : null,
					serviceReview && screenIndex > 0 && !applying ? h(Button, { onClick: () => onServiceNavigate(screens[screenIndex - 1], false), disabled: serviceBusy, key: 'back' }, __('Back', 'ultracache')) : null,
					!welcome && !done && !verify && plan ? h(Button, { onClick: serviceReview ? () => onServiceNavigate(screens[screenIndex + 1] || null, true) : onApply, disabled: loading || applying || !setupChoicesReady, variant: 'primary', key: 'apply' }, applying ? (currentStep === 'prepare' ? __('Preparing website…', 'ultracache') : (currentStep === 'javascript' ? __('Checking JavaScript…', 'ultracache') : __('Configuring…', 'ultracache'))) : applyLabel) : null,
					verify ? h(Button, { onClick: () => window.open(frontendProbeUrl, '_blank', 'noopener,noreferrer'), key: 'open-site' }, __('Open website', 'ultracache')) : null,
					verify && onRetryJavascript ? h(Button, { onClick: () => onRetryJavascript({ resume: javascriptPending }), disabled: loading || applying || !plan, key: 'retry-javascript' }, javascriptPending ? __('Resume JavaScript scan', 'ultracache') : __('Run JavaScript scan again', 'ultracache')) : null,
					verify && onReviewServices ? h(Button, { onClick: onReviewServices, disabled: loading || applying || !plan, key: 'review-services' }, __('Review cache services', 'ultracache')) : null,
					verify ? h(Button, { onClick: onFinish, variant: 'primary', key: 'verify-finish' }, __('Finish setup', 'ultracache')) : null,
					done ? h(Button, { onClick: onFinish, variant: 'primary', key: 'finish' }, __('Finish', 'ultracache')) : null,
				]),
			]),
		]);
	}


	function TabGate({ visible, children, className, style }) {
		return h('div', { className: classNames('uc-tab-gate', className || ''), hidden: !visible, style: style || undefined }, children);
	}


	function getEffectiveQueryAllowlistCount(value, exclusions) {
		const unique = Object.create(null);
		const excluded = Object.create(null);
		String(exclusions || '').split(/\r?\n/).forEach(line => { excluded[String(line).trim()] = true; });
		const lines = String(value || '').split(/\r?\n/);
		let count = 0;
		for (let i = 0; i < lines.length; i += 1) {
			const key = String(lines[i] || '').trim();
			if (!key || excluded[key]) {
				continue;
			}
			if (!unique[key]) {
				unique[key] = true;
				count += 1;
			}
		}
		return count;
	}

	function getQueryCombinationDisplay(level, allowlistCount) {
		const normalizedLevel = ['1', '2', '3', '4', 'all'].indexOf(String(level || '3')) !== -1 ? String(level || '3') : '3';
		const depth = 'all' === normalizedLevel ? Math.max(0, Number(allowlistCount || 0)) : Number(normalizedLevel);
		const capacity = ultracache.queryCacheCapacity || {};
		const genericEmpty = 'all' === normalizedLevel && depth < 1;
		if (genericEmpty && !capacity.parameterMode) {
			return { level: 'all', limitText: '0', warning: __('No effective query-string args are currently allowlisted, so query-string variants bypass cache.', 'ultracache') };
		}
		const integerMax = String(capacity.integerMax || '');
		if (!integerMax) {
			return { level: normalizedLevel, limitText: __('Unavailable', 'ultracache'), warning: __('Server query capacity information was not supplied. Cache operations are unaffected.', 'ultracache') };
		}
		const maximum = Number(integerMax);
		let limit = 1;
		for (let i = 0; i < depth && limit < maximum; i += 1) {
			limit = Math.min(maximum, limit * 8);
		}
		limit = Math.min(maximum, limit * Math.max(1, Number(capacity.languageMultiplier || 1)));
		// Powers of eight remain exactly representable; use the original server
		// decimal at its integer maximum instead of rounding it through Number.
		const exact = limit >= maximum ? integerMax : limit.toFixed(0);
		return {
			level: normalizedLevel,
			limitText: typeof BigInt === 'function' ? BigInt(exact).toLocaleString() : exact,
			warning: genericEmpty ? __('Only the configured language parameters are cacheable while the generic whitelist is empty.', 'ultracache') : ('all' === normalizedLevel ? __('ALL is not recommended on faceted or filter-heavy sites.', 'ultracache') : ''),
		};
	}

	function App() {

		const {
			settings, setSettings,
			stats, setStats,
			mediaFileCounts, setMediaFileCounts,
			diagnostics, setDiagnostics,
			setCrawlScopeVersion,
			busy, setBusy,
			mediaSupport, setMediaSupport,
			asyncActions, setAsyncActions,
			toasts,
			isMobile, setIsMobile,
			supportModalOpen, setSupportModalOpen,
			diagnosticsOpen, setDiagnosticsOpen,
			activitySummaryOpen, setActivitySummaryOpen,
			advancedForm, setAdvancedForm,
			varnishForm, setVarnishForm,
			redisForm, setRedisForm,
			inspectUrl, setInspectUrl,
			inspectBusy, setInspectBusy,
			inspectResult, setInspectResult,
			performanceProfile, setPerformanceProfile,
			cssDiagnosticsUrl, setCssDiagnosticsUrl,
			cssDiagnosticsBusy, setCssDiagnosticsBusy,
			homepageHtmlBusy, setHomepageHtmlBusy,
			homepageHtmlCssBusy, setHomepageHtmlCssBusy,
			allUrlsCssBusy, setAllUrlsCssBusy,
			menuUrlsCssBusy, setMenuUrlsCssBusy,
			savedJob, setSavedJob,
			warmupGeneration, setWarmupGeneration,
			warmupGenerationRef,
			cancelRequestedRef,
			manualMediaSessionTokenRef,
			importFileInputRef,
			statsRequestGenerationRef,
			statsRequestSequenceRef,
			settingsRef,
			committedSettingsRef,
			lastSettingsSavePromiseRef,
			settingsSaveFailuresRef,
			queuedActionKeysRef,
			uiActionQueueRef,
			uiActionQueueDepthRef,
			uiActionSequenceRef,
			queuedDashboardPayloadRef,
			suppressBeforeUnloadRef,
			uiActionQueueCount, setUiActionQueueCount,
			compressionSyncRef,
			manualObjectCacheTestRef,
			mediaQueueStatus, setMediaQueueStatus,
			mediaBackgroundControlBusy, setMediaBackgroundControlBusy,
			process, setProcess,
			dismissToast,
			pushToast,
		} = useDashboardState({
			initialSettings,
			initialStats,
			initialMediaFileCounts,
			initialDiagnostics,
			initialPerformanceProfile: ultracache.performanceProfile || null,
			initialMediaSupport: avifSupport,
			initialWarmupGeneration,
			frontendProbeUrl: (typeof ultracache !== 'undefined' && ultracache && ultracache.frontendProbeUrl) ? String(ultracache.frontendProbeUrl || '') : '',
			clearNoticeDelay: CLEAR_NOTICE_DELAY,
			isMobileViewport,
			loadSavedJob,
			getDefaultScheduledWarmLimit,
			getDefaultVarnishServersForMode,
		});

		const {
			isUltraCacheTheme,
			saving: adminThemeSaving,
			setTheme: setAdminTheme,
		} = useAdminTheme({
			initialTheme: ultracache.adminTheme || THEME_NATIVE,
			apiRequest,
			rootElement: rootEl,
			documentObject: document,
			onError: (error) => pushToast({
				type: 'error',
				text: error && error.message ? error.message : __('The UltraCache admin theme could not be saved.', 'ultracache'),
			}),
		});

		const etaText = useProcessEta(process, formatEtaDuration);
		const [mediaConversionTestBusy, setMediaConversionTestBusy] = useState(false);
		const [mediaConversionTestResult, setMediaConversionTestResult] = useState(null);
		const [mediaConversionTestRevision, setMediaConversionTestRevision] = useState(0);
		const [mediaConversionTestModalOpen, setMediaConversionTestModalOpen] = useState(false);
		const [mediaConversionLightboxItem, setMediaConversionLightboxItem] = useState(null);
		const [mediaRegenerateExistingEnabled, setMediaRegenerateExistingEnabled] = useState(false);
		const [lcpDiagnosticsBusyKey, setLcpDiagnosticsBusyKey] = useState('');
		const [lcpDiagnosticsQueryBusy, setLcpDiagnosticsQueryBusy] = useState(false);
		const [versionHelpModalOpen, setVersionHelpModalOpen] = useState(false);
		const [taskHistoryBusy, setTaskHistoryBusy] = useState(false);
		async function clearFinishedTaskHistory() {
			setTaskHistoryBusy(true);
			try {
				const result = await apiRequest('queue_clear_history', {});
				pushToast({ type: 'success', title: __('Dashboard task history', 'ultracache'), text: result.message });
			} catch (error) {
				pushToast({ type: 'error', title: __('Dashboard task history', 'ultracache'), text: error.message || String(error) });
			} finally { setTaskHistoryBusy(false); }
		}
		const [setupMediaStepActive, setSetupMediaStepActive] = useState(false);
		const [setupMediaSkipRequested, setSetupMediaSkipRequested] = useState(false);
		const setupMediaSkipRequestedRef = useRef(false);
		const [wizardJavascriptStrategyChoice, setWizardJavascriptStrategyChoice] = useState('user_experience');
        const [wizardCompareFrontend, setWizardCompareFrontend] = useState(true);
		const wizardChoicesChangedRef = useRef({ javascript: false, objectCache: false, varnish: false, liteSpeed: false });
		const [wizardVarnishEnabled, setWizardVarnishEnabled] = useState(false);
		const [wizardLiteSpeedEnabled, setWizardLiteSpeedEnabled] = useState(false);
		const wizardVarnishVerificationRef = useRef(null);
		const [wizardObjectCacheBackend, setWizardObjectCacheBackend] = useState('');
		const [wizardServiceScreen, setWizardServiceScreen] = useState('choices');
		const [wizardServiceSelection, setWizardServiceSelection] = useState({});
		const [wizardNavigationBusy, setWizardNavigationBusy] = useState(false);
		const [wizardWarmScope, setWizardWarmScope] = useState('homepage');
		const [wizardMenuLocation, setWizardMenuLocation] = useState('');
		const [wizardMenuDepth, setWizardMenuDepth] = useState('1');
		const [wizardFullSiteSources, setWizardFullSiteSources] = useState('');
		const [firstRunWizardOpen, setFirstRunWizardOpen] = useState(false);
		const [firstRunWizardStoredState, setFirstRunWizardState] = useState(null);
		const [firstRunWizardExecutionState, setFirstRunWizardExecutionState] = useState(null);
		const firstRunWizardCommandRef = useRef(null);
		const firstRunWizardState = firstRunWizardExecutionState || firstRunWizardStoredState;
		const wizardContinuationKey = 'ultracache.wizard.' + String(ultracache.restBase) + '|' + String(ultracache.userId);
		function writeWizardContinuation(continuation) {
			try {
				if (continuation) { window.sessionStorage.setItem(wizardContinuationKey, JSON.stringify(continuation)); }
				else { window.sessionStorage.removeItem(wizardContinuationKey); }
			} catch (error) {
				reportNonFatalAdminError('dashboard.wizard-continuation', error, { severity: 'warning', userVisible: true, pushToast,
					dedupeKey: 'dashboard.wizard-continuation', dedupeWindowMs: 30000 });
			}
		}
		useEffect(() => {
			if (!firstRunWizardExecutionState || !firstRunWizardStoredState) { return; }
			// Keep the selected tab's actual, unacknowledged execution through reload.
			// A confirmed server checkpoint needs no browser copy.
			const acknowledged = JSON.stringify(firstRunWizardExecutionState) === JSON.stringify(firstRunWizardStoredState);
			const command = firstRunWizardCommandRef.current;
			// Scan source text already acknowledged by the server needs no browser
			// copy. Preserve only changed fields against that exact durable revision.
			writeWizardContinuation(!acknowledged && command && command.applyRequested ? {
				command: Object.assign({}, command),
				baseRevision: firstRunWizardStoredState.revision,
				changes: Object.fromEntries(Object.entries(firstRunWizardExecutionState).filter(([key, value]) =>
					JSON.stringify(value) !== JSON.stringify(firstRunWizardStoredState[key]))),
			} : null);
		}, [firstRunWizardExecutionState, firstRunWizardStoredState]);

		const [firstRunWizardPlan, setFirstRunWizardPlan] = useState(null);
		const [firstRunWizardPlanBusy, setFirstRunWizardPlanBusy] = useState(false);
		const [firstRunWizardPlanError, setFirstRunWizardPlanError] = useState('');
		const [firstRunWizardApplying, setFirstRunWizardApplying] = useState(false);
		const [firstRunWizardApplyComplete, setFirstRunWizardApplyComplete] = useState(false);
		const [firstRunWizardProgress, setFirstRunWizardProgress] = useState([]);
		const [wizardAnalysis, setWizardAnalysis] = useState(null);
		const [firstRunWizardJavascriptNotice, setFirstRunWizardJavascriptNotice] = useState('');
		const [wizardVarnishDialog, setWizardVarnishDialog] = useState({ open: false });
		const [wizardRuntimeDialog, setWizardRuntimeDialog] = useState({ open: false, busy: false });
		const setupWizardStatus = String(firstRunWizardState && firstRunWizardState.status || 'not_required');
		const setupWizardCurrentStep = String(firstRunWizardState && firstRunWizardState.current_step || '');
		const setupWizardHasState = !!firstRunWizardState && setupWizardStatus !== 'not_required';
		const setupWizardCanResume = setupWizardHasState
			&& (['pending', 'in_progress'].indexOf(setupWizardStatus) !== -1 || runtimeSiteScanHasPendingWork(firstRunWizardState.javascript_scan))
			&& !(setupWizardStatus === 'pending' && setupWizardCurrentStep === 'welcome')
			&& (setupWizardCurrentStep !== 'done' || runtimeSiteScanHasPendingWork(firstRunWizardState.javascript_scan));
		const dashboardTabs = [
			{ key: 'overview', label: __('Overview', 'ultracache') },
			{ key: 'cache', label: __('Cache', 'ultracache') },
			{ key: 'javascript', label: __('Javascript', 'ultracache') },
			{ key: 'fonts-css', label: __('Fonts & CSS', 'ultracache') },
			{ key: 'media', label: __('Media', 'ultracache') },
			{ key: 'multilingual', label: __('Multilingual', 'ultracache') },
			{ key: 'server', label: __('Server', 'ultracache') },
			{ key: 'automation', label: __('Automation', 'ultracache') },
			{ key: 'advanced', label: __('Advanced', 'ultracache') },
		];
		const dashboardTabKeys = dashboardTabs.map((tab) => tab.key);
		const readDashboardTabFromLocation = () => {
			try {
				const requested = String(new URL(window.location.href).searchParams.get('tab') || 'overview').toLowerCase();
				return dashboardTabKeys.indexOf(requested) !== -1 ? requested : 'overview';
			} catch (error) {
				return 'overview';
			}
		};
		const [activeTab, setActiveTab] = useState(readDashboardTabFromLocation);

		function selectDashboardTab(nextTab) {
			const normalized = dashboardTabKeys.indexOf(String(nextTab || '')) !== -1 ? String(nextTab) : 'overview';
			setActiveTab(normalized);
			try {
				const url = new URL(window.location.href);
				url.searchParams.set('tab', normalized);
				if (url.toString() !== window.location.href) {
					window.history.pushState({ ultracacheTab: normalized }, '', url.toString());
				}
			} catch (error) {
				// URL synchronization is optional; the in-page tab still changes.
			}
		}

		useEffect(() => {
			const handlePopState = () => setActiveTab(readDashboardTabFromLocation());
			window.addEventListener('popstate', handlePopState);
			return () => window.removeEventListener('popstate', handlePopState);
		}, []);

		useEffect(() => {
			let active = true;
			apiRequest('setup_wizard_status').then((response) => {
				if (!active || !response || response.success !== true || !response.state) {
					return;
				}
				// Load persisted state only so Overview can offer explicit Resume and Restart actions when appropriate.
				// Never auto-open or auto-resume the Wizard on dashboard load.
				setFirstRunWizardState(response.state);
				const continuation = JSON.parse(window.sessionStorage.getItem(wizardContinuationKey) || 'null');
				if (continuation && continuation.baseRevision && continuation.baseRevision === response.state.revision) {
					// Reuse only the actual execution based on this unchanged server state.
					// A newer command or completed checkpoint from another tab wins.
					firstRunWizardCommandRef.current = continuation.command;
					setFirstRunWizardExecutionState(Object.assign({}, response.state, continuation.changes));
				} else if (continuation) { writeWizardContinuation(null); }
			}).catch((error) => {
				reportNonFatalAdminError('dashboard.wizard-state-refresh', error, { severity: 'warning', dedupeKey: 'dashboard.wizard-state-refresh', dedupeWindowMs: 30000 });
			});
			return () => {
				active = false;
			};
		}, []);

		useEffect(() => {
			const trigger = document.getElementById('ultracache-version-help-trigger');
			if (!trigger) {
				return undefined;
			}

			const openVersionHelp = () => {
				setSupportModalOpen(false);
				setVersionHelpModalOpen(true);
			};

			trigger.addEventListener('click', openVersionHelp);
			return () => trigger.removeEventListener('click', openVersionHelp);
		}, [setSupportModalOpen]);

		useEffect(() => {
			const trigger = document.getElementById('ultracache-version-help-trigger');
			if (trigger) {
				trigger.setAttribute('aria-expanded', versionHelpModalOpen ? 'true' : 'false');
			}
		}, [versionHelpModalOpen]);

		const mediaLibraryReplacementState = useMediaReplacementState(
			(ultracache && ultracache.mediaLibraryReplacementStatus) ? ultracache.mediaLibraryReplacementStatus : null
		);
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
			mediaLibraryReplacementWarningConfirmation,
			setMediaLibraryReplacementWarningConfirmation,
		} = mediaLibraryReplacementState;

		const dashboardSettingsActions = createDashboardSettingsActions({
			CRITICAL_SETTING_KEYS,
			OPTIMAL_SETTINGS_RECIPE,
			getOptimalSettingsPatch,
			splitOptimalObjectCachePatch,
			splitOptimalCompressionPatch,
			buildSettingsExportPayload,
			getTransferableSettingsFromImport,
			triggerFileDownload,
			apiRequest,
			applyDashboardPayload,
			settingsRef,
			committedSettingsRef,
			lastSettingsSavePromiseRef,
			settingsSaveFailuresRef,
			setSettings,
			setAdvancedForm,
			setRedisForm,
			setInspectResult,
			setBusy,
			pushToast,
			sleep,
			enqueueUiOperation,
			getOptimalObjectCachePatch,
			populateDeferDelayExclusionDefaults,
			populateQueryStringAllowlist,
			runGoogleFontsLocalOptimizationEnableEffects,
			runDelayIconFontsEnableEffects,
			advancedForm,
			settings,
			ultracache,
			busy,
			importFileInputRef,
			initialDefaults,
			__,
		});
		const {
			isCriticalSettingsPatch,
			getSettingsResponseKeysForPatch,
			applyServerSettings,
			applySettingsSaveResponse,
			saveSettingsPatch,
			waitForSettingsSaveToSettle,
			syncQueuedSettingsBeforeAction,
			queueSettingsPatch,
			applyOptimalSettings,
			applyWizardChoices,
			updateAdvancedField,
			saveAdvancedSettings,
			exportSettingsFile,
			openImportSettingsDialog,
			importSettingsFile,
			resetSettingsToDefaults,
		} = dashboardSettingsActions;

        async function refreshFrontendComparisonSettings(keys) {
            const saved = await apiRequest('read_settings');
            // A comparison owns only its declared frontend options. Preserve
            // unrelated edits still present in the administrator's form.
            if (Array.isArray(keys) && keys.length) applyServerSettings(saved, {keys});
            admin.get('criticalCss').notifyCandidateChanged();
        }



		function createPreparationWorkId() {
			return window.crypto && typeof window.crypto.randomUUID === 'function'
				? window.crypto.randomUUID()
				: Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
		}

		async function persistFirstRunWizard(action, payload) {
			const body = Object.assign({ action: action }, payload || {});
			const command = firstRunWizardCommandRef.current;
			if (command) {
				if (body.preparationId) { command.preparationId = String(body.preparationId); }
				else { body.preparationId = command.preparationId; }
				// This checkpoint also records the selected new command if its initial save failed.
				if (action === 'progress' && command.needsStart) { body.action = 'start'; }
			}
			const submittedId = String(body.preparationId || '');
			if (['start', 'progress', 'fail'].indexOf(action) !== -1) {
				// These checkpoints describe this execution's actual progress.
				// Losing their durable write must not make Next repeat its work.
				const checkpoint = { status: 'in_progress' };
				if (submittedId) { checkpoint.preparation_id = submittedId; }
				Object.entries({ currentStep: 'current_step', completedSteps: 'completed_steps', warmScope: 'warm_scope',
					configurationSteps: 'configuration_steps',
					configurationChoices: 'configuration_choices',
					javascriptStatus: 'javascript_status', javascriptNotice: 'javascript_notice',
					javascriptScanState: 'javascript_scan', warmCrawlerState: 'warm_crawler',
					lastError: 'last_error', lastErrorPhase: 'last_error_phase' }).forEach(([field, stateField]) => {
					if (Object.prototype.hasOwnProperty.call(body, field)) { checkpoint[stateField] = body[field]; }
				});
				if (body.lastError === '' && !Object.prototype.hasOwnProperty.call(body, 'lastErrorPhase')) { checkpoint.last_error_phase = ''; }
				setFirstRunWizardExecutionState(current => firstRunWizardCommandRef.current === command && (!command || command.preparationId === submittedId)
					? Object.assign({}, current || firstRunWizardStoredState || {}, checkpoint) : current);
			}
			const response = await apiRequest('setup_wizard_update', body);
			if (!response || response.success !== true || !response.state) {
				throw new Error(__('UltraCache could not save the setup wizard state.', 'ultracache'));
			}
			setFirstRunWizardState(response.state);
			if (firstRunWizardCommandRef.current === command
				&& (!command || command.preparationId === submittedId)
				&& (!submittedId || response.state.preparation_id === submittedId)) {
				if (command) { command.needsStart = false; }
				setFirstRunWizardExecutionState(response.state);
			}
			return response.state;
		}

		async function loadFirstRunWizardPlan(resumeState = null) {
			setFirstRunWizardPlanBusy(true);
			setFirstRunWizardPlanError('');
			try {
				let externalCacheDetection = null;
				let externalCacheDetectionWarning = '';
				const resumingAnalyzedRun = resumeState && Array.isArray(resumeState.completed_steps)
					&& resumeState.completed_steps.indexOf('analyze') !== -1;
				// Resume uses the saved analysis. Fresh analysis and an untouched
				// welcome step still run discovery through the original endpoint.
				if (!resumingAnalyzedRun) {
					try {
						externalCacheDetection = await apiRequest('external_caches_redetect', {});
						if (externalCacheDetection && externalCacheDetection.layers) {
							applyDashboardPayload({ externalCaches: externalCacheDetection });
						}
						if (externalCacheDetection && externalCacheDetection.success === false) {
							externalCacheDetectionWarning = String(externalCacheDetection.message || __('Cache detection failed.', 'ultracache'));
						}
					} catch (detectionError) {
						externalCacheDetectionWarning = detectionError && detectionError.message
							? String(detectionError.message)
							: __('Cache detection failed.', 'ultracache');
					}
				}

				const response = await apiRequest('setup_plan');
				if (!response || response.success !== true || response.readOnly !== true) {
					throw new Error(__('UltraCache returned an invalid setup plan.', 'ultracache'));
				}
				response.analysis = Object.assign({}, response.analysis || {}, {
					externalCaches: externalCacheDetection,
					warnings: externalCacheDetectionWarning ? [externalCacheDetectionWarning] : [],
				});
				setFirstRunWizardPlan(response);
				const currentSettings = settingsRef.current || {};
				const savedChoices = resumeState && resumeState.configuration_choices || {};
                setWizardCompareFrontend(savedChoices.compareFrontend !== false);
				setWizardServiceScreen(savedChoices.serviceScreen || 'choices');
				setWizardServiceSelection({ 'object-cache': !!savedChoices.setupObjectCache, varnish: !!savedChoices.setupVarnish, litespeed: !!savedChoices.setupLiteSpeed });
				wizardChoicesChangedRef.current = { javascript: false, objectCache: false, varnish: false, liteSpeed: false };
				if (resumeState) {
					// Older saved runs did not record this choice; require a selection instead of guessing.
					setWizardWarmScope(['homepage', 'homepage_menu', 'full_site'].indexOf(resumeState.warm_scope) !== -1 ? resumeState.warm_scope : '');
					setFirstRunWizardJavascriptNotice(String(resumeState.javascript_notice || ''));
					const resumeUsesSpeedStrategy = String(currentSettings.javascriptStrategy || '').toLowerCase() === 'delay'
						&& String(currentSettings.delayedLocalJsAutoStart || '').toLowerCase() === 'infinite';
					const currentChoice = resumeUsesSpeedStrategy ? 'speed' : 'user_experience';
					setWizardJavascriptStrategyChoice(savedChoices.javascriptStrategyChoice || currentChoice);
					wizardChoicesChangedRef.current.javascript = !!savedChoices.javascriptStrategyChoice && savedChoices.javascriptStrategyChoice !== currentChoice;
				}
				const recommendations = response.recommendations && typeof response.recommendations === 'object' ? response.recommendations : {};
				const objectCacheRecommendation = recommendations.objectCache && typeof recommendations.objectCache === 'object' ? recommendations.objectCache : {};
				const warmupRecommendation = recommendations.warmup && typeof recommendations.warmup === 'object' ? recommendations.warmup : {};
				const validBackends = (typeof getObjectCacheBackendChoices === 'function' ? getObjectCacheBackendChoices() : []).map((choice) => String(choice.value || ''));
				validBackends.push('external');
				const currentBackend = String(currentSettings.objectCacheBackend || '').toLowerCase();
				const recommendedBackend = String(objectCacheRecommendation.backend || '').toLowerCase();
				const selectedBackend = savedChoices.objectCacheBackend || (resumeState && !currentSettings.objectCacheEnabled
					? 'external'
					: (validBackends.indexOf(currentBackend) !== -1 && !!currentSettings.objectCacheEnabled
						? currentBackend
						: (validBackends.indexOf(recommendedBackend) !== -1 ? recommendedBackend : (validBackends[0] || ''))));
				if (savedChoices.objectCacheBackend) {
					wizardChoicesChangedRef.current.objectCache = selectedBackend !== (currentSettings.objectCacheEnabled ? currentBackend : 'external');
				}
				setWizardObjectCacheBackend(selectedBackend);
				if (selectedBackend !== 'external') { setRedisForm(current => Object.assign({}, current, { objectCacheBackend: selectedBackend })); }
				const external = response.capabilities && response.capabilities.externalCache || {};
				const useVarnish = typeof savedChoices.varnishEnabled === 'boolean' ? savedChoices.varnishEnabled : (!!currentSettings.varnishCliEnabled || !!(external.varnish && external.varnish.detected));
				const useLiteSpeed = typeof savedChoices.liteSpeedEnabled === 'boolean' ? savedChoices.liteSpeedEnabled : (!!currentSettings.liteSpeedCacheEnabled || !!(external.litespeed && external.litespeed.detected));
				setWizardVarnishEnabled(useVarnish); setWizardLiteSpeedEnabled(useLiteSpeed);
				setVarnishForm(current => Object.assign({}, current, { varnishCliEnabled: useVarnish }));
				wizardChoicesChangedRef.current.varnish = useVarnish !== !!currentSettings.varnishCliEnabled;
				wizardChoicesChangedRef.current.liteSpeed = useLiteSpeed !== !!currentSettings.liteSpeedCacheEnabled;
				setWizardMenuLocation(String(currentSettings.warmMenuLocation || warmupRecommendation.menuLocation || ''));
				setWizardMenuDepth(String(currentSettings.warmMenuDepth || warmupRecommendation.menuDepth || '1'));
				setWizardFullSiteSources(typeof currentSettings.warmFullSiteSources !== 'undefined'
					? String(currentSettings.warmFullSiteSources || '')
					: (Array.isArray(warmupRecommendation.fullSiteSources) ? warmupRecommendation.fullSiteSources.join(',') : ''));
				try {
					const resumeStep = resumeState ? String(resumeState.current_step || '') : '';
					const resumableStep = ['prepare', 'javascript', 'verify'].indexOf(resumeStep) !== -1 ? resumeStep : 'configure';
					// Independent phases can finish after an earlier phase failed.
					// Preserve those actual results instead of recreating a prefix
					// from current_step and losing completed work on every Resume.
					const completedSteps = Array.from(new Set(['analyze'].concat(Array.isArray(resumeState && resumeState.completed_steps) ? resumeState.completed_steps : [])));
					const command = firstRunWizardCommandRef.current;
					if ((command && !command.applyRequested) || resumingAnalyzedRun) {
						// Opening an analyzed run only restores its view; Finish records any missing checkpoint.
						setFirstRunWizardExecutionState(current => firstRunWizardCommandRef.current === command
							? Object.assign({}, current || resumeState, { current_step: resumableStep, completed_steps: completedSteps }) : current);
					} else {
						await persistFirstRunWizard('progress', {
							currentStep: resumableStep,
							completedSteps: completedSteps,
							lastError: String(resumeState && resumeState.last_error || ''),
						});
					}
				} catch (stateError) {
					pushToast({ type: 'error', text: stateError && stateError.message ? stateError.message : __('Setup progress could not be saved.', 'ultracache') });
				}
				return response;
			} catch (error) {
				const message = error && error.message ? error.message : __('The website could not be analyzed.', 'ultracache');
				reportNonFatalAdminError('wizard.analysis', error, { severity: 'error' });
				setFirstRunWizardPlan(null);
				setFirstRunWizardPlanError(message);
				return null;
			} finally {
				setFirstRunWizardPlanBusy(false);
			}
		}

		function resetFirstRunWizardTransientUi() {
			wizardVarnishVerificationRef.current = null;
			wizardChoicesChangedRef.current = { javascript: false, objectCache: false, varnish: false, liteSpeed: false };
			setFirstRunWizardApplyComplete(false);
			setFirstRunWizardProgress([]);
			setFirstRunWizardJavascriptNotice('');
			setupMediaSkipRequestedRef.current = false;
			setSetupMediaSkipRequested(false);
			setSetupMediaStepActive(false);
			setWizardJavascriptStrategyChoice('user_experience');
            setWizardCompareFrontend(true);
			setWizardObjectCacheBackend('');
			setWizardServiceScreen('choices'); setWizardServiceSelection({});
			setWizardWarmScope('homepage');
			setWizardMenuLocation('');
			setWizardMenuDepth('1');
			setWizardFullSiteSources('');
			setFirstRunWizardPlan(null);
			setFirstRunWizardPlanError('');
		}

		async function startFirstRunWizard() {
			if (firstRunWizardPlanBusy || firstRunWizardApplying) {
				return;
			}
			resetFirstRunWizardTransientUi();
			const preparationId = createPreparationWorkId();
			firstRunWizardCommandRef.current = { preparationId, needsStart: true, applyRequested: false };
			// This is the selected execution, kept distinct from the observed durable snapshot.
			setFirstRunWizardExecutionState({
				status: 'in_progress', current_step: 'analyze', completed_steps: [],
				last_error: '', last_error_phase: '', warm_scope: 'homepage',
				javascript_status: 'not_run', javascript_notice: '', javascript_scan: {}, warm_crawler: {},
				preparation_id: preparationId, updated_at: '',
			});
			// Read-only analysis needs no state write. Next records the selected command
			// together with its first real Apply checkpoint.
			await loadFirstRunWizardPlan();
		}

		async function resumeFirstRunWizard() {
			if (firstRunWizardPlanBusy || firstRunWizardApplying || !setupWizardCanResume) {
				return;
			}
			const resumeState = Object.assign({}, firstRunWizardState || {});
			if (!firstRunWizardCommandRef.current) {
				firstRunWizardCommandRef.current = { preparationId: resumeState.preparation_id || createPreparationWorkId(), needsStart: false, applyRequested: false };
			}
			if (resumeState.status === 'completed' && runtimeSiteScanHasPendingWork(resumeState.javascript_scan)) {
				resumeState.status = 'in_progress'; resumeState.current_step = 'verify';
			}
			resetFirstRunWizardTransientUi();
			setFirstRunWizardExecutionState(resumeState);
			try {
				await loadFirstRunWizardPlan(resumeState);
			} catch (error) {
				setFirstRunWizardPlanError(error && error.message ? error.message : __('The setup wizard could not be resumed.', 'ultracache'));
			}
		}

		function closeFirstRunWizard() {
			if (firstRunWizardApplying) {
				return;
			}
			setFirstRunWizardOpen(false);
		}

		function updateSetupProgress(setter, item) {
			if (!item || !item.phase) {
				return;
			}
			setter((current) => {
				const next = Array.isArray(current) ? current.slice() : [];
				const index = next.findIndex((entry) => entry && entry.phase === item.phase);
				if (index === -1) {
					next.push(item);
				} else {
					next[index] = item;
				}
				return next;
			});
		}

		function cssBundleExclusionLineCovers(existingLine, targetLine) {
			const existing = String(existingLine || '').trim().toLowerCase();
			const target = String(targetLine || '').trim().toLowerCase();
			if (!existing || !target) {
				return false;
			}
			return existing === target || target.indexOf(existing) !== -1 || existing.indexOf(target) !== -1;
		}

		function selectAutomaticCssBundleExclusions(profile, currentValue, limit = 2) {
			const cssBundle = profile && profile.cssBundle && typeof profile.cssBundle === 'object' ? profile.cssBundle : {};
			const sourceTop = Array.isArray(cssBundle.sourceTop) ? cssBundle.sourceTop : [];
			const existingLines = normalizeSettingListLines(currentValue);
			const maxItems = Math.max(0, Math.min(2, Number(limit || 0)));
			const eligible = sourceTop
				.filter((item) => {
					if (!item || item.generatedOutputOnly) {
						return false;
					}
					const bytes = Math.max(0, Number(item.bytes || 0));
					const suggestion = String(item.suggestedExclusion || '').trim();
					if (bytes <= 51200 || !suggestion) {
						return false;
					}
					return !existingLines.some((existing) => cssBundleExclusionLineCovers(existing, suggestion));
				})
				.map((item) => Object.assign({}, item, {
					bytes: Math.max(0, Number(item.bytes || 0)),
					type: String(item.type || '').toLowerCase(),
					suggestedExclusion: String(item.suggestedExclusion || '').trim(),
				}))
				.sort((left, right) => {
					if (right.bytes !== left.bytes) {
						return right.bytes - left.bytes;
					}
					return String(left.suggestedExclusion).localeCompare(String(right.suggestedExclusion));
				});

			if (!maxItems || !eligible.length) {
				return [];
			}

			const selected = eligible.slice(0, maxItems);
			const largestTheme = eligible.find((item) => item.type === 'theme');
			if (largestTheme && !selected.some((item) => item.type === 'theme')) {
				if (selected.length < maxItems) {
					selected.push(largestTheme);
				} else if (selected.length) {
					selected[selected.length - 1] = largestTheme;
				}
			}

			const deduped = [];
			selected.forEach((item) => {
				if (!deduped.some((existing) => cssBundleExclusionLineCovers(existing.suggestedExclusion, item.suggestedExclusion))) {
					deduped.push(item);
				}
			});
			return deduped.slice(0, maxItems);
		}

		async function applyAutomaticCssBundleExclusionsAfterInitialWarm(onProgress, workOptions = {}) {
			const report = (phase, state, message) => {
				if (typeof onProgress === 'function') {
					onProgress({ phase, state, message });
				}
			};
			const current = settingsRef.current || {};
			if (!current.warmCssBundlesEnabled || !current.homepageCssBundleEnabled) {
				report('prepare_css_exclusions', 'done', __('Automatic CSS Bundle Exclusions skipped because CSS bundle warm-up is disabled.', 'ultracache'));
				return { added: 0, selected: [] };
			}

			const targetUrl = (typeof ultracache !== 'undefined' && ultracache && ultracache.frontendProbeUrl) ? String(ultracache.frontendProbeUrl || '').trim() : '';
			if (!targetUrl) {
				report('prepare_css_exclusions', 'done', __('Automatic CSS Bundle Exclusions skipped because no homepage diagnostics URL was available.', 'ultracache'));
				return { added: 0, selected: [] };
			}

			report('prepare_css_exclusions', 'running', __('Analyzing the generated homepage CSS bundle for large source stylesheets…', 'ultracache'));
			let diagnosticsJob = null;
			try {
				diagnosticsJob = await queueDashboardAction('performance_profile', { mode: 'compact', url: targetUrl }, {
					queued: __('CSS bundle source analysis processing via dashboard…', 'ultracache'),
					success: __('CSS bundle source analysis completed.', 'ultracache'),
					failed: __('CSS bundle source analysis failed.', 'ultracache'),
					runningLabel: __('Analyzing CSS bundle sources…', 'ultracache'),
				}, 'setup_auto_css_exclusions', undefined, Object.assign({}, workOptions, { propagateError: true }));
			} catch (error) {
				reportNonFatalAdminError('wizard.prepare_css_exclusions', error, { severity: 'error' });
				report('prepare_css_exclusions', 'warning', __('CSS bundle source analysis was unavailable; existing CSS Bundle Exclusions were preserved.', 'ultracache'));
				return { added: 0, selected: [] };
			}
			const result = diagnosticsJob && diagnosticsJob.result ? diagnosticsJob.result : {};
			const profile = result && result.performanceProfile ? result.performanceProfile : null;
			const cssBundle = profile && profile.cssBundle ? profile.cssBundle : null;
			if (!profile || !cssBundle || !cssBundle.fileExists || !Array.isArray(cssBundle.sourceTop) || !cssBundle.sourceTop.length) {
				report('prepare_css_exclusions', 'done', __('No usable generated CSS bundle source data was available; existing CSS Bundle Exclusions were preserved.', 'ultracache'));
				return { added: 0, selected: [] };
			}

			const before = String((settingsRef.current || {}).homepageCssBundleExcludeList || '');
			const existingCount = normalizeSettingListLines(before).length;
			const remainingSlots = Math.max(0, 2 - existingCount);
			if (!remainingSlots) {
				report('prepare_css_exclusions', 'done', __('CSS Bundle Exclusions already contains two or more entries; automatic setup preserved the existing list without adding more.', 'ultracache'));
				return { added: 0, selected: [] };
			}
			const selected = selectAutomaticCssBundleExclusions(profile, before, remainingSlots);
			if (!selected.length) {
				report('prepare_css_exclusions', 'done', __('No additional CSS source larger than 50 KB qualified for automatic bundle exclusion.', 'ultracache'));
				return { added: 0, selected: [] };
			}

			const additions = selected.map((item) => item.suggestedExclusion);
			const lines = normalizeSettingListLines(before);
			additions.forEach((line) => {
				if (!lines.some((existing) => cssBundleExclusionLineCovers(existing, line))) {
					lines.push(line);
				}
			});
			const nextValue = lines.join('\n');
			if (nextValue === normalizeSettingListLines(before).join('\n')) {
				report('prepare_css_exclusions', 'done', __('The selected large CSS sources were already covered by existing CSS Bundle Exclusions.', 'ultracache'));
				return { added: 0, selected: [] };
			}

			report('prepare_css_exclusions', 'running', sprintfSetupMessage(__('Appending %d large CSS Bundle Exclusion(s) and rebuilding the homepage bundle…', 'ultracache'), additions.length));
			const saved = await queueSettingsPatch({ homepageCssBundleExcludeList: nextValue }, { preserveConfiguredInfrastructure: true });
			if (!saved || saved.success === false) {
				throw new Error(saved && saved.message ? String(saved.message) : __('Automatic CSS Bundle Exclusions could not be saved.', 'ultracache'));
			}

			const purgeJob = await queueDashboardAction('purge_all', {}, {
				queued: __('CSS exclusion cache purge processing via dashboard…', 'ultracache'),
				success: __('Cache cleared for CSS bundle rebuild.', 'ultracache'),
				failed: __('Failed to clear cache for CSS bundle rebuild.', 'ultracache'),
			}, 'setup_auto_css_exclusions_purge', undefined, Object.assign({}, workOptions, { propagateError: true }));
			if (!purgeJob || purgeJob.status !== 'done') {
				throw new Error(__('Automatic CSS exclusion cache purge did not complete.', 'ultracache'));
			}

			const rewarmCompleted = await warmupController.warmFrontpageHtmlCss(Object.assign({}, workOptions, { wizardWorkKey: 'setup_auto_css_exclusions_rewarm' }));
			if (!rewarmCompleted) {
				throw new Error(__('Homepage CSS bundle rebuild did not complete after automatic exclusions.', 'ultracache'));
			}

			report('prepare_css_exclusions', 'done', sprintfSetupMessage(__('Added %d automatic CSS Bundle Exclusion(s) and rebuilt the homepage CSS bundle.', 'ultracache'), additions.length));
			return { added: additions.length, selected };
		}

		function tagSetupWizardPhaseError(error, phase) {
			const tagged = error instanceof Error ? error : new Error(String(error || __('Setup Wizard phase failed.', 'ultracache')));
			if (!tagged.ultracacheWizardPhase) {
				tagged.ultracacheWizardPhase = String(phase || '');
			}
			return tagged;
		}

		async function runSetupWizardPhase(phase, callback) {
			try {
				return await callback();
			} catch (error) {
				throw tagSetupWizardPhaseError(error, phase);
			}
		}

		function isExplicitMediaBackgroundPauseError(error) {
			const data = error && error.data && typeof error.data === 'object' ? error.data : {};
			return String(data.reason || data.pauseReason || '') === 'background_paused';
		}

		async function prepareWebsiteAfterOptimalSettings(onProgress, options = {}) {
			const failures = [];
			const workOptions = { wizardWorkId: String(options.workId || ''), propagateError: true };
			const report = (phase, state, message) => {
				if (typeof onProgress === 'function') {
					onProgress({ phase, state, message });
				}
			};
			const attempt = async (phase, callback) => {
				try { await runSetupWizardPhase(phase, callback); }
				catch (error) {
					failures.push({ phase, error });
					if (typeof options.onFailure === 'function') { options.onFailure({ phase, error }); }
					else { reportNonFatalAdminError('wizard.' + phase, error, { severity: 'error' }); }
					report(phase, 'warning', String(error && error.message || error));
				}
			};

			report('prepare_flush', 'running', __('Checking the cache-clear step…', 'ultracache'));
			await attempt('prepare_flush', async function () {
				const purgeJob = await queueDashboardAction('purge_all', {}, {
					queued: __('Processing the setup cache-clear step…', 'ultracache'),
					success: __('All cache layers cleared.', 'ultracache'),
					reused: __('Previous cache clear retained. No new Flush was run.', 'ultracache'),
					failed: __('Failed to flush all cache layers.', 'ultracache'),
				}, 'setup_prepare_purge_all', undefined, Object.assign({}, workOptions, { propagateError: true }));
				if (!purgeJob || purgeJob.status !== 'done') {
					throw new Error(__('Automatic cache flush did not complete.', 'ultracache'));
				}
				report('prepare_flush', 'done', purgeJob.reused
					? __('Previous cache clear retained. No new Flush was run.', 'ultracache')
					: __('All cache layers cleared.', 'ultracache'));
			});

			report('prepare_homepage', 'running', __('Warming the homepage…', 'ultracache'));
			await attempt('prepare_homepage', async function () {
				const useCssWarm = !!(settingsRef.current && settingsRef.current.warmCssBundlesEnabled);
				const completed = useCssWarm
					? await warmupController.warmFrontpageHtmlCss(workOptions)
					: await warmupController.warmFrontpageHtml(workOptions);
				if (!completed) {
					throw new Error(__('Automatic homepage warm did not complete.', 'ultracache'));
				}
				report('prepare_homepage', 'done', __('Homepage warmed.', 'ultracache'));
			});

			await attempt('prepare_css_exclusions', async function () {
				await applyAutomaticCssBundleExclusionsAfterInitialWarm(onProgress, workOptions);
			});

			let mediaSessionToken = '';
			try {
				await attempt('prepare_media', async function () {
					try {
						mediaSessionToken = await beginManualMediaSession('', String(options.workId || ''),
							message => report('prepare_media', 'running', message));
					} catch (error) {
						if (!isExplicitMediaBackgroundPauseError(error)) { throw error; }
						report('prepare_media', 'warning', __('Homepage image conversion skipped because media background work is paused by an administrator.', 'ultracache'));
						return;
					}
					report('prepare_media', 'running', __('Converting homepage images live…', 'ultracache'));
					if (typeof options.onMediaStepState === 'function') {
						options.onMediaStepState(true);
					}
					const homepageMedia = await runHomepageMediaPhase({
						manualSessionToken: mediaSessionToken,
						shouldSkip: typeof options.shouldSkipMedia === 'function' ? options.shouldSkipMedia : function () { return false; },
						onProgress: function (homepage) {
							const total = Math.max(0, Number(homepage.total || 0));
							const completed = Math.max(0, Number(homepage.completed || 0));
							report('prepare_media', 'running', total > 0
								? sprintfSetupMessage(__('Converting homepage images live… %1$d/%2$d', 'ultracache'), completed, total)
								: __('Checking homepage images…', 'ultracache'));
						},
					});
					if (homepageMedia && homepageMedia.skipped) {
						report('prepare_media', 'done', __('Homepage image conversion skipped. Remaining media was left untouched.', 'ultracache'));
					} else if (homepageMedia && homepageMedia.success === false) {
						throw new Error(homepageMedia.message || __('Homepage media finished with failed files. See Error History and Retry failed media after repairing the source.', 'ultracache'));
					} else {
						report('prepare_media', 'done', __('Homepage media check complete. No pending images remain.', 'ultracache'));
					}
				});
			} finally {
				if (mediaSessionToken) {
					await attempt('prepare_media', () => endManualMediaSession(mediaSessionToken, false, (error) => { throw error; }));
				}
				if (typeof options.onMediaStepState === 'function') {
					options.onMediaStepState(false);
				}
			}

			return { success: !failures.length, failures };
		}

		async function finalizeWebsiteAfterOptimalSettings(onProgress, options = {}) {
			const failures = [];
			const report = (phase, state, message) => {
				if (typeof onProgress === 'function') { onProgress({ phase, state, message }); }
			};
			const attempt = async (phase, operation) => {
				try { await runSetupWizardPhase(phase, operation); }
				catch (error) {
					failures.push({ phase, error });
					if (typeof options.onFailure === 'function') { options.onFailure({ phase, error }); }
					else { reportNonFatalAdminError('wizard.' + phase, error, { severity: 'error' }); }
					report(phase, 'warning', String(error && error.message || error));
				}
			};
			// Media and scanner settings can clear the early discovery warm.
			// Reuse its real output when present; otherwise execute the same warm
			// after the last mutation. Menu/full-site warm belongs here as well.
			report('prepare_homepage', 'running', __('Preparing homepage cache with the final settings…', 'ultracache'));
			await attempt('prepare_homepage', async () => {
				const workOptions = { wizardWorkId: String(options.workId || ''), propagateError: true };
				const useCssWarm = !!(settingsRef.current && settingsRef.current.warmCssBundlesEnabled);
				const completed = useCssWarm
					? await warmupController.warmFrontpageHtmlCss(workOptions)
					: await warmupController.warmFrontpageHtml(workOptions);
				if (!completed) { throw new Error(__('Final homepage warm did not complete. Resume setup to retry.', 'ultracache')); }
				report('prepare_homepage', 'done', __('Homepage cache prepared with the final settings.', 'ultracache'));
			});

			const warmScope = ['homepage', 'homepage_menu', 'full_site'].indexOf(String(options.warmScope || 'homepage')) !== -1
				? String(options.warmScope || 'homepage')
				: 'homepage';
			const crawlerContinuation = { workId: String(options.workId || ''), resumeState: options.warmCrawlState, onCheckpoint: options.onWarmCrawlCheckpoint };

			if (warmScope === 'homepage_menu') {
				if (hasMenuWarmScope(Object.assign({}, settingsRef.current || {}, options.warmScopeSettings || {}))) {
					report('prepare_menu', 'running', __('Warming the configured menu…', 'ultracache'));
					await attempt('prepare_menu', async function () {
						let completed;
						if (settingsRef.current && settingsRef.current.warmCssBundlesEnabled) {
							completed = await warmupController.startMenuWarmingWithFrontpageCss(false, options.warmScopeSettings, crawlerContinuation);
						} else {
							completed = await warmupController.startMenuWarming(false, options.warmScopeSettings, crawlerContinuation);
						}
						if (completed !== true) {
							throw new Error(__('Configured menu warm did not complete. Resume setup to retry.', 'ultracache'));
						}
						report('prepare_menu', 'done', __('Configured menu warm completed.', 'ultracache'));
					});
				} else {
					report('prepare_menu', 'done', __('No configured menu scope was available; menu warm was skipped.', 'ultracache'));
				}
			} else {
				report('prepare_menu', 'done', warmScope === 'homepage'
					? __('Menu warm skipped by Wizard selection.', 'ultracache')
					: __('Full Site selected; the existing full-site warm-up flow will use its configured sources.', 'ultracache'));
			}

			if (warmScope === 'full_site') {
				report('prepare_full_site', 'running', __('Starting or resuming the existing full-site warm-up…', 'ultracache'));
				await attempt('prepare_full_site', async function () {
					let completed;
					if (settingsRef.current && settingsRef.current.warmCssBundlesEnabled) {
						completed = await warmupController.startWarmingAllWithFrontpageCss(false, options.warmScopeSettings, crawlerContinuation);
					} else {
						completed = await warmupController.startWarming(false, options.warmScopeSettings, crawlerContinuation);
					}
					if (completed !== true) {
						throw new Error(__('Full-site warm-up did not complete. Resume setup to retry.', 'ultracache'));
					}
					report('prepare_full_site', 'done', __('Full-site warm-up completed.', 'ultracache'));
				});
			} else {
				report('prepare_full_site', 'done', __('Full-site warm-up skipped by Wizard selection.', 'ultracache'));
			}

			return { success: !failures.length, failures };
		}


		function sprintfSetupMessage(template, ...values) {
			let sequentialIndex = 0;
			return String(template || '').replace(/%(?:(\d+)\$)?[ds]/g, (match, position) => {
				const valueIndex = position ? Math.max(0, Number(position) - 1) : sequentialIndex++;
				return typeof values[valueIndex] === 'undefined' ? match : String(values[valueIndex]);
			});
		}

		async function prepareBrowserRuntimeScanStrategySafeguards() {
			await syncQueuedSettingsBeforeAction();
			const strategy = normalizeJavascriptStrategy((settingsRef.current || {}).javascriptStrategy);
			const state = await apiRequest('runtime_js_scan_strategy_state', {
				javascriptStrategy: strategy,
				commit: false,
			});

			const changed = !!(state && state.changed);
			if (normalizeJavascriptStrategy((settingsRef.current || {}).javascriptStrategy) !== strategy) {
				throw new Error('JavaScript Strategy changed while preparing Runtime Scan. Please retry the scan.');
			}

			await apiRequest('runtime_js_scan_strategy_state', {
				javascriptStrategy: strategy,
				commit: true,
			});
			const currentSettings = settingsRef.current || {};
			if (normalizeJavascriptStrategy(currentSettings.javascriptStrategy) !== strategy) {
				throw new Error('JavaScript Strategy changed while preparing Runtime Scan. Please retry the scan.');
			}

			if (changed) {
				pushToast({
					type: 'info',
					text: 'JavaScript Strategy changed from ' + String(state.previous || 'unknown') + ' to ' + strategy + '. Runtime Scan will use the currently saved JavaScript safeguard lists.',
				});
			}

			return {
				changed: changed,
				previousStrategy: state && state.previous ? String(state.previous) : '',
				javascriptStrategy: strategy,
				exclusionValue: String(currentSettings.deferJsExcludeList || ''),
				forceValue: String(currentSettings.deferJsForceList || ''),
				delayValue: String(currentSettings.delaySafeThirdPartyJsPatterns || ''),
			};
		}

		async function readRuntimeScanSafeguards() {
			const current = await apiRequest('read_settings');
			return { exclusionValue: String(current.deferJsExcludeList || ''), forceValue: String(current.deferJsForceList || ''), delayValue: String(current.delaySafeThirdPartyJsPatterns || '') };
		}

		async function runJavascriptPostInstallAssistant(onProgress, continuation) {
			const scanContinuation = continuation || {};
			setWizardVarnishDialog(current => Object.assign({}, current, { open: false }));
			setWizardRuntimeDialog({ open: true, busy: true, percent: 0, target: null, status: __('Preparing Runtime Scan…', 'ultracache') });
			let settingsChanged = false;
			const report = (phase, state, message) => {
				if (typeof onProgress === 'function') {
					onProgress({ phase, state, message });
				}
			};
			const defaultScanUrl = sanitizeRuntimeJsScanDisplayUrl(String(frontendProbeUrl || '/')) || '/';
			const currentSettings = settingsRef.current || {};
			report('js_runtime_scan', 'running', __('Running automatic JavaScript compatibility repair…', 'ultracache'));

			let siteOutcome = null;
			try {
				siteOutcome = await runRuntimeSiteScanAction({
					resumeState: scanContinuation.resumeState,
					onCheckpoint: scanContinuation.onCheckpoint,
					readSafeguards: readRuntimeScanSafeguards,
					manualScanUrl: '',
					defaultScanUrl,
					scanContext: 'anonymous',
					preferDeferForAmbiguous: true,
					exclusionValue: String(currentSettings.deferJsExcludeList || ''),
					forceValue: String(currentSettings.deferJsForceList || ''),
					delayValue: String(currentSettings.delaySafeThirdPartyJsPatterns || ''),
					delayEnabled: !!currentSettings.delaySafeThirdPartyJsEnabled,
					prepareStrategySafeguards: prepareBrowserRuntimeScanStrategySafeguards,
					scan: runBrowserRuntimeJsScanForUrl,
					runFixer: async function(consoleText, scanUrl, scanContext, statusPrefix, runtimeScripts, workId, onJob, sourceSearchId) {
						const response = await requestRuntimeJsConsoleFixer(consoleText, scanUrl, scanContext, runtimeScripts || [], onJob, { workId, sourceSearchId });
						const job = response && response.jsDiagnosticQueue ? response.jsDiagnosticQueue : null;
						return job && job.result && job.result.dashboardScan ? job.result.dashboardScan : null;
					},
					saveSafeguards: async function(nextState) {
						const state = nextState && typeof nextState === 'object' ? nextState : {};
						const patch = {
							deferJsExcludeList: String(state.exclusionValue || ''),
							deferJsForceList: String(state.forceValue || ''),
							delaySafeThirdPartyJsPatterns: String(state.delayValue || ''),
						};
						const changed = Object.keys(patch).some(key => String((settingsRef.current || {})[key] || '') !== patch[key]);
						const result = await queueSettingsPatch(patch, { preserveConfiguredInfrastructure: true, runtimeJsScanDecision: state.decision || null });
						settingsChanged = settingsChanged || changed;
						return result;
					},
					onStatus: function(message) {
						setWizardRuntimeDialog(current => Object.assign({}, current, { status: String(message || '') }));
						report('js_runtime_scan', 'running', String(message || ''));
					},
					onProgress: progress => setWizardRuntimeDialog(current => Object.assign({}, current, { percent: progress.percent })),
					onTargetStart: meta => setWizardRuntimeDialog(current => Object.assign({}, current, { target: {
						label: meta.target.label, url: meta.target.url, number: meta.targetNumber, count: meta.targetCount,
					} })),
				});
			} catch (error) {
				const reason = error && error.message ? String(error.message) : __('Runtime Scanner was unavailable.', 'ultracache');
				reportNonFatalAdminError('wizard.javascript-check', error, { severity: 'error' });
				const notice = __('Runtime Scanner could not complete automatic verification. Setup continued.', 'ultracache') + ' ' + reason;
				setWizardRuntimeDialog(current => Object.assign({}, current, { busy: false, status: notice }));
				report('js_runtime_scan', 'warning', notice);
				return {
					available: false,
					settingsChanged,
					passes: 0,
					totalAdded: 0,
					residualRuntimeErrors: 0,
					residualErrors: [],
					runtime: null,
					baseline: null,
					targetCount: 0,
					targetResults: [],
					notice,
					siteOutcome: null,
				};
			}

			const residual = Math.max(0, Number(siteOutcome && siteOutcome.residualRuntimeErrors || 0));
			const residualErrors = [];
			(Array.isArray(siteOutcome && siteOutcome.targetOutcomes) ? siteOutcome.targetOutcomes : []).forEach((record) => {
				const target = record && record.target && typeof record.target === 'object' ? record.target : {};
				const outcome = record && record.outcome && typeof record.outcome === 'object' ? record.outcome : null;
				const targetResidual = Math.max(0, Number(outcome && outcome.residualRuntimeErrors || 0));
				const errors = outcome && outcome.result && Array.isArray(outcome.result.errors) ? outcome.result.errors : [];
				errors.slice(0, targetResidual).forEach((item) => {
					residualErrors.push({
						message: String(item && item.message ? item.message : '').trim().slice(0, 320),
						source: String(item && item.source ? item.source : '').trim().slice(0, 500),
						target: String(target.label || 'Page'),
					});
				});
			});
			const notice = siteOutcome && siteOutcome.summaryState === 'warning'
				? String(siteOutcome.summaryMessage || __('Runtime Scanner completed with warnings.', 'ultracache'))
				: '';
			const summaryMessage = siteOutcome && siteOutcome.summaryMessage
				? String(siteOutcome.summaryMessage)
				: __('Runtime Site Scan completed.', 'ultracache');
			report('js_runtime_scan', notice ? 'warning' : 'done', summaryMessage);
			setWizardRuntimeDialog(current => Object.assign({}, current, { busy: false, status: summaryMessage }));
			return {
				available: !(siteOutcome && (siteOutcome.failedCount || siteOutcome.measurementFailureCount)),
				settingsChanged,
				passes: Math.max(0, Number(siteOutcome && siteOutcome.passes || 0)),
				totalAdded: Math.max(0, Number(siteOutcome && siteOutcome.totalAdded || 0)),
				residualRuntimeErrors: residual,
				residualErrors,
				runtime: siteOutcome && siteOutcome.mergedFixerScan ? siteOutcome.mergedFixerScan : null,
				baseline: null,
				targetCount: Array.isArray(siteOutcome && siteOutcome.targets) ? siteOutcome.targets.length : 0,
				targetResults: Array.isArray(siteOutcome && siteOutcome.targetResults) ? siteOutcome.targetResults.slice() : [],
				notice,
				siteOutcome,
			};
		}


		function getWizardConfigurationChoices() {
			return { javascriptStrategyChoice: wizardJavascriptStrategyChoice, compareFrontend: wizardCompareFrontend, objectCacheBackend: wizardObjectCacheBackend,
				varnishEnabled: wizardVarnishEnabled, liteSpeedEnabled: wizardLiteSpeedEnabled,
				serviceScreen: wizardServiceScreen, setupObjectCache: !!wizardServiceSelection['object-cache'],
				setupVarnish: !!wizardServiceSelection.varnish, setupLiteSpeed: !!wizardServiceSelection.litespeed };
		}
		function updateWizardObjectCacheField(key, value) {
			wizardChoicesChangedRef.current.objectCache = true;
			setRedisForm(current => Object.assign({}, current, { [key]: value }, key === 'clearRedisPassword' && value ? { redisPassword: '' } : {}));
		}
		async function saveWizardObjectCacheSettings() {
			wizardChoicesChangedRef.current.objectCache = true;
			return saveRedisSettings({ reload: false });
		}
		async function saveWizardVarnishSettings() {
			wizardChoicesChangedRef.current.varnish = true;
			if (isVarnishFormDirty(varnishForm, settingsRef.current || {})) { wizardVarnishVerificationRef.current = null; }
			return saveVarnishSettings();
		}
		async function testWizardVarnish(options = {}) {
			wizardVarnishVerificationRef.current = null;
			return runVarnishTest(Object.assign({}, options, { onResult: result => {
				wizardVarnishVerificationRef.current = result;
				if (typeof options.onResult === 'function') { options.onResult(result); }
			} }));
		}

		async function navigateWizardServiceScreen(next, forward) {
			if (wizardNavigationBusy || firstRunWizardApplying) { return; }
			setWizardNavigationBusy(true);
			try {
				if (forward && wizardServiceScreen === 'object-cache' && isObjectCacheConnectionDirty(redisForm, settingsRef.current || {})) {
					wizardChoicesChangedRef.current.objectCache = true;
					await saveRedisSettings({ reload: false, propagateError: true });
				}
				if (forward && wizardServiceScreen === 'varnish' && isVarnishFormDirty(varnishForm, settingsRef.current || {})) {
					wizardChoicesChangedRef.current.varnish = true; wizardVarnishVerificationRef.current = null;
					await saveVarnishSettings({ propagateError: true });
				}
				if (next === null) { await confirmFirstRunWizard(); return; }
				setWizardServiceScreen(next);
				try {
					await persistFirstRunWizard('progress', { currentStep: 'configure', warmScope: wizardWarmScope,
						configurationChoices: Object.assign({}, getWizardConfigurationChoices(), { serviceScreen: next }) });
				} catch (error) { reportNonFatalAdminError('wizard.service-navigation', error, { severity: 'error', userVisible: true, pushToast }); }
			} catch (error) { /* The existing settings action reports the real save failure. */ }
			finally { setWizardNavigationBusy(false); }
		}

		async function confirmFirstRunWizard(options = {}) {
			if (firstRunWizardApplying || firstRunWizardPlanBusy || !firstRunWizardPlan) {
				return;
			}
			if (firstRunWizardCommandRef.current) { firstRunWizardCommandRef.current.applyRequested = true; }
			setFirstRunWizardApplying(true);
			setFirstRunWizardApplyComplete(false);
			setFirstRunWizardProgress([]);
			setFirstRunWizardJavascriptNotice('');
			setupMediaSkipRequestedRef.current = false;
			setSetupMediaSkipRequested(false);
			setSetupMediaStepActive(false);
			const currentWizardStep = firstRunWizardState ? String(firstRunWizardState.current_step || '') : '';
			const explicitJavascriptRetry = !!(options && options.javascriptOnly === true && !options.resumeJavascript);
			const resumePreparation = !explicitJavascriptRetry && currentWizardStep === 'prepare';
			const resumeJavascript = !!options.javascriptOnly || currentWizardStep === 'javascript';
			let wizardFailureStep = resumeJavascript ? 'javascript' : (resumePreparation ? 'prepare' : 'configure');
			let wizardFailurePhase = resumeJavascript ? 'js_runtime_scan' : (resumePreparation ? 'prepare_homepage' : 'settings');
			const wizardFailures = [];
			const trackWizardProgress = (item) => {
				if (item && item.phase && String(item.state || '') === 'running') {
					wizardFailurePhase = String(item.phase);
				}
				if (item && ['done', 'complete'].includes(String(item.state || ''))) {
					for (let index = wizardFailures.length - 1; index >= 0; --index) {
						if (wizardFailures[index].phase === item.phase) { wizardFailures.splice(index, 1); }
					}
				}
				updateSetupProgress(setFirstRunWizardProgress, item);
			};
			const completedWizardSteps = new Set(Array.isArray(firstRunWizardState && firstRunWizardState.completed_steps) ? firstRunWizardState.completed_steps : []);
			let configurationSteps = Object.assign({}, firstRunWizardState && firstRunWizardState.configuration_steps || {});
			completedWizardSteps.add('analyze');
			if (completedWizardSteps.has('prepare')) { completedWizardSteps.add('prepare_initial'); }
			let initialPreparationAttempted = false;
			let preparationWorkId = String(firstRunWizardState && firstRunWizardState.preparation_id || '') || createPreparationWorkId();
			const selectedWarmScopeSettings = {
				warmMenuLocation: String(wizardMenuLocation || ''),
				warmMenuDepth: String(wizardMenuDepth || '1'),
				warmFullSiteSources: String(wizardFullSiteSources || ''),
			};
			let javascriptStatus = String(firstRunWizardState && firstRunWizardState.javascript_status || 'not_run');
			let javascriptNotice = String(firstRunWizardState && firstRunWizardState.javascript_notice || '');
			const recordWizardFailure = (step, phase, error) => {
				const message = String(error && error.message || error || __('Setup Wizard failed.', 'ultracache'));
				wizardFailures.push({ step, phase, message });
				reportNonFatalAdminError('wizard.' + phase, error, { severity: 'error', userVisible: true, pushToast });
				trackWizardProgress({ phase, state: 'warning', message });
			};
			const recordWizardDiagnostic = (phase, error) => {
				const message = String(error && error.message || error);
				reportNonFatalAdminError('wizard.' + phase, error, { severity: 'error', userVisible: true, pushToast, toastType: 'warning' });
				trackWizardProgress({ phase, state: 'warning', message });
			};
			const persistWizardProgress = async (payload) => {
				try { return await persistFirstRunWizard('progress', Object.assign({}, payload, { preparationId: preparationWorkId, configurationSteps,
					configurationChoices: getWizardConfigurationChoices() })); }
				catch (error) {
					recordWizardDiagnostic('progress_state_' + String(payload.currentStep || ''), error);
					return null;
				}
			};
			const persistWizardFailures = async () => {
				try {
					await persistFirstRunWizard('progress', {
						preparationId: preparationWorkId,
						currentStep: wizardFailures[0].step,
						completedSteps: Array.from(completedWizardSteps),
						configurationSteps,
						configurationChoices: getWizardConfigurationChoices(),
						lastError: wizardFailures.map(failure => failure.message).join(' | '),
						lastErrorPhase: wizardFailures[0].phase,
						javascriptStatus, javascriptNotice,
					});
				} catch (stateError) {
					reportNonFatalAdminError('wizard.failure-state', stateError, { severity: 'error', userVisible: true, pushToast });
				}
			};
			try {
				const currentSettings = settingsRef.current || {};
				const objectConnectionDirty = wizardObjectCacheBackend !== 'external' && isObjectCacheConnectionDirty(redisForm, currentSettings);
				const varnishConnectionDirty = wizardVarnishEnabled && isVarnishFormDirty(varnishForm, currentSettings);
				const editedChoices = Object.assign({}, wizardChoicesChangedRef.current);
				editedChoices.objectCache = editedChoices.objectCache || objectConnectionDirty;
				editedChoices.varnish = editedChoices.varnish || varnishConnectionDirty;
				const changedPreparedService = [['objectCache', 'object_cache'], ['varnish', 'varnish'], ['liteSpeed', 'page_delivery']]
					.some(([choice, phase]) => editedChoices[choice] && !!configurationSteps[phase]);
				let preparationChanged = false;
				if (editedChoices.javascript && (completedWizardSteps.has('configure') || configurationSteps.settings)) {
					wizardFailurePhase = 'settings';
					const choices = await applyWizardChoices({ javascriptStrategyChoice: wizardJavascriptStrategyChoice,
						applyJavascript: true, applyObjectCache: false });
					(choices.failures || []).forEach(failure => recordWizardFailure('configure', failure.phase, failure.error));
					if (choices.javascriptChanged) { completedWizardSteps.delete('javascript'); }
					preparationChanged = !!choices.javascriptChanged;
				}
				for (const [choice, phase] of [['objectCache', 'object_cache'], ['varnish', 'varnish'], ['liteSpeed', 'page_delivery']]) {
					if (editedChoices[choice]) { delete configurationSteps[phase]; completedWizardSteps.delete('configure'); }
				}
				let objectCacheConfigurationError = null, varnishConfigurationError = null;
				if (objectConnectionDirty) {
					try { await saveRedisSettings({ reload: false, propagateError: true }); }
					catch (error) { objectCacheConfigurationError = error; }
				}
				if (varnishConnectionDirty) {
					try { await saveVarnishSettings({ propagateError: true }); }
					catch (error) { varnishConfigurationError = error; }
				}
				if (changedPreparedService && completedWizardSteps.has('prepare_initial')) {
					// New service settings need a fresh final Warm, while completed
					// media preparation and an unchanged JavaScript scan stay complete.
					preparationWorkId = createPreparationWorkId(); completedWizardSteps.delete('prepare');
				}
				if (!resumeJavascript) {
					if (['homepage', 'homepage_menu', 'full_site'].indexOf(wizardWarmScope) === -1) {
						throw new Error(__('Select the warming scope before resuming setup.', 'ultracache'));
					}
					const warmPatch = {};
					if (wizardWarmScope !== 'homepage') {
						warmPatch.warmMenuLocation = String(wizardMenuLocation || '');
						warmPatch.warmMenuDepth = String(wizardMenuDepth || '1');
					}
					if (wizardWarmScope === 'full_site') {
						warmPatch.warmFullSiteSources = String(wizardFullSiteSources || '');
					}
					if (Object.keys(warmPatch).length) {
						try { await queueSettingsPatch(warmPatch, { preserveConfiguredInfrastructure: true }); }
						catch (error) {
							completedWizardSteps.delete('configure');
							recordWizardFailure('configure', 'warm_scope', error);
						}
					}
				}
				if (!completedWizardSteps.has('configure')) {
					await persistWizardProgress({
						currentStep: 'configure',
						completedSteps: Array.from(completedWizardSteps),
						warmScope: wizardWarmScope,
						lastError: '',
					});

					const result = await applyOptimalSettings({
						onVarnishDetection: state => setWizardVarnishDialog(current => Object.assign({}, state.starting ? { open: true } : current, state)),
						verifiedVarnishResult: !varnishConnectionDirty ? wizardVarnishVerificationRef.current : null,
						services: { varnishEnabled: wizardVarnishEnabled, liteSpeedEnabled: wizardLiteSpeedEnabled },
						objectCacheConnectionSaved: !objectCacheConfigurationError, objectCacheConfigurationError, varnishConfigurationError,
						configurationSteps,
						onConfigurationCheckpoint: async steps => {
							configurationSteps = steps;
							await persistWizardProgress({ currentStep: 'configure', completedSteps: Array.from(completedWizardSteps) });
						},
						plan: firstRunWizardPlan,
						javascriptStrategyChoice: wizardJavascriptStrategyChoice,
						objectCacheBackend: wizardObjectCacheBackend,
						preserveWarmScope: true,
						onFailure: failure => recordWizardFailure('configure', failure.phase, failure.error),
						onDiagnostic: diagnostic => recordWizardDiagnostic(diagnostic.phase, diagnostic.error),
						onProgress: trackWizardProgress,
					});
					if (!result) {
						throw new Error(__('Setup Wizard failed.', 'ultracache'));
					}
					if (result.success && !wizardFailures.some(failure => failure.step === 'configure')) { completedWizardSteps.add('configure'); }
					// A settings mutation can invalidate the prepared HTML, but does not
					// require another Flush, media pass or completed Runtime Scan.
					if (result.configurationChanged) { completedWizardSteps.delete('prepare'); }
				}
				wizardChoicesChangedRef.current = { javascript: false, objectCache: false, varnish: false, liteSpeed: false };

				if (!resumeJavascript && (!completedWizardSteps.has('prepare') || preparationChanged)) {
					wizardFailureStep = 'prepare';
					completedWizardSteps.delete('prepare');
					// Work identity belongs to the selected preparation, even if progress cannot be saved.
					// Start/Restart already selected a fresh command identity. A
					// failed stage resumes that identity; only changed choices reset it.
					const restartPreparation = preparationChanged;
					if (restartPreparation) { preparationWorkId = createPreparationWorkId(); completedWizardSteps.delete('prepare_initial'); }
					await persistWizardProgress({
						currentStep: 'prepare',
						completedSteps: Array.from(completedWizardSteps),
						warmScope: wizardWarmScope,
						lastError: '',
						restartPreparation,
					});
					if (!completedWizardSteps.has('prepare_initial')) {
						initialPreparationAttempted = true;
						const preparation = await prepareWebsiteAfterOptimalSettings(trackWizardProgress, {
							workId: preparationWorkId,
							warmScope: wizardWarmScope,
							warmScopeSettings: selectedWarmScopeSettings,
							onFailure: failure => recordWizardFailure('prepare', failure.phase, failure.error),
							shouldSkipMedia: () => !!setupMediaSkipRequestedRef.current,
							onMediaStepState: (active) => setSetupMediaStepActive(!!active),
						});
						if (preparation.success) { completedWizardSteps.add('prepare_initial'); }
					} else {
						trackWizardProgress({ phase: 'prepare_initial', state: 'done', message: __('Initial homepage preparation retained. Continuing the remaining setup tasks.', 'ultracache') });
					}
				}

				if (resumeJavascript || !completedWizardSteps.has('javascript')) {
					wizardFailureStep = 'javascript';
					completedWizardSteps.delete('javascript');
					wizardFailurePhase = 'js_runtime_scan';
					await persistWizardProgress({
						currentStep: 'javascript',
						completedSteps: Array.from(completedWizardSteps),
						javascriptStatus: 'not_run',
						javascriptNotice: '',
						lastError: '',
					});
					const javascriptAssistantResult = await runJavascriptPostInstallAssistant(trackWizardProgress, {
						resumeState: resumeJavascript && !explicitJavascriptRetry && !preparationChanged ? firstRunWizardState.javascript_scan : null,
						onCheckpoint: scanState => persistWizardProgress({ javascriptScanState: scanState }),
					});
					setFirstRunWizardJavascriptNotice(javascriptAssistantResult && javascriptAssistantResult.notice ? String(javascriptAssistantResult.notice) : '');
					preparationChanged = preparationChanged || !!(javascriptAssistantResult && javascriptAssistantResult.settingsChanged);
					completedWizardSteps.add('javascript');
					javascriptStatus = javascriptAssistantResult && javascriptAssistantResult.available === true ? (javascriptAssistantResult.notice ? 'warning' : 'verified') : 'unavailable';
					javascriptNotice = String(javascriptAssistantResult && javascriptAssistantResult.notice || '');
				} else {
					setFirstRunWizardJavascriptNotice(javascriptNotice);
					trackWizardProgress({ phase: 'js_runtime_scan', state: javascriptStatus === 'verified' ? 'done' : 'warning', message: __('Previous JavaScript scan result retained. Resume does not start a new scan.', 'ultracache') });
				}

                // Scanners keep their existing SQL jobs and visible decisions.
                // Run after JS repair so observations use the final execution policy.
                for (const phase of ['cookie_analysis', 'part_analysis', ...(wizardCompareFrontend ? ['frontend_optimization'] : [])]) {
                    let decisionContext = '';
                    try {
                        decisionContext = phase === 'frontend_optimization' && configurationSteps.part_analysis?.jobId
                            ? (await apiRequest('part_scan_read', {jobId: configurationSteps.part_analysis.jobId})).work.frontendOptimizationContext
                            : (await apiRequest('cookie_policy_editor')).policy.decisionContext;
                        if (configurationSteps[phase]?.context === decisionContext) {
                            trackWizardProgress({phase, state: configurationSteps[phase].state === 'complete' ? 'done' : 'warning', message: configurationSteps[phase].message});
                            continue;
                        }
                        await persistWizardProgress({currentStep: 'prepare', completedSteps: Array.from(completedWizardSteps)});
                        if (phase === 'frontend_optimization' && !configurationSteps.part_analysis?.jobId) {
                            throw new Error('Frontend comparison needs a completed parts analysis. Current settings retained.');
                        }
                        const outcome = await new Promise(resolve => setWizardAnalysis({phase, jobId: configurationSteps.part_analysis?.jobId,
                            onProgress: message => trackWizardProgress({phase, state: 'running', message}),
                            onSettled: result => { setWizardAnalysis(null); resolve(result); }}));
                        if (phase === 'frontend_optimization') {
                            decisionContext = (await apiRequest('part_scan_read', {jobId: configurationSteps.part_analysis.jobId})).work.frontendOptimizationContext;
                        }
                        configurationSteps[phase] = {state: outcome.status === 'complete' ? 'complete' : 'warning',
                            message: String(outcome.message || ''), context: decisionContext, jobId: outcome.jobId || ''};
                    } catch (error) {
                        setWizardAnalysis(null);
                        configurationSteps[phase] = {state: 'warning', message: String(error.message || error), context: decisionContext};
                    }
                    trackWizardProgress({phase, state: configurationSteps[phase].state === 'complete' ? 'done' : 'warning', message: configurationSteps[phase].message});
                    await persistWizardProgress({currentStep: 'prepare', completedSteps: Array.from(completedWizardSteps)});
                }

				if (!completedWizardSteps.has('prepare') || preparationChanged) {
					wizardFailureStep = 'prepare';
					wizardFailurePhase = 'prepare_homepage';
					completedWizardSteps.delete('prepare');
					const finalWarmState = await persistWizardProgress({
						currentStep: 'prepare', completedSteps: Array.from(completedWizardSteps),
						javascriptStatus, javascriptNotice, lastError: '',
					});
					const finalWarm = await finalizeWebsiteAfterOptimalSettings(trackWizardProgress, {
						warmCrawlState: finalWarmState && finalWarmState.preparation_id === preparationWorkId
							? finalWarmState.warm_crawler
							: null,
						onWarmCrawlCheckpoint: state => persistWizardProgress({ warmCrawlerState: state }),
						workId: preparationWorkId,
						warmScope: wizardWarmScope, warmScopeSettings: selectedWarmScopeSettings,
						onFailure: failure => recordWizardFailure('prepare', failure.phase, failure.error),
					});
					if (initialPreparationAttempted && !wizardFailures.some(failure => failure.step === 'prepare'
						&& ['prepare_flush', 'prepare_homepage', 'prepare_css_exclusions', 'prepare_media'].includes(failure.phase))) {
						completedWizardSteps.add('prepare_initial');
					}
					if (completedWizardSteps.has('prepare_initial') && finalWarm.success) { completedWizardSteps.add('prepare'); }
				} else {
					trackWizardProgress({ phase: 'prepare_homepage', state: 'done', message: __('Previous website preparation retained. No new Flush, Warm or media processing was run.', 'ultracache') });
				}
				if (wizardFailures.length) { await persistWizardFailures(); }
				else {
					const savedProgress = await persistWizardProgress({
						currentStep: completedWizardSteps.has('prepare') ? 'verify' : 'prepare',
						completedSteps: Array.from(completedWizardSteps),
						javascriptStatus,
						javascriptNotice,
						lastError: '',
					});
					if (savedProgress) { setFirstRunWizardApplyComplete(savedProgress.current_step === 'verify'); }
				}
			} catch (error) {
				if (error && error.ultracacheWizardPhase) { wizardFailurePhase = String(error.ultracacheWizardPhase); }
				recordWizardFailure(wizardFailureStep, wizardFailurePhase, error);
				await persistWizardFailures();
			} finally {
				setSetupMediaStepActive(false);
				setFirstRunWizardApplying(false);
			}
		}


		async function finishFirstRunWizard() {
			if (firstRunWizardState && firstRunWizardState.status === 'in_progress' && firstRunWizardState.current_step === 'verify') {
				try {
					const stored = firstRunWizardStoredState;
					if (!stored || stored.status !== 'in_progress' || stored.current_step !== 'verify'
						|| stored.preparation_id !== firstRunWizardState.preparation_id) {
						// Work is already complete locally. Record the missing checkpoint
						// with the same command before completing it; do not prepare again.
						await persistFirstRunWizard('progress', {
							preparationId: firstRunWizardState.preparation_id, currentStep: 'verify',
							completedSteps: firstRunWizardState.completed_steps, warmScope: firstRunWizardState.warm_scope,
							javascriptStatus: firstRunWizardState.javascript_status, javascriptNotice: firstRunWizardState.javascript_notice,
							javascriptScanState: firstRunWizardState.javascript_scan, warmCrawlerState: firstRunWizardState.warm_crawler,
							lastError: firstRunWizardState.last_error || '', lastErrorPhase: firstRunWizardState.last_error_phase || '',
						});
					}
					await persistFirstRunWizard('complete', {});
				} catch (error) {
					pushToast({ type: 'error', text: error && error.message ? error.message : __('UltraCache could not mark setup as complete.', 'ultracache') });
					setFirstRunWizardProgress((current) => (Array.isArray(current) ? current : []).concat([{
						phase: 'failed',
						state: 'warning',
						message: error && error.message ? error.message : __('UltraCache could not mark setup as complete.', 'ultracache'),
					}]));
					return;
				}
			}
			setFirstRunWizardOpen(false);
		}

		function startSetupWizardFromDashboard() {
			if (!!asyncActions.apply_optimal_settings || firstRunWizardApplying || firstRunWizardPlanBusy) {
				return;
			}
			setFirstRunWizardOpen(true);
			startFirstRunWizard();
		}

		function resumeSetupWizardFromDashboard() {
			if (!!asyncActions.apply_optimal_settings || firstRunWizardApplying || firstRunWizardPlanBusy || !setupWizardCanResume) {
				return;
			}
			setFirstRunWizardOpen(true);
			resumeFirstRunWizard();
		}

		function restartSetupWizardFromDashboard() {
			if (!!asyncActions.apply_optimal_settings || firstRunWizardApplying || firstRunWizardPlanBusy) {
				return;
			}
			setFirstRunWizardOpen(true);
			startFirstRunWizard();
		}

		function requestSetupMediaSkip() {
			if (!firstRunWizardApplying || !setupMediaStepActive || setupMediaSkipRequestedRef.current) {
				return;
			}
			setupMediaSkipRequestedRef.current = true;
			setSetupMediaSkipRequested(true);
			updateSetupProgress(setFirstRunWizardProgress, {
				phase: 'prepare_media',
				state: 'running',
				message: __('Skipping homepage image conversion after the current image…', 'ultracache'),
			});
		}


		const cacheController = cacheModule.createController({
			redisForm,
			varnishForm,
			settingsRef,
			busy,
			stats,
			setVarnishForm,
			setRedisForm,
			queueSettingsPatch,
			enqueueUiOperation,
			saveSettingsPatch,
			applyDashboardPayload,
			mergeObjectCacheTestResult,
			queueDashboardAction,
			refreshStats,
			pushToast,
			setBusy,
			setStats,
			setDiagnostics,
			mergeManualObjectCacheTestIntoDiagnostics,
			mergeVarnishTestResult,
			stageDashboardPayloadForQueue,
		});
		const {
			updateVarnishEnabled,
			updateVarnishField,
			updateRedisField,
			saveRedisSettings,
			testObjectCacheBackend,
			flushObjectCache,
			recheckCacheConflicts,
			removeConflictingCacheDropins,
			runFullObjectCount,
			saveVarnishSettings,
			runVarnishDiscovery,
			runVarnishTest,
			runVarnishPerformanceSnapshot,
			runVarnishFlushAll,
			runVarnishFlushEntireHost,
			flushOpcache,
			flushApcu,
			flushLiteSpeed,
			redetectExternalCaches,
			purgeCache,
		} = cacheController;

		useDashboardLifecycle({
			settings,
			diagnostics,
			process,
			busy,
			asyncActions,
			uiActionQueueCount,
			toasts,
			isMobile,
			settingsRef,
			suppressBeforeUnloadRef,
			statsRequestGenerationRef,
			setStats,
			setIsMobile,
			setSupportModalOpen,
			setAdvancedForm,
			setVarnishForm,
			setRedisForm,
			pushToast,
			dismissToast,
			apiRequest,
			applyDashboardPayload,
			hasActiveQueuedDashboardAction,
			refreshStats,
			isMobileViewport,
			getDefaultScheduledWarmLimit,
			getDefaultVarnishServersForMode,
			clearNoticeDelay: CLEAR_NOTICE_DELAY,
			systemNoticeDelay: SYSTEM_NOTICE_DELAY,
			systemNoticeCooldown: SYSTEM_NOTICE_COOLDOWN,
		});


		async function queryLcpObservations(query) {
			if (lcpDiagnosticsQueryBusy) {
				return null;
			}

			setLcpDiagnosticsQueryBusy(true);
			try {
				return await apiRequest('lcp_observations_query', query && typeof query === 'object' ? query : {});
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('The LCP observations could not be loaded.', 'ultracache') });
				return null;
			} finally {
				setLcpDiagnosticsQueryBusy(false);
			}
		}

		async function queryLcpObservationDetail(pageHash) {
			if (!pageHash) {
				return null;
			}

			try {
				return await apiRequest('lcp_observation_detail', { pageHash: String(pageHash) });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('The selected LCP URL details could not be loaded.', 'ultracache') });
				return null;
			}
		}

		async function saveLcpObservationManualSelector(pageHash, manualSelector) {
			const normalizedHash = String(pageHash || '');
			if (!normalizedHash || lcpDiagnosticsBusyKey) {
				return null;
			}

			setLcpDiagnosticsBusyKey(normalizedHash + ':manual-selector');
			try {
				const response = await apiRequest('lcp_observation_manual_selector', {
					pageHash: normalizedHash,
					manualSelector: String(manualSelector || ''),
				});
				pushToast({ type: response && response.refreshQueued === false ? 'warning' : 'success', text: response && response.message ? response.message : __('Manual LCP selector updated.', 'ultracache') });
				return response;
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('The Manual LCP selector could not be saved.', 'ultracache') });
				return null;
			} finally {
				setLcpDiagnosticsBusyKey('');
			}
		}

		async function runLcpObservationAction(record, action) {
			const recordId = record && record.id ? Number(record.id) : 0;
			const normalizedAction = String(action || '');
			if (!recordId || ['forget', 'relearn', 'refresh'].indexOf(normalizedAction) === -1 || lcpDiagnosticsBusyKey) {
				return null;
			}

			const busyKey = String(recordId) + ':' + normalizedAction;
			setLcpDiagnosticsBusyKey(busyKey);
			try {
				const payload = {
					recordId,
					action: normalizedAction,
				};
				const response = await apiRequest('lcp_observation_action', payload);
				pushToast({ type: response && response.refreshQueued === false ? 'warning' : 'success', text: response && response.message ? response.message : __('LCP diagnostics updated.', 'ultracache') });
				return response;
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : __('The LCP diagnostics action failed.', 'ultracache') });
				return null;
			} finally {
				setLcpDiagnosticsBusyKey('');
			}
		}

		function normalizeStatsResponse(payload) {
			if (payload && typeof payload === 'object' && payload.stats && typeof payload.stats === 'object') {
				return payload.stats;
			}

			return payload && typeof payload === 'object' ? payload : {};
		}

		async function refreshStats(options) {
			const requestGeneration = statsRequestGenerationRef.current;
			const requestSequence = ++statsRequestSequenceRef.current;
			const force = !!(options && options.force);

			if (!force && typeof isDashboardQuietModeActive === 'function' && isDashboardQuietModeActive()) {
				return null;
			}

			const response = await apiRequest('stats');
			if (requestGeneration !== statsRequestGenerationRef.current || requestSequence !== statsRequestSequenceRef.current) {
				return null;
			}
			const freshStats = normalizeStatsResponse(response);
			const hasMeaningfulStats = freshStats && typeof freshStats === 'object' && (
				typeof freshStats.pageCacheFiles !== 'undefined' ||
				typeof freshStats.objectCacheEntries !== 'undefined' ||
				typeof freshStats.cacheSizeBytes !== 'undefined' ||
				typeof freshStats.cacheSizeHuman !== 'undefined' ||
				typeof freshStats.opcache !== 'undefined' ||
				typeof freshStats.apcu !== 'undefined'
			);

			if (hasMeaningfulStats) {
				const responseHasDiagnostics = !!(freshStats && freshStats.diagnostics && typeof freshStats.diagnostics === 'object');
				if (uiActionQueueDepthRef.current > 0) {
					const queuedPayload = { stats: freshStats };
					if (responseHasDiagnostics) {
						queuedPayload.diagnostics = freshStats.diagnostics;
					}
					stageDashboardPayloadForQueue(queuedPayload);
					return freshStats;
				}
				setStats(freshStats);
				if (responseHasDiagnostics) {
					const nextDiagnostics = freshStats.diagnostics || {};
					setDiagnostics(mergeManualObjectCacheTestIntoDiagnostics(nextDiagnostics));
					if (nextDiagnostics && nextDiagnostics.mediaRuntime && nextDiagnostics.mediaRuntime.queue) {
						setMediaQueueStatus(nextDiagnostics.mediaRuntime.queue);
					}
				}
			}
		}

		function hasActiveQueuedDashboardAction() {
			return uiActionQueueDepthRef.current > 0 || Object.keys(queuedActionKeysRef.current || {}).some((key) => !!queuedActionKeysRef.current[key]);
		}

		function hasDashboardWorkInProgress() {
			return hasActiveQueuedDashboardAction();
		}

		function mergeManualObjectCacheTestIntoDiagnostics(diagnosticsPayload) {
			const manual = manualObjectCacheTestRef.current;
			if (!manual || !diagnosticsPayload || typeof diagnosticsPayload !== 'object') {
				return diagnosticsPayload;
			}
			const next = Object.assign({}, diagnosticsPayload || {});
			const objectCache = Object.assign({}, next.objectCache || {});
			const backend = String(manual.backend || '').toLowerCase();
			if (['redis', 'apcu', 'sqlite', 'disk'].indexOf(backend) !== -1) {
				objectCache[backend] = Object.assign({}, objectCache[backend] || {}, manual.result || {});
			}
			if (manual.payloadProbe) {
				objectCache.manualPayloadProbe = manual.payloadProbe;
			}
			objectCache.manualBackendTest = manual.result || {};
			next.objectCache = objectCache;
			return next;
		}

		function mergeDashboardPayloadForDeferredApply(current, payload) {
			if (!payload || typeof payload !== 'object') {
				return current || null;
			}
			const next = Object.assign({}, current || {});
			if (Object.prototype.hasOwnProperty.call(payload, 'stats')) {
				if (payload.statsScope === 'object-cache') {
					const hasFullStats = !!next.stats && next.statsScope !== 'object-cache';
					next.stats = Object.assign({}, next.stats || {}, payload.stats);
					if (!hasFullStats) { next.statsScope = 'object-cache'; }
				} else {
					next.stats = payload.stats;
					delete next.statsScope;
				}
			}
			['diagnostics', 'settings', 'performanceProfile', 'opcache', 'apcu', 'externalCaches', 'mediaRuntime', 'crawlScopeSummary', 'warmupGeneration', 'varnishTestResult'].forEach((key) => {
				if (Object.prototype.hasOwnProperty.call(payload, key)) {
					next[key] = payload[key];
				}
			});
			if (payload.result && typeof payload.result === 'object') {
				next.result = mergeDashboardPayloadForDeferredApply(next.result || {}, payload.result);
			}
			return next;
		}

		function stageDashboardPayloadForQueue(payload) {
			queuedDashboardPayloadRef.current = mergeDashboardPayloadForDeferredApply(queuedDashboardPayloadRef.current, payload);
		}

		function stripSettingsFromDashboardPayload(payload) {
			if (!payload || typeof payload !== 'object') {
				return payload;
			}
			const next = Object.assign({}, payload);
			delete next.settings;
			if (next.result && typeof next.result === 'object') {
				next.result = stripSettingsFromDashboardPayload(next.result);
			}
			return next;
		}

		function applyDashboardPayloadNow(payload, options) {
			if (!payload || typeof payload !== 'object') {
				return;
			}
			const opts = options || {};

			const responseStats = payload.stats || (payload.result && payload.result.stats);
			if (responseStats) {
				const statsScope = payload.statsScope || (payload.result && payload.result.statsScope);
				setStats(current => {
					const next = statsScope === 'object-cache'
						? Object.assign({}, current || {}, normalizeStatsResponse(responseStats))
						: normalizeStatsResponse(responseStats);
					return next;
				});
				if (statsScope === 'object-cache' && responseStats.objectCacheStatsPersistenceError) {
					reportNonFatalAdminError('dashboard.object-count.snapshot', new Error('Object-cache count completed, but its dashboard snapshot could not be saved: ' + responseStats.objectCacheStatsPersistenceError),
						{ severity: 'warning', userVisible: true, pushToast, toastType: 'warning' });
				}
			}

			const responseExternalCaches = payload.externalCaches || (payload.result && payload.result.externalCaches);
			if (responseExternalCaches) {
				setStats((current) => Object.assign({}, current || {}, { externalCaches: responseExternalCaches }));
			}

			const responseDiagnostics = payload.diagnostics || (payload.result && payload.result.diagnostics);
			if (responseDiagnostics) {
				setDiagnostics(mergeManualObjectCacheTestIntoDiagnostics(responseDiagnostics));
			}
			const varnishTestResult = payload.varnishTestResult || (payload.result && payload.result.varnishTestResult);
			if (varnishTestResult) { mergeVarnishTestResult(varnishTestResult); }

			const responseCrawlScopeSummary = payload.crawlScopeSummary || (payload.result && payload.result.crawlScopeSummary);
			if (responseCrawlScopeSummary && typeof responseCrawlScopeSummary === 'object') {
				crawlScopeSummary = responseCrawlScopeSummary;
				ultracache.crawlScopeSummary = responseCrawlScopeSummary;
				setCrawlScopeVersion((version) => version + 1);
			}

			const responseWarmupGeneration = typeof payload.warmupGeneration !== 'undefined' ? payload.warmupGeneration : (payload.result && typeof payload.result.warmupGeneration !== 'undefined' ? payload.result.warmupGeneration : null);
			if (null !== responseWarmupGeneration) {
				setCurrentWarmupGeneration(responseWarmupGeneration);
			}

			const responseSettings = payload.settings || (payload.result && payload.result.settings);
			if (responseSettings && opts.fullReplaceSettings && !opts.skipSettings) {
				applyServerSettings(responseSettings, { fullReplace: true });
			}
		}

		function applyDashboardPayload(payload, options) {
			if (!payload || typeof payload !== 'object') {
				return;
			}
			const opts = options || {};
			const nextPayload = opts.skipSettings ? stripSettingsFromDashboardPayload(payload) : payload;
			if (uiActionQueueDepthRef.current > 0) {
				stageDashboardPayloadForQueue(nextPayload);
				return;
			}
			applyDashboardPayloadNow(nextPayload, opts);
		}

		async function flushDeferredDashboardPayloadAfterQueue() {
			if (uiActionQueueDepthRef.current > 0) {
				return;
			}
			const payload = queuedDashboardPayloadRef.current;
			queuedDashboardPayloadRef.current = null;
			if (payload) {
				applyDashboardPayloadNow(payload);
			}
		}

		function mergeObjectCacheTestResult(result) {
			if (!result || typeof result !== 'object') {
				return;
			}

			const backend = String(result.backend || '').toLowerCase();
			const backendResult = Object.assign({}, result || {});
			delete backendResult.diagnostics;
			delete backendResult.settings;
			delete backendResult.stats;
			manualObjectCacheTestRef.current = {
				backend: backend,
				result: backendResult,
				payloadProbe: result && result.payloadProbe ? result.payloadProbe : null,
			};

			if (uiActionQueueDepthRef.current > 0) {
				return;
			}

			setDiagnostics((current) => {
				const next = Object.assign({}, current || {});
				const objectCache = Object.assign({}, next.objectCache || {});
				if (['redis', 'apcu', 'sqlite', 'disk'].indexOf(backend) !== -1) {
					objectCache[backend] = Object.assign({}, objectCache[backend] || {}, backendResult);
				}
				if (result && result.payloadProbe) {
					objectCache.manualPayloadProbe = result.payloadProbe;
				}
				objectCache.manualBackendTest = Object.assign({}, backendResult);
				next.objectCache = objectCache;
				return next;
			});
		}

		function mergeVarnishTestResult(result) {
			if (!result || typeof result !== 'object') {
				return;
			}

			if (uiActionQueueDepthRef.current > 0) {
				stageDashboardPayloadForQueue({ varnishTestResult: result });
				return;
			}

			setDiagnostics((current) => {
				const next = Object.assign({}, current || {});
				const varnish = Object.assign({}, next.varnish || {}, result.varnishDiagnostics || {});
				const responseBasicTest = result.diagnostics && result.diagnostics.varnish && result.diagnostics.varnish.basicTest
					? result.diagnostics.varnish.basicTest
					: result;
				const basicTest = Object.assign({}, responseBasicTest || {});
				delete basicTest.diagnostics;
				delete basicTest.settings;
				delete basicTest.stats;
				delete basicTest.varnishDiagnostics;
				varnish.basicTest = basicTest;
				if (result.endpointCapabilityRegistry) { varnish.endpointCapabilities = result.endpointCapabilityRegistry; }
				next.varnish = varnish;
				return next;
			});
		}

		function applyMediaQueueStatus(payload) {
			if (!payload || typeof payload !== 'object') {
				return;
			}
			setMediaQueueStatus(payload);
			if (payload.mediaFileCounts && typeof payload.mediaFileCounts === 'object') {
				setMediaFileCounts(payload.mediaFileCounts);
			}
			setDiagnostics((current) => {
				const next = Object.assign({}, current || {});
				const mediaRuntime = Object.assign({}, next.mediaRuntime || {});
				mediaRuntime.queue = payload;
				next.mediaRuntime = mediaRuntime;
				return next;
			});
		}

		function getSelectedMediaQueueFormat() {
			return 'best';
		}

		async function refreshMediaQueueStatus(recountFiles = false) {
			const response = await apiRequest('media_queue_status', { media_format: getSelectedMediaQueueFormat(), recount_files: !!recountFiles });
			applyMediaQueueStatus(response);
			return response;
		}
		function enqueueUiOperation(key, label, runner, options) {
			const actionKey = key || ('operation_' + Date.now());
			const readableLabel = label || formatDashboardActionLabel(actionKey);
			const sequence = ++uiActionSequenceRef.current;
			const toastId = 'ultracache-fifo-' + sequence + '-' + String(actionKey).replace(/[^a-z0-9_-]+/gi, '-');
			const opts = options || {};
			uiActionQueueDepthRef.current += 1;
			setUiActionQueueCount((count) => count + 1);
			pushToast({
				id: toastId,
				type: 'info',
				title: readableLabel,
				text: opts.processingText || ('Processing ' + readableLabel + '…'),
				persistent: true,
			});

			let queueReleased = false;
			let resolveQueueRelease;
			const queueRelease = new Promise(resolve => { resolveQueueRelease = resolve; });
			const releaseExecutionQueue = async () => {
				if (queueReleased) { return; }
				queueReleased = true;
				uiActionQueueDepthRef.current = Math.max(0, uiActionQueueDepthRef.current - 1);
				setUiActionQueueCount((count) => Math.max(0, count - 1));
				try {
					if (uiActionQueueDepthRef.current === 0) { await flushDeferredDashboardPayloadAfterQueue(); }
				} finally { resolveQueueRelease(); }
			};
			const run = async () => {
				try {
					const result = await runner(toastId, releaseExecutionQueue);
					const successText = typeof opts.successText === 'function' ? opts.successText(result) : opts.successText;
					const resultType = typeof opts.resultType === 'function' ? opts.resultType(result) : (opts.resultType || 'success');
					pushToast({
						id: toastId,
						type: resultType,
						title: readableLabel,
						text: successText || (readableLabel + ' completed.'),
					});
					return result;
				} catch (error) {
					pushToast({
						id: toastId,
						type: 'error',
						title: readableLabel,
						text: error && error.message ? error.message : (opts.failedText || (readableLabel + ' failed.')),
					});
					if (opts.propagateError) { throw error; }
					return null;
				} finally {
					await releaseExecutionQueue();
				}
			};

			const queued = (uiActionQueueRef.current || Promise.resolve()).catch(() => null).then(run);
			// Native completion observation does not hold the primary execution queue.
			// The caller still awaits the original operation's actual final outcome.
			uiActionQueueRef.current = Promise.race([queued.catch(() => null), queueRelease]);
			return queued;
		}

		function formatDashboardActionLabel(action) {
			const labels = {
				purge_all: 'Flush All Cache',
                opcache_flush: 'Flush OPcache',
				object_cache_flush: 'Flush Object Cache',
				object_cache_full_count: 'Count Object Cache',
				media_file_count: 'Refresh Optimized File Counts',
				warm_frontpage_html: 'Warm Homepage HTML Cache',
				warm_frontpage_html_css: 'Warm Homepage HTML Cache + CSS Bundle',
				varnish_flush_all: 'Flush Varnish',
				google_fonts_rebuild_cache: 'Rebuild Google Fonts Cache',
				performance_profile: 'Performance Profile',
				js_dependency_scan: 'HTML JS Dependency Scan',
			};
			return labels[action] || String(action || 'Dashboard action').replace(/_/g, ' ');
		}

		async function pollQueuedAction(jobId, toastId, labels, onRestartObservation) {
			let job = null;
			let attempt = 0;
			let observationOnly = false;
			while (true) {
				const shouldRun = !observationOnly && (!job || 'queued' === String(job.status || '')
					|| ('running' === String(job.status || '') && ['object_cache_full_count', 'media_file_count', 'js_dependency_scan'].indexOf(job.action) !== -1));
				let response;
				try {
					response = await apiRequest(shouldRun ? 'queue_run' : 'queue_status', { id: jobId });
				} catch (error) {
					if (error && error.operationUnconfirmed) { throw error; }
					const actual = error && error.data && error.data.job;
					if (actual && ['done', 'failed'].includes(actual.status)) { return actual; }
					if (shouldRun && error.rest && error.rest.status >= 400 && error.rest.status < 500) { throw error; }
					// Lost execution replies and failed observations do not prove
					// that the owned worker failed. Follow the SAME job before
					// deciding whether it needs another resumable execution step.
					observationOnly = true;
					reportNonFatalAdminError(shouldRun ? 'dashboard.action.execution-response' : 'dashboard.action.result-read', error,
						{ severity: 'error', dedupeKey: 'dashboard.action.response:' + jobId + ':' + String(error.message || error) });
					await sleep(ACTION_QUEUE_POLL_DELAY);
					continue;
				}
				job = response && response.job ? response.job : null;
				observationOnly = !job;
				if (job && ['done', 'failed'].indexOf(job.status) !== -1) {
					return job;
				}

				if (job && ['purge_all', 'opcache_flush'].includes(job.action)
					&& job.result && job.result.pending && job.result.opcacheCompletion
					&& typeof onRestartObservation === 'function') {
					await onRestartObservation(job);
				}

				const warmCheckpoint = job && job.progress && ['warm_frontpage_html', 'warm_frontpage_html_css'].includes(job.action);
				if (job && toastId && (attempt % 8 === 0 || warmCheckpoint)) {
					const actionName = formatDashboardActionLabel(job.action);
					const age = Number(job.age || 0);
					const suffix = age > 0 ? ' · running for ' + age + 's' : '';
					pushToast({
						id: toastId,
						type: 'info',
						text: (warmCheckpoint || ['object_cache_full_count', 'media_file_count'].includes(job.action) || (job.result && job.result.pending)) && job.message ? job.message : actionName + ' is still running' + suffix + '. This notice will stay open until it finishes.',
						persistent: true,
					});
				}

				attempt += 1;
				await sleep(ACTION_QUEUE_POLL_DELAY);
			}
		}

		async function queueDashboardAction(action, params, labels, key, afterResult, options = {}) {
			const actionKey = key || action;
			const readable = formatDashboardActionLabel(action);
			const settingsBarrier = lastSettingsSavePromiseRef.current;
			return enqueueUiOperation(actionKey, readable, async (toastId, releaseExecutionQueue) => {
				await syncQueuedSettingsBeforeAction(settingsBarrier);
				const request = { action, params: params || {}, prepareOnly: true,
					work: { owner: 'dashboard', id: window.crypto && typeof window.crypto.randomUUID === 'function'
						? window.crypto.randomUUID() : Date.now().toString(36) + '-' + Math.random().toString(36).slice(2), key: String(actionKey) } };
				if (options.wizardWorkId) {
					request.work = { owner: 'setup-wizard', id: String(options.wizardWorkId), key: String(options.wizardWorkKey || actionKey) };
				}
				const queued = await apiRequest('queue_action', request);
				const job = queued && queued.job ? queued.job : null;
				if (!job || !job.id) {
					throw new Error('Dashboard processing action was not created.');
				}

				const isDirectTerminal = !!(job && job.direct && ['done', 'failed'].indexOf(job.status) !== -1);
				let observingRestart = false;
				const completed = isDirectTerminal ? job : await pollQueuedAction(job.id, toastId, labels, async (pendingJob) => {
					if (!observingRestart) {
						observingRestart = true;
						if (!queued.reused) { applyDashboardPayload(pendingJob.result, { skipSettings: true }); }
						const pendingOpcache = pendingJob.result.opcache || (pendingJob.result.externalFlush && pendingJob.result.externalFlush.results
							&& pendingJob.result.externalFlush.results.opcache && pendingJob.result.externalFlush.results.opcache.opcache);
						if (pendingOpcache) { setStats(current => Object.assign({}, current || {}, { opcache: pendingOpcache })); }
						await releaseExecutionQueue();
					}
				});
				const result = completed && completed.result ? completed.result : {};
				if (observingRestart) {
					// Other work may have finished during the restart. Do not apply
					// an old whole-Flush snapshot over its newer dashboard results.
					if (result.opcache) { setStats(current => Object.assign({}, current || {}, { opcache: result.opcache })); }
				} else {
					if (!queued.reused) { applyDashboardPayload(result); }
					if (typeof afterResult === 'function') { afterResult(result, completed); }
				}
				if (!result.stats && !result.diagnostics && ['purge_all', 'object_cache_flush', 'warm_frontpage_html', 'warm_frontpage_html_css', 'opcache_flush', 'apcu_flush', 'varnish_flush_all', 'google_fonts_rebuild_cache'].indexOf(action) !== -1) {
					// Refresh cards independently of the completed action and its queue.
					refreshStats({ refreshRuntimeTools: true }).catch(error => {
						reportNonFatalAdminError('dashboard.queued-action.stats-refresh', error, { severity: 'warning', dedupeKey: 'dashboard.queued-action.stats-refresh', dedupeWindowMs: 30000 });
					});
				}
				const ok = completed && completed.status === 'done';
				if (!ok) {
					throw new Error((completed && completed.message) || ((labels && labels.failed) || 'Action failed.'));
				}
				return Object.assign({}, completed, { reused: !!queued.reused && isDirectTerminal });
			}, {
				processingText: (labels && labels.queued) || (readable + ' processing…'),
				successText: completed => {
					const message = completed && completed.reused && labels && labels.reused
						? labels.reused : (labels && labels.success);
					return (typeof message === 'function' ? message(completed) : message) || (readable + ' completed.');
				},
				failedText: (labels && labels.failed) || (readable + ' failed.'),
				propagateError: !!options.propagateError,
			});
		}

		async function runPerformanceProfile(mode) {
			const normalizedMode = ['compact', 'verbose', 'callback'].indexOf(mode) !== -1 ? mode : 'compact';
			const actionKey = 'performance_profile_' + normalizedMode;
			await queueDashboardAction('performance_profile', { mode: normalizedMode }, {
				queued: 'Performance profiler processing via dashboard…',
				success: 'Performance profile completed.',
				failed: 'Performance profile failed.',
				runningLabel: 'Analyzing…',
			}, actionKey, (result) => {
				if (result && result.performanceProfile) {
					setPerformanceProfile(result.performanceProfile);
				}
			});
		}

		async function downloadPerformanceProfileJson() {
			try {
				const response = await apiRequest('performance_profile_last', {});
				if (!response || !response.profile) {
					throw new Error('No profiler JSON is available yet.');
				}
				if (response.performanceProfile) {
					setPerformanceProfile(response.performanceProfile);
				}
				const id = (response.performanceProfile && response.performanceProfile.requestId) ? response.performanceProfile.requestId : Date.now();
				triggerFileDownload('ultracache-performance-profile-' + String(id).slice(0, 32) + '.json', JSON.stringify(response.profile, null, 2), 'application/json');
				pushToast({ type: 'success', text: __("Profiler JSON prepared.", 'ultracache') });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Failed to download profiler JSON.' });
			}
		}

		async function clearPerformanceProfile() {
			try {
				await apiRequest('performance_profile_clear', {});
				setPerformanceProfile(null);
				pushToast({ type: 'success', text: __("Last performance profile cleared.", 'ultracache') });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Failed to clear performance profile.' });
			}
		}


		async function runCssDiagnosticsForUrl(url) {
			const targetUrl = String(url || '').trim() || ((typeof ultracache !== 'undefined' && ultracache && ultracache.frontendProbeUrl) ? String(ultracache.frontendProbeUrl || '') : '');
			if (!targetUrl) {
				pushToast({ type: 'warning', text: __("Enter a same-site URL to diagnose.", 'ultracache') });
				return null;
			}
			setCssDiagnosticsBusy(true);
			try {
				return await queueDashboardAction('performance_profile', { mode: 'compact', url: targetUrl, include_strong_scan: false }, {
					queued: 'CSS diagnostics profile processing via dashboard…',
					success: 'CSS diagnostics completed.',
					failed: 'CSS diagnostics failed.',
					runningLabel: 'Diagnosing CSS…',
				}, 'css_diagnostics_ui', (result) => {
					if (result && result.performanceProfile) {
						setPerformanceProfile(result.performanceProfile);
					}
				});
			} finally {
				setCssDiagnosticsBusy(false);
			}
		}

		async function downloadCssDiagnosticsJson() {
			try {
				const response = await apiRequest('performance_profile_last', {});
				if (!response || !response.profile) {
					throw new Error('No CSS diagnostics JSON is available yet. Run CSS Diagnostics first.');
				}
				if (response.performanceProfile) {
					setPerformanceProfile(response.performanceProfile);
				}
				const profile = response.performanceProfile || {};
				const id = profile.requestId || Date.now();
				triggerFileDownload('ultracache-css-diagnostics-' + String(id).slice(0, 32) + '.json', JSON.stringify(response.profile, null, 2), 'application/json');
				pushToast({ type: 'success', text: __("CSS diagnostics JSON prepared.", 'ultracache') });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Failed to download CSS diagnostics JSON.' });
			}
		}

		async function clearCssDiagnosticsResult() {
			await clearPerformanceProfile();
		}

		async function copyCssBundleExclusionSuggestion(value) {
			const text = String(value || '').trim();
			if (!text) {
				pushToast({ type: 'warning', text: __("No CSS exclusion suggestion is available for this source.", 'ultracache') });
				return;
			}
			try {
				if (window.navigator && window.navigator.clipboard && window.navigator.clipboard.writeText) {
					await window.navigator.clipboard.writeText(text);
					pushToast({ type: 'success', text: __("CSS bundle exclusion line copied.", 'ultracache') });
					return;
				}
			} catch (error) {
				// Fall through to the manual prompt fallback below.
			}
			if (window.prompt) {
				window.prompt('Copy this line into CSS Bundle Exclusions after visual testing:', text);
			}
		}


		function updateSetting(key, value) {
			if (key === 'liteSpeedCacheEnabled') {
				queueSettingsPatch({
					liteSpeedCacheEnabled: !!value,
					apacheStaticHtmlDeliveryEnabled: value ? false : !!(settingsRef.current || {}).apacheStaticHtmlDeliveryEnabled,
				});
				return;
			}
			if (key === 'apacheStaticHtmlDeliveryEnabled') {
				queueSettingsPatch({
					apacheStaticHtmlDeliveryEnabled: !!value,
					liteSpeedCacheEnabled: value ? false : !!(settingsRef.current || {}).liteSpeedCacheEnabled,
				});
				return;
			}
			if (key === 'objectCacheEnabled') {
				const currentForm = redisForm || {};
				const currentSettings = settingsRef.current || {};
				const backend = String(currentForm.objectCacheBackend || currentSettings.objectCacheBackend || 'redis').toLowerCase();
				const fallback = String(currentForm.objectCacheFallbackBackend || currentSettings.objectCacheFallbackBackend || 'apcu').toLowerCase();
				queueSettingsPatch(Object.assign({
					objectCacheEnabled: !!value,
					objectCacheBackend: ['redis', 'apcu', 'sqlite', 'disk'].indexOf(backend) !== -1 ? backend : 'redis',
					objectCacheFallbackBackend: ['none', 'runtime'].indexOf(fallback) !== -1 ? 'none' : (['apcu', 'sqlite', 'disk'].indexOf(fallback) !== -1 ? fallback : 'apcu'),
				}));
				return;
			}
			if (key === 'mediaOutputMode') {
				const outputMode = String(value || 'webp').toLowerCase() === 'avif' ? 'avif' : 'webp';
				queueSettingsPatch({
					mediaOutputMode: outputMode,
					mediaFallbackFormat: outputMode === 'avif' ? 'webp' : 'original',
				});
				return;
			}
			if (key === 'mediaFallbackFormat') {
				const outputMode = String((settingsRef.current || {}).mediaOutputMode || 'webp').toLowerCase() === 'avif' ? 'avif' : 'webp';
				const fallbackFormat = outputMode === 'avif' && String(value || '').toLowerCase() === 'webp' ? 'webp' : 'original';
				queueSettingsPatch({ mediaFallbackFormat: fallbackFormat });
				return;
			}
			return queueSettingsPatch({ [key]: value });
		}

		async function runGoogleFontsLocalOptimizationEnableEffects(options = {}) {
			// Automatic enable supplies its own Save. Other callers already saved.
			await options.savePromise;

			const queued = await apiRequest('queue_action', {
				action: 'google_fonts_rebuild_cache',
				params: { clear: false },
			});
			const job = queued && queued.job ? queued.job : null;
			if (!job || !job.id) {
				throw new Error('Google Fonts rebuild job was not created.');
			}

			if (job.direct && ['done', 'failed'].indexOf(job.status) !== -1) {
				if (job.result) {
					applyDashboardPayload(job.result);
				}
				if (job.status !== 'done') {
					throw new Error(job.message || 'Google Fonts rebuild failed.');
				}
				return { completed: true, direct: true, job };
			}

			const completed = await pollQueuedAction(job.id, '', { failed: 'Google Fonts URL scan failed.' });
			if (completed && completed.result) {
				applyDashboardPayload(completed.result);
			}
			if (!completed || completed.status !== 'done') {
				throw new Error(completed && completed.message ? String(completed.message) : 'Google Fonts rebuild did not complete.');
			}
			return { completed: true, direct: false, job: completed };
		}

		function updateGoogleFontsLocalOptimization(value) {
			const save = queueSettingsPatch({ googleFontsLocalOptimizationEnabled: !!value });
			if (value) {
				enqueueUiOperation('google_fonts_rebuild_cache', 'Local Google Fonts', () => {
					return runGoogleFontsLocalOptimizationEnableEffects({ savePromise: save });
				}, {
					processingText: 'Google Fonts rebuild will run after settings save…',
					successText: 'Google Fonts rebuild completed.',
					failedText: 'Google Fonts rebuild failed.',
				});
			}
			return save;
		}

		async function saveGoogleFontsAdditionalScanUrls(value) {
			await queueSettingsPatch({ googleFontsAdditionalScanUrls: value });
			if (settingsRef.current && settingsRef.current.googleFontsLocalOptimizationEnabled) {
				await queueDashboardAction('google_fonts_rebuild_cache', { clear: false }, {
					queued: 'Google Fonts URL scan started…',
					runningLabel: 'Scanning Google Fonts URLs…',
					success: 'Google Fonts URL scan finished.',
					failed: 'Google Fonts URL scan failed.',
					alreadyQueued: 'Google Fonts scan is already processing.',
				}, 'google_fonts_rebuild_cache');
			}
		}

		function updateJavascriptStrategy(value) {
			return queueSettingsPatch(getJavascriptStrategyPatch(value));
		}

		async function runDelayIconFontsEnableEffects(options = {}) {
			const persistImmediately = !!(options && options.persistImmediately);
			if (persistImmediately) {
				await saveSettingsPatch({ delayIconFontsAutoDetectEnabled: false }, { preserveConfiguredInfrastructure: true });
			} else {
				queueSettingsPatch({ delayIconFontsAutoDetectEnabled: false });
			}
			const response = await scanFrontpageFontPatterns();
			if (!response || !Array.isArray(response.delayIconFontsList) || !response.delayIconFontsList.length) {
				pushToast({ type: 'warning', text: __("No likely icon font patterns were detected on the front page.", 'ultracache') });
				return { detected: 0, added: 0, value: String((settingsRef.current && settingsRef.current.delayIconFontsList) || '') };
			}

			const currentDraft = (settingsRef.current && settingsRef.current.delayIconFontsList) || '';
			const merged = mergeUniqueSettingLines(currentDraft, response.delayIconFontsList.join('\n'));
			if (merged.added) {
				if (persistImmediately) {
					await saveSettingsPatch({ delayIconFontsList: merged.value }, { preserveConfiguredInfrastructure: true });
				} else {
					queueSettingsPatch({ delayIconFontsList: merged.value });
				}
				pushToast({ type: 'success', text: 'Delay icon fonts added ' + merged.added + ' front-page icon font pattern(s).' });
			} else {
				pushToast({ type: 'info', text: __("Detected icon font patterns are already listed.", 'ultracache') });
			}
			return { detected: response.delayIconFontsList.length, added: merged.added, value: merged.value };
		}

		function updateDelayIconFonts(value) {
			const enabled = !!value;
			queueSettingsPatch({
				delayIconFontsEnabled: enabled,
				delayIconFontsAutoDetectEnabled: false,
			});
		}

		async function rebuildGoogleFontsCacheFromSettings(currentDraft) {
			await queueDashboardAction('google_fonts_rebuild_cache', { clear: true, googleFontsScanUrls: normalizeLineListItems(currentDraft) }, {
				queued: 'Google Fonts cache rebuild started…',
				runningLabel: 'Rebuilding Google Fonts cache…',
				success: 'Google Fonts cache rebuilt.',
				failed: 'Google Fonts cache rebuild failed.',
				alreadyQueued: 'Google Fonts rebuild is already processing.',
			}, 'google_fonts_rebuild_cache');
			return String(currentDraft || '');
		}

		async function populateQueryStringAllowlist(currentDraft) {
			try {
				const response = await apiRequest('populate_query_allowlist', {});
				const items = Array.isArray(response && response.items) ? response.items : [];
				if (!items.length) {
					pushToast({ type: 'warning', text: __("No taxonomy/attribute query-string keys were detected.", 'ultracache') });
					return String(currentDraft || '');
				}
				const current = normalizeSettingListLines(currentDraft);
				const mergedItems = Array.from(new Set(current.concat(items.map(item => String(item).trim()).filter(Boolean))));
				const merged = mergedItems.join('\n');
				const addedCount = mergedItems.length - new Set(current).size;
				pushToast({ type: 'success', text: addedCount ? ('Appended ' + addedCount + ' detected taxonomy/attribute query-string key(s).') : 'Query-string whitelist already contains all detected taxonomy/attribute keys.' });
				return merged;
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Query-string populate failed.' });
				return null;
			}
		}

		async function populateDefaultSettingList(settingKey, label) {
			const defaultsPayload = initialDefaults && typeof initialDefaults === 'object' ? initialDefaults : {};
			const value = Object.prototype.hasOwnProperty.call(defaultsPayload, settingKey)
				? String(defaultsPayload[settingKey] || '')
				: '';
			if (!value.trim()) {
				pushToast({ type: 'warning', text: 'No recommended defaults are defined for ' + label + '.' });
				return '';
			}
			pushToast({ type: 'success', text: 'Populated ' + label + ' with recommended defaults.' });
			return value;
		}

		async function populateDeferDelayExclusionDefaults(currentDraft, options) {
			const behavior = options && typeof options === 'object' ? options : {};
			const defaultsPayload = initialDefaults && typeof initialDefaults === 'object' ? initialDefaults : {};
			let defaults = ultracache && typeof ultracache.jsDelayDeferRecommendedExclusions !== 'undefined'
				? String(ultracache.jsDelayDeferRecommendedExclusions || '')
				: '';
			if (!defaults.trim() && Object.prototype.hasOwnProperty.call(defaultsPayload, 'deferJsExcludeList')) {
				defaults = String(defaultsPayload.deferJsExcludeList || '');
			}
			// 2.58.90.03.06: Append Broad WP Dependency Preset is a manual
			// compatibility preset, not a scanner/discovery result. Slider, theme, WooCommerce, Elementor,
			// tracking, popup, and form fragments are left to Scan/Runtime Scan
			// or manual user additions so defaults do not over-protect heavy JS.
			if (!defaults.trim()) {
				pushToast({ type: 'warning', text: __("No recommended JS Do Not Defer or Delay defaults are defined.", 'ultracache') });
				return String(currentDraft || '');
			}
			const merged = mergeUniqueSettingLines(currentDraft, defaults);
			if (merged.added) {
				pushToast({ type: 'success', text: 'Added ' + merged.added + ' missing default Do Not Defer or Delay item(s).' });
			} else if (!behavior.silentWhenUnchanged) {
				pushToast({ type: 'info', text: 'All recommended JS Do Not Defer or Delay defaults are already present.' });
			}
			return merged.value;
		}


		async function populateCssBundleExclusionDefaults(currentDraft) {
			const defaultsPayload = initialDefaults && typeof initialDefaults === 'object' ? initialDefaults : {};
			const defaults = Object.prototype.hasOwnProperty.call(defaultsPayload, 'homepageCssBundleExcludeList')
				? String(defaultsPayload.homepageCssBundleExcludeList || '')
				: '';
			if (!defaults.trim()) {
				pushToast({ type: 'warning', text: __("No recommended CSS Bundle Exclusion defaults are defined.", 'ultracache') });
				return String(currentDraft || '');
			}
			const merged = mergeUniqueSettingLines(currentDraft, defaults);
			pushToast({ type: merged.added ? 'success' : 'info', text: merged.added ? ('Added ' + merged.added + ' missing CSS bundle exclusion default(s).') : 'All recommended CSS bundle defaults are already present.' });
			return merged.value;
		}

			async function scanFrontpageFontPatterns() {
				try {
					const response = await apiRequest('font_patterns_scan', {});
					if (response && response.message) {
						pushToast({ type: response.complete === false ? 'warning' : 'info', text: response.message });
					}
					return response || {};
				} catch (error) {
					pushToast({ type: 'error', text: error && error.message ? error.message : 'Front page font scan failed.' });
					return null;
				}
			}

			async function populateDelayIconFontsDefaults(currentDraft) {
				const response = await scanFrontpageFontPatterns();
				if (!response) {
					return null;
				}
				const items = Array.isArray(response.delayIconFontsList) ? response.delayIconFontsList : [];
				if (!items.length) {
					pushToast({ type: 'warning', text: __("No likely icon font patterns were detected on the front page.", 'ultracache') });
					return String(currentDraft || '');
				}
				const merged = mergeUniqueSettingLines(currentDraft, items.join('\n'));
				pushToast({ type: merged.added ? 'success' : 'info', text: merged.added ? ('Added ' + merged.added + ' detected icon font pattern(s).') : 'All detected icon font patterns are already present.' });
				return merged.value;
			}

			async function populateDelayIconFontExclusionDefaults(currentDraft) {
				const response = await scanFrontpageFontPatterns();
				if (!response) {
					return null;
				}
				const items = Array.isArray(response.delayIconFontsExcludeList) ? response.delayIconFontsExcludeList : [];
				if (!items.length) {
					pushToast({ type: 'warning', text: __("No non-icon front-page font patterns were detected.", 'ultracache') });
					return String(currentDraft || '');
				}
				const merged = mergeUniqueSettingLines(currentDraft, items.join('\n'));
				pushToast({ type: merged.added ? 'success' : 'info', text: merged.added ? ('Added ' + merged.added + ' detected non-icon font pattern(s).') : 'All detected non-icon font patterns are already present.' });
				return merged.value;
			}



		function runtimeJsScanResourceLooksLikeJavaScript(item) {
			const source = String(item && item.source ? item.source : '').trim();
			const detail = String(item && item.detail ? item.detail : '').trim().toLowerCase();
			if (/^(?:script|pendingScript)(?:#|\s|$)/i.test(detail)) {
				return true;
			}
			try {
				const pathname = new URL(source, window.location.origin).pathname || '';
				return /\.(?:m?js)$/i.test(pathname);
			} catch (error) {
				return /\.(?:m?js)(?:[?#]|$)/i.test(source);
			}
		}

		function runtimeJsScanResourceLikelyClientBlocked(item) {
			const message = String(item && item.message ? item.message : '').toLowerCase();
			const detail = String(item && item.detail ? item.detail : '').toLowerCase();
			return /\berr_blocked_by_client\b|blocked by client/i.test(message + ' ' + detail);
		}

		function browserRuntimeJsScanSupportsCredentialless() {
			return !!(window.isSecureContext && typeof window.HTMLIFrameElement !== 'undefined' && 'credentialless' in window.HTMLIFrameElement.prototype);
		}

		function prepareBrowserRuntimeJsScanWindow() {
			const currentSettings = settingsRef.current || {};
			const debugEnabled = !!currentSettings.openBrowserScannerInNewWindowEnabled;
			if (!browserRuntimeJsScanSupportsCredentialless()) {
				const message = __('Browser Runtime Scan requires Chrome or Edge in a secure context because anonymous scanning uses a credentialless browser frame.', 'ultracache');
				pushToast({ type: 'error', text: message });
				return { enabled: debugEnabled, mode: debugEnabled ? 'visible-frame' : 'hidden-frame', unsupported: true, message: message };
			}

			return { enabled: debugEnabled, mode: debugEnabled ? 'visible-frame' : 'hidden-frame' };
		}

		async function resetRealCookieBannerRuntimeScanState(setRuntimeStatus) {
			const currentSettings = settingsRef.current && typeof settingsRef.current === 'object' ? settingsRef.current : {};
			if (!currentSettings.realCookieBannerCompatibilityEnabled) {
				return { ok: true, skipped: true };
			}

			if (typeof setRuntimeStatus === 'function') {
				setRuntimeStatus('Resetting isolated Real Cookie Banner consent state before this Runtime Scan lifecycle…');
			}

			let resetUrl = '';
			try {
				const source = String((ultracache && ultracache.restNonceUrl) || '/wp-admin/admin-ajax.php');
				const parsed = new URL(source, window.location.origin);
				parsed.search = '';
				parsed.hash = '';
				parsed.searchParams.set('action', 'ultracache_rcb_scanner_reset_frame');
				parsed.searchParams.set('uc_rcb_reset', Date.now().toString(36) + Math.random().toString(36).slice(2, 8));
				resetUrl = parsed.toString();
			} catch (error) {
				return { ok: false, reason: 'reset-url-invalid', error: error && error.message ? String(error.message) : String(error || '') };
			}

			const frame = document.createElement('iframe');
			frame.setAttribute('credentialless', '');
			try {
				frame.credentialless = true;
			} catch (error) {
				ignoreExpectedAdminFailure(error);
			}
			frame.setAttribute('aria-hidden', 'true');
			frame.setAttribute('tabindex', '-1');
			frame.setAttribute('title', 'UltraCache Real Cookie Banner scanner state reset');
			frame.style.position = 'fixed';
			frame.style.left = '0';
			frame.style.top = '0';
			frame.style.width = '1px';
			frame.style.height = '1px';
			frame.style.opacity = '0';
			frame.style.pointerEvents = 'none';
			frame.style.zIndex = '-2147483647';

			function isRcbStateName(value) {
				return String(value || '').trim().toLowerCase().indexOf('real_cookie_banner') === 0;
			}

			function matchingStorageKeys(storage) {
				const keys = [];
				for (let index = 0; index < storage.length; index++) {
					const key = storage.key(index);
					if (isRcbStateName(key)) {
						keys.push(String(key));
					}
				}
				return keys;
			}

			function matchingCookieNames(cookieText) {
				return String(cookieText || '').split(';').map((part) => {
					const separator = part.indexOf('=');
					return String(separator === -1 ? part : part.slice(0, separator)).trim();
				}).filter(isRcbStateName);
			}

			function expireCookie(doc, name, path, domain) {
				let value = name + '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=' + path + '; SameSite=Lax';
				if (domain) {
					value += '; Domain=' + domain;
				}
				doc.cookie = value;
			}

			const loadResult = await new Promise((resolve) => {
				let done = false;
				const finish = (value) => {
					if (done) {
						return;
					}
					done = true;
					clearTimeout(timer);
					resolve(value);
				};
				const timer = setTimeout(() => finish({ ok: false, reason: 'reset-frame-timeout' }), 5000);
				frame.addEventListener('load', () => finish({ ok: true, reason: 'load' }), { once: true });
				frame.addEventListener('error', () => finish({ ok: false, reason: 'reset-frame-error-event' }), { once: true });
				frame.src = resetUrl;
				document.body.appendChild(frame);
			});

			if (!loadResult || !loadResult.ok) {
				if (frame.parentNode) {
					frame.parentNode.removeChild(frame);
				}
				return { ok: false, reason: loadResult && loadResult.reason ? String(loadResult.reason) : 'reset-frame-load-failed' };
			}

			try {
				const frameWindow = frame.contentWindow;
				const frameDocument = frameWindow && frameWindow.document ? frameWindow.document : null;
				if (!frameWindow || !frameDocument) {
					throw new Error('reset-frame-inaccessible');
				}

				const localKeys = matchingStorageKeys(frameWindow.localStorage);
				const sessionKeys = matchingStorageKeys(frameWindow.sessionStorage);
				localKeys.forEach((key) => frameWindow.localStorage.removeItem(key));
				sessionKeys.forEach((key) => frameWindow.sessionStorage.removeItem(key));

				const cookieNames = matchingCookieNames(frameDocument.cookie);
				let parsedResetUrl = null;
				try {
					parsedResetUrl = new URL(resetUrl);
				} catch (error) {
					parsedResetUrl = null;
				}
				const pathname = parsedResetUrl ? String(parsedResetUrl.pathname || '/') : '/';
				const adminIndex = pathname.indexOf('/wp-admin/');
				const wpRoot = adminIndex >= 0 ? pathname.slice(0, adminIndex + 1) : '/';
				const paths = Array.from(new Set(['/', wpRoot, wpRoot.replace(/\/$/, '') + '/wp-admin/']));
				const hostname = parsedResetUrl ? String(parsedResetUrl.hostname || '') : '';
				const labels = hostname.split('.').filter(Boolean);
				const parentDomain = labels.length > 2 ? labels.slice(1).join('.') : '';
				const domains = Array.from(new Set(['', hostname, hostname ? '.' + hostname : '', parentDomain, parentDomain ? '.' + parentDomain : ''].filter((value, index, list) => index === 0 || !!value)));
				cookieNames.forEach((name) => {
					paths.forEach((path) => domains.forEach((domain) => expireCookie(frameDocument, name, path || '/', domain)));
				});

				const remainingLocal = matchingStorageKeys(frameWindow.localStorage);
				const remainingSession = matchingStorageKeys(frameWindow.sessionStorage);
				const remainingCookies = matchingCookieNames(frameDocument.cookie);
				const ok = remainingLocal.length === 0 && remainingSession.length === 0 && remainingCookies.length === 0;
				return {
					ok: ok,
					reason: ok ? '' : 'reset-verification-failed',
					clearedLocalStorageKeys: localKeys.length,
					clearedSessionStorageKeys: sessionKeys.length,
					clearedCookieNames: cookieNames.length,
					remainingLocalStorageKeys: remainingLocal,
					remainingSessionStorageKeys: remainingSession,
					remainingCookieNames: remainingCookies,
				};
			} catch (error) {
				return { ok: false, reason: 'reset-frame-inaccessible', error: error && error.message ? String(error.message) : String(error || '') };
			} finally {
				if (frame.parentNode) {
					frame.parentNode.removeChild(frame);
				}
			}
		}


		async function resetComplianzRuntimeScanState(setRuntimeStatus) {
			const currentSettings = settingsRef.current && typeof settingsRef.current === 'object' ? settingsRef.current : {};
			if (!currentSettings.complianzCompatibilityEnabled) {
				return { ok: true, skipped: true };
			}

			if (typeof setRuntimeStatus === 'function') {
				setRuntimeStatus('Resetting isolated Complianz consent state before this Runtime Scan lifecycle…');
			}

			let resetUrl = '';
			try {
				const source = String((ultracache && ultracache.restNonceUrl) || '/wp-admin/admin-ajax.php');
				const parsed = new URL(source, window.location.origin);
				parsed.search = '';
				parsed.hash = '';
				parsed.searchParams.set('action', 'ultracache_complianz_scanner_reset_frame');
				parsed.searchParams.set('uc_cmplz_reset', Date.now().toString(36) + Math.random().toString(36).slice(2, 8));
				resetUrl = parsed.toString();
			} catch (error) {
				return { ok: false, reason: 'reset-url-invalid', error: error && error.message ? String(error.message) : String(error || '') };
			}

			const frame = document.createElement('iframe');
			frame.setAttribute('credentialless', '');
			try {
				frame.credentialless = true;
			} catch (error) {
				ignoreExpectedAdminFailure(error);
			}
			frame.setAttribute('aria-hidden', 'true');
			frame.setAttribute('tabindex', '-1');
			frame.setAttribute('title', 'UltraCache Complianz scanner state reset');
			frame.style.position = 'fixed';
			frame.style.left = '0';
			frame.style.top = '0';
			frame.style.width = '1px';
			frame.style.height = '1px';
			frame.style.opacity = '0';
			frame.style.pointerEvents = 'none';
			frame.style.zIndex = '-2147483647';

			const localStorageNames = ['cmplz_tcf_consent', 'cmplz_ac_string'];
			const sessionStorageNames = ['cmplz_user_data', 'cmplz_id', 'cmplz_cookie_data'];
			function isComplianzCookieName(value) {
				const name = String(value || '').trim().toLowerCase();
				return name.indexOf('cmplz_') === 0 || name === 'usprivacy';
			}

			function existingStorageKeys(storage, names) {
				return names.filter((name) => {
					try {
						return storage.getItem(name) !== null;
					} catch (error) {
						return false;
					}
				});
			}

			function matchingCookieNames(cookieText) {
				return String(cookieText || '').split(';').map((part) => {
					const separator = part.indexOf('=');
					return String(separator === -1 ? part : part.slice(0, separator)).trim();
				}).filter(isComplianzCookieName);
			}

			function expireCookie(doc, name, path, domain) {
				let value = name + '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=' + path + '; SameSite=Lax';
				if (domain) {
					value += '; Domain=' + domain;
				}
				doc.cookie = value;
			}

			const loadResult = await new Promise((resolve) => {
				let done = false;
				const finish = (value) => {
					if (done) {
						return;
					}
					done = true;
					clearTimeout(timer);
					resolve(value);
				};
				const timer = setTimeout(() => finish({ ok: false, reason: 'reset-frame-timeout' }), 5000);
				frame.addEventListener('load', () => finish({ ok: true, reason: 'load' }), { once: true });
				frame.addEventListener('error', () => finish({ ok: false, reason: 'reset-frame-error-event' }), { once: true });
				frame.src = resetUrl;
				document.body.appendChild(frame);
			});

			if (!loadResult || !loadResult.ok) {
				if (frame.parentNode) {
					frame.parentNode.removeChild(frame);
				}
				return { ok: false, reason: loadResult && loadResult.reason ? String(loadResult.reason) : 'reset-frame-load-failed' };
			}

			try {
				const frameWindow = frame.contentWindow;
				const frameDocument = frameWindow && frameWindow.document ? frameWindow.document : null;
				if (!frameWindow || !frameDocument) {
					throw new Error('reset-frame-inaccessible');
				}

				const localKeys = existingStorageKeys(frameWindow.localStorage, localStorageNames);
				const sessionKeys = existingStorageKeys(frameWindow.sessionStorage, sessionStorageNames);
				localKeys.forEach((key) => frameWindow.localStorage.removeItem(key));
				sessionKeys.forEach((key) => frameWindow.sessionStorage.removeItem(key));

				const cookieNames = matchingCookieNames(frameDocument.cookie);
				let parsedResetUrl = null;
				try {
					parsedResetUrl = new URL(resetUrl);
				} catch (error) {
					parsedResetUrl = null;
				}
				const pathname = parsedResetUrl ? String(parsedResetUrl.pathname || '/') : '/';
				const adminIndex = pathname.indexOf('/wp-admin/');
				const wpRoot = adminIndex >= 0 ? pathname.slice(0, adminIndex + 1) : '/';
				const paths = Array.from(new Set(['/', wpRoot, wpRoot.replace(/\/$/, '') + '/wp-admin/']));
				const hostname = parsedResetUrl ? String(parsedResetUrl.hostname || '') : '';
				const labels = hostname.split('.').filter(Boolean);
				const parentDomain = labels.length > 2 ? labels.slice(1).join('.') : '';
				const domains = Array.from(new Set(['', hostname, hostname ? '.' + hostname : '', parentDomain, parentDomain ? '.' + parentDomain : ''].filter((value, index) => index === 0 || !!value)));
				cookieNames.forEach((name) => {
					paths.forEach((path) => domains.forEach((domain) => expireCookie(frameDocument, name, path || '/', domain)));
				});

				const remainingLocal = existingStorageKeys(frameWindow.localStorage, localStorageNames);
				const remainingSession = existingStorageKeys(frameWindow.sessionStorage, sessionStorageNames);
				const remainingCookies = matchingCookieNames(frameDocument.cookie);
				const ok = remainingLocal.length === 0 && remainingSession.length === 0 && remainingCookies.length === 0;
				return {
					ok: ok,
					reason: ok ? '' : 'reset-verification-failed',
					clearedLocalStorageKeys: localKeys.length,
					clearedSessionStorageKeys: sessionKeys.length,
					clearedCookieNames: cookieNames.length,
					remainingLocalStorageKeys: remainingLocal,
					remainingSessionStorageKeys: remainingSession,
					remainingCookieNames: remainingCookies,
				};
			} catch (error) {
				return { ok: false, reason: 'reset-frame-inaccessible', error: error && error.message ? String(error.message) : String(error || '') };
			} finally {
				if (frame.parentNode) {
					frame.parentNode.removeChild(frame);
				}
			}
		}

		async function runBrowserRuntimeJsScanForUrl(url, onStatus, options) {
			const scanOptions = options && typeof options === 'object' ? options : {};
			const scanContext = 'anonymous';
			function setRuntimeStatus(message) {
				if (typeof onStatus === 'function') {
					onStatus(message);
				}
			}

			const scanUrl = String(url || '').trim() || ((ultracache && ultracache.frontendProbeUrl) ? ultracache.frontendProbeUrl : '/');
			const scanId = String(scanOptions.scanId || '').trim() || ('rt_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10));
			const browserWindowState = scanOptions.browserWindow && typeof scanOptions.browserWindow === 'object' ? scanOptions.browserWindow : null;
			const useVisibleFrame = !!(browserWindowState && browserWindowState.enabled);

			if (!browserRuntimeJsScanSupportsCredentialless()) {
				const message = __('Browser Runtime Scan requires Chrome or Edge in a secure context because it needs a cookieless credentialless iframe. No scan result was produced.', 'ultracache');
				setRuntimeStatus(message);
				return {
					available: false,
					source: 'browser-runtime-credentialless-unsupported',
					runtimeErrorCount: 0,
					errors: [],
					resourceErrors: [],
					scanContext: scanContext,
					scannedUrl: sanitizeRuntimeJsScanDisplayUrl(scanUrl),
					failureReason: 'credentialless-unsupported',
					message: message,
				};
			}

			const isolationDiagnostics = {
				realCookieBanner: null,
				complianz: null,
			};
			const isolationWarnings = [];

			const realCookieBannerReset = await resetRealCookieBannerRuntimeScanState(setRuntimeStatus);
			isolationDiagnostics.realCookieBanner = realCookieBannerReset || { ok: false, reason: 'reset-no-result' };
			if (!realCookieBannerReset || !realCookieBannerReset.ok) {
				const reason = realCookieBannerReset && realCookieBannerReset.reason ? String(realCookieBannerReset.reason) : 'reset-unknown-failure';
				isolationWarnings.push({ integration: 'real-cookie-banner', reason: reason, diagnostics: realCookieBannerReset || {} });
				setRuntimeStatus('Real Cookie Banner scanner-state reset did not complete (' + reason + '). Continuing Runtime Scan.');
			}

			const complianzReset = await resetComplianzRuntimeScanState(setRuntimeStatus);
			isolationDiagnostics.complianz = complianzReset || { ok: false, reason: 'reset-no-result' };
			if (!complianzReset || !complianzReset.ok) {
				const reason = complianzReset && complianzReset.reason ? String(complianzReset.reason) : 'reset-unknown-failure';
				isolationWarnings.push({ integration: 'complianz', reason: reason, diagnostics: complianzReset || {} });
				setRuntimeStatus('Complianz scanner-state reset did not complete (' + reason + '). Continuing Runtime Scan.');
			}

			const bridgeRunId = 'run_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 8);
			const bridgeName = 'ultracacheRuntimeJsScanBridge:' + scanId + ':' + bridgeRunId + ':' + encodeURIComponent(window.location.origin);
			const debugFrameId = 'ultracache-runtime-js-debug-frame';
			if (useVisibleFrame) {
				const previousFrame = document.getElementById(debugFrameId);
				if (previousFrame && previousFrame.parentNode) {
					previousFrame.parentNode.removeChild(previousFrame);
				}
			}

			function createRuntimeScanFrame(visible) {
				const frame = document.createElement('iframe');
				frame.setAttribute('credentialless', '');
				try {
					frame.credentialless = true;
				} catch (error) {
					ignoreExpectedAdminFailure(error);
				}
				frame.setAttribute('title', 'UltraCache Browser Runtime Scan');
				frame.style.border = '0';
				// Debug changes presentation, not the responsive page being measured.
				frame.style.width = '1280px';
				frame.style.height = '900px';
				frame.style.position = 'fixed';
				frame.style.right = '18px';
				frame.style.bottom = '18px';
				frame.style.transformOrigin = 'bottom right';
				frame.style.transform = 'scale(' + Math.min(1, (window.innerWidth - 36) / 1280, (window.innerHeight * 0.7) / 900) + ')';

				if (visible) {
					frame.id = debugFrameId;
					frame.style.opacity = '1';
					frame.style.pointerEvents = 'auto';
					frame.style.zIndex = '10020';
					frame.style.background = '#fff';
					frame.style.boxShadow = '0 24px 64px rgba(0,0,0,.55)';
				} else {
					frame.setAttribute('aria-hidden', 'true');
					frame.setAttribute('tabindex', '-1');
					frame.style.opacity = '0';
					frame.style.pointerEvents = 'none';
					frame.style.zIndex = '-2147483647';
				}
				return frame;
			}

			let iframe = null;
			let resolvedScanUrl = '';
			let runtimeUrl = '';
			let expectedOrigin = '';
			let scannerReady = false;
			let settled = false;
			let resolveReport = null;
			let measurementTimer = null;
			const measurementStartedAt = Date.now();
			const reportPromise = new Promise((resolve) => {
				resolveReport = resolve;
			});

			function finish(report) {
				if (settled) {
					return;
				}
				settled = true;
				if (measurementTimer !== null) { clearTimeout(measurementTimer); measurementTimer = null; }
				resolveReport(report || null);
			}

			function frameHref() {
				try {
					return String(iframe.contentWindow && iframe.contentWindow.location ? iframe.contentWindow.location.href : '');
				} catch (error) {
					return '';
				}
			}

			function frameScannerState() {
				try {
					const frameWindow = iframe.contentWindow;
					const frameDocument = frameWindow && frameWindow.document ? frameWindow.document : null;
					const config = frameWindow && frameWindow.ultracacheRuntimeJsScanConfig && typeof frameWindow.ultracacheRuntimeJsScanConfig === 'object'
						? frameWindow.ultracacheRuntimeJsScanConfig
						: null;
					const scanner = frameWindow && frameWindow.__ultracacheRuntimeJsScan && typeof frameWindow.__ultracacheRuntimeJsScan === 'object'
						? frameWindow.__ultracacheRuntimeJsScan
						: null;
					const collectorLoaded = !!(frameDocument && Array.from(frameDocument.scripts || []).some((script) => {
						const src = String(script.src || '');
						if (src.indexOf('runtime-js-scan-collector.js') !== -1) {
							return true;
						}
						const modules = String(script.getAttribute && script.getAttribute('data-ultracache-modules') || '');
						return modules.split(',').map((moduleId) => moduleId.trim()).indexOf('runtime-js-scan-collector') !== -1;
					}));
					return { accessible: true, config: config, scanner: scanner, collectorLoaded: collectorLoaded };
				} catch (error) {
					return { accessible: false, config: null, scanner: null, collectorLoaded: false };
				}
			}

			function installFreshMeasurementFrame(targetRuntimeUrl) {
				if (iframe) {
					iframe.removeEventListener('load', onFrameLoad, false);
					iframe.removeEventListener('error', onFrameError, false);
					try {
						if (iframe && iframe.parentNode) {
							iframe.parentNode.removeChild(iframe);
						}
					} catch (error) {
						ignoreExpectedAdminFailure(error);
					}
				}

				iframe = createRuntimeScanFrame(useVisibleFrame);
				iframe.setAttribute('data-ultracache-runtime-scan-measurement', '1');
				iframe.addEventListener('load', onFrameLoad, false);
				iframe.addEventListener('error', onFrameError, false);
				iframe.name = bridgeName;
				try {
					if (iframe.contentWindow) {
						iframe.contentWindow.name = bridgeName;
					}
				} catch (error) {
					ignoreExpectedAdminFailure(error);
				}
				iframe.src = targetRuntimeUrl;
				document.body.appendChild(iframe);
			}

			function onFrameLoad() {
				if (settled) {
					return;
				}

				const state = frameScannerState();
				const loadedUrl = frameHref() || runtimeUrl;
				const configScanId = state.config && state.config.scanId ? String(state.config.scanId) : '';
				if (!state.accessible || !state.collectorLoaded || !state.scanner || !state.config || configScanId !== scanId) {
					finish({
						__ultracacheFailure: true,
						failureReason: 'collector-not-injected',
						url: loadedUrl,
						collectorLoaded: !!state.collectorLoaded,
						configPresent: !!state.config,
						scannerPresent: !!state.scanner,
						preResolvedTargetRequired: true,
					});
					return;
				}

				scannerReady = true;
				setRuntimeStatus('Runtime scanner ready; collecting browser runtime errors…');
			}

			function onFrameError() {
				finish({
					__ultracacheFailure: true,
					failureReason: 'runtime-frame-load-error',
					url: runtimeUrl,
				});
			}

			setRuntimeStatus('Resolving the final anonymous Runtime Scan target server-side and creating its one-time token…');
			let tokenResponse = null;
			try {
				tokenResponse = await apiRequest('runtime_js_scan_token', {
					scanId: scanId,
					url: scanUrl,
					measurementStage: scanOptions.measurementStage || 'manual',
				});
			} catch (error) {
				const message = error && error.message ? String(error.message) : __('Could not resolve the Runtime Scan target and create its anonymous token.', 'ultracache');
				setRuntimeStatus(message);
				return {
					available: false,
					source: 'browser-runtime-token',
					runtimeErrorCount: 0,
					errors: [],
					resourceErrors: [],
					scanContext: scanContext,
					scannedUrl: sanitizeRuntimeJsScanDisplayUrl(scanUrl),
					failureReason: 'token-failed',
					message: message,
				};
			}

			const scanToken = tokenResponse && tokenResponse.scanToken ? String(tokenResponse.scanToken) : '';
			const tokenUrl = tokenResponse && tokenResponse.url ? String(tokenResponse.url) : String(scanUrl || '');
			resolvedScanUrl = sanitizeRuntimeJsScanDisplayUrl(tokenUrl) || tokenUrl;
			if (sanitizeRuntimeJsScanDisplayUrl(scanUrl) !== resolvedScanUrl) {
				setRuntimeStatus('Anonymous Runtime Scan target resolved server-side to ' + resolvedScanUrl);
			}

			if (!scanToken) {
				const message = __('Runtime Scan token response did not contain a usable token.', 'ultracache');
				setRuntimeStatus(message);
				if (!useVisibleFrame && iframe && iframe.parentNode) {
					iframe.parentNode.removeChild(iframe);
				}
				return {
					available: false,
					source: 'browser-runtime-token',
					runtimeErrorCount: 0,
					errors: [],
					resourceErrors: [],
					scanContext: scanContext,
					scannedUrl: resolvedScanUrl,
					failureReason: 'token-missing',
					message: message,
				};
			}

			runtimeUrl = buildRuntimeJsScanUrl(tokenUrl, scanId, scanToken);
			try {
				expectedOrigin = new URL(runtimeUrl, window.location.origin).origin;
			} catch (error) {
				expectedOrigin = window.location.origin;
			}

			function onRuntimeMessage(event) {
				if (!event || event.source !== iframe.contentWindow || event.origin !== expectedOrigin) {
					return;
				}
				const data = event.data && typeof event.data === 'object' ? event.data : null;
				if (!data || data.channel !== 'ultracache-runtime-js-scan' || String(data.scanId || '') !== scanId) {
					return;
				}
				if (data.type === 'ready') {
					scannerReady = true;
					setRuntimeStatus('Runtime scanner ready; collecting browser runtime errors…');
					return;
				}
				if (data.type !== 'completed') {
					return;
				}
				const payload = data.payload && typeof data.payload === 'object' ? data.payload : null;
				if (!payload || !payload.completed || String(payload.scanId || '') !== scanId) {
					return;
				}
				finish(payload);
			}

			window.addEventListener('message', onRuntimeMessage, false);
			setRuntimeStatus(useVisibleFrame
				? 'Loading Runtime Scan in a fresh visible Browser Scanner measurement frame…'
				: 'Loading Runtime Scan in a fresh isolated anonymous measurement frame…');
			let rawReport = null;
			try {
				// Admin measurement only; no timer is installed on ordinary visits.
				measurementTimer = setTimeout(() => {
					const state = frameScannerState();
					finish({ __ultracacheFailure: true, failureReason: 'runtime-measurement-timeout', url: frameHref() || runtimeUrl,
						collectorLoaded: !!state.collectorLoaded, configPresent: !!state.config, scannerPresent: !!state.scanner,
						elapsedMs: Date.now() - measurementStartedAt });
				}, 60000);
				installFreshMeasurementFrame(runtimeUrl);
				setRuntimeStatus('Collecting browser runtime errors…');
				rawReport = await reportPromise;
			} finally {
				if (measurementTimer !== null) { clearTimeout(measurementTimer); measurementTimer = null; }
				window.removeEventListener('message', onRuntimeMessage, false);
				if (iframe) {
					iframe.removeEventListener('load', onFrameLoad, false);
					iframe.removeEventListener('error', onFrameError, false);
				}
				if (!useVisibleFrame || (rawReport && rawReport.failureReason === 'runtime-measurement-timeout')) {
					try {
						if (iframe && iframe.parentNode) {
							iframe.parentNode.removeChild(iframe);
						}
					} catch (error) {
						ignoreExpectedAdminFailure(error);
					}
				}
			}

			if (rawReport && rawReport.__ultracacheFailure) {
				const loadedUrl = sanitizeRuntimeJsScanDisplayUrl(rawReport.url || resolvedScanUrl || scanUrl);
				const failureMessage = rawReport.failureReason === 'collector-not-injected'
					? __('Runtime Scan loaded the pre-resolved anonymous frontend target, but the verified collector was not injected. No browser measurement is available for this target; the scanner will report this exact target failure without reusing the browser context.', 'ultracache')
					: (rawReport.failureReason === 'runtime-measurement-timeout'
						? __('Runtime Scan timed out before the browser completed its measurement. No clean result was recorded.', 'ultracache')
						: __('Runtime Scan could not load the isolated anonymous frontend frame.', 'ultracache'));
				setRuntimeStatus(failureMessage);
				pushToast({ type: 'error', text: failureMessage });
				return {
					available: false,
					source: useVisibleFrame ? 'browser-runtime-debug-frame' : 'browser-runtime-iframe',
					runtimeErrorCount: 0,
					errors: [],
					resourceErrors: [],
					scanContext: scanContext,
					scannedUrl: loadedUrl,
					failureReason: String(rawReport.failureReason || 'runtime-frame-failed'),
					message: failureMessage,
					diagnostics: {
						resolvedUrl: resolvedScanUrl,
						loadedUrl: loadedUrl,
						collectorLoaded: !!rawReport.collectorLoaded,
						configPresent: !!rawReport.configPresent,
						scannerPresent: !!rawReport.scannerPresent,
						scannerReady: !!scannerReady,
						elapsedMs: Math.max(0, Number(rawReport.elapsedMs || 0)),
					},
				};
			}

			if (!rawReport || !rawReport.completed) {
				const failureMessage = __('Runtime Scan failed because the isolated frontend frame did not return a completed browser error payload. No clean result was recorded.', 'ultracache');
				setRuntimeStatus(failureMessage);
				pushToast({ type: 'error', text: failureMessage });
				return {
					available: false,
					source: useVisibleFrame ? 'browser-runtime-debug-frame' : 'browser-runtime-iframe',
					runtimeErrorCount: 0,
					errors: [],
					resourceErrors: [],
					scanContext: scanContext,
					scannedUrl: resolvedScanUrl || sanitizeRuntimeJsScanDisplayUrl(scanUrl),
					failureReason: 'incomplete-report',
					message: failureMessage,
				};
			}

			const reportDebug = rawReport.debug && typeof rawReport.debug === 'object' ? rawReport.debug : {};
			if (reportDebug.credentialless !== true) {
				const failureMessage = __('Runtime Scan refused the result because the browser did not confirm a credentialless anonymous frame. No differential was produced.', 'ultracache');
				setRuntimeStatus(failureMessage);
				pushToast({ type: 'error', text: failureMessage });
				return {
					available: false,
					source: useVisibleFrame ? 'browser-runtime-debug-frame' : 'browser-runtime-iframe',
					runtimeErrorCount: 0,
					errors: [],
					resourceErrors: [],
					scanContext: scanContext,
					scannedUrl: sanitizeRuntimeJsScanDisplayUrl(rawReport.url || resolvedScanUrl || scanUrl),
					failureReason: 'credentialless-not-confirmed',
					message: failureMessage,
					rawReport: rawReport,
				};
			}

            try {
                await apiRequest('runtime_js_scan_submit', Object.assign({}, rawReport, { measurementStage: scanOptions.measurementStage || 'manual' }));
            } catch (error) {
                pushToast({ type: 'error', text: 'Runtime scan finished but its report could not be saved: ' + String(error.message || error) });
            }
			const allErrors = Array.isArray(rawReport.errors) ? rawReport.errors : [];
			const resourceErrors = allErrors
				.filter((item) => item && String(item.kind || '').toLowerCase() === 'resource-error')
				.map((item) => Object.assign({}, item, {
					isJavaScript: runtimeJsScanResourceLooksLikeJavaScript(item),
					likelyClientBlocked: runtimeJsScanResourceLikelyClientBlocked(item),
				}));
			const runtimeErrors = allErrors.filter((item) => item && String(item.kind || '').toLowerCase() !== 'resource-error');
			const failedJavaScriptResources = resourceErrors.filter((item) => item && item.isJavaScript);
			const likelyBlockedJavaScriptResources = failedJavaScriptResources.filter((item) => item && item.likelyClientBlocked);
			// A completed collector is usable evidence even if another script did
			// not load. Keep that resource's failure without cancelling independent
			// exceptions, functional checks, repairs or subsequent site targets.
			const resourceMessage = failedJavaScriptResources.length
				? 'Runtime Scan completed with ' + failedJavaScriptResources.length + ' failed JavaScript resource(s); independent checks and error collection continued.' : '';
			const result = {
				available: true,
				classificationAudit: rawReport.classificationAudit && typeof rawReport.classificationAudit === 'object' ? rawReport.classificationAudit : null,
				classificationStatus: runtimeScanClassificationStatus(rawReport.classificationAudit),
				source: useVisibleFrame ? 'browser-runtime-debug-frame' : 'browser-runtime-iframe',
				runtimeErrorCount: runtimeErrors.length,
				resourceErrorCount: resourceErrors.length,
				javascriptResourceErrorCount: failedJavaScriptResources.length,
				blockedResourceCount: likelyBlockedJavaScriptResources.length,
				blockedResources: likelyBlockedJavaScriptResources,
				scanContaminated: false,
				failureReason: '',
				resourceFailureReason: likelyBlockedJavaScriptResources.length ? 'client-script-blocked' : (failedJavaScriptResources.length ? 'javascript-resource-load-failed' : ''),
				message: resourceMessage,
				errors: runtimeErrors,
				resourceErrors: resourceErrors,
                    functionalChecks: Array.isArray(rawReport.functionalChecks) ? rawReport.functionalChecks : [],
				scripts: Array.isArray(rawReport.scripts) ? rawReport.scripts : [],
				scanContext: scanContext,
				scannedUrl: sanitizeRuntimeJsScanDisplayUrl(rawReport.url || resolvedScanUrl || scanUrl),
				completed: true,
				// The original report is already submitted to the scan queue.
				// Keep one normalized result in repair and Wizard checkpoints.
				isolationDiagnostics: isolationDiagnostics,
				isolationWarnings: isolationWarnings.slice(),
			};

			if (result.classificationStatus === 'warning') {
				setRuntimeStatus('Browser measurement completed, but UltraCache-owned runtime classification remains incomplete. Review the runtime registry diagnostics.');
			} else if (runtimeErrors.length) {
				setRuntimeStatus('Runtime Scan captured ' + runtimeErrors.length + ' browser error(s).');
			} else if (resourceMessage) {
				setRuntimeStatus(resourceMessage);
			} else {
				setRuntimeStatus('Runtime Scan completed with no browser JavaScript errors captured.');
			}
			return result;
		}

		async function runJsDelaySafetyScanForUrl(url, onProgress, scanOptions) {
			const options = scanOptions && typeof scanOptions === 'object' ? scanOptions : {};
			let scanUrl = String(url || '').trim() || ((ultracache && ultracache.frontendProbeUrl) ? ultracache.frontendProbeUrl : '/');
			const sessionKey = 'ultracache_js_dependency_scan_active_v1';
			const reportProgress = typeof onProgress === 'function' ? onProgress : function() {};
			const progressLogRef = { lines: [], lastProgress: {} };
			const projectProgressPopup = function(progress, message, active, failed) {
				const incomingProgress = progress && typeof progress === 'object' ? progress : {};
				const data = Object.assign({}, progressLogRef.lastProgress || {}, incomingProgress);
				progressLogRef.lastProgress = data;
				const phase = String(data.phase || (active ? 'prepare' : (failed ? 'failed' : 'complete')));
				const totalFiles = Math.max(0, Number(data.totalFiles || 0));
				const processedFiles = totalFiles > 0
					? Math.min(totalFiles, Math.max(0, Number(data.processedFiles || 0)))
					: Math.max(0, Number(data.processedFiles || 0));
				const cleanMessage = String(message || '').trim();
				if (cleanMessage && progressLogRef.lines[progressLogRef.lines.length - 1] !== cleanMessage) {
					progressLogRef.lines = progressLogRef.lines.concat([cleanMessage]).slice(-10);
				}
				const stageLabel = phase === 'analyze'
					? 'Analyzing local JavaScript'
					: (phase === 'correlate' ? 'Correlating dependency evidence' : (phase === 'complete' ? 'Complete' : (phase === 'failed' ? 'Failed' : 'Preparing page inventory')));
				setProcess({
					type: 'js_dependency_scan',
					active: !!active,
					label: __('Analyzing HTML JS Dependencies', 'ultracache'),
					current: processedFiles,
					total: totalFiles,
					queueBuilding: phase === 'prepare',
					logs: progressLogRef.lines.slice(),
					startTime: Date.now(),
					cancellable: false,
					cancelRequested: false,
					showWhenInactive: !active && !options.embeddedProgress,
					complete: !active && !failed,
					currentStageLabel: stageLabel,
					currentItem: '',
					jsTotalScripts: Math.max(0, Number(data.totalScripts || 0)),
					jsTotalFiles: totalFiles,
					jsProcessedFiles: processedFiles,
					jsCacheHits: Math.max(0, Number(data.cacheHits || 0)),
					jsFreshFiles: Math.max(0, Number(data.freshlyAnalyzedFiles || 0)),
					jsProgressPercent: Math.max(0, Math.min(100, Number(data.progressPercent || (active ? 0 : 100)))),
					failed: !!failed,
				});
			};
			const publishProgress = function(progress, message) {
				reportProgress(progress || {}, message || 'Analyzing HTML JS dependencies…');
				projectProgressPopup(progress || {}, message || 'Analyzing HTML JS dependencies…', true, false);
			};
			const readStoredJob = function() {
				try {
					const raw = window.sessionStorage ? window.sessionStorage.getItem(sessionKey) : '';
					const parsed = raw ? JSON.parse(raw) : null;
					return parsed && parsed.id ? parsed : null;
				} catch (error) {
					return null;
				}
			};
			const storeJob = function(job) {
				if (!job || !job.id) {
					return;
				}
				try {
					if (window.sessionStorage) {
						window.sessionStorage.setItem(sessionKey, JSON.stringify({ id: String(job.id), url: scanUrl }));
					}
				} catch (error) {
					// Browser storage is an optional resume hint; server-side URL deduplication remains authoritative.
				}
			};
			const clearStoredJob = function(jobId) {
				try {
					if (!window.sessionStorage) {
						return;
					}
					const stored = readStoredJob();
					if (!stored || !jobId || String(stored.id) === String(jobId)) {
						window.sessionStorage.removeItem(sessionKey);
					}
				} catch (error) {
					// Ignore optional browser-storage cleanup failures.
				}
			};

			let resumeHint = null;
			let resumeJob = null;
			if (options.resumeOnly) {
				resumeHint = readStoredJob();
				if (!resumeHint || !String(resumeHint.url || '').trim()) {
					return null;
				}
				scanUrl = String(resumeHint.url || '').trim();
				try {
					const statusResponse = await apiRequest('queue_status', { id: resumeHint.id });
					resumeJob = statusResponse && statusResponse.job ? statusResponse.job : null;
					if (!resumeJob || !resumeJob.id || resumeJob.action !== 'js_dependency_scan' || typeof resumeJob.status !== 'string' || !resumeJob.status.trim()) {
						throw new Error('HTML JS dependency analysis did not return saved job progress.');
					}
				} catch (error) {
					if (error && error.rest && error.rest.status === 404 && error.rest.code === 'ultracache_action_job_not_found') {
						clearStoredJob(resumeHint.id);
					} else {
						reportNonFatalAdminError('html.dependencies.resume', error, { severity: 'warning', userVisible: !options.silent, pushToast: pushToast, dedupeKey: 'html.dependencies.resume:' + resumeHint.id });
					}
					return null;
				}
			}

			const settingsBarrier = lastSettingsSavePromiseRef.current;
			const completed = await enqueueUiOperation('js_dependency_scan', 'HTML JS Dependency Scan', async (toastId) => {
				let job = null;
				if (options.resumeOnly) {
					job = resumeJob;
				} else {
					await syncQueuedSettingsBeforeAction(settingsBarrier);
					const queued = await apiRequest('queue_action', { action: 'js_dependency_scan', params: { url: scanUrl } });
					job = queued && queued.job ? queued.job : null;
					if (!job || !job.id) {
						throw new Error('HTML JS dependency analysis job was not created.');
					}
					storeJob(job);
				}

				publishProgress(job && job.progress ? job.progress : {}, job && job.message ? job.message : 'Preparing HTML JS dependency analysis…');

				while (['done', 'failed'].indexOf(job.status) === -1) {
					const response = await apiRequest('queue_run', { id: job.id });
					const nextJob = response && response.job;
					if (!nextJob || !nextJob.id || typeof nextJob.status !== 'string' || !nextJob.status.trim()) {
						throw new Error('HTML JS dependency analysis did not return saved job progress.');
					}
					job = nextJob;
					publishProgress(job && job.progress ? job.progress : {}, job && job.message ? job.message : 'Analyzing HTML JS dependencies…');
					if (job && job.status === 'running') {
						await sleep(500);
					} else if (job && job.status === 'queued') {
						await sleep(40);
					}
				}

				clearStoredJob(job.id);
				if (job.status !== 'done') {
					throw new Error(job.message || 'HTML JS dependency analysis failed.');
				}

				const result = job.result || {};
				applyDashboardPayload(result);
				if (result && result.performanceProfile) {
					setPerformanceProfile(result.performanceProfile);
				}
				return job;
			}, {
				processingText: options.resumeOnly ? 'Resuming HTML JS dependency analysis…' : 'Analyzing HTML JS dependencies…',
				successText: 'HTML JS dependency analysis completed.',
				failedText: 'HTML JS dependency analysis failed.',
			});

			if (!completed) {
				projectProgressPopup({ phase: 'failed', progressPercent: 100 }, 'HTML JS dependency analysis failed.', false, true);
				return null;
			}
			projectProgressPopup(completed && completed.progress ? completed.progress : { phase: 'complete', progressPercent: 100 }, completed && completed.message ? completed.message : 'HTML JS dependency analysis completed.', false, false);
			const result = completed && completed.result ? completed.result : {};
			const profile = result && result.performanceProfile ? result.performanceProfile : null;
			const scan = result.jsDependencyScan || (profile && profile.jsDelaySafetyScan ? profile.jsDelaySafetyScan : null);
			if (!scan || !scan.available) {
				if (!options.resumeOnly && !options.silent) {
					pushToast({ type: 'warning', text: __('HTML JS dependency analysis was not available for this URL.', 'ultracache') });
				}
				return { available: false, source: 'html-strong-dependency-analysis', suggestions: [], suggestionCount: 0, missingCount: 0, scannedUrl: scanUrl };
			}
			const strongSuggestions = Array.isArray(scan.strongSuggestions) ? scan.strongSuggestions : [];
			const enrichedScan = Object.assign({}, scan, {
				available: true,
				source: 'html-strong-dependency-analysis',
				suggestions: strongSuggestions,
				suggestionCount: Number(scan.strongSuggestionCount || strongSuggestions.length || 0),
				missingCount: Number(scan.strongMissingCount || 0),
				alreadySafeguardedCount: Number(scan.strongAlreadySafeguardedCount || 0),
				otherHeuristicSuggestionCount: Number(scan.suggestionCount || 0),
				scannedUrl: (profile && (profile.profileUrl || profile.url)) ? (profile.profileUrl || profile.url) : scanUrl,
				scannedAt: result.scannedAt || (profile && profile.scannedAt ? profile.scannedAt : ''),
			});
			if (!options.silent) {
				pushToast({
					type: enrichedScan.missingCount ? 'warning' : 'success',
					text: enrichedScan.missingCount
						? ('Found ' + enrichedScan.missingCount + ' strong JS dependency suggestion(s).')
						: 'No missing high-confidence silent JS dependency conflicts were found for this URL.'
				});
			}
			return enrichedScan;
		}

		function updateMediaOptimizationSetting(value) {

			queueSettingsPatch({
				mediaOptimizationEnabled: value,
			});
		}


		function updateSliderSafeModeSetting(value) {
			queueSettingsPatch({
				sliderSafeModeEnabled: value,
			});
		}

		function normalizeOptimalBackendProbeResult(backend, response, error) {
			const source = response && typeof response === 'object' ? response : (error && error.data && typeof error.data === 'object' ? error.data : null);
			const message = error && error.message ? String(error.message) : (source && source.message ? String(source.message) : '');
			if (!error && source && source.success) {
				return { backend: backend, status: 'available', success: true, message: message || (backend.toUpperCase() + ' backend probe passed.'), response: source };
			}
			if (!error && source && source.success === false) {
				return { backend: backend, status: 'unavailable', success: false, message: message || (backend.toUpperCase() + ' backend is unavailable.'), response: source };
			}
			return { backend: backend, status: 'indeterminate', success: false, message: message || ('Could not verify ' + backend.toUpperCase() + ' backend availability.'), response: null };
		}

		async function probeObjectCacheBackendForOptimalSettings(backend, basePatch) {
			// Optimal setup probes the persisted infrastructure configuration. In particular,
			// do not send the redacted client-side Redis password field back as an empty
			// override; the server-side probe must use the stored/externally-managed secret.
			void basePatch;
			const payload = {
				backend: backend,
				capabilityProbe: true,
				skipPayloadProbe: true,
			};
			try {
				const response = await apiRequest('object_cache_test', payload);
				return normalizeOptimalBackendProbeResult(backend, response, null);
			} catch (error) {
				return normalizeOptimalBackendProbeResult(backend, null, error);
			}
		}

		function warnIndeterminateOptimalProbe(result, optional = false) {
			if (result && result.status === 'indeterminate') {
				const backend = String(result.backend || '').toUpperCase();
				const message = (optional ? 'Optional ' + backend + ' fallback' : backend + ' automatic candidate')
					+ ' could not be checked. Continuing with other candidates. ' + String(result.message || '');
				reportNonFatalAdminError('wizard.object-cache-probe.' + String(result.backend || 'unknown'), new Error(message), {
					severity: 'error', userVisible: true, pushToast, toastType: 'warning',
				});
			}
		}

		async function getOptimalDiskFallbackPatch() {
			const diskResult = await probeObjectCacheBackendForOptimalSettings('disk', {});
			warnIndeterminateOptimalProbe(diskResult, true);
			return diskResult.status === 'available' ? 'disk' : 'none';
		}

		async function getOptimalSqliteFallbackPatch(basePatch) {
			const sqliteResult = await probeObjectCacheBackendForOptimalSettings('sqlite', basePatch || {});
			warnIndeterminateOptimalProbe(sqliteResult, true);
			return sqliteResult.status === 'available' ? 'sqlite' : await getOptimalDiskFallbackPatch();
		}

		async function getOptimalObjectCachePatch(basePatch, preferredBackend = '') {
			// An explicit choice is applied and runtime-verified by the normal save path.
			// A separate capability request must not veto that real activation attempt.
			// Without a choice, discover candidates in Redis > APCu > SQLite > Disk order.
			const selected = String(preferredBackend || '').trim().toLowerCase();
			if (['redis', 'apcu', 'sqlite', 'disk'].indexOf(selected) !== -1) {
				if (selected === 'redis') {
					const apcuFallbackResult = await probeObjectCacheBackendForOptimalSettings('apcu', basePatch);
					warnIndeterminateOptimalProbe(apcuFallbackResult, true);
					return {
						objectCacheEnabled: true,
						objectCacheBackend: 'redis',
						objectCacheFallbackBackend: apcuFallbackResult.status === 'available' ? 'apcu' : await getOptimalSqliteFallbackPatch(basePatch),
					};
				}
				if (selected === 'apcu') {
					return {
						objectCacheEnabled: true,
						objectCacheBackend: 'apcu',
						objectCacheFallbackBackend: await getOptimalSqliteFallbackPatch(basePatch),
					};
				}
				if (selected === 'sqlite') {
					return {
						objectCacheEnabled: true,
						objectCacheBackend: 'sqlite',
						objectCacheFallbackBackend: await getOptimalDiskFallbackPatch(),
					};
				}
				return {
					objectCacheEnabled: true,
					objectCacheBackend: 'disk',
					objectCacheFallbackBackend: 'none',
				};
			}

			const redisResult = await probeObjectCacheBackendForOptimalSettings('redis', basePatch);
			warnIndeterminateOptimalProbe(redisResult);

			if (redisResult.status === 'available') {
				const apcuFallbackResult = await probeObjectCacheBackendForOptimalSettings('apcu', basePatch);
				warnIndeterminateOptimalProbe(apcuFallbackResult, true);
				return {
					objectCacheEnabled: true,
					objectCacheBackend: 'redis',
					objectCacheFallbackBackend: apcuFallbackResult.status === 'available' ? 'apcu' : await getOptimalSqliteFallbackPatch(basePatch),
				};
			}

			const apcuResult = await probeObjectCacheBackendForOptimalSettings('apcu', basePatch);
			warnIndeterminateOptimalProbe(apcuResult);

			if (apcuResult.status === 'available') {
				return {
					objectCacheEnabled: true,
					objectCacheBackend: 'apcu',
					objectCacheFallbackBackend: await getOptimalSqliteFallbackPatch(basePatch),
				};
			}

			const sqliteResult = await probeObjectCacheBackendForOptimalSettings('sqlite', basePatch);
			warnIndeterminateOptimalProbe(sqliteResult);
			if (sqliteResult.status === 'available') {
				return {
					objectCacheEnabled: true,
					objectCacheBackend: 'sqlite',
					objectCacheFallbackBackend: await getOptimalDiskFallbackPatch(),
				};
			}

			const diskResult = await probeObjectCacheBackendForOptimalSettings('disk', basePatch);
			warnIndeterminateOptimalProbe(diskResult);
			if (diskResult.status === 'available') {
				return {
					objectCacheEnabled: true,
					objectCacheBackend: 'disk',
					objectCacheFallbackBackend: 'none',
				};
			}

			throw new Error('No persistent Object Cache backend could be selected automatically. Review the probe results or choose a backend explicitly.');
		}


		async function inspectCacheDecision() {
			if (inspectBusy || !String(inspectUrl || '').trim()) {
				return;
			}

			setInspectBusy(true);
			try {
				const response = await apiRequest('inspect_url', { url: String(inspectUrl || '').trim() });
				setInspectResult(response || null);
			} catch (error) {
				setInspectResult(null);
				pushToast({
					type: 'error',
					text: error && error.message ? error.message : 'Failed to inspect URL.',
				});
			} finally {
				setInspectBusy(false);
			}
		}



		async function beginManualMediaSession(preferredToken = '', workId = '', onWaiting = null) {
			return beginMediaManualSession({
				mediaFormat: getSelectedMediaQueueFormat(),
				preferredToken: String(preferredToken || manualMediaSessionTokenRef.current || ''),
				workId: String(workId || ''),
				onWaiting,
				setToken: (token) => {
					manualMediaSessionTokenRef.current = token;
				},
			});
		}

		async function endManualMediaSession(token, resumeBackground = true, onFailure) {
			return endMediaManualSession({
				mediaFormat: getSelectedMediaQueueFormat(),
				token: String(token || ''),
				currentToken: String(manualMediaSessionTokenRef.current || ''),
				resumeBackground: resumeBackground !== false,
				onFailure,
				clearToken: (ownerToken) => {
					if (manualMediaSessionTokenRef.current === ownerToken) {
						manualMediaSessionTokenRef.current = '';
					}
				},
			});
		}


		async function beginManualWarmSession(state, preferredToken) {
			try {
				const result = await apiRequest('manual_warm_session', {
					action: 'begin',
					token: String(preferredToken || ''),
					jobType: String(state && state.type ? state.type : 'warm'),
				});
				if (!result || !result.success || !result.token) {
					throw new Error(result && result.message ? result.message : __('Could not update manual warm-up priority.', 'ultracache'));
				}
				return String(result.token);
			} catch (error) {
				// Authentication still belongs to the actual REST permission check.
				if (error && error.rest && [401, 403].includes(Number(error.rest.status))) { throw error; }
				reportNonFatalAdminError('warmup.priority.begin', error, { severity: 'error', dedupeWindowMs: 0, userVisible: false });
				pushToast({ type: 'error', text: __('Warm-up priority could not be updated. The selected warm-up will continue.', 'ultracache') + ' ' + (error && error.message ? error.message : '') });
				return '';
			}
		}

		async function pauseManualWarmSession(token) {
			const result = await apiRequest('manual_warm_session', {
				action: 'pause',
				token: String(token || ''),
			});
			return !!(result && result.success);
		}

		async function cancelManualWarmSession(token) {
			const result = await apiRequest('manual_warm_session', {
				action: 'cancel',
				token: String(token || ''),
			});
			return !!(result && result.success);
		}

		async function endManualWarmSession(token) {
			const result = await apiRequest('manual_warm_session', {
				action: 'end',
				token: String(token || ''),
			});
			return !!(result && result.success);
		}

		function persistJobState(job) {
			if (job && job.type) {
				saveJob(job);
				setSavedJob(job);
			} else {
				clearSavedJob();
				setSavedJob(null);
			}
		}

		function setCurrentWarmupGeneration(value) {
			const next = Math.max(0, Number(value || 0));
			warmupGenerationRef.current = next;
			ultracache.warmupGeneration = next;
			setWarmupGeneration(next);
		}


		function getJobControls(type) {
			return getSavedJobControls(savedJob, type, {
				isWarmJobType,
				warmupGeneration: Number(warmupGenerationRef.current || 0),
			});
		}



		function updateProcessState(state, overrides = {}) {
			setProcess(buildProcessState(state, overrides));
		}


		function requestCancel() {
			if (!process.active || cancelRequestedRef.current) {
				return;
			}
			cancelRequestedRef.current = true;
			setProcess((prev) => Object.assign({}, prev, { cancelRequested: true }));
		}


		async function runJob(job, forceRestart, existingManualSessionToken = '', continuation = null) {
			const runner = createJobRunner({
				isWarmJobType,
				getWarmScopeForType,
				getWarmupGeneration: () => Number(warmupGenerationRef.current || 0),
				isCancelled: () => !!cancelRequestedRef.current,
				resetCancel: () => {
					cancelRequestedRef.current = false;
				},
				setBusy,
				updateProcessState,
				persistJobState: async state => {
					persistJobState(state);
					if (state && continuation && typeof continuation.onCheckpoint === 'function') {
						try { await continuation.onCheckpoint(state); }
						catch (error) {
							try { reportNonFatalAdminError('wizard.warm_progress', error, {severity: 'error', userVisible: true, pushToast}); }
							catch (_) { /* Keep the selected crawl independent of diagnostic transport. */ }
						}
					}
				},
				fetchBatch: fetchJobBatch,
				processItem: processJobItem,
				pushToast,
				shouldAcquireExclusiveSession: (type) => type === 'media' || isWarmJobType(type),
				beginExclusiveSession: (state, preferredToken) => isWarmJobType(state.type)
					? beginManualWarmSession(state, preferredToken)
					: beginManualMediaSession(preferredToken),
				endExclusiveSession: (state, token) => isWarmJobType(state.type)
					? endManualWarmSession(token)
					: endManualMediaSession(token),
				pauseExclusiveSession: (state, token) => isWarmJobType(state.type)
					? cancelManualWarmSession(token)
					: true,
				failExclusiveSession: (state, token) => isWarmJobType(state.type)
					? pauseManualWarmSession(token)
					: true,
				shouldReleaseExclusiveSessionOnExit: (state, completed) => state.type === 'media' || !!completed,
				getBatchStatePatch: (state, batch) => {
					const mediaQueueCompleted = state.type === 'media' ? Math.max(0, Number(batch.queueCompleted || 0)) : 0;
					return {
						total: Math.max(Number(state.total || 0), Number(batch.total || 0), mediaQueueCompleted),
						processed: state.type === 'media' ? Math.max(Number(state.processed || 0) - Number(batch.outputRequeued || 0), mediaQueueCompleted) : Number(state.processed || 0),
						queueBuilding: state.type === 'media' ? !!batch.queueBuilding : false,
						queueStatusErrorCount: Number(state.queueStatusErrorCount || 0) + (batch.queueStatusErrors || []).length,
						outputDiscoveryCursor: state.type === 'media' ? Number(batch.outputDiscoveryCursor || 0) : state.outputDiscoveryCursor,
						outputDiscoveryComplete: state.type === 'media' ? !!batch.outputDiscoveryComplete : state.outputDiscoveryComplete,
						outputDiscoveryState: state.type === 'media' ? batch.outputDiscoveryState : state.outputDiscoveryState,
						outputDiscoveryErrors: Number(state.outputDiscoveryErrors || 0) + (batch.outputDiscoveryFailures || []).length,
						outputDiscoveryIncomplete: !!state.outputDiscoveryIncomplete || (batch.outputDiscoveryFailures || []).length > 0,
						preparationRetry: (batch.outputDiscoveryFailures || []).length ? { phase: 'preflight', requeued: 0 } : state.preparationRetry,
					};
				},
				shouldMeasureEta: (type) => type === 'media',
				decorateStateAfterItem: (state, result) => ({
					label: state.type === 'media' && (Number(state.avifCount || 0) + Number(state.webpCount || 0) + result.avifIncrement + result.webpIncrement > 0) ? 'Optimizing Media' : state.label,
				}),
				buildCompletionNotice: (state) => {
					const languageSuffix = state && state.language ? ' [' + String(state.language) + ']' : '';
					const failedCount = Math.max(0, Number(state.failedCount || 0));
					const skippedCount = Math.max(0, Number(state.skippedCount || 0));
					const successCount = Math.max(0, Number(state.successCount || 0));
					const varnishWarmedCount = Math.max(0, Number(state.varnishWarmedCount || 0));
					const liteSpeedWarmedCount = Math.max(0, Number(state.liteSpeedWarmedCount || 0));
					const varnishSummary = varnishWarmedCount > 0
						? ' Varnish: ' + varnishWarmedCount + ' warmed.'
						: '';
					const liteSpeedSummary = liteSpeedWarmedCount > 0
						? ' LiteSpeed: ' + liteSpeedWarmedCount + ' warmed.'
						: '';
					let finalNotice = { type: 'success', text: isWarmJobType(state.type) ? 'Cache warming complete.' : (state.forceRegenerateExisting ? 'Media regeneration complete.' : 'Media optimization complete.') };
					if (isWarmJobType(state.type)) {
						const subject = (isWarmCssJobType(state.type) ? (getWarmScopeForType(state.type) === 'menu' ? 'Menu HTML + CSS bundle warm' : 'Full site HTML + CSS bundle warm') : 'Cache warming') + languageSuffix;
						if (failedCount > 0) {
							finalNotice = {
								type: 'warning',
								text: subject + ' completed with ' + failedCount + ' failed URL' + (failedCount === 1 ? '' : 's') + ', ' + successCount + ' cached, ' + skippedCount + ' skipped.',
							};
						} else if (skippedCount > 0) {
							finalNotice = {
								type: 'success',
								text: subject + ' complete: ' + successCount + ' cached, ' + skippedCount + ' skipped.',
							};
						} else {
							finalNotice = { type: 'success', text: subject + ' complete: ' + successCount + ' cached.' };
						}
						if (state.cssPreparationFailed) {
							finalNotice.type = 'warning';
							finalNotice.text = 'HTML crawl' + languageSuffix + ' completed: ' + successCount + ' cached, ' + skippedCount + ' skipped, ' + failedCount + ' failed URL(s). CSS preparation failed; review the recorded error.';
						}
						if (Number(state.discoveryErrorCount || 0) > 0) {
							finalNotice.type = 'warning';
							finalNotice.text += ' URL discovery reported ' + Number(state.discoveryErrorCount) + ' failure(s); some sources could not be included. Use Dashboard messages to review and retry them.';
						}
						if (varnishSummary) {
							finalNotice.text += varnishSummary;
						}
						if (liteSpeedSummary) {
							finalNotice.text += liteSpeedSummary;
						}
					} else if (failedCount > 0) {
						finalNotice = { type: 'warning', text: 'Media optimization completed with ' + failedCount + ' failed item' + (failedCount === 1 ? '' : 's') + '.' };
					}
					if (state.type === 'media' && Number(state.outputDiscoveryErrors || 0) > 0) {
						finalNotice.type = 'warning';
						if (state.outputDiscoveryIncomplete) {
							finalNotice.text = 'Known media work finished' + (failedCount > 0 ? ' with ' + failedCount + ' failed item(s)' : '')
								+ '; output discovery reported ' + Number(state.outputDiscoveryErrors) + ' failure(s). Resume to retry discovery and continue the selected conversion.';
						} else {
							finalNotice.text += ' Earlier discovery errors were recovered; see Dashboard messages.';
						}
					}
					if (state.type === 'media' && Number(state.queueStatusErrorCount || 0) > 0) {
						finalNotice.type = 'warning';
						finalNotice.text += ' Queue totals could not be verified during this run; available conversions continued. See Dashboard messages for the measurement errors.';
					}
					return finalNotice;
				},
				onCompleted: (state) => {
					const displays = { 'stats-refresh': () => refreshStats() };
					if (state.type === 'media') { displays['media-queue-refresh'] = () => refreshMediaQueueStatus(false); }
					refreshAfterCompletedWork('dashboard.job', displays);
				},
				markProcessComplete: () => {
					setProcess((prev) => Object.assign({}, prev, { active: false, cancellable: false, cancelRequested: false }));
				},
				getFailureText: (type) => isWarmJobType(type) ? 'Cache warming failed.' : 'Media optimization failed.',
				onReleaseFailure: (state) => {
					pushToast({
						type: 'warning',
						text: isWarmJobType(state && state.type)
							? __('Manual warm-up finished, but its priority state could not be released immediately.', 'ultracache')
							: 'Media conversion finished, but exclusive background ownership could not be released immediately. It will expire automatically.',
					});
				},
				onPaused: (state) => {
					const warm = isWarmJobType(state && state.type);
					const cancelledByUser = !!(state && state.cancelRequested);
					const unconfirmed = warm && !cancelledByUser && !!(state && state.currentWarmOperation);
					pushToast({
						type: warm && !cancelledByUser ? 'warning' : 'success',
						text: unconfirmed
							? __("Warm-up observation paused: the original page result is unconfirmed. Resume checks the same operation.", 'ultracache')
							: (warm
								? (cancelledByUser ? __("Warm-up cancelled. Background automation may continue.", 'ultracache')
									: __("Warm-up paused. You can resume the remaining work.", 'ultracache'))
								: __("Job paused. You can resume it later.", 'ultracache')),
					});
				},
			});
			return runner(job, forceRestart, existingManualSessionToken);
		}


		function getDashboardManualWarmLanguages(operation) {
			const currentSettings = settingsRef.current && typeof settingsRef.current === 'object' ? settingsRef.current : {};
			const status = currentSettings.multilingualStatus && typeof currentSettings.multilingualStatus === 'object'
				? currentSettings.multilingualStatus
				: null;
			if (!status || !status.active) {
				return [''];
			}
			if (!status.ready) {
				return [];
			}
			const diagnostics = status.warmDiagnostics && typeof status.warmDiagnostics === 'object' ? status.warmDiagnostics : {};
			const operations = diagnostics.operations && typeof diagnostics.operations === 'object' ? diagnostics.operations : {};
			const selected = operations[String(operation || '')] && typeof operations[String(operation || '')] === 'object'
				? operations[String(operation || '')]
				: null;
			if (!selected || !Array.isArray(selected.included)) {
				return [];
			}
			return selected.included.map((language) => String(language || '').trim()).filter(Boolean);
		}


		async function prepareHomepageMediaDiscovery(manualSessionToken, forceRegenerateExisting = false) {
			const results = [];
			for (const language of getDashboardManualWarmLanguages('homepage')) {
				if (cancelRequestedRef.current) { break; }
				try {
					results.push(Object.assign({ language }, await apiRequest('media_homepage_discover', { manual_token: manualSessionToken, language, force_regenerate: !!forceRegenerateExisting })));
				} catch (error) {
					results.push(Object.assign({}, error && error.data || {}, { language, success: false, message: error.message }));
				}
			}
			return results;
		}

		const warmupController = createWarmupController({
			getSettings: () => settingsRef.current || {},
			syncQueuedSettingsBeforeAction,
			pushToast,
			queueDashboardAction,
			setHomepageHtmlBusy,
			setHomepageHtmlCssBusy,
			setAllUrlsCssBusy,
			setMenuUrlsCssBusy,
			getJobControls,
			getSavedJob: () => savedJob,
			isBusy: () => busy,
			runJob,
			getWarmupGeneration: () => Number(warmupGenerationRef.current || 0),
			getManualWarmLanguages: getDashboardManualWarmLanguages,
			hasMenuWarmScope,
			defaultBatchSize: DEFAULT_QUEUE_BATCH_SIZE,
		});
		const {
			warmFrontpageHtml,
			warmFrontpageHtmlCss,
			startWarmingAllWithFrontpageCss,
			startMenuWarming,
			startMenuWarmingWithFrontpageCss,
			startWarming,
		} = warmupController;

		const mediaController = createMediaController({
			prepareHomepageDiscovery: prepareHomepageMediaDiscovery,
			syncBeforeAction: syncQueuedSettingsBeforeAction,
			getHomepageLanguages: () => getDashboardManualWarmLanguages('homepage'),
			getJobControls,
			getSavedJob: () => savedJob,
			isBusy: () => busy,
			runJob,
			beginManualSession: beginManualMediaSession,
			endManualSession: endManualMediaSession,
			getSelectedMediaQueueFormat,
			applyMediaQueueStatus,
			setProcess,
			persistJobState,
			refreshMediaQueueStatus,
			refreshStats,
			pushToast,
			setBusy,
			getCancelRequested: () => !!cancelRequestedRef.current,
			setCancelRequested: (value) => {
				cancelRequestedRef.current = !!value;
			},
			getMediaBackgroundControlBusy: () => mediaBackgroundControlBusy,
			setMediaBackgroundControlBusy,
			markMediaProcessCancelRequested: (value) => {
				setProcess((current) => current && current.type === 'media'
					? Object.assign({}, current, { cancelRequested: !!value })
					: current);
			},
			defaultBatchSize: DEFAULT_QUEUE_BATCH_SIZE,
		});
		const {
			startMediaOptimization,
			optimizeFrontpageImagesOnly,
			rebuildMediaQueue,
			toggleMediaBackgroundWork,
			retryFailedMediaQueue,
			clearCompletedMediaQueue,
		} = mediaController;


		async function recountOptimizedImageFiles() {
			if (busy) { return; }
			setBusy(true);
			try {
				await queueDashboardAction('media_file_count', {}, {
					queued: 'Counting optimized image files…',
					success: (job) => job.message,
					failed: 'Optimized image file count failed.',
				}, 'media_file_count', (result) => { if (result.mediaFileCounts) { setMediaFileCounts(result.mediaFileCounts); } });
			} finally { setBusy(false); }
		}

		function hasSavedMediaRegenerationJob() {
			return !!(savedJob && savedJob.type === 'media' && savedJob.forceRegenerateExisting && getJobControls('media').canResume);
		}

		function getMediaStartButtonLabel() {
			if (mediaBackgroundPaused) {
				return 'Media Background Work Paused';
			}
			if (busy) {
				return 'Engine Busy';
			}
			if (hasSavedMediaRegenerationJob()) {
				return 'Resume Media Regeneration';
			}
			if (getJobControls('media').canResume) {
				return 'Resume Media Optimization';
			}
			return 'Start / Resume Optimization';
		}

		function getMediaStartHelpText() {
			if (hasSavedMediaRegenerationJob()) {
				return __('An interrupted regeneration job is saved. Resume will continue overwriting existing AVIF/WebP files for that job.', 'ultracache');
			}
			return mediaRegenerateExistingEnabled
				? __('Rebuilds already optimized images in the selected formats using the current conversion settings. Original uploads are preserved.', 'ultracache')
				: __('Processes the next pending media items. Existing optimized files are checked and marked already optimized.', 'ultracache');
		}

		function startMediaOptimizationFromDashboard() {
			const resumeSavedRegeneration = hasSavedMediaRegenerationJob();
			const regenerateExisting = !!mediaRegenerateExistingEnabled;
			if (!resumeSavedRegeneration && regenerateExisting && typeof window !== 'undefined' && typeof window.confirm === 'function') {
				if (!window.confirm('Regenerate existing optimized images? UltraCache will overwrite already generated AVIF/WebP files with the current media quality setting. Original uploads are not changed.')) {
					return;
				}
			}
			startMediaOptimization(false, regenerateExisting);
		}

		function getMediaConversionTestItems() {
			return mediaConversionTestResult && Array.isArray(mediaConversionTestResult.items) ? mediaConversionTestResult.items : [];
		}

		function getMediaConversionTestImageUrl(item) {
			if (!item || typeof item !== 'object') {
				return '';
			}
			return String(item.previewUrl || item.thumbnailUrl || item.originalUrl || '');
		}

		function getMediaConversionTestVariant(item, key) {
			if (!item || typeof item !== 'object') {
				return null;
			}
			if (key === 'original') {
				return item.original && typeof item.original === 'object'
					? item.original
					: {
						supported: true,
						status: 'source',
						label: 'Original',
						sizeHuman: item.originalSizeHuman || '0 B',
						url: item.originalUrl || item.previewUrl || item.thumbnailUrl || '',
					};
			}
			return item[key] && typeof item[key] === 'object' ? item[key] : null;
		}

		function getMediaConversionTestFormatText(item, key) {
			const format = getMediaConversionTestVariant(item, key);
			if (!format) {
				return '—';
			}
			if (format.sizeHuman) {
				return String(format.sizeHuman);
			}
			if (format.status === 'not_supported') {
				return 'Not supported';
			}
			if (format.status === 'failed') {
				return 'Failed';
			}
			return '—';
		}

		function getMediaConversionTestCacheBust() {
			return String(Date.now()) + '-' + String(Math.random()).slice(2, 9);
		}

		const {
			refreshMediaLibraryReplacementWorkflowStatus,
			persistMediaLibraryReplacementWorkflowStage,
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
		} = useMediaReplacementWorkflow(Object.assign({}, mediaLibraryReplacementState, {
			busy,
			mediaConversionTestBusy,
			process,
			cancelRequestedRef,
			setBusy,
			setProcess,
			updateProcessState,
			pushToast,
			getMediaConversionTestCacheBust,
		}));

		async function runMediaConversionTest() {
			if (busy || mediaConversionTestBusy) {
				return;
			}
			setMediaConversionTestBusy(true);
			setMediaConversionLightboxItem(null);
			try {
				await syncQueuedSettingsBeforeAction();
				const response = await apiRequest('media_conversion_test_run', {
					cacheBust: getMediaConversionTestCacheBust(),
				});
				setMediaConversionTestResult(response || null);
				setMediaConversionTestRevision((revision) => revision + 1);
				if (response && response.applicable === false) {
					pushToast({ type: 'info', text: response.message });
					return;
				}
				pushToast({
					type: 'success',
					text: 'Image conversion test complete: ' + formatNumber(response && response.total ? response.total : 0) + ' image' + (Number(response && response.total ? response.total : 0) === 1 ? '' : 's') + '.',
				});
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Image conversion test failed.' });
			} finally {
				setMediaConversionTestBusy(false);
			}
		}

		async function openMediaConversionTestModal() {
			if (mediaConversionTestBusy) {
				return;
			}
			setMediaConversionTestBusy(true);
			setMediaConversionLightboxItem(null);
			try {
				const response = await apiRequest('media_conversion_test_latest', { cacheBust: getMediaConversionTestCacheBust() });
				setMediaConversionTestResult(response || null);
				setMediaConversionTestRevision((revision) => revision + 1);
				setMediaConversionTestModalOpen(true);
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Could not load the image conversion test.' });
			} finally {
				setMediaConversionTestBusy(false);
			}
		}


		function closeMediaConversionTestModal() {
			setMediaConversionTestModalOpen(false);
			setMediaConversionLightboxItem(null);
		}

		function openMediaConversionLightbox(item) {
			const url = getMediaConversionTestImageUrl(item);
			if (!url) {
				return;
			}
			setMediaConversionLightboxItem({
				url,
				title: item && (item.title || item.filename) ? String(item.title || item.filename) : 'Image preview',
			});
		}

		function openMediaConversionVariantLightbox(item, key, label) {
			const format = getMediaConversionTestVariant(item, key);
			const url = format && format.url ? String(format.url) : '';
			if (!url) {
				return;
			}
			const title = item && (item.title || item.filename) ? String(item.title || item.filename) : 'Image preview';
			setMediaConversionLightboxItem({
				url,
				title: String(label || '') + (label ? ' · ' : '') + title,
			});
		}

		function renderMediaConversionTestModal() {
			if (!mediaConversionTestModalOpen) {
				return null;
			}

			const items = getMediaConversionTestItems();
			const hasReport = !!(mediaConversionTestResult && mediaConversionTestResult.hasReport);
			const createdAt = mediaConversionTestResult && mediaConversionTestResult.createdAt ? String(mediaConversionTestResult.createdAt) : '';
			const qualityProfile = mediaConversionTestResult && mediaConversionTestResult.qualityProfile ? String(mediaConversionTestResult.qualityProfile) : 'balanced';
			const qualityValues = mediaConversionTestResult && mediaConversionTestResult.qualityValues && typeof mediaConversionTestResult.qualityValues === 'object' ? mediaConversionTestResult.qualityValues : {};
			const qualitySummary = 'WebP ' + String(qualityValues.webp || '—') + ' / AVIF ' + String(qualityValues.avif || '—');
			const qualitySource = mediaConversionTestResult && mediaConversionTestResult.qualitySource ? String(mediaConversionTestResult.qualitySource) : '';
			const qualityDebug = qualitySource ? (' · source: ' + qualitySource) : '';
			const runKey = mediaConversionTestResult && mediaConversionTestResult.runKey ? String(mediaConversionTestResult.runKey) : String(mediaConversionTestRevision || 0);

			return h('div', {
				className: 'uc-media-test-modal',
				onClick: closeMediaConversionTestModal,
				role: 'presentation',
				key: 'media-conversion-test-modal-' + runKey,
			}, [
				h('div', {
					className: 'uc-media-test-modal__dialog',
					onClick: (event) => event.stopPropagation(),
					role: 'dialog',
					'aria-modal': 'true',
					'aria-labelledby': 'uc-media-test-modal-title',
					key: 'dialog',
				}, [
					h('button', {
						type: 'button',
						className: 'uc-media-test-modal__close',
						onClick: closeMediaConversionTestModal,
						'aria-label': __('Close image conversion test', 'ultracache'),
						key: 'close',
					}, '×'),
					h('div', { className: 'uc-support-modal__eyebrow', key: 'eyebrow' }, __('Media Library replacement', 'ultracache')),
					h('h3', { className: 'uc-support-modal__title', id: 'uc-media-test-modal-title', key: 'title' }, __('Image conversion test', 'ultracache')),
					h('p', { className: 'uc-support-modal__text', key: 'summary' }, hasReport
						? ('Last test: ' + formatNumber(items.length) + ' image' + (items.length === 1 ? '' : 's') + ' · quality profile: ' + qualityProfile + ' (' + qualitySummary + ')' + qualityDebug + (createdAt ? ' · ' + createdAt : ''))
						: __('No image conversion test has been run yet.', 'ultracache')
					),
					items.length ? h('div', { className: 'uc-media-test-grid', key: 'items-' + runKey }, items.map((item, index) => {
						const title = item && (item.title || item.filename) ? String(item.title || item.filename) : ('Image #' + (index + 1));
						const variants = [
							{ key: 'original', label: 'Original' },
							{ key: 'webp', label: 'WebP' },
							{ key: 'avif', label: 'AVIF' },
						];
						return h('div', { className: 'uc-media-test-row', key: 'media-test-item-' + runKey + '-' + (item.id || index) }, [
							h('div', { className: 'uc-media-test-row__meta', key: 'meta' }, [
								h('div', { className: 'uc-media-test-item__title', key: 'item-title' }, title),
								h('div', { className: 'uc-media-test-item__filename', key: 'filename' }, item.filename || ''),
							]),
							h('div', { className: 'uc-media-test-variants', key: 'variants' }, variants.map((variant) => {
								const format = getMediaConversionTestVariant(item, variant.key);
								const url = format && format.url ? String(format.url) : '';
								const status = format && format.status ? String(format.status) : '';
								const text = getMediaConversionTestFormatText(item, variant.key);
								const qualityText = format && format.status === 'generated' && format.quality && variant.key !== 'original' ? (' · q' + String(format.quality) + (format.encoder ? ' · ' + String(format.encoder) : '')) : '';
								return h('button', {
									type: 'button',
									className: 'uc-media-test-variant' + (url ? ' has-image' : '') + (status ? ' is-' + status : ''),
									onClick: () => openMediaConversionVariantLightbox(item, variant.key, variant.label),
									disabled: !url,
									key: runKey + '-' + variant.key,
								}, [
									h('span', { className: 'uc-media-test-variant__label', key: 'label' }, variant.label),
									url ? h('span', { className: 'uc-media-test-variant__image', key: 'image-' + runKey + '-' + variant.key }, h('img', { key: 'img-' + runKey + '-' + variant.key, src: url, alt: variant.label + ' · ' + title, loading: 'lazy' })) : h('span', { className: 'uc-media-test-variant__empty', key: 'empty' }, text),
									h('strong', { className: 'uc-media-test-variant__size', key: 'size' }, text + qualityText),
								]);
							})),
						]);
					})) : h('div', { className: 'uc-media-test-empty-state', key: 'empty' }, __('Run Image conversion test first, then open Check test again.', 'ultracache')),
				]),
				mediaConversionLightboxItem ? h('div', {
					className: 'uc-media-test-lightbox',
					onClick: (event) => {
						event.stopPropagation();
						setMediaConversionLightboxItem(null);
					},
					role: 'presentation',
					key: 'lightbox',
				}, [
					h('button', {
						type: 'button',
						className: 'uc-media-test-lightbox__close',
						onClick: (event) => {
							event.stopPropagation();
							setMediaConversionLightboxItem(null);
						},
						'aria-label': __('Close image preview', 'ultracache'),
						key: 'close',
					}, '×'),
					h('div', {
						className: 'uc-media-test-lightbox__frame',
						onClick: (event) => event.stopPropagation(),
						key: 'frame',
					}, h('img', { src: mediaConversionLightboxItem.url, alt: mediaConversionLightboxItem.title || 'Image preview' })),
				]) : null,
			]);
		}


		async function refreshStorageDiagnostics() {
			if (busy) {
				return;
			}
			setBusy(true);
			try {
				const response = await apiRequest('storage_diagnostics_refresh', {});
				if (response && response.diagnostics) {
					setDiagnostics(mergeManualObjectCacheTestIntoDiagnostics(response.diagnostics));
				}
				const headerCheck = response && response.diagnostics && response.diagnostics.browserCache && response.diagnostics.browserCache.http;
				const headerWarning = headerCheck && ['not_applied', 'request_failed'].includes(headerCheck.status);
				pushToast({ type: headerWarning ? 'warning' : 'success', text: headerWarning ? headerCheck.message : __("Storage and browser-header diagnostics refreshed.", 'ultracache') });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Storage diagnostics refresh failed.' });
			} finally {
				setBusy(false);
			}
		}


function normalizeUninstallCleanupPolicy(policy) {
	policy = String(policy || '').trim();
	return ['plugin_only', 'keep_settings', 'keep_settings_tables', 'delete_everything'].indexOf(policy) !== -1 ? policy : 'delete_everything';
}

function getUninstallCleanupPolicyLabel(policy) {
	policy = normalizeUninstallCleanupPolicy(policy);
	const labels = {
		plugin_only: 'Only deactivate/delete the plugin',
		keep_settings: 'Keep plugin settings',
		keep_settings_tables: 'Keep plugin settings and tables',
		delete_everything: 'Delete everything',
	};
	return labels[policy] || labels.delete_everything;
}

function getUninstallCleanupPolicyDescription(policy) {
	policy = normalizeUninstallCleanupPolicy(policy);
	const descriptions = {
		plugin_only: 'Keeps settings, custom tables, cache files, and generated media. Removes UltraCache drop-ins/scheduled hooks for safety.',
		keep_settings: 'Keeps dashboard settings/secrets. Removes custom tables, runtime/cache files, drop-ins, and scheduled hooks.',
		keep_settings_tables: 'Keeps dashboard settings/secrets and custom tables. Removes runtime/cache files, drop-ins, and scheduled hooks.',
		delete_everything: 'Removes settings, custom tables, runtime/cache files, drop-ins, scheduled hooks, and UltraCache options.',
	};
	return descriptions[policy] || descriptions.delete_everything;
}

async function deleteAllPluginDataAndDeactivate() {
	if (busy) {
		return;
	}

	const cleanupPolicy = normalizeUninstallCleanupPolicy((settingsRef.current || settings || {}).uninstallCleanupPolicy);
	const mediaFolders = [
		'uploads/ultracache/images/avif',
		'uploads/ultracache/images/webp',
	];
	const confirmed = window.confirm(
		'UltraCache delete/deactivate policy: ' + getUninstallCleanupPolicyLabel(cleanupPolicy) + '\n\n' +
		getUninstallCleanupPolicyDescription(cleanupPolicy) + '\n\n' +
		'Generated media folders are never deleted automatically. Delete them manually if needed:\n- ' + mediaFolders.join('\n- ')
	);
	if (!confirmed) {
		return;
	}

	const typed = window.prompt('Type DELETE to confirm this UltraCache delete/deactivate action.');
	if (String(typed || '').trim() !== 'DELETE') {
		pushToast({ type: 'info', text: __("UltraCache delete/deactivate cancelled.", 'ultracache') });
		return;
	}

	suppressBeforeUnloadRef.current = true;
	setBusy(true);
	try {
		await syncQueuedSettingsBeforeAction();
		const response = await apiRequest('delete_all_data', { confirmation: 'DELETE', cleanupPolicy });
		pushToast({ type: 'success', text: response && response.message ? response.message : 'UltraCache delete/deactivate action completed.' });
		window.setTimeout(() => {
			window.location.href = 'plugins.php?deactivate=true';
		}, 1200);
	} catch (error) {
		suppressBeforeUnloadRef.current = false;
		pushToast({ type: 'error', text: error && error.message ? error.message : 'Failed to delete/deactivate UltraCache.' });
		setBusy(false);
	}
}




		function openSupportModal() {
			setSupportModalOpen(true);
		}

		function closeSupportModal() {
			setSupportModalOpen(false);
		}

		function handleHireClick() {
			setSupportModalOpen(false);
		}

		function closeVersionHelpModal() {
			setVersionHelpModalOpen(false);
			window.setTimeout(() => {
				const trigger = document.getElementById('ultracache-version-help-trigger');
				if (trigger && typeof trigger.focus === 'function') {
					trigger.focus();
				}
			}, 0);
		}

		const [compressionProbe, setCompressionProbe] = useState(null);
		const [compressionChecking, setCompressionChecking] = useState(false);
		const [compressionError, setCompressionError] = useState('');
		useEffect(() => {
			if (activeTab !== 'cache') { return; }
			const controller = new AbortController();
			setCompressionChecking(true); setCompressionError('');
			apiRequest('compression_capabilities', {}, { signal: controller.signal }).then(response => {
				if (controller.signal.aborted) { return; }
				const capability = response && response.capabilities;
				if (!response || !response.success || !capability) { throw new Error(__('Compression detection did not return a result.', 'ultracache')); }
				setCompressionProbe(capability);
				if (capability.serverManaged && (settingsRef.current.gzipEnabled || settingsRef.current.brotliEnabled)) {
					queueSettingsPatch({ gzipEnabled: false, brotliEnabled: false });
				}
			}).catch(error => { if (!controller.signal.aborted) { setCompressionError(error.message || String(error)); } })
				.finally(() => { if (!controller.signal.aborted) { setCompressionChecking(false); } });
			return () => controller.abort();
		}, [activeTab]);
		const compressionSupport = compressionProbe ? {
			gzip: { available: compressionProbe.gzipAvailable }, brotli: { available: compressionProbe.brotliAvailable },
			serverDefault: { gzip: compressionProbe.serverGzip, brotli: compressionProbe.serverBrotli, message: compressionProbe.message },
		} : (diagnostics && diagnostics.compression ? diagnostics.compression : {});
		const serverManagedCompression = !!(compressionSupport.serverDefault && (compressionSupport.serverDefault.gzip || compressionSupport.serverDefault.brotli));
		const mediaOptimizationEnabled = !!settings.mediaOptimizationEnabled;
		const pageCacheReady = !!settings.pageCacheEnabled;
		const warmCssBundlesEnabled = !!settings.warmCssBundlesEnabled;
		const includeCssInManualWarm = warmCssBundlesEnabled;
		const cssWarmScope = normalizeCssBundleScopeValue(settings.cssBundleScope || 'homepage');
		const menuCssWarmJobType = getCssWarmJobType('menu', cssWarmScope);
		const fullCssWarmJobType = getCssWarmJobType('full', cssWarmScope);
		const selectedMenuWarmJobType = includeCssInManualWarm ? menuCssWarmJobType : 'warm_menu';
		const selectedFullWarmJobType = includeCssInManualWarm ? fullCssWarmJobType : 'warm';
		const cssBundleSummaryDiag = diagnostics && diagnostics.cssBundleSummary ? diagnostics.cssBundleSummary : {};
		const cssBundleSummaryLastWarm = cssBundleSummaryDiag && cssBundleSummaryDiag.lastWarm ? cssBundleSummaryDiag.lastWarm : null;
		const statsCssLastWarm = stats.lastFrontpageCssWarm || null;
		const cssBundleDiagnostics = {
			bundlesBuilt: typeof cssBundleSummaryDiag.bundlesBuilt !== 'undefined' ? cssBundleSummaryDiag.bundlesBuilt : (typeof stats.homepageCssBundlesBuilt !== 'undefined' ? stats.homepageCssBundlesBuilt : stats.frontpageCssBundlesBuilt),
			stylesBundled: typeof cssBundleSummaryDiag.stylesBundled !== 'undefined' ? cssBundleSummaryDiag.stylesBundled : (typeof stats.homepageCssStylesBundled !== 'undefined' ? stats.homepageCssStylesBundled : stats.frontpageCssStylesBundled),
			stylesScanned: typeof cssBundleSummaryDiag.stylesScanned !== 'undefined' ? cssBundleSummaryDiag.stylesScanned : (typeof stats.homepageCssStylesScanned !== 'undefined' ? stats.homepageCssStylesScanned : stats.frontpageCssStylesScanned),
			stylesSkipped: typeof cssBundleSummaryDiag.stylesSkipped !== 'undefined' ? cssBundleSummaryDiag.stylesSkipped : (typeof stats.homepageCssStylesSkipped !== 'undefined' ? stats.homepageCssStylesSkipped : stats.frontpageCssStylesSkipped),
			stylesUnresolved: typeof cssBundleSummaryDiag.stylesUnresolved !== 'undefined' ? cssBundleSummaryDiag.stylesUnresolved : (typeof stats.homepageCssStylesUnresolved !== 'undefined' ? stats.homepageCssStylesUnresolved : stats.frontpageCssStylesUnresolved),
			lastWarm: cssBundleSummaryLastWarm || statsCssLastWarm,
			files: cssBundleSummaryDiag.files || {},
			manifest: cssBundleSummaryDiag.manifest || {},
			integrityOk: typeof cssBundleSummaryDiag.integrityOk !== 'undefined' ? !!cssBundleSummaryDiag.integrityOk : true,
			summarySource: cssBundleSummaryDiag.summarySource || 'cache-stats',
			message: cssBundleSummaryDiag.message || '',
		};
		const googleFontsDiag = diagnostics && diagnostics.googleFonts ? diagnostics.googleFonts : {};
		const fontPipelineDiag = diagnostics && diagnostics.fontPipeline ? diagnostics.fontPipeline : {};
		const googleFontsStatusText = googleFontsDiag.message
			? String(googleFontsDiag.message)
			: (googleFontsDiag.built
				? ('Google Fonts cache: Built · Stylesheets: ' + formatNumber(googleFontsDiag.cssFiles || 0) + ' · Font files: ' + formatNumber(googleFontsDiag.fontFiles || 0))
				: 'Google Fonts cache: Not built yet — rebuild required.');
		const googleFontsLastScanText = googleFontsDiag.lastScanAt
			? ('Last scan: ' + formatNumber(googleFontsDiag.lastScanScannedUrls || 0) + ' URL(s) · ' + formatNumber(googleFontsDiag.lastScanGoogleFontsUrls || 0) + ' remote Google Fonts stylesheet(s) · ' + formatNumber(googleFontsDiag.lastScanBuilt || 0) + ' built · ' + formatNumber(googleFontsDiag.lastScanFailed || 0) + ' failed')
			: '';
		const warmBusy = busy || process.active || homepageHtmlBusy || homepageHtmlCssBusy || menuUrlsCssBusy || allUrlsCssBusy;
		const warmConfigurationMessage = [
			!pageCacheReady ? 'Automatic page-cache delivery is off. Manual warm-up can still prepare HTML files.' : '',
		].filter(Boolean).join(' ');
		const menuWarmScopeReady = hasMenuWarmScope(settings);
		const menuWarmScopeMessage = menuWarmScopeReady ? '' : 'Select a frontend menu and depth before using menu warm-up.';
		const effectiveMediaQueueStatus = mediaQueueStatus || ((diagnostics && diagnostics.mediaRuntime && diagnostics.mediaRuntime.queue) ? diagnostics.mediaRuntime.queue : {});
		const mediaBackgroundPaused = !!effectiveMediaQueueStatus.backgroundPaused;
		const mediaBackgroundPauseMessage = effectiveMediaQueueStatus.backgroundPauseMessage
			? String(effectiveMediaQueueStatus.backgroundPauseMessage)
			: '';
		const optimizedImagesTotal = Math.max(0, Number(mediaFileCounts.total || 0));
		const optimizedAvifTotal = Math.max(0, Number(mediaFileCounts.avif || 0));
		const optimizedWebpTotal = Math.max(0, Number(mediaFileCounts.webp || 0));
		const formatOptimizedImageCount = (value) => mediaFileCounts.initialized ? formatNumber(value) : __('Not measured', 'ultracache');
		const mediaQueueTotal = Math.max(0, Number(effectiveMediaQueueStatus.total || 0));
		const formatMediaQueueCount = (value) => effectiveMediaQueueStatus.queueStatusAvailable === false ? '—' : formatNumber(value);
		const mediaQueueMeasurementsFailed = Array.isArray(effectiveMediaQueueStatus.statusErrors) && effectiveMediaQueueStatus.statusErrors.length > 0;
		const mediaQueuePending = Math.max(0, Number(effectiveMediaQueueStatus.pending || 0));
		const mediaQueueProcessing = Math.max(0, Number(effectiveMediaQueueStatus.processing || 0));
		const mediaQueueDone = Math.max(0, Number(effectiveMediaQueueStatus.done || 0));
		const mediaQueueFailed = Math.max(0, Number(effectiveMediaQueueStatus.failed || 0));
		const mediaQueueAlreadyOptimized = Math.max(0, Number(effectiveMediaQueueStatus.alreadyOptimized || effectiveMediaQueueStatus.skipped || 0));
		const mediaQueueCompleted = Math.max(0, Number(effectiveMediaQueueStatus.completed || (mediaQueueDone + mediaQueueAlreadyOptimized)));
		const mediaQueueNeedsRepair = !!effectiveMediaQueueStatus.needsRepair;
		const mediaQueueIsComplete = !!effectiveMediaQueueStatus.isComplete;
		const varnishLayer = getExternalCacheLayer(stats, 'varnish');
		const varnishDiagnostic = diagnostics && diagnostics.varnish ? diagnostics.varnish : {};
		const reverseProxyDiagnostic = diagnostics && diagnostics.reverseProxy ? diagnostics.reverseProxy : {};
		const reverseProxyTextForVarnish = [
			reverseProxyDiagnostic.provider,
			reverseProxyDiagnostic.server,
			reverseProxyDiagnostic.via,
			reverseProxyDiagnostic.x_cache,
			reverseProxyDiagnostic.x_cache_status,
			reverseProxyDiagnostic.message,
		].join(' ').toLowerCase();
		const reverseProxyLooksLikeVarnish = !!(reverseProxyDiagnostic && reverseProxyDiagnostic.detected && reverseProxyTextForVarnish.indexOf('varnish') !== -1);
		const varnishConfigured = !!(
			(settings && (settings.varnishCliEnabled || settings.varnishConnectionConfigured || settings.varnishCliServers || settings.flushAllIncludeVarnish)) ||
			(varnishForm && (varnishForm.varnishCliEnabled || varnishForm.varnishConnectionConfigured || varnishForm.varnishCliServers || varnishForm.varnishCliKeyConfigured)) ||
			(varnishDiagnostic && (varnishDiagnostic.enabled || varnishDiagnostic.available || varnishDiagnostic.servers || varnishDiagnostic.endpointCount))
		);
		const showVarnishCard = !!((varnishLayer && varnishLayer.detected) || reverseProxyLooksLikeVarnish || varnishConfigured);
		const liteSpeedLayer = getExternalCacheLayer(stats, 'litespeed');
		const liteSpeedDiagnostic = diagnostics && diagnostics.liteSpeed ? diagnostics.liteSpeed : {};
		// The current detection snapshot supersedes diagnostics captured when
		// this dashboard opened, including a newly confirmed negative result.
		const liteSpeedDetected = typeof liteSpeedLayer.detected === 'boolean'
			? liteSpeedLayer.detected
			: !!(liteSpeedDiagnostic.detected || liteSpeedDiagnostic.serverDetected);
		const liteSpeedConfigured = !!(settings && (
			settings.liteSpeedCacheEnabled ||
			settings.flushAllIncludeLiteSpeed
		));
		const showLiteSpeedCard = liteSpeedDetected || liteSpeedConfigured;
		const cronWarmStatus = diagnostics && diagnostics.cronWarm && typeof diagnostics.cronWarm === 'object'
			? diagnostics.cronWarm
			: {};
		const automationWorker = cronWarmStatus.workerHealth && typeof cronWarmStatus.workerHealth === 'object'
			? cronWarmStatus.workerHealth
			: { status: 'ready', message: __('No automation work is waiting.', 'ultracache'), pendingUrls: 0, processingUrls: 0, pendingStages: 0, processingStages: 0, nextScheduledAt: 0 };
		const automationWorkerLabels = {
			ready: __('Ready', 'ultracache'),
			'running-scheduled': __('Running scheduled warm-up', 'ultracache'),
			'running-targeted': __('Running targeted work', 'ultracache'),
			'running-ui': __('Running UI warm-up', 'ultracache'),
			'running-cli': __('Running WP-CLI warm-up', 'ultracache'),
			'scheduled-full-site': __('Scheduled full-site warm-up', 'ultracache'),
			'scheduled-targeted': __('Scheduled targeted work', 'ultracache'),
			'scheduled-varnish-invalidation': __('Scheduled Varnish invalidation', 'ultracache'),
			'waiting-retry': __('Waiting for retry', 'ultracache'),
			'paused-configuration': __('Paused by configuration', 'ultracache'),
			recovered: __('Recovered', 'ultracache'),
			attention: __('Attention required', 'ultracache'),
		};
		const automationWorkerStageLabels = {
			html: __('HTML', 'ultracache'),
			css_bundle: __('CSS bundle', 'ultracache'),
			lcp_refresh: __('LCP refresh', 'ultracache'),
			varnish: __('Varnish', 'ultracache'),
			litespeed: __('LiteSpeed', 'ultracache'),
		};
		const automationWorkerStatus = String(automationWorker.status || 'ready');
		const automationWorkerLabel = automationWorkerLabels[automationWorkerStatus] || __('Ready', 'ultracache');
		const automationWorkerAttention = automationWorkerStatus === 'paused-configuration' || automationWorkerStatus === 'attention';
		const automationWorkerPendingUrls = Math.max(0, Number(automationWorker.pendingUrls || 0));
		const automationWorkerProcessingUrls = Math.max(0, Number(automationWorker.processingUrls || 0));
		const automationWorkerPendingStages = Math.max(0, Number(automationWorker.pendingStages || 0));
		const automationWorkerProcessingStages = Math.max(0, Number(automationWorker.processingStages || 0));
		const automationWorkerOpenStages = automationWorkerPendingStages + automationWorkerProcessingStages;
		const automationWorkerNextAt = Math.max(0, Number(automationWorker.nextScheduledAt || cronWarmStatus.nextScheduledAt || 0));
		const automationWorkerNextRetryAt = Math.max(0, Number(automationWorker.nextRetryAt || 0));
		const automationWorkerQueueText = __('Queue', 'ultracache') + ': '
			+ formatNumber(automationWorkerPendingUrls) + ' ' + __('cache targets pending', 'ultracache')
			+ ' · ' + formatNumber(automationWorkerProcessingUrls) + ' ' + __('processing', 'ultracache')
			+ ' · ' + formatNumber(automationWorkerOpenStages) + ' ' + __('stages open', 'ultracache');
		const automationWorkerNextText = automationWorkerNextRetryAt > 0 && automationWorkerStatus === 'waiting-retry'
			? __('Retry after', 'ultracache') + ': ' + formatLooseTime(automationWorkerNextRetryAt)
			: (automationWorkerNextAt > 0
				? __('Next run', 'ultracache') + ': ' + formatLooseTime(automationWorkerNextAt)
				: '');
		const automationWorkerOwner = String(automationWorker.ownerSource || '');
		const automationWorkerCurrentUrl = String(automationWorker.currentUrl || '');
		const automationWorkerCurrentStage = String(automationWorker.currentStage || '');
		const automationWorkerCurrentStageLabel = automationWorkerStageLabels[automationWorkerCurrentStage] || automationWorkerCurrentStage;
		const automationWorkerActivityParts = [];
		if (automationWorkerOwner) {
			automationWorkerActivityParts.push(__('Owner', 'ultracache') + ': ' + (automationWorkerOwner === 'cli' ? __('WP-CLI', 'ultracache') : (automationWorkerOwner === 'ui' ? __('UI', 'ultracache') : __('Cron', 'ultracache'))));
		}
		if (automationWorkerCurrentStageLabel) {
			automationWorkerActivityParts.push(__('Stage', 'ultracache') + ': ' + automationWorkerCurrentStageLabel);
		}
		if (automationWorkerCurrentUrl) {
			automationWorkerActivityParts.push(__('URL', 'ultracache') + ': ' + automationWorkerCurrentUrl);
		}
		const automationWorkerPausedSession = automationWorker.pausedForegroundSession && typeof automationWorker.pausedForegroundSession === 'object'
			? automationWorker.pausedForegroundSession
			: {};
		const automationWorkerPausedSessionText = automationWorkerPausedSession.paused
			? __('Paused UI session available to resume.', 'ultracache')
			: '';
		const automationWorkerFullSiteText = String(cronWarmStatus.workloadType || '') === 'full_site'
			? __('Full-site plan', 'ultracache') + ': '
				+ formatNumber(Math.max(0, Number(cronWarmStatus.fullSiteProcessed || 0))) + ' / '
				+ formatNumber(Math.max(0, Number(cronWarmStatus.fullSitePlanned || 0))) + ' ' + __('processed', 'ultracache')
				+ ' · ' + formatNumber(Math.max(0, Number(cronWarmStatus.fullSitePlanned || 0))) + ' / '
				+ formatNumber(Math.max(0, Number(cronWarmStatus.scheduledWarmLimit || 0))) + ' ' + __('selected', 'ultracache')
			: '';

		const {
			closeMediaLibraryReplacementPreviewModal,
			closeMediaLibraryReplacementDbPreviewModal,
			renderMediaLibraryReplacementWarningModal,
			renderMediaLibraryReplacementPreviewModal,
			renderMediaLibraryReplacementDbPreviewModal,
			renderMediaLibraryReplacementBlockersModal,
			renderMediaLibraryReplacementCleanupPreviewModal,
			renderMediaConversionTestControls,
			renderMediaLibraryReplacementControls,
		} = createMediaReplacementUi({
			renderLabelWithHelp,
			SelectField,
			settings,
			updateSetting,
			busy,
			mediaConversionTestBusy,
			mediaSupport,
			mediaLibraryReplacementBusy,
			mediaLibraryReplacementStatus,
			mediaLibraryReplacementPreview,
			mediaLibraryReplacementPreviewOpen,
			mediaLibraryReplacementDbPreview,
			mediaLibraryReplacementDbPreviewOpen,
			mediaLibraryReplacementBlockers,
			mediaLibraryReplacementBlockersOpen,
			mediaLibraryReplacementBlockerDecisions,
			setMediaLibraryReplacementBlockersOpen,
			setMediaLibraryReplacementBlockerDecisions,
			mediaLibraryReplacementCleanupPreview,
			mediaLibraryReplacementCleanupPreviewOpen,
			mediaLibraryReplacementWarningAction,
			mediaLibraryReplacementWarningConfirmation,
			setMediaLibraryReplacementWarningConfirmation,
			closeMediaLibraryReplacementWarning,
			confirmMediaLibraryReplacementWarning,
			setMediaLibraryReplacementPreviewOpen,
			setMediaLibraryReplacementDbPreviewOpen,
			closeMediaLibraryReplacementCleanupPreviewModal,
			changeMediaLibraryReplacementPreviewPage,
			changeMediaLibraryReplacementDbPreviewPage,
			changeMediaLibraryReplacementBlockersPage,
			openMediaLibraryReplacementBlockersModal,
			saveMediaLibraryReplacementBlockerDecisions,
			changeMediaLibraryReplacementCleanupPreviewPage,
			runMediaConversionTest,
			openMediaConversionTestModal,
			isMediaLibraryReplacementRollbackRunnerReady,
			getMediaLibraryReplacementRollbackStatus,
			runMediaLibraryReplacementRollback,
			getMediaLibraryReplacementRollbackLabel,
			getMediaLibraryReplacementDeleteDisabledReason,
			getMediaLibraryReplacementRecoveryStatus,
			isMediaLibraryReplacementRunnerReady,
			isMediaLibraryReplacementOwnedByAnotherDashboard,
			getMediaLibraryReplacementWorkflowButtonState,
			getMediaLibraryReplacementWorkflowButtonClass,
			getMediaLibraryReplacementRunnerUnavailableMessage,
			getMediaLibraryReplacementActionClass,
			isMediaLibraryReplacementReadinessRunnerReady,
			getMediaLibraryReplacementPrepareLabel,
			getMediaLibraryReplacementDoLabel,
			getMediaLibraryReplacementVerifyLabel,
			getMediaLibraryReplacementDeleteLabel,
			prepareMediaLibraryReplacementWorkflow,
			doMediaLibraryReplacementWorkflow,
			verifyMediaLibraryReplacementWorkflow,
			deleteMediaLibraryReplacementOriginalsWorkflow,
			restartMediaLibraryReplacementWorkflow,
			recoverMediaLibraryReplacementWorkflow,
			prepareMediaLibraryReplacementFoundation,
			openMediaLibraryReplacementPreviewModal,
			openMediaLibraryReplacementDbPreviewModal,
			openMediaLibraryReplacementCleanupPreviewModal,
		});
		const multilingualStatus = settings.multilingualStatus && typeof settings.multilingualStatus === 'object'
			? settings.multilingualStatus
			: { provider: 'none', active: false, ambiguous: false, ready: true, defaultLanguage: '', urlMode: 'inactive', languages: [] };
		const multilingualLanguages = Array.isArray(multilingualStatus.languages) ? multilingualStatus.languages : [];
		const multilingualProviderLabels = {
			none: __('None detected', 'ultracache'),
			wpml: 'WPML',
			translatepress: 'TranslatePress',
			polylang: 'Polylang',
			ambiguous: __('Multiple providers detected', 'ultracache'),
		};
		const multilingualModeLabels = {
			directory: __('Language directories', 'ultracache'),
			domain: __('Different domains', 'ultracache'),
			parameter: __('Query parameter', 'ultracache'),
			inactive: __('Not applicable', 'ultracache'),
			unknown: __('Unknown', 'ultracache'),
		};
		const multilingualProviderLabel = multilingualProviderLabels[String(multilingualStatus.provider || 'none')] || String(multilingualStatus.provider || 'none');
		const multilingualModeLabel = multilingualModeLabels[String(multilingualStatus.urlMode || 'unknown')] || String(multilingualStatus.urlMode || 'unknown');
		const multilingualStatusLabel = multilingualStatus.ambiguous
			? __('Ambiguous — integration disabled', 'ultracache')
			: (multilingualStatus.active
				? (multilingualStatus.ready ? __('Active', 'ultracache') : __('Detected, topology not ready', 'ultracache'))
				: __('No multilingual provider detected', 'ultracache'));
		const multilingualStatusReasonLabels = {
			'multiple-supported-providers': __('More than one supported multilingual provider is active. UltraCache disables multilingual fan-out until only one provider owns the runtime.', 'ultracache'),
			'no-supported-provider': __('No supported multilingual provider is currently active. Ordinary WordPress warm behavior remains available.', 'ultracache'),
			'provider-topology-not-ready': __('The multilingual provider is detected but its public language topology is incomplete. UltraCache will not guess translated URLs.', 'ultracache'),
		};
		const multilingualStatusReason = multilingualStatusReasonLabels[String(multilingualStatus.reason || '')] || '';
		const multilingualWarmDiagnostics = multilingualStatus.warmDiagnostics && typeof multilingualStatus.warmDiagnostics === 'object'
			? multilingualStatus.warmDiagnostics
			: { active: false, masterEnabled: false, operations: {} };
		const multilingualWarmDiagnosticOperations = multilingualWarmDiagnostics.operations && typeof multilingualWarmDiagnostics.operations === 'object'
			? multilingualWarmDiagnostics.operations
			: {};
		const multilingualWarmOperationLabels = {
			homepage: __('Homepage', 'ultracache'),
			menu: __('Configured Menu', 'ultracache'),
			full_site: __('Full Site', 'ultracache'),
			scheduled: __('Scheduled / Cron', 'ultracache'),
			after_flush: __('After Flush All', 'ultracache'),
			after_cleanup: __('After Scheduled Cleanup', 'ultracache'),
			affected_save: __('Affected pages after save', 'ultracache'),
			css_bundle: __('CSS bundles', 'ultracache'),
		};

		const multilingualProvider = String(multilingualStatus.provider || 'none');
		const multilingualPolicyStore = settings.multilingualWarmPolicyV1 && typeof settings.multilingualWarmPolicyV1 === 'object'
			? settings.multilingualWarmPolicyV1
			: { schemaVersion: 2, migrationVersion: 0, providerPolicies: {}, providerStates: {} };
		const sortedMultilingualLanguages = multilingualLanguages.slice().sort((a, b) => {
			if (!!(a && a.isDefault) !== !!(b && b.isDefault)) {
				return a && a.isDefault ? -1 : 1;
			}
			return String((a && (a.name || a.code)) || '').localeCompare(String((b && (b.name || b.code)) || ''));
		});

		function getMultilingualWarmProfilePreset(profile) {
			profile = String(profile || 'custom');
			const preset = {
				profile,
				warmHomepage: false,
				warmMenu: false,
				warmFullSite: false,
				warmScheduled: false,
				warmAfterFlushAll: false,
				warmAfterCleanup: false,
				warmAffectedSave: false,
				warmCssBundles: false,
				useGlobalFullSiteSources: true,
				fullSiteSources: [],
			};
			if (profile === 'full') {
				['warmHomepage', 'warmMenu', 'warmFullSite', 'warmScheduled', 'warmAfterFlushAll', 'warmAfterCleanup', 'warmAffectedSave', 'warmCssBundles'].forEach((key) => { preset[key] = true; });
				return preset;
			}
			if (profile === 'essential') {
				preset.warmHomepage = true;
				preset.warmMenu = true;
				preset.warmAffectedSave = true;
				preset.warmCssBundles = true;
				return preset;
			}
			if (profile === 'on_demand') {
				return preset;
			}
			preset.profile = 'custom';
			return preset;
		}

		function getStoredMultilingualLanguagePolicy(languageCode) {
			const providers = multilingualPolicyStore.providerPolicies && typeof multilingualPolicyStore.providerPolicies === 'object'
				? multilingualPolicyStore.providerPolicies
				: {};
			const providerPolicies = providers[multilingualProvider] && typeof providers[multilingualProvider] === 'object'
				? providers[multilingualProvider]
				: {};
			const policy = providerPolicies[String(languageCode || '')];
			return policy && typeof policy === 'object' ? policy : null;
		}

		function getEffectiveMultilingualLanguagePolicy(language) {
			const code = String(language && language.code || '');
			const stored = getStoredMultilingualLanguagePolicy(code);
			if (stored) {
				return Object.assign({}, getMultilingualWarmProfilePreset(stored.profile || 'custom'), stored);
			}
			if (language && language.warmPolicy && typeof language.warmPolicy === 'object') {
				return Object.assign({}, getMultilingualWarmProfilePreset(language.warmPolicy.profile || 'custom'), language.warmPolicy);
			}
			return getMultilingualWarmProfilePreset(language && language.isDefault ? 'full' : 'on_demand');
		}

		function saveMultilingualLanguagePolicy(language, nextPolicy) {
			const code = String(language && language.code || '');
			if (!code || ['wpml', 'translatepress', 'polylang'].indexOf(multilingualProvider) === -1) {
				return;
			}
			const currentStore = settingsRef.current && settingsRef.current.multilingualWarmPolicyV1 && typeof settingsRef.current.multilingualWarmPolicyV1 === 'object'
				? settingsRef.current.multilingualWarmPolicyV1
				: multilingualPolicyStore;
			const nextStore = Object.assign({}, currentStore || {}, {
				schemaVersion: 2,
				migrationVersion: Number(currentStore && currentStore.migrationVersion || 0),
				providerPolicies: Object.assign({}, currentStore && currentStore.providerPolicies || {}),
				providerStates: Object.assign({}, currentStore && currentStore.providerStates || {}),
			});
			nextStore.providerPolicies[multilingualProvider] = Object.assign({}, nextStore.providerPolicies[multilingualProvider] || {});
			nextStore.providerPolicies[multilingualProvider][code] = Object.assign({}, nextPolicy || {});
			updateSetting('multilingualWarmPolicyV1', nextStore);
		}

		function applyMultilingualWarmProfile(language, profile) {
			profile = String(profile || 'custom');
			if (profile === 'custom') {
				const current = getEffectiveMultilingualLanguagePolicy(language);
				saveMultilingualLanguagePolicy(language, Object.assign({}, current, { profile: 'custom' }));
				return;
			}
			saveMultilingualLanguagePolicy(language, getMultilingualWarmProfilePreset(profile));
		}

		function updateMultilingualWarmSwitch(language, key, enabled) {
			const current = getEffectiveMultilingualLanguagePolicy(language);
			saveMultilingualLanguagePolicy(language, Object.assign({}, current, { [key]: !!enabled, profile: 'custom' }));
		}

		function updateMultilingualFullSiteSourceMode(language, useGlobal) {
			const current = getEffectiveMultilingualLanguagePolicy(language);
			const next = Object.assign({}, current, {
				useGlobalFullSiteSources: !!useGlobal,
				profile: 'custom',
			});
			if (!useGlobal && (!Array.isArray(next.fullSiteSources) || next.fullSiteSources.length === 0)) {
				next.fullSiteSources = splitWarmSourceList(settingsRef.current && settingsRef.current.warmFullSiteSources);
			}
			saveMultilingualLanguagePolicy(language, next);
		}

		function updateMultilingualFullSiteSource(language, source, enabled) {
			const current = getEffectiveMultilingualLanguagePolicy(language);
			const selected = {};
			(Array.isArray(current.fullSiteSources) ? current.fullSiteSources : []).forEach((item) => {
				item = String(item || '').trim();
				if (item) { selected[item] = true; }
			});
			source = String(source || '').trim();
			if (enabled) { selected[source] = true; } else { delete selected[source]; }
			const ordered = getFullSiteSourceOptions().map((option) => String(option.value || '')).filter((value) => !!selected[value]);
			saveMultilingualLanguagePolicy(language, Object.assign({}, current, {
				useGlobalFullSiteSources: false,
				fullSiteSources: ordered,
				profile: 'custom',
			}));
		}

		const wizardServiceSetupVisible = firstRunWizardOpen && !!firstRunWizardPlan && !firstRunWizardPlanBusy && !firstRunWizardApplying
			&& !['verify', 'done'].includes(setupWizardCurrentStep);
		const wizardServiceBusy = ['object_cache_settings_save', 'object_cache_test', 'varnish_settings_save', 'varnish_test', 'varnish_discovery', 'external_caches_redetect']
			.some(key => !!asyncActions[key]) || wizardNavigationBusy;
		const wizardServiceSection = (key, label, control) => ({ key, label, control });
		const wizardServiceControls = wizardServiceSetupVisible ? [
			wizardObjectCacheBackend !== 'external' ? wizardServiceSection('object-cache', __('Setup Object Cache', 'ultracache'), h(RedisCard, { setupMode: true, form: redisForm, diagnostics, busy: wizardServiceBusy, canManageInfrastructure,
				objectCacheEnabled: settings.objectCacheEnabled, onFieldChange: updateWizardObjectCacheField,
				onSave: saveWizardObjectCacheSettings, onTest: testObjectCacheBackend, onRemoveConflictingDropins: removeConflictingCacheDropins,
				onRecheckConflicts: recheckCacheConflicts, key: 'object-cache' })) : null,
			wizardServiceSection('varnish', __('Setup Varnish', 'ultracache'), h(VarnishCard, { setupMode: true, form: Object.assign({}, varnishForm, { varnishCliEnabled: wizardVarnishEnabled }), savedSettings: settings, diagnostics,
				busy: wizardServiceBusy, canManageInfrastructure, onEnabledChange: value => { wizardChoicesChangedRef.current.varnish = true; wizardVarnishVerificationRef.current = null; setWizardVarnishEnabled(value); setVarnishForm(current => Object.assign({}, current, { varnishCliEnabled: value })); },
				onFieldChange: (key, value) => { wizardChoicesChangedRef.current.varnish = true; wizardVarnishVerificationRef.current = null; updateVarnishField(key, value); }, onSave: saveWizardVarnishSettings,
				onDetect: runVarnishDiscovery, onTest: testWizardVarnish, onRemoveConflictingDropins: removeConflictingCacheDropins, onRecheckConflicts: recheckCacheConflicts, key: 'varnish' })),
			liteSpeedDetected ? wizardServiceSection('litespeed', __('Setup LiteSpeed', 'ultracache'), h(LiteSpeedCard, { setupMode: true, layer: liteSpeedLayer, diagnostics, settings: Object.assign({}, settings, { liteSpeedCacheEnabled: wizardLiteSpeedEnabled }), busy: wizardServiceBusy,
				onSettingChange: (key, value) => { if (key === 'liteSpeedCacheEnabled') { wizardChoicesChangedRef.current.liteSpeed = true; setWizardLiteSpeedEnabled(value); } else { return updateSetting(key, value); } },
				onRedetect: redetectExternalCaches, key: 'litespeed' })) : null,
		].filter(Boolean) : [];

		return h('div', { className: 'uc-dashboard-shell max-w-6xl p-6 space-y-8', 'data-active-tab': activeTab }, [
			h('header', { className: 'uc-dashboard-header flex flex-col gap-4 md:flex-row md:justify-between md:items-end', key: 'header' }, [
				h('div', { key: 'title' }, [
					h('h1', { className: 'text-3xl font-black tracking-tighter m-0 text-white' }, 'UltraCache'),
					h(
						'p',
						{ className: 'text-zinc-500 text-xs tracking-widest mt-2 mb-0' },
						__("Page cache, object cache, compression, warmups, fonts, and next-gen images", 'ultracache')
					),
				]),
				h('div', { className: 'uc-dashboard-header-actions flex flex-wrap gap-3', key: 'actions' }, [
					h(AdminThemeToggle, {
						checked: isUltraCacheTheme,
						disabled: adminThemeSaving,
						onChange: (enabled) => {
							setAdminTheme(enabled ? THEME_ULTRACACHE : THEME_NATIVE).catch(() => {});
						},
						key: 'admin-theme-toggle',
					}),
					h(Button, {
						onClick: purgeCache,
						disabled: busy || !!asyncActions.purge_all,
						variant: 'primary'
					}, asyncActions.purge_all ? 'Processing via dashboard…' : (busy ? 'Working…' : 'Flush All Cache')),
				]),
			]),

			h('nav', { className: 'uc-dashboard-tabs', 'aria-label': __('UltraCache sections', 'ultracache'), key: 'dashboard-tabs' },
				dashboardTabs.map((tab) => h('button', {
					type: 'button',
					className: classNames('uc-dashboard-tab', activeTab === tab.key ? 'is-active' : ''),
					'aria-current': activeTab === tab.key ? 'page' : undefined,
					onClick: () => selectDashboardTab(tab.key),
					key: tab.key,
				}, tab.label))
			),

			h(ToastViewport, { toasts, onDismiss: dismissToast, key: 'toast-viewport' }),
			h(VarnishCapabilityDialog, { open: wizardVarnishDialog.open, state: wizardVarnishDialog,
				onClose: () => setWizardVarnishDialog(current => Object.assign({}, current, { open: false })), key: 'wizard-varnish-dialog' }),
			h(RuntimeScanProgressDialog, Object.assign({}, wizardRuntimeDialog, {
				onClose: () => setWizardRuntimeDialog(current => Object.assign({}, current, { open: false })), key: 'wizard-runtime-dialog' })),
			h(SupportModal, {
				open: supportModalOpen,
				isMobile,
				onClose: closeSupportModal,
				onHireClick: handleHireClick,
				key: 'support-modal',
			}),
			h(VersionHelpModal, {
				open: versionHelpModalOpen,
				version: ultracache.version || '',
				onClose: closeVersionHelpModal,
				key: 'version-help-modal',
			}),
			h(FirstRunSetupWizard, {
				open: firstRunWizardOpen,
				serviceControls: wizardServiceControls, serviceBusy: wizardServiceBusy, serviceScreen: wizardServiceScreen, serviceSelection: wizardServiceSelection,
				onServiceSelectionChange: (key, value) => setWizardServiceSelection(current => Object.assign({}, current, { [key]: value })),
				onServiceNavigate: navigateWizardServiceScreen, onRefreshServices: redetectExternalCaches,
				state: firstRunWizardState,
				plan: firstRunWizardPlan,
				loading: firstRunWizardPlanBusy,
				loadError: firstRunWizardPlanError,
				applying: firstRunWizardApplying,
				applyComplete: firstRunWizardApplyComplete,
				progress: firstRunWizardProgress,
                analysisContent: wizardAnalysis ? h(wizardAnalysis.phase === 'cookie_analysis' ? CookieScan : wizardAnalysis.phase === 'frontend_optimization' ? FrontendOptimization : PartScan, {
                    key: wizardAnalysis.phase, autoStart: true, embedded: true, anonymousOnly: true,
                    jobId: wizardAnalysis.jobId,
                    onSettingsChanged: refreshFrontendComparisonSettings,
                    settings: settingsRef.current || {}, components: settingsRef.current?.fragmentComponents || [],
                    onProgress: wizardAnalysis.onProgress, onSettled: wizardAnalysis.onSettled}) : null,
				process,
				etaText,
				javascriptNotice: firstRunWizardJavascriptNotice,
				javascriptStrategyChoice: wizardJavascriptStrategyChoice,
                compareFrontend: wizardCompareFrontend, onCompareFrontendChange: setWizardCompareFrontend,
				objectCacheBackend: wizardObjectCacheBackend,
				objectCacheOptions: (typeof getObjectCacheBackendChoices === 'function' ? getObjectCacheBackendChoices() : []).map((choice) => ({ value: choice.value, label: choice.label })).concat([
					{ value: 'external', label: __('Do not manage Object Cache with UltraCache', 'ultracache') },
				]),
				warmScope: wizardWarmScope,
				menuLocation: wizardMenuLocation,
				menuDepth: wizardMenuDepth,
				fullSiteSources: wizardFullSiteSources,
				menuOptions: getWarmMenuOptions(),
				menuDepthOptions: getWarmMenuDepthOptions(),
				fullSiteSourceOptions: getFullSiteSourceOptions(),
				mediaStepActive: setupMediaStepActive,
				mediaSkipRequested: setupMediaSkipRequested,
				onJavascriptStrategyChoiceChange: value => { wizardChoicesChangedRef.current.javascript = true; setWizardJavascriptStrategyChoice(value); },
				onObjectCacheBackendChange: value => { wizardChoicesChangedRef.current.objectCache = true; setWizardObjectCacheBackend(value); if (value !== 'external') { setRedisForm(current => Object.assign({}, current, { objectCacheBackend: value })); } },
				onWarmScopeChange: setWizardWarmScope,
				onMenuLocationChange: setWizardMenuLocation,
				onMenuDepthChange: setWizardMenuDepth,
				onFullSiteSourcesChange: setWizardFullSiteSources,
				onSkipMedia: requestSetupMediaSkip,
				onClose: closeFirstRunWizard,
				onStart: startFirstRunWizard,
				onRetry: () => loadFirstRunWizardPlan(firstRunWizardState),
				onRetryJavascript: options => confirmFirstRunWizard({ javascriptOnly: true, resumeJavascript: !!(options && options.resume) }),
				onReviewServices: () => { setFirstRunWizardExecutionState(current => Object.assign({}, current || firstRunWizardState, { current_step: 'configure' })); setFirstRunWizardApplyComplete(false); setWizardServiceScreen('choices'); },
				onApply: confirmFirstRunWizard,
				onFinish: finishFirstRunWizard,
				key: 'setup-wizard',
			}),

			renderMediaConversionTestModal(),
			renderMediaLibraryReplacementWarningModal(),
			renderMediaLibraryReplacementPreviewModal(),
			renderMediaLibraryReplacementDbPreviewModal(),
			renderMediaLibraryReplacementBlockersModal(),
			renderMediaLibraryReplacementCleanupPreviewModal(),

			h(
				Card,
				{
					title: __("Optimal Configuration", 'ultracache'),
					description: OPTIMAL_SETTINGS_RECIPE.description,
					key: 'optimal-settings-card',
					hidden: activeTab !== 'overview',
				},
				[
					h('div', { className: 'flex flex-col gap-4', key: 'optimal-settings-content' }, [
						h('p', { className: 'text-sm text-zinc-400 m-0 max-w-3xl', key: 'storage-upgrade-note' }, [
							h('strong', { key: 'title' }, __('Upgrading from dev.1295 or earlier:', 'ultracache')), ' ',
							__('UltraCache starts with fresh settings and generated caches. Use Start Wizard or configure the plugin manually. WordPress content, original media and media replacement/restore data are kept.', 'ultracache'),
						]),
						h('p', { className: 'text-sm text-zinc-400 m-0 max-w-3xl', key: 'optimal-settings-note' }, __('You can still adjust every setting manually after running the wizard.', 'ultracache')),
						h('div', { className: 'flex flex-wrap gap-3', key: 'overview-quick-actions' }, [
							h(Button, {
								onClick: setupWizardCanResume ? resumeSetupWizardFromDashboard : startSetupWizardFromDashboard,
								disabled: !!asyncActions.apply_optimal_settings || firstRunWizardApplying || firstRunWizardPlanBusy,
								variant: 'primary',
								key: 'start-or-resume-setup-wizard',
							}, (firstRunWizardApplying || firstRunWizardPlanBusy || !!asyncActions.apply_optimal_settings)
								? __('Running…', 'ultracache')
								: (setupWizardCanResume ? __('Resume Wizard', 'ultracache') : __('Start Wizard', 'ultracache'))),
							setupWizardCanResume ? h(Button, {
								onClick: restartSetupWizardFromDashboard,
								disabled: !!asyncActions.apply_optimal_settings || firstRunWizardApplying || firstRunWizardPlanBusy,
								key: 'restart-setup-wizard',
							}, __('Restart Wizard', 'ultracache')) : null,
						]),
					]),
				]
			),

			activeTab === 'overview' ? h(ErrorHistoryCard, { key: 'error-history', settings, onSettingChange: updateSetting, busy }) : null,


			h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4', hidden: activeTab !== 'cache', key: 'jobs' }, [
			h(
					Card,
					{
						title: __("Cache Engine", 'ultracache'),
						description: __("Core page cache behavior, compression variants, and safe prefetch hints.", 'ultracache'),
						key: 'cache-engine',
						hidden: activeTab !== 'cache',
					},
					[
						h(ToggleRow, {
							label: __("Serve cached pages", 'ultracache'),
							description: __("Serve eligible public requests from existing HTML cache. Manual warm-up can prepare files independently.", 'ultracache'),
							checked: settings.pageCacheEnabled,
							onChange: (value) => updateSetting('pageCacheEnabled', value),
							disabled: busy,
							key: 'page',
						}),
                        h(ToggleRow, {
                            label: __('Build cache on visit', 'ultracache'),
                            description: __('Automatically build missing or expired public HTML cache when an eligible page is visited.', 'ultracache'),
                            checked: !!settings.buildCacheOnVisit,
                            onChange: (value) => updateSetting('buildCacheOnVisit', value),
                            disabled: busy,
                            key: 'build-cache-on-visit',
                        }),
                        !settings.pageCacheEnabled && settings.frontendOptimizationsActive
                            ? h('div', { className: 'uc-inline-diagnostic is-disabled', role: 'status', key: 'optimization-without-html-cache' },
                                __('UltraCache HTML cache delivery is off, while optimizations remain active. Requests handled dynamically by WordPress process the page again, which may significantly increase server processing and time to first byte (TTFB).', 'ultracache'))
                            : null,
						h(ToggleRow, {
							label: __('Browser Cache Headers', 'ultracache') + ' (.htaccess)',
							description: __("Write browser cache headers for static assets while keeping HTML, JSON, and XML revalidation-oriented. Requires .htaccess processing with mod_headers and/or mod_expires on Apache-compatible hosts. Use Advanced diagnostics to check the actual public response headers, including server/CDN overrides.", 'ultracache'),
							checked: settings.browserCacheRulesEnabled,
							onChange: (value) => updateSetting('browserCacheRulesEnabled', value),
							disabled: busy,
							key: 'browser-cache-rules',
						}),
						h(ToggleRow, {
							label: __('Apache Static HTML Delivery', 'ultracache') + ' (.htaccess)',
							description: __("Serve already-built anonymous HTML cache aliases directly through Apache for safe queryless GET requests before WordPress/PHP starts.", 'ultracache'),
							checked: !!settings.apacheStaticHtmlDeliveryEnabled,
							onChange: (value) => updateSetting('apacheStaticHtmlDeliveryEnabled', value),
							disabled: busy || !settings.pageCacheEnabled || !!settings.liteSpeedCacheEnabled,
							disabledReason: settings.liteSpeedCacheEnabled
								? __('Apache Static HTML Delivery cannot be enabled while Native LiteSpeed HTML Cache is active. Disable Native LiteSpeed HTML Cache first.', 'ultracache')
								: '',
							tooltip: __("What it does: lets Apache serve a ready-made cached HTML file before WordPress and PHP start.\n\nWhy it helps: safe repeat visits can skip the WordPress kitchen completely and get the saved page from the shelf.\n\nWatch for: this only applies to safe anonymous queryless GET requests. It skips unsafe cookies, query strings, admin, login, REST, AJAX, WooCommerce dynamic paths, cart, checkout, account, and session-like visits. PHP debug headers and PHP hit counters do not run for these server-level hits.", 'ultracache'),
							key: 'apache-static-html-delivery',
						}),
							h('div', { className: 'py-4', key: 'html-compression-delivery' }, [
								h('div', { className: 'uc-field-wrap' }, [
									h('label', { className: 'block text-sm font-medium text-white' }, renderLabelWithHelp(
										__('HTML Compression', 'ultracache'),
										getHtmlCompressionDeliveryDescription(compressionSupport)
									)),
									h('div', { className: 'text-xs text-zinc-500 mt-1 mb-2', role: 'status' }, compressionChecking ? __('Checking server compression…', 'ultracache') : getHtmlCompressionDeliveryDescription(compressionSupport)),
									compressionError ? h('p', { role: 'alert' }, compressionError) : null,
									h(CustomSelect, {
										value: serverManagedCompression ? 'off' : getHtmlCompressionDeliveryValue(settings),
										onChange: (value) => queueSettingsPatch(getHtmlCompressionDeliveryPatch(value)),
										disabled: busy || compressionChecking,
										options: [
											{
												value: 'off',
												label: serverManagedCompression ? __('Server managed', 'ultracache') : __('Off', 'ultracache'),
											},
											{
												value: 'gzip',
												label: __('Gzip compression', 'ultracache'),
												disabled: serverManagedCompression || (compressionSupport.gzip && compressionSupport.gzip.available === false),
											},
											{
												value: 'brotli',
												label: __('Brotli compression', 'ultracache'),
												disabled: serverManagedCompression || (compressionSupport.brotli && compressionSupport.brotli.available === false),
											},
										],
									}),
								]),
							]),
							h(ToggleRow, {
								label: __("Speculation Rules Prefetch", 'ultracache'),
								description: __("Enable safe prefetch-only speculative loading for likely next-page internal navigations through WordPress Core. Off disables WordPress Core speculation rules. Logged-in users, query-string links, WooCommerce flows, admin-like paths, nofollow links, and visible excluded paths stay excluded.", 'ultracache'),
								checked: settings.speculationRulesEnabled,
								onChange: (value) => updateSetting('speculationRulesEnabled', value),
								disabled: busy,
								key: 'cache-engine-speculation-rules',
							}),

					]
				),
				h(
					Card,
					{
						title: __("Warm Cache", 'ultracache'),
						description: __("Crawl public URLs and prebuild static cache files.", 'ultracache'),
						key: 'warm',
						hidden: activeTab !== 'cache',
					},
					[
						warmConfigurationMessage ? h('div', { className: 'mt-4 text-xs text-amber-300 bg-amber-500/10 border border-amber-500/20 rounded-xl px-3 py-2', key: 'warm-disabled-message' }, warmConfigurationMessage) : null,
						h('p', { className: 'mt-4 text-sm text-slate-300', key: 'cold-optimization-behavior' }, __("Uncached public pages are served immediately and optimized automatically in the background. Manual Warm prepares the complete page before it finishes.", 'ultracache')),
						h(ToggleRow, {
							label: __("Also prepare CSS bundles", 'ultracache'),
							description: __("Manual Warm completes the selected page optimizations. Enable this option to also prepare the configured CSS bundle when its frontend delivery is disabled.", 'ultracache'),
							checked: !!settings.warmCssBundlesEnabled,
							onChange: (value) => updateSetting('warmCssBundlesEnabled', value),
							disabled: warmBusy,
							key: 'warm-css-bundles-enabled',
						}),
						h('div', { className: 'mt-4 uc-warm-cache-actions', style: { display: 'flex', flexDirection: 'column', gap: '12px' }, key: 'warm-homepage-actions' }, [
							h(
								'button',
								{
									className: 'uc-btn uc-btn--primary flex-1 min-w-[220px] text-white py-3 font-bold',
									onClick: () => (includeCssInManualWarm ? warmFrontpageHtmlCss() : warmFrontpageHtml()),
									disabled: warmBusy,
								},
								warmBusy ? 'Engine Busy' : 'Warm Up Homepage'
							),
						]),
						h('div', { className: 'mt-5 grid grid-cols-1 gap-4', key: 'warm-menu-scope-controls' }, [
							h(SelectField, {
								label: __("Menu warm-up", 'ultracache'),
								description: __("Choose any saved WordPress menu. Assigned/frontend menus are listed first; other saved menus run only when selected.", 'ultracache'),
								value: settings.warmMenuLocation || '',
								onChange: (value) => updateSetting('warmMenuLocation', value),
								disabled: warmBusy,
								options: getWarmMenuOptions(),
							}),
							h(SelectField, {
								label: __("Menu depth", 'ultracache'),
								description: __("Depth 1 = top-level only. All = every child item in the selected menu.", 'ultracache'),
								value: settings.warmMenuDepth || '',
								onChange: (value) => updateSetting('warmMenuDepth', value),
								disabled: warmBusy,
								options: getWarmMenuDepthOptions(),
							}),
						]),
						menuWarmScopeMessage ? h('div', { className: 'mt-2 text-xs text-zinc-500', key: 'warm-menu-scope-hint' }, menuWarmScopeMessage) : null,
						h('div', { className: 'mt-4 uc-warm-cache-actions', style: { display: 'flex', flexDirection: 'column', gap: '12px' }, key: 'warm-menu-actions' }, [
							h(
								'button',
								{
									className: 'uc-btn uc-btn--primary flex-1 min-w-[220px] text-white py-3 font-bold',
									onClick: () => (includeCssInManualWarm ? startMenuWarmingWithFrontpageCss(false) : startMenuWarming(false)),
									disabled: warmBusy || !menuWarmScopeReady,
								},
								!menuWarmScopeReady ? 'Select Menu + Depth First' : (warmBusy ? 'Engine Busy' : (getJobControls(selectedMenuWarmJobType).canResume ? 'Resume Warm Up Configured Menu' : 'Warm Up Configured Menu'))
							),
						]),

						h('div', { className: 'mt-5', key: 'warm-full-scope-controls' }, [
							h(MultiSelectField, {
								label: __("Full-site warm-up sources", 'ultracache'),
								description: __("Choose the URL sources for full-site and scheduled / cron warm-up. The counts below help you choose the Scheduled / Cron warm limit; the limit itself remains user-controlled.", 'ultracache'),
								value: settings.warmFullSiteSources || '',
								onChange: (value) => updateSetting('warmFullSiteSources', value),
								disabled: warmBusy,
								options: getFullSiteSourceOptions(),
							}),
						]),
						h('div', { className: 'mt-4 uc-warm-cache-actions', style: { display: 'flex', flexDirection: 'column', gap: '12px' }, key: 'warm-full-actions' }, [
							h(
								'button',
								{
									className: 'uc-btn uc-btn--primary flex-1 min-w-[220px] text-white py-3 font-bold',
									onClick: () => (includeCssInManualWarm ? startWarmingAllWithFrontpageCss(false) : startWarming(false)),
									disabled: warmBusy,
								},
								warmBusy ? 'Engine Busy' : (getJobControls(selectedFullWarmJobType).canResume ? 'Resume Warm Up Full Site' : 'Warm Up Full Site')
							),
						]),

					]
				),

			]),

            SettingsAccordionCard({ keyName: 'cookie-database-box', hidden: activeTab !== 'cache', defaultOpen: false,
                title: __('Cookie Decisions', 'ultracache'), children: [
                    h(TabGate, { visible: activeTab === 'cache', key: 'cookie-database-tab-gate' },
                        h(CookieDatabaseCard))],
            }),

            SettingsAccordionCard({
                title: __('Dynamic parts, ESI & Ajax', 'ultracache'),
                description: __('Choose delivery independently from content scope. Public fragments share the existing default lifetime; declared personal fragments keep their owner isolation.', 'ultracache'),
                hidden: activeTab !== 'cache', keyName: 'dynamic-parts-box', defaultOpen: false,
                children: [
                        h(ToggleRow, {
                            label: __('Cache dynamic fragments', 'ultracache'),
                            description: __('Reuse supported fragment output within its actual lifetime. When off, fragment delivery remains active and renders again for each request. Public HTML caching is independent.', 'ultracache'),
                            checked: settings.fragmentCacheEnabled !== false,
                            onChange: (value) => updateSetting('fragmentCacheEnabled', value),
                            disabled: busy,
                            key: 'fragment-cache',
                        }),
                h(SelectField, {
                    label: __('Dynamic parts delivery', 'ultracache'), value: settings.fragmentDeliveryDefault || 'native',
                    options: [{value: 'native', label: __('Native', 'ultracache')}, {value: 'ajax', label: __('Ajax + ESI cache', 'ultracache')}, {value: 'esi', label: __('ESI', 'ultracache')}],
                    description: __('Choose how dynamic parts are delivered across the site. Individual part settings override this default. Delivery does not change a part\'s public or private cache scope.', 'ultracache'),
                    onChange: value => updateSetting('fragmentDeliveryDefault', value), disabled: busy, key: 'fragment-delivery-default',
                }),
                h('div', {className: 'text-xs text-zinc-500 mt-1 mb-2', role: 'status', 'aria-live': 'polite', key: 'fragment-delivery-explanation'}, [
                    ...getFragmentDeliveryDescription(settings.fragmentDeliveryDefault || 'native').map((text, index) => h('p', {key: index}, text)),
                    settings.fragmentDeliveryDefault === 'ajax' || settings.fragmentDeliveryDefault === 'esi'
                        ? h('p', {key: 'retention'}, __('Cache dynamic fragments controls reuse of saved output. When off, each fragment request renders again. Public and private parts keep their respective cache scope.', 'ultracache'))
                        : null,
                ]),
                h(NumberRow, {label: __('Default fragment lifetime', 'ultracache'), value: Number.isInteger(settings.fragmentLifetime) ? settings.fragmentLifetime : '',
                    description: __('Leave empty to follow the HTML cache Fresh TTL. Enter seconds for a custom lifetime; zero disables retention. Per-part custom lifetimes override this value. Authentication, sessions and nonces keep their own expiration.', 'ultracache'),
                    min: 0, max: 2147483647, commitOnBlur: true, allowEmpty: true,
                    onChange: value => { if (value === '' || Number.isInteger(Number(value))) { updateSetting('fragmentLifetime', value === '' ? 'html' : Number(value)); } },
                    disabled: busy, key: 'fragment-lifetime'}),
                h(PartScan, {key: 'part-analysis', components: settings.fragmentComponents || [], settings, onSetting: updateSetting, disabled: busy,
                    onBeforeCompare: syncQueuedSettingsBeforeAction,
                    onBusyChange: setBusy, onSettingsChanged: refreshFrontendComparisonSettings}),
                ],
            }),

			SettingsAccordionCard({
						keyName: 'query-string-args-caching-box',
						defaultOpen: false,
						hidden: activeTab !== 'cache',
						title: __("Query strings caching", 'ultracache'),
						description: __("Control which query-string URL variants are eligible for public HTML cache.", 'ultracache'),
						children: [
							h(ToggleRow, {
															label: __("Enable query-string args caching", 'ultracache'),
															description: __("Allow UltraCache to cache URL variants that include query-string args. Excluded query-string args always bypass cache. The whitelist below must contain every query key; an empty whitelist bypasses query-string caching.", 'ultracache'),
															checked: !!settings.cacheQueryStringsEnabled,
															onChange: (value) => updateSetting('cacheQueryStringsEnabled', value),
															disabled: busy,
															key: 'query-string-caching',
														}),
							(() => {
								const allowlistCount = getEffectiveQueryAllowlistCount(settings.cacheQueryStringAllowlist || '', settings.cacheExceptionQueryArgs || '');
								const selectedLevel = ['1', '2', '3', '4', 'all'].indexOf(String(settings.cacheQueryCombinationLevel || '2')) !== -1
									? String(settings.cacheQueryCombinationLevel || '2')
									: '2';
								const calculation = getQueryCombinationDisplay(selectedLevel, allowlistCount);
								return h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4', key: 'query-combination-level-wrap' }, [
									h(SelectField, {
										label: __("Query cache combination level", 'ultracache'),
										description: __("Hard limit for cached query-string identities per URL path. When the limit is full, new unknown query variants bypass cache instead of evicting older variants.", 'ultracache'),
										value: selectedLevel,
										onChange: (value) => updateSetting('cacheQueryCombinationLevel', value),
										disabled: busy,
										options: [
											{ value: '1', label: __('1 — 8 variants per URL', 'ultracache') },
											{ value: '2', label: __('2 — 64 variants per URL (Default)', 'ultracache') },
											{ value: '3', label: __('3 — 512 variants per URL', 'ultracache') },
											{ value: '4', label: __('4 — 4,096 variants per URL', 'ultracache') },
											{ value: 'all', label: __('ALL — NOT RECOMMENDED', 'ultracache') },
										],
										key: 'query-cache-combination-level',
									}),
									h('div', { className: 'uc-field-wrap', key: 'query-cache-combination-calculator' }, [
										h('div', { className: 'block text-sm font-medium text-white' }, __('Current combination limit', 'ultracache')),
										h('div', { className: 'text-xs text-zinc-500 mt-1 mb-2' }, __('Calculated from the selected level and saved exclusions. ALL uses every effective unique allowlisted arg. The shown capacity includes parameter-language variants and the existing numeric maximum of this server.', 'ultracache')),
										h('div', { className: 'uc-field-input min-h-[42px] flex items-center' }, calculation.limitText + ' ' + __('cached query variants per URL', 'ultracache')),
										h('div', { className: 'text-xs text-zinc-500 mt-2' }, __('Effective allowlisted query args', 'ultracache') + ': ' + String(allowlistCount)),
										calculation.warning ? h('div', { className: 'text-xs text-amber-400 mt-2' }, calculation.warning) : null,
									]),
								]);
							})(),
							h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 uc-exclusions-grid', key: 'query-string-fields' }, [
															h(SaveableTextAreaField, {
																											label: __("Query-string args whitelist", 'ultracache'),
																											description: __("Required when query-string caching is enabled. Add one query key per line. UltraCache caches a query-string URL only when every query arg is listed here; an empty whitelist bypasses query-string caching. Populate appends detected attributes, taxonomies, categories and tags without removing custom entries.", 'ultracache'),
																											value: settings.cacheQueryStringAllowlist || '',
																											onSave: (value) => updateSetting('cacheQueryStringAllowlist', value),
																											disabled: busy,
																											placeholder: 'product_cat\nproduct_tag\ncategory_name\ntag\nfilter_format\nquery_type_format\npa_format',
																											saveLabel: 'Save Query-string Whitelist',
																											populateLabel: __("Populate", 'ultracache'),
																											populateWarning: 'Detected taxonomy/attribute query args will be appended. Existing custom entries are preserved.',
																											onPopulate: populateQueryStringAllowlist,
																											key: 'query-string-args-whitelist',
																										}),
															h(SaveableTextAreaField, {
																											label: __("Excluded query-string args from Caching", 'ultracache'),
																											description: __("One query key per line. This is the visible/editable query-arg exclusion list. Empty means no configured query exclusions. Reset Defaults replaces this draft; Populate Defaults appends recommended entries. Save to apply either change.", 'ultracache'),
																											value: settings.cacheExceptionQueryArgs || '',
																											onSave: (value) => updateSetting('cacheExceptionQueryArgs', value),
																											disabled: busy,
																											placeholder: 'preview\nadd-to-cart\nwc-ajax',
																											saveLabel: 'Save Excluded Query-string Args',
																											populateLabel: __("Populate Defaults", 'ultracache'),
																											populateWarning: 'Missing recommended query-string exclusions will be appended to this draft. Your custom entries are preserved. Save to apply.',
																											onPopulate: async (currentDraft) => Array.from(new Set(normalizeSettingListLines(currentDraft).concat(normalizeSettingListLines(await populateDefaultSettingList('cacheExceptionQueryArgs', 'excluded query-string args'))))).join('\n'),
											resetValue: String((initialDefaults || {}).cacheExceptionQueryArgs || ''),
											resetLabel: __('Reset Defaults', 'ultracache'),
																											key: 'excluded-query-string-args-from-caching',
																										}),
														]),
						],
					}),
			!firstRunWizardApplying ? h(ProgressPanel, {
				process,
				etaText,
				onCancel: requestCancel,
				showWhenInactive: !!process.showWhenInactive,
				key: 'job-progress-after-jobs',
			}) : null,


			h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4', hidden: ['media', 'javascript', 'fonts-css'].indexOf(activeTab) === -1, key: 'settings' }, [

				h(
				Card,
				{
					title: __("Media Optimization", 'ultracache'),
					description: __("Controls frontend AVIF/WebP URL rewriting, missing-media queueing, and image frontend handling.", 'ultracache'),
					key: 'media-optimization',
					hidden: activeTab !== 'media',
				},
				[
					h(ToggleRow, {
						label: __("Enable Media Rewrite", 'ultracache'),
						description: __("Enable AVIF/WebP media URL rewriting according to the selected output policy. The actual media files must already exist or be generated through batch conversion, generate on upload, or queue missing media on demand.", 'ultracache'),
						checked: mediaOptimizationEnabled,
						onChange: (value) => updateMediaOptimizationSetting(value),
						disabled: busy,
						key: 'media-optimization-enabled',
					}),
					h(ToggleRow, {
						label: __("Rewrite on upload", 'ultracache'),
						description: __("When enabled, newly uploaded images and their registered thumbnail sizes are queued for next-gen conversion.", 'ultracache'),
						checked: !!settings.mediaGenerateOnUploadEnabled,
						onChange: (value) => updateSetting('mediaGenerateOnUploadEnabled', value),
						disabled: busy,
						key: 'media-generate-upload',
					}),
					h('div', { key: 'media-generate-demand-safety' }, [
						h(ToggleRow, {
							label: __("Queue Missing Media During Page Generation", 'ultracache'),
							description: __("When enabled, UltraCache queues missing AVIF/WebP variants while WordPress generates or regenerates page HTML, including uncached requests, warm-up, cron warm, and stale regeneration. Conversion runs separately in the background.", 'ultracache'),
							checked: !!settings.mediaGenerateOnDemandEnabled,
							onChange: (value) => updateSetting('mediaGenerateOnDemandEnabled', value),
							disabled: busy || !mediaOptimizationEnabled,
							key: 'media-generate-demand',
						}),

					]),
					h(ToggleRow, {
						label: __("Safe CLS Dimensions", 'ultracache'),
						description: __("Inject missing width and height on local images using attachment metadata first and local file dimensions as fallback.", 'ultracache'),
						checked: settings.clsDimensionsEnabled,
						onChange: (value) => updateSetting('clsDimensionsEnabled', value),
						disabled: busy,
						key: 'media-cls-dimensions',
					}),
					h(ToggleRow, {
						label: __('Responsive image delivery', 'ultracache'),
						description: __('Build missing responsive image choices from existing WordPress attachment sizes, including when a theme or plugin disables native srcset. Preserve authored responsive markup. No image resizing or regeneration.', 'ultracache'),
						checked: !!settings.mediaResponsiveImagesEnabled,
						onChange: value => updateSetting('mediaResponsiveImagesEnabled', value),
						disabled: busy,
						key: 'media-responsive-image-delivery',
					}),
					h(ToggleRow, {
						label: __("LCP Image Priority", 'ultracache'),
						description: __("Prioritize likely hero/LCP images. In normal mode UltraCache can mark the detected candidate and inject a preload; when Fix sliders / hero sections is active, it uses SR7/Revolution Slider first-slide discovery plus a lifecycle-safe runtime guard.", 'ultracache'),
						checked: settings.lcpImagePriorityEnabled,
						onChange: (value) => updateSetting('lcpImagePriorityEnabled', value),
						disabled: busy,
						key: 'media-lcp-priority',
					}),
					h(ToggleRow, {
						label: __("LCP Frontend Discovery", 'ultracache'),
						description: __("Adds a lightweight browser discovery layer on top of LCP Image Priority. It observes the actual browser LCP for more accurate page-specific priority. The frontend cost is very small, and discovery stops for each page and viewport after the same result is confirmed in two of the last three visits.", 'ultracache'),
						checked: !!settings.lcpFrontendDiscoveryEnabled,
						onChange: (value) => updateSetting('lcpFrontendDiscoveryEnabled', value),
						disabled: busy || !settings.lcpImagePriorityEnabled,
						key: 'media-lcp-frontend-discovery',
					}),
					h(ToggleRow, {
						label: __("Lazy load & async images", 'ultracache'),
						description: __("Adds native loading=\"lazy\" and decoding=\"async\" without image-count or keyword exclusions. Keeps authored eager/high-priority images and explicit no-lazy attributes/classes. With LCP Image Priority, starts after a detected LCP boundary; otherwise processes all eligible images.", 'ultracache'),
						checked: !!settings.lazyLoadImagesEnabled,
						onChange: (value) => updateSetting('lazyLoadImagesEnabled', value),
						disabled: busy,
						key: 'media-lazy-load-images',
					}),
					h(ToggleRow, {
						label: __("Lazy load third-party iframes", 'ultracache'),
						description: __("Delays offscreen third-party embeds until they are within 400 pixels of the viewport. Use Advanced → General Exclusions for embeds or pages that should keep their original loading. Explicit loading=eager and no-lazy HTML attributes are respected. HTML retains native lazy loading when the runtime cannot execute; without scripting the browser loads the embed normally.", 'ultracache'),
						checked: !!settings.lazyLoadThirdPartyIframesEnabled,
						onChange: (value) => updateSetting('lazyLoadThirdPartyIframesEnabled', value),
						disabled: busy,
						key: 'media-lazy-load-third-party-iframes',
					}),
					!mediaSupport.supported
						? h(
							'div',
							{
								className:
									'mt-4 p-3 bg-rose-500/10 border border-rose-500/20 rounded text-rose-400 text-xs',
							},
							__("No native AVIF/WebP encoder was detected. You can still start optimization; unavailable conversions will be listed in Dashboard messages.", 'ultracache')
						 )
						: null,
				]
			),

								h(
				Card,
				{
					title: __("AVIF / WebP Batch Optimization", 'ultracache'),
					description: __("This will not replace your actual library. It will optimize the images served by UltraCache. Your actual library images will remain untouched.", 'ultracache'),
					key: 'batch-media-conversion',
					hidden: activeTab !== 'media',
				},
				[
					h('div', { className: 'text-xs text-zinc-500 mt-1', key: 'media-batch-support-summary' }, 'Optimization support: Imagick installed ' + (mediaSupport.imagick ? 'Yes' : 'No') + ' · Imagick AVIF test ' + (mediaSupport.imagick_avif ? 'Passed' : 'Failed') + ' · Imagick WebP available ' + (mediaSupport.imagick_webp ? 'Yes' : 'No') + ' · GD AVIF test ' + (mediaSupport.gd_avif ? 'Passed' : 'Failed') + ' · GD WebP available ' + (mediaSupport.gd_webp ? 'Yes' : 'No')),
					h('div', { className: 'grid grid-cols-1 md:grid-cols-3 gap-4 mt-4', key: 'media-batch-summary' }, [
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'optimized-files' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __("Optimized image files", 'ultracache')),
							h('div', { className: 'text-2xl font-black text-white mt-1' }, formatOptimizedImageCount(optimizedImagesTotal)),
							h('div', { className: 'text-xs text-zinc-500 mt-1' }, [
								h('div', { key: 'optimized-avif' }, formatOptimizedImageCount(optimizedAvifTotal) + ' AVIF'),
								h('div', { key: 'optimized-webp' }, formatOptimizedImageCount(optimizedWebpTotal) + ' WebP'),
							]),
							!mediaFileCounts.initialized ? h('div', { className: 'text-xs text-zinc-500 mt-1', key: 'unmeasured-files' }, __('Use Refresh Optimized File Counts to count existing AVIF/WebP files.', 'ultracache')) : null,
						]),
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'queue-status' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __("Media queue items", 'ultracache')),
							h('div', { className: 'text-2xl font-black text-white mt-1' }, formatMediaQueueCount(mediaQueueTotal)),
							h('div', { className: 'text-xs text-zinc-500 mt-1' }, [
								h('div', { key: 'queue-completed' }, formatMediaQueueCount(mediaQueueCompleted) + ' completed'),
								h('div', { key: 'queue-pending' }, formatMediaQueueCount(mediaQueuePending) + ' pending'),
								h('div', { key: 'queue-processing' }, formatMediaQueueCount(mediaQueueProcessing) + ' processing'),
								h('div', { key: 'queue-failed' }, formatMediaQueueCount(mediaQueueFailed) + ' failed'),
								]),
						]),
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'queue-health' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __("Queue health", 'ultracache')),
							h('div', { className: mediaQueueMeasurementsFailed || mediaQueueNeedsRepair || mediaQueueFailed > 0 ? 'text-lg font-black text-amber-300 mt-1' : 'text-lg font-black text-emerald-300 mt-1' }, mediaQueueMeasurementsFailed ? 'Measurements unavailable' : (mediaQueueNeedsRepair ? 'Needs repair' : (mediaQueueFailed > 0 ? 'Needs retry' : (mediaQueueIsComplete ? 'Complete' : 'Ready')))),
							mediaQueueMeasurementsFailed ? h('div', { className: 'text-xs text-zinc-500 mt-1', key: 'queue-measurement-error' }, 'See Dashboard messages. Available conversions can continue.') : null,
							h('div', { className: 'text-xs text-zinc-500 mt-1' }, [
								h('div', { key: 'queue-policy' }, 'Target policy: ' + (('avif' === settings.mediaOutputMode) ? 'AVIF' : 'WebP')),
								h('div', { key: 'queue-fallback' }, 'Fallback: ' + (('avif' === settings.mediaOutputMode) ? (('webp' === settings.mediaFallbackFormat) ? 'WebP' : 'Original') : 'Original')),
								h('div', { key: 'queue-format' }, 'Queue format: Best'),
							]),
						]),
					]),

					h('div', { className: 'mt-5 uc-media-batch-actions', style: { display: 'flex', flexDirection: 'column', gap: '12px' }, key: 'media-batch-actions' }, [
						h('div', { className: 'uc-media-regenerate-existing', key: 'regenerate-existing' }, h(ToggleRow, {
							label: __('Regenerate existing optimized images', 'ultracache'),
							description: __('Applies to the conversion actions below, including homepage-only optimization.', 'ultracache'),
							tooltip: __('ON: Rebuild the AVIF/WebP versions needed by the selected conversion, even if they already exist, using the current Image Rewrite Format, Image Rewrite Fallback Format and Image compression level. OFF: Reuse current optimized images; generate missing or outdated conversions. Original uploads are preserved. Homepage-only conversion stays limited to its discovered images. Saved jobs resume in their original mode. Scans, counts, Retry failed media and history actions do not regenerate completed images.', 'ultracache'),
							checked: !!mediaRegenerateExistingEnabled,
							onChange: setMediaRegenerateExistingEnabled,
							disabled: busy,
						})),
						h('div', { key: 'start' }, [
								h('button', {
									className: 'uc-btn uc-btn--primary text-white py-3 font-bold w-full',
									onClick: startMediaOptimizationFromDashboard,
									disabled: busy || mediaBackgroundPaused,
								}, getMediaStartButtonLabel()),
							h('div', { className: (mediaRegenerateExistingEnabled || hasSavedMediaRegenerationJob()) ? 'text-xs text-amber-300 mt-2' : 'text-xs text-zinc-500 mt-2' }, getMediaStartHelpText()),
						]),
						h('div', { key: 'homepage-only' }, h('button', {
							className: 'uc-btn !bg-zinc-800 !text-white !border-white/10 w-full text-white py-3 font-bold',
							onClick: () => optimizeFrontpageImagesOnly(!!mediaRegenerateExistingEnabled), disabled: busy || mediaBackgroundPaused,
						}, __('Optimize frontpage images only', 'ultracache'))),
						h('div', { key: 'rebuild' }, [
							h('button', {
								className: 'uc-btn w-full text-white py-3 font-bold',
								onClick: () => rebuildMediaQueue(false),
								disabled: busy,
							}, busy ? 'Engine Busy' : (getJobControls('media_rebuild').canResume ? 'Resume Scan Media Library & Repair Status' : 'Scan Media Library & Repair Status')),
							h('div', { className: 'text-xs text-zinc-500 mt-2' }, __("Scans the Media Library, adds missing queue rows, and requeues attachments whose required optimized files are missing or older than their source images. Scanning does not convert images or enable automatic optimization.", 'ultracache')),
						]),
						getJobControls('media_rebuild').canRestart ? h('div', { key: 'rebuild-restart' }, [
								h('button', {
									className: 'uc-btn w-full text-white py-3 font-bold',
									onClick: () => rebuildMediaQueue(true),
									disabled: busy,
								}, busy ? 'Engine Busy' : 'Restart Scan Media Library & Repair Status'),
								h('div', { className: 'text-xs text-zinc-500 mt-2' }, __("Starts the rebuild and repair scan from the beginning instead of resuming the saved offset.", 'ultracache')),
							]) : null,
							h('div', { key: 'recount-files' }, [
							h('button', {
								className: 'uc-btn w-full text-white py-3 font-bold',
								onClick: recountOptimizedImageFiles,
								disabled: busy,
							}, busy ? 'Engine Busy' : __("Refresh Optimized File Counts", 'ultracache')),
							h('div', { className: 'text-xs text-zinc-500 mt-2' }, __("Scans uploads/ultracache/images and corrects the AVIF/WebP file counter.", 'ultracache')),
						]),
						h('div', { key: 'retry' }, [
							h('button', {
								className: 'uc-btn w-full text-white py-3 font-bold',
								onClick: retryFailedMediaQueue,
								disabled: busy,
							}, busy ? 'Engine Busy' : 'Retry failed media'),
							h('div', { className: 'text-xs text-zinc-500 mt-2' }, __('Failed media: ', 'ultracache') + formatNumber(mediaQueueFailed)),
						]),
						h('div', { key: 'clear-completed' }, [
							h('button', {
								className: 'uc-btn !bg-zinc-800 !text-white !border-white/10 w-full text-white py-3 font-bold',
								onClick: clearCompletedMediaQueue,
								disabled: busy,
							}, busy ? 'Engine Busy' : 'Clear Completed Queue History'),
							h('div', { className: 'text-xs text-zinc-500 mt-2' }, __("Removes completed queue history only. It does not delete AVIF/WebP files.", 'ultracache')),
						]),
						h('div', { key: 'background-control' }, [
							h('button', {
								className: 'uc-btn w-full text-white py-3 font-bold',
								onClick: () => toggleMediaBackgroundWork(!mediaBackgroundPaused),
								disabled: mediaBackgroundControlBusy,
							}, mediaBackgroundControlBusy
								? 'Updating Media Background State…'
								: (mediaBackgroundPaused ? 'Resume All Media Background Work' : 'Stop All Media Background Work')),
							h('div', { className: mediaBackgroundPaused ? 'text-xs text-amber-300 mt-2' : 'text-xs text-zinc-500 mt-2' }, mediaBackgroundPaused
								? (mediaBackgroundPauseMessage || __("Media generation is stopped. Pending queue rows and existing optimized files are preserved.", 'ultracache'))
								: __("Stops upload, page-generation, cron, immediate-worker, and dashboard media conversion after the current physical file finishes.", 'ultracache')),
						]),
					]),
				]
			),
				h(TabGate, { visible: activeTab === 'media', className: 'uc-diagnostics-spacing uc-media-lcp-diagnostics', style: { gridColumn: '1 / -1' }, key: 'lcp-diagnostics-tab-gate' },
					h(LcpDiagnosticsCard, {
						settings,
						busy,
						onSettingChange: updateSetting,
						onQuery: queryLcpObservations,
						onDetail: queryLcpObservationDetail,
						queryBusy: lcpDiagnosticsQueryBusy,
						onSaveManualSelector: saveLcpObservationManualSelector,
						onAction: runLcpObservationAction,
						busyKey: lcpDiagnosticsBusyKey,
						key: 'lcp-diagnostics-card',
					})
				),
				h('div', { className: 'uc-media-settings-replacement-card', style: { gridColumn: '1 / -1' }, hidden: activeTab !== 'media', key: 'media-settings-library-replacement-wrap' }, [
				SettingsAccordionCard({
					keyName: 'media-settings-library-replacement-box',
					title: __("Media settings & Media Library replacement", 'ultracache'),
					description: __("Upload format, new-upload conversion, and Media Library replacement controls.", 'ultracache'),
					children: [
						h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4', key: 'media-settings-replacement-grid' }, [
							h('div', { className: 'grid grid-cols-1 gap-4', key: 'media-settings-left' }, [
								h(ToggleRow, {
									label: __("Convert new uploads", 'ultracache'),
									description: __("Convert the actual uploaded image file to the selected Upload image format during WordPress upload.", 'ultracache'),
									checked: !!settings.mediaUploadConversionEnabled,
									onChange: (value) => updateSetting('mediaUploadConversionEnabled', value),
									disabled: busy,
									key: 'media-upload-conversion-enabled',
								}),
								h(NumberRow, {
									label: __("Maximum upload image side", 'ultracache'),
									description: __("Maximum width or height for newly converted uploads. Smaller images keep their original dimensions and are only converted to the selected upload format. Changes save when you leave the field or press Enter.", 'ultracache'),
									value: settings.imageUploadMaxSide ?? 1920,
									onChange: (value) => updateSetting('imageUploadMaxSide', value),
									commitOnBlur: true,
									disabled: busy,
									min: 1,
									step: 1,
									key: 'media-upload-max-side',
								}),
								h('div', { className: 'uc-media-upload-format-field', key: 'media-upload-format-wrap' }, h(SelectField, {
									label: __("Upload image format", 'ultracache'),
									description: __("Choose the format used for the actual uploaded attachment file when Convert new uploads is enabled.", 'ultracache'),
									value: ('avif' === settings.mediaUploadFormat) ? 'avif' : 'webp',
									onChange: (value) => updateSetting('mediaUploadFormat', value),
									disabled: busy,
									options: [
										{ value: 'avif', label: (mediaSupport.imagick_avif || mediaSupport.gd_avif) ? __("AVIF Format", 'ultracache') : __("AVIF Format (Self-Test Failed)", 'ultracache') },
										{ value: 'webp', label: __("WebP Format", 'ultracache') },
									],
								})),
								h(ToggleRow, {
									label: __("Ignore color profile preservation", 'ultracache'),
									description: __("Allow conversion without preserving embedded ICC/ICM profiles or AVIF color signaling. Converted colors may differ; Convert new uploads and Media Library Replacement still change attachment files when their workflows run.", 'ultracache'),
									checked: !!settings.mediaIgnoreColorProfilePreservation,
									onChange: (value) => updateSetting('mediaIgnoreColorProfilePreservation', value),
									disabled: busy,
									key: 'media-ignore-color-profile-preservation',
								}),
								h('div', { className: 'uc-media-output-mode-field', key: 'media-output-mode-wrap' }, h(SelectField, {
									label: __("Image Rewrite Format", 'ultracache'),
									description: __("Choose the primary format used for generated variants and frontend rewrites. Older Automatic settings are migrated to WebP.", 'ultracache'),
									value: ('avif' === settings.mediaOutputMode) ? 'avif' : 'webp',
									onChange: (value) => updateSetting('mediaOutputMode', value),
									disabled: busy,
									options: [
										{ value: 'avif', label: (mediaSupport.imagick_avif || mediaSupport.gd_avif) ? __("AVIF Format", 'ultracache') : __("AVIF Format (Self-Test Failed)", 'ultracache') },
										{ value: 'webp', label: __("WebP Format", 'ultracache') },
									],
								})),
								h('div', { className: 'uc-media-fallback-format-field', key: 'media-fallback-format-wrap' }, h(SelectField, {
									label: __("Image Rewrite Fallback Format", 'ultracache'),
									description: ('avif' === settings.mediaOutputMode)
										? __("Choose what UltraCache should use when AVIF is unavailable or not accepted by the browser.", 'ultracache')
										: __("WebP output falls back to the original attachment file.", 'ultracache'),
									value: ('avif' === settings.mediaOutputMode && 'webp' === settings.mediaFallbackFormat) ? 'webp' : 'original',
									onChange: (value) => updateSetting('mediaFallbackFormat', value),
									disabled: busy || 'avif' !== settings.mediaOutputMode,
									options: ('avif' === settings.mediaOutputMode) ? [
										{ value: 'webp', label: __("WebP fallback", 'ultracache') },
										{ value: 'original', label: __("Original file fallback", 'ultracache') },
									] : [
										{ value: 'original', label: __("Original file fallback", 'ultracache') },
									],
								})),
								h('div', { className: 'text-xs text-zinc-500 mt-2', key: 'media-output-mode-description' },
									('avif' === settings.mediaOutputMode)
										? (('webp' === settings.mediaFallbackFormat)
											? __("Generate and prefer AVIF variants, with WebP as the optimized fallback.", 'ultracache')
											: __("Generate and prefer AVIF variants, with the original attachment file as fallback.", 'ultracache'))
										: __("Generate and prefer WebP variants, with the original attachment file as fallback.", 'ultracache')
								),
								h('div', { className: 'uc-media-quality-field', key: 'media-quality-wrap' }, h(SelectField, {
									label: __("Image compression level", 'ultracache'),
									description: __("Choose the shared quality/file-size target used for generated AVIF/WebP variants, converted uploads, and Media Library Replacement files.", 'ultracache'),
									value: settings.mediaQuality || 'compact',
									id: 'ultracache-media-quality-select',
									name: 'ultracache-media-quality-select',
									dataSettingKey: 'mediaQuality',
									onChange: (value) => updateSetting('mediaQuality', value),
									disabled: busy,
									options: [
										{ value: 'original', label: __("Original-like quality — minimal loss, largest files", 'ultracache') },
										{ value: 'high', label: __("High quality — slight loss, smaller files", 'ultracache') },
										{ value: 'balanced', label: __("Balanced — quality and file-size tradeoff", 'ultracache') },
										{ value: 'compact', label: __("Compact — near-original appearance (default)", 'ultracache') },
										{ value: 'smallest', label: __("Small files — slight visible loss", 'ultracache') },
										{ value: 'smaller', label: __("Very small files — stronger compression", 'ultracache') },
										{ value: 'minimum', label: __("Minimum size — strongest compression", 'ultracache') },
									],
								})),
								h('div', { className: 'text-xs text-zinc-500 mt-2', key: 'media-quality-description' },
									('original' === settings.mediaQuality)
										? __("Closest visual match to the source image; expect the largest generated files.", 'ultracache')
										: ('high' === settings.mediaQuality)
											? __("Small visual loss with better file savings than original-like quality.", 'ultracache')
											: ('compact' === (settings.mediaQuality || 'compact'))
												? __("Recommended default: near-original appearance for typical website images, with strong file-size savings. Fine detail may benefit from a higher setting.", 'ultracache')
												: ('smallest' === settings.mediaQuality)
													? __("Small files with slight visible loss; detailed textures may show compression.", 'ultracache')
													: ('smaller' === settings.mediaQuality)
														? __("Stronger compression for very small files; fine details may soften.", 'ultracache')
														: ('minimum' === settings.mediaQuality)
															? __("Strongest compression and the smallest size target; visible detail loss is more likely.", 'ultracache')
															: __("Balanced quality and file-size tradeoff: AVIF 60 and WebP 82.", 'ultracache')
								),
								renderMediaConversionTestControls(),
							]),
							renderMediaLibraryReplacementControls(),
						]),
					],
				}),
			]),
				h(
					Card,
					{
						title: __("Javascript manipulation", 'ultracache'),
						description: __("Control frontend JavaScript defer/delay behavior and the unified delayed JS release timing.", 'ultracache'),
						key: 'frontend-js-request-chains-card',
						hidden: activeTab !== 'javascript',
						className: 'uc-js-main-card',
					},
					[
						h('div', { className: 'py-4', key: 'javascript-strategy' }, [
							h(SelectField, {
								label: __("JavaScript Strategy", 'ultracache'),
								description: __("Choose the base JavaScript mode. This only changes Defer JS and Delay all JS; third-party, local, and LCP delay controls below stay independent.", 'ultracache'),
								value: getJavascriptStrategyValue(settings),
								onChange: (value) => updateJavascriptStrategy(value),
								disabled: busy,
								options: [
									{ value: 'off', label: __('Off', 'ultracache') },
									{ value: 'defer', label: __('Defer', 'ultracache') },
									{ value: 'delay', label: __('Delay', 'ultracache') },
								],
							}),
							h('div', { className: 'text-xs text-zinc-500 mt-2' }, getJavascriptStrategyDescription(getJavascriptStrategyValue(settings))),
						]),



h(ToggleRow, {
									label: __("Delay non-critical/local JS", 'ultracache'),
									description: __("Delay selected same-host enhancement scripts such as popups, sliders, filters, consent extras, marketing helpers, and other local footer scripts unless protected or excluded here.", 'ultracache'),
									checked: settings.delayNonCriticalJsEnabled,
									onChange: (value) => updateSetting('delayNonCriticalJsEnabled', value),
									disabled: busy,
									key: 'defer-stage-three',
								}),
	h(ToggleRow, {
									label: __("Delay third-party JS", 'ultracache'),
									description: __("Delay analytics, pixels, ads, tracking, and marketing scripts according to the unified Delayed JS auto-start controls, keeping them out of the initial PageSpeed/LCP/TBT critical window. Examples: Google Analytics, gtag, GTM, Google Site Kit event providers, Meta Pixel, TikTok Pixel, LinkedIn Insight, Pinterest Tag, Bing UET, Hotjar, Clarity, DoubleClick, Google Ads, Taboola, Outbrain, and Yahoo tracking.", 'ultracache'),
									checked: settings.delaySafeThirdPartyJsEnabled,
									onChange: (value) => updateSetting('delaySafeThirdPartyJsEnabled', value),
									disabled: busy,
									key: 'delay-safe-third-party-js',
								}),
	h(ToggleRow, {
									label: __("Delay known functional third-party JS", 'ultracache'),
									description: __("Delay matched third-party scripts that provide visible functionality, such as cookie banners, captcha, maps, chat widgets, booking widgets, embedded forms, opt-in popups, newsletter widgets, and review widgets. Matching is based on the visible include/exclude patterns below. If a form, map, captcha, checkout, or cookie banner misbehaves, add its script keyword to exclusions.", 'ultracache'),
									checked: !!settings.delayFunctionalThirdPartyJsEnabled,
									onChange: (value) => updateSetting('delayFunctionalThirdPartyJsEnabled', value),
									disabled: busy,
									key: 'delay-functional-third-party-js',
								}),
	h(ToggleRow, {
										label: __("Delay all third-party JS", 'ultracache'),
										description: __("Delays external scripts loaded from third-party domains according to the unified Delayed JS auto-start controls. Defer Instead of Delay and Do Not Defer or Delay are respected; use Do Not Defer or Delay for captcha, payments, consent, login, booking, or critical form scripts that must run immediately.", 'ultracache'),
										checked: !!settings.delayAllThirdPartyJsEnabled,
										onChange: (value) => updateSetting('delayAllThirdPartyJsEnabled', value),
										disabled: busy,
										key: 'delay-all-third-party-js',
									}),

h('div', { className: 'mt-4 pt-4 border-t border-white/5', key: 'delayed-js-auto-start-controls' }, [
										h('div', { className: 'text-sm font-medium text-white' }, renderLabelWithHelp(__('Delayed JS auto-start', 'ultracache'), __("What it does: controls when all delayed JavaScript queues are allowed to run.\n\nWhy it helps: delayed scripts stay out of the first loading rush, then release by visitor interaction or by the fallback timer.\n\nWatch for: Do not autostart JS disables the fallback timer completely. With every event trigger OFF, delayed scripts remain paused until an explicit release.", 'ultracache'))),
										h('div', { className: 'text-xs text-zinc-500 mt-1 mb-3' }, __('Controls when all delayed JavaScript queues are released. Applies to Delay all JS, Delay non-critical/local JS, LCP Boundary Delay, Delay third-party JS, known functional third-party delay, and all third-party delay.', 'ultracache')),
										h(DelayedJsAutostartEventsField, {
											label: __('Event triggers', 'ultracache'),
											description: __('Optional release triggers. With Do not autostart JS selected and every trigger OFF, delayed scripts remain paused until an explicit release.', 'ultracache'),
											settings: settings,
											onChange: (key, value) => updateSetting(key, value),
											disabled: busy,
											key: 'delayed-js-autostart-events-dropdown',
										}),
										h(SelectField, {
											label: __('After the page is ready, autostart JS in', 'ultracache'),
											description: __('The fallback countdown begins once the DOM is ready and the loader is available. This is not a deadline measured from navigation; the minimum-release gate and required script loading can add time.', 'ultracache'),
											value: String(settings.delayedLocalJsAutoStart === 'infinite' ? 'infinite' : (typeof settings.delayedLocalJsAutoStartSeconds !== 'undefined' ? settings.delayedLocalJsAutoStartSeconds : 0.05)),
											onChange: (value) => {
												if (value === 'infinite') {
													queueSettingsPatch({ delayedLocalJsAutoStart: 'infinite' });
													return;
												}
												queueSettingsPatch({ delayedLocalJsAutoStart: 'custom', delayedLocalJsAutoStartSeconds: Number(value) });
											},
											disabled: busy,
											options: [
												{ value: 'infinite', label: __('Do not autostart JS', 'ultracache') },
												{ value: '0.05', label: __('0.05 seconds', 'ultracache') },
												{ value: '0.1', label: __('0.1 seconds', 'ultracache') },
												{ value: '0.5', label: __('0.5 seconds', 'ultracache') },
												{ value: '1', label: __('1 second', 'ultracache') },
												{ value: '2', label: __('2 seconds', 'ultracache') },
												{ value: '3', label: __('3 seconds', 'ultracache') },
												{ value: '4', label: __('4 seconds', 'ultracache') },
												{ value: '5', label: __('5 seconds', 'ultracache') },
											],
											key: 'delayed-js-auto-start-fallback',
										}),
										h(SelectField, {
											label: __('Minimum Delay Release', 'ultracache'),
											description: __('Prevents delayed JavaScript from being released before this time. It does not trigger release by itself; early interaction or Auto Release requests remain pending until the minimum has elapsed.', 'ultracache'),
											value: String(typeof settings.delayedJsMinimumReleaseSeconds !== 'undefined' ? settings.delayedJsMinimumReleaseSeconds : 0),
											onChange: (value) => updateSetting('delayedJsMinimumReleaseSeconds', Number(value)),
											disabled: busy,
											options: [
												{ value: '0', label: __('Disabled', 'ultracache') },
												{ value: '1', label: __('1 second', 'ultracache') },
												{ value: '2', label: __('2 seconds', 'ultracache') },
												{ value: '3', label: __('3 seconds', 'ultracache') },
												{ value: '4', label: __('4 seconds', 'ultracache') },
											],
											key: 'delayed-js-minimum-release',
										}),
									])

					]
				),
activeTab === 'fonts-css' ? h(CriticalCssCard, {settings, busy, onSettingsChange: queueSettingsPatch, waitForSettingsSave: waitForSettingsSaveToSettle, key: 'critical-css'}) : null,
h(
					Card,
					{
						title: __("CSS Delivery", 'ultracache'),
						description: __("Bundle eligible CSS and async low-risk stylesheets without changing media-related controls.", 'ultracache'),
						key: 'css-delivery-lcp-card',
						hidden: activeTab !== 'fonts-css',
						className: 'uc-fonts-css-delivery-card',
					},
					[
                        h(ToggleRow, {
                            label: __('CSS minification', 'ultracache'),
                            description: __('Reduce whitespace in local stylesheet links found in page HTML and generated CSS bundles. Selectors, values, custom properties and license comments are preserved. Original files remain unchanged.', 'ultracache'),
                            checked: !!settings.cssMinificationEnabled,
                            onChange: value => updateSetting('cssMinificationEnabled', value), disabled: busy, key: 'css-minification',
                        }),
                        h(SaveableTextAreaField, {
                            label: __('CSS minification exclusions', 'ultracache'),
                            description: __('One stylesheet URL fragment per line. A bundle containing an excluded source skips this minification pass.', 'ultracache'),
                            value: settings.cssMinificationExcludeList || '',
                            onSave: value => updateSetting('cssMinificationExcludeList', value), disabled: busy || !settings.cssMinificationEnabled, key: 'css-minification-exclusions',
                        }),
                        h(ToggleRow, {
                            label: __('Remove unused static CSS', 'ultracache'),
                            description: __('Remove simple class and ID rules that cannot match a complete static page. Pages with scripts, embedded documents or dynamic fragments keep their full CSS. Responsive, interactive and complex selectors stay unchanged.', 'ultracache'),
                            checked: !!settings.removeUnusedStaticCssEnabled,
                            onChange: value => updateSetting('removeUnusedStaticCssEnabled', value), disabled: busy, key: 'unused-static-css',
                        }),
                        h(SaveableTextAreaField, {
                            label: __('Unused static CSS exclusions', 'ultracache'),
                            description: __('One stylesheet URL fragment per line. Generated bundles keep their full CSS when exclusions are configured.', 'ultracache'),
                            value: settings.removeUnusedStaticCssExcludeList || '',
                            onSave: value => updateSetting('removeUnusedStaticCssExcludeList', value), disabled: busy || !settings.removeUnusedStaticCssEnabled, key: 'unused-static-css-exclusions',
                        }),
						h(ToggleRow, {
							label: __("CSS Bundling", 'ultracache'),
                                description: __("Combine eligible local stylesheet links and inline CSS in their original order. Excluded stylesheets stay in place and separate the bundles. Safe mode is the public default. Aggressive and Full CSS Bundle are experimental and should be enabled only after visual testing.", 'ultracache'),
							checked: settings.homepageCssBundleEnabled,
							onChange: (value) => updateSetting('homepageCssBundleEnabled', value),
							disabled: busy,
							key: 'homepage-css-bundle',
						}),
						h('div', { className: 'uc-css-bundle-scope-field', key: 'css-bundle-scope-wrap' }, h(SelectField, {
							label: __("CSS Bundling Scope", 'ultracache'),
                                description: __("Choose exactly one scope for generated CSS bundles. Homepage only is safest, shared reuses the homepage bundle where possible, and per-page creates separate bundles for cacheable pages.", 'ultracache'),
							value: settings.cssBundleScope || 'homepage',
							onChange: (value) => updateSetting('cssBundleScope', value),
							disabled: busy || !settings.homepageCssBundleEnabled,
							options: [
								{ value: 'homepage', label: __("Homepage only", 'ultracache') },
								{ value: 'shared', label: __("Shared site bundle", 'ultracache') },
								{ value: 'per-page', label: __("Per-page bundles", 'ultracache') },
							],
						})),
	h('div', { className: 'uc-css-bundle-mode-field', key: 'css-bundle-mode-wrap' }, h(SelectField, {
								label: __("CSS Bundle Mode", 'ultracache'),
								description: __("Choose how broadly UltraCache combines eligible local stylesheet links. Safe is recommended for public defaults; Aggressive and Full CSS Bundle are experimental and can increase blocking CSS or break layouts on some themes.", 'ultracache'),
								value: settings.homepageCssBundleMode || 'safe',
								onChange: (value) => updateSetting('homepageCssBundleMode', value),
								disabled: busy || !settings.homepageCssBundleEnabled,
								options: [
									{ value: 'safe', label: __("Safe", 'ultracache') },
									{ value: 'aggressive', label: __("Aggressive", 'ultracache') },
									{ value: 'full', label: __("Full CSS Bundle", 'ultracache') },
								],
							})),

h(ToggleRow, {
							label: __("Consolidate Remaining CSS", 'ultracache'),
							description: __("After the main CSS bundle is placed, combine eligible leftover local stylesheets and inline CSS in their original order. Exclusions stay in place and divide the remaining sources into separate bundles. SR7/Revolution/Swiper/Slick hero CSS remains protected; this targets small leftover plugin/theme CSS calls that still block rendering.", 'ultracache'),
							checked: !!settings.leftoverCssBundleEnabled,
							onChange: (value) => updateSetting('leftoverCssBundleEnabled', value),
							disabled: busy || !settings.homepageCssBundleEnabled,
							key: 'leftover-css-bundle',
						}),
h('div', { className: 'uc-css-bundle-first-visit-field', key: 'css-bundle-first-visit-wrap' }, settings.pageCacheEnabled
	? h('p', { className: 'text-xs text-zinc-400' }, __('CSS bundles for cached public pages are prepared in the background. Run Warmup to prepare them before visitors arrive.', 'ultracache'))
	: h(SelectField, {
							label: __("First Visit CSS Bundle Handling", 'ultracache'),
							description: __("Choose how missing CSS bundles are prepared when page caching is disabled. Async keeps bundle generation out of the first visitor response.", 'ultracache'),
							value: getFirstVisitCssBundleHandling(settings),
							onChange: (value) => queueSettingsPatch(getFirstVisitCssBundlePatch(value)),
							disabled: busy || !settings.homepageCssBundleEnabled,
							options: [
								{ value: 'none', label: __("Do nothing", 'ultracache') },
								{ value: 'on_entry', label: __("Build CSS bundle on entry", 'ultracache') },
								{ value: 'async', label: __("Build CSS bundle async", 'ultracache') },
							],
						})),
h(ToggleRow, {
							label: __("Async external CSS", 'ultracache'),
							description: __("Converts stylesheet links from other domains to non-render-blocking async CSS. Same-site stylesheets continue through the normal CSS optimization/bundling flow.", 'ultracache'),
							checked: !!settings.asyncExternalCssEnabled,
							onChange: (value) => updateSetting('asyncExternalCssEnabled', value),
							disabled: busy,
							key: 'async-external-css',
						}),
 h(ToggleRow, {
							label: __("Async Consent Banner CSS", 'ultracache'),
							description: __("Asynchronously loads recognized consent/banner stylesheets found in the final HTML, respecting CSS exclusions. With no match, adds no helper. Stylesheets inserted later by the consent plugin keep its native timing.", 'ultracache'),
							checked: !!settings.asyncConsentCssAutoEnabled,
							onChange: (value) => updateSetting('asyncConsentCssAutoEnabled', value),
							disabled: busy,
							key: 'async-consent-css-auto',
						}),
					]
				),
			h('div', { className: 'uc-media-settings-replacement-card uc-diagnostics-spacing uc-js-diagnostics-card', style: { gridColumn: '1 / -1' }, hidden: activeTab !== 'javascript', key: 'js-delay-defer-safeguards-diagnostics-wrap' }, [
SettingsAccordionCard({
						keyName: 'js-delay-defer-exclusions-diagnostics-box',
						title: __("JS Defer / Delay Safeguards & Diagnostics", 'ultracache'),
						description: __("Speed-first defer-instead safeguards, compatibility exclusions, third-party delay patterns, and runtime diagnostics.", 'ultracache'),
						children: [
							h(DeferDelayExclusionsField, {
                                onNotice: pushToast,
																		value: settings.deferJsExcludeList || '',
																		onSave: (value) => updateSetting('deferJsExcludeList', value),
																		forceDeferValue: settings.deferJsForceList || '',
																		onForceDeferSave: (value) => updateSetting('deferJsForceList', value),
																		onSaveBoth: (excludeValue, forceValue) => queueSettingsPatch({ deferJsExcludeList: excludeValue, deferJsForceList: forceValue }),
																		delayPatternValue: settings.delaySafeThirdPartyJsPatterns || '',
																		delayPatternEnabled: !!settings.delaySafeThirdPartyJsEnabled,
																		functionalDelayPatternValue: settings.delayFunctionalThirdPartyJsPatterns || '',
																		functionalDelayPatternEnabled: !!settings.delayFunctionalThirdPartyJsEnabled,
																		onSaveLists: (excludeValue, forceValue, delayValue, functionalDelayValue) => queueSettingsPatch({
																			deferJsExcludeList: excludeValue,
																			deferJsForceList: forceValue,
																			delaySafeThirdPartyJsPatterns: delayValue,
																			delayFunctionalThirdPartyJsPatterns: functionalDelayValue,
																		}),
																		onSaveRuntimeSafeguards: (excludeValue, forceValue, delayValue, decision) => queueSettingsPatch({
																								deferJsExcludeList: excludeValue,
																								deferJsForceList: forceValue,
																								delaySafeThirdPartyJsPatterns: delayValue,
																							}, { runtimeJsScanDecision: decision || null }),
																		onPopulateDelayPatterns: () => populateDefaultSettingList('delaySafeThirdPartyJsPatterns', 'third-party delay patterns'),
																		onPopulateFunctionalDelayPatterns: () => populateDefaultSettingList('delayFunctionalThirdPartyJsPatterns', 'known functional third-party delay patterns'),
																		disabled: busy,
																		placeholder: [jqueryPublicPath, wpUtilPublicPath, apiFetchPublicPath].filter(Boolean).join('\n'),
																		forceDeferPlaceholder: 'my-theme-script\n/custom-plugin/assets/app.js',
																		onPopulateDefaults: populateDeferDelayExclusionDefaults,
																		onScan: runJsDelaySafetyScanForUrl,
																		onRuntimeScan: runBrowserRuntimeJsScanForUrl,
                                                        onRuntimeSafeguardsRead: readRuntimeScanSafeguards,
																		onRuntimeWindowPrepare: prepareBrowserRuntimeJsScanWindow,
																						onRuntimeStrategyPrepare: prepareBrowserRuntimeScanStrategySafeguards,
												debugBrowserScannerEnabled: !!settings.openBrowserScannerInNewWindowEnabled,
																		key: 'defer-stages-exclude-list-final',
																	}),

						],
					}),
			]),
			h('div', { className: 'uc-media-settings-replacement-card uc-diagnostics-spacing uc-fonts-css-diagnostics-card', style: { gridColumn: '1 / -1' }, hidden: activeTab !== 'fonts-css', key: 'css-bundle-exclusions-diagnostics-wrap' }, [
SettingsAccordionCard({
						keyName: 'css-bundle-exclusions-diagnostics-box',
						title: __("CSS Bundle Exclusions & Diagnostics", 'ultracache'),
						description: __("CSS bundle, async CSS, and delayed font CSS safeguards plus diagnostics.", 'ultracache'),
						children: [
							h(CssBundleExclusionsDiagnosticsField, {
																		value: settings.homepageCssBundleExcludeList || '',
																		onSave: (value) => updateSetting('homepageCssBundleExcludeList', value),
																		disabled: busy,
																		placeholder: `${joinPublicPath(pluginsPublicPath, 'plugin-name/assets/style.css')}\n${joinPublicPath(themesPublicPaths[0] || '', 'theme-name/assets/critical.css')}`,
																		onPopulateDefaults: populateCssBundleExclusionDefaults,
																		onRunDiagnostics: runCssDiagnosticsForUrl,
																		onDownloadJson: downloadCssDiagnosticsJson,
																		onClearResult: clearCssDiagnosticsResult,
																		profile: performanceProfile,
																		onCopyCssExclusion: copyCssBundleExclusionSuggestion,
																		key: 'homepage-css-bundle-exclude-diagnostics-field',
																	}),
							h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 uc-exclusions-grid', key: 'css-exclusions-grid' }, [
															h(SaveableTextAreaField, {
																											label: __("Async CSS Exclude List", 'ultracache'),
																											description: __("Optional newline-separated handle or original/generated URL fragments. Matching stylesheets stay blocking and separate from asynchronous bundles when Aggressive Async CSS, Async Generated Font-Mix CSS Bundle, or the existing standalone async mode is selected. Critical CSS has its own Keep stylesheets blocking list. Keep styles needed for the initial layout here.", 'ultracache'),
																											value: settings.asyncCssExcludeList || '',
																											onSave: (value) => updateSetting('asyncCssExcludeList', value),
																											disabled: busy,
																											placeholder: '/post-21.css\n/base/elementor.css',
																											saveLabel: 'Save Exclude List',
																											key: 'async-css-exclude-list',
																										}),
															h(SaveableTextAreaField, {
																										label: __("Delay These Fonts / Icon Font", 'ultracache'),
																										description: __("Newline-separated font-family, filename, or URL fragments. Matching @font-face declarations in bundled or standalone CSS are delayed in place; excluded fonts keep their normal loading. Commonly used for icon fonts, but it can match any font you choose to delay.", 'ultracache'),
																										value: settings.delayIconFontsList || '',
																										onSave: (value) => updateSetting('delayIconFontsList', value),
																										disabled: busy,
																										placeholder: __("Scan the front page to detect likely icon font families/files. You can also add manual fragments, one per line.", 'ultracache'),
																										saveLabel: 'Save Delayed Font Patterns',
																										populateLabel: __("Scan Front Page", 'ultracache'),
																										populateBusyLabel: __("Scanning…", 'ultracache'),
																										onPopulate: populateDelayIconFontsDefaults,
																										populateWarning: 'Detected front-page icon font patterns will be appended to your current list.',
																										key: 'delay-icon-fonts-list',
																									}),
															h(SaveableTextAreaField, {
																		label: __("Never async these external CSS URLs / patterns", 'ultracache'),
																		description: __("One URL, domain, filename, or pattern per line. Matching external stylesheets stay render-blocking and are also allowed to continue through the normal CSS flow.", 'ultracache'),
																		value: settings.asyncExternalCssExcludeList || '',
																		onSave: (value) => updateSetting('asyncExternalCssExcludeList', value),
																		disabled: busy,
																		placeholder: 'cdn.example.com\nexternal-library.css\n/css/vendor/',
																		saveLabel: 'Save External CSS Exclusions',
																		key: 'async-external-css-exclude-list',
															}),
															h(SaveableTextAreaField, {
																										label: __("Never Delay These Fonts / Patterns", 'ultracache'),
																										description: __("Newline-separated font-family, filename, or URL fragments that must stay inside the normal CSS flow. Scan the front page to append detected non-icon text/brand fonts, then add manual safeguards if needed.", 'ultracache'),
																										value: settings.delayIconFontsExcludeList || '',
																										onSave: (value) => updateSetting('delayIconFontsExcludeList', value),
																										disabled: busy,
																										placeholder: __("Scan the front page to detect non-icon text/brand font families. You can also add manual fragments, one per line.", 'ultracache'),
																										saveLabel: 'Save Font Exclusions',
																										populateLabel: __("Scan Front Page", 'ultracache'),
																										populateBusyLabel: __("Scanning…", 'ultracache'),
																										onPopulate: populateDelayIconFontExclusionDefaults,
																										populateWarning: 'Detected front-page non-icon fonts will be appended to your current list.',
																										key: 'delay-icon-fonts-exclude-list',
																									}),
														]),
						],
					}),
			]),
h(
					Card,
					{
						title: __("Fonts Optimization", 'ultracache'),
						description: __("Optimize remote Google Fonts, local @font-face display behavior, self-hosted font CSS delivery, and optional delayed icon-font loading.", 'ultracache'),
						key: 'fonts-optimization-card',
						hidden: activeTab !== 'fonts-css',
						className: 'uc-fonts-css-fonts-card',
					},
					[
						h(ToggleRow, {
							label: __("Font Display Optimization", 'ultracache'),
								description: __("Uses font-display: swap for missing, auto or block values in local @font-face declarations, including delayed fonts. Preserves swap, optional and fallback. Appends display=swap to remote Google Fonts requests. Uses the existing Google Fonts Swap setting internally for backward compatibility.", 'ultracache'),
							checked: settings.googleFontsSwapEnabled,
							onChange: (value) => updateSetting('googleFontsSwapEnabled', value),
							disabled: busy,
							key: 'fonts-swap',
						}),
h(ToggleRow, {
							label: __("Local Google Fonts Optimization", 'ultracache'),
							description: __("Opt-in feature. Download Google Fonts CSS and WOFF2 files into the UltraCache cache, rewrite frontend Google Fonts links and Google Fonts @import rules found in loaded same-origin CSS, and keep font-display: swap on localized CSS. This feature makes outbound requests to Google Fonts when building the local cache.", 'ultracache'),
							checked: settings.googleFontsLocalOptimizationEnabled,
							onChange: updateGoogleFontsLocalOptimization,
							disabled: busy,
							key: 'google-fonts-local',
						}),
h('div', { className: 'uc-muted mt-2 text-xs', key: 'google-fonts-cache-status' }, [
							googleFontsStatusText,
							googleFontsLastScanText ? h('div', { className: 'mt-1 text-[11px] text-zinc-500', key: 'google-fonts-last-scan' }, googleFontsLastScanText) : null,
						]),
h(ToggleRow, {
							label: __("Optimize Self-Hosted Font CSS", 'ultracache'),
							description: __("Add missing font-display: swap to local and inline @font-face CSS. Reuse linked WOFF2 sources for the same family and matching weights, retaining language subsets; losslessly compress remaining local TTF fonts to WOFF in the background. Preserve working font URLs when CSS is relocated. Does not automatically preload fonts; use Priority Preloads for explicit selections.", 'ultracache'),
							checked: settings.selfHostedFontCssOptimizationEnabled,
							onChange: (value) => updateSetting('selfHostedFontCssOptimizationEnabled', value),
							disabled: busy,
							key: 'self-hosted-fonts',
						}),
h(ToggleRow, {
							label: __("Bundle Generated Font-Mix CSS", 'ultracache'),
							description: __("Consolidate ordered groups of local font-mix stylesheets processed by UltraCache, including sources that are already optimized. CSS Bundle Exclusions keep their source positions. Delivery is blocking unless an async CSS option is enabled.", 'ultracache'),
							checked: !!settings.fontMixCssBundleEnabled,
							onChange: (value) => queueSettingsPatch({ fontMixCssBundleEnabled: value, fontMixCssBundleAsyncEnabled: value ? !!settings.fontMixCssBundleAsyncEnabled : false }),
							disabled: busy,
							tooltip: __("What it does: combines ordered groups of font-mix CSS processed by UltraCache, including already optimized sources and intervening inline rules. CSS Bundle Exclusions keep their source positions between bundles.\n\nWhy it helps: fewer stylesheet requests.\n\nDelivery: blocking by default. Aggressive Async CSS or Async Generated Font-Mix CSS Bundle can select asynchronous loading. Critical CSS can deliver its extracted remainder asynchronously.", 'ultracache'),
							key: 'font-mix-css-bundle',
						}),
h(ToggleRow, {
							label: __("Delay icon fonts", 'ultracache'),
							description: __("Defers font loading for entries matching the visible pattern list while keeping the surrounding CSS rules in place. This does not make the whole stylesheet asynchronous. Use the scanner to append detected icon-font patterns, then save the visible list.", 'ultracache'),
							checked: !!settings.delayIconFontsEnabled,
							onChange: updateDelayIconFonts,
							disabled: busy,
							key: 'delay-icon-fonts',
						}),
					]
				),
h(
					Card,
					{
						title: __("WooCommerce", 'ultracache'),
						description: __("Control WooCommerce cache safety, request timing, and optional asset cleanup.", 'ultracache'),
						key: 'asset-cleanup-section-card',
						hidden: activeTab !== 'javascript',
						className: 'uc-js-woo-card',
					},
					[
						h(ToggleRow, {
							label: __("Exclude WooCommerce endpoints from cache", 'ultracache'),
								description: __("Add route exclusions for cart, checkout, account and order pages. WooCommerce's own no-cache rules, private sessions and cart-changing actions still bypass cache when off.", 'ultracache'),
							checked: settings.woocommerceSafeModeEnabled,
							onChange: (value) => updateSetting('woocommerceSafeModeEnabled', value),
							disabled: busy,
							hideDescription: true,
							key: 'woo-safe',
						}),
						h(ToggleRow, {
							label: __("WooCommerce JS Compatibility", 'ultracache'),
							description: __("Protects variable-product variation and swatch interaction runtimes from Delay on variable product pages, preloads the core variation dependencies when their final URLs are known, and enables UltraCache's delegated pre-submit variation guard. This is an explicit WooCommerce integration switch; when disabled, those scripts follow the normal visible JavaScript policy.", 'ultracache'),
							checked: !!settings.woocommerceVariableProductCompatibilityEnabled,
							onChange: (value) => updateSetting('woocommerceVariableProductCompatibilityEnabled', value),
							disabled: busy,
							hideDescription: true,
							key: 'woo-js-compatibility',
						}),
						h(SelectField, {
							label: __("Cart fragments behavior", 'ultracache'),
							description: __("Off leaves WooCommerce unchanged. Delay request postpones cart-fragment requests; Suppress empty-cart execution stops them on anonymous empty-cart cacheable pages. Cart, checkout, account, logged-in, and active cart/session-cookie contexts keep normal WooCommerce behavior.", 'ultracache'),
							value: getWooCommerceCartFragmentsBehaviorValue(settings),
							onChange: (value) => queueSettingsPatch(getWooCommerceCartFragmentsBehaviorPatch(value)),
							disabled: busy || (settings.fragmentDeliveryModes || {})['woocommerce-mini-cart'] === 'ajax',
							hideDescription: true,
							options: [
								{ value: 'off', label: __("Off", 'ultracache') },
								{ value: 'delay', label: __("Delay request", 'ultracache') },
								{ value: 'suppress-empty', label: __("Suppress empty-cart execution", 'ultracache') },
							],
							key: 'woocommerce-cart-fragments-behavior',
						}),
						h(SelectField, {
							label: __("WooCommerce release timer", 'ultracache'),
							description: __("Use Delayed JS auto-start to mirror the JavaScript release timer and selected event triggers, or choose a WooCommerce-specific fallback timer.", 'ultracache'),
							value: settings.woocommerceCartFragmentsDelayTiming || 'delayed-js',
							onChange: (value) => updateSetting('woocommerceCartFragmentsDelayTiming', value),
							disabled: busy || !settings.woocommerceCartFragmentsDelayEnabled,
							hideDescription: true,
							options: [
								{ value: 'delayed-js', label: __("Use Delayed JS auto-start", 'ultracache') },
								{ value: '0.5', label: __("0.5 seconds", 'ultracache') },
								{ value: '1', label: __("1 second", 'ultracache') },
								{ value: '2', label: __("2 seconds", 'ultracache') },
								{ value: '3', label: __("3 seconds", 'ultracache') },
								{ value: '5', label: __("5 seconds", 'ultracache') },
							],
							key: 'woocommerce-cart-fragments-delay-timing',
						}),
						h('div', { className: 'mt-3 pt-3 border-t border-white/5', key: 'woocommerce-asset-cleanup-divider' }),
h(ToggleRow, { label: __("Clean WooCommerce product/gallery assets outside product pages", 'ultracache'), description: __("Removes unused zoom, flexslider, PhotoSwipe, variation, and single-product assets outside rendered product content. Retained scripts and styles keep their declared WordPress dependencies.", 'ultracache'), checked: settings.assetCleanupWooProductAssetsEnabled, onChange: (value) => updateSetting('assetCleanupWooProductAssetsEnabled', value), disabled: busy, hideDescription: true, key: 'asset-cleanup-woo-product-assets' }),
h(ToggleRow, { label: __("Clean product filter assets when no filter is detected", 'ultracache'), description: __("Removes WOOF/filter scripts and styles when UltraCache cannot detect filter markup in the generated HTML.", 'ultracache'), checked: settings.assetCleanupProductFilterAssetsEnabled, onChange: (value) => updateSetting('assetCleanupProductFilterAssetsEnabled', value), disabled: busy, hideDescription: true, key: 'asset-cleanup-product-filter-assets' }),
h(ToggleRow, { label: __("Clean WooCommerce Blocks CSS when no Woo blocks are detected", 'ultracache'), description: __("Removes unused wc-blocks.css. Keeps styles for rendered WooCommerce blocks and active block-based notice containers, including notices inserted by cart or coupon Ajax actions. Classic cart, checkout, or account page identity alone does not retain Blocks CSS.", 'ultracache'), checked: settings.assetCleanupWooBlocksCssEnabled, onChange: (value) => updateSetting('assetCleanupWooBlocksCssEnabled', value), disabled: busy, hideDescription: true, key: 'asset-cleanup-woo-blocks-css' })
					]
				),
			]),



			SettingsAccordionCard({ keyName: 'page-optimization-progress-box', hidden: activeTab !== 'advanced', defaultOpen: false,
				title: __('Page optimization progress', 'ultracache'),
				children: activeTab === 'advanced' ? h(PageOptimizationProgress, { key: 'page-optimization-progress' }) : null,
			}),

				SettingsAccordionCard({
					keyName: 'advanced-frontend-javascript-manipulation',
					hidden: activeTab !== 'advanced',
					title: __("Advanced Frontend Javascript manipulation", 'ultracache'),
					description: h('span', { className: 'uc-advanced-warning' }, __("Warning these settings may hurt your performance", 'ultracache')),
					children: [
						h(ToggleRow, {
							label: __("First-party parallel execution", 'ultracache'),
							description: __("In Defer mode, independent same-origin scripts can run asynchronously; WordPress dependencies and inline companions keep ordered Defer. In Delay mode, independent same-origin groups can run in parallel while preserving declared dependencies. Explicit exclusions still apply.", 'ultracache'),
							checked: !!settings.firstPartyJsParallelExecutionEnabled,
							onChange: (value) => updateSetting('firstPartyJsParallelExecutionEnabled', value),
							disabled: busy,
							key: 'first-party-js-parallel-execution',
						}),
						h(ToggleRow, {
							label: __("Third-party parallel execution", 'ultracache'),
							description: __("Applies parallel execution to eligible third-party frontend JavaScript in Defer and Delay modes.", 'ultracache'),
							checked: !!settings.thirdPartyJsParallelExecutionEnabled,
							onChange: (value) => updateSetting('thirdPartyJsParallelExecutionEnabled', value),
							disabled: busy,
							key: 'third-party-js-parallel-execution',
						}),
						h(ToggleRow, {
							label: __("LCP Boundary Delay", 'ultracache'),
							description: __("Uses the LCP image detected by LCP Image Priority as a visual boundary. Eligible local scripts printed after that image in the HTML are delayed through the UltraCache delayed loader.", 'ultracache'),
							checked: !!settings.lcpBoundaryDeferEnabled,
							onChange: (value) => updateSetting('lcpBoundaryDeferEnabled', value),
							disabled: busy || !settings.lcpImagePriorityEnabled,
							key: 'lcp-boundary-defer',
						}),
						h(ToggleRow, {
							label: __("Elementor Compatibility", 'ultracache'),
							description: __("Analyzes the rendered Elementor widgets and the installed Elementor, Elementor Pro, and addon handler sources, then keeps only interaction-critical widget runtimes and their declared dependencies out of UltraCache Delay and parallel execution. The knowledge map is version-aware and adapts per page instead of applying a blanket Elementor exclusion.", 'ultracache'),
							checked: !!settings.protectElementorCompatibilityEnabled,
							onChange: (value) => updateSetting('protectElementorCompatibilityEnabled', value),
							disabled: busy,
							key: 'protect-elementor-compatibility',
						}),
						h(ToggleRow, {
							label: __("Protect WPBakery animations", 'ultracache'),
							description: __("Keeps lifecycle-critical WPBakery/Visual Composer frontend JavaScript out of UltraCache Delay queues while still allowing normal defer optimization, protecting animations, carousels, legacy sliders, tabs, accordions, and isotope grids from broken one-shot initialization. Stabilizes the initial layout of horizontal single-slide auto-height image carousels before their native initialization.", 'ultracache'),
							checked: !!settings.protectWpBakeryAnimationsEnabled,
							onChange: (value) => updateSetting('protectWpBakeryAnimationsEnabled', value),
							disabled: busy,
							key: 'protect-wpbakery-animations',
						}),
						h(ToggleRow, {
							label: __("Debug Browser Scanner", 'ultracache'),
							description: __("Diagnostic debug mode. Shows the same isolated anonymous 1280×900 Browser Runtime Scan frame, scaled to fit when it opens, so you can inspect the live page and DevTools. It also enables the temporary Runtime Scan Comparison diagnostics. When disabled, Runtime Scan uses the same credentialless frame hidden from view and comparison diagnostics stay off.", 'ultracache'),
							checked: !!settings.openBrowserScannerInNewWindowEnabled,
							onChange: (value) => updateSetting('openBrowserScannerInNewWindowEnabled', value),
							disabled: busy,
							key: 'debug-browser-scanner',
						}),
					],
				}),

				SettingsAccordionCard({
					keyName: 'advanced-css-delivery',
					hidden: activeTab !== 'advanced',
					title: __("Advanced CSS Delivery", 'ultracache'),
					description: h('span', { className: 'uc-advanced-warning' }, __("Warning these settings may hurt your performance", 'ultracache')),
					children: [
						h(ToggleRow, {
							label: __("Inline CSS Bundling", 'ultracache'),
							description: __("Inline each generated page CSS bundle at its original source position in the document head. This is user-controlled and can greatly increase cached HTML size when the generated bundle is large; STORE profiler now shows final HTML size, inline CSS bytes, and fallback counts.", 'ultracache'),
							checked: settings.homepageCssBundleInlineEnabled,
							onChange: (value) => updateSetting('homepageCssBundleInlineEnabled', value),
							disabled: busy || !settings.homepageCssBundleEnabled,
							key: 'homepage-css-bundle-inline',
						}),
						h(ToggleRow, {
							label: __("Aggressive Async CSS", 'ultracache'),
							description: __("Optional advanced mode. Rewrite almost all remaining local stylesheet links, including late footer output, to non-blocking print+onload loading with a noscript fallback. Use the exclude list for styles that must stay blocking.", 'ultracache'),
							checked: settings.aggressiveAsyncCssEnabled,
							onChange: (value) => updateSetting('aggressiveAsyncCssEnabled', value),
							disabled: busy,
							key: 'aggressive-async-css',
						}),
					],
				}),

				SettingsAccordionCard({
					keyName: 'advanced-fonts-optimisation',
					hidden: activeTab !== 'advanced',
					title: __("Advanced Fonts Optimisation", 'ultracache'),
					description: h('span', { className: 'uc-advanced-warning' }, __("Warning these settings may hurt your performance", 'ultracache')),
					children: [
						h(ToggleRow, {
							label: __("Async Generated Font-Mix CSS Bundle", 'ultracache'),
							description: __("Load the consolidated bundle-font-mix stylesheet with non-blocking print+onload delivery. Individual css-font-mix source files are not async-loaded by this option.", 'ultracache'),
							checked: !!settings.fontMixCssBundleAsyncEnabled,
							onChange: (value) => updateSetting('fontMixCssBundleAsyncEnabled', value),
							disabled: busy || !settings.fontMixCssBundleEnabled,
							tooltip: __("What it does: async-loads only the single consolidated bundle-font-mix stylesheet.\n\nWhy it helps: a large font-mix bundle can leave the render-blocking path, so the page can paint sooner.\n\nWatch for: text or icons may appear with fallback styling first and settle later. Check the first viewport, product cards, menus, headers, and decorative fonts.", 'ultracache'),
							key: 'font-mix-css-bundle-async',
						}),
						h(ToggleRow, {
							label: __("Advanced Runtime Font CSS Rewrite", 'ultracache'),
							description: __("Advanced opt-in / experimental. Prepares late-added local font CSS for subsequent links. Already loaded stylesheets and widget CSSOM edits are preserved. Updating fonts in a first unknown cross-origin local stylesheet depends on browser support; Firefox keeps their original display value until a prepared stylesheet is used. Keep off unless a site specifically needs runtime font-link rewriting.", 'ultracache'),
							checked: settings.selfHostedFontRuntimeRewriteEnabled,
							onChange: (value) => updateSetting('selfHostedFontRuntimeRewriteEnabled', value),
							disabled: busy,
							key: 'self-hosted-fonts-runtime-rewrite',
						}),
					],
				}),

				SettingsAccordionCard({
						keyName: 'advanced-settings-box',
						hidden: activeTab !== 'advanced',
						title: __("Advanced settings", 'ultracache'),
						description: __("General advanced controls kept separate from exclusion lists.", 'ultracache'),
						children: [
							h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 uc-exclusions-grid', key: 'advanced-settings-grid' }, [
								h(ToggleRow, {
									label: __('Separate server-cookie delivery', 'ultracache'),
									description: __('Off by default. Plugins create cookies through their normal responses and browser requests. Enable only for extra server initialization explicitly selected in Cookie Decisions or declared by an application integration. This does not enable public HTML caching or change its cookie rules.', 'ultracache'),
									checked: !!settings.independentCookieDeliveryEnabled,
									onChange: (value) => updateSetting('independentCookieDeliveryEnabled', value),
									disabled: busy,
									key: 'independent-cookie-delivery',
								}),
								h(ToggleRow, {
									label: __("Cache public HTML with unused PHP sessions", 'ultracache'),
									description: __("Opt in to per-page investigation of unnecessary native PHP sessions. Public HTML requires source, session lifecycle, independent-render and privacy evidence, followed by a current session-state check before each session HIT. Turning this off stops investigation and use of existing approvals. Personal sessions and application privacy rules keep their normal behavior.", 'ultracache'),
									checked: !!settings.unusedPhpSessionCacheEnabled,
									onChange: (value) => updateSetting('unusedPhpSessionCacheEnabled', value),
									disabled: busy,
									key: 'unused-php-session-cache',
								}),
															h(ToggleRow, {
																					label: __("Real Cookie Banner Compatibility", 'ultracache'),
																					description: __("Keeps Real Cookie Banner controller, blocker, vendor chunks, and TCF bootstrap on their native lifecycle. Visible JavaScript lists take priority for controller scripts. Runtime Scan clears only its isolated real_cookie_banner* consent state before each measured lifecycle, and RCB configuration/revision changes invalidate UltraCache. Complete inert RCB templates and coherent consent-owned WordPress families keep provider release timing after permission. Unrelated executable scripts still follow your visible JavaScript policy.", 'ultracache'),
																					checked: !!settings.realCookieBannerCompatibilityEnabled,
																					onChange: (value) => updateSetting('realCookieBannerCompatibilityEnabled', value),
																					disabled: busy,
																					key: 'real-cookie-banner-compatibility',
																				}),
															h(ToggleRow, {
																					label: __("Complianz Compatibility", 'ultracache'),
																					description: __("Keeps Complianz cookie-banner, TCF, router, and postscribe infrastructure on its native lifecycle. Visible JavaScript lists take priority for controller scripts. Scripts copied from Complianz inert templates after current category/service permission keep the CMP release timing without a second UltraCache delay. Unrelated dynamic scripts follow your visible JavaScript policy. Runtime Scan clears only isolated Complianz consent state, and real Complianz settings/banner changes invalidate UltraCache. Async Consent Banner CSS remains an independent setting.", 'ultracache'),
																					checked: !!settings.complianzCompatibilityEnabled,
																					onChange: (value) => updateSetting('complianzCompatibilityEnabled', value),
																					disabled: busy,
																					key: 'complianz-compatibility',
																				}),
													h(ToggleRow, {
																							label: __("Lazy MailerLite nonce refresh", 'ultracache'),
																							description: 'Keeps the rendered MailerLite form startup and its validation data Native before page load, including when Defer or Delay is selected. Reuses a cached nonce on load and refreshes it on first form interaction or before submit.',
																							checked: !!settings.lazyMailerliteNonceEnabled,
																							onChange: (value) => updateSetting('lazyMailerliteNonceEnabled', value),
																							disabled: busy,
																							key: 'lazy-mailerlite-nonce-refresh',
																						}),
															h(ToggleRow, {
																							label: __("Main Thread Relief", 'ultracache'),
																								description: __("Give each delayed script its own browser idle opportunity and yield between releases. In background tabs, yield through browser tasks so loading can continue. Independent parallel downloads can still overlap.", 'ultracache'),
																							checked: settings.mainThreadReliefEnabled,
																							onChange: (value) => updateSetting('mainThreadReliefEnabled', value),
																							disabled: busy,
																							key: 'main-thread-relief',
																						}),
															h(ToggleRow, {
																							label: __("Critical Request Chain Relief", 'ultracache'),
																							description: __("Preload discovered SR7 slider fetch requests. Manual Priority Preloads and the JavaScript/CSS file selections work independently.", 'ultracache'),
																							checked: settings.criticalRequestChainReliefEnabled,
																							onChange: (value) => updateSetting('criticalRequestChainReliefEnabled', value),
																							disabled: busy,
																							key: 'critical-request-chain-relief',
																						}),
															h(ToggleRow, {
																										label: __("Fix sliders / hero sections", 'ultracache'),
																										description: __("When Revolution Slider, SR7, Swiper, Slick, or similar hero/slider markup is detected, UltraCache protects slider/runtime assets, skips risky structural rewrites, and keeps SR7 first-slide LCP priority on the lifecycle-safe path when LCP Image Priority is enabled. SR7 stylesheet preloads remain fetch hints; the slider still applies its CSS in its native order.", 'ultracache'),
																										checked: !!settings.sliderSafeModeEnabled,
																										onChange: (value) => updateSliderSafeModeSetting(value),
																										disabled: busy,
																										key: 'slider-safe-mode',
																									}),
															h(ToggleRow, {
																										label: __("Enable Debug", 'ultracache'),
																										description: __("Enable diagnostics for UltraCache runtimes, frontend error reporting, timing/counters, and Varnish/LiteSpeed operation metrics. Only UltraCache-managed frontend failures are collected. Also allows source headers when X-UltraCache-Debug: 1 is sent. Server task failures remain recorded when OFF.", 'ultracache'),
																										checked: !!settings.debugHeadersEnabled,
																										onChange: (value) => updateSetting('debugHeadersEnabled', value),
																										disabled: busy,
																										key: 'enable-debug-headers',
																									}),
															h(SaveableTextAreaField, {
																											label: __("Additional URLs for Google Fonts scanning", 'ultracache'),
																											description: 'Optional local site URLs, one per line. When Local Google Fonts Optimization is enabled, UltraCache scans the homepage plus these URLs from admin/save or manual rebuild, downloads Google Fonts CSS/WOFF2 into the UltraCache uploads/google-fonts folder, and never builds them on live frontend requests.',
																											value: settings.googleFontsAdditionalScanUrls || '',
																											onSave: saveGoogleFontsAdditionalScanUrls,
																											disabled: busy || !settings.googleFontsLocalOptimizationEnabled,
																											placeholder: '/shop/\n/category/books/\n/product/example-book/',
																											saveLabel: 'Save Google Fonts URLs',
																											populateLabel: __("Rebuild Google Fonts Cache", 'ultracache'),
																											populateBusyLabel: __("Rebuilding…", 'ultracache'),
																											populateWarning: 'This will rebuild the local Google Fonts cache from the homepage and the URLs listed here. Existing Google Fonts cache files will be replaced. Flush All Cache will not delete this font cache.',
																											onPopulate: rebuildGoogleFontsCacheFromSettings,
																											key: 'google-fonts-additional-scan-urls',
																										}),
														]),
						],
					}),
			SettingsAccordionCard({
						keyName: 'general-exclusions-box',
						hidden: activeTab !== 'advanced',
						title: __("General Exclusions", 'ultracache'),
						description: __("General cache, iframe and asset-cleanup exclusions, plus manual LCP hints.", 'ultracache'),
						children: [
					h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 uc-exclusions-grid', key: 'iframe-exclusions-grid' }, [
						h(SaveableTextAreaField, {
							id: 'uc-iframe-url-exclusions',
							label: __('Iframe URL Exclusions', 'ultracache'),
							description: __('One case-insensitive iframe source URL fragment per line. Matching embeds keep their original loading. Empty means no source URL exclusions; providers and URL keywords are not added automatically.', 'ultracache'),
							value: settings.lazyLoadThirdPartyIframeExcludeList || '',
							onSave: (value) => updateSetting('lazyLoadThirdPartyIframeExcludeList', value),
							disabled: busy,
							saveLabel: 'Save Iframe URL Exclusions',
							key: 'iframe-url-exclusions',
						}),
						h(SaveableTextAreaField, {
							id: 'uc-iframe-page-exclusions',
							label: __('Iframe Page Exclusions', 'ultracache'),
							description: __('One case-insensitive page URL or path fragment per line. Matching pages keep all iframe loading unchanged. Empty means no page exclusions; checkout, account and authentication paths are not added automatically.', 'ultracache'),
							value: settings.lazyLoadThirdPartyIframePageExcludeList || '',
							onSave: (value) => updateSetting('lazyLoadThirdPartyIframePageExcludeList', value),
							disabled: busy,
							saveLabel: 'Save Iframe Page Exclusions',
							key: 'iframe-page-exclusions',
						}),
					]),

							h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 uc-exclusions-grid', key: 'general-exclusions-grid' }, [
															h(SaveableTextAreaField, {
																											label: __("Exclude Paths From Caching", 'ultracache'),
																											description: __("One path per line. This is the visible/editable cache path safeguard list. Reset restores defaults; Populate re-adds recommended defaults without resetting all settings.", 'ultracache'),
																											value: settings.cacheExceptionPaths || '',
																											onSave: (value) => updateSetting('cacheExceptionPaths', value),
																											disabled: busy,
																											placeholder: '/cart/\n/checkout/\n/my-account/',
																											saveLabel: 'Save Excluded Paths',
																											populateLabel: __("Populate Defaults", 'ultracache'),
																											populateWarning: 'Your current excluded paths will be replaced with the recommended defaults.',
																											onPopulate: () => populateDefaultSettingList('cacheExceptionPaths', 'excluded paths'),
																											key: 'exclude-paths-from-caching',
																										}),


															h(SaveableTextAreaField, {
																											label: __("Asset Cleanup Exclusions", 'ultracache'),
																					description: __("One handle, URL, or HTML fragment per line. An asset handle/source match keeps that asset, its inline family and declared dependencies. A matching page URL or an HTML/code marker that does not identify an asset skips cleanup for that page.", 'ultracache'),
																											value: settings.assetCleanupExcludeList || '',
																											onSave: (value) => updateSetting('assetCleanupExcludeList', value),
																											disabled: busy,
																											placeholder: 'elementor\nrevslider\nfibosearch\ncart\ncheckout',
																											saveLabel: 'Save Asset Exclusions',
																											populateLabel: __("Populate Defaults", 'ultracache'),
																											populateWarning: 'Your current Asset Cleanup exclusions will be replaced with the recommended defaults.',
																											onPopulate: () => populateDefaultSettingList('assetCleanupExcludeList', 'Asset Cleanup exclusions'),
																											key: 'asset-cleanup-exclude-list',
																										}),
														]),
						],
					}),
			SettingsAccordionCard({
						keyName: 'general-inclusions-box',
						hidden: activeTab !== 'advanced',
						title: __("General Inclusions", 'ultracache'),
						description: __("Manual LCP targets, priority preloads, and specific JavaScript/CSS loading selections.", 'ultracache'),
						children: [
							h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 uc-inclusions-grid', key: 'general-inclusions-grid' }, [
								h(SaveableTextAreaField, {
									label: __("Manual LCP selector", 'ultracache'),
									description: __("Optional newline-separated CSS selectors, plain IDs, or image URL/fragments for the main above-the-fold hero/LCP target. CSS entries scope LCP discovery to that block; image entries become manual LCP preload targets.", 'ultracache'),
									value: settings.manualLcpHeroSelector || '',
									onSave: (value) => updateSetting('manualLcpHeroSelector', value),
									disabled: busy || !settings.lcpImagePriorityEnabled,
									placeholder: `#main-hero\n.hero-slider\n${joinPublicPath(uploadsPublicPath, 'hero.webp')}\nhero-home.jpg`,
									saveLabel: 'Save Manual LCP Selector',
									key: 'manual-lcp-hero-selector',
								}),
								h(SaveableTextAreaField, {
									label: __("Priority Preloads", 'ultracache'),
									description: __("Optional newline-separated priority resources for early discovery. Prefix each line with image, style, script, font, or fetch. Use fetch for dynamic frontend requests, slider JSON/assets, or request chains that are not discovered early in the initial HTML. Image entries receive fetchpriority=high.", 'ultracache'),
									value: settings.criticalResourcePreloadList || '',
									onSave: (value) => updateSetting('criticalResourcePreloadList', value),
									disabled: busy,
									placeholder: `image ${joinPublicPath(uploadsPublicPath, 'hero.webp')}\nstyle ${joinPublicPath(generatedAssetsPublicPath, 'css-bundles/bundle.css')}\nfont ${joinPublicPath(uploadsPublicPath, 'fonts/manrope.woff2')}\nfetch /sliders/1?srengine=7`,
									saveLabel: 'Save Priority Preloads',
									key: 'critical-resource-preload-list',
								}),
								h(SaveableTextAreaField, {
									label: __('Delay Specific Scripts', 'ultracache'),
									description: __('One same-host script handle or URL fragment per line. Matching scripts use the normal Delay runtime and release timer, independently of the automatic local-script selection. Existing JavaScript exclusions, dependencies and compatibility controls apply. Empty means no manual selection.', 'ultracache'),
									value: settings.delayJsIncludeList || '', onSave: value => updateSetting('delayJsIncludeList', value),
									disabled: busy, saveLabel: 'Save Script Delay List', key: 'delay-js-include-list',
								}),
								h(SaveableTextAreaField, {
									label: __('Async Specific Stylesheets', 'ultracache'),
									description: __('One stylesheet handle or URL fragment per line. Matching files use the normal async CSS loader, preserving authored media, callbacks and noscript fallback. Local and external Async CSS exclusions still apply. Empty means no manual selection.', 'ultracache'),
									value: settings.asyncCssIncludeList || '', onSave: value => updateSetting('asyncCssIncludeList', value),
									disabled: busy, saveLabel: 'Save Async Stylesheet List', key: 'async-css-include-list',
								}),

							]),
						],
					}),
			h(
				Card,
				{
					title: __("Multilingual Status", 'ultracache'),
					description: __("Provider-neutral multilingual runtime and public URL topology detected by UltraCache.", 'ultracache'),
					key: 'multilingual-status-card',
					hidden: activeTab !== 'multilingual',
					className: 'uc-multilingual-card',
				},
				[
					h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-3', key: 'multilingual-status-summary' }, [
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'provider' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __('Provider', 'ultracache')),
							h('div', { className: 'text-sm font-bold text-white mt-1' }, multilingualProviderLabel),
						]),
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'status' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __('Status', 'ultracache')),
							h('div', { className: 'text-sm font-bold text-white mt-1' }, multilingualStatusLabel),
						]),
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'default-language' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __('Default language', 'ultracache')),
							h('div', { className: 'text-sm font-bold text-white mt-1' }, String(multilingualStatus.defaultLanguage || '—')),
						]),
						h('div', { className: 'rounded-xl bg-white/5 px-4 py-3', key: 'url-mode' }, [
							h('div', { className: 'text-[10px] uppercase tracking-widest text-zinc-500' }, __('URL mode', 'ultracache')),
							h('div', { className: 'text-sm font-bold text-white mt-1' }, multilingualModeLabel),
						]),
					]),
					multilingualStatusReason
						? h('div', { className: 'mt-4 rounded-xl bg-white/5 px-4 py-3 text-xs text-zinc-400', key: 'multilingual-status-reason' }, multilingualStatusReason)
						: null,
					multilingualLanguages.length > 0
						? h('div', { className: 'mt-5', key: 'multilingual-language-list' }, [
							h('div', { className: 'text-xs uppercase tracking-widest text-zinc-500 mb-2' }, __('Published languages', 'ultracache')),
							h('div', { className: 'space-y-2' }, multilingualLanguages.map((language) => {
								const code = String(language && language.code || '');
								const name = String(language && language.name || code || __('Language', 'ultracache'));
								const home = String(language && language.home || '');
								const summary = language && language.warmSummary && typeof language.warmSummary === 'object' ? language.warmSummary : {};
								const summaryProfile = String(summary.profile || 'custom');
								const summaryProfileLabel = ({ full: __('Full', 'ultracache'), essential: __('Essential', 'ultracache'), on_demand: __('On demand', 'ultracache'), custom: __('Custom', 'ultracache') }[summaryProfile] || summaryProfile);
								const operationSummary = Number(summary.enabledOperationCount || 0) + '/' + Number(summary.operationCount || 8) + ' ' + __('warm operations', 'ultracache');
								const sourceSummary = summary.useGlobalFullSiteSources ? __('Global full-site sources', 'ultracache') : __('Custom full-site sources', 'ultracache');
								return h('div', { className: 'rounded-xl bg-white/5 px-4 py-3 flex flex-col gap-2 md:flex-row md:items-center md:justify-between', key: code || home }, [
									h('div', { className: 'min-w-0', key: 'language' }, [
										h('div', { className: 'text-sm font-bold text-white' }, name + (code ? ' — ' + code : '') + (language && language.isDefault ? ' · ' + __('Default', 'ultracache') : '')),
										h('div', { className: 'text-xs text-zinc-500 break-all mt-1' }, home || '—'),
									]),
									multilingualStatus.ready
										? h('div', { className: 'text-xs text-zinc-400 md:text-right', key: 'policy-summary' }, [
											h('div', { className: 'font-semibold text-zinc-300' }, summaryProfileLabel + ' · ' + operationSummary),
											h('div', { className: 'mt-1' }, sourceSummary),
										])
										: null,
								]);
							})),
						])
						: h('div', { className: 'mt-5 text-sm text-zinc-500', key: 'multilingual-no-languages' }, __('No published multilingual language routes are currently available.', 'ultracache')),
				]
			),
			h(
				Card,
				{
					title: __("Multilingual Warming", 'ultracache'),
					description: __("Controls whether proactive Warm Cache operations include translated language variants. Cache invalidation and normal visitor-driven cache creation are not disabled by this setting.", 'ultracache'),
					key: 'multilingual-warming-card',
					hidden: activeTab !== 'multilingual',
					className: 'uc-multilingual-card',
				},
				[
					h(ToggleRow, {
						label: __("Also warm translation pages", 'ultracache'),
						description: __("Master multilingual warm-up switch. When enabled, the per-language policy below decides which translated languages participate. When disabled, non-default languages are excluded from proactive Warm Cache operations. Cache invalidation is unaffected.", 'ultracache'),
						checked: !!settings.alsoWarmTranslationPagesEnabled,
						onChange: (value) => updateSetting('alsoWarmTranslationPagesEnabled', value),
						disabled: warmBusy || !multilingualStatus.active || !multilingualStatus.ready,
						key: 'also-warm-translation-pages',
					}),
					!multilingualStatus.active
						? h('div', { className: 'mt-3 text-xs text-zinc-500', key: 'multilingual-warming-inactive' }, __('This control becomes available when UltraCache positively detects a supported multilingual provider.', 'ultracache'))
						: null,
					multilingualStatus.active && multilingualStatus.ready && sortedMultilingualLanguages.length > 0
						? h('div', { className: 'mt-5 space-y-3', key: 'multilingual-language-policies' }, sortedMultilingualLanguages.map((language) => {
							const code = String(language && language.code || '');
							const name = String(language && language.name || code || __('Language', 'ultracache'));
							const home = String(language && language.home || '');
							const policy = getEffectiveMultilingualLanguagePolicy(language);
							const profile = ['full', 'essential', 'on_demand', 'custom'].indexOf(String(policy.profile || 'custom')) !== -1
								? String(policy.profile || 'custom')
								: 'custom';
							return h('details', { className: 'uc-multilingual-warm-profile rounded-xl bg-white/[0.03] overflow-hidden', open: !!(language && language.isDefault), key: 'warm-policy-' + code }, [
								h('summary', { className: 'cursor-pointer list-none px-4 py-3 flex flex-col gap-1 md:flex-row md:items-center md:justify-between' }, [
									h('div', { className: 'min-w-0' }, [
										h('div', { className: 'text-sm font-bold text-white' }, name + (code ? ' — ' + code : '') + (language && language.isDefault ? ' · ' + __('Default', 'ultracache') : '')),
										h('div', { className: 'text-xs text-zinc-500 break-all mt-1' }, home || '—'),
									]),
									h('div', { className: 'w-full md:w-auto flex items-center justify-between md:justify-end gap-3', key: 'profile-summary' }, [
										h('div', { className: 'text-xs uppercase tracking-widest text-zinc-400' }, __('Warm profile', 'ultracache') + ': ' + ({ full: __('Full', 'ultracache'), essential: __('Essential', 'ultracache'), on_demand: __('On demand', 'ultracache'), custom: __('Custom', 'ultracache') }[profile] || profile)),
										h('span', { className: 'uc-accordion__chevron shrink-0', 'aria-hidden': 'true' }, '▸'),
									]),
								]),
								h('div', { className: 'px-4 py-4 space-y-4' }, [
									h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4 items-start' }, [
										h('div', {}, [
											h('div', { className: 'text-sm font-medium text-white' }, __('Warm profile', 'ultracache')),
											h('div', { className: 'text-xs text-zinc-500 mt-1' }, __('Selecting a preset writes the switches. Editing any switch changes the profile to Custom.', 'ultracache')),
										]),
										h(CustomSelect, {
											value: profile,
											disabled: warmBusy,
											onChange: (value) => applyMultilingualWarmProfile(language, value),
											options: [
												{ value: 'full', label: __('Full', 'ultracache') },
												{ value: 'essential', label: __('Essential', 'ultracache') },
												{ value: 'on_demand', label: __('On demand', 'ultracache') },
												{ value: 'custom', label: __('Custom', 'ultracache') },
											],
										}),
									]),
									h('div', { className: 'text-xs uppercase tracking-widest text-zinc-500 pt-1' }, __('Manual Warm', 'ultracache')),
									h(ToggleRow, {
										label: __('Warm Homepage', 'ultracache'),
										description: __('Include this language when Warm Up Homepage is run.', 'ultracache'),
										checked: !!policy.warmHomepage,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmHomepage', value),
										disabled: warmBusy,
										key: code + '-warm-homepage',
									}),
									h(ToggleRow, {
										label: __('Warm Configured Menu', 'ultracache'),
										description: __('Include this language when Warm Up Configured Menu is run.', 'ultracache'),
										checked: !!policy.warmMenu,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmMenu', value),
										disabled: warmBusy,
										key: code + '-warm-menu',
									}),
									h(ToggleRow, {
										label: __('Warm Full Site', 'ultracache'),
										description: __('Include this language when Warm Up Full Site is run.', 'ultracache'),
										checked: !!policy.warmFullSite,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmFullSite', value),
										disabled: warmBusy,
										key: code + '-warm-full-site',
									}),
									h('div', { className: 'text-xs uppercase tracking-widest text-zinc-500 pt-1' }, __('Automatic Warm', 'ultracache')),
									h(ToggleRow, {
										label: __('Scheduled / Cron warm', 'ultracache'),
										description: __('Include this language in scheduled/background full-site warm plans.', 'ultracache'),
										checked: !!policy.warmScheduled,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmScheduled', value),
										disabled: warmBusy,
										key: code + '-warm-scheduled',
									}),
									h(ToggleRow, {
										label: __('Warm after Flush All Cache', 'ultracache'),
										description: __('Include this language when the global Warm full site after Flush All Cache trigger starts a background warm plan.', 'ultracache'),
										checked: !!policy.warmAfterFlushAll,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmAfterFlushAll', value),
										disabled: warmBusy,
										key: code + '-warm-after-flush',
									}),
									h(ToggleRow, {
										label: __('Warm after Scheduled Cleanup', 'ultracache'),
										description: __('Include this language when the global warm-after-cleanup trigger starts a background warm plan.', 'ultracache'),
										checked: !!policy.warmAfterCleanup,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmAfterCleanup', value),
										disabled: warmBusy,
										key: code + '-warm-after-cleanup',
									}),
									h(ToggleRow, {
										label: __('Warm after content changes for this language', 'ultracache'),
										description: __('Allow this language in the global Warm after content changes mode and selected Full-site warm-up sources.', 'ultracache'),
										checked: !!policy.warmAffectedSave,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmAffectedSave', value),
										disabled: warmBusy,
										key: code + '-warm-affected-save',
									}),
									h('div', { className: 'text-xs uppercase tracking-widest text-zinc-500 pt-1' }, __('Assets', 'ultracache')),
									h(ToggleRow, {
										label: __('Warm CSS bundles', 'ultracache'),
										description: __('Allow CSS bundle stages for this language when the global Also warm CSS bundles setting and CSS Bundling are enabled.', 'ultracache'),
										checked: !!policy.warmCssBundles,
										onChange: (value) => updateMultilingualWarmSwitch(language, 'warmCssBundles', value),
										disabled: warmBusy,
										key: code + '-warm-css-bundles',
									}),
									h('div', { className: 'text-xs uppercase tracking-widest text-zinc-500 pt-1' }, __('Full-site sources', 'ultracache')),
									h(ToggleRow, {
										label: __('Use global full-site sources', 'ultracache'),
										description: __('When enabled, this language follows the Full-site warm-up sources selected in Warm Cache. Disable it to choose sources specifically for this language.', 'ultracache'),
										checked: !!policy.useGlobalFullSiteSources,
										onChange: (value) => updateMultilingualFullSiteSourceMode(language, value),
										disabled: warmBusy,
										key: code + '-use-global-full-site-sources',
									}),
									!policy.useGlobalFullSiteSources
										? h('div', { className: 'space-y-2 pl-1', key: code + '-custom-full-site-sources' }, getFullSiteSourceOptions().map((option) => {
											const source = String(option.value || '');
											const selected = Array.isArray(policy.fullSiteSources) && policy.fullSiteSources.indexOf(source) !== -1;
											return h(ToggleRow, {
												label: String(option.label || source),
												description: __('Include this source when discovering full-site URLs for this language.', 'ultracache'),
												checked: selected,
												onChange: (value) => updateMultilingualFullSiteSource(language, source, value),
												disabled: warmBusy,
												key: code + '-full-site-source-' + source,
											});
										}))
										: null,
								]),
							]);
						}))
						: null,
				]
			),

			h(
				Card,
				{
					title: __("Warm Policy Diagnostics", 'ultracache'),
					description: __("Read-only effective include/exclude view from the same multilingual policy engine used by Warm Cache.", 'ultracache'),
					key: 'multilingual-warm-diagnostics-card',
					hidden: activeTab !== 'multilingual',
					className: 'uc-multilingual-card',
				},
				[
					h('div', { className: 'rounded-xl bg-white/5 px-4 py-3 text-xs text-zinc-400 mb-4', key: 'warm-diagnostics-master' }, __('Master multilingual warm-up', 'ultracache') + ': ' + (multilingualWarmDiagnostics.masterEnabled ? __('Enabled', 'ultracache') : __('Disabled', 'ultracache'))),
					multilingualStatus.active && multilingualStatus.ready
						? h('div', { className: 'space-y-2', key: 'warm-diagnostic-operations' }, Object.keys(multilingualWarmOperationLabels).map((operation) => {
							const diagnostic = multilingualWarmDiagnosticOperations[operation] && typeof multilingualWarmDiagnosticOperations[operation] === 'object' ? multilingualWarmDiagnosticOperations[operation] : { included: [], excluded: [] };
							const included = Array.isArray(diagnostic.included) ? diagnostic.included : [];
							const excluded = Array.isArray(diagnostic.excluded) ? diagnostic.excluded : [];
							return h('div', { className: 'rounded-xl bg-white/[0.03] px-4 py-3', key: 'warm-diag-' + operation }, [
								h('div', { className: 'text-sm font-bold text-white' }, multilingualWarmOperationLabels[operation]),
								h('div', { className: 'text-xs text-zinc-400 mt-2' }, __('Included', 'ultracache') + ': ' + (included.length ? included.join(', ') : __('None', 'ultracache'))),
								h('div', { className: 'text-xs text-zinc-500 mt-1' }, __('Excluded', 'ultracache') + ': ' + (excluded.length ? excluded.join(', ') : __('None', 'ultracache'))),
							]);
						}))
						: h('div', { className: 'text-sm text-zinc-500', key: 'warm-diagnostics-unavailable' }, __('Operation diagnostics become available when one supported multilingual provider has a ready public topology.', 'ultracache')),
				]
			),

			!wizardServiceSetupVisible ? h(TabGate, { visible: activeTab === 'server', className: 'uc-server-section uc-server-section--object-cache', key: 'redis-tab-gate' }, h(RedisCard, { form: redisForm, diagnostics, stats, objectEntriesSummary: getObjectEntriesHint(stats), measuringObjectCache: !!asyncActions.object_cache_full_count, onMeasureObjectCache: runFullObjectCount, busy: hasDashboardWorkInProgress(), canManageInfrastructure, objectCacheEnabled: settings.objectCacheEnabled, onObjectCacheEnabledChange: (value) => updateSetting('objectCacheEnabled', value), onFieldChange: updateRedisField, onSave: saveRedisSettings, onTest: testObjectCacheBackend, onFlush: flushObjectCache, onRemoveConflictingDropins: removeConflictingCacheDropins, onRecheckConflicts: recheckCacheConflicts, key: 'redis-card' })) : null,

			h(
				Card,
				{
					title: __("Automation & Scheduling", 'ultracache'),
					description: __("Scheduled cache cleanup, background warmup queue, and stale cache timing controls.", 'ultracache'),
					key: 'automation-scheduling-reworked',
					hidden: activeTab !== 'automation',
				},
				[
					h('div', { className: classNames('uc-inline-diagnostic', automationWorkerAttention ? 'is-disabled' : ''), key: 'automation-worker-status' }, [
						h('div', { className: 'uc-inline-diagnostic-row' }, [
							h('span', { className: 'uc-inline-diagnostic-label' }, __('AUTOMATION WORKER', 'ultracache')),
							h('span', { className: 'uc-inline-diagnostic-state' }, automationWorkerLabel),
						]),
						h('div', { className: 'uc-inline-diagnostic-copy' }, String(automationWorker.message || __('No automation work is waiting.', 'ultracache'))),
						h('div', { className: 'uc-inline-diagnostic-copy' }, automationWorkerQueueText),
						automationWorkerActivityParts.length > 0
							? h('div', { className: 'uc-inline-diagnostic-copy break-words' }, automationWorkerActivityParts.join(' · '))
							: null,
						automationWorkerFullSiteText
							? h('div', { className: 'uc-inline-diagnostic-copy' }, automationWorkerFullSiteText)
							: null,
						automationWorkerPausedSessionText
							? h('div', { className: 'uc-inline-diagnostic-copy text-amber-300' }, automationWorkerPausedSessionText)
							: null,
						automationWorkerNextText
							? h('div', { className: 'uc-inline-diagnostic-copy' }, automationWorkerNextText)
							: null,
					]),
					h(ToggleRow, {
							label: __("Purge after WordPress core updates", 'ultracache'),
							description: __("Clear page cache and generated frontend assets after a successful WordPress version update. Object cache and optimized images are not cleared.", 'ultracache'),
							checked: !!settings.purgeAfterCoreUpdatesEnabled,
							onChange: (value) => updateSetting('purgeAfterCoreUpdatesEnabled', value),
							disabled: busy,
							key: 'purge-after-core-updates',
						}),
						h(ToggleRow, {
							label: __("Purge after active plugin updates", 'ultracache'),
							description: __("Clear page cache and generated frontend assets once after successful updates that include an active or network-active plugin. Inactive plugin updates are ignored.", 'ultracache'),
							checked: !!settings.purgeAfterPluginUpdatesEnabled,
							onChange: (value) => updateSetting('purgeAfterPluginUpdatesEnabled', value),
							disabled: busy,
							key: 'purge-after-plugin-updates',
						}),
						h(ToggleRow, {
							label: __("Purge after active theme updates", 'ultracache'),
							description: __("Clear page cache and generated frontend assets once after successful updates to the active child theme or its active parent theme. Inactive theme updates are ignored.", 'ultracache'),
							checked: !!settings.purgeAfterThemeUpdatesEnabled,
							onChange: (value) => updateSetting('purgeAfterThemeUpdatesEnabled', value),
							disabled: busy,
							key: 'purge-after-theme-updates',
						}),
h(ToggleRow, {
                        label: __('Purge affected pages after save', 'ultracache'),
                        description: __('Automatically purge affected public HTML pages after real content changes. Includes the saved URL and related home, listing and archive URLs from the existing relationship rules. Changes are batched approximately every five minutes.', 'ultracache'),
                        checked: !!settings.purgeAfterSaveEnabled,
                        onChange: (value) => updateSetting('purgeAfterSaveEnabled', value),
                        disabled: busy,
                        key: 'purge-after-content-save',
                    }),
                    h(SelectField, {
                        label: __('Warm after content changes', 'ultracache'),
                        description: __('Automatically warm only sources selected in Full-site warm-up sources. Changes are grouped into five-minute batches.', 'ultracache'),
                        value: settings.warmAfterSave || 'off',
                        onChange: (value) => updateSetting('warmAfterSave', value),
                        options: [
                            { value: 'off', label: __('Off', 'ultracache') },
                            { value: 'saved', label: __('Warm saved page only', 'ultracache') },
                            { value: 'related', label: __('Warm saved page and related pages', 'ultracache') },
                        ],
                        disabled: busy,
                        key: 'warm-after-content-save',
                    }),
                    settings.warmAfterSave === 'related'
                        ? h('p', { className: 'uc-field-description text-amber-300', key: 'related-warm-processing-warning' },
                            __('Caution: rebuilding related pages can significantly increase processing on stores and large websites.', 'ultracache'))
                        : null,
                    h('div', { className: 'grid grid-cols-1 md:grid-cols-2 gap-4' }, [
						h(ToggleRow, {
							label: __("Scheduled Cache Cleanup", 'ultracache'),
							description: __("Run an automatic full cache purge using the interval below. An active manual warm-up delays cleanup; pending cleanup is retried automatically.", 'ultracache'),
							checked: settings.cacheCleanupEnabled,
							onChange: (value) => updateSetting('cacheCleanupEnabled', value),
							disabled: busy,
							key: 'cleanup',
						}),
						h(ToggleRow, {
							label: __("Stale While Revalidate", 'ultracache'),
							description: __("Serve stale HTML only within the max stale window while UltraCache refreshes it in the background.", 'ultracache'),
							checked: settings.staleWhileRevalidateEnabled,
							onChange: (value) => updateSetting('staleWhileRevalidateEnabled', value),
							disabled: busy,
							key: 'swr-toggle',
						}),
						h(ToggleRow, {
							label: __("Warm full site after Scheduled Cleanup", 'ultracache'),
							description: __("Start the background full-site warm-up after the scheduled cleanup purge completes.", 'ultracache'),
							checked: settings.cronWarmStartAfterCleanup,
							onChange: (value) => updateSetting('cronWarmStartAfterCleanup', value),
							disabled: busy || !settings.cacheCleanupEnabled,
							key: 'cleanup-warm',
						}),
						h(ToggleRow, {
							label: __("Warm full site after Flush All Cache", 'ultracache'),
							description: __("Start the background full-site warm-up after Flush All Cache completes.", 'ultracache'),
							checked: !!settings.cronWarmStartAfterManualPurge,
							onChange: (value) => updateSetting('cronWarmStartAfterManualPurge', value),
							disabled: busy,
							key: 'manual-purge-warm',
						}),
						h(NumberRow, {
							label: __("Cleanup interval (hours)", 'ultracache'),
							description: __("Use 24 for daily, 168 for weekly, or any custom number of hours.", 'ultracache'),
							value: advancedForm.cacheCleanupIntervalHours,
							onChange: (value) => updateAdvancedField('cacheCleanupIntervalHours', value),
							disabled: busy,
							min: 1,
							key: 'cleanup-hours',
						}),
						h(NumberRow, {
							label: __("Background warm pages per minute", 'ultracache'),
							description: __("How many HTML URLs the shared background automation worker may process per minute. This rate applies to scheduled full-site warm-up and targeted work from updates, imports, LCP refreshes, media discovery, and external-cache refill. Lower values are gentler on the server. Set 0 to pause background page processing.", 'ultracache'),
							value: advancedForm.cronWarmPagesPerMinute,
							onChange: (value) => updateAdvancedField('cronWarmPagesPerMinute', value),
							disabled: busy,
							min: 0,
							key: 'warm-limit',
						}),
						h(NumberRow, {
							label: __("Scheduled / Cron warm limit", 'ultracache'),
							description: getScheduledWarmLimitSummary(advancedForm, settings),
							value: advancedForm.scheduledWarmLimit,
							onChange: (value) => updateAdvancedField('scheduledWarmLimit', value),
							disabled: busy,
							min: 1,
							key: 'scheduled-warm-limit',
						}),
						h(NumberRow, {
							label: __("Fresh TTL (minutes)", 'ultracache'),
							description: __("How long cached HTML remains fresh. When Varnish is enabled, this value is also used as the Varnish HTML TTL. Default: 1440 minutes (24 hours).", 'ultracache'),
							value: advancedForm.cacheFreshTtlMinutes,
							onChange: (value) => updateAdvancedField('cacheFreshTtlMinutes', value),
							disabled: busy,
							min: 1,
							max: 525600,
							key: 'fresh-ttl',
						}),
						h(NumberRow, {
							label: __("Max stale window (minutes)", 'ultracache'),
							description: __("Maximum total age at which expired HTML may still be served while UltraCache refreshes it. Stale serving starts after Fresh TTL expires. A value at or below Fresh TTL adds no stale-serving time and is kept as entered. Default: 2880 minutes (48 hours).", 'ultracache'),
							value: advancedForm.cacheMaxStaleMinutes,
							onChange: (value) => updateAdvancedField('cacheMaxStaleMinutes', value),
							disabled: busy || !settings.staleWhileRevalidateEnabled,
							min: 1,
							max: 525600,
							key: 'max-stale',
						}),
						h(SelectField, {
							label: __("Old CSS retention", 'ultracache'),
							description: __("Automatic follows the HTML cache lifetime, including enabled stale serving and shared-cache windows. The clock starts when a bundle is retired, not when it was created. Storage diagnostics show the effective duration. Choose Custom for an external HTML cache with a different lifetime.", 'ultracache'),
							value: advancedForm.cssBundleCleanupGraceMode || 'automatic',
							onChange: (value) => updateAdvancedField('cssBundleCleanupGraceMode', value),
							options: [
								{ value: 'automatic', label: __("Automatic — use HTML cache lifetime", 'ultracache') },
								{ value: 'custom', label: __("Custom duration", 'ultracache') },
							],
							disabled: busy,
							key: 'css-cleanup-grace-mode',
						}),
						(advancedForm.cssBundleCleanupGraceMode === 'custom') ? h(NumberRow, {
							label: __("Custom old CSS retention (hours)", 'ultracache'),
							description: __("How long retired CSS files remain available to older HTML, in whole hours. Zero adds no custom grace. Already-retired files keep their recorded expiry; cached HTML references remain protected.", 'ultracache'),
							value: advancedForm.cssBundleCleanupGraceHours,
							onChange: (value) => updateAdvancedField('cssBundleCleanupGraceHours', value),
							disabled: busy,
							min: 0,
							step: 1,
							key: 'css-cleanup-grace-hours',
						}) : null,
						h(NumberRow, {
							label: __("CSS bundle cleanup delete limit", 'ultracache'),
							description: __("Maximum orphan-like CSS bundle files to delete per cleanup run. Zero keeps retired CSS files without deleting them. Larger values process more files in one run. Default: 60.", 'ultracache'),
							value: advancedForm.cssBundleCleanupDeleteLimit,
							onChange: (value) => updateAdvancedField('cssBundleCleanupDeleteLimit', value),
							disabled: busy,
							min: 0,
							step: 1,
							key: 'css-cleanup-delete-limit',
						}),
					]),
					h('div', { className: 'mt-4 flex justify-end' }, [
						h(Button, { onClick: saveAdvancedSettings, disabled: busy, variant: 'primary' }, busy ? 'Working…' : 'Save Automation & Scheduling'),
					]),
				]
			),

			showVarnishCard && !wizardServiceSetupVisible ? h(TabGate, { visible: activeTab === 'server', className: 'uc-server-section uc-server-section--varnish', key: 'varnish-tab-gate' }, h(VarnishCard, { form: varnishForm, savedSettings: settings, diagnostics, busy: false, canManageInfrastructure, onEnabledChange: updateVarnishEnabled, onFieldChange: updateVarnishField, onSave: saveVarnishSettings, onDetect: runVarnishDiscovery, onTest: runVarnishTest, onMeasurePerformance: runVarnishPerformanceSnapshot, onFlushAll: runVarnishFlushAll, onFlushEntireHost: runVarnishFlushEntireHost, onRemoveConflictingDropins: removeConflictingCacheDropins, onRecheckConflicts: recheckCacheConflicts, key: 'varnish-card' })) : null,
			showLiteSpeedCard && !wizardServiceSetupVisible ? h(TabGate, { visible: activeTab === 'server', className: 'uc-server-section uc-server-section--litespeed', key: 'litespeed-tab-gate' }, h(LiteSpeedCard, { layer: liteSpeedLayer, diagnostics, settings, busy, onSettingChange: updateSetting, onRedetect: redetectExternalCaches, onFlush: flushLiteSpeed, key: 'litespeed-cache-card' })) : null,
			h('div', { className: 'uc-info-grid uc-server-section uc-server-section--php-caches', hidden: activeTab !== 'server', key: 'php-cache-cards' }, [
			h(OPcacheCard, { stats, busy: false, onFlush: flushOpcache, key: 'opcache-card' }),
			h(APCuCard, { stats, settings, busy: false, onFlush: flushApcu, onToggleScheduledCleanup: (value) => updateSetting('apcuFlushOnScheduledCleanup', value), key: 'apcu-card' }),
			]),
			h(TabGate, { visible: activeTab === 'server', className: 'uc-server-section uc-server-section--external-flush', key: 'external-cache-flush-tab-gate' }, h(ExternalCacheFlushSettingsCard, { stats, diagnostics, settings, busy: false, canManageInfrastructure, onRedetect: redetectExternalCaches, onToggle: (key, value) => updateSetting(key, value), key: 'external-cache-flush-settings' })),

				h('div', { className: 'uc-info-grid uc-advanced-diagnostics-grid', hidden: activeTab !== 'advanced', key: 'info-cards' }, [
					h(TabGate, { visible: activeTab === 'advanced', key: 'activity-summary-tab-gate' }, h(ActivitySummaryCard, { stats, cssBundleDiagnostics, open: activitySummaryOpen, onToggle: function() { setActivitySummaryOpen(function(current) { return !current; }); }, key: 'activity-summary' })),
					h(TabGate, { visible: activeTab === 'advanced', key: 'diagnostics-tab-gate' }, h(DiagnosticsCard, { diagnostics, stats, open: diagnosticsOpen, onToggle: function() { setDiagnosticsOpen(function(current) { return !current; }); }, busy, onRefreshStorageDiagnostics: refreshStorageDiagnostics, key: 'diagnostics' })),
				]),
				h(TabGate, { visible: activeTab === 'advanced', key: 'performance-profiler-tab-gate' },
					h(PerformanceProfilerCard, {
						profile: performanceProfile,
						busy: !!(asyncActions.performance_profile_compact || asyncActions.performance_profile_verbose || asyncActions.performance_profile_callback),
						onRun: runPerformanceProfile,
						onDownload: downloadPerformanceProfileJson,
						onClear: clearPerformanceProfile,
						onCopyCssExclusion: copyCssBundleExclusionSuggestion,
						key: 'performance-profiler-card'
					})
				),
				h(TabGate, { visible: activeTab === 'advanced', className: 'uc-diagnostics-spacing', key: 'advanced-diagnostics-tab-gate' }, h(AdvancedDiagnosticsCard, { diagnostics, stats, busy, onRefreshStorageDiagnostics: refreshStorageDiagnostics, key: 'advanced-diagnostics-card' })),

			h(
				Card,
				{
					title: __("Cache Decision Tester", 'ultracache'),
					description: __("Inspect how UltraCache evaluates a frontend URL without using your current admin session cookies.", 'ultracache'),
					key: 'inspector',
					hidden: activeTab !== 'advanced',
				},
				[
					h(TextField, {
						label: __("URL or path", 'ultracache'),
						description: __("Paste a full local URL or just a path like /checkout/ or /product/widget/?add-to-cart=12.", 'ultracache'),
						value: inspectUrl,
						onChange: setInspectUrl,
						disabled: inspectBusy,
						placeholder: "/sample-page/?utm_source=test",
						onKeyDown: (event) => {
							if ('Enter' === event.key) {
								event.preventDefault();
								inspectCacheDecision();
						}
						},
					}),
					h('div', { className: 'mt-4 flex flex-wrap gap-3 items-center' }, [
						h(Button, { onClick: inspectCacheDecision, disabled: inspectBusy || !String(inspectUrl || '').trim(), variant: 'primary' }, inspectBusy ? 'Inspecting…' : 'Inspect URL'),
						inspectResult
							? h(StatusPill, {
								ok: !!inspectResult.cacheable,
								text: inspectResult.eligibilityState || (inspectResult.cacheable ? 'CACHEABLE' : 'BYPASS'),
							})
							: null,
					]),
					inspectResult
						? h('div', { className: 'mt-5 grid grid-cols-1 md:grid-cols-2 gap-6' }, [
							h('div', { className: 'space-y-0' }, [
								h(DetailRow, { label: __("Reason", 'ultracache'), value: inspectResult.reasonLabel || inspectResult.reason }),
								h(DetailRow, { label: __("Normalized URL", 'ultracache'), value: inspectResult.normalizedUrl || inspectResult.url, mono: true }),
								h(DetailRow, { label: __("Normalized path", 'ultracache'), value: inspectResult.normalizedPath || inspectResult.path, mono: true }),
								h(DetailRow, { label: __("Query string", 'ultracache'), value: inspectResult.query || '—', mono: true }),
								h(DetailRow, { label: __("Matched excluded path rule", 'ultracache'), value: inspectResult.matchedExcludedPathRule, mono: true }),
								h(DetailRow, { label: __("Matched excluded query arg", 'ultracache'), value: inspectResult.matchedExcludedQueryArg, mono: true }),
								h(DetailRow, { label: __("Non-allowlisted query arg", 'ultracache'), value: inspectResult.matchedNonAllowlistedQueryArg, mono: true }),
								h(DetailRow, { label: __("Matched WooCommerce rule", 'ultracache'), value: inspectResult.matchedWooRule ? ((inspectResult.matchedWooRuleType || 'rule') + ': ' + inspectResult.matchedWooRule) : '', mono: true }),
								h(DetailRow, { label: __("Query arg keys", 'ultracache'), value: Array.isArray(inspectResult.queryArgKeys) && inspectResult.queryArgKeys.length ? inspectResult.queryArgKeys.join(', ') : '' }),
								h(DetailRow, { label: __("Notes", 'ultracache'), value: inspectResult.simulationNote }),
							]),
							h('div', { className: 'space-y-0' }, [
								h(DetailRow, { label: __("Local URL", 'ultracache'), value: inspectResult.local ? 'Yes' : 'No' }),
								h(DetailRow, { label: __("Page cache enabled", 'ultracache'), value: inspectResult.pageCacheEnabled ? 'Yes' : 'No' }),
								h(DetailRow, { label: __("WooCommerce safe mode", 'ultracache'), value: inspectResult.wooSafeModeEnabled ? 'Yes' : 'No' }),
								h(DetailRow, { label: __("Cache query strings", 'ultracache'), value: inspectResult.cacheQueryStrings ? 'Yes' : 'No' }),
								inspectResult.cacheable && inspectResult.cachePaths
									? h('div', { className: 'pt-2' }, [
										h('div', { className: 'text-[11px] tracking-widest text-zinc-500 mb-2' }, __("Expected cache files", 'ultracache')),
										h(DetailRow, { label: __("Original HTML", 'ultracache'), value: inspectResult.cachePaths.orig, mono: true }),
										h(DetailRow, { label: __("WebP HTML", 'ultracache'), value: inspectResult.cachePaths.webp, mono: true }),
										h(DetailRow, { label: __("AVIF HTML", 'ultracache'), value: inspectResult.cachePaths.avif, mono: true }),
									])
									: null,
							]),
						])
						: h('div', { className: 'mt-4 text-xs text-zinc-500' }, __("Enter a local URL or path to see the exact cache decision and matching bypass rule.", 'ultracache')),
				]
			),

			h(Card, {
				title: __('Dashboard task history', 'ultracache'),
				description: __('Finished task records remain available until you clear them here. Removes completed and failed dashboard task records; keeps unfinished tasks and results used by the current Setup Wizard. Caches, settings, scan reports and Dashboard messages are preserved.', 'ultracache'),
				key: 'task-history', hidden: activeTab !== 'advanced',
			}, h(Button, { onClick: clearFinishedTaskHistory, disabled: taskHistoryBusy, variant: 'light' }, taskHistoryBusy ? __('Clearing…', 'ultracache') : __('Clear finished task history', 'ultracache'))),

			h(
				Card,
				{
					title: __("Export / Import Settings", 'ultracache'),
					description: __("Download a JSON backup of UltraCache dashboard settings or restore them on another site.", 'ultracache'),
					key: 'export-import',
					hidden: activeTab !== 'advanced',
				},
				[
					h('input', {
						type: 'file',
						accept: 'application/json,.json',
						ref: importFileInputRef,
						onChange: importSettingsFile,
						style: { display: 'none' },
						key: 'file-input',
					}),
					h('div', { className: 'space-y-3', key: 'copy' }, [
						h('div', { className: 'text-sm text-white' }, __("Export creates a portable JSON file from the current dashboard settings, including the uninstall cleanup policy. Redis passwords and Varnish CLI keys are excluded.", 'ultracache')),
						h('div', { className: 'text-xs text-zinc-500' }, __("Import applies supported dashboard options, including the uninstall cleanup policy, and keeps credentials on this site. Generated cache files, drop-ins, connection status, and runtime state are rebuilt by the existing save flow.", 'ultracache')),
					]),
					h('div', { className: 'mt-4 grid grid-cols-1 md:grid-cols-2 gap-4 items-start', key: 'uninstall-policy' }, [
						h('div', { key: 'label' }, [
							h('div', { className: 'text-sm text-white' }, __("Delete / uninstall cleanup policy", 'ultracache')),
							h('div', { className: 'text-xs text-zinc-500 mt-1' }, getUninstallCleanupPolicyDescription((settings || {}).uninstallCleanupPolicy)),
							h('div', { className: 'text-xs text-amber-200/80 mt-2' }, __("Generated images under uploads/ultracache/images are never deleted automatically.", 'ultracache')),
						]),
						h(CustomSelect, {
							key: 'select',
							className: 'md:max-w-sm w-full md:ml-auto',
							value: normalizeUninstallCleanupPolicy((settings || {}).uninstallCleanupPolicy),
							disabled: busy,
							onChange: (nextValue) => updateSetting('uninstallCleanupPolicy', normalizeUninstallCleanupPolicy(nextValue)),
							options: [
								{ value: 'plugin_only', label: __("Only delete/deactivate plugin", 'ultracache') },
								{ value: 'keep_settings', label: __("Keep plugin settings", 'ultracache') },
								{ value: 'keep_settings_tables', label: __("Keep plugin settings and tables", 'ultracache') },
								{ value: 'delete_everything', label: __("Delete everything", 'ultracache') },
							],
						}),
					]),
					h('div', { className: 'mt-4 flex gap-3 flex-wrap' }, [
						h(Button, { onClick: exportSettingsFile, disabled: busy, variant: 'primary' }, busy ? 'Working…' : 'Export Settings'),
						h(Button, { onClick: openImportSettingsDialog, disabled: busy, variant: 'light' }, busy ? 'Working…' : 'Import Settings'),
					h(Button, { onClick: resetSettingsToDefaults, disabled: busy, variant: 'light' }, busy ? 'Working…' : 'Reset Settings'),
					h(Button, { onClick: deleteAllPluginDataAndDeactivate, disabled: busy, variant: 'danger' }, busy ? 'Working…' : 'Delete all plugin data and deactivate plugin'),
					]),
					h('div', { className: 'mt-4 text-xs text-zinc-500', key: 'hint' }, __("Recommended flow: export from the known-good site, then import into the target site and review Diagnostics once.", 'ultracache')),
					h('div', { className: 'mt-2 text-xs text-zinc-500', key: 'delete-hint' }, 'Delete/deactivate follows the selected cleanup policy. Generated media remains under the UltraCache uploads/images folder and must be removed manually if you want it deleted.'),
				]
			),

			h(TabGate, { visible: activeTab === 'overview', className: 'uc-dashboard-section-spacing', key: 'support-inline-tab-gate' },
				h(SupportInlineCard, {
					isMobile,
					onMobileTrigger: openSupportModal,
					onHireClick: handleHireClick,
					key: 'support-inline-card',
				})
			),

			SettingsAccordionCard({
				keyName: 'quick-start-examples',
				hidden: activeTab !== 'overview',
				title: __("Quick start & examples", 'ultracache'),
				children: [
					h('div', { className: 'space-y-4 text-xs text-zinc-400 leading-relaxed' }, [
						h('p', { className: 'm-0' }, __("For most sites, begin with Start Wizard. It applies UltraCache's recommended cache, JavaScript, CSS, media, and Object Cache configuration while preserving user-maintained credentials, schedules, exclusions, safeguards, and lists.", 'ultracache')),
						h('p', { className: 'm-0' }, __("The Wizard uses the warm-up scope you select: Homepage, Homepage + Menu, or Full Site. Homepage image conversion runs live through the existing AVIF / WebP conversion flow.", 'ultracache')),
						h('div', { className: 'space-y-1' }, [
							h('div', { className: 'text-zinc-300 font-semibold', key: 'css-title' }, __("For better CSS results", 'ultracache')),
							h('p', { className: 'm-0', key: 'css-1' }, __("Start with Safe CSS Bundling. If the frontend and PageSpeed remain stable, test Aggressive CSS Bundling.", 'ultracache')),
							h('p', { className: 'm-0', key: 'css-2' }, __("When testing Aggressive or Full CSS Bundling, review the CSS Bundle Summary. If the bundle becomes too large or performance gets worse, exclude the 2–3 largest or most problematic CSS files from bundling, then warm again.", 'ultracache')),
					]),
						h('div', { className: 'space-y-1' }, [
							h('div', { className: 'text-zinc-300 font-semibold', key: 'js-title' }, __("For better JavaScript results", 'ultracache')),
							h('p', { className: 'm-0', key: 'js-1' }, __("Enable defer/delay options gradually, then run Runtime JS Scan after JavaScript changes.", 'ultracache')),
							h('p', { className: 'm-0', key: 'js-2' }, __("If the scan reports dependency errors, add the affected scripts to the visible exclusions and test again. Pay extra attention to Elementor, WooCommerce cart/checkout, search/filter pages, mobile menu, sliders/hero sections, forms, and third-party scripts.", 'ultracache')),
					]),
						h('div', { className: 'space-y-1' }, [
							h('div', { className: 'text-zinc-300 font-semibold', key: 'scheduled-title' }, __("Scheduled warm-up", 'ultracache')),
							h('p', { className: 'm-0', key: 'scheduled-1' }, __("Scheduled / cron warm-up uses the selected Full-site warm-up sources. The Scheduled / Cron warm limit is a cap, not a target.", 'ultracache')),
							h('p', { className: 'm-0', key: 'scheduled-2' }, __("Priority order: homepage / blog index → menu URLs → pages → posts → categories → tags → other supported sources.", 'ultracache')),
					]),
						h('div', { className: 'space-y-2' }, [
							h('div', { className: 'text-zinc-300 font-semibold', key: 'cli-title' }, __("Media optimization with WP-CLI", 'ultracache')),
							h('p', { className: 'm-0', key: 'cli-copy' }, __("Use WP-CLI when you want to generate, repair, or complete AVIF/WebP files for the media library.", 'ultracache')),
							h('pre', { className: 'm-0 whitespace-pre-wrap rounded-xl bg-black/25 p-3 font-mono text-[11px] text-zinc-300', key: 'cli-code' }, 'wp ultracache media status\nwp ultracache media rebuild --only-missing --media-format=both\nwp ultracache media retry-failed\nwp ultracache media process\nwp ultracache --help'),
					]),
						h('p', { className: 'm-0' }, __("After major changes, test the homepage, key landing pages, product pages, cart, checkout, account pages, search/filter pages, forms, mobile menu, sliders, and hero sections.", 'ultracache')),
					]),
				],
			}),
		]);
	}


		mountDashboard(rootEl, App);
	}

	admin.define('dashboardApplication', {
		bootstrap,
	});
})(window);
