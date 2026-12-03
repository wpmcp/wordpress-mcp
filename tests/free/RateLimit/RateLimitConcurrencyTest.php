<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\RateLimit;

use WPMCP\Governance\Governance;
use WPMCP\Identity\Identity_Context;
use WPMCP\Identity\Identity_Store;
use WPMCP\MCP\Refusal_Result;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\RateLimit\Rate_Limiter;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tests\Free\MCP\Mcp_Wire;

/**
 * Issue #1350: calls that arrive at the same time must each take a slot of
 * the window, on both stores the counter can live in (the options table, and
 * a persistent object cache when the site has one).
 *
 * One PHP process cannot run two calls at once, so these tests put the second
 * call where another request would get in: just before a statement or a cache
 * operation of the first call. The store is never mocked. With real processes
 * the same thing is proven by RateLimitProcessesTest.
 */
final class RateLimitConcurrencyTest extends \WP_UnitTestCase
{
    use Mcp_Wire;

    /** 20 seconds into its 60 second window, so a refused call waits 40 seconds. */
    private const NOW = 1_790_001_320;

    private const REFUSAL = 'Too many calls: "wpmcp/get-post" was not run. The safety speed limit allows 3 calls every 60 seconds per user. '
        . 'Wait 40 second(s), then retry. To raise the limit, a site administrator can use the '
        . 'wpmcp_rate_limit filter (calls per window) or the wpmcp_rate_limit_window filter (seconds).';

    private ?object $real_cache = null;

    /** @var mixed what $_wp_using_ext_object_cache held when the test began */
    private $persistent_cache_flag = null;

    public static function wpSetUpBeforeClass(): void
    {
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Snapshot_Store::install();
        Governance::reset_for_tests();
        Identity_Context::set_current_for_tests(null);
        delete_option(Identity_Store::OPTION);
        delete_option(Tool_Exposure::OPTION);
        Rate_Limiter::set_clock_override(static fn (): int => self::NOW);

        // Every test here names its store. An earlier test class can leave
        // the persistent cache flag on (wp_using_ext_object_cache($was) does
        // not put back a flag that was never set), so it is set here and
        // handed back in tearDown() exactly as it was found.
        $this->persistent_cache_flag = $GLOBALS['_wp_using_ext_object_cache'] ?? null;
        wp_using_ext_object_cache(false);
    }

