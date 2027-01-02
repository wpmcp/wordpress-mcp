=== Safe MCP for WooCommerce ===
Contributors: fahdi
Tags: ecommerce, mcp, ai, ai agent, automation
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: {{VERSION}}
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI agents run your WooCommerce store over MCP, from products and orders to content. A snapshot before each supported write, one-click rollback after.

== Description ==

Safe MCP for WooCommerce turns your store into an MCP (Model Context Protocol) server, built on the official WordPress Abilities API. Connect Claude, Cursor, or any MCP client and let an AI agent manage products, look after orders, and edit your store's pages and content.

The difference: **a snapshot before each supported write.** A wrong bulk price update, a bad product edit, a page the agent got wrong: each is one click from undone in the History screen. The few changes that cannot be undone are listed, and each says so in its response.

= Safety model =

* Automatic snapshot before each supported write, with browsable history and one-click restore
* Session rollback: undo the supported writes an agent made in one conversation
* Layered governance where permissions can only be narrowed, never widened
* Full audit log of every tool call
* No remote code execution tools of any kind in this plugin
* No file browser or editor, no SQL console and no code snippets

= What agents can do =

* Products: create, update, delete, list, bulk update, categories, stock and pricing, variations, low-stock reports, and bulk product imports (planned first, then applied)
* Orders: list, read, update status, add order notes, sales reports
* Coupons: create, update, delete, list, read and validate
* Tax rates: list, create, update, delete
* Store content: pages, posts, Gutenberg blocks, menus, media
* SEO metadata through Yoast SEO, Rank Math, or SEOPress
* Site context, diagnostics, exports, and scheduled maintenance
* Page checks (read): after an edit, get-rendered-html answers up to 10 yes or no questions about the published page (its H1, the title in the browser tab, text that must be there or gone, where a link points) in one small call, each as pass, fail or inconclusive
* Media library work, including stock image search and import
* Security scans, performance analysis, and plugin/theme installs and updates from WordPress.org
* A snapshot before each supported write, one-click restore, and an audit log of every tool call

= What this plugin does not do =

It has no tool to read, list, search, write, edit, delete or quarantine files, run SQL or write database rows directly, search and replace across the whole site, store or create code snippets, move a site to or from another server, restore the whole site from a backup archive, reinstall core files, or rewrite wp-config.php. An agent that asks for one of those tools by name is told it is not in this build.

= Looking for more? =

This plugin is complete for WooCommerce stores. The full WPMCP plugin adds more integrations, and WPMCP Pro adds page-builder editing (Elementor, Bricks, Divi) and custom widget and block building: https://wpmcp-pro.com

= Privacy =

The plugin collects nothing about you and sends nothing to the author. Its only scheduled task is a daily local cleanup of expired OAuth tokens; nothing on the schedule ever makes a network request, and neither does activation. Every host it can reach is listed under "External services" below, and each request happens only while you or your agent are running the specific ability that needs it, except, with OAuth switched on, the client metadata document fetch described below, which runs while an MCP client signs in.

This plugin keeps copies of site data it needs to work: undo snapshots of what an agent changed (which can include users, comments, orders and form entries), the request and governance audit logs, agent memory and the content search index. All of it stays on your site, and all of it takes part in WordPress's own personal data tools: Tools > Export Personal Data lists a person's records from each store, and Tools > Erase Personal Data redacts them from undo snapshots (a redacted snapshot can no longer be rolled back, and says so), anonymizes them in the logs and deletes the memory and index entries that hold them. WPMCP's erasure runs after your other plugins' own, so their copies in WPMCP's snapshots are covered too. Site backup archives made by WPMCP are full database copies and are left unchanged; the erasure says so when any exist.

== External services ==

= WordPress.org core checksums API (api.wordpress.org) =

Used by the `scan-security` ability to compare this site's core files against the official checksums for its version, so modified core files can be reported. It is contacted only when an administrator or an agent runs it. What is sent: the WordPress version and the site locale, under a `WPMCP-Security-Scanner/1.0` user agent. No content and no personal data. Privacy policy: https://wordpress.org/about/privacy/

= WordPress.org plugin directory API, abandoned-plugin check (api.wordpress.org) =

The same `scan-security` ability also asks the plugin directory whether any of your active plugins has been closed, so an abandoned plugin can be reported. What is sent: the directory slug of each active plugin it looks up (a capped number per run, then cached), through WordPress core's own `plugins_api()`. Core sends its standard user agent with those requests, which contains the WordPress version and this site's address. Privacy policy: https://wordpress.org/about/privacy/

= WPVulnerability database (www.wpvulnerability.net) =

