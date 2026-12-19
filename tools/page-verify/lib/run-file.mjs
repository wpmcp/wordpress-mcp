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
import { cleanUrl } from './url-clean.mjs';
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
	for (const view of raw.viewports) {
		if (!isPlainObject(view) || !isInt(view.width, 1, 10000) || !isInt(view.height, 1, 10000)) throw new UsageError('browser result: a viewport has no size');
		const size = `${view.width}x${view.height}`;
		const measured = 'measured' === view.status;
		const overflow = isInt(view.overflow_px, 0, 1000000) ? view.overflow_px : null;
		const pageStatus = clean(String(view.status ?? ''), 30).replace(/[^a-z_]/g, '') || 'unknown';
		views.push({ width: view.width, height: view.height, status: pageStatus, screenshot: shot(view.screenshot) });
		items.push({
			key: `overflow|${size}`,
			kind: 'overflow',
			width: view.width,
			height: view.height,
			label: 'Horizontal overflow',
			status: !measured || null === overflow ? 'inconclusive' : overflow > tolerance ? 'fail' : 'pass',
			detail: !measured ? `page ${pageStatus}` : null === overflow ? 'not measured' : `${overflow} px`,
			screenshot: shot(view.screenshot),
		});
		const list = Array.isArray(view.targets) ? view.targets.slice(0, MAX_TARGETS) : [];
		for (const t of list) {
			if (!isPlainObject(t) || !isInt(t.index, 0, targets.length - 1)) continue;
			const status = clean(String(t.status ?? ''), 20).replace(/[^a-z]/g, '') || 'inconclusive';
			let detail = status;
			if ('blocked' === status) detail = `blocked by ${blockerText(t.blocker)}`;
			else if ('duplicate' === status && isInt(t.count, 2, 100000)) detail = `duplicate, found ${t.count}`;
			else if ('ok' !== status && typeof t.reason === 'string' && /^[a-z_]{1,60}$/.test(t.reason)) detail = `${status}: ${t.reason.replaceAll('_', ' ')}`;
			if ('hidden' === status && targets[t.index].hidden_on.length > 0) detail += `; an Elementor setting hides it on: ${targets[t.index].hidden_on.join(', ')}`;
			items.push({
				key: `target|${size}|${targets[t.index].key}`,
				kind: 'target',
				width: view.width,
				height: view.height,
				label: targets[t.index].label,
				status: targetVerdict(status),
				detail,
				screenshot: shot(t.screenshot),
			});
		}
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
	const browser = isPlainObject(raw.browser) ? normalizeBrowser(raw.browser) : null;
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
