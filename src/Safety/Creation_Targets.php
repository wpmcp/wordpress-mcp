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
 * themselves (User_Creation_Snapshot), as do FunnelKit's funnels
 * (FunnelKit_Funnel_Snapshot). Page_Build_Undo checks the page build-page
 * made; the menu items it placed and the images imported for it are checked here.
 */
final class Creation_Targets
{
    /** Creation types whose undo removes posts. */
    public const POSTS = [ Post_Creation_Snapshot::OBJECT_TYPE, 'media_import', 'wc_product_create' ];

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

    /** Snapshot data key of what the creation left: "type:id" => its hashed parts. */
    public const LEFT_KEY = 'left';

    /** Snapshot data key of the ledger row each entry of LEFT_KEY was read again after (Own_Changes). */
    public const AS_OF_KEY = 'left_as_of';

    /** @var list<string> Creations of the running tool call, not settled yet. */
    private static array $pending = [];

    /**
     * Snapshot_Store::save(): remember a creation, for settle().
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function noted(string $operation_id, array $snapshot): void
    {
        $type = $snapshot['object_type'] ?? null;
        if (in_array($type, self::POSTS, true) || Page_Build_Undo::TYPE === $type || (is_string($type) && isset(self::OTHERS[ $type ]))) {
            self::$pending[] = $operation_id;
        }
    }

    /**
     * At the end of the outermost tool call (Registrar), once its tools have
     * written everything: record on each creation what it left, so its undo
     * sees a person's edit since. A creation that cannot be read or updated
     * keeps its undo point without that check.
     */
    public static function settle(): void
    {
        $pending       = self::$pending;
        self::$pending = [];
        foreach ($pending as $operation_id) {
            $row      = Snapshot_Store::get_by_operation($operation_id);
            $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
            $data     = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
            $left     = [];
            foreach (self::of($snapshot) as [ $type, $id ]) {
                if (is_int($id) && (in_array($type, [ 'post', 'comment' ], true) || in_array($type, Store_Parts::TYPES, true)) && Store_Parts::ORDER_STATUS !== $type) {
                    $left[ $type . ':' . $id ] = self::left($type, $id, true === ($data['remove_on_rollback'] ?? null));
                }
            }
            if ([] === $left) {
                continue;
            }
            $data[ self::LEFT_KEY ] = $left;
            $snapshot['data']       = $data;
            self::store($row ?? [], $snapshot);
        }
    }