Used by the `scan-security` ability when it is run with `vulnerabilities:true`, and only then, to look up WordPress core, each installed plugin and each installed theme in this free, public vulnerability database. It needs no API key and no account. What is sent: the WordPress version (for core) and each plugin or theme slug, nothing else. Your plugin and theme versions and your site address are not sent: versions are compared on this site, and requests go out under a `WPMCP-Security-Scanner/1.0` user agent with redirects off. Answers are cached on this site for a day (filterable with `wpmcp_vulnerability_cache_ttl`), so a repeat scan sends nothing, and a lookup that fails is reported as unchecked rather than clean. The service states that it stores no request data. Terms: https://www.wpvulnerability.com/license/ Privacy policy: https://www.wpvulnerability.com/privacy/

= WordPress.org plugin and theme directory (api.wordpress.org, downloads.wordpress.org) =

Used by the `search-plugins`, `get-plugin-info`, `install-plugin`, `update-plugin`, `search-themes`, `install-theme` and `update-theme` abilities, only when you or your agent run one of them. What is sent to api.wordpress.org: your search terms, or the directory slug of the plugin or theme in question, through core's `plugins_api()` and `themes_api()`, with core's standard user agent (WordPress version and this site's address). Installs and updates then download the package archive from downloads.wordpress.org. Only directory slugs are accepted; these abilities cannot be pointed at an arbitrary zip URL. `manage-updates` with type=core downloads the WordPress package that core's own update check offered, from downloads.wordpress.org. Privacy policy: https://wordpress.org/about/privacy/

= WordPress.org language packs (api.wordpress.org, downloads.wordpress.org) =

Used by the `update-settings` ability when it sets `WPLANG` to a locale that is not installed yet, and only then. It fetches the list of available core translations for this WordPress version from api.wordpress.org through core's `translations_api()`, then downloads that one locale's core language pack from downloads.wordpress.org through core's language pack upgrader, with core's standard user agent (WordPress version and this site's address). A locale that is already installed sends nothing. Privacy policy: https://wordpress.org/about/privacy/

= Openverse (api.openverse.org) =

Used by the `search-stock-images` ability. Openverse is the default provider, used whenever no other provider is named, and needs no key or setup, so it is not opt-in: it is contacted only when you or an agent run that search, and running it is what sends the request. What is sent: your search terms, the page number and the results-per-page count, under a `WPMCP-Stock-Search/1.0` user agent. No key and no account are required. Terms of use: https://openverse.org/terms Privacy policy: https://openverse.org/privacy

= Pexels (api.pexels.com) =

Used by the `search-stock-images` ability when the Pexels provider is chosen, which requires you to save a Pexels API key first. What is sent: your search terms, paging, your own API key in the Authorization header, and a `WPMCP-Stock-Search/1.0` user agent. Licence terms for the returned images live at https://www.pexels.com/license/ Terms of use: https://www.pexels.com/terms-of-service/ Privacy policy: https://www.pexels.com/privacy-policy/

= Unsplash (api.unsplash.com) =

Used by the `search-stock-images` ability when the Unsplash provider is chosen, which requires you to save an Unsplash API key first. What is sent: your search terms, paging, your own API key in the Authorization header, and a `WPMCP-Stock-Search/1.0` user agent. Licence terms for the returned images live at https://unsplash.com/license Terms of use: https://unsplash.com/terms Privacy policy: https://unsplash.com/privacy

= Image and SVG downloads from allowlisted hosts =

`import-stock-image` and `upload-svg` download the file you picked. The download target must be on an allowlist, which by default is images.pexels.com, images.unsplash.com and plus.unsplash.com (Pexels and Unsplash, above), upload.wikimedia.org (Wikimedia Commons, terms: https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use privacy policy: https://foundation.wikimedia.org/wiki/Policy:Privacy_policy) and staticflickr.com (Flickr, terms: https://www.flickr.com/help/terms privacy policy: https://www.flickr.com/help/privacy), each matched on the host itself or a subdomain of it. The site owner can widen or narrow that list with the `wpmcp_remote_media_allowed_hosts` filter. Nothing but the file is requested; the request carries WordPress's standard user agent, which contains the WordPress version and this site's address.

= Downloads you point the plugin at yourself (any host) =

`sideload-image` hands the URL you or your agent supply to WordPress core's `media_sideload_image()`, so it can fetch an image from any host on the internet. It is not restricted by the allowlist above, and the destination is whatever you asked for; the plugin never picks one. Disable the ability in the WPMCP ability grid if you do not want that reach. As with any core download, the request carries WordPress's standard user agent.

= The AI provider the site owner configured (WordPress 7.0+) =

`sideload-image` with a `prompt` generates the image through WordPress core's AI client, with whichever provider and image model an administrator connected under Settings > Connectors and that connection's own credentials. This plugin holds no AI key and adds no provider. Nothing is sent when AI is disabled or no connected provider can make images. Otherwise the prompt, and the ratio if given, go to that provider; the image comes back as data, or is downloaded from the provider's https link with private addresses and redirects refused. That provider's own terms and privacy policy apply.

= Pages you ask the plugin to measure =

`analyze-performance` fetches the URL you give it so it can measure the response. It is normally this site's own address. Private, loopback and reserved addresses are refused and redirects are not followed. Nothing is sent beyond an ordinary GET and a `WPMCP-Performance-Analyzer/1.0` user agent.

= MCP client metadata documents (the client's own https URL) =

Used only when OAuth is switched on (it is off by default) and an MCP client signs in with an https URL as its client ID, a Client ID Metadata Document. While a signed-in user authorizes that client, this site fetches that one URL to read the client's name and allowed redirect addresses. Nothing about your site or its users is sent: it is a plain GET under a WPMCP-OAuth-Client-Metadata/1.0 user agent. Private, loopback and reserved addresses are refused, redirects are not followed, the document is capped at 5 KB, and it is cached per its Cache-Control header (an hour by default), so a repeat sign-in sends nothing. Set the wpmcp_oauth_cimd_enabled filter to false to turn this off, or require approval of new clients on the WPMCP Connection screen. The client's publisher's own terms and privacy policy apply to the document it hosts.

= Loopback requests to this site itself =

The connection self-test calls this site's own REST route, and `scan-security` fetches this site's front page to read its security headers. Both are requests to your own server, not calls to any third party. With `checks:["compromise"]`, `scan-security` also fetches up to three of this site's pages as a browser, as a search crawler (a Googlebot user agent) and with a www.google.com Referer header, to spot content shown only to search engines, and sends HEAD requests for backup or dump files it finds in public folders. Nothing is sent to www.google.com: the Referer is only a header on the request to your own site.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Open the WPMCP admin menu and follow the connection wizard to pair your MCP client (Claude Code, Claude Desktop, Cursor, and others).
3. Ask your agent to update a product. The History screen lists the snapshot taken before each supported write, with one-click restore.

== Frequently Asked Questions ==

= What is MCP? =

The Model Context Protocol is an open standard that lets AI assistants use tools. This plugin exposes your store as a set of MCP tools so agents can operate it safely.

= Can the AI destroy my store? =

It takes a snapshot before each supported write, and this build ships no code-execution, file-writing or raw database tools at all. History gives one-click restore, and you can roll back the supported writes of an entire agent session.

= What if my AI client skips permission prompts? =

This plugin asks before destructive actions: through your MCP client's confirmation prompt when the client supports one, otherwise by refusing until the agent passes confirm:true. A client set to skip its own permission prompts (for example Claude Code started with --dangerously-skip-permissions, or any auto-approve mode) also skips those WPMCP confirmations, because it answers them itself without asking you. Actions that cannot be undone are never confirmed through the client: they run only when the agent's own call carries confirm:true, and the refusal says exactly what that will do. Keep permission prompts on when an agent can reach those tools.

= Does this replace my backup plugin? =

No. Snapshots are fine-grained, per-operation undo, not full-site backups. Keep your backup solution.

= Where are site backup archives stored? =

In wp-content/uploads/wpmcp-site-backups by default, behind a deny rule that Apache honours. On nginx and other servers that ignore .htaccess, define WPMCP_BACKUP_DIR in wp-config.php with a folder outside the web root, for example define( 'WPMCP_BACKUP_DIR', '/home/example/wpmcp-backups' ); archives then go to its wpmcp-site-backups subfolder, and archives made earlier are moved there after the next backup. This build makes and manages these archives but has no tool to restore one over the site; restore an archive with your host's tools. When the folder is under the web root, trigger-backup and get-backup-status request a test file placed in it from this site's own URL (at most once a day) and warn on the Dashboard if the server returns it; get-backup-status reports the folder in use and the last result.

= How is this different from the full WPMCP plugin? =

Same safety core, same snapshot engine, scoped to what a WooCommerce store needs. If you later want more integrations, the full plugin replaces this one in place; page-builder editing (Elementor, Bricks, Divi) is part of WPMCP Pro.

== Changelog ==

= {{VERSION}} =
Undo fixes: returning connections and images that are used elsewhere.

* Fixed: a connection that comes back after its old undo points were cleared can undo its new changes again.
* Fixed: undoing an import keeps an image that is used elsewhere on the site, and tells you where.
* Changed: find-unused-media looks in many more places, lists images it is not sure about separately, and reports an error when its search fails.
* Fixed: an empty _meta added by another plugin no longer breaks a tool's entry in the tool list.

= 2.11.0 =
* No changes for stores. The news is in tools this edition does not include.

= 2.10.0 =
Fixes a bug where a change aimed at a post revision could reach the live post, and adds deleting old undo points and faster tool lists.

* Fixed: tools that change a post refuse the id of a revision or autosave and name the post to use. Before, some changes aimed at a revision also changed the live post, outside the undo point.
* Fixed: undoing an older change that was made on a revision no longer writes over the live post.
* Added: Agent History can delete undo points older than a number of days you choose. It shows how many and how much space first. Only a site manager can do it, never an AI, and nothing is deleted by itself. The undo history size warning and Site Health link to it.
* Changed: listing the tools takes about 14 percent less CPU time.
* Fixed: set-term-meta no longer logs a PHP warning about a missing type.
* Fixed: removing an undo point's backup files never follows a link out of the backup folder.

= 2.8.0 =
Some plugins keep their content in hidden custom fields. You can now open one such field to your AI, on one content type, for reading or for editing. Everything stays closed until you do.

* Added: Hidden fields, under WPMCP > Opt-in operations. A site administrator opens one exact field on one content type, as read only or read and edit, after confirming what it means. Close it again at any time. Changes made on the screen are recorded in the governance audit log. Developers can use the wpmcp_protected_meta_allowlist filter.
* Changed: when an AI asks for a hidden field that is closed, get-post-meta and set-post-meta now say that access is off, where a person can open it, and that AI cannot switch it on. Before, the read came back empty. The full read names the hidden fields it left out, without their values.
* Never opened, whatever the list says: page builder layouts, orders and bookings, the fields WordPress and WPMCP use themselves, and fields whose name says they hold code, a password or key, or personal data. Using an opened field takes an administrator account.
* Added: set-post-meta accepts arrays, numbers and true or false, not only text. Text sent to a hidden field that holds an array is refused unless it is the array as JSON.
* Added: Simple Floating Menu buttons and settings can be edited this way. Each change goes through that plugin's own checks for links, icons, colors and sizes, and can be undone.
* Fixed: set-post-meta refuses the id of a revision and names the post to use. WordPress stored such a value on the live post, and the undo point did not cover it.

= 2.7.0 =
A mistaken undo can now be undone, and the plugin tells you when its undo history takes a lot of database space.

* Added: an undo can be undone. A normal undo first saves the state it replaces and returns a recovery session. If the undo was a mistake, rolling back that session brings the change back, unless somebody edited the item since. File changes, database rows and newly created content are not covered, and the result says so.
* Added: Site Health and an admin notice say when the undo history takes more than 500 MB in the database. Nothing is deleted for you.

= 2.6.0 =
Works with WooCommerce 11.4 and Elementor 4.4.5 without notices, and includes a security update of WordPress's MCP library. No content was lost.

* Fixed: WooCommerce 11.4 no longer shows an admin notice that WPMCP needs an update. WooCommerce asks for version 0.7.2 or later of the MCP Adapter, WordPress's own MCP library, and WPMCP now includes 0.7.4.
* Fixed: no more deprecation line in the debug log when Elementor 4.4.5 is active.
* Security: a connection request over 4 KB is refused. Before, a signed-in user could store a very large one in their own user record and block their own AI connections. No data was exposed. The limit comes from an update to the MCP Adapter, and WPMCP also applies it when another plugin loads an older copy.
* Added: a page snapshot can list which settings each element overrides on tablet and mobile (Elementor and Bricks).

= 2.5.2 =
A fix release. Undo works on a Cornerstone page after someone has viewed it. No content was lost.

* Fixed: a change to a Cornerstone page can be undone after someone has viewed the page. Cornerstone stores the page's generated styles again on a visit, and undo took that for a later edit and refused.

= 2.5.1 =
A fix release. WPBakery post grids that the AI edits now reach visitors, and long WP-CLI sessions keep WordPress's REST routes. No content was lost.

* Fixed: WPBakery: post grids that the AI edits or adds, and grids brought back by a revision restore, now reach visitors. WPBakery serves a grid from a stored copy, which was not refreshed.
* Fixed: in a WP-CLI (stdio) session, rebuilding Elementor CSS could make WordPress's own REST routes answer 404 to call-rest until the session ended. Connections over HTTP were not affected.

= 2.5.0 =
A rewrite of a whole page can be refused when the content changed since the AI read it, and site backups keep the package files that plugins and themes ship.

* New: get-post and get-page return content_hash. update-post and update-blocks accept it as expected_hash and refuse the write, with nothing changed, when the content changed since the AI read it. It is optional, and compares the content only.
* Fixed: site backups left out zip, gz, tar and sql files that belong to a plugin or theme, such as demo content. Each one up to 10 MB is now included; the backup lists the larger ones.
* Fixed: Avada global elements are shared by several pages. Changing one inside a page also changed the other pages, and undo restored only the page. That edit is now refused, with the name of the shared element to edit instead, and page reads mark global elements.
* Fixed: ordinary WP-CLI commands no longer load the MCP server, which saves about 32 MB of memory on a site with Elementor. The commands mcp-adapter, mcp-stdio, eval, eval-file and shell still load it.
* Fixed: a page check that needs PHP's intl extension to compare letters now says so (needs_intl) on a server without it. A Refresh header that only reloads the page, a refresh or base inside a template, an empty base, a byte order mark and the older names for UTF-8 no longer leave a check inconclusive.

= 2.4.2 =
A fix release. An undo that did not finish is no longer recorded as done, and site backups now include every plugin folder.

* Fixed: site backups left out every folder named cache or upgrade, also inside plugins and themes that need them. They are now included. Make a new backup after the update.
* Fixed: an undo that was cut off (a fatal error, a time limit, a stopped server) was marked as done and could not be run again. It can now be repeated.
* Fixed: when the database refused the write of an undo or of a change, the answer said it had worked. It is now an error.
* New: after the update, wp-admin says once if the site has undo points from before 2.4.1, which cannot notice edits made by hand after the AI change.

= 2.4.1 =
A fix release, mostly for undo: undoing an AI change no longer overwrites what a person or a later session changed since, and the undo preview shows what a partial undo would do. Also fixes for scheduled posts and mistyped email addresses.

* Fixed: undo keeps what other people and later AI sessions changed. Undoing an older change to a term, user, comment, redirect, order, webhook, shipping zone or tax rate could put the whole record back over a newer edit without a warning. Each part is now compared first: an edit to the same part makes the undo refuse and name it, and edits to other parts are kept.
* Fixed: undoing a session that created something (a post, page, product, coupon, menu item, image or user) removed it together with changes another session or a person had made to it since. The undo now refuses and says what changed.
* Fixed: undoing a session left behind users, products, variations, coupons and customers the session had created and then edited, or brought back items the same undo had just removed. A created customer who has an order is kept.
* Fixed: the preview of a partial undo (mode non_conflicting) said nothing would be restored. The preview now follows the mode you ask for, and lists what would be restored and what would be skipped. When a partial undo has to skip everything, it says that nothing was restored.
* Fixed: scheduling a post without a date published it at once. It is now refused.
* Fixed: a mistyped email address is refused when creating or changing a user, editing a comment or restricting a coupon. It used to be stored with characters removed, which could be another person's address.
* Improved: every list input says what it holds, and an undo by current session also covers posts, media and users the connection created.
* Fixed: the message shown when Application Passwords are unavailable over plain http gives the right reason.

= 2.4.0 =
Page checks: after an edit, an AI app can ask up to 10 yes or no questions about the published page, the title in the browser tab included, and get each answer back as pass, fail or inconclusive in one small call. Also WordPress 7.2 support, and a fix for edits undone with "Verification failed" for users who cannot post unfiltered HTML.

* New: page checks on get-rendered-html. After an edit, an AI app sends up to 10 checks about the page a logged-out visitor receives: h1_equals (the main heading), title_equals (the title in the browser tab, with the site name the theme or SEO plugin adds), text_contains and text_absent (text that must be there or must be gone) and link_equals (where a link with a given text points). Each comes back as pass, fail or inconclusive with a reason, and checks_only leaves the page itself out of the answer, so confirming an edit takes a few hundred bytes instead of the whole page. Nothing uncertain passes: a page that redirects, is over the size cap or cannot be read for sure gives inconclusive.
* Fixed: get-rendered-html reported a page cut at its 1 MB cap as complete. It now says the page was cut.
* Tested with WordPress 7.2 (Tested up to: 7.2).
* Fixed: block edits and template and template part saves by a user without the unfiltered_html capability (authors and contributors, site admins and editors on a multisite network who are not super admins, and every user on a site that sets DISALLOW_UNFILTERED_HTML) were rolled back with "Verification failed; change rolled back" when WordPress only reformatted the saved markup, for example by writing tag attributes in another order. WordPress 7.2's new HTML filtering does that on nearly every save, so on 7.2 almost every such edit was refused. Each write is now checked against what WordPress actually stored, and the content hash returned is that of the stored content, so the next edit chains correctly. A save that would change what the content means is still refused and rolled back.

= 2.3.0 =
A safety release for stores. Order moves that can capture or void a payment are now confirmed by you, not by the AI, read tools describe the fields of their answers, and one chat's changes are undone together. Read "Changed defaults" before upgrading.

New:

* Output schemas: the most used read tools, list-products and list-orders among them, now describe the fields of their answer, so AI apps know what to expect.
* duplicate-post with diff_stage shows what publishing a staged copy would change, and publish_stage reads the page back after publishing and reports any field another plugin changed on the way.
* A write that names no session is recorded under the connection's own session, so one chat's changes are undone together; rollback-session accepts session_id "current".
* Audit rows name the WordPress user and how the app signed in, and the request log names the AI app and the user separately.

Changed defaults:

* Completing, processing, cancelling or refunding an order with update-order-status is now confirmed by you, not by the AI. confirm:true in the AI's call no longer counts. If your AI app can ask you, it shows a Confirm or Decline prompt every time, and the order changes only after you confirm. If it cannot ask, nothing changes: the reply is approval_required with an approval_id, a notice in wp-admin lists the request with Approve and Deny, and the AI repeats the same call with that approval_id within 10 minutes of your approval. An approval is used once and only for that exact call.
* While the install-activation opt-in is off, activate-plugin refuses a plugin that WPMCP itself installed, so installing and then activating in a second call no longer gets around the opt-in. A plugin a person installed activates as before.
* import-content writes post meta only through the same checks as set-post-meta: protected keys are never imported, and for a user without unfiltered_html neither are values WordPress would strip or serialized data.
* Reads follow each post's permissions more closely: a caller who cannot edit a post sees only its public custom fields, and media listings follow the parent post.
* Undoing a profile edit no longer brings back a role changed since, and removes only the keys the edit itself wrote.

Security:

* App registration (OAuth) has a site-wide hourly limit, size limits on the request, the app name and its redirect addresses, and the consent screen labels a name the app chose itself as not verified and warns about an app registered in the last 15 minutes.
* sideload-image fetches through the same guard as other remote images.

= 2.2.2 =
A fix release: Claude Desktop connects again with the downloaded extension, and Agent History is redesigned.

Fixes:

* Claude Desktop could not connect with the downloaded extension; fixed. Download the extension again from WPMCP > Connection after updating. Large answers are no longer cut off, and when a connection fails the extension now says what to fix (wrong application password, no server at the address, a web page instead of the server, or the site unreachable) (#1470).
* Sites with plain permalinks (Settings > Permalinks set to Plain): the address on the Connection screen and in the Claude Desktop extension now works there, so AI apps can connect without pretty permalinks (#1470).

Improvements:

* Agent History is redesigned: each change shows what changed, on which item and as which user, and the AI app when known. Changes are grouped by day with filters (all, can be restored, undone), repeated edits to one item fold into one entry with a Restore for each edit, and Restore shows its progress and reports a failure instead of reloading silently (#1468).

= 2.2.1 =
A fix for BeTheme sites on versions before 27.0: BeBuilder page data is kept where those versions read it.

= 2.2.0 =
A fix and security release. Writes that email customers, move money, run code or switch on site-wide changes now ask first or need the site's opt-in, and reads follow each post's permissions more closely.

Changed defaults:

* update-order-status no longer emails the customer by default. Each email it holds comes back in the reply's follow_up with the exact call that sends it (update-order-status with send_held_email), for the AI to ask you about. Pass notify:true to send WooCommerce's usual customer emails at once. Store emails to the admin still go.
* update-order-status needs confirm:true for a move to processing, completed, cancelled or refunded, because a payment gateway may capture or void a payment on it. Undo restores the status only and sends the customer no email.
* add-order-note with customer_note:true still shows the note to the customer, but emails it only with notify:true; otherwise follow_up offers add-order-note with resend_note.
* schedule-event only queues again an event the site already has, with the exact args it is stored with. To schedule other hooks, list them in the wpmcp_schedule_event_allowed_hooks filter, or open the wpmcp_enable_run_cron_event opt-in.
* install-plugin and install-theme refuse activate: true (opt_in_required, before anything is downloaded) unless the site opts in with add_filter('wpmcp_enable_install_activation', '__return_true'); installing without activating works as before.
* activate-plugin refuses plugins that run PHP entered in wp-admin (Code Snippets, WPCode and similar) and file managers; sites can list more plugins with the wpmcp_code_exec_plugins filter.
* The generic content tools no longer write WPCode snippets. Reads are unchanged. Sites can add other code-carrying post types with the wpmcp_code_store_post_types filter.

Fixes:

* build-page undo: a page that was published or edited after build-page created it is no longer deleted by an undo. The undo refuses with a conflict that says what changed; preview: true shows it (#1445).
* build-page with spec.menu needs the same permission as add-menu-item; a caller without it is refused before anything is written (#1446).
* Revisions and autosaves (get-revision, list-revisions, diff-revisions and get-page with a revision) need permission to edit the post they belong to, as WordPress's own revisions screens do (#1447).

= 2.1.0 =
Undo now checks for later changes before it restores, and sign-in fixes for more AI apps.

Undo history from earlier versions:

* Undo history recorded before 2.1.0 cannot be conflict-checked, so restoring it requires approval in wp-admin; a preview is available. Undo points recorded after the upgrade are conflict-checked.
* The same rule covers any undo point without a recorded fingerprint: a default undo refuses it, preview: true shows what a restore would change, and a WPMCP site manager can approve the restore in wp-admin, with a recovery point saved first. A forced undo that cannot be verified afterwards is reported as incomplete, never as restored (#1438).

Fixes:

* Improved uninstall cleanup on sites using persistent object caching. WPMCP removes identifiable cache entries when data deletion is enabled and limits newly written transients to a maximum lifetime of seven days (#1437).

Undo checks for later changes:

* Before restoring, rollback-operation and rollback-session compare what they would restore with what the operation left, limited to the parts the write changed. A change made since by a person, another plugin or a later operation is a conflict; changes outside those parts are kept. Caches a plugin rebuilds on its own are dropped and rebuilt, never restored backward (#1421, #1432, #1434).
* mode: strict (the default) refuses the whole undo on any conflict with rollback_conflict, and nothing changes. preview: true restores nothing and lists each object with its conflicts. mode: non_conflicting restores only the objects without a conflict and reports partial: true with skipped_conflicts (#1421, #1425).
* An undo holds the mutation locks of every object it restores and is refused while another user holds the WordPress edit lock on a post it would restore (#1427).
* mode: force restores over conflicts only after a site manager approves it in wp-admin; the approval is single use, expires after 10 minutes, and what it overwrites is saved first as a recovery session that can itself be undone (#1430).
* Undoing a theme switch restores and verifies both theme settings (the template and the stylesheet) together, so a partly restored theme is never left behind (#1438).

Connections and sign-in:

* OAuth and MCP client compatibility: dynamic client registration returns the full client information response, tokens are read on CGI and FastCGI hosts, reconnects no longer count against the registration limit, and token writes are safe under parallel requests (#1405). The consent screen refuses a registered value the sanitizer would change (#1384, #1392).
* MCP transport hardening: Origin validation, the OpenID jwks_uri, the PKCE verifier format, the redirect scheme policy, token revocation, and call-tool on a read-only connection (#1417).
* The OAuth client registration rate limit window is capped at 7 days, and a value that is not a positive number falls back to the default of one hour (#1437).

= 2.0.5 =
Fixes from testing: plugin activation next to old autoloaders, sign-in from desktop and terminal apps, clear messages after a connection is removed, and an exact safety speed limit.

Fixes:

* Activating a plugin that bundles an old Composer autoloader (for example Modern Events Calendar Lite 5.21.2) no longer takes the site and the MCP connection down (#1348).
* The safety speed limit (120 actions a minute per user by default) now holds exactly when an AI app sends several calls at once (#1350).
* The Set Term Meta tool's value argument reaches MCP clients as a valid schema on sites with the MCP Adapter plugin 0.7 or later (#1362).

Connections and sign-in:

* OAuth sign-in from desktop and terminal apps that listen on a local port of their own (Claude Code and others) is no longer refused: an app registered for localhost, 127.0.0.1 or [::1] may return on any port of that address (#1351).
* After Revoke, Block or Forget on the Connection screen, the app's next request and token refresh say what happened and name your Connection page and MCP address (#1349).

= 2.0.4 =
Clearer rate limit refusals.

Refusals:

* A call over the safety speed limit gets a clearer refusal: it names the tool that was not run, the limit, how many seconds to wait before retrying, and how a site administrator raises the limit. WPMCP sets no usage caps or credits; the safety speed limit, by default 120 actions a minute per user across all tools, only stops a runaway agent from flooding your site, and site developers can change it with the wpmcp_rate_limit, wpmcp_rate_limit_window and wpmcp_rate_limit_enabled filters (#1344).

= 2.0.3 =
Clear reconnect messages for AI apps and bad-argument refusals that say what to change.

Connections:

* Some AI apps may need to reconnect once after this update. A connection that was revoked, blocked, is still waiting for approval, or that the site no longer knows now holds no usable token, even when a token refresh raced the Revoke, Block or Forget click on the Connection screen. The app is not left guessing: the refusal (401) says what happened and names the exact Connection page of your site and its MCP address, also as connection_url and mcp_url, so you know where to approve, unblock or add it again (#1291).

Refusals:

* A refusal for a bad argument (invalid_args) now carries the standard refusal details, with the reason input_invalid and an action that names the argument to change (#1292).

= 2.0.2 =
Fixes from the 2.0.1 test pass: tighter write safety, clearer refusals and admin fixes.

Safety:

* Write tools refuse an argument they do not declare with invalid_args, naming the unknown key and the allowed ones, before anything is written. Before, an unknown key was ignored, so create-redirect with dry_run: true made a real redirect. Check your calls: for example find-broken-links takes post_types (a list), not post_type (#1271).
* A backup stopped because WPMCP_BACKUP_DIR changed now removes its SQL dump and partial files from the old folder too, instead of leaving them under uploads (#1266).
* update-post (excerpt) and update-media (caption) report sanitized: true and the removed markup when the save strips it, as content and description writes already did (#1262).
* The Connection screen offers Revoke on every OAuth client with a live connection, including clients from dynamic registration, and Forget now also ends the client's tokens (#1276).

Refusals:

* Writing into another user's session is refused with session_not_owned and a clear reason, instead of ability_callback_exception (#1267).
* get-debug-log with source access refuses a missing log with access_log_not_found and a path outside the log folders with access_log_path_not_allowed, and a bad argument with invalid_args (#1269).
* An operation refused for a missing capability carries the standard refusal details (capability_missing, with who can fix it) (#1277).
* A refusal because of one post or object the caller may not reach, such as another user's post, now says object_denied instead of a bare permission error (#1278).

Admin:

* Agent Memory: saving an entry with an empty body or a bad target in wp-admin shows the error and keeps what you entered, instead of silently dropping severity and targets (#1275).

== Upgrade Notice ==

= {{VERSION}} =
Undo fixes for returning connections and images that are used elsewhere.

= 2.11.0 =
No changes for stores. There is no need to update from 2.10.0.

= 2.10.0 =
Fixes a bug where a change aimed at a post revision could reach the live post outside the undo point. Updating is recommended.

= 2.8.0 =
Hidden plugin fields can be opened to AI, one field at a time, by a site administrator. Nothing is open after the update.

= 2.7.0 =
A mistaken undo can be undone, and Site Health warns about a very large undo history.

= 2.6.0 =
Removes the WooCommerce 11.4 notice that WPMCP needs an update, and includes a security update of the MCP library.

= 2.5.2 =
Undo works on Cornerstone pages after someone has viewed them.

= 2.5.1 =
WPBakery post grids that the AI edits now reach visitors, and long WP-CLI sessions keep WordPress's REST routes.

= 2.5.0 =
Backups now include the zip, gz, tar and sql files of plugins and themes up to 10 MB; make a new backup after the update. A page rewrite can be refused when the page changed since the AI read it.

= 2.4.2 =
An undo that did not finish is no longer recorded as done. Site backups now include plugin folders named cache or upgrade; make a new backup after the update.

= 2.4.1 =
Undoing an AI change to an order, product, coupon or other store record no longer overwrites what a person or a later session changed since, and the undo preview matches the undo.

= 2.4.0 =
Page checks: an AI app can confirm an edit on the published page (heading, browser tab title, text, links) in one small call. WordPress 7.2 support, and a fix for edits rolled back with "Verification failed" for users without unfiltered_html.

= 2.3.0 =
Changed defaults: you, not the AI, confirm order moves that can capture or void a payment, and activating a plugin the AI installed needs the install-activation opt-in. Read the changelog before upgrading a store.

= 2.2.2 =
Fixes Claude Desktop connections: after updating, download the extension again from WPMCP > Connection. Also fixes connecting on plain permalinks, and redesigns Agent History.

= 2.2.1 =
Fix release for BeTheme before 27.0.

= 2.2.0 =
Fix and security release. Changed defaults: order status changes and customer notes no longer email customers unless asked, paid or closing order statuses need confirmation, and plugin and theme activation on install needs an opt-in. Read the changelog before upgrading a store.

= 2.1.0 =
Undo now checks for later changes first. Undo history recorded before 2.1.0 cannot be conflict-checked, so restoring it requires approval in wp-admin; a preview is available.

= 2.0.5 =
Fixes: activating a plugin with an old Composer autoloader no longer takes the site down, and desktop and terminal apps such as Claude Code can sign in on their own local port.

= 2.0.4 =
Clearer rate limit refusals: they say how long to wait and how an administrator raises the safety speed limit (120 actions a minute by default).

= 2.0.3 =
Some AI apps may need to reconnect once: a connection the site removed, blocked or no longer knows is refused, and the message names your Connection page and MCP address.

= 2.0.2 =
Write tools now refuse arguments they do not declare (find-broken-links takes post_types, not post_type).
