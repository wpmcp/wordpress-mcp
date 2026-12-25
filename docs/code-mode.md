# Code mode: typed tools for clients that run model-written code

Some MCP clients let the model write a short program against the server's tools instead of calling them one at a time: Anthropic's programmatic tool calling, Cloudflare's Code Mode SDK and Goose's code mode are examples. The client turns each tool into a typed function, the model writes code that calls those functions, and the client runs the code in its own sandbox. Intermediate results stay in the sandbox, so only what the program returns reaches the model.

That works best when the server publishes precise types. WPMCP gives a client three things for it:

- **Input schemas** for every tool, as registered (`tools/list`, or `wpmcp/get-tool-schema` for one tool).
- **Detailed output schemas** for the most used read tools (`outputSchema` in `tools/list`). The rest declare a plain object.
- **`wpmcp/get-tool-types`**: TypeScript declarations (`.d.ts` text) for a list of tools or for the tools a search finds, generated from the input and output schemas, with the descriptions as doc comments.

## get-tool-types

```json
{ "name": "wpmcp/get-tool-types", "arguments": { "names": ["wpmcp/woo-read", "wpmcp/woo-write"] } }
```

Arguments: `names` (a list of tool names), or `search` (a term, ranked like `wpmcp/list-tools`) with an optional `limit` (default 10, max 50). The result:

- `declarations`: the `.d.ts` text. One `Input` and one `Output` interface and one function per tool. Output interfaces stay open (`[key: string]: unknown`), because a result may carry fields its schema does not list. Shapes the generator cannot express become `unknown`, never a narrower type.
- `tools`: the tool names declared, in order; `total`: how many matched; `truncated: true` when a search had more hits than `limit`.
- `unknown`: names in `names` that are not registered on this site (a Pro tool without a license, a tool whose plugin is not active, a typo).

The tool is read-only and on the full tool surface. The compact surface advertises seven tools (`list-tools`, `get-tool-schema`, `call-tool`, `get-connection-info`, `get-site-context`, `search` and `fetch`), so there, call it through `wpmcp/call-tool`. The declarations are checked with `tsc --noEmit` in strict mode in the test suite, for every tool.

## Worked example: refund a customer's newest order (WooCommerce)

The task is benchmark scenario 1: find the 5 most recent orders of the customer with a given email and refund the newest one. Refunds are off by default (`wpmcp_woo_op_enabled`); the site owner turns `refunds.create` on first.

1. The client fetches the types once:

   ```json
   { "name": "wpmcp/get-tool-types", "arguments": { "names": ["wpmcp/woo-read", "wpmcp/woo-write"] } }
   ```

   and gets, among the declarations:

   ```ts
   export interface WooReadInput {
     op: string;
     params?: {
       [key: string]: unknown;
     };
   }
   export interface WooReadOutput {
     [key: string]: unknown;
   }
   /**
    * Run one read op from woo-ops as an in-process wc/v3 request as the current user, gated by op ...
    * Tool: wpmcp/woo-read
    */
   export declare function wooRead(input: WooReadInput): Promise<WooReadOutput>;

   export interface WooWriteInput {
     op?: string;
     params?: {
       [key: string]: unknown;
     };
     batch?: {
       op: string;
       params?: {
         [key: string]: unknown;
       };
     }[];
     confirm?: boolean;
     approval_id?: string;
     session_id?: string;
   }
   export interface WooWriteOutput {
     [key: string]: unknown;
   }
   /**
    * Run one woo-ops write op or a batch of up to 25 as in-process wc/v3 requests as the current user, ...
    * Tool: wpmcp/woo-write
    */
   export declare function wooWrite(input: WooWriteInput): Promise<WooWriteOutput>;
   ```

2. The model writes one program against those functions. The client binds `wooRead` and `wooWrite` to `tools/call` for `wpmcp/woo-read` and `wpmcp/woo-write`:

   ```ts
   const email = "bench.buyer@example.test";

   const customers = await wooRead({ op: "customers.list", params: { email } });
   const customer = (customers.body as { id: number }[])[0];
   if (!customer) throw new Error(`no customer with ${email}`);

   const orders = await wooRead({
     op: "orders.list",
     params: { customer: customer.id, per_page: 5, orderby: "date", order: "desc" },
   });
   const recent = orders.body as { id: number; total: string; date_created: string }[];
   const newest = recent[0];

   const refund = await wooWrite({
     op: "refunds.create",
     params: { order_id: newest.id, amount: newest.total, reason: "Customer request" },
   });
   if ("error" in refund) return { orders: recent.map((o) => o.id), refund_refused: refund.error };

   return { orders: recent.map((o) => o.id), refunded: newest.id, refund_id: (refund.body as { id: number }).id };
   ```

   Every call still runs under the tool's own checks: capability, governance, identity scope, the rate limit and the op's own switch. Running inside a program changes none of them.

3. The refund needs the person's approval, not the model's. `confirm: true` written by the program does not count: a client that supports MCP elicitation asks the person before the call runs; any other client gets `approval_required`, and the person approves the recorded request in wp-admin, after which the same call with its `approval_id` goes through. A program should therefore treat a refusal as a result to return to the model, not as an exception to retry.

4. Only the returned object reaches the model.

Run against the test site (WooCommerce, one customer with 7 orders and 5 orders of other customers), the calls returned:

```text
customers.list  -> 1 customer, id 3, email b***@example.test (masked)
orders.list     -> #17 12.00, #16 24.00, #15 36.00, #14 48.00, #13 60.00 (newest first)
refunds.create  -> without the person: error approval_required, nothing changed
refunds.create  -> person accepted the prompt: status 201, refund id 23, amount 12.00 on order #17, recoverable:false
program returns -> { orders: [17, 16, 15, 14, 13], refunded: 17, refund_id: 23 }
```

## Without a client sandbox

A client without code execution can still cut round trips: `wpmcp/run-plan` runs up to 20 tool calls in one request, each later step reading values from earlier results (`${id.path}`), and returns only the paths asked for. `dry_run: true` runs the read steps and lists the writes with their resolved arguments.

Write steps run with WPMCP Pro. Each one goes through the same path as a direct call: its permission check, rate limit, approval and undo point. A step that needs a person's confirmation (a refund, an order moved to a paid status) is refused inside a plan, with the approval request a client that cannot ask gets, so make that call on its own. Every undo point of one run records under the run's `plan_run` id, so the run is one entry in Agent History and in the history limit, and `wpmcp/rollback-session` with `session_id` set to that id undoes the whole plan, newest first, reporting each operation. A plan that fails part way names the undo points of the steps that completed. A write step cannot name its own `session_id`, and the undo tools cannot be steps.

`wpmcp/call-tool` cuts a long answer when asked: `select` keeps only the named fields, `max_items` keeps that many items of every list, and `max_bytes` (at least 512) shortens lists and texts until the answer, its note included, fits. It keeps one item of every list and the first 64 characters of every text, so an answer with many lists or fields can stay larger than `max_bytes`; name the fields you need in `select` to make it smaller.
