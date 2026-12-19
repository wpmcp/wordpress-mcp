// Screenshots move between folders only through here: the source name must
// be one this tool generates, the file must really sit inside the run's page
// folder, be a regular PNG and be small enough. The copy gets a new name and
// is written as a new file, never through a link.

import { openSync, readSync, closeSync, statSync } from 'node:fs';
import path from 'node:path';
import { containedFile, copyNew } from './files.mjs';
import { UsageError } from './text.mjs';
import { MAX_SCREENSHOT_BYTES } from './limits.mjs';

const NAME = /^screenshots\/((?:page|target-\d{1,2})-w\d{3,4}\.png)$/;
const PNG = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);

/** Why a screenshot is not there, in words for a report. */
export const SHOT_REASONS = {
	too_large: `larger than ${MAX_SCREENSHOT_BYTES / 1024 / 1024} MiB`,
	page_budget_spent: 'the screenshot budget of this page was spent',
	run_budget_spent: 'the screenshot budget of this run was spent',
	report_budget_spent: 'the screenshot budget of this report was spent',
	time_budget_spent: 'the page time budget was spent',
	capture_failed: 'the browser could not take it',
	not_found: 'the file is missing, not a PNG or outside the run folder',
	not_taken: 'not taken',
};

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
 * @param {string|(() => string)} destDir a real folder made with subdir(), or a function that makes it on first use
 * @param {string} prefix letters, digits and hyphens only; '' keeps the generated name
 * @param {{bytes_left: number}|null} [budget] bytes this copy may use; reduced by what it copies
 * @returns {{name: string|null, skipped: string}} the new file name inside destDir, or why there is none
 */
export function copyShot(sourceDir, relative, destDir, prefix, budget = null) {
	const match = NAME.exec(typeof relative === 'string' ? relative : '');
	if (!match || !/^[a-z0-9-]{0,60}$/.test(prefix)) return { name: null, skipped: 'not_found' };
	const source = containedFile(sourceDir, relative);
	if (null === source) return { name: null, skipped: 'not_found' };
	try {
		const size = statSync(source).size;
		if (size > MAX_SCREENSHOT_BYTES) return { name: null, skipped: 'too_large' };
		if (!isPng(source)) return { name: null, skipped: 'not_found' };
		if (null !== budget && size > budget.bytes_left) return { name: null, skipped: 'report_budget_spent' };
		const name = '' === prefix ? match[1] : `${prefix}-${match[1]}`;
		copyNew(source, path.join('function' === typeof destDir ? destDir() : destDir, name));
		if (null !== budget) budget.bytes_left -= size;
		return { name, skipped: '' };
	} catch (error) {
		// A destination folder that is a link is the caller's problem to report.
		if (error instanceof UsageError) throw error;
		return { name: null, skipped: 'not_found' };
	}
}
