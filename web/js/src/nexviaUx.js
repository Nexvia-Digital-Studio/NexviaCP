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

	const addFromLinks = (selector, fallbackGroup) => {
		document.querySelectorAll(selector).forEach((link) => {
			const href = link.getAttribute('href');
			if (!href || href === '#' || href.startsWith('javascript:') || seen.has(href)) return;
			const labelEl = link.querySelector(
				'.nx-nav-label, .main-menu-item-label, .top-bar-menu-link-label',
			);
			const rawLabel = (
				labelEl?.textContent ||
				link.getAttribute('title') ||
				link.textContent ||
				''
			)
				.replace(/\s+/g, ' ')
				.trim();
			if (!rawLabel) return;
			const cleanLabel = rawLabel.split('\n')[0].trim();
			const iconEl = link.querySelector('i.fas, i.fab, i.fa');
			const iconClass = iconEl
				? iconEl.className.replace(/\bnx-nav-icon\b/g, '').trim()
				: 'fas fa-arrow-right';
			const groupEl = link.closest('.nx-nav-group');
			const groupLabel = groupEl?.getAttribute('data-group-label') || fallbackGroup;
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

	addFromLinks('.nx-sidebar .nx-nav-link[href]', 'Ana Menü');
	addFromLinks('.main-menu-item-link[href]', 'Ana Menü');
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
					(it) =>
						it.label.toLowerCase().includes(q) ||
						it.group.toLowerCase().includes(q) ||
						it.href.toLowerCase().includes(q),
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

function initSidebar() {
	const sidebar = document.getElementById('nx-sidebar');
	if (!sidebar) return;

	const backdrop = document.querySelector('.nx-sidebar-backdrop');
	const openBtns = document.querySelectorAll('[data-open-sidebar]');
	const closeBtns = document.querySelectorAll('[data-close-sidebar]');
	const toggleBtns = document.querySelectorAll('[data-toggle-sidebar]');
	const desktopMq = window.matchMedia('(min-width: 1024px)');
	const mainContent = document.querySelector('.app-content');
	const topbar = document.querySelector('.nx-topbar');

	const syncSidebarAria = () => {
		const isDesktop = desktopMq.matches;
		const isOpen = sidebar.classList.contains('is-open');
		if (isDesktop) {
			sidebar.removeAttribute('role');
			sidebar.removeAttribute('aria-modal');
			if (backdrop) {
				backdrop.hidden = true;
				backdrop.classList.remove('is-visible');
			}
			if (mainContent) mainContent.inert = false;
			if (topbar) topbar.inert = false;
			openBtns.forEach((b) => {
				b.setAttribute('aria-expanded', 'false');
			});
		} else {
			sidebar.setAttribute('role', 'dialog');
			if (isOpen) {
				sidebar.setAttribute('aria-modal', 'true');
			} else {
				sidebar.removeAttribute('aria-modal');
			}
		}
	};

	const openDrawer = () => {
		if (desktopMq.matches) return;
		sidebar.classList.add('is-open');
		sidebar.setAttribute('role', 'dialog');
		sidebar.setAttribute('aria-modal', 'true');
		if (backdrop) {
			backdrop.hidden = false;
			requestAnimationFrame(() => backdrop.classList.add('is-visible'));
		}
		if (mainContent) mainContent.inert = true;
		if (topbar) topbar.inert = true;
		openBtns.forEach((b) => {
			b.setAttribute('aria-expanded', 'true');
		});
		const closeTarget = sidebar.querySelector('[data-close-sidebar]');
		if (closeTarget) closeTarget.focus({ preventScroll: true });
	};

	const closeDrawer = (restoreFocus = true) => {
		if (!sidebar.classList.contains('is-open')) return;
		sidebar.classList.remove('is-open');
		sidebar.removeAttribute('aria-modal');
		if (backdrop) {
			backdrop.classList.remove('is-visible');
			window.setTimeout(() => {
				if (!sidebar.classList.contains('is-open')) backdrop.hidden = true;
			}, 220);
		}
		if (mainContent) mainContent.inert = false;
		if (topbar) topbar.inert = false;
		openBtns.forEach((b) => {
			b.setAttribute('aria-expanded', 'false');
		});
		if (restoreFocus && openBtns[0]) {
			openBtns[0].focus({ preventScroll: true });
		}
	};

	openBtns.forEach((btn) => {
		btn.addEventListener('click', openDrawer);
	});
	closeBtns.forEach((btn) => {
		btn.addEventListener('click', () => closeDrawer(true));
	});

	toggleBtns.forEach((btn) => {
		btn.addEventListener('click', () => {
			if (!desktopMq.matches) {
				closeDrawer(true);
				return;
			}
			const collapsed = document.documentElement.classList.toggle('nx-sidebar-collapsed');
			try {
				localStorage.setItem('nx_sidebar_collapsed', collapsed ? '1' : '0');
			} catch (_e) {}
		});
	});

	document.addEventListener('keydown', (e) => {
		if (e.key === 'Escape' && sidebar.classList.contains('is-open')) {
			closeDrawer(true);
		}
		if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'b' && desktopMq.matches) {
			const tag = (e.target?.tagName || '').toLowerCase();
			if (tag === 'input' || tag === 'textarea' || e.target?.isContentEditable) return;
			e.preventDefault();
			const collapsed = document.documentElement.classList.toggle('nx-sidebar-collapsed');
			try {
				localStorage.setItem('nx_sidebar_collapsed', collapsed ? '1' : '0');
			} catch (_err) {}
		}
	});

	desktopMq.addEventListener('change', () => {
		if (desktopMq.matches) {
			sidebar.classList.remove('is-open');
		}
		syncSidebarAria();
	});

	syncSidebarAria();
}

function enhanceWorkspaceLayout() {
	const pageHead = document.querySelector('.nx-page-head');
	const actionsSlot = pageHead?.querySelector('.nx-page-head-actions');
	const toolbar = document.querySelector('.app-content > .toolbar');

	if (pageHead && actionsSlot && toolbar) {
		// Remove legacy mobile-only H1 inside .container so accessibility sees strictly one H1 per page
		document.querySelectorAll('.app-content > .container > h1.u-hide-desktop').forEach((h1) => {
			h1.remove();
		});

		const toolbarInner = toolbar.querySelector('.toolbar-inner');
		const toolbarButtons = toolbarInner?.querySelector('.toolbar-buttons');
		const toolbarRight = toolbarInner?.querySelector('.toolbar-right');
		const hasExtraButtonGroup =
			toolbarInner && toolbarInner.querySelectorAll(':scope > .toolbar-buttons').length > 1;

		// Dock primary & secondary action buttons cleanly into the right side of the page header (Coolify-style)
		if (toolbarButtons && !hasExtraButtonGroup) {
			actionsSlot.appendChild(toolbarButtons);
		}

		// Collapse empty toolbar bar when all controls moved into the header
		if (toolbarInner) {
			const remainingChildren = Array.from(toolbarInner.children).filter(
				(el) => el.textContent.trim() !== '' || el.querySelector('input, select, button, a'),
			);
			if (remainingChildren.length === 0) {
				toolbar.classList.add('nx-toolbar-empty');
			} else if (toolbarRight) {
				toolbar.classList.add('nx-toolbar-filterbar');
			}
		}
	}

	// Ensure search inputs always have a clean placeholder (never an unlabeled blank box)
	const isTr =
		document.documentElement.lang?.toLowerCase().startsWith('tr') ||
		document.body.classList.contains('lang-tr');
	document.querySelectorAll('.toolbar-search .js-search-input').forEach((input) => {
		if (!input.getAttribute('placeholder')) {
			input.setAttribute('placeholder', isTr ? 'Kaynaklarda ara...' : 'Search resources...');
		}
	});
}

function getPageRowIcon() {
	const cls = document.body.classList;
	if (cls.contains('page-web')) return 'fa-globe';
	if (cls.contains('page-mail')) return 'fa-envelope';
	if (cls.contains('page-dns')) return 'fa-book-atlas';
	if (cls.contains('page-db')) return 'fa-database';
	if (cls.contains('page-cron')) return 'fa-clock';
	if (cls.contains('page-backup')) return 'fa-box-archive';
	if (cls.contains('page-api_services') || cls.contains('page-api')) return 'fa-bolt';
	if (cls.contains('page-docker')) return 'fa-cubes';
	if (cls.contains('page-demo')) return 'fa-flask';
	if (cls.contains('page-server')) return 'fa-microchip';
	if (cls.contains('page-firewall')) return 'fa-shield-halved';
	if (cls.contains('page-ip')) return 'fa-network-wired';
	if (cls.contains('page-package')) return 'fa-box-open';
	if (cls.contains('page-log')) return 'fa-clock-rotate-left';
	if (cls.contains('page-updates')) return 'fa-arrows-rotate';
	if (cls.contains('page-search')) return 'fa-magnifying-glass';
	return 'fa-cube';
}

function enhanceDataTables() {
	const isUserPage = document.body.classList.contains('page-user');
	const rowIconClass = getPageRowIcon();

	document.querySelectorAll('.units-table').forEach((table) => {
		// Wrap wide tables in a safe horizontal scroll frame so they never clip the fixed sidebar
		if (!table.parentElement?.classList.contains('nx-table-scroll')) {
			const shell = document.createElement('div');
			shell.className = 'nx-table-shell';
			const scroll = document.createElement('div');
			scroll.className = 'nx-table-scroll';
			table.parentNode.insertBefore(shell, table);
			scroll.appendChild(table);
			shell.appendChild(scroll);

			// Attach immediate .units-table-footer seamlessly into the bottom of the card shell
			const nextEl = shell.nextElementSibling;
			if (nextEl?.classList.contains('units-table-footer')) {
				nextEl.classList.add('nx-table-footer-attached');
				shell.appendChild(nextEl);
			}
		}

		// Prepend Coolify-style resource icon tile (or user initial avatar) inside primary heading cells
		table.querySelectorAll('.units-table-row .units-table-heading-cell').forEach((cell) => {
			if (cell.querySelector('.nx-row-icon, .nx-row-avatar')) return;
			// Remove redundant inline status icon in heading cell (e.g. list_api.php) since status has its own pill column
			cell
				.querySelectorAll(':scope > i.fas.fa-circle-check, :scope > i.fas.fa-circle-xmark')
				.forEach((ic) => {
					ic.remove();
				});
			const anchor = cell.querySelector('a');
			const labelText = (anchor?.textContent || cell.textContent || '').trim();
			const badge = document.createElement('span');
			if (isUserPage) {
				badge.className = 'nx-row-avatar';
				badge.setAttribute('aria-hidden', 'true');
				badge.textContent = (labelText.charAt(0) || 'U').toUpperCase();
			} else {
				badge.className = 'nx-row-icon';
				badge.setAttribute('aria-hidden', 'true');
				badge.innerHTML = `<i class="fas ${rowIconClass}"></i>`;
			}
			const wrap = document.createElement('div');
			wrap.className = 'nx-row-title-wrap';
			const textBox = document.createElement('div');
			textBox.className = 'nx-row-title-text';

			const nodesToMove = [];
			cell.childNodes.forEach((node) => {
				if (node.nodeType === 1 && node.classList.contains('u-hide-desktop')) return;
				nodesToMove.push(node);
			});
			nodesToMove.forEach((node) => {
				textBox.appendChild(node);
			});

			wrap.append(badge, textBox);
			cell.appendChild(wrap);
		});

		// Upgrade standalone legacy status check/cross/minus icons inside data cells to Coolify status pills
		table.querySelectorAll('.units-table-row .units-table-cell').forEach((cell) => {
			if (
				cell.classList.contains('units-table-heading-cell') ||
				cell.querySelector('.units-table-row-actions, input, button, select')
			) {
				return;
			}
			const icons = cell.querySelectorAll(':scope > i.fas');
			if (icons.length !== 1) return;
			const icon = icons[0];
			// Ensure no other meaningful text besides hidden mobile label
			const nonHiddenText = Array.from(cell.childNodes)
				.filter((n) => n.nodeType === 3)
				.map((n) => n.textContent.trim())
				.join('');
			if (nonHiddenText.length > 0) return;

			const title = (icon.getAttribute('title') || '').trim();
			if (icon.classList.contains('fa-circle-check')) {
				const pill = document.createElement('span');
				pill.className = 'nx-status-pill is-ok';
				pill.title = title;
				pill.innerHTML = '<span class="nx-status-dot"></span><span class="nx-status-text"></span>';
				pill.querySelector('.nx-status-text').textContent = title || 'Active';
				icon.replaceWith(pill);
			} else if (icon.classList.contains('fa-circle-xmark')) {
				const pill = document.createElement('span');
				pill.className = 'nx-status-pill is-off';
				pill.title = title;
				pill.innerHTML = '<span class="nx-status-dot"></span><span class="nx-status-text"></span>';
				pill.querySelector('.nx-status-text').textContent = title || 'Disabled';
				icon.replaceWith(pill);
			} else if (icon.classList.contains('fa-circle-minus')) {
				const dash = document.createElement('span');
				dash.className = 'nx-status-dash';
				dash.title = title;
				dash.textContent = '—';
				icon.replaceWith(dash);
			}
		});
	});
}

function initThemeToggle() {
	const applyTheme = (theme) => {
		document.documentElement.setAttribute('data-theme', theme);
		const darkLink = document.querySelector('link[href*="/css/themes/dark.min.css"]');
		if (darkLink) {
			darkLink.disabled = theme !== 'dark';
		}
		try {
			localStorage.setItem('nx_theme', theme);
		} catch (_e) {}
	};

	document.querySelectorAll('[data-toggle-theme]').forEach((btn) => {
		btn.addEventListener('click', () => {
			const current = document.documentElement.getAttribute('data-theme') || 'default';
			applyTheme(current === 'dark' ? 'default' : 'dark');
		});
	});
}

function initPasswordToggles() {
	document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
		btn.addEventListener('click', () => {
			const targetId = btn.getAttribute('data-toggle-password');
			const input = targetId ? document.getElementById(targetId) : null;
			if (!input) return;
			const reveal = input.type === 'password';
			input.type = reveal ? 'text' : 'password';
			const icon = btn.querySelector('i');
			if (icon) {
				icon.classList.toggle('fa-eye', !reveal);
				icon.classList.toggle('fa-eye-slash', reveal);
			}
			input.focus();
		});
	});
}

export default function initNexviaUx() {
	window.nexviaToast = showNexviaToast;
	initThemeToggle();
	initPasswordToggles();
	initSidebar();
	enhanceWorkspaceLayout();
	enhanceDataTables();
	initCommandPalette();
	enhanceClipboardFeedback();
	enhanceDialogBackdropDismiss();
}
