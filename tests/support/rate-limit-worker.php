<?php

/**
 * One PHP process of the rate limit concurrency tests (issue #1350).
 *
 * tests/free/RateLimit/RateLimitProcessesTest.php starts several of these at
 * once. Each one boots WordPress with SHORTINIT against the run's own test
 * database (wpdb, the object cache and the option functions, which is all
 * Rate_Limiter needs), loads the limiter and calls Rate_Limiter::check(): the
 * call Registrar::throttled() makes for every MCP tool call, on every
 * transport. A PHPUnit test cannot do this in its own process, because it
 * holds one connection inside one transaction and so can never race itself.
 *
 * Input, all from the environment:
 *   WPMCP_RL_ABSPATH, WPMCP_RL_DB_NAME, WPMCP_RL_DB_USER, WPMCP_RL_DB_PASSWORD,
 *   WPMCP_RL_DB_HOST, WPMCP_RL_DB_CHARSET, WPMCP_RL_DB_COLLATE and
 *   WPMCP_RL_TABLE_PREFIX   the test site
 *   WPMCP_RL_KEYS           JSON list of client keys
 *   WPMCP_RL_CALLS          calls to make on each key
 *   WPMCP_RL_LIMIT          value for the wpmcp_rate_limit filter, empty for the default
 *   WPMCP_RL_NOW            the frozen clock, so every call lands in one window
 *   WPMCP_RL_GO             file the test writes the start time into
 *   WPMCP_RL_SLOT_MS        milliseconds between keys: every process starts key N at
 *                           start + N * slot, so all of them reach each key together
 *
 * Output: "ready" on a line of its own once booted, then one JSON line with
 * the allowed and refused counts per key and every database error it saw.
 */

$wpmcp_rl_env = static fn (string $name): string => (string) getenv($name);

define('ABSPATH', $wpmcp_rl_env('WPMCP_RL_ABSPATH'));
define('DB_NAME', $wpmcp_rl_env('WPMCP_RL_DB_NAME'));
define('DB_USER', $wpmcp_rl_env('WPMCP_RL_DB_USER'));
define('DB_PASSWORD', $wpmcp_rl_env('WPMCP_RL_DB_PASSWORD'));
define('DB_HOST', $wpmcp_rl_env('WPMCP_RL_DB_HOST'));
define('DB_CHARSET', $wpmcp_rl_env('WPMCP_RL_DB_CHARSET'));
define('DB_COLLATE', $wpmcp_rl_env('WPMCP_RL_DB_COLLATE'));
define('WP_DEBUG', true);
define('SHORTINIT', true);

$table_prefix = $wpmcp_rl_env('WPMCP_RL_TABLE_PREFIX');

require ABSPATH . 'wp-settings.php';
require dirname(__DIR__, 2) . '/src/RateLimit/Rate_Limiter.php';

// Database errors are reported in the result instead of printed, so a
// failed statement shows up as a named error and not as broken JSON.
$wpdb->hide_errors();

$wpmcp_rl_now = (int) $wpmcp_rl_env('WPMCP_RL_NOW');
\WPMCP\RateLimit\Rate_Limiter::set_clock_override(static fn (): int => $wpmcp_rl_now);

if ('' !== $wpmcp_rl_env('WPMCP_RL_LIMIT')) {
    $wpmcp_rl_limit = (int) $wpmcp_rl_env('WPMCP_RL_LIMIT');
    add_filter('wpmcp_rate_limit', static fn (): int => $wpmcp_rl_limit);
}

$wpmcp_rl_keys  = (array) json_decode($wpmcp_rl_env('WPMCP_RL_KEYS'), true);
$wpmcp_rl_calls = (int) $wpmcp_rl_env('WPMCP_RL_CALLS');
$wpmcp_rl_slot  = (int) $wpmcp_rl_env('WPMCP_RL_SLOT_MS') / 1000;
$wpmcp_rl_go    = $wpmcp_rl_env('WPMCP_RL_GO');

fwrite(STDOUT, "ready\n");
fflush(STDOUT);

// The test renames the go file into place, so it is complete once it exists.
$wpmcp_rl_give_up = microtime(true) + 120;
while (! is_file($wpmcp_rl_go)) {
    if (microtime(true) > $wpmcp_rl_give_up) {
        fwrite(STDERR, "rate-limit-worker: the go file never appeared\n");
        exit(3);
    }
    usleep(500);
    clearstatcache(true, $wpmcp_rl_go);
}
$wpmcp_rl_start = (float) file_get_contents($wpmcp_rl_go);

$wpmcp_rl_allowed = [];
$wpmcp_rl_refused = [];
foreach (array_values($wpmcp_rl_keys) as $wpmcp_rl_index => $wpmcp_rl_key) {
    $wpmcp_rl_key = (string) $wpmcp_rl_key;
    $wpmcp_rl_at  = $wpmcp_rl_start + ($wpmcp_rl_index * $wpmcp_rl_slot);
    while (microtime(true) < $wpmcp_rl_at) {
        usleep(100);
    }

    $wpmcp_rl_allowed[ $wpmcp_rl_key ] = 0;
    $wpmcp_rl_refused[ $wpmcp_rl_key ] = 0;
    for ($wpmcp_rl_call = 0; $wpmcp_rl_call < $wpmcp_rl_calls; $wpmcp_rl_call++) {
        // A new request starts with an empty in-process cache; so does every call here.
        wp_cache_flush();
        if (\WPMCP\RateLimit\Rate_Limiter::check($wpmcp_rl_key)['allowed']) {
            $wpmcp_rl_allowed[ $wpmcp_rl_key ]++;
        } else {
            $wpmcp_rl_refused[ $wpmcp_rl_key ]++;
        }
    }
}

$wpmcp_rl_errors = [];
foreach ((array) ($GLOBALS['EZSQL_ERROR'] ?? []) as $wpmcp_rl_error) {
    $wpmcp_rl_errors[] = (string) ($wpmcp_rl_error['error_str'] ?? '') . ' in: ' . (string) ($wpmcp_rl_error['query'] ?? '');
}

fwrite(STDOUT, json_encode([
    'allowed'   => $wpmcp_rl_allowed,
    'refused'   => $wpmcp_rl_refused,
    'db_errors' => $wpmcp_rl_errors,
]) . "\n");
exit(0);
