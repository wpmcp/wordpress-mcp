// The browser check: load one page of a local fixture site at each recipe
// width in a fresh logged-out browser context, and report horizontal
// overflow and the state of each named target.

import { mkdirSync } from 'node:fs';
import path from 'node:path';
import { bypassRule } from './origin.mjs';
import { startDenyProxy } from './deny-proxy.mjs';
import { measureTarget, pageMetrics } from './measure.mjs';
import { clean, isInt } from './text.mjs';
import { cleanUrl } from './url-clean.mjs';
import { LIMITS_NOTE, MAX_DENIED_SAMPLE, MAX_FINDINGS, SCHEMA_BROWSER, TOOL_NAME, TOOL_VERSION } from './limits.mjs';

const FAIL = new Set(['missing', 'duplicate', 'hidden', 'offscreen', 'blocked']);
const TARGET_STATUSES = new Set(['ok', 'missing', 'duplicate', 'hidden', 'offscreen', 'blocked', 'timeout', 'skipped', 'inconclusive']);

/** pass, fail or inconclusive for one target status. */
export function targetVerdict(status) {
	if ('ok' === status) return 'pass';
	return FAIL.has(status) ? 'fail' : 'inconclusive';
}

export function worst(verdicts) {
	if (verdicts.includes('fail')) return 'fail';
	return verdicts.includes('inconclusive') ? 'inconclusive' : 'pass';
}

class Timeout extends Error {}

function within(promise, ms) {
	let timer;
	const limit = new Promise((_, reject) => {
		timer = setTimeout(() => reject(new Timeout('timeout')), Math.max(1, ms));
	});
	return Promise.race([promise, limit]).finally(() => clearTimeout(timer));
}

function num(value) {
	return Number.isFinite(value) ? Math.round(value) : null;
}

function safeBox(box) {
	if (null === box || 'object' !== typeof box) return null;
	const out = { x: num(box.x), y: num(box.y), width: num(box.width), height: num(box.height) };
	return Object.values(out).includes(null) ? null : out;
}

/** What the page said about a target, checked and bounded. The page is untrusted. */
function safeMeasurement(raw) {
	const data = null !== raw && 'object' === typeof raw ? raw : {};
	const status = TARGET_STATUSES.has(data.status) ? data.status : 'inconclusive';
	const out = {
		status,
		reason: /^[a-z_]{1,60}$/.test(data.reason ?? '') ? data.reason : (TARGET_STATUSES.has(data.status) ? '' : 'unreadable_measurement'),
		count: isInt(data.count, 0, 100000) ? data.count : null,
		box: safeBox(data.box),
		visible: 'boolean' === typeof data.visible ? data.visible : null,
		in_viewport: 'boolean' === typeof data.in_viewport ? data.in_viewport : null,
		center_obstructed: 'boolean' === typeof data.center_obstructed ? data.center_obstructed : null,
	};
	if (Array.isArray(data.boxes)) out.boxes = data.boxes.slice(0, 3).map(safeBox).filter(Boolean);
	if ('blocked' === status && null !== data.blocker && 'object' === typeof data.blocker) {
		out.blocker = {
			tag: clean(data.blocker.tag, 20).replace(/[^a-z0-9-]/g, ''),
			id: clean(data.blocker.id, 60),
			classes: clean(data.blocker.classes, 120),
			position: ['fixed', 'sticky'].includes(data.blocker.position) ? data.blocker.position : 'other',
			box: safeBox(data.blocker.box),
		};
	}
	return out;
}

function notMeasured(status, reason) {
	return { status, reason, count: null, box: null, visible: null, in_viewport: null, center_obstructed: null };
}

function approved(url, origins) {
	try {
		return origins.includes(new URL(url).origin);
	} catch {
		return false;
	}
}

async function shoot(page, outDir, name, ms) {
	if (null === outDir) return null;
	const relative = `screenshots/${name}`;
	try {
		await page.screenshot({ path: path.join(outDir, 'screenshots', name), type: 'png', fullPage: false, timeout: ms, animations: 'disabled', caret: 'hide' });
		return relative;
	} catch {
		return null;
	}
}

