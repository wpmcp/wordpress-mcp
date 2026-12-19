// `site`: run a manifest of up to ten local pages and write a report.

import path from 'node:path';
import { need } from './args.mjs';
import { loadPlaywright } from './deps.mjs';
import { ensureDir, subdir, writeAtomic } from './files.mjs';
import { pinLocalNames } from './origin.mjs';
import { loadManifest } from './manifest.mjs';
import { loadRun } from './run-file.mjs';
import { parseOperation, writeReport } from './report.mjs';
import { runSite } from './site-run.mjs';
import { siteSummary } from './summary.mjs';
import { clean } from './text.mjs';
import { MAX_LABEL } from './limits.mjs';

export const SITE_ARGS = { manifest: 'value', origin: 'value', out: 'value', baseline: 'value', label: 'value', 'operation-ref': 'value', undo: 'value' };

export async function siteCommand(options, io) {
	// Everything is validated first: the manifest with its files, the
	// baseline and the options. Only then does a browser start.
	const manifest = loadManifest(need(options, 'manifest'), { origin: options.origin });
	const baseline = undefined === options.baseline ? null : loadRun(options.baseline, 'baseline run');
	const operation = parseOperation(options['operation-ref'], options.undo);
	await pinLocalNames([manifest.origin]);
	const out = ensureDir(need(options, 'out'));
	const playwright = loadPlaywright();

	const site = await runSite(manifest, {
		playwright,
		outDir: out,
		label: undefined === options.label ? undefined : clean(options.label, MAX_LABEL),
		onPage: (page) => io.err(`  done: ${page.id} (${page.duration_ms} ms)\n`),
	});
	const report = writeReport(baseline, loadRun(out, 'site run'), subdir(out, 'report'), { title: `${manifest.name}: page verification`, operation });
	const summary = siteSummary(site.run) + `Run file: ${path.join(out, 'run.json')}\nReport: ${report.html}\nCompact JSON: ${report.json}\n`;
	writeAtomic(path.join(out, 'summary.txt'), summary);
	io.out(summary);
	return site.exit;
}
