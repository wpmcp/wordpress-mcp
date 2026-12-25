<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional.
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional.

namespace WPMCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Creates WPMCP's per-site tables on every site that needs them (issue #527).
 *
 * Each table uses the site's table prefix, so on a network every site needs
 * its own copy. Three paths make sure it has one:
 *
 * - activation, for every site of the network on a network activation;
 * - wp_initialize_site, for a site created while the plugin is network active;
 * - maybe_install(), on admin_init and rest_api_init, for any site still
 *   missing them (an upgrade, or a site that predates this class). It reads
 *   one autoloaded option, so a current site pays no query for it.
 *
 * The tables are the ones Data_Registry::TABLES lists; installers() maps each
 * to its owner by class name, as a string because the vertical builds prune
 * some owners from the zip. A pruned owner's table is skipped.
 */
final class Site_Tables
{
    /**
     * Schema version of the whole set. Bump it whenever any table's
     * definition changes, so every site runs the installers once more.
     *
     * 2: wpmcp_snapshots.rolled_back_at, so an undone operation is never
     *    undone a second time (issue #593).
     * 3: wpmcp_snapshots.object_ref, the object a row without a numeric id
     *    changed (a term, file, option or plugin; issue #723).
     * 4: wpmcp_snapshots.after_hash and before_hash, the fingerprints an
     *    operation left and found, so an undo can detect a later change to
     *    the object (wpmcp-pro#225).
     * 5: no schema change; stamps Snapshot_Store::LEGACY_FLOOR_OPTION, so
     *    undo points recorded by released 2.0.x are told apart from new ones
     *    (legacy undo points need an approved restore).
     * 6: wpmcp_snapshots.undo_claim, the token of an undo that has not
     *    finished, so one whose request was cut off can run again
     *    (wordpress-mcp#1931).
     */
    public const VERSION = '6';

    /** Per-site option recording the VERSION a site's tables were built at. */
    public const VERSION_OPTION = 'wpmcp_site_tables_version';

    /** After core's own wp_initialize_site (10), which creates the site's core tables. */
    public const INITIALIZE_PRIORITY = 20;

    /** @return array<string, string> Table name (without prefix) => owner class with a static install(). */
    public static function installers(): array
    {
        return [
            'wpmcp_snapshots'    => '\\WPMCP\\Safety\\Snapshot_Store',
            'wpmcp_redirects'    => '\\WPMCP\\Tools\\Redirects\\Redirect_Store',
            'wpmcp_search_index' => '\\WPMCP\\Tools\\Search\\Search_Index_Store',
        ];
    }

    public static function register(): void
    {
        add_action('admin_init', [self::class, 'maybe_install']);
        add_action('rest_api_init', [self::class, 'maybe_install'], 1);
        add_action('wp_initialize_site', [self::class, 'initialize_site'], self::INITIALIZE_PRIORITY);
    }

    /** Create the tables on the current site, or on every site when $network_wide. */
    public static function install_all(bool $network_wide): void
    {
        Cron_Registry::for_each_site($network_wide, [self::class, 'install']);
    }

    /**
     * Create or upgrade every table on the current site. The version is
     * recorded only once every table this build installs is there, so a
     * failed CREATE is retried on the next admin or REST request instead of
     * being marked done. Prints nothing, so activation stays silent.
     *
     * @return bool Whether every table exists.
     */
    public static function install(): bool
    {
        $complete = true;
        foreach (Data_Registry::TABLES as $table) {
            $owner = self::installers()[ $table ] ?? null;
            if (null === $owner || ! class_exists($owner)) {
                continue;
            }
            $installer = [$owner, 'install'];
            if (is_callable($installer)) {
                call_user_func($installer);
            }
            if (! self::table_exists($table)) {
                $complete = false;
            }
        }

        if ($complete) {
            update_option(self::VERSION_OPTION, self::VERSION, true);
        }

        return $complete;
    }

    /**
     * Whether $table (without the site's prefix) exists on the current site.
     * SHOW TABLES LIKE is the check; SHOW COLUMNS backs it up because SHOW
     * TABLES does not list a temporary table, which is what the WordPress
     * test suite turns a CREATE TABLE into.
     */
    public static function table_exists(string $table): bool
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return false;
        }

        $name = $wpdb->prefix . $table;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence check of this plugin's own table right after creating it; must see the live schema.
        if ($name === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)))) {
            return true;
        }

        $suppress = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $name));
        $wpdb->suppress_errors($suppress);

        return [] !== $columns;
    }

    /** Install on the current site unless it is already at VERSION. */
    public static function maybe_install(): void
    {
        if (self::VERSION === (string) get_option(self::VERSION_OPTION, '')) {
            return;
        }
        self::install();
    }

    /**
     * A new site of a network the plugin is active on. A site of a network
     * where the plugin is only activated per site gets its tables when it
     * is activated there.
     *
     * @param \WP_Site $site
     */
    public static function initialize_site($site): void
    {
        if (! self::is_network_active() || ! is_object($site) || empty($site->blog_id)) {
            return;
        }
        switch_to_blog((int) $site->blog_id);
        try {
            self::install();
        } finally {
            restore_current_blog();
        }
    }

    private static function is_network_active(): bool
    {
        if (! is_multisite() || ! defined('WPMCP_FILE')) {
            return false;
        }
        $active = (array) get_site_option('active_sitewide_plugins', []);

        return isset($active[ plugin_basename((string) constant('WPMCP_FILE')) ]);
    }
}
