(function () {
	'use strict';
	var cfg = window.vxPv;
	var form = document.getElementById('vx-pv-rules');
	if (!cfg || !form) {
		return;
	}
	var tiers = document.getElementById('vx-pv-tiers');
	var cats = document.getElementById('vx-pv-cats');
	var result = document.getElementById('vx-pv-result');
	var vectors = document.querySelector('#vx-pv-vectors tbody');
	var timer = 0;
	var seq = 0;

	function addRow(box, tplId) {
		var i = parseInt(box.getAttribute('data-next'), 10) || box.children.length;
		box.setAttribute('data-next', String(i + 1));
		var html = document.getElementById(tplId).innerHTML.split('__i__').join(String(i));
		var wrap = document.createElement('template');
		wrap.innerHTML = html;
		box.appendChild(wrap.content);
		chain();
	}

	// Each tier "from" follows the previous "to"; the first is 0, the last "to" is empty (infinity).
	function chain() {
		var rows = tiers.querySelectorAll('.vx-pv-row');
		rows.forEach(function (row, n) {
			var num = row.querySelector('.vx-rown');
			if (num) {
				num.textContent = String(n + 1);
			}
			var rm = row.querySelector('.vx-pv-remove');
			if (rm) {
				rm.setAttribute('aria-label', (rm.getAttribute('data-label') || '') + ' ' + (n + 1));
			}
			var from = row.querySelector('.vx-from');
			var to = row.querySelector('.vx-to');
			if (n === 0) {
				from.value = '0';
			} else {
				from.value = rows[n - 1].querySelector('.vx-to').value;
			}
			from.readOnly = true;
			if (n === rows.length - 1) {
				to.value = '';
				to.readOnly = true;
			} else {
				to.readOnly = false;
			}
		});
		var has = cats.querySelectorAll('.vx-pv-row').length > 0;
		var wrapEl = document.getElementById('vx-pv-cats-wrap');
		var emptyEl = document.getElementById('vx-pv-cats-empty');
		if (wrapEl) {
			wrapEl.hidden = !has;
		}
		if (emptyEl) {
			emptyEl.hidden = has;
		}
	}

	function collect() {
		var out = { tiers: [], categories: [] };
		tiers.querySelectorAll('.vx-pv-row').forEach(function (row) {
			var f = row.querySelectorAll('input,select');
			out.tiers.push({ from: f[0].value, to: f[1].value, type: f[2].value, value: f[3].value });
		});
		cats.querySelectorAll('.vx-pv-row').forEach(function (row) {
			var f = row.querySelectorAll('input,select');
			out.categories.push({ term: f[0].value, type: f[1].value, value: f[2].value });
		});
		return out;
	}

	function ruleText(r) {
		var m;
		if (r.source === 'tiers' && (m = /^tier (\d+)/.exec(r.rule))) {
			return 'шкала, діапазон ' + m[1];
		}
		if (r.source === 'category' && (m = /^category (\d+)/.exec(r.rule))) {
			return 'правило категорії (ID ' + m[1] + ')';
		}
		if (r.source === 'product') {
			return 'правило товару';
		}
		return r.source + ': ' + r.rule;
	}

	function out(key, text, error) {
		var el = result.querySelector('[data-r="' + key + '"]');
		if (el) {
			el.textContent = text;
			el.classList.toggle('is-error', !!error);
		}
	}

	function show(data) {
		var r = data.result;
		if (!r) {
			out('eq', '');
			out('price', '');
			out('meta', '');
		} else if (r.error) {
			out('eq', '');
			out('price', r.error, true);
			out('meta', '');
		} else {
			out('eq', 'дроп ' + document.getElementById('vx-pv-drop').value + ' ₴ → продаж');
			out('price', r.price + ' ₴');
			out('meta', 'націнка ' + r.markup + ' ₴ · ' + ruleText(r));
		}
		while (vectors.firstChild) {
			vectors.removeChild(vectors.firstChild);
		}
		(data.vectors || []).forEach(function (v) {
			var tr = document.createElement('tr');
			[v.drop, v.price, v.markup].forEach(function (x) {
				var td = document.createElement('td');
				td.textContent = String(x);
				tr.appendChild(td);
			});
			vectors.appendChild(tr);
		});
	}

	function preview() {
		var id = ++seq;
		var body = new URLSearchParams();
		body.set('action', cfg.action);
		body.set('nonce', cfg.nonce);
		body.set('drop', document.getElementById('vx-pv-drop').value);
		body.set('term', document.getElementById('vx-pv-term').value);
		body.set('rules', JSON.stringify(collect()));
		fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json().catch(function () { return null; }); })
			.then(function (j) {
				if (id !== seq || !j) {
					return;
				}
				if (j.success) {
					show(j.data);
				} else {
					out('price', (j.data && j.data.errors) ? 'Виправте правила: ' + Object.keys(j.data.errors).length + ' помилк(и)' : 'Помилка перегляду', true);
				}
			})
			.catch(function () { out('price', 'Помилка перегляду', true); });
	}

	function schedule() {
		window.clearTimeout(timer);
		timer = window.setTimeout(preview, 150);
	}

	document.getElementById('vx-pv-add-tier').addEventListener('click', function () {
		addRow(tiers, 'vx-pv-tier-tpl');
		schedule();
	});
	document.getElementById('vx-pv-add-cat').addEventListener('click', function () {
		addRow(cats, 'vx-pv-cat-tpl');
		schedule();
	});
	form.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('.vx-pv-remove') : null;
		if (!btn) {
			return;
		}
		var row = btn.closest('.vx-pv-row');
		var box = row.parentNode;
		if (box === tiers && tiers.querySelectorAll('.vx-pv-row').length < 2) {
			return;
		}
		box.removeChild(row);
		chain();
		schedule();
	});
	form.addEventListener('input', schedule);
	form.addEventListener('change', function () { chain(); schedule(); });
	document.getElementById('vx-pv-drop').addEventListener('input', schedule);
	document.getElementById('vx-pv-term').addEventListener('change', schedule);

	chain();
	preview();
})();

// TASK-072: Категорії tab — client-side search (no request per key) + lazily filled category selects.
(function () {
	'use strict';
	var table = document.getElementById('vx-pv-cat-table');
	if (!table) {
		return;
	}
	var tpl = document.getElementById('vx-pv-term-options');
	var search = document.getElementById('vx-pv-cat-search');
	var count = document.getElementById('vx-pv-cat-count');
	var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));
	var timer = 0;

	function fill(select) {
		if (!tpl || select.getAttribute('data-filled')) {
			return;
		}
		var current = select.value;
		select.innerHTML = tpl.innerHTML;
		select.value = current;
		select.setAttribute('data-filled', '1');
	}

	function filter() {
		var q = (search.value || '').trim().toLowerCase();
		var shown = 0;
		rows.forEach(function (tr) {
			var hit = q === '' || (tr.getAttribute('data-s') || '').indexOf(q) !== -1;
			tr.hidden = !hit;
			shown += hit ? 1 : 0;
		});
		if (count) {
			count.textContent = shown + ' / ' + rows.length;
		}
	}

	table.addEventListener('focusin', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('vx-pv-term')) {
			fill(e.target);
		}
	});
	table.addEventListener('mousedown', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('vx-pv-term')) {
			fill(e.target);
		}
	});
	if (search) {
		search.addEventListener('input', function () {
			window.clearTimeout(timer);
			timer = window.setTimeout(filter, 120);
		});
		filter();
	}
})();
