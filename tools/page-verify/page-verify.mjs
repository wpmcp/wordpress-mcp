#!/usr/bin/env node
// WPMCP page verify: an optional local developer tool. It runs on your own
// machine against a local site and is not part of the WordPress plugin.
// See README.md in this folder.

import { parseArgs } from './lib/args.mjs';
import { EXIT, TOOL_NAME, TOOL_VERSION } from './lib/limits.mjs';
import { SetupError, UsageError, clean } from './lib/text.mjs';

const USAGE = `${TOOL_NAME} ${TOOL_VERSION}: optional local page verification for WPMCP

  node tools/page-verify/page-verify.mjs <command> [options]

Commands
  setup     install Playwright and the Chromium headless shell into a cache folder outside the plugin
  browser   follow a get-rendered-html screenshot recipe in a local browser
  bundle    put a saved HTML check answer and a browser result into one run file
  report    write an offline before and after report from two run files
  site      run a manifest of up to ten local pages
  demo      run the shipped examples end to end
  prune     remove this tool's cache (Playwright, Chromium) and leftover demo folders; --stale keeps the current install

Exit status: 0 pass, 1 fail, 2 inconclusive or incomplete, 3 wrong input, 4 setup needed (browser, site, demo; see the README for each command).
Read tools/page-verify/README.md for every option.
`;

const io = { out: (text) => process.stdout.write(text), err: (text) => process.stderr.write(text) };

async function main(argv) {
	const [command, ...rest] = argv;
	switch (command) {
		case 'setup': {
			parseArgs(rest, {});
			const { setup } = await import('./lib/deps.mjs');
			const where = setup();
			io.out(`Ready. Playwright: ${where.deps}\nBrowsers: ${where.browsers}\n`);
			return EXIT.pass;
		}
		case 'browser': {
			const { BROWSER_ARGS, browserCommand } = await import('./lib/cmd-browser.mjs');
			return browserCommand(parseArgs(rest, BROWSER_ARGS), io);
		}
		case 'bundle': {
			const { BUNDLE_ARGS, bundleCommand } = await import('./lib/cmd-report.mjs');
			return bundleCommand(parseArgs(rest, BUNDLE_ARGS), io);
		}
		case 'report': {
			const { REPORT_ARGS, reportCommand } = await import('./lib/cmd-report.mjs');
			return reportCommand(parseArgs(rest, REPORT_ARGS), io);
		}
		case 'site': {
			const { SITE_ARGS, siteCommand } = await import('./lib/cmd-site.mjs');
			return siteCommand(parseArgs(rest, SITE_ARGS), io);
		}
		case 'prune': {
			const options = parseArgs(rest, { stale: 'flag' });
			const { prune } = await import('./lib/deps.mjs');
			const removed = prune({ stale: options.stale });
			io.out(0 === removed.length ? 'Nothing to remove.\n' : `Removed:\n${removed.map((item) => `  ${item}\n`).join('')}`);
			return EXIT.pass;
		}
		case 'demo': {
			const { DEMO_ARGS, demoCommand } = await import('./lib/cmd-demo.mjs');
			return demoCommand(parseArgs(rest, DEMO_ARGS), io);
		}
		case undefined:
		case 'help':
		case '--help':
			io.out(USAGE);
			return EXIT.pass;
		default:
			throw new UsageError(`unknown command "${clean(command, 40)}"`);
	}
}

main(process.argv.slice(2)).then(
	(status) => {
		process.exitCode = status;
	},
	(error) => {
		if (error instanceof UsageError) {
			io.err(`${TOOL_NAME}: ${error.message}\n`);
			process.exitCode = EXIT.usage;
		} else if (error instanceof SetupError) {
			io.err(`${TOOL_NAME}: ${error.message}\n`);
			process.exitCode = EXIT.setup;
		} else {
			io.err(`${TOOL_NAME}: unexpected error: ${clean(String(error?.stack ?? error), 600)}\n`);
			process.exitCode = EXIT.inconclusive;
		}
	},
);
