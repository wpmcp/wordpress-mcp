/*
 * WPMCP Redirects screen: Create and Dismiss on a pending suggestion post to
 * the suggestion AJAX action, then reload the tables.
 */
(function () {
	'use strict';

	var settings = window.wpmcpRedirects;
	if (!settings) {
		return;
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.wpmcp-suggestion');
		if (!btn) {
			return;
		}
		e.preventDefault();
		var body = new URLSearchParams();
		body.set('action', settings.action);
		body.set('op', btn.dataset.op);
		body.set('source', btn.dataset.source);
		body.set('nonce', btn.dataset.nonce);
		if (btn.dataset.post) {
			body.set('target_post_id', btn.dataset.post);
		}
		fetch(settings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function () { window.location.reload(); });
	});
}());
