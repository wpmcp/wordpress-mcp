# WPMCP page verify (optional local tool)

A small command line tool for developers and agencies who edit WordPress pages with WPMCP and want to see, on their own machine, whether the page still works for a visitor.

It answers one question the HTML checks cannot: the HTML is right, but can a visitor on a phone still reach the button?

What it is not:

- It is not part of the WordPress plugin. Nothing here is loaded by WordPress, and nothing here is in any plugin ZIP.
- It is not an MCP tool or an MCP client. It reads files you saved and loads pages from a local site.
- It is a prototype (version 0.1.0). The file formats carry a version number and may change.

## What it does

| Command | What you get |
|---|---|
| `browser` | Loads one page at the widths of a `get-rendered-html` screenshot recipe (360, 768 and 1440) and reports horizontal overflow and the state of each target you name |
| `bundle` | Puts a saved HTML check answer and a browser result for one page into a run folder |
| `report` | One offline HTML file, plus compact JSON, comparing a "before" and an "after" run |
| `site` | Runs a manifest of up to ten pages, one after another, and writes a report |
| `demo` | Runs all of the above on the example pages in this folder |
| `prune` | Removes the tool's cache (Playwright and Chromium) and leftover demo folders |

## Install

Needs Node 22.22.2 or newer and npm. The first step needs the network once, to download Playwright 1.65.2 (pinned in `package-lock.json`) and its Chromium headless shell.

```
node tools/page-verify/page-verify.mjs setup
```

This installs into a cache folder outside the plugin checkout, by default `~/.cache/wpmcp-page-verify`. No `node_modules` folder and no browser is ever written into the plugin folder; the tool refuses a cache location inside it. The check uses real paths, so a link that points into the checkout is refused too, and it covers all three variables below.

| Variable | Meaning |
|---|---|
| `WPMCP_VERIFY_HOME` | The cache folder (Playwright install and browsers) |
| `WPMCP_VERIFY_DEPS` | A folder that already has `node_modules/playwright` 1.65.2 |
| `PLAYWRIGHT_BROWSERS_PATH` | A folder that already has the Chromium headless shell |

To remove the tool's downloads:

```
node tools/page-verify/page-verify.mjs prune           # the cache folder's installs and browsers, and leftover demo folders
node tools/page-verify/page-verify.mjs prune --stale   # keep the install that matches package-lock.json and the browsers
```

`prune` removes only names the tool creates: `deps-<hash>` and `ms-playwright` inside the cache folder (the folder itself when nothing else is in it), and `wpmcp-page-verify-demo-*` folders in the system temp folder. A `WPMCP_VERIFY_DEPS` or `PLAYWRIGHT_BROWSERS_PATH` outside the cache folder is never touched, and a link is removed as a link.

## Try it

From a clean checkout:

```
node tools/page-verify/page-verify.mjs setup
node tools/page-verify/page-verify.mjs demo
```

The demo starts a throwaway server on 127.0.0.1 for the pages under `examples/`, then:

1. Checks `/winter-sale/` in its "before" state. The saved HTML checks pass, 4 of 4. The browser check fails at 360 px only: a consent sheet covers the button.
2. Checks the same page after the defect is removed. It passes at all three widths.
3. Writes the before and after report of the two.
4. Runs the three page manifest `examples/manifest.json`: one page passes, one fails, one is inconclusive.

Without `--out` the demo writes to a temporary folder and removes it at the end, also when it fails or is interrupted. Pass `--out <folder>` to keep the output; it then prints where it is. `examples/report-example/` holds the report from one such run.

## Browser check

1. Ask WPMCP for the recipe: call `get-rendered-html` with `render_map: true` for an Elementor page and save the answer. Any of these forms is read: the whole JSON-RPC reply, its `result`, the tool answer, its `render_map`, or just `render_map.screenshot`. When the file still has the render map's `elements` list, a target is labelled with its widget type (`button fc3cdb7`).
2. Run the check against your local copy of the site:

