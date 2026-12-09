/* TASK-080b: Nova Poshta editor on the quick-order screen. Vanilla JS. City combobox (debounced 250 ms, min 2 chars, arrows/Enter/Esc,
 * aria-live count) + warehouse select with a search box, over the public REST `vextra/v1/np/cities|warehouses`.
 * Directory text is untrusted: nodes are built with textContent only. The server re-validates the refs on save. */
(function () {
	'use strict';
	var box = document.querySelector('.vx-npbox');
	if (!box || box.getAttribute('data-vx-np-empty') === '1') {
		return;
	}
	var rest = box.getAttribute('data-vx-np-rest') || '';
	var $ = function (id) { return document.getElementById(id); };
	var city = $('vx-np-city');
	var list = $('vx-np-city-list');
	var cityRef = $('vx-np-city-ref');
	var whSel = $('vx-np-wh');
	var whQ = $('vx-np-wh-q');
	var whRef = $('vx-np-wh-ref');
	var live = $('vx-np-live');
	if (!city || !list || !cityRef || !whSel || !whRef || !whQ || !live) {
		return;
	}
	var items = [];
	var active = -1;
	var timer = 0;
	var whTimer = 0;
	var seq = 0;
	var chosenLabel = city.value;

	function say(text) { live.textContent = text; }

	function get(path, params, cb) {
		var url = rest + path + '?' + Object.keys(params).map(function (k) { return k + '=' + encodeURIComponent(params[k]); }).join('&');
		var my = ++seq;
		fetch(url, { credentials: 'same-origin' })
			.then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('http ' + r.status)); })
			.then(function (j) { if (my === seq || path === 'warehouses') { cb(null, (j && j.items) || []); } })
			.catch(function () { cb(true, []); });
	}

	function closeList() {
		list.hidden = true;
		city.setAttribute('aria-expanded', 'false');
		city.removeAttribute('aria-activedescendant');
		active = -1;
	}

	function setActive(i) {
		var opts = list.children;
		if (active >= 0 && opts[active]) { opts[active].setAttribute('aria-selected', 'false'); }
		active = i;
		if (i >= 0 && opts[i]) {
			opts[i].setAttribute('aria-selected', 'true');
			city.setAttribute('aria-activedescendant', opts[i].id);
			opts[i].scrollIntoView({ block: 'nearest' });
		} else {
			city.removeAttribute('aria-activedescendant');
		}
	}

	function renderCities() {
		list.textContent = '';
		items.forEach(function (it, i) {
			var li = document.createElement('li');
			li.id = 'vx-np-city-opt-' + i;
			li.setAttribute('role', 'option');
			li.setAttribute('aria-selected', 'false');
			li.textContent = it.label;
			li.addEventListener('mousedown', function (e) { e.preventDefault(); pick(i); });
			list.appendChild(li);
		});
		list.hidden = items.length === 0;
		city.setAttribute('aria-expanded', items.length ? 'true' : 'false');
		active = -1;
	}

	function resetWarehouse(msg) {
		whRef.value = '';
		whSel.textContent = '';
		var o = document.createElement('option');
		o.value = '';
		o.textContent = msg;
		whSel.appendChild(o);
		whSel.disabled = true;
		whQ.disabled = true;
		whQ.value = '';
	}

	function pick(i) {
		var it = items[i];
		if (!it) { return; }
		cityRef.value = it.ref;
		city.value = it.label;
		chosenLabel = it.label;
		closeList();
		say('');
		loadWarehouses('');
	}

	function loadWarehouses(q) {
		if (!cityRef.value) { return; }
		whSel.disabled = true;
		say('Завантаження відділень…');
		get('warehouses', { city: cityRef.value, q: q, type: 'all', lang: 'uk' }, function (err, rows) {
			whSel.textContent = '';
			if (err) {
				resetWarehouse('Не вдалося завантажити відділення');
				say('Не вдалося завантажити відділення. Спробуйте ще раз.');
				return;
			}
			var keep = whRef.value;
			var ph = document.createElement('option');
			ph.value = '';
			ph.textContent = rows.length ? 'Оберіть відділення (' + rows.length + ')' : 'Відділень не знайдено';
			whSel.appendChild(ph);
			var found = false;
			rows.forEach(function (r) {
				var o = document.createElement('option');
				o.value = r.ref;
				o.textContent = r.label;
				if (r.ref === keep) { o.selected = true; found = true; }
				whSel.appendChild(o);
			});
			if (!found) { whRef.value = ''; }
			whSel.disabled = false;
			whQ.disabled = false;
			say(rows.length ? 'Знайдено відділень: ' + rows.length : 'У цьому місті відділень не знайдено');
		});
	}

	city.addEventListener('input', function () {
		// Typing invalidates the previous choice: the refs are only set by picking from the list.
		if (city.value !== chosenLabel) {
			cityRef.value = '';
			resetWarehouse('Спершу оберіть місто зі списку');
		}
		clearTimeout(timer);
		var q = city.value.trim();
		if (q.length < 2) { items = []; renderCities(); say(''); return; }
		timer = setTimeout(function () {
			get('cities', { q: q, lang: 'uk' }, function (err, rows) {
				items = rows;
				renderCities();
				say(err ? 'Не вдалося завантажити міста. Спробуйте ще раз.' : (rows.length ? 'Знайдено міст: ' + rows.length + '. Стрілки вгору/вниз, Enter - обрати.' : 'Міст не знайдено'));
			});
		}, 250);
	});

	city.addEventListener('keydown', function (e) {
		if (e.key === 'ArrowDown' && items.length) {
			e.preventDefault();
			if (list.hidden) { list.hidden = false; city.setAttribute('aria-expanded', 'true'); }
			setActive(Math.min(items.length - 1, active + 1));
		} else if (e.key === 'ArrowUp' && items.length) {
			e.preventDefault();
			setActive(Math.max(0, active - 1));
		} else if (e.key === 'Enter') {
			if (!list.hidden && active >= 0) { e.preventDefault(); pick(active); } else if (!list.hidden) { e.preventDefault(); }
		} else if (e.key === 'Escape') {
			if (!list.hidden) { e.preventDefault(); e.stopPropagation(); closeList(); }
		}
	});
	city.addEventListener('blur', function () { setTimeout(closeList, 120); });

	whSel.addEventListener('change', function () { whRef.value = whSel.value; });
	whQ.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
	whQ.addEventListener('input', function () {
		clearTimeout(whTimer);
		whTimer = setTimeout(function () { loadWarehouses(whQ.value.trim()); }, 250);
	});

	if (cityRef.value) {
		// Prefilled from the saved order: the select shows the stored warehouse, the full list is loaded on demand.
		whSel.disabled = false;
		whQ.disabled = false;
		whSel.addEventListener('focus', function once() {
			whSel.removeEventListener('focus', once);
			loadWarehouses('');
		});
	} else {
		resetWarehouse('Спершу оберіть місто');
	}
})();
