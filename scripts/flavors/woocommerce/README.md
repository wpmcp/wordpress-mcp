<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/wpmcp/wordpress-mcp/main/assets/readme/wpmcp-logo-horizontal-dark-bg.svg">
  <img src="https://raw.githubusercontent.com/wpmcp/wordpress-mcp/main/assets/readme/wpmcp-logo-horizontal-light-bg.svg" width="380" alt="WPMCP logo">
</picture>

# WooCommerce MCP Server (Safe MCP for WooCommerce)

### Let your AI agent run your WooCommerce store, with undo.

Free, self-hosted GPL plugin for Claude, ChatGPT, Cursor and any MCP client.<br>
Products, variations, orders, coupons, tax rates and store content, with a snapshot before each supported write.

[![Install in VS Code](https://img.shields.io/badge/VS_Code-Install_WPMCP-0098FF?style=flat-square&logo=visualstudiocode&logoColor=white)](https://vscode.dev/redirect/mcp/install?name=wpmcp&inputs=%5B%7B%22type%22%3A%22promptString%22%2C%22id%22%3A%22wpmcp_site%22%2C%22description%22%3A%22Your%20WordPress%20site%20domain%20only%2C%20for%20example%20example.com%20%28no%20https%3A%2F%2F%29%22%7D%2C%7B%22type%22%3A%22promptString%22%2C%22id%22%3A%22wpmcp_auth%22%2C%22description%22%3A%22base64%20of%20username%3Aapplication-password%20%28WordPress%20%3E%20Users%20%3E%20Profile%20%3E%20Application%20Passwords%29%22%2C%22password%22%3Atrue%7D%5D&config=%7B%22type%22%3A%22http%22%2C%22url%22%3A%22https%3A%2F%2F%24%7Binput%3Awpmcp_site%7D%2Fwp-json%2Fmcp%2Fwpmcp-server%22%2C%22headers%22%3A%7B%22Authorization%22%3A%22Basic%20%24%7Binput%3Awpmcp_auth%7D%22%7D%7D) [![Install in VS Code Insiders](https://img.shields.io/badge/VS_Code_Insiders-Install_WPMCP-24bfa5?style=flat-square&logo=visualstudiocode&logoColor=white)](https://insiders.vscode.dev/redirect/mcp/install?name=wpmcp&inputs=%5B%7B%22type%22%3A%22promptString%22%2C%22id%22%3A%22wpmcp_site%22%2C%22description%22%3A%22Your%20WordPress%20site%20domain%20only%2C%20for%20example%20example.com%20%28no%20https%3A%2F%2F%29%22%7D%2C%7B%22type%22%3A%22promptString%22%2C%22id%22%3A%22wpmcp_auth%22%2C%22description%22%3A%22base64%20of%20username%3Aapplication-password%20%28WordPress%20%3E%20Users%20%3E%20Profile%20%3E%20Application%20Passwords%29%22%2C%22password%22%3Atrue%7D%5D&config=%7B%22type%22%3A%22http%22%2C%22url%22%3A%22https%3A%2F%2F%24%7Binput%3Awpmcp_site%7D%2Fwp-json%2Fmcp%2Fwpmcp-server%22%2C%22headers%22%3A%7B%22Authorization%22%3A%22Basic%20%24%7Binput%3Awpmcp_auth%7D%22%7D%7D&quality=insiders) [![Install in Cursor](https://cursor.com/deeplink/mcp-install-dark.svg)](https://cursor.com/install-mcp?name=wpmcp&config=eyJ1cmwiOiJodHRwczovL1lPVVItU0lURS5jb20vd3AtanNvbi9tY3Avd3BtY3Atc2VydmVyIiwiaGVhZGVycyI6eyJBdXRob3JpemF0aW9uIjoiQmFzaWMgQkFTRTY0X09GX3VzZXJuYW1lOmFwcGxpY2F0aW9uLXBhc3N3b3JkIn19)

<sub>Install the plugin on your store first. VS Code asks for your domain and credential. Cursor installs with placeholders: replace `YOUR-SITE.com` and the Basic value afterwards. Claude Code: [one command](#connect-your-ai-app).</sub>

### [Download safe-mcp-for-woocommerce.zip](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/releases/latest/download/safe-mcp-for-woocommerce.zip)

[![Latest release](https://img.shields.io/github/v/release/wpmcp/wordpress-mcp-for-woocommerce?label=release)](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/releases/latest)
[![GitHub stars](https://img.shields.io/github/stars/wpmcp/wordpress-mcp-for-woocommerce?style=social)](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/stargazers)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL%20v2%2B-blue.svg)](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-8892BF.svg)](https://php.net)
[![WordPress](https://img.shields.io/badge/WordPress-%3E%3D6.9-21759B.svg)](https://wordpress.org)
[![WooCommerce](https://img.shields.io/badge/WooCommerce-required-7F54B3.svg)](https://woocommerce.com)

</div>

| Without WPMCP | With WPMCP | In the code |
|---|---|---|
| A wrong bulk price update across 50 products means fixing each one by hand | Each product in a bulk update gets its own snapshot; undo the whole batch in one call, or just one product | [`Bulk_Update_Products.php`](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/src/Tools/WooCommerce/Bulk_Update_Products.php), [`Rollback_Session.php`](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/src/Tools/Rollback_Session.php) |
| A write that lands wrong stays live until someone notices | A snapshot before each supported write; if the check after it fails, the change is rolled back on its own and reported as failed | [`Safe_Mutation.php`](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/src/Safety/Safe_Mutation.php) |
| An agent with a code or SQL tool can do anything to a live store | This build has no code execution, SQL console, file editor or code snippets; an agent that asks for one is told it is not in this build | [`Not_In_Build.php`](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/src/MCP/Not_In_Build.php) |
| A runaway agent can hammer your store | 120 actions a minute per user by default, adjustable | [`Rate_Limiter.php`](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/src/RateLimit/Rate_Limiter.php) |

<div align="center">

[Watch the setup on YouTube](https://www.youtube.com/@wpmcp) · [Docs](https://wpmcp-pro.com/docs) · [Agent skills](https://github.com/wpmcp/wordpress-safety-skills) · [Full plugin: wpmcp/wordpress-mcp](https://github.com/wpmcp/wordpress-mcp) · [Changelog](https://wpmcp-pro.com/changelog) · [Pricing](https://wpmcp-pro.com/pricing)

**If WPMCP saved your store from a bad edit, [a star](https://github.com/wpmcp/wordpress-mcp-for-woocommerce) helps other store owners find it.**

</div>

## Quick start

1. Download [safe-mcp-for-woocommerce.zip](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/releases/latest/download/safe-mcp-for-woocommerce.zip).
2. In WordPress (with WooCommerce active), go to **Plugins > Add New > Upload Plugin**, choose the zip, click **Install Now**, then **Activate**.
3. Open **WPMCP > Connection** and follow its four steps to connect Claude, ChatGPT or Cursor.

Then ask your AI to update a product, and undo it from the **WPMCP** History screen.

The plugin installs as **Safe MCP for WooCommerce** (slug `safe-mcp-for-woocommerce`). It is the WooCommerce build of [WPMCP](https://github.com/wpmcp/wordpress-mcp). This edition shows no update notices: install each new release the same way and choose **Replace current with uploaded**.

## Connect your AI app

The endpoint is `https://your-site.com/wp-json/mcp/wpmcp-server`. The **WPMCP > Connection** screen fills in the config for the app you pick. To set one up by hand, create a WordPress application password (**Users > Profile > Application Passwords**) and build the header value:

```bash
echo -n "your-username:xxxx xxxx xxxx xxxx xxxx xxxx" | base64
# Authorization value: Basic <that output>
```

Claude Code, one command in your project:

```bash
claude mcp add --transport http wpmcp https://your-site.com/wp-json/mcp/wpmcp-server --header "Authorization: Basic BASE64_OF_username:application-password"
```

## What it does

Safe MCP for WooCommerce turns your store into an MCP (Model Context Protocol) server, built on the official WordPress Abilities API. Connect Claude Code, Claude Desktop, ChatGPT, Cursor, VS Code or any MCP client and let an AI agent manage products, look after orders, and edit your store's pages and content.

Every supported write takes a snapshot first. A wrong bulk price update, a bad product edit, a page the agent got wrong: each is one click from undone in the History screen.

### What agents can do

- Products: create, update, delete, list, bulk update, categories, stock and pricing, variations, low-stock reports, and bulk product imports (planned first, then applied)
- Orders: list, read, update status, add order notes, sales reports
- Coupons: create, update, delete, list, read and validate
- Tax rates: list, create, update, delete
- Store content: pages, posts, Gutenberg blocks, menus, media
- SEO metadata through Yoast SEO, Rank Math, or SEOPress
- Site context, diagnostics, exports, and scheduled maintenance
- Media library work, including stock image search and import
- Security scans, performance analysis, and plugin/theme installs and updates from WordPress.org

### Safety model

- Automatic snapshot before each supported write, with browsable history and one-click restore
- Session rollback: undo an agent's supported writes from one conversation in one step
- Layered governance where permissions can only be narrowed, never widened
- Full audit log of every tool call
- No remote code execution tools of any kind
- No file browser or editor, no SQL console and no code snippets

### What it does not do

It has no tool to read, list, search, write, edit, delete or quarantine files, run SQL or write database rows directly, search and replace across the whole site, store or create code snippets, move a site to or from another server, restore the whole site from a backup archive, reinstall core files, or rewrite wp-config.php. An agent that asks for one of those tools by name is told it is not in this build.

Snapshots are per-operation undo, not full-site backups. Keep your backup plugin.

## Requirements

- WordPress 6.9 or later
- PHP 8.1 or later
- WooCommerce active

## Want Elementor, Bricks, Divi and unlimited undo history?

WPMCP Pro adds page-builder depth (Elementor, Bricks, Divi), more integrations, custom widget and block building and unlimited undo history (this plugin keeps your last 20 undo points). Pro comes from the checkout on the pricing page, not from GitHub releases.

**[See WPMCP Pro plans](https://wpmcp-pro.com/pricing?coupon=WPMCPGIT&utm_source=github&utm_medium=referral&utm_content=woocommerce_readme)** (code `WPMCPGIT` takes 10% off) | [Full plugin repo: wpmcp/wordpress-mcp](https://github.com/wpmcp/wordpress-mcp)

## Privacy

The plugin collects nothing about you and sends nothing to the author. Every external host it can reach, and when, is listed under "External services" in [readme.txt](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/readme.txt).

## About this repo

This repo holds the released plugin source, exactly as it ships in the release zip. Development happens in [wpmcp/wordpress-mcp](https://github.com/wpmcp/wordpress-mcp); please open issues there. The release zip is the recommended download: GitHub's "Download ZIP" button also produces an installable plugin, but its folder is named after the branch.

## License

GPL-2.0-or-later. See [LICENSE](https://github.com/wpmcp/wordpress-mcp-for-woocommerce/blob/main/LICENSE).
