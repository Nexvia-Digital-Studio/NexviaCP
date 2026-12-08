/**
 * NexviaCP Global UX Enhancements:
 * 1. Smooth Toast Notification System (window.nexviaToast)
 * 2. Cmd+K / Ctrl+K Quick Command & Navigation Palette
 * 3. Instant tactile button feedback & clipboard copy toast
 */

function ensureToastStack() {
	let stack = document.getElementById('nx-toast-stack');
	if (!stack) {
		stack = document.createElement('div');
		stack.id = 'nx-toast-stack';
		stack.className = 'nx-toast-stack';
		stack.setAttribute('aria-live', 'polite');
		stack.setAttribute('aria-atomic', 'false');
		document.body.appendChild(stack);
	}
	return stack;
}

export function showNexviaToast(message, type = 'info', duration = 3400) {
	if (!message) return;
	const stack = ensureToastStack();
	const icons = {
		success: 'fa-circle-check',
		error: 'fa-circle-exclamation',
		warning: 'fa-triangle-exclamation',
		info: 'fa-circle-info',
	};
	const toast = document.createElement('div');
	toast.className = `nx-toast nx-toast-${type}`;
	const icon = document.createElement('i');
	icon.className = `fas ${icons[type] || icons.info} nx-toast-icon`;
	const text = document.createElement('span');
	text.className = 'nx-toast-text';
	text.textContent = String(message);
	const closeBtn = document.createElement('button');
	closeBtn.type = 'button';
	closeBtn.className = 'nx-toast-close';
	closeBtn.setAttribute('aria-label', 'Close');
	closeBtn.innerHTML = '<i class="fas fa-xmark"></i>';

	const dismiss = () => {
		if (toast.classList.contains('is-leaving')) return;
		toast.classList.add('is-leaving');
		window.setTimeout(() => toast.remove(), 220);
	};
	closeBtn.addEventListener('click', dismiss);

	toast.append(icon, text, closeBtn);
	stack.appendChild(toast);

	requestAnimationFrame(() => toast.classList.add('is-visible'));
	if (duration > 0) {
		window.setTimeout(dismiss, duration);
	}
}

function collectNavigationItems() {
	const items = [];
	const seen = new Set();

	const addFromLinks = (selector, groupLabel) => {
		document.querySelectorAll(selector).forEach((link) => {
			const href = link.getAttribute('href');
			if (!href || href === '#' || href.startsWith('javascript:') || seen.has(href)) return;
			const labelEl = link.querySelector('.main-menu-item-label, .top-bar-menu-link-label');
			const rawLabel = (labelEl?.textContent || link.getAttribute('title') || link.textContent || '')
				.replace(/\s+/g, ' ')
				.trim();
			if (!rawLabel) return;
			const cleanLabel = rawLabel.split('\n')[0].trim();
			const iconEl = link.querySelector('i.fas, i.fab, i.fa');
			const iconClass = iconEl ? iconEl.className : 'fas fa-arrow-right';
			seen.add(href);
			items.push({
				label: cleanLabel,
				href,
				group: groupLabel,
				icon: iconClass,
				external: link.getAttribute('target') === '_blank',
			});
		});
	};

	addFromLinks('.main-menu-item-link', 'Ana Menü');
	addFromLinks('.top-bar-menu-link[href]', 'Araçlar & Yönetim');
	addFromLinks('.toolbar-buttons a.button[href]', 'Bu Sayfa');

	return items;
}

function initCommandPalette() {
	const dialog = document.getElementById('nx-cmd-palette');
	if (!dialog) return;

	const input = dialog.querySelector('#nx-cmd-input');
	const list = dialog.querySelector('#nx-cmd-list');
	const empty = dialog.querySelector('#nx-cmd-empty');
	let allItems = [];
	let filtered = [];
	let activeIdx = 0;

	const renderList = () => {
		list.innerHTML = '';
		if (!filtered.length) {
			empty.hidden = false;
			return;
		}
		empty.hidden = true;
		filtered.forEach((item, idx) => {
			const li = document.createElement('li');
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className = `nx-cmd-item${idx === activeIdx ? ' is-active' : ''}`;
			btn.innerHTML = `<span class="nx-cmd-item-left"><i class="${item.icon}"></i><span class="nx-cmd-item-label"></span></span><span class="nx-cmd-item-group"></span>`;
			btn.querySelector('.nx-cmd-item-label').textContent = item.label;
			btn.querySelector('.nx-cmd-item-group').textContent = item.group;
			btn.addEventListener('mouseenter', () => {
				activeIdx = idx;
				updateActive();
			});
			btn.addEventListener('click', () => navigateTo(item));
			li.appendChild(btn);
			list.appendChild(li);
		});
	};

	const updateActive = () => {
		list.querySelectorAll('.nx-cmd-item').forEach((el, idx) => {
			el.classList.toggle('is-active', idx === activeIdx);
			if (idx === activeIdx) {
				el.scrollIntoView({ block: 'nearest' });
			}
		});
	};

	const navigateTo = (item) => {
		dialog.close();
		if (item.external) {
			window.open(item.href, '_blank', 'noopener');
		} else {
			window.location.href = item.href;
		}
	};

	const openPalette = () => {
		allItems = collectNavigationItems();
		filtered = allItems;
		activeIdx = 0;
		input.value = '';
		renderList();
		if (!dialog.open) {
			dialog.showModal();
		}
		requestAnimationFrame(() => input.focus());
	};

	input.addEventListener('input', () => {
		const q = input.value.trim().toLowerCase();
		filtered = q
			? allItems.filter(
					(it) => it.label.toLowerCase().includes(q) || it.group.toLowerCase().includes(q) || it.href.toLowerCase().includes(q),
				)
			: allItems;
		activeIdx = 0;
		renderList();
	});

	input.addEventListener('keydown', (e) => {
		if (!filtered.length) return;
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			activeIdx = (activeIdx + 1) % filtered.length;
			updateActive();
		} else if (e.key === 'ArrowUp') {
			e.preventDefault();
			activeIdx = (activeIdx - 1 + filtered.length) % filtered.length;
			updateActive();
		} else if (e.key === 'Enter') {
			e.preventDefault();
			if (filtered[activeIdx]) navigateTo(filtered[activeIdx]);
		}
	});

	dialog.addEventListener('click', (e) => {
		if (e.target === dialog) dialog.close();
	});

	document.querySelectorAll('[data-open-cmd-palette]').forEach((trigger) => {
		trigger.addEventListener('click', openPalette);
	});

	document.addEventListener('keydown', (e) => {
		if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
			e.preventDefault();
			if (dialog.open) {
				dialog.close();
			} else {
				openPalette();
			}
		}
	});
}

function enhanceClipboardFeedback() {
	document.addEventListener('click', (e) => {
		const btn = e.target.closest('.js-copy-button, .clipboard-button');
		if (!btn) return;
		// Only auto-toast legacy clipboard buttons without Alpine x-on:click
		if (btn.hasAttribute('x-on:click') || btn.hasAttribute('@click')) return;
		showNexviaToast('Panoya kopyalandı.', 'success', 2000);
	});
}

function enhanceDialogBackdropDismiss() {
	document.querySelectorAll('dialog.shortcuts').forEach((dlg) => {
		dlg.addEventListener('click', (e) => {
			if (e.target === dlg) dlg.close();
		});
	});
}

export default function initNexviaUx() {
	window.nexviaToast = showNexviaToast;
	initCommandPalette();
	enhanceClipboardFeedback();
	enhanceDialogBackdropDismiss();
}
