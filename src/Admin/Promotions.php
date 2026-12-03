<?php

declare(strict_types=1);

namespace WPMCP\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The dated Pro offers, defined once.
 *
 * Every surface that mentions a running offer (the Pro banner, the Pro-only
 * tool refusal and the upgrade page) reads its codes, its window and its
 * quoted prices from here, so a sale is one edit and every surface switches
 * on and off at the same second.
 *
 * Source of truth for the terms: the Freemius coupons themselves, mirrored by
 * wpmcp-marketing src/consts.ts (SALE and DECEMBER_OFFER). The owner confirms
 * each coupon exists in Freemius, with the same code, discount and end date,
 * before a release ships it. Dates are UTC instants and both ends are
 * inclusive. The Pro banner (Pro_Banner::CAMPAIGN) and the Pro-only tool
 * refusal read the same constants, so all three switch on the same second.
 *
 * In-dashboard checkouts (the upgrade page's plan cards, which open
 * Freemius Checkout straight from wp-admin) carry each offer's
 * `checkout_code` instead of its public code: a Freemius coupon with the same
 * terms that only those links use. Freemius echoes nothing else from a
 * checkout back in its webhook, so the code is how the wpmcp-pro.com purchase
 * tracker tells a wp-admin purchase from a website checkout and never joins
 * it to a website visitor's session.
 *
 * Links from wp-admin to wpmcp-pro.com take their utm_* values from utm(), so
 * every surface is attributed the same way during the campaign.
 *
 * The off-directory flavors strip this file with the upgrade page
 * (scripts/flavors/wporg/policy.php).
 */
final class Promotions
{
    /** The December campaign window, both offers: first and last second, UTC. */
    public const STARTS_AT = '2026-12-02T00:00:00Z';
    public const ENDS_AT   = '2026-12-31T23:59:59Z';

    /** utm_campaign on links to wpmcp-pro.com inside the campaign window. */
    public const UTM_CAMPAIGN = 'yearend2026';

    /**
     * A percent off the first payment of every Pro plan, annual and
     * lifetime alike (Freemius coupon 123195). `checkout_code` is the same
     * offer for in-dashboard checkouts (Freemius coupon 123260).
     */
    public const SALE = [
        'code'          => 'YEAREND20',
        'checkout_code' => 'YEAREND20WP',
        'percent'       => 20,
        'starts_at'     => self::STARTS_AT,
        'ends_at'       => self::ENDS_AT,
    ];

    /**
     * A fixed amount off one card: the lifetime licence for unlimited sites
     * (Freemius coupon 120232, `list_price` - `price` US dollars off;
     * `checkout_code` is the same offer for in-dashboard checkouts, Freemius
     * coupon 123261).
     * `annual_price` is the yearly plan for the same sites, which the banner
     * compares it with. Where it overlaps SALE it wins on its card, as the
     * bigger discount. `licenses` 0 means unlimited, as Freemius sends null
     * for it.
     *
     * The banner, which loads nothing from Freemius on every admin screen,
     * quotes these whole-dollar prices; the upgrade page loads the live list
     * price and takes the coupon's amount off it, so it always shows what
     * the checkout will charge.
     */
    public const LIFETIME_DEAL = [
        'code'          => 'LIFETIME199',
        'checkout_code' => 'LIFETIME199WP',
        'price'         => 199,
        'list_price'    => 298,
        'annual_price'  => 149,
        'cycle'         => 'lifetime',
        'licenses'      => 0,
        'starts_at'     => self::STARTS_AT,
        'ends_at'       => self::ENDS_AT,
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
            'amount_off' => self::LIFETIME_DEAL['list_price'] - self::LIFETIME_DEAL['price'],
            'cycle'      => self::LIFETIME_DEAL['cycle'],
            'licenses'   => self::LIFETIME_DEAL['licenses'],
            'starts'     => $window[0],
            'ends'       => $window[1],
        ];
    }

    /**
     * The coupon an in-dashboard checkout carries for $code: the offer's
     * `checkout_code` for SALE and LIFETIME_DEAL, any other code (the
     * banner's evergreen WPMCP20, a filtered one) unchanged.
     */
    public static function checkout_code(string $code): string
    {
        foreach ([self::SALE, self::LIFETIME_DEAL] as $offer) {
            if (0 === strcasecmp($code, $offer['code'])) {
                return $offer['checkout_code'];
            }
        }

        return $code;
    }

    /**
     * The utm_* values for a link from wp-admin to wpmcp-pro.com.
     *
     * Inside the campaign window: source wp-admin, medium plugin, campaign
     * UTM_CAMPAIGN and the screen as utm_content, so every wp-admin surface
     * reports as one channel with the screen as its detail. Outside it, the
     * values these links always carried: source plugin, the screen as the
     * medium, $campaign (the surface's own campaign name).
     *
     * @param string $screen   The surface: admin-banner, tool-refusal, upgrade-page, plugins-list, freemius-menu.
     * @param string $campaign utm_campaign outside the window.
     * @return array<string, string>
     */
    public static function utm(int $now, string $screen, string $campaign): array
    {
        $window = self::window(self::STARTS_AT, self::ENDS_AT);
        if (null !== $window && $now >= $window[0] && $now <= $window[1]) {
            return [
                'utm_source'   => 'wp-admin',
                'utm_medium'   => 'plugin',
                'utm_campaign' => self::UTM_CAMPAIGN,
                'utm_content'  => $screen,
            ];
        }

        return ['utm_source' => 'plugin', 'utm_medium' => $screen, 'utm_campaign' => $campaign];
    }

    /** @return array{0: int, 1: int}|null The window as UTC timestamps, or null when a date does not parse. */
    private static function window(string $starts_at, string $ends_at): ?array
    {
        $start = strtotime($starts_at);
        $end   = strtotime($ends_at);

        return false === $start || false === $end || $end < $start ? null : [$start, $end];
    }
}
