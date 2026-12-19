// Text handling for anything that came from a page, a recipe or a saved
// result. All of it is untrusted: control characters go, length is bounded.

export class UsageError extends Error {
	constructor(message) {
		super(message);
		this.name = 'UsageError';
	}
}

export class SetupError extends Error {
	constructor(message) {
		super(message);
		this.name = 'SetupError';
	}
}

/** A printable, bounded string. Anything that is not a string becomes ''. */
export function clean(value, max = 200) {
	if (typeof value !== 'string') return '';
	// Control characters, bidi overrides and line or paragraph separators.
	const stripped = value.replace(/[\u0000-\u001f\u007f-\u009f\u200e\u200f\u202a-\u202e\u2028\u2029\u2066-\u2069]/g, ' ');
	const collapsed = stripped.replace(/\s+/g, ' ').trim();
	const chars = Array.from(collapsed);
	return chars.length > max ? chars.slice(0, Math.max(0, max - 3)).join('') + '...' : collapsed;
}

export function isPlainObject(value) {
	return null !== value && 'object' === typeof value && !Array.isArray(value);
}

export function isInt(value, min, max) {
	return Number.isInteger(value) && value >= min && value <= max;
}

/** Parse JSON text with a size bound. */
export function parseJson(text, what, maxBytes) {
	if (typeof text !== 'string') throw new UsageError(`${what}: not text`);
	if (Buffer.byteLength(text, 'utf8') > maxBytes) throw new UsageError(`${what}: larger than ${maxBytes} bytes`);
	try {
		return JSON.parse(text);
	} catch {
		throw new UsageError(`${what}: not valid JSON`);
	}
}

/** JSON with sorted keys, for identity keys. */
export function canonical(value) {
	if (Array.isArray(value)) return '[' + value.map(canonical).join(',') + ']';
	if (isPlainObject(value)) {
		return '{' + Object.keys(value).sort().map((k) => JSON.stringify(k) + ':' + canonical(value[k])).join(',') + '}';
	}
	return JSON.stringify(value ?? null);
}

export function clampInt(value, { min, max, default: fallback }, what) {
	if (undefined === value || null === value) return fallback;
	const n = 'string' === typeof value && /^\d{1,9}$/.test(value) ? Number(value) : value;
	if (!isInt(n, min, max)) throw new UsageError(`${what}: expected an integer from ${min} to ${max}`);
	return n;
}
