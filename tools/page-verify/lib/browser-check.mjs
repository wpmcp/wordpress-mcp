// The browser check: load one page of a local fixture site at each recipe
// width in a fresh logged-out browser context, and report horizontal
// overflow and the state of each named target.

import path from 'node:path';
import { pinLocalNames, bypassRule } from './origin.mjs';
import { startDenyProxy } from './deny-proxy.mjs';
import { isMissingBrowser } from './deps.mjs';
import { measureTarget, pageMetrics } from './measure.mjs';
import { removeFile, subdir, writeNew } from './files.mjs';
import { SetupError, clean, isInt } from './text.mjs';
import { cleanHref, cleanUrl, pagePath } from './url-clean.mjs';
import {
	LIMITS_NOTE, MAX_DENIED_SAMPLE, MAX_FINDINGS, MAX_SCREENSHOT_BYTES, MAX_SHOT_BYTES_PER_PAGE, SCHEMA_BROWSER, TARGET_SHOT_MARGIN, TOOL_NAME, TOOL_VERSION,
} from './limits.mjs';

const FAIL = new Set(['missing', 'duplicate', 'hidden', 'offscreen', 'blocked']);
const TARGET_STATUSES = new Set(['ok', 'missing', 'duplicate', 'hidden', 'offscreen', 'blocked', 'timeout', 'skipped', 'inconclusive']);
// How long a width may run past the page budget while its own bounded steps
// finish (closing its context is bounded to 5 s).
const VIEW_GRACE_MS = 6000;
const CLOSE_MS = 10000;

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
	if (isInt(data.rendered_count, 0, 100000)) out.rendered_count = data.rendered_count;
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

function pageKey(address) {
	const cleaned = cleanUrl(address);
	return '' === cleaned ? `other:${String(address).slice(0, 200)}` : new URL(cleaned).origin + pagePath(cleaned);
}

function approved(url, origins) {
	try {
		return origins.includes(new URL(url).origin);
	} catch {
		return false;
	}
}

/** The part of the viewport a target image covers: the target's box plus a margin, cut to the viewport. */
function targetClip(raw, width, height) {
	const center = raw?.center;
	const box = safeBox(raw?.box);
	if (!center || null === box || !Number.isFinite(center.x) || !Number.isFinite(center.y)) return null;
	const x0 = Math.max(0, Math.floor(center.x - box.width / 2 - TARGET_SHOT_MARGIN));
	const y0 = Math.max(0, Math.floor(center.y - box.height / 2 - TARGET_SHOT_MARGIN));
	const x1 = Math.min(width, Math.ceil(center.x + box.width / 2 + TARGET_SHOT_MARGIN));
	const y1 = Math.min(height, Math.ceil(center.y + box.height / 2 + TARGET_SHOT_MARGIN));
	return x1 - x0 >= 1 && y1 - y0 >= 1 ? { x: x0, y: y0, width: x1 - x0, height: y1 - y0 } : null;
}

/**
 * Evaluate the tool's own functions in an isolated world of the page: the
 * page's scripts share the DOM but not the JavaScript objects, so they cannot
 * replace elementFromPoint, getBoundingClientRect or querySelectorAll.
 */
async function isolatedWorld(context, page) {
	const session = await context.newCDPSession(page);
	let contextId = null;
	return async (fn, arg) => {
		if (null === contextId) {
			const tree = await session.send('Page.getFrameTree');
			const world = await session.send('Page.createIsolatedWorld', { frameId: tree.frameTree.frame.id, worldName: 'wpmcp-page-verify', grantUniveralAccess: false });
			contextId = world.executionContextId;
		}
		const reply = await session.send('Runtime.evaluate', {
			expression: `(${fn.toString()})(${JSON.stringify(arg ?? null)})`,
			contextId,
			awaitPromise: true,
			returnByValue: true,
		});
		if (reply.exceptionDetails) throw new Error('evaluation failed');
		return reply.result?.value;
	};
}