async function oneViewport(browser, proxy, options, width, deadline) {
	const { url, origins, targets, height, timeouts, outDir } = options;
	const started = Date.now();
	const left = () => deadline - Date.now();
	const view = {
		width,
		height,
		status: 'measured',
		verdict: 'inconclusive',
		http_status: null,
		final_url: '',
		redirected: false,
		assets_settled: null,
		overflow_px: null,
		document_width: null,
		screenshot: null,
		blocked_requests: { count: 0, sample: [] },
		popups_blocked: 0,
		timing: { navigation_ms: null, settle_ms: null, total_ms: 0 },
		targets: [],
	};
	const skipAll = (status, reason) => {
		view.targets = targets.map((t) => ({ index: t.index, ...notMeasured(status, reason), screenshot: null }));
	};
	if (left() <= 0) {
		view.status = 'skipped';
		skipAll('skipped', 'page_time_budget_spent');
		return view;
	}

	// A fresh context per width: no cookies, storage, credentials or cache
	// carried in or over; service workers and downloads off.
	const context = await browser.newContext({
		viewport: { width, height },
		deviceScaleFactor: 1,
		serviceWorkers: 'block',
		acceptDownloads: false,
		javaScriptEnabled: true,
		locale: 'en-US',
	});
	const routeDenied = [];
	let routeDeniedCount = 0;
	try {
		await context.route('**/*', (route) => {
			const address = route.request().url();
			if (/^(data|blob|about):/i.test(address) || approved(address, origins)) return route.continue();
			routeDeniedCount++;
			const shown = cleanUrl(address) || 'non-http address';
			if (routeDenied.length < MAX_DENIED_SAMPLE && !routeDenied.includes(shown)) routeDenied.push(shown);
			return route.abort('blockedbyclient');
		});
		const page = await context.newPage();
		context.on('page', (other) => {
			if (other !== page) {
				view.popups_blocked++;
				other.close().catch(() => {});
			}
		});
		page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));
		page.on('download', (download) => download.cancel().catch(() => {}));

		let response = null;
		const navStarted = Date.now();
		try {
			response = await page.goto(url, { waitUntil: 'load', timeout: Math.max(1, Math.min(timeouts.navigation, left())) });
		} catch (error) {
			view.timing.navigation_ms = Date.now() - navStarted;
			const timedOut = /Timeout/i.test(error?.name ?? '') || /Timeout \d+ms exceeded/.test(error?.message ?? '');
			if (timedOut) {
				view.status = 'timeout';
				skipAll('timeout', 'page_did_not_load_in_time');
			} else if (!approved(page.url(), origins) && 'about:blank' !== page.url()) {
				view.status = 'navigation_denied';
				skipAll('skipped', 'navigation_denied');
			} else {
				view.status = routeDeniedCount > 0 || proxy.peek() > 0 ? 'navigation_denied' : 'error';
				skipAll('skipped', 'navigation_denied' === view.status ? 'navigation_denied' : 'page_did_not_load');
			}
			return view;
		}
		view.timing.navigation_ms = Date.now() - navStarted;
		view.final_url = cleanUrl(page.url());
		view.redirected = cleanUrl(page.url()) !== cleanUrl(url);
		view.http_status = response ? response.status() : null;
		if (!approved(page.url(), origins)) {
			view.status = 'navigation_denied';
			view.http_status = null;
			skipAll('skipped', 'navigation_denied');
			return view;
		}
		if (null === view.http_status || view.http_status < 200 || view.http_status > 299) {
			view.status = 'http_error';
			skipAll('skipped', 'page_answered_with_an_error_status');
			return view;
		}
		// The address answered with a redirect (or the page moved itself), so
		// what loaded is another page. Measuring it would report on the wrong
		// page; get-rendered-html calls this inconclusive too ("redirected").
		if (view.redirected) {
			view.status = 'redirected';
			skipAll('skipped', 'page_redirected');
			return view;
		}

		// Bounded wait for late assets and fonts; not settling is recorded, not fatal.
		const settleStarted = Date.now();
		const settle = Math.min(timeouts.settle, Math.max(0, left()));
		view.assets_settled = settle > 0 && await page.waitForLoadState('networkidle', { timeout: settle }).then(() => true, () => false);
		await within(page.evaluate(() => document.fonts.ready.then(() => true)), Math.max(1, Math.min(1000, left()))).catch(() => {});
		view.timing.settle_ms = Date.now() - settleStarted;

		try {
			const metrics = await within(page.evaluate(pageMetrics), Math.max(1, Math.min(timeouts.target, left())));
			view.overflow_px = isInt(metrics?.overflow_px, 0, 1000000) ? metrics.overflow_px : null;
			view.document_width = isInt(metrics?.document_width, 0, 1000000) ? metrics.document_width : null;
		} catch {
			view.overflow_px = null;
		}
		view.screenshot = await shoot(page, outDir, `page-w${width}.png`, timeouts.target);

		for (const target of targets) {
			if (left() <= 0) {
				view.targets.push({ index: target.index, ...notMeasured('skipped', 'page_time_budget_spent'), screenshot: null });
				continue;
			}
			const { index, key, label, widget, hidden_on, ...spec } = target;
			let measured;
			try {
				measured = safeMeasurement(await within(page.evaluate(measureTarget, spec), Math.min(timeouts.target, left())));
			} catch (error) {
				measured = error instanceof Timeout ? notMeasured('timeout', 'measurement_did_not_finish') : notMeasured('inconclusive', 'measurement_failed');
			}
			const screenshot = 1 === measured.count ? await shoot(page, outDir, `target-${index}-w${width}.png`, timeouts.target) : null;
			view.targets.push({ index, ...measured, screenshot });
		}
		return view;
	} finally {
		await within(context.close(), 5000).catch(() => {});
		const refused = proxy.take();
		view.blocked_requests = {
			count: routeDeniedCount + refused.count,
			sample: [...new Set([...routeDenied, ...refused.sample])].slice(0, MAX_DENIED_SAMPLE),
		};
		const verdicts = view.targets.map((t) => targetVerdict(t.status));
		if ('measured' !== view.status) verdicts.push('inconclusive');
		else verdicts.push(null === view.overflow_px ? 'inconclusive' : view.overflow_px > options.overflowTolerance ? 'fail' : 'pass');
		view.verdict = worst(verdicts);
		view.timing.total_ms = Date.now() - started;
	}
}

