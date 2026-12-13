<?php

namespace WPMCP\Connect;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Builds the downloadable Claude Desktop bundle (.mcpb) for issue #76: a
 * zip containing a manifest plus an embedded Node stdio-to-HTTP proxy that
 * bridges Claude Desktop's stdio transport to this site's MCP endpoint.
 *
 * Self-contained: the proxy uses Node builtins only (fetch, stdin/stdout)
 * and runs on the runtime Claude Desktop bundles with mcpb extensions, so
 * connecting needs no PATH lookup, npx, or package install.
 *
 * Secret-free by construction: build() takes only the endpoint URL - there
 * is no code path that could place a credential in the archive. The
 * username and Application Password are declared as required user_config
 * fields (the password marked sensitive, so the client stores it in the OS
 * keychain) and reach the proxy as environment variables at launch time.
 */
class Bundle_Builder
{
    /**
     * @param string      $endpoint The site's MCP endpoint URL to bake in.
     * @param string|null $target   Optional output path; defaults to a random
     *                              name in the temp dir.
     * @return string Path to the written .mcpb file.
     */
    public function build(string $endpoint, ?string $target = null): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to build the desktop bundle.');
        }

        $target ??= get_temp_dir() . 'wpmcp-bundle-' . wp_generate_password(12, false) . '.mcpb';

        $zip = new \ZipArchive();
        if (true !== $zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException('Could not open the bundle archive for writing.');
        }

        $zip->addFromString(
            'manifest.json',
            (string) wp_json_encode($this->manifest($endpoint), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
        $zip->addFromString('server/index.js', $this->proxy_source());
        $zip->close();

        return $target;
    }

    /** The mcpb (desktop extension) manifest. */
    public function manifest(string $endpoint): array
    {
        return [
            'manifest_version' => '0.2',
            'name'             => 'wpmcp',
            'display_name'     => 'WPMCP',
            'version'          => defined('WPMCP_VERSION') ? WPMCP_VERSION : '0.0.0',
            'description'      => 'Connect Claude Desktop to the wpmcp server at ' . $endpoint,
            'author'           => ['name' => 'wpmcp'],
            'server'           => [
                'type'        => 'node',
                'entry_point' => 'server/index.js',
                'mcp_config'  => [
                    'command' => 'node',
                    'args'    => ['${__dirname}/server/index.js'],
                    'env'     => [
                        'WPMCP_ENDPOINT'     => $endpoint,
                        'WPMCP_USERNAME'     => '${user_config.username}',
                        'WPMCP_APP_PASSWORD' => '${user_config.app_password}',
                    ],
                ],
            ],
            'user_config'      => [
                'username'     => [
                    'type'        => 'string',
                    'title'       => 'WordPress username',
                    'description' => 'The user the agent connects as. Its role and the wpmcp governance settings bound what the agent can do.',
                    'required'    => true,
                ],
                'app_password' => [
                    'type'        => 'string',
                    'title'       => 'Application password',
                    'description' => 'Generated on the wpmcp Connection screen in wp-admin. Stored in your OS keychain by Claude Desktop; never contained in this bundle.',
                    'sensitive'   => true,
                    'required'    => true,
                ],
            ],
        ];
    }

    /**
     * The embedded stdio-to-HTTP proxy. Node builtins only: reads
     * line-delimited JSON-RPC from stdin, POSTs each message to the wpmcp
     * endpoint with Basic auth from the environment, and writes responses
     * back to stdout. Notifications (no id) get forwarded but produce no
     * stdout line. SSE-formatted responses are unwrapped to their JSON data.
     *
     * Issue #1470: it keeps the Mcp-Session-Id the server returns on
     * initialize and sends it on every later request (the MCP adapter
     * rejects requests without it); messages are forwarded one at a time so
     * nothing races ahead of the session; when a /wp-json address answers
     * with a web page (plain permalinks) it retries once at the site's
     * ?rest_route= address and keeps using it; and its errors say what to
     * fix (credentials, address, a page instead of the server).
     */
    public function proxy_source(): string
    {
        return <<<'JS'
#!/usr/bin/env node
// wpmcp stdio-to-HTTP proxy. Self-contained: Node builtins only, no deps.
'use strict';

let endpoint = process.env.WPMCP_ENDPOINT || '';
const auth = 'Basic ' + Buffer.from(
  (process.env.WPMCP_USERNAME || '') + ':' + (process.env.WPMCP_APP_PASSWORD || '')
).toString('base64');
let sessionId = null;
let queue = Promise.resolve();

let buffer = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => {
  buffer += chunk;
  let newline;
  while ((newline = buffer.indexOf('\n')) !== -1) {
    const line = buffer.slice(0, newline).trim();
    buffer = buffer.slice(newline + 1);
    if (line) {
      // One at a time: initialize must finish (and hand back the session)
      // before the next message goes out.
      queue = queue.then(() => forward(line));
    }
  }
});
// No process.exit(): it can cut off a large answer still being written to
// a pipe. Node exits on its own once the queue is done and stdout drained.
process.stdin.on('end', () => queue.then(() => { process.exitCode = 0; }));

// The same REST route at the address WordPress always answers, whatever
// the permalink setting: https://site/sub/wp-json/a/b -> https://site/sub/?rest_route=/a/b
function restRouteAddress(url) {
  const at = url.indexOf('/wp-json/');
  if (at === -1) {
    return null;
  }
  return url.slice(0, at) + '/?rest_route=/' + url.slice(at + '/wp-json/'.length);
}

async function post(url, message) {
  const headers = {
    'Content-Type': 'application/json',
    'Accept': 'application/json, text/event-stream',
    'Authorization': auth,
  };
  if (sessionId && message.method !== 'initialize') {
    headers['Mcp-Session-Id'] = sessionId;
  }
  const response = await fetch(url, { method: 'POST', headers: headers, body: JSON.stringify(message) });
  const text = await response.text();
  return { response: response, text: text, type: response.headers.get('content-type') || '' };
}

function looksLikePage(result) {
  return result.type.indexOf('text/html') !== -1 || /^\s*<(!doctype|html)/i.test(result.text);
}

async function forward(line) {
  let message;
  try {
    message = JSON.parse(line);
  } catch (err) {
    return; // Not JSON-RPC; nothing to forward.
  }
  const isNotification = message.id === undefined;
  try {
    let result = await post(endpoint, message);
    if (looksLikePage(result)) {
      const fallback = restRouteAddress(endpoint);
      if (fallback) {
        const retry = await post(fallback, message);
        if (!looksLikePage(retry)) {
          endpoint = fallback;
          result = retry;
        }
      }
    }
    const session = result.response.headers.get('mcp-session-id');
    if (session) {
      sessionId = session;
    }
    if (isNotification) {
      return;
    }
    const reply = extractJson(result.text, result.type);
    // Only a JSON-RPC message goes back to the client; a WordPress REST
    // error body ({"code":"rest_forbidden",...}) becomes a readable error.
    if (reply !== null && reply.jsonrpc === '2.0') {
      process.stdout.write(JSON.stringify(reply) + '\n');
      return;
    }
    writeError(message.id, -32000, explain(result));
  } catch (err) {
    if (!isNotification) {
      writeError(message.id, -32001, 'Could not reach ' + endpoint + ': ' + String(err && err.message ? err.message : err));
    }
  }
}

function explain(result) {
  const status = result.response.status;
  if (status === 401 || status === 403) {
    return 'WordPress refused the username or application password (HTTP ' + status + '). Check both in this extension\'s settings; create a new application password on WPMCP > Connection if needed.';
  }
  if (status === 404) {
    return 'No WPMCP server at ' + endpoint + ' (HTTP 404). Check that WPMCP is active and download this file again from WPMCP > Connection.';
  }
  if (looksLikePage(result)) {
    return 'The address ' + endpoint + ' returned a web page instead of the WPMCP server. Download this file again from WPMCP > Connection, or check Settings > Permalinks.';
  }
  return 'Unexpected answer from ' + endpoint + ' (HTTP ' + status + ').';
}

function extractJson(text, contentType) {
  if (contentType.indexOf('text/event-stream') !== -1) {
    for (const line of text.split('\n')) {
      if (line.startsWith('data:')) {
        try {
          return JSON.parse(line.slice(5));
        } catch (err) {
          // Keep scanning subsequent data: lines.
        }
      }
    }
    return null;
  }
  try {
    return JSON.parse(text);
  } catch (err) {
    return null;
  }
}

function writeError(id, code, messageText) {
  process.stdout.write(JSON.stringify({
    jsonrpc: '2.0',
    id: id,
    error: { code: code, message: messageText },
  }) + '\n');
}
JS;
    }
}
