/**
 * WP MCP Tools: admin screen behaviour (no dependencies).
 * Auth-method switch · client tabs · copy buttons · unsaved-changes hint · tool search/filter · confirm links.
 */
(function () {
	'use strict';
	var root = document.querySelector('.wpmcp');
	if (!root) return;

	function $$(sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); }

	/* Auth method: show the matching blocks. */
	function setAuth(m) {
		$$('.wpmcp-auth-only').forEach(function (el) { el.hidden = el.getAttribute('data-auth') !== m; });
		$$('.wpmcp-method').forEach(function (el) { el.classList.toggle('is-active', el.querySelector('input').value === m); });
	}
	var checked = root.querySelector('.wpmcp-method input:checked');
	if (root.querySelector('.wpmcp-auth-only')) setAuth(checked ? checked.value : 'oauth');
	$$('.wpmcp-method input').forEach(function (i) { i.addEventListener('change', function () { setAuth(i.value); }); });

	/* Client tabs (arrow keys move between them). */
	var clients = $$('.wpmcp-client');
	function pick(b) {
		var k = b.getAttribute('data-client');
		clients.forEach(function (x) { var on = x === b; x.classList.toggle('is-active', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
		$$('.wpmcp-client-panel').forEach(function (p) { p.hidden = p.getAttribute('data-client') !== k; });
	}
	clients.forEach(function (b, i) {
		b.addEventListener('click', function () { pick(b); });
		b.addEventListener('keydown', function (e) {
			var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
			if (!d) return;
			e.preventDefault();
			var n = clients[(i + d + clients.length) % clients.length];
			n.focus(); pick(n);
		});
	});

	/* Copy buttons. */
	root.addEventListener('click', function (e) {
		var btn = e.target.closest('.wpmcp-copy');
		if (!btn) return;
		var t = btn.closest('.wpmcp-code').querySelector('code').textContent;
		var txt = btn.querySelector('.wpmcp-copy__txt');
		var done = function () {
			btn.classList.add('is-done'); if (txt) txt.textContent = 'Copied';
			setTimeout(function () { btn.classList.remove('is-done'); if (txt) txt.textContent = 'Copy'; }, 1500);
		};
		if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(done); }
		else { var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select(); document.execCommand('copy'); a.remove(); done(); }
	});

	/* Confirm before destructive links. */
	root.addEventListener('click', function (e) {
		var a = e.target.closest('[data-wpmcp-confirm]');
		if (a && !window.confirm(a.getAttribute('data-wpmcp-confirm'))) e.preventDefault();
	});

	/* Per-app access level saves as soon as it changes. */
	root.addEventListener('change', function (e) {
		var s = e.target.closest('select[data-wpmcp-autosubmit]');
		if (s && s.form) s.form.submit();
	});

	/* Unsaved-changes hint on the settings form. */
	var form = document.getElementById('wpmcp-settings');
	if (form) {
		var mark = function () { root.classList.add('is-dirty'); };
		form.addEventListener('change', mark);
		form.addEventListener('input', mark);
		form.addEventListener('submit', function () { root.classList.remove('is-dirty'); });
	}

	/* Tools tab: search + group filter. */
	var search = document.getElementById('wpmcp-tool-search');
	var rows = $$('.wpmcp-tools tbody tr');
	var empty = root.querySelector('.wpmcp-tools-empty');
	var group = '';
	function filter() {
		var q = search ? search.value.trim().toLowerCase() : '';
		var shown = 0;
		rows.forEach(function (r) {
			var ok = (!group || r.getAttribute('data-group') === group) && (!q || r.textContent.toLowerCase().indexOf(q) !== -1);
			r.hidden = !ok; if (ok) shown++;
		});
		if (empty) empty.hidden = shown !== 0;
	}
	if (search) search.addEventListener('input', filter);
	$$('.wpmcp-chip').forEach(function (c) {
		c.addEventListener('click', function () {
			group = c.getAttribute('data-group');
			$$('.wpmcp-chip').forEach(function (x) { x.classList.toggle('is-active', x === c); });
			filter();
		});
	});
	/* Custom dropdowns: the native <select> stays (form value, change events); a styled list replaces its popup. */
	(function () {
		var openDd = null;
		function closeDd() {
			if (!openDd) return;
			openDd.menu.hidden = true;
			openDd.btn.setAttribute('aria-expanded', 'false');
			openDd.wrap.classList.remove('is-open');
			openDd = null;
		}
		function build(sel) {
			if (sel.multiple || sel.size > 1 || sel.dataset.wpmccDd) return;
			sel.dataset.wpmccDd = '1';
			var wrap = document.createElement('div');
			wrap.className = 'wpmcp-dd';
			sel.parentNode.insertBefore(wrap, sel);
			wrap.appendChild(sel);
			sel.classList.add('wpmcp-dd__native');
			sel.tabIndex = -1;
			sel.setAttribute('aria-hidden', 'true');
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'wpmcp-dd__btn';
			btn.setAttribute('aria-haspopup', 'listbox');
			btn.setAttribute('aria-expanded', 'false');
			var lab = sel.id ? document.querySelector('label[for="' + sel.id + '"]') : null;
			if (lab) btn.setAttribute('aria-label', lab.textContent.trim());
			var txt = document.createElement('span');
			txt.className = 'wpmcp-dd__text';
			btn.appendChild(txt);
			var menu = document.createElement('ul');
			menu.className = 'wpmcp-dd__menu';
			menu.setAttribute('role', 'listbox');
			menu.hidden = true;
			wrap.appendChild(btn);
			wrap.appendChild(menu);
			var items = [], active = -1;
			Array.prototype.forEach.call(sel.options, function (o, i) {
				var li = document.createElement('li');
				li.setAttribute('role', 'option');
				li.className = 'wpmcp-dd__opt';
				li.textContent = o.text;
				if (o.disabled) li.classList.add('is-disabled');
				li.addEventListener('mousedown', function (e) { e.preventDefault(); });
				li.addEventListener('click', function () { if (!o.disabled) pick(i); });
				menu.appendChild(li);
				items.push(li);
			});
			function sync() {
				txt.textContent = sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex].text : '';
				items.forEach(function (li, i) {
					var on = i === sel.selectedIndex;
					li.classList.toggle('is-selected', on);
					li.setAttribute('aria-selected', on ? 'true' : 'false');
				});
			}
			function mark(i) {
				active = i;
				items.forEach(function (li, k) { li.classList.toggle('is-active', k === i); });
				if (items[i] && items[i].scrollIntoView) items[i].scrollIntoView({ block: 'nearest' });
			}
			function pick(i) {
				var changed = sel.selectedIndex !== i;
				sel.selectedIndex = i;
				sync();
				closeDd();
				btn.focus();
				if (changed) sel.dispatchEvent(new Event('change', { bubbles: true }));
			}
			function place() {
				var r = btn.getBoundingClientRect();
				menu.style.minWidth = r.width + 'px';
				menu.style.left = r.left + 'px';
				var h = menu.offsetHeight, below = window.innerHeight - r.bottom;
				if (below < h + 12 && r.top > below) { menu.style.top = Math.max(8, r.top - h - 6) + 'px'; }
				else { menu.style.top = (r.bottom + 6) + 'px'; }
			}
			function open() {
				if (sel.disabled) return;
				closeDd();
				menu.hidden = false;
				wrap.classList.add('is-open');
				btn.setAttribute('aria-expanded', 'true');
				openDd = { wrap: wrap, btn: btn, menu: menu };
				place();
				mark(sel.selectedIndex);
			}
			function step(d) {
				var i = active;
				do { i += d; } while (i >= 0 && i < items.length && sel.options[i].disabled);
				if (i >= 0 && i < items.length) mark(i);
			}
			btn.addEventListener('click', function () { if (openDd && openDd.btn === btn) closeDd(); else open(); });
			btn.addEventListener('keydown', function (e) {
				var isOpen = openDd && openDd.btn === btn;
				if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
					e.preventDefault();
					if (!isOpen) open(); else step(e.key === 'ArrowDown' ? 1 : -1);
				} else if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					if (!isOpen) open(); else if (active >= 0) pick(active);
				} else if (e.key === 'Escape' && isOpen) {
					e.preventDefault();
					closeDd();
				} else if (e.key === 'Tab') {
					closeDd();
				}
			});
			sel.addEventListener('change', sync);
			sync();
		}
		$$('select.wpmcp-input').forEach(build);
		document.addEventListener('click', function (e) {
			if (openDd && !openDd.wrap.contains(e.target)) closeDd();
		});
		window.addEventListener('resize', closeDd);
		window.addEventListener('scroll', closeDd, true);
	})();
})();
