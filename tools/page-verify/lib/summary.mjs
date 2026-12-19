// Short human summaries. Everything printed went through clean() first.

import { clean } from './text.mjs';
import { LIMITS_NOTE } from './limits.mjs';

const WORD = { pass: 'PASS', fail: 'FAIL', inconclusive: 'INCONCLUSIVE', not_requested: 'not requested' };

function targetLine(target, spec) {
	let detail = target.status;
	if ('blocked' === target.status && target.blocker) {
		const name = [target.blocker.tag, target.blocker.id ? '#' + target.blocker.id : '', target.blocker.classes ? '.' + target.blocker.classes.split(' ')[0] : ''].join('');
		detail = `blocked at its center by ${clean(name, 80)} (position ${target.blocker.position})`;
	} else if ('duplicate' === target.status) {
		detail = `duplicate, found ${target.rendered_count ?? target.count}`;
	} else if (target.reason && 'ok' !== target.status) {
		detail = `${target.status} (${target.reason})`;
	}
	if ('hidden' === target.status && Array.isArray(spec?.hidden_on) && spec.hidden_on.length > 0) {
		detail += `; the render map says an Elementor setting hides it on: ${clean(spec.hidden_on.join(', '), 80)}`;
	}
	return `    ${clean(spec?.label ?? 'target ' + target.index, 80)}: ${detail}`;
}

export function browserSummary(result) {
	const lines = [
		'WPMCP page verify: browser check (local, logged out)',
		`Page: ${result.page.url}`,
		`Browser: ${result.browser.name} ${result.browser.version}, Playwright ${result.browser.playwright}, viewport height ${result.settings.viewport_height}`,
		`Verdict: ${WORD[result.verdict]}`,
	];
	if (result.repeat) lines.push(`Runs: ${result.repeat.runs}, ${result.repeat.stable ? 'same result each time' : 'results differed, so the verdict is inconclusive'}`);
	for (const view of result.viewports) {
		const overflow = null === view.overflow_px ? 'overflow not measured' : `horizontal overflow ${view.overflow_px} px`;
		const state = 'measured' === view.status ? overflow : `page ${view.status}`;
		lines.push(`  ${view.width} x ${view.height}: ${WORD[view.verdict]}, ${state}, ${view.timing.total_ms} ms`);
		if ('redirected' === view.status && 'page_navigated_after_load' === view.targets[0]?.reason) lines.push(`    the page moved itself to ${clean(view.final_url, 200) || 'another address'} after it loaded; nothing was measured`);
		else if ('redirected' === view.status) lines.push(`    the address redirected to ${clean(view.final_url, 200) || 'another address'}; nothing was measured. Give the final address to check that page`);
		for (const target of view.targets) lines.push(targetLine(target, result.targets[target.index]));
		const notes = [...new Set([view, ...view.targets].map((item) => item.screenshot_skipped).filter(Boolean))];
		if (notes.length > 0) lines.push(`    some screenshots were not written: ${notes.join(', ').replaceAll('_', ' ')} (see screenshot_skipped in the result)`);
		if (view.blocked_requests.count > 0) lines.push(`    ${view.blocked_requests.count} request(s) to origins that are not approved were refused; the layout may differ from the live page`);
	}
	if (0 === result.targets.length) lines.push('No targets were named, so only horizontal overflow was measured.');
	lines.push(`Note: ${LIMITS_NOTE}`);
	return lines.join('\n') + '\n';
}

export function siteSummary(run) {
	const lines = [
		`WPMCP page verify: site run "${clean(run.label, 80)}"`,
		`HTML checks: ${'offline_replay' === run.html_source ? 'OFFLINE REPLAY of saved get-rendered-html answers (this tool did not fetch them)' : clean(run.html_source, 40)}`,
		`Browser checks: live, against ${clean(run.origin, 120)}, logged out`,
		`Verdict: ${WORD[run.verdict]}${run.complete ? '' : ' (run incomplete)'}`,
	];
	const idWidth = Math.max(16, ...run.pages.map((page) => clean(page.id, 40).length));
	for (const page of run.pages) {
		const html = page.html ? `${page.html.verdict}${page.html.reason ? ' (' + page.html.reason + ')' : ''}` : 'not requested';
		const browser = page.browser ? `${page.browser.verdict}${page.browser_reason ? ' (' + page.browser_reason + ')' : ''}` : 'not requested';
		lines.push(`  ${clean(page.id, 40).padEnd(idWidth)} ${WORD[page.verdict].padEnd(12)} html: ${html}; browser: ${browser}; ${page.duration_ms} ms`);
		for (const finding of (page.browser?.findings ?? []).slice(0, 5)) {
			lines.push(`      ${finding.width} px, ${clean(finding.label, 80)}: ${finding.status}${finding.hidden_on ? ` (an Elementor setting hides it on: ${clean(finding.hidden_on.join(', '), 80)})` : ''}`);
		}
	}
	return lines.join('\n') + '\n';
}