    /**
     * Own_Changes: take what a created post holds now as what WPMCP left,
     * the creating session's operations so far included.
     *
     * @param array<array-key, mixed> $row The creation's ledger row.
     */
    public static function read_again(array $row, int $post_id): void
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        $data     = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $left     = is_array($data[ self::LEFT_KEY ] ?? null) ? $data[ self::LEFT_KEY ] : [];
        $as_of    = is_array($data[ self::AS_OF_KEY ] ?? null) ? $data[ self::AS_OF_KEY ] : [];
        $key      = 'post:' . $post_id;
        if (! isset($left[ $key ]) || false === get_post_status($post_id) || true === Rollback_Conflicts::as_created($row, 'post', $post_id)) {
            return;
        }
        $left[ $key ]            = self::left('post', $post_id, true === ($data['remove_on_rollback'] ?? null));
        $as_of[ $key ]           = Snapshot_Store::newest_id();
        $data[ self::LEFT_KEY ]  = $left;
        $data[ self::AS_OF_KEY ] = $as_of;
        $snapshot['data']        = $data;
        self::store($row, $snapshot);
    }

    /**
     * The ledger row id up to which recorded() already includes later
     * operations; 0 when it was read as the creation ended.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function as_of(array $snapshot, string $type, int|string $id): int
    {
        $data  = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $as_of = is_array($data[ self::AS_OF_KEY ] ?? null) ? $data[ self::AS_OF_KEY ] : [];
        $row   = $as_of[ $type . ':' . $id ] ?? 0;

        return is_int($row) ? $row : 0;
    }

    /**
     * An undo point that cannot be updated keeps what it had.
     *
     * @param array<array-key, mixed> $row
     * @param array<array-key, mixed> $snapshot
     */
    private static function store(array $row, array $snapshot): void
    {
        $text = static fn (string $key): string => is_string($row[ $key ] ?? null) ? $row[ $key ] : '';
        try {
            Snapshot_Store::update_snapshot($text('operation_id'), $snapshot, $text('object_ref'));
        } catch (Mutation_Failed $e) {
            unset($e);
        }
    }

    /**
     * The hashed parts of a new object. Who owns it and when it was dated
     * are not a person's edit of it, and Post_Creation_Snapshot has its own
     * check of the date. Nor is switching an imported spec on or off, which
     * its undo ends by design ($switched).
     *
     * @return array<string, string>
     */
    private static function left(string $type, int $id, bool $switched): array
    {
        $parts = Conflict_State::left_by_creation($type, $id);
        unset($parts['col:post_author'], $parts['col:post_date_gmt']);
        if ('product_variation' === get_post_type($id)) {
            // WooCommerce names a variation after its product and options, on a read.
            unset($parts['col:post_title'], $parts['col:post_excerpt'], $parts['col:post_name']);
        }
        if ($switched) {
            unset($parts['col:post_status'], $parts['col:post_name']);
        }
        return $parts;
    }

    /**
     * The hashes recorded for one object of a creation; empty for one
     * recorded without them, or for an object the creation did not make.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<string, string>
     */
    public static function recorded(array $snapshot, string $type, int|string $id): array
    {
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $left = is_array($data[ self::LEFT_KEY ] ?? null) ? $data[ self::LEFT_KEY ] : [];
        $out  = [];
        foreach (is_array($left[ $type . ':' . $id ] ?? null) ? $left[ $type . ':' . $id ] : [] as $key => $hash) {
            if (is_string($hash)) {
                $out[ (string) $key ] = $hash;
            }
        }
        return $out;
    }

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
        if (Page_Build_Undo::TYPE === $type) {
            $media = array_map(static fn (int $media_id): array => [ 'post', $media_id ], Page_Build_Undo::media_ids($snapshot));
            return array_merge(self::menu_items($snapshot), $media);
        }
        if (Menu_Creation_Snapshot::OBJECT_TYPE === $type) {
            $menu = get_term($id, 'nav_menu');
            return $menu instanceof \WP_Term ? [ [ 'term', 'nav_menu:' . $menu->slug ] ] : [];
        }

        return array_map(static fn (string $target): array => [ $target, $id ], self::OTHERS[ $type ] ?? []);
    }

    /**
     * The menu items a build-page placed, still in place.
     *
     * @param array<array-key, mixed> $snapshot
     * @return list<array{0: string, 1: int}>
     */
    private static function menu_items(array $snapshot): array
    {
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $out  = [];
        foreach (is_array($data['menu_item_ids'] ?? null) ? $data['menu_item_ids'] : [] as $id) {
            if (is_numeric($id) && 'nav_menu_item' === get_post_type((int) $id) && 'trash' !== get_post_status((int) $id)) {
                $out[] = [ 'post', (int) $id ];
            }
        }
        return $out;
    }

    /**
     * The ids of a product's variations, whatever their status and whoever
     * may read them: the undo needs all of them, and lists none.
     *
     * @return list<int>
     */
    public static function variations(int $product_id): array
    {
        return array_values(get_posts([ 'post_type' => 'product_variation', 'post_parent' => $product_id, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1 ]));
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
            foreach (self::variations($post_id) as $variation) {
                $out[]     = [ 'post', $variation ];
                $out[]     = [ Post_Creation_Snapshot::OBJECT_TYPE, $variation ];
            }
        }

        return $out;
    }
}
