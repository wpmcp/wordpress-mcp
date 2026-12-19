// The site manifest: which local pages to verify, with which checks and
// browser targets. Versioned, strict (unknown fields are refused) and fully
// validated, files included, before any page is loaded.
//
// {
//   "schema": "wpmcp.verify-manifest/1",
//   "name": "My site",
//   "origin": "http://127.0.0.1:8881",
//   "html_source": "offline_replay",
//   "viewport_height": 800,
//   "timeouts": {"page_ms": 60000, "navigation_ms": 15000, "settle_ms": 3000, "target_ms": 5000},
//   "pages": [
//     {"id": "home", "path": "/", "checks": [...], "html_answer": "saved/home.answer.json",
//      "recipe": "saved/home.recipe.json", "targets": [...], "viewports": [360, 768, 1440]}
//   ]
// }

import path from 'node:path';
import { containedFile, readText } from './files.mjs';
import { parseDefinitions } from './html-checks.mjs';
import { unwrapAnswer } from './mcp-answer.mjs';
import { parseOrigin, resolvePath } from './origin.mjs';
import { parseRecipe, validateViewports } from './recipe.mjs';
import { PAGE_ID } from './run-file.mjs';
import { parseTargets } from './targets.mjs';
import { UsageError, clampInt, clean, isInt, isPlainObject, parseJson } from './text.mjs';
import { cleanUrl, pagePath } from './url-clean.mjs';
import { DEFAULT_VIEWPORT_HEIGHT, DEFAULT_VIEWPORTS, MAX_JSON_BYTES, MAX_LABEL, MAX_PAGES, MAX_VIEWPORT_HEIGHT, MIN_VIEWPORT_HEIGHT, SCHEMA_MANIFEST, TIMEOUTS } from './limits.mjs';

function only(object, allowed, what) {
	for (const key of Object.keys(object)) {
		if (!allowed.includes(key)) throw new UsageError(`${what}: unknown field "${clean(key, 40)}"`);
	}
}

function fileJson(baseDir, relative, what) {
	const file = containedFile(baseDir, relative);
	if (null === file) throw new UsageError(`${what}: expected a file inside the manifest folder, given as a relative path`);
	return { file, text: readText(file, what) };
}

function onePage(raw, index, origin, baseDir) {
	const what = `manifest page ${index}`;
	if (!isPlainObject(raw)) throw new UsageError(`${what}: expected an object`);
	only(raw, ['id', 'path', 'checks', 'html_answer', 'recipe', 'targets', 'viewports', 'browser'], what);
	if (typeof raw.id !== 'string' || !PAGE_ID.test(raw.id)) throw new UsageError(`${what}: id must be lowercase letters, digits, underscore or hyphen, at most 40`);
	const url = resolvePath(raw.path, origin, `${what} path`);
	const page = { id: raw.id, url, html: null, browser: null };

	if (undefined !== raw.checks) {
		const definitions = parseDefinitions(raw.checks, `${what} checks`);
		if (0 === definitions.length) throw new UsageError(`${what} checks: leave checks out instead of giving an empty list`);
		let answer = null;
		if (undefined !== raw.html_answer) {
			answer = unwrapAnswer(parseJson(fileJson(baseDir, raw.html_answer, `${what} html_answer`).text, `${what} html_answer`, MAX_JSON_BYTES), `${what} html_answer`);
			const named = isPlainObject(answer) ? cleanUrl(answer.final_url) : '';
			if ('' !== named && pagePath(named) !== pagePath(url)) throw new UsageError(`${what} html_answer: it is for ${clean(pagePath(named), 120)}, not for this page`);
		}
		// The raw definitions go into the run file; they were just validated.
		page.html = { definitions: raw.checks, answer };
	} else if (undefined !== raw.html_answer) {
		throw new UsageError(`${what}: html_answer needs checks, the definitions that were sent with it`);
	}

	if (undefined !== raw.browser && 'boolean' !== typeof raw.browser) throw new UsageError(`${what}: browser is true or false`);
	if (false !== raw.browser) {
		let recipe = null;
		if (undefined !== raw.recipe) {
			recipe = parseRecipe(fileJson(baseDir, raw.recipe, `${what} recipe`).text);
			let recipePath = '';
			try {
				recipePath = new URL(recipe.url).pathname;
			} catch {
				throw new UsageError(`${what} recipe: url is not absolute`);
			}
			if (recipePath !== new URL(url).pathname) throw new UsageError(`${what} recipe: it is for ${clean(recipePath, 120)}, not for this page`);
		}
		const viewports = undefined !== raw.viewports ? validateViewports(raw.viewports, `${what} viewports`) : recipe ? recipe.viewports : DEFAULT_VIEWPORTS;
		page.browser = {
			viewports,
			targets: parseTargets(raw.targets ?? [], recipe ? recipe.ids : null, recipe ? recipe.elements : {}),
			recipe: recipe ? { viewports: recipe.viewports, element_ids: recipe.ids.length, ignored_ids: recipe.ignored_ids, selector_mismatches: recipe.selector_mismatches } : null,
		};
	} else if (undefined !== raw.recipe || undefined !== raw.targets || undefined !== raw.viewports) {
		throw new UsageError(`${what}: recipe, targets and viewports need the browser check`);
	}
	if (null === page.html && null === page.browser) throw new UsageError(`${what}: nothing to verify (no checks and no browser check)`);
	return page;
}

