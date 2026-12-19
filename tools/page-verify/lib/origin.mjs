// Which origins a run may talk to. Only local fixture origins are accepted:
// this tool is for a site on your own machine, never a production site.

import { UsageError } from './text.mjs';
import { MAX_URL_LENGTH } from './limits.mjs';

function isLocalHost(hostname) {
	const host = hostname.toLowerCase();
	if ('localhost' === host || '[::1]' === host) return true;
	if (/^127(\.\d{1,3}){3}$/.test(host)) return true;
	return /\.(localhost|test|local)$/.test(host);
}

/**
 * A user-selected fixture origin: http or https, a local host name, no
 * credentials, no path, query or fragment.
 */
export function parseOrigin(input, what = 'origin') {
	if (typeof input !== 'string' || '' === input || input.length > 300) throw new UsageError(`${what}: expected an origin such as http://127.0.0.1:8080`);
	let url;
	try {
		url = new URL(input);
	} catch {
		throw new UsageError(`${what}: not a URL`);
	}
	if (!['http:', 'https:'].includes(url.protocol)) throw new UsageError(`${what}: only http and https are accepted`);
	if ('' !== url.username || '' !== url.password) throw new UsageError(`${what}: must not carry credentials`);
	if (!['', '/'].includes(url.pathname) || '' !== url.search || '' !== url.hash) throw new UsageError(`${what}: give the origin only, without a path or query`);
	if (!isLocalHost(url.hostname)) {
		throw new UsageError(`${what}: ${url.hostname} is not a local host. Accepted: localhost, 127.0.0.0/8, [::1], and names ending in .localhost, .test or .local`);
	}
	return url.origin;
}

/** host:port as a Chromium proxy bypass rule for one origin. */
export function bypassRule(origin) {
	const url = new URL(origin);
	const port = url.port || ('https:' === url.protocol ? '443' : '80');
	return `${url.hostname}:${port}`;
}

/**
 * The address to load: the recipe URL when it is on the fixture origin, or
 * its path moved onto the fixture origin when rebase is on. The fragment is
 * dropped. Credentials in the URL are refused.
 */
export function resolvePageUrl(recipeUrl, fixtureOrigin, { rebase = false } = {}) {
	if (typeof recipeUrl !== 'string' || '' === recipeUrl || recipeUrl.length > MAX_URL_LENGTH) throw new UsageError('recipe url: missing or too long');
	let url;
	try {
		url = new URL(recipeUrl);
	} catch {
		throw new UsageError('recipe url: not an absolute URL');
	}
	if (!['http:', 'https:'].includes(url.protocol)) throw new UsageError('recipe url: only http and https are accepted');
	if ('' !== url.username || '' !== url.password) throw new UsageError('recipe url: must not carry credentials');
	url.hash = '';
	if (url.origin === fixtureOrigin) return url.href;
	if (!rebase) {
		throw new UsageError(`recipe url: its origin is not the chosen fixture origin ${fixtureOrigin}. Pass --rebase-url to load the same path on the fixture origin instead.`);
	}
	return new URL(url.pathname + url.search, fixtureOrigin).href;
}

/** A site path from a manifest: starts with one slash, stays on the origin. */
export function resolvePath(path, origin, what = 'path') {
	if (typeof path !== 'string' || path.length > 1024 || !/^\/(?!\/)/.test(path) || /[\\\u0000-\u001f]/.test(path) || path.includes('#')) {
		throw new UsageError(`${what}: expected a path that starts with one slash`);
	}
	const url = new URL(path, origin);
	if (url.origin !== origin) throw new UsageError(`${what}: leaves the fixture origin`);
	return url.href;
}
