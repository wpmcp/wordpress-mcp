<?php

namespace WPMCP\Tests\Free\Admin;

use WPMCP\Admin\Pro_Banner;
use WPMCP\Admin\Pro_Pricing;
use WPMCP\Admin\Promotions;
use WPMCP\Admin\Upgrade_Page;
use WPMCP\Freemius\Bootstrap;
use WPMCP\MCP\Pro_Refusal;
use WPMCP\Pro\Gate;

/**
 * WPMCP > Upgrade: Pro plans and prices loaded from Freemius, cached, with a
 * fallback link; managers on free installs only; the December offers on
 * their window; checkout links with plan, sites, cycle and coupon preset.
 */
class UpgradePageTest extends \WP_UnitTestCase
{
    /** 2026-12-15 12:00:00 UTC, inside both December offers. */
    private const IN_DECEMBER = 1797336000;

    private int $admin_id;

    private int $fetches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin_id = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin_id);
        Gate::set_pro_for_tests(false);
        Bootstrap::set_fs_for_tests(false);
        Upgrade_Page::set_now_for_tests(self::IN_DECEMBER);
        Pro_Pricing::flush();
        self::forget_menu_entry();
        $this->fetches = 0;
        Pro_Pricing::set_fetcher_for_tests(function (): ?array {
            $this->fetches++;
            return self::pricing_body();
        });
    }

    protected function tearDown(): void
    {
        Gate::set_pro_for_tests(null);
        Bootstrap::set_fs_for_tests(null);
        Upgrade_Page::set_now_for_tests(null);
        Pro_Banner::set_now_for_tests(null);
        Pro_Pricing::set_fetcher_for_tests(null);
        Pro_Pricing::flush();
        unset($GLOBALS['_registered_pages']['admin_page_wpmcp-pricing']);
        self::forget_menu_entry();
        remove_all_filters('wpmcp_pro_banner_offer');
        parent::tearDown();
    }

    /** Undoes add_submenu_page() for this page, so no test sees another's entry. */
    private static function forget_menu_entry(): void
    {
        unset($GLOBALS['_parent_pages'][ Upgrade_Page::SLUG ]);
        foreach (array_keys($GLOBALS['_registered_pages'] ?? []) as $hook) {
            if (str_ends_with((string) $hook, '_page_' . Upgrade_Page::SLUG)) {
                unset($GLOBALS['_registered_pages'][ $hook ]);
            }
        }
        if (isset($GLOBALS['submenu']['wpmcp']) && is_array($GLOBALS['submenu']['wpmcp'])) {
            $GLOBALS['submenu']['wpmcp'] = array_values(array_filter(
                $GLOBALS['submenu']['wpmcp'],
                static fn ($item): bool => ! is_array($item) || Upgrade_Page::SLUG !== ($item[2] ?? '')
            ));
        }
    }

    /**
     * The shape of api.freemius.com/v1/plugins/34955/pricing.json (trimmed),
     * with a free plan, a hidden price point and the unlimited tier sent
     * first, as the mapping must cope with all three.
     *
     * @return array<string, mixed>
     */
    private static function pricing_body(float $scale = 1.0): array
    {
        return [
            'plugin' => ['id' => '34955', 'title' => 'WPMCP', 'money_back_period' => 14, 'refund_policy' => 'flexible'],
            'plans'  => [
                ['id' => '57476', 'name' => 'free', 'title' => 'Free', 'is_hidden' => false, 'pricing' => []],
                [
                    'id'                => '57477',
                    'name'              => 'pro',
                    'title'             => 'Pro',
                    'is_hidden'         => false,
                    'is_free_localhost' => true,
                    'pricing'           => [
                        ['id' => '77467', 'licenses' => null, 'annual_price' => 149 * $scale, 'lifetime_price' => 298 * $scale, 'monthly_price' => null, 'currency' => 'usd', 'is_hidden' => false],
                        ['id' => '77437', 'licenses' => 1, 'annual_price' => 49 * $scale, 'lifetime_price' => 98 * $scale, 'monthly_price' => null, 'currency' => 'usd', 'is_hidden' => false],
                        ['id' => '77466', 'licenses' => 100, 'annual_price' => 129 * $scale, 'lifetime_price' => 258 * $scale, 'monthly_price' => null, 'currency' => 'usd', 'is_hidden' => false],
                        ['id' => '77465', 'licenses' => 10, 'annual_price' => 89 * $scale, 'lifetime_price' => 178 * $scale, 'monthly_price' => null, 'currency' => 'usd', 'is_hidden' => false],
                        ['id' => '99999', 'licenses' => 3, 'annual_price' => 70, 'lifetime_price' => 140, 'currency' => 'usd', 'is_hidden' => true],
                    ],
                ],
            ],
        ];
    }

    private function rendered(): string
    {
        ob_start();
        (new Upgrade_Page())->render();
        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $view */
    private static function card(array $view, int $licenses): array
    {
        foreach ($view['plans'][0]['cards'] as $card) {
            if ($licenses === $card['licenses']) {
                return $card;
            }
        }
        self::fail("no card for {$licenses} sites");
    }

    // Data mapping.

    public function test_maps_visible_paid_price_points_sorted_by_sites_with_unlimited_last(): void
    {
        $mapped = Pro_Pricing::map(self::pricing_body());

        $this->assertNotNull($mapped);
        $this->assertCount(1, $mapped['plans'], 'the free plan has nothing to sell');
        $this->assertSame(57477, $mapped['plans'][0]['id']);
        $this->assertSame('Pro', $mapped['plans'][0]['title']);
        $this->assertSame([1, 10, 100, 0], array_column($mapped['plans'][0]['tiers'], 'licenses'), 'sorted, unlimited (0) last, hidden 3-site point dropped');
        $this->assertSame(49.0, $mapped['plans'][0]['tiers'][0]['annual']);
        $this->assertSame(298.0, $mapped['plans'][0]['tiers'][3]['lifetime']);
        $this->assertSame(77467, $mapped['plans'][0]['tiers'][3]['pricing_id']);
        $this->assertSame('usd', $mapped['currency']);
        $this->assertSame(14, $mapped['money_back_days']);
        $this->assertTrue($mapped['free_localhost']);
    }

    public function test_maps_junk_or_unsellable_answers_to_null(): void
    {
        $this->assertNull(Pro_Pricing::map(null));
        $this->assertNull(Pro_Pricing::map('error'));
        $this->assertNull(Pro_Pricing::map(['error' => ['message' => 'Unauthorized']]));
        $this->assertNull(Pro_Pricing::map(['plans' => [['id' => 1, 'pricing' => [['id' => 2, 'licenses' => 1, 'annual_price' => 0, 'lifetime_price' => null]]]]]));
        $this->assertNull(Pro_Pricing::map(['plans' => [['id' => 1, 'is_hidden' => true, 'pricing' => [['id' => 2, 'licenses' => 1, 'annual_price' => 9]]]]]));
    }

    public function test_prices_follow_freemius_not_the_code(): void
    {
        Pro_Pricing::set_fetcher_for_tests(static fn (): array => self::pricing_body(2.0));

        $view = Upgrade_Page::view(Pro_Pricing::get(), self::IN_DECEMBER);

        $this->assertSame(98.0, self::card($view, 1)['cycles']['annual']['list']);
        $this->assertSame(497.0, $view['deal']['price'], 'the deal takes its amount off whatever the lifetime list price is');
        $this->assertSame(596.0, $view['deal']['list_price']);
    }

    // Cache and fallback.

    public function test_a_good_answer_is_cached_for_twelve_hours(): void
    {
        $first  = Pro_Pricing::get();
        $second = Pro_Pricing::get();

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertSame(1, $this->fetches, 'the second read comes from the transient');
        $timeout = (int) get_option('_transient_timeout_' . Pro_Pricing::TRANSIENT);
        if ($timeout > 0) {
            $this->assertEqualsWithDelta(time() + 12 * HOUR_IN_SECONDS, $timeout, 5);
        }
    }

    public function test_a_failure_is_cached_briefly_and_the_page_falls_back_to_the_pricing_page(): void
    {
        Pro_Pricing::set_fetcher_for_tests(function (): ?array {
            $this->fetches++;
            return null;
        });

        $this->assertNull(Pro_Pricing::get());
        $this->assertNull(Pro_Pricing::get());
        $this->assertSame(1, $this->fetches, 'an outage costs one request per FAILURE_TTL');
        $timeout = (int) get_option('_transient_timeout_' . Pro_Pricing::TRANSIENT);
        if ($timeout > 0) {
            $this->assertEqualsWithDelta(time() + 15 * MINUTE_IN_SECONDS, $timeout, 5);
        }

        $html = $this->rendered();
        $this->assertStringContainsString('could not be loaded from Freemius', $html);
        $this->assertStringContainsString('href="https://wpmcp-pro.com/pricing?utm_source=wp-admin&#038;utm_medium=plugin&#038;utm_campaign=yearend2026&#038;utm_content=upgrade-page"', $html);
        $this->assertStringNotContainsString('class="wpmcp-upgrade__cards"', $html, 'no plan cards without data');
        $this->assertStringContainsString('LIFETIME199', $html, 'the running offer still shows its code');
    }

    public function test_flush_makes_the_next_read_ask_again(): void
    {
        Pro_Pricing::get();
        Pro_Pricing::flush();
        Pro_Pricing::get();

        $this->assertSame(2, $this->fetches);
    }

    // Capability gate.

    public function test_the_menu_entry_is_for_managers_on_free_installs(): void
    {
        $page = new Upgrade_Page();

        $page->add_menu();
        $this->assertNotSame('', menu_page_url(Upgrade_Page::SLUG, false), 'an administrator gets the entry');
        $this->assertTrue(Upgrade_Page::available());

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertFalse(Upgrade_Page::available(), 'below the management capability');
        $this->assertSame('', $this->rendered(), 'render self-gates too');

        wp_set_current_user($this->admin_id);
        Gate::set_pro_for_tests(true);
        $this->assertFalse(Upgrade_Page::available(), 'never with a Pro licence');
        $this->assertStringNotContainsString('class="wpmcp-upgrade__cards"', $this->rendered());
    }

    public function test_hides_the_sdk_pricing_submenu_only_where_this_page_stands_in(): void
    {
        $this->assertFalse(Upgrade_Page::filter_sdk_submenu(true, 'pricing'));
        $this->assertTrue(Upgrade_Page::filter_sdk_submenu(true, 'account'), 'other SDK entries are untouched');

        Gate::set_pro_for_tests(true);
        $this->assertTrue(Upgrade_Page::filter_sdk_submenu(true, 'pricing'), 'a licensed site keeps the SDK screen');
    }

    public function test_a_plain_visit_to_the_sdk_pricing_screen_lands_here_and_a_checkout_does_not(): void
    {
        $target = Upgrade_Page::sdk_pricing_redirect(['page' => 'wpmcp-pricing', 'billing_cycle' => 'lifetime']);
        $this->assertNotNull($target);
        $this->assertStringContainsString('page=wpmcp-upgrade', $target);
        $this->assertStringContainsString('utm_source=wp-admin&utm_medium=plugin&utm_campaign=yearend2026&utm_content=freemius-menu', $target);
        $this->assertStringContainsString('billing_cycle=lifetime', $target);

        Upgrade_Page::set_now_for_tests((int) strtotime('2027-01-01T00:00:00Z'));
        $after = (string) Upgrade_Page::sdk_pricing_redirect(['page' => 'wpmcp-pricing']);
        $this->assertStringContainsString('utm_source=plugin&utm_medium=freemius-menu&utm_campaign=upgrade-page', $after, 'after the campaign: the old attribution');
        $this->assertStringNotContainsString('utm_content', $after);
        Upgrade_Page::set_now_for_tests(self::IN_DECEMBER);

        $this->assertNull(Upgrade_Page::sdk_pricing_redirect(['page' => 'wpmcp-pricing', 'checkout' => 'true']), 'the purchase hand-off stays with the SDK');
        $this->assertNull(Upgrade_Page::sdk_pricing_redirect(['page' => 'wpmcp-account']));

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertNull(Upgrade_Page::sdk_pricing_redirect(['page' => 'wpmcp-pricing']));
    }

    public function test_the_plugins_list_link_points_here_with_attribution(): void
    {
        $links = Upgrade_Page::filter_action_links(['deactivate' => '<a>Deactivate</a>']);

        $this->assertArrayHasKey('upgrade', $links);
        $this->assertStringContainsString('page=wpmcp-upgrade', $links['upgrade']);
        $this->assertStringContainsString('utm_source=wp-admin&#038;utm_medium=plugin&#038;utm_campaign=yearend2026&#038;utm_content=plugins-list', $links['upgrade']);

        Upgrade_Page::set_now_for_tests((int) strtotime('2026-12-01T23:59:59Z'));
        $before = Upgrade_Page::filter_action_links([]);
        $this->assertStringContainsString('utm_source=plugin&#038;utm_medium=plugins-list&#038;utm_campaign=upgrade-page', $before['upgrade'], 'before the campaign: the old attribution');
        Upgrade_Page::set_now_for_tests(self::IN_DECEMBER);

        Gate::set_pro_for_tests(true);
        $this->assertArrayNotHasKey('upgrade', Upgrade_Page::filter_action_links([]));
    }

    public function test_the_banner_points_here_once_the_page_is_registered_and_keeps_its_utm(): void
    {
        add_filter('wpmcp_pro_banner_offer', [Upgrade_Page::class, 'filter_banner_offer'], 20);
        set_current_screen('dashboard');
        Pro_Banner::set_now_for_tests((int) strtotime('2027-02-01T00:00:00Z'));

        $this->assertStringStartsWith('https://wpmcp-pro.com/pricing.html', Pro_Banner::offer()['url'], 'no page registered yet: the public page');

        (new Upgrade_Page())->add_menu();
        $url = Pro_Banner::offer()['url'];
        $this->assertStringContainsString('wp-admin/admin.php?page=wpmcp-upgrade', $url);
        $this->assertStringContainsString('utm_medium=admin-banner', $url);
        $this->assertStringContainsString('utm_campaign=pro-banner', $url);
        $this->assertStringContainsString('coupon=', $url);

        Pro_Banner::set_now_for_tests(self::IN_DECEMBER);
        $url = Pro_Banner::current_offer()['url'];
        $this->assertStringContainsString('wp-admin/admin.php?page=wpmcp-upgrade', $url);
        $this->assertStringContainsString('utm_source=wp-admin&utm_medium=plugin&utm_campaign=yearend2026&utm_content=admin-banner', $url);
        $query = [];
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $view = Upgrade_Page::view(Pro_Pricing::get(), self::IN_DECEMBER, array_map('strval', $query));
        $this->assertStringContainsString('utm_source=wp-admin&utm_medium=plugin&utm_campaign=yearend2026&utm_content=admin-banner', $view['pricing_url'], 'the page carries the banner attribution on');

        set_current_screen('front');
        $this->assertStringStartsWith('https://wpmcp-pro.com/pricing.html', Pro_Banner::offer('tool-refusal')['url'], 'outside wp-admin (a tool refusal) the public page stays');
    }

    // December highlight window.

    /** @return array<string, array{0: string, 1: bool}> */
    public static function window_cases(): array
    {
        return [
            'a second before'   => ['2026-12-01T23:59:59Z', false],
            'the first second'  => ['2026-12-02T00:00:00Z', true],
            'mid month'         => ['2026-12-15T12:00:00Z', true],
            'the last second'   => ['2026-12-31T23:59:59Z', true],
            'a second after'    => ['2027-01-01T00:00:00Z', false],
        ];
    }

    /** @dataProvider window_cases */
    public function test_the_december_offers_run_exactly_on_their_window(string $at, bool $running): void
    {
        $now  = (int) strtotime($at);
        $view = Upgrade_Page::view(Pro_Pricing::get(), $now);

        $this->assertSame($running, null !== $view['deal'], "deal at {$at}");
        $this->assertSame($running, null !== $view['sale'], "sale at {$at}");
        $this->assertSame($running, self::card($view, 0)['featured'], "featured card at {$at}");
        $this->assertSame($running, null !== Promotions::lifetime_deal($now));
    }

    public function test_inside_december_the_unlimited_lifetime_card_carries_the_deal_and_the_rest_the_sale(): void
    {
        $view = Upgrade_Page::view(Pro_Pricing::get(), self::IN_DECEMBER);

        $this->assertSame('LIFETIME199', $view['deal']['code']);
        $this->assertSame(199.0, $view['deal']['price']);
        $this->assertSame(298.0, $view['deal']['list_price']);
        $this->assertSame(strtotime('2026-12-31T23:59:59Z'), $view['deal']['ends']);

        $unlimited = self::card($view, 0);
        $this->assertTrue($unlimited['cycles']['lifetime']['deal']);
        $this->assertSame('LIFETIME199', $unlimited['cycles']['lifetime']['code']);
        $this->assertSame('YEAREND20', $unlimited['cycles']['annual']['code'], 'the annual unlimited card is not the deal');

        $one = self::card($view, 1);
        $this->assertSame('YEAREND20', $one['cycles']['annual']['code']);
        $this->assertSame(39.2, $one['cycles']['annual']['price']);
        $this->assertSame(78.4, $one['cycles']['lifetime']['price']);
    }

    public function test_outside_december_cards_carry_list_prices_and_the_banner_coupon(): void
    {
        $view = Upgrade_Page::view(Pro_Pricing::get(), (int) strtotime('2027-02-01T00:00:00Z'), ['coupon' => 'WPMCP20<script>']);

        $one = self::card($view, 1);
        $this->assertNull($one['cycles']['annual']['price']);
        $this->assertSame('WPMCP20script', $one['cycles']['annual']['code'], 'the request coupon is cleaned to [A-Za-z0-9_-]');
        $this->assertNull($view['deal']);
        $this->assertNull($view['sale']);
    }

    /**
     * One campaign, one switch: the banner's offer, the Pro-only tool
     * refusal and the upgrade page read Promotions, so at every edge of the
     * window they agree on whether the lifetime deal runs, its code and its
     * price.
     */
    public function test_banner_refusal_and_upgrade_page_switch_at_the_same_instant(): void
    {
        $pricing = Pro_Pricing::get();
        foreach (self::window_cases() as $label => [$at, $running]) {
            $now = (int) strtotime($at);
            Pro_Banner::set_now_for_tests($now);
            Upgrade_Page::set_now_for_tests($now);

            $banner  = Pro_Banner::current_offer();
            $refusal = Pro_Refusal::upgrade_sentence();
            $page    = Upgrade_Page::view($pricing, $now);
            $code    = Promotions::LIFETIME_DEAL['code'];

            $this->assertSame($running, 'lifetime' === $banner['kind'], "banner, {$label}");
            $this->assertSame($running, str_contains($refusal, $code), "refusal, {$label}");
            $this->assertSame($running, null !== $page['deal'], "upgrade page, {$label}");
            if (! $running || null === $page['deal']) {
                $this->assertSame(Pro_Banner::COUPON, $banner['coupon'], "banner falls back to the evergreen code, {$label}");
                continue;
            }
            $this->assertSame($code, $banner['coupon']);
            $this->assertSame($code, $page['deal']['code']);
            $this->assertSame($banner['ends'], $page['deal']['ends'], 'one last second');
            $this->assertSame((float) $banner['price'], $page['deal']['price'], 'the quoted price is what the page computes from the Freemius list price');
            $this->assertStringContainsString('$' . $banner['price'] . ' once', $refusal);
        }
    }

    // Checkout links.

    public function test_without_the_sdk_screen_a_card_opens_the_hosted_checkout_with_everything_preset(): void
    {
        $view     = Upgrade_Page::view(Pro_Pricing::get(), self::IN_DECEMBER, ['utm_content' => 'admin-banner']);
        $checkout = self::card($view, 0)['cycles']['lifetime']['checkout'];

        $this->assertTrue($checkout['external']);
        $this->assertStringStartsWith('https://checkout.freemius.com/plugin/34955/plan/57477/?', $checkout['url']);
        $query = [];
        parse_str((string) wp_parse_url($checkout['url'], PHP_URL_QUERY), $query);
        $this->assertSame('unlimited', $query['licenses']);
        $this->assertSame('lifetime', $query['billing_cycle']);
        $this->assertSame('LIFETIME199WP', $query['coupon'], 'the in-dashboard alias of the lifetime deal');
        $this->assertSame('LIFETIME199', self::card($view, 0)['cycles']['lifetime']['code'], 'the page shows the public code');
        $this->assertSame('wp-admin', $query['utm_source']);
        $this->assertSame('plugin', $query['utm_medium']);
        $this->assertSame('yearend2026', $query['utm_campaign']);
        $this->assertSame('admin-banner', $query['utm_content']);

        $annual = [];
        parse_str((string) wp_parse_url(self::card($view, 1)['cycles']['annual']['checkout']['url'], PHP_URL_QUERY), $annual);
        $this->assertSame('YEAREND20WP', $annual['coupon'], 'the in-dashboard alias of the sale');
        $this->assertSame('YEAREND20', self::card($view, 1)['cycles']['annual']['code'], 'the page shows the public sale code');
    }

    public function test_outside_december_a_card_keeps_the_old_attribution_and_an_evergreen_coupon_as_is(): void
    {
        $view  = Upgrade_Page::view(Pro_Pricing::get(), (int) strtotime('2027-02-01T00:00:00Z'), ['coupon' => 'WPMCP20']);
        $query = [];
        parse_str((string) wp_parse_url(self::card($view, 1)['cycles']['annual']['checkout']['url'], PHP_URL_QUERY), $query);

        $this->assertSame('WPMCP20', $query['coupon'], 'a code with no alias passes through');
        $this->assertSame('plugin', $query['utm_source']);
        $this->assertSame('upgrade-page', $query['utm_medium']);
        $this->assertSame('upgrade-page', $query['utm_campaign']);
        $this->assertArrayNotHasKey('utm_content', $query);
    }

    public function test_checkout_code_maps_only_the_campaign_codes_to_their_aliases(): void
    {
        $this->assertSame('YEAREND20WP', Promotions::checkout_code('YEAREND20'));
        $this->assertSame('YEAREND20WP', Promotions::checkout_code('yearend20'));
        $this->assertSame('LIFETIME199WP', Promotions::checkout_code('LIFETIME199'));
        $this->assertSame('WPMCP20', Promotions::checkout_code('WPMCP20'));
        $this->assertSame('', Promotions::checkout_code(''));
    }

    /** @dataProvider window_cases */
    public function test_utm_switches_exactly_on_the_campaign_window(string $at, bool $running): void
    {
        $utm = Promotions::utm((int) strtotime($at), 'admin-banner', 'pro-banner');

        $this->assertSame(
            $running
                ? ['utm_source' => 'wp-admin', 'utm_medium' => 'plugin', 'utm_campaign' => 'yearend2026', 'utm_content' => 'admin-banner']
                : ['utm_source' => 'plugin', 'utm_medium' => 'admin-banner', 'utm_campaign' => 'pro-banner'],
            $utm,
            "utm at {$at}"
        );
    }

    public function test_with_the_sdk_screen_registered_a_card_goes_through_the_sdk_checkout(): void
    {
        $fs = new class () {
            /** @var list<array{0: string, 1: bool, 2: array<string, string>}> */
            public array $calls = [];

            /** @param array<string, string> $extra */
            public function checkout_url(string $cycle, bool $trial, array $extra): string
            {
                $this->calls[] = [$cycle, $trial, $extra];

                return 'https://example.test/wp-admin/admin.php?page=wpmcp-pricing&checkout=true';
            }
        };
        Bootstrap::set_fs_for_tests($fs);
        $GLOBALS['_registered_pages']['admin_page_wpmcp-pricing'] = true;

        $checkout = Upgrade_Page::checkout(57477, 10, 'annual', 'YEAREND20', ['utm_source' => 'wp-admin']);

        $this->assertFalse($checkout['external'], 'same tab: the SDK hands the licence back to this site');
        $this->assertSame([['annual', false, ['plan_id' => '57477', 'licenses' => '10', 'billing_cycle' => 'annual', 'coupon' => 'YEAREND20WP', 'utm_source' => 'wp-admin']]], $fs->calls, 'the SDK checkout carries the in-dashboard alias');
    }

    // Rendering.

    public function test_renders_plans_offers_features_and_notes_escaped_and_clean(): void
    {
        $html = $this->rendered();

        $this->assertStringContainsString('<h1>WPMCP Pro</h1>', $html);
        $this->assertStringContainsString('class="wpmcp-upgrade__cards"', $html);
        $this->assertStringContainsString('$49', $html);
        $this->assertStringContainsString('<del>$298</del>', $html);
        $this->assertStringContainsString('<strong>$199</strong>', $html);
        $this->assertStringContainsString('31 December 2026 at 23:59 UTC', $html);
        $this->assertStringContainsString('What you get with Pro', $html);
        $this->assertStringContainsString('14-day money-back guarantee.', $html);
        $this->assertStringContainsString('localhost', $html);
        $this->assertStringNotContainsString('<script', $html, 'no scripts: the cycle switch is CSS');

        $lower = strtolower($html);
        foreach (['upgrade to unlock', 'unlock this feature', 'pro feature', 'premium feature', 'available in pro', 'only in pro', 'upgrade now', 'go pro', 'buy now', 'upgrade to pro'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $lower, "compliance phrase present: {$phrase}");
        }
        $this->assertStringNotContainsString("\u{2014}", $html, 'em dash'); // dash-guard-ignore: the test looks for the character
        $this->assertStringNotContainsString("\u{2013}", $html, 'en dash'); // dash-guard-ignore: the test looks for the character
    }

    public function test_a_licensed_site_sees_a_short_note_instead_of_plans(): void
    {
        Gate::set_pro_for_tests(true);

        $html = $this->rendered();

        $this->assertStringContainsString('Your Pro licence is active', $html);
        $this->assertSame(0, $this->fetches, 'no request on a licensed site');
    }
}
