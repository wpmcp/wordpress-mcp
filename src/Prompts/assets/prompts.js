/*
 * WPMCP Prompts screen. Fills the details a person typed into the prompt,
 * shows the result and copies it. Nothing typed here is sent anywhere: the
 * script makes no request. Open in Chat hands the filled prompt to the Chat
 * screen through sessionStorage, which stays in this browser tab.
 */
(function () {
	'use strict';

	var settings = window.wpmcpPrompts;
	var root = document.querySelector('.wpmcp-prompts');
	if (!root || !settings) {
		return;
	}
	var i18n = settings.i18n;

	function each(list, work) {
		Array.prototype.forEach.call(list, work);
	}

	function inputs(card) {
		return Array.prototype.slice.call(card.querySelectorAll('[data-wpmcp-token]'));
	}

	/*
	 * One pass over the template, so a value that looks like a token or a
	 * replacement pattern is kept as typed.
	 */
	function fill(card, whenMissing) {
		var values = {};
		inputs(card).forEach(function (input) {
			values[input.dataset.wpmcpToken] = input.value.trim() || input.dataset.wpmcpEmpty || whenMissing(input);
		});
		return card.querySelector('[data-wpmcp-template]').dataset.wpmcpTemplate.replace(/\{\{([a-z_]+)\}\}/g, function (token, name) {
			return Object.prototype.hasOwnProperty.call(values, name) ? values[name] : token;
		});
	}

	function preview(card) {
		card.querySelector('[data-wpmcp-template]').textContent = fill(card, function (input) {
			return '[' + input.dataset.wpmcpLabel + ']';
		});
	}

	/* Cleared first, so the same message twice is announced twice. */
	function say(card, message, failed) {
		var status = card.querySelector('[data-wpmcp-status]');
		status.textContent = '';
		status.classList.toggle('is-error', !!failed);
		window.setTimeout(function () {
			status.textContent = message;
		}, 60);
	}

	function flag(input, missing) {
		var error = document.getElementById(input.id + '-error');
		error.textContent = missing ? i18n.required : '';
		error.hidden = !missing;
		if (missing) {
			input.setAttribute('aria-invalid', 'true');
		} else {
			input.removeAttribute('aria-invalid');
		}
	}

	/* The filled prompt, or null after pointing at what is still empty. */
	function ready(card, message) {
		var empty = inputs(card).filter(function (input) {
			var missing = 'true' === input.getAttribute('aria-required') && '' === input.value.trim();
			flag(input, missing);
			return missing;
		});
		if (empty.length) {
			empty[0].focus();
			say(card, message.replace('%s', function () {
				return empty.map(function (input) { return input.dataset.wpmcpLabel; }).join(', ');
			}), true);
			return null;
		}
		return fill(card, function () { return ''; });
	}

	function selectText(card) {
		var range = document.createRange();
		range.selectNodeContents(card.querySelector('[data-wpmcp-template]'));
		var selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange(range);
	}

	/* For plain http, where navigator.clipboard does not exist. */
	function copyByCommand(text) {
		var before = document.activeElement;
		var area = document.createElement('textarea');
		area.value = text;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild(area);
		area.focus({ preventScroll: true });
		area.select();
		var ok = false;
		try {
			ok = document.execCommand('copy');
		} catch (e) {
			ok = false;
		}
		document.body.removeChild(area);
		if (before && before.focus) {
			before.focus();
		}
		return ok;
	}

	function copy(card) {
		var text = ready(card, i18n.missing);
		if (null === text) {
			return;
		}
		function done() {
			say(card, i18n.copied);
		}
		function fallback() {
			if (copyByCommand(text)) {
				done();
				return;
			}
			selectText(card);
			say(card, i18n.copyFailed, true);
		}
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(done, fallback);
			return;
		}
		fallback();
	}

	/* The link opens the Chat screen; the prompt waits for it in this tab. */
	function openChat(card, event) {
		var text = ready(card, i18n.chatMissing);
		if (null === text) {
			event.preventDefault();
			return;
		}
		try {
			window.sessionStorage.setItem(settings.chatKey, text);
		} catch (e) {
			event.preventDefault();
			say(card, i18n.chatFailed, true);
		}
	}

	root.addEventListener('click', function (event) {
		var card = event.target.closest('[data-wpmcp-prompt]');
		if (!card) {
			return;
		}
		if (event.target.closest('[data-wpmcp-copy]')) {
			copy(card);
		} else if (event.target.closest('[data-wpmcp-chat]')) {
			openChat(card, event);
		}
	});

	root.addEventListener('input', function (event) {
		var card = event.target.closest('[data-wpmcp-prompt]');
		if (!card || !event.target.dataset.wpmcpToken) {
			return;
		}
		if ('' !== event.target.value.trim()) {
			flag(event.target, false);
		}
		preview(card);
	});

	/* A browser may bring back typed values when the page is reloaded. */
	each(root.querySelectorAll('[data-wpmcp-prompt]'), preview);
}());
