<?php

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The search filter shared by list-tool-catalog and list-tools (issue #732).
 *
 * A term matches a tool when it appears, case-insensitively, in the tool's
 * name, its description, or the name of an operation inside it. The last
 * one is what makes integrations that have no tools of their own findable:
 * Pods and TablePress are ops on plugin-data-read/-write and Redirection is
 * ops on theme-read/-write, so "pods" finds the plugin-data pair through
 * pods-list-fields and friends. Only a dispatcher pair has operations; for
 * every other tool the operation list is empty. Intent words with no
 * literal match (refund, voucher, 301, serp), and bulk, also try their
 * SYNONYMS, and a phrase also matches with hyphens for its spaces, as tool
 * names are written ("rollback session" finds rollback-session,
 * wordpress-mcp#1905).
 */
final class Tool_Search
{
    /**
     * Intent words that miss the tools they mean, and the terms that find
     * those tools (wordpress-mcp#1681): most appear in no tool's name or
     * description; "bulk" does, but not in the batch tools (#1801). A search
     * for a key also matches, and ranks on, each of its terms. Keys are
     * lower case.
     */
    public const SYNONYMS = [
        'refund'           => ['order-status'],
        'refunds'          => ['order-status'],
        'money back'       => ['refund', 'order-status'],
        'reimburse'        => ['refund', 'order-status'],
        'discount'         => ['coupon'],
        'voucher'          => ['coupon'],
        'promo code'       => ['coupon'],
        '301'              => ['redirect'],
        '302'              => ['redirect'],
        'url forwarding'   => ['redirect'],
        'meta description' => ['seo'],
        'serp'             => ['seo'],
        'title tag'        => ['seo'],
        'search engine'    => ['seo'],
        'bulk'             => ['batch'],
    ];

    /**
     * The search term, its hyphenated form and its synonyms, lower case.
     *
     * @return list<string>
     */
    public static function terms(string $search): array
    {
        $needle = strtolower(trim($search));
        return array_values(array_unique(array_merge([$needle, (string) preg_replace('/\s+/', '-', $needle)], self::SYNONYMS[ $needle ] ?? [])));
    }

    /**
     * Null when the ability does not match $search, otherwise the names of
     * its operations that matched (empty when only the name or description
     * did, or when the tool has no operations).
     *
     * @return string[]|null
     */
    public static function match(Ability $ability, string $search): ?array
    {
        if ('' === strtolower(trim($search))) {
            return [];
        }
        $terms = self::terms($search);
        $has   = static function (string $haystack) use ($terms): bool {
            foreach ($terms as $term) {
                if (str_contains(strtolower($haystack), $term)) {
                    return true;
                }
            }
            return false;
        };

        $ops = array_values(array_filter(self::operation_names($ability), $has));

        $hit = [] !== $ops || $has($ability->name) || $has($ability->description);

        return $hit ? $ops : null;
    }

    /**
     * How well a hit matches, for ranking (wordpress-mcp#1680): 4 the name
     * is the term (with or without the wpmcp/ prefix), 3 the name contains
     * it, 2 an operation does, 1 only the description does.
     *
     * @param string[] $matched_ops what match() returned for the hit
     */
    public static function score(Ability $ability, string $search, array $matched_ops): int
    {
        $name = strtolower($ability->name);
        $best = [] !== $matched_ops ? 2 : 1;
        foreach (self::terms($search) as $term) {
            if ($name === $term || $name === 'wpmcp/' . $term) {
                return 4;
            }
            if (str_contains($name, $term)) {
                $best = 3;
            }
        }
        return $best;
    }

    /**
     * The operations a dispatcher half answers, read from the integration
     * that owns its handler; empty for any other tool.
     *
     * @return string[]
     */
    public static function operation_names(Ability $ability): array
    {
        $handler = $ability->handler;
        // Duck-typed on Integration_Dispatcher::operation_names() rather than
        // an instanceof, because the WooCommerce build prunes the
        // Integrations directory while shipping this class.
        if (! is_array($handler) || ! isset($handler[0], $handler[1]) || ! is_object($handler[0]) || ! method_exists($handler[0], 'operation_names')) {
            return [];
        }

        return $handler[0]->operation_names('handle_read' === $handler[1] ? 'read' : 'write');
    }
}
