<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Safety).

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What a creation's undo takes away (wordpress-mcp#1917). A creation is
 * recorded under a type of its own ('post_create', 'media_import'), while a
 * later edit of what it made is recorded under the object's type ('post').
 * This names the second for the first, so an undo can see the edits of
 * another session it would take away.
 *
 * User creations are not here: they refuse any changed account by
 * themselves (User_Creation_Snapshot), as do build-page's (Page_Build_Undo)
 * and FunnelKit's funnels (FunnelKit_Funnel_Snapshot).
 */
final class Creation_Targets
{
    private const POSTS = [ Post_Creation_Snapshot::OBJECT_TYPE, 'media_import', 'wc_product_create' ];

    /** Creation type => the types later writes to the object are recorded under. */
    private const OTHERS = [
        Comment_Creation_Snapshot::OBJECT_TYPE     => [ 'comment' ],
        Wc_Tax_Rate_Creation_Snapshot::OBJECT_TYPE => [ 'wc_tax_rate' ],
        Wc_Order_Snapshot::CREATE_TYPE             => [ 'wc_order', Wc_Order_Snapshot::TYPE ],
        Wc_Booking_Snapshot::CREATE_TYPE           => [ Wc_Booking_Snapshot::TYPE ],
        Wc_Shipping_Zone_Snapshot::CREATE_TYPE     => [ Wc_Shipping_Zone_Snapshot::TYPE ],
        Wc_User_Membership_Snapshot::CREATE_TYPE   => [ Wc_User_Membership_Snapshot::TYPE ],
        Wc_Webhook_Snapshot::CREATE_TYPE           => [ Wc_Webhook_Snapshot::TYPE ],
    ];

    /**
     * The objects a creation's undo takes away, as [type, id] pairs; empty
     * for a snapshot that is no creation, and for posts already gone or in
     * the trash, whose undo loses nothing.
     *
     * @param array<array-key, mixed> $snapshot
     * @return list<array{0: string, 1: int|string}>
     */
    public static function of(array $snapshot): array
    {
        $type = is_string($snapshot['object_type'] ?? null) ? $snapshot['object_type'] : '';
        $id   = is_numeric($snapshot['object_id'] ?? null) ? (int) $snapshot['object_id'] : 0;
        if ($id <= 0) {
            return [];
        }
        if (in_array($type, self::POSTS, true)) {
            return self::posts($snapshot, $id);
        }
        if (Menu_Creation_Snapshot::OBJECT_TYPE === $type) {
            $menu = get_term($id, 'nav_menu');
            return $menu instanceof \WP_Term ? [ [ 'term', 'nav_menu:' . $menu->slug ] ] : [];
        }

        return array_map(static fn (string $target): array => [ $target, $id ], self::OTHERS[ $type ] ?? []);
    }

    /**
     * The created posts still in place, and the variations of a product,
     * which go to the trash with it whoever added them.
     *
     * @param array<array-key, mixed> $snapshot
     * @return list<array{0: string, 1: int}>
     */
    private static function posts(array $snapshot, int $id): array
    {
        $data    = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $created = is_array($data['created'] ?? null) ? $data['created'] : [];
        $ids     = [ $id ];
        foreach ($created as $post) {
            $post_id = is_array($post) ? $post['post_id'] ?? 0 : 0;
            if (is_numeric($post_id) && (int) $post_id > 0) {
                $ids[] = (int) $post_id;
            }
        }
        $out = [];
        foreach (array_unique($ids) as $post_id) {
            if (in_array(get_post_status($post_id), [ false, 'trash' ], true)) {
                continue;
            }
            $out[] = [ 'post', $post_id ];
            if ('product' !== get_post_type($post_id)) {
                continue;
            }
            $variations = get_posts([ 'post_type' => 'product_variation', 'post_parent' => $post_id, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1 ]);
            foreach ($variations as $variation) {
                $out[]     = [ 'post', $variation ];
                $out[]     = [ Post_Creation_Snapshot::OBJECT_TYPE, $variation ];
            }
        }

        return $out;
    }
}
