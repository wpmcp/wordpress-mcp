<?php

declare(strict_types=1);

namespace WPMCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one way WPMCP sets a transient (wpmcp-pro#292).
 *
 * With a persistent object cache (Redis, Memcached) a transient has no row
 * in the options table, so uninstall cannot find it by prefix. Uninstaller
 * deletes every WPMCP transient whose name it can work out; the rest are
 * keyed by a URL, a client or a random token that nothing stored lists, and
 * only their lifetime bounds what uninstall leaves behind. So every WPMCP
 * transient goes through here, and a lifetime is required:
 *
 *  - 0 or less is refused (core would keep the transient forever), as is a
 *    name outside WPMCP's wpmcp_ prefix; nothing is stored and false comes
 *    back, as from a failed set_transient();
 *  - more than MAX_TTL is cut to MAX_TTL.
 *
 * This bounds what WPMCP requests: 1 second to MAX_TTL. The expiry actually
 * kept is up to WordPress and the site, since the expiration_of_transient
 * filters and an object cache drop-in can still change it; WPMCP does not
 * try to override them.
 *
 * tests/free/Uninstall/TransientLifetimeGuardTest fails on any direct
 * set_transient() or set_site_transient() of a WPMCP name, or of a name it
 * cannot resolve, anywhere else in src/ (the Pro half checks the Pro
 * sources).
 * @api pro
 */
final class Transients
{
    /**
     * The longest lifetime WPMCP requests for a transient. A week is the
     * longest fixed lifetime any WPMCP cache already used (the Elementor
     * widget schema cache, the site health result). A filter or a widget
     * spec that asks for more than a week is now cut to a week; rate limit
     * windows that are enforced through a transient are limited to the same
     * week, so a window is never cut short (RateWindowCapTest).
     * @api pro
     */
    public const MAX_TTL = WEEK_IN_SECONDS;

    /** @api pro */
    public const PREFIX = 'wpmcp_';

    /**
     * set_transient() with a required lifetime of 1 second to MAX_TTL.
     *
     * @api pro
     */
    public static function set(string $name, mixed $value, int $ttl): bool
    {
        $ttl = self::checked($name, $ttl, __METHOD__);

        return null !== $ttl && set_transient($name, $value, $ttl);
    }

    /**
     * set_site_transient() with the same rules.
     *
     * @api pro
     */
    public static function set_site(string $name, mixed $value, int $ttl): bool
    {
        $ttl = self::checked($name, $ttl, __METHOD__);

        return null !== $ttl && set_site_transient($name, $value, $ttl);
    }

    /** The lifetime to store with, or null when the write is refused. */
    private static function checked(string $name, int $ttl, string $method): ?int
    {
        if (! str_starts_with($name, self::PREFIX)) {
            _doing_it_wrong(esc_html($method), esc_html(sprintf('Transient "%s" is not a WPMCP name (%s...).', $name, self::PREFIX)), '2.1.0');
            return null;
        }
        if ($ttl <= 0) {
            _doing_it_wrong(esc_html($method), esc_html(sprintf('Transient "%s" needs a lifetime of at least 1 second; 0 would keep it forever.', $name)), '2.1.0');
            return null;
        }

        return min($ttl, self::MAX_TTL);
    }
}
