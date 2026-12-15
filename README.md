<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="assets/readme/wpmcp-logo-horizontal-dark-bg.svg">
  <img src="assets/readme/wpmcp-logo-horizontal-light-bg.svg" width="420" alt="WPMCP, the WordPress MCP server plugin, logo">
</picture>

# WordPress MCP Server Plugin (WPMCP)

### AI agents can break a live WordPress or WooCommerce site. WPMCP lets you take the change back.

**WPMCP by [wpmcp-pro.com](https://wpmcp-pro.com)** is a free, self-hosted WordPress MCP plugin for Claude, ChatGPT, Cursor and other AI agents. It takes a snapshot before each supported write, rolls the change back on its own when the check after it fails, and lets you undo one change or a whole AI session, free.

WPMCP is the WordPress MCP plugin published at wpmcp-pro.com (GitHub: wpmcp/wordpress-mcp), first released on 12 July 2026. It is not affiliated with any other product using a similar name, including wpmcp.co. WPMCP has a Free plugin and WPMCP Pro; WPMCP itself has no Plus or Agency plan. WPMCP Pro comes in four plans: 1 site, 10 sites, 100 sites and Unlimited sites, each yearly or lifetime ([pricing](https://wpmcp-pro.com/pricing)). Free Elementor is supported; Elementor editing is WPMCP Pro.

<img src="assets/readme/undo-demo.gif" width="900" alt="WordPress MCP server demo: an AI agent changes a page heading over MCP, then one click on Restore in the WPMCP History screen puts the original back">

**Did WPMCP save you a rollback? [Star it on GitHub](https://github.com/wpmcp/wordpress-mcp) so other WordPress builders can find it.** It is a small project, and every star helps.

[Docs](https://wpmcp-pro.com/docs) · [Abilities](https://wpmcp-pro.com/abilities) · [Integrations](https://wpmcp-pro.com/integrations) · [Changelog](https://wpmcp-pro.com/changelog) · [Pricing](https://wpmcp-pro.com/pricing) · [WooCommerce edition](https://github.com/wpmcp/wordpress-mcp-for-woocommerce)

[![Latest release](https://img.shields.io/github/v/release/wpmcp/wordpress-mcp?label=release)](https://github.com/wpmcp/wordpress-mcp/releases/latest)
[![GitHub stars](https://img.shields.io/github/stars/wpmcp/wordpress-mcp?style=social)](https://github.com/wpmcp/wordpress-mcp/stargazers)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL%20v2%2B-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-8892BF.svg)](https://php.net)
[![WordPress](https://img.shields.io/badge/WordPress-%3E%3D6.9-21759B.svg)](https://wordpress.org)

### [Download wpmcp.zip](https://wpmcp-pro.com/download?utm_source=github&utm_medium=referral&utm_campaign=readme&utm_content=hero)

</div>

**What you get**

- **Undo for AI edits:** a snapshot before each supported write, automatic rollback when the check after it fails, and undo of one change or a whole AI session, free.
- **Your own AI, no usage caps or credits:** use your own Claude, ChatGPT, Cursor, Antigravity or any MCP client as much as your AI plan allows. A built-in safety speed limit (120 actions a minute, adjustable) stops a runaway agent from flooding your site.
- **Content and page builders:** posts, pages, media, menus and Gutenberg blocks in the free plugin; Elementor, Bricks, Divi and other builders with Pro.
- **WooCommerce:** products, variations, prices, stock, orders and coupons, each supported write with undo.
- **Self-hosted and free:** a GPL plugin that runs on your own WordPress site. 274 free abilities, 407 with Pro.

## Quick start

1. Download [wpmcp.zip](https://wpmcp-pro.com/download?utm_source=github&utm_medium=referral&utm_campaign=readme&utm_content=install).
2. In wp-admin, go to **Plugins > Add New > Upload Plugin**, choose the zip, click **Install Now**, then **Activate**.
3. Open **WPMCP > Connection** and follow its four steps: pick your app, create the connection, add it to your app (the config is filled in for you, or use one of the blocks below), and check that it signed in.

Then ask your AI something read-only to see it work, for example: "List my five latest posts and their status."

Requires WordPress 6.9+ and PHP 8.1+. Free installs update in one click from **Dashboard > Updates**.

The free plugin keeps your last 20 changes with no time limit. Pro keeps unlimited history while the licence is active. A few writes cannot be undone; they are [listed](docs/reference/safety-model.md#what-cannot-be-undone), and each says so in its response.

## Copy-paste config

The endpoint is `https://your-site.com/wp-json/mcp/wpmcp-server`. Each block below signs in with a WordPress application password sent as HTTP Basic auth. The **WPMCP > Connection** screen fills in the block for the app you pick, with your site and credential, so pasting from there is the quickest route. To fill one in by hand, build the header value like this:

```bash
echo -n "your-username:xxxx xxxx xxxx xxxx xxxx xxxx" | base64
# Authorization value: Basic <that output>
```

<details open>
<summary><strong>Claude Code</strong></summary>

One command in your project:

```bash
claude mcp add --transport http wpmcp https://your-site.com/wp-json/mcp/wpmcp-server --header "Authorization: Basic BASE64_OF_username:application-password"
```

Or paste into `.mcp.json`:

```json
{
  "mcpServers": {
    "wpmcp": {
      "type": "http",
      "url": "https://your-site.com/wp-json/mcp/wpmcp-server",
      "headers": {
        "Authorization": "Basic BASE64_OF_username:application-password"
      }
    }
  }
}
```

</details>

<details>
<summary><strong>Claude Desktop</strong></summary>

Easiest: on **WPMCP > Connection**, pick Claude Desktop, click **Create connection**, download `wpmcp.mcpb` and double-click it, then enter the username and application password when asked.

Or merge this into `claude_desktop_config.json`, then fully quit and reopen Claude Desktop. The config file only runs local servers, so this entry starts the `mcp-remote` bridge, which needs Node.js:

```json
{
  "mcpServers": {
    "wpmcp": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://your-site.com/wp-json/mcp/wpmcp-server", "--header", "Authorization:${WPMCP_AUTH_HEADER}"],
      "env": { "WPMCP_AUTH_HEADER": "Basic BASE64_OF_username:application-password" }
    }
  }
}
```

Keep `Authorization:${WPMCP_AUTH_HEADER}` without a space; the value with its space goes in `env`. The claude.ai and Claude Desktop custom connector signs in with OAuth instead, which is off by default: see the [client reference](docs/reference/connecting-clients.md#oauth-and-the-custom-connector).

</details>

<details>
<summary><strong>Cursor</strong></summary>

Paste into `.cursor/mcp.json` (project) or `~/.cursor/mcp.json` (global). Cursor takes `url` and `headers` for a remote server, with no `type` key:

```json
{
  "mcpServers": {
    "wpmcp": {
      "url": "https://your-site.com/wp-json/mcp/wpmcp-server",
      "headers": {
        "Authorization": "Basic BASE64_OF_username:application-password"
      }
    }
  }
}
```

Then open **Customize** in Cursor's sidebar and make sure `wpmcp` is turned on. Cursor's MCP guide: [docs.grok.com/build/agents-window/mcp](https://docs.grok.com/build/agents-window/mcp).

</details>

<details>
<summary><strong>Antigravity</strong></summary>

In Antigravity, open **Customizations > Installed**, scroll to **MCP Servers** and click **Copy Config File Path**. Paste this into that file (`mcp_config.json`) and save, then quit and reopen Antigravity and start a new conversation so the tools load:

```json
{
  "mcpServers": {
    "wpmcp": {
      "type": "http",
      "url": "https://your-site.com/wp-json/mcp/wpmcp-server",
      "headers": {
        "Authorization": "Basic BASE64_OF_username:application-password"
      }
    }
  }
}
```

</details>

<details>
<summary><strong>Gemini CLI and Antigravity CLI</strong></summary>

Gemini CLI now needs a Gemini Code Assist Standard or Enterprise license, a paid Gemini API key (`GEMINI_API_KEY`) or Vertex AI. Free accounts and Google AI Pro or Ultra (Google One) plans moved to Antigravity CLI on 18 June 2026 ([Gemini CLI authentication](https://geminicli.com/docs/get-started/authentication/)). The Connection screen has no preset for either: pick Other, then Any MCP client, for the address and the `Authorization` header.

Gemini CLI, with a paid key or license: run

```bash
gemini mcp add --transport http --header "Authorization: Basic BASE64_OF_username:application-password" wpmcp https://your-site.com/wp-json/mcp/wpmcp-server
```

or add this to `settings.json` (`~/.gemini/settings.json`, or `.gemini/settings.json` in a project). `httpUrl` is streamable HTTP; `url` would mean SSE ([Gemini CLI MCP servers](https://geminicli.com/docs/tools/mcp-server/)):

```json
{
  "mcpServers": {
    "wpmcp": {
      "httpUrl": "https://your-site.com/wp-json/mcp/wpmcp-server",
      "headers": {
        "Authorization": "Basic BASE64_OF_username:application-password"
      }
    }
  }
}
```

Antigravity CLI, for free and Google AI Pro or Ultra accounts: run

```bash
agy mcp add --type http -H "Authorization: Basic BASE64_OF_username:application-password" wpmcp https://your-site.com/wp-json/mcp/wpmcp-server
```

or add this to `~/.gemini/config/mcp_config.json` (all projects) or `.agents/mcp_config.json` (one workspace). Antigravity takes `serverUrl` (or `url`) and does not support `httpUrl` or `sseUrl` ([Antigravity MCP](https://antigravity.google/docs/mcp/)):

```json
{
  "mcpServers": {
    "wpmcp": {
      "serverUrl": "https://your-site.com/wp-json/mcp/wpmcp-server",
      "headers": {
        "Authorization": "Basic BASE64_OF_username:application-password"
      }
    }
  }
}
```

</details>

<details>
<summary><strong>Windsurf</strong></summary>

The Connection screen does not print a Windsurf block yet. Windsurf runs local (stdio) MCP servers from its `mcp_config.json` (open it from the MCP servers panel in Windsurf's settings), so the route that works with any stdio client is the same `mcp-remote` bridge Claude Desktop uses, which needs Node.js:

```json
{
  "mcpServers": {
    "wpmcp": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://your-site.com/wp-json/mcp/wpmcp-server", "--header", "Authorization:${WPMCP_AUTH_HEADER}"],
      "env": { "WPMCP_AUTH_HEADER": "Basic BASE64_OF_username:application-password" }
    }
  }
}
```

Then refresh the MCP servers list in Windsurf.

</details>

ChatGPT, Codex, VS Code and other clients: see [Supported AI apps](#supported-ai-apps-claude-code-codex-cursor-chatgpt-claude-desktop) below.

> **WPMCP Pro, 10% off for GitHub users:** use code `WPMCPGIT` at [wpmcp-pro.com/pricing](https://wpmcp-pro.com/pricing?coupon=WPMCPGIT&utm_source=github&utm_medium=referral&utm_content=readme)

## What you can do

WPMCP gives your AI assistant named abilities (MCP tools) for each job below. 274 are free and Pro adds 133, for 407 in all. Integrations register only while their plugin is active, so your AI sees tools for what your site actually runs. The full list, with free and Pro marked, is at [wpmcp-pro.com/abilities](https://wpmcp-pro.com/abilities).

- **Pages and page builders.** Free: posts, pages, media and menus, and Gutenberg blocks: read, add, update, move, duplicate and remove blocks, insert patterns and convert HTML to blocks, with the block markup checked after each edit (`add-block`, `update-block`, `insert-pattern`, `convert-html-to-blocks`). Free Elementor reads: the kit with a design-system report, theme builder templates and which one applies, dynamic tags, Elementor 4 global classes and variables and the Elementor version (`get-global-settings`, `list-theme-templates`, `resolve-theme-template`, `list-dynamic-tags`, `list-global-classes`, `list-global-variables`, `detect-elementor-version`). Pro: deep Elementor editing (widgets, containers, global colors and typography, dynamic tags, theme builder templates and popups with Elementor Pro, and Elementor 4 atomic flexbox, div-block and widgets on sites with atomic elements on). Every Elementor page write carries the hash from the last read, so an edit based on a stale read is refused, and widget settings are checked against the widget's live schema before they are written. Pro also adds read and edit for Bricks, Divi, Beaver Builder, Breakdance, Oxygen, Oxygen Classic, WPBakery, Avada, Thrive Architect, Cornerstone, BeTheme (BeBuilder), Flatsome (UX Builder), Brizy, SiteOrigin Page Builder, Kirki and Visual Composer (`detect-builder`, `get-builder-content`, `update-builder-content`). Pro also covers the block plugins Kadence Blocks, GenerateBlocks, Spectra, Otter Blocks, Blocksy, Stackable, Ultimate Blocks, GreenShift, Essential Blocks and CoBlocks. Builder guides: [Elementor](https://wpmcp-pro.com/elementor-mcp), [Gutenberg](https://wpmcp-pro.com/gutenberg-mcp), [Kadence](https://wpmcp-pro.com/kadence-mcp), [GenerateBlocks](https://wpmcp-pro.com/generateblocks-mcp), [BeTheme](https://wpmcp-pro.com/betheme-mcp). Per builder detail: [page builders](docs/reference/page-builders.md).
- **WooCommerce.** Free: products and variations, bulk price changes, stock and low stock lists, orders with their status and notes, coupons, tax rates, a sales report and product import (`create-product`, `bulk-update-products`, `update-order-status`, `create-coupon`, `get-sales-report`). Pro adds WooCommerce Subscriptions, Bookings and Memberships. [WooCommerce guide](https://wpmcp-pro.com/mcp-for-woocommerce). A store only build is the [WooCommerce edition](https://github.com/wpmcp/wordpress-mcp-for-woocommerce).
- **Forms.** Read forms and their entries. Free: Contact Form 7, Forminator, SureForms and MetForm. Pro: Gravity Forms, WPForms, Ninja Forms, Fluent Forms and Formidable Forms.
- **SEO.** Free: titles, descriptions, canonical and noindex through Yoast SEO, Rank Math, SEOPress, All in One SEO, The SEO Framework, SureRank or Slim SEO (`get-seo-meta`, `update-seo-meta`), redirects, robots.txt rules, a generated llms.txt and sitemap lists (`update-crawler-files`), broken link checks, internal link suggestions and Search Console queries. Pro adds SEO analysis, schema markup, social images and term SEO. [SEO guide](https://wpmcp-pro.com/mcp-for-seo).
- **Custom fields.** Free: ACF fields and field groups (`get-fields`, `update-fields`, `list-field-groups`), Meta Box, JetEngine and Pods, plus post and term meta. Field value writes stay off until you opt in.
- **Users.** Free: list and read users, create non-admin users (the new user gets an email to set a password) and edit non-admin profiles. Admin accounts are refused, and edits never change a role or password.
- **Plugins and themes.** Free: search, install, activate, deactivate, update and delete plugins; search, install, switch, update and delete themes (`install-plugin`, `activate-plugin`, `switch-theme`, `manage-updates`). Updating and deleting plugins and themes stay off until you opt in.
- **Backups.** Free: full, database, files, uploads, content or static backups, now or on a schedule (`trigger-backup`), with status and manifest reads, and a restore that runs as a dry run unless you say otherwise (`restore-site-backup`).
- **Security.** Free: a scan for malware, core file integrity, hardening gaps, outdated software and known vulnerabilities, with a 0 to 100 score and ranked fixes (`scan-security`), and incident steps: revoke application passwords, end login sessions, rotate salts and reinstall core files (`incident-response`).
- **Undo.** Free: a snapshot before each supported write and an automatic rollback when the check after it fails. Undo one change (`rollback-operation`) or a whole AI session (`rollback-session`), or restore one change with a click on the History screen. An undo checks first whether the object changed after the operation: by default it is refused if so, and you can preview it or restore only the unaffected objects. Free keeps the last 20 undo points; Pro keeps unlimited history while the licence is active. The few things that cannot be undone are [listed](docs/reference/safety-model.md#what-cannot-be-undone), and each says so in its response.

**Free vs Pro in one line:** the free plugin covers undo, Gutenberg, site management, WooCommerce stores, SEO, custom fields, backups and security; Pro adds Elementor and the other builders, the Pro form plugins, WooCommerce Subscriptions, Bookings and Memberships, unlimited undo history and agent memory. [Pricing](https://wpmcp-pro.com/pricing).

Risky tools (raw database writes, file edits, package updates, code execution) ship switched off until you opt in. WPMCP is built on the WordPress Abilities API and the official WordPress MCP Adapter. [All integrations](https://wpmcp-pro.com/integrations).

<p align="center">
  <img src="assets/readme/history.png" width="900" alt="WPMCP History screen in wp-admin listing WordPress MCP agent operations, each with a one-click Restore button">
</p>

## How undo works

```
snapshot (before)  ->  apply the change  ->  verify  ->  ok?
     |                                          |         |
 stored by                              on failure:    return
 operation and                          auto-rollback   operation id
 agent session                          + raise error
```

Snapshots are taken at the WordPress data layer (post content, meta, terms, options, users), so rollback works the same for every page builder.
Each write returns an operation id: `rollback-operation` undoes one, `rollback-session` unwinds a whole agent run, and the History screen restores any single operation with one click.
Free keeps the last 20 operations; Pro keeps every one while the licence is active. Read the full list of [what cannot be undone](docs/reference/safety-model.md#what-cannot-be-undone).

## Supported AI apps: Claude Code, Codex, Cursor, ChatGPT, Claude Desktop

WPMCP is a remote MCP server at `https://your-site.com/wp-json/mcp/wpmcp-server` (streamable HTTP), so it works with any MCP client over HTTP (application passwords work out of the box; clients that sign in with OAuth need the Allow OAuth sign-in switch on the Connection screen turned on first). In wp-admin, **WPMCP > Connection** walks you through four steps: pick your app, create the connection, add it with the config filled in and ready to paste, and check that it signed in.

- **Claude Code:** pick Claude Code and run the `claude mcp add --transport http` command it gives you, or paste the `.mcp.json` block. [Guide](https://wpmcp-pro.com/wordpress-mcp-claude-code).
- **Claude Desktop:** pick Claude Desktop and double-click the `wpmcp.mcpb` bundle, or use the `claude_desktop_config.json` entry (needs Node.js), or the custom connector, which signs in with OAuth. [Guide](https://wpmcp-pro.com/wordpress-mcp-claude).
- **claude.ai:** add a custom connector with the address; it signs in with OAuth. [Guide](https://wpmcp-pro.com/wordpress-mcp-claude).
- **ChatGPT:** pick ChatGPT, then on chatgpt.com open Plugins, click + and choose "Add custom MCP server" with the address; it signs in with OAuth (no Developer mode needed). Write actions need a Business, Enterprise or Edu plan; on Pro, OpenAI documents read and fetch only ([OpenAI help](https://help.openai.com/en/articles/12584461-developer-mode-apps-and-full-mcp-connectors-in-chatgpt-beta)). [Guide](https://wpmcp-pro.com/wordpress-mcp-chatgpt).
- **Cursor:** pick Cursor, paste the block into `.cursor/mcp.json`, then turn `wpmcp` on under Customize in Cursor's sidebar. [Guide](https://wpmcp-pro.com/wordpress-mcp-cursor).
- **Antigravity:** pick Antigravity and paste the block into its `mcp_config.json`.
- **Gemini CLI and Antigravity CLI:** Gemini CLI needs a Code Assist license, a paid Gemini API key or Vertex AI; free and Google AI Pro or Ultra accounts use Antigravity CLI. See the Gemini CLI and Antigravity CLI block above.
- **VS Code:** pick Other, then VS Code, and paste the block into `.vscode/mcp.json`.
- **Codex and any other MCP client:** the Connection screen has no Codex preset yet. Pick Other, then Any MCP client, and give your client the address and the `Authorization` header it shows (or the common `mcp.json` shape). The same works for any client that speaks MCP over HTTP.

OAuth sign-in (ChatGPT and the Claude custom connector) is off by default; turn it on in step 2 of the Connection screen. All guides: [connecting clients](https://wpmcp-pro.com/docs/connecting-clients). Stuck? Each guide ends with the common snags, and [Verifying the connection](https://wpmcp-pro.com/docs/connecting-clients#verifying-the-connection) shows how to check it end to end. The [client reference](docs/reference/connecting-clients.md) has the protocol detail.

## Sample prompts

Paste-once blueprints in [prompts/](prompts/), each ending with an undo step:

- [Claude WordPress prompt: rebuild a homepage hero with undo](prompts/claude-wordpress-homepage-hero-with-undo.md)
- [WordPress AI agent prompt: bulk-fix SEO titles, then review in History](prompts/wordpress-ai-agent-bulk-seo-titles.md)
- [WooCommerce MCP prompt: update prices with a one-step rollback](prompts/woocommerce-mcp-price-update-with-rollback.md)
- [WordPress MCP prompt: build a Gutenberg landing page, then undo it](prompts/gutenberg-landing-page-wordpress-mcp.md)

## Free vs Pro

The free plugin is complete on its own: the safety engine and undo, Gutenberg editing, site management and the WooCommerce store tools.
Pro adds unlimited undo history, Elementor deep editing, the other page builders, WooCommerce Subscriptions, Bookings and Memberships, agent project memory and priority support.
WPMCP Pro comes in four plans: 1 site, 10 sites, 100 sites and Unlimited sites, each yearly or lifetime.
Pro comes from the Freemius checkout on the [pricing page](https://wpmcp-pro.com/pricing): after checkout you get the licence key and the Pro download, which also stay in your Freemius account. GitHub releases carry the free plugin only. The detail is in [Free vs Pro](docs/reference/free-vs-pro.md).

## Developer docs

Building on WPMCP or wiring it into your own agent? The full tool and protocol reference is in [docs/reference/](docs/reference/README.md). Guides for site owners are at [wpmcp-pro.com/docs](https://wpmcp-pro.com/docs).

## Contributing

Issues and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md), or open an issue to talk through a larger change first.

## Security

WPMCP edits live sites on an agent's instructions, so every admin action is capability-checked and nonce-protected, output is escaped and database access is parameterized. Found a vulnerability? Please open a private security advisory rather than a public issue.

## License

[GPL-2.0-or-later](LICENSE). Study it, fork it, ship it. If it saves you a rollback, [star it on GitHub](https://github.com/wpmcp/wordpress-mcp) so other WordPress builders can find it.
