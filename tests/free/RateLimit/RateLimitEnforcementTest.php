<?php

namespace WPMCP\Tests\Free\RateLimit;

use WPMCP\RateLimit\Rate_Limiter;
use WPMCP\Safety\Snapshot_Store;

/**
 * Proves Rate_Limiter is actually wired into ability execution via Registrar,
 * not just unit-tested in isolation. Exercises the real, globally-registered
 * wpmcp/get-page ability's wrapped execute_callback end to end, driving the
 * limiter's clock override to control the window deterministically.
 */
class RateLimitEnforcementTest extends \WP_UnitTestCase
{
    public static function wpSetUpBeforeClass(): void
    {
        // See WPMCP\Tests\Free\PluginAbilitiesTest for why this is needed:
        // wp_abilities_api_init fires lazily on first registry access, and
        // the real wpmcp/get-page ability (with its wrapped execute_callback)
        // is only registered once that hook has fired.
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Snapshot_Store::install();
        // Every test gets its own clock bucket so per-client transient
        // counters from other tests (and other RateLimiterTest runs sharing
        // the 'user:<id>' key space) can never bleed into this one.
        Rate_Limiter::set_clock_override(fn() => 1_700_000_000);
    }

    protected function tearDown(): void
    {
        Rate_Limiter::set_clock_override(null);
        remove_all_filters('wpmcp_rate_limit');
        remove_all_filters('wpmcp_rate_limit_window');
        remove_all_filters('wpmcp_rate_limit_enabled');
        parent::tearDown();
    }

    private function get_page_ability(): \WP_Ability
    {
        return wp_get_abilities()['wpmcp/get-page'];
    }

