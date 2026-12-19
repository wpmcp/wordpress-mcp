// Local file reads and writes with bounds and containment.

import { constants, copyFileSync, lstatSync, mkdirSync, readFileSync, realpathSync, renameSync, unlinkSync, writeFileSync } from 'node:fs';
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

function linkError(dir) {
	return new UsageError(`${clean(String(dir), 200)} is a link or not a folder. The tool never writes through a link; give a real folder`);
}

/**
 * The output folder the user named: created when missing, refused when it
 * is a file. Returns its real path; everything the tool creates inside it
 * goes through subdir() and writeNew(), which never follow a link.
 */
export function ensureDir(dir) {
	try {
		mkdirSync(dir, { recursive: true });
		const real = realpathSync(dir);
		if (!lstatSync(real).isDirectory()) throw new Error('ENOTDIR');
		return real;
	} catch (error) {
		throw new UsageError(`cannot use the folder ${clean(String(dir), 200)}: ${clean(error?.code ?? error?.message ?? 'error', 40)}`);
	}
}

/**
 * A folder inside an output folder, one name at a time. A part that is a
 * link (planted in a folder that came from someone else) is refused, so no
 * write can leave the output folder.
 * @param {string} base a real folder (from ensureDir)
 * @param {...string} parts plain names
 */
export function subdir(base, ...parts) {
	let dir = base;
	for (const part of parts) {
		if ('' === part || '.' === part || '..' === part || part.includes('/') || part.includes('\\')) throw new UsageError(`not a plain folder name: ${clean(part, 60)}`);
		dir = path.join(dir, part);
		try {
			mkdirSync(dir);
		} catch (error) {
			if ('EEXIST' !== error?.code) throw new UsageError(`cannot create the folder ${clean(dir, 200)}: ${clean(error?.code ?? 'error', 40)}`);
		}
		const stat = lstatSync(dir);
		if (stat.isSymbolicLink() || !stat.isDirectory()) throw linkError(dir);
	}
	return dir;
}

/** Clear the way for a new file: a link or an old file at that name is removed, never followed. */
function clearName(file) {
	let stat;
	try {
		stat = lstatSync(file);
	} catch {
		return;
	}
	if (stat.isDirectory()) throw new UsageError(`${clean(file, 200)} is a folder`);
	unlinkSync(file);
}

/** Remove a file this tool wrote (a link is removed as a link). */
export function removeFile(file) {
	try {
		if (!lstatSync(file).isDirectory()) unlinkSync(file);
	} catch {
		// Already gone.
	}
}

/** Write a new file, never through a link: the name is cleared, then created exclusively. */
export function writeNew(file, data) {
	clearName(file);
	writeFileSync(file, data, { flag: 'wx' });
}

/** Copy into a new file, never through a link. */
export function copyNew(source, file) {
	clearName(file);
	copyFileSync(source, file, constants.COPYFILE_EXCL);
}

/** Write through a temporary file so a reader never sees half a file; the rename replaces a link, it does not follow it. */
export function writeAtomic(file, text) {
	const tmp = `${file}.tmp-${process.pid}`;
	writeNew(tmp, text);
	renameSync(tmp, file);
}

export function writeJson(file, value) {
	writeAtomic(file, JSON.stringify(value, null, 2) + '\n');
}
