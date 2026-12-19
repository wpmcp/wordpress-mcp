// The offline report: one HTML file, inline styles, no script, no request
// to anywhere. Every value goes through esc(); the only markup that is not
// escaped is what this file writes itself.

const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;', '`': '&#96;' };

export function esc(value) {
	return String(value ?? '').replace(/[&<>"'`]/g, (c) => ESC[c]);
}

class Safe {
	constructor(text) {
		this.text = text;
	}
	toString() {
		return this.text;
	}
}

/** Tagged template: interpolations are escaped unless they are Safe or lists of Safe. */
export function html(strings, ...values) {
	let out = strings[0];
	values.forEach((value, i) => {
		const list = Array.isArray(value) ? value : [value];
		out += list.map((v) => (v instanceof Safe ? v.text : esc(v))).join('') + strings[i + 1];
	});
	return new Safe(out);
}

const STATUS_WORD = { pass: 'Pass', fail: 'Fail', inconclusive: 'Inconclusive' };
const CHANGE_WORD = {
	newly_failing: 'Newly failing',
	resolved: 'Resolved',
	still_failing: 'Still failing',
	unknown: 'Unknown',
	unchanged_pass: 'Still passing',
	no_baseline: 'No baseline',
	not_rerun: 'Not run this time',
	not_compared: 'Not compared',
};

function chip(status) {
	if (null === status || undefined === status) return html`<span class="chip none">Not run</span>`;
	return html`<span class="chip ${status}">${STATUS_WORD[status] ?? 'Inconclusive'}</span>`;
}

function sideCell(side, title) {
	if (null === side) return html`<td data-th="${title}"><span class="chip none">Not run</span></td>`;
	return html`<td data-th="${title}">${chip(side.status)} <span class="detail">${String(side.detail ?? '').replaceAll('_', ' ')}</span></td>`;
}

function rowsTable(rows, first) {
	if (0 === rows.length) return html`<p class="muted">Nothing to show.</p>`;
	return html`<table>
<thead><tr><th>${first}</th><th>Before</th><th>After</th><th>Change</th></tr></thead>
<tbody>
${rows.map((row) => html`<tr class="c-${row.change}"><td data-th="${first}">${row.label}</td>${sideCell(row.before, 'Before')}${sideCell(row.after, 'After')}<td data-th="Change"><span class="change ${row.change}">${CHANGE_WORD[row.change]}</span></td></tr>
`)}</tbody>
</table>`;
}

function shotFigure(file, caption, note = '') {
	if (null === file) return html`<figure class="noshot"><div>No screenshot${note ? html`: ${note}` : ''}</div><figcaption>${caption}</figcaption></figure>`;
	return html`<figure><img src="screenshots/${file}" alt="${caption}"><figcaption>${caption}</figcaption></figure>`;
}

function pageSection(page) {
	const sizeOf = (r) => (null === r.width ? 'Whole check' : `${r.width} x ${r.height}`);
	const widths = [...new Set(page.browser.rows.map(sizeOf))];
	const comparison = {
		compared: 'Compared with the baseline of the same page.',
		no_baseline: 'No baseline for this page: results are shown as they are now and nothing is counted as resolved or newly failing.',
		page_mismatch: 'The baseline with this id is a different page address, so nothing was compared.',
	}[page.comparison];
	return html`<section class="page">
<h2>${page.id} ${chip(page.verdict_after)}</h2>
<p class="url">${page.url}</p>
<p class="muted">${comparison}${'page_mismatch' === page.comparison ? html` Baseline address: <span class="url">${page.before_url}</span>` : ''}${page.incomplete ? ' This page did not finish within its time budget.' : ''}</p>

<h3>HTML checks</h3>
${page.html.requested
		? html`<p class="muted">Source: ${'offline_replay' === page.html.source ? 'offline replay of a saved get-rendered-html answer. This report did not fetch the page HTML.' : 'unknown'}${page.html.reason ? html` Note: ${page.html.reason.replaceAll('_', ' ')}.` : ''}</p>
${rowsTable(page.html.rows, 'Check')}`
		: html`<p class="muted">No HTML checks were saved for this page.</p>`}

<h3>Browser checks</h3>
${page.browser.requested
		? html`<p class="muted">Local ${page.browser.build || 'browser'}, logged out, fixture site only.</p>
${widths.map((size) => html`<h4>${size}</h4>
${rowsTable(page.browser.rows.filter((r) => sizeOf(r) === size), 'Measurement')}
`)}`
		: html`<p class="muted">No browser check was saved for this page.</p>`}

${page.shots.length > 0 ? html`<h3>Screenshots</h3>
${page.shots.map((shot) => html`<div class="pair"><p>${shot.label}</p><div class="shots">${shotFigure(shot.before, 'Before', shot.before_note)}${shotFigure(shot.after, 'After', shot.after_note)}</div></div>
`)}` : ''}
</section>`;
}

