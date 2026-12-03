/* UltraCache Admin - Optimal settings recipe, settings normalization, import/export, and visible-list helpers */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function' || typeof admin.get !== 'function') {
		throw new Error('UltraCache admin namespace was not loaded.');
	}

	const core = admin.get('core');
	if (!core) {
		throw new Error('UltraCache admin core module was not loaded before settings.js.');
	}

	const { __ } = core;
	const runtime = {
		version: '',
		siteOrigin: (window.location && window.location.origin) ? window.location.origin : '',
		woocommercePublicPath: '',
	};

	function configure(nextRuntime) {
		if (!nextRuntime || typeof nextRuntime !== 'object') {
			return;
		}
		if (Object.prototype.hasOwnProperty.call(nextRuntime, 'version')) {
			runtime.version = String(nextRuntime.version || '');
		}
		if (Object.prototype.hasOwnProperty.call(nextRuntime, 'siteOrigin')) {
			runtime.siteOrigin = String(nextRuntime.siteOrigin || '');
		}
		if (Object.prototype.hasOwnProperty.call(nextRuntime, 'woocommercePublicPath')) {
			runtime.woocommercePublicPath = String(nextRuntime.woocommercePublicPath || '').toLowerCase();
		}
	}

	// Transfer the canonical dashboard fields, without a second list of supported choices.
	// Credentials belong to the destination; status flags/timestamps are rebuilt there.
	const NON_TRANSFERABLE_SETTING_KEYS = new Set([
		'redisPassword', 'varnishCliKey',
		'unusedPhpSessionPolicyGeneration',
		'redisPasswordConfigured', 'redisPasswordManaged', 'redisPasswordExternal',
		'varnishCliKeyConfigured', 'varnishCliKeyManaged', 'varnishCliKeyExternal',
		'varnishConnectionConfigured',
		'lcpFrontendDiscoveryStartedAt', 'lcpFrontendDiscoveryExpiresAt',
		'delayIconFontsAutoDetectEnabled',
		'frontendOptimizationsActive',
	]);


	const CRITICAL_SETTING_KEYS = [
		'lazyLoadThirdPartyIframesEnabled',
		'lazyLoadThirdPartyIframeExcludeList',
		'lazyLoadThirdPartyIframePageExcludeList',
		'pageCacheEnabled',
		'buildCacheOnVisit',
		'purgeAfterSaveEnabled',
		'warmAfterSave',
		'purgeAfterCoreUpdatesEnabled',
		'purgeAfterPluginUpdatesEnabled',
		'purgeAfterThemeUpdatesEnabled',
		'objectCacheEnabled',
		'objectCacheBackend',
		'objectCacheFallbackBackend',
		'gzipEnabled',
		'brotliEnabled',
		'homepageCssBundleEnabled',
		'warmCssBundlesEnabled',
		'homepageCssBundleMode',
		'homepageCssBundleInlineEnabled',
		'leftoverCssBundleEnabled',
		'fontMixCssBundleEnabled',
		'fontMixCssBundleAsyncEnabled',
		'cssBundleScope',
		'pageCssBundleOnEntryEnabled',
		'pageAsyncBundleOnEntryEnabled',
		'javascriptStrategy',
		'deferJsEnabled',
		'delayAllJsEnabled',
		'firstPartyJsParallelExecutionEnabled',
		'thirdPartyJsParallelExecutionEnabled',
		'delaySafeThirdPartyJsEnabled',
		'delayAllThirdPartyJsEnabled',
		'lazyMailerliteNonceEnabled',
		'delayFunctionalThirdPartyJsEnabled',
		'delayNonCriticalJsEnabled',
		'protectWpBakeryAnimationsEnabled',
		'protectElementorCompatibilityEnabled',
		'realCookieBannerCompatibilityEnabled',
		'complianzCompatibilityEnabled',
		'woocommerceVariableProductCompatibilityEnabled',
		'criticalRequestChainReliefEnabled',
		'lcpBoundaryDeferEnabled',
		'manualLcpHeroSelector',
		'sliderSafeModeEnabled',
		'woocommerceSafeModeEnabled',
		'cacheQueryStringsEnabled',
		'cacheQueryCombinationLevel',
		'googleFontsLocalOptimizationEnabled',
		'selfHostedFontCssOptimizationEnabled',
		'selfHostedFontRuntimeRewriteEnabled',
		'apacheStaticHtmlDeliveryEnabled',
		'liteSpeedCacheEnabled',
	];
	const OPTIMAL_OBJECT_CACHE_SETTING_KEYS = [
		'objectCacheEnabled',
		'objectCacheBackend',
		'objectCacheFallbackBackend'
	];
	const OPTIMAL_COMPRESSION_SETTING_KEYS = [
		'gzipEnabled',
		'brotliEnabled'
	];
	const OPTIMAL_SETTINGS_PRESERVED_SETTING_KEYS = [
		'dashboardMessagesRetention',
		'fragmentDeliveryModes',
        'fragmentDeliveryDefault', 'fragmentLifetime', 'fragmentLifetimes', 'fragmentScopes',
        'fragmentAjaxTiming',
		'fragmentCacheEnabled',
		'independentCookieDeliveryEnabled',
        'cookieDeliveryDecisions',
		'lazyLoadThirdPartyIframeExcludeList',
		'lazyLoadThirdPartyIframePageExcludeList',
		// Optimal Settings must not change stats counters, scheduling/automation, Varnish infrastructure,
		// Redis connection infrastructure, or user-maintained visible lists/textareas.
		'liteSpeedCacheEnabled',
		'varnishCliEnabled',
		'varnishConnectionConfigured',
		'varnishCliMode',
		'varnishCliServers',
		'varnishCliTimeoutSeconds',
		'varnishInvalidationsPerMinute',
		'varnishCliMethod',
		'varnishInvalidationStrategy',
		'varnishFlushScope',
		'varnishCliKeyConfigured',
		'cacheCleanupEnabled',
		'apcuFlushOnScheduledCleanup',
		'flushAllIncludeOpcache',
		'flushAllIncludeApcu',
		'flushAllIncludeLiteSpeed',
		'flushAllIncludeVarnish',
		'flushAllIncludeElementor',
		'cronWarmStartAfterCleanup',
		'cronWarmStartAfterManualPurge',
		'cronWarmPagesPerMinute',
		'scheduledWarmLimit',
		'cacheCleanupIntervalHours',
		'cacheFreshTtlMinutes',
		'cacheMaxStaleMinutes',
		'cssBundleCleanupGraceMode',
		'cssBundleCleanupGraceHours',
		'cssBundleCleanupDeleteLimit',
		'redisHost',
		'redisPort',
		'redisUsername',
		'redisDatabase',
		'redisPrefix',
		'redisUseTls',
		'redisPersistent',
		'redisConnectTimeoutMs',
		'deferJsForceList',
		'deferJsExcludeList',
		'delaySafeThirdPartyJsPatterns',
		'delayFunctionalThirdPartyJsPatterns',
		'delayNonCriticalJsExcludeList',
		'homepageCssBundleExcludeList',
		'asyncCssExcludeList',
		'asyncExternalCssExcludeList',
		'criticalResourcePreloadList',
		'delayJsIncludeList', 'asyncCssIncludeList',
		'assetCleanupExcludeList',
		'googleFontsAdditionalScanUrls',
		'cacheExceptionPaths',
		'cacheExceptionQueryArgs',
		'cacheQueryStringAllowlist',
		'cacheQueryCombinationLevel',
		'manualLcpHeroSelector',
	];
	const OPTIMAL_SETTINGS_RECIPE = {
		label: __("Start Wizard", 'ultracache'),
		description: __("Apply UltraCache's recommended performance configuration. If you have manually added credentials, schedules, exclusions, safeguards, and other user-maintained lists the wizard will preserve them.", 'ultracache'),
		patch: {
		  "pageCacheEnabled": true,
		  "buildCacheOnVisit": true,
		  "purgeAfterCoreUpdatesEnabled": true,
		  "purgeAfterPluginUpdatesEnabled": true,
		  "purgeAfterThemeUpdatesEnabled": true,
		  "objectCacheEnabled": true,
		  "brotliEnabled": false,
		  "gzipEnabled": false,
		  "debugHeadersEnabled": false,
		  "mediaOptimizationEnabled": true,
		  "mediaGenerateOnUploadEnabled": true,
		  "mediaGenerateOnDemandEnabled": true,
		  "mediaUploadConversionEnabled": false,
		  "imageUploadMaxSide": 1920,
		  "mediaIgnoreColorProfilePreservation": true,
		  "javascriptStrategy": "defer",
		  "deferJsEnabled": true,
		  "delayAllJsEnabled": false,
		  "firstPartyJsParallelExecutionEnabled": false,
		  "thirdPartyJsParallelExecutionEnabled": false,
		  "delayedLocalJsAutoStart": "custom",
		  "delayedLocalJsAutoStartSeconds": 2,
		  "delayedJsMinimumReleaseSeconds": 0,
		  "delayedJsAutostartAfterLoadEnabled": false,
		  "delayedJsAutostartMousemoveEnabled": true,
		  "delayedJsAutostartClickEnabled": true,
		  "delayedJsAutostartTouchPointerEnabled": true,
		  "delayedJsAutostartKeyboardEnabled": true,
		  "delaySafeThirdPartyJsEnabled": true,
		  "delayAllThirdPartyJsEnabled": true,
		  "lazyMailerliteNonceEnabled": false,
		  "delayFunctionalThirdPartyJsEnabled": true,
		  "asyncExternalScriptsEnabled": false,
		  "homepageCssBundleEnabled": true,
		  "warmCssBundlesEnabled": true,
		  "homepageCssBundleInlineEnabled": false,
		  "leftoverCssBundleEnabled": true,
		  "fontMixCssBundleEnabled": true,
		  "fontMixCssBundleAsyncEnabled": false,
		  "pageCssBundleOnEntryEnabled": false,
		  "pageAsyncBundleOnEntryEnabled": true,
		  "frontendSafeModeEnabled": false,
		  "sliderSafeModeEnabled": true,
		  "clsDimensionsEnabled": true,
		  "asyncCssEnabled": false,
		  "asyncExternalCssEnabled": true,
		  "aggressiveAsyncCssEnabled": false,
		  "delayNonCriticalJsEnabled": true,
		  "lcpImagePriorityEnabled": true,
		  "lcpFrontendDiscoveryEnabled": true,
		  "lcpFrontendDiscoveryAdminsOnly": false,
		  "lcpFrontendDiscoveryDuration": "indefinitely",
		  "lazyLoadImagesEnabled": true,
		  "lazyLoadThirdPartyIframesEnabled": true,
		  "lcpBoundaryDeferEnabled": false,
		  "mainThreadReliefEnabled": false,
		  "criticalRequestChainReliefEnabled": false,
		  "assetCleanupWooProductAssetsEnabled": true,
		  "assetCleanupProductFilterAssetsEnabled": true,
		  "assetCleanupWooBlocksCssEnabled": true,
		  "woocommerceCartFragmentsSuppressEmptyEnabled": false,
		  "woocommerceCartFragmentsDelayEnabled": false,
		  "woocommerceCartFragmentsDelayTiming": "delayed-js",
		  "googleFontsSwapEnabled": true,
		  "googleFontsLocalOptimizationEnabled": true,
		  "selfHostedFontCssOptimizationEnabled": true,
		  "selfHostedFontRuntimeRewriteEnabled": false,
		  "speculationRulesEnabled": true,
		  "browserCacheRulesEnabled": true,
		  "warmAfterSave": "related",
		  "purgeAfterSaveEnabled": false,
		  "alsoWarmTranslationPagesEnabled": true,
		  "woocommerceSafeModeEnabled": true,
		  "woocommerceVariableProductCompatibilityEnabled": false,
		  "staleWhileRevalidateEnabled": true,
		  "cacheQueryStringsEnabled": true,
		  "homepageCssBundleMode": "aggressive",
		  "delayIconFontsEnabled": true,
		  "delayIconFontsAutoDetectEnabled": false,
		  "cssBundleScope": "per-page",
		  "mediaOutputMode": "webp",
		  "mediaFallbackFormat": "original",
		  "mediaQuality": "compact"
	},
	};

	function stripOptimalSettingsPreservedSettings(patch) {
		const next = Object.assign({}, patch || {});
		OPTIMAL_SETTINGS_PRESERVED_SETTING_KEYS.forEach((key) => {
			if (Object.prototype.hasOwnProperty.call(next, key)) {
				delete next[key];
			}
		});
		return next;
	}

	function getOptimalSettingsPatch() {
		return stripOptimalSettingsPreservedSettings(OPTIMAL_SETTINGS_RECIPE.patch);
	}

	function splitOptimalObjectCachePatch(patch) {
		const mainPatch = Object.assign({}, patch || {});
		const objectPatch = {};
		OPTIMAL_OBJECT_CACHE_SETTING_KEYS.forEach((key) => {
			if (Object.prototype.hasOwnProperty.call(mainPatch, key)) {
				objectPatch[key] = mainPatch[key];
				delete mainPatch[key];
			}
		});
		return { mainPatch, objectPatch };
	}

	function splitOptimalCompressionPatch(patch) {
		const mainPatch = Object.assign({}, patch || {});
		const compressionPatch = {};
		OPTIMAL_COMPRESSION_SETTING_KEYS.forEach((key) => {
			if (Object.prototype.hasOwnProperty.call(mainPatch, key)) {
				compressionPatch[key] = mainPatch[key];
				delete mainPatch[key];
			}
		});
		return { mainPatch, compressionPatch };
	}

	function normalizeJavascriptStrategy(value) {
		const normalized = String(value || '').toLowerCase();
		return ['off', 'defer', 'delay'].indexOf(normalized) !== -1 ? normalized : 'off';
	}

	function getJavascriptStrategyValue(sourceSettings) {
		const current = sourceSettings && typeof sourceSettings === 'object' ? sourceSettings : {};
		return normalizeJavascriptStrategy(current.javascriptStrategy);
	}

	function getJavascriptStrategyPatch(value) {
		const strategy = normalizeJavascriptStrategy(value);
		return {
			javascriptStrategy: strategy,
			deferJsEnabled: strategy === 'defer',
			delayAllJsEnabled: strategy === 'delay',
		};
	}

	function getFragmentDeliveryDescription(mode) {
		if (mode === 'ajax') {
			return [
				__('The browser receives the main HTML first, then requests the parts through Ajax. These requests use UltraCache\'s fragment cache, also used by ESI delivery. This works with or without Varnish; ESI does not assemble the main page in this mode.', 'ultracache'),
				__('The main page does not wait for these parts, but they need additional browser requests to appear. Without Varnish, even a fragment cache hit passes through WordPress/PHP to return the saved output, avoiding a new part render.', 'ultracache'),
			];
		}
		if (mode === 'esi') {
			return [
				__('A connected, verified Varnish inserts the parts into the main HTML response using ESI. The browser receives them in that response, without separate Ajax requests. Without a verified Varnish connection, the parts render natively.', 'ultracache'),
				__('Cached parts can make the complete page arrive quickly. A part that needs rendering can delay completion of the main response. Use this for dynamic parts that should arrive with the initial page.', 'ultracache'),
			];
		}
		return [
			__('Parts render normally inside the page and are included in its HTML. There are no separate Ajax or ESI requests for them. This works with or without Varnish.', 'ultracache'),
			__('For common, stable parts in an already cached public page, this is usually the fastest option: the browser receives everything together. When the page needs rendering, WordPress also renders its native parts. Personal content still follows the page\'s cache rules.', 'ultracache'),
		];
	}

	function getJavascriptStrategyDescription(strategy) {
		strategy = normalizeJavascriptStrategy(strategy);
		if (strategy === 'defer') {
			return __('Defer: faster, but more prone to errors. Use the scanners in exclusions to detect and fix problematic scripts.', 'ultracache');
		}
		if (strategy === 'delay') {
			return __('Delay: safer for dependency order because UltraCache runs eligible scripts through the ordered delayed loader. Exclusions still win.', 'ultracache');
		}
		return __('Off: disables only the base Defer JS and Delay all JS modes. The independent third-party, local, and LCP delay switches below can still be used.', 'ultracache');
	}

	function getWooCommerceCartFragmentsBehaviorValue(sourceSettings) {
		const current = sourceSettings && typeof sourceSettings === 'object' ? sourceSettings : {};
		if (!!current.woocommerceCartFragmentsSuppressEmptyEnabled) {
			return 'suppress-empty';
		}
		if (!!current.woocommerceCartFragmentsDelayEnabled) {
			return 'delay';
		}
		return 'off';
	}

	function getWooCommerceCartFragmentsBehaviorPatch(value) {
		const behavior = String(value || 'off').toLowerCase();
		if (behavior === 'suppress-empty') {
			return {
				woocommerceCartFragmentsSuppressEmptyEnabled: true,
				woocommerceCartFragmentsDelayEnabled: false,
			};
		}
		if (behavior === 'delay') {
			return {
				woocommerceCartFragmentsSuppressEmptyEnabled: false,
				woocommerceCartFragmentsDelayEnabled: true,
			};
		}
		return {
			woocommerceCartFragmentsSuppressEmptyEnabled: false,
			woocommerceCartFragmentsDelayEnabled: false,
		};
	}

	function normalizeHtmlCompressionDelivery(value) {
		const normalized = String(value || '').toLowerCase();
		return ['off', 'gzip', 'brotli'].indexOf(normalized) !== -1 ? normalized : 'off';
	}

	function getHtmlCompressionDeliveryValue(sourceSettings) {
		const current = sourceSettings && typeof sourceSettings === 'object' ? sourceSettings : {};
		if (current.brotliEnabled) {
			return 'brotli';
		}
		if (current.gzipEnabled) {
			return 'gzip';
		}
		return 'off';
	}

	function getHtmlCompressionDeliveryPatch(value) {
		const mode = normalizeHtmlCompressionDelivery(value);
		return {
			gzipEnabled: mode === 'gzip',
			brotliEnabled: mode === 'brotli',
		};
	}

	function getHtmlCompressionDeliveryDescription(support) {
		const frontend = support && support.serverDefault;
		if (frontend && (frontend.gzip || frontend.brotli)) {
			return (frontend.message ? frontend.message + ' ' : '') + __('HTML compression is managed by the server, so UltraCache Gzip and Brotli options are disabled.', 'ultracache');
		}
		return __('Choose UltraCache Gzip or Brotli only when the server does not already compress HTML and the corresponding PHP encoder is available. The server is checked on opening Cache and before enabling compression.', 'ultracache');
	}

	function normalizeLineListItems(value) {
		const seen = {};
		const items = [];
		String(value || '').split(/\r?\n/).forEach((line) => {
			const item = String(line || '').trim();
			const key = item.toLowerCase();
			if (!item || seen[key]) {
				return;
			}
			seen[key] = true;
			items.push(item);
		});
		return items;
	}

	function mergeLineListAppendOnly(currentValue, appendItems) {
		const currentItems = normalizeLineListItems(currentValue);
		const seen = {};
		currentItems.forEach((item) => { seen[item.toLowerCase()] = true; });
		(Array.isArray(appendItems) ? appendItems : normalizeLineListItems(appendItems)).forEach((item) => {
			item = String(item || '').trim();
			const key = item.toLowerCase();
			if (!item || seen[key]) {
				return;
			}
			seen[key] = true;
			currentItems.push(item);
		});
		return currentItems.join('\n');
	}

	function pickTransferableSettings(source, defaults) {
		const picked = {};
		const input = source && typeof source === 'object' ? source : {};

		Object.keys(defaults).forEach((key) => {
			if (!NON_TRANSFERABLE_SETTING_KEYS.has(key) && Object.prototype.hasOwnProperty.call(input, key)) {
				picked[key] = input[key];
			}
		});

		return picked;
	}

	function buildSettingsExportPayload(source, defaults) {
		return {
			format: 'ultracache-settings-v1',
			plugin: 'UltraCache',
			version: runtime.version || '',
			exportedAt: new Date().toISOString(),
			site: runtime.siteOrigin || '',
			settings: pickTransferableSettings(source, defaults),
		};
	}

	function getTransferableSettingsFromImport(rawValue, defaults) {
		if (!rawValue || typeof rawValue !== 'object' || Array.isArray(rawValue)) {
			throw new Error('Invalid import file. Expected a JSON object.');
		}

		const candidate = rawValue.settings && typeof rawValue.settings === 'object' && !Array.isArray(rawValue.settings)
			? rawValue.settings
			: rawValue;
		const picked = pickTransferableSettings(candidate, defaults);
		if (Object.prototype.hasOwnProperty.call(candidate, 'mediaOutputMode')) {
			const legacyMediaFormat = String(candidate.mediaOutputMode || '').toLowerCase() === 'avif' ? 'avif' : 'webp';
			if (!Object.prototype.hasOwnProperty.call(candidate, 'mediaUploadFormat')) {
				picked.mediaUploadFormat = legacyMediaFormat;
			}
			if (!Object.prototype.hasOwnProperty.call(candidate, 'mediaReplacementFormat')) {
				picked.mediaReplacementFormat = legacyMediaFormat;
			}
		}

		if (!Object.keys(picked).length) {
			throw new Error('No supported UltraCache settings were found in this file.');
		}

		return picked;
	}

	function triggerFileDownload(filename, content, mimeType) {
		const blob = new Blob([content], { type: mimeType || 'application/json' });
		const url = window.URL.createObjectURL(blob);
		const link = document.createElement('a');
		link.href = url;
		link.download = filename;
		document.body.appendChild(link);
		link.click();
		document.body.removeChild(link);
		window.setTimeout(() => window.URL.revokeObjectURL(url), 0);
	}

	function normalizeSettingListLines(value) {
		return String(value || '')
			.split(/\r?\n/)
			.map((line) => String(line || '').trim())
			.filter((line) => line.length > 0);
	}

	function jsExclusionLineCoversTarget(existingLine, targetLine) {
		const existing = String(existingLine || '').trim().toLowerCase();
		const target = String(targetLine || '').trim().toLowerCase();
		if (!existing || !target) {
			return false;
		}
		return existing === target || target.indexOf(existing) !== -1;
	}

	function mergeUniqueSettingLines(currentValue, additions) {
		const currentLines = normalizeSettingListLines(currentValue);
		const normalizedExisting = currentLines.map((line) => line.toLowerCase());
		const addedLines = [];
		normalizeSettingListLines(Array.isArray(additions) ? additions.join('\n') : additions).forEach((line) => {
			const normalized = line.toLowerCase();
			const duplicate = normalizedExisting.some((existing) => jsExclusionLineCoversTarget(existing, normalized));
			if (!duplicate) {
				normalizedExisting.push(normalized);
				currentLines.push(line);
				addedLines.push(line);
			}
		});
		return {
			value: currentLines.join('\n'),
			addedLines,
			added: addedLines.length,
		};
	}

	function settingLinesOverlap(leftLine, rightLine) {
		const left = String(leftLine || '').trim().toLowerCase();
		const right = String(rightLine || '').trim().toLowerCase();
		if (!left || !right) {
			return false;
		}
		return jsExclusionLineCoversTarget(left, right) || jsExclusionLineCoversTarget(right, left);
	}

	function removeOverlappingSettingLines(currentValue, removals) {
		const removalLines = normalizeSettingListLines(Array.isArray(removals) ? removals.join('\n') : removals);
		if (!removalLines.length) {
			return {
				value: normalizeSettingListLines(currentValue).join('\n'),
				removedLines: [],
				removed: 0,
			};
		}
		const keptLines = [];
		const removedLines = [];
		normalizeSettingListLines(currentValue).forEach((line) => {
			const overlaps = removalLines.some((removalLine) => settingLinesOverlap(line, removalLine));
			if (overlaps) {
				removedLines.push(line);
			} else {
				keptLines.push(line);
			}
		});
		return {
			value: keptLines.join('\n'),
			removedLines,
			removed: removedLines.length,
		};
	}


	function getFragmentDefaultLifetime(settings) {
		return Number.isInteger(settings.fragmentLifetime) && settings.fragmentLifetime >= 0
			? settings.fragmentLifetime : Math.max(1, Number(settings.cacheFreshTtlMinutes) || 1440) * 60;
	}

	admin.define('settings', {
		configure,
		CRITICAL_SETTING_KEYS,
		OPTIMAL_SETTINGS_RECIPE,
		stripOptimalSettingsPreservedSettings,
		getOptimalSettingsPatch,
		splitOptimalObjectCachePatch,
		splitOptimalCompressionPatch,
		normalizeJavascriptStrategy,
		getJavascriptStrategyValue,
		getJavascriptStrategyPatch,
		getJavascriptStrategyDescription,
		getFragmentDeliveryDescription,
		getFragmentDefaultLifetime,
		getWooCommerceCartFragmentsBehaviorValue,
		getWooCommerceCartFragmentsBehaviorPatch,
		normalizeHtmlCompressionDelivery,
		getHtmlCompressionDeliveryValue,
		getHtmlCompressionDeliveryPatch,
		getHtmlCompressionDeliveryDescription,
		normalizeLineListItems,
		mergeLineListAppendOnly,
		buildSettingsExportPayload,
		getTransferableSettingsFromImport,
		triggerFileDownload,
		normalizeSettingListLines,
		jsExclusionLineCoversTarget,
		mergeUniqueSettingLines,
		settingLinesOverlap,
		removeOverlappingSettingLines,
	});
})(window);
