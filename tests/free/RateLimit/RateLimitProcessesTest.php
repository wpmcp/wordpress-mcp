<?php

namespace WPMCP\Tests\Free\RateLimit;

use PHPUnit\Framework\TestCase;
use WPMCP\RateLimit\Rate_Limiter;

/**
 * Issue #1350, with real concurrency: several PHP processes, each with its
 * own database connection, call the rate limiter in the same window, the way
 * parallel MCP requests do. The tester sent 200 calls 8 at a time and 177 were
 * allowed under a limit of 120.
 *
 * Plain PHPUnit, not WP_UnitTestCase: a WP_UnitTestCase keeps every test in
 * one transaction on one connection, which other processes neither see nor
 * can race. The worker (tests/support/rate-limit-worker.php) boots WordPress
 * with SHORTINIT on this run's database and commits what it writes, so this
 * class removes the counter rows itself.
 */
class RateLimitProcessesTest extends TestCase
{
    private const WORKERS = 8;

    /** A fixed clock for every process: all calls of a test land in one window. */
    private const NOW = 1_790_002_025;

    private string $dir = '';

    /** @var array<int, resource> */
    private array $processes = [];

    /** @var list<string> option names the workers may have committed */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available.');
        }

        $this->dir = rtrim(sys_get_temp_dir(), '/') . '/wpmcp-rl-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
        $this->processes = [];

        if ([] !== $this->rows) {
            $other = $this->second_connection();
            $other->query($this->rows_sql($other, 'DELETE'));
            $left = (int) $other->get_var($this->rows_sql($other, 'SELECT COUNT(*)'));
            $other->close();
            $this->rows = [];
            $this->assertSame(0, $left, 'The counter rows the workers committed must be removed again.');
        }

        // Empty when setUp() skipped the test before making the directory.
        if ('' !== $this->dir && is_dir($this->dir)) {
            foreach ((array) glob($this->dir . '/*') as $file) {
                unlink((string) $file);
            }
            rmdir($this->dir);
        }
        $this->dir = '';
        parent::tearDown();
    }

    /**
     * Acceptance criterion 1, with the tester's numbers: 200 calls sent 8 at
     * a time inside one window, default limit of 120 calls every 60 seconds.
     */
    public function test_200_calls_from_8_processes_in_one_window_allow_120_and_refuse_80(): void
    {
        $key     = 'user:' . random_int(1_000_000, 2_000_000_000);
        $results = $this->race([ $key ], 25, null, 0);

        $allowed = array_sum(array_map(static fn (array $result): int => (int) $result['allowed'][ $key ], $results));
        $refused = array_sum(array_map(static fn (array $result): int => (int) $result['refused'][ $key ], $results));

        $this->assertSame(
            [ 'allowed' => Rate_Limiter::DEFAULT_LIMIT, 'refused' => 200 - Rate_Limiter::DEFAULT_LIMIT ],
            [ 'allowed' => $allowed, 'refused' => $refused ],
            '200 calls from 8 processes in one window must allow exactly the limit.'
        );
        $this->assertSame([], $this->database_errors($results), 'No counter statement may fail: a failed one lets its call through uncounted.');
        $this->assertSame(2, $this->committed_rows(), 'One window of one client is one counter row and one timeout row, however many calls raced.');
    }

    /**
     * The first calls of a window are the hardest moment: the counter does
     * not exist yet and every process tries to create it. The run above does
     * that once; this one does it for 30 clients in a row, every process
     * reaching each client at the same moment.
     */
    public function test_the_first_calls_of_a_window_from_8_processes_allow_exactly_the_limit(): void
    {
        $keys = [];
        $base = random_int(1_000_000, 2_000_000_000);
        for ($i = 0; $i < 30; $i++) {
            $keys[] = 'user:' . ( $base + $i );
        }

        // 8 processes, 2 calls each on every client: 16 calls under a limit of 3.
        $results = $this->race($keys, 2, 3, 15);

        $allowed = array_fill_keys($keys, 0);
        $refused = array_fill_keys($keys, 0);
        foreach ($results as $result) {
            foreach ($keys as $key) {
                $allowed[ $key ] += (int) $result['allowed'][ $key ];
                $refused[ $key ] += (int) $result['refused'][ $key ];
            }
        }

        $this->assertSame(array_fill_keys($keys, 3), $allowed, 'Every client must get exactly its 3 calls, also when its counter is created under contention.');
        $this->assertSame(array_fill_keys($keys, 13), $refused);
        $this->assertSame([], $this->database_errors($results), 'No counter statement may fail: a failed one lets its call through uncounted.');
        $this->assertSame(60, $this->committed_rows(), 'Each client has one counter row and one timeout row, no duplicates and no orphans.');
    }

    /**
     * Starts the workers, releases them together and returns what each one
     * reported.
     *
     * @param list<string> $keys    client keys every worker calls, in this order
     * @param int          $calls   calls per worker on each key
     * @param int|null     $limit   wpmcp_rate_limit value, null for the default
     * @param int          $slot_ms milliseconds between keys
     * @return list<array{allowed: array<string, int>, refused: array<string, int>, db_errors: list<string>}>
     */
    private function race(array $keys, int $calls, ?int $limit, int $slot_ms): array
    {
        global $wpdb;

        $bucket = (int) floor(self::NOW / Rate_Limiter::DEFAULT_WINDOW);
        foreach ($keys as $key) {
            $name         = 'wpmcp_rl_' . md5($key . ':' . $bucket);
            $this->rows[] = '_transient_' . $name;
            $this->rows[] = '_transient_timeout_' . $name;
        }

        // The suite's own connection runs with autocommit off. Whatever an
        // earlier test left open on it must not hold a lock the workers
        // would wait for.
        $wpdb->query('COMMIT');

        $go  = $this->dir . '/go';
        $env = array_merge(getenv(), [
            'WPMCP_RL_ABSPATH'      => ABSPATH,
            'WPMCP_RL_DB_NAME'      => DB_NAME,
            'WPMCP_RL_DB_USER'      => DB_USER,
            'WPMCP_RL_DB_PASSWORD'  => DB_PASSWORD,
            'WPMCP_RL_DB_HOST'      => DB_HOST,
            'WPMCP_RL_DB_CHARSET'   => defined('DB_CHARSET') ? DB_CHARSET : 'utf8',
            'WPMCP_RL_DB_COLLATE'   => defined('DB_COLLATE') ? DB_COLLATE : '',
            'WPMCP_RL_TABLE_PREFIX' => $wpdb->base_prefix,
            'WPMCP_RL_KEYS'         => (string) json_encode($keys),
            'WPMCP_RL_CALLS'        => (string) $calls,
            'WPMCP_RL_LIMIT'        => null === $limit ? '' : (string) $limit,
            'WPMCP_RL_NOW'          => (string) self::NOW,
            'WPMCP_RL_GO'           => $go,
            'WPMCP_RL_SLOT_MS'      => (string) $slot_ms,
        ]);

        $worker = dirname(__DIR__, 2) . '/support/rate-limit-worker.php';
        $stdout = [];
        $output = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pipes   = [];
            $process = proc_open(
                [ PHP_BINARY, $worker ],
                [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'file', $this->dir . '/stderr-' . $i, 'w' ] ],
                $pipes,
                null,
                $env
            );
            $this->assertIsResource($process, 'Worker ' . $i . ' did not start.');
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            $this->processes[ $i ] = $process;
            $stdout[ $i ]          = $pipes[1];
            $output[ $i ]          = '';
        }

        // Every worker boots WordPress first and says so; only then are they
        // released, together, so their calls overlap from the first one.
        $this->pump($stdout, $output, static fn (string $text, bool $closed): bool => $closed || false !== strpos($text, "ready\n"), 90);
        foreach ($output as $i => $text) {
            $this->assertStringContainsString("ready\n", $text, 'Worker ' . $i . ' did not boot. ' . $this->diagnosis($i, $text));
        }

        file_put_contents($go . '.tmp', (string) ( microtime(true) + 0.2 ));
        rename($go . '.tmp', $go);

        $this->pump($stdout, $output, static fn (string $text, bool $closed): bool => $closed, 120);

        $results = [];
        foreach ($this->processes as $i => $process) {
            $closed = feof($stdout[ $i ]);
            fclose($stdout[ $i ]);
            if (! $closed) {
                proc_terminate($process, 9);
            }
            $exit = proc_close($process);
            unset($this->processes[ $i ]);

            $this->assertTrue($closed, 'Worker ' . $i . ' did not finish in time. ' . $this->diagnosis($i, $output[ $i ]));
            $this->assertSame(0, $exit, 'Worker ' . $i . ' failed. ' . $this->diagnosis($i, $output[ $i ]));

            $result = json_decode((string) substr($output[ $i ], (int) strpos($output[ $i ], "ready\n") + 6), true);
            $this->assertIsArray($result, 'Worker ' . $i . ' printed no result. ' . $this->diagnosis($i, $output[ $i ]));
            $results[] = $result;
        }

        return $results;
    }

    /**
     * Reads the workers' output until $done says so for each of them, or the
     * deadline passes.
     *
     * @param array<int, resource>         $stdout
     * @param array<int, string>           $output  what each worker has printed so far
     * @param callable(string, bool): bool $done    given a worker's output and whether it closed its end
     */
    private function pump(array $stdout, array &$output, callable $done, int $seconds): void
    {
        $deadline = microtime(true) + $seconds;
        do {
            $waiting = false;
            foreach ($stdout as $i => $pipe) {
                $chunk = fread($pipe, 65536);
                if (is_string($chunk) && '' !== $chunk) {
                    $output[ $i ] .= $chunk;
                }
                if (! $done($output[ $i ], feof($pipe))) {
                    $waiting = true;
                }
            }
            if ($waiting) {
                usleep(2000);
            }
        } while ($waiting && microtime(true) < $deadline);
    }

    /** What a worker printed, for a failure message. */
    private function diagnosis(int $worker, string $stdout): string
    {
        $stderr = (string) @file_get_contents($this->dir . '/stderr-' . $worker);

        return 'stdout: ' . substr($stdout, 0, 2000) . ' stderr: ' . substr($stderr, 0, 2000);
    }

    /**
     * @param list<array{db_errors: list<string>}> $results
     * @return list<string>
     */
    private function database_errors(array $results): array
    {
        $errors = [];
        foreach ($results as $result) {
            foreach ($result['db_errors'] as $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /** A connection of its own, in autocommit mode, as another request has. */
    private function second_connection(): \wpdb
    {
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $other->suppress_errors(true);

        return $other;
    }

    /** "$verb FROM <options> WHERE option_name IN (the rows of this test)". */
    private function rows_sql(\wpdb $connection, string $verb): string
    {
        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count($this->rows), '%s'));

        return (string) $connection->prepare(
            "{$verb} FROM {$wpdb->base_prefix}options WHERE option_name IN ({$placeholders})",
            $this->rows
        );
    }

    /** How many of this test's counter rows the workers left committed. */
    private function committed_rows(): int
    {
        $other = $this->second_connection();
        $count = (int) $other->get_var($this->rows_sql($other, 'SELECT COUNT(*)'));
        $other->close();

        return $count;
    }
}
