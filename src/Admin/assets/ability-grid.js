/*
 * WPMCP Abilities screen filter (issue #880). Vanilla and dependency-free.
 * It only shows and hides rows and sections: no request, no state written,
 * so the toggles and the governance audit log behave exactly as without it.
 */
(function () {
	'use strict';

	var box = document.getElementById('wpmcp-ability-filters');
	var settings = window.wpmcpAbilityGrid;
	if (!box || !settings) {
		return;
	}
	var i18n = settings.i18n;
	var search = document.getElementById('wpmcp-ability-search');
	var state = document.getElementById('wpmcp-ability-state');
	var risk = document.getElementById('wpmcp-ability-risk');
	var status = document.getElementById('wpmcp-ability-status');
	var sections = Array.prototype.slice.call(document.querySelectorAll('details.wpmcp-domain'));
	var timer = null;
	box.hidden = false;
	box.style.display = 'flex';

	function apply() {
		var q = search.value.trim().toLowerCase();
		var s = state.value;
		var r = risk.value;
		var active = '' !== q || '' !== s || '' !== r;
		var total = 0;
		sections.forEach(function (section) {
			var shown = 0;
			section.querySelectorAll('tr.wpmcp-ability-row').forEach(function (row) {
				var ok = (!q || -1 !== row.dataset.name.toLowerCase().indexOf(q))
					&& (!s || row.dataset.state === s)
					&& (!r || -1 !== (' ' + row.dataset.risk + ' ').indexOf(' ' + r + ' '));
				row.hidden = !ok;
				if (ok) {
					shown++;
				}
			});
			total += shown;
			section.hidden = active && 0 === shown;
			if (active && shown > 0 && !section.open) {
				section.open = true;
				section.dataset.filterOpened = '1';
			} else if (!active && '1' === section.dataset.filterOpened) {
				section.open = false;
				delete section.dataset.filterOpened;
			}
		});
		document.querySelectorAll('.wpmcp-domain-group-section').forEach(function (group) {
			group.hidden = active && null === group.querySelector('details.wpmcp-domain:not([hidden])');
		});
		status.textContent = !active ? '' : (0 === total ? i18n.none : i18n.matches.replace('%d', total));
	}

	search.addEventListener('input', function () {
		clearTimeout(timer);
		timer = setTimeout(apply, 150);
	});
	state.addEventListener('change', apply);
	risk.addEventListener('change', apply);
	document.getElementById('wpmcp-ability-expand').addEventListener('click', function () {
		sections.forEach(function (section) {
			if (!section.hidden) {
				section.open = true;
			}
		});
	});
	document.getElementById('wpmcp-ability-collapse').addEventListener('click', function () {
		sections.forEach(function (section) {
			section.open = false;
			delete section.dataset.filterOpened;
		});
	});
}());
