/*
 * WPMCP Agent History screen.
 *
 * Restore posts the operation id and its nonce to the restore AJAX action
 * (a plan run's one Restore posts its session to the session undo action),
 * shows progress on the button, and reloads on success or shows the reason
 * on failure. The filter buttons show all changes, only those that can still
 * be restored, or only undone ones. A link to one change (#wpmcp-op-...)
 * opens the folded entry it sits in.
 */
(function () {
	'use strict';

	var settings = window.wpmcpHistory;
	if (!settings) {
		return;
	}
	var i18n = settings.i18n || {};

	function showError(btn, message) {
		var entry = btn.closest('.wpmcp-history__step, .wpmcp-history__entry');
		if (!entry) {
			return;
		}
		var box = entry.querySelector(':scope > .wpmcp-history__error');
		if (!box) {
			box = document.createElement('p');
			box.className = 'wpmcp-history__error';
			box.setAttribute('role', 'alert');
			entry.appendChild(box);
		}
		box.textContent = message;
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.wpmcp-restore');
		if (!btn) {
			return;
		}
		e.preventDefault();
		var label = btn.textContent;
		btn.disabled = true;
		btn.textContent = i18n.restoring || label;

		var body = new URLSearchParams();
		if (btn.dataset.session) {
			// A plan run's one Restore undoes the whole run.
			body.set('action', settings.sessionAction);
			body.set('session_id', btn.dataset.session);
		} else {
			body.set('action', settings.restoreAction);
			body.set('operation_id', btn.dataset.op);
		}
		body.set('nonce', btn.dataset.nonce);
		fetch(settings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json().catch(function () {
					return { success: response.ok };
				});
			})
			.then(function (json) {
				if (json && json.success) {
					window.location.reload();
					return;
				}
				var message = json && json.data && json.data.message ? json.data.message : (i18n.failed || '');
				btn.disabled = false;
				btn.textContent = label;
				showError(btn, message);
			})
			.catch(function () {
				btn.disabled = false;
				btn.textContent = label;
				showError(btn, i18n.failed || '');
			});
	});

	function applyFilter(filter) {
		var shown = 0;
		document.querySelectorAll('.wpmcp-history__day').forEach(function (day) {
			var visible = 0;
			day.querySelectorAll('.wpmcp-history__entry').forEach(function (entry) {
				var steps = entry.querySelectorAll('.wpmcp-history__step');
				var states = steps.length ? Array.prototype.map.call(steps, function (s) { return s.dataset.state; }) : [entry.dataset.state];
				var match = 'all' === filter || states.indexOf(filter) !== -1;
				entry.hidden = !match;
				if (match) {
					visible++;
				}
			});
			day.hidden = 0 === visible;
			shown += visible;
		});
		var empty = document.querySelector('.wpmcp-history__empty-filter');
		if (empty) {
			empty.hidden = shown > 0;
		}
	}

	document.querySelectorAll('.wpmcp-history__filter').forEach(function (button) {
		button.addEventListener('click', function () {
			document.querySelectorAll('.wpmcp-history__filter').forEach(function (other) {
				other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
			});
			applyFilter(button.dataset.filter);
		});
	});

	function openTarget() {
		if (!window.location.hash || 0 !== window.location.hash.indexOf('#wpmcp-op-')) {
			return;
		}
		var target = document.getElementById(window.location.hash.slice(1));
		if (!target) {
			return;
		}
		var group = target.closest('details');
		if (group) {
			group.open = true;
		}
		target.scrollIntoView({ block: 'center' });
	}

	window.addEventListener('hashchange', openTarget);
	openTarget();
}());
