/* UltraCache Admin - durable errors and toast delivery outbox */
(function (window) {
	'use strict';
	const admin = window.UltraCacheAdmin;
	const { h, __, useState, useEffect, useCallback, useRef } = admin.get('core');
	const { apiRequest } = admin.get('api');
	const { Card, Button, SelectField } = admin.get('ui');
	const storageKey = 'ultracache-error-outbox:' + window.location.pathname;
	let memory = [];
	let flight = null;
	let retryTimer = null;
	let deliveryError = '';
	let mode = ((window.ultracacheData || {}).settings || {}).dashboardMessagesRetention || 'never';
	let configured = false;
	const enabled = () => mode !== 'disabled';
	const lifetime = () => ({ '1h': 3600, '12h': 43200, '24h': 86400, '7d': 604800 }[mode] || 0);
	const currentEntries = (items) => lifetime() ? items.filter(item => Math.max(Number(item.occurredAt || 0), Number(item.lastOccurredAt || 0)) > Date.now() / 1000 - lifetime()) : items;
	function pending() {
		if (!enabled()) { return []; }
		try {
			const saved = JSON.parse(window.localStorage.getItem(storageKey) || '[]');
			if (Array.isArray(saved)) {
				const all = new Map(saved.concat(memory).map((item) => [item.eventId, item]));
				return currentEntries(Array.from(all.values()));
			}
		} catch (error) { /* Memory delivery remains available when browser storage is disabled. */ }
		return currentEntries(memory);
	}
	function save(items) {
		if (!enabled()) { return; }
		memory = items;
		try {
			window.localStorage.setItem(storageKey, JSON.stringify(items));
			// Other tabs can now deliver or clear this durable work. Only failed
			// storage writes belong in this tab's independent memory fallback.
			memory = [];
		} catch (error) { /* Keep in memory until delivery succeeds. */ }
	}
	function changed() { window.dispatchEvent(new window.CustomEvent('ultracache-errors-changed')); }
	function flush() {
		if (!enabled()) { return Promise.resolve(); }
		if (flight) { return flight; }
		flight = (async function () {
			const failed = new Set(), visited = new Set(), failures = new Set();
			while (enabled()) {
				// Re-read shared ownership before every handoff: another tab
				// may have delivered or cleared work during the last request.
				const ready = pending().filter((entry) => !failed.has(entry.eventId));
				if (!ready.length) { break; }
				let item = ready.find((entry) => !visited.has(entry.eventId));
				if (!item) { visited.clear(); item = ready[0]; }
				visited.add(item.eventId);
				try {
					const result = await apiRequest('errors_update', Object.assign({ operation: 'report' }, item));
					if (result.disabled) { configure('disabled'); break; }
					save(pending().filter((entry) => entry.eventId !== item.eventId || Number(entry.occurrences || 1) > Number(item.occurrences || 1)));
				} catch (error) {
					// Keep this event for the next delivery pass, but continue
					// independent reports. Never spin on the same rejected item.
					failed.add(item.eventId);
					failures.add(error.message || String(error));
				}
			}
			deliveryError = pending().length ? Array.from(failures).join(' | ') : '';
		})().finally(function () {
			flight = null;
			changed();
			if (enabled() && pending().length && !retryTimer) {
				retryTimer = window.setTimeout(function () { retryTimer = null; flush(); }, 30000);
			}
		});
		return flight;
	}
	function recordToast(toast) {
		if (!enabled()) { return; }
		if (!toast || !toast.text) { return; }
		const eventId = toast.historyEventId || (Date.now() + '-' + Math.random().toString(36).slice(2));
		const severity = ['success', 'warning', 'error'].includes(toast.type) ? toast.type : 'info';
		queueReport({ eventId, severity, occurredAt: Math.floor(Date.now() / 1000), message: (toast.title ? toast.title + ': ' : '') + String(toast.text) });
	}
	function queueReport(item) {
		if (!enabled()) { return; }
		const items = pending();
		const index = items.findIndex((entry) => entry.eventId === item.eventId);
		if (index === -1) { save(items.concat([item])); }
		else if (Number(item.occurrences || 1) > Number(items[index].occurrences || 1)) {
			save(items.map((entry, position) => position === index ? item : entry));
		}
		changed();
		flush();
	}
	function recordAdminError(entry) {
		if (!enabled()) { return; }
		if (!entry || !['warning', 'error'].includes(entry.severity)) { return; }
		queueReport({ eventId: entry.eventId, severity: entry.severity, occurredAt: Math.floor(entry.firstAt / 1000), lastOccurredAt: Math.floor(entry.lastAt / 1000), occurrences: entry.count, kind: 'diagnostic', context: entry.context, message: entry.context + ': ' + entry.message });
	}
	function adminError(event) { recordAdminError(event.detail); }
	function configure(value) {
		const next = ['disabled', '1h', '12h', '24h', '7d', 'never'].includes(value) ? value : 'never';
		if (configured && next === mode) { return; }
		configured = true; mode = next;
		if (window.ultracacheData && window.ultracacheData.settings) { window.ultracacheData.settings.dashboardMessagesRetention = mode; }
		window.removeEventListener('ultracache-admin-error', adminError);
		window.removeEventListener('online', flush);
		if (retryTimer) { window.clearTimeout(retryTimer); retryTimer = null; }
		if (!enabled()) {
			memory = []; deliveryError = '';
			try { window.localStorage.removeItem(storageKey); } catch (error) { /* No durable outbox is used while disabled. */ }
			admin.get('core').clearNonFatalAdminErrorHistory();
		} else {
			window.addEventListener('ultracache-admin-error', adminError);
			window.addEventListener('online', flush);
			admin.get('core').getNonFatalAdminErrorHistory().forEach(recordAdminError);
			flush();
		}
		changed();
	}
	configure(mode);

	function HistoryEntries() {
		const [page, setPage] = useState(1);
		const [levels, setLevels] = useState('all');
		const [data, setData] = useState({ items: [], total: 0, allTotal: 0, open: 0, pages: 1 });
		const [busy, setBusy] = useState(false);
		const [error, setError] = useState('');
		const [feedback, setFeedback] = useState('');
		const [loaded, setLoaded] = useState(false);
		const [outbox, setOutbox] = useState(pending().length);
		const [syncError, setSyncError] = useState(deliveryError);
		const read = useRef({ sequence: 0, page, levels, active: false });
		read.current.page = page;
		read.current.levels = levels;
		const load = useCallback(async function () {
			if (!enabled() || !read.current.active || read.current.page !== page || read.current.levels !== levels) { return; }
			const sequence = ++read.current.sequence;
			const current = () => read.current.active && read.current.page === page && read.current.levels === levels && read.current.sequence === sequence;
			try {
				const result = await apiRequest('errors_get', { page, levels });
				if (result.disabled) { configure('disabled'); }
				if (!current()) { return; }
				setData(result);
				setLoaded(true);
				setError('');
				if (result.page !== page) { setPage(result.page); }
			} catch (failure) {
				if (!current()) { return; }
				setError(failure.message || String(failure));
			}
			setOutbox(pending().length);
			setSyncError(deliveryError);
		}, [page, levels]);
		useEffect(function () {
			read.current.active = true;
			load();
			window.addEventListener('ultracache-errors-changed', load);
			return function () {
				read.current.active = false;
				read.current.sequence++;
				window.removeEventListener('ultracache-errors-changed', load);
			};
		}, [load]);
		async function act(operation, id) {
			setBusy(true);
			setFeedback('');
			const clearing = operation === 'clear' ? new Set(pending().map((item) => item.eventId)) : null;
			try {
				if (clearing) { await flush(); }
				const response = await apiRequest('errors_update', { operation, id });
				if (operation === 'retry' && response.result && response.result.message) { setFeedback(String(response.result.message)); }
				if (clearing) { save(pending().filter((item) => !clearing.has(item.eventId))); }
				await load();
			} catch (failure) { setError(failure.message || String(failure)); }
			finally { setBusy(false); }
		}
		const time = (value) => new Date(value * 1000).toLocaleString();
		function selectLevel(level, checked) {
			setPage(1);
			setLevels((current) => {
				if (level === 'all') { return checked ? 'all' : 'none'; }
				const next = new Set(current === 'all' || current === 'none' ? [] : current.split(','));
				if (checked) { next.add(level); } else { next.delete(level); }
				return ['error', 'warning'].filter((item) => next.has(item)).join(',') || 'none';
			});
		}
		const severityLabel = (value) => ({ success: __('Success', 'ultracache'), info: __('Information', 'ultracache'), warning: __('Warning', 'ultracache'), error: __('Error', 'ultracache') }[value] || __('Error', 'ultracache'));
		const download = async () => {
			setBusy(true); setFeedback('');
			try {
				const messages = await apiRequest('errors_get', { export: true });
				admin.get('settings').triggerFileDownload('ultracache-dashboard-messages.json', JSON.stringify({
					format: 'ultracache-dashboard-messages', exportedAt: new Date().toISOString(), site: window.location.origin,
					scope: 'all', pendingNotifications: pending().length, messages,
				}, null, 2), 'application/json');
				setFeedback(__('Downloaded messages:', 'ultracache') + ' ' + messages.items.length);
			} catch (failure) { setError(failure.message || String(failure)); }
			finally { setBusy(false); }
		};
		return h('div', null, [
			h('fieldset', { key: 'filters', className: 'uc-dashboard-message-filters' }, [
				h('legend', { key: 'legend' }, __('Show messages', 'ultracache')),
				...[[ 'all', __('Information — all messages, including success', 'ultracache') ], [ 'error', __('Errors', 'ultracache') ], [ 'warning', __('Warnings', 'ultracache') ]].map(([value, label]) => h('label', { key: value }, [
					h('input', { key: 'input', type: 'checkbox', 'data-message-filter': value, checked: value === 'all' ? levels === 'all' : levels.split(',').includes(value), onChange: (event) => selectLevel(value, event.target.checked) }), label,
				])),
			]),
			h('div', { key: 'actions', className: 'flex flex-wrap gap-3 items-center' }, [
				h('span', { key: 'count', role: 'status' }, loaded ? (data.total + ' / ' + data.allTotal + ' ' + __('entries', 'ultracache') + ' · ' + data.open + ' ' + __('unacknowledged', 'ultracache') + (error ? ' · ' + __('last loaded data', 'ultracache') : '')) : (error ? __('Dashboard messages unavailable.', 'ultracache') : __('Loading dashboard messages…', 'ultracache'))),
				h(Button, { key: 'refresh', disabled: busy, onClick: async () => { await flush(); load(); } }, __('Refresh', 'ultracache')),
				h(Button, { key: 'download', disabled: busy, onClick: download }, __('Download JSON', 'ultracache')),
				h(Button, { key: 'clear', disabled: busy || (!data.allTotal && !outbox), onClick: () => act('clear') }, __('Empty all messages', 'ultracache')),
			]),
			error ? h('p', { key: 'error', role: 'alert' }, error) : null,
			feedback ? h('p', { key: 'feedback', role: 'status' }, feedback) : null,
			outbox ? h('p', { key: 'pending', role: 'status' }, outbox + ' ' + __('notification(s) waiting to be saved. Delivery will retry automatically.', 'ultracache') + (syncError ? ' ' + syncError : '')) : null,
			h('div', { key: 'table-wrap', style: { overflowX: 'auto', marginTop: '16px' } }, h('table', { className: 'uc-error-history-table', 'aria-label': __('Dashboard messages', 'ultracache') }, [
				h('thead', { key: 'head' }, h('tr', null, [__('Last seen', 'ultracache'), __('Message', 'ultracache'), __('Occurrences', 'ultracache'), __('Status / Actions', 'ultracache')].map((label) => h('th', { key: label, scope: 'col' }, label)))),
				h('tbody', { key: 'body' }, data.items.length ? data.items.map((item) => h('tr', { key: item.id, 'data-error-id': item.id, 'data-message-severity': item.severity || 'error' }, [
					h('td', { key: 'time' }, [time(item.lastSeen), h('small', { key: 'first', style: { display: 'block' } }, __('First seen:', 'ultracache') + ' ' + time(item.firstSeen))]),
					h('td', { key: 'message', style: { overflowWrap: 'anywhere' } }, [h('span', { key: 'severity', className: 'uc-dashboard-message-level uc-dashboard-message-level--' + (item.severity || 'error') }, severityLabel(item.severity)), h('div', { key: 'text' }, item.message), h('small', { key: 'code' }, item.source + ' / ' + item.code), Object.keys(item.context || {}).length ? h('details', { key: 'details' }, [h('summary', { key: 'summary' }, __('Details', 'ultracache')), h('pre', { key: 'context', style: { whiteSpace: 'pre-wrap' } }, JSON.stringify(item.context, null, 2))]) : null]),
					h('td', { key: 'count' }, item.occurrences),
					h('td', { key: 'actions' }, [h('div', { key: 'status' }, item.resolvedAt ? __('Acknowledged / recovered', 'ultracache') : __('Unacknowledged', 'ultracache')), !item.resolvedAt && item.retryable ? h(Button, { key: 'retry', disabled: busy, onClick: () => act('retry', item.id) }, __('Retry', 'ultracache')) : null, !item.resolvedAt ? h(Button, { key: 'reset', disabled: busy, onClick: () => act('reset', item.id) }, __('Reset message', 'ultracache')) : null]),
				])) : h('tr', null, h('td', { colSpan: 4 }, loaded ? __('No messages match these filters.', 'ultracache') : (error ? __('Dashboard messages unavailable.', 'ultracache') : __('Loading dashboard messages…', 'ultracache'))))),
			])),
			h('div', { key: 'pagination', className: 'flex gap-3 items-center', style: { marginTop: '16px' } }, [h(Button, { key: 'prev', disabled: busy || page <= 1, onClick: () => setPage(page - 1) }, __('Previous', 'ultracache')), h('span', { key: 'page' }, page + ' / ' + data.pages), h(Button, { key: 'next', disabled: busy || page >= data.pages, onClick: () => setPage(page + 1) }, __('Next', 'ultracache'))]),
		]);
	}
	function ErrorHistoryCard({ settings, onSettingChange, busy }) {
		const value = settings.dashboardMessagesRetention || 'never';
		return h(Card, { title: __('Dashboard messages', 'ultracache'), description: __('Save dashboard notifications here after their toast disappears. Reset acknowledges a saved message.', 'ultracache') }, [
			h(SelectField, {
				key: 'retention', label: __('Auto-clear messages after', 'ultracache'),
				description: __('Delete saved messages after the selected time since their last occurrence. Scheduled cleanup runs through WordPress cron. Disable dashboard messages bypasses message storage, history requests and the delivery queue. Toast notifications remain visible. Never keeps messages until you clear them.', 'ultracache'),
				value, disabled: busy, dataSettingKey: 'dashboardMessagesRetention',
				onChange: value => onSettingChange('dashboardMessagesRetention', value),
				options: [
					{ value: 'disabled', label: __('Disable dashboard messages', 'ultracache') },
					{ value: '1h', label: __('1 hour', 'ultracache') },
					{ value: '12h', label: __('12 hours', 'ultracache') },
					{ value: '24h', label: __('24 hours', 'ultracache') },
					{ value: '7d', label: __('7 days', 'ultracache') },
					{ value: 'never', label: __('Never', 'ultracache') },
				],
			}),
			value !== 'disabled' ? h(HistoryEntries, { key: 'history' }) : null,
		]);
	}
	admin.define('errorHistory', { recordToast, flush, configure, ErrorHistoryCard });
})(window);
