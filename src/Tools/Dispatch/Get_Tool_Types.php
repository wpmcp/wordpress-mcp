<?php

declare(strict_types=1);

namespace WPMCP\Tools\Dispatch;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Tool_Search;
use WPMCP\MCP\Tool_Types;
use WPMCP\Plugin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * wpmcp/get-tool-types (wordpress-mcp#1721, part of #1136): TypeScript
 * declarations (`.d.ts` text, Tool_Types) for a list of tool names or for
 * the tools a search finds, so a client that lets the model write code
 * against typed tools can fetch the types it needs.
 *
 * Read-only and static product surface like list-tools and get-tool-schema:
 * it reads registered contracts only, never site data, and grants nothing.
 * It lists the registered surface; a name that is not registered comes
 * back under unknown. A search ranks its hits like list-tools
 * (Tool_Search) and declares the first `limit`.
 *
 * Registered on the full surface only: the compact surface stays the five
 * core tools (Tool_Exposure::COMPACT_CORE), and compact clients reach this
 * tool through call-tool.
 */
final class Get_Tool_Types
{
    /** Search hits declared by default, and at most. */
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT     = 50;

    public static function ability(): Ability
    {
        return new Ability(
            'wpmcp/get-tool-types',
            'free',
            'TypeScript .d.ts for tools (names or search), from input and output schemas. Read-only',
            [
                'type'       => 'object',
                'properties' => [
                    'names'  => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'search' => [ 'type' => 'string' ],
                    'limit'  => [ 'type' => 'integer' ],
                ],
            ],
            [new self(), 'handle'],
            'edit_posts',
            'dispatch',
            'read'
        );
    }

    /**
     * @param array<mixed> $args
     * @return array<string,mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        $names  = $args['names'] ?? null;
        $search = isset($args['search']) && is_string($args['search']) ? trim($args['search']) : '';
        if (null !== $names && (! is_array($names) || ! array_is_list($names))) {
            return new \WP_Error('wpmcp_get_tool_types_invalid', 'names must be a list of tool names, e.g. ["wpmcp/get-page"].');
        }
        if ((null === $names || [] === $names) && '' === $search) {
            return new \WP_Error('wpmcp_get_tool_types_invalid', 'Give names (a list of tool names) or search. Use wpmcp/list-tools to discover names.');
        }

        $registrar = Plugin::instance()->registrar();
        $abilities = [];
        $unknown   = [];
        $truncated = false;

        if (is_array($names) && [] !== $names) {
            foreach (array_unique(array_map(static fn (mixed $n): string => is_scalar($n) ? (string) $n : '', $names)) as $name) {
                $ability = '' === $name ? null : $registrar->get($name);
                if (null === $ability) {
                    $unknown[] = $name;
                    continue;
                }
                $abilities[] = $ability;
            }
            $total = count($abilities);
        } else {
            $limit = max(1, min(self::MAX_LIMIT, is_numeric($args['limit'] ?? null) ? (int) $args['limit'] : self::DEFAULT_LIMIT));
            $hits  = [];
            $all   = $registrar->all();
            usort($all, static fn (Ability $a, Ability $b): int => strcmp($a->name, $b->name));
            foreach ($all as $ability) {
                $ops = Tool_Search::match($ability, $search);
                if (null !== $ops) {
                    $hits[] = [ $ability, Tool_Search::score($ability, $search, $ops) ];
                }
            }
            // Best first; usort is stable, so ties stay in name order.
            usort($hits, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
            $total     = count($hits);
            $truncated = $total > $limit;
            $abilities = array_map(static fn (array $hit): Ability => $hit[0], array_slice($hits, 0, $limit));
        }

        $out = [
            'total'        => $total,
            'tools'        => array_map(static fn (Ability $a): string => $a->name, $abilities),
            'declarations' => Tool_Types::for_abilities($abilities),
        ];
        if ($truncated) {
            $out['truncated'] = true;
        }
        if ([] !== $unknown) {
            $out['unknown'] = $unknown;
        }

        return $out;
    }
}
