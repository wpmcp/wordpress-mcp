# Connect ChatGPT

ChatGPT adds a remote MCP server by its URL and signs in with OAuth. It cannot send an application password, so WPMCP's OAuth sign-in has to be on (issue #842).

## 1. Switch OAuth sign-in on

In wp-admin, open **WPMCP, Connection** and pick **ChatGPT**. Step 2 asks for OAuth sign-in: click **Turn on OAuth sign-in**. The same switch, **Allow OAuth sign-in**, is on the Settings tab. Only administrators who can manage WPMCP (the Management access list, #479) see it.

OAuth stays off on a fresh install until someone turns it on. Two developer seams keep working and win over the switch:

```php
// wp-config.php, above "That's all, stop editing!". Decides instead of the switch, true or false.
define('WPMCP_OAUTH_ENABLED', true);
```

```php
// a plugin or mu-plugin. Has the last word.
add_filter('wpmcp_oauth_enabled', '__return_true');
```

While either one is set, the screen hides the switch and says which one fixes the value.

ChatGPT connects from the internet, so the site needs a public HTTPS address. On a local or plain HTTP site, step 2 says so and offers the apps that run on your computer instead (#1149).

Turning the switch off stops new sign-ins and refuses every OAuth token issued earlier on its next request. Turning it back on lets tokens that have not expired work again; to cut one connection off for good, block it in the OAuth list on the Connections tab.

## 2. Add WPMCP to ChatGPT

You do not need to turn on Developer mode first ([OpenAI help](https://help.openai.com/en/articles/12584461-developer-mode-apps-and-full-mcp-connectors-in-chatgpt-beta)). Custom MCP servers work on ChatGPT on the web. Write actions, such as editing a page, need a Business, Enterprise or Edu plan; on Pro, OpenAI documents read and fetch access only, and it does not say what other plans get. In a workspace, an admin may have to allow custom MCP servers. ChatGPT accepts OAuth or no authentication, not an API key or a static header ([OpenAI developer mode guide](https://developers.openai.com/api/docs/guides/developer-mode)), which is why WPMCP uses OAuth here. ChatGPT renames its menus from time to time; if a step does not match, look under Plugins.

1. On chatgpt.com, open Plugins, click the + button and choose "Add custom MCP server".
2. Name it, for example "WPMCP". Enter the server URL, `https://your-site.com/wp-json/mcp/wpmcp-server` (step 3 of the Connection screen shows the exact one, with a Copy button), and choose OAuth as the authentication. Leave any client ID and secret empty: ChatGPT registers itself through dynamic client registration.
3. Tick "I understand and want to continue" and click "Create as a plugin", then sign in to WordPress in the window that opens and approve the access. The consent page offers full, read-only or identity-only access (#454). You manage the plugin later under Settings, then Plugins ([Connectors in ChatGPT](https://help.openai.com/en/articles/11487775-connectors-in-chatgpt)).

Step 4, **Check connection**, then shows when ChatGPT registered, who approved it and when its token was issued. The `get-connection-info` tool returns the same steps under `clients.chatgpt`, with `oauth_enabled` showing the current state, so an agent can walk a user through it.

## Search and fetch for read-only use and deep research

ChatGPT's read and fetch access, and deep research, look for two tools named exactly `search` and `fetch` ([OpenAI MCP docs](https://developers.openai.com/api/docs/mcp)). WPMCP provides both. They are the only WPMCP tools without the `wpmcp-` prefix in their name.

- `search` takes a `query` and returns `results`: up to 10 posts, pages and other public content types, each with an `id`, a `title` and a `url`. It uses WordPress's own search, so it works before the search-content index is built.
- `fetch` takes an `id` from `search` and returns the `id`, `title`, plain `text`, `url` and `metadata` (post type, status, published and modified dates in UTC).

Both are read-only and work on a read-only connection. They return only what the signed-in user can read: other users' private posts and plugin-internal content are left out of `search`, and `fetch` refuses those and password-protected posts the user cannot edit. Compact tool mode advertises them too, as two of its seven tools; a site that does not want them there removes `wpmcp/search` and `wpmcp/fetch` with the `wpmcp_compact_exposed_abilities` filter.

## What ChatGPT does on the wire

ChatGPT follows the MCP authorization flow: it reads the `WWW-Authenticate` header on the endpoint's 401, fetches the protected resource metadata and the authorization server metadata, registers itself, then runs the authorization code flow with PKCE and refreshes its token. Its redirect address, `https://chatgpt.com/connector_platform_oauth_redirect`, passes WPMCP's redirect URI check.

## Sites behind a proxy or CDN

The OAuth issuer and resource are built from `home_url()`. If the public address differs from it, fix the WordPress address settings first; a separate "public site address" setting is not part of this change.

## Not yet verified

The steps above were matched to OpenAI's help pages on 2026-12-06 (#1374); a run through them with a real ChatGPT account is still to be done.

The round trip against the live ChatGPT client (discovery, registration, consent, refresh) and ChatGPT's acceptance of every tool's input schema still need a manual test with screenshots. Record any schema shape ChatGPT rejects here.
