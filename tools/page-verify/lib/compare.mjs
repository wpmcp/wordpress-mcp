// Before and after. Two results are compared only when the page identity
// matches, and item by item only when the check definition or the viewport
// size and target are the same on both sides. A check that did not run, or
// could not decide, on either side is never counted as resolved.

import { pageIdentity } from './url-clean.mjs';
import { MAX_SCREENSHOT_PAIRS } from './limits.mjs';

export const CHANGES = ['newly_failing', 'resolved', 'still_failing', 'unknown', 'unchanged_pass', 'no_baseline', 'not_rerun', 'not_compared'];

/** @param {string|null} before @param {string|null} after pass, fail, inconclusive or null */
export function classify(before, after) {
	if (null === after) return 'not_rerun';
	if (null === before) return 'no_baseline';
	if ('pass' === before && 'pass' === after) return 'unchanged_pass';
	if ('fail' === before && 'fail' === after) return 'still_failing';
	if ('fail' === before && 'pass' === after) return 'resolved';
	if ('pass' === before && 'fail' === after) return 'newly_failing';
	return 'unknown';
}

function side(item) {
	if (!item) return null;
	return { status: item.status, detail: item.detail ?? item.reason ?? '', screenshot: item.screenshot ?? null, shot_note: item.shot_note ?? '' };
}

function pair(beforeItems, afterItems, comparable) {
	const before = new Map((beforeItems ?? []).map((i) => [i.key, i]));
	const rows = [];
	for (const item of afterItems ?? []) {
		const old = comparable ? before.get(item.key) : undefined;
		before.delete(item.key);
		rows.push({
			key: item.key, label: item.label, kind: item.kind ?? 'check', width: item.width ?? null, height: item.height ?? null,
			before: side(old), after: side(item),
			change: comparable ? classify(old ? old.status : null, item.status) : 'not_compared',
		});
	}
	if (comparable) {
		for (const old of before.values()) {
			rows.push({ key: old.key, label: old.label, kind: old.kind ?? 'check', width: old.width ?? null, height: old.height ?? null, before: side(old), after: null, change: 'not_rerun' });
		}
	}
	return rows;
}

function count(rows) {
	const out = { now_pass: 0, now_fail: 0, now_inconclusive: 0 };
	for (const change of CHANGES) out[change] = 0;
	for (const row of rows) {
		out[row.change]++;
		if (row.after) out[`now_${row.after.status}`]++;
	}
	return out;
}

function add(total, part) {
	for (const key of Object.keys(part)) total[key] = (total[key] ?? 0) + part[key];
	return total;
}

/**
 * @param {object|null} before a normalized run, or null when there is no baseline
 * @param {object} after a normalized run
 */
export function compareRuns(before, after) {
	const pages = [];
	const summary = { pages: after.pages.length, pages_compared: 0, html: count([]), browser: count([]) };
	let pairsLeft = MAX_SCREENSHOT_PAIRS;
	let shotsOmitted = 0;
	const usedBefore = new Set();

	for (const page of after.pages) {
		const sameId = before ? before.pages.find((p) => p.id === page.id) : undefined;
		let comparison = 'no_baseline';
		if (sameId) {
			usedBefore.add(sameId.id);
			comparison = pageIdentity(sameId.id, sameId.url) === pageIdentity(page.id, page.url) ? 'compared' : 'page_mismatch';
		}
		const old = 'compared' === comparison ? sameId : null;
		const comparable = 'page_mismatch' !== comparison;
		const html = page.html ? pair(old?.html?.items, page.html.items, comparable) : (old?.html ? pair(old.html.items, [], true) : []);
		const browser = page.browser ? pair(old?.browser?.items, page.browser.items, comparable) : (old?.browser ? pair(old.browser.items, [], true) : []);
		if ('compared' === comparison) summary.pages_compared++;
		add(summary.html, count(html));
		add(summary.browser, count(browser));

		// Screenshot pairs: the page at each width, then targets that are not a plain pass.
		const shots = [];
		const wanted = browser.filter((row) => 'overflow' === row.kind).concat(browser.filter((row) => 'target' === row.kind && 'unchanged_pass' !== row.change && 'no_baseline' !== row.change));
		for (const row of wanted) {
			// A pair is shown when either side has an image or says why it has none.
			if (!row.before?.screenshot && !row.after?.screenshot && !row.before?.shot_note && !row.after?.shot_note) continue;
			if (pairsLeft <= 0) {
				shotsOmitted++;
				continue;
			}
			pairsLeft--;
			shots.push({
				label: 'overflow' === row.kind ? `Page at ${row.width} x ${row.height}` : `${row.label} at ${row.width} x ${row.height}`,
				before: row.before?.screenshot ? { dir: old.shots_dir, file: row.before.screenshot } : row.before?.shot_note ? { note: row.before.shot_note } : null,
				after: row.after?.screenshot ? { dir: page.shots_dir, file: row.after.screenshot } : row.after?.shot_note ? { note: row.after.shot_note } : null,
			});
		}
		pages.push({
			id: page.id, url: page.url, comparison,
			before_url: sameId ? sameId.url : '',
			verdict_before: old ? old.verdict : null, verdict_after: page.verdict,
			incomplete: page.incomplete,
			html: { requested: null !== page.html, source: page.html?.source ?? '', verdict: page.html?.verdict ?? null, reason: page.html?.reason ?? '', rows: html },
			browser: { requested: null !== page.browser, verdict: page.browser?.verdict ?? null, build: page.browser?.browser ?? '', rows: browser },
			shots,
		});
	}
	return {
		pages,
		baseline_pages_not_rerun: before ? before.pages.filter((p) => !usedBefore.has(p.id)).map((p) => ({ id: p.id, url: p.url })) : [],
		summary: { ...summary, screenshot_pairs_omitted: shotsOmitted },
	};
}
