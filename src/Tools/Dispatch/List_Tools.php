<?php

namespace WPMCP\Tools\Dispatch;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Registrar;
use WPMCP\MCP\Tool_Availability;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\MCP\Tool_Search;
use WPMCP\MCP\Tool_Signature;
use WPMCP\Plugin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only: enumerate every ability this wpmcp install currently registers
 * (the same set the full-mode tools/list advertises), so an agent on the
 * compact surface can discover the long tail before dispatching through
 * call-tool.
 *
 * Curated by default (issue #79: "curated schemas served by default with
 * full schemas behind a flag"): each entry carries the name, a clamped
 * summary, and the domain/operation/tier classification. full:true adds the
 * complete description and the MCP annotation hints; per-tool input schemas
 * stay behind get-tool-schema so a listing never reintroduces the token
 * bloat compact mode exists to cut.
 *
 * The listing reflects the REGISTERED surface: abilities disabled by
 * Governance or gated off by tier never registered, so they never appear.
 * It deliberately does not pre-filter by the caller's per-tool permissions -
 * tool names and descriptions are static product surface, not site data,
 * and the real permission decision is made (and audited) when a tool is
 * actually invoked.
 *
 * search (issue #732) keeps only the tools whose name, description or
 * operation names contain the term (Tool_Search); a dispatcher pair matched
 * through its ops lists them as matched_operations.
 *
 * include_schema (issue #1131, default true when search is set) gives each
 * entry its compact call signature (Tool_Signature), so a search hit says
 * how to call the tool without a get-tool-schema round trip. The full
 * schema stays behind get-tool-schema; a listing without search is
 * unchanged unless include_schema:true asks for signatures.
 *
 * A search ranks its hits (Tool_Search::score: exact name, name, operation,
 * description) and shows the first `limit` (default 10; total counts them
 * all, truncated says some were left out). It also finds the tools the
 * availability report names that this site cannot run, and every
 * unavailable hit carries available:false and its reason (issue #1680);
 * an explicit include_unavailable:false leaves those out
 * (wordpress-mcp#1905).
 *
 * Unavailable tools (issue #629): every reply ends with unavailable_summary,
 * one line naming what this site cannot run; include_unavailable:true adds
 * the full Tool_Availability report, grouped by reason (a tier this
 * install lacks as a count per domain, plugin and governance groups by
 * name). The report is the whole site's, not narrowed by domain or
 * search. In compact mode an
 * entry that tools/list leaves out carries hidden_compact: it is still
 * callable through call-tool.
 */
class List_Tools
{
    /** Character clamp for the curated per-tool summary. */
    public const SUMMARY_LENGTH = 160;

    /** Search hits shown by default, and at most (wordpress-mcp#1680). */
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT     = 500;

    /**
     * $registrar defaults to the shared one; a test may inject its own, as
     * List_Tool_Catalog allows.
     */
    public function handle(array $args, ?Registrar $registrar = null): array
    {
        $domain = isset($args['domain']) ? (string) $args['domain'] : '';
        $full   = ! empty($args['full']);
        $search = isset($args['search']) ? trim((string) $args['search']) : '';
        $sigs   = array_key_exists('include_schema', $args) ? true === $args['include_schema'] : '' !== $search;
        $limit  = max(1, min(self::MAX_LIMIT, is_numeric($args['limit'] ?? null) ? (int) $args['limit'] : self::DEFAULT_LIMIT));

        $registrar = $registrar ?? Plugin::instance()->registrar();
        $abilities = $registrar->all();
        $exposure  = new Tool_Exposure();
        // A search also finds the tools this site cannot run that the
        // availability report names, each saying why (wordpress-mcp#1680),
        // unless the caller asked for none (wordpress-mcp#1905).
        $blocks = [];
        if ('' !== $search && false !== ($args['include_unavailable'] ?? null)) {
            foreach (Tool_Availability::named_unregistered($registrar) as $name => [ $ability, $block ]) {
                $abilities[]     = $ability;
                $blocks[ $name ] = $block;
            }
        }
        usort($abilities, static fn(Ability $a, Ability $b) => strcmp($a->name, $b->name));

        $tools  = [];
        $scores = [];
        foreach ($abilities as $ability) {
            if ('' !== $domain && $ability->domain !== $domain) {
                continue;
            }
            $matched_ops = '' === $search ? [] : Tool_Search::match($ability, $search);
            if (null === $matched_ops) {
                continue;
            }

            $entry = [
                'name'      => $ability->name,
                'summary'   => mb_substr($ability->description, 0, self::SUMMARY_LENGTH),
                'domain'    => $ability->domain,
                'operation' => $ability->operation,
                'tier'      => $ability->tier,
            ];

            if ($sigs) {
                $entry['signature'] = Tool_Signature::of($ability->name, $ability->input_schema);
            }
            if ([] !== $matched_ops) {
                $entry['matched_operations'] = $matched_ops;
            }
            if ('' !== $search) {
                $block = $blocks[ $ability->name ] ?? Tool_Availability::for_registered($ability);
                if (false === ($block['available'] ?? true)) {
                    $entry += array_intersect_key($block, array_flip(['available', 'reason', 'plugin']));
                }
            }
            if (Tool_Availability::hidden_compact($ability->name, $exposure)) {
                $entry['hidden_compact'] = true;
            }

            if ($full) {
                $entry['description'] = $ability->description;
                $entry['annotations'] = [
                    'readOnlyHint'    => $ability->read_only_hint,
                    'destructiveHint' => $ability->destructive_hint,
                    'idempotentHint'  => $ability->idempotent_hint,
                ];
            }

            $tools[]  = $entry;
            $scores[] = '' === $search ? 0 : Tool_Search::score($ability, $search, $matched_ops);
        }

        // Ranked best first (stable, so ties stay in name order), then capped.
        $total     = count($tools);
        $truncated = false;
        if ('' !== $search) {
            $order = array_keys($tools);
            usort($order, static fn (int $a, int $b): int => 0 !== ($scores[ $b ] <=> $scores[ $a ]) ? $scores[ $b ] <=> $scores[ $a ] : $a <=> $b);
            $tools     = array_map(static fn (int $i): array => $tools[ $i ], array_slice($order, 0, $limit));
            $truncated = $total > $limit;
        }

        $report = Tool_Availability::report($registrar);
        $out    = [
            'total' => $total,
            'tools' => $tools,
        ] + ($truncated ? ['truncated' => true] : []);
        if (! empty($args['include_unavailable'])) {
            $out['unavailable'] = $report;
        }
        $out['unavailable_summary'] = Tool_Availability::summary($report);

        return $out;
    }
}
