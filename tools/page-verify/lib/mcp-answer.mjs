// A saved get-rendered-html answer, in any of the shapes a client saves it:
//
//   the tool answer itself                       {"final_url": "...", "checks": {...}}
//   an MCP tool result                           {"content": [...], "structuredContent": {...}, "isError": false}
//   the whole JSON-RPC reply                     {"jsonrpc": "2.0", "id": 2, "result": {...}}
//   a result that kept only the text content     {"content": [{"type": "text", "text": "{...}"}]}
//
// An error answer (isError: true, a refused call) is not a result and is
// refused by name, so it cannot be replayed as "no saved result".

import { UsageError, clean, isPlainObject } from './text.mjs';
import { MAX_JSON_BYTES } from './limits.mjs';

function firstText(content) {
	if (!Array.isArray(content)) return null;
	for (const part of content.slice(0, 8)) {
		if (isPlainObject(part) && 'text' === part.type && typeof part.text === 'string') return part.text;
	}
	return null;
}

/**
 * @param {unknown} doc parsed JSON of a saved file
 * @param {string} what the name of the input, for messages
 * @returns the tool answer inside, or the input when it is in none of the known wrappers
 */
export function unwrapAnswer(doc, what) {
	let node = doc;
	if (isPlainObject(node) && isPlainObject(node.error) && !('result' in node) && 'jsonrpc' in node) {
		throw new UsageError(`${what}: this file holds a JSON-RPC error (${clean(String(node.error.message ?? ''), 160) || 'no message'}), not a tool answer`);
	}
	if (isPlainObject(node) && isPlainObject(node.result)) node = node.result;
	if (!isPlainObject(node)) return node;
	const text = firstText(node.content);
	if (true === node.isError) {
		throw new UsageError(`${what}: this file holds an error answer from the tool (${clean(text ?? '', 160) || 'no message'}), not a result. Repeat the call and save the answer that succeeds`);
	}
	if (isPlainObject(node.structuredContent)) return node.structuredContent;
	if (null !== text && Buffer.byteLength(text, 'utf8') <= MAX_JSON_BYTES) {
		try {
			const inner = JSON.parse(text);
			if (isPlainObject(inner)) return inner;
		} catch {
			// Not JSON: fall through, the caller reports what is missing.
		}
	}
	return node;
}
