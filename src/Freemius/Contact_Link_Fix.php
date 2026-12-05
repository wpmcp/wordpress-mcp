<?php

declare(strict_types=1);

namespace WPMCP\Freemius;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Corrects the parent_url of the Freemius "Contact Us" submenu link.
 *
 * The SDK (FS_Contact_Form_Manager::get_standalone_link) builds it as
 * admin_url(add_query_arg('', '')). add_query_arg('', '') returns the
 * request path, which already starts with the admin path (/wp-admin/, or
 * /sub/wp-admin/ in a subfolder install), so admin_url() prefixed it a
 * second time: /wp-admin/wp-admin/admin.php?page=...
 *
 * The vendored SDK is left untouched. Instead, while the SDK builds its
 * menu (from its before_admin_menu_init action until just after its own
 * admin_menu callback at WP_FS__LOWEST_PRIORITY), an admin_url filter turns
 * a path that already carries the admin path back into a page under it.
 * Every other admin_url() call keeps its value.
 */
final class Contact_Link_Fix
{
    /**
     * One after the SDK's WP_FS__LOWEST_PRIORITY (999999999), the priority
     * of its admin_menu callback that builds the submenu.
     */
    public const AFTER_SDK_MENU = 1000000000;

    public static function register(): void
    {
        $add_action = [ Bootstrap::fs(), 'add_action' ];
        if (! is_callable($add_action)) {
            return;
        }
        $add_action('before_admin_menu_init', [ self::class, 'start' ]);
        $add_action('before_network_admin_menu_init', [ self::class, 'start' ]);
    }

    public static function start(): void
    {
        add_filter('admin_url', [ self::class, 'filter' ], 10, 2);
        add_action('admin_menu', [ self::class, 'stop' ], self::AFTER_SDK_MENU);
        add_action('network_admin_menu', [ self::class, 'stop' ], self::AFTER_SDK_MENU);
    }

    public static function stop(): void
    {
        remove_filter('admin_url', [ self::class, 'filter' ], 10);
    }

    /**
     * @param string $url  The admin URL WordPress built.
     * @param string $path The path that was passed to admin_url().
     */
    public static function filter(string $url, string $path): string
    {
        // Built the way get_admin_url() builds its base, without calling
        // admin_url() again (that would re-enter this filter).
        $base_path = ltrim((string) wp_parse_url(get_site_url(null, 'wp-admin/', 'admin'), PHP_URL_PATH), '/');
        $relative  = ltrim($path, '/');
        if ('' === $base_path || ! str_starts_with($relative, $base_path) || ! str_ends_with($url, $relative)) {
            return $url;
        }

        return substr($url, 0, strlen($url) - strlen($relative)) . substr($relative, strlen($base_path));
    }
}
