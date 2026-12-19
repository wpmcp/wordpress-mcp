// The saved run: what one verification pass found, for one to ten pages.
//
//   <run folder>/run.json
//   <run folder>/pages/<page id>/screenshots/*.png
//
// run.json embeds, per page, the check definitions with the saved HTML answer
// and the browser result. Everything read back from a run file is treated as
// untrusted input and rebuilt field by field.

import path from 'node:path';
import { lstatSync } from 'node:fs';
import { readText } from './files.mjs';
import { parseDefinitions, replayHtml } from './html-checks.mjs';
import { targetVerdict, worst } from './browser-check.mjs';
import { UsageError, clean, isInt, isPlainObject, parseJson } from './text.mjs';
import { cleanUrl, pagePath } from './url-clean.mjs';
import { SHOT_REASONS } from './shots.mjs';
import { MAX_JSON_BYTES, MAX_LABEL, MAX_PAGES, MAX_TARGETS, MAX_VIEWPORTS, SCHEMA_BROWSER, SCHEMA_RUN } from './limits.mjs';

export const PAGE_ID = /^[a-z0-9][a-z0-9_-]{0,39}$/;
const SHOT = /^screenshots\/((?:page|target-\d{1,2})-w\d{3,4}\.png)$/;

export function isoTime(value) {
	if (typeof value !== 'string' || value.length > 40) return '';
	const time = Date.parse(value);
	return Number.isFinite(time) ? new Date(time).toISOString() : '';
}

function shot(value) {
	return typeof value === 'string' && SHOT.test(value) ? value : null;
}

/** Why a saved result has no screenshot, when it says so in words this tool uses. */
function shotNote(holder) {
	const note = holder?.screenshot_skipped;
	return typeof note === 'string' && Object.hasOwn(SHOT_REASONS, note) ? note : '';
}

function blockerText(blocker) {
	if (!isPlainObject(blocker)) return '';
	const tag = clean(blocker.tag, 20).replace(/[^a-z0-9-]/g, '') || 'element';
	const id = clean(blocker.id, 40);
	const position = ['fixed', 'sticky'].includes(blocker.position) ? blocker.position : 'other';
	return `${tag}${id ? '#' + id : ''} (position ${position})`;
}

/** A browser-check result rebuilt as comparable items. */
export function normalizeBrowser(raw) {
	if (!isPlainObject(raw) || SCHEMA_BROWSER !== raw.schema) throw new UsageError(`browser result: expected schema ${SCHEMA_BROWSER}`);
	if (!Array.isArray(raw.viewports) || !Array.isArray(raw.targets)) throw new UsageError('browser result: viewports and targets are missing');
	if (raw.viewports.length > MAX_VIEWPORTS || raw.targets.length > MAX_TARGETS) throw new UsageError('browser result: too many viewports or targets');
	const targets = raw.targets.map((t, index) => ({
		key: isPlainObject(t) && typeof t.key === 'string' && t.key.length <= 3000 ? t.key : `unreadable-${index}`,
		label: clean(isPlainObject(t) ? t.label : '', MAX_LABEL) || `target ${index}`,
		hidden_on: isPlainObject(t) && Array.isArray(t.hidden_on) ? t.hidden_on.filter((device) => typeof device === 'string' && /^[a-z0-9][a-z0-9_-]{0,39}$/.test(device)).slice(0, 8) : [],
	}));
	const tolerance = isInt(raw.settings?.overflow_tolerance_px, 0, 16) ? raw.settings.overflow_tolerance_px : 0;
	const items = [];
	const views = [];
	// One item per key. A second result for the same key (two views of one
	// size, two rows for one target) cannot be told apart: inconclusive.
	const byKey = new Map();
	const add = (item) => {
		const earlier = byKey.get(item.key);
		if (undefined !== earlier) {
			Object.assign(earlier, { status: 'inconclusive', detail: 'the saved result has two results for this', screenshot: null, shot_note: '' });
			return;
		}
		byKey.set(item.key, item);
		items.push(item);
	};
	for (const view of raw.viewports) {
		if (!isPlainObject(view) || !isInt(view.width, 1, 10000) || !isInt(view.height, 1, 10000)) throw new UsageError('browser result: a viewport has no size');
		const size = `${view.width}x${view.height}`;
		const measured = 'measured' === view.status;
		const overflow = isInt(view.overflow_px, 0, 1000000) ? view.overflow_px : null;
		const pageStatus = clean(String(view.status ?? ''), 30).replace(/[^a-z_]/g, '') || 'unknown';
		views.push({ width: view.width, height: view.height, status: pageStatus, screenshot: shot(view.screenshot) });
		// The tolerance is part of what was checked: a run with another
		// tolerance is another check, never a resolution.
		add({
			key: `overflow|${size}|tolerance ${tolerance}`,
			kind: 'overflow',
			width: view.width,
			height: view.height,
			label: 'Horizontal overflow',
			status: !measured || null === overflow ? 'inconclusive' : overflow > tolerance ? 'fail' : 'pass',
			detail: !measured ? `page ${pageStatus}` : null === overflow ? 'not measured' : `${overflow} px${tolerance > 0 ? ` (tolerance ${tolerance} px)` : ''}`,
			screenshot: shot(view.screenshot),
			shot_note: shotNote(view),
		});
		const list = Array.isArray(view.targets) ? view.targets.slice(0, MAX_TARGETS) : [];
		const rowFor = new Map();
		for (const t of list) {
			if (!isPlainObject(t) || !isInt(t.index, 0, targets.length - 1)) continue;
			rowFor.set(t.index, rowFor.has(t.index) ? null : t);
		}
		// Every declared target gets an item at every width: a target the saved
		// result does not report on is inconclusive, never left out.
		targets.forEach((target, index) => {
			const t = rowFor.get(index);
			const key = `target|${size}|${target.key}`;
			const base = { key, kind: 'target', width: view.width, height: view.height, label: target.label };
			if (undefined === t || null === t) {
				add({ ...base, status: 'inconclusive', detail: undefined === t ? 'not in the saved result' : 'the saved result has two rows for this target', screenshot: null, shot_note: '' });
				return;
			}
			const status = clean(String(t.status ?? ''), 20).replace(/[^a-z]/g, '') || 'inconclusive';
			let detail = status;
			if ('blocked' === status) detail = `blocked by ${blockerText(t.blocker)}`;
			else if ('duplicate' === status && isInt(t.count, 2, 100000)) detail = `duplicate, found ${isInt(t.rendered_count, 2, 100000) ? t.rendered_count : t.count}`;
			else if ('ok' !== status && typeof t.reason === 'string' && /^[a-z_]{1,60}$/.test(t.reason)) detail = `${status}: ${t.reason.replaceAll('_', ' ')}`;
			if ('hidden' === status && target.hidden_on.length > 0) detail += `; an Elementor setting hides it on: ${target.hidden_on.join(', ')}`;
			add({ ...base, status: targetVerdict(status), detail, screenshot: shot(t.screenshot), shot_note: shotNote(t) });
		});
	}
	if (0 === views.length) {
		add({ key: 'browser|no viewport', kind: 'check', width: null, height: null, label: 'Browser check', status: 'inconclusive', detail: 'the saved result has no viewport, so nothing was measured', screenshot: null, shot_note: '' });
	}
	const repeatUnstable = isPlainObject(raw.repeat) && false === raw.repeat.stable;
	return {
		verdict: repeatUnstable ? 'inconclusive' : worst(items.map((i) => i.status)),
		url: cleanUrl(raw.page?.url),
		started_at: isoTime(raw.started_at),
		browser: `${clean(raw.browser?.name, 20)} ${clean(raw.browser?.version, 30)}`.trim(),
		viewports: views,
		items,
	};
}