function tile(count, label, tone) {
	return html`<div class="tile ${tone}"><strong>${count}</strong><span>${label}</span></div>`;
}

const UNDO = {
	snapshot: 'A snapshot was recorded for this operation. It can be undone from that snapshot with the tool that made the change. This report did not run or test the undo.',
	irreversible: 'This operation is recorded as not reversible by snapshot. Nothing in this report can restore the earlier state.',
	unknown: 'Whether this operation can be undone is not known to this report.',
};

const STYLE = `
:root{--ink:#1b2230;--muted:#5b6474;--line:#d9dde4;--bg:#f5f6f8;--card:#fff;--pass:#17603a;--passbg:#e3f3ea;--fail:#9b1c1c;--failbg:#fbe6e6;--unk:#7a4b00;--unkbg:#fdf0d5;--none:#4a5261;--nonebg:#eceef2}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;-webkit-text-size-adjust:100%}
main{max-width:1080px;margin:0 auto;padding:24px 16px 56px}
h1{font-size:28px;line-height:1.2;margin:0 0 8px}
h2{font-size:22px;margin:0 0 4px;display:flex;flex-wrap:wrap;gap:10px;align-items:center;overflow-wrap:anywhere}
h3{font-size:17px;margin:28px 0 6px}
h4{font-size:15px;margin:18px 0 6px;color:var(--muted)}
p{margin:0 0 10px}
.muted{color:var(--muted);font-size:14px}
.url{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px;overflow-wrap:anywhere}
.meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin:16px 0}
.meta div,.page,.notice{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:14px 16px}
.meta b{display:block;font-size:13px;color:var(--muted);font-weight:600;text-transform:uppercase;letter-spacing:.04em}
.notice{border-left:5px solid var(--unk);margin:16px 0}
.notice ul{margin:6px 0 0;padding-left:20px}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:8px 0 20px}
.tile{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px 14px;border-top:4px solid var(--none)}
.tile strong{display:block;font-size:28px;line-height:1.1}
.tile span{font-size:13px;color:var(--muted)}
.tile.bad{border-top-color:var(--fail)}.tile.good{border-top-color:var(--pass)}.tile.warn{border-top-color:var(--unk)}
.page{margin:20px 0;padding:18px}
.chip,.change{display:inline-block;border-radius:999px;padding:1px 10px;font-size:13px;font-weight:600;white-space:nowrap;border:1px solid transparent}
.chip.pass{background:var(--passbg);color:var(--pass);border-color:var(--pass)}
.chip.fail{background:var(--failbg);color:var(--fail);border-color:var(--fail)}
.chip.inconclusive{background:var(--unkbg);color:var(--unk);border-color:var(--unk)}
.chip.none{background:var(--nonebg);color:var(--none)}
.change{background:var(--nonebg);color:var(--none)}
.change.newly_failing{background:var(--fail);color:#fff}
.change.resolved{background:var(--pass);color:#fff}
.change.still_failing{background:var(--failbg);color:var(--fail);border-color:var(--fail)}
.change.unknown{background:var(--unkbg);color:var(--unk);border-color:var(--unk)}
.detail{font-size:13px;color:var(--muted);overflow-wrap:anywhere}
table{width:100%;border-collapse:collapse;font-size:14px;table-layout:fixed}
th:nth-child(1){width:34%}th:nth-child(2),th:nth-child(3){width:24%}th:nth-child(4){width:18%}
th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);padding:6px 8px;border-bottom:2px solid var(--line)}
td{padding:8px;border-bottom:1px solid var(--line);vertical-align:top;overflow-wrap:anywhere}
.pair{margin:14px 0}
.pair>p{font-weight:600;font-size:14px;margin-bottom:6px}
.shots{display:grid;grid-template-columns:1fr 1fr;gap:12px;align-items:start}
figure{margin:0;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:#fff}
figure img{display:block;width:100%;height:auto;max-height:560px;object-fit:contain;object-position:top;background:var(--bg)}
figcaption{font-size:12px;padding:6px 8px;color:var(--muted);border-top:1px solid var(--line);text-transform:uppercase;letter-spacing:.04em}
.noshot div{padding:36px 8px;text-align:center;color:var(--muted);font-size:13px}
footer{margin-top:32px;font-size:13px;color:var(--muted)}
@media (max-width:640px){
h1{font-size:23px}
main{padding:16px 12px 40px}
table{table-layout:auto}
thead{position:absolute;left:-9999px}
tr{display:block;border:1px solid var(--line);border-radius:8px;margin:0 0 10px;padding:6px 10px;background:#fff}
td{display:block;border:0;padding:4px 0}
td:first-child{width:auto;font-weight:600}
td:not(:first-child)::before{content:attr(data-th) ": ";font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
}
@media print{body{background:#fff}.page,.tile,.meta div,.notice{break-inside:avoid}}
`;

