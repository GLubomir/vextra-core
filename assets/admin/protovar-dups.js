/* TASK-085: Protovar «Дублікати» tab. Vanilla JS: highlight the chosen winner row and show the index-gate warning when the chosen
 * winner is noindex while another member of the set is indexable. Server side re-validates everything; this is UX only. */
(function () {
	'use strict';
	document.querySelectorAll('[data-vx-dup]').forEach(function (card) {
		var radios = card.querySelectorAll('.vx-dup__radio');
		var warn = card.querySelector('.vx-dup__gatewarn');
		var update = function () {
			var chosen = null;
			var anyIdx = false;
			radios.forEach(function (r) {
				var row = r.closest('tr');
				if (row) {
					row.classList.toggle('is-winner', r.checked);
				}
				if (r.checked) {
					chosen = r;
				}
			});
			radios.forEach(function (r) {
				if (r !== chosen && r.getAttribute('data-idx') === '1') {
					anyIdx = true;
				}
			});
			if (warn) {
				warn.hidden = !(chosen && chosen.getAttribute('data-idx') !== '1' && anyIdx);
			}
		};
		radios.forEach(function (r) { r.addEventListener('change', update); });
		update();
	});
})();
