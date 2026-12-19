// A proxy on 127.0.0.1 that refuses everything. The browser is told to use
// it for every address except the approved origins, so a request to any
// other place (a redirect target, a script-made request, a WebSocket) ends
// here and never leaves the machine. What it refused is counted.

import http from 'node:http';
import { clean } from './text.mjs';
import { cleanUrl } from './url-clean.mjs';
import { MAX_DENIED_SAMPLE } from './limits.mjs';

export async function startDenyProxy() {
	const denied = { count: 0, sample: [] };
	const note = (what) => {
		denied.count++;
		if (denied.sample.length < MAX_DENIED_SAMPLE && !denied.sample.includes(what)) denied.sample.push(what);
	};
	const server = http.createServer((request, response) => {
		note(cleanUrl(request.url ?? '') || 'unreadable address');
		response.writeHead(403, { 'content-type': 'text/plain', connection: 'close' });
		response.end('Refused by wpmcp-page-verify: this origin is not approved.');
	});
	server.on('connect', (request, socket) => {
		note('tunnel to ' + clean(request.url ?? '', 120).replace(/[^A-Za-z0-9.:[\]-]/g, '_'));
		socket.on('error', () => {});
		socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
	});
	server.on('clientError', (_error, socket) => socket.destroy());
	await new Promise((resolve, reject) => {
		server.once('error', reject);
		server.listen(0, '127.0.0.1', resolve);
	});
	return {
		url: `http://127.0.0.1:${server.address().port}`,
		/** How many requests were refused since the last take. */
		peek: () => denied.count,
		/** Take what was refused since the last call. */
		take() {
			const out = { count: denied.count, sample: denied.sample };
			denied.count = 0;
			denied.sample = [];
			return out;
		},
		close: () => new Promise((resolve) => {
			server.closeAllConnections?.();
			server.close(() => resolve());
		}),
	};
}
