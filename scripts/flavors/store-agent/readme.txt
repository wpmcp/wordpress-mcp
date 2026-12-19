=== {{EDITION_NAME}} ===
Contributors: fahdi
Tags: ecommerce, mcp, ai, ai agent, store management
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: {{VERSION}}
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let your own AI client edit WooCommerce products, orders and site content over MCP, with a snapshot before each supported write and one-click undo.

== Description ==

{{EDITION_NAME}} turns your store into an MCP (Model Context Protocol) server, built on the WordPress Abilities API and the official MCP Adapter plugin. You connect the AI client you already use, such as Claude, ChatGPT, Cursor, Antigravity or any other MCP client, and it can work on your catalog, your orders and your content. The plugin adds no usage limits and needs no account with us: the AI client and its model are yours.

Every call is authenticated as a WordPress user (an application password, or OAuth when you switch it on) and runs with that user's own capabilities. Each tool checks the capability WordPress requires for the action, so an agent can never do more than the user it signs in as.

= What an agent can do =

* WooCommerce products and variations: create, update, bulk update prices and stock, list low stock, plan and apply a product import, categories
* Coupons: create, update, validate, list, delete (delete is off until you opt in)
* Orders: list, read, change status, add order notes, read a sales summary
* Tax rates: list, create, update, delete
* Posts and pages: create, edit, duplicate, revisions, Gutenberg blocks, block patterns
* Media: upload, sideload an image, update alt text and captions, resize, find unused media
* Menus and classic widgets, categories, tags and other taxonomies, comments and moderation
* Redirects, SEO metadata through Yoast SEO, Rank Math or SEOPress, robots.txt rules and llms.txt
* Read-only site context: site name, address, versions, post types, block types and templates
* Page checks (read): after an edit, get-rendered-html answers up to 10 yes or no questions about the published page (its H1, the title in the browser tab, text that must be there or gone, where a link points) in one small call, each as pass, fail or inconclusive
* Content export and import (WXR) inside the plugin's own uploads folder
* Snapshots, history and undo for each supported write

= What this plugin does not do =

This plugin does not administer your site. A connected AI client cannot install, activate, update, delete or switch plugins or themes, cannot create or change users or roles, cannot change site settings or wp_options values, cannot read or edit files or code, cannot run code or SQL, cannot schedule or run cron events, cannot make or restore backups, cannot switch maintenance mode, and cannot run security scans or change the plugin's own access controls. Those stay with you in wp-admin. An agent that asks for one of those tools by name is told it is not in this plugin.

= Snapshots and undo =

Before each supported write the plugin stores a snapshot of what it is about to change. The History screen lists them, and one click restores a single change or every supported change an agent made in one conversation. The 20 most recent operations are kept (filterable with `wpmcp_snapshot_history_limit`).

Some things cannot be undone, and the tool response says so when it happens:

* Emails and notifications already sent, for example a WooCommerce order status email or a customer note.
* Clearing caches and deleting transients (cache data has no before-image).
* Importing content (the response lists the new post IDs so they can be deleted).
* Writing an export file.
* A permanently deleted comment comes back with a new ID.
* A change that someone edited again afterwards is not overwritten: the undo stops and says why.
* A snapshot older than the retention limit, or one redacted by Tools > Erase Personal Data.

= Safety model =

* A snapshot before each supported write, browsable history and one-click restore
* Destructive actions (permanent deletes, product, coupon and tax rate deletes) are off until you opt in, and need confirmation
* Layered governance: an administrator can switch any tool off, and a connection can be limited to read-only
* An audit log of every tool call

= WPMCP Pro =

This plugin is complete on its own and has no locked features, trials or licence checks. WPMCP Pro is a separate plugin, sold at https://wpmcp-pro.com, for people who want an agent to do administrative work as well: plugin and theme management, users, site settings, files, backups and diagnostics, plus page builder editing (Elementor, Bricks, Divi). Pro is not needed for anything described on this page.

= Privacy =

The plugin collects nothing about you and sends nothing to its author. Activation contacts no server. Its only scheduled task is a daily local cleanup of expired OAuth tokens. Every external service it can reach is listed under External services, and each is contacted only while you or your agent use the specific feature.

Undo snapshots, the audit logs and agent memory stay on your site and take part in Tools > Export Personal Data and Tools > Erase Personal Data (a redacted snapshot can no longer be rolled back).

== External services ==

= Openverse (api.openverse.org), off by default =

