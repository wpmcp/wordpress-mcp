<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The meta tables Hidden_Meta_Guard covers, and what to tell a caller who may
 * not read one: posts (wpmcp-pro#1176), WooCommerce orders and order items,
 * terms and comments (wpmcp-pro#1185). User and network meta have their own
 * rules in Database_Guard.
 */
final class Hidden_Meta_Tables
{
    /**
     * Per kind: the table name without prefix, the words for it in a refusal,
     * the is_protected_meta() types that decide, the table and column it
     * belongs to, its own column for that, a name that is not hidden, and the
     * tools to use instead. Orders ask for posts as well, since the same
     * fields sit in postmeta on a site without order tables.
     */
    private const KINDS = [
        'post'       => [
            'table'   => 'postmeta',
            'label'   => 'post meta',
            'types'   => [ 'post' ],
            'of'      => [ 'posts', 'ID', 'post_id' ],
            'example' => 'subtitle',
            'instead' => 'use get-post-meta, which also reads the fields a person opened under Hidden fields; product, SEO and page builder fields have their own read tools.',
        ],
        'order'      => [
            'table'   => 'wc_orders_meta',
            'label'   => 'order meta',
            'types'   => [ 'order', 'post' ],
            'of'      => [ 'wc_orders', 'id', 'order_id' ],
            'example' => 'gift_note',
            'instead' => 'use get-order for one order or list-orders for several.',
        ],
        'order_item' => [
            'table'   => 'woocommerce_order_itemmeta',
            'label'   => 'order item meta',
            'types'   => [ 'order_item' ],
            'of'      => [ 'woocommerce_order_items', 'order_item_id', 'order_item_id' ],
            'example' => 'pa_color',
            'instead' => 'use get-order for the items of an order and get-sales-report for totals and top products.',
        ],
        'term'       => [
            'table'   => 'termmeta',
            'label'   => 'term meta',
            'types'   => [ 'term' ],
            'of'      => [ 'terms', 'term_id', 'term_id' ],
            'example' => 'display_type',
            'instead' => 'use get-term, which returns the fields of one term.',
        ],
        'comment'    => [
            'table'   => 'commentmeta',
            'label'   => 'comment meta',
            'types'   => [ 'comment' ],
            'of'      => [ 'comments', 'comment_ID', 'comment_id' ],
            'example' => 'rating',
            'instead' => 'use get-comment for the comment itself; no tool reads its hidden fields.',
        ],
    ];

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_keys(self::KINDS);
    }

    /** The kind of meta $name holds, or null. Copies such as wp_postmeta_backup count as well. */
    public static function kind_of(string $name): ?string
    {
        foreach (self::KINDS as $kind => $about) {
            if (str_contains(strtolower($name), $about['table'])) {
                return $kind;
            }
        }

        return null;
    }

    public static function is_meta_table(string $name): bool
    {
        return null !== self::kind_of($name);
    }

    /** A meta table of this site or another site of the network, not a copy. */
    public static function is_site_table(string $table): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $names = implode('|', array_column(self::KINDS, 'table'));

        return 1 === preg_match('/^' . preg_quote(strtolower($wpdb->base_prefix), '/') . '(\d+_)?(' . $names . ')$/D', $table);
    }

    /** Whether $table is one the meta belongs to, such as posts: its own columns hold no meta values. */
    public static function is_parent_table(string $table): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        foreach (self::KINDS as $about) {
            if (strtolower($wpdb->prefix . $about['of'][0]) === $table) {
                return true;
            }
        }

        return false;
    }

    /**
     * The is_protected_meta() types that decide for this kind of meta.
     *
     * @return list<string>
     */
    public static function types(string $kind): array
    {
        return self::KINDS[ $kind ]['types'] ?? [ $kind ];
    }

    /**
     * What the meta of these kinds is called, such as "order meta or term meta".
     *
     * @param list<string> $kinds
     */
    public static function label(array $kinds): string
    {
        return implode(' or ', array_column(self::pick($kinds), 'label'));
    }

    /**
     * The tools to use instead, and a lookup that does work.
     *
     * @param list<string> $kinds
     */
    public static function advice(array $kinds): string
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $picked                  = self::pick($kinds);
        $about                   = $picked[0];
        [ $parent, $id, $link ] = $about['of'];

        return sprintf(
            '%1$s query still reads other fields in a plain lookup by name, such as SELECT p.%2$s, m.meta_value FROM %3$s p JOIN %4$s m ON m.%5$s = p.%2$s WHERE m.meta_key = \'%6$s\' (single quotes, not double), and field names, counts and EXISTS (SELECT 1 ...) that leave meta_value out.',
            implode(' ', array_map(static fn (array $one): string => sprintf('For %s, %s', $one['label'], $one['instead']), $picked)),
            $id,
            $wpdb->prefix . $parent,
            $wpdb->prefix . $about['table'],
            $link,
            $about['example']
        );
    }

    /**
     * The entries of $kinds, or the one for posts when there is none.
     *
     * @param list<string> $kinds
     * @return non-empty-list<array{table: string, label: string, types: list<string>, of: array{string, string, string}, example: string, instead: string}>
     */
    private static function pick(array $kinds): array
    {
        $picked = array_values(array_intersect_key(self::KINDS, array_flip($kinds)));

        return [] === $picked ? [ self::KINDS['post'] ] : $picked;
    }
}
