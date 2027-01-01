<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * How many logged emails may be sent again per site in any 60 minutes
 * (issue #1485): PER_HOUR, or what wpmcp_emaillog_resend_per_hour answers,
 * never below 1.
 *
 * Not the MCP Rate_Limiter: that one counts calls per client in fixed
 * windows (two full windows can touch), can be switched off by a filter and
 * lets a call through when the database gives no answer. Mail cannot be
 * unsent, so this counts per site over a sliding hour and refuses when it
 * cannot count.
 *
 * Each allowed resend holds one numbered slot, a row in the site's options
 * table with the time it was taken, for an hour. Taking a slot is a single
 * INSERT IGNORE of a missing row, or an UPDATE that only matches the old time
 * of an expired one, and the rows affected decide, so two requests at the same
 * moment never share a slot. The rows are read and written directly, never
 * through the option cache. Option_Guard locks their names, so the option
 * tools cannot reset the count.
 */
final class Email_Resend_Limit
{
    public const PER_HOUR = 5;

    public const OPTION_PREFIX = 'wpmcp_emaillog_resend_';

    /** @param \Closure(): int $clock The current unix time. */
    public function __construct(private readonly \Closure $clock)
    {
    }

    public static function per_hour(): int
    {
        return max(1, Typed::int(apply_filters('wpmcp_emaillog_resend_per_hour', self::PER_HOUR), self::PER_HOUR));
    }

    /** Resends still allowed right now. */
    public function left(): int
    {
        return max(0, self::per_hour() - count($this->held($this->slots())));
    }

    /**
     * Take one slot.
     *
     * @return int 0 when the resend may go out, otherwise the seconds until the next one may.
     * @throws Operation_Refused When the count cannot be kept.
     */
    public function claim(): int
    {
        $wpdb = self::db();
        $limit = self::per_hour();
        $slots = $this->slots();
        if (count($this->held($slots)) >= $limit) {
            return $this->wait($slots, $limit);
        }

        $now = ($this->clock)();
        for ($slot = 1; $slot <= $limit; $slot++) {
            $name = self::OPTION_PREFIX . $slot;
            $old  = $slots[ $name ] ?? null;
            if (null !== $old && $this->is_held($old)) {
                continue;
            }
            $sql = null === $old
                ? $wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $name, (string) $now)
                : $wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, (string) $now, $name, (string) $old);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above; the rows affected decide who has the slot, which the option API cannot say.
            $taken = $wpdb->query((string) $sql);
            if (false === $taken) {
                throw new Operation_Refused('resend_limit_unavailable', 'The hourly limit on resends could not be checked, so nothing was sent. Try again later.');
            }
            if (1 === $taken) {
                return 0;
            }
        }

        // Other requests took the last slots after this one read them.
        return $this->wait($this->slots(), $limit);
    }

    private static function db(): \wpdb
    {
        global $wpdb;
        if (! $wpdb instanceof \wpdb) {
            throw new Operation_Refused('resend_limit_unavailable', 'The hourly limit on resends could not be checked, so nothing was sent. Try again later.');
        }
        return $wpdb;
    }

    /** @return array<string, int> slot name => the time it was taken */
    private function slots(): array
    {
        $wpdb = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count other requests are moving right now.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like(self::OPTION_PREFIX) . '%'), ARRAY_A);
        $out  = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = Typed::map($row);
            $out[ Typed::str($row['option_name'] ?? null) ] = Typed::int($row['option_value'] ?? null);
        }
        return $out;
    }

    /**
     * The times of the slots taken within the last hour, oldest first.
     *
     * @param array<string, int> $slots
     * @return list<int>
     */
    private function held(array $slots): array
    {
        $held = array_values(array_filter($slots, fn (int $time): bool => $this->is_held($time)));
        sort($held);
        return $held;
    }

    private function is_held(int $time): bool
    {
        return $time > ($this->clock)() - HOUR_IN_SECONDS;
    }

    /**
     * Seconds until enough slots expire to allow one more resend.
     *
     * @param array<string, int> $slots
     */
    private function wait(array $slots, int $limit): int
    {
        $held = $this->held($slots);
        $next = $held[ max(0, count($held) - $limit) ] ?? ($this->clock)();
        return max(1, min(HOUR_IN_SECONDS, $next + HOUR_IN_SECONDS - ($this->clock)()));
    }
}
