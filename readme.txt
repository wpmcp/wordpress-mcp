=== WPMCP - MCP Server with Snapshot Undo for AI Agents ===
Contributors: fahdi
Tags: mcp, ai, ai agent, automation, undo
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.12.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let an AI agent build your WordPress site. MCP server with a snapshot before each supported write and one-click rollback.

== Description ==

WPMCP turns your WordPress site into an MCP (Model Context Protocol) server, built on the official WordPress Abilities API. Connect Claude, Cursor, or any MCP client and let an AI agent build pages, edit content, manage plugins, and configure your site.

The difference: **every supported write takes a snapshot first.** If the agent gets something wrong, you roll it back in one click from the History screen. The few writes that cannot be snapshotted, such as plugin and theme updates or deletes and raw database row writes, are off by default or need explicit confirmation, and each one says in its result that it cannot be undone (for example `recoverable: false`) instead of claiming an undo it cannot do.

= Safety model =

* Automatic snapshot before each supported write, with a browsable history and one-click restore
* Optional stage-first editing, off by default: one switch for Elementor edits, a second for every change to a published post or page. The AI then edits a staged copy, which it can publish itself
* Session rollback: undo the supported writes an agent made in one conversation
* Six-layer governance where each layer can only narrow permissions, never widen them
* Full audit log of every tool call and every governance decision
* Scoped identities: give each agent exactly the capabilities it needs
* OAuth 2.1 with PKCE, with full or read-only access chosen when you approve a client, or application passwords

= What agents can do =

285 abilities in the free plugin (128 more with Pro) across content, structure, media, and site management. Abilities for optional plugins register only where that plugin is active:

* Posts, pages, custom post types, taxonomies, menus, users, options
* Gutenberg: surgical block edits, full page composition, and block theme templates, template parts and navigation; with Pro, custom block building
* Elementor: the widget list, widget schemas, global settings with a design-system report, library and theme builder templates with their display conditions and which one applies, dynamic tags, Elementor 4 global classes and variables, and the Elementor version (all read), and CSS regeneration; with Pro, reading and editing the page element tree (widgets, containers, batch updates) with stale-edit refusal and schema checks, creating and editing templates, theme builder and popups (these need Elementor Pro), global styles and custom widget building
* With Pro, Bricks and Divi structural editing
* Page checks (read): after an edit, get-rendered-html answers up to 10 yes or no questions about the published page (its H1, the title in the browser tab, text that must be there or gone, where a link points) in one small call, each as pass, fail or inconclusive (text hidden with CSS still counts: the page's HTML is read, not drawn)
* WooCommerce, ACF, Meta Box, JetEngine, Pods, TranslatePress, Yoast, Rank Math, SEOPress, The SEO Framework, SureRank, Slim SEO, Redirection; with Pro, All in One SEO, WooCommerce REST operations (woo-ops, woo-read, woo-write), ACF batch field updates, and the social, term, schema and meta tag SEO tools
* Forms: Contact Form 7 (forms, fields, notifications, and Flamingo-stored entries), Forminator, SureForms, MetForm, WS Form (forms, fields, actions and notifications, submissions listed with values masked and read one at a time, undoable status changes and deletes off until the site turns them on), Everest Forms (forms, fields and notifications, entries listed masked and read one at a time, undoable spam, star and read changes and deletes off until the site turns them on), JetFormBuilder (forms and fields, records listed masked and read one at a time, undoable read changes and deletes off until the site turns them on), Kadence Blocks forms (forms, fields and email notifications, undoable notification changes off until the site turns them on), Jetpack Forms (responses listed masked and read one at a time, undoable inbox, spam, trash and read changes and deletes off until the site turns them on); with Pro, the forms adapter pack for Gravity Forms, WPForms, Formidable, Ninja Forms and Fluent Forms
* WooCommerce add-ons: Variation Swatches for WooCommerce (attribute swatch types read with each term's colour and image, undoable type changes off until the site turns them on), Product Feed Pro (feeds with status, last run, products in the file and products left out per reason, hand-excluded products, and a feed refresh that asks for confirmation and is not undoable, off until the site turns it on)
* Events, donations and membership levels (read); with Pro, Paid Memberships Pro members, orders and discount codes, and changes to its levels, member levels and discount codes
* GiveWP: donations, donors and campaigns listed with donor names and emails masked and read one at a time in full, a donation summary by status and currency, donation form title, status, amount and goal edits (undoable) and donation status changes (asks for confirmation, totals and emails not undoable); both writes are off until the site turns them on
* BuddyPress and BuddyBoss Platform: groups (with their linked forums), group members, activity moderation and extended profile fields; BuddyBoss forums through the bbPress tools
* Restrict Content and Restrict Content Pro: membership levels with member counts, memberships listed with names and emails masked, and undoable level changes (off until the site turns them on)
* Ultimate Member: roles, members (masked), forms and member directories, and an undoable member role change that asks for confirmation (off until the site turns it on)
* Activity logs (read): WP Activity Log and Simple History events listed with IP addresses and emails masked and read one at a time in full
* Web server access log (read, off until the site turns it on): get-debug-log with source access searches the Apache, nginx or LiteSpeed access log and its gzip rotations newest first by IP, path, status, method, user agent and a time window around a file's change time, and summarises top IPs, top paths and PHP POSTs under wp-content. IPs and user agents are masked unless the site opts in to full addresses, and secrets in query strings are always masked
* Action Scheduler (WooCommerce and many plugins use it): queue actions listed by hook, group, status and date with emails, IPs and tokens masked, read one at a time with their log, and pending actions canceled (undoable) or run now (not undoable, asks for confirmation); both writes are off until the site turns them on
* Email logs: WP Mail Logging, Check and Log Email and Email Log emails listed with recipients masked and no bodies, and read one at a time with the body cut and reset or login links removed; one email sent again to the people it first went to, off until you switch it on, at most 5 an hour, and never one that holds a password, a code or a one-time link
* WP All Import and WP All Export (read): saved imports and exports with their source, post type, schedule, mapping and last run, FTP and feed credentials and custom export code never returned, and each import run's warnings and errors with emails masked
* Analytics (read): visits summary and top pages from the stats plugin the site runs (Independent Analytics, Burst Statistics, WP Statistics, MonsterInsights, Jetpack Stats), counts and page paths only. Google Site Kit (Analytics and Search Console) reports are read in process as the signed-in WordPress user; a user who has not connected Site Kit to Google is refused unless the site allows shared-dashboard reads (WPMCP > Opt-in operations). A read that fails returns a clear error, never zeros
* Site operations status (read): UpdraftPlus, Duplicator, Solid Security, Sucuri Security, All In One WP Security, Limit Login Attempts Reloaded, MonsterInsights and W3 Total Cache, plus W3 Total Cache purge
* Query Monitor (read): a profile of one page as a logged-out visitor sees it, with page time and memory, slowest, duplicate and failed queries, outgoing HTTP calls, PHP errors and the busiest hooks, SQL values masked
* Image optimization: Smush, ShortPixel, EWWW Image Optimizer and Imagify status (compression level, WebP and AVIF, images optimized and pending, cached quota, API keys never returned), and one image optimized through the plugin itself, undoable (off until the site turns it on)
* Smash Balloon Instagram Feed: feeds with their settings, where each is embedded and how old its cache is, and connected accounts with their connection state (tokens never returned, reconnecting stays in wp-admin); undoable display setting changes and cache clears (off until the site turns them on)
* Tracking plugins: GTM4WP, PixelYourSite, Meta Pixel and Microsoft Clarity IDs, events, data layer settings and excluded roles read (access and conversion API tokens never returned), IDs loaded twice across plugins and theme snippets reported, and undoable GTM4WP container, role and event changes, PixelYourSite ID, network and event changes and Clarity project changes (off until the site turns them on)
* WPGraphQL (read): run GraphQL queries as the signed-in user, with mutations refused and emails, phones and IPs masked, and summarise the schema
* Search and replace (Better Search Replace, Search Regex): tables and saved presets listed, a mandatory dry run with match counts and masked samples, and a serialization-safe run across chosen tables that skips users, salts and keys, snapshots every changed row and is undone in one step; off until the site turns it on
* WP Mail SMTP: the active mailer and from identity with credentials never returned, the Pro email log, a test send to your own address, and an undoable from name and address change
* With Pro, WPFunnels funnels with their steps in order and checkout products, and undoable funnel create, rename, publish or draft and checkout product changes (off until the site turns them on)
* With Pro, Thrive Apprentice: courses as a tree of modules, chapters, lessons and assessments (read), and undoable course creates and edits, lesson creates and edits, and reordering (off until the site turns them on)
* Directory and job board listings: WP Job Manager, GeoDirectory and Directorist listings and their categories read (contact emails and phones masked in lists), and undoable listing creates, edits and status changes (off until the site turns them on)
* Cookie consent banners for Complianz, CookieYes and Cookie Notice: banner status, consent settings with keys never returned, the cookies a scan found, undoable banner text changes shown before and after, and a Complianz scan restart (off until the site turns them on)
* With Pro, FunnelKit funnels and their steps, with linked pages, products and step counts, and changes to funnels, steps and checkout products through FunnelKit itself (free Funnel Builder), each one undoable; with Funnel Builder Pro, checkout order bumps too: list, create, rename, switch on or off, set products with quantity and discount, and delete, and upsell offers: create, rename, switch on or off, set products with quantity and discount, and delete
* With Pro, CartFlows flows and their steps with checkout products (read), and flows created, steps added, reordered and switched on or off, and checkout products set, each one undoable and off until the site turns them on
* With Pro, Tutor LMS, LifterLMS, LearnDash, LearnPress, Sensei LMS and MasterStudy LMS: courses, sections (Sensei LMS modules, read only), lessons and quizzes (read and undoable writes) and enrollments (read); LearnDash also lists a learner's courses with progress and can enroll, unenroll or reset progress (off until the site turns them on), each undoable
* With Pro, MemberPress: memberships and access rules (read and undoable writes, off until the site turns them on), members and transactions (read)
* With Pro, GamiPress: points, achievement and rank types, achievements, ranks and each user's points, earned achievements and rank (read), and achievement edits plus points, achievement and rank awards and revokes through GamiPress, each undoable (off until the site turns them on)
* With Pro, Thrive Optimize: A/B tests with each variation's traffic share and results (read), undoable traffic split changes and test stops, and picking a winner (not undoable, asks for confirmation), off until the site turns them on
* With Pro, BetterDocs: knowledge base docs and categories (read, and undoable doc creates and edits)
* FileBird media folders: the folder tree with counts, a folder's attachments and an attachment's folder (read), and undoable folder creates, renames, moves and deletes and attachment moves between folders, off until the site turns them on; deleting a folder never deletes media
* With Pro, Thrive Ovation: testimonials and tags (read, author names and emails masked in lists), and undoable testimonial creates, edits, status changes and tagging, off until the site turns them on
* With Pro, wpDataTables and Ninja Tables: tables listed and read (wpDataTables simple and manual tables, Ninja Tables rows by row id), and undoable cell edits and row inserts and deletes on wpDataTables simple tables and Ninja Tables' own rows, off until the site turns them on
* With Pro, Newsletter, Groundhogg, MC4WP and Brevo: setup, lists and forms (read), contacts for Newsletter and Groundhogg (read, emails masked in lists), and undoable Newsletter contact writes (create, update, unsubscribe, add to and remove from lists), off until the site turns them on
* With Pro, WP Offload Media (read): the storage provider, bucket and offload switches with credentials never returned, how many attachments are offloaded, and per attachment whether it is in the bucket, its object key and the URL the site serves
* With Pro, Thrive Leads: lead groups, opt-in forms with their triggers and display settings, shortcodes and conversion counts (read, with form designs and email service settings never returned), and undoable trigger, display, form on and off and group display rule changes (off until the site turns them on)
* With Pro, Jetpack CRM: contacts (read, names, emails and phones masked in lists) and forms (read), and undoable contact creates and edits through Jetpack CRM itself, off until the site turns them on; HubSpot: the connected account and every HubSpot form placed on the site (read, tokens never returned)
* With Pro, Fluent Support and Awesome Support: tickets and their threads (read, customer emails masked in lists), and undoable replies, notes and status changes, off until the site turns them on
* With Pro, MailerLite, Klaviyo, Kit, Omnisend and ActiveCampaign: connection, signup forms, list and group mapping and where forms are placed (read, API keys never returned), and undoable Klaviyo checkout signup and Kit default form changes (off until the site turns them on)
* With Pro, Thrive Automator: automations and their triggers, filters and actions (read, credentials never returned), and undoable on and off switches (off until the site turns them on; turning one on needs confirmation)
* With Pro, Bookly, Simply Schedule Appointments, BookingPress and LatePoint: services, staff and bookings (read, customers masked in lists and shown in full one booking at a time), and undoable cancellations that send no email, off until the site turns them on
* With Pro, WPCode: snippets and the global header and footer scripts read, and undoable snippet creates (always inactive), edits, activation and deactivation and global script changes, off until the site turns them on; PHP activation needs PHP execution enabled and HTML, CSS and JS activation needs custom code injection enabled
* With Pro, SureCart: products, orders, customers (masked) and coupons read, and undoable product edits and coupon creates (off until the site turns them on)
* With Pro, Weglot and GTranslate: languages and URL exclusions read (Weglot API keys never returned), and undoable GTranslate language list changes (off until the site turns them on)
* With Pro, Easy Table of Contents: placement settings and per-post disable and insert flags read, and undoable settings changes and bulk per-post flag changes by post type, category or id list (off until the site turns them on)
* With Pro, Checkout Field Editor for WooCommerce: billing, shipping and additional checkout fields read, and undoable field changes (labels, required, enabled, order, validations), off until the site turns them on
* With Pro, cache and performance settings for WP Rocket, Perfmatters, FlyingPress and LiteSpeed Cache: lazy load, minify, delay JS, CDN and preload read with license and CDN keys never returned, undoable settings changes, a cache preload and a LiteSpeed purge for one post or URL (off until the site turns them on)
* With Pro, Elementor Pro forms: forms found in pages, and form submissions listed, read and exported as CSV, with undoable status changes and deletes (off until the site turns them on)
* With Pro, Blocksy Companion extensions: listed with their on or off state and switched on or off through the companion's own manager, every toggle undoable (off until the site turns theme writes on)
* Elementor addon packs: Essential Addons, Premium Addons, Ultimate Addons, JetElements, Happy Addons, Royal Elementor Addons and PowerPack Lite: each pack's module states (read); with Pro, the widgets listed with their controls, and modules switched on or off, every toggle undoable
* With Pro, Ultimate Addons for Elementor header, footer and custom block templates: list, read, create, update and trash them and set their display rules, with a snapshot before each supported write
* Media library plus stock image imports, and regeneration of the image sizes a new theme or plugin added (undoable)
* REST passthrough for anything else: reads, and writes that are off until the site turns them on, need confirm:true and say in their result that they cannot be undone

= Free vs Pro =

The free plugin is fully functional: the MCP server, the safety core, snapshots and rollback, Gutenberg building, and every integration above except the parts marked with Pro. Snapshot history keeps the last 20 operations by default, and the `wpmcp_snapshot_history_limit` filter raises or lowers that number on any site at no cost. Pro keeps unlimited history while the licence is active. A bulk run recorded under one session is kept or dropped as a whole: the most recent run stays fully undoable with rollback-session however large it is, and a run that has been dropped is refused with a reason instead of being undone in part.

WPMCP Pro adds deep Elementor editing and building, Bricks and Divi editing, custom widget/block builders, the forms adapter pack (Gravity Forms, WPForms, Formidable, Ninja Forms, Fluent Forms: forms, fields, notifications, entries and entry status), the integration parts marked with Pro above, cloud sync for your widget and block specs, and priority support. It is a separate plugin from the Freemius checkout, and activating it deactivates this one. See https://wpmcp-pro.com/pricing.html

= Privacy =

The plugin collects nothing about you and sends nothing to us. Its only scheduled task is a daily local cleanup of expired OAuth tokens; nothing it schedules ever makes a network request, and neither does activation. Every host it can reach is listed under "External services" below, and each request happens only while you or your agent are running the ability that needs it, with four exceptions: WordPress's own plugin update check asks GitHub whether a newer release of this download exists (see the api.github.com entry below); opening the WPMCP > Upgrade screen loads WPMCP Pro's public plans and prices from Freemius (see the api.freemius.com entry below); once you have connected WPMCP Cloud, the announcements feed checks it for notices when an administrator opens a WPMCP screen (see the WPMCP Cloud entry below), and with OAuth switched on, an MCP client that signs in with a client metadata document has that document fetched from the client's own URL (see the MCP client metadata documents entry below). Licensing (Freemius) and WPMCP Cloud sync are opt-in and inactive until you connect them. On activation Freemius shows its stock opt-in screen, which defaults to off and carries a Skip link. Skip or decline it and no connection is made, no licence data is exchanged, and the plugin keeps working; the paths that can still reach Freemius afterwards are the WPMCP > Upgrade screen, which only reads the public price list and sends nothing about you or your site, and the optional deactivation feedback form on the Plugins screen: if you submit it, the reason you enter is stored locally and sent to Freemius when the plugin is deleted, and if you untick "anonymous feedback" on that form your display name and email are sent as well. The api.freemius.com entry below spells this out.

WPMCP keeps copies of site data it needs to work: undo snapshots of what an agent changed (which can include users, comments, orders and form entries), the request and governance audit logs, agent memory and the content search index, plus your chat conversations with Pro. All of it stays on your site, and all of it takes part in WordPress's own personal data tools: Tools > Export Personal Data lists a person's records from each store, and Tools > Erase Personal Data redacts them from undo snapshots (a redacted snapshot can no longer be rolled back, and says so), anonymizes them in the logs and deletes the memory and index entries that hold them and their chat conversations. WPMCP's erasure runs after your other plugins' own, so their copies in WPMCP's snapshots are covered too. Site backup archives made by WPMCP are full database copies and are left unchanged; the erasure says so when any exist.

== External services ==

= Google Geocoding API, WP Go Maps markers (maps.googleapis.com) =

Used only when WP Go Maps is active, the site has opted in to map writes
(`wpmcp_enable_maps_write`) and you or your agent save a marker with an
address but no coordinates through the `wpgomaps-save-markers` operation.
What is sent: that address and the Google Maps API key already saved in WP Go
Maps' own settings, nothing else. If no key is configured, no request is made.
WP Store Locator addresses are geocoded through that plugin's own geocoder,
with the provider it is set to. Terms: https://cloud.google.com/maps-platform/terms
Privacy policy: https://policies.google.com/privacy

* api.wordpress.org, core checksums - fetched by scan-security so modified core files can be reported, and by incident-response quarantine-file for a file in wp-admin, wp-includes or the install root, to refuse quarantining a core file. Sends the WordPress version and site locale under a WPMCP-Security-Scanner/1.0 user agent. Privacy policy: https://wordpress.org/about/privacy/
* api.wordpress.org and downloads.wordpress.org, core file reinstall - incident-response with reinstall-core-files, and only then, fetches the same core checksums and downloads the official WordPress package for this site's version from downloads.wordpress.org through core's download_url(), with core's standard user agent (WordPress version and this site's address). Only the files that match the official checksums are written. Privacy policy: https://wordpress.org/about/privacy/
* api.wordpress.org, plugin directory - scan-security also asks whether any active plugin has been closed, sending the directory slug of each plugin it looks up (capped per run, then cached) through core's plugins_api(). Core's standard user agent goes with it, which carries the WordPress version and this site's address. Privacy policy: https://wordpress.org/about/privacy/
* www.wpvulnerability.net, the WPVulnerability database - scan-security with vulnerabilities:true, and only then, looks up WordPress core, each installed plugin and each installed theme in this free, public vulnerability database. It needs no API key and no account. What is sent: the WordPress version (for core) and each plugin or theme slug, nothing else. Your plugin and theme versions and your site address are not sent: versions are compared on this site, and requests go out under a WPMCP-Security-Scanner/1.0 user agent with redirects off. Answers are cached on this site for a day (filterable with wpmcp_vulnerability_cache_ttl), so a repeat scan sends nothing, and a lookup that fails is reported as unchecked rather than clean. The service states that it stores no request data. Terms: https://www.wpvulnerability.com/license/ Privacy policy: https://www.wpvulnerability.com/privacy/
* api.wordpress.org and downloads.wordpress.org, plugin and theme directory - search-plugins, get-plugin-info, install-plugin, update-plugin, search-themes, install-theme and update-theme send your search terms or a directory slug through core's plugins_api()/themes_api(), again with core's standard user agent, and installs and updates download the package archive from downloads.wordpress.org. Only directory slugs are accepted, never an arbitrary zip URL. manage-updates with type=core downloads the WordPress package that core's own update check offered, from downloads.wordpress.org. Privacy policy: https://wordpress.org/about/privacy/
* api.wordpress.org and downloads.wordpress.org, language packs - update-settings with a WPLANG locale that is not installed yet, and only then, fetches the list of available core translations for this WordPress version through core's translations_api() and downloads that one locale's core language pack from downloads.wordpress.org through core's language pack upgrader, with core's standard user agent (WordPress version and this site's address). A locale that is already installed sends nothing. Privacy policy: https://wordpress.org/about/privacy/
* api.openverse.org - search-stock-images. Openverse is the default provider, used whenever no other provider is named, and needs no key or setup, so it is not opt-in: running the search is what sends the request. Sends the search terms and paging under a WPMCP-Stock-Search/1.0 user agent. Terms: https://openverse.org/terms Privacy policy: https://openverse.org/privacy
* api.pexels.com - search-stock-images, when the Pexels provider is used and you have saved a Pexels key. Sends the search terms, paging and your key, under the same pinned user agent. Terms: https://www.pexels.com/terms-of-service/ Privacy policy: https://www.pexels.com/privacy-policy/
* api.unsplash.com - search-stock-images, when the Unsplash provider is used and you have saved an Unsplash key. Sends the search terms, paging and your key, under the same pinned user agent. Terms: https://unsplash.com/terms Privacy policy: https://unsplash.com/privacy
* api.freemius.com - licensing through the Freemius SDK. This is the one entry not tied to a tool. On activation the SDK shows its stock opt-in screen, which defaults to off and carries a Skip link; skip or decline it and the SDK sends nothing. Once you have opted in, there or later from the WPMCP > Account page, the SDK talks to Freemius during admin page loads and its own periodic sync. One path is independent of that choice: the optional deactivation feedback form on the Plugins screen. If you submit it, the reason you enter is stored locally and sent here when the plugin is deleted (uninstalled), whether or not you opted in; if you also untick "anonymous feedback" on that form, the SDK's opt-in call sends your display name and email along with the site details the opt-in screen lists. The WPMCP > Upgrade screen is also independent of that choice: opening it asks api.freemius.com for WPMCP Pro's public plans and prices, a plain GET carrying only the product's id and public key under a WPMCP-Pricing/1.0 user agent with a 5 second timeout, so nothing about your site or you is sent. The answer is cached on this site for 12 hours (15 minutes after a failed request). Choosing a plan there opens the Freemius checkout the same way the SDK's own pricing screen always has. Terms: https://freemius.com/terms/ Privacy policy: https://freemius.com/privacy/
* api.github.com and github.com, update checks for this download - this copy of the plugin (the one downloaded from GitHub; the wordpress.org editions do not contain it) gets its update notices from its GitHub releases, with or without a Pro licence (Pro itself comes from the Freemius checkout, not from GitHub). When WordPress runs its own plugin update check (on its twice-daily schedule, and when you open Dashboard > Updates or the Plugins screen), the plugin asks api.github.com for the latest release of wpmcp/wordpress-mcp and, for a version newer than yours, reads that release's readme.txt for its WordPress and PHP requirements. Opening View details for that update shows the release notes from the same answer. These are plain GET requests under a WPMCP-Update-Check/1.0 user agent with a 5 second timeout: nothing about your site is sent, not its address, its content or any licence data. Answers are cached on this site for 12 hours (an hour after a failed check, and Dashboard > Updates refreshes an answer older than an hour). Only when you run the update does WordPress download that release's wpmcp-<version>.zip from github.com, which GitHub serves from its release download host on githubusercontent.com, under the same user agent. Turn it off with the wpmcp_github_updates_enabled filter (return false); it is off in a git checkout. Terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service Privacy policy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement
* api.anthropic.com - the in-admin AI chat (Pro), opt-in and bring-your-own-key. Nothing is sent until an administrator saves their own Anthropic API key on the WPMCP > Chat screen and sends a message; there is no shared or built-in key. Each chat step sends, from this server, that administrator's key, a system prompt carrying the site name, site URL, their username and the names of the tools the chat may use, the tool schemas it has loaded, and the conversation so far: their messages, the assistant's replies, and the results of the tools it ran, which can include site content those tools read. The key is stored encrypted per user and is never sent to the browser. Terms: https://www.anthropic.com/legal/commercial-terms Privacy policy: https://www.anthropic.com/legal/privacy
* api.dataforseo.com - keyword and backlink data (Pro), opt-in and bring-your-own-key. Nothing is sent until an administrator saves their own DataForSEO API login and password with set-seo-data-key; there is no shared or built-in account. After that, the analyze-seo keywords op sends the keywords you ask about with the location and language codes, and the backlinks op sends the domain or URL you name, each with your credentials in the Authorization header under a WPMCP-SEO-Data/1.0 user agent. Answers are cached on this site for a day (filterable with wpmcp_seo_data_cache_ttl), so a repeat lookup sends nothing. The credentials are stored encrypted and never returned by any tool. Terms: https://dataforseo.com/terms-of-service Privacy policy: https://dataforseo.com/privacy-policy
* api.wordpress.org/patterns and wordpress.org/patterns/wp-json, the WordPress.org Pattern Directory (Pro) - the block-suites list-patterns and import-pattern ops. Nothing is sent unless you or your agent ask for this source: list-patterns with source "directory" sends the search terms, category, paging and your locale, and turns a category name into its directory id with one lookup of the directory's category list on wordpress.org/patterns/wp-json; import-pattern with a directory:<id> name fetches that one pattern. Requests go out under a WPMCP-Pattern-Directory/1.0 user agent, so your site address is not sent, and answers are cached on this site for an hour (filterable with wpmcp_pattern_directory_cache_ttl), so a repeat browse or import sends nothing. A directory import also downloads the pattern's images from pd.w.org and s.w.org (WordPress.org's pattern image hosts) or from the allowlisted media hosts below; images on any other host are left at their URLs and reported. Add hosts with the wpmcp_pattern_directory_image_hosts filter. Privacy policy: https://wordpress.org/about/privacy/
* websitedemos.net, Spectra's pattern library (Pro) - the block-suites list-patterns and import-pattern ops. Nothing is sent unless you or your agent ask for this source while Spectra is active: list-patterns with source "spectra" sends the search terms, category and paging to the library's public WordPress REST API, after looking up the library's category and filter terms there; import-pattern with a spectra:<id> name fetches that one pattern. Only free Gutenberg block patterns are offered, and no license key, purchase key or site address is sent: requests go out under a WPMCP-Spectra-Library/1.0 user agent. Answers are cached on this site for a day (filterable with wpmcp_spectra_library_cache_ttl), so a repeat browse or import sends nothing. An import also downloads the pattern's images from websitedemos.net or from the allowlisted media hosts below; images on any other host are left at their URLs and reported. Add hosts with the wpmcp_spectra_library_image_hosts filter. Terms: https://store.brainstormforce.com/terms-and-conditions/ Privacy policy: https://store.brainstormforce.com/privacy-policy/
* WPMCP Cloud (the cloud URL you configure) - nothing is sent until you run cloud-connect with a cloud URL and API key you supply, and every request after that goes only to that URL with your API key in the Authorization header. cloud-connect verifies the key by fetching your account, cloud-push-assets sends the widget and block specs you push, and cloud-list-assets and cloud-pull-assets fetch the specs saved in your account. cloud-push-settings sends this site's governance, exposure and skills settings and identity scopes (never passwords, keys or tokens), cloud-apply-settings fetches the settings saved in your account, cloud-marketplace-browse fetches marketplace listings, and cloud-marketplace-install fetches the one listing you install. The announcements feed also fetches notices (GET /announcements, no site content) when an administrator opens a WPMCP admin screen, at most once a day, or once an hour after a failed fetch. Once connected, it also renews its sign-in token with that same URL over https. Terms: https://wpmcp-pro.com/terms.html Privacy policy: https://wpmcp-pro.com/privacy.html
* Your own migration target - push-site-archive sends a site-backup archive (the full database, including password hashes, and wp-content if the archive has it) to the target_url you or your agent supply, signed in with credentials for that site, and only after you have allowed outgoing migrations with WPMCP_ALLOW_OUTGOING_MIGRATIONS. It contacts no other host. The receiving site must allow incoming migrations itself, and its owner's terms and privacy policy apply to what it stores.
* Allowlisted media hosts - import-stock-image and upload-svg download the file you picked from a default allowlist of images.pexels.com, images.unsplash.com, plus.unsplash.com, upload.wikimedia.org (Wikimedia Commons, terms: https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use privacy policy: https://foundation.wikimedia.org/wiki/Policy:Privacy_policy) and staticflickr.com (Flickr, terms: https://www.flickr.com/help/terms privacy policy: https://www.flickr.com/help/privacy), matched on the host or a subdomain of it. The site owner can change that list with the wpmcp_remote_media_allowed_hosts filter. The download carries WordPress's standard user agent.
* Any host you name yourself - sideload-image passes the URL you or your agent supply to core's media_sideload_image(), so it can fetch an image from anywhere. It is not covered by the allowlist above; disable the ability if you do not want that reach.
* Any https URL you name for upload-media - upload-media with a url downloads that one file so it can be added to the Media Library. It is not limited to the allowlist above, but only https on the default port is accepted, private, loopback and reserved addresses are refused before any request, redirects are not followed, and the download is capped at the site's upload limit. It carries WordPress's standard user agent. Disable the ability if you do not want that reach.
* The AI provider the site owner configured - sideload-image with a prompt generates the image through WordPress core's AI client (WordPress 7.0+), with whichever provider and image model an administrator connected under Settings > Connectors and that connection's own credentials. This plugin holds no AI key and adds no provider. Nothing is sent when AI is disabled or no connected provider can make images. Otherwise the prompt, and the ratio if given, go to that provider; the image comes back as data, or is downloaded from the provider's https link with private addresses and redirects refused. That provider's own terms and privacy policy apply.
* Any URL you measure - analyze-performance fetches the URL you give it under a WPMCP-Performance-Analyzer/1.0 user agent, refusing private, loopback and reserved addresses and following no redirects.
* MCP client metadata documents (the https URL an OAuth client uses as its client ID) - only when OAuth is switched on (it is off by default) and an MCP client signs in with an https URL as its client ID, a Client ID Metadata Document. While a signed-in user authorizes that client, this site fetches that one URL to read the client's name and allowed redirect addresses. Nothing about your site or its users is sent: it is a plain GET under a WPMCP-OAuth-Client-Metadata/1.0 user agent. Private, loopback and reserved addresses are refused, redirects are not followed, the document is capped at 5 KB, and it is cached per its Cache-Control header (an hour by default), so a repeat sign-in sends nothing. Set the wpmcp_oauth_cimd_enabled filter to false to turn this off, or require approval of new clients on the WPMCP Connection screen. The client's publisher's own terms and privacy policy apply to the document it hosts.
* This site itself - the connection self-test calls this site's own REST route, scan-security fetches this site's front page to read its security headers, scan-security with checks:[compromise] fetches up to three of this site's pages as a browser, as a search crawler (a Googlebot user agent) and with a www.google.com Referer header to spot content shown only to search engines, and sends HEAD requests for backup or dump files it finds in public folders (nothing is sent to www.google.com: the Referer is only a header on the request to your own site), get-rendered-html fetches a page of this site (never another host, and redirects off the site are refused), and the analytics abilities call this site's own URL. These are loopback requests to your own server.

== Installation ==

1. Install and activate the plugin.
2. Open WPMCP, Connection and follow its four steps to connect your AI app (Claude Code, Claude Desktop, ChatGPT, Cursor, Antigravity, and others).
3. Ask your agent to build something. The History screen lists the snapshot taken before each supported write, with one-click restore.

== Frequently Asked Questions ==

= What is MCP? =

The Model Context Protocol is an open standard that lets AI assistants use tools. WPMCP exposes your WordPress site as a set of MCP tools so agents can operate it safely.

= Can the AI destroy my site? =

Every supported write snapshots the affected data first, the few that cannot be snapshotted are off by default or need confirmation and say so in their result, and destructive escape hatches (WP-CLI, PHP execution) ship disabled by default and only run in development environments. History gives one-click restore, and you can roll back the supported writes of an entire agent session.

= What if my AI client skips permission prompts? =

WPMCP asks before destructive actions: through your MCP client's confirmation prompt when the client supports one, otherwise by refusing until the agent passes confirm:true. A client set to skip its own permission prompts (for example Claude Code started with --dangerously-skip-permissions, or any auto-approve mode) also skips those WPMCP confirmations, because it answers them itself without asking you. Actions that cannot be undone, and the Wordfence IP block, unblock and scan issue ignore operations, are never confirmed through the client: they run only when the agent's own call carries confirm:true, and the refusal says exactly what that will do. Keep permission prompts on when an agent can reach those tools.

= Does this replace my backup plugin? =

No. Snapshots are fine-grained, per-operation undo, not full-site backups. Keep your backup solution.

= Where are site backup archives stored? =

In wp-content/uploads/wpmcp-site-backups by default, behind a deny rule that Apache honours. On nginx and other servers that ignore .htaccess, define WPMCP_BACKUP_DIR in wp-config.php with a folder outside the web root, for example define( 'WPMCP_BACKUP_DIR', '/home/example/wpmcp-backups' ); archives then go to its wpmcp-site-backups subfolder, and archives made earlier are moved there after the next backup. When the folder is under the web root, trigger-backup and get-backup-status request a test file placed in it from this site's own URL (at most once a day) and warn on the Dashboard if the server returns it; get-backup-status reports the folder in use and the last result.

= Which AI clients work? =

Claude Code, Claude Desktop, ChatGPT, Cursor and other MCP clients. Authentication works via WordPress application passwords, or OAuth 2.1 once the Allow OAuth sign-in switch on the Connection screen is on.

OAuth is off by default. Clients configured with an application password (Claude Code, Cursor, the Claude Desktop bundle or config file) do not need it. The Claude Desktop and claude.ai "Add custom connector" option does: it can only sign in with OAuth, and on a site with OAuth off it fails with "Couldn't register with WPMCP's sign-in service". ChatGPT is the same: it signs in only with OAuth. To switch OAuth on, pick ChatGPT on the WPMCP Connection screen and click "Turn on OAuth sign-in", or turn on "Allow OAuth sign-in" on its Settings tab; developers can instead add define('WPMCP_OAUTH_ENABLED', true); to wp-config.php or return true from the wpmcp_oauth_enabled filter, and either one wins over the switch. The Connection screen shows whether OAuth is on and the steps to add the Claude connector and ChatGPT.

= Is there a usage limit? =

No usage caps or credits: use your own Claude, ChatGPT, Cursor or any MCP client as much as your AI plan allows. A built-in safety speed limit stops a runaway agent from flooding your site: by default each user can run 120 actions a minute across all tools. A call over the limit is not run; the refusal says how many seconds to wait, then the agent retries. Site developers can change it with three filters: `wpmcp_rate_limit` (actions per window, default 120), `wpmcp_rate_limit_window` (window length in seconds, default 60) and `wpmcp_rate_limit_enabled` (return false to turn the limit off).

= Is it really free? =

Yes. The safety core and the MCP server are free and GPL. Pro adds convenience and depth (Elementor deep editing, builders, cloud sync), not safety. Snapshot retention is not part of that: it is the same flat, filterable number on every install.

= What does deleting the plugin remove on a site with Redis or Memcached? =

With "Delete all WPMCP data when the plugin is deleted" on, WPMCP also removes its cached entries from a persistent object cache (Redis, Memcached), where they have no database row. It deletes every entry it can identify from its own stored data: its fixed cache names, the Elementor widget schema cache, the personal data export and erase caches for the privacy requests on the site, and the abandoned plugin checks. It never empties the shared object cache, and with the setting off nothing is removed. Other cache entries are keyed by a URL, a client or a one-time token that nothing stored lists; they hold no credentials and expire on their own. WPMCP asks for a lifetime of seven days at most for anything this version writes (a filter that asked for longer now gets seven days; this includes the OAuth client registration rate limit window, which now has a seven day maximum by design, and a window that is not a positive number uses the default hour), and rate limit counters last one rate limit window; another plugin's filter or the object cache drop-in can still change the expiry the cache actually keeps. Some can hold personal or user-supplied data and keep their short original lifetimes, which this version does not lengthen: the IP addresses and the Amelia customer IDs cached for a privacy request, which are removed only while that request still exists on the site, so a request deleted before the plugin leaves them to expire (one hour); and the copy of a memory form that failed to save, which can include text that was submitted but never stored (ten minutes). Pro chat approvals issued before the deletion stop working, because the key they are signed with is deleted. Entries written by older versions that cannot be identified keep the expiry they were written with.

== Changelog ==

= 2.12.0 =
Closes more private data in the database tools, and fixes undo for linked translations, returning connections and shared images.

* Changed, may affect you: the query tool no longer reads customer names, emails, phone numbers, addresses, notes and IP addresses from the WooCommerce order tables, the email, IP address and browser of comment authors, WooCommerce sessions, or hidden fields (names that start with an underscore) of orders, order items, terms and comments, unless a site administrator switches that on under WPMCP > Opt-in operations. Totals, dates, status and other fields still work when the query names the columns instead of using a star. The row tools and the database search and replace leave the same values out.
* Changed: the query tool, row tools and search and replace never show WooCommerce API keys, webhook secrets, saved payment tokens or signup activation keys.
* Security: the checks of the query tool also cover database views, stored functions and copied tables, and the row tools no longer write to views. Updating is recommended.
* Changed: search and replace no longer searches or changes options that hold passwords, keys or tokens, and says so.
* Fixed: undoing a link between translations puts back every post it changed, not only the first.
* Fixed: a connection that comes back after its old undo points were cleared can undo its new changes again.
* Fixed: undoing an import or a starter page keeps an image that is used elsewhere on the site, and tells you where.
* Changed: find-unused-media looks in many more places, lists images it is not sure about separately, and reports an error when its search fails.
* Fixed: an ability of another plugin, called with the id of a revision, no longer changes the live post's fields. The refusal names the post to use.
* Fixed (Pro): wp post meta and wp post update through WP-CLI refuse the id of a revision.
* Fixed: an empty _meta added by another plugin no longer breaks a tool's entry in the tool list.

= 2.11.0 =
Starter pages and ready-made prompts, text changes inside Elementor pages, and stricter rules for hidden fields.

* Changed, may affect you: the query tool no longer reads the values of hidden fields of posts (names that start with an underscore) unless a site administrator switches that on under WPMCP > Opt-in operations. This includes WooCommerce prices, stock and SKUs and SEO fields: the product and SEO tools still read those. Field names, counts and lookups of other fields work as before. update-rows and delete-rows hide the same values, and the database search and replace leaves these fields out and says so.
* Changed: get-change-set hides the same values. Returning a whole change set for another site is refused while it carries such a field, until an administrator switches it on or opens the field. Page layouts, featured images and other fields are not affected, and applying a change set from its file works as before.
* Fixed: the query tool's check on option values also covers a few unusual ways to write the same read.
* Added: WPMCP > Prompts, a screen with ready-made prompts. Fill in your details, copy, and paste into your AI app. Five are free, and WPMCP Pro has 30 more and can open one in its Chat box.
* Added (Pro): twelve starter pages for small businesses, from bakery to law firm, as drafts in the block editor or Elementor. Ask your AI for one, or use WPMCP > Templates. Nothing about your business is made up, and one undo removes the page with its menu item and imported images.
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

= 2.9.0 =
WPMCP no longer advertises discount codes. Pro is sold at the prices on the pricing page.

* Changed: the WPMCP Pro banner in wp-admin and the answer an AI gives when you ask for a Pro tool no longer name a discount code. The code they named has ended. The link to the plans stays.
* Changed: for developers, the wpmcp_pro_banner_offer filter now starts with no coupon. A coupon and its percent are used only when both are valid.

= 2.8.0 =
Some plugins keep their content in hidden custom fields. You can now open one such field to your AI, on one content type, for reading or for editing. Everything stays closed until you do.

* Added: Hidden fields, under WPMCP > Opt-in operations. A site administrator opens one exact field on one content type, as read only or read and edit, after confirming what it means. Close it again at any time. Changes made on the screen are recorded in the governance audit log. Developers can use the wpmcp_protected_meta_allowlist filter.
* Changed: when an AI asks for a hidden field that is closed, get-post-meta and set-post-meta now say that access is off, where a person can open it, and that AI cannot switch it on. Before, the read came back empty. The full read names the hidden fields it left out, without their values.
* Never opened, whatever the list says: page builder layouts, orders and bookings, the fields WordPress and WPMCP use themselves, and fields whose name says they hold code, a password or key, or personal data. Using an opened field takes an administrator account.
* Added: set-post-meta accepts arrays, numbers and true or false, not only text. Text sent to a hidden field that holds an array is refused unless it is the array as JSON.
* Added: Simple Floating Menu buttons and settings can be edited this way. Each change goes through that plugin's own checks for links, icons, colors and sizes, and can be undone.
* Fixed: set-post-meta refuses the id of a revision and names the post to use. WordPress stored such a value on the live post, and the undo point did not cover it.

= 2.7.0 =
A mistaken undo can now be undone, and WPMCP tells you when its undo history takes a lot of database space.

* Added: an undo can be undone. A normal undo first saves the state it replaces and returns a recovery session. If the undo was a mistake, rolling back that session brings the change back, unless somebody edited the item since. File changes, database rows and newly created content are not covered, and the result says so.
* Added: Site Health and an admin notice say when the undo history takes more than 500 MB in the database. Nothing is deleted for you.
* Fixed (Pro): a limit you set for the undo history with the wpmcp_snapshot_history_limit filter now always applies. A limit set in a must-use plugin was ignored. If your site has one, undo points beyond it are removed after this update.

= 2.6.0 =
WPMCP works with WooCommerce 11.4 and Elementor 4.4.5 without notices, and includes a security update of WordPress's MCP library. Kadence pages edited on a staged copy keep their block ids. No content was lost.

* Fixed: WooCommerce 11.4 no longer shows an admin notice that WPMCP needs an update. WooCommerce asks for version 0.7.2 or later of the MCP Adapter, WordPress's own MCP library, and WPMCP now includes 0.7.4.
* Fixed: no more deprecation line in the debug log when Elementor 4.4.5 is active.
* Security: a connection request over 4 KB is refused. Before, a signed-in user could store a very large one in their own user record and block their own AI connections. No data was exposed. The limit comes from an update to the MCP Adapter, and WPMCP also applies it when another plugin loads an older copy.
* Added: a page snapshot can list which settings each element overrides on tablet and mobile (Elementor and Bricks).
* Fixed (Pro): Kadence blocks keep their ids when a page is edited on a staged copy and published.
* Fixed (Pro): two changes to the same FunnelKit contact or automation, support ticket or SureCart product can be undone in either order when they do not touch the same thing. Undoing a session no longer brings back one of these changes that was undone before.

= 2.5.2 =
A fix release for undo and page builders. Undo works on a Cornerstone page after someone has viewed it, and edits in BeTheme, Cornerstone and Oxygen 6 that visitors would not see are refused. No content was lost.

* Fixed: a change to a Cornerstone page can be undone after someone has viewed the page. Cornerstone stores the page's generated styles again on a visit, and undo took that for a later edit and refused.
* Fixed (Pro): BeTheme, Cornerstone and Oxygen 6: an edit to a shared element (a global section or wrap, a component) that the page would not show to visitors is now refused, with what to edit instead. Before, the edit was saved and reported as done.
* Fixed (Pro): Elementor Pro: a colour or other style changed on a global widget, and its undo, now shows on every page that uses the widget. Before, only the text did.
* Fixed (Pro): two steps added to a FunnelKit funnel can be undone in either order. Before, undoing the older one first made the second undo stop.

= 2.5.1 =
A fix release for page builders. An edit in Divi, Bricks or WPBakery is now shown to visitors, or refused with the name of the element to edit instead. No content was lost.

* Fixed (Pro): Divi and Bricks: an edit inside a shared element (a Divi global module, a Bricks global element or component) that the builder would not show to visitors is now refused, with the name of the element to edit instead. Before, the edit was saved and reported as done, but the page did not change. Page reads list the shared elements.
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
A fix release, mostly for undo: undoing an AI change no longer overwrites what a person or a later session changed since, and the undo preview shows what a partial undo would do. Also fixes for scheduled posts, mistyped email addresses, ACF, Amelia, Stage-first and Elementor 4 pages.

* Fixed: undo keeps what other people and later AI sessions changed. Undoing an older change to a term, user, comment, redirect, order, webhook, shipping zone or tax rate could put the whole record back over a newer edit without a warning. Each part is now compared first: an edit to the same part makes the undo refuse and name it, and edits to other parts are kept.
* Fixed: undoing a session that created something (a post, page, product, coupon, menu item, image or user) removed it together with changes another session or a person had made to it since. The undo now refuses and says what changed.
* Fixed: undoing a session left behind users, products, variations, coupons and customers the session had created and then edited, or brought back items the same undo had just removed. A created customer who has an order is kept.
* Fixed: the preview of a partial undo (mode non_conflicting) said nothing would be restored. The preview now follows the mode you ask for, and lists what would be restored and what would be skipped. When a partial undo has to skip everything, it says that nothing was restored.
* Fixed (WPMCP Pro): the same protection covers FluentCRM and MailPoet contacts, Amelia records, bookings, memberships and subscriptions. Undoing an old subscription change never moves a payment date back over a renewal.
* Fixed (WPMCP Pro): undoing a change to something deleted since (a FunnelKit funnel or automation, a support ticket, a SureCart product) restored nothing but was recorded as undone, and for a funnel that blocked undoing the delete. It is now refused, the preview says so, and undoing the delete works.
* Fixed: scheduling a post without a date published it at once. It is now refused.
* Fixed: a mistyped email address is refused when creating or changing a user, editing a comment, restricting a coupon or importing contacts. It used to be stored with characters removed, which could be another person's address.
* Fixed (WPMCP Pro): with Amelia 2.4.17, customer messages for a new booking could go out although the AI app did not ask for it. They are held again unless notify is true.
* Fixed: every ACF write now takes the same checks. Names that are not ACF fields are refused by the acf-write update-fields operation too (it used to write them as plain post meta), limits and types are checked inside groups, repeater rows and flexible layouts, and text where a group or row belongs is refused. JetEngine date fields refuse dates that do not exist, such as 30 February.
* Fixed: with Stage-first on, an AI app could unpublish or trash a live Elementor page, edit it and publish it again. That is now refused. Stage-first covers Elementor edits; the readme now says so.
* Fixed (WPMCP Pro): a new MailPoet campaign keeps its preview text.
* Fixed (WPMCP Pro): on a page with an Elementor 4 atomic element, adding or editing a classic container or widget was always rolled back. Those edits work again.
* Fixed (WPMCP Pro): global colour and typography updates refuse entries they cannot use instead of answering success, and settings on a global widget instance are refused with the name of the template to edit.
* Improved: every list input says what it holds, get-widget-schema shows how to write links, images, sizes and attributes of atomic widgets, list-widgets filters by atomic, and tools that need WooCommerce, ACF or Elementor stay off the tool list while that plugin is inactive.
* Fixed: the message shown when Application Passwords are unavailable over plain http gives the right reason.
* Fixed: when Elementor cannot render a page an AI app is reading, a widget list read later in the same request no longer shows extra tablet and mobile controls.

= 2.4.0 =
Page checks: after an edit, an AI app can ask up to 10 yes or no questions about the published page, the title in the browser tab included, and get each answer back as pass, fail or inconclusive in one small call. Also WordPress 7.2 support, a fix for edits undone with "Verification failed" for users who cannot post unfiltered HTML, a fix for Elementor edits on imported pages, and a free 14-day Pro trial.

* New: page checks on get-rendered-html. After an edit, an AI app sends up to 10 checks about the page a logged-out visitor receives: h1_equals (the main heading), title_equals (the title in the browser tab, with the site name the theme or SEO plugin adds), text_contains and text_absent (text that must be there or must be gone) and link_equals (where a link with a given text points). Each comes back as pass, fail or inconclusive with a reason, and checks_only leaves the page itself out of the answer, so confirming an edit takes a few hundred bytes instead of the whole page. Nothing uncertain passes: a page that redirects, is over the size cap or cannot be read for sure gives inconclusive.
* Fixed: get-rendered-html reported a page cut at its 1 MB cap as complete. It now says the page was cut.
* Tested with WordPress 7.2 (Tested up to: 7.2).
* Fixed: block edits, template and template part saves and pattern detaches by a user without the unfiltered_html capability (authors and contributors, site admins and editors on a multisite network who are not super admins, and every user on a site that sets DISALLOW_UNFILTERED_HTML) were rolled back with "Verification failed; change rolled back" when WordPress only reformatted the saved markup, for example by writing tag attributes in another order. WordPress 7.2's new HTML filtering does that on nearly every save, so on 7.2 almost every such edit was refused. Each write is now checked against what WordPress actually stored, and the content hash returned is that of the stored content, so the next edit chains correctly. A save that would change what the content means is still refused and rolled back.
* Fixed (WPMCP Pro): Elementor edits (batch-update, update-element and the other Elementor write tools) failed and were rolled back on a page whose stored data had an element with empty settings saved as {} instead of [], which happens with imported or hand-made pages but not with pages saved in Elementor's editor. Empty element settings are now read as empty, however they were stored, and the edit goes through.
* Fixed (WPMCP Pro): with Elementor Pro active, every Elementor edit to a page that holds a global widget, and adding a global widget with add-widget, failed and was rolled back with "The write did not store the intended element tree". Elementor Pro saves a copy of the global widget's settings into each instance on the page, and the check after the write read that copy as a change. The check now accepts exactly that copy, and still refuses a save that changes which global widget an instance shows, or settings written into an instance, which Elementor Pro would throw away.
* New: try WPMCP Pro free for 14 days, no card needed. WPMCP > Upgrade has a "Start your free 14-day trial" button; when the trial ends nothing is charged, the Pro tools stop and everything free keeps working.

= 2.3.0 =
A feature release. Elementor reads are now part of the free plugin, ChatGPT can search and fetch your content, an AI app can send several tool calls as one plan and undo the whole plan in one step, and a new Stage-first switch has the AI edit a copy of a published Elementor page and show you the difference before it goes live. Elementor 4 sites get much fuller support. Read "Changed defaults" before upgrading a store, an Elementor site with Theme Builder templates, or a site that installs plugins through an AI app.

New:

* Elementor reads are free. Without WPMCP Pro, an AI app can now read Theme Builder templates and their display conditions, global classes, global variables, dynamic tags and the add-on module lists, see an Elementor page's element tree in get-page-snapshot, search Elementor's icons, and preview an Elementor layout with build-page dry_run. Element-level page reads (get-elementor-data, find-element) and every Elementor write stay in WPMCP Pro.
* ChatGPT search and fetch: two read-only tools named search and fetch, the names ChatGPT's connectors and deep research look for. search finds posts and pages the signed-in user may read; fetch returns one of them as plain text with its link. Private posts of other users, password-protected text and code-carrying post types stay out.
* Compact tool mode advertises seven tools: search and fetch join list-tools, get-tool-schema, call-tool, get-connection-info and get-site-context, so ChatGPT finds them on a compact connection too. A site that does not want them there removes wpmcp/search and wpmcp/fetch with the wpmcp_compact_exposed_abilities filter.
* run-plan: an AI app can send several tool calls as one plan (up to 20 steps; a step can use an earlier step's result, repeat over a list of up to 50 items, or run only when a condition holds) and get one answer back instead of one round trip per call. Every step goes through the same permission, approval and safety checks as a direct call, and dry_run lists what a plan would write before anything runs. Plans that only read run on every site; plans with write steps need WPMCP Pro. A step that needs your confirmation is never confirmed by the plan: it waits for you as a direct call would.
* One undo for a whole plan: everything a plan changed is one entry in Agent History with one Restore, counts as one entry toward the undo history limit, and is undone in one call (rollback-session with the plan's run id), with a result for each change. A plan that stops part way says which changes it made so they can be undone.
* Stage-first editing (WPMCP > Opt-in operations, off by default). With it on, the AI cannot make Elementor edits to a published page directly: it makes a staged copy (duplicate-post with stage:true), shows what publishing would change (diff_stage: title, content, excerpt, terms, custom fields, and the Elementor elements added, removed and changed), then publishes the copy (publish_stage). After an AI app connects, the Connection screen suggests the switch on sites with Elementor. diff_stage and the publish check below also work with the switch off.
* publish_stage reads the page back after publishing and reports any field another plugin or filter changed on the way (verified: false with the fields named), with a hint to undo.
* Code mode, for AI apps that write code to call tools: get-tool-types returns TypeScript declarations for tools by name or by search. call-tool takes select (return only the fields asked for) and max_items and max_bytes (with a note when the answer was cut). list-tools search ranks its hits, caps them with limit, shows each hit's call signature, understands common synonyms, and a hit that is unavailable says why. See docs/code-mode.md.
* Output schemas: the 40 most used read tools now describe the fields of their answer, so AI apps and code know what to expect.
* Elementor 4: get-widget-schema gives typed settings for atomic widgets, and list-global-classes and list-global-variables say which classes and variables are in use. WPMCP Pro: atomic widgets accept their settings in the shape Elementor 4.3 stores (links, images, attributes), with breakpoint and state variants, global variables bound in style settings, dynamic tags, and classes added or removed one at a time; style updates merge with the existing style; composite elements get their default children; e-grid can be created and build-page accepts e-flexbox and e-div-block containers; get-elementor-data lists a page's components and each element's interactions. Also in WPMCP Pro: replace-literal-with-variable (swap the hard-coded colours and sizes on a page for a global variable, previewed first, undoable) and update-kit-settings (the kit's buttons, form fields, images, lightbox and layout settings, undoable).
* Elementor reports: get-global-settings with analyze:true reviews the site's design system across its Elementor pages (palette, type and spacing scale, hard-coded values) and can return it as a short guide; it also reads buttons, form fields, images, lightbox and every active breakpoint. get-page-snapshot reports hard-coded colours and fonts, warns about widgets that cannot render, and adds a compact element tree. get-rendered-html with render_map lists the elements missing from the page visitors see, those hidden on a device, widgets that render nothing and broken images, with a recipe for taking screenshots.
* Elementor widget catalog: loop grids and carousels, nested tabs and accordions, forms (field options, width, step and submit actions), posts and portfolio queries, link in bio, contact buttons, floating bars, global widgets, and the WooCommerce widgets of Elementor Pro, each with typed settings (get-widget-schema) that are checked before a write. list-widgets reports each widget's source plugin and whether it is atomic, and filters by them.
* Theme Builder validation (WPMCP Pro): a display condition that names a page, post or term that does not exist, is in the trash or is of the wrong type is refused before it is saved. Loop item templates are checked as loop items, template listings show their conditions and types, and conditions can be cleared in one call.
* JetEngine definitions, as operations on theme-read and theme-write: jetengine-get-config, jetengine-list, jetengine-get and jetengine-list-vocab read JetEngine post types, taxonomies and meta boxes. WPMCP Pro: jetengine-create, jetengine-update and jetengine-delete change them through JetEngine's own endpoints, off until the site opts in (wpmcp_enable_jetengine_definitions_write, or WPMCP > Opt-in operations). Update and delete need the definition's expected_hash, slug renames are refused, and delete removes the definition only, never its posts or terms. Each write is snapshotted and undone with rollback-operation.
* JetEngine typed field values on posts, terms, users and options pages: jetengine-list-options-pages and jetengine-get-values (describe:true adds each field's type and accepted input). WPMCP Pro: jetengine-update-values checks each value against its field (numbers, switches, dates, options, related posts and media, repeater rows), stores it the way JetEngine's editor does, reads it back, and is undone with rollback-operation. It shares the JetEngine write opt-in (wpmcp_enable_jetengine_write).
* JetSmartFilters filters: jetsmartfilters-list, jetsmartfilters-get, jetsmartfilters-list-vocab and jetsmartfilters-find-usage (the pages, posts and templates that use a filter). WPMCP Pro: jetsmartfilters-update (needs expected_hash) and jetsmartfilters-trash (an unconfirmed call shows where the filter is used; confirm:true trashes it through JetSmartFilters' own Move to Trash), off until the site opts in (wpmcp_enable_jetsmartfilters_write). Both are snapshotted, and rollback-operation undoes them, taking a trashed filter back out of the trash.
* FunnelKit: get-funnelkit-checkout-fields and get-funnelkit-funnel-page read a checkout form and a step page. WPMCP Pro, with Funnel Builder Pro: A/B experiments are listed and read, and start-funnelkit-experiment and stop-funnelkit-experiment are snapshotted and undone with rollback-operation.
* Integration modules can declare their own undo point types, which capture and rollback-operation now use, with the capability the type names. A type whose module is not active is refused on capture and on undo, so no write runs without an undo point.
* A write that names no session is recorded under the connection's own session, so one chat's changes are undone together; rollback-session accepts session_id "current".
* Audit rows name the WordPress user and how the app signed in, the request log names the AI app and the user separately, and a refusal names the first permission check that failed.
* The JetEngine, JetSmartFilters and FunnelKit page, checkout and experiment operations are not in the wordpress.org directory edition.

Changed defaults:

* WPMCP Pro: changes that reach many pages ask first. update-global-class (a style change) and update-global-variable (a new value or type) on a class or variable that more than one page uses, Elementor kit colour and typography updates, and set-template-conditions on a published Theme Builder template return a preview of the pages affected and change nothing until the call says confirm:true. A rename needs no confirm.
* Tools for a plugin that is not active (ACF, and the Elementor and WooCommerce tools as before) stay off the tool list, but list-tools with include_unavailable now names them, and calling one says which plugin to activate instead of reporting an unknown tool. The ACF tools keep working with ACF Pro and its forks.
* Completing, processing, cancelling or refunding an order with update-order-status is now confirmed by you, not by the AI. confirm:true in the AI's call no longer counts. If your AI app can ask you (MCP elicitation), it shows a Confirm or Decline prompt every time, and the order changes only after you confirm. If it cannot ask, nothing changes: the reply is approval_required with an approval_id, a notice in wp-admin lists the request with Approve and Deny, and the AI repeats the same call with that approval_id within 10 minutes of your approval. An approval is used once and only for that exact call. Held customer emails still come back in follow_up and go only through send_held_email.
* WPMCP Pro: woo-write subscriptions.update-status, subscriptions.cancel, subscriptions.update-next-payment to an earlier date or within the hour, and refunds.create are confirmed the same way. One confirmation covers one call, a batch included. Approvals in the Pro chat in wp-admin already count as yours.
* While the install-activation opt-in (wpmcp_enable_install_activation) is off, activate-plugin and switch-theme refuse a plugin or theme that WPMCP installed with install-plugin or install-theme, with opt_in_required, so installing and then activating in a second call no longer gets around the opt-in. A plugin or theme a person installed (wp-admin, WP-CLI, an upload) activates as before. WPMCP remembers what it installed until that plugin or theme is deleted. With the opt-in on, install and then activate works.
* Code in page builder data needs the unfiltered_html capability, the rule WordPress already applies to scripts in content: custom CSS, raw attributes, dynamic content that outputs HTML, and style values that would break out of their CSS rule, in Elementor kits, Bricks, Breakdance, Oxygen 6, Divi 5, Beaver Builder, Thrive Architect, BeTheme, Kirki, Avada, Brizy and SiteOrigin. Administrators of a single site have it; other users, and site administrators on a network, are refused with a message naming the value.
* Whole-site writes need unfiltered_html too: restoring a backup, receiving a site archive, rewriting site URLs, searchreplace-run, the database row tools, and update-option on page builder options. update-option checks values for markup WordPress would strip and for serialized data for users without it.
* With database writes on (wpmcp_enable_db_writes), insert-row, update-rows and delete-rows refuse WPMCP's own option rows (every wpmcp_ option, such as the tool switches, opt-ins and rollback approvals) and the options the option tools lock, whether named in the data or matched by the where clause.
* apply-change-set asks, for each entry, the tool that would make that write alone (create-post or update-post, create-term or update-term, add-menu-item or update-menu-item, the site template and Elementor tools, create-global-class, update-option for theme mods). A tool or domain switched off on the site, or not open to the user, refuses that entry (listed under refused with the tool it requires); the rest of the change set applies.
* apply-change-set no longer writes carried meta a user without unfiltered_html could not write with set-post-meta: protected and page builder keys (an Elementor layout among them), values WordPress would strip, and values holding serialized data. Each such key is skipped and listed under refused; the rest of the change set applies. Featured images, page templates and attachment data still travel. On a network this includes site administrators.
* build-page takes the permission of the tools whose writes it repeats: the Elementor dialect is refused while the Elementor tools are switched off (wpmcp/update-element), and a featured image or image node must be media the caller may read (media of another user's private post is refused). Both are reported by dry_run.
* import-content imports post meta through the same checks as set-post-meta: protected keys (those starting with an underscore, such as _elementor_data or _wp_page_template) are never imported, and for a user without unfiltered_html neither are page builder rows or values holding markup WordPress would strip or serialized data. Skipped keys are listed under meta_refused. import-bundle includes PHP snippet items only when create-php-snippet is permitted.
* WPMCP Pro: create-popup and set-popup-settings refuse popup settings that hold markup WordPress would strip (a script in custom CSS, say) for a user without unfiltered_html, as update-page-settings and import-template already do. On a network this includes site administrators.
* Reads follow each post's permissions more closely: get-post, get-post-meta and get-page show a caller who cannot edit the post only its public custom fields and no custom fields for a withheld post, media listings follow the parent post, bbpress-get-topic follows the forum's visibility, unregistered post types return nothing below manage_options, and ACF get-options asks the options page's capability and returns only that page's fields.
* Undoing an update-user profile edit no longer brings back a role or user level changed since (an administrator's demotion stands, with a warning naming the key), and no longer removes usermeta another plugin added since; only keys the edit itself wrote are removed. Undoing an Ultimate Member role change still puts the roles back.
* WPMCP Pro: Amelia writes (bookings, customers, services, employees, events and settings) are off until the site opts in (wpmcp_enable_amelia_write, or WPMCP > Opt-in operations), because they reach real customers and their calendars. Amelia reads are unchanged.
* WPMCP Pro: amelia-add-event-attendee no longer runs Amelia's post-booking actions (customer and employee messages, connected calendars, Zoom and webhooks) unless the call says run_integrations:true; notify:true without it is refused with notify_needs_run_integrations. The reply says which actions ran or were skipped. Every Amelia and CRM write description now names the mail, calendar or automation it can start and what controls it.
* WPMCP Pro: amelia-book-appointment, amelia-reschedule-appointment and amelia-set-appointment-status are refused unless the call says run_integrations:true (integrations_need_run_integrations), because Amelia always runs its integrations on a new, moved or changed appointment (employee and admin messages, connected calendars, Zoom and webhooks) and has no switch to skip them. The appointment's own checks (not found, a time that does not exist, no change) answer first. Customer email and SMS stay held unless notify:true.
* WPMCP Pro: every FluentCRM and MailPoet write is off until the site opts in (wpmcp_enable_crm_write, or WPMCP > Opt-in operations), because contacts, lists and tags start double opt-in mail and automations and send-test-campaign sends mail. Each says so in its description. send-campaign keeps its own opt-in (wpmcp_enable_crm_send). CRM reads are unchanged.
* Google Site Kit reports (get-search-console-summary, get-search-console-queries, and get-analytics-summary and get-top-pages through Site Kit) are read in process as the signed-in user, so Site Kit's own access rules apply and a refused or failed read is a clear error, never zeros. A user who has not connected Site Kit to Google is refused with wpmcp_sitekit_shared_refused unless the site allows reads through Site Kit's dashboard sharing (wpmcp_enable_sitekit_shared_reads, or WPMCP > Opt-in operations).
* call-rest is not affected by the tool and domain switches on the Abilities screen, and now says so.

Security:

* App registration (OAuth) is harder to abuse: at most 30 new registrations an hour per site on top of 5 per caller, a request body over 16 KB is refused before it is read, at most 10 redirect addresses of 2048 bytes each, app names are capped at 200 bytes and stored as plain text, and the oldest app that never signed in makes room at the cap. The consent screen labels a name the app chose itself as not verified, says where an app's details are published, and warns about an app registered in the last 15 minutes. The Connections screen warns when the store of registered apps is near its cap. The registration key can be read from one proxy header the site names.
* sideload-image fetches through the same guard as other remote images, CSS url() targets are read as a browser reads them before the same-host check, and the proxy refuses control characters in forwarded headers.

Fixes:

* Undo: restoring a page closes the output buffers a page builder leaves open, undo of a global class delete restores its linked pages as one unit and the history limit keeps that unit whole, FunnelKit's cached step data is cleared after an undo, and a changed A/B experiment is refused before its undo point is used.
* find-replace-content: a resumed run skips posts already changed, its dry run counts only the posts still to change, and another replacement in the same session is a new pass.
* Elementor: page writes keep empty settings objects as Elementor stored them, update-widget keeps repeater item ids, add-widget dry_run works without expected_hash, settings at a widget's own default pass validation (also for Essential Addons and ElementsKit Lite widgets), global class variants refuse breakpoints that are not active, and delete-global-class can force a delete when the usage scan was cut short.
* The content extractor reads Elementor's rendered content with link and button names and the element id of each item, and notes content hidden on mobile. search-content counts only stale index rows as hidden.
* The mail check reads SMTP mode set through a pre_wp_mail hook as SMTP, WP-CLI skips the licensing activation redirect, and OAuth discovery keeps the port of a network site's domain.

= 2.2.2 =
A fix release: Claude Desktop connects again with the downloaded extension. The license activation, Agent History and Upgrade screens are redesigned.

Fixes:

* Claude Desktop could not connect with the downloaded extension; fixed. Download the extension again from WPMCP > Connection after updating. Large answers are no longer cut off, and when a connection fails the extension now says what to fix (wrong application password, no server at the address, a web page instead of the server, or the site unreachable) (#1470).
* Sites with plain permalinks (Settings > Permalinks set to Plain): the address on the Connection screen and in the Claude Desktop extension now works there, so AI apps can connect without pretty permalinks (#1470).

Improvements:

* The license activation screen and its resend dialog have the WPMCP look. The fields and steps are the same.
* Agent History is redesigned: each change shows what changed, on which item and as which user, and the AI app when known. Changes are grouped by day with filters (all, can be restored, undone), repeated edits to one item fold into one entry with a Restore for each edit, and Restore shows its progress and reports a failure instead of reloading silently (#1468).
* The Upgrade screen has the WPMCP look. Plans, prices and offers are unchanged (#1468).

= 2.2.1 =
A fix release for BeTheme sites on versions before 27.0.

Fixes:

* BeTheme versions before 27.0: BeBuilder pages built or edited through WPMCP now keep their text and settings where the theme reads them; pages saved by earlier versions are repaired on the next edit.

= 2.2.0 =
A fix and security release. Writes that email customers, move money, run code or switch on site-wide changes now ask first or need the site's opt-in, reads follow each post's permissions more closely, and build-page undo no longer removes a page that was published or edited after it was built. Read "Changed defaults" before upgrading a store or a site that schedules events or installs plugins through an AI app.

Changed defaults:

* JetEngine field values are covered by the JetEngine write opt-in (wpmcp_enable_jetengine_write) however they are written. While it is off, set-post-meta, the meta argument of create-post and update-post, and find-replace-content over meta_keys refuse a key that JetEngine registers as a field of the post's type, with opt_in_required. Other meta keys are written as before.
* Pods and Meta Box field values are covered the same way by their write opt-ins (wpmcp_enable_pods_write, wpmcp_enable_metabox_write). While one is off, those generic meta writers refuse a key that Meta Box registers for the post's type, or a field of the post type's Pods pod when the pod stores its values in post meta, with opt_in_required. A pod with table storage keeps its values in its own table, so a meta key of the same name is still written.
* WPMCP Pro: set-jet-elements-modules is off by default, like the other JetElements and JetEngine writes, because switching a module off removes its widgets from every page. Opt in under WPMCP > Opt-in operations, group "JetElements: switch widget modules on or off site-wide", or with the wpmcp_enable_jet_elements_write filter. get-jet-elements-modules and list-jet-elements-widgets need no opt-in.
* get-analytics-connection-status reports connected: false for the wpmcp_analytics_config option, which holds no Google token, and for Google Site Kit, which WPMCP cannot confirm without a read. A new site_kit_setup field says whether Site Kit's own setup is done.
* update-order-status no longer emails the customer by default. Each email it holds comes back in the reply's follow_up: which WooCommerce email it was (never the address), a question for the AI to ask you, and the exact call that sends it. The AI asks rather than decides. That call is update-order-status with send_held_email and the status the order is in: it sends that one email through WooCommerce's mailer, changes nothing else, is refused if the status has changed since, and is recorded in the audit log. Pass notify:true to send WooCommerce's usual customer emails at once. Store emails to the admin still go.
* update-order-status needs confirm:true for a move to processing, completed, cancelled or refunded, because a payment gateway may capture or void a payment on it. Other moves need no confirm. Undo restores the status only and sends the customer no email; it does not reverse stock or gateway changes, and the reply's side_effects says so.
* add-order-note with customer_note:true still shows the note to the customer, but emails it only with notify:true. Otherwise follow_up offers add-order-note with resend_note, which emails that note once. id is now the only required field, since these send calls need no status or note text.
* WPMCP Pro: woo-write orders.create emails the billing address only with notify:true, and orders.add-note emails a customer note only with notify:true; both return a follow_up for what they held. subscriptions.update-next-payment needs confirm:true when the new date is earlier than the current one or within the hour, because that brings the renewal charge forward.
* schedule-event only queues again an event the site already has, with the exact args it is stored with (see list-cron-events). To schedule other hooks, list them in the wpmcp_schedule_event_allowed_hooks filter, or open the wpmcp_enable_run_cron_event opt-in, which also allows any args.
* install-plugin and install-theme refuse activate: true (opt_in_required, before anything is downloaded) unless the site opts in with add_filter('wpmcp_enable_install_activation', '__return_true'); installing without activating works as before. Activation runs the package's code at once; an undo deactivates it but cannot take back what that code did. Without the opt-in, install without activate and activate the package with activate-plugin or switch-theme, or in wp-admin.
* activate-plugin (and install-plugin's activate step) refuses plugins that run PHP entered in wp-admin (Code Snippets, WPCode and similar) while PHP execution is off, and file managers while filesystem writes are off. Open WPMCP_ALLOW_PHP_EXEC or wpmcp_enable_fs_writes first. Sites can list more plugins with the wpmcp_code_exec_plugins filter.
* The generic tools (create-post, update-post, duplicate-post, set-post-terms, set-post-meta, insert-row and update-rows) no longer write WPCode snippets. Use the WPCode ops, which check the site's opt-ins for code. Reads are unchanged. Sites can add other code-carrying post types with the wpmcp_code_store_post_types filter.

Fixes:

* The Google Site Kit report tools (get-search-console-summary, get-search-console-queries, and get-analytics-summary and get-top-pages through Site Kit) no longer return zeros as a success when the read fails. Site Kit not set up, no signed-in user, Site Kit refusing the request (401 or 403), another Site Kit error, a failed request and an answer that is not a report each return a clear error (wpmcp_sitekit_not_connected, wpmcp_sitekit_no_user, wpmcp_sitekit_unauthorized, wpmcp_sitekit_error, wpmcp_sitekit_request_failed, wpmcp_sitekit_unexpected_response). Site Kit's Search Console row list is now read, and GA4 report requests name their metrics. The wpmcp_analytics_config option returns wpmcp_analytics_configured_unsupported instead of zeros. The tool descriptions now say that Site Kit reads usually fail in this version; reading Site Kit as the signed-in user is planned.
* find-replace-content no longer edits post_content that a page builder overwrites or ignores. Pages built with Elementor, Bricks, Beaver Builder, Breakdance, Oxygen (classic and 6), Thrive Architect, Cornerstone, BeTheme, Brizy, SiteOrigin Page Builder, Kirki or Visual Composer have their content skipped with the builder named (skipped[].builder) and stay unchanged; titles, excerpts and meta are still replaced. Divi 4, WPBakery, Avada and Flatsome pages are still replaced, but only when every shortcode tag, its order and its attribute names survive and no quote is added to or removed from a tag; otherwise that post is skipped.
* find-replace-content is bounded. The before and after copies a scan keeps have a 32 MB budget (filter wpmcp_find_replace_max_bytes, lower only), and the scan and the apply each have a time budget of half of max_execution_time, or 30 seconds without one (filter wpmcp_find_replace_time_budget). A scan past either budget reports truncated with truncated_reason (bytes, time or max_matches) and is not applied. An apply past its time budget stops between posts and reports complete: false and remaining; the same call again with the returned session_id carries on, and one rollback-session undoes every run.
* build-page undo: a page that was published or edited after build-page created it is no longer deleted by an undo. The undo refuses with a conflict that says what changed; preview: true shows it, and a forced undo needs a WPMCP site manager's approval in wp-admin, with a recovery point saved first. For build-page undo points recorded before 2.2.0, a draft that was published since is still detected; other edits are not (#1445).
* build-page with spec.menu needs the same permission as adding a menu item (add-menu-item). A caller without it is refused before anything is written: no page, no snapshot, the menu unchanged (#1446).
* Revisions and autosaves (get-revision, list-revisions, diff-revisions and get-page with a revision) need permission to edit the post they belong to, as WordPress's own revisions screens do. Reading a published post is unchanged (#1447).
* get-builder-content with scope templates, and the other builder template reads, return only the templates the caller can read; other users' drafts, private and password-protected templates are left out (#1447).
* WPMCP Pro: the Avada design_system read leaves out options that hold credentials or code (API keys, secrets, tracking and custom code) for a user who cannot edit theme options, and lists their names under options_withheld (#1447).
* Meta Box get-fields and update-fields take only the fields registered for the post's type; another key is refused. A field stored under a protected key needs permission to edit the post (#1447).

= 2.1.0 =
Fixes the custom Elementor widget crash, and makes Elementor writes and undo safer: every Elementor tree write needs the page's current hash, widget settings are checked against the widget's own controls, and undo checks for later changes before it restores.

Undo history from earlier versions:

* Undo history recorded before 2.1.0 cannot be conflict-checked, so restoring it requires approval in wp-admin; a preview is available. Undo points recorded after the upgrade are conflict-checked.
* The same rule covers any undo point without a recorded fingerprint: a default undo refuses it, preview: true shows what a restore would change, and a WPMCP site manager can approve the restore in wp-admin, with a recovery point saved first. A forced undo that cannot be verified afterwards is reported as incomplete, never as restored (#1438).

Fixes:

* Improved uninstall cleanup on sites using persistent object caching. WPMCP removes identifiable cache entries when data deletion is enabled and limits newly written transients to a maximum lifetime of seven days (#1437).
* WPMCP Pro: a published custom Elementor widget no longer breaks Elementor pages and the widget tools (list-widgets, add-widget) for every widget type on the site. The bug was present since 0.8.0. An updated custom widget spec's new controls now reach validation at once (#1429).

Undo checks for later changes:

* Before restoring, rollback-operation and rollback-session compare what they would restore with what the operation left, limited to the parts the write changed. A change made since by a person, another plugin or a later operation is a conflict; changes outside those parts are kept. Caches a plugin rebuilds on its own are dropped and rebuilt, never restored backward (#1421, #1432, #1434).
* mode: strict (the default) refuses the whole undo on any conflict with rollback_conflict, and nothing changes. preview: true restores nothing and lists each object with its conflicts. mode: non_conflicting restores only the objects without a conflict and reports partial: true with skipped_conflicts (#1421, #1425).
* An undo holds the mutation locks of every object it restores and is refused while another user holds the WordPress edit lock on a post it would restore (#1427).
* mode: force restores over conflicts only after a WPMCP site manager approves it in wp-admin; the approval is single use, expires after 10 minutes, and what it overwrites is saved first as a recovery session that can itself be undone (#1430).
* Undoing a theme switch restores and verifies both theme settings together. If restoration cannot be verified, WPMCP attempts to restore the previous settings and explicitly reports whether that compensation succeeded (#1438).
* The audit entry of a forced restore names the approval that authorized it (#1442).
* preview: true makes the strict undo's own pre-write decision: it lists both theme settings through either half of a theme switch, and reports each refusal the undo decides before it consumes an approval, claims or writes, with the undo's message and code (refused, refusal_code), including a file write whose backup is gone, a db_rows snapshot that no longer fits its table and a created post that changed since. It never promises success: rechecked_under_lock and decided_during_write name what only the undo can find out. A rollback-operation refused with restored: false now names the reason in refusal_code too, also when another undo claimed it first or its write was kept by its own checks (#1442).
* TablePress undo is scoped to the tables the write touched, so a table added beside it is kept. Envira Gallery and Kadence Forms undo were rechecked under the strict conflict check (#1434).

Elementor (WPMCP Pro):

* Every Elementor element tree write (add, update, move, remove, duplicate, batch, generate, templates and page settings) now requires expected_hash: the data_hash from get-elementor-data or from the previous write's response. Without it the write is refused with expected_hash_required, naming the read tool; with a stale one it is refused with stale_expected_hash and nothing is written. AI apps that wrote without a hash must read the page first (#1412, #1418).
* Protected write path: the tree is saved through Elementor's own document save, read back and compared with the intended tree. On a mismatch it is restored and the call fails with mutation_failed; if the restore cannot be confirmed, the call fails with rollback_failed and the operation id, never a false "rolled back". Whole-number values no longer make a correct write look mismatched, and generated element ids are unique (#1406, #1412).
* When the stored Elementor data cannot be parsed, every write refuses with elementor_data_corrupt instead of replacing it, and points to the undo, revisions or a backup (#1412).
* Partial updates keep what they do not name: settings merge into the element, __globals__, __dynamic__ and map values (sliders, dimensions, links) merge per key, and null removes one key (#1416).
* get-widget-schema describes any registered widget, in summary or detailed mode. Widget settings are checked against that schema before anything is written: bad option values, units or ranges and unknown new keys are refused with invalid_settings and a suggestion for a close typo. Unknown keys the element already stores are kept, with a warning; allow_unknown: true stores new keys the schema does not describe (#1420, #1422, #1423, #1426).
* Elementor 4.x: the atomic elements switch is checked before atomic work; load markers Elementor 4.x writes when it merely opens a page no longer count as conflicts; enum values follow the installed Elementor, so the span heading tag added in Elementor 4.4.2 is accepted, and an unreadable schema refuses the write (#1408, #1432, #1433). Elementor 3.x sites get clear refusals for atomic-only tools (#1424).
* Elementor Pro documents: snippet locations, popup display settings and display conditions are written correctly, and the conditions cache is rebuilt after a restore (#1409).
* build-page accepts widget settings keys given on the node, as its schema documents (#1429).
* A pending chat approval is signed with a secret of its own per install, so a delete-all-data uninstall invalidates it. Chat approvals still pending during the upgrade to 2.1.0 must be requested again (#1437).

Connections and sign-in:

* OAuth and MCP client compatibility: dynamic client registration returns the full client information response, tokens are read on CGI and FastCGI hosts, reconnects no longer count against the registration limit, and token writes are safe under parallel requests (#1405). The consent screen refuses a registered value the sanitizer would change (#1384, #1392).
* MCP transport hardening: Origin validation, the OpenID jwks_uri, the PKCE verifier format, the redirect scheme policy, token revocation, and call-tool on a read-only connection (#1417).
* The OAuth client registration rate limit window is capped at 7 days, and a value that is not a positive number falls back to the default of one hour (#1437).

= 2.0.5 =
Fixes from testing: plugin activation next to old autoloaders, sign-in from desktop and terminal apps, clear messages after a connection is removed, an exact safety speed limit, and the Elementor editing skill in WPMCP Pro.

Fixes:

* Activating a plugin that bundles an old Composer autoloader (for example Modern Events Calendar Lite 5.21.2) no longer takes the site and the MCP connection down (#1348).
* The safety speed limit (120 actions a minute per user by default) now holds exactly when an AI app sends several calls at once (#1350).
* The Memberships skill and the Paid Memberships Pro tools are no longer offered after Paid Memberships Pro is deactivated (#1274).
* The activity log list keeps links intact (`wp-admin` no longer reads `wp-a***`) while still masking the login where it names the user (#1352).
* Amelia: creating a customer asks for a last name, which Amelia 2.4.16 requires, and names the missing field instead of Amelia's "Invalid customer data" (#1361).
* The Set Term Meta tool's value argument reaches MCP clients as a valid schema on sites with the MCP Adapter plugin 0.7 or later (#1362).

Connections and sign-in:

* OAuth sign-in from desktop and terminal apps that listen on a local port of their own (Claude Code and others) is no longer refused: an app registered for localhost, 127.0.0.1 or [::1] may return on any port of that address (#1351).
* After Revoke, Block or Forget on the Connection screen, the app's next request and token refresh say what happened and name your Connection page and MCP address (#1349).

WPMCP Pro:

* The Elementor editing skill is now served to AI apps (it was never registered).

= 2.0.4 =
Clearer rate limit refusals and wording, and purchases started in wp-admin are credited to the right source.

Usage and the safety speed limit:

* WPMCP sets no usage caps or credits: use your own AI app as much as your AI plan allows. A built-in safety speed limit, by default 120 actions a minute per user across all tools, stops a runaway agent from flooding your site, and site developers can change it with the wpmcp_rate_limit, wpmcp_rate_limit_window and wpmcp_rate_limit_enabled filters (see the new FAQ entry "Is there a usage limit?"). The WPMCP > Upgrade page now says this instead of "no usage limits" (#1344).
* A call over the limit gets a clearer refusal: it names the tool that was not run, the limit, how many seconds to wait before retrying, and how a site administrator raises the limit (#1344).

Upgrade page and offers (free plugin only):

* Purchases started in wp-admin (the upgrade banner, the Pro-only refusals and the WPMCP > Upgrade page) are now credited to wp-admin instead of being mixed up with website visits. Links from wp-admin to wpmcp-pro.com carry only the campaign name and the screen they came from (#1345).

= 2.0.3 =
Clear reconnect messages for AI apps, bad-argument refusals that say what to change, and a new Upgrade page.

Connections:

* Some AI apps may need to reconnect once after this update. A connection that was revoked, blocked, is still waiting for approval, or that the site no longer knows now holds no usable token, even when a token refresh raced the Revoke, Block or Forget click on the Connection screen. The app is not left guessing: the refusal (401) says what happened and names the exact Connection page of your site and its MCP address, also as connection_url and mcp_url, so you know where to approve, unblock or add it again (#1291).

Refusals:

* A refusal for a bad argument (invalid_args) now carries the standard refusal details, with the reason input_invalid and an action that names the argument to change (#1292).

Upgrade page (free plugin only):

* New WPMCP > Upgrade page: the WPMCP Pro plans with prices loaded from Freemius and a Yearly / Lifetime switch. The upgrade banner and the Upgrade links of the licensing menu and the Plugins screen now open it. It reads only the public price list and sends nothing about your site (see External services).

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

= 2.0.1 =
Faster, lighter admin and front-end loading; smaller operation listings for AI agents.

* Front-end pages and wp-admin screens load about 30 fewer WPMCP files on every request. The undo helpers of the integrations now load only when an undo runs, and the WP-CLI transport only under WP-CLI. Nothing else changes.
* list-operations is smaller on most sites. An operation whose plugin is not active on the site (dependency_met: false) is still listed with its name, mode, description, capability and flags, but without its input_schema, and the answer then carries a schema_note saying so. Pass args {"include_schemas": true} to get every schema as before. Operations that can run on the site keep their full schema.

= 2.0.0 =
Update recommended for all sites. WPMCP Pro is now separate from the free plugin, the Connection screen connects an AI app in four steps, plugin and theme updates can roll themselves back, and dozens of plugins gain integrations. Undo stays free, and this release includes the 1.2.2 and 1.2.3 fixes.

Changes you will notice:

* WPMCP Pro comes from your Freemius account, and the wpmcp.zip on GitHub is the free plugin: adding a licence to it no longer brings Elementor editing, the other page builders, the custom widget and block builders, WPMCP Cloud sync or the in-admin chat, which come with WPMCP Pro. Sites that run WPMCP Pro update it under Dashboard > Updates as before. On a site with the free plugin, activating WPMCP Pro switches off the free copy, and both use the same snapshots, history and settings (#1245).
* In the free plugin, Elementor support is the widget list, widget schemas and global settings (read) and CSS regeneration. Undo stays free: Restore on the History screen, rollback-operation and rollback-session (#1245).
* A site that goes back to the free plugin keeps showing the custom widgets and blocks, custom CSS and dynamic templates made with Pro (#1245).
* The Connection screen is rebuilt in three tabs. Connect an app walks four steps: pick the app (Claude Desktop, Claude Code, ChatGPT, Cursor, Antigravity or another MCP client), create the connection (an application password shown once with Copy, or OAuth sign-in for ChatGPT and the Claude connector), add it to the app (only that app's steps and its one snippet, or the Claude Desktop bundle), and check it against what WordPress recorded: the password's first use, the MCP session the app opened and its first tool call, or for an OAuth app its approval and token. Connections lists the passwords the screen issued (with Revoke), the OAuth clients and the scoped identities, and Settings holds the MCP switch, OAuth sign-in, management access, the uninstall choice and Advanced (#1257).
* Refusals keep their reason on the wire. A refused tool call now comes back as a tool result with isError: true over stdio and HTTP alike, including refusals from the integration pairs and the WooCommerce catalog, which used to arrive as successes. Each refusal carries one envelope three ways: a readable line, the envelope as JSON text, and _meta["com.wpmcp-pro/unavailable"]. The envelope holds the code and the message and, when the refusal has a reason code, the reason, who can act and what they do, a retry hint and a docs link (the readable line then starts "Unavailable (<reason>):" and ends with the link); a rate limit adds retry_after. A refusal carries no structuredContent (#628).
* Over HTTP with MCP 2025-11-25, WPMCP now answers tools/call on its own route itself, as it already did over stdio and MCP 2026-07-28, so every transport sends the same result. Breaking for clients that parse it: a tool that returns a single value (not an object or a list) now comes back as {"data": ...} instead of {"result": ...} (#628).
* A tool the site knows but does not offer to this connection answers with its refusal as a tool result: one switched off on the Abilities screen, one held until its plugin is active, and a Pro tool, which on the free plugin says that WPMCP Pro is not installed and links to the upgrade, and in WPMCP Pro without an active licence asks for one. Over stdio that replaces a -32602 JSON-RPC error; a name the site does not know is still a protocol error (#628).
* Undo checks the current user's rights and ownership. A user below administrator undoes only their own changes, so an Editor can no longer undo another user's change to a post; undoing a change takes the same capability as making it; rollback-session is all or nothing, so if one change in the session may not be undone by this user, nothing is restored; and a rollback-operation that the user may not run now returns an error instead of a result. list-operations, History and the Audit Log offer undo only where the user may use it.
* Undo of a user change no longer brings back login sessions or application passwords unless an administrator turns that on under Opt-in operations (on a network, a network administrator, for the whole network). Otherwise they keep their current values, and the restore result says which it left.

New:

* Safe plugin and theme updates: manage-updates with type plugins or themes plans, runs, reports on and restores updates. For each package it first keeps a copy of the folder, the database tables named after it and this site's options, updates through WordPress, then checks the home page, wp-admin and two recent posts. If the update fails, or a page that loaded before now errors, it puts the files, tables, options and active state back and names the package and the check that failed. Off until the site sets the wpmcp_enable_safe_updates filter in code; needs confirm:true; up to 5 packages per call (#843).
* Maps and store locators: WP Go Maps maps and markers, WP Store Locator stores and settings (a new store is a draft unless the call asks to publish it), and WP Maps maps and locations (read). An address without coordinates is geocoded with the site's own setup, and keys are never returned. Writes are off until the site turns them on (#907).
* OAuth: clients whose client metadata document signs in with private_key_jwt, as ChatGPT's does, are accepted, and the token endpoint checks their signed assertion (#1098).
* WPMCP_ROUTE_SCOPED_MCP, off by default: set it to true in wp-config.php and the MCP server loads only on MCP and WP-CLI requests, so other page loads skip registering the abilities. With it on, the REST index lists the MCP route only on MCP requests; leave it off on a site whose theme changes the REST prefix (#1209).
* The Connection screen and get-connection-info warn when the address ChatGPT and the Claude connector would use is not public HTTPS (localhost, .test, .local or a private IP), which those apps cannot reach (#1149).
* Audit Log: a Session column filters the Mutations tab to one agent session, and Undo session runs rollback-session on it after a confirmation that says how many changes it will undo (#1150). One row and one Restore per call, recent backup and restore jobs, times in the site timezone, object titles and dropdown filters for tool and user; Restore asks first and shows the tool's message when it is refused (#1126). Paging buttons above and below both tabs, and striped rows (#1125).
* Abilities screen: a summary bar (total, on, off and high-risk on), domains grouped under WordPress, Page builders, Site tools and Integrations, and read, write and destructive counts per domain (#1128).
* list-tools with include_unavailable:true lists what this site cannot run, grouped by reason (for example a plugin that is not active, or a tool switched off on the Abilities screen), with the step that fixes each; get-tool-schema, list-tool-catalog and get-connection-info carry the same report (#629).
* The wpmcp.zip from GitHub gets update notices from GitHub releases with or without a licence, and WPMCP Pro updates through its licence (#1180).
* Code Snippets: code-snippets-trash-snippet moves an inactive snippet to the Code Snippets trash, undoable with rollback-operation (#1129).
* The Pro notice on free installs names the page builder the site runs and what Pro adds for it (#1179).
* After the third undoable agent write or the first rollback, the History and Connection screens ask once for a GitHub star. One click hides it for good, and it never shows on a licensed site (#1176).
* Refusals share one set of reason codes that say who can fix the problem and how. An identity scope denial now answers identity_scope instead of a bare permission error, and a memory block answers memory_blocked (#627).
* WPMCP has a new icon in the wp-admin menu, on the plugin update screen and on the licensing connect screen (#1218).
* Agent skills: 15 new bundled skills for integrations and page builders: a router, block editing, security incidents, performance and caching, translation, events and memberships, and with Pro page builders, courses, CRM, page translation, TablePress, bookings, MemberPress and funnels. list-skills shows an area skill only while one of its plugins is active (#850).
* More writes join the chat's session: update-settings and update-governance-settings record under the caller's session_id (the shared default session only when none is given), find-replace-content and apply-product-import join a session when one is given and keep making their own otherwise, and other writes that recorded the session_id without declaring it now declare it, for example install-plugin, import-content, create-product and create-coupon. rollback-session then undoes a chat's changes together. A session another user started is refused before anything is written (#1255).

New integrations:

* Forms: Everest Forms and JetFormBuilder forms, fields and entries (masked in lists, read one at a time), Kadence Blocks forms and their email notifications, and Jetpack Forms responses, with undoable entry status changes, deletes and notification edits, off until the site turns them on (#676).
* Events: Events Manager events and bookings (#678), and The Events Calendar and Modern Events Calendar venues, organizers and categories, plus event creates, updates and cancellations, off until the site turns them on (#677).
* Popups: Popup Maker and OptinMonster (#685), Popup Builder, Hustle and Depicter (#898), with Hustle content, schedule, on and off and display condition changes and Depicter rename, publish and display rule changes (#1091). Writes are undoable and off until the site turns them on.
* Galleries and sliders: FooGallery, MetaSlider, Modula, Envira Gallery, Smart Slider 3 and NextGEN Gallery: list and read galleries and sliders and, where a snapshot can cover it, create them and add, remove, reorder or edit their images and slides. Each plugin has its own switch (#705).
* Directories and editorial: WP Job Manager, GeoDirectory and Directorist listings (#707); the PublishPress Planner calendar, Checklists and Future scheduled changes (#709); CPT UI and MB Custom Post Types post types and taxonomies (#710). Writes are off until the site turns them on.
* Site tools: get-debug-log searches the web server access log, off until the site turns it on (#848); the WPS Hide Login login URL, read and changed (#896); serialization-safe search and replace on Better Search Replace and Search Regex sites, always after a dry run and undone in one step (#895); the generic redirect tools use the active redirect plugin (#930); site gate toggles for WP Maintenance Mode, Maintenance and CMP (#903) and gate content and bypass settings (#1099); sent and failed counts from email log plugins (#905). Writes are off until the site turns them on.
* Options and fields: Redux Framework panels (#897), CMB2 boxes and values and ACF Extended items (#1089), and a check that the ACF tools work with Secure Custom Fields (#1089). Writes are off until the site turns them on.
* Marketing and store: tracking IDs and events for GTM4WP, PixelYourSite, Meta pixel and Clarity, with undoable changes (#899, #1094); Discount Rules for WooCommerce (#901); Variation Swatches, Product Feed Pro and Cart Abandonment Recovery for WooCommerce (#1096); Max Mega Menu (#908); Smash Balloon Instagram Feed (#902); WP All Import and WP All Export saved jobs, read only (#909); FileBird media folders (#906); SearchWP settings, index status, top searches and engine weights (#993); wpForo and Asgaros Forum (#671). Writes are off until the site turns them on.

With Pro:

* Page builders: element-level editing for Bricks (#633), Breakdance (#634) and Beaver Builder (#638); Visual Composer pages read and edited, with elements moved and removed (#642, part of #1112), Kirki (#641), SiteOrigin Page Builder (#644), Brizy (#645) and Flatsome with its UX Blocks and theme options (#849); Oxygen 6 design system writes, Component properties, design library export and import, new pages, and templates with conditions (#805).
* Blocks: Essential Blocks, GreenShift and CoBlocks on the block suites tools (#1009); custom blocks take select, repeater, media and link attributes, supports and panels (#852).
* Themes: Thrive Theme Builder templates, sections and settings (#824); Divi theme options (#1011); Blocksy content blocks (#650); ElementsKit widgets and modules (#1012); Happy Addons, Royal Elementor Addons and PowerPack Lite addon packs (#653).
* Courses: LearnPress (#672), Sensei LMS (#673), MasterStudy LMS (#1033) and Thrive Apprentice (#826).
* Marketing and sales: Thrive Leads (#825), Thrive Ovation (#829), Thrive Optimize (#827), Thrive Ultimatum (#828) and Thrive Automator (#830); FunnelKit Cart (#832), FunnelKit Automations (#831) and FunnelKit upsell offers (#1021); WPFunnels (#834); GamiPress (#833); Jetpack CRM and HubSpot forms (#684); Newsletter, Groundhogg, MC4WP and Brevo (#683); MailerLite, Klaviyo, Kit, Omnisend and ActiveCampaign (#900); Easy Table of Contents (#904).
* Bookings and tables: Bookly, Simply Schedule Appointments, BookingPress and LatePoint (#679); wpDataTables and Ninja Tables (#706).
* SEO and translation: Yoast SEO Premium redirects, Rank Math Pro schema templates and Yoast schema defaults (#681); WPML String Translation in the string tools (#1053).
* WPForms entries can be deleted with confirm:true, off until the site turns it on, and rollback-session puts them back; entries with payments and WPForms Lite are refused (#1031).
* Static HTML export: trigger-backup with type static exports the public pages as a static HTML site, for administrators and off by default (#854).
* Elementor writes take the chat's session_id, so rollback-session undoes one chat's Elementor changes and leaves another chat's. The template, popup and code snippet creates and deletes (create-theme-template, save-as-template, import-template, create-popup, create-code-snippet, delete-theme-template and delete-code-snippet) are now undoable: rollback-operation moves what they created to the trash and puts what they deleted back (#1255).

Fixes:

* Includes the 1.2.2 and 1.2.3 fixes: security hardening for builder writes on multisite and for undo; builder layouts that WordPress would rewrite on save are refused with a clear error instead of being stored changed, and plain content writes report what WordPress removed; get-option masks one more stored SMTP password field (#1162).
* With Pro, builder writes by a user without unfiltered_html (on a network, anyone but a super admin) are checked further, and nothing is written when one is refused: update-builder-content also refuses a value WordPress would change on BeTheme, Brizy, SiteOrigin, Kirki and Thrive Architect pages and in the Bricks, Breakdance, Oxygen and Avada global design settings; adding or changing code (a script, PHP or a code element) in a Bricks, Breakdance, Oxygen, Beaver Builder, Divi, Thrive Architect, BeTheme, Brizy, SiteOrigin or Kirki layout is refused, while code the page already holds can stay; Divi 5 layout writes are refused instead of filtered; and a Thrive Architect page whose layout holds a script is refused rather than rewritten, since the layout is checked as one value.
* set-post-meta, the meta argument of create-post and update-post, and find-replace-content write only meta keys made of printable ASCII characters without spaces, and check each key in the form WordPress stores it. For a user without unfiltered_html they also refuse the meta rows a page builder builds the page from (BeTheme, Brizy, SiteOrigin, Kirki, Thrive Architect, Breakdance 1.x, classic Oxygen before 4.8.3 and Visual Composer) and point to update-builder-content (WPMCP Pro), which checks the values.
* A product import that fails inside a chat's session now undoes only the undo points that call added, not the chat's earlier writes; an import in its own session still rolls back whole (#1255).
* Kinsta's own staging domains count as staging copies: stg-<site>-<environment>.kinsta.cloud, and on older environments staging-<site>[-<environment>].kinsta.cloud and staging-<site>.kinsta.com (#807).
* Step 4 of the Connection screen shows Connected once WPMCP has answered an MCP request made with that connection's password, so apps on MCP 2026-07-28, which send no initialize (for example current Claude Code releases), connect as older apps do. A request made with another password of the same user no longer counts, and until a request arrives the step reads "Password accepted, no MCP request yet". The Connections tab shows each password's newest request with the app's name and version, or "Unnamed MCP client" (#1258).
* Copy on the Connection screen copies a working config while the password is hidden, as it is by default after Create connection; before, the copied config carried the screen reader's "password hidden" label instead of the password (#1260).
* With Pro, Breakdance and Oxygen 6 template settings read correctly when the builder stored them encoded twice (#1210).
* restore-site-backup stops at once if it loses its database lock during the import, and backup jobs do not run during a restore; a job it interrupts shows in list-backup-jobs as failed with interrupted_by_restore (#1124, #1152).
* scan-security compromise checks no longer pass when the file walk is cut short: they report incomplete and return a cursor to continue from (#1151).
* A refusal that asks for confirm:true says it goes in the top-level confirm parameter of the write tool, next to operation and args, not inside args (#1156).
* run-updraftplus-backup with only_database:true backs up only the database (#1159). list-backwpup-backups reports last_run in UTC (#1161). list-aio-wp-migration-backups tells an installed but inactive All-in-One WP Migration from a missing one (#1163).
* get-analytics-summary and get-top-pages say when Jetpack is not connected to WordPress.com or its Stats module is off, and where to fix it (#1158). get-query-monitor-page-profile lists very long queries masked and shortened instead of empty (#1157).
* Easy Digital Downloads drafts report their real date in UTC (#1153). give-read and give-write name GiveWP when it is missing or inactive (#1155). WP Activity Log plugin events show the plugin name and version (#1139).
* create-term refuses a parent on a taxonomy that is not hierarchical, such as tags, with that reason (#1198); list-revisions and diff-revisions give each revision's time in UTC (#1199); undoing delete-comment puts its replies back under the restored comment (#1200); install-plugin with activate:true leaves a heavy plugin installed and names the activate-plugin call to run, instead of timing out (#1201).
* Wording across the plugin, the readmes and the bundled skills says "a snapshot before each supported write" (#1251).
* The readme says which Elementor, Gutenberg, Bricks, Divi, WooCommerce and Paid Memberships Pro tools are free and which need Pro, and that writes through the REST passthrough cannot be undone (#1256).

Internal: a module kernel and a compiled registry that new integrations register through, a stricter coding standard gate, a recorded baseline of the tool surface for the test gate, and benchmarks (#1207, #1208, #1211, #1215).

= 1.2.3 =
Security hardening for undo; update recommended.

Fixes:
* Security hardening for undo.
* Undo now needs the same permission as the change it reverses, checked for the person undoing it. Below administrator you can undo only your own changes, and a session is undone whole or not at all.
* Undoing a change to a user keeps their current login sessions and application passwords, so ones revoked since stay revoked. An administrator can change this on the Opt-in operations screen (on a network, only a network administrator).

= 1.2.2 =
Security hardening for builder writes on multisite; update recommended.

Fixes:
* Security hardening for builder writes on multisite.
* Builder layouts that WordPress would rewrite on save are now refused with a clear error instead of being stored changed, and plain content writes report what WordPress removed.
* get-option masks one more stored SMTP password field (#1162).

= 1.2.1 =
The free plugin from GitHub is now the full plugin: install wpmcp.zip, use everything free, and add a licence later to unlock Pro in the same plugin. Free installs also get updates from Dashboard > Updates.

New:
* wpmcp.zip on GitHub is the full plugin with the licensing SDK: free until a licence is active, then Pro unlocks in place with nothing else to install. The wordpress.org edition is published as wpmcp-directory-<version>.zip, and every release carries stable download names (wpmcp.zip, safe-mcp-for-woocommerce.zip) so the latest-release links never change (#1154).
* Free installs from wpmcp.zip get update notices and one-click updates under Dashboard > Updates, from the latest GitHub release. Licensed sites keep updating through the licence. The check is a GET to api.github.com with no site data, cached for 12 hours; add_filter( 'wpmcp_github_updates_enabled', '__return_false' ) turns it off, and it is off in a git checkout. The wordpress.org editions do not contain it (#1166).
* The plugin header carries Update URI: https://wpmcp-pro.com/, so WordPress never offers a same-named wordpress.org plugin as an update to this one (#1154).

Fixes:
* The History screen renders once; before, one Restore click sent two requests (#1167).
* The upgrade banner no longer lists session restore as a Pro feature: rolling back a whole agent session is free (#1167).
* Database cleanup, unused media and snapshot queries are built entirely inside $wpdb->prepare(); the SQL sent is unchanged (#1147).
* Safe MCP for WooCommerce no longer ships the site backup restore tool or the SQL importer (restore-site-backup answers not_in_this_build; making and managing backups still works), and no longer calls load_plugin_textdomain() itself, since WordPress.org loads its translations, matching the wordpress.org plugin check (#1147).

= 1.2.0 =
New integrations, site security tools, and a switch in wp-admin that turns on OAuth sign-in for ChatGPT and the Claude connector. No new top-level tools: everything is an operation on an existing tool, and each supported write is snapshotted and undoable unless it says otherwise.

New:
* Connect ChatGPT: an "Allow OAuth sign-in" switch on the WP MCP Connection screen, and a ChatGPT card with the server URL and setup steps next to the Claude connector card. OAuth stays off by default; switching it off refuses existing OAuth tokens on their next request. The WPMCP_OAUTH_ENABLED constant and the wpmcp_oauth_enabled filter still win over the switch (#842).
* Hardening: get-hardening-status and set-hardening switch off XML-RPC, hide the WordPress version, block user enumeration for logged-out visitors, hide PHP errors, switch off the file editor and add security headers, each undoable with rollback-operation and with no wp-config.php or .htaccess edits (#847).
* Incident response: quarantine-file moves a suspicious file into a protected quarantine folder, list-quarantine shows what is held, and restore-quarantined-file writes it back byte for byte (#844).
* scan-security with checks ["compromise"] looks for signs of an existing compromise: back-dated PHP files, look-alike plugin and theme folders, hidden must-use plugins, cron callbacks in uploads, and database dumps or wp-config copies in public folders. It is opt-in and not part of the default scan (#845).
* Backups: WPMCP_BACKUP_DIR in wp-config.php keeps full-site archives outside the web root, older archives are moved there, and a self-check reports whether the backup folder can be fetched from the web (#846). BackWPup jobs and archives can be listed, and a job started behind the backup plugins opt-in (#694).
* Core Font Library: list fonts, install a Google font so the site serves it itself, install one face from an upload or URL, and delete a family (backed up first); writes are off until the site turns them on (#712).
* Theme settings for OceanWP, Neve, Hestia and Hello Elementor: colors, typography and layout (#655).
* Easy Digital Downloads: downloads, orders, customers, discounts and a sales summary with buyer details masked in lists; download create and update off until the site turns them on (#664).
* GiveWP: donations, donors, campaigns and a donation summary with donor details masked in lists; form edits and donation status changes off until the site turns them on (#680).
* Restrict Content and Restrict Content Pro membership levels and members, and Ultimate Member roles, members, forms and member directories; writes off until the site turns them on (#669).
* get-query-monitor-page-profile loads a page as a logged-out visitor through Query Monitor and returns page time, memory, query count, the slowest queries, HTTP calls and PHP errors (#703).
* get-analytics-summary and get-top-pages also read Independent Analytics, Burst Statistics, WP Statistics, MonsterInsights and Jetpack Stats (#699).
* With Pro: Otter Blocks settings, page styles and patterns (#647); Stackable and Ultimate Blocks on the block suites tools (#649); Ultimate Addons for Elementor headers, footers, custom blocks and display rules (#651); WooCommerce customer downloads (with download links redacted), countries and currencies, product and review totals, and tax rates created, updated and deleted (#657); Checkout Field Editor checkout fields (#660); FunnelKit order bumps (#663); CartFlows flows, steps and checkout products (#662); SureCart products, orders, customers and coupons (#665); Paid Memberships Pro members, orders, discount codes and level writes (#667); Gravity Forms notification and confirmation edits (#674) and undoable entry deletes (#675); Polylang theme and plugin string translations (#689); Loco Translate .po strings (#691); WPCode snippets and header and footer scripts (#697).
* The WooCommerce zip is now Safe MCP for WooCommerce (safe-mcp-for-woocommerce): store tools and the safety core only. File tools, raw SQL and database writes, site migration and search and replace, and the file and salt actions of incident-response are not in that zip and answer not_in_this_build; the full plugin and Pro keep all of them (#1140).

Fixes:
* The privacy requests group on WP MCP > Opt-in operations has a readable name again, the known issue in 1.1.0 (#1100).

= 1.1.0 =
New integrations and core operations, and the fixes found in the 1.0 test pass. No new top-level tools: everything is an operation on an existing tool, and each supported write is snapshotted and undoable unless it says otherwise.

New:
* WPGraphQL (read): wpgraphql-query runs a GraphQL query as the signed-in user, with mutations and subscriptions refused and emails, phones and IPs masked; wpgraphql-get-schema summarises the schema (#704).
* Relevanssi and FiboSearch: settings, index status and top searches, and settings writes, off until the site turns them on (#700).
* Image optimization plugins (Smush, ShortPixel, EWWW Image Optimizer, Imagify): get-image-optimizer-status, and optimize-attachment for one image through the plugin itself, snapshotted first and off until the site turns it on (#693).
* Advanced Ads: list and read ads and placements; create (as a draft), update, enable and disable ads and point placements, off until the site turns it on (#688).
* Security plugin status (read): Sucuri Security, All In One WP Security and Limit Login Attempts Reloaded, counts and switches only, never IPs or user names (#695).
* BuddyBoss Platform: groups, members, activity and profile fields through the BuddyPress operations, and the forums linked to a group (#670).
* WP Simple Pay forms and Paid Member Subscriptions plans and members (read, members masked) (#666).
* With Pro: WooCommerce payment gateway health for Stripe, WooPayments and PayPal Payments (connected, test mode, webhook status and last error, never keys) (#661); Kadence Blocks and Spectra plugin settings and page CSS, settings writes off until the site turns them on (#648); Weglot and GTranslate languages and exclusions, GTranslate language changes off until the site turns them on (#690); WP Offload Media status per attachment (#701); Blocksy Companion extensions listed and switched on or off (#650); core privacy requests: list and read export and erasure requests, file new ones and mark them complete, writes off until the site turns them on (#714).
* Comments: moderate-comment moderates up to 100 comments in one call, each with its own undo point, and status recheck asks Akismet to check pending comments again (#718).
* list-sessions lists one user's login sessions with IPs anonymized (#715).
* Media: get-media and list-media report missing image sizes, and resize-media fills exactly the missing ones, also for up to 20 images in one call (#716).
* write-file writes binary files such as fonts and images with encoding base64, up to 5 MB; PHP, scripts and server configuration files are refused (#851).
* tools/list carries readOnlyHint, destructiveHint and idempotentHint annotations, and tools behind an opt-in name it (#630). Over stdio (wp mcp-stdio serve) the client is told when the tool list changes (#632).
* New governance setting to switch on the tools an update adds, applied on updates only and never to a tool switched off by hand (#853).

Fixes:
* A refusal for an operation that is off by default points to WP MCP > Opt-in operations when that screen lists it (#966).
* Refusals name the plugin an operation needs, even when none of that integration's plugins is active, and before asking for its opt-in (#980, #1041); an unknown operation name answers unknown_operation (#1036).
* Undoing a Formidable notification or confirmation edit works again and no longer leaves a duplicate action behind (#984).
* Amelia 2.4.15: a booking with notify:false no longer emails the customer (#962).
* The WP MCP admin menu sits just below Settings (#1026).
* Read-only and similar refusal messages read correctly for every value (#1029).
* Rank Math redirections that were never hit report last_access as null (#1051).
* The Kadence Blocks and Spectra settings opt-in is listed on the Opt-in operations screen (#1016).

Known issue: on WP MCP > Opt-in operations the privacy requests group shows without a readable name. It works as expected and is fixed in the next release.

= 1.0.1 =
Fixes:
* WP MCP loads on PHP 8.1 again, the minimum version it supports. 1.0.0 used a return type that needs PHP 8.2 in the client registration code, so the plugin failed to start on PHP 8.1 (#960).

= 1.0.0 =
The first full release. It closes the gaps found in the manual test pass: actions that cannot be undone need an explicit confirm in the call, writes refuse arguments they do not understand, and refusals say what is missing.

Changes you will notice:
* Destructive actions that cannot be undone run only when the call itself carries confirm:true. A client's own confirmation answer no longer counts, because a client set to skip permission prompts answers it by itself. This covers irreversible integration operations, the Wordfence IP block, unblock and scan issue ignore operations, delete-menu, delete-plugin, delete-theme, update-plugin, update-theme, import-content, call-rest writes, gateway-revoke, incident-response and the site health mail test (#886).
* Integration write operations refuse arguments their schema does not list, with invalid_args naming the unknown and the accepted keys, instead of ignoring them and writing anyway (#956, #889).
* delete-media (permanent deletes) and resize-media refuse when a file could not be backed up, naming the files. Pass allow_unrecoverable_files:true to go ahead; the result then reports files_recoverable:false and lists the files.
* Elementor page writes refuse a page that has WordPress editor content and was never built in Elementor (not_an_elementor_page), because Elementor would hide that content. Blank pages are now marked as Elementor pages, so the write shows on the site (#868).
* Theme layouts that run code (GeneratePress Premium elements with Execute PHP, Astra code editor layouts, Kadence HTML elements) cannot be published or given a location unless the site allows that code, and update-post, duplicate-post and the builder publish operations cannot publish them either (#890, #893).
* New WP MCP > Opt-in operations screen (and a network screen on multisite) switches on the operation groups that are off by default, which could only be enabled in code before. All toggles start off, every change is audited, and a group already set in code shows as such (#823).

Security fixes:
* Generic post, meta and revision tools withhold the code stored in Kadence HTML elements and Astra code editor layouts and refuse to change it (code_layout), pointing to the layout operation instead (#893).
* Oxygen Components need the publish permission, so a Contributor can no longer publish a site-wide Component (#947).
* Elementor templates created by a user without the publish permission are saved as pending (#940).

Privacy fixes:
* get-option masks the logins of WP Mail SMTP and every UpdraftPlus remote storage, not only the passwords (#939).
* BuddyPress activity lists mask every member an item names: friends, mentions, member links and member URLs (#941).
* WooCommerce order lists mask refund reasons (#943).
* Simple History list messages mask the usernames they contain; single reads stay complete (#948).
* Form entry delete confirmations say the delete is not an erasure, because the undo snapshot keeps a copy until it is pruned. Contact Form 7 (Flamingo) and MetForm delete confirmations now carry this preview too (#946).

Fixes:
* Refusals name what is missing: the capability and the roles that carry it, the plugin to install or activate with a link, or that Application Passwords are switched off (#875, #876, #877, #883, #951). Anonymous callers are not told plugin or role names. WordPress 7.1 no longer logs an incorrect-usage notice for a denied call.
* A full backup on a host with a PHP time limit is built in resumable steps, so large sites can finish a backup. get-backup-status shows its progress (#783).
* A stopped restore no longer blocks the recovery restore it recommends, and a restore that completes after a stopped one says so (#860, #871).
* Undo saves the restored builder layout on the revision it creates, so restoring that revision no longer brings the undone change back (#872).
* Avada pages that also carry the WPBakery flag are detected as Avada (#861).
* Elementor add-on widget summaries list shared controls once, so five JetElements widgets drop from about 259 KB to about 60 KB (#862, #878).
* Elementor Pro header and footer templates warn when Divi or Extra's theme builder may clash with them (#870).
* Divi 5: empty layouts read as empty, and catalog modules that need another plugin say which one and whether it is active (#836).
* SureForms entry lists are scoped to the requested form, and Fluent Forms entry, form and notification lists return their rows (#944, #945).
* WooCommerce list-orders no longer fails on refunds, and the sales report no longer counts refunds as orders (#942).
* Email log redaction keeps ordinary words such as "Password Reset" readable while still hiding labelled values and codes (#953).
* Action Scheduler: undoing a cancel keeps an identical twin action, and canceled actions report their scheduled time (#954, #955).
* Pretty Links refuses a slug it would rewrite and suggests one instead (#950).
* BetterDocs reports a trashed doc as trashed, with how to restore it (#873).
* Code Snippets: update-snippet can rename and edit the details of HTML, CSS and JS snippets; code stays PHP only (#881).
* Synced pattern operations use the block permissions, so Authors and Editors can use them on patterns they may edit (#952).
* list-astra-hooks works over REST with Astra Pro (#894), module_disabled names the toggle Kadence Pro and Astra Pro show (#891), and draft theme layouts report their modified time (#888).
* send-wp-mail-smtp-test without a recipient reports the transport and names the recipient argument (#887).
* WP Activity Log messages read as plain text with the post fields filled in (#949).
* MemberPress results say whether a rule is enforced, and undo lists posts it moved to the Trash (#822).
* A WooCommerce write that cannot be fully undone says what undo restores and what it does not (#823).

New:
* Abilities screen: collapsible domains, search by name, and state and risk filters (#880).
* WP MCP has its own icon in the wp-admin menu (#879).
* Helpdesk get-ticket lists ticket and reply attachments for Fluent Support and Awesome Support: name, type, size and the plugin's own protected link, never file contents (#874).
* bbPress topic tags on get-topic and list-topics, with a tag filter (#882).
* Kadence element expiry settings in the layout operations (#892).
* Smash Balloon Instagram Feed: list feeds, sources and their connection state, change display settings and clear a feed's cache, each undoable (#902).
* MemberPress update-rule adds or removes one access condition, and create-membership fills in the same defaults as wp-admin (#822).
* Thrive Optimize A/B tests: read tests and results, change a traffic split, stop a test, pick a winner (#827).
* wpForo and Asgaros Forum: forums, topics and replies, with the bbPress operation names. wpForo topics can be closed, opened and moved; Asgaros Forum topics and replies can be posted, moderated, moved and deleted. Writes are off until the site turns them on, and each can be undone (#671).

= 0.9.1 =
This update tightens privacy and credential handling across many integrations and adds a dozen new ones.

Security fixes:
* Personal data is masked in list reads across CRM, LMS, membership, forms, comments, users, Elementor Pro submissions and other integrations. Single-record reads stay complete for users allowed to see them.
* Credentials are masked in generic option reads, using one central registry of secret options.
* WPBakery shared template writes now need the edit theme options permission.
* MemberPress rules and memberships written through WP MCP take effect immediately.
* BuddyBoss private, scheduled and suspended activity is hidden from users who are not moderators.
* Forms: notification recipients can only be changed through the dedicated recipients tool, and form saves go through WordPress's own save filters.

New integrations:
* Rank Math redirections and the 404 log.
* Pretty Links and ThirstyAffiliates links.
* WP Activity Log and Simple History events (read only).
* Site Reviews: list, moderate and reply to reviews.
* FluentSMTP and Post SMTP: settings, logs, test send and sender name.
* Action Scheduler: list, get, cancel and run queued actions. Secrets in job arguments (JSON, serialized or key=value) are masked.
* Email log reads for WP Mail Logging, Check and Log Email and Email Log.
* Site gate status across WP MCP, core and coming soon plugins, with SeedProd and Under Construction toggles.
* Synced patterns: list, get, usage, create, update and detach.
* Forms: edit notifications and confirmations, and undoable entry deletes.
* UpdraftPlus: list and run backups. All-in-One WP Migration: list backups.
* Akismet status and spam tools on the comment tools.
* LiteSpeed Cache settings and targeted purge.

Fixes:
* Undoing half of a theme switch no longer takes the site down, and one theme switch is one undo.
* Bricks: the editor mode is set and CSS is rebuilt after writes and undo, including header and footer templates. Non-Bricks posts are refused.
* Wordfence status shows the real password limit setting, whether application passwords are blocked, and the install and license state.
* Pattern edits are refused when a pattern is placed in a post the caller cannot edit.

Improvements:
* Email log reads return no message body by default and redact passwords, codes and tokens.

= 0.9.0 =
This release roughly triples the plugins WP MCP can drive and adds a snapshot before each supported write across all of them.

New page builders, each read and edited element by element, supported writes snapshotted and undone from the Mutations tab, and writes guarded by the page's content hash:
* Divi 5, Avada, WPBakery, Oxygen 6, Cornerstone, BeTheme (BeBuilder) and Thrive Architect.

New integrations and operations:
* WooCommerce Subscriptions, WooCommerce Bookings and WooCommerce Memberships.
* MemberPress memberships, rules, members and transactions.
* LearnDash courses and the Elementor addon pack JetElements.
* Elementor Pro form submissions; WS Form forms and submissions.
* bbPress, Code Snippets, Wordfence and WP Mail SMTP.
* Cache and performance settings for WP Rocket, Perfmatters, FlyingPress and LiteSpeed Cache, with API keys never returned.
* Knowledge base and support: BetterDocs, Fluent Support and Awesome Support.
* Theme Pro layouts, elements and hooks for Astra Pro, Kadence Pro and GP Premium.
* Core site identity, homepage and permalink operations.

Safety and reversibility:
* File writes, term, menu, user and trash changes, and plugin-data creates are now undoable.
* A database restore keeps the audit and request logs and holds the maintenance page through the whole import.
* Governance writes are undoable and can never lock the last administrator out.
* Every feature that is off until you opt in now refuses with a single clear code that names the setting to turn on, and a refusal for a missing plugin names exactly what to install and activate.

Admin and tooling:
* Audit Log gains per-domain filtering, paging and CSV export.
* Tool search across names, descriptions and operation names.
* Pro upgrade prompts carry the upgrade link and launch coupon; staging copies keep Pro without using a license site.

= 0.8.180 =
* Free installs now see a dismissible WP MCP Pro notice on the Dashboard, the Plugins screen and WP MCP's own screens, with a launch coupon and a link to the pricing page. Dismissing hides it for 30 days; the third dismissal hides it for good. It never appears while a Pro licence is active.
* The `wpmcp_pro_banner_offer` and `wpmcp_pro_banner_screens` filters change the coupon, the discount, the link and the screens the notice appears on.

= 0.8.179 =
* Pro: snapshot history is unlimited while a Pro licence is active. If a licence ends, the history is held at its current depth until you choose, so a lapse never deletes your undo points. The default for everyone else stays at 20.
* Internal: the release zip can now be uploaded to Freemius, which was blocking the Pro download.

= 0.8.178 =
* Security: undoing a FunnelKit funnel change now requires FunnelKit's own permission to edit funnels, not only the store manager capability, so a user FunnelKit refuses can no longer delete or revert a funnel through rollback.

= 0.8.177 =
* Internal: the test suite no longer prints PHP 8.5 deprecations from its own code or thousands of duplicate ability registration notices, so real warnings stand out. No change to the plugin itself.

= 0.8.176 =
* Developer tooling: the local test gate now tests every unpinned third-party test plugin against its latest WordPress.org release on each run, rebuilding only what changed, and its summary names the plugin versions each leg ran against.

= 0.8.175 =
* Test suite only: the multisite test run covers the latest network permission and theme checks; the plugin itself is unchanged.

= 0.8.174 =
* Multisite: a recurring backup scheduled by a sub-site administrator before 0.8.168 no longer runs. Its schedule is disabled with a recorded reason, any backup it had already queued is canceled, and its existing archives are flagged for a network administrator to review.
* Multisite: list-backup-jobs shows a network administrator every schedule disabled this way, on any site of the network, with the reason. Schedules set by a network administrator, and all single-site schedules, are unchanged.

= 0.8.173 =
* Security: payment gateway credentials are now masked in database tool results too, including the before-image returned by row updates and deletes. Rollback still restores the exact stored values. Please update.

= 0.8.172 =
* Every change is now also tested on a WordPress multisite network before release, so problems that only appear on a network are caught before they ship.

= 0.8.171 =
* Fixed: on a multisite network, switch-theme and install-theme with activate now refuse a theme the network administrator has not enabled for the site, matching the WordPress Themes screen.

= 0.8.170 =
* The test suite now runs against Elementor 4.3.4, the current Elementor release, with its recorded atomic widget schemas checked against that version.

= 0.8.169 =
* Security: on multisite, the database tools now stay inside the current site for anyone who cannot manage the network. A site administrator can no longer read or change network tables, the main site's tables or other sites' tables, and network options are write-protected by default. Please update.
* Security: the query tool no longer lets "1--1" style arithmetic hide a read of the users table, and MariaDB executable comments are refused.

= 0.8.168 =
* Security: on a multisite network, whole-database backup, restore and migration tools (trigger-backup, restore-site-backup, the backup job tools, rewrite-site-urls, push-site-archive and receive-site-archive) now require a network administrator. A sub-site administrator could previously back up every site's tables including password hashes, or restore network tables to become a super admin. Single-site installs are unchanged.

= 0.8.167 =
* Internal: the changelog now lists each release's changes under the version that shipped them, and uses one label for Pro features. No change to the plugin itself.

= 0.8.166 =
* Fixed: on a multisite network, sub-sites now get WP MCP's own tables (undo history, redirects, search index) on network activation, when a new site is created, and on the next admin or REST request, so undoable writes work on every site.

= 0.8.165 =
* Pro: Amelia employees and events. Agents can now create and change Amelia employees with their working hours, breaks and days off, create, change, open or cancel events, and add event attendees, refused when the event has too few places left. No new tools: the operations sit on the existing plugin-data pair.
* Amelia categories, services, employees and customers can be deleted with confirmation, and only while nothing uses them; appointments and events are cancelled, never deleted. Amelia Lite's one-employee limit is refused by name. Customer emails stay held unless the agent asks to notify, and supported changes can be undone with rollback-operation.

= 0.8.164 =
* Security: agent memory entries can no longer be published, edited, created, copied, deleted or rolled back through the generic content, meta, staging, rollback or database row tools, even on an administrator connection. Entries are proposed with the memory tools and go live only when an administrator approves them in wp-admin.
* The generic content tools no longer list or read agent memory entries; use memory-recall instead.

= 0.8.163 =
* Security: BuddyPress pending and banned group members are now listed only to the group's admins and to site moderators, matching BuddyPress, not to group mods.
* Fix: listing a BuddyPress group's pending members now includes current membership requests (BuddyPress 5.0 and later).

= 0.8.162 =
* Pro: Translate a page in a few calls on Polylang and WPML sites. Agents can list the posts still missing a translation into a language, create a linked draft translation (content, builder data, meta, template and featured image copied, categories and tags mapped to their translations), read all of a page's translatable text as numbered segments, and write the translations back as one change.
* Page text covers the title, excerpt, SEO title and description, Elementor widget text and block or classic content. Writes are checked against a content hash, refused as a whole if any segment is unknown, never change the source page, and can be rolled back.

= 0.8.161 =
* Security: payment gateway credentials (API keys, webhook secrets, tokens) are now masked when gateway settings are read through get-option or the REST passthrough, the same way the gateway tools already masked them.
* Writing back a masked gateway setting keeps the stored credential instead of overwriting it.

= 0.8.160 =
* Pro: Change FunnelKit funnels through FunnelKit itself. Agents can create, rename and delete funnels, add, reorder, enable, disable, publish and delete steps, and set checkout products with quantity and discount, seeing the price a buyer pays first with dry_run. Supported changes can be rolled back.
* Fixed a fatal error on REST requests on stores where the only MCP adapter loaded is the older copy bundled with WooCommerce.

= 0.8.159 =
* Fixed: on sites running the MCP Adapter plugin from WordPress.org (0.7.0), confirm prompts and background tasks work again for 2026-07-28 clients over HTTP, and tool listings carry their output schemas again.
* The test gate can now run the whole suite against the latest released MCP Adapter plugin, so a future adapter release that breaks WP MCP is caught before it reaches sites.

= 0.8.158 =
* Pro: Amelia bookings. On sites running Amelia, agents can read the booking setup, categories, services, employees with their working hours, customers, appointments, free slots, events with places left and event attendees, and create or change categories, services and customers, book, reschedule, approve, cancel or reject appointments. No new tools: the operations sit on the existing plugin-data pair.
* Every booking change goes through Amelia's own checks, so a taken slot or a time outside working hours is refused with Amelia's reason. Times are in the site's timezone and stay right across daylight-saving changes. Customer emails are held unless the agent asks to notify, and each answer lists what Amelia sent. Supported changes can be undone with rollback-operation, which never re-sends anything and is refused while later bookings depend on it.
* Amelia customer records are now included in Tools > Export Personal Data and Erase Personal Data.

= 0.8.157 =
* Internal: no change to the plugin itself. This release carried the notes for the FluentCRM and MailPoet campaigns work, which shipped in 0.8.151 and is now listed there.

= 0.8.156 =
* Internal: the changelog lists the WordPress 6.9 global styles fix under 0.8.145, the release that shipped it. No change to the plugin itself.

= 0.8.155 =
* Security: local-live sync no longer reads or writes in-admin chat conversations or agent memory entries. Change sets exclude them by id or by session, and apply-change-set refuses them even when forced.
* Sync never exports or writes WP MCP's internal bookkeeping meta (chat state, memory rule fields, staged-edit links), and apply checks the post an entry resolves to as well as the type it claims.

= 0.8.154 =
* Security: rolling back a session or operation no longer lets a user undo a site or store setting they could not change themselves. WooCommerce settings changes now take manage_woocommerce to roll back, and a settings snapshot that names no capability takes manage_options.
* Menu location, sidebar widget, plugin activation, theme switch and integration settings changes record the capability they took, so the people who made them can still roll them back.

= 0.8.153 =
* Security: BuddyPress group members of a private group are now listed only to its members and moderators, and pending or banned rows only to the group's admins and mods.
* Security: BuddyPress activity posted in a private or hidden group is no longer listed to callers who cannot access that group.

= 0.8.152 =
* Approving an OAuth client again no longer undoes the access level a site owner set on that connection: a read-only level or scoped identity binding stays in place, and the consent screen says so.

= 0.8.151 =
* Security: save-as-template now keeps a page's protection. A template saved from a password-protected page keeps the password, and one saved from a private or unpublished page is created private, so lower roles can no longer read that content through the template.
* Pro: FluentCRM and MailPoet campaigns, bulk import and automations. Agents can draft, edit and duplicate campaigns, send a test to themselves, import contacts without resubscribing anyone who opted out, and switch automations on or off, through each plugin's own API, with rollback-operation to undo each.
* Sending a campaign to real recipients is off until a site enables it, and always asks for confirmation with the recipient count first. Mail cannot be unsent, so a send or a test is never undone.

= 0.8.150 =
* Development: every push is now tested on the WordPress 6.9 minimum as well as 7.1, and a failing test run no longer skips the checks after it.

= 0.8.149 =
* Internal: a changelog-only release that moved the WordPress 6.9 global styles fix to the 0.8.146 entry; 0.8.156 corrected it to 0.8.145, the release that shipped it. No change to the plugin itself.

= 0.8.148 =
* Pro: FluentCRM and MailPoet contacts, lists and tags. Agents can read contacts, lists, tags, custom fields, campaigns and automations, and create, update, tag, list and delete contacts and lists through each plugin's own API, so its hooks, automations and opt-in rules run. Supported writes can be undone with rollback-operation.
* New contacts follow each plugin's opt-in rules. A contact who unsubscribed or bounced is never added back to a list, and an undo never sets them back to subscribed.

= 0.8.147 =
* Undoing a BuddyPress group create no longer deletes other members' data: once someone else has joined, been invited, been notified or posted in the group, the undo is refused with the reason and nothing is deleted.
* Undoing a BuddyPress group create that holds only its own rows now deletes the group through BuddyPress itself, so no activity is left pointing at the deleted group.

= 0.8.146 =
* Pro: TablePress tables. Agents can list, read, export, render and find where a table is placed, create tables, edit cells, insert and delete rows and columns, update options, copy, rename the id, delete, import CSV, JSON or HTML, and place a table on a page, all through TablePress's own table model. Each supported write is snapshotted and can be rolled back.
* TablePress ops run on the existing plugin-data tools, so they add no tools where those tools already appear, and edits that would leave a table with rows of unequal length are refused.

= 0.8.145 =
* New opt-in setting on the Connection screen, "Delete all WP MCP data when the plugin is deleted" (or define WPMCP_UNINSTALL_DELETE_DATA in wp-config.php): deleting the plugin then also removes its tables, settings, credentials and backup archives on every site. Off by default, so your data is kept.
* Turning it on also revokes the application passwords WP MCP issued.
* Fix: on WordPress 6.9, administrators without the unfiltered_html capability (multisite site admins, or sites that disallow unfiltered HTML) can save global styles again; palette changes were refused and rolled back whenever the styles contained a "/".

= 0.8.144 =
* New: limit who can manage WP MCP to chosen administrators, from the Connection screen or with WPMCP_MANAGEMENT_ADMINS in wp-config.php. By default every administrator can still manage it, so nothing changes until you set a list.
* Administrators left off the list lose the WP MCP menu, screens and admin actions but keep the rest of wp-admin, and what agents may do is still decided by identities and governance. An invalid constant value closes management until it is fixed.
* New WP-CLI recovery command: wp wpmcp management-access reset lets every administrator manage WP MCP again (refused while the constant is defined).

= 0.8.143 =
* WP MCP now takes part in WordPress's personal data tools: Tools > Export Personal Data lists a person's records from WP MCP's undo snapshots, activity logs, agent memory, search index and (Pro) chat, and Erase Personal Data removes them.
* An erasure redacts the person inside undo snapshots instead of deleting them, and a redacted snapshot refuses to roll back with the reason, so erased data cannot be restored.
* Large snapshot tables are processed in pages, and WP MCP's erasure runs after other plugins' own, so their copies in WP MCP's snapshots are covered too.

= 0.8.142 =
* Fixed: duplicate-post now keeps the password of a password-protected post on the copy, so a duplicate is protected exactly like its source.
* Fixed: duplicate-post with include_children no longer copies a password-protected child the caller cannot edit; skipped children are listed in the response.

= 0.8.141 =
* Security: the content and store tools now follow WordPress's publishing permissions. Creating a post, page, product or coupon needs that type's create capability, and publishing, scheduling or making it private needs its publish capability, so Contributors can save drafts and submit for review but no longer publish, and Authors can no longer create pages. Editors, Administrators and Shop Managers are unaffected.

= 0.8.140 =
* OAuth sign-in from MCP clients now works on sites installed in a subdirectory and on subdirectory multisite subsites: the authorization server metadata is also served at the site's /.well-known/openid-configuration address, and a network's main site answers the domain-root discovery addresses for its subsites.
* The Connection screen now lists the OAuth discovery addresses MCP clients use for this site.

= 0.8.139 =
* update-settings and get-settings now cover the site language (WPLANG), timezone (an identifier such as Europe/Berlin, or a UTC+N offset), date format, time format and first day of the week, each change undoable with rollback-operation.
* Selecting a language that is not installed yet installs its core language pack first (needs the install_languages capability and direct filesystem access); an unknown locale or a failed install writes nothing and says why.

= 0.8.138 =
* New: upload-media can add PDFs, videos and other large files without sending the bytes through the chat. Pass an https url to import any allowed file type from a public address, or grant: true to get a short-lived, single-use upload link and a ready curl command for a file on your machine.
* Files from a url or an upload link get the same name checks, type sniffing and blocked types as base64 uploads, are capped at the site's upload limit, and can be undone with rollback-operation. Private addresses and redirects are refused, and upload links are tied to the user who asked for them and logged in the governance audit log.

= 0.8.137 =
* Fix: deactivating the plugin now removes all of its scheduled events (the OAuth clean-up, backup schedules and background jobs); reactivating restores only the schedules your settings still ask for, at their configured times.
* Background jobs still waiting to run when the plugin is deactivated are marked canceled, with the reason recorded, rather than left queued.
* Uninstalling the plugin now leaves none of its scheduled events behind.

= 0.8.136 =
* Form, course and lesson listings now show only the items you are allowed to read: other users' drafts and private items no longer appear in SureForms and MetForm form lists, LMS course lists and course outlines, and totals count only what you can see.
* Duplicating a post with its children now copies only the child posts you are allowed to read.

= 0.8.135 =
* sideload-image can now generate an image from a prompt (with an optional ratio) through the AI provider the site owner connected under Settings > Connectors on WordPress 7.0 and later, and saves it to the Media Library with alt text, the prompt and the model recorded. Calls are refused with a clear reason when no image-capable provider is configured.
* sideload-image now requires the upload_files capability, and every image it adds can be undone with rollback-operation.

= 0.8.134 =
* New: recurring backups. trigger-backup can now run a backup type daily or weekly at a set site time, keeping only the newest scheduled archives you choose to retain; manual backups are never pruned and a failed run deletes nothing.
* list-backup-jobs now shows each backup schedule with its next run, the last run's outcome, and an overdue flag when WP-Cron falls behind.
* Schedule changes require the manage_options capability and are recorded in the governance audit log, along with every archive retention removes.

= 0.8.133 =
* Security hardening: event and donation form listings (The Events Calendar, Modern Events Calendar, GiveWP) now show only the entries the current user may read, and their totals count only those.
* The operation log (list-operations) shows non-administrators only their own changes, and a change can no longer be added to a named session another user started unless you are an administrator. The shared default session and new session ids work as before.
* WooCommerce catalog ops (woo-read, woo-write) now check the per-item permission for every product, variation, coupon, order, refund, customer, review and brand they name before running.

= 0.8.132 =
* Content writes now refuse a post another user has open in the editor, naming who holds it and when their lock was last refreshed, and write nothing. Your own open editor and expired locks never block, reads and previews are never blocked, and undo waits until the editor is closed.
* On Elementor 4.3 and later, writes also honor Elementor's unsaved-changes guard, and an open Elementor editor is told when a document changed underneath it.
* New filter `wpmcp_respect_edit_locks` turns the check off site wide.

= 0.8.131 =
* New: when you approve an MCP client over OAuth you now choose its access: full, read-only, or (site owners) one of your scoped identities. Read-only connections can list and read but are refused anything that changes the site. Clients connected before this update keep full access until you change them on the Connection screen.
* The Connection screen lists every application connected through OAuth with its access level, and lowering it takes effect on its next request without reconnecting.
* Security: OAuth tokens are now limited to the scope they were granted, the scope never grows when a token is refreshed, and the authorization server advertises the mcp and mcp:read scopes.

= 0.8.130 =
* Security hardening: get-post no longer returns the content or excerpt of a password-protected post to a user who cannot edit it (it reports `protected` instead, as the REST API does), other reads of that content are refused, and search no longer matches inside it.
* Security hardening: integration pack operations (ACF, Meta Box, JetEngine, Pods, forms, events, LMS, block suites and others) now check the per-object capability for every post, user or entry id they are given, before the operation runs.
* Security hardening: rollback-session only rolls back sessions the caller started, unless they can manage options; sessions written with no user account are administrator-only, and the shared default session still works row by row.

= 0.8.129 =
* Fix: pages built with Breakdance 1.x are now detected, readable and editable. The builder tools read and write whichever layout key a page uses, and rollback restores that same key.
* Breakdance 1.x templates now show their display conditions in the builder design reads.

= 0.8.128 =
* File edits to PHP files are now checked: a file that does not parse is refused with the line of the error, and an edit that causes a fatal error on the front end or in admin is reverted automatically in the same call.
* When the site check cannot run on a host, PHP file writes are refused unless you explicitly allow an unchecked write, and the response says the file was not checked.

= 0.8.127 =
* Page builder design systems are now editable: update-builder-content can add, update and remove Bricks global classes, variables and palette colors, and Breakdance classes and palette colors, each change undoable with rollback-operation and refused if the data changed since it was read.
* Fixed the Breakdance design system read returning empty classes and palettes on real installs.

= 0.8.126 =
* Security: the content tools now apply WordPress's per-post permissions. Contributors and Authors can only change, delete or undo changes to posts they are allowed to edit, and can only read other users' drafts and private posts when WordPress would let them. Editors and Administrators keep full access.
* list-posts and search-content only return posts the caller may read, and list-posts totals and page counts reflect that.

= 0.8.125 =
* Security: the content tools now require each post type's own capabilities. A non-public post type needs that type's edit capability, and one without an admin screen is refused below administrator, so Contributors, Authors and Editors can no longer read other plugins' private records (such as enrollments, orders or form entries) through the generic post tools. Some calls that used to succeed are now refused.
* New filter `wpmcp_agent_readable_hidden_post_types` opens specific non-public types without an admin screen to users who hold their capabilities.
* list-posts with post_type "any", search-content and count-content now leave out post types the caller may not read.

= 0.8.124 =
* Pro: Tutor LMS and LifterLMS course structure. Agents can read a course as a tree of sections (Tutor LMS topics), lessons and quizzes with their questions, create courses, add sections, lessons and quizzes, edit and reorder them, and supported changes can be undone with rollback.
* Pro: Read course enrollments for Tutor LMS and LifterLMS (student, status and date). Enrollments are read-only and need the same permission as listing users.
* Fix: trashing a Tutor LMS course through the tools, or rolling back its creation, no longer ends the request early.

= 0.8.123 =
* rollback-session now refuses a run whose undo points were pruned however long ago it happened, and says clearly when no undo points were ever recorded under a session id.
* Find and replace in content can now apply a pass larger than the snapshot history limit; the whole pass stays undoable with rollback-session.

= 0.8.122 =
* Content edits (block updates, builder saves, find and replace, mirror restores, site template and global styles saves, change set syncs, stage publishing and the accessibility fix passes) no longer rewrite a post's unchanged title and excerpt for users without the unfiltered_html capability.
* The content being written is still filtered exactly as before, and a new check keeps future write paths from re-saving untouched columns.

= 0.8.121 =
* Bulk runs recorded under one session (background media optimization, product imports, multi-call database cleanups) now stay fully undoable with rollback-session after later changes on the site: snapshot history keeps or drops a session as a whole instead of cutting it to the history limit.
* The most recent run is always kept whole, whatever its size, and ordinary single changes still keep the last 20 (or your wpmcp_snapshot_history_limit) as before.
* rollback-session now refuses, with the reason, a session whose undo points were pruned, instead of silently undoing only part of it.

= 0.8.120 =
* Changing a site part, custom widget, custom block or memory entry status, moving content to the trash, or editing only a title, status or meta field no longer rewrites the stored content, excerpt or title for users without the unfiltered_html capability.
* Status transition hooks still fire as before, and fields a tool does change are still filtered.

= 0.8.119 =
* Pro: optimize-media can now run over the whole Media Library in the background, with progress you can check and one undo for the entire run.
* Pro: New opt-in settings optimize images uploaded through the tools automatically and serve the WebP/AVIF copies on the front end through picture/srcset, falling back to the original. Both are off by default and step aside when another image optimizer is active.
* Deleting an optimized image now also removes its WebP and AVIF copies.

= 0.8.118 =
* Fixed: undoing the creation of a custom widget, custom block or post no longer rewrites its stored content, excerpt or title for users without the unfiltered_html capability (common on multisite).

= 0.8.117 =
* Fixed: rolling back a post as a user without the unfiltered_html capability (for example an Author) now restores its content, excerpt, title and custom fields exactly as they were stored, instead of running them through the HTML filters again.
* Normal post edits by the same users are still filtered as before.

= 0.8.116 =
* Pro: New optimize-media compresses Media Library JPEG and PNG images, can cap their dimensions and writes WebP and AVIF copies using your server's own image editor, reporting bytes saved. Nothing is sent to an outside service.
* Every optimization keeps a backup of the originals, so rollback restores the exact files and removes the generated copies. Large libraries are processed in short batches with a cursor, a dry run estimates the savings first, and formats the server cannot produce are reported with a reason.

= 0.8.115 =
* Rolling back a comment, term or user edit now restores the stored text exactly, including HTML, block markup and a lone less-than sign, instead of running it through the save filters again.

= 0.8.114 =
* Backslashes now survive every content write: posts, pages, excerpts, meta, terms, menus, comments, users, media details, Elementor settings and code snippets keep escaped block markup, JSON escapes and literal backslashes byte for byte.
* Rolling back a user, comment or term edit now restores backslashes exactly.

= 0.8.113 =
* New: site-wide governance. A default-off site_wide setting on update-governance-settings logs ability calls made outside the MCP endpoint (the core abilities REST route, other servers, WP-CLI or other plugins' PHP), for third-party abilities as well as wpmcp's own, and in enforce mode refuses abilities you disabled by name on every entry point.
* Every governance audit log entry now records where the call came from (mcp, rest, server, cli or php), and list-governance-audit-log can filter by it.
* A call through the MCP endpoint or the core REST run route now leaves one audit entry instead of two.

= 0.8.112 =
* Stage edits to a live page: duplicate-post can make a private draft copy of a published post, page or custom post type entry, then publish it back over the original (same ID, URL, author, date and comments, undoable in one step) or discard it. Publishing refuses if the original changed since the copy was made, unless forced.
* Duplicating a post now keeps block markup escapes and Elementor data byte for byte.

= 0.8.111 =
* scan-security can now check WordPress core, installed plugins and installed themes against the free WPVulnerability database with vulnerabilities:true, reporting each match with its identifier, severity, affected range and fixed-in version, and pointing the fix at update-plugin, update-theme or manage-updates.
* The lookup is opt-in, sends only slugs and the core version, is cached for a day, and reports any component it could not check as unchecked rather than clean. The service is listed under External services in the readme.

= 0.8.110 =
* New: database cleanup on delete-transient. A dry run (the default) reports how many expired transients, old revisions, stale auto-drafts, trashed items, spam comments and orphaned meta rows would go and the space it frees; a confirmed run deletes them in bounded batches with a cursor to continue.
* Every cleaned-up revision, draft, trashed item, spam comment and meta row is snapshotted first, so rollback-operation restores it; expired transients are cache data and are not restored. Items the snapshot could not restore (attachments, parents of other posts or replies) are skipped and reported.

= 0.8.109 =
* Fix: Site Health, content export and broken-link scan tools no longer advertise themselves as read-only, since they can send a test email, write an export file or queue a background scan. Clients that auto-approve read-only tools now ask first.
* New: a registry check keeps any tool that can cause a side effect from advertising itself as read-only.

= 0.8.108 =
* Scoped identities can now be pinned to IP addresses and CIDR ranges (IPv4 and IPv6) with the new allowed_ips option on create-identity. Requests from any other address are refused before any tool runs and recorded in the audit log.
* Client addresses come from REMOTE_ADDR. Forwarded headers are only honored from reverse proxies you list with the new wpmcp_trusted_proxies filter, so they cannot be spoofed.
* The Connection screen now lists each scoped identity with its allowed addresses.

= 0.8.107 =
* Site Health can now check mail delivery: it reports how the site sends email (PHP mail, SMTP or a mail service plugin, and the effective From address) without exposing credentials, and can send one confirmed test message to your own address or the site admin email.
* Test emails are rate limited, recorded in the audit log, and return the exact failure reason when sending fails, with suggested next steps.

= 0.8.106 =
* Fixed the comment edit and delete tools, which refused every user including administrators. They now work for administrators and editors, and still check that the caller may edit the specific comment.
* Added a registry check that stops any tool from shipping with a capability no WordPress role can hold.

= 0.8.105 =
* New: get-builder-content can read the site-wide design system of Bricks, Breakdance and Oxygen 6: global classes, variables and color palettes, local templates including headers and footers, and the element catalog with each element's control schema.

= 0.8.104 =
* New: incident response. incident-response lists and revokes application passwords (never showing secrets), ends login sessions for one user or everyone, rotates the keys and salts in wp-config.php with a backup, and reinstalls core files the security scan flags from the checksum-verified official package, undoable with rollback-operation.
* Every incident-response write needs confirm:true and is recorded in the audit log. Your own session and application password are kept unless you ask, and salt rotation refuses when wp-config.php is not writable or the salts are defined elsewhere.

= 0.8.103 =
* Destructive tools now ask you to confirm through your MCP client when it supports elicitation, instead of refusing until the agent passes confirm:true; clients without it keep working exactly as before.
* Backups and background WP-CLI jobs run as MCP Tasks on 2026-07-28 clients that support the Tasks extension, so they can be polled and cancelled as tasks.
* Every tool now declares an output schema describing its structured result.

= 0.8.102 =
* New: manage-updates applies WordPress core updates (and pending database upgrades) only with confirm:true and a fresh full-site backup, with an optional expected-version guard, and toggles plugin and theme auto-updates as undoable changes.
* New: list-plugins with updates:true lists available core, plugin and theme updates together with their auto-update state.

= 0.8.101 =
* New: read and restyle block themes through global styles. site-templates-read and site-templates-write take entity global_styles to read the theme, user and merged theme.json layers, patch palette, font, element and block styles by path, apply a style variation or reset, each write undoable.
* Global styles patches are checked against the theme.json schema and safe CSS rules before anything is saved, and classic themes are told that global styles do not apply.

= 0.8.100 =
* Fix: Elementor padding, margin, border radius and gap values written by the Elementor tools now show their real numbers in the Elementor editor panel instead of 0.

= 0.8.99 =
* New: MCP clients can now sign in through OAuth with a client metadata document (an https URL as their client ID), the registration method the MCP authorization spec now prefers. Dynamic client registration keeps working for older clients.
* The client's document is fetched only while a signed-in user authorizes it, refusing private addresses and redirects, capped in size and cached. See External services in the readme.
* Site owners can require approval for new OAuth clients, and approve or block them, on the WP MCP Connection screen. Blocking a client revokes its tokens.

= 0.8.98 =
* New: agents can edit block theme templates, template parts (header, footer and the rest) and navigation menus, with a snapshot before each supported write.
* A customized template can be reverted to the theme's own file, and undoing the revert brings the customization back.

= 0.8.97 =
* Elementor edits now succeed on pages that contain a widget registered only on some requests (for example a checkout widget), and that widget is kept intact instead of the edit being rolled back.

= 0.8.96 =
* New: find-unused-media lists Media Library attachments that nothing on the site references, checking featured images, the site logo and icon, post content, page builder data, post and term meta, and options, with each file's size on disk.
* find-unused-media pages through large libraries with a cursor and a time budget, states the checks it ran for every result, and can list unattached attachments separately, since unattached does not mean unused.

= 0.8.95 =
* New: agents can read and manage robots.txt rules, an llms.txt built from chosen pages, and which post types, taxonomies or posts appear in the WordPress XML sitemap, with a snapshot before each supported write.
* A physical robots.txt or llms.txt, or an SEO plugin that serves its own sitemap or llms.txt, is reported and never silently overridden.

= 0.8.94 =
* Ready for the next WordPress MCP adapter: both the HTTP endpoint and the stdio transport now speak MCP protocol 2026-07-28 (sessionless discovery via server/discover) alongside 2025-11-25.
* When the canonical MCP Adapter plugin is active, WP MCP now uses it instead of its bundled copy, so the two never conflict.
* The server card lists every protocol revision the endpoint answers.

= 0.8.93 =
* New: get-site-health runs the Site Health tests, including those other plugins add, and returns each result's status, label, badge, description and recommended action as plain text.
* Async Site Health tests run within a time bound (default 10 seconds, up to 30); any that do not finish in time are reported as not completed instead of holding the call open.
* get-site-health can run a subset of tests, or return the last full run from cache without rerunning anything.

= 0.8.92 =
* Pro: Browse and import Spectra's remote pattern library through the block suite pattern tools while Spectra is active. Only free Gutenberg block patterns are offered, each import is one undoable write, and its images are brought into the Media Library through the same guarded download as other remote media.
* The library is contacted only when an agent asks for it, with no license key and no site address sent, and answers are cached for a day. See External services in the readme.

= 0.8.91 =
* FunnelKit funnel reads now give a stable reason code with every count or list they cannot read, so an unavailable value is never mistaken for zero or none.
* FunnelKit upsell steps find their offers through the upsell add-on itself when it is active, with fallbacks to the stored offer list, and each offer reports its views and accepts.

= 0.8.90 =
* New: classic Oxygen (4.x and earlier) pages can now be read and edited structurally through get-builder-content and update-builder-content. Update, add, remove or move one element by path, or replace the whole tree; untouched elements, including ones wpmcp does not know, keep their exact bytes, and supported writes are undoable with rollback.
* Classic Oxygen writes keep the JSON tree and Oxygen's signed shortcode copy in step through Oxygen itself, add an Oxygen revision, and refresh the page's generated CSS after writes and rollbacks. Pages still in the pre-4.0 format are read-only until saved in Oxygen 4.
* The content mirror now exports and restores classic Oxygen pages.

= 0.8.89 =
* Fix: rolling back a BuddyPress write now restores only the rows it saved, by id, so membership requests, notifications and replies that other members add after the write are kept.
* Fix: rolling back an activity change keeps the thread's reply numbering consistent when someone replied after the write.

= 0.8.88 =
* Fixed: rolling back a BuddyPress write no longer removes activity, notifications or other rows that someone else added while the write was running. Only the rows the write itself created are removed.
* Rollback now leaves in place, and reports, any row the write created that has since changed hands.

= 0.8.87 =
* New: Thrive Architect pages can now be read and edited structurally through get-builder-content and update-builder-content. Update, add, remove or move one element by path, or replace the whole layout; untouched markup, including elements wpmcp does not know, keeps its exact bytes, and supported writes are undoable with rollback.
* Thrive writes keep the Read More excerpt in step and make the page load Thrive's full styles and scripts until it is optimized again, so edited elements never render unstyled.
* The content mirror now exports and restores Avada, Oxygen 6 and Thrive Architect pages.

= 0.8.86 =
* Fix: BuddyPress writes now run through BuddyPress itself, so its hooks fire. A group created through the tools gets its "created the group" activity item, and add-ons listening for group, profile field and activity changes now hear about them.
* Rolling back a BuddyPress write also removes what BuddyPress added in response (activity items, notifications, accepted memberships) and puts back membership requests and thread numbering it changed.

= 0.8.85 =
* FunnelKit funnel reads now say why a count or offer list is unavailable, such as a paid FunnelKit add-on not being active, instead of returning zero or an empty list.
* FunnelKit step views are no longer reported as zero on sites where nothing records them.

= 0.8.84 =
* New: Avada (Fusion Builder) pages can now be read and edited structurally through get-builder-content and update-builder-content. Update, add, remove or move one element by path, or replace the whole layout; untouched elements keep their exact markup.
* Avada's per-page dynamic CSS is invalidated after every Avada write and rollback, so the page recompiles its styles instead of serving the old ones.

= 0.8.83 =
* Pro: Browse and import patterns from the WordPress.org Pattern Directory through the block suite pattern tools. Each import is one undoable write, and its images are brought into the Media Library through the same guarded download as other remote media.
* The Pattern Directory is contacted only when an agent asks for it. Answers are cached for an hour, and the site address is not sent. See External services in the readme.

= 0.8.82 =
* Security: rolling back a deleted post no longer restores commenters' email addresses, IP addresses or user agents for users without the moderate_comments capability. The post and its comments still come back, with those fields blank, and the rollback response says so.

= 0.8.81 =
* New: Oxygen 6 pages can be read and edited through the builder tools: detection, a node tree read, and node updates, adds, removes and moves or a whole-layout write, each undoable with rollback.
* Oxygen writes keep the stored layout byte for byte outside the edited nodes, including elements wpmcp does not know, and refresh the page's generated CSS through Oxygen when it is active.
* Page snapshots of Oxygen 6 pages now count elements and responsive overrides from the stored layout.

= 0.8.80 =
* Pro: Spectra blocks inserted by an agent now render with their styles on the front end. New blocks get the same selector settings Spectra's editor gives them.
* Block suite support is now checked against the real Kadence Blocks, GenerateBlocks, Spectra and Otter Blocks: each inserted block renders with markup and generated styles that match its unique id, and edits and rollbacks show up on the page right away.

= 0.8.79 =
* Pro: Read FunnelKit funnels and their steps. Agents can list funnels and see each step in order with its linked page, linked products, status and basic view and conversion counts, and no customer data is ever returned.

= 0.8.78 =
* New: BuddyPress integration. Read groups, group members, the activity stream and extended profile fields; create and update groups, edit profile field definitions, and hide or delete activity items, all snapshotted and undoable with rollback. The tools appear only while BuddyPress (or another supported data plugin) is active.
* Member email addresses are only shown to users who can list users, and activity meta such as IP addresses is never returned.

= 0.8.77 =
* get-rendered-html can now continue a read from a byte offset, returns the next offset to read from, and includes a content hash so agents can tell when a page changed between reads.
* get-rendered-html now checks that you can read the requested post, and explains that drafts cannot be rendered because the page is fetched as a logged-out visitor.
* get-rendered-html keeps every request pinned to this site's own address and never forwards cookies or login credentials.

= 0.8.76 =
* Pro: Spectra, Otter Blocks and Blocksy companion blocks join the block suite support. Agents can read their block schemas and insert or update their blocks with correct unique ids, and each suite's cached styles are rebuilt after writes and rollbacks.
* Pro: Browse block patterns by the block suite they use and import one into a post in a single undoable step. Remote images are brought into the Media Library through the same safe download checks as other remote media.

= 0.8.75 =
* WooCommerce payment gateways: list and read gateway settings with every key, secret, password and token masked, and change a gateway's enabled state, title, description, order or non-secret settings, with each change snapshotted for exact rollback.
* WooCommerce system status: read the status report by section with secrets masked, list the status tools, and run allowlisted maintenance tools such as clearing transients or regenerating lookup tables. Tools that delete data need confirm, and every run says why it cannot be rolled back.

= 0.8.74 =
* Security: undoing a change to a comment or product review now requires the capability to moderate comments (and, for a review, to edit its product), because the saved copy holds the commenter's email and IP address.
* Change sets and history never show a commenter's email, IP address or browser details.

= 0.8.73 =
* New: read-only status for UpdraftPlus, Duplicator, Solid Security, MonsterInsights and W3 Total Cache (last backups and schedules, backup packages, enabled security modules and last scan, analytics connection and tracking settings, enabled caches), with credentials and IP addresses never returned.
* New: purge every W3 Total Cache cache with purge-w3tc-cache (needs confirm).

= 0.8.72 =
* Internal: the bundled compliance checker no longer reports superglobal names that appear only in code comments or docblocks.

= 0.8.71 =
* Pro: analyze-seo can look up keyword search volume, difficulty, CPC and intent, and backlink counts for a domain or URL, from your own DataForSEO account. Save the credentials once with set-seo-data-key; they are stored encrypted and never returned.
* Lookups are cached for a day and back off automatically when the provider rate-limits, and without saved credentials nothing is sent.
* The External services section discloses the new, opt-in call to the DataForSEO API.

= 0.8.70 =
* New: product review moderation on the WooCommerce ops. List reviews by product, rating and status, approve, hold, mark as spam, trash, edit the text or reply as the store; supported changes can be rolled back exactly, rating and verified flag included.
* New: read-only WooCommerce totals reports for sales (by day, week or month), top sellers, orders by status, customers and coupons. They use the store's analytics tables when those are up to date and fall back to order queries otherwise, and return aggregate figures only.

= 0.8.69 =
* New: a git-friendly content mirror. export-content with mirror:true writes builder page data (Elementor, blocks, Bricks, Divi, WPBakery, Beaver Builder, Breakdance) as stable, pretty-printed JSON files under uploads, one per page.
* New: import-content with mirror:true restores a page from its mirror file as a snapshotted write that rollback-operation undoes.
* Fix: backslashes in Divi shortcode content are kept when the content is written.

= 0.8.68 =
* Fixed: empty cells in the admin ability grid show a plain hyphen.

= 0.8.67 =
* Internal: code comments and documentation cleanup, plus a shared cache helper for global variables. No change to plugin behavior.

= 0.8.66 =
* New: JetEngine, Pods and TranslatePress integrations. Read field definitions and read or write post field values for JetEngine and Pods (including Pods table storage), and read or write TranslatePress string translations, all snapshotted and undoable with rollback. The tools appear only while one of these plugins is active.
* Field value writes for JetEngine and Pods are off until a site opts in, the same as ACF and Meta Box.

= 0.8.65 =
* New: Breakdance pages can be read and edited through the builder tools: detection, a node tree read, and node updates, adds, removes and moves or a whole-layout write, each undoable with rollback.
* Breakdance writes keep the stored layout byte for byte outside the edited nodes and refresh the page's generated CSS through Breakdance when it is active.
* Page snapshots of Breakdance pages now count elements and responsive overrides from the stored layout.

= 0.8.64 =
* Fix: rolling back a shipping zone creation now removes the zone only while it is still the zone that was created; a different zone that reuses the id is left in place and the skipped restore is reported.
* Fix: rolling back a session that created and then edited or deleted a shipping zone now unwinds the edits first, newest first, before undoing the create.

= 0.8.63 =
* New: single, archive and search templates with dynamic data bindings. Bind post title, content, excerpt, featured image, author, date, permalink, terms, site name, tagline and logo, plus ACF fields when ACF is active, with display conditions and escaping per field type.
* New: list-dynamic-sources shows every bindable field for a template context, and template updates are snapshotted so one rollback restores them exactly.

= 0.8.62 =
* New: agents and directories can discover this site's MCP server before connecting, through a public server card, an AI catalog at /.well-known/ai-catalog.json and an agent skills index at /.well-known/agent-skills/index.json.
* Discovery documents carry public metadata only: no user data, and no disabled, paid or site-custom tools or skills are advertised. A filter turns them off.

= 0.8.61 =
* Fixed: a Redirection redirect create that is refused at the last moment no longer leaves an undo point behind, and undoing a create never removes a different redirect that took its place.
* Rolling back a whole session that created a Redirection redirect and then edited it now removes the redirect as expected.

= 0.8.60 =
* New: Redirection plugin support. Agents can list its groups and redirects and create, edit, enable, disable or delete redirects, with a snapshot before each supported write.
* Redirects written through the Redirection plugin refuse loops, duplicate sources and unsafe targets before anything is saved.

= 0.8.59 =
* Custom widgets can now show live data: post, product and term lists, a navigation menu, breadcrumbs, the WooCommerce cart, and values from a remote JSON feed.
* Remote JSON is read only from https hosts you allow with the wpmcp_remote_json_allowed_hosts filter, never from private addresses, with a timeout, a size cap and caching.

= 0.8.58 =
* Pro: Kadence Blocks and GenerateBlocks support. Agents can read each suite's block schemas and insert or update its blocks with valid attributes and correct unique ids, and the blocks render with their generated CSS.
* Every block suite write is snapshotted and rolls back exactly, and GenerateBlocks' cached per-post CSS is rebuilt after both writes and rollbacks.

= 0.8.57 =
* Fix: the WooCommerce build no longer crashes when undoing a settings change. Any site on that build should update.
* The release builds now refuse to ship a hook that points at code the build leaves out.

= 0.8.56 =
* New: Elementor addon suite packs for Essential Addons, Premium Addons and Ultimate Addons. Agents can list each suite's widgets with their controls and switch its modules on or off, with every toggle undoable.
* Module toggles write the suite's own settings in its own format and are skipped cleanly when a suite is not active.

= 0.8.55 =
* New: extract-content can return a post's top keywords and 2 to 3 word phrases (pass keywords=N), ranked by frequency with the title and headings weighted higher.
* Keyword extraction reads builder content (blocks, shortcodes, Elementor and Bricks) as plain text, keeps non-English words whole and drops stopwords for the site language.

= 0.8.54 =
* New: manage WooCommerce shipping zones and methods (flat rate, free shipping, local pickup) and store webhooks through the woo-write tool. Supported changes can be rolled back exactly.
* Webhook signing secrets are never shown in responses, and delivery URLs must be public https addresses.

= 0.8.53 =
* Installing a plugin or theme from an uploaded ZIP no longer waits on the WordPress.org update check, so installs and their rollbacks work on sites without outbound network access.
* The test suite now fails any test that makes an unmocked HTTP request.

= 0.8.52 =
* New: export stored PHP snippets, custom blocks and custom widgets to one portable, checksummed JSON bundle and import it on another site, no cloud account needed. Every imported item lands inactive and is re-checked by its own store.
* Import refuses name collisions unless you ask it to rename, and the whole import can be undone with one rollback-session.
* Fix: a custom block keeps its name when its stored spec is saved again, instead of gaining a doubled "wpmcp-" prefix.

= 0.8.51 =
* New: create and edit WooCommerce orders through the woo-write tool (orders.create and orders.update): line items, addresses, shipping and fee lines, coupons, status and notes, with totals recalculated. No payment gateway is ever charged.
* Every order edit takes a full snapshot of the order, its items and totals, so rollback restores it exactly on both HPOS and legacy order storage; rolling back a created order moves it to the trash and returns its stock.

= 0.8.50 =
* Rolling back a post, page or ACF field group, post type or taxonomy now restores its last-modified date exactly, instead of resetting it to the time of the rollback.

= 0.8.49 =
* SEO support now covers Slim SEO, and with Pro, All in One SEO: titles, descriptions, canonical, robots and social fields per post and per term through the existing SEO tools.
* All in One SEO edits are snapshotted from its own tables and roll back exactly.

= 0.8.48 =
* WooCommerce brands: create, update, delete and assign product brands through the WooCommerce catalog ops, with a snapshot before each supported write so rollback restores it exactly.
* Brand images must be an existing Media Library image or pass the remote media guard, and deleting a brand needs confirmation and reports how many products use it.

= 0.8.47 =
* The Requests tab of the audit log can now be filtered by date, user, tool and outcome, and exported as CSV for review.
* The CSV export is administrator-only and redacts tokens, secret-looking arguments and arguments a tool marks as secret.

= 0.8.46 =
* Undoing a theme settings change for Astra, Kadence, GeneratePress or Blocksy now refreshes the theme's generated CSS, so the site shows the restored styles right away.
* The refresh only runs for the active theme; rolling back settings of an inactive theme leaves its caches untouched.

= 0.8.45 =
* New: Beaver Builder pages can be read and edited through the builder tools: detection, a node tree read, and node updates, adds, removes and moves or a whole-layout write, each undoable with rollback.
* Beaver Builder writes keep the editor's draft in step with the live layout, refuse pages with unpublished editor changes, and clear the page's layout CSS and JS cache.
* Fix: rolling back a post now keeps backslashes inside object-valued post meta exactly as they were.

= 0.8.44 =
* New theme settings packs for Kadence, and for GeneratePress and Blocksy (Pro): read and change global colors, typography, container width and basic header and footer settings through each theme's own storage. Each supported change is snapshotted and restorable with rollback, and a pack only appears while its theme is active.

= 0.8.43 =
* New: create-comment and reply-to-comment post a comment or reply as the current user, approved (for moderators) or held for moderation.
* Comments created this way are part of the undo history: rollback-operation and rollback-session move them to the trash, so they can still be restored.

= 0.8.42 =
* New: WPBakery page support in the builder tools. Detect WPBakery pages, read their layout as an element tree, and update, add, remove or move elements, with a snapshot before each supported write for rollback.

= 0.8.41 =
* New: create, update, move and delete classic sidebar widgets (including block widgets) with create-sidebar-widget, update-sidebar-widget, move-sidebar-widget and delete-sidebar-widget. Settings are sanitized by each widget's own update routine.
* Every widget change saves the widget's settings and the sidebar layout as one undo point, so a single rollback restores both.

= 0.8.40 =
* New: get-preview-link returns the preview URL for a draft, pending or scheduled post you can edit, so an agent can share a link to review before publishing.

= 0.8.39 =
* New: install a plugin or theme from a ZIP uploaded to the Media Library (off by default, requires confirm and the file's SHA-256; unsafe archives are refused before extraction, and rollback restores the previous version or removes the new one).
* New: search the wordpress.org theme directory.

= 0.8.38 =
* New: author ACF structure from an agent. Create and update field groups and their fields, register ACF post types and taxonomies, read and write options pages, list field types and validate values, all through the existing ACF tools with snapshot-first rollback.
* New: batch-update ACF field values across many posts in one call; the whole batch is validated first and runs under one session, so a single session rollback undoes it.
* Fix: rolling back a custom post type now restores its GUID exactly.

= 0.8.37 =
* New: the skills library is now available as MCP prompts and site context as MCP resources, so clients that support prompts and resources can use them directly. Both follow the same permissions and governance as the matching tools.
* New: prompts and resources work over both the HTTP and the WP-CLI stdio connection.

= 0.8.36 =
* Rolling back a session now moves posts it created to the trash: create-post, duplicate-post, create-custom-widget and create-custom-block record their creations in the undo history, so rollback-session and rollback-operation trash a created post (restore it from the trash) and deactivate a created widget or block spec. Nothing is permanently deleted.
* A change set built from a session now lists the posts, pages and widget or block specs that session created, not only the ones it edited.

= 0.8.35 =
* Verified on WordPress 7.1: each release package (directory, WooCommerce and full) was installed on a fresh 7.1 site and passed an MCP session with a snapshot and one-step rollback.

= 0.8.34 =
* New multi-site gateway: a gateway credential can be bound to a scoped identity, is accepted only on the MCP connection, and every call it makes is narrowed to that identity and recorded in the audit log.
* New cloud gateway provisioning and status, with an explicit gateway consent on cloud connect (off by default) and a kill switch (`wp wpmcp gateway-revoke`) that revokes the credential locally, even offline.
* The self-hosted proxy can route a tool call to one named site or broadcast it to every site, with a separate credential and session per site and a confirm gate for broadcast writes.

= 0.8.33 =
* New: import WooCommerce products in two steps. plan-product-import previews every row (create, update with a field-level diff, skip or error) without writing anything, and apply-product-import writes the approved plan, including variable products, variations and images, refusing if the store changed since.
* A whole product import is one undo session: rollback-session restores the updated products and removes the products, variations and images it created.

= 0.8.32 =
* New: push a site backup archive to another WordPress install over a secure connection, with a dry run by default, resumable chunked uploads and a restore plus URL rewrite on the target. Both sides must opt in before any migration can run.
* Improved: rewriting site URLs now takes a database safety archive first and reports how to undo the pass.

= 0.8.31 =
* New: Elementor v4 global variables (color, font and size design tokens; size tokens need Elementor Pro) can now be listed, created, updated and deleted, with strict type and value checks, a usage report before any delete, and one-step rollback.
* Fix: a breakpoint-only font size in Elementor global typography now enables custom typography, so tablet and mobile sizes actually render.

= 0.8.30 =
* New find-replace-content ability: site-wide find and replace across post content, titles, excerpts and selected post meta, preview-only by default, with every applied pass undoable in one step via rollback-session.
* Serialized and JSON meta, block attributes and page-builder data are never corrupted; unsafe items are skipped and reported.
* Fixed: rolling back a post change no longer strips backslashes from content or meta.

= 0.8.29 =
* New forms tools for Contact Form 7: list forms, fields and mail notifications, and read, trash, restore or delete Flamingo entries, with every status change snapshotted for rollback. Entry deletion needs confirmation and is off by default.
* Forms submissions are now treated as user data: every forms integration requires an administrator-level capability to read or change entries, and forms tools register only while their forms plugin is active.
* Pro: a forms adapter pack for WPForms, Gravity Forms, Formidable, Ninja Forms and Fluent Forms, covering forms, fields, notifications, entries and reversible entry status changes. These integrations move from the free tier to Pro.

= 0.8.28 =
* Pro: New WooCommerce operations catalog to discover, read and write store data across products, variations, orders, refunds, coupons, customers, shipping, taxes, webhooks and settings through WooCommerce's own REST API, with WooCommerce's permission checks as the final gate.
* Every change to existing store data is snapshotted and reversible, batches of up to 25 changes share one session for a single rollback, and changes a rollback could not undo are refused.
* Destructive store operations such as deletes and refunds are off by default, need an explicit per-site opt-in and a confirmation on every call, and refunds never contact the payment gateway unless asked.

= 0.8.27 =
* New get-rendered-html ability returns the rendered front-end HTML a visitor sees for a published page on this site, in chunks, with optional script stripping or text-only output, so agents can verify edits against what visitors actually get.
* get-rendered-html only ever fetches this site's own address: other hosts, IP addresses, non-web schemes and redirects that leave the site are refused, and drafts, private and password-protected posts are not fetched.

= 0.8.26 =
* Pro: New custom widget builder. Describe an Elementor widget as a data spec and the plugin compiles it into a real widget class. The generated PHP is linted against a closed allowlist before it touches disk, and it loads only from a hardened sandbox through a hash-verified manifest, so a tampered file stops loading.
* Compiling is opt-in through a filter and refuses without the edit_files capability or when DISALLOW_FILE_EDIT is set. Every control type escapes the same way in compiled and runtime rendering.

= 0.8.25 =
* New: sync your governance, exposure, skills and identity settings with WP MCP Cloud, with every synced change recorded and undoable through rollback.
* New: browse the WP MCP Cloud marketplace and install widget and block specs as inactive drafts, validated and sanitized before they are stored.

= 0.8.24 =
* Security: MCP OAuth access tokens are now bound to the MCP endpoint and no longer authenticate any other route on the site (the WordPress REST API, admin-ajax and so on). If a connected MCP client stops working after this update, reconnect it.
* OAuth discovery now names the MCP endpoint as the protected resource, lists the supported scope, is also served at the endpoint-specific well-known address, and unauthenticated MCP responses point clients to it.
* Refresh token redemption is now atomic, so two simultaneous refreshes with the same token can no longer both succeed.

= 0.8.23 =
* Deeper SEO support: SEOPress is now detected alongside Yoast, Rank Math, The SEO Framework and SureRank, and SEO edits now require permission to edit the target post.
* Pro: New SEO tools. Read and write term-level SEO, set OpenGraph and Twitter images, read resolved social meta, and generate meta tags and JSON-LD schema (Article, WebPage, LocalBusiness, Product). Every SEO write is snapshotted and reversible.

= 0.8.22 =
* New gateway credential tools: provision, inspect and revoke a site-local gateway credential with no cloud dependency. The client secret and refresh token are shown exactly once, re-provisioning rotates everything, and provision and revoke both require explicit confirmation.
* Refresh tokens now stop working when the user they belong to changes their password or is deleted. Existing refresh tokens keep working and pick up this protection on their next use.

= 0.8.21 =
* Fixed: undoing an Elementor edit could leave the page showing the undone styling, because the generated CSS file was not refreshed on rollback. Rollback of pages, the site kit and global classes, duplicated posts, and popup and import settings writes now clear Elementor's generated CSS and element render cache.
* New regenerate-elementor-css ability: rebuild Elementor's generated CSS for one page, or for the whole site with an explicit confirmation.
* Editing a page's raw Elementor data now clears only that page's caches instead of every page on the site.

= 0.8.20 =
* New: upload-media adds a file to the Media Library straight from base64 bytes, for agents that hold the file itself rather than a URL. Supports title, alt text, caption and a parent post.
* The file type is checked from the actual bytes against the site's allowed upload types, executables and SVG are refused, and the size is capped at the site upload limit (filterable with wpmcp_upload_media_max_bytes). Rolling the operation back deletes the upload and its files.

= 0.8.19 =
* Front-end redirects now read from the object cache instead of querying the database on every page view, and the cache refreshes automatically whenever a redirect is added, changed, removed or rolled back.
* Rolling back a set of database rows now refreshes the cache for every row it restored, even when a later row fails.
* Every remaining direct database query in the plugin now carries a documented reason, clearing the last WordPress coding standards warnings for direct and slow queries.

= 0.8.18 =
* The WooCommerce edition now ships the same WordPress.org-ready build as the main directory plugin, with no upgrade or licensing code in the package.
* Fixed a fatal error at boot in the WooCommerce edition caused by a missing cloud client class.
* The WooCommerce edition readme now discloses the optional cloud connection under External services.

= 0.8.17 =
* New: WooCommerce variations can be created and deleted, and up to 50 products or variations can be updated in one call, with the whole batch undoable as a single session.
* New: manage WooCommerce coupons (list, get, create, update, delete, and validate against store rules) and tax rates (list, create, update, delete), with a snapshot before each supported write for rollback.
* Deletes of variations, coupons and tax rates stay off until the site opts in, and always require confirmation.

= 0.8.16 =
* Cloud credentials are now stored encrypted: the cloud URL, API key and tokens are sealed in one authenticated-encryption vault keyed to your site's salts, existing plaintext settings are migrated automatically, and nothing is ever stored unencrypted if encryption is unavailable.
* Cloud access tokens refresh safely: refreshes are serialized across requests, a lost race never discards a working token, and cloud-status now reports a read-only token status.
* Secrets are scrubbed from cloud and transport error messages before they reach an MCP client, and every cloud option is protected from generic option writes.

= 0.8.15 =
* Hardened the release checks: an exception message that includes unescaped data now fails the automated plugin review, so this class of issue cannot return unnoticed.

= 0.8.14 =
* Internal: local test runs are now fully isolated from each other, even when two run in the same checkout. No change to the plugin itself.

= 0.8.13 =
* New: selective local-to-live sync. Build a change set of chosen pages, templates, patterns, menus and theme mods with their media, terms and template dependencies, inspect it, then apply it to another site with a dry run by default.
* Apply is snapshot-first and conflict-aware: objects changed on both sides are reported and left untouched unless explicitly forced, live-only data such as orders is never touched, and a whole sync can be undone with one session rollback.
* Objects created during a session (for example with create-post or duplicate-post) are not yet picked up automatically; list them explicitly when building the change set.

= 0.8.12 =
* Site backups can now be restored, not just checked: a real restore takes a safety archive first, puts the site in maintenance mode, validates every SQL statement before anything is written, and rolls back to the safety archive automatically if the import fails.
* Restores keep the acting administrator signed in when the same account exists in the restored database, can optionally swap in the backup's wp-content with a journalled rollback, and refuse to run twice at once.
* Database dumps no longer corrupt values containing a percent sign (such as permalink structures); older archives affected by this are repaired on restore with a warning.

= 0.8.11 =
* The External services section of the readme now names Openverse as the default, keyless stock image provider and links its privacy policy, plus the terms and privacy policy of every other listed service.
* search-stock-images falls back to Openverse when the provider is left empty, matching what the readme documents.
* The readme now discloses the WP MCP Cloud announcements check, which runs only after a cloud connection has been saved.

= 0.8.10 =
* New built-in theme builder: create header, footer and 404 site parts, show each one by include/exclude display conditions (entire site, front page, archives, search, 404, post types and single posts), and render them into both classic and block themes without a page builder.
* Site parts can be listed, previewed with a resolver that explains which part wins for a given page and why, edited, activated or deactivated, and deleted, with every change to an existing part snapshotted and reversible.

= 0.8.9 =
* Custom block builder: updating a block, changing its status and deleting it now take a snapshot first and return an operation ID, so each change can be undone with rollback.

= 0.8.8 =
* New custom code tools: add CSS scoped to a single page or a single Elementor element, sanitized when written and again when rendered, with a snapshot per page so each change can be rolled back on its own.
* Optional site-wide custom JavaScript, off by default. It works only when the site owner opens the `WPMCP_ALLOW_JS_INJECTION` gate and the caller can post unfiltered HTML, and every attempt is audited.
* The stored custom code options can no longer be read or changed through the generic option tools.

= 0.8.7 =
* Code quality: the remaining discouraged-function calls (serialization, base64 storage encoding and the opt-in PHP snippet runner) are now justified in place, and the coding-standards baseline is lower.

= 0.8.6 =
* Bridged third-party abilities are now governed one by one: each is checked against the same governance toggles, identity scope and block rules as built-in abilities before it runs, and refused abilities are hidden from discovery and logged.
* Sites can narrow the ability bridge to specific abilities or namespaces with the WPMCP_ABILITY_BRIDGE_ALLOWLIST constant or the wpmcp_ability_bridge_allowlist filter. The target ability's own permission check always still runs.

= 0.8.5 =
* Pro: New in-admin AI chat. Talk to your site from wp-admin using your own Anthropic API key, stored encrypted per user and never sent to the browser. Chat runs every tool through the same permission, governance, rate-limit and snapshot path as any MCP client, under its own scoped identity that admins can narrow.
* Any chat action that is not a pure read is shown as a proposal with its exact arguments and runs only after you approve it, with a single-use, server-verified approval bound to that call.
* The External services section discloses the chat's call to the Anthropic API, which happens only when an admin opts in and sends a message.

= 0.8.4 =
* New child theme scaffolding in the theme tools: create a child of the active theme with one confirmed call. It is off by default, never activates the child, and is fully reversible from the rollback history.
* New Astra settings in the theme tools: read and update Astra's core colors and content width when Astra is the active theme, with a snapshot before each supported change.
* Session rollback undoes a child theme scaffold only after reverting any theme switch made in the same session.

= 0.8.3 =
* Internal: each local test run now uses its own clean WordPress install, so parallel test runs no longer interfere with each other. No change to the plugin itself.

= 0.8.2 =
* New PHP snippet store: create, list, get, update and delete PHP snippets as stored, validated objects. Snippets are always created inactive, critical validation findings block creation, and each supported change is snapshotted and reversible. Activation is a separate, governed Pro operation that never executes code, and rollback always restores a snippet inactive.
* New theme tools: read the active theme's context (framework, parent and child, block theme support, menus) and write allowlisted theme mods with a snapshot for rollback. Theme writes are off by default.
* Elementor atomic elements follow Elementor 4.3's schema, and the Elementor version the test suite installs is pinned.
* Option names are matched the way the database matches them, so case, accent and invisible-character variants cannot reach a protected option.
* The full test suite now runs locally before every push, on WordPress 7.1 and the 6.9 minimum, with a coverage floor.

= 0.8.1 =
* Snapshot retention is now one flat number for every install (`Snapshot_Store::DEFAULT_HISTORY_LIMIT`, 20), raisable or lowerable for free through the new `wpmcp_snapshot_history_limit` filter (any whole number of 1 or more; anything else falls back to 20). The paid unlimited-history branch is gone.
* Upgrading sites keep the history they already have. If your snapshot table is deeper than 20, nothing is deleted until you either set the filter or use the "trim history" button in the admin notice.
* Pruning now deletes at most 200 snapshots per write, so a site with a deep history catches up over several writes instead of inside one request.
* Tested up to WordPress 7.1. The test suite runs on 7.1 and on the 6.9 minimum on every change.
* Only one WP MCP build boots per request: the full plugin, the wp.org build and the WooCommerce build rank themselves by a flavor header, and a lower-ranked copy stands down with an admin notice instead of colliding on shared constants.
* Translations load from the plugin's own languages/ directory (Domain Path header).
* New abilities: rewrite-site-urls (URL migration), restore-site-backup (with a dry-run compatibility gate), WooCommerce variation and stock tools, and an opt-in bridge for third-party abilities that honour show_in_rest.
* Change sets are derived from the snapshot ledger; caches are invalidated after rollback, raw database writes and term writes.
* The External services section names every outbound host.
* Dropped the third-party trademark from the tag list.

= 0.8.0 =
* Launch release.
* 200+ abilities across content, builders, and integrations.
* Snapshot-before-every-write safety core with one-click and session rollback.
* Six-layer governance, audit log, scoped identities, OAuth 2.1.
* Elementor, Gutenberg, Bricks, Divi, WooCommerce, ACF, Meta Box, and major SEO/forms/events plugin integrations.
* Pro: WP MCP Cloud sync client for widget and block specs.
* Freemius licensing shows its stock, default-off opt-in screen on activation rather than deciding consent for you. Sites that ran a pre-release build under anonymous mode see that connect screen once after upgrading; Skip dismisses it and the plugin keeps working unchanged. The WordPress.org build ships no licensing SDK at all.

== Upgrade Notice ==

= 2.12.0 =
Security: the query tool closes more private data, and its checks cover views and copied tables. Undo fixes. Updating is recommended.

= 2.11.0 =
The query tool no longer reads hidden fields of posts, such as WooCommerce prices, until an administrator allows it under WPMCP > Opt-in operations.

= 2.10.0 =
Fixes a bug where a change aimed at a post revision could reach the live post outside the undo point. Updating is recommended.

= 2.9.0 =
The discount code in the WPMCP Pro banner has ended and is no longer shown. Nothing else changes.

= 2.8.0 =
Hidden plugin fields can be opened to AI, one field at a time, by a site administrator. Nothing is open after the update.

= 2.7.0 =
A mistaken undo can be undone. Pro: a history limit set in a must-use plugin now applies, so undo points beyond it are removed.

= 2.6.0 =
Removes the WooCommerce 11.4 notice that WPMCP needs an update, and includes a security update of the MCP library. Kadence blocks keep their ids when a staged page is published.

= 2.5.2 =
Undo works on Cornerstone pages after someone has viewed them. BeTheme, Cornerstone and Oxygen 6 edits that visitors would not see are refused, and Elementor Pro global widget styles reach every page.

= 2.5.1 =
Edits in Divi, Bricks and WPBakery that were saved but not shown to visitors are now shown, or refused with the name of the element to edit instead.

= 2.5.0 =
New: a second Stage-first switch, off by default, for every published post and page. Backups now include the zip, gz, tar and sql files of plugins and themes up to 10 MB; make a new backup after the update.

= 2.4.2 =
Update before you restore a backup: a restore with files could remove plugin code and stop the site, and backup files are now checked more strictly. An undo that did not finish is no longer recorded as done.

= 2.4.1 =
Undoing an AI change no longer overwrites what a person or a later session changed since, and the undo preview matches the undo. Also fixes for scheduled posts, email addresses, ACF, Amelia 2.4.17 messages and Elementor 4 pages.

= 2.4.0 =
Page checks: an AI app can confirm an edit on the published page (heading, browser tab title, text, links) in one small call. WordPress 7.2 support, a fix for edits rolled back with "Verification failed" for users without unfiltered_html, and a free 14-day Pro trial.

= 2.3.0 =
Changed defaults: you confirm order moves that can capture or void a payment, not the AI; activating a plugin the AI installed needs the install-activation opt-in; page builder code needs unfiltered_html. New: free Elementor reads, ChatGPT search and fetch, run-plan with plan undo, Stage-first.

= 2.2.2 =
Fixes Claude Desktop connections: after updating, download the extension again from WPMCP > Connection. Also fixes connecting on plain permalinks, and redesigns the license activation, Agent History and Upgrade screens.

= 2.2.1 =
Fix release for BeTheme before 27.0: BeBuilder pages built or edited through WPMCP now show their text and settings, and pages saved by earlier versions are repaired on the next edit.

= 2.2.0 =
Fix and security release. Changed defaults: order status changes and customer notes no longer email customers unless asked, paid or closing order statuses need confirmation, plugin and theme activation on install and JetElements module switches need an opt-in, and schedule-event only queues events the site already has. Read the changelog before upgrading a store.

= 2.1.0 =
Fixes the custom Elementor widget crash. Elementor writes now need the page's current hash, and undo checks for later changes first. Undo history recorded before 2.1.0 cannot be conflict-checked, so restoring it requires approval in wp-admin; a preview is available.

= 2.0.5 =
Fixes: activating a plugin with an old Composer autoloader no longer takes the site down, and desktop and terminal apps such as Claude Code can sign in on their own local port. WPMCP Pro serves its Elementor editing skill.

= 2.0.4 =
Clearer rate limit refusals: they say how long to wait and how an administrator raises the safety speed limit (120 actions a minute by default). Purchases started from the WPMCP > Upgrade page are credited correctly.

= 2.0.3 =
Some AI apps may need to reconnect once: a connection the site removed, blocked or no longer knows is refused, and the message names your Connection page and MCP address. New WPMCP > Upgrade page.

= 2.0.2 =
Fixes from the 2.0.1 test pass. Write tools now refuse arguments they do not declare (find-broken-links and reindex-search take post_types, not post_type), and Modern Events Calendar get-event returns all_day as true or false.

= 2.0.1 =
Faster admin and front-end loading. list-operations leaves out the schemas of operations whose plugin is not active; pass include_schemas: true for all of them.

= 2.0.0 =
Update recommended for all sites. WPMCP Pro updates under Dashboard > Updates as before, keeping licence, History and settings; the free wpmcp.zip no longer has Elementor editing or the page builders. Over HTTP, a single-value tool result is now {"data": ...}.

= 1.2.3 =
Security hardening for undo; update recommended.

= 1.2.2 =
Security hardening for builder writes on multisite; update recommended.

= 1.2.1 =
The GitHub wpmcp.zip is now the full plugin and updates itself from GitHub releases. If you installed the 1.2.0 wpmcp.zip from GitHub, upload 1.2.1 once by hand; later updates appear under Dashboard > Updates.

= 1.2.0 =
New site security tools (hardening, file quarantine, compromise checks, backups outside the web root), an OAuth switch for ChatGPT, and new integrations. Recommended for all sites.

= 1.1.0 =
New integrations (WPGraphQL, search, image optimization, Advanced Ads, security status, payment gateway health and more) and fixes from the 1.0 test pass. Recommended for all sites.

= 1.0.1 =
Sites on PHP 8.1 must update: 1.0.0 does not load there.

= 1.0.0 =
First full release. Irreversible actions now need confirm:true in the call, writes refuse unknown arguments, and media deletes refuse when files cannot be backed up. Recommended for all sites.

= 0.9.1 =
Security update: masks personal data and credentials in many more reads, tightens permission checks and adds a dozen integrations. Recommended for all sites.

= 0.8.180 =
Free installs now see a dismissible WP MCP Pro notice on the Dashboard, the Plugins screen and WP MCP's own screens, with a launch coupon and a link to the pricing page. Dismissing hides it for 30 days; the third dismissal hides it for good. It never appears while a Pro licence is active.

= 0.8.179 =
Pro keeps unlimited snapshot history, and a lapsed licence holds the history instead of deleting it. No change for free sites.

= 0.8.178 =
Security: undoing a FunnelKit funnel change now requires FunnelKit's own permission to edit funnels, not only the store manager capability, so a user FunnelKit refuses can no longer delete or revert a funnel through rollback.

= 0.8.177 =
Internal: the test suite no longer prints PHP 8.5 deprecations from its own code or thousands of duplicate ability registration notices, so real warnings stand out. No change to the plugin itself.

= 0.8.176 =
Developer tooling: the local test gate now tests every unpinned third-party test plugin against its latest WordPress.org release on each run, rebuilding only what changed, and its summary names the plugin versions each leg ran against.

= 0.8.175 =
Test suite only: the multisite test run covers the latest network permission and theme checks; the plugin itself is unchanged.

= 0.8.174 =
Multisite: a recurring backup scheduled by a sub-site administrator before 0.8.168 no longer runs. Its schedule is disabled with a recorded reason, any backup it had already queued is canceled, and its existing archives are flagged for a network administrator to review.

= 0.8.173 =
Security: payment gateway credentials are now masked in database tool results too, including the before-image returned by row updates and deletes. Rollback still restores the exact stored values. Please update.

= 0.8.172 =
Every change is now also tested on a WordPress multisite network before release, so problems that only appear on a network are caught before they ship.

= 0.8.171 =
Fixed: on a multisite network, switch-theme and install-theme with activate now refuse a theme the network administrator has not enabled for the site, matching the WordPress Themes screen.

= 0.8.170 =
The test suite now runs against Elementor 4.3.4, the current Elementor release, with its recorded atomic widget schemas checked against that version.

= 0.8.169 =
Security: on multisite, the database tools now stay inside the current site for anyone who cannot manage the network. A site administrator can no longer read or change network tables, the main site's tables or other sites' tables, and network options are write-protected by default. Please update.

= 0.8.168 =
Security: on a multisite network, whole-database backup, restore and migration tools (trigger-backup, restore-site-backup, the backup job tools, rewrite-site-urls, push-site-archive and receive-site-archive) now require a network administrator. A sub-site administrator could previously back up every site's tables including password hashes, or restore network tables to become a super admin. Single-site installs are unchanged.

= 0.8.167 =
Internal: the changelog now lists each release's changes under the version that shipped them, and uses one label for Pro features. No change to the plugin itself.

= 0.8.166 =
Fixed: on a multisite network, sub-sites now get WP MCP's own tables (undo history, redirects, search index) on network activation, when a new site is created, and on the next admin or REST request, so undoable writes work on every site.

= 0.8.165 =
Pro: Amelia employees and events. Agents can now create and change Amelia employees with their working hours, breaks and days off, create, change, open or cancel events, and add event attendees, refused when the event has too few places left. No new tools: the operations sit on the existing plugin-data pair.

= 0.8.164 =
Security: agent memory entries can no longer be published, edited, created, copied, deleted or rolled back through the generic content, meta, staging, rollback or database row tools, even on an administrator connection. Entries are proposed with the memory tools and go live only when an administrator approves them in wp-admin.

= 0.8.163 =
Security: BuddyPress pending and banned group members are now listed only to the group's admins and to site moderators, matching BuddyPress, not to group mods.

= 0.8.162 =
Pro: Translate a page in a few calls on Polylang and WPML sites. Agents can list the posts still missing a translation into a language, create a linked draft translation (content, builder data, meta, template and featured image copied, categories and tags mapped to their translations), read all of a page's translatable text as numbered segments, and write the translations back as one change.

= 0.8.161 =
Security: payment gateway credentials (API keys, webhook secrets, tokens) are now masked when gateway settings are read through get-option or the REST passthrough, the same way the gateway tools already masked them.

= 0.8.160 =
Pro: Change FunnelKit funnels through FunnelKit itself. Agents can create, rename and delete funnels, add, reorder, enable, disable, publish and delete steps, and set checkout products with quantity and discount, seeing the price a buyer pays first with dry_run. Supported changes can be rolled back.

= 0.8.159 =
Fixed: on sites running the MCP Adapter plugin from WordPress.org (0.7.0), confirm prompts and background tasks work again for 2026-07-28 clients over HTTP, and tool listings carry their output schemas again.

= 0.8.158 =
Pro: Amelia bookings. On sites running Amelia, agents can read the booking setup, categories, services, employees with their working hours, customers, appointments, free slots, events with places left and event attendees, and create or change categories, services and customers, book, reschedule, approve, cancel or reject appointments. No new tools: the operations sit on the existing plugin-data pair.

= 0.8.157 =
Internal: no change to the plugin itself. This release carried the notes for the FluentCRM and MailPoet campaigns work, which shipped in 0.8.151 and is now listed there.

= 0.8.156 =
Internal: the changelog lists the WordPress 6.9 global styles fix under 0.8.145, the release that shipped it. No change to the plugin itself.

= 0.8.155 =
Security: local-live sync no longer reads or writes in-admin chat conversations or agent memory entries. Change sets exclude them by id or by session, and apply-change-set refuses them even when forced.

= 0.8.154 =
Security: rolling back a session or operation no longer lets a user undo a site or store setting they could not change themselves. WooCommerce settings changes now take manage_woocommerce to roll back, and a settings snapshot that names no capability takes manage_options.

= 0.8.153 =
Security: BuddyPress group members of a private group are now listed only to its members and moderators, and pending or banned rows only to the group's admins and mods.

= 0.8.152 =
Approving an OAuth client again no longer undoes the access level a site owner set on that connection: a read-only level or scoped identity binding stays in place, and the consent screen says so.

= 0.8.151 =
Security: save-as-template now keeps a page's protection. A template saved from a password-protected page keeps the password, and one saved from a private or unpublished page is created private, so lower roles can no longer read that content through the template.
Pro: FluentCRM and MailPoet campaigns, bulk import and automations. Agents can draft, edit and duplicate campaigns, send a test to themselves, import contacts without resubscribing anyone who opted out, and switch automations on or off, through each plugin's own API, with rollback-operation to undo each.

= 0.8.150 =
Development: every push is now tested on the WordPress 6.9 minimum as well as 7.1, and a failing test run no longer skips the checks after it.

= 0.8.149 =
Internal: a changelog-only release that moved the WordPress 6.9 global styles fix to the 0.8.146 entry; 0.8.156 corrected it to 0.8.145, the release that shipped it. No change to the plugin itself.

= 0.8.148 =
Pro: FluentCRM and MailPoet contacts, lists and tags. Agents can read contacts, lists, tags, custom fields, campaigns and automations, and create, update, tag, list and delete contacts and lists through each plugin's own API, so its hooks, automations and opt-in rules run. Supported writes can be undone with rollback-operation.

= 0.8.147 =
Undoing a BuddyPress group create no longer deletes other members' data: once someone else has joined, been invited, been notified or posted in the group, the undo is refused with the reason and nothing is deleted.

= 0.8.146 =
Pro: TablePress tables. Agents can list, read, export, render and find where a table is placed, create tables, edit cells, insert and delete rows and columns, update options, copy, rename the id, delete, import CSV, JSON or HTML, and place a table on a page, all through TablePress's own table model. Each supported write is snapshotted and can be rolled back.

= 0.8.145 =
New opt-in setting on the Connection screen, "Delete all WP MCP data when the plugin is deleted" (or define WPMCP_UNINSTALL_DELETE_DATA in wp-config.php): deleting the plugin then also removes its tables, settings, credentials and backup archives on every site. Off by default, so your data is kept.

= 0.8.144 =
New: limit who can manage WP MCP to chosen administrators, from the Connection screen or with WPMCP_MANAGEMENT_ADMINS in wp-config.php. By default every administrator can still manage it, so nothing changes until you set a list.

= 0.8.143 =
WP MCP now takes part in WordPress's personal data tools: Tools > Export Personal Data lists a person's records from WP MCP's undo snapshots, activity logs, agent memory, search index and (Pro) chat, and Erase Personal Data removes them.

= 0.8.142 =
Fixed: duplicate-post now keeps the password of a password-protected post on the copy, so a duplicate is protected exactly like its source.

= 0.8.141 =
Security: the content and store tools now follow WordPress's publishing permissions. Creating a post, page, product or coupon needs that type's create capability, and publishing, scheduling or making it private needs its publish capability, so Contributors can save drafts and submit for review but no longer publish, and Authors can no longer create pages. Editors, Administrators and Shop Managers are unaffected.

= 0.8.140 =
OAuth sign-in from MCP clients now works on sites installed in a subdirectory and on subdirectory multisite subsites: the authorization server metadata is also served at the site's /.well-known/openid-configuration address, and a network's main site answers the domain-root discovery addresses for its subsites.

= 0.8.139 =
update-settings and get-settings now cover the site language (WPLANG), timezone (an identifier such as Europe/Berlin, or a UTC+N offset), date format, time format and first day of the week, each change undoable with rollback-operation.

= 0.8.138 =
New: upload-media can add PDFs, videos and other large files without sending the bytes through the chat. Pass an https url to import any allowed file type from a public address, or grant: true to get a short-lived, single-use upload link and a ready curl command for a file on your machine.

= 0.8.137 =
Fix: deactivating the plugin now removes all of its scheduled events (the OAuth clean-up, backup schedules and background jobs); reactivating restores only the schedules your settings still ask for, at their configured times.

= 0.8.136 =
Form, course and lesson listings now show only the items you are allowed to read: other users' drafts and private items no longer appear in SureForms and MetForm form lists, LMS course lists and course outlines, and totals count only what you can see.

= 0.8.135 =
sideload-image can now generate an image from a prompt (with an optional ratio) through the AI provider the site owner connected under Settings > Connectors on WordPress 7.0 and later, and saves it to the Media Library with alt text, the prompt and the model recorded. Calls are refused with a clear reason when no image-capable provider is configured.

= 0.8.134 =
New: recurring backups. trigger-backup can now run a backup type daily or weekly at a set site time, keeping only the newest scheduled archives you choose to retain; manual backups are never pruned and a failed run deletes nothing.

= 0.8.133 =
Security hardening: event and donation form listings (The Events Calendar, Modern Events Calendar, GiveWP) now show only the entries the current user may read, and their totals count only those.

= 0.8.132 =
Content writes now refuse a post another user has open in the editor, naming who holds it and when their lock was last refreshed, and write nothing. Your own open editor and expired locks never block, reads and previews are never blocked, and undo waits until the editor is closed.

= 0.8.131 =
New: when you approve an MCP client over OAuth you now choose its access: full, read-only, or (site owners) one of your scoped identities. Read-only connections can list and read but are refused anything that changes the site. Clients connected before this update keep full access until you change them on the Connection screen.

= 0.8.130 =
Security hardening: get-post no longer returns the content or excerpt of a password-protected post to a user who cannot edit it (it reports `protected` instead, as the REST API does), other reads of that content are refused, and search no longer matches inside it.

= 0.8.129 =
Fix: pages built with Breakdance 1.x are now detected, readable and editable. The builder tools read and write whichever layout key a page uses, and rollback restores that same key.

= 0.8.128 =
File edits to PHP files are now checked: a file that does not parse is refused with the line of the error, and an edit that causes a fatal error on the front end or in admin is reverted automatically in the same call.

= 0.8.127 =
Page builder design systems are now editable: update-builder-content can add, update and remove Bricks global classes, variables and palette colors, and Breakdance classes and palette colors, each change undoable with rollback-operation and refused if the data changed since it was read.

= 0.8.126 =
Security: the content tools now apply WordPress's per-post permissions. Contributors and Authors can only change, delete or undo changes to posts they are allowed to edit, and can only read other users' drafts and private posts when WordPress would let them. Editors and Administrators keep full access.

= 0.8.125 =
Security: the content tools now require each post type's own capabilities. A non-public post type needs that type's edit capability, and one without an admin screen is refused below administrator, so Contributors, Authors and Editors can no longer read other plugins' private records (such as enrollments, orders or form entries) through the generic post tools. Some calls that used to succeed are now refused.

= 0.8.124 =
Pro: Tutor LMS and LifterLMS course structure. Agents can read a course as a tree of sections (Tutor LMS topics), lessons and quizzes with their questions, create courses, add sections, lessons and quizzes, edit and reorder them, and supported changes can be undone with rollback.

= 0.8.123 =
rollback-session now refuses a run whose undo points were pruned however long ago it happened, and says clearly when no undo points were ever recorded under a session id.

= 0.8.122 =
Content edits (block updates, builder saves, find and replace, mirror restores, site template and global styles saves, change set syncs, stage publishing and the accessibility fix passes) no longer rewrite a post's unchanged title and excerpt for users without the unfiltered_html capability.

= 0.8.121 =
Bulk runs recorded under one session (background media optimization, product imports, multi-call database cleanups) now stay fully undoable with rollback-session after later changes on the site: snapshot history keeps or drops a session as a whole instead of cutting it to the history limit.

= 0.8.120 =
Changing a site part, custom widget, custom block or memory entry status, moving content to the trash, or editing only a title, status or meta field no longer rewrites the stored content, excerpt or title for users without the unfiltered_html capability.

= 0.8.119 =
Pro: optimize-media can now run over the whole Media Library in the background, with progress you can check and one undo for the entire run.

= 0.8.118 =
Fixed: undoing the creation of a custom widget, custom block or post no longer rewrites its stored content, excerpt or title for users without the unfiltered_html capability (common on multisite).

= 0.8.117 =
Fixed: rolling back a post as a user without the unfiltered_html capability (for example an Author) now restores its content, excerpt, title and custom fields exactly as they were stored, instead of running them through the HTML filters again.

= 0.8.116 =
Pro: New optimize-media compresses Media Library JPEG and PNG images, can cap their dimensions and writes WebP and AVIF copies using your server's own image editor, reporting bytes saved. Nothing is sent to an outside service.

= 0.8.115 =
Rolling back a comment, term or user edit now restores the stored text exactly, including HTML, block markup and a lone less-than sign, instead of running it through the save filters again.

= 0.8.114 =
Backslashes now survive every content write: posts, pages, excerpts, meta, terms, menus, comments, users, media details, Elementor settings and code snippets keep escaped block markup, JSON escapes and literal backslashes byte for byte.

= 0.8.113 =
New: site-wide governance. A default-off site_wide setting on update-governance-settings logs ability calls made outside the MCP endpoint (the core abilities REST route, other servers, WP-CLI or other plugins' PHP), for third-party abilities as well as wpmcp's own, and in enforce mode refuses abilities you disabled by name on every entry point.

= 0.8.112 =
Stage edits to a live page: duplicate-post can make a private draft copy of a published post, page or custom post type entry, then publish it back over the original (same ID, URL, author, date and comments, undoable in one step) or discard it. Publishing refuses if the original changed since the copy was made, unless forced.

= 0.8.111 =
scan-security can now check WordPress core, installed plugins and installed themes against the free WPVulnerability database with vulnerabilities:true, reporting each match with its identifier, severity, affected range and fixed-in version, and pointing the fix at update-plugin, update-theme or manage-updates.

= 0.8.110 =
New: database cleanup on delete-transient. A dry run (the default) reports how many expired transients, old revisions, stale auto-drafts, trashed items, spam comments and orphaned meta rows would go and the space it frees; a confirmed run deletes them in bounded batches with a cursor to continue.

= 0.8.109 =
Fix: Site Health, content export and broken-link scan tools no longer advertise themselves as read-only, since they can send a test email, write an export file or queue a background scan. Clients that auto-approve read-only tools now ask first.

= 0.8.108 =
Scoped identities can now be pinned to IP addresses and CIDR ranges (IPv4 and IPv6) with the new allowed_ips option on create-identity. Requests from any other address are refused before any tool runs and recorded in the audit log.

= 0.8.107 =
Site Health can now check mail delivery: it reports how the site sends email (PHP mail, SMTP or a mail service plugin, and the effective From address) without exposing credentials, and can send one confirmed test message to your own address or the site admin email.

= 0.8.106 =
Fixed the comment edit and delete tools, which refused every user including administrators. They now work for administrators and editors, and still check that the caller may edit the specific comment.

= 0.8.105 =
New: get-builder-content can read the site-wide design system of Bricks, Breakdance and Oxygen 6: global classes, variables and color palettes, local templates including headers and footers, and the element catalog with each element's control schema.

= 0.8.104 =
New: incident response. incident-response lists and revokes application passwords (never showing secrets), ends login sessions for one user or everyone, rotates the keys and salts in wp-config.php with a backup, and reinstalls core files the security scan flags from the checksum-verified official package, undoable with rollback-operation.

= 0.8.103 =
Destructive tools now ask you to confirm through your MCP client when it supports elicitation, instead of refusing until the agent passes confirm:true; clients without it keep working exactly as before.

= 0.8.102 =
New: manage-updates applies WordPress core updates (and pending database upgrades) only with confirm:true and a fresh full-site backup, with an optional expected-version guard, and toggles plugin and theme auto-updates as undoable changes.

= 0.8.101 =
New: read and restyle block themes through global styles. site-templates-read and site-templates-write take entity global_styles to read the theme, user and merged theme.json layers, patch palette, font, element and block styles by path, apply a style variation or reset, each write undoable.

= 0.8.100 =
Fix: Elementor padding, margin, border radius and gap values written by the Elementor tools now show their real numbers in the Elementor editor panel instead of 0.

= 0.8.99 =
New: MCP clients can now sign in through OAuth with a client metadata document (an https URL as their client ID), the registration method the MCP authorization spec now prefers. Dynamic client registration keeps working for older clients.

= 0.8.98 =
New: agents can edit block theme templates, template parts (header, footer and the rest) and navigation menus, with a snapshot before each supported write.

= 0.8.97 =
Elementor edits now succeed on pages that contain a widget registered only on some requests (for example a checkout widget), and that widget is kept intact instead of the edit being rolled back.

= 0.8.96 =
New: find-unused-media lists Media Library attachments that nothing on the site references, checking featured images, the site logo and icon, post content, page builder data, post and term meta, and options, with each file's size on disk.

= 0.8.95 =
New: agents can read and manage robots.txt rules, an llms.txt built from chosen pages, and which post types, taxonomies or posts appear in the WordPress XML sitemap, with a snapshot before each supported write.

= 0.8.94 =
Ready for the next WordPress MCP adapter: both the HTTP endpoint and the stdio transport now speak MCP protocol 2026-07-28 (sessionless discovery via server/discover) alongside 2025-11-25.

= 0.8.93 =
New: get-site-health runs the Site Health tests, including those other plugins add, and returns each result's status, label, badge, description and recommended action as plain text.

= 0.8.92 =
Pro: Browse and import Spectra's remote pattern library through the block suite pattern tools while Spectra is active. Only free Gutenberg block patterns are offered, each import is one undoable write, and its images are brought into the Media Library through the same guarded download as other remote media.

= 0.8.91 =
FunnelKit funnel reads now give a stable reason code with every count or list they cannot read, so an unavailable value is never mistaken for zero or none.

= 0.8.90 =
New: classic Oxygen (4.x and earlier) pages can now be read and edited structurally through get-builder-content and update-builder-content. Update, add, remove or move one element by path, or replace the whole tree; untouched elements, including ones wpmcp does not know, keep their exact bytes, and supported writes are undoable with rollback.

= 0.8.89 =
Fix: rolling back a BuddyPress write now restores only the rows it saved, by id, so membership requests, notifications and replies that other members add after the write are kept.

= 0.8.88 =
Fixed: rolling back a BuddyPress write no longer removes activity, notifications or other rows that someone else added while the write was running. Only the rows the write itself created are removed.

= 0.8.87 =
New: Thrive Architect pages can now be read and edited structurally through get-builder-content and update-builder-content. Update, add, remove or move one element by path, or replace the whole layout; untouched markup, including elements wpmcp does not know, keeps its exact bytes, and supported writes are undoable with rollback.

= 0.8.86 =
Fix: BuddyPress writes now run through BuddyPress itself, so its hooks fire. A group created through the tools gets its "created the group" activity item, and add-ons listening for group, profile field and activity changes now hear about them.

= 0.8.85 =
FunnelKit funnel reads now say why a count or offer list is unavailable, such as a paid FunnelKit add-on not being active, instead of returning zero or an empty list.

= 0.8.84 =
New: Avada (Fusion Builder) pages can now be read and edited structurally through get-builder-content and update-builder-content. Update, add, remove or move one element by path, or replace the whole layout; untouched elements keep their exact markup.

= 0.8.83 =
Pro: Browse and import patterns from the WordPress.org Pattern Directory through the block suite pattern tools. Each import is one undoable write, and its images are brought into the Media Library through the same guarded download as other remote media.

= 0.8.82 =
Security: rolling back a deleted post no longer restores commenters' email addresses, IP addresses or user agents for users without the moderate_comments capability. The post and its comments still come back, with those fields blank, and the rollback response says so.

= 0.8.81 =
New: Oxygen 6 pages can be read and edited through the builder tools: detection, a node tree read, and node updates, adds, removes and moves or a whole-layout write, each undoable with rollback.

= 0.8.80 =
Pro: Spectra blocks inserted by an agent now render with their styles on the front end. New blocks get the same selector settings Spectra's editor gives them.

= 0.8.79 =
Pro: Read FunnelKit funnels and their steps. Agents can list funnels and see each step in order with its linked page, linked products, status and basic view and conversion counts, and no customer data is ever returned.

= 0.8.78 =
New: BuddyPress integration. Read groups, group members, the activity stream and extended profile fields; create and update groups, edit profile field definitions, and hide or delete activity items, all snapshotted and undoable with rollback. The tools appear only while BuddyPress (or another supported data plugin) is active.

= 0.8.77 =
get-rendered-html can now continue a read from a byte offset, returns the next offset to read from, and includes a content hash so agents can tell when a page changed between reads.

= 0.8.76 =
Pro: Spectra, Otter Blocks and Blocksy companion blocks join the block suite support. Agents can read their block schemas and insert or update their blocks with correct unique ids, and each suite's cached styles are rebuilt after writes and rollbacks.

= 0.8.75 =
WooCommerce payment gateways: list and read gateway settings with every key, secret, password and token masked, and change a gateway's enabled state, title, description, order or non-secret settings, with each change snapshotted for exact rollback.

= 0.8.74 =
Security: undoing a change to a comment or product review now requires the capability to moderate comments (and, for a review, to edit its product), because the saved copy holds the commenter's email and IP address.

= 0.8.73 =
New: read-only status for UpdraftPlus, Duplicator, Solid Security, MonsterInsights and W3 Total Cache (last backups and schedules, backup packages, enabled security modules and last scan, analytics connection and tracking settings, enabled caches), with credentials and IP addresses never returned.

= 0.8.72 =
Internal: the bundled compliance checker no longer reports superglobal names that appear only in code comments or docblocks.

= 0.8.71 =
Pro: analyze-seo can look up keyword search volume, difficulty, CPC and intent, and backlink counts for a domain or URL, from your own DataForSEO account. Save the credentials once with set-seo-data-key; they are stored encrypted and never returned.

= 0.8.70 =
New: product review moderation on the WooCommerce ops. List reviews by product, rating and status, approve, hold, mark as spam, trash, edit the text or reply as the store; supported changes can be rolled back exactly, rating and verified flag included.

= 0.8.69 =
New: a git-friendly content mirror. export-content with mirror:true writes builder page data (Elementor, blocks, Bricks, Divi, WPBakery, Beaver Builder, Breakdance) as stable, pretty-printed JSON files under uploads, one per page.

= 0.8.68 =
Fixed: empty cells in the admin ability grid show a plain hyphen.

= 0.8.67 =
Internal: code comments and documentation cleanup, plus a shared cache helper for global variables. No change to plugin behavior.

= 0.8.66 =
New: JetEngine, Pods and TranslatePress integrations. Read field definitions and read or write post field values for JetEngine and Pods (including Pods table storage), and read or write TranslatePress string translations, all snapshotted and undoable with rollback. The tools appear only while one of these plugins is active.

= 0.8.65 =
New: Breakdance pages can be read and edited through the builder tools: detection, a node tree read, and node updates, adds, removes and moves or a whole-layout write, each undoable with rollback.

= 0.8.64 =
Fix: rolling back a shipping zone creation now removes the zone only while it is still the zone that was created; a different zone that reuses the id is left in place and the skipped restore is reported.

= 0.8.63 =
New: single, archive and search templates with dynamic data bindings. Bind post title, content, excerpt, featured image, author, date, permalink, terms, site name, tagline and logo, plus ACF fields when ACF is active, with display conditions and escaping per field type.

= 0.8.62 =
New: agents and directories can discover this site's MCP server before connecting, through a public server card, an AI catalog at /.well-known/ai-catalog.json and an agent skills index at /.well-known/agent-skills/index.json.

= 0.8.61 =
Fixed: a Redirection redirect create that is refused at the last moment no longer leaves an undo point behind, and undoing a create never removes a different redirect that took its place.

= 0.8.60 =
New: Redirection plugin support. Agents can list its groups and redirects and create, edit, enable, disable or delete redirects, with a snapshot before each supported write.

= 0.8.59 =
Custom widgets can now show live data: post, product and term lists, a navigation menu, breadcrumbs, the WooCommerce cart, and values from a remote JSON feed.

= 0.8.58 =
Pro: Kadence Blocks and GenerateBlocks support. Agents can read each suite's block schemas and insert or update its blocks with valid attributes and correct unique ids, and the blocks render with their generated CSS.

= 0.8.57 =
Fix: the WooCommerce build no longer crashes when undoing a settings change. Any site on that build should update.

= 0.8.56 =
New: Elementor addon suite packs for Essential Addons, Premium Addons and Ultimate Addons. Agents can list each suite's widgets with their controls and switch its modules on or off, with every toggle undoable.

= 0.8.55 =
New: extract-content can return a post's top keywords and 2 to 3 word phrases (pass keywords=N), ranked by frequency with the title and headings weighted higher.

= 0.8.54 =
New: manage WooCommerce shipping zones and methods (flat rate, free shipping, local pickup) and store webhooks through the woo-write tool. Supported changes can be rolled back exactly.

= 0.8.53 =
Installing a plugin or theme from an uploaded ZIP no longer waits on the WordPress.org update check, so installs and their rollbacks work on sites without outbound network access.

= 0.8.52 =
New: export stored PHP snippets, custom blocks and custom widgets to one portable, checksummed JSON bundle and import it on another site, no cloud account needed. Every imported item lands inactive and is re-checked by its own store.

= 0.8.51 =
New: create and edit WooCommerce orders through the woo-write tool (orders.create and orders.update): line items, addresses, shipping and fee lines, coupons, status and notes, with totals recalculated. No payment gateway is ever charged.

= 0.8.50 =
Rolling back a post, page or ACF field group, post type or taxonomy now restores its last-modified date exactly, instead of resetting it to the time of the rollback.

= 0.8.49 =
SEO support now covers Slim SEO, and with Pro, All in One SEO: titles, descriptions, canonical, robots and social fields per post and per term through the existing SEO tools.

= 0.8.48 =
WooCommerce brands: create, update, delete and assign product brands through the WooCommerce catalog ops, with a snapshot before each supported write so rollback restores it exactly.

= 0.8.47 =
The Requests tab of the audit log can now be filtered by date, user, tool and outcome, and exported as CSV for review.

= 0.8.46 =
Undoing a theme settings change for Astra, Kadence, GeneratePress or Blocksy now refreshes the theme's generated CSS, so the site shows the restored styles right away.

= 0.8.45 =
New: Beaver Builder pages can be read and edited through the builder tools: detection, a node tree read, and node updates, adds, removes and moves or a whole-layout write, each undoable with rollback.

= 0.8.44 =
New theme settings packs for Kadence, and for GeneratePress and Blocksy (Pro): read and change global colors, typography, container width and basic header and footer settings through each theme's own storage. Each supported change is snapshotted and restorable with rollback, and a pack only appears while its theme is active.

= 0.8.43 =
New: create-comment and reply-to-comment post a comment or reply as the current user, approved (for moderators) or held for moderation.

= 0.8.42 =
New: WPBakery page support in the builder tools. Detect WPBakery pages, read their layout as an element tree, and update, add, remove or move elements, with a snapshot before each supported write for rollback.

= 0.8.41 =
New: create, update, move and delete classic sidebar widgets (including block widgets) with create-sidebar-widget, update-sidebar-widget, move-sidebar-widget and delete-sidebar-widget. Settings are sanitized by each widget's own update routine.

= 0.8.40 =
New: get-preview-link returns the preview URL for a draft, pending or scheduled post you can edit, so an agent can share a link to review before publishing.

= 0.8.39 =
New: install a plugin or theme from a ZIP uploaded to the Media Library (off by default, requires confirm and the file's SHA-256; unsafe archives are refused before extraction, and rollback restores the previous version or removes the new one).

= 0.8.38 =
New: author ACF structure from an agent. Create and update field groups and their fields, register ACF post types and taxonomies, read and write options pages, list field types and validate values, all through the existing ACF tools with snapshot-first rollback.

= 0.8.37 =
New: the skills library is now available as MCP prompts and site context as MCP resources, so clients that support prompts and resources can use them directly. Both follow the same permissions and governance as the matching tools.

= 0.8.36 =
Rolling back a session now moves posts it created to the trash: create-post, duplicate-post, create-custom-widget and create-custom-block record their creations in the undo history, so rollback-session and rollback-operation trash a created post (restore it from the trash) and deactivate a created widget or block spec. Nothing is permanently deleted.

= 0.8.35 =
Verified on WordPress 7.1: each release package (directory, WooCommerce and full) was installed on a fresh 7.1 site and passed an MCP session with a snapshot and one-step rollback.

= 0.8.34 =
New multi-site gateway: a gateway credential can be bound to a scoped identity, is accepted only on the MCP connection, and every call it makes is narrowed to that identity and recorded in the audit log.

= 0.8.33 =
New: import WooCommerce products in two steps. plan-product-import previews every row (create, update with a field-level diff, skip or error) without writing anything, and apply-product-import writes the approved plan, including variable products, variations and images, refusing if the store changed since.

= 0.8.32 =
New: push a site backup archive to another WordPress install over a secure connection, with a dry run by default, resumable chunked uploads and a restore plus URL rewrite on the target. Both sides must opt in before any migration can run.

= 0.8.31 =
New: Elementor v4 global variables (color, font and size design tokens; size tokens need Elementor Pro) can now be listed, created, updated and deleted, with strict type and value checks, a usage report before any delete, and one-step rollback.

= 0.8.30 =
New find-replace-content ability: site-wide find and replace across post content, titles, excerpts and selected post meta, preview-only by default, with every applied pass undoable in one step via rollback-session.

= 0.8.29 =
New forms tools for Contact Form 7: list forms, fields and mail notifications, and read, trash, restore or delete Flamingo entries, with every status change snapshotted for rollback. Entry deletion needs confirmation and is off by default.

= 0.8.28 =
Pro: New WooCommerce operations catalog to discover, read and write store data across products, variations, orders, refunds, coupons, customers, shipping, taxes, webhooks and settings through WooCommerce's own REST API, with WooCommerce's permission checks as the final gate.

= 0.8.27 =
New get-rendered-html ability returns the rendered front-end HTML a visitor sees for a published page on this site, in chunks, with optional script stripping or text-only output, so agents can verify edits against what visitors actually get.

= 0.8.26 =
Pro: New custom widget builder. Describe an Elementor widget as a data spec and the plugin compiles it into a real widget class. The generated PHP is linted against a closed allowlist before it touches disk, and it loads only from a hardened sandbox through a hash-verified manifest, so a tampered file stops loading.

= 0.8.25 =
New: sync your governance, exposure, skills and identity settings with WP MCP Cloud, with every synced change recorded and undoable through rollback.

= 0.8.24 =
Security: MCP OAuth access tokens are now bound to the MCP endpoint and no longer authenticate any other route on the site (the WordPress REST API, admin-ajax and so on). If a connected MCP client stops working after this update, reconnect it.

= 0.8.23 =
Deeper SEO support: SEOPress is now detected alongside Yoast, Rank Math, The SEO Framework and SureRank, and SEO edits now require permission to edit the target post.

= 0.8.22 =
New gateway credential tools: provision, inspect and revoke a site-local gateway credential with no cloud dependency. The client secret and refresh token are shown exactly once, re-provisioning rotates everything, and provision and revoke both require explicit confirmation.

= 0.8.21 =
Fixed: undoing an Elementor edit could leave the page showing the undone styling, because the generated CSS file was not refreshed on rollback. Rollback of pages, the site kit and global classes, duplicated posts, and popup and import settings writes now clear Elementor's generated CSS and element render cache.

= 0.8.20 =
New: upload-media adds a file to the Media Library straight from base64 bytes, for agents that hold the file itself rather than a URL. Supports title, alt text, caption and a parent post.

= 0.8.19 =
Front-end redirects now read from the object cache instead of querying the database on every page view, and the cache refreshes automatically whenever a redirect is added, changed, removed or rolled back.

= 0.8.18 =
The WooCommerce edition now ships the same WordPress.org-ready build as the main directory plugin, with no upgrade or licensing code in the package.

= 0.8.17 =
New: WooCommerce variations can be created and deleted, and up to 50 products or variations can be updated in one call, with the whole batch undoable as a single session.

= 0.8.16 =
Cloud credentials are now stored encrypted: the cloud URL, API key and tokens are sealed in one authenticated-encryption vault keyed to your site's salts, existing plaintext settings are migrated automatically, and nothing is ever stored unencrypted if encryption is unavailable.

= 0.8.15 =
Hardened the release checks: an exception message that includes unescaped data now fails the automated plugin review, so this class of issue cannot return unnoticed.

= 0.8.14 =
Internal: local test runs are now fully isolated from each other, even when two run in the same checkout. No change to the plugin itself.

= 0.8.13 =
New: selective local-to-live sync. Build a change set of chosen pages, templates, patterns, menus and theme mods with their media, terms and template dependencies, inspect it, then apply it to another site with a dry run by default.

= 0.8.12 =
Site backups can now be restored, not just checked: a real restore takes a safety archive first, puts the site in maintenance mode, validates every SQL statement before anything is written, and rolls back to the safety archive automatically if the import fails.

= 0.8.11 =
The External services section of the readme now names Openverse as the default, keyless stock image provider and links its privacy policy, plus the terms and privacy policy of every other listed service.

= 0.8.10 =
New built-in theme builder: create header, footer and 404 site parts, show each one by include/exclude display conditions (entire site, front page, archives, search, 404, post types and single posts), and render them into both classic and block themes without a page builder.

= 0.8.9 =
Custom block builder: updating a block, changing its status and deleting it now take a snapshot first and return an operation ID, so each change can be undone with rollback.

= 0.8.8 =
New custom code tools: add CSS scoped to a single page or a single Elementor element, sanitized when written and again when rendered, with a snapshot per page so each change can be rolled back on its own.

= 0.8.7 =
Code quality: the remaining discouraged-function calls (serialization, base64 storage encoding and the opt-in PHP snippet runner) are now justified in place, and the coding-standards baseline is lower.

= 0.8.6 =
Bridged third-party abilities are now governed one by one: each is checked against the same governance toggles, identity scope and block rules as built-in abilities before it runs, and refused abilities are hidden from discovery and logged.

= 0.8.5 =
Pro: New in-admin AI chat. Talk to your site from wp-admin using your own Anthropic API key, stored encrypted per user and never sent to the browser. Chat runs every tool through the same permission, governance, rate-limit and snapshot path as any MCP client, under its own scoped identity that admins can narrow.

= 0.8.4 =
New child theme scaffolding in the theme tools: create a child of the active theme with one confirmed call. It is off by default, never activates the child, and is fully reversible from the rollback history.

= 0.8.3 =
Internal: each local test run now uses its own clean WordPress install, so parallel test runs no longer interfere with each other. No change to the plugin itself.

= 0.8.2 =
New PHP snippet store: create, list, get, update and delete PHP snippets as stored, validated objects. Snippets are always created inactive, critical validation findings block creation, and each supported change is snapshotted and reversible. Activation is a separate, governed Pro operation that never executes code, and rollback always restores a snippet inactive.

= 0.8.1 =
Snapshot history is now the same 20 operations on every install, free and Pro alike. Nothing is deleted on upgrade: a site that already has a deeper history keeps it until you choose, either through the admin notice or the filter:
`add_filter( 'wpmcp_snapshot_history_limit', fn() => 500 );`
Tested up to WordPress 7.1. Adds the build coexistence guard (one WP MCP build per request), self-hosted translations, and new migration, backup and WooCommerce abilities. See the changelog.

= 0.8.0 =
First public release.
