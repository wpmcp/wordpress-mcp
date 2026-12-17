<?php

declare(strict_types=1);

namespace WPMCP\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The Pro plans and prices, as Freemius publishes them.
 *
 * The upgrade page never carries a price of its own: it asks Freemius for the
 * product's public pricing (the same pricing.json the licensing SDK's own
 * pricing screen loads), keeps the parts it shows, and caches them for
 * CACHE_TTL. A failed or malformed answer is cached for FAILURE_TTL so an
 * outage costs one slow page load, not one per visit, and the page falls
 * back to a link to the public pricing page.
 *
 * The request is the SDK's plugin-scope call signed with the PUBLIC key
 * only ("FSP" auth: the public key stands in for the secret, which this
 * plugin never has). Unlike the SDK's own client it sends nothing about the
 * site: a fixed user agent instead of one carrying home_url(), no install
 * id, no user. It happens only while a manager has the upgrade page open,
 * never in the background.
 *
 * The cache holds the trimmed answer (its plugin and plans parts), not the
 * mapped result, so every read goes through map() and a cache entry of any
 * shape is validated the same way a live answer is.
 *
 * @phpstan-type Tier array{pricing_id: int, licenses: int, annual: ?float, lifetime: ?float}
 * @phpstan-type Plan array{id: int, title: string, tiers: non-empty-list<Tier>, trial_days: int, trial_card: bool}
 * @phpstan-type Pricing array{plans: non-empty-list<Plan>, currency: string, money_back_days: int, free_localhost: bool}
 */
final class Pro_Pricing
{
    public const TRANSIENT = 'wpmcp_pro_pricing';

    public const CACHE_TTL   = 12 * HOUR_IN_SECONDS;
    public const FAILURE_TTL = 15 * MINUTE_IN_SECONDS;

    private const API = 'https://api.freemius.com';

    private const USER_AGENT = 'WPMCP-Pricing/1.0';

    /**
     * Test seam: replaces the HTTP call. Returns the decoded pricing.json
     * body, or null for a failed request. Guarded by WPMCP_TESTING.
     *
     * @var (callable(): mixed)|null
     */
    private static $fetcher_override = null;

    /** @param (callable(): mixed)|null $fetcher */
    public static function set_fetcher_for_tests(?callable $fetcher): void
    {
        if (! defined('WPMCP_TESTING') || true !== constant('WPMCP_TESTING')) {
            return;
        }
        self::$fetcher_override = $fetcher;
    }

    /**
     * The mapped pricing, from the cache or from Freemius, or null when it
     * is not available (no credentials, request failed, nothing sellable).
     *
     * @return Pricing|null
     */
    public static function get(): ?array
    {
        $cached = get_transient(self::TRANSIENT);
        if (is_array($cached) && array_key_exists('body', $cached)) {
            return self::map($cached['body']);
        }

        $body   = self::fetch();
        $mapped = self::map($body);
        $keep   = null === $mapped || ! is_array($body) ? null : array_intersect_key($body, ['plugin' => true, 'plans' => true]);
        \WPMCP\Transients::set(self::TRANSIENT, ['body' => $keep], null === $mapped ? self::FAILURE_TTL : self::CACHE_TTL);

        return $mapped;
    }

    /** Drops the cached answer, so the next get() asks Freemius again. */
    public static function flush(): void
    {
        delete_transient(self::TRANSIENT);
    }