The `search-stock-images` and `import-stock-image` tools are switched off until a site administrator turns on "Stock images" under WPMCP > Opt-in operations. When on, a search sends your search terms, the page number and the page size to Openverse, a free library of openly licensed images run by the WordPress project, under a `WPMCP-Stock-Search/1.0` user agent. An import then downloads the one image you picked from its host (see the next entry). Terms of use: https://docs.openverse.org/terms_of_service.html Privacy policy: https://openverse.org/privacy

= Image downloads from allowlisted hosts =

`import-stock-image` and `upload-svg` (with a URL) download the file you picked. The host must be on an allowlist, by default upload.wikimedia.org (Wikimedia Commons, terms: https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use privacy policy: https://foundation.wikimedia.org/wiki/Policy:Privacy_policy), staticflickr.com (Flickr, terms: https://www.flickr.com/help/terms privacy policy: https://www.flickr.com/help/privacy), images.pexels.com (terms: https://www.pexels.com/terms-of-service/ privacy policy: https://www.pexels.com/privacy-policy/) and images.unsplash.com and plus.unsplash.com (terms: https://unsplash.com/terms privacy policy: https://unsplash.com/privacy). The site owner can change the list with the `wpmcp_remote_media_allowed_hosts` filter. Only the file is requested.

= Downloads you point the plugin at =

`sideload-image` and `upload-media` with a URL fetch the file from the address you or your agent give. The plugin never picks the address. `sideload-image` uses WordPress core's media_sideload_image(), whose safe HTTP request refuses private and loopback addresses; `upload-media` accepts public https addresses only and follows no redirects. An administrator can switch either tool off under WPMCP > Abilities.

= The AI provider the site owner configured (WordPress 7.0 and later) =

`sideload-image` with a `prompt` generates the image through WordPress core's AI client, with the provider an administrator connected under Settings > Connectors and that connection's own credentials. This plugin holds no AI key and adds no provider. Nothing is sent when no connected provider can make images. Otherwise the prompt, and the ratio if given, go to that provider, whose own terms and privacy policy apply.

= MCP client metadata documents (the client's own https address) =

Only when OAuth is switched on (it is off by default) and an MCP client signs in with an https address as its client ID. While a signed-in user authorizes that client, the site fetches that one address to read the client's name and allowed redirect addresses. Nothing about your site or users is sent: it is a plain GET under a `WPMCP-OAuth-Client-Metadata/1.0` user agent, private addresses are refused, redirects are not followed, the document is capped at 5 KB and cached. Set the `wpmcp_oauth_cimd_enabled` filter to false to turn this off. The client publisher's own terms and privacy policy apply.

= Requests to this site itself =

The connection self-test calls this site's own MCP address, and `get-rendered-html` fetches one of this site's own pages. Neither contacts a third party.

The JSON documents the plugin serves for MCP discovery name their JSON schema by URL (a `$schema` identifier). That is a label for clients; the plugin never requests it.

== Installation ==

1. Install and activate WooCommerce and the MCP Adapter plugin (by WordPress.org), then this plugin. WordPress offers both when you install it.
2. Open WPMCP > Connection in wp-admin and follow the steps to connect your AI client (Claude, ChatGPT, Cursor, Antigravity or another MCP client).
3. Ask your agent to update a product. WPMCP > History lists the snapshot taken before the write, with one-click restore.

== Frequently Asked Questions ==

= What is MCP? =

The Model Context Protocol is an open standard that lets AI assistants use tools. This plugin exposes your store as a set of MCP tools, each checked against the WordPress capabilities of the user the agent signs in as.

= Which AI clients work? =

Any MCP client: Claude, ChatGPT, Cursor, Antigravity and others. You use your own client and your own subscription or API key with it; this plugin adds no usage limits.

= Can an agent install plugins or change my settings? =

No. This plugin has no tools for plugins, themes, users, site settings, files, code, cron or backups. Those tasks stay in wp-admin.

= What if my AI client skips permission prompts? =

The plugin asks before destructive actions, through the client's confirmation prompt or by refusing until the agent passes confirm:true. A client set to skip its own prompts also skips those confirmations, so keep them on.

= Does this replace my backup plugin? =

No. Snapshots are per-change undo points, not site backups. Keep your backup solution.

== Changelog ==

= {{VERSION}} =
* First release on WordPress.org: WooCommerce products, variations, coupons, tax rates and orders, site content, media, menus, SEO metadata, and the snapshot and undo safety core.

== Upgrade Notice ==

= {{VERSION}} =
First release.
