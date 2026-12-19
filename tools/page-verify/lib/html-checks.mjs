// Saved answers of get-rendered-html page checks (checks_only: true), read
// back from disk. This tool never fetches them: it is an offline replay.
//
// An answer looks like
//   {"final_url": "...", "status_code": 200, "redirects": 0, "truncated": false, "content_hash": "<sha256>",
//    "checks": {"status": "pass", "results": [{"index": 0, "type": "h1_equals", "status": "pass", "reason": "matched", "count": 1}]}}
// and the definitions are the checks array that was sent with the call.

import { UsageError, canonical, clean, isInt, isPlainObject } from './text.mjs';
import { cleanHref, cleanUrl } from './url-clean.mjs';
import { CHECK_TYPES, MAX_CHECKS, MAX_CHECK_VALUE, MAX_URL_LENGTH } from './limits.mjs';

const VERDICTS = ['pass', 'fail', 'inconclusive'];

/** The checks array as it was sent, validated. */
export function parseDefinitions(list, what = 'checks') {
	if (!Array.isArray(list) || list.length > MAX_CHECKS) throw new UsageError(`${what}: expected a list of at most ${MAX_CHECKS} checks`);
	const seen = new Map();
	return list.map((def, index) => {
		const where = `${what}[${index}]`;
		if (!isPlainObject(def)) throw new UsageError(`${where}: expected an object`);
		if (!CHECK_TYPES.includes(def.type)) throw new UsageError(`${where}: type must be one of ${CHECK_TYPES.join(', ')}`);
		if (typeof def.value !== 'string' || '' === def.value || Array.from(def.value).length > MAX_CHECK_VALUE) throw new UsageError(`${where}: value must be text of 1 to ${MAX_CHECK_VALUE} characters`);
		const identity = { type: def.type, value: def.value };
		if ('link_equals' === def.type) {
			if (typeof def.href !== 'string' || '' === def.href || def.href.length > MAX_URL_LENGTH) throw new UsageError(`${where}: link_equals needs an href`);
			identity.href = def.href;
		}
		// The same definition twice is two checks; the second gets its own key.
		const base = canonical(identity);
		const nth = seen.get(base) ?? 0;
		seen.set(base, nth + 1);
		const shown = `${def.type}: "${clean(def.value, 60)}"` + ('link_equals' === def.type ? ` to ${clean(cleanHref(def.href) || 'an address', 80)}` : '');
		return { ...identity, key: 0 === nth ? base : `${base}#${nth}`, label: shown };
	});
}

function reason(value, fallback) {
	return typeof value === 'string' && /^[a-z0-9_]{1,64}$/.test(value) ? value : fallback;
}

/**
 * One page's HTML check results, matched to their definitions.
 * A result that does not line up with its definition is inconclusive.
 */
export function replayHtml(definitions, answer) {
	const facts = { source: 'offline_replay', final_url: '', status_code: null, redirects: null, truncated: null, content_hash: '' };
	let results = [];
	if (isPlainObject(answer)) {
		facts.final_url = cleanUrl(answer.final_url);
		facts.status_code = isInt(answer.status_code, 100, 599) ? answer.status_code : null;
		facts.redirects = isInt(answer.redirects, 0, 50) ? answer.redirects : null;
		facts.truncated = 'boolean' === typeof answer.truncated ? answer.truncated : null;
		facts.content_hash = typeof answer.content_hash === 'string' && /^[a-f0-9]{64}$/.test(answer.content_hash) ? answer.content_hash : '';
		if (isPlainObject(answer.checks) && Array.isArray(answer.checks.results)) results = answer.checks.results.slice(0, MAX_CHECKS * 2);
	}
	const byIndex = new Map();
	results.forEach((result, position) => {
		if (!isPlainObject(result)) return;
		const index = isInt(result.index, 0, MAX_CHECKS - 1) ? result.index : position;
		byIndex.set(index, byIndex.has(index) ? null : result);
	});

	const items = definitions.map((def, index) => {
		const item = { key: def.key, type: def.type, label: def.label, status: 'inconclusive', reason: 'no_saved_result', count: null };
		const result = byIndex.get(index);
		if (undefined === result) return item;
		if (null === result || result.type !== def.type) return { ...item, reason: 'saved_result_does_not_match_definition' };
		if (!VERDICTS.includes(result.status)) return { ...item, reason: 'unreadable_status' };
		return { ...item, status: result.status, reason: reason(result.reason, 'unknown'), count: isInt(result.count, 0, 100000) ? result.count : null };
	});
	// An answer with another number of results than definitions came from
	// another checks list: no row of it can be tied to a definition.
	const extra = results.length !== definitions.length;
	const tied = extra ? items.map((item) => ({ ...item, status: 'inconclusive', reason: 'saved_result_count_differs_from_definitions', count: null })) : items;
	const verdicts = tied.map((i) => i.status);
	const verdict = verdicts.includes('fail') ? 'fail' : verdicts.includes('inconclusive') || 0 === tied.length ? 'inconclusive' : 'pass';
	return { ...facts, verdict, reason: extra ? 'saved_result_count_differs_from_definitions' : '', items: tied };
}

/**
 * What a run file keeps of a saved answer: the facts and the check results,
 * each field checked, the address cleaned. Nothing else of the answer (page
 * text, its raw address with query values) is stored.
 */
export function savedAnswer(answer) {
	if (!isPlainObject(answer)) return null;
	const out = {
		final_url: cleanUrl(answer.final_url),
		status_code: isInt(answer.status_code, 100, 599) ? answer.status_code : null,
		redirects: isInt(answer.redirects, 0, 50) ? answer.redirects : null,
		truncated: 'boolean' === typeof answer.truncated ? answer.truncated : null,
		content_hash: typeof answer.content_hash === 'string' && /^[a-f0-9]{64}$/.test(answer.content_hash) ? answer.content_hash : '',
	};
	if (isPlainObject(answer.checks) && Array.isArray(answer.checks.results)) {
		out.checks = {
			status: VERDICTS.includes(answer.checks.status) ? answer.checks.status : 'inconclusive',
			results: answer.checks.results.slice(0, MAX_CHECKS * 2).map((result) => {
				if (!isPlainObject(result)) return null;
				const row = {
					type: CHECK_TYPES.includes(result.type) ? result.type : 'unknown',
					status: VERDICTS.includes(result.status) ? result.status : 'unreadable',
					reason: reason(result.reason, 'unknown'),
					count: isInt(result.count, 0, 100000) ? result.count : null,
				};
				return isInt(result.index, 0, MAX_CHECKS - 1) ? { index: result.index, ...row } : row;
			}),
		};
	}
	return out;
}

/** The definitions as a run file keeps them: a link_equals href without credentials, fragment or query values. */
export function savedDefinitions(list) {
	return parseDefinitions(list).map((def) => ('link_equals' === def.type ? { type: def.type, value: def.value, href: cleanHref(def.href) || 'removed' } : { type: def.type, value: def.value }));
}
