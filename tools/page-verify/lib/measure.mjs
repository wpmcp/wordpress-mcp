// The two functions that run inside the page. Each is self-contained (the
// browser gets its source), takes plain data and returns plain data. Nothing
// from a recipe or a page is ever evaluated as code, and nothing is clicked,
// typed or submitted: the only action on the page is scrolling.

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
	if (1 !== found.length) {
		return { count: found.length, status: 0 === found.length ? 'missing' : 'duplicate', boxes: found.slice(0, 3).map(box) };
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
		const shown = 'function' === typeof el.checkVisibility
			? el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true, contentVisibilityAuto: true })
			: 'none' !== getComputedStyle(el).display && 'hidden' !== getComputedStyle(el).visibility;
		if (!shown) {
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
			return { ...out, status: 'offscreen', reason: 'center_outside_viewport_after_scroll' };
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

	el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
	await frame();
	const first = look();
	await new Promise((done) => setTimeout(done, 150));
	await frame();
	const second = look();

	if (null === first.box || null === second.box) {
		return { count: 1, ...second };
	}
	const moved = ['x', 'y', 'width', 'height'].some((k) => Math.abs(first.box[k] - second.box[k]) > 1);
	if (moved || first.status !== second.status) {
		return { count: 1, ...second, status: 'inconclusive', reason: 'unstable_between_two_looks', center_obstructed: null };
	}
	return { count: 1, ...second };
}
