# WPMCP free vs Pro: licensing, snapshot history and the Freemius build

Moved from the repository README; the short overview is in [README.md](../../README.md) and the index of these pages in [docs/reference/README.md](README.md).

## Free vs Pro

The free plugin (this repo) is fully functional: the safety engine, Gutenberg editing, one-click rollback, and snapshot history. Pro adds 128 tools, including Elementor deep editing, the other page builders in [Page builder support](page-builders.md#page-builder-support), and the agent memory tools. Plans and licences are at [wpmcp-pro.com](https://wpmcp-pro.com/pricing): Pro comes from the Freemius checkout there (the licence key and the Pro download, also kept in your Freemius account), not from GitHub releases, which carry the free plugin only. WPMCP Pro is a separate plugin that deactivates the free one when you activate it; [Installation](installation.md#wp-mcp-pro) has the steps.

### What else Pro adds

Each line is a shipped Pro feature (in 2.2.2); the tool names are the Pro tiers in `tools/registry/ability-manifest.php`.

| Feature | Tools or screen | Tier |
| --- | --- | --- |
| In-admin AI chat | WPMCP > Chat: chat with your own Anthropic API key (stored encrypted per user); every write shows an approval card first | Pro |
| Brand kits | `list-brand-kits`, `get-brand-kit`, `apply-brand-kit`, `rollback-brand-kit`: palette, typography and logo applied to the active Elementor kit in one undoable operation, previewed before it writes | Pro |
| Starter pages | `build-page` with `template`: twelve starter pages for small businesses, built as drafts in the block editor or Elementor, removed by one undo. WPMCP > Templates does the same without an AI client. See [starter templates](../starter-templates.md) | Pro |
| SEO and accessibility audits with fixes | `analyze-seo`, `analyze-accessibility`, `check-contrast`, `fix-color-contrast`, `add-alt-text-from-context` | Pro |
| Custom widget and block builders | `create-custom-widget`, `generate-widget`, `compile-custom-widget` (Elementor widgets); `create-custom-block` and the other custom block tools (blocks) | Pro |
| WPMCP Cloud | `cloud-connect`, `cloud-push-assets` and `cloud-pull-assets` (back up custom widget and block specs and reuse them on other sites), `cloud-sync-settings`, `cloud-push-settings`, `cloud-apply-settings`; needs a WPMCP Cloud connection | Pro |

Site backups themselves (`trigger-backup`, `get-backup-status` and the other backup tools) are free.

Elementor reads are free: the widget list and schemas, the kit (`get-global-settings`, with `analyze` for a design-system report), library and theme builder templates and which one applies (`list-theme-templates`, `get-theme-template`, `resolve-theme-template`), dynamic tags (`list-dynamic-tags`), Elementor 4 global classes and variables (`list-global-classes`, `list-global-variables`, with `usage` for the posts using each), the Elementor version (`detect-elementor-version`) and each addon pack's module states (`get-{suite}-modules` on the theme tools). A `build-page` dry run of the `elementor` dialect also works on every site: it composes and checks the page, writes nothing and notes that building it is part of WPMCP Pro. Every Elementor write (element tree edits, kit and global style writes, templates, popups, dynamic tag bindings, classes and variables, and the `elementor` build itself) is Pro.

Snapshot_Store itself has no licence check: `Snapshot_Store::history_limit()` returns the same flat cap (`DEFAULT_HISTORY_LIMIT`, 20) in every build, and the `wpmcp_snapshot_history_limit` filter raises or lowers it for free on any site (any whole number of 1 or more; a non-numeric or out-of-range return falls back to 20, since 0 would let the snapshots table grow without bound). A site that upgrades with a history deeper than the cap keeps it: the existing depth is recorded once as a floor and held until the owner sets the filter or acknowledges the admin notice, and pruning never deletes more than `PRUNE_BATCH_LIMIT` rows per write. The self-hosted Pro build lifts the cap to unlimited through that same filter (`WPMCP\Pro\Snapshot_History`, registered only while the licence is active), and if a licence that was active ends, the depth the site has then is held as the same floor so a lapse never deletes history. Pro is sold through [Freemius](https://freemius.com/) at [wpmcp-pro.com](https://wpmcp-pro.com/) and adds Elementor deep editing, the forms adapter pack, and priority support. The Pro gate (`WPMCP\Pro\Gate`) checks the Freemius licence; without an active licence or trial, or when the SDK is absent, the plugin runs as the free build.

Freemius consent is an explicit, default-off opt-in: `anonymous_mode` is `false` (see `WPMCP\Freemius\Bootstrap::config()`), so the SDK ships its stock connect screen with the Skip link intact (`enable_anonymous` is pinned `true` for that reason), and nothing is sent until someone affirmatively opts in. Because the config nests Freemius under the plugin's own top-level `wpmcp` menu, `override_exact` is pinned `true` as well: without it the SDK's activation-mode takeover removes the whole wpmcp menu and its submenus on every admin screen until the opt-in is answered. The activation URL is `admin.php?page=wpmcp`, the History page, so that one screen shows the connect page until the opt-in is answered or skipped; every other wpmcp submenu stays reachable meanwhile.

This applies to the self-hosted zip only. The WordPress.org build carries no licensing SDK at all: `scripts/flavors/wporg/strip.php` removes `src/Freemius` and `scripts/build-wporg-release.sh` composer-removes `freemius/wordpress-sdk`, with build gates that fail if either survives.

Credentials are already wired: `wpmcp.php` defines `WPMCP_FS_ID` and `WPMCP_FS_PUBLIC_KEY`, and the SDK arrives through composer (`freemius/wordpress-sdk`, found by `Bootstrap::locate_sdk()` at `vendor/freemius/wordpress-sdk/start.php`). The connect-screen icon is pinned to `assets/wpmcp-icon.svg`, so `scripts/build-release.sh` stages `assets/` alongside `src/` and fails the build if any `assets/` path referenced from `src/` is missing from the zip.