/**
 * @param {string} file the manifest path
 * @param {{origin?: string}} override a fixture origin chosen on the command line
 */
export function loadManifest(file, override = {}) {
	const baseDir = path.dirname(path.resolve(file));
	const raw = parseJson(readText(file, 'manifest'), 'manifest', MAX_JSON_BYTES);
	if (!isPlainObject(raw)) throw new UsageError('manifest: expected an object');
	if (SCHEMA_MANIFEST !== raw.schema) throw new UsageError(`manifest: schema must be "${SCHEMA_MANIFEST}"`);
	only(raw, ['schema', 'name', 'origin', 'html_source', 'viewport_height', 'timeouts', 'pages'], 'manifest');
	if (undefined !== raw.html_source && 'offline_replay' !== raw.html_source) {
		throw new UsageError('manifest: html_source can only be "offline_replay". This tool has no MCP client; HTML check answers are read from saved files.');
	}
	const origin = parseOrigin(override.origin ?? raw.origin, undefined !== override.origin ? '--origin' : 'manifest origin');
	const timeouts = raw.timeouts ?? {};
	if (!isPlainObject(timeouts)) throw new UsageError('manifest timeouts: expected an object');
	only(timeouts, ['page_ms', 'navigation_ms', 'settle_ms', 'target_ms'], 'manifest timeouts');
	const number = (value, bounds, what) => {
		if (undefined !== value && !isInt(value, bounds.min, bounds.max)) throw new UsageError(`${what}: expected an integer from ${bounds.min} to ${bounds.max}`);
		return clampInt(value, bounds, what);
	};
	if (!Array.isArray(raw.pages) || 0 === raw.pages.length || raw.pages.length > MAX_PAGES) throw new UsageError(`manifest: expected 1 to ${MAX_PAGES} pages`);
	const pages = raw.pages.map((page, index) => onePage(page, index, origin, baseDir));
	if (new Set(pages.map((p) => p.id)).size !== pages.length) throw new UsageError('manifest: a page id is used twice');
	if (new Set(pages.map((p) => p.url)).size !== pages.length) throw new UsageError('manifest: a page path is listed twice');
	if (undefined !== raw.name && typeof raw.name !== 'string') throw new UsageError('manifest: name must be text');
	return {
		name: clean(raw.name ?? 'site', MAX_LABEL) || 'site',
		origin,
		html_source: 'offline_replay',
		height: number(raw.viewport_height, { min: MIN_VIEWPORT_HEIGHT, max: MAX_VIEWPORT_HEIGHT, default: DEFAULT_VIEWPORT_HEIGHT }, 'manifest viewport_height'),
		timeouts: {
			page: number(timeouts.page_ms, TIMEOUTS.page, 'manifest timeouts page_ms'),
			navigation: number(timeouts.navigation_ms, TIMEOUTS.navigation, 'manifest timeouts navigation_ms'),
			settle: number(timeouts.settle_ms, TIMEOUTS.settle, 'manifest timeouts settle_ms'),
			target: number(timeouts.target_ms, TIMEOUTS.target, 'manifest timeouts target_ms'),
		},
		pages,
	};
}
