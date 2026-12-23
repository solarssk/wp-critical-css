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
	root.addEventListener('click', event => {
		const trigger = event.target.closest('.wpcc-more');
		if (trigger) document.getElementById(trigger.getAttribute('aria-controls')).showModal();
		if (event.target.matches('dialog button[type=button]')) event.target.closest('dialog').close();
	});
	const busy = '.wpcc-running, .wpcc-queued, .wpcc-scheduled, .wpcc-sending, .wpcc-retry';
	const log = root.querySelector('.wpcc-log');
	const pause = () => document.hidden || root.querySelector('tbody :checked, dialog[open], tbody :focus-within');
	async function refresh() {
		if (pause() || (!log && !root.querySelector(busy))) return;
		const response = await fetch(location.href, { cache: 'no-store', mode: 'same-origin', redirect: 'error' });
		if (!response.ok || pause()) return;
		const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
		if (pause()) return;
		for (const selector of ['.wpcc-status', 'tbody', '.wpcc-log footer']) {
			const next = doc.querySelector('.wrap.wpcc ' + selector);
			if (next) root.querySelector(selector)?.replaceWith(next);
		}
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
