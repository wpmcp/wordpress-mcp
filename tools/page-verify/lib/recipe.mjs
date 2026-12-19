// The screenshot recipe that get-rendered-html attaches to render_map
// (src/Tools/Context/Elementor_Render_Map.php, recipe()):
//
//   {"url": "...", "viewports": [360, 768, 1440], "selectors": {"<id>": "[data-id=\"<id>\"]"}}
//
// Only the element ids and the numbers are used. The selector strings in
// the recipe are never run: each selector is built here from a validated id.

import { UsageError, isPlainObject, isInt, parseJson } from './text.mjs';
import { MAX_JSON_BYTES, MAX_RECIPE_IDS, MAX_URL_LENGTH, MAX_VIEWPORTS, MIN_VIEWPORT_WIDTH, MAX_VIEWPORT_WIDTH } from './limits.mjs';

const ID = /^[A-Za-z0-9_-]{1,64}$/;

export function isElementId(id) {
	return typeof id === 'string' && ID.test(id);
}

/** The selector for one Elementor element id. The id must be valid. */
export function buildSelector(id) {
	if (!isElementId(id)) throw new UsageError('element id: only letters, digits, underscore and hyphen, at most 64');
	return `[data-id="${id}"]`;
}

/** The recipe inside a saved tool answer, a render_map, or on its own. */
function findRecipe(doc) {
	let node = doc;
	for (const key of ['result', 'structuredContent']) {
		if (isPlainObject(node) && isPlainObject(node[key])) node = node[key];
	}
	if (isPlainObject(node) && isPlainObject(node.render_map)) node = node.render_map;
	if (isPlainObject(node) && isPlainObject(node.screenshot)) node = node.screenshot;
	return node;
}

export function validateViewports(list, what = 'viewports') {
	if (!Array.isArray(list) || 0 === list.length || list.length > MAX_VIEWPORTS) throw new UsageError(`${what}: expected 1 to ${MAX_VIEWPORTS} widths`);
	for (const width of list) {
		if (!isInt(width, MIN_VIEWPORT_WIDTH, MAX_VIEWPORT_WIDTH)) throw new UsageError(`${what}: each width is an integer from ${MIN_VIEWPORT_WIDTH} to ${MAX_VIEWPORT_WIDTH}`);
	}
	if (new Set(list).size !== list.length) throw new UsageError(`${what}: a width is listed twice`);
	return [...list];
}

/**
 * @returns {{url:string, viewports:number[], ids:string[], ignored_ids:number, selector_mismatches:number}}
 */
export function parseRecipe(text) {
	const recipe = findRecipe(parseJson(text, 'recipe', MAX_JSON_BYTES));
	if (!isPlainObject(recipe)) throw new UsageError('recipe: no screenshot recipe found (expected render_map.screenshot from get-rendered-html)');
	if (typeof recipe.url !== 'string' || '' === recipe.url || recipe.url.length > MAX_URL_LENGTH) throw new UsageError('recipe: url is missing or too long');
	const viewports = validateViewports(recipe.viewports, 'recipe viewports');
	if (!isPlainObject(recipe.selectors)) throw new UsageError('recipe: selectors must be an object keyed by element id');
	const keys = Object.keys(recipe.selectors);
	if (keys.length > MAX_RECIPE_IDS) throw new UsageError(`recipe: more than ${MAX_RECIPE_IDS} selectors`);

	const ids = [];
	let ignored = 0;
	let mismatches = 0;
	for (const id of keys) {
		if (!isElementId(id)) {
			ignored++;
			continue;
		}
		ids.push(id);
		if (recipe.selectors[id] !== buildSelector(id)) mismatches++;
	}
	return { url: recipe.url, viewports, ids, ignored_ids: ignored, selector_mismatches: mismatches };
}
