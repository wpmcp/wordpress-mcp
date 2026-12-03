<?php

namespace WPMCP\Tests\Free\RateLimit;

use WPMCP\RateLimit\Rate_Limiter;

class RateLimiterTest extends \WP_UnitTestCase
{
    /** @var array{0: mixed}|null what $_wp_using_ext_object_cache held before a test switched it */
    private ?array $persistent_cache_flag = null;

    protected function tearDown(): void
    {
        if (null !== $this->persistent_cache_flag) {
            $GLOBALS['_wp_using_ext_object_cache'] = $this->persistent_cache_flag[0];
            $this->persistent_cache_flag           = null;
        }
        Rate_Limiter::set_clock_override(null);
        remove_all_filters('wpmcp_rate_limit');
        remove_all_filters('wpmcp_rate_limit_window');
        remove_all_filters('wpmcp_rate_limit_enabled');
        parent::tearDown();
    }

    public function test_calls_under_the_limit_are_allowed_and_remaining_decrements(): void
    {
        add_filter('wpmcp_rate_limit', fn() => 3);

        $first = Rate_Limiter::check('user:1');
        $this->assertTrue($first['allowed']);
        $this->assertSame(2, $first['remaining']);
        $this->assertSame(0, $first['retry_after']);

        $second = Rate_Limiter::check('user:1');
        $this->assertTrue($second['allowed']);
        $this->assertSame(1, $second['remaining']);

        $third = Rate_Limiter::check('user:1');
        $this->assertTrue($third['allowed']);
        $this->assertSame(0, $third['remaining']);
    }

