// A static file server for the shipped examples: 127.0.0.1 only, GET and
// HEAD only, files under one folder only. Not a general web server.

import http from 'node:http';
import { readFile } from 'node:fs/promises';
import { containedFile } from './files.mjs';

const TYPES = { html: 'text/html; charset=utf-8', css: 'text/css; charset=utf-8', js: 'text/javascript; charset=utf-8', svg: 'image/svg+xml', png: 'image/png', json: 'application/json' };

export async function startFixtureServer(root, port = 0) {
	const state = { root };
	const server = http.createServer(async (request, response) => {
		const deny = (status) => {
			response.writeHead(status, { 'content-type': 'text/plain' });
			response.end(String(status));
		};
		if (!['GET', 'HEAD'].includes(request.method ?? '')) return deny(405);
		let pathname;
		try {
			pathname = decodeURIComponent(new URL(request.url ?? '/', 'http://127.0.0.1').pathname);
		} catch {
			return deny(400);
		}
		const relative = (pathname.endsWith('/') ? pathname + 'index.html' : pathname).replace(/^\/+/, '');
		const file = containedFile(state.root, relative);
		if (null === file) return deny(404);
		const type = TYPES[file.split('.').pop() ?? ''];
		if (undefined === type) return deny(404);
		const body = await readFile(file);
		response.writeHead(200, { 'content-type': type, 'content-length': body.length, 'cache-control': 'no-store' });
		response.end('HEAD' === request.method ? undefined : body);
	});
	await new Promise((resolve, reject) => {
		server.once('error', reject);
		server.listen(port, '127.0.0.1', resolve);
	});
	return {
		origin: `http://127.0.0.1:${server.address().port}`,
		/** Serve another folder from the same origin (the "after" state of a site). */
		setRoot(next) {
			state.root = next;
		},
		close: () => new Promise((resolve) => {
			server.closeAllConnections?.();
			server.close(() => resolve());
		}),
	};
}
