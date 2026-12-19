// Which origins a run may talk to. Only local fixture origins are accepted:
// this tool is for a site on your own machine, never a production site.

import { spawnSync } from 'node:child_process';
import { UsageError } from './text.mjs';
import { MAX_URL_LENGTH } from './limits.mjs';

// One DNS label: letters, digits and inner hyphens. Nothing else may reach
// the browser's proxy bypass list or host resolver rules, where a comma, a
// star, a semicolon or a space would change what the rule means.
const LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
const HOST_NAME = new RegExp(`^${LABEL}(?:\\.${LABEL})*$`);
const IPV4_LOOPBACK = /^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/;

function isLocalHost(hostname) {
	const host = hostname.toLowerCase();
	if ('[::1]' === host) return true;
	if (IPV4_LOOPBACK.test(host)) return host.split('.').every((part) => Number(part) <= 255);
	if (host.length > 253 || !HOST_NAME.test(host)) return false;
	return 'localhost' === host || /\.(localhost|test|local)$/.test(host);
}

/** True for a name the browser resolves itself (never through DNS): localhost and *.localhost. */
function isLoopbackName(host) {
	return '[::1]' === host || IPV4_LOOPBACK.test(host) || 'localhost' === host || host.endsWith('.localhost');
}

function isLoopbackAddress(address) {
	return IPV4_LOOPBACK.test(address) || '::1' === address || /^::ffff:127\./i.test(address);
}

/**
 * Names ending in .test or .local are only trusted after they resolve, here
 * and now, to loopback addresses and nothing else. The browser is then
 * pinned to that address (host resolver rules), so a later DNS answer cannot
 * move it. Anything else is refused before a browser starts.
 * @param {string[]} origins approved origins (from parseOrigin)
 * @param {(host: string) => Promise<{address: string}[]>} [resolve] for tests
 * @returns {Promise<string[]>} "MAP <host> <address>" rules, one per name
 */
// A name the system cannot resolve can take half a minute to fail (mDNS),
// and a pending system lookup also holds up the end of the process. The
// lookup runs in a short-lived child process that is killed after 5 s.
const LOOKUP_MS = 5000;
const LOOKUP_SCRIPT = "require('node:dns').lookup(process.argv[1], { all: true, verbatim: true }, (e, a) => { process.stdout.write(JSON.stringify(e ? { error: e.code || 'ERROR' } : { addresses: a })); });";

async function lookupBounded(host) {
	const child = spawnSync(process.execPath, ['-e', LOOKUP_SCRIPT, host], { encoding: 'utf8', timeout: LOOKUP_MS, killSignal: 'SIGKILL', maxBuffer: 64 * 1024 });
	let answer = null;
	try {
		answer = JSON.parse(child.stdout || 'null');
	} catch {
		answer = null;
	}
	if (null === answer || !Array.isArray(answer.addresses)) throw new Error(answer?.error ?? 'ETIMEOUT');
	return answer.addresses.filter((entry) => entry && typeof entry.address === 'string');
}

export async function pinLocalNames(origins, resolve = lookupBounded) {
	const rules = [];
	for (const origin of origins) {
		const host = new URL(origin).hostname;
		if (isLoopbackName(host) || rules.some((rule) => rule.startsWith(`MAP ${host} `))) continue;
		let addresses;
		try {
			addresses = (await resolve(host)).map((entry) => entry.address);
		} catch {
			throw new UsageError(`${host} does not resolve on this machine (within ${LOOKUP_MS / 1000} s). Names ending in .test or .local must resolve to a loopback address (127.0.0.0/8 or ::1), for example through the hosts file`);
		}
		if (0 === addresses.length || !addresses.every(isLoopbackAddress)) {
			throw new UsageError(`${host} resolves to ${addresses.slice(0, 3).join(', ') || 'nothing'}, not only to loopback. This tool loads pages from this machine only`);
		}
		const pinned = addresses.find((a) => IPV4_LOOPBACK.test(a)) ?? (addresses.includes('::1') ? '[::1]' : '127.0.0.1');
		rules.push(`MAP ${host} ${pinned}`);
	}
	return rules;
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
		throw new UsageError(`${what}: ${url.hostname} is not a local host. Accepted: localhost, 127.0.0.0/8, [::1], and plain host names (letters, digits, hyphens) ending in .localhost, or in .test or .local when they resolve to loopback`);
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
	// new URL('//other.example/x', origin) would leave the origin: refuse it.
	const rebased = new URL(url.pathname + url.search, fixtureOrigin);
	if (rebased.origin !== fixtureOrigin) throw new UsageError('recipe url: its path would leave the fixture origin when rebased');
	return rebased.href;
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
