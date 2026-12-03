<?php

namespace WPMCP\RateLimit;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Per-client rate limiter: caps how many ability/tool calls a single client
 * may make per time window, so a runaway agent loop or an abusive client
 * cannot hammer the site.
 *
 * The counter is a fixed window: for a window of W seconds the current bucket
 * is floor(now / W), and each client gets one budget across ALL abilities per
 * bucket. Counters are keyed by client identity plus bucket and kept where a
 * transient is kept: in the persistent object cache when the site has one
 * (every key expires with the window), otherwise as a counter row and a
 * timeout row in the options table (not autoloaded), which WordPress's daily
 * cleanup of expired transients removes.
 *
 * A call takes a slot of the window with one atomic operation of the store,
 * and that operation decides, never a number read earlier. Calls that arrive
 * at the same time therefore cannot share a slot (issue #1350). In the
 * options table it is a conditional UPDATE, or the INSERT that creates the
 * row, judged by rows affected; in a persistent object cache it is
 * wp_cache_add() of the slot's own key.
 *
 * A static clock override (mirroring Database_Guard's test-seam pattern) lets
 * tests advance the window deterministically without sleeping.
 */
class Rate_Limiter
{
    /** Default number of calls allowed per window, before the wpmcp_rate_limit filter. */
    public const DEFAULT_LIMIT = 120;

    /** Default window length in seconds, before the wpmcp_rate_limit_window filter. */
    public const DEFAULT_WINDOW = 60;

    /** Transient key prefix for a per-client, per-bucket counter. */
    private const PREFIX = 'wpmcp_rl_';

    /** Test seam: when set, called to obtain the current unix timestamp. */
    private static $clock_override = null;

    /**
     * Test seam: force the current time. Pass a callable returning an int unix
     * timestamp to freeze/advance the window; pass null to resume live time().
     */
    public static function set_clock_override(?callable $clock): void
    {
        self::$clock_override = $clock;
    }

    /** Current unix timestamp, honoring the test clock override when present. */
    private static function now(): int
    {
        if (null !== self::$clock_override) {
            return (int) (self::$clock_override)();
        }
        return time();
    }

    /**
     * Identity used to key a client's budget: the current user id when logged
     * in, otherwise the remote IP for anonymous callers. Prefixed so a user id
     * and an IP can never collide.
     */
    public static function client_key(): string
    {
        $user_id = get_current_user_id();
        if ($user_id > 0) {
            return 'user:' . $user_id;
        }

        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        return 'ip:' . $ip;
    }

    /** Whether the limiter is active at all (wpmcp_rate_limit_enabled filter, default true). */
    public static function is_enabled(): bool
    {
        return (bool) apply_filters('wpmcp_rate_limit_enabled', true);
    }

    /** Calls allowed per window (wpmcp_rate_limit filter). */
    private static function limit(): int
    {
        return (int) apply_filters('wpmcp_rate_limit', self::DEFAULT_LIMIT);
    }

    /** Window length in seconds (wpmcp_rate_limit_window filter). */
    private static function window(): int
    {
        return (int) apply_filters('wpmcp_rate_limit_window', self::DEFAULT_WINDOW);
    }

    /**
     * Record one call for $key and report whether it is allowed under the
     * current window's budget.
     *
     * A refused call is not recorded: it costs one read and no write.
     * `remaining` is exact for calls made one after another; while calls
     * overlap in the options table, an allowed call may report a few more
     * than are left.
     *
     * The limit and window in force come back too, so a refusal can say
     * what the limit is.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, limit: int, window: int}
     */
    public static function check(string $key): array
    {
        if (! self::is_enabled()) {
            return [
                'allowed'     => true,
                'remaining'   => self::limit(),
                'retry_after' => 0,
                'limit'       => self::limit(),
                'window'      => self::window(),
            ];
        }

        $window = self::window();
        $limit  = self::limit();
        $now    = self::now();
        $bucket = (int) floor($now / $window);

        [$allowed, $count] = self::claim(self::PREFIX . md5($key . ':' . $bucket), $limit, $window);

        $remaining   = max(0, $limit - $count);
        $retry_after = $allowed ? 0 : (($bucket + 1) * $window) - $now;

        return [
            'allowed'     => $allowed,
            'remaining'   => $remaining,
            'retry_after' => $retry_after,
            'limit'       => $limit,
            'window'      => $window,
        ];
    }

    /**
     * Takes one slot of the window for this call, in the store transients
     * use on this site.
     *
     * @return array{0: bool, 1: int} Whether the call got a slot, and the calls counted in the window.
     */
    private static function claim(string $name, int $limit, int $window): array
    {
        if ($limit < 1) {
            return [false, 0];
        }

        if (wp_using_ext_object_cache()) {
            return self::claim_in_cache($name, $limit, $window);
        }

        return self::claim_in_options($name, $limit, $window);
    }

    /**
     * Persistent object cache: slot N of the window is the key "<name>:N",
     * and a call has the slot when its own wp_cache_add() created that key.
     * ADD is atomic on a cache server (SET NX, Memcached add) and the common
     * drop-ins pass it through as such. $name itself holds the highest slot
     * known to be taken, so a call starts at the right slot; it is a hint,
     * the slot keys are the count.
     *
     * Not wp_cache_incr(): a widely used drop-in reads the number and
     * writes it back without a lifetime, which is the race again and leaves
     * a key that never expires. And never an add of a starting value on
     * $name: some drop-ins overwrite on add, which would reset the count.
     * Every key written here carries the window as its lifetime.
     *
     * When add() fails and the slot is not there either, this cache cannot
     * add right now (additions suspended, the server gone). The call is
     * then counted by read and write, as every call was before.
     *
     * @return array{0: bool, 1: int}
     */
    private static function claim_in_cache(string $name, int $limit, int $window): array
    {
        $stored = wp_cache_get($name, 'transient', true);
        $known  = is_numeric($stored) ? (int) $stored : 0;
        $taken  = $known;
        $proven = false;

        while ($taken < $limit) {
            $taken++;
            $slot = $name . ':' . $taken;

            if (wp_cache_add($slot, 1, 'transient', $window)) {
                wp_cache_set($name, $taken, 'transient', $window);

                return [true, $taken];
            }

            if (! $proven && false === wp_cache_get($slot, 'transient', true)) {
                wp_cache_set($name, $taken, 'transient', $window);

                return [true, $taken];
            }

            // Another call holds this slot. Try the next one.
            $proven = true;
        }

        // The window is full. Say so in the hint, so the calls refused
        // after this one cost a single read.
        if ($taken > $known) {
            wp_cache_set($name, $taken, 'transient', $window);
        }

        return [false, $taken];
    }

    /**
     * Options table: a call has a slot only when its own INSERT created the
     * counter or its own UPDATE moved it while it was below the limit. The
     * database applies those one at a time per row, so the rows affected
     * are the decision.
     *
     * The rows are the pair a transient with a lifetime has, so WordPress
     * cleans them up and uninstall finds them. The INSERT writes the timeout
     * row first: option_name is a unique index, the timeout name sorts
     * first, and requests creating the same window with the counter row
     * first deadlock in InnoDB whenever no other row sorts between the two.
     *
     * When the store gives no answer at all the call is let through: this
     * is a speed limit, and a database error must not lock every client out.
     *
     * @return array{0: bool, 1: int}
     */
    private static function claim_in_options(string $name, int $limit, int $window): array
    {
        global $wpdb;
        if (! $wpdb instanceof \wpdb) {
            return [true, 1];
        }

        $option = '_transient_' . $name;

        // The read goes through query() and its result is checked: get_var()
        // on a statement that never ran hands back the rows of whatever
        // query ran before it.
        $select = (string) $wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $option);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A counter other requests are moving right now: the option cache of this request would show its own old copy, which is the bug of issue #1350. $select is prepared on the line above.
        $stored = false === $wpdb->query($select) ? null : $wpdb->get_var();
        $exists = null !== $stored;
        $count  = (int) $stored;

        if ($exists && $count >= $limit) {
            return [false, $count];
        }

        if (! $exists) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() checks then writes, so two requests can both believe they created the counter. INSERT IGNORE creates it for exactly one of them, and the rows affected say which.
            $created = $wpdb->query(
                (string) $wpdb->prepare(
                    "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off'), (%s, '1', 'off')",
                    $wpdb->options,
                    '_transient_timeout_' . $name,
                    (string) (time() + $window),
                    $option
                )
            );
            if (2 === $created) {
                return [true, 1];
            }

            // Another request created the counter first, or the statement
            // failed. Either way this call still has to take its own slot.
            $exists = false !== $created;
            $count  = $exists ? 1 : 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() writes an absolute number worked out from an earlier read. This UPDATE adds one only while the stored count is below the limit, under the row lock, so no two requests get the same slot.
        $moved = $wpdb->query(
            (string) $wpdb->prepare(
                'UPDATE %i SET option_value = option_value + 1 WHERE option_name = %s AND option_value + 0 < %d',
                $wpdb->options,
                $option,
                $limit
            )
        );

        if (is_int($moved) && $moved > 0) {
            return [true, $count + 1];
        }

        // No row moved although the counter is there: other calls took the
        // last slots after this one read it.
        if (0 === $moved && $exists) {
            return [false, $limit];
        }

        return [true, 1];
    }
}