    /**
     * Keeps what the page shows from a pricing.json body: every visible paid
     * plan with its visible price points, sorted by site count (unlimited
     * last), and its free trial (trial_period days, 0 for none, and whether
     * starting it needs a payment method), plus the refund window and
     * whether localhost sites are free.
     * Anything unexpected is dropped rather than guessed; a body with no
     * sellable plan maps to null.
     *
     * @return Pricing|null
     */
    public static function map(mixed $body): ?array
    {
        if (! is_array($body) || ! isset($body['plans']) || ! is_array($body['plans'])) {
            return null;
        }

        $plans          = [];
        $currency       = '';
        $free_localhost = false;
        foreach ($body['plans'] as $plan) {
            if (! is_array($plan) || true === ($plan['is_hidden'] ?? false) || ! isset($plan['id'], $plan['pricing']) || ! is_numeric($plan['id']) || ! is_array($plan['pricing'])) {
                continue;
            }
            $tiers = [];
            foreach ($plan['pricing'] as $price) {
                $tier = self::tier($price, $currency);
                if (null === $tier) {
                    continue;
                }
                $currency = $tier[1];
                $tiers[]  = $tier[0];
            }
            if ([] === $tiers) {
                continue;
            }
            usort($tiers, static function (array $a, array $b): int {
                $a_key = 0 === $a['licenses'] ? PHP_INT_MAX : $a['licenses'];
                $b_key = 0 === $b['licenses'] ? PHP_INT_MAX : $b['licenses'];

                return $a_key <=> $b_key;
            });
            $title   = isset($plan['title']) && is_string($plan['title']) && '' !== trim($plan['title']) ? sanitize_text_field($plan['title']) : 'Pro';
            $trial   = $plan['trial_period'] ?? null;
            $plans[] = [
                'id'         => (int) $plan['id'],
                'title'      => $title,
                'tiers'      => $tiers,
                'trial_days' => is_numeric($trial) ? max(0, (int) $trial) : 0,
                // "No card" is claimed only on an explicit false.
                'trial_card' => false !== ($plan['is_require_subscription'] ?? true),
            ];
            $free_localhost = $free_localhost || true === ($plan['is_free_localhost'] ?? false);
        }

        if ([] === $plans) {
            return null;
        }

        $plugin = isset($body['plugin']) && is_array($body['plugin']) ? $body['plugin'] : [];
        $days   = $plugin['money_back_period'] ?? 0;

        return [
            'plans'           => $plans,
            'currency'        => '' !== $currency ? $currency : 'usd',
            'money_back_days' => is_numeric($days) ? max(0, (int) $days) : 0,
            'free_localhost'  => $free_localhost,
        ];
    }

    /**
     * One visible price point with at least one price, in the page's one
     * currency (the first one seen; a point in a second currency is left to
     * the public pricing page), with the currency it set.
     *
     * @return array{0: Tier, 1: string}|null
     */
    private static function tier(mixed $price, string $currency): ?array
    {
        if (! is_array($price) || true === ($price['is_hidden'] ?? false) || ! isset($price['id']) || ! is_numeric($price['id'])) {
            return null;
        }
        $annual   = self::amount($price['annual_price'] ?? null);
        $lifetime = self::amount($price['lifetime_price'] ?? null);
        if (null === $annual && null === $lifetime) {
            return null;
        }
        $licenses = $price['licenses'] ?? null;
        if (null !== $licenses && (! is_numeric($licenses) || (int) $licenses < 1)) {
            return null;
        }
        $tier_currency = isset($price['currency']) && is_string($price['currency']) ? strtolower($price['currency']) : 'usd';
        if ('' !== $currency && $tier_currency !== $currency) {
            return null;
        }

        return [
            [
                'pricing_id' => (int) $price['id'],
                'licenses'   => null === $licenses ? 0 : (int) $licenses,
                'annual'     => $annual,
                'lifetime'   => $lifetime,
            ],
            $tier_currency,
        ];
    }

    /** A positive price as a float, or null for none (null, 0, junk). */
    private static function amount(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $value = round((float) $value, 2);

        return $value > 0 ? $value : null;
    }

    /**
     * GET /v1/plugins/{id}/pricing.json, signed with the public key the way
     * the SDK's plugin scope signs it (Freemius_Api_WordPress::GetSignedUrl).
     *
     * @return mixed The decoded body, or null on any failure.
     */
    private static function fetch(): mixed
    {
        if (null !== self::$fetcher_override) {
            return (self::$fetcher_override)();
        }

        if (! \WPMCP\Freemius\Bootstrap::credentials_present()) {
            return null;
        }
        $id  = constant('WPMCP_FS_ID');
        $key = constant('WPMCP_FS_PUBLIC_KEY');
        if (! is_numeric($id) || ! is_string($key)) {
            return null;
        }

        $resource = '/v1/plugins/' . (int) $id . '/pricing.json';
        $date     = gmdate('r');
        $signed   = hash_hmac('sha256', implode("\n", ['GET', '', '', $date, $resource]), $key);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the Freemius request signature is base64url by protocol, not obfuscation.
        $auth = 'FSP ' . (int) $id . ':' . $key . ':' . rtrim(strtr(base64_encode($signed), '+/', '-_'), '=');

        $url = self::API . $resource . '?' . http_build_query(
            [
                'is_enriched'   => 'true',
                'authorization' => $auth,
                'auth_date'     => $date,
            ],
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        $response = wp_safe_remote_get(
            $url,
            [
                'timeout'     => 5,
                'redirection' => 0,
                'user-agent'  => self::USER_AGENT,
                'headers'     => ['Accept' => 'application/json'],
            ]
        );
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return null;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }
}
