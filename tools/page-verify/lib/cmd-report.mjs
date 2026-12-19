// `bundle`: one page's saved HTML answer and browser result into a run folder.
// `report`: the before and after report from two run folders.

import path from 'node:path';
import { need } from './args.mjs';
import { exitFor } from './cmd-browser.mjs';
import { ensureDir, readText, writeJson } from './files.mjs';
import { loadRun, normalizeRun, PAGE_ID, isoTime } from './run-file.mjs';
import { parseOperation, reportSummary, writeReport } from './report.mjs';
import { copyShot } from './shots.mjs';
import { UsageError, clean, isPlainObject, parseJson } from './text.mjs';
import { cleanUrl } from './url-clean.mjs';
import { MAX_JSON_BYTES, MAX_LABEL, SCHEMA_RUN } from './limits.mjs';

export const BUNDLE_ARGS = { id: 'value', label: 'value', 'captured-at': 'value', url: 'value', 'html-checks': 'value', 'html-answer': 'value', browser: 'value', out: 'value' };
export const REPORT_ARGS = { before: 'value', after: 'value', out: 'value', title: 'value', 'operation-ref': 'value', undo: 'value' };

function json(file, what) {
	return parseJson(readText(file, what), what, MAX_JSON_BYTES);
}

/** Move the screenshots a browser result names into <run>/pages/<id>/screenshots. */
export function adoptShots(browser, fromDir, pageDir) {
	const move = (holder) => {
		if (!isPlainObject(holder) || typeof holder.screenshot !== 'string') return;
		const name = copyShot(fromDir, holder.screenshot, path.join(pageDir, 'screenshots'), '');
		holder.screenshot = null === name ? null : `screenshots/${name}`;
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

	if (undefined !== options['html-checks'] || undefined !== options['html-answer']) {
		const answer = json(need(options, 'html-answer'), 'html answer');
		// Accept the tool answer bare or inside an MCP result.
		const inner = isPlainObject(answer?.result?.structuredContent) ? answer.result.structuredContent : isPlainObject(answer?.structuredContent) ? answer.structuredContent : answer;
		page.html = { definitions: json(need(options, 'html-checks'), 'html checks'), answer: inner };
		page.url = cleanUrl(inner?.final_url);
	}
	const out = ensureDir(need(options, 'out'));
	if (undefined !== options.browser) {
		const file = options.browser.endsWith('.json') ? options.browser : path.join(options.browser, 'browser-check.json');
		page.browser = json(file, 'browser result');
		page.url = cleanUrl(page.browser?.page?.url) || page.url;
	}
	if (undefined !== options.url) page.url = cleanUrl(options.url);
	if (undefined === page.html && undefined === page.browser) throw new UsageError('give --html-checks with --html-answer, --browser, or both');
	if ('' === page.url) throw new UsageError('--url: the page address is not in the saved files; pass it');

	const capturedAt = undefined === options['captured-at'] ? new Date().toISOString() : isoTime(options['captured-at']);
	if ('' === capturedAt) throw new UsageError('--captured-at: expected an ISO 8601 time');
	const run = { schema: SCHEMA_RUN, label, captured_at: capturedAt, html_source: 'offline_replay', origin: new URL(page.url).origin, complete: true, pages: [page] };
	normalizeRun(run);
	if (page.browser) {
		const file = options.browser.endsWith('.json') ? options.browser : path.join(options.browser, 'browser-check.json');
		adoptShots(page.browser, path.dirname(path.resolve(file)), path.join(out, 'pages', id));
	}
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