    private function admin_user(): int
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($admin);
        return $admin;
    }

    public function test_ability_invoked_under_the_limit_runs_normally(): void
    {
        $admin = $this->admin_user();
        add_filter('wpmcp_rate_limit', fn() => 5);

        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hi']);

        $result = $this->get_page_ability()->execute(['id' => $id]);

        $this->assertIsArray($result);
        $this->assertSame('Hi', $result['title']);
    }

    public function test_calls_over_the_limit_are_throttled_without_running_the_tool(): void
    {
        $this->admin_user();
        add_filter('wpmcp_rate_limit', fn() => 2);
        add_filter('wpmcp_rate_limit_window', fn() => 60);

        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hi']);
        $ability = $this->get_page_ability();

        // Exhaust the shared per-client budget (2 calls allowed).
        $this->assertIsArray($ability->execute(['id' => $id]));
        $this->assertIsArray($ability->execute(['id' => $id]));

        // Third call in the same window must be throttled, not executed.
        $throttled = $ability->execute(['id' => $id]);

        $this->assertInstanceOf(\WP_Error::class, $throttled);
        $data = $throttled->get_error_data();
        $this->assertIsArray($data);
        $this->assertGreaterThan(0, $data['retry_after']);
        $this->assertSame(0, $data['remaining']);
    }

    /**
     * The refusal says in plain words what happened and what to do: the
     * limit in force, how many seconds to wait, and the filters a site
     * administrator uses to raise it. The clock sits 40 seconds before the
     * end of its 60 second window.
     */
    public function test_the_refusal_says_how_long_to_wait_and_how_an_admin_raises_the_limit(): void
    {
        $this->admin_user();
        add_filter('wpmcp_rate_limit', fn() => 2);
        add_filter('wpmcp_rate_limit_window', fn() => 60);

        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hi']);
        $ability = $this->get_page_ability();
        $ability->execute(['id' => $id]);
        $ability->execute(['id' => $id]);
        $throttled = $ability->execute(['id' => $id]);

        $this->assertInstanceOf(\WP_Error::class, $throttled);
        $this->assertSame('wpmcp_rate_limited', $throttled->get_error_code());
        $action = 'Wait 40 second(s), then retry. To raise the limit, a site administrator can use the '
            . 'wpmcp_rate_limit filter (calls per window) or the wpmcp_rate_limit_window filter (seconds).';
        $this->assertSame(
            'Too many calls: "wpmcp/get-page" was not run. The safety speed limit allows 2 calls every 60 seconds per user. ' . $action,
            $throttled->get_error_message()
        );

        $data = $throttled->get_error_data();
        $this->assertSame(40, $data['retry_after']);
        $this->assertSame(0, $data['remaining']);
        $this->assertSame('rate_limited', $data['unavailable']['reason']);
        $this->assertSame($action, $data['unavailable']['action']['text']);
        $this->assertSame(40, $data['unavailable']['retry_after']);
    }

    /**
     * The limiter budget is global per-client across ALL abilities, not
     * per-ability: exhausting the budget on one ability must throttle a
     * different ability for the same client too.
     */
    public function test_limit_is_shared_across_different_abilities_for_the_same_client(): void
    {
        $this->admin_user();
        add_filter('wpmcp_rate_limit', fn() => 1);
        add_filter('wpmcp_rate_limit_window', fn() => 60);

        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hi']);

        // Spend the single-call budget on get-page.
        $this->assertIsArray($this->get_page_ability()->execute(['id' => $id]));

        // A completely different ability for the same client is throttled too.
        $list_operations = wp_get_abilities()['wpmcp/list-operations']->execute([]);

        $this->assertInstanceOf(\WP_Error::class, $list_operations);
    }

    public function test_disabling_the_limiter_never_throttles(): void
    {
        $this->admin_user();
        add_filter('wpmcp_rate_limit', fn() => 1);
        add_filter('wpmcp_rate_limit_window', fn() => 60);
        add_filter('wpmcp_rate_limit_enabled', '__return_false');

        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hi']);
        $ability = $this->get_page_ability();

        // Well past the limit of 1, every call must still run the real tool.
        for ($i = 0; $i < 5; $i++) {
            $result = $ability->execute(['id' => $id]);
            $this->assertIsArray($result, "Call {$i} must not be throttled while the limiter is disabled.");
            $this->assertSame('Hi', $result['title']);
        }
    }

    /**
     * Issue #1350, the run that was already right: an Editor sends 200
     * get-post calls one at a time inside one window, at the default limit.
     * Exactly the first 120 run. This must stay true whatever the limiter
     * does to count calls that arrive together.
     */
    public function test_200_get_post_calls_one_at_a_time_as_an_editor_allow_120_and_refuse_80(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $id      = self::factory()->post->create(['post_title' => 'Hi']);
        $ability = wp_get_abilities()['wpmcp/get-post'];

        $outcomes = [];
        for ($i = 1; $i <= 200; $i++) {
            $result = $ability->execute(['post_id' => $id]);
            if (is_wp_error($result)) {
                $this->assertSame('wpmcp_rate_limited', $result->get_error_code(), "Call {$i}.");
                $this->assertSame(0, $result->get_error_data()['remaining'], "Call {$i}.");
                $this->assertSame(40, $result->get_error_data()['retry_after'], "Call {$i}: the window that holds second 1700000000 ends 40 seconds later.");
            } else {
                $this->assertSame('Hi', $result['title'], "Call {$i}.");
            }
            $outcomes[] = is_wp_error($result) ? 'refused' : 'allowed';
        }

        $this->assertSame(
            array_merge(array_fill(0, Rate_Limiter::DEFAULT_LIMIT, 'allowed'), array_fill(0, 200 - Rate_Limiter::DEFAULT_LIMIT, 'refused')),
            $outcomes,
            'Calls 1 to 120 run and calls 121 to 200 are refused.'
        );
    }

    /**
     * A denied permission_callback (unrelated to rate limiting) must still
     * refuse execution: the rate limit wrapper must not weaken or bypass the
     * existing capability + Governance::is_ability_enabled gate.
     */
    public function test_permission_denial_is_unaffected_by_the_rate_limiter(): void
    {
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        add_filter('wpmcp_rate_limit', fn() => 1000);

        $id = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hi']);

        $result = $this->get_page_ability()->execute(['id' => $id]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('ability_invalid_permissions', $result->get_error_code());
    }
}