```
node tools/page-verify/page-verify.mjs browser \
  --recipe saved/home.recipe.json \
  --origin http://localhost:8881 \
  --target 1a2b3c4 \
  --out out/home
```

`--target` is an Elementor element id from the recipe. A page that is not built with Elementor answers `"render_map": null`; the tool refuses that file as a recipe and says so. For such a page (the block editor, for example) give the address and name the targets:

```
node tools/page-verify/page-verify.mjs browser \
  --url http://localhost:8881/about/ --origin http://localhost:8881 \
  --heading "1:About North Studio" --cta "Book a call" \
  --out out/about
```

Options:

| Option | Meaning |
|---|---|
| `--recipe <file>` | The saved screenshot recipe. Its widths are used |
| `--url <address>` | The page, when there is no recipe. Widths default to 360, 768, 1440 |
| `--origin <origin>` | Required. The local site you chose, for example `http://127.0.0.1:8080` |
| `--rebase-url` | Load the recipe's path on `--origin` when the recipe names another host |
| `--allow-origin <origin>` | Another local origin the page may load from (at most 5) |
| `--target <id>` | An Elementor element id from the recipe. Repeatable |
| `--heading <level>:<text>` | A heading of that level with exactly that text. Repeatable |
| `--cta <name>` | A link or button with exactly that name. Repeatable |
| `--targets <file>` | A JSON list of targets, see below |
| `--viewports 360,768` | Other widths (240 to 3840, at most 6) |
| `--height <px>` | Viewport height, default 800 |
| `--nav-timeout`, `--settle-timeout`, `--target-timeout`, `--page-timeout` | Milliseconds. Defaults 15000, 3000, 5000, 60000. `--page-timeout` bounds the whole check, see below |
| `--overflow-tolerance <px>` | Overflow up to this many pixels still passes. Default 0 |
| `--repeat <n>` | Run 1 to 3 times. If the runs differ the verdict is inconclusive |
| `--no-screenshots` | Write no images. Otherwise see "Screenshots" below |
| `--out <folder>` | Required. Gets `browser-check.json`, `summary.txt` and `screenshots/` |
| `--json` | Print the JSON result instead of the summary |

A targets file is a list of at most 20 entries of three kinds. Nothing else is accepted: no CSS, no XPath, no script.

```json
[
  { "kind": "elementor", "id": "1a2b3c4", "label": "Main button" },
  { "kind": "heading", "level": 1, "text": "Winter sale" },
  { "kind": "cta", "name": "Book a call", "href": "/contact/" }
]
```

### What is measured

For each width, in a fresh browser context:

- horizontal overflow of the document, in CSS pixels;
- for each target: how many elements match and how many of them are rendered, the rendered box, whether it is visible, and whether another element covers its center after the target is scrolled into view.

The measurement runs in an isolated world of the page (a separate JavaScript context on the same document), so the page's own scripts cannot replace the DOM functions it calls, such as `elementFromPoint` or `getBoundingClientRect`.

Scrolling is done as a visitor could: the page and any container a visitor can scroll are scrolled to bring the target to the middle of the screen. A container whose overflow is `hidden` or `clip` (a clipped wrapper, a scroll-locked page) is left where the page had it, because a visitor cannot scroll it. A target that only a script could bring into view is `offscreen` with the reason `only_reachable_by_script_scroll`.

Target status:

| Status | Meaning | Counts as |
|---|---|---|
| `ok` | One match, visible, on screen, its center is its own | pass |
| `missing` | No match | fail |
| `duplicate` | More than one rendered match | fail |
| `hidden` | Not rendered or invisible (display, visibility, opacity), or none of several matches is rendered | fail |
| `offscreen` | Its center is outside the viewport even after scrolling, or only a script could scroll it into view | fail |
| `blocked` | Another element is at its center; the blocker is named | fail |
| `timeout` | The page or the measurement did not finish in time | inconclusive |
| `skipped` | Not attempted: navigation denied, error status, a redirect, the page moved itself after load, or time budget spent | inconclusive |
| `inconclusive` | The measurement cannot be trusted: the target moved between two looks, has no size, has `display: contents` (no box of its own), or its center cannot be hit tested | inconclusive |

