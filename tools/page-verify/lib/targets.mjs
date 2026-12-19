// What to look for on the page. Three narrow kinds, nothing free-form:
//
//   {"kind": "elementor", "id": "1a2b3c4"}             an element id from the recipe
//   {"kind": "heading", "level": 1, "text": "Winter sale"}  a heading with exactly this text
//   {"kind": "cta", "name": "Book a call", "href": "/contact/"}  a link or button with this name
//
// Each may carry a "label" for the report. No CSS, XPath or script is accepted.

import { UsageError, clean, isPlainObject, isInt, canonical } from './text.mjs';
import { MAX_LABEL, MAX_TARGETS, MAX_TARGET_TEXT, MAX_URL_LENGTH } from './limits.mjs';
import { buildSelector, isElementId } from './recipe.mjs';
import { cleanHref } from './url-clean.mjs';

function text(value, what, max = MAX_TARGET_TEXT) {
	if (typeof value !== 'string') throw new UsageError(`${what}: expected text`);
	const normal = value.replace(/\s+/g, ' ').trim();
	if ('' === normal || Array.from(normal).length > max) throw new UsageError(`${what}: expected 1 to ${max} characters`);
	if (/[\u0000-\u001f\u007f]/.test(normal)) throw new UsageError(`${what}: control characters are not accepted`);
	return normal;
}

function only(spec, allowed, what) {
	for (const key of Object.keys(spec)) {
		if (!allowed.includes(key)) throw new UsageError(`${what}: unknown field "${clean(key, 40)}"`);
	}
}

function one(spec, index, recipeIds, facts) {
	const what = `target ${index}`;
	if (!isPlainObject(spec)) throw new UsageError(`${what}: expected an object`);
	let target;
	switch (spec.kind) {
		case 'elementor': {
			only(spec, ['kind', 'id', 'label'], what);
			if (!isElementId(spec.id)) throw new UsageError(`${what}: id must be an Elementor element id (letters, digits, underscore, hyphen)`);
			if (null === recipeIds) throw new UsageError(`${what}: an elementor target needs a screenshot recipe`);
			if (!recipeIds.has(spec.id)) throw new UsageError(`${what}: id ${spec.id} is not in the recipe`);
			target = { kind: 'elementor', id: spec.id, selector: buildSelector(spec.id) };
			break;
		}
		case 'heading': {
			only(spec, ['kind', 'level', 'text', 'label'], what);
			if (!isInt(spec.level, 1, 6)) throw new UsageError(`${what}: level is 1 to 6`);
			target = { kind: 'heading', level: spec.level, text: text(spec.text, `${what} text`) };
			break;
		}
		case 'cta': {
			only(spec, ['kind', 'name', 'href', 'label'], what);
			target = { kind: 'cta', name: text(spec.name, `${what} name`) };
			if (undefined !== spec.href) {
				if (typeof spec.href !== 'string' || '' === spec.href || spec.href.length > MAX_URL_LENGTH || /[\u0000-\u001f]/.test(spec.href)) throw new UsageError(`${what}: href must be a short string`);
				target.href = spec.href;
			}
			break;
		}
		default:
			throw new UsageError(`${what}: kind must be elementor, heading or cta`);
	}
	// The key is stored in results: an href in it is cleaned (no credentials,
	// fragment or query values). The page is matched with the href as given.
	const { selector, ...identity } = target;
	if (undefined !== identity.href) identity.href = cleanHref(identity.href) || 'removed';
	const fact = 'elementor' === target.kind ? facts?.[target.id] : undefined;
	const fallback = 'elementor' === target.kind ? `${fact?.type || 'element'} ${target.id}` : 'heading' === target.kind ? `h${target.level} "${target.text}"` : `cta "${target.name}"`;
	const label = undefined === spec.label ? clean(fallback, MAX_LABEL) : clean(text(spec.label, `${what} label`, MAX_LABEL), MAX_LABEL);
	// What the render map says about the element is a note, not identity:
	// the key is the same with and without it.
	const notes = {};
	if (fact?.type) notes.widget = fact.type;
	if (fact?.hidden_on?.length) notes.hidden_on = [...fact.hidden_on];
	return { index, key: canonical(identity), label, ...target, ...notes };
}

/**
 * @param {unknown} specs
 * @param {string[]|null} recipeIds ids from the recipe, null when there is none
 * @param {Object<string,{type:string, hidden_on:string[]}>} [facts] the recipe's element facts
 */
export function parseTargets(specs, recipeIds, facts = {}) {
	if (!Array.isArray(specs)) throw new UsageError('targets: expected a list');
	if (specs.length > MAX_TARGETS) throw new UsageError(`targets: at most ${MAX_TARGETS}`);
	const ids = null === recipeIds ? null : new Set(recipeIds);
	const out = specs.map((spec, index) => one(spec, index, ids, facts));
	const seen = new Set();
	for (const target of out) {
		if (seen.has(target.key)) throw new UsageError(`target ${target.index}: the same target is listed twice`);
		seen.add(target.key);
	}
	return out;
}
