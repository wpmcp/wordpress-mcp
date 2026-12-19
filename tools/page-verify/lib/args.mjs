// A small argument parser: --name value, --flag, repeated options.

import { UsageError, clean } from './text.mjs';

/**
 * @param {string[]} argv
 * @param {Record<string, 'value'|'flag'|'list'>} spec
 */
export function parseArgs(argv, spec) {
	const out = {};
	for (const [name, kind] of Object.entries(spec)) {
		if ('list' === kind) out[name] = [];
		if ('flag' === kind) out[name] = false;
	}
	for (let i = 0; i < argv.length; i++) {
		const arg = argv[i];
		if (!arg.startsWith('--')) throw new UsageError(`unexpected argument "${clean(arg, 60)}"`);
		const name = arg.slice(2);
		const kind = spec[name];
		if (undefined === kind) throw new UsageError(`unknown option --${clean(name, 40)}`);
		if ('flag' === kind) {
			out[name] = true;
			continue;
		}
		const value = argv[++i];
		if (undefined === value) throw new UsageError(`--${name} needs a value`);
		if ('list' === kind) out[name].push(value);
		else if (undefined !== out[name]) throw new UsageError(`--${name} was given twice`);
		else out[name] = value;
	}
	return out;
}

export function need(options, name) {
	if (undefined === options[name] || '' === options[name]) throw new UsageError(`--${name} is required`);
	return options[name];
}