/** One page of a run, rebuilt. */
function normalizePage(raw, index) {
	const what = `run page ${index}`;
	if (!isPlainObject(raw)) throw new UsageError(`${what}: expected an object`);
	if (typeof raw.id !== 'string' || !PAGE_ID.test(raw.id)) throw new UsageError(`${what}: id must be lowercase letters, digits, underscore or hyphen, at most 40`);
	const url = cleanUrl(raw.url);
	if ('' === url) throw new UsageError(`${what}: url is missing or not http(s)`);
	let html = null;
	if (isPlainObject(raw.html)) html = replayHtml(parseDefinitions(raw.html.definitions, `${what} checks`), raw.html.answer);
	let browser = isPlainObject(raw.browser) ? normalizeBrowser(raw.browser) : null;
	// Evidence names the page it is about. When the saved HTML answer or the
	// browser result names another page (path and kept query), it says
	// nothing about this one: all of it is inconclusive and nothing resolves.
	const here = pagePath(url);
	if (null !== html && '' !== html.final_url && pagePath(html.final_url) !== here) {
		html = { ...html, verdict: 'inconclusive', reason: 'evidence_is_for_another_page', items: html.items.map((item) => ({ ...item, status: 'inconclusive', reason: 'evidence_is_for_another_page' })) };
	}
	if (null !== browser && '' !== browser.url && pagePath(browser.url) !== here) {
		browser = { ...browser, verdict: 'inconclusive', items: browser.items.map((item) => ({ ...item, status: 'inconclusive', detail: 'evidence is for another page', screenshot: null })) };
	}
	const verdicts = [html?.verdict, browser?.verdict].filter(Boolean);
	let verdict = 0 === verdicts.length ? 'inconclusive' : worst(verdicts);
	if (true === raw.incomplete && 'pass' === verdict) verdict = 'inconclusive';
	return { id: raw.id, url, html, browser, verdict, incomplete: true === raw.incomplete, shots_dir: path.join('pages', raw.id) };
}

/** @returns the run rebuilt from untrusted JSON */
export function normalizeRun(raw) {
	if (!isPlainObject(raw) || SCHEMA_RUN !== raw.schema) throw new UsageError(`run file: expected schema ${SCHEMA_RUN}`);
	if (!Array.isArray(raw.pages) || 0 === raw.pages.length || raw.pages.length > MAX_PAGES) throw new UsageError(`run file: expected 1 to ${MAX_PAGES} pages`);
	const pages = raw.pages.map(normalizePage);
	if (new Set(pages.map((p) => p.id)).size !== pages.length) throw new UsageError('run file: a page id is used twice');
	const complete = false !== raw.complete;
	let verdict = worst(pages.map((p) => p.verdict));
	if (!complete && 'pass' === verdict) verdict = 'inconclusive';
	return {
		label: clean(raw.label, MAX_LABEL) || 'run',
		captured_at: isoTime(raw.captured_at),
		html_source: 'offline_replay' === raw.html_source ? 'offline_replay' : 'unknown',
		origin: cleanUrl(raw.origin).replace(/\/$/, ''),
		complete,
		verdict,
		pages,
	};
}

/** Read a run from a run folder or a run.json path. */
export function loadRun(location, what) {
	let file = location;
	try {
		if (lstatSync(location).isDirectory()) file = path.join(location, 'run.json');
	} catch {
		throw new UsageError(`${what}: cannot read ${clean(String(location), 200)}`);
	}
	const run = normalizeRun(parseJson(readText(file, what), what, MAX_JSON_BYTES));
	return { ...run, dir: path.dirname(path.resolve(file)) };
}