/**
 * @param {object} model built by buildReport() in report.mjs
 * @returns {string} a complete HTML document
 */
export function renderReport(model) {
	const total = (key) => model.summary.html[key] + model.summary.browser[key];
	const run = (side, name) => side
		? html`<div><b>${name}</b>${side.label}<br><span class="muted">${side.captured_at || 'time not recorded'}${side.complete ? '' : ' · incomplete run'}</span></div>`
		: html`<div><b>${name}</b>No baseline<br><span class="muted">Only the current results are shown.</span></div>`;
	const doc = html`<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex">
<title>${model.title}</title>
<style>${new Safe(STYLE)}</style>
</head>
<body>
<main>
<h1>${model.title}</h1>
<p class="muted">Site: <span class="url">${model.origin || 'not recorded'}</span> · Report written ${model.generated_at} by ${model.tool}</p>

<div class="meta">${run(model.before, 'Before')}${run(model.after, 'After')}<div><b>Result now</b>${chip(model.verdict)}<br><span class="muted">${model.summary.pages} page(s), ${model.summary.pages_compared} compared with a baseline</span></div></div>

<div class="tiles">
${tile(total('newly_failing'), 'Newly failing', 'bad')}
${tile(total('resolved'), 'Resolved', 'good')}
${tile(total('still_failing'), 'Still failing', 'bad')}
${tile(total('unknown') + total('no_baseline') + total('not_rerun') + total('not_compared'), 'Unknown or not compared', 'warn')}
${tile(total('now_pass'), 'Passing now', 'good')}
${tile(total('now_fail'), 'Failing now', 'bad')}
${tile(total('now_inconclusive'), 'Inconclusive now', 'warn')}
</div>

<div class="notice">
<strong>Read before sharing</strong>
<ul>
${model.notices.map((n) => html`<li>${n}</li>
`)}</ul>
</div>

${model.operation ? html`<div class="notice"><strong>Operation</strong><p>Reference: <span class="url">${model.operation.reference}</span></p><p>${UNDO[model.operation.undo]}</p></div>` : ''}

${model.pages.map(pageSection)}

${model.baseline_pages_not_rerun.length > 0 ? html`<section class="page"><h2>In the baseline only</h2><p class="muted">These pages were in the baseline and were not run this time. Nothing about them is counted as resolved.</p><ul>${model.baseline_pages_not_rerun.map((p) => html`<li>${p.id} <span class="url">${p.url}</span></li>`)}</ul></section>` : ''}

<footer>
<p>HTML checks and browser checks are separate kinds of evidence and are listed separately. A resolved item passed now and failed before, with the same page, the same check or target and the same viewport size. Checks that were skipped, timed out or could not decide are never counted as resolved.</p>
</footer>
</main>
</body>
</html>
`;
	return doc.text;
}
