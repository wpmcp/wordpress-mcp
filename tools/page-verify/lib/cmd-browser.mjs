// `browser`: follow one screenshot recipe against a local fixture origin.

import path from 'node:path';
import { need } from './args.mjs';
import { loadPlaywright } from './deps.mjs';
import { ensureDir, readText, writeAtomic, writeJson } from './files.mjs';
import { parseOrigin, pinLocalNames, resolvePageUrl } from './origin.mjs';
import { parseRecipe, validateViewports } from './recipe.mjs';
import { parseTargets } from './targets.mjs';
import { runBrowserCheck, stableView } from './browser-check.mjs';
import { browserSummary } from './summary.mjs';
import { UsageError, clampInt, parseJson } from './text.mjs';
import { DEFAULT_VIEWPORT_HEIGHT, DEFAULT_VIEWPORTS, EXIT, MAX_EXTRA_ORIGINS, MAX_JSON_BYTES, MAX_VIEWPORT_HEIGHT, MIN_VIEWPORT_HEIGHT, TIMEOUTS } from './limits.mjs';

export const BROWSER_ARGS = {
	recipe: 'value', url: 'value', viewports: 'value', origin: 'value', 'allow-origin': 'list', 'rebase-url': 'flag',
	target: 'list', heading: 'list', cta: 'list', targets: 'value',
	height: 'value', 'nav-timeout': 'value', 'settle-timeout': 'value', 'target-timeout': 'value', 'page-timeout': 'value',
	'overflow-tolerance': 'value', out: 'value', 'no-screenshots': 'flag', repeat: 'value', json: 'flag',
};

export function timeoutsFrom(options) {
	return {
		navigation: clampInt(options['nav-timeout'], TIMEOUTS.navigation, '--nav-timeout'),
		settle: clampInt(options['settle-timeout'], TIMEOUTS.settle, '--settle-timeout'),
		target: clampInt(options['target-timeout'], TIMEOUTS.target, '--target-timeout'),
		page: clampInt(options['page-timeout'], TIMEOUTS.page, '--page-timeout'),
	};
}

function targetSpecs(options) {
	const specs = [];
	if (undefined !== options.targets) {
		const list = parseJson(readText(options.targets, 'targets file'), 'targets file', MAX_JSON_BYTES);
		if (!Array.isArray(list)) throw new UsageError('targets file: expected a JSON list');
		specs.push(...list);
	}
	for (const id of options.target) specs.push({ kind: 'elementor', id });
	for (const heading of options.heading) {
		const match = /^([1-6]):(.+)$/s.exec(heading);
		if (!match) throw new UsageError('--heading: expected <level>:<text>, for example 1:Winter sale');
		specs.push({ kind: 'heading', level: Number(match[1]), text: match[2] });
	}
	for (const name of options.cta) specs.push({ kind: 'cta', name });
	return specs;
}

/** Everything the browser check needs, validated, before any browser starts. */
export function planBrowserCheck(options) {
	const origin = parseOrigin(need(options, 'origin'), '--origin');
	if (options['allow-origin'].length > MAX_EXTRA_ORIGINS) throw new UsageError(`--allow-origin: at most ${MAX_EXTRA_ORIGINS}`);
	const origins = [...new Set([origin, ...options['allow-origin'].map((o) => parseOrigin(o, '--allow-origin'))])];

	let recipe = null;
	let url;
	let viewports;
	if (undefined !== options.recipe) {
		if (undefined !== options.url) throw new UsageError('give --recipe or --url, not both');
		recipe = parseRecipe(readText(options.recipe, 'recipe'));
		url = resolvePageUrl(recipe.url, origin, { rebase: options['rebase-url'] });
		viewports = recipe.viewports;
	} else {
		url = resolvePageUrl(need(options, 'url'), origin, { rebase: options['rebase-url'] });
		viewports = DEFAULT_VIEWPORTS;
	}
	if (undefined !== options.viewports) {
		if (!/^\d{3,4}(,\d{3,4})*$/.test(options.viewports)) throw new UsageError('--viewports: expected widths such as 360,768,1440');
		viewports = validateViewports(options.viewports.split(',').map(Number), '--viewports');
	}
	return {
		url,
		origins,
		viewports,
		targets: parseTargets(targetSpecs(options), recipe ? recipe.ids : null, recipe ? recipe.elements : {}),
		height: clampInt(options.height, { min: MIN_VIEWPORT_HEIGHT, max: MAX_VIEWPORT_HEIGHT, default: DEFAULT_VIEWPORT_HEIGHT }, '--height'),
		timeouts: timeoutsFrom(options),
		overflowTolerance: clampInt(options['overflow-tolerance'], { min: 0, max: 16, default: 0 }, '--overflow-tolerance'),
		recipe: recipe ? { viewports: recipe.viewports, element_ids: recipe.ids.length, ignored_ids: recipe.ignored_ids, selector_mismatches: recipe.selector_mismatches } : null,
	};
}

/** Run the check `runs` times; a result that changes between runs is inconclusive. */
export async function repeatBrowserCheck(plan, playwright, outDir, runs) {
	let result = null;
	let stable = true;
	const hostRules = await pinLocalNames(plan.origins);
	for (let i = 0; i < runs; i++) {
		const next = await runBrowserCheck({ ...plan, playwright, outDir, hostRules });
		if (null !== result && JSON.stringify(stableView(result)) !== JSON.stringify(stableView(next))) stable = false;
		result = next;
	}
	if (runs > 1) {
		result.repeat = { runs, stable };
		if (!stable) result.verdict = 'inconclusive';
	}
	return result;
}

export function exitFor(verdict) {
	return 'pass' === verdict ? EXIT.pass : 'fail' === verdict ? EXIT.fail : EXIT.inconclusive;
}

export async function browserCommand(options, io) {
	const plan = planBrowserCheck(options);
	const runs = clampInt(options.repeat, { min: 1, max: 3, default: 1 }, '--repeat');
	await pinLocalNames(plan.origins);
	const out = ensureDir(need(options, 'out'));
	const playwright = loadPlaywright();
	const result = await repeatBrowserCheck(plan, playwright, options['no-screenshots'] ? null : out, runs);
	writeJson(path.join(out, 'browser-check.json'), result);
	const summary = browserSummary(result);
	writeAtomic(path.join(out, 'summary.txt'), summary);
	io.out(options.json ? JSON.stringify(result) + '\n' : summary + `Result: ${path.join(out, 'browser-check.json')}\n`);
	return exitFor(result.verdict);
}
