<?php

namespace WPMCP\Tests\Free\Admin;

use WPMCP\Admin\Audit_Log_Page;
use WPMCP\Admin\Guarded_Handler;
use WPMCP\Admin\Pro_Banner;
use WPMCP\MCP\Handshake_Instructions;
use WPMCP\Memory\Memory_Store;
use WPMCP\Plugin;
use WPMCP\Pro\Gate;

/**
 * The in-admin Pro banner (wpmcp-pro internal-docs/docs/superpowers/specs/2026-11-01-pro-upgrade-banner.md).
 *
 * A dismissible notice for manage_options users on free installs, shown on
 * the Dashboard, the Plugins list and the plugin's own screens, that links
 * to the public pricing page with a coupon and UTM parameters. Dismissal
 * hides it for 30 days; the third dismissal is permanent. A Pro licence hides
 * it entirely.
 */
class ProBannerTest extends \WP_UnitTestCase
{
    /** 2027-01-15 UTC: outside the dated offer, so the evergreen banner shows. */
    private const EVERGREEN_NOW = 1_800_000_000;

    private int $admin_id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin_id = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin_id);
        set_current_screen('dashboard');
        Gate::set_pro_for_tests(false);
        // The evergreen tests below must not depend on the real date, which
        // may fall inside the dated offer.
        Pro_Banner::set_now_for_tests(self::EVERGREEN_NOW);
    }

    protected function tearDown(): void
    {
        Gate::set_pro_for_tests(null);
        Pro_Banner::set_now_for_tests(null);
        unset($_GET['_wpnonce'], $_GET['redirect_to']);
        remove_all_filters('wpmcp_pro_banner_offer');
        remove_all_filters('wpmcp_pro_banner_screens');
        remove_all_filters('wpmcp_pro_banner_builder');
        parent::tearDown();
    }

    private function rendered(): string
    {
        ob_start();
        (new Pro_Banner())->render();
        return (string) ob_get_clean();
    }

    /** Runs the dismiss handler as the current user with a valid nonce. */
    private function dismiss_with_nonce(string $redirect_to = ''): ?string
    {
        $_GET['_wpnonce'] = wp_create_nonce(Pro_Banner::NONCE_ACTION);
        if ('' !== $redirect_to) {
            $_GET['redirect_to'] = rawurlencode($redirect_to);
        }
        $captured = null;
        $result   = (new Pro_Banner())->handle_dismiss(static function (string $url) use (&$captured): void {
            $captured = $url;
        });
        $this->assertNull($result, 'a valid dismissal must not return an error');
        return $captured;
    }

    public function test_renders_the_offer_for_an_administrator_on_the_dashboard(): void
    {
        $html = $this->rendered();

        $this->assertStringContainsString('wpmcp-pro-banner', $html);
        $this->assertStringContainsString('https://wpmcp-pro.com/pricing.html', $html);
        $this->assertStringContainsString('coupon=WPMCP20', $html);
        $this->assertStringContainsString('utm_source=plugin', $html);
        $this->assertStringContainsString('utm_medium=admin-banner', $html);
        $this->assertStringContainsString('WPMCP20', $html);
        $this->assertStringContainsString('20%', $html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('action=' . Pro_Banner::DISMISS_ACTION, $html);
        $this->assertStringContainsString('_wpnonce=', $html);
        $this->assertStringContainsString('class="notice', $html, 'it is a standard WordPress admin notice');
    }

    /**
     * rollback-session is a free tool, so the banner must not sell session
     * restore as a Pro feature. What Pro adds is history depth.
     */
    public function test_claims_only_what_pro_adds(): void
    {
        $html = $this->rendered();

        $this->assertStringContainsString('Unlimited snapshot history while your licence is active', $html);
        $this->assertStringNotContainsString('session restore', $html);
    }

    public function test_renders_nothing_with_an_active_pro_licence(): void
    {
        Gate::set_pro_for_tests(true);

        $this->assertSame('', $this->rendered());
    }

    public function test_renders_nothing_below_manage_options(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        $this->assertSame('', $this->rendered());
    }

    public function test_renders_only_on_the_allowed_screens(): void
    {
        $expectations = [
            'dashboard'                   => true,
            'plugins'                     => true,
            'toplevel_page_wpmcp'         => true,
            'wpmcp_page_wpmcp-audit-log'  => true,
            'edit-post'                   => false,
            'options-general'             => false,
            'post'                        => false,
        ];

        foreach ($expectations as $screen => $shown) {
            set_current_screen($screen);
            $this->assertSame(
                $shown,
                '' !== $this->rendered(),
                "screen {$screen}: expected " . ($shown ? 'shown' : 'hidden')
            );
        }
    }

    public function test_the_screen_list_is_filterable(): void
    {
        add_filter('wpmcp_pro_banner_screens', static fn (array $screens): array => ['edit-post']);

        set_current_screen('edit-post');
        $this->assertNotSame('', $this->rendered(), 'a screen added by the filter shows the banner');

        set_current_screen('dashboard');
        $this->assertSame('', $this->rendered(), 'a screen removed by the filter hides it');
    }

    public function test_dismiss_refuses_a_missing_nonce(): void
    {
        $result = (new Pro_Banner())->handle_dismiss(static function (): void {
        });

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('wpmcp_forbidden', $result->get_error_code());
        $this->assertNotSame('', $this->rendered(), 'a refused dismissal changes nothing');
    }

    public function test_dismiss_refuses_a_user_below_manage_options(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $_GET['_wpnonce'] = wp_create_nonce(Pro_Banner::NONCE_ACTION);

        $result = (new Pro_Banner())->handle_dismiss(static function (): void {
        });

        $this->assertInstanceOf(\WP_Error::class, $result);
    }

    public function test_dismiss_hides_the_banner_for_30_days_then_it_returns(): void
    {
        $now = 1_800_000_000;
        Pro_Banner::set_now_for_tests($now);

        $redirect = $this->dismiss_with_nonce('http://example.org/wp-admin/plugins.php');
        $this->assertSame('http://example.org/wp-admin/plugins.php', $redirect);
        $this->assertSame('', $this->rendered(), 'hidden right after dismissal');

        Pro_Banner::set_now_for_tests($now + 29 * DAY_IN_SECONDS);
        $this->assertSame('', $this->rendered(), 'still hidden on day 29');

        Pro_Banner::set_now_for_tests($now + 30 * DAY_IN_SECONDS + 1);
        $this->assertNotSame('', $this->rendered(), 'back after the 30-day snooze');
    }

    public function test_dismissal_is_per_user(): void
    {
        $this->dismiss_with_nonce();
        $this->assertSame('', $this->rendered());

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertNotSame('', $this->rendered(), 'another administrator still sees it');
    }

    public function test_the_third_dismissal_is_permanent(): void
    {
        $now = 1_800_000_000;
        foreach ([0, 1, 2] as $round) {
            Pro_Banner::set_now_for_tests($now + $round * 31 * DAY_IN_SECONDS);
            $this->assertNotSame('', $this->rendered(), "visible before dismissal {$round}");
            $this->dismiss_with_nonce();
        }

        Pro_Banner::set_now_for_tests($now + 10 * YEAR_IN_SECONDS);
        $this->assertSame('', $this->rendered(), 'three dismissals mean never again');
    }

    public function test_dismiss_falls_back_to_the_plugin_screen_without_a_redirect(): void
    {
        $redirect = $this->dismiss_with_nonce();

        $this->assertStringContainsString('admin.php?page=wpmcp', (string) $redirect);
    }

    public function test_the_offer_medium_is_selectable_for_tool_refusals(): void
    {
        $default = Pro_Banner::offer();
        $refusal = Pro_Banner::offer('tool-refusal');

        $this->assertStringContainsString('utm_medium=admin-banner', $default['url']);
        $this->assertStringContainsString('utm_medium=tool-refusal', $refusal['url']);
        $this->assertStringContainsString('coupon=WPMCP20', $refusal['url']);
        $this->assertSame($default['coupon'], $refusal['coupon']);
        $this->assertStringNotContainsString('utm_medium=admin-banner', $refusal['url']);
    }

    public function test_inside_the_campaign_the_surface_moves_to_utm_content(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start());
        $refusal = Pro_Banner::current_offer('tool-refusal')['url'];

        $this->assertStringContainsString('utm_source=wp-admin&utm_medium=plugin&utm_campaign=yearend2026&utm_content=tool-refusal', $refusal);
        $this->assertStringContainsString('utm_content=admin-banner', Pro_Banner::offer()['url']);
        $this->assertStringContainsString('coupon=LIFETIME199', $refusal, 'links to the website keep the public code');
    }

    public function test_the_offer_is_filterable_and_sanitized(): void
    {
        add_filter('wpmcp_pro_banner_offer', static fn (array $offer): array => [
            'coupon'  => '<b>BLACKFRIDAY40</b>',
            'percent' => 40,
            'url'     => 'javascript:alert(1)',
        ]);

        $html = $this->rendered();

        $this->assertStringContainsString('BLACKFRIDAY40', $html);
        $this->assertStringContainsString('40%', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('https://wpmcp-pro.com/pricing.html', $html, 'an unusable URL falls back to the pricing page');
    }

    private function with_builder(string $builder): string
    {
        add_filter('wpmcp_pro_banner_builder', static fn (): string => $builder);
        $html = $this->rendered();
        remove_all_filters('wpmcp_pro_banner_builder');

        return $html;
    }

    public function test_names_elementor_when_elementor_is_detected(): void
    {
        $html = $this->with_builder('elementor');

        $this->assertStringContainsString('Elementor detected: WPMCP Pro adds deep Elementor editing, building sections and templates, and unlimited undo history.', $html);
    }

    public function test_names_bricks_and_drops_the_elementor_pitch_on_a_bricks_site(): void
    {
        $html = $this->with_builder('bricks');

        $this->assertStringContainsString('Bricks detected:', $html);
        $this->assertStringNotContainsString('builds Elementor pages too', $html);
        $this->assertStringNotContainsString('Deep Elementor editing', $html);
    }

    public function test_a_gutenberg_site_keeps_the_general_headline(): void
    {
        $html = $this->with_builder('gutenberg');

        $this->assertStringContainsString('Pro keeps every snapshot, and builds Elementor pages too.', $html);
        $this->assertStringNotContainsString('detected', $html);
    }

    public function test_an_unknown_builder_falls_back_to_the_general_headline(): void
    {
        $html = $this->with_builder('<script>nope</script>');

        $this->assertStringContainsString('Pro keeps every snapshot, and builds Elementor pages too.', $html);
        $this->assertStringNotContainsString('<script>nope', $html);
    }

    public function test_without_the_filter_it_uses_the_site_builder_detection(): void
    {
        $detected = (new Handshake_Instructions())->active_builder();

        $this->assertSame($detected, Pro_Banner::builder());
        if ('elementor' === $detected) {
            $this->assertStringContainsString('Elementor detected:', $this->rendered());
        }
    }

    public function test_every_builder_headline_is_named_and_clean(): void
    {
        $names = [
            'elementor'      => 'Elementor',
            'bricks'         => 'Bricks',
            'divi'           => 'Divi',
            'wpbakery'       => 'WPBakery',
            'beaver-builder' => 'Beaver Builder',
            'breakdance'     => 'Breakdance',
            'oxygen'         => 'Oxygen',
            'oxygen-classic' => 'Oxygen',
            'avada'          => 'Avada',
            'thrive'         => 'Thrive Architect',
            'betheme'        => 'BeTheme',
            'flatsome'       => 'Flatsome',
        ];

        foreach ($names as $builder => $name) {
            $html = $this->with_builder($builder);
            $this->assertStringContainsString($name . ' detected: WPMCP Pro', $html, $builder);
            $this->assertStringContainsString('unlimited undo history', $html, $builder);
            $lower = strtolower($html);
            foreach (['upgrade to unlock', 'unlock this feature', 'pro feature', 'available in pro', 'only in pro', 'upgrade now', 'the only', 'every write'] as $phrase) {
                $this->assertStringNotContainsString($phrase, $lower, "{$builder}: {$phrase}");
            }
            $this->assertStringNotContainsString("\u{2014}", $html, "{$builder}: em dash"); // dash-guard-ignore: the test looks for the character
            $this->assertStringNotContainsString("\u{2013}", $html, "{$builder}: en dash"); // dash-guard-ignore: the test looks for the character
        }
    }

    public function test_a_named_builder_keeps_the_offer_and_dismiss_rules(): void
    {
        add_filter('wpmcp_pro_banner_builder', static fn (): string => 'divi');
        $now = 1_800_000_000;
        Pro_Banner::set_now_for_tests($now);

        $html = $this->rendered();
        $this->assertStringContainsString('coupon=WPMCP20', $html);
        $this->assertStringContainsString('Hide for 30 days', $html);

        $this->dismiss_with_nonce();
        $this->assertSame('', $this->rendered(), 'a dismissal still hides it');
    }

    public function test_copy_avoids_pay_to_unlock_phrases_and_dashes(): void
    {
        $html = strtolower($this->rendered());

        foreach (['upgrade to unlock', 'unlock this feature', 'pro feature', 'premium feature', 'available in pro', 'only in pro', 'upgrade now', 'go pro', 'buy now', 'upgrade to pro'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $html, "compliance phrase present: {$phrase}");
        }
        $this->assertStringNotContainsString("\u{2014}", $html, 'em dash'); // dash-guard-ignore: the test looks for the character
        $this->assertStringNotContainsString("\u{2013}", $html, 'en dash'); // dash-guard-ignore: the test looks for the character
    }

    /**
     * Core derives a submenu's screen id from the SANITIZED MENU TITLE of its
     * parent (wp-admin/includes/plugin.php, add_menu_page writes
     * $admin_page_hooks[$slug] = sanitize_title($menu_title)), and our title
     * carries the pending-proposals badge, so with proposals waiting the
     * Audit Log screen is "wpmcp-N_page_wpmcp-audit-log", not "wpmcp_page_".
     * The id is taken from core here, never typed by hand.
     */
    public function test_shows_on_the_real_submenu_screen_id_while_the_menu_carries_a_badge(): void
    {
        if (! post_type_exists(Memory_Store::POST_TYPE)) {
            $this->markTestSkipped('memory group off in this flavor');
        }
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        self::factory()->post->create(['post_type' => Memory_Store::POST_TYPE, 'post_status' => 'pending']);
        self::factory()->post->create(['post_type' => Memory_Store::POST_TYPE, 'post_status' => 'pending']);
        self::factory()->post->create(['post_type' => Memory_Store::POST_TYPE, 'post_status' => 'pending']);

        $saved = [$GLOBALS['admin_page_hooks'] ?? null, $GLOBALS['menu'] ?? null, $GLOBALS['submenu'] ?? null, $GLOBALS['_registered_pages'] ?? null];
        try {
            Plugin::instance()->register_admin_menu();
            $screen_id = get_plugin_page_hookname(Audit_Log_Page::SLUG, 'wpmcp');

            $this->assertStringStartsWith('wpmcp-3_page_', $screen_id, 'the badge changes the hook prefix; if core stopped doing that, this test needs a new premise');

            set_current_screen($screen_id);
            $this->assertNotSame('', $this->rendered(), 'the banner must follow the screen id core really produces');
        } finally {
            [$GLOBALS['admin_page_hooks'], $GLOBALS['menu'], $GLOBALS['submenu'], $GLOBALS['_registered_pages']] = $saved;
        }
    }

    public function test_the_last_allowed_dismissal_is_labelled_as_permanent(): void
    {
        $now = 1_800_000_000;
        Pro_Banner::set_now_for_tests($now);
        $this->assertStringContainsString('Hide for 30 days', $this->rendered());
        $this->dismiss_with_nonce();

        Pro_Banner::set_now_for_tests($now + 31 * DAY_IN_SECONDS);
        $this->assertStringContainsString('Hide for 30 days', $this->rendered(), 'the second dismissal is still a snooze');
        $this->dismiss_with_nonce();

        Pro_Banner::set_now_for_tests($now + 62 * DAY_IN_SECONDS);
        $html = $this->rendered();
        $this->assertStringContainsString('Do not show this again', $html, 'the third click is permanent and must say so');
        $this->assertStringNotContainsString('Hide for 30 days', $html);
    }

    public function test_dismissing_while_already_hidden_does_not_use_up_the_budget(): void
    {
        $now = 1_800_000_000;
        Pro_Banner::set_now_for_tests($now);
        $this->dismiss_with_nonce();
        Pro_Banner::set_now_for_tests($now + 60);
        $this->dismiss_with_nonce();
        $this->dismiss_with_nonce();

        $state = get_user_meta($this->admin_id, Pro_Banner::META_KEY, true);
        $this->assertSame(1, $state['dismissals'], 'stale tabs clicking Hide must not make the hide permanent');
        $this->assertSame($now, $state['dismissed_at'], 'the snooze clock is not restarted either');
    }

    public function test_a_refused_dismissal_writes_nothing(): void
    {
        $editor = self::factory()->user->create(['role' => 'editor']);
        wp_set_current_user($editor);
        $_GET['_wpnonce'] = wp_create_nonce(Pro_Banner::NONCE_ACTION);

        (new Pro_Banner())->handle_dismiss(static function (): void {
        });

        $this->assertSame('', get_user_meta($editor, Pro_Banner::META_KEY, true));
        $this->assertSame('', get_user_meta($this->admin_id, Pro_Banner::META_KEY, true));
    }

    public function test_the_snooze_ends_one_second_after_30_days(): void
    {
        $now = 1_800_000_000;
        Pro_Banner::set_now_for_tests($now);
        $this->dismiss_with_nonce();

        Pro_Banner::set_now_for_tests($now + 30 * DAY_IN_SECONDS);
        $this->assertSame('', $this->rendered(), 'exactly 30 days: still hidden');

        Pro_Banner::set_now_for_tests($now + 30 * DAY_IN_SECONDS + 1);
        $this->assertNotSame('', $this->rendered());
    }

    public function test_corrupt_meta_counts_as_never_dismissed(): void
    {
        update_user_meta($this->admin_id, Pro_Banner::META_KEY, 'garbage');
        $this->assertNotSame('', $this->rendered());

        update_user_meta($this->admin_id, Pro_Banner::META_KEY, ['dismissed_at' => 'soon', 'dismissals' => -5]);
        $this->assertNotSame('', $this->rendered());

        $this->dismiss_with_nonce();
        $state = get_user_meta($this->admin_id, Pro_Banner::META_KEY, true);
        $this->assertSame(1, $state['dismissals'], 'a negative count never lets a user exceed the budget');
    }

    private static function offer_start(): int
    {
        return (int) strtotime(Pro_Banner::CAMPAIGN['starts_at']);
    }

    private static function offer_end(): int
    {
        return (int) strtotime(Pro_Banner::CAMPAIGN['ends_at']);
    }

    public function test_the_december_offer_matches_the_marketing_numbers(): void
    {
        // wpmcp-marketing src/consts.ts (DECEMBER_OFFER, SALE) and src/data/plans.ts.
        $this->assertSame('2026-12-02T00:00:00Z', Pro_Banner::CAMPAIGN['starts_at']);
        $this->assertSame('2026-12-31T23:59:59Z', Pro_Banner::CAMPAIGN['ends_at']);
        $this->assertSame('LIFETIME199', Pro_Banner::CAMPAIGN['coupon']);
        $this->assertSame(199, Pro_Banner::CAMPAIGN['price']);
        $this->assertSame(298, Pro_Banner::CAMPAIGN['list_price']);
        $this->assertSame(149, Pro_Banner::CAMPAIGN['annual_price']);
        $this->assertSame('YEAREND20', Pro_Banner::CAMPAIGN['sale_coupon']);
        $this->assertSame(20, Pro_Banner::CAMPAIGN['sale_percent']);
        $this->assertSame(gmmktime(0, 0, 0, 12, 2, 2026), self::offer_start());
        $this->assertSame(gmmktime(23, 59, 59, 12, 31, 2026), self::offer_end());
    }

    public function test_the_offer_switches_on_at_the_first_second_of_the_window(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() - 1);
        $before = $this->rendered();
        $this->assertStringContainsString('coupon=WPMCP20', $before);
        $this->assertStringNotContainsString('LIFETIME199', $before);
        $this->assertNull(Pro_Banner::campaign());

        Pro_Banner::set_now_for_tests(self::offer_start());
        $after = $this->rendered();
        $this->assertStringContainsString('coupon=LIFETIME199', $after);
        $this->assertStringContainsString('wpmcp-pro-banner--offer', $after);
        $this->assertStringNotContainsString('coupon=WPMCP20', $after);
    }

    public function test_the_offer_falls_back_to_the_evergreen_banner_after_the_last_second(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_end());
        $last = $this->rendered();
        $this->assertStringContainsString('coupon=LIFETIME199', $last, 'the last second is still inside the window');

        Pro_Banner::set_now_for_tests(self::offer_end() + 1);
        $after = $this->rendered();
        $this->assertNull(Pro_Banner::campaign());
        $this->assertStringNotContainsString('LIFETIME199', $after);
        $this->assertStringNotContainsString('YEAREND20', $after);
        $this->assertStringNotContainsString('wpmcp-pro-banner--offer', $after);
        $this->assertStringContainsString('coupon=WPMCP20', $after);
        $this->assertStringContainsString('See Pro pricing', $after);
        $this->assertStringContainsString('Code <code>WPMCP20</code> takes 20% off at checkout.', $after);
    }

    public function test_the_december_banner_leads_with_the_lifetime_deal(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() + DAY_IN_SECONDS);
        $html = $this->rendered();

        $this->assertStringContainsString('WPMCP Pro lifetime offer, until Dec 31', $html);
        $this->assertStringContainsString('WPMCP Pro on unlimited sites, for life: $199 once instead of $298', $html);
        $this->assertStringContainsString('Pay once and never renew: every Pro update, on every site you run.', $html);
        $this->assertStringContainsString('It costs less than 2 years of the Unlimited annual plan ($149 a year).', $html);
        $this->assertStringContainsString('You save $99 today.', $html);
        $this->assertStringContainsString('Get lifetime for $199', $html);
        $this->assertStringContainsString('Prefer a yearly plan? Code <code>YEAREND20</code> takes 20% off your first year.', $html);
        $this->assertStringContainsString('Hide for 30 days', $html);
        $this->assertSame(1, substr_count($html, 'button-primary'), 'one primary button');
    }

    public function test_the_december_links_carry_the_right_coupon_and_utm(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() + DAY_IN_SECONDS);
        $campaign = Pro_Banner::campaign();
        $this->assertNotNull($campaign);

        $primary = wp_parse_url($campaign['url']);
        parse_str($primary['query'], $query);
        $this->assertSame('https://wpmcp-pro.com/pricing.html', $primary['scheme'] . '://' . $primary['host'] . $primary['path']);
        $this->assertSame('lifetime', $primary['fragment'], 'lands on the lifetime cards');
        $this->assertSame(['coupon' => 'LIFETIME199', 'utm_source' => 'wp-admin', 'utm_medium' => 'plugin', 'utm_campaign' => 'yearend2026', 'utm_content' => 'admin-banner'], $query);

        $secondary = wp_parse_url($campaign['sale_url']);
        parse_str($secondary['query'], $sale_query);
        $this->assertSame(['coupon' => 'YEAREND20', 'utm_source' => 'wp-admin', 'utm_medium' => 'plugin', 'utm_campaign' => 'yearend2026', 'utm_content' => 'admin-banner'], $sale_query);

        $html = $this->rendered();
        $this->assertStringContainsString('href="' . esc_url($campaign['url']) . '"', $html);
        $this->assertStringContainsString('href="' . esc_url($campaign['sale_url']) . '"', $html);
        $this->assertSame(2, substr_count($html, 'rel="noopener noreferrer"'));
    }

    public function test_the_december_copy_makes_no_overclaims_and_has_no_dashes(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() + DAY_IN_SECONDS);
        $html  = $this->rendered();
        $lower = strtolower($html);

        foreach (['forever free', 'free forever', 'best', 'cheapest', 'guarantee', 'upgrade to unlock', 'unlock this feature', 'pro feature', 'available in pro', 'only in pro', 'upgrade now', 'go pro', 'buy now', 'upgrade to pro'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $lower, "phrase present: {$phrase}");
        }
        $this->assertStringNotContainsString("\u{2014}", $html, 'em dash'); // dash-guard-ignore: the test looks for the character
        $this->assertStringNotContainsString("\u{2013}", $html, 'en dash'); // dash-guard-ignore: the test looks for the character
    }

    public function test_the_december_banner_is_still_hidden_for_pro_and_below_management(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() + DAY_IN_SECONDS);

        Gate::set_pro_for_tests(true);
        $this->assertSame('', $this->rendered(), 'a paying customer never sees it');
        Gate::set_pro_for_tests(false);

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertSame('', $this->rendered());
    }

    public function test_a_snooze_from_before_the_window_shows_the_december_banner_once(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() - 5 * DAY_IN_SECONDS);
        $this->dismiss_with_nonce();
        $this->assertSame('', $this->rendered(), 'the evergreen snooze works before the window');

        Pro_Banner::set_now_for_tests(self::offer_start() + HOUR_IN_SECONDS);
        $this->assertStringContainsString('coupon=LIFETIME199', $this->rendered(), 'a new offer shows once despite the snooze');

        $this->dismiss_with_nonce();
        $state = get_user_meta($this->admin_id, Pro_Banner::META_KEY, true);
        $this->assertSame(2, $state['dismissals'], 'the December dismissal counts like any other');
        $this->assertSame('', $this->rendered(), 'dismissed again: hidden');

        Pro_Banner::set_now_for_tests(self::offer_start() + 20 * DAY_IN_SECONDS);
        $this->assertSame('', $this->rendered(), 'then the normal 30-day snooze applies');
    }

    public function test_a_permanent_dismissal_before_the_window_stays_permanent(): void
    {
        update_user_meta($this->admin_id, Pro_Banner::META_KEY, [
            'dismissed_at' => self::offer_start() - DAY_IN_SECONDS,
            'dismissals'   => Pro_Banner::MAX_DISMISSALS,
        ]);

        Pro_Banner::set_now_for_tests(self::offer_start() + DAY_IN_SECONDS);
        $this->assertSame('', $this->rendered(), '"Do not show this again" is a promise');
    }

    public function test_a_december_dismissal_keeps_its_snooze_after_the_window(): void
    {
        $dismissed = self::offer_end() - 10 * DAY_IN_SECONDS;
        Pro_Banner::set_now_for_tests($dismissed);
        $this->dismiss_with_nonce();

        Pro_Banner::set_now_for_tests(self::offer_end() + DAY_IN_SECONDS);
        $this->assertSame('', $this->rendered(), 'the fallback does not reset a fresh snooze');

        Pro_Banner::set_now_for_tests($dismissed + 30 * DAY_IN_SECONDS + 1);
        $this->assertStringContainsString('coupon=WPMCP20', $this->rendered(), 'and returns as the evergreen banner');
    }

    public function test_the_offer_filter_still_works_during_the_december_window(): void
    {
        Pro_Banner::set_now_for_tests(self::offer_start() + DAY_IN_SECONDS);
        add_filter('wpmcp_pro_banner_offer', static fn (array $offer): array => [
            'coupon'  => 'SAVE30',
            'percent' => 30,
            'url'     => 'https://example.com/buy',
        ]);

        $offer = Pro_Banner::offer('tool-refusal');
        $this->assertSame('SAVE30', $offer['coupon'], 'the tool refusal keeps the filtered evergreen offer');
        $this->assertStringStartsWith('https://example.com/buy?coupon=SAVE30', $offer['url']);

        $campaign = Pro_Banner::campaign();
        $this->assertStringStartsWith('https://example.com/buy?coupon=LIFETIME199', $campaign['url'], 'a moved pricing page moves the offer links');
        $this->assertStringStartsWith('https://example.com/buy?coupon=YEAREND20', $campaign['sale_url']);

        add_filter('wpmcp_pro_banner_offer', static fn (): array => ['url' => 'javascript:alert(1)'], 20);
        $html = $this->rendered();
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('https://wpmcp-pro.com/pricing.html?coupon=LIFETIME199', $html, 'an unusable URL falls back to the pricing page');
    }

    public function test_register_hooks_the_notice_and_the_dismiss_handler(): void
    {
        global $wp_filter;
        $hook   = 'admin_post_' . Pro_Banner::DISMISS_ACTION;
        $before = isset($wp_filter[$hook]) ? count($wp_filter[$hook]->callbacks[10] ?? []) : 0;

        $banner = Pro_Banner::register();

        $this->assertNotFalse(has_action('admin_notices', [$banner, 'render']));

        // Issue #479: every WPMCP admin-post handler sits behind the
        // management check, so the registered callback is the guard, not the
        // bare method (ManagementAccessEntryPointsTest enumerates them).
        $callbacks = array_values($wp_filter[$hook]->callbacks[10] ?? []);
        $this->assertCount($before + 1, $callbacks);
        $this->assertInstanceOf(Guarded_Handler::class, end($callbacks)['function']);

        remove_action('admin_notices', [$banner, 'render']);
        remove_action($hook, end($callbacks)['function']);
    }
}
