// The two functions that run inside the page. Each is self-contained (the
// browser gets its source), takes plain data and returns plain data. Nothing
// from a recipe or a page is ever evaluated as code, and nothing is clicked,
// typed or submitted: the only action on the page is scrolling.
//
// They run in an isolated world of the page (see browser-check.mjs), so the
// page's own scripts cannot replace the DOM functions they call
// (elementFromPoint, getBoundingClientRect, querySelectorAll and so on). The
// page still controls its layout and styles.

/** Horizontal overflow of the document, in CSS pixels. */
export function pageMetrics() {
	const root = document.documentElement;
	const body = document.body;
	const client = root.clientWidth;
	const scroll = Math.max(root.scrollWidth, body ? body.scrollWidth : 0);
	return {
		client_width: client,
		document_width: scroll,
		document_height: Math.max(root.scrollHeight, body ? body.scrollHeight : 0),
		overflow_px: Math.max(0, scroll - client),
		inner_width: window.innerWidth,
		inner_height: window.innerHeight,
	};
}

/**
 * Find one target and look at it.
 * @param {{kind:string, selector?:string, level?:number, text?:string, name?:string, href?:string}} target
 */
export async function measureTarget(target) {
	const norm = (s) => String(s ?? '').replace(/\s+/g, ' ').trim();
	const cut = (s, n) => String(s ?? '').slice(0, n);

	let found = [];
	if ('elementor' === target.kind) {
		found = [...document.querySelectorAll(target.selector)];
	} else if ('heading' === target.kind) {
		found = [...document.querySelectorAll('h' + target.level)].filter((el) => norm(el.textContent) === target.text);
	} else if ('cta' === target.kind) {
		const nameOf = (el) => {
			const aria = norm(el.getAttribute('aria-label'));
			if ('' !== aria) return aria;
			if ('INPUT' === el.tagName) return norm(el.value);
			return norm(el.textContent);
		};
		found = [...document.querySelectorAll('a[href], button, input[type="submit"], input[type="button"], [role="button"], [role="link"]')].filter((el) => {
			if (nameOf(el) !== target.name) return false;
			if (undefined === target.href) return true;
			return 'A' === el.tagName && (el.getAttribute('href') === target.href || el.href === target.href);
		});
	}

	const box = (el) => {
		const r = el.getBoundingClientRect();
		return { x: Math.round(r.left + window.scrollX), y: Math.round(r.top + window.scrollY), width: Math.round(r.width), height: Math.round(r.height) };
	};
	const rendered = (el) => ('function' === typeof el.checkVisibility
		? el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true, contentVisibilityAuto: true })
		: 'none' !== getComputedStyle(el).display && 'hidden' !== getComputedStyle(el).visibility);
	if (0 === found.length) {
		return { count: 0, status: 'missing', boxes: [] };
	}
	// A theme often has two copies of a menu or a button, one for phones and
	// one for larger screens, with only one rendered. Only rendered matches
	// count as duplicates; when exactly one is rendered, that one is measured.
	const matched = found.length;
	const counts = { count: matched };
	if (matched > 1) {
		const shownOnes = found.filter(rendered);
		counts.rendered_count = shownOnes.length;
		if (0 === shownOnes.length) {
			return { count: found.length, rendered_count: 0, status: 'hidden', reason: 'no_match_is_rendered', visible: false, boxes: found.slice(0, 3).map(box) };
		}
		if (shownOnes.length > 1) {
			return { count: found.length, rendered_count: shownOnes.length, status: 'duplicate', boxes: shownOnes.slice(0, 3).map(box) };
		}
		found = shownOnes;
	}

	const el = found[0];
	const frame = () => new Promise((done) => {
		const timer = setTimeout(done, 250);
		requestAnimationFrame(() => requestAnimationFrame(() => {
			clearTimeout(timer);
			done();
		}));
	});

	const look = () => {
		const r = el.getBoundingClientRect();
		const out = {
			box: box(el),
			visible: true,
			in_viewport: null,
			center: null,
			center_obstructed: null,
			status: 'ok',
			reason: '',
		};
		// display: contents draws the children but gives the element no box
		// of its own, so there is no center to test.
		if ('contents' === getComputedStyle(el).display) {
			return { ...out, box: null, visible: null, status: 'inconclusive', reason: 'display_contents_has_no_box' };
		}
		if (!rendered(el)) {
			return { ...out, visible: false, status: 'hidden', reason: 'not_rendered_or_invisible' };
		}
		if (![r.left, r.top, r.width, r.height].every((n) => 'number' === typeof n && Number.isFinite(n))) {
			return { ...out, box: null, visible: null, status: 'inconclusive', reason: 'unreadable_box' };
		}
		if (r.width <= 0 || r.height <= 0) {
			return { ...out, visible: false, status: 'inconclusive', reason: 'zero_size_box' };
		}
		const cx = r.left + r.width / 2;
		const cy = r.top + r.height / 2;
		out.center = { x: Math.round(cx), y: Math.round(cy) };
		out.in_viewport = cx >= 0 && cy >= 0 && cx < window.innerWidth && cy < window.innerHeight;
		if (!out.in_viewport) {
			return { ...out, status: 'offscreen', reason: restored ? 'only_reachable_by_script_scroll' : 'center_outside_viewport_after_scroll' };
		}
		const hit = document.elementFromPoint(cx, cy);
		if (null === hit) {
			return { ...out, status: 'inconclusive', reason: 'no_element_at_center' };
		}
		if (hit === el || el.contains(hit)) {
			return { ...out, center_obstructed: false };
		}
		if (hit.contains(el)) {
			return { ...out, status: 'inconclusive', reason: 'center_not_hit_testable' };
		}
		let positioned = 'static';
		for (let node = hit; node && node instanceof Element; node = node.parentElement) {
			const position = getComputedStyle(node).position;
			if ('fixed' === position || 'sticky' === position) {
				positioned = position;
				break;
			}
		}
		const hr = hit.getBoundingClientRect();
		return {
			...out,
			center_obstructed: true,
			status: 'blocked',
			reason: 'another_element_at_center',
			blocker: {
				tag: cut(hit.tagName.toLowerCase(), 20),
				id: cut(hit.id, 60),
				classes: cut(typeof hit.className === 'string' ? hit.className : '', 120),
				position: positioned,
				box: { x: Math.round(hr.left), y: Math.round(hr.top), width: Math.round(hr.width), height: Math.round(hr.height) },
			},
		};
	};

	// Scroll the target to the middle of the screen, as a visitor would. A
	// script can also scroll what a visitor cannot: a container, or the page
	// itself, whose overflow is hidden (a scroll-locked page, a clipped
	// wrapper). Those are put back where the page had them, so a target that
	// only a script could bring into view is reported as offscreen.
	const locked = (value) => 'hidden' === value || 'clip' === value;
	const root = document.documentElement;
	const ancestors = [];
	for (let node = el.parentElement; node && node !== root; node = node.parentElement) {
		ancestors.push({ node, left: node.scrollLeft, top: node.scrollTop });
	}
	const viewportOverflow = () => {
		const html = getComputedStyle(root);
		const body = document.body ? getComputedStyle(document.body) : null;
		const pick = (axis) => ('visible' === html[axis] && body ? body[axis] : html[axis]);
		return { x: pick('overflowX'), y: pick('overflowY') };
	};
	const start = { x: window.scrollX, y: window.scrollY };
	el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
	let restored = false;
	for (const { node, left, top } of ancestors) {
		const style = getComputedStyle(node);
		if (locked(style.overflowX) && node.scrollLeft !== left) {
			node.scrollLeft = left;
			restored = true;
		}
		if (locked(style.overflowY) && node.scrollTop !== top) {
			node.scrollTop = top;
			restored = true;
		}
	}
	const viewport = viewportOverflow();
	const to = { x: locked(viewport.x) ? start.x : window.scrollX, y: locked(viewport.y) ? start.y : window.scrollY };
	if (to.x !== window.scrollX || to.y !== window.scrollY) {
		window.scrollTo({ left: to.x, top: to.y, behavior: 'instant' });
		restored = true;
	}
	await frame();
	const first = look();
	await new Promise((done) => setTimeout(done, 150));
	await frame();
	const second = look();

	if (null === first.box || null === second.box) {
		return { ...counts, ...second };
	}
	const moved = ['x', 'y', 'width', 'height'].some((k) => Math.abs(first.box[k] - second.box[k]) > 1);
	if (moved || first.status !== second.status) {
		return { ...counts, ...second, status: 'inconclusive', reason: 'unstable_between_two_looks', center_obstructed: null };
	}
	return { ...counts, ...second };
}