When several elements match and exactly one is rendered (a theme's phone menu and desktop menu, for example), that one is measured; the result records `count` and `rendered_count`.

The result also records the viewport height, the browser build, the Playwright version and timings.

Two cases worth knowing:

- A redirect. When the address answers with a redirect, even to a page of the same site or only to add the closing slash, what loads is another page. Nothing is measured, the width is reported as `page redirected` with the final address, and the verdict is inconclusive. The HTML checks treat a redirect the same way (`redirected`). Give the final address to check that page.
- A page that moves itself after load. Every navigation of the main frame is watched from the first request until the last measurement: a timer, a meta refresh, a script or a submitted form that leads to another address makes the width `redirected` (another page of an approved origin, reason `page_navigated_after_load`) or `navigation_denied` (any other origin), with every target skipped. Nothing measured on the other page is kept. A change of the fragment only (`#top`) is the same page.
- An element hidden by an Elementor setting. If you name a target that the render map lists as hidden on a device (`hidden_on: ["mobile"]`), it is still reported as `hidden`, which counts as a fail, at the widths where it does not render. The result adds that an Elementor setting hides it, so you can tell an intended setting from a defect. The tool does not guess which widths a device name covers.

### Limits you should know

- The obstruction check tests one point, the center of the target, at one scroll position (the target in the middle of the screen) and at one moment after the page settled. It does not prove that a visitor can click the target, and it is not an accessibility test. `blocked` means covered at that point and moment: a visitor may still reach a target that is covered when centered by scrolling it elsewhere, and an overlay that appears later (a consent or newsletter layer on a timer of more than about a second) is not seen.
- An overlay with `pointer-events: none` covers the target for the eye but not for this check.
- Horizontal overflow is the document's scroll width minus the viewport width. It is counted even when the page hides horizontal scrolling with `overflow-x: hidden` on `html` or `body`, and content cut off by an inner wrapper is not counted.
- Targets inside iframes or shadow roots are not found.
- The page is loaded logged out, in Chromium only. It says nothing about logged-in views, other browsers or the live site.
- Requests to origins that are not approved are refused, so a page that loads fonts, styles or scripts from elsewhere may lay out differently here. So are requests other than GET and HEAD to the approved origins (see below), so content that a page fetches with POST (a cart fragment, for example) is missing. The result counts the refused requests.
- The page's scripts cannot change the measuring functions, but the page controls its own layout and styles. A page that sets out to deceive the check can still do so. Use this on your own fixtures.

### Safety rules it keeps

- Only local origins are accepted: `localhost`, `127.0.0.0/8`, `[::1]`, and host names ending in `.localhost`, `.test` or `.local`. A host name may hold only letters, digits, hyphens and dots, so nothing else (a comma, a star, a space) can reach the browser's proxy rules. Not a production site.
- A name ending in `.test` or `.local` is looked up once before the browser starts (at most 5 seconds). It must resolve to loopback addresses only (`127.0.0.0/8` or `::1`, for example through the hosts file), otherwise the check is refused (exit status 3). The browser is then pinned to that address, so a later DNS or mDNS answer cannot move it. Names ending in `.localhost` always mean this machine.
- Navigation and every subresource are limited to the approved origins. This holds for redirects, script-made requests and WebSockets too: the browser is given a proxy on 127.0.0.1 that refuses everything else, so such a request never leaves the machine. WebRTC may not send UDP past that proxy, so STUN and TURN requests are not sent either.
- Page scripts cannot write to the site: only GET and HEAD requests reach the approved origins. A POST, PUT or DELETE (a form, an add to cart, a view counter, a beacon) is refused and counted. A page that submits a form navigates away, which is reported as above.
- Each width gets a new context: no cookies, storage or credentials carried in or over. Service workers, downloads and new windows are off.
- Selector strings in the recipe are never used. Element ids are validated and each selector is built by the tool.
- Nothing is clicked, typed or submitted. The only action on the page is scrolling.
- Text that comes from a page is treated as untrusted: cleaned, cut to a bound, and escaped in the report.
- Screenshot file names are generated (`page-w360.png`, `target-0-w360.png`), never taken from input, and paths in results are relative.
- Nothing is written through a link. Inside an output folder, a sub folder that is a link is refused (exit status 3), and a file at a name the tool writes is replaced, never followed. This matters when an output folder came from someone else.

### Screenshots

Per width, one image of the viewport (`page-w<width>.png`) and, for each target with one rendered match, one image of the target's box plus 48 pixels around it, cut to the viewport (`target-<n>-w<width>.png`). So one page has at most 6 + 6 x 20 = 126 images. Bounds:

| Bound | Size |
|---|---|
| One image | 8 MiB |
| One page (one browser check, all widths and targets) | 40 MiB |
| One `site` run (all pages) | 160 MiB |
| The images one report copies | 64 MiB, and at most 24 pairs |

An image past a bound is not written. The result then says why in `screenshot_skipped`: `too_large`, `page_budget_spent`, `run_budget_spent`, `time_budget_spent` or `capture_failed`, and the report shows that reason where the image would be. Screenshots never change a verdict.

### Time bound

`--page-timeout` (or `page_ms` in a manifest) bounds the whole check of one page (each run, with `--repeat`): starting the browser, every navigation, the settle wait, every measurement and every screenshot share it. A step is cut short when the budget runs out; the width where that happens is `timeout` and the widths after it are `skipped`, all inconclusive. A page whose renderer stops answering is ended by closing the browser. After the budget, closing the browser takes at most about 16 seconds more.

## Before and after report

The report works on saved files only.

1. Save the HTML check answer: the `get-rendered-html` answer with `checks_only: true`, and the `checks` list you sent with it. The answer is read as the whole JSON-RPC reply, as its `result`, as the tool answer alone, or as a result that kept only its text content. An error answer (a refused call, `isError: true`) is refused with its message instead of being replayed as "no saved result".
2. Bundle it with the browser result of the same page:

```
node tools/page-verify/page-verify.mjs bundle \
  --id home --label "Before the change" \
  --html-checks saved/home.checks.json --html-answer saved/home.before.answer.json \
  --browser out/home-before --out runs/before
```

3. Do the same after your change, into `runs/after`.
4. Write the report:

```
node tools/page-verify/page-verify.mjs report --before runs/before --after runs/after --out report
```

`report/report.html` is one file with no script and no outside request; `report/report.json` is the compact form. Without `--before` the report shows the current results and counts nothing as resolved.

How it compares:

- Two results are compared only when the page id and address match. Addresses are compared as they are stored, without query values outside the WordPress keys listed in the next point, so `/?s=a` and `/?s=b` count as the same address: give such pages different ids.
- Saved evidence must be about the page it is filed under. When the HTML answer's `final_url` or the browser result's page address names another page (another path, or other values of the WordPress query keys `p`, `page_id`, `post_type`, `paged`, `lang`, `cat`, `m`), all of that evidence is inconclusive (`evidence_is_for_another_page`) and nothing of it resolves. The origin may differ: an answer saved from the live address and a browser result from the fixture are the same page. `bundle` refuses a `--url` for another page than its saved files, and a manifest refuses an `html_answer` for another page.
- An HTML check is compared only with the same definition (type, value, href). When a saved answer has another number of results than there are definitions, every HTML check of that page is inconclusive (`saved_result_count_differs_from_definitions`).
- A browser measurement is compared only with the same viewport size and the same target. Horizontal overflow is compared only with the same `--overflow-tolerance`; another tolerance is another check.
- A browser result with no viewport, or a width without a row for a declared target (or with two), is inconclusive, never a pass.
- Resolved means it failed before and passes now. A result that was skipped, timed out or inconclusive on either side is unknown, never resolved.
- HTML checks and browser checks are listed separately.
- HTML check results are labelled as an offline replay: the tool did not fetch them.

`--operation-ref <id>` adds an operation reference to the report, for readers who should see it. `--undo snapshot|irreversible|unknown` says what is known about undoing it; the report never claims that anything was restored.

Screenshots are copied next to the report as local files and may show private content. Review them before you share the folder. Addresses are shown without credentials, fragments or query values.

A run file (`run.json`) keeps only what the report needs: cleaned addresses, the check definitions (a `link_equals` href without credentials, fragment or query values) and, of a saved answer, its checked facts (`final_url` cleaned, status code, redirects, truncated, content hash) and check results. The rest of a saved answer is not stored.

## Site manifest

A manifest names up to ten pages of one local site:

```json
{
  "schema": "wpmcp.verify-manifest/1",
  "name": "My site",
  "origin": "http://127.0.0.1:8881",
  "html_source": "offline_replay",
  "viewport_height": 800,
  "timeouts": { "page_ms": 60000, "navigation_ms": 15000, "settle_ms": 3000, "target_ms": 5000 },
  "pages": [
    {
      "id": "home",
      "path": "/",
      "checks": [{ "type": "h1_equals", "value": "Welcome" }],
      "html_answer": "saved/home.answer.json",
      "recipe": "saved/home.recipe.json",
      "targets": [{ "kind": "elementor", "id": "1a2b3c4", "label": "Main button" }]
    }
  ]
}
```

```
node tools/page-verify/page-verify.mjs site --manifest manifest.json --out runs/today
node tools/page-verify/page-verify.mjs site --manifest manifest.json --out runs/tomorrow --baseline runs/today
```

- The manifest and every file it names are validated before any page is loaded. Unknown fields are refused, so there is no place for credentials, cookies or headers. File paths are relative and must stay inside the manifest's folder.
- `html_source` can only be `offline_replay`. This tool has no MCP client: `html_answer` is a saved `get-rendered-html` answer (in any of the forms listed under "Before and after report"), and the summary and the report say so. Checks without a saved answer are inconclusive.
- Pages run one after another, each inside `page_ms`. `run.json` is rewritten after every page, so a slow or broken page does not take the earlier results with it.
- Only the listed paths are loaded. No link is followed.
- `--origin` replaces the manifest's origin. `--baseline` compares with an earlier run folder.

## Exit status

| Status | Meaning |
|---|---|
| 0 | Everything passed |
| 1 | Something failed |
| 2 | Nothing failed, but a result is inconclusive or the run is incomplete; also an unexpected error |
| 3 | Wrong input (a bad option or file, a refused origin, an output path that is a file, a folder inside the output folder that is a link): nothing was loaded |
| 4 | Setup is needed: Playwright, the Chromium headless shell or a library it needs is missing. Run `setup` |

By command:

| Command | Statuses |
|---|---|
| `browser`, `site` | 0, 1, 2 from the verdict; 3; 4 |
| `report` | 0, 1, 2 from the verdict of the "after" run; 3 |
| `demo` | 0 when every step came out as expected, 1 when one did not; 3; 4 |
| `bundle`, `setup`, `prune` | 0 when done; 3; `setup` 4 when an install step fails |

## Files it writes

| File | Schema |
|---|---|
| `browser-check.json` | `wpmcp.browser-check/1` |
| `run.json` | `wpmcp.verify-run/1` |
| `report.json` | `wpmcp.verify-report/1` |
| manifest (you write it) | `wpmcp.verify-manifest/1` |
