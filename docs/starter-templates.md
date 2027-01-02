# Starter templates

WPMCP Pro comes with twelve starter pages for small businesses. Each builds a complete one-page site as a draft, in the block editor or in Elementor, and is edited like any other page.

| Business type | Templates |
| --- | --- |
| Food and drink | bakery, restaurant, cafe |
| Health and fitness | dental clinic, physiotherapy clinic, gym |
| Home services | plumber, electrician |
| Professional services | law firm, accountant |
| Retail | boutique shop |
| Events | event venue |

## Nothing is made up

The copy makes no claim about your business: no reviews, awards, prices, years in business, licence numbers or results. Only the business name is required. A missing fact is handled in one of two ways:

- It is written on the page as a marked placeholder, such as `[Add: opening hours, one line per day]`.
- The line, button or section that needs it is left out, such as the emergency section on the plumber page.

The result lists both. Images are a placeholder from the plugin until you give your own. Read every line before you publish, and have the legal notice on the law firm page checked by a lawyer at the firm.

## From an AI client

There is no separate tool. Starter pages are the `template` input of `build-page`, used in place of `spec`:

- `build-page` with `template: {}` lists the templates. Narrow it with `business_type` or `builder`.
- `template: {slug: "bakery"}` returns the facts the template takes, its sections and its page spec. Nothing is built.
- `template: {slug: "bakery", facts: {business_name: "Golden Oven", city: "Leeds"}}` builds the page as a draft.

Optional keys for a build:

- `builder`: `elementor` or `gutenberg`. Without it, Elementor is used where it is active.
- `images`: per image slot, `{attachment_id}` for one in the Media Library, or `{url, alt}` to import one. Importing needs the permission of `sideload-image`.
- `brand_kit`: a slug from `list-brand-kits`. Its colours and fonts go on this page only. It works on Elementor pages; a block editor page keeps the theme's styles, and the result says so.
- `title`, `page_slug`, and `menu` (`menu_id`, `title`, `position`, `parent`).

Add `dry_run: true` to check a build without writing or downloading anything. The page is always a draft; publishing is a separate step.

Because this is the `build-page` tool, listing the templates also needs the permission to build pages. A read-only connection cannot list them.

## From wp-admin

WPMCP > Templates shows a card for each template, with a filter by business type. Type the business name, choose the builder if the site has more than one, and press Create draft page. No AI client is needed.

The Pro plugin without an active licence shows the same cards locked, with the bakery page as a free sample in the block editor.

## Undo

A build is one operation in WPMCP History. Undoing it removes the page, its menu item and the images that were imported for it. Images that were already in the Media Library stay. If you edited the page after it was built, the undo stops and tells you first.
