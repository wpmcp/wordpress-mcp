// Where Playwright and its Chromium live: a cache folder outside the plugin
// checkout, never inside it, so no node_modules folder and no browser can
// end up in a plugin ZIP or on a web server.

import { createHash } from 'node:crypto';
import { createRequire } from 'node:module';
import { spawnSync } from 'node:child_process';
import { copyFileSync, existsSync, lstatSync, mkdirSync, readFileSync, readdirSync, realpathSync, rmSync, rmdirSync, writeFileSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { SetupError, UsageError } from './text.mjs';

const TOOL_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PLUGIN_ROOT = path.resolve(TOOL_DIR, '..', '..');

export const DEMO_TMP_PREFIX = 'wpmcp-page-verify-demo-';

/** The real path of a folder that may not exist yet: its nearest existing parent, resolved, plus the rest. */
function realish(dir) {
	let head = path.resolve(dir);
	const rest = [];
	for (;;) {
		try {
			return path.join(realpathSync(head), ...rest);
		} catch {
			const parent = path.dirname(head);
			if (parent === head) return path.resolve(dir);
			rest.unshift(path.basename(head));
			head = parent;
		}
	}
}

function inside(child, parent) {
	const rel = path.relative(realish(parent), realish(child));
	return '' === rel || ('..' !== rel && !rel.startsWith('..' + path.sep) && !path.isAbsolute(rel));
}

/** A cache folder named by the environment, refused when it is (or links) inside the plugin checkout. */
function outsideCheckout(value, name) {
	const dir = path.resolve(value);
	if (inside(dir, PLUGIN_ROOT)) throw new UsageError(`${name} must be outside the plugin checkout (${PLUGIN_ROOT}), also through a link`);
	return dir;
}

export function cacheHome() {
	return outsideCheckout(process.env.WPMCP_VERIFY_HOME || path.join(homedir(), '.cache', 'wpmcp-page-verify'), 'WPMCP_VERIFY_HOME');
}

function lockHash() {
	return createHash('sha256').update(readFileSync(path.join(TOOL_DIR, 'package-lock.json'))).digest('hex').slice(0, 12);
}

export function depsDir() {
	if (process.env.WPMCP_VERIFY_DEPS) return outsideCheckout(process.env.WPMCP_VERIFY_DEPS, 'WPMCP_VERIFY_DEPS');
	return path.join(cacheHome(), `deps-${lockHash()}`);
}

export function browsersPath() {
	if (!process.env.PLAYWRIGHT_BROWSERS_PATH) process.env.PLAYWRIGHT_BROWSERS_PATH = path.join(cacheHome(), 'ms-playwright');
	return outsideCheckout(process.env.PLAYWRIGHT_BROWSERS_PATH, 'PLAYWRIGHT_BROWSERS_PATH');
}

/** True when a browser launch failed because the browser or its system libraries are not installed. */
export function isMissingBrowser(error) {
	const message = String(error?.message ?? '');
	return /Executable doesn't exist|Host system is missing dependencies|browserType\.launch: .*(?:ENOENT|spawn .* EACCES)|Please run the following command to download new browsers/i.test(message);
}

/** @returns {{chromium: import('playwright').BrowserType, version: string}} */
export function loadPlaywright() {
	const dir = depsDir();
	browsersPath();
	const require = createRequire(path.join(dir, 'package.json'));
	try {
		return { chromium: require('playwright').chromium, version: require('playwright/package.json').version };
	} catch {
		throw new SetupError(`Playwright is not installed in ${dir}. Run: node tools/page-verify/page-verify.mjs setup`);
	}
}

function run(command, args, options) {
	const result = spawnSync(command, args, { stdio: 'inherit', ...options });
	if (0 !== result.status) throw new SetupError(`${command} ${args.slice(0, 2).join(' ')} failed`);
}

function removeEntry(file) {
	const stat = lstatSync(file);
	// A link is removed as a link, never followed.
	rmSync(file, { recursive: stat.isDirectory() && !stat.isSymbolicLink(), force: true });
}

/**
 * Remove what this tool wrote to the cache and the temp folder. Only names
 * this tool creates are touched: deps-<hash>, ms-playwright inside the cache
 * folder and wpmcp-page-verify-demo-* in the temp folder. A WPMCP_VERIFY_DEPS
 * or PLAYWRIGHT_BROWSERS_PATH outside the cache folder is never touched.
 * @param {{stale?: boolean}} options stale: keep the install that matches the lock file
 * @returns {string[]} what was removed
 */
export function prune({ stale = false } = {}) {
	const removed = [];
	const home = cacheHome();
	const current = `deps-${lockHash()}`;
	let entries = [];
	try {
		entries = readdirSync(home);
	} catch {
		entries = [];
	}
	for (const name of entries) {
		const owned = /^deps-[0-9a-f]{12}$/.test(name) || 'ms-playwright' === name;
		if (!owned || (stale && (current === name || 'ms-playwright' === name))) continue;
		removeEntry(path.join(home, name));
		removed.push(path.join(home, name));
	}
	if (!stale) {
		try {
			rmdirSync(home);
		} catch {
			// Not empty (something that is not ours) or not there: leave it.
		}
	}
	const temp = tmpdir();
	let temps = [];
	try {
		temps = readdirSync(temp);
	} catch {
		temps = [];
	}
	for (const name of temps) {
		if (!name.startsWith(DEMO_TMP_PREFIX)) continue;
		removeEntry(path.join(temp, name));
		removed.push(path.join(temp, name));
	}
	return removed;
}

/** Install Playwright from the lock file and the Chromium headless shell. Needs the network once. */
export function setup(log = console.error) {
	const dir = depsDir();
	const browsers = browsersPath();
	if (!existsSync(path.join(dir, '.ready'))) {
		mkdirSync(dir, { recursive: true });
		for (const file of ['package.json', 'package-lock.json']) copyFileSync(path.join(TOOL_DIR, file), path.join(dir, file));
		log(`Installing Playwright from the lock file into ${dir}`);
		run('npm', ['ci', '--prefix', dir, '--ignore-scripts', '--no-audit', '--no-fund', '--loglevel=error'], {});
		writeFileSync(path.join(dir, '.ready'), '');
	}
	log(`Making sure the Chromium headless shell is in ${browsers}`);
	run(process.execPath, [path.join(dir, 'node_modules', 'playwright', 'cli.js'), 'install', '--only-shell', 'chromium'], { env: { ...process.env, PLAYWRIGHT_BROWSERS_PATH: browsers } });
	return { deps: realpathSync(dir), browsers };
}
