// Run a validated manifest: one page after another, each inside its own time
// budget, the run file rewritten after every page so a slow or broken page
// cannot take the earlier results with it.

import path from 'node:path';
import { runBrowserCheck } from './browser-check.mjs';
import { ensureDir, subdir, writeJson } from './files.mjs';
import { savedAnswer, savedDefinitions } from './html-checks.mjs';
import { pinLocalNames } from './origin.mjs';
import { normalizeRun } from './run-file.mjs';
import { SetupError } from './text.mjs';
import { cleanUrl } from './url-clean.mjs';
import { EXIT, MAX_SHOT_BYTES_PER_RUN, SCHEMA_RUN } from './limits.mjs';

const GRACE_MS = 15000;

async function browserFor(page, manifest, playwright, pageDir, shared) {
	const controller = new AbortController();
	let timer;
	const guard = new Promise((_, reject) => {
		timer = setTimeout(() => {
			controller.abort();
			reject(new Error('budget'));
		}, manifest.timeouts.page + GRACE_MS);
	});
	try {
		const result = await Promise.race([
			runBrowserCheck({
				playwright,
				url: page.url,
				origins: [manifest.origin],
				viewports: page.browser.viewports,
				targets: page.browser.targets,
				height: manifest.height,
				timeouts: manifest.timeouts,
				outDir: pageDir,
				recipe: page.browser.recipe,
				signal: controller.signal,
				hostRules: shared.hostRules,
				screenshotBudget: shared.screenshotBudget,
			}),
			guard,
		]);
		return { result, reason: '' };
	} catch (error) {
		// A missing browser stops the whole run: every page would fail the same way.
		if (error instanceof SetupError) throw error;
		return { result: null, reason: 'budget' === error?.message ? 'page_time_budget_exceeded' : 'browser_check_did_not_run' };
	} finally {
		clearTimeout(timer);
	}
}

/**
 * @param {object} manifest from loadManifest()
 * @param {{playwright: object, outDir: string, label?: string, onPage?: (page: object) => void, screenshotBudget?: {bytes_left: number}}} options
 * @returns {Promise<{run: object, raw: object, exit: number}>}
 */
export async function runSite(manifest, options) {
	const out = ensureDir(options.outDir);
	const raw = {
		schema: SCHEMA_RUN,
		label: options.label ?? manifest.name,
		captured_at: new Date().toISOString(),
		html_source: manifest.html_source,
		origin: manifest.origin,
		complete: false,
		pages_planned: manifest.pages.length,
		pages: [],
	};
	const extras = new Map();
	const save = () => writeJson(path.join(out, 'run.json'), raw);
	// Checked once for the run: names ending in .test or .local must resolve
	// to loopback. One screenshot budget for all pages.
	const shared = { hostRules: await pinLocalNames([manifest.origin]), screenshotBudget: options.screenshotBudget ?? { bytes_left: MAX_SHOT_BYTES_PER_RUN } };
	save();

	for (const page of manifest.pages) {
		const started = Date.now();
		// The run file keeps cleaned addresses and only the checked parts of a saved answer.
		const entry = { id: page.id, url: cleanUrl(page.url) };
		if (null !== page.html) entry.html = { definitions: savedDefinitions(page.html.definitions), answer: savedAnswer(page.html.answer) };
		let reason = '';
		let findings = [];
		if (null !== page.browser) {
			const pageDir = subdir(out, 'pages', page.id);
			const browser = await browserFor(page, manifest, options.playwright, pageDir, shared);
			if (null === browser.result) {
				entry.incomplete = true;
				reason = browser.reason;
			} else {
				entry.browser = browser.result;
				findings = browser.result.findings;
				writeJson(path.join(pageDir, 'browser-check.json'), browser.result);
			}
		}
		entry.duration_ms = Date.now() - started;
		if ('' !== reason) entry.browser_reason = reason;
		raw.pages.push(entry);
		extras.set(page.id, { duration_ms: entry.duration_ms, browser_reason: reason, findings, browser_requested: null !== page.browser });
		save();
		options.onPage?.(entry);
	}
	raw.complete = true;
	save();

	const normal = normalizeRun(raw);
	const run = {
		...normal,
		origin: manifest.origin,
		pages: normal.pages.map((page) => {
			const extra = extras.get(page.id);
			const browser = page.browser ? { verdict: page.browser.verdict, findings: extra.findings } : extra.browser_requested ? { verdict: 'inconclusive', findings: [] } : null;
			return { id: page.id, url: page.url, verdict: page.verdict, html: page.html ? { verdict: page.html.verdict, reason: page.html.reason } : null, browser, browser_reason: extra.browser_reason, duration_ms: extra.duration_ms };
		}),
	};
	return { run, raw, exit: 'pass' === run.verdict ? EXIT.pass : 'fail' === run.verdict ? EXIT.fail : EXIT.inconclusive };
}