function findings(views, targets, tolerance) {
	const out = [];
	for (const view of views) {
		if ('measured' !== view.status) out.push({ width: view.width, target: null, label: 'page', status: view.status, verdict: 'inconclusive' });
		else if (null === view.overflow_px) out.push({ width: view.width, target: null, label: 'page', status: 'overflow_unknown', verdict: 'inconclusive' });
		else if (view.overflow_px > tolerance) out.push({ width: view.width, target: null, label: 'page', status: 'horizontal_overflow', verdict: 'fail', overflow_px: view.overflow_px });
		for (const t of view.targets) {
			if ('ok' === t.status) continue;
			const hiddenOn = 'hidden' === t.status && targets[t.index].hidden_on?.length ? { hidden_on: [...targets[t.index].hidden_on] } : {};
			out.push({ width: view.width, target: t.index, label: targets[t.index].label, status: t.status, verdict: targetVerdict(t.status), ...(t.reason ? { reason: t.reason } : {}), ...hiddenOn });
		}
	}
	return out.slice(0, MAX_FINDINGS);
}

/**
 * @param {object} options
 * @param {{chromium: object, version: string}} options.playwright
 * @param {string} options.url the page, already on an approved origin
 * @param {string[]} options.origins approved origins, the fixture origin first
 * @param {number[]} options.viewports widths
 * @param {object[]} options.targets from parseTargets
 * @param {number} options.height viewport height
 * @param {{navigation:number, settle:number, target:number, page:number}} options.timeouts
 * @param {string|null} options.outDir where screenshots go, null for none
 * @param {object} [options.recipe] recipe facts to record
 * @param {AbortSignal} [options.signal] closes the browser when aborted
 */
export async function runBrowserCheck(options) {
	const started = Date.now();
	const deadline = started + options.timeouts.page;
	const tolerance = options.overflowTolerance ?? 0;
	const run = { ...options, overflowTolerance: tolerance };
	if (null !== options.outDir) mkdirSync(path.join(options.outDir, 'screenshots'), { recursive: true });

	const deny = await startDenyProxy();
	const proxy = deny;
	let browser = null;
	const views = [];
	let version = '';
	try {
		browser = await options.playwright.chromium.launch({
			headless: true,
			// Everything but the approved origins goes to the refusing proxy,
			// loopback included (the first rule removes Chromium's own
			// loopback exemption). No new windows.
			proxy: { server: deny.url, bypass: ['<-loopback>', ...options.origins.map(bypassRule)].join(',') },
			args: ['--block-new-web-contents', '--disable-background-networking', '--no-first-run', '--disable-sync', '--disable-component-update'],
		});
		version = browser.version();
		// A caller's hard stop: closing the browser ends whatever is pending.
		options.signal?.addEventListener('abort', () => browser.close().catch(() => {}), { once: true });
		for (const width of options.viewports) {
			views.push(await oneViewport(browser, proxy, run, width, deadline));
		}
	} finally {
		if (null !== browser) await within(browser.close(), 10000).catch(() => {});
		await deny.close();
	}

	const list = findings(views, options.targets, tolerance);
	return {
		schema: SCHEMA_BROWSER,
		tool: { name: TOOL_NAME, version: TOOL_VERSION },
		started_at: new Date(started).toISOString(),
		duration_ms: Date.now() - started,
		verdict: worst(views.map((v) => v.verdict)),
		page: { url: cleanUrl(options.url), origin: options.origins[0] },
		approved_origins: [...options.origins],
		browser: { name: 'chromium', version: clean(version, 40), playwright: options.playwright.version },
		settings: {
			viewport_height: options.height,
			navigation_timeout_ms: options.timeouts.navigation,
			settle_timeout_ms: options.timeouts.settle,
			target_timeout_ms: options.timeouts.target,
			page_timeout_ms: options.timeouts.page,
			overflow_tolerance_px: tolerance,
			screenshots: null !== options.outDir,
			logged_in: false,
		},
		recipe: options.recipe ?? null,
		targets: options.targets.map(({ selector, ...rest }) => rest),
		viewports: views,
		findings: list,
		limits: LIMITS_NOTE,
	};
}

/** The parts of a result that must be the same on a second run. */
export function stableView(result) {
	return {
		verdict: result.verdict,
		viewports: result.viewports.map((v) => ({
			width: v.width,
			status: v.status,
			verdict: v.verdict,
			http_status: v.http_status,
			overflow_px: v.overflow_px,
			targets: v.targets.map((t) => ({ index: t.index, status: t.status, count: t.count, box: t.box, center_obstructed: t.center_obstructed })),
		})),
	};
}
