=== WPMCP - MCP Server with Snapshot Undo for AI Agents ===
Contributors: fahdi
Tags: mcp, mcp server, ai agent, automation, undo
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: {{VERSION}}
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn this site into an MCP server for AI agents. It takes a snapshot before each supported write, so you can roll those changes back from History.

== Description ==

WPMCP exposes this site to AI agents over the Model Context Protocol, built on the Abilities API in core 6.9. Pair any MCP client and let an agent build pages, edit content, manage plugins and configure the site.

The difference is the undo. Every mutating operation captures a snapshot before it runs, so a change you did not want is one click away from being reversed on the History screen.

= Safety model =

* A snapshot before each supported write, with a browsable history and one-click restore
* Optional stage-first editing, off by default: one switch for Elementor edits, a second for every change to a published post or page. The AI then edits a staged copy, which it can publish itself
* Session rollback: undo the supported writes an agent made in one conversation
* Six governance layers, each of which can only narrow permissions, never widen them
* An audit log of every tool call and every governance decision
* Scoped identities, so each agent gets exactly the capabilities it needs
* OAuth 2.1 with PKCE, or application passwords

= What agents can do =

Around 180 abilities across content, structure, media and site management:

* Posts, pages, custom post types, taxonomies, menus, users, options
* Block editor: surgical block edits and full page composition
* Elementor widget inspection and global settings reads
* Store, custom field, and SEO plugin integrations, read and write
* Forms, events, donations and memberships, read
* Media library plus stock image search and import
* Page checks (read): after an edit, get-rendered-html answers up to 10 yes or no questions about the published page (its H1, the title in the browser tab, text that must be there or gone, where a link points) in one small call, each as pass, fail or inconclusive
* REST passthrough for anything else: reads, and writes that are off until the site turns them on, need confirm:true and say in their result that they cannot be undone

= Add-on =

A separate add-on plugin, distributed by the author rather than through this
directory, adds Elementor page composition and deep Elementor editing, the
custom widget and block builders, the Bricks and Divi write tools, WP-CLI and
PHP snippet execution, and cloud sync. Nothing in this plugin is locked,
reduced or switched off by it: the add-on's code is not in this download at
all.

= Privacy =

This plugin collects nothing about you and sends nothing to the author. Its
only scheduled task is a daily local cleanup of expired OAuth tokens;
nothing on the schedule ever makes a network request, and neither does
activation. Every host it can reach is listed under "External services"
below, and each request happens only while you or your agent are running the
specific ability that needs it, except the cloud announcements check
described under WPMCP Cloud, which runs only if a cloud connection was
saved, and, with OAuth switched on, the client metadata document fetch
described below, which runs while an MCP client signs in.

WPMCP keeps copies of site data it needs to work: undo snapshots of what an agent changed (which can include users, comments, orders and form entries), the request and governance audit logs, agent memory and the content search index. All of it stays on your site, and all of it takes part in WordPress's own personal data tools: Tools > Export Personal Data lists a person's records from each store, and Tools > Erase Personal Data redacts them from undo snapshots (a redacted snapshot can no longer be rolled back, and says so), anonymizes them in the logs and deletes the memory and index entries that hold them. WPMCP's erasure runs after your other plugins' own, so their copies in WPMCP's snapshots are covered too. Site backup archives made by WPMCP are full database copies and are left unchanged; the erasure says so when any exist.

== External services ==

= Google Geocoding API, WP Go Maps markers (maps.googleapis.com) =

Used only when WP Go Maps is active, the site has opted in to map writes
(`wpmcp_enable_maps_write`) and you or your agent save a marker with an
address but no coordinates through the `wpgomaps-save-markers` operation.
What is sent: that address and the Google Maps API key already saved in WP Go
Maps' own settings, nothing else. No key is configured, no request is made.
WP Store Locator addresses are geocoded through that plugin's own geocoder,
with the provider it is set to. Terms: https://cloud.google.com/maps-platform/terms
Privacy policy: https://policies.google.com/privacy

= WordPress.org core checksums API (api.wordpress.org) =

Used by the `scan-security` ability to compare this site's core files
against the official checksums for its version, so modified core files can
be reported, and by the `incident-response` ability's `quarantine-file`
action for a file in wp-admin, wp-includes or the install root, so a core
file is never quarantined. It is contacted only when an administrator or an
agent runs one of these. What is sent: the WordPress version and the site locale, under
a `WPMCP-Security-Scanner/1.0` user agent. No content and no personal data.
Privacy policy: https://wordpress.org/about/privacy/

= WordPress.org core package, core file reinstall (api.wordpress.org, downloads.wordpress.org) =

