// Local file reads and writes with bounds and containment.

import { lstatSync, mkdirSync, readFileSync, realpathSync, renameSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { UsageError, clean } from './text.mjs';
import { MAX_JSON_BYTES } from './limits.mjs';

export function readText(file, what, maxBytes = MAX_JSON_BYTES) {
	let stat;
	try {
		stat = lstatSync(file);
	} catch {
		throw new UsageError(`${what}: cannot read ${clean(String(file), 200)}`);
	}
	if (!stat.isFile()) throw new UsageError(`${what}: not a regular file`);
	if (stat.size > maxBytes) throw new UsageError(`${what}: larger than ${maxBytes} bytes`);
	return readFileSync(file, 'utf8');
}

/** True when child is parent or inside it, after resolving both. */
export function isInside(child, parent) {
	const rel = path.relative(parent, child);
	return '' === rel || (!rel.startsWith('..' + path.sep) && '..' !== rel && !path.isAbsolute(rel));
}

/**
 * A file named by untrusted input, relative to a base folder. Absolute
 * paths, parent steps, backslashes and links that leave the base are refused.
 * @returns {string|null} the real path, or null
 */
export function containedFile(base, relative) {
	if (typeof relative !== 'string' || '' === relative || relative.length > 300) return null;
	if (path.isAbsolute(relative) || /^[A-Za-z]:/.test(relative) || relative.includes('\\') || relative.includes('\0')) return null;
	const parts = relative.split('/');
	if (parts.some((p) => '' === p || '.' === p || '..' === p)) return null;
	try {
		const realBase = realpathSync(base);
		const candidate = path.join(realBase, ...parts);
		if (!lstatSync(candidate).isFile()) return null;
		const real = realpathSync(candidate);
		return isInside(real, realBase) ? real : null;
	} catch {
		return null;
	}
}

export function ensureDir(dir) {
	mkdirSync(dir, { recursive: true });
	return realpathSync(dir);
}

/** Write through a temporary file so a reader never sees half a file. */
export function writeAtomic(file, text) {
	const tmp = `${file}.tmp-${process.pid}`;
	writeFileSync(tmp, text);
	renameSync(tmp, file);
}

export function writeJson(file, value) {
	writeAtomic(file, JSON.stringify(value, null, 2) + '\n');
}