    public function test_call_over_the_limit_is_denied_with_positive_retry_after(): void
    {
        add_filter('wpmcp_rate_limit', fn() => 2);
        add_filter('wpmcp_rate_limit_window', fn() => 60);
        Rate_Limiter::set_clock_override(fn() => 1000);

        $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);
        $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);

        $denied = Rate_Limiter::check('user:1');
        $this->assertFalse($denied['allowed']);
        $this->assertSame(0, $denied['remaining']);
        $this->assertGreaterThan(0, $denied['retry_after']);
        $this->assertLessThanOrEqual(60, $denied['retry_after']);
    }

    public function test_counter_resets_after_the_window_elapses(): void
    {
        add_filter('wpmcp_rate_limit', fn() => 1);
        add_filter('wpmcp_rate_limit_window', fn() => 60);

        $now = 1000;
        Rate_Limiter::set_clock_override(function () use (&$now) {
            return $now;
        });

        $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);
        $this->assertFalse(Rate_Limiter::check('user:1')['allowed']);

        // Advance past the window boundary into the next bucket.
        $now += 60;

        $reset = Rate_Limiter::check('user:1');
        $this->assertTrue($reset['allowed']);
        $this->assertSame(0, $reset['remaining']);
    }

    public function test_different_clients_have_independent_counters(): void
    {
        add_filter('wpmcp_rate_limit', fn() => 1);
        Rate_Limiter::set_clock_override(fn() => 1000);

        // Exhaust user:1's budget.
        $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);
        $this->assertFalse(Rate_Limiter::check('user:1')['allowed']);

        // user:2 is unaffected and still has a full budget.
        $other = Rate_Limiter::check('user:2');
        $this->assertTrue($other['allowed']);
        $this->assertSame(0, $other['remaining']);
    }

    public function test_client_key_uses_the_current_user_id_when_logged_in(): void
    {
        $user_id = self::factory()->user->create();
        wp_set_current_user($user_id);

        $this->assertSame('user:' . $user_id, Rate_Limiter::client_key());

        wp_set_current_user(0);
    }

    public function test_client_key_falls_back_to_ip_for_anonymous_callers(): void
    {
        wp_set_current_user(0);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $this->assertSame('ip:203.0.113.9', Rate_Limiter::client_key());

        unset($_SERVER['REMOTE_ADDR']);
    }

    public function test_no_call_is_denied_when_the_limiter_is_disabled(): void
    {
        add_filter('wpmcp_rate_limit', fn() => 1);
        add_filter('wpmcp_rate_limit_enabled', '__return_false');
        Rate_Limiter::set_clock_override(fn() => 1000);

        // Well past the limit of 1, every call stays allowed.
        for ($i = 0; $i < 5; $i++) {
            $result = Rate_Limiter::check('user:1');
            $this->assertTrue($result['allowed']);
            $this->assertSame(0, $result['retry_after']);
        }
    }

    /**
     * The limiter runs on every MCP call, so what it costs is part of its
     * contract (issue #1350). Each call here starts with an empty in-process
     * cache, as a request does. A refused call is one read and no write: a
     * client that keeps calling while it is over its limit must not make the
     * site write to the options table on every attempt.
     */
    public function test_a_refused_call_reads_the_counter_once_and_writes_nothing(): void
    {
        $this->count_in_the_options_table();
        add_filter('wpmcp_rate_limit', fn() => 1);
        Rate_Limiter::set_clock_override(fn() => 1000);
        $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);

        $statements = $this->counter_statements(function (): void {
            $this->assertFalse(Rate_Limiter::check('user:1')['allowed']);
        });

        $this->assertSame(['SELECT'], $statements, 'A refused call costs one read and no write.');
    }

    /**
     * An allowed call is one read and one write, on the first call of a
     * window too (which used to take one read and two writes).
     */
    public function test_an_allowed_call_costs_one_read_and_one_write(): void
    {
        $this->count_in_the_options_table();
        add_filter('wpmcp_rate_limit', fn() => 5);
        Rate_Limiter::set_clock_override(fn() => 1000);

        $first = $this->counter_statements(function (): void {
            $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);
        });
        $later = $this->counter_statements(function (): void {
            $this->assertTrue(Rate_Limiter::check('user:1')['allowed']);
        });

        $this->assertSame(['SELECT', 'INSERT'], $first, 'The first call of a window.');
        $this->assertSame(['SELECT', 'UPDATE'], $later, 'A later call of the window.');
    }

    /**
     * What the limiter leaves in the options table: for one client and one
     * window, one counter row and one timeout row under the plugin's own
     * transient names, neither of them autoloaded, however many calls were
     * made. WordPress's own cleanup of expired transients removes the pair,
     * so the table does not grow without bound.
     */
    public function test_the_counter_is_a_transient_pair_that_is_not_autoloaded_and_that_wordpress_cleans_up(): void
    {
        global $wpdb;

        $this->count_in_the_options_table();
        Rate_Limiter::set_clock_override(fn() => 1000);
        $name = 'wpmcp_rl_' . md5('user:1:' . (int) floor(1000 / Rate_Limiter::DEFAULT_WINDOW));
        $rows = fn(): array => $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
                '%' . $wpdb->esc_like($name)
            ),
            ARRAY_A
        );

        Rate_Limiter::check('user:1');
        $after_one = $rows();
        for ($i = 0; $i < 5; $i++) {
            Rate_Limiter::check('user:1');
        }
        $after_six = $rows();

        $this->assertSame(['_transient_timeout_' . $name, '_transient_' . $name], array_column($after_one, 'option_name'));
        $this->assertSame(['_transient_timeout_' . $name, '_transient_' . $name], array_column($after_six, 'option_name'), 'More calls never add rows.');
        $this->assertSame('1', (string) $after_one[1]['option_value']);
        $this->assertSame('6', (string) $after_six[1]['option_value']);
        $this->assertGreaterThanOrEqual(time(), (int) $after_six[0]['option_value']);
        $this->assertLessThanOrEqual(time() + Rate_Limiter::DEFAULT_WINDOW, (int) $after_six[0]['option_value'], 'The pair expires at most one window from now.');
        foreach ($after_six as $row) {
            $this->assertNotContains($row['autoload'], wp_autoload_values_to_autoload(), $row['option_name'] . ' must not be loaded on every request.');
            $this->assertTrue(\WPMCP\Data_Registry::owns_option($row['option_name']), $row['option_name'] . ' must be removed on uninstall.');
        }

        // Once the window is over, the daily cleanup of expired transients takes both rows.
        $wpdb->update($wpdb->options, ['option_value' => (string) (time() - 1)], ['option_name' => '_transient_timeout_' . $name]);
        delete_expired_transients(true);
        $this->assertSame([], $rows());
    }

    public function test_a_limit_of_zero_refuses_every_call(): void
    {
        add_filter('wpmcp_rate_limit', fn() => 0);
        add_filter('wpmcp_rate_limit_window', fn() => 60);
        Rate_Limiter::set_clock_override(fn() => 1000);

        for ($i = 0; $i < 3; $i++) {
            $result = Rate_Limiter::check('user:1');
            $this->assertFalse($result['allowed']);
            $this->assertSame(0, $result['remaining']);
            $this->assertSame(20, $result['retry_after'], 'The window that holds second 1000 ends at 1020.');
        }
    }

    /**
     * The limit is a speed limit, not an access control. When the counter
     * cannot be read or written at all, calls go through, as they always
     * did: a database hiccup must not lock every MCP client out.
     *
     * wpdb keeps the rows of the last statement that ran, and hands them
     * out again when the next read never reaches the database. So each call
     * here follows a statement whose result looks like a counter far over
     * the limit: a read that failed must not be answered from that.
     */
    public function test_a_counter_store_that_fails_lets_calls_through(): void
    {
        global $wpdb;

        $this->count_in_the_options_table();
        add_filter('wpmcp_rate_limit', fn() => 1);
        Rate_Limiter::set_clock_override(fn() => 1000);
        add_filter('query', fn($sql) => is_string($sql) && false !== strpos($sql, 'wpmcp_rl_') ? '' : $sql);

        for ($i = 0; $i < 3; $i++) {
            $wpdb->get_var("SELECT '999' AS option_value, 'left_by_another_query' AS option_name");
            $result = Rate_Limiter::check('user:1');
            $this->assertTrue($result['allowed']);
            $this->assertSame(0, $result['retry_after']);
        }
    }

    /**
     * The tests of the options table say so. An earlier test class can leave
     * the persistent cache flag on (wp_using_ext_object_cache($was) does not
     * put back a flag that was never set), and the counter would then live
     * in the object cache. tearDown() hands the flag back as it was found.
     */
    private function count_in_the_options_table(): void
    {
        $this->persistent_cache_flag = [$GLOBALS['_wp_using_ext_object_cache'] ?? null];
        wp_using_ext_object_cache(false);
    }

    /**
     * The SQL verbs of the statements $call makes on a rate limit counter,
     * in order, with the in-process cache emptied first so the call reads
     * what a new request would read.
     *
     * @return list<string>
     */
    private function counter_statements(callable $call): array
    {
        $verbs  = [];
        $record = static function ($sql) use (&$verbs) {
            if (is_string($sql) && false !== strpos($sql, 'wpmcp_rl_')) {
                $verbs[] = strtoupper((string) strtok(ltrim($sql), " \n\t"));
            }
            return $sql;
        };

        wp_cache_flush();
        add_filter('query', $record);
        try {
            $call();
        } finally {
            remove_filter('query', $record);
        }

        return $verbs;
    }
}
