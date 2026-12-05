/*
 * WPMCP Agent History screen: the Restore button posts the operation id and
 * its nonce to the restore AJAX action, then reloads the list.
 */
(function () {
	'use strict';

	var settings = window.wpmcpHistory;
	if (!settings) {
		return;
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.wpmcp-restore');
		if (!btn) {
			return;
		}
		e.preventDefault();
		var body = new URLSearchParams();
		body.set('action', settings.restoreAction);
		body.set('operation_id', btn.dataset.op);
		body.set('nonce', btn.dataset.nonce);
		fetch(settings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function () { window.location.reload(); });
	});
}());
