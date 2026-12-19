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

## Install

Needs Node 22.22.2 or newer and npm. The first step needs the network once, to download Playwright 1.65.2 (pinned in `package-lock.json`) and its Chromium headless shell.

```
node tools/page-verify/page-verify.mjs setup
```

This installs into a cache folder outside the plugin checkout, by default `~/.cache/wpmcp-page-verify`. No `node_modules` folder and no browser is ever written into the plugin folder; the tool refuses a cache location inside it.

| Variable | Meaning |
|---|---|
| `WPMCP_VERIFY_HOME` | The cache folder (Playwright install and browsers) |
| `WPMCP_VERIFY_DEPS` | A folder that already has `node_modules/playwright` 1.65.2 |
| `PLAYWRIGHT_BROWSERS_PATH` | A folder that already has the Chromium headless shell |

To remove the tool's downloads, delete the cache folder.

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

It prints where the output is. `examples/report-example/` holds the report from one such run.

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
| `--nav-timeout`, `--settle-timeout`, `--target-timeout`, `--page-timeout` | Milliseconds. Defaults 15000, 3000, 5000, 60000 |
| `--overflow-tolerance <px>` | Overflow up to this many pixels still passes. Default 0 |
| `--repeat <n>` | Run 1 to 3 times. If the runs differ the verdict is inconclusive |
| `--no-screenshots` | Write no images |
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
- for each target: how many elements match, the rendered box, whether it is visible, and whether another element covers its center after the target is scrolled into view.

Target status:

| Status | Meaning | Counts as |
|---|---|---|
| `ok` | One match, visible, on screen, its center is its own | pass |
| `missing` | No match | fail |
| `duplicate` | More than one match | fail |
| `hidden` | Not rendered or invisible (display, visibility, opacity) | fail |
| `offscreen` | Its center is outside the viewport even after scrolling | fail |
| `blocked` | Another element is at its center; the blocker is named | fail |
| `timeout` | The page or the measurement did not finish in time | inconclusive |
| `skipped` | Not attempted: navigation denied, error status, a redirect, or time budget spent | inconclusive |
| `inconclusive` | The measurement cannot be trusted: the target moved between two looks, has no size, or its center cannot be hit tested | inconclusive |

The result also records the viewport height, the browser build, the Playwright version and timings.

Two cases worth knowing:

- A redirect. When the address answers with a redirect, even to a page of the same site or only to add the closing slash, what loads is another page. Nothing is measured, the width is reported as `page redirected` with the final address, and the verdict is inconclusive. The HTML checks treat a redirect the same way (`redirected`). Give the final address to check that page.
- An element hidden by an Elementor setting. If you name a target that the render map lists as hidden on a device (`hidden_on: ["mobile"]`), it is still reported as `hidden`, which counts as a fail, at the widths where it does not render. The result adds that an Elementor setting hides it, so you can tell an intended setting from a defect. The tool does not guess which widths a device name covers.

### Limits you should know

- The obstruction check tests one point, the center of the target. It does not prove that a visitor can click the target, and it is not an accessibility test.
- An overlay with `pointer-events: none` covers the target for the eye but not for this check.
- Targets inside iframes or shadow roots are not found.
- The page is loaded logged out, in Chromium only. It says nothing about logged-in views, other browsers or the live site.
- Requests to origins that are not approved are refused, so a page that loads fonts, styles or scripts from elsewhere may lay out differently here. The result counts the refused requests.
- Measurements run inside the page. A page that sets out to deceive them can. Use this on your own fixtures.

### Safety rules it keeps

- Only local origins are accepted: `localhost`, `127.0.0.0/8`, `[::1]`, and names ending in `.localhost`, `.test` or `.local`. Not a production site.
- Navigation and every subresource are limited to the approved origins. This holds for redirects, script-made requests and WebSockets too: the browser is given a proxy on 127.0.0.1 that refuses everything else, so such a request never leaves the machine.
- Each width gets a new context: no cookies, storage or credentials carried in or over. Service workers, downloads and new windows are off.
- Selector strings in the recipe are never used. Element ids are validated and each selector is built by the tool.
- Nothing is clicked, typed or submitted. The only action on the page is scrolling.
- Text that comes from a page is treated as untrusted: cleaned, cut to a bound, and escaped in the report.
- Screenshot file names are generated (`page-w360.png`, `target-0-w360.png`), never taken from input, and paths in results are relative.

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

- Two results are compared only when the page id and address match.
- An HTML check is compared only with the same definition (type, value, href). A browser measurement is compared only with the same viewport size and the same target.
- Resolved means it failed before and passes now. A result that was skipped, timed out or inconclusive on either side is unknown, never resolved.
- HTML checks and browser checks are listed separately.
- HTML check results are labelled as an offline replay: the tool did not fetch them.

`--operation-ref <id>` adds an operation reference to the report, for readers who should see it. `--undo snapshot|irreversible|unknown` says what is known about undoing it; the report never claims that anything was restored.

Screenshots are copied next to the report as local files and may show private content. Review them before you share the folder. Addresses are shown without credentials, fragments or query values.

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
| 2 | Nothing failed, but a result is inconclusive or the run is incomplete |
| 3 | Wrong input: nothing was loaded |
| 4 | Setup is needed: run `setup` |

## Files it writes

| File | Schema |
|---|---|
| `browser-check.json` | `wpmcp.browser-check/1` |
| `run.json` | `wpmcp.verify-run/1` |
| `report.json` | `wpmcp.verify-report/1` |
| manifest (you write it) | `wpmcp.verify-manifest/1` |
