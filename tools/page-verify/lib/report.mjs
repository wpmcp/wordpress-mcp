// Build the report model from two runs, copy the screenshots it shows, and
// write report.html and report.json.

import path from 'node:path';
import { compareRuns } from './compare.mjs';
import { ensureDir, subdir, writeAtomic, writeJson } from './files.mjs';
import { renderReport } from './report-html.mjs';
import { SHOT_REASONS, copyShot } from './shots.mjs';
import { UsageError, clean } from './text.mjs';
import { LIMITS_NOTE, MAX_REPORT_SHOT_BYTES, SCHEMA_REPORT, TOOL_NAME, TOOL_VERSION } from './limits.mjs';

export function parseOperation(reference, undo) {
	if (undefined === reference) {
		if (undefined !== undo) throw new UsageError('--undo needs --operation-ref');
		return null;
	}
	if (typeof reference !== 'string' || !/^[A-Za-z0-9._:#-]{1,80}$/.test(reference)) throw new UsageError('--operation-ref: letters, digits and . _ : # - only, at most 80');
	const kind = undo ?? 'unknown';
	if (!['snapshot', 'irreversible', 'unknown'].includes(kind)) throw new UsageError('--undo: snapshot, irreversible or unknown');
	return { reference, undo: kind };
}

/**
 * @param {object|null} before loaded run (with dir) or null
 * @param {object} after loaded run (with dir)
 * @param {string} outDir
 * @param {{title?:string, operation?:object|null, now?:Date}} options
 */
export function writeReport(before, after, outDir, options = {}) {
	const out = ensureDir(outDir);
	const compared = compareRuns(before, after);
	let shotsDir = null;
	const budget = { bytes_left: options.screenshotBytes ?? MAX_REPORT_SHOT_BYTES };

	let shotsCopied = 0;
	const pages = compared.pages.map((page, pageIndex) => ({
		...page,
		shots: page.shots.map((shot) => {
			// Each side is a file name, or a note that says why there is none.
			const place = (side, source, run) => {
				if (null === source || null === run) return { file: null, note: '' };
				if (undefined === source.file) return { file: null, note: source.note };
				const copied = copyShot(path.join(run.dir, source.dir), source.file, () => (shotsDir ??= subdir(out, 'screenshots')), `p${pageIndex}-${side}`, budget);
				if (null !== copied.name) shotsCopied++;
				return { file: copied.name, note: copied.skipped };
			};
			const b = place('before', shot.before, before);
			const a = place('after', shot.after, after);
			return { label: shot.label, before: b.file, after: a.file, before_note: SHOT_REASONS[b.note] ?? '', after_note: SHOT_REASONS[a.note] ?? '' };
		}),
	}));

	const notices = [
		shotsCopied > 0
			? 'Screenshots are local files in the screenshots folder next to this report. They show the page as it rendered and may show private content. Review every image before you share this folder.'
			: 'This report has no screenshots.',
		'offline_replay' === after.html_source
			? 'HTML check results are an offline replay of saved get-rendered-html answers. The report tool did not fetch them and cannot tell how old they are beyond the times recorded.'
			: 'The source of the HTML check results is not recorded.',
		'Browser checks ran in a local browser, logged out, against a local fixture site. They say nothing about logged-in views, other browsers or the live site.',
		LIMITS_NOTE,
	];
	if (!after.complete) notices.unshift('The current run is incomplete. Missing results are not passes.');
	if (compared.summary.screenshot_pairs_omitted > 0) notices.push(`${compared.summary.screenshot_pairs_omitted} screenshot pair(s) were left out to keep the report small.`);

	const sideMeta = (run) => (run ? { label: run.label, captured_at: run.captured_at, complete: run.complete } : null);
	const model = {
		title: clean(options.title ?? 'Page verification: before and after', 120),
		tool: `${TOOL_NAME} ${TOOL_VERSION}`,
		generated_at: (options.now ?? new Date()).toISOString(),
		origin: after.origin,
		before: sideMeta(before),
		after: sideMeta(after),
		verdict: after.verdict,
		operation: options.operation ?? null,
		notices,
		...compared,
		pages,
	};
	writeAtomic(path.join(out, 'report.html'), renderReport(model));

	const rows = (list) => list.map((r) => ({
		label: r.label,
		...(null !== r.width ? { viewport: `${r.width}x${r.height}` } : {}),
		before: r.before ? r.before.status : null,
		after: r.after ? r.after.status : null,
		change: r.change,
		...(r.after?.detail ? { detail: r.after.detail } : {}),
	}));
	const compact = {
		schema: SCHEMA_REPORT,
		generated_at: model.generated_at,
		title: model.title,
		origin: model.origin,
		before: model.before,
		after: model.after,
		verdict: model.verdict,
		html_source: after.html_source,
		operation: model.operation,
		summary: model.summary,
		pages: pages.map((p) => ({
			id: p.id, url: p.url, comparison: p.comparison, verdict_before: p.verdict_before, verdict_after: p.verdict_after,
			html: rows(p.html.rows), browser: rows(p.browser.rows),
			screenshots: p.shots.flatMap((s) => [s.before, s.after]).filter(Boolean).map((name) => `screenshots/${name}`),
		})),
		baseline_pages_not_rerun: model.baseline_pages_not_rerun,
	};
	writeJson(path.join(out, 'report.json'), compact);
	return { model, compact, html: path.join(out, 'report.html'), json: path.join(out, 'report.json') };
}

export function reportSummary(result) {
	const s = result.compact.summary;
	const sum = (key) => s.html[key] + s.browser[key];
	return [
		`WPMCP page verify: report "${result.compact.title}"`,
		`Before: ${result.compact.before ? result.compact.before.label : 'no baseline'}; after: ${result.compact.after.label}`,
		`Result now: ${result.compact.verdict.toUpperCase()}`,
		`Newly failing ${sum('newly_failing')}, resolved ${sum('resolved')}, still failing ${sum('still_failing')}, unknown or not compared ${sum('unknown') + sum('no_baseline') + sum('not_rerun') + sum('not_compared')}`,
		`HTML checks now: ${s.html.now_pass} pass, ${s.html.now_fail} fail, ${s.html.now_inconclusive} inconclusive (offline replay)`,
		`Browser checks now: ${s.browser.now_pass} pass, ${s.browser.now_fail} fail, ${s.browser.now_inconclusive} inconclusive`,
		`Report: ${result.html}`,
		`Compact JSON: ${result.json}`,
		'Screenshots are local files. Review them before sharing.',
	].join('\n') + '\n';
}
