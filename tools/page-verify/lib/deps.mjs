// Where Playwright and its Chromium live: a cache folder outside the plugin
// checkout, never inside it, so no node_modules folder and no browser can
// end up in a plugin ZIP or on a web server.

import { createHash } from 'node:crypto';
import { createRequire } from 'node:module';
import { spawnSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { SetupError, UsageError } from './text.mjs';

const TOOL_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PLUGIN_ROOT = path.resolve(TOOL_DIR, '..', '..');

function inside(child, parent) {
	const rel = path.relative(parent, child);
	return '' === rel || (!rel.startsWith('..') && !path.isAbsolute(rel));
}

export function cacheHome() {
	const home = path.resolve(process.env.WPMCP_VERIFY_HOME || path.join(homedir(), '.cache', 'wpmcp-page-verify'));
	if (inside(home, PLUGIN_ROOT)) throw new UsageError('WPMCP_VERIFY_HOME must be outside the plugin checkout');
	return home;
}

export function depsDir() {
	if (process.env.WPMCP_VERIFY_DEPS) {
		const dir = path.resolve(process.env.WPMCP_VERIFY_DEPS);
		if (inside(dir, PLUGIN_ROOT)) throw new UsageError('WPMCP_VERIFY_DEPS must be outside the plugin checkout');
		return dir;
	}
	const hash = createHash('sha256').update(readFileSync(path.join(TOOL_DIR, 'package-lock.json'))).digest('hex').slice(0, 12);
	return path.join(cacheHome(), `deps-${hash}`);
}

function browsersPath() {
	if (!process.env.PLAYWRIGHT_BROWSERS_PATH) process.env.PLAYWRIGHT_BROWSERS_PATH = path.join(cacheHome(), 'ms-playwright');
	return process.env.PLAYWRIGHT_BROWSERS_PATH;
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
