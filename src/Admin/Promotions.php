<?php

declare(strict_types=1);

namespace WPMCP\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The dated Pro offer, defined once. None is configured.
 *
 * Every surface that can mention an offer (the Pro banner, the Pro-only tool
 * refusal and the upgrade page) reads its codes, its window and its quoted
 * prices from OFFER, so an offer is one edit and every surface switches on
 * and off at the same second. With no offer, each shows list prices only.
 *
 * To run one, set OFFER to an array of the Offer shape below. Create its
 * coupons in Freemius first, with the same code, discount and end date: they
 * are the source of truth. Dates are UTC instants, both ends inclusive.
 *
 * - `sale`: a percent off the first payment of every plan.
 * - `lifetime`: a fixed amount (`list_price` less `price`, whole US dollars)
 *   off one card, which wins over `sale` there. `annual_price` is the yearly
 *   plan for the same sites, which the banner compares it with. `licenses` 0
 *   means unlimited. The banner quotes these prices; the upgrade page takes
 *   the amount off the live list price.
 * - `checkout_code`: a second coupon with the same terms that only
 *   in-dashboard checkouts use. Freemius echoes nothing else back, so it is
 *   how the website's purchase tracker tells a wp-admin purchase from a
 *   website checkout.
 * - `utm_campaign`: on links to wpmcp-pro.com inside the window (utm()).
 *
 * The off-directory flavors strip this file with the upgrade page
 * (scripts/flavors/wporg/policy.php).
 *
 * @phpstan-type Offer array{starts_at: string, ends_at: string, utm_campaign: string, sale: array{code: string, checkout_code: string, percent: int}, lifetime: array{code: string, checkout_code: string, price: int, list_price: int, annual_price: int, cycle: string, licenses: int}}
 */
final class Promotions
{
    /** @var Offer|null The offer, or null for none. */
    private const OFFER = null;

    /** @var Offer|null Test seam: a made-up offer. Guarded by WPMCP_TESTING. */
    private static ?array $offer_for_tests = null;

    /** @param Offer|null $offer */
    public static function set_offer_for_tests(?array $offer): void
    {
        if (! defined('WPMCP_TESTING') || true !== constant('WPMCP_TESTING')) {
            return;
        }
        self::$offer_for_tests = $offer;
    }

    /**
     * The sale with its window as timestamps, while $now is inside it.
     *
     * @return array{code: string, percent: int, starts: int, ends: int}|null
     */
    public static function sale(int $now): ?array
    {
        $running = self::running($now);
        if (null === $running) {
            return null;
        }

        return [
            'code'    => $running['offer']['sale']['code'],
            'percent' => $running['offer']['sale']['percent'],
            'starts'  => $running['starts'],
            'ends'    => $running['ends'],
        ];
    }

    /**
     * The lifetime deal with its window as timestamps, while $now is inside it.
     *
     * @return array{code: string, amount_off: int, price: int, list_price: int, annual_price: int, cycle: string, licenses: int, starts: int, ends: int}|null
     */
    public static function lifetime_deal(int $now): ?array
    {
        $running = self::running($now);
        if (null === $running) {
            return null;
        }
        $deal = $running['offer']['lifetime'];

        return [
            'code'         => $deal['code'],
            'amount_off'   => $deal['list_price'] - $deal['price'],
            'price'        => $deal['price'],
            'list_price'   => $deal['list_price'],
            'annual_price' => $deal['annual_price'],
            'cycle'        => $deal['cycle'],
            'licenses'     => $deal['licenses'],
            'starts'       => $running['starts'],
            'ends'         => $running['ends'],
        ];
    }

    /**
     * The coupon an in-dashboard checkout carries for $code: the offer's
     * `checkout_code` for its own codes, any other code (the banner's
     * filtered one) unchanged.
     */
    public static function checkout_code(string $code): string
    {
        $offer = self::offer();
        if (null === $offer) {
            return $code;
        }
        foreach ([$offer['sale'], $offer['lifetime']] as $coupon) {
            if (0 === strcasecmp($code, $coupon['code'])) {
                return $coupon['checkout_code'];
            }
        }

        return $code;
    }

    /**
     * The utm_* values for a link from wp-admin to wpmcp-pro.com.
     *
     * While an offer runs: source wp-admin, medium plugin, the offer's
     * campaign and the screen as utm_content, so every wp-admin surface
     * reports as one channel with the screen as its detail. Otherwise:
     * source plugin, the screen as the medium, $campaign (the surface's own
     * campaign name).
     *
     * @param string $screen   The surface: admin-banner, tool-refusal, upgrade-page, plugins-list, freemius-menu.
     * @param string $campaign utm_campaign while no offer runs.
     * @return array<string, string>
     */
    public static function utm(int $now, string $screen, string $campaign): array
    {
        $running = self::running($now);
        if (null !== $running) {
            return [
                'utm_source'   => 'wp-admin',
                'utm_medium'   => 'plugin',
                'utm_campaign' => $running['offer']['utm_campaign'],
                'utm_content'  => $screen,
            ];
        }

        return ['utm_source' => 'plugin', 'utm_medium' => $screen, 'utm_campaign' => $campaign];
    }

    /** @return Offer|null */
    private static function offer(): ?array
    {
        return null !== self::$offer_for_tests ? self::$offer_for_tests : self::OFFER;
    }

    /** @return array{offer: Offer, starts: int, ends: int}|null The offer while $now is inside its window; null also when a date does not parse. */
    private static function running(int $now): ?array
    {
        $offer = self::offer();
        if (null === $offer) {
            return null;
        }
        $starts = strtotime($offer['starts_at']);
        $ends   = strtotime($offer['ends_at']);

        return false === $starts || false === $ends || $now < $starts || $now > $ends ? null : ['offer' => $offer, 'starts' => $starts, 'ends' => $ends];
    }
}
