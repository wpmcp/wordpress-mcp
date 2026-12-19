// The screenshot recipe that get-rendered-html attaches to render_map
// (src/Tools/Context/Elementor_Render_Map.php, recipe()):
//
//   {"url": "...", "viewports": [360, 768, 1440], "selectors": {"<id>": "[data-id=\"<id>\"]"}}
//
// Only the element ids and the numbers are used. The selector strings in
// the recipe are never run: each selector is built here from a validated id.

import { UsageError, isPlainObject, isInt, parseJson } from './text.mjs';
import { unwrapAnswer } from './mcp-answer.mjs';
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

const NO_RENDER_MAP = 'recipe: this saved answer has "render_map": null, so the page is not built with Elementor and has no screenshot recipe. Give the page address and name a heading or a CTA instead';
const NO_RECIPE = 'recipe: no screenshot recipe found (expected render_map.screenshot from get-rendered-html, called with render_map: true)';

/**
 * The recipe inside a saved tool answer, a render_map, or on its own, with
 * the render map's element list when the file has one.
 */
function findRecipe(doc) {
	let node = unwrapAnswer(doc, 'recipe');
	let elements = null;
	if (isPlainObject(node) && 'render_map' in node) {
		if (null === node.render_map) throw new UsageError(NO_RENDER_MAP);
		if (isPlainObject(node.render_map)) node = node.render_map;
	} else if (isPlainObject(node) && ('final_url' in node || 'checks' in node) && !('screenshot' in node) && !('selectors' in node)) {
		// A tool answer without a render map: a checks_only answer, or a call without render_map: true.
		throw new UsageError(NO_RECIPE);
	}
	if (isPlainObject(node) && isPlainObject(node.screenshot)) {
		if (Array.isArray(node.elements)) elements = node.elements;
		node = node.screenshot;
	}
	return { recipe: node, elements };
}

const WORD = /^[a-z0-9][a-z0-9_-]{0,39}$/;

/**
 * What the render map says about each element: its widget type and the
 * devices an Elementor setting hides it on. Used for labels and notes only.
 */
function elementFacts(elements, ids) {
	const facts = {};
	if (!Array.isArray(elements)) return facts;
	const known = new Set(ids);
	for (const element of elements.slice(0, MAX_RECIPE_IDS)) {
		if (!isPlainObject(element) || !known.has(element.id)) continue;
		const type = [element.widget_type, element.el_type].find((value) => typeof value === 'string' && WORD.test(value)) ?? '';
		const hidden = Array.isArray(element.hidden_on) ? element.hidden_on.filter((device) => typeof device === 'string' && WORD.test(device)).slice(0, 8) : [];
		facts[element.id] = { type, hidden_on: hidden };
	}
	return facts;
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
 * @returns {{url:string, viewports:number[], ids:string[], ignored_ids:number, selector_mismatches:number, elements:Object<string,{type:string, hidden_on:string[]}>}}
 */
export function parseRecipe(text) {
	const { recipe, elements } = findRecipe(parseJson(text, 'recipe', MAX_JSON_BYTES));
	if (!isPlainObject(recipe)) throw new UsageError(NO_RECIPE);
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
	return { url: recipe.url, viewports, ids, ignored_ids: ignored, selector_mismatches: mismatches, elements: elementFacts(elements, ids) };
}
