(function () {
	'use strict';

	if (window.__ultracacheDelayLoader) {
		return;
	}

	window.__ultracacheDelayLoader = 1;

	var config = window.ultracacheDelayedJsLoaderConfig || {};
	var relief = !!config.relief;
	var autoEvents = Array.isArray(config.autoEvents) ? config.autoEvents : [];
	var autoAfterLoad = !!config.autoAfterLoad;
	var autoTimerEnabled = config.autoTimerEnabled !== false;
	var autoDelayMs = typeof config.autoDelayMs === 'number' ? config.autoDelayMs : parseInt(config.autoDelayMs || 50, 10);
	var minimumReleaseMs = typeof config.minimumReleaseMs === 'number' ? config.minimumReleaseMs : parseInt(config.minimumReleaseMs || 0, 10);
	var runtimeScanInfiniteTriggerMs = typeof config.runtimeScanInfiniteTriggerMs === 'number' ? config.runtimeScanInfiniteTriggerMs : parseInt(config.runtimeScanInfiniteTriggerMs || 0, 10);
	var firstPartyParallelExecution = !!config.firstPartyParallelExecution;
	var thirdPartyParallelExecution = !!config.thirdPartyParallelExecution;
	var orderedFetchEnabled = config.orderedFetchEnabled !== false;
	var allDone = false;
	var interactionTriggerPending = false;
	var interactionReleaseInProgress = false;
	var fullTriggerPending = false;
	var firstPartyLaneCompleted = false;
	var fullRunCompleted = false;
	var interactionWaitForFullRun = false;
	var pendingInteractionReplay = null;
	var replayDispatchInProgress = false;
	var interactionCaptureTimer = null;
	var started = Date.now ? Date.now() : 0;
	var readyActive = false;
	var readyHooked = false;
	var readyHookTarget = null;
	var readyQueue = [];
	var readySourceNodes = new WeakMap();
	var activeReadySource = null;
	var interactionReadinessTimer = null;
	var readyOriginal = null;
	var readyThenHooked = false;
	var readyThenTarget = null;
	var readyThenOriginal = null;
	// Reservations cover in-flight/scheduled and successful executions. Only a
	// definitive native failure releases its exact token.
	var executedScriptKeys = Object.create(null);
	var skippedDetached = 0;
	var skippedDuplicate = 0;
	var delayedPreDependencyInlinesByHandle = Object.create(null);
	var preDependencyInlineCompleted = 0;
	var scriptExecutionSequence = 0;
	var scriptReleaseFailures = 0;
	var dynamicScriptFinder = window.__ultracacheDynamicScriptFinderV31211 || null;
	var dynamicBootstrapFlushReady = false;
	var dynamicBootstrapFullRequestPending = false;
	var dynamicBootstrapInteractionPending = false;
	var minimumInteractionRequestPending = false;
	var minimumFullRequestPending = false;
	var minimumGateTimer = null;
	var pendingScriptAdmissions = 0;
	var anonymousFamilySequence = 0;
	var parallelFamilyOwners = Object.create(null);
	var parallelHandleOwners = Object.create(null);
	var parallelResourceOwners = Object.create(null);
	var parallelSerialOwners = Object.create(null);
	var parallelOwners = [];
	var parallelPumps = [];
	var parallelWaiters = [];
	var parallelDeclarationDepth = 0;
	var parallelReadinessTimer = null;

	function setDynamicScriptFinderReleasePhase(phase) {
		if (!dynamicScriptFinder || typeof dynamicScriptFinder.setReleasePhase !== 'function') {
			return;
		}
		try {
			dynamicScriptFinder.setReleasePhase(phase);
		} catch (e) {}
	}

	function decodeBase64Json(raw) {
		raw = String(raw || '').trim();
		if (!raw) {
			return {};
		}
		try {
			raw = raw.replace(/-/g, '+').replace(/_/g, '/');
			while (raw.length % 4) {
				raw += '=';
			}
			var binary = atob(raw);
			var json = binary;
			if (typeof window.TextDecoder === 'function' && typeof window.Uint8Array === 'function') {
				var bytes = new window.Uint8Array(binary.length);
				for (var i = 0; i < binary.length; i++) {
					bytes[i] = binary.charCodeAt(i);
				}
				json = new window.TextDecoder('utf-8').decode(bytes);
			} else {
				try {
					json = decodeURIComponent(Array.prototype.map.call(binary, function (ch) {
						return '%' + ('00' + ch.charCodeAt(0).toString(16)).slice(-2);
					}).join(''));
				} catch (e) {}
			}
			var parsed = JSON.parse(json);
			return parsed && typeof parsed === 'object' ? parsed : {};
		} catch (e) {
			return {};
		}
	}

	var runtimeScript = document.currentScript;
	var dynamicPolicy = decodeBase64Json(runtimeScript && runtimeScript.getAttribute('data-ultracache-js-policy') || config.dynamicPolicyEncoded || '');
	var dynamicPolicyFlags = dynamicPolicy && typeof dynamicPolicy.flags === 'object' ? dynamicPolicy.flags : {};
	var dynamicPolicyPatterns = dynamicPolicy && typeof dynamicPolicy.patterns === 'object' ? dynamicPolicy.patterns : {};
	var dynamicPolicyRules = Array.isArray(dynamicPolicy.rules) ? dynamicPolicy.rules : [];

	function normalizeDynamicPatternList(list) {
		var seen = Object.create(null);
		return (Array.isArray(list) ? list : []).map(function (item) {
			return String(item || '').trim().toLowerCase();
		}).filter(function (item) {
			if (!item || seen[item]) {
				return false;
			}
			seen[item] = 1;
			return true;
		});
	}

	var dynamicNativePatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.native);
	var dynamicDeferPatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.defer);
	var dynamicSafePatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.safe);
	var dynamicFunctionalPatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.functional);
	var dynamicNonCriticalPatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.nonCritical);
	var dynamicCriticalChainPatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.criticalChain);
	var dynamicRealCookieBannerInfrastructurePatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.realCookieBannerInfrastructure);
	var dynamicComplianzInfrastructurePatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.complianzInfrastructure);
	var dynamicElementorProtectedPaths = normalizeDynamicPatternList(dynamicPolicyPatterns.elementorProtectedPaths);
	var dynamicSliderProtectedPatterns = normalizeDynamicPatternList(dynamicPolicyPatterns.sliderProtected);

	if (!isFinite(autoDelayMs) || autoDelayMs < 0) {
		autoDelayMs = 50;
	}

	if (!isFinite(minimumReleaseMs) || minimumReleaseMs < 0) {
		minimumReleaseMs = 0;
	}

	if (!isFinite(runtimeScanInfiniteTriggerMs) || runtimeScanInfiniteTriggerMs < 0) {
		runtimeScanInfiniteTriggerMs = 0;
	}

	function root() {
		return document.documentElement || document.body || document.head;
	}

	function mark(key, value) {
		try {
			var target = root();
			if (target) {
				target.setAttribute('data-ultracache-delay-' + key, String(value));
			}
		} catch (e) {}
	}

	/*
	 * 3.12.12 Minimum Delay Release. This is deliberately a gate, not a
	 * second release trigger. Existing Auto Release and interaction code still
	 * generate requests exactly as before; requests arriving before the minimum
	 * page-age threshold are retained and resumed when the gate opens.
	 */
	function pageNavigationStartMs() {
		try {
			if (window.performance) {
				if (typeof window.performance.timeOrigin === 'number' && isFinite(window.performance.timeOrigin) && window.performance.timeOrigin > 0) {
					return window.performance.timeOrigin;
				}
				if (window.performance.timing && typeof window.performance.timing.navigationStart === 'number' && window.performance.timing.navigationStart > 0) {
					return window.performance.timing.navigationStart;
				}
			}
		} catch (e) {}
		return started;
	}

	var minimumReleaseAtMs = pageNavigationStartMs() + minimumReleaseMs;

	function minimumReleaseRemainingMs() {
		if (minimumReleaseMs <= 0) {
			return 0;
		}
		var now = Date.now ? Date.now() : started;
		return Math.max(0, minimumReleaseAtMs - now);
	}

	function flushMinimumReleaseGate() {
		minimumGateTimer = null;
		var remaining = minimumReleaseRemainingMs();
		if (remaining > 0) {
			minimumGateTimer = setTimeout(flushMinimumReleaseGate, remaining);
			return;
		}

		mark('minimum-gate-open', '1');
		var interactionPending = minimumInteractionRequestPending;
		var fullPending = minimumFullRequestPending;
		minimumInteractionRequestPending = false;
		minimumFullRequestPending = false;
		mark('minimum-interaction-pending', '0');
		mark('minimum-full-pending', '0');
		mark('minimum-remaining-ms', '0');

		// Preserve the established interaction-first semantics. If Auto Release
		// also requested the full queue while the gate was closed, triggerAll()
		// observes interactionReleaseInProgress and queues the full run behind it.
		if (interactionPending) {
			startInteractionRelease();
		}
		if (fullPending) {
			triggerAll();
		}
		scheduleInteractionReadiness();
	}

	function holdForMinimumRelease(kind) {
		var remaining = minimumReleaseRemainingMs();
		if (remaining <= 0) {
			return false;
		}

		if (kind === 'interaction') {
			minimumInteractionRequestPending = true;
			mark('minimum-interaction-pending', '1');
		} else {
			minimumFullRequestPending = true;
			mark('minimum-full-pending', '1');
		}
		mark('minimum-gate-open', '0');
		mark('minimum-remaining-ms', Math.ceil(remaining));

		if (minimumGateTimer === null) {
			minimumGateTimer = setTimeout(flushMinimumReleaseGate, remaining);
		}
		return true;
	}


	function queryDelayedScripts() {
		return Array.prototype.slice.call(
			document.querySelectorAll('script[type="text/ultracache-delayed-js"][data-ultracache-src],script[type="text/ultracache-delayed-js"][data-ultracache-inline="1"]')
		).filter(function (node) {
			var runtimeLane = node && node.getAttribute ? String(node.getAttribute('data-ultracache-runtime-lane') || '').toLowerCase() : '';
			return !runtimeLane || runtimeLane === 'delay' || runtimeLane === 'pending';
		});
	}

	function ultracacheData(node, attr) {
		var value = node && node.getAttribute ? node.getAttribute('data-ultracache-' + attr) : '';
		return value || '';
	}

	function scheduleInteractionReadiness() {
		if (interactionReadinessTimer !== null) { return; }
		var early = window.__ultracacheDelayedJsEarlyInteractionV125;
		if (!early || !early.notification || !early.notification.pending()) { return; }
		interactionReadinessTimer = setTimeout(function () {
			interactionReadinessTimer = null;
			if (holdForMinimumRelease('interaction')) { return; }
			deliverQueueReadyInteractions();
		}, 0);
	}

	function deliverQueueReadyInteractions() {
		var early = window.__ultracacheDelayedJsEarlyInteractionV125;
		if (!early || !early.notification) { return; }
		// The browser's completed functional queue is the readiness signal.
		// Handler internals and predicted source ownership are not required.
		if ((!firstPartyLaneCompleted && !fullRunCompleted) || readyActive || readyQueue.length) { return; }
		early.notification.deliver();
	}


	var earlyNotification = window.__ultracacheDelayedJsEarlyInteractionV125;
	if (earlyNotification && earlyNotification.notification && earlyNotification.notification.setPendingCallback) {
		earlyNotification.notification.setPendingCallback(scheduleInteractionReadiness);
	}

	var inlineRegistryCache = null;
	var inlineRegistryManifest = null;
	var inlineRegistryText = '';
	var pendingInlineRegistry = [];
	var pendingFullCompletion = null;
	var inlineRegistryObserver = null;

	function readInlineRegistry(key) {
		var published = window.__ultracacheInlineRegistryV1;
		if (published && published.entries && published.entries[key] && typeof published.entries[key].code === 'string') {
			return published;
		}

		var manifest = document.getElementById('ultracache-inline-registry-v1');
		if (!manifest) {
			return null;
		}
		var text = manifest.textContent || '{}';
		if (manifest === inlineRegistryManifest && text === inlineRegistryText) {
			return inlineRegistryCache;
		}
		inlineRegistryManifest = manifest;
		inlineRegistryText = text;
		inlineRegistryCache = null;
		try {
			var parsed = JSON.parse(text);
			if (!parsed || typeof parsed !== 'object' || !parsed.entries || typeof parsed.entries !== 'object') {
				return null;
			}
			inlineRegistryCache = parsed;
			window.__ultracacheInlineRegistryV1 = parsed;
			return inlineRegistryCache;
		} catch (e) {
			return null;
		}
	}

	function inlineRegistryEntry(node) {
		var key = ultracacheData(node, 'inline-registry-key');
		if (!key) {
			return null;
		}
		var registry = readInlineRegistry(key);
		return registry && registry.entries && registry.entries[key] ? registry.entries[key] : null;
	}

	function inlineNodeCode(node) {
		var entry = inlineRegistryEntry(node);
		if (entry && typeof entry.code === 'string') {
			return entry.code;
		}
		return String(node && node.textContent || '');
	}

	function updatePendingInlineRegistry() {
		mark('inline-registry-pending-count', pendingInlineRegistry.length);
		if (pendingInlineRegistry.length) {
			if (allDone && !fullRunCompleted) {
				mark('all-done', 'pending-inline-registry');
			}
			return;
		}
		if (inlineRegistryObserver) { inlineRegistryObserver.disconnect(); inlineRegistryObserver = null; }
		window.removeEventListener('ultracache:inline-registry-ready', retryPendingInlineRegistry);
		document.removeEventListener('DOMContentLoaded', retryPendingInlineRegistry);
		if (allDone && !fullRunCompleted) { mark('all-done', '0'); }
	}

	function retryPendingInlineRegistry() {
		pendingInlineRegistry.slice().forEach(function (item) {
			var entry = inlineRegistryEntry(item.node);
			var detached = !nodeIsConnected(item.node) || !item.node.parentNode;
			if (!detached && (!entry || typeof entry.code !== 'string')) { return; }
			var index = pendingInlineRegistry.indexOf(item);
			if (index === -1) { return; }
			pendingInlineRegistry.splice(index, 1);
			item.node.removeAttribute('data-ultracache-inline-registry-pending');
			updatePendingInlineRegistry();
			loadInline(item.node, function (status) {
				item.callbacks.forEach(function (done) { done(status); });
				if (!pendingInlineRegistry.length && pendingFullCompletion) {
					var complete = pendingFullCompletion;
					pendingFullCompletion = null;
					complete();
				}
			}, item.mode);
		});
	}

	function waitForInlineRegistry(node, done, mode) {
		var item = null;
		for (var i = 0; i < pendingInlineRegistry.length; i++) {
			if (pendingInlineRegistry[i].node === node) { item = pendingInlineRegistry[i]; break; }
		}
		if (!item) {
			item = { node: node, mode: mode, callbacks: [] };
			pendingInlineRegistry.push(item);
		}
		if (item.callbacks.indexOf(done) === -1) { item.callbacks.push(done); }
		node.setAttribute('data-ultracache-inline-registry-pending', '1');
		setScriptLoadState(node, 'registry-pending');
		updatePendingInlineRegistry();
		window.addEventListener('ultracache:inline-registry-ready', retryPendingInlineRegistry);
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', retryPendingInlineRegistry, { once: true });
		}
		if (!inlineRegistryObserver && typeof window.MutationObserver === 'function') {
			inlineRegistryObserver = new window.MutationObserver(retryPendingInlineRegistry);
			inlineRegistryObserver.observe(document.documentElement || document, { childList: true, subtree: true, characterData: true });
		}

	}

	function normalizeDelayedHandle(value) {
		// Match the exact family/dependency keys supplied by the WordPress registry.
		return String(value || '').trim();
	}

	function delayedNodeHandle(node) {
		return normalizeDelayedHandle(ultracacheData(node, 'handle'));
	}

	function delayedNodeBeforeDependencies(node) {
		var raw = String(ultracacheData(node, 'before-deps') || '');
		if (!raw) {
			return [];
		}

		var seen = Object.create(null);
		return raw.split(',').map(normalizeDelayedHandle).filter(function (handle) {
			if (!handle || seen[handle]) {
				return false;
			}
			seen[handle] = 1;
			return true;
		});
	}


	function delayedNodeDependencies(node) {
		var raw = String(ultracacheData(node, 'deps') || '');
		if (!raw) {
			return [];
		}
		var seen = Object.create(null);
		return raw.split(',').map(normalizeDelayedHandle).filter(function (handle) {
			if (!handle || seen[handle]) {
				return false;
			}
			seen[handle] = 1;
			return true;
		});
	}

	function delayedNodeFamily(node, fallbackIndex) {
		var family = normalizeDelayedHandle(ultracacheData(node, 'family'));
		if (!family) {
			family = delayedNodeHandle(node);
		}
		if (family) { return family; }
		// Batch-local ordinals alias unrelated dynamic nodes in another batch.
		if (!node.__ultracacheAnonymousFamily) {
			node.__ultracacheAnonymousFamily = '__uc_anon_' + String(++anonymousFamilySequence);
		}
		return node.__ultracacheAnonymousFamily;
	}

	function buildDelayedTopology(nodes) {
		var groups = [];
		var byKey = Object.create(null);
		var handleToKey = Object.create(null);
		var list = Array.isArray(nodes) ? nodes : [];

		for (var i = 0; i < list.length; i++) {
			var node = list[i];
			var key = delayedNodeFamily(node, i + 1);
			if (!byKey[key]) {
				byKey[key] = {
					key: key,
					firstIndex: i,
					nodes: [],
					deps: Object.create(null),
					thirdParty: false,
					functionalThirdParty: true
				};
				groups.push(byKey[key]);
			}
			var group = byKey[key];
			group.nodes.push(node);
			var handle = delayedNodeHandle(node);
			if (handle) {
				handleToKey[handle] = key;
			}
			delayedNodeDependencies(node).forEach(function (dependency) {
				group.deps[dependency] = true;
			});
			if (isThirdPartyDelayedNode(node)) {
				group.thirdParty = true;
				if (ultracacheData(node, 'delay-reason') !== 'functional-third-party') {
					group.functionalThirdParty = false;
				}
			}
		}

		groups.forEach(function (group) {
			var resolved = Object.create(null);
			Object.keys(group.deps).forEach(function (dependency) {
				var depKey = handleToKey[dependency] || (byKey[dependency] ? dependency : '');
				if (depKey && depKey !== group.key) {
					resolved[depKey] = true;
				}
			});
			group.depKeys = Object.keys(resolved);
		});

        // A parser-blocking classic executes before deferred module evaluation,
        // even when its tag follows the module. These are browser ordering edges,
        // not a barrier between unrelated classic families or dynamic creators.
        // Explicit origin parallelism continues to release independent families;
        // only ordered origins inherit these implicit parser-order edges.
        function parserNode(node) { return !isRuntimeCreatedDelayedNode(node) || ultracacheData(node, 'document-write') === '1'; }
        function declaredDependencyReaches(key, target, visited) {
            if (key === target) { return true; }
            if (visited[key]) { return false; }
            visited[key] = true;
            var group = byKey[key];
            return !!group && group.depKeys.some(function (dependency) { return declaredDependencyReaches(dependency, target, visited); });
        }
        var blocking = groups.filter(function (group) {
            return group.nodes.some(function (node) {
                var attrs = decodeAttrs(node);
                return parserNode(node) && scriptReleaseType(node, attrs) !== 'module'
                    && !Object.prototype.hasOwnProperty.call(attrs, 'async') && !Object.prototype.hasOwnProperty.call(attrs, 'defer');
            });
        });
        function selectedParallel(group) { return group.thirdParty ? thirdPartyParallelExecution : firstPartyParallelExecution; }
        groups.forEach(function (group) {
            var module = group.nodes.some(function (node) {
                var attrs = decodeAttrs(node);
                return parserNode(node) && scriptReleaseType(node, attrs) === 'module' && !Object.prototype.hasOwnProperty.call(attrs, 'async');
            });
            if (!module || selectedParallel(group)) { return; }
            blocking.forEach(function (classic) {
                // Explicit provider relationships own their dependency direction.
                if (classic !== group && !selectedParallel(classic) && !declaredDependencyReaches(classic.key, group.key, Object.create(null)) && group.depKeys.indexOf(classic.key) === -1) { group.depKeys.push(classic.key); }
            });
        });

        // A standalone parser inline is an authored execution boundary. It has
        // no external family/dependency declaration that permits moving its
        // body ahead of earlier classic scripts. Keep that boundary while
        // declared external families between boundaries may still run in
        // parallel. Runtime-created and authored async/module scripts retain
        // their own scheduling contracts.
        var earlierClassics = [];
        var inlineBoundary = null;
        groups.forEach(function (group) {
            if (blocking.indexOf(group) === -1) { return; }
            function after(previous) {
                if (previous && previous !== group && group.depKeys.indexOf(previous.key) === -1
                    && !declaredDependencyReaches(previous.key, group.key, Object.create(null))) { group.depKeys.push(previous.key); }
            }
            after(inlineBoundary);
            var standaloneInline = !group.nodes.some(isExternalNode) && group.nodes.some(function (node) {
                return parserNode(node) && isInlineNode(node) && scriptReleaseType(node, decodeAttrs(node)) !== 'module';
            });
            if (standaloneInline) { earlierClassics.forEach(after); inlineBoundary = group; }
            earlierClassics.push(group);
        });
		return { groups: groups, byKey: byKey, handleToKey: handleToKey };
	}

	function stableOrderDelayedNodes(nodes) {
		var topology = buildDelayedTopology(nodes);
		var groups = topology.groups;
		if (groups.length < 2) {
			return Array.isArray(nodes) ? nodes.slice() : [];
		}

		var completed = Object.create(null);
		var orderedGroups = [];
		while (orderedGroups.length < groups.length) {
			var candidate = null;
			for (var i = 0; i < groups.length; i++) {
				var group = groups[i];
				if (completed[group.key]) {
					continue;
				}
				var ready = true;
				for (var j = 0; j < group.depKeys.length; j++) {
					if (!completed[group.depKeys[j]]) {
						ready = false;
						break;
					}
				}
				if (ready && (!candidate || group.firstIndex < candidate.firstIndex)) {
					candidate = group;
				}
			}

			if (!candidate) {
				// Cycles or missing metadata: preserve original DOM order rather than
				// inventing an execution order.
				for (var k = 0; k < groups.length; k++) {
					if (!completed[groups[k].key] && (!candidate || groups[k].firstIndex < candidate.firstIndex)) {
						candidate = groups[k];
					}
				}
			}
			if (!candidate) {
				break;
			}
			completed[candidate.key] = true;
			orderedGroups.push(candidate);
		}

		var out = [];
		orderedGroups.forEach(function (group) {
			group.nodes.forEach(function (node) { out.push(node); });
		});
		return out;
	}

	function splitDelayedFullReleaseLanes(nodes) {
		var ordered = stableOrderDelayedNodes(nodes);
		var topology = buildDelayedTopology(ordered);
		var late = Object.create(null);

		topology.groups.forEach(function (group) {
			if (group.thirdParty) {
				late[group.key] = true;
			}
		});

		var changed = true;
		while (changed) {
			changed = false;
			topology.groups.forEach(function (group) {
				if (late[group.key]) {
					return;
				}
				for (var i = 0; i < group.depKeys.length; i++) {
					if (late[group.depKeys[i]]) {
						late[group.key] = true;
						changed = true;
						break;
					}
				}
			});
		}

		var earlyNodes = [];
		var lateNodes = [];
		topology.groups.forEach(function (group) {
			var target = late[group.key] ? lateNodes : earlyNodes;
			group.nodes.forEach(function (node) { target.push(node); });
		});
		return { ordered: ordered, early: earlyNodes, late: lateNodes };
	}

	function dependencyAwareInteractionNodes(nodes) {
		var ordered = stableOrderDelayedNodes(nodes);
		var topology = buildDelayedTopology(ordered);
		var eligible = Object.create(null);

		topology.groups.forEach(function (group) {
			eligible[group.key] = group.nodes.every(interactionNodeIsEligible);
		});

		var changed = true;
		while (changed) {
			changed = false;
			topology.groups.forEach(function (group) {
				if (!eligible[group.key]) {
					return;
				}
				for (var i = 0; i < group.depKeys.length; i++) {
					if (Object.prototype.hasOwnProperty.call(eligible, group.depKeys[i]) && !eligible[group.depKeys[i]]) {
						eligible[group.key] = false;
						changed = true;
						break;
					}
				}
			});
		}

		var out = [];
		topology.groups.forEach(function (group) {
			if (!eligible[group.key]) {
				return;
			}
			group.nodes.forEach(function (node) { out.push(node); });
		});
		return out;
	}

	function preparePreDependencyInlineIndex(nodes) {
		// Dynamic dispatch can overlap an awaiting main lane. Keep its pending
		// companions indexed rather than replacing that lane's dependency map.
		for (var i = 0; i < nodes.length; i++) {
			var node = nodes[i];
			if (!isInlineNode(node)) {
				continue;
			}

			var dependencies = delayedNodeBeforeDependencies(node);
			for (var dependencyIndex = 0; dependencyIndex < dependencies.length; dependencyIndex++) {
				var dependency = dependencies[dependencyIndex];
				if (!delayedPreDependencyInlinesByHandle[dependency]) {
					delayedPreDependencyInlinesByHandle[dependency] = [];
				}
				if (delayedPreDependencyInlinesByHandle[dependency].indexOf(node) === -1) {
					delayedPreDependencyInlinesByHandle[dependency].push(node);
				}
			}
		}
	}

	function isThirdPartyDelayReason(reason) {
		return reason === 'safe-third-party' || reason === 'functional-third-party' || reason === 'all-third-party';
	}

	function isSameOriginScriptSrc(value) {
		if (!value) {
			return true;
		}

		try {
			return new URL(value, document.baseURI || window.location.href).origin === window.location.origin;
		} catch (e) {
			return true;
		}
	}

	function dynamicPatternMatches(haystack, pattern) {
		haystack = String(haystack || '').toLowerCase();
		pattern = String(pattern || '').trim().toLowerCase();
		if (!haystack || !pattern) {
			return false;
		}
		return haystack.indexOf(pattern) !== -1;
	}

	function dynamicFirstPattern(haystacks, patterns) {
		for (var i = 0; i < patterns.length; i++) {
			for (var j = 0; j < haystacks.length; j++) {
				if (dynamicPatternMatches(haystacks[j], patterns[i])) {
					return patterns[i];
				}
			}
		}
		return '';
	}

	function decodeDynamicOriginalAttributes(node) {
		var raw = String(ultracacheData(node, 'attrs') || '').trim();
		if (!raw) {
			return {};
		}
		try {
			var binary = atob(raw);
			var json = decodeURIComponent(Array.prototype.map.call(binary, function (ch) {
				return '%' + ('00' + ch.charCodeAt(0).toString(16)).slice(-2);
			}).join(''));
			var parsed = JSON.parse(json);
			return parsed && typeof parsed === 'object' ? parsed : {};
		} catch (e) {
			return {};
		}
	}

	function dynamicCandidateHaystacks(node, prospectiveSrc) {
		var src = String(prospectiveSrc || ultracacheData(node, 'src') || (node && node.getAttribute ? node.getAttribute('src') : '') || '');
		var code = !src ? String(node && (typeof node.__ultracacheWriteBody === 'string' ? node.__ultracacheWriteBody : (node.text || node.textContent)) || '') : '';
		var attrs = '';
		var originalAttrs = decodeDynamicOriginalAttributes(node);
		if (node && node.attributes) {
			try {
				for (var i = 0; i < node.attributes.length; i++) {
					var attr = node.attributes[i];
					if (attr && attr.name && attr.name.toLowerCase().indexOf('data-ultracache-') !== 0
						&& !(attr.name.toLowerCase() === 'type' && attr.value === 'text/ultracache-delayed-js')) {
						attrs += ' ' + attr.name + '=' + String(attr.value || '');
					}
				}
			} catch (e) {}
		}
		Object.keys(originalAttrs).forEach(function (name) {
			if (name.toLowerCase().indexOf('data-ultracache-') !== 0) {
				attrs += ' ' + name + '=' + String(originalAttrs[name] || '');
			}
		});
		return [src, node && node.getAttribute ? String(node.getAttribute('id') || '') : '', attrs, code];
	}

	function dynamicIsThirdParty(src) {
		if (!src) {
			return false;
		}
		try {
			return new URL(src, document.baseURI || window.location.href).origin !== window.location.origin;
		} catch (e) {
			return false;
		}
	}

	function dynamicIsSameOriginWpContent(src) {
		if (!src || dynamicIsThirdParty(src)) {
			return false;
		}
		try {
			return String(new URL(src, document.baseURI || window.location.href).pathname || '').toLowerCase().indexOf('/wp-content/') !== -1;
		} catch (e) {
			return false;
		}
	}

	function dynamicDelayAllCandidate(node, prospectiveSrc) {
		var src = String(prospectiveSrc || ultracacheData(node, 'src') || (node && node.getAttribute ? node.getAttribute('src') : '') || '');
		return !!src || !!inlineNodeCode(node).trim()
			|| !!(node && node.getAttribute && node.getAttribute('data-ultracache-document-write') === '1');
	}

	function dynamicRouteFromRule(rule, factValue, facts) {
		var route = {
			lane: String(rule.lane || 'native'),
			reason: String(rule.reason || 'unified-policy'),
			action: String(rule.action || 'unchanged'),
			interactionEligible: true,
			ruleId: String(rule.id || '')
		};
		if (typeof factValue === 'string' && factValue) {
			route.matchedPattern = factValue;
		} else if (rule.matchedPattern) {
			route.matchedPattern = String(rule.matchedPattern);
		}
		if (rule.interactionEligible === 'same-origin-only') {
			route.interactionEligible = !facts.isThirdParty;
		} else if (rule.interactionEligible === false) {
			route.interactionEligible = false;
		} else if (rule.interactionEligible === true) {
			route.interactionEligible = true;
		}
		return route;
	}

	function evaluateUnifiedDynamicPolicy(facts) {
		for (var i = 0; i < dynamicPolicyRules.length; i++) {
			var rule = dynamicPolicyRules[i] || {};
			var flag = String(rule.flag || '');
			var requiresFlag = String(rule.requiresFlag || '');
			var requiresFlags = Array.isArray(rule.requiresFlags) ? rule.requiresFlags : [];
			if (flag && !dynamicPolicyFlags[flag]) {
				continue;
			}
			if (requiresFlag && !dynamicPolicyFlags[requiresFlag]) {
				continue;
			}
			var missingRequiredFlag = false;
			for (var requiredIndex = 0; requiredIndex < requiresFlags.length; requiredIndex++) {
				var requiredFlag = String(requiresFlags[requiredIndex] || '');
				if (requiredFlag && !dynamicPolicyFlags[requiredFlag]) {
					missingRequiredFlag = true;
					break;
				}
			}
			if (missingRequiredFlag) {
				continue;
			}

			var kind = String(rule.kind || '');
			var factName = String(rule.fact || '');
			var factValue = factName ? facts[factName] : null;

			if (kind === 'route-fact') {
				if (factValue && typeof factValue === 'object' && factValue.lane) {
					var factRoute = {};
					Object.keys(factValue).forEach(function (key) { factRoute[key] = factValue[key]; });
					if (!factRoute.ruleId && rule.id) {
						factRoute.ruleId = String(rule.id);
					}
					return factRoute;
				}
				continue;
			}
			if (kind === 'flag-route' || kind === 'default-route') {
				if (rule.route && typeof rule.route === 'object' && rule.route.lane) {
					return {
						lane: String(rule.route.lane),
						reason: String(rule.route.reason || 'unified-policy'),
						action: String(rule.route.action || 'unchanged'),
						interactionEligible: rule.route.interactionEligible !== false,
						ruleId: String(rule.id || '')
					};
				}
				continue;
			}
			if (kind === 'pattern-fact' || kind === 'flag-pattern-fact') {
				if (typeof factValue !== 'string' || !factValue) {
					continue;
				}
				return dynamicRouteFromRule(rule, factValue, facts);
			}
			if (kind === 'flag-bool-fact') {
				if (!factValue) {
					continue;
				}
				return dynamicRouteFromRule(rule, factValue, facts);
			}
		}
		return { lane: 'native', reason: 'unified-policy-failsafe', action: 'unchanged', interactionEligible: true, ruleId: 'failsafe' };
	}


	function classifyDynamicScript(node, prospectiveSrc) {
		var src = String(prospectiveSrc || ultracacheData(node, 'src') || (node && node.getAttribute ? node.getAttribute('src') : '') || '');
		var haystacks = dynamicCandidateHaystacks(node, src);
		var thirdParty = dynamicIsThirdParty(src);
		var realCookieBannerInfrastructurePattern = dynamicPolicyFlags.realCookieBannerCompatibility
			? dynamicFirstPattern(haystacks, dynamicRealCookieBannerInfrastructurePatterns)
			: '';
		var complianzInfrastructurePattern = dynamicPolicyFlags.complianzCompatibility
			? dynamicFirstPattern(haystacks, dynamicComplianzInfrastructurePatterns)
			: '';
		var elementorProtectedPath = '';
		if (src && dynamicElementorProtectedPaths.length) {
			try {
				var sourcePath = new URL(src, document.baseURI || window.location.href).pathname.toLowerCase();
				if (dynamicElementorProtectedPaths.indexOf(sourcePath) !== -1) { elementorProtectedPath = sourcePath; }
			} catch (e) {}
		}
		var consentInfrastructurePattern = realCookieBannerInfrastructurePattern || complianzInfrastructurePattern;
		var inheritedSafePattern = src && thirdParty ? ultracacheData(node, 'inherited-safe-pattern') : '';
		var safePattern = consentInfrastructurePattern ? '' : (dynamicFirstPattern(haystacks, dynamicSafePatterns) || inheritedSafePattern);
		var functionalPattern = consentInfrastructurePattern ? '' : dynamicFirstPattern(haystacks, dynamicFunctionalPatterns);
		var facts = {
			visibleNativePattern: dynamicFirstPattern(haystacks, dynamicNativePatterns),
			visibleDeferPattern: dynamicFirstPattern(haystacks, dynamicDeferPatterns),
			explicitIntegrationRoute: realCookieBannerInfrastructurePattern ? {
				lane: 'native',
				reason: 'explicit-real-cookie-banner-compatibility',
				action: 'unchanged',
				interactionEligible: true,
				matchedPattern: realCookieBannerInfrastructurePattern
			} : (complianzInfrastructurePattern ? {
				lane: 'native',
				reason: 'explicit-complianz-compatibility',
				action: 'unchanged',
				interactionEligible: true,
				matchedPattern: complianzInfrastructurePattern
			} : (elementorProtectedPath ? {
				lane: 'defer',
				reason: 'explicit-elementor-compatibility',
				action: 'defer-native',
				interactionEligible: true,
				matchedPattern: elementorProtectedPath
			} : null)),
			delayAllCandidate: dynamicDelayAllCandidate(node, src),
			safePattern: safePattern,
			functionalPattern: functionalPattern,
			isThirdParty: !!(src && thirdParty),
			nonCriticalPattern: !consentInfrastructurePattern && src && !thirdParty ? dynamicFirstPattern(haystacks, dynamicNonCriticalPatterns) : '',
			criticalChainPattern: !consentInfrastructurePattern && src && !thirdParty ? dynamicFirstPattern(haystacks, dynamicCriticalChainPatterns) : '',
			aggressiveNonCriticalCandidate: !!(!consentInfrastructurePattern && src && !thirdParty && dynamicIsSameOriginWpContent(src)),
			asyncRoute: null
		};
		var route = evaluateUnifiedDynamicPolicy(facts);
		var sliderPattern = dynamicFirstPattern(haystacks, dynamicSliderProtectedPatterns);
		if (sliderPattern && route.lane === 'delay') {
			// Match the registered router: the selected safeguard promotes only
			// an actually delayed slider SDK, preserving visible list precedence.
			facts.explicitIntegrationRoute = {
				lane: 'defer', reason: 'explicit-slider-compatibility',
				action: 'defer-force-ordered', interactionEligible: true,
				matchedPattern: sliderPattern
			};
			route = evaluateUnifiedDynamicPolicy(facts);
		}
		return route;
	}

	var dynamicWriteBatches = [];
	var dynamicWriteBatchActive = false;
	function runNextDynamicWriteBatch() {
		if (dynamicWriteBatchActive || !dynamicWriteBatches.length) { return; }
		var batch = dynamicWriteBatches.shift();
		dynamicWriteBatchActive = true;
		preparePreDependencyInlineIndex(batch.nodes);
		load(batch.nodes, 0, batch.mode, function () {
			dynamicWriteBatchActive = false;
			runNextDynamicWriteBatch();
		});
	}

	function executeClassifiedDynamicScript(node, route, streamBatch) {
		if (!node || !route || ['defer', 'delay'].indexOf(String(route.lane || '').toLowerCase()) === -1) {
			return;
		}
		var lane = String(route.lane || '').toLowerCase();
		if (Array.isArray(streamBatch) && streamBatch.length) {
			dynamicWriteBatches.push({ nodes: streamBatch, mode: lane === 'defer' ? 'dynamic-defer' : 'dynamic-delay' });
			runNextDynamicWriteBatch();
			return;
		}
		preparePreDependencyInlineIndex([node]);
		load([node], 0, lane === 'defer' ? 'dynamic-defer' : 'dynamic-delay', function () {});
	}

	if (dynamicScriptFinder && typeof dynamicScriptFinder.setExecutor === 'function') {
		try {
			dynamicScriptFinder.setExecutor(executeClassifiedDynamicScript);
		} catch (e) {}
	}

	if (dynamicScriptFinder && typeof dynamicScriptFinder.setClassifier === 'function') {
		try {
			dynamicScriptFinder.setClassifier(classifyDynamicScript);
		} catch (e) {}
	}

	function isThirdPartyDelayedNode(node) {
		var reason = ultracacheData(node, 'delay-reason');
		if (isThirdPartyDelayReason(reason)) {
			return true;
		}

		if (isExternalNode(node) && !isSameOriginScriptSrc(node.getAttribute('data-ultracache-src'))) {
			return true;
		}

		return false;
	}

	function counts() {
		var all = queryDelayedScripts();
		var thirdParty = 0;
		var local = 0;

		for (var i = 0; i < all.length; i++) {
			if (isThirdPartyDelayedNode(all[i])) {
				thirdParty++;
			} else {
				local++;
			}
		}

		mark('queued', all.length);
		mark('queued-local', local);
		mark('queued-thirdparty', thirdParty);
	}

	function decodeAttrs(node) {
		var raw = ultracacheData(node, 'attrs');
		var attrs = {};

		if (raw) {
			attrs = decodeBase64Json(raw);
		}

		['id', 'crossorigin', 'referrerpolicy', 'integrity', 'nonce'].forEach(function (attr) {
			var value = ultracacheData(node, attr);
			if (value && !attrs[attr]) {
				attrs[attr] = value;
			}
		});

		return attrs;
	}

	function applyAttrs(script, node) {
		var attrs = decodeAttrs(node);
		Object.keys(attrs).forEach(function (attr) {
			var value = attrs[attr];
			if (!attr || attr === 'src' || attr === 'data-wp-strategy' || value === null || typeof value === 'undefined') {
				return;
			}

			try {
				script.setAttribute(attr, String(value));
			} catch (e) {}
		});

		// Preserve execution provenance after replacing the inert delayed
		// placeholder with its executable script. Runtime diagnostics run after
		// this replacement and otherwise see an ordered replacement as a normal
		// blocking script (or a parallel replacement only as async), losing the
		// fact that UltraCache delayed it in the first/third-party loader lanes.
		// The marker is diagnostic metadata only; it does not affect execution.
		try {
			script.setAttribute('data-ultracache-delayed', '1');
			var handle = node && node.getAttribute ? String(node.getAttribute('data-ultracache-handle') || '') : '';
			if (handle) {
				script.setAttribute('data-ultracache-handle', handle);
			}
			var deps = node && node.getAttribute ? String(node.getAttribute('data-ultracache-deps') || '') : '';
			if (deps) {
				script.setAttribute('data-ultracache-deps', deps);
			}
			['lane', 'reason', 'source', 'caught-by', 'rule', 'pattern', 'handle'].forEach(function (auditField) {
				var auditValue = node && node.getAttribute ? String(node.getAttribute('data-ultracache-audit-' + auditField) || '') : '';
				if (auditValue) {
					script.setAttribute('data-ultracache-audit-' + auditField, auditValue);
				}
			});
			['lane', 'reason', 'caught-by', 'rule', 'pattern'].forEach(function (runtimeField) {
				var runtimeValue = node && node.getAttribute ? String(node.getAttribute('data-ultracache-runtime-' + runtimeField) || '') : '';
				if (runtimeValue) {
					script.setAttribute('data-ultracache-runtime-' + runtimeField, runtimeValue);
				}
			});
			if (node && node.getAttribute && node.getAttribute('data-ultracache-runtime-seen') === '1') {
				script.setAttribute('data-ultracache-runtime-seen', '1');
			}
		} catch (e) {}
	}

	function yieldReleaseTask(callback) {
		// Yield once, without a chained timer. Chromium stretches short timers in
		// background documents; a release per timer can outlast the whole scan.
		if (typeof window.MessageChannel === 'function') {
			var channel = new window.MessageChannel();
			channel.port1.onmessage = function () {
				channel.port1.close();
				channel.port2.close();
				callback();
			};
			channel.port2.postMessage(1);
			return;
		}
		setTimeout(callback, 0);
	}

	function idle(callback, mode) {
		if (!relief) {
			callback();
			return;
		}
		if (document.visibilityState === 'hidden') {
			yieldReleaseTask(callback);
			return;
		}
		if ('requestIdleCallback' in window) {
			var completed = false;
			var idleId = null;
			function finish() {
				if (completed) { return; }
				completed = true;
				document.removeEventListener('visibilitychange', onVisibilityChange, false);
				if (idleId !== null && typeof window.cancelIdleCallback === 'function') { window.cancelIdleCallback(idleId); }
				callback();
			}
			function onVisibilityChange() {
				if (document.visibilityState === 'hidden') { yieldReleaseTask(finish); }
			}
			document.addEventListener('visibilitychange', onVisibilityChange, false);
			idleId = window.requestIdleCallback(finish);
			return;
		}

		setTimeout(callback, 60);
	}

	function wait(ms, callback) {
		if (!relief || ms <= 0) {
			callback();
			return;
		}
		if (document.visibilityState === 'hidden') {
			yieldReleaseTask(callback);
			return;
		}

		setTimeout(callback, ms);
	}

	function emit(name, detail) {
		try {
			window.dispatchEvent(new CustomEvent(name, { detail: detail || {} }));
		} catch (e) {}
	}

	function tryHookReady() {
		var jq = window.jQuery;
		if (!readyActive || !jq) {
			return;
		}

		if (!readyHooked && jq.fn && typeof jq.fn.ready === 'function') {
			readyHookTarget = jq.fn;
			readyOriginal = jq.fn.ready;
			var originalReady = readyOriginal;
			jq.fn.ready = function (fn) {
				if (readyActive && typeof fn === 'function') {
					readyQueue.push({ fn: fn, jq: jq, type: 'ready', source: readySourceNodes.get(document.currentScript) || activeReadySource });
					mark('ready-held', readyQueue.length);
					return this;
				}

				return originalReady.apply(this, arguments);
			};

			readyHooked = true;
			mark('ready-hooked', '1');
		}

		if (!readyThenHooked && jq.ready && typeof jq.ready.then === 'function' && typeof jq.Deferred === 'function') {
			readyThenTarget = jq.ready;
			readyThenOriginal = jq.ready.then;
			var originalReadyThen = readyThenOriginal;
			jq.ready.then = function (onFulfilled) {
				if (!readyActive || typeof onFulfilled !== 'function') {
					return originalReadyThen.apply(this, arguments);
				}

				var deferred = jq.Deferred();
				readyQueue.push({ fn: onFulfilled, jq: jq, type: 'then', deferred: deferred, source: readySourceNodes.get(document.currentScript) || activeReadySource });
				mark('ready-held', readyQueue.length);
				return deferred.promise();
			};

			readyThenHooked = true;
			mark('ready-then-hooked', '1');
		}
	}

	function beginReadyHold() {
		readyActive = true;
		mark('ready-hold', '1');
		tryHookReady();
	}

	function flushReadyHold(mode) {
		tryHookReady();
		readyActive = false;

		var jq = window.jQuery;
		if (readyHooked && readyHookTarget && readyOriginal) {
			try {
				readyHookTarget.ready = readyOriginal;
			} catch (e) {}
		}
		if (readyThenHooked && readyThenTarget && readyThenOriginal) {
			try {
				readyThenTarget.then = readyThenOriginal;
			} catch (e) {}
		}

		readyHooked = false;
		readyHookTarget = null;
		readyOriginal = null;
		readyThenHooked = false;
		readyThenTarget = null;
		readyThenOriginal = null;
		mark('ready-hold', '0');
		mark('ready-flush-count', readyQueue.length);

		var queue = readyQueue.slice(0);
		readyQueue = [];
		runReadyQueue(queue, mode, jq);
	}

	function runReadyQueue(queue, mode, jq) {
		emit('ultracache:delayed-jquery-ready-flush', { mode: mode || 'first-party', count: queue.length });

		for (var i = 0; i < queue.length; i++) {
			var item = queue[i];
			var itemJq = item.jq || jq;
			var previousReadySource = activeReadySource;
			activeReadySource = item.source;
			try {
				var value = item.fn.call(document, itemJq);
				if (item.deferred) {
					if (value && typeof value.then === 'function') {
						value.then((function (deferred) {
							return function (resolvedValue) {
								deferred.resolveWith(document, [resolvedValue]);
							};
						})(item.deferred), (function (deferred) {
							return function (error) {
								deferred.rejectWith(document, [error]);
							};
						})(item.deferred));
					} else {
						item.deferred.resolveWith(document, [value]);
					}
				}
			} catch (err) {
				if (item.deferred) {
					item.deferred.rejectWith(document, [err]);
					continue;
				}
				setTimeout((function (error) {
					return function () {
						throw error;
					};
				})(err), 0);
			} finally { activeReadySource = previousReadySource; }
		}
	}

	function nodeIsConnected(node) {
		if (!node) {
			return false;
		}

		if (typeof node.isConnected === 'boolean') {
			return node.isConnected;
		}

		return !!node.parentNode;
	}

	function normalizeScriptUrl(value) {
		value = String(value || '');
		if (!value) {
			return '';
		}

		try {
			return new URL(value, document.baseURI || window.location.href).href;
		} catch (e) {
			return value;
		}
	}

	function textFingerprint(value) {
		value = String(value || '');
		var hash = 2166136261;
		for (var i = 0; i < value.length; i++) {
			hash ^= value.charCodeAt(i);
			hash = Math.imul(hash, 16777619);
		}
		return (hash >>> 0).toString(16);
	}

	function scriptMode(node, attrs) {
		attrs = attrs || {};
		var nodeType = String(node && node.getAttribute ? node.getAttribute('type') || '' : '').toLowerCase();
		if (nodeType === 'text/ultracache-delayed-js') {
			nodeType = '';
		}
		var type = Object.prototype.hasOwnProperty.call(attrs, 'type') ? String(attrs.type || '').toLowerCase() : nodeType;
		var noModule = !!((Object.prototype.hasOwnProperty.call(attrs, 'nomodule') && attrs.nomodule !== null && typeof attrs.nomodule !== 'undefined') || (node && node.hasAttribute && node.hasAttribute('nomodule')));
		return type + '|nomodule:' + (noModule ? '1' : '0');
	}

	function scriptExecutionKeys(node) {
		var keys = [];
		var attrs = decodeAttrs(node);
		var id = attrs.id || ultracacheData(node, 'id') || '';
		var mode = scriptMode(node, attrs);

		if (id && isExternalNode(node)) {
			keys.push('id:' + id + '|mode:' + mode);
		}

		if (isExternalNode(node)) {
			var src = normalizeScriptUrl(node.getAttribute('data-ultracache-src'));
			if (src) {
				keys.push('src:' + src + '|mode:' + mode);
			}
		} else if (isInlineNode(node)) {
			var code = inlineNodeCode(node);
			var fingerprint = textFingerprint(code);
			if (id) {
				keys.push('inline-id:' + id + ':' + fingerprint + '|mode:' + mode);
			}
		}

		return keys;
	}

	function hasExecutableDuplicate(node) {
		var keys = scriptExecutionKeys(node);
		for (var i = 0; i < keys.length; i++) {
			if (executedScriptKeys[keys[i]]) {
				return true;
			}
		}

		var attrs = decodeAttrs(node);
		var id = attrs.id || ultracacheData(node, 'id') || '';
		var src = isExternalNode(node) ? normalizeScriptUrl(node.getAttribute('data-ultracache-src')) : '';
		var mode = scriptMode(node, attrs);
		var scripts = document.querySelectorAll('script:not([type="text/ultracache-delayed-js"])');

		for (var j = 0; j < scripts.length; j++) {
			var candidate = scripts[j];
			if (!candidate || candidate === node) {
				continue;
			}
			if (['error', 'not-inserted', 'skipped'].indexOf(candidate.getAttribute('data-ultracache-load-state')) !== -1) {
				continue;
			}

			if (id && candidate.id === id && scriptMode(candidate, {}) === mode) {
				if (src || (!candidate.getAttribute('src') && String(candidate.text || candidate.textContent || '') === inlineNodeCode(node))) {
					return true;
				}
			}

			if (src && normalizeScriptUrl(candidate.getAttribute('src')) === src && scriptMode(candidate, {}) === mode) {
				return true;
			}
		}

		return false;
	}

	function claimScriptExecution(node) {
		var keys = scriptExecutionKeys(node);
		var reservation = { keys: keys, state: 'loading' };
		for (var i = 0; i < keys.length; i++) {
			executedScriptKeys[keys[i]] = reservation;
		}
		return reservation;
	}

	function releaseScriptExecutionClaim(reservation) {
		for (var i = 0; reservation && i < reservation.keys.length; i++) {
			var key = reservation.keys[i];
			if (executedScriptKeys[key] === reservation) { delete executedScriptKeys[key]; }
		}
	}

	function discardDelayedNode(node, reason) {
		if ('detached' === reason) {
			skippedDetached++;
			mark('skipped-detached', skippedDetached);
		} else if ('duplicate' === reason) {
			skippedDuplicate++;
			mark('skipped-duplicate', skippedDuplicate);
		}

		if (node && node.parentNode) {
			node.parentNode.removeChild(node);
		}
	}

	function replaceDelayedNode(node, script) {
		if (!nodeIsConnected(node) || !node.parentNode) {
			discardDelayedNode(node, 'detached');
			return false;
		}

		node.parentNode.replaceChild(script, node);
		return true;
	}

	function isRuntimeCreatedDelayedNode(node) {
		return !!(node && node.getAttribute && node.getAttribute('data-ultracache-dynamic') === '1');
	}

	function restoreRuntimeCreatedScriptType(node) {
		if (!node || !node.setAttribute || !node.removeAttribute) {
			return;
		}

		var originalType = String(ultracacheData(node, 'original-type') || '');
		if (originalType) {
			node.setAttribute('type', originalType);
		} else {
			node.removeAttribute('type');
		}
	}

	function runtimeCreatedInsertionPoint(node) {
		if (!nodeIsConnected(node) || !node.parentNode) {
			return null;
		}

		return { parent: node.parentNode, next: node.nextSibling };
	}

	function reinsertRuntimeCreatedNode(node, point) {
		if (!node || !point || !point.parent) {
			return false;
		}

		try {
			var before = point.next && point.next.parentNode === point.parent ? point.next : null;
			point.parent.insertBefore(node, before);
			return true;
		} catch (e) {
			return false;
		}
	}

	function reviveRuntimeCreatedInlineNode(node, code) {
		var point = runtimeCreatedInsertionPoint(node);
		if (!point) {
			discardDelayedNode(node, 'detached');
			return false;
		}

		try {
			node.setAttribute('data-ultracache-delayed', '1');
			point.parent.removeChild(node);
			applyAttrs(node, node);
			restoreRuntimeCreatedScriptType(node);
			node.text = String(code || '');
		} catch (e) {
			return false;
		}

		return reinsertRuntimeCreatedNode(node, point);
	}

	function reviveRuntimeCreatedExternalNode(node, src) {
		var point = runtimeCreatedInsertionPoint(node);
		if (!point) {
			discardDelayedNode(node, 'detached');
			return false;
		}

		try {
			node.setAttribute('data-ultracache-delayed', '1');
			point.parent.removeChild(node);
			applyAttrs(node, node);
			restoreRuntimeCreatedScriptType(node);

			// Setting src while detached avoids a second Dynamic Finder classification.
			// Reinsert the same executable element at its original DOM position so the
			// browser fires load/error on the exact object retained by the caller.
			node.src = String(src || '');
		} catch (e) {
			return false;
		}

		return reinsertRuntimeCreatedNode(node, point);
	}

	function isInlineNode(node) {
		return node && node.getAttribute('data-ultracache-inline') === '1';
	}

	function isExternalNode(node) {
		return node && node.getAttribute('data-ultracache-src') && !isInlineNode(node);
	}

	function orderedFetchNodeIsEligible(node) {
		if (!orderedFetchEnabled || firstPartyParallelExecution || !isExternalNode(node)) {
			return false;
		}

		var src = node.getAttribute('data-ultracache-src') || '';
		if (!src || !isSameOriginScriptSrc(src) || isThirdPartyDelayedNode(node)) {
			return false;
		}

		var attrs = decodeAttrs(node);
		var type = scriptReleaseType(node, attrs);
		if (type === 'module' || scriptReleaseModeIsSkipped(node, attrs, type)) {
			return false;
		}

		return true;
	}

	function startOrderedFetchScheduler(nodes) {
		if (!orderedFetchEnabled || firstPartyParallelExecution || !Array.isArray(nodes) || !nodes.length) {
			mark('ordered-fetch-enabled', '0');
			return;
		}

		var queue = [];
		var seen = Object.create(null);
		var active = 0;
		var completed = 0;
		var failed = 0;
		var skipped = 0;
		var cursor = 0;

		for (var i = 0; i < nodes.length; i++) {
			var node = nodes[i];
			if (!orderedFetchNodeIsEligible(node)) {
				skipped++;
				continue;
			}

			var src = node.getAttribute('data-ultracache-src') || '';
			var key = src;
			try {
				key = new URL(src, document.baseURI || window.location.href).href;
			} catch (e) {}

			if (seen[key]) {
				skipped++;
				continue;
			}
			seen[key] = 1;
			queue.push({ node: node, src: src, key: key });
		}

		mark('ordered-fetch-enabled', queue.length ? '1' : '0');
		mark('ordered-fetch-concurrency', 'browser');
		mark('ordered-fetch-queued', queue.length);
		mark('ordered-fetch-skipped', skipped);

		if (!queue.length) {
			return;
		}

		function updateMarks() {
			mark('ordered-fetch-active', active);
			mark('ordered-fetch-completed', completed);
			mark('ordered-fetch-failed', failed);
		}

		function pump() {
			while (cursor < queue.length) {
				(function (item) {
					cursor++;
					active++;
					updateMarks();

					var link = document.createElement('link');
					var settled = false;
					var attrs = decodeAttrs(item.node);
					link.rel = 'preload';
					link.as = 'script';
					link.href = item.src;
					link.setAttribute('data-ultracache-ordered-fetch', '1');

					['crossorigin', 'integrity', 'referrerpolicy'].forEach(function (attr) {
						if (attrs[attr]) {
							try {
								link.setAttribute(attr, String(attrs[attr]));
							} catch (e) {}
						}
					});

					function settle(ok) {
						if (settled) {
							return;
						}
						settled = true;
						active--;
						if (ok) {
							completed++;
						} else {
							failed++;
						}
						updateMarks();
						pump();
					}

					link.onload = function () { settle(true); };
					link.onerror = function () { settle(false); };

					var target = document.head || document.documentElement || document.body;
					if (!target) {
						settle(false);
						return;
					}
					target.appendChild(link);
				})(queue[cursor]);
			}
		}

		pump();
	}



	function executionLaneForNode(node, mode) {
		var runtimeLane = String(ultracacheData(node, 'runtime-lane') || '').toLowerCase();
		if (runtimeLane === 'native' || runtimeLane === 'defer' || runtimeLane === 'delay') {
			return runtimeLane;
		}
		return String(mode || '').indexOf('defer') !== -1 ? 'defer' : 'delay';
	}

	function recordObservedScriptExecution(node, script, mode, kind, status) {
		var sequence = ++scriptExecutionSequence;
		var family = String(ultracacheData(node, 'family') || '');
		var familySequence = String(ultracacheData(node, 'family-sequence') || '');
		var familyPhase = String(ultracacheData(node, 'family-phase') || (kind === 'external' ? 'external' : 'inline'));
		var handle = String(delayedNodeHandle(node) || '');
		var lane = executionLaneForNode(node, mode);
		var src = kind === 'external' ? String(node.getAttribute('data-ultracache-src') || '') : '';

		if (script && script.setAttribute) {
			try {
				script.setAttribute('data-ultracache-executed-sequence', String(sequence));
				script.setAttribute('data-ultracache-executed-lane', lane);
				if (family) script.setAttribute('data-ultracache-family', family);
				if (familySequence) script.setAttribute('data-ultracache-family-sequence', familySequence);
				if (familyPhase) script.setAttribute('data-ultracache-family-phase', familyPhase);
			} catch (e) {}
		}

		emit('ultracache:script-execution', {
			state: 'executed', sequence: sequence, lane: lane, mode: String(mode || ''), kind: kind,
			handle: handle, family: family, familySequence: familySequence, familyPhase: familyPhase, src: src,
			status: String(status || 'executed')
		});
		return sequence;
	}

	function loadPreDependencyInlines(providerNode, done, mode) {
		var providerHandle = delayedNodeHandle(providerNode);
		var candidates = providerHandle ? (delayedPreDependencyInlinesByHandle[providerHandle] || []) : [];
		if (!candidates.length) {
			done();
			return;
		}

		var index = 0;
		function next() {
			while (index < candidates.length && (candidates[index].getAttribute('data-ultracache-loading') === '1' || candidates[index].getAttribute('data-ultracache-loaded') === '1')) {
				index++;
			}

			if (index >= candidates.length) {
				done();
				return;
			}

			var candidate = candidates[index++];
			loadInline(candidate, function () {
				preDependencyInlineCompleted++;
				mark('predependency-inline-completed', preDependencyInlineCompleted);
				next();
			}, mode);
		}

		next();
	}

	function scriptReleaseType(node, attrs) {
		var type = isRuntimeCreatedDelayedNode(node) ? ultracacheData(node, 'original-type') : attrs.type;
		return String(type || '').toLowerCase();
	}

	var moduleScriptsSupported = null;
	function scriptReleaseModeIsSkipped(node, attrs, type) {
		var noModule = (Object.prototype.hasOwnProperty.call(attrs, 'nomodule') && attrs.nomodule !== null && typeof attrs.nomodule !== 'undefined') || node.hasAttribute('nomodule');
		if (type === 'module' || noModule) {
			if (moduleScriptsSupported == null) {
				moduleScriptsSupported = 'noModule' in document.createElement('script');
			}
			if (type === 'module') { return !moduleScriptsSupported; }
			if (noModule && moduleScriptsSupported) { return true; }
		}
		return !!type && ['application/ecmascript', 'application/javascript', 'application/x-ecmascript', 'application/x-javascript', 'text/ecmascript', 'text/javascript', 'text/javascript1.0', 'text/javascript1.1', 'text/javascript1.2', 'text/javascript1.3', 'text/javascript1.4', 'text/javascript1.5', 'text/jscript', 'text/livescript', 'text/x-ecmascript', 'text/x-javascript'].indexOf(type.replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '')) === -1;
	}

	function setScriptLoadState(node, state) {
		if (!node || !node.setAttribute) { return; }
		node.setAttribute('data-ultracache-load-state', state);
		if (state === 'loading' || state === 'pending') {
			node.setAttribute('data-ultracache-loading', '1');
		} else {
			node.removeAttribute('data-ultracache-loading');
		}
		if (state === 'loaded' || state === 'executed') {
			node.setAttribute('data-ultracache-loaded', '1');
		} else {
			node.removeAttribute('data-ultracache-loaded');
		}
		scheduleInteractionReadiness();
	}

	function releaseNodeIsAvailable(node) {
		if (!node || node.getAttribute('data-ultracache-loading') === '1' || node.getAttribute('data-ultracache-loaded') === '1') { return false; }
		if (!nodeIsConnected(node) || !node.parentNode) { discardDelayedNode(node, 'detached'); return false; }
		if (hasExecutableDuplicate(node)) { discardDelayedNode(node, 'duplicate'); return false; }
		return true;
	}

	function releasePreparedScript(node, script, kind, mode, insert, done, parallel, position) {
		readySourceNodes.set(node, node);
		readySourceNodes.set(script, node);
		var attrs = decodeAttrs(node);
		var type = scriptReleaseType(node, attrs);
		var skipped = scriptReleaseModeIsSkipped(node, attrs, type);
		var orderedInlineModule = !skipped && kind === 'inline' && type === 'module' && !script.async;
		var nativeEvents = !skipped && (kind === 'external' || orderedInlineModule);
		var moduleFence = null;
		var moduleFetch = null;
		var settled = false;
		var reservation = skipped ? null : claimScriptExecution(node);
		setScriptLoadState(node, 'loading');
		if (script !== node) { setScriptLoadState(script, 'loading'); }

		function finish(status, fromEvent) {
			if (settled) { return; }
			settled = true;
			if (moduleFence) {
				moduleFence.removeEventListener('load', onModulePhase, true);
				moduleFence.removeEventListener('error', onModuleFenceError, true);
				if (moduleFence.parentNode) { moduleFence.parentNode.removeChild(moduleFence); }
			}
			if (moduleFetch) {
				moduleFetch.removeEventListener('load', appendModuleFence, true);
				moduleFetch.removeEventListener('error', onModuleFetchError, true);
				if (moduleFetch.parentNode) { moduleFetch.parentNode.removeChild(moduleFetch); }
			}
			if (nativeEvents && typeof script.removeEventListener === 'function') {
				script.removeEventListener('load', onLoaded, true);
				script.removeEventListener('error', onError, true);
			}
			if (reservation) {
				reservation.state = status;
				if (status !== 'loaded' && status !== 'executed' && status !== 'scheduled') { releaseScriptExecutionClaim(reservation); }
			}
			setScriptLoadState(node, status);
			if (script !== node) { setScriptLoadState(script, status); }
			if (status === 'error' || status === 'not-inserted') {
				scriptReleaseFailures++;
				mark('script-release-failures', scriptReleaseFailures);
				emit('ultracache:script-release-failed', { mode: mode, kind: kind, status: status, handle: delayedNodeHandle(node) });
			}
			function complete() {
				if (status === 'loaded' || status === 'executed') {
					recordObservedScriptExecution(node, script, mode, kind, kind === 'inline' ? 'executed' : 'loaded');
				} else if (status === 'scheduled') {
					// Inline modules have no native load-completion event. Preserve
					// their asynchronous semantics without claiming body execution.
					emit('ultracache:script-scheduled', { mode: mode, kind: kind, type: type, handle: delayedNodeHandle(node) });
				}
				tryHookReady();
				done(status);
			}
			// Observe errors before creator callbacks so an explicit retry can
			// reserve the failed identity. Advance only after native dispatch.
            if (fromEvent) {
                // Native dispatch can run microtasks between listeners. A task
                // waits for the creator's onload callbacks and their handlers.
                setTimeout(complete, 0);
            } else { complete(); }
		}
		function onLoaded() { finish('loaded', true); }
		function onError() { finish('error', true); }
		function onModulePhase(event) {
			if (settled) { return; }
			// The native ordered queue has reached the source's initial evaluation.
			// This is not completion of its top-level-await continuation.
			var detail = {mode: mode, handle: delayedNodeHandle(node)};
			if (event && event.type === 'error') { detail.observerError = true; }
			emit('ultracache:module-phase-reached', detail);
			finish('scheduled', true);
		}
		function reportModuleObserverError(url, stage) {
			mark('module-evaluation-fence-failed', url || 'missing-url');
			emit('ultracache:script-release-failed', {mode: mode, kind: 'module-evaluation-fence', status: 'error', src: url, stage: stage, handle: delayedNodeHandle(node)});
		}
		function onModuleFetchError() {
			if (settled) { return; }
			reportModuleObserverError(moduleFetch ? moduleFetch.src : String(config.moduleEvaluationFenceUrl || ''), 'fetch');
			// The async observer failed before the author reached evaluation. A
			// local empty ordered module has no network dependency. Its native
			// load OR error (including CSP denial) observes the prior queue phase;
			// it neither retries the failed URL nor rewrites the author module.
			appendModuleFence(true);
		}
		function onModuleFenceError(event) {
			reportModuleObserverError(moduleFence ? moduleFence.src : String(config.moduleEvaluationFenceUrl || ''), 'ordered');
			if (event && event.type === 'error' && event.target === moduleFence) { onModulePhase(event); return; }
			// A synchronous observer preparation failure is not evidence that
			// the author's body executed. Preserve the actual auxiliary failure.
			finish('scheduled', true);
		}
		function appendModuleFence(local) {
			if (settled) { return; }
			try {
				moduleFence = document.createElement('script');
				moduleFence.type = 'module'; moduleFence.async = false;
				moduleFence.setAttribute('data-no-defer', '1');
				moduleFence.setAttribute('data-ultracache-module-evaluation-fence', '1');
				if (script.nonce || attrs.nonce) { moduleFence.nonce = script.nonce || attrs.nonce; }
				moduleFence.addEventListener('load', onModulePhase, {once: true, capture: true});
				moduleFence.addEventListener('error', onModuleFenceError, {once: true, capture: true});
				moduleFence.src = local === true ? 'data:text/javascript,export%20%7B%7D%3B' : config.moduleEvaluationFenceUrl;
				(script.parentNode || document.head).appendChild(moduleFence);
			} catch (error) { onModuleFenceError(); }
		}
		if (nativeEvents) {
			if (typeof script.addEventListener === 'function') {
				script.addEventListener('load', onLoaded, { once: true, capture: true });
				script.addEventListener('error', onError, { once: true, capture: true });
			} else {
				var previousLoad = script.onload;
				var previousError = script.onerror;
				script.onload = function (event) { onLoaded(); if (typeof previousLoad === 'function') { previousLoad.call(this, event); } };
				script.onerror = function (event) { onError(); if (typeof previousError === 'function') { previousError.call(this, event); } };
			}

		}
		var inserted = false;
		try { inserted = !!insert(); }
		catch (error) {
			mark(mode + '-insertion-exception', '1');
			// A host wrapper can throw after a successful native insertion.
			// In that case keep observing the connected executable element.
			inserted = nodeIsConnected(script);
		}
		if (settled) { return; }
		if (!inserted) { finish('not-inserted', false); }
		else if (orderedInlineModule) {
			try {
				if (!config.moduleEvaluationFenceUrl) { onModuleFetchError(); return; }
				// Warm the empty observer outside the browser's ordered queue.
				// Its actual native load permits the cached ordered fence above;
				// healthy fetch latency is not failure or author completion. Use
				// native module APIs without requiring modulepreload support.
				moduleFetch = document.createElement('script');
				moduleFetch.type = 'module'; moduleFetch.async = true;
				moduleFetch.setAttribute('data-no-defer', '1');
				moduleFetch.setAttribute('data-ultracache-module-evaluation-fence', '1');
				if (script.nonce || attrs.nonce) { moduleFetch.nonce = script.nonce || attrs.nonce; }
				moduleFetch.addEventListener('load', appendModuleFence, {once: true, capture: true});
				moduleFetch.addEventListener('error', onModuleFetchError, {once: true, capture: true});
				moduleFetch.src = config.moduleEvaluationFenceUrl;
				document.head.appendChild(moduleFetch);
			} catch (error) { onModuleFetchError(); }
		}
		else if (!nativeEvents) { finish(skipped ? 'skipped' : (type === 'module' ? 'scheduled' : 'executed'), false); }
	}

	function loadInline(node, done, mode) {
		if (!releaseNodeIsAvailable(node)) { done(); return; }
		var registryKey = ultracacheData(node, 'inline-registry-key');
		var registryEntry = registryKey ? inlineRegistryEntry(node) : null;
		if (registryKey && (!registryEntry || typeof registryEntry.code !== 'string')) {
			mark('inline-registry-pending', registryKey);
			waitForInlineRegistry(node, done, mode);
			return;
		}
		var code = registryEntry && typeof registryEntry.code === 'string' ? registryEntry.code : inlineNodeCode(node);
		idle(function () {
			if (!releaseNodeIsAvailable(node)) { done(); return; }
			var dynamicNode = isRuntimeCreatedDelayedNode(node);
			var script = dynamicNode ? node : document.createElement('script');
			if (!dynamicNode) {
				try { applyAttrs(script, node); script.text = code; }
				catch (error) { setScriptLoadState(node, 'not-inserted'); done(); return; }
			}
			if (scriptReleaseType(node, decodeAttrs(node)) === 'module'
				&& (!dynamicNode || ultracacheData(node, 'document-write') === '1')) {
				// Parser modules are ordered unless authored async. Runtime-created
				// modules retain the actual async property set by their creator.
				script.async = Object.prototype.hasOwnProperty.call(decodeAttrs(node), 'async');
			}
			releasePreparedScript(node, script, 'inline', mode, function () {
				return dynamicNode ? reviveRuntimeCreatedInlineNode(node, code) : replaceDelayedNode(node, script);
			}, function (status) { wait(relief ? 30 : 0, function () { done(status); }); }, false, 0);
		}, mode);
	}

	function parallelExecutionSelected() {
		return firstPartyParallelExecution || thirdPartyParallelExecution;
	}

	function scheduleParallelReadiness() {
		if (parallelReadinessTimer !== null || !parallelWaiters.length) { return; }
		// Observe task quiescence, not a transport deadline. Later native load
		// listeners and their mutation callbacks can admit their actual children.
		parallelReadinessTimer = setTimeout(function () {
			parallelReadinessTimer = null;
			var waiting = parallelWaiters; parallelWaiters = [];
			waiting.forEach(function (check) { if (!check()) { parallelWaiters.push(check); } });
		}, 0);
	}

	function wakeParallelWork() {
		if (parallelDeclarationDepth) { return; }
		parallelPumps.slice().forEach(function (pump) { pump(); });
		scheduleParallelReadiness();
	}

	function waitForParallelCondition(predicate, callback) {
		parallelWaiters.push(function () {
			if (parallelDeclarationDepth || !predicate()) { return false; }
			callback(); return true;
		});
		scheduleParallelReadiness();
	}

	function ownerEligibleForReadiness(owner, interaction, seen) {
		if (owner.complete) { return true; }
		seen = seen || [];
		if (seen.indexOf(owner) !== -1) { return true; }
		seen.push(owner);
		if (interaction ? !owner.family.nodes.every(interactionNodeIsEligible) : owner.family.thirdParty) { return false; }
		return owner.waitOwners.every(function (dependency) { return ownerEligibleForReadiness(dependency, interaction, seen); });
	}

	function parallelReadinessReached(interaction) {
		return parallelOwners.every(function (owner) { return owner.complete || !ownerEligibleForReadiness(owner, interaction); });
	}

	function loadExternalGroup(list, start, done, mode) {
		mode = mode || 'all';
		var useParallel = parallelExecutionSelected();
		var end = start;
		var group = [];
		// Selected parallelism belongs to the complete lane topology. An inline
		// boundary is not a dependency between otherwise unrelated families.
		while (end < list.length && (isExternalNode(list[end]) || (useParallel && isInlineNode(list[end]))) && (useParallel || (list[end].getAttribute('data-ultracache-loading') !== '1' && list[end].getAttribute('data-ultracache-loaded') !== '1'))) {
			group.push(list[end]); end++;
		}
		if (!group.length) { done(start + 1); return; }
		var completed = 0;
		var dependencyOrdered = group.some(function (node) {
			return String(ultracacheData(node, 'ordered') || '') === '1' || !!ultracacheData(node, 'family') || delayedNodeDependencies(node).length > 0;
		});
		var topology = useParallel ? buildDelayedTopology(stableOrderDelayedNodes(group)) : null;
		var serialPredecessors = Object.create(null);
		var parserPredecessor = '';
		if (topology) {
			topology.groups.forEach(function (family) {
				var origin = family.thirdParty ? 'thirdparty' : 'firstparty';
				family.parallelExecution = family.thirdParty ? thirdPartyParallelExecution : firstPartyParallelExecution;
				if (!family.parallelExecution) {
					// OFF means this origin's families remain serial, even inside a
					// mixed interaction/bootstrap batch. It does not disable the other
					// origin's selected parallelism or add an unrelated global fence.
					var predecessor = serialPredecessors[origin];
					if (predecessor && family.depKeys.indexOf(predecessor) === -1) { family.depKeys.push(predecessor); }
					serialPredecessors[origin] = family.key;
				}
				// Synchronous document.write packets have a real parser ordering
				// contract even without WordPress handles. Authored async transports
				// do not create that edge; unrelated families remain independent.
				var parserOrdered = family.nodes.some(function (node) {
					return ultracacheData(node, 'document-write') === '1'
						&& (isInlineNode(node) || !Object.prototype.hasOwnProperty.call(decodeAttrs(node), 'async'));
				});
				if (parserOrdered) {
					if (parserPredecessor && family.depKeys.indexOf(parserPredecessor) === -1) { family.depKeys.push(parserPredecessor); }
					parserPredecessor = family.key;
				}
			});
		}
		var hasParallelFamilies = !!topology && topology.groups.some(function (family) { return family.parallelExecution; });
		mark('parallel-loader', hasParallelFamilies ? '1' : '0');
		if (dependencyOrdered) { mark(mode + '-dependency-ordered', '1'); }
		mark('parallel-mode', hasParallelFamilies ? mode : 'ordered');
		mark('all-' + (hasParallelFamilies ? 'parallel' : 'ordered') + '-group-size', group.length);
		mark(mode + '-' + (hasParallelFamilies ? 'parallel' : 'ordered') + '-group-size', group.length);

		function loadNode(node, position, next, parallelExecution) {
			if (isInlineNode(node)) { loadInline(node, next, mode); return; }
			if (!releaseNodeIsAvailable(node)) { next(); return; }
			loadPreDependencyInlines(node, function () {
				idle(function () {
					// Before/data companions can synchronously remove/reparent or
					// independently release their provider. Revalidate after them.
					if (!releaseNodeIsAvailable(node)) { next(); return; }
					var dynamicNode = isRuntimeCreatedDelayedNode(node);
					var script = dynamicNode ? node : document.createElement('script');
					var src = node.getAttribute('data-ultracache-src');
					if (!dynamicNode) {
						try { applyAttrs(script, node); script.async = !!parallelExecution || Object.prototype.hasOwnProperty.call(decodeAttrs(node), 'async'); }
						catch (error) { setScriptLoadState(node, 'not-inserted'); next(); return; }
					}
					releasePreparedScript(node, script, 'external', mode, function () {
						if (dynamicNode) { return reviveRuntimeCreatedExternalNode(node, src); }
						script.src = src;
						return replaceDelayedNode(node, script);
					}, function (status) { wait(relief ? 30 : 0, function () { next(status); }); }, !!parallelExecution, position);
				}, mode);
			}, mode);
		}
		function oneDone() {
			completed++;
			mark('all-' + (hasParallelFamilies ? 'parallel' : 'ordered') + '-completed', completed);
			mark(mode + '-' + (hasParallelFamilies ? 'parallel' : 'ordered') + '-completed', completed);
		}
		function loadOne(position) {
			if (position >= group.length) { done(end); return; }
			loadNode(group[position], position, function () { oneDone(); loadOne(position + 1); });
		}
		if (useParallel) {
			// Families retain actual dependencies, parser contracts and the selected
			// serial origin policy. Other families do not inherit a global fence.
			var batch = {};
			topology.groups.forEach(function (family) {
				var owner = { complete: false, family: family, batch: batch, waitOwners: [] };
				family.releaseOwner = owner; parallelOwners.push(owner);
				function dependOn(previous) {
					if (previous && previous !== owner && !previous.complete && owner.waitOwners.indexOf(previous) === -1) { owner.waitOwners.push(previous); }
				}
				dependOn(parallelFamilyOwners[family.key]);
				if (!parallelFamilyOwners[family.key]) { parallelFamilyOwners[family.key] = owner; }
				if (!family.parallelExecution) {
					var origin = family.thirdParty ? 'thirdparty' : 'firstparty';
					dependOn(parallelSerialOwners[origin]); parallelSerialOwners[origin] = owner;
				}
				family.nodes.forEach(function (node) {
					var handle = delayedNodeHandle(node);
					if (handle && !parallelHandleOwners[handle]) { parallelHandleOwners[handle] = owner; }
					scriptExecutionKeys(node).forEach(function (key) {
						dependOn(parallelResourceOwners[key]);
						if (!parallelResourceOwners[key]) { parallelResourceOwners[key] = owner; }
					});
				});
			});
			// Every provider in this admission is declared before any family starts.
			topology.groups.forEach(function (family) {
				var owner = family.releaseOwner;
				function dependOn(dependency) {
					if (dependency && dependency !== owner && !dependency.complete && owner.waitOwners.indexOf(dependency) === -1) { owner.waitOwners.push(dependency); }
				}
				family.depKeys.forEach(function (key) { dependOn(topology.byKey[key].releaseOwner); });
				Object.keys(family.deps).forEach(function (handle) {
					var local = topology.handleToKey[handle] || (topology.byKey[handle] ? handle : '');
					dependOn(local ? topology.byKey[local].releaseOwner : (parallelHandleOwners[handle] || parallelFamilyOwners[handle]));
				});
			});
			var active = 0;
			var pumping = false;
			var finished = false;
			function startFamily(family) {
				family.releaseState = 'loading';
				active++;
				var index = 0;
				function next() {
					if (index >= family.nodes.length) {
						family.releaseState = 'complete';
						family.releaseOwner.complete = true;
						active--;
						wakeParallelWork();
						pump();
						return;
					}
					var node = family.nodes[index++];
					loadNode(node, group.indexOf(node), function () { oneDone(); next(); }, family.parallelExecution);
				}
				next();
			}
			function pump() {
				if (pumping || finished || parallelDeclarationDepth) { return; }
				pumping = true;
				var progress = true;
				while (progress) {
					progress = false;
					for (var i = 0; i < topology.groups.length; i++) {
						var family = topology.groups[i];
						if (family.releaseState) { continue; }
						var ready = family.releaseOwner.waitOwners.every(function (owner) { return owner.complete; });
						if (ready) { startFamily(family); progress = true; }
					}
					if (!progress && active === 0 && completed < group.length) {
						// Match stableOrderDelayedNodes for cyclic metadata: release the
						// first remaining family in source order, without blocking forever.
						for (var j = 0; j < topology.groups.length; j++) {
							if (!topology.groups[j].releaseState && !hasPendingExternalOwner(topology.groups[j].releaseOwner, [])) {
								mark(mode + '-dependency-cycle', '1');
								startFamily(topology.groups[j]); progress = true; break;
							}
						}
					}
				}
				pumping = false;
				if (completed >= group.length) {
					finished = true;
					var pumpIndex = parallelPumps.indexOf(pump); if (pumpIndex !== -1) { parallelPumps.splice(pumpIndex, 1); }
					done(end); scheduleParallelReadiness();
				}
			}
			function hasPendingExternalOwner(owner, seen) {
				if (owner.complete || seen.indexOf(owner) !== -1) { return false; }
				if (owner.batch !== batch) { return true; }
				seen.push(owner);
				return owner.waitOwners.some(function (dependency) { return hasPendingExternalOwner(dependency, seen); });
			}
			parallelPumps.push(pump); pump();
		} else { loadOne(0); }
	}

	function load(list, index, mode, done) {
		mode = mode || 'all';
		if (index === 0) {
			pendingScriptAdmissions++;
			var completion = done;
			var admissionCompleted = false;
			done = function () {
				if (admissionCompleted) { return; }
				admissionCompleted = true;
				pendingScriptAdmissions--;
				try { if (typeof completion === 'function') { completion(); } }
				finally { wakeParallelWork(); }
			};
		}
		while (index < list.length && (list[index].getAttribute('data-ultracache-loaded') === '1' || (!parallelExecutionSelected() && list[index].getAttribute('data-ultracache-loading') === '1'))) {
			index++;
		}

		if (index >= list.length) {
			mark(mode + '-done', '1');
			emit('ultracache:delayed-scripts-lane-done', { mode: mode, count: list.length });
			if (typeof done === 'function') {
				done();
			}
			return;
		}

		if (parallelExecutionSelected() || isExternalNode(list[index])) {
			loadExternalGroup(list, index, function (next) { load(list, next, mode, done); }, mode);
			return;
		}

		if (isInlineNode(list[index])) {
			loadInline(list[index], function () { load(list, index + 1, mode, done); }, mode);
			return;
		}

		load(list, index + 1, mode, done);
	}

	function finishDynamicBootstrapFlush() {
		dynamicBootstrapFlushReady = true;
		mark('dynamic-finder-bootstrap-ready', '1');

		if (dynamicBootstrapInteractionPending && pendingInteractionReplay) {
			dynamicBootstrapInteractionPending = false;
			if (document.readyState !== 'loading') {
				startInteractionRelease();
			} else if (!interactionTriggerPending) {
				interactionTriggerPending = true;
				mark('interaction-trigger-pending', '1');
				document.addEventListener('DOMContentLoaded', function () {
					startInteractionRelease();
				}, { once: true });
			}
		}

		if (dynamicBootstrapFullRequestPending) {
			dynamicBootstrapFullRequestPending = false;
			triggerAll();
		}
	}

	function flushDynamicBootstrapPendingScripts() {
		if (!dynamicScriptFinder || typeof dynamicScriptFinder.getPendingNodes !== 'function' || typeof dynamicScriptFinder.resolvePending !== 'function') {
			finishDynamicBootstrapFlush();
			return;
		}

		var pending = [];
		try {
			pending = dynamicScriptFinder.getPendingNodes() || [];
		} catch (e) {
			pending = [];
		}

		if (!pending.length) {
			finishDynamicBootstrapFlush();
			return;
		}

		var immediate = [];
		for (var i = 0; i < pending.length; i++) {
			var node = pending[i];
			var src = ultracacheData(node, 'src');
			var route = classifyDynamicScript(node, src);
			try {
				dynamicScriptFinder.resolvePending(node, route);
			} catch (e) {}
			if (!route || route.lane !== 'delay') {
				immediate.push(node);
			}
		}

		mark('dynamic-finder-pending', pending.length);
		mark('dynamic-finder-immediate', immediate.length);
		if (!immediate.length) {
			finishDynamicBootstrapFlush();
			return;
		}

		preparePreDependencyInlineIndex(immediate);
		load(immediate, 0, 'dynamic-defer', finishDynamicBootstrapFlush);
	}

	function pendingDelayedScripts() {
		return queryDelayedScripts().filter(function (node) {
			return node && node.getAttribute('data-ultracache-loading') !== '1' && node.getAttribute('data-ultracache-loaded') !== '1';
		});
	}

	function stopInteractionCapture() {
		autoEvents.forEach(function (eventName) {
			window.removeEventListener(eventName, captureInteraction, true);
		});
		if (interactionCaptureTimer !== null) {
			clearTimeout(interactionCaptureTimer);
			interactionCaptureTimer = null;
		}
	}

	function notifyFirstPartyLaneCompleted(reason) {
		if (firstPartyLaneCompleted) {
			return;
		}

		firstPartyLaneCompleted = true;
		mark('firstparty-completed-by', reason || 'unknown');
		var capturedInteractionPending = interactionCaptureTimer !== null && pendingInteractionReplay;
		stopInteractionCapture();
		if (interactionWaitForFullRun || capturedInteractionPending) {
			interactionWaitForFullRun = false;
			mark('interaction-waiting-for-full-run', '0');
			replayPendingInteraction();
		}
	}

	function runParallelFullRelease(list) {
		// A single admission graph owns initial and runtime-created families.
		// Origin switches add only their selected serial edges, not a global fence.
		var split = splitDelayedFullReleaseLanes(list);
		mark('all-started', '1'); mark('all-count', list.length);
		mark('firstparty-count', split.early.length); mark('thirdparty-count', split.late.length);
		mark('execution-model', 'shared-dependency-graph');
		emit('ultracache:delayed-scripts-start', { mode: 'shared', count: list.length, firstParty: split.early.length, thirdParty: split.late.length });
		function finish() {
			if (fullRunCompleted) { return; }
			if (pendingScriptAdmissions || parallelDeclarationDepth) {
				waitForParallelCondition(function () { return !pendingScriptAdmissions; }, finish); return;
			}
			if (pendingInlineRegistry.length) { pendingFullCompletion = finish; mark('all-done', 'pending-inline-registry'); return; }
			if (readyActive) {
				// Ready callbacks can admit child scripts. Revisit the existing
				// settlement checks after releasing the late phase's callbacks.
				flushReadyHold('thirdparty'); finish(); return;
			}
			pendingFullCompletion = null; fullRunCompleted = true; stopInteractionCapture();
			mark('thirdparty-done', '1'); mark('all-done', scriptReleaseFailures ? 'with-errors' : (list.length ? '1' : 'empty'));
			emit('ultracache:delayed-scripts-done', { mode: 'shared', count: list.length, firstParty: split.early.length, thirdParty: split.late.length, outcome: scriptReleaseFailures ? 'degraded' : 'complete', failed: scriptReleaseFailures });
			if (interactionWaitForFullRun) { interactionWaitForFullRun = false; mark('interaction-waiting-for-full-run', '0'); replayPendingInteraction(); }
		}
		parallelDeclarationDepth++;
		beginReadyHold(); mark('firstparty-started', '1'); mark('thirdparty-started', '1');
		startOrderedFetchScheduler(list);
		if (list.length) { load(list, 0, 'full', function () {}); }
		// Providers are registered before this phase admits dynamically found work.
		setDynamicScriptFinderReleasePhase(2);
		waitForParallelCondition(function () { return parallelReadinessReached(false); }, function () {
			flushReadyHold('firstparty');
			// As in the serial path, local scripts behind a late boundary
			// register ready callbacks until that phase has finished evaluating.
			beginReadyHold(); mark('firstparty-done', '1');
			emit('ultracache:delayed-scripts-lane-done', { mode: 'firstparty', count: split.early.length });
		});
		waitForParallelCondition(function () { return parallelReadinessReached(true); }, function () { notifyFirstPartyLaneCompleted('full-shared'); });
		waitForParallelCondition(function () { return !pendingScriptAdmissions; }, finish);
		parallelDeclarationDepth--; wakeParallelWork();
	}

	function run() {
		counts();

		var list = stableOrderDelayedNodes(pendingDelayedScripts());

		preparePreDependencyInlineIndex(list);

		if (parallelExecutionSelected()) { runParallelFullRelease(list); return; }

		if (!list.length) {
			if (pendingInlineRegistry.length) {
				pendingFullCompletion = run;
				mark('all-done', 'pending-inline-registry');
				return;
			}
			setDynamicScriptFinderReleasePhase(2);
			waitForParallelCondition(function () { return !pendingScriptAdmissions; }, function () {
				if (fullRunCompleted) { return; }
				fullRunCompleted = true;
				stopInteractionCapture();
				// Interaction release may already have consumed the entire list.
				// Its real failures still belong to this release's terminal result.
				mark('all-done', scriptReleaseFailures ? 'with-errors' : 'empty');
				emit('ultracache:delayed-scripts-done', { mode: 'split', count: 0, firstParty: 0, thirdParty: 0,
					outcome: scriptReleaseFailures ? 'degraded' : 'complete', failed: scriptReleaseFailures });
				interactionWaitForFullRun = false;
				replayPendingInteraction();
			});
			return;
		}

		var releaseSplit = splitDelayedFullReleaseLanes(list);
		var firstParty = releaseSplit.early;
		var thirdParty = releaseSplit.late;

		mark('all-started', '1');
		mark('all-count', list.length);
		mark('firstparty-count', firstParty.length);
		mark('thirdparty-count', thirdParty.length);
		mark('execution-model', 'firstparty-then-thirdparty');
		emit('ultracache:delayed-scripts-start', { mode: 'split', count: list.length, firstParty: firstParty.length, thirdParty: thirdParty.length });

		function finishAll() {
			// The final native load event can admit children through later listeners.
			// Observe task settlement in serial mode as well as in the shared graph.
			waitForParallelCondition(function () { return !pendingScriptAdmissions; }, finalizeAll);
		}

		function finalizeAll() {
			if (fullRunCompleted) { return; }
			if (pendingInlineRegistry.length) {
				pendingFullCompletion = finishAll;
				mark('all-done', 'pending-inline-registry');
				return;
			}
			pendingFullCompletion = null;
			fullRunCompleted = true;
			stopInteractionCapture();
			mark('all-done', scriptReleaseFailures ? 'with-errors' : '1');
			emit('ultracache:delayed-scripts-done', { mode: 'split', count: list.length, firstParty: firstParty.length, thirdParty: thirdParty.length,
				outcome: scriptReleaseFailures ? 'degraded' : 'complete', failed: scriptReleaseFailures });

			if (interactionWaitForFullRun) {
				interactionWaitForFullRun = false;
				mark('interaction-waiting-for-full-run', '0');
				replayPendingInteraction();
			}
		}

		function runThirdPartyLane() {
			setDynamicScriptFinderReleasePhase(2);

			/*
			 * Runtime-created third-party scripts can be discovered while the
			 * first-party lane is executing. Re-read the inert queue at the exact
			 * third-party boundary so those scripts join the same release rather
			 * than becoming stranded after the initial run() snapshot.
			 */
			thirdParty = stableOrderDelayedNodes(pendingDelayedScripts());

			if (!thirdParty.length) {
				mark('thirdparty-done', 'empty');
				finishAll();
				return;
			}

			mark('thirdparty-started', '1');
			// This lane can also contain local scripts behind an authored
			// boundary. Their ready callbacks still belong after script evaluation.
			beginReadyHold();
			load(thirdParty, 0, 'thirdparty', function () {
				flushReadyHold('thirdparty');
				finishAll();
			});
		}

		if (!firstParty.length) {
			mark('firstparty-done', 'empty');
			notifyFirstPartyLaneCompleted('full-empty');
			runThirdPartyLane();
			return;
		}

		setDynamicScriptFinderReleasePhase(1);
		beginReadyHold();
		mark('firstparty-started', '1');
		startOrderedFetchScheduler(firstParty);
		load(firstParty, 0, 'firstparty', function () {
			flushReadyHold('firstparty');
			notifyFirstPartyLaneCompleted('full');
			runThirdPartyLane();
		});
	}

	function triggerAll() {
		if (!dynamicBootstrapFlushReady) {
			dynamicBootstrapFullRequestPending = true;
			mark('dynamic-finder-full-release-pending', '1');
			return;
		}
		if (allDone) {
			return;
		}

		if (holdForMinimumRelease('full')) {
			return;
		}

		if (interactionReleaseInProgress) {
			fullTriggerPending = true;
			mark('interaction-full-trigger-pending', '1');
			return;
		}

		allDone = true;
		run();
	}

	function interactionNodeIsEligible(node) {
		if (!node) {
			return false;
		}

		if (!isThirdPartyDelayedNode(node)) {
			return true;
		}

		// All-third-party also selects functional scripts. Their handlers must
		// exist before replay; an origin alone does not identify tracking code.
		var reason = ultracacheData(node, 'delay-reason');
		return reason === 'functional-third-party' || reason === 'all-third-party';
	}

	var interactionReplayPriorities = {
		mousemove: 1,
		touchstart: 2,
		pointerdown: 3,
		keydown: 4,
		click: 5
	};

	function rememberInteractionForReplay(event) {
		if (!event || !event.type || !event.target || typeof event.target.dispatchEvent !== 'function') {
			return;
		}

		var early = window.__ultracacheDelayedJsEarlyInteractionV125;
		if (early && early.notification) { early.notification.capture(event); }
		scheduleInteractionReadiness();
		var type = String(event.type || '').toLowerCase();
		var priority = interactionReplayPriorities[type] || 0;
		if (pendingInteractionReplay && priority < pendingInteractionReplay.priority) {
			return;
		}

		pendingInteractionReplay = {
			type: type,
			priority: priority,
			target: event.target
		};
		mark('interaction-replay-pending', type);
	}

	function replayPendingInteraction() {
		var snapshot = pendingInteractionReplay;
		pendingInteractionReplay = null;
		var early = window.__ultracacheDelayedJsEarlyInteractionV125;
		if (early && early.notification) {
			replayDispatchInProgress = true;
			try {
				deliverQueueReadyInteractions();
				mark('interaction-notified', snapshot ? snapshot.type : 'ready');
			} finally { replayDispatchInProgress = false; }
		}
	}

	function releaseInteractionLane(done) {
		setDynamicScriptFinderReleasePhase(1);
		counts();

		var pending = pendingDelayedScripts();
		preparePreDependencyInlineIndex(pending);
		var interactionLane = dependencyAwareInteractionNodes(pending);

		mark('interaction-release-scope', 'all-delayed-queues');
		mark('interaction-release-count', interactionLane.length);

		if (!interactionLane.length) {
			notifyFirstPartyLaneCompleted('interaction-empty');
			done(false);
			return;
		}

		beginReadyHold();
		startOrderedFetchScheduler(interactionLane);
		load(interactionLane, 0, 'interaction', function () {
			flushReadyHold('interaction');
			notifyFirstPartyLaneCompleted('interaction');
			done(true);
		});
	}

	function finishInteractionRelease(released) {
		interactionReleaseInProgress = false;
		interactionTriggerPending = false;
		mark('interaction-trigger-pending', '0');
		mark('interaction-release-in-progress', '0');

		replayPendingInteraction();

		// The selected interaction releases every delayed queue. Make local and
		// functional handlers available for replay first, then continue the rest
		// even when Infinite has no fallback timer to request a full release.
		fullTriggerPending = false;
		mark('interaction-full-trigger-pending', '0');
		triggerAll();
	}

	function startInteractionRelease() {
		if (interactionReleaseInProgress || firstPartyLaneCompleted) {
			return;
		}

		if (holdForMinimumRelease('interaction')) {
			return;
		}

		interactionReleaseInProgress = true;
		mark('interaction-release-in-progress', '1');
		releaseInteractionLane(finishInteractionRelease);
	}

	/*
	 * Visitor triggers release all delayed queues. First make local/functional
	 * handlers available, replay the captured interaction, then release the
	 * remaining delayed scripts through the same full-release path as timers.
	 * The original browser event retains its native default behavior.
	 */
	function captureInteraction(event) {
		if (replayDispatchInProgress || fullRunCompleted || firstPartyLaneCompleted) {
			return;
		}

		// Observe before target handlers can stop propagation. Start in the next
		// task so newly installed handlers cannot also receive the original event.
		// Observation stays passive: the visitor retains the native interaction.
		rememberInteractionForReplay(event);
		if (interactionCaptureTimer === null) {
			interactionCaptureTimer = setTimeout(function () {
				interactionCaptureTimer = null;
				triggerAllFromInteraction();
			}, 0);
		}
	}

	function triggerAllFromInteraction(event) {
		if (replayDispatchInProgress) {
			return;
		}

		if (fullRunCompleted || firstPartyLaneCompleted) {
			return;
		}

		rememberInteractionForReplay(event);

		if (!dynamicBootstrapFlushReady) {
			dynamicBootstrapInteractionPending = true;
			mark('dynamic-finder-interaction-release-pending', '1');
			return;
		}

		if (allDone) {
			interactionWaitForFullRun = true;
			mark('interaction-waiting-for-full-run', '1');
			return;
		}

		if (firstPartyLaneCompleted) {
			pendingInteractionReplay = null;
			return;
		}

		if (interactionReleaseInProgress) {
			return;
		}

		if (document.readyState !== 'loading') {
			startInteractionRelease();
			return;
		}

		if (interactionTriggerPending) {
			return;
		}

		interactionTriggerPending = true;
		mark('interaction-trigger-pending', '1');

		document.addEventListener('DOMContentLoaded', function () {
			startInteractionRelease();
		}, { once: true });
	}


	/*
	 * 3.11.25: the full loader is native-deferred. A tiny parser-early helper
	 * records the strongest configured interaction that happened while HTML was
	 * still parsing. Consume that snapshot using the exact same release state
	 * machine, without another DOM event dispatch at the notification phase.
	 */
	function consumeEarlyInteractionBootstrap() {
		var state = window.__ultracacheDelayedJsEarlyInteractionV125;
		if (!state) {
			return;
		}

		if (typeof state.stop === 'function') {
			try { state.stop(); } catch (e) {}
		}

		var snapshot = state.snapshot;
		state.snapshot = null;
		if (!snapshot || !snapshot.type || autoEvents.indexOf(String(snapshot.type).toLowerCase()) === -1) {
			mark('early-interaction-bootstrap', 'empty');
			return;
		}

		if (pendingInteractionReplay && snapshot.priority < pendingInteractionReplay.priority) {
			mark('early-interaction-bootstrap', 'lower-priority');
			return;
		}

		pendingInteractionReplay = snapshot;
		scheduleInteractionReadiness();
		mark('early-interaction-bootstrap', String(snapshot.type).toLowerCase());
		mark('interaction-replay-pending', String(snapshot.type).toLowerCase());

		if (fullRunCompleted) {
			replayPendingInteraction();
			return;
		}

		if (allDone) {
			interactionWaitForFullRun = true;
			mark('interaction-waiting-for-full-run', '1');
			return;
		}

		if (firstPartyLaneCompleted) {
			replayPendingInteraction();
			return;
		}

		if (!dynamicBootstrapFlushReady) {
			dynamicBootstrapInteractionPending = true;
			mark('dynamic-finder-interaction-release-pending', '1');
			return;
		}

		if (interactionReleaseInProgress) {
			return;
		}

		if (document.readyState !== 'loading') {
			startInteractionRelease();
			return;
		}

		if (!interactionTriggerPending) {
			interactionTriggerPending = true;
			mark('interaction-trigger-pending', '1');
			document.addEventListener('DOMContentLoaded', function () {
				startInteractionRelease();
			}, { once: true });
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


	counts();
	mark('loader', 'active');
	mark('policy', 'split-auto-start');
	mark('started-ms', started);
	mark('parallel-mode', (firstPartyParallelExecution || thirdPartyParallelExecution) ? 'configurable' : 'ordered');
	mark('firstparty-parallel-enabled', firstPartyParallelExecution ? '1' : '0');
	mark('thirdparty-parallel-enabled', thirdPartyParallelExecution ? '1' : '0');
	mark('ordered-fetch-configured', orderedFetchEnabled ? '1' : '0');
	mark('ordered-fetch-concurrency', 'browser');
	mark('auto-delay-ms', autoDelayMs);
	mark('minimum-release-ms', minimumReleaseMs);
	mark('minimum-gate-open', minimumReleaseRemainingMs() <= 0 ? '1' : '0');
	mark('auto-after-load', autoAfterLoad);
	mark('auto-timer-enabled', autoTimerEnabled ? '1' : '0');
	mark('runtime-scan-infinite-trigger-ms', runtimeScanInfiniteTriggerMs);
	mark('auto-events', autoEvents.join(','));
	mark('interaction-release-scope', 'all-delayed-queues');
	mark('interaction-replay-enabled', '1');

	flushDynamicBootstrapPendingScripts();

	if (autoEvents && autoEvents.length) {
		autoEvents.forEach(function (eventName) {
			window.addEventListener(eventName, captureInteraction, { passive: true, capture: true });
		});
	}

	consumeEarlyInteractionBootstrap();

	if (autoAfterLoad) {
		afterLoad(triggerAll, 0);
	}

	/*
	 * Infinite Delay intentionally has no visitor-facing timer. Browser Runtime
	 * Scan cannot provide a real interaction inside its isolated anonymous
	 * frame, so an authorized scan may supply a scan-only post-load trigger.
	 * The server emits this value only for verified Runtime Scan requests while
	 * Infinite is selected. Normal visitors and every timed mode keep the exact
	 * existing behavior.
	 */
	if (!autoTimerEnabled && runtimeScanInfiniteTriggerMs > 0) {
		afterLoad(function () {
			if (allDone || !queryDelayedScripts().length) {
				return;
			}

			mark('runtime-scan-infinite-triggered', '1');
			triggerAll();
		}, runtimeScanInfiniteTriggerMs);
	}

	if (autoTimerEnabled) {
		afterDomReady(triggerAll, autoDelayMs);
	}
}());
