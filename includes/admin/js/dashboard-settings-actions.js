/* UltraCache Admin - Dashboard settings actions and persistence orchestration */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function') {
		throw new Error('UltraCacheAdmin namespace is required before dashboard-settings-actions.js.');
	}

	function createDashboardSettingsActions(context) {
		if (!context || typeof context !== 'object') {
			throw new Error('UltraCache dashboard settings actions require a context object.');
		}

		const {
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
		} = context;

		function isCriticalSettingsPatch(patch) {
			if (!patch || typeof patch !== 'object') {
				return false;
			}
			return Object.keys(patch).some((key) => CRITICAL_SETTING_KEYS.indexOf(key) !== -1);
		}

		function getSettingsDiagnosticWarningText(response) {
			return Object.entries(response && response.diagnosticWarnings || {}).map(([stage, message]) => stage + ': ' + String(message)).join(' | ');
		}

		function getSettingsSaveNotice(response, critical) {
			const saved = response && response.success === false ? response.message : (critical ? 'Critical cache settings saved.' : 'Settings saved.');
			const warning = getSettingsDiagnosticWarningText(response);
			return warning ? saved + ' ' + __('Diagnostic refresh failed:', 'ultracache') + ' ' + warning : saved;
		}

		function getSettingsResponseKeysForPatch(patch) {
			const keys = {};
			Object.keys(patch || {}).forEach((key) => {
				keys[key] = true;
			});

			if (keys.cacheFreshTtlMinutes || keys.cacheMaxStaleMinutes) {
				keys.cacheFreshTtlMinutes = true;
				keys.cacheMaxStaleMinutes = true;
			}
			if (keys.lcpFrontendDiscoveryEnabled || keys.lcpFrontendDiscoveryDuration) {
				keys.lcpFrontendDiscoveryStartedAt = true;
				keys.lcpFrontendDiscoveryExpiresAt = true;
			}

			if (keys.pageCssBundleOnEntryEnabled || keys.pageAsyncBundleOnEntryEnabled) {
				keys.pageCssBundleOnEntryEnabled = true;
				keys.pageAsyncBundleOnEntryEnabled = true;
			}
			if (keys.redisPassword || keys.clearRedisPassword) {
				keys.redisPassword = true;
				keys.redisPasswordConfigured = true;
				keys.redisPasswordManaged = true;
				keys.redisPasswordExternal = true;
			}
			if (keys.varnishCliKey || keys.clearVarnishCliKey) {
				keys.varnishCliKey = true;
				keys.varnishCliKeyConfigured = true;
				keys.varnishCliKeyManaged = true;
				keys.varnishCliKeyExternal = true;
			}
			if (keys.configureVarnishConnection) {
				delete keys.configureVarnishConnection;
				keys.varnishConnectionConfigured = true;
			}

			return Object.keys(keys);
		}

		function applyServerSettings(responseSettings, options) {
			if (!responseSettings || typeof responseSettings !== 'object') {
				return;
			}

			const committed = Object.assign({}, responseSettings);
			committedSettingsRef.current = committed;
			if (Object.prototype.hasOwnProperty.call(committed, 'dashboardMessagesRetention')) {
				admin.get('errorHistory').configure(committed.dashboardMessagesRetention);
			}

			const opts = options || {};
			let nextSettings = null;

			if (opts.fullReplace) {
				nextSettings = committed;
			} else if (opts.patch && typeof opts.patch === 'object') {
				const responseKeys = getSettingsResponseKeysForPatch(opts.patch);
				nextSettings = Object.assign({}, settingsRef.current || {});
				responseKeys.forEach((key) => {
					if (Object.prototype.hasOwnProperty.call(committed, key)) {
						nextSettings[key] = committed[key];
					}
				});
			} else if (Array.isArray(opts.keys) && opts.keys.length) {
				nextSettings = Object.assign({}, settingsRef.current || {});
				opts.keys.forEach((key) => {
					if (Object.prototype.hasOwnProperty.call(committed, key)) {
						nextSettings[key] = committed[key];
					}
				});
			} else {
				return;
			}

			settingsRef.current = nextSettings;
			setSettings(nextSettings);
		}

		function applySettingsSaveResponse(response, patch, options) {
			const opts = options || {};
			if (response && response.settings) {
				applyServerSettings(response.settings, opts.fullReplace ? { fullReplace: true } : { patch: patch || {} });
			}
			applyDashboardPayload(response || {}, { skipSettings: true });
		}

		async function saveSettingsPatch(patch, options) {
			const settingsPatch = Object.assign({}, patch || {});
			const opts = options || {};
			const requestPatch = Object.assign({}, settingsPatch);
			const scopeKeys = ['warmMenuLocation', 'warmMenuDepth', 'warmFullSiteSources'];
			const scopeChanged = scopeKeys.some(key => Object.prototype.hasOwnProperty.call(settingsPatch, key)
				&& String(settingsPatch[key] || '') !== String((committedSettingsRef.current || {})[key] || ''));
			if (opts.preserveConfiguredInfrastructure) {
				requestPatch.preserveConfiguredInfrastructure = true;
			}
			if (opts.runtimeJsScanDecision && typeof opts.runtimeJsScanDecision === 'object') {
				requestPatch.runtimeJsScanDecision = JSON.stringify(Object.assign({ source: 'runtime-scan-auto' }, opts.runtimeJsScanDecision));
			}
			try {
				let response;
				try {
					response = await apiRequest('save_settings', { settings_json: JSON.stringify(requestPatch) });
				} catch (error) {
					// The server may have saved the selected settings while an
					// independent cache/diagnostic step failed. Apply the real
					// committed values; preserve the failed follow-up outcome.
					if (!error || !error.data || error.data.settingsSaved !== true || !error.data.settings || typeof error.data.settings !== 'object' || Array.isArray(error.data.settings)) { throw error; }
					response = error.data;
				}
				if (!response || !response.settings || typeof response.settings !== 'object' || Array.isArray(response.settings)) {
					throw new Error('Settings save did not return confirmed server settings. Retry the save.');
				}
				applySettingsSaveResponse(response, settingsPatch, opts);
				if (!opts.queuedNotice && getSettingsDiagnosticWarningText(response)) {
					pushToast({ type: 'error', title: __('Settings saved; diagnostics refresh failed', 'ultracache'), text: getSettingsDiagnosticWarningText(response) });
				}
				if (opts.fullReplace) { settingsSaveFailuresRef.current = {}; }
				else { Object.keys(settingsPatch).forEach(key => { delete settingsSaveFailuresRef.current[key]; }); }
				const secretChanged = settingsPatch.clearRedisPassword === true || settingsPatch.clearVarnishCliKey === true
					|| ['redisPassword', 'varnishCliKey'].some(key => typeof settingsPatch[key] === 'string' && settingsPatch[key] !== '');
				if (secretChanged) {
					// PHP constants in the Save request still describe its old bootstrap.
					// Read the saved configuration in a fresh request, independently of
					// the completed Save; status refresh must not turn it into a failure.
					apiRequest('read_settings').then(fresh => {
						applySettingsSaveResponse({ settings: fresh }, settingsPatch, opts);
					}).catch(error => {
						pushToast({ type: 'error', title: __('Settings saved; password status refresh failed', 'ultracache'), text: String(error && error.message || error) });
					});
				}
				if (scopeChanged) {
					// Counts describe the selected scope; they do not hold its Save.
					apiRequest('crawl_scope_summary').then(preview => {
						const summary = preview && preview.crawlScopeSummary;
						const current = settingsRef.current || {};
						const previewSources = summary && (summary.selectedFullSiteSources || []).slice().sort().join(',');
						const currentSources = String(current.warmFullSiteSources || '').split(/[\r\n,]+/).filter(Boolean).sort().join(',');
						if (summary && String(summary.selectedMenuLocation || '') === String(current.warmMenuLocation || '')
							&& String(summary.selectedMenuDepth || '') === String(current.warmMenuDepth || '')
							&& previewSources === currentSources) {
							applyDashboardPayload(preview, { skipSettings: true });
						}
					}).catch(error => {
						pushToast({ type: 'error', title: __('Settings saved; warm-source preview unavailable', 'ultracache'), text: String(error && error.message || error) });
					});
				}
				return response;
			} catch (error) {
				if (error && error.operationUnconfirmed) {
					// Read what the server actually stores; that is a current snapshot,
					// not proof that all stages of the earlier Save completed.
					try {
						const fresh = await apiRequest('read_settings');
						applyServerSettings(fresh, opts.fullReplace ? { fullReplace: true } : { patch: settingsPatch });
					} catch (readError) {
						pushToast({ type: 'error', text: 'The Save outcome is unconfirmed and current settings could not be read: ' + String(readError && readError.message || readError) });
					}
				}
				const failure = {
					message: String(error && error.message || 'The server did not confirm the settings save.').slice(0, 600),
				};
				Object.keys(settingsPatch).forEach(key => { settingsSaveFailuresRef.current[key] = failure; });
				throw error;
			}
		}

		async function waitForSettingsSaveToSettle(savePromise) {
			const barrier = typeof savePromise === 'undefined' ? lastSettingsSavePromiseRef.current : savePromise;
			await (barrier || Promise.resolve());
			return true;
		}

		async function syncQueuedSettingsBeforeAction(savePromise) {
			// Independent operations use committed server settings. A previous failed
			// save is reported by its own toast/history, not a global operation veto.
			const barrier = typeof savePromise === 'undefined' ? lastSettingsSavePromiseRef.current : savePromise;
			await Promise.resolve(barrier).catch(() => null);
		}

		function queueSettingsPatch(patch, options) {
			if (!patch || typeof patch !== 'object') {
				return Promise.resolve(null);
			}
			const opts = options || {};
			const queuedPatch = Object.assign({}, patch || {});
			const next = Object.assign({}, settingsRef.current || {}, queuedPatch);
			settingsRef.current = next;
			setSettings(next);
			const criticalPatch = isCriticalSettingsPatch(queuedPatch);
			const queuedSave = enqueueUiOperation('settings_save', criticalPatch ? 'Save critical settings' : 'Save settings', async () => {
				try {
					return await saveSettingsPatch(queuedPatch, Object.assign({}, opts, { queuedNotice: true }));
				} catch (error) {
					const restored = Object.assign({}, settingsRef.current || {});
					Object.keys(queuedPatch).forEach(key => {
						if (restored[key] === queuedPatch[key]) { restored[key] = (committedSettingsRef.current || {})[key]; }
					});
					settingsRef.current = restored;
					setSettings(restored);
					throw error;
				}
			}, {
				processingText: criticalPatch ? 'Processing critical settings save…' : 'Processing settings save…',
				successText: result => getSettingsSaveNotice(result, criticalPatch),
				resultType: result => (result && result.success === false) || getSettingsDiagnosticWarningText(result) ? 'error' : 'success',
				failedText: 'Settings save failed.',
				propagateError: true,
			});
			// Event handlers may intentionally ignore the promise; dependent callers
			// still receive its real failure and cannot run an uncommitted trial.
			queuedSave.catch(() => null);
			lastSettingsSavePromiseRef.current = queuedSave;
			return queuedSave;
		}

		function getOptimalObjectCacheSnapshot() {
			const current = settingsRef.current || {};
			return {
				objectCacheEnabled: !!current.objectCacheEnabled,
				objectCacheBackend: String(current.objectCacheBackend || 'redis'),
				objectCacheFallbackBackend: String(current.objectCacheFallbackBackend || 'none'),
			};
		}

		function getOptimalCompressionDecision(capabilities) {
			const source = capabilities && typeof capabilities === 'object' ? capabilities : {};
			const message = source.message ? String(source.message) : '';

			if (source.indeterminate || (!source.serverManaged && !source.probeComplete && !source.brokenGzip && !source.brokenBrotli)) {
				return {
					determinate: false,
					mode: 'unchanged',
					patch: null,
					message: message || __('The live HTML compression probe was inconclusive, so the existing compression setting was preserved.', 'ultracache'),
				};
			}

			if (source.serverManaged) {
				return {
					determinate: true,
					mode: 'server-managed',
					patch: { gzipEnabled: false, brotliEnabled: false },
					message: message || __('Server-managed HTML compression is active, so UltraCache compression stays off.', 'ultracache'),
				};
			}

			if (source.brokenGzip || source.brokenBrotli || source.blocked) {
				return {
					determinate: true,
					mode: 'off',
					patch: { gzipEnabled: false, brotliEnabled: false },
					message: message || __('HTML compression was left off because the live probe detected an unsafe server response.', 'ultracache'),
				};
			}

			if (source.brotliAvailable) {
				return {
					determinate: true,
					mode: 'brotli',
					patch: { gzipEnabled: false, brotliEnabled: true },
					message: __('Brotli compression is available and was selected.', 'ultracache'),
				};
			}

			if (source.gzipAvailable) {
				return {
					determinate: true,
					mode: 'gzip',
					patch: { gzipEnabled: true, brotliEnabled: false },
					message: __('Gzip compression is available and was selected.', 'ultracache'),
				};
			}

			return {
				determinate: true,
				mode: 'off',
				patch: { gzipEnabled: false, brotliEnabled: false },
				message: message || __('No supported UltraCache HTML compression encoder is available.', 'ultracache'),
			};
		}

		async function detectOptimalHtmlCompression() {
			const response = await apiRequest('compression_capabilities', {});
			if (!response || response.success !== true || !response.capabilities || typeof response.capabilities !== 'object') {
				throw new Error(__('HTML compression capability detection returned an invalid response.', 'ultracache'));
			}
			return getOptimalCompressionDecision(response.capabilities);
		}

		async function verifyOptimalObjectCacheConfiguration(objectCachePatch) {
			const selectedBackend = String((objectCachePatch && objectCachePatch.objectCacheBackend) || (settingsRef.current || {}).objectCacheBackend || 'selected').toLowerCase();
			const payload = { backend: selectedBackend };
			const response = await apiRequest('object_cache_test', payload);
			if (!response || response.success !== true) {
				throw new Error(response && response.message ? String(response.message) : __('Object Cache runtime validation failed.', 'ultracache'));
			}
			return response;
		}


		function extractOptimalPatchKeys(patch, keys) {
			const source = patch && typeof patch === 'object' ? patch : {};
			const extracted = {};
			(keys || []).forEach((key) => {
				if (Object.prototype.hasOwnProperty.call(source, key)) {
					extracted[key] = source[key];
					delete source[key];
				}
			});
			return extracted;
		}

		function getOptimalMediaFormatResult(report, key) {
			const source = report && typeof report === 'object' ? report : {};
			const support = source.support && typeof source.support === 'object' ? source.support : {};
			const items = Array.isArray(source.items) ? source.items : [];
			if (support[key] !== true) {
				return { supported: false, pass: false, successful: 0, failed: 0 };
			}

			let successful = 0;
			let failed = 0;
			items.forEach((item) => {
				const variant = item && item[key] && typeof item[key] === 'object' ? item[key] : null;
				if (!variant) {
					return;
				}
				const status = String(variant.status || '').toLowerCase();
				if (status === 'generated') {
					successful += 1;
				} else if (status === 'failed') {
					failed += 1;
				}
			});

			return {
				supported: true,
				pass: successful > 0 && failed === 0,
				successful: successful,
				failed: failed,
			};
		}

		function getOptimalMediaDecision(report) {
			if (!report || report.success !== true || !Array.isArray(report.items) || report.items.length === 0) {
				return {
					determinate: false,
					patch: null,
					mode: 'unchanged',
					message: report && report.message ? String(report.message) : __('Image conversion validation was inconclusive, so the existing image-format settings were preserved.', 'ultracache'),
				};
			}

			const avif = getOptimalMediaFormatResult(report, 'avif');
			const webp = getOptimalMediaFormatResult(report, 'webp');
			if (avif.pass) {
				return {
					determinate: true,
					mode: webp.pass ? 'avif-webp' : 'avif-original',
					patch: {
						mediaUploadConversionEnabled: true,
						mediaUploadFormat: 'avif',
						mediaOutputMode: 'avif',
						mediaFallbackFormat: webp.pass ? 'webp' : 'original',
					},
					message: webp.pass
						? __('AVIF and WebP passed the live Media Library conversion test. AVIF was selected with WebP fallback and AVIF upload conversion.', 'ultracache')
						: __('AVIF passed the live Media Library conversion test. AVIF was selected with original-file fallback and AVIF upload conversion.', 'ultracache'),
				};
			}

			if (webp.pass) {
				return {
					determinate: true,
					mode: 'webp',
					patch: {
						mediaUploadConversionEnabled: true,
						mediaUploadFormat: 'webp',
						mediaOutputMode: 'webp',
						mediaFallbackFormat: 'original',
					},
					message: __('WebP passed the live Media Library conversion test while AVIF did not. WebP was selected for rewrite and upload conversion.', 'ultracache'),
				};
			}

			if (avif.failed === 0 && webp.failed === 0 && (avif.supported || webp.supported)) {
				return {
					determinate: false,
					patch: null,
					mode: 'unchanged',
					message: __('No new image conversion was demonstrated. Existing image-format settings were preserved.', 'ultracache'),
				};
			}
			return {
				determinate: true,
				mode: 'conversion-off',
				patch: { mediaUploadConversionEnabled: false },
				message: __('Neither AVIF nor WebP passed the live Media Library conversion test. Convert new uploads was left off and the existing rewrite formats were preserved.', 'ultracache'),
			};
		}

		function getOptimalIntegrationPatch(plan) {
			const capabilities = plan && plan.capabilities && typeof plan.capabilities === 'object' ? plan.capabilities : {};
			const integrations = capabilities.integrations && typeof capabilities.integrations === 'object' ? capabilities.integrations : {};
			const active = key => !!(integrations[key] && integrations[key].active);
			const wooActive = active('woocommerce');
			const mailerliteActive = active('mailerlite');
			const patch = {
				woocommerceCartFragmentsSuppressEmptyEnabled: wooActive,
				woocommerceCartFragmentsDelayEnabled: false,
				lazyMailerliteNonceEnabled: mailerliteActive,
			};
			const enabledLabels = [];
			[
				['wpbakery', 'protectWpBakeryAnimationsEnabled', __('Protect WPBakery animations', 'ultracache')],
				['elementor', 'protectElementorCompatibilityEnabled', __('Elementor Compatibility', 'ultracache')],
				['woocommerce', 'woocommerceVariableProductCompatibilityEnabled', __('WooCommerce JS Compatibility', 'ultracache')],
				['realCookieBanner', 'realCookieBannerCompatibilityEnabled', __('Real Cookie Banner Compatibility', 'ultracache')],
				['complianz', 'complianzCompatibilityEnabled', __('Complianz Compatibility', 'ultracache')],
			].forEach(([integration, setting, label]) => {
				if (active(integration)) { patch[setting] = true; enabledLabels.push(label); }
			});
			return { patch, wooActive, mailerliteActive, enabledLabels };
		}

		function getOptimalPageDeliveryContext(plan, currentSettings) {
			const sourcePlan = plan && typeof plan === 'object' ? plan : {};
			const capabilities = sourcePlan.capabilities && typeof sourcePlan.capabilities === 'object' ? sourcePlan.capabilities : {};
			const server = capabilities.server && typeof capabilities.server === 'object' ? capabilities.server : {};
			const externalCache = capabilities.externalCache && typeof capabilities.externalCache === 'object' ? capabilities.externalCache : {};
			const liteSpeed = externalCache.litespeed && typeof externalCache.litespeed === 'object' ? externalCache.litespeed : {};
			const current = currentSettings && typeof currentSettings === 'object' ? currentSettings : {};
			const serverType = String(server.type || '').trim().toLowerCase();
			const liteSpeedDetected = serverType === 'litespeed' || !!liteSpeed.detected;

			return {
				serverType: serverType || 'unknown',
				liteSpeedDetected: liteSpeedDetected,
				liteSpeedAlreadyEnabled: !!current.liteSpeedCacheEnabled,
				apacheStaticAlreadyEnabled: !!current.apacheStaticHtmlDeliveryEnabled,
			};
		}

		function getOptimalVarnishContext(plan, currentSettings) {
			const sourcePlan = plan && typeof plan === 'object' ? plan : {};
			const capabilities = sourcePlan.capabilities && typeof sourcePlan.capabilities === 'object' ? sourcePlan.capabilities : {};
			const externalCache = capabilities.externalCache && typeof capabilities.externalCache === 'object' ? capabilities.externalCache : {};
			const varnish = externalCache.varnish && typeof externalCache.varnish === 'object' ? externalCache.varnish : {};
			const current = currentSettings && typeof currentSettings === 'object' ? currentSettings : {};
			const configured = !!current.varnishConnectionConfigured || (!!current.varnishCliEnabled && String(current.varnishCliServers || '').trim() !== '') || !!varnish.configured;
			return {
				configured: configured,
				detected: configured || !!varnish.detected,
				enabled: !!current.varnishCliEnabled,
				flushAllEnabled: !!current.flushAllIncludeVarnish,
			};
		}

		function getOptimalVarnishSettingsSnapshot(currentSettings) {
			const source = currentSettings && typeof currentSettings === 'object' ? currentSettings : {};
			const snapshot = {};
			[
				'varnishCliEnabled',
				'varnishConnectionConfigured',
				'varnishCliMode',
				'varnishCliServers',
				'varnishCliTimeoutSeconds',
				'varnishInvalidationsPerMinute',
				'varnishCliMethod',
				'varnishInvalidationStrategy',
				'varnishFlushScope',
				'flushAllIncludeVarnish',
			].forEach((key) => {
				if (Object.prototype.hasOwnProperty.call(source, key)) {
					snapshot[key] = source[key];
				}
			});
			return snapshot;
		}

		function getOptimalVarnishCandidatePatch(configuration) {
			const source = configuration && typeof configuration === 'object' ? configuration : {};
			const patch = { configureVarnishConnection: true };
			[
				'varnishCliMode',
				'varnishCliServers',
				'varnishCliTimeoutSeconds',
				'varnishInvalidationsPerMinute',
				'varnishCliMethod',
				'varnishInvalidationStrategy',
				'varnishFlushScope',
			].forEach((key) => {
				if (Object.prototype.hasOwnProperty.call(source, key)) {
					patch[key] = source[key];
				}
			});
			return patch;
		}

		function getVarnishVerificationPayload(responseOrError) {
			if (responseOrError && responseOrError.data && typeof responseOrError.data === 'object') {
				return responseOrError.data;
			}
			return responseOrError && typeof responseOrError === 'object' ? responseOrError : null;
		}

		function getOptimalWarmScopePatch(plan) {
			const sourcePlan = plan && typeof plan === 'object' ? plan : {};
			const recommendations = sourcePlan.recommendations && typeof sourcePlan.recommendations === 'object' ? sourcePlan.recommendations : {};
			const capabilities = sourcePlan.capabilities && typeof sourcePlan.capabilities === 'object' ? sourcePlan.capabilities : {};
			const warmup = recommendations.warmup && typeof recommendations.warmup === 'object' ? recommendations.warmup : {};
			const site = capabilities.site && typeof capabilities.site === 'object' ? capabilities.site : {};
			const menu = site.recommendedMenu && typeof site.recommendedMenu === 'object' ? site.recommendedMenu : {};
			const allowedSources = ['homepage', 'menus', 'pages', 'posts', 'categories'];
			const requestedSources = Array.isArray(warmup.fullSiteSources) ? warmup.fullSiteSources : [];
			const sources = [];

			requestedSources.forEach((source) => {
				const normalized = String(source || '').trim().toLowerCase();
				if (allowedSources.indexOf(normalized) !== -1 && sources.indexOf(normalized) === -1) {
					sources.push(normalized);
				}
			});

			const patch = {};
			const menuLocation = String(warmup.menuLocation || '').trim();
			const menuRecommended = menu.status === 'recommended' && !!menuLocation;
			if (menuRecommended) {
				patch.warmMenuLocation = menuLocation;
				patch.warmMenuDepth = '1';
			} else {
				const menuIndex = sources.indexOf('menus');
				if (menuIndex !== -1) {
					sources.splice(menuIndex, 1);
				}
			}

			if (sources.length) {
				patch.warmFullSiteSources = sources.join(',');
			}

			return {
				patch: patch,
				menuRecommended: menuRecommended,
				menuStatus: String(menu.status || ''),
				menuLabel: String(menu.label || menu.value || ''),
				sources: sources,
			};
		}

		function getWizardJavascriptSettingsPatch(choice) {
			const mainPatch = {};
			const javascriptStrategyChoice = String(choice || '').toLowerCase();
			if (javascriptStrategyChoice === 'speed') {
				Object.assign(mainPatch, {
					javascriptStrategy: 'delay',
					deferJsEnabled: false,
					delayAllJsEnabled: true,
					delayedLocalJsAutoStart: 'infinite',
					delayedJsAutostartAfterLoadEnabled: false,
					delayedJsAutostartMousemoveEnabled: true,
					delayedJsAutostartClickEnabled: true,
					delayedJsAutostartTouchPointerEnabled: true,
					delayedJsAutostartKeyboardEnabled: true,
					mainThreadReliefEnabled: true,
				});
			} else if (javascriptStrategyChoice === 'user_experience') {
				Object.assign(mainPatch, {
					javascriptStrategy: 'defer',
					deferJsEnabled: true,
					delayAllJsEnabled: false,
					delayedLocalJsAutoStart: 'custom',
					delayedLocalJsAutoStartSeconds: 2,
					delayedJsAutostartAfterLoadEnabled: false,
					delayedJsAutostartMousemoveEnabled: true,
					delayedJsAutostartClickEnabled: true,
					delayedJsAutostartTouchPointerEnabled: true,
					delayedJsAutostartKeyboardEnabled: true,
				});
			}
			return mainPatch;
		}

		async function applyWizardChoices(options = {}) {
			const failures = [];
			const diagnostics = [];
			let javascriptChanged = false;
			let objectCacheChanged = false;
			const attempt = async (phase, operation) => {
				try { await operation(); }
				catch (error) { failures.push({ phase, error }); }
			};
			if (options.applyJavascript !== false) { await attempt('settings', async () => {
				const patch = getWizardJavascriptSettingsPatch(options.javascriptStrategyChoice);
				if (!Object.keys(patch).length) { throw new Error(__('Select the JavaScript profile before continuing.', 'ultracache')); }
				Object.keys(patch).forEach(key => { if ((settingsRef.current || {})[key] === patch[key]) { delete patch[key]; } });
				if (Object.keys(patch).length) { await queueSettingsPatch(patch, { preserveConfiguredInfrastructure: true }); javascriptChanged = true; }
			}); }
			if (options.applyObjectCache !== false) { await attempt('object_cache', async () => {
				const current = settingsRef.current || {};
				const backend = String(options.objectCacheBackend || '').trim().toLowerCase();
				if (['external', 'redis', 'apcu', 'sqlite', 'disk'].indexOf(backend) === -1) {
					throw new Error(__('Select the Object Cache backend before continuing.', 'ultracache'));
				}
				const patch = backend === 'external' ? { objectCacheEnabled: false }
					: (!current.objectCacheEnabled || String(current.objectCacheBackend || '').toLowerCase() !== backend)
						? await getOptimalObjectCachePatch(current, backend) : {};
				Object.keys(patch).forEach(key => { if (current[key] === patch[key]) { delete patch[key]; } });
				if (Object.keys(patch).length) { await queueSettingsPatch(patch, { preserveConfiguredInfrastructure: true }); objectCacheChanged = true; }
				if (backend !== 'external') {
					try { await verifyOptimalObjectCacheConfiguration({ objectCacheBackend: backend }); }
					catch (error) { diagnostics.push({ phase: 'object_cache', error }); }
				}
			}); }
			return { success: !failures.length, failures, diagnostics, javascriptChanged, objectCacheChanged };
		}

		async function applyOptimalSettings(options = {}) {
			const recipe = OPTIMAL_SETTINGS_RECIPE;
			const configurationSteps = Object.assign({}, options.configurationSteps || {});
			const latestProgress = {};
			const onProgress = item => {
				if (item && item.phase) { latestProgress[item.phase] = item; }
				if (typeof options.onProgress === 'function') { options.onProgress(item); }
			};
			if (!recipe || !recipe.patch) {
				return;
			}
			return enqueueUiOperation('apply_optimal_settings', 'Setup Wizard', async (toastId) => {
				const failures = [], diagnostics = [];
				let configurationChanged = false, activeConfigurationPhase = '';
				const recordIssue = (collection, phase, error, callback) => {
					if (collection.some(issue => issue.phase === phase && issue.error === error)) { return; }
					collection.push({ phase, error });
					if (typeof callback === 'function') { callback({ phase, error }); }
					else { admin.get('core').reportNonFatalAdminError('wizard.' + phase, error, { severity: 'error' }); }
				};
				const recordFailure = (phase, error) => recordIssue(failures, phase, error, options.onFailure);
				const recordDiagnostic = (phase, error) => recordIssue(diagnostics, phase, error, options.onDiagnostic);
				const saveOptimalSettingsPatch = async (patch, preserveConfiguredInfrastructure = true) => {
					const before = Object.assign({}, settingsRef.current || {});
					let response;
					try { response = await saveSettingsPatch(patch, { preserveConfiguredInfrastructure }); }
					catch (error) {
						if (activeConfigurationPhase !== 'settings') { recordFailure(activeConfigurationPhase, error); }
						throw error;
					}
					if (Object.keys(patch).some(key => before[key] !== (settingsRef.current || {})[key])) { configurationChanged = true; }
					return response;
				};
				const runConfigurationStep = async (phase, operation, fatal = false) => {
					if (configurationSteps[phase]) {
						onProgress(Object.assign({ phase }, configurationSteps[phase], {
							message: __('Previous configuration step retained.', 'ultracache') + ' ' + configurationSteps[phase].message,
						}));
						return;
					}
					activeConfigurationPhase = phase;
					try { await operation(); }
					catch (error) {
						if (fatal) { throw error; }
						recordFailure(phase, error);
						onProgress({ phase, state: 'warning', message: String(error && error.message || error) });
					}
					finally { activeConfigurationPhase = ''; }
					if (failures.some(failure => failure.phase === phase)) { return; }
					const progress = latestProgress[phase];
					configurationSteps[phase] = progress && ['complete', 'warning'].includes(progress.state)
						? { state: progress.state, message: progress.message }
						: { state: 'complete', message: __('No applicable integration detected; existing settings preserved.', 'ultracache') };
					if (typeof options.onConfigurationCheckpoint === 'function') {
						try { await options.onConfigurationCheckpoint(Object.assign({}, configurationSteps)); }
						catch (error) { recordDiagnostic('configuration_progress', error); }
					}
				};
				const basePatch = getOptimalSettingsPatch();
				const wizardObjectCacheChoice = String(options && options.objectCacheBackend || '').trim().toLowerCase();
				const splitObjectPatch = splitOptimalObjectCachePatch(basePatch);
				const splitCompressionPatch = splitOptimalCompressionPatch(splitObjectPatch.mainPatch);
				const mainPatch = Object.assign({}, splitCompressionPatch.mainPatch);
				Object.assign(mainPatch, getWizardJavascriptSettingsPatch(options && options.javascriptStrategyChoice));
				const integrationSetup = getOptimalIntegrationPatch(options && options.plan);
				// Apply detected compatibility before any setup probe reads frontend HTML.
				Object.assign(mainPatch, integrationSetup.patch);
				extractOptimalPatchKeys(mainPatch, ['mediaUploadConversionEnabled', 'mediaUploadFormat', 'mediaOutputMode', 'mediaFallbackFormat']);
				const fontPatch = extractOptimalPatchKeys(mainPatch, ['googleFontsLocalOptimizationEnabled', 'fontMixCssBundleEnabled', 'fontMixCssBundleAsyncEnabled', 'delayIconFontsEnabled']);
				extractOptimalPatchKeys(mainPatch, ['woocommerceCartFragmentsSuppressEmptyEnabled', 'woocommerceCartFragmentsDelayEnabled', 'lazyMailerliteNonceEnabled']);
				const objectCacheBefore = getOptimalObjectCacheSnapshot();
				let firstResponse = null;
				await runConfigurationStep('settings', async () => {
					onProgress({ phase: 'settings', state: 'running', message: __('Applying recommended cache and frontend settings…', 'ultracache') });
					const cacheConflictStatus = await apiRequest('cache_conflicts_status', {
						pageCacheRequested: !!basePatch.pageCacheEnabled,
						objectCacheRequested: wizardObjectCacheChoice !== 'external',
					});
					if (cacheConflictStatus && cacheConflictStatus.blocked) {
						throw new Error(cacheConflictStatus.message || __('Another active cache plugin must be deactivated before UltraCache can continue.', 'ultracache'));
					}
					pushToast({ id: toastId, type: 'info', title: 'Setup Wizard', text: __("Saving recommended settings…", 'ultracache'), persistent: true });
					firstResponse = await saveOptimalSettingsPatch(mainPatch);
					setAdvancedForm((prev) => Object.assign({}, prev, {
						cacheFreshTtlMinutes: Object.prototype.hasOwnProperty.call(mainPatch, 'cacheFreshTtlMinutes') ? (settingsRef.current || {}).cacheFreshTtlMinutes : prev.cacheFreshTtlMinutes,
						cacheMaxStaleMinutes: Object.prototype.hasOwnProperty.call(mainPatch, 'cacheMaxStaleMinutes') ? (settingsRef.current || {}).cacheMaxStaleMinutes : prev.cacheMaxStaleMinutes,
					}));
					onProgress({ phase: 'settings', state: 'complete', message: __('Recommended cache and frontend settings saved.', 'ultracache') });
					pushToast({ id: toastId, type: 'success', title: 'Setup Wizard', text: __("Recommended settings saved.", 'ultracache'), persistent: true });
				}, true);

				const pageDeliveryContext = getOptimalPageDeliveryContext(options && options.plan, settingsRef.current || {});
				const selectedServices = options.services || null;
				let apacheStaticCapability = null;
				let pageDeliveryMode = 'php-early-cache';
				let pageDeliveryWarning = '';
				await runConfigurationStep('page_delivery', async () => {
					onProgress({ phase: 'page_delivery', state: 'running', message: __('Selecting the best available HTML delivery path…', 'ultracache') });
					if (selectedServices && !selectedServices.liteSpeedEnabled) {
						if ((settingsRef.current || {}).liteSpeedCacheEnabled || (settingsRef.current || {}).flushAllIncludeLiteSpeed) {
							await saveOptimalSettingsPatch({ liteSpeedCacheEnabled: false, flushAllIncludeLiteSpeed: false });
						}
					}

					if (selectedServices ? selectedServices.liteSpeedEnabled : pageDeliveryContext.liteSpeedDetected) {
						const liteSpeedPatch = {
							apacheStaticHtmlDeliveryEnabled: false,
							liteSpeedCacheEnabled: true,
							flushAllIncludeLiteSpeed: true,
						};
						await saveOptimalSettingsPatch(liteSpeedPatch);
						pageDeliveryMode = 'litespeed-native';
						onProgress({ phase: 'page_delivery', state: pageDeliveryContext.liteSpeedDetected ? 'complete' : 'warning', message: pageDeliveryContext.liteSpeedDetected
							? __('LiteSpeed origin detected; Native LiteSpeed HTML Cache enabled.', 'ultracache')
							: __('Native LiteSpeed HTML Cache configured as selected. The origin check has not confirmed a LiteSpeed server; native cache delivery remains unverified.', 'ultracache') });
					} else {
						const apacheStaticAlreadyEnabled = !!(settingsRef.current || {}).apacheStaticHtmlDeliveryEnabled;
						if (apacheStaticAlreadyEnabled) {
							pageDeliveryMode = 'apache-static-preserved';
							onProgress({ phase: 'page_delivery', state: 'complete', message: __('Apache Static HTML Delivery is already enabled; the existing verified delivery mode was preserved.', 'ultracache') });
						} else {
							try {
								// The setting owns capability detection. The wizard only asks the
								// Apache Static switch to enable itself and reports the result.
								await saveOptimalSettingsPatch({
									apacheStaticHtmlDeliveryEnabled: true,
									liteSpeedCacheEnabled: false,
								});
								pageDeliveryMode = 'apache-static';
								onProgress({ phase: 'page_delivery', state: 'complete', message: __('Apache-compatible static delivery verified by the Apache Static switch; Apache Static HTML Delivery enabled.', 'ultracache') });
							} catch (error) {
								pageDeliveryMode = 'php-early-cache';
								pageDeliveryWarning = error && error.message
									? error.message
									: __('Apache Static HTML Delivery could not be verified by its switch, so UltraCache PHP early cache will be used.', 'ultracache');
								onProgress({ phase: 'page_delivery', state: 'warning', message: pageDeliveryWarning });
							}
						}
					}
				});

				let varnishWarning = '';
				let varnishMode = 'not-detected';
				let varnishDiscovery = null;
				let varnishVerification = null;
				await runConfigurationStep('varnish', async () => {
					if (options.varnishConfigurationError) { throw options.varnishConfigurationError; }
					if (selectedServices && !selectedServices.varnishEnabled) {
						if ((settingsRef.current || {}).varnishCliEnabled || (settingsRef.current || {}).flushAllIncludeVarnish) {
							await saveOptimalSettingsPatch({ varnishCliEnabled: false, flushAllIncludeVarnish: false });
						}
						onProgress({ phase: 'varnish', state: 'complete', message: __('Varnish integration disabled by the setup selection; saved connection details preserved.', 'ultracache') });
						return;
					}
					const varnishContext = getOptimalVarnishContext(options && options.plan, settingsRef.current || {});
					const varnishSettingsBeforeDiscovery = getOptimalVarnishSettingsSnapshot(settingsRef.current || {});

					if (pageDeliveryContext.liteSpeedDetected && !selectedServices) {
						if (varnishContext.configured) {
							varnishMode = 'preserved-litespeed';
							onProgress({
								phase: 'varnish',
								state: 'complete',
								message: __('Existing Varnish configuration preserved; automatic Varnish setup is skipped on LiteSpeed.', 'ultracache'),
							});
						} else {
							varnishMode = 'not-detected';
						}
					} else {
						let shouldVerifyConfiguredVarnish = varnishContext.configured;
						if (shouldVerifyConfiguredVarnish) {
							onProgress({ phase: 'varnish', state: 'running', message: __('Verifying the existing Varnish integration…', 'ultracache') });
						}

						if (!shouldVerifyConfiguredVarnish) {
							let discoveryFoundVarnish = false;
							try {
								varnishDiscovery = await apiRequest('varnish_discover', { verifyCandidate: false, persistVerified: false });
								const discoveryStatus = String(varnishDiscovery && varnishDiscovery.status || '');
								if (varnishDiscovery && varnishDiscovery.success && !varnishDiscovery.requiresToken && varnishDiscovery.configuration) {
									discoveryFoundVarnish = true;
									varnishMode = 'discovered';
									onProgress({ phase: 'varnish', state: 'running', message: __('Varnish detected; verifying exact invalidation…', 'ultracache') });
									const candidatePatch = getOptimalVarnishCandidatePatch(varnishDiscovery.configuration);
									await saveSettingsPatch(Object.assign({}, candidatePatch, {
										varnishCliEnabled: false,
										flushAllIncludeVarnish: false,
									}));
									shouldVerifyConfiguredVarnish = true;
								} else if (varnishDiscovery && varnishDiscovery.requiresToken) {
									discoveryFoundVarnish = true;
									varnishMode = 'token-required';
									varnishWarning = String(varnishDiscovery.message || __('Varnish was detected, but automatic configuration requires a token or control key. Existing Varnish settings were left unchanged.', 'ultracache'));
								} else if (varnishDiscovery && varnishDiscovery.configuration) {
									discoveryFoundVarnish = true;
									varnishMode = 'unverified-candidate';
									varnishWarning = String(varnishDiscovery.message || __('A Varnish endpoint candidate was found, but exact invalidation could not be verified. Existing Varnish settings were left unchanged.', 'ultracache'));
								} else if (['varnish-not-detected', 'not-found', 'site-url-unavailable'].indexOf(discoveryStatus) !== -1 || (varnishDiscovery && varnishDiscovery.success === false && !varnishDiscovery.configuration)) {
									varnishMode = 'not-detected';
								}
							} catch (error) {
								if (discoveryFoundVarnish || varnishMode === 'discovered') {
									varnishMode = 'discovery-error';
									varnishWarning = error && error.message ? error.message : __('Varnish was detected, but automatic setup could not be completed. Existing Varnish settings were left unchanged.', 'ultracache');
								} else {
									// No Varnish evidence means no Varnish row in the wizard.
									varnishMode = 'not-detected';
									varnishWarning = '';
								}
							}
						}

						if (shouldVerifyConfiguredVarnish) {
							const verifyingDiscoveredCandidate = varnishMode === 'discovered';
							const reportDetection = state => {
								if (!options.verifiedVarnishResult && typeof options.onVarnishDetection === 'function') { options.onVarnishDetection(state); }
							};
							try {
								reportDetection({ starting: true, status: 'queued', message: __('Preparing Varnish capability detection…', 'ultracache') });
								varnishVerification = options.verifiedVarnishResult || await apiRequest('varnish_behavior_test', { diagnosticEnable: true }, {
									onProgress: job => { reportDetection(job); onProgress({ phase: 'varnish', state: 'running', message: job.message }); },
								});
								const verificationPayload = getVarnishVerificationPayload(varnishVerification);
								const verified = !!(verificationPayload && verificationPayload.verified && verificationPayload.exactInvalidationVerified);
								if (!verified) {
									throw Object.assign(new Error(verificationPayload && verificationPayload.message ? String(verificationPayload.message) : __('Varnish exact invalidation was not verified.', 'ultracache')), { data: verificationPayload || null });
								}
								await saveSettingsPatch({ varnishCliEnabled: true, flushAllIncludeVarnish: true });
								reportDetection({ status: 'done', message: verificationPayload.message || __('Capability detection completed.', 'ultracache'), result: verificationPayload });
								varnishMode = verifyingDiscoveredCandidate ? 'discovered-verified' : 'configured-verified';
								varnishWarning = '';
							} catch (error) {
								const payload = getVarnishVerificationPayload(error);
								varnishVerification = payload || varnishVerification;
								const verificationMessage = error && error.message ? error.message : __('Varnish capability verification failed.', 'ultracache');
								reportDetection({ status: 'failed', message: verificationMessage, result: payload });
								if (verifyingDiscoveredCandidate) {
									try {
										await saveSettingsPatch(varnishSettingsBeforeDiscovery);
										varnishWarning = __('The discovered Varnish candidate failed persisted capability verification, so the previous Varnish settings were restored.', 'ultracache') + ' ' + verificationMessage;
										varnishMode = 'discovered-verification-failed-restored';
									} catch (rollbackError) {
										throw new Error(__('The discovered Varnish candidate failed verification and the previous Varnish settings could not be restored.', 'ultracache') + ' ' + verificationMessage);
									}
								} else {
									varnishWarning = __('Varnish capability verification failed. Existing Varnish endpoint, secret, and enable-state settings were preserved.', 'ultracache') + ' ' + verificationMessage;
									varnishMode = 'configured-verification-failed-preserved';
								}
							}
						}

						if (selectedServices && selectedServices.varnishEnabled && varnishMode === 'not-detected') {
							varnishWarning = __('Varnish was selected, but no control endpoint was configured or discovered. Enter the connection settings in the service controls and retry detection.', 'ultracache');
						}
						if (varnishWarning) {
							onProgress({ phase: 'varnish', state: 'warning', message: varnishWarning });
						} else if (varnishMode === 'configured-verified') {
							onProgress({ phase: 'varnish', state: 'complete', message: __('Existing Varnish configuration preserved; exact invalidation verified and Flush All integration enabled.', 'ultracache') });
						} else if (varnishMode === 'discovered-verified') {
							onProgress({ phase: 'varnish', state: 'complete', message: __('Varnish detected; exact invalidation verified, configuration saved, and Flush All integration enabled.', 'ultracache') });
						}
					}
				});

				let warmScopeWarning = '';
				await runConfigurationStep('warm_scope', async () => {
					if (options && options.preserveWarmScope) {
						onProgress({ phase: 'warm_scope', state: 'complete', message: __('Wizard warm-up selections preserved.', 'ultracache') });
					} else {
						const warmScope = getOptimalWarmScopePatch(options && options.plan);
						onProgress({ phase: 'warm_scope', state: 'running', message: __('Configuring the recommended site warm-up scope…', 'ultracache') });
						if (warmScope.patch && Object.keys(warmScope.patch).length) {
							await saveOptimalSettingsPatch(warmScope.patch);
						}
						if (warmScope.menuRecommended) {
							const warmMessage = __('Primary menu, Depth 1, and recommended full-site warm-up sources configured.', 'ultracache');
							onProgress({ phase: 'warm_scope', state: 'complete', message: warmMessage });
							pushToast({ id: toastId, type: 'success', title: 'Setup Wizard', text: warmMessage, persistent: true });
						} else if (warmScope.sources.length) {
							warmScopeWarning = warmScope.menuStatus === 'ambiguous'
								? __('Recommended full-site warm-up sources were configured, but multiple assigned menus prevented automatic primary-menu selection. The existing menu selection was preserved.', 'ultracache')
								: __('Recommended full-site warm-up sources were configured. No assigned frontend menu was available, so the existing menu selection was preserved.', 'ultracache');
							onProgress({ phase: 'warm_scope', state: 'warning', message: warmScopeWarning });
							pushToast({ type: 'warning', title: __('Warm-up menu unchanged', 'ultracache'), text: warmScopeWarning });
						} else {
							warmScopeWarning = __('No deterministic site warm-up scope was available, so the existing warm-up scope was preserved.', 'ultracache');
							onProgress({ phase: 'warm_scope', state: 'warning', message: warmScopeWarning });
							pushToast({ type: 'warning', title: __('Warm-up scope unchanged', 'ultracache'), text: warmScopeWarning });
						}
					}
				});

				let compressionWarning = '';
				let compressionMode = 'unchanged';
				await runConfigurationStep('compression', async () => {
					onProgress({ phase: 'compression', state: 'running', message: __('Testing live HTML compression and selecting the correct delivery mode…', 'ultracache') });
					pushToast({ id: toastId, type: 'info', title: 'Setup Wizard', text: __('Testing HTML compression…', 'ultracache'), persistent: true });
					try {
						const compressionDecision = await detectOptimalHtmlCompression();
						compressionMode = compressionDecision.mode || 'unchanged';
						if (compressionDecision.determinate && compressionDecision.patch) {
							const current = settingsRef.current || {};
							const changed = !!current.gzipEnabled !== !!compressionDecision.patch.gzipEnabled
								|| !!current.brotliEnabled !== !!compressionDecision.patch.brotliEnabled;
							if (changed) {
								await saveOptimalSettingsPatch(compressionDecision.patch);
							}
							onProgress({ phase: 'compression', state: 'complete', message: compressionDecision.message || __('HTML compression configured.', 'ultracache') });
							pushToast({ id: toastId, type: 'success', title: 'Setup Wizard', text: compressionDecision.message || __('HTML compression configured.', 'ultracache'), persistent: true });
						} else {
							compressionWarning = compressionDecision.message || __('HTML compression was not changed because the live probe was inconclusive.', 'ultracache');
							onProgress({ phase: 'compression', state: 'warning', message: compressionWarning });
							pushToast({ type: 'warning', title: __('HTML Compression unchanged', 'ultracache'), text: compressionWarning });
						}
					} catch (error) {
						compressionWarning = error && error.message ? error.message : __('HTML compression capability detection failed.', 'ultracache');
						onProgress({ phase: 'compression', state: 'warning', message: compressionWarning });
						pushToast({ type: 'warning', title: __('HTML Compression unchanged', 'ultracache'), text: compressionWarning });
					}
				});

				let objectCachePatch = {};
				let objectCacheWarning = '';
				await runConfigurationStep('object_cache', async () => {
					if (options.objectCacheConfigurationError) { throw options.objectCacheConfigurationError; }
					const planCapabilities = options && options.plan && options.plan.capabilities && typeof options.plan.capabilities === 'object' ? options.plan.capabilities : {};
					const planObjectCache = planCapabilities.objectCache && typeof planCapabilities.objectCache === 'object' ? planCapabilities.objectCache : {};
					const objectCacheRecommendation = options && options.plan && options.plan.recommendations && options.plan.recommendations.objectCache && typeof options.plan.recommendations.objectCache === 'object'
						? options.plan.recommendations.objectCache
						: {};
					const skipUltraCacheObjectCache = String(options && options.objectCacheBackend || '').toLowerCase() === 'external';
					const requestedObjectCacheBackend = ['redis', 'apcu', 'sqlite', 'disk'].indexOf(String(options && options.objectCacheBackend || '').toLowerCase()) !== -1
						? String(options.objectCacheBackend).toLowerCase()
						: '';
					const requestedBackendChangesCurrent = !!requestedObjectCacheBackend && (!objectCacheBefore.objectCacheEnabled || String(objectCacheBefore.objectCacheBackend || '').toLowerCase() !== requestedObjectCacheBackend);
					const preserveExistingObjectCache = !requestedBackendChangesCurrent && (!!objectCacheRecommendation.preserveExisting || !!planObjectCache.configured || !!objectCacheBefore.objectCacheEnabled);
					const objectCacheManagedByUltraCache = Object.prototype.hasOwnProperty.call(objectCacheRecommendation, 'managedByUltraCache')
						? !!objectCacheRecommendation.managedByUltraCache
						: !!objectCacheBefore.objectCacheEnabled;

					try {
						if (skipUltraCacheObjectCache) {
							onProgress({ phase: 'object_cache', state: 'running', message: __('Leaving Object Cache management outside UltraCache…', 'ultracache') });
							await saveOptimalSettingsPatch({ objectCacheEnabled: false });
							onProgress({ phase: 'object_cache', state: 'complete', message: __('UltraCache Object Cache is not managing object-cache.php.', 'ultracache') });
						} else if (preserveExistingObjectCache && !objectCacheManagedByUltraCache) {
							onProgress({ phase: 'object_cache', state: 'complete', message: __('Existing external Object Cache configuration preserved without modification.', 'ultracache') });
						} else {
							let verificationPatch = objectCacheBefore;
							if (preserveExistingObjectCache) {
								onProgress({ phase: 'object_cache', state: 'running', message: __('Preserving the existing Object Cache configuration…', 'ultracache') });
							} else {
								onProgress({ phase: 'object_cache', state: 'running', message: requestedObjectCacheBackend ? __('Applying the Object Cache backend selected in the Wizard…', 'ultracache') : __('Detecting the best Object Cache backend…', 'ultracache') });
								objectCachePatch = options.objectCacheConnectionSaved && requestedObjectCacheBackend
									? { objectCacheEnabled: true, objectCacheBackend: requestedObjectCacheBackend }
									: await getOptimalObjectCachePatch(Object.assign({}, settingsRef.current || {}, basePatch), requestedObjectCacheBackend);
							if (Object.keys(objectCachePatch).length) { await saveOptimalSettingsPatch(objectCachePatch, false); }
								verificationPatch = objectCachePatch;
							}
							try {
								onProgress({ phase: 'object_cache', state: 'running', message: __('Object Cache settings applied. Checking runtime payload storage…', 'ultracache') });
								await verifyOptimalObjectCacheConfiguration(verificationPatch);
								onProgress({ phase: 'object_cache', state: 'complete', message: preserveExistingObjectCache ? __('Existing Object Cache configuration preserved and runtime-verified.', 'ultracache') : __('Object Cache configured and runtime-verified.', 'ultracache') });
							} catch (error) {
								objectCacheWarning = __('Object Cache settings applied; runtime verification needs review. ', 'ultracache') + String(error && error.message || error);
								recordDiagnostic('object_cache', error);
								onProgress({ phase: 'object_cache', state: 'warning', message: objectCacheWarning });
								pushToast({ type: 'warning', title: __('Object Cache verification', 'ultracache'), text: objectCacheWarning });
							}
						}
					} catch (error) {
						objectCacheWarning = __('Object Cache configuration did not complete. ', 'ultracache') + String(error && error.message || error);
						recordFailure('object_cache', error);
						onProgress({ phase: 'object_cache', state: 'warning', message: objectCacheWarning });
						pushToast({ type: 'warning', title: __('Object Cache needs attention', 'ultracache'), text: objectCacheWarning });
					}
				});

				let mediaWarning = '';
				let mediaMode = 'unchanged';
				await runConfigurationStep('media', async () => {
					onProgress({ phase: 'media', state: 'running', message: __('Testing AVIF/WebP conversion and selecting the optimal image formats…', 'ultracache') });
					pushToast({ id: toastId, type: 'info', title: 'Setup Wizard', text: __('Testing Media Library image conversion…', 'ultracache'), persistent: true });
					try {
						const mediaReport = await apiRequest('media_conversion_test_run', {});
						if (mediaReport && mediaReport.applicable === false) {
							mediaMode = 'not-applicable';
							onProgress({ phase: 'media', state: 'complete', message: mediaReport.message });
							pushToast({ type: 'info', title: __('Media formats unchanged', 'ultracache'), text: mediaReport.message });
							return;
						}
						const mediaDecision = getOptimalMediaDecision(mediaReport);
						mediaMode = mediaDecision.mode || 'unchanged';
						if (mediaDecision.determinate && mediaDecision.patch) {
							await saveOptimalSettingsPatch(mediaDecision.patch);
							const mediaState = mediaMode === 'conversion-off' ? 'warning' : 'complete';
							onProgress({ phase: 'media', state: mediaState, message: mediaDecision.message });
							pushToast({ type: mediaState === 'complete' ? 'success' : 'warning', title: __('Media setup', 'ultracache'), text: mediaDecision.message });
						} else {
							mediaWarning = mediaDecision.message;
							onProgress({ phase: 'media', state: 'warning', message: mediaWarning });
							pushToast({ type: 'warning', title: __('Media formats unchanged', 'ultracache'), text: mediaWarning });
						}
					} catch (error) {
						mediaWarning = error && error.message ? error.message : __('Image conversion validation failed, so the existing image-format settings were preserved.', 'ultracache');
						onProgress({ phase: 'media', state: 'warning', message: mediaWarning });
						pushToast({ type: 'warning', title: __('Media formats unchanged', 'ultracache'), text: mediaWarning });
					}
				});

				let queryAllowlistWarning = '';
				await runConfigurationStep('query_allowlist', async () => {
					onProgress({ phase: 'query_allowlist', state: 'running', message: __('Populating the Query-string args whitelist with the existing detection flow…', 'ultracache') });
					try {
						const currentQueryAllowlist = String(settingsRef.current && settingsRef.current.cacheQueryStringAllowlist || '');
						const populatedQueryAllowlist = await populateQueryStringAllowlist(currentQueryAllowlist);
						if (populatedQueryAllowlist === null) {
							throw new Error(__('Query-string args whitelist population failed.', 'ultracache'));
						}
						await saveOptimalSettingsPatch({ cacheQueryStringAllowlist: String(populatedQueryAllowlist || '') });
						onProgress({ phase: 'query_allowlist', state: 'complete', message: __('Query-string args whitelist processed with Populate and saved.', 'ultracache') });
					} catch (error) {
						queryAllowlistWarning = error && error.message ? error.message : __('Query-string args whitelist could not be populated.', 'ultracache');
						onProgress({ phase: 'query_allowlist', state: 'warning', message: queryAllowlistWarning });
					}
				});

				let fontsWarning = '';
				await runConfigurationStep('fonts', async () => {
					const fontWarnings = [];
					onProgress({ phase: 'fonts', state: 'running', message: __('Enabling the recommended font optimization settings…', 'ultracache') });
					const fontSettingsPatch = Object.assign({}, fontPatch);
					Object.keys(fontSettingsPatch).forEach(key => { if ((settingsRef.current || {})[key] === fontSettingsPatch[key]) { delete fontSettingsPatch[key]; } });
					try {
						if (Object.keys(fontSettingsPatch).length) { await saveOptimalSettingsPatch(fontSettingsPatch); }
					} catch (error) {
						recordFailure('fonts', error);
						fontWarnings.push(String(error && error.message || error));
					}

					if (fontPatch.googleFontsLocalOptimizationEnabled && typeof runGoogleFontsLocalOptimizationEnableEffects === 'function') {
						try {
							await runGoogleFontsLocalOptimizationEnableEffects();
						} catch (error) {
							recordDiagnostic('fonts', error);
							fontWarnings.push(error && error.message ? String(error.message) : __('Google Fonts cache rebuild did not complete.', 'ultracache'));
						}
					}
					if (fontPatch.delayIconFontsEnabled && typeof runDelayIconFontsEnableEffects === 'function') {
						try {
							const iconResult = await runDelayIconFontsEnableEffects({ persistImmediately: true });
							if (!iconResult || Math.max(0, Number(iconResult.detected || 0)) === 0) {
								fontWarnings.push(__('No likely icon font patterns were detected on the front page.', 'ultracache'));
							}
						} catch (error) {
							recordDiagnostic('fonts', error);
							fontWarnings.push(error && error.message ? String(error.message) : __('Icon-font pattern detection did not complete.', 'ultracache'));
						}
					}

					if (fontWarnings.length) {
						fontsWarning = fontWarnings.join(' ');
						onProgress({ phase: 'fonts', state: 'warning', message: fontsWarning });
					} else {
						onProgress({ phase: 'fonts', state: 'complete', message: __('Local Google Fonts optimization, generated Font-Mix bundling, and icon-font delay are enabled and prepared.', 'ultracache') });
					}
				});

				await runConfigurationStep('integrations', async () => {
					onProgress({ phase: 'integrations', state: 'running', message: __('Applying plugin-specific optimizations only where the integration is detected…', 'ultracache') });
					const integrationPatch = Object.assign({}, integrationSetup.patch);
					Object.keys(integrationPatch).forEach(key => { if ((settingsRef.current || {})[key] === integrationPatch[key]) { delete integrationPatch[key]; } });
					try {
						if (Object.keys(integrationPatch).length) { await saveOptimalSettingsPatch(integrationPatch); }
						const integrationMessage = (integrationSetup.wooActive ? __('WooCommerce empty-cart suppression enabled.', 'ultracache') : __('WooCommerce optimization not applicable.', 'ultracache'))
							+ ' ' + (integrationSetup.mailerliteActive ? __('MailerLite lazy nonce refresh enabled.', 'ultracache') : __('MailerLite optimization not applicable.', 'ultracache'))
							+ (integrationSetup.enabledLabels.length ? ' ' + __('Enabled compatibility controls:', 'ultracache') + ' ' + integrationSetup.enabledLabels.join(', ') + '.' : '');
						onProgress({ phase: 'integrations', state: 'complete', message: integrationMessage });
					} catch (error) {
						recordFailure('integrations', error);
						onProgress({ phase: 'integrations', state: 'warning', message: String(error && error.message || error) });
					}
				});

				onProgress({ phase: 'complete', state: failures.length ? 'warning' : 'complete', message: failures.length ? __('Configuration has unfinished steps. Independent setup work continued.', 'ultracache') : __('Recommended configuration applied.', 'ultracache') });
				return { success: !failures.length, failures, diagnostics, configurationSteps, configurationChanged, hasWarnings: Object.values(configurationSteps).some(step => step.state === 'warning'), firstResponse: firstResponse, pageDeliveryMode: pageDeliveryMode, pageDeliveryWarning: pageDeliveryWarning, apacheStaticCapability: apacheStaticCapability, varnishMode: varnishMode, varnishWarning: varnishWarning, varnishDiscovery: varnishDiscovery, varnishVerification: varnishVerification, objectCacheWarning: objectCacheWarning, compressionWarning: compressionWarning, warmScopeWarning: warmScopeWarning, mediaWarning: mediaWarning, queryAllowlistWarning: queryAllowlistWarning, fontsWarning: fontsWarning, compressionMode: compressionMode, mediaMode: mediaMode };
			}, {
				processingText: 'Preparing recommended configuration…',
				resultType: result => result && result.success === false ? 'error' : 'success',
				successText: (result) => result && result.success === false ? 'Setup Wizard configuration has unfinished steps.' : result && (result.hasWarnings || result.pageDeliveryWarning || result.varnishWarning || result.objectCacheWarning || result.compressionWarning || result.warmScopeWarning || result.mediaWarning || result.queryAllowlistWarning || result.fontsWarning) ? 'Setup Wizard completed with warnings.' : 'Setup Wizard configuration applied.',
				failedText: 'Setup Wizard failed.',
			});
		}

		function updateAdvancedField(key, value) {
			setAdvancedForm((prev) => Object.assign({}, prev, { [key]: value }));
		}

		async function saveAdvancedSettings() {
			return enqueueUiOperation('advanced_settings_save', 'Save advanced settings', async () => {
				const formSnapshot = Object.assign({}, advancedForm || {});
				const patch = {
					cacheCleanupIntervalHours: Number(formSnapshot.cacheCleanupIntervalHours || 24),
					cssBundleCleanupGraceMode: formSnapshot.cssBundleCleanupGraceMode || 'automatic',
					cssBundleCleanupGraceHours: formSnapshot.cssBundleCleanupGraceHours ?? 48,
					cssBundleCleanupDeleteLimit: formSnapshot.cssBundleCleanupDeleteLimit ?? 60,
					cronWarmPagesPerMinute: Number(formSnapshot.cronWarmPagesPerMinute || 0),
					scheduledWarmLimit: Number(formSnapshot.scheduledWarmLimit || 1),
					cacheFreshTtlMinutes: Number(formSnapshot.cacheFreshTtlMinutes || 1440),
					cacheMaxStaleMinutes: Number(formSnapshot.cacheMaxStaleMinutes || 2880),
				};
				const response = await saveSettingsPatch(patch);
				if (response && response.settings) {
					setAdvancedForm((prev) => Object.assign({}, prev, {
						cacheCleanupIntervalHours: response.settings.cacheCleanupIntervalHours || prev.cacheCleanupIntervalHours,
						cssBundleCleanupGraceMode: response.settings.cssBundleCleanupGraceMode || prev.cssBundleCleanupGraceMode,
						cssBundleCleanupGraceHours: typeof response.settings.cssBundleCleanupGraceHours === 'undefined' ? prev.cssBundleCleanupGraceHours : response.settings.cssBundleCleanupGraceHours,
						cssBundleCleanupDeleteLimit: typeof response.settings.cssBundleCleanupDeleteLimit === 'undefined' ? prev.cssBundleCleanupDeleteLimit : response.settings.cssBundleCleanupDeleteLimit,
						cronWarmPagesPerMinute: typeof response.settings.cronWarmPagesPerMinute === 'undefined' ? prev.cronWarmPagesPerMinute : response.settings.cronWarmPagesPerMinute,
						scheduledWarmLimit: typeof response.settings.scheduledWarmLimit === 'undefined' ? prev.scheduledWarmLimit : response.settings.scheduledWarmLimit,
						cacheFreshTtlMinutes: response.settings.cacheFreshTtlMinutes || prev.cacheFreshTtlMinutes,
						cacheMaxStaleMinutes: response.settings.cacheMaxStaleMinutes || prev.cacheMaxStaleMinutes,
					}));
				}
				return response;
			}, { processingText: 'Processing advanced settings save…', successText: 'Advanced settings saved.', failedText: 'Failed to save advanced settings.' });
		}

		function reportSettingsTransferError(action, error) {
			const message = error && error.message ? error.message : 'Settings transfer failed.';
			let entry;
			try {
				entry = admin.get('core').reportNonFatalAdminError('settings.' + action, error, { severity: 'error' });
			} catch (diagnosticError) { /* Diagnostic recording must not suppress the visible failure. */ }
			pushToast({
				historyEventId: entry && entry.eventId,
				type: 'error',
				title: action === 'export' ? __('Settings export failed', 'ultracache') : __('Settings import failed', 'ultracache'),
				text: message,
			});
		}

		function exportSettingsFile() {
			try {
				const payload = buildSettingsExportPayload(settings, initialDefaults);
				const stamp = new Date().toISOString().replace(/[:.]/g, '-');
				const filename = 'ultracache-settings-' + (ultracache.version || 'export') + '-' + stamp + '.json';
				triggerFileDownload(filename, JSON.stringify(payload, null, 2), 'application/json');
				pushToast({ type: 'success', text: __("Settings exported.", 'ultracache') });
			} catch (error) {
				reportSettingsTransferError('export', error);
			}
		}

		function openImportSettingsDialog() {
			if (busy || !importFileInputRef.current) {
				return;
			}

			importFileInputRef.current.value = '';
			importFileInputRef.current.click();
		}

		async function importSettingsFile(event) {
			const input = event && event.target ? event.target : null;
			const file = input && input.files && input.files[0] ? input.files[0] : null;
			if (!file || busy) {
				return;
			}

			setBusy(true);
			let stage = 'read';
			try {
				const rawText = await file.text();
				stage = 'parse';
				const parsed = JSON.parse(rawText);
				stage = 'settings';
				const importedSettings = getTransferableSettingsFromImport(parsed, initialDefaults);
				stage = 'save';
				await saveSettingsPatch(importedSettings, { fullReplace: true });

				pushToast({ type: 'success', text: 'Settings imported from ' + file.name + '.' });
			} catch (error) {
				if (stage === 'parse' && error instanceof SyntaxError) {
					// Native JSON errors may quote file contents, including credentials.
					const position = error.message.match(/\(line \d+ column \d+\)|position \d+/i);
					error = new SyntaxError(__('Invalid JSON in settings file.', 'ultracache') + (position ? ' ' + position[0] : ''));
				}
				reportSettingsTransferError('import.' + stage, error);
			} finally {
				if (input) {
					input.value = '';
				}
				setBusy(false);
			}
		}

		async function resetSettingsToDefaults() {
			if (busy) {
				return;
			}

			const defaultsPayload = initialDefaults && typeof initialDefaults === 'object' ? initialDefaults : {};
			if (!Object.keys(defaultsPayload).length) {
				pushToast({ type: 'error', text: __("Default settings are not available in this build.", 'ultracache') });
				return;
			}

			const confirmed = window.confirm('Reset all UltraCache settings to defaults? This also clears saved Redis and Varnish secrets.');
			if (!confirmed) {
				return;
			}

			setBusy(true);
			try {
				const resetPayload = Object.assign({}, defaultsPayload, {
					redisPassword: '', varnishCliKey: '',
					clearRedisPassword: true, clearVarnishCliKey: true,
				});
				const response = await saveSettingsPatch(resetPayload, { fullReplace: true });
				setInspectResult(null);
				pushToast({ type: 'success', text: __("UltraCache settings were reset to defaults, including visible safeguard lists.", 'ultracache') });
			} catch (error) {
				pushToast({ type: 'error', text: error && error.message ? error.message : 'Failed to reset UltraCache settings.' });
			} finally {
				setBusy(false);
			}
		}

		return {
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
		};
	}

	admin.define('dashboardSettingsActions', { createDashboardSettingsActions });
})(window);
