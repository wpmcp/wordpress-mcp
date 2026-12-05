/*
 * WPMCP Audit Log screen: Restore one change (issue #1126) and Undo a whole
 * session (issue #1150). Both confirm first and show the refusal instead of
 * reloading as if the request had worked.
 */
(function () {
	'use strict';

	var settings = window.wpmcpAuditLog;
	if (!settings) {
		return;
	}
	var text = settings.i18n;
	var storageKey = 'wpmcpUndoSessionResult';

	function notice(ok, message) {
		var heading = document.querySelector('.wrap h1');
		if (!heading) {
			return;
		}
		var div = document.createElement('div');
		div.className = 'notice is-dismissible ' + (ok ? 'notice-success' : 'notice-error');
		var p = document.createElement('p');
		p.textContent = message;
		div.appendChild(p);
		heading.insertAdjacentElement('afterend', div);
	}

	function post(body) {
		return fetch(settings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); });
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.wpmcp-restore');
		if (!btn) {
			return;
		}
		e.preventDefault();
		if (!window.confirm(text.restore.replace('%s', btn.dataset.label || btn.dataset.op))) {
			return;
		}
		btn.disabled = true;
		var body = new URLSearchParams();
		body.set('action', settings.restoreAction);
		body.set('operation_id', btn.dataset.op);
		body.set('nonce', btn.dataset.nonce);
		post(body)
			.then(function (res) {
				if (res && res.success) {
					window.location.reload();
					return;
				}
				btn.disabled = false;
				notice(false, (res && res.data && res.data.message) ? res.data.message : text.restoreFailed);
			})
			.catch(function () {
				btn.disabled = false;
				notice(false, text.restoreFailed);
			});
	});

	try {
		var saved = window.sessionStorage.getItem(storageKey);
		if (saved) {
			window.sessionStorage.removeItem(storageKey);
			var parsed = JSON.parse(saved);
			notice(!!parsed.ok, String(parsed.text));
		}
	} catch (err) {}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.wpmcp-undo-session');
		if (!btn) {
			return;
		}
		e.preventDefault();
		var count = parseInt(btn.dataset.count, 10) || 0;
		if (!window.confirm(text.ask.replace('%1$s', count).replace('%2$s', btn.dataset.session))) {
			return;
		}
		btn.disabled = true;
		var body = new URLSearchParams();
		body.set('action', settings.sessionAction);
		body.set('session_id', btn.dataset.session);
		body.set('nonce', btn.dataset.nonce);
		post(body)
			.then(function (res) {
				if (res && res.success) {
					var done = text.done.replace('%s', res.data.restored_count);
					var warnings = (res.data.warnings || []).join(' ');
					try {
						window.sessionStorage.setItem(storageKey, JSON.stringify({ ok: true, text: warnings ? done + ' ' + warnings : done }));
					} catch (err) {}
					window.location.reload();
					return;
				}
				btn.disabled = false;
				notice(false, (res && res.data && res.data.message) ? res.data.message : text.failed);
			})
			.catch(function () {
				btn.disabled = false;
				notice(false, text.failed);
			});
	});
}());
