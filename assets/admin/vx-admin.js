/* vextra-core admin UI: tooltips, collapsible blocks, confirm buttons. Loaded only on our screens. No dependencies. */
(function () {
	'use strict';
	var OPEN = 'is-open';

	function place(wrap) {
		var box = wrap.querySelector('.vx-tipbox');
		if (!box) {
			return;
		}
		wrap.style.removeProperty('--vx-tip-shift');
		box.style.setProperty('--vx-tip-shift', '0px');
		var r = box.getBoundingClientRect();
		var vw = document.documentElement.clientWidth;
		var shift = 0;
		if (r.left < 8) {
			shift = 8 - r.left;
		} else if (r.right > vw - 8) {
			shift = vw - 8 - r.right;
		}
		box.style.setProperty('--vx-tip-shift', Math.round(shift) + 'px');
	}

	function open(wrap) {
		wrap.classList.add(OPEN);
		place(wrap);
	}

	function close(wrap) {
		wrap.classList.remove(OPEN);
	}

	function closeAll(except) {
		document.querySelectorAll('.vx-tipwrap.' + OPEN).forEach(function (w) {
			if (w !== except) {
				close(w);
			}
		});
	}

	function wrapOf(el) {
		return el && el.closest ? el.closest('.vx-tipwrap') : null;
	}

	document.addEventListener('pointerover', function (e) {
		var w = wrapOf(e.target);
		if (w && e.pointerType === 'mouse') {
			closeAll(w);
			open(w);
		}
	});
	document.addEventListener('pointerout', function (e) {
		var w = wrapOf(e.target);
		if (w && e.pointerType === 'mouse' && !w.contains(e.relatedTarget) && document.activeElement !== w.querySelector('.vx-tip')) {
			close(w);
		}
	});
	document.addEventListener('focusin', function (e) {
		var w = wrapOf(e.target);
		if (w && e.target.matches && e.target.matches(':focus-visible')) {
			closeAll(w);
			open(w);
		}
	});
	document.addEventListener('focusout', function (e) {
		var w = wrapOf(e.target);
		if (w && !w.contains(e.relatedTarget)) {
			close(w);
		}
	});
	document.addEventListener('click', function (e) {
		var w = wrapOf(e.target);
		if (w && e.target.closest('.vx-tip')) {
			e.preventDefault();
			if (w.classList.contains(OPEN)) {
				close(w);
			} else {
				closeAll(w);
				open(w);
			}
			return;
		}
		closeAll(null);

		var t = e.target.closest ? e.target.closest('[data-vx-toggle]') : null;
		if (t) {
			var target = document.getElementById(t.getAttribute('data-vx-toggle'));
			if (target) {
				var show = target.hidden;
				target.hidden = !show;
				t.setAttribute('aria-expanded', String(show));
				var label = t.getAttribute(show ? 'data-vx-label-open' : 'data-vx-label-closed');
				if (label) {
					t.textContent = label;
				}
			}
		}
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			closeAll(null);
		}
	});
	window.addEventListener('resize', function () {
		closeAll(null);
	});

	document.querySelectorAll('[data-vx-confirm]').forEach(function (b) {
		b.addEventListener('click', function (e) {
			if (!window.confirm(b.getAttribute('data-vx-confirm'))) {
				e.preventDefault();
			}
		});
	});

	// TASK-083: «select all on the page» checkbox of a worklist table.
	document.querySelectorAll('[data-vx-checkall]').forEach(function (all) {
		all.addEventListener('change', function () {
			var form = all.closest('form');
			if (!form) {
				return;
			}
			form.querySelectorAll('input[type=checkbox][name="ids[]"]').forEach(function (c) {
				c.checked = all.checked;
			});
		});
	});
})();
