// URLs for display and for page identity. Credentials, fragments and query
// values never reach a result or a report: a query value may be a token.

import { clean } from './text.mjs';

// Query keys WordPress itself uses to name a page; their values are kept
// when they are a plain number or slug.
const KEPT_KEYS = new Set(['p', 'page_id', 'post_type', 'paged', 'lang', 'cat', 'm']);

/** A URL safe to store and show, or '' when it is not an http(s) URL. */
export function cleanUrl(input) {
	if (typeof input !== 'string' || input.length > 4096) return '';
	let url;
	try {
		url = new URL(input);
	} catch {
		return '';
	}
	if (!['http:', 'https:'].includes(url.protocol)) return '';
	const parts = [];
	for (const [key, value] of url.searchParams) {
		if (parts.length >= 8) break;
		const k = clean(key, 40).replace(/[^A-Za-z0-9_.\-[\]]/g, '_');
		const keep = KEPT_KEYS.has(key) && /^[A-Za-z0-9_-]{1,40}$/.test(value);
		parts.push(`${k}=${keep ? value : 'removed'}`);
	}
	const path = url.pathname.length > 300 ? url.pathname.slice(0, 297) + '...' : url.pathname;
	return url.origin + path + (parts.length ? '?' + parts.join('&') : '');
}

/** What makes two saved results the same page: origin, path and kept query. */
export function pageIdentity(id, url) {
	return `${id}\n${cleanUrl(url)}`;
}
