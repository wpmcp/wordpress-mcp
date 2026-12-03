<?php

declare(strict_types=1);

namespace WPMCP\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The dated Pro offers, defined once.
 *
 * Every admin surface that mentions a running offer (the upgrade page today)
 * reads its code and its window from here, so a sale is one edit and every
 * surface switches on and off at the same second. Prices are never kept
 * here: a percent or an amount off is a coupon term, and the page applies it
 * to the list price it loads from Freemius.
 *
 * Source of truth for the terms: the Freemius coupons themselves, mirrored by
 * wpmcp-marketing src/consts.ts (SALE and DECEMBER_OFFER). The owner confirms
 * each coupon exists in Freemius, with the same code, discount and end date,
 * before a release ships it. Dates are UTC instants and both ends are
 * inclusive.
 *
 * The off-directory flavors strip this file with the upgrade page
 * (scripts/flavors/wporg/policy.php).
 */
final class Promotions
{
    /**
     * A percent off the first payment of every Pro plan, annual and
     * lifetime alike (Freemius coupon 123195).
     */
    public const SALE = [
        'code'      => 'YEAREND20',
        'percent'   => 20,
        'starts_at' => '2026-12-02T00:00:00Z',
        'ends_at'   => '2026-12-31T23:59:59Z',
    ];

    /**
     * A fixed amount off one card: the lifetime licence for unlimited sites
     * (Freemius coupon 120232, `amount_off` US dollars off the list price).
     * Where it overlaps SALE it wins on its card, as the bigger discount.
     * `licenses` 0 means unlimited, as Freemius sends null for it.
     */
    public const LIFETIME_DEAL = [
        'code'       => 'LIFETIME199',
        'amount_off' => 99,
        'cycle'      => 'lifetime',
        'licenses'   => 0,
        'starts_at'  => '2026-12-02T00:00:00Z',
        'ends_at'    => '2026-12-31T23:59:59Z',
    ];

    /**
     * SALE with its window as timestamps, while $now is inside it.
     *
     * @return array{code: string, percent: int, starts: int, ends: int}|null
     */
    public static function sale(int $now): ?array
    {
        $window = self::window(self::SALE['starts_at'], self::SALE['ends_at']);
        if (null === $window || $now < $window[0] || $now > $window[1]) {
            return null;
        }

        return [
            'code'    => self::SALE['code'],
            'percent' => self::SALE['percent'],
            'starts'  => $window[0],
            'ends'    => $window[1],
        ];
    }

    /**
     * LIFETIME_DEAL with its window as timestamps, while $now is inside it.
     *
     * @return array{code: string, amount_off: int, cycle: string, licenses: int, starts: int, ends: int}|null
     */
    public static function lifetime_deal(int $now): ?array
    {
        $window = self::window(self::LIFETIME_DEAL['starts_at'], self::LIFETIME_DEAL['ends_at']);
        if (null === $window || $now < $window[0] || $now > $window[1]) {
            return null;
        }

        return [
            'code'       => self::LIFETIME_DEAL['code'],
            'amount_off' => self::LIFETIME_DEAL['amount_off'],
            'cycle'      => self::LIFETIME_DEAL['cycle'],
            'licenses'   => self::LIFETIME_DEAL['licenses'],
            'starts'     => $window[0],
            'ends'       => $window[1],
        ];
    }

    /** @return array{0: int, 1: int}|null The window as UTC timestamps, or null when a date does not parse. */
    private static function window(string $starts_at, string $ends_at): ?array
    {
        $start = strtotime($starts_at);
        $end   = strtotime($ends_at);

        return false === $start || false === $end || $end < $start ? null : [$start, $end];
    }
}