function emptyView(width, height) {
	return {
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
}

/** A width that was not measured at all: every target gets the same status. */
function unmeasuredView(width, options, status, reason, started = Date.now()) {
	const view = emptyView(width, options.height);
	view.status = status;
	view.targets = options.targets.map((t) => ({ index: t.index, ...notMeasured(status === 'timeout' ? 'timeout' : 'skipped', reason), screenshot: null }));
	view.verdict = 'inconclusive';
	view.timing.total_ms = Date.now() - started;
	return view;
}

async function oneViewport(browser, proxy, options, width, deadline, budget) {
	const { url, origins, targets, height, timeouts, outDir } = options;
	const started = Date.now();
	const left = () => deadline - Date.now();
	const view = emptyView(width, height);
	const skipAll = (status, reason) => {
		view.targets = targets.map((t) => ({ index: t.index, ...notMeasured(status, reason), screenshot: null }));
	};
	if (left() <= 0) {
		view.status = 'skipped';
		skipAll('skipped', 'page_time_budget_spent');
		view.verdict = 'inconclusive';
		return view;
	}
	// Set when the page time budget cut a step short: the width is then a
	// timeout, inconclusive, whatever was measured before.
	let expired = false;
	const written = [];

	// One image as a buffer, written as a new file (never through a link)
	// only when it fits the bounds. Says why when it is not written.
	const shoot = async (page, name, clip) => {
		if (null === outDir) return { screenshot: null };
		const ms = Math.min(timeouts.target, left());
		if (ms <= 0) {
			expired = true;
			return { screenshot: null, screenshot_skipped: 'time_budget_spent' };
		}
		if (budget.page_left <= 0) return { screenshot: null, screenshot_skipped: 'page_budget_spent' };
		if (null !== budget.run && budget.run.bytes_left <= 0) return { screenshot: null, screenshot_skipped: 'run_budget_spent' };
		let data;
		try {
			data = await page.screenshot({ type: 'png', fullPage: false, timeout: ms, animations: 'disabled', caret: 'hide', ...(clip ? { clip } : {}) });
		} catch {
			if (left() <= 0) expired = true;
			return { screenshot: null, screenshot_skipped: left() <= 0 ? 'time_budget_spent' : 'capture_failed' };
		}
		if (data.length > budget.image) return { screenshot: null, screenshot_skipped: 'too_large' };
		if (data.length > budget.page_left) {
			budget.page_left = 0;
			return { screenshot: null, screenshot_skipped: 'page_budget_spent' };
		}
		if (null !== budget.run && data.length > budget.run.bytes_left) {
			budget.run.bytes_left = 0;
			return { screenshot: null, screenshot_skipped: 'run_budget_spent' };
		}
		try {
			const file = path.join(budget.dir, name);
			writeNew(file, data);
			written.push(file);
		} catch {
			return { screenshot: null, screenshot_skipped: 'capture_failed' };
		}
		budget.page_left -= data.length;
		if (null !== budget.run) budget.run.bytes_left -= data.length;
		return { screenshot: `screenshots/${name}` };
	};

	// A fresh context per width: no cookies, storage, credentials or cache
	// carried in or over; service workers and downloads off.
	const context = await within(browser.newContext({
		viewport: { width, height },
		deviceScaleFactor: 1,
		serviceWorkers: 'block',
		acceptDownloads: false,
		javaScriptEnabled: true,
		locale: 'en-US',
	}), Math.max(1, left()));
	const routeDenied = [];
	let routeDeniedCount = 0;
	const refuse = (shown) => {
		routeDeniedCount++;
		if (routeDenied.length < MAX_DENIED_SAMPLE && !routeDenied.includes(shown)) routeDenied.push(shown);
	};
	try {
		await context.route('**/*', (route) => {
			const request = route.request();
			const address = request.url();
			const method = request.method();
			if (/^(data|blob|about):/i.test(address)) return route.continue();
			if (!approved(address, origins)) {
				refuse(cleanUrl(address) || 'non-http address');
				return route.abort('blockedbyclient');
			}
			// Page scripts may not write to the site either: only GET and HEAD
			// reach it, so a form, a cart or a counter is never changed.
			if ('GET' !== method && 'HEAD' !== method) {
				refuse(`${clean(method, 10).replace(/[^A-Z]/g, '')} ${cleanUrl(address)}`);
				return route.abort('blockedbyclient');
			}
			return route.continue();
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
		// Every main-frame navigation, from the first request on: a page that
		// moves itself after load (a timer, a meta refresh, a form) must not
		// be measured as the page that was asked for.
		const moves = [];
		page.on('framenavigated', (frame) => {
			if (frame === page.mainFrame()) moves.push(frame.url());
		});
		page.on('request', (request) => {
			try {
				if (request.isNavigationRequest() && request.frame() === page.mainFrame()) moves.push(request.url());
			} catch {
				// A request without a frame is not a navigation of this page.
			}
		});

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

		// Did the page move after load? Any main-frame navigation to another
		// address (a fragment does not count) means what is on screen now is
		// not the page that was asked for.
		const loaded = moves.length;
		// Same page: same origin, path and kept query values. A fragment, or a
		// tracking parameter a script strips from the address, is not a move.
		const here = pageKey(page.url());
		const movedAway = () => {
			const away = moves.slice(loaded).filter((address) => pageKey(address) !== here);
			if (pageKey(page.url()) !== here) away.push(page.url());
			if (0 === away.length) return false;
			const denied = away.some((address) => !approved(address, origins));
			view.status = denied ? 'navigation_denied' : 'redirected';
			view.redirected = true;
			view.final_url = denied ? '' : cleanUrl(away[away.length - 1]);
			view.overflow_px = null;
			view.document_width = null;
			view.screenshot = null;
			delete view.screenshot_skipped;
			for (const file of written.splice(0)) removeFile(file);
			skipAll('skipped', denied ? 'navigation_denied' : 'page_navigated_after_load');
			return true;
		};

		let evaluate;
		try {
			evaluate = await within(isolatedWorld(context, page), Math.max(1, Math.min(timeouts.target, left())));
		} catch {
			evaluate = async () => {
				throw new Error('no isolated world');
			};
		}

		// Bounded wait for late assets and fonts; not settling is recorded, not fatal.
		const settleStarted = Date.now();
		const settle = Math.min(timeouts.settle, Math.max(0, left()));
		view.assets_settled = settle > 0 && await page.waitForLoadState('networkidle', { timeout: settle }).then(() => true, () => false);
		await within(evaluate(() => document.fonts.ready.then(() => true)), Math.max(1, Math.min(1000, left()))).catch(() => {});
		view.timing.settle_ms = Date.now() - settleStarted;
		if (movedAway()) return view;

		try {
			const metrics = await within(evaluate(pageMetrics), Math.max(1, Math.min(timeouts.target, left())));
			view.overflow_px = isInt(metrics?.overflow_px, 0, 1000000) ? metrics.overflow_px : null;
			view.document_width = isInt(metrics?.document_width, 0, 1000000) ? metrics.document_width : null;
		} catch {
			view.overflow_px = null;
			if (left() <= 0) expired = true;
		}
		if (movedAway()) return view;
		Object.assign(view, await shoot(page, `page-w${width}.png`, null));
		if (movedAway()) return view;

		for (const target of targets) {
			if (left() <= 0) {
				expired = true;
				view.targets.push({ index: target.index, ...notMeasured('skipped', 'page_time_budget_spent'), screenshot: null });
				continue;
			}
			const { index, key, label, widget, hidden_on, ...spec } = target;
			let raw = null;
			let measured;
			try {
				raw = await within(evaluate(measureTarget, spec), Math.min(timeouts.target, left()));
				measured = safeMeasurement(raw);
			} catch (error) {
				if (error instanceof Timeout && left() <= 0) expired = true;
				measured = error instanceof Timeout ? notMeasured('timeout', 'measurement_did_not_finish') : notMeasured('inconclusive', 'measurement_failed');
			}
			if (movedAway()) return view;
			const single = 1 === measured.count || 1 === measured.rendered_count;
			const shot = single ? await shoot(page, `target-${index}-w${width}.png`, targetClip(raw, width, height)) : { screenshot: null };
			view.targets.push({ index, ...measured, ...shot });
		}
		if (movedAway()) return view;
		if (expired) view.status = 'timeout';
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
 *   page is a hard bound for the whole check: launch, navigation, measurement
 *   and screenshots share it; the browser is closed when it runs out.
 * @param {string|null} options.outDir where screenshots go, null for none
 * @param {object} [options.recipe] recipe facts to record
 * @param {AbortSignal} [options.signal] closes the browser when aborted
 * @param {{bytes_left: number}} [options.screenshotBudget] bytes of images the whole run may still write (site runs)
 * @param {{image?: number, page?: number}} [options.screenshotLimits] smaller bounds, for tests
 * @param {string[]} [options.hostRules] from pinLocalNames(); resolved here when not given
 */
export async function runBrowserCheck(options) {
	const started = Date.now();
	const deadline = started + options.timeouts.page;
	const left = () => deadline - Date.now();
	const tolerance = options.overflowTolerance ?? 0;
	const run = { ...options, overflowTolerance: tolerance };
	const hostRules = options.hostRules ?? await pinLocalNames(options.origins);
	const budget = {
		dir: null === options.outDir ? null : subdir(options.outDir, 'screenshots'),
		image: Math.min(MAX_SCREENSHOT_BYTES, options.screenshotLimits?.image ?? MAX_SCREENSHOT_BYTES),
		page_left: Math.min(MAX_SHOT_BYTES_PER_PAGE, options.screenshotLimits?.page ?? MAX_SHOT_BYTES_PER_PAGE),
		run: options.screenshotBudget ?? null,
	};

	const deny = await startDenyProxy();
	const proxy = deny;
	let browser = null;
	const views = [];
	let version = '';
	let launchProblem = '';
	try {
		try {
			browser = await options.playwright.chromium.launch({
				headless: true,
				timeout: Math.max(1, left()),
				// Everything but the approved origins goes to the refusing proxy,
				// loopback included (the first rule removes Chromium's own
				// loopback exemption). No new windows. WebRTC may not send UDP
				// past the proxy (STUN and TURN would otherwise reach any
				// address). Names ending in .test or .local are pinned to the
				// loopback address they were checked against.
				proxy: { server: deny.url, bypass: ['<-loopback>', ...options.origins.map(bypassRule)].join(',') },
				args: [
					'--block-new-web-contents', '--disable-background-networking', '--no-first-run', '--disable-sync', '--disable-component-update',
					'--force-webrtc-ip-handling-policy=disable_non_proxied_udp', '--webrtc-ip-handling-policy=disable_non_proxied_udp',
					...(hostRules.length > 0 ? [`--host-resolver-rules=${hostRules.join(',')}`] : []),
				],
			});
		} catch (error) {
			if (isMissingBrowser(error)) {
				throw new SetupError('the Chromium headless shell (or a library it needs) is not installed. Run: node tools/page-verify/page-verify.mjs setup');
			}
			if (!/Timeout/i.test(`${error?.name ?? ''} ${error?.message ?? ''}`)) throw error;
			launchProblem = 'browser_did_not_start_in_time';
		}
		if (null !== browser) {
			version = browser.version();
			// A caller's hard stop: closing the browser ends whatever is pending.
			options.signal?.addEventListener('abort', () => browser.close().catch(() => {}), { once: true });
		}
		for (const width of options.viewports) {
			if ('' !== launchProblem) {
				// The first width that could not run is the timeout; the rest were not attempted.
				const first = !views.some((v) => 'timeout' === v.status);
				views.push(unmeasuredView(width, options, first ? 'timeout' : 'skipped', first ? launchProblem : 'page_time_budget_spent'));
				continue;
			}
			if (left() <= 0) {
				views.push(unmeasuredView(width, options, 'skipped', 'page_time_budget_spent'));
				continue;
			}
			// The width's own steps are bounded by what is left of the budget;
			// this is the backstop for a step that does not return (a hung
			// renderer). The browser is closed and the width is a timeout.
			let timer;
			const pending = oneViewport(browser, proxy, run, width, deadline, budget);
			pending.catch(() => {});
			const view = await Promise.race([pending, new Promise((resolve) => {
				timer = setTimeout(() => resolve(null), Math.max(1, left() + VIEW_GRACE_MS));
			})]).finally(() => clearTimeout(timer));
			if (null === view) {
				views.push(unmeasuredView(width, options, 'timeout', 'page_time_budget_spent'));
				launchProblem = 'page_time_budget_spent';
				await within(browser.close(), CLOSE_MS).catch(() => {});
				continue;
			}
			views.push(view);
		}
	} finally {
		if (null !== browser) await within(browser.close(), CLOSE_MS).catch(() => {});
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
			measurement_world: 'isolated',
			site_writes: 'refused',
		},
		recipe: options.recipe ?? null,
		// The tool's own target list, without the built selector; an href is
		// stored without credentials, fragment or query values.
		targets: options.targets.map(({ selector, href, ...rest }) => (undefined === href ? rest : { ...rest, href: cleanHref(href) })),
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