Used by the `incident-response` ability, only when you or your agent run its
`reinstall-core-files` action. It fetches the same core checksums as above,
then downloads the official WordPress package for this site's version from
downloads.wordpress.org through core's `download_url()`, with core's standard
user agent (WordPress version and this site's address). Only files matching
the official checksums are written. Privacy policy:
https://wordpress.org/about/privacy/

= WordPress.org plugin directory API, abandoned-plugin check (api.wordpress.org) =

The same `scan-security` ability also asks the plugin directory whether any
of your active plugins has been closed, so an abandoned plugin can be
reported. What is sent: the directory slug of each active plugin it looks up
(a capped number per run, then cached), through WordPress core's own
`plugins_api()`. Core sends its standard user agent with those requests,
which contains the WordPress version and this site's address. Privacy
policy: https://wordpress.org/about/privacy/

= WPVulnerability database (www.wpvulnerability.net) =

Used by the `scan-security` ability when it is run with
`vulnerabilities:true`, and only then, to look up WordPress core, each
installed plugin and each installed theme in this free, public vulnerability database. It needs
no API key and no account. What is sent: the WordPress version (for core)
and each plugin or theme slug, nothing else. Your plugin and theme versions
and your site address are not sent: versions are compared on this site, and
requests go out under a `WPMCP-Security-Scanner/1.0` user agent with
redirects off. Answers are cached on this site for a day (filterable with
`wpmcp_vulnerability_cache_ttl`), so a repeat scan sends nothing, and a
lookup that fails is reported as unchecked rather than clean. The service
states that it stores no request data. Terms:
https://www.wpvulnerability.com/license/ Privacy policy:
https://www.wpvulnerability.com/privacy/

= WordPress.org plugin and theme directory (api.wordpress.org, downloads.wordpress.org) =

Used by the `search-plugins`, `get-plugin-info`, `install-plugin`,
`update-plugin`, `search-themes`, `install-theme` and `update-theme`
abilities, only when you or your agent run one of them. What is sent to
api.wordpress.org: your search terms, or the directory slug of the plugin or
theme in question, through core's `plugins_api()` and `themes_api()`, with
core's standard user agent (WordPress version and this site's address). Installs and updates then
download the package archive from downloads.wordpress.org. Only directory
slugs are accepted; these abilities cannot be pointed at an arbitrary zip
URL. `manage-updates` with type=core downloads the WordPress package that
core's own update check offered, from downloads.wordpress.org. Privacy
policy: https://wordpress.org/about/privacy/

= WordPress.org language packs (api.wordpress.org, downloads.wordpress.org) =

Used by the `update-settings` ability when it sets `WPLANG` to a locale that
is not installed yet, and only then. It fetches the list of available core
translations for this WordPress version from api.wordpress.org through
core's `translations_api()`, then downloads that one locale's core language
pack from downloads.wordpress.org through core's language pack upgrader,
with core's standard user agent (WordPress version and this site's
address). A locale that is already installed sends nothing. Privacy policy:
https://wordpress.org/about/privacy/

= Openverse (api.openverse.org) =

Used by the `search-stock-images` ability. Openverse is the default
provider, used whenever no other provider is named, and needs no key or
setup, so it is not opt-in: it is contacted only when you or an agent run
that search, and running it is what sends the request. What is
sent: your search terms, the page number and the results-per-page count,
under a `WPMCP-Stock-Search/1.0` user agent. No key and no account are
required. Terms of use: https://openverse.org/terms Privacy policy:
https://openverse.org/privacy

= Pexels (api.pexels.com) =

Used by the `search-stock-images` ability when the Pexels provider is
chosen, which requires you to save a Pexels API key first. It is contacted
only when you or an agent run that search. What is sent: your search terms,
the page number, the results-per-page count, your own API key in the
Authorization header, and a `WPMCP-Stock-Search/1.0` user agent. Licence
terms for the returned images live at https://www.pexels.com/license/ Terms
of use: https://www.pexels.com/terms-of-service/ Privacy policy:
https://www.pexels.com/privacy-policy/

= Unsplash (api.unsplash.com) =

Used by the `search-stock-images` ability when the Unsplash provider is
chosen, which requires you to save an Unsplash API key first. It is
contacted only when you or an agent run that search. What is sent: your
search terms, the page number, the results-per-page count, your own API key
in the Authorization header, and a `WPMCP-Stock-Search/1.0` user agent.
Licence terms for the returned images live at https://unsplash.com/license
Terms of use: https://unsplash.com/terms Privacy policy:
https://unsplash.com/privacy

= Image and SVG downloads from allowlisted hosts =

