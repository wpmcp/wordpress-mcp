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
 * WooCommerce orders, webhooks, shipping zones, tax rates, bookings, user
 * memberships and subscriptions as comparable parts (wordpress-mcp#1918), for Conflict_State.
 *
 * A part is `<group>` or `<group>:<name>` of the snapshot's data, for each
 * GROUPS entry. A group listed as whole is one part, because its rows only
 * mean something together (an order's items and their meta). A subscription
 * keeps its order half under `order`, which counts as groups of its own. What WooCommerce
 * writes by itself (OWN) is never compared, and an undo leaves it as it is.
 */
final class Store_Parts
{
    public const ORDER_STATUS = 'wc_order';

    public const TAX_RATE = 'wc_tax_rate';

    /** Type => data group => whether the group is one part. */
    private const GROUPS = [
        self::ORDER_STATUS                => [ 'status' => true ],
        Wc_Order_Snapshot::TYPE           => [ 'status' => true, 'props' => false, 'billing' => false, 'shipping' => false, 'items' => true, 'item_meta' => true ],
        Wc_Webhook_Snapshot::TYPE         => [ 'row' => false ],
        Wc_Shipping_Zone_Snapshot::TYPE   => [ 'zone' => false, 'locations' => true, 'methods' => true, 'options' => false, 'marker' => true ],
        self::TAX_RATE                    => [ 'rate' => false, 'postcodes' => true, 'cities' => true ],
        Wc_Subscription_Snapshot::TYPE    => [ 'status' => true, 'props' => false, 'billing' => false, 'shipping' => false, 'items' => true, 'item_meta' => true, 'dates' => false, 'suspension_count' => true, 'meta' => false ],
        Wc_Booking_Snapshot::TYPE         => [ 'status' => true, 'order_id' => true, 'author' => true, 'meta' => false, 'order_status' => true ],
        Wc_User_Membership_Snapshot::TYPE => [ 'post_status' => true, 'plan_id' => true, 'user_id' => true, 'meta' => false ],
    ];

    public const TYPES = [
        Wc_Subscription_Snapshot::TYPE,
        self::ORDER_STATUS, Wc_Order_Snapshot::TYPE, Wc_Webhook_Snapshot::TYPE, Wc_Shipping_Zone_Snapshot::TYPE,
        self::TAX_RATE, Wc_Booking_Snapshot::TYPE, Wc_User_Membership_Snapshot::TYPE,
    ];

    /** Parts WooCommerce or the undo itself keeps. */
    private const OWN = [
        'row:date_created', 'row:date_created_gmt', 'row:date_modified', 'row:date_modified_gmt', 'row:failure_count', 'row:pending_delivery',
        'marker', 'meta:_edit_lock', 'meta:_edit_last',
    ];

    /** Bookkeeping of a webhook's row that goes back only when nobody else changed the row. */
    private const WITH_THE_ROW = [ 'date_created', 'date_created_gmt', 'date_modified', 'date_modified_gmt', 'pending_delivery' ];

    /**
     * What a snapshot holds, or null when it holds no object.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>|null
     */
    public static function of(string $type, array $data): ?array
    {
        $present = [ self::ORDER_STATUS => $data['status'] ?? null, self::TAX_RATE => $data['rate'] ?? null ];
        if (array_key_exists($type, $present) ? null === $present[ $type ] : true !== ($data['exists'] ?? null)) {
            return null;
        }
        $data = self::flat($type, $data);
        $out  = [];
        foreach (self::GROUPS[ $type ] ?? [] as $group => $whole) {
            $value = $data[ $group ] ?? null;
            foreach ($whole || ! is_array($value) ? [ $group => $value ] : self::named($group, $value) as $key => $part) {
                if (! in_array($key, self::OWN, true)) {
                    $out[ $key ] = self::plain($part);
                }
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * Snapshot data that holds, outside $keys, what the object holds now.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $now  Data captured now.
     * @param array<int, string>      $keys
     * @return array<array-key, mixed>
     */
    public static function limited(string $type, array $data, array $now, array $keys): array
    {
        $data = self::flat($type, $data);
        $now  = self::flat($type, $now);
        // An order's items and their meta are put back together.
        if ([] !== array_intersect([ 'items', 'item_meta' ], $keys)) {
            $keys = [ ...$keys, 'items', 'item_meta' ];
        }
        foreach (self::GROUPS[ $type ] ?? [] as $group => $whole) {
            $then    = $data[ $group ] ?? null;
            $current = $now[ $group ] ?? null;
            if ($whole || ! is_array($then) || ! is_array($current)) {
                // The marker of a zone's creation goes back with the zone.
                if (! in_array($group, $keys, true) && 'marker' !== $group && array_key_exists($group, $now)) {
                    $data[ $group ] = $current;
                }
                continue;
            }
            $saved   = $then;
            $touched = false;
            foreach (array_keys($then + $current) as $name) {
                $key = $group . ':' . $name;
                if (in_array($key, $keys, true)) {
                    continue;
                }
                $touched = $touched || (! in_array($key, self::OWN, true) && self::plain($then[ $name ] ?? null) !== self::plain($current[ $name ] ?? null));
                if (array_key_exists($name, $current)) {
                    $then[ $name ] = $current[ $name ];
                } else {
                    unset($then[ $name ]);
                }
            }
            foreach ($touched ? [] : self::WITH_THE_ROW as $name) {
                if (array_key_exists($name, $saved)) {
                    $then[ $name ] = $saved[ $name ];
                }
            }
            $data[ $group ] = $then;
        }
        if (Wc_Subscription_Snapshot::TYPE === $type) {
            $half          = array_flip([ 'exists', ...array_keys(self::GROUPS[ Wc_Order_Snapshot::TYPE ]) ]);
            $data['order'] = array_intersect_key($data, $half);
            $data          = [ 'exists' => true ] + array_diff_key($data, $half);
        }

        return $data;
    }

    /**
     * A subscription's data with its order half beside the rest; any other
     * type's as it is.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function flat(string $type, array $data): array
    {
        if (Wc_Subscription_Snapshot::TYPE === $type && is_array($data['order'] ?? null)) {
            $data += $data['order'];
            unset($data['order']);
        }

        return $data;
    }

    /**
     * The other types under which writes to the same object are recorded: an
     * order's status alone, or the order in full.
     *
     * @return list<string>
     */
    public static function same_object(string $type): array
    {
        return [ self::ORDER_STATUS => [ Wc_Order_Snapshot::TYPE ], Wc_Order_Snapshot::TYPE => [ self::ORDER_STATUS ] ][ $type ] ?? [];
    }

    /** The types whose objects can move each other's status (order_of()). */
    public const LINKED = [ Wc_Subscription_Snapshot::TYPE, self::ORDER_STATUS, Wc_Order_Snapshot::TYPE, Wc_Booking_Snapshot::TYPE, Wc_User_Membership_Snapshot::TYPE ];

    /** The parts a change to a linked order, booking or membership can move. */
    private const LINKED_STATUS = [ 'status', 'order_status', 'post_status', 'suspension_count' ];

    /**
     * The order a snapshot's object is, or belongs to; 0 for none. Changing
     * one of the objects of an order can move the status of the others.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function order_of(array $snapshot): int
    {
        $type  = $snapshot['object_type'] ?? '';
        $data  = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $meta  = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $order = match ($type) {
            self::ORDER_STATUS, Wc_Order_Snapshot::TYPE => $snapshot['object_id'] ?? 0,
            Wc_Booking_Snapshot::TYPE                   => $data['order_id'] ?? 0,
            Wc_Subscription_Snapshot::TYPE              => self::parent_order($snapshot['object_id'] ?? 0),
            Wc_User_Membership_Snapshot::TYPE           => $meta['_order_id'] ?? 0,
            default                                     => 0,
        };
        $order = is_array($order) ? reset($order) : $order;

        return is_numeric($order) ? (int) $order : 0;
    }

    /**
     * Whether a linked object's change can have moved these parts: a status,
     * and with it a subscription's schedule.
     *
     * @param array<int, string> $changed
     */
    public static function moved_by_link(array $changed): bool
    {
        foreach ($changed as $key) {
            if (! in_array($key, self::LINKED_STATUS, true) && ! str_starts_with($key, 'dates:')) {
                return false;
            }
        }

        return true;
    }

    private static function parent_order(mixed $id): int
    {
        $subscription = is_numeric($id) ? Wc_Subscription_Snapshot::subscription((int) $id) : null;

        // @phpstan-ignore class.notFound (WooCommerce is not in the analysis stubs.)
        $parent = null === $subscription ? 0 : $subscription->get_parent_id();

        return is_numeric($parent) ? (int) $parent : 0;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, mixed>
     */
    private static function named(string $group, array $values): array
    {
        $out = [];
        foreach ($values as $name => $value) {
            $out[ $group . ':' . $name ] = $value;
        }
        return $out;
    }

    /**
     * A stored value the way every read of it compares: numbers as text, an
     * amount without the zeros one storage adds ("12.50" is "12.50000000"),
     * and a zone's locations without their row ids, which each save renews.
     */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            unset($value['location_id']);
            return array_map([ self::class, 'plain' ], $value);
        }
        if (! is_scalar($value)) {
            return $value;
        }
        $text = (string) $value;
        return 1 === preg_match('/^-?\d+\.\d+$/', $text) ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
