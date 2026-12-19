// `demo`: the shipped examples, end to end, on a throwaway local server.
//
//   1. Browser check of /winter-sale/ in its "before" state: the saved HTML
//      checks pass, yet a consent sheet covers the button at 360 px.
//   2. The same check after the defect is removed.
//   3. The before and after report of the two.
//   4. A three page site manifest: one pass, one fail, one inconclusive.

import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BROWSER_ARGS, planBrowserCheck, repeatBrowserCheck } from './cmd-browser.mjs';
import { bundleCommand, BUNDLE_ARGS } from './cmd-report.mjs';
import { parseArgs } from './args.mjs';
import { loadPlaywright } from './deps.mjs';
import { ensureDir, subdir, writeAtomic, writeJson } from './files.mjs';
import { DEMO_TMP_PREFIX } from './deps.mjs';
import { startFixtureServer } from './fixture-server.mjs';
import { loadRun } from './run-file.mjs';
import { reportSummary, writeReport } from './report.mjs';
import { runSite } from './site-run.mjs';
import { loadManifest } from './manifest.mjs';
import { browserSummary, siteSummary } from './summary.mjs';
import { clampInt } from './text.mjs';
import { EXIT } from './limits.mjs';

export const DEMO_ARGS = { out: 'value', port: 'value' };

const EXAMPLES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'examples');
const saved = (name) => path.join(EXAMPLES, 'saved', name);

export async function demoCommand(options, io) {
	const port = clampInt(options.port, { min: 0, max: 65535, default: 0 }, '--port');
	const playwright = loadPlaywright();
	// Without --out the demo writes to a temporary folder and removes it at
	// the end, also when it fails or is interrupted.
	const temporary = undefined === options.out ? mkdtempSync(path.join(tmpdir(), DEMO_TMP_PREFIX)) : null;
	const removeTemporary = () => {
		if (null !== temporary) rmSync(temporary, { recursive: true, force: true });
	};
	const onSignal = () => {
		removeTemporary();
		process.exit(130);
	};
	if (null !== temporary) {
		process.once('SIGINT', onSignal);
		process.once('SIGTERM', onSignal);
	}
	try {
		return await runDemo(ensureDir(temporary ?? options.out), null !== temporary, playwright, port, io);
	} finally {
		removeTemporary();
		process.off('SIGINT', onSignal);
		process.off('SIGTERM', onSignal);
	}
}

async function runDemo(out, temporary, playwright, port, io) {
	const server = await startFixtureServer(path.join(EXAMPLES, 'site-before'), port);
	const quiet = { out: () => {} };
	const expected = [];
	try {
		const browserArgs = (dir) => parseArgs(['--recipe', saved('winter-sale.recipe.json'), '--origin', server.origin, '--rebase-url', '--targets', saved('winter-sale.targets.json'), '--out', dir], BROWSER_ARGS);
		const state = async (name, root, answer, label) => {
			server.setRoot(path.join(EXAMPLES, root));
			const dir = subdir(out, `browser-${name}`);
			const result = await repeatBrowserCheck(planBrowserCheck(browserArgs(dir)), playwright, dir, 2);
			writeJson(path.join(dir, 'browser-check.json'), result);
			writeAtomic(path.join(dir, 'summary.txt'), browserSummary(result));
			bundleCommand(parseArgs(['--id', 'winter-sale', '--label', label, '--captured-at', result.started_at, '--html-checks', saved('winter-sale.checks.json'), '--html-answer', saved(answer),
				'--browser', dir, '--url', server.origin + '/winter-sale/', '--out', path.join(out, `run-${name}`)], BUNDLE_ARGS), quiet);
			return result;
		};

		io.out('== 1. Before: the saved HTML checks pass (4 of 4), the browser check does not ==\n');
		const before = await state('before', 'site-before', 'winter-sale.before.answer.json', 'Before the fix');
		io.out(browserSummary(before) + '\n');
		expected.push(['before is a fail at 360 only', 'fail' === before.verdict && before.findings.length === 1 && 360 === before.findings[0].width && 'blocked' === before.findings[0].status]);

		io.out('== 2. After: the consent sheet no longer covers the button ==\n');
		const after = await state('after', 'site', 'winter-sale.answer.json', 'After the fix');
		io.out(browserSummary(after) + '\n');
		expected.push(['after passes', 'pass' === after.verdict]);
		expected.push(['both states measured the same twice', true === before.repeat.stable && true === after.repeat.stable]);

		io.out('== 3. Before and after report ==\n');
		const report = writeReport(loadRun(path.join(out, 'run-before'), 'before run'), loadRun(path.join(out, 'run-after'), 'after run'), subdir(out, 'report'), { title: 'Winter sale page: before and after' });
		io.out(reportSummary(report) + '\n');
		expected.push(['the report counts one resolved item and nothing newly failing', 1 === report.compact.summary.browser.resolved && 0 === report.compact.summary.browser.newly_failing]);

		io.out('== 4. Site manifest: three pages, run one after another ==\n');
		const manifest = loadManifest(path.join(EXAMPLES, 'manifest.json'), { origin: server.origin });
		const site = await runSite(manifest, { playwright, outDir: subdir(out, 'site') });
		io.out(siteSummary(site.run));
		const siteReport = writeReport(null, loadRun(path.join(out, 'site'), 'site run'), subdir(out, 'site', 'report'), { title: 'North Studio example site' });
		io.out(temporary ? '\n' : `Report: ${siteReport.html}\n\n`);
		expected.push(['the site run has one pass, one fail and one inconclusive page', ['pass', 'fail', 'inconclusive'].every((v) => 1 === site.run.pages.filter((p) => p.verdict === v).length)]);
		expected.push(['the site run as a whole fails (exit status 1)', EXIT.fail === site.exit]);
	} finally {
		await server.close();
	}
	const wrong = expected.filter(([, ok]) => !ok);
	io.out(temporary ? 'Demo output was written to a temporary folder and has been removed. Pass --out <folder> to keep it.\n' : `Demo output: ${out}\n`);
	for (const [what, ok] of expected) io.out(`  ${ok ? 'as expected' : 'NOT AS EXPECTED'}: ${what}\n`);
	return 0 === wrong.length ? EXIT.pass : EXIT.fail;
}
