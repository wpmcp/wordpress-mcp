// Screenshots move between folders only through here: the source name must
// be one this tool generates, the file must really sit inside the run's page
// folder, be a regular PNG and be small enough. The copy gets a new name.

import { copyFileSync, mkdirSync, openSync, readSync, closeSync, statSync } from 'node:fs';
import path from 'node:path';
import { containedFile } from './files.mjs';
import { MAX_SCREENSHOT_BYTES } from './limits.mjs';

const NAME = /^screenshots\/((?:page|target-\d{1,2})-w\d{3,4}\.png)$/;
const PNG = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);

function isPng(file) {
	const head = Buffer.alloc(8);
	const fd = openSync(file, 'r');
	try {
		readSync(fd, head, 0, 8, 0);
	} finally {
		closeSync(fd);
	}
	return head.equals(PNG);
}

/**
 * @param {string} sourceDir the page folder of a run (holds screenshots/)
 * @param {string} relative screenshots/<generated name>.png
 * @param {string} destDir
 * @param {string} prefix letters, digits and hyphens only; '' keeps the generated name
 * @returns {string|null} the new file name inside destDir, or null when refused or missing
 */
export function copyShot(sourceDir, relative, destDir, prefix) {
	const match = NAME.exec(typeof relative === 'string' ? relative : '');
	if (!match || !/^[a-z0-9-]{0,60}$/.test(prefix)) return null;
	const source = containedFile(sourceDir, relative);
	if (null === source) return null;
	try {
		if (statSync(source).size > MAX_SCREENSHOT_BYTES || !isPng(source)) return null;
		mkdirSync(destDir, { recursive: true });
		const name = '' === prefix ? match[1] : `${prefix}-${match[1]}`;
		copyFileSync(source, path.join(destDir, name));
		return name;
	} catch {
		return null;
	}
}
