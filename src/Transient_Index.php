<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.

namespace WPMCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The names of the WPMCP transients a persistent object cache holds
 * (wpmcp-pro#292).
 *
 * Uninstall finds WPMCP's transients by their rows in the options and
 * sitemeta tables. With a persistent object cache (Redis, Memcached) a
 * transient never gets a row: it lives only in the cache, under a name that
 * is often a hash (the widget schema cache keeps one per widget, others one
 * per URL, email address or client). Nothing can list a cache group, and
 * flushing one would empty every other plugin's cache too, so uninstall
 * never does that. Instead this records the name of every wpmcp_ transient
 * set while a persistent cache is in use, from core's set_transient and
 * set_site_transient actions, and uninstall deletes each recorded name
 * through the transient API, which removes it from the cache.
 *
 * Each entry keeps a time no earlier than the transient's own expiry (an
 * hour of slack, so a transient set again and again rewrites the list at
 * most once an hour), or 0 for one that never expires. Entries whose time
 * has passed are dropped on the next write, and the list keeps at most
 * MAX_ENTRIES names, dropping the soonest to expire first.
 *
 * Without a persistent cache nothing is recorded: the rows are there.
 *
 * Loaded by uninstall.php without an autoloader, so it uses WordPress core
 * only. The lists are wpmcp_ options, so uninstall removes them with the
 * rest of the data after reading them.
 */
final class Transient_Index
{
    /** This site's transients. */
    public const OPTION = 'wpmcp_transient_index';

    /** Site transients: a network option on multisite, an option otherwise. */
    public const SITE_OPTION = 'wpmcp_site_transient_index';

    /** Names a transient must start with to be recorded. */
    public const PREFIX = 'wpmcp_';

    public const MAX_ENTRIES = 2000;

    private const SLACK = HOUR_IN_SECONDS;

    public static function register(): void
    {
        add_action('set_transient', [ self::class, 'record' ], 10, 3);
        add_action('set_site_transient', [ self::class, 'record_site' ], 10, 3);
    }

    /** set_transient action: remember a wpmcp_ transient the object cache holds. */
    public static function record(mixed $transient, mixed $value = null, mixed $expiration = 0): void
    {
        self::remember(false, $transient, $expiration);
    }

    /** set_site_transient action: the same for a site transient. */
    public static function record_site(mixed $transient, mixed $value = null, mixed $expiration = 0): void
    {
        self::remember(true, $transient, $expiration);
    }

    /**
     * The recorded transient names, for uninstall.
     *
     * @return list<string>
     */
    public static function names(bool $site): array
    {
        return array_keys(self::read($site));
    }

    private static function remember(bool $site, mixed $transient, mixed $expiration): void
    {
        if (! is_string($transient) || ! str_starts_with($transient, self::PREFIX) || ! wp_using_ext_object_cache()) {
            return;
        }

        $now     = time();
        $seconds = is_numeric($expiration) ? (int) $expiration : 0;
        $until   = $seconds > 0 ? $now + $seconds : 0;
        $index   = self::read($site);

        if (isset($index[ $transient ])) {
            $known = $index[ $transient ];
            if (0 === $known || ( 0 !== $until && $known >= $until )) {
                return;
            }
        }

        $index[ $transient ] = 0 === $until ? 0 : $until + self::SLACK;
        $index               = array_filter($index, static fn (int $time): bool => 0 === $time || $time >= $now);
        if (count($index) > self::MAX_ENTRIES) {
            // Never-expiring entries last, then the latest to expire: the
            // soonest to expire are dropped first.
            uasort($index, static fn (int $a, int $b): int => ( 0 === $a ? PHP_INT_MAX : $a ) <=> ( 0 === $b ? PHP_INT_MAX : $b ));
            $index = array_slice($index, -self::MAX_ENTRIES, null, true);
        }

        if ($site) {
            update_site_option(self::SITE_OPTION, $index);
        } else {
            update_option(self::OPTION, $index, false);
        }
    }

    /** @return array<string, int> */
    private static function read(bool $site): array
    {
        $stored = $site ? get_site_option(self::SITE_OPTION, []) : get_option(self::OPTION, []);
        $index  = [];
        foreach (is_array($stored) ? $stored : [] as $name => $time) {
            if (is_string($name) && str_starts_with($name, self::PREFIX) && is_numeric($time)) {
                $index[ $name ] = (int) $time;
            }
        }

        return $index;
    }
}
