// Refresh only live data. Leave searches, settings, selections and open details alone.
(() => {
	const root = document.querySelector('.wrap.wpcc');
	const edit = root?.querySelector('.wpcc-edit');
	edit?.addEventListener('toggle', () => {
		if (!edit.open) {
			edit.querySelector('form').reset();
			edit.querySelector('#wpcc-key').value = '';
		}
	});
	const copy = root?.querySelector('#wpcc-copy');
	if (copy) {
		const report = root.querySelector('#wpcc-report');
		copy.hidden = false;
		copy.addEventListener('click', async () => {
			try {
				await navigator.clipboard.writeText(report.value);
				copy.textContent = copy.dataset.copied;
			} catch {
				report.focus();
				report.select();
			}
		});
	}
	if (!root?.querySelector('tbody')) return;
	const all = root.querySelector('#wpcc-all');
	const items = () => [...root.querySelectorAll('tbody input[name="items[]"]:enabled')];
	function syncSelection() {
		if (!all) return;
		const rows = items();
		const checked = rows.filter(row => row.checked).length;
		const toolbar = all.closest('.wpcc-toolbar');
		toolbar.querySelector('.wpcc-bulk').hidden = !checked;
		toolbar.querySelector('form[method="get"]').hidden = Boolean(checked);
		toolbar.classList.toggle('has-selection', checked > 0);
		all.parentElement.hidden = !rows.length;
		all.checked = checked > 0 && checked === rows.length;
		all.indeterminate = checked > 0 && checked < rows.length;
		const count = root.querySelector('.wpcc-count');
		count.textContent = checked ? count.dataset.label + ' · ' + checked : '';
	}
	root.addEventListener('change', ({ target }) => {
		if (target.id === 'wpcc-rows') target.form.requestSubmit();
		if (target === all) {
			for (const item of items()) item.checked = all.checked;
		}
		if (target.type === 'checkbox') syncSelection();
	});
	window.addEventListener('pageshow', syncSelection);
	syncSelection();
	root.addEventListener('click', event => {
		const trigger = event.target.closest('.wpcc-more');
		if (trigger) document.getElementById(trigger.getAttribute('aria-controls')).showModal();
		if (event.target.matches('dialog button[type=button]')) event.target.closest('dialog').close();
	});
	const busy = '.wpcc-running, .wpcc-queued, .wpcc-scheduled, .wpcc-sending, .wpcc-retry';
	const log = root.querySelector('.wpcc-log');
	const pause = () => document.hidden || root.querySelector('tbody :checked, dialog[open], tbody :focus-within, .wpcc-pages :focus-within');
	async function refresh() {
		if (pause() || (!log && !root.querySelector(busy))) return;
		const response = await fetch(location.href, { cache: 'no-store', mode: 'same-origin', redirect: 'error' });
		if (!response.ok || pause()) return;
		const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
		if (pause()) return;
		for (const selector of ['.wpcc-status', '.wpcc-total', 'tbody', '.wpcc-pages']) {
			const next = doc.querySelector('.wrap.wpcc ' + selector);
			if (next) root.querySelector(selector)?.replaceWith(next);
		}
		syncSelection();
	}
	async function poll() {
		try {
			await refresh();
		} catch {
			// A temporary connection failure must leave the last snapshot usable.
		} finally {
			setTimeout(poll, 15000);
		}
	}
	setTimeout(poll, 15000);
})();