`import-stock-image` and `upload-svg` download the file you picked. The
download target must be on an allowlist, which by default is
images.pexels.com, images.unsplash.com and plus.unsplash.com (Pexels and
Unsplash, above), upload.wikimedia.org (Wikimedia Commons, terms:
https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use privacy policy:
https://foundation.wikimedia.org/wiki/Policy:Privacy_policy) and
staticflickr.com (Flickr, terms: https://www.flickr.com/help/terms privacy
policy: https://www.flickr.com/help/privacy), each matched on the host itself or a
subdomain of it. The site owner can widen or narrow that list with the
`wpmcp_remote_media_allowed_hosts` filter. Nothing but the file is
requested; the request carries WordPress's standard user agent, which
contains the WordPress version and this site's address.

= Downloads you point the plugin at yourself (any host) =

`sideload-image` hands the URL you or your agent supply to WordPress core's
`media_sideload_image()`, so it can fetch an image from any host on the
internet. It is not restricted by the allowlist above, and the destination
is whatever you asked for; the plugin never picks one. Disable the ability
in the WPMCP ability grid if you do not want that reach. As with any core
download, the request carries WordPress's standard user agent.

= The AI provider the site owner configured (WordPress 7.0+) =

`sideload-image` with a `prompt` generates the image through WordPress
core's AI client, with whichever provider and image model an administrator
connected under Settings > Connectors and that connection's own
credentials. This plugin holds no AI key and adds no provider. Nothing is
sent when AI is disabled or no connected provider can make images.
Otherwise the prompt, and the ratio if given, go to that provider; the
image comes back as data, or is downloaded from the provider's https link
with private addresses and redirects refused. That provider's own terms
and privacy policy apply.

= Pages you ask the plugin to measure =

`analyze-performance` fetches the URL you give it so it can measure the
response. It is normally this site's own address. Private, loopback and
reserved addresses are refused and redirects are not followed. Nothing is
sent beyond an ordinary GET and a `WPMCP-Performance-Analyzer/1.0` user
agent.

= MCP client metadata documents (the client's own https URL) =

Used only when OAuth is switched on (it is off by default) and an MCP client
signs in with an https URL as its client ID, a Client ID Metadata Document.
While a signed-in user authorizes that client, this site fetches that one
URL to read the client's name and allowed redirect addresses. Nothing about
your site or its users is sent: it is a plain GET under a
WPMCP-OAuth-Client-Metadata/1.0 user agent. Private, loopback and reserved
addresses are refused, redirects are not followed, the document is capped at
5 KB, and it is cached per its Cache-Control header (an hour by default), so
a repeat sign-in sends nothing. Set the wpmcp_oauth_cimd_enabled filter to
false to turn this off, or require approval of new clients on the WPMCP
Connection screen. The client's publisher's own terms and privacy policy
apply to the document it hosts.

= Loopback requests to this site itself =

The connection self-test calls this site's own REST route, `scan-security`
fetches this site's front page to read its security headers, and the
analytics abilities call this site's own URL. These are requests to your own
server. The analytics abilities read data through Google Site Kit's REST
routes when that plugin is active and already connected, or from the stats
plugin the site runs: Independent Analytics, Burst Statistics and WP
Statistics from their own tables on this site, MonsterInsights and Jetpack
through their own reporting code, which uses the account that plugin is
already connected to. This plugin holds no analytics credentials of its own
and talks to no analytics provider directly.

With `checks:["compromise"]`, `scan-security` also fetches up to three of
this site's pages as a browser, as a search crawler (a Googlebot user agent)
and with a www.google.com Referer header, to spot content shown only to
search engines, and sends HEAD requests for backup or dump files it finds in
public folders. Nothing is sent to www.google.com: the Referer is only a
header on the request to your own site.

= WPMCP Cloud (only if a cloud connection was saved elsewhere) =

This build ships no tool that can connect to the author's optional cloud
service, but it keeps the announcements feed, which reads a cloud URL and
API key if one was saved earlier by the separate add-on plugin on this site.
Only then, when an administrator opens a WPMCP admin screen, it fetches
notices from that saved URL, at most once a day, or once an hour after a
failed fetch. What is sent: a GET request for /announcements with your saved
API key in the Authorization header; no site content. With no saved
connection, nothing is sent. Terms: https://wpmcp-pro.com/terms.html
Privacy policy: https://wpmcp-pro.com/privacy.html

== Installation ==

1. Install and activate the plugin.
2. Open the WPMCP menu and follow the connection wizard to pair your MCP client.
3. Ask your agent to build something, then open the History screen: it lists the snapshot taken before each supported write, with one-click restore.

== Frequently Asked Questions ==

= What is MCP? =

The Model Context Protocol is an open standard that lets AI assistants use tools. This plugin exposes the site as a set of MCP tools so an agent can operate it.

= Can an agent destroy my site? =

It takes a snapshot before each supported write, with one-click restore from History, and you can roll back the supported writes of a whole agent session. This build contains no code-execution tools at all. It can store PHP snippets as text for review (inactive, never run), but nothing in this build executes or activates them.

= What if my AI client skips permission prompts? =

WPMCP asks before destructive actions: through your MCP client's confirmation prompt when the client supports one, otherwise by refusing until the agent passes confirm:true. A client set to skip its own permission prompts (for example Claude Code started with --dangerously-skip-permissions, or any auto-approve mode) also skips those WPMCP confirmations, because it answers them itself without asking you. Actions that cannot be undone, and the Wordfence IP block, unblock and scan issue ignore operations, are never confirmed through the client: they run only when the agent's own call carries confirm:true, and the refusal says exactly what that will do. Keep permission prompts on when an agent can reach those tools.

= Does this replace my backup plugin? =

No. Snapshots are fine-grained, per-operation undo, not full-site backups. Keep your backup solution.

= Where are site backup archives stored? =

In wp-content/uploads/wpmcp-site-backups by default, behind a deny rule that Apache honours. On nginx and other servers that ignore .htaccess, define WPMCP_BACKUP_DIR in wp-config.php with a folder outside the web root, for example define( 'WPMCP_BACKUP_DIR', '/home/example/wpmcp-backups' ); archives then go to its wpmcp-site-backups subfolder, and archives made earlier are moved there after the next backup. When the folder is under the web root, trigger-backup and get-backup-status request a test file placed in it from this site's own URL (at most once a day) and warn on the Dashboard if the server returns it; get-backup-status reports the folder in use and the last result.

= Which clients work? =

Any MCP client, over OAuth 2.1 or application passwords.

= Does it need an account or a key? =

No. Nothing here requires registration. Stock image search with Pexels or Unsplash needs an API key from those services, which you supply; the Openverse provider needs nothing.

== Changelog ==

= {{VERSION}} =
Closes more private data in the database tools, and fixes undo for linked translations, returning connections and shared images.

* Changed, may affect you: the query tool no longer reads customer names, emails, phone numbers, addresses, notes and IP addresses from the WooCommerce order tables, the email, IP address and browser of comment authors, WooCommerce sessions, or hidden fields (names that start with an underscore) of orders, order items, terms and comments, unless a site administrator switches that on under WPMCP > Opt-in operations. Totals, dates, status and other fields still work when the query names the columns instead of using a star. The row tools and the database search and replace leave the same values out.
* Changed: the query tool, row tools and search and replace never show WooCommerce API keys, webhook secrets, saved payment tokens or signup activation keys.
* Security: the checks of the query tool also cover database views, stored functions and copied tables, and the row tools no longer write to views. Updating is recommended.
* Changed: search and replace no longer searches or changes options that hold passwords, keys or tokens, and says so.
* Fixed: undoing a link between translations puts back every post it changed, not only the first.
* Fixed: a connection that comes back after its old undo points were cleared can undo its new changes again.
* Fixed: undoing an import keeps an image that is used elsewhere on the site, and tells you where.
* Changed: find-unused-media looks in many more places, lists images it is not sure about separately, and reports an error when its search fails.
* Fixed: an ability of another plugin, called with the id of a revision, no longer changes the live post's fields. The refusal names the post to use.
* Fixed: an empty _meta added by another plugin no longer breaks a tool's entry in the tool list.

= 2.11.0 =
Text changes inside Elementor pages, and stricter rules for hidden fields.

* Changed, may affect you: the query tool no longer reads the values of hidden fields of posts (names that start with an underscore) unless a site administrator switches that on under WPMCP > Opt-in operations. This includes WooCommerce prices, stock and SKUs and SEO fields: the product and SEO tools still read those. Field names, counts and lookups of other fields work as before. update-rows and delete-rows hide the same values, and the database search and replace leaves these fields out and says so.
* Changed: get-change-set hides the same values. Returning a whole change set for another site is refused while it carries such a field, until an administrator switches it on or opens the field. Page layouts, featured images and other fields are not affected, and applying a change set from its file works as before.
* Fixed: the query tool's check on option values also covers a few unusual ways to write the same read.
* Added: find-replace-content can change visible text inside Elementor pages. It shows every match first, leaves links and images inside the text alone, skips pages edited since, and one undo takes back the whole run.
* Fixed: when the database fails in the middle of a find and replace, the changed page keeps its undo point.
* Added: Code Snippets: AI can create and edit HTML snippets, and CSS and JavaScript snippets with Code Snippets Pro. Off until you allow script code, always created inactive, with undo. Undo also restores a snippet's own switches and refreshes its generated files.

= 2.10.0 =
Fixes a bug where a change aimed at a post revision could reach the live post, and adds three things: resending a logged email, deleting old undo points, and faster tool lists.

* Fixed: tools that change a post refuse the id of a revision or autosave and name the post to use. Before, an SEO change or a delete aimed at a revision also changed the live post, outside the undo point.
* Fixed: undoing an older change that was made on a revision no longer writes over the live post.
* Added: email logs can send one logged email again to the people it first went to (WP Mail Logging, Check and Log Email, Email Log). It is off until an administrator switches it on under WPMCP > Opt-in operations. It asks for confirmation, sends at most 5 an hour, leaves out Cc, Bcc and attachments, and refuses email that looks like it holds a password, a code or a one-time link. A sent email cannot be undone.
* Added: Agent History can delete undo points older than a number of days you choose. It shows how many and how much space first. Only a site manager can do it, never an AI, and nothing is deleted by itself. The undo history size warning and Site Health link to it.
* Changed: listing the tools takes about 14 percent less CPU time.
* Changed: find-replace-content refuses the whole call when a revision id is in post_ids. Before, it skipped it silently.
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
A second Stage-first switch covers every published post and page, a rewrite of a whole page can be refused when the content changed since the AI read it, and backups keep the package files that plugins and themes ship.

* New: Stage-first for posts and pages, a second switch under WPMCP > Opt-in operations, off by default. With it on, tools refuse to change a published or scheduled post or page directly: content, title, address, custom fields, terms, page CSS, status, trash and delete. The AI edits a staged copy, checks it with diff_stage and publishes it with publish_stage. It can publish the copy itself, so ask it to wait if you want to look first. The address, date, status and deletion are left to a person in wp-admin. Other post types, sticky posts and reading settings, shared terms, images, menus and templates, WP-CLI, PHP execution, file edits and backup restores are not covered.
* New: get-post and get-page return content_hash. update-post and update-blocks accept it as expected_hash and refuse the write, with nothing changed, when the content changed since the AI read it. It is optional, and compares the content only.
* Fixed: site backups left out zip, gz, tar and sql files that belong to a plugin or theme, such as demo content. Each one up to 10 MB is now included; the backup lists the larger ones and a restore with files warns about them.
* Fixed: Avada global elements are shared by several pages. Changing one inside a page also changed the other pages, and undo restored only the page. That edit is now refused, with the name of the shared element to edit instead, and page reads mark global elements.
* Fixed: ordinary WP-CLI commands no longer load the MCP server, which saves about 32 MB of memory on a site with Elementor. The commands mcp-adapter, mcp-stdio, eval, eval-file and shell still load it.
* Fixed: a page check that needs PHP's intl extension to compare letters now says so (needs_intl) on a server without it. A Refresh header that only reloads the page, a refresh or base inside a template, an empty base, a byte order mark and the older names for UTF-8 no longer leave a check inconclusive.

= 2.4.2 =
A fix and security release. Restoring a backup with files no longer removes plugin code, an undo that did not finish is no longer recorded as done, and backup files are checked more strictly before a restore.

* Security: restoring a backup now accepts only the kinds of statements that a WPMCP backup contains. Update before you restore a backup file that somebody else gave you.
* Fixed: restoring a backup with files could stop the site. Backups left out every folder named cache or upgrade, also inside plugins and themes, and the restore then removed that code (Elementor, for example). Backups now keep those folders. Backups made by older versions restore safely too: files they left out are kept from the site itself, and the restore lists them. Restoring only the database, the default, was not affected.
* Fixed: an undo that was cut off (a fatal error, a time limit, a stopped server) was marked as done and could not be run again. It can now be repeated.
* Fixed: when the database refused the write of an undo or of a change, the answer said it had worked. It is now an error.
* New: after the update, wp-admin says once if the site has undo points from before 2.4.1, which cannot notice edits made by hand after the AI change.
* Fixed: the Stage-first texts now say that the switch covers Elementor edits only, and that the AI can publish the copy itself.

= 2.4.1 =
A fix release, mostly for undo: undoing an AI change no longer overwrites what a person or a later session changed since, and the undo preview shows what a partial undo would do. Also fixes for scheduled posts, mistyped email addresses, ACF and Stage-first.

* Fixed: undo keeps what other people and later AI sessions changed. Undoing an older change to a term, user, comment, redirect, order, webhook, shipping zone or tax rate could put the whole record back over a newer edit without a warning. Each part is now compared first: an edit to the same part makes the undo refuse and name it, and edits to other parts are kept.
* Fixed: undoing a session that created something (a post, page, product, coupon, menu item, image or user) removed it together with changes another session or a person had made to it since. The undo now refuses and says what changed.
* Fixed: undoing a session left behind users, products, variations, coupons and customers the session had created and then edited, or brought back items the same undo had just removed. A created customer who has an order is kept.
* Fixed: the preview of a partial undo (mode non_conflicting) said nothing would be restored. The preview now follows the mode you ask for, and lists what would be restored and what would be skipped. When a partial undo has to skip everything, it says that nothing was restored.
* Fixed: scheduling a post without a date published it at once. It is now refused.
* Fixed: a mistyped email address is refused when creating or changing a user, editing a comment or restricting a coupon. It used to be stored with characters removed, which could be another person's address.
* Fixed: every ACF write now takes the same checks. Names that are not ACF fields are refused by the acf-write update-fields operation too (it used to write them as plain post meta), limits and types are checked inside groups, repeater rows and flexible layouts, and text where a group or row belongs is refused.
* Fixed: with Stage-first on, an AI app could unpublish or trash a live Elementor page, edit it and publish it again. That is now refused. Stage-first covers Elementor edits; the readme now says so.
* Improved: every list input says what it holds, get-widget-schema shows how to write links, images, sizes and attributes of atomic widgets, list-widgets filters by atomic, and tools that need WooCommerce, ACF or Elementor stay off the tool list while that plugin is inactive.
* Fixed: the message shown when Application Passwords are unavailable over plain http gives the right reason.
* Fixed: when Elementor cannot render a page an AI app is reading, a widget list read later in the same request no longer shows extra tablet and mobile controls.

= 2.4.0 =
Page checks: after an edit, an AI app can ask up to 10 yes or no questions about the published page, the title in the browser tab included, and get each answer back as pass, fail or inconclusive in one small call. Also WordPress 7.2 support, and a fix for edits undone with "Verification failed" for users who cannot post unfiltered HTML.

* New: page checks on get-rendered-html. After an edit, an AI app sends up to 10 checks about the page a logged-out visitor receives: h1_equals (the main heading), title_equals (the title in the browser tab, with the site name the theme or SEO plugin adds), text_contains and text_absent (text that must be there or must be gone) and link_equals (where a link with a given text points). Each comes back as pass, fail or inconclusive with a reason, and checks_only leaves the page itself out of the answer, so confirming an edit takes a few hundred bytes instead of the whole page. Nothing uncertain passes: a page that redirects, is over the size cap or cannot be read for sure gives inconclusive.
* Fixed: get-rendered-html reported a page cut at its 1 MB cap as complete. It now says the page was cut.
* Tested with WordPress 7.2 (Tested up to: 7.2).
* Fixed: block edits, template and template part saves and pattern detaches by a user without the unfiltered_html capability (authors and contributors, site admins and editors on a multisite network who are not super admins, and every user on a site that sets DISALLOW_UNFILTERED_HTML) were rolled back with "Verification failed; change rolled back" when WordPress only reformatted the saved markup, for example by writing tag attributes in another order. WordPress 7.2's new HTML filtering does that on nearly every save, so on 7.2 almost every such edit was refused. Each write is now checked against what WordPress actually stored, and the content hash returned is that of the stored content, so the next edit chains correctly. A save that would change what the content means is still refused and rolled back.

= 2.3.0 =
A feature release. ChatGPT can search and fetch your content, an AI app can send several read calls as one plan, Elementor reads cover Theme Builder templates, global classes and variables, and a new Stage-first switch has the AI edit a copy of a published Elementor page and show you the difference before it goes live. Read "Changed defaults" before upgrading a store or a site that installs plugins through an AI app.

New:

* ChatGPT search and fetch: two read-only tools named search and fetch, the names ChatGPT's connectors and deep research look for. search finds posts and pages the signed-in user may read; fetch returns one of them as plain text with its link. Compact tool mode advertises seven tools: search and fetch join list-tools, get-tool-schema, call-tool, get-connection-info and get-site-context. The wpmcp_compact_exposed_abilities filter removes them.
* run-plan: an AI app can send several read calls as one plan (up to 20 steps; a step can use an earlier step's result, repeat over a list of up to 50 items, or run only when a condition holds) and get one answer back. Every step goes through the same permission checks as a direct call. A plan with a write step is refused before anything runs.
* Stage-first editing (WPMCP > Opt-in operations, off by default). With it on, the AI cannot make Elementor edits to a published page directly: it makes a staged copy (duplicate-post with stage:true), shows what publishing would change (diff_stage, down to the Elementor elements added, removed and changed), then publishes the copy (publish_stage), which reads the page back and reports any field another plugin changed on the way.
* Code mode, for AI apps that write code to call tools: get-tool-types returns TypeScript declarations for tools by name or by search, call-tool takes select, max_items and max_bytes, and list-tools search ranks its hits, shows each hit's call signature and says why a hit is unavailable.
* Output schemas: the most used read tools now describe the fields of their answer.
* Elementor: list-theme-templates, get-theme-template and resolve-theme-template read Theme Builder templates and their display conditions; list-global-classes and list-global-variables read Elementor 4's classes and variables and say which are in use; list-dynamic-tags and detect-elementor-version read the site's setup. get-global-settings with analyze:true reviews the site's design system across its Elementor pages, get-page-snapshot adds a compact element tree and reports hard-coded colours and fonts, get-rendered-html with render_map lists elements missing from the page visitors see, and list-widgets searches Elementor's icons.
* A write that names no session is recorded under the connection's own session, so one chat's changes are undone together; rollback-session accepts session_id "current".
* Audit rows name the WordPress user and how the app signed in, and the request log names the AI app and the user separately.

Changed defaults:

* Completing, processing, cancelling or refunding an order with update-order-status is now confirmed by you, not by the AI: your AI app asks you to Confirm or Decline when it can, otherwise a notice in wp-admin lists the request with Approve and Deny. confirm:true in the AI's call no longer counts.
* While the install-activation opt-in is off, activate-plugin and switch-theme refuse a plugin or theme that WPMCP itself installed, so installing and then activating in a second call no longer gets around the opt-in. A plugin or theme a person installed activates as before.
* Code in page builder data needs the unfiltered_html capability, the rule WordPress already applies to scripts in content: custom CSS, raw attributes, dynamic content that outputs HTML, and style values that would break out of their CSS rule. Administrators of a single site have it.
* The database row tools, restoring a backup, rewriting site URLs and update-option on page builder options need unfiltered_html too, and the row tools refuse WPMCP's own option rows.
* apply-change-set and import-content write post meta only through the same checks as set-post-meta, and apply-change-set asks, for each entry, the tool that would make that write alone.
* Reads follow each post's permissions more closely: a caller who cannot edit a post sees only its public custom fields, media listings follow the parent post, and unregistered post types return nothing below manage_options.
* Undoing a profile edit no longer brings back a role changed since, and removes only the keys the edit itself wrote.
* Google Site Kit reports are read as the signed-in user, so Site Kit's own access rules apply; reads through Site Kit's dashboard sharing need the site's opt-in.

Security:

* App registration (OAuth) has a site-wide hourly limit, size limits on the request, the app name and its redirect addresses, and the consent screen labels a name the app chose itself as not verified and warns about an app registered in the last 15 minutes.
* sideload-image fetches through the same guard as other remote images, and CSS url() targets are read as a browser reads them before the same-host check.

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
* JetEngine, Pods and Meta Box field values are covered by their write opt-ins (wpmcp_enable_jetengine_write, wpmcp_enable_pods_write, wpmcp_enable_metabox_write) however they are written: while one is off, set-post-meta, the meta argument of create-post and update-post, and find-replace-content over meta_keys refuse that plugin's field keys with opt_in_required.
* get-analytics-connection-status reports connected: false for the wpmcp_analytics_config option and for Google Site Kit, which WPMCP cannot confirm without a read; a new site_kit_setup field says whether Site Kit's own setup is done.

Fixes:

* build-page undo: a page that was published or edited after build-page created it is no longer deleted by an undo. The undo refuses with a conflict that says what changed; preview: true shows it (#1445).
* build-page with spec.menu needs the same permission as add-menu-item; a caller without it is refused before anything is written (#1446).
* Revisions and autosaves (get-revision, list-revisions, diff-revisions and get-page with a revision) need permission to edit the post they belong to, as WordPress's own revisions screens do (#1447).
* The Google Site Kit report tools no longer return zeros as a success when the read fails; each failure returns a clear error (wpmcp_sitekit_not_connected, wpmcp_sitekit_no_user, wpmcp_sitekit_unauthorized, wpmcp_sitekit_error, wpmcp_sitekit_request_failed, wpmcp_sitekit_unexpected_response).
* find-replace-content no longer edits post_content that a page builder overwrites or ignores; those posts are skipped with the builder named, and titles, excerpts and meta are still replaced. The scan and the apply are bounded in memory and time and report truncated or complete: false instead of running out.
* Meta Box get-fields and update-fields take only the fields registered for the post's type (#1447).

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
* The Memberships skill and the Paid Memberships Pro tools are no longer offered after Paid Memberships Pro is deactivated (#1274).
* The activity log list keeps links intact (`wp-admin` no longer reads `wp-a***`) while still masking the login where it names the user (#1352).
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
Fixes from the 2.0.1 test pass: tighter write safety, clearer refusals, and integration and admin fixes.

Safety:

* Write tools refuse an argument they do not declare with invalid_args, naming the unknown key and the allowed ones, before anything is written. Before, an unknown key was ignored, so create-redirect with dry_run: true made a real redirect. Check your calls: for example find-broken-links and reindex-search take post_types (a list), not post_type (#1271).
* A backup stopped because WPMCP_BACKUP_DIR changed now removes its SQL dump and partial files from the old folder too, instead of leaving them under uploads (#1266).
* update-post (excerpt) and update-media (caption) report sanitized: true and the removed markup when the save strips it, as content and description writes already did (#1262).
* The Connection screen offers Revoke on every OAuth client with a live connection, including clients from dynamic registration, and Forget now also ends the client's tokens (#1276).

Refusals:

* Writing into another user's session is refused with session_not_owned and a clear reason, instead of ability_callback_exception (#1267).
* get-debug-log with source access refuses a missing log with access_log_not_found and a path outside the log folders with access_log_path_not_allowed, and a bad argument with invalid_args (#1269).
* An operation refused for a missing capability carries the standard refusal details (capability_missing, with who can fix it) (#1277).
* A refusal because of one post or object the caller may not reach, such as another user's post, now says object_denied instead of a bare permission error (#1278).

Integrations:

* Activity Log: four-part plugin versions such as 2.9.2.3 are no longer masked as IP addresses (#1268).
* Better Search Replace and Search Regex: searchreplace-list-tables says when the 500 table cap cuts the list (truncated, total, next_offset) and takes offset and name_prefix for the rest (#1270).
* Events Manager: create-event and update-event by an administrator are no longer refused by the front-end privacy consent check (#1272).
* Popup Maker: set-popup-triggers and create-popup refuse a trigger type or cookie event Popup Maker does not know, naming the known ones (#1273).
* Modern Events Calendar: get-event returns the real start_time and end_time (HH:MM, empty for an all-day event), and all_day is now true or false (#1279).
* PublishPress: set-post-status on an undated draft changes only the status and no longer moves the draft to today (#1280).
* Maintenance: get-site-gate-status reads the headline the maintenance page shows (#1281).
* Max Mega Menu: a theme that will not compile is refused with the compiler's short error and the setting it points at, not about 150 KB of HTML and SCSS (#1282).

Admin:

* list-skills shows the Events and Memberships skills only while one of their plugins is active (#1274).
* Agent Memory: saving an entry with an empty body or a bad target in wp-admin shows the error and keeps what you entered, instead of silently dropping severity and targets (#1275).

== Upgrade Notice ==

= {{VERSION}} =
Security: the query tool closes more private data, and its checks cover views and copied tables. Undo fixes. Updating is recommended.

= 2.11.0 =
The query tool no longer reads hidden fields of posts, such as WooCommerce prices, until an administrator allows it under WPMCP > Opt-in operations.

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
New: a second Stage-first switch, off by default, for every published post and page. Backups now include the zip, gz, tar and sql files of plugins and themes up to 10 MB; make a new backup after the update.

= 2.4.2 =
Update before you restore a backup: a restore with files could remove plugin code and stop the site, and backup files are now checked more strictly. An undo that did not finish is no longer recorded as done.

= 2.4.1 =
Undoing an AI change no longer overwrites what a person or a later session changed since, and the undo preview matches the undo. Also fixes for scheduled posts, email addresses and ACF.

= 2.4.0 =
Page checks: an AI app can confirm an edit on the published page (heading, browser tab title, text, links) in one small call. WordPress 7.2 support, and a fix for edits rolled back with "Verification failed" for users without unfiltered_html.

= 2.3.0 =
Changed defaults: you confirm order moves that can capture or void a payment, not the AI; activating a plugin the AI installed needs the install-activation opt-in; page builder code needs unfiltered_html. New: ChatGPT search and fetch, read plans, Stage-first editing, Elementor reads.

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
Write tools now refuse arguments they do not declare (find-broken-links and reindex-search take post_types, not post_type), and Modern Events Calendar get-event returns all_day as true or false.
