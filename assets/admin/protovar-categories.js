/* TASK-078: Protovar «Категорії» tab. Vanilla JS: instant search + filters, selection, bulk bar, one shared target picker, dirty tracking,
 * ONE hidden JSON field `changes` on save. Partner names are untrusted: nodes are built with textContent only. */
(function () {
	'use strict';
	var table = document.getElementById('vx-pv-cat-table');
	var form = document.getElementById('vx-pv-map');
	if (!table || !form) {
		return;
	}
	var $ = function (id) { return document.getElementById(id); };
	var termsEl = $('vx-pv-terms');
	var terms = [];
	try { terms = JSON.parse(termsEl ? termsEl.textContent : '[]') || []; } catch (e) { terms = []; }
	var termPath = {};
	terms.forEach(function (t) { t.push(String(t[2]).toLowerCase()); termPath[t[0]] = t[2]; });

	var search = $('vx-pv-cat-search');
	var shown = $('vx-pv-shown');
	var bulk = $('vx-pv-bulk');
	var bulkN = $('vx-pv-bulk-n');
	var msg = $('vx-pv-msg');
	var empty = $('vx-pv-empty');
	var zero = $('vx-pv-zero');
	var saveBtn = $('vx-pv-save-btn');
	var saveHint = $('vx-pv-save-hint');
	var resetBtn = $('vx-pv-reset');
	var selAll = $('vx-pv-all');
	var filter = 'all';
	var submitting = false;
	var timer = 0;

	var rows = [];
	var byId = {};
	var kids = {};
	Array.prototype.forEach.call(table.tBodies[0].rows, function (tr) {
		var r = {
			tr: tr,
			id: parseInt(tr.getAttribute('data-id'), 10),
			parent: parseInt(tr.getAttribute('data-parent'), 10) || 0,
			base: tr.getAttribute('data-s') || '',
			term: parseInt(tr.getAttribute('data-term'), 10) || 0,
			imp: tr.getAttribute('data-import') === '1',
			oTerm: parseInt(tr.getAttribute('data-o-term'), 10) || 0,
			oImp: tr.getAttribute('data-o-import') === '1',
			offers: parseInt(tr.getAttribute('data-offers'), 10) || 0,
			locked: tr.getAttribute('data-lock') === '1',
			sel: tr.querySelector('.vx-pv-sel'),
			impCb: tr.querySelector('.vx-pv-imp'),
			btn: tr.querySelector('.vx-pv-target'),
			st: tr.querySelector('.vx-pv-c-st'),
			dirty: false,
			s: ''
		};
		rows.push(r);
		byId[r.id] = r;
	});
	rows.forEach(function (r) {
		if (r.parent && byId[r.parent]) {
			(kids[r.parent] = kids[r.parent] || []).push(r);
		}
		r.s = hay(r);
	});

	function hay(r) {
		return r.base + (r.term ? ' ' + String(termPath[r.term] || '').toLowerCase() : '');
	}
	function fmt(n) { return Number(n).toLocaleString('uk-UA'); }
	function badge(tone, icon, text) {
		var b = document.createElement('span');
		b.className = 'vx-badge vx-badge--' + tone;
		var i = document.createElement('span');
		i.setAttribute('aria-hidden', 'true');
		i.textContent = icon;
		b.appendChild(i);
		b.appendChild(document.createTextNode(text));
		return b;
	}
	function showMsg(text) {
		if (!msg) { return; }
		msg.querySelector('p').textContent = text;
		msg.hidden = false;
	}
	function hideMsg() { if (msg) { msg.hidden = true; } }

	function refreshRow(r) {
		r.dirty = !r.locked && (r.term !== r.oTerm || r.imp !== r.oImp);
		r.tr.classList.toggle('is-dirty', r.dirty);
		r.tr.setAttribute('data-term', String(r.term));
		r.tr.setAttribute('data-import', r.imp ? '1' : '0');
		if (r.impCb) { r.impCb.checked = r.imp; }
		if (r.dirty && r.btn) { r.btn.setAttribute('data-touched', '1'); }
		if (r.btn && !r.locked && r.btn.getAttribute('data-touched')) {
			r.btn.textContent = r.term ? String(termPath[r.term] || ('#' + r.term)) : 'Не зіставлено';
		}
		r.s = hay(r);
		if (!r.locked && r.st && r.btn && r.btn.getAttribute('data-touched')) {
			r.st.textContent = '';
			if (r.dirty) {
				r.st.appendChild(badge('warning', '!', 'Не збережено'));
			} else if (r.term) {
				r.st.appendChild(badge('success', '✓', 'Зіставлено'));
			} else {
				r.st.appendChild(badge('neutral', '–', 'Не зіставлено'));
			}
		}
	}

	function counters() {
		var c = { all: rows.length, unmapped: 0, mapped: 0, import: 0, offers: 0 };
		var om = 0;
		var dirty = 0;
		rows.forEach(function (r) {
			if (r.term) { c.mapped++; om += r.offers; } else { c.unmapped++; }
			if (r.term && r.imp) { c.import++; }
			if (r.offers > 0) { c.offers++; }
			if (r.dirty) { dirty++; }
		});
		var set = function (k, v) {
			var el = document.querySelector('[data-pv-n="' + k + '"]');
			if (el) { el.textContent = fmt(v); }
		};
		set('mapped', c.mapped);
		set('import', c.import);
		set('offers_mapped', om);
		Object.keys(c).forEach(function (k) {
			var el = document.querySelector('[data-pv-c="' + k + '"]');
			if (el) {
				el.textContent = String(c[k]);
				el.classList.toggle('vx-count--zero', c[k] === 0);
			}
		});
		if (zero) { zero.hidden = c.mapped > 0; }
		saveBtn.disabled = dirty === 0;
		saveBtn.textContent = 'Зберегти зміни (' + dirty + ')';
		saveHint.textContent = dirty === 0 ? 'Змін немає.' : 'Зміни ще не збережено.';
		resetBtn.hidden = dirty === 0;
	}

	function passes(r, q) {
		if (q !== '' && r.s.indexOf(q) === -1) { return false; }
		switch (filter) {
			case 'unmapped': return !r.term;
			case 'mapped': return r.term > 0;
			case 'import': return r.term > 0 && r.imp;
			case 'offers': return r.offers > 0;
			default: return true;
		}
	}
	function applyFilter() {
		var q = (search.value || '').trim().toLowerCase();
		var n = 0;
		rows.forEach(function (r) {
			var ok = passes(r, q);
			r.tr.hidden = !ok;
			n += ok ? 1 : 0;
		});
		table.classList.toggle('is-searching', q !== '');
		shown.textContent = 'показано ' + n + ' з ' + rows.length;
		if (empty) { empty.hidden = n > 0; }
		selAll.checked = false;
		syncSelAll();
	}
	function visibleRows() {
		return rows.filter(function (r) { return !r.tr.hidden && !r.locked; });
	}
	function selected() {
		return rows.filter(function (r) { return r.sel && r.sel.checked && !r.locked; });
	}
	function syncSelAll() {
		var v = visibleRows();
		var n = v.filter(function (r) { return r.sel.checked; }).length;
		selAll.checked = v.length > 0 && n === v.length;
		selAll.indeterminate = n > 0 && n < v.length;
	}
	function syncBulk() {
		var s = selected();
		bulk.hidden = s.length === 0;
		bulkN.textContent = 'Вибрано ' + s.length;
		rows.forEach(function (r) { r.tr.classList.toggle('is-selected', !!(r.sel && r.sel.checked)); });
		syncSelAll();
	}
	function update(list) {
		list.forEach(refreshRow);
		counters();
		applyFilter();
		syncBulk();
	}

	function setTerm(r, term) {
		r.term = term;
		if (!term) { r.imp = false; }
	}
	function confirmImport(list) {
		var n = list.reduce(function (a, r) { return a + r.offers; }, 0);
		if (n === 0) { return true; }
		return window.confirm('Буде імпортовано ~' + fmt(n) + ' товарів: наступна синхронізація (до 2 годин) створить їх у магазині. Увімкнути імпорт?');
	}

	/* ---- target picker (one shared combobox popover) ---- */
	var picker = $('vx-pv-picker');
	var pkInput = $('vx-pv-pk-input');
	var pkList = $('vx-pv-pk-list');
	var pkHint = $('vx-pv-pk-hint');
	var pkOpener = null;
	var pkCb = null;
	var pkItems = [];
	var pkActive = -1;
	var LIMIT = 100;

	function pkRender() {
		var q = pkInput.value.trim().toLowerCase();
		var out = [{ id: 0, name: '— не зіставляти —', path: '', depth: 0 }];
		var more = false;
		for (var i = 0; i < terms.length; i++) {
			var t = terms[i];
			if (q === '' || t[4].indexOf(q) !== -1) {
				if (out.length > LIMIT) { more = true; break; }
				out.push({ id: t[0], name: t[1], path: t[2], depth: t[3] });
			}
		}
		pkItems = out;
		pkList.textContent = '';
		out.forEach(function (o, k) {
			var li = document.createElement('li');
			li.id = 'vx-pv-pk-' + k;
			li.setAttribute('role', 'option');
			li.className = 'vx-pv-pk-opt';
			li.style.paddingInlineStart = (12 + o.depth * 14) + 'px';
			li.setAttribute('data-k', String(k));
			var n = document.createElement('span');
			n.textContent = o.name;
			li.appendChild(n);
			if (o.depth > 0) {
				var p = document.createElement('small');
				p.textContent = o.path.substring(0, o.path.length - o.name.length).replace(/\s*›\s*$/, '');
				li.appendChild(p);
			}
			pkList.appendChild(li);
		});
		pkHint.textContent = out.length === 1 ? 'Нічого не знайдено' : (more ? 'Уточніть пошук…' : '');
		pkSetActive(out.length > 1 && q !== '' ? 1 : 0);
	}
	function pkSetActive(k) {
		pkActive = k;
		var opts = pkList.children;
		for (var i = 0; i < opts.length; i++) {
			opts[i].setAttribute('aria-selected', i === k ? 'true' : 'false');
			opts[i].classList.toggle('is-active', i === k);
		}
		if (opts[k]) {
			pkInput.setAttribute('aria-activedescendant', opts[k].id);
			if (opts[k].scrollIntoView) { opts[k].scrollIntoView({ block: 'nearest' }); }
		}
	}
	// TASK-086: the sticky save bar is a no-go zone: its top is the bottom limit of the viewport for the popover.
	function pkLimit() {
		var vh = document.documentElement.clientHeight;
		var bar = $('vx-pv-save');
		if (!bar) { return vh; }
		var t = bar.getBoundingClientRect().top;
		return t > 0 && t < vh ? t : vh;
	}
	function pkPlace() {
		var rc = pkOpener.getBoundingClientRect();
		var vw = document.documentElement.clientWidth;
		var lim = pkLimit();
		var w = Math.min(420, vw - 16);
		var left = Math.max(8, Math.min(rc.left, vw - w - 8));
		var below = lim - rc.bottom - 12;
		var above = rc.top - 12;
		var h = Math.min(360, Math.max(below, above));
		var top;
		if (below >= Math.min(360, above) || below >= 360) {
			h = Math.min(360, below);
			top = rc.bottom + 4;
		} else {
			h = Math.min(360, above);
			top = rc.top - h - 4;
		}
		h = Math.max(h, 160);
		top = Math.max(8, Math.min(top, lim - h - 8));
		picker.style.width = w + 'px';
		picker.style.left = left + 'px';
		picker.style.top = top + 'px';
		picker.style.maxHeight = h + 'px';
	}
	function pkOpen(opener, cb) {
		pkOpener = opener;
		pkCb = cb;
		if (opener.scrollIntoView) { opener.scrollIntoView({ block: 'nearest' }); }
		var hid = opener.getBoundingClientRect().bottom - pkLimit(); // opener hidden behind the save bar: bring it into view.
		if (hid > -8) { window.scrollBy(0, hid + 16); }
		pkInput.value = '';
		picker.hidden = false;
		pkPlace();
		pkRender();
		pkInput.focus();
	}
	function pkClose(refocus) {
		if (picker.hidden) { return; }
		picker.hidden = true;
		var o = pkOpener;
		pkOpener = null;
		if (refocus && o && o.focus) { o.focus(); }
	}
	function pkChoose(k) {
		var o = pkItems[k];
		if (!o) { return; }
		var cb = pkCb;
		pkClose(true);
		if (cb) { cb(o.id); }
	}
	pkInput.addEventListener('input', pkRender);
	pkInput.addEventListener('keydown', function (e) {
		if (e.key === 'ArrowDown') { e.preventDefault(); pkSetActive(Math.min(pkItems.length - 1, pkActive + 1)); }
		else if (e.key === 'ArrowUp') { e.preventDefault(); pkSetActive(Math.max(0, pkActive - 1)); }
		else if (e.key === 'Enter') { e.preventDefault(); pkChoose(pkActive); }
		else if (e.key === 'Escape') { e.preventDefault(); pkClose(true); }
		else if (e.key === 'Tab') { pkClose(false); }
	});
	pkList.addEventListener('mousedown', function (e) { e.preventDefault(); });
	pkList.addEventListener('click', function (e) {
		var li = e.target.closest ? e.target.closest('li') : null;
		if (li) { pkChoose(parseInt(li.getAttribute('data-k'), 10)); }
	});
	document.addEventListener('mousedown', function (e) {
		if (!picker.hidden && !picker.contains(e.target) && e.target !== pkOpener) { pkClose(false); }
	});
	window.addEventListener('resize', function () { if (!picker.hidden) { pkPlace(); } });

	/* ---- events ---- */
	search.addEventListener('input', function () {
		window.clearTimeout(timer);
		timer = window.setTimeout(applyFilter, 60);
	});
	document.querySelectorAll('.vx-pv-f').forEach(function (b) {
		b.addEventListener('click', function () {
			filter = b.getAttribute('data-f');
			document.querySelectorAll('.vx-pv-f').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
			applyFilter();
		});
	});
	selAll.addEventListener('change', function () {
		visibleRows().forEach(function (r) { r.sel.checked = selAll.checked; });
		syncBulk();
	});
	function rowOf(el) {
		var tr = el.closest ? el.closest('tr') : null;
		return tr ? byId[parseInt(tr.getAttribute('data-id'), 10)] : null;
	}
	table.addEventListener('click', function (e) {
		var r = rowOf(e.target);
		if (!r) { return; }
		if (e.target.classList.contains('vx-pv-target') && !r.locked) {
			hideMsg();
			pkOpen(e.target, function (id) { setTerm(r, id); update([r]); });
		} else if (e.target.classList.contains('vx-pv-sub')) {
			var stack = [r];
			while (stack.length) {
				var x = stack.pop();
				if (!x.locked && x.sel) { x.sel.checked = true; }
				(kids[x.id] || []).forEach(function (k) { stack.push(k); });
			}
			syncBulk();
		}
	});
	table.addEventListener('change', function (e) {
		var r = rowOf(e.target);
		if (!r) { return; }
		if (e.target.classList.contains('vx-pv-sel')) {
			syncBulk();
		} else if (e.target.classList.contains('vx-pv-imp')) {
			hideMsg();
			var on = e.target.checked;
			if (on && !r.term) {
				e.target.checked = false;
				showMsg('Спершу оберіть категорію магазину для «' + (r.tr.querySelector('.vx-pv-nm') || { textContent: '' }).textContent + '».');
				return;
			}
			if (on && !r.oImp && !confirmImport([r])) {
				e.target.checked = false;
				return;
			}
			r.imp = on;
			update([r]);
		}
	});

	$('vx-pv-bulk-assign').addEventListener('click', function (e) {
		hideMsg();
		var s = selected();
		pkOpen(e.currentTarget, function (id) {
			s.forEach(function (r) { setTerm(r, id); });
			update(s);
		});
	});
	$('vx-pv-bulk-on').addEventListener('click', function () {
		hideMsg();
		var s = selected();
		var ok = s.filter(function (r) { return r.term > 0; });
		var skipped = s.length - ok.length;
		var fresh = ok.filter(function (r) { return !r.imp && !r.oImp; });
		if (fresh.length && !confirmImport(fresh)) { return; }
		ok.forEach(function (r) { r.imp = true; });
		update(ok);
		if (skipped > 0) { showMsg(skipped + ' рядків без категорії магазину пропущено.'); }
	});
	$('vx-pv-bulk-off').addEventListener('click', function () {
		hideMsg();
		var s = selected();
		s.forEach(function (r) { r.imp = false; });
		update(s);
	});
	$('vx-pv-bulk-unmap').addEventListener('click', function () {
		hideMsg();
		var s = selected();
		s.forEach(function (r) { setTerm(r, 0); });
		update(s);
	});
	$('vx-pv-bulk-clear').addEventListener('click', function () {
		rows.forEach(function (r) { if (r.sel) { r.sel.checked = false; } });
		syncBulk();
	});
	resetBtn.addEventListener('click', function () {
		rows.forEach(function (r) { r.term = r.oTerm; r.imp = r.oImp; });
		update(rows);
	});

	form.addEventListener('submit', function (e) {
		var out = {};
		var n = 0;
		rows.forEach(function (r) {
			if (r.dirty && !r.locked) {
				out[String(r.id)] = { term: r.term, import: r.imp && r.term > 0 ? 1 : 0 };
				n++;
			}
		});
		if (n === 0) { e.preventDefault(); return; }
		$('vx-pv-changes').value = JSON.stringify(out);
		submitting = true;
	});
	window.addEventListener('beforeunload', function (e) {
		if (!submitting && rows.some(function (r) { return r.dirty; })) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	rows.forEach(refreshRow);
	counters();
	applyFilter();
	syncBulk();
}());
