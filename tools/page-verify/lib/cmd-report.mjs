// `bundle`: one page's saved HTML answer and browser result into a run folder.
// `report`: the before and after report from two run folders.

import path from 'node:path';
import { need } from './args.mjs';
import { exitFor } from './cmd-browser.mjs';
import { ensureDir, readText, subdir, writeJson } from './files.mjs';
import { savedAnswer, savedDefinitions } from './html-checks.mjs';
import { unwrapAnswer } from './mcp-answer.mjs';
import { loadRun, normalizeRun, PAGE_ID, isoTime } from './run-file.mjs';
import { parseOperation, reportSummary, writeReport } from './report.mjs';
import { copyShot } from './shots.mjs';
import { UsageError, clean, isPlainObject, parseJson } from './text.mjs';
import { cleanUrl, pagePath } from './url-clean.mjs';
import { MAX_JSON_BYTES, MAX_LABEL, SCHEMA_RUN } from './limits.mjs';

export const BUNDLE_ARGS = { id: 'value', label: 'value', 'captured-at': 'value', url: 'value', 'html-checks': 'value', 'html-answer': 'value', browser: 'value', out: 'value' };
export const REPORT_ARGS = { before: 'value', after: 'value', out: 'value', title: 'value', 'operation-ref': 'value', undo: 'value' };

function json(file, what) {
	return parseJson(readText(file, what), what, MAX_JSON_BYTES);
}

/** Move the screenshots a browser result names into <run>/pages/<id>/screenshots. */
export function adoptShots(browser, fromDir, runDir, id) {
	let dir = null;
	const move = (holder) => {
		if (!isPlainObject(holder) || typeof holder.screenshot !== 'string') return;
		const copied = copyShot(fromDir, holder.screenshot, () => (dir ??= subdir(runDir, 'pages', id, 'screenshots')), '');
		holder.screenshot = null === copied.name ? null : `screenshots/${copied.name}`;
		if (null === copied.name) holder.screenshot_skipped = copied.skipped;
	};
	for (const view of Array.isArray(browser.viewports) ? browser.viewports : []) {
		move(view);
		for (const target of Array.isArray(view?.targets) ? view.targets : []) move(target);
	}
}

export function bundleCommand(options, io) {
	const id = need(options, 'id');
	if (!PAGE_ID.test(id)) throw new UsageError('--id: lowercase letters, digits, underscore or hyphen, at most 40');
	const label = clean(need(options, 'label'), MAX_LABEL);
	const page = { id, url: '' };
	// Which page each saved file says it is about.
	const named = [];

	if (undefined !== options['html-checks'] || undefined !== options['html-answer']) {
		const answer = json(need(options, 'html-answer'), 'html answer');
		// Accept the tool answer bare, inside an MCP result or inside a JSON-RPC reply.
		const inner = unwrapAnswer(answer, 'html answer');
		// Only the checked facts and results are kept: the run file never
		// holds the raw answer, its raw address or anything else in it.
		page.html = { definitions: savedDefinitions(json(need(options, 'html-checks'), 'html checks')), answer: savedAnswer(inner) };
		page.url = page.html.answer?.final_url ?? '';
		if ('' !== page.url) named.push(['the HTML answer', page.url]);
	}
	let browserFile = null;
	if (undefined !== options.browser) {
		browserFile = options.browser.endsWith('.json') ? options.browser : path.join(options.browser, 'browser-check.json');
		page.browser = json(browserFile, 'browser result');
		const address = cleanUrl(page.browser?.page?.url);
		if ('' !== address) named.push(['the browser result', address]);
		page.url = address || page.url;
	}
	if (undefined !== options.url) {
		page.url = cleanUrl(options.url);
		if ('' === page.url) throw new UsageError('--url: expected an http or https address');
		// --url may move the page to another origin (a saved answer from the
		// live address, a browser result from the fixture), never to another page.
		for (const [what, address] of named) {
			if (pagePath(address) !== pagePath(page.url)) throw new UsageError(`--url: ${what} is for ${clean(pagePath(address), 120)}, not for ${clean(pagePath(page.url), 120)}`);
		}
	}
	if (undefined === page.html && undefined === page.browser) throw new UsageError('give --html-checks with --html-answer, --browser, or both');
	if ('' === page.url) throw new UsageError('--url: the page address is not in the saved files; pass it');

	const capturedAt = undefined === options['captured-at'] ? new Date().toISOString() : isoTime(options['captured-at']);
	if ('' === capturedAt) throw new UsageError('--captured-at: expected an ISO 8601 time');
	const run = { schema: SCHEMA_RUN, label, captured_at: capturedAt, html_source: 'offline_replay', origin: new URL(page.url).origin, complete: true, pages: [page] };
	normalizeRun(run);
	const out = ensureDir(need(options, 'out'));
	if (page.browser) adoptShots(page.browser, path.dirname(path.resolve(browserFile)), out, id);
	writeJson(path.join(out, 'run.json'), run);
	io.out(`Run file: ${path.join(out, 'run.json')}\n`);
	return 0;
}

export function reportCommand(options, io) {
	const after = loadRun(need(options, 'after'), 'after run');
	const before = undefined === options.before ? null : loadRun(options.before, 'before run');
	const operation = parseOperation(options['operation-ref'], options.undo);
	const result = writeReport(before, after, need(options, 'out'), { title: options.title, operation });
	io.out(reportSummary(result));
	return exitFor(result.compact.verdict);
}