    protected function tearDown(): void
    {
        // The cache global and the persistent flag go back first: the base
        // class flushes the cache in its own tearDown.
        if (null !== $this->real_cache) {
            $GLOBALS['wp_object_cache'] = $this->real_cache;
            $this->real_cache           = null;
        }
        $GLOBALS['_wp_using_ext_object_cache'] = $this->persistent_cache_flag;
        wp_suspend_cache_addition(false);
        $this->restore_wire();
        remove_all_filters('wpmcp_rate_limit');
        remove_all_filters('wpmcp_rate_limit_window');
        Rate_Limiter::set_clock_override(null);
        Identity_Context::set_current_for_tests(null);
        Governance::reset_for_tests();
        delete_option(Identity_Store::OPTION);
        delete_option(Tool_Exposure::OPTION);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // The options table (a site without a persistent object cache).
    // ------------------------------------------------------------------

    /**
     * Acceptance criterion 2 at the tester's entry point: an Editor calls
     * get-post over the HTTP MCP route. With one slot of the window left, a
     * second call arrives after the first has read the counter and before it
     * has written. Exactly one of the two may run.
     */
    public function test_two_get_post_calls_over_http_that_read_the_counter_together_share_the_last_slot(): void
    {
        $this->log_in('editor');
        $this->mount();
        $this->limit(3);
        $post = self::factory()->post->create([ 'post_title' => 'Issue 1350' ]);
        $call = fn (): array => $this->http('wpmcp-get-post', [ 'post_id' => $post ])[1]['result'] ?? [];

        $this->assertFalse($call()['isError'] ?? null, 'Call 1 of 3 runs.');
        $this->assertFalse($call()['isError'] ?? null, 'Call 2 of 3 runs.');

        $second = null;
        $armed  = true;
        [ $first, $fired ] = $this->with_other_request(
            static function (string $sql) use (&$armed): bool {
                $write = $armed && 1 === preg_match('/^\s*(INSERT|UPDATE)\b/i', $sql);
                $armed = $armed && ! $write;
                return $write;
            },
            static function () use (&$second, $call): void {
                $second = $call();
            },
            $call
        );

        $this->assertSame(1, $fired, 'The second call must arrive between the read and the write of the first.');
        $this->assertIsArray($second);
        $ran     = array_values(array_filter([ $first, $second ], static fn (array $result): bool => false === ( $result['isError'] ?? null )));
        $refused = array_values(array_filter([ $first, $second ], static fn (array $result): bool => true === ( $result['isError'] ?? null )));
        $this->assertCount(1, $ran, 'Two calls that read the counter together share the last slot: ' . wp_json_encode([ $first, $second ]));
        $this->assertCount(1, $refused);
        $this->assertStringContainsString('Issue 1350', (string) wp_json_encode($ran[0]), 'The call that got the slot returns the post.');

        // The refusal is the 2.0.4 one, with the right wait.
        $envelope = $refused[0]['_meta'][ Refusal_Result::META_KEY ] ?? [];
        $this->assertSame('wpmcp_rate_limited', $envelope['code'] ?? null);
        $this->assertSame('rate_limited', $envelope['reason'] ?? null);
        $this->assertSame(40, $envelope['retry_after'] ?? null);
        $this->assertSame([ 'retry_after' => 40, 'remaining' => 0 ], $envelope['data'] ?? null);
        $this->assertStringStartsWith('Unavailable (rate_limited): ' . self::REFUSAL, (string) ( $refused[0]['content'][0]['text'] ?? '' ));

        $this->assertTrue($call()['isError'] ?? null, 'The window is used up: the next call is refused too.');
    }

    /**
     * Wherever another request gets in among the counter statements of a
     * call, the window allows exactly its limit: never a slot more, and no
     * call is refused while a slot is free.
     *
     * @dataProvider interleavings
     *
     * @param int       $limit  the wpmcp_rate_limit value
     * @param int       $before calls made one at a time before the contested one
     * @param list<int> $at     another call arrives before each of these counter statements (1 = the first)
     * @param int       $others how many of those calls are expected to arrive
     */
    public function test_another_call_between_the_counter_statements_keeps_the_count_exact(int $limit, int $before, array $at, int $others): void
    {
        $this->limit($limit);
        $key     = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $request = fn (): array => $this->as_a_new_request($key);

        $allowed = 0;
        for ($i = 0; $i < $before; $i++) {
            $allowed += (int) $request()['allowed'];
        }
        $this->assertSame($before, $allowed, 'The calls made one at a time fit the limit.');

        [ $contested, $fired ] = $this->with_other_request(
            static fn (string $sql, int $index): bool => in_array($index, $at, true),
            static function () use (&$allowed, $request): void {
                $allowed += (int) $request()['allowed'];
            },
            $request
        );
        $allowed += (int) $contested['allowed'];

        $calls = $before + 1 + $fired;
        $this->assertSame(min($calls, $limit), $allowed, sprintf('%d calls under a limit of %d.', $calls, $limit));

        // What the store holds decides the calls after these, so it must agree.
        for ($i = $calls; $i < $limit; $i++) {
            $this->assertTrue($request()['allowed'], 'A slot that is still free must be given out.');
        }
        $over = $request();
        $this->assertFalse($over['allowed'], 'Once the limit is reached the next call is refused.');
        $this->assertSame(40, $over['retry_after']);
        $this->assertSame(0, $over['remaining']);

        $this->assertSame($others, $fired, 'The other calls must have arrived where the data set puts them.');
    }

    /** @return array<string, array{0: int, 1: int, 2: list<int>, 3: int}> */
    public static function interleavings(): array
    {
        return [
            'new window, limit 1, before the read'                 => [ 1, 0, [ 1 ], 1 ],
            'new window, limit 1, between the read and the write'  => [ 1, 0, [ 2 ], 1 ],
            'new window, limit 2, between the read and the write'  => [ 2, 0, [ 2 ], 1 ],
            'new window, limit 5, between the read and the write'  => [ 5, 0, [ 2 ], 1 ],
            'new window, limit 2, at the write and at the retry'   => [ 2, 0, [ 2, 3 ], 2 ],
            'new window, limit 3, at the write and at the retry'   => [ 3, 0, [ 2, 3 ], 2 ],
            'new window, limit 5, at the write and at the retry'   => [ 5, 0, [ 2, 3 ], 2 ],
            'one slot left, before the read'                       => [ 3, 2, [ 1 ], 1 ],
            'one slot left, between the read and the write'        => [ 3, 2, [ 2 ], 1 ],
            'two slots left, between the read and the write'       => [ 3, 1, [ 2 ], 1 ],
            'half used, between the read and the write'            => [ 6, 3, [ 2 ], 1 ],
        ];
    }

    /**
     * A read that does not show the row (a replica that lags behind, or a
     * snapshot taken before the row was written) must not cost the call its
     * slot, and must not hand out one that is gone. The write decides.
     */
    public function test_a_read_that_misses_the_counter_neither_loses_nor_adds_a_slot(): void
    {
        $this->limit(3);
        $key   = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $stale = static fn ($sql) => is_string($sql) && 1 === preg_match('/^\s*SELECT\b/i', $sql)
            ? str_replace('wpmcp_rl_', 'wpmcp_rl_not_there_', $sql)
            : $sql;

        $this->assertTrue($this->as_a_new_request($key)['allowed']);
        $this->assertSame(1, $this->stored_count($key));

        add_filter('query', $stale);
        $second = $this->as_a_new_request($key);
        remove_filter('query', $stale);
        $this->assertTrue($second['allowed'], 'Two slots are free: the call runs although its read saw no counter.');
        $this->assertSame(2, $this->stored_count($key), 'The call is counted on top of what the store holds, not on top of what it read.');

        $this->assertTrue($this->as_a_new_request($key)['allowed']);
        $this->assertSame(3, $this->stored_count($key));

        add_filter('query', $stale);
        $fourth = $this->as_a_new_request($key);
        remove_filter('query', $stale);
        $this->assertFalse($fourth['allowed'], 'The window is used up: a read that saw no counter must not get a slot.');
        $this->assertSame(40, $fourth['retry_after']);
        $this->assertSame(0, $fourth['remaining']);
        $this->assertSame(3, $this->stored_count($key), 'A refused call leaves the stored count alone.');
    }

    /**
     * Two first calls of a window both try to create the counter. When the
     * statement of the one that loses fails outright (a deadlock victim, a
     * dropped connection), its call must still be counted: the row is there,
     * the other call made it.
     */
    public function test_a_call_whose_insert_fails_is_still_counted_when_the_counter_exists(): void
    {
        $this->limit(3);
        $key  = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $done = false;
        $lost = static function ($sql) use (&$done, $key) {
            if ($done || ! is_string($sql) || false === strpos($sql, 'wpmcp_rl_') || 1 !== preg_match('/^\s*INSERT\b/i', $sql)) {
                return $sql;
            }
            $done = true;
            // The other request creates the counter first...
            Rate_Limiter::check($key);
            // ...and this request's own insert fails.
            return '';
        };

        add_filter('query', $lost);
        $result = $this->as_a_new_request($key);
        remove_filter('query', $lost);

        $this->assertTrue($done, 'The first call of the window must try to create the counter.');
        $this->assertTrue($result['allowed']);
        $this->assertSame(2, $this->stored_count($key), 'Both calls are counted.');
        $this->assertTrue($this->as_a_new_request($key)['allowed'], 'Call 3 of 3 runs.');
        $this->assertFalse($this->as_a_new_request($key)['allowed'], 'Call 4 is refused.');
    }

    /**
     * The first call of a window writes its two rows in one statement, the
     * timeout row first. The order is not cosmetic: option_name is a unique
     * index, the timeout name sorts before the counter name, and InnoDB locks
     * in index order. With the counter row first, two requests creating the
     * same window can deadlock, and the statement that loses fails.
     */
    public function test_a_new_window_is_created_by_one_insert_with_the_timeout_row_first(): void
    {
        $key        = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $statements = [];
        $record     = static function ($sql) use (&$statements) {
            if (is_string($sql) && false !== strpos($sql, 'wpmcp_rl_') && 1 === preg_match('/^\s*INSERT\b/i', $sql)) {
                $statements[] = $sql;
            }
            return $sql;
        };

        add_filter('query', $record);
        $this->as_a_new_request($key);
        remove_filter('query', $record);

        $this->assertCount(1, $statements, 'One statement creates both rows, so a request that dies never leaves half a pair.');
        $timeout = strpos($statements[0], "'_transient_timeout_wpmcp_rl_");
        $counter = strpos($statements[0], "'_transient_wpmcp_rl_");
        $this->assertIsInt($timeout);
        $this->assertIsInt($counter);
        $this->assertLessThan($counter, $timeout, 'The timeout row comes first: ' . $statements[0]);
    }

    // ------------------------------------------------------------------
    // A persistent object cache.
    // ------------------------------------------------------------------

    /**
     * Acceptance criterion 2 on a site with a persistent object cache, where
     * the counter lives in the cache and never touches the database: the
     * second call arrives after the first has read the counter and before it
     * has written anything.
     */
    public function test_two_get_post_calls_that_read_the_cached_counter_together_share_the_last_slot(): void
    {
        $this->log_in('editor');
        $this->limit(3);
        $post  = self::factory()->post->create([ 'post_title' => 'Issue 1350' ]);
        $call  = static fn () => wp_get_abilities()['wpmcp/get-post']->execute([ 'post_id' => $post ]);
        $cache = $this->use_persistent_cache();

        $this->assertIsArray($call(), 'Call 1 of 3 runs.');
        $this->assertIsArray($call(), 'Call 2 of 3 runs.');

        $second = null;
        $fired  = false;
        $cache->before(
            static fn (string $op): bool => 'get' !== $op,
            static function () use (&$second, &$fired, $call): void {
                $fired  = true;
                $second = $call();
            }
        );
        $first = $call();

        $this->assertTrue($fired, 'The second call must arrive before the first has written.');
        $ran     = array_values(array_filter([ $first, $second ], 'is_array'));
        $refused = array_values(array_filter([ $first, $second ], 'is_wp_error'));
        $this->assertCount(1, $ran, 'Two calls that read the cached counter together share the last slot.');
        $this->assertCount(1, $refused);
        $this->assertSame('wpmcp_rate_limited', $refused[0]->get_error_code());
        $this->assertSame(self::REFUSAL, $refused[0]->get_error_message());
        $this->assertSame(40, $refused[0]->get_error_data()['retry_after']);
        $this->assertSame(0, $refused[0]->get_error_data()['remaining']);

        $this->assertWPError($call(), 'The window is used up: the next call is refused too.');
    }

    /**
     * The same on a persistent object cache wherever the window stands: a
     * call that arrives between the read and the first write of another
     * never adds a slot and never loses one.
     *
     * @dataProvider cached_windows
     *
     * @param int $limit  the wpmcp_rate_limit value
     * @param int $before calls made one at a time before the contested one
     */
    public function test_another_call_before_the_first_cache_write_keeps_the_count_exact(int $limit, int $before): void
    {
        $this->limit($limit);
        $key   = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $cache = $this->use_persistent_cache();

        $allowed = 0;
        for ($i = 0; $i < $before; $i++) {
            $allowed += (int) Rate_Limiter::check($key)['allowed'];
        }
        $this->assertSame($before, $allowed, 'The calls made one at a time fit the limit.');

        $fired = false;
        $cache->before(
            static fn (string $op): bool => 'get' !== $op,
            static function () use (&$allowed, &$fired, $key): void {
                $fired    = true;
                $allowed += (int) Rate_Limiter::check($key)['allowed'];
            }
        );
        $allowed += (int) Rate_Limiter::check($key)['allowed'];

        $this->assertTrue($fired, 'The other call must arrive before the first write.');
        $calls = $before + 2;
        $this->assertSame(min($calls, $limit), $allowed, sprintf('%d calls under a limit of %d.', $calls, $limit));

        // What the cache holds decides the calls after these, so it must agree.
        for ($i = $calls; $i < $limit; $i++) {
            $this->assertTrue(Rate_Limiter::check($key)['allowed'], 'A slot that is still free must be given out.');
        }
        $over = Rate_Limiter::check($key);
        $this->assertFalse($over['allowed'], 'Once the limit is reached the next call is refused.');
        $this->assertSame(40, $over['retry_after']);
        $this->assertSame(0, $over['remaining']);
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function cached_windows(): array
    {
        return [
            'new window, limit 1' => [ 1, 0 ],
            'new window, limit 2' => [ 2, 0 ],
            'new window, limit 5' => [ 5, 0 ],
            'one slot left'       => [ 3, 2 ],
            'two slots left'      => [ 3, 1 ],
            'half used'           => [ 6, 3 ],
        ];
    }

    /**
     * What the limiter may do in a persistent cache, and what it costs. A
     * call takes its slot with wp_cache_add(), the one cache operation that
     * is atomic on a cache server and that the common drop-ins pass through
     * as such. It never uses wp_cache_incr(): at least one widely used
     * drop-in reads the number and writes it back, which is the race again
     * and also strips the key of its lifetime. Every key it writes carries
     * the window as its lifetime, and the database is not involved.
     */
    public function test_with_a_persistent_object_cache_a_call_takes_its_slot_with_one_add_and_every_key_expires(): void
    {
        $this->limit(2);
        $key        = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $cache      = $this->use_persistent_cache();
        $statements = [];
        $record     = static function ($sql) use (&$statements) {
            if (is_string($sql) && false !== strpos($sql, 'wpmcp_rl_')) {
                $statements[] = $sql;
            }
            return $sql;
        };

        add_filter('query', $record);
        $results = [ Rate_Limiter::check($key), Rate_Limiter::check($key), Rate_Limiter::check($key), Rate_Limiter::check($key) ];
        remove_filter('query', $record);

        $this->assertSame([ true, true, false, false ], array_column($results, 'allowed'));
        $this->assertSame([ 1, 0, 0, 0 ], array_column($results, 'remaining'));
        $this->assertSame([ 0, 0, 40, 40 ], array_column($results, 'retry_after'));

        $this->assertSame(
            [ 'get', 'add', 'set', 'get', 'add', 'set', 'get', 'get' ],
            $cache->operations(),
            'An allowed call is one read and two writes, a refused call one read.'
        );
        $slots = array_column($cache->calls_of('add'), 'key');
        $this->assertCount(2, array_unique($slots), 'Each allowed call holds a slot of its own.');
        foreach (array_merge($cache->calls_of('add'), $cache->calls_of('set')) as $write) {
            $this->assertSame(60, $write['expire'], $write['op'] . ' ' . $write['key'] . ' must expire with the window.');
        }
        $this->assertSame([], $statements, 'With a persistent object cache the limiter makes no database query.');
    }

    /**
     * Some drop-ins look for the key only in the request's own memory
     * before an add, so add() overwrites what another request stored and
     * answers true. The limiter must never hand such a cache a value that
     * resets the count, and must keep counting there as it did before.
     */
    public function test_a_cache_whose_add_overwrites_still_counts_calls(): void
    {
        $this->limit(3);
        $key        = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $cache      = $this->use_persistent_cache();
        $cache->add = Recording_Object_Cache::ADD_BLIND;

        $results = [ Rate_Limiter::check($key), Rate_Limiter::check($key), Rate_Limiter::check($key), Rate_Limiter::check($key) ];

        $this->assertSame([ true, true, true, false ], array_column($results, 'allowed'));
        $this->assertSame([ 2, 1, 0, 0 ], array_column($results, 'remaining'));
    }

    /**
     * While WordPress has cache additions suspended (wp_suspend_cache_addition,
     * used by imports) nothing can be added. The limiter must neither let
     * everything through nor refuse everything: it counts the way it did
     * before, and what it writes still expires with the window.
     *
     * @dataProvider caches_that_cannot_add
     */
    public function test_a_cache_that_cannot_add_still_counts_calls(bool $suspended): void
    {
        $this->limit(2);
        $key   = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $cache = $this->use_persistent_cache();
        if ($suspended) {
            wp_suspend_cache_addition(true);
        } else {
            $cache->add = Recording_Object_Cache::ADD_NEVER;
        }

        $results = [ Rate_Limiter::check($key), Rate_Limiter::check($key), Rate_Limiter::check($key) ];

        $this->assertSame([ true, true, false ], array_column($results, 'allowed'));
        $this->assertSame([ 1, 0, 0 ], array_column($results, 'remaining'));
        $this->assertNotSame([], $cache->calls_of('set'));
        foreach ($cache->calls_of('set') as $write) {
            $this->assertSame(60, $write['expire'], 'A counter written back still expires with its window.');
        }
    }

    /** @return array<string, array{0: bool}> */
    public static function caches_that_cannot_add(): array
    {
        return [
            'cache additions suspended by WordPress' => [ true ],
            'a drop-in whose add always fails'       => [ false ],
        ];
    }

    /**
     * A cache server that has gone away answers nothing. The limiter is a
     * speed limit, not an access control: calls go through, as they always
     * did, and the dead cache is not asked again and again.
     */
    public function test_a_cache_that_does_not_answer_lets_calls_through(): void
    {
        $this->limit(1);
        $key         = 'user:' . wp_rand(1_000_000, 2_000_000_000);
        $cache       = $this->use_persistent_cache();
        $cache->dead = true;

        for ($i = 0; $i < 3; $i++) {
            $result = Rate_Limiter::check($key);
            $this->assertTrue($result['allowed']);
            $this->assertSame(0, $result['retry_after']);
        }
        $this->assertLessThanOrEqual(12, count($cache->calls), 'At most four cache operations per call, whatever the limit.');
    }

    // ------------------------------------------------------------------

    private function log_in(string $role): void
    {
        wp_set_current_user(self::factory()->user->create([ 'role' => $role ]));
        $this->forget_session();
    }

    /**
     * One limiter call the way a request of its own makes it: nothing of the
     * counter is left in this process's option cache from an earlier call.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, limit: int, window: int}
     */
    private function as_a_new_request(string $key): array
    {
        wp_cache_flush();

        return Rate_Limiter::check($key);
    }

    private function limit(int $limit): void
    {
        add_filter('wpmcp_rate_limit', static fn (): int => $limit);
        add_filter('wpmcp_rate_limit_window', static fn (): int => 60);
    }

    /**
     * Runs $call, and runs $other just before each of its counter statements
     * that $when accepts: the moment another request's statements would
     * reach the database. Statements made by $other itself are left alone.
     *
     * @param callable(string, int): bool $when  given the SQL and its position among the counter statements of $call (1 = first)
     * @param callable(): void            $other
     * @param callable(): mixed           $call
     * @return array{0: mixed, 1: int} what $call returned, and how often $other ran
     */
    private function with_other_request(callable $when, callable $other, callable $call): array
    {
        $index  = 0;
        $fired  = 0;
        $inside = false;
        $filter = static function ($sql) use (&$index, &$fired, &$inside, $when, $other) {
            if ($inside || ! is_string($sql) || false === strpos($sql, 'wpmcp_rl_')) {
                return $sql;
            }
            $index++;
            if ($when($sql, $index)) {
                $inside = true;
                $fired++;
                try {
                    $other();
                } finally {
                    $inside = false;
                }
            }
            return $sql;
        };

        add_filter('query', $filter);
        try {
            $result = $call();
        } finally {
            remove_filter('query', $filter);
        }

        return [ $result, $fired ];
    }

    /** The count the options table holds for $key in the test's window, 0 when there is no row. */
    private function stored_count(string $key): int
    {
        global $wpdb;

        $name = '_transient_wpmcp_rl_' . md5($key . ':' . (int) floor(self::NOW / 60));

        return (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
    }

    /** Makes WordPress keep transients in the object cache, as a drop-in does, and records what the limiter does there. */
    private function use_persistent_cache(): Recording_Object_Cache
    {
        $this->real_cache           = $GLOBALS['wp_object_cache'];
        $cache                      = new Recording_Object_Cache($this->real_cache);
        $GLOBALS['wp_object_cache'] = $cache;
        wp_using_ext_object_cache(true);

        return $cache;
    }
}
